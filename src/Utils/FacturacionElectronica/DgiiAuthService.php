<?php

require_once(__DIR__ . '/DgiiXmlSigner.php');
require_once(__DIR__ . '/../../AmbienteResolver.php');
require_once(__DIR__ . '/../../AuditLogger.php');

/**
 * La peticion a la DGII no obtuvo respuesta HTTP: conexion reseteada, timeout, respuesta que no
 * es HTTP. Es una RuntimeException con el mismo mensaje de siempre ("HTTP request failed: ...");
 * la clase solo marca los fallos de red, los unicos que DgiiAuthService::autenticar() repite
 * (un veredicto de la DGII, como un 401 o un cuerpo sin token, no se repite).
 */
class DgiiTransportException extends RuntimeException
{
}

class DgiiAuthService
{
    private const DEFAULT_BASE_URL = 'https://ecf.dgii.gov.do';
    private const DEFAULT_ENVIRONMENT = 'testecf';
    private const DEFAULT_CERT_PATH = 'certificados/20260501-2020077-KQBYARLQB.p12';
    private const DEFAULT_TIMEOUT = 30;
    // Login saliente (autenticar): hasta 3 intentos POR LLAMADA, 2 rondas, 10 s por llamada y ~30 s en total.
    private const AUTH_INTENTOS = 3;
    private const AUTH_INTENTOS_MAX = 5;
    private const AUTH_RONDAS = 2;
    private const AUTH_TIMEOUT = 10;
    private const AUTH_PRESUPUESTO = 30;

    private string $projectRoot;
    private DgiiXmlSigner $signer;
    private bool $envLoaded = false;

    public function __construct(?DgiiXmlSigner $signer = null)
    {
        $this->projectRoot = dirname(__DIR__, 3);
        $this->signer = $signer ?: new DgiiXmlSigner();
    }

    public function obtenerSemilla(array $options = []): array
    {
        $config = $this->buildConfig($options);
        $endpoint = $this->buildEndpoint($config, 'semilla');

        $response = $this->request('GET', $endpoint, [
            'Accept: application/xml, text/xml, */*'
        ], null, $config['timeout']);

        if ($response['status_code'] < 200 || $response['status_code'] >= 300) {
            throw new RuntimeException('DGII seed request failed: ' . $this->responseSummary($response, $endpoint));
        }

        if (trim($response['body']) === '') {
            throw new RuntimeException('DGII returned an empty seed response.');
        }

        return [
            'xml' => $response['body'],
            'ambiente' => $config['environment'],
            'endpoint' => $endpoint,
            'fecha' => $this->extractXmlValue($response['body'], 'fecha')
        ];
    }

    public function firmarSemilla(string $semillaXml, array $options = []): string
    {
        $certificateContent = $this->getCertificateContent($options);
        $password = $this->getCertificatePassword($options);

        return $this->signer->sign($certificateContent, $password, $semillaXml);
    }

    public function validarSemillaFirmada(string $signedXml, array $options = []): array
    {
        $config = $this->buildConfig($options);
        $endpoint = $this->buildEndpoint($config, 'validarsemilla');
        $boundary = '----GratexDgiiBoundary' . bin2hex(random_bytes(16));
        $body = $this->buildMultipartBody($boundary, 'xml', 'semilla_firmada.xml', 'text/xml', $signedXml);

        $response = $this->request('POST', $endpoint, [
            'Accept: application/json',
            'Content-Type: multipart/form-data; boundary=' . $boundary,
            'Content-Length: ' . strlen($body)
        ], $body, $config['timeout']);

        if ($response['status_code'] < 200 || $response['status_code'] >= 300) {
            throw new RuntimeException('DGII seed validation failed: ' . $this->responseSummary($response, $endpoint));
        }

        $tokenResponse = $this->parseAuthenticationResponse($response['body']);
        $tokenResponse['ambiente'] = $config['environment'];
        $tokenResponse['endpoint'] = $endpoint;

        return $tokenResponse;
    }

    /**
     * Token de la DGII para llamar a sus servicios: el que ya se tiene y sirve, o uno nuevo.
     *
     * 1) REUSO. Cada login son dos llamadas a ecf.dgii.gov.do/<ambiente>/autenticacion y el 2026-11-28 ese
     *    servicio dejo caer ~2 de cada 3 conexiones durante horas (testecf y certecf, bien): con un login por
     *    factura una mala racha las tumba todas. El token dura una hora (su campo `expira`) y se guarda en la
     *    master (DgiiTokenCache, tabla dgii_token_cache, cifrado) hasta 30 min o hasta 5 min antes de su
     *    `expira`, lo que llegue primero. La clave es ambiente + base_url + huella del .p12: quien firma con otro
     *    certificado no comparte token. Sin la tabla (master 024 sin correr), sin MASTER_ENCRYPTION_KEY, en
     *    consola o con DGII_TOKEN_CACHE=false todo sigue como antes: un login por llamada. Un 401/403 de la
     *    DGII con un token guardado lo descarta (consultarEndpointAutenticado): un token rechazado cuesta UN
     *    intento fallido, no media hora. 'sin_cache' => true no usa el token guardado: hace un login real y deja
     *    el nuevo como el guardado (el endpoint de diagnostico; sirve tambien para forzar un token fresco).
     *
     * 2) LOGIN, cuando toca (iniciarSesion): semilla -> firma -> token, con reintento POR LLAMADA. La semilla se
     *    pide hasta DGII_AUTH_INTENTOS veces (3) y el validar, con la misma semilla firmada, otras tantas, con
     *    pausas de 1 s y de 2 s. Solo se repite un fallo de RED (DgiiTransportException: conexion reseteada,
     *    timeout, respuesta que no es HTTP). Una respuesta HTTP de la DGII (401, 5xx, un cuerpo sin token) o un
     *    fallo propio (el .p12, la firma) NO se repite: es un veredicto, no un tropiezo. Si el validar agota sus
     *    intentos por red, o contesta con un error DESPUES de un fallo de red (la semilla pudo quedar canjeada por
     *    el intento que la red tiro), se hace UNA ronda mas con una semilla nueva.
     *
     *    Repetirlo es seguro porque hasta que entrega el token no hay nada en la DGII ni en la secuencia. El
     *    envio del e-CF y las consultas (consultarEndpointAutenticado) siguen con UN solo intento: repetirlos
     *    puede duplicar un comprobante, y de eso se ocupa el write-ahead.
     *
     *    Tiempos (tiemposAuth): sin 'timeout' en $options cada llamada espera DGII_AUTH_TIMEOUT (10 s) y el
     *    login entero no pasa de ~30 s. Con 'timeout' (el POS manda POS_DGII_TIMEOUT) cada llamada espera eso y
     *    el login entero tambien: los reintentos solo caben si el fallo fue rapido (un reset tarda ~0,2 s); un
     *    cuelgue gasta el presupuesto y falla como antes.
     */
    public function autenticar(array $options = []): array
    {
        $cache = $this->cacheDeTokens();
        $clave = $cache !== null ? $this->claveDeToken($options) : null;

        if ($cache !== null && $clave !== null && empty($options['sin_cache'])) {
            $guardado = $cache->obtener($clave, (int) floor($this->reloj()));
            if ($guardado !== null) {
                $guardado['desde_cache'] = true;

                return $guardado;
            }
        }

        $token = $this->iniciarSesion($options);

        if ($cache !== null && $clave !== null) {
            $emitido = (int) floor($this->reloj());
            $cache->guardar($clave, $token, $emitido, DgiiTokenCache::calcularVence($token['expira'] ?? null, $emitido, $this->ttlToken()), $this->tenantActual());
        }

        return $token;
    }

    /** El login completo contra la DGII: semilla -> firma -> token, con los reintentos de autenticar(). */
    private function iniciarSesion(array $options): array
    {
        $maxIntentos = $this->intentosAuth();
        $maxRondas = $maxIntentos > 1 ? self::AUTH_RONDAS : 1;
        [$porLlamada, $presupuesto] = $this->tiemposAuth($options);
        $estado = [
            'max' => $maxIntentos, 'porLlamada' => $porLlamada, 'presupuesto' => $presupuesto,
            'inicio' => $this->reloj(), 'llamadas' => 0, 'fallos' => 0, 'primerFallo' => null, 'huboRed' => false,
        ];

        for ($ronda = 1; ; $ronda++) {
            $paso = 'pedir la semilla';
            try {
                $semilla = $this->conReintento(fn (int $t): array => $this->obtenerSemilla(['timeout' => $t] + $options), $estado);
                $paso = 'firmar la semilla';
                $firmada = $this->firmarSemilla($semilla['xml'], $options);
                $paso = 'validar la semilla firmada';
                $estado['huboRed'] = false;
                $token = $this->conReintento(fn (int $t): array => $this->validarSemillaFirmada($firmada, ['timeout' => $t] + $options), $estado);
                break;
            } catch (Throwable $e) {
                $porRed = $e instanceof DgiiTransportException;
                // Un error HTTP al REPETIR el validar no es un veredicto: la semilla pudo quedar canjeada por el
                // intento que la red tiro despues de que la DGII lo procesara. Se pide otra.
                $ambiguo = $paso === 'validar la semilla firmada' && !$porRed && $estado['huboRed'];
                if (($porRed || $ambiguo) && $ronda < $maxRondas && $this->quedaPresupuesto($estado, $this->pausaAuthMs(1))) {
                    $this->pausar($this->pausaAuthMs(1));
                    continue;
                }
                // Bitacora: solo los FALLOS. Antes se pedia un token por emision, asi que registrar los exitos
                // seria una fila extra por factura; un fallo, en cambio, es lo que explica un lote de emisiones
                // caidas. La excepcion sigue su curso: el emisor la registra ademas como EMIT fallido.
                $this->auditar([
                    'module'        => 'dgii-auth',
                    'action'        => 'DGII_AUTH_OUT_FAILED',
                    'entity_type'   => 'dgii_token',
                    'new_values'    => ['paso' => $paso, 'llamadas' => $estado['llamadas'], 'rondas' => $ronda],
                    'success'       => false,
                    'error_message' => $e->getMessage(),
                    'description'   => 'La DGII no entrego el token de autenticacion (fallo al ' . $paso
                        . ($estado['fallos'] > 0 && $estado['llamadas'] > 1 ? ', tras ' . $estado['llamadas'] . ' llamadas' : '') . ').',
                ]);
                throw $e;
            }
        }

        if ($estado['llamadas'] > 2) {
            // El login que solo salio al reintentar no deja otro rastro: sin esta fila no se podria medir
            // cuantas veces la DGII tropieza ni cuanto ayudo el reintento. Un login limpio son 2 llamadas.
            $this->auditar([
                'module'      => 'dgii-auth',
                'action'      => 'DGII_AUTH_OUT_RETRY_OK',
                'entity_type' => 'dgii_token',
                'new_values'  => ['llamadas' => $estado['llamadas'], 'rondas' => $ronda, 'primer_error' => substr((string) $estado['primerFallo'], 0, 200)],
                'success'     => true,
                'description' => 'La DGII entrego el token tras ' . $estado['llamadas'] . ' llamadas (las que fallaron lo hicieron por red).',
            ]);
        }

        $token['semilla_fecha'] = $semilla['fecha'];

        return $token;
    }

    /**
     * Corre $llamada(int $timeout) y la repite, con pausas de 1 s y de 2 s, mientras falle por RED, queden intentos
     * y quede presupuesto. Mientras nada haya fallado en este login, cada llamada espera lo de siempre; despues
     * de un fallo, nunca mas de lo que queda del presupuesto. Cualquier otro fallo sale tal cual.
     *
     * @param array<string, mixed> $estado lo que comparten las llamadas de un login (ver iniciarSesion)
     */
    private function conReintento(callable $llamada, array &$estado): array
    {
        for ($intento = 1; ; $intento++) {
            $timeout = $estado['fallos'] === 0 ? $estado['porLlamada'] : $this->timeoutRestante($estado);
            $estado['llamadas']++;
            try {
                return $llamada($timeout);
            } catch (DgiiTransportException $e) {
                $estado['fallos']++;
                $estado['huboRed'] = true;
                $estado['primerFallo'] ??= $e->getMessage();
                $pausaMs = $this->pausaAuthMs($intento);
                if ($intento >= $estado['max'] || !$this->quedaPresupuesto($estado, $pausaMs)) {
                    throw $e;
                }
                $this->pausar($pausaMs);
            }
        }
    }

    /** Cabe otro intento: despues de esperar $pausaMs todavia queda al menos 1 s del presupuesto. */
    private function quedaPresupuesto(array $estado, int $pausaMs): bool
    {
        return $estado['presupuesto'] - ($this->reloj() - $estado['inicio']) - $pausaMs / 1000 >= 1;
    }

    /** Lo que queda del presupuesto, de 1 s a lo que espera una llamada. */
    private function timeoutRestante(array $estado): int
    {
        return max(1, min($estado['porLlamada'], (int) floor($estado['presupuesto'] - ($this->reloj() - $estado['inicio']))));
    }

    /** Intentos POR LLAMADA del login: DGII_AUTH_INTENTOS, de 1 (sin reintentos ni segunda ronda) a 5; 3 si no esta puesto. */
    private function intentosAuth(): int
    {
        $crudo = trim((string) $this->env('DGII_AUTH_INTENTOS', ''));
        $n = $crudo === '' ? self::AUTH_INTENTOS : (int) $crudo;

        return max(1, min(self::AUTH_INTENTOS_MAX, $n));
    }

    /**
     * @return array{0: int, 1: int} [segundos que espera cada llamada del login, segundos que
     *         puede tardar el login entero contando los reintentos]
     */
    private function tiemposAuth(array $options): array
    {
        $pedido = (int) ($options['timeout'] ?? 0);
        if ($pedido > 0) {
            // Quien fija un timeout (el POS, un reenvio) quiere que la DGII caida se rinda pronto:
            // ese mismo numero es el presupuesto de todo el login.
            return [$pedido, $pedido];
        }
        $general = (int) $this->env('DGII_ECF_TIMEOUT', self::DEFAULT_TIMEOUT);
        $general = $general > 0 ? $general : self::DEFAULT_TIMEOUT;
        $propio = (int) $this->env('DGII_AUTH_TIMEOUT', self::AUTH_TIMEOUT);
        $porLlamada = min($propio > 0 ? $propio : self::AUTH_TIMEOUT, $general);

        return [$porLlamada, max($porLlamada, self::AUTH_PRESUPUESTO)];
    }

    /** Pausa antes del siguiente intento, en milisegundos: 1 s tras el primer fallo, 2 s tras los demas. */
    private function pausaAuthMs(int $intento): int
    {
        return min(2000, 1000 * $intento);
    }

    /**
     * sha256(ambiente | base_url | sha256 del .p12): de quien es un token. null si no se puede calcular (sin
     * certificado legible no hay cache: el login dara su error de siempre).
     */
    private function claveDeToken(array $options): ?string
    {
        try {
            $config = $this->buildConfig($options);

            return hash('sha256', $config['environment'] . '|' . $config['base_url'] . '|' . hash('sha256', $this->getCertificateContent($options)));
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Tope propio de reuso, en segundos (DGII_TOKEN_TTL; DgiiTokenCache::calcularVence lo acota a 60..3000). */
    private function ttlToken(): int
    {
        $n = (int) trim((string) $this->env('DGII_TOKEN_TTL', ''));

        return $n > 0 ? $n : DgiiTokenCache::TTL_DEFECTO;
    }

    private function tenantActual(): ?int
    {
        try {
            $id = class_exists('RequestContext') ? RequestContext::tenantId() : null;

            return $id !== null ? (int) $id : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * El cache de tokens, o null si esta apagado: DGII_TOKEN_CACHE=false, o sin definir en consola (los
     * runners y herramientas de linea de comandos hacen su login de siempre). protected: las pruebas ponen uno
     * sobre SQLite.
     */
    protected function cacheDeTokens(): ?DgiiTokenCache
    {
        $crudo = strtolower(trim((string) $this->env('DGII_TOKEN_CACHE', '')));
        $activo = $crudo === '' ? PHP_SAPI !== 'cli' : !in_array($crudo, ['0', 'false', 'off', 'no'], true);
        if (!$activo) {
            return null;
        }
        // Una subida a medias (falta DgiiTokenCache.php, o quedo danado) no puede tumbar las emisiones: sin el
        // archivo, sin cache, y cada login va a la DGII como siempre.
        $ruta = $this->rutaCacheTokens();
        if (!is_file($ruta)) {
            return null;
        }
        try {
            require_once $ruta;

            return new DgiiTokenCache();
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Donde esta DgiiTokenCache.php. protected: las pruebas lo apuntan a un archivo que falta o que no compila. */
    protected function rutaCacheTokens(): string
    {
        return __DIR__ . '/DgiiTokenCache.php';
    }

    /**
     * La DGII rechazo (401/403) un token: si era uno guardado, se descarta para que el siguiente intento haga
     * login en vez de repetir el mismo error hasta que venza el guardado, y queda en la bitacora (es la senal de
     * que la DGII no acepta un token reusado).
     */
    private function descartarToken(string $token, int $status): void
    {
        $cache = $this->cacheDeTokens();
        if ($cache === null || !$cache->olvidar($token)) {
            return;
        }
        $this->auditar([
            'module'        => 'dgii-auth',
            'action'        => 'DGII_TOKEN_CACHE_RECHAZADO',
            'entity_type'   => 'dgii_token',
            'new_values'    => ['status' => $status],
            'success'       => false,
            'error_message' => 'HTTP ' . $status . ' con un token guardado',
            'description'   => 'La DGII rechazo (HTTP ' . $status . ') un token guardado: se descarto y el siguiente intento hace login.',
        ]);
    }

    /** Hora en segundos con decimales. protected: las pruebas la sustituyen para no esperar de verdad. */
    protected function reloj(): float
    {
        return microtime(true);
    }

    /** Pausa entre intentos. protected por lo mismo que reloj(). */
    protected function pausar(int $milisegundos): void
    {
        usleep($milisegundos * 1000);
    }

    /** AuditLogger::log (nunca lanza). protected para que las pruebas vean lo que se registra. */
    protected function auditar(array $evento): void
    {
        AuditLogger::log($evento);
    }

    public function consultarEndpointAutenticado(string $method, string $pathOrUrl, string $bearerToken, $body = null, array $options = [], array $headers = []): array
    {
        $config = $this->buildConfig($options);
        $endpoint = $this->buildDgiiEndpoint($config, $pathOrUrl);
        $token = $this->normalizeBearerToken($bearerToken);
        $requestHeaders = $this->buildBearerHeaders($token, $headers);
        $requestBody = $body;

        if (is_array($body)) {
            $requestBody = json_encode($body);
            if ($requestBody === false) {
                throw new RuntimeException('Unable to encode DGII request body as JSON.');
            }

            if (!$this->hasHeader($requestHeaders, 'Content-Type')) {
                $requestHeaders[] = 'Content-Type: application/json';
            }
        }

        $response = $this->request(strtoupper($method), $endpoint, $requestHeaders, $requestBody, $config['timeout']);
        if (in_array((int) $response['status_code'], [401, 403], true)) {
            $this->descartarToken($token, (int) $response['status_code']);
        }
        $decoded = json_decode($response['body'], true);
        $isError = $response['status_code'] < 200 || $response['status_code'] >= 300;

        // DGII responde algunos RECHAZOS de negocio con HTTP 4xx + cuerpo JSON
        // estructurado ({"codigo":2,"estado":"Rechazado","secuenciaUtilizada":false}).
        // Con tolerate_http_errors el llamador (recepcion e-CF) recibe ese cuerpo
        // para persistir el rechazo y revertir la secuencia, en vez de tratarlo
        // como caida. Un 4xx/5xx SIN cuerpo JSON (gateway/caida real) sigue
        // lanzando excepcion.
        $tolerate = !empty($options['tolerate_http_errors']);
        if ($isError && (!$tolerate || !is_array($decoded))) {
            throw new RuntimeException('DGII authenticated request failed: ' . $this->responseSummary($response, $endpoint));
        }

        return [
            'status_code' => $response['status_code'],
            'headers' => $response['headers'],
            'body' => $response['body'],
            'data' => is_array($decoded) ? $decoded : $response['body'],
            'endpoint' => $endpoint
        ];
    }

    /**
     * GET a una pagina PUBLICA de la DGII (sin token), con la misma capa HTTP y TLS
     * que las llamadas autenticadas (DGII_ECF_CAINFO). La usa TimbreEcf para leer el
     * estado de la consulta publica del timbre (la URL del QR).
     *
     * @return array{status_code: int, headers: string, body: string}
     */
    public function obtenerPaginaPublica(string $url, ?int $timeout = null): array
    {
        if (!preg_match('#^https://(ecf|fc)\.dgii\.gov\.do/#i', $url)) {
            throw new RuntimeException('Solo paginas publicas de la DGII.');
        }
        $config = $this->buildConfig($timeout !== null && $timeout > 0 ? ['timeout' => $timeout] : []);

        return $this->request('GET', $url, [
            'Accept: text/html, */*',
            'User-Agent: Mozilla/5.0 (compatible; Fiscalpoint-API)',
        ], null, $config['timeout']);
    }

    /**
     * Ambiente (testecf | certecf | ecf) con el que autenticar() pediria el token
     * con estas mismas $options, SIN llamar a la DGII: el override de $options, el
     * del tenant (AmbienteResolver) o el global del .env, con los alias ya
     * normalizados. Lo usa quien necesita el ambiente antes de tener el token
     * (la reserva del write-ahead del POS, que pide el token despues de guardar).
     */
    public function ambienteEfectivo(array $options = []): string
    {
        return $this->buildConfig($options)['environment'];
    }

    private function buildConfig(array $options): array
    {
        // Sin override explicito: ambiente per-tenant (tenants.ambiente) o global.
        $environment = $this->normalizeEnvironment(
            $options['environment'] ?? $options['ambiente']
                ?? AmbienteResolver::active()
                ?? $this->env('DGII_ECF_ENVIRONMENT', self::DEFAULT_ENVIRONMENT)
        );

        $baseUrl = rtrim((string)($options['base_url'] ?? $this->env('DGII_ECF_BASE_URL', self::DEFAULT_BASE_URL)), '/');
        $timeout = (int)($options['timeout'] ?? $this->env('DGII_ECF_TIMEOUT', self::DEFAULT_TIMEOUT));

        return [
            'base_url' => $baseUrl,
            'environment' => $environment,
            'timeout' => $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT
        ];
    }

    private function normalizeEnvironment(string $environment): string
    {
        $normalized = strtolower(trim($environment));
        $aliases = [
            'test' => 'testecf',
            'testing' => 'testecf',
            'prueba' => 'testecf',
            'cert' => 'certecf',
            'certificacion' => 'certecf',
            'produccion' => 'ecf',
            'prod' => 'ecf'
        ];

        return $aliases[$normalized] ?? $normalized;
    }

    private function buildEndpoint(array $config, string $resource): string
    {
        return sprintf(
            '%s/%s/autenticacion/api/autenticacion/%s',
            $config['base_url'],
            trim($config['environment'], '/'),
            strtolower($resource)
        );
    }

    private function buildDgiiEndpoint(array $config, string $pathOrUrl): string
    {
        $target = trim($pathOrUrl);
        if ($target === '') {
            throw new RuntimeException('DGII endpoint path is required.');
        }

        if (preg_match('/^https?:\/\//i', $target)) {
            return $target;
        }

        $environment = trim($config['environment'], '/');
        $target = ltrim($target, '/');

        if (stripos($target, $environment . '/') === 0) {
            return $config['base_url'] . '/' . $target;
        }

        return $config['base_url'] . '/' . $environment . '/' . $target;
    }

    private function normalizeBearerToken(string $bearerToken): string
    {
        $token = trim($bearerToken);

        if (preg_match('/^Bearer\s+(.+)$/i', $token, $matches)) {
            $token = trim($matches[1]);
        }

        if ($token === '') {
            throw new RuntimeException('DGII bearer token is required.');
        }

        return $token;
    }

    private function buildBearerHeaders(string $token, array $headers): array
    {
        $cleanHeaders = [];
        foreach ($headers as $header) {
            $name = $this->headerName((string)$header);
            if (in_array($name, ['authorization', 'x-api-key', 'x-api-token'], true)) {
                continue;
            }

            $cleanHeaders[] = (string)$header;
        }

        array_unshift($cleanHeaders, 'Authorization: Bearer ' . $token);

        if (!$this->hasHeader($cleanHeaders, 'Accept')) {
            $cleanHeaders[] = 'Accept: application/json';
        }

        return $cleanHeaders;
    }

    private function hasHeader(array $headers, string $name): bool
    {
        $needle = strtolower($name);
        foreach ($headers as $header) {
            if ($this->headerName((string)$header) === $needle) {
                return true;
            }
        }

        return false;
    }

    private function headerName(string $header): string
    {
        $parts = explode(':', $header, 2);

        return strtolower(trim($parts[0]));
    }

    private function getCertificateContent(array $options): string
    {
        if (!empty($options['certificate_content_base64'])) {
            $decoded = base64_decode((string)$options['certificate_content_base64'], true);
            if ($decoded === false) {
                throw new RuntimeException('certificate_content_base64 is not valid base64.');
            }

            return $decoded;
        }

        if (!empty($options['certificate_content'])) {
            return (string)$options['certificate_content'];
        }

        $certificatePath = (string)($options['certificate_path'] ?? $options['certificado_path'] ?? $this->env('DGII_ECF_CERT_PATH', self::DEFAULT_CERT_PATH));
        if ($certificatePath === '') {
            throw new RuntimeException('Missing certificate path. Configure DGII_ECF_CERT_PATH or send certificate_path.');
        }

        $resolvedPath = $this->resolvePath($certificatePath);
        if (!is_file($resolvedPath) || !is_readable($resolvedPath)) {
            throw new RuntimeException('Certificate file was not found or is not readable');
        }

        $content = file_get_contents($resolvedPath);
        if ($content === false) {
            throw new RuntimeException('Unable to read certificate file');
        }

        return $content;
    }

    private function getCertificatePassword(array $options): string
    {
        $password = (string)($options['certificate_password'] ?? $options['certificado_password'] ?? $this->env('DGII_ECF_CERT_PASSWORD', ''));
        if ($password === '') {
            throw new RuntimeException('Missing certificate password. Configure DGII_ECF_CERT_PASSWORD or send certificate_password.');
        }

        return $password;
    }

    private function resolvePath(string $path): string
    {
        if ($this->isAbsolutePath($path)) {
            return $path;
        }

        return $this->projectRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    private function isAbsolutePath(string $path): bool
    {
        return preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1
            || str_starts_with($path, DIRECTORY_SEPARATOR)
            || str_starts_with($path, '\\\\');
    }

    private function buildMultipartBody(string $boundary, string $name, string $filename, string $contentType, string $content): string
    {
        $body = "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\n";
        $body .= "Content-Type: {$contentType}\r\n\r\n";
        $body .= $content . "\r\n";
        $body .= "--{$boundary}--\r\n";

        return $body;
    }

    /**
     * Unica puerta de salida hacia la DGII. protected solo para que las pruebas puedan sustituirla
     * (tools/test_dgii_auth_reintento.php): un metodo private no se puede sobreescribir.
     * Un fallo de red lanza DgiiTransportException; una respuesta HTTP, del codigo que sea, vuelve.
     */
    protected function request(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $this->ensureHttpTransport($url);

        if (function_exists('curl_init')) {
            return $this->curlRequest($method, $url, $headers, $body, $timeout);
        }

        return $this->streamRequest($method, $url, $headers, $body, $timeout);
    }

    private function ensureHttpTransport(string $url): void
    {
        if (stripos($url, 'https://') === 0 && !extension_loaded('openssl')) {
            throw new RuntimeException('The PHP OpenSSL extension is required for HTTPS DGII requests.');
        }

        if (!function_exists('curl_init') && !filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new RuntimeException('Enable cURL or allow_url_fopen to call DGII endpoints.');
        }
    }

    private function curlRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize HTTP client.');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout
        ]);

        $this->configureCurlTls($ch);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $rawResponse = curl_exec($ch);
        if ($rawResponse === false) {
            $error = curl_error($ch);
            if (PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }
            throw new DgiiTransportException('HTTP request failed: ' . $error);
        }

        $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $responseHeaders = substr($rawResponse, 0, $headerSize);
        $responseBody = substr($rawResponse, $headerSize);
        if (PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }

        return [
            'status_code' => $statusCode,
            'headers' => $responseHeaders,
            'body' => $responseBody
        ];
    }

    private function configureCurlTls($ch): void
    {
        $caInfo = (string)$this->env('DGII_ECF_CAINFO', '');
        if ($caInfo !== '') {
            $resolvedCaInfo = $this->resolvePath($caInfo);
            if (!is_file($resolvedCaInfo) || !is_readable($resolvedCaInfo)) {
                throw new RuntimeException('DGII_ECF_CAINFO is not readable: ' . $caInfo);
            }

            curl_setopt($ch, CURLOPT_CAINFO, $resolvedCaInfo);
        }

        if (defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
    }

    private function streamRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $contextOptions = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'timeout' => $timeout,
                'ignore_errors' => true
            ]
        ];

        $caInfo = (string)$this->env('DGII_ECF_CAINFO', '');
        if ($caInfo !== '') {
            $resolvedCaInfo = $this->resolvePath($caInfo);
            if (!is_file($resolvedCaInfo) || !is_readable($resolvedCaInfo)) {
                throw new RuntimeException('DGII_ECF_CAINFO is not readable: ' . $caInfo);
            }

            $contextOptions['ssl'] = [
                'cafile' => $resolvedCaInfo,
                'verify_peer' => true,
                'verify_peer_name' => true
            ];
        }

        if ($body !== null) {
            $contextOptions['http']['content'] = $body;
        }

        $context = stream_context_create($contextOptions);
        $responseBody = file_get_contents($url, false, $context);

        if ($responseBody === false) {
            throw new DgiiTransportException('HTTP request failed.');
        }

        $responseHeaders = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : [];
        $responseHeaders = is_array($responseHeaders) ? $responseHeaders : [];
        $headersText = implode("\r\n", $responseHeaders);
        $statusCode = 0;
        if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', $responseHeaders[0], $matches)) {
            $statusCode = (int)$matches[1];
        }

        return [
            'status_code' => $statusCode,
            'headers' => $headersText,
            'body' => $responseBody
        ];
    }

    private function parseAuthenticationResponse(string $body): array
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            return $this->normalizeTokenResponse($decoded);
        }

        $token = $this->extractXmlValue($body, 'token');
        $expira = $this->extractXmlValue($body, 'expira');
        $expedido = $this->extractXmlValue($body, 'expedido');

        if ($token !== null) {
            return $this->normalizeTokenResponse([
                'token' => $token,
                'expira' => $expira,
                'expedido' => $expedido
            ]);
        }

        throw new RuntimeException('DGII returned an authentication response that could not be parsed.');
    }

    private function normalizeTokenResponse(array $response): array
    {
        if (empty($response['token'])) {
            throw new RuntimeException('DGII authentication response does not include a token.');
        }

        return [
            'token' => $response['token'],
            'expira' => $response['expira'] ?? null,
            'expedido' => $response['expedido'] ?? null
        ];
    }

    private function extractXmlValue(string $xml, string $tagName): ?string
    {
        if (trim($xml) === '' || !str_contains($xml, '<')) {
            return null;
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return null;
        }

        $elements = $document->getElementsByTagName($tagName);
        $element = $elements->item(0);

        return $element ? trim($element->textContent) : null;
    }

    /**
     * $endpoint: la URL llamada. Solo se agrega (sin el query string) en un 401/403,
     * junto con la cabecera WWW-Authenticate: ahi la DGII responde con el cuerpo
     * vacio y el motivo (token vencido, firma, audiencia...) viene en la cabecera.
     * Sin ella un "HTTP 401" no dice que servicio ni que ambiente rechazo el token
     * (caso tenant 18, 2026-11-13, GET /api/integracion/estado).
     */
    private function responseSummary(array $response, ?string $endpoint = null): string
    {
        $body = trim(strip_tags($response['body']));
        if (strlen($body) > 500) {
            $body = substr($body, 0, 500) . '...';
        }

        $summary = 'HTTP ' . $response['status_code'] . ($body !== '' ? ' - ' . $body : '');
        if (in_array((int) $response['status_code'], [401, 403], true)) {
            $wwwAuth = self::headerValue((string) ($response['headers'] ?? ''), 'WWW-Authenticate');
            if ($wwwAuth !== null) {
                $summary .= ' [WWW-Authenticate: ' . $wwwAuth . ']';
            }
            if ($endpoint !== null && $endpoint !== '') {
                $summary .= ' [' . strtok($endpoint, '?') . ']';
            }
        }

        return $summary;
    }

    /**
     * Valor de una cabecera en el bloque crudo de cabeceras de la respuesta (el
     * ultimo, si hubo redirecciones o un 100 Continue). null si no vino.
     */
    public static function headerValue(string $rawHeaders, string $name): ?string
    {
        if ($rawHeaders === '' || !preg_match_all('/^' . preg_quote($name, '/') . ':[ \t]*(.*)$/mi', $rawHeaders, $m)) {
            return null;
        }
        $value = trim((string) end($m[1]));
        if ($value === '') {
            return null;
        }

        return strlen($value) > 300 ? substr($value, 0, 300) . '...' : $value;
    }

    private function env(string $key, $default = null)
    {
        $this->loadEnvFile();

        $value = getenv($key);

        return $value === false ? $default : $value;
    }

    private function loadEnvFile(): void
    {
        if ($this->envLoaded) {
            return;
        }

        $this->envLoaded = true;
        $path = $this->projectRoot . DIRECTORY_SEPARATOR . '.env';

        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            if ($key === '' || (!$this->canOverrideEnvValue($key) && getenv($key) !== false)) {
                continue;
            }

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            $value = $this->normalizeEnvValue($key, $value);

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private function canOverrideEnvValue(string $key): bool
    {
        return in_array($key, ['OPENSSL_CONF', 'OPENSSL_MODULES'], true);
    }

    private function normalizeEnvValue(string $key, string $value): string
    {
        if (!in_array($key, ['OPENSSL_CONF', 'OPENSSL_MODULES', 'DGII_ECF_CAINFO'], true)) {
            return $value;
        }

        if ($value === '' || $this->isAbsolutePath($value)) {
            return $value;
        }

        return $this->resolvePath($value);
    }
}
