<?php
/**
 * test_ia_cliente_llaves.php — El bucle de llaves de los proveedores de IA que no son Anthropic: OpenAI, los que copian su
 * formato y Gemini (src/Utils/Ia/IaClienteLlaves.php). Sin red ni base de datos: el envio se reemplaza por un transporte
 * falso de tres argumentos (llave, JSON, segundos) y el unico cURL real que se prueba apunta a un puerto cerrado de esta
 * misma maquina.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, T10): la lectura de facturas por foto ya no es solo de Anthropic.
 * Cada proveedor tiene SUS llaves y, si una no sirve, la llamada sigue con la siguiente. AnthropicClient hace eso para
 * Anthropic y queda intacto; esta clase es el mismo esqueleto para los demas, con el envio (URL y cabeceras) puesto por el
 * adaptador de cada proveedor.
 *
 * Lo que fija (las reglas de AnthropicClient, con las diferencias del plan):
 *   - llaves: cada elemento trae una llave o varias separadas por coma, igual que AnthropicClient::parsearClaves; sin llaves
 *     no se llama a nadie.
 *   - un pedido que no se puede pasar a JSON es PEDIDO_INVALIDO y no gasta ninguna llamada.
 *   - SOLO un HTTP 200 con un JSON objeto no vacio es una respuesta: un 202 (o cualquier otro 2xx), un 200 que no es JSON,
 *     que es un JSON vacio o que no es un objeto, un 4xx, un 5xx, un corte de red o una excepcion del transporte son un
 *     intento fallido de esa llave y se sigue con la siguiente.
 *   - el tipo del error sale de error.type, si no de error.status (Gemini) y si no de error.code cuando es texto; el mensaje,
 *     de error.message (o del error o del message sueltos): sin la llave, en una linea y de largo acotado, igual que el tipo.
 *   - el tiempo es el de TODAS las llaves juntas; con menos de MIN_INTENTO_SEG no se prueba otra; el segundo que recibe el
 *     transporte nunca pasa del presupuesto.
 *   - ninguna llave entera ni ningun cuerpo llega al log, al error ni a los intentos; el log dice [ia:<nombre>].
 *   - transporteCurl: un POST sin seguir redirecciones, con las cabeceras que arma el adaptador para cada llave.
 *
 * Uso:
 *   php tools/test_ia_cliente_llaves.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/IaClienteLlaves.php';
// Solo para comparar el reparto de llaves con el de AnthropicClient: IaClienteLlaves no lo carga ni lo usa.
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

/** Respuesta 200 de un chat (con la forma de Chat Completions). */
function cl_ok(string $texto = 'listo'): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'chatcmpl-1', 'object' => 'chat.completion',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $texto], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ]), 'error' => ''];
}

/** Respuesta de error con la forma de OpenAI: {"error":{"message","type","param","code"}}. */
function cl_err(int $status, string $tipo = 'server_error', string $mensaje = 'algo fallo'): array
{
    return ['status' => $status, 'body' => json_encode(['error' => ['message' => $mensaje, 'type' => $tipo, 'param' => null, 'code' => null]]), 'error' => ''];
}

/** Respuesta de error con la forma de Gemini: {"error":{"code":400,"message","status":"INVALID_ARGUMENT"}}. */
function cl_err_gemini(int $status, string $estado, string $mensaje = 'algo fallo'): array
{
    return ['status' => $status, 'body' => json_encode(['error' => ['code' => $status, 'message' => $mensaje, 'status' => $estado]]), 'error' => ''];
}

/** Una respuesta con el cuerpo tal cual. */
function cl_cuerpo(int $status, string $cuerpo): array
{
    return ['status' => $status, 'body' => $cuerpo, 'error' => ''];
}

/** Transporte falso de TRES argumentos: contesta una respuesta del guion por llamada y anota cada llamada en $llamadas. */
function cl_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

/** Corre $fn con error_log() a un archivo: [resultado, texto del log]. Una excepcion cuenta como fallo de la prueba. */
function cl_correr(callable $fn): array
{
    [$resultado, $excepcion, $log] = wa_con_log($fn);
    if ($excepcion !== null) {
        wa_chk('no lanza excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
    }
    return [$resultado, $log];
}

echo "\nContrato fijo\n";
wa_chk('los segundos: 30 para todas las llaves juntas y 3 como minimo para probar otra',
    IaClienteLlaves::PRESUPUESTO_SEG === 30 && IaClienteLlaves::MIN_INTENTO_SEG === 3);
wa_chk('los codigos de fallo son los mismos que los de AnthropicClient',
    IaClienteLlaves::SIN_LLAVES === 'SIN_LLAVES' && IaClienteLlaves::PEDIDO_INVALIDO === 'PEDIDO_INVALIDO'
    && IaClienteLlaves::FALLARON_TODAS === 'FALLARON_TODAS' && IaClienteLlaves::SIN_TIEMPO === 'SIN_TIEMPO'
    && IaClienteLlaves::SIN_LLAVES === AnthropicClient::SIN_LLAVES && IaClienteLlaves::PEDIDO_INVALIDO === AnthropicClient::PEDIDO_INVALIDO
    && IaClienteLlaves::FALLARON_TODAS === AnthropicClient::FALLARON_TODAS && IaClienteLlaves::SIN_TIEMPO === AnthropicClient::SIN_TIEMPO);
$ref = new ReflectionClass('IaClienteLlaves');
$codigo = (string) file_get_contents(__DIR__ . '/../src/Utils/Ia/IaClienteLlaves.php');
$sinComentarios = '';
foreach (token_get_all($codigo) as $token) {
    if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    $sinComentarios .= is_array($token) ? $token[1] : $token;
}
wa_chk('es final, no hereda de nadie y no carga ni nombra a AnthropicClient (el codigo, no los comentarios)',
    $ref->isFinal() && $ref->getParentClass() === false && !preg_match('/\b(require|include)(_once)?\b/', $sinComentarios)
    && !str_contains($sinComentarios, 'AnthropicClient'));

echo "\nLas llaves: lo que se escribe en el .env, igual que AnthropicClient::parsearClaves\n";
$casos = [
    'una llave' => [[K1], [K1]],
    'dos llaves en un elemento, en el orden escrito' => [[K1 . ',' . K2], [K1, K2]],
    'un elemento por llave' => [[K1, K2], [K1, K2]],
    'espacios y comas de mas' => [[' ' . K1 . ' , ' . K2 . ' ,, '], [K1, K2]],
    'punto y coma o espacios como separador' => [[K1 . ';' . K2 . ' ' . K3], [K1, K2, K3]],
    'repetida: queda en el lugar de la primera' => [[K1 . ',' . K2 . ',' . K1], [K1, K2]],
    'entre comillas dobles (el .env las deja tal cual)' => [['"' . K1 . ',' . K2 . '"'], [K1, K2]],
    'entre comillas simples y cada una aparte' => [["'" . K1 . "', '" . K2 . "'"], [K1, K2]],
    'fin de linea de Windows al final' => [[K1 . ',' . K2 . "\r"], [K1, K2]],
    'un comentario al final de la linea no se toma por una llave' => [[K1 . ',' . K2 . ' # la de respaldo'], [K1, K2]],
    'varios elementos: se concatenan en orden y sin repetir' => [[K1, K2 . ',' . K1 . ',' . K3], [K1, K2, K3]],
    'una linea comentada no tiene llaves' => [['# ' . K1], []],
    'vacio' => [[''], []],
    'solo espacios' => [['   '], []],
    'ningun elemento' => [[], []],
];
foreach ($casos as $nombre => [$elementos, $esperadas]) {
    $llamadas = [];
    $c = new IaClienteLlaves('openai', $elementos, cl_transporte(array_fill(0, 6, cl_err(500)), $llamadas));
    cl_correr(fn () => $c->enviar($CUERPO));
    wa_chk($nombre,
        array_column($llamadas, 'clave') === $esperadas && $c->cantidadClaves() === count($esperadas) && $c->tieneClaves() === ($esperadas !== [])
        && $esperadas === AnthropicClient::parsearClaves(...$elementos), $llamadas);
}

echo "\nenviar: sin llaves y con un pedido imposible\n";
$llamadas = [];
$c = new IaClienteLlaves('openai', [], cl_transporte([cl_ok()], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('sin llaves: SIN_LLAVES, status 0, sin intentos y no se llama a nadie',
    $r['ok'] === false && $r['codigo'] === IaClienteLlaves::SIN_LLAVES && $r['status'] === 0 && $r['intentos'] === [] && $llamadas === [], $r);
wa_chk('el texto dice de que proveedor faltan las llaves', str_contains($r['error'], 'openai'), $r['error']);
wa_chk('el resultado de un fallo trae exactamente ok, status, codigo, error e intentos',
    (function () use ($r) { $k = array_keys($r); sort($k); return $k === ['codigo', 'error', 'intentos', 'ok', 'status']; })(), array_keys($r));

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1], cl_transporte([cl_ok()], $llamadas));
[$r] = cl_correr(fn () => $c->enviar(['messages' => [['role' => 'user', 'content' => "\xB1\x31"]]]));
wa_chk('un cuerpo que no se puede pasar a JSON: PEDIDO_INVALIDO y no se gasta ninguna llamada',
    $r['ok'] === false && $r['codigo'] === IaClienteLlaves::PEDIDO_INVALIDO && $r['status'] === 0 && $llamadas === [], $r);

echo "\nenviar: la primera llave sirve\n";
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_ok('hola')], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('responde la primera, con la respuesta ya decodificada y sin fallos que contar',
    $r['ok'] === true && $r['status'] === 200 && $r['llave'] === 1 && ($r['datos']['choices'][0]['message']['content'] ?? null) === 'hola' && $r['intentos'] === [], $r);
wa_chk('el resultado de un exito trae exactamente ok, status, datos, llave e intentos',
    (function () use ($r) { $k = array_keys($r); sort($k); return $k === ['datos', 'intentos', 'llave', 'ok', 'status']; })(), array_keys($r));
wa_chk('una sola llamada, con la primera llave y el cuerpo tal cual (con sus tildes y signos, sin escapar)',
    count($llamadas) === 1 && $llamadas[0]['clave'] === K1 && json_decode($llamadas[0]['json'], true) === $CUERPO
    && str_contains($llamadas[0]['json'], 'Factura número 12, ¿cuánto es?'), $llamadas);
wa_chk('el primer intento tiene todo el presupuesto de tiempo', ($llamadas[0]['timeout'] ?? null) === IaClienteLlaves::PRESUPUESTO_SEG, $llamadas);
wa_chk('sin fallos no se escribe nada en el log', trim($log) === '', $log);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1], cl_transporte([cl_ok()], $llamadas));
cl_correr(fn () => $c->enviar($CUERPO, 12));
wa_chk('un presupuesto propio se le pasa al transporte', ($llamadas[0]['timeout'] ?? null) === 12, $llamadas);

echo "\nenviar: una llave que falla pasa a la siguiente\n";
$fallas = [
    'sin respuesta de la red (status 0)' => [['status' => 0, 'body' => '', 'error' => 'Connection refused'], 0, 'sin_respuesta'],
    '400 invalid_request_error (hay quien reparte los problemas de saldo entre el 400 y el 402)' => [cl_err(400, 'invalid_request_error'), 400, 'invalid_request_error'],
    '401 (llave revocada o mal escrita)' => [cl_err(401, 'invalid_request_error', 'Incorrect API key provided'), 401, 'invalid_request_error'],
    '402 (sin saldo)' => [cl_err(402, 'billing_error'), 402, 'billing_error'],
    '403 (sin permiso)' => [cl_err(403, 'permission_error'), 403, 'permission_error'],
    '404 (modelo no habilitado para esa cuenta)' => [cl_err(404, 'not_found_error'), 404, 'not_found_error'],
    '429 (limite de uso)' => [cl_err(429, 'rate_limit_error'), 429, 'rate_limit_error'],
    '500 (el servicio fallo)' => [cl_err(500, 'server_error'), 500, 'server_error'],
    '503 (saturado)' => [cl_err(503, 'service_unavailable'), 503, 'service_unavailable'],
    '429 de Gemini (RESOURCE_EXHAUSTED)' => [cl_err_gemini(429, 'RESOURCE_EXHAUSTED'), 429, 'RESOURCE_EXHAUSTED'],
    '503 de Gemini (UNAVAILABLE)' => [cl_err_gemini(503, 'UNAVAILABLE'), 503, 'UNAVAILABLE'],
    '502 con la pagina de error de un proxy' => [cl_cuerpo(502, '<html>Bad gateway</html>'), 502, null],
    '302 (no se sigue la redireccion)' => [cl_cuerpo(302, ''), 302, null],
    '200 con un cuerpo que no es JSON (la pagina de error de un proxy)' => [cl_cuerpo(200, '<html>Bad gateway</html>'), 200, 'respuesta_invalida'],
    '200 con un cuerpo vacio' => [cl_cuerpo(200, ''), 200, 'respuesta_invalida'],
    '200 con []' => [cl_cuerpo(200, '[]'), 200, 'respuesta_invalida'],
    '200 con {}' => [cl_cuerpo(200, '{}'), 200, 'respuesta_invalida'],
    '200 con una lista con contenido (no es un objeto)' => [cl_cuerpo(200, '[1,2,3]'), 200, 'respuesta_invalida'],
    '200 con un texto JSON' => [cl_cuerpo(200, '"listo"'), 200, 'respuesta_invalida'],
    '202 con un JSON con contenido (aceptado, sin resultado)' => [['status' => 202, 'body' => cl_ok()['body'], 'error' => ''], 202, 'sin_resultado'],
    '201 con un JSON con contenido' => [['status' => 201, 'body' => cl_ok()['body'], 'error' => ''], 201, 'sin_resultado'],
    '204 sin cuerpo' => [cl_cuerpo(204, ''), 204, 'sin_resultado'],
];
foreach ($fallas as $nombre => [$falla, $status, $tipo]) {
    $llamadas = [];
    $c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([$falla, cl_ok('segunda')], $llamadas));
    [$r] = cl_correr(fn () => $c->enviar($CUERPO));
    $i = $r['intentos'][0] ?? [];
    wa_chk($nombre . ' → responde la segunda y deja su intento',
        $r['ok'] === true && $r['llave'] === 2 && count($llamadas) === 2 && $llamadas[1]['clave'] === K2 && count($r['intentos']) === 1
        && ($i['llave'] ?? null) === 1 && ($i['status'] ?? null) === $status && array_key_exists('tipo', $i) && $i['tipo'] === $tipo
        && ($i['termina_en'] ?? null) === 'termina en 1111', $r);
}

foreach (['sin_respuesta' => ['status' => 0, 'body' => '', 'error' => ''], 'respuesta_invalida' => cl_cuerpo(200, '[]'), 'sin_resultado' => cl_cuerpo(202, '{"id":"x"}')] as $tipoInventado => $falla) {
    $llamadas = [];
    $c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([$falla, cl_ok()], $llamadas));
    [$r] = cl_correr(fn () => $c->enviar($CUERPO));
    $i = $r['intentos'][0] ?? [];
    wa_chk("un intento «{$tipoInventado}» deja un mensaje para soporte", ($i['tipo'] ?? null) === $tipoInventado && is_string($i['mensaje'] ?? null) && $i['mensaje'] !== '', $i);
}
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([['status' => 0, 'body' => '', 'error' => ''], cl_ok()], $llamadas));
[$r] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('sin respuesta y sin motivo, el mensaje dice «sin respuesta»', ($r['intentos'][0]['mensaje'] ?? null) === 'sin respuesta', $r);

$llamadas = [];
$lanza = static function (string $clave, string $json, int $timeoutSeg) use (&$llamadas): array {
    $llamadas[] = $clave;
    if (count($llamadas) === 1) {
        throw new RuntimeException('se cayo con ' . $clave);
    }
    return cl_ok('segunda');
};
$c = new IaClienteLlaves('openai', [K1, K2], $lanza);
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('un transporte que lanza una excepcion cuenta como una llave que fallo: se pasa a la siguiente y la llave no se filtra',
    $r['ok'] === true && $r['llave'] === 2 && ($r['intentos'][0]['tipo'] ?? null) === 'sin_respuesta' && $r['intentos'][0]['status'] === 0
    && !str_contains($log . json_encode($r), K1), [$r, $log]);

$c = new IaClienteLlaves('openai', [K1, K2], static fn (string $clave, string $json, int $timeoutSeg) => $clave === K1 ? 'no es una respuesta' : cl_ok('segunda'));
[$r] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('un transporte que no devuelve un arreglo cuenta como una llave sin respuesta',
    $r['ok'] === true && $r['llave'] === 2 && ($r['intentos'][0]['status'] ?? null) === 0 && ($r['intentos'][0]['tipo'] ?? null) === 'sin_respuesta', $r);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2, K3], cl_transporte([cl_err(401, 'invalid_request_error', 'Incorrect API key'), cl_err_gemini(429, 'RESOURCE_EXHAUSTED', 'cuota agotada'), cl_ok('tercera')], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('fallan dos y responde la tercera: llave 3 y los dos intentos fallidos, en orden',
    $r['ok'] === true && $r['llave'] === 3 && array_column($r['intentos'], 'llave') === [1, 2]
    && array_column($r['intentos'], 'status') === [401, 429] && array_column($r['intentos'], 'tipo') === ['invalid_request_error', 'RESOURCE_EXHAUSTED']
    && array_column($r['intentos'], 'mensaje') === ['Incorrect API key', 'cuota agotada']
    && array_column($r['intentos'], 'termina_en') === ['termina en 1111', 'termina en 2222'], $r);
wa_chk('cada llamada fue con su llave, en orden', array_column($llamadas, 'clave') === [K1, K2, K3], $llamadas);
wa_chk('el log dice de que proveedor es, cual llave fallo y por que, y que paso a la siguiente',
    str_contains($log, '[ia:openai] llave #1 (termina en 1111) fallo: HTTP 401 invalid_request_error - Incorrect API key; paso a la siguiente')
    && str_contains($log, '[ia:openai] llave #2 (termina en 2222) fallo: HTTP 429 RESOURCE_EXHAUSTED - cuota agotada; paso a la siguiente')
    && str_contains($log, '[ia:openai] respondio la llave #3 (termina en 3333) despues de 2 fallos'), $log);
$todo = $log . json_encode($r, JSON_UNESCAPED_UNICODE);
wa_chk('ninguna llave completa llega al log ni al resultado', !str_contains($todo, K1) && !str_contains($todo, K2) && !str_contains($todo, K3), $todo);

$llamadas = [];
$c = new IaClienteLlaves('groq', [K1, K2], cl_transporte([cl_err(500), cl_ok()], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('el nombre del proveedor es el que se pasa, no uno fijo: [ia:groq]', str_contains($log, '[ia:groq] llave #1') && str_contains($log, '[ia:groq] respondio la llave #2') && !str_contains($log, '[ia:openai]'), $log);

echo "\nEl tipo y el mensaje del error\n";
$formas = [
    'error.type (OpenAI)' => [401, '{"error":{"message":"Incorrect API key","type":"invalid_request_error","code":"invalid_api_key"}}', 'invalid_request_error', 'Incorrect API key'],
    'error.status (Gemini), porque no hay type' => [400, '{"error":{"code":400,"message":"API key not valid.","status":"INVALID_ARGUMENT"}}', 'INVALID_ARGUMENT', 'API key not valid.'],
    'error.code de texto, si no hay type ni status' => [429, '{"error":{"code":"rate_limit_exceeded","message":"vas muy rapido"}}', 'rate_limit_exceeded', 'vas muy rapido'],
    'error.code numerico: no es un tipo' => [429, '{"error":{"code":429,"message":"vas muy rapido"}}', null, 'vas muy rapido'],
    'type gana sobre status y code' => [400, '{"error":{"type":"T","status":"S","code":"C","message":"m"}}', 'T', 'm'],
    'status gana sobre code' => [400, '{"error":{"status":"S","code":"C","message":"m"}}', 'S', 'm'],
    'un type vacio se salta' => [400, '{"error":{"type":"","status":"S","message":"m"}}', 'S', 'm'],
    'un type que no es texto se salta' => [400, '{"error":{"type":5,"code":"C","message":"m"}}', 'C', 'm'],
    'el error como texto suelto' => [401, '{"error":"Invalid API key"}', null, 'Invalid API key'],
    'un message suelto (un gateway)' => [403, '{"message":"Forbidden"}', null, 'Forbidden'],
    'sin nada que reconocer' => [500, '{"foo":"bar"}', null, null],
    'un cuerpo que no es JSON' => [500, '<html>Internal Server Error</html>', null, null],
];
foreach ($formas as $nombre => [$status, $cuerpo, $tipo, $mensaje]) {
    $llamadas = [];
    $c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_cuerpo($status, $cuerpo), cl_ok()], $llamadas));
    [$r] = cl_correr(fn () => $c->enviar($CUERPO));
    $i = $r['intentos'][0] ?? [];
    wa_chk($nombre, array_key_exists('tipo', $i) && $i['tipo'] === $tipo && array_key_exists('mensaje', $i) && $i['mensaje'] === $mensaje, $i);
}

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_cuerpo(500, json_encode(['error' => ['message' => 'uno', 'type' => 'x'], 'request_id' => 'req_9'])), cl_ok()], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('si la respuesta trae un request_id, queda en el intento y en el log', ($r['intentos'][0]['request_id'] ?? null) === 'req_9' && str_contains($log, '[req_9]'), [$r, $log]);
wa_chk('si no lo trae, el intento lo deja en null', (function () use ($CUERPO) {
    $l = [];
    $c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_err(500), cl_ok()], $l));
    [$r] = cl_correr(fn () => $c->enviar($CUERPO));
    return array_key_exists('request_id', $r['intentos'][0]) && $r['intentos'][0]['request_id'] === null;
})());

echo "\nEl mensaje y el tipo salen limpios: una linea, de largo acotado y sin la llave\n";
$largo = str_repeat('palabra ', 80);
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_err(400, 'invalid_request_error', "primera linea\n\r\n  segunda\tlinea " . $largo), cl_ok()], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
$m = (string) ($r['intentos'][0]['mensaje'] ?? '');
wa_chk('el mensaje sale en una sola linea (los saltos y los espacios repetidos se juntan)', str_starts_with($m, 'primera linea segunda linea palabra') && !preg_match('/[\r\n\t]/', $m), $m);
wa_chk('el mensaje no pasa de 300 caracteres (y avisa que se corto con «...»)', mb_strlen($m) <= 303 && str_ends_with($m, '...'), mb_strlen($m));
$lineas = array_values(array_filter(preg_split('/\r?\n/', $log) ?: [], static fn (string $l): bool => trim($l) !== ''));
wa_chk('el log tampoco trae saltos de linea del mensaje: una linea por el fallo y una por la llave que respondio',
    count($lineas) === 2 && str_contains($lineas[0], 'primera linea segunda linea palabra') && str_ends_with($lineas[0], '; paso a la siguiente')
    && str_contains($lineas[1], 'respondio la llave #2'), $log);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_cuerpo(401, json_encode(['error' => ['message' => 'invalid key ' . K1, 'type' => "auth\nFAKE LINE " . K1 . str_repeat('x', 200)]])), cl_ok()], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
$t = (string) ($r['intentos'][0]['tipo'] ?? '');
wa_chk('un tipo con saltos de linea, con la llave y larguisimo sale en una linea, sin la llave y de menos de 100 caracteres',
    !preg_match('/[\r\n]/', $t) && !str_contains($t, K1) && strlen($t) < 100 && str_starts_with($t, 'auth FAKE LINE'), $t);
$lineas = array_values(array_filter(preg_split('/\r?\n/', $log) ?: [], static fn (string $l): bool => trim($l) !== ''));
wa_chk('...y el log no se parte en mas lineas que eventos (el fallo y la llave que respondio) ni muestra la llave',
    count($lineas) === 2 && str_ends_with($lineas[0], '; paso a la siguiente') && !str_contains($log . json_encode($r), K1), $log);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_cuerpo(500, json_encode(['error' => ['message' => 'uno'], 'request_id' => "req\nFALSA " . K1 . str_repeat('z', 200)])), cl_ok()], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
$rid = (string) ($r['intentos'][0]['request_id'] ?? '');
wa_chk('un request_id con saltos de linea, con la llave y larguisimo sale en una linea, sin la llave y corto',
    $rid !== '' && !preg_match('/[\r\n]/', $rid) && !str_contains($rid, K1) && strlen($rid) < 100 && !str_contains($log, K1) && str_starts_with($rid, 'req FALSA'), $rid);

echo "\nenviar: ninguna llave sirve\n";
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2, K3], cl_transporte([cl_err(401, 'invalid_request_error', 'Incorrect API key'), cl_err(429, 'rate_limit_error'), cl_err(503, 'service_unavailable', 'Overloaded')], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('FALLARON_TODAS, con el status del ultimo intento', $r['ok'] === false && $r['codigo'] === IaClienteLlaves::FALLARON_TODAS && $r['status'] === 503, $r);
wa_chk('se probaron las tres, una vez cada una y en orden', array_column($llamadas, 'clave') === [K1, K2, K3], $llamadas);
wa_chk('un intento por llave, con su status y su tipo', array_column($r['intentos'], 'status') === [401, 429, 503]
    && array_column($r['intentos'], 'tipo') === ['invalid_request_error', 'rate_limit_error', 'service_unavailable'], $r['intentos']);
wa_chk('el texto nombra al proveedor, cuenta las llaves y dice como fallo la ultima, sin nombrar ninguna llave',
    str_contains($r['error'], 'openai') && str_contains($r['error'], '3 llaves') && str_contains($r['error'], '503') && str_contains($r['error'], 'service_unavailable') && !str_contains($r['error'], 'clave-falsa'), $r['error']);
wa_chk('el log avisa que la ultima no tiene siguiente', substr_count($log, 'paso a la siguiente') === 2 && str_contains($log, '[ia:openai] llave #3 (termina en 3333) fallo: HTTP 503 service_unavailable - Overloaded; no quedan mas llaves'), $log);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1], cl_transporte([cl_err(401, 'invalid_request_error')], $llamadas));
[$r] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('con una sola llave que falla: el texto dice «la llave configurada»', $r['ok'] === false && str_contains($r['error'], 'la llave configurada') && count($llamadas) === 1, $r['error']);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([['status' => 0, 'body' => '', 'error' => 'Could not resolve host'], cl_cuerpo(200, '[]')], $llamadas));
[$r] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('el ultimo intento sin respuesta del servidor: status 0 al final y el motivo en el texto',
    $r['ok'] === false && $r['codigo'] === IaClienteLlaves::FALLARON_TODAS && $r['status'] === 200 && str_contains($r['error'], 'respuesta_invalida'), $r);

echo "\nenviar: ni las llaves ni los cuerpos se filtran\n";
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_err(401, 'invalid_request_error', 'invalid key: ' . K1), cl_err(401, 'invalid_request_error', 'tampoco sirve ' . K2)], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
$todo = $log . json_encode($r, JSON_UNESCAPED_UNICODE);
wa_chk('si el proveedor repitiera la llave en su mensaje, se tapa con *** en el log y en el resultado', !str_contains($todo, K1) && !str_contains($todo, K2) && str_contains($todo, '***'), $todo);

$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([['status' => 0, 'body' => '', 'error' => 'fallo al conectar usando ' . K1], cl_err(500)], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
$todo = $log . json_encode($r, JSON_UNESCAPED_UNICODE);
wa_chk('si cURL repitiera la llave en su motivo, tambien se tapa', !str_contains($todo, K1) && str_contains($todo, '***'), $todo);

$llamadas = [];
$c = new IaClienteLlaves('openai', ['abc123'], cl_transporte([cl_err(401, 'invalid_request_error')], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('una llave tan corta que la terminacion la mostraria entera no se muestra: «llave corta»',
    !str_contains($log . json_encode($r), 'abc123') && str_contains($log, 'llave corta') && ($r['intentos'][0]['termina_en'] ?? null) === 'llave corta', [$r, $log]);

$secreto = 'FACTURA-SECRETA-999 RNC 131-00000-1';
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2, K3], cl_transporte([
    cl_cuerpo(500, json_encode(['error' => ['message' => 'fallo', 'type' => 'server_error', 'detalle' => $secreto], 'eco' => $secreto])),
    cl_cuerpo(200, '<html>' . $secreto . '</html>'),
    cl_cuerpo(202, json_encode(['eco' => $secreto])),
], $llamadas));
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO));
wa_chk('ni el cuerpo de una respuesta fallida ni el de una que no sirve llegan al log, al error ni a los intentos',
    !str_contains($log . json_encode($r, JSON_UNESCAPED_UNICODE), 'FACTURA-SECRETA') && count($r['intentos']) === 3, [$r, $log]);

echo "\nenviar: el tiempo es de todas las llaves juntas\n";
$t = 1000.0;
$reloj = static function () use (&$t): float {
    return $t;
};
$llamadas = [];
$guion = [cl_err(503), cl_err(503), cl_ok()];
$lento = static function (string $clave, string $json, int $timeoutSeg) use (&$guion, &$llamadas, &$t): array {
    $llamadas[] = ['clave' => $clave, 'timeout' => $timeoutSeg];
    $t += 20.0; // cada llamada tarda 20 s
    return array_shift($guion);
};
$c = new IaClienteLlaves('openai', [K1, K2, K3], $lento, $reloj);
[$r, $log] = cl_correr(fn () => $c->enviar($CUERPO, 25));
wa_chk('la primera llamada usa los 25 s y la segunda solo los 5 que quedan', array_column($llamadas, 'timeout') === [25, 5], $llamadas);
wa_chk('sin tiempo para la tercera: SIN_TIEMPO, la tercera ni se intenta y el status es el del ultimo intento',
    $r['ok'] === false && $r['codigo'] === IaClienteLlaves::SIN_TIEMPO && $r['status'] === 503 && array_column($llamadas, 'clave') === [K1, K2] && count($r['intentos']) === 2, $r);
wa_chk('el log lo dice, con el proveedor', str_contains($log, '[ia:openai] sin tiempo'), $log);
wa_chk('el texto del fallo cuenta cuantas llaves se probaron y de cuantas', str_contains($r['error'], '2 de 3'), $r['error']);

// El limite es «menos de MIN_INTENTO_SEG»: con justo 3 s se prueba; con 2.999 no.
$limites = ['justo 3 s' => [22.0, true], '2 s' => [23.0, false], '2.999 s' => [22.001, false]];
foreach ($limites as $nombre => [$gasta, $seProbara]) {
    $t = 1000.0;
    $llamadas = [];
    $guion = [cl_err(503), cl_ok()];
    $gastador = static function (string $clave, string $json, int $timeoutSeg) use (&$guion, &$llamadas, &$t, $gasta): array {
        $llamadas[] = ['clave' => $clave, 'timeout' => $timeoutSeg];
        $t += $gasta;
        return array_shift($guion);
    };
    $c = new IaClienteLlaves('openai', [K1, K2], $gastador, $reloj);
    [$r] = cl_correr(fn () => $c->enviar($CUERPO, 25));
    wa_chk("con $nombre restantes " . ($seProbara ? 'se prueba la segunda llave (con ese tiempo)' : 'no se prueba la segunda: SIN_TIEMPO'),
        $seProbara
            ? ($r['ok'] === true && $r['llave'] === 2 && ($llamadas[1]['timeout'] ?? null) === 3)
            : ($r['ok'] === false && $r['codigo'] === IaClienteLlaves::SIN_TIEMPO && count($llamadas) === 1),
        [$r, $llamadas]);
}

$t = 1000.0;
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1, K2], cl_transporte([cl_err(500), cl_ok()], $llamadas), $reloj);
[$r] = cl_correr(fn () => $c->enviar($CUERPO, 0));
wa_chk('con un presupuesto de 0 la primera llave se prueba igual (1 s) y no queda tiempo para la segunda',
    count($llamadas) === 1 && $llamadas[0]['timeout'] === 1 && $r['codigo'] === IaClienteLlaves::SIN_TIEMPO, [$llamadas, $r]);

// Si el reloj del servidor se atrasa a mitad de la lectura, lo que queda de tiempo crece; el transporte nunca recibe mas que el presupuesto.
$lecturas = [1000.0, 990.0, 990.0, 990.0];
$relojAtrasado = static function () use (&$lecturas): float {
    return count($lecturas) > 1 ? array_shift($lecturas) : $lecturas[0];
};
$llamadas = [];
$c = new IaClienteLlaves('openai', [K1], cl_transporte([cl_ok()], $llamadas), $relojAtrasado);
cl_correr(fn () => $c->enviar($CUERPO, 25));
wa_chk('si el reloj se atrasa, el transporte recibe a lo mas el presupuesto (25 s) y no los 35 que «quedarian»', ($llamadas[0]['timeout'] ?? null) === 25, $llamadas);

echo "\ntransporteCurl: una conexion que no se puede abrir\n";
if (!function_exists('curl_init')) {
    echo "  [OMIT] curl no esta cargado en este php\n";
} else {
    $recibidas = [];
    $cabecerasDe = static function (string $clave) use (&$recibidas): array {
        $recibidas[] = $clave;
        return ['Content-Type: application/json', 'Authorization: Bearer ' . $clave, 'Expect:'];
    };
    $transporte = IaClienteLlaves::transporteCurl('http://127.0.0.1:1/x', $cabecerasDe);
    $r = $transporte(K1, '{}', 3);
    wa_chk('sin nadie escuchando: status 0, cuerpo vacio y el motivo en error, sin la llave',
        $r['status'] === 0 && $r['body'] === '' && $r['error'] !== '' && !str_contains($r['error'], K1), $r);
    wa_chk('las cabeceras de la llamada se piden al adaptador, una vez y con la llave de esa llamada', $recibidas === [K1], $recibidas);
    $r = $transporte(K2, '{}', 3);
    wa_chk('...y en la llamada siguiente, con la suya', $recibidas === [K1, K2], $recibidas);

    $recibidas = [];
    $c = new IaClienteLlaves('openai', [K1, K2], $transporte);
    [$r] = cl_correr(fn () => $c->enviar($CUERPO, 6));
    wa_chk('con llaves que no logran conectar: se prueban las dos y falla todo con status 0',
        $r['ok'] === false && $r['codigo'] === IaClienteLlaves::FALLARON_TODAS && array_column($r['intentos'], 'llave') === [1, 2]
        && array_column($r['intentos'], 'status') === [0, 0] && array_column($r['intentos'], 'tipo') === ['sin_respuesta', 'sin_respuesta']
        && $recibidas === [K1, K2] && !str_contains(json_encode($r), K1), [$r, $recibidas]);
}
wa_chk('el envio de cURL no sigue redirecciones (CURLOPT_FOLLOWLOCATION apagado) y cierra el handle solo antes de PHP 8.5',
    preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*false/', $sinComentarios) === 1 && !preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*true/', $sinComentarios)
    && str_contains($sinComentarios, 'PHP_VERSION_ID < 80500'));

wa_fin();
