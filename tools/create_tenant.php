<?php
/**
 * create_tenant.php — Onboarding CLI para un cliente (tenant) nuevo.
 *
 * Dos tipos (--tipo):
 *  - app          : DB-per-tenant. Crea DB, aplica tenant_schema.sql (esquema
 *                   completo consolidado), configura emisor_config, opcionalmente
 *                   crea usuario admin. (default)
 *  - integracion  : SIN DB propia. Solo registra key+secret + cert para firmar.
 *                   Los e-CF generados se guardan en gratex_master.ecf_integracion_backup.
 *                   El cliente manda el eNCF en el JSON y maneja sus facturas en su sistema.
 *
 * Imprime API KEY + API SECRET (el secret se muestra UNA sola vez).
 * Ver: docs/architecture.md
 *
 * Uso integracion (PowerShell):
 *   php tools/create_tenant.php --tipo=integracion `
 *     --nombre="Cliente A SRL" --rnc=131111111 `
 *     --cert-path=ruta/al/cert.p12 --cert-pass=claveCert [--ambiente=certecf]
 *
 * --ambiente: certecf | ecf | testecf | sandbox. Sin el flag, integracion arranca en
 * certecf (mientras certifica) y app conserva ecf. Desde la web es obligatorio elegirlo.
 * sandbox (solo integracion): el cliente prueba la API ANTES de certificarse; el XML se
 * firma con un cert descartable, nada va a la DGII y no hay .p12 (--cert-pass opcional).
 * Para pasar a certecf: docs/api/integracion.md#sandbox.
 *
 * Cliente con VARIAS empresas (una sola credencial para todas, --grupo):
 *   # 1a empresa: inicia el grupo (queda agrupada consigo misma)
 *   php tools/create_tenant.php --tipo=integracion --grupo=self `
 *     --nombre="Empresa 1" --rnc=131111111 --cert-path=e1.p12 --cert-pass=...
 *   # -> imprime tenant_id, p.ej. 7. Esa es la credencial que usa el cliente.
 *
 *   # 2a..Na: se unen al grupo 7 (cada una con SU cert; comparten credencial)
 *   php tools/create_tenant.php --tipo=integracion --grupo=7 `
 *     --nombre="Empresa 2" --rnc=131111112 --cert-path=e2.p12 --cert-pass=...
 *
 * El cliente manda siempre la credencial del grupo y elige la empresa por RNC
 * (emisor.rnc al emitir, rnc_comprador al aprobar, ?rnc= al consultar).
 * Agrupa SOLO empresas del mismo cliente: comparten credencial.
 *
 * Uso app:
 *   php tools/create_tenant.php --tipo=app `
 *     --nombre="Cliente B SRL" --rnc=132222222 `
 *     --db-name=tenant_clienteB --db-user=clienteB_user --db-pass=secreto `
 *     --razon-social="CLIENTE B SRL" --direccion="Av. X #1" [--telefono=809-555-1234] `
 *     [--admin-email=admin@b.com --admin-pass=clave1234 --admin-name="Admin B" --admin-username=admin_b] `
 *     [--cert-path=... --cert-pass=...] [--ambiente=certecf] [--db-host=localhost] [--skip-create-db] `
 *     [--edicion=completa | --edicion=express --tipos-ecf=45[,31,32,33]]
 *
 * App sin --cert-path (el .p12 llega despues): el alta deja tenants.cert_path apuntando a
 * <CERT_DIR>/<rnc>/cert.p12 SIN archivo, para que no firme con el cert global del .env
 * (el de Gratex). El .p12 se carga luego con tools/set_tenant_cert.php.
 *
 * --telefono (solo app): el telefono del emisor (emisor_config.telefono), con el formato 999-999-9999.
 * Sin el flag queda como lo deja el esquema (vacio).
 *
 * Edicion (solo tipo app). Sin --edicion la empresa nace ambas, es decir con la app completa Y con
 * Fiscalpoint Express (desde 2026-12-01): el alta es la de siempre y al final, ya con sus roles y su
 * usuario admin, se pasa a ambas con los tipos 31, 32 y 45 y todos los modulos (la app completa no
 * cambia: solo las peticiones con la cabecera de Express traen sus limites). El alta por la web nace
 * ambas tambien. --tipos-ecf sin --edicion cambia esos tipos y --edicion=completa es la salida: la
 * empresa nace sin Express. Esa conversion no decide la salida: si falla (la master sin la migracion
 * 017, una caida) la empresa queda completa como antes, con su API KEY y su API SECRET, y el alta dice
 * el comando de tools/tenant_edicion.php para darle Express.
 *
 * Fiscalpoint Express (--edicion=express --tipos-ecf=..., solo CLI y solo tipo app: el envoltorio web
 * no las acepta). El alta nace completa, como siempre, y al final, ya con sus roles y su usuario admin,
 * se convierte con el mismo preflight de tools/tenant_edicion.php (tools/express_edicion_lib.php).
 * --tipos-ecf son los tipos de venta que la empresa emite (31, 32, 45 y, opcional, el 33; el 34 se
 * deriva solo) y se escriben exactos: un tipo mal escrito se rechaza. Piden la migracion master 015
 * (db/master_migrations/015_tenants_edicion.sql): sin ella la herramienta falla ANTES de crear nada.
 *   - Una sola orden termina bien con un --cert-path y un --cert-pass validos y sin vencer,
 *     --direccion, --telefono y --ambiente=testecf. En ecf una empresa nueva todavia no tiene los
 *     rangos autorizados por la DGII, asi que ahi son dos pasos: crearla y despues
 *       php tools/tenant_edicion.php --tenant=ID --edicion=express --tipos=45 [--apply]
 *   - La conversion deja en blanco la credencial de integracion: el resumen no imprime API KEY ni
 *     API SECRET.
 *   - --grupo no se combina con --edicion=express (sale con 1 antes de crear nada): la credencial de
 *     integracion de cualquier empresa de un grupo actua por las demas sin pasar por los limites de
 *     Express. Una empresa de un grupo tampoco se convierte despues (el preflight la rechaza).
 *   - Si el preflight rechaza algo no cambia nada: la empresa queda creada como completa, el resumen
 *     sale como siempre y la herramienta termina con 3.
 *
 * Salida: 0 hecho, 1 error de uso o de ejecucion, 3 la empresa quedo creada pero el preflight de
 * Express la rechazo.
 *
 * MySQL admin (privilegio CREATE DATABASE, solo tipo app): ADMIN_DB_USER/PASS del
 * .env, o si faltan MASTER_DB_USER/PASS. En hosting compartido usar --skip-create-db.
 */

require_once __DIR__ . '/../src/MasterDatabase.php';
require_once __DIR__ . '/../src/TenantResolver.php';
require_once __DIR__ . '/../src/Utils/TokenGenerator.php';

// .env primero: el token de onboarding para el navegador vive en ONBOARD_TOKEN
// del entorno, nunca hardcodeado en el repo.
loadEnvFile(__DIR__ . '/../.env');

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    $onboardToken = (string) (getenv('ONBOARD_TOKEN') ?: ($_ENV['ONBOARD_TOKEN'] ?? ''));
    if ($onboardToken === '') {
        http_response_code(403);
        exit("ONBOARD_TOKEN no configurado en el .env del server.\n");
    }
    if (!hash_equals($onboardToken, (string) ($_REQUEST['token'] ?? ''))) {
        http_response_code(403);
        exit("Token invalido. Use ?token=...\n");
    }
}

// --- Parametros: CLI (--flag) o navegador (?param) ---------------------------
if ($isCli) {
    $opts = getopt('', [
        'tipo::',
        'nombre:', 'rnc:',
        'db-name::', 'db-user::', 'db-pass::', 'db-host::', 'db-port::',
        'razon-social::', 'direccion::', 'ambiente::', 'grupo::',
        'cert-path::', 'cert-pass::',
        'webhook-url::', 'webhook-secret::',
        'admin-email::', 'admin-pass::', 'admin-name::', 'admin-username::',
        'edicion::', 'tipos-ecf::', 'telefono::',
        'skip-create-db',
    ]);
} else {
    $opts = $_REQUEST; // GET o POST (usa POST para cert-pass y no exponerlo en logs)
    unset($opts['token']); // no es parametro de tenant
    // Fiscalpoint Express y --telefono son solo de linea de comandos (el envoltorio web no se extiende):
    // un ?edicion=express en la URL no se acepta.
    unset($opts['edicion'], $opts['tipos-ecf'], $opts['telefono']);
}

$tipo = strtolower((string) ($opts['tipo'] ?? 'app'));
if (!in_array($tipo, ['app', 'integracion'], true)) {
    fail("--tipo invalido: '{$tipo}'. Use 'app' o 'integracion'.");
}

// Fiscalpoint Express y telefono (solo CLI, solo tipo app): --edicion, --tipos-ecf y --telefono. Se juzgan aqui,
// antes de los argumentos requeridos, del certificado y de abrir ninguna conexion: un error de uso no puede dejar
// una base creada ni un tenant a medias. getopt ignora lo que no conoce, asi que cada bandera se juzga por lo que
// de verdad llego (una repetida llega como arreglo y una sin valor, como false).
// Sin --edicion una empresa app nace ambas (la app completa Y Express, 2026-12-01), tambien la que se da de alta por la web (que nunca trae --edicion).
// --edicion=completa la deja sin Express y --edicion=express solo con Express. Una integracion no tiene ni la app ni Express.
$ambasPorDefecto = $tipo === 'app' && !isset($opts['edicion']);
$expressPedido = false; // --edicion=express: al terminar el alta, el tenant se convierte a Express (antes del resumen)
$tiposEcf = $ambasPorDefecto ? ['31', '32', '45'] : []; // los tipos de venta: los de --tipos-ecf, o con la edicion ambas por defecto el 31, el 32 y el 45
$telefono = null;       // --telefono, ya validado: se escribe en emisor_config.telefono
if (isset($opts['edicion']) || isset($opts['tipos-ecf']) || isset($opts['telefono'])) {
    // Los tipos permitidos, las columnas de la migracion 015 y como nombrar lo que el operador tecleo salen de la
    // biblioteca del preflight. Se carga solo cuando llega una de estas banderas: el alta de siempre y la web no
    // cargan nada nuevo.
    require_once __DIR__ . '/express_edicion_lib.php';
    foreach (['edicion', 'tipos-ecf', 'telefono'] as $opcion) {
        if (!isset($opts[$opcion])) {
            continue;
        }
        if (is_array($opts[$opcion])) {
            fail("--{$opcion} esta repetido: se da una sola vez.");
        }
        if ($tipo !== 'app') {
            fail("--{$opcion} es solo para tenants tipo app (este es tipo '{$tipo}').");
        }
    }
    if (isset($opts['edicion'])) {
        $edicionArg = (string) $opts['edicion'];
        if (!in_array($edicionArg, ['express', 'completa'], true)) {
            fail('--edicion invalida: ' . express_preflight_nombrar([$edicionArg])
                . '. Use express (solo Fiscalpoint Express) o completa (sin Express), en minusculas; sin la bandera la empresa nace ambas (la app completa y Express).');
        }
        $expressPedido = $edicionArg === 'express';
    }
    if ($expressPedido) {
        // Una empresa Express no puede estar en un grupo (revision final): la credencial de integracion de cualquier empresa de un grupo actua por las demas
        // (TenantResolver::switchToSibling) sin pasar por las rutas, los modulos ni los tipos de Express, y la conversion deja en blanco la de esta, que en la cabeza
        // de un grupo (--grupo=self) es la que el cliente usa para todas. Se juzga aqui, antes de crear nada: el preflight del final la rechazaria igual (item
        // grupo), pero para entonces la base y el tenant ya existirian. Un --grupo vacio o sin valor no pide ningun grupo (como mas abajo); repetido, si.
        $grupoPedido = $opts['grupo'] ?? null;
        if (is_array($grupoPedido) || trim((string) $grupoPedido) !== '') {
            fail('--grupo no va con --edicion=express: una empresa Express no puede estar en un grupo de empresas (la credencial de integracion de cualquier empresa del grupo'
                . ' actua por las demas sin pasar por las rutas, los modulos ni los tipos de Express). Crea la empresa sin --grupo.');
        }
        if (!isset($opts['tipos-ecf'])) {
            fail('--edicion=express requiere --tipos-ecf=45[,31,32,33]: los tipos de venta que la empresa emite.');
        }
    }
    if ($expressPedido || ($ambasPorDefecto && isset($opts['tipos-ecf']))) {
        // Los tipos de venta se juzgan igual para Express y para la edicion ambas por defecto: son los mismos que Express vende.
        $tiposEcf = TenantEntitlements::csv((string) $opts['tipos-ecf']);
        if ($tiposEcf === []) {
            fail('--tipos-ecf no trae ningun tipo (por ejemplo --tipos-ecf=45 o --tipos-ecf=45,31).');
        }
        $tiposPermitidos = express_preflight_tipos_permitidos();
        $tiposFuera = array_values(array_diff($tiposEcf, $tiposPermitidos));
        if ($tiposFuera !== []) {
            fail('--tipos-ecf trae tipos que Express no vende: ' . express_preflight_nombrar($tiposFuera)
                . '. Se piden solo ' . implode(', ', $tiposPermitidos)
                . ' (el 34, la nota de credito, se deriva solo; el 33 es opcional).');
        }
    } elseif (isset($opts['tipos-ecf'])) {
        fail('--tipos-ecf no va con --edicion=completa: sin Express los tipos de venta no se usan.');
    }
    if (isset($opts['telefono'])) {
        $telefono = (string) $opts['telefono'];
        if (preg_match('/^\d{3}-\d{3}-\d{4}$/D', $telefono) !== 1) {
            fail('--telefono invalido: ' . express_preflight_nombrar([$telefono])
                . '. El formato es 809-555-1234 (tres digitos, guion, tres digitos, guion y cuatro digitos).');
        }
    }
}

// Sandbox (solo integracion): firma con un cert descartable, asi que no pide .p12.
$esSandbox = $tipo === 'integracion'
    && strtolower(trim((string) ($opts['ambiente'] ?? ''))) === 'sandbox';

// Requeridos comunes + por tipo
$required = ['nombre', 'rnc'];
if ($tipo === 'app') {
    $required = array_merge($required, ['db-name', 'db-user', 'db-pass']);
} elseif (!$esSandbox) { // integracion: cert obligatorio para poder firmar
    $required = array_merge($required, ['cert-pass']);
}
$missing = array_filter($required, fn($k) => !isset($opts[$k]) || $opts[$k] === '');
if ($missing) {
    fail('Faltan argumentos requeridos para tipo ' . $tipo . ': --' . implode(', --', $missing));
}

$nombre       = (string) $opts['nombre'];
$rnc          = preg_replace('/\D/', '', (string) $opts['rnc']); // solo digitos
$certPass     = isset($opts['cert-pass']) ? (string) $opts['cert-pass'] : null;

// Ambiente. Sin el parametro (CLI), integracion arranca en certecf: todo tenant
// certifica antes de producir, y un default ecf hacia que el set de pruebas DGII
// saliera como facturas fiscales reales. App conserva su default historico (ecf).
// La web (onboard.html) lo manda siempre: un vacio es un error, no un default.
if (isset($opts['ambiente'])) {
    $ambiente = strtolower(trim((string) $opts['ambiente']));
    if ($ambiente === '') {
        fail('Falta el ambiente: elija certecf (mientras certifica) o ecf (produccion, ya certificada).');
    }
} else {
    $ambiente = $tipo === 'integracion' ? 'certecf' : 'ecf';
}
if (!in_array($ambiente, ['certecf', 'ecf', 'testecf', 'sandbox'], true)) {
    fail("Ambiente invalido: '{$ambiente}'. Use certecf, ecf, testecf o sandbox (solo integracion).");
}
if ($ambiente === 'sandbox' && $tipo !== 'integracion') {
    // Un tenant app con ambiente sandbox mandaria sus llamadas a una URL de la DGII
    // que no existe: el sandbox solo esta implementado en la ruta de integracion.
    fail("El ambiente sandbox es solo para tenants tipo integracion.");
}

// Grupo de empresas (opcional): un cliente con varios RNC usa UNA credencial
// para todos. Se pasa el id del tenant "cabeza" del grupo; para la primera
// empresa se usa --grupo=self y el tenant queda agrupado consigo mismo (su
// propio id), de modo que las siguientes puedan unirsele. Ver migracion 008.
$grupoArg = isset($opts['grupo']) ? trim((string) $opts['grupo']) : '';
$grupoSelf = strtolower($grupoArg) === 'self';
$grupoId = null;
if ($grupoArg !== '' && !$grupoSelf) {
    if (!ctype_digit($grupoArg) || (int) $grupoArg < 1) {
        fail("--grupo invalido: '{$grupoArg}'. Use el id del tenant cabeza del grupo, o 'self' para iniciar uno.");
    }
    $grupoId = (int) $grupoArg;
}

// Cert: archivo subido (web, $_FILES['cert']) o ruta en el server (cert-path).
$certUploadTmp = (!$isCli && isset($_FILES['cert']) && is_array($_FILES['cert'])
    && ($_FILES['cert']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK)
    ? $_FILES['cert']['tmp_name'] : null;
$certIsUpload = $certUploadTmp !== null;
$certPathArg  = $certIsUpload ? $certUploadTmp : (isset($opts['cert-path']) ? (string) $opts['cert-path'] : null);
if ($tipo === 'integracion' && !$esSandbox && ($certPathArg === null || $certPathArg === '')) {
    fail('Integracion requiere el certificado .p12 (sube el archivo o pasa cert-path).');
}

// Webhook (opcional, integracion): si se da URL sin secret, generamos uno.
$webhookUrl    = isset($opts['webhook-url']) ? (string) $opts['webhook-url'] : null;
$webhookSecret = isset($opts['webhook-secret']) ? (string) $opts['webhook-secret'] : null;
if ($webhookUrl !== null && $webhookUrl !== '' && ($webhookSecret === null || $webhookSecret === '')) {
    $webhookSecret = TokenGenerator::generateApiToken(48);
}

// Solo aplican a tipo app
$dbName       = isset($opts['db-name']) ? (string) $opts['db-name'] : null;
$dbUser       = isset($opts['db-user']) ? (string) $opts['db-user'] : null;
$dbPass       = isset($opts['db-pass']) ? (string) $opts['db-pass'] : null;
$dbHost       = (string) ($opts['db-host'] ?? 'localhost');
$dbPort       = (string) ($opts['db-port'] ?? '3306');
$razonSocial  = (string) ($opts['razon-social'] ?? $nombre);
$direccion    = (string) ($opts['direccion'] ?? 'N/D');
$skipCreateDb = isset($opts['skip-create-db']);

// Usuario admin (solo app, opcional). Si se pasa uno, se exigen los cuatro.
$adminEmail = isset($opts['admin-email']) ? (string) $opts['admin-email'] : null;
$adminPass  = isset($opts['admin-pass']) ? (string) $opts['admin-pass'] : null;
$adminName  = isset($opts['admin-name']) ? (string) $opts['admin-name'] : null;
$adminUser  = isset($opts['admin-username']) ? (string) $opts['admin-username'] : null;
$createAdmin = $tipo === 'app'
    && ($adminEmail !== null || $adminPass !== null || $adminName !== null || $adminUser !== null);

if (!preg_match('/^\d{9,11}$/', $rnc)) {
    fail("RNC invalido (esperado 9-11 digitos): {$rnc}");
}
if ($createAdmin) {
    if (in_array(null, [$adminEmail, $adminPass, $adminName, $adminUser], true)) {
        fail('Para crear usuario admin se requieren los 4: --admin-email --admin-pass --admin-name --admin-username');
    }
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        fail("admin-email invalido: {$adminEmail}");
    }
}

echo "== Onboarding tenant ({$tipo}): {$nombre} (RNC {$rnc}) ==\n";
echo "   ambiente: {$ambiente}" . ($ambiente === 'ecf' ? ' (PRODUCCION)' : '')
    . ($ambiente === 'sandbox' ? ' (simulado: nada va a la DGII)' : '') . "\n";

// =============================================================================
// Pre-flight: choques contra los UNIQUE del master ANTES de crear nada. Sin
// esto el fallo salta a mitad de camino (schema ya aplicado, tenant ya
// insertado) y deja el onboarding a medias. Mismos chequeos que
// public/create_user.php.
// =============================================================================
$masterPdo = MasterDatabase::getInstance()->getConnection();

$chk = $masterPdo->prepare('SELECT id, nombre FROM tenants WHERE rnc = :rnc LIMIT 1');
$chk->execute([':rnc' => $rnc]);
if ($dup = $chk->fetch()) {
    fail("Ya existe un tenant con RNC {$rnc}: #{$dup['id']} '{$dup['nombre']}' (tenants.rnc es UNIQUE)."
        . PHP_EOL . "   Para agregarle usuarios usa public/create_user.php; para rehacerlo, borra ese tenant primero.");
}

// La columna grupo_id la agrega la migracion master 008. Si el server aun no la
// tiene, el alta normal debe seguir funcionando igual que siempre: solo se exige
// la migracion cuando de verdad se pide un grupo. Asi el codigo puede desplegarse
// antes que la migracion sin romper nada.
$tieneColumnaGrupo = (bool) $masterPdo
    ->query("SHOW COLUMNS FROM tenants LIKE 'grupo_id'")
    ->fetch();
if (!$tieneColumnaGrupo && ($grupoId !== null || $grupoSelf)) {
    fail('--grupo requiere la migracion master 008 (db/master_migrations/008_add_tenant_grupo.sql).'
        . PHP_EOL . '   La columna tenants.grupo_id todavia no existe en esta base. Aplicala y reintenta.');
}

// --edicion=express: al terminar el alta, la conversion escribe las cuatro columnas de la migracion master 015.
// Sin ellas se rechaza aqui, ANTES de crear la base y el tenant (despues quedaria un tenant a medias). Solo se
// consulta cuando se pidio Express: el alta de siempre no hace ninguna consulta mas.
if ($expressPedido) {
    $faltan014 = array_values(array_diff(
        EXPRESS_COLUMNAS_VERIFICADAS,
        array_column($masterPdo->query('SHOW COLUMNS FROM tenants')->fetchAll(PDO::FETCH_ASSOC), 'Field')
    ));
    if ($faltan014 !== []) {
        fail('--edicion=express requiere la migracion master 015 (db/master_migrations/015_tenants_edicion.sql).'
            . PHP_EOL . '   Faltan en tenants: ' . implode(', ', $faltan014) . '. Aplicala en la master y reintenta.');
    }
}

// Grupo: la cabeza debe existir, estar activa y ser del MISMO tipo (una
// credencial de integracion no puede cubrir un tenant app, y viceversa).
if ($grupoId !== null) {
    $chk = $masterPdo->prepare(
        'SELECT id, nombre, rnc, tipo, grupo_id FROM tenants WHERE id = :id AND activo = 1 LIMIT 1'
    );
    $chk->execute([':id' => $grupoId]);
    $cabeza = $chk->fetch();
    if (!$cabeza) {
        fail("--grupo={$grupoId}: no existe un tenant activo con ese id.");
    }
    if ((string) $cabeza['tipo'] !== $tipo) {
        fail("--grupo={$grupoId}: el tenant cabeza '{$cabeza['nombre']}' es tipo '{$cabeza['tipo']}'"
            . " y este es '{$tipo}'. Un grupo no puede mezclar tipos.");
    }
    if ((int) ($cabeza['grupo_id'] ?? 0) !== $grupoId) {
        // El id es de una HERMANA (ya agrupada bajo otra cabeza): se pide la
        // cabeza. El UPDATE de abajo aqui la sacaria de su grupo y lo partiria.
        if ($cabeza['grupo_id'] !== null) {
            $grupoReal = (int) $cabeza['grupo_id'];
            fail("--grupo={$grupoId}: el tenant #{$grupoId} '{$cabeza['nombre']}' pertenece al grupo #{$grupoReal}."
                . PHP_EOL . "   Use grupo={$grupoReal} (el id de la cabeza del grupo).");
        }
        fail("--grupo={$grupoId}: el tenant #{$grupoId} '{$cabeza['nombre']}' aun no encabeza un grupo."
            . PHP_EOL . "   Agrupalo primero:  UPDATE tenants SET grupo_id = {$grupoId} WHERE id = {$grupoId};"
            . PHP_EOL . "   (o creala con --grupo=self la proxima vez).");
    }
    echo "-> Se unira al grupo #{$grupoId} (cabeza: {$cabeza['nombre']}, RNC {$cabeza['rnc']}).\n";
    echo "   ATENCION: compartiran credencial. Agrupa solo empresas del MISMO cliente.\n";
}

if ($createAdmin) {
    $chk = $masterPdo->prepare('SELECT id, tenant_id FROM users WHERE email = :e LIMIT 1');
    $chk->execute([':e' => $adminEmail]);
    if ($dup = $chk->fetch()) {
        fail("El email '{$adminEmail}' ya esta registrado (users.email es UNIQUE global):"
            . " usuario #{$dup['id']} del tenant {$dup['tenant_id']}.");
    }
    $chk = $masterPdo->prepare('SELECT id, tenant_id FROM users WHERE username = :u LIMIT 1');
    $chk->execute([':u' => $adminUser]);
    if ($dup = $chk->fetch()) {
        fail("El username '{$adminUser}' ya esta en uso (users.username es UNIQUE global):"
            . " usuario #{$dup['id']} del tenant {$dup['tenant_id']}.");
    }
}

// id del cliente de prueba (RNC 131880681) para el wizard de cert; se llena en app.
$certClientId = null;

// =============================================================================
// Tipo APP: crear DB + schema + migrations + emisor_config
// =============================================================================
if ($tipo === 'app') {
    $adminUserDb = getenv('ADMIN_DB_USER') ?: (getenv('MASTER_DB_USER') ?: '');
    $adminPassDb = getenv('ADMIN_DB_PASS') ?: (getenv('MASTER_DB_PASS') ?: '');

    if (!$skipCreateDb) {
        echo "-> Creando base de datos {$dbName} ...\n";
        $adminPdo = new PDO(
            "mysql:host={$dbHost}:{$dbPort};charset=utf8mb4",
            $adminUserDb, $adminPassDb,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $adminPdo->exec(
            "CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
        $adminPdo = null;
    } else {
        echo "-> --skip-create-db: se asume que {$dbName} ya existe.\n";
    }

    $tenantPdo = new PDO(
        "mysql:host={$dbHost}:{$dbPort};dbname={$dbName};charset=utf8mb4",
        $adminUserDb, $adminPassDb,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // tenant_schema.sql es el snapshot COMPLETO (base + migraciones consolidadas);
    // ya no se reproducen las migraciones una por una. Cambios futuros: nueva
    // migracion en db/migrations/ (DBs existentes) + reflejarla en el schema.
    echo "-> Aplicando tenant_schema.sql (esquema completo consolidado) ...\n";
    runSqlFile($tenantPdo, __DIR__ . '/../db/tenant_schema.sql');

    echo "-> Configurando emisor_config ...\n";
    $stmt = $tenantPdo->prepare(
        'UPDATE emisor_config
            SET rnc = :rnc, razon_social = :rs, nombre_comercial = :nc, direccion = :dir
          WHERE id = 1'
    );
    $stmt->execute([':rnc' => $rnc, ':rs' => $razonSocial, ':nc' => $nombre, ':dir' => $direccion]);
    if ($telefono !== null) {
        // El esquema deja el telefono vacio y el preflight de Express lo pide. Va en un UPDATE aparte para que el
        // de arriba, y toda alta sin la bandera, no cambien.
        $tenantPdo->prepare('UPDATE emisor_config SET telefono = :tel WHERE id = 1')->execute([':tel' => $telefono]);
    }

    // Cliente de prueba para certificacion: lo inserta la migracion 004 (RNC 131880681).
    // Su id (autoincrement, varia por tenant) se usa como client_id en el wizard (Fase 2/4).
    try {
        $cstmt = $tenantPdo->query("SELECT id FROM clients WHERE rnc = '131880681' ORDER BY id LIMIT 1");
        $certClientId = $cstmt ? ($cstmt->fetchColumn() ?: null) : null;
    } catch (Throwable $e) {
        $certClientId = null;
    }
}

// =============================================================================
// Certificado (.p12): requerido en integracion, opcional en app
// =============================================================================
$certPathRel = null;
$certIguales = []; // tenants con el mismo certificado; solo para avisar
$certIlegible = false; // este PHP no abre el .p12 con esa clave: la firma va a fallar
$certReservado = false; // app sin .p12: cert_path apunta a donde va a quedar, sin archivo
// Carpeta raiz de certificados, relativa a la raiz del proyecto. Se puede
// sobreescribir con CERT_DIR en el .env cuando el deploy la tiene con otro
// nombre; lo que importa es que coincida con lo que se graba en
// tenants.cert_path (CertResolver lo resuelve desde la raiz).
$certDir = trim((string) (getenv('CERT_DIR') ?: 'certificado_dgii'), '/ ');
if ($certDir === '') {
    $certDir = 'certificado_dgii';
}
if ($certPathArg !== null && $certPathArg !== '') {
    if (!is_file($certPathArg)) {
        fail("cert-path no existe: {$certPathArg}");
    }
    // Respaldo contra el .p12 de la empresa anterior arrastrado en el formulario:
    // se compara contra los cert de los demas tenants ANTES de mover el archivo.
    // Solo avisa: hay casos validos (misma persona delegada para ambos RNC).
    // Por archivo (sha256) Y por certificado: onboard.html re-cifra los .p12
    // legacy y cada conversion sale con otro salt, asi que el mismo certificado
    // convertido dos veces da dos archivos distintos.
    $certHash = (string) hash_file('sha256', $certPathArg);
    $certFp = certFingerprint($certPathArg, $certPass);
    $certIlegible = $certFp === null;
    $certIguales = tenantsConMismoCert($masterPdo, $certHash, $certFp);
    $destDir = __DIR__ . '/../' . $certDir . '/' . $rnc;
    if (!is_dir($destDir) && !mkdir($destDir, 0700, true) && !is_dir($destDir)) {
        fail("No se pudo crear directorio de certificado: {$destDir}" . PHP_EOL
            . "   Crea la carpeta '{$certDir}/' en la raiz del API (o ajusta CERT_DIR en el .env)"
            . " y dale permiso de escritura al usuario de PHP.");
    }
    $dest = $destDir . '/cert.p12';
    $ok = $certIsUpload ? move_uploaded_file($certPathArg, $dest) : copy($certPathArg, $dest);
    if (!$ok) {
        fail("No se pudo guardar el certificado en {$dest}");
    }
    $certPathRel = $certDir . '/' . $rnc . '/cert.p12';
    echo "   certificado guardado en {$certPathRel}\n";
    foreach ($certIguales as $igual) {
        echo PHP_EOL . "!! WARNING: el .p12 es IDENTICO al del tenant #{$igual['id']} '{$igual['nombre']}' (RNC {$igual['rnc']})." . PHP_EOL;
        echo "   Solo es valido si la misma persona esta delegada para ambos RNC en la DGII." . PHP_EOL;
        echo "   Si no, corrija el certificado ({$certPathRel} + su clave) antes de la Fase 2." . PHP_EOL;
    }
    if ($certIlegible) {
        echo PHP_EOL . "!! WARNING: este servidor NO pudo abrir el .p12 con la clave dada." . PHP_EOL;
        echo "   La emision va a fallar con 'Unable to read certificate'. O la clave esta mal, o el" . PHP_EOL;
        echo "   .p12 viene con cifrado legacy (RC2-40): onboard.html lo convierte solo; por CLI," . PHP_EOL;
        echo "   convertirlo con convertir_cert.ps1 y reemplazar {$certPathRel} (misma clave)." . PHP_EOL;
    }
} elseif ($tipo === 'app') {
    // Sin .p12 todavia: se reserva la ruta donde va a quedar, SIN archivo. Un tenant app con
    // cert_path vacio firma con el certificado global del .env (el de Gratex) en vez de
    // fallar (CertResolver), asi que una factura emitida antes de cargar el suyo saldria
    // firmada por otro. Con la ruta puesta, CertResolver no encuentra el archivo y emitir
    // falla antes de firmar o enviar nada. Se carga despues con tools/set_tenant_cert.php.
    // Un demo que SI deba firmar con el cert del .env se libera tras el alta:
    //   UPDATE tenants SET cert_path = NULL WHERE id = <tenant_id>;
    $certPathRel = $certDir . '/' . $rnc . '/cert.p12';
    $certReservado = true;
    echo "-> sin .p12: ruta reservada {$certPathRel} (emitir falla hasta cargar el certificado)\n";
    if (is_file(__DIR__ . '/../' . $certPathRel)) {
        echo "   OJO: ya hay un archivo en esa ruta (de un tenant anterior con este RNC?): reviselo antes de cargar el certificado.\n";
    }
}

// =============================================================================
// Cifrado de credenciales
// =============================================================================
$dbPassEnc      = ($tipo === 'app' && $dbPass !== null) ? TenantResolver::encrypt($dbPass) : null;
$certPassEnc    = ($certPass !== null && $certPass !== '') ? TenantResolver::encrypt($certPass) : null;
$webhookSecEnc  = ($webhookSecret !== null && $webhookSecret !== '') ? TenantResolver::encrypt($webhookSecret) : null;

// =============================================================================
// Registrar tenant en gratex_master
// =============================================================================
echo "-> Registrando tenant en gratex_master ...\n";
$master = MasterDatabase::getInstance()->getConnection();
$apiKey        = TokenGenerator::generateApiToken(32); // identificador publico
$apiSecret     = TokenGenerator::generateApiToken(64); // secret — se muestra 1 vez
$apiSecretHash = TenantResolver::hashSecret($apiSecret);

// grupo_id solo entra en el INSERT si la columna existe (migracion 008).
$colGrupo = $tieneColumnaGrupo ? 'grupo_id, ' : '';
$valGrupo = $tieneColumnaGrupo ? ':grupo_id, ' : '';
$ins = $master->prepare(
    'INSERT INTO tenants
        (nombre, rnc, api_key, api_secret_hash, tipo, ' . $colGrupo . 'db_host, db_port, db_name, db_user,
         db_pass_encrypted, cert_path, cert_pass_encrypted, webhook_url, webhook_secret_encrypted,
         ambiente, activo)
     VALUES
        (:nombre, :rnc, :api_key, :api_secret_hash, :tipo, ' . $valGrupo . ':db_host, :db_port, :db_name, :db_user,
         :db_pass_enc, :cert_path, :cert_pass_enc, :webhook_url, :webhook_sec_enc,
         :ambiente, 1)'
);
if ($tieneColumnaGrupo) {
    $ins->bindValue(':grupo_id', $grupoId, $grupoId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
}
$ins->bindValue(':nombre', $nombre);
$ins->bindValue(':rnc', $rnc);
$ins->bindValue(':api_key', $apiKey);
$ins->bindValue(':api_secret_hash', $apiSecretHash);
$ins->bindValue(':tipo', $tipo);
$ins->bindValue(':db_host', $tipo === 'app' ? $dbHost : null, $tipo === 'app' ? PDO::PARAM_STR : PDO::PARAM_NULL);
$ins->bindValue(':db_port', $tipo === 'app' ? $dbPort : null, $tipo === 'app' ? PDO::PARAM_STR : PDO::PARAM_NULL);
$ins->bindValue(':db_name', $dbName, $dbName === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
$ins->bindValue(':db_user', $dbUser, $dbUser === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
$ins->bindValue(':db_pass_enc', $dbPassEnc, $dbPassEnc === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
$ins->bindValue(':cert_path', $certPathRel, $certPathRel === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
$ins->bindValue(':cert_pass_enc', $certPassEnc, $certPassEnc === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
$ins->bindValue(':webhook_url', $webhookUrl, $webhookUrl === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
$ins->bindValue(':webhook_sec_enc', $webhookSecEnc, $webhookSecEnc === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
$ins->bindValue(':ambiente', $ambiente);
$ins->execute();
$tenantId = (int) $master->lastInsertId();

// --grupo=self: la primera empresa del grupo se agrupa consigo misma. Su id pasa
// a ser el grupo_id que usan las siguientes (--grupo=<ese id>).
if ($grupoSelf) {
    $master->prepare('UPDATE tenants SET grupo_id = :g WHERE id = :id')
        ->execute([':g' => $tenantId, ':id' => $tenantId]);
    $grupoId = $tenantId;
    echo "-> Grupo #{$tenantId} iniciado. Las demas empresas del cliente se agregan con --grupo={$tenantId}\n";
}

// =============================================================================
// Roles de sistema (RBAC): admin + user. Solo tenants tipo "app": el RBAC aplica
// a usuarios de la app (login). Los tenants "integracion" no tienen usuarios
// (auth por key+secret, sin rol), asi que no se siembran roles.
// =============================================================================
if ($tipo === 'app') {
    echo "-> Sembrando roles de sistema (admin/user) ...\n";
    $permCfg  = require __DIR__ . '/../config/permissions.php';
    $defaults = $permCfg['defaults'] ?? ['admin' => ['*'], 'user' => []];
    $roleDesc = [
        'admin' => 'Acceso total dentro del tenant',
        'user'  => 'Operacion (sin gestion de usuarios, roles ni configuracion)',
    ];
    $roleIns = $master->prepare('INSERT INTO roles (tenant_id, name, description, is_system) VALUES (:t, :n, :d, 1)');
    $permIns = $master->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (:r, :p)');
    foreach ($defaults as $rname => $rperms) {
        $roleIns->execute([':t' => $tenantId, ':n' => $rname, ':d' => $roleDesc[$rname] ?? null]);
        $rid = (int) $master->lastInsertId();
        foreach (array_unique($rperms) as $perm) {
            $permIns->execute([':r' => $rid, ':p' => $perm]);
        }
    }
}

// =============================================================================
// Usuario admin (solo app, opcional)
// =============================================================================
if ($createAdmin) {
    echo "-> Creando usuario admin ...\n";
    $nameParts = explode(' ', trim($adminName), 2);
    $firstName = $nameParts[0];
    $lastName  = $nameParts[1] ?? '';
    $pwdHash   = password_hash($adminPass, PASSWORD_BCRYPT, ['cost' => 10]);

    $uins = $master->prepare(
        'INSERT INTO users (tenant_id, name, last_name, email, username, password, role)
         VALUES (:tenant_id, :name, :last_name, :email, :username, :password, :role)'
    );
    try {
        $uins->execute([
            ':tenant_id' => $tenantId, ':name' => $firstName, ':last_name' => $lastName,
            ':email' => $adminEmail, ':username' => $adminUser, ':password' => $pwdHash, ':role' => 'admin',
        ]);
    } catch (PDOException $e) {
        // El tenant ya existe a estas alturas: no lo tumbamos por el usuario.
        echo PHP_EOL . "!! El tenant #{$tenantId} SI quedo creado, pero el usuario admin NO." . PHP_EOL;
        echo "   Motivo: " . $e->getMessage() . PHP_EOL;
        echo "   Crealo aparte en public/create_user.php con tenant_id={$tenantId}" . PHP_EOL;
        echo "   (email y username deben ser unicos globales)." . PHP_EOL;
        $createAdmin = false; // que el resumen no mienta
    }
}

// =============================================================================
// Logo (opcional, web): se guarda en logos/<tenant_id>.<ext> para la Representacion Impresa
// =============================================================================
if (!$isCli && isset($_FILES['logo']) && is_array($_FILES['logo'])
    && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
    $logoRes = saveTenantLogo($tenantId, $_FILES['logo']);
    echo "-> {$logoRes['msg']}\n";
    if ($logoRes['path'] !== null) {
        $master->prepare('UPDATE tenants SET logo_path = :p WHERE id = :id')
               ->execute([':p' => $logoRes['path'], ':id' => $tenantId]);
    }
}

// =============================================================================
// Edicion ambas por defecto: una empresa app nace con la app completa Y con Express
// =============================================================================
// Pedido del dueno, 2026-12-01: todas las empresas tienen acceso a Express. La app completa no cambia (solo las peticiones con la cabecera
// X-Fiscalpoint-Edicion: express traen sus limites). Va despues de los roles y del usuario admin, por lo mismo que la conversion a Express de
// abajo: el preflight lee los roles de la master, que a esta altura ya existen. A diferencia de --edicion=express NO decide la salida: no pone
// el codigo de salida y no marca $expressConvertido (la conversion a ambas no toca la credencial de integracion, asi que el resumen sigue
// imprimiendo la API KEY y el API SECRET). El tenant ya existe a esta altura y nada de lo que falle aqui lo tumba: si falla, la empresa queda
// como hasta ahora (completa) y se dice el comando para darle Express. La biblioteca se carga aqui y no arriba para que un alta sin banderas
// no dependa de ella: una copia ausente o de antes de la edicion ambas solo deja el aviso.
$ambasConvertido = false;
if ($ambasPorDefecto) {
    echo "-> Fiscalpoint Express: la empresa nace ambas (la app completa y Express) ...\n";
    try {
        $bibliotecaEdicion = __DIR__ . '/express_edicion_lib.php';
        if (!function_exists('express_convertir_ambas') && is_file($bibliotecaEdicion)) {
            require_once $bibliotecaEdicion;
        }
        if (function_exists('express_convertir_ambas')) {
            $porDefecto = express_convertir_ambas($master, $tenantId, ['edicion' => 'ambas', 'tipos' => $tiposEcf, 'modulos' => null], true);
            $ambasConvertido = $porDefecto['ok'] === true && $porDefecto['aplicado'] === true;
            if (!$ambasConvertido) {
                echo implode("\n", $porDefecto['lineas']), "\n";
            }
        } else {
            echo "[AVISO] falta tools/express_edicion_lib.php, o es de antes de la edicion ambas: sube la version nueva junto con create_tenant.php.\n";
        }
    } catch (Throwable $e) {
        echo '[AVISO] ' . (function_exists('express_describir_fallo') ? express_describir_fallo($e) : get_class($e)) . "\n";
    }
    if ($ambasConvertido) {
        echo '   Listo: tipos ' . implode(', ', $tiposEcf) . ", todos los modulos.\n";
    } else {
        echo "   La empresa #{$tenantId} quedo creada, pero no se confirmo que sea ambas. Para darle Express o ver como quedo:\n"
            . "   php tools/tenant_edicion.php --tenant={$tenantId} --edicion=ambas --tipos=" . implode(',', $tiposEcf) . " --apply\n"
            . "   (si ya es ambas, dice SIN CAMBIOS y no escribe nada).\n";
    }
}

// =============================================================================
// Fiscalpoint Express (--edicion=express): la conversion va DESPUES de crear el tenant
// =============================================================================
// El INSERT de arriba no cambia: el tenant nace completa y solo la conversion lo pasa a Express, asi una fila
// Express nunca existe antes de pasar su preflight. Va aqui porque el preflight lee los roles y la base de la
// empresa, que a esta altura ya existen. Es el mismo preflight de tools/tenant_edicion.php y aplica (el ultimo
// argumento es true). Si rechaza algo no cambia nada: el tenant queda completa, con su API KEY y su API SECRET
// vigentes, el resumen sale como siempre y la herramienta termina con 3. Si la conversion falla por otra causa
// (la master, la base de la empresa) el resumen tambien sale: es el unico lugar donde estan el id del tenant y el
// API SECRET, que se imprime una sola vez.
$expressConvertido = false;
$codigoSalida = 0;
if ($expressPedido) {
    echo "-> Convirtiendo el tenant a Express (preflight) ...\n";
    try {
        $conversion = express_convertir($master, $tenantId, ['edicion' => 'express', 'tipos' => $tiposEcf, 'modulos' => null], true);
        echo implode("\n", $conversion['lineas']), "\n";
        $expressConvertido = $conversion['ok'] === true && $conversion['aplicado'] === true;
        $codigoSalida = $expressConvertido ? 0 : 3;
    } catch (Throwable $e) {
        echo '[FALLO] ' . express_describir_fallo($e) . "\n";
        $codigoSalida = 1;
    }
}

// =============================================================================
// Listo
// =============================================================================
echo "\n== Tenant creado OK ==\n";
echo "  tenant_id  : {$tenantId}\n";
echo "  tipo       : {$tipo}\n";
echo "  ambiente   : {$ambiente}\n";
if ($ambasConvertido) {
    echo "  edicion    : ambas (la app completa y Express; tipos " . implode(', ', $tiposEcf) . ")\n";
}
echo "  db_name    : " . ($tipo === 'app' ? $dbName : '(integracion: sin DB)') . "\n";
if ($tipo === 'app') {
    echo "  admin      : " . ($createAdmin ? $adminEmail : '(sin usuario admin)') . "\n";
    echo "  client_id certificacion (RNC 131880681): "
        . ($certClientId !== null ? $certClientId : 'NO encontrado (revisa que corrio la migracion 004)') . "\n";
}
if ($grupoId !== null) {
    echo "  grupo_id   : {$grupoId}" . ($grupoSelf ? ' (cabeza del grupo)' : '') . "\n";
}
if ($expressConvertido) {
    // La conversion dejo api_secret_hash en blanco: el par que se imprimiria no sirve.
    echo "  >> Credenciales de integración desactivadas: es un tenant Express.\n";
} else {
    echo "  API KEY    : {$apiKey}\n";
    echo "  API SECRET : {$apiSecret}\n";
}
if ($webhookUrl !== null && $webhookUrl !== '') {
    echo "  WEBHOOK URL    : {$webhookUrl}\n";
    echo "  WEBHOOK SECRET : {$webhookSecret}\n";
    echo "  >> El cliente verifica el header X-Gratex-Signature: sha256=HMAC(body, WEBHOOK SECRET).\n";
}
if ($expressConvertido) {
    // Sin credencial de integracion: no hay par que entregar ni que desactivar (ya se dijo arriba).
} elseif ($grupoId !== null && !$grupoSelf) {
    // Hermana: el cliente ya tiene la credencial del grupo. Este par abre TODO
    // el grupo (switchToSibling), asi que entregarlo solo duplica la exposicion.
    echo "  >> NO entregar esta API KEY + API SECRET al cliente. El cliente usa la credencial\n";
    echo "     del grupo (la de la cabeza, tenant #{$grupoId}) y elige esta empresa por su RNC\n";
    echo "     ({$rnc}) en el payload.\n";
    echo "  >> Este par TAMBIEN abre todo el grupo. Cuando ya no haga falta, desactivelo con:\n";
    echo "       UPDATE tenants SET api_secret_hash = '' WHERE id = {$tenantId};\n";
    echo "     (TenantResolver rechaza un hash vacio.)\n";
    echo "  >> El API SECRET se muestra UNA sola vez (se guarda solo su hash).\n";
} else {
    echo "  >> Entregar API KEY + API SECRET al cliente.\n";
    echo "  >> El API SECRET se muestra UNA sola vez (se guarda solo su hash).\n";
    echo "     Headers: X-API-KEY: <key>  /  X-API-SECRET: <secret>\n";
}
foreach ($certIguales as $igual) {
    echo "  !! .p12 identico al del tenant #{$igual['id']} '{$igual['nombre']}' (RNC {$igual['rnc']}): ver WARNING arriba.\n";
}
if ($certIlegible) {
    echo "  !! El servidor no pudo abrir el .p12 con esa clave: ver WARNING arriba.\n";
}
if ($certReservado) {
    echo "\n  >> SIN CERTIFICADO: la ruta {$certPathRel} quedo reservada y no hay archivo; emitir un e-CF falla hasta cargarlo.\n";
    echo "     Cuando llegue el .p12: /api/public/set_tenant_cert.html (tools/set_tenant_cert.php) con id={$tenantId}\n";
    echo "     (docs/integrations/alta-tenant-runbook.md, 'Alta sin certificado').\n";
}
if ($ambiente === 'sandbox') {
    echo "\n  >> SANDBOX: los e-CF se firman con un certificado de prueba y no se envian a la DGII.\n";
    echo "     Al pasar a certificacion: subir el .p12 del cliente, UPDATE tenants SET ambiente = 'certecf'\n";
    echo "     WHERE id = {$tenantId}; y DELETE FROM ecf_integracion_backup WHERE tenant_id = {$tenantId};\n";
    echo "     (ver docs/api/integracion.md#sandbox).\n";
}
if ($tipo === 'integracion' && $ambiente === 'ecf') {
    echo "\n!! ATENCION: este tenant se creo directamente en PRODUCCION (ambiente ecf).\n";
    echo "!! NO corra el set de pruebas DGII (Fase 2/3/4) para el: saldrian facturas fiscales reales.\n";
    echo "!! Si todavia tiene que certificar: UPDATE tenants SET ambiente = 'certecf' WHERE id = {$tenantId};\n";
}
if ($expressPedido && !$expressConvertido) {
    // El alta SI quedo: el resumen de arriba es el de una empresa completa.
    $tiposCsv = implode(',', $tiposEcf);
    if ($codigoSalida === 3) {
        echo "\nEl tenant #{$tenantId} quedó creado como completa. Corrige lo anterior y corre tools/tenant_edicion.php --tenant={$tenantId} --edicion=express --tipos={$tiposCsv} --apply\n";
    } else {
        echo "\nEl tenant #{$tenantId} quedo creado, pero la conversion a Express fallo con un error inesperado (ver arriba):\n"
            . "puede estar como completa o como express (si quedo como express, la credencial de integracion de arriba ya no sirve).\n"
            . "Mira como quedo con tools/tenant_edicion.php --tenant={$tenantId} --edicion=express --tipos={$tiposCsv} (sin --apply es un ensayo).\n";
    }
}
exit($codigoSalida);

// =============================================================================
// Helpers
// =============================================================================

function loadEnvFile(string $envFile): void
{
    if (!is_file($envFile)) {
        return;
    }
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (!array_key_exists($k, $_ENV)) {
            $_ENV[$k] = $v;
            putenv("{$k}={$v}");
        }
    }
}

function runSqlFile(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        fail("No se pudo leer SQL: {$path}");
    }
    // PDO_MYSQL ejecuta multiples sentencias separadas por ';' en un exec().
    $pdo->exec($sql);
}

/**
 * Tenants con el mismo certificado que el que se esta dando de alta: mismo
 * archivo (sha256) o, si los dos se pueden abrir, el mismo X509 dentro del .p12
 * (huella sha256; cubre los .p12 que onboard.html re-cifro, ver arriba).
 * tenants.cert_path se resuelve igual que CertResolver::toAbsolute (absoluta tal
 * cual, relativa desde la raiz del proyecto); los archivos que no existen se saltan.
 * @return array<int, array{id: int|string, nombre: string, rnc: string}>
 */
function tenantsConMismoCert(PDO $pdo, string $hash, ?string $fingerprint): array
{
    $iguales = [];
    $rows = $pdo->query(
        "SELECT id, nombre, rnc, cert_path, cert_pass_encrypted FROM tenants
          WHERE cert_path IS NOT NULL AND cert_path <> '' ORDER BY id"
    );
    foreach ($rows as $t) {
        $path = (string) $t['cert_path'];
        if (!preg_match('/^[A-Za-z]:[\\\\\/]/', $path) && !str_starts_with($path, '/')) {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        }
        if (!is_file($path)) {
            continue;
        }
        $h = @hash_file('sha256', $path);
        $igual = $hash !== '' && $h !== false && hash_equals($h, $hash);
        if (!$igual && $fingerprint !== null && !empty($t['cert_pass_encrypted'])) {
            try {
                $fp = certFingerprint($path, TenantResolver::decrypt((string) $t['cert_pass_encrypted']));
            } catch (Throwable $e) {
                $fp = null; // clave que no descifra: solo cuenta la comparacion por archivo
            }
            $igual = $fp !== null && hash_equals($fp, $fingerprint);
        }
        if ($igual) {
            $iguales[] = ['id' => $t['id'], 'nombre' => (string) $t['nombre'], 'rnc' => (string) $t['rnc']];
        }
    }
    return $iguales;
}

/**
 * Huella sha256 del X509 dentro del .p12, o null si este PHP no lo abre con esa
 * clave (clave incorrecta, o cifrado legacy sin el provider legacy de OpenSSL 3:
 * lo mismo que despues haria fallar a DgiiXmlSigner).
 */
function certFingerprint(string $path, ?string $pass): ?string
{
    $raw = @file_get_contents($path);
    $ok = $raw !== false && $pass !== null && @openssl_pkcs12_read($raw, $certs, $pass);
    while (openssl_error_string() !== false) {
        // vaciar la cola de errores de OpenSSL: no tiene que contaminar la proxima llamada
    }
    if (!$ok || empty($certs['cert'])) {
        return null;
    }
    $fp = openssl_x509_fingerprint($certs['cert'], 'sha256');
    return $fp === false ? null : $fp;
}

/**
 * Guarda el logo del tenant en logos/<tenant_id>.<ext> (png|jpg). El PDF lo usa
 * en la Representacion Impresa (FacturaPdfGenerator::logoPath()).
 * @return array{path: ?string, msg: string} path relativo (logos/<id>.<ext>) o null.
 */
function saveTenantLogo(int $tenantId, array $file): array
{
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['png', 'jpg', 'jpeg'], true)) {
        return ['path' => null, 'msg' => "logo ignorado: extension '{$ext}' no permitida (png/jpg)."];
    }
    $ext = $ext === 'jpeg' ? 'jpg' : $ext;

    $logosDir = __DIR__ . '/../logos';
    if (!is_dir($logosDir) && !mkdir($logosDir, 0755, true) && !is_dir($logosDir)) {
        return ['path' => null, 'msg' => 'logo NO guardado: no se pudo crear la carpeta logos/.'];
    }
    // Quitar logos previos del tenant (cualquier extension) para evitar stale.
    foreach (['png', 'jpg', 'jpeg'] as $old) {
        $p = $logosDir . '/' . $tenantId . '.' . $old;
        if (is_file($p)) {
            @unlink($p);
        }
    }
    $dest = $logosDir . '/' . $tenantId . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['path' => null, 'msg' => 'logo NO guardado: fallo move_uploaded_file (revisa permisos de logos/).'];
    }
    $rel = 'logos/' . $tenantId . '.' . $ext;
    return ['path' => $rel, 'msg' => "logo guardado en {$rel}"];
}

function fail(string $msg): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "ERROR: {$msg}\n");
    } else {
        http_response_code(400);
        echo "ERROR: {$msg}\n";
    }
    exit(1);
}
