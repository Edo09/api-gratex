<?php

/**
 * ReporteVentasSalida — la mitad pura de las salidas del reporte de ventas.
 *
 * El JSON, el PDF y el Excel del controlador comparten estas definiciones para que la pantalla, el papel y la hoja
 * de cálculo digan lo mismo y en el mismo orden: las columnas de cada vista (anchos en mm, los del PDF; el xlsx los
 * convierte a su unidad), los rótulos, el nombre del archivo, el encabezado de filtros, las líneas informativas
 * bajo el total, las notas al pie, el porcentaje y el cuerpo del JSON.
 *
 * No toca la base de datos: recibe lo que devuelve ReporteVentasModel::reporte() y entrega datos o bytes, así que se
 * prueba sin servidor (tools/test_reporte_ventas_salida.php). pdf() y xlsx() arman los archivos con ReporteVentasPdf
 * (FPDF) y XlsxWriter, que se cargan al usarlos: pedir solo columnas o rótulos no los carga.
 */
class ReporteVentasSalida
{
    /** Cómo se llama cada vista agrupada: título de su primera columna y final de su rótulo. */
    private const ETIQUETAS = [
        'cliente'    => 'Cliente',
        'forma_pago' => 'Forma de pago',
        'usuario'    => 'Usuario',
        'vendedor'   => 'Vendedor',
        'caja'       => 'Caja',
        'tipo'       => 'Tipo de comprobante',
        'dia'        => 'Día',
        'mes'        => 'Mes',
        'hora'       => 'Hora',
        'producto'   => 'Producto',
        'categoria'  => 'Categoría',
    ];

    /** Las vistas que agrupan líneas de documento y no documentos: llevan la columna Unidades y su propia nota al pie. */
    private const VISTAS_DE_LINEA = ['producto', 'categoria'];

    /** Cómo se nombra cada filtro en el encabezado; el orden de esta lista es el del encabezado. */
    private const NOMBRE_FILTRO = [
        'cliente'    => 'Cliente',
        'vendedor'   => 'Vendedor',
        'forma_pago' => 'Forma de pago',
        'tipo'       => 'Tipo',
        'caja'       => 'Caja',
    ];

    /** Qué entra y qué no en el reporte: va al pie de toda vista. */
    private const NOTA_BASE = 'Incluye facturas de venta (E31, E32, E44, E45, E46) y facturas simples. Las notas de crédito (E34) '
        . 'restan y las de débito (E33) suman. No entran compras ni gastos (E41, E43, E47) ni los comprobantes '
        . 'rechazados por la DGII. No es un formato de envío a la DGII.';

    /** El monto de un descuento está en la base de precios de su documento y esa base no se guarda: se suma tal cual. */
    private const NOTA_DESCUENTOS = 'Los descuentos se suman tal como los muestra cada documento: en las ventas del POS y en las '
        . 'facturas con precios con ITBIS incluido, el monto del descuento trae el ITBIS adentro.';

    /** Solo en la vista por hora. 05/11/2026 es ReporteVentasModel::RELOJ_CORREGIDO_DESDE (la prueba los ata). */
    private const NOTA_HORA = 'Cada venta cuenta en la hora en que se guardó: la de República Dominicana desde el 05/11/2026 y, '
        . 'antes de esa fecha, la del hosting (1 o 2 horas menos). Los documentos que solo guardan la fecha, como las '
        . 'facturas simples, van a «Sin hora registrada».';

    /**
     * Solo en las vistas por línea. Los cuatro rótulos son los que ReporteVentasModel pone en las filas de cuadre (la
     * prueba los ata). Las filas suman lo mismo que el detalle: lo que no es un producto del catálogo, y la diferencia
     * entre el total de un documento y sus líneas, tienen fila propia para que nada quede fuera.
     */
    private const NOTA_LINEAS = 'Las filas suman lo mismo que el detalle. Lo que no es un producto del catálogo tiene su propia fila: '
        . '«Línea libre (sin producto)» y «Notas de crédito sin producto»; los documentos que no guardaron líneas van completos a '
        . '«Documentos sin líneas guardadas» y la diferencia entre el total de cada documento y la suma de sus líneas (redondeos y '
        . 'otros cargos), a «Ajustes y otros cargos». Producto y categoría son los de hoy, no los de la fecha de la venta. Un '
        . 'documento con varios productos o categorías cuenta en la fila de cada uno (Docs.); el TOTAL lo cuenta una sola vez.';

    /** Título de la primera columna de una vista agrupada. La vista por documento no tiene: no agrupa. */
    public static function etiquetaGrupo(string $agrupar): string
    {
        return self::ETIQUETAS[$agrupar]
            ?? throw new InvalidArgumentException("La vista '{$agrupar}' no tiene etiqueta de grupo.");
    }

    /** Título del reporte: «Ventas» el detalle, «Ventas por vendedor» (y así) las agrupadas. */
    public static function rotulo(string $agrupar): string
    {
        return $agrupar === 'documento'
            ? 'Ventas'
            : 'Ventas por ' . mb_strtolower(self::etiquetaGrupo($agrupar), 'UTF-8');
    }

    /**
     * Las columnas de la vista y la orientación de la hoja ('L' apaisada, 'P' vertical). Cada columna lleva
     * ancho (mm), titulo y campo (la clave de la fila) y, si no es texto a la izquierda, alin y dinero.
     *
     * @return array{columnas: array<int, array<string, mixed>>, orientacion: string}
     */
    public static function columnas(string $agrupar): array
    {
        if ($agrupar === 'documento') {
            // Diez columnas no caben a lo ancho de una carta: va apaisado, 263 mm útiles. Vendedor y no Usuario:
            // en el POS el usuario es el administrador que habilitó el equipo, no quien vendió.
            return [
                'columnas' => [
                    ['ancho' => 19, 'titulo' => 'Fecha',         'campo' => 'fecha'],
                    ['ancho' => 30, 'titulo' => 'Documento',     'campo' => 'documento'],
                    ['ancho' => 12, 'titulo' => 'Tipo',          'campo' => 'tipo'],
                    ['ancho' => 52, 'titulo' => 'Cliente',       'campo' => 'cliente'],
                    ['ancho' => 23, 'titulo' => 'Forma de pago', 'campo' => 'forma_pago'],
                    ['ancho' => 30, 'titulo' => 'Vendedor',      'campo' => 'vendedor'],
                    ['ancho' => 26, 'titulo' => 'Estado',        'campo' => 'estado'],
                    ['ancho' => 24, 'titulo' => 'Base',          'campo' => 'base',  'alin' => 'R', 'dinero' => true],
                    ['ancho' => 22, 'titulo' => 'ITBIS',         'campo' => 'itbis', 'alin' => 'R', 'dinero' => true],
                    ['ancho' => 25, 'titulo' => 'Total',         'campo' => 'total', 'alin' => 'R', 'dinero' => true],
                ],
                'orientacion' => 'L',
            ];
        }

        // Vertical: 195 mm útiles. El RNC solo aporta en la vista por cliente y las Unidades en las de producto y
        // categoría; las dos se pagan con el ancho de la primera columna, y Base, ITBIS, Total y % total no se mueven.
        $deLinea = in_array($agrupar, self::VISTAS_DE_LINEA, true);
        $columnas = [[
            'ancho'  => $agrupar === 'cliente' ? 55 : ($deLinea ? 59 : 77),
            'titulo' => self::etiquetaGrupo($agrupar),
            'campo'  => 'etiqueta',
        ]];
        if ($agrupar === 'cliente') {
            $columnas[] = ['ancho' => 22, 'titulo' => 'RNC', 'campo' => 'cliente_rnc'];
        }
        if ($deLinea) {
            $columnas[] = ['ancho' => 18, 'titulo' => 'Unidades', 'campo' => 'unidades', 'alin' => 'R'];
        }
        $columnas[] = ['ancho' => 18, 'titulo' => 'Docs.',   'campo' => 'cantidad',   'alin' => 'R'];
        $columnas[] = ['ancho' => 28, 'titulo' => 'Base',    'campo' => 'base',       'alin' => 'R', 'dinero' => true];
        $columnas[] = ['ancho' => 26, 'titulo' => 'ITBIS',   'campo' => 'itbis',      'alin' => 'R', 'dinero' => true];
        $columnas[] = ['ancho' => 30, 'titulo' => 'Total',   'campo' => 'total',      'alin' => 'R', 'dinero' => true];
        $columnas[] = ['ancho' => 16, 'titulo' => '% total', 'campo' => 'porcentaje', 'alin' => 'R'];
        return ['columnas' => $columnas, 'orientacion' => 'P'];
    }

    /** «Del 01/12/2026 al 07/12/2026». Las fechas llegan ya validadas como AAAA-MM-DD. */
    public static function rango(string $desde, string $hasta): string
    {
        return 'Del ' . date('d/m/Y', strtotime($desde)) . ' al ' . date('d/m/Y', strtotime($hasta));
    }

    /** Nombre del archivo descargado, sin extensión. */
    public static function nombreArchivo(string $agrupar, string $desde, string $hasta): string
    {
        return 'ventas_' . $agrupar . '_' . $desde . '_a_' . $hasta;
    }

    /**
     * «Filtros: Vendedor Ana Pérez · Caja Caja 2». Nombra los filtros activos con la etiqueta que trae el reporte
     * (`filtros`), en el orden Cliente, Vendedor, Forma de pago, Tipo, Caja. Sin filtros es ''. Un papel filtrado
     * que parece el negocio entero es un error de lectura.
     *
     * @param array<string, array{valor?: string, etiqueta?: string}> $filtros
     */
    public static function encabezadoFiltros(array $filtros): string
    {
        $partes = [];
        foreach (self::NOMBRE_FILTRO as $filtro => $nombre) {
            if (isset($filtros[$filtro])) {
                $partes[] = $nombre . ' ' . (string) ($filtros[$filtro]['etiqueta'] ?? $filtros[$filtro]['valor'] ?? '');
            }
        }
        return $partes === [] ? '' : 'Filtros: ' . implode(' · ', $partes);
    }

    /**
     * Las dos líneas informativas que van bajo el TOTAL en el PDF y en el Excel: [texto, monto]. Lo devuelto ya
     * está restado del total y lo descontado ya salió de la base: sirven para leerlas, no para sumarlas.
     *
     * @return array<int, array{0: string, 1: float}>
     */
    public static function lineasInformativas(array $totales): array
    {
        return [
            ['Devoluciones (ya restadas del total)', (float) ($totales['devoluciones'] ?? 0.0)],
            ['Descuentos (ya descontados)', (float) ($totales['descuentos'] ?? 0.0)],
        ];
    }

    /**
     * Los párrafos de la nota al pie de la vista, uno por línea de texto: qué entra y qué no, cómo se suman los
     * descuentos y, según la vista, la cubeta «Sin hora registrada» y el reloj (hora) o las filas de cuadre y los
     * nombres de hoy (producto y categoría).
     *
     * @return string[]
     */
    public static function notas(string $agrupar): array
    {
        $notas = [self::NOTA_BASE, self::NOTA_DESCUENTOS];
        if ($agrupar === 'hora') {
            $notas[] = self::NOTA_HORA;
        }
        if (in_array($agrupar, self::VISTAS_DE_LINEA, true)) {
            $notas[] = self::NOTA_LINEAS;
        }
        return $notas;
    }

    /**
     * Agrega `porcentaje` a cada fila: su parte del total general, con un decimal («38.9%»), o '' si el total
     * general es 0. Se calcula al exportar y no en el modelo: es presentación, no dato.
     *
     * @param array<int, array<string, mixed>> $filas
     * @return array<int, array<string, mixed>>
     */
    public static function conPorcentaje(array $filas, float $totalGeneral): array
    {
        foreach ($filas as &$fila) {
            $fila['porcentaje'] = $totalGeneral != 0.0
                ? number_format((float) $fila['total'] / $totalGeneral * 100, 1) . '%'
                : '';
        }
        unset($fila);
        return $filas;
    }

    /**
     * El objeto `data` de la respuesta JSON: desde, hasta, agrupar, filtros, totales, advertencias y filas, en ese
     * orden. `filtros` es siempre un objeto: sin filtros se codifica {} y no [].
     *
     * @param array{filas: array, totales: array, advertencias: array, filtros?: array} $reporte
     */
    public static function cuerpoJson(array $reporte, string $desde, string $hasta, string $agrupar): array
    {
        return [
            'desde'        => $desde,
            'hasta'        => $hasta,
            'agrupar'      => $agrupar,
            'filtros'      => (object) ($reporte['filtros'] ?? []),
            'totales'      => $reporte['totales'],
            'advertencias' => $reporte['advertencias'],
            'filas'        => $reporte['filas'],
        ];
    }

    /**
     * El reporte en PDF (bytes): el encabezado con el membrete, el rótulo, el rango y los filtros; la tabla; la fila
     * TOTAL con sus dos líneas informativas debajo; las advertencias y las notas al pie.
     *
     * @param array{filas: array, totales: array, advertencias: array, filtros?: array} $reporte
     * @param array{razon_social?: string, rnc?: string}|null $emisor El membrete; sin él se lee de la base del tenant.
     */
    public static function pdf(array $reporte, string $agrupar, string $desde, string $hasta, ?array $emisor = null): string
    {
        require_once __DIR__ . '/Pdf/ReporteVentasPdf.php';

        ['columnas' => $columnas, 'orientacion' => $orientacion] = self::columnas($agrupar);
        $pdf = new ReporteVentasPdf($orientacion, $emisor);
        $pdf->configurar(
            self::rotulo($agrupar),
            self::rango($desde, $hasta),
            $columnas,
            self::encabezadoFiltros($reporte['filtros'] ?? [])
        );
        $pdf->AddPage();
        $pdf->tabla(self::filasDeLaVista($reporte, $agrupar), $reporte['totales']);
        $pdf->lineasInformativas(self::lineasInformativas($reporte['totales']));
        foreach ($reporte['advertencias'] as $advertencia) {
            $pdf->aviso($advertencia);
        }
        foreach (self::notas($agrupar) as $nota) {
            $pdf->notaAlPie($nota);
        }
        return $pdf->contenido();
    }

    /**
     * El reporte en Excel (bytes): título, rango, los filtros si los hay, una fila en blanco y el encabezado (todo
     * eso queda congelado); las filas; una fila en blanco; TOTAL con sus dos líneas informativas (el texto en la
     * primera columna y el monto en la columna Total); una fila en blanco; las advertencias y cada nota en su fila.
     *
     * @param array{filas: array, totales: array, advertencias: array, filtros?: array} $reporte
     */
    public static function xlsx(array $reporte, string $agrupar, string $desde, string $hasta): string
    {
        require_once __DIR__ . '/XlsxWriter.php';

        $columnas = self::columnas($agrupar)['columnas'];
        $totales = $reporte['totales'];
        $rotulo = self::rotulo($agrupar);
        $filtros = self::encabezadoFiltros($reporte['filtros'] ?? []);

        $x = new XlsxWriter($rotulo);
        // mm -> "caracteres" de Excel: ~1.9 mm por caracter a 11pt Calibri.
        $x->anchos(array_map(static fn(array $c): float => round($c['ancho'] / 1.9, 1), $columnas));

        $x->fila([[$rotulo, XlsxWriter::TITULO]]);
        $x->fila([self::rango($desde, $hasta)]);
        $filasFijas = 4; // título, rango, la fila en blanco y el encabezado
        if ($filtros !== '') {
            $x->fila([$filtros]);
            $filasFijas++;
        }
        $x->filaVacia();
        $x->fila(array_map(static fn(array $c): array => [$c['titulo'], XlsxWriter::ENCABEZADO], $columnas));
        $x->congelarFilas($filasFijas);

        foreach (self::filasDeLaVista($reporte, $agrupar) as $fila) {
            $celdas = [];
            foreach ($columnas as $c) {
                $valor = $fila[$c['campo']] ?? '';
                if (!empty($c['dinero'])) {
                    // Número de verdad, no texto: así se puede sumar y filtrar en Excel.
                    $celdas[] = [(float) $valor, XlsxWriter::DINERO];
                } elseif ($c['campo'] === 'cantidad') {
                    $celdas[] = (int) $valor;
                } elseif ($c['campo'] === 'unidades') {
                    // Número de verdad y con sus decimales (la cantidad de una línea es DECIMAL(12,3)): 26.5, 34 o -2.
                    $celdas[] = round((float) $valor, 3);
                } elseif ($c['campo'] === 'fecha') {
                    $marca = strtotime((string) $valor);
                    $celdas[] = $marca ? date('d/m/Y', $marca) : (string) $valor;
                } else {
                    $celdas[] = (string) $valor;
                }
            }
            $x->fila($celdas);
        }

        $x->filaVacia();
        $pie = [];
        foreach ($columnas as $i => $c) {
            if ($i === 0) {
                $pie[] = ['TOTAL', XlsxWriter::NEGRITA];
            } elseif ($c['campo'] === 'cantidad') {
                $pie[] = [(int) $totales['cantidad'], XlsxWriter::NEGRITA];
            } elseif (in_array($c['campo'], ['base', 'itbis', 'total'], true)) {
                $pie[] = [(float) $totales[$c['campo']], XlsxWriter::DINERO_TOT];
            } elseif ($c['campo'] === 'porcentaje') {
                $pie[] = ['100%', XlsxWriter::NEGRITA];
            } else {
                $pie[] = '';
            }
        }
        $x->fila($pie);

        // Las líneas informativas: el texto en la primera columna y el monto en la columna Total.
        $columnaTotal = array_search('total', array_column($columnas, 'campo'), true);
        foreach (self::lineasInformativas($totales) as [$texto, $monto]) {
            $celdas = array_fill(0, count($columnas), '');
            $celdas[0] = $texto;
            $celdas[$columnaTotal] = [$monto, XlsxWriter::DINERO];
            $x->fila($celdas);
        }

        $x->filaVacia();
        foreach ($reporte['advertencias'] as $advertencia) {
            $x->fila([$advertencia]);
        }
        foreach (self::notas($agrupar) as $nota) {
            $x->fila([$nota]);
        }
        return $x->generar();
    }

    /** Las filas que se imprimen: el detalle tal cual; las vistas agrupadas, con su % del total general. */
    private static function filasDeLaVista(array $reporte, string $agrupar): array
    {
        return $agrupar === 'documento'
            ? $reporte['filas']
            : self::conPorcentaje($reporte['filas'], (float) $reporte['totales']['total']);
    }
}
