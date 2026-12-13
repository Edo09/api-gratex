<?php
/**
 * test_lectura_factura_cableado.php — Que la lectura de facturas por foto este cableada donde debe: la ruta del
 * controlador de gastos, la bandera de capacidad de /api/branding, el .env.example, los documentos, la linea base de
 * pruebas y que ninguna llave de Anthropic viva en el repositorio (que es publico). Las reglas puras, el contador y el
 * flujo tienen sus suites (test_lectura_factura.php, test_ia_lectura_uso.php, test_lectura_factura_servicio.php).
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md): el controlador y el de branding hablan con MySQL y con el
 * servidor y no se cargan aqui, asi que el cableado se fija por el texto de los archivos (como test_gastos_envio_cableado.php).
 * Lo que esta suite fija:
 *   A) gastosController.php: la cabecera documenta POST /api/gastos/leer-factura; su rama va ANTES de la lectura del
 *      cuerpo JSON del alta; el manejador pide sus archivos DENTRO de la funcion (si falta uno solo falla esta ruta),
 *      registra el cierre de la reserva, sube el limite de tiempo, trata un post_max_size desbordado como archivo pesado,
 *      saca la empresa de TenantResolver y anota en la bitacora con AuditLogger.
 *   B) brandingController.php: la bandera lectura_factura_foto se calcula dentro de un try que cae en false y con is_file
 *      antes de cada require (el servidor se sube a mano, por partes: un require fallido es fatal y el try no lo atrapa).
 *   C) .env.example: las cinco variables IA_*, comentadas y cada comentario en su propia linea (loadEnv no corta
 *      comentarios al final de una linea).
 *   D) Documentos: la guia de la integracion, la seccion de gastos, la fila de auditoria y el indice.
 *   E) Ninguna llave de Anthropic (sk-ant-...) en src, tools, docs, db, config, .github ni .env.example.
 *   F) Las cinco suites de esta entrega estan en la linea base (BASELINE_SUITES y baseline_suites.json).
 *
 * Uso:
 *   php tools/test_lectura_factura_cableado.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFactura.php';

/** Texto de un archivo del repo con los fines de linea normalizados a \n ('' si no existe). */
function lfc_leer(string $ruta): string
{
    $texto = @file_get_contents(__DIR__ . '/../' . $ruta);
    return $texto === false ? '' : str_replace("\r\n", "\n", $texto);
}

/** El cuerpo de una funcion: desde su firma hasta el siguiente comentario de documentacion (o el fin del archivo). */
function lfc_funcion(string $texto, string $firma): string
{
    $ini = strpos($texto, $firma);
    if ($ini === false) {
        return '';
    }
    $fin = strpos($texto, "\n/**", $ini + strlen($firma));
    return substr($texto, $ini, ($fin === false ? strlen($texto) : $fin) - $ini);
}

/** ¿$a aparece antes que $b en $texto? (false si falta alguno) */
function lfc_antes(string $texto, string $a, string $b): bool
{
    $pa = strpos($texto, $a);
    $pb = strpos($texto, $b);
    return $pa !== false && $pb !== false && $pa < $pb;
}

$gc = lfc_leer('src/Controllers/gastosController.php');
$bc = lfc_leer('src/Controllers/brandingController.php');
$envEjemplo = lfc_leer('.env.example');

// ---------------------------------------------------------------------------
echo "A) gastosController.php: la ruta POST /api/gastos/leer-factura\n";
$cabecera = (string) substr($gc, 0, (int) strpos($gc, "header('Access-Control-Allow-Origin"));
wa_chk('la cabecera del controlador documenta POST /api/gastos/leer-factura', str_contains($cabecera, 'POST /api/gastos/leer-factura'));
wa_chk('existe $isLeerFacturaRequest, calculado sobre la ruta', preg_match('~\$isLeerFacturaRequest\s*=\s*\(bool\)\s*preg_match\(\'#/gastos/leer-factura#\',\s*\$path\)~', $gc) === 1);
$post = (string) substr($gc, (int) strpos($gc, "case 'POST':"));
wa_chk('la rama de leer-factura va ANTES de leer el cuerpo JSON del alta ($body = gastoBody())', lfc_antes($post, 'if ($isLeerFacturaRequest)', '$body = gastoBody();'));
wa_chk('...y antes de GastoEnvioReglas::leerEmitir( del alta', lfc_antes($post, 'if ($isLeerFacturaRequest)', 'GastoEnvioReglas::leerEmitir('));
$rama = (string) substr($post, (int) strpos($post, 'if ($isLeerFacturaRequest)'), 260);
wa_chk('la rama llama a handleGastoLeerFactura( con el usuario y corta con break', str_contains($rama, 'handleGastoLeerFactura(') && str_contains($rama, '$authUserId') && str_contains($rama, 'break;'));
wa_chk('la ruta de emitir sigue ahi, antes del alta', lfc_antes($post, 'if ($isEmitirRequest)', '$body = gastoBody();'));

$fn = lfc_funcion($gc, 'function handleGastoLeerFactura(');
wa_chk('existe handleGastoLeerFactura(?int $userId): void', $fn !== '' && str_contains($fn, 'function handleGastoLeerFactura(?int $userId): void'));
foreach (['TenantResolver.php', 'AuditLogger.php', 'Utils/Ia/LecturaFactura.php', 'Utils/Ia/AnthropicClient.php', 'Utils/Ia/IaLecturaUso.php', 'Utils/Ia/LecturaFacturaServicio.php'] as $requerido) {
    wa_chk("pide $requerido DENTRO de la funcion", str_contains($fn, "require_once __DIR__ . '/../" . $requerido . "'"));
}
$ini = (int) strpos($gc, 'function ');
wa_chk('antes de la primera funcion (el arranque de todas las rutas) no se pide nada de Utils/Ia', !str_contains((string) substr($gc, 0, $ini), 'Utils/Ia/'));
wa_chk('en todo el archivo Utils/Ia solo aparece dentro de handleGastoLeerFactura', substr_count($gc, 'Utils/Ia/') === substr_count($fn, 'Utils/Ia/'));
wa_chk('usa la configuracion del entorno (LecturaFactura::configuracionDeEntorno)', str_contains($fn, 'LecturaFactura::configuracionDeEntorno()'));
wa_chk('usa las llaves del entorno y el contador real', str_contains($fn, 'AnthropicClient::desdeEntorno()') && str_contains($fn, 'new IaLecturaUso()'));
wa_chk('sube el limite de tiempo (set_time_limit) y saca el presupuesto de max_execution_time', str_contains($fn, 'set_time_limit(') && str_contains($fn, 'LecturaFactura::presupuestoSeg((int) ini_get(\'max_execution_time\'))'));
wa_chk('el tope de bytes sale de upload_max_filesize y post_max_size', str_contains($fn, "LecturaFactura::limiteBytes((string) ini_get('upload_max_filesize'), (string) ini_get('post_max_size'))"));
// El orden de la firma: (cliente, contador, configuracion, tope de bytes, presupuesto en segundos, bitacora). Un orden
// equivocado solo se veria en produccion: el manejador no se ejecuta aqui (tocaria el entorno de llaves).
$orden = ['new LecturaFacturaServicio(', 'AnthropicClient::desdeEntorno()', 'new IaLecturaUso()', 'LecturaFactura::configuracionDeEntorno()', 'LecturaFactura::limiteBytes(',
    'LecturaFactura::presupuestoSeg(', 'static function (array $fila) use ($userId): void'];
$enOrden = true;
$desde = 0;
foreach ($orden as $pieza) {
    $pos = strpos($fn, $pieza, $desde);
    if ($pos === false) {
        $enOrden = false;
        break;
    }
    $desde = $pos + strlen($pieza);
}
wa_chk('los argumentos de new LecturaFacturaServicio(...) van en el orden de su firma', $enOrden, $orden);
wa_chk('registra el cierre de la reserva: register_shutdown_function([$servicio, \'cerrarPendiente\'])', str_contains($fn, "register_shutdown_function([\$servicio, 'cerrarPendiente'])"));
wa_chk('...y lo registra ANTES de leer', lfc_antes($fn, "register_shutdown_function([\$servicio, 'cerrarPendiente'])", '->leer('));
wa_chk('un post_max_size desbordado (PHP descarta $_FILES) se trata como UPLOAD_ERR_INI_SIZE', str_contains($fn, "\$_SERVER['CONTENT_LENGTH']") && str_contains($fn, "ini_get('post_max_size')")
    && str_contains($fn, 'LecturaFactura::pasaPostMax(') && str_contains($fn, 'UPLOAD_ERR_INI_SIZE'));
wa_chk('la subida sale de $_FILES[\'archivo\']', str_contains($fn, "\$_FILES['archivo']"));
wa_chk('la empresa sale de TenantResolver::current()', str_contains($fn, 'TenantResolver::current()'));
wa_chk('la bitacora se escribe con AuditLogger::log y el usuario', str_contains($fn, 'AuditLogger::log(') && str_contains($fn, "'user_id' => \$userId"));
wa_chk('responde con gastoRespond($r[\'ok\'], $r[\'payload\'], $r[\'http\'])', str_contains($fn, "gastoRespond(\$r['ok'], \$r['payload'], \$r['http'])"));
wa_chk('cualquier excepcion es un 503 con el texto fijo (y una linea en el log, sin el pedido)', str_contains($fn, 'catch (Throwable $e)') && str_contains($fn, "gastoRespond(false, '" . LecturaFactura::MSG_NO_DISPONIBLE . "', 503)")
    && str_contains($fn, "error_log('[LecturaFactura] '"));
wa_chk('el manejador no vuelca el archivo, el pedido ni la respuesta del modelo al log', !str_contains($fn, 'base64') && !str_contains($fn, 'json_encode(') && !str_contains($fn, 'var_dump') && !str_contains($fn, 'print_r'));

// ---------------------------------------------------------------------------
echo "B) brandingController.php: la bandera lectura_factura_foto\n";
wa_chk('la respuesta de brCurrent trae \'lectura_factura_foto\' => brLecturaFacturaFoto($tenantId)', str_contains($bc, "'lectura_factura_foto' => brLecturaFacturaFoto(\$tenantId),"));
wa_chk('va junto a gastos_envio_diferido (antes de pos_enabled)', lfc_antes($bc, "'gastos_envio_diferido' => true,", "'lectura_factura_foto'") && lfc_antes($bc, "'lectura_factura_foto'", "'pos_enabled'"));
$bf = lfc_funcion($bc, 'function brLecturaFacturaFoto(');
wa_chk('existe brLecturaFacturaFoto(int $tenantId): bool', $bf !== '' && str_contains($bf, 'function brLecturaFacturaFoto(int $tenantId): bool'));
wa_chk('se calcula dentro de un try y cualquier Throwable da false', str_contains($bf, 'try {') && preg_match('~catch \(Throwable \$e\) \{\s*return false;\s*\}~', $bf) === 1);
wa_chk('mira is_file antes de cada require (un require fallido es fatal y el try no lo atrapa)', str_contains($bf, 'is_file(') && lfc_antes($bf, 'is_file(', 'require_once'));
wa_chk('usa las mismas puertas que la ruta: LecturaFactura::disponibilidad con las llaves del entorno', str_contains($bf, 'LecturaFactura::disponibilidad(') && str_contains($bf, 'LecturaFactura::configuracionDeEntorno()')
    && str_contains($bf, 'AnthropicClient::desdeEntorno()') && str_contains($bf, '->tieneClaves()'));
wa_chk('la bandera es true solo si la funcion esta activa para esa empresa', preg_match("~\\['activa'\\]\\s*===\\s*true~", $bf) === 1);
wa_chk('en todo el archivo Utils/Ia solo aparece dentro de brLecturaFacturaFoto (un branding sin esos archivos sigue vivo)', substr_count($bc, 'Utils/Ia/') === substr_count($bf, 'Utils/Ia/') && substr_count($bf, 'Utils/Ia/') >= 2);
wa_chk('el comentario explica la bandera: las llaves, el piloto, el tope y que ante la duda es false', str_contains($bc, 'IA_LECTURA_EMPRESAS') && str_contains($bc, 'IA_LECTURAS_MES_MAX'));

// ---------------------------------------------------------------------------
echo "C) .env.example\n";
$variables = ['IA_LECTURAS_MES_MAX', 'IA_LECTURA_EMPRESAS', 'IA_LECTURA_MODELO', 'IA_LECTURA_ESFUERZO', 'IA_LECTURA_FALLBACKS'];
foreach ($variables as $v) {
    wa_chk("el .env.example documenta $v (comentada: no activa nada)", preg_match('~^# ' . $v . '=~m', $envEjemplo) === 1 && preg_match('~^' . $v . '=~m', $envEjemplo) === 0);
}
// [ \t] y no \s: en modo multilinea \s cruzaria el salto de linea y tomaria el # de la linea siguiente por un comentario al final.
wa_chk('ninguna variable IA_* lleva un comentario al final de su linea (loadEnv no lo corta)', preg_match('~^#?[ \t]*IA_[A-Z_]+=\S*[ \t]+#~m', $envEjemplo) === 0);
wa_chk('...y el detector sirve: una linea con comentario al final si lo encuentra', preg_match('~^#?[ \t]*IA_[A-Z_]+=\S*[ \t]+#~m', "# IA_LECTURA_EMPRESAS=5 # solo la demo\n") === 1
    && preg_match('~^#?[ \t]*IA_[A-Z_]+=\S*[ \t]+#~m', "# IA_LECTURA_EMPRESAS=5\n#\n") === 0);
wa_chk('el .env.example explica como apagar la funcion (tope 0)', str_contains($envEjemplo, 'IA_LECTURAS_MES_MAX=0'));
wa_chk('la seccion de llaves de Anthropic sigue ahi (ANTHROPIC_API_KEYS vacia)', preg_match('~^ANTHROPIC_API_KEYS=$~m', $envEjemplo) === 1);

// ---------------------------------------------------------------------------
echo "D) Documentos\n";
$guia = lfc_leer('docs/integrations/ia-anthropic.md');
wa_chk('existe docs/integrations/ia-anthropic.md (el esquema documentado la enlaza)', $guia !== '' && str_contains(lfc_leer('docs/database/schema.md'), 'integrations/ia-anthropic.md'));
foreach (array_merge(['ANTHROPIC_API_KEYS'], $variables) as $v) {
    wa_chk("la guia nombra $v", str_contains($guia, $v));
}
wa_chk('la guia da las tres formas de apagar: quitar las llaves, IA_LECTURAS_MES_MAX=0 y un piloto sin empresas (IA_LECTURA_EMPRESAS=0)', str_contains($guia, 'IA_LECTURAS_MES_MAX=0') && stripos($guia, 'quitar las llaves') !== false
    && str_contains($guia, 'IA_LECTURA_EMPRESAS=0'));
wa_chk('la guia avisa que VACIAR IA_LECTURA_EMPRESAS no apaga: abre la funcion a todas las empresas', stripos($guia, 'vaciar') !== false && stripos($guia, 'abre a todas') !== false);
wa_chk('la guia trae la consulta del uso por empresa y mes sobre ia_lectura_uso', preg_match('~SELECT[\s\S]{0,300}FROM ia_lectura_uso~i', $guia) === 1);
wa_chk('la guia dice que mirar si falla: [anthropic], [IaLecturaUso] y la bitacora LECTURA_FOTO', str_contains($guia, '[anthropic]') && str_contains($guia, '[IaLecturaUso]') && str_contains($guia, 'LECTURA_FOTO'));
wa_chk('la guia habla de privacidad y de la herramienta de prueba', stripos($guia, 'privacidad') !== false && str_contains($guia, 'tools/probar_lectura_factura.php'));
wa_chk('la guia da el orden de despliegue (migracion 026 primero, branding al final)', str_contains($guia, '026_ia_lectura_uso.sql') && str_contains($guia, 'brandingController.php'));

$gastosDoc = lfc_leer('docs/modules/gastos.md');
wa_chk('gastos.md tiene la seccion «Lectura de factura por foto (IA)»', str_contains($gastosDoc, "\n## Lectura de factura por foto (IA)\n"));
$seccion = (string) substr($gastosDoc, (int) strpos($gastosDoc, '## Lectura de factura por foto (IA)'));
$seccion = (string) substr($seccion, 0, (int) (strpos($seccion, "\n## ", 5) ?: strlen($seccion)));
wa_chk('la seccion da la ruta, la bandera y el enlace a la guia', str_contains($seccion, 'POST /api/gastos/leer-factura') && str_contains($seccion, 'lectura_factura_foto') && str_contains($seccion, 'integrations/ia-anthropic.md'));
foreach ([400, 403, 413, 422, 429, 502, 503] as $codigo) {
    wa_chk("la tabla de respuestas de la seccion cubre el $codigo", preg_match('~\|\s*' . $codigo . '\s*\|~', $seccion) === 1);
}
wa_chk('la seccion lista los textos fijos que ve la persona', str_contains($seccion, 'La lectura por foto no está disponible ahora. Registra la compra a mano.') && str_contains($seccion, 'Esta función no está activada para tu empresa.'));

$auditoria = lfc_leer('docs/modules/auditoria.md');
wa_chk('auditoria.md nombra LECTURA_FOTO en el vocabulario y en la tabla de acciones', substr_count($auditoria, 'LECTURA_FOTO') >= 2 && preg_match('~^\| `LECTURA_FOTO` \| `gastos` \|~m', $auditoria) === 1);
wa_chk('docs/README.md enlaza integrations/ia-anthropic.md', str_contains(lfc_leer('docs/README.md'), '(integrations/ia-anthropic.md)'));

// ---------------------------------------------------------------------------
echo "E) El repositorio es publico: ninguna llave de Anthropic\n";
$raiz = realpath(__DIR__ . '/..');
$extensiones = ['php', 'sql', 'md', 'json', 'yml', 'yaml', 'txt', 'html', 'js', 'example', 'ini', 'htaccess'];
$revisados = 0;
$conLlave = [];
foreach (['src', 'tools', 'docs', 'db', 'config', '.github'] as $carpeta) {
    if (!is_dir($raiz . '/' . $carpeta)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz . '/' . $carpeta, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $archivo) {
        if (!$archivo->isFile() || !in_array(strtolower($archivo->getExtension()), $extensiones, true) || $archivo->getSize() > 5000000) {
            continue;
        }
        $revisados++;
        if (preg_match('/sk-ant-[A-Za-z0-9_-]{20,}/', (string) file_get_contents($archivo->getPathname())) === 1) {
            $conLlave[] = substr($archivo->getPathname(), strlen($raiz) + 1);
        }
    }
}
$revisados++;
if (preg_match('/sk-ant-[A-Za-z0-9_-]{20,}/', (string) file_get_contents($raiz . '/.env.example')) === 1) {
    $conLlave[] = '.env.example';
}
wa_chk("ningun archivo de texto del repo ($revisados revisados) tiene algo con forma de llave de Anthropic", $conLlave === [] && $revisados > 100, $conLlave);
wa_chk('el detector funciona: reconoce una llave con la forma real (inventada aqui, no es una llave)', preg_match('/sk-ant-[A-Za-z0-9_-]{20,}/', 'sk-ant-' . 'api03-' . str_repeat('x', 40)) === 1
    && preg_match('/sk-ant-[A-Za-z0-9_-]{20,}/', 'sk-ant-api03-...') === 0);

// ---------------------------------------------------------------------------
echo "F) La linea base de pruebas\n";
$base = lfc_leer('tools/express_baseline.php');
$json = json_decode(lfc_leer('tools/express_golden/baseline_suites.json'), true);
$suites = is_array($json) && is_array($json['suites'] ?? null) ? $json['suites'] : [];
foreach (['test_lectura_factura', 'test_probar_lectura_factura', 'test_ia_lectura_uso', 'test_lectura_factura_servicio', 'test_lectura_factura_cableado'] as $suite) {
    $archivo = $suite . '.php';
    wa_chk("$archivo esta en BASELINE_SUITES", str_contains($base, "['archivo' => '$archivo', 'pinned' => false],"));
    $e = $suites[$archivo] ?? null;
    wa_chk("$archivo esta en baseline_suites.json: estado OK, 0 fallos, 0 saltadas y un total", is_array($e) && ($e['estado'] ?? null) === 'OK' && ($e['fallos'] ?? null) === 0 && ($e['saltadas'] ?? null) === 0
        && is_int($e['total'] ?? null) && $e['total'] > 0 && ($e['pinned'] ?? null) === false, $e);
}
wa_chk('test_anthropic_client.php NO esta en la linea base (su ultima seccion lee el entorno de la maquina)', !str_contains($base, 'test_anthropic_client.php'));

wa_fin();
