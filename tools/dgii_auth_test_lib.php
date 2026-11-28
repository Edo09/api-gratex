<?php
/**
 * dgii_auth_test_lib.php — Lo que comparten test_dgii_auth_reintento.php y test_dgii_token_cache.php: un
 * DgiiAuthService con la red, el reloj, la pausa, la firma y la bitacora de mentira (AuthGuion), los pasos
 * del guion de la red y un cache de tokens sobre SQLite. Sin red, sin MySQL y sin esperar de verdad.
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/DgiiAuthService.php';
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/DgiiTokenCache.php';

/** La llave con la que TenantResolver cifra: 32 bytes en hex. Solo de prueba. */
const AG_LLAVE = 'abababababababababababababababababababababababababababababababab';
putenv('MASTER_ENCRYPTION_KEY=' . AG_LLAVE);

/** Sin ajustes propios del login: lo que corre en produccion si nadie toco el .env. */
const AG_ENV_BASE = [
    'DGII_AUTH_INTENTOS' => null, 'DGII_AUTH_TIMEOUT' => null, 'DGII_ECF_TIMEOUT' => '30',
    'DGII_TOKEN_TTL' => null, 'DGII_TOKEN_CACHE' => null,
];

/** DgiiAuthService con la red, el reloj, la pausa, la firma, el cache y la bitacora de mentira. */
final class AuthGuion extends DgiiAuthService
{
    /** @var list<Closure(AuthGuion, int): array> una entrada por llamada de red, en orden */
    public array $guion = [];
    /** @var list<array{0: string, 1: int}> [semilla|validarsemilla|otra, timeout] de cada llamada */
    public array $llamadas = [];
    /** @var list<array{0: string, 1: ?string}> [semilla|validarsemilla|otra, cuerpo enviado] */
    public array $cuerpos = [];
    /** @var list<int> milisegundos de cada pausa entre intentos */
    public array $pausas = [];
    /** @var list<array<string, mixed>> lo que se mando a la bitacora */
    public array $eventos = [];
    public int $firmas = 0;
    public bool $fallaLaFirma = false;
    /** Hora de mentira, en segundos Unix: la mueven las llamadas del guion y las pausas. */
    public float $t = 1000.0;
    public float $t0 = 1000.0;
    public ?DgiiTokenCache $cache = null;

    protected function request(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $paso = array_shift($this->guion);
        if ($paso === null) {
            throw new LogicException('el guion se acabo: ' . $method . ' ' . $url);
        }
        $cual = str_ends_with($url, '/semilla') ? 'semilla' : (str_ends_with($url, '/validarsemilla') ? 'validarsemilla' : 'otra');
        $this->llamadas[] = [$cual, $timeout];
        $this->cuerpos[] = [$cual, $body];

        return $paso($this, $timeout);
    }

    protected function reloj(): float
    {
        return $this->t;
    }

    protected function pausar(int $milisegundos): void
    {
        $this->pausas[] = $milisegundos;
        $this->t += $milisegundos / 1000;
    }

    protected function auditar(array $evento): void
    {
        $this->eventos[] = $evento;
    }

    protected function cacheDeTokens(): ?DgiiTokenCache
    {
        return $this->cache;
    }

    public function firmarSemilla(string $semillaXml, array $options = []): string
    {
        $this->firmas++;
        if ($this->fallaLaFirma) {
            throw new RuntimeException('Missing certificate password. Configure DGII_ECF_CERT_PASSWORD or send certificate_password.');
        }

        return '<firmada>' . $semillaXml . '</firmada>';
    }

    /** Segundos de mentira que pasaron desde el inicio de la corrida. */
    public function transcurrido(): float
    {
        return round($this->t - $this->t0, 3);
    }

    /** La fila (o null) de la accion de bitacora. */
    public function evento(string $accion): ?array
    {
        foreach ($this->eventos as $e) {
            if (($e['action'] ?? '') === $accion) {
                return $e;
            }
        }

        return null;
    }
}

// --- Pasos del guion --------------------------------------------------------------------------------
function ag_semilla(string $fecha, float $seg = 0.2): Closure
{
    return static function (AuthGuion $a) use ($fecha, $seg): array {
        $a->t += $seg;
        return ['status_code' => 200, 'headers' => '', 'body' => "<SemillaModel><valor>v-{$fecha}</valor><fecha>{$fecha}</fecha></SemillaModel>"];
    };
}

function ag_token(string $token = 'TOKEN-SECRETO-1', float $seg = 0.2, ?string $expira = '2026-11-28T11:00:00Z'): Closure
{
    return static function (AuthGuion $a) use ($token, $seg, $expira): array {
        $a->t += $seg;
        return ['status_code' => 200, 'headers' => '', 'body' => json_encode(['token' => $token, 'expira' => $expira, 'expedido' => '2026-11-28T10:00:00Z'])];
    };
}

function ag_reset(string $msg = 'HTTP request failed: OpenSSL SSL_read: Connection reset by peer, errno 104', float $seg = 0.2): Closure
{
    return static function (AuthGuion $a) use ($msg, $seg): array {
        $a->t += $seg;
        throw new DgiiTransportException($msg);
    };
}

/** La DGII no contesta: la llamada se rinde justo al cumplirse el timeout que se le dio. */
function ag_cuelga(): Closure
{
    return static function (AuthGuion $a, int $timeout): array {
        $a->t += $timeout;
        throw new DgiiTransportException('HTTP request failed: Operation timed out after ' . ($timeout * 1000) . ' milliseconds with 0 bytes received');
    };
}

function ag_http(int $codigo, string $cuerpo = '', string $cabeceras = ''): Closure
{
    return static function (AuthGuion $a) use ($codigo, $cuerpo, $cabeceras): array {
        $a->t += 0.2;
        return ['status_code' => $codigo, 'headers' => $cabeceras, 'body' => $cuerpo];
    };
}

/** Corre $fn con estas variables de entorno (null = sin definir) y las deja como estaban. */
function ag_con_env(array $vars, callable $fn): mixed
{
    $antes = [];
    foreach ($vars as $k => $_) {
        $antes[$k] = getenv($k);
    }
    foreach ($vars as $k => $v) {
        $v === null ? putenv($k) : putenv($k . '=' . $v);
    }
    try {
        return $fn();
    } finally {
        foreach ($antes as $k => $v) {
            $v === false ? putenv($k) : putenv($k . '=' . $v);
        }
    }
}

/**
 * Corre autenticar() con un guion y devuelve [AuthGuion, token|null, excepcion|null]. Por defecto sin cache de
 * tokens, certificado 'CERT-A', ambiente ecf y la DGII en dgii.invalid.
 */
function ag_escenario(array $guion, array $opciones = [], array $env = [], ?DgiiTokenCache $cache = null, ?float $t = null, ?callable $ajustar = null): array
{
    $a = new AuthGuion();
    $a->cache = $cache;
    if ($t !== null) {
        $a->t = $t;
    }
    if ($ajustar !== null) {
        $ajustar($a);
    }
    $a->t0 = $a->t;
    $a->guion = $guion;
    [$token, $e] = ag_con_env($env + AG_ENV_BASE, static function () use ($a, $opciones): array {
        try {
            return [$a->autenticar($opciones + ['environment' => 'ecf', 'base_url' => 'https://dgii.invalid', 'certificate_content' => 'CERT-A']), null];
        } catch (Throwable $e) {
            return [null, $e];
        }
    });

    return [$a, $token, $e];
}

/** Un cache de tokens sobre SQLite en memoria, con la tabla de la master 024 (sin lo propio de MySQL). */
function ag_cache_sqlite(): array
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE dgii_token_cache (
        cache_key TEXT PRIMARY KEY, token_cifrado TEXT NOT NULL, token_hash TEXT NOT NULL, ambiente TEXT NOT NULL,
        tenant_id INTEGER NULL, emitido_en INTEGER NOT NULL, vence_en INTEGER NOT NULL, meta TEXT NULL,
        usos INTEGER NOT NULL DEFAULT 0, ultimo_uso INTEGER NULL, actualizado TEXT NULL)');
    DgiiTokenCache::reiniciar();

    return [$pdo, new DgiiTokenCache($pdo)];
}
