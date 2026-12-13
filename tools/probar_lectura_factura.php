<?php
/**
 * probar_lectura_factura.php — Lee facturas REALES con Claude desde la linea de comandos, igual que lo hara la API
 * (POST /api/gastos/leer-factura), y muestra que leyo, si cada dato paso las reglas, los tokens, el costo estimado y el
 * tiempo. Sirve para medir ANTES de abrir la funcion a ninguna empresa y para comparar Opus 5.5, Sonnet 5.5 y Haiku 5.5.
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md): el criterio de aceptacion es que, con ~20 facturas reales,
 * ningun dato ACEPTADO (valido y con confianza alta o media) este mal. Esta herramienta lo mide: con --esperado compara
 * cada dato aceptado contra lo correcto y sale con codigo 1 si alguno esta mal.
 *
 * Solo CLI. Cada lectura GASTA dinero real de tu cuenta de Anthropic (lo corre quien tiene las llaves; nadie mas debe
 * correrlo). No usa base de datos ni el contador mensual: es solo la llamada a Claude y las reglas de LecturaFactura.
 *
 * Llaves: ANTHROPIC_API_KEYS (o ANTHROPIC_API_KEY) en el .env del repositorio o en el entorno. Nunca se imprimen.
 *
 * Uso (PowerShell):
 *   php tools/probar_lectura_factura.php C:\facturas --rnc-empresa=130000001
 *   php tools/probar_lectura_factura.php C:\facturas\una.jpg --modelo=claude-sonnet-5-5 --esfuerzo=low
 *   php tools/probar_lectura_factura.php C:\facturas --esperado=C:\facturas\esperado.json
 *
 * Las fotos se mandan tal cual estan (la web las reduce a 2000 px y <= 1.5 MB antes de enviarlas): si una pasa del tope
 * del servidor (3 MB) se omite con un aviso; reducela y vuelve a probar. La prueba de punta a punta, con la reduccion de
 * la web, es la de Demo Fiscalo.
 */

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Utils/Ia/AnthropicClient.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFactura.php';

/** USD por millon de tokens [entrada, salida], tomadas el 2026-12-12 (Haiku: prompts de hasta 100K tokens). Es una estimacion. */
const PLF_TARIFAS = [
    'claude-opus-5-5' => [4.0, 20.0],
    'claude-sonnet-5-5' => [2.0, 10.0],
    'claude-haiku-5-5' => [0.10, 0.50],
];
const PLF_EXTENSIONES = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
const PLF_OPCIONES = ['modelo', 'esfuerzo', 'rnc-empresa', 'sin-fallbacks', 'max', 'esperado', 'ayuda'];
const PLF_CAMPOS = ['rnc_proveedor', 'ncf', 'fecha', 'total', 'itbis', 'bien_servicio'];

function plf_uso(): string
{
    return <<<'TXT'
Uso: php tools/probar_lectura_factura.php <archivo|carpeta> [opciones]

Lee una factura (JPG, PNG, WebP o PDF), o todas las de una carpeta, con Claude como lo hace la API, y muestra que leyo,
si es valido, los tokens, el costo estimado y el tiempo. Cada lectura GASTA dinero real de tu cuenta de Anthropic.
Llaves: ANTHROPIC_API_KEYS (o ANTHROPIC_API_KEY) en el .env del repositorio o en el entorno.

Opciones:
  --modelo=ID         modelo de Claude (defecto: IA_LECTURA_MODELO o claude-opus-5-5)
  --esfuerzo=NIVEL    low | medium | high | xhigh | max (defecto: IA_LECTURA_ESFUERZO o medium)
  --sin-fallbacks     no pedir el respaldo del servidor de Anthropic
  --rnc-empresa=RNC   el RNC de la empresa que compra (para no confundirlo con el del emisor); opcional
  --max=N             maximo de archivos por corrida (defecto 30): un freno para no gastar de mas
  --esperado=ARCHIVO  JSON con lo correcto de cada factura, por nombre de archivo, para contar aciertos:
                      {"factura1.jpg": {"rnc_proveedor": "131234567", "ncf": "E310000000123",
                       "fecha": "2026-12-10", "total": 1180.00, "itbis": 180.00}}
                      Sale con codigo 1 si algun dato ACEPTADO (valido, confianza alta o media) esta mal.
  --ayuda             este texto

Codigos de salida: 0 bien, 1 hay datos aceptados mal, 2 uso o archivos, 3 sin llaves, 4 fallo alguna lectura.

TXT;
}

/** @return array{0:string[],1:array<string,string|true>}  [argumentos sueltos, opciones --nombre[=valor]] */
function plf_args(array $argv): array
{
    $pos = [];
    $opt = [];
    foreach (array_slice($argv, 1) as $a) {
        $a = (string) $a;
        if (str_starts_with($a, '--')) {
            $kv = explode('=', substr($a, 2), 2);
            $opt[$kv[0]] = $kv[1] ?? true;
        } else {
            $pos[] = $a;
        }
    }
    return [$pos, $opt];
}

/** Un archivo, o los .jpg .jpeg .png .webp .pdf de una carpeta (sin entrar a subcarpetas), en orden natural. @return string[] */
function plf_archivos(string $ruta): array
{
    if (is_file($ruta)) {
        return [$ruta];
    }
    if (!is_dir($ruta)) {
        return [];
    }
    $res = [];
    foreach (scandir($ruta) ?: [] as $nombre) {
        $p = rtrim($ruta, '/\\') . DIRECTORY_SEPARATOR . $nombre;
        if (is_file($p) && in_array(strtolower(pathinfo($nombre, PATHINFO_EXTENSION)), PLF_EXTENSIONES, true)) {
            $res[] = $p;
        }
    }
    usort($res, static fn (string $a, string $b): int => strnatcasecmp(basename($a), basename($b)));
    return $res;
}

/** Los archivos de una carpeta que no se leen por su extension (para avisarlo). @return string[] */
function plf_omitidos(string $ruta): array
{
    if (!is_dir($ruta)) {
        return [];
    }
    $res = [];
    foreach (scandir($ruta) ?: [] as $nombre) {
        if ($nombre[0] !== '.' && is_file(rtrim($ruta, '/\\') . DIRECTORY_SEPARATOR . $nombre)
            && !in_array(strtolower(pathinfo($nombre, PATHINFO_EXTENSION)), PLF_EXTENSIONES, true)) {
            $res[] = $nombre;
        }
    }
    sort($res, SORT_NATURAL | SORT_FLAG_CASE);
    return $res;
}

/** Costo estimado en USD segun PLF_TARIFAS; null si el modelo no esta en la tabla (no se inventa una tarifa). */
function plf_costo(string $modelo, int $entrada, int $salida): ?float
{
    $t = PLF_TARIFAS[$modelo] ?? null;
    return $t === null ? null : ($entrada * $t[0] + $salida * $t[1]) / 1000000;
}

/** @return bool  si el dato leido ($leido) es lo esperado ($esperado), con la misma normalizacion que el servidor */
function plf_igual(string $campo, $leido, $esperado): bool
{
    switch ($campo) {
        case 'total':
        case 'itbis':
            return is_numeric($leido) && is_numeric($esperado) && abs((float) $leido - (float) $esperado) < 0.005;
        case 'rnc_proveedor':
            return preg_replace('/\D+/', '', (string) $leido) === preg_replace('/\D+/', '', (string) $esperado);
        case 'ncf':
            return strtoupper((string) preg_replace('/[\s-]+/', '', (string) $leido)) === strtoupper((string) preg_replace('/[\s-]+/', '', (string) $esperado));
        case 'bien_servicio':
            return (int) $leido === (int) $esperado;
        default:
            return trim((string) $leido) === trim((string) $esperado);
    }
}

/**
 * Cada dato esperado contra lo que salio: 'ok', 'mal' o 'sin_dato' (no se acepto: confianza baja, invalido o no leido;
 * eso no es un dato equivocado, es un campo que se rellena a mano). Solo se comparan los campos que vienen en $esperado.
 *
 * @param array $data      el data de LecturaFactura::interpretar
 * @param array $esperado  campo => valor correcto
 * @return array<string,string>
 */
function plf_comparar(array $data, array $esperado): array
{
    $res = [];
    foreach ($esperado as $campo => $correcto) {
        if (!in_array($campo, PLF_CAMPOS, true)) {
            continue;
        }
        $c = $data['campos'][$campo] ?? null;
        $valor = is_array($c) ? ($c['valor'] ?? null) : null;
        $res[$campo] = $valor === null ? 'sin_dato' : (plf_igual($campo, $valor, $correcto) ? 'ok' : 'mal');
    }
    return $res;
}

function plf_texto_valor(string $campo, array $c): string
{
    $v = $c['valor'] ?? null;
    $prefijo = '';
    if ($v === null && array_key_exists('posible', $c)) {
        $v = $c['posible'];
        $prefijo = '(posible) ';
    }
    if ($v === null) {
        return '-';
    }
    $esMonto = in_array($campo, ['total', 'itbis'], true) && (is_int($v) || is_float($v));
    return $prefijo . ($esMonto ? number_format((float) $v, 2, '.', '') : (string) $v);
}

/** Pliega los acentos del espanol a ASCII: la consola de Windows decodifica lo que sale con la pagina de codigos del sistema, no con UTF-8. */
function plf_ascii(string $texto): string
{
    return strtr($texto, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        '¿' => '?', '¡' => '!', '—' => '-', '–' => '-', '“' => '"', '”' => '"', '‘' => "'", '’' => "'", '…' => '...',
    ]);
}

function plf_mb(int $bytes): string
{
    return number_format($bytes / 1048576, 2, '.', '') . ' MB';
}

/** Cuerpo de la corrida: devuelve el codigo de salida. $cliente solo se da en las pruebas (con uno dado no se toca el .env). */
function plf_principal(array $argv, ?AnthropicClient $cliente = null): int
{
    [$pos, $opt] = plf_args($argv);
    if (isset($opt['ayuda'])) {
        echo plf_uso();
        return 0;
    }
    foreach (array_keys($opt) as $nombre) {
        if (!in_array((string) $nombre, PLF_OPCIONES, true)) {
            echo "Opcion desconocida: --{$nombre}\n\n" . plf_uso();
            return 2;
        }
    }
    foreach (['modelo', 'esfuerzo', 'rnc-empresa', 'max', 'esperado'] as $conValor) {
        if (isset($opt[$conValor]) && $opt[$conValor] === true) {
            echo "--{$conValor} necesita un valor: --{$conValor}=...\n";
            return 2;
        }
    }
    if (count($pos) !== 1) {
        echo plf_uso();
        return 2;
    }

    $config = $cliente === null ? (function (): array {
        Database::loadEnv();
        return LecturaFactura::configuracionDeEntorno();
    })() : LecturaFactura::configuracion([]);
    if (isset($opt['modelo'])) {
        $modelo = LecturaFactura::configuracion(['IA_LECTURA_MODELO' => (string) $opt['modelo']])['modelo'];
        if ($modelo === LecturaFactura::MODELO_DEFECTO && trim((string) $opt['modelo']) !== LecturaFactura::MODELO_DEFECTO) {
            echo "--modelo={$opt['modelo']}: no parece el identificador de un modelo (por ejemplo claude-opus-5-5).\n";
            return 2;
        }
        $config['modelo'] = $modelo;
    }
    if (isset($opt['esfuerzo'])) {
        $esfuerzo = strtolower(trim((string) $opt['esfuerzo']));
        if (!in_array($esfuerzo, LecturaFactura::ESFUERZOS, true)) {
            echo "--esfuerzo={$opt['esfuerzo']}: el esfuerzo es uno de " . implode(', ', LecturaFactura::ESFUERZOS) . ".\n";
            return 2;
        }
        $config['esfuerzo'] = $esfuerzo;
    }
    if (isset($opt['sin-fallbacks'])) {
        $config['fallbacks'] = false;
    }
    $max = isset($opt['max']) ? (string) $opt['max'] : '30';
    if (preg_match('/^\d{1,6}$/', $max) !== 1 || (int) $max <= 0) {
        echo "--max debe ser un numero mayor que 0.\n";
        return 2;
    }
    $rncEmpresa = preg_replace('/\D+/', '', (string) ($opt['rnc-empresa'] ?? '')) ?? '';

    $esperado = [];
    if (isset($opt['esperado'])) {
        $texto = is_file((string) $opt['esperado']) ? file_get_contents((string) $opt['esperado']) : false;
        $json = $texto === false ? null : json_decode($texto, true);
        if (!is_array($json)) {
            echo "--esperado={$opt['esperado']}: no pude leer un JSON en ese archivo.\n";
            return 2;
        }
        $esperado = $json;
    }

    $ruta = $pos[0];
    if (!file_exists($ruta)) {
        echo "La ruta no existe: {$ruta}\n";
        return 2;
    }
    $archivos = plf_archivos($ruta);
    $omitidosExt = plf_omitidos($ruta);
    if ($archivos === []) {
        echo "No encontre fotos ni PDF en {$ruta}.\n";
        return 2;
    }
    if (count($archivos) > (int) $max) {
        echo sprintf("Hay %d archivos y --max es %d: no se manda nada. Sube --max (cada lectura cuesta) o usa una carpeta con menos.\n", count($archivos), (int) $max);
        return 2;
    }

    if ($cliente === null) {
        $cliente = AnthropicClient::desdeEntorno();
    }
    if (!$cliente->tieneClaves()) {
        echo "No hay llaves de Anthropic: pon ANTHROPIC_API_KEYS (o ANTHROPIC_API_KEY) en el .env del repositorio o en el entorno.\n";
        return 3;
    }

    $hoy = (new DateTimeImmutable('now', new DateTimeZone('America/Santo_Domingo')))->format('Y-m-d');
    echo sprintf("Modelo %s, esfuerzo %s, fallbacks %s. %d archivo(s).\n", $config['modelo'], $config['esfuerzo'], $config['fallbacks'] ? 'si' : 'no', count($archivos));
    foreach ($omitidosExt as $nombre) {
        echo "Omitido (no es foto ni PDF por su extension): {$nombre}\n";
    }
    echo "\n";

    // respondio = llamadas que Anthropic contesto con 200 (de ellas salen los tokens, el costo y el tiempo);
    // leidos = las que ademas se pudieron interpretar como comprobante; conf = campos validos por confianza.
    $t = ['respondio' => 0, 'leidos' => 0, 'no_comprobante' => 0, 'fallaron' => 0, 'omitidos' => count($omitidosExt),
        'entrada' => 0, 'salida' => 0, 'costo' => 0.0, 'costo_n' => 0, 'seg' => 0.0, 'seg_max' => 0.0,
        'conf' => ['alta' => 0, 'media' => 0, 'baja' => 0], 'invalidos' => 0, 'bien' => 0, 'mal' => 0, 'sin_dato' => 0];
    foreach ($archivos as $archivo) {
        $nombre = basename($archivo);
        $tam = (int) @filesize($archivo);
        if ($tam <= 0) {
            echo "Omitido {$nombre}: el archivo esta vacio.\n\n";
            $t['omitidos']++;
            continue;
        }
        if ($tam > LecturaFactura::TOPE_BYTES) {
            echo sprintf("Omitido %s: pesa %s y el servidor solo acepta hasta %s MB (la web envia hasta 1.5 MB). Reduce la foto y vuelve a probar.\n\n", $nombre, plf_mb($tam), LecturaFactura::textoMb(LecturaFactura::TOPE_BYTES));
            $t['omitidos']++;
            continue;
        }
        $bytes = @file_get_contents($archivo);
        $mime = $bytes === false ? null : LecturaFactura::tipoDeContenido($bytes);
        if ($mime === null) {
            echo "Omitido {$nombre}: no es JPG, PNG, WebP ni PDF (se decide por el contenido, no por el nombre).\n\n";
            $t['omitidos']++;
            continue;
        }

        echo sprintf("== %s (%s, %s)\n", $nombre, $mime, plf_mb($tam));
        $pedido = LecturaFactura::construirPedido($mime, $bytes, $rncEmpresa, $config);
        $inicio = microtime(true);
        $r = $cliente->crearMensaje($pedido, LecturaFactura::PRESUPUESTO_SEG, LecturaFactura::cabecerasExtra($config));
        $seg = microtime(true) - $inicio;
        unset($pedido, $bytes);

        if (!$r['ok']) {
            echo sprintf("   FALLO la llamada a Anthropic: %s (HTTP %d) - %s\n\n", $r['codigo'], $r['status'], $r['error']);
            $t['fallaron']++;
            continue;
        }
        $tokens = LecturaFactura::tokensDe($r['datos']);
        $costo = plf_costo($config['modelo'], $tokens['entrada'], $tokens['salida']);
        $t['respondio']++;
        $t['entrada'] += $tokens['entrada'];
        $t['salida'] += $tokens['salida'];
        $t['seg'] += $seg;
        $t['seg_max'] = max($t['seg_max'], $seg);
        if ($costo !== null) {
            $t['costo'] += $costo;
            $t['costo_n']++;
        }
        echo sprintf("   %.1f s, llave %d%s, %d tokens de entrada y %d de salida, costo estimado %s\n", $seg, $r['llave'],
            $r['intentos'] === [] ? '' : ' (fallaron ' . count($r['intentos']) . ' antes)', $tokens['entrada'], $tokens['salida'],
            $costo === null ? 'n/d' : 'USD ' . number_format($costo, 4, '.', ''));

        $lectura = LecturaFactura::interpretar($r['datos'], $rncEmpresa, $hoy);
        if (!$lectura['ok']) {
            if ($lectura['codigo'] === 'NO_COMPROBANTE') {
                echo "   {$lectura['mensaje']}\n\n";
                $t['no_comprobante']++;
            } else {
                echo "   FALLO al interpretar la respuesta: {$lectura['codigo']}\n\n";
                $t['fallaron']++;
            }
            continue;
        }
        $t['leidos']++;

        $data = $lectura['data'];
        $cmp = isset($esperado[$nombre]) && is_array($esperado[$nombre]) ? plf_comparar($data, $esperado[$nombre]) : [];
        foreach (PLF_CAMPOS as $campo) {
            $c = $data['campos'][$campo];
            $estado = $c['valido'] ? 'valido' : 'NO valido: ' . ($c['motivo'] ?? '');
            $marca = isset($cmp[$campo]) ? ['ok' => '  [OK]', 'mal' => '  [MAL]', 'sin_dato' => '  [sin dato]'][$cmp[$campo]] : '';
            echo sprintf("   %-14s %-24s %-6s %s%s\n", $campo, plf_texto_valor($campo, $c), $c['confianza'], $estado, $marca);
            if ($c['valido']) {
                $t['conf'][$c['confianza']] = ($t['conf'][$c['confianza']] ?? 0) + 1;
            } else {
                $t['invalidos']++;
            }
        }
        foreach ($cmp as $resultado) {
            $t[['ok' => 'bien', 'mal' => 'mal', 'sin_dato' => 'sin_dato'][$resultado]]++;
        }
        $cu = $data['cuadre'];
        echo sprintf("   cuadre: %s (subtotal %s, otros cargos %s, diferencia %s)\n", $cu['estado'],
            $cu['subtotal'] === null ? '-' : number_format($cu['subtotal'], 2, '.', ''), number_format($cu['otros_cargos'], 2, '.', ''),
            $cu['diferencia'] === null ? '-' : number_format($cu['diferencia'], 2, '.', ''));
        echo '   proveedor (solo referencia): ' . ($data['nombre_proveedor'] ?? '-') . "\n";
        foreach ($data['avisos'] as $aviso) {
            echo "   aviso: {$aviso}\n";
        }
        echo "\n";
    }

    echo "== Resumen\n";
    echo sprintf("   archivos: %d leidos, %d no eran comprobante, %d fallaron, %d omitidos\n", $t['leidos'], $t['no_comprobante'], $t['fallaron'], $t['omitidos']);
    if ($t['leidos'] + $t['no_comprobante'] + $t['fallaron'] === 0) {
        echo "   No se leyo ningun archivo.\n";
        return 2;
    }
    echo sprintf("   tokens: %d de entrada, %d de salida\n", $t['entrada'], $t['salida']);
    echo '   costo estimado: ' . ($t['costo_n'] === 0 ? 'n/d (el modelo no esta en la tabla de tarifas)'
        : sprintf('USD %s (USD %s por factura)', number_format($t['costo'], 4, '.', ''), number_format($t['costo'] / $t['costo_n'], 4, '.', ''))) . "\n";
    if ($t['respondio'] > 0) {
        echo sprintf("   tiempo: %.1f s por factura en promedio, maximo %.1f s\n", $t['seg'] / $t['respondio'], $t['seg_max']);
    }
    if ($t['leidos'] > 0) {
        echo sprintf("   campos validos por confianza: alta %d, media %d, baja %d (los de confianza baja no rellenan el formulario); campos invalidos %d\n",
            $t['conf']['alta'], $t['conf']['media'], $t['conf']['baja'], $t['invalidos']);
    }
    if ($esperado !== []) {
        echo sprintf("   contra lo esperado: bien %d, MAL %d, sin dato %d\n", $t['bien'], $t['mal'], $t['sin_dato']);
        echo $t['mal'] > 0
            ? "   NO se cumple el criterio de aceptacion: hay datos aceptados que estan mal.\n"
            : "   Ningun dato aceptado esta mal.\n";
    }
    echo "   Nota: el costo es una estimacion (los tokens de pensamiento van dentro de la salida) y las fotos se mandaron tal cual, sin la reduccion de la web.\n";

    return $t['mal'] > 0 ? 1 : ($t['fallaron'] > 0 ? 4 : 0);
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    // chunk_size 1: el filtro corre en cada echo, asi que el progreso se ve a medida que se leen las facturas.
    ob_start(static fn (string $texto): string => plf_ascii($texto), 1);
    exit(plf_principal($argv));
}
