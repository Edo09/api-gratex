<?php
/**
 * lib_productos_sqlite.php — La base de productos de mentira (SQLite en memoria) que comparten las pruebas del
 * listado de productos y de los lotes: tools/test_product_list_filters.php y las que ejercitan productModel.
 *
 * productosSqlite() devuelve una conexion NUEVA cada vez, ya con las tablas y los 48 productos de abajo: una prueba
 * puede escribir sin estorbar a otra. Hace falta pdo_sqlite (php -d extension=pdo_sqlite ...): quien la incluya
 * revisa extension_loaded('pdo_sqlite') antes de llamarla y salta si falta, como tools/test_emisor_edicion.php.
 * Incluir el archivo solo define la funcion: no abre ninguna conexion.
 *
 * Que trae. Los valores salen de formulas del id, para que una prueba pueda calcular lo que espera:
 *   products, 48 filas. El id recorre indicador_bien_servicio {1, 2} x stock {NULL, -3, 0, 2, 10, 50} x
 *   stock_minimo {NULL, 5} x activo {1, 0}, en ese orden de anidacion (el activo es lo que cambia mas rapido):
 *   id 1 = Bien sin stock ni minimo, activo; id 2 = igual pero inactivo; id 25 = el primer Servicio.
 *     precio        10 * (1 + id % 4)                  (con empates a proposito)
 *     precio_2      NULL si id % 3 = 0; 0 si id % 3 = 1; si no, 5 * id
 *     costo         0 si id % 5 = 0; si no, id
 *     sku           NULL si id % 4 = 0; '' si id % 4 = 1; si no, 'SKU' || id
 *     category_id   NULL si id es par; si no, 1 (id % 4 = 1) o 2 (id % 4 = 3)
 *     warehouse_id  1 + id % 2
 *     nombre        'Gaza ' || id si id % 6 = 0; si no, 'Producto ' || id
 *     imagen_path   NULL, salvo el id 4 ('public/uploads/productos/4.jpg')
 *   Las demas columnas quedan con el valor por omision del esquema real (precio_3 y precio_4 en NULL,
 *   indicador_facturacion 1, unidad_medida '43'). Ojo: activo, almacen y categoria siguen la paridad del id (impar =
 *   activo, almacen 2 y con categoria; par = inactivo, almacen 1 y sin categoria), asi que una combinacion como
 *   activo=1 con almacen 1 sale vacia.
 *   categories y warehouses: ids 1 y 2. inventory_movements: UN movimiento, del producto 3; con foreign_keys
 *   encendido, borrar ese producto falla como en MySQL (inv_mov_product_fk).
 *
 * Diferencias con el esquema real (db/tenant_schema.sql): sku no es UNIQUE (el real no admitiria los doce ''), products
 * no tiene llaves hacia categories ni warehouses, y los tipos son los de SQLite (DECIMAL pasa a NUMERIC).
 */

function productosSqlite(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Antes de crear nada: el pragma no hace efecto dentro de una transaccion.
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE warehouses (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
    $pdo->exec("CREATE TABLE products (
        id INTEGER PRIMARY KEY,
        sku TEXT NULL,
        nombre TEXT NOT NULL,
        descripcion TEXT NULL,
        category_id INTEGER NULL,
        warehouse_id INTEGER NOT NULL,
        indicador_bien_servicio INTEGER NOT NULL DEFAULT 1,
        indicador_facturacion INTEGER NOT NULL DEFAULT 1,
        precio NUMERIC NOT NULL DEFAULT 0,
        precio_2 NUMERIC NULL,
        precio_3 NUMERIC NULL,
        precio_4 NUMERIC NULL,
        costo NUMERIC NOT NULL DEFAULT 0,
        unidad_medida TEXT NOT NULL DEFAULT '43',
        stock NUMERIC NULL,
        stock_minimo NUMERIC NULL,
        activo INTEGER NOT NULL DEFAULT 1,
        imagen_path TEXT NULL
    )");
    $pdo->exec('CREATE TABLE inventory_movements (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products (id))');

    $pdo->exec("INSERT INTO categories (id, nombre) VALUES (1, 'Categoria 1'), (2, 'Categoria 2')");
    $pdo->exec("INSERT INTO warehouses (id, nombre) VALUES (1, 'Almacen 1'), (2, 'Almacen 2')");

    $insertar = $pdo->prepare('INSERT INTO products
        (id, sku, nombre, category_id, warehouse_id, indicador_bien_servicio, precio, precio_2, costo, stock, stock_minimo, activo, imagen_path)
        VALUES (:id, :sku, :nombre, :category_id, :warehouse_id, :indicador_bien_servicio, :precio, :precio_2, :costo, :stock, :stock_minimo, :activo, :imagen_path)');
    $id = 0;
    $pdo->beginTransaction();
    foreach ([1, 2] as $bienServicio) {
        foreach ([null, -3, 0, 2, 10, 50] as $stock) {
            foreach ([null, 5] as $minimo) {
                foreach ([1, 0] as $activo) {
                    $id++;
                    $insertar->execute([
                        ':id' => $id,
                        ':sku' => $id % 4 === 0 ? null : ($id % 4 === 1 ? '' : 'SKU' . $id),
                        ':nombre' => ($id % 6 === 0 ? 'Gaza ' : 'Producto ') . $id,
                        ':category_id' => $id % 2 === 0 ? null : ($id % 4 === 1 ? 1 : 2),
                        ':warehouse_id' => 1 + $id % 2,
                        ':indicador_bien_servicio' => $bienServicio,
                        ':precio' => 10 * (1 + $id % 4),
                        ':precio_2' => $id % 3 === 0 ? null : ($id % 3 === 1 ? 0 : 5 * $id),
                        ':costo' => $id % 5 === 0 ? 0 : $id,
                        ':stock' => $stock,
                        ':stock_minimo' => $minimo,
                        ':activo' => $activo,
                        ':imagen_path' => $id === 4 ? 'public/uploads/productos/4.jpg' : null,
                    ]);
                }
            }
        }
    }
    $pdo->commit();

    $pdo->exec('INSERT INTO inventory_movements (id, product_id) VALUES (1, 3)');
    return $pdo;
}
