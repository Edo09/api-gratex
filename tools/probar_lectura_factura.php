<?php
/**
 * probar_lectura_factura.php — Lee facturas REALES con un proveedor de IA desde la linea de comandos, igual que lo hara la
 * API (POST /api/gastos/leer-factura), y muestra que leyo, si cada dato paso las reglas, los tokens, el costo estimado y el
 * tiempo. Sirve para medir ANTES de abrir la funcion a ninguna empresa, para comparar modelos (Opus 5.5, Sonnet 5.5 y
 * Haiku 5.5 de Anthropic; los de OpenAI y Gemini) y para probar un proveedor nuevo ANTES de ponerlo en la cadena
 * (IA_PROVEEDORES): ningun par proveedor-modelo entra a la cadena sin pasar esta prueba con facturas reales.
 * Lee con el mismo adaptador de proveedor que la API y las mismas reglas (LecturaFactura::interpretarTexto); mide UN
 * proveedor a la vez (--proveedor, anthropic por defecto), no la cadena entera.
 *
 * Origen (2026-12-12, docs/specs/lectura-factura-foto.md; 2026-12-13, docs/specs/ia-varios-proveedores.md): el criterio de
 * aceptacion es que, con ~20 facturas reales, ningun dato ACEPTADO (valido y con confianza alta o media) este mal. Esta
 * herramienta lo mide: con --esperado compara cada dato aceptado contra lo correcto y sale con codigo 1 si alguno esta mal.
 * El tiempo promedio y maximo por factura del resumen es de donde sale la calibracion del tiempo de cada proveedor en la
 * cadena (LecturaFacturaCadena::FRACCION_POR_PROVEEDOR).
 *
 * El perfil (2026-12-14, docs/specs/lectura-factura-gastos.md): con --perfil=gasto lee con las reglas del GASTO (LecturaGasto: el ticket,
 * el recibo o la factura del formulario «Registrar gasto», sin NCF ni fecha; RNC, total, ITBIS, bien o servicio, un concepto corto y si el
 * papel imprime ITBIS) y con --esperado compara esos datos y itbis_impreso. Sin --perfil, o con --perfil=compra, es lo de siempre.
 *
 * Solo CLI. Cada lectura GASTA dinero real de tu cuenta del proveedor (lo corre quien tiene las llaves; nadie mas debe
 * correrlo). No usa base de datos ni el contador mensual: es solo la llamada al proveedor y las reglas de LecturaFactura.
 *
 * Llaves: las del proveedor (ANTHROPIC_API_KEYS o ANTHROPIC_API_KEY; IA_<NOMBRE>_LLAVES para los demas) en el .env del
 * repositorio o en el entorno. Nunca se imprimen.
 *
 * Uso (PowerShell):
 *   php tools/probar_lectura_factura.php C:\facturas --rnc-empresa=130000001
 *   php tools/probar_lectura_factura.php C:\facturas\una.jpg --modelo=claude-sonnet-5-5 --esfuerzo=low
 *   php tools/probar_lectura_factura.php C:\facturas --proveedor=openai --modelo=<el modelo> --rnc-empresa=130000001
 *   php tools/probar_lectura_factura.php C:\facturas --esperado=C:\facturas\esperado.json
 *   php tools/probar_lectura_factura.php C:\tickets --perfil=gasto --rnc-empresa=130000001
 *
 * Las fotos se mandan tal cual estan (la web las reduce a 2000 px y <= 1.5 MB antes de enviarlas): si una pasa del tope
 * del servidor (3 MB) se omite con un aviso; reducela y vuelve a probar. La prueba de punta a punta, con la reduccion de
 * la web, es la de Demo Fiscalo.
 */

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFactura.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaGasto.php';
// IaProveedores trae a AnthropicClient, IaClienteLlaves, IaProveedor y los adaptadores.
require_once __DIR__ . '/../src/Utils/Ia/IaProveedores.php';

/**
 * USD por millon de tokens [entrada, salida]. Anthropic: tomadas el 2026-12-12 (Haiku: prompts de hasta 100K tokens); OpenAI y
 * Gemini: las del diseno (docs/specs/ia-varios-proveedores.md), del 2026-12-13. Es una estimacion; un modelo que no este aqui se
 * mide con --tarifa-entrada y --tarifa-salida.
 */
const PLF_TARIFAS = [
    'claude-opus-5-5' => [4.0, 20.0],
    'claude-sonnet-5-5' => [2.0, 10.0],
    'claude-haiku-5-5' => [0.10, 0.50],
    'gpt-6-luna' => [0.10, 0.50],
    'gpt-6.1-terra' => [1.0, 5.0],
    'gpt-6.2-sol' => [2.0, 10.0],
    'gpt-6.3-astra' => [8.0, 40.0],
    'gemini-3.5-flash-lite' => [0.30, 2.50],
    'gemini-4-hydrogen' => [1.50, 7.50],
    'gemini-3.8-flash' => [0.75, 3.75], // hasta el 2026-12-31; desde el 2027-01-01 son 1.50 y 7.50: actualizar esta linea
];
const PLF_EXTENSIONES = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
const PLF_OPCIONES = ['proveedor', 'modelo', 'esfuerzo', 'rnc-empresa', 'perfil', 'sin-fallbacks', 'tarifa-entrada', 'tarifa-salida', 'max', 'esperado', 'ayuda'];
const PLF_CAMPOS = ['rnc_proveedor', 'ncf', 'fecha', 'total', 'itbis', 'bien_servicio'];
/** Los datos que lee el perfil gasto (no lee NCF ni fecha); con --esperado se suma itbis_impreso, que es un hecho de la lectura y no un dato validado. */
const PLF_CAMPOS_GASTO = ['rnc_proveedor', 'total', 'itbis', 'bien_servicio'];

function plf_uso(): string
{
    return <<<'TXT'
Uso: php tools/probar_lectura_factura.php <archivo|carpeta> [opciones]

Lee una factura (JPG, PNG, WebP o PDF), o todas las de una carpeta, con un proveedor de IA como lo hace la API, y muestra
que leyo, si es valido, los tokens, el costo estimado y el tiempo. Cada lectura GASTA dinero real de tu cuenta del proveedor.
Llaves: ANTHROPIC_API_KEYS (o ANTHROPIC_API_KEY) para anthropic e IA_<NOMBRE>_LLAVES para los demas, en el .env del
repositorio o en el entorno.

Opciones:
  --proveedor=NOMBRE  el proveedor a medir (defecto: anthropic): openai, groq, gemini... Se mide aunque aun no este en
                      IA_PROVEEDORES: asi se prueba ANTES de ponerlo en la cadena. Usa sus variables IA_<NOMBRE>_LLAVES,
                      IA_<NOMBRE>_MODELO y, si no es openai, IA_<NOMBRE>_URL; si falta alguna, lo dice y sale con 3.
  --modelo=ID         modelo del proveedor elegido (defecto: IA_LECTURA_MODELO o claude-opus-5-5 con anthropic;
                      IA_<NOMBRE>_MODELO con los demas)
  --esfuerzo=NIVEL    solo anthropic: low | medium | high | xhigh | max (defecto: IA_LECTURA_ESFUERZO o medium)
  --sin-fallbacks     solo anthropic: no pedir el respaldo del servidor de Anthropic
  --tarifa-entrada=USD  tarifa en USD por millon de tokens de entrada y de salida, para estimar el costo de un modelo que
  --tarifa-salida=USD   no esta en la tabla de tarifas (o con otra tarifa); van juntas, con punto decimal
  --rnc-empresa=RNC   el RNC de la empresa que compra (para no confundirlo con el del emisor); opcional
  --perfil=PERFIL     compra (defecto): facturas de un proveedor, con NCF y fecha. gasto: tickets, recibos y facturas del formulario
                      Registrar gasto: lee RNC, total, ITBIS, bien o servicio, un concepto corto y si el papel imprime ITBIS; no
                      lee NCF ni fecha
  --max=N             maximo de archivos por corrida (defecto 30): un freno para no gastar de mas
  --esperado=ARCHIVO  JSON con lo correcto de cada factura, por nombre de archivo, para contar aciertos:
                      {"factura1.jpg": {"rnc_proveedor": "131234567", "ncf": "E310000000123",
                       "fecha": "2026-12-10", "total": 1180.00, "itbis": 180.00}}
                      Con --perfil=gasto: {"ticket1.jpg": {"rnc_proveedor": "131234567", "total": 4879.30, "itbis": 744.30,
                       "bien_servicio": 1, "itbis_impreso": true}} (el concepto no se compara).
                      Sale con codigo 1 si algun dato ACEPTADO (valido, confianza alta o media) esta mal.
  --ayuda             este texto

Codigos de salida: 0 bien, 1 hay datos aceptados mal, 2 uso o archivos, 3 sin llaves o proveedor sin configurar, 4 fallo alguna lectura.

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

/**
 * Costo estimado en USD: con la tarifa dada ([entrada, salida] por millon, la de la linea de comandos) o, sin ella, con la de
 * PLF_TARIFAS; null si el modelo no esta en la tabla y no se dio tarifa (no se inventa una).
 */
function plf_costo(string $modelo, int $entrada, int $salida, ?array $tarifa = null): ?float
{
    $t = $tarifa ?? (PLF_TARIFAS[$modelo] ?? null);
    return $t === null ? null : ($entrada * $t[0] + $salida * $t[1]) / 1000000;
}

/** Una tarifa de la linea de comandos (USD por millon de tokens): un numero de 0 a 100000 (con ese tope, ni infinito ni NAN pasan), o null. */
function plf_tarifa(string $valor): ?float
{
    if (!is_numeric($valor)) {
        return null;
    }
    $f = (float) $valor;
    return $f >= 0.0 && $f <= 100000.0 ? $f : null;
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
        case 'itbis_impreso':
            $e = is_bool($esperado) ? $esperado : filter_var($esperado, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return is_bool($leido) && $e !== null && $leido === $e;
        default:
            return trim((string) $leido) === trim((string) $esperado);
    }
}

/**
 * Cada dato esperado contra lo que salio: 'ok', 'mal' o 'sin_dato' (no se acepto: confianza baja, invalido o no leido;
 * eso no es un dato equivocado, es un campo que se rellena a mano). Solo se comparan los campos que vienen en $esperado.
 *
 * Con el perfil gasto se comparan PLF_CAMPOS_GASTO e itbis_impreso (un hecho de la lectura, no un dato que se acepte o no: sale 'ok' o
 * 'mal', nunca 'sin_dato'); el resto de lo esperado (ncf, fecha, concepto) se ignora.
 *
 * @param array $data      el data de LecturaFactura::interpretarTexto (o de LecturaGasto::interpretarTexto con el perfil gasto)
 * @param array $esperado  campo => valor correcto
 * @param string $perfil  LecturaFactura::PERFIL_COMPRA (defecto) o PERFIL_GASTO
 * @return array<string,string>
 */
function plf_comparar(array $data, array $esperado, string $perfil = LecturaFactura::PERFIL_COMPRA): array
{
    $permitidos = $perfil === LecturaFactura::PERFIL_GASTO ? array_merge(PLF_CAMPOS_GASTO, ['itbis_impreso']) : PLF_CAMPOS;
    $res = [];
    foreach ($esperado as $campo => $correcto) {
        if (!in_array($campo, $permitidos, true)) {
            continue;
        }
        if ($campo === 'itbis_impreso') {
            $res[$campo] = plf_igual($campo, $data['itbis_impreso'] ?? null, $correcto) ? 'ok' : 'mal';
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

/**
 * El proveedor que se mide: el mismo adaptador que usa la API, armado con la configuracion de la corrida (modelo, esfuerzo y
 * fallbacks de anthropic, ya con las opciones) y las variables de ESE proveedor, aunque no este en IA_PROVEEDORES (se mide
 * antes de ponerlo en la cadena). Un --modelo de otro proveedor que anthropic pisa a su IA_<NOMBRE>_MODELO.
 *
 * @param string $nombre  el del proveedor, ya validado y en minusculas
 * @param array $config  LecturaFactura::configuracion() con las opciones aplicadas
 * @param ?array $entorno  las variables a usar; null = las del proceso (el .env ya cargado)
 * @param ?callable $transporte  el transporte de los adaptadores (solo pruebas)
 * @param ?string $modelo  el --modelo; anthropic no lo lee de aqui (su modelo ya va en $config, validado)
 * @return array{0: ?IaProveedor, 1: ?string}  [el proveedor] o [null, el motivo por el que no se pudo armar (null si solo faltan las llaves de anthropic)]
 */
function plf_proveedor(string $nombre, array $config, ?array $entorno, ?callable $transporte, ?string $modelo = null): array
{
    $env = $entorno ?? IaProveedores::entornoActual([$nombre]);
    if ($modelo !== null) {
        $env['IA_' . strtoupper($nombre) . '_MODELO'] = $modelo;
    }
    $configuracion = IaProveedores::configuracion($env, $config, [$nombre]);
    $spec = $configuracion['proveedores'][0] ?? null;
    if ($spec === null) {
        foreach ($configuracion['omitidos'] as $omitido) {
            if (($omitido['nombre'] ?? null) === $nombre) {
                return [null, (string) $omitido['motivo']];
            }
        }
        return [null, null];
    }
    $proveedor = IaProveedores::construir($spec, $config, $transporte);
    return [$proveedor, $proveedor === null ? "Esta version no tiene el adaptador de \"{$nombre}\" ({$spec['adaptador']})." : null];
}

/** Lo que se dice cuando no hay con que medir ese proveedor: la variable que falta es la de ESE proveedor; nunca una llave. */
function plf_sin_proveedor(string $nombre, ?string $motivo): string
{
    if ($nombre === IaProveedores::ANTHROPIC) {
        return 'No hay llaves de Anthropic: pon ANTHROPIC_API_KEYS (o ANTHROPIC_API_KEY) en el .env del repositorio o en el entorno.';
    }
    return $motivo !== null
        ? "No se puede medir el proveedor \"{$nombre}\": {$motivo}"
        : "No hay llaves para el proveedor \"{$nombre}\": pon IA_" . strtoupper($nombre) . '_LLAVES en el .env del repositorio o en el entorno.';
}

/**
 * Cuerpo de la corrida: devuelve el codigo de salida. Las tres ultimas entradas son solo de las pruebas, y con cualquiera de
 * las dos primeras no se carga el .env ni se mira el entorno del proceso:
 *   $proveedor   un proveedor ya armado; se usa tal cual (con el, --modelo, --esfuerzo y --sin-fallbacks se validan, pero ya no lo
 *                cambian, y --proveedor solo pone el nombre del encabezado);
 *   $entorno     las variables del .env de mentira: la herramienta arma su proveedor como en produccion;
 *   $transporte  el transporte falso del adaptador (AnthropicClient o IaClienteLlaves; sin el, con $entorno, saldria a la red).
 */
function plf_principal(array $argv, ?IaProveedor $proveedor = null, ?array $entorno = null, ?callable $transporte = null): int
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
    foreach (['proveedor', 'modelo', 'esfuerzo', 'rnc-empresa', 'perfil', 'tarifa-entrada', 'tarifa-salida', 'max', 'esperado'] as $conValor) {
        if (isset($opt[$conValor]) && $opt[$conValor] === true) {
            echo "--{$conValor} necesita un valor: --{$conValor}=...\n";
            return 2;
        }
    }
    if (count($pos) !== 1) {
        echo plf_uso();
        return 2;
    }
    // Un --modelo en blanco es un error de uso con cualquier proveedor: sin esto, con otro proveedor se vería como un proveedor sin configurar.
    if (isset($opt['modelo']) && trim((string) $opt['modelo']) === '') {
        echo "--modelo necesita un valor: --modelo=...\n";
        return 2;
    }
    // El perfil con las mismas reglas que la ruta (LecturaFactura::perfilDe: exacto, sin mayusculas): uno que no se reconoce no gasta nada.
    $perfil = LecturaFactura::PERFIL_COMPRA;
    if (isset($opt['perfil'])) {
        $perfil = LecturaFactura::perfilDe((string) $opt['perfil']) ?? '';
        if ($perfil === '') {
            echo "--perfil={$opt['perfil']}: el perfil es compra (facturas de un proveedor, con NCF) o gasto (tickets y recibos de Registrar gasto).\n";
            return 2;
        }
    }
    $esGasto = $perfil === LecturaFactura::PERFIL_GASTO;
    $reglas = $esGasto ? LecturaGasto::class : LecturaFactura::class;
    $camposDelPerfil = $esGasto ? PLF_CAMPOS_GASTO : PLF_CAMPOS;
    $nombreProveedor = IaProveedores::ANTHROPIC;
    if (isset($opt['proveedor'])) {
        if (!IaProveedores::nombreValido((string) $opt['proveedor'])) {
            echo "--proveedor={$opt['proveedor']}: el nombre del proveedor lleva solo letras, numeros y guion bajo (hasta 30 caracteres) y no puede ser \"lectura\".\n";
            return 2;
        }
        $nombreProveedor = strtolower(trim((string) $opt['proveedor']));
    }
    $esAnthropic = $nombreProveedor === IaProveedores::ANTHROPIC;
    $tarifa = null;
    if (isset($opt['tarifa-entrada']) || isset($opt['tarifa-salida'])) {
        if (!isset($opt['tarifa-entrada'], $opt['tarifa-salida'])) {
            echo "--tarifa-entrada y --tarifa-salida van juntas: da las dos (USD por millon de tokens).\n";
            return 2;
        }
        $tarifas = ['tarifa-entrada' => plf_tarifa((string) $opt['tarifa-entrada']), 'tarifa-salida' => plf_tarifa((string) $opt['tarifa-salida'])];
        foreach ($tarifas as $nombreOpcion => $usd) {
            if ($usd === null) {
                echo "--{$nombreOpcion}={$opt[$nombreOpcion]}: debe ser un numero de 0 a 100000 (USD por millon de tokens, con punto decimal).\n";
                return 2;
            }
        }
        $tarifa = array_values($tarifas);
    }

    if ($entorno !== null) {
        $config = LecturaFactura::configuracion($entorno);
    } elseif ($proveedor !== null) {
        $config = LecturaFactura::configuracion([]);
    } else {
        Database::loadEnv();
        $config = LecturaFactura::configuracionDeEntorno();
    }
    // Con otro proveedor, el modelo va en su IA_<NOMBRE>_MODELO (plf_proveedor) y esfuerzo y fallbacks no existen.
    if (isset($opt['modelo']) && $esAnthropic) {
        $modelo = LecturaFactura::configuracion(['IA_LECTURA_MODELO' => (string) $opt['modelo']])['modelo'];
        if ($modelo === LecturaFactura::MODELO_DEFECTO && trim((string) $opt['modelo']) !== LecturaFactura::MODELO_DEFECTO) {
            echo "--modelo={$opt['modelo']}: no parece el identificador de un modelo (por ejemplo claude-opus-5-5).\n";
            return 2;
        }
        $config['modelo'] = $modelo;
    }
    if ($esAnthropic) {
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
    } else {
        foreach (['esfuerzo', 'sin-fallbacks'] as $soloAnthropic) {
            if (isset($opt[$soloAnthropic])) {
                echo "Aviso: --{$soloAnthropic} solo vale con --proveedor=anthropic; con {$nombreProveedor} se ignora.\n";
            }
        }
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

    $motivo = null;
    if ($proveedor === null) {
        [$proveedor, $motivo] = plf_proveedor($nombreProveedor, $config, $entorno, $transporte, isset($opt['modelo']) ? (string) $opt['modelo'] : null);
    }
    if ($proveedor === null || !$proveedor->tieneLlaves()) {
        echo plf_sin_proveedor($nombreProveedor, $motivo) . "\n";
        return 3;
    }
    $modelo = $proveedor->modelo();
    $nombreMostrado = isset($opt['proveedor']) ? $nombreProveedor : $proveedor->nombre();

    $hoy = (new DateTimeImmutable('now', new DateTimeZone('America/Santo_Domingo')))->format('Y-m-d');
    echo sprintf("Proveedor %s. %s %s%d archivo(s).\n", $nombreMostrado,
        $esAnthropic ? sprintf('Modelo %s, esfuerzo %s, fallbacks %s.', $modelo, $config['esfuerzo'], $config['fallbacks'] ? 'si' : 'no') : sprintf('Modelo %s.', $modelo),
        $esGasto ? 'Perfil gasto (ticket o recibo de Registrar gasto). ' : '',
        count($archivos));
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
        $pedido = $reglas::pedidoNeutro($mime, $bytes, $rncEmpresa);
        $inicio = microtime(true);
        $r = $proveedor->leer($pedido, LecturaFactura::PRESUPUESTO_SEG);
        $seg = microtime(true) - $inicio;
        unset($pedido, $bytes);

        if (!$r['ok']) {
            echo sprintf("   FALLO la llamada a %s: %s (HTTP %d) - %s\n\n", ucfirst($proveedor->nombre()), $r['codigo'], $r['status'], $r['error']);
            $t['fallaron']++;
            continue;
        }
        $tokens = ['entrada' => $r['entrada'], 'salida' => $r['salida']];
        $costo = plf_costo($modelo, $tokens['entrada'], $tokens['salida'], $tarifa);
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

        $lectura = $reglas::interpretarTexto($r['texto'], $r['termino'], $rncEmpresa, $hoy);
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
        $cmp = isset($esperado[$nombre]) && is_array($esperado[$nombre]) ? plf_comparar($data, $esperado[$nombre], $perfil) : [];
        foreach ($camposDelPerfil as $campo) {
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
        if ($esGasto) {
            echo '   concepto (solo referencia): ' . ($data['concepto'] ?? '-') . "\n";
            $marcaImpreso = isset($cmp['itbis_impreso']) ? ['ok' => '  [OK]', 'mal' => '  [MAL]'][$cmp['itbis_impreso']] : '';
            echo '   itbis impreso: ' . (($data['itbis_impreso'] ?? false) ? 'si' : 'no') . $marcaImpreso . "\n";
        }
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
    echo '   costo estimado: ' . ($t['costo_n'] === 0 ? 'n/d (el modelo no esta en la tabla de tarifas: da --tarifa-entrada y --tarifa-salida, en USD por millon de tokens)'
        : sprintf('USD %s (USD %s por factura)%s', number_format($t['costo'], 4, '.', ''), number_format($t['costo'] / $t['costo_n'], 4, '.', ''),
            $tarifa !== null ? ' con la tarifa de la linea de comandos' : '')) . "\n";
    if ($t['respondio'] > 0) {
        echo sprintf("   tiempo (%s): %.1f s por factura en promedio, maximo %.1f s\n", $nombreMostrado, $t['seg'] / $t['respondio'], $t['seg_max']);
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
