<?php

require_once __DIR__ . '/../../MasterDatabase.php';

/**
 * Contador mensual de lecturas de facturas por foto, por empresa (master_migrations/026, tabla ia_lectura_uso).
 *
 * Por que existe: cada lectura la paga la plataforma (la llave de Anthropic es de ella, no de la empresa), asi que
 * cada empresa tiene un tope por mes (IA_LECTURAS_MES_MAX) y la funcion no abre sin contador. Una fila por
 * (empresa, mes 'YYYY-MM' en hora de RD): `usadas` son las lecturas consumidas, mas los tokens que gasto cada una.
 *
 * El protocolo de una lectura (lo lleva LecturaFacturaServicio):
 *   reservar()  -> RESERVADA: el cupo ya es de esta solicitud (APAGADA o SIN_CUPO: no se llama a Anthropic).
 *   confirmar() -> Anthropic contesto 200: la lectura queda consumida y se suman sus tokens.
 *   liberar()   -> ninguna llave de Anthropic contesto, o algo fallo antes de confirmar: se devuelve el cupo.
 * Reservar ANTES de llamar es lo que impide que un doble clic, dos pestanas o dos empresas a la vez gasten mas
 * lecturas que el tope: el UPDATE condicional (usadas < tope) es una sola sentencia atomica, no un leer-y-escribir.
 *
 * Mes: la reserva recuerda su mes. Si el mes cambia mientras Anthropic contesta (23:59:50 del ultimo dia),
 * confirmar() y liberar() cierran la fila donde se reservo y no la del mes nuevo.
 *
 * Garantias:
 *   - Nunca reserva de mas: con tope T, de N solicitudes (sea cual sea su orden) a lo sumo T salen RESERVADA.
 *     La primera del mes inserta la fila; si otra solicitud la inserto antes, se repite el UPDATE una vez.
 *   - Sin contador no se lee: cualquier fallo (falta la tabla porque no se corrio la master 026, el master no
 *     contesta, un periodo ilegible) es APAGADA. Es lo contrario a DgiiTokenCache, que ante un fallo sigue sin
 *     cache: aqui seguir sin contador seria gastar sin tope. liberar/confirmar nunca lanzan. Se avisa UNA vez por
 *     proceso en el error_log con el prefijo [IaLecturaUso] y no se insiste en ese proceso.
 *   - Una carrera entre un UPDATE sin filas y la lectura que le sigue (otra solicitud libero un cupo justo ahi)
 *     da SIN_CUPO aunque ya haya uno libre: se prefiere negar de mas a reservar de mas.
 *   - SQL portable (MySQL en produccion, SQLite en las pruebas): sin upserts ni RETURNING; cada marcador :nombre
 *     aparece una sola vez por sentencia.
 */
final class IaLecturaUso
{
    public const RESERVADA = 'reservada';
    public const SIN_CUPO = 'sin_cupo';
    public const APAGADA = 'apagada';

    private const ZONA = 'America/Santo_Domingo';

    private ?PDO $pdo;
    /** @var callable|null  callable():string 'YYYY-MM'; null = el mes de hoy en hora de RD */
    private $periodo;
    /** @var callable|null  callable():PDO; null = la conexion del master */
    private $fabrica;
    /** @var array<int, string> el mes en que cada empresa reservo por ultima vez, para cerrar la reserva ahi */
    private array $reservas = [];

    /** La tabla falta o el master no contesta: no se insiste mas en este proceso. */
    private static bool $apagada = false;
    private static bool $avisada = false;

    /**
     * @param PDO|null      $pdo      una conexion ya abierta (pruebas); si no, se pide a $fabrica o al master al primer uso
     * @param callable|null $periodo  callable():string 'YYYY-MM' en hora de RD (defecto: hoy en America/Santo_Domingo)
     * @param callable|null $fabrica  callable():PDO (defecto: MasterDatabase::getInstance()->getConnection())
     */
    public function __construct(?PDO $pdo = null, ?callable $periodo = null, ?callable $fabrica = null)
    {
        $this->pdo = $pdo;
        $this->periodo = $periodo;
        $this->fabrica = $fabrica;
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
     * 'YYYY-MM' de un instante en hora de Republica Dominicana (UTC-4 todo el ano). El mes cambia a las 00:00 de RD,
     * que son las 04:00 UTC: contar con la hora del servidor (EE. UU. central) o con UTC cambiaria el mes de la
     * cuenta unas horas antes o despues.
     */
    public static function mesDeRD(DateTimeInterface $instante): string
    {
        return DateTimeImmutable::createFromInterface($instante)->setTimezone(new DateTimeZone(self::ZONA))->format('Y-m');
    }

    /**
     * Toma un cupo del mes para $empresaId si hay menos de $limite lecturas usadas. $usadas es lo que lleva el mes
     * (con SIN_CUPO, lo que ya tenia; con APAGADA, 0). Un tope de 0 o negativo da SIN_CUPO sin tocar la base; una
     * empresa 0 o negativa da APAGADA (no hay a quien contarle).
     *
     * @return array{estado:string,usadas:int}
     */
    public function reservar(int $empresaId, int $limite): array
    {
        if ($empresaId <= 0) {
            return ['estado' => self::APAGADA, 'usadas' => 0];
        }
        if ($limite <= 0) {
            return ['estado' => self::SIN_CUPO, 'usadas' => 0];
        }
        $res = $this->seguro(function (PDO $pdo) use ($empresaId, $limite): array {
            $periodo = $this->periodoActual();
            if ($this->subir($pdo, $empresaId, $periodo, $limite)) {
                return $this->reservada($pdo, $empresaId, $periodo);
            }
            $actual = $this->leer($pdo, $empresaId, $periodo);
            if ($actual === null) {
                // La primera lectura del mes: se inserta la fila. Si otra solicitud la inserto antes (o el INSERT
                // fallo por otra causa), se repite el UPDATE una vez; sin fila despues de eso, el fallo era de verdad.
                try {
                    $st = $pdo->prepare('INSERT INTO ia_lectura_uso (tenant_id, periodo, usadas, tokens_entrada, tokens_salida) VALUES (:t, :p, 1, 0, 0)');
                    $st->bindValue(':t', $empresaId, PDO::PARAM_INT);
                    $st->bindValue(':p', $periodo, PDO::PARAM_STR);
                    $st->execute();

                    return $this->reservada($pdo, $empresaId, $periodo);
                } catch (Throwable $e) {
                    if ($this->subir($pdo, $empresaId, $periodo, $limite)) {
                        return $this->reservada($pdo, $empresaId, $periodo);
                    }
                    $actual = $this->leer($pdo, $empresaId, $periodo);
                    if ($actual === null) {
                        throw $e;
                    }
                }
            }

            return ['estado' => self::SIN_CUPO, 'usadas' => $actual];
        });

        return is_array($res) ? $res : ['estado' => self::APAGADA, 'usadas' => 0];
    }

    /** La lectura respondio (HTTP 200): suma sus tokens a la fila del mes en que se reservo. Los negativos cuentan 0. */
    public function confirmar(int $empresaId, int $entrada, int $salida): void
    {
        $entrada = max(0, $entrada);
        $salida = max(0, $salida);
        $this->seguro(function (PDO $pdo) use ($empresaId, $entrada, $salida): bool {
            $st = $pdo->prepare('UPDATE ia_lectura_uso SET tokens_entrada = tokens_entrada + :e, tokens_salida = tokens_salida + :s WHERE tenant_id = :t AND periodo = :p');
            $st->bindValue(':e', $entrada, PDO::PARAM_INT);
            $st->bindValue(':s', $salida, PDO::PARAM_INT);
            $st->bindValue(':t', $empresaId, PDO::PARAM_INT);
            $st->bindValue(':p', $this->periodoDe($empresaId), PDO::PARAM_STR);
            $st->execute();

            return true;
        });
    }

    /** Devuelve el cupo de una reserva que no se uso (de 1 en 1, nunca por debajo de 0; sin fila no hace nada). */
    public function liberar(int $empresaId): void
    {
        $this->seguro(function (PDO $pdo) use ($empresaId): bool {
            $st = $pdo->prepare('UPDATE ia_lectura_uso SET usadas = usadas - 1 WHERE tenant_id = :t AND periodo = :p AND usadas > 0');
            $st->bindValue(':t', $empresaId, PDO::PARAM_INT);
            $st->bindValue(':p', $this->periodoDe($empresaId), PDO::PARAM_STR);
            $st->execute();

            return true;
        });
    }

    /** Lecturas usadas este mes (0 si no hay fila); null = el contador esta apagado. */
    public function usadas(int $empresaId): ?int
    {
        $res = $this->seguro(fn (PDO $pdo): array => [$this->leer($pdo, $empresaId, $this->periodoActual()) ?? 0]);

        return is_array($res) ? $res[0] : null;
    }

    /** UPDATE condicional: suma 1 solo si quedan cupos. true si lo hizo. */
    private function subir(PDO $pdo, int $empresaId, string $periodo, int $limite): bool
    {
        $st = $pdo->prepare('UPDATE ia_lectura_uso SET usadas = usadas + 1 WHERE tenant_id = :t AND periodo = :p AND usadas < :l');
        $st->bindValue(':t', $empresaId, PDO::PARAM_INT);
        $st->bindValue(':p', $periodo, PDO::PARAM_STR);
        $st->bindValue(':l', $limite, PDO::PARAM_INT);
        $st->execute();

        return $st->rowCount() > 0;
    }

    private function leer(PDO $pdo, int $empresaId, string $periodo): ?int
    {
        $st = $pdo->prepare('SELECT usadas FROM ia_lectura_uso WHERE tenant_id = :t AND periodo = :p');
        $st->bindValue(':t', $empresaId, PDO::PARAM_INT);
        $st->bindValue(':p', $periodo, PDO::PARAM_STR);
        $st->execute();
        $v = $st->fetchColumn();

        return $v === false ? null : (int) $v;
    }

    /** Ya se reservo: se recuerda el mes y se lee cuantas lleva (si esa lectura falla, el cupo ya es nuestro: al menos 1). */
    private function reservada(PDO $pdo, int $empresaId, string $periodo): array
    {
        $this->reservas[$empresaId] = $periodo;
        try {
            $usadas = $this->leer($pdo, $empresaId, $periodo);
        } catch (Throwable $e) {
            $usadas = null;
        }

        return ['estado' => self::RESERVADA, 'usadas' => max(1, (int) $usadas)];
    }

    /** El mes en que $empresaId reservo por ultima vez; sin reserva, el mes de hoy. */
    private function periodoDe(int $empresaId): string
    {
        return $this->reservas[$empresaId] ?? $this->periodoActual();
    }

    /** 'YYYY-MM' en hora de RD (o lo que diga el reloj inyectado); un valor que no es un mes lanza y apaga el contador. */
    private function periodoActual(): string
    {
        $p = $this->periodo !== null ? ($this->periodo)() : self::mesDeRD(new DateTimeImmutable('now'));
        if (!is_string($p) || preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', $p) !== 1) {
            throw new UnexpectedValueException('el periodo no es un mes YYYY-MM');
        }

        return $p;
    }

    /** Corre $fn con la conexion; cualquier fallo es "contador apagado": se avisa una vez y no se insiste en este proceso. */
    private function seguro(callable $fn): mixed
    {
        if (self::$apagada) {
            return null;
        }
        try {
            $this->pdo ??= $this->fabrica !== null ? ($this->fabrica)() : MasterDatabase::getInstance()->getConnection();

            return $fn($this->pdo);
        } catch (Throwable $e) {
            self::$apagada = true;
            if (!self::$avisada) {
                self::$avisada = true;
                error_log('[IaLecturaUso] sin contador de lecturas (la lectura de facturas por foto queda apagada): ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
            }

            return null;
        }
    }
}
