<?php

require_once __DIR__ . '/../FacturacionElectronica/EcfUsuarioException.php';

/**
 * GastoEnvioReglas — las decisiones del envio diferido de un gasto o una compra a la DGII que no tocan la base de datos
 * (docs/specs/compras-gastos-pagina.md, docs/modules/gastos.md).
 *
 * Un comprobante que la empresa emite (E41/E43/E47) puede guardarse "Por emitir" (`emitir: false` en el alta) y enviarse
 * despues con POST /api/gastos/{id}/emitir. Un envio repetido gasta un e-NCF en la DGII y no se deshace, por eso todo lo
 * que es una DECISION va aqui y no en el modelo ni el controlador: asi tools/test_gastos_envio_reglas.php la prueba por CLI,
 * sin base ni red, y GastoEnvioDiferido solo ejecuta SQL y llama al emisor.
 *
 * ESTADOS: "Por emitir" es estado_dgii = PENDIENTE_EMISION (el mismo valor que ya deja el guard apagado, sin migracion). El
 * envio en curso o interrumpido se marca ERROR: un gasto en ERROR pudo llegar a la DGII, asi que no se reenvia a ciegas.
 *
 * TEXTOS: los que ve la persona van en espanol llano, sin nombres de campos, tablas ni variables de configuracion.
 */
final class GastoEnvioReglas
{
    /** Los comprobantes que la empresa emite; el resto (E31/E33/E34/B01) los emitio el proveedor y solo se registran. */
    public const TIPOS_EMITIBLES = ['E41', 'E43', 'E47'];
    /** estado_dgii de un comprobante guardado sin enviar ("Por emitir"). */
    public const PENDIENTE = 'PENDIENTE_EMISION';
    /** estado_dgii mientras dura un envio, y despues de uno dudoso: marca "no lo reenvies a ciegas". */
    public const EN_ENVIO = 'ERROR';

    /**
     * Lo que dice el cuerpo del alta sobre enviar o no. Ausente o null = enviar (lo que siempre hizo la API). Se entienden
     * true/false, 1/0 y los textos "true"/"false"/"1"/"0" sin importar espacios ni mayusculas; cualquier otra cosa
     * ("no", "", 2, 1.0, []) es null: el controlador responde 422 y jamas lo toma como "enviar de todos modos".
     */
    public static function leerEmitir(array $body): ?bool
    {
        if (!array_key_exists('emitir', $body) || $body['emitir'] === null) {
            return true;
        }
        $v = $body['emitir'];
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v === 1 ? true : ($v === 0 ? false : null);
        }
        if (is_string($v)) {
            $t = strtolower(trim($v));
            if ($t === 'true' || $t === '1') {
                return true;
            }
            if ($t === 'false' || $t === '0') {
                return false;
            }
        }
        return null;
    }

    /** El alta se guarda "Por emitir" solo si no se quiere enviar Y el comprobante es de los que la empresa emite. */
    public static function guardarSinEnviar(string $tipoGasto, bool $emitir): bool
    {
        return !$emitir && in_array(self::normalizarTipo($tipoGasto), self::TIPOS_EMITIBLES, true);
    }

    /**
     * ¿Se puede enviar ahora este gasto guardado? Las negativas van en este orden y la primera gana: no existe (404),
     * recibido, ya no esta "Por emitir" o ya tiene numero, otro ambiente, envio apagado en el servidor (409).
     *
     * @param array<string,mixed>|null $gasto la fila de gastos (tipo_gasto, estado_dgii, ncf, ambiente)
     * @return array{ok:true}|array{ok:false,http:int,mensaje:string}
     */
    public static function evaluarEnvio(?array $gasto, ?string $ambienteActivo, bool $envioHabilitado): array
    {
        if ($gasto === null || $gasto === []) {
            return self::negativa(404, 'No encontramos ese comprobante.');
        }

        $tipo = self::normalizarTipo((string) ($gasto['tipo_gasto'] ?? ''));
        if (!in_array($tipo, self::TIPOS_EMITIBLES, true)) {
            return self::negativa(409, 'Este comprobante lo emitió el proveedor: no se envía a la DGII.');
        }

        $estado = (string) ($gasto['estado_dgii'] ?? '');
        if ($estado === self::EN_ENVIO) {
            return self::negativa(409, 'El envío anterior de este comprobante no se pudo confirmar. No lo envíes de nuevo: avisa a soporte.');
        }
        if ($estado !== self::PENDIENTE) {
            return self::negativa(409, 'Este comprobante ya no está «Por emitir», así que no se envía otra vez.');
        }
        if (trim((string) ($gasto['ncf'] ?? '')) !== '') {
            return self::negativa(409, 'Este comprobante ya tiene un número asignado, así que no se envía otra vez.');
        }

        $delGasto = trim((string) ($gasto['ambiente'] ?? ''));
        $activo = trim((string) ($ambienteActivo ?? ''));
        if ($delGasto !== '' && $activo !== '' && strcasecmp($delGasto, $activo) !== 0) {
            return self::negativa(409, 'Este comprobante se guardó en otro ambiente de la DGII que el que está activo ahora; no se puede enviar desde aquí.');
        }

        if (!$envioHabilitado) {
            return self::negativa(409, 'El envío de comprobantes a la DGII está apagado en este servidor. El comprobante sigue «Por emitir».');
        }

        return ['ok' => true];
    }

    /**
     * JSON que se guarda en respuesta_dgii mientras dura el reclamo del envio. El cierre del envio solo actualiza la fila si
     * respuesta_dgii sigue igual a esta marca, asi que es la misma cadena exacta en las dos puntas ($ahora la fija quien llama).
     */
    public static function marcaEnvio(string $ahora): string
    {
        return (string) json_encode([
            'envio_en_curso' => $ahora,
            'nota' => 'Envío a la DGII en curso. Si el comprobante sigue en este estado, no lo envíes de nuevo: avisa a soporte.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Que hacer con un envio que fallo. Lo que ya sabemos que no llego a la DGII (EcfUsuarioException: rango agotado,
     * emisor sin configurar...) se responde 422 con su texto llano y el comprobante vuelve a "Por emitir". Cualquier otra
     * cosa (red, DGII, servidor, base) pudo llegar a la DGII: 502, queda en ERROR y el texto manda a soporte sin filtrar
     * nada tecnico (el detalle va a la bitacora y al error_log).
     *
     * @return array{http:int,restaurar:bool,mensaje:string}
     */
    public static function clasificarFallo(Throwable $e): array
    {
        if ($e instanceof EcfUsuarioException) {
            $texto = trim($e->getMensajeUsuario());
            return [
                'http' => 422,
                'restaurar' => true,
                'mensaje' => $texto !== '' ? $texto : 'No se pudo enviar el comprobante. Revisa los datos e inténtalo de nuevo.',
            ];
        }
        return [
            'http' => 502,
            'restaurar' => false,
            'mensaje' => 'No pudimos confirmar si la DGII recibió el comprobante. No lo envíes de nuevo: avisa a soporte.',
        ];
    }

    /**
     * ¿Con este estado se cerro un envio que la DGII recibio sin rechazarlo? POST /api/gastos/{id}/emitir responde 200 cuando
     * el comprobante llego a la DGII y quedo guardado, y eso incluye que la DGII contestara «rechazado» o no diera un veredicto
     * (ERROR): el e-NCF ya esta gastado y la fila ya no se reenvia, pero el envio no «salio bien». Son los estados de
     * ECFEmissionService::mapEstado que no son rechazo ni fallo; cualquier otro valor se trata como no conforme (el lado que
     * avisa).
     */
    public static function envioConforme(?string $estado): bool
    {
        return in_array($estado, ['ACEPTADO', 'ACEPTADO_CONDICIONAL', 'EN_PROCESO', 'ENVIADO'], true);
    }

    /** El tipo como se compara siempre: sin espacios y en mayusculas. */
    private static function normalizarTipo(string $tipo): string
    {
        return strtoupper(trim($tipo));
    }

    /** @return array{ok:false,http:int,mensaje:string} */
    private static function negativa(int $http, string $mensaje): array
    {
        return ['ok' => false, 'http' => $http, 'mensaje' => $mensaje];
    }
}
