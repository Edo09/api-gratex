<?php
/**
 * test_acceso_multiempresa.php — un usuario de un cliente que entra a MAS DE UNA empresa con su mismo login
 * (master.user_tenants, migracion master 028; docs/modules/acceso-global.md, seccion "Usuario con varias empresas").
 *
 * No es el acceso global de soporte (master.users.acceso_global, tools/test_acceso_global.php): no abre Cobros de tenants,
 * no se oculta de la bitacora y solo llega a las empresas de su lista. El limite de seguridad: un token vale en la empresa
 * del usuario y, en OTRA, solo con acceso global O con una fila en user_tenants, con esa empresa disponible (tipo app,
 * activa, no solo Express) y sin pasar 12 h sin uso.
 *
 *   Parte 0 — La migracion master 028 (user_tenants): su DDL traducido a SQLite en memoria (PK, FK con CASCADE) y su registro
 *             (master_schema.sql, el verificador, el README de migraciones y docs/database/schema.md).
 *   Parte 1 — Las reglas puras de AccesoGlobal (sin base): sesionPermitida con el parametro $miembro y los textos de la
 *             cuenta protegida.
 *   Parte 2 — Las lecturas de membresia de AccesoGlobal contra un master SQLite en memoria: leerMiembro, esMiembro,
 *             tieneEmpresasExtra y empresasDeMiembro; la fila de la propia empresa se ignora y un master sin la tabla
 *             no rompe nada.
 *   Parte 3 — El authModel REAL contra ese master: validateToken (empresa extra, empresa que no es suya, empresa que deja de
 *             estar disponible, quitar la fila, vencimiento), loginUser y getUserProfile (/me), la lista de empresas, el
 *             cambio de empresa, el canje del POS y cerrar todas las sesiones.
 *   Parte 4 — El cableado de los controllers (leido como fuente), la bitacora, la cuenta protegida (userModel, RoleModel)
 *             y la documentacion.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_acceso_multiempresa.php
 * Las partes con SQLite se saltan con aviso si falta pdo_sqlite. Las empresas y los usuarios de las pruebas son
 * inventados (este repo es publico).
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/cobros_test_lib.php';

// Lo que el codigo mande al error_log a proposito (la tabla ausente, un 500 provocado) no va a la salida.
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

putenv('MULTI_TENANT_ENABLED=true');
$_ENV['MULTI_TENANT_ENABLED'] = 'true';

$raiz = dirname(__DIR__);
/** El texto de un archivo del repo con fines de linea LF; '' si no existe (asi una prueba falla en vez de romper). */
$leer = static fn(string $ruta): string => is_file($raiz . '/' . $ruta)
    ? str_replace("\r\n", "\n", (string) file_get_contents($raiz . '/' . $ruta))
    : '';

// ===========================================================================
// Parte 0 — La migracion 028 y su registro
// ===========================================================================
echo "== Parte 0: la migracion master 028 y su registro ==\n";

$ddl = cobros_ddl_sqlite($raiz . '/db/master_schema.sql', ['user_tenants']);
wa_chk('master_schema.sql trae user_tenants: su CREATE TABLE y el indice por empresa',
    count($ddl) === 2 && str_starts_with($ddl[0] ?? '', 'CREATE TABLE user_tenants (')
    && ($ddl[1] ?? '') === 'CREATE INDEX idx_user_tenants_tenant ON user_tenants (tenant_id)', $ddl);

if (!extension_loaded('pdo_sqlite')) {
    echo "  [salto] falta pdo_sqlite: se saltan las pruebas del DDL sobre SQLite\n";
} elseif (count($ddl) === 2) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $pdo->exec("INSERT INTO tenants (id, nombre) VALUES (1, 'Empresa Uno'), (2, 'Empresa Dos')");
    $pdo->exec("INSERT INTO users (id, name) VALUES (20, 'Usuaria Veinte'), (21, 'Usuario Veintiuno')");
    foreach ($ddl as $sentencia) {
        $pdo->exec($sentencia);
    }
    /** ¿La base rechaza la sentencia (PK o FK)? */
    $rechaza = static function (PDO $pdo, string $sql): bool {
        try {
            $pdo->exec($sql);
            return false;
        } catch (PDOException) {
            return true;
        }
    };
    $filas = static fn(PDO $pdo, string $donde): int => (int) $pdo->query('SELECT COUNT(*) FROM user_tenants WHERE ' . $donde)->fetchColumn();

    $pdo->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (20, 2)');
    wa_chk('user_tenants: una fila nueva guarda user_id y tenant_id, y created_at se llena sola',
        $filas($pdo, 'user_id = 20 AND tenant_id = 2') === 1
        && (string) $pdo->query('SELECT created_at FROM user_tenants WHERE user_id = 20 AND tenant_id = 2')->fetchColumn() !== '');
    wa_chk('user_tenants: un usuario no repite la misma empresa (la PK user_id, tenant_id)',
        $rechaza($pdo, 'INSERT INTO user_tenants (user_id, tenant_id) VALUES (20, 2)'));
    $pdo->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (20, 1)');
    wa_chk('user_tenants: el mismo usuario si puede tener otra empresa y otro usuario la misma',
        $filas($pdo, 'user_id = 20') === 2
        && !$rechaza($pdo, 'INSERT INTO user_tenants (user_id, tenant_id) VALUES (21, 2)'));
    wa_chk('user_tenants: un tenant_id que no es una empresa lo rechaza la FK',
        $rechaza($pdo, 'INSERT INTO user_tenants (user_id, tenant_id) VALUES (20, 99)'));
    wa_chk('user_tenants: un user_id que no es un usuario lo rechaza la FK',
        $rechaza($pdo, 'INSERT INTO user_tenants (user_id, tenant_id) VALUES (99, 2)'));
    $pdo->exec('DELETE FROM users WHERE id = 20');
    wa_chk('user_tenants: borrar el usuario borra sus filas (ON DELETE CASCADE) y no las de otro',
        $filas($pdo, 'user_id = 20') === 0 && $filas($pdo, 'user_id = 21') === 1);
    $pdo->exec('DELETE FROM tenants WHERE id = 2');
    wa_chk('user_tenants: borrar la empresa borra las filas que la nombran (ON DELETE CASCADE)',
        $filas($pdo, 'tenant_id = 2') === 0);
}

// El snapshot trae la tabla en su sitio: despues de api_tokens (que la antecede en el archivo) y antes del contenido de marketing.
$esquema = $leer('db/master_schema.sql');
$posApiTokens = strpos($esquema, 'CREATE TABLE IF NOT EXISTS api_tokens');
$posUserTenants = strpos($esquema, 'CREATE TABLE IF NOT EXISTS user_tenants');
$posLanding = strpos($esquema, 'CREATE TABLE IF NOT EXISTS landing_carousel');
wa_chk('master_schema.sql: user_tenants va despues de api_tokens y antes de landing_carousel, con sus dos FK',
    $posApiTokens !== false && $posUserTenants !== false && $posLanding !== false
    && $posApiTokens < $posUserTenants && $posUserTenants < $posLanding
    && str_contains($esquema, 'CONSTRAINT user_tenants_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE')
    && str_contains($esquema, 'CONSTRAINT user_tenants_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE'));

// La migracion en si: texto de MySQL, no se puede correr aqui; se revisa lo que promete su cabecera y su forma.
$mig = $leer('db/master_migrations/028_user_tenants.sql');
$migSinComentarios = (string) preg_replace('/^[ \t]*--.*$/m', '', $mig);
wa_chk('028: el archivo existe', $mig !== '');

// Se parte el script en sentencias como lo hace un cliente (un ';' dentro de una cadena no corta; una comilla doble '' dentro
// de una cadena abre y cierra): asi se ve que la primera sea SET @db y la segunda la guardia, y que ninguna cadena quede abierta.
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
wa_chk('028: la primera sentencia fija la base en @db y la segunda es la guardia con ALTO_elige_la_base_master_en_el_panel',
    ($sentencias[0] ?? '') === 'SET @db := DATABASE()'
    && str_starts_with($sentencias[1] ?? '', 'SET @guardia := IF(@db IS NULL OR @db IN (')
    && str_contains($sentencias[1] ?? '', 'ALTO_elige_la_base_master_en_el_panel'), array_map(static fn(string $s): string => substr($s, 0, 70), array_slice($sentencias, 0, 2)));
wa_chk('028: la tabla lleva la PK (user_id, tenant_id), el indice por empresa y los tipos de users.id y tenants.id copiados',
    str_contains($migSinComentarios, 'PRIMARY KEY (user_id, tenant_id)')
    && str_contains($migSinComentarios, 'KEY idx_user_tenants_tenant (tenant_id)')
    && str_contains($migSinComentarios, 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP')
    && str_contains($migSinComentarios, "'user_id ', @tipo_users_id, ' NOT NULL")
    && str_contains($migSinComentarios, "'tenant_id ', @tipo_tenant_id, ' NOT NULL"));
wa_chk('028: crea la tabla por PREPARE/EXECUTE nombrando la base, y las dos FK (con sus nombres) tambien la nombran y son ON DELETE CASCADE',
    str_contains($migSinComentarios, "CREATE TABLE IF NOT EXISTS `', @db, '`.user_tenants (")
    && str_contains($migSinComentarios, 'user_tenants_user_fk') && str_contains($migSinComentarios, 'user_tenants_tenant_fk')
    && str_contains($migSinComentarios, "REFERENCES `', @db, '`.users (id)")
    && str_contains($migSinComentarios, "REFERENCES `', @db, '`.tenants (id)")
    && preg_match_all('/ON DELETE CASCADE/i', $migSinComentarios) === 2);
$prepares = preg_match_all('/^PREPARE\s/m', $migSinComentarios);
wa_chk('028: cada PREPARE tiene su EXECUTE y su DEALLOCATE PREPARE (la guardia y la tabla: 2)',
    $prepares === 2 && preg_match_all('/^EXECUTE\s/m', $migSinComentarios) === $prepares
    && preg_match_all('/^DEALLOCATE PREPARE\s/m', $migSinComentarios) === $prepares);
$ultimoSelect = $migSinComentarios !== '' ? (string) substr($migSinComentarios, (int) strrpos($migSinComentarios, "\nSELECT") + 1) : '';
wa_chk('028: termina con un solo SELECT (el unico que muestra phpMyAdmin) que trae todo_ok',
    preg_match_all('/^SELECT\b/m', $migSinComentarios) === 1 && str_contains($ultimoSelect, 'todo_ok')
    && preg_match('/\ASELECT[^;]*;\s*\z/', $ultimoSelect) === 1, $ultimoSelect);
wa_chk('028: solo CREA una tabla (ni ALTER, DROP, DELETE, TRUNCATE, UPDATE ni INSERT; el ON DELETE CASCADE de la FK no cuenta)',
    $mig !== '' && preg_match('/\b(ALTER|DROP|DELETE|TRUNCATE|UPDATE|INSERT)\b/i', (string) preg_replace('/ON\s+DELETE\s+CASCADE/i', '', $migSinComentarios)) !== 1);
$desbalanceadas = array_values(array_filter($sentencias, static fn(string $s): bool => substr_count($s, '(') !== substr_count($s, ')')));
wa_chk('028: ninguna cadena queda abierta y los parentesis de cada sentencia estan balanceados',
    $mig !== '' && !$dentroDeCadena && $desbalanceadas === [], array_map(static fn(string $s): string => substr($s, 0, 70), $desbalanceadas));
wa_chk('028: la cabecera dice que va ANTES de subir el codigo y como se da y se quita el acceso',
    str_contains($mig, 'ANTES de subir el codigo') && str_contains($mig, 'INSERT INTO user_tenants') && str_contains($mig, 'DELETE FROM user_tenants'));

// El registro: verificador, README y la doc del esquema.
$verificador = $leer('tools/verificar_migraciones_master.sql');
wa_chk("verificar_migraciones_master.sql: la fila '028' cuenta 3 columnas y las 2 FK de user_tenants",
    preg_match("/SELECT '028', '028_user_tenants\\.sql'.*?TABLE_NAME = 'user_tenants'\\) = 3.*?IN \\('user_tenants_user_fk', 'user_tenants_tenant_fk'\\)\\) = 2/s", $verificador) === 1);
wa_chk('verificar_migraciones_master.sql: la cabecera nombra la 028',
    preg_match('/\A(?:--[^\n]*\n)+/', $verificador, $cabecera) === 1 && str_contains($cabecera[0], 'La 028'));
$readme = $leer('db/migrations/README.md');
wa_chk('README de migraciones: trae la entrada «Master 028» y su lista de idempotentes termina en 026, 027 y 028',
    str_contains($readme, '**Master 028**')
    && str_contains($readme, 'en el master, 007, 008, 010, 011, 012, 013, 014, 015, 017, 018, 019, 020, 021, 022, 023, 024, 026, 027 y 028'));
$docEsquema = $leer('docs/database/schema.md');
wa_chk('docs/database/schema.md: nombra user_tenants, que un token puede estar en otra empresa por sus filas y su relacion con users y tenants',
    str_contains($docEsquema, '`user_tenants`') && str_contains($docEsquema, 'o con filas en `user_tenants`')
    && str_contains($docEsquema, 'users 1───* user_tenants') && str_contains($docEsquema, 'tenants 1───* user_tenants'));

wa_fin();
