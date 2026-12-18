<?php
/**
 * test_reporte_ventas_modelo.php — El reporte de ventas ampliado (docs/specs/reporte-ventas-ampliado.md), la parte
 * del modelo: ReporteVentasModel sobre SQLite en memoria, sin servidor, sin MySQL y sin tocar la .env.
 *
 * Los datos salen de tools/lib_reporte_ventas_sqlite.php: 18 facturas, 12 que cuentan como venta y 6 que no. Cada
 * seccion fija una parte del reporte. La primera es la CARACTERIZACION de las cuatro vistas que ya existian
 * (documento, cliente, forma_pago, usuario): lo que devuelven no cambia con el reporte ampliado, asi que sus
 * numeros se fijan aqui sobre la logica sin tocar y se mantienen en verde en cada tarea.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_reporte_ventas_modelo.php   (sin pdo_sqlite imprime [SALTA] y sale con 0)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';

if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite (php -d extension=pdo_sqlite tools/test_reporte_ventas_modelo.php)\n";
    exit(0);
}

// El mapa de usuarios sale de la tabla users de la conexion (un solo tenant) y el ambiente activo es 'ecf'.
putenv('MULTI_TENANT_ENABLED=false');
putenv('DGII_ECF_ENVIRONMENT=ecf');

require_once __DIR__ . '/lib_reporte_ventas_sqlite.php';
require_once __DIR__ . '/../src/Models/ReporteVentasModel.php';

/** El modelo sobre $pdo, o sobre una base de mentira nueva. */
function rv_modelo(?PDO $pdo = null): ReporteVentasModel
{
    return new ReporteVentasModel($pdo ?? reporteVentasSqlite());
}

/**
 * Una cadena 'a|b|c' por fila con los $campos pedidos: base, itbis y total con dos decimales, unidades sin ceros
 * de sobra (26.5, 34, -2) y null como ''.
 * @return string[]
 */
function rv_filas(array $filas, array $campos): array
{
    $salida = [];
    foreach ($filas as $fila) {
        $partes = [];
        foreach ($campos as $campo) {
            $valor = $fila[$campo] ?? null;
            if (in_array($campo, ['base', 'itbis', 'total'], true)) {
                $partes[] = number_format((float) $valor, 2, '.', '');
            } elseif ($campo === 'unidades') {
                $partes[] = rtrim(rtrim(number_format((float) $valor, 3, '.', ''), '0'), '.');
            } else {
                $partes[] = $valor === null ? '' : (string) $valor;
            }
        }
        $salida[] = implode('|', $partes);
    }
    return $salida;
}

/** El id de cada fila del detalle. */
function rv_ids(array $filas): array
{
    return array_map(static fn(array $f): int => (int) $f['id'], $filas);
}

/** true si las filas de una vista agrupada suman los totales (base, itbis y total) con 0.005 de margen. */
function rv_invariante(array $reporte): bool
{
    foreach (['base', 'itbis', 'total'] as $campo) {
        $suma = 0.0;
        foreach ($reporte['filas'] as $fila) {
            $suma += $fila[$campo];
        }
        if (abs($suma - $reporte['totales'][$campo]) > 0.005) {
            return false;
        }
    }
    return true;
}

// ---------------------------------------------------------------------------
echo "== Caracterizacion de las cuatro vistas que ya existian ==\n";

$r = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'documento');
wa_chk('documento: ids en orden de fecha y sin los excluidos', rv_ids($r['filas']) === [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], rv_ids($r['filas']));
// Los 17 campos de siempre van primero y en su orden; el reporte ampliado agrega vendedor y caja al final.
wa_chk('documento: los 17 campos de siempre, en su orden', array_slice(array_keys($r['filas'][0]), 0, 17) === [
    'id', 'fecha', 'documento', 'tipo', 'estado', 'client_id', 'cliente', 'cliente_rnc', 'tipo_pago', 'forma_pago',
    'user_id', 'usuario', 'es_devolucion', 'sin_lineas', 'base', 'itbis', 'total',
], array_keys($r['filas'][0]));
$filasDocumento = rv_filas($r['filas'], ['id', 'tipo', 'estado', 'base', 'itbis', 'total', 'usuario']);
wa_chk('documento: filas', $filasDocumento === [
    '1|E31|ACEPTADO|1500.00|90.00|1590.00|Luis Gómez',     '2|Simple|PENDIENTE|200.00|0.00|200.00|Ana Pérez',
    '3|E32|ACEPTADO|400.00|72.00|472.00|Luis Gómez',       '4|E31|ACEPTADO|1400.00|180.00|1580.40|Luis Gómez',
    '5|E33|ACEPTADO|100.00|18.00|118.00|Luis Gómez',       '6|E34|ACEPTADO|-200.00|-36.00|-236.00|Luis Gómez',
    '7|E34|ACEPTADO|-150.00|-27.00|-177.00|Luis Gómez',    '8|E31|ACEPTADO|1500.00|270.00|1770.00|Luis Gómez',
    '9|E32|ACEPTADO|2000.00|0.00|2000.00|Admin Uno',       '10|E32|ACEPTADO|600.00|108.00|708.00|Admin Uno',
    '11|E32|ENVIO_INCIERTO|100.00|18.00|118.00|Admin Uno', '12|E31|ACEPTADO|5000.00|0.00|5000.00|Sin usuario',
], $filasDocumento);
wa_chk(
    'totales (cantidad, base, itbis, total)',
    [$r['totales']['cantidad'], $r['totales']['base'], $r['totales']['itbis'], $r['totales']['total']] === [12, 12450.0, 693.0, 13143.4],
    $r['totales']
);
wa_chk(
    'advertencia: un documento sin lineas',
    count($r['advertencias']) === 1 && str_contains($r['advertencias'][0], '1 documento(s) sin líneas guardadas'),
    $r['advertencias']
);

// Vistas agrupadas: clave|etiqueta|cantidad|base|itbis|total (una clave null se imprime vacia).
$camposGrupo = ['clave', 'etiqueta', 'cantidad', 'base', 'itbis', 'total'];

$g = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'cliente');
$filasCliente = rv_filas($g['filas'], $camposGrupo);
wa_chk('cliente: grupos', $filasCliente === [
    '1|Ferretería Alfa SRL|5|7800.00|252.00|8052.40', '|Consumidor Final|3|2700.00|126.00|2826.00',
    '2|Beta Comercial|3|1550.00|243.00|1793.00',      '|Juan Consumidor|1|400.00|72.00|472.00',
], $filasCliente);
wa_chk('cliente: cada fila lleva el RNC', rv_filas($g['filas'], ['cliente_rnc']) === ['101000001', '', '131000002', ''], rv_filas($g['filas'], ['cliente_rnc']));
wa_chk('cliente: las filas suman los totales', rv_invariante($g), [$g['filas'], $g['totales']]);

$g = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'forma_pago');
$filasPago = rv_filas($g['filas'], $camposGrupo);
wa_chk('forma_pago: grupos', $filasPago === [
    '1|Contado|10|10850.00|513.00|11363.00', '2|Crédito|2|1600.00|180.00|1780.40',
], $filasPago);
wa_chk('forma_pago: las filas suman los totales', rv_invariante($g), [$g['filas'], $g['totales']]);

$g = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'usuario');
$filasUsuario = rv_filas($g['filas'], $camposGrupo);
wa_chk('usuario: grupos', $filasUsuario === [
    '3|Luis Gómez|7|4550.00|567.00|5117.40', '|Sin usuario|1|5000.00|0.00|5000.00',
    '1|Admin Uno|3|2700.00|126.00|2826.00',  '2|Ana Pérez|1|200.00|0.00|200.00',
], $filasUsuario);
wa_chk('usuario: las filas suman los totales', rv_invariante($g), [$g['filas'], $g['totales']]);

// ---------------------------------------------------------------------------
echo "\n== Una sola pasada sobre los documentos ==\n";

// fetchDocumentos es privado: se llama por reflexion, como lo hace tools/test_write_ahead_puro.php (seccion 10).
$generador = (new ReflectionMethod(ReporteVentasModel::class, 'fetchDocumentos'))->invoke(rv_modelo(), RV_DESDE, RV_HASTA);
wa_chk('fetchDocumentos es un Generator', $generador instanceof Generator, is_object($generador) ? get_class($generador) : gettype($generador));

// ---------------------------------------------------------------------------
echo "\n== Quien vendio y donde: vendedor, caja y tipo ==\n";

wa_chk(
    'AGRUPACIONES: las cuatro de siempre y despues vendedor, caja y tipo',
    array_slice(ReporteVentasModel::AGRUPACIONES, 0, 7) === ['documento', 'cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo']
);

$vendedor = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'vendedor');
$filas = rv_filas($vendedor['filas'], $camposGrupo);
wa_chk('vendedor: grupos', $filas === [
    'usr:3|Luis Gómez|7|4550.00|567.00|5117.40', 'sin|Sin vendedor|1|5000.00|0.00|5000.00',
    'pos:1|Carla Cajera|1|2000.00|0.00|2000.00', 'usr:2|Ana Pérez|2|800.00|108.00|908.00',
    'pos:9|Empleado #9|1|100.00|18.00|118.00',
], $filas);
wa_chk('vendedor: las filas suman los totales', rv_invariante($vendedor), [$vendedor['filas'], $vendedor['totales']]);

$usuario = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'usuario');
wa_chk(
    'usuario sigue mostrando a «Admin Uno» (el administrador del POS) con 3 documentos; vendedor ya no lo tiene',
    in_array('1|Admin Uno|3', rv_filas($usuario['filas'], ['clave', 'etiqueta', 'cantidad']), true)
        && !in_array('Admin Uno', array_column($vendedor['filas'], 'etiqueta'), true)
);

$caja = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'caja');
$filas = rv_filas($caja['filas'], $camposGrupo);
wa_chk('caja: grupos', $filas === [
    'sin|Sin caja (fuera del POS)|9|9750.00|567.00|10317.40', '1|Caja 1|2|2100.00|18.00|2118.00', '2|Caja 2|1|600.00|108.00|708.00',
], $filas);
wa_chk('caja: las filas suman los totales', rv_invariante($caja), [$caja['filas'], $caja['totales']]);
wa_chk(
    'caja: las claves son texto',
    array_map('gettype', array_column($caja['filas'], 'clave')) === ['string', 'string', 'string'],
    array_column($caja['filas'], 'clave')
);

$tipo = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'tipo');
$filas = rv_filas($tipo['filas'], $camposGrupo);
wa_chk('tipo: grupos con su etiqueta', $filas === [
    'E31|E31 · Crédito fiscal|4|9400.00|540.00|9940.40', 'E32|E32 · Consumo|4|3100.00|198.00|3298.00',
    'Simple|Factura simple|1|200.00|0.00|200.00',        'E33|E33 · Nota de débito|1|100.00|18.00|118.00',
    'E34|E34 · Nota de crédito|2|-350.00|-63.00|-413.00',
], $filas);
wa_chk('tipo: las filas suman los totales', rv_invariante($tipo), [$tipo['filas'], $tipo['totales']]);

// El detalle gana vendedor y caja, al final y sin mover los 17 campos de siempre.
$detalle = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'documento');
$sc = 'Sin caja (fuera del POS)';
wa_chk('documento: gana vendedor y caja, en ese orden y al final', array_slice(array_keys($detalle['filas'][0]), 17) === ['vendedor', 'caja'], array_keys($detalle['filas'][0]));
$filasVendedorCaja = rv_filas($detalle['filas'], ['id', 'vendedor', 'caja']);
wa_chk('documento: vendedor y caja de cada fila', $filasVendedorCaja === [
    '1|Luis Gómez|' . $sc, '2|Ana Pérez|' . $sc, '3|Luis Gómez|' . $sc, '4|Luis Gómez|' . $sc, '5|Luis Gómez|' . $sc,
    '6|Luis Gómez|' . $sc, '7|Luis Gómez|' . $sc, '8|Luis Gómez|' . $sc, '9|Carla Cajera|Caja 1', '10|Ana Pérez|Caja 2',
    '11|Empleado #9|Caja 1', '12|Sin vendedor|' . $sc,
], $filasVendedorCaja);

// Identidad y nombres que no se pueden resolver, cada caso sobre una base nueva.
$unDia = rv_modelo()->reporte('2026-12-05', '2026-12-05', 'vendedor');
wa_chk('vendedor, un solo dia: Carla (del POS) y Ana (ligada al usuario 2)', rv_filas($unDia['filas'], $camposGrupo) === [
    'pos:1|Carla Cajera|1|2000.00|0.00|2000.00', 'usr:2|Ana Pérez|1|600.00|108.00|708.00',
], rv_filas($unDia['filas'], $camposGrupo));

$pdo = reporteVentasSqlite();
$pdo->exec('UPDATE pos_empleados SET user_id = 99 WHERE id = 2');
$porClave = array_column(rv_modelo($pdo)->reporte(RV_DESDE, RV_HASTA, 'vendedor')['filas'], null, 'clave');
wa_chk(
    'vendedor: Ana ligada a un usuario que ya no existe sale como usr:99 con el nombre del empleado, y usr:2 conserva solo su documento',
    isset($porClave['usr:99'], $porClave['usr:2'])
        && rv_filas([$porClave['usr:99']], $camposGrupo) === ['usr:99|Ana P.|1|600.00|108.00|708.00']
        && rv_filas([$porClave['usr:2']], $camposGrupo) === ['usr:2|Ana Pérez|1|200.00|0.00|200.00'],
    $porClave
);

$pdo = reporteVentasSqlite();
$pdo->exec('DROP TABLE users');
[$sinNombres, $errorSinNombres, $logSinNombres] = wa_con_log(static fn(): array => rv_modelo($pdo)->reporte(RV_DESDE, RV_HASTA, 'vendedor'));
wa_chk(
    'sin la tabla de usuarios el reporte sale igual: mismas claves, usr:3 se llama «Usuario #3»',
    $errorSinNombres === null
        && array_column($sinNombres['filas'], 'clave') === ['usr:3', 'sin', 'pos:1', 'usr:2', 'pos:9']
        && array_column($sinNombres['filas'], 'etiqueta', 'clave')['usr:3'] === 'Usuario #3'
        && str_contains($logSinNombres, 'no se pudieron leer los nombres de usuario'),
    [$errorSinNombres === null ? null : $errorSinNombres->getMessage(), $sinNombres['filas'] ?? null, $logSinNombres]
);

try {
    rv_modelo()->reporte('2027-01-01', '2027-01-31', 'inexistente');
    $fallaVistaInexistente = false;
} catch (InvalidArgumentException) {
    $fallaVistaInexistente = true;
}
wa_chk('una vista que no existe falla aunque no haya ventas en el rango', $fallaVistaInexistente);

// ---------------------------------------------------------------------------
echo "\n== Vistas de tiempo: dia, mes y hora ==\n";

wa_chk(
    'AGRUPACIONES: gana dia, mes y hora',
    array_slice(ReporteVentasModel::AGRUPACIONES, 0, 10) === ['documento', 'cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo', 'dia', 'mes', 'hora']
);

$dia = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'dia');
$filas = rv_filas($dia['filas'], $camposGrupo);
wa_chk('dia: un grupo por dia con ventas, en orden de fecha y sin rellenar el 2026-12-06', $filas === [
    '2026-11-30|30/11/2026|1|1500.00|90.00|1590.00',  '2026-12-01|01/12/2026|2|600.00|72.00|672.00',
    '2026-12-02|02/12/2026|2|1500.00|198.00|1698.40', '2026-12-03|03/12/2026|2|-350.00|-63.00|-413.00',
    '2026-12-04|04/12/2026|1|1500.00|270.00|1770.00', '2026-12-05|05/12/2026|2|2600.00|108.00|2708.00',
    '2026-12-07|07/12/2026|2|5100.00|18.00|5118.00',
], $filas);
wa_chk('dia: las filas suman los totales', rv_invariante($dia), [$dia['filas'], $dia['totales']]);

$mes = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'mes');
$filas = rv_filas($mes['filas'], $camposGrupo);
wa_chk('mes: el ultimo segundo de noviembre queda en noviembre y el resto en diciembre', $filas === [
    '2026-11|Nov 2026|1|1500.00|90.00|1590.00', '2026-12|Dic 2026|11|10950.00|603.00|11553.40',
], $filas);
wa_chk('mes: las filas suman los totales', rv_invariante($mes), [$mes['filas'], $mes['totales']]);

$hora = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'hora');
$filas = rv_filas($hora['filas'], ['clave', 'etiqueta', 'cantidad', 'total']);
wa_chk('hora: 23:59:59 cae en 23, 00:00:01 en 00 y 00:00:00 en «Sin hora registrada», al final', $filas === [
    '00|00:00–00:59|1|472.00',   '08|08:00–08:59|1|1770.00',  '09|09:00–09:59|1|-236.00', '10|10:00–10:59|1|1580.40',
    '11|11:00–11:59|1|118.00',   '12|12:00–12:59|2|2708.00',  '14|14:00–14:59|1|118.00',  '15|15:00–15:59|1|-177.00',
    '23|23:00–23:59|2|6590.00',  'sin|Sin hora registrada|1|200.00',
], $filas);
wa_chk('hora: las filas suman los totales', rv_invariante($hora), [$hora['filas'], $hora['totales']]);

$pdo = reporteVentasSqlite();
$pdo->exec("UPDATE facturas SET date = '2026-12-02' WHERE id = 4"); // una fecha sin parte de hora
$sinHora = array_column(rv_modelo($pdo)->reporte(RV_DESDE, RV_HASTA, 'hora')['filas'], null, 'clave')['sin'] ?? null;
wa_chk(
    'hora: una fecha sin parte de hora tambien va a «Sin hora registrada»',
    $sinHora !== null && rv_filas([$sinHora], ['clave', 'etiqueta', 'cantidad', 'total']) === ['sin|Sin hora registrada|2|1780.40'],
    $sinHora
);

$hastaSeis = rv_modelo()->reporte(RV_DESDE, '2026-12-06', 'documento');
wa_chk(
    'hasta es inclusivo y el 07/12 queda fuera: hasta 2026-12-06 sobran los documentos 11 y 12 (total 8025.40)',
    rv_ids($hastaSeis['filas']) === [1, 2, 3, 4, 5, 6, 7, 8, 9, 10] && $hastaSeis['totales']['total'] === 8025.4,
    [rv_ids($hastaSeis['filas']), $hastaSeis['totales']]
);

// El reloj: antes del 2026-11-04 la fecha se guardo en hora del hosting; solo la vista por hora lo nota.
$textoReloj = 'Las ventas anteriores al 04/11/2026 se guardaron con la hora del hosting (1 o 2 horas menos que la de República Dominicana): la vista por hora las muestra corridas.';
wa_chk('hora desde antes del 2026-11-05: avisa del reloj del hosting', in_array($textoReloj, rv_modelo()->reporte('2026-11-04', RV_HASTA, 'hora')['advertencias'], true));
wa_chk('hora desde el 2026-11-05: sin aviso del reloj', !in_array($textoReloj, rv_modelo()->reporte('2026-11-05', RV_HASTA, 'hora')['advertencias'], true));
wa_chk('dia desde antes del 2026-11-05: sin aviso del reloj (solo afecta a la vista por hora)', !in_array($textoReloj, rv_modelo()->reporte('2026-11-04', RV_HASTA, 'dia')['advertencias'], true));

// ---------------------------------------------------------------------------
echo "\n== Totales: devoluciones y descuentos ==\n";

$r = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'documento');
wa_chk('totales: seis claves, en orden', array_keys($r['totales']) === ['cantidad', 'base', 'itbis', 'total', 'devoluciones', 'descuentos'], array_keys($r['totales']));
wa_chk(
    'devoluciones 413.00 y descuentos 150.00 (el 20.00 de la nota de credito no suma; el documento sin lineas aporta 0)',
    [$r['totales']['devoluciones'], $r['totales']['descuentos']] === [413.0, 150.0],
    $r['totales']
);

$distintos = [];
foreach (ReporteVentasModel::AGRUPACIONES as $vista) {
    $distintos[$vista] = rv_modelo()->reporte(RV_DESDE, RV_HASTA, $vista)['totales'];
}
wa_chk('los totales son los mismos en cada vista', count(array_unique(array_map('json_encode', $distintos))) === 1, $distintos);

$soloNotas = rv_modelo()->reporte('2026-12-03', '2026-12-03', 'documento')['totales'];
wa_chk(
    'solo notas de credito (2026-12-03): devoluciones 413.00, descuentos 0.00 y total -413.00',
    [$soloNotas['cantidad'], $soloNotas['total'], $soloNotas['devoluciones'], $soloNotas['descuentos']] === [2, -413.0, 413.0, 0.0],
    $soloNotas
);

// Nada que reportar: cada vista devuelve sin filas y con los seis totales en 0.
$ceros = ['cantidad' => 0, 'base' => 0.0, 'itbis' => 0.0, 'total' => 0.0, 'devoluciones' => 0.0, 'descuentos' => 0.0];
foreach (ReporteVentasModel::AGRUPACIONES as $vista) {
    $vacio = rv_modelo()->reporte('2027-01-01', '2027-01-31', $vista);
    wa_chk("sin ventas, vista {$vista}: sin filas y los seis totales en 0", $vacio['filas'] === [] && $vacio['totales'] === $ceros, $vacio);
}

// ---------------------------------------------------------------------------
echo "\n== Los cinco filtros ==\n";

$conFiltros = static fn(array $filtros, string $vista = 'documento'): array => rv_modelo()->reporte(RV_DESDE, RV_HASTA, $vista, $filtros);

// [descripcion, filtros, ids de los documentos que quedan]
$casos = [
    ['cliente=1', ['cliente' => '1'], [1, 4, 5, 6, 12]],
    ['cliente=sin (consumidor final)', ['cliente' => 'sin'], [3, 9, 10, 11]],
    ['vendedor=usr:3', ['vendedor' => 'usr:3'], [1, 3, 4, 5, 6, 7, 8]],
    ['vendedor=usr:2 (lo que Ana digito y lo que cobro en el POS)', ['vendedor' => 'usr:2'], [2, 10]],
    ['vendedor=pos:1', ['vendedor' => 'pos:1'], [9]],
    ['vendedor=pos:9 (la fila del empleado ya no existe)', ['vendedor' => 'pos:9'], [11]],
    ['vendedor=sin', ['vendedor' => 'sin'], [12]],
    ['vendedor=usr:1 (el administrador del POS: lo que se vendio ahi no es suyo)', ['vendedor' => 'usr:1'], []],
    ['vendedor=pos:2 (Ana esta ligada al usuario 2: es usr:2)', ['vendedor' => 'pos:2'], []],
    ['forma_pago=2', ['forma_pago' => '2'], [2, 4]],
    ['tipo=E34', ['tipo' => 'E34'], [6, 7]],
    ['tipo=Simple', ['tipo' => 'Simple'], [2]],
    ['tipo=E31', ['tipo' => 'E31'], [1, 4, 8, 12]],
    ['caja=1', ['caja' => '1'], [9, 11]],
    ['caja=2', ['caja' => '2'], [10]],
    ['caja=sin (fuera del POS)', ['caja' => 'sin'], [1, 2, 3, 4, 5, 6, 7, 8, 12]],
    ['caja=99 (bien formada y que no existe: sale vacio, no es error)', ['caja' => '99'], []],
    ['vendedor=usr:2 y caja=2', ['vendedor' => 'usr:2', 'caja' => '2'], [10]],
    ['cliente=sin, tipo=E32 y caja=1', ['cliente' => 'sin', 'tipo' => 'E32', 'caja' => '1'], [9, 11]],
    ['cliente=1 y forma_pago=2', ['cliente' => '1', 'forma_pago' => '2'], [4]],
];
foreach ($casos as [$descripcion, $filtros, $esperados]) {
    $rf = $conFiltros($filtros);
    wa_chk("filtro {$descripcion}: documentos", rv_ids($rf['filas']) === $esperados, rv_ids($rf['filas']));
}

$rf = $conFiltros(['cliente' => '1']);
wa_chk(
    'cliente=1: los totales son los de sus documentos',
    [$rf['totales']['cantidad'], $rf['totales']['base'], $rf['totales']['itbis'], $rf['totales']['total'], $rf['totales']['devoluciones'], $rf['totales']['descuentos']]
        === [5, 7800.0, 252.0, 8052.4, 236.0, 50.0],
    $rf['totales']
);
$rf = $conFiltros(['cliente' => 'sin']);
wa_chk(
    'cliente=sin: total 3298.00, devoluciones 0.00 y descuentos 100.00',
    [$rf['totales']['total'], $rf['totales']['devoluciones'], $rf['totales']['descuentos']] === [3298.0, 0.0, 100.0],
    $rf['totales']
);
$rf = $conFiltros(['tipo' => 'E34']);
wa_chk('tipo=E34: devoluciones 413.00 y descuentos 0.00', [$rf['totales']['devoluciones'], $rf['totales']['descuentos']] === [413.0, 0.0], $rf['totales']);
$rf = $conFiltros(['caja' => '99']);
wa_chk('caja=99: los seis totales en 0', $rf['totales'] === $ceros, $rf['totales']);

$rf = $conFiltros(['cliente' => '1'], 'cliente');
wa_chk(
    'agrupar=cliente con cliente=1: una sola fila',
    rv_filas($rf['filas'], $camposGrupo) === ['1|Ferretería Alfa SRL|5|7800.00|252.00|8052.40'],
    rv_filas($rf['filas'], $camposGrupo)
);

// El filtro y la vista usan la misma regla: la clave de una fila agrupada es el valor del filtro.
foreach (['vendedor', 'caja', 'tipo'] as $vista) {
    $coinciden = true;
    $cuentas = [];
    foreach (rv_modelo()->reporte(RV_DESDE, RV_HASTA, $vista)['filas'] as $fila) {
        $filtrado = $conFiltros([$vista => $fila['clave']])['totales'];
        $cuentas[$fila['clave']] = [$filtrado['cantidad'], $filtrado['total'], $fila['cantidad'], $fila['total']];
        $coinciden = $coinciden && $filtrado['cantidad'] === $fila['cantidad'] && $filtrado['total'] === $fila['total'];
    }
    wa_chk("el filtro {$vista} y la vista {$vista} coinciden: cada fila, filtrada, da su cantidad y su total", $coinciden, $cuentas);
}

// Las etiquetas que acompañan a los filtros activos.
wa_chk('filtros: sin filtros es una lista vacia', $conFiltros([])['filtros'] === [], $conFiltros([])['filtros']);
$etiquetas = [
    ['caja', '2', 'Caja 2'], ['caja', 'sin', 'Sin caja (fuera del POS)'], ['caja', '99', 'Caja #99'],
    ['vendedor', 'usr:2', 'Ana Pérez'], ['vendedor', 'pos:1', 'Carla Cajera'], ['vendedor', 'pos:9', 'Empleado #9'], ['vendedor', 'sin', 'Sin vendedor'],
    ['cliente', '1', 'Ferretería Alfa SRL'], ['cliente', 'sin', 'Sin cliente (consumidor final)'], ['cliente', '77', 'Cliente #77'],
    ['forma_pago', '2', 'Crédito'], ['tipo', 'E31', 'E31 · Crédito fiscal'],
];
foreach ($etiquetas as [$filtro, $valor, $texto]) {
    $obtenido = $conFiltros([$filtro => $valor])['filtros'];
    wa_chk("filtros: {$filtro}={$valor} se llama «{$texto}»", $obtenido === [$filtro => ['valor' => $valor, 'etiqueta' => $texto]], $obtenido);
}
$varios = $conFiltros(['caja' => '2', 'vendedor' => 'usr:2'])['filtros'];
wa_chk('filtros: varios, en el orden de FILTROS', array_keys($varios) === ['vendedor', 'caja'], $varios);

// Sin la tabla de usuarios (en multi-tenant viven en el master y pueden no responder) el vendedor del filtro
// se llama como su empleado ligado y, si no hay empleado, «Usuario #id»: el reporte sale igual.
$pdo = reporteVentasSqlite();
$pdo->exec('DROP TABLE users');
[$sinUsuarios, $errorSinUsuarios] = wa_con_log(static fn(): array => [
    rv_modelo($pdo)->reporte(RV_DESDE, RV_HASTA, 'documento', ['vendedor' => 'usr:2']),
    rv_modelo($pdo)->reporte(RV_DESDE, RV_HASTA, 'documento', ['vendedor' => 'usr:3']),
]);
wa_chk(
    'sin la tabla de usuarios, vendedor=usr:2 se llama «Ana P.» (su empleado) y usr:3 «Usuario #3», con sus documentos',
    $errorSinUsuarios === null
        && $sinUsuarios[0]['filtros']['vendedor']['etiqueta'] === 'Ana P.' && rv_ids($sinUsuarios[0]['filas']) === [2, 10]
        && $sinUsuarios[1]['filtros']['vendedor']['etiqueta'] === 'Usuario #3' && rv_ids($sinUsuarios[1]['filas']) === [1, 3, 4, 5, 6, 7, 8],
    [$errorSinUsuarios === null ? null : $errorSinUsuarios->getMessage(), $sinUsuarios]
);

// Un nombre que no se puede leer no tumba el reporte: la consulta de un nombre devuelve null y lo anota en el log.
[$nombre, $errorNombre, $logNombre] = wa_con_log(static fn() => (new ReflectionMethod(ReporteVentasModel::class, 'nombreDe'))
    ->invoke(rv_modelo(), 'SELECT nombre FROM una_tabla_que_no_existe WHERE id = ?', 1));
wa_chk('un nombre ilegible da null y queda en el log, sin excepcion', $nombre === null && $errorNombre === null && $logNombre !== '', [$nombre, $logNombre]);

// El parser de la consulta (lo que el controlador lee de $_GET).
wa_chk('parser: recorta, pasa a mayusculas o minusculas lo que toca y descarta lo que no es filtro', ReporteVentasModel::filtrosDesdeConsulta([
    'cliente' => ' 12 ', 'vendedor' => 'POS:3', 'forma_pago' => '2', 'tipo' => 'e31', 'caja' => 'SIN', 'otro' => 'x',
]) === ['cliente' => '12', 'vendedor' => 'pos:3', 'forma_pago' => '2', 'tipo' => 'E31', 'caja' => 'sin']);
wa_chk('parser: «simple» en cualquier caso es Simple', ReporteVentasModel::filtrosDesdeConsulta(['tipo' => 'simple']) === ['tipo' => 'Simple']);
wa_chk('parser: un valor vacio no es un filtro', ReporteVentasModel::filtrosDesdeConsulta(['cliente' => '', 'caja' => ' ']) === []);

$invalidos = [
    'cliente'    => [['abc', '0', '-1', '1.5', ['1']], 'El cliente del filtro no es válido. Elígelo de la lista.'],
    'vendedor'   => [['abc', 'pos:', 'pos:0', 'usr:x', 'admin'], 'El vendedor del filtro no es válido. Elígelo de la lista.'],
    'forma_pago' => [['0', '6', '9', 'sin'], 'La forma de pago del filtro no es válida. Elígela de la lista.'],
    'tipo'       => [['E41', 'E35', 'E3', 'x'], 'El tipo de comprobante del filtro no es válido. Elígelo de la lista.'],
    'caja'       => [['x', '0'], 'La caja del filtro no es válida. Elígela de la lista.'],
];
foreach ($invalidos as $filtro => [$valores, $mensaje]) {
    $mensajes = [];
    foreach ($valores as $valor) {
        try {
            ReporteVentasModel::filtrosDesdeConsulta([$filtro => $valor]);
            $mensajes[] = 'no lanzo con ' . json_encode($valor);
        } catch (InvalidArgumentException $e) {
            $mensajes[] = $e->getMessage();
        }
    }
    wa_chk("parser: {$filtro} invalido es un error con su mensaje", array_unique($mensajes) === [$mensaje], $mensajes);
}
try {
    $conFiltros(['cliente' => 'abc']);
    $rechazaFiltroMalo = false;
} catch (InvalidArgumentException) {
    $rechazaFiltroMalo = true;
}
wa_chk('reporte() tambien rechaza un filtro mal formado', $rechazaFiltroMalo);

// ---------------------------------------------------------------------------
echo "\n== Migración 043 y sus registros ==\n";

// El indice por fecha de las facturas (spec 4.8): el reporte lee un rango de fechas. No es puerta de despliegue.
$leer = static fn(string $ruta): string => (string) file_get_contents(__DIR__ . '/../' . $ruta);
$m043 = $leer('db/migrations/043_facturas_date_index.sql');
$sc043 = preg_replace('/--.*$/m', '', $m043);
wa_chk('043: agrega idx_facturas_date sobre date', preg_match('/ADD KEY idx_facturas_date \(`?date`?\)/i', $m043) === 1);
wa_chk(
    '043: idempotente (information_schema.STATISTICS, PREPARE, EXECUTE, DEALLOCATE, DO 0)',
    str_contains($m043, 'information_schema.STATISTICS') && str_contains($m043, 'PREPARE') && str_contains($m043, 'EXECUTE')
    && str_contains($m043, 'DEALLOCATE') && str_contains($m043, 'DO 0')
);
wa_chk('043: lleva la guardia de base del README', str_contains($m043, 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
wa_chk('043: no toca datos', $m043 !== '' && preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|INSERT)\b/i', $sc043) !== 1);
wa_chk('043: el encabezado dice que no es puerta de despliegue', str_contains($m043, 'NO es puerta'));

$esquemaTenant = $leer('db/tenant_schema.sql');
preg_match('/CREATE TABLE IF NOT EXISTS facturas \(.*?\) ENGINE/s', $esquemaTenant, $tablaFacturas);
wa_chk(
    'snapshot: encabezado 012..045 y KEY idx_facturas_date (date) en la tabla facturas',
    str_contains($esquemaTenant, '012..045') && str_contains($tablaFacturas[0] ?? '', 'KEY idx_facturas_date (date)'),
    $tablaFacturas[0] ?? null
);
$verificadorTenant = $leer('tools/verificar_migraciones_tenant.sql');
wa_chk(
    'verificador de tenant: fila 043, sobre information_schema.STATISTICS',
    str_contains($verificadorTenant, "SELECT '043', '043_facturas_date_index.sql'")
    && preg_match("/'043', '043_facturas_date_index\.sql',.*?information_schema\.STATISTICS.*?idx_facturas_date/s", $verificadorTenant) === 1
);
$readmeMigraciones = $leer('db/migrations/README.md');
wa_chk(
    'README de migraciones: nombra la 043, la cuenta en los encabezados y dice que no es compuerta',
    str_contains($readmeMigraciones, '043_facturas_date_index.sql') && str_contains($readmeMigraciones, 'No es compuerta de despliegue')
    && str_contains($readmeMigraciones, 'hasta la 045') && !str_contains($readmeMigraciones, 'hasta la 044')
    && str_contains($readmeMigraciones, '039, 040, 042, 043, 044 y 045;') && str_contains($readmeMigraciones, '012–035, 038, 039, 040, 041, 042, 043, 044 y 045')
);
wa_chk('schema.md: facturas.date lleva idx_facturas_date (migración 043)', str_contains($leer('docs/database/schema.md'), 'idx_facturas_date'));
$runbook = $leer('docs/integrations/alta-tenant-runbook.md');
wa_chk('runbook de alta: dice que un FALTA en la 043 no impide emitir', str_contains($runbook, '043') && str_contains($runbook, 'no impide emitir'));

// Nada que reportar y filtros: cada vista sale vacia con los seis totales en 0; y con un filtro el invariante se mantiene.
foreach (ReporteVentasModel::AGRUPACIONES as $vista) {
    $sinNada = $conFiltros(['caja' => '99'], $vista);
    wa_chk("caja=99, vista {$vista}: sin filas y los seis totales en 0", $sinNada['filas'] === [] && $sinNada['totales'] === $ceros, $sinNada);
    $delCliente = $conFiltros(['cliente' => '1'], $vista);
    wa_chk("cliente=1, vista {$vista}: las filas suman los totales", rv_invariante($delCliente), [$delCliente['filas'], $delCliente['totales']]);
}

// ---------------------------------------------------------------------------
echo "\n== Vistas por línea: producto y categoría ==\n";

wa_chk(
    'AGRUPACIONES: gana producto y categoria, al final',
    ReporteVentasModel::AGRUPACIONES === ['documento', 'cliente', 'forma_pago', 'usuario', 'vendedor', 'caja', 'tipo', 'dia', 'mes', 'hora', 'producto', 'categoria']
);

/**
 * El reporte de una vista por linea. Si falla, devuelve un reporte vacio con el motivo en 'error': asi cada
 * comprobacion se ve fallar por separado en vez de cortar la prueba entera.
 */
$porLinea = static function (string $vista, array $filtros = [], ?PDO $pdo = null, string $desde = RV_DESDE, string $hasta = RV_HASTA) use ($ceros): array {
    try {
        return rv_modelo($pdo)->reporte($desde, $hasta, $vista, $filtros);
    } catch (Throwable $e) {
        return ['filas' => [], 'totales' => $ceros, 'advertencias' => [], 'filtros' => [], 'error' => $e->getMessage()];
    }
};
$cuadra = static fn(array $r): bool => !isset($r['error']) && rv_invariante($r);
$camposProducto = ['clave', 'etiqueta', 'sku', 'cantidad', 'unidades', 'base', 'itbis', 'total'];
$camposCategoria = ['clave', 'etiqueta', 'cantidad', 'unidades', 'base', 'itbis', 'total'];
$especiales = ['libre', 'nc_sin_producto', 'sin_lineas', 'ajustes'];

$producto = $porLinea('producto');
$filasProducto = rv_filas($producto['filas'], $camposProducto);
wa_chk('producto: una fila por producto y las de cuadre, por total descendente', $filasProducto === [
    'sin_lineas|Documentos sin líneas guardadas||1|0|5000.00|0.00|5000.00', '1|Arroz selecto|A-1|3|34|3400.00|0.00|3400.00',
    '2|Aceite 1 L|A-2|5|24|2400.00|396.00|2796.00',                         '3|Martillo|H-1|3|3|1050.00|189.00|1239.00',
    '4|Servicio técnico|S-1|1|1|600.00|108.00|708.00',                      'libre|Línea libre (sin producto)||2|2|200.00|36.00|236.00',
    'ajustes|Ajustes y otros cargos||1|0|0.00|0.00|0.40',                   'nc_sin_producto|Notas de crédito sin producto||1|-2|-200.00|-36.00|-236.00',
], $producto['error'] ?? $filasProducto);
wa_chk(
    'producto: las filas suman el detalle (base 12450.00, itbis 693.00, total 13143.40) y los totales no cambian',
    $cuadra($producto) && [$producto['totales']['cantidad'], $producto['totales']['base'], $producto['totales']['itbis'], $producto['totales']['total']] === [12, 12450.0, 693.0, 13143.4],
    $producto['error'] ?? $producto['totales']
);
wa_chk(
    'producto: las lineas de 7777.00 de los documentos que no cuentan (13 a 18) no aparecen en ninguna fila',
    $producto['filas'] !== [] && !str_contains(json_encode($producto['filas']), '7777'),
    $producto['filas']
);
wa_chk(
    'producto: las claves son texto, en este orden de campos, y las filas de cuadre llevan sku null',
    array_column($producto['filas'], 'clave') === ['sin_lineas', '1', '2', '3', '4', 'libre', 'ajustes', 'nc_sin_producto']
    && array_keys($producto['filas'][0] ?? []) === ['clave', 'etiqueta', 'sku', 'cantidad', 'unidades', 'base', 'itbis', 'total']
    && array_map(static fn(array $f) => array_key_exists('sku', $f) ? $f['sku'] : 'FALTA', array_values(array_filter($producto['filas'], static fn(array $f) => in_array($f['clave'], $especiales, true)))) === [null, null, null, null],
    $producto['filas']
);
wa_chk(
    'producto: cantidad cuenta documentos distintos (Martillo sale en 3, 7 y 8) y unidades es un numero con signo',
    (array_column(array_column($producto['filas'], null, 'clave'), 'cantidad', 'clave')['3'] ?? null) === 3
    && (array_column(array_column($producto['filas'], null, 'clave'), 'unidades', 'clave')['nc_sin_producto'] ?? null) === -2.0,
    $producto['filas']
);

$categoria = $porLinea('categoria');
$filasCategoria = rv_filas($categoria['filas'], $camposCategoria);
wa_chk('categoria: una fila por categoria (los productos sin categoria en «Sin categoría») y las de cuadre', $filasCategoria === [
    '1|Alimentos|6|58|5800.00|396.00|6196.00',                                 'sin_lineas|Documentos sin líneas guardadas|1|0|5000.00|0.00|5000.00',
    '2|Ferretería|3|3|1050.00|189.00|1239.00',                                 'sin|Sin categoría|1|1|600.00|108.00|708.00',
    'libre|Línea libre (sin producto)|2|2|200.00|36.00|236.00',                'ajustes|Ajustes y otros cargos|1|0|0.00|0.00|0.40',
    'nc_sin_producto|Notas de crédito sin producto|1|-2|-200.00|-36.00|-236.00',
], $categoria['error'] ?? $filasCategoria);
wa_chk(
    'categoria: las filas suman el detalle y los totales no cambian; sin campo sku y con claves de texto',
    $cuadra($categoria) && $categoria['totales'] === $producto['totales']
    && array_column($categoria['filas'], 'clave') === ['1', 'sin_lineas', '2', 'sin', 'libre', 'ajustes', 'nc_sin_producto']
    && array_keys($categoria['filas'][0] ?? []) === ['clave', 'etiqueta', 'cantidad', 'unidades', 'base', 'itbis', 'total'],
    $categoria['error'] ?? $categoria['filas']
);
wa_chk('categoria: ninguna linea de los documentos que no cuentan aparece', $categoria['filas'] !== [] && !str_contains(json_encode($categoria['filas']), '7777'), $categoria['filas']);

// Con filtros: el rango y los filtros acotan tambien las lineas, y los totales son los del documento.
$deCaja = $porLinea('producto', ['caja' => '1']);
wa_chk('producto con caja=1: solo las lineas de los documentos 9 y 11', rv_filas($deCaja['filas'], $camposProducto) === [
    '1|Arroz selecto|A-1|1|20|2000.00|0.00|2000.00', '2|Aceite 1 L|A-2|1|1|100.00|18.00|118.00',
], $deCaja['error'] ?? rv_filas($deCaja['filas'], $camposProducto));
wa_chk(
    'producto con caja=1: totales cantidad 2, base 2100.00, itbis 18.00, total 2118.00 y descuentos 100.00',
    [$deCaja['totales']['cantidad'], $deCaja['totales']['base'], $deCaja['totales']['itbis'], $deCaja['totales']['total'], $deCaja['totales']['descuentos']] === [2, 2100.0, 18.0, 2118.0, 100.0],
    $deCaja['totales']
);
$deNotas = $porLinea('producto', ['tipo' => 'E34']);
wa_chk('producto con tipo=E34: el Martillo devuelto y las notas sin producto, en negativo', rv_filas($deNotas['filas'], $camposProducto) === [
    '3|Martillo|H-1|1|-1|-150.00|-27.00|-177.00', 'nc_sin_producto|Notas de crédito sin producto||1|-2|-200.00|-36.00|-236.00',
], $deNotas['error'] ?? rv_filas($deNotas['filas'], $camposProducto));
wa_chk(
    'producto con tipo=E34: devoluciones 413.00 y descuentos 0.00 (una nota de credito no descuenta)',
    [$deNotas['totales']['devoluciones'], $deNotas['totales']['descuentos']] === [413.0, 0.0],
    $deNotas['totales']
);

// La propiedad: con cualquier combinacion de filtros, las dos vistas suman lo mismo que el detalle con esos filtros.
$subconjuntos = [
    [], ['caja' => '1'], ['caja' => 'sin'], ['tipo' => 'E34'], ['tipo' => 'Simple'], ['tipo' => 'E31', 'cliente' => '1'],
    ['cliente' => '1'], ['cliente' => 'sin'], ['vendedor' => 'usr:2'], ['vendedor' => 'pos:9'], ['vendedor' => 'sin'], ['forma_pago' => '2'],
];
foreach (['producto', 'categoria'] as $vista) {
    foreach ($subconjuntos as $filtros) {
        $r = $porLinea($vista, $filtros);
        $detalleTotales = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'documento', $filtros)['totales'];
        wa_chk(
            "{$vista} con " . ($filtros === [] ? 'sin filtros' : json_encode($filtros)) . ': suma lo mismo que el detalle (base, itbis y total)',
            $cuadra($r) && $r['totales'] === $detalleTotales,
            [$r['error'] ?? $r['filas'], $r['totales'], $detalleTotales]
        );
    }
}

// Las filas de cuadre solo salen si no son cero.
$soloUno = $porLinea('producto', [], null, '2026-11-30', '2026-11-30');
wa_chk('producto, un solo documento sin lineas libres ni ajustes: solo sus dos productos', rv_filas($soloUno['filas'], $camposProducto) === [
    '1|Arroz selecto|A-1|1|10|1000.00|0.00|1000.00', '2|Aceite 1 L|A-2|1|5|500.00|90.00|590.00',
], $soloUno['error'] ?? rv_filas($soloUno['filas'], $camposProducto));
$pdo = reporteVentasSqlite();
$pdo->exec("INSERT INTO factura_items (factura_id, product_id, description, quantity, subtotal, descuento_monto, itbis_amount) VALUES (1, NULL, 'Regalo', 1, 0, 0, 0)");
$conRegalo = $porLinea('producto', [], $pdo, '2026-11-30', '2026-11-30');
wa_chk(
    'producto: una linea libre de monto cero no abre la fila «Línea libre»',
    array_column($conRegalo['filas'], 'clave') === ['1', '2'],
    $conRegalo['error'] ?? array_column($conRegalo['filas'], 'clave')
);

// Review Focus 2: las unidades son decimales (factura_items.quantity es DECIMAL(12,3)).
$pdo = reporteVentasSqlite();
$pdo->exec('UPDATE factura_items SET quantity = 2.5 WHERE factura_id = 1 AND product_id = 1');
$arroz = array_column($porLinea('producto', [], $pdo)['filas'], null, 'clave')['1'] ?? null;
wa_chk('producto: una cantidad con decimales suma 26.5 (34 − 10 + 2.5), no 26 ni 27', $arroz !== null && $arroz['unidades'] === 26.5, $arroz);

// Review Focus 5: dos productos (o categorias) con el mismo nombre no se juntan: se agrupa por id.
$pdo = reporteVentasSqlite();
$pdo->exec("UPDATE products SET nombre = 'Aceite 1 L' WHERE id = 1");
$mismoNombre = $porLinea('producto', [], $pdo);
wa_chk(
    'producto: dos productos con el mismo nombre siguen siendo dos filas (claves 1 y 2)',
    array_values(array_intersect(array_column($mismoNombre['filas'], 'clave'), ['1', '2'])) === ['1', '2']
    && (array_column(array_column($mismoNombre['filas'], null, 'clave'), 'etiqueta', 'clave')['1'] ?? null) === 'Aceite 1 L'
    && (array_column(array_column($mismoNombre['filas'], null, 'clave'), 'etiqueta', 'clave')['2'] ?? null) === 'Aceite 1 L'
    && $cuadra($mismoNombre),
    $mismoNombre['error'] ?? $mismoNombre['filas']
);
$pdo = reporteVentasSqlite();
$pdo->exec("UPDATE categories SET nombre = 'Alimentos' WHERE id = 2");
$mismaCategoria = $porLinea('categoria', [], $pdo);
wa_chk(
    'categoria: dos categorias con el mismo nombre siguen siendo dos filas',
    array_column(array_filter($mismaCategoria['filas'], static fn(array $f) => $f['etiqueta'] === 'Alimentos'), 'clave') === ['1', '2'] && $cuadra($mismaCategoria),
    $mismaCategoria['error'] ?? $mismaCategoria['filas']
);

// Un producto que ya no existe en el catalogo: su linea conserva el id, no se pierde ni rompe el reporte.
$pdo = reporteVentasSqlite();
$pdo->exec('UPDATE factura_items SET product_id = 99 WHERE factura_id = 2');
$huerfano = $porLinea('producto', [], $pdo);
wa_chk(
    'producto: una linea cuyo producto ya no existe sale como «Producto #99» y el reporte sigue cuadrando',
    in_array('99|Producto #99||1|2|200.00|0.00|200.00', rv_filas($huerfano['filas'], $camposProducto), true) && $cuadra($huerfano),
    $huerfano['error'] ?? rv_filas($huerfano['filas'], $camposProducto)
);
$huerfanaCategoria = array_column($porLinea('categoria', [], $pdo)['filas'], null, 'clave')['sin'] ?? null;
wa_chk(
    'categoria: esa linea cae en «Sin categoría» junto al servicio (documentos 2 y 8)',
    $huerfanaCategoria !== null && rv_filas([$huerfanaCategoria], $camposCategoria) === ['sin|Sin categoría|2|3|800.00|108.00|908.00'],
    $huerfanaCategoria
);

// Review Focus 1: un rango sin ventas, o un filtro que no deja nada, sale vacio y con los seis totales en 0.
foreach (['producto', 'categoria'] as $vista) {
    $sinVentas = $porLinea($vista, [], null, '2027-01-01', '2027-01-31');
    wa_chk("{$vista}, rango sin ventas: sin filas y los seis totales en 0", !isset($sinVentas['error']) && $sinVentas['filas'] === [] && $sinVentas['totales'] === $ceros, $sinVentas);
    $sinCaja = $porLinea($vista, ['caja' => '99'], null, '2027-01-01', '2027-01-31');
    wa_chk("{$vista}, rango sin ventas y caja=99: sin filas y los seis totales en 0", !isset($sinCaja['error']) && $sinCaja['filas'] === [] && $sinCaja['totales'] === $ceros, $sinCaja);
    $cajaInexistente = $porLinea($vista, ['caja' => '99']);
    wa_chk("{$vista}, caja=99 (no existe) sobre un rango con ventas: sin filas y los seis totales en 0", !isset($cajaInexistente['error']) && $cajaInexistente['filas'] === [] && $cajaInexistente['totales'] === $ceros, $cajaInexistente);
}

// ---------------------------------------------------------------------------
echo "== Una sola foto de la base y lecturas mes a mes (revision final) ==\n";

// Un PDO que anota lo que se le pide: begin, commit, rollback y cada consulta preparada que se ejecuta; todo lo demas
// lo hace el PDO de verdad. SQLite en memoria no puede mostrar el aislamiento de una transaccion (eso lo da InnoDB),
// pero si muestra que el modelo la pidio y que las consultas corrieron dentro de ella.
class RvPdoGrabador extends PDO
{
    /** @var array<int, array> ['begin'] | ['commit'] | ['rollback'] | ['consulta', $sql, $parametros] */
    public array $bitacora = [];

    public function beginTransaction(): bool
    {
        $this->bitacora[] = ['begin'];
        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        $this->bitacora[] = ['commit'];
        return parent::commit();
    }

    public function rollBack(): bool
    {
        $this->bitacora[] = ['rollback'];
        return parent::rollBack();
    }
}

class RvStmtGrabador extends PDOStatement
{
    private RvPdoGrabador $pdo;

    protected function __construct(RvPdoGrabador $pdo)
    {
        $this->pdo = $pdo;
    }

    public function execute(?array $params = null): bool
    {
        $this->pdo->bitacora[] = ['consulta', $this->queryString, $params ?? []];
        return parent::execute($params);
    }
}

/** Un modelo sobre una base de mentira que anota lo que se le pide: [modelo, pdo]. */
function rv_modelo_grabado(): array
{
    $pdo = reporteVentasSqlite(RvPdoGrabador::class);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RvStmtGrabador::class, [$pdo]]);
    $pdo->bitacora = []; // lo que hizo el armado de los datos de prueba no cuenta
    return [new ReporteVentasModel($pdo), $pdo];
}

/** Lo que pasa al correr $f: ['valor' => lo que devuelve] o ['error' => 'Clase: mensaje'] (un fallo de la prueba, no un fatal). */
function rv_intenta(callable $f): array
{
    try {
        return ['valor' => $f()];
    } catch (Throwable $e) {
        return ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
}

/** Las consultas de la bitacora cuyo SQL contiene $patron: [[sql, parametros], ...]. */
function rv_consultas(array $bitacora, string $patron): array
{
    $salida = [];
    foreach ($bitacora as $evento) {
        if ($evento[0] === 'consulta' && str_contains($evento[1], $patron)) {
            $salida[] = [$evento[1], $evento[2]];
        }
    }
    return $salida;
}

/** El rango de cada lectura de documentos, en el orden en que se hicieron: 'inicio / fin exclusivo'. */
function rv_lecturas(array $bitacora): array
{
    return array_map(
        static fn(array $c): string => $c[1][0] . ' / ' . $c[1][1],
        rv_consultas($bitacora, 'ORDER BY f.date, f.id')
    );
}

// Una sola foto: los documentos y las lineas de un reporte se leen dentro de la misma transaccion. Sin ella, una venta
// que entra entre las dos lecturas deja una vista que ya no cuadra con el detalle.
foreach (ReporteVentasModel::AGRUPACIONES as $vista) {
    [$modelo, $pdo] = rv_modelo_grabado();
    $res = rv_intenta(fn() => $modelo->reporte(RV_DESDE, RV_HASTA, $vista));
    $orden = array_column($pdo->bitacora, 0);
    $dentro = max(0, count($orden) - 2);
    wa_chk(
        "{$vista}: pide una sola transaccion y todas sus consultas corren dentro",
        !isset($res['error']) && $dentro >= 1 && $orden === array_merge(['begin'], array_fill(0, $dentro, 'consulta'), ['commit']),
        $res['error'] ?? $orden
    );
}
foreach (['producto', 'categoria'] as $vista) {
    [$modelo, $pdo] = rv_modelo_grabado();
    $res = rv_intenta(fn() => $modelo->reporte(RV_DESDE, RV_HASTA, $vista));
    $orden = array_column($pdo->bitacora, 0);
    $posLineas = null;
    foreach ($pdo->bitacora as $pos => $evento) {
        if ($evento[0] === 'consulta' && str_contains($evento[1], 'COUNT(DISTINCT f.id)')) {
            $posLineas = $pos;
        }
    }
    $primeraDocumentos = array_key_first(array_filter($pdo->bitacora, static fn(array $e): bool => $e[0] === 'consulta' && str_contains($e[1], 'ORDER BY f.date, f.id')));
    wa_chk(
        "{$vista}: las lineas se leen en la misma transaccion que los documentos, despues de ellos",
        !isset($res['error']) && $orden[0] === 'begin' && end($orden) === 'commit' && $posLineas !== null && $primeraDocumentos !== null && $primeraDocumentos < $posLineas,
        $res['error'] ?? $orden
    );
}
[$modelo, $pdo] = rv_modelo_grabado();
$modelo->reporte(RV_DESDE, RV_HASTA, 'dia');
$modelo->reporte(RV_DESDE, RV_HASTA, 'cliente');
$orden = array_column($pdo->bitacora, 0);
wa_chk(
    'dos reportes seguidos con el mismo modelo: cada uno abre y cierra la suya',
    count(array_keys($orden, 'begin', true)) === 2 && count(array_keys($orden, 'commit', true)) === 2 && !in_array('rollback', $orden, true)
        && $orden[0] === 'begin' && end($orden) === 'commit',
    $orden
);

// Si quien llama ya abrio una transaccion, el modelo lee dentro de ella: abrir otra falla en MySQL y en SQLite.
[$modelo, $pdo] = rv_modelo_grabado();
$pdo->beginTransaction();
$res = rv_intenta(fn() => $modelo->reporte(RV_DESDE, RV_HASTA, 'producto'));
$sigueAbierta = $pdo->inTransaction();
$orden = array_column($pdo->bitacora, 0);
if ($pdo->inTransaction()) {
    $pdo->commit();
}
wa_chk(
    'si quien llama ya abrio una transaccion, el modelo lee dentro de ella: no abre otra ni la cierra',
    !isset($res['error']) && $res['valor']['totales']['cantidad'] === 12 && $sigueAbierta
        && count(array_keys($orden, 'begin', true)) === 1 && !in_array('commit', $orden, true) && !in_array('rollback', $orden, true),
    $res['error'] ?? $orden
);

// Un fallo a la mitad (los documentos se leen bien y las lineas no) no deja la transaccion abierta, y la excepcion sale tal cual.
[$modelo, $pdo] = rv_modelo_grabado();
$pdo->exec('DROP TABLE products');
$res = rv_intenta(fn() => $modelo->reporte(RV_DESDE, RV_HASTA, 'producto'));
$orden = array_column($pdo->bitacora, 0);
wa_chk(
    'si el reporte falla a la mitad, deshace la transaccion que abrio y la excepcion sale tal cual',
    isset($res['error']) && str_starts_with($res['error'], 'PDOException') && ($orden[0] ?? null) === 'begin' && end($orden) === 'rollback'
        && !in_array('commit', $orden, true) && !$pdo->inTransaction() && rv_lecturas($pdo->bitacora) !== [],
    $res['error'] ?? $orden
);

// Una agrupacion o un filtro que no existe falla antes de tocar la base: ni transaccion ni consultas.
foreach ([['nope', [], 'la agrupacion'], ['dia', ['cliente' => 'abc'], 'el filtro']] as [$vista, $filtros, $que]) {
    [$modelo, $pdo] = rv_modelo_grabado();
    $res = rv_intenta(fn() => $modelo->reporte(RV_DESDE, RV_HASTA, $vista, $filtros));
    wa_chk(
        "{$que} que no existe falla antes de abrir transaccion ni leer nada",
        isset($res['error']) && str_starts_with($res['error'], 'InvalidArgumentException') && $pdo->bitacora === [],
        $res['error'] ?? $pdo->bitacora
    );
}

// Lecturas mes a mes: cada vista distinta del detalle lee los documentos de un mes por consulta, empalmadas sin hueco ni
// traslape, para que lo que el driver guarda en memoria sea el resultado de un mes y no el del rango entero.
$lecturas = static function (string $desde, string $hasta, string $vista): array {
    [$modelo, $pdo] = rv_modelo_grabado();
    $res = rv_intenta(fn() => $modelo->reporte($desde, $hasta, $vista));
    return isset($res['error']) ? ['error: ' . $res['error']] : rv_lecturas($pdo->bitacora);
};
$casosDeLectura = [
    ['dia, del 30/11 al 07/12: una lectura por mes, pegadas en la medianoche del 1/12', RV_DESDE, RV_HASTA, 'dia',
        ['2026-11-30 00:00:00 / 2026-12-01 00:00:00', '2026-12-01 00:00:00 / 2026-12-08 00:00:00']],
    ['documento, el mismo rango: una sola lectura (el detalle no cambia)', RV_DESDE, RV_HASTA, 'documento',
        ['2026-11-30 00:00:00 / 2026-12-08 00:00:00']],
    ['dia, dentro de un mes: una sola lectura', '2026-12-01', '2026-12-07', 'dia',
        ['2026-12-01 00:00:00 / 2026-12-08 00:00:00']],
    ['dia, un mes completo (1 al 31/12): una sola lectura, sin una vacia al final', '2026-12-01', '2026-12-31', 'dia',
        ['2026-12-01 00:00:00 / 2027-01-01 00:00:00']],
    ['dia, un solo dia: una sola lectura', '2026-12-07', '2026-12-07', 'dia',
        ['2026-12-07 00:00:00 / 2026-12-08 00:00:00']],
    ['mes, de mediados de noviembre a enero: tres lecturas y el cambio de año', '2026-11-15', '2027-01-10', 'mes',
        ['2026-11-15 00:00:00 / 2026-12-01 00:00:00', '2026-12-01 00:00:00 / 2027-01-01 00:00:00', '2027-01-01 00:00:00 / 2027-01-11 00:00:00']],
    ['mes, febrero de un año bisiesto (1/2 al 1/3/2028): el 29 queda en la primera lectura', '2028-02-01', '2028-03-01', 'mes',
        ['2028-02-01 00:00:00 / 2028-03-01 00:00:00', '2028-03-01 00:00:00 / 2028-03-02 00:00:00']],
];
foreach ($casosDeLectura as [$nombre, $desde, $hasta, $vista, $esperado]) {
    $obtenido = $lecturas($desde, $hasta, $vista);
    wa_chk($nombre, $obtenido === $esperado, $obtenido);
}
[$modelo, $pdo] = rv_modelo_grabado();
$modelo->reporte(RV_DESDE, RV_HASTA, 'producto');
$sumaDeLineas = rv_consultas($pdo->bitacora, 'COUNT(DISTINCT f.id)');
wa_chk(
    'producto: los documentos se leen por mes y las lineas, ya sumadas en SQL, en una sola consulta del rango entero',
    rv_lecturas($pdo->bitacora) === ['2026-11-30 00:00:00 / 2026-12-01 00:00:00', '2026-12-01 00:00:00 / 2026-12-08 00:00:00']
        && count($sumaDeLineas) === 1 && array_slice($sumaDeLineas[0][1], 0, 2) === ['2026-11-30 00:00:00', '2026-12-08 00:00:00'],
    [rv_lecturas($pdo->bitacora), array_map(static fn(array $c): array => array_slice($c[1], 0, 2), $sumaDeLineas)]
);

// Cuatro meses con enero vacio: ni un documento de mas ni de menos, en ninguna vista. Los totales de cada vista salen de
// la pasada por meses y se comparan con los del detalle (una sola consulta): si una lectura se saltara o repitiera un
// dia, la vista y el detalle dejarian de coincidir.
$pdo = reporteVentasSqlite();
$pdo->exec("UPDATE facturas SET date = '2027-02-05 23:59:59' WHERE id = 12"); // diciembre, enero (vacio) y febrero
$pdo->exec("UPDATE facturas SET date = '2028-01-01 00:00:00' WHERE id = 18"); // sin esto entraria al rango largo
$largoDesde = '2026-11-30';
$largoHasta = '2027-02-05';
$detalleLargo = rv_modelo($pdo)->reporte($largoDesde, $largoHasta, 'documento');
$referencia = $detalleLargo['totales'];
wa_chk(
    'cuatro meses con enero vacio: el detalle trae los mismos 12 documentos (total 13143.40)',
    [$referencia['cantidad'], $referencia['total']] === [12, 13143.4] && rv_ids($detalleLargo['filas']) === [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
    [$referencia, rv_ids($detalleLargo['filas'])]
);
foreach (ReporteVentasModel::AGRUPACIONES as $vista) {
    $res = rv_intenta(fn() => rv_modelo($pdo)->reporte($largoDesde, $largoHasta, $vista));
    wa_chk(
        "{$vista}, cuatro meses con enero vacio: los totales son los del detalle y las filas los suman",
        !isset($res['error']) && $res['valor']['totales'] === $referencia && rv_invariante($res['valor']),
        $res['error'] ?? $res['valor']['totales']
    );
}
$porMes = rv_modelo($pdo)->reporte($largoDesde, $largoHasta, 'mes');
wa_chk(
    'mes, cuatro meses con enero vacio: tres filas, noviembre, diciembre y febrero (enero no abre fila)',
    array_column($porMes['filas'], 'clave') === ['2026-11', '2026-12', '2027-02'],
    array_column($porMes['filas'], 'clave')
);

wa_fin();
