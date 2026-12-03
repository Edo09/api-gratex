<?php
/**
 * test_product_list_model.php — El listado de productos del modelo (productModel::getProductsPaginated y
 * getProductsCount) con los filtros y el orden de src/Utils/ProductListFilters.php, sin servidor ni MySQL.
 *
 * Corre el modelo de verdad sobre SQLite en memoria con los 48 productos de tools/lib_productos_sqlite.php (la conexion
 * se le pone por reflexion, como en tools/test_emisor_edicion.php, sin pasar por Database). Prueba el cableado, no las
 * reglas de cada filtro (esas estan en tools/test_product_list_filters.php):
 *   1. Sin filtros (ni el argumento, ni [], ni lo que sale de una URL con basura) es el listado de siempre: id
 *      descendente, 48 productos, el mismo conteo y los mismos ?query= y category_id.
 *   2. Con filtros, la pagina y el conteo comparten las condiciones: recorrer las paginas no repite ningun id, suma lo
 *      mismo que getProductsCount y sale en el orden pedido.
 *   3. A igual valor en la clave de orden (los precios empatan a proposito) ninguna fila se repite ni se salta de una
 *      pagina a la siguiente; y un precio 0 en la lista 1 va al final, en los dos sentidos, como en las listas 2 a 4.
 *   4. El modelo lee el interruptor "Bloquear ventas sin existencia" de TenantResolver y se lo da a los filtros.
 *   5. Sin el archivo de los filtros (una subida parcial) el listado sigue siendo el de siempre y nada falla.
 *   6. El cableado del caso GET de src/Controllers/productController.php, leido como texto (no se puede incluir sin
 *      headers, token ni router): un filtro solo entra a la lista paginada y la pagina y el conteo reciben los mismos filtros.
 * El modelo traga los errores de SQL (los manda a error_log y devuelve [] o 0): por eso cada comparacion exige filas y,
 * al final, el log tiene que estar limpio.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_product_list_model.php
 *   Sin pdo_sqlite sale [SALTA]: no corrio nada, y eso no es un pase. Sale con 1 si algo falla; si todo pasa, imprime
 *   "OK (N comprobaciones)".
 */

require_once __DIR__ . '/../src/Models/productModel.php';
// Lo primero, antes de cargar nada mas: ¿el modelo trae por si solo la clase de los filtros?
$modeloCargaLosFiltros = class_exists('ProductListFilters', false);
require_once __DIR__ . '/../src/Utils/ProductListFilters.php';

$fallos = [];
$total = 0;
$chk = function (string $desc, bool $ok, $obtenido = null) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos[] = $desc . ($obtenido === null ? '' : ' -> ' . json_encode($obtenido, JSON_UNESCAPED_UNICODE));
    }
};

$chk('productModel.php carga por si solo Utils/ProductListFilters.php (detras de is_file(): ver la seccion 5)', $modeloCargaLosFiltros);

if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite (php -d extension=pdo_sqlite tools/test_product_list_model.php)\n";
} else {
    require_once __DIR__ . '/lib_productos_sqlite.php';

    // El modelo manda sus errores de SQL a error_log y devuelve [] o 0. Mientras corre la prueba el log va a un archivo
    // temporal: un vacio de verdad (sin filas porque ninguna coincide) se distingue de un vacio por un error de SQL.
    $logModelo = (string) tempnam(sys_get_temp_dir(), 'prodlist');
    ini_set('error_log', $logModelo);

    // El modelo, con la base de prueba puesta por reflexion en lugar de Database.
    $m = (new ReflectionClass('productModel'))->newInstanceWithoutConstructor();
    (new ReflectionProperty('productModel', 'conexion'))->setValue($m, productosSqlite());

    $ids = static fn (array $filas): array => array_map(static fn (array $fila): int => (int) $fila['id'], $filas);
    $desde = static fn (array $get): array => ProductListFilters::desdeQuery($get);
    $mayorPrimero = static function (array $lista): array {
        rsort($lista);
        return $lista;
    };
    /** Todo lo que sale en UNA pagina (1000 es mas que los 48 productos), en el orden en que sale. */
    $unaPagina = static fn (array $f, ?string $q = null, ?int $cat = null): array
        => $ids($m->getProductsPaginated(0, 1000, $q, $cat, $f));
    /** Recorre el listado de $tam en $tam hasta que una pagina viene vacia; devuelve los ids en el orden en que salieron. */
    $recorre = static function (int $tam, array $f, ?string $q = null, ?int $cat = null) use ($m, $ids): array {
        $vistos = [];
        for ($pagina = 0; $pagina < 100; $pagina++) {
            $idsPagina = $ids($m->getProductsPaginated($pagina * $tam, $tam, $q, $cat, $f));
            if (!$idsPagina) {
                break;
            }
            array_push($vistos, ...$idsPagina);
        }
        return $vistos;
    };
    /** true si $vistos son los ids 1 a 48, cada uno exactamente una vez (en cualquier orden). */
    $unaVezCada = static function (array $vistos): bool {
        sort($vistos);
        return $vistos === range(1, 48);
    };

    // ===========================================================================
    // 1. Sin filtros es el listado de siempre (lo que Express y el resto de la app piden hoy)
    // ===========================================================================
    $siempre = range(48, 1, -1);
    $sinArgumento = $m->getProductsPaginated(0, 1000);
    $chk('sin filtros: los 48 productos, del id mayor al menor', $ids($sinArgumento) === $siempre, $ids($sinArgumento));
    $chk('getProductsCount() sin argumentos: 48', $m->getProductsCount() === 48);
    $chk('sin filtros, recorrido de 7 en 7: del 48 al 1 sin saltos', $recorre(7, []) === $siempre);

    $basura = ['activo' => 'abc', 'tipo' => 'x', 'existencia' => "bajo') OR ('1'='1", 'falta' => 'zzz', 'warehouse_id' => '1; DROP TABLE products',
        'sort' => 'precio; DROP TABLE products', 'dir' => 'sideways', 'lista' => '9'];
    foreach ([
        'con [] como filtros' => [],
        'con desdeQuery([])' => $desde([]),
        'con activo=abc&sort=x (basura en la URL)' => $desde(['activo' => 'abc', 'sort' => 'x']),
        'con basura en los ocho parametros' => $desde($basura),
    ] as $nombre => $f) {
        $chk("$nombre: las mismas filas, en el mismo orden, que sin el argumento", $m->getProductsPaginated(0, 1000, null, null, $f) === $sinArgumento);
        $chk("$nombre: el conteo sigue en 48", $m->getProductsCount(null, null, $f) === 48);
    }

    $chk("?query=Gaza sigue filtrando: getProductsCount('Gaza') = 8 y la pagina trae esos 8 (6, 12 ... 48), del id mayor al menor",
        $m->getProductsCount('Gaza') === 8 && $ids($m->getProductsPaginated(0, 1000, 'Gaza')) === array_reverse(range(6, 48, 6)));
    $chk('category_id=1 sigue filtrando: getProductsCount(null, 1) = 12 y la pagina trae esos 12 (1, 5 ... 45), del id mayor al menor',
        $m->getProductsCount(null, 1) === 12 && $ids($m->getProductsPaginated(0, 1000, null, 1)) === array_reverse(range(1, 45, 4)));

    // ===========================================================================
    // 2. Con filtros: la pagina y el conteo comparten las condiciones
    // ===========================================================================
    // Cada combinacion: lo que llega en la URL, ?query=, category_id y los ids que tienen que salir, EN ESE ORDEN. Salen de
    // las formulas del encabezado de lib_productos_sqlite.php: activo, almacen y categoria siguen la paridad del id (impar =
    // activo, almacen 2 y con categoria; par = inactivo, almacen 1 y sin categoria); stock -3 son los ids 5-8 y 29-32, stock 0
    // los 9-12 y 33-36, stock 2 con minimo 5 los 15, 16, 39 y 40; al sku le falta el dato (NULL o '') cuando id % 4 es 0 o 1;
    // los Servicios son del 25 al 48 y "Gaza N" es el nombre cuando N % 6 = 0.
    $combinaciones = [
        'activo=1' => ['get' => ['activo' => '1'], 'q' => null, 'cat' => null,
            'ids' => $mayorPrimero(range(1, 47, 2))],
        'existencia=agotado,bajo' => ['get' => ['existencia' => 'agotado,bajo'], 'q' => null, 'cat' => null,
            'ids' => $mayorPrimero(array_merge(range(5, 12), range(29, 36), [15, 16, 39, 40]))],
        'falta=sku' => ['get' => ['falta' => 'sku'], 'q' => null, 'cat' => null,
            'ids' => $mayorPrimero(array_filter(range(1, 48), static fn (int $id): bool => $id % 4 <= 1))],
        'tipo=servicio, sort=nombre' => ['get' => ['tipo' => 'servicio', 'sort' => 'nombre'], 'q' => null, 'cat' => null,
            'ids' => array_merge(range(30, 48, 6), array_values(array_filter(range(25, 48), static fn (int $id): bool => $id % 6 !== 0)))],
        // Todos los Gaza (6, 12 ... 48) son pares: almacen 1. Con warehouse_id=2 no saldria ninguno.
        'query=gaza, warehouse_id=1' => ['get' => ['warehouse_id' => '1'], 'q' => 'gaza', 'cat' => null,
            'ids' => array_reverse(range(6, 48, 6))],
        // activo=0 y no 1: con activo=1 y warehouse_id=1 la paridad del id no deja ninguna fila y la combinacion no probaria nada.
        'todo junto' => ['get' => ['activo' => '0', 'tipo' => 'bien', 'existencia' => 'bajo,disponible', 'falta' => 'categoria', 'warehouse_id' => '1',
            'sort' => 'existencia', 'dir' => 'desc'], 'q' => null, 'cat' => null,
            'ids' => [24, 22, 20, 18, 16, 14]],
        // Los tres a la vez: ?query=, category_id y filtros. La categoria 2 es id % 4 = 3; de esos, los Servicios.
        'query=Producto, category_id=2, tipo=servicio' => ['get' => ['tipo' => 'servicio'], 'q' => 'Producto', 'cat' => 2,
            'ids' => [47, 43, 39, 35, 31, 27]],
    ];
    foreach ($combinaciones as $nombre => $c) {
        $f = $desde($c['get']);
        $vistos = $recorre(7, $f, $c['q'], $c['cat']);
        $cuenta = $m->getProductsCount($c['q'], $c['cat'], $f);
        $chk("$nombre: trae filas (un error de SQL tambien devolveria vacio)", $vistos !== [], $vistos);
        $chk("$nombre: recorrido de 7 en 7, ningun id sale dos veces", count($vistos) === count(array_unique($vistos)), $vistos);
        $chk("$nombre: getProductsCount ($cuenta) es lo que se recorrio (" . count($vistos) . ')', $cuenta === count($vistos));
        $chk("$nombre: salen los ids esperados, en el orden esperado", $vistos === $c['ids'], $vistos);
        $chk("$nombre: getProductsCount da " . count($c['ids']), $cuenta === count($c['ids']), $cuenta);
        $chk("$nombre: una sola pagina grande da lo mismo que recorrerlo", $unaPagina($f, $c['q'], $c['cat']) === $vistos);
    }

    // Dos vacios de verdad, que solo prueban algo porque el log del final dice que no fueron un error de SQL. Las clases de
    // filtro se unen con AND (con OR saldrian los 48): en la base de prueba impar = activo y almacen 2, asi que activo=1 con
    // almacen 1 no coincide nunca. Y el filtro de almacen se suma a ?query=: la combinacion de arriba (gaza con el almacen 1)
    // no lo distingue de no filtrar, porque todos los Gaza ya estan en el 1; con el 2 no sale ninguno.
    $f = $desde(['activo' => '1', 'warehouse_id' => '1']);
    $chk('activo=1 con warehouse_id=1 (las clases se unen con AND; aqui no coinciden nunca): ni filas ni conteo',
        $unaPagina($f) === [] && $m->getProductsCount(null, null, $f) === 0);
    $f = $desde(['warehouse_id' => '2']);
    $chk('query=gaza con warehouse_id=2 (el almacen se suma a ?query=; ningun Gaza esta en el 2): ni filas ni conteo',
        $unaPagina($f, 'gaza') === [] && $m->getProductsCount('gaza', null, $f) === 0);

    // ===========================================================================
    // 3. Review Focus 3: a igual valor en la clave de orden, cada fila sale una vez
    // ===========================================================================
    // precio = 10 * (1 + id % 4): solo cuatro precios para 48 filas. El orden esperado, calculado aparte: por precio y, a
    // igual precio, el id mayor primero.
    $porPrecio = static function (bool $descendente): array {
        $lista = range(1, 48);
        usort($lista, static function (int $a, int $b) use ($descendente): int {
            $precioA = 10 * (1 + $a % 4);
            $precioB = 10 * (1 + $b % 4);
            if ($precioA !== $precioB) {
                return $descendente ? $precioB <=> $precioA : $precioA <=> $precioB;
            }
            return $b <=> $a;
        });
        return $lista;
    };
    foreach (['asc' => false, 'desc' => true] as $sentido => $descendente) {
        $f = $desde(['sort' => 'precio', 'dir' => $sentido]);
        foreach ([3, 5] as $tam) {
            $vistos = $recorre($tam, $f);
            $chk("sort=precio dir=$sentido de $tam en $tam: los ids 1 a 48, cada uno exactamente una vez", $unaVezCada($vistos), $vistos);
            $chk("sort=precio dir=$sentido de $tam en $tam: por precio y, a igual precio, el id mayor primero", $vistos === $porPrecio($descendente), $vistos);
        }
    }

    // Cada clave de orden en los dos sentidos, de 5 en 5 (9 paginas de 5 y una de 3): ningun id repetido ni saltado, y
    // recorrerlo da lo mismo que una pagina grande. La lista 3 de precios esta vacia en la base de prueba (todo NULL): todas
    // las filas empatan y manda el id descendente, en los dos sentidos.
    $ordenes = [['nombre', null], ['precio', null], ['precio', 2], ['precio', 3], ['costo', null], ['existencia', null]];
    foreach ($ordenes as [$clave, $lista]) {
        foreach (['asc', 'desc'] as $sentido) {
            $get = ['sort' => $clave, 'dir' => $sentido] + ($lista === null ? [] : ['lista' => (string) $lista]);
            $f = $desde($get);
            $etiqueta = "sort=$clave" . ($lista === null ? '' : " lista=$lista") . " dir=$sentido";
            $vistos = $recorre(5, $f);
            $chk("$etiqueta, de 5 en 5: los ids 1 a 48, cada uno exactamente una vez", $unaVezCada($vistos), $vistos);
            $chk("$etiqueta: recorrerlo da lo mismo que una pagina grande", $unaPagina($f) === $vistos);
            $chk("$etiqueta: getProductsCount sigue en 48", $m->getProductsCount(null, null, $f) === 48);
            if ($lista === 3) {
                $chk("$etiqueta: todas empatan (NULL) y manda el id descendente", $vistos === $siempre, $vistos);
            }
        }
    }

    // Un precio 0 en la lista 1 va al final al ordenar, como en las listas 2 a 4 (en la pantalla es un "—", no un precio). La base de
    // prueba no trae ninguno (precio = 10 * (1 + id % 4)): aqui, una base nueva con diez productos de mas (ids 49 a 58, cuatro con precio
    // 0 y un 0.5) y el modelo de verdad, de 3 en 3 que es como pagina la pantalla. El NULL no se puede sembrar: precio es NOT NULL, como
    // en el esquema real; ese caso esta en tools/test_product_list_filters.php, sobre una tabla que lo admite.
    $conCeros = productosSqlite();
    $siembraPrecio = $conCeros->prepare('INSERT INTO products (id, nombre, warehouse_id, precio) VALUES (:id, :nombre, 1, :precio)');
    foreach ([49 => 0, 50 => 5, 51 => 0, 52 => 25, 53 => 0, 54 => 45, 55 => 0, 56 => 0.5, 57 => 10, 58 => 40] as $idNuevo => $precioNuevo) {
        $siembraPrecio->execute([':id' => $idNuevo, ':nombre' => 'Precio ' . $idNuevo, ':precio' => $precioNuevo]);
    }
    $mCeros = (new ReflectionClass('productModel'))->newInstanceWithoutConstructor();
    (new ReflectionProperty('productModel', 'conexion'))->setValue($mCeros, $conCeros);
    $chk('precio 0: la base nueva tiene 58 productos y cuatro de ellos con precio 0 (49, 51, 53 y 55)',
        (int) $conCeros->query('SELECT COUNT(*) FROM products')->fetchColumn() === 58
        && array_map('intval', $conCeros->query('SELECT id FROM products WHERE precio = 0 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)) === [49, 51, 53, 55]);
    // A igual precio manda el id descendente (el 57 y el 58 empatan con el 10 y el 40 de los 48), y los cuatro 0 salen 55, 53, 51, 49.
    $ceros = [55, 53, 51, 49];
    foreach ([
        'asc' => array_merge([56, 50, 57], range(48, 4, -4), range(45, 1, -4), [52], range(46, 2, -4), [58], range(47, 3, -4), [54], $ceros),
        'desc' => array_merge([54, 58], range(47, 3, -4), range(46, 2, -4), [52], range(45, 1, -4), [57], range(48, 4, -4), [50, 56], $ceros),
    ] as $sentido => $esperado) {
        $f = $desde(['sort' => 'precio', 'dir' => $sentido]);
        $vistos = [];
        for ($pagina = 0; $pagina < 100; $pagina++) {
            $idsPagina = $ids($mCeros->getProductsPaginated($pagina * 3, 3, null, null, $f));
            if (!$idsPagina) {
                break;
            }
            array_push($vistos, ...$idsPagina);
        }
        $ordenados = $vistos;
        sort($ordenados);
        $chk("sort=precio dir=$sentido con productos en 0, de 3 en 3: los ids 1 a 58, cada uno exactamente una vez", $ordenados === range(1, 58), $vistos);
        $chk("sort=precio dir=$sentido con productos en 0: los positivos primero (los empates por id descendente) y los 0 al final, por id descendente",
            $vistos === $esperado, $vistos);
        $chk("sort=precio dir=$sentido con productos en 0: una sola pagina grande da lo mismo y getProductsCount da 58",
            $ids($mCeros->getProductsPaginated(0, 1000, null, null, $f)) === $vistos && $mCeros->getProductsCount(null, null, $f) === 58);
    }

    // ===========================================================================
    // 4. El interruptor «Bloquear ventas sin existencia»
    // ===========================================================================
    // El modelo lo lee de TenantResolver (productModel::inventarioEstricto) y se lo da a los filtros y al orden. Con el
    // interruptor ENCENDIDO un Bien sin dato de stock (ids 1-4) se ve en 0: es agotado y entra en el orden entre los ceros; y solo
    // un Servicio sin dato (25-28) es sin_control y va al final.
    require_once __DIR__ . '/../src/TenantResolver.php';
    $tenantResuelto = new ReflectionProperty('TenantResolver', 'current');
    /** Corre $fn con la empresa resuelta con el interruptor encendido o apagado, y la deja sin empresa resuelta al terminar. */
    $conInterruptor = static function (bool $encendido, callable $fn) use ($tenantResuelto) {
        $tenantResuelto->setValue(null, ['tipo' => 'app', 'inventario_estricto' => $encendido ? 1 : 0]);
        try {
            return $fn();
        } finally {
            $tenantResuelto->setValue(null, null);
        }
    };
    $fAgotado = $desde(['existencia' => 'agotado']);
    $fSinControl = $desde(['existencia' => 'sin_control']);
    $fPorExistencia = $desde(['sort' => 'existencia']);
    foreach ([false, true] as $encendido) {
        $quien = $encendido ? 'interruptor encendido' : 'interruptor apagado';
        $esperado = $encendido
            ? ['agotado' => $mayorPrimero(array_merge(range(1, 12), range(29, 36))), 'sin_control' => [28, 27, 26, 25], 'al_final' => [28, 27, 26, 25]]
            : ['agotado' => $mayorPrimero(array_merge(range(5, 12), range(29, 36))), 'sin_control' => [28, 27, 26, 25, 4, 3, 2, 1], 'al_final' => [28, 27, 26, 25, 4, 3, 2, 1]];
        [$pAgotado, $nAgotado, $pSinControl, $nSinControl, $pOrden] = $conInterruptor($encendido, static fn (): array => [
            $recorre(7, $fAgotado), $m->getProductsCount(null, null, $fAgotado),
            $recorre(7, $fSinControl), $m->getProductsCount(null, null, $fSinControl),
            $recorre(7, $fPorExistencia),
        ]);
        $chk("$quien, existencia=agotado: lo que dan las reglas de la pantalla, y el conteo igual", $pAgotado === $esperado['agotado'] && $nAgotado === count($esperado['agotado']), [$pAgotado, $nAgotado]);
        $chk("$quien, existencia=sin_control: lo que dan las reglas de la pantalla, y el conteo igual", $pSinControl === $esperado['sin_control'] && $nSinControl === count($esperado['sin_control']), [$pSinControl, $nSinControl]);
        $chk("$quien, sort=existencia ascendente: los ids 1 a 48 una vez cada uno y los sin dato al final", $unaVezCada($pOrden) && array_slice($pOrden, -count($esperado['al_final'])) === $esperado['al_final'], $pOrden);
    }
    $chk('...y tras la prueba TenantResolver queda sin empresa resuelta', TenantResolver::current() === null && productModel::inventarioEstricto() === false);

    // ===========================================================================
    // 5. Sin el archivo de los filtros (una subida parcial)
    // ===========================================================================
    // Se sube a mano, archivo por archivo: productModel.php nuevo con Utils/ProductListFilters.php sin subir. El modelo no puede
    // caer (un require_once que falla es un fatal que ningun try/catch atrapa y tumbaria TODO /api/products): se guarda con
    // is_file() y, sin la clase, el listado es el de siempre. Se prueba en otro proceso y con una copia minima del arbol que no
    // tiene ese archivo: el repo no se toca y el codigo de produccion no lleva ningun interruptor de prueba.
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
    $copia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'prodlist_' . bin2hex(random_bytes(4));
    $copiados = ['Database.php', 'ZonaHoraria.php', 'Models/inventoryModel.php', 'Models/productModel.php'];
    $hijo = $copia . DIRECTORY_SEPARATOR . 'hijo.php';
    $logHijo = $copia . DIRECTORY_SEPARATOR . 'error.log';
    @mkdir($copia . '/src/Models', 0777, true);
    foreach ($copiados as $archivo) {
        copy(__DIR__ . '/../src/' . $archivo, $copia . '/src/' . $archivo);
    }
    file_put_contents($logHijo, '');
    file_put_contents($hijo, <<<'PHP'
<?php
error_reporting(E_ALL);
ini_set('error_log', $argv[3]);
require $argv[1] . '/src/Models/productModel.php';
require $argv[2];
$m = (new ReflectionClass('productModel'))->newInstanceWithoutConstructor();
(new ReflectionProperty('productModel', 'conexion'))->setValue($m, productosSqlite());
// Lo que saldria de desdeQuery, escrito a mano porque la clase no esta. Si se aplicara, no saldria ninguna fila (activo 1 con almacen 1).
$f = ['activo' => 1, 'tipo' => ['servicio'], 'existencia' => ['agotado'], 'falta' => ['sku'], 'warehouse_id' => 1, 'sort' => 'nombre', 'dir' => 'desc', 'lista' => 1];
$ids = static fn (array $filas): array => array_map(static fn (array $fila): int => (int) $fila['id'], $filas);
echo json_encode([
    class_exists('ProductListFilters', false),
    $ids($m->getProductsPaginated(0, 1000, null, null, $f)),
    $m->getProductsCount(null, null, $f),
    (string) file_get_contents($argv[3]),
]);
PHP);
    $chk('la copia del arbol tiene productModel.php y no tiene Utils/ProductListFilters.php (de ahi sale la subida parcial)',
        is_file($copia . '/src/Models/productModel.php') && !is_file($copia . '/src/Utils/ProductListFilters.php'), $copia);
    // El hijo necesita pdo_sqlite: si este proceso lo cargo con -d, el hijo lo pide igual.
    $banderas = trim($correr([PHP_BINARY, '-r', 'echo extension_loaded("pdo_sqlite") ? "si" : "no";'])) === 'si' ? [] : ['-d', 'extension=pdo_sqlite'];
    $salida = $correr(array_merge([PHP_BINARY], $banderas, [$hijo, $copia, __DIR__ . '/lib_productos_sqlite.php', $logHijo]));
    $hecho = json_decode(trim($salida), true);
    $chk('sin Utils/ProductListFilters.php, productModel.php carga sin fatal y la clase no existe', is_array($hecho) && $hecho[0] === false, $salida);
    $chk('...y con filtros pedidos el listado sale como el de siempre (48, del id mayor al menor) y el conteo es 48',
        is_array($hecho) && $hecho[1] === $siempre && $hecho[2] === 48, $salida);
    $chk('...y no deja nada en el log (un archivo sin subir no es un error de SQL)', is_array($hecho) && $hecho[3] === '', $salida);
    foreach ($copiados as $archivo) {
        @unlink($copia . '/src/' . $archivo);
    }
    @unlink($hijo);
    @unlink($logHijo);
    @rmdir($copia . '/src/Models');
    @rmdir($copia . '/src');
    @rmdir($copia);

    // ===========================================================================
    // 6. El cableado del controlador, leido como texto
    // ===========================================================================
    // Incluir productController.php manda headers, valida el token y corre el router: no se puede probar por HTTP aqui (como en
    // tools/test_inventario_stock.php, se lee). Lo que importa del caso GET: que la pagina y el conteo reciban los MISMOS
    // $filtros (si no, el total deja de cuadrar con las filas), que un filtro solo (?activo=1) entre a la lista paginada, que
    // page, pageSize, query y category_id sigan entrando (Express manda solo page, pageSize y query) y que sin ningun parametro
    // se devuelva todo sin paginar. Sin comentarios y con los espacios colapsados.
    $ctl = (string) file_get_contents(__DIR__ . '/../src/Controllers/productController.php');
    $glue = preg_match("/case 'GET':(.*?)\n\s*break;/s", $ctl, $mGet) === 1
        ? (string) preg_replace('/\s+/', ' ', (string) preg_replace('#^\s*//.*$#m', '', $mGet[1]))
        : '';
    $chk('controlador GET: se encontro el caso GET', $glue !== '' && str_contains($glue, 'isset($_GET[\'id\'])'), $glue);
    $chk('controlador GET: si la clase esta, $conFiltros lo dice antes de elegir la rama (class_exists sin autocarga)',
        str_contains($glue, '$conFiltros = class_exists(\'ProductListFilters\', false); if (isset($_GET[\'id\'])) {'));
    $chk('controlador GET: page, pageSize, query y category_id siguen entrando a la lista paginada, y un filtro solo tambien (hayParametros, guardado por $conFiltros)',
        str_contains($glue, '} else if (isset($_GET[\'page\']) || isset($_GET[\'pageSize\']) || isset($_GET[\'query\']) || isset($_GET[\'category_id\'])'
            . ' || ($conFiltros && ProductListFilters::hayParametros($_GET))) {'));
    $chk('controlador GET: $filtros sale de desdeQuery($_GET) y, sin la clase, es []',
        str_contains($glue, '$filtros = $conFiltros ? ProductListFilters::desdeQuery($_GET) : [];'));
    $chk('controlador GET: la pagina y el conteo reciben los mismos $filtros',
        str_contains($glue, '$productModel->getProductsPaginated($offset, $pageSize, $query, $categoryId, $filtros)')
        && str_contains($glue, '$productModel->getProductsCount($query, $categoryId, $filtros)'));
    $chk('controlador GET: sin ningun parametro sigue devolviendo todos los productos, sin paginar',
        str_contains($glue, '} else { $respuesta = [\'status\' => true, \'data\' => $productModel->getProducts()]; }'));

    // ===========================================================================
    // Al final: ninguna consulta de las de arriba fallo en silencio
    // ===========================================================================
    clearstatcache();
    $log = (string) file_get_contents($logModelo);
    $chk('ninguna consulta del modelo fallo en silencio (su error de SQL iria al log con [productos])', strpos($log, '[productos]') === false, $log);
    @unlink($logModelo);
}

if ($fallos) {
    echo implode("\n", $fallos), "\n";
    exit(1);
}
echo "OK ($total comprobaciones)\n";
