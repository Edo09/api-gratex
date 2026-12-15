<?php
/**
 * test_cobros_bloqueo.php — el candado de pago dentro de la emision e-CF: una empresa APP con la mensualidad vencida mas alla de sus
 * dias de gracia no emite comprobantes nuevos en `ecf` (docs/modules/cobros.md, "Bloqueo de la emision"), sin servidor y sin MySQL.
 *
 *   Parte 1 — El gancho en ECFEmissionService::emitir y el archivo del candado, leidos como texto: donde va el gancho (despues de
 *             resolver el ambiente de la app y antes de decidir de donde sale el e-NCF, asi tambien frena un e_ncf puesto en el
 *             cuerpo), que solo `retomar_secuencia` lo salta y que solo el servidor la fija (RF1), que la negativa queda fuera del
 *             try (RF4) y que un archivo ausente no es un fatal.
 *   Parte 2 — El servicio real con dobles de ncfModel y EmisorConfigModel (el constructor de los reales abre la base del tenant) y
 *             el modelo del candado sobre una base master de SQLite en memoria: los bordes del plazo, la excepcion de la empresa,
 *             el pago, los ambientes que no son ecf (ni siquiera se consulta la master), lo que no cae (el reenvio de un rechazado,
 *             la integracion, una peticion sin empresa), los textos y que cualquier fallo del candado deja emitir (RF4).
 *
 * Uso:
 *   php -d extension=php_pdo_sqlite.dll tools/test_cobros_bloqueo.php   (Windows)
 *   php -d extension=pdo_sqlite tools/test_cobros_bloqueo.php           (Linux)
 *
 * La Parte 2 se salta con aviso si falta pdo_sqlite. Las empresas de las pruebas son inventadas (este repo es publico).
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/cobros_test_lib.php';
// Lo que el codigo mande al error_log (el candado que falla abierto escribe una linea) no va a la salida.
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

$raiz = dirname(__DIR__);
/** El texto de un archivo del repo con fines de linea LF; '' si no existe (asi una prueba falla en vez de romper). */
$leer = static fn(string $ruta): string => is_file($raiz . '/' . $ruta)
    ? str_replace("\r\n", "\n", (string) file_get_contents($raiz . '/' . $ruta))
    : '';
/** ¿Aparecen los dos textos en $t, $a antes que $b? */
$antes = static function (string $t, string $a, string $b): bool {
    $pa = strpos($t, $a);
    $pb = strpos($t, $b);
    return $pa !== false && $pb !== false && $pa < $pb;
};

// ===========================================================================
// Parte 1 — El gancho en emitir y el archivo del candado (texto)
// ===========================================================================
echo "== Parte 1: el gancho en emitir y el archivo del candado (texto) ==\n";

$servicioTxt = $leer('src/Utils/FacturacionElectronica/ECFEmissionService.php');
$pAmb = strpos($servicioTxt, '$ambienteEarly = $this->ncfModel()->resolveActiveAmbiente() ?? \'certecf\';');
$pInt = strpos($servicioTxt, 'self::prepararItemsIntegracion($payload);');
$pCand = strpos($servicioTxt, 'CobroBloqueoEmision::negacion(');
$pOver = strpos($servicioTxt, '$eNcfOverride = $payload[\'e_ncf\'] ?? null;');
$pDisp = strpos($servicioTxt, '->dispenseNextECF(');
wa_chk('el candado va despues de resolver el ambiente de la app y ANTES de decidir de donde sale el e-NCF (por eso un e_ncf en el cuerpo no lo salta)',
    $pAmb !== false && $pCand !== false && $pOver !== false && $pDisp !== false && $pAmb < $pCand && $pCand < $pOver && $pOver < $pDisp,
    [$pAmb, $pCand, $pOver, $pDisp]);
wa_chk('...y esta en la rama de la app (despues de self::prepararItemsIntegracion, que es la de integracion)',
    $pInt !== false && $pCand !== false && $pCand > $pInt, [$pInt, $pCand]);
wa_chk('el candado recibe el ambiente ya resuelto: negacion((string) $ambienteEarly)',
    str_contains($servicioTxt, 'CobroBloqueoEmision::negacion((string) $ambienteEarly)'));
wa_chk('la llamada al candado sale UNA sola vez en el servicio', substr_count($servicioTxt, 'CobroBloqueoEmision::negacion(') === 1);
wa_chk('el throw de la negativa sale una sola vez', substr_count($servicioTxt, 'throw new EcfBloqueoPagoException(') === 1);
$pThrow = strpos($servicioTxt, 'throw new EcfBloqueoPagoException(');
$pCatch = $pCand === false ? false : strpos($servicioTxt, 'catch (Throwable', $pCand);
wa_chk('(RF4) el throw queda DESPUES del catch (Throwable del gancho: fuera del try, el catch no se traga la negativa',
    $pCatch !== false && $pThrow !== false && $pThrow > $pCatch, [$pCatch, $pThrow]);
$pRuta = strpos($servicioTxt, '/../Cobros/CobroBloqueoEmision.php');
$pIsFile = $pRuta === false ? false : strpos($servicioTxt, 'is_file(', $pRuta);
$pRequire = $pRuta === false ? false : strpos($servicioTxt, 'require_once $candado;', $pRuta);
wa_chk('(RF4) un is_file() precede al require_once del candado: un archivo ausente es un fatal que ningun catch atrapa',
    $pIsFile !== false && $pRequire !== false && $pIsFile < $pRequire && $pRequire < $pCand, [$pRuta, $pIsFile, $pRequire, $pCand]);
$guardia = preg_match('/(?<!!)empty\(\$payload\[\'retomar_secuencia\'\]\)/', $servicioTxt, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : false;
wa_chk('(RF1) el bloque entero lo guarda empty($payload[\'retomar_secuencia\']): solo el reenvio de un rechazado lo salta',
    $guardia !== false && $pAmb !== false && $pAmb < $guardia && $guardia < $pCand, [$pAmb, $guardia, $pCand]);
wa_chk('la condicion que ya fijan las pruebas del write-ahead sigue una sola vez: !$integration && !empty($payload[\'retomar_secuencia\'])',
    substr_count($servicioTxt, '!$integration && !empty($payload[\'retomar_secuencia\'])') === 1);

$controladorTxt = $leer('src/Controllers/facturaController.php');
wa_chk('(RF1) facturaController fija retomar_secuencia una sola vez y desde el servidor ($reenvioDe !== null): el cuerpo del cliente no la trae',
    substr_count($controladorTxt, '\'retomar_secuencia\'') === 1 && str_contains($controladorTxt, '\'retomar_secuencia\' => $reenvioDe !== null,'));
$menciones = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz . '/src', FilesystemIterator::SKIP_DOTS)) as $archivo) {
    if ($archivo->isFile() && substr($archivo->getFilename(), -4) === '.php'
        && str_contains((string) file_get_contents($archivo->getPathname()), 'retomar_secuencia')) {
        $menciones[] = $archivo->getFilename();
    }
}
sort($menciones);
wa_chk('(RF1) fuera de ECFEmissionService, facturaController y el candado, ningun archivo de src/ menciona retomar_secuencia',
    in_array('ECFEmissionService.php', $menciones, true) && in_array('facturaController.php', $menciones, true)
    && array_diff($menciones, ['ECFEmissionService.php', 'facturaController.php', 'CobroBloqueoEmision.php']) === [], $menciones);
$pSinFila = strpos($controladorTxt, '// Sin fila: nada llego a la DGII');
$pResp = $pSinFila === false ? false : strpos($controladorTxt, 'respond(false, $e instanceof EcfUsuarioException', $pSinFila);
$bloqueSinFila = ($pSinFila !== false && $pResp !== false) ? substr($controladorTxt, $pSinFila, $pResp - $pSinFila) : '';
wa_chk('la negativa llega a la app como el texto del usuario con 502, con el codigo EMISION_BLOQUEADA_PAGO solo para ella, y deja la fila EMIT fallida',
    $pResp !== false && preg_match('/respond\(false, \$e instanceof EcfUsuarioException\s*\?\s*\$e->getMensajeUsuario\(\)\s*:\s*FACTURA_EMISION_FALLO_GENERICO, 502,\s*\$e instanceof EcfBloqueoPagoException\s*\?\s*EcfBloqueoPagoException::CODIGO\s*:\s*null\)/', substr($controladorTxt, $pResp ?: 0, 500)) === 1
    && str_contains($bloqueSinFila, '\'action\' => \'EMIT\'') && str_contains($bloqueSinFila, '\'success\' => false')
    && str_contains($bloqueSinFila, '\'error_message\' => $e->getMessage()'));

$candadoTxt = $leer('src/Utils/Cobros/CobroBloqueoEmision.php');
wa_chk('existe src/Utils/Cobros/CobroBloqueoEmision.php con las dos clases: final class CobroBloqueoEmision y EcfBloqueoPagoException extends EcfUsuarioException',
    str_contains($candadoTxt, 'final class CobroBloqueoEmision') && str_contains($candadoTxt, 'class EcfBloqueoPagoException extends EcfUsuarioException'));
wa_chk('pide EcfUsuarioException.php arriba (la excepcion hereda de ella)',
    $antes($candadoTxt, 'FacturacionElectronica/EcfUsuarioException.php', 'class EcfBloqueoPagoException'));
wa_chk('la fabrica del modelo es publica y estatica, para que una prueba ponga el suyo: public static ?Closure $fabricaModelo = null;',
    str_contains($candadoTxt, 'public static ?Closure $fabricaModelo = null;'));
wa_chk('(RF4) cada dependencia (CobroPolitica.php, cobroPoliticaModel.php) se pide con un is_file() delante, nunca con un require_once pelado',
    $antes($candadoTxt, 'is_file(', 'require_once $') && str_contains($candadoTxt, '\'CobroPolitica.php\'')
    && str_contains($candadoTxt, 'Models/cobroPoliticaModel.php\'')
    && preg_match('/require_once\s+__DIR__\s*\.\s*\'\/(?:[.\/]*Models\/)?(?:CobroPolitica|cobroPoliticaModel)\.php\'/', $candadoTxt) === 0);
wa_chk('(RF4) lo que falla se escribe como [cobros] candado de emision: <clase>: <mensaje> y no se lanza',
    str_contains($candadoTxt, '[cobros] candado de emision: ') && str_contains($candadoTxt, 'catch (Throwable'));
wa_chk('el ambiente que no es ecf se descarta primero, la empresa despues y solo entonces se pide el modelo (la fabrica ni se llama)',
    $antes($candadoTxt, 'CobroPolitica::AMBIENTE_BLOQUEO', 'RequestContext::tenantId()') && $antes($candadoTxt, 'RequestContext::tenantId()', 'self::$fabricaModelo'));

// ===========================================================================
// Parte 2 — El servicio real con dobles, sobre SQLite en memoria
// ===========================================================================
echo "\n== Parte 2: emitir() con el modelo del candado sobre SQLite ==\n";

if (!is_file($raiz . '/src/Utils/Cobros/CobroBloqueoEmision.php')) {
    wa_chk('la Parte 2 necesita src/Utils/Cobros/CobroBloqueoEmision.php (todavia no existe)', false);
} elseif (!extension_loaded('pdo_sqlite')) {
    echo "  [salto] falta pdo_sqlite: se saltan las pruebas del candado sobre SQLite\n";
} else {
    require_once $raiz . '/src/RequestContext.php';
    require_once $raiz . '/src/Utils/FacturacionElectronica/ECFEmissionService.php';
    require_once $raiz . '/src/Models/cobroModel.php';
    require_once $raiz . '/src/Models/cobroPoliticaModel.php';
    require_once $raiz . '/src/Utils/Cobros/CobroBloqueoEmision.php';

    /** emisor_config sin base: el emisor que lee emitir() en la rama de la app. */
    class EmisorFalso extends EmisorConfigModel
    {
        public function __construct()
        {
        }

        public function get(): ?array
        {
            return ['rnc' => '131000001', 'razon_social' => 'Emisor Inventado SRL', 'direccion' => 'Calle Uno 1'];
        }
    }

    /** ncf_sequences sin base: cuenta lo que emitir() le pide. No hay rango: el dispensador devuelve null. */
    class NcfFalso extends ncfModel
    {
        public ?string $ambiente = 'ecf';
        public int $dispensas = 0;
        public int $retomadas = 0;

        public function __construct()
        {
        }

        public function resolveActiveAmbiente(): ?string
        {
            return $this->ambiente;
        }

        public function dispenseNextECF(string $type, ?string $ambiente = null): ?array
        {
            $this->dispensas++;
            return null;
        }

        public function retomarECF(string $type, int $valor, ?string $ambiente = null): ?array
        {
            $this->retomadas++;
            throw new LogicException('RETOMAR');
        }
    }

    /** Un modelo del candado cuyo estadoDeEmpresa lanza: lo que pasa si la master se cae a mitad de la consulta. */
    class ModeloQueLanza extends cobroPoliticaModel
    {
        public function __construct()
        {
        }

        public function estadoDeEmpresa(int $tenantId, string $ambiente, ?string $hoy = null): ?array
        {
            throw new RuntimeException('master caida a mitad de la consulta');
        }
    }

    /** El servicio real sin su constructor (el real arma la autenticacion, el firmador...) y con los dos dobles puestos. */
    $servicioDe = static function (NcfFalso $ncf): ECFEmissionService {
        $s = (new ReflectionClass(ECFEmissionService::class))->newInstanceWithoutConstructor();
        foreach (['ncfModel' => $ncf, 'emisorModel' => new EmisorFalso()] as $propiedad => $valor) {
            (new ReflectionProperty(ECFEmissionService::class, $propiedad))->setValue($s, $valor);
        }
        return $s;
    };

    $nuevoCobro = static fn(string $vence, int $monto): array
        => ['client_id' => 1, 'periodo' => '2026-12', 'fecha' => $vence, 'monto_c' => $monto, 'descripcion' => null];
    $pagoDe = static fn(int $monto): array
        => ['monto_c' => $monto, 'fecha_pago' => '2026-12-14', 'metodo' => 'efectivo', 'observaciones' => null, 'clave' => null];

    /**
     * La base master del escenario (la empresa 1 es app en ecf) con su cobro de 1500.00 que vence el 15 de diciembre de 2026.
     * Opciones: hoy, bloqueo (lo general encendido), gracia, texto (bloqueo_texto), sin_general (sin la fila general: los valores por
     * defecto), excepcion (bloquear, dias_gracia, prorroga_hasta de la empresa 1), vence, abono_c, pagado, cancelado, excluida y
     * sin_tabla (una tabla de la 027 que se borra: la migracion sin correr). Devuelve [el modelo del candado, la base].
     * Las columnas del bloqueo se ponen con SQL porque el modelo las escribe desde la Tarea 4; la migracion 027 ya las trae.
     */
    $construir = static function (array $o) use ($nuevoCobro, $pagoDe): array {
        $o += ['hoy' => '2026-12-21', 'bloqueo' => true, 'gracia' => 5, 'texto' => null, 'sin_general' => false, 'excepcion' => null,
            'vence' => '2026-12-15', 'abono_c' => 0, 'pagado' => false, 'cancelado' => false, 'excluida' => false, 'sin_tabla' => null];
        $hoy = $o['hoy'];
        $reloj = static fn(): string => $hoy . ' 10:00:00';
        $pdo = cobros_politica_base();
        cobros_politica_sembrar($pdo);
        if (!$o['sin_general']) {
            $pdo->prepare('INSERT INTO cobro_politica (id, bloqueo_activo, bloqueo_dias_gracia, bloqueo_texto) VALUES (1, ?, ?, ?)')
                ->execute([$o['bloqueo'] ? 1 : 0, $o['gracia'], $o['texto']]);
        }
        if ($o['excepcion'] !== null) {
            $e = $o['excepcion'] + ['bloquear' => null, 'dias_gracia' => null, 'prorroga_hasta' => null];
            $pdo->prepare('INSERT INTO cobro_politica_empresa (client_id, bloquear, dias_gracia, prorroga_hasta, created_at) VALUES (1, ?, ?, ?, ?)')
                ->execute([$e['bloquear'], $e['dias_gracia'], $e['prorroga_hasta'], '2026-12-01 00:00:00']);
        }
        if ($o['excluida']) {
            $pdo->exec("INSERT INTO cobro_excluidos (client_id, motivo, created_at) VALUES (1, 'Cuenta interna', '2026-01-01 00:00:00')");
        }
        $cobros = new cobroModel($pdo, $reloj, cobroModel::AMBITO_TENANTS);
        $creado = $cobros->crear($nuevoCobro($o['vence'], 150000), 7);
        $id = (int) ($creado[1]['id'] ?? 0);
        if ($o['abono_c'] > 0) {
            $cobros->registrarPago($id, $pagoDe($o['abono_c']), 7);
        }
        if ($o['pagado']) {
            $cobros->registrarPago($id, $pagoDe(150000), 7);
        }
        if ($o['cancelado']) {
            $cobros->cancelar($id, 'Ya no aplica', 7);
        }
        if ($o['sin_tabla'] !== null) {
            $pdo->exec('DROP TABLE ' . $o['sin_tabla']);
        }
        return [new cobroPoliticaModel($pdo, $reloj), $pdo, $id];
    };

    /**
     * Un caso: arma el escenario $o, la fabrica del candado, el servicio con sus dobles y llama a emitir().
     * $c: tipo ('31'), amb (lo que resuelve ncfModel: 'ecf'; null = sin resolver), payload (claves que se suman), tenant (1; null = sin
     * empresa) y fabrica (una funcion que sustituye al modelo del escenario). Devuelve: res ('niega' = EcfBloqueoPagoException; 'pasa' = llego
     * al dispensador y el doble dijo "Sin rango"; 'retoma' = llego a retomarECF; o 'otro: ...'), exc, dispensas, retomadas, fabrica (cuantas
     * veces se pidio el modelo) y log (lo que se escribio en error_log).
     */
    $caso = static function (array $o = [], array $c = []) use ($construir, $servicioDe): array {
        $c += ['tipo' => '31', 'amb' => 'ecf', 'payload' => [], 'tenant' => 1, 'fabrica' => null];
        [$modelo] = $construir($o);
        $llamadas = 0;
        $hacer = $c['fabrica'] ?? static fn() => $modelo;
        CobroBloqueoEmision::$fabricaModelo = static function () use (&$llamadas, $hacer) {
            $llamadas++;
            return $hacer();
        };
        RequestContext::set('tenant_id', $c['tenant']);
        $ncf = new NcfFalso();
        $ncf->ambiente = $c['amb'];
        $servicio = $servicioDe($ncf);
        $payload = ['tipo_ecf' => $c['tipo']] + $c['payload'];
        $ambienteEsperado = $c['amb'] ?? 'certecf';
        [$salida, , $log] = wa_con_log(static function () use ($servicio, $payload, $ncf, $ambienteEsperado) {
            try {
                $servicio->emitir($payload);
                return ['otro: emitir no lanzo nada', null];
            } catch (EcfBloqueoPagoException $e) {
                return ['niega', $e];
            } catch (EcfUsuarioException $e) {
                $llegoAlDispensador = str_starts_with($e->getMessage(), 'Sin rango e-NCF disponible para E' . $payload['tipo_ecf'] . ' en ambiente ' . $ambienteEsperado)
                    && $ncf->dispensas === 1;
                return [$llegoAlDispensador ? 'pasa' : 'otro: ' . get_class($e) . ': ' . $e->getMessage(), $e];
            } catch (LogicException $e) {
                return [$e->getMessage() === 'RETOMAR' ? 'retoma' : 'otro: ' . get_class($e) . ': ' . $e->getMessage(), $e];
            } catch (Throwable $e) {
                return ['otro: ' . get_class($e) . ': ' . $e->getMessage(), $e];
            }
        });
        CobroBloqueoEmision::$fabricaModelo = null;
        RequestContext::set('tenant_id', null);
        return ['res' => $salida[0], 'exc' => $salida[1], 'dispensas' => $ncf->dispensas, 'retomadas' => $ncf->retomadas,
            'fabrica' => $llamadas, 'log' => $log];
    };
    /** Compara el resultado de un caso (y, si se piden, sus contadores) y lo anota. */
    $ver = static function (string $desc, array $r, string $esperado, array $contadores = []) {
        $ok = $r['res'] === $esperado;
        foreach ($contadores as $clave => $valor) {
            $ok = $ok && $r[$clave] === $valor;
        }
        wa_chk($desc, $ok, ['res' => $r['res'], 'dispensas' => $r['dispensas'], 'retomadas' => $r['retomadas'], 'fabrica' => $r['fabrica']]);
    };

    echo "-- los bordes del plazo (vence el 15, gracia 5)\n";
    $ver('ultimo dia de gracia (atraso 5, el 20): pasa y llega al dispensador', $caso(['hoy' => '2026-12-20']), 'pasa', ['dispensas' => 1, 'fabrica' => 1]);
    foreach (['31', '32', '33', '34', '41', '43', '44', '45', '46', '47'] as $tipo) {
        $ver("primer dia de bloqueo (atraso 6, el 21): el E$tipo se niega y no gasta numero",
            $caso(['hoy' => '2026-12-21'], ['tipo' => $tipo]), 'niega', ['dispensas' => 0, 'retomadas' => 0, 'fabrica' => 1]);
    }
    $ver('con un e_ncf puesto en el cuerpo tambien se niega: el candado va antes de la bifurcacion y no se retoma nada',
        $caso(['hoy' => '2026-12-21'], ['payload' => ['e_ncf' => 'E310000000001']]), 'niega', ['dispensas' => 0, 'retomadas' => 0]);
    $ver('el reenvio de un rechazado (retomar_secuencia + e_ncf) pasa: retoma el numero y ni se consulta la master',
        $caso(['hoy' => '2026-12-21'], ['payload' => ['e_ncf' => 'E310000000001', 'retomar_secuencia' => true]]), 'retoma', ['retomadas' => 1, 'dispensas' => 0, 'fabrica' => 0]);

    echo "-- la excepcion de la empresa\n";
    $ver('dias_gracia = 0: el dia del vencimiento (15) pasa', $caso(['hoy' => '2026-12-15', 'excepcion' => ['dias_gracia' => 0]]), 'pasa');
    $ver('dias_gracia = 0: un dia despues (16) se niega', $caso(['hoy' => '2026-12-16', 'excepcion' => ['dias_gracia' => 0]]), 'niega', ['dispensas' => 0]);
    $ver('prorroga hasta el 23 de diciembre: el 23 (inclusive) pasa', $caso(['hoy' => '2026-12-23', 'excepcion' => ['prorroga_hasta' => '2026-12-23']]), 'pasa');
    $ver('...y el 24 se niega', $caso(['hoy' => '2026-12-24', 'excepcion' => ['prorroga_hasta' => '2026-12-23']]), 'niega', ['dispensas' => 0]);
    $ver('bloquear = 0 («Nunca»): pasa aunque lleve 15 dias vencida', $caso(['hoy' => '2026-12-30', 'excepcion' => ['bloquear' => 0]]), 'pasa');
    $ver('lo general apagado con la excepcion bloquear = 1: se niega', $caso(['hoy' => '2026-12-21', 'bloqueo' => false, 'excepcion' => ['bloquear' => 1]]), 'niega', ['dispensas' => 0]);
    $ver('lo general apagado y sin excepcion: pasa aunque lleve 15 dias vencida', $caso(['hoy' => '2026-12-30', 'bloqueo' => false]), 'pasa');
    $ver('sin la fila general (los valores por defecto: el bloqueo va apagado): pasa', $caso(['hoy' => '2026-12-30', 'sin_general' => true]), 'pasa');

    echo "-- el pago, el cobro y la empresa\n";
    $ver('un abono de 500.00 no desbloquea', $caso(['hoy' => '2026-12-21', 'abono_c' => 50000]), 'niega', ['dispensas' => 0]);
    $ver('el pago completo desbloquea', $caso(['hoy' => '2026-12-21', 'pagado' => true]), 'pasa');
    $ver('un cobro cancelado no cuenta', $caso(['hoy' => '2026-12-21', 'cancelado' => true]), 'pasa');
    $ver('una empresa marcada «No es un cliente» no se bloquea', $caso(['hoy' => '2026-12-30', 'excluida' => true]), 'pasa');

    echo "-- los ambientes que no son ecf: ni se consulta la master\n";
    foreach (['testecf', 'certecf'] as $ambiente) {
        foreach (['31', '41'] as $tipo) {
            $ver("$ambiente, E$tipo, 15 dias vencida: pasa al dispensador y la fabrica del modelo no se llamo",
                $caso(['hoy' => '2026-12-30'], ['amb' => $ambiente, 'tipo' => $tipo]), 'pasa', ['dispensas' => 1, 'fabrica' => 0]);
        }
    }
    $ver('sin ambiente resuelto (cuenta como certecf, como hace emitir): pasa y la fabrica no se llamo',
        $caso(['hoy' => '2026-12-30'], ['amb' => null]), 'pasa', ['dispensas' => 1, 'fabrica' => 0]);
    $ver('sin empresa en la peticion: pasa y la fabrica no se llamo', $caso(['hoy' => '2026-12-30'], ['tenant' => null]), 'pasa', ['dispensas' => 1, 'fabrica' => 0]);

    echo "-- los textos de la negativa\n";
    $r = $caso(['hoy' => '2026-12-21']);
    $exc = $r['exc'];
    wa_chk('el texto tecnico (bitacora) dice desde cuando, cuantos dias de atraso y la gracia',
        $exc instanceof EcfBloqueoPagoException
        && $exc->getMessage() === 'Emisión bloqueada por falta de pago: cobro vencido desde 2026-12-15, 6 días de atraso, gracia 5', $exc?->getMessage());
    wa_chk('el texto del usuario es el de bloqueo por defecto, con la fecha de vencimiento',
        $exc instanceof EcfBloqueoPagoException
        && $exc->getMensajeUsuario() === 'La emisión de comprobantes electrónicos está suspendida porque tu suscripción venció el 15 de diciembre. Se reactiva cuando se registre el pago; contacta a soporte.',
        $exc instanceof EcfUsuarioException ? $exc->getMensajeUsuario() : null);
    $r = $caso(['hoy' => '2026-12-21', 'texto' => 'Paga ya: venció el {vence}']);
    wa_chk('con bloqueo_texto propio sale ese texto, con sus marcadores resueltos',
        $r['exc'] instanceof EcfBloqueoPagoException && $r['exc']->getMensajeUsuario() === 'Paga ya: venció el 15 de diciembre',
        $r['exc'] instanceof EcfUsuarioException ? $r['exc']->getMensajeUsuario() : null);
    $r = $caso(['hoy' => '2026-12-21'], ['payload' => ['e_ncf' => 'E310000000001']]);
    wa_chk('la negativa es una EcfUsuarioException (la app la muestra como 502 con ese texto y la integracion ni la ve)',
        $r['exc'] instanceof EcfUsuarioException && $r['exc'] instanceof RuntimeException, get_debug_type($r['exc']));

    echo "-- el candado que falla deja emitir (RF4)\n";
    $r = $caso(['hoy' => '2026-12-21'], ['fabrica' => static function () {
        throw new RuntimeException('master caida');
    }]);
    $ver('la fabrica lanza (master caida): pasa y emitir sigue', $r, 'pasa', ['dispensas' => 1, 'fabrica' => 1]);
    wa_chk('...y deja una linea en el error_log con la clase y el mensaje', str_contains($r['log'], '[cobros] candado de emision: RuntimeException: master caida'), $r['log']);
    $r = $caso(['hoy' => '2026-12-21', 'sin_tabla' => 'cobro_politica']);
    $ver('sin la tabla cobro_politica (migracion 027 sin correr): sin datos, pasa', $r, 'pasa', ['dispensas' => 1]);
    $r = $caso(['hoy' => '2026-12-21', 'sin_tabla' => 'cobro_politica_empresa']);
    $ver('sin la tabla cobro_politica_empresa: sin datos, pasa', $r, 'pasa', ['dispensas' => 1]);
    $r = $caso(['hoy' => '2026-12-21'], ['fabrica' => static fn() => new ModeloQueLanza()]);
    $ver('un modelo cuyo estadoDeEmpresa lanza: pasa', $r, 'pasa', ['dispensas' => 1]);
    wa_chk('...y deja su linea en el error_log', str_contains($r['log'], '[cobros] candado de emision: RuntimeException: master caida a mitad de la consulta'), $r['log']);
    $r = $caso(['hoy' => '2026-12-21'], ['fabrica' => static fn() => null]);
    $ver('una fabrica que devuelve algo que no es un modelo: pasa', $r, 'pasa', ['dispensas' => 1]);
    $r = $caso(['hoy' => '2026-12-21']);
    $ver('(RF4) la negativa de verdad sigue saliendo despues de esos fallos: el catch del gancho no la atrapa', $r, 'niega', ['dispensas' => 0]);

    echo "-- negacion() llamado directo: o los dos textos o null, y nunca lanza\n";
    [$modeloDirecto] = $construir(['hoy' => '2026-12-21']);
    /** Llama a negacion($ambiente) con esa fabrica y la empresa 1: [lo que devolvio, lo que lanzo]. */
    $llamar = static function (Closure $fabrica, string $ambiente): array {
        CobroBloqueoEmision::$fabricaModelo = $fabrica;
        RequestContext::set('tenant_id', 1);
        $res = null;
        $lanzo = null;
        wa_con_log(static function () use (&$res, &$lanzo, $ambiente) {
            try {
                $res = CobroBloqueoEmision::negacion($ambiente);
            } catch (Throwable $e) {
                $lanzo = $e;
            }
        });
        CobroBloqueoEmision::$fabricaModelo = null;
        RequestContext::set('tenant_id', null);
        return [$res, $lanzo];
    };
    [$res, $lanzo] = $llamar(static function () {
        throw new RuntimeException('master caida');
    }, 'ecf');
    wa_chk('negacion() con una fabrica que lanza devuelve null y no lanza: el contrato es "nunca lanza", aunque emitir tenga su propio catch',
        $res === null && $lanzo === null, [$res, $lanzo === null ? null : get_class($lanzo)]);
    [$res, $lanzo] = $llamar(static fn() => $modeloDirecto, 'ecf');
    wa_chk('negacion() de una empresa bloqueada devuelve exactamente dos textos, tecnico y usuario',
        $lanzo === null && is_array($res) && array_keys($res) === ['tecnico', 'usuario'] && is_string($res['tecnico']) && is_string($res['usuario']), $res);
    [$res, $lanzo] = $llamar(static fn() => $modeloDirecto, 'testecf');
    wa_chk('negacion() en testecf devuelve null aunque la empresa lleve 6 dias de atraso', $res === null && $lanzo === null, $res);

    echo "-- la integracion no pasa por el candado\n";
    ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    $ncfI = new NcfFalso();
    $llamadasI = 0;
    CobroBloqueoEmision::$fabricaModelo = static function () use (&$llamadasI) {
        $llamadasI++;
        return null;
    };
    RequestContext::set('tenant_id', 1);
    $integracion = ['tipo_ecf' => '31', 'integration' => true, 'ambiente' => 'ecf', 'e_ncf' => 'X',
        'emisor' => ['rnc' => '131000001', 'razon_social' => 'Emisor Inventado SRL', 'direccion' => 'Calle Uno 1']];
    try {
        $servicioDe($ncfI)->emitir($integracion);
        $lanzada = null;
    } catch (Throwable $e) {
        $lanzada = $e;
    }
    wa_chk('un payload de integracion (con emisor y e_ncf) no llama a la fabrica y lo que lance despues no es la negativa del candado',
        $llamadasI === 0 && $lanzada !== null && !($lanzada instanceof EcfBloqueoPagoException) && $ncfI->dispensas === 0 && $ncfI->retomadas === 0,
        [$llamadasI, $lanzada === null ? null : get_class($lanzada) . ': ' . $lanzada->getMessage()]);
    CobroBloqueoEmision::$fabricaModelo = null;
    RequestContext::set('tenant_id', null);
}

// ===========================================================================
// Parte 3 — Un gasto nuevo bloqueado se guarda «Por emitir»
// ===========================================================================
echo "\n== Parte 3: los gastos (createGasto y el envio diferido) ==\n";

if (!is_file($raiz . '/src/Utils/Cobros/CobroBloqueoEmision.php')) {
    wa_chk('la Parte 3 necesita src/Utils/Cobros/CobroBloqueoEmision.php (todavia no existe)', false);
} else {
    require_once $raiz . '/src/Utils/Cobros/CobroBloqueoEmision.php';
    require_once $raiz . '/src/Utils/Gastos/GastoEnvioReglas.php';

    $r = GastoEnvioReglas::clasificarFallo(new EcfBloqueoPagoException('tec', 'Texto del dueño'));
    wa_chk('el envio diferido de un gasto negado por el candado responde 422, lo deja «Por emitir» (restaurar) y muestra el texto del dueño',
        $r === ['http' => 422, 'restaurar' => true, 'mensaje' => 'Texto del dueño'], $r);
    $r = GastoEnvioReglas::clasificarFallo(new RuntimeException('x'));
    wa_chk('(control) un fallo que no es del usuario sigue siendo 502 y no restaura', $r['http'] === 502 && $r['restaurar'] === false, $r);

    // El texto de bloqueo lo escribe soporte y puede traer una direccion con https://, un comienzo en minuscula o las palabras ID y XML: el filtro
    // de textos tecnicos de la pantalla de emision (fiscalo, src/api/errores.ts) lo reescribiria. El 502 de POST /api/facturas lleva este codigo
    // y la pantalla muestra el texto tal cual. (Los gastos —el aviso del gasto nuevo y el envio diferido— no lo llevan: ver docs/modules/cobros.md.)
    wa_chk('EcfBloqueoPagoException::CODIGO existe y es EMISION_BLOQUEADA_PAGO (lo que reconoce la pantalla de emision)',
        defined('EcfBloqueoPagoException::CODIGO') && constant('EcfBloqueoPagoException::CODIGO') === 'EMISION_BLOQUEADA_PAGO');
    // facturaController no se puede cargar sin una base: se evalua solo respond(), con otro nombre para no chocar con nada.
    $ctrlTxt = $leer('src/Controllers/facturaController.php');
    $iniResp = strpos($ctrlTxt, 'function respond(');
    $finResp = $iniResp === false ? false : strpos($ctrlTxt, "\n}\n", $iniResp);
    $respondTxt = ($iniResp !== false && $finResp !== false) ? substr($ctrlTxt, $iniResp, $finResp - $iniResp + 3) : '';
    wa_chk('respond() se pudo aislar de facturaController para probarla', $respondTxt !== '' && substr_count($respondTxt, 'function respond(') === 1);
    if ($respondTxt !== '' && !function_exists('respond_prueba_bloqueo')) {
        eval(str_replace('function respond(', 'function respond_prueba_bloqueo(', $respondTxt));
    }
    if (function_exists('respond_prueba_bloqueo')) {
        // En la consola ya hay salida, y http_response_code() avisaria "headers already sent" dentro del buffer.
        $mostrarErrores = ini_set('display_errors', '0');
        ob_start();
        respond_prueba_bloqueo(false, 'No se pudo.', 502);
        $sinCodigo = (string) ob_get_clean();
        ob_start();
        respond_prueba_bloqueo(false, 'Texto del dueño', 502, 'EMISION_BLOQUEADA_PAGO');
        $conCodigo = (string) ob_get_clean();
        ob_start();
        respond_prueba_bloqueo(true, 'Listo', 200, 'X');
        $exito = (string) ob_get_clean();
        ini_set('display_errors', $mostrarErrores === false ? '1' : $mostrarErrores);
        wa_chk('respond() sin codigo da el sobre de siempre, byte por byte (los demas errores de la app no cambian)',
            $sinCodigo === '{"status":false,"error":"No se pudo."}', $sinCodigo);
        wa_chk('respond() con codigo lo suma al sobre de error, despues de error',
            $conCodigo === '{"status":false,"error":"Texto del due\u00f1o","codigo":"EMISION_BLOQUEADA_PAGO"}', $conCodigo);
        wa_chk('respond() de exito no lleva codigo aunque se le pase uno (el codigo es del sobre de error)',
            $exito === '{"status":true,"message":"Listo"}', $exito);
    }

    $gastoTxt = $leer('src/Models/gastoModel.php');
    $iniCrear = strpos($gastoTxt, 'public function createGasto(');
    $finCrear = strpos($gastoTxt, 'private function avisoFalloEmision');
    $crear = ($iniCrear !== false && $finCrear !== false && $finCrear > $iniCrear) ? substr($gastoTxt, $iniCrear, $finCrear - $iniCrear) : '';
    $pRecibido = strpos($crear, '!$esAutoEmision');
    $pGuardia = strpos($crear, '$this->emissionEnabled()');
    $pNegacion = strpos($crear, 'CobroBloqueoEmision::negacion(');
    $pEmision = strpos($crear, '$this->emitirGastoDgii(');
    wa_chk('createGasto consulta el candado despues del gasto recibido (que sale antes) y del guard de emision, y antes de emitir',
        $pRecibido !== false && $pGuardia !== false && $pNegacion !== false && $pEmision !== false
        && $pRecibido < $pNegacion && $pGuardia < $pNegacion && $pNegacion < $pEmision, [$pRecibido, $pGuardia, $pNegacion, $pEmision]);
    $pTry = $pGuardia === false ? false : strpos($crear, 'try {', $pGuardia);
    $pCatch = $pNegacion === false ? false : strpos($crear, 'catch (Throwable', $pNegacion);
    wa_chk('la consulta va en su propio try/catch (Throwable): sin respuesta sigue la emision normal, donde el candado de emitir() es la red',
        $pTry !== false && $pNegacion !== false && $pTry < $pNegacion && $pCatch !== false && $pEmision !== false && $pCatch < $pEmision, [$pTry, $pNegacion, $pCatch, $pEmision]);
    $antesDelTry = ($pTry !== false && $pNegacion !== false) ? substr($crear, $pTry, $pNegacion - $pTry) : '';
    wa_chk('el candado se pide con un is_file() delante del require_once (un archivo ausente no es un fatal) y con el ambiente de AmbienteResolver',
        $antes($antesDelTry, 'is_file(', 'require_once')
        && str_contains(substr($crear, (int) $pNegacion, 160), 'AmbienteResolver::active()') && str_contains($gastoTxt, 'AmbienteResolver.php'));
    $guardado = ($pCatch !== false && $pEmision !== false) ? substr($crear, $pCatch, $pEmision - $pCatch) : '';
    wa_chk('un gasto negado se guarda PENDIENTE («Por emitir») y sin numero, por persistGasto, con el aviso y el texto del dueño',
        str_contains($guardado, '$g[\'estado_dgii\'] = GastoEnvioReglas::PENDIENTE;') && str_contains($guardado, '$g[\'ncf\'] = null;')
        && str_contains($guardado, '$result = $this->persistGasto($g, $items);') && str_contains($guardado, '$result[0] === \'success\'')
        && str_contains($guardado, '$result[1][\'aviso\'] = \'El gasto se guardó como «Por emitir» y no se envió a la DGII. \' . $negacion[\'usuario\'];')
        && preg_match('/\$result\[1\]\[\'aviso\'\][^\n]*\n\s*}\s*return \$result;\s*}/', $guardado) === 1);
    wa_chk('en todo gastoModel.php la llamada a negacion( sale una sola vez: el envio diferido (emitirGastoGuardado) no tiene pre-consulta, lo niega emitir()',
        substr_count($gastoTxt, 'negacion(') === 1);
}

// ===========================================================================
// Parte 4 — La bitacora del POS lleva el texto del bloqueo
// ===========================================================================
echo "\n== Parte 4: la venta del POS que sale como factura simple (bitacora) ==\n";

if (!is_file($raiz . '/src/Utils/Cobros/CobroBloqueoEmision.php')) {
    wa_chk('la Parte 4 necesita src/Utils/Cobros/CobroBloqueoEmision.php (todavia no existe)', false);
} else {
    require_once $raiz . '/src/Utils/Cobros/CobroBloqueoEmision.php';
    require_once $raiz . '/src/Pos/PosVenta.php';

    /** PosVenta::valoresFacturaSimple (privado) con esos datos; null si el metodo no existe todavia. */
    $valores = static function (Throwable $causa): ?array {
        try {
            return (new ReflectionMethod('PosVenta', 'valoresFacturaSimple'))
                ->invoke(null, ['request_id' => 'req-1', 'turno_id' => 7], 15, '31', $causa);
        } catch (ReflectionException) {
            return null;
        }
    };
    $base = ['request_id' => 'req-1', 'turno_id' => 7, 'factura_id' => 15, 'tipo_ecf_pedido' => '31'];
    $r = $valores(new EcfBloqueoPagoException('tecnico', 'Texto del dueño'));
    wa_chk('un fallo del candado de pago suma mensaje_bloqueo (el texto que ve el usuario) y la clase en causa',
        $r === $base + ['causa' => 'EcfBloqueoPagoException', 'mensaje_bloqueo' => 'Texto del dueño'], $r);
    $r = $valores(new EcfUsuarioException('tecnico', 'Otro fallo'));
    wa_chk('otro fallo del usuario (EcfUsuarioException) NO suma mensaje_bloqueo: la bitacora solo guarda la clase',
        $r === $base + ['causa' => 'EcfUsuarioException'], $r);
    $r = $valores(new RuntimeException('/ruta/del/servidor.php: clave secreta'));
    wa_chk('un fallo cualquiera deja los valores como hoy: el contexto, la factura, el tipo pedido y la clase; sin mensaje ni rutas',
        $r === $base + ['causa' => 'RuntimeException'], $r);

    $posTxt = $leer('src/Pos/PosVenta.php');
    $pAccion = strpos($posTxt, '\'accion\' => \'POS_VENTA_FACTURA_SIMPLE\'');
    $tramo = $pAccion === false ? '' : substr($posTxt, $pAccion, 400);
    wa_chk('ventaComoFacturaSimple arma los valores del entregarVenta con self::valoresFacturaSimple($auditBase, $facturaId, $tipoEcfPedido, $causa)',
        str_contains($tramo, '\'valores\' => self::valoresFacturaSimple($auditBase, $facturaId, $tipoEcfPedido, $causa),'), $tramo);
    wa_chk('POS_VENTA_FACTURA_SIMPLE sigue una sola vez como accion de la bitacora', substr_count($posTxt, 'POS_VENTA_FACTURA_SIMPLE') === 1);
    wa_chk('el catch que manda cualquier fallo de emitir a la factura simple no cambia: sigue llamando a ventaComoFacturaSimple',
        substr_count($posTxt, 'self::ventaComoFacturaSimple(') >= 1);
}

// ===========================================================================
// Parte 5 — La documentacion del candado (texto)
// ===========================================================================
echo "\n== Parte 5: la documentacion del candado ==\n";

/** El tramo de $t que va de $inicio hasta $hasta (o hasta el final), con los espacios y saltos de linea en uno solo y sin las negritas de markdown. */
$tramoDoc = static function (string $t, string $inicio, string $hasta): string {
    $i = strpos($t, $inicio);
    if ($i === false) {
        return '';
    }
    $f = strpos($t, $hasta, $i + strlen($inicio));
    return str_replace('**', '', (string) preg_replace('/\s+/', ' ', substr($t, $i, ($f === false ? strlen($t) : $f) - $i)));
};
/** Una prueba: el tramo existe y trae TODAS las frases (si no, muestra las que faltan). */
$dice = static function (string $nombre, string $tramo, array $frases): void {
    $faltan = array_values(array_filter($frases, static fn(string $f): bool => !str_contains($tramo, $f)));
    wa_chk($nombre, $tramo !== '' && $faltan === [], $faltan);
};
$cobrosDoc = $leer('docs/modules/cobros.md');
$sec = $tramoDoc($cobrosDoc, "\n### Bloqueo de la emisión", "\n## ");
wa_chk('docs/modules/cobros.md tiene la subseccion «Bloqueo de la emisión» (dentro de Cobros de tenants, antes del Despliegue)',
    $sec !== '' && strpos($cobrosDoc, "\n### Bloqueo de la emisión") > strpos($cobrosDoc, "\n### Aviso de vencimiento") && strpos($cobrosDoc, "\n### Bloqueo de la emisión") < strpos($cobrosDoc, "\n## Despliegue"));
$dice('...dice que sale APAGADO y que solo cuenta en ecf (testecf y certecf nunca; un ambiente sin resolver cuenta como certecf)', $sec,
    ['Sale apagado (`bloqueo_activo = 0`)', 'Solo `ecf`', 'ni siquiera con `bloquear` en `true` se bloquea `testecf` o `certecf`', 'un ambiente sin resolver cuenta como `certecf`']);
$dice('...dice desde cuando bloquea (vencimiento + gracia + 1; con la gracia 5 de fabrica y el vencimiento el 15, desde el 21), que la prorroga es inclusive y que el plazo cuenta siempre desde el vencimiento', $sec,
    ['`vencimiento + gracia + 1`', 'una mensualidad que vence el 15 bloquea desde el 21', 'Hasta el día de la prórroga, inclusive, no se bloquea', 'siempre desde el vencimiento']);
$dice('...dice que un abono no desbloquea y el pago completo si, y que ni un cobro cancelado, ni una unidad «No es un cliente», ni una empresa «No paga», ni una que no es app se bloquean', $sec,
    ['Un abono no desbloquea', 'desbloquea el pago completo', 'Un cobro cancelado no cuenta',
     'Una unidad marcada «No es un cliente», una empresa marcada «No paga» y cualquiera que no sea `tipo = \'app\'` nunca se bloquean']);
$dice('...lista los diez tipos de comprobante nuevo que caen en el candado', $sec,
    array_map(static fn(string $tipo): string => '`' . $tipo . '`', ['E31', 'E32', 'E33', 'E34', 'E41', 'E43', 'E44', 'E45', 'E46', 'E47']));
$dice('...dice que el candado esta DENTRO de emitir, antes de decidir de donde sale el e-NCF (un e_ncf en el cuerpo tampoco lo salta) y que solo retomar_secuencia (que fija el servidor) pasa', $sec,
    ['`ECFEmissionService::emitir`', 'antes de decidir de dónde sale el e-NCF', 'un `e_ncf` puesto en el cuerpo de la petición tampoco lo salta',
     'Lo único que pasa dentro de `emitir` es `retomar_secuencia`', 'la fija el servidor']);
$dice('...dice lo que no cae: las consultas de estado, el reenvio automatico de pendientes del POS, la integracion y una peticion sin empresa', $sec,
    ['Las consultas de estado', 'el reenvío automático de pendientes del POS', 'la integración (otro flujo: nunca consulta el candado)', 'una petición sin empresa']);
$dice('...dice que FALLA ABIERTO (archivo ausente, master caida, 027 sin migrar, error del modelo), que escribe en el error_log y que la negativa en si nunca se traga', $sec,
    ['Falla abierto.', 'la migración 027 no se ha corrido', '`[cobros] candado de emision: …`', '`error_log`', 'la negativa nunca se traga']);
$dice('...dice los textos: el tecnico de la bitacora, el del usuario (el texto de bloqueo) y que en la app sale como 502 con EcfBloqueoPagoException', $sec,
    ['`EcfBloqueoPagoException`', 'Emisión bloqueada por falta de pago: cobro vencido desde AAAA-MM-DD, N días de atraso, gracia G', 'el texto de bloqueo configurado', '`502` con el texto de bloqueo']);
$dice('...dice que el 502 de facturas lleva el codigo EMISION_BLOQUEADA_PAGO (la pantalla muestra el texto tal cual) y que los gastos no lo llevan', $sec,
    ['`"codigo": "EMISION_BLOQUEADA_PAGO"`', 'la pantalla lo muestra tal cual', 'Los gastos no llevan el código']);
$dice('...dice lo de los gastos (uno nuevo se guarda «Por emitir»; el envio de uno «Por emitir» es 422 y sigue «Por emitir») y lo del POS (factura simple y mensaje_bloqueo en la bitacora)', $sec,
    ['Se guarda «Por emitir»', '`422` con el texto; el gasto sigue «Por emitir»', 'La venta sale como factura simple', '`POS_VENTA_FACTURA_SIMPLE`', '`mensaje_bloqueo`']);
$dice('...dice como se enciende: primero una sola empresa (su excepcion con bloquear en true), despues en general, mirando antes la simulacion', $sec,
    ['Primero una sola empresa', 'su excepción con `bloquear` en `true`', 'mirando antes la simulación']);
$dice('...y nombra las suites que lo prueban (test_cobros_bloqueo.php y test_cobros_politica.php)', $sec, ['`tools/test_cobros_bloqueo.php`', '`tools/test_cobros_politica.php`']);
$pruebas = $tramoDoc($cobrosDoc, "\n## Pruebas", "\n## ");
$dice('la seccion Pruebas de cobros.md lista test_cobros_bloqueo.php y dice que esta en la linea base', $pruebas,
    ['`php tools/test_cobros_bloqueo.php`', 'y esta documentación. También está en la línea base.']);
$dgiiDoc = $leer('docs/integrations/dgii-ecf.md');
$dgii = $tramoDoc($dgiiDoc, "\n### El candado de pago de la emisión", "\n### ");
wa_chk('docs/integrations/dgii-ecf.md tiene la subseccion «El candado de pago de la emisión» dentro de e-CF saliente',
    $dgii !== '' && strpos($dgiiDoc, "\n### El candado de pago de la emisión") > strpos($dgiiDoc, "\n## e-CF saliente")
    && strpos($dgiiDoc, "\n### El candado de pago de la emisión") < strpos($dgiiDoc, "\n## Bugs críticos resueltos"));
$dice('...dice que emitir() lo consulta una vez en la rama de la app, antes de decidir de donde sale el e-NCF, que solo retomar_secuencia pasa, que solo cuenta en ecf, que falla abierto y remite a cobros.md', $dgii,
    ['`ECFEmissionService::emitir()` consulta una vez', '`CobroBloqueoEmision::negacion($ambienteEarly)`', 'antes de decidir de dónde sale el e-NCF', 'solo `retomar_secuencia`',
     'el ambiente es `ecf`', 'falla abierto', '../modules/cobros.md']);

wa_fin();
