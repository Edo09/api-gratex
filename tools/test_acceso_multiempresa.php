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
require_once __DIR__ . '/../src/Models/AuditLogModel.php';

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
// Revision final: la cuenta protegida impide CAMBIAR la clave, no que la sepa quien la puso (el administrador de la empresa de
// siempre elige la clave al crear la cuenta), y una sesion suya abierta ANTES del acceso podria abrir sesion en la empresa extra.
$cabeceraDar = preg_match('/COMO SE DA Y SE QUITA EL ACCESO.*?(?=-- Quitar)/s', $mig, $mDar) === 1 ? $mDar[0] : '';
wa_chk('028: la cabecera pide, antes de dar el acceso, que solo la persona conozca su clave y cerrarle las sesiones que ya tenia abiertas',
    stripos($cabeceraDar, 'conoce la clave') !== false
    && str_contains($cabeceraDar, 'UPDATE api_tokens SET is_active = 0 WHERE user_id = (SELECT id FROM users WHERE username ='), $cabeceraDar);

// El registro: verificador, README y la doc del esquema.
$verificador = $leer('tools/verificar_migraciones_master.sql');
wa_chk("verificar_migraciones_master.sql: la fila '028' cuenta 3 columnas y las 2 FK de user_tenants",
    preg_match("/SELECT '028', '028_user_tenants\\.sql'.*?TABLE_NAME = 'user_tenants'\\) = 3.*?IN \\('user_tenants_user_fk', 'user_tenants_tenant_fk'\\)\\) = 2/s", $verificador) === 1);
wa_chk('verificar_migraciones_master.sql: la cabecera nombra la 028',
    preg_match('/\A(?:--[^\n]*\n)+/', $verificador, $cabecera) === 1 && str_contains($cabecera[0], 'La 028'));
$readme = $leer('db/migrations/README.md');
wa_chk('README de migraciones: trae la entrada «Master 028» y su lista de idempotentes termina en 026, 027, 028 y 029',
    str_contains($readme, '**Master 028**')
    && str_contains($readme, 'en el master, 007, 008, 010, 011, 012, 013, 014, 015, 017, 018, 019, 020, 021, 022, 023, 024, 026, 027, 028 y 029'));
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

    // ===========================================================================
    // Parte 3 — El authModel REAL contra ese master (MasterDatabase inyectado por reflexion)
    // ===========================================================================
    echo "\n== Parte 3: authModel con un usuario que entra a mas de una empresa ==\n";
    $pdo = $crearMaster();
    $usarMaster($pdo);
    $auth = new authModel();

    echo "\n-- validateToken: la empresa del token\n";
    $tMartaAlfa = $token($pdo, 20, 1);
    $tMartaBeta = $token($pdo, 20, 2, 3600, 3600);
    $tMartaGamma = $token($pdo, 20, 3);
    $tPedroBeta = $token($pdo, 21, 2);
    $tLuciaExpress = $token($pdo, 23, 4);
    $tLuciaInactiva = $token($pdo, 23, 5);
    $tLuciaIntegra = $token($pdo, 23, 6);
    $tLuciaAmbas = $token($pdo, 23, 7);
    $tSoporteBeta = $token($pdo, 22, 2);
    $v = $auth->validateToken($tMartaAlfa);
    wa_chk('marta en su empresa (Alfa) -> vale, empresa 1', $v['valid'] === true && $v['tenant_id'] === 1, $v);
    $v = $auth->validateToken($tMartaBeta);
    wa_chk('marta en Beta, una extra suya (usada hace 1 h) -> vale, empresa 2 y rol admin',
        $v['valid'] === true && $v['tenant_id'] === 2 && $v['role'] === 'admin', $v);
    $v = $auth->validateToken($tMartaGamma);
    wa_chk('marta en Gamma (existe, esta disponible y NO es suya) -> NO vale y el token queda revocado',
        $v['valid'] === false && $activo($pdo, $tMartaGamma) === 0, [$v, $activo($pdo, $tMartaGamma)]);
    $v = $auth->validateToken($tPedroBeta);
    wa_chk('pedro (sin empresas extra) con un token de Beta -> NO vale y queda revocado',
        $v['valid'] === false && $activo($pdo, $tPedroBeta) === 0, [$v, $activo($pdo, $tPedroBeta)]);
    foreach ([[$tLuciaExpress, 'solo Express'], [$tLuciaInactiva, 'inactiva'], [$tLuciaIntegra, 'de integracion']] as [$tok, $que]) {
        $v = $auth->validateToken($tok);
        wa_chk("lucia en una extra suya {$que} -> NO vale y el token queda revocado",
            $v['valid'] === false && $activo($pdo, $tok) === 0, [$v, $activo($pdo, $tok)]);
    }
    $v = $auth->validateToken($tLuciaAmbas);
    wa_chk('lucia en Ambas (una extra suya, disponible) -> vale, empresa 7', $v['valid'] === true && $v['tenant_id'] === 7, $v);
    $v = $auth->validateToken($tSoporteBeta);
    wa_chk('el usuario de soporte en Beta -> vale (el acceso global sigue como estaba)', $v['valid'] === true && $v['tenant_id'] === 2, $v);

    // Quitar la fila con la sesion abierta en la empresa extra.
    $tMartaBeta2 = $token($pdo, 20, 2);
    wa_chk('antes de quitarle la fila, el token de marta en Beta vale', $auth->validateToken($tMartaBeta2)['valid'] === true);
    $pdo->exec('DELETE FROM user_tenants WHERE user_id = 20');
    $v = $auth->validateToken($tMartaBeta2);
    wa_chk('quitada la fila, el token de marta en Beta ya no vale y queda revocado',
        $v['valid'] === false && $activo($pdo, $tMartaBeta2) === 0, [$v, $activo($pdo, $tMartaBeta2)]);
    wa_chk('quitada la fila, la sesion de marta en su empresa (Alfa) sigue valiendo', $auth->validateToken($tMartaAlfa)['valid'] === true);
    $pdo->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (20, 2)');
    $v = $auth->validateToken($tMartaBeta2);
    wa_chk('al volver a darle la fila, ese token ya revocado NO revive',
        $v['valid'] === false && $activo($pdo, $tMartaBeta2) === 0, [$v, $activo($pdo, $tMartaBeta2)]);

    // Vencimiento por inactividad en otra empresa.
    $tBeta11h = $token($pdo, 20, 2, 86400, 11 * 3600);
    $tBeta12h = $token($pdo, 20, 2, 86400, 12 * 3600 + 60);
    $tBetaNunca = $token($pdo, 20, 2, 13 * 3600, null);
    $tAlfa30d = $token($pdo, 20, 1, 40 * 86400, 30 * 86400);
    wa_chk('marta en Beta usada hace 11 h -> vale (el limite son ' . AccesoGlobal::HORAS_INACTIVIDAD . ' h)',
        $auth->validateToken($tBeta11h)['valid'] === true);
    $v = $auth->validateToken($tBeta12h);
    wa_chk('marta en Beta sin uso hace 12 h y 1 min -> NO vale y queda revocada', $v['valid'] === false && $activo($pdo, $tBeta12h) === 0, $v);
    $v = $auth->validateToken($tBetaNunca);
    wa_chk('marta en Beta, nunca usada y abierta hace 13 h -> NO vale (cuenta desde que se abrio)',
        $v['valid'] === false && $activo($pdo, $tBetaNunca) === 0, $v);
    wa_chk('marta en su propia empresa con 30 dias sin uso -> vale (el vencimiento es solo de las otras empresas)',
        $auth->validateToken($tAlfa30d)['valid'] === true);

    echo "\n-- loginUser: lo que suma al user\n";
    $r = $auth->loginUser('pedro', 'clave1234');
    wa_chk('pedro (sin empresas extra): el user sale como siempre, sin multiempresa ni empresa',
        $r[0] === 'success' && array_keys($r[1]['user']) === ['id', 'email', 'username', 'name', 'role', 'permissions'], $r);
    $r = $auth->loginUser('marta', 'clave1234');
    $u = $r[0] === 'success' ? $r[1]['user'] : [];
    wa_chk('marta: la sesion abre en su empresa (Alfa)', $r[0] === 'success' && $empresaDelToken($pdo, $r[1]['token']) === 1, $r);
    wa_chk('marta: el user suma multiempresa: true y empresa {id, nombre, rnc, ambiente, propia} despues de permissions, sin acceso_global',
        array_keys($u) === ['id', 'email', 'username', 'name', 'role', 'permissions', 'multiempresa', 'empresa']
        && $u['multiempresa'] === true && !array_key_exists('acceso_global', $u)
        && $u['empresa'] === ['id' => 1, 'nombre' => 'Alfa SRL', 'rnc' => '100000001', 'ambiente' => 'ecf', 'propia' => true], $u);
    wa_chk("marta: sus permisos son los de su rol en Alfa (['*'])", ($u['permissions'] ?? null) === ['*'], $u);
    $r = $auth->loginUser('soporte', 'clave1234');
    $u = $r[0] === 'success' ? $r[1]['user'] : [];
    wa_chk('soporte: acceso_global: true y sin multiempresa', ($u['acceso_global'] ?? null) === true && !array_key_exists('multiempresa', $u), $u);
    $pdo->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (22, 2)');
    $r = $auth->loginUser('soporte', 'clave1234');
    $u = $r[0] === 'success' ? $r[1]['user'] : [];
    wa_chk('soporte con ademas una fila en user_tenants: gana soporte (acceso_global y sin multiempresa)',
        ($u['acceso_global'] ?? null) === true && !array_key_exists('multiempresa', $u), $u);
    $pdo->exec('DELETE FROM user_tenants WHERE user_id = 22');

    echo "\n-- getUserProfile (GET /api/auth/me)\n";
    $p = $auth->getUserProfile(20, 2);
    wa_chk('/me de marta con la sesion en Beta: multiempresa, empresa 2 (no propia) y los permisos de su rol en Beta',
        is_array($p) && ($p['multiempresa'] ?? null) === true && ($p['empresa']['id'] ?? null) === 2 && ($p['empresa']['propia'] ?? null) === false
        && $ordenado($p['permissions'] ?? []) === ['clients', 'facturas'], $p);
    $p = $auth->getUserProfile(20, null);
    wa_chk('/me de marta sin empresa de sesion: su empresa (1) y propia true',
        is_array($p) && ($p['multiempresa'] ?? null) === true && ($p['empresa']['id'] ?? null) === 1 && ($p['empresa']['propia'] ?? null) === true, $p);
    $p = $auth->getUserProfile(21, null);
    wa_chk('/me de pedro: sin multiempresa ni empresa',
        is_array($p) && !array_key_exists('multiempresa', $p) && !array_key_exists('empresa', $p), $p);

    echo "\n-- empresasDelUsuario (GET /api/auth/empresas)\n";
    $lista = $auth->empresasDelUsuario(20);
    wa_chk('marta: Alfa y Beta, propia solo en Alfa',
        is_array($lista) && $ids($lista) === [1, 2] && array_column($lista, 'propia', 'id') === [1 => true, 2 => false], $lista);
    $lista = $auth->empresasDelUsuario(23);
    wa_chk('lucia: Ambas y Beta (Express, Inactiva e Integra no salen)', is_array($lista) && $ids($lista) === [7, 2], $lista);
    wa_chk('pedro: null (no tiene acceso a otras empresas)', $auth->empresasDelUsuario(21) === null);
    $lista = $auth->empresasDelUsuario(22);
    wa_chk('soporte: todas las disponibles por nombre (Alfa, Ambas, Beta y Gamma), igual que empresasAccesoGlobal',
        is_array($lista) && $ids($lista) === [1, 7, 2, 3] && $ids($lista) === $ids($auth->empresasAccesoGlobal(22) ?? []), $lista);
    wa_chk('empresasAccesoGlobal sigue siendo solo del acceso global: marta -> null', $auth->empresasAccesoGlobal(20) === null);

    echo "\n-- cambiarEmpresaSesion (POST /api/auth/empresa)\n";
    $r = $auth->cambiarEmpresaSesion(20, 2, 1);
    $u = $r[0] === 'success' ? $r[1]['user'] : [];
    wa_chk('marta de Alfa a Beta: exito, con un token nuevo en la empresa 2',
        $r[0] === 'success' && $empresaDelToken($pdo, $r[1]['token']) === 2, $r);
    wa_chk('marta en Beta: el user trae multiempresa, empresa propia false y los permisos de Beta',
        ($u['multiempresa'] ?? null) === true && ($u['empresa']['propia'] ?? null) === false && ($u['empresa']['id'] ?? null) === 2
        && $ordenado($u['permissions'] ?? []) === ['clients', 'facturas'], $u);
    wa_chk("marta en Beta: el tercer elemento es ['tenant_id' => 2, 'empresa_usuario' => 1, 'soporte' => false]",
        ($r[2] ?? null) === ['tenant_id' => 2, 'empresa_usuario' => 1, 'soporte' => false], $r[2] ?? null);
    wa_chk('marta en Beta: la sesion anterior de Alfa sigue activa', $activo($pdo, $tMartaAlfa) === 1);
    $r = $auth->cambiarEmpresaSesion(20, 1, 2);
    wa_chk('marta de Beta de vuelta a Alfa: exito, con empresa propia true y token en la empresa 1',
        $r[0] === 'success' && $empresaDelToken($pdo, $r[1]['token']) === 1 && ($r[1]['user']['empresa']['propia'] ?? null) === true, $r);
    $r = $auth->cambiarEmpresaSesion(20, 2, 2);
    wa_chk('marta a la empresa en que ya esta: 409 MISMA_EMPRESA',
        $r[0] === 'error' && $r[2] === 409 && $r[3] === AccesoGlobal::CODIGO_MISMA_EMPRESA, $r);
    $r3 = $auth->cambiarEmpresaSesion(20, 3, 1);
    $r999 = $auth->cambiarEmpresaSesion(20, 999, 1);
    wa_chk('marta a Gamma (existe, disponible, no es suya) y a la 999: 403 SIN_ACCESO_GLOBAL los dos (no se dice cual existe)',
        $r3[0] === 'error' && $r3[2] === 403 && $r3[3] === AccesoGlobal::CODIGO_SIN_ACCESO
        && $r999[0] === 'error' && $r999[2] === 403 && $r999[3] === AccesoGlobal::CODIGO_SIN_ACCESO, [$r3, $r999]);
    foreach ([4 => 'solo Express', 5 => 'inactiva', 6 => 'de integracion'] as $id => $que) {
        $r = $auth->cambiarEmpresaSesion(23, $id, 2);
        wa_chk("lucia a su extra {$que} ({$id}): 404 EMPRESA_NO_DISPONIBLE",
            $r[0] === 'error' && $r[2] === 404 && $r[3] === AccesoGlobal::CODIGO_EMPRESA_NO_DISPONIBLE, $r);
    }
    $r = $auth->cambiarEmpresaSesion(23, 7, 2);
    wa_chk('lucia a Ambas (7): exito', $r[0] === 'success' && $empresaDelToken($pdo, $r[1]['token']) === 7, $r);
    $rBeta = $auth->cambiarEmpresaSesion(21, 2, 1);
    $rAlfa = $auth->cambiarEmpresaSesion(21, 1, 2);
    wa_chk('pedro (sin empresas extra) a Beta y a Alfa: 403 SIN_ACCESO_GLOBAL (el 403 va primero)',
        $rBeta[0] === 'error' && $rBeta[2] === 403 && $rBeta[3] === AccesoGlobal::CODIGO_SIN_ACCESO
        && $rAlfa[0] === 'error' && $rAlfa[2] === 403 && $rAlfa[3] === AccesoGlobal::CODIGO_SIN_ACCESO, [$rBeta, $rAlfa]);
    $r = $auth->cambiarEmpresaSesion(22, 3, 1);
    wa_chk("soporte a Gamma: exito, con 'soporte' => true en el tercer elemento",
        $r[0] === 'success' && ($r[2] ?? null) === ['tenant_id' => 3, 'empresa_usuario' => 1, 'soporte' => true], $r);
    $r = $auth->cambiarEmpresaSesion(24, 2, 1);
    wa_chk("rosa (rol 'cajera', que Beta no tiene) a Beta: exito y sus permisos salen vacios, sin tronar nada",
        $r[0] === 'success' && ($r[1]['user']['permissions'] ?? null) === [], $r);

    echo "\n-- iniciarSesionPorId (el canje del POS)\n";
    $r = $auth->iniciarSesionPorId(20, 2);
    wa_chk('marta con la empresa 2 (extra suya): exito, con token en Beta', $r[0] === 'success' && $empresaDelToken($pdo, $r[1]['token']) === 2, $r);
    $sinAcceso = ['error', AccesoGlobal::MSG_SIN_ACCESO, AccesoGlobal::CODIGO_SIN_ACCESO];
    wa_chk('marta con la 3 (no es suya) y pedro con la 2: error SIN_ACCESO_GLOBAL los dos',
        $auth->iniciarSesionPorId(20, 3) === $sinAcceso && $auth->iniciarSesionPorId(21, 2) === $sinAcceso);
    $r1 = $auth->iniciarSesionPorId(20, 1);
    $rNull = $auth->iniciarSesionPorId(20, null);
    wa_chk('marta con su empresa (1) o sin empresa: exito en Alfa',
        $r1[0] === 'success' && $empresaDelToken($pdo, $r1[1]['token']) === 1
        && $rNull[0] === 'success' && $empresaDelToken($pdo, $rNull[1]['token']) === 1, [$r1[0], $rNull[0]]);

    echo "\n-- cerrar todas las sesiones\n";
    wa_chk('tieneAccesoOtrasEmpresas: marta, lucia y soporte si; pedro no',
        $auth->tieneAccesoOtrasEmpresas(20) === true && $auth->tieneAccesoOtrasEmpresas(23) === true
        && $auth->tieneAccesoOtrasEmpresas(22) === true && $auth->tieneAccesoOtrasEmpresas(21) === false);
    $abiertasMarta = (int) $pdo->query('SELECT COUNT(*) FROM api_tokens WHERE user_id = 20 AND is_active = 1')->fetchColumn();
    $tPedro = $token($pdo, 21, 1);
    $cerradas = $auth->cerrarTodasLasSesiones(20);
    wa_chk('cerrarTodasLasSesiones(marta): cierra todas las suyas (en Alfa y en Beta) y ninguna de pedro',
        $abiertasMarta >= 2 && $cerradas === $abiertasMarta
        && (int) $pdo->query('SELECT COUNT(*) FROM api_tokens WHERE user_id = 20 AND is_active = 1')->fetchColumn() === 0
        && $activo($pdo, $tPedro) === 1, [$abiertasMarta, $cerradas]);

    echo "\n-- un master SIN la tabla (el API subido antes que la 028): nadie es miembro y todo sigue igual\n";
    $pdoSin2 = $crearMaster(false);
    $usarMaster($pdoSin2);
    $authSin = new authModel();
    $tAlfaSin = $token($pdoSin2, 20, 1);
    $tBetaSin = $token($pdoSin2, 20, 2);
    $tSoporteSin = $token($pdoSin2, 22, 2);
    $v = $authSin->validateToken($tBetaSin);
    wa_chk('sin la tabla: el token de marta en Beta no vale, pero NO se revoca (no se pudo leer la membresia)',
        $v['valid'] === false && $activo($pdoSin2, $tBetaSin) === 1, [$v, $activo($pdoSin2, $tBetaSin)]);
    wa_chk('sin la tabla: el token de marta en su empresa sigue valiendo', $authSin->validateToken($tAlfaSin)['valid'] === true);
    wa_chk('sin la tabla: el usuario de soporte en Beta sigue entrando', $authSin->validateToken($tSoporteSin)['valid'] === true);
    $r = $authSin->loginUser('marta', 'clave1234');
    wa_chk('sin la tabla: el login de marta sale como el de cualquiera (sin multiempresa) y no falla',
        $r[0] === 'success' && array_keys($r[1]['user']) === ['id', 'email', 'username', 'name', 'role', 'permissions'], $r);
    wa_chk('sin la tabla: empresasDelUsuario(marta) es null y tieneAccesoOtrasEmpresas(marta) es false',
        $authSin->empresasDelUsuario(20) === null && $authSin->tieneAccesoOtrasEmpresas(20) === false);
    wa_chk('sin la tabla: el usuario de soporte sigue con su lista y su acceso',
        $authSin->tieneAccesoOtrasEmpresas(22) === true && $ids($authSin->empresasDelUsuario(22) ?? []) === [1, 7, 2, 3]);
    $antes = (int) $pdoSin2->query('SELECT COUNT(*) FROM api_tokens')->fetchColumn();
    $r = $authSin->cambiarEmpresaSesion(20, 2, 1);
    $despues = (int) $pdoSin2->query('SELECT COUNT(*) FROM api_tokens')->fetchColumn();
    wa_chk('sin la tabla: marta a Beta -> 403 SIN_ACCESO_GLOBAL y no abre ninguna sesion',
        $r[0] === 'error' && $r[2] === 403 && $r[3] === AccesoGlobal::CODIGO_SIN_ACCESO && $despues === $antes, [$r, $antes, $despues]);
    $r = $authSin->cambiarEmpresaSesion(22, 2, 1);
    wa_chk('sin la tabla: el usuario de soporte a Beta -> exito', $r[0] === 'success', $r);
    $usarMaster($pdo);

    // ===========================================================================
    // Parte 4a (con base) — La bitacora de una empresa NO oculta a un usuario con varias empresas
    // ===========================================================================
    echo "\n== Parte 4a: la bitacora de Beta muestra a marta (de otra empresa, no de soporte) y sigue ocultando a soporte ==\n";
    /** AuditLogModel sobre $pdo (el constructor busca el MasterDatabase real: aqui se salta). */
    $auditoriaSobre = function (PDO $pdo): AuditLogModel {
        $m = (new ReflectionClass('AuditLogModel'))->newInstanceWithoutConstructor();
        (new ReflectionProperty('AuditLogModel', 'conexion'))->setValue($m, $pdo);
        return $m;
    };
    $anotar = function (PDO $pdo, int $tenant, ?int $user, string $modulo, string $accion) use ($auditoriaSobre): void {
        $auditoriaSobre($pdo)->insert(['tenant_id' => $tenant, 'user_id' => $user, 'username' => $user === null ? null : 'u' . $user,
            'email' => $user === null ? null : 'u' . $user . '@x.test', 'module' => $modulo, 'action' => $accion, 'success' => 1]);
    };
    $acciones = function (array $filas): array {
        $a = array_map(static fn($f) => $f['user_id'] . ':' . $f['action'], $filas);
        sort($a);
        return $a;
    };
    $pdoAud = $crearMaster();
    // Marta (20, de la empresa 1) y soporte (22, tambien de la 1) entran a Beta (2); lucia (23) es de Beta.
    $anotar($pdoAud, 2, 20, 'auth', 'CAMBIO_EMPRESA');
    $anotar($pdoAud, 2, 20, 'products', 'CREATE');
    $anotar($pdoAud, 2, 22, 'auth', 'CAMBIO_EMPRESA');
    $anotar($pdoAud, 2, 22, 'products', 'CREATE');
    $anotar($pdoAud, 2, 23, 'products', 'CREATE');
    $aud = $auditoriaSobre($pdoAud);
    $f2 = ['tenant_id' => 2];
    wa_chk('en Beta se ven la entrada y lo que hizo marta y lo de lucia; lo de soporte (acceso global) no',
        $acciones($aud->search($f2, 0, 50)) === ['20:CAMBIO_EMPRESA', '20:CREATE', '23:CREATE'], $acciones($aud->search($f2, 0, 50)));
    wa_chk('count coincide con lo que lista (3): la paginacion no deja huecos', $aud->count($f2) === 3);
    wa_chk('filtrar por el id de marta la trae (2 filas); por el de soporte no trae nada',
        $aud->count($f2 + ['user_id' => 20]) === 2 && $aud->count($f2 + ['user_id' => 22]) === 0);

    // ===========================================================================
    // Parte 4b — La cuenta de un usuario con varias empresas no se toca desde Usuarios ni Roles
    // ===========================================================================
    echo "\n== Parte 4b: userModel y RoleModel protegen la cuenta de quien entra a mas de una empresa ==\n";
    require_once __DIR__ . '/../src/Models/userModel.php';
    $pdoU = $crearMaster();
    $usarMaster($pdoU);
    $usuarios = new userModel();
    $roles = new RoleModel();
    /** Una columna de una fila de users. */
    $campo = static fn(PDO $p, int $id, string $col): mixed => $p->query("SELECT {$col} FROM users WHERE id = {$id}")->fetchColumn();
    $msgUsuario = ['error', AccesoGlobal::MSG_USUARIO_MULTIEMPRESA, 403];
    $msgRol = ['error', AccesoGlobal::MSG_ROL_MULTIEMPRESA, 403];

    $r = $usuarios->updateUser(1, 20, ['name' => 'Otro'], 99);
    wa_chk('otro usuario NO le cambia el nombre a marta -> 403 con el texto de la cuenta protegida, y el nombre sigue igual',
        $r === $msgUsuario && $campo($pdoU, 20, 'name') === 'Marta', [$r, $campo($pdoU, 20, 'name')]);
    $claveMarta = $campo($pdoU, 20, 'password');
    $r = $usuarios->updateUser(1, 20, ['password' => 'nueva-clave-1'], 21);
    wa_chk('ni otro usuario de su empresa le cambia la clave -> el mismo 403, y el hash no cambia',
        $r === $msgUsuario && $campo($pdoU, 20, 'password') === $claveMarta, $r);
    $r = $usuarios->updateUser(1, 20, ['name' => 'Marta B'], 20);
    wa_chk('marta si se cambia su nombre ella misma', $r === ['success', null] && $campo($pdoU, 20, 'name') === 'Marta B', $r);
    $r = $usuarios->updateUser(1, 20, ['role' => 'user'], 20);
    wa_chk('ni ella se cambia el rol -> 403 con el texto del cambio de rol, y el rol sigue admin',
        $r === $msgRol && $campo($pdoU, 20, 'role') === 'admin', [$r, $campo($pdoU, 20, 'role')]);
    $r = $usuarios->updateUser(1, 20, ['name' => 'Marta C', 'role' => 'admin'], 20);
    wa_chk('...pero si manda el mismo rol que ya tiene (el formulario lo manda siempre), se guarda el resto',
        $r === ['success', null] && $campo($pdoU, 20, 'name') === 'Marta C', $r);
    $r = $usuarios->deleteUser(1, 20);
    wa_chk('borrar a marta -> 403 con el texto de la cuenta protegida, y la fila sigue',
        $r === $msgUsuario && (int) $pdoU->query('SELECT COUNT(*) FROM users WHERE id = 20')->fetchColumn() === 1, $r);
    $r = $roles->assignUserRole(1, 20, 'user');
    wa_chk('cambiarle el rol por /api/roles/assign -> 403 con el texto del cambio de rol, y el rol sigue admin',
        $r === $msgRol && $campo($pdoU, 20, 'role') === 'admin', [$r, $campo($pdoU, 20, 'role')]);

    $r = $usuarios->updateUser(1, 21, ['name' => 'Pedro B'], 20);
    wa_chk('pedro (sin empresas extra) se edita como siempre', $r === ['success', null] && $campo($pdoU, 21, 'name') === 'Pedro B', $r);
    $r = $roles->assignUserRole(1, 21, 'admin');
    wa_chk('...y se le cambia el rol como siempre', $r === ['success', null] && $campo($pdoU, 21, 'role') === 'admin', $r);
    $roles->assignUserRole(1, 21, 'user');

    $r = $usuarios->updateUser(1, 22, ['name' => 'X'], 99);
    wa_chk('el usuario de soporte sigue con su propio texto, no el nuevo',
        $r === ['error', AccesoGlobal::MSG_USUARIO_SOPORTE, 403], $r);
    $pdoU->exec('INSERT INTO user_tenants (user_id, tenant_id) VALUES (22, 2)');
    $r = $usuarios->updateUser(1, 22, ['name' => 'X'], 99);
    $rRol = $roles->assignUserRole(1, 22, 'user');
    wa_chk('con las dos cosas (soporte y una fila en user_tenants) gana el texto de soporte, en usuarios y en roles',
        $r === ['error', AccesoGlobal::MSG_USUARIO_SOPORTE, 403] && $rRol === ['error', AccesoGlobal::MSG_ROL_SOPORTE, 403], [$r, $rRol]);
    $pdoU->exec('DELETE FROM user_tenants WHERE user_id = 22');

    // Master sin la tabla: sin la 028 nadie es miembro y no hay nada que proteger.
    $pdoU2 = $crearMaster(false);
    $usarMaster($pdoU2);
    $r = (new userModel())->updateUser(1, 20, ['name' => 'Otro'], 99);
    wa_chk('sin la tabla (master sin la 028): se edita a marta como a cualquiera, sin fallar',
        $r === ['success', null] && $campo($pdoU2, 20, 'name') === 'Otro', $r);
    $usarMaster($pdo);
}

// ===========================================================================
// Parte 4a — El cableado de authController (leyendo el fuente, sin base)
// ===========================================================================
// Las Partes 2 y 3 prueban los modelos. Esto fija que el controller use lo nuevo: si alguien lo quita, los modelos siguen en verde
// y un usuario con varias empresas vuelve a recibir 403 en la lista del selector o deja sesiones abiertas al cerrar sesion.
echo "\n== Parte 4a: el cableado de authController (fuente) ==\n";
$fuenteAuth = $leer('src/Controllers/authController.php');
$funcion = static function (string $fuente, string $nombre): string {
    return preg_match('/function ' . $nombre . '\(.*?\n}\n/s', $fuente, $m) === 1 ? $m[0] : '';
};
$listar = $funcion($fuenteAuth, 'authListarEmpresas');
$cambio = $funcion($fuenteAuth, 'authCambiarEmpresa');
wa_chk('se encontraron authListarEmpresas y authCambiarEmpresa', $listar !== '' && $cambio !== '');
wa_chk('GET /api/auth/empresas lista con empresasDelUsuario (soporte y miembros) y ya no con empresasAccesoGlobal',
    str_contains($listar, '$authModel->empresasDelUsuario((int) $v[\'user_id\'])') && !str_contains($listar, 'empresasAccesoGlobal('));
wa_chk('...y sigue respondiendo 403 SIN_ACCESO_GLOBAL cuando el modelo da null',
    preg_match('/if \(\$empresas === null\) \{\s*http_response_code\(403\);[^}]*CODIGO_SIN_ACCESO/', $listar) === 1);
wa_chk('Cerrar sesion con {todas:true} cierra todas las sesiones de quien tiene acceso a otras empresas (soporte o miembro)',
    preg_match('/!empty\(\$_POST->todas\)[^;]*tieneAccesoOtrasEmpresas\(\$userIdSalida\)\)\s*\{\s*\$otras = \$authModel->cerrarTodasLasSesiones\(\$userIdSalida\);/s', $fuenteAuth) === 1);
wa_chk('...y su bitacora distingue la de soporte («Cierre de sesion de soporte: ...») de la de un miembro («Cierre de sesion: ...»)',
    str_contains($fuenteAuth, "\$soporteSalida ? 'Cierre de sesion de soporte: token revocado y ' : 'Cierre de sesion: token revocado y '"));
wa_chk('authCambiarEmpresa: $soporte sale del modelo y, si este no lo dice, se trata como soporte (lo que menos revela)',
    str_contains($cambio, '$soporte = ($r[2][\'soporte\'] ?? true) === true;'));
wa_chk('...el origen (old_values) solo se anota para soporte que viene de su propia empresa',
    preg_match('/\'old_values\'\s*=> \$soporte && \$desdePropia \? \[\'tenant_id\' => \$desde\] : null/', $cambio) === 1);
wa_chk('...la descripcion de un usuario con varias empresas es «Entró a esta empresa desde otra de sus empresas.» (no nombra la de origen)',
    preg_match('/\'description\'\s*=> !\$soporte\s*\?\s*\'Entró a esta empresa desde otra de sus empresas\.\'/', $cambio) === 1);
wa_chk('...y las dos de soporte (con y sin el nombre de su empresa) no cambian',
    str_contains($cambio, "'Soporte (acceso global) entró a esta empresa desde ' . \$nombreOrigen . '.'")
    && str_contains($cambio, "'Soporte (acceso global) entró a esta empresa.'"));

// ===========================================================================
// Parte 4c — La documentacion que el operador usa para dar y quitar el acceso
// ===========================================================================
// El SQL de «Dar el acceso» es lo que se corre en la master de produccion: si el texto pierde la guarda de
// disponibilidad o el DELETE, el operador dara un acceso que la API no honra o no podra quitarlo a tiempo.
echo "\n== Parte 4c: docs/modules/acceso-global.md, auditoria.md y README ==\n";
$docAcceso = $leer('docs/modules/acceso-global.md');
$docAuditoria = $leer('docs/modules/auditoria.md');
$docReadme = $leer('docs/README.md');
// Solo la seccion nueva: «Cobros de tenants» o «12 horas» ya salen en el texto de soporte y pasarian en vacio.
$iniSeccion = strpos($docAcceso, '## Usuario con varias empresas (`user_tenants`)');
$seccion = '';
if ($iniSeccion !== false) {
    $finSeccion = strpos($docAcceso, "\n## ", $iniSeccion + 1);
    $seccion = $finSeccion === false ? substr($docAcceso, $iniSeccion) : substr($docAcceso, $iniSeccion, $finSeccion - $iniSeccion);
}
wa_chk('acceso-global.md tiene la seccion «Usuario con varias empresas (`user_tenants`)»', $seccion !== '');
// El texto que se lee, sin los saltos de linea ni la sangria con que esta partido en el archivo: una frase
// partida en dos renglones sigue siendo la misma frase.
$plana = preg_replace('/\s+/u', ' ', $seccion);
wa_chk('...explica que entra a mas de una empresa con un solo login y que no es soporte',
    str_contains($plana, 'entra a más de una empresa') && str_contains($plana, 'no es soporte'));
wa_chk('...compara con soporte: Cobros de tenants, bitacora oculta, etiqueta «Soporte», lista de empresas, 12 h y proteccion de la cuenta',
    str_contains($plana, 'Cobros de tenants') && str_contains($plana, 'etiqueta «Soporte»')
    && str_contains($plana, 'bitácora oculta') && str_contains($plana, '12 horas')
    && str_contains($plana, 'Lista de empresas') && str_contains($plana, 'Cuenta protegida'));
wa_chk('...dice que el login y /me traen `multiempresa` (y `empresa`) para ese usuario',
    str_contains($plana, '`multiempresa: true`') && str_contains($plana, '`empresa: {id, nombre, rnc, ambiente, propia}`'));
wa_chk('...documenta la cuenta protegida con los dos textos del servidor',
    str_contains($plana, AccesoGlobal::MSG_USUARIO_MULTIEMPRESA) && str_contains($plana, AccesoGlobal::MSG_ROL_MULTIEMPRESA));
wa_chk('...documenta el texto exacto de la bitacora de la entrada y que esa fila SI la ve el administrador de la empresa',
    str_contains($plana, 'Entró a esta empresa desde otra de sus empresas.') && str_contains($plana, 'sí la ve'));
wa_chk('«Dar el acceso» trae el INSERT INTO user_tenants ... SELECT',
    preg_match('/INSERT INTO user_tenants \(user_id, tenant_id\)\s*SELECT/', $seccion) === 1);
wa_chk('...con la guarda de disponibilidad (app, activa, no solo Express) y que no sea la propia empresa',
    str_contains($seccion, "t.tipo = 'app'") && str_contains($seccion, 't.activo = 1')
    && str_contains($seccion, "t.edicion <> 'express'") && str_contains($seccion, 'u.tenant_id <> t.id'));
wa_chk('...y las consultas previas de solo lectura: que el rol exista en la empresa extra y los permisos de las dos',
    str_contains($seccion, 'JOIN roles r') && str_contains($seccion, 'role_permissions'));
// Revision final: «Dar el acceso» es lo que corre el operador en produccion y tiene que decir lo de la clave y las sesiones previas.
$iniDar = strpos($seccion, '### Dar el acceso');
$iniQuitar = strpos($seccion, '### Quitar el acceso');
$dar = ($iniDar !== false && $iniQuitar !== false && $iniQuitar > $iniDar) ? substr($seccion, $iniDar, $iniQuitar - $iniDar) : '';
$darPlano = preg_replace('/\s+/u', ' ', $dar);
wa_chk('«Dar el acceso» avisa que quien conoce la clave entra con ella a las otras empresas y que se cambia (o se restablece) ANTES de dar el acceso',
    mb_stripos($darPlano, 'conoce la clave') !== false && mb_stripos($darPlano, 'antes de dar el acceso') !== false, $darPlano);
wa_chk('...y cierra las sesiones que el usuario ya tenia abiertas (UPDATE api_tokens de todas sus sesiones, dentro de «Dar el acceso»)',
    preg_match("/UPDATE api_tokens t JOIN users u ON u\\.id = t\\.user_id SET t\\.is_active = 0\\s+WHERE u\\.username = '<usuario>' AND t\\.is_active = 1;/", $dar) === 1);
wa_chk('«Cuenta protegida» dice que un usuario cuyo rol no incluye el modulo `users` no puede cambiarse la clave desde la app',
    mb_stripos($plana, 'no incluye el módulo `users`') !== false);
wa_chk('«Quitar el acceso» trae el DELETE FROM user_tenants, el UPDATE api_tokens y los equipos del POS',
    str_contains($seccion, 'DELETE FROM user_tenants') && str_contains($seccion, 'UPDATE api_tokens')
    && str_contains($seccion, 'pos_equipos'));
wa_chk('...el orden de despliegue pone la master 028 antes que el API, la web y el acceso',
    preg_match('/Master 028.*API.*Web.*dar el acceso/siu', $seccion) === 1);
wa_chk('...y la lista de limites avisa que no sale en Usuarios de la empresa extra y que un rol con otro nombre queda sin permisos',
    mb_stripos($plana, 'no aparece en la pantalla Usuarios') !== false && mb_stripos($plana, 'sin permisos') !== false);
$iniPruebas = strpos($docAcceso, "\n## Pruebas");
wa_chk('...y la seccion «Pruebas» nombra esta suite',
    $iniPruebas !== false && str_contains(substr($docAcceso, $iniPruebas), 'tools/test_acceso_multiempresa.php'));
wa_chk('el aviso del principio de acceso-global.md manda a la seccion nueva',
    str_contains($docAcceso, '(#usuario-con-varias-empresas-user_tenants)'));
$filaCambio = '';
foreach (explode("\n", $docAuditoria) as $l) {
    if (str_starts_with($l, '| `CAMBIO_EMPRESA`')) {
        $filaCambio = $l;
    }
}
wa_chk('auditoria.md: la fila de CAMBIO_EMPRESA dice que tambien la deja un usuario con varias empresas y que su administrador SI la ve',
    $filaCambio !== '' && str_contains($filaCambio, 'usuario con varias empresas') && str_contains($filaCambio, '**sí la ve**'));
$filaReadme = '';
foreach (explode("\n", $docReadme) as $l) {
    if (str_contains($l, '[modules/acceso-global.md]')) {
        $filaReadme = $l;
    }
}
wa_chk('README.md: la fila de acceso-global.md menciona «varias empresas»',
    $filaReadme !== '' && str_contains($filaReadme, 'varias empresas'));

wa_fin();
