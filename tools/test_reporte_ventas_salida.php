<?php
/**
 * test_reporte_ventas_salida.php — El reporte de ventas ampliado (docs/specs/reporte-ventas-ampliado.md), la parte de
 * las exportaciones. ReporteVentasSalida es la mitad pura: las columnas, los rotulos, el encabezado de filtros, las
 * notas al pie, el porcentaje y el cuerpo del JSON, que el PDF, el Excel y el controlador comparten. Sin servidor, sin
 * MySQL y sin tocar la .env.
 *
 * Las primeras secciones son comprobaciones puras. El cuerpo del JSON, el PDF y el Excel arman su reporte con el modelo
 * sobre SQLite en memoria (tools/lib_reporte_ventas_sqlite.php): sin pdo_sqlite esas se saltan y el resto corre. El
 * Excel se lee de vuelta (el ZIP del .xlsx y su hoja) y el PDF se lee por su texto, como en test_cotizacion_estandar.php;
 * el controlador se lee como texto: solo debe despachar.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_reporte_ventas_salida.php
 */

require_once __DIR__ . '/write_ahead_test_lib.php';

// El mapa de usuarios sale de la tabla users de la conexion (un solo tenant) y el ambiente activo es 'ecf'.
putenv('MULTI_TENANT_ENABLED=false');
putenv('DGII_ECF_ENVIRONMENT=ecf');

require_once __DIR__ . '/lib_reporte_ventas_sqlite.php';
require_once __DIR__ . '/../src/Models/ReporteVentasModel.php';
require_once __DIR__ . '/../src/Utils/ReporteVentasSalida.php';

/** Las vistas agrupadas que tienen salida hoy (la vista por documento va aparte). */
const RV_VISTAS_AGRUPADAS = ['cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo', 'dia', 'mes', 'hora', 'producto', 'categoria'];

/** @return array{0: mixed, 1: ?Throwable} lo que devuelve $fn y la excepcion que lanzo, si lanzo. */
function rv_intenta(callable $fn): array
{
    try {
        return [$fn(), null];
    } catch (Throwable $e) {
        return [null, $e];
    }
}

/** El XML de la hoja (xl/worksheets/sheet1.xml) de un .xlsx: se recorren las cabeceras locales del ZIP. */
function rv_hoja_xml(string $xlsx): string
{
    $pos = 0;
    $largo = strlen($xlsx);
    while ($pos + 30 <= $largo && substr($xlsx, $pos, 4) === "PK\x03\x04") {
        $metodo = unpack('v', substr($xlsx, $pos + 8, 2))[1];
        $comprimido = unpack('V', substr($xlsx, $pos + 18, 4))[1];
        $largoNombre = unpack('v', substr($xlsx, $pos + 26, 2))[1];
        $largoExtra = unpack('v', substr($xlsx, $pos + 28, 2))[1];
        $nombre = substr($xlsx, $pos + 30, $largoNombre);
        $inicio = $pos + 30 + $largoNombre + $largoExtra;
        $datos = substr($xlsx, $inicio, $comprimido);
        if ($nombre === 'xl/worksheets/sheet1.xml') {
            return $metodo === 8 ? (string) gzinflate($datos) : $datos;
        }
        $pos = $inicio + $comprimido;
    }
    return '';
}

/**
 * Las filas de la hoja de un .xlsx: cada fila es la lista de sus celdas como texto ('' si esta vacia) y una fila
 * separadora es []. Un XML que no se puede leer da [].
 *
 * @return array<int, string[]>
 */
function rv_hoja(string $xlsx): array
{
    $previo = libxml_use_internal_errors(true);
    $xml = simplexml_load_string(rv_hoja_xml($xlsx));
    libxml_clear_errors();
    libxml_use_internal_errors($previo);
    if ($xml === false) {
        return [];
    }
    $filas = [];
    foreach ($xml->sheetData->row as $fila) {
        $celdas = [];
        foreach ($fila->c as $c) {
            preg_match('/^[A-Z]+/', (string) $c['r'], $letras);
            $indice = 0;
            foreach (str_split($letras[0]) as $letra) {
                $indice = $indice * 26 + (ord($letra) - 64);
            }
            $celdas[$indice - 1] = isset($c->is) ? (string) $c->is->t : (string) $c->v;
        }
        $completa = [];
        for ($i = 0, $hasta = $celdas === [] ? -1 : max(array_keys($celdas)); $i <= $hasta; $i++) {
            $completa[] = $celdas[$i] ?? '';
        }
        $filas[] = $completa;
    }
    return $filas;
}

/** Indice de la primera fila de la hoja cuya primera celda es $texto, o null. */
function rv_fila_que_empieza_con(array $hoja, string $texto): ?int
{
    foreach ($hoja as $i => $fila) {
        if (($fila[0] ?? null) === $texto) {
            return $i;
        }
    }
    return null;
}

/** Todo el texto que imprime un PDF de FPDF: cada «(...) Tj» de sus paginas, sin escapes, uno por linea. */
function rv_pdf_textos(string $pdf): string
{
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $flujos);
    $texto = '';
    foreach ($flujos[1] as $flujo) {
        $plano = @gzuncompress($flujo);
        preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\) Tj/s', $plano === false ? $flujo : $plano, $cadenas);
        foreach ($cadenas[1] as $cadena) {
            $texto .= stripcslashes($cadena) . "\n";
        }
    }
    return $texto;
}

/** [x, y] en puntos (y crece hacia ARRIBA) del primer texto del PDF que contiene $s (UTF-8), o null. */
function rv_pdf_pos(string $pdf, string $s): ?array
{
    $escapado = strtr(mb_convert_encoding($s, 'Windows-1252', 'UTF-8'), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $flujos);
    foreach ($flujos[1] as $flujo) {
        $plano = @gzuncompress($flujo);
        if ($plano !== false && preg_match('/BT (-?[\d.]+) (-?[\d.]+) Td \([^)]*?' . preg_quote($escapado, '/') . '/s', $plano, $m)) {
            return [(float) $m[1], (float) $m[2]];
        }
    }
    return null;
}

/** ¿El texto del PDF (va en Windows-1252, la codificacion de las fuentes de FPDF) trae $s, escrito en UTF-8? */
function rv_pdf_dice(string $textos, string $s): bool
{
    return str_contains($textos, mb_convert_encoding($s, 'Windows-1252', 'UTF-8'));
}

/** ¿Alguna cadena del PDF es exactamente $s? Distingue la celda «26.5» de un «126.50» o de una nota que la nombra. */
function rv_pdf_linea(string $textos, string $s): bool
{
    return in_array(mb_convert_encoding($s, 'Windows-1252', 'UTF-8'), explode("\n", $textos), true);
}

// ---------------------------------------------------------------------------
echo "== Rotulos y nombres ==\n";

wa_chk('etiquetas de grupo: las once vistas agrupadas', array_map([ReporteVentasSalida::class, 'etiquetaGrupo'], RV_VISTAS_AGRUPADAS) === [
    'Cliente', 'Forma de pago', 'Usuario', 'Vendedor', 'Caja', 'Tipo de comprobante', 'Día', 'Mes', 'Hora', 'Producto', 'Categoría',
]);
wa_chk(
    'toda vista del modelo tiene salida: el detalle y las agrupadas de esta prueba son las AGRUPACIONES del modelo',
    (static function (): bool {
        $estas = array_merge(['documento'], RV_VISTAS_AGRUPADAS);
        $delModelo = ReporteVentasModel::AGRUPACIONES;
        sort($estas);
        sort($delModelo);
        return $estas === $delModelo;
    })(),
    [array_merge(['documento'], RV_VISTAS_AGRUPADAS), ReporteVentasModel::AGRUPACIONES]
);
foreach (['documento', 'nada', ''] as $sinEtiqueta) {
    [, $error] = rv_intenta(static fn() => ReporteVentasSalida::etiquetaGrupo($sinEtiqueta));
    wa_chk("etiquetaGrupo('{$sinEtiqueta}'): una vista sin etiqueta de grupo es un error, no un texto vacio", $error instanceof InvalidArgumentException);
}
wa_chk('rotulos', ReporteVentasSalida::rotulo('documento') === 'Ventas'
    && ReporteVentasSalida::rotulo('vendedor') === 'Ventas por vendedor'
    && ReporteVentasSalida::rotulo('tipo') === 'Ventas por tipo de comprobante'
    && ReporteVentasSalida::rotulo('dia') === 'Ventas por día'
    && ReporteVentasSalida::rotulo('usuario') === 'Ventas por usuario'
    && ReporteVentasSalida::rotulo('forma_pago') === 'Ventas por forma de pago'
    && ReporteVentasSalida::rotulo('cliente') === 'Ventas por cliente'
    && ReporteVentasSalida::rotulo('caja') === 'Ventas por caja'
    && ReporteVentasSalida::rotulo('mes') === 'Ventas por mes'
    && ReporteVentasSalida::rotulo('hora') === 'Ventas por hora'
    && ReporteVentasSalida::rotulo('producto') === 'Ventas por producto'
    && ReporteVentasSalida::rotulo('categoria') === 'Ventas por categoría');
wa_chk(
    'nombre de archivo y rango',
    ReporteVentasSalida::nombreArchivo('vendedor', '2026-12-01', '2026-12-07') === 'ventas_vendedor_2026-12-01_a_2026-12-07'
    && ReporteVentasSalida::nombreArchivo('documento', '2026-01-01', '2026-01-31') === 'ventas_documento_2026-01-01_a_2026-01-31'
    && ReporteVentasSalida::rango('2026-12-01', '2026-12-07') === 'Del 01/12/2026 al 07/12/2026'
    && ReporteVentasSalida::rango('2027-01-09', '2027-12-31') === 'Del 09/01/2027 al 31/12/2027'
);

// ---------------------------------------------------------------------------
echo "\n== Columnas ==\n";

$doc = ReporteVentasSalida::columnas('documento');
wa_chk(
    'documento: 10 columnas, 263 mm, apaisado, la sexta es Vendedor',
    array_column($doc['columnas'], 'titulo') === ['Fecha', 'Documento', 'Tipo', 'Cliente', 'Forma de pago', 'Vendedor', 'Estado', 'Base', 'ITBIS', 'Total']
    && array_column($doc['columnas'], 'campo') === ['fecha', 'documento', 'tipo', 'cliente', 'forma_pago', 'vendedor', 'estado', 'base', 'itbis', 'total']
    && array_sum(array_column($doc['columnas'], 'ancho')) === 263
    && $doc['orientacion'] === 'L'
    && $doc['columnas'][5]['campo'] === 'vendedor' && $doc['columnas'][5]['ancho'] === 30,
    $doc
);
wa_chk(
    'documento: los anchos de siempre y el dinero a la derecha',
    array_column($doc['columnas'], 'ancho') === [19, 30, 12, 52, 23, 30, 26, 24, 22, 25]
    && array_column(array_slice($doc['columnas'], 7), 'alin') === ['R', 'R', 'R']
    && array_column(array_slice($doc['columnas'], 7), 'dinero') === [true, true, true]
    && count(array_filter(array_slice($doc['columnas'], 0, 7), static fn(array $c): bool => isset($c['dinero']) || isset($c['alin']))) === 0,
    $doc['columnas']
);

$ven = ReporteVentasSalida::columnas('vendedor');
wa_chk(
    'vendedor: etiqueta, Docs., Base, ITBIS, Total, % total; 195 mm; vertical',
    array_column($ven['columnas'], 'titulo') === ['Vendedor', 'Docs.', 'Base', 'ITBIS', 'Total', '% total']
    && array_column($ven['columnas'], 'campo') === ['etiqueta', 'cantidad', 'base', 'itbis', 'total', 'porcentaje']
    && array_column($ven['columnas'], 'ancho') === [77, 18, 28, 26, 30, 16]
    && array_sum(array_column($ven['columnas'], 'ancho')) === 195
    && $ven['orientacion'] === 'P',
    $ven
);
$cli = ReporteVentasSalida::columnas('cliente');
wa_chk(
    'cliente: con RNC',
    array_column($cli['columnas'], 'titulo') === ['Cliente', 'RNC', 'Docs.', 'Base', 'ITBIS', 'Total', '% total']
    && array_column($cli['columnas'], 'campo') === ['etiqueta', 'cliente_rnc', 'cantidad', 'base', 'itbis', 'total', 'porcentaje']
    && array_column($cli['columnas'], 'ancho') === [55, 22, 18, 28, 26, 30, 16]
    && $cli['orientacion'] === 'P',
    $cli
);
foreach (['producto' => 'Producto', 'categoria' => 'Categoría'] as $vistaDeLinea => $tituloDeLinea) {
    $porLinea = ReporteVentasSalida::columnas($vistaDeLinea);
    wa_chk(
        "{$vistaDeLinea}: etiqueta, Unidades antes de Docs., Base, ITBIS, Total, % total; el primer ancho cede 18 mm para Unidades; 195 mm; vertical",
        array_column($porLinea['columnas'], 'titulo') === [$tituloDeLinea, 'Unidades', 'Docs.', 'Base', 'ITBIS', 'Total', '% total']
        && array_column($porLinea['columnas'], 'campo') === ['etiqueta', 'unidades', 'cantidad', 'base', 'itbis', 'total', 'porcentaje']
        && array_column($porLinea['columnas'], 'ancho') === [59, 18, 18, 28, 26, 30, 16]
        && array_sum(array_column($porLinea['columnas'], 'ancho')) === 195
        && $porLinea['orientacion'] === 'P'
        // Unidades es un numero a la derecha, no dinero: no lleva dos decimales fijos.
        && ($porLinea['columnas'][1]['alin'] ?? null) === 'R' && empty($porLinea['columnas'][1]['dinero']),
        $porLinea
    );
}
$todasBien = true;
$detalle = [];
foreach (RV_VISTAS_AGRUPADAS as $vista) {
    $c = ReporteVentasSalida::columnas($vista);
    $dinero = array_column(array_filter($c['columnas'], static fn(array $col): bool => !empty($col['dinero'])), 'campo');
    $bien = $c['columnas'][0]['titulo'] === ReporteVentasSalida::etiquetaGrupo($vista)
        && array_sum(array_column($c['columnas'], 'ancho')) === 195
        && $c['orientacion'] === 'P'
        && $dinero === ['base', 'itbis', 'total'];
    $detalle[$vista] = $bien;
    $todasBien = $todasBien && $bien;
}
wa_chk('las once vistas agrupadas: titulo de la primera columna, 195 mm, vertical y tres columnas de dinero', $todasBien, $detalle);
[, $errorColumnas] = rv_intenta(static fn() => ReporteVentasSalida::columnas('nada'));
wa_chk('columnas de una vista que no existe: error', $errorColumnas instanceof InvalidArgumentException);

// ---------------------------------------------------------------------------
echo "\n== Filtros, informativos y porcentaje ==\n";

wa_chk('filtros del encabezado', ReporteVentasSalida::encabezadoFiltros([
    'vendedor' => ['valor' => 'usr:2', 'etiqueta' => 'Ana Pérez'],
    'caja'     => ['valor' => '2', 'etiqueta' => 'Caja 2'],
]) === 'Filtros: Vendedor Ana Pérez · Caja Caja 2' && ReporteVentasSalida::encabezadoFiltros([]) === '');
wa_chk('filtros del encabezado: los cinco, en el orden de los filtros aunque lleguen revueltos', ReporteVentasSalida::encabezadoFiltros([
    'caja'       => ['valor' => '2', 'etiqueta' => 'Caja 2'],
    'tipo'       => ['valor' => 'E31', 'etiqueta' => 'E31 · Crédito fiscal'],
    'forma_pago' => ['valor' => '2', 'etiqueta' => 'Crédito'],
    'vendedor'   => ['valor' => 'sin', 'etiqueta' => 'Sin vendedor'],
    'cliente'    => ['valor' => '1', 'etiqueta' => 'Ferretería Alfa SRL'],
]) === 'Filtros: Cliente Ferretería Alfa SRL · Vendedor Sin vendedor · Forma de pago Crédito · Tipo E31 · Crédito fiscal · Caja Caja 2');
wa_chk('filtros del encabezado: un filtro que no es de los cinco no se nombra', ReporteVentasSalida::encabezadoFiltros([
    'otro' => ['valor' => 'x', 'etiqueta' => 'X'],
]) === '');

wa_chk('lineas informativas', ReporteVentasSalida::lineasInformativas(['devoluciones' => 413.0, 'descuentos' => 150.0])
    === [['Devoluciones (ya restadas del total)', 413.0], ['Descuentos (ya descontados)', 150.0]]);
wa_chk('lineas informativas: siempre numeros, tambien con enteros o sin los campos', ReporteVentasSalida::lineasInformativas(['devoluciones' => 0, 'descuentos' => 25])
    === [['Devoluciones (ya restadas del total)', 0.0], ['Descuentos (ya descontados)', 25.0]]
    && ReporteVentasSalida::lineasInformativas([]) === [['Devoluciones (ya restadas del total)', 0.0], ['Descuentos (ya descontados)', 0.0]]);

$filasPorcentaje = [['clave' => 'a', 'total' => 5117.40], ['clave' => 'b', 'total' => -500.00], ['clave' => 'c', 'total' => 0.0]];
$conPorcentaje = ReporteVentasSalida::conPorcentaje($filasPorcentaje, 13143.40);
wa_chk(
    '% total: 5117.40 de 13143.40 es 38.9%, una nota de credito sale en negativo y cada fila conserva lo suyo',
    array_column($conPorcentaje, 'porcentaje') === ['38.9%', '-3.8%', '0.0%']
    && array_column($conPorcentaje, 'total') === [5117.40, -500.00, 0.0]
    && array_column($conPorcentaje, 'clave') === ['a', 'b', 'c'],
    $conPorcentaje
);
wa_chk(
    '% total: sin total general no hay porcentaje',
    array_column(ReporteVentasSalida::conPorcentaje($filasPorcentaje, 0.0), 'porcentaje') === ['', '', '']
    && ReporteVentasSalida::conPorcentaje([], 100.0) === []
);

// ---------------------------------------------------------------------------
echo "\n== Notas al pie ==\n";

$notaBase = 'Incluye facturas de venta (E31, E32, E44, E45, E46) y facturas simples. Las notas de crédito (E34) '
    . 'restan y las de débito (E33) suman. No entran compras ni gastos (E41, E43, E47) ni los comprobantes '
    . 'rechazados por la DGII. No es un formato de envío a la DGII.';
$notasVendedor = ReporteVentasSalida::notas('vendedor');
wa_chk('notas: la primera es la de siempre, palabra por palabra', $notasVendedor[0] === $notaBase, $notasVendedor);
wa_chk(
    'notas: en toda vista, un parrafo dice que los descuentos se suman como los muestra cada documento (con el ITBIS adentro en el POS)',
    (static function (): bool {
        foreach (array_merge(['documento'], RV_VISTAS_AGRUPADAS) as $vista) {
            $notas = ReporteVentasSalida::notas($vista);
            $parrafoDescuentos = $notas[1] ?? '';
            if (!str_contains($parrafoDescuentos, 'descuentos') || !str_contains($parrafoDescuentos, 'ITBIS') || !str_contains($parrafoDescuentos, 'POS')) {
                return false;
            }
        }
        return true;
    })(),
    array_map(static fn(string $v): array => ReporteVentasSalida::notas($v), ['documento', 'tipo'])
);
wa_chk(
    'notas: «Sin hora registrada» y el reloj solo en la vista por hora',
    count(ReporteVentasSalida::notas('hora')) === 3 && str_contains(ReporteVentasSalida::notas('hora')[2], 'Sin hora registrada')
    // La fecha del reloj que dice la nota es la que el modelo usa para avisar (ReporteVentasModel::RELOJ_CORREGIDO_DESDE).
    && str_contains(ReporteVentasSalida::notas('hora')[2], date('d/m/Y', strtotime(ReporteVentasModel::RELOJ_CORREGIDO_DESDE)))
    && count($notasVendedor) === 2 && !str_contains(implode("\n", $notasVendedor), 'Sin hora registrada')
    && count(ReporteVentasSalida::notas('documento')) === 2,
    ReporteVentasSalida::notas('hora')
);
$notasProducto = ReporteVentasSalida::notas('producto');
$notasCategoria = ReporteVentasSalida::notas('categoria');
$filasDeCuadre = ['Línea libre (sin producto)', 'Notas de crédito sin producto', 'Documentos sin líneas guardadas', 'Ajustes y otros cargos'];
wa_chk(
    'notas: producto y categoría traen, después de las de siempre, un párrafo que nombra las cuatro filas de cuadre',
    count($notasProducto) === 3 && $notasProducto === $notasCategoria
    && $notasProducto[0] === $notaBase && $notasProducto[1] === $notasVendedor[1]
    && count(array_filter($filasDeCuadre, static fn(string $fila): bool => str_contains($notasProducto[2] ?? '', $fila))) === 4,
    $notasProducto
);
wa_chk(
    'notas: ese párrafo dice que el producto y la categoría son los de hoy y que un documento con varios productos cuenta en la fila de cada uno',
    str_contains($notasProducto[2] ?? '', 'son los de hoy') && str_contains($notasProducto[2] ?? '', 'varios productos o categorías')
    && str_contains($notasProducto[2] ?? '', 'una sola vez'),
    $notasProducto[2] ?? null
);
wa_chk(
    'notas: las filas de cuadre solo se explican en las vistas por línea',
    (static function () use ($filasDeCuadre): bool {
        foreach (array_merge(['documento'], array_diff(RV_VISTAS_AGRUPADAS, ['producto', 'categoria'])) as $vista) {
            foreach ($filasDeCuadre as $fila) {
                if (str_contains(implode("\n", ReporteVentasSalida::notas($vista)), $fila)) {
                    return false;
                }
            }
        }
        return true;
    })()
);

// ---------------------------------------------------------------------------
echo "\n== Cuerpo del JSON ==\n";

if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite: el cuerpo del JSON se arma con un reporte del modelo (php -d extension=pdo_sqlite tools/test_reporte_ventas_salida.php)\n";
} else {
    $modelo = static fn(?PDO $pdo = null): ReporteVentasModel => new ReporteVentasModel($pdo ?? reporteVentasSqlite());

    $sinFiltros = $modelo()->reporte(RV_DESDE, RV_HASTA, 'vendedor');
    $cuerpo = ReporteVentasSalida::cuerpoJson($sinFiltros, RV_DESDE, RV_HASTA, 'vendedor');
    $json = (string) json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    wa_chk(
        'JSON: las claves en su orden',
        array_keys($cuerpo) === ['desde', 'hasta', 'agrupar', 'filtros', 'totales', 'advertencias', 'filas']
        && $cuerpo['desde'] === RV_DESDE && $cuerpo['hasta'] === RV_HASTA && $cuerpo['agrupar'] === 'vendedor',
        array_keys($cuerpo)
    );
    wa_chk('JSON: sin filtros, filtros sale como {} y no como []', str_contains($json, '"filtros":{}') && !str_contains($json, '"filtros":[]'), $json);
    wa_chk(
        'JSON: totales, advertencias y filas son los del reporte',
        $cuerpo['totales'] === $sinFiltros['totales'] && $cuerpo['advertencias'] === $sinFiltros['advertencias'] && $cuerpo['filas'] === $sinFiltros['filas']
        && array_keys($cuerpo['totales']) === ['cantidad', 'base', 'itbis', 'total', 'devoluciones', 'descuentos'],
        $cuerpo['totales']
    );

    $conFiltro = $modelo()->reporte(RV_DESDE, RV_HASTA, 'vendedor', ['caja' => '2']);
    $jsonConFiltro = (string) json_encode(ReporteVentasSalida::cuerpoJson($conFiltro, RV_DESDE, RV_HASTA, 'vendedor'), JSON_UNESCAPED_UNICODE);
    wa_chk(
        'JSON: con un filtro, filtros es un objeto con su valor y su etiqueta',
        str_contains($jsonConFiltro, '"filtros":{"caja":{"valor":"2","etiqueta":"Caja 2"}}'),
        $jsonConFiltro
    );

    $vacio = $modelo()->reporte('2030-01-01', '2030-01-02', 'vendedor');
    $jsonVacio = (string) json_encode(ReporteVentasSalida::cuerpoJson($vacio, '2030-01-01', '2030-01-02', 'vendedor'), JSON_UNESCAPED_UNICODE);
    wa_chk('JSON: un rango sin ventas sale con "filas":[] y "filtros":{}', str_contains($jsonVacio, '"filas":[]') && str_contains($jsonVacio, '"filtros":{}'), $jsonVacio);
}

// ---------------------------------------------------------------------------
echo "\n== PDF y Excel ==\n";

if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite: el PDF y el Excel se arman con un reporte del modelo (php -d extension=pdo_sqlite tools/test_reporte_ventas_salida.php)\n";
} else {
    $emisor = ['razon_social' => 'Empresa de Prueba SRL', 'rnc' => '101000000'];
    $xlsxDe = static fn(array $reporte, string $vista, string $desde = RV_DESDE, string $hasta = RV_HASTA): string => ReporteVentasSalida::xlsx($reporte, $vista, $desde, $hasta);
    $pdfDe = static fn(array $reporte, string $vista, string $desde = RV_DESDE, string $hasta = RV_HASTA): string => ReporteVentasSalida::pdf($reporte, $vista, $desde, $hasta, $emisor);

    // -- La vista por vendedor, sin filtros.
    $vendedor = $modelo()->reporte(RV_DESDE, RV_HASTA, 'vendedor');
    $xlsx = $xlsxDe($vendedor, 'vendedor');
    $hoja = rv_hoja($xlsx);
    wa_chk(
        'xlsx: empieza con PK y el título, el rango y el encabezado son los de la vista',
        str_starts_with($xlsx, 'PK') && ($hoja[0][0] ?? null) === 'Ventas por vendedor' && ($hoja[1][0] ?? null) === 'Del 30/11/2026 al 07/12/2026'
        && ($hoja[2] ?? null) === [] && ($hoja[3] ?? null) === ['Vendedor', 'Docs.', 'Base', 'ITBIS', 'Total', '% total'],
        array_slice($hoja, 0, 5)
    );
    $iTotal = rv_fila_que_empieza_con($hoja, 'TOTAL');
    wa_chk(
        'xlsx: TOTAL y, justo debajo, las dos líneas informativas con su monto en la columna Total',
        $iTotal !== null
        && (int) $hoja[$iTotal][1] === 12 && (float) $hoja[$iTotal][2] === 12450.0 && (float) $hoja[$iTotal][3] === 693.0
        && (float) $hoja[$iTotal][4] === 13143.4 && $hoja[$iTotal][5] === '100%'
        && ($hoja[$iTotal + 1][0] ?? null) === 'Devoluciones (ya restadas del total)' && (float) ($hoja[$iTotal + 1][4] ?? 0) === 413.0
        && ($hoja[$iTotal + 2][0] ?? null) === 'Descuentos (ya descontados)' && (float) ($hoja[$iTotal + 2][4] ?? 0) === 150.0,
        $iTotal === null ? $hoja : array_slice($hoja, $iTotal, 3)
    );
    wa_chk(
        'xlsx: después de las líneas informativas, una fila en blanco, las advertencias y cada nota en su fila',
        $iTotal !== null && array_slice($hoja, $iTotal + 3) === array_merge(
            [[]],
            array_map(static fn(string $a): array => [$a], $vendedor['advertencias']),
            array_map(static fn(string $n): array => [$n], ReporteVentasSalida::notas('vendedor'))
        ) && $vendedor['advertencias'] !== [],
        $iTotal === null ? $hoja : array_slice($hoja, $iTotal + 3)
    );
    wa_chk(
        'xlsx: sin filtros no hay fila «Filtros:» y el encabezado queda congelado con las 4 filas de arriba',
        rv_fila_que_empieza_con($hoja, 'Filtros: Caja Caja 2') === null && count(array_filter($hoja, static fn(array $f): bool => str_starts_with($f[0] ?? '', 'Filtros:'))) === 0
        && str_contains(rv_hoja_xml($xlsx), 'ySplit="4"'),
        array_slice($hoja, 0, 5)
    );

    $conFiltro = $modelo()->reporte(RV_DESDE, RV_HASTA, 'vendedor', ['caja' => '2']);
    $xlsxFiltrado = $xlsxDe($conFiltro, 'vendedor');
    $hojaFiltrada = rv_hoja($xlsxFiltrado);
    wa_chk(
        'xlsx: con ["caja"=>"2"] hay «Filtros: Caja Caja 2» entre el rango y el encabezado, y se congelan 5 filas',
        ($hojaFiltrada[2][0] ?? null) === 'Filtros: Caja Caja 2' && ($hojaFiltrada[3] ?? null) === [] && ($hojaFiltrada[4][0] ?? null) === 'Vendedor'
        && str_contains(rv_hoja_xml($xlsxFiltrado), 'ySplit="5"'),
        array_slice($hojaFiltrada, 0, 6)
    );

    $textos = rv_pdf_textos($pdfDe($vendedor, 'vendedor'));
    $pdf = $pdfDe($vendedor, 'vendedor');
    wa_chk(
        'pdf: empieza con %PDF y trae las dos líneas informativas con su monto',
        str_starts_with($pdf, '%PDF') && rv_pdf_dice($textos, 'Devoluciones (ya restadas del total)') && rv_pdf_dice($textos, 'Descuentos (ya descontados)')
        && rv_pdf_dice($textos, '413.00') && rv_pdf_dice($textos, '150.00'),
        $textos
    );
    wa_chk(
        'pdf: el membrete del emisor, el rótulo, el rango, el total y las notas',
        rv_pdf_dice($textos, 'Empresa de Prueba SRL') && rv_pdf_dice($textos, 'RNC: 101000000') && rv_pdf_dice($textos, 'Ventas por vendedor')
        && rv_pdf_dice($textos, 'Del 30/11/2026 al 07/12/2026') && rv_pdf_dice($textos, 'TOTAL (12 doc.)') && rv_pdf_dice($textos, '13,143.40')
        && rv_pdf_dice($textos, 'Incluye facturas de venta (E31') && rv_pdf_dice($textos, 'Los descuentos se suman tal como'),
        $textos
    );
    $orden = array_map(static fn(string $s): int|false => strpos($textos, mb_convert_encoding($s, 'Windows-1252', 'UTF-8')), [
        'TOTAL (12 doc.)', 'Devoluciones (ya restadas del total)', 'Descuentos (ya descontados)', '1 documento(s) sin líneas', 'Incluye facturas de venta (E31',
    ]);
    wa_chk('pdf: en el orden TOTAL, líneas informativas, advertencias y notas', !in_array(false, $orden, true) && $orden === array_values(array_unique($orden)) && $orden === (static function (array $o): array { sort($o); return $o; })($orden), $orden);
    wa_chk('pdf: sin filtros no dice «Filtros:»', !rv_pdf_dice($textos, 'Filtros:'));
    $pdfFiltrado = $pdfDe($modelo()->reporte(RV_DESDE, RV_HASTA, 'vendedor', ['vendedor' => 'usr:2']), 'vendedor');
    wa_chk('pdf: filtrado, el encabezado dice «Filtros: Vendedor Ana Pérez»', rv_pdf_dice(rv_pdf_textos($pdfFiltrado), 'Filtros: Vendedor Ana Pérez'), rv_pdf_textos($pdfFiltrado));

    // La posicion (en puntos; 1 mm = 2.8346 pt; y crece hacia arriba): no hay visor de PDF aqui, asi que el diseno se
    // comprueba sobre el flujo. La tabla de vendedor mide 77+18+28+26 = 149 mm antes de la columna Total y esta mide 30.
    $yFiltros = rv_pdf_pos($pdfFiltrado, 'Filtros: Vendedor Ana Pérez')[1] ?? null;
    $yBanda = rv_pdf_pos($pdfFiltrado, 'Docs.')[1] ?? null;
    wa_chk('pdf: la línea de filtros queda sobre la banda de columnas', $yFiltros !== null && $yBanda !== null && $yFiltros > $yBanda, [$yFiltros, $yBanda]);
    $inicioTotal = (10 + 149) * 2.8346;
    $finTotal = (10 + 149 + 30) * 2.8346;
    $posTotal = rv_pdf_pos($pdf, 'TOTAL (12 doc.)');
    $posDevoluciones = rv_pdf_pos($pdf, '413.00');
    $posDescuentos = rv_pdf_pos($pdf, '150.00');
    $posTextoDevoluciones = rv_pdf_pos($pdf, 'Devoluciones (ya restadas del total)');
    wa_chk(
        'pdf: los montos informativos caen dentro de la columna Total, cada uno debajo del anterior, y su texto queda a la izquierda',
        $posTotal !== null && $posDevoluciones !== null && $posDescuentos !== null && $posTextoDevoluciones !== null
        && $posDevoluciones[0] >= $inicioTotal && $posDevoluciones[0] < $finTotal && $posDescuentos[0] >= $inicioTotal && $posDescuentos[0] < $finTotal
        && $posDevoluciones[1] < $posTotal[1] && $posDescuentos[1] < $posDevoluciones[1]
        && $posTextoDevoluciones[0] < $inicioTotal && abs($posTextoDevoluciones[1] - $posDevoluciones[1]) < 0.01,
        [$posTotal, $posDevoluciones, $posDescuentos, $posTextoDevoluciones, $inicioTotal, $finTotal]
    );

    // -- El detalle.
    $detalle = $modelo()->reporte(RV_DESDE, RV_HASTA, 'documento');
    $xlsxDetalle = $xlsxDe($detalle, 'documento');
    $hojaDetalle = rv_hoja($xlsxDetalle);
    $textosDetalle = rv_pdf_textos($pdfDe($detalle, 'documento'));
    wa_chk(
        'detalle: el PDF y el Excel dicen Vendedor y no Usuario',
        ($hojaDetalle[3] ?? null) === ['Fecha', 'Documento', 'Tipo', 'Cliente', 'Forma de pago', 'Vendedor', 'Estado', 'Base', 'ITBIS', 'Total']
        && rv_pdf_dice($textosDetalle, 'Vendedor') && !rv_pdf_dice($textosDetalle, 'Usuario')
        && rv_pdf_dice($textosDetalle, 'Carla Cajera') && rv_pdf_dice($textosDetalle, 'Luis Gómez'),
        [$hojaDetalle[3] ?? null, $textosDetalle]
    );
    wa_chk(
        'detalle xlsx: la fecha como DD/MM/AAAA, el vendedor en su columna y el dinero como número',
        array_slice($hojaDetalle[4] ?? [], 0, 7) === ['30/11/2026', 'E310000000001', 'E31', 'Ferretería Alfa SRL', 'Contado', 'Luis Gómez', 'ACEPTADO']
        && array_map('floatval', array_slice($hojaDetalle[4] ?? [], 7)) === [1500.0, 90.0, 1590.0]
        && preg_match('/<c r="H5" s="2"><v>1500<\/v><\/c>/', rv_hoja_xml($xlsxDetalle)) === 1,
        $hojaDetalle[4] ?? null
    );
    $filaNota = null;
    foreach ($hojaDetalle as $fila) {
        if (($fila[1] ?? null) === 'E340000000006') {
            $filaNota = $fila;
        }
    }
    wa_chk('detalle xlsx: una nota de crédito sale como número negativo', $filaNota !== null && (float) $filaNota[9] === -236.0 && $filaNota[2] === 'E34', $filaNota);
    $iTotalDetalle = rv_fila_que_empieza_con($hojaDetalle, 'TOTAL');
    wa_chk(
        'detalle xlsx: sus líneas informativas llevan el monto en la columna Total (la décima)',
        $iTotalDetalle !== null && (float) $hojaDetalle[$iTotalDetalle][9] === 13143.4
        && ($hojaDetalle[$iTotalDetalle + 1][0] ?? null) === 'Devoluciones (ya restadas del total)' && (float) ($hojaDetalle[$iTotalDetalle + 1][9] ?? 0) === 413.0
        && ($hojaDetalle[$iTotalDetalle + 2][0] ?? null) === 'Descuentos (ya descontados)' && (float) ($hojaDetalle[$iTotalDetalle + 2][9] ?? 0) === 150.0,
        $iTotalDetalle === null ? null : array_slice($hojaDetalle, $iTotalDetalle, 3)
    );

    // -- Las vistas por línea: Unidades antes de Docs., y las filas de cuadre salen como cualquier otra fila.
    $producto = $modelo()->reporte(RV_DESDE, RV_HASTA, 'producto');
    $xlsxProducto = $xlsxDe($producto, 'producto');
    $hojaProducto = rv_hoja($xlsxProducto);
    $iTotalProducto = rv_fila_que_empieza_con($hojaProducto, 'TOTAL');
    $filasProducto = $iTotalProducto === null ? [] : array_slice($hojaProducto, 4, $iTotalProducto - 5);
    wa_chk(
        'producto xlsx: rótulo, rango y encabezado con Unidades antes de Docs.',
        ($hojaProducto[0][0] ?? null) === 'Ventas por producto' && ($hojaProducto[1][0] ?? null) === 'Del 30/11/2026 al 07/12/2026'
        && ($hojaProducto[3] ?? null) === ['Producto', 'Unidades', 'Docs.', 'Base', 'ITBIS', 'Total', '% total'],
        array_slice($hojaProducto, 0, 5)
    );
    wa_chk(
        'producto xlsx: una fila por producto y las cuatro de cuadre, en el orden del modelo, con las unidades como número',
        array_column($filasProducto, 0) === [
            'Documentos sin líneas guardadas', 'Arroz selecto', 'Aceite 1 L', 'Martillo', 'Servicio técnico',
            'Línea libre (sin producto)', 'Ajustes y otros cargos', 'Notas de crédito sin producto',
        ]
        && array_map('floatval', array_column($filasProducto, 1)) === [0.0, 34.0, 24.0, 3.0, 1.0, 2.0, 0.0, -2.0]
        && preg_match('/<c r="B6"><v>34<\/v><\/c>/', rv_hoja_xml($xlsxProducto)) === 1,
        $filasProducto
    );
    $iNotaSinProducto = rv_fila_que_empieza_con($hojaProducto, 'Notas de crédito sin producto');
    $filaNotaSinProducto = $iNotaSinProducto === null ? [] : $hojaProducto[$iNotaSinProducto];
    wa_chk(
        'producto xlsx: «Notas de crédito sin producto» lleva -2 en Unidades, 1 documento y su dinero en negativo',
        $iNotaSinProducto !== null && (float) $filaNotaSinProducto[1] === -2.0 && (int) $filaNotaSinProducto[2] === 1
        && (float) $filaNotaSinProducto[3] === -200.0 && (float) $filaNotaSinProducto[4] === -36.0 && (float) $filaNotaSinProducto[5] === -236.0,
        $filaNotaSinProducto
    );
    wa_chk(
        'producto xlsx: el TOTAL son los totales (Unidades en blanco: sumar kilos con piezas no dice nada) y las filas suman el TOTAL al centavo',
        $iTotalProducto !== null
        && $hojaProducto[$iTotalProducto][1] === '' && (int) $hojaProducto[$iTotalProducto][2] === 12
        && (float) $hojaProducto[$iTotalProducto][3] === 12450.0 && (float) $hojaProducto[$iTotalProducto][4] === 693.0
        && (float) $hojaProducto[$iTotalProducto][5] === 13143.4 && $hojaProducto[$iTotalProducto][6] === '100%'
        && round(array_sum(array_map('floatval', array_column($filasProducto, 3))), 2) === 12450.0
        && round(array_sum(array_map('floatval', array_column($filasProducto, 4))), 2) === 693.0
        && round(array_sum(array_map('floatval', array_column($filasProducto, 5))), 2) === 13143.4,
        $iTotalProducto === null ? $hojaProducto : [$hojaProducto[$iTotalProducto], $filasProducto]
    );
    wa_chk(
        'producto xlsx: bajo el TOTAL, las líneas informativas con su monto en la columna Total (la sexta) y después, las advertencias y las notas con la de las filas de cuadre',
        $iTotalProducto !== null
        && ($hojaProducto[$iTotalProducto + 1][0] ?? null) === 'Devoluciones (ya restadas del total)' && (float) ($hojaProducto[$iTotalProducto + 1][5] ?? 0) === 413.0
        && ($hojaProducto[$iTotalProducto + 2][0] ?? null) === 'Descuentos (ya descontados)' && (float) ($hojaProducto[$iTotalProducto + 2][5] ?? 0) === 150.0
        && array_slice($hojaProducto, $iTotalProducto + 3) === array_merge(
            [[]],
            array_map(static fn(string $a): array => [$a], $producto['advertencias']),
            array_map(static fn(string $n): array => [$n], ReporteVentasSalida::notas('producto'))
        ),
        $iTotalProducto === null ? $hojaProducto : array_slice($hojaProducto, $iTotalProducto)
    );
    // Los rótulos de las filas de cuadre que dice la nota son los que el modelo pone en sus filas (no se copian a ojo).
    $etiquetasDelModelo = array_column(array_filter($producto['filas'], static fn(array $f): bool => in_array($f['clave'], ['libre', 'nc_sin_producto', 'sin_lineas', 'ajustes'], true)), 'etiqueta');
    wa_chk(
        'notas de producto: nombran las cuatro filas de cuadre con el rótulo que el modelo les pone',
        count($etiquetasDelModelo) === 4 && count(array_filter($etiquetasDelModelo, static fn(string $e): bool => str_contains(ReporteVentasSalida::notas('producto')[2] ?? '', $e))) === 4,
        [$etiquetasDelModelo, ReporteVentasSalida::notas('producto')[2] ?? null]
    );

    $pdfProducto = $pdfDe($producto, 'producto');
    $textosProducto = rv_pdf_textos($pdfProducto);
    wa_chk(
        'producto pdf: el rótulo, la columna Unidades, las cuatro filas de cuadre, el TOTAL y el párrafo de las notas',
        str_starts_with($pdfProducto, '%PDF') && rv_pdf_dice($textosProducto, 'Ventas por producto') && rv_pdf_linea($textosProducto, 'Unidades')
        && rv_pdf_linea($textosProducto, 'Línea libre (sin producto)') && rv_pdf_linea($textosProducto, 'Notas de crédito sin producto')
        && rv_pdf_linea($textosProducto, 'Documentos sin líneas guardadas') && rv_pdf_linea($textosProducto, 'Ajustes y otros cargos')
        && rv_pdf_dice($textosProducto, 'TOTAL (12 doc.)') && rv_pdf_dice($textosProducto, '13,143.40')
        && rv_pdf_dice($textosProducto, mb_substr(ReporteVentasSalida::notas('producto')[2] ?? '#', 0, 40)),
        $textosProducto
    );
    wa_chk(
        'producto pdf: las unidades salen sin ceros de más (34, 24 y -2), no 34.000 ni 34.00',
        rv_pdf_linea($textosProducto, '34') && rv_pdf_linea($textosProducto, '24') && rv_pdf_linea($textosProducto, '-2')
        && !rv_pdf_linea($textosProducto, '34.000') && !rv_pdf_linea($textosProducto, '34.00') && !rv_pdf_linea($textosProducto, '-2.000'),
        $textosProducto
    );

    $categoria = $modelo()->reporte(RV_DESDE, RV_HASTA, 'categoria');
    $hojaCategoria = rv_hoja($xlsxDe($categoria, 'categoria'));
    $iTotalCategoria = rv_fila_que_empieza_con($hojaCategoria, 'TOTAL');
    $iSinCategoria = rv_fila_que_empieza_con($hojaCategoria, 'Sin categoría');
    wa_chk(
        'categoria xlsx: rótulo, encabezado, la fila «Sin categoría» con su unidad y el TOTAL son los totales',
        ($hojaCategoria[0][0] ?? null) === 'Ventas por categoría' && ($hojaCategoria[3] ?? null) === ['Categoría', 'Unidades', 'Docs.', 'Base', 'ITBIS', 'Total', '% total']
        && $iSinCategoria !== null && (float) $hojaCategoria[$iSinCategoria][1] === 1.0 && (float) $hojaCategoria[$iSinCategoria][5] === 708.0
        && $iTotalCategoria !== null && (int) $hojaCategoria[$iTotalCategoria][2] === 12 && (float) $hojaCategoria[$iTotalCategoria][3] === 12450.0
        && (float) $hojaCategoria[$iTotalCategoria][4] === 693.0 && (float) $hojaCategoria[$iTotalCategoria][5] === 13143.4,
        $iTotalCategoria === null ? $hojaCategoria : [$iSinCategoria === null ? null : $hojaCategoria[$iSinCategoria], $hojaCategoria[$iTotalCategoria]]
    );
    $textosCategoria = rv_pdf_textos($pdfDe($categoria, 'categoria'));
    wa_chk(
        'categoria pdf: el rótulo, la columna Unidades, «Sin categoría» y las filas de cuadre',
        rv_pdf_dice($textosCategoria, 'Ventas por categoría') && rv_pdf_linea($textosCategoria, 'Unidades') && rv_pdf_linea($textosCategoria, 'Sin categoría')
        && rv_pdf_linea($textosCategoria, 'Línea libre (sin producto)') && rv_pdf_linea($textosCategoria, 'Notas de crédito sin producto'),
        $textosCategoria
    );

    // -- Review Focus 2: las unidades son decimales (factura_items.quantity es DECIMAL(12,3)) y salen igual en las dos salidas.
    $pdoDecimal = reporteVentasSqlite();
    $pdoDecimal->exec('UPDATE factura_items SET quantity = 2.5 WHERE factura_id = 1 AND product_id = 1');
    $productoDecimal = $modelo($pdoDecimal)->reporte(RV_DESDE, RV_HASTA, 'producto');
    $hojaDecimal = rv_hoja($xlsxDe($productoDecimal, 'producto'));
    $iArroz = rv_fila_que_empieza_con($hojaDecimal, 'Arroz selecto');
    $pdfDecimal = $pdfDe($productoDecimal, 'producto');
    $textosDecimal = rv_pdf_textos($pdfDecimal);
    $posUnidades = rv_pdf_pos($pdfDecimal, '26.5');
    $inicioUnidades = (10 + 59) * 2.8346;       // la columna Unidades va despues de los 59 mm de la primera
    $finUnidades = (10 + 59 + 18) * 2.8346;
    wa_chk(
        'producto con 2.5 unidades: 26.5 en el Excel (número) y en el PDF (dentro de la columna Unidades), no 26 ni 27',
        $iArroz !== null && $hojaDecimal[$iArroz][1] === '26.5'
        && rv_pdf_linea($textosDecimal, '26.5') && !rv_pdf_linea($textosDecimal, '26') && !rv_pdf_linea($textosDecimal, '27')
        && $posUnidades !== null && $posUnidades[0] >= $inicioUnidades && $posUnidades[0] < $finUnidades,
        [$iArroz === null ? null : $hojaDecimal[$iArroz], $posUnidades, $inicioUnidades, $finUnidades]
    );

    // -- Todas las vistas se exportan, en las dos salidas.
    $exportan = [];
    foreach (array_merge(['documento'], RV_VISTAS_AGRUPADAS) as $vista) {
        $reporte = $modelo()->reporte(RV_DESDE, RV_HASTA, $vista);
        $hojaVista = rv_hoja($xlsxDe($reporte, $vista));
        $iT = rv_fila_que_empieza_con($hojaVista, 'TOTAL');
        $exportan[$vista] = str_starts_with($pdfDe($reporte, $vista), '%PDF') && $iT !== null
            && ($hojaVista[0][0] ?? null) === ReporteVentasSalida::rotulo($vista) && (float) $hojaVista[$iT][count($hojaVista[3]) - ($vista === 'documento' ? 1 : 2)] === 13143.4;
    }
    wa_chk('todas las vistas: PDF y Excel salen, con su rótulo y el total de la columna Total', !in_array(false, $exportan, true), $exportan);

    // -- Review Focus 1: un rango sin ventas se exporta igual.
    $vaciosBien = [];
    foreach (['documento', 'vendedor', 'hora', 'producto', 'categoria'] as $vista) {
        $reporteVacio = $modelo()->reporte('2027-01-01', '2027-01-31', $vista);
        [$salida, $error] = rv_intenta(static fn(): array => [$xlsxDe($reporteVacio, $vista, '2027-01-01', '2027-01-31'), $pdfDe($reporteVacio, $vista, '2027-01-01', '2027-01-31')]);
        $hojaVacia = $error === null ? rv_hoja($salida[0]) : [];
        $iV = rv_fila_que_empieza_con($hojaVacia, 'TOTAL');
        $vaciosBien[$vista] = $error === null && str_starts_with($salida[0], 'PK') && str_starts_with($salida[1], '%PDF')
            && ($hojaVacia[3][0] ?? null) === ReporteVentasSalida::columnas($vista)['columnas'][0]['titulo']
            && $iV !== null && (float) $hojaVacia[$iV][count($hojaVacia[3]) - ($vista === 'documento' ? 1 : 2)] === 0.0;
    }
    wa_chk('un rango sin ventas: PDF y Excel salen igual (documento, vendedor, hora, producto y categoría), con el encabezado y un TOTAL en 0', !in_array(false, $vaciosBien, true), $vaciosBien);

    // -- Review Focus 3: nombres con comillas, &, <, € y emoji no rompen ni el Excel ni el PDF.
    $nombreRaro = 'Ferretería "Alfa" & Hijos <SRL> € 😀';
    $pdoRaro = reporteVentasSqlite();
    $pdoRaro->prepare('UPDATE clients SET company_name = ? WHERE id = 1')->execute([$nombreRaro]);
    $porCliente = $modelo($pdoRaro)->reporte(RV_DESDE, RV_HASTA, 'cliente');
    $xlsxRaro = $xlsxDe($porCliente, 'cliente');
    $hojaRara = rv_hoja($xlsxRaro);
    [$pdfRaro, $errorPdfRaro] = rv_intenta(static fn(): string => $pdfDe($porCliente, 'cliente'));
    wa_chk(
        'nombre con comillas, &, <, € y emoji: el xlsx se lee como XML y la celda dice el nombre tal cual; el PDF sale',
        $hojaRara !== [] && in_array($nombreRaro, array_column($hojaRara, 0), true) && $errorPdfRaro === null && str_starts_with((string) $pdfRaro, '%PDF'),
        [array_column($hojaRara, 0), $errorPdfRaro === null ? null : $errorPdfRaro->getMessage()]
    );
    // Lo mismo con el nombre de un producto y el de una categoría, que ahora tambien son filas.
    $pdoRaroLinea = reporteVentasSqlite();
    $pdoRaroLinea->prepare('UPDATE products SET nombre = ? WHERE id = 1')->execute([$nombreRaro]);
    $pdoRaroLinea->prepare('UPDATE categories SET nombre = ? WHERE id = 1')->execute([$nombreRaro]);
    $rarosBien = [];
    foreach (['producto', 'categoria'] as $vista) {
        $reporteRaro = $modelo($pdoRaroLinea)->reporte(RV_DESDE, RV_HASTA, $vista);
        [$salidaRara, $errorRaro] = rv_intenta(static fn(): array => [$xlsxDe($reporteRaro, $vista), $pdfDe($reporteRaro, $vista)]);
        $rarosBien[$vista] = $errorRaro === null && in_array($nombreRaro, array_column(rv_hoja($salidaRara[0]), 0), true) && str_starts_with($salidaRara[1], '%PDF');
    }
    wa_chk('producto y categoría con comillas, &, <, € y emoji: el xlsx se lee como XML con el nombre tal cual y el PDF sale', !in_array(false, $rarosBien, true), $rarosBien);

    // -- Revisión final: FPDF escribe sus fuentes en WinAnsi (Windows-1252): el guion largo de «14:00–14:59», las comillas
    //    curvas, el euro y los puntos suspensivos tienen su lugar ahí y no pueden salir como «?» (en ISO-8859-1 no caben).
    $horaPdf = rv_pdf_textos($pdfDe($modelo()->reporte(RV_DESDE, RV_HASTA, 'hora'), 'hora'));
    wa_chk(
        'hora pdf: cada franja lleva su guion largo («14:00–14:59») y no un signo de interrogación',
        rv_pdf_linea($horaPdf, '14:00–14:59') && rv_pdf_linea($horaPdf, '23:00–23:59') && rv_pdf_linea($horaPdf, '00:00–00:59')
        && !str_contains($horaPdf, '14:00?14:59'),
        $horaPdf
    );
    $nombreTipografico = 'Té “Verde” – 5 € …';
    $pdoTipografico = reporteVentasSqlite();
    $pdoTipografico->prepare('UPDATE products SET nombre = ? WHERE id = 1')->execute([$nombreTipografico]);
    $tipograficoPdf = rv_pdf_textos($pdfDe($modelo($pdoTipografico)->reporte(RV_DESDE, RV_HASTA, 'producto'), 'producto'));
    wa_chk(
        'producto con comillas curvas, guion largo, euro y puntos suspensivos: el PDF los imprime tal cual',
        rv_pdf_linea($tipograficoPdf, $nombreTipografico),
        $tipograficoPdf
    );
}

// ---------------------------------------------------------------------------
echo "\n== El controlador solo despacha ==\n";

$controlador = (string) file_get_contents(__DIR__ . '/../src/Controllers/reporteVentasController.php');
wa_chk(
    'controlador: lee los filtros con filtrosDesdeConsulta y entrega con ReporteVentasSalida',
    str_contains($controlador, 'ReporteVentasModel::filtrosDesdeConsulta(') && str_contains($controlador, 'ReporteVentasSalida::cuerpoJson(')
    && str_contains($controlador, 'ReporteVentasSalida::pdf(') && str_contains($controlador, 'ReporteVentasSalida::xlsx(')
    && str_contains($controlador, 'ReporteVentasSalida::nombreArchivo(')
);
wa_chk(
    'controlador: ya no define columnas, notas ni «Usuario / vendedor», ni arma el PDF o el Excel',
    !str_contains($controlador, "'ancho'") && !str_contains($controlador, "'campo'") && !str_contains($controlador, 'Usuario / vendedor')
    && !str_contains($controlador, 'new XlsxWriter') && !str_contains($controlador, 'new ReporteVentasPdf') && !str_contains($controlador, 'No es un formato de envío'),
);
wa_chk(
    'controlador: el comentario ya no dice que vendedor y usuario son lo mismo, y nombra los filtros',
    !str_contains($controlador, 'son la misma agrupacion') && str_contains($controlador, 'forma_pago') && str_contains($controlador, 'caja'),
);
wa_chk(
    'controlador: el comentario lista todas las vistas del modelo, tambien producto y categoria',
    (static function () use ($controlador): bool {
        $cabecera = substr($controlador, 0, (int) strpos($controlador, "header('Access-Control-Allow-Origin"));
        foreach (ReporteVentasModel::AGRUPACIONES as $vista) {
            if (!str_contains($cabecera, $vista)) {
                return false;
            }
        }
        return true;
    })(),
);

wa_fin();
