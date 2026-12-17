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
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/RFCEXmlBuilder.php';
require_once __DIR__ . '/../src/Utils/Pdf/EcfDocumento.php';
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/ECFEmissionService.php';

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
$m = EcfItemMapper::map([$linea('1000.00', ['isr_retencion_porcentaje' => 10])])[0];
$chk('con porcentaje de ISR, monto_itbis_retenido queda en 0.00 (MontoITBISRetenido, rechazo 260)', $igual($m['monto_itbis_retenido'], 0.00), $m['monto_itbis_retenido']);
$m = EcfItemMapper::map([$linea('1000.00', ['isr_retencion_porcentaje' => 10, 'monto_itbis_retenido' => 25])])[0];
$chk('un monto_itbis_retenido mandado a mano se respeta', $igual($m['monto_itbis_retenido'], 25.00), $m['monto_itbis_retenido']);
$m = EcfItemMapper::map([$linea('1000.00', ['monto_isr_retenido' => 50])])[0];
$chk('solo monto de ISR a mano (sin porcentaje): no se agrega monto_itbis_retenido', $m['monto_itbis_retenido'] === null, $m['monto_itbis_retenido']);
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
$chk('con retencion de ISR sale total_itbis_retenido 0.00 (la DGII los pide juntos)', $igual($t['total_itbis_retenido'] ?? null, 0.00), $t['total_itbis_retenido'] ?? null);
$chk('sin porcentajes no hay total_isr_retencion ni total_itbis_retenido', !array_key_exists('total_isr_retencion', EcfItemMapper::totales($sinIsr)) && !array_key_exists('total_itbis_retenido', EcfItemMapper::totales($sinIsr)));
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
// El E310000000103 de Gratex (2026-12-17) salio RECHAZADO, codigo 260: "El campo MontoITBISRetenido de la
// seccion DetallesItems de la linea 1 no es valido". Llevaba Retencion con indicador y MontoISRRetenido pero
// sin MontoITBISRetenido: la DGII lo pide con el bloque, en 0.00 si solo se retiene ISR (el XSD no lo exige).
$itb = $xp->query('//DetallesItems/Item/Retencion/MontoITBISRetenido');
$chk('cada Retencion lleva MontoITBISRetenido 0.00 (rechazo 260 de la DGII)', $itb->length === 2 && $itb->item(0)->nodeValue === '0.00' && $itb->item(1)->nodeValue === '0.00', $itb->length);
$orden = [];
foreach ($xp->query('//DetallesItems/Item[1]/Retencion/*') as $n) { $orden[] = $n->nodeName; }
$chk('orden del XSD dentro de Retencion: indicador, ITBIS, ISR', $orden === ['IndicadorAgenteRetencionoPercepcion', 'MontoITBISRetenido', 'MontoISRRetenido'], $orden);
$titb = $xp->query('//Encabezado/Totales/TotalITBISRetenido');
$chk('TotalITBISRetenido 0.00 junto a TotalISRRetencion', $titb->length === 1 && $titb->item(0)->nodeValue === '0.00', $titb->length ? $titb->item(0)->nodeValue : null);
$ordenTot = [];
foreach ($xp->query('//Encabezado/Totales/*') as $n) { $ordenTot[] = $n->nodeName; }
$posI = array_search('TotalITBISRetenido', $ordenTot, true);
$posR = array_search('TotalISRRetencion', $ordenTot, true);
$chk('en el encabezado TotalITBISRetenido va antes de TotalISRRetencion (orden del XSD)', $posI !== false && $posR !== false && $posI < $posR, $ordenTot);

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

echo "== problemaIsrRetencion(): el 422 ==\n";
$p = static fn(array $items, string $tipo = '31') => EcfItemMapper::problemaIsrRetencion($items, $tipo);
foreach (['10', 10.5, 100, '10.5', '0', 0, '', null] as $ok) {
    $chk('acepta ' . var_export($ok, true), $p([$linea('1000.00', ['isr_retencion_porcentaje' => $ok])]) === null, $p([$linea('1000.00', ['isr_retencion_porcentaje' => $ok])]));
}
$chk('acepta una linea sin el campo', $p([$linea('1000.00')]) === null);
foreach (['abc', -1, '100.01', '10.123', 101] as $mal) {
    $msg = $p([$linea('1000.00', ['isr_retencion_porcentaje' => $mal])]);
    $chk('rechaza ' . var_export($mal, true) . ' con "Línea 1:"', is_string($msg) && str_starts_with($msg, 'Línea 1:'), $msg);
}
$msg = $p([$linea('1000.00', ['isr_retencion_porcentaje' => 10])], '32');
$chk('rechaza un porcentaje en un E32', is_string($msg) && str_starts_with($msg, 'Línea 1:') && str_contains($msg, 'E31'), $msg);
$msg = $p([$linea('1000.00', ['isr_retencion_porcentaje' => 10, 'indicador_bien_servicio' => 1])]);
$chk('rechaza un porcentaje en una linea de producto', is_string($msg) && str_starts_with($msg, 'Línea 1:') && str_contains($msg, 'servicio'), $msg);
$msg = $p([$linea('1000.00'), $linea('500.00', ['isr_retencion_porcentaje' => 200])]);
$chk('dice la linea que falla: "Línea 2:"', is_string($msg) && str_starts_with($msg, 'Línea 2:'), $msg);
$msg = $p([$linea('1000.00'), $linea('500.00', ['numero_linea' => 7, 'isr_retencion_porcentaje' => 200])]);
$chk('usa numero_linea si viene: "Línea 7:"', is_string($msg) && str_starts_with($msg, 'Línea 7:'), $msg);
$chk('con porcentaje 0 no se juzga el tipo ni la linea', $p([$linea('1000.00', ['isr_retencion_porcentaje' => 0, 'indicador_bien_servicio' => 1])], '32') === null);

echo "== integracion: prepararItemsIntegracion ==\n";
$prep = static fn(array $items, string $tipo = '31'): array => ECFEmissionService::prepararItemsIntegracion(['tipo_ecf' => $tipo, 'items' => $items]);
$r = $prep([$linea('1000.00', ['isr_retencion_porcentaje' => 10])]);
$chk('un E31 valido al 10 % sobre 1000.00 retiene 100.00 en la linea', $igual($r['items'][0]['monto_isr_retenido'] ?? null, 100.00), $r['items'][0]['monto_isr_retenido'] ?? null);
$chk('y TotalISRRetencion sale en los totales: 100.00', $igual($r['totales']['total_isr_retencion'] ?? null, 100.00), $r['totales']['total_isr_retencion'] ?? null);
foreach ([[150, '31'], [10, '32']] as [$pct, $tipo]) {
    $lanzo = null;
    try {
        $prep([$linea('1000.00', ['isr_retencion_porcentaje' => $pct])], $tipo);
    } catch (EcfUsuarioException $e) {
        $lanzo = $e;
    }
    $chk("el E{$tipo} con porcentaje {$pct} lanza EcfUsuarioException",
        $lanzo instanceof EcfUsuarioException && str_starts_with($lanzo->getMensajeUsuario(), 'Línea 1:'),
        $lanzo ? $lanzo->getMensajeUsuario() : 'no lanzo');
}

echo "== reenvio: armarInputReenvio conserva el porcentaje guardado ==\n";
// facturaController.php manda cabeceras y enruta al incluirse, asi que no se puede cargar en una
// prueba. Se saca el texto de las dos funciones (como hace test_write_ahead_puro.php, que ademas
// fija su firma en el controlador) y se ejecutan: es el codigo real, no una copia.
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/InformacionReferencia.php';
$ctl = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../src/Controllers/facturaController.php'));
$fn = static fn(string $nombre): string => preg_match('/\nfunction ' . $nombre . '\(.*?\n\}\n/s', $ctl, $mm) ? $mm[0] : '';
$codigo = $fn('armarInputReenvio') . $fn('campoXmlReenvio');
$codigo = str_replace("__DIR__ . '/../Utils/Pdf/EcfDocumento.php'", var_export(realpath(__DIR__ . '/../src/Utils/Pdf/EcfDocumento.php'), true), $codigo);
$chk('se encontraron armarInputReenvio y campoXmlReenvio en el controlador', str_contains($codigo, 'function armarInputReenvio(') && str_contains($codigo, 'function campoXmlReenvio('));
eval($codigo);
$fila = static fn(string $desc, ?string $pct): array => [
    'id' => 1, 'description' => $desc, 'amount' => '1000.0000', 'quantity' => '1.000', 'subtotal' => '1000.00',
    'descuento_monto' => '0.00', 'itbis_amount' => '180.00', 'indicador_facturacion' => 1, 'indicador_bien_servicio' => 2,
    'unidad_medida' => '43', 'product_id' => null, 'isr_retencion_porcentaje' => $pct, 'isr_retenido' => $pct === null ? null : '100.00',
];
$f = ['tipo_ecf' => '31', 'e_ncf' => 'E310000000001', 'client_id' => 5, 'user_id' => 1, 'tipo_pago' => 1, 'xml_firmado' => ''];
$in = armarInputReenvio($f, [$fila('Honorarios', '10.00'), $fila('Materiales', null)], 1);
$chk('la linea guardada con 10.00 vuelve con isr_retencion_porcentaje 10.0', ($in['items'][0]['isr_retencion_porcentaje'] ?? null) === 10.0, $in['items'][0] ?? null);
$chk('la linea guardada con NULL no trae la clave', !array_key_exists('isr_retencion_porcentaje', $in['items'][1] ?? []), $in['items'][1] ?? null);
$m = EcfItemMapper::map($in['items'])[0];
$chk('el reenvio vuelve a calcular 100.00 para una base de 1000.00', $igual($m['monto_isr_retenido'], 100.00), $m['monto_isr_retenido']);
$sinColumna = $fila('Honorarios', null);
unset($sinColumna['isr_retencion_porcentaje'], $sinColumna['isr_retenido']);
$in2 = armarInputReenvio($f, [$sinColumna], 1);
$chk('una fila de un tenant sin la 044 (sin las columnas) se reenvia como siempre', !array_key_exists('isr_retencion_porcentaje', $in2['items'][0]), $in2['items'][0]);

echo "\n";
if ($fallos === 0) {
    echo "TODO OK ({$total} verificaciones)\n";
    exit(0);
}
echo "{$fallos} de {$total} verificaciones FALLARON\n";
exit(1);
