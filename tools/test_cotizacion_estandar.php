<?php
/**
 * test_cotizacion_estandar.php — Formato de cotizacion `estandar`, sin DB.
 *
 * El formato `estandar` es el de todo tenant que no es Gratex ni Ferreteria:
 * precios sin ITBIS (el ITBIS va encima), notas por cotizacion, numero COT-000001
 * y un papel sin datos de Gratex (spec docs/specs/cotizacion-formato-estandar.md).
 * Este script prueba por CLI, sin base de datos ni servidor, sus reglas, el
 * modelo con una conexion falsa, el papel y el arreglo del ancho de los totales
 * del papel de Gratex. Cada tarea agrega su seccion encima del resumen.
 *
 * Uso:
 *   php tools/test_cotizacion_estandar.php          las aserciones (~1 s)
 *   php tools/test_cotizacion_estandar.php --pdf    ademas escribe PDFs de muestra en tools/out/
 */

require_once __DIR__ . '/../src/Utils/Pdf/BrandingResolver.php';
require_once __DIR__ . '/../src/Utils/Cotizacion/Redondeo.php';
require_once __DIR__ . '/../src/Utils/CotizacionPdfGenerator.php';

// Sin marca global, como test_cotizacion_ferreteria.php: sin tenant resuelto el
// logo y el sello del repo (los de Gratex) son el fallback, y no pueden salir en
// nada que este script dibuje.
BrandingResolver::sinMarcaGlobal();
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_cotizacion_estandar.log');

$fallos = 0;
$total = 0;
$chk = function (string $desc, bool $ok) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos++;
    }
    printf("  [%s] %s\n", $ok ? 'OK  ' : 'FALLA', $desc);
};
/** Contenido de un archivo del repo, o '' si no existe. */
$leer = static fn(string $ruta): string => (string) @file_get_contents(__DIR__ . '/../' . $ruta);

$escribirPdf = in_array('--pdf', $argv ?? [], true);
if ($escribirPdf && !is_dir(__DIR__ . '/out')) {
    mkdir(__DIR__ . '/out', 0777, true);
}

// ---------------------------------------------------------------------------
echo "== T1: papel de Gratex: las celdas de los totales caben sus montos ==\n";
// ---------------------------------------------------------------------------
$k = static fn(string $n): float => (new ReflectionClassConstant('CotizacionPdfGenerator', $n))->getValue();
$fpdfT1 = new FPDF('P', 'mm', 'Letter');
$fpdfT1->AddPage();
$anchoT1 = static function (string $estilo, string $txt) use ($fpdfT1): float {
    $fpdfT1->SetFont('Arial', $estilo, 11);
    return $fpdfT1->GetStringWidth($txt);
};
$chk('totales: la celda de valor (1 mm de margen por lado) cubre 99,999,999.99 a 11 pt',
    $anchoT1('', '99,999,999.99') <= $k('TOTALES_ANCHO_VALOR') - 2);
$chk('totales: la celda de etiqueta cubre la mas ancha en negrita',
    max(array_map(static fn($t) => $anchoT1('B', $t), ['Sub Total', 'Descuento', 'ITBIS', 'Total RD$'])) <= $k('TOTALES_ANCHO_ETIQUETA') - 2);
$chk('totales: el borde derecho no se mueve (207.9 mm)', $k('TOTALES_BORDE_DERECHO') === 207.9);
$chk('totales: la etiqueta empieza a 2 mm o mas de los recuadros de condiciones (terminan en x=152)',
    $k('TOTALES_BORDE_DERECHO') - $k('TOTALES_ANCHO_VALOR') - $k('TOTALES_ANCHO_ETIQUETA') >= 154.0);
if ($escribirPdf) {
    // El caso de Q & F: sin client_id el generador no toca la base.
    $pdfT1 = generateCotizacionPdf([
        'code' => 'PREVIEW', 'date' => '',
        'items' => [
            ['description' => 'Pantalla Led p3.91 (Huidu)', 'quantity' => 24, 'amount' => 28000],
            ['description' => 'Procesador A5 (Huidu)', 'quantity' => 1, 'amount' => 24000],
            ['description' => 'Instalación', 'quantity' => 1, 'amount' => 60000],
        ],
    ], 'S');
    $chk('--pdf: tools/out/gratex_totales.pdf', file_put_contents(__DIR__ . '/out/gratex_totales.pdf', $pdfT1) > 0);
}

// ---------------------------------------------------------------------------
echo "\n== T2: migracion de tenant 042 (cotizaciones.notas) ==\n";
// ---------------------------------------------------------------------------
$m042 = $leer('db/migrations/042_cotizacion_notas.sql');
$sc042 = preg_replace('/--.*$/m', '', $m042);
$chk('042: agrega cotizaciones.notas TEXT NULL', (bool) preg_match('/ADD COLUMN notas TEXT NULL/i', $m042));
$chk('042: idempotente (information_schema.COLUMNS, PREPARE y DO 0)',
    str_contains($m042, 'information_schema.COLUMNS') && str_contains($m042, 'PREPARE') && str_contains($m042, 'DO 0'));
$chk('042: lleva la guardia de base del README', str_contains($m042, 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
$chk('042: no toca datos', !preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|INSERT)\b/i', $sc042));
$chk('snapshot: cotizaciones tiene notas TEXT',
    (bool) preg_match('/CREATE TABLE IF NOT EXISTS cotizaciones \(.*?\bnotas\s+TEXT\b.*?\) ENGINE/s', $leer('db/tenant_schema.sql')));
$chk('snapshot: el encabezado dice 012..042', str_contains($leer('db/tenant_schema.sql'), '012..042'));
$chk('verificador de tenant: fila 042', str_contains($leer('tools/verificar_migraciones_tenant.sql'), "SELECT '042', '042_cotizacion_notas.sql'"));
$chk('README de migraciones nombra la 042', str_contains($leer('db/migrations/README.md'), '042'));
$chk('schema.md nombra cotizaciones.notas', str_contains($leer('docs/database/schema.md'), '`notas`'));

// ---------------------------------------------------------------------------
echo "\n== T3: migracion master 025 (default estandar y los tenants) ==\n";
// ---------------------------------------------------------------------------
$m025 = $leer('db/master_migrations/025_cotizacion_formato_estandar.sql');
$sc025 = preg_replace('/--.*$/m', '', $m025);
$chk("025: el default de la columna pasa a 'estandar'",
    (bool) preg_match("/ALTER TABLE tenants\s+ALTER COLUMN cotizacion_formato SET DEFAULT 'estandar'/i", $sc025));
$chk("025: el UPDATE toca solo tipo 'app', formato 'gratex' y deja fuera el id 1",
    (bool) preg_match("/UPDATE tenants\s+SET cotizacion_formato = 'estandar'\s+WHERE tipo = 'app' AND cotizacion_formato = 'gratex' AND id <> 1/i", $sc025));
$posUpdate025 = stripos($sc025, 'UPDATE tenants');
$chk('025: un SELECT antes y otro despues del UPDATE',
    $posUpdate025 !== false && stripos($sc025, 'SELECT') < $posUpdate025 && strripos($sc025, 'SELECT') > $posUpdate025);
$chk('025: solo un UPDATE y ninguna otra escritura',
    substr_count(strtoupper($sc025), 'UPDATE ') === 1 && !preg_match('/\b(DELETE|DROP|TRUNCATE|INSERT)\b/i', $sc025));
$chk("master_schema: default 'estandar' y comentario con las tres claves",
    (bool) preg_match("/cotizacion_formato\s+VARCHAR\(40\)\s+NOT NULL DEFAULT 'estandar'/", $leer('db/master_schema.sql'))
    && str_contains($leer('db/master_schema.sql'), 'gratex | ferreteria | estandar'));
$chk('verificador de master: fila 025', str_contains($leer('tools/verificar_migraciones_master.sql'), "SELECT '025', '025_cotizacion_formato_estandar.sql'"));

// ---------------------------------------------------------------------------
echo "\n== T4: reglas de EstandarFormato ==\n";
// ---------------------------------------------------------------------------
require_once __DIR__ . '/../src/Utils/Cotizacion/EstandarFormato.php';

$problemaCantidad = static fn($c, $u, $d) => $c > 0 ? null : 'La cantidad debe ser mayor que 0.';
$unidadValida = static fn($u) => in_array($u, ['43', '47'], true);
$cuerpo = static fn(array $extra = []): object => (object) ($extra + [
    'formato' => 'estandar', 'client_id' => 7,
    'items' => [(object) ['description' => 'Pantalla', 'quantity' => 2, 'amount' => 28000.0]],
]);
$val = static fn(object $b): array => EstandarFormato::validarForma($b, $problemaCantidad, $unidadValida);
$norma = static fn($v): array => EstandarFormato::normalizarNotas($v);

// --- notas (Review Focus 1) ---
$chk('notas: null => ok con null', $norma(null) === ['ok' => true, 'notas' => null]);
$chk('notas: solo espacios, tabuladores y saltos => null', $norma("  \n\t \n ")['notas'] === null);
$chk('notas: CRLF y CR pasan a LF', $norma("a\r\nb\rc")['notas'] === "a\nb\nc");
$chk('notas: tabulador y otros controles => espacio', $norma("a\tb\x01c")['notas'] === 'a b c');
$chk('notas: extremos recortados y saltos internos intactos', $norma("\n  uno\n\ndos  \n")['notas'] === "uno\n\ndos");
$chk('notas: 2000 caracteres (acentos incluidos) pasan', $norma(str_repeat('ñ', 2000))['ok'] === true);
$chk('notas: 2001 => "Las notas admiten hasta 2000 caracteres."',
    $norma(str_repeat('ñ', 2001)) === ['ok' => false, 'error' => 'Las notas admiten hasta 2000 caracteres.']);
$chk('notas: lo que no es texto (5, true, [], objeto) => "Las notas tienen que ser texto."',
    array_reduce([5, true, [], new stdClass], static fn($ok, $v) => $ok && $norma($v) === ['ok' => false, 'error' => 'Las notas tienen que ser texto.'], true));
$r = $norma("a\xFFb");
$chk('notas: UTF-8 invalido no lanza ni devuelve null', $r['ok'] === true && is_string($r['notas']));

// --- forma del cuerpo ---
$r = $val($cuerpo());
$linea1 = $r['cot']['items'][0] ?? [];
$chk('forma: cuerpo minimo => ok con defaults (unidad 43, indicador 1, bien 1, descuento 0.0, notas null)',
    $r['ok'] === true && $linea1['unidad_medida'] === '43' && $linea1['indicador_facturacion'] === 1
    && $linea1['indicador_bien_servicio'] === 1 && $r['cot']['ajustes'] === ['descuento' => 0.0] && $r['cot']['notas'] === null);
$chk('forma: la clave notas siempre existe en cot (el modelo la escribe, NULL incluido)', array_key_exists('notas', $r['cot']));
$chk('forma: sin cliente => "Elige un cliente para la cotización."', $val($cuerpo(['client_id' => null]))['error'] === 'Elige un cliente para la cotización.');
$chk('forma: fecha 2026-02-30 => "La fecha no es válida."', $val($cuerpo(['date' => '2026-02-30']))['error'] === 'La fecha no es válida.');
$chk('forma: sin lineas => "Agrega al menos una línea a la cotización."', $val($cuerpo(['items' => []]))['error'] === 'Agrega al menos una línea a la cotización.');
$chk('forma: precio 0 => "Línea 1: el precio debe ser mayor que 0."',
    $val($cuerpo(['items' => [(object) ['description' => 'X', 'quantity' => 1, 'amount' => 0]]]))['error'] === 'Línea 1: el precio debe ser mayor que 0.');
$chk('forma: ajustes con cargos_bancarios => concepto que no conoce',
    str_contains($val($cuerpo(['ajustes' => (object) ['cargos_bancarios' => 5]]))['error'] ?? '', '«cargos_bancarios»'));
$chk('forma: descuento negativo', ($val($cuerpo(['ajustes' => (object) ['descuento' => -1]]))['error'] ?? '') === '«Descuento» no puede ser negativo.');
$chk('forma: descuento con 3 decimales', ($val($cuerpo(['ajustes' => (object) ['descuento' => 1.005]]))['error'] ?? '') === '«Descuento» admite hasta 2 decimales.');
$chk('forma: descuento que no es numero', ($val($cuerpo(['ajustes' => (object) ['descuento' => 'x']]))['error'] ?? '') === '«Descuento» no es un monto válido. Revísalo.');
$chk('forma: ajustes null o ausente => descuento 0.0',
    $val($cuerpo(['ajustes' => null]))['cot']['ajustes'] === ['descuento' => 0.0] && $val($cuerpo())['cot']['ajustes'] === ['descuento' => 0.0]);
$chk('forma: descuento 5940 pasa', $val($cuerpo(['ajustes' => (object) ['descuento' => 5940]]))['cot']['ajustes'] === ['descuento' => 5940.0]);
$chk('forma: notas de 2001 caracteres => el error de notas',
    ($val($cuerpo(['notas' => str_repeat('a', 2001)]))['error'] ?? '') === 'Las notas admiten hasta 2000 caracteres.');

// --- catalogo y totales: los casos del fixture de Ferreteria sin cargos, retencion ni abono ---
$fxEst = json_decode($leer('tools/fixtures/cotizacion_ferreteria.json'), true);
$elegibles = array_values(array_filter($fxEst['casos'], static function (array $c): bool {
    $a = $c['ajustes'];
    return ($a['cargos_bancarios'] ?? 0) == 0 && ($a['manejo_bancario'] ?? 0) == 0 && ($a['mano_obra'] ?? 0) == 0
        && ($a['abono'] ?? 0) == 0 && empty($a['retencion_isr']);
}));
$chk('fixture: 11 casos sin cargos, retencion ni abono', count($elegibles) === 11 && array_column($elegibles, 'id') === [
    'pintura', 'b150000049', 'ceramicas', 'redondeo_8475', 'mixto', 'exento', 'largo_60',
    'descuento_captura', 'descuento_mixto', 'descuento_centavos', 'descuento_total',
]);
$clienteEst = ['client_name' => 'X', 'company_name' => null, 'razon_social' => null, 'rnc' => null, 'email' => null, 'telefono' => null, 'direccion' => null];
$lineasDe = static fn(array $c): array => array_map(static fn(array $l): array => [
    'product_id' => null, 'description' => (string) $l['description'], 'quantity' => (float) $l['quantity'],
    'amount' => (float) $l['amount'], 'unidad_medida' => '43',
    'indicador_facturacion' => (int) $l['indicador_facturacion'], 'indicador_bien_servicio' => 1,
], $c['lineas']);
foreach ($elegibles as $c) {
    $cotC = ['date' => null, 'client_id' => 1, 'items' => $lineasDe($c), 'ajustes' => ['descuento' => (float) ($c['ajustes']['descuento'] ?? 0)], 'notas' => null];
    $rC = EstandarFormato::aplicarCatalogo($cotC, $clienteEst, []);
    $okC = $rC[0] === 'ok';
    foreach (['subtotal', 'descuento', 'subtotal_neto', 'itbis', 'total'] as $clave) {
        if (array_key_exists($clave, $c['esperado'])) {
            $okC = $okC && (float) $rC[2][$clave] === (float) $c['esperado'][$clave];
        }
    }
    $okC = $okC && (!isset($c['esperado']['etiqueta_itbis']) || $rC[2]['etiqueta_itbis'] === $c['esperado']['etiqueta_itbis']);
    $chk('totales: ' . $c['id'] . ' = fixture de Ferreteria', $okC);
}
$cotBase = ['date' => null, 'client_id' => 1, 'items' => [[
    'product_id' => null, 'description' => 'A', 'quantity' => 1.0, 'amount' => 100.0, 'unidad_medida' => '43',
    'indicador_facturacion' => 1, 'indicador_bien_servicio' => 1,
]], 'ajustes' => ['descuento' => 0.0], 'notas' => null];
$chk('catalogo: cliente null => ["error", "Elige un cliente…", 422]',
    EstandarFormato::aplicarCatalogo($cotBase, null, []) === ['error', 'Elige un cliente para la cotización.', 422]);
$cotProd = $cotBase;
$cotProd['items'][0]['product_id'] = 55;
$chk('catalogo: producto que ya no existe => el mensaje de Ferreteria',
    EstandarFormato::aplicarCatalogo($cotProd, $clienteEst, []) === ['error', 'Línea 1: el producto ya no existe en el catálogo. Búscalo de nuevo o déjala como línea libre.', 422]);
$cotDesc = $cotBase;
$cotDesc['ajustes']['descuento'] = 150.0;
$rD = EstandarFormato::aplicarCatalogo($cotDesc, $clienteEst, []);
$chk('catalogo: descuento mayor que el subtotal => 422 "no puede ser mayor que el sub-total"',
    $rD[0] === 'error' && $rD[2] === 422 && str_contains($rD[1], 'no puede ser mayor que el sub-total'));
$cotDesc['ajustes']['descuento'] = 100.0;
$chk('catalogo: descuento igual al subtotal (100%) pasa y el total es 0', (EstandarFormato::aplicarCatalogo($cotDesc, $clienteEst, [])[2]['total'] ?? null) === 0.0);

// --- datos para el papel ---
$chk('itemsPdf: indicador null => 1, cantidad y precio como numero',
    EstandarFormato::itemsPdf([['description' => 'Instalación', 'quantity' => '1.000', 'amount' => '60000.0000', 'indicador_facturacion' => null]])
    === [['description' => 'Instalación', 'quantity' => 1.0, 'amount' => 60000.0, 'indicador_facturacion' => 1]]);
$filaT4 = [
    'id' => 9, 'code' => 'COT-000009', 'date' => '2026-11-30 11:12:32', 'notas' => "  Pago 50%\n",
    'items' => [
        ['description' => 'Pantalla', 'quantity' => '24.000', 'amount' => '28000.0000', 'indicador_facturacion' => 1],
        ['description' => 'Instalacion', 'quantity' => '1.000', 'amount' => '60000.0000', 'indicador_facturacion' => null],
    ],
    'ajustes' => (object) ['descuento' => '1000.00'],
];
$pT4 = EstandarFormato::cotizacionParaPapel($filaT4);
$chk('papel: totales recalculados desde lo guardado (732,000 - 1,000 + ITBIS 131,580 = 862,580)',
    $pT4['totales']['subtotal'] === 732000.0 && $pT4['totales']['descuento'] === 1000.0 && $pT4['totales']['itbis'] === 131580.0
    && $pT4['totales']['total'] === 862580.0 && $pT4['totales']['etiqueta_itbis'] === 'ITBIS 18%');
$chk('papel: code, fecha y notas recortadas', $pT4['code'] === 'COT-000009' && $pT4['date'] === '2026-11-30 11:12:32' && $pT4['notas'] === 'Pago 50%');
$chk('papel: notas en blanco o ausentes => null',
    EstandarFormato::cotizacionParaPapel(['notas' => '   '] + $filaT4)['notas'] === null
    && EstandarFormato::cotizacionParaPapel(array_diff_key($filaT4, ['notas' => 1]))['notas'] === null);

// --- correo (Review Focus 2) ---
$chk('pideCorreo: solo el booleano true', EstandarFormato::pideCorreo((object) ['sent_email' => true]) === true);
$chk('pideCorreo: "true", 1, "1", "yes", null y ausente no envian',
    array_reduce(['true', 1, '1', 'yes', null], static fn($ok, $v) => $ok && EstandarFormato::pideCorreo((object) ['sent_email' => $v]) === false, true)
    && EstandarFormato::pideCorreo(new stdClass) === false);
$chk('resultadoCorreo: null => enviado; aviso => no enviado con su texto',
    EstandarFormato::resultadoCorreo(null) === ['enviado' => true, 'aviso' => null]
    && EstandarFormato::resultadoCorreo('x') === ['enviado' => false, 'aviso' => 'x']);

// ---------------------------------------------------------------------------
echo "\n== T5: cotizacionModel (notas, cliente para el papel) con conexion falsa ==\n";
// ---------------------------------------------------------------------------
require_once __DIR__ . '/../src/Models/cotizacionModel.php';

/** Conexion falsa: registra SQL y parametros y contesta lo minimo que lee el modelo. */
final class ConexionFalsaEst
{
    /** @var array<int,array{0:string,1:array}> cada execute(), en orden */
    public array $ejecutados = [];
    /** @var string[] cada SQL preparado o consultado, en orden */
    public array $consultas = [];
    /** Filas de "SELECT c.* ..." (getCotizaciones / getCotizacionesPaginated). */
    public array $cabeceras = [];
    /** Filas de "SELECT * FROM cotizacion_items". */
    public array $lineas = [];
    /** [concepto => monto] de cotizacion_ajustes (lo que da FETCH_KEY_PAIR). */
    public array $ajustes = [];
    /** Fila de "SELECT * FROM clients" (false = no existe). */
    public array|false $cliente = false;
    public int $maxNumero = 6;
    /** Cuantos INSERT de cabecera chocan con uk_cotizaciones_numero antes de pasar. */
    public int $choquesNumero = 0;
    /** Lo que devuelve el SELECT ... FOR UPDATE de actualizarConFormato (false = la borraron). */
    public array|false $filaActual = ['code' => 'COT-000004', 'numero' => 4];
    public bool $lockLibre = true;
    /** true = todo prepare() lanza (DB caida o tabla inexistente). */
    public bool $fallarTodo = false;
    /** Si el SQL preparado contiene este texto, prepare() lanza 1054 (columna desconocida: una DB sin la 042). */
    public ?string $fallarSiNombra = null;
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $locksTomados = 0;
    public int $locksSoltados = 0;
    private bool $enTransaccion = false;

    public static function error(int $codigo, string $detalle): PDOException
    {
        $e = new PDOException("SQLSTATE[23000]: {$codigo} {$detalle}");
        $e->errorInfo = ['23000', $codigo, $detalle];
        return $e;
    }

    public function query(string $sql): SentenciaFalsaEst
    {
        $this->consultas[] = $sql;
        if (str_contains($sql, 'GET_LOCK')) {
            $this->locksTomados++;
            return new SentenciaFalsaEst($this, $sql, $this->lockLibre ? 1 : 0);
        }
        if (str_contains($sql, 'RELEASE_LOCK')) {
            $this->locksSoltados++;
            return new SentenciaFalsaEst($this, $sql, 1);
        }
        if (str_contains($sql, 'MAX(numero)')) {
            return new SentenciaFalsaEst($this, $sql, $this->maxNumero + 1);
        }
        return new SentenciaFalsaEst($this, $sql);
    }

    public function prepare(string $sql): SentenciaFalsaEst
    {
        $this->consultas[] = $sql;
        if ($this->fallarSiNombra !== null && str_contains($sql, $this->fallarSiNombra)) {
            throw self::error(1054, "Unknown column '" . $this->fallarSiNombra . "' in 'field list'");
        }
        if ($this->fallarTodo) {
            throw self::error(1146, "Table 'tenant.cotizacion_ajustes' doesn't exist");
        }
        return new SentenciaFalsaEst($this, $sql);
    }

    public function beginTransaction(): bool { $this->enTransaccion = true; return true; }
    public function commit(): bool { $this->enTransaccion = false; $this->commits++; return true; }
    public function rollBack(): bool { $this->enTransaccion = false; $this->rollbacks++; return true; }
    public function inTransaction(): bool { return $this->enTransaccion; }
    public function lastInsertId(): string { return '77'; }

    /** Parametros de cada execute() cuyo SQL empieza con $inicio. */
    public function paramsDe(string $inicio): array
    {
        $out = [];
        foreach ($this->ejecutados as [$sql, $params]) {
            if (str_starts_with(ltrim($sql), $inicio)) {
                $out[] = $params;
            }
        }
        return $out;
    }

    /** ¿Algun SQL registrado contiene $texto? */
    public function huboSql(string $texto): bool
    {
        foreach ($this->consultas as $sql) {
            if (str_contains($sql, $texto)) {
                return true;
            }
        }
        return false;
    }
}

final class SentenciaFalsaEst
{
    public function __construct(private ConexionFalsaEst $c, private string $sql, private mixed $columna = null) {}

    public function bindValue($clave, $valor, $tipo = null): bool { return true; }

    public function execute(?array $params = null): bool
    {
        $this->c->ejecutados[] = [$this->sql, $params ?? []];
        if (str_starts_with(ltrim($this->sql), 'INSERT INTO cotizaciones') && $this->c->choquesNumero > 0) {
            $this->c->choquesNumero--;
            $this->c->maxNumero++; // otra caja grabo ese numero mientras tanto
            throw ConexionFalsaEst::error(1062, "Duplicate entry '" . $this->c->maxNumero . "' for key 'cotizaciones.uk_cotizaciones_numero'");
        }
        return true;
    }

    public function fetchColumn() { return $this->columna; }

    public function fetch()
    {
        if (str_contains($this->sql, 'FOR UPDATE')) {
            return $this->c->filaActual;
        }
        if (str_contains($this->sql, 'FROM clients')) {
            return $this->c->cliente;
        }
        return false;
    }

    public function fetchAll($modo = null): array
    {
        if (str_starts_with($this->sql, 'SELECT c.*')) {
            return $this->c->cabeceras;
        }
        if (str_starts_with($this->sql, 'SELECT * FROM cotizacion_items')) {
            return $this->c->lineas;
        }
        if (str_contains($this->sql, 'FROM cotizacion_ajustes')) {
            return $modo === PDO::FETCH_KEY_PAIR ? $this->c->ajustes : [];
        }
        return [];
    }
}

/** Modelo sin constructor (no conecta) con la conexion falsa puesta. */
$modeloEst = static function (ConexionFalsaEst $c): cotizacionModel {
    $m = (new ReflectionClass('cotizacionModel'))->newInstanceWithoutConstructor();
    (new ReflectionProperty('cotizacionModel', 'conexion'))->setValue($m, $c);
    return $m;
};
// Los error_log del modelo (esperados en estos casos) no ensucian la salida.
$logPrevioT5 = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_cotizacion_estandar_t5.log');
$lineaT5 = ['product_id' => null, 'description' => 'Pantalla', 'quantity' => 2.0, 'amount' => 28000.0, 'unidad_medida' => '43',
    'indicador_facturacion' => 1, 'indicador_bien_servicio' => 1];
$cotT5 = ['date' => null, 'client_id' => 7, 'items' => [$lineaT5], 'ajustes' => ['descuento' => 0.0], 'notas' => "Pago 50%\nCuenta X"];
$totT5 = FerreteriaFormato::totales(FerreteriaFormato::lineasDesdeFilas($cotT5['items']), ['descuento' => 0.0]);

$c = new ConexionFalsaEst();
$c->maxNumero = 0;
$r = $modeloEst($c)->crearConFormato($cotT5, $totT5, 'estandar', 5, 'Q & F');
$chk('crear estandar: success con code COT-000001 y el total (56,000 + ITBIS 10,080)',
    $r[0] === 'success' && $r[1]['code'] === 'COT-000001' && $r[1]['total'] === 66080.0);
$chk('crear estandar: una sola sentencia UPDATE cotizaciones SET notas, con el texto y el id',
    $c->paramsDe('UPDATE cotizaciones SET notas') === [[':notas' => "Pago 50%\nCuenta X", ':id' => 77]]);
$chk('crear estandar: un commit y ningun rollback', $c->commits === 1 && $c->rollbacks === 0);

// Lo que pasa Ferreteria (sin la clave notas): ninguna sentencia nombra la columna.
$cotFer = $cotT5;
unset($cotFer['notas']);
$c = new ConexionFalsaEst();
$modeloEst($c)->crearConFormato($cotFer, $totT5, 'ferreteria', 5, 'X');
$chk('crear sin la clave notas (Ferreteria): ningun SQL nombra notas', !$c->huboSql('notas'));
$c = new ConexionFalsaEst();
$modeloEst($c)->actualizarConFormato(4, $cotFer, $totT5, 5, 'X');
$chk('actualizar sin la clave notas: ningun SQL nombra notas', !$c->huboSql('notas'));

$c = new ConexionFalsaEst();
$cotNull = $cotT5;
$cotNull['notas'] = null;
$r = $modeloEst($c)->actualizarConFormato(4, $cotNull, $totT5, 5, 'X');
$chk('actualizar con notas null: escribe NULL (un PUT sin notas las borra)',
    $r[0] === 'success' && $c->paramsDe('UPDATE cotizaciones SET notas') === [[':notas' => null, ':id' => 4]]);

// Review Focus 3: una DB sin la 042 no guarda a medias.
$c = new ConexionFalsaEst();
$c->fallarSiNombra = 'notas';
$r = $modeloEst($c)->crearConFormato($cotT5, $totT5, 'estandar', 5, 'X');
$chk('sin la 042 (crear): error, un rollback y ni un commit', $r[0] === 'error' && $c->rollbacks === 1 && $c->commits === 0);
$chk('sin la 042: el mensaje no nombra la columna ni SQL',
    !str_contains($r[1], 'notas') && !str_contains($r[1], 'SQL') && !str_contains($r[1], 'Unknown'));
$c = new ConexionFalsaEst();
$c->fallarSiNombra = 'notas';
$r = $modeloEst($c)->actualizarConFormato(4, $cotT5, $totT5, 5, 'X');
$chk('sin la 042 (actualizar): error, un rollback y ni un commit', $r[0] === 'error' && $c->rollbacks === 1 && $c->commits === 0);

// Datos del cliente para el papel.
$c = new ConexionFalsaEst();
$c->cliente = ['client_name' => 'Q&F', 'company_name' => 'Q&F VARIEDADES', 'razon_social' => 'Q & F VARIEDADES SRL', 'rnc' => '133454394',
    'email' => 'a@b.c', 'phone_number' => '809-555-0101', 'direccion' => 'Calle 39', 'municipio' => 'x'];
$chk('getClienteParaPapel: las siete claves, con telefono de phone_number',
    $modeloEst($c)->getClienteParaPapel(7) === ['client_name' => 'Q&F', 'company_name' => 'Q&F VARIEDADES', 'razon_social' => 'Q & F VARIEDADES SRL',
        'rnc' => '133454394', 'email' => 'a@b.c', 'telefono' => '809-555-0101', 'direccion' => 'Calle 39']);
$chk('getCliente (Ferreteria) sigue con sus cinco claves',
    array_keys($modeloEst($c)->getCliente(7)) === ['client_name', 'company_name', 'razon_social', 'rnc', 'email']);
$c->cliente = false;
$chk('getClienteParaPapel: cliente que no existe => null', $modeloEst($c)->getClienteParaPapel(7) === null);
ini_set('error_log', (string) $logPrevioT5);
// ---------------------------------------------------------------------------
echo "\n== T6: papel (cabecera, cliente, tabla) ==\n";
// ---------------------------------------------------------------------------
require_once __DIR__ . '/../src/Utils/Cotizacion/EstandarCotizacionPdf.php';

$iso = static fn(string $s): string => mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
$escPdf = static fn(string $s): string => strtr($iso($s), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
// Paginas = objetos "/Type /Page" (el \b deja fuera el "/Type /Pages" del arbol).
$contarPaginas = static fn(string $bytes): int => (int) preg_match_all('#/Type /Page\b#', $bytes);
// FPDF escribe primero el contenido de las paginas, en orden, y despues los
// recursos (el logo): los N primeros streams son las N paginas. Van comprimidos.
$paginasPdf = static function (string $bytes) use ($contarPaginas): array {
    preg_match_all('/stream\n(.*?)\nendstream/s', $bytes, $m);
    $paginas = [];
    foreach (array_slice($m[1], 0, $contarPaginas($bytes)) as $s) {
        $plano = @gzuncompress($s);
        $paginas[] = $plano === false ? $s : $plano;
    }
    return $paginas;
};
/** ¿La pagina imprime $s (UTF-8)? El texto va en ISO-8859-1 y con (, ) y \ escapados dentro de "(...) Tj". */
$tiene = static fn(string $pagina, string $s): bool => str_contains($pagina, $escPdf($s));
/** Todo el texto de la pagina (cada "(...) Tj" sin escapes), uno tras otro. */
$cadenas = static function (string $pagina): string {
    preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\) Tj/s', $pagina, $m);
    return implode('', array_map(static fn($t) => stripcslashes($t), $m[1]));
};
/** [x, y] en puntos del primer texto que contiene $s (y crece hacia ARRIBA), o null. */
$pos = static function (string $pagina, string $s) use ($escPdf): ?array {
    if (!preg_match('/BT (-?[\d.]+) (-?[\d.]+) Td \([^)]*?' . preg_quote($escPdf($s), '/') . '/s', $pagina, $m)) {
        return null;
    }
    return [(float) $m[1], (float) $m[2]];
};
/** numero de fuente => 'B' (negrita) o '' , desde los recursos del PDF. */
$fuentesDe = static function (string $bytes): array {
    $mapa = [];
    preg_match_all('#/F(\d+) (\d+) 0 R#', $bytes, $r, PREG_SET_ORDER);
    foreach ($r as [, $f, $obj]) {
        if (preg_match('#\n' . $obj . ' 0 obj\n<</Type /Font\n/BaseFont /([A-Za-z-]+)#', $bytes, $b)) {
            $mapa[(int) $f] = str_contains($b[1], 'Bold') ? 'B' : '';
        }
    }
    return $mapa;
};
/** Cada texto de la pagina con su caja aproximada: x0, x1 (puntos), y (baseline), tam (pt) y texto. */
$cajasDe = static function (string $pagina, array $fuentes): array {
    $f = 1;
    $tam = 10.0;
    $items = [];
    $medidor = new FPDF('P', 'mm', 'Letter');
    $medidor->AddPage();
    preg_match_all('#BT /F(\d+) ([\d.]+) Tf ET|BT (-?[\d.]+) (-?[\d.]+) Td \(((?:\\\\.|[^\\\\)])*)\) Tj ET#s', $pagina, $m, PREG_SET_ORDER);
    foreach ($m as $g) {
        if (($g[1] ?? '') !== '') {
            $f = (int) $g[1];
            $tam = (float) $g[2];
            continue;
        }
        $texto = stripcslashes($g[5]);
        $medidor->SetFont('Helvetica', $fuentes[$f] ?? '', $tam);
        $x = (float) $g[3];
        $items[] = ['x0' => $x, 'x1' => $x + $medidor->GetStringWidth($texto) * 72 / 25.4, 'y' => (float) $g[4], 'tam' => $tam, 'texto' => $texto];
    }
    return $items;
};
/**
 * Lo que habria que ver a ojo: textos fuera de los margenes (15 mm) o encimados con otro.
 * Sustituto de mirar el PDF (aqui no hay con que renderizarlo): las dos fallas del papel de
 * Gratex (un monto que pisa su etiqueta, un bloque sobre otro) salen aqui.
 */
$problemasGeometria = static function (string $bytes) use ($paginasPdf, $fuentesDe, $cajasDe): array {
    $fuentes = $fuentesDe($bytes);
    $problemas = [];
    $izq = 15 * 72 / 25.4 - 1;
    $der = (215.9 - 15) * 72 / 25.4 + 1;
    foreach ($paginasPdf($bytes) as $n => $pagina) {
        $it = array_values(array_filter($cajasDe($pagina, $fuentes), static fn($a) => trim($a['texto']) !== ''));
        foreach ($it as $a) {
            if ($a['x0'] < $izq || $a['x1'] > $der) {
                $problemas[] = 'p' . ($n + 1) . ": «{$a['texto']}» fuera de los margenes";
            }
        }
        for ($i = 0, $c = count($it); $i < $c; $i++) {
            for ($j = $i + 1; $j < $c; $j++) {
                $a = $it[$i];
                $b = $it[$j];
                if (min($a['x1'], $b['x1']) - max($a['x0'], $b['x0']) <= 1.0) {
                    continue;
                }
                if (abs($a['y'] - $b['y']) < 0.6 * min($a['tam'], $b['tam'])) {
                    $problemas[] = 'p' . ($n + 1) . ": «{$a['texto']}» y «{$b['texto']}» se pisan";
                }
            }
        }
    }
    return array_slice($problemas, 0, 5);
};
/** El codigo de un archivo sin comentarios (para revisar que nombres usa de verdad). */
$sinComentarios = static function (string $ruta) use ($leer): string {
    $codigo = '';
    foreach (token_get_all($leer($ruta)) as $tok) {
        if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $codigo .= is_array($tok) ? $tok[1] : $tok;
    }
    return $codigo;
};

// Datos de muestra: la cotizacion de Q & F (la del reporte) y sus totales.
$emisorQf = ['razon_social' => 'Q & F Variedades SRL', 'nombre_comercial' => null, 'rnc' => '133454394',
    'direccion' => 'Calle 39 Este, Ensanche Luperón, Santo Domingo', 'telefono' => '', 'correo' => '', 'website' => ''];
$clienteQf = ['razon_social' => 'Q&F VARIEDADES SRL', 'company_name' => 'Q&F VARIEDADES', 'client_name' => 'Q&F', 'rnc' => '133454394',
    'email' => '', 'telefono' => '', 'direccion' => ''];
$lineasQf = [
    ['description' => 'Pantalla Led p3.91 (Huidu)', 'quantity' => 24.0, 'amount' => 28000.0, 'indicador_facturacion' => 1],
    ['description' => 'Procesador A5 (Huidu)', 'quantity' => 1.0, 'amount' => 24000.0, 'indicador_facturacion' => 1],
    ['description' => 'Instalación', 'quantity' => 1.0, 'amount' => 60000.0, 'indicador_facturacion' => 1],
];
$totalesDe = static fn(array $lineas, float $descuento = 0.0): array => FerreteriaFormato::totales(
    array_map(static fn($l) => ['quantity' => $l['quantity'], 'amount' => $l['amount'], 'indicador_facturacion' => $l['indicador_facturacion']], $lineas),
    ['descuento' => $descuento]
);
/** El renderizador con los datos de Q & F; $o cambia code, date, descuento, notas, emisor, cliente, logo o banda. */
$papel = static function (?array $lineas = null, array $o = []) use ($lineasQf, $emisorQf, $clienteQf, $totalesDe): EstandarCotizacionPdf {
    $lineas ??= $lineasQf;
    return new EstandarCotizacionPdf([
        'code' => array_key_exists('code', $o) ? $o['code'] : 'COT-000001',
        'date' => $o['date'] ?? '2026-11-30 11:12:32',
        'items' => $lineas,
        'totales' => $totalesDe($lineas, (float) ($o['descuento'] ?? 0.0)),
        'notas' => $o['notas'] ?? null,
    ], $o['emisor'] ?? $emisorQf, $o['cliente'] ?? $clienteQf, $o['logo'] ?? null, $o['banda'] ?? null);
};
$render = static fn(?array $lineas = null, array $o = []): string => $papel($lineas, $o)->render();
$muchas = static fn(int $n, int $indicador = 1): array => array_map(static fn(int $i): array => [
    'description' => 'Articulo numero ' . $i, 'quantity' => 1.0 + $i % 3, 'amount' => 100.0 + $i, 'indicador_facturacion' => $indicador,
], range(1, $n));
$prohibidas = ['Gratex', '790371603', 'pagoenlinea', '849-401-1017', '60%'];
$sinProhibidas = static function (array $paginas) use ($cadenas, $prohibidas): bool {
    $todo = implode(' ', array_map($cadenas, $paginas));
    foreach ($prohibidas as $p) {
        if (stripos($todo, $p) !== false) {
            return false;
        }
    }
    return true;
};

$chk('puro: ni el renderizador ni la hoja mencionan Database, TenantResolver, BrandingResolver, EmisorConfigModel ni TenantMail',
    !preg_match('/\b(Database|TenantResolver|BrandingResolver|EmisorConfigModel|TenantMail)\b/',
        $sinComentarios('src/Utils/Cotizacion/EstandarCotizacionPdf.php') . $sinComentarios('src/Utils/Cotizacion/EstandarCotizacionHoja.php')));

$bytesQf = $render();
$pgQf = $paginasPdf($bytesQf);
$chk('Q & F: una pagina', $contarPaginas($bytesQf) === 1 && count($pgQf) === 1);
foreach (['COTIZACIÓN', 'COT-000001', '30/11/2026', '133-45439-4', 'COTIZADO A', 'Q&F VARIEDADES SRL', 'Cant.', 'Descripción', 'Precio',
    'ITBIS', 'Importe', 'Pantalla Led p3.91 (Huidu)', '28,000.00', '672,000.00', '18%'] as $texto) {
    $chk("Q & F: la pagina dice «{$texto}»", $tiene($pgQf[0], $texto));
}
$chk('Q & F: nada de Gratex en el papel', $sinProhibidas($pgQf));
$chk('sin codigo: VISTA PREVIA y ningun COT-', ($p = $paginasPdf($render(null, ['code' => null]))[0]) && $tiene($p, 'VISTA PREVIA') && !$tiene($p, 'COT-'));
$chk('fecha en ceros o vacia: la de hoy (nunca 1969)', !$tiene($paginasPdf($render(null, ['date' => '0000-00-00 00:00:00']))[0], '1969')
    && !$tiene($paginasPdf($render(null, ['date' => '']))[0], '31/12/1969'));

// --- lo que no existe no se imprime (ni su rotulo) ---
$sinDatos = implode(' ', array_map($cadenas, $pgQf));
$chk('emisor sin telefono, correo ni sitio web: no sale "Tel", "E-mail" ni "@"',
    !str_contains($sinDatos, 'Tel') && !str_contains($sinDatos, 'E-mail') && !str_contains($sinDatos, '@'));
$conContacto = implode(' ', array_map($cadenas, $paginasPdf($render(null, ['emisor' => ['telefono' => '809-555-0101', 'correo' => 'ventas@qf.example', 'website' => 'www.qf.example'] + $emisorQf]))));
$chk('emisor con telefono, correo y sitio web: salen sus tres valores',
    str_contains($conContacto, '809-555-0101') && str_contains($conContacto, 'ventas@qf.example') && str_contains($conContacto, 'www.qf.example'));
$chk('nombre_comercial manda sobre la razon social',
    $tiene($paginasPdf($render(null, ['emisor' => ['nombre_comercial' => 'Q&F Led'] + $emisorQf]))[0], 'Q&F Led'));
$clienteConDatos = ['telefono' => '809-555-0202', 'email' => 'cliente@x.example', 'direccion' => 'Av. Duarte 10', 'client_name' => 'Pedro Pérez'] + $clienteQf;
$conCliente = $cadenas($paginasPdf($render(null, ['cliente' => $clienteConDatos]))[0]);
$chk('cliente con atencion, telefono, correo y direccion: salen',
    str_contains($conCliente, 'Pedro') && str_contains($conCliente, '809-555-0202') && str_contains($conCliente, 'cliente@x.example') && str_contains($conCliente, 'Av. Duarte 10'));

// --- Review Focus 5: datos vacios y logos rotos ---
$vacio = ['razon_social' => '', 'nombre_comercial' => '', 'rnc' => '', 'direccion' => '', 'telefono' => '', 'correo' => '', 'website' => ''];
$clienteVacio = ['razon_social' => '', 'company_name' => '', 'client_name' => '', 'rnc' => '', 'email' => '', 'telefono' => '', 'direccion' => ''];
$okVacio = true;
try {
    $txtVacio = implode(' ', array_map($cadenas, $paginasPdf($render(null, ['emisor' => $vacio, 'cliente' => $clienteVacio]))));
} catch (Throwable $e) {
    $okVacio = false;
    $txtVacio = '';
}
$chk('emisor y cliente sin ningun dato: no lanza, y no sale RNC, Tel ni E-mail', $okVacio && $txtVacio !== ''
    && !str_contains($txtVacio, 'RNC') && !str_contains($txtVacio, 'Tel') && !str_contains($txtVacio, 'E-mail'));
$logoRoto = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'logo_roto_estandar.jpeg';
file_put_contents($logoRoto, 'no soy una imagen');
try {
    $bytesRoto = $render(null, ['logo' => $logoRoto]);
    $okRoto = true;
} catch (Throwable $e) {
    $bytesRoto = '';
    $okRoto = false;
}
$chk('logo ilegible: no lanza y la razon social sale como texto', $okRoto && $tiene($paginasPdf($bytesRoto)[0], 'Q & F Variedades SRL'));
$logoBueno = __DIR__ . '/fixtures/ferreteria_logo.jpeg';
$bytesLogo = $render(null, ['logo' => $logoBueno]);
$chk('logo legible: el PDF lleva la imagen (/Subtype /Image) y el nombre sigue saliendo',
    str_contains($bytesLogo, '/Subtype /Image') && $tiene($paginasPdf($bytesLogo)[0], 'Q & F Variedades SRL'));
@unlink($logoRoto);

// --- tasas de ITBIS ---
$mixtas = $render([
    ['description' => 'A', 'quantity' => 1.0, 'amount' => 100.0, 'indicador_facturacion' => 1],
    ['description' => 'B', 'quantity' => 1.0, 'amount' => 100.0, 'indicador_facturacion' => 2],
    ['description' => 'C', 'quantity' => 1.0, 'amount' => 100.0, 'indicador_facturacion' => 3],
    ['description' => 'D', 'quantity' => 1.0, 'amount' => 100.0, 'indicador_facturacion' => 4],
]);
$txtMix = $cadenas($paginasPdf($mixtas)[0]);
$chk('tasas: 18%, 16%, 0% y Exento en sus filas', str_contains($txtMix, '18%') && str_contains($txtMix, '16%') && str_contains($txtMix, '0%') && str_contains($txtMix, 'Exento'));

// --- paginas ---
$bytes3 = $render($muchas(3));
$chk('3 lineas: una pagina y sin "Página X de Y"', $contarPaginas($bytes3) === 1 && !$tiene($paginasPdf($bytes3)[0], 'Página'));
$bytes80 = $render($muchas(80));
$pg80 = $paginasPdf($bytes80);
$n80 = count($pg80);
$chk('80 lineas: dos paginas o mas', $n80 >= 2);
$okPie = true;
$okBanda = true;
foreach ($pg80 as $i => $p) {
    $okPie = $okPie && $tiene($p, 'Página ' . ($i + 1) . ' de ' . $n80);
    if ($tiene($p, 'Articulo numero')) {
        $okBanda = $okBanda && $tiene($p, 'Cant.') && $tiene($p, 'Importe');
    }
}
$chk('80 lineas: cada pagina dice "Página i de N"', $okPie);
$chk('80 lineas: la banda de columnas se repite en toda pagina con filas', $okBanda);
$chk('80 lineas: «COTIZADO A» solo en la primera pagina y las demas dicen "continuación"',
    $tiene($pg80[0], 'COTIZADO A') && !$tiene($pg80[1], 'COTIZADO A') && $tiene($pg80[1], 'continuación'));
$descLarga = $render([['description' => str_repeat('descripcion muy larga ', 45), 'quantity' => 1.0, 'amount' => 10.0, 'indicador_facturacion' => 1]]);
$chk('una descripcion de 1000 caracteres cabe en su fila sin lanzar', $contarPaginas($descLarga) === 1);

// --- colores de la banda ---
$bandaOscura = $paginasPdf($render(null, ['banda' => ['fondo' => [20, 20, 20], 'texto' => [255, 255, 255]]]))[0];
$chk('banda con acento: usa su color de fondo (0.078 0.078 0.078 rg)', str_contains($bandaOscura, '0.078 0.078 0.078 rg'));
$chk('banda sin acento: el neutro oscuro (0.149 0.196 0.220 rg)', str_contains($pgQf[0], '0.149 0.196 0.220 rg'));

// --- geometria (el sustituto de mirar el PDF) ---
$chk('geometria: Q & F sin textos fuera de margen ni encimados', $problemasGeometria($bytesQf) === []);
$chk('geometria: 80 lineas sin textos fuera de margen ni encimados', $problemasGeometria($bytes80) === []);
$chk('geometria: con logo sin textos encimados', $problemasGeometria($bytesLogo) === []);

// ---------------------------------------------------------------------------
echo "\n== T7: papel (totales, notas, cierre) ==\n";
// ---------------------------------------------------------------------------
$hoja = new EstandarCotizacionHoja('P', 'mm', 'Letter');
$hoja->AddPage();
$hoja->SetFont('Helvetica', '', 11);
$chk('ajuste de letra: 99,999,999.99 cabe a 11 pt en ANCHO_MONTO', $hoja->tamanoQueCabe('99,999,999.99', EstandarCotizacionPdf::ANCHO_MONTO, 11.0, 7.0) === 11.0);
$t = $hoja->tamanoQueCabe('1,234,567,890.12', 24.0, 11.0, 7.0);
$hoja->SetFontSize($t);
$chk('ajuste de letra: un monto que no cabe baja de tamano, sin pasar de 7 pt, y entonces cabe',
    $t < 11.0 && $t >= 7.0 && $hoja->GetStringWidth('1,234,567,890.12') <= 24.0 - 2.0);
$hoja->SetFontSize(11);
$chk('envolver: una palabra de 300 caracteres se parte por caracteres y no pierde ninguno',
    strlen(implode('', $hoja->envolver(str_repeat('K', 300), 40.0))) === 300 && count($hoja->envolver(str_repeat('K', 300), 40.0)) > 1);
$chk('envolver: respeta los saltos de linea', $hoja->envolver("uno\ndos", 100.0) === ['uno', 'dos']);

// --- totales ---
$bytesTot = $render();
$pgTot = $paginasPdf($bytesTot)[0];
foreach (['Subtotal', '756,000.00', 'ITBIS 18%', '136,080.00', 'TOTAL RD$', '892,080.00', 'Aceptada por (firma y sello)'] as $texto) {
    $chk("totales: la pagina dice «{$texto}»", $tiene($pgTot, $texto));
}
$chk('totales: sin descuento no sale la fila Descuento', !$tiene($pgTot, 'Descuento'));
$pgDesc = $paginasPdf($render(null, ['descuento' => 1000.0]))[0];
$yS = $pos($pgDesc, 'Subtotal')[1] ?? 0;
$yD = $pos($pgDesc, 'Descuento')[1] ?? 0;
$yI = $pos($pgDesc, 'ITBIS 18%')[1] ?? 0;
$chk('descuento: la fila va entre Subtotal e ITBIS, con su monto en negativo (-1,000.00)',
    $tiene($pgDesc, '-1,000.00') && $yS > $yD && $yD > $yI);
$chk('descuento: TOTAL RD$ = 756,000 - 1,000 + ITBIS 135,900 = 890,900.00', $tiene($pgDesc, '135,900.00') && $tiene($pgDesc, '890,900.00'));

// --- Review Focus 4: extremos de dinero ---
$enorme = [['description' => 'Equipo', 'quantity' => 1.0, 'amount' => 1234567890.12, 'indicador_facturacion' => 1]];
try {
    $bytesEnorme = $render($enorme);
    $okEnorme = true;
} catch (Throwable $e) {
    $bytesEnorme = '';
    $okEnorme = false;
}
$pgEnorme = $okEnorme ? $paginasPdf($bytesEnorme)[0] : '';
$tamTotal = null;
foreach ($cajasDe($pgEnorme, $fuentesDe($bytesEnorme)) as $caja) {
    if ($caja['texto'] === '1,456,790,110.34') {
        $tamTotal = $caja['tam'];
    }
}
$chk('1,234,567,890.12: no lanza y salen el importe y el TOTAL (1,456,790,110.34)',
    $okEnorme && $tiene($pgEnorme, '1,234,567,890.12') && $tiene($pgEnorme, '1,456,790,110.34'));
$chk('1,234,567,890.12: el TOTAL baja de letra pero no de 7 pt', $tamTotal !== null && $tamTotal >= 7.0 && $tamTotal <= 12.0);
$chk('1,234,567,890.12: sin textos fuera de margen ni encimados', $okEnorme && $problemasGeometria($bytesEnorme) === []);
$cien = [['description' => 'Equipo', 'quantity' => 1.0, 'amount' => 100.0, 'indicador_facturacion' => 1]];
$pgCien = $paginasPdf($render($cien, ['descuento' => 100.0]))[0];
$chk('descuento del 100%: el TOTAL es 0.00 y el descuento sale en negativo', $tiene($pgCien, '0.00') && $tiene($pgCien, '-100.00'));
$pgExento = $cadenas($paginasPdf($render($muchas(2, 4)))[0]);
$chk('solo lineas exentas: la fila dice ITBIS (no ITBIS 18%) y vale 0.00', !str_contains($pgExento, 'ITBIS 18%') && str_contains($pgExento, '0.00'));

// --- notas (Review Focus 1) ---
$bytesNotas = $render(null, ['notas' => "Pago 50%\nCuenta X"]);
$pgNotas = $paginasPdf($bytesNotas)[0];
$chk('notas cortas: salen, en la misma pagina que los totales', $tiene($pgNotas, 'Notas y condiciones') && $tiene($pgNotas, 'Pago 50%') && $tiene($pgNotas, 'TOTAL RD$'));
$chk('notas cortas: a la izquierda de los totales', ($pos($pgNotas, 'Notas y condiciones')[0] ?? 999) < ($pos($pgNotas, 'Subtotal')[0] ?? 0));
$chk('notas con salto de linea: la segunda linea va debajo de la primera', ($pos($pgNotas, 'Pago 50%')[1] ?? 0) > ($pos($pgNotas, 'Cuenta X')[1] ?? 999));
$chk('notas: geometria sin textos encimados', $problemasGeometria($bytesNotas) === []);
$k2000 = $render(null, ['notas' => str_repeat('K', 2000)]);
$pgK = $paginasPdf($k2000);
$chk('notas de 2000 caracteres sin espacios: no pierde ninguno', substr_count(implode('', array_map($cadenas, $pgK)), 'K') === 2000);
$chk('notas de 2000 caracteres sin espacios: geometria sin textos fuera de margen ni encimados', $problemasGeometria($k2000) === []);
$palabras = $render(null, ['notas' => substr(str_repeat('palabra ', 250), 0, 2000)]);
$pgP = $paginasPdf($palabras);
$idxTot = $idxNot = null;
foreach ($pgP as $i => $p) {
    $idxTot ??= $tiene($p, 'TOTAL RD$') ? $i : null;
    $idxNot ??= $tiene($p, 'Notas y condiciones') ? $i : null;
}
$notasDebajo = $idxTot !== null && $idxNot !== null
    && ($idxNot > $idxTot || ($idxNot === $idxTot && ($pos($pgP[$idxNot], 'Notas y condiciones')[1] ?? 999) < ($pos($pgP[$idxTot], 'TOTAL RD$')[1] ?? 0)));
$chk('notas largas: van debajo de los totales (o en la pagina siguiente), nunca encima', $notasDebajo);
$chk('notas largas: salen todas las palabras', substr_count(implode(' ', array_map($cadenas, $pgP)), 'palabra') >= 249);
$chk('notas largas: geometria sin textos encimados', $problemasGeometria($palabras) === []);
$raras = implode(' ', array_map($cadenas, $paginasPdf($render(null, ['notas' => "Pago ✓ 50% — gracias 😀"]))));
$chk('notas con caracteres fuera de Latin-1: no lanzan y el resto del texto sale', str_contains($raras, 'Pago') && str_contains($raras, '50%'));

// --- invariantes: el bloque de totales nunca se parte (barrido de 1 a 60 lineas, sin notas y con seis lineas de notas) ---
$barrido = [];
$notas6 = implode("\n", array_map(static fn($i) => "Condicion numero $i de la cotizacion", range(1, 6)));
foreach ([null, $notas6] as $notasB) {
    for ($n = 1; $n <= 60; $n++) {
        $pgs = $paginasPdf($render($muchas($n), ['notas' => $notasB]));
        $conTotal = array_keys(array_filter($pgs, static fn($p) => $tiene($p, 'TOTAL RD$')));
        $conAcept = array_keys(array_filter($pgs, static fn($p) => $tiene($p, 'Aceptada por (firma y sello)')));
        $ok = count($conTotal) === 1 && count($conAcept) === 1 && $conAcept[0] >= $conTotal[0]
            && $tiene($pgs[$conTotal[0]], 'Subtotal') && $tiene($pgs[$conTotal[0]], 'ITBIS');
        if (!$ok) {
            $barrido[] = $n . ($notasB === null ? '' : '+notas');
        }
    }
}
$chk('barrido 1-60 lineas (con y sin notas): TOTAL RD$, Subtotal e ITBIS juntos en una sola pagina y "Aceptada por" una vez, despues',
    $barrido === []);

if ($escribirPdf) {
    $muestras = [
        'estandar_qf.pdf' => $render(null, ['notas' => "50% al ordenar y 50% contra entrega.\nCuenta corriente 000-000000-0 a nombre de la empresa.\nValida por 15 dias.", 'descuento' => 1000.0, 'logo' => $logoBueno]),
        'estandar_largo.pdf' => $render($muchas(80), ['notas' => $palabrasLargo = substr(str_repeat('Condicion de pago y entrega. ', 80), 0, 2000)]),
        'estandar_extremos.pdf' => $render(array_merge($enorme, $muchas(2, 4)), ['notas' => 'Montos grandes y lineas exentas.']),
    ];
    foreach ($muestras as $nombre => $bytes) {
        $chk('--pdf: tools/out/' . $nombre, file_put_contents(__DIR__ . '/out/' . $nombre, $bytes) > 0);
    }
}

// ---------------------------------------------------------------------------
echo "\n== T8: registro y contrato de EstandarFormato ==\n";
// ---------------------------------------------------------------------------
// Los metodos que leen la DB (crear, actualizar, vista previa, PDF) los cubre
// tests/test_cotizaciones_estandar.http, como en Ferreteria.
require_once __DIR__ . '/../src/Utils/Cotizacion/CotizacionFormatos.php';
$modeloSinDb = (new ReflectionClass('cotizacionModel'))->newInstanceWithoutConstructor();
$fEst = CotizacionFormatos::para('estandar', $modeloSinDb);
$chk("registro: existe('estandar')", CotizacionFormatos::existe('estandar'));
$chk("registro: para('estandar') es EstandarFormato de nombre estandar", $fEst instanceof EstandarFormato && $fEst->nombre() === 'estandar');
$chk('registro: permite "Enviar por correo"', $fEst->permiteCorreo() === true);
$chk('registro: Gratex y Ferreteria siguen registrados', CotizacionFormatos::existe('gratex') && CotizacionFormatos::existe('ferreteria'));
$chk('registro: el DEFAULT (NULL, desconocido, tenant sin la 011) sigue siendo gratex', CotizacionFormatos::DEFAULT === 'gratex'
    && CotizacionFormatos::para('desconocido', $modeloSinDb)->nombre() === 'gratex');
$chk('PUT sobre una cotizacion borrada con cuerpo estandar: resuelve estandar (para que responda su 404)',
    CotizacionFormatos::deLaFila(null, (object) ['formato' => 'estandar']) === 'estandar');
$chk('actualizar([]) => 404 sin tocar la DB',
    $fEst->actualizar([], new stdClass) === ['error', 'Esta cotización ya no existe. Puede que la hayan eliminado; vuelve al listado.', 404]);
$chk('el formato carga solo cuando se usa: Gratex no trae el codigo de estandar (carga perezosa en para())',
    str_contains($sinComentarios('src/Utils/Cotizacion/CotizacionFormatos.php'), "require_once __DIR__ . '/' . \$clase . '.php'"));

// @@SECCIONES@@ las tareas siguientes agregan las suyas aqui, encima del resumen.

printf("\n%d/%d OK\n", $total - $fallos, $total);
exit($fallos === 0 ? 0 : 1);
