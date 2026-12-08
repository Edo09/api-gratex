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
    public const AGRUPACIONES = ['documento', 'cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo', 'dia', 'mes', 'hora'];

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

    /** Nombre de la cubeta `sin` de las vistas vendedor y caja. */
    private const SIN_VENDEDOR = 'Sin vendedor';
    private const SIN_CAJA = 'Sin caja (fuera del POS)';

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
     * @param string $desde  YYYY-MM-DD (inclusive)
     * @param string $hasta  YYYY-MM-DD (inclusive)
     * @return array{filas:array<int,array>, totales:array, advertencias:array<int,string>}
     */
    public function reporte(string $desde, string $hasta, string $agrupar): array
    {
        // Una sola pasada: solo 'documento' guarda la lista de documentos. Cada otra vista suma el
        // documento en su grupo al leerlo, así que la memoria no crece con el número de documentos.
        // La vista se valida antes de leer nada: una que no existe falla aunque no haya ventas.
        if ($agrupar !== 'documento' && !in_array($agrupar, self::AGRUPACIONES, true)) {
            throw new InvalidArgumentException("La agrupación '{$agrupar}' no existe.");
        }

        $detalle = [];
        $grupos = [];
        $totales = ['cantidad' => 0, 'base' => 0.0, 'itbis' => 0.0, 'total' => 0.0, 'devoluciones' => 0.0, 'descuentos' => 0.0];
        $sinLineas = 0;

        foreach ($this->fetchDocumentos($desde, $hasta) as $w) {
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

        return [
            'filas'        => $agrupar === 'documento' ? $detalle : $this->cerrarGrupos($grupos, $agrupar),
            'totales'      => $totales,
            'advertencias' => $advertencias,
        ];
    }

    /**
     * Documentos del rango, ya normalizados con su signo, de uno en uno.
     *
     * El desglose base/ITBIS sale de factura_items en un solo LEFT JOIN agregado
     * (nada de una consulta por factura) y ese agregado solo suma las lineas de las
     * facturas del rango, no toda la tabla. El total manda `facturas.total`, que es
     * el MontoTotal firmado; las lineas solo reparten ese total entre base e ITBIS.
     *
     * Es un generador: quien lo recorre procesa cada documento al leerlo. Los nombres
     * de usuario se piden antes de abrir la consulta principal: en un solo tenant salen
     * de la misma conexion y no deben compartirla con una consulta en curso.
     *
     * Cada elemento trae `fila` (la fila del detalle, con vendedor y caja), las claves de
     * vendedor y caja con las que las vistas agrupan y el `descuento` de sus líneas.
     *
     * @return Generator<int, array{fila: array, vendedor_clave: string, caja_clave: string, descuento: float}>
     */
    private function fetchDocumentos(string $desde, string $hasta): Generator
    {
        $tipos = array_merge(self::TIPOS_VENTA, self::TIPOS_NOTA);
        $marcas = implode(',', array_fill(0, count($tipos), '?'));
        $ambiente = AmbienteResolver::active();
        $usuarios = $this->nombresUsuarios();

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
                WHERE f.date >= ? AND f.date < ?
                  AND (f.tipo_ecf IS NULL OR f.tipo_ecf IN ({$marcas}))
                  AND f.estado_dgii NOT LIKE '%RECHAZADO%'
                  AND (f.estado_dgii NOT IN (" . EstadosEcf::sql(EstadosEcf::EN_VUELO) . ") OR f.pos_idempotency_key IS NOT NULL)";

        // El rango viaja dos veces: primero el del agregado de lineas (sus ? van antes en el
        // SQL) y luego el de los documentos.
        $inicio = $desde . ' 00:00:00';
        $fin = $this->diaSiguiente($hasta);
        $params = [$inicio, $fin, $inicio, $fin];
        foreach ($tipos as $t) {
            $params[] = $t;
        }

        // Mismo criterio que listados y stats: con un ambiente activo, la data de
        // otro ambiente (pruebas de certificacion) no puede contaminar los montos.
        // Las simples no tienen ambiente, por eso el OR.
        if ($ambiente !== null) {
            $sql .= ' AND (f.tipo_ecf IS NULL OR f.ambiente_dgii = ?)';
            $params[] = $ambiente;
        }
        $sql .= ' ORDER BY f.date, f.id';

        $stmt = $this->conexion->prepare($sql);
        $stmt->execute($params);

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
