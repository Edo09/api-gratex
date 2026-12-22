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

wa_fin();
