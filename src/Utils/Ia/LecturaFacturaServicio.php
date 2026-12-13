<?php

require_once __DIR__ . '/AnthropicClient.php';
require_once __DIR__ . '/IaLecturaUso.php';
require_once __DIR__ . '/LecturaFactura.php';

/**
 * El flujo completo de una lectura de factura por foto (POST /api/gastos/leer-factura): de la subida a la respuesta.
 * El controlador solo le pasa $_FILES['archivo'] y la empresa; las reglas puras viven en LecturaFactura, el envio a
 * Claude en AnthropicClient y el tope mensual en IaLecturaUso. Spec: docs/specs/lectura-factura-foto.md.
 *
 * Orden de las puertas (cada una puede cortar, y ninguna llamada ni reserva ocurre antes de las anteriores):
 *   1. funcion activa para esta empresa (llaves, empresa, tope, piloto)      -> 503 / 403
 *   2. archivo: existe, no pasa el tope de bytes, tipo por CONTENIDO          -> 400 / 413 / 422
 *   3. reservar una lectura del mes (IaLecturaUso)                            -> 429 sin cupo, 503 sin contador
 *   4. llamar a Claude (AnthropicClient::crearMensaje)
 *   5. ninguna llave respondio: se devuelve el cupo                           -> 503
 *   6. Anthropic respondio 200: la lectura queda consumida y se suman sus tokens, DIGA LO QUE DIGA EL MODELO (el
 *      costo ya se pago); no comprobante -> 422, negativa / cortada / JSON ilegible -> 502
 *   7. interpretar y validar (LecturaFactura::interpretar) y responder con el cupo que queda.
 *
 * Garantias:
 *   - Una lectura reservada se confirma o se devuelve, nunca ambas: ante cualquier excepcion despues de reservar el
 *     cupo se devuelve y se responde 503 (ante la duda se favorece a la persona). Si el script muere sin cerrar
 *     (error fatal, tiempo agotado), cerrarPendiente() -- registrada con register_shutdown_function por el
 *     controlador -- la devuelve; es idempotente, asi que no importa cuantas veces se llame.
 *   - Una fila de bitacora (modulo gastos, accion LECTURA_FOTO) por cada lectura que llego a RESERVAR: tipo de archivo,
 *     bytes, modelo, tokens, llave usada, campos validos; si falla, solo el CODIGO del fallo. Las claves de esa fila no
 *     pueden contener ninguna subcadena que AuditLogger redacta ("token", "key"...): saldrian como ***REDACTED***.
 *     Una bitacora que falla no tumba una lectura ya pagada.
 *   - Privacidad: la foto vive en memoria de la peticion (se suelta en cuanto se manda); ni al disco, ni a la base, ni
 *     a la bitacora, ni al error_log. Del error_log solo salen la clase y el mensaje (recortado) de una excepcion,
 *     nunca el pedido, la respuesta, las llaves ni el texto que leyo el modelo.
 */
final class LecturaFacturaServicio
{
    private AnthropicClient $cliente;
    private IaLecturaUso $uso;
    private array $config;
    private int $topeBytes;
    private int $presupuestoSeg;
    /** @var callable(array):void */
    private $bitacora;
    /** @var callable(string):(string|false) */
    private $lector;
    /** @var callable():string */
    private $hoy;
    /** La empresa con una reserva que aun no se confirmo ni se devolvio (null = ninguna). */
    private ?int $pendiente = null;

    /**
     * @param array                          $config          lo de LecturaFactura::configuracion() (limite, empresas, modelo, esfuerzo, fallbacks)
     * @param callable(array):void           $bitacora        recibe una fila de AuditLogger::log (la arma el controlador con el usuario)
     * @param callable(string):(string|false) $lector         bytes del archivo subido (defecto: is_uploaded_file + file_get_contents)
     * @param callable():string              $hoy             'Y-m-d' de hoy en hora de RD (defecto: America/Santo_Domingo)
     */
    public function __construct(
        AnthropicClient $cliente,
        IaLecturaUso $uso,
        array $config,
        int $topeBytes,
        int $presupuestoSeg,
        callable $bitacora,
        ?callable $lector = null,
        ?callable $hoy = null
    ) {
        $this->cliente = $cliente;
        $this->uso = $uso;
        $this->config = $config;
        $this->topeBytes = $topeBytes;
        $this->presupuestoSeg = $presupuestoSeg;
        $this->bitacora = $bitacora;
        $this->lector = $lector ?? static fn (string $ruta) => is_uploaded_file($ruta) ? @file_get_contents($ruta) : false;
        $this->hoy = $hoy ?? static fn (): string => self::hoyDeRD();
    }

    /**
     * 'Y-m-d' de un instante en hora de RD (America/Santo_Domingo, UTC-4 todo el ano); sin argumento, el de ahora. Publico
     * y puro para que la prueba lo fije con instantes concretos: la fecha de una factura se compara con "hoy" de RD, no con
     * la de UTC ni la del servidor, que cambian de dia unas horas antes o despues.
     */
    public static function hoyDeRD(?DateTimeInterface $ahora = null): string
    {
        return DateTimeImmutable::createFromInterface($ahora ?? new DateTimeImmutable('now'))
            ->setTimezone(new DateTimeZone('America/Santo_Domingo'))
            ->format('Y-m-d');
    }

    /**
     * Una lectura de punta a punta.
     *
     * @param ?array $subida   ['error'=>int,'size'=>int,'tmp_name'=>string] de $_FILES['archivo'], o null si no llego
     * @param ?array $empresa  ['id'=>int,'rnc'=>string] (TenantResolver::current()), o null
     * @return array{ok:bool,http:int,payload:mixed}  payload = los datos leidos (con 'uso') si ok, el texto del error si no
     */
    public function leer(?array $subida, ?array $empresa): array
    {
        try {
            return $this->procesar($subida, $empresa);
        } catch (Throwable $e) {
            // Red de seguridad: lo que falle antes de reservar (el lector, por ejemplo) o dentro del propio cierre.
            $this->liberarPendiente();
            error_log('[LecturaFacturaServicio] ' . self::resumen($e));

            return $this->fallo(503, LecturaFactura::MSG_NO_DISPONIBLE);
        }
    }

    /**
     * Para register_shutdown_function: devuelve la reserva que quedo sin confirmar ni devolver (el script murio en
     * medio de la lectura). Idempotente: una reserva ya cerrada no se toca.
     */
    public function cerrarPendiente(): void
    {
        if ($this->pendiente === null) {
            return;
        }
        $this->liberarPendiente();
        error_log('[LecturaFacturaServicio] se devolvio una lectura que quedo sin cerrar (el script termino antes de confirmarla)');
    }

    private function procesar(?array $subida, ?array $empresa): array
    {
        $empresaId = is_array($empresa) && isset($empresa['id']) ? (int) $empresa['id'] : null;
        $rnc = preg_replace('/\D+/', '', (string) (is_array($empresa) ? ($empresa['rnc'] ?? '') : '')) ?? '';

        $puerta = LecturaFactura::disponibilidad($this->config, $this->cliente->tieneClaves(), $empresaId);
        if (!$puerta['activa']) {
            return $this->fallo((int) $puerta['http'], (string) $puerta['motivo']);
        }
        $archivo = $this->leerArchivo($subida);
        if ($archivo['ok'] !== true) {
            return $archivo;
        }
        $bytes = $archivo['bytes'];
        $mime = $archivo['mime'];

        $limite = (int) $this->config['limite'];
        $reserva = $this->uso->reservar((int) $empresaId, $limite);
        if ($reserva['estado'] === IaLecturaUso::SIN_CUPO) {
            return $this->fallo(429, LecturaFactura::msgSinCupo($limite));
        }
        if ($reserva['estado'] !== IaLecturaUso::RESERVADA) {
            return $this->fallo(503, LecturaFactura::MSG_NO_DISPONIBLE);
        }
        $this->pendiente = (int) $empresaId;

        $inicio = microtime(true);
        $detalle = ['archivo' => ['tipo' => $mime, 'bytes' => strlen($bytes)], 'modelo' => (string) $this->config['modelo']];
        try {
            $pedido = LecturaFactura::construirPedido($mime, $bytes, $rnc, $this->config);
            unset($bytes);
            $respuesta = $this->cliente->crearMensaje($pedido, $this->presupuestoSeg, LecturaFactura::cabecerasExtra($this->config));
            unset($pedido);
            $detalle['segundos'] = round(microtime(true) - $inicio, 1);

            if ($respuesta['ok'] !== true) {
                $this->liberarPendiente();
                $this->anotar(false, $detalle + ['http' => (int) $respuesta['status']], (string) $respuesta['codigo']);

                return $this->fallo(503, LecturaFactura::MSG_NO_DISPONIBLE);
            }

            $tokens = LecturaFactura::tokensDe($respuesta['datos']);
            $this->uso->confirmar((int) $empresaId, $tokens['entrada'], $tokens['salida']);
            $this->pendiente = null;
            $detalle['uso_anthropic'] = ['entrada' => $tokens['entrada'], 'salida' => $tokens['salida']];
            $detalle['llave'] = (int) $respuesta['llave'];

            $lectura = LecturaFactura::interpretar($respuesta['datos'], $rnc, ($this->hoy)());
            if ($lectura['ok'] !== true) {
                $this->anotar(false, $detalle, (string) $lectura['codigo']);

                return $this->fallo((int) $lectura['http'], (string) $lectura['mensaje']);
            }

            $data = $lectura['data'];
            $data['uso'] = ['limite' => $limite, 'restantes' => max(0, $limite - (int) $reserva['usadas'])];
            $this->anotar(true, $detalle + ['campos_validos' => (int) $lectura['validos']], null);

            return ['ok' => true, 'http' => 200, 'payload' => $data];
        } catch (Throwable $e) {
            $this->liberarPendiente();
            error_log('[LecturaFacturaServicio] ' . self::resumen($e));
            $detalle['segundos'] = round(microtime(true) - $inicio, 1);
            $this->anotar(false, $detalle, 'ERROR_INTERNO');

            return $this->fallo(503, LecturaFactura::MSG_NO_DISPONIBLE);
        }
    }

    /**
     * El archivo subido, ya leido y con su tipo por CONTENIDO (nunca por la extension ni por lo que declara el navegador).
     *
     * @return array{ok:true,bytes:string,mime:string}|array{ok:false,http:int,payload:string}
     */
    private function leerArchivo(?array $subida): array
    {
        // PHP siempre entrega error y size como enteros y tmp_name como texto en una subida sencilla; otra forma (un campo
        // archivo[] llega con arreglos) no es lo que se espera y no se lee.
        if ($subida === null || !is_int($subida['error'] ?? null) || !is_int($subida['size'] ?? null) || !is_string($subida['tmp_name'] ?? null)) {
            return $this->fallo(400, LecturaFactura::MSG_SIN_ARCHIVO);
        }
        $error = $subida['error'];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $this->fallo(413, LecturaFactura::msgPesado($this->topeBytes));
        }
        if ($error === UPLOAD_ERR_NO_FILE || $error === UPLOAD_ERR_PARTIAL) {
            return $this->fallo(400, LecturaFactura::MSG_SIN_ARCHIVO);
        }
        if ($error !== UPLOAD_ERR_OK) {
            // No hay carpeta temporal, no se pudo escribir o una extension lo corto: es del servidor, no de la persona.
            error_log('[LecturaFacturaServicio] el servidor no pudo guardar el archivo subido (error de subida ' . $error . ')');

            return $this->fallo(503, LecturaFactura::MSG_NO_DISPONIBLE);
        }
        $tamano = $subida['size'];
        if ($tamano <= 0) {
            return $this->fallo(400, LecturaFactura::MSG_SIN_ARCHIVO);
        }
        if ($tamano > $this->topeBytes) {
            return $this->fallo(413, LecturaFactura::msgPesado($this->topeBytes));
        }
        $bytes = ($this->lector)($subida['tmp_name']);
        if (!is_string($bytes) || $bytes === '') {
            return $this->fallo(400, LecturaFactura::MSG_SIN_ARCHIVO);
        }
        if (strlen($bytes) > $this->topeBytes) {
            return $this->fallo(413, LecturaFactura::msgPesado($this->topeBytes));
        }
        $mime = LecturaFactura::tipoDeContenido($bytes);
        if ($mime === null) {
            return $this->fallo(422, LecturaFactura::MSG_TIPO);
        }

        return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime];
    }

    /** Devuelve el cupo de la reserva abierta, si la hay (una sola vez). */
    private function liberarPendiente(): void
    {
        if ($this->pendiente === null) {
            return;
        }
        $empresaId = $this->pendiente;
        $this->pendiente = null;
        $this->uso->liberar($empresaId);
    }

    /**
     * Una fila de bitacora. $detalle no puede llevar claves con las subcadenas que AuditLogger redacta ("token",
     * "key"...), y $codigo es solo el codigo del fallo (nunca texto del modelo ni de Anthropic).
     */
    private function anotar(bool $ok, array $detalle, ?string $codigo): void
    {
        try {
            ($this->bitacora)([
                'module' => 'gastos',
                'action' => 'LECTURA_FOTO',
                'success' => $ok,
                'error_message' => $codigo,
                'description' => 'Lectura de factura por foto',
                'new_values' => $detalle,
            ]);
        } catch (Throwable $e) {
            error_log('[LecturaFacturaServicio] no se pudo escribir la bitacora: ' . self::resumen($e));
        }
    }

    /** @return array{ok:false,http:int,payload:string} */
    private function fallo(int $http, string $texto): array
    {
        return ['ok' => false, 'http' => $http, 'payload' => $texto];
    }

    /** La clase y el mensaje de una excepcion en una linea y recortado: nunca el pedido ni la respuesta. */
    private static function resumen(Throwable $e): string
    {
        return get_class($e) . ': ' . substr((string) preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200);
    }
}
