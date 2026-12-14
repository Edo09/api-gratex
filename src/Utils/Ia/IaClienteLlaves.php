<?php
/**
 * IaClienteLlaves — El bucle de llaves de los proveedores de IA que no son Anthropic (OpenAI, los que copian su formato y
 * Gemini): manda un pedido JSON con la primera llave y, si no sirve, con la siguiente.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, T10): la lectura de facturas por foto ya no es solo de
 * Anthropic. AnthropicClient hace esto mismo para Anthropic y queda intacto; esta clase es su esqueleto para los demas
 * proveedores (no lo carga, no lo hereda ni lo usa). Lo que cambia de un proveedor a otro es el ENVIO (la URL y como se
 * manda la llave: Authorization: Bearer, x-goog-api-key...), y eso lo pone cada adaptador en el transporte; el
 * orden de las llaves, el paso a la siguiente, el tiempo y lo que sale al log son de aqui y son iguales para todos.
 *
 * Llaves (secreto: solo en el .env del servidor, nunca en el repositorio, que es publico): cada elemento de $claves trae una
 * llave o varias separadas por coma, punto y coma o espacios, igual que AnthropicClient::parsearClaves (un # corta el
 * texto, se quitan las comillas, no se repite ninguna y se respeta el orden).
 *
 * Cuando una llave no sirve: cada llamada empieza por la primera llave y sigue con la siguiente ante CUALQUIER respuesta
 * que no sea un HTTP 200 con un JSON objeto con contenido: llave revocada o mal escrita (401), sin saldo (402, y a veces 400),
 * sin permiso (403), modelo no habilitado (404), limite de uso (429), servicio caido o saturado (5xx), corte de red o tiempo
 * agotado, una excepcion del transporte, y tambien un 202 u otro 2xx (el servicio aceptó el pedido pero no entrego el
 * resultado) o un 200 que no es JSON, que viene vacio o que no es un objeto. No intenta adivinar si la culpa es de la llave
 * o del pedido: un pedido mal armado solo cuesta una vuelta mas por llave. Tampoco recuerda de una peticion a la otra que
 * una llave fallo: una llave muerta cuesta un rechazo rapido por llamada y queda en el error_log (con su terminacion) para
 * quitarla o cambiarla.
 *
 * Tiempo: el presupuesto (PRESUPUESTO_SEG por defecto) es de TODAS las llaves juntas, no de cada una, y el transporte nunca
 * recibe mas segundos que el presupuesto. Si despues de un intento quedan menos de MIN_INTENTO_SEG segundos, no se
 * prueba otra llave.
 *
 * Contrato de enviar() (el mismo de AnthropicClient::crearMensaje):
 *   ok     ['ok' => true, 'status' => 200, 'datos' => <el JSON de la respuesta, decodificado>,
 *           'llave' => <posicion, desde 1, de la que respondio>, 'intentos' => <las que fallaron antes>]
 *   fallo  ['ok' => false, 'status' => <el del ultimo intento; 0 si no hubo respuesta>,
 *           'codigo' => SIN_LLAVES | PEDIDO_INVALIDO | FALLARON_TODAS | SIN_TIEMPO,
 *           'error' => <texto para soporte, sin llaves>, 'intentos' => [...]]
 *   Cada intento fallido: ['llave' => n, 'termina_en' => ..., 'status' => int, 'tipo' => ?string, 'mensaje' => ?string,
 *   'request_id' => ?string]. El tipo sale de error.type (OpenAI y sus copias), si no de error.status (Gemini: «UNAVAILABLE»,
 *   «INVALID_ARGUMENT»...) y si no de error.code cuando es texto; los que invento el cliente son 'sin_respuesta' (la red o el
 *   transporte), 'respuesta_invalida' (un 200 que no sirve) y 'sin_resultado' (un 202 u otro 2xx que no es 200). Tipo y
 *   mensaje salen sin la llave, en una linea y de largo acotado.
 *
 * Privacidad: del log salen el nombre del proveedor, la terminacion de la llave, el HTTP, el tipo, el mensaje de error y
 * el id del pedido; nunca una llave entera ni el cuerpo del pedido ni el de la respuesta (el archivo de la factura y lo que
 * leyo el modelo viven solo en la memoria de la peticion).
 */
final class IaClienteLlaves
{
    /** Segundos para TODAS las llaves juntas, salvo que quien llama pida otro tiempo. */
    public const PRESUPUESTO_SEG = 30;
    /** Con menos segundos que estos ya no se prueba otra llave: una lectura de foto no cabe. */
    public const MIN_INTENTO_SEG = 3;
    private const CONNECT_TIMEOUT_SEG = 5;
    private const MENSAJE_MAX = 300;
    private const TIPO_MAX = 80;

    public const SIN_LLAVES = 'SIN_LLAVES';
    public const PEDIDO_INVALIDO = 'PEDIDO_INVALIDO';
    public const FALLARON_TODAS = 'FALLARON_TODAS';
    public const SIN_TIEMPO = 'SIN_TIEMPO';

    private string $nombre;
    /** @var string[] */
    private array $claves;
    /** @var callable */
    private $transporte;
    /** @var callable */
    private $reloj;

    /**
     * @param string        $nombre     El del proveedor, en minusculas: sale en el log como «[ia:openai]».
     * @param string[]      $claves     Cada elemento trae una llave o varias separadas por coma (asi salen del .env).
     * @param callable      $transporte function (string $clave, string $json, int $timeoutSeg): array{status:int, body:string, error:string}
     *                                  (status 0 = sin respuesta, con el motivo en error). Lo arma el adaptador del proveedor
     *                                  (ver transporteCurl).
     * @param callable|null $reloj      function (): float, en segundos. Por defecto, microtime(true).
     */
    public function __construct(string $nombre, array $claves, callable $transporte, ?callable $reloj = null)
    {
        $this->nombre = $nombre;
        $this->claves = self::parsearClaves(array_map('strval', array_values($claves)));
        $this->transporte = $transporte;
        $this->reloj = $reloj ?? static fn (): float => microtime(true);
    }

    public function tieneClaves(): bool
    {
        return $this->claves !== [];
    }

    public function cantidadClaves(): int
    {
        return count($this->claves);
    }

    /**
     * Manda $cuerpo (JSON, sin stream) con la primera llave y, si no sirve, con las siguientes (ver el contrato arriba).
     *
     * @param array $cuerpo         El cuerpo del pedido, tal como lo espera la API del proveedor.
     * @param int   $presupuestoSeg Segundos para todas las llaves juntas.
     */
    public function enviar(array $cuerpo, int $presupuestoSeg = self::PRESUPUESTO_SEG): array
    {
        $total = count($this->claves);
        if ($total === 0) {
            return self::fallo(self::SIN_LLAVES, 0, 'No hay llaves configuradas para el proveedor de IA "' . $this->nombre . '".', []);
        }
        $json = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return self::fallo(self::PEDIDO_INVALIDO, 0, 'El pedido a ' . $this->nombre . ' no se pudo convertir a JSON: ' . json_last_error_msg() . '.', []);
        }

        $presupuestoSeg = max(1, $presupuestoSeg);
        $limite = ($this->reloj)() + $presupuestoSeg;
        $intentos = [];
        foreach ($this->claves as $i => $clave) {
            $restante = $limite - ($this->reloj)();
            if ($i > 0 && $restante < self::MIN_INTENTO_SEG) {
                error_log(sprintf('[ia:%s] sin tiempo: faltan %d de %d llaves por probar', $this->nombre, $total - $i, $total));
                return self::fallo(
                    self::SIN_TIEMPO,
                    self::ultimoStatus($intentos),
                    sprintf('Se acabó el tiempo (%d s) después de probar %d de %d llaves de %s.', $presupuestoSeg, $i, $total, $this->nombre),
                    $intentos
                );
            }

            try {
                // Nunca mas que el presupuesto: si el reloj del servidor se atrasara, lo que «queda» podria pasarse de lo dado.
                $respuesta = ($this->transporte)($clave, $json, min($presupuestoSeg, max(1, (int) ceil($restante))));
            } catch (Throwable $e) {
                $respuesta = ['status' => 0, 'body' => '', 'error' => get_class($e) . ': ' . $e->getMessage()];
            }
            [$datos, $intento] = self::evaluar(is_array($respuesta) ? $respuesta : [], $clave);

            if ($datos !== null) {
                if ($intentos !== []) {
                    error_log(sprintf(
                        '[ia:%s] respondio la llave #%d (%s) despues de %d %s',
                        $this->nombre,
                        $i + 1,
                        self::terminacion($clave),
                        count($intentos),
                        count($intentos) === 1 ? 'fallo' : 'fallos'
                    ));
                }
                return ['ok' => true, 'status' => $intento['status'], 'datos' => $datos, 'llave' => $i + 1, 'intentos' => $intentos];
            }

            $intento = ['llave' => $i + 1, 'termina_en' => self::terminacion($clave)] + $intento;
            $intentos[] = $intento;
            error_log(sprintf(
                '[ia:%s] llave #%d (%s) fallo: %s; %s',
                $this->nombre,
                $i + 1,
                $intento['termina_en'],
                self::detalle($intento, true),
                $i + 1 < $total ? 'paso a la siguiente' : 'no quedan mas llaves'
            ));
        }

        $quien = $total === 1 ? 'con la llave configurada' : "con ninguna de las {$total} llaves";
        return self::fallo(
            self::FALLARON_TODAS,
            self::ultimoStatus($intentos),
            "El proveedor \"{$this->nombre}\" no dio una respuesta útil {$quien} (último intento: " . self::detalle($intentos[count($intentos) - 1], false) . ').',
            $intentos
        );
    }

    /**
     * El envio real: un POST con cURL a $url, sin seguir redirecciones. $cabecerasDe(string $clave): string[] arma las
     * cabeceras de cada llave (el adaptador decide si va como Bearer o como x-goog-api-key; siempre con un «Expect:» vacio,
     * porque con una imagen el cuerpo pasa de 1 MB y cURL pediria un 100-continue y esperaria la respuesta antes de enviar).
     * Se piden una vez por llamada, antes de abrir la conexion.
     *
     * Devuelve ['status' => int, 'body' => string, 'error' => string]; status 0 = no hubo respuesta (el motivo va en error).
     * La URL la pone el adaptador (el codigo de produccion nunca la saca de un pedido de la persona).
     */
    public static function transporteCurl(string $url, callable $cabecerasDe): callable
    {
        return static function (string $clave, string $json, int $timeoutSeg) use ($url, $cabecerasDe): array {
            if (!function_exists('curl_init')) {
                return ['status' => 0, 'body' => '', 'error' => 'curl no está disponible en este PHP'];
            }
            $cabeceras = $cabecerasDe($clave);
            $timeoutSeg = max(1, $timeoutSeg);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => $cabeceras,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT_SEG, $timeoutSeg),
                CURLOPT_TIMEOUT => $timeoutSeg,
            ]);
            $cuerpo = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            if (PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }
            if ($cuerpo === false) {
                return ['status' => 0, 'body' => '', 'error' => $error !== '' ? $error : 'sin respuesta'];
            }
            return ['status' => $status, 'body' => (string) $cuerpo, 'error' => ''];
        };
    }

    /**
     * De lo escrito en el .env a la lista de llaves, con las mismas reglas que AnthropicClient::parsearClaves: separadas por
     * coma, punto y coma o espacios; un # corta el texto (una llave nunca lo lleva, asi que un comentario al final de la
     * linea no se toma por una llave); sin comillas (Database::loadEnv() no las quita), sin repetidas (queda la primera) y en
     * el orden escrito. Varios textos se concatenan en ese orden.
     *
     * @param string[] $listas
     * @return string[]
     */
    private static function parsearClaves(array $listas): array
    {
        $claves = [];
        foreach ($listas as $lista) {
            $lista = (string) preg_replace('/#.*/s', '', $lista);
            foreach (preg_split('/[\s,;]+/', $lista, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $trozo) {
                $clave = trim($trozo, '"\'');
                if ($clave !== '' && !in_array($clave, $claves, true)) {
                    $claves[] = $clave;
                }
            }
        }
        return $claves;
    }

    /**
     * Lo que dijo el transporte, en [datos o null, intento]. Solo un HTTP 200 con un JSON objeto con contenido sirve; todo lo
     * demas es un intento fallido con su status, su tipo y su mensaje (sin la llave).
     *
     * @return array{0: ?array, 1: array}
     */
    private static function evaluar(array $respuesta, string $clave): array
    {
        $status = (int) ($respuesta['status'] ?? 0);
        $cuerpo = (string) ($respuesta['body'] ?? '');
        $error = (string) ($respuesta['error'] ?? '');
        $json = $cuerpo !== '' ? json_decode($cuerpo, true) : null;
        $json = is_array($json) ? $json : null;

        // Un JSON objeto con contenido: ni un texto o un numero, ni una lista, ni un objeto vacio (que tambien llega como []).
        if ($status === 200 && $json !== null && !array_is_list($json)) {
            return [$json, ['status' => 200, 'tipo' => null, 'mensaje' => null, 'request_id' => null]];
        }

        $tipo = null;
        $mensaje = null;
        if ($status === 0) {
            $tipo = 'sin_respuesta';
            $mensaje = $error !== '' ? $error : 'sin respuesta';
        } elseif ($status === 200) {
            $tipo = 'respuesta_invalida';
            $mensaje = 'la respuesta no es un JSON con contenido';
        } elseif ($status >= 200 && $status < 300) {
            $tipo = 'sin_resultado';
            $mensaje = 'el servicio aceptó el pedido pero no entregó el resultado';
        } else {
            [$tipo, $mensaje] = self::errorDe($json ?? []);
        }
        $requestId = is_string($json['request_id'] ?? null) ? $json['request_id'] : null;

        return [null, [
            'status' => $status,
            'tipo' => self::limpiarONulo($tipo, $clave, self::TIPO_MAX),
            'mensaje' => self::limpiarONulo($mensaje, $clave, self::MENSAJE_MAX),
            'request_id' => self::limpiarONulo($requestId, $clave, self::TIPO_MAX),
        ]];
    }

    /**
     * El tipo y el mensaje que trae el cuerpo de un error. El tipo: error.type (OpenAI y sus copias), si no error.status
     * (Gemini) y si no error.code cuando es texto. El mensaje: error.message, o el error si es un texto suelto, o un message
     * suelto (un gateway).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function errorDe(array $json): array
    {
        $error = $json['error'] ?? null;
        $tipo = null;
        $mensaje = null;
        if (is_array($error)) {
            foreach (['type', 'status', 'code'] as $campo) {
                if (is_string($error[$campo] ?? null) && trim($error[$campo]) !== '') {
                    $tipo = $error[$campo];
                    break;
                }
            }
            $mensaje = is_string($error['message'] ?? null) ? $error['message'] : null;
        } elseif (is_string($error)) {
            $mensaje = $error;
        }
        if (($mensaje === null || trim($mensaje) === '') && is_string($json['message'] ?? null)) {
            $mensaje = $json['message'];
        }
        return [$tipo, $mensaje];
    }

    /** Un texto de un fallo sin la llave (si el proveedor o cURL la repitieran), en una linea y de largo acotado; vacio = null. */
    private static function limpiarONulo(?string $texto, string $clave, int $max): ?string
    {
        if ($texto === null) {
            return null;
        }
        $texto = trim((string) preg_replace('/\s+/', ' ', str_replace($clave, '***', $texto)));
        if ($texto === '') {
            return null;
        }
        $corto = function_exists('mb_substr') ? mb_substr($texto, 0, $max) : substr($texto, 0, $max);
        return $corto === $texto ? $texto : $corto . '...';
    }

    /** Como reconocer una llave en el log sin ponerla: sus ultimos 4 caracteres (nada si es tan corta que saldria entera). */
    private static function terminacion(string $clave): string
    {
        return strlen($clave) >= 12 ? 'termina en ' . substr($clave, -4) : 'llave corta';
    }

    /** "HTTP 401 invalid_request_error", y con $completo tambien el mensaje y el id del pedido: "... - Incorrect API key [req_1]". */
    private static function detalle(array $intento, bool $completo): string
    {
        $texto = $intento['status'] === 0 ? 'sin respuesta' : 'HTTP ' . $intento['status'];
        if ($intento['status'] !== 0 && $intento['tipo'] !== null) {
            $texto .= ' ' . $intento['tipo'];
        }
        if ($completo) {
            if ($intento['mensaje'] !== null && $intento['mensaje'] !== '') {
                $texto .= ' - ' . $intento['mensaje'];
            }
            if ($intento['request_id'] !== null) {
                $texto .= ' [' . $intento['request_id'] . ']';
            }
        }
        return $texto;
    }

    private static function ultimoStatus(array $intentos): int
    {
        return $intentos === [] ? 0 : (int) $intentos[count($intentos) - 1]['status'];
    }

    private static function fallo(string $codigo, int $status, string $error, array $intentos): array
    {
        return ['ok' => false, 'status' => $status, 'codigo' => $codigo, 'error' => $error, 'intentos' => $intentos];
    }
}
