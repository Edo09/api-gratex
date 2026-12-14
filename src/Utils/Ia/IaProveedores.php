<?php
require_once __DIR__ . '/AnthropicClient.php';
require_once __DIR__ . '/IaClienteLlaves.php';
require_once __DIR__ . '/IaProveedor.php';
require_once __DIR__ . '/IaProveedorAnthropic.php';
require_once __DIR__ . '/IaProveedorCompatible.php';
require_once __DIR__ . '/IaProveedorGemini.php';
require_once __DIR__ . '/LecturaFactura.php';

/**
 * IaProveedores — De las variables del .env a la cadena de proveedores de IA de la lectura de facturas por foto: que
 * proveedores hay, en que orden, con que llaves, modelo y direccion, y cuales se omiten y por que.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «La cadena: reglas», 1). Las variables:
 *   IA_PROVEEDORES              la cadena en orden, separada por comas (ausente o vacia = solo anthropic).
 *   ANTHROPIC_API_KEY(S)        las llaves de anthropic; su modelo es IA_LECTURA_MODELO (LecturaFactura::configuracion).
 *   IA_<NOMBRE>_LLAVES          las llaves de ese proveedor, en orden.
 *   IA_<NOMBRE>_MODELO          su modelo; sin defecto.
 *   IA_<NOMBRE>_URL             la direccion de chat/completions (todo proveedor compatible con OpenAI menos openai).
 *   IA_<NOMBRE>_PDF             si el modelo lee PDF (ausente = PDF_POR_DEFECTO, y «no» para un nombre que no este ahi).
 * El nombre decide el adaptador: anthropic y gemini tienen el suyo; cualquier otro (openai, groq, nvidia...) es «compatible».
 *
 * Cerrado por defecto: solo entran los nombres de IA_PROVEEDORES; las variables de otro proveedor ni se leen. A un proveedor
 * al que le falta algo o que lo trae invalido no se le inventa nada: se omite con un motivo que nombra SU variable (nunca
 * una llave ni el valor puesto, que podria ser una direccion con usuario y clave) y los demas siguen.
 *
 * Especificacion de un proveedor (la unica forma en que el resto del codigo lo ve):
 *   ['nombre' => 'openai', 'adaptador' => 'anthropic'|'gemini'|'compatible', 'llaves' => string[], 'modelo' => string,
 *    'url' => ?string, 'pdf' => bool]
 *
 * Esta clase no escribe al log ni toca la red: quien la use (LecturaFacturaCadena) anota lo omitido.
 */
final class IaProveedores
{
    public const ANTHROPIC = 'anthropic';
    public const GEMINI = 'gemini';
    public const COMPATIBLE = 'compatible';
    public const URL_OPENAI = 'https://api.openai.com/v1/chat/completions';
    /** Nombres que no pueden ser un proveedor: IA_LECTURA_MODELO es el modelo de anthropic, no el de un proveedor «lectura». */
    public const RESERVADOS = ['lectura'];
    /**
     * Si el modelo lee PDF cuando IA_<NOMBRE>_PDF no dice nada; un nombre que no este aqui = false. openai: Chat Completions
     * acepta PDF como parte file (2026-12-13); IA_OPENAI_PDF=no lo apaga si el modelo elegido no lo lee.
     */
    public const PDF_POR_DEFECTO = ['anthropic' => true, 'gemini' => true, 'openai' => true];

    private const MAX_NOMBRE = 30;
    private const MAX_URL = 300;
    private const MAX_NOMBRE_EN_LOG = 40;
    private const MODELO_GEMINI = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D';
    private const MODELO_COMPATIBLE = '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,99}$/D';
    private const HOST = '/^(?:[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?|\[[0-9a-f:.]+\])$/Di';
    private const HOSTS_SIN_TLS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param array<string,mixed> $env  IA_PROVEEDORES, ANTHROPIC_API_KEY, ANTHROPIC_API_KEYS y, por cada nombre, IA_<NOMBRE>_LLAVES|MODELO|URL|PDF
     * @param array $configLectura  LecturaFactura::configuracion() (de ahi sale el modelo de anthropic)
     * @param ?array $nombres  si se da, se usa esta lista en lugar de IA_PROVEEDORES (la herramienta de prueba mide un proveedor
     *                         que aun no esta en la cadena); con las mismas reglas de nombres. Una lista vacia es ninguno.
     * @return array{proveedores: list<array>, omitidos: list<array{nombre:string,motivo:string}>}
     */
    public static function configuracion(array $env, array $configLectura, ?array $nombres = null): array
    {
        [$validos, $omitidos] = self::nombresDe($env, $nombres);
        $proveedores = [];
        foreach ($validos as $nombre) {
            [$spec, $motivo] = self::especificacion($nombre, $env, $configLectura);
            if ($spec !== null) {
                $proveedores[] = $spec;
            } else {
                $omitidos[] = ['nombre' => $nombre, 'motivo' => (string) $motivo];
            }
        }
        return ['proveedores' => $proveedores, 'omitidos' => $omitidos];
    }

    /**
     * Lee de getenv() y, si no esta, de $_ENV (un «0» cuenta como valor) las variables que configuracion() necesita: primero
     * IA_PROVEEDORES (salvo que se de la lista) y, de ahi, solo las de cada proveedor de la lista.
     *
     * @return array<string,string>
     */
    public static function entornoActual(?array $nombres = null): array
    {
        $env = [];
        if ($nombres === null) {
            self::leerVariable($env, 'IA_PROVEEDORES');
        }
        [$validos] = self::nombresDe($env, $nombres);
        foreach ($validos as $nombre) {
            $variables = $nombre === self::ANTHROPIC
                ? ['ANTHROPIC_API_KEY', 'ANTHROPIC_API_KEYS']
                : array_map(static fn (string $sufijo): string => self::variable($nombre, $sufijo), ['LLAVES', 'MODELO', 'URL', 'PDF']);
            foreach ($variables as $variable) {
                self::leerVariable($env, $variable);
            }
        }
        return $env;
    }

    /**
     * Si es un nombre de proveedor que IA_PROVEEDORES aceptaria: letras, numeros y guion bajo (hasta 30), sin ser uno reservado,
     * con la misma normalizacion (minusculas, sin espacios en los extremos). La herramienta de prueba lo usa para distinguir un
     * --proveedor mal escrito (un error de uso) de un proveedor al que le falta algo (un error de configuracion).
     */
    public static function nombreValido(string $nombre): bool
    {
        [$validos] = self::nombresDe([], [$nombre]);
        return $validos !== [];
    }

    /**
     * El adaptador de una especificacion, o null si esta version no lo tiene o si no puede mandar a ningun lado (un proveedor
     * compatible sin direccion, o uno de gemini sin modelo, y sin transporte de prueba: la direccion de Gemini lleva el modelo).
     *
     * @param callable|null $transporte  function (string $clave, string $json, int $timeoutSeg, array $extra = []): array (solo pruebas)
     * @param callable|null $reloj       function (): float, segundos (solo pruebas)
     */
    public static function construir(array $spec, array $configLectura, ?callable $transporte = null, ?callable $reloj = null): ?IaProveedor
    {
        $adaptador = $spec['adaptador'] ?? null;
        $llaves = is_array($spec['llaves'] ?? null) ? $spec['llaves'] : [];
        if ($adaptador === self::ANTHROPIC) {
            // El modelo es el de la especificacion; el esfuerzo y los fallbacks siguen siendo los de la lectura.
            $config = ['modelo' => (string) ($spec['modelo'] ?? '')] + $configLectura;
            return new IaProveedorAnthropic(new AnthropicClient($llaves, $transporte, $reloj), $config);
        }
        if ($adaptador === self::COMPATIBLE) {
            $nombre = (string) ($spec['nombre'] ?? '');
            if ($transporte === null) {
                $url = is_string($spec['url'] ?? null) ? $spec['url'] : '';
                if ($url === '') {
                    return null;
                }
                $transporte = IaClienteLlaves::transporteCurl($url, [IaProveedorCompatible::class, 'cabeceras']);
            }
            return new IaProveedorCompatible($nombre, new IaClienteLlaves($nombre, $llaves, $transporte, $reloj), (string) ($spec['modelo'] ?? ''), ($spec['pdf'] ?? false) === true);
        }
        if ($adaptador === self::GEMINI) {
            $modelo = (string) ($spec['modelo'] ?? '');
            if ($transporte === null) {
                if ($modelo === '') {
                    return null;
                }
                $transporte = IaClienteLlaves::transporteCurl(IaProveedorGemini::url($modelo), [IaProveedorGemini::class, 'cabeceras']);
            }
            return new IaProveedorGemini(new IaClienteLlaves(self::GEMINI, $llaves, $transporte, $reloj), $modelo, ($spec['pdf'] ?? false) === true);
        }
        return null;
    }

    // ------------------------------------------------------------------------------------------------ internos

    /**
     * Los nombres de la cadena, ya normalizados, y los que no valen (con su motivo). Sin IA_PROVEEDORES (ausente, vacia o solo
     * comentario) es anthropic; con texto pero sin ningun nombre no queda nada.
     *
     * @return array{0: list<string>, 1: list<array{nombre:string,motivo:string}>}
     */
    private static function nombresDe(array $env, ?array $nombres): array
    {
        if ($nombres !== null) {
            $trozos = [];
            foreach ($nombres as $n) {
                if (is_string($n)) {
                    $trozos[] = trim($n);
                }
            }
        } else {
            $texto = LecturaFactura::valorEnv($env['IA_PROVEEDORES'] ?? '');
            if ($texto === '') {
                return [[self::ANTHROPIC], []];
            }
            $trozos = preg_split('/[\s,;]+/', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $validos = [];
        $omitidos = [];
        $vistos = [];
        foreach ($trozos as $trozo) {
            $nombre = strtolower($trozo);
            if ($nombre === '' || isset($vistos[$nombre])) {
                continue;
            }
            $vistos[$nombre] = true;
            if (preg_match('/^[a-z0-9_]{1,' . self::MAX_NOMBRE . '}$/D', $nombre) !== 1) {
                $omitidos[] = [
                    'nombre' => self::nombreParaLog($nombre),
                    'motivo' => 'El nombre debe llevar solo letras, números y guion bajo (hasta ' . self::MAX_NOMBRE . ' caracteres): de él salen las variables IA_<NOMBRE>_*.',
                ];
            } elseif (in_array($nombre, self::RESERVADOS, true)) {
                $omitidos[] = [
                    'nombre' => $nombre,
                    'motivo' => 'El nombre «' . $nombre . '» está reservado: sus variables IA_' . strtoupper($nombre) . '_* son las reglas de la lectura, no las de un proveedor.',
                ];
            } else {
                $validos[] = $nombre;
            }
        }
        return [$validos, $omitidos];
    }

    /**
     * La especificacion de un proveedor, o null y el motivo por el que se omite (todo lo que le falta o trae mal, junto).
     *
     * @return array{0: ?array, 1: ?string}
     */
    private static function especificacion(string $nombre, array $env, array $configLectura): array
    {
        $problemas = [];
        $url = null;

        if ($nombre === self::ANTHROPIC) {
            $llaves = AnthropicClient::parsearClaves(self::textoCrudo($env['ANTHROPIC_API_KEY'] ?? ''), self::textoCrudo($env['ANTHROPIC_API_KEYS'] ?? ''));
            if ($llaves === []) {
                $problemas[] = 'Faltan las llaves: pon ANTHROPIC_API_KEYS (o ANTHROPIC_API_KEY).';
            }
            $modelo = trim((string) ($configLectura['modelo'] ?? ''));
            $modelo = $modelo !== '' ? $modelo : LecturaFactura::MODELO_DEFECTO;
            $adaptador = self::ANTHROPIC;
            $pdf = true;
        } else {
            $llavesVariable = self::variable($nombre, 'LLAVES');
            $modeloVariable = self::variable($nombre, 'MODELO');
            $llaves = AnthropicClient::parsearClaves(self::textoCrudo($env[$llavesVariable] ?? ''));
            if ($llaves === []) {
                $problemas[] = "Faltan las llaves: pon $llavesVariable.";
            }
            $modelo = LecturaFactura::valorEnv($env[$modeloVariable] ?? '');
            $esGemini = $nombre === self::GEMINI;
            if ($modelo === '') {
                $problemas[] = "Falta el modelo: pon $modeloVariable.";
            } elseif (preg_match($esGemini ? self::MODELO_GEMINI : self::MODELO_COMPATIBLE, $modelo) !== 1) {
                $problemas[] = $esGemini
                    ? "El modelo de $modeloVariable no es válido (solo letras, números, punto, guion y guion bajo; hasta 100 caracteres)."
                    : "El modelo de $modeloVariable no es válido (solo letras, números y . _ : / -; hasta 100 caracteres).";
            }
            $adaptador = $esGemini ? self::GEMINI : self::COMPATIBLE;
            if (!$esGemini) {
                $urlVariable = self::variable($nombre, 'URL');
                $url = LecturaFactura::valorEnv($env[$urlVariable] ?? '');
                if ($url === '') {
                    // Solo openai trae su direccion; lo demas, NVIDIA incluida, la lleva en su variable.
                    if ($nombre === 'openai') {
                        $url = self::URL_OPENAI;
                    } else {
                        $url = null;
                        $problemas[] = "Falta la dirección: pon $urlVariable.";
                    }
                } elseif (!self::urlValida($url)) {
                    $url = null;
                    $problemas[] = "La dirección de $urlVariable no es válida (https://, o http:// solo hacia localhost, 127.0.0.1 o [::1]; sin usuario ni clave; hasta " . self::MAX_URL . ' caracteres).';
                }
            }
            $pdf = self::pdfDe($env[self::variable($nombre, 'PDF')] ?? null, $nombre);
        }

        if ($problemas !== []) {
            return [null, implode(' ', $problemas)];
        }
        return [['nombre' => $nombre, 'adaptador' => $adaptador, 'llaves' => $llaves, 'modelo' => $modelo, 'url' => $url, 'pdf' => $pdf], null];
    }

    /** IA_<NOMBRE>_<SUFIJO>: el nombre ya valido, en mayusculas. */
    private static function variable(string $nombre, string $sufijo): string
    {
        return 'IA_' . strtoupper($nombre) . '_' . $sufijo;
    }

    /** si, sí, true, 1, on, yes = true; no, false, 0, off = false; ausente u otra cosa = el defecto de la tabla (o false). */
    private static function pdfDe($crudo, string $nombre): bool
    {
        $valor = mb_strtolower(LecturaFactura::valorEnv($crudo));
        if (in_array($valor, ['si', 'sí', 'true', '1', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($valor, ['no', 'false', '0', 'off'], true)) {
            return false;
        }
        return self::PDF_POR_DEFECTO[$nombre] ?? false;
    }

    /**
     * https, o http solo hacia la propia maquina; sin usuario ni clave; solo ASCII imprimible (sin espacios ni controles);
     * a lo sumo MAX_URL caracteres.
     */
    private static function urlValida(string $url): bool
    {
        if (strlen($url) > self::MAX_URL || preg_match('/^[\x21-\x7e]+$/D', $url) !== 1) {
            return false;
        }
        $p = parse_url($url);
        if (!is_array($p) || isset($p['user']) || isset($p['pass']) || !isset($p['scheme'], $p['host']) || preg_match(self::HOST, $p['host']) !== 1) {
            return false;
        }
        $esquema = strtolower($p['scheme']);
        return $esquema === 'https' || ($esquema === 'http' && in_array(strtolower($p['host']), self::HOSTS_SIN_TLS, true));
    }

    /** Un nombre malo tal como se anota en el log: sin caracteres raros ni mas de MAX_NOMBRE_EN_LOG. */
    private static function nombreParaLog(string $nombre): string
    {
        return (string) preg_replace('/[^\x21-\x7e]/', '?', substr($nombre, 0, self::MAX_NOMBRE_EN_LOG));
    }

    /** Un valor del env que se va a partir en llaves: el texto tal cual (parsearClaves quita el comentario y las comillas). */
    private static function textoCrudo($v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function leerVariable(array &$env, string $nombre): void
    {
        $v = getenv($nombre);
        if ($v === false && isset($_ENV[$nombre]) && is_scalar($_ENV[$nombre])) {
            $v = $_ENV[$nombre];
        }
        if ($v !== false) {
            $env[$nombre] = (string) $v;
        }
    }
}
