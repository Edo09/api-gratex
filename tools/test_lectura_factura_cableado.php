<?php
/**
 * test_lectura_factura_cableado.php — Que la lectura de facturas por foto este cableada donde debe: la ruta del
 * controlador de gastos, la bandera de capacidad de /api/branding, el .env.example, los documentos, la linea base de
 * pruebas y que ninguna llave de un proveedor de IA (Anthropic, OpenAI, Google) viva en el repositorio (que es publico).
 * Las reglas puras, el contador y el flujo tienen sus suites (test_lectura_factura.php, test_ia_lectura_uso.php,
 * test_lectura_factura_servicio.php) y la cadena de proveedores, las suyas (test_lectura_factura_cadena.php y las de cada proveedor).
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md): el controlador y el de branding hablan con MySQL y con el
 * servidor y no se cargan aqui, asi que el cableado se fija por el texto de los archivos (como test_gastos_envio_cableado.php).
 * Lo que esta suite fija:
 *   A) gastosController.php: la cabecera documenta POST /api/gastos/leer-factura; su rama va ANTES de la lectura del
 *      cuerpo JSON del alta; el manejador pide sus archivos DENTRO de la funcion (si falta uno solo falla esta ruta),
 *      arma la cadena de proveedores del entorno (LecturaFacturaCadena::desdeEntorno),
 *      registra el cierre de la reserva, sube el limite de tiempo, trata un post_max_size desbordado como archivo pesado,
 *      saca la empresa de TenantResolver y anota en la bitacora con AuditLogger.
 *   B) brandingController.php: la bandera lectura_factura_foto se calcula dentro de un try que cae en false y con is_file
 *      antes de cada require (el servidor se sube a mano, por partes: un require fallido es fatal y el try no lo atrapa),
 *      con todos los archivos de la cadena en esa lista; la bandera es «hay al menos un proveedor con llaves y modelo».
 *   C) .env.example: las cinco variables IA_* y IA_PROVEEDORES, comentadas y cada comentario en su propia linea (loadEnv no
 *      corta comentarios al final de una linea); el aviso de que una llave de plan gratis solo va con el piloto de pruebas.
 *   D) Documentos: la guia de la integracion (docs/integrations/ia-proveedores.md: la cadena y sus reglas, las variables, el contador,
 *      como apagar, la privacidad por proveedor y la regla de apertura, como medir un par, el orden de despliegue y que mirar si falla),
 *      la seccion de gastos, la fila de auditoria, la de schema.md, el indice y el estado del spec.
 *   E) Ninguna llave de Anthropic (sk-ant-...), de OpenAI (sk-... o sk-proj-...) ni de Google (AIza...) en src, tools, docs,
 *      db, config, .github ni .env.example.
 *   F) Las suites de esta entrega estan en la linea base: las cinco de la lectura por foto en BASELINE_SUITES y en baseline_suites.json, y las
 *      seis de la cadena de proveedores en BASELINE_SUITES (su entrada del JSON, la escribe --capturar tras el commit: si ya esta, tiene que ser sana).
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

/** Una seccion de un documento: desde su encabezado (por ejemplo «## Privacidad») hasta el siguiente «## » o el fin. '' si no existe. */
function lfc_seccion(string $texto, string $encabezado): string
{
    $ini = strpos($texto, "\n" . $encabezado . "\n");
    if ($ini === false) {
        return '';
    }
    $ini++;
    $fin = strpos($texto, "\n## ", $ini + strlen($encabezado));
    return substr($texto, $ini, ($fin === false ? strlen($texto) : $fin) - $ini);
}

/** Las filas de una tabla markdown cuya primera celda es $celda (por ejemplo «`IA_PROVEEDORES`», «**Gemini**» o «502»). */
function lfc_filas(string $texto, string $celda): array
{
    preg_match_all('~^\|\s*' . preg_quote($celda, '~') . '\s*\|.*$~m', $texto, $m);
    return $m[0];
}

/** El texto con todo espacio en blanco (saltos de linea y sangrias incluidos) vuelto un solo espacio: una frase partida por el ajuste de lineas de la guia sigue siendo la misma frase. */
function lfc_plano(string $texto): string
{
    return trim(preg_replace('/\s+/u', ' ', $texto) ?? $texto);
}

/** Los fragmentos que NO estan en $texto (vacio = estan todos). No distingue un salto de linea de un espacio. */
function lfc_faltan(string $texto, array $fragmentos): array
{
    $plano = lfc_plano($texto);
    return array_values(array_filter($fragmentos, static fn (string $f): bool => !str_contains($plano, lfc_plano($f))));
}

/** ¿Aparecen las piezas en $texto en este orden (cada una despues de la anterior)? */
function lfc_orden(string $texto, array $piezas): bool
{
    $texto = lfc_plano($texto);
    $desde = 0;
    foreach ($piezas as $pieza) {
        $pieza = lfc_plano($pieza);
        $pos = strpos($texto, $pieza, $desde);
        if ($pos === false) {
            return false;
        }
        $desde = $pos + strlen($pieza);
    }
    return true;
}

/** ¿Es la entrada de una suite en baseline_suites.json una captura sana? (OK, sin fallos ni saltadas, con un total y sin fijar). */
/**
 * Los archivos que carga un archivo PHP con require / require_once / include / include_once, y lo que no se supo leer.
 * Solo entiende la forma `require_once __DIR__ . '/ruta';` (la de todo src/Utils/Ia): cualquier otra queda en 'raros', para que
 * la comprobacion no sea ciega. Mira los tokens, no el texto: un require dentro de un comentario no cuenta.
 *
 * @return array{ok: list<string>, raros: list<string>}  rutas absolutas con «/»
 */
function lfc_requeridos(string $archivo): array
{
    $texto = @file_get_contents($archivo);
    if ($texto === false) {
        return ['ok' => [], 'raros' => [basename($archivo) . ': no se pudo leer']];
    }
    $tokens = token_get_all($texto);
    $dir = dirname($archivo);
    $ok = [];
    $raros = [];
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
            continue;
        }
        $expresion = '';
        for ($j = $i + 1; $j < $n; $j++) {
            $t = $tokens[$j];
            $s = is_array($t) ? $t[1] : $t;
            if ($s === ';') {
                break;
            }
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT], true)) {
                continue;
            }
            $expresion .= $s;
        }
        if (preg_match("~^__DIR__\\.'([^']+)'$~", $expresion, $m) === 1) {
            $real = realpath($dir . $m[1]);
            $ok[] = str_replace('\\', '/', $real !== false ? $real : $dir . $m[1]);
        } else {
            $raros[] = basename($archivo) . ': ' . $expresion;
        }
    }
    return ['ok' => $ok, 'raros' => $raros];
}

/**
 * Todo lo que se carga, directa o indirectamente, a partir de esos archivos (ellos incluidos).
 *
 * @param list<string> $inicio
 * @return array{archivos: list<string>, raros: list<string>}  rutas absolutas con «/»
 */
function lfc_cierre(array $inicio): array
{
    $vistos = [];
    $raros = [];
    $pendientes = array_map(static fn (string $f): string => str_replace('\\', '/', (string) realpath($f)), $inicio);
    while ($pendientes !== []) {
        $f = array_pop($pendientes);
        if (isset($vistos[$f])) {
            continue;
        }
        $vistos[$f] = true;
        $r = lfc_requeridos($f);
        $raros = array_merge($raros, $r['raros']);
        foreach ($r['ok'] as $dependencia) {
            if (!isset($vistos[$dependencia])) {
                $pendientes[] = $dependencia;
            }
        }
    }
    return ['archivos' => array_keys($vistos), 'raros' => $raros];
}

/** Las rutas de la lista $archivos de brLecturaFacturaFoto, resueltas contra la carpeta del controlador, en el orden escrito. */
function lfc_lista_branding(string $funcion, string $dirControlador): array
{
    if (preg_match('~\$archivos\s*=\s*\[(.*?)\];~s', $funcion, $m) !== 1) {
        return [];
    }
    preg_match_all("~__DIR__\\s*\\.\\s*'([^']+)'~", $m[1], $rutas);
    return array_map(static function (string $rel) use ($dirControlador): string {
        $real = realpath($dirControlador . $rel);
        return str_replace('\\', '/', $real !== false ? $real : $dirControlador . $rel);
    }, $rutas[1]);
}

/** Lo que carga la cadena y la lista del branding no trae (vacio = la lista cubre todo). */
function lfc_faltan_en_lista(array $cierre, array $lista): array
{
    return array_values(array_diff($cierre, $lista));
}

/** Corre $fn con esas variables puestas (por putenv) y todas las IA_* y ANTHROPIC_* del proceso quitadas; al terminar, todo como estaba. */
function lfc_con_entorno(array $vars, callable $fn)
{
    $nombres = array_keys($vars);
    foreach (array_merge(array_keys(getenv()), array_keys($_ENV)) as $n) {
        if (preg_match('/^(IA_|ANTHROPIC_)/', (string) $n) === 1) {
            $nombres[] = (string) $n;
        }
    }
    $previo = [];
    foreach (array_unique($nombres) as $n) {
        $previo[$n] = [getenv($n), array_key_exists($n, $_ENV), $_ENV[$n] ?? null];
        putenv($n);
        unset($_ENV[$n]);
    }
    try {
        foreach ($vars as $n => $v) {
            putenv($n . '=' . $v);
        }
        return $fn();
    } finally {
        foreach ($previo as $n => [$proceso, $teniaEnv, $valorEnv]) {
            putenv($proceso === false ? $n : $n . '=' . $proceso);
            if ($teniaEnv) {
                $_ENV[$n] = $valorEnv;
            } else {
                unset($_ENV[$n]);
            }
        }
    }
}

function lfc_entrada_sana($e): bool
{
    return is_array($e) && ($e['estado'] ?? null) === 'OK' && ($e['fallos'] ?? null) === 0 && ($e['saltadas'] ?? null) === 0
        && is_int($e['total'] ?? null) && $e['total'] > 0 && ($e['pinned'] ?? null) === false;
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
foreach (['TenantResolver.php', 'AuditLogger.php', 'Utils/Ia/LecturaFactura.php', 'Utils/Ia/IaLecturaUso.php', 'Utils/Ia/LecturaFacturaCadena.php', 'Utils/Ia/LecturaFacturaServicio.php'] as $requerido) {
    wa_chk("pide $requerido DENTRO de la funcion", str_contains($fn, "require_once __DIR__ . '/../" . $requerido . "'"));
}
wa_chk('ya no pide AnthropicClient.php ni nombra la clase: lo pide la cadena (que trae a todos los proveedores)', !str_contains($fn, 'AnthropicClient'));
$ini = (int) strpos($gc, 'function ');
wa_chk('antes de la primera funcion (el arranque de todas las rutas) no se pide nada de Utils/Ia', !str_contains((string) substr($gc, 0, $ini), 'Utils/Ia/'));
wa_chk('en todo el archivo Utils/Ia solo aparece dentro de handleGastoLeerFactura', substr_count($gc, 'Utils/Ia/') === substr_count($fn, 'Utils/Ia/'));
wa_chk('usa la configuracion del entorno (LecturaFactura::configuracionDeEntorno)', str_contains($fn, 'LecturaFactura::configuracionDeEntorno()'));
wa_chk('usa los proveedores del entorno (LecturaFacturaCadena::desdeEntorno) y el contador real', str_contains($fn, 'LecturaFacturaCadena::desdeEntorno()') && str_contains($fn, 'new IaLecturaUso()'));
preg_match('~set_time_limit\((\d+)\)~', $fn, $mTiempo);
wa_chk('el limite de tiempo de PHP (set_time_limit) deja al menos 10 s de margen sobre el presupuesto de la cadena (45 s): la cadena no pasa de ese presupuesto',
    isset($mTiempo[1]) && (int) $mTiempo[1] >= LecturaFactura::PRESUPUESTO_SEG + 10, $mTiempo[1] ?? null);
wa_chk('sube el limite de tiempo (set_time_limit) y saca el presupuesto de max_execution_time', str_contains($fn, 'set_time_limit(') && str_contains($fn, 'LecturaFactura::presupuestoSeg((int) ini_get(\'max_execution_time\'))'));
wa_chk('el tope de bytes sale de upload_max_filesize y post_max_size', str_contains($fn, "LecturaFactura::limiteBytes((string) ini_get('upload_max_filesize'), (string) ini_get('post_max_size'))"));
// El orden de la firma: (cadena, contador, configuracion, tope de bytes, presupuesto en segundos, bitacora). Un orden
// equivocado solo se veria en produccion: el manejador no se ejecuta aqui (tocaria el entorno de llaves).
$orden = ['new LecturaFacturaServicio(', 'LecturaFacturaCadena::desdeEntorno()', 'new IaLecturaUso()', 'LecturaFactura::configuracionDeEntorno()', 'LecturaFactura::limiteBytes(',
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
wa_chk('usa las mismas puertas que la ruta: LecturaFactura::disponibilidad con los proveedores del entorno (hayProveedores)', str_contains($bf, 'LecturaFactura::disponibilidad(') && str_contains($bf, 'LecturaFactura::configuracionDeEntorno()')
    && str_contains($bf, 'LecturaFacturaCadena::desdeEntorno()') && str_contains($bf, '->hayProveedores()'));
wa_chk('...y ya no mira solo las llaves de Anthropic', !str_contains($bf, 'AnthropicClient::desdeEntorno()') && !str_contains($bf, '->tieneClaves()'));
wa_chk('si no hay proveedores lo anota en el log (avisarSiApagada): la puerta se calcula una vez y el aviso va antes de disponibilidad()',
    str_contains($bf, '$cadena->avisarSiApagada();') && str_contains($bf, 'if (!$hayProveedores)') && lfc_antes($bf, '$cadena->hayProveedores()', '->avisarSiApagada()')
    && lfc_antes($bf, '->avisarSiApagada()', 'LecturaFactura::disponibilidad('));
// La funcion de verdad, con los archivos de verdad: el controlador toca MySQL y la sesion y no se carga aqui, asi que se saca el texto de
// la funcion y se corre con el entorno puesto (las rutas __DIR__ pasan a ser las de src/).
$srcDir = str_replace('\\', '/', (string) realpath(__DIR__ . '/../src'));
$definida = false;
if (!function_exists('brLecturaFacturaFoto')) {
    try {
        eval(str_replace("__DIR__ . '/../Utils/", "'" . $srcDir . "/Utils/", $bf));
        $definida = function_exists('brLecturaFacturaFoto');
    } catch (Throwable $e) {
        $definida = false;
    }
}
wa_chk('...y la funcion se puede correr aqui, con las rutas de src/ (para probar la bandera de verdad)', $definida);
if ($definida) {
    $bandera = static function (array $vars): array {
        [$r, $ex, $log] = wa_con_log(static fn (): bool => lfc_con_entorno($vars, static fn (): bool => brLecturaFacturaFoto(5)));
        return [$ex === null ? $r : get_class($ex) . ': ' . $ex->getMessage(), $log];
    };
    [$r, $log] = $bandera([]);
    wa_chk('bandera con el entorno vacio (la funcion sin configurar: lo de hoy en produccion): false y el log en silencio', $r === false && $log === '', [$r, $log]);
    [$r, $log] = $bandera(['ANTHROPIC_API_KEYS' => 'llave-falsa-del-cableado']);
    wa_chk('bandera con llaves de Anthropic (lo de siempre): true y en silencio', $r === true && $log === '', [$r, $log]);
    [$r, $log] = $bandera(['IA_PROVEEDORES' => 'antropic', 'ANTHROPIC_API_KEYS' => 'llave-falsa-del-cableado']);
    wa_chk('IA_PROVEEDORES mal escrito: false y el log dice por que (el omitido y «apagada»), sin la llave',
        $r === false && str_contains($log, 'proveedor "antropic" omitido') && str_contains($log, 'apagada') && !str_contains($log, 'llave-falsa-del-cableado'), [$r, $log]);
    [$r, $log] = $bandera(['IA_PROVEEDORES' => 'anthropic,openai', 'ANTHROPIC_API_KEYS' => 'llave-falsa-del-cableado', 'IA_OPENAI_LLAVES' => 'llave-falsa-de-openai']);
    wa_chk('con un proveedor sano y otro incompleto: true y en silencio (el omitido se anota en cada lectura)', $r === true && $log === '', [$r, $log]);
}
// Los archivos de la cadena van todos en la lista que se comprueba con is_file: el servidor se sube a mano, por partes, y uno que
// falte seria un require fatal (el try no lo atrapa) en la respuesta de CADA empresa, no solo en la lectura por foto.
$etapa1 = ['LecturaFactura.php', 'AnthropicClient.php', 'IaLecturaUso.php', 'LecturaFacturaServicio.php', 'IaProveedor.php', 'IaProveedorAnthropic.php', 'IaClienteLlaves.php', 'IaProveedorCompatible.php', 'IaProveedorGemini.php', 'IaProveedores.php', 'LecturaFacturaCadena.php'];
preg_match('~\$archivos\s*=\s*\[(.*?)\];~s', $bf, $mLista);
preg_match_all("~Utils/Ia/(\\w+\\.php)'~", $mLista[1] ?? '', $mNombres);
$nombresDeLaLista = $mNombres[1];
foreach ($etapa1 as $archivoEtapa) {
    wa_chk("la lista de archivos de brLecturaFacturaFoto incluye $archivoEtapa", in_array($archivoEtapa, $nombresDeLaLista, true), $nombresDeLaLista);
}
preg_match_all('~require_once\s+\$archivos\[(\d+)\]\s*;~', $bf, $mIndices);
$pedidos = array_map(static fn ($i): string => $nombresDeLaLista[(int) $i] ?? '?', $mIndices[1]);
sort($pedidos);
wa_chk('solo se piden LecturaFactura.php y LecturaFacturaCadena.php (esta trae al resto), y siempre un elemento de la lista ya comprobada', $pedidos === ['LecturaFactura.php', 'LecturaFacturaCadena.php'] && substr_count($bf, 'require_once') === 2, $pedidos);
// Lo que carga la cadena, calculado del codigo y no de otra lista a mano: un adaptador nuevo que alguien suma a IaProveedores y olvida en la
// lista de arriba haria fatal el branding de TODAS las empresas durante una subida a mano por partes.
$dirControlador = (string) realpath(__DIR__ . '/../src/Controllers');
$listaAbs = lfc_lista_branding($bf, $dirControlador);
preg_match_all('~require_once\s+\$archivos\[(\d+)\]\s*;~', $bf, $mIndices);
$inicioCierre = array_map(static fn ($i): string => $listaAbs[(int) $i] ?? '', $mIndices[1]);
$cierre = lfc_cierre($inicioCierre);
wa_chk('el cierre se calcula bien: entiende todos los require y trae los 9 archivos de la cadena (LecturaFactura, LecturaFacturaCadena y lo que ellos cargan)', $cierre['raros'] === [] && count($cierre['archivos']) >= 9, [$cierre['raros'], array_map('basename', $cierre['archivos'])]);
$sinLista = lfc_faltan_en_lista($cierre['archivos'], $listaAbs);
wa_chk('todo lo que cargan LecturaFactura.php y LecturaFacturaCadena.php, directa o indirectamente, esta en la lista que brLecturaFacturaFoto comprueba con is_file', $sinLista === [], array_map('basename', $sinLista));
// La comprobacion sirve: sobre un arbol de mentira encuentra el archivo que la lista olvida, no se deja engañar por un comentario y reporta lo que no entiende.
$tmpCierre = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lfc_cierre_' . getmypid();
@mkdir($tmpCierre . DIRECTORY_SEPARATOR . 'Ia', 0777, true);
file_put_contents($tmpCierre . '/Ia/A.php', "<?php\nrequire_once __DIR__ . '/B.php';\n");
file_put_contents($tmpCierre . '/Ia/B.php', "<?php\n// require_once __DIR__ . '/Comentado.php';\nrequire_once __DIR__ . '/C.php';\n");
file_put_contents($tmpCierre . '/Ia/C.php', "<?php\n");
file_put_contents($tmpCierre . '/Ia/D.php', "<?php\nrequire_once dirname(__DIR__) . '/x.php';\n");
$falso = lfc_cierre([$tmpCierre . '/Ia/A.php']);
$nombresFalso = array_map('basename', $falso['archivos']);
sort($nombresFalso);
wa_chk('el cierre sigue los require de un archivo a otro (A carga B, B carga C) y no cuenta el de un comentario', $nombresFalso === ['A.php', 'B.php', 'C.php'] && $falso['raros'] === [], [$nombresFalso, $falso['raros']]);
$listaFalsa = [str_replace('\\', '/', (string) realpath($tmpCierre . '/Ia/A.php')), str_replace('\\', '/', (string) realpath($tmpCierre . '/Ia/B.php'))];
wa_chk('...y si la lista se olvida de C.php, lfc_faltan_en_lista lo encuentra', array_map('basename', lfc_faltan_en_lista($falso['archivos'], $listaFalsa)) === ['C.php'], lfc_faltan_en_lista($falso['archivos'], $listaFalsa));
$rara = lfc_cierre([$tmpCierre . '/Ia/D.php']);
wa_chk('...y una forma de require que no entiende (dirname(__DIR__)) la reporta en vez de ignorarla', count($rara['raros']) === 1 && str_contains($rara['raros'][0], 'D.php'), $rara['raros']);
foreach (['A', 'B', 'C', 'D'] as $f) {
    @unlink($tmpCierre . '/Ia/' . $f . '.php');
}
@rmdir($tmpCierre . '/Ia');
@rmdir($tmpCierre);
wa_chk('la bandera es true solo si la funcion esta activa para esa empresa', preg_match("~\\['activa'\\]\\s*===\\s*true~", $bf) === 1);
wa_chk('en todo el archivo Utils/Ia solo aparece dentro de brLecturaFacturaFoto (un branding sin esos archivos sigue vivo)', substr_count($bc, 'Utils/Ia/') === substr_count($bf, 'Utils/Ia/') && substr_count($bf, 'Utils/Ia/') >= 2);
wa_chk('el comentario explica la bandera: las llaves, el piloto, el tope y que ante la duda es false', str_contains($bc, 'IA_LECTURA_EMPRESAS') && str_contains($bc, 'IA_LECTURAS_MES_MAX'));
wa_chk('...y que es «al menos un proveedor con llaves y modelo» (ya no solo las llaves de Anthropic)', str_contains($bc, 'al menos un proveedor con llaves y modelo') && !str_contains($bc, 'hay llaves de Anthropic en el servidor'));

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
// Los comentarios del .env.example vienen en varias lineas con «# »: se juntan para buscar una frase.
$envPlano = (string) preg_replace('~[ \t]*\n#[ \t]*~', ' ', $envEjemplo);
wa_chk('el .env.example documenta IA_PROVEEDORES, comentada y en su propia linea', preg_match('~^# IA_PROVEEDORES=anthropic$~m', $envEjemplo) === 1 && preg_match('~^IA_PROVEEDORES=~m', $envEjemplo) === 0);
wa_chk('...explica que es una lista en orden, que vacia o ausente es solo anthropic y que cada proveedor de la lista recibe las facturas',
    str_contains($envPlano, 'IA_PROVEEDORES es la lista') && str_contains($envPlano, 'Vacio o ausente = solo anthropic') && str_contains($envPlano, 'Cada proveedor de la lista recibe las facturas'));
wa_chk('...y avisa que una llave de plan gratis o de prueba solo va con IA_LECTURA_EMPRESAS limitado a la empresa de pruebas y con facturas de prueba',
    preg_match('~plan gratis o de prueba.{0,160}IA_LECTURA_EMPRESAS.{0,120}empresa de pruebas.{0,80}facturas de prueba~is', $envPlano) === 1);
wa_chk('ya no dice que «Vacio = la lectura por foto queda apagada» sin mas (con otro proveedor en la lista no es cierto)', !str_contains($envEjemplo, '# Vacio = la lectura por foto queda apagada.')
    && str_contains($envPlano, 'queda apagada') && str_contains($envPlano, 'otro proveedor de IA_PROVEEDORES'));
wa_chk('el modelo, el esfuerzo y los fallbacks se marcan como de Anthropic: solo valen para el proveedor anthropic',
    str_contains($envPlano, 'Modelo de Anthropic') && str_contains($envPlano, 'Solo valen para el proveedor anthropic') && str_contains($envPlano, 'Solo anthropic: si el modelo rehusa'));
wa_chk('la seccion de llaves de Anthropic sigue ahi (ANTHROPIC_API_KEYS vacia)', preg_match('~^ANTHROPIC_API_KEYS=$~m', $envEjemplo) === 1);
// Los proveedores compatibles (T11): todo comentado y sin valores de ejemplo que se parezcan a una llave o a un modelo.
wa_chk('el .env.example documenta IA_OPENAI_LLAVES e IA_OPENAI_MODELO, comentadas y sin valor (los identificadores de modelo cambian: no se sugiere uno)',
    preg_match('~^# IA_OPENAI_LLAVES=$~m', $envEjemplo) === 1 && preg_match('~^# IA_OPENAI_MODELO=$~m', $envEjemplo) === 1 && preg_match('~^IA_OPENAI_(LLAVES|MODELO|URL|PDF)=~m', $envEjemplo) === 0);
wa_chk('...y explica que openai ya trae su direccion (IA_OPENAI_URL solo para un proxy propio) y que lee PDF (IA_OPENAI_PDF=no lo apaga)',
    preg_match('~openai.{0,200}ya trae su direccion.{0,80}IA_OPENAI_URL solo para un proxy propio~is', $envPlano) === 1 && str_contains($envPlano, 'IA_OPENAI_PDF=no lo apaga'));
// Gemini (T13): adaptador propio. Comentado, sin valores, y con la advertencia de su plan gratis a la vista.
wa_chk('el .env.example documenta IA_GEMINI_LLAVES e IA_GEMINI_MODELO, comentadas y sin valor (los identificadores de modelo cambian: no se sugiere uno)',
    preg_match('~^# IA_GEMINI_LLAVES=$~m', $envEjemplo) === 1 && preg_match('~^# IA_GEMINI_MODELO=$~m', $envEjemplo) === 1 && preg_match('~^IA_GEMINI_(LLAVES|MODELO|URL|PDF)=~m', $envEjemplo) === 0);
wa_chk('...y explica que Gemini tiene adaptador propio y ya trae su direccion (no lleva IA_GEMINI_URL) y que lee PDF (IA_GEMINI_PDF=no lo apaga)',
    preg_match('~Gemini \(Google AI Studio\).{0,120}adaptador propio.{0,120}ya trae su direccion.{0,80}IA_GEMINI_URL~is', $envPlano) === 1 && str_contains($envPlano, 'IA_GEMINI_PDF=no lo apaga'));
wa_chk('...la advertencia de su plan GRATIS: usa lo que se le manda para mejorar los productos de Google y sus terminos prohiben la informacion personal o confidencial; solo una llave de pago sirve para facturas reales',
    preg_match('~Gemini.{0,700}plan GRATIS.{0,160}mejorar los productos de Google.{0,200}informacion personal o confidencial.{0,200}llave de plan de pago.{0,80}facturas reales~is', $envPlano) === 1);
wa_chk('...y que en el piloto solo va con IA_LECTURA_EMPRESAS limitado a la empresa de pruebas',
    preg_match('~Gemini.{0,900}piloto.{0,120}IA_LECTURA_EMPRESAS limitado a la empresa de pruebas~is', $envPlano) === 1);
wa_chk('...y el medidor se nombra: la herramienta de prueba con --proveedor=gemini antes de ponerlo en IA_PROVEEDORES', str_contains($envPlano, 'tools/probar_lectura_factura.php --proveedor=gemini antes de ponerlo en IA_PROVEEDORES'));
wa_chk('el repositorio es publico: el .env.example no trae nada que se parezca a una llave de Google (AIza...) ni de otro proveedor (sk-...)', !str_contains($envEjemplo, 'AIza') && preg_match('~\bsk-[A-Za-z0-9_-]{20,}~', $envEjemplo) === 0);
wa_chk('...y el bloque de cualquier otro proveedor compatible: IA_<NOMBRE>_LLAVES, _MODELO, _URL y _PDF, con groq de ejemplo, comentadas y sin valores',
    preg_match('~^# IA_GROQ_LLAVES=$~m', $envEjemplo) === 1 && preg_match('~^# IA_GROQ_MODELO=$~m', $envEjemplo) === 1 && preg_match('~^# IA_GROQ_URL=$~m', $envEjemplo) === 1
    && preg_match('~^# IA_GROQ_PDF=no$~m', $envEjemplo) === 1 && preg_match('~^IA_GROQ_~m', $envEjemplo) === 0 && str_contains($envPlano, 'IA_<NOMBRE>_PDF=si'));
wa_chk('...que su direccion es obligatoria (solo openai trae la suya) y va por https (http solo hacia localhost)',
    preg_match('~direccion.{0,80}obligatoria.{0,120}solo OpenAI trae la suya.{0,120}https.{0,60}http solo hacia localhost~is', $envPlano) === 1);
wa_chk('...la advertencia de NVIDIA: su catalogo gratis no sirve para facturas reales; solo un endpoint propio o de pago, con su IA_NVIDIA_URL',
    preg_match('~NVIDIA.{0,120}catalogo gratis.{0,40}NO sirve para facturas reales.{0,200}endpoint propio o de pago.{0,80}IA_NVIDIA_URL~is', $envPlano) === 1);
wa_chk('...y la regla de apertura: llave de plan gratis o de prueba solo con IA_LECTURA_EMPRESAS limitado a la empresa de pruebas; antes de abrir a clientes, toda llave de pago',
    preg_match('~Regla de apertura.{0,120}plan gratis o de prueba solo se usa con IA_LECTURA_EMPRESAS.{0,120}empresa de pruebas.{0,160}toda llave de la cadena es de pago~is', $envPlano) === 1);

// ---------------------------------------------------------------------------
echo "D) Documentos\n";
$guia = lfc_leer('docs/integrations/ia-proveedores.md');
$guiaP = lfc_plano($guia);
wa_chk('existe docs/integrations/ia-proveedores.md y la guia vieja (ia-anthropic.md) ya no esta: no quedan dos guias que se contradigan',
    $guia !== '' && !is_file(__DIR__ . '/../docs/integrations/ia-anthropic.md'));
foreach (['docs/database/schema.md', 'docs/modules/gastos.md', 'docs/README.md'] as $doc) {
    wa_chk("$doc enlaza integrations/ia-proveedores.md", str_contains(lfc_leer($doc), 'integrations/ia-proveedores.md'));
}
foreach (['docs/database/schema.md', 'docs/modules/gastos.md', 'docs/modules/auditoria.md', 'docs/README.md', 'src/Controllers/gastosController.php', '.env.example'] as $doc) {
    wa_chk("$doc ya no cita la guia vieja (ia-anthropic)", !str_contains(lfc_leer($doc), 'ia-anthropic'));
}
wa_chk('el .env.example (en sus dos lugares) y el controlador de gastos (en sus dos comentarios) citan docs/integrations/ia-proveedores.md',
    substr_count($envEjemplo, 'docs/integrations/ia-proveedores.md') >= 2 && substr_count($gc, 'docs/integrations/ia-proveedores.md') >= 2);
wa_chk('el estado de la guia es honesto: construida y probada con pruebas automaticas, sin una sola llamada real, y falta medir cada proveedor con facturas reales',
    preg_match('~\*\*Estado \(2026-12-13\):\*\* construida y probada con pruebas automáticas~u', $guiaP) === 1 && str_contains($guiaP, 'sin una sola llamada real') && str_contains($guiaP, 'medir cada proveedor'));

// Las variables: cada una nombrada y con su fila en la tabla.
$tablaVars = lfc_seccion($guia, '## Las variables');
wa_chk('la guia tiene la seccion «Las variables»', $tablaVars !== '');
foreach (array_merge(['IA_PROVEEDORES', 'ANTHROPIC_API_KEYS', 'IA_<NOMBRE>_LLAVES', 'IA_<NOMBRE>_MODELO', 'IA_<NOMBRE>_URL', 'IA_<NOMBRE>_PDF'], $variables) as $v) {
    wa_chk("la guia nombra $v y su tabla de variables le da una fila", str_contains($guia, $v) && lfc_filas($tablaVars, '`' . $v . '`') !== []);
}
foreach (['IA_LECTURA_MODELO', 'IA_LECTURA_ESFUERZO', 'IA_LECTURA_FALLBACKS'] as $v) {
    $fila = implode("\n", lfc_filas($tablaVars, '`' . $v . '`'));
    wa_chk("la fila de $v dice que solo vale para Anthropic", stripos($fila, 'solo anthropic') !== false, $fila);
}
$filaUrl = implode("\n", lfc_filas($tablaVars, '`IA_<NOMBRE>_URL`'));
wa_chk('la fila de IA_<NOMBRE>_URL dice que es obligatoria en todo proveedor compatible menos openai (que ya la trae) y que va por https', preg_match('~obligatoria.{0,200}openai.{0,120}(trae|integrada)~isu', $filaUrl) === 1 && str_contains($filaUrl, 'https'), $filaUrl);
$filaPdf = implode("\n", lfc_filas($tablaVars, '`IA_<NOMBRE>_PDF`'));
wa_chk('la fila de IA_<NOMBRE>_PDF dice que sin ella leen PDF anthropic, gemini y openai y los demas no',
    stripos($filaPdf, 'anthropic') !== false && stripos($filaPdf, 'gemini') !== false && stripos($filaPdf, 'openai') !== false && stripos($filaPdf, 'los demás') !== false, $filaPdf);
wa_chk('la guia trae un ejemplo del .env con la cadena y solo marcadores (<...>) donde van las llaves y los modelos: ni una llave ni un modelo reales',
    preg_match('~^IA_PROVEEDORES=anthropic,\w+~m', $guia) === 1 && preg_match('~^IA_[A-Z]+_LLAVES=<~m', $guia) === 1 && preg_match('~^IA_[A-Z]+_MODELO=<~m', $guia) === 1
    && preg_match('~^(ANTHROPIC_API_KEYS|IA_[A-Z]+_LLAVES|IA_[A-Z]+_MODELO)=(?!<|\s*$)\S~m', $guia) === 0);

// La cadena: las siete reglas del diseno, en lenguaje llano y con sus cifras.
$cadena = lfc_plano(lfc_seccion($guia, '## La cadena de proveedores'));
$reglas = [
    '**Dos niveles.**' => ['IA_PROVEEDORES', 'en orden', 'omitido', 'sin espacios ni mayúsculas', 'apagada', 'GET /api/branding'],
    '**Pasa al siguiente proveedor**' => ['2xx', 'inutilizable', 'otra llave del mismo proveedor'],
    '**No pasa al siguiente proveedor**' => ['no es un comprobante'],
    '**PDF.**' => ['422', LecturaFactura::MSG_SOLO_FOTOS, 'antes de reservar'],
    '**Tiempo.**' => ['45 segundos', '60 %', '3 segundos'],
    '**Cupo y tokens.**' => ['un solo cupo', 'informativos'],
    '**Lo que ve la persona.**' => ['502', '503', 'se devuelve'],
];
wa_chk('la guia tiene la seccion «La cadena de proveedores» con las siete reglas, en este orden: ' . implode(' ', array_keys($reglas)), $cadena !== '' && lfc_orden($cadena, array_keys($reglas)));
$leads = array_keys($reglas);
foreach ($leads as $i => $lead) {
    $ini = strpos($cadena, $lead);
    $fin = isset($leads[$i + 1]) ? strpos($cadena, $leads[$i + 1]) : strlen($cadena);
    $tramo = ($ini !== false && $fin !== false && $fin > $ini) ? substr($cadena, $ini, $fin - $ini) : '';
    $faltan = lfc_faltan($tramo, $reglas[$lead]);
    wa_chk("la regla $lead dice: " . implode(' | ', $reglas[$lead]), $tramo !== '' && $faltan === [], $faltan);
}

// El contador y el costo.
wa_chk('la guia trae la consulta del uso por empresa y mes sobre ia_lectura_uso', preg_match('~SELECT[\s\S]{0,300}FROM ia_lectura_uso~i', $guia) === 1);
wa_chk('...y avisa que la estimacion de costo solo vale si respondio Anthropic (cada proveedor cobra distinto)', preg_match('~solo vale[^.]{0,80}Anthropic~iu', $guiaP) === 1);
wa_chk('...y trae como contar las lecturas por proveedor desde la bitacora (el contador no distingue proveedores), con el proveedor de primer nivel de new_values: un LIKE sobre el texto contaria tambien a los de «fallidos» y a las filas fallidas',
    preg_match('~FROM audit_logs[\s\S]{0,500}LECTURA_FOTO~i', $guia) === 1 && str_contains($guia, "JSON_UNQUOTE(JSON_EXTRACT(new_values, '\$.proveedor'))") && str_contains($guia, 'JSON_VALID(new_values)')
    && preg_match('~GROUP BY[^;]*proveedor~i', $guia) === 1 && !str_contains($guia, "LIKE '%\"proveedor\""));
wa_chk('...y avisa de lo que necesita (las funciones JSON: MySQL 5.7 o MariaDB 10.2) y que no se corrio contra la base real', preg_match('~MySQL 5\.7[^.]{0,80}MariaDB 10\.2~u', $guiaP) === 1 && str_contains($guiaP, 'no se corrió contra la base real'));

// Apagar.
$apagar = lfc_plano(lfc_seccion($guia, '## Apagar la función'));
wa_chk('la guia da las tres formas de apagar: quitar las llaves de TODOS los proveedores de la cadena, IA_LECTURAS_MES_MAX=0 y un piloto sin empresas (IA_LECTURA_EMPRESAS=0)',
    stripos($apagar, 'quitar las llaves de todos los proveedores') !== false && str_contains($apagar, 'IA_LECTURAS_MES_MAX=0') && str_contains($apagar, 'IA_LECTURA_EMPRESAS=0'));
wa_chk('la guia avisa que VACIAR IA_LECTURA_EMPRESAS no apaga: abre la funcion a todas las empresas', stripos($apagar, 'vaciar') !== false && stripos($apagar, 'abre a todas') !== false);
wa_chk('...y que quitar IA_PROVEEDORES tampoco apaga: vuelve a Anthropic solo', preg_match('~quitar `IA_PROVEEDORES`[^.]{0,160}Anthropic solo~iu', $apagar) === 1);

// Privacidad: un renglon por proveedor y la regla de apertura.
$privacidad = lfc_seccion($guia, '## Privacidad');
$privacidadP = lfc_plano($privacidad); // las filas de la tabla se buscan en $privacidad (por lineas); las frases, en esta
wa_chk('la guia tiene la seccion «Privacidad»', $privacidad !== '');
foreach (['Anthropic', 'OpenAI', 'Gemini', 'NVIDIA'] as $proveedor) {
    wa_chk("la tabla de privacidad tiene un renglon para $proveedor", lfc_filas($privacidad, '**' . $proveedor . '**') !== []);
}
wa_chk('...y uno para cualquier otro proveedor compatible con OpenAI', lfc_filas($privacidad, '**Otro compatible con OpenAI**') !== []);
$filaOpenai = implode("\n", lfc_filas($privacidad, '**OpenAI**'));
$filaGemini = implode("\n", lfc_filas($privacidad, '**Gemini**'));
$filaNvidia = implode("\n", lfc_filas($privacidad, '**NVIDIA**'));
wa_chk('el renglon de OpenAI dice que no entrena con los datos de la API salvo que se acepte y guarda registros unos 30 dias', preg_match('~no entrena.{0,200}30 días~isu', $filaOpenai) === 1, $filaOpenai);
wa_chk('el renglon de Gemini separa el plan gratis (usa lo que se le manda para mejorar sus productos y prohibe informacion personal o confidencial) del de pago (no lo usa)',
    preg_match('~plan gratis.{0,200}mejorar.{0,200}personal o confidencial.{0,300}de pago.{0,200}no~isu', $filaGemini) === 1 && str_contains($filaGemini, '55 días'), $filaGemini);
wa_chk('el renglon de NVIDIA dice que el catalogo gratis no entra a la cadena (terminos de prueba: sin produccion ni datos personales) y que solo entra con un endpoint propio o de pago (IA_NVIDIA_URL)',
    preg_match('~catálogo gratis.{0,300}no entra~isu', $filaNvidia) === 1 && preg_match('~endpoint propio o de pago~iu', $filaNvidia) === 1 && str_contains($filaNvidia, 'IA_NVIDIA_URL'), $filaNvidia);
wa_chk('la guia da la regla de apertura: una llave de plan gratis o de prueba solo con IA_LECTURA_EMPRESAS limitado a la empresa de pruebas y facturas de prueba; antes de abrir a clientes toda llave es de pago o de contrato',
    preg_match('~Regla de apertura.{0,200}plan gratis o de prueba.{0,200}IA_LECTURA_EMPRESAS.{0,200}empresa de pruebas.{0,300}de pago o de contrato~isu', $privacidadP) === 1);
wa_chk('...avisa que el codigo no puede saber si una llave es gratis (la regla es de quien opera)', preg_match('~no puede saber[^.]{0,80}gratis~iu', $privacidadP) === 1);
wa_chk('...que con la cadena una factura puede viajar a un segundo proveedor', stripos($privacidadP, 'segundo proveedor') !== false);
wa_chk('...y que un proveedor con llaves puestas pero fuera de IA_PROVEEDORES no se usa', preg_match('~fuera de `IA_PROVEEDORES`[^.]{0,160}no se usa~iu', $privacidadP) === 1);
wa_chk('...y que la foto vive en la memoria de la peticion (ni disco, ni base, ni bitacora, ni error_log)', str_contains($privacidadP, 'memoria de la petición') && stripos($privacidadP, 'error_log') !== false);

// Medir un par (proveedor, modelo) antes de ponerlo en la cadena.
$medir = lfc_plano(lfc_seccion($guia, '## Medir un proveedor antes de ponerlo en la cadena'));
$faltan = lfc_faltan($medir, ['tools/probar_lectura_factura.php', '--proveedor=', '--modelo=', '--tarifa-entrada', '--tarifa-salida', '--esperado', 'unas 20 facturas']);
wa_chk('la guia explica como medir un par: la herramienta con --proveedor, --modelo, las tarifas, --esperado y unas 20 facturas reales', $medir !== '' && $faltan === [], $faltan);
wa_chk('...la regla: ningun par entra a la cadena sin pasar esa prueba', preg_match('~ning[uú]n par.{0,160}sin (pasar|medir)~isu', $medir) === 1);
wa_chk('...que cada lectura gasta dinero real y que con una llave de plan gratis solo se miden facturas de prueba', preg_match('~gasta dinero real~iu', $medir) === 1 && preg_match('~plan gratis.{0,240}facturas de prueba~isu', $medir) === 1);
wa_chk('...y que el orden de la cadena sale de lo medido: primero la calidad y, entre los que empatan, el precio', preg_match('~primero la calidad.{0,120}precio~isu', $medir) === 1);

// Desplegar: front (Vercel) -> migracion -> API (branding al final) -> .env.
$desplegar = lfc_plano(lfc_seccion($guia, '## Desplegar (orden)'));
wa_chk('la guia tiene la seccion «Desplegar (orden)»', $desplegar !== '');
wa_chk('el orden de despliegue es: el front (Vercel) con el aviso generico, la migracion 026, los archivos de la API con brandingController.php AL FINAL y despues el .env con el piloto',
    lfc_orden($desplegar, ['Vercel', '026_ia_lectura_uso.sql', 'brandingController.php', 'IA_LECTURA_EMPRESAS=5']));
$faltan = lfc_faltan($desplegar, array_merge($etapa1, ['gastosController.php']));
wa_chk('...y manda subir cada archivo de la cadena (los de la lista de brandingController) y los dos controladores', $faltan === [], $faltan);
wa_chk('...llaves, modelos, IA_PROVEEDORES y el piloto van en la MISMA edicion del .env: sin IA_LECTURA_EMPRESAS la funcion queda abierta a todas las empresas',
    str_contains($desplegar, 'MISMA edición') && preg_match('~sin `IA_LECTURA_EMPRESAS`.{0,200}a TODAS~isu', $desplegar) === 1);
wa_chk('...el front va ANTES de encender cualquier proveedor que no sea Anthropic (su aviso de privacidad ya no nombra a Anthropic)', preg_match('~front.{0,400}antes de (encender|poner).{0,160}que no sea Anthropic~isu', $desplegar) === 1);
wa_chk('...y la reversa: quitar IA_PROVEEDORES o apagar', stripos($desplegar, 'reversa') !== false && preg_match('~quitar `IA_PROVEEDORES`~iu', $desplegar) === 1);
wa_chk('...y el paso de probar manda a mirar que el boton aparezca y, si no aparece, el error_log (la linea de «apagada» de «Qué mirar si falla»)', preg_match('~Probar en Demo Fiscalo.{0,600}apagada~su', $desplegar) === 1 && str_contains($desplegar, '#qué-mirar-si-falla'));

// Que mirar si falla.
$falla = lfc_plano(lfc_seccion($guia, '## Qué mirar si falla'));
wa_chk('la guia tiene la seccion «Qué mirar si falla»', $falla !== '');
foreach (['[ia]', '[ia:', '[anthropic]', '[IaLecturaUso]', '[LecturaFacturaServicio]', '[LecturaFactura]', 'LECTURA_FOTO'] as $prefijo) {
    wa_chk("la guia explica $prefijo en «Qué mirar si falla»", str_contains($falla, $prefijo));
}
$faltan = lfc_faltan($falla, ['`proveedor`', '`modelo`', '`intento`', '`llave`', '`uso`', '`fallidos`', '`segundos`', '`campos_validos`']);
wa_chk('...y los campos de new_values de la bitacora: proveedor, modelo, intento, llave, uso, fallidos, segundos y campos_validos', $faltan === [], $faltan);
$faltan = lfc_faltan($falla, ['SIN_PROVEEDORES', 'ERROR_INTERNO', 'FALLARON_TODAS', 'SIN_TIEMPO', 'PEDIDO_INVALIDO', 'NO_COMPROBANTE', 'REHUSO', 'TRUNCADA', 'SIN_CONTENIDO', 'JSON_ILEGIBLE']);
wa_chk('...y los codigos de error_message', $faltan === [], $faltan);
$faltan = lfc_faltan($falla, ['la lectura de facturas por foto está apagada', 'IA_PROVEEDORES no deja ningún proveedor', 'GET /api/branding', 'sin `IA_PROVEEDORES` no sale nada']);
wa_chk('...y la linea de «apagada»: cuando sale (la lista escrita a mano no deja ningun proveedor), cuando se repite y que sin IA_PROVEEDORES no sale nada', $faltan === [], $faltan);
wa_chk('...y que «ningún proveedor sirve para este archivo» y SIN_PROVEEDORES son defensivos (la ruta corta antes con 503 o 422): la guia ya no dice que sale con «no hay llaves»',
    preg_match('~SIN_PROVEEDORES[^.]{0,300}(defensiv|no deber[ií]a)~iu', $falla) === 1 && !str_contains($falla, 'no hay llaves o, con un PDF, ninguno lo lee'));

// Lo que la documentacion de los proveedores no confirmo y solo una llamada real despeja; y los limites.
$dudas = lfc_seccion($guia, '## Lo que la documentación no confirmó');
$faltan = lfc_faltan($dudas, ['developer', 'file_data', 'x-goog-api-key', 'thoughtsTokenCount', 'tools/probar_lectura_factura.php']);
wa_chk('la guia lista lo que la documentacion no confirmo: el rol developer y el file_data del PDF de OpenAI; la cabecera x-goog-api-key y los tokens de pensamiento de Gemini; y manda medir antes', $dudas !== '' && $faltan === [], $faltan);
wa_chk('la guia tiene la seccion «Límites conocidos»', lfc_seccion($guia, '## Límites conocidos') !== '');

// gastos.md: la seccion de la lectura por foto habla de la cadena, no de un proveedor.
$gastosDoc = lfc_leer('docs/modules/gastos.md');
wa_chk('gastos.md tiene la seccion «Lectura de factura por foto (IA)»', str_contains($gastosDoc, "\n## Lectura de factura por foto (IA)\n"));
$seccion = lfc_seccion($gastosDoc, '## Lectura de factura por foto (IA)');
$seccionP = lfc_plano($seccion); // las filas de la tabla se buscan en $seccion (por lineas); las frases, en esta
wa_chk('la seccion da la ruta, la bandera y el enlace a la guia', str_contains($seccionP, 'POST /api/gastos/leer-factura') && str_contains($seccionP, 'lectura_factura_foto') && str_contains($seccionP, 'integrations/ia-proveedores.md'));
wa_chk('...y no nombra a Claude ni a Anthropic: lee «con IA» (la cadena puede usar a varios proveedores)', preg_match('~Claude|Anthropic~', $seccionP) === 0 && str_contains($seccionP, 'con IA'));
foreach ([400, 403, 413, 422, 429, 502, 503] as $codigo) {
    wa_chk("la tabla de respuestas de la seccion cubre el $codigo", preg_match('~\|\s*' . $codigo . '\s*\|~', $seccion) === 1);
}
$f422 = implode("\n", lfc_filas($seccion, '422'));
$f502 = implode("\n", lfc_filas($seccion, '502'));
$f503 = implode("\n", lfc_filas($seccion, '503'));
wa_chk('...la fila 422 trae el texto de MSG_SOLO_FOTOS (un PDF y ningun proveedor que lo lea)', str_contains($f422, LecturaFactura::MSG_SOLO_FOTOS), $f422);
wa_chk('...la fila 502 es «un proveedor respondió pero no se pudo leer» y trae el texto de MSG_NO_LEI', stripos($f502, 'un proveedor respondió') !== false && str_contains($f502, LecturaFactura::MSG_NO_LEI), $f502);
wa_chk('...la fila 503 es «sin proveedores, sin empresa, sin contador o ningún proveedor respondió» y trae el texto de MSG_NO_DISPONIBLE',
    str_contains($f503, 'sin proveedores, sin empresa, sin contador o ningún proveedor respondió') && str_contains($f503, LecturaFactura::MSG_NO_DISPONIBLE), $f503);
wa_chk('la seccion lista los textos fijos que ve la persona', str_contains($seccionP, 'La lectura por foto no está disponible ahora. Registra la compra a mano.') && str_contains($seccionP, 'Esta función no está activada para tu empresa.'));
wa_chk('...la bandera es «al menos un proveedor con llaves y modelo»', str_contains($seccionP, 'al menos un proveedor con llaves y modelo'));
wa_chk('...y la bitacora lleva el proveedor y el modelo que leyeron y los intentos fallidos antes de el', str_contains($seccionP, 'el proveedor y el modelo que leyeron') && str_contains($seccionP, 'intentos fallidos'));

// auditoria.md, schema.md y el indice.
$auditoria = lfc_leer('docs/modules/auditoria.md');
wa_chk('auditoria.md nombra LECTURA_FOTO en el vocabulario y en la tabla de acciones', substr_count($auditoria, 'LECTURA_FOTO') >= 2 && preg_match('~^\| `LECTURA_FOTO` \| `gastos` \|~m', $auditoria) === 1);
preg_match('~^\| `LECTURA_FOTO` \| `gastos` \|.*$~m', $auditoria, $mFilaFoto);
$filaFoto = $mFilaFoto[0] ?? '';
$faltan = lfc_faltan($filaFoto, ['`proveedor`', '`modelo`', '`intento`', '`uso`', '`fallidos`', 'SIN_PROVEEDORES', 'ia-proveedores.md#']);
wa_chk('la fila LECTURA_FOTO de auditoria.md describe los campos nuevos (proveedor, modelo, intento, uso, fallidos), el codigo SIN_PROVEEDORES y enlaza la guia; ya no dice uso_anthropic', $filaFoto !== '' && $faltan === [] && !str_contains($filaFoto, 'uso_anthropic'), $faltan);
wa_chk('...y presenta SIN_PROVEEDORES como defensivo (la ruta corta antes con 503 o 422: no deberia verse)', preg_match('~SIN_PROVEEDORES[^.]{0,200}(defensiv|no deber[ií]a)~iu', $filaFoto) === 1, $filaFoto);
$esquemaDoc = lfc_leer('docs/database/schema.md');
preg_match('~^\| `ia_lectura_uso` \|.*$~m', $esquemaDoc, $mFilaUso);
$filaUso = $mFilaUso[0] ?? '';
wa_chk('la fila de ia_lectura_uso en schema.md enlaza la guia nueva, no nombra a Anthropic (el cupo se toma antes de llamar al proveedor de IA) y dice que los tokens son informativos',
    $filaUso !== '' && str_contains($filaUso, 'ia-proveedores.md') && !str_contains($filaUso, 'Anthropic') && stripos($filaUso, 'informativ') !== false, $filaUso);
$indice = lfc_leer('docs/README.md');
preg_match('~^\| \[integrations/ia-proveedores\.md\]\(integrations/ia-proveedores\.md\) \|.*$~m', $indice, $mFilaIndice);
$filaIndice = $mFilaIndice[0] ?? '';
wa_chk('docs/README.md enlaza integrations/ia-proveedores.md con una descripcion de varios proveedores (ya no «IA con Anthropic»)', $filaIndice !== '' && stripos($filaIndice, 'proveedores') !== false && !str_contains($indice, 'IA con Anthropic'), $filaIndice);

// El spec: aprobado y construido, sin declararse «implementado» antes de la prueba en Demo Fiscalo.
$spec = lfc_leer('docs/specs/ia-varios-proveedores.md');
$cabeceraSpec = lfc_plano((string) substr($spec, 0, 1400));
wa_chk('el spec dice «aprobado el 2026-12-13», construido, y que falta medir con facturas reales y la prueba en Demo Fiscalo',
    str_contains($cabeceraSpec, 'aprobado el 2026-12-13') && stripos($cabeceraSpec, 'construido') !== false && str_contains($cabeceraSpec, 'medir con facturas reales') && str_contains($cabeceraSpec, 'Demo Fiscalo'));
wa_chk('...ya no dice «sin construir» ni «Nada de esto está construido», y no se declara «implementado» (eso es despues de la prueba en Demo Fiscalo)',
    !str_contains($cabeceraSpec, 'sin construir') && !str_contains($cabeceraSpec, 'Nada de esto está construido') && stripos($cabeceraSpec, 'implementad') === false);

// ---------------------------------------------------------------------------
echo "E) El repositorio es publico: ninguna llave de Anthropic, OpenAI ni Google\n";
// Las formas de una llave. La de OpenAI exige que «sk-» no siga a una letra, un numero, guion o guion bajo: asi «task-» o «risk-» seguidos
// de un nombre largo con guiones (un archivo de un plan, por ejemplo) no cuentan como llave. Una llave de Anthropic tambien la cumple, y esta bien.
$formasDeLlave = [
    'Anthropic' => '/sk-ant-[A-Za-z0-9_-]{20,}/',
    'OpenAI' => '/(?<![A-Za-z0-9_-])sk-(?:proj-)?[A-Za-z0-9_-]{40,}/',
    'Google (Gemini)' => '/AIza[0-9A-Za-z_-]{35}/',
];
$conAlgunaLlave = static function (string $texto) use ($formasDeLlave): array {
    $formas = [];
    foreach ($formasDeLlave as $nombre => $patron) {
        if (preg_match($patron, $texto) === 1) {
            $formas[] = $nombre;
        }
    }
    return $formas;
};
$raiz = realpath(__DIR__ . '/..');
$extensiones = ['php', 'sql', 'md', 'json', 'yml', 'yaml', 'txt', 'html', 'js', 'example', 'ini', 'htaccess'];
$revisados = 0;
$porCarpeta = [];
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
        $porCarpeta[$carpeta] = ($porCarpeta[$carpeta] ?? 0) + 1;
        $formas = $conAlgunaLlave((string) file_get_contents($archivo->getPathname()));
        if ($formas !== []) {
            $conLlave[] = substr($archivo->getPathname(), strlen($raiz) + 1) . ' (' . implode(', ', $formas) . ')';
        }
    }
}
$revisados++;
$formas = $conAlgunaLlave((string) file_get_contents($raiz . '/.env.example'));
if ($formas !== []) {
    $conLlave[] = '.env.example (' . implode(', ', $formas) . ')';
}
wa_chk("ningun archivo de texto del repo ($revisados revisados) tiene algo con forma de llave de Anthropic, OpenAI o Google", $conLlave === [] && $revisados > 100, $conLlave);
// Que el barrido mire TODAS las carpetas y no una sola: un minimo de archivos en cada una (hay bastantes mas; el minimo solo ataja un barrido roto).
$faltan = [];
foreach (['src' => 50, 'tools' => 50, 'docs' => 20, 'db' => 20, 'config' => 1, '.github' => 1] as $carpeta => $minimo) {
    if (($porCarpeta[$carpeta] ?? 0) < $minimo) {
        $faltan[$carpeta] = $porCarpeta[$carpeta] ?? 0;
    }
}
wa_chk('el barrido de llaves mira todas las carpetas (src, tools, docs, db, config y .github), con un minimo de archivos en cada una', $faltan === [], $porCarpeta);
// Llaves inventadas aqui con la forma real, armadas por partes para que este archivo no contenga ninguna entera.
foreach ([
    'Anthropic' => ['sk-ant-' . 'api03-' . str_repeat('x', 40), 'Anthropic'],
    'OpenAI (proyecto)' => ['sk-' . 'proj-' . str_repeat('x', 48), 'OpenAI'],
    'OpenAI (formato viejo)' => ['sk-' . str_repeat('A1', 24), 'OpenAI'],
    'Google (Gemini)' => ['AIza' . str_repeat('x', 35), 'Google (Gemini)'],
    'una de OpenAI dentro de una linea del .env' => ['OPENAI_KEY=sk-' . 'proj-' . str_repeat('9', 48) . "\n", 'OpenAI'],
] as $nombre => [$ejemplo, $forma]) {
    wa_chk("el detector reconoce una llave inventada de $nombre", in_array($forma, $conAlgunaLlave($ejemplo), true), $conAlgunaLlave($ejemplo));
}
foreach ([
    'el texto de ejemplo sk-ant-api03-...' => 'sk-ant-api03-...',
    'un texto corto' => 'sk-corto',
    'una llave de OpenAI con 39 caracteres' => 'sk-' . str_repeat('a', 39),
    'una de Google con 34 caracteres' => 'AIza' . str_repeat('a', 34),
    'el nombre de un archivo de un plan (task-...)' => 'task-brief-for-the-very-long-name-of-the-plan-file-2026-12-13',
    'el nombre de un riesgo (risk-...)' => 'risk-assessment-for-the-very-long-name-of-the-plan-file-2026-12-13',
    'un guion bajo antes (my_sk-...)' => 'my_sk-' . str_repeat('a', 45),
] as $nombre => $ejemplo) {
    wa_chk("el detector NO toma por llave $nombre", $conAlgunaLlave($ejemplo) === [], $conAlgunaLlave($ejemplo));
}

// ---------------------------------------------------------------------------
echo "F) La linea base de pruebas\n";
$base = lfc_leer('tools/express_baseline.php');
$json = json_decode(lfc_leer('tools/express_golden/baseline_suites.json'), true);
$suites = is_array($json) && is_array($json['suites'] ?? null) ? $json['suites'] : [];
// La lectura por foto (entrega anterior): en la constante y ya capturadas en el JSON.
foreach (['test_lectura_factura', 'test_probar_lectura_factura', 'test_ia_lectura_uso', 'test_lectura_factura_servicio', 'test_lectura_factura_cableado'] as $suite) {
    $archivo = $suite . '.php';
    wa_chk("$archivo esta en BASELINE_SUITES", str_contains($base, "['archivo' => '$archivo', 'pinned' => false],"));
    $e = $suites[$archivo] ?? null;
    wa_chk("$archivo esta en baseline_suites.json: estado OK, 0 fallos, 0 saltadas y un total", lfc_entrada_sana($e), $e);
}
// La cadena de proveedores: en la constante (sin fijar) y con su archivo. Su entrada en baseline_suites.json la escribe
// `express_baseline.php --capturar`, que exige un arbol limpio (la base describe un commit): hasta ese commit, `--comparar` las da como
// «sin base (recapturar)», un aviso y no un fallo. Por eso aqui la entrada del JSON solo se exige sana SI YA ESTA, y el numero de pruebas
// de esta suite no cambia cuando se recaptura.
$pendientes = [];
foreach (['test_ia_proveedor_anthropic', 'test_ia_proveedores', 'test_lectura_factura_cadena', 'test_ia_cliente_llaves', 'test_ia_proveedor_compatible', 'test_ia_proveedor_gemini'] as $suite) {
    $archivo = $suite . '.php';
    wa_chk("$archivo esta en BASELINE_SUITES (sin fijar) y su archivo existe", str_contains($base, "['archivo' => '$archivo', 'pinned' => false],") && is_file(__DIR__ . '/' . $archivo));
    $e = $suites[$archivo] ?? null;
    if ($e === null) {
        $pendientes[] = $archivo;
    }
    wa_chk("$archivo: su entrada de baseline_suites.json, si ya esta, es una captura sana (OK, 0 fallos, 0 saltadas, un total, sin fijar)", $e === null || lfc_entrada_sana($e), $e);
}
if ($pendientes !== []) {
    echo "   PENDIENTE (no es un fallo): recapturar la base despues del commit (php tools/express_baseline.php --capturar); faltan en baseline_suites.json: " . implode(', ', $pendientes) . "\n";
}
wa_chk('test_anthropic_client.php NO esta en la linea base (su ultima seccion lee el entorno de la maquina)', !str_contains($base, 'test_anthropic_client.php'));

// ---------------------------------------------------------------------------
echo "G) El perfil «gasto» (docs/specs/lectura-factura-gastos.md): la misma ruta con el campo perfil, y la bandera lectura_factura_gasto\n";
wa_chk('G: el controlador lee $_POST[\'perfil\'] DENTRO de handleGastoLeerFactura (y es la unica vez en todo el archivo)', str_contains($fn, "\$_POST['perfil']") && substr_count($gc, "\$_POST['perfil']") === 1);
wa_chk('G: ...tal cual, sin convertirlo (un arreglo perfil[]=... debe llegar al servicio para dar 400): ni (string), ni strval, ni trim sobre $_POST',
    preg_match('~\(string\)\s*\$_POST|strval\s*\(|trim\s*\(\s*\$_POST~', $fn) === 0);
$posLeer = (int) strpos($fn, '->leer(');
$llamadaLeer = substr($fn, $posLeer, (int) strpos($fn, ';', $posLeer) - $posLeer + 1);
wa_chk('G: lo pasa como TERCER argumento de ->leer(', str_starts_with($llamadaLeer, '->leer($subida, ') && str_ends_with($llamadaLeer, ', $perfil);'), $llamadaLeer);
wa_chk('G: se lee ANTES del try (el catch lo necesita) y antes de ->leer(', lfc_antes($fn, "\$perfil = \$_POST['perfil'] ?? null;", 'try {') && lfc_antes($fn, "\$perfil = \$_POST['perfil'] ?? null;", '->leer('));
wa_chk('G: ninguna otra funcion del controlador usa $perfil', substr_count($gc, '$perfil') === substr_count($fn, '$perfil') && substr_count($fn, '$perfil') >= 3);
$literalCompra = "gastoRespond(false, '" . LecturaFactura::MSG_NO_DISPONIBLE . "', 503)";
$literalGasto = "gastoRespond(false, '" . LecturaFactura::MSG_NO_DISPONIBLE_GASTO . "', 503)";
wa_chk('G: el catch tiene los dos textos de 503 (compra y gasto), cada uno IDENTICO a su constante', substr_count($fn, $literalCompra) === 1 && substr_count($fn, $literalGasto) === 1);
wa_chk('G: ...el del gasto va primero y solo si el valor crudo es el texto «gasto» (is_string y trim, sin convertirlo)',
    lfc_antes($fn, "is_string(\$perfil) && trim(\$perfil) === 'gasto'", $literalGasto) && lfc_antes($fn, $literalGasto, $literalCompra));
wa_chk('G: la funcion documenta el campo perfil y el 400 (los dos valores y que es opcional)', preg_match('~perfil~i', (string) substr($gc, (int) strpos($gc, '/**' . "\n" . ' * POST /api/gastos/leer-factura'), 1800)) === 1
    && str_contains((string) substr($gc, (int) strpos($gc, '/**' . "\n" . ' * POST /api/gastos/leer-factura'), 1800), '«gasto»'));
wa_chk('G: la cabecera del controlador dice que la ruta acepta el campo perfil', str_contains($cabecera, 'perfil'));

wa_chk('G: la respuesta de brCurrent trae \'lectura_factura_gasto\' => brLecturaFacturaFoto($tenantId) (la MISMA funcion: una sola regla de «esta empresa puede leer por foto»)',
    substr_count($bc, "'lectura_factura_gasto'") === 1 && str_contains($bc, "'lectura_factura_gasto' => brLecturaFacturaFoto(\$tenantId),"));
$lineaFoto = "'lectura_factura_foto' => brLecturaFacturaFoto(\$tenantId),";
wa_chk('G: ...va DESPUES de lectura_factura_foto y ANTES de pos_enabled', lfc_antes($bc, $lineaFoto, "'lectura_factura_gasto'") && lfc_antes($bc, "'lectura_factura_gasto'", "'pos_enabled'"));
$entreFlags = (string) substr($bc, (int) strpos($bc, $lineaFoto), (int) strpos($bc, "'lectura_factura_gasto'") - (int) strpos($bc, $lineaFoto));
wa_chk('G: ...con su comentario: que es el formulario «Registrar gasto» y que comparte puertas y cupo con la compra', str_contains($entreFlags, 'Registrar gasto') && str_contains($entreFlags, 'cupo'));
wa_chk('G: la funcion brLecturaFacturaFoto sigue siendo una sola (la bandera nueva no tiene una funcion propia)', substr_count($bc, 'function brLecturaFacturaFoto(') === 1 && substr_count($bc, 'brLecturaFacturaFoto($tenantId)') === 2);

// ---------------------------------------------------------------------------
echo "H) El perfil «gasto» en los documentos (docs/specs/lectura-factura-gastos.md)\n";
require_once __DIR__ . '/../src/Utils/Ia/LecturaGasto.php';
$gastosH = lfc_leer('docs/modules/gastos.md');
$seccionH = lfc_seccion($gastosH, '## Lectura de factura por foto (IA)');
$faltan = lfc_faltan($seccionH, ['`perfil`', '`compra`', '`gasto`', '### El perfil `gasto`']);
wa_chk('gastos.md: la seccion de la lectura por foto documenta el campo opcional `perfil` con sus dos valores (compra, por defecto, y gasto)', $seccionH !== '' && $faltan === [], $faltan);
wa_chk('...el 400 «' . LecturaFactura::MSG_PERFIL . '» (en la tabla de respuestas, decidido antes de todo: ni cupo ni proveedor)',
    preg_match('~^\|\s*400\s*\|[^\n]*' . preg_quote(LecturaFactura::MSG_PERFIL, '~') . '~mu', $seccionH) === 1 && stripos(lfc_plano($seccionH), 'antes') !== false);
$faltan = lfc_faltan($seccionH, ['un solo cupo', 'las mismas llaves', '`lectura_factura_gasto`', 'la misma función']);
wa_chk('...el cupo unico (un solo cupo del mes para compra y gasto), las mismas llaves, y la bandera lectura_factura_gasto con la misma funcion que lectura_factura_foto', $faltan === [], $faltan);
$faltan = lfc_faltan($seccionH, ['`itbis_impreso`', '"perfil": "gasto"', LecturaFactura::MSG_NO_DISPONIBLE_GASTO, LecturaGasto::MSG_NO_DOCUMENTO, 'Se acabaron las lecturas por foto de este mes (N). Registra el gasto a mano.']);
wa_chk('...la respuesta 200 del gasto (perfil, concepto, itbis_impreso) y sus tres textos distintos (503, 422 y 429)', $faltan === [], $faltan);
$faltan = lfc_faltan($seccionH, ['El ITBIS impreso no se separa', 'total completo', 'ITBIS en 0']);
wa_chk('...que el ITBIS impreso no se separa (el E43 no lo lleva: el total completo va como importe y el ITBIS en 0)', $faltan === [], $faltan);
$faltan = lfc_faltan($seccionH, ['Un mismo ticket subido dos veces da dos gastos', 'la fecha la pone el servidor al registrar']);
wa_chk('...y los limites conocidos: un mismo ticket dos veces da dos gastos y la fecha la pone el servidor al registrar', $faltan === [], $faltan);
$bitacoraH = (string) substr($seccionH, (int) strpos($seccionH, '### Bitácora'));
wa_chk('...y la bitacora dice que solo las filas de gasto llevan `perfil`', str_contains(lfc_plano($bitacoraH), '`perfil`') && stripos($bitacoraH, 'compra') !== false);
wa_chk('...y la tabla de endpoints sigue enlazando la seccion y dice que la ruta acepta `perfil`', preg_match('~^\|\s*`POST`\s*\|\s*`/api/gastos/leer-factura`\s*\|[^\n]*`perfil`[^\n]*\(#lectura-de-factura-por-foto-ia\)~mu', $gastosH) === 1);

$guiaH = lfc_leer('docs/integrations/ia-proveedores.md');
$faltan = lfc_faltan(lfc_seccion($guiaH, '## Qué hace'), ['`perfil`', '`compra`', '`gasto`', 'un solo cupo', 'lectura-factura-gastos.md']);
wa_chk('ia-proveedores.md: «Qué hace» explica los dos perfiles de una misma funcion (un solo cupo) y enlaza el spec del gasto', $faltan === [], $faltan);
$medirH = lfc_plano(lfc_seccion($guiaH, '## Medir un proveedor antes de ponerlo en la cadena'));
$faltan = lfc_faltan($medirH, ['--perfil=gasto', '`--perfil=compra|gasto`', 'itbis_impreso', 'tickets']);
wa_chk('...«Medir un proveedor» nombra --perfil=gasto y los datos que --esperado compara con el (itbis_impreso), y manda medir con tickets', $faltan === [], $faltan);
$desplegarH = lfc_plano(lfc_seccion($guiaH, '## Desplegar (orden)'));
wa_chk('...«Desplegar» manda subir LecturaGasto.php ANTES de brandingController.php (que va al final) sin alterar el orden de siempre (Vercel, 026, branding, el piloto)',
    lfc_orden($desplegarH, ['LecturaGasto.php', 'brandingController.php']) && lfc_orden($desplegarH, ['Vercel', '026_ia_lectura_uso.sql', 'brandingController.php', 'IA_LECTURA_EMPRESAS=5']));
$fallaH = lfc_plano(lfc_seccion($guiaH, '## Qué mirar si falla'));
wa_chk('...«Qué mirar si falla» dice como separar las lecturas de gasto en la bitacora (`perfil`, solo en las de gasto)', str_contains($fallaH, '`perfil`') && str_contains($fallaH, '$.perfil'));
wa_chk('...y el estado de la guia sigue siendo honesto (construida y probada con pruebas automaticas, sin una sola llamada real)', preg_match('~\*\*Estado \(2026-12-13\):\*\* construida y probada con pruebas automáticas~u', lfc_plano($guiaH)) === 1 && str_contains(lfc_plano($guiaH), 'sin una sola llamada real'));

$auditoriaH = lfc_leer('docs/modules/auditoria.md');
preg_match('~^\| `LECTURA_FOTO` \| `gastos` \|.*$~m', $auditoriaH, $mFilaH);
$filaH = $mFilaH[0] ?? '';
wa_chk('auditoria.md: la fila LECTURA_FOTO dice que `perfil` ("gasto") solo lo llevan las lecturas de gasto y las de compra no', $filaH !== '' && str_contains($filaH, '`perfil`') && str_contains($filaH, 'solo en las lecturas de gasto') && str_contains($filaH, 'las de compra no lo llevan'), $filaH);

$specFotoH = lfc_leer('docs/specs/lectura-factura-foto.md');
wa_chk('el spec de la lectura de compras apunta al del gasto (lectura-factura-gastos.md)', str_contains($specFotoH, 'lectura-factura-gastos.md'));
$specGastosH = lfc_leer('docs/specs/lectura-factura-gastos.md');
$cabeceraGastosH = lfc_plano((string) substr($specGastosH, 0, 1800));
wa_chk('el spec del gasto dice «aprobado» el 2026-12-14 y que la entrega A (la API) esta construida y probada con pruebas automaticas, sin una sola llamada real',
    str_contains($cabeceraGastosH, 'aprobado por el usuario el 2026-12-14') && str_contains($cabeceraGastosH, 'Entrega A') && stripos($cabeceraGastosH, 'construida') !== false && str_contains($cabeceraGastosH, 'sin una sola llamada real'), $cabeceraGastosH);
wa_chk('...y no se declara «implementado» (eso es despues de la prueba en Demo Fiscalo)', stripos($cabeceraGastosH, 'implementad') === false);
$indiceH = lfc_leer('docs/README.md');
preg_match('~^\| \[integrations/ia-proveedores\.md\]\(integrations/ia-proveedores\.md\) \|.*$~m', $indiceH, $mFilaIndiceH);
wa_chk('docs/README.md dice que la guia de la lectura por foto sirve a compras y gastos', str_contains($mFilaIndiceH[0] ?? '', 'compras y gastos'), $mFilaIndiceH[0] ?? '');

// ---------------------------------------------------------------------------
echo "I) La suite del perfil gasto en la linea base\n";
// Igual que las de la cadena (seccion F, que no se toca): en la constante (sin fijar) y con su archivo; su entrada del JSON, si ya esta, sana.
$archivoGasto = 'test_lectura_gasto.php';
wa_chk("$archivoGasto esta en BASELINE_SUITES (sin fijar) y su archivo existe", str_contains($base, "['archivo' => '$archivoGasto', 'pinned' => false],") && is_file(__DIR__ . '/' . $archivoGasto));
$eGasto = $suites[$archivoGasto] ?? null;
wa_chk("$archivoGasto: su entrada de baseline_suites.json, si ya esta, es una captura sana (OK, 0 fallos, 0 saltadas, un total, sin fijar)", $eGasto === null || lfc_entrada_sana($eGasto), $eGasto);
if ($eGasto === null) {
    echo "   PENDIENTE (no es un fallo): recapturar la base despues del commit (php tools/express_baseline.php --capturar); falta en baseline_suites.json: $archivoGasto\n";
}

wa_fin();
