<?php
require_once __DIR__ . '/../FacturacionElectronica/EcfUsuarioException.php';
require_once __DIR__ . '/../../RequestContext.php';

/**
 * La emision de comprobantes electronicos se niega por falta de pago. Es una EcfUsuarioException: la app la muestra como 502 con
 * getMensajeUsuario() (el texto de bloqueo configurado) y el texto tecnico (getMessage()) va a la bitacora. La bitacora del POS la
 * reconoce por su clase para sumar el texto del bloqueo (src/Pos/PosVenta.php).
 *
 * CODIGO viaja en el sobre del 502 de POST /api/facturas (respond() de facturaController): el texto lo escribe soporte y puede traer
 * cosas que el filtro de textos tecnicos de la pantalla de emision reescribiria (una direccion con https://, un comienzo en minuscula,
 * las palabras ID y XML); con este codigo la pantalla lo muestra tal cual (fiscalo, src/api/errores.ts: CODIGO_EMISION_BLOQUEADA).
 */
class EcfBloqueoPagoException extends EcfUsuarioException
{
    public const CODIGO = 'EMISION_BLOQUEADA_PAGO';
}

/**
 * El candado de pago de la emision e-CF (docs/modules/cobros.md, "Bloqueo de la emision"): lo llama ECFEmissionService::emitir una vez,
 * en la rama de la app, justo despues de resolver el ambiente y antes de decidir de donde sale el e-NCF. Todo el estado de pago sale del
 * cobro abierto de la empresa (cobroPoliticaModel::estadoDeEmpresa, con las reglas puras de CobroPolitica): aqui no se guarda nada.
 *
 * Falla ABIERTO: si no se puede saber (la master caida, la migracion 027 sin correr, un error del modelo, un archivo ausente) se deja
 * emitir y se escribe una linea en error_log. Bloquear a quien si pago es el fallo que mas se teme.
 */
final class CobroBloqueoEmision
{
    /** Solo para pruebas: una funcion que devuelve el cobroPoliticaModel (con su base y su reloj). null = el de verdad. */
    public static ?Closure $fabricaModelo = null;

    /**
     * ¿Se le niega a la empresa de la sesion emitir un comprobante nuevo en $ambiente? Solo en ecf (testecf y certecf nunca se
     * bloquean) y solo con empresa en la peticion; en cualquiera de los dos casos que no aplican ni se pide el modelo, asi que no se
     * toca la master. Nunca lanza.
     *
     * @return array{tecnico: string, usuario: string}|null null = que emita (no esta bloqueada, no aplica o no se pudo saber); si no,
     *   el texto tecnico (bitacora) y el que ve el usuario (el texto de bloqueo configurado, con sus marcadores resueltos)
     */
    public static function negacion(string $ambiente): ?array
    {
        try {
            self::cargar('CobroPolitica.php');
            if ($ambiente !== CobroPolitica::AMBIENTE_BLOQUEO) {
                return null;
            }
            $tenantId = RequestContext::tenantId();
            if ($tenantId === null) {
                return null;
            }
            self::cargar('../../Models/cobroPoliticaModel.php');
            $fabrica = self::$fabricaModelo;
            $modelo = $fabrica !== null ? $fabrica() : new cobroPoliticaModel();
            $datos = $modelo->estadoDeEmpresa($tenantId, $ambiente);
            if ($datos === null || ($datos['estado']['bloqueada'] ?? false) !== true) {
                return null;
            }
            $estado = $datos['estado'];
            $efectivo = $datos['efectivo'];
            return [
                'tecnico' => sprintf(
                    'Emisión bloqueada por falta de pago: cobro vencido desde %s, %d días de atraso, gracia %d',
                    (string) $estado['vence'],
                    (int) $estado['dias_atraso'],
                    (int) $efectivo['gracia']
                ),
                'usuario' => CobroPolitica::textoBloqueo($estado, $efectivo, $datos['general']),
            ];
        } catch (Throwable $e) {
            error_log('[cobros] candado de emision: ' . get_class($e) . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Pide un archivo hermano solo si esta: un require_once de un archivo ausente es un fatal que ningun catch atrapa, y el candado
     * puede subir al servidor antes que alguna de sus dependencias.
     */
    private static function cargar(string $relativa): void
    {
        $ruta = __DIR__ . '/' . $relativa;
        if (!is_file($ruta)) {
            throw new RuntimeException('falta ' . $relativa);
        }
        require_once $ruta;
    }
}
