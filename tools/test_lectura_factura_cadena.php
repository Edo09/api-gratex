<?php
/**
 * test_lectura_factura_cadena.php — La cadena de proveedores de la lectura de facturas por foto
 * (src/Utils/Ia/LecturaFacturaCadena.php): en que orden se prueban los proveedores, cuando se pasa al siguiente, que se salta
 * con un PDF, cuanto tiempo recibe cada uno y que se anota. Sin red ni base de datos: los proveedores son falsos (con un
 * guion de resultados) y el reloj tambien.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «La cadena: reglas», 2 a 7). Lo que fija:
 *   - responde el primero y no se llama a nadie mas; si ninguna de sus llaves dio un 2xx, o dio un 2xx que no se puede usar
 *     (rechazo, cortado, sin texto, JSON ilegible), se pasa al SIGUIENTE PROVEEDOR (nunca a otra llave del mismo).
 *   - una respuesta que si se puede leer no avanza: «no es un comprobante», un RNC invalido o una confianza baja son la lectura.
 *   - PDF: los que no lo leen se saltan sin llamarlos; si no queda ninguno, SIN_PROVEEDORES.
 *   - tiempo: cada proveedor (menos el ultimo) recibe a lo sumo el 60 % de lo que queda; el ultimo, todo; no se empieza uno con
 *     menos de 3 s (salvo el primero); con un solo proveedor es el presupuesto entero, como hoy.
 *   - el resultado: tokens del que respondio (si ninguno, los del ultimo 2xx), codigo y proveedor del fallo, «contesto» si algun
 *     proveedor dio un 2xx inutilizable (el costo ya se pago).
 *   - el log: proveedor, modelo, codigo, HTTP e intento; nunca el archivo, lo que dijo el modelo ni una llave.
 *
 * Uso:
 *   php tools/test_lectura_factura_cadena.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/Ia/LecturaFacturaCadena.php';

const RNC_EMPRESA = '130000001';
const HOY = '2026-12-12';
// Llaves de mentira, que no se parecen a una real: el repositorio es publico.
const K1 = 'clave-falsa-uno-AAAA1111';
const K2 = 'clave-falsa-dos-BBBB2222';
const MARCA_ARCHIVO = 'MARCA-SECRETA-DEL-ARCHIVO';
const MARCA_TEXTO = 'TEXTO-SECRETO-DEL-MODELO';
const JPEG = "\xFF\xD8\xFF\xE0" . MARCA_ARCHIVO;
const PDF = "%PDF-1.4\n" . MARCA_ARCHIVO;

/** Un dato como lo devuelve el modelo: valor y confianza. */
function lf_campo($valor, string $conf = 'alta'): array
{
    return ['valor' => $valor, 'confianza' => $conf];
}

/** Lo que el modelo devuelve para una factura E31 sana; $cambios pisa claves de primer nivel. */
function lf_modelo(array $cambios = []): array
{
    return array_replace([
        'es_comprobante_fiscal' => true,
        'motivo_no_comprobante' => null,
        'nombre_proveedor' => 'Acme Comercial S.R.L.',
        'moneda' => 'DOP',
        'rnc_proveedor' => lf_campo('131-23456-7'),
        'ncf' => lf_campo('e31-0000000123'),
        'fecha' => lf_campo('2026-12-10'),
        'subtotal' => lf_campo(1000),
        'itbis' => lf_campo(180),
        'otros_cargos' => lf_campo(0),
        'total' => lf_campo(1180),
        'bien_servicio' => lf_campo(2),
    ], $cambios);
}

/** El reloj falso: avanza solo cuando un proveedor falso «gasta» tiempo. */
final class Reloj
{
    public float $t = 1000.0;

    public function __invoke(): float
    {
        return $this->t;
    }
}

/**
 * Un proveedor de mentira. $guion es una lista de pasos, uno por llamada: un resultado neutro, un Throwable (se lanza) o
 * ['gasta' => segundos, 'res' => resultado] (adelanta el reloj antes de contestar). Anota cada llamada.
 */
final class FalsoProveedor implements IaProveedor
{
    /** @var list<array{pedido:array,presupuesto:int}> */
    public array $llamadas = [];
    private array $guion;

    public function __construct(private string $nombre, private string $modelo, array $guion, private bool $llaves = true, private bool $pdf = true, private ?Reloj $reloj = null)
    {
        $this->guion = $guion;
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
        return $this->pdf;
    }

    public function leer(array $pedido, int $presupuestoSeg): array
    {
        $this->llamadas[] = ['pedido' => $pedido, 'presupuesto' => $presupuestoSeg];
        $paso = array_shift($this->guion);
        if ($paso === null) {
            return ic_fallo('FALLARON_TODAS', 599);   // se acabo el guion: la prueba lo notara por la cuenta de llamadas
        }
        if ($paso instanceof Throwable) {
            throw $paso;
        }
        if (isset($paso['gasta'], $paso['res'])) {
            if ($this->reloj !== null) {
                $this->reloj->t += (float) $paso['gasta'];
            }
            return $paso['res'];
        }
        return $paso;
    }
}

function ic_texto(array $cambios = []): string
{
    return (string) json_encode(lf_modelo($cambios), JSON_UNESCAPED_UNICODE);
}

/** Un 2xx con una factura sana (o con $cambios) y esos tokens. */
function ic_sana(array $cambios = [], int $entrada = 1200, int $salida = 340, int $llave = 1, array $intentos = []): array
{
    return ['ok' => true, 'status' => 200, 'texto' => ic_texto($cambios), 'termino' => 'normal', 'entrada' => $entrada, 'salida' => $salida, 'llave' => $llave, 'intentos' => $intentos];
}

/** Un 2xx con ese texto y ese fin: para lo que no se puede usar. */
function ic_2xx(?string $texto, string $termino = 'normal', int $entrada = 700, int $salida = 90): array
{
    return ['ok' => true, 'status' => 200, 'texto' => $texto, 'termino' => $termino, 'entrada' => $entrada, 'salida' => $salida, 'llave' => 1, 'intentos' => []];
}

/** El intento de una llave que fallo, como lo devuelve un adaptador. */
function ic_intento(int $llave, int $status, ?string $tipo, string $mensaje = 'algo fallo'): array
{
    return ['llave' => $llave, 'termina_en' => 'termina en 1111', 'status' => $status, 'tipo' => $tipo, 'mensaje' => $mensaje, 'request_id' => 'req_1'];
}

/** Ninguna llave dio un 2xx. */
function ic_fallo(string $codigo = 'FALLARON_TODAS', int $status = 500, array $intentos = [], string $error = 'no hubo respuesta util'): array
{
    return ['ok' => false, 'codigo' => $codigo, 'status' => $status, 'error' => $error, 'intentos' => $intentos];
}

function ic_gasta(float $segundos, array $res): array
{
    return ['gasta' => $segundos, 'res' => $res];
}

/** Los segundos que recibio cada proveedor en cada llamada (para que un fallo de tiempo se lea sin el pedido entero). */
function ic_presupuestos(FalsoProveedor ...$proveedores): array
{
    return array_map(static fn (FalsoProveedor $p): array => array_column($p->llamadas, 'presupuesto'), $proveedores);
}

function ic_cadena(array $proveedores, array $omitidos = [], ?Reloj $reloj = null, bool $explicita = false): LecturaFacturaCadena
{
    return new LecturaFacturaCadena($proveedores, $omitidos, $reloj ?? new Reloj(), $explicita);
}

/** Una lectura con el log capturado: [resultado, log]. Una excepcion escapando es un fallo de la prueba. */
function ic_leer(LecturaFacturaCadena $cadena, string $mime = 'image/jpeg', ?string $contenido = null, int $presupuesto = 45): array
{
    [$r, $excepcion, $log] = wa_con_log(static fn (): array => $cadena->leer($mime, $contenido ?? ($mime === 'application/pdf' ? PDF : JPEG), RNC_EMPRESA, HOY, $presupuesto));
    if ($excepcion !== null) {
        wa_chk('leer() no deja escapar excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
        return [['ok' => false, 'codigo' => 'EXCEPCION_EN_LA_PRUEBA', 'contesto' => false], $log];
    }
    return [$r, $log];
}

/** Corre $fn con esas variables puestas (por putenv y por $_ENV) y todas las IA_* y ANTHROPIC_* del proceso quitadas; al terminar, todo como estaba. */
function ic_con_entorno(array $enProceso, array $enEnv, callable $fn)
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

/** Lo que contesta Anthropic con una factura sana, para la cadena que sale del entorno. */
function ic_anthropic_200(): array
{
    return ['status' => 200, 'body' => json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => ic_texto()]], 'usage' => ['input_tokens' => 1200, 'output_tokens' => 340],
    ]), 'error' => ''];
}

echo "\nLas constantes\n";
wa_chk('cada proveedor (menos el ultimo) recibe a lo sumo el 60 % de lo que queda, y no se empieza uno con menos de 3 s',
    LecturaFacturaCadena::FRACCION_POR_PROVEEDOR === 0.6 && LecturaFacturaCadena::MIN_INTENTO_SEG === 3);

echo "\nOrden: responde el primero\n";
$a = new FalsoProveedor('a', 'modelo-a', [ic_sana([], 1200, 340)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_sana()]);
[$r, $log] = ic_leer(ic_cadena([$a, $b]));
wa_chk('responde el primero: ok, su nombre y modelo, llave 1, intento 1, fallidos vacio y sus tokens',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'a' && $r['modelo'] === 'modelo-a' && $r['llave'] === 1 && $r['intento'] === 1
    && $r['fallidos'] === [] && $r['entrada'] === 1200 && $r['salida'] === 340, $r);
wa_chk('...y el segundo nunca se llama; el primero, una sola vez', count($a->llamadas) === 1 && $b->llamadas === []);
wa_chk('la lectura es la de LecturaFactura::interpretarTexto', $r['lectura'] === LecturaFactura::interpretarTexto(ic_texto(), 'normal', RNC_EMPRESA, HOY) && $r['lectura']['ok'] === true, $r['lectura'] ?? null);
wa_chk('la forma exacta del resultado: sus claves y su orden', array_keys($r) === ['ok', 'lectura', 'proveedor', 'modelo', 'llave', 'intento', 'entrada', 'salida', 'fallidos'], array_keys($r));
wa_chk('una lectura que sale a la primera no escribe nada al log (como hoy)', $log === '', $log);

$a = new FalsoProveedor('a', 'modelo-a', [ic_fallo('FALLARON_TODAS', 401, [ic_intento(1, 401, 'authentication_error', 'llave invalida ' . K1)], 'Anthropic no dio una respuesta con ' . K1)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_sana([], 900, 80, 2)]);
[$r, $log] = ic_leer(ic_cadena([$a, $b]));
wa_chk('falla el primero sin 2xx y responde el segundo: intento 2, su llave, sus tokens y UN fallido con proveedor, modelo, http, tipo y codigo (sin mensajes)',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'b' && $r['modelo'] === 'modelo-b' && $r['intento'] === 2 && $r['llave'] === 2 && $r['entrada'] === 900 && $r['salida'] === 80
    && $r['fallidos'] === [['proveedor' => 'a', 'modelo' => 'modelo-a', 'http' => 401, 'tipo' => 'authentication_error', 'codigo' => 'FALLARON_TODAS']], $r);
wa_chk('el log nombra al proveedor que no sirvio, su modelo, el codigo, el HTTP y el intento, y al que respondio',
    str_contains($log, 'proveedor "a"') && str_contains($log, 'modelo-a') && str_contains($log, 'FALLARON_TODAS') && str_contains($log, 'HTTP 401') && str_contains($log, 'intento 1 de 2')
    && str_contains($log, 'proveedor "b"') && str_contains($log, 'respondió') && str_contains($log, 'intento 2 de 2'), $log);
wa_chk('...y ninguna llave', !str_contains($log, K1), $log);

$a = new FalsoProveedor('a', 'modelo-a', [ic_fallo('FALLARON_TODAS', 500)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_fallo('FALLARON_TODAS', 429, [ic_intento(1, 429, 'rate_limit_error'), ic_intento(2, 429, null)])]);
$c = new FalsoProveedor('c', 'modelo-c', [ic_sana([], 50, 5)]);
[$r, $log] = ic_leer(ic_cadena([$a, $b, $c]));
wa_chk('fallan dos y responde el tercero: intento 3 y los dos fallidos en orden; el tipo es el del ULTIMO intento de llave, o null si no hubo',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'c' && $r['intento'] === 3
    && $r['fallidos'] === [
        ['proveedor' => 'a', 'modelo' => 'modelo-a', 'http' => 500, 'tipo' => null, 'codigo' => 'FALLARON_TODAS'],
        ['proveedor' => 'b', 'modelo' => 'modelo-b', 'http' => 429, 'tipo' => null, 'codigo' => 'FALLARON_TODAS'],
    ], $r);
$b = new FalsoProveedor('b', 'modelo-b', [ic_fallo('FALLARON_TODAS', 429, [ic_intento(1, 500, null), ic_intento(2, 429, 'rate_limit_error')])]);
$c = new FalsoProveedor('c', 'modelo-c', [ic_sana()]);
[$r] = ic_leer(ic_cadena([new FalsoProveedor('a', 'modelo-a', [ic_fallo()]), $b, $c]));
wa_chk('...con intentos de llave, el tipo del ultimo', ($r['fallidos'][1]['tipo'] ?? null) === 'rate_limit_error', $r['fallidos'] ?? null);
$a = new FalsoProveedor('a', 'modelo-a', [ic_fallo()]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_sana()]);
[$r] = ic_leer(ic_cadena([$a, $b, new FalsoProveedor('c', 'modelo-c', [ic_sana()])]));
wa_chk('el que sigue al que respondio nunca se llama', count($a->llamadas) === 1 && count($b->llamadas) === 1 && ($r['proveedor'] ?? null) === 'b');

echo "\nUn 2xx que no se puede usar pasa al SIGUIENTE PROVEEDOR, nunca a otra llave\n";
foreach ([
    'rechazado' => [ic_2xx('{"x":1}', 'rechazado'), 'REHUSO'],
    'cortado por el tope de tokens' => [ic_2xx('{"es_comprobante_fiscal"', 'cortado'), 'TRUNCADA'],
    'sin texto' => [ic_2xx(null), 'SIN_CONTENIDO'],
    'solo espacios' => [ic_2xx("  \n"), 'SIN_CONTENIDO'],
    'texto que no es JSON' => [ic_2xx('Claro, aquí tienes'), 'JSON_ILEGIBLE'],
    'un objeto vacio' => [ic_2xx('{}'), 'JSON_ILEGIBLE'],
    'un arreglo' => [ic_2xx('[]'), 'JSON_ILEGIBLE'],
    'sin la bandera es_comprobante_fiscal' => [ic_2xx((string) json_encode(array_diff_key(lf_modelo(), ['es_comprobante_fiscal' => 1]))), 'JSON_ILEGIBLE'],
] as $nombre => [$inutil, $codigo]) {
    $a = new FalsoProveedor('a', 'modelo-a', [$inutil, ic_sana()]);
    $b = new FalsoProveedor('b', 'modelo-b', [ic_sana([], 900, 80)]);
    [$r, $log] = ic_leer(ic_cadena([$a, $b]));
    wa_chk("$nombre: pasa al segundo, que da la lectura; el primero se llamo UNA vez",
        ($r['ok'] ?? null) === true && $r['proveedor'] === 'b' && $r['intento'] === 2 && count($a->llamadas) === 1 && count($b->llamadas) === 1
        && $r['entrada'] === 900 && $r['salida'] === 80, $r);
    wa_chk("$nombre: fallidos[0] es del primero, con http 200, sin tipo y con el codigo $codigo",
        ($r['fallidos'] ?? null) === [['proveedor' => 'a', 'modelo' => 'modelo-a', 'http' => 200, 'tipo' => null, 'codigo' => $codigo]], $r['fallidos'] ?? null);
}

echo "\nUna lectura que se puede leer NO avanza al siguiente proveedor\n";
foreach ([
    'no es un comprobante' => [['es_comprobante_fiscal' => false, 'motivo_no_comprobante' => 'Es una cotización.'], 'NO_COMPROBANTE'],
    'un RNC que no valida' => [['rnc_proveedor' => lf_campo('abc')], null],
    'una confianza baja' => [['total' => lf_campo(1180, 'baja')], null],
    'una moneda que no es el peso' => [['moneda' => 'USD'], null],
] as $nombre => [$cambios, $codigo]) {
    $a = new FalsoProveedor('a', 'modelo-a', [ic_sana($cambios, 1200, 340)]);
    $b = new FalsoProveedor('b', 'modelo-b', [ic_sana()]);
    [$r, $log] = ic_leer(ic_cadena([$a, $b]));
    wa_chk("$nombre: ok:true del primero, el segundo sin llamar y sus tokens",
        ($r['ok'] ?? null) === true && $r['proveedor'] === 'a' && $r['intento'] === 1 && $b->llamadas === [] && $r['entrada'] === 1200 && $r['fallidos'] === [], $r);
    wa_chk("$nombre: la lectura es la de interpretarTexto" . ($codigo !== null ? " ($codigo)" : ''),
        $r['lectura'] === LecturaFactura::interpretarTexto(ic_texto($cambios), 'normal', RNC_EMPRESA, HOY) && ($codigo === null || ($r['lectura']['codigo'] ?? null) === $codigo), $r['lectura'] ?? null);
}

echo "\nNingun proveedor la pudo leer\n";
$a = new FalsoProveedor('a', 'modelo-a', [ic_fallo('FALLARON_TODAS', 500)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_fallo('FALLARON_TODAS', 503)]);
[$r, $log] = ic_leer(ic_cadena([$a, $b]));
wa_chk('todos fallan sin 2xx: ok:false, contesto false, FALLARON_TODAS, el status del ultimo, el ultimo proveedor y sus dos fallidos en orden, sin tokens',
    $r === ['ok' => false, 'contesto' => false, 'codigo' => 'FALLARON_TODAS', 'status' => 503, 'proveedor' => 'b', 'modelo' => 'modelo-b', 'entrada' => 0, 'salida' => 0, 'fallidos' => [
        ['proveedor' => 'a', 'modelo' => 'modelo-a', 'http' => 500, 'tipo' => null, 'codigo' => 'FALLARON_TODAS'],
        ['proveedor' => 'b', 'modelo' => 'modelo-b', 'http' => 503, 'tipo' => null, 'codigo' => 'FALLARON_TODAS'],
    ]], $r);
wa_chk('...en el log, una linea por proveedor que no sirvio', str_contains($log, 'proveedor "a"') && str_contains($log, 'proveedor "b"') && str_contains($log, 'HTTP 503') && str_contains($log, 'intento 2 de 2'), $log);
$a = new FalsoProveedor('a', 'modelo-a', [ic_fallo('SIN_TIEMPO', 0, [ic_intento(1, 500, null)])]);
[$r] = ic_leer(ic_cadena([$a]));
wa_chk('un solo proveedor que devuelve SIN_TIEMPO deja SIN_TIEMPO (la bitacora de hoy no cambia)', ($r['codigo'] ?? null) === 'SIN_TIEMPO' && $r['contesto'] === false && $r['status'] === 0, $r);
foreach (['SIN_LLAVES', 'PEDIDO_INVALIDO', 'FALLARON_TODAS'] as $codigo) {
    [$r] = ic_leer(ic_cadena([new FalsoProveedor('a', 'modelo-a', [ic_fallo($codigo, 0)])]));
    wa_chk("un solo proveedor con $codigo: ese mismo codigo (como lo daba AnthropicClient)", ($r['codigo'] ?? null) === $codigo && $r['contesto'] === false, $r);
}
$a = new FalsoProveedor('a', 'modelo-a', [ic_2xx(null, 'cortado', 700, 90)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_fallo('FALLARON_TODAS', 503)]);
[$r] = ic_leer(ic_cadena([$a, $b]));
wa_chk('uno con 2xx inutilizable y otro sin 2xx: contesto true, el codigo del 2xx, sus tokens, y proveedor, modelo y status del ULTIMO intento',
    $r === ['ok' => false, 'contesto' => true, 'codigo' => 'TRUNCADA', 'status' => 503, 'proveedor' => 'b', 'modelo' => 'modelo-b', 'entrada' => 700, 'salida' => 90, 'fallidos' => [
        ['proveedor' => 'a', 'modelo' => 'modelo-a', 'http' => 200, 'tipo' => null, 'codigo' => 'TRUNCADA'],
        ['proveedor' => 'b', 'modelo' => 'modelo-b', 'http' => 503, 'tipo' => null, 'codigo' => 'FALLARON_TODAS'],
    ]], $r);
$a = new FalsoProveedor('a', 'modelo-a', [ic_2xx('Claro, aquí tienes', 'normal', 500, 60)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_2xx(null, 'rechazado', 800, 10)]);
[$r] = ic_leer(ic_cadena([$a, $b]));
wa_chk('todos con 2xx inutilizable: contesto true, el codigo y los tokens del ULTIMO (un 2xx descartado antes no suma)',
    ($r['ok'] ?? null) === false && $r['contesto'] === true && $r['codigo'] === 'REHUSO' && $r['status'] === 200 && $r['proveedor'] === 'b' && $r['entrada'] === 800 && $r['salida'] === 10 && count($r['fallidos']) === 2, $r);
$a = new FalsoProveedor('a', 'modelo-a', [ic_2xx('Claro', 'normal', 500, 60)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_sana([], 900, 80, 1)]);
[$r] = ic_leer(ic_cadena([$a, $b]));
wa_chk('...y si el segundo si responde, los tokens son los del segundo y no suman los del primero', $r['entrada'] === 900 && $r['salida'] === 80, $r);

echo "\nUna excepcion del proveedor es un intento fallido, no un error de la lectura\n";
$a = new FalsoProveedor('a', 'modelo-a', [new RuntimeException('se cayo el adaptador')]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_sana()]);
[$r, $log] = ic_leer(ic_cadena([$a, $b]));
wa_chk('el primero lanza: ERROR_INTERNO en fallidos (http 0, sin tipo) y responde el segundo',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'b' && $r['fallidos'] === [['proveedor' => 'a', 'modelo' => 'modelo-a', 'http' => 0, 'tipo' => null, 'codigo' => 'ERROR_INTERNO']], $r);
wa_chk('el log dice la clase de la excepcion y el proveedor', str_contains($log, 'RuntimeException') && str_contains($log, 'proveedor "a"') && str_contains($log, 'ERROR_INTERNO'), $log);
[$r] = ic_leer(ic_cadena([new FalsoProveedor('a', 'modelo-a', [new TypeError('x')])]));
wa_chk('si el unico proveedor lanza: ok:false, ERROR_INTERNO, sin contesto, y la excepcion no escapa (hasta un Error)', ($r['ok'] ?? null) === false && $r['codigo'] === 'ERROR_INTERNO' && $r['contesto'] === false && $r['status'] === 0, $r);
[$r, $log] = ic_leer(ic_cadena([new FalsoProveedor('a', 'modelo-a', [new RuntimeException("boom con la llave " . K1 . " y\nun salto de linea " . str_repeat('Z', 400))])]));
wa_chk('el mensaje de la excepcion sale limpio al log: sin la llave (hay que enmascarar lo largo), sin saltos de linea y recortado',
    !str_contains($log, K1) && substr_count(rtrim($log), "\n") === 0 && !str_contains($log, str_repeat('Z', 130)), $log);
[$r] = ic_leer(ic_cadena([new FalsoProveedor('a', 'modelo-a', [[]]), new FalsoProveedor('b', 'modelo-b', [ic_sana()])]));
wa_chk('un proveedor que devuelve algo sin forma cuenta como intento fallido ERROR_INTERNO', ($r['ok'] ?? null) === true && ($r['fallidos'][0]['codigo'] ?? null) === 'ERROR_INTERNO', $r);

echo "\nPDF: los que no lo leen se saltan sin llamarlos\n";
$anthropic = new FalsoProveedor('anthropic', 'modelo-a', [ic_fallo('FALLARON_TODAS', 500)], true, true);
$compatible = new FalsoProveedor('openai', 'modelo-o', [ic_sana()], true, false);
$cadenaPdf = ic_cadena([$anthropic, $compatible]);
[$r] = ic_leer($cadenaPdf, 'application/pdf');
wa_chk('[anthropic (lee), openai (no lee)] con un PDF: solo se llama al primero; si falla, no se llama al segundo, nunca',
    ($r['ok'] ?? null) === false && $r['codigo'] === 'FALLARON_TODAS' && $r['proveedor'] === 'anthropic' && count($anthropic->llamadas) === 1 && $compatible->llamadas === [] && count($r['fallidos']) === 1, $r);
wa_chk('...y el pedido lleva el PDF', ($anthropic->llamadas[0]['pedido']['mime'] ?? null) === 'application/pdf' && ($anthropic->llamadas[0]['pedido']['contenido'] ?? null) === PDF);
wa_chk('...y como es el unico elegible (aunque no sea el ultimo de la cadena) recibe todo el presupuesto, no el 60 %', ($anthropic->llamadas[0]['presupuesto'] ?? null) === 45, ic_presupuestos($anthropic));
$anthropic = new FalsoProveedor('anthropic', 'modelo-a', [ic_fallo('FALLARON_TODAS', 500)], true, true);
$compatible = new FalsoProveedor('openai', 'modelo-o', [ic_sana()], true, false);
[$r] = ic_leer(ic_cadena([$anthropic, $compatible]), 'image/png', "\x89PNG\r\n\x1a\n" . MARCA_ARCHIVO);
wa_chk('con una imagen los dos son elegibles: falla el primero y responde el segundo (que no lee PDF)', ($r['ok'] ?? null) === true && $r['proveedor'] === 'openai' && $r['intento'] === 2 && count($anthropic->llamadas) === 1, $r);
$compatible = new FalsoProveedor('openai', 'modelo-o', [ic_sana()], true, false);
[$r, $log] = ic_leer(ic_cadena([$compatible]), 'application/pdf');
wa_chk('[openai] con un PDF: ok:false, sin contesto, SIN_PROVEEDORES, sin llamar a nadie y sin proveedor ni tokens',
    $r === ['ok' => false, 'contesto' => false, 'codigo' => 'SIN_PROVEEDORES', 'status' => 0, 'proveedor' => null, 'modelo' => null, 'entrada' => 0, 'salida' => 0, 'fallidos' => []] && $compatible->llamadas === [], $r);
$sinLlaves = new FalsoProveedor('sin', 'modelo-s', [ic_sana()], false, true);
$conLlaves = new FalsoProveedor('con', 'modelo-c', [ic_sana()], true, true);
[$r] = ic_leer(ic_cadena([$sinLlaves, $conLlaves]));
wa_chk('un proveedor sin llaves no se llama; el siguiente es el primer intento (intento 1: es el ordinal entre los elegibles) y recibe todo el presupuesto',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'con' && $r['intento'] === 1 && $r['fallidos'] === [] && $sinLlaves->llamadas === [] && $conLlaves->llamadas[0]['presupuesto'] === 45, $r);
[$r] = ic_leer(ic_cadena([new FalsoProveedor('sin', 'modelo-s', [ic_sana()], false, true)]));
wa_chk('si ninguno tiene llaves: SIN_PROVEEDORES', ($r['codigo'] ?? null) === 'SIN_PROVEEDORES' && $r['contesto'] === false, $r);
[$r] = ic_leer(ic_cadena([]));
wa_chk('una cadena vacia: SIN_PROVEEDORES, sin lanzar', ($r['ok'] ?? null) === false && ($r['codigo'] ?? null) === 'SIN_PROVEEDORES', $r);

$lee = new FalsoProveedor('lee', 'm', [], true, true);
$noLee = new FalsoProveedor('nolee', 'm', [], true, false);
$leeSinLlaves = new FalsoProveedor('leesin', 'm', [], false, true);
wa_chk('hayProveedores: al menos uno con llaves (lea o no PDF)', ic_cadena([$lee])->hayProveedores() && ic_cadena([$noLee])->hayProveedores() && ic_cadena([$leeSinLlaves, $noLee])->hayProveedores());
wa_chk('hayProveedores: sin proveedores o sin llaves, no', !ic_cadena([])->hayProveedores() && !ic_cadena([$leeSinLlaves])->hayProveedores());
wa_chk('algunoLeePdf: uno con llaves que lee', ic_cadena([$noLee, $lee])->algunoLeePdf() && ic_cadena([$lee])->algunoLeePdf());
wa_chk('algunoLeePdf: ninguno que lea, o el que lee no tiene llaves, no', !ic_cadena([$noLee])->algunoLeePdf() && !ic_cadena([$noLee, $leeSinLlaves])->algunoLeePdf() && !ic_cadena([])->algunoLeePdf());
wa_chk('nombres: los de todos los proveedores, en orden', ic_cadena([$lee, $leeSinLlaves, $noLee])->nombres() === ['lee', 'leesin', 'nolee']);
wa_chk('lo que no es un IaProveedor se ignora al armar la cadena', (new LecturaFacturaCadena([$lee, 'x', null, 5, new stdClass()]))->nombres() === ['lee']);

echo "\nTiempo (reloj falso)\n";
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a], [], $reloj));
wa_chk('un solo proveedor recibe todo el presupuesto (45)', ($a->llamadas[0]['presupuesto'] ?? null) === 45, ic_presupuestos($a));
foreach ([1 => 1, 0 => 1, -5 => 1, 30 => 30] as $presupuesto => $recibe) {
    $reloj = new Reloj();
    $a = new FalsoProveedor('a', 'm-a', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
    ic_leer(ic_cadena([$a], [], $reloj), 'image/jpeg', null, $presupuesto);
    wa_chk("el primero se llama aunque el presupuesto sea de $presupuesto s: recibe $recibe", ($a->llamadas[0]['presupuesto'] ?? null) === $recibe, ic_presupuestos($a));
}
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(20.0, ic_fallo())], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a, $b], [], $reloj));
wa_chk('dos proveedores con 45 s: el primero recibe 27 (el 60 %) y, si gasto 20, el segundo (el ultimo) recibe los 25 que quedan',
    ($a->llamadas[0]['presupuesto'] ?? null) === 27 && ($b->llamadas[0]['presupuesto'] ?? null) === 25, ic_presupuestos($a, $b));
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(5.0, ic_fallo())], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(10.0, ic_fallo())], true, true, $reloj);
$c = new FalsoProveedor('c', 'm-c', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a, $b, $c], [], $reloj));
wa_chk('tres con 45 s: 27; despues el 60 % de lo que quede (40 s -> 24); el ultimo, el resto (30)',
    ($a->llamadas[0]['presupuesto'] ?? null) === 27 && ($b->llamadas[0]['presupuesto'] ?? null) === 24 && ($c->llamadas[0]['presupuesto'] ?? null) === 30, ic_presupuestos($a, $b, $c));
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(41.0, ic_fallo())], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_fallo())], true, true, $reloj);
$c = new FalsoProveedor('c', 'm-c', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a, $b, $c], [], $reloj));
wa_chk('con 4 s restantes y mas proveedores por delante, el siguiente recibe 3 (el minimo) y el ultimo los 4 que queden',
    ($b->llamadas[0]['presupuesto'] ?? null) === 3 && ($c->llamadas[0]['presupuesto'] ?? null) === 4, ic_presupuestos($b, $c));
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(43.0, ic_fallo('FALLARON_TODAS', 502))], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
[$r, $log] = ic_leer(ic_cadena([$a, $b], [], $reloj));
wa_chk('con 2 s restantes despues del primero: no se llama al segundo y sale SIN_TIEMPO (con el proveedor y status del ultimo intento)',
    $b->llamadas === [] && ($r['ok'] ?? null) === false && $r['codigo'] === 'SIN_TIEMPO' && $r['contesto'] === false && $r['status'] === 502 && $r['proveedor'] === 'a', $r);
wa_chk('...y el log dice que se acabo el tiempo', str_contains($log, 'sin tiempo'), $log);
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(43.0, ic_2xx(null, 'cortado', 700, 90))], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
[$r] = ic_leer(ic_cadena([$a, $b], [], $reloj));
wa_chk('...pero si el primero dio un 2xx inutilizable, se conserva su codigo (TRUNCADA), contesto y sus tokens',
    $b->llamadas === [] && ($r['codigo'] ?? null) === 'TRUNCADA' && $r['contesto'] === true && $r['entrada'] === 700 && $r['salida'] === 90, $r);
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(42.0, ic_fallo())], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a, $b], [], $reloj));
wa_chk('con 3 s justos si se llama al siguiente (menos de 3 no) y recibe 3', ($b->llamadas[0]['presupuesto'] ?? null) === 3, ic_presupuestos($b));
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(42.01, ic_fallo())], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a, $b], [], $reloj));
wa_chk('con 2,99 s restantes no se llama', $b->llamadas === []);
foreach ([['gasta' => 3.0, 'segundos' => 2, 'llamado' => false], ['gasta' => 1.0, 'segundos' => 4, 'llamado' => true]] as $caso) {
    $reloj = new Reloj();
    $a = new FalsoProveedor('a', 'm-a', [ic_gasta($caso['gasta'], ic_fallo())], true, true, $reloj);
    $b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
    ic_leer(ic_cadena([$a, $b], [], $reloj), 'image/jpeg', null, 5);
    // Lo que no puede pasar de 5 es el tiempo: lo que el primero gasto de verdad mas lo que recibe el segundo.
    $tiempo = $caso['gasta'] + ($b->llamadas[0]['presupuesto'] ?? 0);
    wa_chk('presupuesto de 5 s con dos proveedores: el primero recibe 3; si gasta ' . $caso['gasta'] . ', el segundo ' . ($caso['llamado'] ? 'recibe ' . $caso['segundos'] : 'no se llama') . ' y el tiempo total nunca pasa de 5',
        ($a->llamadas[0]['presupuesto'] ?? null) === 3 && (count($b->llamadas) === 1) === $caso['llamado'] && ($b->llamadas[0]['presupuesto'] ?? $caso['segundos']) === $caso['segundos'] && $tiempo <= 5, ic_presupuestos($a, $b));
}
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_gasta(0.0, ic_fallo())], false, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_gasta(0.0, ic_fallo())], true, false, $reloj);
$c = new FalsoProveedor('c', 'm-c', [ic_gasta(0.0, ic_sana())], true, true, $reloj);
ic_leer(ic_cadena([$a, $b, $c], [], $reloj), 'application/pdf');
wa_chk('«el ultimo» es el ultimo ELEGIBLE: con un PDF, saltados el que no tiene llaves y el que no lo lee, el unico que queda recibe todo (45)',
    $a->llamadas === [] && $b->llamadas === [] && ($c->llamadas[0]['presupuesto'] ?? null) === 45, ic_presupuestos($a, $b, $c));

$valores = [1000.0, 999.0];   // el segundo reloj() va UN SEGUNDO ATRAS (se corrigio la hora del servidor): quedarian 46 s de un presupuesto de 45
$a = new FalsoProveedor('a', 'm-a', [ic_sana()]);
ic_leer(new LecturaFacturaCadena([$a], [], static function () use (&$valores): float {
    return array_shift($valores) ?? 1000.0;
}));
wa_chk('un reloj que retrocede (se corrigio la hora del servidor) no da a nadie mas que el presupuesto entero (45)', ($a->llamadas[0]['presupuesto'] ?? null) === 45, ic_presupuestos($a));
$valores = [1000.0, 999.0, 999.0];
$a = new FalsoProveedor('a', 'm-a', [ic_fallo()]);
$b = new FalsoProveedor('b', 'm-b', [ic_sana()]);
ic_leer(new LecturaFacturaCadena([$a, $b], [], static function () use (&$valores): float {
    return array_shift($valores) ?? 999.0;
}));
wa_chk('...ni con dos proveedores: el primero el 60 % del presupuesto (27) y el ultimo, como mucho, los 45 (nunca 46)', ($a->llamadas[0]['presupuesto'] ?? null) === 27 && ($b->llamadas[0]['presupuesto'] ?? 99) <= 45, ic_presupuestos($a, $b));

echo "\nEl pedido neutro: el mismo para todos\n";
$reloj = new Reloj();
$a = new FalsoProveedor('a', 'm-a', [ic_fallo()], true, true, $reloj);
$b = new FalsoProveedor('b', 'm-b', [ic_fallo()], true, true, $reloj);
$c = new FalsoProveedor('c', 'm-c', [ic_sana()], true, true, $reloj);
ic_leer(ic_cadena([$a, $b, $c], [], $reloj));
$pa = $a->llamadas[0]['pedido'] ?? [];
wa_chk('los tres reciben exactamente el mismo pedido', $pa === ($b->llamadas[0]['pedido'] ?? null) && $pa === ($c->llamadas[0]['pedido'] ?? null) && $pa !== []);
wa_chk('el pedido es LecturaFactura::pedidoNeutro: los bytes tal cual, las instrucciones con el RNC y 8000 tokens',
    $pa === LecturaFactura::pedidoNeutro('image/jpeg', JPEG, RNC_EMPRESA) && $pa['contenido'] === JPEG && str_contains($pa['instrucciones'], RNC_EMPRESA) && $pa['maxTokens'] === 8000, array_keys($pa));

echo "\nLa cadena que sale del entorno (desdeEntorno)\n";
$llamadas = [];
$transporte = static function (string $clave, string $json, int $timeoutSeg, array $extra = []) use (&$llamadas): array {
    $llamadas[] = ['clave' => $clave, 'json' => $json, 'timeout' => $timeoutSeg, 'extra' => $extra];
    return ic_anthropic_200();
};
[$cadena, $excepcion, $log] = wa_con_log(static fn (): LecturaFacturaCadena => ic_con_entorno([], [], static fn (): LecturaFacturaCadena => LecturaFacturaCadena::desdeEntorno($transporte)));
wa_chk('sin nada en el entorno: no hay proveedores, nombres() vacio, no puede leer PDF y desdeEntorno no escribe al log',
    $excepcion === null && !$cadena->hayProveedores() && $cadena->nombres() === [] && !$cadena->algunoLeePdf() && $log === '', $excepcion === null ? $log : get_class($excepcion));
[$r, $log] = ic_leer($cadena);
wa_chk('...y leer() da SIN_PROVEEDORES y anota que anthropic se omitio (le faltan las llaves)',
    ($r['codigo'] ?? null) === 'SIN_PROVEEDORES' && str_contains($log, 'proveedor "anthropic" omitido') && str_contains($log, 'ANTHROPIC_API_KEYS') && $llamadas === [], [$r, $log]);

$cadena = ic_con_entorno(['ANTHROPIC_API_KEYS' => K1], [], static fn (): LecturaFacturaCadena => LecturaFacturaCadena::desdeEntorno($transporte));
wa_chk('solo ANTHROPIC_API_KEYS (lo de hoy): nombres() = [anthropic], con proveedores y lee PDF', $cadena->nombres() === ['anthropic'] && $cadena->hayProveedores() && $cadena->algunoLeePdf());
[$r, $log] = ic_leer($cadena);
wa_chk('...y lee con el transporte dado, con su llave y el modelo de siempre (claude-opus-5-5), sin escribir al log',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'anthropic' && $r['modelo'] === 'claude-opus-5-5' && $r['intento'] === 1 && $r['entrada'] === 1200 && $r['salida'] === 340
    && count($llamadas) === 1 && $llamadas[0]['clave'] === K1 && (json_decode($llamadas[0]['json'], true)['model'] ?? null) === 'claude-opus-5-5' && $log === '', [$r, $log]);
$llamadas = [];
$cadena = ic_con_entorno(['ANTHROPIC_API_KEY' => K1, 'ANTHROPIC_API_KEYS' => K2, 'IA_LECTURA_MODELO' => 'claude-sonnet-5-5', 'IA_LECTURA_FALLBACKS' => '0'], [], static fn (): LecturaFacturaCadena => LecturaFacturaCadena::desdeEntorno($transporte));
[$r] = ic_leer($cadena);
wa_chk('IA_LECTURA_MODELO e IA_LECTURA_FALLBACKS del entorno llegan a anthropic', ($r['modelo'] ?? null) === 'claude-sonnet-5-5' && (json_decode($llamadas[0]['json'] ?? '{}', true)['model'] ?? null) === 'claude-sonnet-5-5' && ($llamadas[0]['extra'] ?? null) === [], [$r, $llamadas]);

$llamadas = [];
$cadena = ic_con_entorno(['IA_PROVEEDORES' => 'anthropic,openai', 'ANTHROPIC_API_KEYS' => K1, 'IA_OPENAI_LLAVES' => K2], [], static fn (): LecturaFacturaCadena => LecturaFacturaCadena::desdeEntorno($transporte));
wa_chk('openai con llaves pero sin IA_OPENAI_MODELO queda fuera de la cadena: nombres() = [anthropic]', $cadena->nombres() === ['anthropic'] && $cadena->hayProveedores());
[$r1, $log1] = ic_leer($cadena);
[$r2, $log2] = ic_leer($cadena);
wa_chk('leer() anota el proveedor omitido, con su variable, UNA vez por lectura',
    substr_count($log1, 'proveedor "openai" omitido') === 1 && str_contains($log1, 'IA_OPENAI_MODELO') && substr_count($log2, 'proveedor "openai" omitido') === 1 && ($r1['ok'] ?? null) === true && ($r2['ok'] ?? null) === true, [$log1, $log2]);
wa_chk('...y el log no lleva ninguna llave', !str_contains($log1 . $log2, K1) && !str_contains($log1 . $log2, K2));

$cadena = ic_con_entorno(['IA_PROVEEDORES' => 'lectura', 'ANTHROPIC_API_KEYS' => K1], [], static fn (): LecturaFacturaCadena => LecturaFacturaCadena::desdeEntorno($transporte));
wa_chk('IA_PROVEEDORES sin ningun nombre valido: la cadena queda vacia y no se vuelve a anthropic', !$cadena->hayProveedores() && $cadena->nombres() === []);

echo "\nLa funcion apagada por una lista torcida no se calla (avisarSiApagada)\n";
// Las puertas de la ruta (POST) y del branding (GET) cierran ANTES de leer(), que es donde se anotan los omitidos: sin este
// aviso, un IA_PROVEEDORES mal escrito apaga la funcion (el boton desaparece, la ruta contesta 503) sin una sola linea de log.
// Con la lista sin poner (la funcion sin configurar: lo que hay hoy en produccion) tiene que callar: el branding de TODAS las
// empresas lo llama en cada carga de pantalla.
$avisar = static function (array $env) use ($transporte): array {
    [$res, $excepcion, $log] = wa_con_log(static fn (): array => ic_con_entorno($env, [], static function () use ($transporte): array {
        $cadena = LecturaFacturaCadena::desdeEntorno($transporte);
        return [$cadena->hayProveedores(), $cadena->avisarSiApagada()];
    }));
    if ($excepcion !== null) {
        wa_chk('avisarSiApagada() no deja escapar excepciones', false, get_class($excepcion) . ': ' . $excepcion->getMessage());
        return [[null, null], $log];
    }
    return [$res, $log];
};
[$res, $log] = $avisar(['IA_PROVEEDORES' => 'antropic', 'ANTHROPIC_API_KEYS' => K1]);
wa_chk('IA_PROVEEDORES mal escrito («antropic»): la funcion queda apagada y avisarSiApagada() lo dice, con el motivo y la variable que falta',
    $res === [false, true] && str_contains($log, 'proveedor "antropic" omitido') && str_contains($log, 'IA_ANTROPIC_LLAVES') && str_contains($log, 'IA_PROVEEDORES') && str_contains($log, 'apagada'), [$res, $log]);
wa_chk('...son dos lineas (el omitido y el resumen) y ninguna lleva una llave', substr_count(trim($log), "\n") === 1 && !str_contains($log, K1), $log);
[$res, $log] = $avisar(['IA_PROVEEDORES' => 'openai', 'IA_OPENAI_LLAVES' => K2]);
wa_chk('openai con llaves pero sin IA_OPENAI_MODELO: lo mismo, y el motivo nombra IA_OPENAI_MODELO sin la llave',
    $res === [false, true] && str_contains($log, 'proveedor "openai" omitido') && str_contains($log, 'IA_OPENAI_MODELO') && str_contains($log, 'apagada') && !str_contains($log, K2), [$res, $log]);
[$res, $log] = $avisar(['IA_PROVEEDORES' => ',']);
wa_chk('IA_PROVEEDORES con solo comas (no nombra a nadie): apagada y lo dice, sin lineas de omitido',
    $res === [false, true] && str_contains($log, 'IA_PROVEEDORES') && str_contains($log, 'apagada') && !str_contains($log, 'omitido'), [$res, $log]);
[$res, $log] = $avisar([]);
wa_chk('sin nada en el entorno (la funcion sin configurar) NO escribe nada', $res === [false, false] && $log === '', [$res, $log]);
[$res, $log] = $avisar(['IA_PROVEEDORES' => '# solo un comentario']);
wa_chk('IA_PROVEEDORES con solo un comentario cuenta como no puesta: silencio', $res === [false, false] && $log === '', [$res, $log]);
[$res, $log] = $avisar(['ANTHROPIC_API_KEYS' => K1]);
wa_chk('con la cadena prendida (lo de hoy) tampoco escribe nada', $res === [true, false] && $log === '', [$res, $log]);
[$res, $log] = $avisar(['IA_PROVEEDORES' => 'anthropic,openai', 'ANTHROPIC_API_KEYS' => K1, 'IA_OPENAI_LLAVES' => K2]);
wa_chk('con un proveedor sano y otro incompleto la funcion sigue prendida y no avisa (el omitido se anota en cada lectura)', $res === [true, false] && $log === '', [$res, $log]);

[$r, $excepcion, $log] = wa_con_log(static fn (): bool => ic_cadena([], [['nombre' => 'x', 'motivo' => 'Falta IA_X_MODELO.']], null, false)->avisarSiApagada());
wa_chk('una cadena que NO se escribio a mano no avisa aunque traiga omitidos', $excepcion === null && $r === false && $log === '', [$r, $log]);
[$r, $excepcion, $log] = wa_con_log(static fn (): bool => ic_cadena([], [['nombre' => 'x', 'motivo' => 'Falta IA_X_MODELO.']], null, true)->avisarSiApagada());
wa_chk('una escrita a mano y sin proveedores avisa: el omitido y que esta apagada', $excepcion === null && $r === true && str_contains($log, 'proveedor "x" omitido: Falta IA_X_MODELO.') && str_contains($log, 'apagada'), [$r, $log]);
$sano = new FalsoProveedor('sano', 'modelo-sano', [ic_sana()]);
[$r, $excepcion, $log] = wa_con_log(static fn (): bool => ic_cadena([$sano], [['nombre' => 'x', 'motivo' => 'Falta IA_X_MODELO.']], null, true)->avisarSiApagada());
wa_chk('una escrita a mano con un proveedor que sirve no avisa', $excepcion === null && $r === false && $log === '', [$r, $log]);
[$r, $excepcion, $log] = wa_con_log(static fn (): bool => ic_cadena([new FalsoProveedor('sin-llaves', 'm', [], false)], [], null, true)->avisarSiApagada());
wa_chk('una escrita a mano cuyo unico proveedor no tiene llaves avisa (solo el resumen)', $excepcion === null && $r === true && str_contains($log, 'apagada') && !str_contains($log, 'omitido'), [$r, $log]);

echo "\nLo que un proveedor devuelve no llega tal cual a «fallidos» ni al log\n";
// El tipo de un error lo escribe el servidor remoto (Anthropic lo manda en error.type): solo pasa si parece un identificador.
foreach ([
    'un tipo con salto de linea y texto detras' => ["authentication_error\n" . MARCA_TEXTO, null],
    'un tipo que es una frase' => ['rate limit ' . MARCA_TEXTO, null],
    'un tipo de 65 caracteres' => [str_repeat('a', 65), null],
    'un tipo vacio' => ['', null],
    'un tipo que no es texto' => [['x'], null],
    'un tipo con un salto de linea al final' => ["rate_limit_error\n", null],
    'un tipo normal de Anthropic' => ['rate_limit_error', 'rate_limit_error'],
    'un tipo de 64 caracteres' => [str_repeat('b', 64), str_repeat('b', 64)],
    'un estado de Google' => ['RESOURCE_EXHAUSTED', 'RESOURCE_EXHAUSTED'],
    'un tipo con puntos y guiones' => ['insufficient_quota.v2-x', 'insufficient_quota.v2-x'],
] as $nombre => [$tipo, $esperado]) {
    $a = new FalsoProveedor('a', 'modelo-a', [ic_fallo('FALLARON_TODAS', 429, [['llave' => 1, 'status' => 429, 'tipo' => $tipo, 'mensaje' => 'x']])]);
    $b = new FalsoProveedor('b', 'modelo-b', [ic_sana()]);
    [$r, $log] = ic_leer(ic_cadena([$a, $b]));
    wa_chk("$nombre: el tipo de fallidos es " . var_export($esperado, true) . ' y el texto del servidor no llega al resultado ni al log',
        array_key_exists('tipo', $r['fallidos'][0] ?? []) && $r['fallidos'][0]['tipo'] === $esperado && !str_contains($log . (string) json_encode($r), MARCA_TEXTO), $r['fallidos'] ?? null);
}
// El codigo de un fallo es nuestro (FALLARON_TODAS, SIN_LLAVES...), pero un adaptador con un error no puede meter texto libre.
foreach ([
    'un codigo con texto del modelo' => [MARCA_TEXTO . ' no es un JSON', 'ERROR_INTERNO'],
    'un codigo con un salto de linea al final' => ["FALLARON_TODAS\n", 'ERROR_INTERNO'],
    'un codigo vacio' => ['', 'ERROR_INTERNO'],
    'un codigo que no es texto' => [['x'], 'ERROR_INTERNO'],
    'un codigo de 41 caracteres' => [str_repeat('A', 41), 'ERROR_INTERNO'],
    'un codigo propio que no se conoce' => ['CUOTA_AGOTADA', 'CUOTA_AGOTADA'],
] as $nombre => [$codigo, $esperado]) {
    $a = new FalsoProveedor('a', 'modelo-a', [['ok' => false, 'codigo' => $codigo, 'status' => 500, 'error' => 'x', 'intentos' => []]]);
    $b = new FalsoProveedor('b', 'modelo-b', [ic_sana()]);
    [$r, $log] = ic_leer(ic_cadena([$a, $b]));
    wa_chk("$nombre: el codigo de fallidos y del log es " . var_export($esperado, true),
        ($r['fallidos'][0]['codigo'] ?? null) === $esperado && str_contains($log, $esperado) && !str_contains($log . (string) json_encode($r), MARCA_TEXTO), [$r['fallidos'] ?? null, $log]);
}

echo "\nPrivacidad: el log\n";
$a = new FalsoProveedor('a', 'modelo-a', [ic_fallo('FALLARON_TODAS', 401, [ic_intento(1, 401, 'authentication_error', 'la llave ' . K1 . ' no existe')], 'Anthropic dijo ' . K1 . ' ' . MARCA_TEXTO)]);
$b = new FalsoProveedor('b', 'modelo-b', [ic_2xx(MARCA_TEXTO . ' no es un JSON', 'normal', 700, 90)]);
$c = new FalsoProveedor('c', 'modelo-c', [new RuntimeException('se cayo ' . MARCA_ARCHIVO)]);
$d = new FalsoProveedor('d', 'modelo-d', [ic_sana()]);
[$r, $log] = ic_leer(ic_cadena([$a, $b, $c, $d], [['nombre' => 'omitido-x', 'motivo' => 'Falta IA_OMITIDO_X_MODELO.']]));
wa_chk('con varios fallos el log nombra proveedores, modelos y codigos',
    str_contains($log, 'proveedor "a"') && str_contains($log, 'modelo-a') && str_contains($log, 'FALLARON_TODAS') && str_contains($log, 'proveedor "b"') && str_contains($log, 'modelo-b') && str_contains($log, 'JSON_ILEGIBLE')
    && str_contains($log, 'proveedor "c"') && str_contains($log, 'ERROR_INTERNO') && str_contains($log, 'proveedor "d"') && str_contains($log, 'proveedor "omitido-x" omitido: Falta IA_OMITIDO_X_MODELO.'), $log);
wa_chk('...y no lleva los bytes del archivo, ni lo que dijo el modelo, ni una llave', !str_contains($log, MARCA_ARCHIVO) && !str_contains($log, MARCA_TEXTO) && !str_contains($log, K1) && !str_contains($log, base64_encode(JPEG)), $log);
wa_chk('...ni nada del resultado de la lectura (los datos de la factura)', !str_contains($log, 'Acme') && !str_contains($log, 'e31-0000000123') && !str_contains($log, '131-23456-7'), $log);
wa_chk('el resultado tampoco trae mensajes de error, textos del modelo ni llaves',
    !str_contains((string) json_encode($r['fallidos'] ?? []), K1) && !str_contains((string) json_encode($r['fallidos'] ?? []), MARCA_TEXTO) && !str_contains((string) json_encode($r['fallidos'] ?? []), 'mensaje'), $r['fallidos'] ?? null);

echo "\nPerfil gasto: la cadena lee con las reglas del gasto (docs/specs/lectura-factura-gastos.md)\n";
wa_chk('la cadena carga LecturaGasto.php por su cuenta (en este script nadie mas lo pide)', class_exists('LecturaGasto', false));

/** Lo que dice el modelo para el ticket de un peaje con el perfil gasto (sin NCF, RNC ni ITBIS); $cambios pisa claves de primer nivel. */
function ig_texto(array $cambios = []): string
{
    return (string) json_encode(array_replace([
        'es_documento_de_compra' => true, 'motivo_no_documento' => null,
        'nombre_proveedor' => 'Peajes del Este', 'rnc_proveedor' => lf_campo(null, 'baja'), 'moneda' => 'DOP',
        'subtotal' => lf_campo(350), 'itbis' => lf_campo(null, 'baja'), 'muestra_itbis' => false, 'otros_cargos' => lf_campo(0),
        'total' => lf_campo(350), 'bien_servicio' => lf_campo(2), 'concepto' => 'Peaje',
    ], $cambios), JSON_UNESCAPED_UNICODE);
}

/** Un 2xx con la lectura de un gasto sana (o con $cambios) y esos tokens. */
function ig_sana(array $cambios = []): array
{
    return ['ok' => true, 'status' => 200, 'texto' => ig_texto($cambios), 'termino' => 'normal', 'entrada' => 800, 'salida' => 120, 'llave' => 1, 'intentos' => []];
}

/** Una lectura de un JPEG con ese perfil y el log capturado: [resultado, excepcion que escapo (o null), log]. */
function ig_leer(LecturaFacturaCadena $cadena, string $perfil): array
{
    return wa_con_log(static fn (): array => $cadena->leer('image/jpeg', JPEG, RNC_EMPRESA, HOY, 45, $perfil));
}

$a = new FalsoProveedor('a', 'm-a', [ig_sana()]);
[$r, $ex] = ig_leer(ic_cadena([$a]), 'gasto');
$pedido = $a->llamadas[0]['pedido'] ?? [];
wa_chk('con "gasto" el proveedor recibe las instrucciones y el esquema del gasto', $ex === null && ($pedido['instrucciones'] ?? null) === LecturaGasto::instrucciones(RNC_EMPRESA) && ($pedido['esquema'] ?? null) === LecturaGasto::esquema(), array_keys($pedido));
wa_chk('...y el pedido entero es LecturaGasto::pedidoNeutro', $pedido === LecturaGasto::pedidoNeutro('image/jpeg', JPEG, RNC_EMPRESA));
wa_chk('...y lo que sale es la lectura del gasto (perfil gasto, sin ncf), con proveedor, intento y tokens como siempre',
    ($r['ok'] ?? null) === true && ($r['lectura']['ok'] ?? null) === true && ($r['lectura']['data']['perfil'] ?? null) === 'gasto' && !isset($r['lectura']['data']['campos']['ncf'])
    && $r['proveedor'] === 'a' && $r['intento'] === 1 && $r['entrada'] === 800 && $r['salida'] === 120, $r);

$a = new FalsoProveedor('a', 'm-a', [ic_sana()]);
$b = new FalsoProveedor('b', 'm-b', [ic_sana()]);
ic_leer(ic_cadena([$a]));
ig_leer(ic_cadena([$b]), 'compra');
wa_chk('sin perfil y con "compra" el pedido es el de compras, igual que antes de que hubiera perfil', ($a->llamadas[0]['pedido'] ?? null) === LecturaFactura::pedidoNeutro('image/jpeg', JPEG, RNC_EMPRESA) && ($b->llamadas[0]['pedido'] ?? 1) === ($a->llamadas[0]['pedido'] ?? 2));

$a = new FalsoProveedor('a', 'm-a', [ig_sana(['es_documento_de_compra' => false, 'motivo_no_documento' => 'Es una cotización.'])]);
$b = new FalsoProveedor('b', 'm-b', [ig_sana()]);
[$r] = ig_leer(ic_cadena([$a, $b]), 'gasto');
wa_chk('con "gasto", un documento que no es de compra es una LECTURA (NO_COMPROBANTE, 422) y no se llama al segundo proveedor',
    ($r['ok'] ?? null) === true && ($r['lectura']['codigo'] ?? null) === 'NO_COMPROBANTE' && ($r['lectura']['http'] ?? null) === 422 && count($a->llamadas) === 1 && $b->llamadas === [], $r);

$a = new FalsoProveedor('a', 'm-a', [ic_2xx('esto no es json')]);
$b = new FalsoProveedor('b', 'm-b', [ig_sana()]);
[$r] = ig_leer(ic_cadena([$a, $b]), 'gasto');
wa_chk('con "gasto", un texto ilegible pasa al siguiente proveedor, como en compras',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'b' && $r['intento'] === 2 && count($r['fallidos']) === 1 && $r['fallidos'][0]['codigo'] === 'JSON_ILEGIBLE' && count($b->llamadas) === 1, $r);

$a = new FalsoProveedor('a', 'm-a', [ic_sana()]);
$b = new FalsoProveedor('b', 'm-b', [ig_sana()]);
[$r] = ig_leer(ic_cadena([$a, $b]), 'gasto');
wa_chk('con "gasto", una respuesta con el esquema de compras (es_comprobante_fiscal) no vale: pasa al siguiente proveedor',
    ($r['ok'] ?? null) === true && $r['proveedor'] === 'b' && ($r['fallidos'][0]['codigo'] ?? null) === 'JSON_ILEGIBLE', $r);

foreach (['otro', '', 'GASTO'] as $malo) {
    $a = new FalsoProveedor('a', 'm-a', [ig_sana()]);
    [, $lanzo, $log] = ig_leer(ic_cadena([$a]), $malo);
    wa_chk('un perfil desconocido (' . json_encode($malo) . ') lanza InvalidArgumentException, no llama a nadie y no escribe al log', $lanzo instanceof InvalidArgumentException && $a->llamadas === [] && $log === '', [$lanzo === null ? null : get_class($lanzo), count($a->llamadas), $log]);
}

wa_fin();
