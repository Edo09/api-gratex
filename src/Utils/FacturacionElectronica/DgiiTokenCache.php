<?php

require_once __DIR__ . '/../../MasterDatabase.php';
require_once __DIR__ . '/../../TenantResolver.php';

/**
 * Token de la DGII reutilizado (master_migrations/024, tabla dgii_token_cache).
 *
 * Por que existe: cada login a ecf.dgii.gov.do/<ambiente>/autenticacion son dos llamadas, y el 2026-11-28 ese
 * servicio dejo caer ~2 de cada 3 conexiones durante horas (testecf y certecf, bien). Con un login por factura
 * una mala racha tumba todas. El token dura una hora (campo `expira`), asi que una llamada buena puede cubrir las
 * emisiones y consultas de media hora de toda la plataforma.
 *
 * Que guarda: una fila por (ambiente, base_url, huella del .p12) -> cache_key. Quien firma con otro certificado
 * no comparte token. El token va CIFRADO (TenantResolver::encrypt, AES-256-GCM con MASTER_ENCRYPTION_KEY, el
 * mismo cifrado de las credenciales de los tenants); en claro solo quedan su sha256 (para descartarlo cuando la
 * DGII lo rechaza) y los campos sin secretos (`expira`, `expedido`, ambiente, endpoint).
 *
 * Hasta cuando se reusa (calcularVence): lo MENOR entre TTL_DEFECTO (30 min, la mitad de lo que dice la DGII) y
 * 5 minutos antes del `expira` que trae el token. Nunca se entrega uno que venza en menos de 2 minutos. Las
 * fechas son segundos Unix (no DATETIME): no dependen de la zona de PHP ni de la de la sesion de MySQL.
 *
 * Garantias:
 *   - NUNCA rompe una emision: cualquier fallo (falta la tabla porque no se corrio la master 024, el master no
 *     contesta, no hay MASTER_ENCRYPTION_KEY, la fila no se puede descifrar) se trata como "no hay token
 *     guardado": se avisa UNA vez por proceso en el error_log y quien llama hace el login de siempre.
 *   - Un token que no se puede cifrar no se guarda en claro.
 */
class DgiiTokenCache
{
    /** Tope propio de reuso: 30 min. La DGII dice que el token dura una hora. */
    public const TTL_DEFECTO = 1800;
    public const TTL_MIN = 60;
    public const TTL_MAX = 3000;
    /** Se deja de reusar 5 min antes del `expira` de la DGII. */
    public const MARGEN_EXPIRA = 300;
    /** Nunca se entrega un token que venza en menos de 2 min: la emision que lo usa puede tardar. */
    public const MARGEN_USO = 120;

    private ?PDO $pdo;
    /** La tabla falta o el master no contesta: no se insiste mas en este proceso. */
    private static bool $apagada = false;
    private static bool $avisada = false;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    /** Para las pruebas: vuelve a empezar como un proceso nuevo. */
    public static function reiniciar(): void
    {
        self::$apagada = false;
        self::$avisada = false;
    }

    public static function apagada(): bool
    {
        return self::$apagada;
    }

    /**
     * Segundos Unix hasta los que se puede reusar un token entregado en $emitido: lo menor entre el tope propio
     * ($ttl, acotado a 60..3000 s) y 5 min antes del `expira` de la DGII. Si `expira` no trae zona horaria (o no
     * se entiende) se ignora: la hora local de la DGII y la UTC difieren 4 h y adivinar seria peor que no usarla.
     */
    public static function calcularVence(?string $expira, int $emitido, int $ttl = self::TTL_DEFECTO): int
    {
        $ttl = max(self::TTL_MIN, min(self::TTL_MAX, $ttl));
        $vence = $emitido + $ttl;
        $expiraTs = self::aSegundos($expira);
        if ($expiraTs !== null) {
            $vence = min($vence, $expiraTs - self::MARGEN_EXPIRA);
        }

        return $vence;
    }

    /** "2026-11-28T15:00:00Z" o con "-04:00" -> segundos Unix; null si no trae zona o no se entiende. */
    public static function aSegundos(?string $fecha): ?int
    {
        $fecha = trim((string) $fecha);
        if ($fecha === '' || preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $fecha) !== 1) {
            return null;
        }
        try {
            return (new DateTimeImmutable($fecha))->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * El token guardado para $clave y todavia usable, con la forma que devuelve DgiiAuthService::autenticar()
     * (token, ambiente, y lo que se guardo: expira, expedido, endpoint, semilla_fecha), o null. Cada uso suma
     * uno a `usos`: es un login que no se hizo.
     *
     * @return array<string, mixed>|null
     */
    public function obtener(string $clave, int $ahora): ?array
    {
        return $this->seguro(function (PDO $pdo) use ($clave, $ahora): ?array {
            $st = $pdo->prepare('SELECT token_cifrado, ambiente, meta, vence_en FROM dgii_token_cache WHERE cache_key = :k');
            $st->execute([':k' => $clave]);
            $fila = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($fila) || (int) $fila['vence_en'] - $ahora < self::MARGEN_USO) {
                return null;
            }
            // Sin llave no se puede descifrar NINGUNA fila: es de configuracion, no de la fila, asi que no se borra nada.
            self::exigirLlave();
            try {
                $token = TenantResolver::decrypt((string) base64_decode((string) $fila['token_cifrado'], true));
            } catch (Throwable $e) {
                // La llave cambio o la fila esta danada: no sirve y estorbaria en cada login. Se borra.
                $pdo->prepare('DELETE FROM dgii_token_cache WHERE cache_key = :k')->execute([':k' => $clave]);

                return null;
            }
            if (trim($token) === '') {
                return null;
            }
            try {
                $pdo->prepare('UPDATE dgii_token_cache SET usos = usos + 1, ultimo_uso = :ahora WHERE cache_key = :k')
                    ->execute([':ahora' => $ahora, ':k' => $clave]);
            } catch (Throwable $e) {
                // Solo es la cuenta de usos: el token sirve igual.
            }
            $meta = json_decode((string) ($fila['meta'] ?? ''), true);

            return (is_array($meta) ? $meta : []) + ['token' => $token, 'ambiente' => (string) $fila['ambiente']];
        });
    }

    /**
     * Guarda el token recien entregado por la DGII (cifrado). $vence sale de calcularVence(). Si vence en menos de
     * 4 minutos (o ya vencio) no se guarda: no vale la pena. Al guardar se borran las filas vencidas hace mas de un dia.
     *
     * @param array<string, mixed> $token lo que devolvio el login (token, expira, expedido, ambiente, endpoint, semilla_fecha)
     */
    public function guardar(string $clave, array $token, int $emitido, int $vence, ?int $tenantId = null): void
    {
        $plano = (string) ($token['token'] ?? '');
        if (trim($plano) === '' || $vence - $emitido < 2 * self::MARGEN_USO) {
            return;
        }
        $this->seguro(function (PDO $pdo) use ($clave, $token, $plano, $emitido, $vence, $tenantId): bool {
            $meta = array_intersect_key($token, array_flip(['ambiente', 'endpoint', 'expira', 'expedido', 'semilla_fecha']));
            $pdo->prepare(
                'REPLACE INTO dgii_token_cache (cache_key, token_cifrado, token_hash, ambiente, tenant_id, emitido_en, vence_en, meta, usos, ultimo_uso) '
                . 'VALUES (:k, :cif, :h, :amb, :t, :em, :ve, :meta, 0, NULL)'
            )->execute([
                ':k' => $clave,
                ':cif' => base64_encode(TenantResolver::encrypt($plano)),
                ':h' => hash('sha256', $plano),
                ':amb' => substr((string) ($token['ambiente'] ?? ''), 0, 20),
                ':t' => $tenantId,
                ':em' => $emitido,
                ':ve' => $vence,
                ':meta' => json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            $pdo->prepare('DELETE FROM dgii_token_cache WHERE vence_en < :limite')->execute([':limite' => $emitido - 86400]);

            return true;
        });
    }

    /** Descarta el token (la DGII lo rechazo con 401/403). true si estaba guardado. */
    public function olvidar(string $token): bool
    {
        return (bool) $this->seguro(function (PDO $pdo) use ($token): bool {
            $st = $pdo->prepare('DELETE FROM dgii_token_cache WHERE token_hash = :h');
            $st->execute([':h' => hash('sha256', $token)]);

            return $st->rowCount() > 0;
        });
    }

    /** MASTER_ENCRYPTION_KEY (64 hex), la misma que TenantResolver::key() pide; si falta, el cache se apaga en este proceso. */
    private static function exigirLlave(): void
    {
        $hex = getenv('MASTER_ENCRYPTION_KEY') ?: ($_ENV['MASTER_ENCRYPTION_KEY'] ?? '');
        if (strlen((string) $hex) !== 64) {
            throw new RuntimeException('MASTER_ENCRYPTION_KEY ausente o no es de 64 caracteres hex');
        }
    }

    /** Corre $fn con la conexion; cualquier fallo es "sin cache": se avisa una vez y no se insiste en este proceso. */
    private function seguro(callable $fn): mixed
    {
        if (self::$apagada) {
            return null;
        }
        try {
            $this->pdo ??= MasterDatabase::getInstance()->getConnection();

            return $fn($this->pdo);
        } catch (Throwable $e) {
            self::$apagada = true;
            if (!self::$avisada) {
                self::$avisada = true;
                error_log('[DgiiTokenCache] sin cache de tokens (cada login va a la DGII): ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
            }

            return null;
        }
    }
}
