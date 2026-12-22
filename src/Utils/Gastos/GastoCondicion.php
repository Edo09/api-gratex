<?php

require_once __DIR__ . '/../Cobros/CobroReglas.php';
require_once __DIR__ . '/../Cuentas/CuentaReglas.php';
require_once __DIR__ . '/../Cuentas/CuentaGuardas.php';
require_once __DIR__ . '/GastoEnvioReglas.php';

/**
 * GastoCondicion — la condicion de una compra a proveedor: contado (1) o credito (2) con vencimiento
 * (docs/modules/cuentas.md). Las compras a credito aparecen en Por pagar.
 *
 * Aplica a las compras (E31, E33, E41, E47), no a las notas de credito ni a los gastos menores. En una E41/E47 la
 * condicion viaja en el e-CF, asi que solo se cambia mientras la DGII no la haya aceptado. No hay mas edicion de
 * compras que esta.
 *
 * Lo que se paga al registrarlo (una compra de contado o un gasto menor) dice ademas como se pago
 * (gastos.metodo_pago, 047; pantalla Pagos). Esa forma no viaja en el e-CF.
 */
final class GastoCondicion
{
    public const CONTADO = 1;
    public const CREDITO = 2;
    private const TIPOS = ['E31', 'E33', 'E41', 'E47'];
    private const PROPIAS = ['E41', 'E47'];
    /** Estados de una E41/E47 en que la DGII no la tiene aceptada: la condicion se puede cambiar. */
    private const SIN_ACEPTAR = [GastoEnvioReglas::PENDIENTE, 'ERROR', 'RECHAZADO', 'NO_ENCONTRADO'];
    /** Como se paga lo que se paga al registrarlo. */
    public const METODOS_CONTADO = ['efectivo', 'transferencia', 'cheque', 'tarjeta'];

    public const MSG_TIPO_PAGO = 'Elige si la compra es a contado o a crédito.';
    public const MSG_VENCE_ANTES = 'El vencimiento no puede ser anterior a la fecha de la compra.';
    public const MSG_SOLO_COMPRAS = 'La condición de pago solo aplica a las compras a proveedores, no a notas de crédito ni a gastos menores.';
    public const MSG_YA_VIAJO = 'La condición ya viajó en el e-CF a la DGII y no se puede cambiar.';
    public const MSG_ENVIANDO = 'Este comprobante se está enviando a la DGII o el envío no se confirmó: no se puede cambiar su condición ahora.';
    public const MSG_NO_EXISTE = 'No encontramos ese comprobante.';

    /**
     * tipo_pago, fecha_limite_pago y metodo_pago del cuerpo. Sin tipo_pago: contado. A credito sin fecha: la del documento
     * + 30. El metodo solo cuenta a contado (y no en una E34, que no es un pago).
     *
     * @return array ['success', ['tipo_pago'=>1|2, 'fecha_limite_pago'=>?string, 'metodo_pago'=>?string]] | ['error', texto, 422]
     */
    public static function leer(object $b, string $tipoGasto, string $fechaDoc): array
    {
        $v = $b->tipo_pago ?? null;
        $tipo = match (true) {
            $v === null || $v === '' => self::CONTADO,
            $v === 1 || $v === '1' => self::CONTADO,
            $v === 2 || $v === '2' => self::CREDITO,
            default => null,
        };
        if ($tipo === null) {
            return ['error', self::MSG_TIPO_PAGO, 422];
        }
        if ($tipo === self::CONTADO) {
            $metodo = strtoupper($tipoGasto) === 'E34' ? null : ($b->metodo_pago ?? null);
            if ($metodo !== null && $metodo !== '' && !in_array($metodo, self::METODOS_CONTADO, true)) {
                return ['error', CuentaReglas::MSG_METODO, 422];
            }
            return ['success', ['tipo_pago' => self::CONTADO, 'fecha_limite_pago' => null, 'metodo_pago' => $metodo === '' ? null : $metodo]];
        }
        if (!in_array(strtoupper($tipoGasto), self::TIPOS, true)) {
            return ['error', self::MSG_SOLO_COMPRAS, 422];
        }
        $fecha = substr($fechaDoc, 0, 10);
        if (!CobroReglas::fechaValida($fecha)) {
            $fecha = date('Y-m-d');
        }
        $limite = $b->fecha_limite_pago ?? null;
        if ($limite === null || $limite === '') {
            $limite = CobroReglas::sumarDias($fecha, CuentaReglas::DIAS_VENCIMIENTO);
        } elseif (!CobroReglas::fechaValida($limite)) {
            return ['error', CuentaReglas::MSG_FECHA, 422];
        } elseif ($limite < $fecha) {
            return ['error', self::MSG_VENCE_ANTES, 422];
        }
        return ['success', ['tipo_pago' => self::CREDITO, 'fecha_limite_pago' => $limite, 'metodo_pago' => null]];
    }

    /**
     * Guarda como se pago, en un UPDATE aparte: a una base sin la 047 le falta la columna y el gasto se registra igual.
     * Cualquier otro fallo se relanza.
     */
    public static function guardarMetodo(PDO $db, int $gastoId, ?string $metodo): void
    {
        try {
            $db->prepare('UPDATE gastos SET metodo_pago = :m WHERE id = :id')->execute([':m' => $metodo, ':id' => $gastoId]);
        } catch (PDOException $e) {
            $sinColumna = str_contains($e->getMessage(), 'metodo_pago')
                && (str_contains($e->getMessage(), 'Unknown column') || str_contains($e->getMessage(), 'no such column'));
            if (!$sinColumna) {
                throw $e;
            }
            error_log('[gastos] metodo_pago: falta la migracion 047 (gasto ' . $gastoId . ')');
        }
    }

    /**
     * FechaLimitePago de una compra a credito que se envia a la DGII despues de registrarla: no puede quedar antes del
     * dia del envio (que es la FechaEmision).
     */
    public static function vencimientoDeEnvio(?string $guardado, string $hoy): string
    {
        $guardado = $guardado === null ? '' : substr($guardado, 0, 10);
        if (!CobroReglas::fechaValida($guardado)) {
            return CobroReglas::sumarDias($hoy, CuentaReglas::DIAS_VENCIMIENTO);
        }
        return $guardado < $hoy ? $hoy : $guardado;
    }

    /** ¿Se puede cambiar su condicion? Compra registrada a mano, o E41/E47 que la DGII no acepto. */
    public static function editable(array $gasto): bool
    {
        if (!self::esCompra($gasto)) {
            return false;
        }
        if ((int) ($gasto['es_auto_emision'] ?? 0) !== 1) {
            return true;
        }
        return in_array(strtoupper((string) $gasto['tipo_gasto']), self::PROPIAS, true)
            && in_array(strtoupper((string) ($gasto['estado_dgii'] ?? '')), self::SIN_ACEPTAR, true);
    }

    private static function esCompra(array $gasto): bool
    {
        return ($gasto['categoria'] ?? '') === 'facturas_proveedores' && in_array(strtoupper((string) ($gasto['tipo_gasto'] ?? '')), self::TIPOS, true);
    }

    public function __construct(private PDO $db)
    {
    }

    /**
     * Cambia la condicion de una compra ya registrada (POST /api/gastos/{id}/condicion). Con abonos en Por pagar no pasa a
     * contado.
     *
     * @return array ['success', fila de gastos] | ['error', texto, http]
     */
    public function cambiar(int $gastoId, object $b): array
    {
        try {
            $this->db->beginTransaction();
            $r = $this->cambiarBloqueada($gastoId, $b);
            $r[0] === 'success' ? $this->db->commit() : $this->db->rollBack();
            return $r;
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[gastos] condicion ' . $gastoId . ': ' . $e->getMessage());
            return ['error', 'No se pudo guardar la condición. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.', 500];
        }
    }

    private function cambiarBloqueada(int $gastoId, object $b): array
    {
        $gasto = $this->fila($gastoId, true);
        if ($gasto === null) {
            return ['error', self::MSG_NO_EXISTE, 404];
        }
        if (!self::esCompra($gasto)) {
            return ['error', self::MSG_SOLO_COMPRAS, 422];
        }
        if ((string) $gasto['estado_dgii'] === GastoEnvioReglas::EN_ENVIO && str_contains((string) ($gasto['respuesta_dgii'] ?? ''), 'envio_en_curso')) {
            return ['error', self::MSG_ENVIANDO, 409];
        }
        if (!self::editable($gasto)) {
            return ['error', self::MSG_YA_VIAJO, 422];
        }
        $nueva = self::leer($b, (string) $gasto['tipo_gasto'], (string) $gasto['fecha']);
        if ($nueva[0] !== 'success') {
            return $nueva;
        }
        $total = CobroReglas::centavosDb($gasto['total']);
        $antes = ['tipo_pago' => (int) $gasto['tipo_pago'], 'monto_c' => $total, 'retencion_c' => 0, 'abono_doc_c' => 0];
        // Cambiar la condicion no cambia el monto: no hay total que pueda quedar debajo de lo abonado.
        $despues = ['tipo_pago' => $nueva[1]['tipo_pago'], 'monto_c' => PHP_INT_MAX] + $antes;
        $choque = CuentaGuardas::antesDeCambiar($this->db, 'gasto_id', $gastoId, static fn(): array => [$antes, $despues]);
        if ($choque !== null) {
            return ['error', $choque, 422];
        }
        $this->db->prepare('UPDATE gastos SET tipo_pago = :t, fecha_limite_pago = :f WHERE id = :id')
            ->execute([':t' => $nueva[1]['tipo_pago'], ':f' => $nueva[1]['fecha_limite_pago'], ':id' => $gastoId]);
        self::guardarMetodo($this->db, $gastoId, $nueva[1]['metodo_pago']);
        return ['success', $this->fila($gastoId) ?? []];
    }

    private function fila(int $gastoId, bool $bloquear = false): ?array
    {
        $st = $this->db->prepare('SELECT * FROM gastos WHERE id = :id'
            . ($bloquear && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $st->execute([':id' => $gastoId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
