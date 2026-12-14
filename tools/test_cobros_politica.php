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
 *
 * Uso:
 *   php -d extension=php_pdo_sqlite.dll tools/test_cobros_politica.php   (Windows)
 *   php -d extension=pdo_sqlite tools/test_cobros_politica.php           (Linux)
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
wa_chk('README de migraciones: trae la entrada «Master 027» y su lista de idempotentes termina en 024, 026 y 027',
    str_contains($readme, '**Master 027**') && str_contains($readme, 'en el master, 007, 008, 010, 011, 012, 013, 014, 015, 017, 018, 019, 020, 021, 022, 023, 024, 026 y 027'));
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
    ['vence hoy', '2026-12-15', $sinBloqueo, 'Tu mensualidad vence hoy.'],
    ['vence mañana', '2026-12-14', $sinBloqueo, 'Tu mensualidad vence mañana.'],
    ['vence en 3 días', '2026-12-12', $sinBloqueo, 'Tu mensualidad vence el 15 de diciembre (en 3 días).'],
    ['vencida hace 1 día', '2026-12-16', $sinBloqueo, 'Tu mensualidad venció el 15 de diciembre (hace 1 día).'],
    ['vencida hace 3 días', '2026-12-18', $sinBloqueo, 'Tu mensualidad venció el 15 de diciembre (hace 3 días).'],
    ['con el bloqueo habilitado, a 1 día, anuncia desde cuándo', '2026-12-14', $ef(), 'Tu mensualidad vence mañana.' . $frase],
    ['con el bloqueo habilitado y vencida, también lo anuncia', '2026-12-18', $ef(), 'Tu mensualidad venció el 15 de diciembre (hace 3 días).' . $frase],
] as [$titulo, $hoy, $efectivo, $esperado]) {
    $t = $aviso($hoy, $efectivo);
    wa_chk("textoAviso: {$titulo}", $t === $esperado, $t);
}
wa_chk('textoAviso: en testecf no promete un bloqueo que no llegara', $aviso('2026-12-14', $ef(), [], 'testecf') === 'Tu mensualidad vence mañana.');
wa_chk('textoAviso: con el bloqueo apagado no promete un bloqueo que no llegara', $aviso('2026-12-14', $sinBloqueo) === 'Tu mensualidad vence mañana.');
$t = $aviso('2026-12-12', $ef(), ['aviso_texto' => 'Paga el {vence} ({gracia} días) {inventado}']);
wa_chk('textoAviso: un texto propio sustituye {vence} y {gracia} y deja un marcador desconocido tal cual', $t === 'Paga el 15 de diciembre (5 días) {inventado}', $t);
$t = $aviso('2026-12-12', $ef(), ['aviso_texto' => '{cuando}|{vence}|{bloqueo_desde}|{gracia}|{bloqueo}']);
wa_chk('textoAviso: los cinco marcadores, con el bloqueo habilitado',
    $t === 'vence el 15 de diciembre (en 3 días)|15 de diciembre|21 de diciembre|5|Desde el 21 de diciembre no podrás emitir comprobantes electrónicos si sigue pendiente.', $t);
$t = $aviso('2026-12-12', $sinBloqueo, ['aviso_texto' => '{cuando}|{bloqueo_desde}|{bloqueo}|']);
wa_chk('textoAviso: con el bloqueo apagado {bloqueo_desde} y {bloqueo} quedan vacíos y no sobran espacios', $t === 'vence el 15 de diciembre (en 3 días)|||', $t);
foreach (['', '   ', "\n"] as $vacio) {
    wa_chk('textoAviso: un texto propio vacío (' . json_encode($vacio) . ') cae en el texto por defecto', $aviso('2026-12-14', $sinBloqueo, ['aviso_texto' => $vacio]) === 'Tu mensualidad vence mañana.');
}
$t = $aviso('2026-12-14', $sinBloqueo, ['aviso_texto' => '<b>Ojo</b> & {cuando}  <script>x</script>']);
wa_chk('textoAviso: el HTML de un texto propio pasa como texto, sin tocarlo (la web lo pinta como texto)', $t === '<b>Ojo</b> & vence mañana <script>x</script>', $t);
$bloqueada = CobroPolitica::estado('2026-12-15', '2026-12-21', 'ecf', $ef());
$t = CobroPolitica::textoBloqueo($bloqueada, $ef(), $general0);
wa_chk('textoBloqueo: el texto por defecto',
    $t === 'La emisión de comprobantes electrónicos está suspendida porque tu mensualidad venció el 15 de diciembre. Se reactiva cuando se registre el pago; contacta a soporte.', $t);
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
        'bloqueo_desde' => null, 'bloqueada' => false, 'mensaje' => 'Tu mensualidad vence mañana.', 'hoy' => '2026-12-14'], $r);
$r = $respuesta('2026-12-21', $ef());
wa_chk('aviso: bloqueada trae el texto de bloqueo y bloqueada true',
    $trae($r, ['mostrar' => true, 'nivel' => 'bloqueada', 'bloqueada' => true, 'bloqueo_desde' => '2026-12-21', 'dias_atraso' => 6])
    && str_starts_with($r['mensaje'], 'La emisión de comprobantes electrónicos está suspendida'), $r);
wa_chk('aviso: vencida con el aviso apagado no muestra nada', $respuesta('2026-12-17', $ef(['aplica_aviso' => false, 'bloquea' => false])) === ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => '2026-12-17']);
$r = $respuesta('2026-12-21', $ef(['aplica_aviso' => false]));
wa_chk('aviso: bloqueada se muestra siempre, aunque el aviso este apagado', $trae($r, ['mostrar' => true, 'nivel' => 'bloqueada']), $r);
wa_chk('aviso: al dia no muestra nada', $respuesta('2026-12-01', $ef()) === ['mostrar' => false, 'nivel' => 'al_dia', 'hoy' => '2026-12-01']);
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
foreach ([[true, true], [false, false], [null, null]] as [$entra, $sale]) {
    wa_chk('validarExcepcion: avisar ' . json_encode($entra), CobroPolitica::validarExcepcion($cuerpo(['avisar' => $entra]), '2026-12-14') === ['success', ['avisar' => $sale, 'motivo' => null]]);
}
wa_chk("validarExcepcion: avisar 'quizá' da 422", $es422(CobroPolitica::validarExcepcion($cuerpo(['avisar' => 'quizá']), '2026-12-14')));
wa_chk('validarExcepcion: las claves ausentes valen null (reemplaza la excepcion entera)',
    CobroPolitica::validarExcepcion($cuerpo([]), '2026-12-14') === ['success', ['avisar' => null, 'motivo' => null]]
    && CobroPolitica::validarExcepcion($cuerpo(['motivo' => '  Paga tarde  ']), '2026-12-14') === ['success', ['avisar' => null, 'motivo' => 'Paga tarde']]);
wa_chk('validarExcepcion: un motivo de 150 caracteres es valido y uno de 151 da 422',
    CobroPolitica::validarExcepcion($cuerpo(['motivo' => str_repeat('a', 150)]), '2026-12-14')[0] === 'success'
    && $es422(CobroPolitica::validarExcepcion($cuerpo(['motivo' => str_repeat('a', 151)]), '2026-12-14')));

// --- lo que se manda a la API -----------------------------------------------------------------------------------------------
$g = CobroPolitica::generalParaApi(['aviso_activo' => '1', 'aviso_dias_antes' => '3', 'aviso_texto' => null, 'bloqueo_activo' => '0', 'bloqueo_dias_gracia' => '5', 'bloqueo_texto' => null]);
wa_chk('generalParaApi: tipos reales y el texto efectivo es el por defecto cuando no hay texto propio',
    $g === ['aviso_activo' => true, 'aviso_dias_antes' => 3, 'aviso_texto' => null, 'texto_aviso_efectivo' => 'Tu mensualidad {cuando}. {bloqueo}'], $g);
$g = CobroPolitica::generalParaApi(['aviso_texto' => 'Paga ya'] + $general0);
wa_chk('generalParaApi: con texto propio, ese es el efectivo', $trae($g, ['aviso_texto' => 'Paga ya', 'texto_aviso_efectivo' => 'Paga ya']), $g);
wa_chk('excepcionParaApi: sin fila es null', CobroPolitica::excepcionParaApi(null) === null);
wa_chk('excepcionParaApi: una fila de la base sale con tipos reales',
    CobroPolitica::excepcionParaApi(['client_id' => '7', 'avisar' => '0', 'motivo' => 'Paga tarde', 'bloquear' => null]) === ['avisar' => false, 'motivo' => 'Paga tarde']
    && CobroPolitica::excepcionParaApi(['avisar' => null, 'motivo' => null]) === ['avisar' => null, 'motivo' => null]);

wa_fin();
