<?php
/**
 * test_dgii_auth_reintento.php — El reintento del login saliente a la DGII, POR LLAMADA
 * (DgiiAuthService::autenticar -> iniciarSesion). Sin red, sin base y sin esperar de verdad: la peticion, el
 * reloj, la pausa, la firma y la bitacora se sustituyen por un guion (AuthGuion, tools/dgii_auth_test_lib.php).
 * El token reutilizado tiene su propia suite: tools/test_dgii_token_cache.php.
 *
 * Origen (2026-11-28, tenants 15, 17 y 18, ambiente ecf): la DGII reseteaba ~2 de cada 3 conexiones de
 * ecf.dgii.gov.do/ecf/autenticacion ("OpenSSL SSL_read: Connection reset by peer", timeouts de 30 s,
 * "Received HTTP/0.9 when not allowed"; testecf y certecf, bien). Cada emision y cada consulta de estado
 * pedian un token nuevo (dos llamadas) y un solo tropiezo tumbaba la factura: 5 de 22 intentos pasaron.
 * Repetir el login ENTERO (la primera version) rescata poco cuando los fallos vienen en rachas: hay que
 * repetir cada llamada por separado.
 *
 * Lo que fija:
 *   - La semilla se pide hasta 3 veces; el validar, con la MISMA semilla firmada, otras 3. Pausas de 1 s y 2 s.
 *   - Si el validar agota sus intentos por red, o contesta con un error DESPUES de un fallo de red (la semilla
 *     pudo quedar canjeada), una segunda ronda con semilla nueva. Maximo 2 rondas.
 *   - Una respuesta HTTP de la DGII (401, 503, cuerpo sin token) o un fallo propio (la firma) NO se repite.
 *   - Tiempos: 10 s por llamada y ~30 s en total; con un 'timeout' pedido (el POS) ese numero es tambien el
 *     presupuesto de todo el login. Sin fallos todavia, cada llamada espera lo de siempre.
 *   - El envio del e-CF y las consultas (consultarEndpointAutenticado) siguen con UN intento.
 *   - La bitacora: el fallo final lleva llamadas y rondas; el login que solo salio al reintentar deja
 *     DGII_AUTH_OUT_RETRY_OK; el login sano no deja nada.
 *
 * Uso:
 *   php tools/test_dgii_auth_reintento.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/dgii_auth_test_lib.php';

$cab401 = "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Bearer error=\"invalid_token\"\r\n";
$cuerposValidar = static fn (AuthGuion $a): array => array_values(array_map(static fn (array $c): string => (string) $c[1], array_filter($a->cuerpos, static fn (array $c): bool => $c[0] === 'validarsemilla')));

// ---------------------------------------------------------------------------
echo "1) El login sano no cambia: dos llamadas, sin pausas y sin bitacora\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F1'), ag_token('TOKEN-SECRETO-1')]);
wa_chk('devuelve el token y la fecha de la semilla', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-1' && ($token['semilla_fecha'] ?? null) === 'F1', [$token, $e?->getMessage()]);
wa_chk('semilla y validarsemilla, de 10 s cada una', $a->llamadas === [['semilla', 10], ['validarsemilla', 10]], $a->llamadas);
wa_chk('una firma, ninguna pausa, ninguna fila de bitacora', $a->firmas === 1 && $a->pausas === [] && $a->eventos === [], [$a->firmas, $a->pausas, $a->eventos]);
wa_chk('sin cache de tokens no se marca como guardado', !isset($token['desde_cache']), $token);

// ---------------------------------------------------------------------------
echo "2) Un reset al pedir la semilla: se repite SOLO la semilla\n";
[$a, $token, $e] = ag_escenario([ag_reset(), ag_semilla('F2'), ag_token('TOKEN-SECRETO-2')]);
wa_chk('devuelve el token del segundo intento, con SU semilla', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-2' && ($token['semilla_fecha'] ?? null) === 'F2', [$token, $e?->getMessage()]);
wa_chk('semilla, semilla, validarsemilla, todas de 10 s', $a->llamadas === [['semilla', 10], ['semilla', 10], ['validarsemilla', 10]], $a->llamadas);
wa_chk('una pausa de 1 s y una sola firma', $a->pausas === [1000] && $a->firmas === 1, [$a->pausas, $a->firmas]);
$ev = $a->evento('DGII_AUTH_OUT_RETRY_OK');
wa_chk('UNA fila DGII_AUTH_OUT_RETRY_OK, de exito, con 3 llamadas, 1 ronda y el primer error',
    count($a->eventos) === 1 && $ev !== null && $ev['success'] === true && ($ev['new_values']['llamadas'] ?? null) === 3 && ($ev['new_values']['rondas'] ?? null) === 1
    && str_contains((string) ($ev['new_values']['primer_error'] ?? ''), 'Connection reset by peer'), $a->eventos);
wa_chk('la fila de bitacora no lleva el token', !str_contains((string) json_encode($a->eventos), 'TOKEN-SECRETO'), $a->eventos);

// ---------------------------------------------------------------------------
echo "3) Un reset al validar: se repite SOLO el validar, con la misma semilla firmada\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F3'), ag_reset(), ag_token('TOKEN-SECRETO-3')]);
wa_chk('devuelve el token y la semilla del unico pedido', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-3' && ($token['semilla_fecha'] ?? null) === 'F3', [$token, $e?->getMessage()]);
wa_chk('semilla, validar (cae), validar', array_column($a->llamadas, 0) === ['semilla', 'validarsemilla', 'validarsemilla'], $a->llamadas);
$cuerpos = $cuerposValidar($a);
// Cada pedido arma su multipart con otro boundary al azar: lo que tiene que ser igual es la semilla firmada.
$firmadaDe = static fn (string $cuerpo): ?string => preg_match('#<firmada>.*?</firmada>#s', $cuerpo, $m) === 1 ? $m[0] : null;
wa_chk('el segundo validar manda LA MISMA semilla firmada (no se pidio otra)', count($cuerpos) === 2 && $firmadaDe($cuerpos[0]) !== null
    && $firmadaDe($cuerpos[0]) === $firmadaDe($cuerpos[1]) && str_contains($cuerpos[0], 'v-F3'), array_map($firmadaDe, $cuerpos));
wa_chk('una sola firma y una pausa de 1 s', $a->firmas === 1 && $a->pausas === [1000], [$a->firmas, $a->pausas]);
wa_chk('RETRY_OK con 3 llamadas y 1 ronda', ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['llamadas'] ?? null) === 3 && ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['rondas'] ?? null) === 1, $a->eventos);

// ---------------------------------------------------------------------------
echo "4) Dos resets al validar y sale al tercero (sin segunda ronda)\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F4'), ag_reset(), ag_reset(), ag_token('TOKEN-SECRETO-4')]);
wa_chk('devuelve el token', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-4', [$token, $e?->getMessage()]);
wa_chk('4 llamadas, una firma y pausas de 1 s y de 2 s', count($a->llamadas) === 4 && $a->firmas === 1 && $a->pausas === [1000, 2000], [$a->llamadas, $a->firmas, $a->pausas]);
wa_chk('RETRY_OK de 4 llamadas y 1 ronda', ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['llamadas'] ?? null) === 4 && ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['rondas'] ?? null) === 1, $a->eventos);

// ---------------------------------------------------------------------------
echo "5) El validar agota sus 3 intentos por red: otra ronda con semilla NUEVA\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F5a'), ag_reset(), ag_reset(), ag_reset(), ag_semilla('F5b'), ag_token('TOKEN-SECRETO-5')]);
wa_chk('devuelve el token y la fecha de la segunda semilla', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-5' && ($token['semilla_fecha'] ?? null) === 'F5b', [$token, $e?->getMessage()]);
wa_chk('semilla, validar x3, semilla, validar: 6 llamadas y 2 firmas', array_column($a->llamadas, 0) === ['semilla', 'validarsemilla', 'validarsemilla', 'validarsemilla', 'semilla', 'validarsemilla'] && $a->firmas === 2, [$a->llamadas, $a->firmas]);
wa_chk('pausas de 1 s, 2 s y 1 s entre rondas', $a->pausas === [1000, 2000, 1000], $a->pausas);
$cuerpos = $cuerposValidar($a);
wa_chk('los 3 primeros validar llevan la semilla vieja y el ultimo la nueva', count($cuerpos) === 4
    && str_contains($cuerpos[0], 'v-F5a') && str_contains($cuerpos[2], 'v-F5a') && str_contains($cuerpos[3], 'v-F5b') && !str_contains($cuerpos[3], 'v-F5a'), count($cuerpos));
wa_chk('RETRY_OK con 6 llamadas y 2 rondas', ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['llamadas'] ?? null) === 6 && ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['rondas'] ?? null) === 2, $a->eventos);

// ---------------------------------------------------------------------------
echo "6) La semilla agota sus 3 intentos por red: otra ronda\n";
[$a, $token, $e] = ag_escenario([ag_reset(), ag_reset(), ag_reset(), ag_semilla('F6'), ag_token('TOKEN-SECRETO-6')]);
wa_chk('devuelve el token', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-6' && ($token['semilla_fecha'] ?? null) === 'F6', [$token, $e?->getMessage()]);
wa_chk('5 llamadas y pausas de 1 s, 2 s y 1 s entre rondas', count($a->llamadas) === 5 && $a->pausas === [1000, 2000, 1000], [$a->llamadas, $a->pausas]);
wa_chk('RETRY_OK con 5 llamadas y 2 rondas', ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['llamadas'] ?? null) === 5 && ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['rondas'] ?? null) === 2, $a->eventos);

// ---------------------------------------------------------------------------
echo "7) La DGII sigue reseteando: dos rondas de 3 y falla con el mensaje del ULTIMO intento\n";
[$a, $token, $e] = ag_escenario(array_map(static fn (string $l): Closure => ag_reset('HTTP request failed: ' . $l), ['A', 'B', 'C', 'D', 'E', 'F', 'G']));
wa_chk('lanza DgiiTransportException (que es una RuntimeException) con el mensaje del 6o intento',
    $e instanceof DgiiTransportException && $e instanceof RuntimeException && $e->getMessage() === 'HTTP request failed: F', $e === null ? $token : [get_class($e), $e->getMessage()]);
wa_chk('6 llamadas (la septima del guion no se usa) y pausas 1, 2, 1, 1, 2 s', count($a->llamadas) === 6 && count($a->guion) === 1 && $a->pausas === [1000, 2000, 1000, 1000, 2000], [$a->llamadas, $a->pausas]);
$ev = $a->evento('DGII_AUTH_OUT_FAILED');
wa_chk('UNA fila DGII_AUTH_OUT_FAILED de fallo, con paso, 6 llamadas, 2 rondas y el error del ultimo',
    count($a->eventos) === 1 && $ev !== null && $ev['success'] === false && ($ev['new_values']['llamadas'] ?? null) === 6 && ($ev['new_values']['rondas'] ?? null) === 2
    && ($ev['new_values']['paso'] ?? null) === 'pedir la semilla' && ($ev['error_message'] ?? null) === 'HTTP request failed: F', $a->eventos);
wa_chk('la descripcion dice cuantas llamadas', ($ev['description'] ?? '') === 'La DGII no entrego el token de autenticacion (fallo al pedir la semilla, tras 6 llamadas).', $ev['description'] ?? null);

// ---------------------------------------------------------------------------
echo "8) Una respuesta de la DGII no se repite (es un veredicto, no un tropiezo)\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F8'), ag_http(401, '', $cab401), ag_semilla('F8b'), ag_token()]);
wa_chk('401 al validar: RuntimeException normal (no de red) con el mensaje de siempre',
    $e instanceof RuntimeException && !($e instanceof DgiiTransportException) && str_starts_with($e->getMessage(), 'DGII seed validation failed: HTTP 401'), $e === null ? $token : [get_class($e), $e->getMessage()]);
wa_chk('2 llamadas, 1 firma, ninguna pausa', count($a->llamadas) === 2 && $a->firmas === 1 && $a->pausas === [], [$a->llamadas, $a->firmas, $a->pausas]);
$ev = $a->evento('DGII_AUTH_OUT_FAILED');
wa_chk('la bitacora lleva 2 llamadas y 1 ronda, y la descripcion es la de antes del reintento',
    $ev !== null && ($ev['new_values']['llamadas'] ?? null) === 2 && ($ev['new_values']['rondas'] ?? null) === 1 && ($ev['new_values']['paso'] ?? null) === 'validar la semilla firmada'
    && ($ev['description'] ?? '') === 'La DGII no entrego el token de autenticacion (fallo al validar la semilla firmada).', $a->eventos);

[$a, $token, $e] = ag_escenario([ag_reset(), ag_semilla('F8f'), ag_http(401, '', $cab401), ag_semilla('F8g'), ag_token()]);
wa_chk('un fallo de red al pedir la semilla NO vuelve ambiguo el 401 del validar: es un veredicto, de una sola ronda',
    $e instanceof RuntimeException && !($e instanceof DgiiTransportException) && str_starts_with($e->getMessage(), 'DGII seed validation failed: HTTP 401')
    && count($a->llamadas) === 3 && ($a->evento('DGII_AUTH_OUT_FAILED')['new_values']['rondas'] ?? null) === 1, $e === null ? $token : [$e->getMessage(), count($a->llamadas)]);

[$a, $token, $e] = ag_escenario([ag_http(503, '<html><body>Servicio no disponible</body></html>'), ag_semilla('F8c'), ag_token()]);
wa_chk('503 al pedir la semilla: no se repite', $e instanceof RuntimeException && !($e instanceof DgiiTransportException)
    && str_starts_with($e->getMessage(), 'DGII seed request failed: HTTP 503') && count($a->llamadas) === 1 && $a->pausas === [], $e === null ? $token : $e->getMessage());

[$a, $token, $e] = ag_escenario([ag_semilla('F8d'), ag_http(200, '<html>no es un token</html>'), ag_semilla('F8e'), ag_token()]);
wa_chk('200 con un cuerpo que no es un token: no se repite', $e instanceof RuntimeException && !($e instanceof DgiiTransportException)
    && count($a->llamadas) === 2 && $a->pausas === [], $e === null ? $token : $e->getMessage());

// ---------------------------------------------------------------------------
echo "9) Un fallo propio (la firma) tampoco se repite\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F9'), ag_token()], [], [], null, null, static function (AuthGuion $a): void {
    $a->fallaLaFirma = true;
});
wa_chk('sale a la primera con el mensaje de siempre', $e instanceof RuntimeException && !($e instanceof DgiiTransportException)
    && str_starts_with($e->getMessage(), 'Missing certificate password'), $e === null ? $token : $e->getMessage());
$ev = $a->evento('DGII_AUTH_OUT_FAILED');
wa_chk('una llamada, sin pausas, y la bitacora dice que fallo al firmar con la descripcion de siempre',
    count($a->llamadas) === 1 && $a->pausas === [] && ($ev['new_values']['paso'] ?? null) === 'firmar la semilla'
    && ($ev['description'] ?? '') === 'La DGII no entrego el token de autenticacion (fallo al firmar la semilla).', [$a->llamadas, $a->eventos]);

// ---------------------------------------------------------------------------
echo "10) Un error HTTP al repetir el validar es AMBIGUO (la semilla pudo canjearse): semilla nueva\n";
[$a, $token, $e] = ag_escenario([ag_semilla('F10a'), ag_reset(), ag_http(400, '{"error":"semilla ya utilizada"}'), ag_semilla('F10b'), ag_token('TOKEN-SECRETO-10')]);
wa_chk('devuelve el token y la fecha de la segunda semilla', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-10' && ($token['semilla_fecha'] ?? null) === 'F10b', [$token, $e?->getMessage()]);
wa_chk('semilla, validar (cae), validar (400), semilla, validar: 5 llamadas y 2 firmas', array_column($a->llamadas, 0) === ['semilla', 'validarsemilla', 'validarsemilla', 'semilla', 'validarsemilla'] && $a->firmas === 2, [$a->llamadas, $a->firmas]);
wa_chk('pausas de 1 s y de 1 s entre rondas, y RETRY_OK con 5 llamadas y 2 rondas', $a->pausas === [1000, 1000]
    && ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['llamadas'] ?? null) === 5 && ($a->evento('DGII_AUTH_OUT_RETRY_OK')['new_values']['rondas'] ?? null) === 2, [$a->pausas, $a->eventos]);

[$a, $token, $e] = ag_escenario([ag_semilla('F10c'), ag_reset(), ag_http(400, '{"error":"semilla ya utilizada"}'), ag_semilla('F10d'), ag_http(401, '', $cab401), ag_token()]);
wa_chk('el 401 de la segunda ronda (sin fallo de red antes) SI es un veredicto: se detiene', $e instanceof RuntimeException && !($e instanceof DgiiTransportException)
    && str_starts_with($e->getMessage(), 'DGII seed validation failed: HTTP 401') && count($a->llamadas) === 5, $e === null ? $token : [$e->getMessage(), count($a->llamadas)]);
$ev = $a->evento('DGII_AUTH_OUT_FAILED');
wa_chk('FAILED con 5 llamadas, 2 rondas y sin fila RETRY_OK', count($a->eventos) === 1 && ($ev['new_values']['llamadas'] ?? null) === 5 && ($ev['new_values']['rondas'] ?? null) === 2
    && str_contains((string) ($ev['description'] ?? ''), 'tras 5 llamadas'), $a->eventos);

// ---------------------------------------------------------------------------
echo "11) DGII_AUTH_INTENTOS: apaga, acorta, alarga con tope y vacio = el de siempre\n";
[$a, , $e] = ag_escenario([ag_reset(), ag_reset(), ag_reset()], [], ['DGII_AUTH_INTENTOS' => '1']);
$ev = $a->evento('DGII_AUTH_OUT_FAILED');
wa_chk('=1: una llamada, ninguna pausa, ninguna segunda ronda, y la descripcion sin "tras"', $e instanceof DgiiTransportException && count($a->llamadas) === 1 && $a->pausas === []
    && ($ev['description'] ?? '') === 'La DGII no entrego el token de autenticacion (fallo al pedir la semilla).', [$a->llamadas, $a->pausas, $ev['description'] ?? null]);
[$a, , $e] = ag_escenario([ag_semilla('F11'), ag_reset(), ag_semilla('F11b'), ag_token()], [], ['DGII_AUTH_INTENTOS' => '1']);
wa_chk('=1: el validar que cae no se repite ni pide otra semilla', $e instanceof DgiiTransportException && count($a->llamadas) === 2 && $a->firmas === 1 && $a->pausas === [], [$a->llamadas, $a->pausas]);
[$a, , $e] = ag_escenario([ag_reset(), ag_reset(), ag_reset()], [], ['DGII_AUTH_INTENTOS' => '0']);
wa_chk('=0: tambien sin reintentos', $e instanceof DgiiTransportException && count($a->llamadas) === 1, $a->llamadas);
[$a, , $e] = ag_escenario(array_fill(0, 6, ag_reset()), [], ['DGII_AUTH_INTENTOS' => '2']);
wa_chk('=2: dos intentos por llamada y dos rondas (4 llamadas; pausas de 1 s, 1 s entre rondas y 1 s)', $e instanceof DgiiTransportException && count($a->llamadas) === 4 && $a->pausas === [1000, 1000, 1000], [$a->llamadas, $a->pausas]);
[$a, , $e] = ag_escenario(array_fill(0, 14, ag_reset()), [], ['DGII_AUTH_INTENTOS' => '99']);
wa_chk('=99: el tope es 5 intentos por llamada (10 llamadas en 2 rondas), con pausas de 1, 2, 2 y 2 s', $e instanceof DgiiTransportException && count($a->llamadas) === 10
    && $a->pausas === [1000, 2000, 2000, 2000, 1000, 1000, 2000, 2000, 2000], [count($a->llamadas), $a->pausas]);
[$a, , $e] = ag_escenario(array_fill(0, 8, ag_reset()), [], ['DGII_AUTH_INTENTOS' => '']);
wa_chk("='' (vacio): los 3 de siempre (6 llamadas en 2 rondas)", $e instanceof DgiiTransportException && count($a->llamadas) === 6, $a->llamadas);

// ---------------------------------------------------------------------------
echo "12) Con un 'timeout' pedido (el POS): ese numero es el presupuesto de todo el login\n";
[$a, $token, $e] = ag_escenario([ag_reset(), ag_semilla('F12'), ag_token('TOKEN-SECRETO-12')], ['timeout' => 3]);
wa_chk('un reset rapido SI cabe: 3 s la primera llamada y 1 s las demas', $e === null && ($token['token'] ?? null) === 'TOKEN-SECRETO-12'
    && $a->llamadas === [['semilla', 3], ['semilla', 1], ['validarsemilla', 1]], [$a->llamadas, $e?->getMessage()]);
wa_chk('el login entero no paso de 3 s', $a->transcurrido() <= 3.0, $a->transcurrido());

[$a, , $e] = ag_escenario([ag_cuelga(), ag_semilla('F12b'), ag_token()], ['timeout' => 3]);
wa_chk('una DGII que no contesta gasta los 3 s: sin reintento, falla como antes', $e instanceof DgiiTransportException && count($a->llamadas) === 1 && $a->pausas === [] && $a->transcurrido() === 3.0, [$a->llamadas, $a->pausas, $a->transcurrido()]);

[$a, , $e] = ag_escenario([ag_reset(), ag_semilla('F12c'), ag_token()], ['timeout' => 1]);
wa_chk('con timeout de 1 s no queda presupuesto para la pausa: sin reintento', $e instanceof DgiiTransportException && count($a->llamadas) === 1 && $a->pausas === [], [$a->llamadas, $a->pausas]);

[$a, $token, $e] = ag_escenario([ag_semilla('F12d', 2.9), ag_token('TOKEN-SECRETO-12d')], ['timeout' => 3]);
wa_chk('sin ningun fallo, cada llamada espera lo de siempre aunque la anterior haya sido lenta (3 s y 3 s)', $e === null && $a->llamadas === [['semilla', 3], ['validarsemilla', 3]], [$a->llamadas, $e?->getMessage()]);

// ---------------------------------------------------------------------------
echo "13) Sin 'timeout': 10 s por llamada y el login entero no pasa de 30 s\n";
[$a, , $e] = ag_escenario([ag_cuelga(), ag_cuelga(), ag_cuelga(), ag_cuelga()]);
wa_chk('3 intentos que se cuelgan: 10 s, 10 s y los 7 s que quedan', $e instanceof DgiiTransportException && array_column($a->llamadas, 1) === [10, 10, 7], $a->llamadas);
wa_chk('en total 30 s (pausas incluidas), ni uno mas, sin segunda ronda', $a->transcurrido() === 30.0 && $a->pausas === [1000, 2000], [$a->transcurrido(), $a->pausas]);
$ev = $a->evento('DGII_AUTH_OUT_FAILED');
wa_chk('el fallo final dice 3 llamadas y 1 ronda', ($ev['new_values']['llamadas'] ?? null) === 3 && ($ev['new_values']['rondas'] ?? null) === 1, $a->eventos);

[$a, , ] = ag_escenario([ag_semilla('F13'), ag_token()], [], ['DGII_AUTH_TIMEOUT' => '4']);
wa_chk('DGII_AUTH_TIMEOUT=4: llamadas de 4 s', array_column($a->llamadas, 1) === [4, 4], $a->llamadas);
[$a, , ] = ag_escenario([ag_semilla('F13b'), ag_token()], [], ['DGII_ECF_TIMEOUT' => '3']);
wa_chk('DGII_ECF_TIMEOUT=3 corta el login a 3 s aunque el propio sea de 10', array_column($a->llamadas, 1) === [3, 3], $a->llamadas);
[$a, , ] = ag_escenario([ag_semilla('F13c'), ag_token()], [], ['DGII_ECF_TIMEOUT' => '60']);
wa_chk('DGII_ECF_TIMEOUT=60 no alarga el login: sigue en 10 s', array_column($a->llamadas, 1) === [10, 10], $a->llamadas);

// ---------------------------------------------------------------------------
echo "14) El envio y las consultas NO se repiten: un solo intento\n";
$a = new AuthGuion();
$a->guion = [ag_reset()];
$e = null;
try {
    ag_con_env(AG_ENV_BASE, static fn () => $a->consultarEndpointAutenticado('POST', 'recepcion/api/FacturasElectronicas', 'tok', '<ECF/>', ['environment' => 'ecf', 'base_url' => 'https://dgii.invalid']));
} catch (Throwable $e) {
}
wa_chk('un reset al enviar sale tal cual: una llamada, ninguna pausa, ninguna bitacora',
    $e instanceof DgiiTransportException && count($a->llamadas) === 1 && $a->pausas === [] && $a->eventos === [], [$a->llamadas, $a->pausas, $e?->getMessage()]);

// ---------------------------------------------------------------------------
echo "15) La excepcion de red es compatible con todo lo anterior\n";
$x = new DgiiTransportException('HTTP request failed: x');
wa_chk('es una RuntimeException con codigo 0 y el mismo mensaje', $x instanceof RuntimeException && $x->getCode() === 0 && $x->getMessage() === 'HTTP request failed: x');

// La puerta real (curl o streams): una conexion rechazada sale como DgiiTransportException.
$real = new DgiiAuthService();
$e = null;
set_error_handler(static fn (): bool => true);
try {
    $real->obtenerSemilla(['environment' => 'ecf', 'base_url' => 'http://127.0.0.1:1', 'timeout' => 2]);
} catch (Throwable $e) {
} finally {
    restore_error_handler();
}
wa_chk('una conexion rechazada (127.0.0.1:1) sale como DgiiTransportException "HTTP request failed"',
    $e instanceof DgiiTransportException && str_starts_with($e->getMessage(), 'HTTP request failed'), $e === null ? 'no lanzo' : [get_class($e), $e->getMessage()]);

wa_fin();
