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

require_once __DIR__ . '/../src/AccesoGlobal.php';
require_once __DIR__ . '/../src/Models/authModel.php';
require_once __DIR__ . '/../src/Models/RoleModel.php';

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

// ===========================================================================
// Parte 1 — Las reglas puras de AccesoGlobal con la membresia (sin base)
// ===========================================================================
echo "\n== Parte 1: sesionPermitida con la membresia y los textos de la cuenta protegida ==\n";

$app = ['id' => 2, 'tipo' => 'app', 'activo' => 1, 'edicion' => 'completa'];
wa_chk('su propia empresa vale sin acceso global ni membresia', AccesoGlobal::sesionPermitida(1, 1, false, null));
wa_chk('otra empresa vale para un miembro si esta disponible', AccesoGlobal::sesionPermitida(1, 2, false, $app, true));
wa_chk('otra empresa NO vale sin acceso global ni membresia', !AccesoGlobal::sesionPermitida(1, 2, false, $app, false));
wa_chk('la llamada de cuatro argumentos de hoy sigue sin dar acceso a otra empresa', !AccesoGlobal::sesionPermitida(1, 2, false, $app));
wa_chk('el acceso global (soporte) sigue valiendo en otra empresa sin ser miembro', AccesoGlobal::sesionPermitida(1, 2, true, $app));
wa_chk('un miembro con una empresa inexistente (fila null) -> NO', !AccesoGlobal::sesionPermitida(1, 2, false, null, true));
wa_chk('un miembro con una empresa solo Express -> NO', !AccesoGlobal::sesionPermitida(1, 2, false, ['edicion' => 'express'] + $app, true));
wa_chk('un miembro con una empresa inactiva -> NO', !AccesoGlobal::sesionPermitida(1, 2, false, ['activo' => 0] + $app, true));
wa_chk('un miembro con una empresa de integracion -> NO', !AccesoGlobal::sesionPermitida(1, 2, false, ['tipo' => 'integracion'] + $app, true));
wa_chk('MSG_USUARIO_MULTIEMPRESA es el texto de la cuenta protegida',
    defined('AccesoGlobal::MSG_USUARIO_MULTIEMPRESA')
    && constant('AccesoGlobal::MSG_USUARIO_MULTIEMPRESA') === 'Este usuario entra a más de una empresa: no se puede cambiar ni borrar desde aquí. Pídele el cambio a soporte.');
wa_chk('MSG_ROL_MULTIEMPRESA es el texto del cambio de rol',
    defined('AccesoGlobal::MSG_ROL_MULTIEMPRESA')
    && constant('AccesoGlobal::MSG_ROL_MULTIEMPRESA') === 'El rol de un usuario que entra a más de una empresa no se cambia desde aquí. Pídele el cambio a soporte.');

// ===========================================================================
// Parte 2 — Las lecturas de membresia contra un master SQLite en memoria
// (las Partes 3 y 4 agregan sus comprobaciones con base en este mismo bloque, antes de su cierre)
// ===========================================================================
echo "\n== Parte 2: leerMiembro, esMiembro, tieneEmpresasExtra y empresasDeMiembro ==\n";

if (!extension_loaded('pdo_sqlite')) {
    echo "  [salto] falta pdo_sqlite: se saltan las pruebas que usan un master SQLite en memoria (Partes 2 a 4). Ver el uso arriba.\n";
} else {
    $clave = password_hash('clave1234', PASSWORD_BCRYPT, ['cost' => 4]);

    /**
     * Un master SQLite con lo que leen el login, el token y la cuenta protegida. $conTabla = false es un master sin la 028
     * (el API subido antes que la migracion). Empresas, roles y usuarios inventados: las empresas 1 a 3 son completas, la 4 es solo
     * Express, la 5 esta inactiva, la 6 es de integracion y la 7 es 'ambas' en testecf.
     */
    $crearMaster = function (bool $conTabla = true) use ($clave): PDO {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, rnc TEXT NOT NULL,
            tipo TEXT NOT NULL DEFAULT 'app', edicion TEXT NOT NULL DEFAULT 'completa', ambiente TEXT NOT NULL DEFAULT 'ecf',
            activo INTEGER NOT NULL DEFAULT 1, api_key TEXT, db_name TEXT, db_pass_encrypted BLOB)");
        $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT NOT NULL,
            last_name TEXT NOT NULL, email TEXT NOT NULL, username TEXT NOT NULL, password TEXT NOT NULL,
            role TEXT DEFAULT 'user', acceso_global INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec('CREATE TABLE api_tokens (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL, last_used TEXT, is_active INTEGER DEFAULT 1)');
        $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT NOT NULL,
            description TEXT, is_system INTEGER DEFAULT 0)');
        $pdo->exec('CREATE TABLE role_permissions (role_id INTEGER NOT NULL, permission TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, user_id INTEGER,
            username TEXT, email TEXT, module TEXT NOT NULL, entity_type TEXT, entity_id TEXT, action TEXT NOT NULL,
            http_method TEXT, endpoint TEXT, ip_address TEXT, user_agent TEXT, browser TEXT, os TEXT, device_type TEXT,
            session_token_hash TEXT, old_values TEXT, new_values TEXT, description TEXT, success INTEGER NOT NULL DEFAULT 1,
            error_message TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        if ($conTabla) {
            $pdo->exec('CREATE TABLE user_tenants (user_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (user_id, tenant_id))');
        }

        $t = $pdo->prepare('INSERT INTO tenants (id, nombre, rnc, tipo, edicion, ambiente, activo, api_key, db_name, db_pass_encrypted)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ([
            [1, 'Alfa SRL', '100000001', 'app', 'completa', 'ecf', 1],
            [2, 'Beta SRL', '100000002', 'app', 'completa', 'ecf', 1],
            [3, 'Gamma SRL', '100000003', 'app', 'completa', 'ecf', 1],
            [4, 'Express SRL', '100000004', 'app', 'express', 'ecf', 1],
            [5, 'Inactiva SRL', '100000005', 'app', 'completa', 'ecf', 0],
            [6, 'Integra SRL', '100000006', 'integracion', 'completa', 'certecf', 1],
            [7, 'Ambas SRL', '100000007', 'app', 'ambas', 'testecf', 1],
        ] as [$id, $nombre, $rnc, $tipo, $edicion, $ambiente, $activo]) {
            $t->execute([$id, $nombre, $rnc, $tipo, $edicion, $ambiente, $activo, 'key' . $id, 'db_' . $id, 'secreto']);
        }

        // Roles por empresa: los permisos de Beta no son los de Alfa (salen de la empresa de la SESION), y 'cajera' solo existe en Alfa.
        $r = $pdo->prepare('INSERT INTO roles (id, tenant_id, name, is_system) VALUES (?, ?, ?, 1)');
        $p = $pdo->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)');
        $rid = 0;
        foreach ([
            1 => ['admin' => ['*'], 'user' => ['facturas'], 'cajera' => ['facturas']],
            2 => ['admin' => ['clients', 'facturas'], 'user' => ['facturas']],
            3 => ['admin' => ['*']],
            7 => ['admin' => ['*'], 'user' => ['facturas']],
        ] as $tid => $rolesTenant) {
            foreach ($rolesTenant as $nombreRol => $permisos) {
                $r->execute([++$rid, $tid, $nombreRol]);
                foreach ($permisos as $perm) {
                    $p->execute([$rid, $perm]);
                }
            }
        }

        $u = $pdo->prepare('INSERT INTO users (id, tenant_id, name, last_name, email, username, password, role, acceso_global)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ([
            [20, 1, 'Marta', 'Mejia', 'marta@x.test', 'marta', 'admin', 0],     // empresa 1 + extra 2
            [21, 1, 'Pedro', 'Perez', 'pedro@x.test', 'pedro', 'user', 0],      // empresa 1, sin extras
            [22, 1, 'Sopo', 'Rte', 'soporte@x.test', 'soporte', 'admin', 1],    // acceso global (soporte)
            [23, 2, 'Lucia', 'Lopez', 'lucia@x.test', 'lucia', 'admin', 0],     // empresa 2 + extras 4, 5, 6 y 7
            [24, 1, 'Rosa', 'Reyes', 'rosa@x.test', 'rosa', 'cajera', 0],       // empresa 1 + extra 2, con un rol que Beta no tiene
        ] as [$id, $tid, $n, $ln, $mail, $un, $rol, $acceso]) {
            $u->execute([$id, $tid, $n, $ln, $mail, $un, $clave, $rol, $acceso]);
        }
        if ($conTabla) {
            $ut = $pdo->prepare('INSERT INTO user_tenants (user_id, tenant_id) VALUES (?, ?)');
            foreach ([[20, 2], [23, 4], [23, 5], [23, 6], [23, 7], [24, 2]] as [$uid, $tid]) {
                $ut->execute([$uid, $tid]);
            }
        }
        return $pdo;
    };

    /** Pone $pdo como la conexion del singleton MasterDatabase (sin .env ni MySQL). */
    $usarMaster = function (PDO $pdo): void {
        $ref = new ReflectionClass('MasterDatabase');
        $m = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('conexion')->setValue($m, $pdo);
        $ref->getProperty('instance')->setValue(null, $m);
    };

    /**
     * Crea un token activo de $userId en la empresa $tenantId y devuelve el token en claro. $creado y $usado son segundos hacia
     * atras desde ahora (null = nunca usado), para probar el vencimiento por inactividad.
     */
    $token = function (PDO $pdo, int $userId, int $tenantId, int $creado = 0, ?int $usado = null): string {
        $tok = TokenGenerator::generateApiToken();
        $pdo->prepare('INSERT INTO api_tokens (user_id, tenant_id, token_hash, created_at, last_used) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $tenantId, TokenGenerator::hashToken($tok), date('Y-m-d H:i:s', time() - $creado),
                $usado === null ? null : date('Y-m-d H:i:s', time() - $usado)]);
        return $tok;
    };
    /** is_active del token (1 vale, 0 revocado); null si no existe. */
    $activo = function (PDO $pdo, string $tok): ?int {
        $st = $pdo->prepare('SELECT is_active FROM api_tokens WHERE token_hash = ?');
        $st->execute([TokenGenerator::hashToken($tok)]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    };
    /** La empresa a la que esta atado el token; null si no existe. */
    $empresaDelToken = function (PDO $pdo, string $tok): ?int {
        $st = $pdo->prepare('SELECT tenant_id FROM api_tokens WHERE token_hash = ?');
        $st->execute([TokenGenerator::hashToken($tok)]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    };
    /** Los ids de una lista de empresas, en el orden en que vienen. */
    $ids = static fn(array $lista): array => array_column($lista, 'id');
    $ordenado = static function (array $a): array {
        sort($a);
        return $a;
    };
    /**
     * Llama a un metodo estatico de AccesoGlobal; si lanza (o aun no existe) devuelve el texto de la excepcion, para que la
     * prueba falle con un FALLO en vez de cortar la suite.
     */
    $acc = static function (string $metodo, mixed ...$args): mixed {
        try {
            return AccesoGlobal::$metodo(...$args);
        } catch (Throwable $e) {
            return 'EXCEPCION ' . get_class($e) . ': ' . $e->getMessage();
        }
    };

    // --- Un master SIN la tabla (el API subido antes que la 028). Va PRIMERO: la primera lectura que falla en el proceso es la que
    // deja la linea de log, y se captura aqui.
    $pdoSin = $crearMaster(false);
    [$r1, $e1, $log1] = wa_con_log(static fn(): array => [$acc('leerMiembro', $pdoSin, 20, 2), $acc('leerMiembro', $pdoSin, 20, 2)]);
    wa_chk('sin la tabla user_tenants: leerMiembro da null las dos veces (no se pudo leer, que no es lo mismo que "no es miembro")',
        $e1 === null && $r1 === [null, null], [$r1, $e1?->getMessage()]);
    $lineas1 = array_values(array_filter(explode("\n", $log1), static fn(string $l): bool => trim($l) !== ''));
    wa_chk('sin la tabla: deja UNA sola linea de log por proceso y nombra user_tenants',
        count($lineas1) === 1 && str_contains($lineas1[0], 'user_tenants') && str_contains($lineas1[0], '[AccesoGlobal]'), $log1);
    [$r2, $e2, $log2] = wa_con_log(static fn(): array => [$acc('esMiembro', $pdoSin, 20, 2), $acc('tieneEmpresasExtra', $pdoSin, 20)]);
    wa_chk('sin la tabla: esMiembro y tieneEmpresasExtra dan false (nadie gana acceso por un error) y no repiten la linea de log',
        $e2 === null && $r2 === [false, false] && trim($log2) === '', [$r2, $log2]);

    // --- Con la tabla.
    $pdo = $crearMaster(true);
    wa_chk('leerMiembro: marta (empresa 1) es miembro de la 2', $acc('leerMiembro', $pdo, 20, 2) === true);
    wa_chk('leerMiembro: marta no es miembro de la 3 (false: se pudo leer y no esta)', $acc('leerMiembro', $pdo, 20, 3) === false);
    wa_chk('leerMiembro: pedro (sin filas) no es miembro de la 2', $acc('leerMiembro', $pdo, 21, 2) === false);
    wa_chk('leerMiembro: un user_id o un tenant_id que no es positivo da false sin preguntar',
        $acc('leerMiembro', $pdo, 0, 2) === false && $acc('leerMiembro', $pdo, 20, 0) === false);
    wa_chk('esMiembro: lo mismo como booleano (marta en la 2 si; en la 3 y pedro en la 2 no)',
        $acc('esMiembro', $pdo, 20, 2) === true && $acc('esMiembro', $pdo, 20, 3) === false && $acc('esMiembro', $pdo, 21, 2) === false);
    wa_chk('tieneEmpresasExtra: marta y lucia si; pedro y el usuario de soporte no',
        $acc('tieneEmpresasExtra', $pdo, 20) === true && $acc('tieneEmpresasExtra', $pdo, 23) === true
        && $acc('tieneEmpresasExtra', $pdo, 21) === false && $acc('tieneEmpresasExtra', $pdo, 22) === false);

    // Una fila de la PROPIA empresa (alguien la inserto por error) no cuenta.
    $pdo->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (21, 1)');
    wa_chk('la fila de la propia empresa se ignora: pedro (empresa 1) con la fila (21, 1) no es miembro de la 1 ni tiene empresas extra',
        $acc('leerMiembro', $pdo, 21, 1) === false && $acc('tieneEmpresasExtra', $pdo, 21) === false);
    $pdo->exec('DELETE FROM user_tenants WHERE user_id = 21');

    // La lista de empresas de un miembro.
    $lista20 = $acc('empresasDeMiembro', $pdo, 20, 1);
    wa_chk('empresasDeMiembro(marta): su empresa y su extra, por nombre (Alfa y Beta)',
        is_array($lista20) && $ids($lista20) === [1, 2], $lista20);
    wa_chk('empresasDeMiembro(marta): propia solo en la suya (la 1)',
        is_array($lista20) && array_column($lista20, 'propia', 'id') === [1 => true, 2 => false], $lista20);
    wa_chk('empresasDeMiembro(marta): de cada empresa solo id, nombre, rnc, ambiente y propia',
        is_array($lista20) && array_keys($lista20[0] ?? []) === ['id', 'nombre', 'rnc', 'ambiente', 'propia'], $lista20);
    $pdo->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (20, 1)');
    $conPropia = $acc('empresasDeMiembro', $pdo, 20, 1);
    wa_chk('empresasDeMiembro: con una fila de la propia empresa (20, 1) no la duplica',
        is_array($conPropia) && $ids($conPropia) === [1, 2], $conPropia);
    $pdo->exec('DELETE FROM user_tenants WHERE user_id = 20 AND tenant_id = 1');
    $lista23 = $acc('empresasDeMiembro', $pdo, 23, 2);
    wa_chk('empresasDeMiembro(lucia, empresa 2): Express, Inactiva e Integra no salen; sale Ambas y Beta, por nombre',
        is_array($lista23) && $ids($lista23) === [7, 2], $lista23);
}

wa_fin();
