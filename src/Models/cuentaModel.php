<?php

require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../AmbienteResolver.php';
require_once __DIR__ . '/../Utils/Cuentas/CuentaReglas.php';
require_once __DIR__ . '/../Utils/Cuentas/CuentaSincronizador.php';

/**
 * cuentaModel — Cuentas por cobrar y por pagar (docs/modules/cuentas.md): arranque, listas, totales, detalle, abonos y
 * saldos iniciales sobre las tablas cuentas*. Las cuentas de documentos las pone al dia CuentaSincronizador.
 *
 * Las escrituras devuelven ['success', data] o ['error', mensaje, http, codigo, data] (como cobroModel). El unico SQL
 * que no es igual en MySQL y SQLite es el bloqueo de fila (FOR UPDATE).
 */
class cuentaModel
{
    public const AVISO_SIN_SINCRONIZAR = 'No se pudieron poner al día las cuentas: lo que ves puede estar atrasado.';
    public const AVISO_ANULADA_CON_ABONOS = 'Esta cuenta se anuló y tiene abonos: regístralos en la cuenta nueva.';

    public const MSG_NO_EXISTE = 'Esta cuenta ya no existe. Actualiza la lista.';
    public const MSG_NO_ABONO = 'Este abono ya no existe. Actualiza la lista.';
    public const MSG_ANULADA = 'Esta cuenta está anulada: no se le puede abonar.';
    public const MSG_CLAVE_OTROS_DATOS = 'Esta operación ya se registró con otros datos. Actualiza la lista y vuelve a intentarlo.';
    public const MSG_CLAVE_ANULADA = 'Ese abono ya se registró y después se anuló. Vuelve a registrarlo desde cero.';
    public const MSG_AUTOMATICO = 'Este abono es una nota de crédito aplicada sola: se anula sola si la nota deja de valer.';
    public const MSG_DE_DOCUMENTO = 'Esta cuenta viene de un documento: no se anula a mano.';
    public const MSG_TIENE_ABONOS = 'Esta cuenta tiene abonos: anúlalos primero.';
    public const MSG_SIN_ARRANQUE = 'Primero elige desde qué fecha llevas tus cuentas.';
    public const MSG_SOLO_ADMIN = 'Solo un administrador puede cambiar la fecha de arranque.';
    public const MSG_ARRANQUE_FIJO = 'Ya hay abonos o saldos iniciales: la fecha de arranque no se puede cambiar.';
    public const MOTIVO_PAGO_CUENTA_ANULADA = 'Cuenta anulada';
    public const MOTIVO_PAGO_NO_ACEPTADA = 'La DGII no la aceptó';

    private const MSG_GUARDAR = 'No se pudo guardar. Intenta de nuevo.';

    /** Abonos puestos a mano y vigentes de una cuenta (alias c). */
    private const MANUALES = '(SELECT COUNT(*) FROM cuenta_abonos a WHERE a.cuenta_id = c.id AND a.anulado_at IS NULL AND a.automatico = 0)';
    private const SALDO = 'ROUND(c.monto - c.abonado, 2)';

    private PDO $db;
    private bool $mysql;
    private string $ambiente;
    /** @var callable(): string */
    private $reloj;
    private CuentaSincronizador $sincronizador;

    /**
     * @param PDO|null $conexion la base de la empresa de la peticion (Database) si no se pasa
     * @param callable|null $reloj devuelve 'AAAA-MM-DD HH:MM:SS' en hora de RD; el de PHP si no se pasa
     * @param string|null $ambiente el activo si no se pasa (sin resolver, ecf)
     */
    public function __construct(?PDO $conexion = null, ?callable $reloj = null, ?string $ambiente = null)
    {
        $this->db = $conexion ?? Database::getInstance()->getConnection();
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->reloj = $reloj ?? static fn(): string => date('Y-m-d H:i:s');
        $this->ambiente = $ambiente ?? AmbienteResolver::active() ?? 'ecf';
        $this->sincronizador = new CuentaSincronizador($this->db, $this->ambiente, $this->reloj);
    }

    public function hoy(): string
    {
        return substr(($this->reloj)(), 0, 10);
    }

    /** null si las cuentas quedaron al dia; si no, el aviso para la pantalla (el error va al log, no se lanza). */
    public function sincronizar(): ?string
    {
        try {
            $this->sincronizador->sincronizar();
            return null;
        } catch (Throwable $e) {
            error_log('[cuentas] sincronizar: ' . $e->getMessage());
            return self::AVISO_SIN_SINCRONIZAR;
        }
    }

    // ========================================================================
    // Fecha de arranque
    // ========================================================================

    public function arranque(): ?string
    {
        $v = $this->db->query('SELECT fecha_arranque FROM cuentas_config WHERE id = 1')->fetchColumn();
        return $v === false || $v === null ? null : substr((string) $v, 0, 10);
    }

    /** La primera vez la pone cualquiera; corregirla, un administrador y mientras no haya abonos ni saldos iniciales. */
    public function arranqueEditable(bool $esAdmin): bool
    {
        return $this->arranque() === null || ($esAdmin && !$this->arranqueFijo());
    }

    public function guardarArranque(string $fecha, bool $esAdmin, ?int $userId): array
    {
        $r = $this->protegido(function () use ($fecha, $esAdmin, $userId): array {
            $actual = $this->arranque();
            $datos = [':f' => $fecha, ':u' => $userId, ':t' => ($this->reloj)()];
            if ($actual === null) {
                $this->db->prepare('INSERT INTO cuentas_config (id, fecha_arranque, user_id, updated_at) VALUES (1, :f, :u, :t)')->execute($datos);
                return ['success', []];
            }
            if ($actual === $fecha) {
                return ['success', []];
            }
            if (!$esAdmin) {
                return self::err(self::MSG_SOLO_ADMIN, 403);
            }
            // Bloquea la configuracion: dos correcciones a la vez no se cruzan.
            $this->db->query('SELECT fecha_arranque FROM cuentas_config WHERE id = 1' . $this->paraActualizar())->fetchColumn();
            if ($this->arranqueFijo()) {
                return self::err(self::MSG_ARRANQUE_FIJO, 409, 'ARRANQUE_FIJO');
            }
            $this->db->prepare('UPDATE cuentas_config SET fecha_arranque = :f, user_id = :u, updated_at = :t WHERE id = 1')->execute($datos);
            // Se rehacen desde los documentos: solo quedaban abonos automaticos.
            $this->db->exec('DELETE FROM cuenta_abonos WHERE automatico = 1');
            $this->db->exec("DELETE FROM cuentas WHERE origen <> 'saldo'");
            return ['success', []];
        });
        if ($r[0] !== 'success') {
            return $r;
        }
        $this->sincronizar();
        return ['success', ['fecha_arranque' => $fecha, 'editable' => $this->arranqueEditable($esAdmin)]];
    }

    /** ¿Ya hay abonos puestos a mano (tambien anulados) o saldos iniciales? */
    private function arranqueFijo(): bool
    {
        return (int) $this->db->query("SELECT (SELECT COUNT(*) FROM cuenta_abonos WHERE automatico = 0)
                                             + (SELECT COUNT(*) FROM cuentas WHERE origen = 'saldo')")->fetchColumn() > 0;
    }

    // ========================================================================
    // Consultas
    // ========================================================================

    public function listar(string $tipo, array $filtros): array
    {
        $params = [':tipo' => $tipo];
        $donde = 'c.tipo = :tipo AND ' . $this->condicionEstado($filtros['estado'], $params);
        if ($filtros['query'] !== null) {
            $digitos = preg_replace('/\D/', '', $filtros['query']);
            $donde .= ' AND (c.tercero_nombre LIKE :q1 OR c.tercero_rnc LIKE :q2 OR c.documento LIKE :q3)';
            $params += [':q1' => "%{$filtros['query']}%", ':q2' => '%' . ($digitos !== '' ? $digitos : $filtros['query']) . '%', ':q3' => "%{$filtros['query']}%"];
        }
        $st = $this->db->prepare("SELECT COUNT(*) FROM cuentas c WHERE {$donde}");
        $st->execute($params);
        $total = (int) $st->fetchColumn();
        $st = $this->db->prepare('SELECT c.*, ' . self::MANUALES . " AS manuales FROM cuentas c WHERE {$donde}
                                   ORDER BY c.fecha_vencimiento, c.id LIMIT :limite OFFSET :desde");
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':limite', (int) $filtros['pageSize'], PDO::PARAM_INT);
        $st->bindValue(':desde', (int) $filtros['offset'], PDO::PARAM_INT);
        $st->execute();
        return ['success', [
            'filas' => array_map($this->cuentaJson(...), $st->fetchAll(PDO::FETCH_ASSOC)),
            'pagination' => ['page' => $filtros['page'], 'pageSize' => $filtros['pageSize'], 'total' => $total,
                'totalPages' => (int) ceil($total / $filtros['pageSize'])],
        ]];
    }

    public function resumen(string $tipo): array
    {
        return ['success', $this->totales($this->filasDe($tipo, 'c.anulada_at IS NULL AND ' . self::SALDO . ' > 0', []))];
    }

    /** Todas las cuentas de un tercero (client_id, rnc o nombre) con sus totales. */
    public function estadoCuenta(string $tipo, array $tercero): array
    {
        if (isset($tercero['client_id'])) {
            [$donde, $valor] = ['c.client_id = :v', (int) $tercero['client_id']];
        } elseif (isset($tercero['rnc'])) {
            [$donde, $valor] = ['c.tercero_rnc = :v', preg_replace('/\D/', '', (string) $tercero['rnc'])];
        } elseif (isset($tercero['nombre'])) {
            [$donde, $valor] = ['c.tercero_nombre = :v', (string) $tercero['nombre']];
        } else {
            return self::err($tipo === 'cobrar' ? CuentaReglas::MSG_CLIENTE : CuentaReglas::MSG_PROVEEDOR, 422);
        }
        $filas = $this->filasDe($tipo, $donde, [':v' => $valor]);
        $ultima = $filas === [] ? null : $filas[count($filas) - 1];
        return ['success', [
            'tercero' => [
                'client_id' => isset($tercero['client_id']) ? (int) $tercero['client_id'] : null,
                'nombre' => $ultima === null ? (string) ($tercero['nombre'] ?? '') : $ultima['tercero_nombre'],
                'rnc' => $ultima['tercero_rnc'] ?? null,
            ],
            'resumen' => $this->totales($filas),
            'filas' => array_map($this->cuentaJson(...), $filas),
        ]];
    }

    public function detalle(string $tipo, int $id): array
    {
        $c = $this->fila($tipo, $id);
        if ($c === null) {
            return self::err(self::MSG_NO_EXISTE, 404);
        }
        $st = $this->db->prepare('SELECT * FROM cuenta_abonos WHERE cuenta_id = :c ORDER BY fecha, id');
        $st->execute([':c' => $id]);
        $desglose = $this->sincronizador->desglose($c);
        $numero = static fn(int $c): float => CobroReglas::aNumero($c);
        return ['success', [
            'cuenta' => $this->cuentaJson($c),
            'abonos' => array_map(self::abonoJson(...), $st->fetchAll(PDO::FETCH_ASSOC)),
            'desglose' => ['total' => $numero($desglose['total_c']), 'retencion_itbis' => $numero($desglose['retencion_itbis_c']),
                'retencion_isr' => $numero($desglose['retencion_isr_c']), 'abono_documento' => $numero($desglose['abono_documento_c'])],
            'notas' => array_map(static fn(array $n): array => ['ncf' => $n['ncf'], 'fecha' => $n['fecha'], 'monto' => $numero($n['monto_c']),
                'aplicado' => $numero($n['aplicado_c']), 'excedente' => $numero($n['excedente_c'])], $this->sincronizador->notasDeCuenta($id)),
        ]];
    }

    /**
     * Lista de pagos a proveedores (docs/specs/pagos-a-proveedores.md): los abonos puestos a mano en las cuentas por
     * pagar y lo que se pago al registrarlo (compras de contado y gastos menores, desde el arranque). Las dos fuentes se
     * juntan, filtran, ordenan y paginan en PHP (sin UNION). Los totales son del filtro completo y la lista de
     * proveedores, de todo.
     *
     * @param array $filtros la salida de CuentaReglas::validarFiltrosPagos
     */
    public function pagos(array $filtros): array
    {
        $arranque = $this->arranque();
        $filas = $arranque === null ? [] : array_merge($this->abonosPagados(), $this->pagadosAlRegistrar($arranque));
        // La mas nueva primero; a igual fecha, el id mayor (abonos y compras no comparten ids: el tipo desempata).
        usort($filas, static fn(array $a, array $b): int => [$b['fecha'], $b['id'], $b['tipo']] <=> [$a['fecha'], $a['id'], $a['tipo']]);
        $proveedores = self::proveedoresDe($filas);
        $filas = array_values(array_filter($filas, static fn(array $f): bool => self::pagoPasa($f, $filtros)));

        $pagado = $sinDinero = 0;
        foreach ($filas as $f) {
            if ($f['anulado']) {
                continue;
            }
            if (in_array($f['metodo'], CuentaReglas::SIN_DINERO, true)) {
                $sinDinero += CobroReglas::centavosDb($f['monto']);
            } else {
                $pagado += CobroReglas::centavosDb($f['monto']);
            }
        }
        return ['success', [
            'filas' => array_slice($filas, $filtros['offset'], $filtros['pageSize']),
            'totales' => ['pagado' => CobroReglas::aDecimal($pagado), 'no_monetario' => CobroReglas::aDecimal($sinDinero)],
            'proveedores' => $proveedores,
            'pagination' => ['page' => $filtros['page'], 'pageSize' => $filtros['pageSize'], 'total' => count($filas),
                'totalPages' => (int) ceil(count($filas) / $filtros['pageSize'])],
        ]];
    }

    /** @return list<array> los abonos puestos a mano; uno anulado, o en una cuenta anulada, sale como anulado */
    private function abonosPagados(): array
    {
        $filas = [];
        foreach ($this->consulta("SELECT a.id, a.cuenta_id, a.monto, a.fecha, a.metodo, a.observaciones, a.anulado_at, a.motivo_anulacion,
                                         c.gasto_id, c.tercero_nombre, c.tercero_rnc, c.documento, c.anulada_at
                                    FROM cuenta_abonos a JOIN cuentas c ON c.id = a.cuenta_id
                                   WHERE c.tipo = 'pagar' AND a.automatico = 0") as $a) {
            $abonoAnulado = $a['anulado_at'] !== null;
            $cuentaAnulada = $a['anulada_at'] !== null;
            $filas[] = self::filaPago('abono', $a, [
                'cuenta_id' => (int) $a['cuenta_id'], 'gasto_id' => $a['gasto_id'] === null ? null : (int) $a['gasto_id'],
                'proveedor' => ['nombre' => (string) $a['tercero_nombre'], 'rnc' => $a['tercero_rnc']], 'documento' => (string) $a['documento'],
                'metodo' => $a['metodo'], 'monto' => $a['monto'], 'observaciones' => $a['observaciones'],
                'anulado' => $abonoAnulado || $cuentaAnulada,
                'anulado_motivo' => ($abonoAnulado ? $a['motivo_anulacion'] : null) ?? ($cuentaAnulada ? self::MOTIVO_PAGO_CUENTA_ANULADA : null),
            ]);
        }
        return $filas;
    }

    /**
     * Lo que se paga al registrarlo: compras de contado y gastos menores (todo menos E34). La misma compra escrita dos
     * veces cuenta una; si alguna es a credito o tiene cuenta viva, se debe y no es un pago.
     *
     * @return list<array>
     */
    private function pagadosAlRegistrar(string $arranque): array
    {
        $cuentas = $this->consulta("SELECT gasto_id, clave_compra FROM cuentas WHERE tipo = 'pagar' AND anulada_at IS NULL");
        $conCuenta = array_flip(array_filter(array_column($cuentas, 'gasto_id')));
        $claves = array_flip(array_filter(array_column($cuentas, 'clave_compra')));

        $grupos = [];
        foreach ($this->gastosDesde($arranque) as $g) {
            if (!str_ends_with(strtoupper((string) $g['estado_dgii']), '_ARCHIVADO')) {
                $grupos[CuentaReglas::claveCompra($g['rnc_proveedor'], $g['ncf']) ?? "g{$g['id']}"][] = $g;
            }
        }
        $filas = [];
        foreach ($grupos as $clave => $grupo) {
            $seDebe = isset($claves[$clave]);
            foreach ($grupo as $g) {
                $seDebe = $seDebe || (int) $g['tipo_pago'] === 2 || isset($conCuenta[$g['id']]);
            }
            if ($seDebe) {
                continue;
            }
            $validas = array_values(array_filter($grupo, static fn(array $g): bool => !CuentaReglas::noAceptada((string) $g['tipo_gasto'], $g['estado_dgii'])));
            $g = $validas[0] ?? $grupo[0];
            if (CobroReglas::centavosDb($g['total']) <= 0) {
                continue;
            }
            $filas[] = self::filaPago('contado', $g, [
                'cuenta_id' => null, 'gasto_id' => (int) $g['id'],
                'proveedor' => ['nombre' => (string) $g['nombre_proveedor'], 'rnc' => preg_replace('/\D/', '', (string) $g['rnc_proveedor']) ?: null],
                'documento' => trim((string) $g['ncf']) !== '' ? (string) $g['ncf'] : 'Por emitir',
                'metodo' => $g['metodo_pago'] ?? null, 'monto' => $g['total'], 'observaciones' => null,
                'anulado' => $validas === [], 'anulado_motivo' => $validas === [] ? self::MOTIVO_PAGO_NO_ACEPTADA : null,
            ]);
        }
        return $filas;
    }

    /** Los gastos que pueden salir en Pagos. En una base sin la 047 salen sin forma de pago. */
    private function gastosDesde(string $arranque): array
    {
        $sql = "SELECT id, tipo_gasto, ncf, rnc_proveedor, nombre_proveedor, fecha, total, estado_dgii, tipo_pago%s
                  FROM gastos WHERE tipo_gasto <> 'E34' AND ambiente = :amb AND fecha >= :arranque ORDER BY id";
        $params = [':amb' => $this->ambiente, ':arranque' => $arranque];
        try {
            return $this->consulta(sprintf($sql, ', metodo_pago'), $params);
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), 'metodo_pago')) {
                throw $e;
            }
            return $this->consulta(sprintf($sql, ''), $params);
        }
    }

    /** Una fila de la lista de pagos. $de trae id y fecha; $resto, lo demas (monto como sale de la base). */
    private static function filaPago(string $tipo, array $de, array $resto): array
    {
        return ['tipo' => $tipo, 'id' => (int) $de['id'], 'cuenta_id' => $resto['cuenta_id'], 'gasto_id' => $resto['gasto_id'],
            'fecha' => substr((string) $de['fecha'], 0, 10), 'proveedor' => $resto['proveedor'], 'documento' => $resto['documento'],
            'metodo' => $resto['metodo'], 'monto' => CobroReglas::aNumero(CobroReglas::centavosDb($resto['monto'])),
            'anulado' => $resto['anulado'], 'anulado_motivo' => $resto['anulado_motivo'], 'observaciones' => $resto['observaciones']];
    }

    /** Cada proveedor una vez (por RNC; sin RNC, por nombre), con el nombre de su fila mas nueva, en orden alfabetico. */
    private static function proveedoresDe(array $filas): array
    {
        $por = [];
        foreach ($filas as $f) {
            $p = $f['proveedor'];
            if ($p['nombre'] !== '') {
                $por[$p['rnc'] ?? 'n:' . mb_strtolower($p['nombre'])] ??= $p;
            }
        }
        $lista = array_values($por);
        $orden = static fn(string $n): string => strtr(mb_strtolower($n), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n~']);
        usort($lista, static fn(array $a, array $b): int => strcmp($orden($a['nombre']), $orden($b['nombre'])));
        return $lista;
    }

    private static function pagoPasa(array $f, array $q): bool
    {
        if ($q['proveedor_rnc'] !== null && $f['proveedor']['rnc'] !== $q['proveedor_rnc']) {
            return false;
        }
        // Por nombre solo se filtra a quien no tiene RNC: el del mismo nombre con RNC es otro proveedor de la lista.
        if ($q['proveedor'] !== null
            && ($f['proveedor']['rnc'] !== null || mb_strtolower($f['proveedor']['nombre']) !== mb_strtolower($q['proveedor']))) {
            return false;
        }
        if ($q['documento'] !== null && !str_contains(mb_strtolower($f['documento']), mb_strtolower($q['documento']))) {
            return false;
        }
        return ($q['desde'] === null || $f['fecha'] >= $q['desde']) && ($q['hasta'] === null || $f['fecha'] <= $q['hasta']);
    }

    // ========================================================================
    // Abonos
    // ========================================================================

    /** @param array $datos la salida de CuentaReglas::validarAbono */
    public function registrarAbono(string $tipo, int $cuentaId, array $datos, ?int $userId): array
    {
        if ($this->fila($tipo, $cuentaId) === null) {
            return self::err(self::MSG_NO_EXISTE, 404);
        }
        try {
            // La cuenta se revisa contra su documento antes de abonarle.
            $this->sincronizador->revisarCuenta($cuentaId);
        } catch (Throwable $e) {
            error_log('[cuentas] revisar antes de abonar: ' . $e->getMessage());
            return self::err(self::MSG_GUARDAR, 500);
        }
        return $this->protegido(function () use ($tipo, $cuentaId, $datos, $userId): array {
            $c = $this->fila($tipo, $cuentaId, true);
            if ($c === null) {
                return self::err(self::MSG_NO_EXISTE, 404);
            }
            if ($datos['clave'] !== null) {
                $previo = $this->abonoPorClave($datos['clave']);
                if ($previo !== null) {
                    return $this->repeticion($previo, $tipo, $cuentaId, $datos);
                }
            }
            if ($c['anulada_at'] !== null) {
                return self::err(self::MSG_ANULADA, 409, 'CUENTA_ANULADA');
            }
            $saldo = max(0, CobroReglas::centavosDb($c['monto']) - CobroReglas::centavosDb($c['abonado']));
            if ($datos['monto_c'] > $saldo) {
                return self::err('El abono (' . CobroReglas::texto($datos['monto_c']) . ') es mayor que el saldo (' . CobroReglas::texto($saldo) . '). Escribe ese saldo o menos.',
                    422, 'EXCEDE_SALDO', ['saldo' => CobroReglas::aNumero($saldo)]);
            }
            try {
                $this->db->prepare('INSERT INTO cuenta_abonos (cuenta_id, monto, fecha, metodo, observaciones, idempotency_key, user_id, created_at)
                                     VALUES (:c, :m, :f, :me, :o, :k, :u, :t)')->execute([
                    ':c' => $cuentaId, ':m' => CobroReglas::aDecimal($datos['monto_c']), ':f' => $datos['fecha'], ':me' => $datos['metodo'],
                    ':o' => $datos['observaciones'], ':k' => $datos['clave'], ':u' => $userId, ':t' => ($this->reloj)(),
                ]);
            } catch (PDOException $e) {
                if (self::esDuplicado($e)) {
                    return self::err(self::MSG_CLAVE_OTROS_DATOS, 409, 'CLAVE_CON_OTROS_DATOS');
                }
                throw $e;
            }
            $abonoId = (int) $this->db->lastInsertId();
            $this->recalcular($cuentaId);
            return ['success', $this->resultadoAbono($tipo, $cuentaId, $abonoId, false)];
        });
    }

    public function anularAbono(string $tipo, int $abonoId, ?string $motivo, ?int $userId): array
    {
        $abono = $this->abonoDe($tipo, $abonoId);
        if ($abono === null) {
            return self::err(self::MSG_NO_ABONO, 404);
        }
        if ((int) $abono['automatico'] === 1) {
            return self::err(self::MSG_AUTOMATICO, 409, 'ABONO_AUTOMATICO');
        }
        $cuentaId = (int) $abono['cuenta_id'];
        if ($abono['anulado_at'] !== null) {
            return ['success', $this->resultadoAbono($tipo, $cuentaId, $abonoId, true)];
        }
        $r = $this->protegido(function () use ($tipo, $cuentaId, $abonoId, $motivo, $userId): array {
            $this->fila($tipo, $cuentaId, true);
            $st = $this->db->prepare('UPDATE cuenta_abonos SET anulado_at = :t, motivo_anulacion = :m, anulado_por = :u
                                       WHERE id = :id AND anulado_at IS NULL');
            $st->execute([':t' => ($this->reloj)(), ':m' => $motivo, ':u' => $userId, ':id' => $abonoId]);
            $this->recalcular($cuentaId);
            return ['success', ['repetido' => $st->rowCount() === 0]];
        });
        if ($r[0] !== 'success') {
            return $r;
        }
        try {
            // Lo que libera puede volver a ocuparlo una nota de credito.
            $this->sincronizador->revisarCuenta($cuentaId);
        } catch (Throwable $e) {
            error_log('[cuentas] revisar despues de anular: ' . $e->getMessage());
        }
        return ['success', $this->resultadoAbono($tipo, $cuentaId, $abonoId, $r[1]['repetido'])];
    }

    // ========================================================================
    // Saldos iniciales
    // ========================================================================

    /** @param array $datos la salida de CuentaReglas::validarSaldo */
    public function crearSaldo(string $tipo, array $datos, ?int $userId): array
    {
        return $this->protegido(function () use ($tipo, $datos, $userId): array {
            if ($this->arranque() === null) {
                return self::err(self::MSG_SIN_ARRANQUE, 409, 'FALTA_ARRANQUE');
            }
            if ($datos['clave'] !== null && ($previa = $this->cuentaPorClave($datos['clave'])) !== null) {
                return $this->repeticionSaldo($previa, $tipo, $datos);
            }
            $tercero = $this->tercero($tipo, $datos['tercero_id']);
            if ($tercero === null) {
                return self::err($tipo === 'cobrar' ? CuentaReglas::MSG_CLIENTE_NO_EXISTE : CuentaReglas::MSG_PROVEEDOR_NO_EXISTE, 422);
            }
            $ahora = ($this->reloj)();
            try {
                $this->db->prepare("INSERT INTO cuentas (tipo, origen, client_id, tercero_nombre, tercero_rnc, documento, tipo_documento,
                                                         fecha, fecha_vencimiento, monto, idempotency_key, user_id, created_at, updated_at)
                                     VALUES (:tipo, 'saldo', :cl, :n, :r, :d, 'Saldo', :f, :v, :m, :k, :u, :t1, :t2)")->execute([
                    ':tipo' => $tipo, ':cl' => $tipo === 'cobrar' ? $datos['tercero_id'] : null, ':n' => $tercero['nombre'], ':r' => $tercero['rnc'],
                    ':d' => $datos['documento'], ':f' => $datos['fecha'], ':v' => $datos['fecha_vencimiento'], ':m' => CobroReglas::aDecimal($datos['monto_c']),
                    ':k' => $datos['clave'], ':u' => $userId, ':t1' => $ahora, ':t2' => $ahora,
                ]);
            } catch (PDOException $e) {
                if (self::esDuplicado($e)) {
                    return self::err(self::MSG_CLAVE_OTROS_DATOS, 409, 'CLAVE_CON_OTROS_DATOS');
                }
                throw $e;
            }
            $id = (int) $this->db->lastInsertId();
            return ['success', ['cuenta' => $this->cuentaJson($this->fila($tipo, $id) ?? []), 'repetido' => false]];
        });
    }

    public function anularSaldo(string $tipo, int $cuentaId, ?string $motivo, ?int $userId): array
    {
        return $this->protegido(function () use ($tipo, $cuentaId, $motivo): array {
            $c = $this->fila($tipo, $cuentaId, true);
            if ($c === null) {
                return self::err(self::MSG_NO_EXISTE, 404);
            }
            if ($c['origen'] !== 'saldo') {
                return self::err(self::MSG_DE_DOCUMENTO, 409, 'CUENTA_DE_DOCUMENTO');
            }
            $repetido = $c['anulada_at'] !== null;
            if (!$repetido) {
                if ((int) $c['manuales'] > 0) {
                    return self::err(self::MSG_TIENE_ABONOS, 409, 'TIENE_ABONOS');
                }
                $ahora = ($this->reloj)();
                $this->db->prepare('UPDATE cuentas SET anulada_at = :a, anulada_motivo = :m, updated_at = :t WHERE id = :id')
                    ->execute([':a' => $ahora, ':m' => $motivo ?? 'Anulado por el usuario.', ':t' => $ahora, ':id' => $cuentaId]);
            }
            return ['success', ['cuenta' => $this->cuentaJson($this->fila($tipo, $cuentaId) ?? []), 'repetido' => $repetido]];
        });
    }

    // ========================================================================
    // Ayudas
    // ========================================================================

    private function condicionEstado(string $estado, array &$params): string
    {
        $abierta = 'c.anulada_at IS NULL AND ' . self::SALDO . ' > 0';
        if (in_array($estado, [CuentaReglas::VENCIDA, CuentaReglas::PARCIAL, CuentaReglas::PENDIENTE], true)) {
            $params[':hoy'] = $this->hoy();
        }
        return match ($estado) {
            'todas' => '1 = 1',
            CuentaReglas::ANULADA => 'c.anulada_at IS NOT NULL',
            CuentaReglas::SALDADA => 'c.anulada_at IS NULL AND ' . self::SALDO . ' <= 0',
            CuentaReglas::VENCIDA => "{$abierta} AND c.fecha_vencimiento < :hoy",
            CuentaReglas::PARCIAL => "{$abierta} AND c.fecha_vencimiento >= :hoy AND c.abonado > 0",
            CuentaReglas::PENDIENTE => "{$abierta} AND c.fecha_vencimiento >= :hoy AND c.abonado <= 0",
            default => "(({$abierta}) OR (c.anulada_at IS NOT NULL AND " . self::MANUALES . ' > 0))',
        };
    }

    private function filasDe(string $tipo, string $donde, array $params): array
    {
        $st = $this->db->prepare('SELECT c.*, ' . self::MANUALES . " AS manuales FROM cuentas c WHERE c.tipo = :tipo AND ({$donde})
                                   ORDER BY c.fecha_vencimiento, c.id");
        $st->execute([':tipo' => $tipo] + $params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function fila(string $tipo, int $id, bool $bloquear = false): ?array
    {
        $st = $this->db->prepare('SELECT c.*, ' . self::MANUALES . ' AS manuales FROM cuentas c WHERE c.id = :id AND c.tipo = :tipo'
            . ($bloquear ? $this->paraActualizar() : ''));
        $st->execute([':id' => $id, ':tipo' => $tipo]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function cuentaPorClave(string $clave): ?array
    {
        $st = $this->db->prepare('SELECT c.*, ' . self::MANUALES . ' AS manuales FROM cuentas c WHERE c.idempotency_key = :k');
        $st->execute([':k' => $clave]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function repeticionSaldo(array $previa, string $tipo, array $datos): array
    {
        $igual = $previa['tipo'] === $tipo && $previa['origen'] === 'saldo'
            && CobroReglas::centavosDb($previa['monto']) === $datos['monto_c']
            && substr((string) $previa['fecha_vencimiento'], 0, 10) === $datos['fecha_vencimiento']
            && (string) $previa['documento'] === $datos['documento']
            && ($tipo !== 'cobrar' || $previa['client_id'] === null || (int) $previa['client_id'] === $datos['tercero_id']);
        return $igual
            ? ['success', ['cuenta' => $this->cuentaJson($previa), 'repetido' => true]]
            : self::err(self::MSG_CLAVE_OTROS_DATOS, 409, 'CLAVE_CON_OTROS_DATOS');
    }

    private function abonoPorClave(string $clave): ?array
    {
        $st = $this->db->prepare('SELECT * FROM cuenta_abonos WHERE idempotency_key = :k');
        $st->execute([':k' => $clave]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function repeticion(array $previo, string $tipo, int $cuentaId, array $datos): array
    {
        $igual = (int) $previo['cuenta_id'] === $cuentaId
            && CobroReglas::centavosDb($previo['monto']) === $datos['monto_c']
            && substr((string) $previo['fecha'], 0, 10) === $datos['fecha']
            && (string) $previo['metodo'] === $datos['metodo']
            && (string) ($previo['observaciones'] ?? '') === (string) ($datos['observaciones'] ?? '');
        if (!$igual) {
            return self::err(self::MSG_CLAVE_OTROS_DATOS, 409, 'CLAVE_CON_OTROS_DATOS');
        }
        if ($previo['anulado_at'] !== null) {
            return self::err(self::MSG_CLAVE_ANULADA, 409, 'ABONO_ANULADO');
        }
        return ['success', $this->resultadoAbono($tipo, $cuentaId, (int) $previo['id'], true)];
    }

    /** El abono, si es de una cuenta de ese tipo. */
    private function abonoDe(string $tipo, int $abonoId): ?array
    {
        $st = $this->db->prepare('SELECT a.* FROM cuenta_abonos a JOIN cuentas c ON c.id = a.cuenta_id WHERE a.id = :id AND c.tipo = :tipo');
        $st->execute([':id' => $abonoId, ':tipo' => $tipo]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function resultadoAbono(string $tipo, int $cuentaId, int $abonoId, bool $repetido): array
    {
        return ['cuenta' => $this->cuentaJson($this->fila($tipo, $cuentaId) ?? []), 'abono' => self::abonoJson($this->abonoDe($tipo, $abonoId) ?? []),
            'repetido' => $repetido];
    }

    /** El cliente o el proveedor de un saldo inicial: nombre y RNC en digitos; null si no existe. */
    private function tercero(string $tipo, int $id): ?array
    {
        $st = $this->db->prepare($tipo === 'cobrar'
            ? 'SELECT razon_social, company_name, client_name, rnc FROM clients WHERE id = :id'
            : 'SELECT nombre, rnc FROM proveedores WHERE id = :id');
        $st->execute([':id' => $id]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
        if (!$f) {
            return null;
        }
        $nombre = '';
        foreach ($tipo === 'cobrar' ? ['razon_social', 'company_name', 'client_name'] : ['nombre'] as $col) {
            if (trim((string) ($f[$col] ?? '')) !== '') {
                $nombre = (string) $f[$col];
                break;
            }
        }
        return ['nombre' => $nombre, 'rnc' => preg_replace('/\D/', '', (string) ($f['rnc'] ?? '')) ?: null];
    }

    private function recalcular(int $cuentaId): void
    {
        $this->db->prepare('UPDATE cuentas SET abonado = (SELECT COALESCE(SUM(monto), 0) FROM cuenta_abonos
                             WHERE cuenta_id = :a AND anulado_at IS NULL), updated_at = :t WHERE id = :b')
            ->execute([':a' => $cuentaId, ':t' => ($this->reloj)(), ':b' => $cuentaId]);
    }

    private function totales(array $filas): array
    {
        $tramos = ['vigente' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_mas' => 0];
        $total = 0;
        $vencido = 0;
        $hoy = $this->hoy();
        foreach ($filas as $c) {
            $saldo = CobroReglas::centavosDb($c['monto']) - CobroReglas::centavosDb($c['abonado']);
            if ($c['anulada_at'] !== null || $saldo <= 0) {
                continue;
            }
            $tramo = CuentaReglas::tramo(substr((string) $c['fecha_vencimiento'], 0, 10), $hoy);
            $tramos[$tramo] += $saldo;
            $total += $saldo;
            $vencido += $tramo === 'vigente' ? 0 : $saldo;
        }
        return ['total' => CobroReglas::aNumero($total), 'vencido' => CobroReglas::aNumero($vencido), 'tramos' => array_map(CobroReglas::aNumero(...), $tramos)];
    }

    private function cuentaJson(array $c): array
    {
        $monto = CobroReglas::centavosDb($c['monto']);
        $abonado = CobroReglas::centavosDb($c['abonado']);
        $anulada = $c['anulada_at'] !== null;
        $manuales = (int) $c['manuales'];
        $vence = substr((string) $c['fecha_vencimiento'], 0, 10);
        return [
            'id' => (int) $c['id'], 'tipo' => $c['tipo'], 'origen' => $c['origen'], 'documento' => $c['documento'],
            'tipo_documento' => $c['tipo_documento'], 'fecha' => substr((string) $c['fecha'], 0, 10), 'fecha_vencimiento' => $vence,
            'tercero' => ['client_id' => $c['client_id'] === null ? null : (int) $c['client_id'], 'nombre' => $c['tercero_nombre'], 'rnc' => $c['tercero_rnc']],
            'monto' => CobroReglas::aNumero($monto), 'abonado' => CobroReglas::aNumero($abonado), 'saldo' => CobroReglas::aNumero(max(0, $monto - $abonado)),
            'estado' => CuentaReglas::estado($anulada, $monto, $abonado, $vence, $this->hoy()),
            'con_abonos' => $manuales > 0,
            'aviso' => !$anulada ? $c['aviso'] : ($manuales > 0 ? self::AVISO_ANULADA_CON_ABONOS : $c['anulada_motivo']),
        ];
    }

    private static function abonoJson(array $a): array
    {
        return [
            'id' => (int) $a['id'], 'monto' => CobroReglas::aNumero(CobroReglas::centavosDb($a['monto'])), 'fecha' => substr((string) $a['fecha'], 0, 10),
            'metodo' => $a['metodo'], 'observaciones' => $a['observaciones'], 'automatico' => (int) $a['automatico'] === 1,
            'nota_ncf' => $a['nota_ncf'], 'anulado' => $a['anulado_at'] !== null, 'motivo_anulacion' => $a['motivo_anulacion'],
            'created_at' => $a['created_at'],
        ];
    }

    private function consulta(string $sql, array $params = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function paraActualizar(): string
    {
        return $this->mysql ? ' FOR UPDATE' : '';
    }

    /**
     * Corre $fn en una transaccion: ['success', ...] la confirma, un ['error', ...] la deshace. Un PDOException deshace,
     * va al error_log y sale como un 500 con texto neutro.
     *
     * @param callable():array $fn
     */
    private function protegido(callable $fn): array
    {
        $propia = !$this->db->inTransaction();
        try {
            if ($propia) {
                $this->db->beginTransaction();
            }
            $r = $fn();
            if ($propia && $this->db->inTransaction()) {
                $r[0] === 'success' ? $this->db->commit() : $this->db->rollBack();
            }
            return $r;
        } catch (PDOException $e) {
            if ($propia && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[cuentas] ' . $e->getMessage());
            return self::err(self::MSG_GUARDAR, 500);
        }
    }

    private static function esDuplicado(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062 || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }

    private static function err(string $texto, int $http, ?string $codigo = null, ?array $data = null): array
    {
        return ['error', $texto, $http, $codigo, $data];
    }
}
