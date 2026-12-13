<?php
/**
 * test_anthropic_client.php — Las llaves de Anthropic y el paso a la siguiente cuando una falla
 * (src/Utils/Ia/AnthropicClient.php). Sin red ni base de datos: el envio se reemplaza por un transporte falso, y el unico
 * cURL real que se prueba apunta a un puerto cerrado de esta misma maquina.
 *
 * Origen (2026-12-12): la lectura de facturas por foto va a llamar a Claude desde el servidor con una o varias llaves
 * (ANTHROPIC_API_KEYS en el .env). Si una llave no sirve (revocada, sin saldo, limite de uso, servicio caido...) la
 * llamada tiene que seguir con la siguiente en vez de fallarle a la persona.
 *
 * Lo que fija:
 *   - parsearClaves: lo que se escribe en el .env (coma, espacios, comillas, repetidas, fin de linea de Windows) da la
 *     lista limpia y en el mismo orden; la llave del singular va antes que las de la lista.
 *   - desdeEntorno: lee ANTHROPIC_API_KEY y ANTHROPIC_API_KEYS (por getenv o por $_ENV); sin ninguna no hay llaves.
 *   - crearMensaje: empieza siempre por la primera llave; con CUALQUIER respuesta que no sea un 2xx con un JSON (red, 4xx,
 *     5xx, cuerpo que no es JSON) sigue con la siguiente; devuelve cual llave respondio y por que fallaron las anteriores.
 *   - ninguna llave completa llega al log ni al resultado (ni siquiera si Anthropic la repitiera en su mensaje).
 *   - el tiempo es el de TODAS las llaves juntas: un intento lento no le deja a la siguiente mas de lo que queda.
 *   - cabeceras extra (la beta de los fallbacks de la lectura de facturas): llegan al transporte en cada intento; una que
 *     no sea "Nombre: valor" en una linea, o que quiera reemplazar una de las propias (x-api-key, Content-Type,
 *     anthropic-version, Expect, Host, Content-Length), es PEDIDO_INVALIDO sin llamar a nadie y sin repetirla en el texto.
 *
 * Uso:
 *   php tools/test_anthropic_client.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/AnthropicClient.php';

// Llaves de mentira, que no se parecen a una real: el repositorio es publico.
const K1 = 'clave-falsa-uno-AAAA1111';
const K2 = 'clave-falsa-dos-BBBB2222';
const K3 = 'clave-falsa-tres-CCCC3333';

$CUERPO = [
    'model' => 'modelo-de-prueba',
    'max_tokens' => 64,
    'messages' => [['role' => 'user', 'content' => 'Factura número 12, ¿cuánto es?']],
];

/** Respuesta 200 de un mensaje. */
function t_ok(string $texto = 'listo'): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant',
        'content' => [['type' => 'text', 'text' => $texto]], 'stop_reason' => 'end_turn',
    ]), 'error' => ''];
}

/** Respuesta de error de la API: {"type":"error","error":{...},"request_id":...}. */
function t_err(int $status, string $tipo = 'api_error', string $mensaje = 'algo fallo', string $req = 'req_prueba'): array
{
    return ['status' => $status, 'body' => json_encode([
        'type' => 'error', 'error' => ['type' => $tipo, 'message' => $mensaje], 'request_id' => $req,
    ]), 'error' => ''];
}

/** Transporte falso: contesta una respuesta del guion por llamada y anota cada llamada en $llamadas. */
function t_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg, array $extra = []) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg, 'extra' => $extra];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

/** Corre $fn con error_log() a un archivo: [resultado, texto del log]. Una excepcion cuenta como fallo de la prueba. */
function t_correr(callable $fn): array
{
    [$resultado, $excepcion, $log] = wa_con_log($fn);
    if ($excepcion !== null) {
        wa_chk('no lanza excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
    }
    return [$resultado, $log];
}

echo "\nContrato fijo\n";
wa_chk('endpoint y version de la API (con 2026-10-21 el cuerpo no puede llevar temperature, top_p ni top_k)',
    AnthropicClient::ENDPOINT === 'https://api.anthropic.com/v1/messages' && AnthropicClient::VERSION_API === '2026-10-21');
wa_chk('cabeceras: JSON, la llave en x-api-key, la version de la API y sin Expect (con imagen el cuerpo pasa de 1 MB y cURL esperaria un 100-continue)',
    AnthropicClient::cabeceras('abc') === ['Content-Type: application/json', 'x-api-key: abc', 'anthropic-version: 2026-10-21', 'Expect:'],
    AnthropicClient::cabeceras('abc'));

echo "\nparsearClaves: lo que se escribe en el .env\n";
$casos = [
    'vacio' => [[''], []],
    'solo espacios' => [['   '], []],
    'una llave' => [[K1], [K1]],
    'dos llaves, en el orden escrito' => [[K1 . ',' . K2], [K1, K2]],
    'espacios y comas de mas' => [[' ' . K1 . ' , ' . K2 . ' ,, '], [K1, K2]],
    'punto y coma o espacios como separador' => [[K1 . ';' . K2 . ' ' . K3], [K1, K2, K3]],
    'repetida: queda en el lugar de la primera' => [[K1 . ',' . K2 . ',' . K1], [K1, K2]],
    'entre comillas dobles (el .env las deja tal cual)' => [['"' . K1 . ',' . K2 . '"'], [K1, K2]],
    'entre comillas simples y cada una aparte' => [["'" . K1 . "', '" . K2 . "'"], [K1, K2]],
    'fin de linea de Windows al final' => [[K1 . ',' . K2 . "\r"], [K1, K2]],
    'un comentario al final de la linea no se toma por una llave' => [[K1 . ',' . K2 . ' # la de respaldo'], [K1, K2]],
    'una linea comentada no tiene llaves' => [['# ' . K1], []],
    'el singular va primero y despues la lista, sin repetir' => [[K1, K2 . ',' . K1 . ',' . K3], [K1, K2, K3]],
    'ninguna lista' => [[], []],
];
foreach ($casos as $nombre => [$argumentos, $esperado]) {
    $r = AnthropicClient::parsearClaves(...$argumentos);
    wa_chk($nombre, $r === $esperado, $r);
}

echo "\ndesdeEntorno: de donde salen las llaves\n";
$nombres = ['ANTHROPIC_API_KEY', 'ANTHROPIC_API_KEYS'];
$previo = [];
foreach ($nombres as $n) {
    $previo[$n] = [getenv($n), array_key_exists($n, $_ENV) ? $_ENV[$n] : null];
}
$limpiarEntorno = static function () use ($nombres): void {
    foreach ($nombres as $n) {
        putenv($n);
        unset($_ENV[$n]);
    }
};

$limpiarEntorno();
$c = AnthropicClient::desdeEntorno();
wa_chk('sin ninguna de las dos variables: no hay llaves', $c->tieneClaves() === false && $c->cantidadClaves() === 0);

putenv('ANTHROPIC_API_KEYS=' . K2 . ',' . K3);
putenv('ANTHROPIC_API_KEY=' . K1);
$llamadas = [];
$c = AnthropicClient::desdeEntorno(t_transporte([t_err(500), t_err(500), t_err(500)], $llamadas));
t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('el singular va primero y luego las de la lista, en su orden', $c->cantidadClaves() === 3 && array_column($llamadas, 'clave') === [K1, K2, K3], $llamadas);

$limpiarEntorno();
putenv('ANTHROPIC_API_KEYS=' . K2);
$llamadas = [];
$c = AnthropicClient::desdeEntorno(t_transporte([t_err(500)], $llamadas));
t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('solo la lista, con una llave: sirve', array_column($llamadas, 'clave') === [K2], $llamadas);

$limpiarEntorno();
$_ENV['ANTHROPIC_API_KEYS'] = K1 . ',' . K2;
$c = AnthropicClient::desdeEntorno();
wa_chk('si getenv() no la ve, se lee de $_ENV', $c->cantidadClaves() === 2);

$limpiarEntorno();
foreach ($previo as $n => [$delProceso, $delEnv]) {
    if ($delProceso !== false) {
        putenv($n . '=' . $delProceso);
    }
    if ($delEnv !== null) {
        $_ENV[$n] = $delEnv;
    }
}

echo "\ncrearMensaje: sin llaves y con un pedido imposible\n";
$llamadas = [];
$c = new AnthropicClient([], t_transporte([t_ok()], $llamadas));
[$r] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('sin llaves: SIN_LLAVES y no se llama a nadie', $r['ok'] === false && $r['codigo'] === AnthropicClient::SIN_LLAVES && $r['status'] === 0 && $llamadas === [], $r);
wa_chk('el texto dice donde se configura', str_contains($r['error'], 'ANTHROPIC_API_KEYS'), $r['error']);

$llamadas = [];
$c = new AnthropicClient([K1], t_transporte([t_ok()], $llamadas));
[$r] = t_correr(fn () => $c->crearMensaje(['messages' => [['role' => 'user', 'content' => "\xB1\x31"]]]));
wa_chk('un cuerpo que no se puede pasar a JSON: PEDIDO_INVALIDO y no se gasta ninguna llamada',
    $r['ok'] === false && $r['codigo'] === AnthropicClient::PEDIDO_INVALIDO && $llamadas === [], $r);

echo "\ncrearMensaje: la primera llave sirve\n";
$llamadas = [];
$c = new AnthropicClient([K1, K2], t_transporte([t_ok('hola')], $llamadas));
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('responde la primera, con la respuesta ya decodificada y sin fallos que contar',
    $r['ok'] === true && $r['status'] === 200 && $r['llave'] === 1 && ($r['datos']['content'][0]['text'] ?? null) === 'hola' && $r['intentos'] === [], $r);
wa_chk('una sola llamada, con la primera llave y el cuerpo tal cual',
    count($llamadas) === 1 && $llamadas[0]['clave'] === K1 && json_decode($llamadas[0]['json'], true) === $CUERPO, $llamadas);
wa_chk('el primer intento tiene todo el presupuesto de tiempo', ($llamadas[0]['timeout'] ?? null) === AnthropicClient::PRESUPUESTO_SEG, $llamadas);
wa_chk('sin fallos no se escribe nada en el log', trim($log) === '', $log);

echo "\ncrearMensaje: una llave que falla pasa a la siguiente\n";
$fallas = [
    'sin respuesta de la red (status 0)' => ['status' => 0, 'body' => '', 'error' => 'Connection refused'],
    '400 invalid_request_error (Anthropic reparte los problemas de saldo entre el 400 y el 402)' => t_err(400, 'invalid_request_error'),
    '401 authentication_error (llave revocada o mal escrita)' => t_err(401, 'authentication_error', 'invalid x-api-key'),
    '402 billing_error (sin saldo)' => t_err(402, 'billing_error'),
    '403 permission_error' => t_err(403, 'permission_error'),
    '404 not_found_error (modelo no habilitado para esa organizacion)' => t_err(404, 'not_found_error'),
    '408 request timeout' => t_err(408),
    '413 request_too_large' => t_err(413, 'request_too_large'),
    '422' => t_err(422),
    '429 rate_limit_error' => t_err(429, 'rate_limit_error'),
    '500 api_error' => t_err(500),
    '502 (un proxy)' => t_err(502),
    '504 timeout_error' => t_err(504, 'timeout_error'),
    '529 overloaded_error' => t_err(529, 'overloaded_error'),
    '200 con un cuerpo que no es JSON (la pagina de error de un proxy)' => ['status' => 200, 'body' => '<html>Bad gateway</html>', 'error' => ''],
    '200 con un JSON vacio' => ['status' => 200, 'body' => '[]', 'error' => ''],
    '302 (no se sigue la redireccion)' => ['status' => 302, 'body' => '', 'error' => ''],
];
foreach ($fallas as $nombre => $falla) {
    $llamadas = [];
    $c = new AnthropicClient([K1, K2], t_transporte([$falla, t_ok('segunda')], $llamadas));
    [$r] = t_correr(fn () => $c->crearMensaje($CUERPO));
    wa_chk($nombre . ' → responde la segunda',
        $r['ok'] === true && $r['llave'] === 2 && count($llamadas) === 2 && $llamadas[1]['clave'] === K2
        && count($r['intentos']) === 1 && $r['intentos'][0]['llave'] === 1 && $r['intentos'][0]['status'] === $falla['status'], $r);
}

$llamadas = [];
$lanza = static function (string $clave, string $json, int $timeoutSeg) use (&$llamadas): array {
    $llamadas[] = $clave;
    if (count($llamadas) === 1) {
        throw new RuntimeException('se cayo con ' . $clave);
    }
    return t_ok('segunda');
};
$c = new AnthropicClient([K1, K2], $lanza);
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('un transporte que lanza una excepcion cuenta como una llave que fallo: se pasa a la siguiente y la llave no se filtra',
    $r['ok'] === true && $r['llave'] === 2 && ($r['intentos'][0]['tipo'] ?? null) === 'sin_respuesta' && $r['intentos'][0]['status'] === 0
    && !str_contains($log . json_encode($r), K1), [$r, $log]);

$llamadas = [];
$c = new AnthropicClient([K1, K2, K3], t_transporte([t_err(401, 'authentication_error', 'invalid x-api-key'), t_err(429, 'rate_limit_error', 'too many requests'), t_ok('tercera')], $llamadas));
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('fallan dos y responde la tercera: llave 3 y los dos intentos fallidos, en orden',
    $r['ok'] === true && $r['llave'] === 3 && array_column($r['intentos'], 'llave') === [1, 2]
    && array_column($r['intentos'], 'status') === [401, 429] && array_column($r['intentos'], 'tipo') === ['authentication_error', 'rate_limit_error']
    && $r['intentos'][0]['request_id'] === 'req_prueba' && $r['intentos'][1]['mensaje'] === 'too many requests', $r);
wa_chk('cada llamada fue con su llave, en orden', array_column($llamadas, 'clave') === [K1, K2, K3], $llamadas);
wa_chk('el log dice cual llave fallo y por que, y que paso a la siguiente',
    str_contains($log, 'llave #1 (termina en 1111) fallo: HTTP 401 authentication_error - invalid x-api-key [req_prueba]; paso a la siguiente')
    && str_contains($log, 'llave #2 (termina en 2222) fallo: HTTP 429 rate_limit_error') && str_contains($log, 'respondio la llave #3 (termina en 3333) despues de 2 fallos'), $log);
$todo = $log . json_encode($r, JSON_UNESCAPED_UNICODE);
wa_chk('ninguna llave completa llega al log ni al resultado', !str_contains($todo, K1) && !str_contains($todo, K2) && !str_contains($todo, K3), $todo);

echo "\ncrearMensaje: ninguna llave sirve\n";
$llamadas = [];
$c = new AnthropicClient([K1, K2, K3], t_transporte([t_err(401, 'authentication_error', 'invalid x-api-key'), t_err(429, 'rate_limit_error'), t_err(529, 'overloaded_error', 'Overloaded')], $llamadas));
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('FALLARON_TODAS, con el status del ultimo intento', $r['ok'] === false && $r['codigo'] === AnthropicClient::FALLARON_TODAS && $r['status'] === 529, $r);
wa_chk('se probaron las tres, una vez cada una y en orden', array_column($llamadas, 'clave') === [K1, K2, K3], $llamadas);
wa_chk('un intento por llave, con su status y su tipo', array_column($r['intentos'], 'status') === [401, 429, 529]
    && array_column($r['intentos'], 'tipo') === ['authentication_error', 'rate_limit_error', 'overloaded_error'], $r['intentos']);
wa_chk('el texto cuenta las llaves y dice como fallo la ultima, sin nombrar ninguna llave',
    str_contains($r['error'], '3 llaves') && str_contains($r['error'], '529') && str_contains($r['error'], 'overloaded_error') && !str_contains($r['error'], 'clave-falsa'), $r['error']);
wa_chk('el log avisa que la ultima no tiene siguiente', substr_count($log, 'paso a la siguiente') === 2 && str_contains($log, 'no quedan mas llaves'), $log);

$llamadas = [];
$c = new AnthropicClient([K1], t_transporte([t_err(401, 'authentication_error')], $llamadas));
[$r] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('con una sola llave que falla: el texto dice «la llave configurada»', $r['ok'] === false && str_contains($r['error'], 'la llave configurada') && count($llamadas) === 1, $r['error']);

echo "\ncrearMensaje: las llaves no se filtran\n";
$llamadas = [];
$c = new AnthropicClient([K1, K2], t_transporte([t_err(401, 'authentication_error', 'invalid x-api-key: ' . K1), t_err(401, 'authentication_error', 'tampoco sirve ' . K2)], $llamadas));
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO));
$todo = $log . json_encode($r, JSON_UNESCAPED_UNICODE);
wa_chk('si Anthropic repitiera la llave en su mensaje, se tapa en el log y en el resultado', !str_contains($todo, K1) && !str_contains($todo, K2) && str_contains($todo, '***'), $todo);

$llamadas = [];
$c = new AnthropicClient(['abc123'], t_transporte([t_err(401, 'authentication_error')], $llamadas));
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('una llave tan corta que la terminacion la mostraria entera no se muestra', !str_contains($log . json_encode($r), 'abc123') && str_contains($log, 'llave corta'), $log);

echo "\ncrearMensaje: el tiempo es de todas las llaves juntas\n";
$t = 1000.0;
$reloj = static function () use (&$t): float {
    return $t;
};
$llamadas = [];
$guion = [t_err(529), t_err(529), t_ok()];
$lento = static function (string $clave, string $json, int $timeoutSeg) use (&$guion, &$llamadas, &$t): array {
    $llamadas[] = ['clave' => $clave, 'timeout' => $timeoutSeg];
    $t += 20.0; // cada llamada tarda 20 s
    return array_shift($guion);
};
$c = new AnthropicClient([K1, K2, K3], $lento, $reloj);
[$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO, 25));
wa_chk('la primera llamada usa los 25 s y la segunda solo los 5 que quedan', array_column($llamadas, 'timeout') === [25, 5], $llamadas);
wa_chk('sin tiempo para la tercera: SIN_TIEMPO, la tercera ni se intenta y el status es el del ultimo intento',
    $r['ok'] === false && $r['codigo'] === AnthropicClient::SIN_TIEMPO && $r['status'] === 529 && array_column($llamadas, 'clave') === [K1, K2] && count($r['intentos']) === 2, $r);
wa_chk('el log lo dice', str_contains($log, 'sin tiempo'), $log);

$t = 1000.0;
$llamadas = [];
$c = new AnthropicClient([K1, K2], t_transporte([t_err(500), t_ok()], $llamadas), $reloj);
[$r] = t_correr(fn () => $c->crearMensaje($CUERPO, 0));
wa_chk('con un presupuesto de 0 la primera llave se prueba igual (1 s) y no queda tiempo para la segunda',
    count($llamadas) === 1 && $llamadas[0]['timeout'] === 1 && $r['codigo'] === AnthropicClient::SIN_TIEMPO, [$llamadas, $r]);

echo "\nCabeceras extra (la cabecera beta de los fallbacks de la lectura de facturas)\n";
$beta = 'anthropic-beta: server-side-fallback-2026-07-01';
wa_chk('cabeceras con una extra: las cuatro de siempre y la extra al final',
    AnthropicClient::cabeceras('abc', [$beta]) === ['Content-Type: application/json', 'x-api-key: abc', 'anthropic-version: 2026-10-21', 'Expect:', $beta],
    AnthropicClient::cabeceras('abc', [$beta]));
wa_chk('cabeceras con una lista vacia de extras es igual que sin ella', AnthropicClient::cabeceras('abc', []) === AnthropicClient::cabeceras('abc'));

$llamadas = [];
$c = new AnthropicClient([K1, K2], t_transporte([t_err(500), t_ok('segunda')], $llamadas));
[$r] = t_correr(fn () => $c->crearMensaje($CUERPO, 30, [$beta]));
wa_chk('la cabecera extra llega al transporte en cada intento, tambien en el de la segunda llave',
    $r['ok'] === true && $r['llave'] === 2 && count($llamadas) === 2 && $llamadas[0]['extra'] === [$beta] && $llamadas[1]['extra'] === [$beta], $llamadas);
$llamadas = [];
$c = new AnthropicClient([K1], t_transporte([t_ok()], $llamadas));
t_correr(fn () => $c->crearMensaje($CUERPO));
wa_chk('sin extras el transporte recibe una lista vacia', count($llamadas) === 1 && $llamadas[0]['extra'] === [], $llamadas);
$llamadas = [];
$c = new AnthropicClient([K1], t_transporte([t_ok()], $llamadas));
t_correr(fn () => $c->crearMensaje($CUERPO, 30, [$beta]));
wa_chk('las extras no cambian el cuerpo ni el presupuesto de tiempo', json_decode($llamadas[0]['json'] ?? '', true) === $CUERPO && ($llamadas[0]['timeout'] ?? null) === 30, $llamadas);
$llamadas = [];
$tresArgumentos = static function (string $clave, string $json, int $timeoutSeg) use (&$llamadas): array {
    $llamadas[] = $clave;
    return t_ok('con un transporte de tres argumentos');
};
$c = new AnthropicClient([K1], $tresArgumentos);
[$r] = t_correr(fn () => $c->crearMensaje($CUERPO, 30, [$beta]));
wa_chk('un transporte escrito con tres argumentos (como los de antes) sigue sirviendo', $r['ok'] === true && $llamadas === [K1], $r);

$malas = [
    'con un salto de linea en medio (inyeccion de cabeceras)' => "anthropic-beta: x\r\nX-Evil: 1",
    'con un salto de linea al final' => "anthropic-beta: x\n",
    'sin dos puntos' => 'anthropic-beta',
    'sin espacio despues de los dos puntos' => 'anthropic-beta:x',
    'sin nombre' => ': valor',
    'con un nombre que no empieza por letra' => '1beta: x',
    'sin valor' => 'anthropic-beta: ',
    'que no es texto' => 123,
    'que pisa x-api-key' => 'X-API-KEY: ' . K2,
    'que pisa Content-Type' => 'content-type: text/plain',
    'que pisa anthropic-version' => 'Anthropic-Version: 2020-01-01',
    'que pisa Expect' => 'Expect: 100-continue',
    'que pisa Host' => 'Host: otro.example',
    'que pisa Content-Length' => 'Content-Length: 5',
];
foreach ($malas as $nombre => $mala) {
    $llamadas = [];
    $c = new AnthropicClient([K1, K2], t_transporte([t_ok()], $llamadas));
    [$r, $log] = t_correr(fn () => $c->crearMensaje($CUERPO, 30, [$beta, $mala]));
    wa_chk("cabecera extra $nombre: PEDIDO_INVALIDO, no se llama a nadie y el texto no repite la cabecera ni las llaves",
        $r['ok'] === false && $r['codigo'] === AnthropicClient::PEDIDO_INVALIDO && $llamadas === []
        && !str_contains($r['error'] . $log, K1) && !str_contains($r['error'] . $log, K2) && !str_contains($r['error'], 'X-Evil'), $r);
}

echo "\ntransporteCurl: una conexion que no se puede abrir\n";
if (!function_exists('curl_init')) {
    echo "  [OMIT] curl no esta cargado en este php\n";
} else {
    $transporte = AnthropicClient::transporteCurl('http://127.0.0.1:9/v1/messages');
    $r = $transporte(K1, '{}', 3);
    wa_chk('sin nadie escuchando: status 0, cuerpo vacio y el motivo en error', $r['status'] === 0 && $r['body'] === '' && $r['error'] !== '', $r);
    $r = $transporte(K1, '{}', 3, [$beta]);
    wa_chk('el transporte de cURL acepta las cabeceras extra como cuarto argumento', $r['status'] === 0 && $r['error'] !== '', $r);
    $c = new AnthropicClient([K1, K2], $transporte);
    [$r] = t_correr(fn () => $c->crearMensaje($CUERPO, 6));
    wa_chk('con llaves que no logran conectar: se prueban las dos y falla todo con status 0',
        $r['ok'] === false && $r['codigo'] === AnthropicClient::FALLARON_TODAS && array_column($r['intentos'], 'llave') === [1, 2]
        && array_column($r['intentos'], 'status') === [0, 0] && array_column($r['intentos'], 'tipo') === ['sin_respuesta', 'sin_respuesta'], $r);
}

wa_fin();
