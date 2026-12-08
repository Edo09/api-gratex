<?php
/**
 * test_reporte_ventas_salida.php — El reporte de ventas ampliado (docs/specs/reporte-ventas-ampliado.md), la parte de
 * las exportaciones. ReporteVentasSalida es la mitad pura: las columnas, los rotulos, el encabezado de filtros, las
 * notas al pie, el porcentaje y el cuerpo del JSON, que el PDF, el Excel y el controlador comparten. Sin servidor, sin
 * MySQL y sin tocar la .env.
 *
 * Casi todo son comprobaciones puras. La del cuerpo del JSON arma su reporte con el modelo sobre SQLite en memoria
 * (tools/lib_reporte_ventas_sqlite.php): sin pdo_sqlite esa se salta y el resto corre.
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
const RV_VISTAS_AGRUPADAS = ['cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo', 'dia', 'mes', 'hora'];

/** @return array{0: mixed, 1: ?Throwable} lo que devuelve $fn y la excepcion que lanzo, si lanzo. */
function rv_intenta(callable $fn): array
{
    try {
        return [$fn(), null];
    } catch (Throwable $e) {
        return [null, $e];
    }
}

// ---------------------------------------------------------------------------
echo "== Rotulos y nombres ==\n";

wa_chk('etiquetas de grupo: las nueve vistas agrupadas', array_map([ReporteVentasSalida::class, 'etiquetaGrupo'], RV_VISTAS_AGRUPADAS) === [
    'Cliente', 'Forma de pago', 'Usuario', 'Vendedor', 'Caja', 'Tipo de comprobante', 'Día', 'Mes', 'Hora',
]);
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
    && ReporteVentasSalida::rotulo('hora') === 'Ventas por hora');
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
wa_chk('las nueve vistas agrupadas: titulo de la primera columna, 195 mm, vertical y tres columnas de dinero', $todasBien, $detalle);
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

// ---------------------------------------------------------------------------
echo "\n== Cuerpo del JSON ==\n";

if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite: el cuerpo del JSON se arma con un reporte del modelo (php -d extension=pdo_sqlite tools/test_reporte_ventas_salida.php)\n";
} else {
    $modelo = static fn(): ReporteVentasModel => new ReporteVentasModel(reporteVentasSqlite());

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

wa_fin();
