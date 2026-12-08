<?php
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../MasterDatabase.php';
require_once __DIR__ . '/../AmbienteResolver.php';
require_once __DIR__ . '/../Utils/FacturacionElectronica/EstadosEcf.php';

/**
 * ReporteVentasModel — ventas del periodo, en detalle o agrupadas.
 *
 * Es un reporte de GESTION, no fiscal: responde "cuanto vendi y a quien", no
 * "que le declaro a la DGII". Por eso incluye las facturas simples (que el 607
 * excluye por no ser comprobantes fiscales) y las facturas enviadas que aun no
 * tienen respuesta de la DGII: son ventas reales del negocio aunque el acuse
 * todavia no haya llegado. Para lo fiscal esta el 607, que si exige ACEPTADO.
 * Las filas en vuelo (PENDIENTE_ENVIO, ENVIO_INCIERTO) de la APP no entran: no se
 * sabe si la DGII las tiene, y una que nunca llego no fue una venta (el usuario
 * recibio un error). Las del POS SI entran (pos_idempotency_key no nulo): ahi el
 * recibo ya se imprimio y el dinero ya se cobro, y siguen en vuelo mientras la
 * DGII no contesta o, si el rango autorizado se agoto (sin_rango), hasta que se
 * registre uno nuevo.
 *
 * Qué cuenta como venta (y qué no):
 *   - E31, E32, E44, E45, E46 y las facturas simples (tipo_ecf NULL): SUMAN.
 *   - E33 nota de debito: SUMA. E34 nota de credito: RESTA.
 *   - E41 (compras), E43 (gastos menores) y E47 (pagos al exterior) NO entran:
 *     son documentos que el emisor genera por lo que COMPRA, no por lo que
 *     vende. Meterlos inflaria las ventas con gasto propio.
 *   - Los RECHAZADOS quedan fuera: nunca llegaron a ser una venta valida.
 *
 * Los tipos son publicos porque facturaModel::getECFStats los usa para las
 * ventas del dashboard: asi la regla vive en un solo lugar y los dos cuadran.
 */
class ReporteVentasModel
{
    /** e-CF que representan una venta. */
    public const TIPOS_VENTA = ['31', '32', '44', '45', '46'];
    /** Notas que ajustan ventas ya hechas. */
    public const TIPOS_NOTA = ['33', '34'];
    /** Nota de credito: resta del total vendido. */
    public const TIPO_RESTA = '34';

    /** Catalogo de tipo_pago (ver docs/api/facturas.md). */
    public const FORMAS_PAGO = [
        1 => 'Contado',
        2 => 'Crédito',
        3 => 'Gratuito',
        4 => 'Permuta',
        5 => 'Otros',
    ];

    /** Agrupaciones disponibles. 'documento' = detalle sin agrupar. */
    public const AGRUPACIONES = ['documento', 'cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo', 'dia', 'mes', 'hora', 'producto', 'categoria'];

    /** Las vistas que suman las LINEAS de los documentos (factura_items) y no los documentos: producto y categoria. */
    private const VISTAS_DE_LINEA = ['producto', 'categoria'];

    /**
     * Las filas con que una vista por linea cuadra con el detalle: lo que no es un producto del catalogo no
     * desaparece, tiene fila propia (y solo sale si su monto no es cero).
     */
    private const FILAS_DE_CUADRE = [
        'libre'           => 'Línea libre (sin producto)',
        'nc_sin_producto' => 'Notas de crédito sin producto',
        'sin_lineas'      => 'Documentos sin líneas guardadas',
        'ajustes'         => 'Ajustes y otros cargos',
    ];

    /** Desde esta fecha la hora de facturas.date es la de República Dominicana (src/ZonaHoraria.php, 2026-11-04). */
    public const RELOJ_CORREGIDO_DESDE = '2026-11-05';

    /** Nombre de cada tipo de comprobante en la vista `tipo` ('Simple' es la factura sin e-CF). */
    public const TIPOS_ETIQUETA = [
        'E31'    => 'E31 · Crédito fiscal',
        'E32'    => 'E32 · Consumo',
        'E33'    => 'E33 · Nota de débito',
        'E34'    => 'E34 · Nota de crédito',
        'E44'    => 'E44 · Regímenes especiales',
        'E45'    => 'E45 · Gubernamental',
        'E46'    => 'E46 · Exportaciones',
        'Simple' => 'Factura simple',
    ];

    /** Los cinco filtros del reporte, en el orden en que se aplican y se rotulan. */
    public const FILTROS = ['cliente', 'vendedor', 'forma_pago', 'tipo', 'caja'];

    /** Lo que se contesta cuando un filtro llega mal formado (el controlador lo devuelve como 400). */
    private const FILTRO_INVALIDO = [
        'cliente'    => 'El cliente del filtro no es válido. Elígelo de la lista.',
        'vendedor'   => 'El vendedor del filtro no es válido. Elígelo de la lista.',
        'forma_pago' => 'La forma de pago del filtro no es válida. Elígela de la lista.',
        'tipo'       => 'El tipo de comprobante del filtro no es válido. Elígelo de la lista.',
        'caja'       => 'La caja del filtro no es válida. Elígela de la lista.',
    ];

    /** Nombre de la cubeta `sin` de las vistas y los filtros de vendedor, caja y cliente. */
    private const SIN_VENDEDOR = 'Sin vendedor';
    private const SIN_CAJA = 'Sin caja (fuera del POS)';
    private const SIN_CLIENTE = 'Sin cliente (consumidor final)';
    private const SIN_CATEGORIA = 'Sin categoría';

    /** Vistas que se leen en orden de tiempo, no por monto. */
    private const VISTAS_DE_TIEMPO = ['dia', 'mes', 'hora'];

    /** Abreviatura del mes en la etiqueta de la vista `mes` («Dic 2026»). */
    private const MESES = [
        1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr', 5 => 'May', 6 => 'Jun',
        7 => 'Jul', 8 => 'Ago', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic',
    ];

    private $conexion;
    /** Cache por instancia: el mapa de usuarios vive en otra DB, no se pide dos veces. */
    private ?array $usuarios = null;

    /**
     * @param PDO|null $conexion Solo para las pruebas (SQLite en memoria): sin ella, la del tenant.
     */
    public function __construct(?PDO $conexion = null)
    {
        $this->conexion = $conexion ?? Database::getInstance()->getConnection();
    }

    /**
     * Los filtros activos de una consulta ($_GET), normalizados a texto: valor recortado y en su forma canónica.
     * Un filtro vacío no cuenta. Uno mal formado, o que no es texto (cliente[]=1), lanza InvalidArgumentException
     * con el mensaje que el controlador devuelve tal cual (400).
     *
     *   cliente, caja  entero positivo, o «sin» (sin cliente / fuera del POS)
     *   vendedor       «pos:<id>» (empleado del POS), «usr:<id>» (usuario) o «sin»
     *   forma_pago     1 a 5
     *   tipo           E31 E32 E33 E34 E44 E45 E46 o Simple, en cualquier caso
     *
     * @return array<string, string> solo los activos, en el orden de FILTROS
     */
    public static function filtrosDesdeConsulta(array $consulta): array
    {
        $filtros = [];
        foreach (self::FILTROS as $nombre) {
            if (!array_key_exists($nombre, $consulta)) {
                continue;
            }
            if (!is_string($consulta[$nombre])) {
                throw new InvalidArgumentException(self::FILTRO_INVALIDO[$nombre]);
            }
            $valor = trim($consulta[$nombre]);
            if ($valor === '') {
                continue;
            }
            $normal = self::normalizarFiltro($nombre, $valor);
            if ($normal === null) {
                throw new InvalidArgumentException(self::FILTRO_INVALIDO[$nombre]);
            }
            $filtros[$nombre] = $normal;
        }
        return $filtros;
    }

    /** El valor de un filtro en su forma canónica, o null si no es de ese filtro. */
    private static function normalizarFiltro(string $nombre, string $valor): ?string
    {
        $minuscula = strtolower($valor);
        // '12' → '12', '012' → '12'; '0', '-1', '1.5' y 'abc' → null.
        $entero = static fn(string $texto): ?string => preg_match('/^[0-9]+$/', $texto) === 1 && (int) $texto > 0
            ? (string) (int) $texto
            : null;

        switch ($nombre) {
            case 'cliente':
            case 'caja':
                return $minuscula === 'sin' ? 'sin' : $entero($valor);
            case 'vendedor':
                if ($minuscula === 'sin') {
                    return 'sin';
                }
                $id = preg_match('/^(pos|usr):([0-9]+)$/', $minuscula, $m) === 1 ? $entero($m[2]) : null;
                return $id !== null ? $m[1] . ':' . $id : null;
            case 'forma_pago':
                return preg_match('/^[1-5]$/', $valor) === 1 ? $valor : null;
            case 'tipo':
                $tipo = $minuscula === 'simple' ? 'Simple' : strtoupper($valor);
                return array_key_exists($tipo, self::TIPOS_ETIQUETA) ? $tipo : null;
        }
        return null;
    }

    /**
     * @param string               $desde   YYYY-MM-DD (inclusive)
     * @param string               $hasta   YYYY-MM-DD (inclusive)
     * @param array<string,string> $filtros Los de filtrosDesdeConsulta(): solo entran los documentos que cumplen todos.
     * @return array{filas:array<int,array>, totales:array, advertencias:array<int,string>, filtros:array<string,array{valor:string,etiqueta:string}>}
     */
    public function reporte(string $desde, string $hasta, string $agrupar, array $filtros = []): array
    {
        // La vista y los filtros se validan antes de abrir la transacción o leer nada: una agrupación que no
        // existe falla aunque no haya ventas.
        if ($agrupar !== 'documento' && !in_array($agrupar, self::AGRUPACIONES, true)) {
            throw new InvalidArgumentException("La agrupación '{$agrupar}' no existe.");
        }
        // Se validan aunque el llamador ya los haya normalizado: un valor que no cuadra no llega al SQL.
        $filtros = self::filtrosDesdeConsulta($filtros);

        // Una sola foto de la base: los documentos (uno o varios meses) y las líneas se leen dentro de la misma
        // transacción. InnoDB, con su nivel de siempre (REPEATABLE READ), le da a todas las lecturas de una
        // transacción los mismos datos: una venta que entra a la mitad no cuenta en una lectura y falta en la otra,
        // y la vista sigue cuadrando con el detalle. Si quien llama ya abrió una transacción, se lee dentro de la suya.
        $propia = !$this->conexion->inTransaction() && $this->conexion->beginTransaction();
        try {
            $reporte = $this->armarReporte($desde, $hasta, $agrupar, $filtros);
            if ($propia) {
                $this->conexion->commit();
            }
            return $reporte;
        } catch (Throwable $e) {
            if ($propia && $this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
            throw $e;
        }
    }

    /**
     * El reporte ya validado, leído dentro de su transacción.
     *
     * @param array<string,string> $filtros Los de filtrosDesdeConsulta(), ya validados.
     */
    private function armarReporte(string $desde, string $hasta, string $agrupar, array $filtros): array
    {
        // Una sola pasada por los documentos: solo 'documento' guarda la lista. Cada otra vista suma el documento
        // en su grupo al leerlo y lo suelta. Los lee mes a mes (documentosDelRango): el driver de MySQL trae
        // completo el resultado de cada consulta antes de entregar la primera fila, así que lo que pesa en
        // memoria es el resultado de UN mes, no el del rango entero ni el número de documentos.
        // Producto y categoría suman las líneas, no los documentos: las trae fetchLineas() ya sumadas en SQL, y
        // de la pasada de documentos solo salen los totales y lo que las líneas no pueden atribuir a un producto.
        $detalle = [];
        $grupos = [];
        $porLinea = in_array($agrupar, self::VISTAS_DE_LINEA, true);
        $cuadre = ['sin_lineas' => ['cantidad' => 0, 'total' => 0.0], 'ajustes' => ['cantidad' => 0, 'total' => 0.0]];
        $totales = ['cantidad' => 0, 'base' => 0.0, 'itbis' => 0.0, 'total' => 0.0, 'devoluciones' => 0.0, 'descuentos' => 0.0];
        $sinLineas = 0;

        foreach ($this->documentosDelRango($desde, $hasta, $filtros, $agrupar !== 'documento') as $w) {
            $d = $w['fila'];
            $totales['cantidad']++;
            $totales['base']  += $d['base'];
            $totales['itbis'] += $d['itbis'];
            $totales['total'] += $d['total'];
            // Informativos: lo devuelto ya está restado de `total` y lo descontado ya salió de `base`.
            if ($d['es_devolucion']) {
                $totales['devoluciones'] -= $d['total']; // la nota de crédito va en negativo; aquí sale positiva
            }
            $totales['descuentos'] += $w['descuento'];
            if ($d['sin_lineas']) {
                $sinLineas++;
            }

            if ($agrupar === 'documento') {
                $detalle[] = $d;
            } elseif ($porLinea) {
                $this->sumarAlCuadre($cuadre, $d);
            } else {
                $this->sumarAlGrupo($grupos, $w, $agrupar);
            }
        }
        foreach (['base', 'itbis', 'total', 'devoluciones', 'descuentos'] as $k) {
            $totales[$k] = round($totales[$k], 2);
        }

        $advertencias = [];
        if ($sinLineas > 0) {
            $advertencias[] = "{$sinLineas} documento(s) sin líneas guardadas: su base se tomó del total "
                . 'y no tienen desglose de ITBIS.';
        }
        if ($agrupar === 'hora' && $desde < self::RELOJ_CORREGIDO_DESDE) {
            $advertencias[] = 'Las ventas anteriores al 04/11/2026 se guardaron con la hora del hosting '
                . '(1 o 2 horas menos que la de República Dominicana): la vista por hora las muestra corridas.';
        }

        // Las líneas se piden con la pasada de documentos ya terminada: una consulta no corre sobre la otra.
        if ($agrupar === 'documento') {
            $filas = $detalle;
        } elseif ($porLinea) {
            $filas = $this->filasDeLineas($this->fetchLineas($desde, $hasta, $filtros, $agrupar), $cuadre, $agrupar);
        } else {
            $filas = $this->cerrarGrupos($grupos, $agrupar);
        }

        return [
            'filas'        => $filas,
            'totales'      => $totales,
            'advertencias' => $advertencias,
            'filtros'      => $this->etiquetasDeFiltros($filtros),
        ];
    }

    /**
     * Los documentos del rango, de uno en uno y en el orden de siempre (fecha, id). Con $porMeses el rango se lee en
     * una consulta por mes calendario: las lecturas se empalman en la medianoche del día 1, sin hueco ni traslape, y
     * el orden entre ellas es el de una sola consulta. Sin $porMeses es una sola lectura: el detalle guarda todas
     * las filas de todos modos.
     *
     * @param array<string,string> $filtros Los de filtrosDesdeConsulta(), ya validados.
     * @return Generator<int, array{fila: array, vendedor_clave: string, caja_clave: string, descuento: float}>
     */
    private function documentosDelRango(string $desde, string $hasta, array $filtros, bool $porMeses): Generator
    {
        $tramos = $porMeses ? self::tramosDelRango($desde, $hasta) : [[$desde, $hasta]];
        foreach ($tramos as [$tramoDesde, $tramoHasta]) {
            yield from $this->fetchDocumentos($tramoDesde, $tramoHasta, $filtros);
        }
    }

    /**
     * El rango partido por mes calendario: [[desde, hasta], ...] con las fechas como AAAA-MM-DD (hasta inclusive).
     * Un rango que cabe en un mes sale tal cual. Una fecha que no se entiende viaja sin partir (una sola lectura,
     * como siempre): la valida el controlador, aquí no se inventa un error nuevo.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function tramosDelRango(string $desde, string $hasta): array
    {
        try {
            $utc = new DateTimeZone('UTC'); // solo se cuentan días: sin horario de verano que mueva la medianoche
            $cursor = new DateTimeImmutable($desde, $utc);
            $fin = new DateTimeImmutable($hasta, $utc);
        } catch (Exception $e) {
            return [[$desde, $hasta]];
        }
        $tramos = [];
        while ($cursor <= $fin) {
            $finDeMes = $cursor->modify('last day of this month');
            $tramoFin = $finDeMes < $fin ? $finDeMes : $fin;
            $tramos[] = [$cursor->format('Y-m-d'), $tramoFin->format('Y-m-d')];
            $cursor = $finDeMes->modify('+1 day');
        }
        return $tramos;
    }

    /**
     * Documentos del rango, ya normalizados con su signo, de uno en uno.
     *
     * El desglose base/ITBIS sale de factura_items en un solo LEFT JOIN agregado
     * (nada de una consulta por factura) y ese agregado solo suma las lineas de las
     * facturas del rango, no toda la tabla. El total manda `facturas.total`, que es
     * el MontoTotal firmado; las lineas solo reparten ese total entre base e ITBIS.
     *
     * Es un generador: quien lo recorre procesa cada documento al leerlo, sin armar otra lista
     * en PHP. No acota lo que el driver ya trajo de MySQL (la consulta es con buffer): para eso
     * esta documentosDelRango(), que la pide de a un mes. Los nombres de usuario se piden antes
     * de abrir la consulta principal: en un solo tenant salen de la misma conexion y no deben
     * compartirla con una consulta en curso.
     *
     * Cada elemento trae `fila` (la fila del detalle, con vendedor y caja), las claves de
     * vendedor y caja con las que las vistas agrupan y el `descuento` de sus líneas.
     *
     * @param array<string,string> $filtros Los de filtrosDesdeConsulta(), ya validados.
     * @return Generator<int, array{fila: array, vendedor_clave: string, caja_clave: string, descuento: float}>
     */
    private function fetchDocumentos(string $desde, string $hasta, array $filtros = []): Generator
    {
        $usuarios = $this->nombresUsuarios();
        [$where, $condiciones] = $this->condicionesDocumento($desde, $hasta, $filtros);

        $sql = "SELECT f.id, f.no_factura, f.date, f.tipo_ecf, f.e_ncf, f.NCF,
                       f.client_id, f.client_name, f.total, f.tipo_pago, f.user_id,
                       f.pos_empleado_id, f.estado_dgii, f.ambiente_dgii,
                       t.caja_id, pc.nombre AS caja_nombre,
                       pe.nombre AS empleado_nombre, pe.user_id AS empleado_user_id,
                       c.company_name, c.rnc AS cliente_rnc,
                       COALESCE(it.base, 0)      AS base,
                       COALESCE(it.itbis, 0)     AS itbis,
                       COALESCE(it.descuento, 0) AS descuento,
                       it.factura_id             AS tiene_lineas
                FROM facturas f
                LEFT JOIN clients c ON c.id = f.client_id
                LEFT JOIN pos_turnos t ON t.id = f.turno_id
                LEFT JOIN pos_cajas pc ON pc.id = t.caja_id
                LEFT JOIN pos_empleados pe ON pe.id = f.pos_empleado_id
                LEFT JOIN (
                    SELECT fi.factura_id,
                           SUM(fi.subtotal)        AS base,
                           SUM(fi.itbis_amount)    AS itbis,
                           SUM(fi.descuento_monto) AS descuento
                    FROM factura_items fi
                    INNER JOIN facturas ff ON ff.id = fi.factura_id
                    WHERE ff.date >= ? AND ff.date < ?
                    GROUP BY fi.factura_id
                ) it ON it.factura_id = f.id
                WHERE {$where}
                ORDER BY f.date, f.id";

        // El rango viaja dos veces: primero el del agregado de lineas (sus ? van antes en el
        // SQL) y luego el de los documentos, que abre $condiciones.
        $stmt = $this->conexion->prepare($sql);
        $stmt->execute(array_merge($this->rango($desde, $hasta), $condiciones));

        while (($f = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $tipo = $f['tipo_ecf'] !== null ? (string) $f['tipo_ecf'] : null;
            $signo = $tipo === self::TIPO_RESTA ? -1 : 1;

            $total = (float) $f['total'];
            $itbis = (float) $f['itbis'];
            $base  = (float) $f['base'];
            $sinLineas = $f['tiene_lineas'] === null;
            if ($sinLineas) {
                // Sin lineas no hay desglose posible: todo el total va a base.
                $base = $total;
                $itbis = 0.0;
            }
            // El descuento de las líneas, tal como lo muestra el documento (sin signo). Una nota de
            // crédito no "descuenta": lo suyo ya va en las devoluciones. Sin líneas aporta 0.
            $descuento = $signo === -1 ? 0.0 : round((float) $f['descuento'], 2);

            $uid = $f['user_id'] !== null ? (int) $f['user_id'] : null;
            [$vendedorClave, $vendedor] = $this->vendedorDe($f, $uid, $usuarios);
            [$cajaClave, $caja] = $this->cajaDe($f);
            $fila = [
                'id'            => (int) $f['id'],
                'fecha'         => (string) $f['date'],
                'documento'     => (string) ($f['e_ncf'] ?: $f['NCF'] ?: $f['no_factura']),
                'tipo'          => $tipo !== null ? 'E' . $tipo : 'Simple',
                'estado'        => (string) $f['estado_dgii'],
                'client_id'     => $f['client_id'] !== null ? (int) $f['client_id'] : null,
                'cliente'       => $this->nombreCliente($f),
                'cliente_rnc'   => (string) ($f['cliente_rnc'] ?? ''),
                'tipo_pago'     => (int) $f['tipo_pago'],
                'forma_pago'    => self::FORMAS_PAGO[(int) $f['tipo_pago']] ?? ('Tipo ' . (int) $f['tipo_pago']),
                'user_id'       => $uid,
                'usuario'       => $uid !== null ? ($usuarios[$uid] ?? ('Usuario #' . $uid)) : 'Sin usuario',
                'es_devolucion' => $signo === -1,
                'sin_lineas'    => $sinLineas,
                'base'          => round($signo * $base, 2),
                'itbis'         => round($signo * $itbis, 2),
                'total'         => round($signo * $total, 2),
                'vendedor'      => $vendedor,
                'caja'          => $caja,
            ];
            yield ['fila' => $fila, 'vendedor_clave' => $vendedorClave, 'caja_clave' => $cajaClave, 'descuento' => $descuento];
        }
    }

    /**
     * Las líneas (factura_items) de los documentos que cuentan como venta, sumadas por producto o por categoría.
     *
     * Usa el MISMO WHERE que fetchDocumentos (condicionesDocumento): el rango, el ambiente, los tipos, los estados y
     * los cinco filtros acotan también las líneas, así que la vista y el detalle no pueden discrepar sobre qué
     * documentos cuentan. Se suma en SQL: la memoria crece con los productos del rango, no con sus líneas.
     *
     * Cada línea lleva el signo de su documento: una nota de crédito (E34) resta unidades, base e ITBIS. Una línea
     * sin producto no es del catálogo y tiene entrada propia: `libre`, o `nc_sin_producto` si es de una nota de
     * crédito. Se agrupa por el ID, nunca por el nombre (dos productos con el mismo nombre son dos filas); en
     * `categoria` los productos sin categoría van a `sin`. `cantidad` cuenta documentos distintos; `sku` solo existe
     * en `producto` (y es null en las entradas sin producto).
     *
     * @param array<string,string> $filtros Los de filtrosDesdeConsulta(), ya validados.
     * @param string               $por     'producto' o 'categoria'
     * @return array<int, array{clave: string, etiqueta: string, sku: ?string, cantidad: int, unidades: float, base: float, itbis: float}>
     */
    private function fetchLineas(string $desde, string $hasta, array $filtros, string $por): array
    {
        [$where, $condiciones] = $this->condicionesDocumento($desde, $hasta, $filtros);

        $resta = self::TIPO_RESTA;
        $unidades = "SUM(CASE WHEN f.tipo_ecf = '{$resta}' THEN -fi.quantity ELSE fi.quantity END)";
        $base = "SUM(CASE WHEN f.tipo_ecf = '{$resta}' THEN -fi.subtotal ELSE fi.subtotal END)";
        $itbis = "SUM(CASE WHEN f.tipo_ecf = '{$resta}' THEN -fi.itbis_amount ELSE fi.itbis_amount END)";
        // 'libre' o 'nc_sin_producto' para una línea sin producto; NULL para la de un producto del catálogo.
        $especial = "CASE WHEN fi.product_id IS NULL THEN (CASE WHEN f.tipo_ecf = '{$resta}' THEN 'nc_sin_producto' ELSE 'libre' END) ELSE NULL END";

        if ($por === 'producto') {
            $identidad = 'fi.product_id AS identidad, MAX(p.sku) AS sku, MAX(p.nombre) AS nombre';
            $agrupadoPor = 'fi.product_id, especial';
        } else {
            $identidad = 'p.category_id AS identidad, NULL AS sku, MAX(c.nombre) AS nombre';
            $agrupadoPor = 'p.category_id, especial';
        }

        $sql = "SELECT {$identidad}, {$especial} AS especial,
                       COUNT(DISTINCT f.id) AS documentos,
                       {$unidades} AS unidades, {$base} AS base, {$itbis} AS itbis
                FROM facturas f
                INNER JOIN factura_items fi ON fi.factura_id = f.id
                LEFT JOIN products p ON p.id = fi.product_id
                LEFT JOIN categories c ON c.id = p.category_id
                LEFT JOIN pos_turnos t ON t.id = f.turno_id
                LEFT JOIN pos_empleados pe ON pe.id = f.pos_empleado_id
                WHERE {$where}
                GROUP BY {$agrupadoPor}";

        $stmt = $this->conexion->prepare($sql);
        $stmt->execute($condiciones);

        $entradas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            [$clave, $etiqueta] = $this->claveDeLinea($por, $r);
            $entradas[] = [
                'clave'    => $clave,
                'etiqueta' => $etiqueta,
                'sku'      => $por === 'producto' && $r['especial'] === null && trim((string) ($r['sku'] ?? '')) !== '' ? (string) $r['sku'] : null,
                'cantidad' => (int) $r['documentos'],
                'unidades' => round((float) $r['unidades'], 3),
                'base'     => round((float) $r['base'], 2),
                'itbis'    => round((float) $r['itbis'], 2),
            ];
        }
        return $entradas;
    }

    /**
     * [clave, etiqueta] de una fila de fetchLineas(). La clave es texto. El nombre es el de hoy, no el de la fecha
     * de la venta; si el id ya no existe en el catálogo la fila se rotula con su número en vez de perderse.
     */
    private function claveDeLinea(string $por, array $r): array
    {
        if ($r['especial'] !== null) {
            return [$r['especial'], self::FILAS_DE_CUADRE[$r['especial']]];
        }
        $nombre = trim((string) ($r['nombre'] ?? ''));
        if ($por === 'producto') {
            return [(string) $r['identidad'], $nombre !== '' ? $nombre : 'Producto #' . $r['identidad']];
        }
        if ($r['identidad'] === null) {
            return ['sin', self::SIN_CATEGORIA];
        }
        return [(string) $r['identidad'], $nombre !== '' ? $nombre : 'Categoría #' . $r['identidad']];
    }

    /**
     * Lo que una vista por línea no puede atribuir a un producto, de un documento ya normalizado (con su signo):
     * el total entero de uno sin líneas guardadas y, en uno con líneas, la diferencia entre su total y la suma de
     * sus líneas (redondeos y todo lo que facturas.total lleva y las líneas no).
     */
    private function sumarAlCuadre(array &$cuadre, array $d): void
    {
        if ($d['sin_lineas']) {
            $cuadre['sin_lineas']['cantidad']++;
            $cuadre['sin_lineas']['total'] += $d['total'];
            return;
        }
        $ajuste = round($d['total'] - $d['base'] - $d['itbis'], 2);
        if ($ajuste !== 0.0) {
            $cuadre['ajustes']['cantidad']++;
            $cuadre['ajustes']['total'] += $ajuste;
        }
    }

    /**
     * Las filas de una vista por línea: lo que trae fetchLineas() más las dos filas de la pasada de documentos
     * (`sin_lineas` y `ajustes`), de modo que la suma de la vista sea la del detalle: base, ITBIS y total.
     * Las cuatro filas de cuadre solo salen si su base, su ITBIS o su total no es cero. Orden: total de mayor a
     * menor y, si empatan, por nombre, para que el resultado no dependa del orden en que el motor devuelve los grupos.
     *
     * @param array<int, array<string, mixed>> $entradas Lo de fetchLineas().
     * @param array<string, array{cantidad: int, total: float}> $cuadre
     */
    private function filasDeLineas(array $entradas, array $cuadre, string $por): array
    {
        // Sin líneas no hay desglose: todo el total va a base, como en el detalle. Un ajuste no es base ni ITBIS.
        $entradas[] = [
            'clave' => 'sin_lineas', 'etiqueta' => self::FILAS_DE_CUADRE['sin_lineas'], 'sku' => null,
            'cantidad' => $cuadre['sin_lineas']['cantidad'], 'unidades' => 0.0,
            'base' => round($cuadre['sin_lineas']['total'], 2), 'itbis' => 0.0,
        ];
        $entradas[] = [
            'clave' => 'ajustes', 'etiqueta' => self::FILAS_DE_CUADRE['ajustes'], 'sku' => null,
            'cantidad' => $cuadre['ajustes']['cantidad'], 'unidades' => 0.0,
            'base' => 0.0, 'itbis' => 0.0, 'total' => round($cuadre['ajustes']['total'], 2),
        ];

        $filas = [];
        foreach ($entradas as $e) {
            $total = $e['total'] ?? round($e['base'] + $e['itbis'], 2);
            if (isset(self::FILAS_DE_CUADRE[$e['clave']]) && $e['base'] === 0.0 && $e['itbis'] === 0.0 && $total === 0.0) {
                continue;
            }
            $fila = ['clave' => $e['clave'], 'etiqueta' => $e['etiqueta']];
            if ($por === 'producto') {
                $fila['sku'] = $e['sku'];
            }
            $filas[] = $fila + [
                'cantidad' => $e['cantidad'], 'unidades' => $e['unidades'],
                'base' => $e['base'], 'itbis' => $e['itbis'], 'total' => $total,
            ];
        }

        usort($filas, static fn(array $a, array $b): int => ($b['total'] <=> $a['total'])
            ?: strcmp($a['etiqueta'], $b['etiqueta'])
            ?: strcmp($a['clave'], $b['clave']));
        return $filas;
    }

    /**
     * Quién vendió, por documento: [clave, nombre] (spec 4.2).
     *
     * El `user_id` de una venta del POS es el administrador que habilitó el equipo, no quien
     * cobró, así que cuando hay empleado manda el empleado. Un empleado ligado a un usuario es
     * la misma persona que ese usuario: comparten clave y fila. $usuarios es id => nombre.
     */
    private function vendedorDe(array $f, ?int $uid, array $usuarios): array
    {
        if ($f['pos_empleado_id'] !== null) {
            $nombre = trim((string) ($f['empleado_nombre'] ?? ''));
            if ($f['empleado_user_id'] !== null) {
                $ligado = (int) $f['empleado_user_id'];
                return ['usr:' . $ligado, $usuarios[$ligado] ?? ($nombre !== '' ? $nombre : 'Usuario #' . $ligado)];
            }
            $empleadoId = (int) $f['pos_empleado_id'];
            return ['pos:' . $empleadoId, $nombre !== '' ? $nombre : 'Empleado #' . $empleadoId];
        }
        if ($uid !== null) {
            return ['usr:' . $uid, $usuarios[$uid] ?? ('Usuario #' . $uid)];
        }
        return ['sin', self::SIN_VENDEDOR];
    }

    /** En qué caja se vendió: [clave, nombre]. Solo el POS tiene turno y, por el turno, caja. */
    private function cajaDe(array $f): array
    {
        if ($f['caja_id'] === null) {
            return ['sin', self::SIN_CAJA];
        }
        $cajaId = (int) $f['caja_id'];
        $nombre = trim((string) ($f['caja_nombre'] ?? ''));
        return [(string) $cajaId, $nombre !== '' ? $nombre : 'Caja #' . $cajaId];
    }

    /**
     * Grupo de un documento en la vista $por: [llave interna, clave que se muestra, etiqueta].
     *
     * Las claves de las vistas nuevas son texto y "sin dato" es 'sin', nunca null. Las de las
     * que ya existían se conservan (id numérico, o null) y un cliente o usuario sin id agrupa
     * por nombre: si no, todos los consumidores finales caerían en el mismo saco.
     */
    private function grupoDe(string $por, array $w): array
    {
        $d = $w['fila'];
        return match ($por) {
            'cliente'    => [$d['client_id'] ?? ('sn:' . $d['cliente']), $d['client_id'], $d['cliente']],
            'forma_pago' => [$d['tipo_pago'], $d['tipo_pago'], $d['forma_pago']],
            'usuario'    => [$d['user_id'] ?? ('sn:' . $d['usuario']), $d['user_id'], $d['usuario']],
            'vendedor'   => [$w['vendedor_clave'], $w['vendedor_clave'], $d['vendedor']],
            'caja'       => [$w['caja_clave'], $w['caja_clave'], $d['caja']],
            'tipo'       => [$d['tipo'], $d['tipo'], self::TIPOS_ETIQUETA[$d['tipo']] ?? $d['tipo']],
            'dia'        => $this->grupoDia($d['fecha']),
            'mes'        => $this->grupoMes($d['fecha']),
            'hora'       => $this->grupoHora($d['fecha']),
        };
    }

    /** Vista dia: clave AAAA-MM-DD, etiqueta DD/MM/AAAA. */
    private function grupoDia(string $fecha): array
    {
        $clave = substr($fecha, 0, 10);
        return [$clave, $clave, substr($clave, 8, 2) . '/' . substr($clave, 5, 2) . '/' . substr($clave, 0, 4)];
    }

    /** Vista mes: clave AAAA-MM, etiqueta como «Dic 2026». */
    private function grupoMes(string $fecha): array
    {
        $clave = substr($fecha, 0, 7);
        return [$clave, $clave, self::MESES[(int) substr($clave, 5, 2)] . ' ' . substr($clave, 0, 4)];
    }

    /**
     * Vista hora: clave 00 a 23 y etiqueta como «14:00–14:59». Un documento sin hora (la fecha viene
     * sola, o es exactamente 00:00:00) va a 'sin': las facturas simples guardan solo la fecha y, en 00,
     * harían un pico falso a medianoche. Una venta real a las 00:00:00 en punto cae ahí también y se acepta.
     */
    private function grupoHora(string $fecha): array
    {
        $hora = substr($fecha, 11, 8);
        if ($hora === '' || $hora === '00:00:00') {
            return ['sin', 'sin', 'Sin hora registrada'];
        }
        $clave = substr($hora, 0, 2);
        return [$clave, $clave, "{$clave}:00–{$clave}:59"];
    }

    /**
     * Suma un documento en su grupo de la vista $por.
     *
     * Se agrupa en PHP y no en SQL a propósito: el signo de las notas de crédito
     * y el arreglo de las facturas sin líneas ya se aplicaron arriba, así que
     * agrupar aquí garantiza que el detalle y los agrupados cuadren siempre. Un
     * GROUP BY paralelo en SQL tendría que repetir esas reglas y podría divergir.
     */
    private function sumarAlGrupo(array &$grupos, array $w, string $por): void
    {
        $d = $w['fila'];
        [$llave, $clave, $etiqueta] = $this->grupoDe($por, $w);
        if (!isset($grupos[$llave])) {
            $grupos[$llave] = [
                'clave'     => $clave,
                'etiqueta'  => $etiqueta,
                'cantidad'  => 0,
                'base'      => 0.0,
                'itbis'     => 0.0,
                'total'     => 0.0,
            ];
            if ($por === 'cliente') {
                $grupos[$llave]['cliente_rnc'] = $d['cliente_rnc'];
            }
        }
        $grupos[$llave]['cantidad']++;
        $grupos[$llave]['base']  += $d['base'];
        $grupos[$llave]['itbis'] += $d['itbis'];
        $grupos[$llave]['total'] += $d['total'];
    }

    /** Redondea los grupos ya sumados y los ordena: por tiempo en dia, mes y hora, por monto en las demás. */
    private function cerrarGrupos(array $grupos, string $por): array
    {
        foreach ($grupos as &$g) {
            $g['base']  = round($g['base'], 2);
            $g['itbis'] = round($g['itbis'], 2);
            $g['total'] = round($g['total'], 2);
        }
        unset($g);

        if (in_array($por, self::VISTAS_DE_TIEMPO, true)) {
            // Una tendencia se lee en orden de tiempo. Las claves ordenan como texto (AAAA-MM-DD,
            // AAAA-MM, 00 a 23) y 'sin' queda después de las 23.
            usort($grupos, static fn($a, $b) => strcmp($a['clave'], $b['clave']));
        } else {
            // De mayor a menor venta: lo primero que se mira en un reporte asi.
            usort($grupos, static fn($a, $b) => $b['total'] <=> $a['total']);
        }
        return array_values($grupos);
    }

    /** [inicio, fin exclusivo] del rango, tal como se compara con facturas.date. */
    private function rango(string $desde, string $hasta): array
    {
        return [$desde . ' 00:00:00', $this->diaSiguiente($hasta)];
    }

    /**
     * El WHERE de los documentos del reporte: [texto, parámetros], escrito contra los alias f (facturas),
     * t (pos_turnos) y pe (pos_empleados). Deja las ventas del rango (sus tipos, sin rechazadas ni en vuelo
     * de la app, del ambiente activo) que además cumplen todos los filtros. Los dos primeros parámetros
     * son siempre el rango.
     *
     * @param array<string,string> $filtros Los de filtrosDesdeConsulta(), ya validados.
     */
    private function condicionesDocumento(string $desde, string $hasta, array $filtros): array
    {
        $tipos = array_merge(self::TIPOS_VENTA, self::TIPOS_NOTA);
        $marcas = implode(',', array_fill(0, count($tipos), '?'));

        $where = "f.date >= ? AND f.date < ?
                  AND (f.tipo_ecf IS NULL OR f.tipo_ecf IN ({$marcas}))
                  AND f.estado_dgii NOT LIKE '%RECHAZADO%'
                  AND (f.estado_dgii NOT IN (" . EstadosEcf::sql(EstadosEcf::EN_VUELO) . ") OR f.pos_idempotency_key IS NOT NULL)";
        $params = array_merge($this->rango($desde, $hasta), $tipos);

        // Mismo criterio que listados y stats: con un ambiente activo, la data de
        // otro ambiente (pruebas de certificacion) no puede contaminar los montos.
        // Las simples no tienen ambiente, por eso el OR.
        $ambiente = AmbienteResolver::active();
        if ($ambiente !== null) {
            $where .= ' AND (f.tipo_ecf IS NULL OR f.ambiente_dgii = ?)';
            $params[] = $ambiente;
        }

        // Sin filtros no se agrega nada: el SQL y los parámetros son los de siempre.
        foreach ($filtros as $nombre => $valor) {
            [$condicion, $parametros] = $this->condicionDeFiltro($nombre, $valor);
            $where .= " AND ({$condicion})";
            array_push($params, ...$parametros);
        }
        return [$where, $params];
    }

    /** La condición de un filtro ya validado: [texto SQL, parámetros]. */
    private function condicionDeFiltro(string $nombre, string $valor): array
    {
        $sin = $valor === 'sin';
        return match ($nombre) {
            'cliente'    => $sin ? ['f.client_id IS NULL', []] : ['f.client_id = ?', [(int) $valor]],
            'forma_pago' => ['f.tipo_pago = ?', [(int) $valor]],
            'tipo'       => $valor === 'Simple' ? ['f.tipo_ecf IS NULL', []] : ['f.tipo_ecf = ?', [substr($valor, 1)]],
            'caja'       => $sin ? ['t.caja_id IS NULL', []] : ['t.caja_id = ?', [(int) $valor]],
            'vendedor'   => $this->condicionDeVendedor($valor),
        };
    }

    /**
     * El filtro de vendedor sigue la identidad de vendedorDe(): un empleado ligado a un usuario es ese
     * usuario (usr); uno sin ligar, o cuya fila falta, es pos; y sin empleado manda el usuario que digitó.
     */
    private function condicionDeVendedor(string $valor): array
    {
        if ($valor === 'sin') {
            return ['f.pos_empleado_id IS NULL AND f.user_id IS NULL', []];
        }
        [$tipo, $id] = explode(':', $valor);
        $id = (int) $id;
        if ($tipo === 'pos') {
            return ['f.pos_empleado_id = ? AND pe.user_id IS NULL', [$id]];
        }
        return ['(f.pos_empleado_id IS NULL AND f.user_id = ?) OR pe.user_id = ?', [$id, $id]];
    }

    /**
     * Cómo se llama cada filtro activo, para rotular el reporte: ['caja' => ['valor' => '2', 'etiqueta' => 'Caja 2']].
     *
     * @param array<string,string> $filtros
     * @return array<string, array{valor: string, etiqueta: string}>
     */
    private function etiquetasDeFiltros(array $filtros): array
    {
        $etiquetas = [];
        foreach ($filtros as $nombre => $valor) {
            $etiquetas[$nombre] = ['valor' => $valor, 'etiqueta' => $this->etiquetaDeFiltro($nombre, $valor)];
        }
        return $etiquetas;
    }

    private function etiquetaDeFiltro(string $nombre, string $valor): string
    {
        return match ($nombre) {
            'cliente'    => $valor === 'sin' ? self::SIN_CLIENTE
                : ($this->nombreDe('SELECT company_name FROM clients WHERE id = ?', (int) $valor) ?? 'Cliente #' . $valor),
            'vendedor'   => $this->etiquetaDeVendedor($valor),
            'forma_pago' => self::FORMAS_PAGO[(int) $valor],
            'tipo'       => self::TIPOS_ETIQUETA[$valor],
            'caja'       => $valor === 'sin' ? self::SIN_CAJA
                : ($this->nombreDe('SELECT nombre FROM pos_cajas WHERE id = ?', (int) $valor) ?? 'Caja #' . $valor),
        };
    }

    /** El nombre de un vendedor con los recursos de la vista: el mapa de usuarios, luego el empleado ligado, luego «Usuario #id». */
    private function etiquetaDeVendedor(string $valor): string
    {
        if ($valor === 'sin') {
            return self::SIN_VENDEDOR;
        }
        [$tipo, $id] = explode(':', $valor);
        $id = (int) $id;
        if ($tipo === 'pos') {
            return $this->nombreDe('SELECT nombre FROM pos_empleados WHERE id = ?', $id) ?? 'Empleado #' . $id;
        }
        return $this->nombresUsuarios()[$id]
            ?? $this->nombreDe('SELECT nombre FROM pos_empleados WHERE user_id = ? ORDER BY id LIMIT 1', $id)
            ?? 'Usuario #' . $id;
    }

    /**
     * Un nombre por id, o null si no está o no se pudo leer: rotular un filtro no puede tumbar un reporte de
     * ventas, que sale igual con «Caja #id». $sql pide una sola columna y lleva un solo ?.
     */
    private function nombreDe(string $sql, int $id): ?string
    {
        try {
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([$id]);
            $nombre = $stmt->fetchColumn();
        } catch (\Throwable $e) {
            error_log('[ReporteVentas] no se pudo leer un nombre para rotular el filtro: ' . $e->getMessage());
            return null;
        }
        $nombre = trim((string) ($nombre === false ? '' : $nombre));
        return $nombre !== '' ? $nombre : null;
    }

    private function nombreCliente(array $f): string
    {
        foreach ([$f['company_name'] ?? '', $f['client_name'] ?? ''] as $n) {
            if (trim((string) $n) !== '') {
                return (string) $n;
            }
        }
        return 'Consumidor Final';
    }

    /**
     * id => nombre de los usuarios del tenant. En multi-tenant viven en el
     * MASTER, asi que no hay JOIN posible: se traen aparte y se mapean en PHP.
     * Si el master no responde, el reporte sale igual con "Usuario #id" — un
     * reporte de ventas no puede caerse porque falten los nombres.
     */
    private function nombresUsuarios(): array
    {
        if ($this->usuarios !== null) {
            return $this->usuarios;
        }
        try {
            $multi = filter_var(
                getenv('MULTI_TENANT_ENABLED') ?: ($_ENV['MULTI_TENANT_ENABLED'] ?? false),
                FILTER_VALIDATE_BOOLEAN
            );
            if (!$multi) {
                $stmt = $this->conexion->query('SELECT id, name, last_name FROM users');
            } else {
                $tenant = class_exists('TenantResolver') ? TenantResolver::current() : null;
                $conn = MasterDatabase::getInstance()->getConnection();
                if ($tenant !== null && !empty($tenant['id'])) {
                    $stmt = $conn->prepare('SELECT id, name, last_name FROM users WHERE tenant_id = :tid');
                    $stmt->execute([':tid' => (int) $tenant['id']]);
                } else {
                    $stmt = $conn->query('SELECT id, name, last_name FROM users');
                }
            }
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $nombre = trim(($u['name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
                $map[(int) $u['id']] = $nombre !== '' ? $nombre : ('Usuario #' . $u['id']);
            }
            return $this->usuarios = $map;
        } catch (\Throwable $e) {
            error_log('[ReporteVentas] no se pudieron leer los nombres de usuario: ' . $e->getMessage());
            return $this->usuarios = [];
        }
    }

    /** Fin de rango exclusivo: incluye todo el dia `hasta`, con hora. */
    private function diaSiguiente(string $hasta): string
    {
        return date('Y-m-d 00:00:00', strtotime($hasta . ' +1 day'));
    }
}
