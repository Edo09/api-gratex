<?php

/**
 * ReporteVentasSalida — la mitad pura de las salidas del reporte de ventas.
 *
 * El JSON, el PDF y el Excel del controlador comparten estas definiciones para que la pantalla, el papel y la hoja
 * de cálculo digan lo mismo y en el mismo orden: las columnas de cada vista (anchos en mm, los del PDF; el xlsx los
 * convierte a su unidad), los rótulos, el nombre del archivo, el encabezado de filtros, las líneas informativas
 * bajo el total, las notas al pie, el porcentaje y el cuerpo del JSON.
 *
 * No toca la base de datos, FPDF ni XlsxWriter: recibe lo que devuelve ReporteVentasModel::reporte() y entrega
 * datos, así que se prueba sin servidor (tools/test_reporte_ventas_salida.php).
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
    ];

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

        // Vertical: 195 mm útiles. El RNC solo aporta en la vista por cliente.
        $columnas = [[
            'ancho'  => $agrupar === 'cliente' ? 55 : 77,
            'titulo' => self::etiquetaGrupo($agrupar),
            'campo'  => 'etiqueta',
        ]];
        if ($agrupar === 'cliente') {
            $columnas[] = ['ancho' => 22, 'titulo' => 'RNC', 'campo' => 'cliente_rnc'];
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
     * descuentos y, en la vista por hora, la cubeta «Sin hora registrada» y el reloj.
     *
     * @return string[]
     */
    public static function notas(string $agrupar): array
    {
        $notas = [self::NOTA_BASE, self::NOTA_DESCUENTOS];
        if ($agrupar === 'hora') {
            $notas[] = self::NOTA_HORA;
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
}
