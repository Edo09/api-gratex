<?php
/**
 * test_ia_proveedor_gemini.php — El adaptador de Gemini (src/Utils/Ia/IaProveedorGemini.php): traduce el pedido neutro de la
 * lectura de facturas al cuerpo de POST .../models/{modelo}:generateContent y la respuesta de Google al resultado neutro. Sin red
 * ni base de datos: IaClienteLlaves es el de verdad, con un transporte falso.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «Gemini», T13): Gemini lleva adaptador propio (su punto compatible con
 * OpenAI esta en beta y no documenta ni el PDF ni el esquema). Lo que se le manda sale de la referencia de generateContent leida
 * ese dia (el libro de la ejecucion guarda los rulings: lo confirmado y lo que no): campos en camelCase, el JSON con esquema en
 * generationConfig.responseFormat.text, store false arriba de todo y el pensamiento al minimo de cada modelo documentado.
 *
 * Lo que fija:
 *   - nombre, modelo, PDF y llaves del adaptador.
 *   - url(): la direccion del modelo, con el modelo codificado y sin llave; cabeceras(): la llave solo en x-goog-api-key.
 *   - esquema(): ningun anyOf de nulo en lo que va a Google (el nulo es type [X, 'null'], con su description), todo lo demas
 *     intacto y el original sin tocar.
 *   - cuerpo(): el cuerpo completo, byte a byte, en tres casos (JPEG con gemini-3.5-flash-lite, PDF con gemini-4-hydrogen, PNG con
 *     un modelo que no se conoce); nunca temperature, topP ni topK; store false; el tope en maxOutputTokens; el pensamiento
 *     minimo solo en los modelos documentados y escrito como lo escribe Google; el archivo una sola vez.
 *   - resultadoDe(): el texto (el primero que no sea de pensamiento), el termino (normal, cortado, rechazado), los tokens (lo que
 *     piensa cuenta como salida) y todo lo raro (sin candidatos, bloqueos, partes ajenas, numeros que no lo son).
 *   - leer(): las llaves por orden, una llave invalida (400) pasa a la siguiente, 403/429/503/504 fallan, y ninguna llave entera
 *     llega al resultado ni al log.
 *
 * Uso:
 *   php tools/test_ia_proveedor_gemini.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFactura.php';
require_once __DIR__ . '/../src/Utils/Ia/IaClienteLlaves.php';
require_once __DIR__ . '/../src/Utils/Ia/IaProveedorGemini.php';

const RNC_EMPRESA = '130000001';
// Llaves de mentira, que no se parecen a una real: el repositorio es publico.
const K1 = 'clave-falsa-uno-AAAA1111';
const K2 = 'clave-falsa-dos-BBBB2222';
const TEXTO_MODELO = '{"es_comprobante_fiscal":true}';
const MODELO = 'gemini-3.5-flash-lite';
const FLAGS_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

/** Todo lo que produjo la suite (resultados y logs): al final no puede haber una llave en ninguno. */
$SALIDAS = [];

/** Respuesta 200 de generateContent con ese texto del modelo. $piensa > 0 agrega thoughtsTokenCount. */
function ipg_ok(string $texto = TEXTO_MODELO, string $acabo = 'STOP', int $entrada = 1200, int $salida = 340, int $piensa = 0): array
{
    $uso = ['promptTokenCount' => $entrada, 'candidatesTokenCount' => $salida, 'totalTokenCount' => $entrada + $salida + $piensa];
    if ($piensa > 0) {
        $uso['thoughtsTokenCount'] = $piensa;
    }
    return ['status' => 200, 'body' => json_encode([
        'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $texto]]], 'finishReason' => $acabo, 'index' => 0]],
        'usageMetadata' => $uso, 'modelVersion' => MODELO, 'responseId' => 'resp-1',
    ]), 'error' => ''];
}

/** Respuesta de error de la API, con la forma de Google: {"error": {"code", "message", "status", "details"}}. */
function ipg_err(int $status, string $estado, string $mensaje, ?string $razon = null): array
{
    $error = ['code' => $status, 'message' => $mensaje, 'status' => $estado];
    if ($razon !== null) {
        $error['details'] = [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $razon, 'domain' => 'googleapis.com']];
    }
    return ['status' => $status, 'body' => json_encode(['error' => $error]), 'error' => ''];
}

/** Transporte falso: una respuesta del guion por llamada; anota cada llamada en $llamadas. */
function ipg_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

/** El adaptador sobre un IaClienteLlaves de verdad con ese guion. */
function ipg_proveedor(array $claves, array $guion, array &$llamadas, string $modelo = MODELO, bool $pdf = true, ?callable $reloj = null): IaProveedorGemini
{
    return new IaProveedorGemini(new IaClienteLlaves('gemini', $claves, ipg_transporte($guion, $llamadas), $reloj), $modelo, $pdf);
}

/** Corre $fn con error_log() a un archivo: [resultado, texto del log]. Una excepcion cuenta como fallo de la prueba. */
function ipg_correr(callable $fn): array
{
    global $SALIDAS;
    [$resultado, $excepcion, $log] = wa_con_log($fn);
    if ($excepcion !== null) {
        wa_chk('no lanza excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
    }
    $SALIDAS[] = json_encode($resultado, FLAGS_JSON) . "\n" . $log;
    return [$resultado, $log];
}

/** El cuerpo de una respuesta de la API con ese candidato y ese usageMetadata (null = sin usageMetadata). */
function ipg_resp(array $candidato, $uso = ['promptTokenCount' => 10, 'candidatesTokenCount' => 5]): array
{
    return ['candidates' => [$candidato]] + ($uso === null ? [] : ['usageMetadata' => $uso]);
}

/** Un candidato con esas partes y ese finishReason (null = sin finishReason). */
function ipg_cand(array $partes, ?string $acabo = 'STOP'): array
{
    return ['content' => ['role' => 'model', 'parts' => $partes]] + ($acabo === null ? [] : ['finishReason' => $acabo]);
}

/** Todas las claves de un arreglo, a cualquier profundidad. */
function ipg_claves(array $x): array
{
    $r = [];
    foreach ($x as $k => $v) {
        $r[] = (string) $k;
        if (is_array($v)) {
            $r = array_merge($r, ipg_claves($v));
        }
    }
    return $r;
}

/**
 * Lo que deberia salir de esquema() para el esquema REAL, escrito aparte y a mano: el nulo como type [X, 'null'] con su
 * description y todo lo demas igual. Solo sirve para el esquema de LecturaFactura (cada anyOf es [tipo, null] con description).
 */
function ipg_oraculo(array $nodo): array
{
    if (isset($nodo['anyOf']) && count($nodo['anyOf']) === 2 && $nodo['anyOf'][1] === ['type' => 'null']) {
        return ['type' => [$nodo['anyOf'][0]['type'], 'null'], 'description' => $nodo['description']];
    }
    $r = [];
    foreach ($nodo as $k => $v) {
        $r[$k] = is_array($v) ? ipg_oraculo($v) : $v;
    }
    return $r;
}

/** Los tipos de X de cada nodo «anyOf [X, null]» del esquema real. @return string[] */
function ipg_tipos_nulables(array $nodo): array
{
    $r = [];
    if (isset($nodo['anyOf']) && count($nodo['anyOf']) === 2 && $nodo['anyOf'][1] === ['type' => 'null']) {
        $r[] = $nodo['anyOf'][0]['type'];
    }
    foreach ($nodo as $v) {
        if (is_array($v)) {
            $r = array_merge($r, ipg_tipos_nulables($v));
        }
    }
    return $r;
}

$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 40);
$pdf = "%PDF-1.4\n" . str_repeat('x', 40);
$pedido = LecturaFactura::pedidoNeutro('image/jpeg', $jpeg, RNC_EMPRESA);
$pedidoPdf = LecturaFactura::pedidoNeutro('application/pdf', $pdf, RNC_EMPRESA);
$esquemaGemini = IaProveedorGemini::esquema($pedido['esquema']);

echo "\nEl adaptador: quien es\n";
$ll = [];
$p = ipg_proveedor([K1], [], $ll);
wa_chk('es un IaProveedor y se llama gemini', $p instanceof IaProveedor && $p->nombre() === 'gemini');
wa_chk('el modelo es el que se le dio', $p->modelo() === MODELO && ipg_proveedor([K1], [], $ll, 'gemini-4-hydrogen')->modelo() === 'gemini-4-hydrogen');
wa_chk('leePdf sigue a la especificacion: true si se le dice, false si no', $p->leePdf() === true && ipg_proveedor([K1], [], $ll, MODELO, false)->leePdf() === false);
wa_chk('tieneLlaves sigue al cliente: con llaves si, sin llaves no', $p->tieneLlaves() === true && ipg_proveedor([], [], $ll)->tieneLlaves() === false && ipg_proveedor(['', '  '], [], $ll)->tieneLlaves() === false);

echo "\nurl(): la direccion del modelo, sin llave\n";
wa_chk('la base es la de la v1beta de Google AI Studio', IaProveedorGemini::BASE === 'https://generativelanguage.googleapis.com/v1beta/models/', IaProveedorGemini::BASE);
wa_chk('url(gemini-3.5-flash-lite) es exactamente la de generateContent de ese modelo',
    IaProveedorGemini::url('gemini-3.5-flash-lite') === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', IaProveedorGemini::url('gemini-3.5-flash-lite'));
wa_chk('el punto del modelo no se toca (gemini-3.8-flash tiene un punto)', IaProveedorGemini::url('gemini-3.8-flash') === IaProveedorGemini::BASE . 'gemini-3.8-flash:generateContent');
$rara = IaProveedorGemini::url('mi modelo/raro?x=1&key=zz');
wa_chk('un modelo raro queda codificado (rawurlencode) y no abre una ruta ni una consulta', $rara === IaProveedorGemini::BASE . rawurlencode('mi modelo/raro?x=1&key=zz') . ':generateContent'
    && !str_contains(substr($rara, strlen(IaProveedorGemini::BASE)), '?') && !str_contains(substr($rara, strlen(IaProveedorGemini::BASE)), ' ') && substr_count($rara, '/') === 5, $rara);
wa_chk('la direccion nunca lleva una consulta ni una llave (key=)', !str_contains(IaProveedorGemini::url(MODELO), '?') && !str_contains(IaProveedorGemini::url(MODELO), 'key='));
wa_chk('termina en :generateContent y el modelo aparece una sola vez', str_ends_with(IaProveedorGemini::url(MODELO), ':generateContent') && substr_count(IaProveedorGemini::url(MODELO), MODELO) === 1);

echo "\ncabeceras(): la llave va en x-goog-api-key y en ningun otro lado\n";
$cab = IaProveedorGemini::cabeceras('k-prueba-123');
wa_chk('Content-Type, x-goog-api-key y Expect vacio, en ese orden', $cab === ['Content-Type: application/json', 'x-goog-api-key: k-prueba-123', 'Expect:'], $cab);
wa_chk('la llave aparece en una sola cabecera', count(array_filter($cab, static fn (string $h): bool => str_contains($h, 'k-prueba-123'))) === 1);
wa_chk('no es la cabecera de OpenAI (Authorization: Bearer) ni la de Anthropic (x-api-key, anthropic-version)',
    !str_contains(strtolower(implode("\n", $cab)), 'authorization') && !str_contains(strtolower(implode("\n", $cab)), 'bearer')
    && !str_contains(implode("\n", $cab), 'x-api-key') && !str_contains(strtolower(implode("\n", $cab)), 'anthropic'));

echo "\nesquema(): el nulo como Gemini lo lee\n";
$real = $pedido['esquema'];
$antes = serialize($real);
$g = IaProveedorGemini::esquema($real);
wa_chk('el esquema real de la lectura sale exactamente como el oraculo escrito aparte (type [X, null] con su description, lo demas igual, mismo orden)', $g === ipg_oraculo($real));
wa_chk('en lo que va a Google no queda ningun anyOf, a ninguna profundidad', !in_array('anyOf', ipg_claves($g), true));
wa_chk('y el esquema de entrada tenia anyOf (la prueba no es vacia)', in_array('anyOf', ipg_claves($real), true));
$tipos = ipg_tipos_nulables($real);
wa_chk('el esquema real tiene al menos diez campos nulables, de texto, numero y entero', count($tipos) >= 10 && in_array('string', $tipos, true) && in_array('number', $tipos, true) && in_array('integer', $tipos, true), count($tipos));
wa_chk('el campo valor de un dato (rnc_proveedor) queda type [string, null] y conserva su description',
    $g['properties']['rnc_proveedor']['properties']['valor'] === ['type' => ['string', 'null'], 'description' => 'Lo impreso, o null si no se ve.'], $g['properties']['rnc_proveedor']['properties']['valor']);
wa_chk('un nulable de la raiz (moneda) queda type [string, null] con su description',
    $g['properties']['moneda']['type'] === ['string', 'null'] && $g['properties']['moneda']['description'] === $real['properties']['moneda']['description']);
wa_chk('el monto (total.valor) queda [number, null] y bien_servicio.valor queda [integer, null]',
    $g['properties']['total']['properties']['valor']['type'] === ['number', 'null'] && $g['properties']['bien_servicio']['properties']['valor']['type'] === ['integer', 'null']);
wa_chk('se conservan las mismas propiedades, en el mismo orden, y required igual en la raiz y en cada dato',
    array_keys($g['properties']) === array_keys($real['properties']) && $g['required'] === $real['required']
    && $g['properties']['total']['required'] === ['valor', 'confianza'] && array_keys($g['properties']['total']['properties']) === ['valor', 'confianza']);
wa_chk('additionalProperties false sigue en la raiz y en cada dato', $g['additionalProperties'] === false && $g['properties']['ncf']['additionalProperties'] === false && $g['properties']['itbis']['additionalProperties'] === false);
wa_chk('el enum de confianza queda tal cual', $g['properties']['ncf']['properties']['confianza']['enum'] === ['alta', 'media', 'baja'] && $g['properties']['ncf']['properties']['confianza']['type'] === 'string');
wa_chk('un campo que no era nulable (es_comprobante_fiscal) queda con su tipo de siempre', $g['properties']['es_comprobante_fiscal'] === $real['properties']['es_comprobante_fiscal']);
wa_chk('el esquema de entrada no cambia (ni el arreglo que se paso ni lo que devuelve LecturaFactura::esquema)', serialize($real) === $antes && $real === LecturaFactura::esquema());
wa_chk('es idempotente: traducir lo ya traducido no cambia nada', IaProveedorGemini::esquema($g) === $g);

$cuando = [
    'el nulo como segunda rama, con description' => [['anyOf' => [['type' => 'string'], ['type' => 'null']], 'description' => 'D'], ['type' => ['string', 'null'], 'description' => 'D']],
    'el nulo como primera rama y sin description' => [['anyOf' => [['type' => 'null'], ['type' => 'number']]], ['type' => ['number', 'null']]],
    'la rama con otras palabras (enum) las conserva, antes que la description del nodo' => [
        ['anyOf' => [['type' => 'string', 'enum' => ['a', 'b']], ['type' => 'null']], 'description' => 'D'],
        ['type' => ['string', 'null'], 'enum' => ['a', 'b'], 'description' => 'D'],
    ],
    'un anyOf que no es de nulo se deja (Gemini lo lista como soportado)' => [
        ['anyOf' => [['type' => 'string'], ['type' => 'number']], 'description' => 'D'],
        ['anyOf' => [['type' => 'string'], ['type' => 'number']], 'description' => 'D'],
    ],
    'un anyOf de tres ramas con nulo se deja' => [
        ['anyOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'null']]],
        ['anyOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'null']]],
    ],
    'un anyOf de tres ramas con el nulo en medio se deja (traducirlo perderia una rama)' => [
        ['anyOf' => [['type' => 'string'], ['type' => 'null'], ['type' => 'number']]],
        ['anyOf' => [['type' => 'string'], ['type' => 'null'], ['type' => 'number']]],
    ],
    'un anyOf cuya rama no tiene type (un $ref) se deja' => [
        ['anyOf' => [['$ref' => '#/$defs/x'], ['type' => 'null']]],
        ['anyOf' => [['$ref' => '#/$defs/x'], ['type' => 'null']]],
    ],
    'un anyOf cuya rama ya tiene un arreglo de tipos se deja' => [
        ['anyOf' => [['type' => ['string', 'number']], ['type' => 'null']]],
        ['anyOf' => [['type' => ['string', 'number']], ['type' => 'null']]],
    ],
    'un nodo con su propio type junto al anyOf se deja (no se pisa)' => [
        ['type' => 'string', 'anyOf' => [['type' => 'string'], ['type' => 'null']]],
        ['type' => 'string', 'anyOf' => [['type' => 'string'], ['type' => 'null']]],
    ],
    'la rama nula con una description ya no es la rama nula: se deja' => [
        ['anyOf' => [['type' => 'string'], ['type' => 'null', 'description' => 'nada']]],
        ['anyOf' => [['type' => 'string'], ['type' => 'null', 'description' => 'nada']]],
    ],
    'dentro de un anyOf que se deja, sus ramas si se traducen' => [
        ['anyOf' => [['type' => 'object', 'properties' => ['x' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]]]], ['type' => 'number']]],
        ['anyOf' => [['type' => 'object', 'properties' => ['x' => ['type' => ['string', 'null']]]], ['type' => 'number']]],
    ],
    'dentro de items' => [
        ['type' => 'array', 'items' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']]]],
        ['type' => 'array', 'items' => ['type' => ['integer', 'null']]],
    ],
    'dentro de additionalProperties cuando es un esquema' => [
        ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]]],
        ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']]],
    ],
    'una propiedad que se llama anyOf no se toma por un anyOf' => [
        ['type' => 'object', 'properties' => ['anyOf' => ['type' => 'string'], 'otra' => ['type' => 'string']], 'required' => ['anyOf']],
        ['type' => 'object', 'properties' => ['anyOf' => ['type' => 'string'], 'otra' => ['type' => 'string']], 'required' => ['anyOf']],
    ],
    'una propiedad que se llama anyOf, con dos palabras, tampoco se toma por un anyOf' => [
        ['type' => 'object', 'properties' => ['anyOf' => ['type' => 'string', 'description' => 'x']]],
        ['type' => 'object', 'properties' => ['anyOf' => ['type' => 'string', 'description' => 'x']]],
    ],
    'dos ramas nulas no son un nulable: se dejan' => [
        ['anyOf' => [['type' => 'null'], ['type' => 'null']]],
        ['anyOf' => [['type' => 'null'], ['type' => 'null']]],
    ],
    'palabras que chocan entre la rama y el nodo: se deja, que traducirlo perderia una' => [
        ['anyOf' => [['type' => 'string', 'description' => 'de la rama'], ['type' => 'null']], 'description' => 'del nodo'],
        ['anyOf' => [['type' => 'string', 'description' => 'de la rama'], ['type' => 'null']], 'description' => 'del nodo'],
    ],
    'una rama que no es un esquema (un texto, un numero) se deja' => [
        ['anyOf' => ['string', ['type' => 'null']]],
        ['anyOf' => ['string', ['type' => 'null']]],
    ],
    'un anyOf que no es una lista (un objeto con dos claves) se deja' => [
        ['anyOf' => ['a' => ['type' => 'string'], 'b' => ['type' => 'null']]],
        ['anyOf' => ['a' => ['type' => 'string'], 'b' => ['type' => 'null']]],
    ],
    'el nulable de un arreglo: la rama es un array con su items, que tambien se traduce' => [
        ['anyOf' => [['type' => 'array', 'items' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]]], ['type' => 'null']], 'description' => 'D'],
        ['type' => ['array', 'null'], 'items' => ['type' => ['string', 'null']], 'description' => 'D'],
    ],
    'un type que ya es [string, null] queda como esta' => [
        ['type' => ['string', 'null'], 'description' => 'D'],
        ['type' => ['string', 'null'], 'description' => 'D'],
    ],
    'listas y valores sueltos (enum, required, booleanos, numeros) pasan igual' => [
        ['type' => 'object', 'required' => ['a', 'b'], 'enum' => [1, 2.5, true, null, 'x'], 'additionalProperties' => false, 'minimum' => 0],
        ['type' => 'object', 'required' => ['a', 'b'], 'enum' => [1, 2.5, true, null, 'x'], 'additionalProperties' => false, 'minimum' => 0],
    ],
    'un arreglo vacio' => [[], []],
];
$avisosPhp = [];
set_error_handler(static function (int $nivel, string $mensaje) use (&$avisosPhp): bool {
    $avisosPhp[] = $mensaje;
    return true;
});
foreach ($cuando as $desc => [$entrada, $salida]) {
    $copia = serialize($entrada);
    $r = IaProveedorGemini::esquema($entrada);
    wa_chk("esquema(): $desc", $r === $salida && serialize($entrada) === $copia, $r);
}
restore_error_handler();
wa_chk('esquema(): con ninguna de esas formas raras PHP avisa de nada (ni claves que faltan ni tipos que no son)', $avisosPhp === [], $avisosPhp);

echo "\ncuerpo(): el cuerpo de POST .../models/{modelo}:generateContent, byte a byte\n";
$b64 = base64_encode($jpeg);
$esperadoJpeg = [
    'systemInstruction' => ['parts' => [['text' => $pedido['instrucciones']]]],
    'contents' => [['role' => 'user', 'parts' => [
        ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => $b64]],
        ['text' => 'Lee este comprobante y devuelve los datos.'],
    ]]],
    'generationConfig' => [
        'maxOutputTokens' => 8000,
        'responseFormat' => ['text' => ['mimeType' => 'APPLICATION_JSON', 'schema' => $esquemaGemini]],
        'thinkingConfig' => ['thinkingLevel' => 'MINIMAL'],
    ],
    'store' => false,
];
$cuerpo = IaProveedorGemini::cuerpo('gemini-3.5-flash-lite', $pedido);
wa_chk('gemini-3.5-flash-lite + JPEG: el cuerpo es exactamente el esperado, con el orden de las claves',
    json_encode($cuerpo, FLAGS_JSON) === json_encode($esperadoJpeg, FLAGS_JSON), array_keys($cuerpo));

$b64Pdf = base64_encode($pdf);
$esperadoPdf = [
    'systemInstruction' => ['parts' => [['text' => $pedidoPdf['instrucciones']]]],
    'contents' => [['role' => 'user', 'parts' => [
        ['inlineData' => ['mimeType' => 'application/pdf', 'data' => $b64Pdf]],
        ['text' => 'Lee este comprobante y devuelve los datos.'],
    ]]],
    'generationConfig' => [
        'maxOutputTokens' => 8000,
        'responseFormat' => ['text' => ['mimeType' => 'APPLICATION_JSON', 'schema' => IaProveedorGemini::esquema($pedidoPdf['esquema'])]],
        'thinkingConfig' => ['thinkingLevel' => 'LOW'],
    ],
    'store' => false,
];
$cuerpoPdf = IaProveedorGemini::cuerpo('gemini-4-hydrogen', $pedidoPdf);
wa_chk('gemini-4-hydrogen + PDF: el archivo va como inlineData application/pdf y el pensamiento minimo de ese modelo es LOW',
    json_encode($cuerpoPdf, FLAGS_JSON) === json_encode($esperadoPdf, FLAGS_JSON), $cuerpoPdf['contents'][0]['parts'][0] ?? null);

$pedidoPng = LecturaFactura::pedidoNeutro('image/png', $jpeg, RNC_EMPRESA);
$esperadoPng = [
    'systemInstruction' => ['parts' => [['text' => $pedidoPng['instrucciones']]]],
    'contents' => [['role' => 'user', 'parts' => [
        ['inlineData' => ['mimeType' => 'image/png', 'data' => $b64]],
        ['text' => 'Lee este comprobante y devuelve los datos.'],
    ]]],
    'generationConfig' => [
        'maxOutputTokens' => 8000,
        'responseFormat' => ['text' => ['mimeType' => 'APPLICATION_JSON', 'schema' => IaProveedorGemini::esquema($pedidoPng['esquema'])]],
    ],
    'store' => false,
];
$cuerpoPng = IaProveedorGemini::cuerpo('un-modelo-nuevo', $pedidoPng);
wa_chk('un modelo que no se conoce + PNG: el mismo cuerpo pero SIN thinkingConfig',
    json_encode($cuerpoPng, FLAGS_JSON) === json_encode($esperadoPng, FLAGS_JSON), array_keys($cuerpoPng['generationConfig']));

echo "\ncuerpo(): las reglas, una por una\n";
$casos = ['jpeg/flash-lite' => $cuerpo, 'pdf/hydrogen' => $cuerpoPdf, 'png/desconocido' => $cuerpoPng];
$prohibidas = ['temperature', 'topP', 'topK', 'top_p', 'top_k', 'candidateCount', 'seed', 'stopSequences', 'presencePenalty', 'frequencyPenalty',
    'responseMimeType', 'responseSchema', 'responseJsonSchema', '_responseJsonSchema', 'tools', 'toolConfig', 'safetySettings', 'cachedContent',
    'thinkingBudget', 'includeThoughts', 'fileData', 'file_data', 'inline_data', 'system_instruction', 'generation_config'];
foreach ($casos as $nombreCaso => $c) {
    wa_chk("$nombreCaso: solo las claves de arriba permitidas", array_diff(array_keys($c), ['systemInstruction', 'contents', 'generationConfig', 'store']) === [], array_keys($c));
    wa_chk("$nombreCaso: en generationConfig solo maxOutputTokens, responseFormat y, a veces, thinkingConfig",
        array_diff(array_keys($c['generationConfig']), ['maxOutputTokens', 'responseFormat', 'thinkingConfig']) === [], array_keys($c['generationConfig']));
    wa_chk("$nombreCaso: ninguna palabra prohibida (muestreo, herramientas, formatos viejos, snake_case) a ninguna profundidad", array_intersect($prohibidas, ipg_claves($c)) === [], array_intersect($prohibidas, ipg_claves($c)));
    wa_chk("$nombreCaso: store es false, exactamente, arriba de todo y no dentro de generationConfig", array_key_exists('store', $c) && $c['store'] === false && !array_key_exists('store', $c['generationConfig']));
    wa_chk("$nombreCaso: el formato es responseFormat.text con mimeType APPLICATION_JSON y el esquema ya traducido, sin anyOf",
        ($c['generationConfig']['responseFormat']['text']['mimeType'] ?? null) === 'APPLICATION_JSON' && array_keys($c['generationConfig']['responseFormat']) === ['text']
        && !in_array('anyOf', ipg_claves($c['generationConfig']['responseFormat']['text']['schema']), true));
}
wa_chk('el tope sigue al pedido: un maxTokens distinto pasa a maxOutputTokens y sin maxTokens es el de siempre',
    IaProveedorGemini::cuerpo(MODELO, ['maxTokens' => 1234] + $pedido)['generationConfig']['maxOutputTokens'] === 1234
    && IaProveedorGemini::cuerpo(MODELO, array_diff_key($pedido, ['maxTokens' => 1]))['generationConfig']['maxOutputTokens'] === LecturaFactura::MAX_TOKENS);

echo "\ncuerpo(): el pensamiento minimo, solo en los modelos que la documentacion nombra\n";
foreach (['gemini-3.5-flash-lite' => 'MINIMAL', 'gemini-4-hydrogen' => 'LOW', 'gemini-3.8-flash' => 'LOW'] as $modeloDoc => $nivel) {
    $c = IaProveedorGemini::cuerpo($modeloDoc, $pedido);
    wa_chk("$modeloDoc: thinkingConfig.thinkingLevel $nivel y nada mas en thinkingConfig", ($c['generationConfig']['thinkingConfig'] ?? null) === ['thinkingLevel' => $nivel], $c['generationConfig']['thinkingConfig'] ?? null);
}
foreach (['gemini-2.5-flash-lite', 'gemini-3.5-flash-lite-preview', 'GEMINI-3.5-FLASH-LITE', 'gemini-3.5-flash', 'gemini-4-argon', 'gemini-3.8-flash ', 'un-modelo', ''] as $otroModelo) {
    $c = IaProveedorGemini::cuerpo($otroModelo, $pedido);
    wa_chk("modelo «{$otroModelo}» (no documentado): sin thinkingConfig", !array_key_exists('thinkingConfig', $c['generationConfig']), $c['generationConfig']['thinkingConfig'] ?? null);
}
$niveles = array_map(static fn (string $m): string => IaProveedorGemini::cuerpo($m, $pedido)['generationConfig']['thinkingConfig']['thinkingLevel'], array_keys(IaProveedorGemini::NIVEL_MINIMO));
wa_chk('NIVEL_MINIMO tiene los tres modelos del diseno y ningun nivel alto (HIGH, XHIGH) ni en minusculas', array_keys(IaProveedorGemini::NIVEL_MINIMO) === ['gemini-3.5-flash-lite', 'gemini-4-hydrogen', 'gemini-3.8-flash']
    && array_diff($niveles, ['MINIMAL', 'LOW']) === [], $niveles);

echo "\ncuerpo(): el archivo y las instrucciones\n";
$jsonCuerpo = (string) json_encode($cuerpo, FLAGS_JSON);
wa_chk('la imagen en base64 aparece UNA sola vez en todo el cuerpo (ni en las instrucciones ni en el texto)', substr_count($jsonCuerpo, $b64) === 1);
wa_chk('...y el PDF tambien', substr_count((string) json_encode($cuerpoPdf, FLAGS_JSON), $b64Pdf) === 1);
foreach (['image/png', 'image/webp', 'image/jpeg', 'application/pdf'] as $mime) {
    $c = IaProveedorGemini::cuerpo(MODELO, LecturaFactura::pedidoNeutro($mime, $jpeg, RNC_EMPRESA));
    wa_chk("$mime va como inlineData con su propio mimeType y los bytes en base64, sin mas claves", ($c['contents'][0]['parts'][0]['inlineData'] ?? null) === ['mimeType' => $mime, 'data' => $b64], $c['contents'][0]['parts'][0] ?? null);
}
wa_chk('un solo mensaje, del usuario, con dos partes: primero el archivo y despues la frase corta del pedido',
    count($cuerpo['contents']) === 1 && $cuerpo['contents'][0]['role'] === 'user' && count($cuerpo['contents'][0]['parts']) === 2
    && array_keys($cuerpo['contents'][0]['parts'][0]) === ['inlineData'] && $cuerpo['contents'][0]['parts'][1] === ['text' => LecturaFactura::TEXTO_PEDIDO]);
wa_chk('las instrucciones son las del pedido (con el RNC de la empresa), solo en systemInstruction.parts[0].text y una sola vez',
    $cuerpo['systemInstruction'] === ['parts' => [['text' => $pedido['instrucciones']]]] && str_contains($cuerpo['systemInstruction']['parts'][0]['text'], RNC_EMPRESA)
    && substr_count($jsonCuerpo, 'El RNC del comprador') === 1);
wa_chk('systemInstruction no lleva role (la documentacion lo da por opcional) y no hay otro lugar con las reglas', !array_key_exists('role', $cuerpo['systemInstruction']));

echo "\nresultadoDe(): lo que contesto Google, sin su formato\n";
$r = IaProveedorGemini::resultadoDe(ipg_resp(ipg_cand([['text' => TEXTO_MODELO]]), ['promptTokenCount' => 1200, 'candidatesTokenCount' => 340, 'totalTokenCount' => 1540]));
wa_chk('una respuesta normal: el texto, termino normal y los tokens', $r === ['texto' => TEXTO_MODELO, 'termino' => 'normal', 'entrada' => 1200, 'salida' => 340], $r);
$bloqueos = ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'LANGUAGE', 'OTHER', 'MALFORMED_RESPONSE'];
foreach ($bloqueos as $razon) {
    $r = IaProveedorGemini::resultadoDe(ipg_resp(['finishReason' => $razon]));
    wa_chk("finishReason $razon (el candidato sin contenido) = rechazado y sin texto", $r['termino'] === 'rechazado' && $r['texto'] === null, $r);
}
foreach (['IMAGE_SAFETY', 'IMAGE_PROHIBITED_CONTENT', 'IMAGE_OTHER', 'NO_IMAGE', 'IMAGE_RECITATION', 'MALFORMED_FUNCTION_CALL', 'UNEXPECTED_TOOL_CALL', 'TOO_MANY_TOOL_CALLS', 'MISSING_THOUGHT_SIGNATURE', 'ESCALATION', 'PUP_LIMITED_DISABLED', 'UN_MOTIVO_DEL_FUTURO'] as $razon) {
    $r = IaProveedorGemini::resultadoDe(ipg_resp(ipg_cand([['text' => TEXTO_MODELO]], $razon)));
    wa_chk("finishReason $razon (el resto del enum de Google y lo que venga) = rechazado: un fin que no es normal no se da por bueno, y el texto queda tal cual", $r['termino'] === 'rechazado' && $r['texto'] === TEXTO_MODELO, $r);
}
$tabla = [
    ['STOP = normal', ipg_cand([['text' => TEXTO_MODELO]], 'STOP'), 'normal', TEXTO_MODELO],
    ['MAX_TOKENS = cortado (el texto queda tal cual)', ipg_cand([['text' => '{"a":']], 'MAX_TOKENS'), 'cortado', '{"a":'],
    ['MAX_TOKENS sin texto = cortado y texto null', ipg_cand([], 'MAX_TOKENS'), 'cortado', null],
    ['CONTINUATION (paro en el tope y se puede seguir) = cortado', ipg_cand([['text' => '{"a":']], 'CONTINUATION'), 'cortado', '{"a":'],
    ['FINISH_REASON_UNSPECIFIED = normal', ipg_cand([['text' => TEXTO_MODELO]], 'FINISH_REASON_UNSPECIFIED'), 'normal', TEXTO_MODELO],
    ['sin finishReason = normal', ipg_cand([['text' => TEXTO_MODELO]], null), 'normal', TEXTO_MODELO],
    ['un finishReason que no es texto = como si no estuviera', ['content' => ['parts' => [['text' => TEXTO_MODELO]]], 'finishReason' => 5], 'normal', TEXTO_MODELO],
    ['un finishReason vacio = como si no estuviera', ['content' => ['parts' => [['text' => TEXTO_MODELO]]], 'finishReason' => ''], 'normal', TEXTO_MODELO],
    ['la parte de pensamiento (thought:true) no es el texto: se sigue con la siguiente', ipg_cand([['text' => 'pienso...', 'thought' => true], ['text' => TEXTO_MODELO]]), 'normal', TEXTO_MODELO],
    ['thought:false si es texto', ipg_cand([['text' => TEXTO_MODELO, 'thought' => false]]), 'normal', TEXTO_MODELO],
    ['solo partes de pensamiento = texto null', ipg_cand([['text' => 'pienso...', 'thought' => true]]), 'normal', null],
    ['con varias partes de texto cuenta la primera', ipg_cand([['text' => 'AB'], ['text' => 'CD']]), 'normal', 'AB'],
    ['una primera parte en blanco se salta', ipg_cand([['text' => "  \n"], ['text' => TEXTO_MODELO]]), 'normal', TEXTO_MODELO],
    ['una parte con inlineData y otra con el texto', ipg_cand([['inlineData' => ['mimeType' => 'image/png', 'data' => 'AAAA']], ['text' => TEXTO_MODELO]]), 'normal', TEXTO_MODELO],
    ['partes sin ningun texto = texto null', ipg_cand([['functionCall' => ['name' => 'x', 'args' => []]], ['inlineData' => ['mimeType' => 'image/png', 'data' => 'A']]]), 'normal', null],
    ['una parte que no es un objeto se salta', ipg_cand(['hola', 5, null, ['text' => TEXTO_MODELO]]), 'normal', TEXTO_MODELO],
    ['un text que no es cadena se salta', ipg_cand([['text' => 42], ['text' => ['x']], ['text' => TEXTO_MODELO]]), 'normal', TEXTO_MODELO],
    ['partes vacias = texto null', ipg_cand([]), 'normal', null],
    ['sin parts = texto null', ['content' => ['role' => 'model'], 'finishReason' => 'STOP'], 'normal', null],
    ['parts que no es lista = texto null', ['content' => ['parts' => 'hola'], 'finishReason' => 'STOP'], 'normal', null],
    ['sin content = texto null', ['finishReason' => 'STOP'], 'normal', null],
    ['content que no es un objeto = texto null', ['content' => 'hola', 'finishReason' => 'STOP'], 'normal', null],
];
foreach ($tabla as [$desc, $candidato, $terminoEsperado, $textoEsperado]) {
    $r = IaProveedorGemini::resultadoDe(ipg_resp($candidato));
    wa_chk($desc, $r['termino'] === $terminoEsperado && $r['texto'] === $textoEsperado, $r);
}
$sinTexto = ['texto' => null, 'termino' => 'normal', 'entrada' => 0, 'salida' => 0];
wa_chk('candidates vacio y sin promptFeedback = sin texto, sin lanzar', IaProveedorGemini::resultadoDe(['candidates' => []]) === $sinTexto);
wa_chk('sin candidates = sin texto', IaProveedorGemini::resultadoDe(['modelVersion' => 'x']) === $sinTexto);
wa_chk('una respuesta vacia = sin texto', IaProveedorGemini::resultadoDe([]) === $sinTexto);
wa_chk('candidates que no es lista de objetos = sin texto', IaProveedorGemini::resultadoDe(['candidates' => 'hola']) === $sinTexto && IaProveedorGemini::resultadoDe(['candidates' => ['hola']]) === $sinTexto && IaProveedorGemini::resultadoDe(['candidates' => [null]]) === $sinTexto);
wa_chk('una respuesta de error de 200 ({"error":...}) tampoco trae texto', IaProveedorGemini::resultadoDe(['error' => ['code' => 500, 'message' => 'x', 'status' => 'INTERNAL']]) === $sinTexto);
foreach (['SAFETY', 'OTHER', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'IMAGE_SAFETY', 'UN_MOTIVO_DEL_FUTURO'] as $razon) {
    $r = IaProveedorGemini::resultadoDe(['promptFeedback' => ['blockReason' => $razon], 'usageMetadata' => ['promptTokenCount' => 77]]);
    wa_chk("sin candidatos y promptFeedback.blockReason $razon = rechazado, sin texto, y los tokens de entrada se leen igual (ya se pagaron)", $r === ['texto' => null, 'termino' => 'rechazado', 'entrada' => 77, 'salida' => 0], $r);
}
foreach ([['BLOCK_REASON_UNSPECIFIED', 'el valor «sin usar» del enum'], ['', 'vacio'], ['  ', 'en blanco'], [5, 'un numero'], [null, 'null'], [['SAFETY'], 'una lista']] as [$motivo, $desc]) {
    $r = IaProveedorGemini::resultadoDe(['candidates' => [], 'promptFeedback' => ['blockReason' => $motivo]]);
    wa_chk("sin candidatos y blockReason $desc = no es un bloqueo: normal, sin texto", $r === $sinTexto, $r);
}
wa_chk('promptFeedback que no es un objeto = sin bloqueo', IaProveedorGemini::resultadoDe(['promptFeedback' => 'SAFETY']) === $sinTexto);
wa_chk('un candidato que no es un objeto no cuenta como candidato: con un bloqueo en promptFeedback sigue siendo rechazado', IaProveedorGemini::resultadoDe(['candidates' => ['hola'], 'promptFeedback' => ['blockReason' => 'SAFETY']]) === ['texto' => null, 'termino' => 'rechazado', 'entrada' => 0, 'salida' => 0]);
$r = IaProveedorGemini::resultadoDe(['candidates' => [ipg_cand([['text' => TEXTO_MODELO]])], 'promptFeedback' => ['blockReason' => 'SAFETY']]);
wa_chk('con un candidato, el promptFeedback no pesa: manda el finishReason del candidato', $r['termino'] === 'normal' && $r['texto'] === TEXTO_MODELO, $r);
$dos = IaProveedorGemini::resultadoDe(['candidates' => [ipg_cand([['text' => 'primero']]), ipg_cand([['text' => 'segundo']])]]);
wa_chk('con mas de un candidato solo cuenta el primero', $dos['texto'] === 'primero', $dos);

$usos = [
    ['faltan los dos', null, 0, 0],
    ['usageMetadata vacio', [], 0, 0],
    ['usageMetadata que no es objeto', 'mucho', 0, 0],
    ['textos que no son numeros', ['promptTokenCount' => 'muchos', 'candidatesTokenCount' => 'pocos', 'thoughtsTokenCount' => 'x'], 0, 0],
    ['negativos', ['promptTokenCount' => -5, 'candidatesTokenCount' => -1, 'thoughtsTokenCount' => -9], 0, 0],
    ['cero', ['promptTokenCount' => 0, 'candidatesTokenCount' => 0], 0, 0],
    ['numeros en texto', ['promptTokenCount' => '55', 'candidatesTokenCount' => '6', 'thoughtsTokenCount' => '4'], 55, 10],
    ['decimales', ['promptTokenCount' => 12.9, 'candidatesTokenCount' => 3.2, 'thoughtsTokenCount' => 1.9], 12, 4],
    ['nulos', ['promptTokenCount' => null, 'candidatesTokenCount' => null, 'thoughtsTokenCount' => null], 0, 0],
    ['solo la entrada', ['promptTokenCount' => 99], 99, 0],
    ['lo que piensa se suma a la salida (se cobra como salida)', ['promptTokenCount' => 100, 'candidatesTokenCount' => 340, 'thoughtsTokenCount' => 200, 'totalTokenCount' => 640], 100, 540],
    ['solo pensamiento, sin texto contado', ['promptTokenCount' => 100, 'thoughtsTokenCount' => 200], 100, 200],
    ['el total no se usa para nada', ['promptTokenCount' => 1, 'candidatesTokenCount' => 2, 'totalTokenCount' => 999], 1, 2],
    ['otros nombres de tokens (los de OpenAI y los de Anthropic) no valen', ['prompt_tokens' => 5, 'completion_tokens' => 6, 'input_tokens' => 7, 'output_tokens' => 8], 0, 0],
];
foreach ($usos as [$desc, $uso, $entradaEsperada, $salidaEsperada]) {
    $r = IaProveedorGemini::resultadoDe(ipg_resp(ipg_cand([['text' => 'x']]), $uso));
    wa_chk("tokens: $desc", $r['entrada'] === $entradaEsperada && $r['salida'] === $salidaEsperada, $r);
}

echo "\nleer(): con un IaClienteLlaves de verdad y un transporte falso\n";
$ll = [];
$p = ipg_proveedor([K1, K2], [ipg_ok()], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una llave que contesta: ok, con el texto, el termino, los tokens y la llave 1',
    ($r['ok'] ?? null) === true && $r['texto'] === TEXTO_MODELO && $r['termino'] === 'normal' && $r['entrada'] === 1200 && $r['salida'] === 340 && $r['llave'] === 1 && $r['status'] === 200 && $r['intentos'] === [], $r);
wa_chk('la llave que se uso es la primera y se llamo una sola vez', count($ll) === 1 && $ll[0]['clave'] === K1);
wa_chk('el cuerpo que llego al transporte es exactamente el de cuerpo() con el modelo del adaptador', json_decode($ll[0]['json'] ?? 'null', true) === IaProveedorGemini::cuerpo(MODELO, $pedido), $ll[0]['json'] ?? null);
wa_chk('el resultado trae solo las claves del contrato neutro', array_keys($r) === ['ok', 'status', 'texto', 'termino', 'entrada', 'salida', 'llave', 'intentos'], array_keys($r));

$ll = [];
$p = ipg_proveedor([K1], [ipg_ok(TEXTO_MODELO, 'STOP', 1200, 340, 200)], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('lo que piensa el modelo llega en la salida (340 + 200)', ($r['ok'] ?? null) === true && $r['salida'] === 540 && $r['entrada'] === 1200, $r);

$ll = [];
$p = ipg_proveedor([K1, K2], [ipg_err(400, 'INVALID_ARGUMENT', 'API key not valid. Please pass a valid API key.', 'API_KEY_INVALID'), ipg_ok()], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una llave invalida es un 400 (API_KEY_INVALID): pasa a la siguiente y la segunda contesta',
    ($r['ok'] ?? null) === true && $r['llave'] === 2 && count($r['intentos']) === 1 && $r['intentos'][0]['status'] === 400 && $r['intentos'][0]['tipo'] === 'INVALID_ARGUMENT'
    && str_contains((string) $r['intentos'][0]['mensaje'], 'API key not valid') && count($ll) === 2 && $ll[1]['clave'] === K2, $r);

foreach ([
    [403, 'PERMISSION_DENIED', 'Your API key was reported as leaked.'],
    [429, 'RESOURCE_EXHAUSTED', 'You exceeded your current quota.'],
    [503, 'UNAVAILABLE', 'The model is overloaded. Please try again later.'],
    [504, 'DEADLINE_EXCEEDED', 'The request timed out.'],
] as [$http, $estado, $mensaje]) {
    $ll = [];
    $p = ipg_proveedor([K1], [ipg_err($http, $estado, $mensaje)], $ll);
    [$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
    wa_chk("un $http $estado con la unica llave: FALLARON_TODAS con ese status y ese tipo, y el error nombra a gemini",
        ($r['ok'] ?? null) === false && $r['codigo'] === 'FALLARON_TODAS' && $r['status'] === $http && $r['intentos'][0]['tipo'] === $estado && str_contains($r['error'], 'gemini') && str_contains($r['error'], "HTTP $http")
        && array_keys($r) === ['ok', 'codigo', 'status', 'error', 'intentos'], $r);
}
$ll = [];
$p = ipg_proveedor([K1, K2], [ipg_err(429, 'RESOURCE_EXHAUSTED', 'cuota'), ipg_ok()], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 429 con la primera llave y 200 con la segunda: ok con llave 2 (cada llave puede tener su propia cuota)', ($r['ok'] ?? null) === true && $r['llave'] === 2 && $r['intentos'][0]['status'] === 429, $r);

$ll = [];
$p = ipg_proveedor([K1], [['status' => 200, 'body' => json_encode(['candidates' => [], 'usageMetadata' => ['promptTokenCount' => 1200]]), 'error' => '']], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 200 con candidates vacio: ok con texto null (la cadena lo trata como respuesta inutilizable) y los tokens de entrada leidos',
    ($r['ok'] ?? null) === true && $r['texto'] === null && $r['termino'] === 'normal' && $r['entrada'] === 1200 && $r['salida'] === 0 && $r['llave'] === 1, $r);

$ll = [];
$p = ipg_proveedor([K1], [['status' => 200, 'body' => json_encode(['promptFeedback' => ['blockReason' => 'PROHIBITED_CONTENT'], 'usageMetadata' => ['promptTokenCount' => 900]]), 'error' => '']], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un pedido bloqueado por Google (sin candidatos y con blockReason) llega como termino rechazado y sin texto', ($r['ok'] ?? null) === true && $r['termino'] === 'rechazado' && $r['texto'] === null && $r['entrada'] === 900, $r);

$ll = [];
$p = ipg_proveedor([K1], [ipg_ok('', 'SPII')], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un candidato bloqueado por SPII llega como rechazado (la cadena pasa al siguiente proveedor)', ($r['ok'] ?? null) === true && $r['termino'] === 'rechazado' && $r['texto'] === null, $r);

$ll = [];
$p = ipg_proveedor([K1], [ipg_ok('{"a":', 'MAX_TOKENS')], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('una respuesta cortada por el tope llega como termino cortado', ($r['ok'] ?? null) === true && $r['termino'] === 'cortado' && $r['texto'] === '{"a":', $r);

$ll = [];
$p = ipg_proveedor([K1], [['status' => 202, 'body' => '{"name":"operations/1"}', 'error' => '']], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('un 202 sin resultado es un intento fallido, no una lectura', ($r['ok'] ?? null) === false && $r['intentos'][0]['tipo'] === 'sin_resultado', $r);

$ll = [];
$p = ipg_proveedor([K1], [ipg_err(400, 'INVALID_ARGUMENT', 'API key not valid: ' . K1 . '. Please pass a valid API key.', 'API_KEY_INVALID')], $ll);
[$r, $log] = ipg_correr(static fn (): array => $p->leer($pedido, 20));
wa_chk('si Google repite la llave en su error, sale tapada: ni en el resultado ni en el log',
    ($r['ok'] ?? null) === false && !str_contains(json_encode($r, FLAGS_JSON), K1) && !str_contains($log, K1) && str_contains((string) $r['intentos'][0]['mensaje'], '***'), [$r, $log]);

$ll = [];
$p = ipg_proveedor([K1], [ipg_ok()], $ll, MODELO, true, static fn (): float => 100.0);
ipg_correr(static fn (): array => $p->leer($pedido, 17));
wa_chk('el tiempo recibido es el que se le da al transporte', ($ll[0]['timeout'] ?? null) === 17, $ll[0]['timeout'] ?? null);

$ll = [];
$p = ipg_proveedor([K1], [ipg_ok()], $ll, 'gemini-4-hydrogen', true);
ipg_correr(static fn (): array => $p->leer($pedidoPdf, 20));
$enviado = json_decode($ll[0]['json'] ?? 'null', true);
wa_chk('un PDF se manda como inlineData application/pdf, con la llave y el nivel de pensamiento del modelo del adaptador',
    ($enviado['contents'][0]['parts'][0]['inlineData']['mimeType'] ?? null) === 'application/pdf' && ($enviado['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'LOW' && $ll[0]['clave'] === K1, $enviado['contents'][0]['parts'][0] ?? null);

echo "\nNinguna llave llega al resultado ni al log\n";
$conLlave = array_values(array_filter($SALIDAS, static fn (string $s): bool => str_contains($s, 'clave-falsa')));
wa_chk('en los ' . count($SALIDAS) . ' resultados y logs que produjo esta suite no aparece ninguna llave', $SALIDAS !== [] && $conLlave === [], array_map(static fn (string $s): string => substr($s, 0, 200), $conLlave));

wa_fin();
