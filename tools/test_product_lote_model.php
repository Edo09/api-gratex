<?php
/**
 * test_product_lote_model.php — El lote de productos en el modelo (productModel::categoriaExiste y productModel::aplicarLote) y
 * en el controlador (POST y DELETE /api/products/lote), sin servidor ni MySQL.
 *
 * Corre el modelo de verdad sobre SQLite en memoria con los 48 productos de tools/lib_productos_sqlite.php (la conexion se le
 * pone por reflexion, como en tools/test_product_list_model.php) y cada prueba empieza con una base nueva. Las reglas del pedido
 * (que ids y que cambios se aceptan) estan en tools/test_product_lote.php; aqui se prueba lo que se ESCRIBE:
 *   1. aplicarLote('actualizar', ...) con el estado: una lectura de los ids pedidos y UN UPDATE ... WHERE id IN (...) sobre los que
 *      existen, que solo toca las columnas pedidas. Foco de revision 5: una foto de products (todas las columnas de las 48 filas)
 *      antes y despues; lo unico distinto es lo pedido, en las filas pedidas. Un evento de bitacora por producto.
 *   2. Lo mismo con la categoria (poner una, quitarla con null) y con las dos cosas a la vez; categoriaExiste.
 *   3. aplicarLote('eliminar', ...): cada id por deleteProduct; el que tiene movimientos de inventario se queda y vuelve en
 *      `fallidos`; las fotos de `imagenes` son solo las de los que se borraron; el evento lleva la fila vieja entera. El
 *      motivo de lo que no se elimina sale dicho para una lista, no con el texto de deleteProduct (que es para el
 *      formulario de un solo producto): los dos de una llave foranea cambian y cualquier otro pasa tal cual.
 *   4. Foco de revision 4: un id que ya no existe, ids repetidos, ningun id; y con los valores que la base devuelve como texto
 *      (MySQL), que los ids y los valores de los eventos salgan enteros.
 *   5. La base que falla (la lectura o el UPDATE): nunca un lote a medias en silencio.
 *   6. El controlador: el bloque de /products/lote se saca del archivo y se corre de verdad en otro proceso, con el modelo real
 *      sobre SQLite; solo la orilla HTTP es de mentira (el cuerpo, la bitacora y el borrado de fotos). No hay prueba por HTTP: es
 *      lo mas cerca de eso que se puede estar sin servidor.
 * El modelo traga los errores de SQL (los manda a error_log y devuelve vacio): por eso cada comparacion exige resultados, y el log
 * se mira en cada caso.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_product_lote_model.php
 *   Sin pdo_sqlite sale [SALTA]: no corrio nada, y eso no es un pase. Sale con 1 si algo falla; si todo pasa, imprime
 *   "OK (N comprobaciones)".
 */

require_once __DIR__ . '/../src/Models/productModel.php';
// Lo primero, antes de cargar nada mas: ¿el modelo trae por si solo las reglas del lote?
$modeloCargaElLote = class_exists('ProductLote', false);
require_once __DIR__ . '/../src/Utils/ProductLote.php';

$fallos = [];
$total = 0;
$chk = function (string $desc, bool $ok, $obtenido = null) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos[] = $desc . ($obtenido === null ? '' : ' -> ' . json_encode($obtenido, JSON_UNESCAPED_UNICODE));
    }
};

/** Una conexion que apunta lo que se le prepara (productModel::$conexion no tiene tipo: usa lo que haya). */
final class ConexionQueRegistra
{
    /** @var list<string> */
    public array $sentencias = [];

    public function __construct(private PDO $pdo)
    {
    }

    public function prepare(string $sql, array $opciones = [])
    {
        $this->sentencias[] = $sql;
        return $this->pdo->prepare($sql, $opciones);
    }

    public function __call(string $metodo, array $argumentos)
    {
        return $this->pdo->$metodo(...$argumentos);
    }
}

$chk('productModel.php carga por si solo Utils/ProductLote.php (detras de is_file(): una subida parcial no tumba /api/products)', $modeloCargaElLote);
$fuenteModelo = (string) file_get_contents(__DIR__ . '/../src/Models/productModel.php');
$chk('productModel.php: el require_once de Utils/ProductLote.php esta guardado con is_file() y no queda ninguno suelto',
    preg_match('/if \(is_file\(__DIR__ \. \'\/\.\.\/Utils\/ProductLote\.php\'\)\) \{\s*require_once\(__DIR__ \. \'\/\.\.\/Utils\/ProductLote\.php\'\);\s*\}/', $fuenteModelo) === 1
    && preg_match('/^require_once\(__DIR__ \. \'\/\.\.\/Utils\/ProductLote\.php\'\);/m', $fuenteModelo) === 0);

// Las firmas que fija el plan.
foreach ([
    'categoriaExiste' => [['id:int'], 'bool'],
    'aplicarLote' => [['accion:string', 'ids:array', 'cambios:array'], 'array'],
] as $metodo => [$parametros, $retorno]) {
    if (!method_exists('productModel', $metodo)) {
        $chk("productModel::{$metodo} existe", false);
        continue;
    }
    $rf = new ReflectionMethod('productModel', $metodo);
    $chk("{$metodo}(" . implode(', ', $parametros) . "): {$retorno} es publico y de instancia",
        $rf->isPublic() && !$rf->isStatic() && (string) $rf->getReturnType() === $retorno
        && array_map(static fn (ReflectionParameter $p): string => $p->getName() . ':' . $p->getType(), $rf->getParameters()) === $parametros);
}

if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite (php -d extension=pdo_sqlite tools/test_product_lote_model.php)\n";
} else {
    require_once __DIR__ . '/lib_productos_sqlite.php';

    // El modelo manda sus errores de SQL a error_log y devuelve vacio. Mientras corre la prueba el log va a un archivo temporal y
    // cada caso mira lo que dejo: un fallo de la base que se traga en silencio no pasa por un vacio de verdad.
    $logModelo = (string) tempnam(sys_get_temp_dir(), 'prodlote');
    ini_set('error_log', $logModelo);
    $vaciaElLog = static function () use ($logModelo): void {
        file_put_contents($logModelo, '');
    };
    /** Lo que el modelo dejo en el log desde la ultima vez que se vacio: una cadena por cada "[productos] ...". */
    $lineasDelLog = static function () use ($logModelo): array {
        clearstatcache();
        preg_match_all('/\[productos\] ([^\r\n]*)/', (string) file_get_contents($logModelo), $m);
        return $m[1];
    };

    // Los textos que lee la persona, escritos a mano (no con las constantes de la clase: una errata ahi tiene que verse).
    $tNoExiste = 'Este producto ya no existe; puede que otra persona lo haya eliminado.';
    $tGenerico = 'No se pudo completar el cambio. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.';
    // Lo que un lote dice de un producto que no se elimina esta escrito para una lista; los de deleteProduct, para el formulario de uno
    // solo («este producto», «guarda los cambios»), siguen siendo los suyos. La base de prueba (SQLite) no nombra la tabla en el error
    // de la llave foranea y por eso da el de «otros registros»; el de movimientos, que MySQL si nombra, se prueba mas abajo.
    $tConMovimientos = 'Ya tiene movimientos de inventario (ventas, compras o ajustes), así que no se puede eliminar. Si ya no lo usas, desactívalo.';
    $tEnOtrosRegistros = 'Se usa en otros registros, así que no se puede eliminar. Si ya no lo usas, desactívalo.';
    $tFormMovimientos = 'No puedes eliminar este producto porque ya tiene movimientos de inventario (ventas, compras o ajustes). Si ya no lo usas, desactívalo y guarda los cambios.';
    $tFormOtrosRegistros = 'No puedes eliminar este producto porque se usa en otros registros. Si ya no lo usas, desactívalo y guarda los cambios.';
    $tNoSePudoEliminar = 'No se pudo eliminar el producto. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.';
    $tSinIds = 'Elige al menos un producto.';
    $tIdsInvalidos = 'Los productos elegidos no son válidos.';
    $tDemasiados = 'Puedes elegir hasta 200 productos a la vez.';
    $tEstado = 'El estado tiene que ser activo o inactivo.';
    $tCategoria = 'La categoría elegida no es válida. Elige otra de la lista.';
    $tNada = 'No hay nada que cambiar: manda «activo» o «category_id».';
    $tCategoriaNoExiste = 'La categoría elegida no existe. Elige otra de la lista.';
    $dActivado = 'Producto activado (en lote).';
    $dDesactivado = 'Producto desactivado (en lote).';
    $dCategoria = 'Categoría del producto cambiada (en lote).';

    /** Un modelo con su base de prueba nueva (los 48 productos): [modelo, conexion]. */
    $nuevo = static function (?PDO $pdo = null): array {
        $pdo ??= productosSqlite();
        $m = (new ReflectionClass('productModel'))->newInstanceWithoutConstructor();
        (new ReflectionProperty('productModel', 'conexion'))->setValue($m, $pdo);
        return [$m, $pdo];
    };
    /** Lo mismo, pero la conexion del modelo apunta cada sentencia que prepara: [modelo, conexion, el registro]. */
    $nuevoConRegistro = static function () use ($nuevo): array {
        [$m, $pdo] = $nuevo();
        $registro = new ConexionQueRegistra($pdo);
        (new ReflectionProperty('productModel', 'conexion'))->setValue($m, $registro);
        return [$m, $pdo, $registro];
    };
    /** La foto de products: todas las filas, todas las columnas, por id. */
    $filas = static fn (PDO $pdo): array => $pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();
    /**
     * Lo que cambio entre dos fotos de products: [id, columna, antes, despues], por id y en el orden de las columnas. Una fila que
     * ya no esta sale como [id, '(fila)', 'estaba', 'ya no esta']; una que aparecio, como [id, '(fila)', 'no estaba', 'esta'].
     */
    $dif = static function (array $antes, array $despues): array {
        $nuevas = [];
        foreach ($despues as $fila) {
            $nuevas[$fila['id']] = $fila;
        }
        $cambios = [];
        foreach ($antes as $fila) {
            $id = $fila['id'];
            if (!isset($nuevas[$id])) {
                $cambios[] = [$id, '(fila)', 'estaba', 'ya no esta'];
                continue;
            }
            foreach ($fila as $columna => $valor) {
                $ahora = array_key_exists($columna, $nuevas[$id]) ? $nuevas[$id][$columna] : '(columna que ya no esta)';
                if ($valor !== $ahora) {
                    $cambios[] = [$id, $columna, $valor, $ahora];
                }
            }
            unset($nuevas[$id]);
        }
        foreach (array_keys($nuevas) as $id) {
            $cambios[] = [$id, '(fila)', 'no estaba', 'esta'];
        }
        return $cambios;
    };
    /** Un evento UPDATE como lo arma el modelo para AuditLogger::log. */
    $ev = static fn (int $id, array $viejo, array $nuevo, string $descripcion): array => [
        'module' => 'products', 'action' => 'UPDATE', 'entity_type' => 'product', 'entity_id' => $id,
        'old_values' => $viejo, 'new_values' => $nuevo, 'description' => $descripcion,
    ];
    /** Un evento DELETE: la fila vieja entera y sin new_values, como el DELETE de un solo producto. */
    $evBorrado = static fn (int $id, array $filaVieja): array => [
        'module' => 'products', 'action' => 'DELETE', 'entity_type' => 'product', 'entity_id' => $id,
        'old_values' => $filaVieja, 'description' => 'Producto eliminado (en lote).',
    ];
    /** Las cuatro claves, en listas: vacias saldrian como [] y no como {} en el JSON de la respuesta. */
    $forma = static fn (array $r): bool => array_keys($r) === ['ok', 'fallidos', 'eventos', 'imagenes']
        && array_is_list($r['ok']) && array_is_list($r['fallidos']) && array_is_list($r['eventos']) && array_is_list($r['imagenes']);
    /** aplicarLote y, de paso, la forma de lo que devuelve. */
    $aplica = static function (productModel $m, string $accion, array $ids, array $cambios, string $desc) use ($chk, $forma): array {
        $r = $m->aplicarLote($accion, $ids, $cambios);
        $chk("{$desc}: devuelve ok, fallidos, eventos e imagenes, los cuatro como listas", $forma($r), $r);
        return $r;
    };
    /** Un fallido por cada id, con el mismo texto. */
    $fallidosDe = static function (array $ids, string $texto): array {
        return array_map(static fn (int $id): array => ['id' => $id, 'error' => $texto], $ids);
    };
    /** Cuantas de las sentencias preparadas cumplen el patron. */
    $cuantas = static fn (ConexionQueRegistra $reg, string $patron): int => count(preg_grep($patron, $reg->sentencias));

    // ===========================================================================
    // 1. Actualizar el estado (el caso del plan) y el Foco de revision 5
    // ===========================================================================
    [$m, $pdo, $reg] = $nuevoConRegistro();
    $antes = $filas($pdo);
    $vaciaElLog();
    $r = $aplica($m, 'actualizar', [1, 2, 999], ['activo' => 0], 'actualizar [1,2,999] activo=0');
    $despues = $filas($pdo);
    $chk('actualizar [1,2,999] activo=0: ok = [1, 2], enteros y en el orden pedido', $r['ok'] === [1, 2], $r['ok']);
    $chk('...el 999 es el unico fallido, con el texto de "ya no existe"', $r['fallidos'] === [['id' => 999, 'error' => $tNoExiste]], $r['fallidos']);
    $chk('...los productos 1 y 2 quedan con activo = 0', (int) $pdo->query('SELECT COUNT(*) FROM products WHERE id IN (1, 2) AND activo = 0')->fetchColumn() === 2);
    // Foco de revision 5. El producto 2 ya estaba inactivo: lo unico que cambia en toda la tabla es el activo del 1.
    $chk('...foto de products antes y despues (todas las columnas de las 48 filas): lo unico distinto es activo del producto 1',
        $dif($antes, $despues) === [[1, 'activo', 1, 0]], $dif($antes, $despues));
    $chk('...siguen los mismos 48 productos', count($antes) === 48 && count($despues) === 48);
    $chk('...dos eventos UPDATE, uno por producto, con solo la columna cambiada (el 2 ya valia 0) y el entity_id entero',
        $r['eventos'] === [$ev(1, ['activo' => 1], ['activo' => 0], $dDesactivado), $ev(2, ['activo' => 0], ['activo' => 0], $dDesactivado)], $r['eventos']);
    $chk('...sin fotos que borrar y sin nada en el log', $r['imagenes'] === [] && $lineasDelLog() === [], $lineasDelLog());
    $chk('...dos sentencias: UNA lectura de los 3 ids pedidos y UN UPDATE de solo activo sobre los 2 que existen',
        count($reg->sentencias) === 2
        && preg_match('/^SELECT id, activo, category_id FROM products WHERE id IN \(\?,\?,\?\)$/', $reg->sentencias[0]) === 1
        && preg_match('/^UPDATE products SET activo = \? WHERE id IN \(\?,\?\)$/', $reg->sentencias[1]) === 1, $reg->sentencias);

    // Activar: el orden de ok y de los eventos es el pedido, no el de los ids; el 1 ya estaba activo y sale igual.
    [$m, $pdo] = $nuevo();
    $antes = $filas($pdo);
    $r = $aplica($m, 'actualizar', [4, 1, 2], ['activo' => 1], 'actualizar [4,1,2] activo=1');
    $chk('actualizar [4,1,2] activo=1: ok en el orden en que se pidieron, y nada fallo', $r['ok'] === [4, 1, 2] && $r['fallidos'] === [], $r);
    $chk('...eventos "activado": el valor de antes de cada uno (el 1 ya valia 1) y el de despues',
        $r['eventos'] === [$ev(4, ['activo' => 0], ['activo' => 1], $dActivado), $ev(1, ['activo' => 1], ['activo' => 1], $dActivado),
            $ev(2, ['activo' => 0], ['activo' => 1], $dActivado)], $r['eventos']);
    $chk('...la tabla: solo cambia activo del 2 y del 4', $dif($antes, $filas($pdo)) === [[2, 'activo', 0, 1], [4, 'activo', 0, 1]], $dif($antes, $filas($pdo)));

    // El modelo no se fia de quien lo llama: el estado se escribe y se anota como 0 o 1 sea cual sea la forma en que llegue. Se usa el
    // producto que cambia de verdad: el 1 esta activo (para el 0) y el 2 inactivo (para el 1).
    foreach ([['0', 0, 1], [false, 0, 1], ['1', 1, 2], [true, 1, 2]] as [$entrada, $esperado, $id]) {
        [$m, $pdo] = $nuevo();
        $r = $aplica($m, 'actualizar', [$id], ['activo' => $entrada], "actualizar [{$id}] con activo = " . json_encode($entrada));
        $chk('activo = ' . json_encode($entrada) . " se escribe como {$esperado} y se anota como {$esperado} (entero)",
            $pdo->query("SELECT activo FROM products WHERE id = {$id}")->fetchColumn() === $esperado
            && ($r['eventos'][0]['new_values'] ?? null) === ['activo' => $esperado], $r['eventos']);
    }

    // ===========================================================================
    // 2. Cambiar la categoria
    // ===========================================================================
    [$m, $pdo] = $nuevo();
    $antes = $filas($pdo);
    $r = $aplica($m, 'actualizar', [1, 3, 999], ['category_id' => null], 'actualizar [1,3,999] category_id=null');
    $chk('category_id => null quita la categoria: ok [1, 3] y el 999 falla',
        $r['ok'] === [1, 3] && $r['fallidos'] === [['id' => 999, 'error' => $tNoExiste]], $r);
    $chk('...la tabla: solo category_id del 1 (era 1) y del 3 (era 2) pasa a NULL, nada mas en toda la tabla',
        $dif($antes, $filas($pdo)) === [[1, 'category_id', 1, null], [3, 'category_id', 2, null]], $dif($antes, $filas($pdo)));
    $chk('...eventos: solo category_id, antes y despues (null se guarda como null, no se omite)',
        $r['eventos'] === [$ev(1, ['category_id' => 1], ['category_id' => null], $dCategoria), $ev(3, ['category_id' => 2], ['category_id' => null], $dCategoria)], $r['eventos']);
    $antes = $filas($pdo);
    $r = $aplica($m, 'actualizar', [1, 2, 4], ['category_id' => 2], 'actualizar [1,2,4] category_id=2');
    $chk('category_id => 2 pone la categoria: ok [1, 2, 4], sin fallidos', $r['ok'] === [1, 2, 4] && $r['fallidos'] === [], $r);
    $chk('...la tabla: solo category_id de esas tres filas, que ahora es 2',
        $dif($antes, $filas($pdo)) === [[1, 'category_id', null, 2], [2, 'category_id', null, 2], [4, 'category_id', null, 2]], $dif($antes, $filas($pdo)));
    $chk('...eventos: de null (la categoria que ya no tenian) a 2',
        $r['eventos'] === [$ev(1, ['category_id' => null], ['category_id' => 2], $dCategoria), $ev(2, ['category_id' => null], ['category_id' => 2], $dCategoria),
            $ev(4, ['category_id' => null], ['category_id' => 2], $dCategoria)], $r['eventos']);

    // Las dos cosas a la vez: un evento por producto con las dos columnas, y un texto que dice las dos.
    [$m, $pdo] = $nuevo();
    $antes = $filas($pdo);
    $r = $aplica($m, 'actualizar', [2, 6], ['activo' => 1, 'category_id' => 1], 'actualizar [2,6] activo=1 y category_id=1');
    $chk('activo y category_id juntos: la tabla cambia solo esas dos columnas en esas dos filas',
        $dif($antes, $filas($pdo)) === [[2, 'category_id', null, 1], [2, 'activo', 0, 1], [6, 'category_id', null, 1], [6, 'activo', 0, 1]], $dif($antes, $filas($pdo)));
    $chk('...un solo evento por producto, con las dos columnas antes y despues y "activado y categoria cambiada"',
        $r['eventos'] === [
            $ev(2, ['activo' => 0, 'category_id' => null], ['activo' => 1, 'category_id' => 1], 'Producto activado y categoría cambiada (en lote).'),
            $ev(6, ['activo' => 0, 'category_id' => null], ['activo' => 1, 'category_id' => 1], 'Producto activado y categoría cambiada (en lote).'),
        ], $r['eventos']);
    $r = $aplica($m, 'actualizar', [1, 3], ['activo' => 0, 'category_id' => null], 'actualizar [1,3] activo=0 y category_id=null');
    $chk('...y con desactivar y quitar la categoria: "desactivado y categoria cambiada"',
        $r['eventos'] === [
            $ev(1, ['activo' => 1, 'category_id' => 1], ['activo' => 0, 'category_id' => null], 'Producto desactivado y categoría cambiada (en lote).'),
            $ev(3, ['activo' => 1, 'category_id' => 2], ['activo' => 0, 'category_id' => null], 'Producto desactivado y categoría cambiada (en lote).'),
        ], $r['eventos']);

    // categoriaExiste: la pregunta que el controlador hace antes de tocar nada.
    [$m] = $nuevo();
    foreach ([1 => true, 2 => true, 77 => false, 0 => false, -3 => false] as $categoria => $esperado) {
        $chk("categoriaExiste({$categoria}) es " . ($esperado ? 'true' : 'false'), $m->categoriaExiste($categoria) === $esperado);
    }

    // ===========================================================================
    // 3. Eliminar (el caso del plan)
    // ===========================================================================
    [$m, $pdo, $reg] = $nuevoConRegistro();
    $viejo4 = $m->getProducts(4)[0];
    $reg->sentencias = [];
    $antes = $filas($pdo);
    $vaciaElLog();
    $r = $aplica($m, 'eliminar', [3, 4, 999], [], 'eliminar [3,4,999]');
    $despues = $filas($pdo);
    $chk('eliminar [3,4,999]: el 4 es el unico ok', $r['ok'] === [4], $r['ok']);
    $chk('...el 3 (tiene un movimiento de inventario) se queda y vuelve en fallidos con el texto de deleteProduct dicho para una lista (la base de prueba da el de "otros registros"); el 999, con el de "ya no existe"; en el orden pedido',
        $r['fallidos'] === [['id' => 3, 'error' => $tEnOtrosRegistros], ['id' => 999, 'error' => $tNoExiste]], $r['fallidos']);
    $chk('...imagenes: la foto del 4, y nada mas', $r['imagenes'] === ['public/uploads/productos/4.jpg'], $r['imagenes']);
    $chk('...un solo evento DELETE: el 4, con la fila vieja entera (como la de getProducts) y la bitacora de un DELETE sin new_values',
        $r['eventos'] === [$evBorrado(4, $viejo4)], $r['eventos']);
    $chk('...old_values trae el nombre de antes', ($r['eventos'][0]['old_values']['nombre'] ?? null) === 'Producto 4' && $viejo4['nombre'] === 'Producto 4');
    $chk('...la tabla: lo unico que cambia es que ya no esta la fila 4', $dif($antes, $despues) === [[4, '(fila)', 'estaba', 'ya no esta']], $dif($antes, $despues));
    $chk('...el producto 3 y su movimiento siguen ahi', (int) $pdo->query('SELECT COUNT(*) FROM products WHERE id = 3')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM inventory_movements WHERE product_id = 3')->fetchColumn() === 1);
    $chk('...lo unico del log es la negativa de deleteProduct para el 3 (las FK no se tragan)',
        array_filter($lineasDelLog(), static fn (string $l): bool => !str_starts_with($l, 'deleteProduct 3 ')) === [], $lineasDelLog());
    $chk('...una sola lectura con IN (la fila vieja de todos), no una por id desde aqui (deleteProduct hace la suya), y un DELETE por cada id que existe',
        $cuantas($reg, '/^SELECT\b.*\bIN \(/s') === 1 && $cuantas($reg, '/^DELETE FROM products\b/') === 2, $reg->sentencias);

    // La foto de un producto que NO se borra no se quita: sin esto el controlador dejaria una fila sin su foto.
    [$m, $pdo] = $nuevo();
    $pdo->exec("UPDATE products SET imagen_path = 'public/uploads/productos/3.jpg' WHERE id = 3");
    $r = $aplica($m, 'eliminar', [3, 4], [], 'eliminar [3,4] con foto en el 3 (que se queda)');
    $chk('eliminar [3,4] con foto en el 3: el 3 se queda y su foto NO sale en imagenes (solo la del 4)',
        $r['ok'] === [4] && $r['imagenes'] === ['public/uploads/productos/4.jpg'] && count($r['fallidos']) === 1 && $r['fallidos'][0]['id'] === 3, $r);

    // Productos sin foto ni movimientos: todos se borran, con la fila vieja de cada uno en su evento.
    [$m, $pdo, $reg] = $nuevoConRegistro();
    $viejo5 = $m->getProducts(5)[0];
    $viejo6 = $m->getProducts(6)[0];
    $reg->sentencias = [];
    $antes = $filas($pdo);
    $r = $aplica($m, 'eliminar', [6, 5], [], 'eliminar [6,5]');
    $chk('eliminar [6,5]: ok en el orden pedido, sin fallidos y sin fotos', $r['ok'] === [6, 5] && $r['fallidos'] === [] && $r['imagenes'] === [], $r);
    $chk('...un DELETE por producto, con SU fila vieja entera (incluidos los nombres de categoria y almacen)',
        $r['eventos'] === [$evBorrado(6, $viejo6), $evBorrado(5, $viejo5)] && array_key_exists('categoria_nombre', $viejo5), $r['eventos']);
    $chk('...la tabla: ya no estan el 5 ni el 6 y nada mas cambio',
        $dif($antes, $filas($pdo)) === [[5, '(fila)', 'estaba', 'ya no esta'], [6, '(fila)', 'estaba', 'ya no esta']], $dif($antes, $filas($pdo)));

    // El motivo de un producto que no se elimina, dicho para una lista. deleteProduct escribe los suyos para el formulario de UN producto
    // («No puedes eliminar este producto porque...», «...desactivalo y guarda los cambios.»); en la pantalla del listado salen en un aviso
    // junto al boton «Desactivar esos», y «este producto» y «guarda los cambios» no dicen nada ahi. aplicarLote cambia solo esos dos textos
    // (los de una llave foranea: movimientos de inventario y otros registros) y deja pasar cualquier otro tal cual; deleteProduct y el
    // DELETE de un solo producto no cambian. Primero el metodo privado que decide el texto, con lo que deleteProduct devuelve de verdad.
    $firmaMotivo = 'productModel::motivoDeEliminarEnLote(texto: string): string, privado y estatico';
    if (!method_exists('productModel', 'motivoDeEliminarEnLote')) {
        $chk("{$firmaMotivo} existe", false);
    } else {
        $rfMotivo = new ReflectionMethod('productModel', 'motivoDeEliminarEnLote');
        $chk("{$firmaMotivo}: asi es",
            $rfMotivo->isPrivate() && $rfMotivo->isStatic() && (string) $rfMotivo->getReturnType() === 'string'
            && array_map(static fn (ReflectionParameter $p): string => $p->getName() . ':' . $p->getType(), $rfMotivo->getParameters()) === ['texto:string']);
        $motivo = static fn (string $texto): string => $rfMotivo->invoke(null, $texto);
        $chk('motivo: el texto de movimientos de deleteProduct (el que da MySQL) sale dicho para una lista',
            $motivo($tFormMovimientos) === $tConMovimientos, $motivo($tFormMovimientos));
        $chk('motivo: el texto de "otros registros" de deleteProduct sale dicho para una lista',
            $motivo($tFormOtrosRegistros) === $tEnOtrosRegistros, $motivo($tFormOtrosRegistros));
        $pasan = [$tNoSePudoEliminar, $tNoExiste, $tGenerico, 'Otro texto cualquiera.', ''];
        $chk('motivo: cualquier otro texto pasa tal cual (la base fallo, el producto ya no existe, el texto generico del lote, uno desconocido y vacio)',
            array_map($motivo, $pasan) === $pasan, array_map($motivo, $pasan));
    }

    // De punta a punta, con los tres motivos que deleteProduct sabe dar. SQLite no nombra la tabla en el error de una llave foranea (el 3 da
    // «otros registros»); MySQL si (inventory_movements, inv_mov_product_fk). Un trigger le da a SQLite el error con la forma de MySQL para
    // el 5, y otro, un error que no es de llave foranea, para el 6 (el texto generico de deleteProduct).
    $errorMysql = 'Cannot delete or update a parent row: a foreign key constraint fails (`db`.`inventory_movements`, CONSTRAINT `inv_mov_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`))';
    [$m, $pdo] = $nuevo();
    $pdo->exec("CREATE TRIGGER con_movimientos BEFORE DELETE ON products WHEN OLD.id = 5 BEGIN SELECT RAISE(ABORT, '{$errorMysql}'); END");
    $pdo->exec('CREATE TRIGGER falla_la_base BEFORE DELETE ON products WHEN OLD.id = 6 BEGIN SELECT abs(-9223372036854775808); END');
    $unico = [5 => $m->deleteProduct(5), 3 => $m->deleteProduct(3), 6 => $m->deleteProduct(6)];
    $chk('deleteProduct de uno solo no cambia: el 5 (error de MySQL), el 3 (llave foranea de SQLite) y el 6 (la base falla) siguen con sus textos de formulario',
        $unico === [5 => ['error', $tFormMovimientos], 3 => ['error', $tFormOtrosRegistros], 6 => ['error', $tNoSePudoEliminar]], $unico);
    $antes = $filas($pdo);
    $vaciaElLog();
    $r = $aplica($m, 'eliminar', [3, 5, 6, 4, 999], [], 'eliminar [3,5,6,4,999] con los tres motivos de deleteProduct');
    $chk('eliminar [3,5,6,4,999]: ok [4]; fallidos el 3 (otros registros), el 5 (movimientos, con el error de MySQL), el 6 (la base fallo: texto generico, tal cual) y el 999 (ya no existe, tal cual), en el orden pedido',
        $r['ok'] === [4] && $r['fallidos'] === [
            ['id' => 3, 'error' => $tEnOtrosRegistros], ['id' => 5, 'error' => $tConMovimientos],
            ['id' => 6, 'error' => $tNoSePudoEliminar], ['id' => 999, 'error' => $tNoExiste],
        ], $r);
    $chk('...solo se borra el 4 (el 3, el 5 y el 6 se quedan), con su evento y su foto y ninguno de los otros',
        $dif($antes, $filas($pdo)) === [[4, '(fila)', 'estaba', 'ya no esta']] && count($r['eventos']) === 1 && ($r['eventos'][0]['entity_id'] ?? null) === 4
        && $r['imagenes'] === ['public/uploads/productos/4.jpg'], $r);
    $lineas = $lineasDelLog();
    $chk('...y del log solo la negativa del 3 (llave foranea) y el fallo de la base del 6; el 5 no deja nada',
        count($lineas) === 2 && str_starts_with($lineas[0], 'deleteProduct 3 bloqueado por FK') && str_starts_with($lineas[1], 'deleteProduct 6: '), $lineas);

    // ===========================================================================
    // 4. Foco de revision 4: ids que ya no existen, repetidos, y ninguno valido
    // ===========================================================================
    [$m, $pdo, $reg] = $nuevoConRegistro();
    $antes = $filas($pdo);
    $r = $aplica($m, 'actualizar', [1, 1, 2, 1, 2], ['activo' => 0], 'actualizar con ids repetidos');
    $chk('ids repetidos al actualizar: cada producto sale una vez en ok y tiene UN solo evento de bitacora',
        $r['ok'] === [1, 2] && count($r['eventos']) === 2 && array_column($r['eventos'], 'entity_id') === [1, 2], $r);
    $chk('...y el UPDATE lleva cada id una vez', $cuantas($reg, '/^UPDATE products SET activo = \? WHERE id IN \(\?,\?\)$/') === 1, $reg->sentencias);
    $r = $aplica($m, 'eliminar', [4, 4], [], 'eliminar con id repetido');
    $chk('ids repetidos al eliminar: se borra una vez, un evento y una foto', $r['ok'] === [4] && $r['fallidos'] === [] && count($r['eventos']) === 1
        && $r['imagenes'] === ['public/uploads/productos/4.jpg'], $r);

    foreach (['actualizar' => ['activo' => 1], 'eliminar' => []] as $accion => $cambios) {
        [$m, $pdo, $reg] = $nuevoConRegistro();
        $antes = $filas($pdo);
        $r = $aplica($m, $accion, [998, 999], $cambios, "{$accion} [998,999]");
        $chk("{$accion} con ids que ya no existen ninguno: ok vacio y los dos en fallidos con su texto, sin eventos ni fotos",
            $r['ok'] === [] && $r['fallidos'] === $fallidosDe([998, 999], $tNoExiste) && $r['eventos'] === [] && $r['imagenes'] === [], $r);
        $chk("...la tabla no cambia y no se prepara ningun UPDATE ni DELETE (un IN () vacio seria un error de SQL)",
            $dif($antes, $filas($pdo)) === [] && $cuantas($reg, '/^(UPDATE|DELETE)\b/') === 0, $reg->sentencias);
    }
    [$m, $pdo, $reg] = $nuevoConRegistro();
    $r = $aplica($m, 'actualizar', [], ['activo' => 1], 'actualizar sin ids');
    $chk('sin ids: nada que hacer, las cuatro listas vacias y ni una consulta', $r === ['ok' => [], 'fallidos' => [], 'eventos' => [], 'imagenes' => []] && $reg->sentencias === [], $r);

    // El ejemplo de punta a punta, con lo que sale de las reglas (ProductLote::validar): ids como texto y repetidos.
    [$m, $pdo] = $nuevo();
    $antes = $filas($pdo);
    foreach ([false, true] as $comoArreglo) {
        $pedido = ProductLote::validar('actualizar', json_decode('{"ids":["1",2,"2",1,999],"activo":"0"}', $comoArreglo));
        $chk('validar deja los ids como enteros sin repetidos y los cambios listos para el modelo (' . ($comoArreglo ? 'arreglo' : 'objeto') . ')',
            $pedido === ['ok' => true, 'ids' => [1, 2, 999], 'cambios' => ['activo' => 0]], $pedido);
    }
    $r = $aplica($m, 'actualizar', $pedido['ids'], $pedido['cambios'], 'lo que sale de validar');
    $chk('...y el modelo lo aplica tal cual: ok [1, 2], el 999 falla, y dos eventos',
        $r['ok'] === [1, 2] && $r['fallidos'] === [['id' => 999, 'error' => $tNoExiste]] && count($r['eventos']) === 2, $r);
    $chk('...la tabla: solo activo del 1', $dif($antes, $filas($pdo)) === [[1, 'activo', 1, 0]], $dif($antes, $filas($pdo)));

    // MySQL (con las consultas preparadas emuladas, que es como conecta Database) devuelve todo como texto: "1", "0", "5". SQLite
    // devuelve enteros y esta prueba no veria la diferencia: con ATTR_STRINGIFY_FETCHES la base de prueba tambien devuelve texto. Los
    // ids de ok y de fallidos, el entity_id y los valores de old_values y new_values tienen que salir enteros (o null) igual.
    [$m, $pdo] = $nuevo();
    $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    $chk('la base de prueba devuelve texto con ATTR_STRINGIFY_FETCHES (como MySQL)', $pdo->query('SELECT id, activo FROM products WHERE id = 1')->fetch() === ['id' => '1', 'activo' => '1']);
    $r = $aplica($m, 'actualizar', [1, 2, 999], ['activo' => 0, 'category_id' => 2], 'con valores en texto: actualizar [1,2,999] activo=0 y category_id=2');
    $chk('...actualizar: ok y fallidos con ids enteros, y los eventos con enteros y null (no con el "1" de la base)',
        $r['ok'] === [1, 2] && $r['fallidos'] === [['id' => 999, 'error' => $tNoExiste]]
        && $r['eventos'] === [
            $ev(1, ['activo' => 1, 'category_id' => 1], ['activo' => 0, 'category_id' => 2], 'Producto desactivado y categoría cambiada (en lote).'),
            $ev(2, ['activo' => 0, 'category_id' => null], ['activo' => 0, 'category_id' => 2], 'Producto desactivado y categoría cambiada (en lote).'),
        ], $r);
    $r = $aplica($m, 'eliminar', [3, 4, 999], [], 'con valores en texto: eliminar [3,4,999]');
    $chk('...eliminar: ok [4], el fallido del 3 con el id entero, el entity_id entero y la foto del 4',
        $r['ok'] === [4] && ($r['fallidos'][0]['id'] ?? null) === 3 && ($r['eventos'][0]['entity_id'] ?? null) === 4
        && $r['imagenes'] === ['public/uploads/productos/4.jpg'], $r);

    // ===========================================================================
    // 5. La base que falla: nunca un lote a medias en silencio
    // ===========================================================================
    // El modelo traga los PDOException y devuelve vacio. Aqui un vacio se leeria como "no habia nada que hacer" o, peor, como un
    // lote aplicado: si la lectura o el UPDATE fallan, no se cambio nada y todos los ids pedidos vuelven en fallidos.
    $sinTablas = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    [$mSin] = $nuevo($sinTablas);
    foreach (['actualizar' => ['activo' => 0], 'eliminar' => []] as $accion => $cambios) {
        $vaciaElLog();
        $r = $aplica($mSin, $accion, [1, 2, 999], $cambios, "{$accion} sin la tabla products");
        $chk("{$accion} con la lectura fallando (no hay tabla products): ok vacio, los tres ids en fallidos con el texto generico, sin eventos ni fotos",
            $r['ok'] === [] && $r['fallidos'] === $fallidosDe([1, 2, 999], $tGenerico) && $r['eventos'] === [] && $r['imagenes'] === [], $r);
        $lineas = $lineasDelLog();
        $chk("...y el detalle queda en el log, una vez, con [productos] aplicarLote {$accion}",
            count($lineas) === 1 && str_starts_with($lineas[0], "aplicarLote {$accion}: "), $lineas);
    }
    $vaciaElLog();
    $chk('categoriaExiste con la consulta fallando (no hay tabla categories): false, y queda en el log',
        $mSin->categoriaExiste(1) === false && count($lineasDelLog()) === 1 && str_starts_with($lineasDelLog()[0], 'categoriaExiste 1: '), $lineasDelLog());

    // El UPDATE falla despues de que la lectura salio bien: nada se escribio, ninguno queda en ok y todos vuelven con el texto generico
    // (tambien el 999, que no existe: la causa del fallo no es esa).
    [$m, $pdo] = $nuevo();
    $pdo->exec("CREATE TRIGGER sin_cambios BEFORE UPDATE ON products BEGIN SELECT RAISE(ABORT, 'actualizacion rechazada'); END");
    $antes = $filas($pdo);
    $vaciaElLog();
    $r = $aplica($m, 'actualizar', [1, 2, 999], ['activo' => 0], 'actualizar con el UPDATE fallando');
    $chk('el UPDATE falla tras una lectura buena: ok vacio, los tres ids en fallidos con el texto generico, sin eventos ni fotos',
        $r['ok'] === [] && $r['fallidos'] === $fallidosDe([1, 2, 999], $tGenerico) && $r['eventos'] === [] && $r['imagenes'] === [], $r);
    $chk('...la tabla quedo como estaba', $dif($antes, $filas($pdo)) === [], $dif($antes, $filas($pdo)));
    $lineas = $lineasDelLog();
    $chk('...y el detalle queda en el log, una vez, con [productos] aplicarLote actualizar y lo que dijo la base',
        count($lineas) === 1 && str_starts_with($lineas[0], 'aplicarLote actualizar: ') && str_contains($lineas[0], 'actualizacion rechazada'), $lineas);

    // Un pedido que el modelo no puede aplicar (quien lo llama se equivoco): tampoco se hace en silencio ni se escribe nada.
    foreach ([
        'una accion que no existe' => ['borrar', [1, 2], ['activo' => 0]],
        'actualizar sin ningun cambio' => ['actualizar', [1, 2], []],
        'actualizar con una columna que no se cambia por aqui' => ['actualizar', [1, 2], ['nombre' => 'otro']],
        'actualizar con una clave que es SQL' => ['actualizar', [1, 2], ["activo = 1, nombre = 'x' WHERE 1 = 1 --" => 1]],
    ] as $nombre => [$accion, $ids, $cambios]) {
        [$m, $pdo] = $nuevo();
        $antes = $filas($pdo);
        $vaciaElLog();
        $r = $aplica($m, $accion, $ids, $cambios, $nombre);
        $chk("{$nombre}: no se hace nada, ok vacio y los ids en fallidos con el texto generico",
            $r['ok'] === [] && $r['fallidos'] === $fallidosDe($ids, $tGenerico) && $r['eventos'] === [] && $r['imagenes'] === [], $r);
        $chk('...la tabla no cambia y queda una linea en el log', $dif($antes, $filas($pdo)) === [] && count($lineasDelLog()) === 1, $lineasDelLog());
    }

    // ===========================================================================
    // 6. El controlador: el bloque de /products/lote, corrido de verdad
    // ===========================================================================
    // productController.php manda headers, valida el token y corre el router: no se puede incluir. El bloque de /products/lote, en
    // cambio, es un `if` que responde y corta: se saca del archivo y se corre en otro proceso (termina con exit) con el modelo
    // real sobre SQLite y tres clases de mentira que son la orilla HTTP: InputSanitizer (el cuerpo), AuditLogger y
    // ProductImageStorage (anotan lo que reciben, en orden). El 500 de "falta ProductLote.php" se prueba en un arbol sin ese archivo.
    $ctl = (string) file_get_contents(__DIR__ . '/../src/Controllers/productController.php');
    $posImagen = strpos($ctl, '#/products/imagen/?$#');
    // El bloque se encuentra por el principio de su `if`, no por la expresion entera: si alguien afloja el patron de la ruta, las
    // direcciones de abajo que NO tiene que atender lo tienen que notar.
    $ini = strpos($ctl, 'if (preg_match(\'#/products/lote');
    $fin = $ini === false ? false : strpos($ctl, 'switch ($_SERVER[\'REQUEST_METHOD\']) {', $ini);
    $bloque = $ini !== false && $fin !== false ? substr($ctl, $ini, $fin - $ini) : '';
    $chk('controlador: el bloque de /products/lote esta despues del de la foto y antes del switch', $bloque !== '' && $posImagen !== false && $posImagen < $ini, [$posImagen, $ini, $fin]);

    if ($bloque !== '') {
        // Lo que se lee del texto (sin comentarios y con los espacios colapsados): lo que la ejecucion de abajo no puede ver.
        $glue = (string) preg_replace('/\s+/', ' ', (string) preg_replace('#^\s*//.*$#m', '', $bloque));
        $pos = static fn (string $aguja) => strpos($glue, $aguja);
        $chk('controlador: el cuerpo se lee con InputSanitizer::jsonInput(false) y se juzga con ProductLote::validar', $pos('ProductLote::validar($accion, InputSanitizer::jsonInput(false))') !== false, $glue);
        $chk('controlador: el 405 dice con un Allow que solo valen POST, DELETE y OPTIONS', str_contains($glue, 'header(\'Allow: POST, DELETE, OPTIONS\');'), $glue);
        $chk('controlador: la guarda is_file() de Utils/ProductLote.php va antes que el require_once y que validar',
            $pos('is_file(__DIR__ . \'/../Utils/ProductLote.php\')') !== false
            && $pos('is_file(__DIR__ . \'/../Utils/ProductLote.php\')') < $pos('require_once(__DIR__ . \'/../Utils/ProductLote.php\');')
            && $pos('require_once(__DIR__ . \'/../Utils/ProductLote.php\');') < $pos('ProductLote::validar('), $glue);
        $chk('controlador: categoriaExiste se pregunta antes de aplicarLote, y la bitacora se escribe antes de quitar las fotos',
            $pos('$productModel->categoriaExiste(') !== false && $pos('$productModel->categoriaExiste(') < $pos('$productModel->aplicarLote(')
            && $pos('$productModel->aplicarLote(') < $pos('AuditLogger::log(') && $pos('AuditLogger::log(') < $pos('ProductImageStorage::removeFile('), $glue);

        $correr = static function (array $comando): string {
            $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $tuberias);
            if (!is_resource($proceso)) {
                return '';
            }
            $salida = (string) stream_get_contents($tuberias[1]);
            fclose($tuberias[1]);
            proc_close($proceso);
            return $salida;
        };
        // El hijo necesita pdo_sqlite: si este proceso lo cargo con -d, el hijo lo pide igual.
        $banderas = trim($correr([PHP_BINARY, '-r', 'echo extension_loaded("pdo_sqlite") ? "si" : "no";'])) === 'si' ? [] : ['-d', 'extension=pdo_sqlite'];
        $raiz = dirname(__DIR__);
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'prodlote_' . bin2hex(random_bytes(4));
        $hijo = $dir . DIRECTORY_SEPARATOR . 'hijo.php';
        $archivoBloque = $dir . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR . 'bloque.php';
        $archivoClase = $dir . DIRECTORY_SEPARATOR . 'Utils' . DIRECTORY_SEPARATOR . 'ProductLote.php';
        $archivoCuerpo = $dir . DIRECTORY_SEPARATOR . 'cuerpo.json';
        $archivoLog = $dir . DIRECTORY_SEPARATOR . 'error.log';
        mkdir($dir . DIRECTORY_SEPARATOR . 'Controllers', 0777, true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'Utils', 0777, true);
        // El bloque va tal cual: su __DIR__ . '/../Utils/ProductLote.php' cae en este arbol, donde el archivo esta (un puente al
        // de verdad: dos copias de la clase serian un fatal) o no esta (la subida parcial).
        file_put_contents($archivoBloque, "<?php\n" . $bloque);
        file_put_contents($hijo, <<<'HIJO'
<?php
// Hijo de la prueba: corre el bloque de /products/lote del controlador con la orilla HTTP de mentira y, si se pide, el modelo de
// verdad sobre los 48 productos de SQLite. argv: 1 raiz del repo, 2 metodo, 3 uri, 4 'real' | 'falso' (el modelo; el falso lanza
// si lo tocan), 5 archivo del log. El cuerpo, si hay, esta en cuerpo.json junto a este archivo.
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('html_errors', '0');
[, $raiz, $metodo, $uri, $quienEsElModelo, $archivoDelLog] = $argv;
ini_set('error_log', $archivoDelLog);
$cuerpoCrudo = is_file(__DIR__ . '/cuerpo.json') ? (string) file_get_contents(__DIR__ . '/cuerpo.json') : '';

class InputSanitizer
{
    public static function jsonInput(bool $assoc = true)
    {
        $crudo = $GLOBALS['cuerpoCrudo'];
        return $crudo === '' ? null : json_decode($crudo, $assoc);
    }
}
class AuditLogger
{
    public static function log(array $evento): void
    {
        $GLOBALS['llamadas'][] = ['bitacora', $evento];
    }
}
class ProductImageStorage
{
    public static function removeFile(?string $ruta): void
    {
        $GLOBALS['llamadas'][] = ['foto', $ruta];
    }
}

$llamadas = [];
$pdo = null;
$antes = null;
if ($quienEsElModelo === 'real') {
    require $raiz . '/src/Models/productModel.php';
    require $raiz . '/tools/lib_productos_sqlite.php';
    $pdo = productosSqlite();
    $productModel = (new ReflectionClass('productModel'))->newInstanceWithoutConstructor();
    (new ReflectionProperty('productModel', 'conexion'))->setValue($productModel, $pdo);
    $antes = $pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();
} else {
    $productModel = new class {
        public function __call(string $nombre, array $argumentos)
        {
            throw new RuntimeException('el modelo no se tenia que tocar: ' . $nombre);
        }
    };
}
$cayo = false;
register_shutdown_function(static function () use (&$llamadas, &$pdo, &$antes, &$cayo): void {
    echo "\n@@", json_encode([
        'http' => http_response_code(),
        'llamadas' => $llamadas,
        'antes' => $antes,
        'despues' => $pdo === null ? null : $pdo->query('SELECT * FROM products ORDER BY id')->fetchAll(),
        'cayo' => $cayo,
    ]);
});

$_SERVER['REQUEST_METHOD'] = $metodo;
$_SERVER['REQUEST_URI'] = $uri;
include __DIR__ . '/Controllers/bloque.php';
// Solo se llega aqui si el bloque no respondio ni corto: la peticion seguiria al switch del controlador.
$cayo = true;
HIJO);

        /**
         * Una peticion al bloque, en un proceso aparte. Devuelve lo que respondio ('cuerpo', 'json', 'http'), lo que le paso a la
         * bitacora y a las fotos en orden ('llamadas'), lo que cambio en products ('dif', null con el modelo falso), si el bloque
         * dejo seguir la peticion ('cayo'), el log y las lineas [productos] de este.
         */
        $pide = static function (string $metodo, string $uri, ?string $cuerpo = null, bool $conClase = true, bool $modeloReal = true)
            use ($correr, $banderas, $raiz, $hijo, $archivoClase, $archivoCuerpo, $archivoLog, $dif): array {
            if ($cuerpo === null) {
                @unlink($archivoCuerpo);
            } else {
                file_put_contents($archivoCuerpo, $cuerpo);
            }
            if ($conClase) {
                file_put_contents($archivoClase, '<?php require_once ' . var_export($raiz . '/src/Utils/ProductLote.php', true) . ";\n");
            } else {
                @unlink($archivoClase);
            }
            file_put_contents($archivoLog, '');
            $salida = $correr(array_merge([PHP_BINARY], $banderas, [$hijo, $raiz, $metodo, $uri, $modeloReal ? 'real' : 'falso', $archivoLog]));
            $partes = explode("\n@@", $salida);
            $meta = count($partes) > 1 ? json_decode((string) array_pop($partes), true) : null;
            $texto = implode("\n@@", $partes);
            clearstatcache();
            $log = (string) file_get_contents($archivoLog);
            preg_match_all('/\[productos\] ([^\r\n]*)/', $log, $lineas);
            $hay = is_array($meta);
            return [
                'cuerpo' => $texto,
                'json' => json_decode($texto, true),
                'http' => $hay ? $meta['http'] : 'el hijo no termino bien',
                'llamadas' => $hay ? $meta['llamadas'] : null,
                'dif' => $hay && $meta['antes'] !== null ? $dif($meta['antes'], $meta['despues']) : null,
                'cayo' => $hay ? $meta['cayo'] : null,
                'log' => $log,
                'lineas' => $lineas[1],
                'crudo' => $hay ? '' : $salida,
            ];
        };
        $ruta = '/api/products/lote';
        $r200 = static fn (array $ok, array $fallidos): array => ['status' => true, 'data' => ['ok' => $ok, 'fallidos' => $fallidos]];
        $r4xx = static fn (string $error): array => ['status' => false, 'error' => $error];
        /** El pedido no escribio nada: ni en la tabla, ni en la bitacora, ni en las fotos, ni en el log. */
        $sinEfectos = static fn (array $e): bool => $e['dif'] === [] && $e['llamadas'] === [] && $e['lineas'] === [];

        // --- POST: el caso del plan ------------------------------------------------------------------------------
        $e = $pide('POST', $ruta, '{"ids":[1,2,999],"activo":0}');
        $chk('POST {ids:[1,2,999], activo:0}: HTTP 200 y {status:true, data:{ok:[1,2], fallidos:[el 999]}}',
            $e['http'] === 200 && $e['json'] === $r200([1, 2], [['id' => 999, 'error' => $tNoExiste]]), $e);
        $chk('...ok sale como lista de JSON', str_contains($e['cuerpo'], '"ok":[1,2]'), $e['cuerpo']);
        $chk('...la bitacora recibe un evento UPDATE por producto, en el orden pedido, y ninguna foto',
            $e['llamadas'] === [['bitacora', $ev(1, ['activo' => 1], ['activo' => 0], $dDesactivado)], ['bitacora', $ev(2, ['activo' => 0], ['activo' => 0], $dDesactivado)]], $e['llamadas']);
        $chk('...la tabla: solo activo del 1 (el 2 ya estaba inactivo), y nada en el log', $e['dif'] === [[1, 'activo', 1, 0]] && $e['lineas'] === [], $e['dif']);

        // --- DELETE: el caso del plan ----------------------------------------------------------------------------
        $e = $pide('DELETE', $ruta, '{"ids":[3,4,999]}');
        $chk('DELETE {ids:[3,4,999]}: HTTP 200, ok [4] y fallidos el 3 (con el texto dicho para una lista) y el 999, en el orden pedido',
            $e['http'] === 200 && ($e['json']['status'] ?? null) === true && ($e['json']['data']['ok'] ?? null) === [4]
            && count($e['json']['data']['fallidos'] ?? []) === 2 && ($e['json']['data']['fallidos'][0] ?? null) === ['id' => 3, 'error' => $tEnOtrosRegistros]
            && ($e['json']['data']['fallidos'][1] ?? null) === ['id' => 999, 'error' => $tNoExiste]
            && array_keys($e['json']['data']) === ['ok', 'fallidos'], $e);
        $chk('...primero la bitacora (un DELETE del 4 con su fila vieja) y despues la foto del 4, y nada mas',
            count($e['llamadas'] ?? []) === 2 && ($e['llamadas'][0][0] ?? null) === 'bitacora' && ($e['llamadas'][0][1]['action'] ?? null) === 'DELETE'
            && ($e['llamadas'][0][1]['entity_id'] ?? null) === 4 && ($e['llamadas'][0][1]['old_values']['nombre'] ?? null) === 'Producto 4'
            && ($e['llamadas'][1] ?? null) === ['foto', 'public/uploads/productos/4.jpg'], $e['llamadas']);
        $chk('...la tabla: solo ya no esta la fila 4, y del log solo la negativa del 3',
            $e['dif'] === [[4, '(fila)', 'estaba', 'ya no esta']]
            && array_filter($e['lineas'], static fn (string $l): bool => !str_starts_with($l, 'deleteProduct 3 ')) === [], $e);
        $e = $pide('DELETE', $ruta, '{"ids":[3,999]}');
        $chk('DELETE donde ninguno se pudo: igual HTTP 200 con ok vacio (un fallo parcial o total se contesta con fallidos, no con un error)',
            $e['http'] === 200 && ($e['json']['data']['ok'] ?? null) === [] && count($e['json']['data']['fallidos'] ?? []) === 2 && str_contains($e['cuerpo'], '"ok":[]')
            && $e['llamadas'] === [] && $e['dif'] === [], $e);

        // --- Categoria ---------------------------------------------------------------------------------------------
        $e = $pide('POST', $ruta, '{"ids":[1,3],"category_id":77}');
        $chk('POST con una categoria que no existe: HTTP 422 con "La categoria elegida no existe", y no se escribio nada',
            $e['http'] === 422 && $e['json'] === $r4xx($tCategoriaNoExiste) && $sinEfectos($e), $e);
        $e = $pide('POST', $ruta, '{"ids":[1,3],"category_id":null}');
        $chk('POST con category_id null (quita la categoria, sin preguntar si existe): HTTP 200 y cambia solo category_id del 1 y del 3',
            $e['http'] === 200 && $e['json'] === $r200([1, 3], []) && $e['dif'] === [[1, 'category_id', 1, null], [3, 'category_id', 2, null]], $e);
        $e = $pide('POST', $ruta, '{"ids":[2,4],"category_id":2}');
        $chk('POST con una categoria que existe: HTTP 200 y cambia solo category_id del 2 y del 4',
            $e['http'] === 200 && $e['json'] === $r200([2, 4], []) && $e['dif'] === [[2, 'category_id', null, 2], [4, 'category_id', null, 2]]
            && count($e['llamadas']) === 2, $e);
        $e = $pide('POST', $ruta, '{"ids":[2],"activo":"1","category_id":"1"}');
        $chk('POST con los dos cambios (como texto, que es lo que las reglas aceptan): un solo evento con las dos columnas',
            $e['http'] === 200 && $e['json'] === $r200([2], [])
            && $e['llamadas'] === [['bitacora', $ev(2, ['activo' => 0, 'category_id' => null], ['activo' => 1, 'category_id' => 1], 'Producto activado y categoría cambiada (en lote).')]], $e);

        // --- Un pedido invalido: 422 con el texto de las reglas, y nada escrito ------------------------------------------
        $invalidos = [
            'POST sin cuerpo' => ['POST', null, $tSinIds],
            'POST {}' => ['POST', '{}', $tSinIds],
            'POST con un cuerpo que es una lista' => ['POST', '[1,2]', $tSinIds],
            'POST con ids vacio' => ['POST', '{"ids":[],"activo":0}', $tSinIds],
            'POST con un id que no es un numero entre ids buenos' => ['POST', '{"ids":[1,"abc",2],"activo":0}', $tIdsInvalidos],
            'POST con 201 ids distintos' => ['POST', (string) json_encode(['ids' => range(1, 201), 'activo' => 0]), $tDemasiados],
            'POST con un estado que no es 0 ni 1' => ['POST', '{"ids":[1],"activo":"si"}', $tEstado],
            'POST con una categoria que no es un id' => ['POST', '{"ids":[1],"category_id":"x"}', $tCategoria],
            'POST sin nada que cambiar' => ['POST', '{"ids":[1,2]}', $tNada],
            'DELETE sin cuerpo' => ['DELETE', null, $tSinIds],
            'DELETE con un id que no es un numero' => ['DELETE', '{"ids":[3,"4x"]}', $tIdsInvalidos],
            'DELETE con 201 ids' => ['DELETE', (string) json_encode(['ids' => range(1, 201)]), $tDemasiados],
        ];
        foreach ($invalidos as $nombre => [$metodo, $cuerpo, $texto]) {
            $e = $pide($metodo, $ruta, $cuerpo);
            $chk("{$nombre}: HTTP 422 con el texto de las reglas y nada mas en la respuesta", $e['http'] === 422 && $e['json'] === $r4xx($texto), $e);
            $chk('...no se escribio nada: la tabla igual, ni bitacora ni fotos ni log (un id malo rechaza TODO el pedido)', $sinEfectos($e), $e);
        }

        // --- Ids repetidos y que ya no existen -----------------------------------------------------------------------------
        $e = $pide('POST', $ruta, '{"ids":[1,1,"1",2,2],"activo":0}');
        $chk('POST con ids repetidos: cada producto una vez en ok y un solo evento de bitacora por producto',
            $e['http'] === 200 && $e['json'] === $r200([1, 2], []) && count($e['llamadas']) === 2, $e);
        $e = $pide('DELETE', $ruta, '{"ids":[4,"4",4]}');
        $chk('DELETE con el mismo id tres veces: se borra una vez, un evento y una foto',
            $e['http'] === 200 && $e['json'] === $r200([4], []) && count($e['llamadas']) === 2 && ($e['llamadas'][1] ?? null) === ['foto', 'public/uploads/productos/4.jpg'], $e);
        $e = $pide('POST', $ruta, '{"ids":[998,999],"activo":1}');
        $chk('POST con ids que ya no existen ninguno: HTTP 200, ok vacio, los dos en fallidos, y nada escrito',
            $e['http'] === 200 && $e['json'] === $r200([], [['id' => 998, 'error' => $tNoExiste], ['id' => 999, 'error' => $tNoExiste]])
            && str_contains($e['cuerpo'], '"ok":[]') && $sinEfectos($e), $e);

        // --- Los metodos ------------------------------------------------------------------------------------------------
        foreach (['GET', 'PUT', 'PATCH'] as $metodo) {
            $e = $pide($metodo, $ruta, '{"ids":[1],"activo":0}');
            $chk("{$metodo} a /products/lote: HTTP 405 con el texto de que metodos valen, y no se toca nada (no es el listado ni el PUT de un producto)",
                $e['http'] === 405 && $e['json'] === $r4xx('Usa POST para cambiar o DELETE para eliminar.') && $sinEfectos($e) && $e['cayo'] === false, $e);
        }
        $e = $pide('OPTIONS', $ruta);
        $chk('OPTIONS a /products/lote: responde vacio y corta, sin tocar nada (como el bloque de la foto)',
            $e['cuerpo'] === '' && $e['cayo'] === false && $sinEfectos($e) && $e['http'] === false, $e);

        // --- Falta Utils/ProductLote.php en el servidor (una subida parcial) ------------------------------------------------
        foreach ([['POST', '{"ids":[1,2],"activo":0}'], ['DELETE', '{"ids":[1,2]}']] as [$metodo, $cuerpo]) {
            $e = $pide($metodo, $ruta, $cuerpo, false, false);
            $chk("{$metodo} sin Utils/ProductLote.php en el servidor: HTTP 500 con el texto llano de que no esta disponible, sin tocar el modelo ni la bitacora",
                $e['http'] === 500 && $e['json'] === $r4xx('Esta función no está disponible en este momento. Avisa a soporte.') && $e['llamadas'] === [] && $e['cayo'] === false, $e);
            $chk('...y el detalle (el archivo que falta) queda en el log del servidor', str_contains($e['log'], 'ProductLote.php'), $e['log']);
        }
        $e = $pide('GET', $ruta, null, false, false);
        $chk('GET sin Utils/ProductLote.php: sigue siendo 405 (el metodo se mira antes que el archivo)', $e['http'] === 405 && $e['cayo'] === false, $e);

        // --- Que peticiones atiende el bloque --------------------------------------------------------------------------------
        foreach (['/api/products/lote/', '/api/products/lote?x=1', '/gratex/api/products/lote'] as $uri) {
            $e = $pide('POST', $uri, '{"ids":[1],"activo":0}');
            $chk("{$uri}: lo atiende el bloque (HTTP 200)", $e['http'] === 200 && $e['json'] === $r200([1], []), $e);
        }
        foreach (['/api/products', '/api/products/lote/5', '/api/products/lotes', '/api/products/imagen', '/api/products/lote.json'] as $uri) {
            $e = $pide('POST', $uri, '{"ids":[1],"activo":0}');
            $chk("{$uri}: el bloque no responde ni toca nada (la peticion sigue al switch del controlador)", $e['cuerpo'] === '' && $e['cayo'] === true && $sinEfectos($e), $e);
        }

        // Limpieza del arbol de prueba.
        foreach ([$archivoBloque, $archivoClase, $archivoCuerpo, $archivoLog, $hijo] as $archivo) {
            @unlink($archivo);
        }
        @rmdir($dir . DIRECTORY_SEPARATOR . 'Controllers');
        @rmdir($dir . DIRECTORY_SEPARATOR . 'Utils');
        @rmdir($dir);
    }

    @unlink($logModelo);
}

if ($fallos) {
    echo implode("\n", $fallos), "\n";
    exit(1);
}
echo "OK ($total comprobaciones)\n";
