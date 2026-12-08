<?php
/**
 * lib_reporte_ventas_sqlite.php — La base de ventas de mentira (SQLite en memoria) de las pruebas del reporte de
 * ventas ampliado (docs/specs/reporte-ventas-ampliado.md): tools/test_reporte_ventas_modelo.php y
 * tools/test_reporte_ventas_salida.php.
 *
 * reporteVentasSqlite() devuelve una conexion NUEVA cada vez, ya con las tablas y los datos de abajo: una prueba
 * puede escribir sin estorbar a otra. Hace falta pdo_sqlite (php -d extension=pdo_sqlite ...): quien la incluya
 * revisa extension_loaded('pdo_sqlite') antes de llamarla y salta si falta. Incluir el archivo solo define la
 * funcion y las dos constantes: no abre ninguna conexion.
 *
 * Que trae (el rango de las pruebas es RV_DESDE..RV_HASTA):
 *   usuarios 1 Admin Uno (el administrador que habilito el POS), 2 Ana Pérez, 3 Luis Gómez; clientes 1 y 2;
 *   categorias 1 Alimentos y 2 Ferretería; productos 1 a 4 (el 4, un servicio, sin categoria); cajas 1 y 2 con los
 *   turnos 10 (caja 1) y 11 (caja 2); empleados del POS 1 Carla Cajera (sin usuario) y 2 Ana P. (ligada al usuario
 *   2). No hay empleado 9 a proposito: el documento 11 lo cita (una fila de empleado que falta).
 *   facturas 1 a 12: lo que SI cuenta como venta (E31, E32, E33, E34 con y sin producto, una factura simple sin
 *   hora, ventas del POS con empleado y turno, una en vuelo del POS, un documento sin lineas, un total 0.40 por
 *   encima de sus lineas). 13 a 18: lo que NO cuenta (E41, rechazada, en vuelo de la app, otro ambiente, un
 *   segundo antes del rango y el primer segundo despues), cada una con UNA linea de 7777.00: cualquier fuga se ve.
 *   Totales de las facturas 1 a 12: cantidad 12, base 12450.00, itbis 693.00, total 13143.40, devoluciones 413.00
 *   y descuentos 150.00.
 *
 * Diferencias con el esquema real (db/tenant_schema.sql): sin indices ni llaves foraneas, y los tipos son los de
 * SQLite (DECIMAL pasa a NUMERIC, DATETIME a TEXT).
 */

const RV_DESDE = '2026-11-30';
const RV_HASTA = '2026-12-07';

/**
 * Una conexion nueva con los datos de arriba. $clase puede ser una subclase de PDO (las pruebas de la transaccion y de
 * las lecturas por mes usan una que anota lo que se le pide); sin ella es un PDO normal.
 */
function reporteVentasSqlite(string $clase = PDO::class): PDO
{
    $pdo = new $clase('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, last_name TEXT)');
    $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, company_name TEXT, rnc TEXT)');
    $pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, nombre TEXT)');
    $pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT, nombre TEXT, category_id INTEGER NULL)');
    $pdo->exec('CREATE TABLE pos_cajas (id INTEGER PRIMARY KEY, nombre TEXT)');
    $pdo->exec('CREATE TABLE pos_turnos (id INTEGER PRIMARY KEY, caja_id INTEGER)');
    $pdo->exec('CREATE TABLE pos_empleados (id INTEGER PRIMARY KEY, nombre TEXT, user_id INTEGER NULL)');
    $pdo->exec('CREATE TABLE facturas (
        id INTEGER PRIMARY KEY, no_factura TEXT, date TEXT, tipo_ecf TEXT NULL, e_ncf TEXT NULL, NCF TEXT NULL,
        client_id INTEGER NULL, client_name TEXT NULL, total NUMERIC, tipo_pago INTEGER, user_id INTEGER NULL,
        pos_empleado_id INTEGER NULL, turno_id INTEGER NULL, pos_idempotency_key TEXT NULL,
        estado_dgii TEXT NOT NULL, ambiente_dgii TEXT NULL
    )');
    $pdo->exec('CREATE TABLE factura_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT, factura_id INTEGER, product_id INTEGER NULL, description TEXT,
        quantity NUMERIC, subtotal NUMERIC, descuento_monto NUMERIC DEFAULT 0, itbis_amount NUMERIC DEFAULT 0
    )');

    $users      = [[1, 'Admin', 'Uno'], [2, 'Ana', 'Pérez'], [3, 'Luis', 'Gómez']];
    $clients    = [[1, 'Ferretería Alfa SRL', '101000001'], [2, 'Beta Comercial', '131000002']];
    $categories = [[1, 'Alimentos'], [2, 'Ferretería']];
    $products   = [[1, 'A-1', 'Arroz selecto', 1], [2, 'A-2', 'Aceite 1 L', 1], [3, 'H-1', 'Martillo', 2], [4, 'S-1', 'Servicio técnico', null]];
    $cajas      = [[1, 'Caja 1'], [2, 'Caja 2']];
    $turnos     = [[10, 1], [11, 2]];
    $empleados  = [[1, 'Carla Cajera', null], [2, 'Ana P.', 2]]; // no hay empleado 9 a proposito
    foreach ([
        'users (id, name, last_name)'            => $users,
        'clients (id, company_name, rnc)'        => $clients,
        'categories (id, nombre)'                => $categories,
        'products (id, sku, nombre, category_id)' => $products,
        'pos_cajas (id, nombre)'                 => $cajas,
        'pos_turnos (id, caja_id)'               => $turnos,
        'pos_empleados (id, nombre, user_id)'    => $empleados,
    ] as $tabla => $filas) {
        $marcas = implode(', ', array_fill(0, substr_count($tabla, ',') + 1, '?'));
        $st = $pdo->prepare("INSERT INTO {$tabla} VALUES ({$marcas})");
        foreach ($filas as $fila) {
            $st->execute($fila);
        }
    }

    // facturas: id, fecha, tipo_ecf, estado_dgii, ambiente_dgii, client_id, client_name, tipo_pago, user_id,
    //           pos_empleado_id, turno_id, pos_idempotency_key, total
    // no_factura = F-0001...; e_ncf = E + tipo + 10 digitos del id (NULL en las simples); NCF = NULL
    $facturas = [
        [1,  '2026-11-30 23:59:59', '31', 'ACEPTADO',        'ecf',     1,    null,              1, 3,    null, null, null,     1590.00], // app, ultimo segundo del mes
        [2,  '2026-12-01 00:00:00', null, 'PENDIENTE',       null,      2,    null,              2, 2,    null, null, null,      200.00], // simple, fecha sin hora
        [3,  '2026-12-01 00:00:01', '32', 'ACEPTADO',        'ecf',     null, 'Juan Consumidor', 1, 3,    null, null, null,      472.00], // consumidor con nombre libre, linea libre
        [4,  '2026-12-02 10:15:00', '31', 'ACEPTADO',        'ecf',     1,    null,              2, 3,    null, null, null,     1580.40], // total 0.40 sobre sus lineas, 50.00 de descuento
        [5,  '2026-12-02 11:30:00', '33', 'ACEPTADO',        'ecf',     1,    null,              1, 3,    null, null, null,      118.00], // nota de debito, linea libre
        [6,  '2026-12-03 09:00:00', '34', 'ACEPTADO',        'ecf',     1,    null,              1, 3,    null, null, null,      236.00], // nota de credito, linea libre
        [7,  '2026-12-03 15:45:00', '34', 'ACEPTADO',        'ecf',     2,    null,              1, 3,    null, null, null,      177.00], // nota de credito con producto y 20.00 de descuento
        [8,  '2026-12-04 08:05:00', '31', 'ACEPTADO',        'ecf',     2,    null,              1, 3,    null, null, null,     1770.00], // incluye un producto sin categoria
        [9,  '2026-12-05 12:10:00', '32', 'ACEPTADO',        'ecf',     null, null,              1, 1,    1,    10,   'pos-9',  2000.00], // POS: Carla (sin usuario), Caja 1, user_id = el administrador, 100.00 de descuento
        [10, '2026-12-05 12:40:00', '32', 'ACEPTADO',        'ecf',     null, null,              1, 1,    2,    11,   'pos-10',  708.00], // POS: Ana (ligada al usuario 2), Caja 2
        [11, '2026-12-07 14:00:00', '32', 'ENVIO_INCIERTO',  'ecf',     null, null,              1, 1,    9,    10,   'pos-11',  118.00], // POS en vuelo (cuenta), la fila del empleado falta
        [12, '2026-12-07 23:59:59', '31', 'ACEPTADO',        'ecf',     1,    null,              1, null, null, null, null,     5000.00], // sin lineas, sin usuario, ultimo segundo de hasta
        // No cuentan, cada una con una linea de 7777.00:
        [13, '2026-12-03 10:00:00', '41', 'ACEPTADO',        'ecf',     1,    null,              1, 3,    null, null, null,     7777.00], // E41: no es venta
        [14, '2026-12-03 11:00:00', '31', 'RECHAZADO',       'ecf',     1,    null,              1, 3,    null, null, null,     7777.00],
        [15, '2026-12-03 12:00:00', '31', 'PENDIENTE_ENVIO', 'ecf',     1,    null,              1, 3,    null, null, null,     7777.00], // en vuelo de la app
        [16, '2026-12-03 13:00:00', '31', 'ACEPTADO',        'certecf', 1,    null,              1, 3,    null, null, null,     7777.00], // otro ambiente
        [17, '2026-11-29 23:59:59', '31', 'ACEPTADO',        'ecf',     1,    null,              1, 3,    null, null, null,     7777.00], // un segundo antes del rango
        [18, '2026-12-08 00:00:00', '31', 'ACEPTADO',        'ecf',     1,    null,              1, 3,    null, null, null,     7777.00], // el primer segundo despues del rango
    ];
    $insFactura = $pdo->prepare(
        'INSERT INTO facturas (id, no_factura, date, tipo_ecf, e_ncf, NCF, client_id, client_name, total, tipo_pago,
                               user_id, pos_empleado_id, turno_id, pos_idempotency_key, estado_dgii, ambiente_dgii)
         VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($facturas as [$id, $fecha, $tipo, $estado, $ambiente, $cliente, $nombre, $pago, $usuario, $empleado, $turno, $clave, $total]) {
        $insFactura->execute([
            $id, sprintf('F-%04d', $id), $fecha, $tipo, $tipo === null ? null : sprintf('E%s%010d', $tipo, $id),
            $cliente, $nombre, $total, $pago, $usuario, $empleado, $turno, $clave, $estado, $ambiente,
        ]);
    }

    // factura_items: factura_id, product_id, description, quantity, subtotal, descuento_monto, itbis_amount
    $items = [
        [1, 1, 'Arroz', 10, 1000.00, 0, 0],            [1, 2, 'Aceite', 5, 500.00, 0, 90.00],
        [2, 2, 'Aceite', 2, 200.00, 0, 0],
        [3, 3, 'Martillo', 1, 300.00, 0, 54.00],       [3, null, 'Flete', 1, 100.00, 0, 18.00],
        [4, 2, 'Aceite', 10, 1000.00, 50.00, 180.00],  [4, 1, 'Arroz', 4, 400.00, 0, 0],
        [5, null, 'Cargo por mora', 1, 100.00, 0, 18.00],
        [6, null, 'Devolución parcial', 2, 200.00, 0, 36.00],
        [7, 3, 'Martillo', 1, 150.00, 20.00, 27.00],
        [8, 3, 'Martillo', 3, 900.00, 0, 162.00],      [8, 4, 'Servicio', 1, 600.00, 0, 108.00],
        [9, 1, 'Arroz', 20, 2000.00, 100.00, 0],
        [10, 2, 'Aceite', 6, 600.00, 0, 108.00],
        [11, 2, 'Aceite', 1, 100.00, 0, 18.00],
    ];
    foreach ([13, 14, 15, 16, 17, 18] as $excluida) {
        $items[] = [$excluida, 1, 'Arroz', 1, 7777.00, 0, 0];
    }
    $insItem = $pdo->prepare(
        'INSERT INTO factura_items (factura_id, product_id, description, quantity, subtotal, descuento_monto, itbis_amount)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($items as $item) {
        $insItem->execute($item);
    }

    return $pdo;
}
