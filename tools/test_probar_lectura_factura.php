<?php
/**
 * test_probar_lectura_factura.php — La herramienta de prueba de la lectura de facturas por foto
 * (tools/probar_lectura_factura.php). Sin red: el envio a Anthropic se reemplaza por un transporte falso, los archivos
 * son de mentira (solo importan sus primeros bytes) y la herramienta no carga el .env ni mira el entorno cuando se le
 * da un cliente: esta prueba no depende de las llaves de quien la corre ni las toca.
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md): antes de abrir la funcion a ninguna empresa, el usuario la
 * corre con ~20 facturas REALES y sus propias llaves para medir si algun dato aceptado sale mal, cuanto cuesta y cuanto
 * tarda; y para comparar Opus 5.5, Sonnet 5.5 y Haiku 5.5. Esta prueba fija que la herramienta:
 *   - no manda nada sin saber que archivos son (por contenido), sin pasarse del tope del servidor y sin pasar de --max;
 *   - usa el modelo, el esfuerzo y los fallbacks que se le piden (y rechaza lo que no existe sin gastar una llamada);
 *   - cuenta tokens, costo estimado y tiempo, y con --esperado marca cada dato como bien, mal o sin dato;
 *   - sale con 1 si algun dato ACEPTADO (valido con confianza alta o media) esta mal: es el criterio de aceptacion;
 *   - no imprime nunca una llave ni el contenido del archivo.
 *
 * Uso:
 *   php tools/test_probar_lectura_factura.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/probar_lectura_factura.php';

const PLT_K1 = 'clave-falsa-uno-AAAA1111';
const PLT_K2 = 'clave-falsa-dos-BBBB2222';

/** Lo que el modelo devuelve para una factura E31 sana; $cambios pisa claves de primer nivel. */
function plt_modelo(array $cambios = []): array
{
    $dato = static fn ($valor, string $conf = 'alta'): array => ['valor' => $valor, 'confianza' => $conf];
    return array_replace([
        'es_comprobante_fiscal' => true, 'motivo_no_comprobante' => null,
        'nombre_proveedor' => 'Acme Comercial S.R.L.', 'moneda' => 'DOP',
        'rnc_proveedor' => $dato('131-23456-7'), 'ncf' => $dato('e31-0000000123'), 'fecha' => $dato('2026-12-10'),
        'subtotal' => $dato(1000), 'itbis' => $dato(180), 'otros_cargos' => $dato(0), 'total' => $dato(1180),
        'bien_servicio' => $dato(2),
    ], $cambios);
}

/** Respuesta 200 de Anthropic con ese JSON del modelo. */
function plt_ok(?array $json = null): array
{
    return ['status' => 200, 'error' => '', 'body' => json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode($json ?? plt_modelo(), JSON_UNESCAPED_UNICODE)]],
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 340],
    ])];
}

/** Un cliente real de Anthropic con un transporte que contesta el guion y anota cada llamada. */
function plt_cliente(array $guion, array &$llamadas, array $claves = [PLT_K1]): AnthropicClient
{
    $transporte = static function (string $clave, string $json, int $timeoutSeg, array $extra = []) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => json_decode($json, true), 'extra' => $extra];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
    return new AnthropicClient($claves, $transporte);
}

/** Corre la herramienta: [codigo de salida, lo que imprimio, lo que dejo en el error_log]. */
function plt_correr(array $argv, ?AnthropicClient $cliente): array
{
    [$res, $excepcion, $log] = wa_con_log(static function () use ($argv, $cliente): array {
        ob_start();
        try {
            $codigo = plf_principal($argv, $cliente);
        } finally {
            $salida = (string) ob_get_clean();
        }
        return [$codigo, $salida];
    });
    if ($excepcion !== null) {
        wa_chk('la herramienta no lanza excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
        return [-1, '', $log];
    }
    return [$res[0], $res[1], $log];
}

// Una carpeta de mentira: dos archivos que se leen, uno por extension que no es, uno que se llama .jpg y es texto, y
// uno que pasa del tope del servidor.
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'plf_' . bin2hex(random_bytes(4));
mkdir($dir);
$jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00" . str_repeat("\x01", 40);
$pdf = "%PDF-1.4\n" . str_repeat('x', 40);
file_put_contents($dir . '/a_factura.jpg', $jpeg);
file_put_contents($dir . '/b_factura.pdf', $pdf);
file_put_contents($dir . '/c_notas.txt', 'esto no es una factura');
file_put_contents($dir . '/d_falsa.jpg', 'esto es un texto y no una foto, aunque se llame .jpg');
file_put_contents($dir . '/e_grande.png', "\x89PNG\r\n\x1A\n" . str_repeat("\x00", LecturaFactura::TOPE_BYTES));
$solo = $dir . '/a_factura.jpg';

echo "\nCosto, comparacion y archivos\n";
wa_chk('plf_costo Opus 5.5: 1M de entrada + 1M de salida = USD 24', abs((float) plf_costo('claude-opus-5-5', 1000000, 1000000) - 24.0) < 1e-9, plf_costo('claude-opus-5-5', 1000000, 1000000));
wa_chk('plf_costo Sonnet 5.5 = USD 12', abs((float) plf_costo('claude-sonnet-5-5', 1000000, 1000000) - 12.0) < 1e-9);
wa_chk('plf_costo Haiku 5.5 = USD 0.6', abs((float) plf_costo('claude-haiku-5-5', 1000000, 1000000) - 0.6) < 1e-9);
wa_chk('plf_costo con un modelo que no conoce: null (no se inventa una tarifa)', plf_costo('un-modelo-nuevo', 1000, 1000) === null);

$data = [
    'campos' => [
        'rnc_proveedor' => ['valor' => '131234567', 'confianza' => 'alta', 'valido' => true],
        'ncf' => ['valor' => 'E310000000123', 'confianza' => 'alta', 'valido' => true],
        'fecha' => ['valor' => null, 'posible' => '2026-12-10', 'confianza' => 'baja', 'valido' => true],
        'total' => ['valor' => 1180.0, 'confianza' => 'alta', 'valido' => true],
        'itbis' => ['valor' => 180.0, 'confianza' => 'media', 'valido' => true],
        'bien_servicio' => ['valor' => null, 'confianza' => 'baja', 'valido' => false, 'motivo' => 'No se pudo leer.'],
    ],
];
$cmp = plf_comparar($data, ['rnc_proveedor' => '131-23456-7', 'ncf' => 'e31-0000000123', 'fecha' => '2026-12-10', 'total' => 1180.004, 'itbis' => 181, 'bien_servicio' => 2]);
wa_chk('plf_comparar: el RNC y el NCF se comparan sin guiones ni mayusculas', $cmp['rnc_proveedor'] === 'ok' && $cmp['ncf'] === 'ok', $cmp);
wa_chk('plf_comparar: un monto que difiere menos de 0.005 es igual; uno que difiere 1 es mal', $cmp['total'] === 'ok' && $cmp['itbis'] === 'mal', $cmp);
wa_chk('plf_comparar: un dato que no se acepto (confianza baja o invalido) es sin_dato, no "mal"', $cmp['fecha'] === 'sin_dato' && $cmp['bien_servicio'] === 'sin_dato', $cmp);
wa_chk('plf_comparar: solo compara lo que viene en lo esperado', array_keys(plf_comparar($data, ['total' => 1180])) === ['total']);
wa_chk('plf_comparar: un campo que no existe en lo esperado de la lectura no rompe', plf_comparar(['campos' => []], ['total' => 1]) === ['total' => 'sin_dato']);

wa_chk('plf_archivos de una carpeta: solo fotos y PDF por extension, ordenados',
    array_map('basename', plf_archivos($dir)) === ['a_factura.jpg', 'b_factura.pdf', 'd_falsa.jpg', 'e_grande.png'], array_map('basename', plf_archivos($dir)));
wa_chk('plf_archivos de un archivo: ese archivo', array_map('basename', plf_archivos($solo)) === ['a_factura.jpg']);
wa_chk('plf_archivos de algo que no existe: nada', plf_archivos($dir . '/no_existe') === []);
wa_chk('plf_ascii pliega cada acento y signo de la tabla (la consola de Windows no decodifica UTF-8)',
    plf_ascii('áéíóúüñ ÁÉÍÓÚÜÑ ¿¡ — – “ ” ‘ ’ …') === "aeiouun AEIOUUN ?! - - \" \" ' ' ...", plf_ascii('áéíóúüñ ÁÉÍÓÚÜÑ ¿¡ — – “ ” ‘ ’ …'));
wa_chk('plf_ascii en una frase: un nombre de proveedor con acentos',
    plf_ascii('Ferretería Ñandú, S.R.L. ¿está bien? ¡Sí! Año 2026') === 'Ferreteria Nandu, S.R.L. ?esta bien? !Si! Ano 2026');
wa_chk('plf_ascii deja el ASCII como esta', plf_ascii('RNC 131-23456-7 | E310000000123 | 1180.00') === 'RNC 131-23456-7 | E310000000123 | 1180.00');

echo "\nUso y llaves (sin gastar ninguna llamada)\n";
$todo = '';
$llamadas = [];
foreach ([
    'sin argumentos' => [['x'], 'Uso'],
    'una opcion que no existe' => [['x', $solo, '--rapido'], '--rapido'],
    '--max=0' => [['x', $solo, '--max=0'], '--max'],
    '--max=abc' => [['x', $solo, '--max=abc'], '--max'],
    '--esfuerzo con un nivel que no existe' => [['x', $solo, '--esfuerzo=ultra'], 'esfuerzo'],
    '--modelo con un texto que no es un modelo' => [['x', $solo, '--modelo=mi modelo raro'], 'modelo'],
    'una ruta que no existe' => [['x', $dir . '/no_existe'], 'no existe'],
    '--esperado que no es un JSON' => [['x', $solo, '--esperado=' . $dir . '/c_notas.txt'], 'esperado'],
    '--esperado que no existe' => [['x', $solo, '--esperado=' . $dir . '/nada.json'], 'esperado'],
] as $nombre => [$argv, $texto]) {
    [$codigo, $salida, $log] = plt_correr($argv, plt_cliente([plt_ok()], $llamadas));
    $todo .= $salida . $log;
    wa_chk("$nombre: sale con 2 y lo explica", $codigo === 2 && stripos($salida, $texto) !== false, [$codigo, $salida]);
}
wa_chk('ninguno de esos casos llamo a Anthropic', $llamadas === [], $llamadas);
[$codigo, $salida] = plt_correr(['x', '--ayuda'], plt_cliente([plt_ok()], $llamadas));
wa_chk('--ayuda: sale con 0, explica las opciones y avisa que cada lectura gasta dinero', $codigo === 0 && str_contains($salida, '--esperado') && str_contains($salida, 'GASTA'), [$codigo, $salida]);
wa_chk('--ayuda tampoco llamo a Anthropic', $llamadas === [], $llamadas);

$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo], new AnthropicClient([], null));
wa_chk('sin llaves: sale con 3 y lo dice (ANTHROPIC_API_KEYS)', $codigo === 3 && str_contains($salida, 'ANTHROPIC_API_KEYS'), [$codigo, $salida]);

$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $dir, '--max=2'], plt_cliente([plt_ok(), plt_ok()], $llamadas));
wa_chk('mas archivos que --max: sale con 2, lo dice y no llama a nadie', $codigo === 2 && str_contains($salida, '--max') && $llamadas === [], [$codigo, $salida, count($llamadas)]);

echo "\nUna carpeta entera\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $dir, '--max=10'], plt_cliente([plt_ok(), plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('sale con 0 y llama dos veces (un archivo de foto y un PDF)', $codigo === 0 && count($llamadas) === 2, [$codigo, count($llamadas), $salida]);
wa_chk('la foto va como image y el PDF como document',
    ($llamadas[0]['json']['messages'][0]['content'][0]['type'] ?? null) === 'image' && ($llamadas[1]['json']['messages'][0]['content'][0]['type'] ?? null) === 'document');
wa_chk('el pedido es el de produccion: Opus 5.5, esfuerzo medium, fallbacks y su cabecera beta',
    ($llamadas[0]['json']['model'] ?? null) === 'claude-opus-5-5' && ($llamadas[0]['json']['output_config']['effort'] ?? null) === 'medium'
    && ($llamadas[0]['json']['fallbacks'] ?? null) === 'default' && $llamadas[0]['extra'] === ['anthropic-beta: server-side-fallback-2026-07-01'], $llamadas[0] ?? null);
wa_chk('por archivo muestra el nombre, los tokens, el costo estimado y el tiempo',
    str_contains($salida, 'a_factura.jpg') && str_contains($salida, 'b_factura.pdf') && str_contains($salida, '1200') && str_contains($salida, '340')
    && str_contains($salida, 'USD') && preg_match('/\d+(\.\d+)? s/', $salida) === 1, $salida);
wa_chk('muestra cada dato leido con su valor', str_contains($salida, 'rnc_proveedor') && str_contains($salida, '131234567') && str_contains($salida, 'E310000000123')
    && str_contains($salida, '2026-12-10') && str_contains($salida, '1180.00') && str_contains($salida, '180.00'), $salida);
wa_chk('muestra el cuadre y el nombre del proveedor como referencia', str_contains($salida, 'cuadra') && str_contains($salida, 'Acme Comercial S.R.L.'), $salida);
wa_chk('avisa de lo que no leyo: la extension que no es, el .jpg que es texto y el que pasa del tope',
    str_contains($salida, 'c_notas.txt') && str_contains($salida, 'd_falsa.jpg') && str_contains($salida, 'e_grande.png'), $salida);
wa_chk('termina con un resumen de totales', str_contains($salida, 'Resumen') && str_contains($salida, '2400') && str_contains($salida, '680'), $salida);

echo "\nOpciones del modelo\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--modelo=claude-sonnet-5-5', '--esfuerzo=high', '--sin-fallbacks'], plt_cliente([plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('--modelo, --esfuerzo y --sin-fallbacks cambian el pedido: ni campo fallbacks ni cabecera beta',
    $codigo === 0 && ($llamadas[0]['json']['model'] ?? null) === 'claude-sonnet-5-5' && ($llamadas[0]['json']['output_config']['effort'] ?? null) === 'high'
    && !array_key_exists('fallbacks', $llamadas[0]['json'] ?? []) && $llamadas[0]['extra'] === [], $llamadas[0] ?? null);
wa_chk('el costo se estima con la tarifa del modelo pedido (Sonnet: 1200 x 2 + 340 x 10 por millon = USD 0.0058)', str_contains($salida, '0.0058'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--modelo=un-modelo-nuevo'], plt_cliente([plt_ok()], $llamadas));
wa_chk('un modelo que no tiene tarifa en la tabla: se lee igual y el costo sale n/d', $codigo === 0 && str_contains($salida, 'n/d'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--rnc-empresa=131-23456-7'], plt_cliente([plt_ok()], $llamadas));
wa_chk('--rnc-empresa: el RNC del emisor igual al de la empresa sale invalido y el system lo lleva',
    str_contains($salida, 'RNC de tu empresa') && str_contains((string) ($llamadas[0]['json']['system'] ?? ''), '131234567'), $salida);

echo "\n--esperado: el criterio de aceptacion\n";
$esperadoBien = $dir . '/esperado_bien.json';
file_put_contents($esperadoBien, json_encode(['a_factura.jpg' => ['rnc_proveedor' => '131-23456-7', 'ncf' => 'E31-0000000123', 'fecha' => '2026-12-10', 'total' => 1180, 'itbis' => 180]]));
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--esperado=' . $esperadoBien], plt_cliente([plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('todo lo aceptado coincide: sale con 0 y el resumen cuenta los aciertos', $codigo === 0 && str_contains($salida, 'MAL 0') && str_contains($salida, 'bien 5'), [$codigo, $salida]);
$esperadoMal = $dir . '/esperado_mal.json';
file_put_contents($esperadoMal, json_encode(['a_factura.jpg' => ['total' => 1181, 'ncf' => 'E310000000123']]));
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--esperado=' . $esperadoMal], plt_cliente([plt_ok()], $llamadas));
wa_chk('un dato aceptado que esta mal: sale con 1 y lo marca', $codigo === 1 && str_contains($salida, 'MAL') && !str_contains($salida, 'MAL 0'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--esperado=' . $esperadoMal], plt_cliente([plt_ok(plt_modelo(['total' => ['valor' => 1180, 'confianza' => 'baja']]))], $llamadas));
wa_chk('el mismo total mal pero leido con confianza baja no se acepta: no cuenta como mal (sale con 0)', $codigo === 0, [$codigo, $salida]);

echo "\nCuando la lectura falla\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo], plt_cliente([['status' => 401, 'error' => '', 'body' => json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])]], $llamadas));
$todo .= $salida . $log;
wa_chk('Anthropic rechaza todas las llaves: sale con 4, dice por que y sigue con el resumen', $codigo === 4 && str_contains($salida, 'FALLARON_TODAS') && str_contains($salida, 'Resumen'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo], plt_cliente([plt_ok(plt_modelo(['es_comprobante_fiscal' => false, 'motivo_no_comprobante' => 'Es una cotizacion.']))], $llamadas));
wa_chk('un documento que no es comprobante se cuenta aparte y no es un fallo', $codigo === 0 && str_contains($salida, 'No parece una factura') && str_contains($salida, 'cotizacion')
    && str_contains($salida, '0 leidos, 1 no eran comprobante, 0 fallaron'), [$codigo, $salida]);

$llamadas = [];
$truncada = ['status' => 200, 'error' => '', 'body' => json_encode(['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"es_comp']], 'usage' => ['input_tokens' => 900, 'output_tokens' => 8000]])];
[$codigo, $salida] = plt_correr(['x', $solo], plt_cliente([$truncada], $llamadas));
wa_chk('una respuesta cortada por max_tokens es un fallo (sale con 4), pero sus tokens se cuentan: se pagaron',
    $codigo === 4 && str_contains($salida, 'TRUNCADA') && str_contains($salida, '900 de entrada, 8000 de salida') && str_contains($salida, '0 leidos, 0 no eran comprobante, 1 fallaron'), [$codigo, $salida]);

$llamadas = [];
$rechazo = ['status' => 401, 'error' => '', 'body' => json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])];
[$codigo, $salida, $log] = plt_correr(['x', $solo], plt_cliente([$rechazo, plt_ok()], $llamadas, [PLT_K1, PLT_K2]));
$todo .= $salida . $log;
wa_chk('con dos llaves y la primera rechazada: lee con la segunda y lo dice, sin mostrar ninguna',
    $codigo === 0 && count($llamadas) === 2 && ($llamadas[1]['clave'] ?? null) === PLT_K2 && str_contains($salida, 'llave 2 (fallaron 1 antes)'), [$codigo, $salida]);

echo "\nPrivacidad\n";
wa_chk('ni lo impreso ni el log llevan una llave', !str_contains($todo, PLT_K1) && !str_contains($todo, PLT_K2), 'una llave aparecio');
// El base64 de un JPEG empieza por "/9j/" y json_encode escapa la "/": una fuga en JSON no coincidiria con el base64 literal.
$huellas = [];
foreach ([$jpeg, $pdf] as $contenido) {
    $b64 = base64_encode($contenido);
    $huellas[] = $b64;
    $huellas[] = str_replace('/', '\\/', $b64);
}
$fugas = array_filter($huellas, static fn (string $h): bool => str_contains($todo, $h));
wa_chk('ni lo impreso ni el log llevan el contenido del archivo en base64 (tampoco escapado como en JSON)', $fugas === [], count($fugas) . ' huella(s) del archivo aparecieron');
wa_chk('la huella escapada si difiere de la literal para el JPEG (la prueba de arriba no es vacia)', $huellas[0] !== $huellas[1]);

foreach (glob($dir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($dir);

wa_fin();
