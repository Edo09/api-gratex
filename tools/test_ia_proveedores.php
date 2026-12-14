<?php
/**
 * test_ia_proveedores.php — La configuracion de la cadena de proveedores de IA (src/Utils/Ia/IaProveedores.php): de las
 * variables del .env a la lista ordenada de proveedores que se pueden usar y la de los que se omiten, cada uno con su
 * motivo. Sin red ni base de datos.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «La cadena: reglas», 1): la lectura de facturas por foto deja de
 * hablar solo con Anthropic; IA_PROVEEDORES dice en que orden se prueban los proveedores y cada uno trae sus llaves y su
 * modelo en IA_<NOMBRE>_*. Sin IA_PROVEEDORES todo sigue igual que hoy: solo Anthropic.
 *
 * Lo que fija:
 *   - sin IA_PROVEEDORES (ausente, vacia o solo comentario) la cadena es anthropic, con sus llaves y su modelo de siempre.
 *   - los nombres: sin espacios ni mayusculas, solo letras, numeros y guion bajo (hasta 30), sin repetir; «lectura» esta
 *     reservado; con texto pero sin ningun nombre no queda nada (lo ilegible cierra la puerta).
 *   - cerrado por defecto: un proveedor con sus variables puestas pero fuera de IA_PROVEEDORES no entra.
 *   - a un proveedor al que le falta algo (llaves, modelo, direccion) o que lo trae invalido no se le inventa nada: se omite
 *     con un motivo que nombra SU variable (nunca una llave ni el valor) y los demas siguen.
 *   - el modelo de Gemini entra en la ruta de la direccion: sin «/» ni «:»; el de los demas admite «/» y «:».
 *   - la direccion de un proveedor compatible: https (http solo hacia localhost, 127.0.0.1 o [::1]), sin usuario ni clave,
 *     una invalida omite al proveedor (no cae a la integrada de openai).
 *   - IA_<N>_PDF y los defectos de la tabla; entornoActual(); construir() de anthropic, de gemini y del adaptador compatible.
 *
 * Uso:
 *   php tools/test_ia_proveedores.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/IaProveedores.php';

// Llaves de mentira, que no se parecen a una real: el repositorio es publico.
const K1 = 'clave-falsa-uno-AAAA1111';
const K2 = 'clave-falsa-dos-BBBB2222';
const K3 = 'clave-falsa-tres-CCCC3333';

$cfg = LecturaFactura::configuracion([]);
/** Cada motivo de omision que produce cualquier prueba de este archivo: al final ninguno puede llevar una llave. */
$MOTIVOS = [];

/** IaProveedores::configuracion() anotando los motivos. */
function ipr_cfg(array $env, array $configLectura, ?array $nombres = null): array
{
    global $MOTIVOS;
    $r = IaProveedores::configuracion($env, $configLectura, $nombres);
    foreach ($r['omitidos'] ?? [] as $o) {
        $MOTIVOS[] = (string) ($o['nombre'] ?? '') . ' => ' . (string) ($o['motivo'] ?? '');
    }
    return $r;
}

function ipr_nombres(array $r): array
{
    return array_column($r['proveedores'], 'nombre');
}

/** La especificacion de ese proveedor, o null. */
function ipr_spec(array $r, string $nombre): ?array
{
    foreach ($r['proveedores'] as $p) {
        if ($p['nombre'] === $nombre) {
            return $p;
        }
    }
    return null;
}

/** El motivo con que se omitio ese proveedor, o null si no se omitio. */
function ipr_omitido(array $r, string $nombre): ?string
{
    foreach ($r['omitidos'] as $o) {
        if ($o['nombre'] === $nombre) {
            return $o['motivo'];
        }
    }
    return null;
}

/** Un .env con cuatro proveedores completos y validos; $cambios pisa variables (null = quitarla). */
function ipr_completo(array $cambios = []): array
{
    $env = [
        'IA_PROVEEDORES' => 'anthropic,openai,groq,gemini',
        'ANTHROPIC_API_KEYS' => K1,
        'IA_OPENAI_LLAVES' => K2,
        'IA_OPENAI_MODELO' => 'modelo-openai-x',
        'IA_GROQ_LLAVES' => K3,
        'IA_GROQ_MODELO' => 'meta/modelo-groq:x',
        'IA_GROQ_URL' => 'https://api.groq.com/openai/v1/chat/completions',
        'IA_GEMINI_LLAVES' => K2 . ',' . K3,
        'IA_GEMINI_MODELO' => 'modelo-gemini-x',
    ];
    foreach ($cambios as $variable => $valor) {
        if ($valor === null) {
            unset($env[$variable]);
        } else {
            $env[$variable] = $valor;
        }
    }
    return $env;
}

/**
 * Corre $fn con esas variables puestas (por putenv y por $_ENV) y todas las IA_* y ANTHROPIC_* del proceso quitadas;
 * al terminar, lo deja como estaba.
 */
function ipr_con_entorno(array $enProceso, array $enEnv, callable $fn)
{
    $nombres = array_keys($enProceso + $enEnv);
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
        foreach ($enProceso as $n => $v) {
            putenv($n . '=' . $v);
        }
        foreach ($enEnv as $n => $v) {
            $_ENV[$n] = $v;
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

/** Respuesta 200 de un mensaje de Anthropic. */
function ipr_ok(): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => '{}']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]), 'error' => ''];
}

/** Respuesta 200 de Chat Completions con ese texto del modelo. */
function ipr_ok_chat(string $texto = '{"a":1}'): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'chatcmpl-1', 'object' => 'chat.completion',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $texto], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 4],
    ]), 'error' => ''];
}

/** Respuesta 200 de generateContent con ese texto del modelo: 9 tokens de entrada, 4 de salida y 2 de pensamiento. */
function ipr_ok_gemini(string $texto = '{"a":1}'): array
{
    return ['status' => 200, 'body' => json_encode([
        'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $texto]]], 'finishReason' => 'STOP', 'index' => 0]],
        'usageMetadata' => ['promptTokenCount' => 9, 'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 2, 'totalTokenCount' => 15],
    ]), 'error' => ''];
}

function ipr_err(int $status): array
{
    return ['status' => $status, 'body' => json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']]), 'error' => ''];
}

/** Transporte falso: una respuesta del guion por llamada; anota cada llamada en $llamadas. */
function ipr_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg, array $extra = []) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg, 'extra' => $extra];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

echo "\nSin IA_PROVEEDORES: lo de hoy, solo anthropic\n";
$hoy = ['proveedores' => [['nombre' => 'anthropic', 'adaptador' => 'anthropic', 'llaves' => [K1], 'modelo' => 'claude-opus-5-5', 'url' => null, 'pdf' => true]], 'omitidos' => []];
$r = ipr_cfg(['ANTHROPIC_API_KEYS' => K1], $cfg);
wa_chk('solo ANTHROPIC_API_KEYS: anthropic con su llave y claude-opus-5-5, lee PDF y nada omitido', $r === $hoy, $r);
wa_chk('IA_PROVEEDORES=anthropic es lo mismo', ipr_cfg(['IA_PROVEEDORES' => 'anthropic', 'ANTHROPIC_API_KEYS' => K1], $cfg) === $hoy);
$r = ipr_cfg(['ANTHROPIC_API_KEYS' => K1], LecturaFactura::configuracion(['IA_LECTURA_MODELO' => 'claude-sonnet-5-5']));
wa_chk('IA_LECTURA_MODELO cambia el modelo de anthropic', ($r['proveedores'][0]['modelo'] ?? null) === 'claude-sonnet-5-5', $r);
wa_chk('una configuracion de la lectura sin modelo o con el modelo vacio cae al de siempre',
    ipr_cfg(['ANTHROPIC_API_KEYS' => K1], [])['proveedores'][0]['modelo'] === 'claude-opus-5-5'
    && ipr_cfg(['ANTHROPIC_API_KEYS' => K1], ['modelo' => ''])['proveedores'][0]['modelo'] === 'claude-opus-5-5');
$r = ipr_cfg([], $cfg);
wa_chk('sin llaves de nadie: ningun proveedor, y anthropic omitido con ANTHROPIC_API_KEYS en el motivo',
    $r['proveedores'] === [] && count($r['omitidos']) === 1 && $r['omitidos'][0]['nombre'] === 'anthropic' && str_contains($r['omitidos'][0]['motivo'], 'ANTHROPIC_API_KEYS'), $r);
wa_chk('IA_ANTHROPIC_PDF no existe: anthropic siempre lee PDF', ipr_cfg(['ANTHROPIC_API_KEYS' => K1, 'IA_ANTHROPIC_PDF' => 'no'], $cfg)['proveedores'][0]['pdf'] === true);

echo "\nLas llaves de anthropic: lo que se escribe en el .env\n";
foreach ([
    'la singular va antes que las de la lista' => [['ANTHROPIC_API_KEY' => K1, 'ANTHROPIC_API_KEYS' => K2 . ',' . K3], [K1, K2, K3]],
    'solo la singular' => [['ANTHROPIC_API_KEY' => K1], [K1]],
    'entre comillas y con un comentario al final' => [['ANTHROPIC_API_KEYS' => '"' . K1 . ', ' . K2 . '" # la de respaldo'], [K1, K2]],
    'repetidas, con coma, punto y coma o espacio' => [['ANTHROPIC_API_KEYS' => K1 . ',' . K2 . ';' . K1 . ' ' . K3 . ',' . K2], [K1, K2, K3]],
    'la singular repetida en la lista' => [['ANTHROPIC_API_KEY' => K1, 'ANTHROPIC_API_KEYS' => K1 . ',' . K2], [K1, K2]],
    'fin de linea de Windows' => [['ANTHROPIC_API_KEYS' => K1 . "\r"], [K1]],
] as $nombre => [$env, $esperadas]) {
    $r = ipr_cfg($env, $cfg);
    wa_chk($nombre, ($r['proveedores'][0]['llaves'] ?? null) === $esperadas, $r);
}

echo "\nIA_PROVEEDORES: la lista y los nombres\n";
$completo = ipr_cfg(ipr_completo(), $cfg);
wa_chk('anthropic, openai, groq y gemini completos: los cuatro, en ese orden, sin omitidos',
    ipr_nombres($completo) === ['anthropic', 'openai', 'groq', 'gemini'] && $completo['omitidos'] === [], $completo);
$r = ipr_cfg(['IA_PROVEEDORES' => 'anthropic,openai,gemini'] + ipr_completo(), $cfg);
wa_chk('anthropic,openai,gemini: tres especificaciones con su adaptador y sus valores exactos', $r === ['proveedores' => [
    ['nombre' => 'anthropic', 'adaptador' => 'anthropic', 'llaves' => [K1], 'modelo' => 'claude-opus-5-5', 'url' => null, 'pdf' => true],
    ['nombre' => 'openai', 'adaptador' => 'compatible', 'llaves' => [K2], 'modelo' => 'modelo-openai-x', 'url' => IaProveedores::URL_OPENAI, 'pdf' => true],
    ['nombre' => 'gemini', 'adaptador' => 'gemini', 'llaves' => [K2, K3], 'modelo' => 'modelo-gemini-x', 'url' => null, 'pdf' => true],
], 'omitidos' => []], $r);
wa_chk('groq (compatible, no es openai) trae la direccion que se le puso y no lee PDF',
    ipr_spec($completo, 'groq') === ['nombre' => 'groq', 'adaptador' => 'compatible', 'llaves' => [K3], 'modelo' => 'meta/modelo-groq:x', 'url' => 'https://api.groq.com/openai/v1/chat/completions', 'pdf' => false], ipr_spec($completo, 'groq'));
wa_chk('el orden es el de IA_PROVEEDORES, no el alfabetico', ipr_nombres(ipr_cfg(['IA_PROVEEDORES' => 'gemini,groq,anthropic,openai'] + ipr_completo(), $cfg)) === ['gemini', 'groq', 'anthropic', 'openai']);
$r = ipr_cfg(['IA_PROVEEDORES' => ' OpenAI , GEMINI ;openai'] + ipr_completo(), $cfg);
wa_chk('mayusculas, espacios, punto y coma y un nombre repetido: openai y gemini, una vez cada uno', ipr_nombres($r) === ['openai', 'gemini'] && $r['omitidos'] === [], $r);
$r = ipr_cfg(['IA_PROVEEDORES' => "openai\r\n"] + ipr_completo(), $cfg);
wa_chk('un fin de linea de Windows al final no estorba', ipr_nombres($r) === ['openai'], $r);
$r = ipr_cfg(['IA_PROVEEDORES' => '"openai,gemini" # primero openai'] + ipr_completo(), $cfg);
wa_chk('entre comillas y con un comentario', ipr_nombres($r) === ['openai', 'gemini'], $r);
foreach (['', '   ', '# nada', "  # nada de nada\t", "\t"] as $vacio) {
    $r = ipr_cfg(['IA_PROVEEDORES' => $vacio] + ipr_completo(), $cfg);
    wa_chk('IA_PROVEEDORES ' . var_export($vacio, true) . ': solo anthropic, como si no estuviera', ipr_nombres($r) === ['anthropic'] && $r['omitidos'] === [], $r);
}
$r = ipr_cfg(['IA_PROVEEDORES' => ','] + ipr_completo(), $cfg);
wa_chk('con texto pero sin ningun nombre (una coma) no queda nada: no se vuelve a anthropic', $r === ['proveedores' => [], 'omitidos' => []], $r);
foreach (['open-ai', '../x', 'open.ai', 'ñandu', 'a/b', 'x:y'] as $malo) {
    $r = ipr_cfg(['IA_PROVEEDORES' => $malo] + ipr_completo(), $cfg);
    wa_chk("el nombre $malo no vale: ninguno, y omitido con «letras, números y guion bajo»",
        $r['proveedores'] === [] && count($r['omitidos']) === 1 && str_contains($r['omitidos'][0]['motivo'], 'letras, números y guion bajo'), $r);
}
$r = ipr_cfg(['IA_PROVEEDORES' => 'open-ai,openai'] + ipr_completo(), $cfg);
wa_chk('un nombre malo no tumba a los buenos que lo acompanan', ipr_nombres($r) === ['openai'] && count($r['omitidos']) === 1, $r);
$r = ipr_cfg(['IA_PROVEEDORES' => 'open-ai, open-ai'] + ipr_completo(), $cfg);
wa_chk('un nombre malo repetido se anota una vez', count($r['omitidos']) === 1, $r);
$r = ipr_cfg(['IA_PROVEEDORES' => "mal\x1b[31mnombre," . str_repeat('x', 200)] + ipr_completo(), $cfg);
$limpios = true;
foreach ($r['omitidos'] as $o) {
    $limpios = $limpios && preg_match('/^[\x21-\x7e]{1,40}$/D', $o['nombre']) === 1;
}
wa_chk('el nombre que se anota de uno malo sale sin caracteres de control y a lo sumo de 40 caracteres', count($r['omitidos']) === 2 && $limpios, $r);
$r = ipr_cfg(['IA_PROVEEDORES' => 'lectura,anthropic'] + ipr_completo(), $cfg);
wa_chk('«lectura» esta reservado (su IA_LECTURA_MODELO es el de anthropic): omitido, y la cadena sigue',
    ipr_nombres($r) === ['anthropic'] && str_contains((string) ipr_omitido($r, 'lectura'), 'reservado'), $r);
wa_chk('RESERVADOS es solo «lectura»', IaProveedores::RESERVADOS === ['lectura']);
$n30 = str_repeat('a', 30);
$n31 = str_repeat('a', 31);
$propias = static fn (string $n): array => ['IA_PROVEEDORES' => $n, 'IA_' . strtoupper($n) . '_LLAVES' => K2, 'IA_' . strtoupper($n) . '_MODELO' => 'm', 'IA_' . strtoupper($n) . '_URL' => 'https://ejemplo.com/v1/chat/completions'];
wa_chk('un nombre de 30 caracteres vale', ipr_nombres(ipr_cfg($propias($n30), $cfg)) === [$n30]);
$r = ipr_cfg($propias($n31), $cfg);
wa_chk('uno de 31 se omite', $r['proveedores'] === [] && count($r['omitidos']) === 1, $r);
wa_chk('letras, numeros y guion bajo valen: Mi_Proveedor2 es mi_proveedor2, con las variables IA_MI_PROVEEDOR2_*',
    ipr_nombres(ipr_cfg($propias('Mi_Proveedor2'), $cfg)) === ['mi_proveedor2']);

echo "\nCerrado por defecto\n";
foreach ([['IA_PROVEEDORES' => 'anthropic'], ['IA_PROVEEDORES' => null], ['IA_PROVEEDORES' => 'gemini']] as $cambios) {
    $r = ipr_cfg(ipr_completo($cambios), $cfg);
    $esperados = ($cambios['IA_PROVEEDORES'] ?? null) === 'gemini' ? ['gemini'] : ['anthropic'];
    wa_chk('con IA_PROVEEDORES=' . var_export($cambios['IA_PROVEEDORES'], true) . ', los proveedores con sus variables puestas pero fuera de la lista no entran ni se anotan',
        ipr_nombres($r) === $esperados && $r['omitidos'] === [], $r);
}

echo "\nLo que falta o viene mal: se omite ese proveedor, con SU variable en el motivo\n";
foreach ([
    'openai sin llaves' => ['IA_OPENAI_LLAVES', 'openai'],
    'openai sin modelo' => ['IA_OPENAI_MODELO', 'openai'],
    'groq sin llaves' => ['IA_GROQ_LLAVES', 'groq'],
    'groq sin modelo' => ['IA_GROQ_MODELO', 'groq'],
    'groq sin direccion' => ['IA_GROQ_URL', 'groq'],
    'gemini sin llaves' => ['IA_GEMINI_LLAVES', 'gemini'],
    'gemini sin modelo' => ['IA_GEMINI_MODELO', 'gemini'],
] as $nombre => [$variable, $proveedor]) {
    $r = ipr_cfg(ipr_completo([$variable => null]), $cfg);
    wa_chk("$nombre: omitido con $variable en el motivo; los otros siguen, en su orden",
        ipr_nombres($r) === array_values(array_diff(['anthropic', 'openai', 'groq', 'gemini'], [$proveedor])) && count($r['omitidos']) === 1
        && str_contains((string) ipr_omitido($r, $proveedor), $variable), $r);
}
foreach (['', '   ', '# pendiente', '""'] as $vacio) {
    $r = ipr_cfg(ipr_completo(['IA_OPENAI_LLAVES' => $vacio, 'IA_GROQ_MODELO' => $vacio]), $cfg);
    wa_chk('llaves o modelo escritos vacios (' . var_export($vacio, true) . ') cuentan como faltantes',
        ipr_nombres($r) === ['anthropic', 'gemini'] && str_contains((string) ipr_omitido($r, 'openai'), 'IA_OPENAI_LLAVES') && str_contains((string) ipr_omitido($r, 'groq'), 'IA_GROQ_MODELO'), $r);
}
$r = ipr_cfg(ipr_completo(['IA_OPENAI_LLAVES' => null, 'IA_OPENAI_MODELO' => null]), $cfg);
wa_chk('si faltan las llaves y el modelo, el motivo nombra las dos variables',
    str_contains((string) ipr_omitido($r, 'openai'), 'IA_OPENAI_LLAVES') && str_contains((string) ipr_omitido($r, 'openai'), 'IA_OPENAI_MODELO'), $r);
$r = ipr_cfg(['IA_PROVEEDORES' => 'anthropic,openai', 'ANTHROPIC_API_KEYS' => K1, 'IA_OPENAI_LLAVES' => K2], $cfg);
wa_chk('un proveedor al que no le queda nada (openai solo con llaves) se omite y anthropic sigue', ipr_nombres($r) === ['anthropic'] && ipr_omitido($r, 'openai') !== null, $r);

echo "\nLos modelos\n";
foreach ([
    'gemini con models/x:y' => ['IA_GEMINI_MODELO', 'models/x:y', 'gemini'],
    'gemini con una barra' => ['IA_GEMINI_MODELO', 'a/b', 'gemini'],
    'gemini con dos puntos' => ['IA_GEMINI_MODELO', 'a:b', 'gemini'],
    'gemini con espacio' => ['IA_GEMINI_MODELO', 'gemini x', 'gemini'],
    'gemini que empieza por punto' => ['IA_GEMINI_MODELO', '.x', 'gemini'],
    'gemini que empieza por guion' => ['IA_GEMINI_MODELO', '-x', 'gemini'],
    'gemini de 101 caracteres' => ['IA_GEMINI_MODELO', str_repeat('a', 101), 'gemini'],
    'gemini con un salto de linea dentro' => ['IA_GEMINI_MODELO', "a\nb", 'gemini'],
    'gemini con ../' => ['IA_GEMINI_MODELO', '..%2f', 'gemini'],
    'openai con espacio' => ['IA_OPENAI_MODELO', 'gpt x', 'openai'],
    'openai con punto y coma' => ['IA_OPENAI_MODELO', 'gpt;x', 'openai'],
    'openai que empieza por barra' => ['IA_OPENAI_MODELO', '/x', 'openai'],
    'openai con comillas dentro' => ['IA_OPENAI_MODELO', 'a"b', 'openai'],
    'openai de 101 caracteres' => ['IA_OPENAI_MODELO', str_repeat('a', 101), 'openai'],
    'openai con un salto de linea dentro' => ['IA_OPENAI_MODELO', "a\nb", 'openai'],
    'groq con una llave de corchete' => ['IA_GROQ_MODELO', 'a{b', 'groq'],
] as $nombre => [$variable, $valor, $proveedor]) {
    $r = ipr_cfg(ipr_completo([$variable => $valor]), $cfg);
    wa_chk("$nombre: omitido, con $variable en el motivo", ipr_spec($r, $proveedor) === null && str_contains((string) ipr_omitido($r, $proveedor), $variable), $r);
}
foreach ([
    'openai con barra (meta/...)' => ['IA_OPENAI_MODELO', 'meta/llama-3.1-70b-instruct', 'openai', 'meta/llama-3.1-70b-instruct'],
    'openai con dos puntos (llama3:8b)' => ['IA_OPENAI_MODELO', 'llama3:8b', 'openai', 'llama3:8b'],
    'openai con punto, guion y guion bajo' => ['IA_OPENAI_MODELO', 'gpt-4.1_mini.2', 'openai', 'gpt-4.1_mini.2'],
    'openai de 100 caracteres' => ['IA_OPENAI_MODELO', str_repeat('a', 100), 'openai', str_repeat('a', 100)],
    'openai entre comillas' => ['IA_OPENAI_MODELO', '"modelo-con-comillas"', 'openai', 'modelo-con-comillas'],
    'openai con un comentario al final' => ['IA_OPENAI_MODELO', 'modelo-x # el barato', 'openai', 'modelo-x'],
    'gemini con punto, guion y guion bajo' => ['IA_GEMINI_MODELO', 'gemini-2.5-flash.lite_1', 'gemini', 'gemini-2.5-flash.lite_1'],
    'gemini de 100 caracteres' => ['IA_GEMINI_MODELO', str_repeat('b', 100), 'gemini', str_repeat('b', 100)],
] as $nombre => [$variable, $valor, $proveedor, $esperado]) {
    $r = ipr_cfg(ipr_completo([$variable => $valor]), $cfg);
    wa_chk("$nombre: vale, y el modelo queda limpio", (ipr_spec($r, $proveedor)['modelo'] ?? null) === $esperado, $r);
}

echo "\nLas direcciones de los proveedores compatibles\n";
$grande = 'https://ejemplo.com/' . str_repeat('a', 280);
foreach ([
    'https://api.groq.com/openai/v1/chat/completions', 'http://localhost:8000/v1/chat/completions', 'http://127.0.0.1:8000/x', 'http://[::1]:8000/x',
    'HTTPS://API.GROQ.COM/v1/x', 'http://LOCALHOST/x', 'https://ejemplo.com', 'https://ejemplo.com:8443/v1/chat/completions?api-version=1',
    'https://ejemplo.com/a%20b', 'https://mi-servidor_interno/v1/x', $grande,
] as $url) {
    $r = ipr_cfg(ipr_completo(['IA_GROQ_URL' => $url]), $cfg);
    wa_chk('valida: ' . substr($url, 0, 60) . (strlen($url) > 60 ? '… (' . strlen($url) . ' caracteres)' : ''), (ipr_spec($r, 'groq')['url'] ?? null) === $url && ipr_omitido($r, 'groq') === null, $r);
}
foreach ([
    'http://ejemplo.com/x', 'http://localhost.ejemplo.com/x', 'http://127.0.0.1.ejemplo.com/x', 'http://localhost@ejemplo.com/x', 'http://0.0.0.0:8000/x', 'http://[::2]:8000/x',
    'https://usuario:' . K1 . '@ejemplo.com/x', 'https://usuario@ejemplo.com/x', 'https://@ejemplo.com/x',
    'ftp://ejemplo.com/x', 'file:///etc/passwd', '//ejemplo.com/x', 'ejemplo.com/x', 'https://ejemplo.com/con espacio', "https://ejemplo.com/con\ttab",
    'https://ejemplo.com/' . str_repeat('a', 300), $grande . 'a', 'javascript:alert(1)', 'https://', 'https:///x', 'https://ejemplo.com:99999/x',
    "https://ejemplo.com/\x01x", 'https://ejemplo.com/ñ', 'https://exa\\mple.com/x', 'https://-ejemplo.com/x', '', '   ', '# nada',
] as $url) {
    $r = ipr_cfg(ipr_completo(['IA_GROQ_URL' => $url]), $cfg);
    wa_chk('invalida: ' . substr(str_replace(["\t", "\x01"], ['\t', '\x01'], $url), 0, 50) . (strlen($url) > 50 ? '… (' . strlen($url) . ' caracteres)' : ''),
        ipr_spec($r, 'groq') === null && str_contains((string) ipr_omitido($r, 'groq'), 'IA_GROQ_URL') && count($r['omitidos']) === 1, $r);
}
$r = ipr_cfg(ipr_completo(['IA_OPENAI_URL' => 'https://mi-proxy.ejemplo.com/v1/chat/completions']), $cfg);
wa_chk('IA_OPENAI_URL valida manda sobre la integrada', ipr_spec($r, 'openai')['url'] === 'https://mi-proxy.ejemplo.com/v1/chat/completions', $r);
$r = ipr_cfg(ipr_completo(['IA_OPENAI_URL' => 'http://ejemplo.com/x']), $cfg);
wa_chk('IA_OPENAI_URL invalida omite a openai: no cae a la integrada', ipr_spec($r, 'openai') === null && str_contains((string) ipr_omitido($r, 'openai'), 'IA_OPENAI_URL'), $r);
foreach (['', '   ', '# la de siempre'] as $vacia) {
    $r = ipr_cfg(ipr_completo(['IA_OPENAI_URL' => $vacia]), $cfg);
    wa_chk('IA_OPENAI_URL escrita vacia (' . var_export($vacia, true) . ') es como no ponerla: la integrada', ipr_spec($r, 'openai')['url'] === IaProveedores::URL_OPENAI, $r);
}
wa_chk('URL_OPENAI es la de chat/completions de OpenAI', IaProveedores::URL_OPENAI === 'https://api.openai.com/v1/chat/completions');
$r = ipr_cfg(ipr_completo(['IA_GEMINI_URL' => 'http://ejemplo.com/x']), $cfg);
wa_chk('gemini no usa direccion: la variable, buena o mala, no le importa y su url es null', ipr_spec($r, 'gemini')['url'] === null && ipr_omitido($r, 'gemini') === null, $r);

echo "\nIA_<NOMBRE>_PDF\n";
wa_chk('la tabla de defectos (openai lee PDF: Chat Completions acepta PDF como parte file)', IaProveedores::PDF_POR_DEFECTO === ['anthropic' => true, 'gemini' => true, 'openai' => true]);
foreach (['si', 'sí', 'SI', 'Sí', 'SÍ', 'true', 'TRUE', '1', 'on', 'On', 'yes', 'Yes', ' si ', '"si"', 'si # lee pdf'] as $v) {
    wa_chk('IA_GROQ_PDF=' . var_export($v, true) . ' (groq no lee por defecto): lee PDF', ipr_spec(ipr_cfg(ipr_completo(['IA_GROQ_PDF' => $v]), $cfg), 'groq')['pdf'] === true);
}
foreach (['no', 'NO', 'false', 'False', '0', 'off', 'OFF', ' no ', '"no"'] as $v) {
    wa_chk('IA_GEMINI_PDF=' . var_export($v, true) . ' (gemini lee por defecto): no lee PDF', ipr_spec(ipr_cfg(ipr_completo(['IA_GEMINI_PDF' => $v]), $cfg), 'gemini')['pdf'] === false);
}
foreach (['', 'quiza', '2', 'talvez', 'sí.', '# si', 'si no', 'ssi'] as $basura) {
    $r = ipr_cfg(ipr_completo(['IA_GROQ_PDF' => $basura, 'IA_GEMINI_PDF' => $basura, 'IA_OPENAI_PDF' => $basura]), $cfg);
    wa_chk('IA_*_PDF=' . var_export($basura, true) . ' (basura o vacio): los defectos de la tabla, gemini y openai si, groq no',
        ipr_spec($r, 'gemini')['pdf'] === true && ipr_spec($r, 'openai')['pdf'] === true && ipr_spec($r, 'groq')['pdf'] === false, $r);
}
wa_chk('openai con IA_OPENAI_PDF=si lee PDF', ipr_spec(ipr_cfg(ipr_completo(['IA_OPENAI_PDF' => 'si']), $cfg), 'openai')['pdf'] === true);
foreach (['no', 'NO', 'false', '0', 'off'] as $v) {
    wa_chk('IA_OPENAI_PDF=' . var_export($v, true) . ' apaga el PDF de openai (lo lee por defecto)', ipr_spec(ipr_cfg(ipr_completo(['IA_OPENAI_PDF' => $v]), $cfg), 'openai')['pdf'] === false);
}

echo "\nLa lista que se da a mano (la herramienta de prueba mide un proveedor que aun no esta en la cadena)\n";
$r = ipr_cfg(ipr_completo(['IA_PROVEEDORES' => 'anthropic']), $cfg, ['openai']);
wa_chk('$nombres manda sobre IA_PROVEEDORES', ipr_nombres($r) === ['openai'] && $r['omitidos'] === [], $r);
$r = ipr_cfg(ipr_completo(['IA_PROVEEDORES' => null]), $cfg, ['gemini', 'anthropic']);
wa_chk('...en el orden dado, aunque IA_PROVEEDORES ni este', ipr_nombres($r) === ['gemini', 'anthropic'], $r);
$r = ipr_cfg(ipr_completo(), $cfg, ['OpenAI', ' Gemini ', 'openai', 'lectura', 'open-ai', 5, null]);
wa_chk('...con las mismas reglas de nombres: minusculas, sin repetir, reservados y raros omitidos, lo que no es texto ignorado',
    ipr_nombres($r) === ['openai', 'gemini'] && ipr_omitido($r, 'lectura') !== null && ipr_omitido($r, 'open-ai') !== null && count($r['omitidos']) === 2, $r);
wa_chk('una lista dada vacia es ninguno (no vuelve a anthropic)', ipr_cfg(ipr_completo(), $cfg, []) === ['proveedores' => [], 'omitidos' => []]);

echo "\nValores que no son texto\n";
foreach ([null, [], ['x'], 5, 5.5, true, false, new stdClass()] as $raro) {
    $nombreRaro = is_object($raro) ? 'un objeto' : json_encode($raro);
    $enteras = ['IA_PROVEEDORES' => $raro, 'ANTHROPIC_API_KEY' => $raro, 'ANTHROPIC_API_KEYS' => $raro, 'IA_OPENAI_LLAVES' => $raro, 'IA_OPENAI_MODELO' => $raro, 'IA_OPENAI_URL' => $raro, 'IA_OPENAI_PDF' => $raro];
    $conLista = ['IA_PROVEEDORES' => 'anthropic,openai,groq,gemini'] + array_fill_keys(['ANTHROPIC_API_KEY', 'ANTHROPIC_API_KEYS', 'IA_OPENAI_LLAVES', 'IA_OPENAI_MODELO', 'IA_OPENAI_URL', 'IA_OPENAI_PDF', 'IA_GROQ_LLAVES', 'IA_GROQ_MODELO', 'IA_GROQ_URL', 'IA_GROQ_PDF', 'IA_GEMINI_LLAVES', 'IA_GEMINI_MODELO', 'IA_GEMINI_PDF'], $raro);
    foreach (['en todas las variables' => $enteras, 'con la lista bien y lo demas raro' => $conLista] as $donde => $env) {
        [$res, $excepcion, $log] = wa_con_log(static fn (): array => ipr_cfg($env, $cfg));
        wa_chk("un valor $nombreRaro $donde no lanza, devuelve las dos listas y no escribe al log",
            $excepcion === null && is_array($res['proveedores'] ?? null) && is_array($res['omitidos'] ?? null) && $log === '', $excepcion === null ? $res : get_class($excepcion) . ': ' . $excepcion->getMessage());
    }
}
[$res, $excepcion, $log] = wa_con_log(static fn (): array => ipr_cfg(ipr_completo(), $cfg));
wa_chk('una configuracion normal tampoco escribe al log (lo anota quien la usa)', $excepcion === null && $log === '');

echo "\nentornoActual(): lo que se lee del entorno\n";
$antes = [getenv('IA_PROVEEDORES'), array_key_exists('IA_PROVEEDORES', $_ENV)];
$env = ipr_con_entorno(
    ['IA_PROVEEDORES' => 'anthropic,openai', 'ANTHROPIC_API_KEYS' => K1, 'IA_OPENAI_LLAVES' => K2, 'IA_OPENAI_MODELO' => 'modelo-openai-x', 'IA_OPENAI_PDF' => '0', 'IA_GEMINI_LLAVES' => K3, 'IA_GEMINI_MODELO' => 'g'],
    ['IA_OPENAI_URL' => 'https://mi-proxy.ejemplo.com/v1/chat/completions'],
    static fn (): array => IaProveedores::entornoActual()
);
wa_chk('lee IA_PROVEEDORES y las llaves de anthropic', ($env['IA_PROVEEDORES'] ?? null) === 'anthropic,openai' && ($env['ANTHROPIC_API_KEYS'] ?? null) === K1, $env);
wa_chk('lee las variables de cada proveedor de la lista', ($env['IA_OPENAI_LLAVES'] ?? null) === K2 && ($env['IA_OPENAI_MODELO'] ?? null) === 'modelo-openai-x', $env);
wa_chk('un IA_X_PDF=0 llega como "0", no como vacio', ($env['IA_OPENAI_PDF'] ?? null) === '0', $env);
wa_chk('lo que solo esta en $_ENV tambien se lee', ($env['IA_OPENAI_URL'] ?? null) === 'https://mi-proxy.ejemplo.com/v1/chat/completions', $env);
wa_chk('las variables de un proveedor que no esta en la lista no se leen', !array_key_exists('IA_GEMINI_LLAVES', $env) && !array_key_exists('IA_GEMINI_MODELO', $env), $env);
wa_chk('las que no estan puestas no aparecen', !array_key_exists('ANTHROPIC_API_KEY', $env), $env);
$r = ipr_cfg($env, $cfg);
wa_chk('...y con eso configuracion() arma anthropic y openai', ipr_nombres($r) === ['anthropic', 'openai'] && ipr_spec($r, 'openai')['pdf'] === false && ipr_spec($r, 'openai')['url'] === 'https://mi-proxy.ejemplo.com/v1/chat/completions', $r);
wa_chk('al terminar el entorno quedo como estaba', [getenv('IA_PROVEEDORES'), array_key_exists('IA_PROVEEDORES', $_ENV)] === $antes);
$env = ipr_con_entorno(['IA_PROVEEDORES' => 'anthropic', 'IA_GEMINI_LLAVES' => K3, 'IA_GEMINI_MODELO' => 'g'], [], static fn (): array => IaProveedores::entornoActual(['gemini']));
wa_chk('con una lista dada, IA_PROVEEDORES no se lee y se leen las variables de esos proveedores', !array_key_exists('IA_PROVEEDORES', $env) && ($env['IA_GEMINI_LLAVES'] ?? null) === K3 && !array_key_exists('ANTHROPIC_API_KEYS', $env), $env);
$env = ipr_con_entorno(['IA_PROVEEDORES' => 'lectura,open-ai', 'ANTHROPIC_API_KEYS' => K1, 'IA_LECTURA_LLAVES' => K2], [], static fn (): array => IaProveedores::entornoActual());
wa_chk('si ningun nombre vale, solo se lee IA_PROVEEDORES', array_keys($env) === ['IA_PROVEEDORES'], $env);
$env = ipr_con_entorno(['ANTHROPIC_API_KEY' => K1], [], static fn (): array => IaProveedores::entornoActual());
wa_chk('sin IA_PROVEEDORES se leen las dos variables de anthropic', ($env['ANTHROPIC_API_KEY'] ?? null) === K1 && !array_key_exists('IA_PROVEEDORES', $env), $env);
$env = ipr_con_entorno([], [], static fn (): array => IaProveedores::entornoActual());
wa_chk('sin nada puesto no hay nada que leer', $env === [], $env);

echo "\nconstruir(): de una especificacion a su adaptador\n";
$pedido = LecturaFactura::pedidoNeutro('image/jpeg', "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 40), '130000001');
$specAnthropic = ['nombre' => 'anthropic', 'adaptador' => 'anthropic', 'llaves' => [K2], 'modelo' => 'claude-sonnet-5-5', 'url' => null, 'pdf' => true];
$ll = [];
$p = IaProveedores::construir($specAnthropic, $cfg, ipr_transporte([ipr_ok()], $ll));
wa_chk('anthropic: un IaProveedorAnthropic', $p instanceof IaProveedorAnthropic && $p instanceof IaProveedor && $p->nombre() === 'anthropic');
wa_chk('el modelo es el de la especificacion, no el de la configuracion de la lectura', $p->modelo() === 'claude-sonnet-5-5' && $cfg['modelo'] === 'claude-opus-5-5', $p->modelo());
wa_chk('tieneLlaves sigue a la especificacion', $p->tieneLlaves() === true && IaProveedores::construir(['llaves' => []] + $specAnthropic, $cfg)->tieneLlaves() === false);
[$r, $excepcion, $log] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
wa_chk('leer() usa la llave, el modelo y el transporte que se dieron',
    $excepcion === null && ($r['ok'] ?? null) === true && $ll[0]['clave'] === K2 && (json_decode($ll[0]['json'], true)['model'] ?? null) === 'claude-sonnet-5-5', $r);
$ll = [];
$p = IaProveedores::construir($specAnthropic, LecturaFactura::configuracion(['IA_LECTURA_FALLBACKS' => '0', 'IA_LECTURA_ESFUERZO' => 'high']), ipr_transporte([ipr_ok()], $ll));
wa_con_log(static fn (): array => $p->leer($pedido, 20));
$cuerpoEnviado = json_decode($ll[0]['json'] ?? '[]', true);
wa_chk('el esfuerzo y los fallbacks siguen siendo los de la configuracion de la lectura', ($cuerpoEnviado['output_config']['effort'] ?? null) === 'high' && !array_key_exists('fallbacks', $cuerpoEnviado) && $ll[0]['extra'] === [], $cuerpoEnviado);
$tiempos = [0.0, 0.0, 19.0];
$reloj = static function () use (&$tiempos): float {
    return (float) (array_shift($tiempos) ?? 1000.0);
};
$ll = [];
$p = IaProveedores::construir(['llaves' => [K1, K2]] + $specAnthropic, $cfg, ipr_transporte([ipr_err(500)], $ll), $reloj);
[$r] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
wa_chk('el reloj que se da es el que cuenta el tiempo: a la segunda llave no queda tiempo y solo se probo la primera',
    ($r['ok'] ?? null) === false && ($r['codigo'] ?? null) === 'SIN_TIEMPO' && count($ll) === 1, $r);

echo "\nconstruir(): el adaptador de Gemini\n";
$specGemini = ['nombre' => 'gemini', 'adaptador' => 'gemini', 'llaves' => [K1, K2], 'modelo' => 'gemini-3.5-flash-lite', 'url' => null, 'pdf' => true];
$ll = [];
$p = IaProveedores::construir($specGemini, $cfg, ipr_transporte([ipr_ok_gemini()], $ll));
wa_chk('gemini: un IaProveedorGemini con el nombre, el modelo y el PDF de la especificacion',
    $p instanceof IaProveedorGemini && $p instanceof IaProveedor && $p->nombre() === 'gemini' && $p->modelo() === 'gemini-3.5-flash-lite' && $p->leePdf() === true && $p->tieneLlaves() === true);
[$r] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
$enviado = json_decode($ll[0]['json'] ?? 'null', true);
wa_chk('leer() usa la primera llave y el transporte que se dieron, con el dialecto de Gemini y el modelo de la especificacion',
    ($r['ok'] ?? null) === true && $r['texto'] === '{"a":1}' && $r['entrada'] === 9 && $r['salida'] === 6 && $ll[0]['clave'] === K1
    && ($enviado['generationConfig']['maxOutputTokens'] ?? null) === 8000 && ($enviado['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'MINIMAL'
    && ($enviado['store'] ?? null) === false && isset($enviado['systemInstruction']['parts'][0]['text']) && !array_key_exists('model', $enviado), [$r, $enviado]);
wa_chk('el PDF de la especificacion manda: pdf false no lee PDF', IaProveedores::construir(['pdf' => false] + $specGemini, $cfg, ipr_transporte([], $ll))->leePdf() === false);
wa_chk('sin llaves en la especificacion: tieneLlaves es false', IaProveedores::construir(['llaves' => []] + $specGemini, $cfg, ipr_transporte([], $ll))->tieneLlaves() === false);
wa_chk('el modelo de la especificacion llega al adaptador: otro modelo, otro nivel de pensamiento',
    IaProveedores::construir(['modelo' => 'gemini-4-hydrogen'] + $specGemini, $cfg, ipr_transporte([], $ll))->modelo() === 'gemini-4-hydrogen');
wa_chk('sin transporte de prueba y sin modelo no hay a donde mandar (la direccion lleva el modelo): null, sin lanzar',
    IaProveedores::construir(['modelo' => ''] + $specGemini, $cfg) === null && IaProveedores::construir(['modelo' => null] + $specGemini, $cfg) === null);
wa_chk('...pero con un transporte de prueba el modelo no hace falta para armarlo', IaProveedores::construir(['modelo' => ''] + $specGemini, $cfg, ipr_transporte([], $ll)) instanceof IaProveedorGemini);
// El transporte de verdad: sin $transporte se arma el de cURL con la direccion del modelo y las cabeceras de Gemini. No se
// llama (saldria a la red de Google): se mira lo que lleva armado.
$p = IaProveedores::construir($specGemini, $cfg);
$cliente = (new ReflectionProperty(IaProveedorGemini::class, 'cliente'))->getValue($p);
$estatico = (new ReflectionFunction((new ReflectionProperty(IaClienteLlaves::class, 'transporte'))->getValue($cliente)))->getStaticVariables();
wa_chk('sin transporte se arma el de cURL con la direccion de generateContent de ese modelo y las cabeceras de Gemini (la llave en x-goog-api-key)',
    $p instanceof IaProveedorGemini && ($estatico['url'] ?? null) === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent'
    && ($estatico['cabecerasDe'] ?? null) === [IaProveedorGemini::class, 'cabeceras'], $estatico);
wa_chk('...y esa direccion no lleva la llave ni «key=»', !str_contains((string) ($estatico['url'] ?? ''), K1) && !str_contains((string) ($estatico['url'] ?? ''), 'key=') && !str_contains((string) ($estatico['url'] ?? ''), '?'));
$estaticoOtro = (new ReflectionFunction((new ReflectionProperty(IaClienteLlaves::class, 'transporte'))->getValue((new ReflectionProperty(IaProveedorGemini::class, 'cliente'))->getValue(IaProveedores::construir(['modelo' => 'gemini-4-hydrogen'] + $specGemini, $cfg)))))->getStaticVariables();
wa_chk('la direccion sigue al modelo de la especificacion: gemini-4-hydrogen da la suya', ($estaticoOtro['url'] ?? null) === IaProveedorGemini::BASE . 'gemini-4-hydrogen:generateContent', $estaticoOtro);
$tiempos = [0.0, 0.0, 19.0];
$reloj = static function () use (&$tiempos): float {
    return (float) (array_shift($tiempos) ?? 1000.0);
};
$ll = [];
$p = IaProveedores::construir($specGemini, $cfg, ipr_transporte([ipr_err(500)], $ll), $reloj);
[$r] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
wa_chk('el reloj que se da es el que cuenta el tiempo tambien en el adaptador de Gemini: a la segunda llave no queda tiempo',
    ($r['ok'] ?? null) === false && ($r['codigo'] ?? null) === 'SIN_TIEMPO' && count($ll) === 1, $r);
$ll = [];
$p = IaProveedores::construir($specGemini, $cfg, ipr_transporte([ipr_err(500), ipr_err(500)], $ll));
[$r, , $logGemini] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
wa_chk('el cliente de llaves de gemini lleva su nombre: el error y el log dicen gemini, y probo las dos llaves en orden',
    ($r['ok'] ?? null) === false && str_contains((string) ($r['error'] ?? ''), 'gemini') && str_contains($logGemini, 'gemini') && array_column($ll, 'clave') === [K1, K2], [$r, $logGemini]);
wa_chk('...y ni el error ni el log llevan una llave', !str_contains(json_encode($r), 'clave-falsa') && !str_contains($logGemini, 'clave-falsa'));

echo "\nconstruir(): el adaptador compatible (openai y los demas)\n";
$specOpenai = ['nombre' => 'openai', 'adaptador' => 'compatible', 'llaves' => [K1, K2], 'modelo' => 'gpt-6-luna', 'url' => IaProveedores::URL_OPENAI, 'pdf' => true];
$specGroq = ['nombre' => 'groq', 'adaptador' => 'compatible', 'llaves' => [K3], 'modelo' => 'llama-4-vision', 'url' => 'https://api.groq.com/openai/v1/chat/completions', 'pdf' => false];
$ll = [];
$p = IaProveedores::construir($specOpenai, $cfg, ipr_transporte([ipr_ok_chat()], $ll));
wa_chk('openai: un IaProveedorCompatible con el nombre, el modelo y el PDF de la especificacion',
    $p instanceof IaProveedorCompatible && $p instanceof IaProveedor && $p->nombre() === 'openai' && $p->modelo() === 'gpt-6-luna' && $p->leePdf() === true && $p->tieneLlaves() === true);
[$r] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
$enviado = json_decode($ll[0]['json'] ?? 'null', true);
wa_chk('leer() usa la primera llave, el modelo y el transporte que se dieron, con el dialecto de openai',
    ($r['ok'] ?? null) === true && $r['texto'] === '{"a":1}' && $r['entrada'] === 9 && $r['salida'] === 4 && $ll[0]['clave'] === K1
    && ($enviado['model'] ?? null) === 'gpt-6-luna' && ($enviado['max_completion_tokens'] ?? null) === 8000 && ($enviado['messages'][0]['role'] ?? null) === 'developer', [$r, $enviado]);
$ll = [];
$p = IaProveedores::construir($specGroq, $cfg, ipr_transporte([ipr_ok_chat()], $ll));
wa_chk('groq con su direccion: tambien un IaProveedorCompatible, que no lee PDF', $p instanceof IaProveedorCompatible && $p->nombre() === 'groq' && $p->modelo() === 'llama-4-vision' && $p->leePdf() === false);
wa_con_log(static fn (): array => $p->leer($pedido, 20));
$enviado = json_decode($ll[0]['json'] ?? 'null', true);
wa_chk('...y habla el dialecto comun: max_tokens, rol system y sin store', ($enviado['max_tokens'] ?? null) === 8000 && ($enviado['messages'][0]['role'] ?? null) === 'system' && !array_key_exists('store', $enviado) && $ll[0]['clave'] === K3, $enviado);
wa_chk('el PDF de la especificacion manda: pdf false no lee PDF, aunque sea openai', IaProveedores::construir(['pdf' => false] + $specOpenai, $cfg, ipr_transporte([], $ll))->leePdf() === false);
wa_chk('sin llaves en la especificacion: tieneLlaves es false', IaProveedores::construir(['llaves' => []] + $specOpenai, $cfg, ipr_transporte([], $ll))->tieneLlaves() === false);
wa_chk('sin transporte de prueba y sin direccion no hay a donde mandar: null, sin lanzar', IaProveedores::construir(['url' => null] + $specGroq, $cfg) === null && IaProveedores::construir(['url' => ''] + $specGroq, $cfg) === null && IaProveedores::construir(['nombre' => 'x', 'adaptador' => 'compatible', 'llaves' => [K1], 'modelo' => 'm'], $cfg) === null);
wa_chk('...pero con un transporte de prueba la direccion no hace falta', IaProveedores::construir(['url' => null] + $specGroq, $cfg, ipr_transporte([], $ll)) instanceof IaProveedorCompatible);
// El transporte de verdad: sin $transporte se arma el de cURL con la direccion de la especificacion (un puerto cerrado de esta maquina falla al instante, sin salir a la red).
$p = IaProveedores::construir(['url' => 'http://127.0.0.1:1/chat/completions', 'llaves' => [K1]] + $specGroq, $cfg);
[$r] = wa_con_log(static fn (): array => $p->leer($pedido, 5));
wa_chk('sin transporte se usa cURL con la direccion de la especificacion: un puerto cerrado da FALLARON_TODAS con status 0',
    $p instanceof IaProveedorCompatible && ($r['ok'] ?? null) === false && ($r['codigo'] ?? null) === 'FALLARON_TODAS' && ($r['status'] ?? null) === 0, $r);
$tiempos = [0.0, 0.0, 19.0];
$reloj = static function () use (&$tiempos): float {
    return (float) (array_shift($tiempos) ?? 1000.0);
};
$ll = [];
$p = IaProveedores::construir(['llaves' => [K1, K2]] + $specOpenai, $cfg, ipr_transporte([ipr_err(500)], $ll), $reloj);
[$r] = wa_con_log(static fn (): array => $p->leer($pedido, 20));
wa_chk('el reloj que se da es el que cuenta el tiempo tambien en el adaptador compatible: a la segunda llave no queda tiempo',
    ($r['ok'] ?? null) === false && ($r['codigo'] ?? null) === 'SIN_TIEMPO' && count($ll) === 1, $r);
wa_chk('un adaptador que no existe, vacio o sin especificacion: null, sin lanzar', IaProveedores::construir(['adaptador' => 'otro'], $cfg) === null && IaProveedores::construir(['adaptador' => ''], $cfg) === null && IaProveedores::construir([], $cfg) === null);

echo "\nnombreValido(): las mismas reglas de nombre que IA_PROVEEDORES (la herramienta de prueba lo usa para --proveedor)\n";
foreach (['openai', 'OpenAI', ' groq ', 'anthropic', 'gemini', 'a', 'a_b9', '9', str_repeat('a', 30)] as $v) {
    wa_chk('nombreValido(' . var_export($v, true) . ') = true', IaProveedores::nombreValido($v) === true);
}
foreach (['', '   ', 'open-ai', 'open ai', "a\nb", 'lectura', 'LECTURA', ' Lectura ', str_repeat('a', 31), 'ñandu', 'a.b', 'a/b', 'a,b'] as $v) {
    wa_chk('nombreValido(' . var_export($v, true) . ') = false', IaProveedores::nombreValido($v) === false);
}

echo "\nNingun motivo de omision lleva una llave\n";
$conLlave = array_values(array_filter($MOTIVOS, static fn (string $m): bool => str_contains($m, 'clave-falsa')));
wa_chk('en los ' . count($MOTIVOS) . ' motivos que produjo esta suite no aparece ninguna llave (ni la de una direccion con usuario y clave)', $MOTIVOS !== [] && $conLlave === [], $conLlave);

wa_fin();
