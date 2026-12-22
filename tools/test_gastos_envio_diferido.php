<?php
/**
 * test_gastos_envio_diferido.php — El envio de un gasto "Por emitir" a la DGII: reclamo atomico, emision y cierre
 * (src/Utils/Gastos/GastoEnvioDiferido.php; las decisiones puras viven en GastoEnvioReglas, con su propia suite
 * test_gastos_envio_reglas.php). Corre sobre SQLite en memoria (se salta con aviso si falta pdo_sqlite) con un emisor y un
 * reloj de mentira: nada llama a la DGII ni toca una base real. Las tablas se arman con los nombres de columna de
 * db/tenant_schema.sql, asi que una columna que el servicio use y el esquema no tenga hace fallar la suite.
 *
 * Origen (2026-12-12): un comprobante propio guardado "Por emitir" se envia despues con un boton. Un e-NCF gastado no se
 * deshace, asi que esta suite fija lo que lo protege:
 *   - un solo envio gana: el segundo (doble clic, otra pestana, un envio anidado, un reclamo perdido) recibe 409 y la DGII no
 *     se vuelve a llamar;
 *   - lo que no llego a la DGII (EcfUsuarioException) vuelve a "Por emitir"; lo dudoso queda en ERROR y no se reenvia;
 *   - FechaEmision y gastos.fecha son el mismo dia aunque el envio cruce la medianoche (el reloj se lee una sola vez);
 *   - un e-NCF que la DGII vuelve a dar archiva el gasto rechazado anterior; uno que choca con un gasto vivo no pisa nada;
 *   - nada se da por enviado sin numero, y nada pisa una fila que otro toco mientras la DGII respondia.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_gastos_envio_diferido.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/EcfUsuarioException.php';
require_once __DIR__ . '/../src/Utils/Gastos/GastoEnvioReglas.php';
require_once __DIR__ . '/../src/Utils/Gastos/GastoEnvioDiferido.php';

if (!extension_loaded('pdo_sqlite')) {
    echo "  (SALTADA: falta pdo_sqlite; ninguna prueba de esta suite corre)\n";
    wa_fin();
}

// ---------------------------------------------------------------------------
// Utilidades de la suite
// ---------------------------------------------------------------------------

/**
 * PDO de prueba: justo antes de preparar el primer UPDATE de gastos (el reclamo del envio) deja que "otro proceso" haga lo
 * suyo, que es la unica forma de ver el reclamo perdido (0 filas) sin dos procesos de verdad.
 */
class AgPdoCarrera extends PDO
{
    public ?Closure $antesDelPrimerUpdate = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->antesDelPrimerUpdate !== null && stripos(ltrim($query), 'UPDATE gastos') === 0) {
            $hacer = $this->antesDelPrimerUpdate;
            $this->antesDelPrimerUpdate = null;
            $hacer($this);
        }
        return parent::prepare($query, $options);
    }
}

/** Emisor de mentira: cuenta llamadas, recuerda con que lo llamaron y, si se le da $hacer, hace eso en vez de responder. */
final class AgEmisor
{
    public int $llamadas = 0;
    /** @var list<string> */
    public array $fechas = [];
    /** @var list<array<string,mixed>> */
    public array $gastos = [];
    private int $siguiente;

    /** @param (Closure(array,string,int):array)|null $hacer recibe (gasto, fecha, numero) y devuelve la respuesta o lanza */
    public function __construct(private ?Closure $hacer = null, int $primerNumero = 11)
    {
        $this->siguiente = $primerNumero;
    }

    public function __invoke(array $gasto, string $fecha): array
    {
        $this->llamadas++;
        $this->fechas[] = $fecha;
        $this->gastos[] = $gasto;
        $n = $this->siguiente++;
        return $this->hacer !== null ? ($this->hacer)($gasto, $fecha, $n) : self::respuesta($n);
    }

    /** Lo que devuelve ECFEmissionService::emitir. */
    public static function respuesta(int $n, array $cambios = []): array
    {
        return $cambios + [
            'e_ncf' => sprintf('E41%010d', $n),
            'track_id' => 'TRK-' . $n,
            'estado' => 'ACEPTADO',
            'codigo_seguridad' => 'CS' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'fecha_emision_dgii' => '2026-12-12 10:00:03',
            'signed_xml' => '<ECF>firmado ' . $n . '</ECF>',
            'dgii_response' => ['trackId' => 'TRK-' . $n, 'estado' => 'Aceptado'],
        ];
    }
}

/** Reloj de mentira: devuelve $ahora y cuenta cuantas veces lo leyeron (debe ser una por envio). */
final class AgReloj
{
    public int $lecturas = 0;

    public function __construct(public string $ahora = '2026-12-12 10:00:00')
    {
    }

    public function __invoke(): string
    {
        $this->lecturas++;
        return $this->ahora;
    }
}

/** Nombres de columna (en orden) de un CREATE TABLE de db/tenant_schema.sql. */
function ag_columnas_del_esquema(string $sql, string $tabla): array
{
    if (preg_match('/CREATE TABLE IF NOT EXISTS ' . preg_quote($tabla, '/') . ' \((.*?)\)\s*ENGINE=/s', $sql, $m) !== 1) {
        return [];
    }
    $columnas = [];
    foreach (preg_split('/\R/', $m[1]) ?: [] as $linea) {
        if (preg_match('/^  ([a-z_][a-z0-9_]*)\s/i', $linea, $c) === 1
            && !in_array(strtoupper($c[1]), ['PRIMARY', 'UNIQUE', 'KEY', 'CONSTRAINT', 'FOREIGN', 'INDEX'], true)) {
            $columnas[] = $c[1];
        }
    }
    return $columnas;
}

/** @return array{gastos: list<string>, gasto_items: list<string>} */
function ag_esquema(): array
{
    static $esquema = null;
    if ($esquema === null) {
        $sql = (string) file_get_contents(__DIR__ . '/../db/tenant_schema.sql');
        $esquema = [
            'gastos' => ag_columnas_del_esquema($sql, 'gastos'),
            'gasto_items' => ag_columnas_del_esquema($sql, 'gasto_items'),
        ];
    }
    return $esquema;
}

/** Una base en memoria nueva: gastos (con la clave unica proveedor+numero de la real) y gasto_items. */
function ag_base(): AgPdoCarrera
{
    $pdo = new AgPdoCarrera('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $columnas = static fn (array $nombres): string => implode(', ', array_map(
        static fn (string $n): string => $n === 'id' ? '"id" INTEGER PRIMARY KEY AUTOINCREMENT' : '"' . $n . '"',
        $nombres
    ));
    $esquema = ag_esquema();
    $pdo->exec('CREATE TABLE gastos (' . $columnas($esquema['gastos']) . ', UNIQUE ("rnc_proveedor", "ncf"))');
    $pdo->exec('CREATE TABLE gasto_items (' . $columnas($esquema['gasto_items']) . ')');
    return $pdo;
}

/** Inserta un gasto (por defecto un E41 «Por emitir» del 2026-12-01 con $lineas lineas) y devuelve su id. */
function ag_sembrar(PDO $pdo, array $cambios = [], int $lineas = 2): int
{
    $g = $cambios + [
        'categoria' => 'facturas_proveedores', 'tipo_gasto' => 'E41', 'tipo_bienes_servicios' => '02', 'ncf' => null,
        'rnc_proveedor' => '131793916', 'nombre_proveedor' => 'Proveedor de prueba', 'fecha' => '2026-12-01',
        'subtotal' => 1000, 'itbis' => 180, 'total' => 1180, 'es_auto_emision' => 1, 'ambiente' => 'ecf',
        'estado_dgii' => 'PENDIENTE_EMISION', 'track_id' => null, 'codigo_seguridad' => null, 'fecha_emision_dgii' => null,
        'xml_firmado' => null, 'respuesta_dgii' => null, 'secuencia_utilizada' => null, 'user_id' => 1,
    ];
    $nombres = array_keys($g);
    $pdo->prepare('INSERT INTO gastos ("' . implode('", "', $nombres) . '") VALUES (:' . implode(', :', $nombres) . ')')
        ->execute(array_combine(array_map(static fn (string $n): string => ':' . $n, $nombres), array_values($g)));
    $id = (int) $pdo->lastInsertId();
    $montos = [[600, 108], [400, 72]];
    for ($i = 0; $i < $lineas; $i++) {
        [$base, $itbis] = $montos[$i % 2];
        $pdo->prepare('INSERT INTO gasto_items (gasto_id, description, amount, quantity, subtotal, itbis_amount, indicador_facturacion, indicador_bien_servicio, unidad_medida)
                       VALUES (:g, :d, :a, 1, :s, :i, 1, 2, :u)')
            ->execute([':g' => $id, ':d' => 'Servicio de prueba ' . ($i + 1), ':a' => $base, ':s' => $base, ':i' => $itbis, ':u' => '43']);
    }
    return $id;
}

function ag_fila(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM gastos WHERE id = :id');
    $st->execute([':id' => $id]);
    $fila = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($fila) ? $fila : null;
}

/** Envia con el error_log desviado: [resultado, texto del log]. Un servicio que lance cuenta como fallo de la prueba. */
function ag_enviar(GastoEnvioDiferido $servicio, int $id, ?string $ambiente = 'ecf', bool $habilitado = true): array
{
    [$r, $excepcion, $log] = wa_con_log(static fn (): array => $servicio->enviar($id, $ambiente, $habilitado));
    if ($excepcion !== null) {
        wa_chk('enviar no debia lanzar (lanzo ' . get_class($excepcion) . ': ' . $excepcion->getMessage() . ')', false);
        return [['ok' => false, 'http' => 0, 'mensaje' => '', 'detalle' => null, 'intento' => false], $log];
    }
    return [$r, $log];
}

/** Un servicio sobre una base nueva con un gasto «Por emitir»: [pdo, id, emisor, reloj, servicio]. */
function ag_armar(?Closure $hacer = null, array $gasto = [], string $ahora = '2026-12-12 10:00:00'): array
{
    $pdo = ag_base();
    $id = ag_sembrar($pdo, $gasto);
    $emisor = new AgEmisor($hacer);
    $reloj = new AgReloj($ahora);
    return [$pdo, $id, $emisor, $reloj, new GastoEnvioDiferido($pdo, $emisor, $reloj)];
}

// ---------------------------------------------------------------------------
echo "\nA) El esquema: cada columna que el servicio usa existe en db/tenant_schema.sql\n";
$esquema = ag_esquema();
$usadas = ['id', 'tipo_gasto', 'rnc_proveedor', 'ncf', 'ambiente', 'estado_dgii', 'track_id', 'codigo_seguridad',
    'fecha_emision_dgii', 'xml_firmado', 'respuesta_dgii', 'fecha', 'tipo_pago', 'fecha_limite_pago'];
$faltan = array_values(array_diff($usadas, $esquema['gastos']));
wa_chk('se leyo el CREATE TABLE gastos del esquema (' . count($esquema['gastos']) . ' columnas)', count($esquema['gastos']) >= 20, $esquema['gastos']);
wa_chk('gastos tiene cada columna que el servicio lee o escribe', $faltan === [], $faltan);
wa_chk('gasto_items tiene id y gasto_id (las lineas que se le pasan al emisor)', in_array('id', $esquema['gasto_items'], true) && in_array('gasto_id', $esquema['gasto_items'], true), $esquema['gasto_items']);

// ---------------------------------------------------------------------------
echo "\nB) Camino feliz\n";
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
[$r, $log] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('el envio de un E41 «Por emitir» sale ok', ($r['ok'] ?? null) === true, $r);
wa_chk('el emisor corrio una sola vez', $emisor->llamadas === 1, $emisor->llamadas);
wa_chk('el emisor recibio la fecha del reloj (el dia del envio) y no la del gasto', $emisor->fechas === ['2026-12-12'], $emisor->fechas);
wa_chk('el emisor recibio el gasto con sus 2 lineas',
    ($emisor->gastos[0]['tipo_gasto'] ?? null) === 'E41' && count($emisor->gastos[0]['items'] ?? []) === 2
    && ($emisor->gastos[0]['items'][0]['description'] ?? null) === 'Servicio de prueba 1', $emisor->gastos[0] ?? null);
wa_chk('el reloj se leyo una sola vez', $reloj->lecturas === 1, $reloj->lecturas);
wa_chk('la fila queda con el e-NCF, el trackId, el codigo de seguridad y el XML firmado',
    $fila['ncf'] === 'E410000000011' && $fila['track_id'] === 'TRK-11' && $fila['codigo_seguridad'] === 'CS0011'
    && $fila['xml_firmado'] === '<ECF>firmado 11</ECF>' && $fila['fecha_emision_dgii'] === '2026-12-12 10:00:03', $fila);
wa_chk('estado_dgii es el que dio el emisor', $fila['estado_dgii'] === 'ACEPTADO', $fila['estado_dgii']);
wa_chk('respuesta_dgii es el JSON de dgii_response', $fila['respuesta_dgii'] === json_encode(['trackId' => 'TRK-11', 'estado' => 'Aceptado']), $fila['respuesta_dgii']);
wa_chk('gastos.fecha pasa al dia del envio (antes era otro)', $fila['fecha'] === '2026-12-12', $fila['fecha']);
wa_chk('el gasto devuelto trae lo cerrado y sus lineas',
    ($r['gasto']['ncf'] ?? null) === 'E410000000011' && ($r['gasto']['estado_dgii'] ?? null) === 'ACEPTADO'
    && ($r['gasto']['fecha'] ?? null) === '2026-12-12' && count($r['gasto']['items'] ?? []) === 2, $r['gasto'] ?? null);
wa_chk('un envio sano no escribe nada en el error_log', $log === '', $log);
wa_chk('el cierre confirma su transaccion: no deja ninguna abierta', $pdo->inTransaction() === false);

[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(static fn (array $g, string $f, int $n): array => [
    'e_ncf' => sprintf('E41%010d', $n), 'track_id' => 'TRK-' . $n, 'codigo_seguridad' => 'CS' . $n, 'signed_xml' => '<ECF/>',
]);
[$r, ] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('sin estado en la respuesta del emisor queda ENVIADO', ($r['ok'] ?? null) === true && $fila['estado_dgii'] === 'ENVIADO', $fila['estado_dgii']);
wa_chk('sin dgii_response, respuesta_dgii queda en NULL', $fila['respuesta_dgii'] === null, $fila['respuesta_dgii']);

// ---------------------------------------------------------------------------
echo "\nC) Doble envio (Review Focus 1)\n";
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
ag_enviar($servicio, $id);
$antes = ag_fila($pdo, $id);
[$r, ] = ag_enviar($servicio, $id);
wa_chk('el segundo envio del mismo id da 409 y no es un intento', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 409 && ($r['intento'] ?? null) === false, $r);
wa_chk('el emisor sigue en 1 llamada (la DGII no se vuelve a llamar)', $emisor->llamadas === 1, $emisor->llamadas);
wa_chk('la fila no cambio con el segundo envio', ag_fila($pdo, $id) === $antes);

// ---------------------------------------------------------------------------
echo "\nD) Concurrencia (Review Focus 1)\n";
$anidado = null;
$servicioAnidado = null;
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(function (array $g, string $f, int $n) use (&$anidado, &$servicioAnidado): array {
    $anidado = $servicioAnidado->enviar((int) $g['id'], 'ecf', true);   // el mismo id, mientras la DGII responde
    return AgEmisor::respuesta($n);
});
$servicioAnidado = $servicio;
[$r, ] = ag_enviar($servicio, $id);
wa_chk('un envio del mismo id lanzado mientras el emisor corre da 409 y no es un intento',
    is_array($anidado) && ($anidado['ok'] ?? null) === false && ($anidado['http'] ?? null) === 409 && ($anidado['intento'] ?? null) === false, $anidado);
wa_chk('el emisor corrio una sola vez en total', $emisor->llamadas === 1, $emisor->llamadas);
wa_chk('el envio de afuera termina bien con un solo e-NCF', ($r['ok'] ?? null) === true && ag_fila($pdo, $id)['ncf'] === 'E410000000011', $r);

[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
$marca = GastoEnvioReglas::marcaEnvio('2026-12-12 09:59:00');
$pdo->prepare("UPDATE gastos SET estado_dgii = 'ERROR', respuesta_dgii = :m WHERE id = :id")->execute([':m' => $marca, ':id' => $id]);
$antes = ag_fila($pdo, $id);
[$r, ] = ag_enviar($servicio, $id);
wa_chk('una fila ya reclamada (ERROR con la marca de otro envio) da 409', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 409, $r);
wa_chk('...sin llamar al emisor y sin tocar la fila', $emisor->llamadas === 0 && ag_fila($pdo, $id) === $antes, $emisor->llamadas);

[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
$otraMarca = '{"envio_en_curso":"otro proceso"}';
$pdo->antesDelPrimerUpdate = static function (PDO $p) use ($id, $otraMarca): void {   // otro proceso gana el reclamo entre la lectura y el UPDATE
    $p->prepare("UPDATE gastos SET estado_dgii = 'ERROR', respuesta_dgii = :m WHERE id = :id")->execute([':m' => $otraMarca, ':id' => $id]);
};
[$r, ] = ag_enviar($servicio, $id);
wa_chk('si otro proceso gana el reclamo (0 filas) responde 409 y no es un intento',
    ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 409 && ($r['intento'] ?? null) === false, $r);
wa_chk('...dice que ya se esta enviando o ya se envio', stripos((string) ($r['mensaje'] ?? ''), 'enviando') !== false, $r['mensaje'] ?? null);
wa_chk('...y el emisor no corrio', $emisor->llamadas === 0, $emisor->llamadas);
wa_chk('...la fila sigue siendo la del otro proceso (no la pisamos)', ag_fila($pdo, $id)['respuesta_dgii'] === $otraMarca && ag_fila($pdo, $id)['estado_dgii'] === 'ERROR', ag_fila($pdo, $id));

// ---------------------------------------------------------------------------
echo "\nE) Una falla que no llego a la DGII vuelve a «Por emitir»\n";
$cuentaFalla = 0;
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(function () use (&$cuentaFalla): array {
    $cuentaFalla++;
    throw new EcfUsuarioException('x', 'Texto llano');
});
[$r, $log] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('EcfUsuarioException → 422 con su texto llano y es un intento',
    ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 422 && ($r['mensaje'] ?? null) === 'Texto llano' && ($r['intento'] ?? null) === true, $r);
wa_chk('el detalle tecnico va aparte, para la bitacora', ($r['detalle'] ?? null) === 'x', $r['detalle'] ?? null);
wa_chk('la fila vuelve a «Por emitir» sin respuesta ni numero y con su fecha de antes',
    $fila['estado_dgii'] === 'PENDIENTE_EMISION' && $fila['respuesta_dgii'] === null && $fila['ncf'] === null && $fila['fecha'] === '2026-12-01', $fila);
wa_chk('queda en el error_log para soporte', stripos($log, 'x') !== false && stripos($log, 'ECF GASTO') !== false, $log);
$sano = new AgEmisor(static fn (array $g, string $f, int $n): array => AgEmisor::respuesta($n, ['estado' => 'ENVIADO']));
[$r, ] = ag_enviar(new GastoEnvioDiferido($pdo, $sano, new AgReloj('2026-12-12 10:05:00')), $id);
wa_chk('un envio posterior con un emisor sano si envia', ($r['ok'] ?? null) === true && $sano->llamadas === 1 && ag_fila($pdo, $id)['ncf'] === 'E410000000011', $r);

// ---------------------------------------------------------------------------
echo "\nF) Una falla dudosa queda en ERROR y no se reenvia\n";
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(static function (): array {
    throw new RuntimeException('timeout');
});
[$r, $log] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('RuntimeException → 502 y es un intento', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 502 && ($r['intento'] ?? null) === true, $r);
wa_chk('el mensaje manda a soporte y no filtra lo tecnico', stripos((string) $r['mensaje'], 'soporte') !== false && stripos((string) $r['mensaje'], 'timeout') === false, $r['mensaje'] ?? null);
wa_chk('el detalle tecnico va aparte', ($r['detalle'] ?? null) === 'timeout', $r['detalle'] ?? null);
wa_chk('la fila queda en ERROR con el texto tecnico en respuesta_dgii',
    $fila['estado_dgii'] === 'ERROR' && (json_decode((string) $fila['respuesta_dgii'], true)['error'] ?? null) === 'timeout' && $fila['ncf'] === null, $fila);
wa_chk('el texto tecnico queda en el error_log', stripos($log, 'timeout') !== false, $log);
[$r, ] = ag_enviar($servicio, $id);
wa_chk('un envio posterior da 409 y el emisor no vuelve a correr', ($r['http'] ?? null) === 409 && $emisor->llamadas === 1, [$r, $emisor->llamadas]);

// ---------------------------------------------------------------------------
echo "\nG) Medianoche entre el reclamo y el cierre (Review Focus 4)\n";
$relojMedianoche = null;
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(function (array $g, string $f, int $n) use (&$relojMedianoche): array {
    $relojMedianoche->ahora = '2026-12-13 00:00:05';   // la DGII tardo: ya es otro dia cuando responde
    return AgEmisor::respuesta($n);
}, [], '2026-12-12 23:59:59');
$relojMedianoche = $reloj;
[$r, ] = ag_enviar($servicio, $id);
wa_chk('el envio cierra bien', ($r['ok'] ?? null) === true, $r);
wa_chk('el emisor recibio el dia del reclamo (2026-12-12)', $emisor->fechas === ['2026-12-12'], $emisor->fechas);
wa_chk('gastos.fecha queda en el mismo dia que FechaEmision (2026-12-12), no en el de despues', ag_fila($pdo, $id)['fecha'] === '2026-12-12', ag_fila($pdo, $id)['fecha']);
wa_chk('el reloj se leyo una sola vez en todo el envio', $reloj->lecturas === 1, $reloj->lecturas);

// ---------------------------------------------------------------------------
echo "\nH) Un e-NCF que la DGII vuelve a dar archiva el gasto rechazado anterior\n";
foreach (['RECHAZADO', 'NO_ENCONTRADO'] as $estadoViejo) {
    [$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
    $viejo = ag_sembrar($pdo, ['estado_dgii' => $estadoViejo, 'ncf' => 'E410000000011', 'es_auto_emision' => 1]);
    [$r, ] = ag_enviar($servicio, $id);
    $filaViejo = ag_fila($pdo, $viejo);
    wa_chk("con un gasto {$estadoViejo} de ese proveedor y ese numero el envio cierra bien", ($r['ok'] ?? null) === true && ag_fila($pdo, $id)['ncf'] === 'E410000000011', $r);
    wa_chk("...y el anterior queda sin numero y en {$estadoViejo}_ARCHIVADO", $filaViejo['ncf'] === null && $filaViejo['estado_dgii'] === $estadoViejo . '_ARCHIVADO', $filaViejo);
}
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
$deOtro = ag_sembrar($pdo, ['estado_dgii' => 'RECHAZADO', 'ncf' => 'E410000000011', 'rnc_proveedor' => '101010101']);
[$r, ] = ag_enviar($servicio, $id);
wa_chk('el mismo numero de OTRO proveedor no se archiva (la clave unica no choca)',
    ($r['ok'] ?? null) === true && ag_fila($pdo, $deOtro)['ncf'] === 'E410000000011' && ag_fila($pdo, $deOtro)['estado_dgii'] === 'RECHAZADO', ag_fila($pdo, $deOtro));

// ---------------------------------------------------------------------------
echo "\nI) Emitido pero no guardado\n";
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
$vivo = ag_sembrar($pdo, ['estado_dgii' => 'ACEPTADO', 'ncf' => 'E410000000011']);
$vivoAntes = ag_fila($pdo, $vivo);
[$r, $log] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('el e-NCF devuelto choca con un gasto ACEPTADO → 502 y es un intento', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 502 && ($r['intento'] ?? null) === true, $r);
wa_chk('el mensaje trae el e-NCF y manda a soporte', stripos((string) $r['mensaje'], 'E410000000011') !== false && stripos((string) $r['mensaje'], 'soporte') !== false, $r['mensaje'] ?? null);
wa_chk('la fila queda en ERROR con la marca del envio y sin numero',
    $fila['estado_dgii'] === 'ERROR' && $fila['respuesta_dgii'] === GastoEnvioReglas::marcaEnvio('2026-12-12 10:00:00') && $fila['ncf'] === null, $fila);
wa_chk('el gasto vivo con ese numero no se toco', ag_fila($pdo, $vivo) === $vivoAntes, ag_fila($pdo, $vivo));
wa_chk('el choque deshace su transaccion: no deja ninguna abierta', $pdo->inTransaction() === false);
wa_chk('el error_log dice «emitido pero NO guardado: ncf=» con el numero y el trackId',
    str_contains($log, 'emitido pero NO guardado: ncf=E410000000011') && str_contains($log, 'track_id=TRK-11'), $log);

[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(static fn (array $g, string $f, int $n): array => AgEmisor::respuesta($n, ['e_ncf' => '']));
[$r, $log] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('una respuesta del emisor sin numero → 502, jamas «enviado»', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 502 && $fila['estado_dgii'] === 'ERROR' && $fila['ncf'] === null, [$r, $fila]);
wa_chk('...con el texto de soporte y el aviso en el error_log', stripos((string) $r['mensaje'], 'soporte') !== false && str_contains($log, 'emitido pero NO guardado'), [$r['mensaje'] ?? null, $log]);

$tocado = null;
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(function (array $g, string $f, int $n) use (&$tocado): array {
    $tocado->prepare("UPDATE gastos SET respuesta_dgii = 'tocada por otro' WHERE id = :id")->execute([':id' => $g['id']]);   // alguien toca la fila mientras la DGII responde
    return AgEmisor::respuesta($n);
});
$tocado = $pdo;
[$r, $log] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('si alguien toco la fila mientras se enviaba, el cierre no la pisa → 502 con el numero a la vista',
    ($r['http'] ?? null) === 502 && stripos((string) $r['mensaje'], 'E410000000011') !== false && $fila['ncf'] === null && $fila['respuesta_dgii'] === 'tocada por otro', [$r, $fila]);
wa_chk('...y queda el aviso «emitido pero NO guardado» en el error_log', str_contains($log, 'emitido pero NO guardado: ncf=E410000000011'), $log);
wa_chk('...sin dejar una transaccion abierta', $pdo->inTransaction() === false);

// ---------------------------------------------------------------------------
echo "\nJ) Falla que no llego a la DGII, pero la fila ya no es nuestra\n";
$tocado = null;
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(function () use (&$tocado): array {
    $tocado->exec("UPDATE gastos SET respuesta_dgii = 'tocada por otro'");
    throw new EcfUsuarioException('x', 'Texto llano');
});
$tocado = $pdo;
[$r, ] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('solo vuelve a «Por emitir» si la fila sigue con la marca: si no, queda como esta (ERROR) y no se pisa',
    $fila['estado_dgii'] === 'ERROR' && $fila['respuesta_dgii'] === 'tocada por otro', $fila);
wa_chk('...y la respuesta ya no promete «corrige y reintenta»: 502 con soporte (el estado real es ERROR)',
    ($r['http'] ?? null) === 502 && stripos((string) $r['mensaje'], 'soporte') !== false && ($r['intento'] ?? null) === true, $r);

// ---------------------------------------------------------------------------
echo "\nK) Lo que no se puede enviar no llega al emisor ni cambia la fila\n";
$casos = [
    'un E31 recibido (lo emitio el proveedor)' => [['tipo_gasto' => 'E31', 'estado_dgii' => 'REGISTRADO', 'es_auto_emision' => 0, 'ncf' => 'E310000000123'], 'ecf', true, 409],
    'un gasto guardado en otro ambiente' => [['ambiente' => 'certecf'], 'ecf', true, 409],
    'el envio apagado en el servidor' => [[], 'ecf', false, 409],
    'un gasto ya aceptado' => [['estado_dgii' => 'ACEPTADO', 'ncf' => 'E410000000500'], 'ecf', true, 409],
];
foreach ($casos as $nombre => [$gasto, $ambiente, $habilitado, $http]) {
    [$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(null, $gasto);
    $antes = ag_fila($pdo, $id);
    [$r, ] = ag_enviar($servicio, $id, $ambiente, $habilitado);
    wa_chk("{$nombre} → {$http}, sin intento", ($r['ok'] ?? null) === false && ($r['http'] ?? null) === $http && ($r['intento'] ?? null) === false && trim((string) ($r['mensaje'] ?? '')) !== '', $r);
    wa_chk('...el emisor no corrio, el reloj no se leyo y la fila no cambio', $emisor->llamadas === 0 && $reloj->lecturas === 0 && ag_fila($pdo, $id) === $antes, [$emisor->llamadas, $reloj->lecturas]);
}
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
[$r, ] = ag_enviar($servicio, $id + 99);
wa_chk('un id que no existe → 404 y el emisor no corre', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 404 && $emisor->llamadas === 0, $r);

// ---------------------------------------------------------------------------
echo "\nL) Salvaguardas del servicio\n";
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar();
$antes = ag_fila($pdo, $id);
$pdo->beginTransaction();
[, $excepcion, ] = wa_con_log(static fn (): array => $servicio->enviar($id, 'ecf', true));
if ($pdo->inTransaction()) {   // si el servicio no se nego y la cerro por su cuenta, que el fallo sea una prueba y no un cierre abrupto
    $pdo->rollBack();
}
wa_chk('dentro de una transaccion abierta se niega (el reclamo no lo veria nadie hasta el commit)', $excepcion instanceof LogicException, $excepcion === null ? null : get_class($excepcion));
wa_chk('...y no llama al emisor ni toca la fila', $emisor->llamadas === 0 && ag_fila($pdo, $id) === $antes);

[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(null, [], '12-12-2026 10:00:00');
$antes = ag_fila($pdo, $id);
[$r, ] = ag_enviar($servicio, $id);
wa_chk('una hora ilegible del reloj → 500 sin intento, antes de reclamar',
    ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 500 && ($r['intento'] ?? null) === false && $emisor->llamadas === 0 && ag_fila($pdo, $id) === $antes, $r);
wa_chk('...con un texto que manda a soporte', stripos((string) ($r['mensaje'] ?? ''), 'soporte') !== false, $r['mensaje'] ?? null);

$sinTablas = new AgPdoCarrera('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$emisorMudo = new AgEmisor();
[$r, ] = ag_enviar(new GastoEnvioDiferido($sinTablas, $emisorMudo, new AgReloj()), 1);
wa_chk('si la base falla antes de reclamar → 500 sin intento y sin lanzar', ($r['ok'] ?? null) === false && ($r['http'] ?? null) === 500 && ($r['intento'] ?? null) === false && $emisorMudo->llamadas === 0, $r);
wa_chk('...el mensaje no filtra SQL y el detalle si lo trae', stripos((string) ($r['mensaje'] ?? ''), 'SQLSTATE') === false && stripos((string) ($r['mensaje'] ?? ''), 'soporte') !== false
    && stripos((string) ($r['detalle'] ?? ''), 'no such table') !== false, $r);

// ---------------------------------------------------------------------------
echo "\nCredito) Una compra a credito: el vencimiento no queda antes del dia en que se envia\n";
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(null, ['tipo_pago' => 2, 'fecha_limite_pago' => '2026-12-05'], '2026-12-20 10:00:00');
[$r, ] = ag_enviar($servicio, $id);
$fila = ag_fila($pdo, $id);
wa_chk('vencia el 2026-12-05 y se envia el 2026-12-20: queda venciendo el dia del envio',
    ($r['ok'] ?? null) === true && $fila['fecha_limite_pago'] === '2026-12-20' && ($r['gasto']['fecha_limite_pago'] ?? null) === '2026-12-20', [$r, $fila]);
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(null, ['tipo_pago' => 2, 'fecha_limite_pago' => '2026-12-30'], '2026-12-20 10:00:00');
ag_enviar($servicio, $id);
wa_chk('un vencimiento posterior al envio no cambia', ag_fila($pdo, $id)['fecha_limite_pago'] === '2026-12-30');
[$pdo, $id, $emisor, $reloj, $servicio] = ag_armar(null, ['tipo_pago' => 1, 'fecha_limite_pago' => null], '2026-12-20 10:00:00');
ag_enviar($servicio, $id);
wa_chk('una compra a contado no gana vencimiento', ag_fila($pdo, $id)['fecha_limite_pago'] === null);

wa_fin();
