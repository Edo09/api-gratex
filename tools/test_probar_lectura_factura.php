<?php
/**
 * test_probar_lectura_factura.php — La herramienta de prueba de la lectura de facturas por foto
 * (tools/probar_lectura_factura.php). Sin red: el envio a Anthropic se reemplaza por un transporte falso, los archivos
 * son de mentira (solo importan sus primeros bytes) y la herramienta no carga el .env ni mira el entorno del proceso
 * cuando se le da un proveedor o un entorno de mentira: esta prueba no depende de las llaves de quien la corre ni las toca.
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md): antes de abrir la funcion a ninguna empresa, el usuario la
 * corre con ~20 facturas REALES y sus propias llaves para medir si algun dato aceptado sale mal, cuanto cuesta y cuanto
 * tarda; y para comparar Opus 5.5, Sonnet 5.5 y Haiku 5.5. Esta prueba fija que la herramienta:
 *   - no manda nada sin saber que archivos son (por contenido), sin pasarse del tope del servidor y sin pasar de --max;
 *   - usa el modelo, el esfuerzo y los fallbacks que se le piden (y rechaza lo que no existe sin gastar una llamada);
 *   - cuenta tokens, costo estimado y tiempo, y con --esperado marca cada dato como bien, mal o sin dato;
 *   - sale con 1 si algun dato ACEPTADO (valido con confianza alta o media) esta mal: es el criterio de aceptacion;
 *   - no imprime nunca una llave ni el contenido del archivo;
 *   - lee con el MISMO adaptador de proveedor que usa la API (pedido neutro, resultado neutro y las reglas de
 *     LecturaFactura::interpretarTexto) y arma ese adaptador, sin proveedor dado, desde el entorno y las opciones como en
 *     produccion (aqui con un entorno y un transporte de mentira);
 *   - mide cualquier proveedor con --proveedor=NOMBRE (anthropic por defecto), aunque aun no este en IA_PROVEEDORES: es la
 *     prueba que todo par proveedor-modelo debe pasar antes de entrar a la cadena; sin llaves, sin modelo o sin direccion
 *     sale con 3 nombrando la variable de ESE proveedor; --esfuerzo y --sin-fallbacks solo valen con anthropic;
 *   - estima el costo con la tabla de tarifas (anthropic, openai y gemini) o con --tarifa-entrada y --tarifa-salida, y el
 *     resumen dice cuantos segundos tardo el proveedor en promedio y como maximo (de ahi sale la calibracion del tiempo de
 *     cada proveedor en la cadena).
 *
 * Uso:
 *   php tools/test_probar_lectura_factura.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/probar_lectura_factura.php';
require_once __DIR__ . '/../src/Utils/Ia/AnthropicClient.php';
require_once __DIR__ . '/../src/Utils/Ia/IaProveedor.php';
require_once __DIR__ . '/../src/Utils/Ia/IaProveedorAnthropic.php';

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

/** Respuesta 200 de Chat Completions (OpenAI y compatibles) con ese JSON del modelo. */
function plt_ok_chat(?array $json = null): array
{
    return ['status' => 200, 'error' => '', 'body' => json_encode([
        'id' => 'chatcmpl-1', 'object' => 'chat.completion',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => json_encode($json ?? plt_modelo(), JSON_UNESCAPED_UNICODE)], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 340],
    ])];
}

/** Respuesta 200 de generateContent (Gemini) con ese JSON del modelo. */
function plt_ok_gemini(?array $json = null): array
{
    return ['status' => 200, 'error' => '', 'body' => json_encode([
        'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($json ?? plt_modelo(), JSON_UNESCAPED_UNICODE)]]], 'finishReason' => 'STOP', 'index' => 0]],
        'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 340, 'totalTokenCount' => 1540],
    ])];
}

/** El transporte falso de AnthropicClient (y de IaClienteLlaves): contesta el guion y anota cada llamada (clave, cuerpo y cabeceras extra). */
function plt_transporte(array $guion, array &$llamadas): callable
{
    return static function (string $clave, string $json, int $timeoutSeg, array $extra = []) use (&$guion, &$llamadas): array {
        $llamadas[] = ['clave' => $clave, 'json' => json_decode($json, true), 'extra' => $extra];
        return array_shift($guion) ?? ['status' => 599, 'body' => '', 'error' => 'el guion de la prueba se acabo'];
    };
}

/** Un cliente real de Anthropic con un transporte que contesta el guion y anota cada llamada. */
function plt_cliente(array $guion, array &$llamadas, array $claves = [PLT_K1]): AnthropicClient
{
    return new AnthropicClient($claves, plt_transporte($guion, $llamadas));
}

/** Lo que la herramienta recibe como proveedor: el adaptador real de Anthropic sobre ese cliente, con la configuracion por defecto. */
function plt_proveedor(array $guion, array &$llamadas, array $claves = [PLT_K1]): IaProveedorAnthropic
{
    return new IaProveedorAnthropic(plt_cliente($guion, $llamadas, $claves), LecturaFactura::configuracion([]));
}

/** Un proveedor que no es Anthropic, que contesta con resultados neutros ya hechos y anota lo que recibe. */
final class PltProveedorFalso implements IaProveedor
{
    /** @var array[] lo que recibio: ['pedido' => ..., 'presupuesto' => ...] */
    public array $recibido = [];

    /** @param array[] $resultados  resultados neutros, uno por lectura */
    public function __construct(private array $resultados, private string $nombre = 'falso', private string $modelo = 'claude-sonnet-5-5', private bool $llaves = true)
    {
    }

    public function nombre(): string
    {
        return $this->nombre;
    }

    public function modelo(): string
    {
        return $this->modelo;
    }

    public function tieneLlaves(): bool
    {
        return $this->llaves;
    }

    public function leePdf(): bool
    {
        return true;
    }

    public function leer(array $pedido, int $presupuestoSeg): array
    {
        $this->recibido[] = ['pedido' => $pedido, 'presupuesto' => $presupuestoSeg];
        return array_shift($this->resultados) ?? ['ok' => false, 'codigo' => 'FALLARON_TODAS', 'status' => 0, 'error' => 'el guion de la prueba se acabo', 'intentos' => []];
    }
}

/** El resultado neutro de un proveedor que contesto 2xx con ese JSON del modelo. */
function plt_neutro(?array $json = null, array $cambios = []): array
{
    return array_replace(['ok' => true, 'status' => 200, 'texto' => json_encode($json ?? plt_modelo(), JSON_UNESCAPED_UNICODE), 'termino' => 'normal',
        'entrada' => 1200, 'salida' => 340, 'llave' => 1, 'intentos' => []], $cambios);
}

/**
 * Corre la herramienta: [codigo de salida, lo que imprimio, lo que dejo en el error_log].
 * $proveedor es el que se le da ya armado; $entorno y $transporte, para que arme el suyo como en produccion sin tocar el .env.
 */
function plt_correr(array $argv, ?IaProveedor $proveedor, ?array $entorno = null, ?callable $transporte = null): array
{
    [$res, $excepcion, $log] = wa_con_log(static function () use ($argv, $proveedor, $entorno, $transporte): array {
        ob_start();
        try {
            $codigo = plf_principal($argv, $proveedor, $entorno, $transporte);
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
    [$codigo, $salida, $log] = plt_correr($argv, plt_proveedor([plt_ok()], $llamadas));
    $todo .= $salida . $log;
    wa_chk("$nombre: sale con 2 y lo explica", $codigo === 2 && stripos($salida, $texto) !== false, [$codigo, $salida]);
}
wa_chk('ninguno de esos casos llamo a Anthropic', $llamadas === [], $llamadas);
[$codigo, $salida] = plt_correr(['x', '--ayuda'], plt_proveedor([plt_ok()], $llamadas));
wa_chk('--ayuda: sale con 0, explica las opciones y avisa que cada lectura gasta dinero', $codigo === 0 && str_contains($salida, '--esperado') && str_contains($salida, 'GASTA'), [$codigo, $salida]);
wa_chk('--ayuda tampoco llamo a Anthropic', $llamadas === [], $llamadas);

$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo], plt_proveedor([plt_ok()], $llamadas, []));
wa_chk('sin llaves: sale con 3, lo dice (ANTHROPIC_API_KEYS) y no llama a nadie', $codigo === 3 && str_contains($salida, 'ANTHROPIC_API_KEYS') && $llamadas === [], [$codigo, $salida, count($llamadas)]);

$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $dir, '--max=2'], plt_proveedor([plt_ok(), plt_ok()], $llamadas));
wa_chk('mas archivos que --max: sale con 2, lo dice y no llama a nadie', $codigo === 2 && str_contains($salida, '--max') && $llamadas === [], [$codigo, $salida, count($llamadas)]);

echo "\nUna carpeta entera\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $dir, '--max=10'], plt_proveedor([plt_ok(), plt_ok()], $llamadas));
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

echo "\nOpciones del modelo (la herramienta arma su proveedor: entorno y transporte de mentira)\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--modelo=claude-sonnet-5-5', '--esfuerzo=high', '--sin-fallbacks'], null, ['ANTHROPIC_API_KEYS' => PLT_K1], plt_transporte([plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('--modelo, --esfuerzo y --sin-fallbacks cambian el pedido: ni campo fallbacks ni cabecera beta',
    $codigo === 0 && ($llamadas[0]['json']['model'] ?? null) === 'claude-sonnet-5-5' && ($llamadas[0]['json']['output_config']['effort'] ?? null) === 'high'
    && !array_key_exists('fallbacks', $llamadas[0]['json'] ?? []) && $llamadas[0]['extra'] === [], $llamadas[0] ?? null);
wa_chk('el costo se estima con la tarifa del modelo pedido (Sonnet: 1200 x 2 + 340 x 10 por millon = USD 0.0058)', str_contains($salida, '0.0058'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--modelo=un-modelo-nuevo'], null, ['ANTHROPIC_API_KEYS' => PLT_K1], plt_transporte([plt_ok()], $llamadas));
wa_chk('un modelo que no tiene tarifa en la tabla: se lee igual y el costo sale n/d', $codigo === 0 && str_contains($salida, 'n/d'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--rnc-empresa=131-23456-7'], plt_proveedor([plt_ok()], $llamadas));
wa_chk('--rnc-empresa: el RNC del emisor igual al de la empresa sale invalido y el system lo lleva',
    str_contains($salida, 'RNC de tu empresa') && str_contains((string) ($llamadas[0]['json']['system'] ?? ''), '131234567'), $salida);

echo "\n--esperado: el criterio de aceptacion\n";
$esperadoBien = $dir . '/esperado_bien.json';
file_put_contents($esperadoBien, json_encode(['a_factura.jpg' => ['rnc_proveedor' => '131-23456-7', 'ncf' => 'E31-0000000123', 'fecha' => '2026-12-10', 'total' => 1180, 'itbis' => 180]]));
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--esperado=' . $esperadoBien], plt_proveedor([plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('todo lo aceptado coincide: sale con 0 y el resumen cuenta los aciertos', $codigo === 0 && str_contains($salida, 'MAL 0') && str_contains($salida, 'bien 5'), [$codigo, $salida]);
$esperadoMal = $dir . '/esperado_mal.json';
file_put_contents($esperadoMal, json_encode(['a_factura.jpg' => ['total' => 1181, 'ncf' => 'E310000000123']]));
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--esperado=' . $esperadoMal], plt_proveedor([plt_ok()], $llamadas));
wa_chk('un dato aceptado que esta mal: sale con 1 y lo marca', $codigo === 1 && str_contains($salida, 'MAL') && !str_contains($salida, 'MAL 0'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--esperado=' . $esperadoMal], plt_proveedor([plt_ok(plt_modelo(['total' => ['valor' => 1180, 'confianza' => 'baja']]))], $llamadas));
wa_chk('el mismo total mal pero leido con confianza baja no se acepta: no cuenta como mal (sale con 0)', $codigo === 0, [$codigo, $salida]);

echo "\nCuando la lectura falla\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo], plt_proveedor([['status' => 401, 'error' => '', 'body' => json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])]], $llamadas));
$todo .= $salida . $log;
wa_chk('Anthropic rechaza todas las llaves: sale con 4, dice por que y sigue con el resumen', $codigo === 4 && str_contains($salida, 'FALLARON_TODAS') && str_contains($salida, 'Resumen'), [$codigo, $salida]);
wa_chk('...con las mismas palabras de siempre: «FALLO la llamada a Anthropic: FALLARON_TODAS (HTTP 401)»', str_contains($salida, 'FALLO la llamada a Anthropic: FALLARON_TODAS (HTTP 401)'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo], plt_proveedor([plt_ok(plt_modelo(['es_comprobante_fiscal' => false, 'motivo_no_comprobante' => 'Es una cotizacion.']))], $llamadas));
wa_chk('un documento que no es comprobante se cuenta aparte y no es un fallo', $codigo === 0 && str_contains($salida, 'No parece una factura') && str_contains($salida, 'cotizacion')
    && str_contains($salida, '0 leidos, 1 no eran comprobante, 0 fallaron'), [$codigo, $salida]);

$llamadas = [];
$truncada = ['status' => 200, 'error' => '', 'body' => json_encode(['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"es_comp']], 'usage' => ['input_tokens' => 900, 'output_tokens' => 8000]])];
[$codigo, $salida] = plt_correr(['x', $solo], plt_proveedor([$truncada], $llamadas));
wa_chk('una respuesta cortada por max_tokens es un fallo (sale con 4), pero sus tokens se cuentan: se pagaron',
    $codigo === 4 && str_contains($salida, 'TRUNCADA') && str_contains($salida, '900 de entrada, 8000 de salida') && str_contains($salida, '0 leidos, 0 no eran comprobante, 1 fallaron'), [$codigo, $salida]);

$llamadas = [];
$rechazo = ['status' => 401, 'error' => '', 'body' => json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])];
[$codigo, $salida, $log] = plt_correr(['x', $solo], plt_proveedor([$rechazo, plt_ok()], $llamadas, [PLT_K1, PLT_K2]));
$todo .= $salida . $log;
wa_chk('con dos llaves y la primera rechazada: lee con la segunda y lo dice, sin mostrar ninguna',
    $codigo === 0 && count($llamadas) === 2 && ($llamadas[1]['clave'] ?? null) === PLT_K2 && str_contains($salida, 'llave 2 (fallaron 1 antes)'), [$codigo, $salida]);

$llamadas = [];
$rehusada = ['status' => 200, 'error' => '', 'body' => json_encode(['stop_reason' => 'refusal', 'content' => [], 'usage' => ['input_tokens' => 700, 'output_tokens' => 20]])];
[$codigo, $salida] = plt_correr(['x', $solo], plt_proveedor([$rehusada], $llamadas));
wa_chk('una respuesta que el modelo rehusa (refusal) es un fallo (sale con 4) con su motivo, y sus tokens se cuentan: se pagaron',
    $codigo === 4 && str_contains($salida, 'REHUSO') && str_contains($salida, '700 de entrada, 20 de salida') && str_contains($salida, '0 leidos, 0 no eran comprobante, 1 fallaron'), [$codigo, $salida]);

echo "\nEl proveedor: el mismo adaptador que la API\n";
// Sin proveedor dado, la herramienta lo arma como en produccion: desde el entorno (aqui de mentira, con dos llaves) y sus opciones.
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo], null, ['ANTHROPIC_API_KEYS' => PLT_K1 . ', ' . PLT_K2], plt_transporte([$rechazo, plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('las llaves del entorno llegan al adaptador y en orden: la primera rechazada, lee con la segunda',
    $codigo === 0 && count($llamadas) === 2 && ($llamadas[0]['clave'] ?? null) === PLT_K1 && ($llamadas[1]['clave'] ?? null) === PLT_K2 && str_contains($salida, 'llave 2 (fallaron 1 antes)'), [$codigo, count($llamadas), $salida]);
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo], null, ['ANTHROPIC_API_KEYS' => PLT_K1, 'IA_LECTURA_MODELO' => 'claude-sonnet-5-5', 'IA_LECTURA_ESFUERZO' => 'low'], plt_transporte([plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('el modelo y el esfuerzo del entorno (IA_LECTURA_MODELO, IA_LECTURA_ESFUERZO) llegan al pedido y al encabezado',
    $codigo === 0 && ($llamadas[0]['json']['model'] ?? null) === 'claude-sonnet-5-5' && ($llamadas[0]['json']['output_config']['effort'] ?? null) === 'low'
    && str_contains($salida, 'Modelo claude-sonnet-5-5, esfuerzo low'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--modelo=claude-opus-5-5', '--esfuerzo=xhigh'], null, ['ANTHROPIC_API_KEYS' => PLT_K1, 'IA_LECTURA_MODELO' => 'claude-sonnet-5-5', 'IA_LECTURA_ESFUERZO' => 'low'], plt_transporte([plt_ok()], $llamadas));
wa_chk('las opciones de la linea de comandos pisan al entorno',
    $codigo === 0 && ($llamadas[0]['json']['model'] ?? null) === 'claude-opus-5-5' && ($llamadas[0]['json']['output_config']['effort'] ?? null) === 'xhigh', $llamadas[0]['json'] ?? null);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo], null, [], plt_transporte([plt_ok()], $llamadas));
wa_chk('un entorno sin llaves de Anthropic: sale con 3, nombra ANTHROPIC_API_KEYS y no llama a nadie', $codigo === 3 && str_contains($salida, 'ANTHROPIC_API_KEYS') && $llamadas === [], [$codigo, $salida, count($llamadas)]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo], null, ['ANTHROPIC_API_KEYS' => '   # solo un comentario'], plt_transporte([plt_ok()], $llamadas));
wa_chk('unas llaves que son solo un comentario tampoco son llaves: sale con 3', $codigo === 3 && $llamadas === [], [$codigo, $salida, count($llamadas)]);

// Con un entorno (o un proveedor) dado, la herramienta no mira el entorno del proceso: una llave de verdad puesta ahi no se usaria nunca en una prueba.
$previo = getenv('ANTHROPIC_API_KEYS');
putenv('ANTHROPIC_API_KEYS=clave-falsa-ambiente-CCCC3333');
$llamadas = [];
try {
    [$codigo, $salida, $log] = plt_correr(['x', $solo], null, ['ANTHROPIC_API_KEYS' => PLT_K1], plt_transporte([plt_ok()], $llamadas));
    $usadas = array_column($llamadas, 'clave');
    $llamadas2 = [];
    [$codigo2, $salida2] = plt_correr(['x', $solo], null, [], plt_transporte([plt_ok()], $llamadas2));
} finally {
    putenv($previo === false ? 'ANTHROPIC_API_KEYS' : 'ANTHROPIC_API_KEYS=' . $previo);
}
$todo .= $salida . $log . $salida2;
wa_chk('con un entorno dado no se lee el del proceso: se usa la llave dada y no la del ambiente', $usadas === [PLT_K1], $usadas);
wa_chk('...y con un entorno dado sin llaves, la del ambiente tampoco cuenta (sale con 3 sin llamar a nadie)', $codigo2 === 3 && $llamadas2 === [], [$codigo2, count($llamadas2)]);
wa_chk('...y la llave del ambiente no sale impresa', !str_contains($salida . $salida2, 'clave-falsa-ambiente-CCCC3333'));

// Un proveedor dado se usa tal cual, sea el que sea: lee con el pedido neutro, calcula el costo con SU modelo y cuenta lo que dice.
// La carpeta lleva ahora una tercera foto legible (la d_falsa y la e_grande se omiten), para que cada resultado del guion se use.
file_put_contents($dir . '/f_tercera.jpg', $jpeg);
$falso = new PltProveedorFalso([plt_neutro(), plt_neutro(null, ['entrada' => 10, 'salida' => 5, 'termino' => 'rechazado']), ['ok' => false, 'codigo' => 'SIN_TIEMPO', 'status' => 0, 'error' => 'No alcanzo el tiempo.', 'intentos' => []]], 'falso', 'claude-sonnet-5-5');
[$codigo, $salida, $log] = plt_correr(['x', $dir, '--max=10', '--rnc-empresa=131-23456-7'], $falso);
$todo .= $salida . $log;
wa_chk('un proveedor dado que no es Anthropic: se le manda un pedido neutro (mime, bytes, instrucciones con el RNC, esquema, tope de tokens) y el presupuesto de la herramienta',
    count($falso->recibido) === 3 && ($falso->recibido[0]['pedido']['mime'] ?? null) === 'image/jpeg' && ($falso->recibido[0]['pedido']['contenido'] ?? null) === $jpeg
    && ($falso->recibido[1]['pedido']['mime'] ?? null) === 'application/pdf'
    && str_contains((string) ($falso->recibido[0]['pedido']['instrucciones'] ?? ''), '131234567') && is_array($falso->recibido[0]['pedido']['esquema'] ?? null)
    && ($falso->recibido[0]['pedido']['maxTokens'] ?? null) === LecturaFactura::MAX_TOKENS && $falso->recibido[0]['presupuesto'] === LecturaFactura::PRESUPUESTO_SEG,
    array_map(static fn (array $r): array => ['mime' => $r['pedido']['mime'] ?? null, 'presupuesto' => $r['presupuesto']], $falso->recibido));
wa_chk('...el costo sale con el modelo del proveedor (Sonnet: 1200 x 2 + 340 x 10 por millon = USD 0.0058, no el de Opus), con sus tokens y su tiempo',
    str_contains($salida, '0.0058') && !str_contains($salida, '0.0116') && str_contains($salida, '1200 tokens de entrada y 340 de salida') && preg_match('/\d+(\.\d+)? s, llave 1,/', $salida) === 1, $salida);
wa_chk('...y el encabezado dice el modelo del proveedor (Sonnet), no el de la configuracion de la herramienta (Opus por defecto)', str_contains($salida, 'Modelo claude-sonnet-5-5,') && !str_contains($salida, 'Modelo claude-opus-5-5,'), $salida);
wa_chk('...una respuesta «rechazada» y un fallo neutro (SIN_TIEMPO) son fallos: sale con 4, con el motivo, el nombre del proveedor y el resumen',
    $codigo === 4 && str_contains($salida, 'REHUSO') && str_contains($salida, 'FALLO la llamada a Falso: SIN_TIEMPO (HTTP 0) - No alcanzo el tiempo.')
    && str_contains($salida, '1 leidos, 0 no eran comprobante, 2 fallaron') && str_contains($salida, '1210 de entrada, 345 de salida'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo], new PltProveedorFalso([], 'falso', 'claude-sonnet-5-5', false));
wa_chk('un proveedor dado sin llaves: sale con 3 sin leer nada', $codigo === 3, [$codigo, $salida]);

echo "\nTarifas: la tabla (OpenAI y Gemini) y las de la linea de comandos\n";
$fuente = (string) file_get_contents(__DIR__ . '/probar_lectura_factura.php');
foreach (['gpt-6-luna' => 0.6, 'gpt-6.1-terra' => 6.0, 'gpt-6.2-sol' => 12.0, 'gpt-6.3-astra' => 48.0, 'gemini-3.5-flash-lite' => 2.8, 'gemini-4-hydrogen' => 9.0, 'gemini-3.8-flash' => 4.5] as $m => $usd) {
    wa_chk("plf_costo $m: 1M de entrada + 1M de salida = USD $usd", plf_costo($m, 1000000, 1000000) !== null && abs((float) plf_costo($m, 1000000, 1000000) - $usd) < 1e-9, plf_costo($m, 1000000, 1000000));
}
wa_chk('gemini-3.8-flash lleva en su comentario la fecha del cambio de tarifa (2026-12-31)',
    preg_match("~^\\s*'gemini-3\\.8-flash'\\s*=>\\s*\\[0\\.75,\\s*3\\.75\\],\\s*//[^\\n]*2026-12-31~m", $fuente) === 1);
wa_chk('plf_costo con una tarifa dada (USD por millon): un modelo que no esta en la tabla da su costo', abs((float) plf_costo('un-modelo-nuevo', 1000000, 2000000, [1.0, 2.0]) - 5.0) < 1e-9, plf_costo('un-modelo-nuevo', 1000000, 2000000, [1.0, 2.0]));
wa_chk('...una tarifa dada pisa a la de la tabla', abs((float) plf_costo('claude-opus-5-5', 1000000, 1000000, [1.0, 2.0]) - 3.0) < 1e-9);
wa_chk('...y sin tarifa dada y sin tabla sigue siendo null', plf_costo('un-modelo-nuevo', 1000, 1000, null) === null);

echo "\nOpciones nuevas: validacion de --proveedor, --tarifa-entrada y --tarifa-salida (sin gastar ninguna llamada)\n";
$llamadas = [];
foreach ([
    '--tarifa-entrada sin valor' => [['x', $solo, '--tarifa-entrada', '--tarifa-salida=2'], '--tarifa-entrada'],
    '--tarifa-salida sin valor' => [['x', $solo, '--tarifa-entrada=1', '--tarifa-salida'], '--tarifa-salida'],
    '--tarifa-entrada negativa' => [['x', $solo, '--tarifa-entrada=-1', '--tarifa-salida=2'], '--tarifa-entrada'],
    '--tarifa-salida negativa' => [['x', $solo, '--tarifa-entrada=1', '--tarifa-salida=-2'], '--tarifa-salida'],
    '--tarifa-entrada que no es un numero' => [['x', $solo, '--tarifa-entrada=barato', '--tarifa-salida=2'], '--tarifa-entrada'],
    '--tarifa-salida que no es un numero' => [['x', $solo, '--tarifa-entrada=1', '--tarifa-salida=caro'], '--tarifa-salida'],
    '--tarifa-entrada infinita' => [['x', $solo, '--tarifa-entrada=1e999', '--tarifa-salida=2'], '--tarifa-entrada'],
    '--tarifa-salida absurda (mas de USD 100000 por millon)' => [['x', $solo, '--tarifa-entrada=1', '--tarifa-salida=100001'], '--tarifa-salida'],
    'una tarifa sola (la otra falta)' => [['x', $solo, '--tarifa-entrada=1'], 'juntas'],
    'la otra tarifa sola' => [['x', $solo, '--tarifa-salida=1'], 'juntas'],
    '--proveedor sin valor' => [['x', $solo, '--proveedor'], '--proveedor'],
    '--proveedor vacio' => [['x', $solo, '--proveedor='], '--proveedor'],
    '--proveedor con guion' => [['x', $solo, '--proveedor=open-ai'], 'nombre'],
    '--proveedor con espacio' => [['x', $solo, '--proveedor=open ai'], 'nombre'],
    '--proveedor reservado (lectura)' => [['x', $solo, '--proveedor=lectura'], 'nombre'],
    '--proveedor de 31 caracteres' => [['x', $solo, '--proveedor=' . str_repeat('a', 31)], 'nombre'],
    '--modelo vacio' => [['x', $solo, '--modelo='], '--modelo'],
    '--modelo vacio con otro proveedor (no es un proveedor sin configurar: es un error de uso)' => [['x', $solo, '--proveedor=openai', '--modelo='], '--modelo'],
    '--modelo de solo espacios con otro proveedor' => [['x', $solo, '--proveedor=openai', '--modelo=   '], '--modelo'],
    '--tarifa-entrada vacia' => [['x', $solo, '--tarifa-entrada=', '--tarifa-salida=2'], '--tarifa-entrada'],
    '--tarifa-salida vacia' => [['x', $solo, '--tarifa-entrada=1', '--tarifa-salida='], '--tarifa-salida'],
] as $nombre => [$argv, $texto]) {
    [$codigo, $salida, $log] = plt_correr($argv, plt_proveedor([plt_ok()], $llamadas));
    $todo .= $salida . $log;
    wa_chk("$nombre: sale con 2 y lo explica", $codigo === 2 && stripos($salida, $texto) !== false, [$codigo, $salida]);
}
wa_chk('ninguno de esos casos llamo a nadie', $llamadas === [], $llamadas);
[$codigo, $salida] = plt_correr(['x', '--ayuda'], plt_proveedor([plt_ok()], $llamadas));
wa_chk('--ayuda lista las opciones nuevas y explica las tarifas (USD por millon de tokens)',
    $codigo === 0 && str_contains($salida, '--proveedor') && str_contains($salida, '--tarifa-entrada') && str_contains($salida, '--tarifa-salida') && stripos($salida, 'millon') !== false, $salida);

echo "\nTarifas de la linea de comandos en una corrida\n";
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--modelo=un-modelo-nuevo', '--tarifa-entrada=1', '--tarifa-salida=2'], null, ['ANTHROPIC_API_KEYS' => PLT_K1], plt_transporte([plt_ok()], $llamadas));
$todo .= $salida . $log;
wa_chk('un modelo desconocido con las dos tarifas: ya no es n/d (1200 x 1 + 340 x 2 por millon = USD 0.0019)', $codigo === 0 && str_contains($salida, 'USD 0.0019') && !str_contains($salida, 'n/d'), $salida);
wa_chk('...y el resumen dice que el costo salio de la tarifa de la linea de comandos (para no confundirlo con la de la tabla)', str_contains($salida, 'con la tarifa de la linea de comandos'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--tarifa-entrada=1', '--tarifa-salida=2'], plt_proveedor([plt_ok()], $llamadas));
wa_chk('un modelo conocido (Opus) usa las tarifas de la linea de comandos y no las de la tabla (USD 0.0019, no 0.0116)', str_contains($salida, 'USD 0.0019') && !str_contains($salida, '0.0116'), $salida);
wa_chk('...y el resumen tambien las usa (por factura)', str_contains($salida, 'USD 0.0019 (USD 0.0019 por factura)'), $salida);
$llamadas = [];
[, $salida] = plt_correr(['x', $solo], plt_proveedor([plt_ok()], $llamadas));
wa_chk('sin tarifas en la linea de comandos el resumen no dice nada de ellas (el costo es el de la tabla)', str_contains($salida, 'USD 0.0116') && !str_contains($salida, 'linea de comandos'), $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--tarifa-entrada=0', '--tarifa-salida=0'], plt_proveedor([plt_ok()], $llamadas));
wa_chk('una tarifa de cero (un modelo gratis) es valida: costo USD 0.0000', $codigo === 0 && str_contains($salida, 'USD 0.0000'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--modelo=un-modelo-nuevo'], null, ['ANTHROPIC_API_KEYS' => PLT_K1], plt_transporte([plt_ok()], $llamadas));
wa_chk('sin tarifa, un modelo desconocido sigue sin costo y el resumen explica como darle una (--tarifa-entrada y --tarifa-salida)', str_contains($salida, 'n/d') && str_contains($salida, '--tarifa-entrada') && str_contains($salida, '--tarifa-salida'), $salida);

echo "\n--proveedor: la herramienta arma el adaptador de ese proveedor, aunque no este en IA_PROVEEDORES\n";
$envOpenai = ['IA_OPENAI_LLAVES' => PLT_K1 . ', ' . PLT_K2, 'IA_OPENAI_MODELO' => 'gpt-6-luna'];
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--proveedor=openai'], null, $envOpenai, plt_transporte([plt_ok_chat()], $llamadas));
$todo .= $salida . $log;
wa_chk('openai: sale con 0 y llama una vez con la primera llave y el cuerpo de Chat Completions (rol developer, max_completion_tokens, json_schema)',
    $codigo === 0 && count($llamadas) === 1 && ($llamadas[0]['clave'] ?? null) === PLT_K1 && ($llamadas[0]['json']['model'] ?? null) === 'gpt-6-luna'
    && ($llamadas[0]['json']['messages'][0]['role'] ?? null) === 'developer' && isset($llamadas[0]['json']['max_completion_tokens'])
    && ($llamadas[0]['json']['response_format']['type'] ?? null) === 'json_schema', [$codigo, $salida, $llamadas[0]['json']['model'] ?? null]);
wa_chk('...el encabezado dice el proveedor y el modelo, y no habla de esfuerzo ni de fallbacks (son de Anthropic)',
    str_contains($salida, 'Proveedor openai') && str_contains($salida, 'Modelo gpt-6-luna') && !str_contains($salida, 'esfuerzo') && !str_contains($salida, 'fallbacks'), $salida);
wa_chk('...muestra lo que leyo y los tokens, y el costo sale con la tarifa del modelo (gpt-6-luna: 1200 x 0.10 + 340 x 0.50 por millon = USD 0.0003)',
    str_contains($salida, '131234567') && str_contains($salida, '1200 tokens de entrada y 340 de salida') && str_contains($salida, 'USD 0.0003'), $salida);
wa_chk('...y el resumen dice los segundos del proveedor: promedio y maximo', preg_match('/tiempo \(openai\): \d+(\.\d+)? s por factura en promedio, maximo \d+(\.\d+)? s/', $salida) === 1, $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai', '--modelo=gpt-6.1-terra'], null, $envOpenai, plt_transporte([plt_ok_chat()], $llamadas));
wa_chk('--modelo vale para el proveedor elegido y pisa al de IA_OPENAI_MODELO (y trae el esfuerzo minimo de ese modelo)',
    $codigo === 0 && ($llamadas[0]['json']['model'] ?? null) === 'gpt-6.1-terra' && ($llamadas[0]['json']['reasoning_effort'] ?? null) === 'none' && str_contains($salida, 'Modelo gpt-6.1-terra'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai', '--modelo=gpt-6-luna'], null, ['IA_OPENAI_LLAVES' => PLT_K1], plt_transporte([plt_ok_chat()], $llamadas));
wa_chk('--modelo basta si el entorno no trae IA_OPENAI_MODELO', $codigo === 0 && ($llamadas[0]['json']['model'] ?? null) === 'gpt-6-luna', [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=OpenAI'], null, $envOpenai + ['IA_PROVEEDORES' => 'anthropic', 'ANTHROPIC_API_KEYS' => PLT_K2], plt_transporte([plt_ok_chat()], $llamadas));
wa_chk('el nombre se normaliza (OpenAI = openai) y no hace falta que este en IA_PROVEEDORES: se mide ANTES de ponerlo en la cadena, con sus llaves y no las de anthropic',
    $codigo === 0 && ($llamadas[0]['clave'] ?? null) === PLT_K1 && isset($llamadas[0]['json']['max_completion_tokens']) && str_contains($salida, 'Proveedor openai'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=groq'], null, ['IA_GROQ_LLAVES' => PLT_K1, 'IA_GROQ_MODELO' => 'llama-4-vision', 'IA_GROQ_URL' => 'https://api.groq.com/openai/v1/chat/completions'], plt_transporte([plt_ok_chat()], $llamadas));
wa_chk('groq (compatible, no es openai): el dialecto comun, con max_tokens y rol system', $codigo === 0 && isset($llamadas[0]['json']['max_tokens']) && !isset($llamadas[0]['json']['max_completion_tokens'])
    && ($llamadas[0]['json']['messages'][0]['role'] ?? null) === 'system' && str_contains($salida, 'Proveedor groq'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=anthropic'], null, ['ANTHROPIC_API_KEYS' => PLT_K1], plt_transporte([plt_ok()], $llamadas));
wa_chk('--proveedor=anthropic es lo de siempre: output_config y fallbacks, y el encabezado trae esfuerzo y fallbacks',
    $codigo === 0 && isset($llamadas[0]['json']['output_config']) && ($llamadas[0]['json']['fallbacks'] ?? null) === 'default' && str_contains($salida, 'Proveedor anthropic') && str_contains($salida, 'esfuerzo medium, fallbacks si'), [$codigo, $salida]);
wa_chk('...y el resumen dice el tiempo con el nombre del proveedor', preg_match('/tiempo \(anthropic\): \d+(\.\d+)? s por factura en promedio, maximo \d+(\.\d+)? s/', $salida) === 1, $salida);

echo "\nplf_proveedor() sin entorno dado: lee las variables del proceso de ESE proveedor (el .env ya cargado)\n";
putenv('IA_OPENAI_LLAVES=' . PLT_K1);
putenv('IA_OPENAI_MODELO=gpt-6-luna');
putenv('IA_PROVEEDORES=anthropic');
[$pp, $motivoPp] = plf_proveedor('openai', LecturaFactura::configuracion([]), null, null, null);
[$pp2] = plf_proveedor('openai', LecturaFactura::configuracion([]), null, null, 'gpt-6.1-terra');
[$pp3, $motivoPp3] = plf_proveedor('groq', LecturaFactura::configuracion([]), null, null, null);
putenv('IA_OPENAI_LLAVES=' . PLT_K2);
$llamadas = [];
[$codigoPp, $salidaPp] = plt_correr(['x', $solo, '--proveedor=openai'], null, ['IA_OPENAI_LLAVES' => PLT_K1, 'IA_OPENAI_MODELO' => 'gpt-6-luna'], plt_transporte([plt_ok_chat()], $llamadas));
putenv('IA_OPENAI_LLAVES');
putenv('IA_OPENAI_MODELO');
putenv('IA_PROVEEDORES');
wa_chk('con IA_OPENAI_LLAVES e IA_OPENAI_MODELO en el proceso arma el adaptador de openai, aunque IA_PROVEEDORES diga otra cosa',
    $pp instanceof IaProveedor && $pp->nombre() === 'openai' && $pp->modelo() === 'gpt-6-luna' && $pp->tieneLlaves() && $motivoPp === null, [$pp === null ? null : $pp->nombre(), $motivoPp]);
wa_chk('...el modelo de la linea de comandos pisa al del proceso', $pp2 instanceof IaProveedor && $pp2->modelo() === 'gpt-6.1-terra');
wa_chk('...otro proveedor sin variables en el proceso: null y el motivo nombra la variable de ese proveedor (nunca una llave)', $pp3 === null && is_string($motivoPp3) && str_contains($motivoPp3, 'IA_GROQ_LLAVES'), $motivoPp3);
wa_chk('con un entorno dado no se mira el del proceso: se usa la llave del entorno dado, no la de putenv', $codigoPp === 0 && ($llamadas[0]['clave'] ?? null) === PLT_K1, [$codigoPp, $llamadas[0]['clave'] ?? null]);

echo "\n--proveedor: lo que falta se dice con la variable de ESE proveedor y se sale con 3\n";
foreach ([
    'openai sin llaves' => ['openai', ['IA_OPENAI_MODELO' => 'gpt-6-luna', 'ANTHROPIC_API_KEYS' => PLT_K2], 'IA_OPENAI_LLAVES'],
    'openai con llaves que son solo un comentario' => ['openai', ['IA_OPENAI_LLAVES' => '  # pendiente', 'IA_OPENAI_MODELO' => 'gpt-6-luna'], 'IA_OPENAI_LLAVES'],
    'openai sin modelo' => ['openai', ['IA_OPENAI_LLAVES' => PLT_K1], 'IA_OPENAI_MODELO'],
    'openai con un modelo mal escrito' => ['openai', ['IA_OPENAI_LLAVES' => PLT_K1, 'IA_OPENAI_MODELO' => 'gpt 6'], 'IA_OPENAI_MODELO'],
    'gemini sin llaves' => ['gemini', ['IA_GEMINI_MODELO' => 'gemini-3.5-flash-lite', 'ANTHROPIC_API_KEYS' => PLT_K2], 'IA_GEMINI_LLAVES'],
    'gemini sin modelo' => ['gemini', ['IA_GEMINI_LLAVES' => PLT_K1], 'IA_GEMINI_MODELO'],
    'gemini con un modelo que se sale de la ruta' => ['gemini', ['IA_GEMINI_LLAVES' => PLT_K1, 'IA_GEMINI_MODELO' => 'gemini/3.5:flash'], 'IA_GEMINI_MODELO'],
    'groq sin direccion' => ['groq', ['IA_GROQ_LLAVES' => PLT_K1, 'IA_GROQ_MODELO' => 'm'], 'IA_GROQ_URL'],
    'groq con una direccion que no es https' => ['groq', ['IA_GROQ_LLAVES' => PLT_K1, 'IA_GROQ_MODELO' => 'm', 'IA_GROQ_URL' => 'http://ejemplo.com/x'], 'IA_GROQ_URL'],
    'un proveedor sin nada' => ['nvidia', [], 'IA_NVIDIA_LLAVES'],
] as $nombre => [$prov, $env, $variable]) {
    $llamadas = [];
    [$codigo, $salida, $log] = plt_correr(['x', $solo, "--proveedor=$prov"], null, $env, plt_transporte([plt_ok_chat()], $llamadas));
    $todo .= $salida . $log;
    wa_chk("$nombre: sale con 3, nombra $variable (no las llaves de Anthropic) y no llama a nadie", $codigo === 3 && str_contains($salida, $variable) && !str_contains($salida, 'ANTHROPIC_API_KEYS') && $llamadas === [], [$codigo, $salida, count($llamadas)]);
}
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai', '--modelo=gpt 6'], null, ['IA_OPENAI_LLAVES' => PLT_K1], plt_transporte([plt_ok_chat()], $llamadas));
wa_chk('un --modelo mal escrito para openai: sale con 3, dice que el modelo no es valido (IA_OPENAI_MODELO) y no llama a nadie', $codigo === 3 && str_contains($salida, 'IA_OPENAI_MODELO') && $llamadas === [], [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--proveedor=gemini'], null, ['IA_GEMINI_LLAVES' => PLT_K1 . ', ' . PLT_K2, 'IA_GEMINI_MODELO' => 'gemini-3.5-flash-lite'], plt_transporte([plt_ok_gemini()], $llamadas));
$todo .= $salida . $log;
$enviadoG = $llamadas[0]['json'] ?? [];
wa_chk('gemini: sale con 0 y llama una vez con la primera llave y el cuerpo de generateContent (systemInstruction, inlineData, responseFormat, store false y el pensamiento minimo del modelo)',
    $codigo === 0 && count($llamadas) === 1 && ($llamadas[0]['clave'] ?? null) === PLT_K1 && isset($enviadoG['systemInstruction']['parts'][0]['text'])
    && isset($enviadoG['contents'][0]['parts'][0]['inlineData']['data']) && ($enviadoG['generationConfig']['responseFormat']['text']['mimeType'] ?? null) === 'APPLICATION_JSON'
    && ($enviadoG['store'] ?? null) === false && ($enviadoG['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'MINIMAL' && !array_key_exists('model', $enviadoG), [$codigo, $salida, array_keys($enviadoG)]);
wa_chk('...el encabezado dice el proveedor y el modelo, y no habla de esfuerzo ni de fallbacks (son de Anthropic)',
    str_contains($salida, 'Proveedor gemini') && str_contains($salida, 'Modelo gemini-3.5-flash-lite') && !str_contains($salida, 'esfuerzo') && !str_contains($salida, 'fallbacks'), $salida);
wa_chk('...muestra lo que leyo y los tokens, y el costo sale con la tarifa del modelo (gemini-3.5-flash-lite: 1200 x 0.30 + 340 x 2.50 por millon = USD 0.0012)',
    str_contains($salida, '131234567') && str_contains($salida, '1200 tokens de entrada y 340 de salida') && str_contains($salida, 'USD 0.0012'), $salida);
wa_chk('...y el resumen dice los segundos de gemini', preg_match('/tiempo \(gemini\): \d+(\.\d+)? s por factura en promedio, maximo \d+(\.\d+)? s/', $salida) === 1, $salida);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=gemini', '--modelo=gemini-4-hydrogen'], null, ['IA_GEMINI_LLAVES' => PLT_K1], plt_transporte([plt_ok_gemini()], $llamadas));
wa_chk('--modelo vale para gemini y trae el pensamiento minimo de ese modelo (LOW)',
    $codigo === 0 && ($llamadas[0]['json']['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'LOW' && str_contains($salida, 'Modelo gemini-4-hydrogen'), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $dir . '/b_factura.pdf', '--proveedor=gemini'], null, ['IA_GEMINI_LLAVES' => PLT_K1, 'IA_GEMINI_MODELO' => 'gemini-3.5-flash-lite'], plt_transporte([plt_ok_gemini()], $llamadas));
wa_chk('un PDF se manda a gemini como inlineData application/pdf (gemini lee PDF por defecto)',
    $codigo === 0 && ($llamadas[0]['json']['contents'][0]['parts'][0]['inlineData']['mimeType'] ?? null) === 'application/pdf', [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai', '--esfuerzo=high', '--sin-fallbacks'], null, $envOpenai, plt_transporte([plt_ok_chat()], $llamadas));
$todo .= $salida;
wa_chk('--esfuerzo y --sin-fallbacks solo valen con anthropic: con otro proveedor se avisa y se ignoran (la lectura sigue, sin esfuerzo ni fallbacks en el pedido)',
    $codigo === 0 && substr_count($salida, 'Aviso') === 2 && str_contains($salida, '--esfuerzo') && str_contains($salida, '--sin-fallbacks') && str_contains($salida, '--proveedor=anthropic')
    && !array_key_exists('fallbacks', $llamadas[0]['json'] ?? []) && !array_key_exists('output_config', $llamadas[0]['json'] ?? []), [$codigo, $salida]);
$llamadas = [];
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai', '--esfuerzo=ultra'], null, $envOpenai, plt_transporte([plt_ok_chat()], $llamadas));
wa_chk('...aunque el esfuerzo no exista: no se valida lo que no se usa (se avisa y se ignora)', $codigo === 0 && str_contains($salida, 'Aviso') && str_contains($salida, '--esfuerzo'), [$codigo, $salida]);

echo "\n--proveedor con un proveedor ya armado (como en las pruebas): se usa tal cual y solo cambia el encabezado\n";
$falso = new PltProveedorFalso([plt_neutro()], 'falso', 'gpt-6-luna');
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai'], $falso);
wa_chk('el proveedor dado lee (el --proveedor no elige el adaptador) y el encabezado dice el que se pidio', $codigo === 0 && count($falso->recibido) === 1 && str_contains($salida, 'Proveedor openai') && str_contains($salida, 'Modelo gpt-6-luna'), [$codigo, $salida]);
[$codigo, $salida] = plt_correr(['x', $solo], new PltProveedorFalso([plt_neutro()], 'falso', 'gpt-6-luna'));
wa_chk('sin --proveedor, el encabezado dice el nombre del proveedor dado', str_contains($salida, 'Proveedor falso'), $salida);
[$codigo, $salida] = plt_correr(['x', $solo, '--proveedor=openai'], new PltProveedorFalso([], 'falso', 'gpt-6-luna', false));
wa_chk('un proveedor dado sin llaves: sale con 3 y nombra IA_OPENAI_LLAVES (la variable del proveedor pedido)', $codigo === 3 && str_contains($salida, 'IA_OPENAI_LLAVES') && !str_contains($salida, 'ANTHROPIC_API_KEYS'), [$codigo, $salida]);

echo "\n--perfil=gasto: la misma herramienta con las reglas del gasto (docs/specs/lectura-factura-gastos.md)\n";
require_once __DIR__ . '/../src/Utils/Ia/LecturaGasto.php';

/** Lo que el modelo devuelve para el ticket de una ferreteria con el perfil gasto; $cambios pisa claves de primer nivel. */
function plt_modelo_gasto(array $cambios = []): array
{
    $dato = static fn ($valor, string $conf = 'alta'): array => ['valor' => $valor, 'confianza' => $conf];
    return array_replace([
        'es_documento_de_compra' => true, 'motivo_no_documento' => null,
        'nombre_proveedor' => 'Ferretería Ejemplo SRL', 'rnc_proveedor' => $dato('131-23456-7'), 'moneda' => 'DOP',
        'subtotal' => $dato(4135.00), 'itbis' => $dato(744.30), 'muestra_itbis' => true, 'otros_cargos' => $dato(0),
        'total' => $dato(4879.30), 'bien_servicio' => $dato(1, 'media'), 'concepto' => 'Materiales de ferretería',
    ], $cambios);
}

/** Lo que el modelo devuelve para el ticket de un peaje: sin RNC ni ITBIS impreso. */
function plt_modelo_peaje(): array
{
    $dato = static fn ($valor, string $conf = 'alta'): array => ['valor' => $valor, 'confianza' => $conf];
    return plt_modelo_gasto([
        'nombre_proveedor' => 'Peajes del Este', 'rnc_proveedor' => $dato(null, 'baja'), 'subtotal' => $dato(350), 'itbis' => $dato(null, 'baja'),
        'muestra_itbis' => false, 'total' => $dato(350), 'bien_servicio' => $dato(2), 'concepto' => 'Peaje',
    ]);
}

wa_chk('la herramienta pide LecturaGasto.php ella misma (corre sola desde la linea de comandos)', str_contains((string) file_get_contents(__DIR__ . '/probar_lectura_factura.php'), "src/Utils/Ia/LecturaGasto.php"));
[$codigo, $salida] = plt_correr(['x', '--ayuda'], null);
wa_chk('--ayuda explica --perfil (compra y gasto) y los datos que acepta --esperado con gasto (itbis_impreso)',
    $codigo === 0 && str_contains($salida, '--perfil') && str_contains($salida, 'gasto') && str_contains($salida, 'compra') && str_contains($salida, 'itbis_impreso'), $salida);

$falso = new PltProveedorFalso([plt_neutro(plt_modelo_gasto())]);
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--perfil=gasto'], $falso);
$todo .= $salida . $log;
$ped = $falso->recibido[0]['pedido'] ?? [];
wa_chk('--perfil=gasto: sale con 0 y el proveedor recibe el pedido del gasto (sus instrucciones y su esquema)',
    $codigo === 0 && count($falso->recibido) === 1 && $ped === LecturaGasto::pedidoNeutro('image/jpeg', $jpeg, ''), [$codigo, array_keys($ped)]);
wa_chk('...el encabezado dice el perfil', str_contains($salida, 'Perfil gasto'), $salida);
wa_chk('...muestra cada dato del gasto con su valor (RNC, total, ITBIS y bien o servicio)', str_contains($salida, 'rnc_proveedor') && str_contains($salida, '131234567') && str_contains($salida, '4879.30')
    && str_contains($salida, '744.30') && str_contains($salida, 'bien_servicio'), $salida);
wa_chk('...no muestra ncf ni fecha (el gasto no los lee)', preg_match('/^\s+(ncf|fecha)\s/m', $salida) === 0, $salida);
wa_chk('...muestra el concepto, el proveedor y si el papel imprime ITBIS', str_contains($salida, 'Materiales de ferretería') && str_contains($salida, 'Ferretería Ejemplo SRL') && str_contains($salida, 'itbis impreso: si'), $salida);
wa_chk('...y el cuadre y el resumen de siempre', str_contains($salida, 'cuadre: cuadra') && str_contains($salida, 'Resumen') && str_contains($salida, '1 leidos'), $salida);

$llamadas = [];
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--perfil=gasto'], plt_proveedor([plt_ok(plt_modelo_gasto())], $llamadas));
$todo .= $salida . $log;
$sistema = (string) ($llamadas[0]['json']['system'] ?? '');
wa_chk('con el adaptador real de Anthropic, --perfil=gasto manda las reglas del gasto y no las de compras', $codigo === 0 && str_contains($sistema, 'es_documento_de_compra') && !str_contains($sistema, 'es_comprobante_fiscal')
    && str_contains(json_encode($llamadas[0]['json']['output_config'] ?? []), 'es_documento_de_compra'), $llamadas[0]['json']['output_config'] ?? null);

foreach ([[], ['--perfil=compra']] as $extra) {
    $falso = new PltProveedorFalso([plt_neutro()]);
    [$codigo, $salida] = plt_correr(array_merge(['x', $solo], $extra), $falso);
    wa_chk('sin --perfil y con --perfil=compra la herramienta es la de siempre (' . json_encode($extra) . '): pedido de compras, NCF y sin la linea de perfil',
        $codigo === 0 && ($falso->recibido[0]['pedido'] ?? null) === LecturaFactura::pedidoNeutro('image/jpeg', $jpeg, '') && str_contains($salida, 'E310000000123') && !str_contains($salida, 'Perfil gasto'), [$codigo, $salida]);
}

foreach (['--perfil=otro', '--perfil=GASTO', '--perfil=', '--perfil=gasto,compra'] as $malo) {
    $falso = new PltProveedorFalso([plt_neutro(plt_modelo_gasto())]);
    [$codigo, $salida] = plt_correr(['x', $solo, $malo], $falso);
    wa_chk("$malo: sale con 2, dice cuales son los dos perfiles y no llama a nadie", $codigo === 2 && str_contains($salida, '--perfil') && str_contains($salida, 'compra') && str_contains($salida, 'gasto') && $falso->recibido === [], [$codigo, $salida]);
}
$falso = new PltProveedorFalso([plt_neutro(plt_modelo_gasto())]);
[$codigo, $salida] = plt_correr(['x', $solo, '--perfil'], $falso);
wa_chk('--perfil sin valor: sale con 2 y pide el valor', $codigo === 2 && str_contains($salida, '--perfil necesita un valor') && $falso->recibido === [], [$codigo, $salida]);

echo "\n--perfil=gasto con --esperado: rnc_proveedor, total, itbis, bien_servicio e itbis_impreso\n";
$esperadoGasto = $dir . '/esperado_gasto.json';
file_put_contents($esperadoGasto, json_encode(['a_factura.jpg' => ['rnc_proveedor' => '131234567', 'total' => 4879.30, 'itbis' => 744.30, 'bien_servicio' => 1, 'itbis_impreso' => true, 'concepto' => 'lo que sea', 'ncf' => 'E310000000123']]));
[$codigo, $salida, $log] = plt_correr(['x', $solo, '--perfil=gasto', '--esperado=' . $esperadoGasto], new PltProveedorFalso([plt_neutro(plt_modelo_gasto())]));
$todo .= $salida . $log;
wa_chk('todo coincide: sale con 0, cuenta cinco aciertos (el concepto y el ncf no se comparan) y marca itbis_impreso', $codigo === 0 && str_contains($salida, 'MAL 0') && str_contains($salida, 'bien 5') && str_contains($salida, 'itbis impreso: si  [OK]'), [$codigo, $salida]);
$esperadoMalGasto = $dir . '/esperado_mal_gasto.json';
file_put_contents($esperadoMalGasto, json_encode(['a_factura.jpg' => ['total' => 4879.31]]));
[$codigo, $salida] = plt_correr(['x', $solo, '--perfil=gasto', '--esperado=' . $esperadoMalGasto], new PltProveedorFalso([plt_neutro(plt_modelo_gasto())]));
wa_chk('un total aceptado que esta mal: sale con 1 y lo marca', $codigo === 1 && str_contains($salida, '[MAL]') && !str_contains($salida, 'MAL 0'), [$codigo, $salida]);
file_put_contents($esperadoMalGasto, json_encode(['a_factura.jpg' => ['itbis_impreso' => false]]));
[$codigo, $salida] = plt_correr(['x', $solo, '--perfil=gasto', '--esperado=' . $esperadoMalGasto], new PltProveedorFalso([plt_neutro(plt_modelo_gasto())]));
wa_chk('itbis_impreso mal dicho (el papel lo imprime y se esperaba que no): sale con 1 y lo marca', $codigo === 1 && str_contains($salida, 'itbis impreso: si  [MAL]'), [$codigo, $salida]);
file_put_contents($esperadoMalGasto, json_encode(['a_factura.jpg' => ['itbis_impreso' => false, 'total' => 350, 'itbis' => 0]]));
[$codigo, $salida] = plt_correr(['x', $solo, '--perfil=gasto', '--esperado=' . $esperadoMalGasto], new PltProveedorFalso([plt_neutro(plt_modelo_peaje())]));
wa_chk('un peaje sin ITBIS impreso: itbis impreso no [OK], el total [OK] y el itbis sin dato (no leido: no es un dato mal)', $codigo === 0 && str_contains($salida, 'itbis impreso: no  [OK]') && str_contains($salida, 'bien 2') && str_contains($salida, 'sin dato 1') && str_contains($salida, 'MAL 0'), [$codigo, $salida]);

[$codigo, $salida] = plt_correr(['x', $solo, '--perfil=gasto'], new PltProveedorFalso([plt_neutro(plt_modelo_gasto(['es_documento_de_compra' => false, 'motivo_no_documento' => 'Es una cotizacion.']))]));
wa_chk('con gasto, un papel que no es de compra se cuenta aparte y no es un fallo', $codigo === 0 && str_contains($salida, 'No parece una factura, un ticket ni un recibo.') && str_contains($salida, '0 leidos, 1 no eran comprobante, 0 fallaron'), [$codigo, $salida]);
[$codigo, $salida] = plt_correr(['x', $solo, '--perfil=gasto'], new PltProveedorFalso([plt_neutro(plt_modelo())]));
wa_chk('con gasto, una respuesta con el esquema de compras es ilegible: sale con 4 y lo dice', $codigo === 4 && str_contains($salida, 'JSON_ILEGIBLE') && str_contains($salida, '0 leidos, 0 no eran comprobante, 1 fallaron'), [$codigo, $salida]);

$dataGasto = LecturaGasto::interpretarTexto(json_encode(plt_modelo_gasto()), 'normal', '', '2026-12-12')['data'];
wa_chk('plf_comparar con perfil gasto: compara los cuatro datos y itbis_impreso, y deja fuera lo que no es del gasto (ncf)', array_keys(plf_comparar($dataGasto, ['itbis_impreso' => true, 'ncf' => 'x', 'total' => 4879.30, 'rnc_proveedor' => '131-23456-7', 'itbis' => 744.30, 'bien_servicio' => 1], 'gasto')) === ['itbis_impreso', 'total', 'rnc_proveedor', 'itbis', 'bien_servicio'], plf_comparar($dataGasto, ['itbis_impreso' => true, 'ncf' => 'x'], 'gasto'));
wa_chk('plf_comparar sin perfil (compras) no conoce itbis_impreso: lo deja fuera, como siempre', plf_comparar($dataGasto, ['itbis_impreso' => true]) === [] && plf_comparar($dataGasto, ['itbis_impreso' => true], 'compra') === []);
wa_chk('plf_igual de itbis_impreso: un booleano igual es ok, uno distinto es mal, y «true»/«false» en texto se entienden', plf_igual('itbis_impreso', true, true) && !plf_igual('itbis_impreso', true, false) && plf_igual('itbis_impreso', false, 'false') && plf_igual('itbis_impreso', true, 'true') && !plf_igual('itbis_impreso', true, 'quizas'));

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
