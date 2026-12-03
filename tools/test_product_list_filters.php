<?php
/**
 * test_product_list_filters.php — Filtros y orden del listado de productos (src/Utils/ProductListFilters.php),
 * sin servidor ni MySQL.
 *
 * Parte 1, pura: lo que el servidor entiende de la URL (activo, tipo, existencia, falta, warehouse_id, sort, dir,
 *   lista: orden canonico, sin repetidos, y la basura se ignora, nunca llega a una consulta) y el texto exacto de
 *   cada condicion y de cada ORDER BY, con el interruptor de existencias apagado y encendido.
 * Parte 2, semantica, sobre SQLite en memoria con los 48 productos de tools/lib_productos_sqlite.php: esos mismos
 *   textos, ejecutados, devuelven los ids que dan las reglas de la pantalla (estadoExistencia + armarProducto del
 *   front) y el orden pedido. Tambien revisa el fixture, que comparten otras pruebas. Y, en una base aparte con doce
 *   productos de mas en el limite del minimo (stock igual al minimo, minimo 0, stock con fraccion: nada de eso esta en
 *   los 48), que el filtro de existencia tampoco se equivoque por uno en el borde. Y, en otra base con diez productos de
 *   mas (cuatro con precio 0, que ninguno de los 48 tiene) y en una tabla que admite NULL, que sort=precio mande al final lo
 *   que no tiene precio en la lista 1 (NULL y 0), en los dos sentidos y recorrido de 3 en 3, como ya hace en las listas 2 a 4.
 *
 * Uso:
 *   php -d extension=pdo_sqlite tools/test_product_list_filters.php
 *   Sin pdo_sqlite la parte 2 sale como [SALTA]: no corrio, y eso no es un pase. Sale con 1 si algo falla; si todo
 *   pasa, imprime "OK (N comprobaciones)".
 */

require_once __DIR__ . '/../src/Utils/ProductListFilters.php';

$fallos = [];
$total = 0;
$chk = function (string $desc, bool $ok, $obtenido = null) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos[] = $desc . ($obtenido === null ? '' : ' -> ' . json_encode($obtenido, JSON_UNESCAPED_UNICODE));
    }
};
/** Un valor como texto, para la descripcion de una prueba. */
$txt = static fn ($v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
$desde = static fn (array $get): array => ProductListFilters::desdeQuery($get);

// ===========================================================================
// Parte 1 — pura
// ===========================================================================

// --- La clase es pura: sin base de datos, sin sesion, solo metodos estaticos ----------------------------------------
$refl = new ReflectionClass('ProductListFilters');
$publicos = array_map(static fn (ReflectionMethod $m): string => $m->getName(), $refl->getMethods(ReflectionMethod::IS_PUBLIC));
sort($publicos);
$chk('ProductListFilters es final', $refl->isFinal());
$chk('solo cuatro metodos publicos, todos estaticos', $publicos === ['condiciones', 'desdeQuery', 'hayParametros', 'orden']
    && array_filter($refl->getMethods(ReflectionMethod::IS_PUBLIC), static fn (ReflectionMethod $m): bool => !$m->isStatic()) === [], $publicos);
$fuente = (string) file_get_contents(__DIR__ . '/../src/Utils/ProductListFilters.php');
$chk('no toca la base ni la sesion ni la peticion (el archivo no las nombra)',
    preg_match('/\$_(GET|POST|SESSION|SERVER|REQUEST|COOKIE)\b|\bPDO\b|\bDatabase\b|session_|\b(require|include)(_once)?\b/', $fuente) === 0);
$chk('...y tras usarla no hay sesion abierta ni la clase Database cargada',
    (!function_exists('session_status') || session_status() === PHP_SESSION_NONE) && !class_exists('Database', false));

// --- Valores por omision y normalizacion ----------------------------------------------------------------------------
$d = ['activo' => null, 'tipo' => [], 'existencia' => [], 'falta' => [], 'warehouse_id' => null, 'sort' => null, 'dir' => 'asc', 'lista' => 1];
$chk('PARAMETROS: las ocho claves del listado, en este orden',
    ProductListFilters::PARAMETROS === ['activo', 'tipo', 'existencia', 'falta', 'warehouse_id', 'sort', 'dir', 'lista']);
$chk('sin parametros: todo en su valor por omision', ProductListFilters::desdeQuery([]) === $d);
$chk('normaliza: orden canonico, sin repetidos, dir en minusculas',
    ProductListFilters::desdeQuery(['activo' => '1', 'tipo' => 'servicio,bien,bien', 'existencia' => 'sin_control,agotado', 'falta' => 'costo,sku', 'warehouse_id' => '3', 'sort' => 'precio', 'dir' => 'DESC', 'lista' => '2'])
    === ['activo' => 1, 'tipo' => ['bien', 'servicio'], 'existencia' => ['agotado', 'sin_control'], 'falta' => ['sku', 'costo'], 'warehouse_id' => 3, 'sort' => 'precio', 'dir' => 'desc', 'lista' => 2]);
$chk('orden canonico completo: las listas salen en el orden de la pantalla, vengan como vengan',
    $desde(['tipo' => 'servicio,bien', 'existencia' => 'sin_control,disponible,bajo,agotado', 'falta' => 'costo,categoria,sku'])
    === array_merge($d, ['tipo' => ['bien', 'servicio'], 'existencia' => ['agotado', 'bajo', 'disponible', 'sin_control'], 'falta' => ['sku', 'categoria', 'costo']]));

// Cada fila: [lo que llega en la URL, lo que el servidor entiende]. Lo que no entiende se ignora (queda el valor por omision).
$valores = [
    'activo' => [
        ['1', 1], ['0', 0],
        ['abc', null], ['2', null], [['1'], null],
        ['', null], ['-1', null], ['01', null], ['1.0', null], [' 1', null], ["1\n", null], ['true', null], ['1 OR 1=1', null],
    ],
    'tipo' => [
        ['bien', ['bien']], ['servicio', ['servicio']], ['bien,servicio', ['bien', 'servicio']], ['servicio,bien', ['bien', 'servicio']],
        ['servicio,bien,bien', ['bien', 'servicio']], ['x,bien', ['bien']],
        ['x', []], ['', []], [',', []], ['BIEN', []], [' bien', []], ["bien\n", []], ['bien;servicio', []], [['bien'], []],
    ],
    'existencia' => [
        ['agotado', ['agotado']], ['bajo', ['bajo']], ['disponible', ['disponible']], ['sin_control', ['sin_control']],
        ['sin_control,agotado', ['agotado', 'sin_control']], ['disponible,bajo,disponible', ['bajo', 'disponible']],
        [['agotado'], []], ["agotado,'; DROP TABLE products;--", ['agotado']],
        ['sin control', []], ['sin-control', []], ['Agotado', []], ['', []], ['agotados', []],
    ],
    'falta' => [
        ['sku', ['sku']], ['categoria', ['categoria']], ['costo', ['costo']], ['costo,sku', ['sku', 'costo']],
        ['costo,categoria,sku,costo', ['sku', 'categoria', 'costo']],
        ['x', []], [['sku'], []], ['categoría', []], ["sku\n", []], ['sku costo', []],
    ],
    'warehouse_id' => [
        ['3', 3], ['1', 1], ['2147483647', 2147483647],
        ['0', null], ['-1', null], ['x', null], ['1.5', null],
        ['', null], ['2147483648', null], ['99999999999999999999', null], ['1e3', null], ['+3', null], [' 3', null], ['03', null], ["3\n", null],
        ['3 OR 1=1', null], [['3'], null],
    ],
    'sort' => [
        ['nombre', 'nombre'], ['precio', 'precio'], ['costo', 'costo'], ['existencia', 'existencia'],
        ['nombre; DROP TABLE products', null], ['NOMBRE', null], [['nombre'], null],
        ['', null], ['id', null], ['stock', null], ['precio_2', null], ['p.nombre', null], ["nombre\n", null], ['nombre,precio', null], ['nombre desc', null],
    ],
    'dir' => [
        ['asc', 'asc'], ['desc', 'desc'], ['ASC', 'asc'], ['DESC', 'desc'], ['Desc', 'desc'],
        ['sideways', 'asc'], ['', 'asc'], [['desc'], 'asc'], ["desc\n", 'asc'], ['desc; DROP TABLE products', 'asc'], ['descendente', 'asc'],
    ],
    'lista' => [
        ['1', 1], ['2', 2], ['3', 3], ['4', 4],
        ['9', 1], ['0', 1], ['x', 1],
        ['5', 1], ['-1', 1], ['', 1], ['2.0', 1], ['02', 1], ["2\n", 1], [['2'], 1],
    ],
];
foreach ($valores as $clave => $casos) {
    foreach ($casos as [$entrada, $esperado]) {
        $obtenido = $desde([$clave => $entrada])[$clave];
        $chk("{$clave} = " . $txt($entrada) . ' se entiende como ' . $txt($esperado), $obtenido === $esperado, ['obtenido' => $obtenido]);
    }
}
$chk('un entero ya numerico se entiende igual que su texto (activo, warehouse_id, lista)',
    $desde(['activo' => 0, 'warehouse_id' => 2, 'lista' => 3]) === array_merge($d, ['activo' => 0, 'warehouse_id' => 2, 'lista' => 3]));
$chk('...pero un booleano, un decimal o null no se entienden', $desde(['activo' => true, 'warehouse_id' => 2.0, 'lista' => null, 'sort' => null]) === $d);
$chk('las claves que no son del listado (page, pageSize, query, category_id, id...) no cambian nada',
    $desde(['page' => '2', 'pageSize' => '50', 'query' => 'gaza', 'category_id' => '1', 'id' => '5', 'x' => 'y']) === $d);
$hostilTodo = [
    'activo' => '1; DROP TABLE products;--', 'tipo' => ['bien'], 'existencia' => ['agotado'], 'falta' => "'; DROP TABLE products;--",
    'warehouse_id' => '1 OR 1=1', 'sort' => 'nombre; DROP TABLE products', 'dir' => 'sideways', 'lista' => '9',
];
$chk('todo basura a la vez: queda el valor por omision de cada parametro', $desde($hostilTodo) === $d, $desde($hostilTodo));
$chk('siempre salen las ocho claves, en el orden de PARAMETROS', array_keys($desde($hostilTodo)) === ProductListFilters::PARAMETROS
    && array_keys($desde([])) === ProductListFilters::PARAMETROS);

// --- hayParametros --------------------------------------------------------------------------------------------------
$chk('hayParametros: sin nada, no', ProductListFilters::hayParametros([]) === false);
$chk('hayParametros: page y pageSize no son parametros del listado', ProductListFilters::hayParametros(['page' => '1', 'pageSize' => '10']) === false);
$chk('hayParametros: query y category_id tampoco (son del listado de siempre)', ProductListFilters::hayParametros(['query' => 'x', 'category_id' => '1']) === false);
$chk('hayParametros: sort=precio si', ProductListFilters::hayParametros(['sort' => 'precio']) === true);
$chk('hayParametros: activo=0 si (el cero tambien cuenta)', ProductListFilters::hayParametros(['activo' => '0']) === true);
foreach (ProductListFilters::PARAMETROS as $clave) {
    $chk("hayParametros: {$clave} solo, si", ProductListFilters::hayParametros([$clave => '1']) === true);
}
$chk('hayParametros: una clave presente cuenta aunque su valor sea basura o este vacio',
    ProductListFilters::hayParametros(['activo' => '']) === true && ProductListFilters::hayParametros(['tipo' => ['x']]) === true);
$chk('hayParametros: junto a page y pageSize, si', ProductListFilters::hayParametros(['page' => '1', 'pageSize' => '10', 'dir' => 'desc']) === true);

// --- condiciones: el texto exacto de cada una -----------------------------------------------------------------------
$cond = static fn (array $cambios, bool $estricto = false): array => ProductListFilters::condiciones(array_merge($d, $cambios), $estricto);
$modo = static fn (bool $estricto): string => $estricto ? 'interruptor encendido' : 'interruptor apagado';

foreach ([false, true] as $estricto) {
    $chk('sin filtros no hay condiciones ni parametros (' . $modo($estricto) . ')', $cond([], $estricto) === [[], []]);
    $chk('sort, dir y lista no son filtros: no agregan condiciones (' . $modo($estricto) . ')',
        $cond(['sort' => 'precio', 'dir' => 'desc', 'lista' => 3], $estricto) === [[], []]);
}
$chk('activo 1', $cond(['activo' => 1]) === [['p.activo = :f_activo'], [':f_activo' => 1]]);
$chk('activo 0', $cond(['activo' => 0]) === [['p.activo = :f_activo'], [':f_activo' => 0]]);
$chk('warehouse_id 3', $cond(['warehouse_id' => 3]) === [['p.warehouse_id = :f_warehouse'], [':f_warehouse' => 3]]);
$chk('tipo bien', $cond(['tipo' => ['bien']]) === [['p.indicador_bien_servicio = 1'], []]);
$chk('tipo servicio', $cond(['tipo' => ['servicio']]) === [['p.indicador_bien_servicio = 2'], []]);
$chk('tipo bien y servicio: sin condicion', $cond(['tipo' => ['bien', 'servicio']]) === [[], []]);

$chk('falta sku: nulo o vacio', $cond(['falta' => ['sku']]) === [["((p.sku IS NULL OR p.sku = ''))"], []]);
$chk('falta categoria: sin categoria', $cond(['falta' => ['categoria']]) === [['(p.category_id IS NULL)'], []]);
$chk('falta costo: nulo o cero', $cond(['falta' => ['costo']]) === [['((p.costo IS NULL OR p.costo = 0))'], []]);
$chk('falta sku y costo: un solo grupo con OR',
    $cond(['falta' => ['sku', 'costo']]) === [["((p.sku IS NULL OR p.sku = '') OR (p.costo IS NULL OR p.costo = 0))"], []]);
$chk('falta los tres: un solo grupo con OR, en el orden sku, categoria, costo',
    $cond(['falta' => ['sku', 'categoria', 'costo']]) === [["((p.sku IS NULL OR p.sku = '') OR p.category_id IS NULL OR (p.costo IS NULL OR p.costo = 0))"], []]);

$agotadoApagado = 'p.stock <= 0';
$agotadoEncendido = '(p.stock <= 0 OR (p.stock IS NULL AND p.indicador_bien_servicio <> 2))';
$bajo = '(p.stock > 0 AND p.stock_minimo IS NOT NULL AND p.stock <= p.stock_minimo)';
$disponible = '(p.stock > 0 AND (p.stock_minimo IS NULL OR p.stock > p.stock_minimo))';
$sinControlApagado = 'p.stock IS NULL';
$sinControlEncendido = '(p.stock IS NULL AND p.indicador_bien_servicio = 2)';

$chk('existencia agotado, interruptor apagado', $cond(['existencia' => ['agotado']], false) === [['(p.stock <= 0)'], []]);
$chk('existencia agotado, interruptor encendido: un Bien sin dato cuenta como agotado',
    $cond(['existencia' => ['agotado']], true) === [['((p.stock <= 0 OR (p.stock IS NULL AND p.indicador_bien_servicio <> 2)))'], []]);
$chk('existencia bajo (igual con el interruptor apagado y encendido)',
    $cond(['existencia' => ['bajo']], false) === [['((p.stock > 0 AND p.stock_minimo IS NOT NULL AND p.stock <= p.stock_minimo))'], []]
    && $cond(['existencia' => ['bajo']], true) === [['((p.stock > 0 AND p.stock_minimo IS NOT NULL AND p.stock <= p.stock_minimo))'], []]);
$chk('existencia disponible (igual con el interruptor apagado y encendido)',
    $cond(['existencia' => ['disponible']], false) === [['((p.stock > 0 AND (p.stock_minimo IS NULL OR p.stock > p.stock_minimo)))'], []]
    && $cond(['existencia' => ['disponible']], true) === [['((p.stock > 0 AND (p.stock_minimo IS NULL OR p.stock > p.stock_minimo)))'], []]);
$chk('existencia sin_control, interruptor apagado: todo lo que no tiene dato', $cond(['existencia' => ['sin_control']], false) === [['(p.stock IS NULL)'], []]);
$chk('existencia sin_control, interruptor encendido: solo un Servicio sin dato',
    $cond(['existencia' => ['sin_control']], true) === [['((p.stock IS NULL AND p.indicador_bien_servicio = 2))'], []]);
$chk('existencia agotado y bajo (apagado): un solo grupo con OR',
    $cond(['existencia' => ['agotado', 'bajo']], false) === [["({$agotadoApagado} OR {$bajo})"], []]);
$chk('existencia los cuatro (encendido): un solo grupo con OR, en el orden agotado, bajo, disponible, sin_control',
    $cond(['existencia' => ['agotado', 'bajo', 'disponible', 'sin_control']], true)
    === [["({$agotadoEncendido} OR {$bajo} OR {$disponible} OR {$sinControlEncendido})"], []]);
$chk('existencia disponible y sin_control (apagado)',
    $cond(['existencia' => ['disponible', 'sin_control']], false) === [["({$disponible} OR {$sinControlApagado})"], []]);

[$juntas, $juntasParametros] = $cond(['activo' => 1, 'warehouse_id' => 2, 'tipo' => ['bien'], 'falta' => ['sku'], 'existencia' => ['agotado']], false);
$chk('todos los filtros a la vez: cinco condiciones, una por clase, para unir con AND',
    count($juntas) === 5 && count(array_unique($juntas)) === 5
    && !array_diff(['p.activo = :f_activo', 'p.warehouse_id = :f_warehouse', 'p.indicador_bien_servicio = 1', "((p.sku IS NULL OR p.sku = ''))", '(p.stock <= 0)'], $juntas), $juntas);
$chk('...y los dos parametros enlazados, enteros', $juntasParametros === [':f_activo' => 1, ':f_warehouse' => 2], $juntasParametros);
[$juntasDesde, $juntasDesdeParametros] = ProductListFilters::condiciones($desde(['tipo' => 'servicio', 'existencia' => 'sin_control']), true);
sort($juntasDesde);
$chk('las condiciones salen iguales pasando por desdeQuery (tipo=servicio y existencia=sin_control, interruptor encendido)',
    $juntasDesde === ['((p.stock IS NULL AND p.indicador_bien_servicio = 2))', 'p.indicador_bien_servicio = 2'] && $juntasDesdeParametros === [], $juntasDesde);

// --- orden: el texto exacto de cada ORDER BY ------------------------------------------------------------------------
$ord = static fn (array $cambios, bool $estricto = false): string => ProductListFilters::orden(array_merge($d, $cambios), $estricto);
$stockVisto = 'COALESCE(p.stock, CASE WHEN p.indicador_bien_servicio <> 2 THEN 0 END)';
$ordenes = [
    // [cambios sobre los valores por omision, interruptor, el ORDER BY completo]
    [[], false, 'ORDER BY p.id DESC'],
    [[], true, 'ORDER BY p.id DESC'],
    [['dir' => 'desc'], false, 'ORDER BY p.id DESC'],
    [['lista' => 3], true, 'ORDER BY p.id DESC'],
    [['sort' => 'nombre'], false, 'ORDER BY p.nombre ASC, p.id DESC'],
    [['sort' => 'nombre', 'dir' => 'desc'], false, 'ORDER BY p.nombre DESC, p.id DESC'],
    [['sort' => 'costo', 'dir' => 'desc'], false, 'ORDER BY (p.costo IS NULL), p.costo DESC, p.id DESC'],
    [['sort' => 'costo'], true, 'ORDER BY (p.costo IS NULL), p.costo ASC, p.id DESC'],
    [['sort' => 'precio'], false, 'ORDER BY (NULLIF(p.precio, 0) IS NULL), NULLIF(p.precio, 0) ASC, p.id DESC'],
    [['sort' => 'precio', 'dir' => 'desc'], true, 'ORDER BY (NULLIF(p.precio, 0) IS NULL), NULLIF(p.precio, 0) DESC, p.id DESC'],
    [['sort' => 'precio', 'lista' => 2], false, 'ORDER BY (NULLIF(p.precio_2, 0) IS NULL), NULLIF(p.precio_2, 0) ASC, p.id DESC'],
    [['sort' => 'precio', 'lista' => 3, 'dir' => 'desc'], false, 'ORDER BY (NULLIF(p.precio_3, 0) IS NULL), NULLIF(p.precio_3, 0) DESC, p.id DESC'],
    [['sort' => 'precio', 'lista' => 4], true, 'ORDER BY (NULLIF(p.precio_4, 0) IS NULL), NULLIF(p.precio_4, 0) ASC, p.id DESC'],
    [['sort' => 'existencia'], false, 'ORDER BY (p.stock IS NULL), p.stock ASC, p.id DESC'],
    [['sort' => 'existencia', 'dir' => 'desc'], false, 'ORDER BY (p.stock IS NULL), p.stock DESC, p.id DESC'],
    [['sort' => 'existencia'], true, "ORDER BY ({$stockVisto} IS NULL), {$stockVisto} ASC, p.id DESC"],
    [['sort' => 'existencia', 'dir' => 'desc'], true, "ORDER BY ({$stockVisto} IS NULL), {$stockVisto} DESC, p.id DESC"],
];
foreach ($ordenes as [$cambios, $estricto, $texto]) {
    $obtenido = $ord($cambios, $estricto);
    $chk('orden ' . $txt($cambios) . ' (' . $modo($estricto) . ')', $obtenido === $texto, $obtenido);
}
// sort=precio en las cuatro listas es lo mismo: NULL y 0 son "sin precio" en todas (NULLIF los junta) y el ORDER BY solo cambia de columna.
foreach ([1 => 'p.precio', 2 => 'p.precio_2', 3 => 'p.precio_3', 4 => 'p.precio_4'] as $lista => $columna) {
    foreach (['asc' => 'ASC', 'desc' => 'DESC'] as $dir => $sentido) {
        $obtenido = $ord(['sort' => 'precio', 'lista' => $lista, 'dir' => $dir]);
        $chk("precio lista {$lista} {$dir}: NULL y 0 son lo mismo (NULLIF) y van al final, igual que en las otras tres listas",
            $obtenido === "ORDER BY (NULLIF({$columna}, 0) IS NULL), NULLIF({$columna}, 0) {$sentido}, p.id DESC", $obtenido);
    }
}
$chk('solo existencia depende del interruptor: nombre, costo y precio dan el mismo texto con el interruptor apagado y encendido',
    $ord(['sort' => 'nombre'], false) === $ord(['sort' => 'nombre'], true)
    && $ord(['sort' => 'costo', 'dir' => 'desc'], false) === $ord(['sort' => 'costo', 'dir' => 'desc'], true)
    && $ord(['sort' => 'precio', 'lista' => 2], false) === $ord(['sort' => 'precio', 'lista' => 2], true));
$chk('solo precio mira la lista: nombre, costo y existencia no cambian con ella',
    $ord(['sort' => 'nombre', 'lista' => 4]) === $ord(['sort' => 'nombre'])
    && $ord(['sort' => 'costo', 'lista' => 2]) === $ord(['sort' => 'costo'])
    && $ord(['sort' => 'existencia', 'lista' => 3], true) === $ord(['sort' => 'existencia'], true));
$chk('el desempate es siempre el id descendente: ningun orden lo omite',
    count(array_filter($ordenes, static fn (array $o): bool => !str_ends_with($o[2], 'p.id DESC'))) === 0);

// --- Funciones totales: un arreglo a medias o con basura tampoco mete texto de afuera -------------------------------
$chk('condiciones y orden sobre un arreglo vacio: los valores por omision',
    ProductListFilters::condiciones([], false) === [[], []] && ProductListFilters::condiciones([], true) === [[], []]
    && ProductListFilters::orden([], false) === 'ORDER BY p.id DESC');
$sucio = [
    'activo' => '1; DROP TABLE products;--', 'warehouse_id' => '3 OR 1=1', 'tipo' => ['bien" OR 1=1', ['x']], 'existencia' => ["agotado'--", 7, null],
    'falta' => [['sku'], "sku'; DROP"], 'sort' => 'nombre; DROP TABLE products', 'dir' => 'desc; --', 'lista' => '1; DROP',
];
$chk('un $f que no salio de desdeQuery (basura en todos los campos): sin condiciones y con el orden por omision',
    ProductListFilters::condiciones($sucio, true) === [[], []] && ProductListFilters::condiciones($sucio, false) === [[], []]
    && ProductListFilters::orden($sucio, true) === 'ORDER BY p.id DESC');
$chk('...con sort=precio y la lista o el sentido en basura, el texto sigue siendo uno de los fijos',
    ProductListFilters::orden(['sort' => 'precio', 'dir' => 'desc; DROP', 'lista' => '3; DROP'], false) === 'ORDER BY (NULLIF(p.precio, 0) IS NULL), NULLIF(p.precio, 0) ASC, p.id DESC'
    && ProductListFilters::orden(['sort' => 'precio', 'dir' => 'desc', 'lista' => [3]], false) === 'ORDER BY (NULLIF(p.precio, 0) IS NULL), NULLIF(p.precio, 0) DESC, p.id DESC');

// --- Basura: nada de la URL llega al SQL (Review Focus 2) -----------------------------------------------------------
$basuras = [
    "'; DROP TABLE products;--", '" OR 1=1 --', 'bien) OR (1=1', "agotado\n; DELETE FROM products", '%27%3B', '1; SELECT SLEEP(5)', '/*', '${x}', "\0", str_repeat(',', 500),
];
foreach ($basuras as $basura) {
    $f = $desde(array_fill_keys(ProductListFilters::PARAMETROS, $basura));
    $chk('basura en los ocho parametros (' . $txt($basura) . '): todo queda por omision', $f === $d, $f);
    foreach ([false, true] as $estricto) {
        $chk('...y no se genera ninguna condicion ni parametro (' . $modo($estricto) . ')', ProductListFilters::condiciones($f, $estricto) === [[], []]);
        $chk('...y el orden es el de siempre (' . $modo($estricto) . ')', ProductListFilters::orden($f, $estricto) === 'ORDER BY p.id DESC');
    }
}
$mezcla = $desde(['tipo' => "servicio,'; DROP TABLE products;--", 'falta' => 'costo,x" OR 1=1', 'existencia' => "bajo,agotado,') OR ('1'='1",
    'sort' => 'precio', 'dir' => 'DESC; DROP', 'lista' => '2', 'warehouse_id' => '7;DROP', 'activo' => '0 OR 1=1']);
$chk('lo valido mezclado con basura se conserva y la basura se descarta',
    $mezcla === array_merge($d, ['tipo' => ['servicio'], 'falta' => ['costo'], 'existencia' => ['agotado', 'bajo'], 'sort' => 'precio', 'dir' => 'asc', 'lista' => 2]), $mezcla);
[$cMezcla, $pMezcla] = ProductListFilters::condiciones($mezcla, true);
$sqlMezcla = implode(' | ', $cMezcla) . ' | ' . ProductListFilters::orden($mezcla, true) . ' | ' . implode(' ', array_keys($pMezcla));
$chk('...y en el SQL no entra una letra de la basura (ni DROP, ni 1=1, ni comillas, ni punto y coma)',
    preg_match('/DROP|1=1|[;"\']|--|%|\\\\/', $sqlMezcla) === 0, $sqlMezcla);

// Al azar (siempre los mismos): lo que sale de desdeQuery esta en las listas fijas y el SQL nunca lleva texto de la URL.
mt_srand(20261202);
$piezas = ['bien', 'servicio', 'agotado', 'bajo', 'disponible', 'sin_control', 'sku', 'categoria', 'costo', 'nombre', 'precio', 'existencia', 'asc', 'desc', 'DESC',
    'x', '', ' ', "'", '"', ';', '--', 'DROP TABLE products', '1', '0', '2', '9', '%', "\n", '\\'];
$canonicas = ['tipo' => ['bien', 'servicio'], 'existencia' => ['agotado', 'bajo', 'disponible', 'sin_control'], 'falta' => ['sku', 'categoria', 'costo']];
$malos = [];
for ($i = 0; $i < 400; $i++) {
    $get = [];
    foreach (ProductListFilters::PARAMETROS as $clave) {
        $partes = [];
        for ($j = mt_rand(0, 4); $j > 0; $j--) {
            $partes[] = $piezas[mt_rand(0, count($piezas) - 1)];
        }
        $get[$clave] = implode(mt_rand(0, 3) === 0 ? '' : ',', $partes);
    }
    $f = $desde($get);
    $bien = array_keys($f) === ProductListFilters::PARAMETROS
        && in_array($f['activo'], [null, 0, 1], true)
        && ($f['warehouse_id'] === null || (is_int($f['warehouse_id']) && $f['warehouse_id'] >= 1))
        && ($f['sort'] === null || in_array($f['sort'], ['nombre', 'precio', 'costo', 'existencia'], true))
        && in_array($f['dir'], ['asc', 'desc'], true)
        && in_array($f['lista'], [1, 2, 3, 4], true);
    foreach ($canonicas as $clave => $validas) {
        $bien = $bien && $f[$clave] === array_values(array_intersect($validas, $f[$clave]));
    }
    foreach ([false, true] as $estricto) {
        [$c, $p] = ProductListFilters::condiciones($f, $estricto);
        $sql = implode(' | ', $c) . ' | ' . ProductListFilters::orden($f, $estricto) . ' | ' . implode(' ', array_keys($p));
        $bien = $bien && preg_match('/[;"%\n\\\\]|--|DROP/', $sql) === 0
            && array_diff(array_keys($p), [':f_activo', ':f_warehouse']) === []
            && count(array_filter($p, static fn ($v): bool => !is_int($v))) === 0
            && preg_match('/^ORDER BY /', ProductListFilters::orden($f, $estricto)) === 1;
    }
    if (!$bien) {
        $malos[] = $get;
    }
}
$chk('400 peticiones al azar con pedazos validos y basura: lo entendido esta en las listas fijas y el SQL no lleva texto de la URL',
    $malos === [], array_slice($malos, 0, 2));

// ===========================================================================
// Parte 2 — semantica sobre SQLite en memoria
// ===========================================================================
if (!extension_loaded('pdo_sqlite')) {
    echo "  [SALTA] falta pdo_sqlite (php -d extension=pdo_sqlite tools/test_product_list_filters.php)\n";
} else {
    require_once __DIR__ . '/lib_productos_sqlite.php';

    $pdo = productosSqlite();
    $filas = $pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();
    $idDe = static fn (array $r): int => (int) $r['id'];
    $num = static fn ($v): ?float => $v === null ? null : (float) $v;
    $columna = static fn (PDO $db, string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);

    // Corre un SELECT de ids (parametros enlazados como enteros) y devuelve los ids en el orden en que salieron.
    $ejecuta = static function (PDO $db, string $sql, array $parametros): array {
        $st = $db->prepare($sql);
        foreach ($parametros as $nombre => $valor) {
            $st->bindValue($nombre, $valor, PDO::PARAM_INT);
        }
        $st->execute();
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    };
    // SELECT p.id FROM products p WHERE <condiciones de $f> ORDER BY p.id: los ids que pasan el filtro.
    $idsDe = static function (PDO $db, array $f, bool $estricto) use ($ejecuta): array {
        [$condiciones, $parametros] = ProductListFilters::condiciones($f, $estricto);
        return $ejecuta($db, 'SELECT p.id FROM products p' . ($condiciones ? ' WHERE ' . implode(' AND ', $condiciones) : '') . ' ORDER BY p.id', $parametros);
    };
    // SELECT p.id FROM products p <ORDER BY de $f>: todos los productos, en el orden pedido.
    $idsEnOrden = static fn (PDO $db, array $f, bool $estricto): array
        => $ejecuta($db, 'SELECT p.id FROM products p ' . ProductListFilters::orden($f, $estricto), []);
    // El SELECT completo como lo armara el modelo: las condiciones unidas por AND y el ORDER BY.
    $consulta = static function (PDO $db, array $f, bool $estricto) use ($ejecuta): array {
        [$condiciones, $parametros] = ProductListFilters::condiciones($f, $estricto);
        return $ejecuta($db, 'SELECT p.id FROM products p' . ($condiciones ? ' WHERE ' . implode(' AND ', $condiciones) : '') . ' ' . ProductListFilters::orden($f, $estricto), $parametros);
    };
    // Orden de referencia, calculado en PHP: la clave null va al final en los dos sentidos y a igual clave manda el id descendente.
    $ordenRef = static function (array $rows, callable $clave, bool $desc) use ($idDe): array {
        usort($rows, static function (array $a, array $b) use ($clave, $desc, $idDe): int {
            $ka = $clave($a);
            $kb = $clave($b);
            if ($ka === null || $kb === null) {
                if ($ka !== $kb) {
                    return $ka === null ? 1 : -1;
                }
            } else {
                $cmp = $ka <=> $kb;
                if ($cmp !== 0) {
                    return $desc ? -$cmp : $cmp;
                }
            }
            return $idDe($b) <=> $idDe($a);
        });
        return array_map($idDe, $rows);
    };
    // Los ids (en orden de id) de las filas que cumplen una regla escrita en PHP, sin pasar por SQL.
    $plano = static fn (callable $regla): array => array_map($idDe, array_values(array_filter($filas, $regla)));

    // ---- El fixture mismo (lo comparten otras pruebas) ----
    $chk('fixture: foreign_keys encendido', (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1);
    $chk('fixture: las cuatro tablas', $columna($pdo, "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
        === ['categories', 'inventory_movements', 'products', 'warehouses']);
    $nombresDe = static fn (string $tabla): array => array_column($pdo->query("PRAGMA table_info({$tabla})")->fetchAll(), 'name');
    $chk('fixture: columnas de products, en este orden', $nombresDe('products') === ['id', 'sku', 'nombre', 'descripcion', 'category_id', 'warehouse_id',
        'indicador_bien_servicio', 'indicador_facturacion', 'precio', 'precio_2', 'precio_3', 'precio_4', 'costo', 'unidad_medida', 'stock', 'stock_minimo', 'activo', 'imagen_path']);
    $chk('fixture: columnas de categories, warehouses e inventory_movements',
        $nombresDe('categories') === ['id', 'nombre'] && $nombresDe('warehouses') === ['id', 'nombre'] && $nombresDe('inventory_movements') === ['id', 'product_id']);
    $chk('fixture: 48 productos, ids 1 a 48', array_map($idDe, $filas) === range(1, 48));

    $matriz = [];
    $n = 0;
    foreach ([1, 2] as $bienServicio) {
        foreach ([null, -3, 0, 2, 10, 50] as $stock) {
            foreach ([null, 5] as $minimo) {
                foreach ([1, 0] as $activo) {
                    $matriz[++$n] = [$bienServicio, $stock, $minimo, $activo];
                }
            }
        }
    }
    $real = [];
    foreach ($filas as $r) {
        $real[$idDe($r)] = [(int) $r['indicador_bien_servicio'], $r['stock'] === null ? null : (int) $r['stock'],
            $r['stock_minimo'] === null ? null : (int) $r['stock_minimo'], (int) $r['activo']];
    }
    $chk('fixture: la matriz indicador_bien_servicio x stock x stock_minimo x activo, en ese orden de anidacion', $real === $matriz);
    $chk('fixture: id 1 = Bien sin stock ni minimo, activo; id 2 = igual pero inactivo; id 3 = igual con minimo 5',
        $real[1] === [1, null, null, 1] && $real[2] === [1, null, null, 0] && $real[3] === [1, null, 5, 1]);
    $chk('fixture: id 5 = Bien con stock -3; id 24 = Bien con 50 y minimo 5, inactivo; id 25 = el primer Servicio, sin stock; id 48 = el ultimo',
        $real[5] === [1, -3, null, 1] && $real[24] === [1, 50, 5, 0] && $real[25] === [2, null, null, 1] && $real[48] === [2, 50, 5, 0]);

    // Las filas que NO cumplen la regla (vacio = todas la cumplen), para que el mensaje de un fallo muestre la primera.
    $malas = static fn (callable $regla): array => array_values(array_filter($filas, static fn (array $r): bool => !$regla($idDe($r), $r)));
    $primera = static fn (array $rows): ?array => $rows[0] ?? null;
    $m = $malas(static fn (int $id, array $r): bool => (float) $r['precio'] === (float) (10 * (1 + $id % 4)));
    $chk('fixture: precio = 10 * (1 + id % 4), con empates', $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => $id % 3 === 0
        ? $r['precio_2'] === null
        : ($r['precio_2'] !== null && (float) $r['precio_2'] === ($id % 3 === 1 ? 0.0 : (float) (5 * $id))));
    $chk('fixture: precio_2 = NULL si id % 3 = 0, 0 si id % 3 = 1, si no 5 * id', $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => $r['costo'] !== null && (float) $r['costo'] === ($id % 5 === 0 ? 0.0 : (float) $id));
    $chk('fixture: costo = 0 si id % 5 = 0, si no id', $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => $id % 4 === 0 ? $r['sku'] === null : ($id % 4 === 1 ? $r['sku'] === '' : $r['sku'] === 'SKU' . $id));
    $chk("fixture: sku = NULL si id % 4 = 0, '' si id % 4 = 1, si no 'SKU' || id", $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => $id % 2 === 0
        ? $r['category_id'] === null
        : ($r['category_id'] !== null && (int) $r['category_id'] === ($id % 4 === 1 ? 1 : 2)));
    $chk('fixture: category_id = NULL si id es par, 1 si id % 4 = 1, 2 si id % 4 = 3', $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => (int) $r['warehouse_id'] === 1 + $id % 2);
    $chk('fixture: warehouse_id = 1 + id % 2', $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => $r['nombre'] === ($id % 6 === 0 ? 'Gaza ' : 'Producto ') . $id);
    $chk("fixture: nombre = 'Producto ' || id, o 'Gaza ' || id si id % 6 = 0", $m === [], $primera($m));
    $m = $malas(static fn (int $id, array $r): bool => $id === 4 ? $r['imagen_path'] === 'public/uploads/productos/4.jpg' : $r['imagen_path'] === null);
    $chk('fixture: imagen_path = NULL salvo el id 4 (public/uploads/productos/4.jpg)', $m === [], $primera($m));
    $chk("fixture: doce skus NULL, doce '' y 24 con valor (sin UNIQUE: el esquema real tendria un solo '')",
        (int) $pdo->query('SELECT COUNT(*) FROM products WHERE sku IS NULL')->fetchColumn() === 12
        && (int) $pdo->query("SELECT COUNT(*) FROM products WHERE sku = ''")->fetchColumn() === 12
        && (int) $pdo->query("SELECT COUNT(*) FROM products WHERE sku LIKE 'SKU%'")->fetchColumn() === 24);
    $chk('fixture: categories 1 y 2, warehouses 1 y 2',
        array_map('intval', $columna($pdo, 'SELECT id FROM categories ORDER BY id')) === [1, 2]
        && array_map('intval', $columna($pdo, 'SELECT id FROM warehouses ORDER BY id')) === [1, 2]);
    $chk('fixture: un solo movimiento de inventario, del producto 3', array_map('intval', $columna($pdo, 'SELECT product_id FROM inventory_movements')) === [3]);

    $otra = productosSqlite();
    $errorFk = null;
    try {
        $otra->exec('DELETE FROM products WHERE id = 3');
    } catch (PDOException $e) {
        $errorFk = $e->getMessage();
    }
    $chk('fixture: borrar el producto 3 (tiene un movimiento) falla por la llave foranea, como en MySQL', is_string($errorFk) && stripos($errorFk, 'FOREIGN KEY') !== false, $errorFk);
    $chk('fixture: borrar el producto 4 (sin movimientos) si se puede', $otra->exec('DELETE FROM products WHERE id = 4') === 1);
    $chk('fixture: cada productosSqlite() es una base nueva (lo que se borra en una no falta en la otra)',
        (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 48 && (int) $otra->query('SELECT COUNT(*) FROM products')->fetchColumn() === 47);

    // ---- Existencia: los mismos ids que la pantalla (Review Focus 1) ----
    // La regla de la pantalla (estadoExistencia + armarProducto): con el interruptor encendido, un Bien sin dato se ve como 0.
    $clasifica = function (?float $stock, ?float $min, bool $servicio, bool $estricto): string {
        $visto = ($estricto && !$servicio && $stock === null) ? 0.0 : $stock;
        if ($visto === null) {
            return 'sin_control';
        }
        if ($visto <= 0) {
            return 'agotado';
        }
        if ($min !== null && $visto <= $min) {
            return 'bajo';
        }
        return 'disponible';
    };
    // Cuantos productos cae en cada valor, contados a mano (no salen de $clasifica). Indice 0 = interruptor apagado, 1 = encendido.
    $cuantos = [
        0 => ['agotado' => 16, 'bajo' => 4, 'disponible' => 20, 'sin_control' => 8],
        1 => ['agotado' => 20, 'bajo' => 4, 'disponible' => 20, 'sin_control' => 4],
    ];
    $valoresExistencia = ['agotado', 'bajo', 'disponible', 'sin_control'];
    foreach ([false, true] as $estricto) {
        $porValor = ['agotado' => [], 'bajo' => [], 'disponible' => [], 'sin_control' => []];
        foreach ($filas as $r) {
            $porValor[$clasifica($num($r['stock']), $num($r['stock_minimo']), (int) $r['indicador_bien_servicio'] === 2, $estricto)][] = $idDe($r);
        }
        foreach ($porValor as $valor => $esperados) {
            $obtenidos = $idsDe($pdo, array_merge($d, ['existencia' => [$valor]]), $estricto);
            $chk("existencia={$valor} ({$modo($estricto)}): los mismos ids que la pantalla", $obtenidos === $esperados, $obtenidos);
            $chk("existencia={$valor} ({$modo($estricto)}): " . $cuantos[(int) $estricto][$valor] . ' productos',
                count($obtenidos) === $cuantos[(int) $estricto][$valor], count($obtenidos));
        }
        $chk("existencia ({$modo($estricto)}): la pantalla reparte los 48 productos sin dejar ni repetir ninguno",
            array_sum(array_map('count', $porValor)) === 48 && count(array_unique(array_merge(...array_values($porValor)))) === 48);
        for ($mascara = 1; $mascara < 16; $mascara++) {
            $elegidos = [];
            foreach ($valoresExistencia as $i => $valor) {
                if (($mascara & (1 << $i)) !== 0) {
                    $elegidos[] = $valor;
                }
            }
            $union = array_merge(...array_map(static fn (string $v): array => $porValor[$v], $elegidos));
            sort($union);
            $obtenidos = $idsDe($pdo, array_merge($d, ['existencia' => $elegidos]), $estricto);
            $chk('existencia=' . implode(',', $elegidos) . " ({$modo($estricto)}): la union de los ids de cada valor", $obtenidos === $union, $obtenidos);
        }
    }
    // Sin $clasifica de por medio: un producto con stock NULL como Bien y como Servicio, con el interruptor apagado y encendido.
    $bienNulo = [1, 2, 3, 4];
    $servicioNulo = [25, 26, 27, 28];
    $enEstado = static fn (string $valor, string $tipo, bool $estricto): array => $idsDe($pdo, array_merge($d, ['existencia' => [$valor], 'tipo' => [$tipo]]), $estricto);
    $chk('Bien sin stock, interruptor apagado: sin_control y no agotado',
        $enEstado('sin_control', 'bien', false) === $bienNulo && $enEstado('agotado', 'bien', false) === range(5, 12));
    $chk('Bien sin stock, interruptor encendido: agotado (la pantalla lo ve en 0) y no sin_control',
        $enEstado('agotado', 'bien', true) === range(1, 12) && $enEstado('sin_control', 'bien', true) === []);
    $chk('Servicio sin stock, interruptor apagado: sin_control y no agotado',
        $enEstado('sin_control', 'servicio', false) === $servicioNulo && $enEstado('agotado', 'servicio', false) === range(29, 36));
    $chk('Servicio sin stock, interruptor encendido: sigue siendo sin_control, nunca agotado',
        $enEstado('sin_control', 'servicio', true) === $servicioNulo && $enEstado('agotado', 'servicio', true) === range(29, 36));
    $chk('Bien sin stock: ni bajo ni disponible, con el interruptor apagado ni encendido',
        $enEstado('bajo', 'bien', false) === [15, 16] && $enEstado('bajo', 'bien', true) === [15, 16]
        && array_intersect($bienNulo, $enEstado('disponible', 'bien', false)) === [] && array_intersect($bienNulo, $enEstado('disponible', 'bien', true)) === []);

    // ---- Existencia en el limite del minimo (Review Focus 1) ----
    // Los 48 productos no tienen ni uno con stock igual a su minimo, con minimo 0 o con stock fraccionario. Sin ellos,
    // `<=` y `<` (Bajo) o `>` y `>=` (Disponible) devuelven los mismos ids: nada de lo de arriba los distingue, y solo
    // los textos exactos de la parte 1 guardan ese limite. Aqui, una base nueva con esos productos de mas (ids 49 en
    // adelante), cada uno como Bien y como Servicio, y con el estado de cada uno escrito a mano: la pantalla dice Bajo
    // con stock <= minimo, y Agotado se mira antes que Bajo. Los nuevos traen stock, asi que el interruptor no cambia a
    // ninguno de ellos (a los 48 de la base si); se prueba igual con los dos.
    $limites = [
        ['stock' => 5, 'minimo' => 5, 'estado' => 'bajo', 'porQue' => 'stock igual al minimo'],
        ['stock' => 5, 'minimo' => 0, 'estado' => 'disponible', 'porQue' => 'minimo 0 y hay stock'],
        ['stock' => 0.5, 'minimo' => null, 'estado' => 'disponible', 'porQue' => 'media unidad sin minimo'],
        ['stock' => 0.5, 'minimo' => 1, 'estado' => 'bajo', 'porQue' => 'media unidad bajo el minimo'],
        ['stock' => 5.5, 'minimo' => 5, 'estado' => 'disponible', 'porQue' => 'media unidad sobre el minimo'],
        ['stock' => 0, 'minimo' => 0, 'estado' => 'agotado', 'porQue' => 'stock 0 igual al minimo 0: Agotado se mira antes que Bajo'],
    ];
    $enLimite = [];
    $idLimite = 48;
    foreach ([1, 2] as $tipoLimite) {
        foreach ($limites as $l) {
            $enLimite[++$idLimite] = $l + ['tipo' => $tipoLimite];
        }
    }
    $nombreTipo = [1 => 'Bien', 2 => 'Servicio'];
    $conLimite = productosSqlite();
    $siembra = $conLimite->prepare('INSERT INTO products (id, nombre, warehouse_id, indicador_bien_servicio, stock, stock_minimo)
        VALUES (:id, :nombre, 1, :tipo, :stock, :minimo)');
    foreach ($enLimite as $id => $l) {
        $siembra->execute([':id' => $id, ':nombre' => 'Limite ' . $id, ':tipo' => $l['tipo'], ':stock' => $l['stock'], ':minimo' => $l['minimo']]);
    }
    $filasLimite = $conLimite->query('SELECT * FROM products ORDER BY id')->fetchAll();
    $totalLimite = count($filasLimite);
    $chk('limite: la base nueva trae los 48 productos de siempre y ' . count($enLimite) . ' de mas, ids 1 a ' . (48 + count($enLimite)),
        array_map($idDe, $filasLimite) === range(1, 48 + count($enLimite)));
    $leidos = [];
    foreach ($filasLimite as $r) {
        if ($idDe($r) > 48) {
            $leidos[$idDe($r)] = [(int) $r['indicador_bien_servicio'], $num($r['stock']), $num($r['stock_minimo'])];
        }
    }
    $sembrados = array_map(static fn (array $l): array => [$l['tipo'], (float) $l['stock'], $l['minimo'] === null ? null : (float) $l['minimo']], $enLimite);
    $chk('limite: la columna guarda stock y minimo tal cual (0.5 sigue siendo 0.5 y el minimo 0 no pasa a NULL)', $leidos === $sembrados, $leidos);
    // Los de la base (16/4/20/8 con el interruptor apagado, 20/4/20/4 encendido) mas los 12 del limite: 2 Agotados, 4 Bajos, 6 Disponibles.
    $cuantosLimite = [
        0 => ['agotado' => 18, 'bajo' => 8, 'disponible' => 26, 'sin_control' => 8],
        1 => ['agotado' => 22, 'bajo' => 8, 'disponible' => 26, 'sin_control' => 4],
    ];
    foreach ([false, true] as $estricto) {
        $enValor = [];
        foreach ($valoresExistencia as $valor) {
            $enValor[$valor] = $idsDe($conLimite, array_merge($d, ['existencia' => [$valor]]), $estricto);
        }
        // A mano, sin $clasifica: en que valor del filtro cae cada producto del limite (uno solo, el de la tabla de arriba).
        foreach ($enLimite as $id => $l) {
            $cae = array_keys(array_filter($enValor, static fn (array $ids): bool => in_array($id, $ids, true)));
            $chk('limite: ' . $nombreTipo[$l['tipo']] . " {$id} con stock " . $txt($l['stock']) . ' y minimo ' . $txt($l['minimo']) . " ({$modo($estricto)}): cae en {$l['estado']} y solo ahi ({$l['porQue']})",
                $cae === [$l['estado']], $cae);
        }
        // Tampoco sin $clasifica: los cuatro valores no se pisan ni dejan a nadie fuera (con `>=` en Disponible el 5/5 cae en dos; con `<` en Bajo, en ninguno).
        $todos = array_merge(...array_values($enValor));
        $chk("limite ({$modo($estricto)}): los cuatro valores del filtro reparten los {$totalLimite} productos sin dejar ni repetir ninguno",
            count($todos) === $totalLimite && count(array_unique($todos)) === $totalLimite, count($todos));
        // Contra la pantalla (el mismo $clasifica de arriba) y contado a mano.
        $porValorLimite = ['agotado' => [], 'bajo' => [], 'disponible' => [], 'sin_control' => []];
        foreach ($filasLimite as $r) {
            $porValorLimite[$clasifica($num($r['stock']), $num($r['stock_minimo']), (int) $r['indicador_bien_servicio'] === 2, $estricto)][] = $idDe($r);
        }
        foreach ($porValorLimite as $valor => $esperados) {
            $chk("limite: existencia={$valor} ({$modo($estricto)}): los mismos ids que la pantalla", $enValor[$valor] === $esperados, $enValor[$valor]);
            $chk("limite: existencia={$valor} ({$modo($estricto)}): " . $cuantosLimite[(int) $estricto][$valor] . ' productos, contados a mano',
                count($enValor[$valor]) === $cuantosLimite[(int) $estricto][$valor], count($enValor[$valor]));
        }
        // La regla de la pantalla misma, en el borde: si $clasifica y el SQL se equivocaran igual por uno, "los mismos ids" no lo veria; la tabla a mano si.
        $mal = [];
        foreach ($enLimite as $id => $l) {
            $visto = $clasifica((float) $l['stock'], $l['minimo'] === null ? null : (float) $l['minimo'], $l['tipo'] === 2, $estricto);
            if ($visto !== $l['estado']) {
                $mal[$id] = $visto;
            }
        }
        $chk("limite ({$modo($estricto)}): la regla de la pantalla (\$clasifica) da el estado de la tabla a mano en cada producto del limite", $mal === [], $mal);
        for ($mascara = 1; $mascara < 16; $mascara++) {
            $elegidos = array_values(array_filter($valoresExistencia, static fn (int $i): bool => ($mascara & (1 << $i)) !== 0, ARRAY_FILTER_USE_KEY));
            $union = array_merge(...array_map(static fn (string $v): array => $porValorLimite[$v], $elegidos));
            sort($union);
            $obtenidos = $idsDe($conLimite, array_merge($d, ['existencia' => $elegidos]), $estricto);
            $chk('limite: existencia=' . implode(',', $elegidos) . " ({$modo($estricto)}): la union de los ids de cada valor", $obtenidos === $union, $obtenidos);
        }
    }

    // ---- Los demas filtros contra un filtro de PHP sobre las filas sembradas ----
    foreach ([false, true] as $estricto) {
        $si = $modo($estricto);
        $chk("activo=1 ({$si}): los activos", $idsDe($pdo, array_merge($d, ['activo' => 1]), $estricto) === $plano(static fn (array $r): bool => (int) $r['activo'] === 1));
        $chk("activo=0 ({$si}): los inactivos", $idsDe($pdo, array_merge($d, ['activo' => 0]), $estricto) === $plano(static fn (array $r): bool => (int) $r['activo'] === 0));
        $chk("tipo=bien ({$si}): los Bienes", $idsDe($pdo, array_merge($d, ['tipo' => ['bien']]), $estricto) === $plano(static fn (array $r): bool => (int) $r['indicador_bien_servicio'] === 1));
        $chk("tipo=servicio ({$si}): los Servicios", $idsDe($pdo, array_merge($d, ['tipo' => ['servicio']]), $estricto) === $plano(static fn (array $r): bool => (int) $r['indicador_bien_servicio'] === 2));
        $chk("tipo=bien,servicio ({$si}): todos", $idsDe($pdo, array_merge($d, ['tipo' => ['bien', 'servicio']]), $estricto) === range(1, 48));
        foreach ([1, 2, 3] as $almacen) {
            $chk("warehouse_id={$almacen} ({$si})", $idsDe($pdo, array_merge($d, ['warehouse_id' => $almacen]), $estricto) === $plano(static fn (array $r): bool => (int) $r['warehouse_id'] === $almacen));
        }
    }
    $chk('activo=1 son 24 productos y activo=0 otros 24',
        count($idsDe($pdo, array_merge($d, ['activo' => 1]), false)) === 24 && count($idsDe($pdo, array_merge($d, ['activo' => 0]), false)) === 24);
    $chk('tipo=bien son los ids 1 a 24; tipo=servicio, del 25 al 48',
        $idsDe($pdo, array_merge($d, ['tipo' => ['bien']]), false) === range(1, 24) && $idsDe($pdo, array_merge($d, ['tipo' => ['servicio']]), false) === range(25, 48));
    $chk('warehouse_id=1 son los pares; warehouse_id=2, los impares; warehouse_id=3, ninguno',
        $idsDe($pdo, array_merge($d, ['warehouse_id' => 1]), false) === range(2, 48, 2)
        && $idsDe($pdo, array_merge($d, ['warehouse_id' => 2]), false) === range(1, 47, 2)
        && $idsDe($pdo, array_merge($d, ['warehouse_id' => 3]), false) === []);

    // falta: cada valor y todas las combinaciones (la union)
    $reglasFalta = [
        'sku' => static fn (array $r): bool => $r['sku'] === null || $r['sku'] === '',
        'categoria' => static fn (array $r): bool => $r['category_id'] === null,
        'costo' => static fn (array $r): bool => $r['costo'] === null || (float) $r['costo'] === 0.0,
    ];
    $faltaSku = $idsDe($pdo, array_merge($d, ['falta' => ['sku']]), false);
    $chk('falta=sku cuenta el sku NULL (id 4) y el sku vacio (id 1), y no el que tiene valor (id 2)',
        in_array(4, $faltaSku, true) && in_array(1, $faltaSku, true) && !in_array(2, $faltaSku, true), $faltaSku);
    $chk('falta: sku son 24 productos, categoria 24, costo 9 (ids 5, 10, ... 45)',
        count($faltaSku) === 24
        && count($idsDe($pdo, array_merge($d, ['falta' => ['categoria']]), false)) === 24
        && $idsDe($pdo, array_merge($d, ['falta' => ['costo']]), false) === range(5, 45, 5));
    $faltaValores = ['sku', 'categoria', 'costo'];
    for ($mascara = 1; $mascara < 8; $mascara++) {
        $elegidos = [];
        foreach ($faltaValores as $i => $valor) {
            if (($mascara & (1 << $i)) !== 0) {
                $elegidos[] = $valor;
            }
        }
        $esperados = $plano(static function (array $r) use ($elegidos, $reglasFalta): bool {
            foreach ($elegidos as $valor) {
                if ($reglasFalta[$valor]($r)) {
                    return true;
                }
            }
            return false;
        });
        $obtenidos = $idsDe($pdo, array_merge($d, ['falta' => $elegidos]), false);
        $chk('falta=' . implode(',', $elegidos) . ': a los productos les falta alguno de esos datos (union)', $obtenidos === $esperados, $obtenidos);
    }

    // Todos los filtros juntos. En el fixture los ids pares son inactivos, del almacen 1 y sin categoria: por eso activo=0, almacen 1 y falta=categoria.
    foreach ([false, true] as $estricto) {
        $juntos = array_merge($d, ['activo' => 0, 'tipo' => ['bien'], 'existencia' => ['bajo', 'disponible'], 'falta' => ['categoria'], 'warehouse_id' => 1]);
        $esperados = $plano(static fn (array $r): bool => (int) $r['activo'] === 0 && (int) $r['indicador_bien_servicio'] === 1
            && $r['stock'] !== null && (float) $r['stock'] > 0 && $r['category_id'] === null && (int) $r['warehouse_id'] === 1);
        $obtenidos = $idsDe($pdo, $juntos, $estricto);
        $chk('todos los filtros juntos (' . $modo($estricto) . '): la interseccion, los ids 14, 16, 18, 20, 22 y 24', $obtenidos === $esperados && $esperados === [14, 16, 18, 20, 22, 24], $obtenidos);
        $obtenidos = $consulta($pdo, array_merge($juntos, ['sort' => 'existencia', 'dir' => 'desc']), $estricto);
        $chk('...y en un solo SELECT con ORDER BY existencia descendente (' . $modo($estricto) . '): 50, 10 y 2, cada grupo por id descendente', $obtenidos === [24, 22, 20, 18, 16, 14], $obtenidos);
    }
    $chk('una peticion armada con desdeQuery da lo mismo que armarla a mano',
        $idsDe($pdo, $desde(['activo' => '0', 'tipo' => 'bien', 'existencia' => 'disponible,bajo', 'falta' => 'categoria', 'warehouse_id' => '1']), false) === [14, 16, 18, 20, 22, 24]);
    $obtenidos = $consulta($pdo, $desde(['activo' => '1', 'warehouse_id' => '2', 'sort' => 'nombre', 'dir' => 'desc']), false);
    $chk('los parametros enlazados valen en un SELECT completo: activo=1 y warehouse_id=2 (los impares) por nombre descendente',
        $obtenidos === $ordenRef(array_values(array_filter($filas, static fn (array $r): bool => $idDe($r) % 2 === 1)), static fn (array $r): string => $r['nombre'], true), $obtenidos);
    $agotados = $consulta($pdo, array_merge($d, ['existencia' => ['agotado'], 'sort' => 'nombre']), false);
    $chk('filtro y orden en un solo SELECT: existencia=agotado por nombre ascendente',
        $agotados === $ordenRef(array_values(array_filter($filas, static fn (array $r): bool => $r['stock'] !== null && (float) $r['stock'] <= 0)), static fn (array $r): string => $r['nombre'], false), $agotados);

    // ---- Orden ----
    $chk('sin sort: el id descendente', $idsEnOrden($pdo, $d, false) === range(48, 1, -1));
    $porNombre = $idsEnOrden($pdo, array_merge($d, ['sort' => 'nombre']), false);
    $chk('nombre ascendente: lo que da PHP, y empieza por Gaza 12, 18, 24, 30, 36, 42, 48 y 6',
        $porNombre === $ordenRef($filas, static fn (array $r): string => $r['nombre'], false) && array_slice($porNombre, 0, 8) === [12, 18, 24, 30, 36, 42, 48, 6], $porNombre);
    $chk('nombre descendente: lo que da PHP',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'nombre', 'dir' => 'desc']), false) === $ordenRef($filas, static fn (array $r): string => $r['nombre'], true));

    $sinCinco = array_values(array_filter(range(1, 48), static fn (int $i): bool => $i % 5 !== 0));
    $chk('costo ascendente: los costos 0 primero (ids 45, 40, ... 5, por id descendente) y luego de menor a mayor',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'costo']), false) === array_merge(range(45, 5, -5), $sinCinco));
    $chk('costo descendente: de mayor a menor y los costos 0 al final',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'costo', 'dir' => 'desc']), false) === array_merge(array_reverse($sinCinco), range(45, 5, -5)));

    $chk('precio (lista 1) ascendente: 10, 20, 30 y 40, y los empates por id descendente (el 10: ids 48, 44, ... 4)',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'precio']), false) === array_merge(range(48, 4, -4), range(45, 1, -4), range(46, 2, -4), range(47, 3, -4)));
    $chk('precio (lista 1) descendente: 40, 30, 20 y 10, cada grupo por id descendente',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'precio', 'dir' => 'desc']), false) === array_merge(range(47, 3, -4), range(46, 2, -4), range(45, 1, -4), range(48, 4, -4)));

    // ---- Precio 0 y NULL en la lista 1: "sin precio", al final en los dos sentidos, igual que en las listas 2 a 4 ----
    // Los 48 productos no traen ni un precio 0 (precio = 10 * (1 + id % 4)): con `p.precio` o con `NULLIF(p.precio, 0)` salen los
    // mismos ids, y los dos checks de arriba no distinguen una cosa de la otra. Aqui, una base nueva con diez productos de mas (ids 49
    // a 58): cuatro con precio 0 y seis con precio (uno de 0.5, menor que todos pero mayor que el 0, y dos que empatan con los 48).
    // La pantalla muestra "—" para un precio en 0 en las cuatro listas, y de menor a mayor no puede empezar por lo que no tiene precio.
    $todosUnaVez = static function (array $vistos, int $cuantos): bool {
        sort($vistos);
        return $vistos === range(1, $cuantos);
    };
    // Recorre de 3 en 3 como lo hace el modelo (LIMIT 3 OFFSET n) hasta que una pagina viene vacia; devuelve los ids en el orden en que salieron.
    $recorreDeA3 = static function (PDO $db, array $f) use ($ejecuta): array {
        $vistos = [];
        for ($salto = 0; $salto < 300; $salto += 3) {
            $pagina = $ejecuta($db, 'SELECT p.id FROM products p ' . ProductListFilters::orden($f, false) . ' LIMIT 3 OFFSET ' . $salto, []);
            if ($pagina === []) {
                break;
            }
            array_push($vistos, ...$pagina);
        }
        return $vistos;
    };
    $preciosDeMas = [49 => 0, 50 => 5, 51 => 0, 52 => 25, 53 => 0, 54 => 45, 55 => 0, 56 => 0.5, 57 => 10, 58 => 40];
    $conCeros = productosSqlite();
    $siembraPrecio = $conCeros->prepare('INSERT INTO products (id, nombre, warehouse_id, precio) VALUES (:id, :nombre, 1, :precio)');
    foreach ($preciosDeMas as $idNuevo => $precioNuevo) {
        $siembraPrecio->execute([':id' => $idNuevo, ':nombre' => 'Precio ' . $idNuevo, ':precio' => $precioNuevo]);
    }
    $filasCeros = $conCeros->query('SELECT * FROM products ORDER BY id')->fetchAll();
    $chk('precio 0: la base nueva trae los 48 productos de siempre y 10 de mas (ids 1 a 58), con cuatro en 0 (49, 51, 53 y 55) y el 0.5 guardado tal cual',
        array_map($idDe, $filasCeros) === range(1, 58)
        && array_map('intval', $columna($conCeros, 'SELECT id FROM products WHERE precio = 0 ORDER BY id')) === [49, 51, 53, 55]
        && (float) $conCeros->query('SELECT precio FROM products WHERE id = 56')->fetchColumn() === 0.5);
    // A igual precio manda el id descendente: el 10 y el 40 de los 48 empatan con el 57 y el 58 de los nuevos, y los cuatro 0 salen 55, 53, 51, 49.
    $ceros = [55, 53, 51, 49];
    $esperadoAsc = array_merge([56, 50, 57], range(48, 4, -4), range(45, 1, -4), [52], range(46, 2, -4), [58], range(47, 3, -4), [54], $ceros);
    $esperadoDesc = array_merge([54, 58], range(47, 3, -4), range(46, 2, -4), [52], range(45, 1, -4), [57], range(48, 4, -4), [50, 56], $ceros);
    $clavePrecio1 = static fn (array $r): ?float => ($num($r['precio']) ?: null);
    foreach (['asc' => [$esperadoAsc, false], 'desc' => [$esperadoDesc, true]] as $sentido => [$esperadoOrden, $alReves]) {
        $fPrecio = array_merge($d, ['sort' => 'precio', 'dir' => $sentido]);
        $obtenido = $idsEnOrden($conCeros, $fPrecio, false);
        $chk("precio lista 1 {$sentido} con productos en 0: los positivos primero (los empates por id descendente) y los 0 al final, por id descendente",
            $obtenido === $esperadoOrden, $obtenido);
        $chk("precio lista 1 {$sentido} con productos en 0: lo que da PHP (un 0 es sin precio)", $obtenido === $ordenRef($filasCeros, $clavePrecio1, $alReves), $obtenido);
        $vistos = $recorreDeA3($conCeros, $fPrecio);
        $chk("precio lista 1 {$sentido} con productos en 0, de 3 en 3: los 58 ids, cada uno exactamente una vez", $todosUnaVez($vistos, 58), $vistos);
        $chk("precio lista 1 {$sentido} con productos en 0: recorrerlo de 3 en 3 da el mismo orden que una sola consulta", $vistos === $obtenido, $vistos);
    }
    // El NULL: la columna real (DECIMAL NOT NULL) no lo admite, ni la base de arriba, pero el SQL lo cubre. Se prueba en una tabla que si
    // lo admite (como $rel, mas abajo), con los NULL y los 0 mezclados por id: son lo mismo, y entre ellos manda el id descendente.
    $conNulos = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $conNulos->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, precio NUMERIC NULL)');
    $conNulos->exec('INSERT INTO products (id, precio) VALUES (1, 7), (2, NULL), (3, 0), (4, 7), (5, NULL), (6, 0), (7, 3), (8, 0), (9, NULL), (10, 12), (11, 0.5), (12, 0)');
    $filasNulos = $conNulos->query('SELECT * FROM products ORDER BY id')->fetchAll();
    $chk('precio NULL: la tabla trae tres NULL (2, 5 y 9) y cuatro 0 (3, 6, 8 y 12)',
        array_map('intval', $columna($conNulos, 'SELECT id FROM products WHERE precio IS NULL ORDER BY id')) === [2, 5, 9]
        && array_map('intval', $columna($conNulos, 'SELECT id FROM products WHERE precio = 0 ORDER BY id')) === [3, 6, 8, 12]);
    $nulosYCeros = [12, 9, 8, 6, 5, 3, 2];
    foreach (['asc' => [[11, 7, 4, 1, 10], false], 'desc' => [[10, 4, 1, 7, 11], true]] as $sentido => [$positivos, $alReves]) {
        $fPrecio = array_merge($d, ['sort' => 'precio', 'dir' => $sentido]);
        $obtenido = $idsEnOrden($conNulos, $fPrecio, false);
        $chk("precio lista 1 {$sentido} con NULL y 0: los positivos primero (el empate del 7: ids 4 y 1) y los NULL y los 0 al final como un solo grupo, por id descendente",
            $obtenido === array_merge($positivos, $nulosYCeros), $obtenido);
        $chk("precio lista 1 {$sentido} con NULL y 0: lo que da PHP", $obtenido === $ordenRef($filasNulos, $clavePrecio1, $alReves), $obtenido);
        $vistos = $recorreDeA3($conNulos, $fPrecio);
        $chk("precio lista 1 {$sentido} con NULL y 0, de 3 en 3: los 12 ids, cada uno exactamente una vez y en el mismo orden que sin paginar",
            $todosUnaVez($vistos, 12) && $vistos === $obtenido, $vistos);
    }

    $sinPrecio2 = array_values(array_filter(range(48, 1, -1), static fn (int $i): bool => $i % 3 !== 2));
    $positivos2 = range(2, 47, 3);
    $chk('precio lista 2 ascendente: los precios positivos primero, de menor a mayor; los NULL y los 0 al final, por id descendente',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'precio', 'lista' => 2]), false) === array_merge($positivos2, $sinPrecio2));
    $chk('precio lista 2 descendente: los positivos de mayor a menor y los NULL y los 0 siguen al final',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'precio', 'lista' => 2, 'dir' => 'desc']), false) === array_merge(array_reverse($positivos2), $sinPrecio2));
    $claveLista2 = static fn (array $r): ?float => ($num($r['precio_2']) ?: null);
    $chk('precio lista 2: lo que da PHP en los dos sentidos',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'precio', 'lista' => 2]), false) === $ordenRef($filas, $claveLista2, false)
        && $idsEnOrden($pdo, array_merge($d, ['sort' => 'precio', 'lista' => 2, 'dir' => 'desc']), false) === $ordenRef($filas, $claveLista2, true));

    // Las listas 3 y 4 no traen datos en el fixture: se siembran en una copia (NULL, 0 y positivos con empates).
    $conListas = productosSqlite();
    $conListas->exec('UPDATE products SET precio_3 = CASE WHEN id % 3 = 0 THEN NULL WHEN id % 3 = 1 THEN 0 ELSE 10 * (1 + id % 4) END, '
        . 'precio_4 = CASE WHEN id % 4 = 0 THEN NULL WHEN id % 4 = 1 THEN 0 ELSE 7 * (1 + id % 5) END');
    $filasListas = $conListas->query('SELECT * FROM products ORDER BY id')->fetchAll();
    foreach ([3, 4] as $lista) {
        foreach (['asc', 'desc'] as $sentido) {
            $claveLista = static fn (array $r): ?float => ($num($r['precio_' . $lista]) ?: null);
            $chk("precio lista {$lista} {$sentido}: los NULL y los 0 al final y los empates por id descendente (lo que da PHP)",
                $idsEnOrden($conListas, array_merge($d, ['sort' => 'precio', 'lista' => $lista, 'dir' => $sentido]), false) === $ordenRef($filasListas, $claveLista, $sentido === 'desc'));
        }
    }

    // Existencia, interruptor apagado: el stock NULL al final, en los dos sentidos.
    $chk('existencia ascendente, interruptor apagado: de -3 a 50 (empates por id descendente) y los de stock NULL al final',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'existencia']), false) === [
            32, 31, 30, 29, 8, 7, 6, 5,
            36, 35, 34, 33, 12, 11, 10, 9,
            40, 39, 38, 37, 16, 15, 14, 13,
            44, 43, 42, 41, 20, 19, 18, 17,
            48, 47, 46, 45, 24, 23, 22, 21,
            28, 27, 26, 25, 4, 3, 2, 1,
        ]);
    $chk('existencia descendente, interruptor apagado: de 50 a -3 y los de stock NULL siguen al final',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'existencia', 'dir' => 'desc']), false) === [
            48, 47, 46, 45, 24, 23, 22, 21,
            44, 43, 42, 41, 20, 19, 18, 17,
            40, 39, 38, 37, 16, 15, 14, 13,
            36, 35, 34, 33, 12, 11, 10, 9,
            32, 31, 30, 29, 8, 7, 6, 5,
            28, 27, 26, 25, 4, 3, 2, 1,
        ]);
    // Interruptor encendido: un Bien sin stock (ids 1 a 4) cuenta como 0 y se mezcla con los 0; un Servicio sin stock (25 a 28) sigue al final.
    $chk('existencia ascendente, interruptor encendido: los Bienes sin stock caen entre los 0 y los Servicios sin stock quedan al final',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'existencia']), true) === [
            32, 31, 30, 29, 8, 7, 6, 5,
            36, 35, 34, 33, 12, 11, 10, 9, 4, 3, 2, 1,
            40, 39, 38, 37, 16, 15, 14, 13,
            44, 43, 42, 41, 20, 19, 18, 17,
            48, 47, 46, 45, 24, 23, 22, 21,
            28, 27, 26, 25,
        ]);
    $chk('existencia descendente, interruptor encendido: de 50 a -3, con los Bienes sin stock entre los 0 y los Servicios sin stock al final',
        $idsEnOrden($pdo, array_merge($d, ['sort' => 'existencia', 'dir' => 'desc']), true) === [
            48, 47, 46, 45, 24, 23, 22, 21,
            44, 43, 42, 41, 20, 19, 18, 17,
            40, 39, 38, 37, 16, 15, 14, 13,
            36, 35, 34, 33, 12, 11, 10, 9, 4, 3, 2, 1,
            32, 31, 30, 29, 8, 7, 6, 5,
            28, 27, 26, 25,
        ]);
    foreach ([false, true] as $estricto) {
        foreach ([false, true] as $desc) {
            $claveStock = $estricto
                ? static fn (array $r): ?float => $r['stock'] !== null ? (float) $r['stock'] : ((int) $r['indicador_bien_servicio'] !== 2 ? 0.0 : null)
                : static fn (array $r): ?float => $num($r['stock']);
            $chk('existencia ' . ($desc ? 'descendente' : 'ascendente') . " ({$modo($estricto)}): lo que da PHP",
                $idsEnOrden($pdo, array_merge($d, ['sort' => 'existencia', 'dir' => $desc ? 'desc' : 'asc']), $estricto) === $ordenRef($filas, $claveStock, $desc));
        }
    }

    // ---- costo y precio NULL: la columna real no los admite, pero el SQL los cubre ----
    $rel = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $rel->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, precio NUMERIC, costo NUMERIC)');
    $rel->exec('INSERT INTO products (id, precio, costo) VALUES (1, 9, 5), (2, NULL, NULL), (3, 0, 0), (4, 3, 7), (5, 4, NULL)');
    $chk('falta=costo cuenta el costo NULL (ids 2 y 5) y el 0 (id 3)', $idsDe($rel, array_merge($d, ['falta' => ['costo']]), false) === [2, 3, 5]);
    $chk('costo ascendente: los NULL al final, por id descendente', $idsEnOrden($rel, array_merge($d, ['sort' => 'costo']), false) === [3, 1, 4, 5, 2]);
    $chk('costo descendente: los NULL siguen al final', $idsEnOrden($rel, array_merge($d, ['sort' => 'costo', 'dir' => 'desc']), false) === [4, 1, 3, 5, 2]);
    $chk('precio (lista 1) ascendente: los positivos de menor a mayor (ids 4, 5, 1) y el 0 y el NULL al final, por id descendente (3, 2): el 0 ya no es un precio mas',
        $idsEnOrden($rel, array_merge($d, ['sort' => 'precio']), false) === [4, 5, 1, 3, 2]);
    $chk('precio (lista 1) descendente: los positivos de mayor a menor (ids 1, 5, 4) y el 0 y el NULL siguen al final (3, 2)',
        $idsEnOrden($rel, array_merge($d, ['sort' => 'precio', 'dir' => 'desc']), false) === [1, 5, 4, 3, 2]);

    // ---- Basura de punta a punta: la tabla sigue ahi y sale el listado de siempre ----
    $hostilPdo = productosSqlite();
    $fHostil = $desde($hostilTodo);
    $chk('basura en todos los parametros, ejecutada: los 48 productos, del id mayor al menor',
        $idsDe($hostilPdo, $fHostil, true) === range(1, 48) && $idsEnOrden($hostilPdo, $fHostil, true) === range(48, 1, -1));
    $fMezcla = $desde(['tipo' => "servicio,'; DROP TABLE products;--", 'existencia' => "bajo,') OR ('1'='1", 'warehouse_id' => '1; DROP TABLE products']);
    $chk('lo valido mezclado con basura, ejecutado: igual que pedir solo lo valido (Servicios con existencia baja, ids 39 y 40)',
        $idsDe($hostilPdo, $fMezcla, false) === $idsDe($hostilPdo, array_merge($d, ['tipo' => ['servicio'], 'existencia' => ['bajo']]), false)
        && $idsDe($hostilPdo, $fMezcla, false) === [39, 40]);
    $chk('...y las tablas siguen intactas',
        (int) $hostilPdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 48
        && $columna($hostilPdo, "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") === ['categories', 'inventory_movements', 'products', 'warehouses']);
}

if ($fallos) {
    echo implode("\n", $fallos), "\n";
    exit(1);
}
echo "OK ($total comprobaciones)\n";
