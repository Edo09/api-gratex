<?php
/**
 * test_ia_lectura_uso.php — El contador mensual de lecturas de facturas por foto (src/Utils/Ia/IaLecturaUso.php,
 * master_migrations/026_ia_lectura_uso.sql). Sin red ni MySQL: el SQL real corre sobre SQLite en memoria (esa parte
 * se salta si falta pdo_sqlite) y el periodo y la conexion son de mentira.
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md): cada lectura la paga la plataforma, asi que cada empresa
 * tiene un tope por mes y sin contador no se lee. Lo que fija:
 *   - reservar nunca pasa del tope: un UPDATE condicional (usadas < tope) en una sola sentencia, asi que dos
 *     solicitudes a la vez no reservan de mas; la primera del mes inserta la fila y, si el competidor la inserto
 *     antes, repite el UPDATE.
 *   - una lectura que no llego a Anthropic devuelve su cupo (liberar, nunca por debajo de 0) y la que respondio
 *     suma sus tokens (confirmar; los negativos cuentan 0).
 *   - cada empresa y cada mes llevan su propia fila; al cambiar el mes se empieza de 1 y la fila vieja se conserva.
 *   - cualquier fallo (falta la tabla porque no se corrio la master 026, el master no contesta, un periodo ilegible)
 *     es "contador apagado": reservar dice APAGADA (y quien llama no lee), liberar y confirmar no lanzan, y hay UNA
 *     linea [IaLecturaUso] en el error_log por proceso.
 *   - la tabla de pruebas tiene las columnas de la migracion y la migracion esta reflejada en el esquema, el
 *     verificador, el README y schema.md.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_ia_lectura_uso.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/IaLecturaUso.php';

/** Un PDO sobre SQLite en memoria; $clase permite una subclase que simula al competidor. */
function ilu_pdo(string $clase = PDO::class): PDO
{
    return new $clase('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

/** La tabla de la migracion 026 en SQLite (sin lo propio de MySQL). */
function ilu_tabla(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE ia_lectura_uso (
        tenant_id INTEGER NOT NULL, periodo TEXT NOT NULL, usadas INTEGER NOT NULL DEFAULT 0,
        tokens_entrada INTEGER NOT NULL DEFAULT 0, tokens_salida INTEGER NOT NULL DEFAULT 0, actualizado TEXT NULL,
        PRIMARY KEY (tenant_id, periodo))');
}

/** @return array{0:PDO,1:IaLecturaUso,2:stdClass} la base, el contador y el reloj (cambiar $reloj->p cambia el mes) */
function ilu_nuevo(string $periodo = '2026-12', string $clase = PDO::class): array
{
    $pdo = ilu_pdo($clase);
    ilu_tabla($pdo);
    $reloj = new stdClass();
    $reloj->p = $periodo;
    IaLecturaUso::reiniciar();

    return [$pdo, new IaLecturaUso($pdo, static fn (): string => $reloj->p), $reloj];
}

function ilu_fila(PDO $pdo, int $tenant, string $periodo): ?array
{
    $st = $pdo->prepare('SELECT * FROM ia_lectura_uso WHERE tenant_id = :t AND periodo = :p');
    $st->execute([':t' => $tenant, ':p' => $periodo]);
    $f = $st->fetch();

    return is_array($f) ? $f : null;
}

/** Cuenta las lineas [IaLecturaUso] que dejo $log. */
function ilu_avisos(string $log): int
{
    return substr_count($log, '[IaLecturaUso]');
}

/** Un PDO que, al preparar el primer INSERT en ia_lectura_uso, ejecuta antes lo que haria un competidor. */
final class IluPdoCompetidor extends PDO
{
    public bool $hecho = false;
    /** @var string[] sentencias del competidor, que corren justo antes de que el INSERT se prepare */
    public array $antes = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (!$this->hecho && str_starts_with(ltrim($query), 'INSERT INTO ia_lectura_uso')) {
            $this->hecho = true;
            foreach ($this->antes as $sql) {
                $this->exec($sql);
            }
        }

        return parent::prepare($query, $options);
    }
}

/** Un PDO cuyo INSERT en ia_lectura_uso siempre falla, sin que exista fila alguna (no es una clave duplicada). */
final class IluPdoInsertRoto extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with(ltrim($query), 'INSERT INTO ia_lectura_uso')) {
            throw new PDOException('disco lleno (simulado)');
        }

        return parent::prepare($query, $options);
    }
}

// ---------------------------------------------------------------------------
echo "A) Sin tocar la base: tope 0 o negativo, empresa invalida, conexion que falla\n";
IaLecturaUso::reiniciar();
$llamadas = 0;
$fabricaNo = static function () use (&$llamadas): PDO {
    $llamadas++;
    throw new RuntimeException('no deberia pedirse la conexion');
};
$uso = new IaLecturaUso(null, static fn (): string => '2026-12', $fabricaNo);
wa_chk('tope 0: SIN_CUPO sin pedir la conexion', $uso->reservar(5, 0) === ['estado' => IaLecturaUso::SIN_CUPO, 'usadas' => 0] && $llamadas === 0, $llamadas);
wa_chk('tope negativo: SIN_CUPO sin pedir la conexion', $uso->reservar(5, -3)['estado'] === IaLecturaUso::SIN_CUPO && $llamadas === 0, $llamadas);
wa_chk('empresa 0 o negativa: APAGADA (no hay a quien contarle) sin pedir la conexion', $uso->reservar(0, 3)['estado'] === IaLecturaUso::APAGADA
    && $uso->reservar(-1, 3)['estado'] === IaLecturaUso::APAGADA && $llamadas === 0, $llamadas);
wa_chk('nada de eso apaga el contador de todo el proceso', IaLecturaUso::apagada() === false);
$utc = new DateTimeZone('UTC');
wa_chk('mesDeRD: las 22:00 del 31 de diciembre en RD ya son enero en UTC (02:00), y el mes de RD sigue siendo diciembre',
    IaLecturaUso::mesDeRD(new DateTimeImmutable('2027-01-01 02:00:00', $utc)) === '2026-12', IaLecturaUso::mesDeRD(new DateTimeImmutable('2027-01-01 02:00:00', $utc)));
wa_chk('mesDeRD: las 00:00 del 1 de enero en RD son las 04:00 UTC: enero',
    IaLecturaUso::mesDeRD(new DateTimeImmutable('2027-01-01 04:00:00', $utc)) === '2027-01' && IaLecturaUso::mesDeRD(new DateTimeImmutable('2027-01-01 03:59:59', $utc)) === '2026-12');
wa_chk('mesDeRD: un instante con otra zona (-04:00 o la central de EE. UU.) da el mismo mes de RD',
    IaLecturaUso::mesDeRD(new DateTimeImmutable('2026-12-31T23:59:59-04:00')) === '2026-12'
    && IaLecturaUso::mesDeRD(new DateTimeImmutable('2026-12-31 22:59:59', new DateTimeZone('America/Chicago'))) === '2027-01'
    && IaLecturaUso::mesDeRD(new DateTimeImmutable('2026-12-31 21:59:59', new DateTimeZone('America/Chicago'))) === '2026-12');

[$res, $ex, $log] = wa_con_log(static function () use ($uso, &$llamadas): array {
    return [
        $uso->reservar(5, 3),
        $uso->reservar(5, 3),
        $uso->usadas(5),
        $uso->liberar(5),
        $uso->confirmar(5, 100, 50),
    ];
});
wa_chk('sin conexion al master (la fabrica lanza): reservar dice APAGADA, y reservar de nuevo tambien', $ex === null && $res[0] === ['estado' => IaLecturaUso::APAGADA, 'usadas' => 0] && $res[1]['estado'] === IaLecturaUso::APAGADA, [$ex?->getMessage(), $res]);
wa_chk('usadas() es null (contador apagado) y liberar y confirmar no lanzan', $res[2] === null && $res[3] === null && $res[4] === null);
wa_chk('el contador queda apagado en este proceso y no se insiste en la conexion (una sola llamada a la fabrica)', IaLecturaUso::apagada() === true && $llamadas === 1, $llamadas);
wa_chk('una sola linea [IaLecturaUso] en el error_log, aunque se llamo cinco veces', ilu_avisos($log) === 1 && str_contains($log, 'RuntimeException'), $log);
IaLecturaUso::reiniciar();
wa_chk('reiniciar() lo deja volver a probar', IaLecturaUso::apagada() === false);

if (!extension_loaded('pdo_sqlite')) {
    echo "  (SALTADA: falta pdo_sqlite; las partes B a G no corren)\n";
} else {
    // -----------------------------------------------------------------------
    echo "B) Reservar contra un tope, por empresa y por mes\n";
    [$pdo, $uso, $reloj] = ilu_nuevo();
    $r = [$uso->reservar(5, 3), $uso->reservar(5, 3), $uso->reservar(5, 3)];
    wa_chk('con tope 3, tres reservas dan RESERVADA con usadas 1, 2 y 3',
        array_map(static fn (array $x): string => $x['estado'] . ':' . $x['usadas'], $r) === ['reservada:1', 'reservada:2', 'reservada:3'], $r);
    $cuarta = $uso->reservar(5, 3);
    wa_chk('la cuarta da SIN_CUPO con usadas 3 y la fila no cambia', $cuarta === ['estado' => IaLecturaUso::SIN_CUPO, 'usadas' => 3] && (int) ilu_fila($pdo, 5, '2026-12')['usadas'] === 3, $cuarta);
    $sobra = [];
    for ($i = 0; $i < 10; $i++) {
        $sobra[] = $uso->reservar(5, 3)['estado'];
    }
    wa_chk('insistir no pasa del tope: la fila sigue en 3', count(array_unique($sobra)) === 1 && $sobra[0] === IaLecturaUso::SIN_CUPO && (int) ilu_fila($pdo, 5, '2026-12')['usadas'] === 3, $sobra);
    wa_chk('tope 0 y negativo no tocan la base: no se creo ninguna fila para otra empresa', $uso->reservar(9, 0)['estado'] === IaLecturaUso::SIN_CUPO && $uso->reservar(9, -1)['estado'] === IaLecturaUso::SIN_CUPO
        && ilu_fila($pdo, 9, '2026-12') === null);

    $otra = $uso->reservar(6, 3);
    wa_chk('otra empresa no se mezcla: empieza en 1 y la primera sigue en 3', $otra === ['estado' => IaLecturaUso::RESERVADA, 'usadas' => 1] && $uso->usadas(5) === 3 && $uso->usadas(6) === 1, [$otra, $uso->usadas(5), $uso->usadas(6)]);

    $reloj->p = '2027-01';
    $nuevo = $uso->reservar(5, 3);
    wa_chk('mes nuevo: el mes siguiente vuelve a reservar desde 1', $nuevo === ['estado' => IaLecturaUso::RESERVADA, 'usadas' => 1], $nuevo);
    wa_chk('la fila del mes viejo se conserva (3 usadas) y la nueva lleva 1', (int) ilu_fila($pdo, 5, '2026-12')['usadas'] === 3 && (int) ilu_fila($pdo, 5, '2027-01')['usadas'] === 1);
    wa_chk('usadas() mira el mes corriente', $uso->usadas(5) === 1);

    [$pdo, $uso] = ilu_nuevo();
    $estados = [];
    for ($i = 0; $i < 12; $i++) {
        $estados[] = $uso->reservar(5, 5)['estado'];
    }
    $cuenta = array_count_values($estados);
    wa_chk('con tope 5, de 12 reservas seguidas exactamente 5 son RESERVADA y 7 SIN_CUPO', ($cuenta['reservada'] ?? 0) === 5 && ($cuenta['sin_cupo'] ?? 0) === 7 && (int) ilu_fila($pdo, 5, '2026-12')['usadas'] === 5, $cuenta);

    // -----------------------------------------------------------------------
    echo "C) Liberar y confirmar\n";
    [$pdo, $uso, $reloj] = ilu_nuevo();
    $uso->reservar(5, 5);
    $uso->reservar(5, 5);
    $uso->reservar(5, 5);
    $uso->liberar(5);
    $a = (int) ilu_fila($pdo, 5, '2026-12')['usadas'];
    $uso->liberar(5);
    $b = (int) ilu_fila($pdo, 5, '2026-12')['usadas'];
    $uso->liberar(5);
    $c = (int) ilu_fila($pdo, 5, '2026-12')['usadas'];
    wa_chk('liberar baja de 1 en 1 (3 -> 2 -> 1 -> 0)', [$a, $b, $c] === [2, 1, 0], [$a, $b, $c]);
    $uso->liberar(5);
    $uso->liberar(5);
    wa_chk('no baja de 0', (int) ilu_fila($pdo, 5, '2026-12')['usadas'] === 0);
    $uso->liberar(77);
    wa_chk('liberar sin fila no hace nada: ni la crea ni lanza', ilu_fila($pdo, 77, '2026-12') === null && IaLecturaUso::apagada() === false);
    wa_chk('liberar devuelve el cupo: con tope 1, reservar - liberar - reservar da RESERVADA otra vez',
        ($uso->reservar(8, 1)['estado'] === IaLecturaUso::RESERVADA) && ($uso->reservar(8, 1)['estado'] === IaLecturaUso::SIN_CUPO)
        && ($uso->liberar(8) ?? true) && $uso->reservar(8, 1) === ['estado' => IaLecturaUso::RESERVADA, 'usadas' => 1]);

    $uso->reservar(5, 5);
    $uso->confirmar(5, 1200, 340);
    $uso->confirmar(5, 800, 60);
    $f = ilu_fila($pdo, 5, '2026-12');
    wa_chk('confirmar acumula los tokens de entrada y de salida', (int) $f['tokens_entrada'] === 2000 && (int) $f['tokens_salida'] === 400, $f);
    $uso->confirmar(5, -5, 100);
    $uso->confirmar(5, 10, -1);
    $f = ilu_fila($pdo, 5, '2026-12');
    wa_chk('un valor negativo cuenta 0 (no resta tokens)', (int) $f['tokens_entrada'] === 2010 && (int) $f['tokens_salida'] === 500, $f);
    wa_chk('confirmar no toca el numero de lecturas', (int) $f['usadas'] === 1, $f);
    $uso->confirmar(66, 10, 10);
    wa_chk('confirmar sin fila no la crea (solo suma a una reserva que existe)', ilu_fila($pdo, 66, '2026-12') === null);

    // -----------------------------------------------------------------------
    echo "D) La reserva se cierra en SU mes aunque el mes cambie mientras Anthropic contesta\n";
    [$pdo, $uso, $reloj] = ilu_nuevo('2026-12');
    $uso->reservar(5, 5);
    $uso->reservar(5, 5);
    $reloj->p = '2027-01';
    $uso->confirmar(5, 900, 100);
    $uso->liberar(5);
    $dic = ilu_fila($pdo, 5, '2026-12');
    wa_chk('confirmar y liberar caen en la fila de diciembre (donde se reservo) y no en la de enero',
        (int) $dic['tokens_entrada'] === 900 && (int) $dic['tokens_salida'] === 100 && (int) $dic['usadas'] === 1 && ilu_fila($pdo, 5, '2027-01') === null, [$dic, ilu_fila($pdo, 5, '2027-01')]);
    wa_chk('usadas() sigue mirando el mes corriente: enero no tiene fila (0)', $uso->usadas(5) === 0);

    // -----------------------------------------------------------------------
    echo "E) Dos solicitudes a la vez: el competidor inserta la primera fila justo antes que yo\n";
    foreach ([[5, IaLecturaUso::RESERVADA, 2], [1, IaLecturaUso::SIN_CUPO, 1]] as [$tope, $estadoEsperado, $usadasEsperadas]) {
        $pdo = ilu_pdo(IluPdoCompetidor::class);
        ilu_tabla($pdo);
        $pdo->antes = ["INSERT INTO ia_lectura_uso (tenant_id, periodo, usadas, tokens_entrada, tokens_salida) VALUES (5, '2026-12', 1, 0, 0)"];
        IaLecturaUso::reiniciar();
        $uso = new IaLecturaUso($pdo, static fn (): string => '2026-12');
        [$res, $ex, $log] = wa_con_log(static fn (): array => $uso->reservar(5, $tope));
        wa_chk("tope $tope: el competidor gano el INSERT y el perdedor repite el UPDATE: $estadoEsperado con usadas $usadasEsperadas",
            $ex === null && $pdo->hecho === true && $res === ['estado' => $estadoEsperado, 'usadas' => $usadasEsperadas] && (int) ilu_fila($pdo, 5, '2026-12')['usadas'] === $usadasEsperadas && $log === '',
            [$ex?->getMessage(), $res, $log]);
    }
    $pdo = ilu_pdo(IluPdoInsertRoto::class);
    ilu_tabla($pdo);
    IaLecturaUso::reiniciar();
    $uso = new IaLecturaUso($pdo, static fn (): string => '2026-12');
    [$res, $ex, $log] = wa_con_log(static fn (): array => $uso->reservar(5, 3));
    wa_chk('un INSERT que falla sin que exista la fila (no era una clave duplicada) apaga el contador, con una linea en el log',
        $ex === null && $res['estado'] === IaLecturaUso::APAGADA && ilu_avisos($log) === 1 && IaLecturaUso::apagada() === true, [$res, $log]);

    // -----------------------------------------------------------------------
    echo "F) La tabla no existe (no se corrio la master 026) o el periodo es ilegible\n";
    IaLecturaUso::reiniciar();
    $pdo = ilu_pdo();
    $uso = new IaLecturaUso($pdo, static fn (): string => '2026-12');
    [$res, $ex, $log] = wa_con_log(static fn (): array => [$uso->reservar(5, 3), $uso->reservar(5, 3), $uso->usadas(5), $uso->liberar(5), $uso->confirmar(5, 1, 1)]);
    wa_chk('sin la tabla: reservar dice APAGADA (nunca RESERVADA), usadas() null, liberar y confirmar no lanzan',
        $ex === null && $res[0] === ['estado' => IaLecturaUso::APAGADA, 'usadas' => 0] && $res[1]['estado'] === IaLecturaUso::APAGADA && $res[2] === null, [$ex?->getMessage(), $res]);
    wa_chk('una sola linea [IaLecturaUso] aunque se llamo cinco veces, y dice por que', ilu_avisos($log) === 1 && str_contains($log, 'PDOException') && IaLecturaUso::apagada() === true, $log);
    ilu_tabla($pdo);
    wa_chk('aunque la tabla aparezca, este proceso no insiste (ya quedo apagado)', $uso->reservar(5, 3)['estado'] === IaLecturaUso::APAGADA);
    IaLecturaUso::reiniciar();
    wa_chk('reiniciar() lo deja volver a probar: con la tabla ya creada reserva', $uso->reservar(5, 3) === ['estado' => IaLecturaUso::RESERVADA, 'usadas' => 1]);

    foreach (['abc', '2026-13', '2026-1', ''] as $malo) {
        IaLecturaUso::reiniciar();
        [$pdo, $uso] = ilu_nuevo();
        $usoMalo = new IaLecturaUso($pdo, static fn () => $malo);
        [$res, $ex, $log] = wa_con_log(static fn (): array => $usoMalo->reservar(5, 3));
        wa_chk("un periodo ilegible ('$malo') apaga el contador y no escribe nada", $ex === null && $res['estado'] === IaLecturaUso::APAGADA && ilu_fila($pdo, 5, $malo) === null && ilu_avisos($log) === 1, [$res, $log]);
    }
    IaLecturaUso::reiniciar();

    // -----------------------------------------------------------------------
    echo "G) El periodo por defecto es el mes en hora de Republica Dominicana\n";
    [$pdo] = ilu_nuevo();
    $dr = static fn (): string => (new DateTimeImmutable('now', new DateTimeZone('America/Santo_Domingo')))->format('Y-m');
    $antes = $dr();
    $usoDefecto = new IaLecturaUso($pdo);
    $r = $usoDefecto->reservar(5, 3);
    $despues = $dr();
    $periodos = array_column($pdo->query('SELECT periodo FROM ia_lectura_uso')->fetchAll(), 'periodo');
    wa_chk('sin periodo inyectado se usa YYYY-MM de America/Santo_Domingo', $r['estado'] === IaLecturaUso::RESERVADA && count($periodos) === 1
        && preg_match('/^\d{4}-\d{2}$/', $periodos[0]) === 1 && in_array($periodos[0], [$antes, $despues], true), [$periodos, $antes, $despues]);

    // -----------------------------------------------------------------------
    echo "H) La tabla de pruebas coincide con la migracion 026\n";
    $pdo = ilu_pdo();
    ilu_tabla($pdo);
    $columnasPrueba = array_column($pdo->query('PRAGMA table_info(ia_lectura_uso)')->fetchAll(), 'name');
    $raiz = dirname(__DIR__);
    $mig = (string) file_get_contents($raiz . '/db/master_migrations/026_ia_lectura_uso.sql');
    preg_match_all("/'\s*(\w+)\s+(?:CHAR|TEXT|VARCHAR|BIGINT|INT|TIMESTAMP)\b/", $mig, $m1);
    $columnasMigracion = $m1[1];
    sort($columnasPrueba);
    sort($columnasMigracion);
    wa_chk('las 6 columnas de la migracion son las de la tabla de pruebas', count($columnasMigracion) === 6 && $columnasMigracion === $columnasPrueba, [$columnasMigracion, $columnasPrueba]);
}

// ---------------------------------------------------------------------------
echo "I) La migracion 026 y todo donde debe estar reflejada\n";
$raiz = dirname(__DIR__);
$leer = static fn (string $ruta): string => str_replace("\r\n", "\n", (string) file_get_contents($raiz . '/' . $ruta));
$mig = $leer('db/master_migrations/026_ia_lectura_uso.sql');
wa_chk('la migracion existe, es idempotente y tiene la guardia de la master', $mig !== '' && str_contains($mig, 'CREATE TABLE IF NOT EXISTS') && str_contains($mig, 'ALTO_elige_la_base_master_en_el_panel') && str_contains($mig, 'columnas_ok = 6'));
wa_chk('la clave primaria es (tenant_id, periodo) y no hay FK (un contador no debe fallar por integridad)', str_contains($mig, 'PRIMARY KEY (tenant_id, periodo)') && !str_contains($mig, 'FOREIGN KEY') && !str_contains($mig, 'REFERENCES'));
$dropSueltos = array_filter(explode("\n", $mig), static fn (string $l): bool => stripos($l, 'DROP TABLE') !== false && !str_starts_with(ltrim($l), '--'));
wa_chk('la reversa (DROP TABLE) esta documentada pero ninguna linea la ejecuta', str_contains($mig, 'DROP TABLE ia_lectura_uso') && $dropSueltos === [], $dropSueltos);
wa_chk('la cabecera explica el porque, el orden y la reversa', str_contains($mig, 'POR QUE:') && str_contains($mig, 'ORDEN:') && str_contains($mig, 'REVERSA:'));
$esquema = $leer('db/master_schema.sql');
$posToken = strpos($esquema, 'CREATE TABLE IF NOT EXISTS dgii_token_cache');
$posUso = strpos($esquema, 'CREATE TABLE IF NOT EXISTS ia_lectura_uso');
$posGratex = strpos($esquema, 'MIGRACION GRATEX = TENANT #1');
wa_chk('db/master_schema.sql crea la tabla justo despues de dgii_token_cache y antes de MIGRACION GRATEX', $posToken !== false && $posUso !== false && $posGratex !== false && $posToken < $posUso && $posUso < $posGratex
    && str_contains($esquema, 'PRIMARY KEY (tenant_id, periodo)'));
$verificador = $leer('tools/verificar_migraciones_master.sql');
wa_chk('tools/verificar_migraciones_master.sql tiene la fila 026 (tabla y 6 columnas) y la cabecera la nombra',
    preg_match("/SELECT '026', '026_ia_lectura_uso\\.sql', '[^']*',\\s*\\(SELECT COUNT\\(\\*\\) FROM information_schema\\.COLUMNS\\s+WHERE TABLE_SCHEMA = DATABASE\\(\\) AND TABLE_NAME = 'ia_lectura_uso'\\) = 6/", $verificador) === 1
    && str_contains($verificador, '-- La 026 '));
$readme = $leer('db/migrations/README.md');
// La lista del README crece con cada migracion idempotente del master (hoy sigue la 027): aqui solo importa que la 026 este en ella.
wa_chk('el README de migraciones tiene el parrafo Master 026 y la lista de idempotentes con PREPARE trae la 026 despues de la 022, 023 y 024',
    str_contains($readme, '- **Master 026**: `db/master_migrations/026_ia_lectura_uso.sql`') && preg_match('/\b022, 023, 024(?: y |, )026\b/', $readme) === 1);
wa_chk('docs/database/schema.md lista la tabla ia_lectura_uso del master', preg_match('/^\| `ia_lectura_uso` \|.*master_migration 026/m', $leer('docs/database/schema.md')) === 1);

wa_fin();
