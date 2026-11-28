<?php
/**
 * test_dgii_token_cache.php — El token de la DGII reutilizado (src/Utils/FacturacionElectronica/DgiiTokenCache.php,
 * master_migrations/024_dgii_token_cache.sql) y su uso desde DgiiAuthService::autenticar. Sin red ni MySQL: el SQL
 * real corre sobre SQLite en memoria (se salta si no hay pdo_sqlite) y la DGII, el reloj y la bitacora son de mentira
 * (AuthGuion, tools/dgii_auth_test_lib.php). El reintento por llamada tiene su suite: test_dgii_auth_reintento.php.
 *
 * Origen (2026-11-28): el servicio de autenticacion de la DGII dejo caer ~2 de cada 3 conexiones durante horas y con
 * un login por factura una mala racha tumbaba todas. El token dura una hora: se guarda cifrado en la master y lo
 * reusa toda la plataforma.
 *
 * Lo que fija:
 *   - calcularVence: lo menor entre 30 min y 5 min antes del `expira`; un `expira` sin zona se ignora.
 *   - El token se guarda CIFRADO (nunca en claro), se reusa solo con 2 min de margen, cuenta sus usos, se descarta
 *     por su hash, y cualquier fallo del cache (tabla, llave, conexion) es "sin cache": nunca rompe un login.
 *   - La clave: ambiente + base_url + huella del .p12. 'sin_cache' obliga a un login real.
 *   - Un 401/403 de la DGII con un token guardado lo descarta y lo deja en la bitacora.
 *   - La tabla de pruebas coincide con la de la migracion.
 *
 * Uso:
 *   php tools/test_dgii_token_cache.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/dgii_auth_test_lib.php';

/** DgiiAuthService de verdad, solo para ver si cacheDeTokens() lo enciende segun el entorno y los archivos. */
final class AuthCacheReal extends DgiiAuthService
{
    public ?string $ruta = null;

    public function cache(): ?DgiiTokenCache
    {
        return $this->cacheDeTokens();
    }

    protected function rutaCacheTokens(): string
    {
        return $this->ruta ?? parent::rutaCacheTokens();
    }
}

$E = 1790000000; // un instante de referencia (segundos Unix)
$z = static fn (int $ts): string => gmdate('Y-m-d\TH:i:s\Z', $ts);
$filas = static fn (PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM dgii_token_cache')->fetchColumn();
$cab401 = "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Bearer error=\"invalid_token\"\r\n";
$cab = ['environment' => 'ecf', 'base_url' => 'https://dgii.invalid'];

// ---------------------------------------------------------------------------
echo "A) calcularVence: lo menor entre 30 min y 5 min antes del expira\n";
wa_chk('expira a +1 h: vence a los 30 min (el tope propio)', DgiiTokenCache::calcularVence($z($E + 3600), $E) === $E + 1800);
wa_chk('expira a +10 min: vence 5 min antes de su expira (a los 5 min)', DgiiTokenCache::calcularVence($z($E + 600), $E) === $E + 300);
wa_chk('expira a +4 min: vence ANTES de emitirse (no se guardara)', DgiiTokenCache::calcularVence($z($E + 240), $E) === $E - 60);
wa_chk('un expira sin zona horaria se ignora (la hora local de la DGII y la UTC difieren 4 h)', DgiiTokenCache::calcularVence('2026-11-28T11:00:00', $E) === $E + 1800);
wa_chk('un expira con -04:00 es el mismo instante que con Z', DgiiTokenCache::aSegundos('2026-11-28T11:00:00-04:00') === DgiiTokenCache::aSegundos('2026-11-28T15:00:00Z') && DgiiTokenCache::aSegundos('2026-11-28T15:00:00Z') !== null);
wa_chk('con fracciones de segundo y Z tambien se entiende', DgiiTokenCache::aSegundos('2026-11-28T15:00:00.1234567Z') === DgiiTokenCache::aSegundos('2026-11-28T15:00:00Z'));
wa_chk('sin expira, vacio o basura: el tope propio', DgiiTokenCache::calcularVence(null, $E) === $E + 1800 && DgiiTokenCache::calcularVence('', $E) === $E + 1800 && DgiiTokenCache::calcularVence('manana a las 3Z', $E) === $E + 1800);
wa_chk('el tope propio se acota a 60..3000 s', DgiiTokenCache::calcularVence(null, $E, 5) === $E + 60 && DgiiTokenCache::calcularVence(null, $E, 99999) === $E + 3000 && DgiiTokenCache::calcularVence(null, $E, 600) === $E + 600);

if (!extension_loaded('pdo_sqlite')) {
    echo "  (SALTADA: falta pdo_sqlite; las partes B y C no corren)\n";
} else {
    // -----------------------------------------------------------------------
    echo "B) DgiiTokenCache sobre SQLite: cifrado, margen, usos, reemplazo y descarte\n";
    [$pdo, $cache] = ag_cache_sqlite();
    $tok = ['token' => 'TOKEN-SECRETO-B1', 'ambiente' => 'ecf', 'endpoint' => 'https://dgii.invalid/ecf/autenticacion/api/autenticacion/validarsemilla',
        'expira' => $z($E + 3600), 'expedido' => $z($E), 'semilla_fecha' => 'F1'];
    $vence = $E + 1800;
    $cache->guardar('k1', $tok, $E, $vence, 17);
    $fila = $pdo->query('SELECT * FROM dgii_token_cache')->fetch();
    wa_chk('guarda UNA fila y el token NO esta en claro en ninguna columna', $filas($pdo) === 1 && !str_contains((string) json_encode($fila), 'TOKEN-SECRETO-B1'), $fila);
    $crudo = (string) base64_decode((string) ($fila['token_cifrado'] ?? ''), true);
    wa_chk('esta cifrado de verdad (no solo en base64): sus bytes no lo contienen, miden iv+tag+texto y la llave lo devuelve',
        !str_contains($crudo, 'TOKEN-SECRETO-B1') && strlen($crudo) === 28 + strlen('TOKEN-SECRETO-B1') && TenantResolver::decrypt($crudo) === 'TOKEN-SECRETO-B1', strlen($crudo));
    wa_chk('token_hash es el sha256 del token y guarda ambiente, tenant y las fechas Unix', ($fila['token_hash'] ?? null) === hash('sha256', 'TOKEN-SECRETO-B1')
        && ($fila['ambiente'] ?? null) === 'ecf' && (int) $fila['tenant_id'] === 17 && (int) $fila['emitido_en'] === $E && (int) $fila['vence_en'] === $vence && (int) $fila['usos'] === 0, $fila);
    wa_chk('la meta guarda solo lo que no es secreto', array_keys(json_decode((string) $fila['meta'], true)) === ['ambiente', 'endpoint', 'expira', 'expedido', 'semilla_fecha'], $fila['meta'] ?? null);
    $hit = $cache->obtener('k1', $E + 10);
    wa_chk('obtener devuelve el token y todo lo guardado, con la forma del login', ($hit['token'] ?? null) === 'TOKEN-SECRETO-B1' && ($hit['ambiente'] ?? null) === 'ecf'
        && ($hit['expira'] ?? null) === $z($E + 3600) && ($hit['expedido'] ?? null) === $z($E) && ($hit['endpoint'] ?? null) === $tok['endpoint'] && ($hit['semilla_fecha'] ?? null) === 'F1', $hit);
    $cache->obtener('k1', $E + 20);
    $fila = $pdo->query('SELECT usos, ultimo_uso FROM dgii_token_cache')->fetch();
    wa_chk('cuenta los usos y el ultimo uso', (int) $fila['usos'] === 2 && (int) $fila['ultimo_uso'] === $E + 20, $fila);
    wa_chk('una clave que no esta devuelve null', $cache->obtener('otra', $E) === null);
    wa_chk('con 120 s por delante todavia se entrega; con 119 ya no', $cache->obtener('k1', $vence - 120) !== null && $cache->obtener('k1', $vence - 119) === null);
    wa_chk('vencido, no se entrega', $cache->obtener('k1', $vence + 5) === null);

    $cache->guardar('k2', $tok, $E, $E + 239);
    $cache->guardar('k2', $tok, $E, $E + 240, null);
    $cache->guardar('k3', ['token' => '   ', 'ambiente' => 'ecf'], $E, $E + 1800);
    $cache->guardar('k4', ['ambiente' => 'ecf'], $E, $E + 1800);
    wa_chk('no guarda lo que vence en menos de 4 min, ni un token vacio o ausente (solo existe k2 por el de 240 s)',
        $filas($pdo) === 2 && $pdo->query("SELECT COUNT(*) FROM dgii_token_cache WHERE cache_key IN ('k3','k4')")->fetchColumn() == 0, $filas($pdo));
    $pdo->exec("DELETE FROM dgii_token_cache WHERE cache_key = 'k2'");

    $cache->guardar('k1', ['token' => 'TOKEN-SECRETO-B2', 'ambiente' => 'ecf'] + $tok, $E + 100, $E + 1900);
    $fila = $pdo->query("SELECT token_hash, usos FROM dgii_token_cache WHERE cache_key = 'k1'")->fetch();
    wa_chk('guardar otra vez la misma clave REEMPLAZA (una fila, token nuevo, usos en 0)', $filas($pdo) === 1 && $fila['token_hash'] === hash('sha256', 'TOKEN-SECRETO-B2') && (int) $fila['usos'] === 0, $fila);
    wa_chk('y obtener ya da el token nuevo', ($cache->obtener('k1', $E + 200)['token'] ?? null) === 'TOKEN-SECRETO-B2');

    wa_chk('olvidar por el token: true si estaba, false si no', $cache->olvidar('TOKEN-SECRETO-B2') === true && $cache->olvidar('TOKEN-SECRETO-B2') === false && $cache->olvidar('nunca-estuvo') === false);
    wa_chk('y despues obtener no lo encuentra', $cache->obtener('k1', $E + 300) === null && $filas($pdo) === 0);

    $pdo->exec("INSERT INTO dgii_token_cache (cache_key, token_cifrado, token_hash, ambiente, emitido_en, vence_en) VALUES ('viejo', 'x', 'x', 'ecf', 1, " . ($E - 2 * 86400) . ")");
    $pdo->exec("INSERT INTO dgii_token_cache (cache_key, token_cifrado, token_hash, ambiente, emitido_en, vence_en) VALUES ('reciente', 'x', 'x', 'ecf', 1, " . ($E - 3600) . ")");
    $cache->guardar('k5', $tok, $E, $vence);
    $claves = $pdo->query('SELECT cache_key FROM dgii_token_cache ORDER BY cache_key')->fetchAll(PDO::FETCH_COLUMN);
    wa_chk('al guardar se borran las filas vencidas hace mas de un dia y solo esas', $claves === ['k5', 'reciente'], $claves);

    // --- fallos del cache: nunca rompen, se apaga y avisa una sola vez ---
    $cache->guardar('k6', $tok, $E, $vence);
    putenv('MASTER_ENCRYPTION_KEY=' . str_repeat('cd', 32));
    $hit = $cache->obtener('k6', $E + 10);
    putenv('MASTER_ENCRYPTION_KEY=' . AG_LLAVE);
    wa_chk('con otra llave no se puede descifrar: null y la fila danada se borra', $hit === null && $pdo->query("SELECT COUNT(*) FROM dgii_token_cache WHERE cache_key = 'k6'")->fetchColumn() == 0 && !DgiiTokenCache::apagada());

    $cache->guardar('k7', $tok, $E, $vence);
    $antes = $filas($pdo);
    $envAntes = $_ENV['MASTER_ENCRYPTION_KEY'] ?? null;
    unset($_ENV['MASTER_ENCRYPTION_KEY']);
    putenv('MASTER_ENCRYPTION_KEY');
    $logLlave = tempnam(sys_get_temp_dir(), 'dtc');
    $logAntes = ini_set('error_log', $logLlave);
    $hit = $cache->obtener('k7', $E + 10);
    $cache->guardar('k8', $tok, $E, $vence);
    ini_set('error_log', (string) $logAntes);
    putenv('MASTER_ENCRYPTION_KEY=' . AG_LLAVE);
    if ($envAntes !== null) {
        $_ENV['MASTER_ENCRYPTION_KEY'] = $envAntes;
    }
    $lineas = array_values(array_filter(explode("\n", (string) file_get_contents($logLlave))));
    @unlink($logLlave);
    wa_chk('sin MASTER_ENCRYPTION_KEY: null, el cache se apaga, NO se borra ninguna fila y no guarda nada en claro',
        $hit === null && DgiiTokenCache::apagada() && $filas($pdo) === $antes, [$hit, DgiiTokenCache::apagada(), $filas($pdo), $antes]);
    wa_chk('y avisa UNA sola vez en el error_log', count($lineas) === 1 && str_contains($lineas[0], '[DgiiTokenCache]') && str_contains($lineas[0], 'MASTER_ENCRYPTION_KEY'), $lineas);
    DgiiTokenCache::reiniciar();
    wa_chk('al reiniciar el proceso vuelve a funcionar', ($cache->obtener('k7', $E + 10)['token'] ?? null) === 'TOKEN-SECRETO-B1');

    $sinTabla = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    DgiiTokenCache::reiniciar();
    $c2 = new DgiiTokenCache($sinTabla);
    $logTabla = tempnam(sys_get_temp_dir(), 'dtc');
    $logAntes = ini_set('error_log', $logTabla);
    $e = null;
    try {
        $r1 = $c2->obtener('x', $E);
        $c2->guardar('x', $tok, $E, $vence);
        $r2 = $c2->olvidar('abc');
    } catch (Throwable $e) {
    }
    ini_set('error_log', (string) $logAntes);
    $lineas = array_values(array_filter(explode("\n", (string) file_get_contents($logTabla))));
    @unlink($logTabla);
    wa_chk('sin la tabla (la 024 sin correr): no lanza, devuelve "no hay" y se apaga', $e === null && $r1 === null && $r2 === false && DgiiTokenCache::apagada(), [$e?->getMessage(), $r1, $r2]);
    wa_chk('y avisa una sola vez, nombrando la clase del error', count($lineas) === 1 && str_contains($lineas[0], '[DgiiTokenCache]') && str_contains($lineas[0], 'PDOException'), $lineas);

    // -----------------------------------------------------------------------
    echo "C) DgiiAuthService con el cache: reuso, claves, sin_cache, margen y descarte por 401/403\n";
    [$pdo, $cache] = ag_cache_sqlite();
    [$a, $t1, $e] = ag_escenario([ag_semilla('C1'), ag_token('TOKEN-SECRETO-C1', 0.2, $z($E + 3600))], [], [], $cache, (float) $E);
    wa_chk('el primer pedido (sin token guardado) hace el login completo y lo guarda', $e === null && ($t1['token'] ?? null) === 'TOKEN-SECRETO-C1' && count($a->llamadas) === 2 && $filas($pdo) === 1, [$e?->getMessage(), $a->llamadas]);
    $fila = $pdo->query('SELECT vence_en, emitido_en FROM dgii_token_cache')->fetch();
    wa_chk('vence a los 30 min de entregado (el expira de la DGII esta a la hora)', (int) $fila['vence_en'] === $E + 1800 && (int) $fila['emitido_en'] === $E, $fila);
    [$b, $t2, $e] = ag_escenario([], [], [], $cache, (float) ($E + 60));
    wa_chk('el segundo pedido NO toca la DGII: sin llamadas, sin firma, sin pausas, sin bitacora', $e === null && $b->llamadas === [] && $b->firmas === 0 && $b->pausas === [] && $b->eventos === [], [$e?->getMessage(), $b->llamadas]);
    wa_chk('y devuelve el mismo token, con la misma forma, marcado como guardado', ($t2['token'] ?? null) === 'TOKEN-SECRETO-C1' && ($t2['desde_cache'] ?? null) === true
        && ($t2['ambiente'] ?? null) === ($t1['ambiente'] ?? 'x') && ($t2['expira'] ?? null) === ($t1['expira'] ?? 'x') && ($t2['endpoint'] ?? null) === ($t1['endpoint'] ?? 'x') && ($t2['semilla_fecha'] ?? null) === 'C1', [$t1, $t2]);
    wa_chk('el reuso suma un uso', (int) $pdo->query('SELECT usos FROM dgii_token_cache')->fetchColumn() === 1);

    [$b, $t3, $e] = ag_escenario([ag_semilla('C2'), ag_token('TOKEN-SECRETO-C2', 0.2, $z($E + 3600))], ['certificate_content' => 'CERT-B'], [], $cache, (float) ($E + 120));
    wa_chk('otro certificado NO comparte token: login propio y fila aparte', ($t3['token'] ?? null) === 'TOKEN-SECRETO-C2' && count($b->llamadas) === 2 && $filas($pdo) === 2, [$t3, $filas($pdo)]);
    [$b, $t4, ] = ag_escenario([], [], [], $cache, (float) ($E + 130));
    wa_chk('y el certificado de antes sigue con el suyo', ($t4['token'] ?? null) === 'TOKEN-SECRETO-C1' && $b->llamadas === [], $t4);
    [$b, $t5, ] = ag_escenario([ag_semilla('C3'), ag_token('TOKEN-SECRETO-C3', 0.2, $z($E + 3600))], ['environment' => 'certecf'], [], $cache, (float) ($E + 140));
    wa_chk('otro ambiente NO comparte token', ($t5['token'] ?? null) === 'TOKEN-SECRETO-C3' && count($b->llamadas) === 2 && $filas($pdo) === 3, [$t5, $filas($pdo)]);
    [$b, $t6, ] = ag_escenario([ag_semilla('C4'), ag_token('TOKEN-SECRETO-C4', 0.2, $z($E + 3600))], ['base_url' => 'https://otro.invalid'], [], $cache, (float) ($E + 150));
    wa_chk('otra base_url NO comparte token', ($t6['token'] ?? null) === 'TOKEN-SECRETO-C4' && count($b->llamadas) === 2 && $filas($pdo) === 4, [$t6, $filas($pdo)]);

    [$b, $t7, ] = ag_escenario([ag_semilla('C5'), ag_token('TOKEN-SECRETO-C5', 0.2, $z($E + 3600))], ['sin_cache' => true], [], $cache, (float) ($E + 200));
    wa_chk("'sin_cache' hace un login real aunque haya token guardado", ($t7['token'] ?? null) === 'TOKEN-SECRETO-C5' && count($b->llamadas) === 2 && !isset($t7['desde_cache']), [$t7, $b->llamadas]);
    [$b, $t8, ] = ag_escenario([], [], [], $cache, (float) ($E + 210));
    wa_chk('y deja ese token como el guardado (reemplaza, no duplica)', ($t8['token'] ?? null) === 'TOKEN-SECRETO-C5' && $filas($pdo) === 4, [$t8, $filas($pdo)]);

    // margen y topes
    [$pdo, $cache] = ag_cache_sqlite();
    ag_escenario([ag_semilla('M1'), ag_token('TOKEN-SECRETO-M1', 0.2, $z($E + 3600))], [], [], $cache, (float) $E);
    [$b, $t, ] = ag_escenario([ag_semilla('M2'), ag_token('TOKEN-SECRETO-M2', 0.2, $z($E + 1700 + 3600))], [], [], $cache, (float) ($E + 1700));
    wa_chk('a 100 s de vencer (menos de 2 min) el guardado ya no se usa: login nuevo', ($t['token'] ?? null) === 'TOKEN-SECRETO-M2' && count($b->llamadas) === 2, [$t, $b->llamadas]);
    wa_chk('y el nuevo vence 30 min despues de ESE login', (int) $pdo->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn() === $E + 1700 + 1800, $pdo->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn());

    [$pdo, $cache] = ag_cache_sqlite();
    ag_escenario([ag_semilla('T1'), ag_token('TOKEN-SECRETO-T1', 0.2, $z($E + 3600))], [], ['DGII_TOKEN_TTL' => '600'], $cache, (float) $E);
    wa_chk('DGII_TOKEN_TTL=600 acorta el reuso a 10 min', (int) $pdo->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn() === $E + 600);
    [$pdo, $cache] = ag_cache_sqlite();
    ag_escenario([ag_semilla('T2'), ag_token('TOKEN-SECRETO-T2', 0.2, $z($E + 3600))], [], ['DGII_TOKEN_TTL' => '99999'], $cache, (float) $E);
    wa_chk('DGII_TOKEN_TTL=99999 se acota a 50 min', (int) $pdo->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn() === $E + 3000);
    [$pdo, $cache] = ag_cache_sqlite();
    ag_escenario([ag_semilla('T3'), ag_token('TOKEN-SECRETO-T3', 0.2, $z($E + 700))], [], [], $cache, (float) $E);
    wa_chk('un expira a 700 s manda sobre el tope: vence 5 min antes de el (a los 400 s)', (int) $pdo->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn() === $E + 400);
    [$pdo, $cache] = ag_cache_sqlite();
    [$b, $t, $e] = ag_escenario([ag_semilla('T4'), ag_token('TOKEN-SECRETO-T4', 0.2, $z($E + 500))], [], [], $cache, (float) $E);
    wa_chk('un token que vence en menos de 4 min utiles no se guarda, pero el login sale bien', $e === null && ($t['token'] ?? null) === 'TOKEN-SECRETO-T4' && $filas($pdo) === 0, [$e?->getMessage(), $filas($pdo)]);

    // el cache nunca rompe un login
    $sinTabla = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    DgiiTokenCache::reiniciar();
    $logC = tempnam(sys_get_temp_dir(), 'dtc');
    $logAntes = ini_set('error_log', $logC);
    [$b, $t, $e] = ag_escenario([ag_semilla('N1'), ag_token('TOKEN-SECRETO-N1')], [], [], new DgiiTokenCache($sinTabla), (float) $E);
    ini_set('error_log', (string) $logAntes);
    @unlink($logC);
    wa_chk('sin la tabla el login sale igual (dos llamadas, token, sin excepcion)', $e === null && ($t['token'] ?? null) === 'TOKEN-SECRETO-N1' && count($b->llamadas) === 2, [$e?->getMessage(), $b->llamadas]);

    $roto = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $roto->exec('CREATE TABLE dgii_token_cache (cache_key TEXT PRIMARY KEY)');
    DgiiTokenCache::reiniciar();
    $logC = tempnam(sys_get_temp_dir(), 'dtc');
    $logAntes = ini_set('error_log', $logC);
    [$b, $t, $e] = ag_escenario([ag_semilla('N2'), ag_token('TOKEN-SECRETO-N2')], [], [], new DgiiTokenCache($roto), (float) $E);
    ini_set('error_log', (string) $logAntes);
    @unlink($logC);
    wa_chk('con una tabla de otra forma el login sale igual', $e === null && ($t['token'] ?? null) === 'TOKEN-SECRETO-N2' && count($b->llamadas) === 2, [$e?->getMessage(), $b->llamadas]);
    DgiiTokenCache::reiniciar();

    [$pdo, $cache] = ag_cache_sqlite();
    [$b, $t, $e] = ag_escenario([ag_semilla('N3'), ag_token('TOKEN-SECRETO-N3')], ['certificate_content' => '', 'certificado_path' => '/no/existe/nada.p12'], [], $cache, (float) $E);
    wa_chk('sin certificado legible no hay clave: no se guarda nada y el login sigue su camino de siempre', $e === null && ($t['token'] ?? null) === 'TOKEN-SECRETO-N3' && $filas($pdo) === 0, [$e?->getMessage(), $filas($pdo)]);

    [$pdo, $cache] = ag_cache_sqlite();
    [$b, $t, $e] = ag_escenario([ag_reset(), ag_semilla('N4'), ag_token('TOKEN-SECRETO-N4')], [], [], $cache, (float) $E);
    [$b2, $t2, ] = ag_escenario([], [], [], $cache, (float) ($E + 30));
    wa_chk('un login que solo salio al reintentar tambien se guarda: el siguiente pedido no toca la DGII', ($t['token'] ?? null) === 'TOKEN-SECRETO-N4' && ($t2['token'] ?? null) === 'TOKEN-SECRETO-N4' && $b2->llamadas === [], [$t, $t2]);
    [$pdo, $cache] = ag_cache_sqlite();
    [$b, , $e] = ag_escenario([ag_semilla('N5'), ag_http(401, '', $cab401)], [], [], $cache, (float) $E);
    wa_chk('un login que falla no guarda nada', $e instanceof RuntimeException && $filas($pdo) === 0, $filas($pdo));

    // -----------------------------------------------------------------------
    echo "C2) Un 401/403 de la DGII con un token guardado lo descarta\n";
    $purga = static function (int $codigo, string $bearer, array $extra = [], string $cuerpo = '') use ($E, $cab401, $cab, $z): array {
        [$pdo, $cache] = ag_cache_sqlite();
        [$a, $token, ] = ag_escenario([ag_semilla('P1'), ag_token('TOKEN-SECRETO-P1', 0.2, $z($E + 3600))], [], [], $cache, (float) $E);
        $a->guion = [ag_http($codigo, $cuerpo, $codigo === 401 ? $cab401 : '')];
        $r = null;
        $err = null;
        try {
            $r = ag_con_env(AG_ENV_BASE, static fn () => $a->consultarEndpointAutenticado('POST', 'recepcion/api/FacturasElectronicas', $bearer, '<ECF/>', $extra + $cab));
        } catch (Throwable $err) {
        }

        return [$a, $pdo, $cache, $r, $err];
    };
    [$a, $pdo, $cache, , $err] = $purga(401, 'TOKEN-SECRETO-P1');
    wa_chk('401: la llamada falla como siempre (RuntimeException con el resumen de la DGII)', $err instanceof RuntimeException && str_starts_with($err->getMessage(), 'DGII authenticated request failed: HTTP 401'), $err?->getMessage());
    $ev = $a->evento('DGII_TOKEN_CACHE_RECHAZADO');
    wa_chk('y el token guardado se descarta y queda UNA fila DGII_TOKEN_CACHE_RECHAZADO (fallo, con el status)', $filas($pdo) === 0 && $ev !== null && $ev['success'] === false && ($ev['new_values']['status'] ?? null) === 401 && count($a->eventos) === 1, [$filas($pdo), $a->eventos]);
    wa_chk('la fila de bitacora no lleva el token', !str_contains((string) json_encode($a->eventos), 'TOKEN-SECRETO'), $a->eventos);
    [$b, $t, ] = ag_escenario([ag_semilla('P2'), ag_token('TOKEN-SECRETO-P2', 0.2, $z($E + 3600))], [], [], $cache, (float) ($E + 5));
    wa_chk('el siguiente pedido hace login y no repite el token rechazado', ($t['token'] ?? null) === 'TOKEN-SECRETO-P2' && count($b->llamadas) === 2, [$t, $b->llamadas]);

    [$a, $pdo, , , $err] = $purga(403, 'TOKEN-SECRETO-P1');
    wa_chk('403: tambien se descarta', $err instanceof RuntimeException && $filas($pdo) === 0 && ($a->evento('DGII_TOKEN_CACHE_RECHAZADO')['new_values']['status'] ?? null) === 403, [$err?->getMessage(), $filas($pdo)]);
    [$a, $pdo, , , $err] = $purga(401, 'Bearer TOKEN-SECRETO-P1');
    wa_chk("con el prefijo 'Bearer ' en el token tambien se encuentra", $filas($pdo) === 0 && $a->evento('DGII_TOKEN_CACHE_RECHAZADO') !== null, $filas($pdo));
    [$a, $pdo, , $r, $err] = $purga(401, 'TOKEN-SECRETO-P1', ['tolerate_http_errors' => true], '{"mensaje":"no autorizado"}');
    wa_chk('con tolerate_http_errors y un cuerpo JSON la llamada vuelve normal, pero el token se descarta igual', $err === null && ($r['status_code'] ?? null) === 401 && $filas($pdo) === 0, [$err?->getMessage(), $filas($pdo)]);
    [$a, $pdo, , , $err] = $purga(401, 'TOKEN-AJENO');
    wa_chk('un 401 con un token que NO estaba guardado no toca el guardado ni deja fila de bitacora', $filas($pdo) === 1 && $a->evento('DGII_TOKEN_CACHE_RECHAZADO') === null, [$filas($pdo), $a->eventos]);
    foreach ([200, 404, 500] as $codigo) {
        [$a, $pdo, , , $err] = $purga($codigo, 'TOKEN-SECRETO-P1', ['tolerate_http_errors' => true], '{"estado":"x"}');
        wa_chk("un {$codigo} NO descarta el token", $filas($pdo) === 1 && $a->evento('DGII_TOKEN_CACHE_RECHAZADO') === null, [$filas($pdo), $a->eventos]);
    }
    $sinCache = new AuthGuion();
    $sinCache->guion = [ag_http(401, '', $cab401)];
    $err = null;
    try {
        ag_con_env(AG_ENV_BASE, static fn () => $sinCache->consultarEndpointAutenticado('POST', 'recepcion/api/x', 'TOKEN-SECRETO-P1', '<ECF/>', $cab));
    } catch (Throwable $err) {
    }
    wa_chk('sin cache un 401 es el de siempre: sin bitacora extra', $err instanceof RuntimeException && $sinCache->eventos === [], $sinCache->eventos);

    // -----------------------------------------------------------------------
    echo "D) cacheDeTokens() segun el entorno (DGII_TOKEN_CACHE)\n";
    $real = new AuthCacheReal();
    $enCli = static fn (?string $v): ?DgiiTokenCache => ag_con_env(['DGII_TOKEN_CACHE' => $v], static fn () => $real->cache());
    wa_chk('sin definir: apagado en consola (los runners y herramientas hacen su login de siempre)', PHP_SAPI === 'cli' && $enCli(null) === null);
    wa_chk("'true', 'TRUE' y '1' lo encienden aun en consola", $enCli('true') instanceof DgiiTokenCache && $enCli('TRUE') instanceof DgiiTokenCache && $enCli('1') instanceof DgiiTokenCache);
    wa_chk("'false', '0', 'off' y 'no' lo apagan", $enCli('false') === null && $enCli('0') === null && $enCli('off') === null && $enCli('no') === null);

    // Una subida a medias no puede tumbar las emisiones: sin el archivo del cache (o con uno que no compila), sin cache.
    $falta = new AuthCacheReal();
    $falta->ruta = sys_get_temp_dir() . '/no-existe-DgiiTokenCache.php';
    $roto = new AuthCacheReal();
    $roto->ruta = tempnam(sys_get_temp_dir(), 'dtc') ?: '';
    file_put_contents($roto->ruta, "<?php\nesto no es php valido {{{;\n");
    $sinArchivo = ag_con_env(['DGII_TOKEN_CACHE' => 'true'], static fn () => $falta->cache());
    $conErrorDeSintaxis = ag_con_env(['DGII_TOKEN_CACHE' => 'true'], static fn () => $roto->cache());
    @unlink($roto->ruta);
    wa_chk('si falta DgiiTokenCache.php (subida a medias) no hay cache y no hay error fatal', $sinArchivo === null);
    wa_chk('si DgiiTokenCache.php no compila tampoco hay cache ni excepcion', $conErrorDeSintaxis === null);

    // DGII_TOKEN_TTL con basura o cero vuelve al tope de siempre en vez de apagar el reuso en silencio.
    foreach (['abc' => 'texto', '0' => 'cero', '-5' => 'negativo', ' ' => 'espacio'] as $valor => $nombre) {
        [$pdoT, $cacheT] = ag_cache_sqlite();
        ag_escenario([ag_semilla('V1'), ag_token('TOKEN-SECRETO-V1', 0.2, $z($E + 3600))], [], ['DGII_TOKEN_TTL' => (string) $valor], $cacheT, (float) $E);
        wa_chk("DGII_TOKEN_TTL con {$nombre} usa el tope de 30 min", (int) $pdoT->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn() === $E + 1800, $pdoT->query('SELECT vence_en FROM dgii_token_cache')->fetchColumn());
    }
}

// ---------------------------------------------------------------------------
echo "E) La tabla de pruebas coincide con la migracion 024 y todo esta registrado\n";
$raiz = dirname(__DIR__);
$mig = (string) file_get_contents($raiz . '/db/master_migrations/024_dgii_token_cache.sql');
$lib = (string) file_get_contents(__DIR__ . '/dgii_auth_test_lib.php');
$schema = (string) file_get_contents($raiz . '/db/master_schema.sql');
preg_match_all("/'\s*(\w+)\s+(?:CHAR|TEXT|VARCHAR|INT|TIMESTAMP)\b/", $mig, $m1);
preg_match('/CREATE TABLE dgii_token_cache \((.*?)\)\'\);/s', $lib, $bloqueLib);
preg_match_all('/(?:^|,)\s*(\w+)\s+(?:CHAR|TEXT|VARCHAR|INTEGER)\b/m', (string) ($bloqueLib[1] ?? ''), $m2);
sort($m1[1]);
sort($m2[1]);
wa_chk('las 11 columnas de la migracion son las de la tabla de pruebas', count($m1[1]) === 11 && $m1[1] === $m2[1], [$m1[1], $m2[1]]);
wa_chk('la migracion es idempotente y tiene la guardia de la master', str_contains($mig, 'CREATE TABLE IF NOT EXISTS') && str_contains($mig, 'ALTO_elige_la_base_master_en_el_panel') && str_contains($mig, 'columnas_ok = 11'));
wa_chk('la migracion no tiene FK a tenants ni guarda el token en claro (token_cifrado)', !str_contains($mig, 'FOREIGN KEY') && str_contains($mig, 'token_cifrado') && !preg_match('/\btoken\s+(?:TEXT|VARCHAR)/', $mig));
wa_chk('db/master_schema.sql crea la tabla con la clave primaria y los dos indices', str_contains($schema, 'CREATE TABLE IF NOT EXISTS dgii_token_cache')
    && str_contains($schema, 'PRIMARY KEY (cache_key)') && str_contains($schema, 'idx_dtc_token_hash') && str_contains($schema, 'idx_dtc_vence'));
wa_chk('tools/verificar_migraciones_master.sql tiene la fila 024', str_contains((string) file_get_contents($raiz . '/tools/verificar_migraciones_master.sql'), "SELECT '024', '024_dgii_token_cache.sql'"));
wa_chk('el README de migraciones y el esquema documentado la mencionan', str_contains((string) file_get_contents($raiz . '/db/migrations/README.md'), 'Master 024')
    && str_contains((string) file_get_contents($raiz . '/docs/database/schema.md'), 'dgii_token_cache'));
wa_chk('el .env.example documenta DGII_TOKEN_CACHE y DGII_TOKEN_TTL', str_contains((string) file_get_contents($raiz . '/.env.example'), 'DGII_TOKEN_CACHE') && str_contains((string) file_get_contents($raiz . '/.env.example'), 'DGII_TOKEN_TTL'));

wa_fin();
