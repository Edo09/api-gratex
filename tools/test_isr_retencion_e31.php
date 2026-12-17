<?php
/**
 * test_isr_retencion_e31.php — Retencion de ISR por linea en el E31, sin base de
 * datos ni red.
 *
 * Una linea de servicio de un E31 puede traer `isr_retencion_porcentaje`. El API
 * calcula MontoISRRetenido = round(base x porcentaje / 100, 2), con la base que se
 * guarda como subtotal (sin ITBIS y neta de descuento), y firma el indicador `1`,
 * el monto de cada linea y TotalISRRetencion en el encabezado. MontoTotal y
 * ValorPagar no cambian (Formato e-CF de la DGII: ValorPagar no resta retenciones).
 *
 * Diseno: docs/superpowers/specs/2026-12-17-isr-retencion-e31-design.md
 *
 * Uso:
 *   php tools/test_isr_retencion_e31.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/../src/Utils/FacturacionElectronica/EcfItemMapper.php';
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/ECFXmlBuilder.php';

$fallos = 0;
$total = 0;
$chk = function (string $desc, bool $ok, $obtenido = null) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos++;
    }
    printf("  [%s] %s\n", $ok ? 'OK  ' : 'FALLO', $desc);
    if (!$ok && $obtenido !== null) {
        echo '         obtenido: ' . json_encode($obtenido, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
};
/** Igualdad de montos a 2 decimales (los floats del mapper no se comparan con ===). */
$igual = static fn($a, float $b): bool => $a !== null && abs((float) $a - $b) < 0.005;

/** Una linea de servicio gravada al 18 %; $extra pisa lo que haga falta. */
$linea = static fn(string $precio, array $extra = []): array => $extra + [
    'nombre_item' => 'Honorarios',
    'indicador_facturacion' => 1,
    'indicador_bien_servicio' => 2,
    'cantidad' => 1,
    'precio_unitario' => $precio,
];

echo "== map(): el monto de la linea ==\n";
$m = EcfItemMapper::map([$linea('1000.00', ['isr_retencion_porcentaje' => '10'])])[0];
$chk('1000.00 al 10 % retiene 100.00', $igual($m['monto_isr_retenido'], 100.00), $m['monto_isr_retenido']);
$chk('el indicador del agente es "1" (retencion)', $m['indicador_agente_retencion_percepcion'] === '1', $m['indicador_agente_retencion_percepcion']);
$chk('el porcentaje queda como numero en la linea mapeada', $m['isr_retencion_porcentaje'] === 10.0, $m['isr_retencion_porcentaje']);

$m = EcfItemMapper::map([$linea('1000.00', ['descuento_monto' => 200, 'isr_retencion_porcentaje' => 10])])[0];
$chk('con descuento de 200 la base es 800.00 y retiene 80.00', $igual($m['monto_isr_retenido'], 80.00), $m['monto_isr_retenido']);

$m = EcfItemMapper::map([$linea('333.33', ['isr_retencion_porcentaje' => 2])])[0];
$chk('333.33 al 2 % redondea a 6.67', $igual($m['monto_isr_retenido'], 6.67), $m['monto_isr_retenido']);

$m = EcfItemMapper::map([$linea('1180.00', ['isr_retencion_porcentaje' => 2])], false, true)[0];
$chk('con precios con ITBIS incluido la base es la parte neta (1000.00): retiene 20.00', $igual($m['monto_isr_retenido'], 20.00), $m['monto_isr_retenido']);

foreach (['0' => '0', 'vacio' => '', 'null' => null] as $nombre => $pct) {
    $m = EcfItemMapper::map([$linea('1000.00', ['isr_retencion_porcentaje' => $pct])])[0];
    $chk("porcentaje {$nombre}: sin retencion (monto null)", $m['monto_isr_retenido'] === null, $m['monto_isr_retenido']);
    $chk("porcentaje {$nombre}: sin indicador", $m['indicador_agente_retencion_percepcion'] === null, $m['indicador_agente_retencion_percepcion']);
}
$m = EcfItemMapper::map([$linea('1000.00')])[0];
$chk('sin el campo: sin retencion y sin porcentaje', $m['monto_isr_retenido'] === null && $m['isr_retencion_porcentaje'] === null);

$m = EcfItemMapper::map([$linea('1000.00', ['monto_isr_retenido' => 50])])[0];
$chk('solo monto a mano (integracion): se respeta tal cual', $igual($m['monto_isr_retenido'], 50.00) && $m['isr_retencion_porcentaje'] === null, $m);
$m = EcfItemMapper::map([$linea('1000.00', ['monto_isr_retenido' => 50, 'isr_retencion_porcentaje' => 10])])[0];
$chk('porcentaje y monto a la vez: manda el porcentaje (100.00)', $igual($m['monto_isr_retenido'], 100.00), $m['monto_isr_retenido']);

echo "== totales(): TotalISRRetencion ==\n";
$items = [
    $linea('1000.00', ['isr_retencion_porcentaje' => 10]),
    $linea('500.00', ['isr_retencion_porcentaje' => 2]),
];
$sinIsr = [$linea('1000.00'), $linea('500.00')];
$t = EcfItemMapper::totales($items);
$chk('1000 al 10 % + 500 al 2 % suman 110.00', $igual($t['total_isr_retencion'] ?? null, 110.00), $t['total_isr_retencion'] ?? null);
$chk('MontoTotal no cambia con la retencion', $igual($t['monto_total'], EcfItemMapper::totales($sinIsr)['monto_total']), $t['monto_total']);
$chk('sin porcentajes no hay total_isr_retencion', !array_key_exists('total_isr_retencion', EcfItemMapper::totales($sinIsr)));
$chk('una linea con porcentaje 0 tampoco lo crea', !array_key_exists('total_isr_retencion', EcfItemMapper::totales([$linea('1000.00', ['isr_retencion_porcentaje' => 0])])));
foreach ([false, true] as $conItbis) {
    $crudo = EcfItemMapper::totales($items, $conItbis)['total_isr_retencion'] ?? null;
    $mapeado = EcfItemMapper::totales(EcfItemMapper::map($items, false, $conItbis), $conItbis)['total_isr_retencion'] ?? null;
    $chk('totales() da lo mismo con lineas crudas y ya mapeadas' . ($conItbis ? ' (precios con ITBIS)' : ''),
        $crudo !== null && $mapeado !== null && abs($crudo - $mapeado) < 0.005, [$crudo, $mapeado]);
}

echo "== XML del E31 ==\n";
/** XML del E31 con los items pasados por EcfItemMapper, como la emision. */
$xmlDe = static function (array $itemsCrudos): array {
    $items = EcfItemMapper::map($itemsCrudos, false);
    $data = [
        'tipo_ecf' => '31',
        'e_ncf' => 'E310000000002',
        'fecha_emision' => '17-12-2026',
        'fecha_hora_firma' => '17-12-2026 09:00:00',
        'tipo_ingresos' => '01',
        'tipo_pago' => 1,
        'emisor' => ['rnc' => '131599729', 'razon_social' => 'EMPRESA DE PRUEBA SRL', 'direccion' => 'N/D'],
        'comprador' => ['rnc' => '131880681', 'razon_social' => 'CLIENTE DE PRUEBA'],
        'items' => $items,
        'totales' => EcfItemMapper::totales($itemsCrudos),
        'strict_input' => false,
    ];
    $doc = new DOMDocument();
    $xml = (new ECFXmlBuilder())->build($data);
    $doc->loadXML($xml);
    return [new DOMXPath($doc), $doc];
};
[$xp, $doc] = $xmlDe($items);
$ind = $xp->query('//DetallesItems/Item/Retencion/IndicadorAgenteRetencionoPercepcion');
$mon = $xp->query('//DetallesItems/Item/Retencion/MontoISRRetenido');
$chk('las dos lineas llevan el indicador 1', $ind->length === 2 && $ind->item(0)->nodeValue === '1' && $ind->item(1)->nodeValue === '1');
$chk('MontoISRRetenido por linea: 100.00 y 10.00', $mon->length === 2 && $mon->item(0)->nodeValue === '100.00' && $mon->item(1)->nodeValue === '10.00',
    [$mon->length, $mon->length ? $mon->item(0)->nodeValue : null]);
$tot = $xp->query('//Encabezado/Totales/TotalISRRetencion');
$chk('TotalISRRetencion del encabezado: 110.00', $tot->length === 1 && $tot->item(0)->nodeValue === '110.00', $tot->length ? $tot->item(0)->nodeValue : null);

// El XSD de ejemplo de la DGII trae una errata: declara el tipo " IndicadorServicioTodoIncluidoType"
// con un espacio al principio y el elemento lo usa sin espacio, asi que libxml lo rechaza entero
// ("Invalid Schema"). Se corrige en memoria, sin tocar el archivo, para poder validar de verdad.
libxml_use_internal_errors(true);
libxml_clear_errors();
$xsd = str_replace('name=" IndicadorServicioTodoIncluidoType"', 'name="IndicadorServicioTodoIncluidoType"',
    (string) file_get_contents(__DIR__ . '/../samples/e-CF 31 v.1.0.xsd'));
$doc->schemaValidateSource($xsd);
$errores = array_map(static fn($e) => trim($e->message), libxml_get_errors());
libxml_clear_errors();
$noCargo = array_values(array_filter($errores, static fn($m) => preg_match('/does not resolve|Invalid Schema|element decl\./i', $m)));
$chk('el XSD del E31 carga (con la errata del espacio corregida)', $noCargo === [], $noCargo);
$delIsr = array_values(array_filter($errores, static fn($m) => preg_match('/Retencion|MontoISRRetenido|TotalISRRetencion|IndicadorAgenteRetencion/', $m)));
$chk('el XSD del E31 no objeta ningun elemento de la retencion', $delIsr === [], $delIsr);

[$xp0] = $xmlDe($sinIsr);
$chk('sin porcentaje el E31 no lleva bloque Retencion', $xp0->query('//Retencion')->length === 0);
$chk('sin porcentaje el E31 no lleva TotalISRRetencion', $xp0->query('//TotalISRRetencion')->length === 0);

echo "\n";
if ($fallos === 0) {
    echo "TODO OK ({$total} verificaciones)\n";
    exit(0);
}
echo "{$fallos} de {$total} verificaciones FALLARON\n";
exit(1);
