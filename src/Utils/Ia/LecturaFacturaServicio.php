<?php

require_once __DIR__ . '/IaLecturaUso.php';
require_once __DIR__ . '/LecturaFactura.php';
require_once __DIR__ . '/LecturaFacturaCadena.php';

/**
 * El flujo completo de una lectura de factura por foto (POST /api/gastos/leer-factura): de la subida a la respuesta.
 * El controlador solo le pasa $_FILES['archivo'] y la empresa; las reglas puras viven en LecturaFactura, el envio a los
 * proveedores de IA en LecturaFacturaCadena (que prueba uno tras otro los IaProveedor de IA_PROVEEDORES) y el tope mensual
 * en IaLecturaUso. Spec: docs/specs/lectura-factura-foto.md y, para la cadena, docs/specs/ia-varios-proveedores.md.
 *
 * El perfil (2026-12-14, docs/specs/lectura-factura-gastos.md): la misma ruta lee una factura de COMPRA (por defecto) o un
 * ticket de GASTO. Se decide PRIMERO, antes de cualquier puerta, del archivo y de la reserva: uno que no sea «compra» ni «gasto»
 * es un 400 que no gasta cupo ni llama a nadie. Los dos perfiles comparten cupo mensual, llaves y piloto; cambian las reglas de
 * lectura (LecturaFactura o LecturaGasto, segun lo que la cadena reciba), los textos de error ("Registra el gasto a mano") y que
 * la fila de bitacora de un gasto lleva perfil: gasto (las de compra quedan como siempre).
 *
 * Orden de las puertas (cada una puede cortar, y ninguna llamada ni reserva ocurre antes de las anteriores):
 *   0. perfil: «compra» o «gasto» (o ninguno = compra)                         -> 400
 *   1. funcion activa para esta empresa (algun proveedor con llaves, empresa, tope, piloto)   -> 503 / 403
 *   2. archivo: existe, no pasa el tope de bytes, tipo por CONTENIDO, y un PDF solo si algun proveedor lo lee -> 400 / 413 / 422
 *   3. reservar una lectura del mes (IaLecturaUso)                            -> 429 sin cupo, 503 sin contador
 *   4. leer con la cadena (LecturaFacturaCadena::leer): una sola reserva aunque se prueben varios proveedores
 *   5. ningun proveedor dio un 2xx: se devuelve el cupo                       -> 503
 *   6. algun proveedor dio un 2xx y ninguno una lectura que se pueda usar (negativa, cortada, JSON ilegible): la lectura
 *      queda consumida y se suman los tokens de ese 2xx (el costo ya se pago)  -> 502
 *   7. un proveedor dio una lectura legible: queda consumida y se suman sus tokens, DIGA LO QUE DIGA EL MODELO; no
 *      comprobante -> 422; si no, los datos validados y el cupo que queda -> 200.
 *
 * Garantias:
 *   - Una lectura reservada se confirma o se devuelve, nunca ambas: ante cualquier excepcion despues de reservar el
 *     cupo se devuelve y se responde 503 (ante la duda se favorece a la persona). Si el script muere sin cerrar
 *     (error fatal, tiempo agotado), cerrarPendiente() -- registrada con register_shutdown_function por el
 *     controlador -- la devuelve; es idempotente, asi que no importa cuantas veces se llame.
 *   - Una fila de bitacora (modulo gastos, accion LECTURA_FOTO) por cada lectura que llego a RESERVAR: tipo de archivo,
 *     bytes, proveedor y modelo (el que respondio o, si nadie, el ultimo que se intento), intento, llave usada, tokens (uso),
 *     los intentos que fallaron (proveedor, modelo, http, tipo y codigo: nunca un mensaje de error) y campos validos; si
 *     falla, el CODIGO del fallo y el http del ultimo intento. Las claves de esa fila no pueden contener ninguna subcadena
 *     que AuditLogger redacta ("token", "key"...): saldrian como ***REDACTED***. Una bitacora que falla no tumba una
 *     lectura ya pagada.
 *   - Privacidad: la foto vive en memoria de la peticion (se suelta en cuanto se manda); ni al disco, ni a la base, ni
 *     a la bitacora, ni al error_log. Del error_log solo salen la clase y el mensaje (recortado) de una excepcion,
 *     nunca el pedido, la respuesta, las llaves ni el texto que leyo el modelo.
 */
final class LecturaFacturaServicio
{
    private LecturaFacturaCadena $cadena;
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
    /** El perfil de la lectura en curso (lo fija leer() antes de nada): decide los textos de error, la cadena y la bitacora. */
    private string $perfil = LecturaFactura::PERFIL_COMPRA;

    /**
     * @param LecturaFacturaCadena           $cadena          los proveedores de IA, en orden (LecturaFacturaCadena::desdeEntorno() en produccion)
     * @param array                          $config          lo de LecturaFactura::configuracion() (limite, empresas, modelo, esfuerzo, fallbacks)
     * @param int                            $presupuestoSeg  segundos para TODOS los proveedores juntos
     * @param callable(array):void           $bitacora        recibe una fila de AuditLogger::log (la arma el controlador con el usuario)
     * @param callable(string):(string|false) $lector         bytes del archivo subido (defecto: is_uploaded_file + file_get_contents)
     * @param callable():string              $hoy             'Y-m-d' de hoy en hora de RD (defecto: America/Santo_Domingo)
     */
    public function __construct(
        LecturaFacturaCadena $cadena,
        IaLecturaUso $uso,
        array $config,
        int $topeBytes,
        int $presupuestoSeg,
        callable $bitacora,
        ?callable $lector = null,
        ?callable $hoy = null
    ) {
        $this->cadena = $cadena;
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
     * @param mixed  $perfil   lo que llego en el campo «perfil» (null = compra); LecturaFactura::perfilDe decide si vale
     * @return array{ok:bool,http:int,payload:mixed}  payload = los datos leidos (con 'uso') si ok, el texto del error si no
     */
    public function leer(?array $subida, ?array $empresa, mixed $perfil = null): array
    {
        // Antes que nada: ni una puerta, ni el archivo, ni el cupo (nada se gasta con un perfil que no se reconoce).
        $resuelto = LecturaFactura::perfilDe($perfil);
        if ($resuelto === null) {
            return $this->fallo(400, LecturaFactura::MSG_PERFIL);
        }
        $this->perfil = $resuelto;
        try {
            return $this->procesar($subida, $empresa);
        } catch (Throwable $e) {
            // Red de seguridad: lo que falle antes de reservar (el lector, por ejemplo) o dentro del propio cierre.
            $this->liberarPendiente();
            error_log('[LecturaFacturaServicio] ' . self::resumen($e));

            return $this->fallo(503, LecturaFactura::msgNoDisponible($this->perfil));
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

        $hayProveedores = $this->cadena->hayProveedores();
        if (!$hayProveedores) {
            // Una lista escrita a mano que no deja ningun proveedor: el log es donde se ve por que (la ruta contesta lo mismo en cualquier caso).
            $this->cadena->avisarSiApagada();
        }
        $puerta = LecturaFactura::disponibilidad($this->config, $hayProveedores, $empresaId, $this->perfil);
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
            return $this->fallo(429, LecturaFactura::msgSinCupo($limite, $this->perfil));
        }
        if ($reserva['estado'] !== IaLecturaUso::RESERVADA) {
            return $this->fallo(503, LecturaFactura::msgNoDisponible($this->perfil));
        }
        $this->pendiente = (int) $empresaId;

        $inicio = microtime(true);
        $detalle = ['archivo' => ['tipo' => $mime, 'bytes' => strlen($bytes)]];
        if ($this->perfil === LecturaFactura::PERFIL_GASTO) {
            // Solo las filas de gasto llevan el perfil: las de compra quedan exactamente como siempre (nadie que las lea cambia).
            $detalle['perfil'] = $this->perfil;
        }
        try {
            $resultado = $this->cadena->leer($mime, $bytes, $rnc, ($this->hoy)(), $this->presupuestoSeg, $this->perfil);
            unset($bytes, $archivo);
            $detalle += [
                'proveedor' => $resultado['proveedor'] ?? null,
                'modelo' => $resultado['modelo'] ?? null,
                'segundos' => round(microtime(true) - $inicio, 1),
            ];

            if ($resultado['ok'] !== true) {
                $detalle += ['fallidos' => $resultado['fallidos'] ?? [], 'http' => (int) ($resultado['status'] ?? 0)];
                $codigo = (string) ($resultado['codigo'] ?? 'ERROR_INTERNO');
                if ($resultado['contesto'] !== true) {
                    // Ningun proveedor dio un 2xx: no se gasto nada, el cupo vuelve.
                    $this->liberarPendiente();
                    $this->anotar(false, $detalle, $codigo);

                    return $this->fallo(503, LecturaFactura::msgNoDisponible($this->perfil));
                }
                // Algun proveedor dio un 2xx que no sirvio: el costo ya se pago, la lectura queda gastada.
                $this->uso->confirmar((int) $empresaId, (int) $resultado['entrada'], (int) $resultado['salida']);
                $this->pendiente = null;
                $detalle = self::conUso($detalle, $resultado);
                $this->anotar(false, $detalle, $codigo);

                return $this->fallo(502, LecturaFactura::MSG_NO_LEI);
            }

            $this->uso->confirmar((int) $empresaId, (int) $resultado['entrada'], (int) $resultado['salida']);
            $this->pendiente = null;
            $detalle += ['intento' => (int) $resultado['intento'], 'llave' => (int) $resultado['llave']];
            $detalle = self::conUso($detalle, $resultado) + ['fallidos' => $resultado['fallidos'] ?? []];

            $lectura = $resultado['lectura'];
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

            return $this->fallo(503, LecturaFactura::msgNoDisponible($this->perfil));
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

            return $this->fallo(503, LecturaFactura::msgNoDisponible($this->perfil));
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
        if ($mime === 'application/pdf' && !$this->cadena->algunoLeePdf()) {
            // Ningun proveedor con llaves lee PDF: se dice antes de reservar cupo ni gastar nada (y sin bitacora, como los otros rechazos de archivo).
            return $this->fallo(422, LecturaFactura::MSG_SOLO_FOTOS);
        }

        return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime];
    }

    /** $detalle con los tokens de la lectura (uso) tal como van a la bitacora. */
    private static function conUso(array $detalle, array $resultado): array
    {
        $detalle['uso'] = ['entrada' => (int) $resultado['entrada'], 'salida' => (int) $resultado['salida']];

        return $detalle;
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
     * "key"...), y $codigo es solo el codigo del fallo (nunca texto del modelo ni de un proveedor).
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
