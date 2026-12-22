<?php
/**
 * cuentas_test_lib.php — ayudas de tools/test_cuentas.php: una base en SQLite traducida del DDL REAL de
 * db/tenant_schema.sql (asi una restriccion que se pierda del snapshot la ve la suite) y filas sembradas
 * como las deja la app (facturas e-CF y simples, compras y e-CF recibidos).
 *
 * Incluirlo solo define funciones: no corre nada ni abre conexiones.
 */

require_once __DIR__ . '/cobros_test_lib.php';

/**
 * DDL de SQLite de unas tablas del snapshot de tenant. Sobre cobros_ddl_sqlite: SQLite no tiene ON UPDATE
 * CURRENT_TIMESTAMP, y los indices llevan la tabla delante porque en SQLite su nombre es unico en toda la base.
 *
 * @return list<string>
 */
function cuentas_ddl(string $snapshot, array $tablas): array
{
    $out = [];
    foreach (cobros_ddl_sqlite($snapshot, $tablas) as $ddl) {
        $ddl = str_ireplace(' ON UPDATE CURRENT_TIMESTAMP', '', $ddl);
        $out[] = (string) preg_replace('/^CREATE (UNIQUE )?INDEX (\w+) ON (\w+)/', 'CREATE $1INDEX $3_$2 ON $3', $ddl);
    }
    return $out;
}

/** Base en memoria con las tablas que toca el modulo, FK encendidas y errores como excepciones. */
function cuentas_base(?PDO $pdo = null): PDO
{
    $pdo ??= new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $tablas = ['clients', 'proveedores', 'facturas', 'factura_ajustes', 'gastos', 'ecf_recibidos', 'cuentas_config', 'cuentas', 'cuenta_abonos'];
    foreach (cuentas_ddl(__DIR__ . '/../db/tenant_schema.sql', $tablas) as $ddl) {
        $pdo->exec($ddl);
    }
    return $pdo;
}

/**
 * Un e-CF minimo con lo que la app lee: MontoTotal, retenciones, TipoPago, FechaLimitePago (dd-mm-aaaa) y
 * NCFModificado. Cada extra que falte no sale en el XML.
 */
function cuentas_xml(float $total, array $extra = []): string
{
    $nodo = static fn(string $tag, ?string $valor): string => $valor === null ? '' : "<{$tag}>" . htmlspecialchars($valor, ENT_XML1) . "</{$tag}>";
    $plata = static fn(mixed $v): ?string => $v === null ? null : number_format((float) $v, 2, '.', '');
    $idDoc = $nodo('TipoeCF', '31') . $nodo('TipoPago', isset($extra['tipo_pago']) ? (string) $extra['tipo_pago'] : null)
        . $nodo('FechaLimitePago', $extra['fecha_limite'] ?? null);
    $totales = $nodo('MontoTotal', $plata($total)) . $nodo('TotalITBISRetenido', $plata($extra['itbis_retenido'] ?? null))
        . $nodo('TotalISRRetencion', $plata($extra['isr_retenido'] ?? null));
    $ref = isset($extra['ncf_modificado']) ? '<InformacionReferencia>' . $nodo('NCFModificado', $extra['ncf_modificado']) . '</InformacionReferencia>' : '';
    return '<?xml version="1.0" encoding="UTF-8"?><ECF><Encabezado><IdDoc>' . $idDoc . '</IdDoc><Totales>' . $totales . '</Totales></Encabezado>' . $ref . '</ECF>';
}

/** INSERT de una fila a partir de un arreglo columna => valor; devuelve su id. */
function cuentas_insertar(PDO $db, string $tabla, array $fila): int
{
    $columnas = implode(', ', array_keys($fila));
    $marcas = implode(', ', array_fill(0, count($fila), '?'));
    $db->prepare("INSERT INTO {$tabla} ({$columnas}) VALUES ({$marcas})")->execute(array_values($fila));
    return (int) $db->lastInsertId();
}

/** Una factura: por defecto un E31 aceptado, a credito, en ecf, del 2026-12-05 por 11,800.00. */
function cuentas_factura(PDO $db, array $cambios = []): int
{
    static $n = 0;
    $n++;
    $fila = [
        'no_factura' => "F-{$n}", 'date' => '2026-12-05 10:00:00', 'client_id' => null, 'client_name' => 'ACME SRL',
        'total' => '11800.00', 'tipo_pago' => 2, 'tipo_ecf' => '31', 'e_ncf' => sprintf('E31%010d', $n),
        'estado_dgii' => 'ACEPTADO', 'ambiente_dgii' => 'ecf', 'xml_firmado' => cuentas_xml(11800, ['tipo_pago' => 2]),
    ];
    return cuentas_insertar($db, 'facturas', array_merge($fila, $cambios));
}

/** Una compra registrada: por defecto un E31 de proveedor a credito, del 2026-12-05 por 2,360.00. */
function cuentas_gasto(PDO $db, array $cambios = []): int
{
    static $n = 0;
    $n++;
    $fila = [
        'categoria' => 'facturas_proveedores', 'tipo_gasto' => 'E31', 'ncf' => sprintf('E31%010d', 9000 + $n),
        'rnc_proveedor' => '101023456', 'nombre_proveedor' => 'Suplidora X', 'fecha' => '2026-12-05', 'total' => '2360.00',
        'es_auto_emision' => 0, 'ambiente' => 'ecf', 'estado_dgii' => 'REGISTRADO', 'tipo_pago' => 2,
    ];
    return cuentas_insertar($db, 'gastos', array_merge($fila, $cambios));
}

/** Un e-CF recibido: por defecto un E31 aceptado y a credito, del 2026-12-05 por 2,360.00, con el XML sin leer. */
function cuentas_recibido(PDO $db, array $cambios = []): int
{
    static $n = 0;
    $n++;
    $fila = [
        'track_id' => "track-{$n}", 'tipo_ecf' => '31', 'e_ncf' => sprintf('E31%010d', 8000 + $n), 'rnc_emisor' => '101023456',
        'razon_social_emisor' => 'Suplidora X', 'monto_total' => '2360.00', 'fecha_emision' => '2026-12-05',
        'estado' => 'ACEPTADO', 'ambiente' => 'ecf', 'xml_firmado' => cuentas_xml(2360, ['tipo_pago' => 2]),
    ];
    return cuentas_insertar($db, 'ecf_recibidos', array_merge($fila, $cambios));
}

/** @return list<array> filas de una tabla en orden de id */
function cuentas_filas(PDO $db, string $tabla = 'cuentas', string $where = '1'): array
{
    return $db->query("SELECT * FROM {$tabla} WHERE {$where} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
}
