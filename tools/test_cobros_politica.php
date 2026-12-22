<?php
/**
 * test_cobros_politica.php — el aviso de vencimiento y el bloqueo de emision de los tenants APP
 * (docs/modules/cobros.md, "Aviso de vencimiento y bloqueo"), sin servidor y sin MySQL.
 *
 *   Parte 0 — La migracion master 027 (cobro_politica y cobro_politica_empresa): su DDL traducido a SQLite en memoria
 *             (valores por defecto, CHECK, FK con CASCADE) y su registro (master_schema.sql, el verificador, el README
 *             de migraciones y docs/database/schema.md).
 *   Parte 1 — CobroPolitica (src/Utils/Cobros/CobroPolitica.php): las reglas puras, sin base y sin reloj: el estado de
 *             pago por dia (vence 15, gracia 5, aviso 3), los bordes de fecha, la excepcion de la empresa, los textos
 *             con sus marcadores, la respuesta del banner y los validadores de los cuerpos.
 *   Parte 2 — Las rutas de soporte (GET/PUT /api/cobros-tenants/politica y PUT .../clientes/{id}/politica) en el
 *             controlador, leido como texto: negadas fuera de la plataforma, despues del acceso global, validadas con las
 *             reglas puras, con la bitacora POLITICA / POLITICA_EMPRESA solo si algo cambio, y su subseccion en
 *             docs/modules/cobros.md. Va antes de la parte del modelo porque esa termina con el salto de pdo_sqlite.
 *   Parte 3 — cobroPoliticaModel (src/Models/cobroPoliticaModel.php) contra SQLite en memoria: lo general y la excepcion
 *             por empresa (con su bitacora de cambio), el cobro abierto mas antiguo de cada unidad (RF2), el estado de una
 *             empresa segun su grupo, su marca "No paga" y su exclusion (RF3), la vista de soporte, y que sin las tablas
 *             de la 027 todo es "sin datos" (RF5). Los helpers de la base viven en tools/cobros_test_lib.php.
 *   Parte 4 — GET /api/aviso-pago: lo que ve la empresa (avisoDeEmpresa(), que el controlador solo envuelve) con el modelo real
 *             sobre SQLite: por vencer, vencido, la hermana de un grupo, la marca "No paga", integracion y excluidas, el aviso
 *             apagado y su excepcion, los bordes de dias y de hora, el candado en ecf y no en testecf, y que sin la 027 no hay
 *             banner ni error (RF5). Su cableado (controlador, Router, permisos, Express) se lee como texto en la Parte 2.
 *
 * Uso:
 *   php -d extension=php_pdo_sqlite.dll tools/test_cobros_politica.php   (Windows)
 *   php -d extension=pdo_sqlite tools/test_cobros_politica.php           (Linux)
 *   ... --fixtures=<carpeta>   ademas escribe ahi las respuestas REALES del modelo (JSON, con el sobre {status, data}) para la
 *                              prueba de contrato de la web (fiscalo scripts/test-cobros-tenants.ts): politica, politica-general,
 *                              politica-excepcion, aviso-pago-por-vencer, aviso-pago-vencido y aviso-pago-nada.
 *
 * Las partes con SQLite se saltan con aviso si falta pdo_sqlite. Las empresas de las pruebas son inventadas (este repo
 * es publico).
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/cobros_test_lib.php';
// Lo que el codigo mande al error_log (un 500 provocado a proposito) no va a la salida.
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

$raiz = dirname(__DIR__);
/** El texto de un archivo del repo con fines de linea LF; '' si no existe (asi una prueba falla en vez de romper). */
$leer = static fn(string $ruta): string => is_file($raiz . '/' . $ruta)
    ? str_replace("\r\n", "\n", (string) file_get_contents($raiz . '/' . $ruta))
    : '';

// ===========================================================================
// Parte 0 — La migracion 027 y su registro
// ===========================================================================
echo "== Parte 0: la migracion master 027 y su registro ==\n";

$tablas = ['cobro_politica', 'cobro_politica_empresa'];
$ddl = cobros_ddl_sqlite($raiz . '/db/master_schema.sql', $tablas);
wa_chk('master_schema.sql trae las dos tablas, cada una con su CREATE TABLE',
    count($ddl) === 2 && str_starts_with($ddl[0] ?? '', 'CREATE TABLE cobro_politica (')
    && str_starts_with($ddl[1] ?? '', 'CREATE TABLE cobro_politica_empresa ('), $ddl);

if (!extension_loaded('pdo_sqlite')) {
    echo "  [salto] falta pdo_sqlite: se saltan las pruebas del DDL sobre SQLite\n";
} elseif (count($ddl) === 2) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL)');
    $pdo->exec("INSERT INTO tenants (id, nombre) VALUES (1, 'Empresa Uno'), (2, 'Empresa Dos')");
    foreach ($ddl as $sentencia) {
        $pdo->exec($sentencia);
    }
    /** ¿La base rechaza la sentencia (CHECK, FK o PK)? */
    $rechaza = static function (PDO $pdo, string $sql): bool {
        try {
            $pdo->exec($sql);
            return false;
        } catch (PDOException) {
            return true;
        }
    };
    $unaFila = static fn(PDO $pdo, string $sql): array => (array) $pdo->query($sql)->fetch();

    // cobro_politica: una sola fila (id = 1) con los valores por defecto del diseno.
    $pdo->exec('INSERT INTO cobro_politica (id) VALUES (1)');
    $general = $unaFila($pdo, 'SELECT aviso_activo, aviso_dias_antes, aviso_texto, bloqueo_activo, bloqueo_dias_gracia, bloqueo_texto FROM cobro_politica WHERE id = 1');
    wa_chk('cobro_politica: la fila general nace con aviso activo, 3 dias antes, bloqueo apagado y 5 de gracia, sin textos propios',
        json_encode(array_values($general)) === '[1,3,null,0,5,null]', $general);
    wa_chk('cobro_politica: solo puede existir la fila id = 1 (el id 2 lo rechaza el CHECK)',
        $rechaza($pdo, 'INSERT INTO cobro_politica (id) VALUES (2)'));
    foreach ([['aviso_dias_antes', 0, true], ['aviso_dias_antes', 31, true], ['aviso_dias_antes', 1, false], ['aviso_dias_antes', 30, false],
              ['bloqueo_dias_gracia', 61, true], ['bloqueo_dias_gracia', 0, false], ['bloqueo_dias_gracia', 60, false]] as [$columna, $valor, $debeFallar]) {
        wa_chk("cobro_politica: {$columna} = {$valor} " . ($debeFallar ? 'lo rechaza el CHECK' : 'es un valor valido'),
            $rechaza($pdo, "UPDATE cobro_politica SET {$columna} = {$valor} WHERE id = 1") === $debeFallar);
    }

    // cobro_politica_empresa: sin fila = lo general; todo lo opcional nace en NULL.
    $pdo->exec('INSERT INTO cobro_politica_empresa (client_id) VALUES (1)');
    $empresa = $unaFila($pdo, 'SELECT avisar, bloquear, dias_gracia, prorroga_hasta, motivo, user_id, updated_at FROM cobro_politica_empresa WHERE client_id = 1');
    wa_chk('cobro_politica_empresa: avisar, bloquear, dias_gracia, prorroga_hasta, motivo, user_id y updated_at nacen en NULL (lo general)',
        json_encode(array_values($empresa)) === '[null,null,null,null,null,null,null]', $empresa);
    wa_chk('cobro_politica_empresa: created_at se llena solo',
        ($unaFila($pdo, 'SELECT created_at FROM cobro_politica_empresa WHERE client_id = 1')['created_at'] ?? '') !== '');
    foreach ([[61, true], [0, false], [60, false]] as [$valor, $debeFallar]) {
        wa_chk("cobro_politica_empresa: dias_gracia = {$valor} " . ($debeFallar ? 'lo rechaza el CHECK' : 'es un valor valido'),
            $rechaza($pdo, "UPDATE cobro_politica_empresa SET dias_gracia = {$valor} WHERE client_id = 1") === $debeFallar);
    }
    wa_chk('cobro_politica_empresa: un client_id que no es un tenant lo rechaza la FK',
        $rechaza($pdo, 'INSERT INTO cobro_politica_empresa (client_id) VALUES (99)'));
    wa_chk('cobro_politica_empresa: una empresa tiene una sola fila (la PK client_id)',
        $rechaza($pdo, 'INSERT INTO cobro_politica_empresa (client_id) VALUES (1)'));
    $pdo->exec('DELETE FROM tenants WHERE id = 1');
    wa_chk('cobro_politica_empresa: borrar el tenant borra su fila (ON DELETE CASCADE)',
        (int) $pdo->query('SELECT COUNT(*) FROM cobro_politica_empresa WHERE client_id = 1')->fetchColumn() === 0);
}

// La migracion en si: texto de MySQL, no se puede correr aqui; se revisa lo que promete su cabecera.
$mig = $leer('db/master_migrations/027_cobro_politica.sql');
$migSinComentarios = (string) preg_replace('/^[ \t]*--.*$/m', '', $mig);
wa_chk('027: el archivo existe', $mig !== '');
wa_chk('027: elige la base con SET @db := DATABASE(); y trae la guardia ALTO_elige_la_base_master_en_el_panel',
    str_contains($mig, 'SET @db := DATABASE();') && str_contains($mig, 'ALTO_elige_la_base_master_en_el_panel'));
wa_chk('027: crea cada tabla por PREPARE/EXECUTE, con el nombre de la base en el CREATE',
    preg_match_all('/^PREPARE\s/m', $migSinComentarios) >= 4
    && str_contains($migSinComentarios, "CREATE TABLE IF NOT EXISTS `', @db, '`.cobro_politica (")
    && str_contains($migSinComentarios, "CREATE TABLE IF NOT EXISTS `', @db, '`.cobro_politica_empresa ("));
wa_chk('027: la FK de cobro_politica_empresa se llama cobro_politica_empresa_client_fk',
    str_contains($migSinComentarios, 'cobro_politica_empresa_client_fk'));
wa_chk('027: inserta la fila general con INSERT IGNORE (una segunda corrida no la pisa)',
    str_contains($migSinComentarios, 'INSERT IGNORE') && str_contains($migSinComentarios, 'cobro_politica (id) VALUES (1)'));
$ultimoSelect = $migSinComentarios !== '' ? (string) substr($migSinComentarios, (int) strrpos($migSinComentarios, "\nSELECT") + 1) : '';
wa_chk('027: termina con un solo SELECT (el unico que muestra phpMyAdmin) que trae todo_ok',
    preg_match_all('/^SELECT\b/m', $migSinComentarios) === 1 && str_contains($ultimoSelect, 'todo_ok')
    && preg_match('/\ASELECT[^;]*;\s*\z/', $ultimoSelect) === 1, $ultimoSelect);
wa_chk('027: no borra ni cambia datos (ni DROP, DELETE, TRUNCATE ni UPDATE; el ON DELETE CASCADE de la FK no cuenta)',
    $mig !== '' && preg_match('/\b(DROP|DELETE|TRUNCATE|UPDATE)\b/i', (string) preg_replace('/ON\s+DELETE\s+CASCADE/i', '', $migSinComentarios)) !== 1);

// Un error de comillas o de parentesis dentro de un CONCAT solo lo veria MySQL: se parte el script en sentencias como lo hace un
// cliente (un ';' dentro de una cadena no corta; una comilla doble '' dentro de una cadena abre y cierra) y se revisa que ninguna
// cadena quede abierta al final y que los parentesis de cada sentencia queden balanceados.
$sentencias = [];
$actual = '';
$dentroDeCadena = false;
foreach (str_split($migSinComentarios) as $caracter) {
    if ($caracter === "'") {
        $dentroDeCadena = !$dentroDeCadena;
    }
    if ($caracter === ';' && !$dentroDeCadena) {
        $sentencias[] = trim($actual);
        $actual = '';
        continue;
    }
    $actual .= $caracter;
}
$sentencias[] = trim($actual);
$sentencias = array_values(array_filter($sentencias, static fn(string $s): bool => $s !== ''));
$desbalanceadas = array_values(array_filter($sentencias, static fn(string $s): bool => substr_count($s, '(') !== substr_count($s, ')')));
wa_chk('027: son 30 sentencias, ninguna cadena queda abierta y los parentesis de cada sentencia estan balanceados',
    $mig !== '' && !$dentroDeCadena && $desbalanceadas === [] && count($sentencias) === 30, [count($sentencias), $dentroDeCadena, array_map(static fn(string $s): string => substr($s, 0, 70), $desbalanceadas)]);

// Sin deriva: cada columna de las dos tablas de master_schema.sql esta en la migracion, y son 9 por tabla.
$esquema = $leer('db/master_schema.sql');
/** Las columnas (en orden) de una tabla de master_schema.sql: una por linea, como escribe ese archivo. */
$columnasDe = static function (string $esquema, string $tabla): array {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS ' . preg_quote($tabla, '/') . ' \((.*?)\n\) ENGINE/s', $esquema, $m)) {
        return [];
    }
    $columnas = [];
    foreach (explode("\n", $m[1]) as $linea) {
        if (preg_match('/^\s+(?!PRIMARY\b|KEY\b|UNIQUE\b|CONSTRAINT\b|CHECK\b)([a-z_]+)\s+[A-Za-z]/', $linea, $c)) {
            $columnas[] = $c[1];
        }
    }
    return $columnas;
};
foreach ([
    'cobro_politica' => ['id', 'aviso_activo', 'aviso_dias_antes', 'aviso_texto', 'bloqueo_activo', 'bloqueo_dias_gracia', 'bloqueo_texto', 'user_id', 'updated_at'],
    'cobro_politica_empresa' => ['client_id', 'avisar', 'bloquear', 'dias_gracia', 'prorroga_hasta', 'motivo', 'user_id', 'created_at', 'updated_at'],
] as $tabla => $esperadas) {
    $enEsquema = $columnasDe($esquema, $tabla);
    wa_chk("master_schema.sql: {$tabla} tiene sus 9 columnas, en orden", $enEsquema === $esperadas, $enEsquema);
    $faltan = array_values(array_filter($esperadas, static fn(string $c): bool => preg_match('/(?<!\w)' . preg_quote($c, '/') . ' /', $migSinComentarios) !== 1));
    wa_chk("027: cada columna de {$tabla} esta en la migracion", $mig !== '' && $faltan === [], $faltan);
}

// El registro: verificador, README y la doc del esquema.
$verificador = $leer('tools/verificar_migraciones_master.sql');
wa_chk("verificar_migraciones_master.sql: la fila '027' cuenta 9 columnas en cada tabla",
    preg_match("/SELECT '027', '027_cobro_politica\\.sql'.*?TABLE_NAME = 'cobro_politica'\\) = 9.*?TABLE_NAME = 'cobro_politica_empresa'\\) = 9/s", $verificador) === 1);
wa_chk('verificar_migraciones_master.sql: la cabecera nombra la 027',
    preg_match('/\A(?:--[^\n]*\n)+/', $verificador, $cabecera) === 1 && str_contains($cabecera[0], 'La 027'));
$readme = $leer('db/migrations/README.md');
wa_chk('README de migraciones: trae la entrada «Master 027» y su lista de idempotentes termina en 026, 027, 028 y 029',
    str_contains($readme, '**Master 027**') && str_contains($readme, 'en el master, 007, 008, 010, 011, 012, 013, 014, 015, 017, 018, 019, 020, 021, 022, 023, 024, 026, 027, 028 y 029'));
$docEsquema = $leer('docs/database/schema.md');
wa_chk('docs/database/schema.md: nombra las dos tablas',
    str_contains($docEsquema, '`cobro_politica`') && str_contains($docEsquema, '`cobro_politica_empresa`'));

// ===========================================================================
// Parte 1 — CobroPolitica: las reglas puras del estado de pago, los avisos y sus textos (sin base y sin reloj)
// ===========================================================================
echo "\n== Parte 1: CobroPolitica, las reglas puras ==\n";
require_once __DIR__ . '/../src/Utils/Cobros/CobroReglas.php';
require_once __DIR__ . '/../src/Utils/Cobros/CobroPolitica.php';

wa_chk('CobroReglas::texto255 es publica (CobroPolitica la reusa para los textos y el motivo)',
    (new ReflectionMethod('CobroReglas', 'texto255'))->isPublic());

/** El efectivo de una empresa que bloquea en ecf, con 5 dias de gracia y el aviso 3 dias antes; $c cambia lo que haga falta. */
$ef = static fn(array $c = []): array => $c + ['aplica_aviso' => true, 'dias_antes' => 3, 'bloquea' => true, 'gracia' => 5, 'prorroga_hasta' => null];
/** ¿El resultado trae estos valores (comparados en estricto; el resto de sus claves no importa)? */
$trae = static function (array $resultado, array $esperado): bool {
    $visto = [];
    foreach ($esperado as $clave => $_) {
        $visto[$clave] = array_key_exists($clave, $resultado) ? $resultado[$clave] : '(falta)';
    }
    return $visto === $esperado;
};

// --- estado(): la tabla de dias (vence el 15, gracia 5, aviso 3 dias antes, bloquea, ecf) -------------------------------------
foreach ([
    ['2026-12-11', 'al_dia', 4, 0, false], ['2026-12-12', 'por_vencer', 3, 0, false], ['2026-12-15', 'por_vencer', 0, 0, false],
    ['2026-12-16', 'vencido', null, 1, false], ['2026-12-20', 'vencido', null, 5, false], ['2026-12-21', 'bloqueada', null, 6, true],
] as [$hoy, $nivel, $paraVencer, $atraso, $bloqueada]) {
    $e = CobroPolitica::estado('2026-12-15', $hoy, 'ecf', $ef());
    wa_chk("estado: vence el 15 con gracia 5, hoy {$hoy} es {$nivel} (atraso {$atraso})",
        $e === ['nivel' => $nivel, 'vence' => '2026-12-15', 'dias_para_vencer' => $paraVencer, 'dias_atraso' => $atraso,
            'bloqueo_desde' => '2026-12-21', 'bloquearia_desde' => '2026-12-21', 'bloqueada' => $bloqueada], $e);
}
$e = CobroPolitica::estado('2026-12-15', '2026-12-21', 'ecf', $ef(['bloquea' => false]));
wa_chk('estado: con el bloqueo apagado el dia 21 sigue vencido y solo dice cuando bloquearia',
    $trae($e, ['nivel' => 'vencido', 'bloqueada' => false, 'bloqueo_desde' => null, 'bloquearia_desde' => '2026-12-21']), $e);
foreach (['testecf', 'certecf'] as $ambiente) {
    $e = CobroPolitica::estado('2026-12-15', '2026-12-30', $ambiente, $ef());
    wa_chk("estado: en {$ambiente} nunca se bloquea (solo en ecf), aunque el bloqueo este encendido y el atraso sea de 15 dias",
        $trae($e, ['nivel' => 'vencido', 'dias_atraso' => 15, 'bloqueada' => false, 'bloqueo_desde' => null, 'bloquearia_desde' => '2026-12-21']), $e);
}
foreach ([['2026-12-21', 'vencido', false], ['2026-12-22', 'vencido', false], ['2026-12-23', 'vencido', false], ['2026-12-24', 'bloqueada', true]] as [$hoy, $nivel, $bloqueada]) {
    $e = CobroPolitica::estado('2026-12-15', $hoy, 'ecf', $ef(['prorroga_hasta' => '2026-12-23']));
    wa_chk("estado: con prorroga hasta el 23, el {$hoy} es {$nivel} y el bloqueo llega el 24 (tambien lo dice durante la prorroga)",
        $trae($e, ['nivel' => $nivel, 'bloqueada' => $bloqueada, 'bloqueo_desde' => '2026-12-24', 'bloquearia_desde' => '2026-12-24']), $e);
}
$e = CobroPolitica::estado('2026-12-15', '2026-12-21', 'ecf', $ef(['prorroga_hasta' => '2026-12-18']));
wa_chk('estado: una prorroga que termina ANTES de la gracia no adelanta ni atrasa el bloqueo: el 21 bloquea',
    $trae($e, ['nivel' => 'bloqueada', 'bloqueo_desde' => '2026-12-21']), $e);
foreach ([['2026-12-15', 'por_vencer', false], ['2026-12-16', 'bloqueada', true]] as [$hoy, $nivel, $bloqueada]) {
    $e = CobroPolitica::estado('2026-12-15', $hoy, 'ecf', $ef(['gracia' => 0]));
    wa_chk("estado: con gracia 0 y vence el 15, el {$hoy} es {$nivel}", $trae($e, ['nivel' => $nivel, 'bloqueada' => $bloqueada, 'bloquearia_desde' => '2026-12-16']), $e);
}
$e = CobroPolitica::estado(null, '2026-12-14', 'ecf', $ef());
wa_chk('estado: sin cobro abierto todo es nulo, 0 o false y el nivel es al_dia',
    $e === ['nivel' => 'al_dia', 'vence' => null, 'dias_para_vencer' => null, 'dias_atraso' => 0, 'bloqueo_desde' => null, 'bloquearia_desde' => null, 'bloqueada' => false], $e);
foreach ([['2026-12-28', 5, '2027-01-03'], ['2028-02-24', 4, '2028-02-29'], ['2027-02-24', 4, '2027-03-01']] as [$vence, $gracia, $desde]) {
    $e = CobroPolitica::estado($vence, $vence, 'ecf', $ef(['gracia' => $gracia]));
    wa_chk("estado: vence {$vence} con gracia {$gracia} bloquea desde {$desde} (cruza fin de mes, de ano o el 29 de febrero)",
        $trae($e, ['bloquearia_desde' => $desde, 'bloqueo_desde' => $desde]), $e);
    $dia = CobroPolitica::estado($vence, $desde, 'ecf', $ef(['gracia' => $gracia]));
    $antes = CobroPolitica::estado($vence, CobroReglas::sumarDias($desde, -1), 'ecf', $ef(['gracia' => $gracia]));
    wa_chk("estado: ese mismo dia ({$desde}) ya esta bloqueada y la vispera no", $dia['bloqueada'] === true && $antes['bloqueada'] === false, [$dia, $antes]);
}

// --- efectivo(): lo general y la excepcion de la empresa ---------------------------------------------------------------------
$general0 = CobroPolitica::GENERAL_POR_DEFECTO;
wa_chk('GENERAL_POR_DEFECTO: aviso activo, 3 dias antes, bloqueo apagado, 5 de gracia y sin textos propios',
    $general0 === ['aviso_activo' => true, 'aviso_dias_antes' => 3, 'aviso_texto' => null, 'bloqueo_activo' => false, 'bloqueo_dias_gracia' => 5, 'bloqueo_texto' => null], $general0);
$lo_general = ['aplica_aviso' => true, 'dias_antes' => 3, 'bloquea' => false, 'gracia' => 5, 'prorroga_hasta' => null];
wa_chk('efectivo: sin excepcion son los valores generales', CobroPolitica::efectivo($general0, null) === $lo_general, CobroPolitica::efectivo($general0, null));
wa_chk('efectivo: todos los campos de la excepcion en null tambien son lo general',
    CobroPolitica::efectivo($general0, ['avisar' => null, 'bloquear' => null, 'dias_gracia' => null, 'prorroga_hasta' => null, 'motivo' => 'x']) === $lo_general);
foreach ([
    'avisar false -> no aplica el aviso' => [$general0, ['avisar' => false], ['aplica_aviso' => false]],
    'avisar true con el aviso apagado en general -> si aplica' => [['aviso_activo' => false] + $general0, ['avisar' => true], ['aplica_aviso' => true]],
    'bloquear true con el bloqueo apagado en general -> bloquea' => [$general0, ['bloquear' => true], ['bloquea' => true]],
    'bloquear false con el bloqueo encendido en general -> no bloquea' => [['bloqueo_activo' => true] + $general0, ['bloquear' => false], ['bloquea' => false]],
    'dias_gracia 0 es una gracia de 0 (no cae en lo general)' => [$general0, ['dias_gracia' => 0], ['gracia' => 0]],
    'una prorroga se copia tal cual' => [$general0, ['prorroga_hasta' => '2026-12-23'], ['prorroga_hasta' => '2026-12-23']],
] as $titulo => [$gen, $exc, $esperado]) {
    $r = CobroPolitica::efectivo($gen, $exc);
    wa_chk("efectivo: {$titulo}", $trae($r, $esperado), $r);
}
$deLaBase = CobroPolitica::efectivo(
    ['aviso_activo' => '1', 'aviso_dias_antes' => '3', 'aviso_texto' => null, 'bloqueo_activo' => '0', 'bloqueo_dias_gracia' => '5', 'bloqueo_texto' => null],
    ['avisar' => '0', 'bloquear' => '1', 'dias_gracia' => '2', 'prorroga_hasta' => '2026-12-23', 'motivo' => null]);
wa_chk("efectivo: los valores como los entrega la base ('1', '0', '3') se normalizan a booleanos y enteros",
    $deLaBase === ['aplica_aviso' => false, 'dias_antes' => 3, 'bloquea' => true, 'gracia' => 2, 'prorroga_hasta' => '2026-12-23'], $deLaBase);

// --- fechaLarga() y los textos ----------------------------------------------------------------------------------------------
foreach (['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'] as $i => $mes) {
    $dia = $i % 2 === 0 ? '01' : '15';
    wa_chk("fechaLarga: 2026-" . sprintf('%02d', $i + 1) . "-{$dia} es " . (int) $dia . " de {$mes}", CobroPolitica::fechaLarga(sprintf('2026-%02d-%s', $i + 1, $dia)) === (int) $dia . " de {$mes}");
}
/** El texto del aviso (por defecto o el general que se pase) para un vencimiento del 15 de diciembre. */
$aviso = static fn(string $hoy, array $efectivo, array $general = [], string $ambiente = 'ecf'): string => CobroPolitica::textoAviso(
    CobroPolitica::estado('2026-12-15', $hoy, $ambiente, $efectivo), $efectivo, $general + CobroPolitica::GENERAL_POR_DEFECTO);
$sinBloqueo = $ef(['bloquea' => false]);
$frase = ' Desde el 21 de diciembre no podrás emitir comprobantes electrónicos si sigue pendiente.';
foreach ([
    ['vence hoy', '2026-12-15', $sinBloqueo, 'Tu suscripción vence hoy.'],
    ['vence mañana', '2026-12-14', $sinBloqueo, 'Tu suscripción vence mañana.'],
    ['vence en 3 días', '2026-12-12', $sinBloqueo, 'Tu suscripción vence el 15 de diciembre (en 3 días).'],
    ['vencida hace 1 día', '2026-12-16', $sinBloqueo, 'Tu suscripción venció el 15 de diciembre (hace 1 día).'],
    ['vencida hace 3 días', '2026-12-18', $sinBloqueo, 'Tu suscripción venció el 15 de diciembre (hace 3 días).'],
    ['con el bloqueo habilitado, a 1 día, anuncia desde cuándo', '2026-12-14', $ef(), 'Tu suscripción vence mañana.' . $frase],
    ['con el bloqueo habilitado y vencida, también lo anuncia', '2026-12-18', $ef(), 'Tu suscripción venció el 15 de diciembre (hace 3 días).' . $frase],
] as [$titulo, $hoy, $efectivo, $esperado]) {
    $t = $aviso($hoy, $efectivo);
    wa_chk("textoAviso: {$titulo}", $t === $esperado, $t);
}
wa_chk('textoAviso: en testecf no promete un bloqueo que no llegara', $aviso('2026-12-14', $ef(), [], 'testecf') === 'Tu suscripción vence mañana.');
wa_chk('textoAviso: con el bloqueo apagado no promete un bloqueo que no llegara', $aviso('2026-12-14', $sinBloqueo) === 'Tu suscripción vence mañana.');
$t = $aviso('2026-12-12', $ef(), ['aviso_texto' => 'Paga el {vence} ({gracia} días) {inventado}']);
wa_chk('textoAviso: un texto propio sustituye {vence} y {gracia} y deja un marcador desconocido tal cual', $t === 'Paga el 15 de diciembre (5 días) {inventado}', $t);
$t = $aviso('2026-12-12', $ef(), ['aviso_texto' => '{cuando}|{vence}|{bloqueo_desde}|{gracia}|{bloqueo}']);
wa_chk('textoAviso: los cinco marcadores, con el bloqueo habilitado',
    $t === 'vence el 15 de diciembre (en 3 días)|15 de diciembre|21 de diciembre|5|Desde el 21 de diciembre no podrás emitir comprobantes electrónicos si sigue pendiente.', $t);
$t = $aviso('2026-12-12', $sinBloqueo, ['aviso_texto' => '{cuando}|{bloqueo_desde}|{bloqueo}|']);
wa_chk('textoAviso: con el bloqueo apagado {bloqueo_desde} y {bloqueo} quedan vacíos y no sobran espacios', $t === 'vence el 15 de diciembre (en 3 días)|||', $t);
foreach (['', '   ', "\n"] as $vacio) {
    wa_chk('textoAviso: un texto propio vacío (' . json_encode($vacio) . ') cae en el texto por defecto', $aviso('2026-12-14', $sinBloqueo, ['aviso_texto' => $vacio]) === 'Tu suscripción vence mañana.');
}
foreach (['{bloqueo}', '{bloqueo_desde}', ' {bloqueo} {bloqueo_desde} ', '{bloqueo}{bloqueo}'] as $enBlanco) {
    wa_chk('textoAviso: un texto propio que queda en blanco al sustituir (' . json_encode($enBlanco) . ' con el bloqueo apagado) cae en el texto por defecto: el banner nunca sale vacío',
        $aviso('2026-12-14', $sinBloqueo, ['aviso_texto' => $enBlanco]) === 'Tu suscripción vence mañana.', $aviso('2026-12-14', $sinBloqueo, ['aviso_texto' => $enBlanco]));
}
wa_chk('textoAviso: ...pero con el bloqueo habilitado ese mismo {bloqueo} sí dice algo y se queda (no cae en el texto por defecto)',
    str_starts_with($aviso('2026-12-14', $ef(), ['aviso_texto' => '{bloqueo}']), 'Desde el 21 de diciembre'), $aviso('2026-12-14', $ef(), ['aviso_texto' => '{bloqueo}']));
$t = $aviso('2026-12-14', $sinBloqueo, ['aviso_texto' => '<b>Ojo</b> & {cuando}  <script>x</script>']);
wa_chk('textoAviso: el HTML de un texto propio pasa como texto, sin tocarlo (la web lo pinta como texto)', $t === '<b>Ojo</b> & vence mañana <script>x</script>', $t);
$bloqueada = CobroPolitica::estado('2026-12-15', '2026-12-21', 'ecf', $ef());
$t = CobroPolitica::textoBloqueo($bloqueada, $ef(), $general0);
wa_chk('textoBloqueo: el texto por defecto',
    $t === 'La emisión de comprobantes electrónicos está suspendida porque tu suscripción venció el 15 de diciembre. Se reactiva cuando se registre el pago; contacta a soporte.', $t);
$t = CobroPolitica::textoBloqueo($bloqueada, $ef(), ['bloqueo_texto' => 'Bloqueada desde el {bloqueo_desde} ({vence}).'] + $general0);
wa_chk('textoBloqueo: un texto propio con sus marcadores', $t === 'Bloqueada desde el 21 de diciembre (15 de diciembre).', $t);

// --- aviso(): la respuesta de GET /api/aviso-pago ---------------------------------------------------------------------------
$respuesta = static function (string $hoy, array $efectivo, string $ambiente = 'ecf') use ($general0): array {
    $estado = CobroPolitica::estado('2026-12-15', $hoy, $ambiente, $efectivo);
    return CobroPolitica::aviso($estado, $efectivo, $general0, $hoy);
};
$r = $respuesta('2026-12-14', $sinBloqueo);
wa_chk('aviso: por vencer trae el estado, el mensaje y el dia, en ese orden',
    $r === ['mostrar' => true, 'nivel' => 'por_vencer', 'vence' => '2026-12-15', 'dias_para_vencer' => 1, 'dias_atraso' => 0,
        'bloqueo_desde' => null, 'bloqueada' => false, 'mensaje' => 'Tu suscripción vence mañana.', 'hoy' => '2026-12-14'], $r);
$r = $respuesta('2026-12-21', $ef());
wa_chk('aviso: bloqueada trae el texto de bloqueo y bloqueada true',
    $trae($r, ['mostrar' => true, 'nivel' => 'bloqueada', 'bloqueada' => true, 'bloqueo_desde' => '2026-12-21', 'dias_atraso' => 6])
    && str_starts_with($r['mensaje'], 'La emisión de comprobantes electrónicos está suspendida'), $r);
wa_chk('aviso: vencida con el aviso apagado no muestra nada', $respuesta('2026-12-17', $ef(['aplica_aviso' => false, 'bloquea' => false])) === ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => '2026-12-17']);
$r = $respuesta('2026-12-21', $ef(['aplica_aviso' => false]));
wa_chk('aviso: bloqueada se muestra siempre, aunque el aviso este apagado', $trae($r, ['mostrar' => true, 'nivel' => 'bloqueada']), $r);
$r = CobroPolitica::aviso(CobroPolitica::estado('2026-12-15', '2026-12-14', 'ecf', $sinBloqueo), $sinBloqueo, ['aviso_texto' => '{bloqueo}'] + $general0, '2026-12-14');
wa_chk('aviso: con un texto propio que queda en blanco se muestra el texto por defecto: el mensaje de un banner mostrado nunca es vacío',
    ($r['mostrar'] ?? null) === true && ($r['mensaje'] ?? '') === 'Tu suscripción vence mañana.', $r);
wa_chk('aviso: al dia no muestra nada', $respuesta('2026-12-01', $ef()) === ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => '2026-12-01']);
wa_chk('sinAviso: la respuesta de "nada que mostrar" se define una sola vez y es la que da aviso() cuando no hay nada',
    method_exists('CobroPolitica', 'sinAviso') && CobroPolitica::sinAviso('2026-12-14') === ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => '2026-12-14']
    && CobroPolitica::sinAviso('2026-12-01') === $respuesta('2026-12-01', $ef()));
wa_chk('aviso: sin cobro abierto no muestra nada',
    CobroPolitica::aviso(CobroPolitica::estado(null, '2026-12-14', 'ecf', $ef()), $ef(), $general0, '2026-12-14') === ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => '2026-12-14']);
$sinFuga = true;
foreach (['2026-12-11', '2026-12-14', '2026-12-17', '2026-12-21'] as $hoy) {
    foreach ([$ef(), $sinBloqueo] as $efectivo) {
        $r = $respuesta($hoy, $efectivo);
        $sinFuga = $sinFuga && !array_key_exists('monto', $r) && !array_key_exists('bloquearia_desde', $r);
    }
}
wa_chk('aviso: la respuesta nunca trae monto ni bloquearia_desde', $sinFuga);
$r = $respuesta('2026-12-14', $sinBloqueo);
wa_chk('aviso: con el bloqueo apagado tampoco insinua cuando bloquearia (bloqueo_desde es null)', $r['bloqueo_desde'] === null, $r);

// --- validarGeneral() y validarExcepcion() ----------------------------------------------------------------------------------
$cuerpo = static fn(array $a): object => (object) $a;
/** ¿Es un ['error', texto no vacio, 422]? */
$es422 = static fn(mixed $r): bool => is_array($r) && ($r[0] ?? '') === 'error' && ($r[2] ?? 0) === 422 && is_string($r[1] ?? null) && $r[1] !== '';
foreach ([3, '3', 1, 30, '30', ' 7 '] as $bueno) {
    $r = CobroPolitica::validarGeneral($cuerpo(['aviso_dias_antes' => $bueno]));
    wa_chk('validarGeneral: aviso_dias_antes ' . json_encode($bueno) . ' es valido y devuelve solo esa clave', $r === ['success', ['aviso_dias_antes' => (int) trim((string) $bueno)]], $r);
}
foreach ([0, 31, 3.5, '', null, 'abc', '3.5', -1, '-3', [], true] as $malo) {
    wa_chk('validarGeneral: aviso_dias_antes ' . json_encode($malo) . ' da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['aviso_dias_antes' => $malo]))));
}
foreach ([[true, true], [false, false], ['1', true], ['no', false]] as [$entra, $sale]) {
    wa_chk('validarGeneral: aviso_activo ' . json_encode($entra), CobroPolitica::validarGeneral($cuerpo(['aviso_activo' => $entra])) === ['success', ['aviso_activo' => $sale]]);
}
foreach (['quizá', null, 2, []] as $malo) {
    wa_chk('validarGeneral: aviso_activo ' . json_encode($malo) . ' da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['aviso_activo' => $malo]))));
}
wa_chk('validarGeneral: un texto de 500 ñ es valido (el limite cuenta caracteres, no bytes)',
    CobroPolitica::validarGeneral($cuerpo(['aviso_texto' => str_repeat('ñ', 500)])) === ['success', ['aviso_texto' => str_repeat('ñ', 500)]]);
wa_chk('validarGeneral: un texto de 501 ñ da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['aviso_texto' => str_repeat('ñ', 501)]))));
foreach (['', '   ', null] as $vacio) {
    wa_chk('validarGeneral: aviso_texto ' . json_encode($vacio) . ' vuelve al texto por defecto (null)', CobroPolitica::validarGeneral($cuerpo(['aviso_texto' => $vacio])) === ['success', ['aviso_texto' => null]]);
}
wa_chk('validarGeneral: un texto con HTML y marcadores inventados pasa intacto (es texto plano, no se limpia)',
    CobroPolitica::validarGeneral($cuerpo(['aviso_texto' => '<b>x</b> {inventado}'])) === ['success', ['aviso_texto' => '<b>x</b> {inventado}']]);
wa_chk('validarGeneral: un texto que no es texto (un arreglo) da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['aviso_texto' => ['x']]))));
wa_chk('validarGeneral: varias claves a la vez devuelven solo las que llegaron',
    CobroPolitica::validarGeneral($cuerpo(['aviso_activo' => false, 'aviso_dias_antes' => 7, 'otra' => 'x'])) === ['success', ['aviso_activo' => false, 'aviso_dias_antes' => 7]]);
wa_chk('validarGeneral: un cuerpo sin ninguna clave conocida da 422', $es422(CobroPolitica::validarGeneral($cuerpo([]))) && $es422(CobroPolitica::validarGeneral($cuerpo(['otra' => 1]))));

// --- validarGeneral(): los campos del bloqueo (Entrega 2) -------------------------------------------------------------------
foreach ([5, '5', 0, '0', 60, '60', ' 7 '] as $bueno) {
    $r = CobroPolitica::validarGeneral($cuerpo(['bloqueo_dias_gracia' => $bueno]));
    wa_chk('validarGeneral: bloqueo_dias_gracia ' . json_encode($bueno) . ' es valido (0 a 60) y devuelve solo esa clave', $r === ['success', ['bloqueo_dias_gracia' => (int) trim((string) $bueno)]], $r);
}
foreach ([-1, 61, 5.5, '5.5', '', null, 'abc', true, '-1', [], 1000, '1000'] as $malo) {
    wa_chk('validarGeneral: bloqueo_dias_gracia ' . json_encode($malo) . ' da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['bloqueo_dias_gracia' => $malo]))));
}
foreach ([[true, true], [false, false], ['si', true], ['0', false], [1, true]] as [$entra, $sale]) {
    wa_chk('validarGeneral: bloqueo_activo ' . json_encode($entra), CobroPolitica::validarGeneral($cuerpo(['bloqueo_activo' => $entra])) === ['success', ['bloqueo_activo' => $sale]]);
}
foreach (['quizá', null, 2, []] as $malo) {
    wa_chk('validarGeneral: bloqueo_activo ' . json_encode($malo) . ' da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['bloqueo_activo' => $malo]))));
}
wa_chk('validarGeneral: un bloqueo_texto de 500 ñ es valido y uno de 501 da 422 (el limite cuenta caracteres, no bytes)',
    CobroPolitica::validarGeneral($cuerpo(['bloqueo_texto' => str_repeat('ñ', 500)])) === ['success', ['bloqueo_texto' => str_repeat('ñ', 500)]]
    && $es422(CobroPolitica::validarGeneral($cuerpo(['bloqueo_texto' => str_repeat('ñ', 501)]))));
foreach (['', '   ', null] as $vacio) {
    wa_chk('validarGeneral: bloqueo_texto ' . json_encode($vacio) . ' vuelve al texto por defecto (null)', CobroPolitica::validarGeneral($cuerpo(['bloqueo_texto' => $vacio])) === ['success', ['bloqueo_texto' => null]]);
}
wa_chk('validarGeneral: un bloqueo_texto que no es texto (un arreglo) da 422', $es422(CobroPolitica::validarGeneral($cuerpo(['bloqueo_texto' => ['x']]))));
wa_chk('validarGeneral: el aviso y el bloqueo juntos devuelven solo las claves que llegaron, el aviso primero',
    CobroPolitica::validarGeneral($cuerpo(['bloqueo_texto' => 'Paga ya', 'aviso_dias_antes' => 7, 'bloqueo_activo' => true, 'bloqueo_dias_gracia' => 3, 'otra' => 1]))
        === ['success', ['aviso_dias_antes' => 7, 'bloqueo_activo' => true, 'bloqueo_dias_gracia' => 3, 'bloqueo_texto' => 'Paga ya']]);

// --- validarExcepcion(): las CINCO claves (RF6) -----------------------------------------------------------------------------
$hoyRD = '2026-12-14';
$nulas = ['avisar' => null, 'bloquear' => null, 'dias_gracia' => null, 'prorroga_hasta' => null, 'motivo' => null];
/** El cuerpo de una excepcion con las cinco claves (la clave tiene que venir, aunque sea null); $c cambia lo que haga falta. */
$excepcion = static fn(array $c = []): object => (object) array_replace($nulas, $c);
/** Lo que devuelve el validador para un cuerpo valido: las cinco claves, en el orden de la base. */
$salida = static fn(array $c = []): array => ['success', array_replace($nulas, $c)];
foreach ([[true, true], [false, false], [null, null]] as [$entra, $sale]) {
    wa_chk('validarExcepcion: avisar ' . json_encode($entra), CobroPolitica::validarExcepcion($excepcion(['avisar' => $entra]), $hoyRD) === $salida(['avisar' => $sale]));
}
wa_chk("validarExcepcion: avisar 'quizá' da 422", $es422(CobroPolitica::validarExcepcion($excepcion(['avisar' => 'quizá']), $hoyRD)));
foreach ([[true, true], [false, false], [null, null], ['si', true], ['0', false]] as [$entra, $sale]) {
    wa_chk('validarExcepcion: bloquear ' . json_encode($entra), CobroPolitica::validarExcepcion($excepcion(['bloquear' => $entra]), $hoyRD) === $salida(['bloquear' => $sale]));
}
foreach (['quizá', 2, []] as $malo) {
    wa_chk('validarExcepcion: bloquear ' . json_encode($malo) . ' da 422', $es422(CobroPolitica::validarExcepcion($excepcion(['bloquear' => $malo]), $hoyRD)));
}
foreach ([[null, null], [0, 0], [7, 7], ['7', 7], [60, 60], [' 7 ', 7]] as [$entra, $sale]) {
    wa_chk('validarExcepcion: dias_gracia ' . json_encode($entra) . ' (el 0 es una gracia de 0, no "lo general")',
        CobroPolitica::validarExcepcion($excepcion(['dias_gracia' => $entra]), $hoyRD) === $salida(['dias_gracia' => $sale]));
}
foreach ([-1, 61, 5.5, '5.5', '', 'abc', true, [], '-1'] as $malo) {
    wa_chk('validarExcepcion: dias_gracia ' . json_encode($malo) . ' da 422', $es422(CobroPolitica::validarExcepcion($excepcion(['dias_gracia' => $malo]), $hoyRD)));
}
foreach (['2026-12-23', '2026-12-14', '2099-01-01'] as $buena) {
    wa_chk("validarExcepcion: prorroga_hasta {$buena} es valida (hoy, el 2026-12-14, cuenta: es inclusive)",
        CobroPolitica::validarExcepcion($excepcion(['prorroga_hasta' => $buena]), $hoyRD) === $salida(['prorroga_hasta' => $buena]));
}
foreach (['', '   ', null] as $vacia) {
    wa_chk('validarExcepcion: prorroga_hasta ' . json_encode($vacia) . ' es "sin prorroga" (null)', CobroPolitica::validarExcepcion($excepcion(['prorroga_hasta' => $vacia]), $hoyRD) === $salida());
}
foreach (['2026-12-13', '2026-02-30', '2026-12-1', '23/12/2026', 20261223, '2026-12-23 ', ' 2026-12-23', '2026-12-23T00:00:00', true, [], '1999-12-31', '2101-01-01'] as $mala) {
    wa_chk('validarExcepcion: prorroga_hasta ' . json_encode($mala) . ' da 422 (no es una fecha AAAA-MM-DD real de hoy en adelante)',
        $es422(CobroPolitica::validarExcepcion($excepcion(['prorroga_hasta' => $mala]), $hoyRD)));
}
wa_chk('validarExcepcion: la prorroga se compara con el "hoy" que se le pasa (no con el reloj): con hoy el 20, el 19 da 422 y el 20 vale',
    $es422(CobroPolitica::validarExcepcion($excepcion(['prorroga_hasta' => '2026-12-19']), '2026-12-20'))
    && CobroPolitica::validarExcepcion($excepcion(['prorroga_hasta' => '2026-12-20']), '2026-12-20') === $salida(['prorroga_hasta' => '2026-12-20']));
foreach (array_keys($nulas) as $falta) {
    $r = CobroPolitica::validarExcepcion((object) array_diff_key($nulas, [$falta => true]), $hoyRD);
    wa_chk("validarExcepcion: un cuerpo sin la clave {$falta} da 422 (la excepcion trae las cinco: lo ausente ya no vale \"lo general\")", $es422($r), $r);
}
wa_chk('validarExcepcion: {} y {"bloquear": true} dan 422 (antes quitaban la excepcion entera y respondian 200)',
    $es422(CobroPolitica::validarExcepcion($cuerpo([]), $hoyRD)) && $es422(CobroPolitica::validarExcepcion($cuerpo(['bloquear' => true]), $hoyRD)));
wa_chk('validarExcepcion: el cuerpo de la pantalla de la Entrega 1 (solo avisar y motivo) da 422: una pestana vieja no borra en silencio el bloqueo ni la prorroga',
    $es422(CobroPolitica::validarExcepcion($cuerpo(['avisar' => false, 'motivo' => 'Paga tarde']), $hoyRD)));
wa_chk('validarExcepcion: las cinco claves en null son validas (asi se quita una excepcion) y una clave de mas se ignora',
    CobroPolitica::validarExcepcion($excepcion(), $hoyRD) === $salida() && CobroPolitica::validarExcepcion($excepcion(['otra' => 1]), $hoyRD) === $salida());
wa_chk('validarExcepcion: un cuerpo completo devuelve las cinco claves en orden, con el motivo recortado',
    CobroPolitica::validarExcepcion($excepcion(['avisar' => true, 'bloquear' => true, 'dias_gracia' => 0, 'prorroga_hasta' => '2026-12-23', 'motivo' => '  Paga tarde  ']), $hoyRD)
        === ['success', ['avisar' => true, 'bloquear' => true, 'dias_gracia' => 0, 'prorroga_hasta' => '2026-12-23', 'motivo' => 'Paga tarde']]);
wa_chk('validarExcepcion: un motivo de 150 caracteres es valido y uno de 151 da 422',
    CobroPolitica::validarExcepcion($excepcion(['motivo' => str_repeat('a', 150)]), $hoyRD)[0] === 'success'
    && $es422(CobroPolitica::validarExcepcion($excepcion(['motivo' => str_repeat('a', 151)]), $hoyRD)));
wa_chk('validarExcepcion: un motivo en blanco es null', CobroPolitica::validarExcepcion($excepcion(['motivo' => '   ']), $hoyRD) === $salida());

// --- validarSimulacion(): la consulta de GET /politica?bloqueo_activo=1&dias_gracia=5 ---------------------------------------
$simOk = static fn(?bool $activo, ?int $gracia): array => ['success', ['bloqueo_activo' => $activo, 'bloqueo_dias_gracia' => $gracia]];
wa_chk('validarSimulacion: bloqueo_activo=1 y dias_gracia=5 de la consulta', CobroPolitica::validarSimulacion(['bloqueo_activo' => '1', 'dias_gracia' => '5']) === $simOk(true, 5));
wa_chk('validarSimulacion: sin nada en la consulta (la vista normal) los dos van null', CobroPolitica::validarSimulacion([]) === $simOk(null, null));
wa_chk('validarSimulacion: con una sola clave la otra queda null, y lo demas de la consulta se ignora',
    CobroPolitica::validarSimulacion(['dias_gracia' => '0', 'otra' => 'x']) === $simOk(null, 0) && CobroPolitica::validarSimulacion(['bloqueo_activo' => 'no']) === $simOk(false, null));
foreach (['true' => true, 'false' => false, '0' => false, 'si' => true] as $texto => $valor) {
    wa_chk("validarSimulacion: bloqueo_activo '{$texto}'", CobroPolitica::validarSimulacion(['bloqueo_activo' => $texto]) === $simOk($valor, null));
}
foreach ([['dias_gracia' => 'abc'], ['bloqueo_activo' => 'quizá'], ['dias_gracia' => ''], ['bloqueo_activo' => ''], ['dias_gracia' => '61'], ['dias_gracia' => '-1'],
    ['dias_gracia' => '5.5'], ['dias_gracia' => ['5']], ['bloqueo_activo' => ['1']]] as $consulta) {
    wa_chk('validarSimulacion: ' . json_encode($consulta) . ' da 422 (presente pero no valido; solo la clave ausente es "no simular eso")', $es422(CobroPolitica::validarSimulacion($consulta)));
}

// --- lo que se manda a la API -----------------------------------------------------------------------------------------------
$g = CobroPolitica::generalParaApi(['aviso_activo' => '1', 'aviso_dias_antes' => '3', 'aviso_texto' => null, 'bloqueo_activo' => '0', 'bloqueo_dias_gracia' => '5', 'bloqueo_texto' => null]);
wa_chk('generalParaApi: tipos reales y los dos textos efectivos son los por defecto cuando no hay texto propio',
    $g === ['aviso_activo' => true, 'aviso_dias_antes' => 3, 'aviso_texto' => null, 'texto_aviso_efectivo' => 'Tu suscripción {cuando}. {bloqueo}',
        'bloqueo_activo' => false, 'bloqueo_dias_gracia' => 5, 'bloqueo_texto' => null, 'texto_bloqueo_efectivo' => CobroPolitica::TEXTO_BLOQUEO], $g);
$g = CobroPolitica::generalParaApi(['aviso_texto' => 'Paga ya', 'bloqueo_texto' => '  Bloqueada desde el {bloqueo_desde}  ', 'bloqueo_activo' => true, 'bloqueo_dias_gracia' => 0] + $general0);
wa_chk('generalParaApi: con textos propios, esos son los efectivos (recortados); el bloqueo encendido y la gracia 0 salen tal cual',
    $trae($g, ['aviso_texto' => 'Paga ya', 'texto_aviso_efectivo' => 'Paga ya', 'bloqueo_texto' => 'Bloqueada desde el {bloqueo_desde}',
        'texto_bloqueo_efectivo' => 'Bloqueada desde el {bloqueo_desde}', 'bloqueo_activo' => true, 'bloqueo_dias_gracia' => 0]), $g);
wa_chk('generalParaApi: un bloqueo_texto en blanco es "sin texto propio": null, y el efectivo es el por defecto',
    $trae(CobroPolitica::generalParaApi(['bloqueo_texto' => '   '] + $general0), ['bloqueo_texto' => null, 'texto_bloqueo_efectivo' => CobroPolitica::TEXTO_BLOQUEO]));
wa_chk('generalParaApi: las claves, en orden: el aviso y despues el bloqueo',
    array_keys($g) === ['aviso_activo', 'aviso_dias_antes', 'aviso_texto', 'texto_aviso_efectivo', 'bloqueo_activo', 'bloqueo_dias_gracia', 'bloqueo_texto', 'texto_bloqueo_efectivo'], array_keys($g));
wa_chk('excepcionParaApi: sin fila es null', CobroPolitica::excepcionParaApi(null) === null);
wa_chk('excepcionParaApi: una fila de la base sale con las cinco claves, en orden y con tipos reales (la fecha sin hora, la gracia 0 sigue siendo 0)',
    CobroPolitica::excepcionParaApi(['client_id' => '7', 'avisar' => '0', 'bloquear' => '1', 'dias_gracia' => '2', 'prorroga_hasta' => '2026-12-23 00:00:00', 'motivo' => 'Paga tarde'])
        === ['avisar' => false, 'bloquear' => true, 'dias_gracia' => 2, 'prorroga_hasta' => '2026-12-23', 'motivo' => 'Paga tarde']
    && CobroPolitica::excepcionParaApi(['avisar' => null, 'motivo' => null]) === $nulas
    && CobroPolitica::excepcionParaApi(['bloquear' => '0', 'dias_gracia' => '0']) === ['avisar' => null, 'bloquear' => false, 'dias_gracia' => 0, 'prorroga_hasta' => null, 'motivo' => null]);

// ===========================================================================
// Parte 2 — Las rutas de soporte y su cableado en el controlador (el texto del codigo: el controlador no corre sin servidor).
// Va ANTES de la parte del modelo porque esa termina con el salto de pdo_sqlite, y un salto no puede esconder estas comprobaciones.
// La tabla de rutas esta en tools/test_cobros_tenants.php (Parte 1), junto con las demas rutas de la plataforma.
// ===========================================================================
echo "\n== Parte 2: el cableado de las rutas de soporte en el controlador ==\n";
$controlador = $leer('src/Controllers/cobroController.php');
$iAcceso = strpos($controlador, 'AccesoGlobal::tieneAcceso(');
/** El cuerpo de un `case` del switch del controlador (hasta el siguiente), sin los comentarios; '' si no existe. */
$caso = static function (string $nombre) use ($controlador): string {
    $i = strpos($controlador, "case '{$nombre}':");
    if ($i === false) {
        return '';
    }
    $fin = strpos($controlador, "\n        case '", $i + 8);
    $texto = substr($controlador, $i, ($fin === false ? strlen($controlador) : $fin) - $i);
    return (string) preg_replace('~^\s*//.*$~m', '', $texto);
};
wa_chk('el controlador carga las reglas puras y el modelo de ajustes (y los dos archivos existen)',
    str_contains($controlador, "require_once(__DIR__ . '/../Utils/Cobros/CobroPolitica.php');")
    && str_contains($controlador, "require_once(__DIR__ . '/../Models/cobroPoliticaModel.php');")
    && $leer('src/Utils/Cobros/CobroPolitica.php') !== '' && $leer('src/Models/cobroPoliticaModel.php') !== '');
foreach (['politica', 'politica_guardar', 'politica_empresa'] as $nombre) {
    $t = $caso($nombre);
    wa_chk("el case '{$nombre}' existe, queda DESPUES de la revision del acceso global y abre negando el ambito de una empresa (404 como buscar y excluir)",
        $t !== '' && $iAcceso !== false && strpos($controlador, "case '{$nombre}':") > $iAcceso
        && preg_match("/^case '{$nombre}':\\s*if \\(!\\\$ambitoTenants\\) \\{\\s*cobrosResponderError\\(\\['error', CobroReglas::MSG_RUTA, 404\\]\\);\\s*break;\\s*\\}/", $t) === 1, $t);
}
$t = $caso('politica');
wa_chk("GET politica: responde la vista del modelo y, sin datos (la 027 no esta aplicada), un 500 con el texto llano de CobroReglas::MSG_POLITICA_SIN_DATOS",
    str_contains($t, '->vista(') && str_contains($t, 'new cobroPoliticaModel(') && str_contains($t, '=== null')
    && str_contains($t, 'CobroReglas::MSG_POLITICA_SIN_DATOS, 500') && str_contains($t, 'cobrosResponder($vista)'), $t);
$iSimulacion = strpos($t, 'CobroPolitica::validarSimulacion($_GET)');
$iVista = strpos($t, '->vista(');
wa_chk("GET politica: valida la consulta con CobroPolitica::validarSimulacion(\$_GET) ANTES de pedir la vista, un 422 sale por cobrosResponderError, y la vista se pide con la simulacion ya validada (nunca con la consulta cruda)",
    $iSimulacion !== false && $iVista !== false && $iSimulacion < $iVista && str_contains($t, 'cobrosResponderError($sim)') && str_contains($t, '->vista($sim[1])')
    && strpos($t, 'cobrosResponderError($sim)') < $iVista && !str_contains($t, '->vista($_GET'), $t);
$t = $caso('politica_guardar');
$iAuditar = strpos($t, 'cobrosAuditar(');
wa_chk("PUT politica: valida el cuerpo con CobroPolitica::validarGeneral, guarda con el modelo y un error del modelo sale por cobrosResponderError",
    str_contains($t, 'CobroPolitica::validarGeneral($body)') && str_contains($t, '->guardarGeneral(') && str_contains($t, '$usuarioId')
    && str_contains($t, 'cobrosResponderError($v)') && str_contains($t, 'cobrosResponderError($r)'), $t);
wa_chk("PUT politica: la bitacora es POLITICA sobre cobro_politica con el valor anterior y el nuevo, y solo si algo cambio; responde lo general que ve la pantalla",
    $iAuditar !== false && substr_count($t, 'cobrosAuditar(') === 1 && str_contains($t, "'action' => 'POLITICA'") && str_contains($t, "'entity_type' => 'cobro_politica'")
    && str_contains($t, "'old_values'") && str_contains($t, "'new_values'") && strpos($t, "if (\$r[1]['cambio'])") !== false && strpos($t, "if (\$r[1]['cambio'])") < $iAuditar
    && str_contains($t, 'cobrosResponder(CobroPolitica::generalParaApi('), $t);
wa_chk('PUT politica: la descripcion de la bitacora dice que es del aviso Y del bloqueo de la emision (el cambio que enciende el bloqueo no se anota como un simple aviso)',
    str_contains($t, 'aviso de vencimiento y del bloqueo de la emisión'), $t);
$t = $caso('politica_empresa');
$iAuditar = strpos($t, 'cobrosAuditar(');
wa_chk("PUT clientes/{id}/politica: valida el cuerpo con CobroPolitica::validarExcepcion (con la fecha de hoy), guarda con el modelo y un error del modelo sale por cobrosResponderError",
    str_contains($t, 'CobroPolitica::validarExcepcion($body, ') && str_contains($t, '->guardarExcepcion($ruta[\'client_id\']') && str_contains($t, '$usuarioId')
    && str_contains($t, 'cobrosResponderError($v)') && str_contains($t, 'cobrosResponderError($r)'), $t);
wa_chk("PUT clientes/{id}/politica: la bitacora es POLITICA_EMPRESA sobre cobro_politica_empresa con el valor anterior y el nuevo, y solo si algo cambio; responde client_id y la excepcion",
    $iAuditar !== false && substr_count($t, 'cobrosAuditar(') === 1 && str_contains($t, "'action' => 'POLITICA_EMPRESA'") && str_contains($t, "'entity_type' => 'cobro_politica_empresa'")
    && str_contains($t, "'old_values'") && str_contains($t, "'new_values'") && strpos($t, "if (\$r[1]['cambio'])") !== false && strpos($t, "if (\$r[1]['cambio'])") < $iAuditar
    && str_contains($t, "'client_id' => \$ruta['client_id']") && str_contains($t, 'CobroPolitica::excepcionParaApi('), $t);
wa_chk('PUT clientes/{id}/politica: la descripcion de la bitacora dice que es del aviso y del bloqueo de la emision',
    substr_count($t, 'aviso de vencimiento y del bloqueo de la emisión') === 2, $t);
wa_chk('MSG_POLITICA_SIN_DATOS es texto llano: dice que falta aplicar la migracion 027 y no trae SQL, nombres de tabla ni de clase',
    defined('CobroReglas::MSG_POLITICA_SIN_DATOS') && str_contains(CobroReglas::MSG_POLITICA_SIN_DATOS, '027')
    && !preg_match('/SQL|SELECT|cobro_politica|PDO|Exception/i', CobroReglas::MSG_POLITICA_SIN_DATOS));
$doc = $leer('docs/modules/cobros.md');
wa_chk('docs/modules/cobros.md tiene la subseccion "Aviso de vencimiento" con las tres rutas de soporte y las dos acciones de la bitacora',
    str_contains($doc, "\n### Aviso de vencimiento") && str_contains($doc, 'GET /api/cobros-tenants/politica') && str_contains($doc, 'PUT /api/cobros-tenants/politica')
    && str_contains($doc, 'PUT /api/cobros-tenants/clientes/{id}/politica') && str_contains($doc, '`POLITICA`') && str_contains($doc, '`POLITICA_EMPRESA`'));
wa_chk('docs/modules/cobros.md documenta los campos del bloqueo (general, excepcion y estado de cada empresa), la simulacion de la consulta y que la excepcion trae las cinco claves',
    str_contains($doc, '`bloqueo_activo`') && str_contains($doc, '`bloqueo_dias_gracia`') && str_contains($doc, '`bloqueo_texto`') && str_contains($doc, '`texto_bloqueo_efectivo`')
    && str_contains($doc, '`bloquear`') && str_contains($doc, '`dias_gracia`') && str_contains($doc, '`prorroga_hasta`') && str_contains($doc, '`bloquearia_desde`')
    && str_contains($doc, 'politica?bloqueo_activo=1&dias_gracia=5') && str_contains($doc, 'cinco claves'));

echo "\n== Parte 2: el endpoint del banner (GET /api/aviso-pago) ==\n";
/** El codigo de un archivo PHP sin comentarios: lo que dice un comentario no cuenta como lo que hace el codigo. */
$sinComentarios = static function (string $php): string {
    $fuera = '';
    foreach (token_get_all($php) as $t) {
        if (is_array($t)) {
            if ($t[0] !== T_COMMENT && $t[0] !== T_DOC_COMMENT) {
                $fuera .= $t[1];
            }
        } else {
            $fuera .= $t;
        }
    }
    return $fuera;
};
$avisoPhp = $leer('src/Controllers/avisoPagoController.php');
$sintaxisOk = false;
try {
    $sintaxisOk = $avisoPhp !== '' && token_get_all($avisoPhp, TOKEN_PARSE) !== [];
} catch (ParseError $e) {
    $sintaxisOk = false;
}
$a = $sintaxisOk ? $sinComentarios($avisoPhp) : '';
$pOpciones = strpos($a, "=== 'OPTIONS'");
$pSesion = strpos($a, '->validateRequest()');
$pMetodo = strpos($a, "!== 'GET'");
$pTry = strpos($a, 'try {');
$pEmpresa = strpos($a, 'RequestContext::tenantId()');
$pModelo = strpos($a, 'new cobroPoliticaModel(');
$pCatch = strpos($a, 'catch (Throwable');
$alCatch = $pCatch === false ? '' : substr($a, $pCatch);
wa_chk('avisoPagoController.php existe, tiene sintaxis valida y manda sus cabeceras: CORS, JSON y Cache-Control no-store (el estado cambia con cada pago)',
    $sintaxisOk && str_contains($a, "header('Access-Control-Allow-Origin: *')") && str_contains($a, 'application/json')
    && str_contains($a, "header('Cache-Control: no-store')"), $a === '' ? 'sin archivo o con error de sintaxis' : null);
wa_chk('...responde el preflight (OPTIONS) y sale ANTES de pedir la sesion; la sesion (401) se valida antes de mirar el metodo, la empresa o el modelo',
    $pOpciones !== false && $pSesion !== false && $pMetodo !== false && $pEmpresa !== false && $pModelo !== false
    && $pOpciones < $pSesion && $pSesion < $pMetodo && $pMetodo < $pEmpresa && $pEmpresa < $pModelo && str_contains($a, 'sendUnauthorized('), [$pOpciones, $pSesion, $pMetodo, $pEmpresa, $pModelo]);
wa_chk('...solo GET: cualquier otro metodo es 405, con su cabecera Allow, y no llega a leer nada',
    $pMetodo !== false && str_contains($a, 'http_response_code(405)') && str_contains($a, "header('Allow: GET, OPTIONS')")
    && strpos($a, 'http_response_code(405)') < ($pEmpresa === false ? 0 : $pEmpresa));
preg_match_all('/\$_SERVER\[\s*[\'"](\w+)[\'"]\s*\]/', $a, $coincidencias);
wa_chk('...la empresa sale SOLO de la sesion (RequestContext::tenantId()): no lee $_GET, $_POST, $_REQUEST, el cuerpo ni cabeceras propias, y de $_SERVER solo el metodo',
    $a !== '' && !preg_match('/\$_(GET|POST|REQUEST|COOKIE|FILES)\b|jsonInput|php:\/\/input|getallheaders|HTTP_X_/i', $a)
    && array_values(array_unique($coincidencias[1])) === ['REQUEST_METHOD'], $coincidencias[1]);
wa_chk('...no maneja montos ni la fecha en que bloquearia: ni "monto" ni "bloquearia_desde" aparecen en su codigo',
    $a !== '' && stripos($a, 'monto') === false && stripos($a, 'bloquearia_desde') === false);
wa_chk('...(RF5) todo Throwable (la master caida, la 027 sin aplicar) se registra en el error_log y responde 200 con "nada que mostrar", sin codigo de error ni error PHP a la vista',
    $pTry !== false && $pCatch !== false && $pMetodo < $pTry && $pTry < $pEmpresa && $pModelo < $pCatch
    && str_contains($alCatch, "error_log('[aviso-pago]") && str_contains($alCatch, 'CobroPolitica::sinAviso(')
    && str_contains($alCatch, "'status' => true") && !str_contains($alCatch, 'http_response_code('), $alCatch);
wa_chk("...el ambiente es el de la peticion, de la misma fuente que emitir() (AmbienteResolver::active() ?? 'certecf'), y la respuesta sale de avisoDeEmpresa() dentro del sobre {status, data}",
    str_contains($a, "AmbienteResolver::active() ?? 'certecf'") && str_contains($a, '->avisoDeEmpresa(') && str_contains($a, "'status' => true, 'data' =>"));
$router = $leer('src/Router.php');
wa_chk("Router.php: el case 'aviso-pago' incluye avisoPagoController.php",
    preg_match("~case 'aviso-pago':(?:(?!case ').)*?require_once 'src/Controllers/avisoPagoController\\.php';~s", $router) === 1);
$configPermisos = (static fn() => require $raiz . '/config/permissions.php')();
wa_chk("config/permissions.php: 'aviso-pago' es 'authenticated' (con PERMISSIONS_ENFORCE una ruta sin mapa se niega, y el banner es de cualquier usuario de la app)",
    ($configPermisos['routes']['aviso-pago'] ?? null) === 'authenticated');
$configEdiciones = (static fn() => require $raiz . '/config/editions.php')();
wa_chk("config/editions.php no lista 'aviso-pago': una empresa Express no recibe el banner (lo que no esta en la lista se deniega)",
    ($configEdiciones['rutas'] ?? []) !== [] && !in_array('aviso-pago', array_column($configEdiciones['rutas'], 'route'), true));
wa_chk('docs/modules/cobros.md documenta GET /api/aviso-pago (lo que ve la empresa, sin montos, y que sin la 027 no muestra nada)',
    str_contains($doc, 'GET /api/aviso-pago') && str_contains($doc, '`mostrar`') && str_contains($doc, 'Cache-Control'));

// ===========================================================================
// Parte 3 — cobroPoliticaModel: lo general, la excepcion de cada empresa y su estado de pago (SQLite en memoria)
// ===========================================================================
echo "\n== Parte 3: lo que el modelo de ajustes reusa de cobroModel ==\n";
require_once __DIR__ . '/../src/Models/cobroModel.php';
foreach (['ORIGEN_TENANTS', 'ABIERTO'] as $constante) {
    wa_chk("cobroModel::{$constante} es publica: el modelo de ajustes la reusa para que \"cliente\" y \"cobro abierto\" signifiquen lo mismo en todas partes",
        (new ReflectionClassConstant('cobroModel', $constante))->isPublic());
}
$reflejoCabeza = new ReflectionMethod('cobroModel', 'cabezaDeGrupo');
$reflejoRechazo = new ReflectionMethod('cobroModel', 'errMiembroDeGrupo');
wa_chk('cobroModel::cabezaDeGrupo es publica y errMiembroDeGrupo es publica y estatica: una hermana de un grupo se rechaza igual en los dos modelos',
    $reflejoCabeza->isPublic() && $reflejoRechazo->isPublic() && $reflejoRechazo->isStatic());

if (!extension_loaded('pdo_sqlite')) {
    echo "\n(SALTADA: la Parte 3 — pdo_sqlite no esta activo; corre con -d extension=pdo_sqlite)\n";
    wa_fin();
}
require_once __DIR__ . '/../src/Models/cobroPoliticaModel.php';

/** Un PDO que cuenta las sentencias que se le piden (para comprobar que unidades() no hace una consulta por empresa). */
final class PdoContador extends PDO
{
    public int $sentencias = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->sentencias++;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->sentencias++;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->sentencias++;
        return parent::exec($statement);
    }
}

/** ¿Es un ['success', ...]? */
$exito = static fn(mixed $r): bool => is_array($r) && ($r[0] ?? '') === 'success';
/** ¿Es un ['error', texto llano, http, codigo?] con ese http (y ese codigo si se pide)? */
$falla = static fn(mixed $r, int $http, ?string $codigo = null): bool => is_array($r) && ($r[0] ?? '') === 'error'
    && ($r[2] ?? 0) === $http && ($codigo === null || ($r[3] ?? null) === $codigo) && is_string($r[1] ?? null) && $r[1] !== '';
$ahora = '2026-12-14 23:59:59';
$reloj = function () use (&$ahora): string {
    return $ahora;
};
$pdo = cobros_politica_base();
cobros_politica_sembrar($pdo);
$cobros = new cobroModel($pdo, $reloj, cobroModel::AMBITO_TENANTS);
$m = new cobroPoliticaModel($pdo, $reloj);
$filas = static fn(string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$cuenta = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$nuevo = static fn(int $cliente, string $periodo, string $vence): array
    => ['client_id' => $cliente, 'periodo' => $periodo, 'fecha' => $vence, 'monto_c' => 500000, 'descripcion' => null];
$pago = static fn(int $monto): array
    => ['monto_c' => $monto, 'fecha_pago' => '2026-12-14', 'metodo' => 'efectivo', 'observaciones' => null, 'clave' => null];
/** Una excepcion con sus cinco claves (lo que no se pide, en null). */
$cinco = static fn(array $c = []): array => array_replace(['avisar' => null, 'bloquear' => null, 'dias_gracia' => null, 'prorroga_hasta' => null, 'motivo' => null], $c);
$fx = []; // las respuestas reales que --fixtures vuelca al final (la prueba de contrato de la web las lee)

echo "\n== Parte 3: hoy() y lo general ==\n";
wa_chk('hoy(): la fecha de RD del reloj, aunque sean las 23:59:59', $m->hoy() === '2026-12-14', $m->hoy());
$defecto = CobroPolitica::GENERAL_POR_DEFECTO;
wa_chk('general() sin la fila 1 devuelve los valores por defecto, con tipos reales', $m->general() === $defecto, $m->general());
$r = $m->guardarGeneral(['aviso_activo' => true, 'aviso_dias_antes' => 3, 'otra_clave' => 'x'], 7);
wa_chk('guardarGeneral con lo mismo que ya vale (y una clave que no existe): cambio false, y no crea la fila',
    $exito($r) && $r[1] === ['anterior' => $defecto, 'general' => $defecto, 'cambio' => false] && $cuenta('SELECT COUNT(*) FROM cobro_politica') === 0, $r);
$ajustado = array_replace($defecto, ['aviso_dias_antes' => 5, 'aviso_texto' => 'X']);
$r = $m->guardarGeneral(['aviso_dias_antes' => 5, 'aviso_texto' => 'X'], 7);
wa_chk('guardarGeneral(5 dias y texto X) sin fila previa: crea la fila, cambio true, anterior con 3 y sin texto, general con 5 y X',
    $exito($r) && $r[1] === ['anterior' => $defecto, 'general' => $ajustado, 'cambio' => true], $r);
$f = $filas('SELECT id, user_id, updated_at FROM cobro_politica');
wa_chk('...queda una sola fila (id 1) con quien la cambio y cuando, a la hora del reloj',
    count($f) === 1 && (int) $f[0]['id'] === 1 && (int) $f[0]['user_id'] === 7 && $f[0]['updated_at'] === '2026-12-14 23:59:59', $f);
wa_chk('general() lee lo guardado con tipos reales', $m->general() === $ajustado, $m->general());
$r = $m->guardarGeneral(['aviso_dias_antes' => 5, 'aviso_texto' => 'X'], 8);
wa_chk('repetir lo mismo: cambio false, y no escribe (sigue figurando el 7)',
    $exito($r) && $r[1]['cambio'] === false && $r[1]['anterior'] === $ajustado && (int) $filas('SELECT user_id FROM cobro_politica')[0]['user_id'] === 7, $r);
$r = $m->guardarGeneral(['aviso_activo' => false], 8);
wa_chk('cambiar una sola clave con la fila ya hecha: cambio true, no pisa las otras (siguen 5 y X) y ahora figura el 8',
    $exito($r) && $r[1]['cambio'] === true && $r[1]['anterior'] === $ajustado && $r[1]['general'] === array_replace($ajustado, ['aviso_activo' => false])
    && (int) $filas('SELECT user_id FROM cobro_politica')[0]['user_id'] === 8, $r);
$largo = str_repeat('ñ', 500);
$r = $m->guardarGeneral(['aviso_activo' => true, 'aviso_dias_antes' => 30, 'aviso_texto' => $largo], 7);
wa_chk('30 dias y un texto de 500 ñ se guardan y se leen tal cual', $exito($r) && $m->general()['aviso_dias_antes'] === 30 && $m->general()['aviso_texto'] === $largo, $r[0]);
$r = $m->guardarGeneral(['aviso_dias_antes' => 99], 7);
wa_chk('un valor fuera de rango que se cuele (99 dias) lo rechaza la base: 500 con texto llano, nada cambia y no queda una transaccion abierta',
    $falla($r, 500) && !preg_match('/SQLSTATE|constraint|cobro_politica/i', (string) $r[1]) && $m->general()['aviso_dias_antes'] === 30 && $pdo->inTransaction() === false, $r);
$r = $m->guardarGeneral(['aviso_dias_antes' => 3, 'aviso_texto' => null], 7);
wa_chk('texto null y 3 dias: vuelve lo de fabrica (el texto por defecto)', $exito($r) && $m->general() === $defecto, $m->general());
$bloqueoNuevo = array_replace($defecto, ['bloqueo_activo' => true, 'bloqueo_dias_gracia' => 3, 'bloqueo_texto' => 'Paga ya: vencio el {vence}']);
$r = $m->guardarGeneral(['bloqueo_activo' => true, 'bloqueo_dias_gracia' => 3, 'bloqueo_texto' => 'Paga ya: vencio el {vence}'], 7);
wa_chk('guardarGeneral con los campos del bloqueo: cambio true, el anterior con el bloqueo apagado y 5 de gracia, lo general con lo nuevo (la bitacora lleva los seis campos en old_values y new_values)',
    $exito($r) && $r[1] === ['anterior' => $defecto, 'general' => $bloqueoNuevo, 'cambio' => true] && array_keys($r[1]['general']) === array_keys($defecto), $r);
wa_chk('...y general() lo lee con tipos reales: bloqueo_activo booleano, la gracia entera y el texto', $m->general() === $bloqueoNuevo, $m->general());
$r = $m->guardarGeneral(['bloqueo_activo' => true, 'bloqueo_dias_gracia' => 3, 'bloqueo_texto' => 'Paga ya: vencio el {vence}'], 8);
wa_chk('repetir lo del bloqueo: cambio false, y no escribe (sigue figurando el 7)',
    $exito($r) && $r[1]['cambio'] === false && (int) $filas('SELECT user_id FROM cobro_politica')[0]['user_id'] === 7, $r);
$r = $m->guardarGeneral(['bloqueo_dias_gracia' => 0], 8);
wa_chk('una gracia de 0 se guarda como 0 (no vuelve a 5) y no pisa el resto del bloqueo',
    $exito($r) && $r[1]['cambio'] === true && $m->general() === array_replace($bloqueoNuevo, ['bloqueo_dias_gracia' => 0]), $m->general());
$r = $m->guardarGeneral(['bloqueo_dias_gracia' => 61], 7);
wa_chk('una gracia fuera de rango que se cuele (61) la rechaza la base: 500 con texto llano, nada cambia y no queda una transaccion abierta',
    $falla($r, 500) && !preg_match('/SQLSTATE|constraint|cobro_politica/i', (string) $r[1]) && $m->general()['bloqueo_dias_gracia'] === 0 && $pdo->inTransaction() === false, $r);
$r = $m->guardarGeneral(['bloqueo_activo' => false, 'bloqueo_dias_gracia' => 5, 'bloqueo_texto' => null], 7);
wa_chk('apagar el bloqueo, 5 de gracia y sin texto propio: vuelve lo de fabrica', $exito($r) && $m->general() === $defecto, $m->general());

echo "\n== Parte 3: la excepcion de una empresa ==\n";
wa_chk('excepcion(): null si la empresa no tiene fila', $m->excepcion(1) === null);
$r = $m->guardarExcepcion(1, $cinco(['avisar' => false, 'motivo' => 'x']), 7);
wa_chk('guardarExcepcion crea la fila: cambio true, sin anterior, y la excepcion con tipos reales',
    $exito($r) && $r[1] === ['client_id' => 1, 'anterior' => null, 'excepcion' => $cinco(['avisar' => false, 'motivo' => 'x']), 'cambio' => true], $r);
$f = $filas('SELECT user_id, created_at, updated_at FROM cobro_politica_empresa WHERE client_id = 1');
wa_chk('...con quien la puso y cuando (created_at del reloj; updated_at vacio hasta que se cambie)',
    count($f) === 1 && (int) $f[0]['user_id'] === 7 && $f[0]['created_at'] === '2026-12-14 23:59:59' && $f[0]['updated_at'] === null, $f);
wa_chk('excepcion(1) la lee igual', $m->excepcion(1) === $cinco(['avisar' => false, 'motivo' => 'x']), $m->excepcion(1));
$r = $m->guardarExcepcion(1, $cinco(['avisar' => false, 'motivo' => 'x']), 8);
wa_chk('repetir la misma: cambio false, y no escribe (sigue figurando el 7)',
    $exito($r) && $r[1]['cambio'] === false && (int) $filas('SELECT user_id FROM cobro_politica_empresa WHERE client_id = 1')[0]['user_id'] === 7, $r);
$completa = $cinco(['avisar' => true, 'bloquear' => true, 'dias_gracia' => 0, 'prorroga_hasta' => '2026-12-23', 'motivo' => 'Paga tarde']);
$r = $m->guardarExcepcion(1, $completa, 8);
wa_chk('cambiarla REEMPLAZA las cinco claves (la gracia 0 es 0, no "lo general")',
    $exito($r) && $r[1]['cambio'] === true && $r[1]['anterior'] === $cinco(['avisar' => false, 'motivo' => 'x']) && $r[1]['excepcion'] === $completa, $r);
$f = $filas('SELECT user_id, updated_at FROM cobro_politica_empresa WHERE client_id = 1');
wa_chk('...y figura quien la cambio y cuando', (int) $f[0]['user_id'] === 8 && $f[0]['updated_at'] === '2026-12-14 23:59:59', $f);
$r = $m->guardarExcepcion(1, $cinco(), 7);
wa_chk('las cinco claves en null BORRAN la fila: excepcion null, cambio true y el anterior trae lo que habia',
    $exito($r) && $r[1] === ['client_id' => 1, 'anterior' => $completa, 'excepcion' => null, 'cambio' => true]
    && $m->excepcion(1) === null && $cuenta('SELECT COUNT(*) FROM cobro_politica_empresa') === 0, $r);
$r = $m->guardarExcepcion(1, $cinco(), 7);
wa_chk('borrar una excepcion que no existe: cambio false', $exito($r) && $r[1] === ['client_id' => 1, 'anterior' => null, 'excepcion' => null, 'cambio' => false], $r);
$r = $m->guardarExcepcion(4, $cinco(['avisar' => false]), 7);
wa_chk('una hermana de un grupo (la 4, del grupo de la 3): 409 MIEMBRO_DE_GRUPO con la cabeza, y no deja fila',
    $falla($r, 409, 'MIEMBRO_DE_GRUPO') && ($r[4]['cabeza_id'] ?? null) === 3 && $cuenta('SELECT COUNT(*) FROM cobro_politica_empresa') === 0, $r);
wa_chk('una empresa que no existe: 404', $falla($m->guardarExcepcion(999, $cinco(['avisar' => false]), 7), 404));
$r = $m->guardarExcepcion(1, $cinco(['dias_gracia' => 99]), 7);
wa_chk('una gracia fuera de rango que se cuele (99) la rechaza la base: 500 con texto llano, sin fila y sin transaccion abierta',
    $falla($r, 500) && !preg_match('/SQLSTATE|constraint|cobro_politica/i', (string) $r[1]) && $m->excepcion(1) === null && $pdo->inTransaction() === false, $r);

echo "\n== Parte 3: unidades() y el cobro abierto mas antiguo (RF2) ==\n";
/** El cobro que devuelve cobroModel::crear (o id 0 si no se pudo, para que el chequeo de abajo lo diga). */
$cobro = static fn(array $r): array => ($r[0] ?? '') === 'success' ? $r[1] : ['id' => 0];
$A = $cobro($cobros->crear($nuevo(1, '2026-10', '2026-10-15'), 7));
$cobros->cancelar($A['id'], 'Ya no aplica', 7);
$B = $cobro($cobros->crear($nuevo(1, '2026-11', '2026-11-15'), 7));
$cobros->registrarPago($B['id'], $pago(500000), 7);
$C = $cobro($cobros->crear($nuevo(1, '2026-12', '2026-12-15'), 7));
$D = $cobro($cobros->crear($nuevo(1, '2027-01', '2027-01-15'), 7));
$E = $cobro($cobros->crear($nuevo(3, '2026-12', '2026-12-10'), 7));
$F = $cobro($cobros->crear($nuevo(5, '2026-11', '2026-11-20'), 7));
$G = $cobro($cobros->crear($nuevo(6, '2026-11', '2026-11-20'), 7));
wa_chk('se crean los 7 cobros de prueba (la 1: cancelado, pagado, abierto y uno futuro; la 3, la 5 y la 6 uno vencido)',
    min($A['id'], $B['id'], $C['id'], $D['id'], $E['id'], $F['id'], $G['id']) > 0, [$A['id'], $B['id'], $C['id'], $D['id'], $E['id'], $F['id'], $G['id']]);
$u = $m->unidades();
$porId = $u === null ? [] : array_column($u, null, 'id');
wa_chk('unidades(): las unidades APP que son clientes (1, 2 y 3). No salen la hermana (4), la de integracion (5) ni la excluida (6)',
    $u !== null && count($u) === 3 && isset($porId[1], $porId[2], $porId[3]), array_column($u ?? [], 'id'));
wa_chk('unidades(): por nombre (Dos, Tres, Uno), cada una con su ambiente, y las claves que lee la pantalla',
    $u !== null && array_column($u, 'id') === [2, 3, 1] && array_keys($u[0]) === ['id', 'nombre', 'ambiente', 'activo', 'vence', 'excepcion']
    && $porId[2]['ambiente'] === 'testecf' && $porId[1]['ambiente'] === 'ecf' && $porId[1]['nombre'] === 'Empresa Uno' && $porId[1]['activo'] === true, $u);
wa_chk('(RF2) la 1 con un cobro cancelado, uno pagado, uno abierto y uno futuro: vence el abierto mas antiguo, 2026-12-15',
    ($porId[1]['vence'] ?? null) === '2026-12-15', $porId[1] ?? null);
$cobros->registrarPago($C['id'], $pago(50000), 7);
$u = $m->unidades();
wa_chk('(RF2) un abono de 500.00 sobre ese cobro no lo cierra: un abono no desbloquea, sigue venciendo el 2026-12-15',
    ($u !== null ? array_column($u, null, 'id')[1]['vence'] ?? null : null) === '2026-12-15', $u);
$porId = array_column($m->unidades() ?? [], null, 'id');
wa_chk('(RF2) la 2 sin cobros no vence (null) y la 3 vence el 2026-12-10',
    isset($porId[2]) && array_key_exists('vence', $porId[2]) && $porId[2]['vence'] === null && ($porId[3]['vence'] ?? null) === '2026-12-10', $porId);
$pdo->exec('UPDATE tenants SET activo = 0 WHERE id = 2');
$u = $m->unidades();
wa_chk('una unidad inactiva sale al final y con activo false',
    $u !== null && array_column($u, 'id') === [3, 1, 2] && $u[2]['activo'] === false, $u);
$pdo->exec('UPDATE tenants SET activo = 1 WHERE id = 2');
$pdo->exec("UPDATE tenants SET ambiente = 'PROD' WHERE id = 1");
$pdo->exec("UPDATE tenants SET ambiente = 'cert' WHERE id = 3");
$porId = array_column($m->unidades() ?? [], null, 'id');
wa_chk('(M1) unidades() trae el ambiente NORMALIZADO como lo normaliza el candado (AmbienteResolver::normalize): "PROD" es ecf y "cert" es certecf; el testecf de la 2 sigue igual',
    ($porId[1]['ambiente'] ?? '') === 'ecf' && ($porId[3]['ambiente'] ?? '') === 'certecf' && ($porId[2]['ambiente'] ?? '') === 'testecf', array_column($porId, 'ambiente', 'id'));
$pdo->exec("UPDATE tenants SET ambiente = 'ecf' WHERE id IN (1, 3)");
$contador = new PdoContador('sqlite::memory:');
cobros_politica_base($contador);
cobros_politica_sembrar($contador);
$deContador = new cobroPoliticaModel($contador, $reloj);
$medir = static function () use ($contador, $deContador): int {
    $antes = $contador->sentencias;
    $deContador->unidades();
    return $contador->sentencias - $antes;
};
$pocas = $medir();
for ($i = 100; $i < 112; $i++) {
    $contador->exec("INSERT INTO tenants (id, nombre, rnc, tipo, grupo_id, ambiente, activo) VALUES ({$i}, 'Extra {$i}', '1050{$i}', 'app', NULL, 'ecf', 1)");
}
$muchas = $medir();
wa_chk('unidades() pide las mismas sentencias con 3 empresas que con 15: una consulta para todas, no una por empresa',
    $pocas === $muchas && count($deContador->unidades() ?? []) === 15, [$pocas, $muchas]);

echo "\n== Parte 3: estadoDeEmpresa() (RF3) ==\n";
$e = $m->estadoDeEmpresa(1, 'ecf');
wa_chk('la 1: por vencer (vence el 15, hoy es el 14), con lo general como efectivo (el bloqueo apagado) y el general que se uso',
    $e !== null && array_keys($e) === ['estado', 'efectivo', 'general']
    && $trae($e['estado'], ['nivel' => 'por_vencer', 'vence' => '2026-12-15', 'dias_para_vencer' => 1, 'dias_atraso' => 0, 'bloqueada' => false])
    && $e['efectivo'] === ['aplica_aviso' => true, 'dias_antes' => 3, 'bloquea' => false, 'gracia' => 5, 'prorroga_hasta' => null] && $e['general'] === $m->general(), $e);
$e = $m->estadoDeEmpresa(4, 'ecf');
wa_chk('(RF3) la 4, hermana del grupo de la 3, ve el cobro de su CABEZA: vencido hace 4 dias (el cobro vencio el 10)',
    $e !== null && $trae($e['estado'], ['nivel' => 'vencido', 'vence' => '2026-12-10', 'dias_atraso' => 4]), $e);
$r = $cobros->marcarPago(4, false, 'Solo certifico', 7);
$e4 = $m->estadoDeEmpresa(4, 'ecf');
$e3 = $m->estadoDeEmpresa(3, 'ecf');
wa_chk('(RF3) la 4 marcada "No paga" (y la 3 sigue pagando): no ve nada, al dia y sin vencimiento; la 3, que paga, sigue vencida',
    $exito($r) && $e4 !== null && $e3 !== null && $trae($e4['estado'], ['nivel' => 'al_dia', 'vence' => null, 'dias_atraso' => 0, 'bloqueada' => false])
    && $trae($e3['estado'], ['nivel' => 'vencido', 'vence' => '2026-12-10']), [$e4, $e3]);
foreach ([5 => 'una de integracion', 6 => 'una excluida ("No es un cliente")'] as $id => $quien) {
    $e = $m->estadoDeEmpresa($id, 'ecf');
    wa_chk("(RF3) {$quien}, aunque tenga un cobro vencido, no ve nada: al dia y sin vencimiento",
        $e !== null && $trae($e['estado'], ['nivel' => 'al_dia', 'vence' => null, 'dias_atraso' => 0, 'bloqueada' => false]), $e);
}
$e = $m->estadoDeEmpresa(2, 'testecf');
wa_chk('una app sin cobros (la 2): al dia', $e !== null && $trae($e['estado'], ['nivel' => 'al_dia', 'vence' => null]), $e);
wa_chk('(RF3) una empresa que no existe: null (sin datos)', $m->estadoDeEmpresa(999, 'ecf') === null);

$r = $m->guardarExcepcion(3, $cinco(['avisar' => false, 'bloquear' => true, 'dias_gracia' => 0, 'motivo' => 'Prueba']), 7);
$e = $m->estadoDeEmpresa(3, 'ecf');
wa_chk('la excepcion de la cabeza manda (sin avisos, bloquea, gracia 0): vencida hace 4 dias en ecf esta bloqueada desde el 11',
    $exito($r) && $e !== null && $trae($e['efectivo'], ['aplica_aviso' => false, 'bloquea' => true, 'gracia' => 0])
    && $trae($e['estado'], ['nivel' => 'bloqueada', 'bloqueada' => true, 'bloqueo_desde' => '2026-12-11']), $e);
$e = $m->estadoDeEmpresa(3, 'testecf');
wa_chk('...y el MISMO caso en testecf no se bloquea: el ambiente que cuenta es el que llega, no el de la fila',
    $e !== null && $trae($e['estado'], ['nivel' => 'vencido', 'bloqueada' => false, 'bloqueo_desde' => null, 'bloquearia_desde' => '2026-12-11']), $e);
$cobros->marcarPago(4, true, null, 7);
$e = $m->estadoDeEmpresa(4, 'ecf');
wa_chk('una hermana que paga usa la excepcion de su cabeza (la 3), no la suya: bloqueada', $e !== null && $trae($e['estado'], ['nivel' => 'bloqueada', 'vence' => '2026-12-10']), $e);
$m->guardarExcepcion(3, $cinco(['bloquear' => true, 'dias_gracia' => 0, 'prorroga_hasta' => '2026-12-14', 'motivo' => 'Prorroga']), 7);
$e = $m->estadoDeEmpresa(3, 'ecf');
wa_chk('con una prorroga hasta hoy (inclusive) no esta bloqueada y dice desde cuando: el 15',
    $e !== null && $trae($e['estado'], ['nivel' => 'vencido', 'bloqueada' => false, 'bloqueo_desde' => '2026-12-15']), $e);
$m->guardarExcepcion(3, $cinco(['bloquear' => true, 'dias_gracia' => 0, 'prorroga_hasta' => '2026-12-13', 'motivo' => 'Prorroga']), 7);
$e = $m->estadoDeEmpresa(3, 'ecf');
wa_chk('con una prorroga que ya paso (ayer) esta bloqueada', $e !== null && $trae($e['estado'], ['nivel' => 'bloqueada', 'bloqueada' => true]), $e);
$m->guardarExcepcion(3, $cinco(), 7);

echo "\n== Parte 3: vista() ==\n";
$r = $m->guardarExcepcion(1, $cinco(['avisar' => false, 'motivo' => 'Prefiere llamada']), 7);
$fx['politica-excepcion'] = ['client_id' => 1, 'excepcion' => CobroPolitica::excepcionParaApi($exito($r) ? $r[1]['excepcion'] : null)];
$v = $m->vista();
$fx['politica'] = $v;
$empresas = $v === null ? [] : array_column($v['empresas'], null, 'id');
wa_chk('vista(): hoy, lo general con el texto que se usara (el de fabrica), y una fila por unidad en el orden de unidades()',
    $v !== null && array_keys($v) === ['hoy', 'general', 'empresas'] && $v['hoy'] === '2026-12-14'
    && $v['general'] === ['aviso_activo' => true, 'aviso_dias_antes' => 3, 'aviso_texto' => null, 'texto_aviso_efectivo' => 'Tu suscripción {cuando}. {bloqueo}',
        'bloqueo_activo' => false, 'bloqueo_dias_gracia' => 5, 'bloqueo_texto' => null, 'texto_bloqueo_efectivo' => CobroPolitica::TEXTO_BLOQUEO]
    && array_column($v['empresas'], 'id') === [2, 3, 1], $v);
wa_chk('vista(): cada fila trae las claves que lee la pantalla, en orden: el estado, lo que bloquearia, lo efectivo y la excepcion (y ningun monto)',
    $v !== null && array_keys($v['empresas'][0]) === ['id', 'nombre', 'ambiente', 'activo', 'vence', 'nivel', 'dias_para_vencer', 'dias_atraso',
        'bloquearia_desde', 'bloqueo_desde', 'bloqueada', 'efectivo', 'excepcion'], $v['empresas'][0] ?? null);
wa_chk('vista(): la 1 por vencer con su excepcion (sin avisos), la 2 al dia con SU ambiente (testecf), la 3 vencida hace 4 dias',
    $trae($empresas[1] ?? [], ['nivel' => 'por_vencer', 'dias_para_vencer' => 1, 'dias_atraso' => 0, 'vence' => '2026-12-15',
        'excepcion' => ['avisar' => false, 'bloquear' => null, 'dias_gracia' => null, 'prorroga_hasta' => null, 'motivo' => 'Prefiere llamada']])
    && $trae($empresas[2] ?? [], ['nivel' => 'al_dia', 'ambiente' => 'testecf', 'vence' => null, 'excepcion' => null])
    && $trae($empresas[3] ?? [], ['nivel' => 'vencido', 'dias_para_vencer' => null, 'dias_atraso' => 4, 'vence' => '2026-12-10']), $empresas);
$r = $m->guardarGeneral(['aviso_texto' => 'Paga ya'], 7);
$fx['politica-general'] = CobroPolitica::generalParaApi($exito($r) ? $r[1]['general'] : []);
wa_chk('vista(): con un texto propio, ese es el efectivo', ($m->vista()['general']['texto_aviso_efectivo'] ?? null) === 'Paga ya');
$m->guardarGeneral(['aviso_texto' => null, 'bloqueo_activo' => true, 'bloqueo_dias_gracia' => 0], 7);
$cobros->crear($nuevo(2, '2026-11', '2026-11-20'), 7);
$empresas = array_column($m->vista()['empresas'] ?? [], null, 'id');
wa_chk('vista(): con el bloqueo general encendido y sin gracia, cada empresa cuenta en SU ambiente: la 3 (ecf, vencida) sale bloqueada y la 2 (testecf, tambien vencida) solo vencida',
    ($empresas[3]['nivel'] ?? '') === 'bloqueada' && ($empresas[2]['nivel'] ?? '') === 'vencido' && ($empresas[1]['nivel'] ?? '') === 'por_vencer', array_column($empresas, 'nivel', 'id'));
$m->guardarGeneral(['bloqueo_activo' => false, 'bloqueo_dias_gracia' => 5], 7);
wa_chk('...y con el bloqueo apagado otra vez, lo general vuelve a ser el de fabrica', $m->general() === $defecto, $m->general());

echo "\n== Parte 3: vista() con el bloqueo y la simulacion (RF6) ==\n";
$ahora = '2026-12-21 10:00:00';
/** La fila de una empresa en la vista (con la simulacion si se pasa), por su id. */
$fila = static fn(?array $v, int $id): array => array_column($v['empresas'] ?? [], null, 'id')[$id] ?? [];
$simula = static fn(?bool $activo, ?int $gracia): array => ['bloqueo_activo' => $activo, 'bloqueo_dias_gracia' => $gracia];
$v0 = $m->vista();
$e1 = $fila($v0, 1);
wa_chk('el 21, sin simulacion y con el bloqueo general apagado: la 1 (vence el 15) no esta bloqueada, esta vencida hace 6 dias y dice que bloquearia desde el 21; bloqueo_desde es null (no esta habilitado)',
    $trae($e1, ['nivel' => 'vencido', 'dias_atraso' => 6, 'bloqueada' => false, 'bloquearia_desde' => '2026-12-21', 'bloqueo_desde' => null])
    && $e1['efectivo'] === ['aplica_aviso' => false, 'dias_antes' => 3, 'bloquea' => false, 'gracia' => 5, 'prorroga_hasta' => null], $e1);
$v1 = $m->vista($simula(true, 5));
$e1 = $fila($v1, 1);
wa_chk('con la simulacion {bloqueo_activo: true, gracia 5}: la 1 sale bloqueada el 21 (el borde: atraso 6 > gracia 5), con bloqueo_desde y su efectivo; y lo general de la respuesta sigue siendo lo guardado',
    $trae($e1, ['nivel' => 'bloqueada', 'bloqueada' => true, 'bloqueo_desde' => '2026-12-21', 'bloquearia_desde' => '2026-12-21']) && ($e1['efectivo']['bloquea'] ?? null) === true
    && ($v1['general']['bloqueo_activo'] ?? null) === false && ($v1['general']['bloqueo_dias_gracia'] ?? null) === 5, $e1);
$fx['politica-simulacion'] = $v1;
$e1 = $fila($m->vista($simula(true, 6)), 1);
wa_chk('...con una gracia de 6 la misma empresa NO esta bloqueada el 21 (atraso 6 no pasa de 6) y bloquearia desde el 22',
    $trae($e1, ['nivel' => 'vencido', 'bloqueada' => false, 'bloqueo_desde' => '2026-12-22', 'bloquearia_desde' => '2026-12-22']), $e1);
$e2 = $fila($v1, 2);
wa_chk('la 2, que esta en testecf y vencida desde el 20 de noviembre, nunca sale bloqueada aunque se simule el bloqueo; bloquearia_desde si se calcula (el 26 de noviembre) y bloqueo_desde es null',
    $trae($e2, ['ambiente' => 'testecf', 'nivel' => 'vencido', 'bloqueada' => false, 'bloqueo_desde' => null, 'bloquearia_desde' => '2026-11-26']), $e2);
$e3 = $fila($v1, 3);
wa_chk('la 3 (ecf, vencida desde el 10) sale bloqueada con la simulacion: bloqueo_desde el 16', $trae($e3, ['nivel' => 'bloqueada', 'bloqueada' => true, 'bloqueo_desde' => '2026-12-16']), $e3);
wa_chk('la simulacion con las dos claves en null es la vista normal', $m->vista($simula(null, null)) === $v0);
wa_chk('la simulacion de solo la gracia (bloqueo_activo en null) usa lo que esta guardado: con el bloqueo apagado nadie se bloquea aunque la gracia sea 0',
    ($fila($m->vista($simula(null, 0)), 3)['bloqueada'] ?? null) === false);
wa_chk('...y la de solo bloqueo_activo usa la gracia guardada (5): la 1 sale bloqueada y la 3 tambien',
    ($fila($m->vista($simula(true, null)), 1)['bloqueada'] ?? null) === true && ($fila($m->vista($simula(true, null)), 3)['bloqueada'] ?? null) === true);
$m->guardarGeneral(['bloqueo_activo' => true], 7);
wa_chk('con el bloqueo ya encendido en lo guardado, la simulacion {bloqueo_activo: false} lo apaga solo en la vista: nadie sale bloqueada, y lo general de la respuesta sigue diciendo true',
    ($fila($m->vista(), 3)['bloqueada'] ?? null) === true && ($fila($m->vista($simula(false, null)), 3)['bloqueada'] ?? null) === false
    && ($m->vista($simula(false, null))['general']['bloqueo_activo'] ?? null) === true);
$m->guardarGeneral(['bloqueo_activo' => false], 7);
$m->guardarExcepcion(1, $cinco(['bloquear' => true, 'dias_gracia' => 0, 'motivo' => 'A prueba']), 7);
$e1 = $fila($m->vista(), 1);
wa_chk('una excepcion bloquear = true con gracia 0 bloquea a la 1 aunque lo general este apagado (el 16 era el primer dia): bloqueada, bloqueo_desde 2026-12-16, y su efectivo lo dice',
    $trae($e1, ['nivel' => 'bloqueada', 'bloqueada' => true, 'bloqueo_desde' => '2026-12-16']) && ($e1['efectivo']['bloquea'] ?? null) === true && ($e1['efectivo']['gracia'] ?? null) === 0, $e1);
$m->guardarExcepcion(1, $cinco(['bloquear' => false, 'motivo' => 'Nunca']), 7);
wa_chk('una excepcion bloquear = false la deja libre aunque se simule el bloqueo general: la excepcion manda sobre lo general y sobre la simulacion',
    ($fila($m->vista($simula(true, 0)), 1)['bloqueada'] ?? null) === false && ($fila($m->vista($simula(true, 0)), 3)['bloqueada'] ?? null) === true);
$m->guardarExcepcion(1, $cinco(['dias_gracia' => 10, 'motivo' => 'Gracia propia']), 7);
$e1 = $fila($m->vista($simula(true, 0)), 1);
wa_chk('una excepcion con su propia gracia (10) manda sobre la gracia simulada (0): vence el 15, bloquearia desde el 26 y el 21 no esta bloqueada',
    $trae($e1, ['bloqueada' => false, 'bloquearia_desde' => '2026-12-26', 'bloqueo_desde' => '2026-12-26']) && ($e1['efectivo']['gracia'] ?? null) === 10, $e1);
$m->guardarExcepcion(1, $cinco(['prorroga_hasta' => '2026-12-23', 'motivo' => 'Prorroga']), 7);
$e1 = $fila($m->vista($simula(true, 5)), 1);
wa_chk('una prorroga hasta el 23 (inclusive) con el bloqueo simulado: el 21 no esta bloqueada y el bloqueo llega el 24',
    $trae($e1, ['bloqueada' => false, 'bloqueo_desde' => '2026-12-24', 'bloquearia_desde' => '2026-12-24']) && ($e1['efectivo']['prorroga_hasta'] ?? null) === '2026-12-23', $e1);
$ahora = '2026-12-24 08:00:00';
wa_chk('...y el 24 ya esta bloqueada', ($fila($m->vista($simula(true, 5)), 1)['bloqueada'] ?? null) === true);
$m->guardarExcepcion(1, $cinco(['avisar' => false, 'motivo' => 'Prefiere llamada']), 7);
$ahora = '2026-12-14 23:59:59';

echo "\n== Parte 3: el modelo solo escribe sus dos tablas ==\n";
$huella = static fn(): string => md5((string) json_encode([
    $filas('SELECT * FROM tenants ORDER BY id'), $filas('SELECT * FROM cobros ORDER BY id'), $filas('SELECT * FROM cobro_pagos ORDER BY id'),
    $filas('SELECT * FROM cobro_excluidos ORDER BY client_id'), $filas('SELECT * FROM cobro_sin_pago ORDER BY client_id'),
    $filas('SELECT * FROM cobro_config ORDER BY client_id'), $filas('SELECT * FROM users ORDER BY id'),
]));
$antes = $huella();
$m->guardarGeneral(['aviso_activo' => false, 'aviso_dias_antes' => 7, 'aviso_texto' => 'Otro'], 7);
$m->guardarExcepcion(3, $cinco(['avisar' => true, 'motivo' => 'x']), 7);
$m->guardarExcepcion(3, $cinco(), 7);
$m->guardarExcepcion(4, $cinco(['avisar' => true]), 7);
$m->guardarExcepcion(999, $cinco(['avisar' => true]), 7);
$m->vista();
$m->estadoDeEmpresa(3, 'ecf');
wa_chk('guardar ajustes, guardar y borrar una excepcion, un rechazo y leer no tocan tenants, users, cobros, pagos, exclusiones, marcas "no paga" ni la configuracion mensual',
    $huella() === $antes);

echo "\n== Parte 3: sin las tablas de la 027 (RF5): sin datos, nunca un error PHP ==\n";
$sinTabla = static function (string $tabla) use ($reloj): cobroPoliticaModel {
    $p = cobros_politica_base();
    cobros_politica_sembrar($p);
    $p->exec("DROP TABLE {$tabla}");
    return new cobroPoliticaModel($p, $reloj);
};
$x = $sinTabla('cobro_politica');
wa_chk('(RF5) sin cobro_politica: general(), unidades(), estadoDeEmpresa() y vista() dan null (sin datos)',
    $x->general() === null && $x->unidades() === null && $x->estadoDeEmpresa(1, 'ecf') === null && $x->vista() === null);
$r = $x->guardarGeneral(['aviso_dias_antes' => 5], 7);
wa_chk('(RF5) sin cobro_politica: guardarGeneral() da un 500 con texto llano (sin SQL ni nombres de tabla)',
    $falla($r, 500) && !preg_match('/SQLSTATE|no such table|cobro_politica/i', (string) $r[1]), $r);
$x = $sinTabla('cobro_politica_empresa');
wa_chk('(RF5) sin cobro_politica_empresa: unidades(), estadoDeEmpresa() y vista() dan null; lo general se sigue leyendo',
    $x->unidades() === null && $x->estadoDeEmpresa(1, 'ecf') === null && $x->vista() === null && $x->general() === $defecto);
$r = $x->guardarExcepcion(1, $cinco(['avisar' => false]), 7);
wa_chk('(RF5) sin cobro_politica_empresa: guardarExcepcion() da un 500 con texto llano', $falla($r, 500) && !preg_match('/SQLSTATE|no such table|cobro_politica/i', (string) $r[1]), $r);

// ===========================================================================
// Parte 4 — GET /api/aviso-pago: lo que ve la empresa, con el modelo real sobre SQLite (el controlador solo lo envuelve)
// ===========================================================================
echo "\n== Parte 4: avisoDeEmpresa(): lo que ve la empresa en el banner ==\n";
/** avisoDeEmpresa() si existe (si no, un marcador: asi la prueba falla en vez de romper el script). */
$avisoDe = static fn(cobroPoliticaModel $x, int $id, string $ambiente = 'ecf'): array
    => method_exists($x, 'avisoDeEmpresa') ? $x->avisoDeEmpresa($id, $ambiente) : ['falta' => 'avisoDeEmpresa'];
$nada = static fn(string $hoy = '2026-12-14'): array => ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => $hoy];
$ahora4 = '2026-12-14 10:00:00';
$reloj4 = function () use (&$ahora4): string {
    return $ahora4;
};
$pdo4 = cobros_politica_base();
cobros_politica_sembrar($pdo4);
$cobros4 = new cobroModel($pdo4, $reloj4, cobroModel::AMBITO_TENANTS);
$m4 = new cobroPoliticaModel($pdo4, $reloj4);

$r = $avisoDe($m4, 1);
wa_chk('una empresa sin cobros no ve nada: mostrar false, al dia y la fecha de hoy', $r === $nada(), $r);
$fx['aviso-pago-nada'] = $r;
$cobro1 = $cobro($cobros4->crear($nuevo(1, '2026-12', '2026-12-15'), 7));
$cobro3 = $cobro($cobros4->crear($nuevo(3, '2026-12', '2026-12-10'), 7));
$cobro5 = $cobro($cobros4->crear($nuevo(5, '2026-11', '2026-11-20'), 7));
$cobro6 = $cobro($cobros4->crear($nuevo(6, '2026-11', '2026-11-20'), 7));
wa_chk('se crean los cobros de prueba (la 1 vence manana, la 3 vencio el 10, y la 5 y la 6 tambien deben)', min($cobro1['id'], $cobro3['id'], $cobro5['id'], $cobro6['id']) > 0);

$porVencer = $avisoDe($m4, 1);
$fx['aviso-pago-por-vencer'] = $porVencer;
wa_chk('por vencer: la 1, con un cobro que vence manana (el bloqueo apagado): se muestra, a 1 dia, con el texto por defecto y sin bloqueo',
    $porVencer === ['mostrar' => true, 'nivel' => 'por_vencer', 'vence' => '2026-12-15', 'dias_para_vencer' => 1, 'dias_atraso' => 0,
        'bloqueo_desde' => null, 'bloqueada' => false, 'mensaje' => 'Tu suscripción vence mañana.', 'hoy' => '2026-12-14'], $porVencer);
$vencido = $avisoDe($m4, 3);
$fx['aviso-pago-vencido'] = $vencido;
wa_chk('vencido: la 3, cuyo cobro vencio el 10: vencido hace 4 dias, con su mensaje y sin bloqueo (esta apagado)',
    $vencido === ['mostrar' => true, 'nivel' => 'vencido', 'vence' => '2026-12-10', 'dias_para_vencer' => null, 'dias_atraso' => 4,
        'bloqueo_desde' => null, 'bloqueada' => false, 'mensaje' => 'Tu suscripción venció el 10 de diciembre (hace 4 días).', 'hoy' => '2026-12-14'], $vencido);
$e = $m4->estadoDeEmpresa(1, 'ecf', '2026-12-16');
wa_chk('estadoDeEmpresa() cuenta con el "hoy" que se le pasa y no con el reloj: la 1, cuyo cobro vence el 15, un 16 esta vencida hace 1 dia',
    $e !== null && ($e['estado']['nivel'] ?? '') === 'vencido' && ($e['estado']['dias_atraso'] ?? null) === 1, $e);
wa_chk('la respuesta nunca trae montos ni cuando bloquearia (el cobro es de 5,000.00 y no se ve en ningun lado)',
    ($porVencer['mostrar'] ?? null) === true && ($vencido['mostrar'] ?? null) === true
    && !preg_match('/monto|saldo|bloquearia|5000|5,000/i', (string) json_encode($porVencer) . (string) json_encode($vencido))
    && !array_key_exists('monto', $porVencer) && !array_key_exists('bloquearia_desde', $vencido));
wa_chk('(RF3) la 4, hermana del grupo de la 3, ve lo mismo que su cabeza (vencida hace 4 dias)',
    ($vencido['nivel'] ?? '') === 'vencido' && $avisoDe($m4, 4) === $vencido, $avisoDe($m4, 4));
$cobros4->marcarPago(4, false, 'Solo certifico', 7);
wa_chk('(RF3) la 4 marcada "No paga" no ve nada, y la 3, que paga, sigue viendo su vencimiento', $avisoDe($m4, 4) === $nada() && $avisoDe($m4, 3) === $vencido, [$avisoDe($m4, 4), $avisoDe($m4, 3)]);
$cobros4->marcarPago(4, true, null, 7);
wa_chk('(RF3) una empresa de integracion (5) y una unidad excluida (6), aunque tengan un cobro vencido, no ven nada',
    $avisoDe($m4, 5) === $nada() && $avisoDe($m4, 6) === $nada(), [$avisoDe($m4, 5), $avisoDe($m4, 6)]);
wa_chk('una empresa que no existe: nada que mostrar (sin datos, no un error)', $avisoDe($m4, 999) === $nada(), $avisoDe($m4, 999));

$m4->guardarGeneral(['aviso_activo' => false], 7);
wa_chk('con el aviso apagado para todos no se muestra nada, ni por vencer ni vencido', $avisoDe($m4, 1) === $nada() && $avisoDe($m4, 3) === $nada());
$m4->guardarExcepcion(3, $cinco(['avisar' => true, 'motivo' => 'Quiere el aviso']), 7);
wa_chk('...y la excepcion de la unidad (avisar) lo enciende solo para ella: la 3 y su hermana la ven, la 1 no',
    ($avisoDe($m4, 3)['nivel'] ?? '') === 'vencido' && ($avisoDe($m4, 4)['nivel'] ?? '') === 'vencido' && $avisoDe($m4, 1) === $nada());
$m4->guardarExcepcion(3, $cinco(), 7);
$m4->guardarGeneral(['aviso_activo' => true], 7);
$m4->guardarExcepcion(1, $cinco(['avisar' => false, 'motivo' => 'Prefiere llamada']), 7);
wa_chk('con el aviso encendido, la excepcion "no avisar" de una empresa la deja sin banner aunque su cobro este por vencer', $avisoDe($m4, 1) === $nada());
$m4->guardarExcepcion(1, $cinco(), 7);

$m4->guardarGeneral(['aviso_dias_antes' => 1], 7);
$cobros4->crear($nuevo(2, '2026-12', '2026-12-17'), 7);
wa_chk('el borde de los dias antes: con 1 dia de aviso, un cobro que vence en 3 dias no se muestra y el que vence manana si',
    $avisoDe($m4, 2, 'testecf') === $nada() && ($avisoDe($m4, 1)['nivel'] ?? '') === 'por_vencer');
$m4->guardarGeneral(['aviso_dias_antes' => 3], 7);
wa_chk('...y con 3 dias de aviso (lo de fabrica) el de la 2, que vence en 3 dias, se muestra: faltan 3 dias o menos',
    ($avisoDe($m4, 2, 'testecf')['dias_para_vencer'] ?? null) === 3 && ($avisoDe($m4, 2, 'testecf')['mensaje'] ?? '') === 'Tu suscripción vence el 17 de diciembre (en 3 días).', $avisoDe($m4, 2, 'testecf'));
$ahora4 = '2026-12-14 23:59:59';
wa_chk('a las 23:59:59 sigue siendo el mismo dia, el 14', ($avisoDe($m4, 1)['hoy'] ?? '') === '2026-12-14' && ($avisoDe($m4, 1)['dias_para_vencer'] ?? null) === 1);
$ahora4 = '2026-12-15 00:00:00';
$r = $avisoDe($m4, 1);
wa_chk('a las 00:00:00 es el 15: el cobro vence hoy', ($r['hoy'] ?? '') === '2026-12-15' && ($r['dias_para_vencer'] ?? null) === 0 && ($r['mensaje'] ?? '') === 'Tu suscripción vence hoy.', $r);
$ahora4 = '2026-12-14 10:00:00';

$m4->guardarGeneral(['bloqueo_activo' => true, 'bloqueo_dias_gracia' => 0], 7);
$r = $avisoDe($m4, 3);
wa_chk('con el bloqueo encendido y sin gracia, la 3 (vencida, en ecf) sale bloqueada: se muestra siempre, con el texto de bloqueo y desde cuando',
    ($r['nivel'] ?? '') === 'bloqueada' && ($r['bloqueada'] ?? null) === true && ($r['bloqueo_desde'] ?? null) === '2026-12-11'
    && str_starts_with((string) ($r['mensaje'] ?? ''), 'La emisión de comprobantes electrónicos está suspendida'), $r);
$fx['aviso-pago-bloqueada'] = $r;
$r = $avisoDe($m4, 3, 'testecf');
wa_chk('...y la misma empresa en testecf solo esta vencida: el candado es de produccion, cuenta el ambiente de la peticion',
    ($r['nivel'] ?? '') === 'vencido' && ($r['bloqueada'] ?? null) === false && array_key_exists('bloqueo_desde', $r) && $r['bloqueo_desde'] === null, $r);
$m4->guardarGeneral(['bloqueo_activo' => false, 'bloqueo_dias_gracia' => 5], 7);

$sinTabla4 = static function (string $tabla) use ($reloj4): cobroPoliticaModel {
    $p = cobros_politica_base();
    cobros_politica_sembrar($p);
    $p->exec("DROP TABLE {$tabla}");
    return new cobroPoliticaModel($p, $reloj4);
};
foreach (['cobro_politica', 'cobro_politica_empresa'] as $tabla) {
    $x = $sinTabla4($tabla);
    wa_chk("(RF5) sin {$tabla} (la migracion 027 sin aplicar): estadoDeEmpresa() es null (sin datos) y el banner es el de \"nada que mostrar\", no un error",
        $x->estadoDeEmpresa(1, 'ecf') === null && $avisoDe($x, 1) === $nada(), $avisoDe($x, 1));
}

$contador4 = new PdoContador('sqlite::memory:');
cobros_politica_base($contador4);
cobros_politica_sembrar($contador4);
$deContador4 = new cobroPoliticaModel($contador4, $reloj4);
$medir4 = static function () use ($contador4, $deContador4, $avisoDe): int {
    $antes = $contador4->sentencias;
    $avisoDe($deContador4, 1);
    return $contador4->sentencias - $antes;
};
$pocas4 = $medir4();
for ($i = 100; $i < 140; $i++) {
    $contador4->exec("INSERT INTO tenants (id, nombre, rnc, tipo, grupo_id, ambiente, activo) VALUES ({$i}, 'Extra {$i}', '1050{$i}', 'app', NULL, 'ecf', 1)");
}
$muchas4 = $medir4();
wa_chk('el banner (que se pide en cada pantalla que se abre) pide las mismas sentencias con 6 empresas que con 46: no crece con las empresas',
    $pocas4 > 0 && $pocas4 === $muchas4, [$pocas4, $muchas4]);

// --- --fixtures: las respuestas reales para la prueba de contrato de la web -----------------------------------------------
$simuladas = array_values(array_filter($fx['politica-simulacion']['empresas'] ?? [], static fn(array $e): bool => ($e['bloqueada'] ?? false) === true));
wa_chk('--fixtures vuelca politica-simulacion: la vista simulada, con lo general sin simular y al menos una empresa bloqueada, de un ambiente ecf, con su bloqueo_desde',
    $simuladas !== [] && ($fx['politica-simulacion']['general']['bloqueo_activo'] ?? null) === false
    && ($simuladas[0]['ambiente'] ?? '') === 'ecf' && is_string($simuladas[0]['bloqueo_desde'] ?? null) && ($simuladas[0]['efectivo']['bloquea'] ?? null) === true, $fx['politica-simulacion'] ?? null);
wa_chk('--fixtures vuelca aviso-pago-bloqueada: nivel bloqueada, bloqueada true y el mensaje es el texto de bloqueo',
    ($fx['aviso-pago-bloqueada']['nivel'] ?? '') === 'bloqueada' && ($fx['aviso-pago-bloqueada']['bloqueada'] ?? null) === true
    && str_starts_with((string) ($fx['aviso-pago-bloqueada']['mensaje'] ?? ''), 'La emisión de comprobantes electrónicos está suspendida'), $fx['aviso-pago-bloqueada'] ?? null);
wa_chk('--fixtures: politica, politica-general y politica-excepcion ya traen los campos nuevos (el bloqueo, lo que bloquearia y las cinco claves de la excepcion)',
    isset($fx['politica']['general']['texto_bloqueo_efectivo']) && array_key_exists('bloquearia_desde', $fx['politica']['empresas'][0] ?? [])
    && is_array($fx['politica']['empresas'][0]['efectivo'] ?? null) && array_key_exists('bloqueo_texto', $fx['politica-general'] ?? []) && ($fx['politica-excepcion']['excepcion'] ?? null) === ['avisar' => false, 'bloquear' => null, 'dias_gracia' => null, 'prorroga_hasta' => null, 'motivo' => 'Prefiere llamada']
    && array_key_exists('bloqueo_dias_gracia', $fx['politica-general'] ?? []), array_keys($fx));
$carpetaFixtures = wa_arg('fixtures');
if ($carpetaFixtures !== null && $carpetaFixtures !== '') {
    if (!is_dir($carpetaFixtures)) {
        mkdir($carpetaFixtures, 0777, true);
    }
    foreach ($fx as $nombre => $datos) {
        file_put_contents($carpetaFixtures . '/' . $nombre . '.json',
            json_encode(['status' => true, 'data' => $datos], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }
    echo "\n(fixtures escritos en {$carpetaFixtures}: " . implode(', ', array_keys($fx)) . ")\n";
}

wa_fin();
