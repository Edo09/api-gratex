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
wa_chk('documento: los 17 campos de siempre', array_keys($r['filas'][0]) === [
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

wa_fin();
