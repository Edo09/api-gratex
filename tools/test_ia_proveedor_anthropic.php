<?php
/**
 * test_ia_proveedor_anthropic.php — El adaptador de Anthropic (src/Utils/Ia/IaProveedorAnthropic.php): traduce el pedido
 * neutro de la lectura de facturas al cuerpo de POST /v1/messages y la respuesta de Anthropic al resultado neutro. Sin red
 * ni base de datos: AnthropicClient es el de verdad, con un transporte falso.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md): la lectura deja de hablar solo con Anthropic; cada proveedor
 * tiene un adaptador y este es el primero. NO puede cambiar nada de lo que hoy se manda: el cuerpo, la cabecera beta de los
 * fallbacks y el paso de una llave a la siguiente son los de siempre.
 *
 * Lo que fija:
 *   - nombre, modelo, PDF y llaves del adaptador.
 *   - cuerpo(): el cuerpo de POST /v1/messages (sin temperature/top_p/top_k/thinking, el archivo solo en el mensaje del
 *     usuario, reglas en system, esquema estricto, fallbacks salvo apagados o con Haiku, y el orden de las claves).
 *   - resultadoDe(): el texto del modelo, como termino (normal, cortado, rechazado) y los tokens.
 *   - leer(): las llaves por orden, el paso a la siguiente, la cabecera beta en cada intento, el tiempo recibido y que
 *     ninguna llave entera llegue al resultado ni al log.
 *
 * Uso:
 *   php tools/test_ia_proveedor_anthropic.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFactura.php';
require_once __DIR__ . '/../src/Utils/Ia/IaProveedorAnthropic.php';

const RNC_EMPRESA = '130000001';
// Llaves de mentira, que no se parecen a una real: el repositorio es publico.
const K1 = 'clave-falsa-uno-AAAA1111';
const K2 = 'clave-falsa-dos-BBBB2222';
const TEXTO_MODELO = '{"es_comprobante_fiscal":true}';

/** Respuesta 200 de un mensaje con ese texto del modelo. */
function ipa_ok(string $texto = TEXTO_MODELO, string $stop = 'end_turn', int $entrada = 1200, int $salida = 340): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => $stop,
        'content' => [['type' => 'text', 'text' => $texto]],
        'usage' => ['input_tokens' => $entrada, 'output_tokens' => $salida],
    ]), 'error' => ''];
}

/** Respuesta de error de la API. */
function ipa_err(int $status, string $tipo = 'api_error', string $mensaje = 'algo fallo'): array
{
    return ['status' => $status, 'body' => json_encode([
        'type' => 'error', 'error' => ['type' => $tipo, 'message' => $mensaje], 'request_id' => 'req_prueba',
    ]), 'error' => ''];
}

/** Transporte falso: una respuesta del guion por llamada; anota cada llamada en $llamadas. */
function ipa_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg, array $extra = []) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg, 'extra' => $extra];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

/** El adaptador sobre un AnthropicClient de verdad con ese guion. */
function ipa_proveedor(array $claves, array $guion, array &$llamadas, ?array $config = null): IaProveedorAnthropic
{
    return new IaProveedorAnthropic(new AnthropicClient($claves, ipa_transporte($guion, $llamadas)), $config ?? LecturaFactura::configuracion([]));
}

/** Corre $fn con error_log() a un archivo: [resultado, texto del log]. Una excepcion cuenta como fallo de la prueba. */
function ipa_correr(callable $fn): array
{
    [$resultado, $excepcion, $log] = wa_con_log($fn);
    if ($excepcion !== null) {
        wa_chk('no lanza excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
    }
    return [$resultado, $log];
}

$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 40);
$pdf = "%PDF-1.4\n" . str_repeat('x', 40);
$cfg = LecturaFactura::configuracion([]);
$pedido = LecturaFactura::pedidoNeutro('image/jpeg', $jpeg, RNC_EMPRESA);

echo "\nEl adaptador: quien es\n";
$ll = [];
$p = ipa_proveedor([K1], [], $ll);
wa_chk('es un IaProveedor y se llama anthropic', $p instanceof IaProveedor && $p->nombre() === 'anthropic' && IaProveedorAnthropic::NOMBRE === 'anthropic');
wa_chk('el modelo es el de la configuracion (por defecto claude-opus-5-5)', $p->modelo() === 'claude-opus-5-5', $p->modelo());
wa_chk('con IA_LECTURA_MODELO el modelo es ese', ipa_proveedor([K1], [], $ll, LecturaFactura::configuracion(['IA_LECTURA_MODELO' => 'claude-sonnet-5-5']))->modelo() === 'claude-sonnet-5-5');
wa_chk('una configuracion sin modelo o con el modelo vacio cae al de siempre', ipa_proveedor([K1], [], $ll, [])->modelo() === 'claude-opus-5-5' && ipa_proveedor([K1], [], $ll, ['modelo' => ''])->modelo() === 'claude-opus-5-5');
wa_chk('lee PDF', $p->leePdf() === true);
wa_chk('tieneLlaves sigue al cliente: con llaves si, sin llaves no', $p->tieneLlaves() === true && ipa_proveedor([], [], $ll)->tieneLlaves() === false && ipa_proveedor(['', '  '], [], $ll)->tieneLlaves() === false);

echo "\ncuerpo(): el cuerpo de POST /v1/messages\n";
$cuerpo = IaProveedorAnthropic::cuerpo($pedido, $cfg);
wa_chk('modelo, max_tokens y esfuerzo de la configuracion',
    $cuerpo['model'] === 'claude-opus-5-5' && $cuerpo['max_tokens'] === 8000 && $cuerpo['output_config']['effort'] === 'medium', $cuerpo['model'] ?? null);
foreach (['temperature', 'top_p', 'top_k', 'thinking'] as $prohibida) {
    wa_chk("el cuerpo no lleva $prohibida", !array_key_exists($prohibida, $cuerpo));
}
wa_chk('salida estructurada: output_config.format es json_schema con el esquema del pedido',
    ($cuerpo['output_config']['format']['type'] ?? null) === 'json_schema' && ($cuerpo['output_config']['format']['schema'] ?? null) === $pedido['esquema']);
wa_chk('fallbacks "default" con su cabecera beta',
    ($cuerpo['fallbacks'] ?? null) === 'default' && IaProveedorAnthropic::cabecerasExtra($cfg) === ['anthropic-beta: server-side-fallback-2026-07-01']
    && IaProveedorAnthropic::BETA_FALLBACKS === 'server-side-fallback-2026-07-01');
$sinFb = LecturaFactura::configuracion(['IA_LECTURA_FALLBACKS' => '0']);
wa_chk('IA_LECTURA_FALLBACKS=0: sin campo fallbacks ni cabecera',
    !array_key_exists('fallbacks', IaProveedorAnthropic::cuerpo($pedido, $sinFb)) && IaProveedorAnthropic::cabecerasExtra($sinFb) === []);
$haiku = LecturaFactura::configuracion(['IA_LECTURA_MODELO' => 'claude-haiku-5-5']);
wa_chk('con un modelo Haiku tampoco van fallbacks ni cabecera, y el modelo es el pedido',
    !array_key_exists('fallbacks', IaProveedorAnthropic::cuerpo($pedido, $haiku)) && IaProveedorAnthropic::cabecerasExtra($haiku) === []
    && IaProveedorAnthropic::cuerpo($pedido, $haiku)['model'] === 'claude-haiku-5-5');
wa_chk('una configuracion sin la clave fallbacks los deja encendidos (ausente = encendido, como hoy)',
    (IaProveedorAnthropic::cuerpo($pedido, ['modelo' => 'claude-opus-5-5'])['fallbacks'] ?? null) === 'default'
    && IaProveedorAnthropic::cabecerasExtra(['modelo' => 'claude-opus-5-5']) === ['anthropic-beta: server-side-fallback-2026-07-01']);
wa_chk('el esfuerzo de la configuracion pasa y uno que no existe cae a medium',
    IaProveedorAnthropic::cuerpo($pedido, LecturaFactura::configuracion(['IA_LECTURA_ESFUERZO' => 'high']))['output_config']['effort'] === 'high'
    && IaProveedorAnthropic::cuerpo($pedido, ['esfuerzo' => 'carisimo'])['output_config']['effort'] === 'medium');

$b64 = base64_encode($jpeg);
$bloque = $cuerpo['messages'][0]['content'][0] ?? [];
wa_chk('un JPEG va como bloque image con su media_type, en base64',
    ($bloque['type'] ?? null) === 'image' && ($bloque['source']['type'] ?? null) === 'base64'
    && ($bloque['source']['media_type'] ?? null) === 'image/jpeg' && ($bloque['source']['data'] ?? null) === $b64);
wa_chk('el archivo en base64 aparece UNA sola vez en todo el cuerpo (ni en system ni en el texto)',
    substr_count((string) json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $b64) === 1);
wa_chk('un solo mensaje, del usuario, con el archivo y la frase corta de siempre',
    count($cuerpo['messages']) === 1 && $cuerpo['messages'][0]['role'] === 'user' && count($cuerpo['messages'][0]['content']) === 2
    && ($cuerpo['messages'][0]['content'][1] ?? null) === ['type' => 'text', 'text' => LecturaFactura::TEXTO_PEDIDO]);
$cuerpoPdf = IaProveedorAnthropic::cuerpo(LecturaFactura::pedidoNeutro('application/pdf', $pdf, RNC_EMPRESA), $cfg);
$bloquePdf = $cuerpoPdf['messages'][0]['content'][0];
wa_chk('un PDF va como bloque document application/pdf, en base64',
    $bloquePdf['type'] === 'document' && $bloquePdf['source']['media_type'] === 'application/pdf' && $bloquePdf['source']['data'] === base64_encode($pdf));
wa_chk('system son las instrucciones del pedido, con el RNC de la empresa',
    $cuerpo['system'] === $pedido['instrucciones'] && str_contains($cuerpo['system'], RNC_EMPRESA));
wa_chk('el orden de las claves es model, max_tokens, fallbacks, system, messages, output_config',
    array_keys($cuerpo) === ['model', 'max_tokens', 'fallbacks', 'system', 'messages', 'output_config'], array_keys($cuerpo));
wa_chk('...y sin fallbacks, el mismo orden sin esa clave', array_keys(IaProveedorAnthropic::cuerpo($pedido, $sinFb)) === ['model', 'max_tokens', 'system', 'messages', 'output_config']);

// El cuerpo completo, byte por byte, escrito a mano: es lo que Anthropic recibe (el mismo que armaba LecturaFactura antes de los
// adaptadores). Cualquier clave de mas, de menos o en otro orden cambia el JSON y rompe estas pruebas.
$esperadoCuerpo = static function (string $modelo, bool $fallbacks, string $mime, string $bytes): array {
    $fuente = ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)];
    $cuerpo = ['model' => $modelo, 'max_tokens' => 8000];
    if ($fallbacks) {
        $cuerpo['fallbacks'] = 'default';
    }
    $cuerpo['system'] = LecturaFactura::instrucciones(RNC_EMPRESA);
    $cuerpo['messages'] = [[
        'role' => 'user',
        'content' => [
            $mime === 'application/pdf' ? ['type' => 'document', 'source' => $fuente] : ['type' => 'image', 'source' => $fuente],
            ['type' => 'text', 'text' => 'Lee este comprobante y devuelve los datos.'],
        ],
    ]];
    $cuerpo['output_config'] = ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => LecturaFactura::esquema()]];
    return $cuerpo;
};
foreach ([
    'un JPEG' => ['image/jpeg', $jpeg, $cfg, 'claude-opus-5-5', true],
    'un PDF' => ['application/pdf', $pdf, $cfg, 'claude-opus-5-5', true],
    'un modelo Haiku' => ['image/jpeg', $jpeg, $haiku, 'claude-haiku-5-5', false],
    'sin fallbacks' => ['image/jpeg', $jpeg, $sinFb, 'claude-opus-5-5', false],
] as $nombre => [$mime, $bytes, $config, $modelo, $conFallbacks]) {
    wa_chk("el cuerpo completo es, byte por byte, el esperado con $nombre",
        json_encode(IaProveedorAnthropic::cuerpo(LecturaFactura::pedidoNeutro($mime, $bytes, RNC_EMPRESA), $config)) === json_encode($esperadoCuerpo($modelo, $conFallbacks, $mime, $bytes)));
}

echo "\nresultadoDe(): lo que contesto Anthropic, sin formato\n";
$resp = static fn (array $content, string $stop = 'end_turn', $usage = ['input_tokens' => 1200, 'output_tokens' => 340]): array => ['stop_reason' => $stop, 'content' => $content, 'usage' => $usage];
$texto = static fn (string $t): array => ['type' => 'text', 'text' => $t];
wa_chk('una respuesta normal: el texto, termino normal y los tokens', IaProveedorAnthropic::resultadoDe($resp([$texto('hola')])) === ['texto' => 'hola', 'termino' => 'normal', 'entrada' => 1200, 'salida' => 340]);
wa_chk('un bloque thinking antes del texto no estorba', IaProveedorAnthropic::resultadoDe($resp([['type' => 'thinking', 'thinking' => ''], $texto('hola')]))['texto'] === 'hola');
wa_chk('el primer bloque de texto es el que vale', IaProveedorAnthropic::resultadoDe($resp([$texto('uno'), $texto('dos')]))['texto'] === 'uno');
wa_chk('solo un bloque thinking: sin texto', IaProveedorAnthropic::resultadoDe($resp([['type' => 'thinking', 'thinking' => '']]))['texto'] === null);
wa_chk('content vacio o ausente: sin texto', IaProveedorAnthropic::resultadoDe($resp([]))['texto'] === null && IaProveedorAnthropic::resultadoDe([])['texto'] === null);
wa_chk('un bloque de texto cuyo text no es texto no cuenta', IaProveedorAnthropic::resultadoDe($resp([['type' => 'text', 'text' => 5]]))['texto'] === null);
wa_chk('stop_reason refusal: rechazado', IaProveedorAnthropic::resultadoDe($resp([$texto('x')], 'refusal'))['termino'] === 'rechazado');
wa_chk('stop_reason max_tokens: cortado', IaProveedorAnthropic::resultadoDe($resp([$texto('x')], 'max_tokens'))['termino'] === 'cortado');
foreach (['end_turn', 'stop_sequence', 'tool_use', 'pause_turn'] as $stop) {
    wa_chk("stop_reason $stop: normal", IaProveedorAnthropic::resultadoDe($resp([$texto('x')], $stop))['termino'] === 'normal');
}
wa_chk('sin stop_reason: normal', IaProveedorAnthropic::resultadoDe(['content' => [$texto('x')]])['termino'] === 'normal');
foreach (['sin usage' => [null, 0, 0], 'tokens -5' => [['input_tokens' => -5, 'output_tokens' => -5], 0, 0], "tokens 'abc'" => [['input_tokens' => 'abc', 'output_tokens' => 'abc'], 0, 0],
    'tokens null' => [['input_tokens' => null, 'output_tokens' => null], 0, 0], 'tokens como texto numerico' => [['input_tokens' => '7', 'output_tokens' => '9'], 7, 9]] as $nombre => [$usage, $e, $s]) {
    $r = IaProveedorAnthropic::resultadoDe($usage === null ? ['content' => [$texto('x')]] : $resp([$texto('x')], 'end_turn', $usage));
    wa_chk("$nombre: entrada $e y salida $s", $r['entrada'] === $e && $r['salida'] === $s, $r);
}

echo "\nleer(): las llaves, la cabecera beta y el tiempo\n";
$ll = [];
$p = ipa_proveedor([K1, K2], [ipa_ok()], $ll);
[$r, $log] = ipa_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una llave que responde: ok, llave 1, sin intentos fallidos, status 200, texto, termino y tokens',
    ($r['ok'] ?? null) === true && $r['llave'] === 1 && $r['intentos'] === [] && $r['status'] === 200 && $r['texto'] === TEXTO_MODELO
    && $r['termino'] === 'normal' && $r['entrada'] === 1200 && $r['salida'] === 340, $r);
wa_chk('el resultado trae solo las claves del contrato neutro', array_keys($r) === ['ok', 'status', 'texto', 'termino', 'entrada', 'salida', 'llave', 'intentos'], array_keys($r));
wa_chk('una sola llamada, con la primera llave y el cuerpo exacto de cuerpo()',
    count($ll) === 1 && $ll[0]['clave'] === K1 && json_decode($ll[0]['json'], true) === IaProveedorAnthropic::cuerpo($pedido, $cfg));
wa_chk('la cabecera beta llega al transporte', $ll[0]['extra'] === ['anthropic-beta: server-side-fallback-2026-07-01'], $ll[0]['extra']);
wa_chk('el tiempo que recibe el transporte no pasa del presupuesto que se le dio', $ll[0]['timeout'] <= 20 && $ll[0]['timeout'] >= 1, $ll[0]['timeout']);

$ll = [];
$p = ipa_proveedor([K1, K2], [ipa_err(401, 'authentication_error', 'llave invalida'), ipa_ok()], $ll);
[$r, $log] = ipa_correr(static fn (): array => $p->leer($pedido, 30));
wa_chk('la primera llave da 401 y responde la segunda: llave 2 y UN intento fallido con su terminacion',
    ($r['ok'] ?? null) === true && $r['llave'] === 2 && count($r['intentos']) === 1 && str_contains((string) $r['intentos'][0]['termina_en'], '1111')
    && !str_contains((string) $r['intentos'][0]['termina_en'], K1)
    && $r['intentos'][0]['status'] === 401 && $r['intentos'][0]['tipo'] === 'authentication_error', $r);
wa_chk('la cabecera beta llega en cada intento', count($ll) === 2 && $ll[0]['extra'] === $ll[1]['extra'] && $ll[1]['extra'] === ['anthropic-beta: server-side-fallback-2026-07-01']);

$ll = [];
$p = ipa_proveedor([K1, K2], [ipa_err(500), ipa_err(429, 'rate_limit_error')], $ll);
[$r, $log] = ipa_correr(static fn (): array => $p->leer($pedido, 30));
wa_chk('todas las llaves fallan: ok false, FALLARON_TODAS, el status del ultimo intento y los dos intentos',
    ($r['ok'] ?? null) === false && $r['codigo'] === 'FALLARON_TODAS' && $r['status'] === 429 && count($r['intentos']) === 2 && is_string($r['error']) && $r['error'] !== '', $r);
wa_chk('el fallo trae solo ok, codigo, status, error e intentos', array_keys($r) === ['ok', 'codigo', 'status', 'error', 'intentos'], array_keys($r));

$ll = [];
$p = ipa_proveedor([], [ipa_ok()], $ll);
[$r, $log] = ipa_correr(static fn (): array => $p->leer($pedido, 30));
wa_chk('sin llaves: SIN_LLAVES y no se llama a nadie', ($r['ok'] ?? null) === false && $r['codigo'] === 'SIN_LLAVES' && count($ll) === 0, $r);

$ll = [];
$p = ipa_proveedor([K1], [ipa_ok()], $ll, $haiku);
ipa_correr(static fn (): array => $p->leer($pedido, 30));
wa_chk('con Haiku no se manda la cabecera beta ni el campo fallbacks', $ll[0]['extra'] === [] && !array_key_exists('fallbacks', json_decode($ll[0]['json'], true)), $ll[0]['extra']);

$ll = [];
$p = ipa_proveedor([K1], [['status' => 200, 'body' => json_encode(['otra' => 'cosa']), 'error' => '']], $ll);
[$r, $log] = ipa_correr(static fn (): array => $p->leer($pedido, 30));
wa_chk('un 200 con un JSON sin contenido es una respuesta: ok, sin texto y sin tokens (la cadena la descarta)',
    ($r['ok'] ?? null) === true && $r['texto'] === null && $r['termino'] === 'normal' && $r['entrada'] === 0 && $r['salida'] === 0, $r);

echo "\nleer(): ninguna llave entera sale de aqui\n";
$ll = [];
$p = ipa_proveedor([K1, K2], [ipa_err(401, 'authentication_error', 'la llave ' . K1 . ' no existe'), ipa_err(401, 'authentication_error', 'tampoco ' . K2)], $ll);
[$r, $log] = ipa_correr(static fn (): array => $p->leer($pedido, 30));
$todo = json_encode($r) . $log;
wa_chk('Anthropic repite las llaves en sus mensajes: ni el resultado ni el log las llevan enteras', !str_contains($todo, K1) && !str_contains($todo, K2), $todo);
wa_chk('...y el log si nombra la terminacion de cada llave', str_contains($log, '1111') && str_contains($log, '2222') && str_contains($log, '[anthropic]'), $log);
wa_chk('ni el archivo ni el texto del modelo salen en el log', !str_contains($log, $b64) && !str_contains($log, TEXTO_MODELO));

wa_fin();
