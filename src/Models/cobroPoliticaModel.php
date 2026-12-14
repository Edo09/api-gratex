<?php
require_once __DIR__ . '/cobroModel.php';
require_once __DIR__ . '/../MasterDatabase.php';
require_once __DIR__ . '/../AmbienteResolver.php';
require_once __DIR__ . '/../Utils/Cobros/CobroReglas.php';
require_once __DIR__ . '/../Utils/Cobros/CobroPolitica.php';

/**
 * Los ajustes del aviso de vencimiento y del bloqueo de emision de los tenants APP (tablas cobro_politica y
 * cobro_politica_empresa de la master, migracion master 027) y el estado de pago de cada empresa. Las decisiones (que dice el
 * aviso, desde cuando se bloquea) viven en CobroPolitica; aqui solo hay SQL. Reglas y valores por defecto:
 * docs/modules/cobros.md.
 *
 *   - Lo GENERAL es una sola fila (id 1); sin la fila valen los valores por defecto (CobroPolitica::GENERAL_POR_DEFECTO).
 *   - La EXCEPCION de una empresa es una fila por unidad de cobro (la cabeza de su grupo, o la empresa sola); sin fila vale lo
 *     general. Las cinco claves en null borran la fila.
 *   - El estado de pago NO se guarda: se deriva del cobro abierto mas antiguo de la unidad, de hoy y de los ajustes. Un abono
 *     no cierra un cobro (sigue abierto mientras tenga saldo), y un cobro cancelado o pagado no cuenta.
 *   - "Quien es el cliente" y "cual es su unidad" son los de cobroModel (ORIGEN_TENANTS): una hermana de un grupo ve el cobro de
 *     su cabeza, una empresa marcada "No paga" no ve nada y una unidad excluida ("No es un cliente") tampoco.
 *
 * SIN DATOS: las lecturas devuelven null cuando las tablas no se pueden leer (la 027 no se ha corrido, la master no responde): quien
 * llama decide, y la app NUNCA se detiene por eso (fail-open). Las escrituras devuelven ['error', texto llano, 500]; el detalle del
 * error va al error_log, no a la pantalla.
 *
 * El PDO y el reloj se pueden inyectar: las pruebas corren con SQLite en memoria. Las escrituras no tocan nada fuera de las dos
 * tablas de ajustes.
 */
class cobroPoliticaModel
{
    public const MSG_GUARDAR_GENERAL = 'No se pudo guardar la configuración de avisos. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.';
    public const MSG_GUARDAR_EXCEPCION = 'No se pudo guardar la excepción de la empresa. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.';

    /** Las columnas de lo general, en el orden en que se devuelven (el mismo de CobroPolitica::GENERAL_POR_DEFECTO). */
    private const COLUMNAS_GENERAL = ['aviso_activo', 'aviso_dias_antes', 'aviso_texto', 'bloqueo_activo', 'bloqueo_dias_gracia', 'bloqueo_texto'];
    /** Las cinco claves de una excepcion, en el orden en que se devuelven. */
    private const COLUMNAS_EXCEPCION = ['avisar', 'bloquear', 'dias_gracia', 'prorroga_hasta', 'motivo'];

    private PDO $db;
    private bool $mysql;
    /** @var callable(): string */
    private $reloj;
    /** El modelo de cobros de la plataforma sobre la misma conexion y el mismo reloj: la definicion de cliente, grupo y cabeza es la suya. */
    private cobroModel $cobros;

    /**
     * @param PDO|null $conexion la master de la peticion si no se pasa
     * @param callable|null $reloj devuelve 'AAAA-MM-DD HH:MM:SS' en hora de RD; el de PHP si no se pasa
     */
    public function __construct(?PDO $conexion = null, ?callable $reloj = null)
    {
        $this->db = $conexion ?? MasterDatabase::getInstance()->getConnection();
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->reloj = $reloj ?? static fn(): string => date('Y-m-d H:i:s');
        $this->cobros = new cobroModel($this->db, $this->reloj, cobroModel::AMBITO_TENANTS);
    }

    /** Hoy, en hora de RD ('AAAA-MM-DD'): la fecha contra la que se deriva el estado. */
    public function hoy(): string
    {
        return $this->cobros->hoy();
    }

    // ========================================================================
    // Lo general
    // ========================================================================

    /**
     * Lo general, con tipos reales (aviso_activo y bloqueo_activo booleanos, los dias enteros, los textos string o null). Sin la fila 1,
     * los valores por defecto. null si la tabla no se puede leer (sin datos).
     *
     * @return array{aviso_activo: bool, aviso_dias_antes: int, aviso_texto: ?string, bloqueo_activo: bool, bloqueo_dias_gracia: int, bloqueo_texto: ?string}|null
     */
    public function general(): ?array
    {
        return $this->leer(fn(): array => $this->leerGeneral());
    }

    /**
     * Cambia lo general. $cambios sale de CobroPolitica::validarGeneral: solo viajan las claves que cambian (las demas no se tocan) y
     * lo desconocido se ignora. Si nada cambia de verdad no escribe (ni crea la fila, ni cambia quien lo cambio por ultima vez) y
     * cambio es false: asi la bitacora no anota lo que no cambio. Con un cambio, un solo upsert crea la fila o cambia SOLO las
     * columnas que cambian, asi dos soportes que cambian cosas distintas a la vez no se pisan.
     *
     * @return array ['success', ['anterior' => array, 'general' => array, 'cambio' => bool]] | ['error', texto, http]
     */
    public function guardarGeneral(array $cambios, ?int $userId): array
    {
        return $this->escribir(function () use ($cambios, $userId): array {
            $anterior = $this->leerGeneral();
            $nuevo = $anterior;
            foreach (self::COLUMNAS_GENERAL as $c) {
                if (array_key_exists($c, $cambios)) {
                    $nuevo[$c] = self::valorGeneral($c, $cambios[$c]);
                }
            }
            $cambiadas = array_values(array_filter(self::COLUMNAS_GENERAL, static fn(string $c): bool => $nuevo[$c] !== $anterior[$c]));
            if ($cambiadas === []) {
                return ['success', ['anterior' => $anterior, 'general' => $anterior, 'cambio' => false]];
            }
            $v = [':id' => 1, ':user' => $userId, ':ahora' => $this->ahora()];
            foreach (self::COLUMNAS_GENERAL as $c) {
                $v[':' . $c] = self::paraBase($nuevo[$c]);
            }
            // Los mismos valores para la rama de "ya existia", con otros nombres: PDO no deja repetir uno.
            $sets = [];
            foreach ($cambiadas as $c) {
                $v[':' . $c . '2'] = $v[':' . $c];
                $sets[] = $c . ' = :' . $c . '2';
            }
            $v[':user2'] = $userId;
            $v[':ahora2'] = $v[':ahora'];
            $sets[] = 'user_id = :user2';
            $sets[] = 'updated_at = :ahora2';
            $this->db->prepare(
                'INSERT INTO cobro_politica (id, ' . implode(', ', self::COLUMNAS_GENERAL) . ', user_id, updated_at)
                 VALUES (:id, :' . implode(', :', self::COLUMNAS_GENERAL) . ', :user, :ahora) '
                . ($this->mysql ? 'ON DUPLICATE KEY UPDATE ' : 'ON CONFLICT (id) DO UPDATE SET ') . implode(', ', $sets)
            )->execute($v);
            return ['success', ['anterior' => $anterior, 'general' => $this->leerGeneral(), 'cambio' => true]];
        }, self::MSG_GUARDAR_GENERAL);
    }

    // ========================================================================
    // La excepcion de una empresa
    // ========================================================================

    /**
     * La excepcion de una unidad (avisar, bloquear, dias_gracia, prorroga_hasta y motivo, con tipos reales), o null si no tiene fila
     * (vale lo general) o si la tabla no se puede leer.
     *
     * @return array{avisar: ?bool, bloquear: ?bool, dias_gracia: ?int, prorroga_hasta: ?string, motivo: ?string}|null
     */
    public function excepcion(int $unidadId): ?array
    {
        return $this->leer(fn(): ?array => $this->filaExcepcion($unidadId));
    }

    /**
     * Pone, cambia o quita la excepcion de una empresa. $d trae las cinco claves (una ausente vale null = lo general) y REEMPLAZA la
     * excepcion entera; las cinco en null borran la fila. Una empresa que no existe es un 404 y una hermana de un grupo un 409
     * MIEMBRO_DE_GRUPO (la excepcion va en su cabeza, que es quien cobra). Repetir lo mismo no escribe y cambio es false.
     *
     * @return array ['success', ['client_id' => int, 'anterior' => ?array, 'excepcion' => ?array, 'cambio' => bool]] | ['error', texto, http, codigo?, data?]
     */
    public function guardarExcepcion(int $clientId, array $d, ?int $userId): array
    {
        $nueva = [];
        foreach (self::COLUMNAS_EXCEPCION as $c) {
            $nueva[$c] = $d[$c] ?? null;
        }
        return $this->escribir(function () use ($clientId, $nueva, $userId): array {
            if ($this->cobros->cliente($clientId) === null) {
                return self::err(CobroReglas::MSG_CLIENTE_NO_EXISTE, 404);
            }
            if (($cabeza = $this->cobros->cabezaDeGrupo($clientId)) !== null) {
                return cobroModel::errMiembroDeGrupo($cabeza);
            }
            $anterior = $this->filaExcepcion($clientId);
            if (!array_filter($nueva, static fn(mixed $v): bool => $v !== null)) {
                if ($anterior !== null) {
                    $this->db->prepare('DELETE FROM cobro_politica_empresa WHERE client_id = :cid')->execute([':cid' => $clientId]);
                }
                return ['success', ['client_id' => $clientId, 'anterior' => $anterior, 'excepcion' => null, 'cambio' => $anterior !== null]];
            }
            if ($anterior === $nueva) {
                return ['success', ['client_id' => $clientId, 'anterior' => $anterior, 'excepcion' => $anterior, 'cambio' => false]];
            }
            $ahora = $this->ahora();
            $v = [':cid' => $clientId, ':user' => $userId, ':ahora' => $ahora, ':user2' => $userId, ':ahora2' => $ahora];
            foreach (self::COLUMNAS_EXCEPCION as $c) {
                $v[':' . $c] = self::paraBase($nueva[$c]);
                $v[':' . $c . '2'] = $v[':' . $c];
            }
            $this->db->prepare(
                'INSERT INTO cobro_politica_empresa (client_id, ' . implode(', ', self::COLUMNAS_EXCEPCION) . ', user_id, created_at)
                 VALUES (:cid, :' . implode(', :', self::COLUMNAS_EXCEPCION) . ', :user, :ahora) '
                . ($this->mysql ? 'ON DUPLICATE KEY UPDATE ' : 'ON CONFLICT (client_id) DO UPDATE SET ')
                . implode(', ', array_map(static fn(string $c): string => $c . ' = :' . $c . '2', self::COLUMNAS_EXCEPCION))
                . ', user_id = :user2, updated_at = :ahora2'
            )->execute($v);
            return ['success', ['client_id' => $clientId, 'anterior' => $anterior, 'excepcion' => $this->filaExcepcion($clientId), 'cambio' => true]];
        }, self::MSG_GUARDAR_EXCEPCION);
    }

    // ========================================================================
    // Unidades, estado y vista
    // ========================================================================

    /**
     * Las unidades que se avisan: una fila por empresa APP que es cliente (la cabeza de su grupo, o la empresa sola) y no esta marcada
     * "No es un cliente". Activas primero y por nombre. `vence` es el vencimiento del cobro abierto mas antiguo de la unidad (null sin
     * cobros abiertos), calculado en UNA consulta para todas; `excepcion` es su excepcion o null. null si las tablas no se pueden leer.
     *
     * @return list<array{id: int, nombre: string, ambiente: string, activo: bool, vence: ?string, excepcion: ?array}>|null
     */
    public function unidades(): ?array
    {
        return $this->leer(function (): array {
            // Sin la tabla de lo general es que la migracion 027 no corrio: sin datos, aunque la otra exista.
            $this->leerGeneral();
            $filas = $this->db->query(
                'SELECT cl.id AS id, cl.client_name AS nombre, cl.ambiente AS ambiente, cl.activo AS activo,
                        (SELECT MIN(c.fecha_vencimiento) FROM cobros c WHERE c.client_id = cl.id AND ' . cobroModel::ABIERTO . ') AS vence,
                        pe.client_id AS e_id, pe.avisar AS avisar, pe.bloquear AS bloquear, pe.dias_gracia AS dias_gracia,
                        pe.prorroga_hasta AS prorroga_hasta, pe.motivo AS motivo
                   FROM ' . cobroModel::ORIGEN_TENANTS . " cl
                   LEFT JOIN cobro_politica_empresa pe ON pe.client_id = cl.id
                  WHERE cl.id = cl.cabeza_id AND cl.tipo = 'app'
                    AND NOT EXISTS (SELECT 1 FROM cobro_excluidos x WHERE x.client_id = cl.id)
                  ORDER BY cl.activo DESC, cl.client_name, cl.id"
            )->fetchAll(PDO::FETCH_ASSOC);
            return array_map(static fn(array $f): array => [
                'id' => (int) $f['id'],
                'nombre' => (string) $f['nombre'],
                'ambiente' => self::ambienteDe((string) $f['ambiente']),
                'activo' => (int) $f['activo'] === 1,
                'vence' => $f['vence'] !== null ? substr((string) $f['vence'], 0, 10) : null,
                'excepcion' => $f['e_id'] !== null ? self::excepcionTipada($f) : null,
            ], $filas);
        });
    }

    /**
     * El estado de pago de UNA empresa en el ambiente que se pasa (el de la peticion): {estado, efectivo, general} (CobroPolitica::estado,
     * efectivo y lo general que se uso). Cuenta el cobro abierto mas antiguo de la CABEZA de su unidad y la excepcion de esa cabeza.
     * Una empresa que no es APP, una unidad excluida y una empresa marcada "No paga" (con la marca aplicando) dan el estado de "sin
     * cobro" (al_dia): no se les cobra, asi que no hay nada que avisar ni que bloquear. null = SIN DATOS: la empresa no existe o las
     * tablas no se pueden leer.
     *
     * `$hoy` es la fecha de RD con la que se cuenta (null = la del reloj del modelo); avisoDeEmpresa() la pasa para que el estado y
     * la respuesta cuenten el mismo dia.
     *
     * @return array{estado: array, efectivo: array, general: array}|null
     */
    public function estadoDeEmpresa(int $tenantId, string $ambiente, ?string $hoy = null): ?array
    {
        return $this->leer(function () use ($tenantId, $ambiente, $hoy): ?array {
            $general = $this->leerGeneral();
            $s = $this->db->prepare('SELECT cl.tipo_propio AS tipo, cl.cabeza_id AS cabeza_id, cl.marcado AS marcado, cl.marcas_aplican AS aplican
                                       FROM ' . cobroModel::ORIGEN_TENANTS . ' cl WHERE cl.id = :id');
            $s->execute([':id' => $tenantId]);
            $f = $s->fetch(PDO::FETCH_ASSOC);
            if (!is_array($f)) {
                return null;
            }
            $cabeza = (int) $f['cabeza_id'];
            $x = $this->db->prepare('SELECT COUNT(*) FROM cobro_excluidos WHERE client_id IN (:a, :b)');
            $x->execute([':a' => $tenantId, ':b' => $cabeza]);
            $sinCobro = (string) $f['tipo'] !== 'app' || (int) $x->fetchColumn() > 0 || ((int) $f['marcado'] === 1 && (int) $f['aplican'] === 1);
            $hoy ??= $this->hoy();
            if ($sinCobro) {
                $efectivo = CobroPolitica::efectivo($general, null);
                return ['estado' => CobroPolitica::estado(null, $hoy, $ambiente, $efectivo), 'efectivo' => $efectivo, 'general' => $general];
            }
            $v = $this->db->prepare('SELECT MIN(c.fecha_vencimiento) FROM cobros c WHERE c.client_id = :cid AND ' . cobroModel::ABIERTO);
            $v->execute([':cid' => $cabeza]);
            $vence = $v->fetchColumn();
            $efectivo = CobroPolitica::efectivo($general, $this->filaExcepcion($cabeza));
            return [
                'estado' => CobroPolitica::estado($vence !== false && $vence !== null ? substr((string) $vence, 0, 10) : null, $hoy, $ambiente, $efectivo),
                'efectivo' => $efectivo,
                'general' => $general,
            ];
        });
    }

    /**
     * Exactamente la respuesta de GET /api/aviso-pago para una empresa: su estado de hoy en el ambiente de la peticion, hecho aviso
     * (CobroPolitica::aviso). Sin datos (la empresa no existe, la migracion 027 sin aplicar, la master sin responder) es la de "nada que
     * mostrar": quien usa la app nunca ve un error por esto. `hoy` se lee una sola vez, asi el estado y la respuesta cuentan el mismo dia.
     *
     * @return array<string, mixed>
     */
    public function avisoDeEmpresa(int $tenantId, string $ambiente): array
    {
        $hoy = $this->hoy();
        $e = $this->estadoDeEmpresa($tenantId, $ambiente, $hoy);
        return $e === null ? CobroPolitica::sinAviso($hoy) : CobroPolitica::aviso($e['estado'], $e['efectivo'], $e['general'], $hoy);
    }

    /**
     * Lo que ve soporte en la pestana Avisos y bloqueo: hoy, lo general (con los dos textos que se usaran) y una fila por unidad con su
     * estado de hoy, lo que se le aplica (`efectivo`), desde cuando se la bloquearia (`bloquearia_desde`, siempre que haya cobro),
     * desde cuando esta bloqueada (`bloqueo_desde`, solo si el bloqueo esta habilitado para ella) y su excepcion, cada una en SU
     * ambiente. Sin montos. null si no hay datos.
     *
     * `$simulacion` ({bloqueo_activo: ?bool, bloqueo_dias_gracia: ?int}, de CobroPolitica::validarSimulacion) es lo que soporte esta por
     * guardar y quiere ver: SOLO sustituye esos dos valores de lo general con que se calcula el estado de cada empresa (una clave en
     * null deja lo guardado; la excepcion de una empresa sigue mandando sobre las dos) y no escribe nada. `general` en la respuesta
     * es siempre lo guardado, asi la pantalla compara lo que hay con lo que habria.
     *
     * @param array{bloqueo_activo?: ?bool, bloqueo_dias_gracia?: ?int}|null $simulacion
     * @return array{hoy: string, general: array, empresas: list<array>}|null
     */
    public function vista(?array $simulacion = null): ?array
    {
        $general = $this->general();
        $unidades = $this->unidades();
        if ($general === null || $unidades === null) {
            return null;
        }
        $simulado = $general;
        if (($simulacion['bloqueo_activo'] ?? null) !== null) {
            $simulado['bloqueo_activo'] = (bool) $simulacion['bloqueo_activo'];
        }
        if (($simulacion['bloqueo_dias_gracia'] ?? null) !== null) {
            $simulado['bloqueo_dias_gracia'] = (int) $simulacion['bloqueo_dias_gracia'];
        }
        $hoy = $this->hoy();
        $empresas = [];
        foreach ($unidades as $u) {
            $efectivo = CobroPolitica::efectivo($simulado, $u['excepcion']);
            $estado = CobroPolitica::estado($u['vence'], $hoy, $u['ambiente'], $efectivo);
            $empresas[] = [
                'id' => $u['id'],
                'nombre' => $u['nombre'],
                'ambiente' => $u['ambiente'],
                'activo' => $u['activo'],
                'vence' => $u['vence'],
                'nivel' => $estado['nivel'],
                'dias_para_vencer' => $estado['dias_para_vencer'],
                'dias_atraso' => $estado['dias_atraso'],
                'bloquearia_desde' => $estado['bloquearia_desde'],
                'bloqueo_desde' => $estado['bloqueo_desde'],
                'bloqueada' => $estado['bloqueada'],
                'efectivo' => $efectivo,
                'excepcion' => CobroPolitica::excepcionParaApi($u['excepcion']),
            ];
        }
        return ['hoy' => $hoy, 'general' => CobroPolitica::generalParaApi($general), 'empresas' => $empresas];
    }

    // ========================================================================
    // Internos
    // ========================================================================

    private function ahora(): string
    {
        return ($this->reloj)();
    }

    /** Lo general como esta en la base (los valores por defecto sin la fila 1). Lanza PDOException si la tabla no se puede leer. */
    private function leerGeneral(): array
    {
        $f = $this->db->query('SELECT ' . implode(', ', self::COLUMNAS_GENERAL) . ' FROM cobro_politica WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($f)) {
            return CobroPolitica::GENERAL_POR_DEFECTO;
        }
        $general = [];
        foreach (self::COLUMNAS_GENERAL as $c) {
            $general[$c] = self::valorGeneral($c, $f[$c]);
        }
        return $general;
    }

    /** El valor de una columna de lo general con su tipo: booleano, entero o texto (null se queda null). */
    private static function valorGeneral(string $columna, mixed $v): mixed
    {
        return match ($columna) {
            'aviso_activo', 'bloqueo_activo' => $v === true || $v === 1 || $v === '1',
            'aviso_dias_antes', 'bloqueo_dias_gracia' => (int) $v,
            default => $v === null ? null : (string) $v,
        };
    }

    /** La excepcion de una unidad como esta en la base, con tipos reales; null sin fila. Lanza PDOException si la tabla no se puede leer. */
    private function filaExcepcion(int $unidadId): ?array
    {
        $s = $this->db->prepare('SELECT ' . implode(', ', self::COLUMNAS_EXCEPCION) . ' FROM cobro_politica_empresa WHERE client_id = :cid');
        $s->execute([':cid' => $unidadId]);
        $f = $s->fetch(PDO::FETCH_ASSOC);
        return is_array($f) ? self::excepcionTipada($f) : null;
    }

    /** Las cinco claves de una excepcion con su tipo (booleano, entero, fecha AAAA-MM-DD o texto; null se queda null). */
    private static function excepcionTipada(array $f): array
    {
        $activo = static fn(mixed $v): ?bool => $v === null ? null : ($v === true || $v === 1 || $v === '1');
        return [
            'avisar' => $activo($f['avisar'] ?? null),
            'bloquear' => $activo($f['bloquear'] ?? null),
            'dias_gracia' => ($f['dias_gracia'] ?? null) === null ? null : (int) $f['dias_gracia'],
            'prorroga_hasta' => ($f['prorroga_hasta'] ?? null) === null ? null : substr((string) $f['prorroga_hasta'], 0, 10),
            'motivo' => ($f['motivo'] ?? null) === null ? null : (string) $f['motivo'],
        ];
    }

    /**
     * El ambiente de una empresa como lo cuenta el candado de la emision: emitir() lo toma de AmbienteResolver::active(), que normaliza
     * tenants.ambiente (un alias como "prod" es ecf), y la pantalla tiene que decir «Se bloquearia» con el mismo. Sin valor se queda sin valor.
     */
    private static function ambienteDe(string $crudo): string
    {
        return AmbienteResolver::normalize($crudo) ?? $crudo;
    }

    /** Un valor listo para la base: los booleanos van como 1 o 0 (un false por PDO llegaria como '' y MySQL lo rechaza). */
    private static function paraBase(mixed $v): mixed
    {
        return is_bool($v) ? ($v ? 1 : 0) : $v;
    }

    /** Corre una lectura: un fallo de la base se anota en el error_log y sale como null (sin datos), nunca como una excepcion. */
    private function leer(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            error_log('[cobros-politica] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Corre una escritura en una transaccion y la cierra segun lo que devuelva: ['success', ...] la confirma, cualquier otra cosa la
     * deshace. Un PDOException deshace, va al error_log y sale como un 500 con texto llano. Si ya hay una transaccion abierta (quien
     * llama la abrio) no abre otra.
     *
     * @param callable():array $fn
     */
    private function escribir(callable $fn, string $generico): array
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
            error_log('[cobros-politica] ' . $e->getMessage());
            return self::err($generico, 500);
        }
    }

    private static function err(string $texto, int $http, ?string $codigo = null, ?array $data = null): array
    {
        return ['error', $texto, $http, $codigo, $data];
    }
}
