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

// ---------------------------------------------------------------------------
// C) facturaModel con una conexion falsa: crear, editar y leer
// ---------------------------------------------------------------------------
echo "\n== C) facturaModel: crear, editar y leer con una conexion falsa ==\n";
require_once __DIR__ . '/../src/Models/facturaModel.php';

/** Sentencia falsa: anota execute() y responde con las filas que el guion de la conexion tiene para su SQL. */
final class FsSentenciaFalsa
{
    public function __construct(private FsConexionFalsa $c, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->c->llamadas[] = ['execute', $this->sql, $params ?? []];
        $error = $this->c->errorPara($this->sql);
        if ($error !== null) {
            throw $error;
        }
        return true;
    }

    public function fetch(int $modo = PDO::FETCH_BOTH): mixed
    {
        return $this->c->filasPara($this->sql)[0] ?? false;
    }

    public function fetchAll(int $modo = PDO::FETCH_BOTH): array
    {
        $filas = $this->c->filasPara($this->sql);
        if ($modo === PDO::FETCH_KEY_PAIR) {
            $pares = [];
            foreach ($filas as $fila) {
                $valores = array_values($fila);
                $pares[$valores[0]] = $valores[1];
            }
            return $pares;
        }
        return $filas;
    }

    public function fetchColumn(int $columna = 0): mixed
    {
        $fila = $this->c->filasPara($this->sql)[0] ?? null;
        return $fila === null ? false : (array_values($fila)[$columna] ?? false);
    }
}

/**
 * Conexion falsa que anota el SQL y los parametros y nunca toca MySQL. $filas
 * (fragmento de SQL => filas) dice que devuelve cada SELECT y $errores
 * (fragmento => excepcion) que sentencia falla al ejecutarse. El SQL se guarda
 * con los espacios colapsados.
 */
final class FsConexionFalsa
{
    /** @var array<int,array> ['prepare'|'query', sql] | ['execute', sql, params] | ['begin'] | ['commit'] | ['rollback'] */
    public array $llamadas = [];
    /** @var array<string,array> */
    public array $filas = [];
    /** @var array<string,Throwable> */
    public array $errores = [];
    private bool $abierta = false;

    /** La guarda de las cuentas (CuentaGuardas) pregunta el motor para bloquear la fila. */
    public function getAttribute(int $atributo): mixed
    {
        return $atributo === PDO::ATTR_DRIVER_NAME ? 'mysql' : null;
    }

    public function prepare(string $sql): FsSentenciaFalsa
    {
        $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
        $this->llamadas[] = ['prepare', $sql];
        return new FsSentenciaFalsa($this, $sql);
    }

    public function query(string $sql): FsSentenciaFalsa
    {
        $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
        $this->llamadas[] = ['query', $sql];
        return new FsSentenciaFalsa($this, $sql);
    }

    public function beginTransaction(): bool
    {
        $this->llamadas[] = ['begin'];
        $this->abierta = true;
        return true;
    }

    public function commit(): bool
    {
        $this->llamadas[] = ['commit'];
        $this->abierta = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->llamadas[] = ['rollback'];
        $this->abierta = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->abierta;
    }

    public function lastInsertId(): string
    {
        return '41';
    }

    public function filasPara(string $sql): array
    {
        foreach ($this->filas as $fragmento => $filas) {
            if (str_contains($sql, $fragmento)) {
                return $filas;
            }
        }
        return [];
    }

    public function errorPara(string $sql): ?Throwable
    {
        foreach ($this->errores as $fragmento => $error) {
            if (str_contains($sql, $fragmento)) {
                return $error;
            }
        }
        return null;
    }

    public function contar(string $tipo): int
    {
        return count(array_filter($this->llamadas, static fn(array $l): bool => $l[0] === $tipo));
    }

    /** @return array<int,array{0:string,1:array}> [sql, params] de lo ejecutado cuyo SQL contiene $fragmento */
    public function ejecutadas(string $fragmento): array
    {
        $out = [];
        foreach ($this->llamadas as $l) {
            if ($l[0] === 'execute' && str_contains($l[1], $fragmento)) {
                $out[] = [$l[1], $l[2]];
            }
        }
        return $out;
    }

    /** ¿Alguna sentencia (preparada, ejecutada o consulta) nombra $fragmento? */
    public function nombra(string $fragmento): bool
    {
        foreach ($this->llamadas as $l) {
            if (isset($l[1]) && is_string($l[1]) && str_contains($l[1], $fragmento)) {
                return true;
            }
        }
        return false;
    }
}

/** Un facturaModel que habla con la conexion falsa $c (sin su constructor: no abre la base). */
function fs_modelo(FsConexionFalsa $c): facturaModel
{
    $modelo = (new ReflectionClass(facturaModel::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(facturaModel::class, 'conexion'))->setValue($modelo, $c);
    return $modelo;
}

/** La empresa de la peticion: con la hoja $formato ('ferreteria' tiene el grupo), o ninguna (null). */
function fs_empresa(?string $formato): void
{
    (new ReflectionProperty(TenantResolver::class, 'current'))
        ->setValue(null, $formato === null ? null : ['tipo' => 'app', 'cotizacion_formato' => $formato]);
}

/** [concepto, monto] de cada INSERT INTO factura_ajustes ejecutado, en orden. */
function fs_inserts_ajustes(FsConexionFalsa $c): array
{
    return array_map(
        static fn(array $e): array => [$e[1][':concepto'] ?? null, $e[1][':monto'] ?? null],
        $c->ejecutadas('INSERT INTO factura_ajustes')
    );
}

$lineaLibre = ['description' => 'Tubo PVC 2 pulgadas', 'quantity' => 1, 'amount' => 118000, 'unidad_medida' => '43'];
$cuerpoBase = ['no_factura' => 'T-1', 'client_name' => 'Cliente de prueba', 'user_id' => 1, 'date' => '2026-12-18 10:00:00', 'items' => [$lineaLibre]];
$ajusteCompleto = FacturaSimpleAjustes::normalizar(
    ['cargos_bancarios' => 500, 'manejo_bancario' => 250, 'mano_obra' => 12000, 'abono' => 20000, 'retencion_isr' => true]
);
$filaGuardada = static fn(string $total): array => [
    'id' => 7, 'tipo_ecf' => null, 'pos_idempotency_key' => null, 'no_factura' => 'T-1', 'date' => '2026-12-18 10:00:00',
    'client_id' => null, 'client_name' => 'Cliente de prueba', 'NCF' => null, 'tipo_pago' => 1, 'dias_credito' => null, 'total' => $total,
];
$errorTabla = static fn(): PDOException => new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'tenant.factura_ajustes' doesn't exist");
// Un corte de la base: un fallo de lectura que NO es la tabla ausente.
$corte = static fn(): PDOException => new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');

// --- crear ---
fs_empresa('ferreteria');
$c = new FsConexionFalsa();
$c->filas['FROM facturas f LEFT JOIN clients'] = [['id' => 41, 'tipo_ecf' => null, 'total' => '130750.00']];
$r = fs_modelo($c)->createFacturaSimple([...$cuerpoBase, 'ajustes' => $ajusteCompleto, 'total' => 1]);
$insertFactura = $c->ejecutadas('INSERT INTO facturas')[0][1] ?? [];
wa_chk('C1: crear con los cargos y abonos del caso completo guarda la factura', ($r[0] ?? null) === 'success', $r);
wa_chk('C1: el total de la factura es el Total (130750) y el total del cuerpo se ignora', ($insertFactura[':total'] ?? null) === 130750.0, $insertFactura);
wa_chk('C1: guarda cinco filas de factura_ajustes, en orden y con la retencion como monto',
    fs_inserts_ajustes($c) === [['cargos_bancarios', 500.0], ['manejo_bancario', 250.0], ['mano_obra', 12000.0], ['abono', 20000.0], ['retencion_isr', 5900.0]],
    fs_inserts_ajustes($c));
wa_chk('C1: todas las filas son de la factura recien creada (41)',
    array_unique(array_map(static fn(array $e): mixed => $e[1][':factura_id'] ?? null, $c->ejecutadas('INSERT INTO factura_ajustes'))) === [41]);
wa_chk('C1: una transaccion, con commit y sin rollback', $c->contar('begin') === 1 && $c->contar('commit') === 1 && $c->contar('rollback') === 0, $c->llamadas);

$c = new FsConexionFalsa();
$c->filas['FROM facturas f LEFT JOIN clients'] = [['id' => 41, 'tipo_ecf' => null, 'total' => '118000.00']];
fs_modelo($c)->createFacturaSimple($cuerpoBase);
wa_chk('C2: crear sin la llave ajustes: total = la suma de las lineas y ninguna escritura en factura_ajustes',
    ($c->ejecutadas('INSERT INTO facturas')[0][1][':total'] ?? null) === 118000.0
    && $c->ejecutadas('INSERT INTO factura_ajustes') === [] && $c->ejecutadas('DELETE FROM factura_ajustes') === []);
$c = new FsConexionFalsa();
$c->filas['FROM facturas f LEFT JOIN clients'] = [['id' => 41, 'tipo_ecf' => null, 'total' => '118000.00']];
fs_modelo($c)->createFacturaSimple([...$cuerpoBase, 'ajustes' => FacturaSimpleAjustes::normalizar([])]);
wa_chk('C3: crear con la llave ajustes en ceros: igual que sin ella',
    ($c->ejecutadas('INSERT INTO facturas')[0][1][':total'] ?? null) === 118000.0
    && $c->ejecutadas('INSERT INTO factura_ajustes') === [] && $c->ejecutadas('DELETE FROM factura_ajustes') === []);
$c = new FsConexionFalsa();
fs_modelo($c)->createFacturaSimple([...$cuerpoBase, 'total' => 99.5]);
wa_chk('C3b: sin ajustes el total del cuerpo sigue mandando, como hoy', ($c->ejecutadas('INSERT INTO facturas')[0][1][':total'] ?? null) === 99.5);

$c = new FsConexionFalsa();
$abonoDeMas = FacturaSimpleAjustes::normalizar(['cargos_bancarios' => 500, 'manejo_bancario' => 250, 'mano_obra' => 12000, 'abono' => 130751]);
$r = fs_modelo($c)->createFacturaSimple([...$cuerpoBase, 'ajustes' => $abonoDeMas]);
wa_chk('C4: un abono mayor que lo adeudado se rechaza antes de abrir la transaccion',
    $r === ['error', 'El abono (RD$ 130,751.00) no puede ser mayor que lo adeudado (RD$ 130,750.00).'] && $c->contar('begin') === 0, [$r, $c->llamadas]);

$c = new FsConexionFalsa();
$c->errores['INSERT INTO factura_ajustes'] = $errorTabla();
[$r, , $log] = wa_con_log(static fn() => fs_modelo($c)->createFacturaSimple([...$cuerpoBase, 'ajustes' => $ajusteCompleto]));
wa_chk('C5: si falta la tabla (migracion 045 sin correr) la factura no se guarda: mensaje llano, rollback y sin commit',
    $r === ['error', 'No se pudo guardar la factura. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.']
    && $c->contar('rollback') === 1 && $c->contar('commit') === 0, [$r, $c->llamadas]);
wa_chk('C5: el detalle tecnico va solo al log', str_contains($log, 'factura_ajustes') && !str_contains(json_encode($r, JSON_UNESCAPED_UNICODE), 'SQLSTATE'), $log);

// --- editar ---
$lineasGuardadas = [['id' => 1, 'subtotal' => '118000.00', 'description' => 'Tubo PVC 2 pulgadas']];
$filasAjustes = [['concepto' => 'mano_obra', 'monto' => '12000.00'], ['concepto' => 'retencion_isr', 'monto' => '5900.00']];
$armar = static function (string $totalGuardado, bool $conAjustes) use ($filaGuardada, $lineasGuardadas, $filasAjustes): FsConexionFalsa {
    $c = new FsConexionFalsa();
    $c->filas['SELECT * FROM facturas WHERE id'] = [$filaGuardada($totalGuardado)];
    $c->filas['FROM facturas f LEFT JOIN clients'] = [['id' => 7, 'tipo_ecf' => null, 'total' => $totalGuardado]];
    $c->filas['FROM factura_items WHERE factura_id'] = $lineasGuardadas;
    $c->filas['FROM factura_ajustes'] = $conAjustes ? $filasAjustes : [];
    return $c;
};
$totalActualizado = static fn(FsConexionFalsa $c): mixed => $c->ejecutadas('UPDATE facturas SET')[0][1][':total'] ?? null;
$sinEscrituras = static fn(FsConexionFalsa $c): bool => $c->ejecutadas('INSERT INTO factura_ajustes') === [] && $c->ejecutadas('DELETE FROM factura_ajustes') === [];

fs_empresa('ferreteria');
$c = $armar('130000.00', true);
fs_modelo($c)->updateFacturaSimple(7, ['client_name' => 'Otro nombre']);
wa_chk('U1: editar sin la llave y sin lineas deja el total guardado y las filas como estan',
    $totalActualizado($c) === 130000.0 && $sinEscrituras($c), [$totalActualizado($c), $c->llamadas]);

$c = $armar('130000.00', true);
fs_modelo($c)->updateFacturaSimple(7, ['items' => [['description' => 'Tubo', 'quantity' => 1, 'amount' => 100000, 'unidad_medida' => '43']]]);
wa_chk('U2: lineas nuevas sin la llave: el total y la retencion guardada se recalculan con el Subtotal nuevo',
    $totalActualizado($c) === 112000.0
    && count($c->ejecutadas('DELETE FROM factura_ajustes')) === 1
    && fs_inserts_ajustes($c) === [['mano_obra', 12000.0], ['retencion_isr', 5000.0]],
    [$totalActualizado($c), fs_inserts_ajustes($c)]);

$c = $armar('130000.00', true);
fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar([])]);
wa_chk('U3: la llave en ceros borra las filas y el total vuelve a ser la suma de las lineas guardadas',
    $totalActualizado($c) === 118000.0 && count($c->ejecutadas('DELETE FROM factura_ajustes')) === 1 && fs_inserts_ajustes($c) === [],
    [$totalActualizado($c), $c->llamadas]);
$c = $armar('130000.00', false);
fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar([])]);
wa_chk('U3b: la llave en ceros en una factura que no tenia cargos no cambia su total guardado',
    $totalActualizado($c) === 130000.0 && fs_inserts_ajustes($c) === [], $totalActualizado($c));

$c = $armar('118000.00', false);
fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar(['mano_obra' => 5000])]);
wa_chk('U4: agregar mano de obra sin tocar las lineas: Total = suma guardada + 5000 y una fila nueva',
    $totalActualizado($c) === 123000.0 && count($c->ejecutadas('DELETE FROM factura_ajustes')) === 1 && fs_inserts_ajustes($c) === [['mano_obra', 5000.0]],
    [$totalActualizado($c), fs_inserts_ajustes($c)]);

$c = $armar('130000.00', true);
fs_modelo($c)->updateFacturaSimple(7, ['total' => 1, 'client_name' => 'Otro nombre']);
wa_chk('U4b: con cargos guardados el total del cuerpo se ignora', $totalActualizado($c) === 130000.0 && $sinEscrituras($c), $totalActualizado($c));

$c = $armar('118000.00', false);
fs_modelo($c)->updateFacturaSimple(7, ['items' => [['description' => 'Tubo', 'quantity' => 1, 'amount' => 90000, 'unidad_medida' => '43']]]);
wa_chk('U5: lineas nuevas en una factura sin cargos: el total es la suma nueva y no se escribe nada en factura_ajustes',
    $totalActualizado($c) === 90000.0 && $sinEscrituras($c), [$totalActualizado($c), $c->llamadas]);

$c = $armar('118000.00', false);
$r = fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar(['abono' => 200000])]);
wa_chk('U7: un abono de mas se rechaza antes de abrir la transaccion',
    ($r[0] ?? null) === 'error' && str_contains((string) ($r[1] ?? ''), 'El abono (RD$ 200,000.00)') && $c->contar('begin') === 0, $r);

// Lineas nuevas sin la llave que dejan el abono guardado por encima de lo adeudado: se rechaza y no se escribe nada.
$nadaEscrito = static fn(FsConexionFalsa $c): bool => $c->ejecutadas('UPDATE facturas SET') === [] && $sinEscrituras($c) && $c->contar('begin') === 0;
$c = $armar('90000.00', true);
$c->filas['FROM factura_ajustes'] = [['concepto' => 'abono', 'monto' => '100000.00'], ['concepto' => 'retencion_isr', 'monto' => '5900.00']];
$r = fs_modelo($c)->updateFacturaSimple(7, ['items' => [['description' => 'Tubo', 'quantity' => 1, 'amount' => 90000, 'unidad_medida' => '43']]]);
wa_chk('U8: lineas nuevas sin la llave que dejan el abono guardado sobre lo adeudado: se rechaza antes de la transaccion y no se escribe nada',
    ($r[0] ?? null) === 'error'
    && str_contains((string) ($r[1] ?? ''), 'El abono (RD$ 100,000.00) no puede ser mayor que lo adeudado (RD$ 85,500.00)')
    && $nadaEscrito($c), $r);

// Un corte al leer lo guardado no se disfraza de "sin cargos" ni de "sin lineas": error llano y nada escrito.
$noGuardo = ['error', 'No se pudieron guardar los cambios de la factura. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
$c = $armar('130000.00', true);
$c->errores['FROM factura_ajustes'] = $corte();
[$r] = wa_con_log(static fn() => fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar([])]));
wa_chk('U9: la llave en ceros con un corte al leer los cargos guardados: error llano y nada escrito (un corte no borra cargos)',
    $r === $noGuardo && $nadaEscrito($c), [$r, $c->llamadas]);
$c = $armar('130000.00', true);
$c->errores['FROM factura_ajustes'] = $corte();
[$r] = wa_con_log(static fn() => fs_modelo($c)->updateFacturaSimple(7, ['items' => [['description' => 'Tubo', 'quantity' => 1, 'amount' => 100000, 'unidad_medida' => '43']]]));
wa_chk('U9b: lineas nuevas sin la llave con un corte al leer los cargos guardados: error llano y nada escrito (no se guarda el Total sin cargos)',
    $r === $noGuardo && $nadaEscrito($c), [$r, $c->llamadas]);
$c = $armar('118000.00', false);
$c->errores['FROM factura_items WHERE factura_id'] = $corte();
[$r] = wa_con_log(static fn() => fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar(['mano_obra' => 5000])]));
wa_chk('U10: cargos nuevos sin lineas en el cuerpo y un corte al leer las guardadas: error llano (no se guarda un Total de solo cargos)',
    $r === $noGuardo && $nadaEscrito($c), [$r, $c->llamadas]);
$c = $armar('130000.00', true);
$c->errores['FROM factura_items WHERE factura_id'] = $corte();
[$r] = wa_con_log(static fn() => fs_modelo($c)->updateFacturaSimple(7, ['ajustes' => FacturaSimpleAjustes::normalizar([])]));
wa_chk('U10b: quitar los cargos sin lineas en el cuerpo y un corte al leer las guardadas: error llano y los cargos siguen',
    $r === $noGuardo && $nadaEscrito($c), [$r, $c->llamadas]);

fs_empresa('estandar');
$c = $armar('118000.00', false);
fs_modelo($c)->updateFacturaSimple(7, ['items' => [['description' => 'Tubo', 'quantity' => 1, 'amount' => 90000, 'unidad_medida' => '43']]]);
wa_chk('U6: una empresa sin la hoja de Ferreteria no toca ni lee factura_ajustes al editar',
    $totalActualizado($c) === 90000.0 && !$c->nombra('factura_ajustes'), [$totalActualizado($c), $c->llamadas]);
fs_empresa(null);
$c = $armar('118000.00', false);
fs_modelo($c)->updateFacturaSimple(7, ['client_name' => 'Otro nombre']);
wa_chk('U6b: sin empresa resuelta tampoco', !$c->nombra('factura_ajustes'));

// --- leer ---
fs_empresa('ferreteria');
$c = $armar('130000.00', true);
$f = fs_modelo($c)->getFacturaSimple(7);
wa_chk('G1: con la hoja, getFacturaSimple trae ajustes como objeto {concepto: monto}',
    is_object($f['ajustes'] ?? null) && json_encode($f['ajustes']) === '{"mano_obra":"12000.00","retencion_isr":"5900.00"}', $f['ajustes'] ?? null);
$c = $armar('118000.00', false);
$f = fs_modelo($c)->getFacturaSimple(7);
wa_chk('G1b: una factura sin cargos sale con ajustes {} (objeto vacio, no arreglo)', json_encode($f['ajustes'] ?? null) === '{}', $f['ajustes'] ?? null);
$c = $armar('118000.00', false);
$c->errores['FROM factura_ajustes'] = $errorTabla();
[$f, , $log] = wa_con_log(static fn() => fs_modelo($c)->getFacturaSimple(7));
wa_chk('G1c: si falta la tabla la factura se lee igual, con ajustes {}, y queda una linea en el log',
    is_array($f) && json_encode($f['ajustes'] ?? null) === '{}' && count($f['items'] ?? []) === 1 && str_contains($log, 'cargos y abonos'), [$f, $log]);
$c = $armar('130000.00', true);
$c->errores['FROM factura_ajustes'] = $corte();
$f = fs_modelo($c)->getFacturaSimple(7);
wa_chk('G1d: un corte al leer los cargos no se muestra como "sin cargos": getFacturaSimple devuelve null y no una factura con ajustes {}',
    $f === null, $f);
foreach (['un corte de la base' => $corte(), 'un interbloqueo' => new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock')] as $que => $e) {
    $c = $armar('130000.00', true);
    $c->errores['FROM factura_ajustes'] = $e;
    $propaga = false;
    try {
        fs_modelo($c)->getAjustesSimple(7);
    } catch (PDOException) {
        $propaga = true;
    }
    wa_chk("G1e: getAjustesSimple propaga el fallo que no es la tabla ausente ($que)", $propaga);
}
$conInfo = static function (string $mensaje, array $info): PDOException {
    $e = new PDOException($mensaje);
    $e->errorInfo = $info;
    return $e;
};
foreach (['el texto de MySQL' => $errorTabla(), 'SQLSTATE 42S02 en errorInfo' => $conInfo('otro texto', ['42S02', 1146, 'x']), 'error 1146 en errorInfo' => $conInfo('otro texto', ['HY000', 1146, 'x'])] as $como => $e) {
    $c = $armar('130000.00', true);
    $c->errores['FROM factura_ajustes'] = $e;
    [$filas, , $log] = wa_con_log(static fn() => fs_modelo($c)->getAjustesSimple(7));
    wa_chk("G1f: la tabla ausente ($como) se lee como sin cargos y deja una linea en el log", $filas === [] && str_contains($log, 'cargos y abonos'), [$filas, $log]);
}
fs_empresa('estandar');
$c = $armar('118000.00', false);
$f = fs_modelo($c)->getFacturaSimple(7);
wa_chk('G2: una empresa sin la hoja recibe la factura exactamente como antes: sin la llave ajustes y sin consultar la tabla',
    is_array($f) && !array_key_exists('ajustes', $f) && !$c->nombra('factura_ajustes'), $f);
fs_empresa(null);

// ---------------------------------------------------------------------------
// D) Controlador y bandera de GET /api/branding
// ---------------------------------------------------------------------------
echo "\n== D) Controlador y bandera de branding ==\n";
// El controlador corre al incluirlo (lee la peticion y contesta), asi que sus pasos se revisan en el texto,
// como hace test_write_ahead_puro.php con el modelo; la logica que decide vive en FacturaSimpleAjustes (seccion A).
$leerFuente = static fn(string $ruta): string => str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../' . $ruta));
$ctl = $leerFuente('src/Controllers/facturaSimpleController.php');
wa_chk("D1: el controlador requiere FacturaSimpleAjustes", str_contains($ctl, "require_once __DIR__ . '/../Utils/FacturaSimpleAjustes.php';"));
wa_chk('D2: fsRevisarAjustes se define una vez y se llama tres veces (vista previa, POST y PUT)',
    substr_count($ctl, 'function fsRevisarAjustes(') === 1 && substr_count($ctl, '= fsRevisarAjustes(') === 3,
    [substr_count($ctl, 'function fsRevisarAjustes('), substr_count($ctl, '= fsRevisarAjustes(')]);
wa_chk('D3: la vista previa y el PUT le pasan la factura guardada ($previa); el POST no tiene',
    substr_count($ctl, '= fsRevisarAjustes($body, $facturaModel, $previa);') === 2
    && substr_count($ctl, '= fsRevisarAjustes($body, $facturaModel);') === 1);
wa_chk('D4: una sola llamada a FacturaSimpleAjustes::revisar (dentro del ayudante), que responde 422 con su mensaje',
    substr_count($ctl, 'FacturaSimpleAjustes::revisar(') === 1 && str_contains($ctl, "fsRespond(false, \$revision['error'], 422);"));
$posiciones = [];
$desde = 0;
while (($p = strpos($ctl, '= fsRevisarAjustes(', $desde)) !== false) {
    $posiciones[] = $p;
    $desde = $p + 1;
}
wa_chk('D5: el POST y el PUT juzgan los cargos y abonos ANTES de guardar',
    count($posiciones) === 3
    && $posiciones[1] < strpos($ctl, '->createFacturaSimple(')
    && $posiciones[2] < strpos($ctl, '->updateFacturaSimple('), $posiciones);
wa_chk('D6: la vista previa pone los ajustes y el Total de la revision en la factura que dibuja',
    str_contains($ctl, "\$factura['ajustes'] = \$revision['ajustes'];") && str_contains($ctl, "\$revision['totales']['total']"));
wa_chk('D7: el cuerpo que llega al modelo lleva los ajustes normalizados (o sin la llave)',
    substr_count($ctl, 'FacturaSimpleAjustes::aplicarAlCuerpo(') === 1);

$normalizados = FacturaSimpleAjustes::normalizar(['mano_obra' => '5', 'retencion_isr' => true]);
$conAjustes = FacturaSimpleAjustes::aplicarAlCuerpo(['ajustes' => ['mano_obra' => '5', 'retencion_isr' => true], 'x' => 1],
    ['ok' => true, 'ajustes' => $normalizados, 'totales' => null]);
wa_chk('aplicarAlCuerpo: con la llave y la hoja, deja el conjunto normalizado (numeros y casilla booleana)',
    $conAjustes === ['ajustes' => $normalizados, 'x' => 1], $conAjustes);
$sinHoja = FacturaSimpleAjustes::aplicarAlCuerpo(['ajustes' => ['mano_obra' => 0], 'x' => 1], ['ok' => true, 'ajustes' => null, 'totales' => null]);
wa_chk('aplicarAlCuerpo: con la llave en una empresa sin la hoja, la quita', $sinHoja === ['x' => 1], $sinHoja);
$sinLlave = FacturaSimpleAjustes::aplicarAlCuerpo(['x' => 1], ['ok' => true, 'ajustes' => $normalizados, 'totales' => null]);
wa_chk('aplicarAlCuerpo: sin la llave no agrega nada (el modelo conserva lo guardado)', $sinLlave === ['x' => 1], $sinLlave);

$br = $leerFuente('src/Controllers/brandingController.php');
wa_chk("D8: branding requiere FacturaSimpleAjustes y devuelve factura_simple_ajustes",
    str_contains($br, "require_once __DIR__ . '/../Utils/FacturaSimpleAjustes.php';") && str_contains($br, "'factura_simple_ajustes' =>"));
wa_chk("D9: la bandera sale de la hoja de cotizacion de la empresa y solo para las de tipo app",
    str_contains($br, "FacturaSimpleAjustes::habilitadoParaFormato(\$tenant['cotizacion_formato'] ?? null)")
    && preg_match("/'factura_simple_ajustes' => \(\\\$tenant\['tipo'\] \?\? 'app'\) === 'app'\s+&& FacturaSimpleAjustes::habilitadoParaFormato/", $br) === 1);

// ---------------------------------------------------------------------------
// E) Papel y tirilla: las filas de totales
// ---------------------------------------------------------------------------
echo "\n== E) Papel y tirilla ==\n";
require_once __DIR__ . '/../src/Utils/Pdf/RepresentacionImpresa.php';
require_once __DIR__ . '/../src/Utils/Pdf/libs.php';
require_once __DIR__ . '/../src/Utils/Pdf/EcfDocumento.php';
require_once __DIR__ . '/../src/Utils/Pdf/FacturaTemplateFactory.php';
require_once __DIR__ . '/../src/Utils/Pdf/ReciboPos.php';

// Una hoja de FPDF que anota cada celda (ancho de la celda y lo que mide su texto con la letra de ese momento).
if (!class_exists('FsPdfRegistro', false)) {
    class FsPdfRegistro extends FPDF
    {
        /** @var array<int,array{w:float,txt:string,ancho:float}> */
        public array $celdas = [];

        public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
        {
            $this->celdas[] = ['w' => (float) $w, 'txt' => (string) $txt, 'ancho' => (float) $this->GetStringWidth((string) $txt)];
            parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link);
        }

        public function margenCelda(): float
        {
            return (float) $this->cMargin;
        }
    }
}

$e_caso = null;
foreach ($fixture['casos'] as $c) {
    if ($c['id'] === 'completo') {
        $e_caso = $c;
    }
}
$e_aj = $e_caso['ajustes'];   // cargos 500, manejo 250, mano de obra 12000, abono 20000, retencion marcada
$e_ocho = [
    ['Subtotal', 118000.0, false], ['Cargos bancarios', 500.0, false], ['Manejo bancario', 250.0, false],
    ['Mano de obra', 12000.0, false], ['Total', 130750.0, true], ['Retención 5%', -5900.0, false],
    ['Abono', -20000.0, false], ['Restante', 104850.0, true],
];
$e_norm = static fn(array $filas): array => array_map(static fn(array $f): array => [$f[0], (float) $f[1], (bool) $f[2]], $filas);
$e_factura = static fn(array $extra = []): array => array_merge([
    'no_factura' => 'T-1', 'tipo_ecf' => null, 'date' => '2026-12-18', 'tipo_pago' => 1, 'client_name' => 'Cliente',
    'items' => [['description' => 'Tubo', 'amount' => 118000, 'quantity' => 1, 'subtotal' => 118000, 'descuento_monto' => 0, 'unidad_medida' => '43']],
    'total' => 118000,
], $extra);

// --- filasPapel
$e_filas = FacturaSimpleAjustes::filasPapel(118000.0, $e_aj);
wa_chk('E1: filasPapel del caso completo = las ocho filas, con retencion y abono en negativo y Total y Restante en negrita',
    $e_filas === $e_ocho, $e_filas);
$e_mo = FacturaSimpleAjustes::filasPapel(118000.0, ['mano_obra' => 12000]);
wa_chk('E1: solo mano de obra = Subtotal, Mano de obra y Total (sin Restante)',
    $e_mo === [['Subtotal', 118000.0, false], ['Mano de obra', 12000.0, false], ['Total', 130000.0, true]], $e_mo);
$e_get = (object) ['cargos_bancarios' => '500.00', 'manejo_bancario' => '250.00', 'mano_obra' => '12000.00', 'abono' => '20000.00', 'retencion_isr' => '5900.00'];
wa_chk('E1: el objeto del GET (montos en texto, la retencion como monto) da las mismas ocho filas',
    FacturaSimpleAjustes::filasPapel(118000.0, $e_get) === $e_ocho);
$e_solo_abono = FacturaSimpleAjustes::filasPapel(1000.0, ['abono' => 400]);
wa_chk('E1: solo un abono = Subtotal, Total, Abono y Restante',
    $e_solo_abono === [['Subtotal', 1000.0, false], ['Total', 1000.0, true], ['Abono', -400.0, false], ['Restante', 600.0, true]], $e_solo_abono);

// --- EcfDocumento::filasTotales
$e_hoy = [['Subtotal', 118000.0, false], ['Total', 118000.0, true]];
foreach ([
    'sin la llave' => [],
    'null' => ['ajustes' => null],
    '[]' => ['ajustes' => []],
    '(object) []' => ['ajustes' => (object) []],
    'todo en ceros' => ['ajustes' => ['cargos_bancarios' => 0, 'manejo_bancario' => 0, 'mano_obra' => 0, 'abono' => 0, 'retencion_isr' => false]],
    'un objeto con ceros en texto' => ['ajustes' => (object) ['mano_obra' => '0.00', 'retencion_isr' => '0.00']],
] as $e_nombre => $e_extra) {
    $e_doc = new EcfDocumento($e_factura($e_extra), [], true);
    wa_chk("E2: factura simple con ajustes {$e_nombre}: las dos filas de siempre", $e_norm($e_doc->filasTotales()) === $e_hoy, $e_doc->filasTotales());
}
$e_doc = new EcfDocumento($e_factura(['ajustes' => $e_aj, 'total' => 130750]), [], true);
wa_chk('E2: factura simple con el caso completo: las ocho filas', $e_norm($e_doc->filasTotales()) === $e_ocho, $e_doc->filasTotales());
$e_doc = new EcfDocumento($e_factura(['ajustes' => $e_get, 'total' => 130750]), [], true);
wa_chk('E2: lo mismo con el objeto que devuelve el GET', $e_norm($e_doc->filasTotales()) === $e_ocho);
$e_ecf = (new EcfDocumento($e_factura(['ajustes' => $e_aj]), [], false))->filasTotales();
wa_chk('E2: un comprobante electronico no usa las filas de la factura simple (sus etiquetas son las de la DGII)',
    ($e_ecf[0][0] ?? null) === 'Subtotal Gravado' && end($e_ecf)[0] === 'Total', $e_ecf);

// --- cada plantilla dibuja las ocho filas y cada etiqueta cabe en su celda
$e_doc_simple = new EcfDocumento($e_factura(['ajustes' => $e_aj, 'total' => 130750]), [], true);
$e_plantillas = [
    'Clasico (sin documento)'                   => ['clasico', false],
    'Clasico con la disposicion de la norma'    => ['clasico', true],
    'Tenant1 (norma)'                           => ['custom:tenant1', true],
    'Compacto'                                  => ['compacto', false],
    'Moderno'                                   => ['moderno', false],
    'Ferreventura (Ventura)'                    => ['custom:ferreventura', false],
    'Tenant9'                                   => ['custom:tenant9', false],
];
$e_gz = static function (string $bytes): array {
    $n = (int) preg_match_all('#/Type /Page\b#', $bytes);
    preg_match_all('/stream\n(.*?)\nendstream/s', $bytes, $m);
    $out = [];
    foreach (array_slice($m[1], 0, $n) as $s) {
        $plano = function_exists('gzuncompress') ? @gzuncompress($s) : false;
        $out[] = $plano === false ? $s : $plano;
    }
    return $out;
};
$e_esc = static fn(string $s): string => strtr(mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8'), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
$e_tiene = static fn(string $pagina, string $s): bool => str_contains($pagina, $e_esc($s));
foreach ($e_plantillas as $e_nombre => [$e_clave, $e_con_doc]) {
    $e_tpl = FacturaTemplateFactory::create($e_clave, null);
    if ($e_con_doc) {
        $e_tpl->setDocumento($e_doc_simple);
    }
    $e_pdf = new FsPdfRegistro('P', 'mm', 'Letter');
    $e_pdf->AddPage();
    $e_pdf->SetAutoPageBreak(false);
    $e_pdf->SetMargins(10, 0, 10);
    $e_error = null;
    try {
        $e_tpl->drawTotals($e_pdf, $e_ocho);
    } catch (Throwable $ex) {
        $e_error = get_class($ex) . ': ' . $ex->getMessage();
    }
    wa_chk("E3: {$e_nombre} dibuja las ocho filas sin excepcion (16 celdas: etiqueta y valor)",
        $e_error === null && count($e_pdf->celdas) === 16, $e_error ?? count($e_pdf->celdas));
    $e_mal = [];
    foreach ($e_ocho as $i => [$e_etiq, $e_valor]) {
        $e_et = $e_pdf->celdas[2 * $i] ?? null;
        $e_va = $e_pdf->celdas[2 * $i + 1] ?? null;
        if ($e_et === null || $e_va === null) {
            $e_mal[] = "fila {$i}: faltan celdas";
            continue;
        }
        $e_txt = mb_convert_encoding($e_et['txt'], 'UTF-8', 'ISO-8859-1');
        if ($e_txt !== $e_etiq && $e_txt !== $e_etiq . ':') {
            $e_mal[] = "fila {$i}: etiqueta '{$e_txt}'";
        }
        if ($e_et['ancho'] > $e_et['w'] - 2 * $e_pdf->margenCelda() + 1e-9) {
            $e_mal[] = sprintf("fila %d: '%s' mide %.2f mm y la celda deja %.2f", $i, $e_txt, $e_et['ancho'], $e_et['w'] - 2 * $e_pdf->margenCelda());
        }
        if ($e_va['txt'] !== number_format($e_valor, 2)) {
            $e_mal[] = "fila {$i}: valor '{$e_va['txt']}'";
        }
        if ($e_va['ancho'] > $e_va['w'] - 2 * $e_pdf->margenCelda() + 1e-9) {
            $e_mal[] = sprintf("fila %d: el valor '%s' mide %.2f mm y la celda deja %.2f", $i, $e_va['txt'], $e_va['ancho'], $e_va['w'] - 2 * $e_pdf->margenCelda());
        }
    }
    wa_chk("E3: {$e_nombre}: cada etiqueta y cada valor caben en su celda y dicen lo que toca", $e_mal === [], $e_mal);
    $e_hojas = $e_gz($e_pdf->Output('S'));
    $e_flujo = implode("\n", $e_hojas);
    $e_faltan = [];
    foreach (array_merge(array_column($e_ocho, 0), ['130,750.00', '-5,900.00', '-20,000.00', '104,850.00']) as $e_buscado) {
        if (!$e_tiene($e_flujo, $e_buscado)) {
            $e_faltan[] = $e_buscado;
        }
    }
    wa_chk("E4: {$e_nombre}: el flujo de la hoja trae cada etiqueta y los montos", $e_faltan === [], $e_faltan);
}

// --- la tirilla: la columna de etiquetas de ReciboPos deja sitio a cada etiqueta en los tres rollos y las tres familias
$e_rc = new ReflectionClass('ReciboPos');
$e_medidas = $e_rc->getConstant('MEDIDAS');
$e_ref = (float) $e_rc->getConstant('REFERENCIA_UTIL');
$e_col = (float) $e_rc->getConstant('TOTALES_ETIQUETA');
$e_cortas = [];
foreach ($e_medidas as $e_ancho => [$e_pagina, $e_margen]) {
    $e_celda = $e_col * ($e_pagina - 2 * $e_margen) / $e_ref;
    foreach (['Arial', 'Times', 'Courier'] as $e_fam) {
        $e_fp = new FPDF('P', 'mm', [$e_pagina, 200]);
        foreach ($e_ocho as [$e_etiq, , $e_total]) {
            $e_fp->SetFont($e_fam, $e_total ? 'B' : '', $e_total ? 9 : 7);
            $e_w = $e_fp->GetStringWidth(mb_convert_encoding($e_etiq . ':', 'ISO-8859-1', 'UTF-8'));
            if ($e_w > $e_celda - 2) {
                $e_cortas[] = sprintf('%s en %s mide %.2f mm y la celda del rollo de %d mm deja %.2f', $e_etiq, $e_fam, $e_w, $e_ancho, $e_celda - 2);
            }
        }
    }
}
wa_chk('E4: en la tirilla cada etiqueta cabe en su columna (rollos de 80, 76 y 72 mm; Arial, Times y Courier)', $e_cortas === [], $e_cortas);

// --- el PDF de la carta y los datos de la tirilla, de punta a punta
$e_log_previo = ini_get('error_log');
$e_log = tempnam(sys_get_temp_dir(), 'fsaj');
ini_set('error_log', $e_log);
$e_con = $e_factura(['ajustes' => $e_aj, 'total' => 130750]);
$e_carta = RepresentacionImpresa::generar($e_con, [], true, null);
$e_tirilla = RepresentacionImpresa::generar($e_con, [], true, 80);
$e_datos = RepresentacionImpresa::datosRecibo($e_con, [], true, 80, 'x');
$e_datos_sin = RepresentacionImpresa::datosRecibo($e_factura(), [], true, 80, 'x');
ini_set('error_log', (string) $e_log_previo);
@unlink($e_log);
$e_carta_flujo = implode("\n", $e_gz($e_carta));
wa_chk('E5: la carta imprime Restante, Retención 5% y los montos',
    $e_tiene($e_carta_flujo, 'Restante') && $e_tiene($e_carta_flujo, 'Retención 5%') && $e_tiene($e_carta_flujo, '104,850.00')
    && $e_tiene($e_carta_flujo, '130,750.00') && $e_tiene($e_carta_flujo, '-5,900.00') && $e_tiene($e_carta_flujo, '-20,000.00'));
$e_tirilla_flujo = implode("\n", $e_gz($e_tirilla));
wa_chk('E5: la tirilla en PDF imprime las filas con sus dos puntos y el Total y el Restante con la moneda',
    $e_tiene($e_tirilla_flujo, 'Restante:') && $e_tiene($e_tirilla_flujo, 'Retención 5%:') && $e_tiene($e_tirilla_flujo, 'RD$104,850.00')
    && $e_tiene($e_tirilla_flujo, 'RD$130,750.00'));
$e_tot = $e_datos['totales'] ?? [];
wa_chk('E5: datosRecibo trae las ocho filas, las ultimas cuatro con el formato de la tirilla',
    count($e_tot) === 8 && array_slice($e_tot, -4) === [
        ['etiqueta' => 'Total', 'valor' => 'RD$130,750.00', 'total' => true],
        ['etiqueta' => 'Retención 5%', 'valor' => '-5,900.00', 'total' => false],
        ['etiqueta' => 'Abono', 'valor' => '-20,000.00', 'total' => false],
        ['etiqueta' => 'Restante', 'valor' => 'RD$104,850.00', 'total' => true],
    ], $e_tot);
wa_chk('E5: datosRecibo sin ajustes sigue con Subtotal y Total solamente',
    ($e_datos_sin['totales'] ?? null) === [
        ['etiqueta' => 'Subtotal', 'valor' => '118,000.00', 'total' => false],
        ['etiqueta' => 'Total', 'valor' => 'RD$118,000.00', 'total' => true],
    ], $e_datos_sin['totales'] ?? null);

// --- una tabla larga: el cuadro de ocho filas sube mas que el de dos y pasa a otra hoja sin tapar lineas
$e_lineas = static function (int $n): array {
    $items = [];
    for ($i = 1; $i <= $n; $i++) {
        $items[] = ['description' => sprintf('Linea %02d de prueba', $i), 'amount' => 1000, 'quantity' => 1, 'subtotal' => 1000,
            'descuento_monto' => 0, 'unidad_medida' => '43'];
    }
    return $items;
};
$e_hojas_de = static fn(string $bytes): int => (int) preg_match_all('#/Type /Page\b#', $bytes);
ini_set('error_log', $e_log = tempnam(sys_get_temp_dir(), 'fsaj'));
$e_corta_sin = RepresentacionImpresa::generar($e_factura(['items' => $e_lineas(10), 'total' => 10000]), [], true, null);
$e_corta_con = RepresentacionImpresa::generar($e_factura(['items' => $e_lineas(10), 'total' => 10000, 'ajustes' => $e_aj]), [], true, null);
$e_larga_sin = RepresentacionImpresa::generar($e_factura(['items' => $e_lineas(21), 'total' => 21000]), [], true, null);
$e_larga_con = RepresentacionImpresa::generar($e_factura(['items' => $e_lineas(21), 'total' => 33750, 'ajustes' => $e_aj]), [], true, null);
ini_set('error_log', (string) $e_log_previo);
@unlink($e_log);
wa_chk('E6: con pocas lineas el cuadro de ocho filas cabe en la misma hoja',
    $e_hojas_de($e_corta_sin) === 1 && $e_hojas_de($e_corta_con) === 1, [$e_hojas_de($e_corta_sin), $e_hojas_de($e_corta_con)]);
wa_chk('E6: con 21 lineas, sin ajustes caben en una hoja y con los ocho renglones del cuadro pasa a una hoja nueva',
    $e_hojas_de($e_larga_sin) === 1 && $e_hojas_de($e_larga_con) === 2, [$e_hojas_de($e_larga_sin), $e_hojas_de($e_larga_con)]);
$e_hojas = $e_gz($e_larga_con);
$e_repetidas = [];
for ($i = 1; $i <= 21; $i++) {
    $nombre = sprintf('Linea %02d de prueba', $i);
    $veces = array_sum(array_map(static fn(string $h): int => substr_count($h, $nombre), $e_hojas));
    if ($veces !== 1) {
        $e_repetidas[$nombre] = $veces;
    }
}
wa_chk('E6: ninguna linea se repite ni se pierde al pasar el cuadro a la hoja nueva', $e_repetidas === [], $e_repetidas);
wa_chk('E6: la hoja nueva lleva el cuadro de totales y ninguna linea de la tabla',
    isset($e_hojas[1]) && $e_tiene($e_hojas[1], 'Restante') && $e_tiene($e_hojas[1], '12,700.00') && !str_contains($e_hojas[1], 'Linea 01'),
    isset($e_hojas[1]) ? substr($e_hojas[1], 0, 200) : 'sin segunda hoja');

wa_fin();
