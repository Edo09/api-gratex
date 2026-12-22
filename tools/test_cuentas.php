<?php
/**
 * test_cuentas.php — Cuentas por cobrar y por pagar (docs/modules/cuentas.md), sin servidor y sin MySQL.
 *
 *   Parte 1 — Reglas puras (src/Utils/Cuentas/CuentaReglas.php): lo que se lee del XML, el monto, el
 *             vencimiento, que documentos valen, el estado, la antiguedad y la validacion de cada cuerpo.
 *
 * Las partes que usan la base necesitan pdo_sqlite; si no esta activo se saltan con aviso:
 *   php -d extension=php_pdo_sqlite.dll tools/test_cuentas.php   (Windows)
 *   php -d extension=pdo_sqlite tools/test_cuentas.php           (Linux)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/cuentas_test_lib.php';
// Lo que el codigo manda al error_log (un fallo provocado a proposito) no va a la salida.
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

require_once __DIR__ . '/../src/Utils/Cuentas/CuentaReglas.php';

// ===========================================================================
// Parte 1 — Reglas puras
// ===========================================================================
echo "== Parte 1: lo que se lee del XML y el monto ==\n";
$x = CuentaReglas::leerXmlEcf(cuentas_xml(11800, ['itbis_retenido' => 540, 'isr_retenido' => 200, 'tipo_pago' => 2, 'fecha_limite' => '15-01-2027']));
wa_chk('neto = MontoTotal - retenciones', $x !== null && $x['neto_c'] === 1106000 && $x['fecha_limite'] === '2027-01-15' && $x['tipo_pago'] === 2, $x);
$y = CuentaReglas::leerXmlEcf(cuentas_xml(3000, ['ncf_modificado' => 'E310000000001']));
wa_chk('sin TipoPago es 0, sin FechaLimitePago null, y NCFModificado se lee', $y !== null && $y['tipo_pago'] === 0 && $y['fecha_limite'] === null
    && $y['ncf_modificado'] === 'E310000000001' && $y['neto_c'] === 300000 && $y['itbis_retenido_c'] === 0, $y);
wa_chk('XML ilegible: null', CuentaReglas::leerXmlEcf('<no') === null && CuentaReglas::leerXmlEcf('') === null);
wa_chk('XML sin MontoTotal: null', CuentaReglas::leerXmlEcf('<ECF><Encabezado><Totales/></Encabezado></ECF>') === null);
wa_chk('un monto fuera de rango hace el XML ilegible', CuentaReglas::leerXmlEcf(cuentas_xml(1.0e20)) === null);
wa_chk('un TipoPago raro es 0 (la columna es TINYINT)', CuentaReglas::leerXmlEcf(cuentas_xml(100, ['tipo_pago' => 999]))['tipo_pago'] === 0);
wa_chk('simple: total - retención - abono', CuentaReglas::montoSimple(1180000, ['retencion_isr' => '500.00', 'abono' => '1000.00']) === 1030000);
wa_chk('simple: sin ajustes, el total; los cargos ya van en el total', CuentaReglas::montoSimple(1180000, []) === 1180000
    && CuentaReglas::montoSimple(1180000, ['cargos_bancarios' => '100.00']) === 1180000);

echo "\n== Parte 1: vencimiento, documentos que valen y clave de compra ==\n";
wa_chk('vence: +30, +dias y límite', [CuentaReglas::vence('2026-12-01', null), CuentaReglas::vence('2026-12-01', null, 15), CuentaReglas::vence('2026-12-01', '2027-02-01', 15)] === ['2026-12-31', '2026-12-16', '2027-02-01']);
wa_chk('vence: un límite ilegible o un plazo 0 caen en +30', [CuentaReglas::vence('2026-12-01', '31-12-2026'), CuentaReglas::vence('2026-12-01', null, 0)] === ['2026-12-31', '2026-12-31']);
foreach (['RECHAZADO', 'RFCE_RECHAZADO', 'NO_ENCONTRADO', 'RFCE_NO_ENCONTRADO', 'ERROR', 'RFCE_ERROR', 'ACEPTADO_ARCHIVADO', 'PENDIENTE_ENVIO', 'ENVIO_INCIERTO'] as $e) {
    wa_chk("venta {$e} no vale", !CuentaReglas::ventaValida($e, false));
}
wa_chk('en vuelo del POS vale', CuentaReglas::ventaValida('PENDIENTE_ENVIO', true) && CuentaReglas::ventaValida('ENVIADO', false));
wa_chk('archivada del POS no vale', !CuentaReglas::ventaValida('RECHAZADO_ARCHIVADO', true) && !CuentaReglas::ventaValida('RECHAZADO', true));
wa_chk('recibido', [CuentaReglas::estadoRecibido('ACEPTADO', null), CuentaReglas::estadoRecibido('ERROR_XSD', null), CuentaReglas::estadoRecibido('RECHAZADO', 'RECHAZADO')] === ['vale', 'invalido', 'rechazado_por_la_empresa']);
wa_chk('recibido: el rechazo comercial manda aunque el estado sea ACEPTADO; la firma mala es invalido',
    CuentaReglas::estadoRecibido('ACEPTADO', 'RECHAZADO') === 'rechazado_por_la_empresa' && CuentaReglas::estadoRecibido('RECHAZADO', null) === 'invalido'
    && CuentaReglas::estadoRecibido('ERROR_FIRMA', 'ACEPTADO') === 'invalido' && CuentaReglas::estadoRecibido('RECIBIDO', null) === 'vale');
wa_chk('clave de compra sin guiones y en mayúsculas', CuentaReglas::claveCompra('1-01-02345-6', ' e310000000001 ') === '101023456|E310000000001');
wa_chk('sin RNC o sin NCF no hay clave', CuentaReglas::claveCompra('', 'E31') === null && CuentaReglas::claveCompra('101', null) === null
    && CuentaReglas::claveCompra(null, 'E31') === null && CuentaReglas::claveCompra('101', '  ') === null);

echo "\n== Parte 1: estado y antigüedad ==\n";
$e = fn($a, $m, $ab, $v) => CuentaReglas::estado($a, $m, $ab, $v, '2026-12-22');
wa_chk('estados', [$e(false, 100, 0, '2026-12-22'), $e(false, 100, 0, '2026-12-21'), $e(false, 100, 50, '2026-12-21'), $e(false, 100, 50, '2027-01-01'), $e(false, 100, 100, '2026-01-01'), $e(true, 100, 0, '2027-01-01')] === ['Pendiente', 'Vencida', 'Vencida', 'Parcial', 'Saldada', 'Anulada']);
wa_chk('tramos', array_map(fn($v) => CuentaReglas::tramo($v, '2026-12-22'), ['2026-12-22', '2026-11-22', '2026-11-21', '2026-10-22', '2026-09-22']) === ['vigente', 'd1_30', 'd31_60', 'd61_90', 'd90_mas']);
wa_chk('tramos: mañana es vigente y ayer ya cuenta', CuentaReglas::tramo('2026-12-23', '2026-12-22') === 'vigente' && CuentaReglas::tramo('2026-12-21', '2026-12-22') === 'd1_30');

echo "\n== Parte 1: cuerpos ==\n";
$ok = ['monto' => 100, 'fecha' => '2026-12-22', 'metodo' => 'retencion'];
$r = CuentaReglas::validarAbono((object) $ok, '2026-12-22');
wa_chk('abono válido; sin fecha usa hoy', $r[0] === 'success' && $r[1]['monto_c'] === 10000 && $r[1]['clave'] === null
    && CuentaReglas::validarAbono((object) ['monto' => 100, 'metodo' => 'efectivo'], '2026-12-22')[1]['fecha'] === '2026-12-22', $r);
foreach ([['monto' => ''], ['monto' => '10.999'], ['monto' => 0], ['monto' => -1], ['fecha' => '2026-12-23'], ['fecha' => '2026-02-30'], ['metodo' => 'bitcoin'], ['idempotency_key' => 'x'], ['observaciones' => str_repeat('a', 256)]] as $mal) {
    wa_chk('abono mal: ' . json_encode($mal), CuentaReglas::validarAbono((object) array_merge($ok, $mal), '2026-12-22')[0] === 'error');
}
wa_chk('saldo por cobrar pide cliente y por pagar proveedor', CuentaReglas::validarSaldo('cobrar', (object) ['monto' => 1, 'fecha_vencimiento' => '2026-12-05'], '2026-12-22')[1] === 'Elige un cliente.'
    && CuentaReglas::validarSaldo('pagar', (object) ['monto' => 1, 'fecha_vencimiento' => '2026-12-05'], '2026-12-22')[1] === 'Elige un proveedor.');
$s = CuentaReglas::validarSaldo('pagar', (object) ['proveedor_id' => 3, 'monto' => '250.50', 'fecha_vencimiento' => '2026-12-05'], '2026-12-22');
wa_chk('saldo: documento «Saldo inicial» y fecha de hoy por defecto', $s === ['success', ['tercero_id' => 3, 'monto_c' => 25050, 'fecha' => '2026-12-22',
    'fecha_vencimiento' => '2026-12-05', 'documento' => 'Saldo inicial', 'clave' => null]], $s);
foreach ([['fecha_vencimiento' => ''], ['fecha_vencimiento' => '05-12-2026'], ['fecha' => '2026-12-23'], ['documento' => str_repeat('d', 41)], ['monto' => null]] as $mal) {
    wa_chk('saldo mal: ' . json_encode($mal), CuentaReglas::validarSaldo('cobrar', (object) array_merge(['client_id' => 1, 'monto' => 10, 'fecha_vencimiento' => '2026-12-05'], $mal), '2026-12-22')[0] === 'error');
}
wa_chk('arranque futuro no', CuentaReglas::validarArranque((object) ['fecha_arranque' => '2026-12-23'], '2026-12-22')[0] === 'error');
wa_chk('arranque: hoy y el pasado sí; vacío no', CuentaReglas::validarArranque((object) ['fecha_arranque' => '2026-12-22'], '2026-12-22') === ['success', ['fecha_arranque' => '2026-12-22']]
    && CuentaReglas::validarArranque((object) ['fecha_arranque' => '2026-01-01'], '2026-12-22')[0] === 'success'
    && CuentaReglas::validarArranque((object) [], '2026-12-22')[0] === 'error');
$f = CuentaReglas::validarFiltros([]);
wa_chk('filtros por defecto: abiertas, página 1', $f === ['success', ['query' => null, 'estado' => 'abiertas', 'page' => 1, 'pageSize' => 10, 'offset' => 0]], $f);
wa_chk('filtros: estados sin importar mayúsculas y «todas»; un estado raro es 422',
    CuentaReglas::validarFiltros(['estado' => 'vencida'])[1]['estado'] === 'Vencida' && CuentaReglas::validarFiltros(['estado' => 'TODAS'])[1]['estado'] === 'todas'
    && CuentaReglas::validarFiltros(['estado' => 'Cancelado'])[0] === 'error');

$antes = ['tipo_pago' => 2, 'monto_c' => 100000, 'retencion_c' => 0, 'abono_doc_c' => 0];
$p = fn(array $c, int $ab, bool $compra = false) => CuentaReglas::problemaCambio($antes, array_merge($antes, $c), $ab, $compra);
wa_chk('con abonos: ni contado, ni bajar de lo abonado, ni tocar retención', str_contains((string) $p(['tipo_pago' => 1], 1), 'contado') && str_contains((string) $p(['monto_c' => 30000], 40000), 'abonado') && str_contains((string) $p(['retencion_c' => 100], 1), 'retención'));
wa_chk('monto igual a lo abonado sí; sin abonos todo sí', $p(['monto_c' => 40000], 40000) === null && $p(['tipo_pago' => 1], 0) === null && $p(['abono_doc_c' => 5], 0) === null);
wa_chk('el mensaje nombra la factura en Por cobrar o la compra en Por pagar', str_contains((string) $p(['tipo_pago' => 1], 1), 'factura') && str_contains((string) $p(['tipo_pago' => 1], 1), 'Por cobrar')
    && str_contains((string) $p(['tipo_pago' => 1], 1, true), 'compra') && str_contains((string) $p(['tipo_pago' => 1], 1, true), 'Por pagar'));

if (!extension_loaded('pdo_sqlite')) {
    echo "\n(SALTADA: las partes con base — pdo_sqlite no esta activo; corre con -d extension=pdo_sqlite)\n";
    wa_fin();
}

require_once __DIR__ . '/../src/Utils/Cuentas/CuentaSincronizador.php';

// ===========================================================================
// Ayudas de las partes con base
// ===========================================================================
const CC_AHORA = '2026-12-22 10:00:00';

/** Base con la fecha de arranque puesta. */
function cc_base(string $arranque = '2026-12-01', ?PDO $pdo = null): PDO
{
    $db = cuentas_base($pdo);
    cuentas_insertar($db, 'cuentas_config', ['id' => 1, 'fecha_arranque' => $arranque, 'updated_at' => CC_AHORA]);
    return $db;
}

function cc_sincro(PDO $db): CuentaSincronizador
{
    return new CuentaSincronizador($db, 'ecf', static fn(): string => CC_AHORA);
}

function cc_cliente(PDO $db): int
{
    return cuentas_insertar($db, 'clients', ['email' => 'a@b.do', 'client_name' => 'Ana', 'company_name' => 'ACME SRL',
        'razon_social' => 'ACME Dominicana SRL', 'rnc' => '101010101', 'phone_number' => '8095550000']);
}

/** Una factura simple a credito (B01). */
function cc_simple(PDO $db, array $cambios = []): int
{
    static $n = 0;
    $n++;
    return cuentas_factura($db, array_merge(['tipo_ecf' => null, 'e_ncf' => null, 'ambiente_dgii' => null, 'estado_dgii' => 'PENDIENTE',
        'xml_firmado' => null, 'NCF' => sprintf('B01%08d', $n), 'total' => '5000.00', 'client_name' => 'Pérez'], $cambios));
}

/** La cuenta de un documento ($columna: factura_id, gasto_id o recibido_id) o null. */
function cc_cuenta(PDO $db, string $columna, int $id): ?array
{
    $filas = cuentas_filas($db, 'cuentas', "{$columna} = {$id}");
    return $filas[0] ?? null;
}

function cc_c(?array $fila, string $col): ?int
{
    return $fila === null ? null : CobroReglas::centavosDb($fila[$col]);
}

/** Un abono puesto a mano en la base, como los que deja el modelo (manual) o las notas (automatico). */
function cc_abono(PDO $db, int $cuentaId, string $monto, array $cambios = []): int
{
    $id = cuentas_insertar($db, 'cuenta_abonos', array_merge(['cuenta_id' => $cuentaId, 'monto' => $monto, 'fecha' => '2026-12-10',
        'metodo' => 'efectivo', 'automatico' => 0, 'created_at' => CC_AHORA], $cambios));
    $db->exec("UPDATE cuentas SET abonado = (SELECT COALESCE(SUM(monto), 0) FROM cuenta_abonos WHERE cuenta_id = {$cuentaId} AND anulado_at IS NULL) WHERE id = {$cuentaId}");
    return $id;
}

// ===========================================================================
// Parte 2 — Sincronizacion por cobrar
// ===========================================================================
echo "\n== Parte 2: sincronización por cobrar ==\n";
$db = cuentas_base();
cuentas_factura($db);
cc_sincro($db)->sincronizar();
wa_chk('sin fecha de arranque no crea cuentas', cuentas_filas($db) === []);

$db = cc_base();
$cli = cc_cliente($db);
$e31 = cuentas_factura($db, ['client_id' => $cli, 'client_name' => 'ACME', 'e_ncf' => 'E310000000001',
    'xml_firmado' => cuentas_xml(11800, ['isr_retenido' => 500, 'tipo_pago' => 2, 'fecha_limite' => '15-01-2027'])]);
$simple = cc_simple($db);
cuentas_insertar($db, 'factura_ajustes', ['factura_id' => $simple, 'concepto' => 'retencion_isr', 'monto' => '250.00']);
cuentas_insertar($db, 'factura_ajustes', ['factura_id' => $simple, 'concepto' => 'abono', 'monto' => '1000.00']);
cuentas_factura($db, ['tipo_pago' => 1]);
cuentas_factura($db, ['estado_dgii' => 'RECHAZADO']);
cuentas_factura($db, ['ambiente_dgii' => 'certecf']);
cuentas_factura($db, ['date' => '2026-11-30 23:59:59']);
cuentas_factura($db, ['tipo_ecf' => '34', 'e_ncf' => 'E340000000001']);
cc_sincro($db)->sincronizar();
$todas = cuentas_filas($db);
$a = cc_cuenta($db, 'factura_id', $e31);
$b = cc_cuenta($db, 'factura_id', $simple);
wa_chk('dos cuentas: el e-CF y la simple (ni contado, ni rechazada, ni certecf, ni antes del arranque, ni E34)', count($todas) === 2 && $a !== null && $b !== null, $todas);
wa_chk('e-CF: neto del XML, FechaLimitePago y los datos de la ficha', cc_c($a, 'monto') === 1130000 && $a['fecha_vencimiento'] === '2027-01-15' && $a['fecha'] === '2026-12-05'
    && (int) $a['client_id'] === $cli && $a['tercero_nombre'] === 'ACME Dominicana SRL' && $a['tercero_rnc'] === '101010101'
    && $a['documento'] === 'E310000000001' && $a['tipo_documento'] === 'E31' && $a['tipo'] === 'cobrar' && $a['origen'] === 'factura' && $a['clave_compra'] === null, $a);
wa_chk('simple: total − retención − abono y vence a los 30 días', cc_c($b, 'monto') === 375000 && $b['fecha_vencimiento'] === '2027-01-04'
    && str_starts_with($b['documento'], 'B01') && $b['tipo_documento'] === 'Factura' && $b['tercero_nombre'] === 'Pérez' && $b['client_id'] === null, $b);
cc_sincro($db)->sincronizar();
wa_chk('repetir no duplica ni reescribe', cuentas_filas($db) === $todas, cuentas_filas($db));

$db->exec("UPDATE facturas SET estado_dgii = 'RECHAZADO' WHERE id = {$e31}");
cc_sincro($db)->sincronizar();
$a = cc_cuenta($db, 'factura_id', $e31);
wa_chk('el e-CF pasa a RECHAZADO: anulada con motivo', $a['anulada_at'] !== null && str_contains((string) $a['anulada_motivo'], 'DGII'), $a);
$db->exec("UPDATE facturas SET estado_dgii = 'ACEPTADO' WHERE id = {$e31}");
cc_sincro($db)->sincronizar();
$a = cc_cuenta($db, 'factura_id', $e31);
wa_chk('vuelve a ACEPTADO: revive', $a['anulada_at'] === null && $a['anulada_motivo'] === null && cc_c($a, 'monto') === 1130000, $a);

$db = cc_base();
$vieja = cuentas_factura($db, ['e_ncf' => 'E310000000002']);
cc_sincro($db)->sincronizar();
$db->exec("UPDATE facturas SET estado_dgii = 'RECHAZADO_ARCHIVADO', e_ncf = NULL WHERE id = {$vieja}");
$nueva = cuentas_factura($db, ['e_ncf' => 'E310000000002']);
cc_sincro($db)->sincronizar();
$abiertas = cuentas_filas($db, 'cuentas', 'anulada_at IS NULL');
wa_chk('reenvío: una sola cuenta abierta, la de la fila nueva', count($abiertas) === 1 && (int) $abiertas[0]['factura_id'] === $nueva, cuentas_filas($db));

$db = cc_base();
$s1 = cc_simple($db);
$s2 = cc_simple($db);
cc_sincro($db)->sincronizar();
$idS2 = (int) cc_cuenta($db, 'factura_id', $s2)['id'];
cc_abono($db, $idS2, '100.00', ['anulado_at' => CC_AHORA, 'motivo_anulacion' => 'error']);
$db->exec("DELETE FROM facturas WHERE id IN ({$s1}, {$s2})");
cc_sincro($db)->sincronizar();
$quedan = cuentas_filas($db);
wa_chk('simple borrada: sin abonos se borra; con un abono anulado queda anulada', count($quedan) === 1 && (int) $quedan[0]['id'] === $idS2
    && $quedan[0]['anulada_at'] !== null && $quedan[0]['factura_id'] === null, $quedan);

$db = cc_base();
$s1 = cc_simple($db);
$s2 = cc_simple($db);
cc_sincro($db)->sincronizar();
$db->exec("UPDATE facturas SET tipo_pago = 1 WHERE id = {$s1}");
$db->exec("UPDATE facturas SET total = '9000.00', dias_credito = 15 WHERE id = {$s2}");
cc_sincro($db)->sincronizar();
$b = cc_cuenta($db, 'factura_id', $s2);
wa_chk('pasa a contado sin abonos: la cuenta se borra', cc_cuenta($db, 'factura_id', $s1) === null && count(cuentas_filas($db)) === 1);
wa_chk('cambian total y plazo: se actualizan monto y vencimiento', cc_c($b, 'monto') === 900000 && $b['fecha_vencimiento'] === '2026-12-20', $b);
$db->exec("UPDATE facturas SET total = '8000.00' WHERE id = {$s2}");
cc_sincro($db)->revisarCuenta((int) $b['id']);
wa_chk('revisarCuenta pone al día esa cuenta', cc_c(cc_cuenta($db, 'factura_id', $s2), 'monto') === 800000);
$db->exec("DELETE FROM facturas WHERE id = {$s2}");
cc_sincro($db)->revisarCuenta((int) $b['id']);
wa_chk('revisarCuenta borra la de un documento borrado sin abonos', cuentas_filas($db) === []);

$db = cc_base();
$cli = cc_cliente($db);
$f = cuentas_factura($db, ['client_id' => $cli, 'client_name' => 'ACME']);
cc_sincro($db)->sincronizar();
$db->exec("DELETE FROM clients WHERE id = {$cli}");
cc_sincro($db)->sincronizar();
$a = cc_cuenta($db, 'factura_id', $f);
wa_chk('cliente borrado (Review Focus 2): sin error, client_id NULL y el nombre de la factura', $a !== null && $a['client_id'] === null && $a['tercero_nombre'] === 'ACME'
    && $a['tercero_rnc'] === null && $a['anulada_at'] === null, $a);

$db = cc_base();
$pos = cuentas_factura($db, ['estado_dgii' => 'PENDIENTE_ENVIO', 'pos_idempotency_key' => '11111111-1111-4111-8111-111111111111']);
$web = cuentas_factura($db, ['estado_dgii' => 'PENDIENTE_ENVIO']);
cc_sincro($db)->sincronizar();
wa_chk('en vuelo: la venta del POS tiene cuenta y la otra no', cc_cuenta($db, 'factura_id', $pos) !== null && cc_cuenta($db, 'factura_id', $web) === null);

$db = cc_base();
$e = cuentas_factura($db, ['e_ncf' => 'E310000000003']);
cc_sincro($db)->sincronizar();
$idA = (int) cc_cuenta($db, 'factura_id', $e)['id'];
$auto = cc_abono($db, $idA, '100.00', ['metodo' => 'nota_credito', 'automatico' => 1, 'nota_ref' => 'factura:999', 'nota_ncf' => 'E340000000009']);
$manual = cc_abono($db, $idA, '200.00');
$db->exec("UPDATE facturas SET estado_dgii = 'ERROR' WHERE id = {$e}");
cc_sincro($db)->sincronizar();
$ab = cuentas_filas($db, 'cuenta_abonos', "id = {$auto}")[0];
$ma = cuentas_filas($db, 'cuenta_abonos', "id = {$manual}")[0];
wa_chk('anular la cuenta anula sus automáticos (nota_ref NULL) y no los manuales', $ab['anulado_at'] !== null && $ab['nota_ref'] === null && $ab['nota_ncf'] === 'E340000000009'
    && $ma['anulado_at'] === null && cc_c(cc_cuenta($db, 'factura_id', $e), 'abonado') === 20000, [$ab, $ma]);
$db = cc_base();
$e = cuentas_factura($db);
cc_sincro($db)->sincronizar();
cc_abono($db, (int) cc_cuenta($db, 'factura_id', $e)['id'], '100.00', ['metodo' => 'nota_credito', 'automatico' => 1, 'nota_ref' => 'factura:998']);
$db->exec("UPDATE facturas SET tipo_pago = 1 WHERE id = {$e}");
cc_sincro($db)->sincronizar();
wa_chk('solo con automáticos se borra junto con ellos', cuentas_filas($db) === [] && cuentas_filas($db, 'cuenta_abonos') === []);

$db = cc_base();
$db->exec('DROP TABLE factura_ajustes');
$s = cc_simple($db);
cc_sincro($db)->sincronizar();
wa_chk('una base sin factura_ajustes: la simple se cobra por su total', cc_c(cc_cuenta($db, 'factura_id', $s), 'monto') === 500000);

/** Otra sesion crea la misma cuenta justo antes de que esta empiece a insertarla. */
class CcPdoCarrera extends PDO
{
    public ?Closure $antesDeEscribir = null;

    public function beginTransaction(): bool
    {
        if ($this->antesDeEscribir !== null) {
            $hacer = $this->antesDeEscribir;
            $this->antesDeEscribir = null;
            $hacer($this);
        }
        return parent::beginTransaction();
    }
}

$db = cc_base('2026-12-01', new CcPdoCarrera('sqlite::memory:'));
$f = cuentas_factura($db);
$db->antesDeEscribir = static function (PDO $db) use ($f): void {
    cuentas_insertar($db, 'cuentas', ['tipo' => 'cobrar', 'origen' => 'factura', 'factura_id' => $f, 'tercero_nombre' => 'ACME SRL',
        'documento' => 'E31', 'tipo_documento' => 'E31', 'fecha' => '2026-12-05', 'fecha_vencimiento' => '2027-01-04', 'monto' => '11800.00',
        'created_at' => CC_AHORA, 'updated_at' => CC_AHORA]);
};
cc_sincro($db)->sincronizar();
wa_chk('dos sesiones a la vez: sin error y una sola cuenta', $db->antesDeEscribir === null && count(cuentas_filas($db)) === 1, cuentas_filas($db));

// ===========================================================================
// Parte 3 — Sincronizacion por pagar (compras y e-CF recibidos)
// ===========================================================================
echo "\n== Parte 3: sincronización por pagar ==\n";

/** Una compra E31 a credito de Suplidora X por 2,360.00, con el RNC escrito con guiones. */
function cc_compra(PDO $db, array $cambios = []): int
{
    return cuentas_gasto($db, array_merge(['ncf' => 'E310000000009', 'rnc_proveedor' => '1-01-02345-6'], $cambios));
}

/** El e-CF recibido de la compra de cc_compra: a credito, con 360 de ITBIS retenido y limite 10-01-2027. */
function cc_recibido_de_compra(PDO $db, array $cambios = []): int
{
    return cuentas_recibido($db, array_merge(['e_ncf' => 'E310000000009', 'rnc_emisor' => '101023456',
        'xml_firmado' => cuentas_xml(2360, ['itbis_retenido' => 360, 'tipo_pago' => 2, 'fecha_limite' => '10-01-2027'])], $cambios));
}

/** Las cuentas por pagar. */
function cc_por_pagar(PDO $db): array
{
    return cuentas_filas($db, 'cuentas', "tipo = 'pagar'");
}

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
$c = cc_cuenta($db, 'gasto_id', $g);
wa_chk('compra a crédito: cuenta por pagar, vence a los 30 días y clave RNC|NCF', $c !== null && $c['tipo'] === 'pagar' && $c['origen'] === 'gasto'
    && cc_c($c, 'monto') === 236000 && $c['fecha'] === '2026-12-05' && $c['fecha_vencimiento'] === '2027-01-04' && $c['clave_compra'] === '101023456|E310000000009'
    && $c['tercero_rnc'] === '101023456' && $c['tercero_nombre'] === 'Suplidora X' && $c['documento'] === 'E310000000009' && $c['tipo_documento'] === 'E31', $c);
$foto = cc_por_pagar($db);
cc_sincro($db)->sincronizar();
wa_chk('repetir no reescribe', cc_por_pagar($db) === $foto, cc_por_pagar($db));

$db = cc_base();
cc_compra($db, ['categoria' => 'gastos_menores', 'tipo_gasto' => 'E43', 'ncf' => 'E430000000001']);
cc_compra($db, ['tipo_pago' => 1, 'ncf' => 'E310000000011']);
cc_compra($db, ['tipo_gasto' => 'E34', 'ncf' => 'E340000000001']);
cc_compra($db, ['estado_dgii' => 'RECHAZADO_ARCHIVADO', 'ncf' => 'E410000000001', 'tipo_gasto' => 'E41']);
cc_compra($db, ['ambiente' => 'certecf', 'ncf' => 'E310000000012']);
cc_compra($db, ['fecha' => '2026-11-30', 'ncf' => 'E310000000013']);
cc_sincro($db)->sincronizar();
wa_chk('gasto menor, contado, E34, archivada, certecf o anterior al arranque: ninguna', cc_por_pagar($db) === [], cc_por_pagar($db));

$db = cc_base();
$g1 = cc_compra($db);
cc_compra($db, ['rnc_proveedor' => '101023456']);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('la misma compra escrita con y sin guiones sale una vez', count($c) === 1 && (int) $c[0]['gasto_id'] === $g1, $c);

$db = cc_base();
$g = cc_compra($db, ['tipo_gasto' => 'E41', 'ncf' => null, 'es_auto_emision' => 1, 'estado_dgii' => 'PENDIENTE_EMISION']);
cc_sincro($db)->sincronizar();
$c = cc_cuenta($db, 'gasto_id', $g);
wa_chk('E41 «Por emitir» a crédito: cuenta sin clave', $c !== null && $c['documento'] === 'Por emitir' && $c['clave_compra'] === null, $c);

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
$antes = cc_cuenta($db, 'gasto_id', $g);
cc_abono($db, (int) $antes['id'], '500.00');
$r = cc_recibido_de_compra($db);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('llega el recibido: la misma cuenta pasa a él y conserva el abono', count($c) === 1 && (int) $c[0]['id'] === (int) $antes['id'] && $c[0]['origen'] === 'recibido'
    && (int) $c[0]['recibido_id'] === $r && (int) $c[0]['gasto_id'] === $g && cc_c($c[0], 'monto') === 200000 && $c[0]['fecha_vencimiento'] === '2027-01-10'
    && cc_c($c[0], 'abonado') === 50000 && $c[0]['aviso'] === null, $c);

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
cc_abono($db, (int) cc_cuenta($db, 'gasto_id', $g)['id'], '2200.00');
cc_recibido_de_compra($db);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('el recibido dice menos de lo abonado: aviso con las dos cifras', count($c) === 1 && str_contains((string) $c[0]['aviso'], '2,000.00') && str_contains((string) $c[0]['aviso'], '2,200.00'), $c);

$db = cc_base();
cc_compra($db);
cc_recibido_de_compra($db, ['xml_firmado' => cuentas_xml(2360, ['tipo_pago' => 1])]);
cc_sincro($db)->sincronizar();
wa_chk('recibido de contado sin abonos: sin cuenta, ni la de la compra a crédito', cc_por_pagar($db) === [], cc_por_pagar($db));

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
cc_abono($db, (int) cc_cuenta($db, 'gasto_id', $g)['id'], '100.00');
cc_recibido_de_compra($db, ['xml_firmado' => cuentas_xml(2360, ['tipo_pago' => 1])]);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('recibido de contado con abonos: se conserva con aviso', count($c) === 1 && $c[0]['anulada_at'] === null && $c[0]['origen'] === 'recibido'
    && str_contains((string) $c[0]['aviso'], 'contado') && cc_c($c[0], 'monto') === 236000, $c);

$db = cc_base();
$g = cc_compra($db);
cc_recibido_de_compra($db, ['estado' => 'ERROR_XSD']);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('recibido ERROR_XSD: cuenta la compra', count($c) === 1 && $c[0]['origen'] === 'gasto' && (int) $c[0]['gasto_id'] === $g, $c);

$db = cc_base();
cc_compra($db);
cc_recibido_de_compra($db, ['aprobacion_comercial' => 'RECHAZADO']);
cc_sincro($db)->sincronizar();
wa_chk('rechazado por la empresa: ni el recibido ni la compra', cc_por_pagar($db) === [], cc_por_pagar($db));

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
cc_abono($db, (int) cc_cuenta($db, 'gasto_id', $g)['id'], '100.00');
cc_recibido_de_compra($db, ['aprobacion_comercial' => 'RECHAZADO']);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('rechazado por la empresa con abonos: la cuenta queda anulada', count($c) === 1 && $c[0]['anulada_at'] !== null && str_contains((string) $c[0]['anulada_motivo'], 'rechaz'), $c);

$db = cc_base();
$r = cc_recibido_de_compra($db, ['xml_firmado' => '<no']);
cc_sincro($db)->sincronizar();
$fila = cuentas_filas($db, 'ecf_recibidos', "id = {$r}")[0];
wa_chk('XML ilegible (Review Focus 5): sin cuenta y tipo_pago 0', cc_por_pagar($db) === [] && (int) $fila['tipo_pago'] === 0 && $fila['monto_neto'] === null, $fila);
$db->prepare('UPDATE ecf_recibidos SET xml_firmado = ? WHERE id = ?')->execute([cuentas_xml(2360, ['tipo_pago' => 2]), $r]);
cc_sincro($db)->sincronizar();
wa_chk('el XML solo se lee una vez', cc_por_pagar($db) === [] && (int) cuentas_filas($db, 'ecf_recibidos', "id = {$r}")[0]['tipo_pago'] === 0);

$db = cc_base();
$g = cc_compra($db);
cc_recibido_de_compra($db, ['xml_firmado' => '<no']);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('recibido ilegible con compra a crédito: cuenta la compra', count($c) === 1 && $c[0]['origen'] === 'gasto', $c);

$db = cc_base();
$r = cc_recibido_de_compra($db, ['xml_firmado' => cuentas_xml(2360, ['tipo_pago' => 2])]);
cuentas_recibido($db, ['fecha_emision' => '2026-11-30']);
cc_sincro($db)->sincronizar();
$c = cc_por_pagar($db);
wa_chk('recibido sin compra: su cuenta vence a los 30 días; el anterior al arranque no entra', count($c) === 1 && (int) $c[0]['recibido_id'] === $r && $c[0]['fecha_vencimiento'] === '2027-01-04'
    && $c[0]['tercero_nombre'] === 'Suplidora X' && $c[0]['tipo_documento'] === 'E31' && $c[0]['clave_compra'] === '101023456|E310000000009', $c);

$db = cc_base();
$g = cc_compra($db, ['tipo_gasto' => 'E41', 'ncf' => 'E410000000007', 'es_auto_emision' => 1, 'estado_dgii' => 'RECHAZADO', 'rnc_proveedor' => '00112345678']);
cc_sincro($db)->sincronizar();
$c = cc_cuenta($db, 'gasto_id', $g);
wa_chk('E41 rechazada a crédito (Review Focus 1): cuenta con aviso', $c !== null && str_contains((string) $c['aviso'], 'pasa esta a contado'), $c);
$db->exec("UPDATE gastos SET tipo_pago = 1 WHERE id = {$g}");
cc_sincro($db)->sincronizar();
wa_chk('pasada a contado, la cuenta se borra', cc_por_pagar($db) === [], cc_por_pagar($db));

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
$db->exec("UPDATE gastos SET total = '1500.00', fecha_limite_pago = '2026-12-31' WHERE id = {$g}");
cc_sincro($db)->revisarCuenta((int) cc_cuenta($db, 'gasto_id', $g)['id']);
$c = cc_cuenta($db, 'gasto_id', $g);
wa_chk('revisarCuenta pone al día una cuenta por pagar', cc_c($c, 'monto') === 150000 && $c['fecha_vencimiento'] === '2026-12-31', $c);

// Dos cuentas para la misma compra (no se llega por la app): la anulada suelta la compra y no hay choque.
$db = cc_base();
$g = cc_compra($db);
$r = cc_recibido_de_compra($db);
$vieja = cuentas_insertar($db, 'cuentas', ['tipo' => 'pagar', 'origen' => 'gasto', 'gasto_id' => $g, 'tercero_nombre' => 'X', 'documento' => 'E31', 'tipo_documento' => 'E31',
    'fecha' => '2026-12-05', 'fecha_vencimiento' => '2027-01-04', 'monto' => '2360.00', 'anulada_at' => CC_AHORA, 'created_at' => CC_AHORA, 'updated_at' => CC_AHORA]);
cc_abono($db, $vieja, '10.00');
$nueva = cuentas_insertar($db, 'cuentas', ['tipo' => 'pagar', 'origen' => 'recibido', 'recibido_id' => $r, 'tercero_nombre' => 'X', 'documento' => 'E31', 'tipo_documento' => 'E31',
    'fecha' => '2026-12-05', 'fecha_vencimiento' => '2027-01-04', 'monto' => '2000.00', 'created_at' => CC_AHORA, 'updated_at' => CC_AHORA]);
cc_sincro($db)->sincronizar();
$v = cuentas_filas($db, 'cuentas', "id = {$vieja}")[0];
$n = cuentas_filas($db, 'cuentas', "id = {$nueva}")[0];
wa_chk('dos cuentas de una compra: la que manda toma la compra y la anulada la suelta', (int) $n['gasto_id'] === $g && $n['anulada_at'] === null && $v['gasto_id'] === null && $v['anulada_at'] !== null, [$v, $n]);

// ===========================================================================
// Parte 4 — Notas de credito
// ===========================================================================
echo "\n== Parte 4: notas de crédito ==\n";

/** Una E34 de venta que corrige $ncf. */
function cc_nota(PDO $db, string $ncf, float $monto, array $cambios = []): int
{
    static $n = 0;
    $n++;
    return cuentas_factura($db, array_merge(['tipo_ecf' => '34', 'e_ncf' => sprintf('E34%010d', $n), 'ncf_modificado' => $ncf, 'tipo_pago' => 1,
        'total' => number_format($monto, 2, '.', ''), 'xml_firmado' => cuentas_xml($monto), 'date' => '2026-12-08 09:00:00'], $cambios));
}

/** Los abonos automaticos vigentes de una cuenta. */
function cc_automaticos(PDO $db, int $cuentaId): array
{
    return cuentas_filas($db, 'cuenta_abonos', "cuenta_id = {$cuentaId} AND automatico = 1 AND anulado_at IS NULL");
}

/** Una E31 de 10,000.00 a credito con su cuenta: [factura, cuenta]. */
function cc_e31_10000(PDO $db, string $ncf = 'E310000000050'): array
{
    $f = cuentas_factura($db, ['e_ncf' => $ncf, 'total' => '10000.00', 'xml_firmado' => cuentas_xml(10000, ['tipo_pago' => 2])]);
    cc_sincro($db)->sincronizar();
    return [$f, (int) cc_cuenta($db, 'factura_id', $f)['id']];
}

$db = cc_base();
[$f, $c] = cc_e31_10000($db);
$nota = cc_nota($db, 'E310000000050', 3000);
cc_sincro($db)->sincronizar();
$a = cc_automaticos($db, $c);
wa_chk('E34 aceptada: abono automático «nota de crédito» por su monto', count($a) === 1 && CobroReglas::centavosDb($a[0]['monto']) === 300000 && $a[0]['metodo'] === 'nota_credito'
    && $a[0]['nota_ref'] === "factura:{$nota}" && str_starts_with($a[0]['nota_ncf'], 'E34') && $a[0]['fecha'] === '2026-12-08' && cc_c(cc_cuenta($db, 'factura_id', $f), 'abonado') === 300000, $a);
$foto = cuentas_filas($db, 'cuenta_abonos');
cc_sincro($db)->sincronizar();
wa_chk('repetir no duplica ni reescribe', cuentas_filas($db, 'cuenta_abonos') === $foto);
$db->exec("UPDATE facturas SET estado_dgii = 'RECHAZADO' WHERE id = {$nota}");
cc_sincro($db)->sincronizar();
$todos = cuentas_filas($db, 'cuenta_abonos', "cuenta_id = {$c}");
wa_chk('la E34 deja de valer: el abono se anula, nota_ref NULL y abonado 0', count($todos) === 1 && $todos[0]['anulado_at'] !== null && $todos[0]['nota_ref'] === null
    && cc_c(cc_cuenta($db, 'factura_id', $f), 'abonado') === 0, $todos);

$db = cc_base();
[$f, $c] = cc_e31_10000($db);
cc_nota($db, 'E310000000050', 12000);
cc_sincro($db)->sincronizar();
$n = cc_sincro($db)->notasDeCuenta($c);
wa_chk('nota mayor que la factura: aplica 10,000.00 y el excedente se muestra', count($n) === 1 && $n[0]['monto_c'] === 1200000 && $n[0]['aplicado_c'] === 1000000 && $n[0]['excedente_c'] === 200000
    && CobroReglas::centavosDb(cc_automaticos($db, $c)[0]['monto']) === 1000000, $n);

$db = cc_base();
[$f, $c] = cc_e31_10000($db);
$manual = cc_abono($db, $c, '8000.00');
cc_nota($db, 'E310000000050', 3000);
cc_sincro($db)->sincronizar();
wa_chk('con 8,000 abonados a mano, la nota aplica solo 2,000.00 (Review Focus 4)', CobroReglas::centavosDb(cc_automaticos($db, $c)[0]['monto']) === 200000
    && cc_c(cc_cuenta($db, 'factura_id', $f), 'abonado') === 1000000);
$db->exec("UPDATE cuenta_abonos SET anulado_at = '" . CC_AHORA . "' WHERE id = {$manual}");
cc_sincro($db)->revisarCuenta($c);
$a = cc_automaticos($db, $c);
wa_chk('anulado el manual, revisarCuenta la vuelve a aplicar entera', count($a) === 1 && CobroReglas::centavosDb($a[0]['monto']) === 300000
    && cc_c(cc_cuenta($db, 'factura_id', $f), 'abonado') === 300000, $a);
wa_chk('el abono viejo queda anulado, no editado', count(cuentas_filas($db, 'cuenta_abonos', "cuenta_id = {$c} AND automatico = 1 AND anulado_at IS NOT NULL")) === 1);

$db = cc_base();
$g = cc_compra($db);
cuentas_recibido($db, ['tipo_ecf' => '34', 'e_ncf' => 'E340000000100', 'rnc_emisor' => '101023456', 'fecha_emision' => '2026-12-09',
    'xml_firmado' => cuentas_xml(500, ['ncf_modificado' => 'E310000000009'])]);
cuentas_recibido($db, ['tipo_ecf' => '34', 'e_ncf' => 'E340000000101', 'rnc_emisor' => '999999999', 'fecha_emision' => '2026-12-09',
    'xml_firmado' => cuentas_xml(900, ['ncf_modificado' => 'E310000000009'])]);
cc_sincro($db)->sincronizar();
$p = cc_por_pagar($db);
$a = cc_automaticos($db, (int) $p[0]['id']);
wa_chk('nota recibida: se aplica la del mismo RNC y NCF, no la de otro proveedor', count($p) === 1 && count($a) === 1 && CobroReglas::centavosDb($a[0]['monto']) === 50000
    && str_starts_with($a[0]['nota_ref'], 'recibido:'), [$p, $a]);

$db = cc_base();
[$f, $c] = cc_e31_10000($db);
cc_nota($db, 'E310000000050', 3000);
cc_sincro($db)->sincronizar();
cc_abono($db, $c, '100.00');
$db->exec("UPDATE facturas SET estado_dgii = 'RECHAZADO' WHERE id = {$f}");
cc_sincro($db)->sincronizar();
cc_sincro($db)->sincronizar();
wa_chk('cuenta anulada: no recibe notas y su automático queda anulado', cc_automaticos($db, $c) === [] && cc_sincro($db)->notasDeCuenta($c) === []
    && cc_c(cc_cuenta($db, 'factura_id', $f), 'abonado') === 10000);

$db = cc_base();
$s = cc_simple($db, ['NCF' => 'B0100000123', 'total' => '10000.00']);
cc_nota($db, 'B0100000123', 1500);
cc_sincro($db)->sincronizar();
wa_chk('una E34 sobre el NCF de una factura simple se aplica', CobroReglas::centavosDb(cc_automaticos($db, (int) cc_cuenta($db, 'factura_id', $s)['id'])[0]['monto']) === 150000);

$db = cc_base();
$saldo = cuentas_insertar($db, 'cuentas', ['tipo' => 'cobrar', 'origen' => 'saldo', 'tercero_nombre' => 'X', 'documento' => 'E310000000070', 'tipo_documento' => 'Saldo',
    'fecha' => '2026-12-10', 'fecha_vencimiento' => '2026-12-31', 'monto' => '100.00', 'created_at' => CC_AHORA, 'updated_at' => CC_AHORA]);
cc_nota($db, 'E310000000070', 50);
cc_sincro($db)->sincronizar();
wa_chk('un saldo inicial no recibe notas automáticas', cc_automaticos($db, $saldo) === []);

// ===========================================================================
// Parte 5 — Modelo: arranque, listas, abonos y saldos iniciales
// ===========================================================================
echo "\n== Parte 5: modelo ==\n";
require_once __DIR__ . '/../src/Models/cuentaModel.php';

function cc_modelo(PDO $db): cuentaModel
{
    return new cuentaModel($db, static fn(): string => CC_AHORA, 'ecf');
}

/** Un abono ya validado, como lo entrega CuentaReglas::validarAbono. */
function cc_datos(int $montoC, array $cambios = []): array
{
    return array_merge(['monto_c' => $montoC, 'fecha' => '2026-12-20', 'metodo' => 'transferencia', 'observaciones' => null, 'clave' => null], $cambios);
}

/** Un saldo inicial ya validado. */
function cc_saldo(int $tercero, array $cambios = []): array
{
    return array_merge(['tercero_id' => $tercero, 'monto_c' => 820000, 'fecha' => '2026-12-22', 'fecha_vencimiento' => '2026-12-05',
        'documento' => 'Saldo inicial', 'clave' => null], $cambios);
}

function cc_filtros(array $q = []): array
{
    return CuentaReglas::validarFiltros($q)[1];
}

$db = cuentas_base();
$m = cc_modelo($db);
wa_chk('sin fecha de arranque: null y cualquiera puede ponerla', $m->arranque() === null && $m->arranqueEditable(false) && $m->sincronizar() === null);
$r = $m->crearSaldo('cobrar', cc_saldo(cc_cliente($db)), 1);
wa_chk('saldo inicial sin fecha de arranque: 409 FALTA_ARRANQUE', $r[0] === 'error' && $r[2] === 409 && $r[3] === 'FALTA_ARRANQUE', $r);
$r = $m->guardarArranque('2026-12-01', false, 7);
wa_chk('la primera vez la pone cualquiera', $r[0] === 'success' && $r[1]['fecha_arranque'] === '2026-12-01' && $m->arranque() === '2026-12-01', $r);
$r = $m->guardarArranque('2026-11-01', false, 7);
wa_chk('corregirla sin ser admin: 403', $r[0] === 'error' && $r[2] === 403 && $m->arranque() === '2026-12-01', $r);

$db = cc_base();
$f = cuentas_factura($db, ['e_ncf' => 'E310000000080']);
cc_nota($db, 'E310000000080', 100);
$m = cc_modelo($db);
$m->sincronizar();
$r = $m->guardarArranque('2026-12-10', true, 1);
wa_chk('con solo automáticos se corrige: las cuentas se rehacen', $r[0] === 'success' && cuentas_filas($db) === [] && cuentas_filas($db, 'cuenta_abonos') === [], [$r, cuentas_filas($db)]);
$m->guardarArranque('2026-12-01', true, 1);
wa_chk('y al volver aparecen otra vez con su nota', cc_c(cc_cuenta($db, 'factura_id', $f), 'abonado') === 10000);
$id = (int) cc_cuenta($db, 'factura_id', $f)['id'];
$abono = $m->registrarAbono('cobrar', $id, cc_datos(100), 1);
$r = $m->guardarArranque('2026-11-01', true, 1);
wa_chk('con un abono a mano: ARRANQUE_FIJO', $r[0] === 'error' && $r[2] === 409 && $r[3] === 'ARRANQUE_FIJO' && !$m->arranqueEditable(true), $r);
$m->anularAbono('cobrar', $abono[1]['abono']['id'], null, 1);
wa_chk('aunque el abono esté anulado', $m->guardarArranque('2026-11-01', true, 1)[3] === 'ARRANQUE_FIJO');

$db = cc_base();
$m = cc_modelo($db);
$m->crearSaldo('cobrar', cc_saldo(cc_cliente($db)), 1);
wa_chk('con un saldo inicial: ARRANQUE_FIJO', $m->guardarArranque('2026-11-01', true, 1)[3] === 'ARRANQUE_FIJO');

$db = cc_base();
$f = cuentas_factura($db);
$m = cc_modelo($db);
$m->sincronizar();
$id = (int) cc_cuenta($db, 'factura_id', $f)['id'];
$clave = '22222222-2222-4222-8222-222222222222';
$r = $m->registrarAbono('cobrar', $id, cc_datos(500000, ['clave' => $clave]), 9);
wa_chk('abono parcial: Parcial con su saldo', $r[0] === 'success' && $r[1]['cuenta']['estado'] === 'Parcial' && $r[1]['cuenta']['abonado'] === 5000.0 && $r[1]['cuenta']['saldo'] === 6800.0
    && $r[1]['cuenta']['con_abonos'] === true && $r[1]['repetido'] === false && $r[1]['abono']['metodo'] === 'transferencia' && $r[1]['abono']['automatico'] === false, $r);
$r2 = $m->registrarAbono('cobrar', $id, cc_datos(500000, ['clave' => $clave]), 9);
wa_chk('repetir la clave: repetido y sin contar dos veces', $r2[0] === 'success' && $r2[1]['repetido'] === true && $r2[1]['cuenta']['abonado'] === 5000.0 && count(cuentas_filas($db, 'cuenta_abonos')) === 1, $r2);
$r3 = $m->registrarAbono('cobrar', $id, cc_datos(400000, ['clave' => $clave]), 9);
wa_chk('misma clave con otro monto: 409', $r3[0] === 'error' && $r3[2] === 409 && $r3[3] === 'CLAVE_CON_OTROS_DATOS', $r3);
$r4 = $m->registrarAbono('cobrar', $id, cc_datos(700000), 9);
wa_chk('mayor que el saldo: 422 EXCEDE_SALDO con el saldo', $r4[0] === 'error' && $r4[2] === 422 && $r4[3] === 'EXCEDE_SALDO' && $r4[4]['saldo'] === 6800.0, $r4);
$r5 = $m->registrarAbono('cobrar', $id, cc_datos(680000, ['metodo' => 'retencion']), 9);
wa_chk('la retención por el resto la salda', $r5[0] === 'success' && $r5[1]['cuenta']['estado'] === 'Saldada' && $r5[1]['cuenta']['saldo'] === 0.0, $r5);
$an = $m->anularAbono('cobrar', $r5[1]['abono']['id'], 'Era de otra factura', 2);
wa_chk('anular: vuelve a Parcial y queda tachado', $an[0] === 'success' && $an[1]['cuenta']['estado'] === 'Parcial' && $an[1]['abono']['anulado'] === true
    && $an[1]['abono']['motivo_anulacion'] === 'Era de otra factura' && $an[1]['repetido'] === false, $an);
wa_chk('anular otra vez: repetido', $m->anularAbono('cobrar', $r5[1]['abono']['id'], null, 2)[1]['repetido'] === true);
$an = $m->anularAbono('cobrar', $r[1]['abono']['id'], null, 2);
wa_chk('sin abonos vuelve a Pendiente', $an[1]['cuenta']['estado'] === 'Pendiente' && $an[1]['cuenta']['abonado'] === 0.0);
$r6 = $m->registrarAbono('cobrar', $id, cc_datos(500000, ['clave' => $clave]), 9);
wa_chk('la clave de un abono anulado: 409 ABONO_ANULADO', $r6[0] === 'error' && $r6[3] === 'ABONO_ANULADO', $r6);
wa_chk('abonar o anular lo del otro tipo: 404', $m->registrarAbono('pagar', $id, cc_datos(100), 1)[2] === 404 && $m->anularAbono('pagar', $r[1]['abono']['id'], null, 1)[2] === 404
    && $m->detalle('pagar', $id)[2] === 404);
$auto = cc_abono($db, $id, '1.00', ['metodo' => 'nota_credito', 'automatico' => 1, 'nota_ref' => 'factura:777']);
wa_chk('un abono automático no se anula a mano', $m->anularAbono('cobrar', $auto, null, 1)[3] === 'ABONO_AUTOMATICO');
$db->exec("UPDATE facturas SET estado_dgii = 'RECHAZADO' WHERE id = {$f}");
$r7 = $m->registrarAbono('cobrar', $id, cc_datos(100), 1);
wa_chk('a una cuenta anulada no se abona: 409 CUENTA_ANULADA', $r7[0] === 'error' && $r7[3] === 'CUENTA_ANULADA', $r7);

$db = cc_base();
$s = cc_simple($db, ['total' => '5000.00']);
$m = cc_modelo($db);
$m->sincronizar();
$id = (int) cc_cuenta($db, 'factura_id', $s)['id'];
$db->exec("UPDATE facturas SET total = '3000.00' WHERE id = {$s}");
$r = $m->registrarAbono('cobrar', $id, cc_datos(500000), 1);
wa_chk('la factura bajó: la cuenta se revisa antes de abonar', $r[0] === 'error' && $r[3] === 'EXCEDE_SALDO' && $r[4]['saldo'] === 3000.0, $r);

$db = cc_base();
$m = cc_modelo($db);
$r = $m->crearSaldo('cobrar', cc_saldo(99), 1);
wa_chk('saldo inicial con un cliente que no existe: 422', $r[0] === 'error' && $r[2] === 422 && $r[1] === CuentaReglas::MSG_CLIENTE_NO_EXISTE, $r);
$cli = cc_cliente($db);
$k = '33333333-3333-4333-8333-333333333333';
$r1 = $m->crearSaldo('cobrar', cc_saldo($cli, ['clave' => $k]), 1);
$r2 = $m->crearSaldo('cobrar', cc_saldo($cli, ['clave' => $k]), 1);
wa_chk('saldo inicial; repetir la clave devuelve la misma cuenta', $r1[0] === 'success' && $r2[1]['repetido'] === true && $r1[1]['cuenta']['id'] === $r2[1]['cuenta']['id']
    && count(cuentas_filas($db)) === 1, [$r1, $r2]);
$sc = $r1[1]['cuenta'];
wa_chk('el saldo inicial: cliente, documento, vencida y sin abonos', $sc['origen'] === 'saldo' && $sc['documento'] === 'Saldo inicial' && $sc['tipo_documento'] === 'Saldo'
    && $sc['estado'] === 'Vencida' && $sc['tercero'] === ['client_id' => $cli, 'nombre' => 'ACME Dominicana SRL', 'rnc' => '101010101'] && $sc['con_abonos'] === false, $sc);
$ab = $m->registrarAbono('cobrar', $sc['id'], cc_datos(100), 1);
wa_chk('anular un saldo con abonos: 409 TIENE_ABONOS', $m->anularSaldo('cobrar', $sc['id'], null, 1)[3] === 'TIENE_ABONOS');
$m->anularAbono('cobrar', $ab[1]['abono']['id'], null, 1);
$r = $m->anularSaldo('cobrar', $sc['id'], 'Se cargó mal', 1);
wa_chk('sin abonos vigentes se anula; anular otra vez es repetido', $r[0] === 'success' && $r[1]['cuenta']['estado'] === 'Anulada' && $r[1]['repetido'] === false
    && $m->anularSaldo('cobrar', $sc['id'], null, 1)[1]['repetido'] === true, $r);
$f = cuentas_factura($db);
$m->sincronizar();
wa_chk('una cuenta de documento no se anula a mano', $m->anularSaldo('cobrar', (int) cc_cuenta($db, 'factura_id', $f)['id'], null, 1)[3] === 'CUENTA_DE_DOCUMENTO');
$prov = cuentas_insertar($db, 'proveedores', ['rnc' => '1-30-99999-1', 'nombre' => 'Suplidora Norte']);
$r = $m->crearSaldo('pagar', cc_saldo($prov, ['documento' => 'B0100000005']), 1);
wa_chk('saldo por pagar: proveedor y RNC en dígitos', $r[0] === 'success' && $r[1]['cuenta']['tercero'] === ['client_id' => null, 'nombre' => 'Suplidora Norte', 'rnc' => '130999991']
    && $r[1]['cuenta']['tipo'] === 'pagar', $r);
wa_chk('proveedor que no existe: 422', $m->crearSaldo('pagar', cc_saldo(999), 1)[1] === CuentaReglas::MSG_PROVEEDOR_NO_EXISTE);

$db = cc_base();
$vencida = cuentas_factura($db, ['date' => '2026-12-01 09:00:00', 'xml_firmado' => cuentas_xml(11800, ['tipo_pago' => 2, 'fecha_limite' => '15-12-2026'])]);
$pendiente = cuentas_factura($db);
$saldada = cuentas_factura($db);
$anulada = cuentas_factura($db);
$conAbonos = cuentas_factura($db);
$m = cc_modelo($db);
$m->sincronizar();
$de = static fn(int $f): int => (int) cc_cuenta($db, 'factura_id', $f)['id'];
$m->registrarAbono('cobrar', $de($saldada), cc_datos(1180000), 1);
$m->registrarAbono('cobrar', $de($conAbonos), cc_datos(10000), 1);
$db->exec("UPDATE facturas SET estado_dgii = 'RECHAZADO' WHERE id IN ({$anulada}, {$conAbonos})");
$m->sincronizar();
$ids = static fn(array $r): array => array_column($r[1]['filas'], 'id');
$l = $m->listar('cobrar', cc_filtros());
wa_chk('lista por defecto: sin saldadas ni anuladas sin abonos, por vencimiento', $l[0] === 'success' && $ids($l) === [$de($vencida), $de($pendiente), $de($conAbonos)]
    && $l[1]['pagination'] === ['page' => 1, 'pageSize' => 10, 'total' => 3, 'totalPages' => 1], $l);
$tercera = $l[1]['filas'][2];
wa_chk('la anulada con abonos va marcada', $tercera['estado'] === 'Anulada' && $tercera['aviso'] === cuentaModel::AVISO_ANULADA_CON_ABONOS && $tercera['con_abonos'] === true, $tercera);
wa_chk('filtros por estado', $ids($m->listar('cobrar', cc_filtros(['estado' => 'Vencida']))) === [$de($vencida)]
    && $ids($m->listar('cobrar', cc_filtros(['estado' => 'Saldada']))) === [$de($saldada)]
    && $ids($m->listar('cobrar', cc_filtros(['estado' => 'Anulada']))) === [$de($anulada), $de($conAbonos)]
    && $ids($m->listar('cobrar', cc_filtros(['estado' => 'Pendiente']))) === [$de($pendiente)]
    && count($m->listar('cobrar', cc_filtros(['estado' => 'todas']))[1]['filas']) === 5);
$e31 = cc_cuenta($db, 'factura_id', $pendiente)['documento'];
wa_chk('búsqueda por documento, nombre y RNC, y por páginas', $ids($m->listar('cobrar', cc_filtros(['query' => $e31]))) === [$de($pendiente)]
    && count($m->listar('cobrar', cc_filtros(['query' => 'acme']))[1]['filas']) === 3
    && $ids($m->listar('cobrar', cc_filtros(['pageSize' => 2, 'page' => 2]))) === [$de($conAbonos)]
    && $m->listar('pagar', cc_filtros())[1]['filas'] === []);
$res = $m->resumen('cobrar');
wa_chk('resumen: total, vencido y tramos, sin anuladas ni saldadas', $res[1] === ['total' => 23600.0, 'vencido' => 11800.0,
    'tramos' => ['vigente' => 11800.0, 'd1_30' => 11800.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd90_mas' => 0.0]], $res);
$ec = $m->estadoCuenta('cobrar', ['nombre' => 'ACME SRL']);
wa_chk('estado de cuenta: todas sus cuentas y sus totales', $ec[0] === 'success' && count($ec[1]['filas']) === 5 && $ec[1]['resumen']['total'] === 23600.0
    && $ec[1]['tercero'] === ['client_id' => null, 'nombre' => 'ACME SRL', 'rnc' => null], $ec);

$db = cc_base();
$cli = cc_cliente($db);
$f = cuentas_factura($db, ['client_id' => $cli, 'e_ncf' => 'E310000000090', 'xml_firmado' => cuentas_xml(11800, ['itbis_retenido' => 300, 'isr_retenido' => 500, 'tipo_pago' => 2])]);
$simple = cc_simple($db);
cuentas_insertar($db, 'factura_ajustes', ['factura_id' => $simple, 'concepto' => 'retencion_isr', 'monto' => '250.00']);
cuentas_insertar($db, 'factura_ajustes', ['factura_id' => $simple, 'concepto' => 'abono', 'monto' => '1000.00']);
cc_nota($db, 'E310000000090', 1000);
$m = cc_modelo($db);
$m->sincronizar();
$d = $m->detalle('cobrar', (int) cc_cuenta($db, 'factura_id', $f)['id']);
wa_chk('detalle de un e-CF: desglose, nota y su abono automático', $d[0] === 'success' && $d[1]['desglose'] === ['total' => 11800.0, 'retencion_itbis' => 300.0, 'retencion_isr' => 500.0, 'abono_documento' => 0.0]
    && $d[1]['cuenta']['monto'] === 11000.0 && count($d[1]['notas']) === 1 && $d[1]['notas'][0]['aplicado'] === 1000.0 && $d[1]['notas'][0]['excedente'] === 0.0
    && count($d[1]['abonos']) === 1 && $d[1]['abonos'][0]['automatico'] === true && str_starts_with($d[1]['abonos'][0]['nota_ncf'], 'E34'), $d);
$d = $m->detalle('cobrar', (int) cc_cuenta($db, 'factura_id', $simple)['id']);
wa_chk('detalle de una simple: total, retención y abono del documento', $d[1]['desglose'] === ['total' => 5000.0, 'retencion_itbis' => 0.0, 'retencion_isr' => 250.0, 'abono_documento' => 1000.0], $d);
wa_chk('estado de cuenta por cliente y por RNC', count($m->estadoCuenta('cobrar', ['client_id' => $cli])[1]['filas']) === 1
    && $m->estadoCuenta('cobrar', ['rnc' => '1-01-01010-1'])[1]['tercero']['nombre'] === 'ACME Dominicana SRL');

$db = cc_base();
cuentas_factura($db);
$m = cc_modelo($db);
$db->exec('DROP TABLE cuenta_abonos');
wa_chk('si la sincronización falla hay aviso y no una excepción', $m->sincronizar() === cuentaModel::AVISO_SIN_SINCRONIZAR);

// ===========================================================================
// Parte 6 — Rutas, permisos y controlador
// ===========================================================================
echo "\n== Parte 6: rutas y permisos ==\n";

$rutas = [
    ['GET', '', 'lista', null], ['GET', '/resumen', 'resumen', null], ['GET', '/estado-cuenta', 'estado_cuenta', null],
    ['GET', '/7', 'detalle', 7], ['POST', '/7/abonos', 'abonar', 7], ['POST', '/abonos/9/anular', 'anular_abono', 9],
    ['POST', '/saldos', 'crear_saldo', null], ['POST', '/7/anular', 'anular_saldo', 7],
    ['GET', '/arranque', 'arranque', null], ['PUT', '/arranque', 'guardar_arranque', null],
    ['GET', '/otra', 'desconocida', null], ['GET', '/7/otra', 'desconocida', null], ['GET', '/0', 'desconocida', null],
    ['DELETE', '/7', 'metodo', null], ['POST', '', 'metodo', null], ['GET', '/saldos', 'metodo', null],
];
$malas = [];
foreach (['cuentas-cobrar', 'cuentas-pagar'] as $segmento) {
    foreach ($rutas as [$metodo, $path, $accion, $id]) {
        $r = CuentaReglas::ruta($metodo, "/gratex/api/{$segmento}{$path}", $segmento);
        if ($r['accion'] !== $accion || ($id !== null && $r['id'] !== $id)) {
            $malas[] = [$metodo, $segmento . $path, $r];
        }
    }
}
wa_chk('ruta(): cada fila de la tabla, en los dos segmentos (404 y 405 incluidos)', $malas === [], $malas);
wa_chk('ruta(): otro primer segmento no es de cuentas', CuentaReglas::ruta('GET', '/api/cobros', 'cuentas-cobrar')['accion'] === 'desconocida');

$permisos = require __DIR__ . '/../config/permissions.php';
foreach (['cuentas-cobrar', 'cuentas-pagar'] as $segmento) {
    wa_chk("permisos: {$segmento} está en el catálogo, en el rol user y en el mapa de rutas",
        in_array($segmento, $permisos['catalog'], true) && in_array($segmento, $permisos['defaults']['user'], true)
        && ($permisos['routes'][$segmento] ?? null) === $segmento);
}
$router = (string) file_get_contents(__DIR__ . '/../src/Router.php');
wa_chk('Router: los dos case llevan al controlador de cuentas', preg_match("/case 'cuentas-cobrar':\s*\n\s*case 'cuentas-pagar':[\s\S]{0,200}cuentasController\.php/", $router) === 1);
$controlador = (string) @file_get_contents(__DIR__ . '/../src/Controllers/cuentasController.php');
$posModulo = strpos($controlador, 'PermissionGate::permMatches');
$posModelo = strpos($controlador, 'new cuentaModel(');
wa_chk('controlador: exige el módulo antes de abrir la base', $posModulo !== false && $posModelo !== false && $posModulo < $posModelo);
$posSync = strpos($controlador, '->sincronizar()');
$posLista = strpos($controlador, '->listar(');
wa_chk('controlador: sincroniza antes de listar', $posSync !== false && $posLista !== false && $posSync < $posLista);

// ===========================================================================
// Parte 7 — Guardas de facturas simples
// ===========================================================================
echo "\n== Parte 7: guardas de facturas simples ==\n";
require_once __DIR__ . '/../src/Utils/Cuentas/CuentaGuardas.php';
require_once __DIR__ . '/../src/Models/facturaModel.php';

/** facturaModel sobre la base de la prueba, sin Database. */
function cc_facturas(PDO $db): facturaModel
{
    $ref = new ReflectionClass('facturaModel');
    $m = $ref->newInstanceWithoutConstructor();
    $ref->getProperty('conexion')->setValue($m, $db);
    return $m;
}

/** Base con arranque y las lineas de factura (sin FK: factura_items apunta a products, que aqui no hace falta). */
function cc_base_items(): PDO
{
    $db = cc_base();
    $db->exec('PRAGMA foreign_keys = OFF');
    foreach (cuentas_ddl(__DIR__ . '/../db/tenant_schema.sql', ['factura_items']) as $ddl) {
        $db->exec($ddl);
    }
    return $db;
}

$db = cc_base_items();
$s = cc_simple($db);
$m = cc_modelo($db);
$m->sincronizar();
$id = (int) cc_cuenta($db, 'factura_id', $s)['id'];
$abono = $m->registrarAbono('cobrar', $id, cc_datos(100000), 1);
$antes = ['tipo_pago' => 2, 'monto_c' => 500000, 'retencion_c' => 0, 'abono_doc_c' => 0];
$a = static fn(array $cambios) => static fn(): array => [$antes, $cambios + $antes];
$msg = CuentaGuardas::antesDeBorrar($db, 'factura_id', $s);
wa_chk('borrar con un abono vigente: se rechaza y la cuenta queda igual', is_string($msg) && str_contains($msg, 'abonos') && cc_cuenta($db, 'factura_id', $s)['anulada_at'] === null, $msg);
wa_chk('a contado con abono: se rechaza', str_contains((string) CuentaGuardas::antesDeCambiar($db, 'factura_id', $s, $a(['tipo_pago' => 1])), 'contado'));
wa_chk('bajar de lo abonado: se rechaza; subir, se puede', str_contains((string) CuentaGuardas::antesDeCambiar($db, 'factura_id', $s, $a(['monto_c' => 99999])), 'abonado')
    && CuentaGuardas::antesDeCambiar($db, 'factura_id', $s, $a(['monto_c' => 600000])) === null);
$m->anularAbono('cobrar', $abono[1]['abono']['id'], null, 1);
wa_chk('con el abono anulado se puede cambiar y lo demás no se lee', CuentaGuardas::antesDeCambiar($db, 'factura_id', $s,
    static fn(): array => throw new LogicException('no debía compararse')) === null);
$r = CuentaGuardas::antesDeBorrar($db, 'factura_id', $s);
wa_chk('borrar con solo abonos anulados: la cuenta queda Anulada', $r === null && cc_cuenta($db, 'factura_id', $s)['anulada_at'] !== null, $r);

$db = cc_base_items();
$sin = cc_simple($db);
$conNota = cc_simple($db);
$m = cc_modelo($db);
$m->sincronizar();
$idNota = (int) cc_cuenta($db, 'factura_id', $conNota)['id'];
cc_abono($db, $idNota, '10.00', ['metodo' => 'nota_credito', 'automatico' => 1, 'nota_ref' => 'factura:999']);
wa_chk('borrar sin abonos o solo con automáticos: la cuenta se va con la factura', CuentaGuardas::antesDeBorrar($db, 'factura_id', $sin) === null
    && CuentaGuardas::antesDeBorrar($db, 'factura_id', $conNota) === null && cuentas_filas($db) === [] && cuentas_filas($db, 'cuenta_abonos') === []);

$vacia = new PDO('sqlite::memory:');
$vacia->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
wa_chk('una base sin las tablas de cuentas: las guardas dejan pasar', CuentaGuardas::antesDeCambiar($vacia, 'factura_id', 1, $a(['tipo_pago' => 1])) === null
    && CuentaGuardas::antesDeBorrar($vacia, 'factura_id', 1) === null);

// De punta a punta, con el modelo de facturas real.
$db = cc_base_items();
$s = cc_simple($db);
$m = cc_modelo($db);
$m->sincronizar();
$id = (int) cc_cuenta($db, 'factura_id', $s)['id'];
$abono = $m->registrarAbono('cobrar', $id, cc_datos(100000), 1);
$fm = cc_facturas($db);
$fila = static fn(): array => cuentas_filas($db, 'facturas', "id = {$s}")[0] ?? [];
$r = $fm->updateFacturaSimple($s, ['tipo_pago' => 1]);
wa_chk('facturaModel: a contado con abono se rechaza (cuenta_con_abonos) y no cambia nada', $r[0] === 'error' && ($r[2] ?? '') === facturaModel::ERROR_CUENTA_CON_ABONOS
    && (int) $fila()['tipo_pago'] === 2 && !$db->inTransaction(), $r);
$r = $fm->updateFacturaSimple($s, ['total' => 500]);
wa_chk('facturaModel: un total menor que lo abonado se rechaza', ($r[2] ?? '') === facturaModel::ERROR_CUENTA_CON_ABONOS && (float) $fila()['total'] === 5000.0, $r);
$r = $fm->deleteFacturaSimple($s);
wa_chk('facturaModel: borrar con abono se rechaza y la factura sigue', ($r[2] ?? '') === facturaModel::ERROR_CUENTA_CON_ABONOS && $fila() !== [] && !$db->inTransaction(), $r);
$r = $fm->updateFacturaSimple($s, ['total' => 6000]);
wa_chk('facturaModel: subir el total se guarda', $r[0] === 'success' && (float) $fila()['total'] === 6000.0, $r);
cuentas_insertar($db, 'factura_items', ['factura_id' => $s, 'description' => 'Servicio', 'amount' => '6000.00', 'subtotal' => '6000.00']);
$r = $fm->updateFacturaSimple($s, ['ajustes' => ['abono' => '500']]);
wa_chk('facturaModel: agregar un abono del documento con abonos se rechaza', ($r[2] ?? '') === facturaModel::ERROR_CUENTA_CON_ABONOS && cuentas_filas($db, 'factura_ajustes') === [], $r);
$m->anularAbono('cobrar', $abono[1]['abono']['id'], null, 1);
$r = $fm->deleteFacturaSimple($s);
wa_chk('facturaModel: con el abono anulado se borra y la cuenta queda Anulada', $r[0] === 'success' && $fila() === [] && cc_cuenta($db, 'factura_id', $s)['anulada_at'] !== null, $r);

// Con abonos, la fecha no puede quedar antes del arranque: la cuenta dejaría de seguirse y el resto de la deuda saldría de
// Por cobrar sin que nadie lo vea (revisión final).
$db = cc_base_items();
$s = cc_simple($db);
$m = cc_modelo($db);
$m->sincronizar();
$m->registrarAbono('cobrar', (int) cc_cuenta($db, 'factura_id', $s)['id'], cc_datos(100000), 1);
$fm = cc_facturas($db);
$r = $fm->updateFacturaSimple($s, ['date' => '2026-11-15']);
$m->sincronizar();
wa_chk('facturaModel: con abonos la fecha no pasa a antes del arranque y la cuenta sigue viva', ($r[2] ?? '') === facturaModel::ERROR_CUENTA_CON_ABONOS
    && str_contains((string) $r[1], '01/12/2026') && substr((string) cuentas_filas($db, 'facturas', "id = {$s}")[0]['date'], 0, 10) !== '2026-11-15'
    && cc_cuenta($db, 'factura_id', $s)['anulada_at'] === null, [$r, cc_cuenta($db, 'factura_id', $s)]);
$r = $fm->updateFacturaSimple($s, ['date' => '2026-12-20']);
wa_chk('facturaModel: otra fecha desde el arranque sí se guarda', $r[0] === 'success', $r);

$modelo = (string) file_get_contents(__DIR__ . '/../src/Models/facturaModel.php');
$tramo = static function (string $desde, string $hasta) use ($modelo): string {
    $i = (int) strpos($modelo, $desde);
    return substr($modelo, $i, (int) strpos($modelo, $hasta, $i) - $i);
};
$enOrden = static function (string $texto, array $claves): bool {
    $pos = array_map(static fn(string $c) => strpos($texto, $c), $claves);
    $ordenadas = $pos;
    sort($ordenadas);
    return !in_array(false, $pos, true) && $pos === $ordenadas;
};
wa_chk('cableado: la guarda va dentro de la transacción y antes de escribir',
    $enOrden($tramo('function updateFacturaSimple(', 'function deleteFacturaSimple('), ['beginTransaction', 'CuentaGuardas::antesDeCambiar', 'UPDATE facturas'])
    && $enOrden($tramo('function deleteFacturaSimple(', 'function getFacturasPaginated('), ['beginTransaction', 'CuentaGuardas::antesDeBorrar', 'DELETE FROM factura_items']));
wa_chk('el controlador de simples responde 409', preg_match('/ERROR_CUENTA_CON_ABONOS\s*=>\s*409/', (string) file_get_contents(__DIR__ . '/../src/Controllers/facturaSimpleController.php')) === 1);
preg_match_all('#`(db/[A-Za-z0-9_./-]+\.sql)`#', (string) file_get_contents(__DIR__ . '/../docs/modules/cuentas.md'), $rutasSql);
$faltan = array_values(array_filter($rutasSql[1], static fn(string $r): bool => !is_file(__DIR__ . '/../' . $r)));
wa_chk('la documentación nombra migraciones que existen (se corren a mano)', count($rutasSql[1]) >= 3 && $faltan === [], $faltan);

// ===========================================================================
// Parte 8 — La condición de las compras (contado o crédito)
// ===========================================================================
echo "\n== Parte 8: condición de las compras ==\n";
require_once __DIR__ . '/../src/Utils/Gastos/GastoCondicion.php';
require_once __DIR__ . '/../src/Models/gastoModel.php';

$leer = static fn(array $b, string $t = 'E31') => GastoCondicion::leer((object) $b, $t, '2026-12-01');
wa_chk('sin condición: contado', $leer([]) === ['success', ['tipo_pago' => 1, 'fecha_limite_pago' => null, 'metodo_pago' => null]]);
wa_chk('crédito sin fecha: +30', $leer(['tipo_pago' => 2])[1]['fecha_limite_pago'] === '2026-12-31');
wa_chk('crédito con fecha y tipo_pago como texto', $leer(['tipo_pago' => '2', 'fecha_limite_pago' => '2026-12-15']) === ['success', ['tipo_pago' => 2, 'fecha_limite_pago' => '2026-12-15', 'metodo_pago' => null]]);
wa_chk('a contado se dice cómo se pagó; vacío es sin método', $leer(['tipo_pago' => 1, 'metodo_pago' => 'transferencia'])[1]['metodo_pago'] === 'transferencia'
    && $leer(['tipo_pago' => 1, 'metodo_pago' => ''])[1]['metodo_pago'] === null);
wa_chk('retención o un método raro: 422', $leer(['tipo_pago' => 1, 'metodo_pago' => 'retencion']) === ['error', CuentaReglas::MSG_METODO, 422]
    && $leer(['metodo_pago' => 7])[0] === 'error');
wa_chk('a crédito y en una E34 no hay método', $leer(['tipo_pago' => 2, 'metodo_pago' => 'cheque'])[1]['metodo_pago'] === null
    && $leer(['metodo_pago' => 'retencion'], 'E34')[1]['metodo_pago'] === null);
wa_chk('un gasto menor también dice cómo se pagó', $leer(['metodo_pago' => 'efectivo'], 'E43')[1]['metodo_pago'] === 'efectivo'
    && $leer(['metodo_pago' => 'retencion'], 'E43')[0] === 'error');
wa_chk('a contado no hay vencimiento', $leer(['tipo_pago' => 1, 'fecha_limite_pago' => '2026-12-15'])[1]['fecha_limite_pago'] === null);
wa_chk('E34 o gasto menor a crédito, vence antes de la compra, fecha rara y tipo_pago 7: error',
    $leer(['tipo_pago' => 2], 'E34')[0] === 'error' && $leer(['tipo_pago' => 2], 'E43')[0] === 'error'
    && $leer(['tipo_pago' => 2, 'fecha_limite_pago' => '2026-11-30'])[2] === 422 && $leer(['tipo_pago' => 2, 'fecha_limite_pago' => '31/12/2026'])[0] === 'error'
    && $leer(['tipo_pago' => 7])[0] === 'error' && $leer([], 'E43')[0] === 'success');
wa_chk('envío diferido: vencimiento pasado usa el día del envío; sin guardado, +30',
    GastoCondicion::vencimientoDeEnvio('2026-12-05', '2026-12-20') === '2026-12-20' && GastoCondicion::vencimientoDeEnvio('2026-12-30', '2026-12-20') === '2026-12-30'
    && GastoCondicion::vencimientoDeEnvio(null, '2026-12-20') === '2027-01-19');
$fg = static fn(string $tipo, int $auto, string $estado, string $categoria = 'facturas_proveedores'): array =>
    ['categoria' => $categoria, 'tipo_gasto' => $tipo, 'es_auto_emision' => $auto, 'estado_dgii' => $estado];
wa_chk('editable: registrada a mano, o E41/E47 que la DGII no aceptó',
    GastoCondicion::editable($fg('E31', 0, 'REGISTRADO')) && GastoCondicion::editable($fg('E41', 1, 'RECHAZADO')) && GastoCondicion::editable($fg('E47', 1, 'PENDIENTE_EMISION'))
    && GastoCondicion::editable($fg('E41', 1, 'NO_ENCONTRADO')) && !GastoCondicion::editable($fg('E41', 1, 'ACEPTADO')) && !GastoCondicion::editable($fg('E41', 1, 'ENVIADO'))
    && !GastoCondicion::editable($fg('E34', 0, 'REGISTRADO')) && !GastoCondicion::editable($fg('E43', 1, 'PENDIENTE_EMISION', 'gastos_menores')));

$db = cc_base();
$g = cc_compra($db);
cc_sincro($db)->sincronizar();
$gc = new GastoCondicion($db);
$r = $gc->cambiar($g, (object) ['tipo_pago' => 1]);
wa_chk('a contado: queda sin vencimiento y sale de Por pagar', $r[0] === 'success' && (int) $r[1]['tipo_pago'] === 1 && $r[1]['fecha_limite_pago'] === null, $r);
cc_sincro($db)->sincronizar();
wa_chk('...y la cuenta se va', cc_cuenta($db, 'gasto_id', $g) === null);
$r = $gc->cambiar($g, (object) ['tipo_pago' => 2]);
cc_sincro($db)->sincronizar();
$c = cc_cuenta($db, 'gasto_id', $g);
wa_chk('de vuelta a crédito sin fecha: +30 y aparece otra vez', $r[0] === 'success' && $r[1]['fecha_limite_pago'] === '2027-01-04' && $c !== null && $c['fecha_vencimiento'] === '2027-01-04', [$r, $c]);
$abono = cc_modelo($db)->registrarAbono('pagar', (int) $c['id'], cc_datos(10000), 1);
$r = $gc->cambiar($g, (object) ['tipo_pago' => 1]);
wa_chk('con un abono: no pasa a contado (422) y no cambia', $r[0] === 'error' && $r[2] === 422 && str_contains($r[1], 'contado')
    && (int) cuentas_filas($db, 'gastos', "id = {$g}")[0]['tipo_pago'] === 2 && !$db->inTransaction(), $r);
$r = $gc->cambiar($g, (object) ['tipo_pago' => 2, 'fecha_limite_pago' => '2027-02-15']);
cc_sincro($db)->sincronizar();
wa_chk('con abonos sí se cambia el vencimiento', $r[0] === 'success' && cc_cuenta($db, 'gasto_id', $g)['fecha_vencimiento'] === '2027-02-15', $r);

$aceptada = cc_compra($db, ['tipo_gasto' => 'E41', 'ncf' => 'E410000000001', 'es_auto_emision' => 1, 'estado_dgii' => 'ACEPTADO', 'tipo_pago' => 1]);
$rechazada = cc_compra($db, ['tipo_gasto' => 'E41', 'ncf' => 'E410000000002', 'es_auto_emision' => 1, 'estado_dgii' => 'RECHAZADO', 'rnc_proveedor' => '131793916']);
$enviando = cc_compra($db, ['tipo_gasto' => 'E41', 'ncf' => null, 'es_auto_emision' => 1, 'estado_dgii' => 'ERROR', 'respuesta_dgii' => GastoEnvioReglas::marcaEnvio(CC_AHORA)]);
$menor = cc_compra($db, ['categoria' => 'gastos_menores', 'tipo_gasto' => 'E43', 'ncf' => null, 'es_auto_emision' => 1, 'estado_dgii' => 'PENDIENTE_EMISION', 'tipo_pago' => 1]);
$r = $gc->cambiar($aceptada, (object) ['tipo_pago' => 2]);
wa_chk('E41 aceptada: la condición ya viajó (422)', $r[0] === 'error' && $r[2] === 422 && $r[1] === GastoCondicion::MSG_YA_VIAJO, $r);
cc_sincro($db)->sincronizar();
$antesRech = cc_cuenta($db, 'gasto_id', $rechazada);
$r = $gc->cambiar($rechazada, (object) ['tipo_pago' => 1]);
cc_sincro($db)->sincronizar();
wa_chk('E41 rechazada: aparece con aviso, se pasa a contado y sale de Por pagar (Review Focus 1)',
    $antesRech !== null && $antesRech['aviso'] !== null && $r[0] === 'success' && cc_cuenta($db, 'gasto_id', $rechazada) === null, [$antesRech, $r]);
$r = $gc->cambiar($enviando, (object) ['tipo_pago' => 2]);
wa_chk('mientras se envía: 409', $r[0] === 'error' && $r[2] === 409, $r);
$r = $gc->cambiar($menor, (object) ['tipo_pago' => 2]);
wa_chk('un gasto menor: 422', $r[0] === 'error' && $r[2] === 422 && $r[1] === GastoCondicion::MSG_SOLO_COMPRAS, $r);
wa_chk('no existe: 404; datos malos: 422', $gc->cambiar(999999, (object) ['tipo_pago' => 1])[2] === 404 && $gc->cambiar($g, (object) ['tipo_pago' => 9])[2] === 422);

// El modelo de gastos guarda la condicion, y una base sin la 046 sigue registrando las compras a contado.
function cc_gastos(PDO $db): gastoModel
{
    $ref = new ReflectionClass('gastoModel');
    $m = $ref->newInstanceWithoutConstructor();
    $ref->getProperty('conexion')->setValue($m, $db);
    return $m;
}
$guardar = static function (PDO $db, array $cambios): array {
    $fila = $cambios + ['categoria' => 'facturas_proveedores', 'tipo_gasto' => 'E31', 'tipo_bienes_servicios' => '02', 'ncf' => 'E310000000555',
        'rnc_proveedor' => '101023456', 'nombre_proveedor' => 'Suplidora X', 'fecha' => '2026-12-05', 'subtotal' => 100, 'itbis' => 18, 'total' => 118,
        'es_auto_emision' => 0, 'ambiente' => 'ecf', 'user_id' => 1, 'track_id' => null, 'estado_dgii' => 'REGISTRADO', 'codigo_seguridad' => null,
        'fecha_emision_dgii' => null, 'xml_firmado' => null, 'respuesta_dgii' => null, 'secuencia_utilizada' => null];
    $persistir = (new ReflectionClass('gastoModel'))->getMethod('persistGasto');
    return $persistir->invoke(cc_gastos($db), $fila, [['description' => 'Papel', 'amount' => 100, 'quantity' => 1, 'subtotal' => 100,
        'itbis_amount' => 18, 'indicador_facturacion' => 1, 'indicador_bien_servicio' => 1, 'unidad_medida' => '43']]);
};
$conItems = static function (): PDO {
    $db = cc_base();
    $db->exec('PRAGMA foreign_keys = OFF');
    foreach (cuentas_ddl(__DIR__ . '/../db/tenant_schema.sql', ['gasto_items']) as $ddl) {
        $db->exec($ddl);
    }
    return $db;
};
$db = $conItems();
$r = $guardar($db, ['tipo_pago' => 2, 'fecha_limite_pago' => '2027-01-04']);
wa_chk('persistGasto guarda la condición y el vencimiento', $r[0] === 'success' && (int) $r[1]['tipo_pago'] === 2 && $r[1]['fecha_limite_pago'] === '2027-01-04', $r);
$db = $conItems();
$db->exec('ALTER TABLE gastos DROP COLUMN tipo_pago');
$db->exec('ALTER TABLE gastos DROP COLUMN fecha_limite_pago');
$r = $guardar($db, ['tipo_pago' => 1, 'fecha_limite_pago' => null]);
wa_chk('sin las columnas de la 046, una compra a contado se guarda como antes', $r[0] === 'success' && count($r[1]['items']) === 1, $r);

// 047 — cómo se pagó una compra de contado.
$contado = ['tipo_pago' => 1, 'fecha_limite_pago' => null, 'metodo_pago' => 'transferencia'];
$db = $conItems();
$r = $guardar($db, $contado);
wa_chk('persistGasto guarda cómo se pagó', $r[0] === 'success' && $r[1]['metodo_pago'] === 'transferencia', $r);
$db = $conItems();
$db->exec('ALTER TABLE gastos DROP COLUMN metodo_pago');
$r = $guardar($db, $contado);
wa_chk('sin la 047 la compra se registra igual (Review Focus 3)', $r[0] === 'success' && count($r[1]['items']) === 1, $r);
$db = $conItems();
$db->exec("CREATE TRIGGER forma_rota BEFORE UPDATE OF metodo_pago ON gastos BEGIN SELECT RAISE(ABORT, 'forma rota'); END");
$r = $guardar($db, $contado);
wa_chk('si la forma de pago falla, la compra ya guardada no se vuelve un error', $r[0] === 'success' && count(cuentas_filas($db, 'gastos')) === 1, $r);
// Como lo arma gastoModel cuando no hay proveedor: la columna tiene que admitirlo (047).
$db = $conItems();
$r = $guardar($db, ['categoria' => 'gastos_menores', 'tipo_gasto' => 'E43', 'ncf' => 'E430000000001', 'rnc_proveedor' => null,
    'nombre_proveedor' => 'Gasto menor', 'es_auto_emision' => 1, 'tipo_pago' => 1, 'metodo_pago' => 'efectivo']);
wa_chk('un gasto menor sin proveedor se guarda', $r[0] === 'success' && $r[1]['rnc_proveedor'] === null, $r);

$db = cc_base();
$gc = new GastoCondicion($db);
$g = cc_compra($db, ['tipo_pago' => 1]);
$r = $gc->cambiar($g, (object) ['tipo_pago' => 1, 'metodo_pago' => 'cheque']);
wa_chk('cambiar la condición guarda cómo se pagó', $r[0] === 'success' && $r[1]['metodo_pago'] === 'cheque', $r);
$r = $gc->cambiar($g, (object) ['tipo_pago' => 2]);
wa_chk('al pasar a crédito la forma se borra', $r[0] === 'success' && $r[1]['metodo_pago'] === null, $r);
$db->exec('ALTER TABLE gastos DROP COLUMN metodo_pago');
$lanzo = null;
try {
    GastoCondicion::guardarMetodo($db, $g, 'cheque');
} catch (Throwable $e) {
    $lanzo = $e->getMessage();
}
$r = $gc->cambiar($g, (object) ['tipo_pago' => 1, 'metodo_pago' => 'cheque']);
wa_chk('sin la 047, cambiar la condición funciona y guardar la forma no lanza', $lanzo === null && $r[0] === 'success' && (int) $r[1]['tipo_pago'] === 1, [$lanzo, $r]);
$vacia = new PDO('sqlite::memory:');
$vacia->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$relanzo = false;
try {
    GastoCondicion::guardarMetodo($vacia, 1, 'cheque');
} catch (PDOException) {
    $relanzo = true;
}
wa_chk('otro fallo al guardar la forma sí se relanza', $relanzo);

$fuente = (string) file_get_contents(__DIR__ . '/../src/Models/gastoModel.php');
$tramoG = static function (string $desde, string $hasta) use ($fuente): string {
    $i = (int) strpos($fuente, $desde);
    return substr($fuente, $i, (int) strpos($fuente, $hasta, $i) - $i);
};
wa_chk('createGasto valida la condición antes de guardar o emitir', $enOrden($tramoG('function createGasto(', 'private function avisoFalloEmision('),
    ['GastoCondicion::leer', 'persistGasto(', 'emitirGastoDgii(']));
$emite = $tramoG('private function emitirGastoDgii(', 'public function emitirGastoGuardado(');
wa_chk('el e-CF solo lleva la condición cuando es a crédito', preg_match("/if \(\(int\) \(\\\$data\['tipo_pago'\] \?\? 1\) === 2\) \{[\s\S]{0,200}\\\$payload\['tipo_pago'\] = 2/", $emite) === 1
    && substr_count($emite, "\$payload['tipo_pago']") === 1);
wa_chk('el envío diferido manda la condición con el vencimiento del día del envío',
    str_contains($tramoG('public function emitirGastoGuardado(', 'private function mapItemsForEcf('), 'GastoCondicion::vencimientoDeEnvio('));
wa_chk('persistGasto guarda la forma de pago después del commit', $enOrden($tramoG('private function persistGasto(', 'public function updateGasto('),
    ['->commit()', 'GastoCondicion::guardarMetodo(']));
$ctlG = (string) file_get_contents(__DIR__ . '/../src/Controllers/gastosController.php');
wa_chk('el controlador atiende /{id}/condicion antes del alta y lo audita como UPDATE', $enOrden(substr($ctlG, (int) strpos($ctlG, "case 'POST':")),
    ['$isCondicionRequest', "gastoRespond(false, 'Elige si es un gasto menor"])
    && preg_match("/'module' => 'gastos', 'action' => 'UPDATE', 'entity_type' => 'gasto'/", $ctlG) === 1);

// ===========================================================================
// Parte 9 — Lista de pagos a proveedores (docs/specs/pagos-a-proveedores.md)
// ===========================================================================
echo "\n== Parte 9: pagos a proveedores ==\n";

/** Lo que dice cada fila de la lista de pagos, en una línea. */
function cc_lineas(array $filas): array
{
    $l = array_map(static fn(array $f): string => "{$f['tipo']} {$f['documento']} " . number_format($f['monto'], 2, '.', '')
        . ($f['anulado'] ? " anulado ({$f['anulado_motivo']})" : ''), $filas);
    sort($l);
    return $l;
}

function cc_pagos(cuentaModel $m, array $q = []): array
{
    return $m->pagos(CuentaReglas::validarFiltrosPagos($q)[1])[1];
}

$dbPagos = cc_base();
$mPagos = cc_modelo($dbPagos);
// De contado con su forma de pago; la misma compra escrita otra vez, con el RNC sin guiones, cuenta una.
cc_compra($dbPagos, ['ncf' => 'E310000000201', 'total' => '1180.00', 'tipo_pago' => 1, 'metodo_pago' => 'transferencia', 'fecha' => '2026-12-03']);
cc_compra($dbPagos, ['ncf' => 'E310000000201', 'rnc_proveedor' => '101023456', 'total' => '1180.00', 'tipo_pago' => 1, 'fecha' => '2026-12-03']);
// A crédito: se le pagará abajo, y una nota de crédito se le aplica sola.
$gCredito = cc_compra($dbPagos, ['ncf' => 'E310000000202', 'total' => '1000.00', 'fecha' => '2026-12-04']);
// Dice contado, pero su e-CF recibido dice crédito: se debe.
cc_compra($dbPagos, ['ncf' => 'E310000000203', 'tipo_pago' => 1, 'fecha' => '2026-12-05']);
cc_recibido_de_compra($dbPagos, ['e_ncf' => 'E310000000203']);
// De contado pero anterior al arranque, y una E34: no son pagos.
cc_compra($dbPagos, ['ncf' => 'E310000000204', 'tipo_pago' => 1, 'fecha' => '2026-11-28']);
cc_compra($dbPagos, ['tipo_gasto' => 'E34', 'ncf' => 'E340000000205', 'tipo_pago' => 1]);
// Un gasto menor sin proveedor.
cuentas_gasto($dbPagos, ['categoria' => 'gastos_menores', 'tipo_gasto' => 'E43', 'ncf' => 'E430000000206', 'rnc_proveedor' => null,
    'nombre_proveedor' => 'Gasto menor', 'total' => '150.00', 'tipo_pago' => 1, 'metodo_pago' => 'efectivo', 'fecha' => '2026-12-20',
    'es_auto_emision' => 1, 'estado_dgii' => 'ACEPTADO']);
// Una E41 de contado que la DGII rechazó y que se registró otra vez.
$e41 = ['tipo_gasto' => 'E41', 'rnc_proveedor' => '00112345678', 'nombre_proveedor' => 'Informal Pedro', 'total' => '200.00', 'tipo_pago' => 1, 'es_auto_emision' => 1];
cc_compra($dbPagos, $e41 + ['ncf' => 'E410000000207', 'estado_dgii' => 'RECHAZADO', 'fecha' => '2026-12-06']);
cc_compra($dbPagos, $e41 + ['ncf' => 'E410000000208', 'estado_dgii' => 'ACEPTADO', 'fecha' => '2026-12-07']);
// Una cuenta que quedará anulada con su pago, y un proveedor que solo llegó por e-CF (no está en el catálogo).
$rAnulada = cc_recibido_de_compra($dbPagos, ['e_ncf' => 'E310000000209', 'fecha_emision' => '2026-12-08']);
$rCaribe = cuentas_recibido($dbPagos, ['e_ncf' => 'E310000000210', 'rnc_emisor' => '132000001', 'razon_social_emisor' => 'Distribuidora Caribe']);
$mPagos->sincronizar();
$cuentaDe = static fn(string $columna, int $id): int => (int) cc_cuenta($dbPagos, $columna, $id)['id'];
$idCredito = $cuentaDe('gasto_id', $gCredito);
$mPagos->registrarAbono('pagar', $idCredito, cc_datos(50000, ['metodo' => 'efectivo', 'fecha' => '2026-12-10', 'observaciones' => 'Primer pago']), 1);
$mPagos->registrarAbono('pagar', $idCredito, cc_datos(10000, ['metodo' => 'retencion', 'fecha' => '2026-12-11']), 1);
$mal = $mPagos->registrarAbono('pagar', $idCredito, cc_datos(5000, ['fecha' => '2026-12-12']), 1);
$mPagos->anularAbono('pagar', $mal[1]['abono']['id'], 'Era de otra compra', 1);
$mPagos->registrarAbono('pagar', $cuentaDe('recibido_id', $rAnulada), cc_datos(7000, ['fecha' => '2026-12-13']), 1);
$malCaribe = $mPagos->registrarAbono('pagar', $cuentaDe('recibido_id', $rCaribe), cc_datos(3000, ['fecha' => '2026-12-14']), 1);
$mPagos->anularAbono('pagar', $malCaribe[1]['abono']['id'], null, 1);
$dbPagos->exec("UPDATE ecf_recibidos SET aprobacion_comercial = 'RECHAZADO' WHERE id = {$rAnulada}");
cuentas_recibido($dbPagos, ['tipo_ecf' => '34', 'e_ncf' => 'E340000000211', 'fecha_emision' => '2026-12-15',
    'xml_firmado' => cuentas_xml(200, ['ncf_modificado' => 'E310000000202'])]);
$mPagos->sincronizar();

wa_chk('la nota de crédito se aplicó sola a la cuenta', count(cc_automaticos($dbPagos, $idCredito)) === 1);
$lista = cc_pagos($mPagos);
wa_chk('salen los pagos, lo de contado y el gasto menor, cada uno una vez; lo anulado, tachado', cc_lineas($lista['filas']) === [
    'abono E310000000202 100.00',
    'abono E310000000202 50.00 anulado (Era de otra compra)',
    'abono E310000000202 500.00',
    'abono E310000000209 70.00 anulado (Cuenta anulada)',
    'abono E310000000210 30.00 anulado ()',
    'contado E310000000201 1180.00',
    'contado E410000000207 200.00 anulado (La DGII no la aceptó)',
    'contado E410000000208 200.00',
    'contado E430000000206 150.00',
], cc_lineas($lista['filas']));
wa_chk('de la más nueva a la más vieja', array_column($lista['filas'], 'fecha') === ['2026-12-20', '2026-12-14', '2026-12-13', '2026-12-12',
    '2026-12-11', '2026-12-10', '2026-12-07', '2026-12-06', '2026-12-03'], array_column($lista['filas'], 'fecha'));
$porLinea = static fn(string $tipo, string $documento, float $monto): ?array => array_values(array_filter($lista['filas'],
    static fn(array $f): bool => $f['tipo'] === $tipo && $f['documento'] === $documento && $f['monto'] === $monto))[0] ?? null;
$f = $porLinea('contado', 'E310000000201', 1180.0);
wa_chk('una fila de contado lleva su compra, la forma y el proveedor', $f !== null && $f['cuenta_id'] === null && is_int($f['gasto_id'])
    && $f['metodo'] === 'transferencia' && $f['proveedor'] === ['nombre' => 'Suplidora X', 'rnc' => '101023456'] && $f['observaciones'] === null, $f);
$f = $porLinea('abono', 'E310000000202', 500.0);
wa_chk('una fila de abono lleva su cuenta, la compra, la forma y la nota', $f !== null && $f['cuenta_id'] === $idCredito && $f['gasto_id'] === $gCredito
    && $f['metodo'] === 'efectivo' && $f['observaciones'] === 'Primer pago' && !$f['anulado'] && $f['anulado_motivo'] === null, $f);
wa_chk('de contado sin forma guardada: null', ($porLinea('contado', 'E410000000208', 200.0) ?? [])['metodo'] === null);
wa_chk('totales: lo pagado y, aparte, lo que no es dinero', $lista['totales'] === ['pagado' => '2030.00', 'no_monetario' => '100.00'], $lista['totales']);
wa_chk('proveedores: cada uno una vez, por nombre', $lista['proveedores'] === [['nombre' => 'Distribuidora Caribe', 'rnc' => '132000001'],
    ['nombre' => 'Gasto menor', 'rnc' => null], ['nombre' => 'Informal Pedro', 'rnc' => '00112345678'], ['nombre' => 'Suplidora X', 'rnc' => '101023456']],
    $lista['proveedores']);
$x = cc_pagos($mPagos, ['proveedor_rnc' => '1-01-02345-6']);
wa_chk('filtrar por RNC con guiones da lo mismo que sin ellos, y la lista de proveedores sigue completa', $x === cc_pagos($mPagos, ['proveedor_rnc' => '101023456'])
    && count($x['filas']) === 5 && count($x['proveedores']) === 4 && $x['totales'] === ['pagado' => '1680.00', 'no_monetario' => '100.00'], $x);
wa_chk('filtrar por proveedor sin RNC y por número de factura (en minúsculas)',
    cc_lineas(cc_pagos($mPagos, ['proveedor' => 'gasto menor'])['filas']) === ['contado E430000000206 150.00']
    && cc_lineas(cc_pagos($mPagos, ['documento' => 'e310000000201'])['filas']) === ['contado E310000000201 1180.00']);
$x = cc_pagos($mPagos, ['desde' => '2026-12-10', 'hasta' => '2026-12-12']);
wa_chk('«Desde» y «Hasta» incluyen sus días', array_column($x['filas'], 'fecha') === ['2026-12-12', '2026-12-11', '2026-12-10'], array_column($x['filas'], 'fecha'));
$x = cc_pagos($mPagos, ['pageSize' => '1', 'page' => '2']);
wa_chk('paginado: la segunda fila y los totales de todo el filtro', count($x['filas']) === 1 && $x['filas'][0]['documento'] === 'E310000000210'
    && $x['totales'] === ['pagado' => '2030.00', 'no_monetario' => '100.00']
    && $x['pagination'] === ['page' => 2, 'pageSize' => 1, 'total' => 9, 'totalPages' => 9], $x);
wa_chk('«Desde» después de «Hasta» o una fecha rara: 422',
    CuentaReglas::validarFiltrosPagos(['desde' => '2026-12-12', 'hasta' => '2026-12-10']) === ['error', CuentaReglas::MSG_DESDE_HASTA, 422]
    && CuentaReglas::validarFiltrosPagos(['hasta' => '12/12/2026']) === ['error', CuentaReglas::MSG_FECHA, 422]);
wa_chk('la ruta pagos existe solo en cuentas-pagar', CuentaReglas::ruta('GET', '/api/cuentas-pagar/pagos', 'cuentas-pagar')['accion'] === 'pagos'
    && CuentaReglas::ruta('POST', '/api/cuentas-pagar/pagos', 'cuentas-pagar')['accion'] === 'metodo'
    && CuentaReglas::ruta('GET', '/api/cuentas-cobrar/pagos', 'cuentas-cobrar')['accion'] === 'desconocida');
$posPagos = strpos($controlador, '->pagos(');
wa_chk('controlador: sincroniza antes de listar los pagos', $posPagos !== false && $posSync < $posPagos);
$r = cc_modelo(cuentas_base())->pagos(CuentaReglas::validarFiltrosPagos([])[1]);
wa_chk('sin fecha de arranque: lista vacía', $r[0] === 'success' && $r[1]['filas'] === [] && $r[1]['proveedores'] === []
    && $r[1]['totales'] === ['pagado' => '0.00', 'no_monetario' => '0.00'], $r);
// Dos «Juan Perez», uno sin RNC (gasto menor) y otro con cédula: el filtro por nombre trae solo al que no tiene RNC.
$dbJuan = cc_base();
cuentas_gasto($dbJuan, ['categoria' => 'gastos_menores', 'tipo_gasto' => 'E43', 'ncf' => 'E430000000301', 'rnc_proveedor' => null,
    'nombre_proveedor' => 'Juan Perez', 'total' => '100.00', 'tipo_pago' => 1, 'es_auto_emision' => 1, 'estado_dgii' => 'ACEPTADO']);
cc_compra($dbJuan, ['tipo_gasto' => 'E41', 'ncf' => 'E410000000302', 'rnc_proveedor' => '00112345678', 'nombre_proveedor' => 'Juan Perez',
    'total' => '300.00', 'tipo_pago' => 1, 'es_auto_emision' => 1, 'estado_dgii' => 'ACEPTADO']);
$x = cc_pagos(cc_modelo($dbJuan), ['proveedor' => 'juan perez']);
wa_chk('filtrar por un proveedor sin RNC no mezcla al del mismo nombre con RNC', cc_lineas($x['filas']) === ['contado E430000000301 100.00']
    && $x['totales']['pagado'] === '100.00' && count($x['proveedores']) === 2, $x);
// Lo que la DGII no aceptó tampoco suma en E43 ni E47, ni con NO_ENCONTRADO, ni en una E41 a crédito pasada a contado.
$dbRech = cc_base();
$mRech = cc_modelo($dbRech);
$propio = ['es_auto_emision' => 1, 'rnc_proveedor' => '00112345678'];
cuentas_gasto($dbRech, ['categoria' => 'gastos_menores', 'tipo_gasto' => 'E43', 'ncf' => 'E430000000311', 'total' => '10.00', 'tipo_pago' => 1,
    'estado_dgii' => 'RECHAZADO'] + $propio);
cc_compra($dbRech, ['tipo_gasto' => 'E47', 'ncf' => 'E470000000312', 'total' => '20.00', 'tipo_pago' => 1, 'estado_dgii' => 'NO_ENCONTRADO'] + $propio);
$gRech = cc_compra($dbRech, ['tipo_gasto' => 'E41', 'ncf' => 'E410000000313', 'total' => '30.00', 'estado_dgii' => 'RECHAZADO'] + $propio);
$mRech->sincronizar();
$p = $mRech->registrarAbono('pagar', (int) cc_cuenta($dbRech, 'gasto_id', $gRech)['id'], cc_datos(3000, ['fecha' => '2026-12-10']), 1);
$mRech->anularAbono('pagar', $p[1]['abono']['id'], null, 1);
$dbRech->exec("UPDATE gastos SET tipo_pago = 1, fecha_limite_pago = NULL WHERE id = {$gRech}");
$mRech->sincronizar();
$x = cc_pagos($mRech);
wa_chk('nada de lo no aceptado suma: E43, E47 no encontrada y una E41 a crédito pasada a contado', cc_lineas($x['filas']) === [
    'abono E410000000313 30.00 anulado (Cuenta anulada)',
    'contado E410000000313 30.00 anulado (La DGII no la aceptó)',
    'contado E430000000311 10.00 anulado (La DGII no la aceptó)',
    'contado E470000000312 20.00 anulado (La DGII no la aceptó)',
] && $x['totales'] === ['pagado' => '0.00', 'no_monetario' => '0.00'], $x);
$sin047 = cc_base();
cc_compra($sin047, ['tipo_pago' => 1]);
$sin047->exec('ALTER TABLE gastos DROP COLUMN metodo_pago');
$x = cc_pagos(cc_modelo($sin047));
wa_chk('en una base sin la 047 la compra sale igual, sin forma', count($x['filas']) === 1 && $x['filas'][0]['metodo'] === null, $x);

// ===========================================================================
// Parte 10 — Respuestas de ejemplo para la web (--fixtures=<carpeta>)
// ===========================================================================
// Cada respuesta sale del modelo, con el mismo sobre que le pone cuentasController, asi que la web prueba sus esquemas
// contra lo que la API manda de verdad.
echo "\n== Parte 10: respuestas de ejemplo ==\n";
$db = cc_base();
$cliente = cc_cliente($db);
$m = cc_modelo($db);
// Parcial: E31 con retencion de ITBIS, una nota de credito aplicada sola, un abono anulado y uno vigente.
$parcial = cuentas_factura($db, ['e_ncf' => 'E310000000101', 'total' => '50000.00', 'client_id' => $cliente, 'client_name' => 'ACME Dominicana SRL',
    'date' => '2026-12-16 09:00:00', 'xml_firmado' => cuentas_xml(50000, ['tipo_pago' => 2, 'fecha_limite' => '15-01-2027', 'itbis_retenido' => 1350])]);
cc_nota($db, 'E310000000101', 2000, ['e_ncf' => 'E340000000101', 'date' => '2026-12-18 09:00:00']);
// Pendiente, Saldada y Anulada (con abonos, asi que lleva aviso): facturas simples.
cc_simple($db, ['NCF' => 'B0100000102', 'total' => '8200.00', 'date' => '2026-12-12 09:00:00']);
$saldada = cc_simple($db, ['NCF' => 'B0100000103', 'total' => '3000.00', 'date' => '2026-12-03 09:00:00', 'client_name' => 'Comercial Ruiz']);
$anulada = cc_simple($db, ['NCF' => 'B0100000104', 'total' => '6000.00', 'date' => '2026-12-04 09:00:00', 'client_name' => 'Ferretería Díaz']);
$m->sincronizar();
$idDe = static fn(int $factura): int => (int) cc_cuenta($db, 'factura_id', $factura)['id'];
$otra = $m->registrarAbono('cobrar', $idDe($parcial), cc_datos(500000, ['observaciones' => 'Cheque equivocado', 'metodo' => 'cheque']), 1);
$m->anularAbono('cobrar', $otra[1]['abono']['id'], 'Se registró en la cuenta equivocada', 1);
$abono = $m->registrarAbono('cobrar', $idDe($parcial), cc_datos(1800000, ['observaciones' => 'Transferencia BHD']), 1);
$m->registrarAbono('cobrar', $idDe($saldada), cc_datos(15000, ['metodo' => 'retencion', 'fecha' => '2026-12-18']), 1);
$m->registrarAbono('cobrar', $idDe($saldada), cc_datos(285000, ['metodo' => 'efectivo']), 1);
$m->registrarAbono('cobrar', $idDe($anulada), cc_datos(100000), 1);
$db->exec("UPDATE facturas SET tipo_pago = 'cash' WHERE id = {$anulada}");
// Vencida: un saldo inicial.
$saldo = $m->crearSaldo('cobrar', cc_saldo($cliente, ['fecha' => '2026-11-01', 'fecha_vencimiento' => '2026-11-05', 'monto_c' => 820000]), 1);

$aviso = $m->sincronizar();
$lista = $m->listar('cobrar', cc_filtros(['estado' => 'todas']))[1];
$porEstado = array_column($lista['filas'], null, 'estado');
ksort($porEstado);
wa_chk('la lista de ejemplo trae los cinco estados', array_keys($porEstado) === ['Anulada', 'Parcial', 'Pendiente', 'Saldada', 'Vencida'], array_column($lista['filas'], 'estado', 'documento'));
wa_chk('...y la anulada con abonos lleva su aviso', ($porEstado['Anulada']['aviso'] ?? null) === cuentaModel::AVISO_ANULADA_CON_ABONOS, $porEstado['Anulada'] ?? null);
$detalle = $m->detalle('cobrar', $idDe($parcial))[1];
wa_chk('el detalle de ejemplo trae el abono automático, el anulado, la nota y la retención',
    count(array_filter($detalle['abonos'], static fn(array $a): bool => $a['automatico'])) === 1
    && count(array_filter($detalle['abonos'], static fn(array $a): bool => $a['anulado'])) === 1
    && ($detalle['notas'][0]['ncf'] ?? null) === 'E340000000101' && $detalle['desglose']['retencion_itbis'] === 1350.0
    && $detalle['cuenta']['estado'] === 'Parcial', $detalle);

$extra = ['arranque' => $m->arranque(), 'aviso' => $aviso];
$fx = [
    'lista' => $lista + $extra,
    'resumen' => $m->resumen('cobrar')[1] + $extra,
    'estado-cuenta' => $m->estadoCuenta('cobrar', ['client_id' => $cliente])[1] + $extra,
    'detalle' => $detalle,
    'arranque' => ['fecha_arranque' => $m->arranque(), 'editable' => $m->arranqueEditable(true)],
    'abono' => $abono[1],
    'saldo' => $saldo[1],
    'pagos' => cc_pagos($mPagos) + ['arranque' => $mPagos->arranque(), 'aviso' => null],
];
wa_chk('las respuestas de ejemplo salen sin errores', !in_array(null, $fx, true) && $abono[0] === 'success' && $saldo[0] === 'success' && $aviso === null
    && $fx['estado-cuenta']['tercero']['nombre'] === 'ACME Dominicana SRL', [$abono, $saldo, $aviso]);
$carpetaFixtures = wa_arg('fixtures');
if ($carpetaFixtures !== null && $carpetaFixtures !== '') {
    if (!is_dir($carpetaFixtures)) {
        mkdir($carpetaFixtures, 0777, true);
    }
    foreach ($fx as $nombre => $datos) {
        file_put_contents($carpetaFixtures . '/' . $nombre . '.json',
            json_encode(['status' => true, 'data' => $datos], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n");
    }
    echo "  (respuestas de ejemplo escritas en {$carpetaFixtures}: " . implode(', ', array_keys($fx)) . ")\n";
}

wa_fin();
