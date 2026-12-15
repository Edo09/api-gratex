<?php
require_once __DIR__ . '/IaProveedor.php';
require_once __DIR__ . '/IaProveedores.php';
require_once __DIR__ . '/LecturaFactura.php';
require_once __DIR__ . '/LecturaGasto.php';

/**
 * LecturaFacturaCadena — La cadena de proveedores de IA de la lectura de facturas por foto: prueba los proveedores en el
 * orden de IA_PROVEEDORES hasta que uno da una lectura que se puede usar. Cada proveedor (IaProveedor) se ocupa de SUS llaves;
 * aqui se decide el orden, el tiempo de cada uno, el PDF y cuando se pasa al siguiente.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «La cadena: reglas», 2 a 7):
 *   - Se pasa al SIGUIENTE PROVEEDOR (nunca a otra llave del mismo) si ninguna de las llaves del proveedor dio un 2xx, o si dio
 *     un 2xx que no se puede usar: rechazo, cortado por el tope de tokens, sin texto, JSON ilegible.
 *   - NO se pasa si la respuesta se puede leer: «no es un comprobante», un RNC invalido o una confianza baja son el resultado
 *     de la lectura, no un fallo del proveedor; probar otro gastaria otra llamada y mandaria la factura a otro tercero.
 *   - Un PDF salta sin llamarlos a los proveedores que no lo leen; si no queda ninguno, SIN_PROVEEDORES.
 *   - Tiempo: del presupuesto total cada proveedor (menos el ultimo elegible) recibe a lo sumo FRACCION_POR_PROVEEDOR de lo que
 *     queda; el ultimo recibe todo; no se empieza uno con menos de MIN_INTENTO_SEG s (salvo el primero). Con un solo proveedor
 *     es el presupuesto entero, igual que antes de que hubiera cadena.
 *   - Los tokens son los de la respuesta que termino la cadena; si ninguna se pudo leer, los del ultimo 2xx (el costo de un 2xx
 *     descartado antes no suma: el tope cuenta lecturas, no dinero).
 *
 * Resultado de leer():
 *   ['ok' => true, 'lectura' => array (interpretarTexto del perfil, LecturaFactura o LecturaGasto: ok:true o ok:false NO_COMPROBANTE), 'proveedor' => string,
 *    'modelo' => string, 'llave' => int, 'intento' => int (ordinal entre los proveedores que se probaron, desde 1: siempre
 *    count(fallidos) + 1), 'entrada' => int, 'salida' => int, 'fallidos' => array]
 *   ['ok' => false, 'contesto' => bool (algun proveedor dio un 2xx inutilizable: el costo ya se pago), 'codigo' => string,
 *    'status' => int, 'proveedor' => ?string, 'modelo' => ?string (los del ultimo intento), 'entrada' => int, 'salida' => int,
 *    'fallidos' => array]
 *   'fallidos' son los intentos que no sirvieron: ['proveedor' => string, 'modelo' => string, 'http' => int, 'tipo' => ?string,
 *   'codigo' => string]; nunca mensajes de error ni textos del modelo.
 *
 * Privacidad: el log lleva proveedor, modelo, codigo, HTTP e intento; nunca el archivo, lo que dijo el modelo, el mensaje de un
 * error de un proveedor ni una llave. leer() no deja escapar la excepcion de un proveedor: es un intento fallido ERROR_INTERNO.
 *
 * La funcion apagada por la lista (2026-12-14, revision final): las puertas de la ruta y del branding cierran ANTES de leer(), que
 * es donde se anotan los omitidos; avisarSiApagada() deja esa huella cuando la lista se escribio a mano en IA_PROVEEDORES y no
 * queda ningun proveedor con llaves y modelo. Sin IA_PROVEEDORES (la funcion sin configurar) no escribe nada.
 *
 * El perfil (2026-12-14, docs/specs/lectura-factura-gastos.md): leer() lee con las reglas de la COMPRA (LecturaFactura, lo de siempre)
 * o del GASTO (LecturaGasto: un ticket sin NCF ni fecha). El perfil solo decide que reglas se usan (el pedido neutro y como se
 * interpreta el texto); el orden, los tiempos y cuando se pasa al siguiente proveedor son los mismos. Uno que no sea ninguno de los
 * dos es un error de quien llama (el servicio lo rechaza antes con LecturaFactura::perfilDe): lanza InvalidArgumentException antes
 * de anotar nada y de llamar a nadie.
 */
final class LecturaFacturaCadena
{
    /** Cada proveedor (menos el ultimo) recibe a lo sumo esta fraccion de lo que queda. Cifra de partida: se calibra con la herramienta de prueba. */
    public const FRACCION_POR_PROVEEDOR = 0.6;
    /** Con menos segundos que estos no se empieza un proveedor (salvo el primero). */
    public const MIN_INTENTO_SEG = 3;

    private const MAX_MENSAJE_LOG = 120;
    /** Largo maximo de un codigo y de un tipo de error en «fallidos» y en el log. */
    private const MAX_CODIGO = 40;
    private const MAX_TIPO = 64;

    /** @var list<IaProveedor> */
    private array $proveedores;
    /** @var list<array{nombre:string,motivo:string}> */
    private array $omitidos;
    /** @var callable */
    private $reloj;
    /** ¿La lista se escribio a mano (IA_PROVEEDORES con texto)? Solo entonces una cadena vacia es un error de configuracion y no «sin configurar». */
    private bool $explicita;

    /**
     * @param list<IaProveedor> $proveedores  en el orden de la cadena
     * @param list<array{nombre:string,motivo:string}> $omitidos  los que IaProveedores no dejo entrar y por que (se anotan al leer)
     * @param callable|null $reloj  function (): float, en segundos. Por defecto, microtime(true).
     * @param bool $explicita  si la lista se escribio a mano en IA_PROVEEDORES (para avisarSiApagada())
     */
    public function __construct(array $proveedores, array $omitidos = [], ?callable $reloj = null, bool $explicita = false)
    {
        $this->proveedores = array_values(array_filter($proveedores, static fn ($p): bool => $p instanceof IaProveedor));
        $this->omitidos = array_values(array_filter($omitidos, 'is_array'));
        $this->reloj = $reloj ?? static fn (): float => microtime(true);
        $this->explicita = $explicita;
    }

    /**
     * La cadena del entorno: IaProveedores::configuracion(IaProveedores::entornoActual(), LecturaFactura::configuracionDeEntorno())
     * y el adaptador de cada proveedor; los que esta version no sabe construir van a omitidos. Marca la cadena como escrita a mano
     * si IA_PROVEEDORES trae texto (para avisarSiApagada()). No escribe al log.
     *
     * @param callable|null $transporte  solo pruebas: function (string $clave, string $json, int $timeoutSeg, array $extra = []): array
     * @param callable|null $reloj       solo pruebas: function (): float
     */
    public static function desdeEntorno(?callable $transporte = null, ?callable $reloj = null): self
    {
        $configLectura = LecturaFactura::configuracionDeEntorno();
        $entorno = IaProveedores::entornoActual();
        $configuracion = IaProveedores::configuracion($entorno, $configLectura);
        $proveedores = [];
        $omitidos = $configuracion['omitidos'];
        foreach ($configuracion['proveedores'] as $spec) {
            $proveedor = IaProveedores::construir($spec, $configLectura, $transporte, $reloj);
            if ($proveedor === null) {
                $omitidos[] = ['nombre' => (string) $spec['nombre'], 'motivo' => 'Esta versión no trae el adaptador «' . $spec['adaptador'] . '».'];
                continue;
            }
            $proveedores[] = $proveedor;
        }
        return new self($proveedores, $omitidos, $reloj, LecturaFactura::valorEnv($entorno['IA_PROVEEDORES'] ?? '') !== '');
    }

    /** ¿Hay al menos un proveedor con llaves? Es la puerta de la funcion. */
    public function hayProveedores(): bool
    {
        foreach ($this->proveedores as $p) {
            if ($p->tieneLlaves()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Si la lista se escribio a mano (IA_PROVEEDORES) y no queda ningun proveedor con llaves y modelo, lo dice en el log (cada
     * omitido con su motivo y que la funcion esta apagada) y devuelve true. La puerta de la ruta (POST /api/gastos/leer-factura)
     * y la del branding (GET /api/branding: la bandera del boton) cierran antes de leer(); sin esto, un nombre mal escrito apaga
     * la funcion sin dejar una sola linea. Con la lista sin poner (la funcion sin configurar) no escribe nada: el branding de
     * todas las empresas lo llama en cada carga, y ahi apagada es lo normal. Con otro proveedor sano no hace falta: el omitido se
     * anota en cada lectura.
     */
    public function avisarSiApagada(): bool
    {
        if (!$this->explicita || $this->hayProveedores()) {
            return false;
        }
        $this->anotarOmitidos();
        error_log('[ia] la lectura de facturas por foto está apagada: IA_PROVEEDORES no deja ningún proveedor con llaves y modelo');
        return true;
    }

    /** ¿Hay al menos un proveedor con llaves que lea PDF? */
    public function algunoLeePdf(): bool
    {
        foreach ($this->proveedores as $p) {
            if ($p->tieneLlaves() && $p->leePdf()) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> los nombres de los proveedores de la cadena, en orden */
    public function nombres(): array
    {
        return array_map(static fn (IaProveedor $p): string => $p->nombre(), $this->proveedores);
    }

    /**
     * Lee la factura con el primer proveedor que de una lectura que se pueda usar.
     *
     * @param int    $presupuestoSeg  segundos para TODOS los proveedores juntos
     * @param string $perfil          LecturaFactura::PERFIL_COMPRA (por defecto) o LecturaFactura::PERFIL_GASTO
     * @return array  ver el encabezado de la clase
     * @throws InvalidArgumentException si el perfil no es uno de los dos (antes de llamar a nadie)
     */
    public function leer(string $mime, string $contenido, string $rncEmpresa, string $hoy, int $presupuestoSeg, string $perfil = LecturaFactura::PERFIL_COMPRA): array
    {
        // Las reglas del perfil se resuelven primero: un perfil desconocido no anota nada ni llama a nadie.
        $reglas = match ($perfil) {
            LecturaFactura::PERFIL_COMPRA => LecturaFactura::class,
            LecturaFactura::PERFIL_GASTO => LecturaGasto::class,
            default => throw new InvalidArgumentException('perfil de lectura desconocido'),
        };
        $this->anotarOmitidos();
        $pedido = $reglas::pedidoNeutro($mime, $contenido, $rncEmpresa);
        $esPdf = $mime === 'application/pdf';
        $elegibles = array_values(array_filter(
            $this->proveedores,
            static fn (IaProveedor $p): bool => $p->tieneLlaves() && (!$esPdf || $p->leePdf())
        ));
        $total = count($elegibles);
        if ($total === 0) {
            error_log(sprintf('[ia] ningún proveedor sirve para este archivo (%d en la cadena, PDF: %s)', count($this->proveedores), $esPdf ? 'sí' : 'no'));
            return self::sinLectura(false, 'SIN_PROVEEDORES', 0, null, null, 0, 0, []);
        }

        $totalSeg = max(1, $presupuestoSeg);
        $limite = ($this->reloj)() + $totalSeg;
        $fallidos = [];
        $inutil = null;    // el ultimo 2xx que no se pudo usar: ['codigo', 'entrada', 'salida']
        $ultimo = null;    // el ultimo proveedor que se intento: ['proveedor', 'modelo', 'status', 'codigo']
        $sinTiempo = false;

        foreach ($elegibles as $i => $proveedor) {
            // Nunca mas que el presupuesto entero: un reloj que retrocede (se corrigio la hora del servidor) no regala segundos.
            $restante = min($limite - ($this->reloj)(), $totalSeg);
            if ($i > 0 && $restante < self::MIN_INTENTO_SEG) {
                $sinTiempo = true;
                error_log(sprintf('[ia] sin tiempo: faltan %d de %d proveedores por probar', $total - $i, $total));
                break;
            }
            $segundos = $i === $total - 1
                ? max(1, (int) ceil($restante))
                : max(1, min((int) ceil($restante), max(self::MIN_INTENTO_SEG, (int) ceil(round(self::FRACCION_POR_PROVEEDOR * $restante, 6)))));

            $nombre = $proveedor->nombre();
            $modelo = $proveedor->modelo();
            $excepcion = null;
            try {
                $r = $proveedor->leer($pedido, $segundos);
            } catch (Throwable $e) {
                $r = ['ok' => false, 'codigo' => 'ERROR_INTERNO', 'status' => 0, 'intentos' => []];
                $excepcion = $e;
            }

            if (($r['ok'] ?? false) !== true) {
                // El codigo y el tipo van a «fallidos» (y de ahi a la bitacora) y al log: solo pasan si parecen un identificador. El tipo
                // lo escribe el servidor remoto (error.type de Anthropic, el estado de Google...), nunca debe llegar como texto libre.
                $codigo = self::identificador($r['codigo'] ?? null, self::MAX_CODIGO) ?? 'ERROR_INTERNO';
                $status = (int) ($r['status'] ?? 0);
                $intentos = is_array($r['intentos'] ?? null) ? $r['intentos'] : [];
                $ultimoIntento = $intentos === [] ? null : $intentos[array_key_last($intentos)];
                $tipo = is_array($ultimoIntento) ? self::identificador($ultimoIntento['tipo'] ?? null, self::MAX_TIPO) : null;
                $fallidos[] = ['proveedor' => $nombre, 'modelo' => $modelo, 'http' => $status, 'tipo' => $tipo, 'codigo' => $codigo];
                $ultimo = ['proveedor' => $nombre, 'modelo' => $modelo, 'status' => $status, 'codigo' => $codigo];
                error_log(sprintf(
                    '[ia] proveedor "%s" (%s) no sirvió: %s, HTTP %d, intento %d de %d%s',
                    $nombre,
                    $modelo,
                    $codigo,
                    $status,
                    $i + 1,
                    $total,
                    $excepcion !== null ? ' (' . get_class($excepcion) . ': ' . self::mensajeLimpio($excepcion->getMessage()) . ')' : ''
                ));
                continue;
            }

            $status = (int) ($r['status'] ?? 200);
            $entrada = self::entero($r['entrada'] ?? 0);
            $salida = self::entero($r['salida'] ?? 0);
            $lectura = $reglas::interpretarTexto(
                is_string($r['texto'] ?? null) ? $r['texto'] : null,
                is_string($r['termino'] ?? null) ? $r['termino'] : 'normal',
                $rncEmpresa,
                $hoy
            );
            if (LecturaFactura::esLegible($lectura)) {
                if ($fallidos !== []) {
                    error_log(sprintf('[ia] proveedor "%s" (%s) respondió: intento %d de %d', $nombre, $modelo, $i + 1, $total));
                }
                return [
                    'ok' => true,
                    'lectura' => $lectura,
                    'proveedor' => $nombre,
                    'modelo' => $modelo,
                    'llave' => (int) ($r['llave'] ?? 1),
                    'intento' => $i + 1,
                    'entrada' => $entrada,
                    'salida' => $salida,
                    'fallidos' => $fallidos,
                ];
            }

            // Un 2xx que no se puede usar: ya se pago. Se sigue con el SIGUIENTE proveedor, nunca con otra llave de este.
            $codigo = (string) ($lectura['codigo'] ?? 'JSON_ILEGIBLE');
            $fallidos[] = ['proveedor' => $nombre, 'modelo' => $modelo, 'http' => $status, 'tipo' => null, 'codigo' => $codigo];
            $inutil = ['codigo' => $codigo, 'entrada' => $entrada, 'salida' => $salida];
            $ultimo = ['proveedor' => $nombre, 'modelo' => $modelo, 'status' => $status, 'codigo' => $codigo];
            error_log(sprintf('[ia] proveedor "%s" (%s) no sirvió: %s, HTTP %d, intento %d de %d', $nombre, $modelo, $codigo, $status, $i + 1, $total));
        }

        if ($inutil !== null) {
            return self::sinLectura(true, $inutil['codigo'], $ultimo['status'], $ultimo['proveedor'], $ultimo['modelo'], $inutil['entrada'], $inutil['salida'], $fallidos);
        }
        return self::sinLectura(false, $sinTiempo ? 'SIN_TIEMPO' : $ultimo['codigo'], $ultimo['status'], $ultimo['proveedor'], $ultimo['modelo'], 0, 0, $fallidos);
    }

    // ------------------------------------------------------------------------------------------------ internos

    /** Una linea por cada proveedor de la lista que no entro, con el motivo (que nombra su variable, nunca su valor). */
    private function anotarOmitidos(): void
    {
        foreach ($this->omitidos as $o) {
            error_log(sprintf('[ia] proveedor "%s" omitido: %s', (string) ($o['nombre'] ?? ''), (string) ($o['motivo'] ?? '')));
        }
    }

    private static function sinLectura(bool $contesto, string $codigo, int $status, ?string $proveedor, ?string $modelo, int $entrada, int $salida, array $fallidos): array
    {
        return [
            'ok' => false,
            'contesto' => $contesto,
            'codigo' => $codigo,
            'status' => $status,
            'proveedor' => $proveedor,
            'modelo' => $modelo,
            'entrada' => $entrada,
            'salida' => $salida,
            'fallidos' => $fallidos,
        ];
    }

    /** Un identificador corto (letras, numeros, guion bajo, punto y guion) o null: lo unico de un proveedor que llega a «fallidos» y al log. */
    private static function identificador($valor, int $max): ?string
    {
        return is_string($valor) && preg_match('/^[A-Za-z0-9_.-]{1,' . $max . '}$/D', $valor) === 1 ? $valor : null;
    }

    private static function entero($v): int
    {
        return is_numeric($v) && $v > 0 ? (int) $v : 0;
    }

    /**
     * El mensaje de una excepcion tal como puede ir al log: sin saltos de linea ni controles, con lo que parezca una llave o
     * un trozo del archivo (un tramo largo de letras, numeros, guiones y guion bajo con algun digito o guion) tapado, y recortado.
     */
    private static function mensajeLimpio(string $mensaje): string
    {
        $mensaje = (string) preg_replace_callback(
            '/[A-Za-z0-9_-]{20,}/',
            static fn (array $m): string => preg_match('/[0-9-]/', $m[0]) === 1 ? '***' : $m[0],
            $mensaje
        );
        $mensaje = (string) preg_replace('/[^\x20-\x7e]/', ' ', $mensaje);
        return substr($mensaje, 0, self::MAX_MENSAJE_LOG);
    }
}
