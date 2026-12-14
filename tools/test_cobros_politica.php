<?php
/**
 * test_cobros_politica.php — el aviso de vencimiento y el bloqueo de emision de los tenants APP
 * (docs/modules/cobros.md, "Aviso de vencimiento y bloqueo"), sin servidor y sin MySQL.
 *
 *   Parte 0 — La migracion master 027 (cobro_politica y cobro_politica_empresa): su DDL traducido a SQLite en memoria
 *             (valores por defecto, CHECK, FK con CASCADE) y su registro (master_schema.sql, el verificador, el README
 *             de migraciones y docs/database/schema.md).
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

wa_fin();
