<?php

require_once __DIR__ . '/GastoEnvioReglas.php';
require_once __DIR__ . '/GastoCondicion.php';

/**
 * GastoEnvioDiferido — envia a la DGII un gasto o compra que se guardo «Por emitir» (docs/specs/compras-gastos-pagina.md,
 * docs/modules/gastos.md). Las decisiones (quien puede enviarse, que hacer con un fallo, los textos) viven en
 * GastoEnvioReglas; esta clase solo ejecuta el SQL y llama al emisor, y por eso se prueba sobre SQLite en memoria
 * (tools/test_gastos_envio_diferido.php) con un emisor y un reloj de mentira.
 *
 * Un e-NCF gastado en la DGII no se deshace, asi que el orden importa:
 *   1. leer el gasto y sus lineas y preguntarle a GastoEnvioReglas si puede enviarse;
 *   2. leer el reloj UNA vez: de ahi salen el dia del envio (FechaEmision y gastos.fecha, el mismo aunque la DGII tarde
 *      hasta pasada la medianoche) y la marca del reclamo;
 *   3. RECLAMAR con un UPDATE atomico (PENDIENTE_EMISION → ERROR, con la marca en respuesta_dgii) y SIN transaccion abierta,
 *      para que cualquier otro proceso lo vea antes de que se llame a la DGII; quien no lo gana (0 filas) recibe 409 y la
 *      DGII no se llama dos veces. ERROR es a proposito el estado del envio en curso: si el proceso muere a medias, la fila
 *      queda marcada «no la reenvies a ciegas» y un humano la concilia;
 *   4. llamar al emisor;
 *   5. cerrar. Exito: en una transaccion se archiva el gasto RECHAZADO/NO_ENCONTRADO que tuviera ese mismo proveedor y
 *      numero (como persistGasto) y se escribe el resultado, SOLO si la fila sigue en ERROR con nuestra marca. Fallo que
 *      no llego a la DGII: vuelve a «Por emitir», solo si sigue con la marca. Fallo dudoso: queda en ERROR con el texto
 *      tecnico en respuesta_dgii. Nunca se da por enviado un gasto sin numero ni se pisa una fila que otro toco.
 */
final class GastoEnvioDiferido
{
    private Closure $emisor;
    private Closure $reloj;

    /**
     * @param callable(array,string):array $emisor recibe el gasto (con 'items') y el dia del envio 'Y-m-d'; devuelve lo de
     *        ECFEmissionService::emitir (e_ncf, track_id, estado, codigo_seguridad, fecha_emision_dgii, signed_xml, dgii_response)
     * @param callable():string $reloj 'Y-m-d H:i:s' en hora RD; se lee UNA vez por envio
     */
    public function __construct(private PDO $db, callable $emisor, callable $reloj)
    {
        $this->emisor = Closure::fromCallable($emisor);
        $this->reloj = Closure::fromCallable($reloj);
    }

    /**
     * Envia un gasto «Por emitir». El gasto devuelto es la fila leida antes del reclamo con lo que el cierre escribio, sin
     * releer: una caida de la base despues del commit no puede convertir un envio hecho en un error.
     *
     * @return array{ok:true,gasto:array}|array{ok:false,http:int,mensaje:string,detalle:?string,intento:bool}
     *         intento = el emisor llego a correr (la DGII pudo enterarse)
     * @throws LogicException si se llama dentro de una transaccion abierta
     */
    public function enviar(int $id, ?string $ambienteActivo, bool $envioHabilitado): array
    {
        // Dentro de una transaccion el reclamo no lo veria nadie hasta el commit y dos envios simultaneos gastarian dos e-NCF.
        if ($this->db->inTransaction()) {
            throw new LogicException('GastoEnvioDiferido::enviar no puede correr dentro de una transaccion abierta.');
        }

        try {
            $gasto = $this->leerGasto($id);
        } catch (PDOException $e) {
            return $this->fallaInterna($id, 'leer el gasto', $e);
        }
        $veredicto = GastoEnvioReglas::evaluarEnvio($gasto, $ambienteActivo, $envioHabilitado);
        if (($veredicto['ok'] ?? false) !== true) {
            return self::fallo((int) $veredicto['http'], (string) $veredicto['mensaje'], null, false);
        }

        $ahora = (string) ($this->reloj)();
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ahora) !== 1) {
            // Un dia mal escrito llegaria a la DGII y despues no cabria en gastos.fecha: el comprobante saldria sin guardarse.
            error_log('[ECF GASTO] envio diferido id=' . $id . ': hora del servidor ilegible (' . $ahora . ')');
            return self::fallo(500, 'No se pudo leer la hora del servidor, así que el comprobante no se envió. '
                . 'Inténtalo de nuevo y, si sigue pasando, avisa a soporte.', 'Hora del servidor ilegible: ' . $ahora, false);
        }
        $hoy = substr($ahora, 0, 10);
        $marca = GastoEnvioReglas::marcaEnvio($ahora);

        try {
            $reclamado = $this->reclamar($id, $marca);
        } catch (PDOException $e) {
            return $this->fallaInterna($id, 'reclamar el envio', $e);
        }
        if (!$reclamado) {
            return self::fallo(409, 'Este comprobante ya se está enviando o ya se envió. Actualiza la lista para ver cómo quedó.', null, false);
        }

        try {
            $ecf = ($this->emisor)($gasto, $hoy);
        } catch (Throwable $e) {
            return $this->cerrarConFallo($id, $marca, $e);
        }
        return $this->cerrarConExito($gasto, $ecf, $hoy, $marca);
    }

    /** El gasto con sus lineas (la misma forma que gastoModel::getGasto), o null si no existe. */
    private function leerGasto(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM gastos WHERE id = :id');
        $st->execute([':id' => $id]);
        $gasto = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($gasto)) {
            return null;
        }
        $lineas = $this->db->prepare('SELECT * FROM gasto_items WHERE gasto_id = :id ORDER BY id ASC');
        $lineas->execute([':id' => $id]);
        $gasto['items'] = $lineas->fetchAll(PDO::FETCH_ASSOC);
        return $gasto;
    }

    /** El reclamo atomico: true solo para quien cambio la fila de «Por emitir» a ERROR con su marca. */
    private function reclamar(int $id, string $marca): bool
    {
        $st = $this->db->prepare(
            'UPDATE gastos SET estado_dgii = :en_envio, respuesta_dgii = :marca
             WHERE id = :id AND estado_dgii = :pendiente AND ncf IS NULL'
        );
        $st->execute([
            ':en_envio' => GastoEnvioReglas::EN_ENVIO,
            ':marca' => $marca,
            ':id' => $id,
            ':pendiente' => GastoEnvioReglas::PENDIENTE,
        ]);
        return $st->rowCount() === 1;
    }

    /** El emisor lanzo: lo que no llego a la DGII vuelve a «Por emitir»; lo dudoso queda en ERROR con su detalle tecnico. */
    private function cerrarConFallo(int $id, string $marca, Throwable $e): array
    {
        $clase = GastoEnvioReglas::clasificarFallo($e);
        $tecnico = $e->getMessage();

        if ($clase['restaurar']) {
            error_log('[ECF GASTO] envio diferido id=' . $id . ' no llego a la DGII: ' . $tecnico);
            if ($this->restaurar($id, $marca)) {
                return self::fallo($clase['http'], $clase['mensaje'], $tecnico, true);
            }
            // La fila ya no es nuestra o no se pudo escribir: queda en ERROR, y la respuesta dice lo que de verdad pasa.
            error_log('[ECF GASTO] envio diferido id=' . $id . ': no se pudo devolver a «Por emitir»; la fila queda en ERROR');
            $dudoso = GastoEnvioReglas::clasificarFallo(new RuntimeException($tecnico));
            return self::fallo($dudoso['http'], $dudoso['mensaje'], $tecnico, true);
        }

        error_log('[ECF GASTO] envio diferido id=' . $id . ' fallo: ' . $tecnico);
        $this->guardarDetalleTecnico($id, $marca, $tecnico);
        return self::fallo($clase['http'], $clase['mensaje'], $tecnico, true);
    }

    /** true si la fila volvio a «Por emitir»; solo se toca si sigue en ERROR con nuestra marca. */
    private function restaurar(int $id, string $marca): bool
    {
        try {
            $st = $this->db->prepare(
                'UPDATE gastos SET estado_dgii = :pendiente, respuesta_dgii = NULL
                 WHERE id = :id AND estado_dgii = :en_envio AND respuesta_dgii = :marca'
            );
            $st->execute([
                ':pendiente' => GastoEnvioReglas::PENDIENTE,
                ':id' => $id,
                ':en_envio' => GastoEnvioReglas::EN_ENVIO,
                ':marca' => $marca,
            ]);
            return $st->rowCount() === 1;
        } catch (PDOException $e) {
            error_log('[ECF GASTO] envio diferido id=' . $id . ': restaurar fallo: ' . $e->getMessage());
            return false;
        }
    }

    /** El texto tecnico del fallo dudoso en respuesta_dgii (como createGasto), solo si la fila sigue con nuestra marca. */
    private function guardarDetalleTecnico(int $id, string $marca, string $tecnico): void
    {
        try {
            $this->db->prepare(
                'UPDATE gastos SET respuesta_dgii = :detalle
                 WHERE id = :id AND estado_dgii = :en_envio AND respuesta_dgii = :marca'
            )->execute([
                ':detalle' => (string) json_encode(['error' => $tecnico], JSON_INVALID_UTF8_SUBSTITUTE),
                ':id' => $id,
                ':en_envio' => GastoEnvioReglas::EN_ENVIO,
                ':marca' => $marca,
            ]);
        } catch (PDOException $e) {
            error_log('[ECF GASTO] envio diferido id=' . $id . ': no se pudo guardar el detalle del fallo: ' . $e->getMessage());
        }
    }

    /**
     * El emisor respondio: la DGII ya tiene el comprobante y el numero esta gastado. Si lo que sigue no se puede guardar, se
     * avisa con el numero a la vista y la fila queda en ERROR con la marca para conciliarla a mano.
     */
    private function cerrarConExito(array $gasto, mixed $ecf, string $hoy, string $marca): array
    {
        $id = (int) $gasto['id'];
        $ecf = is_array($ecf) ? $ecf : [];
        $ncf = trim((string) ($ecf['e_ncf'] ?? ''));
        $trackId = isset($ecf['track_id']) ? (string) $ecf['track_id'] : null;
        if ($ncf === '') {
            return $this->noGuardado($ncf, $trackId, 'El emisor respondio sin el numero del comprobante');
        }

        $estado = trim((string) ($ecf['estado'] ?? ''));
        $nuevos = [
            'ncf' => $ncf,
            'track_id' => $trackId,
            'estado_dgii' => $estado !== '' ? $estado : 'ENVIADO',
            'codigo_seguridad' => $ecf['codigo_seguridad'] ?? null,
            'fecha_emision_dgii' => $ecf['fecha_emision_dgii'] ?? null,
            'xml_firmado' => $ecf['signed_xml'] ?? null,
            'respuesta_dgii' => isset($ecf['dgii_response']) ? json_encode($ecf['dgii_response'], JSON_INVALID_UTF8_SUBSTITUTE) : null,
            'fecha' => $hoy,
        ];
        // A credito, el vencimiento es el que viajo en el e-CF (no antes del dia del envio). Contado no escribe la columna.
        $credito = (int) ($gasto['tipo_pago'] ?? GastoCondicion::CONTADO) === GastoCondicion::CREDITO;
        if ($credito) {
            $nuevos['fecha_limite_pago'] = GastoCondicion::vencimientoDeEnvio($gasto['fecha_limite_pago'] ?? null, $hoy);
        }

        try {
            $this->db->beginTransaction();

            $choque = $this->archivarReintentoAnterior($id, $ncf, $gasto['rnc_proveedor'] ?? null);
            if ($choque !== null) {
                $this->db->rollBack();
                return $this->noGuardado($ncf, $trackId, $choque);
            }

            $st = $this->db->prepare(
                'UPDATE gastos SET ncf = :ncf, track_id = :track_id, estado_dgii = :estado_dgii, codigo_seguridad = :codigo_seguridad,
                        fecha_emision_dgii = :fecha_emision_dgii, xml_firmado = :xml_firmado, respuesta_dgii = :respuesta_dgii, fecha = :fecha'
                . ($credito ? ', fecha_limite_pago = :fecha_limite_pago' : '') . '
                 WHERE id = :id AND estado_dgii = :en_envio AND respuesta_dgii = :marca'
            );
            $st->execute(($credito ? [':fecha_limite_pago' => $nuevos['fecha_limite_pago']] : []) + [
                ':ncf' => $nuevos['ncf'],
                ':track_id' => $nuevos['track_id'],
                ':estado_dgii' => $nuevos['estado_dgii'],
                ':codigo_seguridad' => $nuevos['codigo_seguridad'],
                ':fecha_emision_dgii' => $nuevos['fecha_emision_dgii'],
                ':xml_firmado' => $nuevos['xml_firmado'],
                ':respuesta_dgii' => $nuevos['respuesta_dgii'],
                ':fecha' => $nuevos['fecha'],
                ':id' => $id,
                ':en_envio' => GastoEnvioReglas::EN_ENVIO,
                ':marca' => $marca,
            ]);
            if ($st->rowCount() !== 1) {
                $this->db->rollBack();
                return $this->noGuardado($ncf, $trackId, 'La fila ya no estaba como la dejo el reclamo: alguien la modifico mientras se enviaba');
            }

            $this->db->commit();
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return $this->noGuardado($ncf, $trackId, 'No se pudo cerrar el envio: ' . $e->getMessage());
        }

        return ['ok' => true, 'gasto' => array_merge($gasto, $nuevos)];
    }

    /**
     * Si otro gasto del mismo proveedor ya tiene ese numero: uno RECHAZADO o NO_ENCONTRADO se archiva (queda sin numero y en
     * <estado>_ARCHIVADO, armado aqui y no con CONCAT) para conservar el historial sin chocar con la clave unica
     * proveedor+numero; cualquier otro estado es un gasto vivo y NO se pisa: devuelve el motivo para avisar.
     * Un gasto sin proveedor (NULL) no puede chocar: la clave unica no compara NULL.
     */
    private function archivarReintentoAnterior(int $id, string $ncf, ?string $rnc): ?string
    {
        if ($rnc === null) {
            return null;
        }
        $st = $this->db->prepare('SELECT id, estado_dgii FROM gastos WHERE ncf = :ncf AND rnc_proveedor = :rnc AND id <> :id');
        $st->execute([':ncf' => $ncf, ':rnc' => $rnc, ':id' => $id]);
        $previo = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($previo)) {
            return null;
        }
        $estado = (string) ($previo['estado_dgii'] ?? '');
        if (!in_array($estado, ['RECHAZADO', 'NO_ENCONTRADO'], true)) {
            return 'El numero ' . $ncf . ' ya lo tiene el gasto ' . $previo['id'] . ' de este proveedor, en estado ' . $estado;
        }
        $this->db->prepare('UPDATE gastos SET ncf = NULL, estado_dgii = :estado WHERE id = :id')
            ->execute([':estado' => $estado . '_ARCHIVADO', ':id' => (int) $previo['id']]);
        return null;
    }

    /** Emitido pero no guardado: el aviso para quien concilia (con el numero) y la respuesta que manda a soporte. */
    private function noGuardado(string $ncf, ?string $trackId, string $detalle): array
    {
        error_log(sprintf('[ECF GASTO] emitido pero NO guardado: ncf=%s track_id=%s detalle=%s', $ncf, (string) $trackId, $detalle));
        $mensaje = $ncf !== ''
            ? 'El comprobante ' . $ncf . ' se envió a la DGII, pero no se pudo guardar en el sistema. '
                . 'No lo envíes de nuevo: avisa a soporte con el número ' . $ncf . '.'
            : GastoEnvioReglas::clasificarFallo(new RuntimeException($detalle))['mensaje'];
        return self::fallo(502, $mensaje, $detalle, true);
    }

    /** La base fallo antes de llamar a la DGII: nada se envio, y el texto tecnico va al log y al detalle, no al usuario. */
    private function fallaInterna(int $id, string $paso, PDOException $e): array
    {
        error_log('[ECF GASTO] envio diferido id=' . $id . ': no se pudo ' . $paso . ': ' . $e->getMessage());
        return self::fallo(500, 'No se pudo preparar el envío del comprobante. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.',
            'No se pudo ' . $paso . ': ' . $e->getMessage(), false);
    }

    /** @return array{ok:false,http:int,mensaje:string,detalle:?string,intento:bool} */
    private static function fallo(int $http, string $mensaje, ?string $detalle, bool $intento): array
    {
        return ['ok' => false, 'http' => $http, 'mensaje' => $mensaje, 'detalle' => $detalle, 'intento' => $intento];
    }
}
