<?php
/**
 * test_ia_proveedor_compatible.php — El adaptador «compatible con OpenAI» (src/Utils/Ia/IaProveedorCompatible.php): traduce el
 * pedido neutro de la lectura de facturas al cuerpo de POST .../chat/completions y la respuesta de ese formato al resultado
 * neutro. Sin red ni base de datos: IaClienteLlaves es el de verdad, con un transporte falso.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «El adaptador compatible»): sirve a OpenAI y a cualquier proveedor
 * que hable el mismo formato (Groq, NVIDIA con su propia direccion...). Lo que se le manda a OpenAI sale de su documentacion
 * de Chat Completions leida el 2026-12-13 (el libro de la ejecucion guarda los rulings): rol developer, max_completion_tokens,
 * store false y reasoning_effort solo en los modelos que lo documentan; los demas hablan el dialecto comun (system, max_tokens).
 *
 * Lo que fija:
 *   - nombre, modelo, PDF y llaves del adaptador.
 *   - cuerpo(): el cuerpo completo, byte a byte, en tres casos (openai con imagen, groq con imagen, openai con PDF); stream
 *     false siempre; nunca temperature/top_p/top_k/n; el tope en max_completion_tokens (openai) o max_tokens (los demas);
 *     store false solo en openai; reasoning_effort solo en openai y solo en los cuatro modelos documentados, con el minimo
 *     de cada uno; la imagen como image_url con data URL, el PDF como parte file; el archivo una sola vez.
 *   - cabeceras(): Authorization Bearer, y la llave en ningun otro lado.
 *   - resultadoDe(): el texto, como termino (normal, cortado, rechazado), los tokens, y todo lo raro (sin choices, content
 *     null, vacio, en partes, refusal).
 *   - leer(): las llaves por orden, el paso a la siguiente, un 202 o un cuerpo sin JSON son fallo, y ninguna llave entera
 *     llega al resultado ni al log.
 *
 * Uso:
 *   php tools/test_ia_proveedor_compatible.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFactura.php';
require_once __DIR__ . '/../src/Utils/Ia/IaClienteLlaves.php';
require_once __DIR__ . '/../src/Utils/Ia/IaProveedorCompatible.php';

const RNC_EMPRESA = '130000001';
// Llaves de mentira, que no se parecen a una real: el repositorio es publico.
const K1 = 'clave-falsa-uno-AAAA1111';
const K2 = 'clave-falsa-dos-BBBB2222';
const TEXTO_MODELO = '{"es_comprobante_fiscal":true}';
const FLAGS_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

/** Todo lo que produjo la suite (resultados y logs): al final no puede haber una llave en ninguno. */
$SALIDAS = [];

/** Respuesta 200 de una conversacion con ese texto del modelo. */
function ipc_ok(string $texto = TEXTO_MODELO, string $acabo = 'stop', int $entrada = 1200, int $salida = 340): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'chatcmpl-1', 'object' => 'chat.completion', 'model' => 'gpt-6-luna',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $texto, 'refusal' => null], 'finish_reason' => $acabo]],
        'usage' => ['prompt_tokens' => $entrada, 'completion_tokens' => $salida, 'total_tokens' => $entrada + $salida],
    ]), 'error' => ''];
}

/** Respuesta de error de la API, con la forma de OpenAI. */
function ipc_err(int $status, string $tipo = 'server_error', ?string $codigo = null, string $mensaje = 'algo fallo'): array
{
    return ['status' => $status, 'body' => json_encode([
        'error' => ['message' => $mensaje, 'type' => $tipo, 'param' => null, 'code' => $codigo],
    ]), 'error' => ''];
}

/** Transporte falso: una respuesta del guion por llamada; anota cada llamada en $llamadas. */
function ipc_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

/** El adaptador sobre un IaClienteLlaves de verdad con ese guion. */
function ipc_proveedor(string $nombre, array $claves, array $guion, array &$llamadas, string $modelo = 'gpt-6-luna', bool $pdf = false, ?callable $reloj = null): IaProveedorCompatible
{
    return new IaProveedorCompatible($nombre, new IaClienteLlaves($nombre, $claves, ipc_transporte($guion, $llamadas), $reloj), $modelo, $pdf);
}

/** Corre $fn con error_log() a un archivo: [resultado, texto del log]. Una excepcion cuenta como fallo de la prueba. */
function ipc_correr(callable $fn): array
{
    global $SALIDAS;
    [$resultado, $excepcion, $log] = wa_con_log($fn);
    if ($excepcion !== null) {
        wa_chk('no lanza excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
    }
    $SALIDAS[] = json_encode($resultado, FLAGS_JSON) . "\n" . $log;
    return [$resultado, $log];
}

/** El cuerpo de una respuesta de la API con esa «choice» y ese usage. */
function ipc_resp(array $choice, $usage = ['prompt_tokens' => 10, 'completion_tokens' => 5]): array
{
    return ['choices' => [$choice]] + ($usage === null ? [] : ['usage' => $usage]);
}

$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 40);
$pdf = "%PDF-1.4\n" . str_repeat('x', 40);
$pedido = LecturaFactura::pedidoNeutro('image/jpeg', $jpeg, RNC_EMPRESA);
$pedidoPdf = LecturaFactura::pedidoNeutro('application/pdf', $pdf, RNC_EMPRESA);

echo "\nEl adaptador: quien es\n";
$ll = [];
$p = ipc_proveedor('openai', [K1], [], $ll, 'gpt-6-luna', false);
wa_chk('es un IaProveedor y se llama como la especificacion', $p instanceof IaProveedor && $p->nombre() === 'openai');
wa_chk('otro nombre: el que se le dio', ipc_proveedor('groq', [K1], [], $ll)->nombre() === 'groq');
wa_chk('el modelo es el que se le dio', $p->modelo() === 'gpt-6-luna' && ipc_proveedor('groq', [K1], [], $ll, 'llama-4-vision')->modelo() === 'llama-4-vision');
wa_chk('leePdf sigue a la especificacion: false por defecto de la prueba, true si se le dice', $p->leePdf() === false && ipc_proveedor('openai', [K1], [], $ll, 'gpt-6-luna', true)->leePdf() === true);
wa_chk('tieneLlaves sigue al cliente: con llaves si, sin llaves no', $p->tieneLlaves() === true && ipc_proveedor('openai', [], [], $ll)->tieneLlaves() === false && ipc_proveedor('openai', ['', '  '], [], $ll)->tieneLlaves() === false);

echo "\ncuerpo(): el cuerpo de POST .../chat/completions, byte a byte\n";
$b64 = base64_encode($jpeg);
$esperadoOpenai = [
    'model' => 'gpt-6-luna',
    'messages' => [
        ['role' => 'developer', 'content' => $pedido['instrucciones']],
        ['role' => 'user', 'content' => [
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . $b64]],
            ['type' => 'text', 'text' => 'Lee este comprobante y devuelve los datos.'],
        ]],
    ],
    'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'lectura_factura', 'schema' => $pedido['esquema'], 'strict' => true]],
    'max_completion_tokens' => 8000,
    'stream' => false,
    'store' => false,
    'reasoning_effort' => 'none',
];
$cuerpo = IaProveedorCompatible::cuerpo('openai', 'gpt-6-luna', $pedido);
wa_chk('openai + gpt-6-luna + JPEG: el cuerpo es exactamente el esperado, con el orden de las claves',
    json_encode($cuerpo, FLAGS_JSON) === json_encode($esperadoOpenai, FLAGS_JSON), array_keys($cuerpo));

$esperadoGroq = [
    'model' => 'llama-4-vision',
    'messages' => [
        ['role' => 'system', 'content' => $pedido['instrucciones']],
        ['role' => 'user', 'content' => [
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . $b64]],
            ['type' => 'text', 'text' => 'Lee este comprobante y devuelve los datos.'],
        ]],
    ],
    'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'lectura_factura', 'schema' => $pedido['esquema'], 'strict' => true]],
    'max_tokens' => 8000,
    'stream' => false,
];
$cuerpoGroq = IaProveedorCompatible::cuerpo('groq', 'llama-4-vision', $pedido);
wa_chk('groq: rol system, max_tokens, sin store ni reasoning_effort, y por lo demas lo mismo',
    json_encode($cuerpoGroq, FLAGS_JSON) === json_encode($esperadoGroq, FLAGS_JSON), array_keys($cuerpoGroq));

$b64Pdf = base64_encode($pdf);
$esperadoPdf = [
    'model' => 'gpt-6.2-sol',
    'messages' => [
        ['role' => 'developer', 'content' => $pedidoPdf['instrucciones']],
        ['role' => 'user', 'content' => [
            ['type' => 'file', 'file' => ['file_data' => 'data:application/pdf;base64,' . $b64Pdf, 'filename' => 'comprobante.pdf']],
            ['type' => 'text', 'text' => 'Lee este comprobante y devuelve los datos.'],
        ]],
    ],
    'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'lectura_factura', 'schema' => $pedidoPdf['esquema'], 'strict' => true]],
    'max_completion_tokens' => 8000,
    'stream' => false,
    'store' => false,
    'reasoning_effort' => 'low',
];
$cuerpoPdf = IaProveedorCompatible::cuerpo('openai', 'gpt-6.2-sol', $pedidoPdf);
wa_chk('openai + gpt-6.2-sol + PDF: la parte es file con data URL y nombre, no image_url, y el esfuerzo minimo de ese modelo es low',
    json_encode($cuerpoPdf, FLAGS_JSON) === json_encode($esperadoPdf, FLAGS_JSON), $cuerpoPdf['messages'][1]['content'][0] ?? null);

echo "\ncuerpo(): las reglas, una por una\n";
$casos = ['openai/gpt-6-luna' => $cuerpo, 'groq/llama' => $cuerpoGroq, 'openai/sol/pdf' => $cuerpoPdf];
foreach ($casos as $nombreCaso => $c) {
    wa_chk("$nombreCaso: stream es false (exactamente false, presente)", array_key_exists('stream', $c) && $c['stream'] === false);
    $nombresClave = array_keys($c);
    wa_chk("$nombreCaso: solo las claves permitidas (ni temperature, top_p, top_k, ni n, ni herramientas)", array_diff($nombresClave, ['model', 'messages', 'response_format', 'max_completion_tokens', 'max_tokens', 'stream', 'store', 'reasoning_effort']) === [], $nombresClave);
}
wa_chk('el tope de openai va en max_completion_tokens y no en max_tokens; el de groq al reves',
    ($cuerpo['max_completion_tokens'] ?? null) === 8000 && !array_key_exists('max_tokens', $cuerpo)
    && ($cuerpoGroq['max_tokens'] ?? null) === 8000 && !array_key_exists('max_completion_tokens', $cuerpoGroq));
wa_chk('store false solo en openai', ($cuerpo['store'] ?? null) === false && !array_key_exists('store', $cuerpoGroq));
foreach (['nvidia', 'openrouter', 'otro_nombre'] as $otro) {
    $c = IaProveedorCompatible::cuerpo($otro, 'un-modelo', $pedido);
    wa_chk("$otro: max_tokens, sin max_completion_tokens, sin store, rol system", ($c['max_tokens'] ?? null) === 8000 && !array_key_exists('max_completion_tokens', $c) && !array_key_exists('store', $c) && $c['messages'][0]['role'] === 'system');
}
wa_chk('el tope sigue al pedido: un maxTokens distinto pasa (en la clave que toca) y sin maxTokens es el de siempre',
    IaProveedorCompatible::cuerpo('openai', 'gpt-6-luna', ['maxTokens' => 1234] + $pedido)['max_completion_tokens'] === 1234
    && IaProveedorCompatible::cuerpo('groq', 'm', ['maxTokens' => 1234] + $pedido)['max_tokens'] === 1234
    && IaProveedorCompatible::cuerpo('groq', 'm', array_diff_key($pedido, ['maxTokens' => 1]))['max_tokens'] === LecturaFactura::MAX_TOKENS);

echo "\ncuerpo(): el esfuerzo de razonamiento, solo donde la documentacion lo dice\n";
foreach (['gpt-6-luna' => 'none', 'gpt-6.1-terra' => 'none', 'gpt-6.2-sol' => 'low', 'gpt-6.3-astra' => 'low'] as $modeloDoc => $nivel) {
    $c = IaProveedorCompatible::cuerpo('openai', $modeloDoc, $pedido);
    wa_chk("openai + $modeloDoc: reasoning_effort $nivel, y el model es ese", ($c['reasoning_effort'] ?? null) === $nivel && $c['model'] === $modeloDoc, $c['reasoning_effort'] ?? null);
}
foreach (['gpt-4.1', 'gpt-6-luna-2026-11-01', 'GPT-6-LUNA', 'gpt-6.2', 'o3', 'un-modelo'] as $otroModelo) {
    $c = IaProveedorCompatible::cuerpo('openai', $otroModelo, $pedido);
    wa_chk("openai + $otroModelo (no documentado): sin reasoning_effort", !array_key_exists('reasoning_effort', $c), $c['reasoning_effort'] ?? null);
}
foreach (['groq', 'nvidia', 'openrouter'] as $otroProveedor) {
    wa_chk("$otroProveedor con un modelo que openai documenta: sin reasoning_effort (es cosa de openai)", !array_key_exists('reasoning_effort', IaProveedorCompatible::cuerpo($otroProveedor, 'gpt-6-luna', $pedido)));
}
$todos = [];
foreach (['gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol', 'gpt-6.3-astra'] as $m) {
    $todos[] = IaProveedorCompatible::cuerpo('openai', $m, $pedido)['reasoning_effort'];
}
wa_chk('ningun modelo recibe «minimal»: no figura en la lista de ninguno de los cuatro', !in_array('minimal', $todos, true), $todos);

echo "\ncuerpo(): el archivo y las instrucciones\n";
$jsonCuerpo = (string) json_encode($cuerpo, FLAGS_JSON);
wa_chk('la imagen en base64 aparece UNA sola vez en todo el cuerpo (ni en las instrucciones ni en el texto)', substr_count($jsonCuerpo, $b64) === 1);
wa_chk('...y el PDF tambien', substr_count((string) json_encode($cuerpoPdf, FLAGS_JSON), $b64Pdf) === 1);
wa_chk('una imagen nunca lleva la parte file, y un PDF nunca la parte image_url',
    !str_contains($jsonCuerpo, '"type":"file"') && !str_contains((string) json_encode($cuerpoPdf, FLAGS_JSON), 'image_url'));
foreach (['image/png', 'image/webp'] as $mime) {
    $c = IaProveedorCompatible::cuerpo('openai', 'gpt-6-luna', LecturaFactura::pedidoNeutro($mime, $jpeg, RNC_EMPRESA));
    wa_chk("$mime va como image_url con su propio tipo en la data URL", ($c['messages'][1]['content'][0]['image_url']['url'] ?? null) === "data:$mime;base64,$b64");
}
wa_chk('la imagen no lleva detail (queda el automatico)', !array_key_exists('detail', $cuerpo['messages'][1]['content'][0]['image_url']));
wa_chk('solo dos mensajes: las instrucciones y el del usuario, que lleva el archivo y la frase corta',
    count($cuerpo['messages']) === 2 && $cuerpo['messages'][1]['role'] === 'user' && count($cuerpo['messages'][1]['content']) === 2);
wa_chk('las instrucciones son las del pedido, con el RNC de la empresa, y solo van en el primer mensaje',
    $cuerpo['messages'][0]['content'] === $pedido['instrucciones'] && str_contains($cuerpo['messages'][0]['content'], RNC_EMPRESA)
    && substr_count($jsonCuerpo, 'El RNC del comprador') === 1);
$formato = $cuerpo['response_format'];
wa_chk('salida estructurada: json_schema estricto con el esquema del pedido',
    $formato['type'] === 'json_schema' && $formato['json_schema']['strict'] === true && $formato['json_schema']['schema'] === $pedido['esquema']);
wa_chk('el nombre del esquema cumple lo que OpenAI pide: letras, numeros, guion y guion bajo, hasta 64', preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $formato['json_schema']['name']) === 1, $formato['json_schema']['name']);

echo "\ncabeceras(): la llave va en Authorization y en ningun otro lado\n";
$cab = IaProveedorCompatible::cabeceras('k-prueba-123');
wa_chk('Content-Type, Authorization Bearer y Expect vacio, en ese orden', $cab === ['Content-Type: application/json', 'Authorization: Bearer k-prueba-123', 'Expect:'], $cab);
wa_chk('la llave aparece en una sola cabecera', count(array_filter($cab, static fn (string $h): bool => str_contains($h, 'k-prueba-123'))) === 1);
wa_chk('no es la cabecera de Anthropic (x-api-key) ni lleva la version de su API', !str_contains(implode("\n", $cab), 'x-api-key') && !str_contains(strtolower(implode("\n", $cab)), 'anthropic'));

echo "\nresultadoDe(): lo que contesto el proveedor, sin su formato\n";
$r = IaProveedorCompatible::resultadoDe(ipc_resp(['message' => ['role' => 'assistant', 'content' => TEXTO_MODELO], 'finish_reason' => 'stop'], ['prompt_tokens' => 1200, 'completion_tokens' => 340]));
wa_chk('una respuesta normal: el texto, termino normal y los tokens', $r === ['texto' => TEXTO_MODELO, 'termino' => 'normal', 'entrada' => 1200, 'salida' => 340], $r);
$tabla = [
    ['finish_reason length = cortado (el texto queda tal cual)', ['message' => ['content' => '{"a":'], 'finish_reason' => 'length'], 'cortado', '{"a":'],
    ['finish_reason content_filter = rechazado', ['message' => ['content' => null], 'finish_reason' => 'content_filter'], 'rechazado', null],
    ['message.refusal con texto = rechazado, aunque finish_reason sea stop', ['message' => ['content' => null, 'refusal' => 'No puedo ayudar con eso.'], 'finish_reason' => 'stop'], 'rechazado', null],
    ['refusal vacio o null con texto del modelo = normal', ['message' => ['content' => TEXTO_MODELO, 'refusal' => ''], 'finish_reason' => 'stop'], 'normal', TEXTO_MODELO],
    ['refusal solo espacios no cuenta', ['message' => ['content' => TEXTO_MODELO, 'refusal' => '   '], 'finish_reason' => 'stop'], 'normal', TEXTO_MODELO],
    ['finish_reason tool_calls (sin texto) = normal con texto null', ['message' => ['content' => null], 'finish_reason' => 'tool_calls'], 'normal', null],
    ['finish_reason desconocido = normal', ['message' => ['content' => TEXTO_MODELO], 'finish_reason' => 'algo_nuevo'], 'normal', TEXTO_MODELO],
    ['sin finish_reason = normal', ['message' => ['content' => TEXTO_MODELO]], 'normal', TEXTO_MODELO],
    ['content null = texto null', ['message' => ['content' => null], 'finish_reason' => 'stop'], 'normal', null],
    ['content vacio = texto null', ['message' => ['content' => ''], 'finish_reason' => 'stop'], 'normal', null],
    ['content solo espacios = texto null', ['message' => ['content' => " \n\t "], 'finish_reason' => 'stop'], 'normal', null],
    ['sin message = texto null', ['finish_reason' => 'stop'], 'normal', null],
    ['message que no es un objeto = texto null', ['message' => 'hola', 'finish_reason' => 'stop'], 'normal', null],
    ['content en partes: el texto de las partes text, en orden', ['message' => ['content' => [['type' => 'text', 'text' => 'AB'], ['type' => 'image_url', 'image_url' => ['url' => 'x']], ['type' => 'text', 'text' => 'CD']]], 'finish_reason' => 'stop'], 'normal', 'ABCD'],
    ['content en partes: una parte que no es de tipo text (un razonamiento con campo text) no se mezcla con el JSON', ['message' => ['content' => [['type' => 'reasoning', 'text' => 'pienso...'], ['type' => 'text', 'text' => TEXTO_MODELO]]], 'finish_reason' => 'stop'], 'normal', TEXTO_MODELO],
    ['content en partes sin ninguna de texto = texto null', ['message' => ['content' => [['type' => 'image_url'], ['type' => 'text']]], 'finish_reason' => 'stop'], 'normal', null],
    ['content en partes vacio = texto null', ['message' => ['content' => []], 'finish_reason' => 'stop'], 'normal', null],
    ['content que es un numero = texto null', ['message' => ['content' => 42], 'finish_reason' => 'stop'], 'normal', null],
    ['content que es un booleano = texto null', ['message' => ['content' => true], 'finish_reason' => 'stop'], 'normal', null],
];
foreach ($tabla as [$desc, $choice, $terminoEsperado, $textoEsperado]) {
    $r = IaProveedorCompatible::resultadoDe(ipc_resp($choice));
    wa_chk($desc, $r['termino'] === $terminoEsperado && $r['texto'] === $textoEsperado, $r);
}
$sinTexto = ['texto' => null, 'termino' => 'normal', 'entrada' => 0, 'salida' => 0];
wa_chk('choices vacio = sin texto, sin lanzar', IaProveedorCompatible::resultadoDe(['choices' => []]) === $sinTexto);
wa_chk('sin choices = sin texto', IaProveedorCompatible::resultadoDe(['id' => 'x', 'usage' => ['prompt_tokens' => 0]]) === $sinTexto);
wa_chk('una respuesta vacia = sin texto', IaProveedorCompatible::resultadoDe([]) === $sinTexto);
wa_chk('choices que no es lista de objetos = sin texto', IaProveedorCompatible::resultadoDe(['choices' => 'hola']) === $sinTexto && IaProveedorCompatible::resultadoDe(['choices' => ['hola']]) === $sinTexto);
wa_chk('una respuesta de error de 200 ({"error":...}) tampoco trae texto', IaProveedorCompatible::resultadoDe(['error' => ['message' => 'upstream', 'type' => 'server_error']]) === $sinTexto);
$dos = IaProveedorCompatible::resultadoDe(['choices' => [['message' => ['content' => 'primero'], 'finish_reason' => 'stop'], ['message' => ['content' => 'segundo'], 'finish_reason' => 'stop']]]);
wa_chk('con mas de una choice solo cuenta la primera', $dos['texto'] === 'primero', $dos);
wa_chk('sin choices los tokens de usage se leen igual (ya se pagaron)', IaProveedorCompatible::resultadoDe(['choices' => [], 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]])['entrada'] === 7);

$usos = [
    ['faltan los dos', null, 0, 0],
    ['usage vacio', [], 0, 0],
    ['usage que no es objeto', 'mucho', 0, 0],
    ['textos que no son numeros', ['prompt_tokens' => 'muchos', 'completion_tokens' => 'pocos'], 0, 0],
    ['negativos', ['prompt_tokens' => -5, 'completion_tokens' => -1], 0, 0],
    ['cero', ['prompt_tokens' => 0, 'completion_tokens' => 0], 0, 0],
    ['numeros en texto', ['prompt_tokens' => '55', 'completion_tokens' => '6'], 55, 6],
    ['decimales', ['prompt_tokens' => 12.9, 'completion_tokens' => 3.2], 12, 3],
    ['nulos', ['prompt_tokens' => null, 'completion_tokens' => null], 0, 0],
    ['solo la entrada', ['prompt_tokens' => 99], 99, 0],
    ['la salida ya incluye el razonamiento: es completion_tokens, sin sumar nada', ['prompt_tokens' => 100, 'completion_tokens' => 340, 'completion_tokens_details' => ['reasoning_tokens' => 200], 'total_tokens' => 440], 100, 340],
    ['otros nombres de tokens (los de Anthropic) no valen', ['input_tokens' => 5, 'output_tokens' => 6], 0, 0],
];
foreach ($usos as [$desc, $usage, $entradaEsperada, $salidaEsperada]) {
    $r = IaProveedorCompatible::resultadoDe(ipc_resp(['message' => ['content' => 'x'], 'finish_reason' => 'stop'], $usage));
    wa_chk("tokens: $desc", $r['entrada'] === $entradaEsperada && $r['salida'] === $salidaEsperada, $r);
}

echo "\nleer(): con un IaClienteLlaves de verdad y un transporte falso\n";
$ll = [];
$p = ipc_proveedor('openai', [K1, K2], [ipc_ok()], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una llave que contesta: ok, con el texto, el termino, los tokens y la llave 1',
    ($r['ok'] ?? null) === true && $r['texto'] === TEXTO_MODELO && $r['termino'] === 'normal' && $r['entrada'] === 1200 && $r['salida'] === 340 && $r['llave'] === 1 && $r['status'] === 200 && $r['intentos'] === [], $r);
wa_chk('la llave que se uso es la primera y se llamo una sola vez', count($ll) === 1 && $ll[0]['clave'] === K1);
wa_chk('el cuerpo que llego al transporte es exactamente el de cuerpo()', json_decode($ll[0]['json'] ?? 'null', true) === IaProveedorCompatible::cuerpo('openai', 'gpt-6-luna', $pedido), $ll[0]['json'] ?? null);
wa_chk('el resultado trae solo las claves del contrato neutro', array_keys($r) === ['ok', 'status', 'texto', 'termino', 'entrada', 'salida', 'llave', 'intentos'], array_keys($r));

$ll = [];
$p = ipc_proveedor('openai', [K1, K2], [ipc_err(401, 'invalid_request_error', 'invalid_api_key', 'Incorrect API key provided'), ipc_ok()], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 401 con la primera y 200 con la segunda: ok con llave 2 y el intento fallido anotado',
    ($r['ok'] ?? null) === true && $r['llave'] === 2 && count($r['intentos']) === 1 && $r['intentos'][0]['status'] === 401 && $r['intentos'][0]['tipo'] === 'invalid_request_error' && count($ll) === 2 && $ll[1]['clave'] === K2, $r);

$ll = [];
$p = ipc_proveedor('openai', [K1, K2], [ipc_err(429, 'insufficient_quota', 'credit_balance_exhausted', 'You exceeded your current quota'), ipc_err(429, 'insufficient_quota', 'credit_balance_exhausted', 'You exceeded your current quota')], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('sin saldo en todas las llaves: FALLARON_TODAS con el status del ultimo y cada intento con su tipo',
    ($r['ok'] ?? null) === false && $r['codigo'] === 'FALLARON_TODAS' && $r['status'] === 429 && count($r['intentos']) === 2
    && $r['intentos'][0]['tipo'] === 'insufficient_quota' && $r['intentos'][1]['tipo'] === 'insufficient_quota', $r);
wa_chk('el fallo trae solo las claves del contrato neutro y el error nombra al proveedor',
    array_keys($r) === ['ok', 'codigo', 'status', 'error', 'intentos'] && str_contains($r['error'], 'openai') && str_contains($r['error'], 'HTTP 429'), $r);

$ll = [];
$p = ipc_proveedor('openai', [K1], [['status' => 202, 'body' => '{"id":"cola-1"}', 'error' => '']], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 202 sin resultado es un intento fallido, no una lectura', ($r['ok'] ?? null) === false && $r['codigo'] === 'FALLARON_TODAS' && $r['intentos'][0]['tipo'] === 'sin_resultado' && $r['intentos'][0]['status'] === 202, $r);

$ll = [];
$p = ipc_proveedor('openai', [K1], [['status' => 200, 'body' => '<html>Bad gateway</html>', 'error' => '']], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 200 sin JSON es un intento fallido (respuesta_invalida)', ($r['ok'] ?? null) === false && $r['intentos'][0]['tipo'] === 'respuesta_invalida', $r);

$ll = [];
$p = ipc_proveedor('openai', [K1], [ipc_err(401, 'invalid_request_error', 'invalid_api_key', 'Incorrect API key provided: ' . K1 . '. Find your key at https://platform.openai.com')], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('si el proveedor repite la llave en su error, sale tapada: ni en el resultado ni en el log',
    ($r['ok'] ?? null) === false && !str_contains(json_encode($r, FLAGS_JSON), K1) && !str_contains($log, K1) && str_contains((string) $r['intentos'][0]['mensaje'], '***'), [$r, $log]);

$ll = [];
$p = ipc_proveedor('openai', [K1], [['status' => 200, 'body' => json_encode(['error' => ['message' => 'upstream fail', 'type' => 'server_error']]), 'error' => '']], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 200 con {"error":...} y sin choices: ok con texto null (la cadena lo trata como respuesta inutilizable)',
    ($r['ok'] ?? null) === true && $r['texto'] === null && $r['termino'] === 'normal' && $r['entrada'] === 0 && $r['salida'] === 0 && $r['llave'] === 1, $r);

$ll = [];
$p = ipc_proveedor('openai', [K1], [['status' => 200, 'body' => json_encode(ipc_resp(['message' => ['content' => null, 'refusal' => 'No puedo.'], 'finish_reason' => 'stop'])), 'error' => '']], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una negativa del modelo llega como termino rechazado y sin texto', ($r['ok'] ?? null) === true && $r['termino'] === 'rechazado' && $r['texto'] === null, $r);

$ll = [];
$p = ipc_proveedor('openai', [K1], [ipc_ok('{"a":', 'length')], $ll);
[$r, $log] = ipc_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una respuesta cortada por el tope llega como termino cortado', ($r['ok'] ?? null) === true && $r['termino'] === 'cortado', $r);

$ll = [];
$p = ipc_proveedor('groq', [K1], [ipc_ok()], $ll, 'llama-4-vision');
ipc_correr(static fn (): array => $p->leer($pedido, 20));
$enviado = json_decode($ll[0]['json'] ?? 'null', true);
wa_chk('el nombre decide lo que se manda: groq lleva max_tokens y rol system', ($enviado['max_tokens'] ?? null) === 8000 && ($enviado['messages'][0]['role'] ?? null) === 'system' && !array_key_exists('store', $enviado), $enviado);

$ll = [];
$p = ipc_proveedor('openai', [K1], [ipc_ok()], $ll, 'gpt-6-luna', false, static fn (): float => 100.0);
ipc_correr(static fn (): array => $p->leer($pedido, 17));
wa_chk('el tiempo recibido es el que se le da al transporte', ($ll[0]['timeout'] ?? null) === 17, $ll[0]['timeout'] ?? null);

$ll = [];
$p = ipc_proveedor('openai', [K1], [ipc_ok()], $ll, 'gpt-6.1-terra', true);
ipc_correr(static fn (): array => $p->leer($pedidoPdf, 20));
$enviado = json_decode($ll[0]['json'] ?? 'null', true);
wa_chk('un PDF se manda como parte file, con la llave y el modelo del adaptador', ($enviado['messages'][1]['content'][0]['type'] ?? null) === 'file' && ($enviado['model'] ?? null) === 'gpt-6.1-terra' && $ll[0]['clave'] === K1, $enviado['messages'][1]['content'][0]['type'] ?? null);

echo "\nNinguna llave llega al resultado ni al log\n";
$conLlave = array_values(array_filter($SALIDAS, static fn (string $s): bool => str_contains($s, 'clave-falsa')));
wa_chk('en los ' . count($SALIDAS) . ' resultados y logs que produjo esta suite no aparece ninguna llave', $SALIDAS !== [] && $conLlave === [], array_map(static fn (string $s): string => substr($s, 0, 200), $conLlave));

wa_fin();
