<?php
/**
 * Cliente minimo de la API de mensajes de Anthropic (Claude), con VARIAS llaves en orden de prioridad.
 *
 * Origen (2026-12-12): la lectura de facturas por foto (compras y gastos) va a llamar a Claude desde el servidor. Este
 * archivo es solo la puerta: las llaves y el envio. El pedido (modelo, imagen, esquema de la respuesta) lo arma quien lo
 * use, y hoy ninguna ruta de la API lo usa. No hay SDK: el servidor es un hosting compartido sin SSH ni Composer, asi que
 * es una llamada HTTP con cURL, como la consulta de RNC y el login de la DGII.
 *
 * Llaves (secreto: solo en el .env del servidor, nunca en el repositorio, que es publico):
 *     ANTHROPIC_API_KEYS=sk-ant-api03-...,sk-ant-api03-...
 * Separadas por coma y en orden de prioridad. ANTHROPIC_API_KEY, en singular, tambien se lee y va primera. Agregar o
 * cambiar una llave es editar esa linea: no hay que tocar codigo.
 *
 * Cuando una llave no sirve: cada llamada empieza por la primera llave y sigue con la siguiente ante CUALQUIER respuesta
 * que no sea un 2xx con un JSON: llave revocada o mal escrita (401), sin saldo (402, y a veces 400), sin permiso (403),
 * modelo no habilitado para esa organizacion (404), limite de uso o de gasto (429), servicio de Anthropic caido o
 * saturado (5xx, 529), corte de red o tiempo agotado. No intenta adivinar si la culpa es de la llave o del pedido:
 * Anthropic reparte los problemas de una llave entre varios codigos, y un pedido mal armado solo cuesta una vuelta mas
 * por llave (un pedido rechazado no llega a generar nada). Tampoco recuerda de una peticion a la otra que una llave
 * fallo: una llave muerta cuesta un rechazo rapido por llamada y queda en el error_log (solo con su terminacion) para
 * quitarla o cambiarla.
 *
 * Tiempo: el presupuesto (PRESUPUESTO_SEG por defecto) es de TODAS las llaves juntas, no de cada una. Si despues de un
 * intento quedan menos de MIN_INTENTO_SEG segundos, no se prueba otra llave.
 *
 * Contrato de crearMensaje():
 *   ok     ['ok' => true, 'status' => 200, 'datos' => <el JSON de Anthropic, decodificado>,
 *           'llave' => <posicion, desde 1, de la que respondio>, 'intentos' => <las que fallaron antes>]
 *   fallo  ['ok' => false, 'status' => <el del ultimo intento; 0 si no hubo respuesta>,
 *           'codigo' => SIN_LLAVES | PEDIDO_INVALIDO | FALLARON_TODAS | SIN_TIEMPO,
 *           'error' => <texto para soporte, sin llaves>, 'intentos' => [...]]
 *   Cada intento fallido: ['llave' => n, 'termina_en' => ..., 'status' => int, 'tipo' => <error.type de Anthropic,
 *   'sin_respuesta' o 'respuesta_invalida'>, 'mensaje' => ..., 'request_id' => ...].
 * El cuerpo se manda tal cual (JSON, sin stream). Con la version 2026-10-21 de la API no puede llevar temperature, top_p
 * ni top_k. Quien llama puede sumar cabeceras propias del pedido (crearMensaje, tercer argumento: la lectura de facturas
 * manda la beta de los fallbacks del servidor de Anthropic); se validan antes de gastar ninguna llamada.
 */
class AnthropicClient
{
    public const ENDPOINT = 'https://api.anthropic.com/v1/messages';
    public const VERSION_API = '2026-10-21';

    /** Segundos para TODAS las llaves juntas, salvo que quien llama pida otro tiempo. */
    public const PRESUPUESTO_SEG = 30;
    /** Con menos segundos que estos ya no se prueba otra llave: una lectura de foto no cabe. */
    public const MIN_INTENTO_SEG = 3;
    private const CONNECT_TIMEOUT_SEG = 5;
    private const MENSAJE_MAX = 300;
    /** Cabeceras que el cliente pone solo y que una extra no puede reemplazar (en minusculas). */
    private const CABECERAS_PROPIAS = ['x-api-key', 'content-type', 'anthropic-version', 'expect', 'host', 'content-length'];

    public const SIN_LLAVES = 'SIN_LLAVES';
    public const PEDIDO_INVALIDO = 'PEDIDO_INVALIDO';
    public const FALLARON_TODAS = 'FALLARON_TODAS';
    public const SIN_TIEMPO = 'SIN_TIEMPO';

    /** @var string[] */
    private array $claves;
    /** @var callable */
    private $transporte;
    /** @var callable */
    private $reloj;

    /**
     * @param string[]      $claves     Cada elemento trae una llave o varias separadas por coma (asi salen del .env).
     * @param callable|null $transporte function (string $clave, string $json, int $timeoutSeg, array $cabecerasExtra = []): array{status:int, body:string, error:string}
     *                                  (status 0 = sin respuesta, con el motivo en error). Por defecto, cURL.
     * @param callable|null $reloj      function (): float, en segundos. Por defecto, microtime(true).
     */
    public function __construct(array $claves, ?callable $transporte = null, ?callable $reloj = null)
    {
        $this->claves = self::parsearClaves(...array_map('strval', array_values($claves)));
        $this->transporte = $transporte ?? self::transporteCurl();
        $this->reloj = $reloj ?? static fn (): float => microtime(true);
    }

    /** Las llaves del .env del servidor: ANTHROPIC_API_KEY primero y luego las de ANTHROPIC_API_KEYS. */
    public static function desdeEntorno(?callable $transporte = null, ?callable $reloj = null): self
    {
        return new self([self::entorno('ANTHROPIC_API_KEY'), self::entorno('ANTHROPIC_API_KEYS')], $transporte, $reloj);
    }

    /**
     * De lo escrito en el .env a la lista de llaves: separadas por coma, punto y coma o espacios; sin comillas, sin
     * repetidas (queda la primera) y en el orden escrito. Un # corta el texto (una llave nunca lo lleva), asi que un
     * comentario al final de la linea no se toma por una llave. Varios textos se concatenan en ese orden.
     *
     * @return string[]
     */
    public static function parsearClaves(string ...$listas): array
    {
        $claves = [];
        foreach ($listas as $lista) {
            // Una llave nunca lleva #: lo que sigue es un comentario puesto al final de la linea del .env.
            $lista = (string) preg_replace('/#.*/s', '', $lista);
            foreach (preg_split('/[\s,;]+/', $lista, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $trozo) {
                // Database::loadEnv() no quita las comillas del valor: ANTHROPIC_API_KEYS="a,b" llega con ellas.
                $clave = trim($trozo, '"\'');
                if ($clave !== '' && !in_array($clave, $claves, true)) {
                    $claves[] = $clave;
                }
            }
        }
        return $claves;
    }

    public function cantidadClaves(): int
    {
        return count($this->claves);
    }

    public function tieneClaves(): bool
    {
        return $this->claves !== [];
    }

    /**
     * Manda un pedido a POST /v1/messages con la primera llave y, si no sirve, con las siguientes (ver el contrato arriba).
     *
     * @param array    $cuerpo          El cuerpo del pedido (model, max_tokens, messages...), tal como lo espera la API.
     * @param int      $presupuestoSeg  Segundos para todas las llaves juntas.
     * @param string[] $cabecerasExtra  Cabeceras que se suman a las propias, cada una "Nombre: valor" en una linea (por
     *                                  ejemplo la beta "anthropic-beta: ..."). Una que no tenga esa forma, o que quiera
     *                                  reemplazar una propia (llave, tipo, version, Expect, Host, largo), es PEDIDO_INVALIDO.
     */
    public function crearMensaje(array $cuerpo, int $presupuestoSeg = self::PRESUPUESTO_SEG, array $cabecerasExtra = []): array
    {
        $total = count($this->claves);
        if ($total === 0) {
            return self::fallo(self::SIN_LLAVES, 0, 'No hay llaves de Anthropic configuradas (ANTHROPIC_API_KEYS en el .env del servidor).', []);
        }
        $json = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return self::fallo(self::PEDIDO_INVALIDO, 0, 'El pedido a Anthropic no se pudo convertir a JSON: ' . json_last_error_msg() . '.', []);
        }
        $cabecerasExtra = array_values($cabecerasExtra);
        if (!self::cabecerasExtraValidas($cabecerasExtra)) {
            // No se repite la cabecera: podria traer una llave puesta a proposito para que salga en el log.
            return self::fallo(
                self::PEDIDO_INVALIDO,
                0,
                'Una cabecera extra del pedido a Anthropic no es válida (debe ser "Nombre: valor" en una línea y no puede reemplazar las propias).',
                []
            );
        }

        $presupuestoSeg = max(1, $presupuestoSeg);
        $limite = ($this->reloj)() + $presupuestoSeg;
        $intentos = [];
        foreach ($this->claves as $i => $clave) {
            $restante = $limite - ($this->reloj)();
            if ($i > 0 && $restante < self::MIN_INTENTO_SEG) {
                error_log(sprintf('[anthropic] sin tiempo: faltan %d de %d llaves por probar', $total - $i, $total));
                return self::fallo(
                    self::SIN_TIEMPO,
                    self::ultimoStatus($intentos),
                    sprintf('Se acabó el tiempo (%d s) después de probar %d de %d llaves.', $presupuestoSeg, $i, $total),
                    $intentos
                );
            }

            try {
                $respuesta = ($this->transporte)($clave, $json, max(1, (int) ceil($restante)), $cabecerasExtra);
            } catch (Throwable $e) {
                $respuesta = ['status' => 0, 'body' => '', 'error' => get_class($e) . ': ' . $e->getMessage()];
            }
            [$datos, $intento] = self::evaluar(is_array($respuesta) ? $respuesta : [], $clave);

            if ($datos !== null) {
                if ($intentos !== []) {
                    error_log(sprintf(
                        '[anthropic] respondio la llave #%d (%s) despues de %d %s',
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
                '[anthropic] llave #%d (%s) fallo: %s; %s',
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
            "Anthropic no dio una respuesta útil {$quien} (último intento: " . self::detalle($intentos[count($intentos) - 1], false) . ').',
            $intentos
        );
    }

    /**
     * Las cabeceras de cada pedido: las cuatro propias y, despues, las extra (ya validadas por crearMensaje). Publica para
     * que la prueba fije lo que se manda.
     *
     * @param string[] $cabecerasExtra
     */
    public static function cabeceras(string $clave, array $cabecerasExtra = []): array
    {
        return array_merge([
            'Content-Type: application/json',
            'x-api-key: ' . $clave,
            'anthropic-version: ' . self::VERSION_API,
            // Con una imagen el cuerpo pasa de 1 MB y cURL pediria un 100-continue y esperaria la respuesta antes de enviar.
            'Expect:',
        ], array_values($cabecerasExtra));
    }

    /**
     * El envio real: un POST con cURL a $endpoint. Devuelve ['status' => int, 'body' => string, 'error' => string];
     * status 0 = no hubo respuesta (el motivo va en error). El endpoint solo se cambia en las pruebas.
     */
    public static function transporteCurl(string $endpoint = self::ENDPOINT): callable
    {
        return static function (string $clave, string $json, int $timeoutSeg, array $cabecerasExtra = []) use ($endpoint): array {
            if (!function_exists('curl_init')) {
                return ['status' => 0, 'body' => '', 'error' => 'curl no está disponible en este PHP'];
            }
            $timeoutSeg = max(1, $timeoutSeg);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => self::cabeceras($clave, $cabecerasExtra),
                CURLOPT_RETURNTRANSFER => true,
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

    private static function entorno(string $nombre): string
    {
        return (string) (getenv($nombre) ?: ($_ENV[$nombre] ?? ''));
    }

    /** Cada extra es "Nombre: valor" en UNA linea (\z, no $: el $ deja pasar un salto de linea al final) y no pisa una propia. */
    private static function cabecerasExtraValidas(array $cabecerasExtra): bool
    {
        foreach ($cabecerasExtra as $cabecera) {
            if (!is_string($cabecera) || preg_match('/^([A-Za-z][A-Za-z0-9-]*): [^\r\n]+\z/', $cabecera, $m) !== 1
                || in_array(strtolower($m[1]), self::CABECERAS_PROPIAS, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Lo que dijo el transporte, en [datos o null, intento]. Solo un 2xx con un JSON con contenido sirve; todo lo demas es
     * un intento fallido con su status, su tipo y su mensaje (sin la llave).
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

        if ($status >= 200 && $status < 300 && $json !== null && $json !== []) {
            return [$json, ['status' => $status, 'tipo' => null, 'mensaje' => null, 'request_id' => null]];
        }

        if ($status === 0) {
            $tipo = 'sin_respuesta';
            $mensaje = $error !== '' ? $error : 'sin respuesta';
        } elseif ($status >= 200 && $status < 300) {
            $tipo = 'respuesta_invalida';
            $mensaje = 'la respuesta no es un JSON con contenido';
        } else {
            $e = is_array($json['error'] ?? null) ? $json['error'] : [];
            $tipo = is_string($e['type'] ?? null) ? $e['type'] : null;
            $mensaje = is_string($e['message'] ?? null) ? $e['message'] : null;
        }
        $requestId = is_string($json['request_id'] ?? null) ? $json['request_id'] : null;

        return [null, ['status' => $status, 'tipo' => $tipo, 'mensaje' => self::limpiar($mensaje, $clave), 'request_id' => $requestId]];
    }

    /** El mensaje de un fallo sin la llave (si Anthropic o cURL la repitieran), en una linea y de largo acotado. */
    private static function limpiar(?string $texto, string $clave): ?string
    {
        if ($texto === null) {
            return null;
        }
        $texto = trim((string) preg_replace('/\s+/', ' ', str_replace($clave, '***', $texto)));
        $corto = function_exists('mb_substr') ? mb_substr($texto, 0, self::MENSAJE_MAX) : substr($texto, 0, self::MENSAJE_MAX);
        return $corto === $texto ? $texto : $corto . '...';
    }

    /** Como reconocer una llave en el log sin ponerla: sus ultimos 4 caracteres (nada si es tan corta que saldria entera). */
    private static function terminacion(string $clave): string
    {
        return strlen($clave) >= 12 ? 'termina en ' . substr($clave, -4) : 'llave corta';
    }

    /** "HTTP 401 authentication_error", y con $completo tambien el mensaje y el id del pedido: "... - invalid x-api-key [req_1]". */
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
