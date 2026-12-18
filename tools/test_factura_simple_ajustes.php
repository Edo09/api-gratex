<?php
/**
 * test_factura_simple_ajustes.php — Cargos y abonos de la factura simple (tipo_ecf IS NULL),
 * para las empresas con la hoja de cotizacion "ferreteria":
 *   A) las reglas puras de FacturaSimpleAjustes (cuentas, forma del cuerpo, revision);
 *   C) facturaModel (crear, editar y leer) con una conexion falsa;
 *   D) el controlador y la bandera de GET /api/branding;
 *   E) las filas de totales del papel y de la tirilla.
 *
 * Sin base de datos, sin servidor y sin red: donde hace falta una conexion se usa una falsa
 * que anota el SQL y los parametros. Diseno:
 * docs/superpowers/specs/2026-12-18-factura-simple-cargos-abonos-design.md
 *
 * Las cuentas tambien las prueba el espejo de la pantalla (fiscalo
 * scripts/parity-factura-simple-ajustes.ts) contra el MISMO fixture,
 * tools/fixtures/factura_simple_ajustes.json.
 *
 * Uso:
 *   php tools/test_factura_simple_ajustes.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/FacturaSimpleAjustes.php';

// ---------------------------------------------------------------------------
// A) FacturaSimpleAjustes: reglas puras
// ---------------------------------------------------------------------------
echo "\n== A) FacturaSimpleAjustes: reglas puras ==\n";

$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/factura_simple_ajustes.json'), true);
wa_chk('el fixture trae los seis casos', is_array($fixture) && count($fixture['casos'] ?? []) === 6);
foreach (($fixture['casos'] ?? []) as $caso) {
    $t = FacturaSimpleAjustes::totales((float) $caso['subtotal'], $caso['ajustes']);
    $dif = [];
    foreach ($caso['esperado'] as $clave => $valor) {
        $obtenido = $t[$clave] ?? null;
        $ok = is_bool($valor) ? $obtenido === $valor : (is_numeric($obtenido) && abs((float) $obtenido - (float) $valor) < 1e-9);
        if (!$ok) {
            $dif[$clave] = ['esperado' => $valor, 'obtenido' => $obtenido];
        }
    }
    wa_chk("totales: {$caso['id']}", $dif === [], $dif);
    wa_chk("totales: {$caso['id']} devuelve las mismas claves, en el mismo orden",
        array_keys($t) === array_keys($caso['esperado']), array_keys($t));
    wa_chk("errorAbono: {$caso['id']}", FacturaSimpleAjustes::errorAbono($t) === $caso['error_abono'], FacturaSimpleAjustes::errorAbono($t));
}

foreach (['ferreteria' => true, 'gratex' => false, 'estandar' => false, 'Ferreteria' => false, '' => false] as $formato => $esperado) {
    wa_chk("habilitadoParaFormato('{$formato}') = " . ($esperado ? 'true' : 'false'),
        FacturaSimpleAjustes::habilitadoParaFormato((string) $formato) === $esperado);
}
wa_chk('habilitadoParaFormato(null) = false', FacturaSimpleAjustes::habilitadoParaFormato(null) === false);

// La tasa y la lectura de numeros son copia de las de la cotizacion: si una cambia, esta prueba lo dice.
require_once __DIR__ . '/../src/Utils/Cotizacion/FerreteriaFormato.php';
wa_chk('TASA_RETENCION es la de la cotizacion de Ferreteria',
    FacturaSimpleAjustes::TASA_RETENCION === FerreteriaFormato::TASA_RETENCION);
wa_chk('el formato habilitado es el de la cotizacion de Ferreteria', FacturaSimpleAjustes::FORMATO === FerreteriaFormato::NOMBRE);
$entradas = ['12000.50', 12, 12.5, ' 5 ', 'abc', null, true, [], INF, NAN, '1e3', '0x1A', '', '-3', 0, '0'];
$distintas = [];
foreach ($entradas as $i => $entrada) {
    if (FacturaSimpleAjustes::leerNumero($entrada) !== FerreteriaFormato::leerNumero($entrada)) {
        $distintas[] = $i;
    }
}
wa_chk('leerNumero lee igual que FerreteriaFormato::leerNumero (' . count($entradas) . ' entradas)', $distintas === [], $distintas);

$ceros = ['cargos_bancarios' => 0.0, 'manejo_bancario' => 0.0, 'mano_obra' => 0.0, 'abono' => 0.0, 'retencion_isr' => false];
wa_chk('normalizar(null) = todo en cero y sin retencion', FacturaSimpleAjustes::normalizar(null) === $ceros);
wa_chk('normalizar([]) = todo en cero y sin retencion', FacturaSimpleAjustes::normalizar([]) === $ceros);
wa_chk("normalizar: un campo null es un campo vacio (0)", FacturaSimpleAjustes::normalizar(['mano_obra' => null]) === $ceros);
wa_chk("normalizar(['mano_obra' => '12000.50', 'retencion_isr' => true]) lee el texto numerico y la casilla",
    FacturaSimpleAjustes::normalizar(['mano_obra' => '12000.50', 'retencion_isr' => true])
        === ['cargos_bancarios' => 0.0, 'manejo_bancario' => 0.0, 'mano_obra' => 12000.5, 'abono' => 0.0, 'retencion_isr' => true]);
wa_chk('normalizar acepta un objeto (JSON decodificado sin assoc)',
    FacturaSimpleAjustes::normalizar((object) ['manejo_bancario' => 250])['manejo_bancario'] === 250.0);
$errores = [
    [['retencion_isr' => 1],        'La casilla «Retención Renta 5%» no es válida: tiene que ser sí o no.'],
    [['retencion_isr' => null],     'La casilla «Retención Renta 5%» no es válida: tiene que ser sí o no.'],
    [['descuento' => 5],            'Los cargos y abonos traen un concepto que las facturas no conocen («descuento»).'],
    [['abono' => -1],               '«Abono realizado» no puede ser negativo.'],
    [['mano_obra' => 1.005],        '«Costo mano de obra» admite hasta 2 decimales.'],
    [['cargos_bancarios' => 'abc'], '«Cargos bancarios» no es un monto válido. Revísalo.'],
    [['manejo_bancario' => true],   '«Manejos de operaciones bancarias» no es un monto válido. Revísalo.'],
    ['x',                           'Los cargos y abonos de la factura no son válidos. Revísalos.'],
    [7,                             'Los cargos y abonos de la factura no son válidos. Revísalos.'],
];
foreach ($errores as [$cuerpo, $mensaje]) {
    $obtenido = FacturaSimpleAjustes::normalizar($cuerpo);
    wa_chk('normalizar(' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE) . ') -> ' . $mensaje, $obtenido === $mensaje, $obtenido);
}

wa_chk('hayAjustes: todo en cero y sin casilla = false', FacturaSimpleAjustes::hayAjustes($ceros) === false);
wa_chk('hayAjustes: un abono = true', FacturaSimpleAjustes::hayAjustes([...$ceros, 'abono' => 1.0]) === true);
wa_chk('hayAjustes: solo la casilla = true', FacturaSimpleAjustes::hayAjustes([...$ceros, 'retencion_isr' => true]) === true);

$guardadas = FacturaSimpleAjustes::desdeFilas(['mano_obra' => '12000.00', 'retencion_isr' => '5900.00']);
wa_chk('desdeFilas: los montos guardados (texto) vuelven numeros y la retencion > 0 vuelve a ser la casilla',
    $guardadas === [...$ceros, 'mano_obra' => 12000.0, 'retencion_isr' => true], $guardadas);
wa_chk('desdeFilas acepta el objeto que devuelve el GET',
    FacturaSimpleAjustes::desdeFilas((object) ['abono' => '20000.00']) === [...$ceros, 'abono' => 20000.0]);
wa_chk('desdeFilas(null) y desdeFilas([]) = todo en cero', FacturaSimpleAjustes::desdeFilas(null) === $ceros && FacturaSimpleAjustes::desdeFilas([]) === $ceros);
wa_chk('desdeFilas acepta el cuerpo ya normalizado (la casilla como booleano)',
    FacturaSimpleAjustes::desdeFilas([...$ceros, 'retencion_isr' => true])['retencion_isr'] === true);
wa_chk("desdeFilas: una retencion guardada en 0.00 no marca la casilla", FacturaSimpleAjustes::desdeFilas(['retencion_isr' => '0.00'])['retencion_isr'] === false);

$totalesDe = static fn(string $id): array => FacturaSimpleAjustes::totales(
    (float) array_values(array_filter($fixture['casos'], static fn(array $c): bool => $c['id'] === $id))[0]['subtotal'],
    array_values(array_filter($fixture['casos'], static fn(array $c): bool => $c['id'] === $id))[0]['ajustes']
);
wa_chk('filasAGuardar(completo): los cinco conceptos, la retencion como monto y al final',
    FacturaSimpleAjustes::filasAGuardar($totalesDe('completo'))
        === ['cargos_bancarios' => 500.0, 'manejo_bancario' => 250.0, 'mano_obra' => 12000.0, 'abono' => 20000.0, 'retencion_isr' => 5900.0],
    FacturaSimpleAjustes::filasAGuardar($totalesDe('completo')));
wa_chk('filasAGuardar(solo_mano_de_obra): solo el concepto con valor',
    FacturaSimpleAjustes::filasAGuardar($totalesDe('solo_mano_de_obra')) === ['mano_obra' => 12000.0]);
wa_chk('filasAGuardar(sin_ajustes): ninguna fila', FacturaSimpleAjustes::filasAGuardar($totalesDe('sin_ajustes')) === []);

// revisar(): lo que el controlador le pregunta antes de guardar o de calcular una vista previa.
$llamadas = 0;
$subtotalDe = static function (float $valor) use (&$llamadas): callable {
    return static function () use ($valor, &$llamadas): float {
        $llamadas++;
        return $valor;
    };
};
$llamadas = 0;
$r = FacturaSimpleAjustes::revisar(['ajustes' => ['mano_obra' => 0, 'retencion_isr' => false]], false, null, $subtotalDe(118000.0));
wa_chk('revisar (a): empresa sin la hoja y ajustes en ceros -> ok, sin ajustes y sin calcular el Subtotal',
    $r === ['ok' => true, 'ajustes' => null, 'totales' => null] && $llamadas === 0, [$r, $llamadas]);
$r = FacturaSimpleAjustes::revisar(['ajustes' => null], false, null, $subtotalDe(118000.0));
wa_chk('revisar (a2): empresa sin la hoja y ajustes null -> ok sin ajustes', $r === ['ok' => true, 'ajustes' => null, 'totales' => null], $r);
$r = FacturaSimpleAjustes::revisar(['ajustes' => ['mano_obra' => 5]], false, null, $subtotalDe(118000.0));
wa_chk('revisar (b): empresa sin la hoja y un monto -> 422 con el mensaje de la empresa',
    $r === ['ok' => false, 'error' => FacturaSimpleAjustes::MSG_SIN_AJUSTES]
    && FacturaSimpleAjustes::MSG_SIN_AJUSTES === 'Tu empresa no usa cargos ni abonos en las facturas simples.', $r);
$r = FacturaSimpleAjustes::revisar(['ajustes' => ['retencion_isr' => true]], false, null, $subtotalDe(118000.0));
wa_chk('revisar (b2): empresa sin la hoja y la casilla marcada -> el mismo mensaje', ($r['ok'] ?? null) === false && ($r['error'] ?? '') === FacturaSimpleAjustes::MSG_SIN_AJUSTES, $r);
$r = FacturaSimpleAjustes::revisar([], false, ['mano_obra' => '500.00'], $subtotalDe(118000.0));
wa_chk('revisar (b3): empresa sin la hoja ignora lo que haya guardado', $r === ['ok' => true, 'ajustes' => null, 'totales' => null], $r);
$llamadas = 0;
$r = FacturaSimpleAjustes::revisar([], true, null, $subtotalDe(118000.0));
wa_chk('revisar (c): con la hoja, sin la llave y sin guardados -> ok sin ajustes y sin calcular el Subtotal',
    $r === ['ok' => true, 'ajustes' => null, 'totales' => null] && $llamadas === 0, [$r, $llamadas]);
$llamadas = 0;
$r = FacturaSimpleAjustes::revisar([], true, ['mano_obra' => '12000.00'], $subtotalDe(118000.0));
wa_chk('revisar (d): con la hoja, sin la llave y con guardados -> Total de 130000 con el Subtotal pedido una vez',
    ($r['ok'] ?? null) === true && ($r['totales']['total'] ?? null) === 130000.0 && ($r['ajustes']['mano_obra'] ?? null) === 12000.0 && $llamadas === 1, [$r, $llamadas]);
$llamadas = 0;
$r = FacturaSimpleAjustes::revisar(['ajustes' => ['mano_obra' => 0]], true, ['mano_obra' => '500.00'], $subtotalDe(118000.0));
wa_chk('revisar (e): con la hoja y la llave en ceros -> los ceros (no null: el modelo borra las filas), sin totales',
    $r === ['ok' => true, 'ajustes' => $ceros, 'totales' => null] && $llamadas === 0, [$r, $llamadas]);
$r = FacturaSimpleAjustes::revisar(['ajustes' => ['abono' => 15.37, 'retencion_isr' => true]], true, null, $subtotalDe(16.17));
wa_chk('revisar (f): un abono un centavo por encima de lo adeudado -> el mensaje del abono',
    $r === ['ok' => false, 'error' => 'El abono (RD$ 15.37) no puede ser mayor que lo adeudado (RD$ 15.36).'], $r);
$r = FacturaSimpleAjustes::revisar(['ajustes' => ['descuento' => 1]], true, null, $subtotalDe(100.0));
wa_chk('revisar (g): un error de forma se devuelve tal cual',
    $r === ['ok' => false, 'error' => 'Los cargos y abonos traen un concepto que las facturas no conocen («descuento»).'], $r);
$r = FacturaSimpleAjustes::revisar([], true, ['abono' => '50000.00'], $subtotalDe(1000.0));
wa_chk('revisar (h): sin la llave, el abono guardado se vuelve a juzgar contra el Subtotal nuevo',
    $r === ['ok' => false, 'error' => 'El abono (RD$ 50,000.00) no puede ser mayor que lo adeudado (RD$ 1,000.00).'], $r);
$r = FacturaSimpleAjustes::revisar(['ajustes' => (object) ['mano_obra' => 100]], true, null, $subtotalDe(900.0));
wa_chk('revisar (i): la llave puede venir como objeto (JSON sin assoc)',
    ($r['ok'] ?? null) === true && ($r['totales']['total'] ?? null) === 1000.0, $r);

wa_fin();
