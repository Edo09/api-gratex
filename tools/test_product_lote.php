<?php
/**
 * test_product_lote.php — Reglas del lote de productos (src/Utils/ProductLote.php), sin servidor ni MySQL.
 *
 * Son las reglas del pedido de POST|DELETE /api/products/lote, sin base de datos, sin sesion y sin leer la
 * peticion: validar() (que ids y que cambios acepta cada accion) y particionar() (de los ids pedidos, cuales ya no
 * existen). Cada cuerpo se prueba como lo recibe el servidor, JSON leido de las dos maneras (objeto y arreglo), y
 * las dos tienen que dar exactamente lo mismo.
 *
 * Foco de revision 4: un id que ya no existe, ids repetidos, 201 ids o ids que no son numeros tienen una respuesta
 * clara, nunca un lote a medias. Un id malo rechaza TODO el pedido: la respuesta trae solo ok y error, jamas una
 * lista de ids a medias.
 *
 * Uso: php tools/test_product_lote.php
 *   Sale con 1 si algo falla; si todo pasa, imprime "OK (N comprobaciones)".
 */

require_once __DIR__ . '/../src/Utils/ProductLote.php';

$fallos = [];
$total = 0;
$chk = function (string $desc, bool $ok, $obtenido = null) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos[] = $desc . ($obtenido === null ? '' : ' -> ' . json_encode($obtenido, JSON_UNESCAPED_UNICODE));
    }
};

// Cualquier aviso, nota o deprecacion de PHP dentro de la clase es un fallo, tambien con entradas hostiles.
error_reporting(E_ALL);
set_error_handler(static function (int $nivel, string $mensaje, string $archivo, int $linea): bool {
    throw new ErrorException($mensaje, 0, $nivel, $archivo, $linea);
});

/** Un valor como texto, para la descripcion de una prueba. */
$txt = static fn ($v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

// Los textos que lee la persona, escritos a mano (no con las constantes de la clase: una errata ahi tiene que verse).
$tSinIds = 'Elige al menos un producto.';
$tIdsInvalidos = 'Los productos elegidos no son válidos.';
$tDemasiados = 'Puedes elegir hasta 200 productos a la vez.';
$tEstado = 'El estado tiene que ser activo o inactivo.';
$tCategoria = 'La categoría elegida no es válida. Elige otra de la lista.';
$tNada = 'No hay nada que cambiar: manda «activo» o «category_id».';
$tAccion = 'No se reconoce lo que se quiere hacer con los productos.';
$tNoExiste = 'Este producto ya no existe; puede que otra persona lo haya eliminado.';

/** La respuesta de un pedido bueno. */
$bien = static fn (array $ids, array $cambios = []): array => ['ok' => true, 'ids' => $ids, 'cambios' => $cambios];
/** La respuesta de un pedido que se rechaza: solo ok y error, nunca una lista de ids a medias. */
$mal = static fn (string $error): array => ['ok' => false, 'error' => $error];

/** Lee un JSON de la prueba (si el JSON de la prueba esta mal escrito, la prueba se detiene: no puede pasar de casualidad). */
$leer = static function (string $texto, bool $comoArreglo) {
    $valor = json_decode($texto, $comoArreglo);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new LogicException('El JSON de la prueba no es valido: ' . $texto);
    }
    return $valor;
};

/** Un cuerpo JSON leido de las dos maneras en que lo puede leer el servidor (objeto y arreglo): las dos dan lo esperado. */
$ambas = static function (string $accion, string $cuerpo, array $esperado, string $desc = '') use ($chk, $leer): void {
    $nombre = $accion . ' ' . ($desc === '' ? $cuerpo : $desc);
    $comoObjeto = ProductLote::validar($accion, $leer($cuerpo, false));
    $comoArreglo = ProductLote::validar($accion, $leer($cuerpo, true));
    $chk($nombre . ' [cuerpo objeto]', $comoObjeto === $esperado, $comoObjeto);
    $chk($nombre . ' [cuerpo arreglo]', $comoArreglo === $esperado, $comoArreglo);
};

/** Un pedido con estos ids: al actualizar lleva ademas un cambio bueno (activo 1); al eliminar, solo los ids. */
$pedido = static fn (string $accion, string $ids): string => '{"ids":' . $ids . ($accion === 'actualizar' ? ',"activo":1' : '') . '}';
/** Lo que sale de `cambios` para un pedido armado con $pedido. */
$cambiosDe = static fn (string $accion): array => $accion === 'actualizar' ? ['activo' => 1] : [];
/** Lo mismo para una lista de ids de PHP. */
$pedidoDe = static fn (string $accion, array $ids): string => $pedido($accion, (string) json_encode($ids));

// ===========================================================================
// La clase es pura, y sus textos son los del plan
// ===========================================================================
$refl = new ReflectionClass('ProductLote');
$publicos = array_map(static fn (ReflectionMethod $m): string => $m->getName(), $refl->getMethods(ReflectionMethod::IS_PUBLIC));
sort($publicos);
$chk('ProductLote es final', $refl->isFinal());
$chk('solo dos metodos publicos (validar y particionar), todos estaticos', $publicos === ['particionar', 'validar']
    && array_filter($refl->getMethods(ReflectionMethod::IS_PUBLIC), static fn (ReflectionMethod $m): bool => !$m->isStatic()) === [], $publicos);
$chk('MAX_IDS es 200', ProductLote::MAX_IDS === 200);
$fuente = (string) file_get_contents(__DIR__ . '/../src/Utils/ProductLote.php');
$chk('no toca la base ni la sesion ni la peticion (el archivo no las nombra)',
    preg_match('/\$_(GET|POST|SESSION|SERVER|REQUEST|COOKIE)\b|\bPDO\b|\bDatabase\b|session_|php:\/\/|\bfile_get_contents\b|\bjson_decode\b|\b(require|include)(_once)?\b/', $fuente) === 0);
$chk('...y tras usarla no hay sesion abierta ni la clase Database cargada',
    (!function_exists('session_status') || session_status() === PHP_SESSION_NONE) && !class_exists('Database', false));
foreach ([
    'MSG_SIN_IDS' => $tSinIds, 'MSG_IDS_INVALIDOS' => $tIdsInvalidos, 'MSG_DEMASIADOS' => $tDemasiados, 'MSG_ESTADO' => $tEstado,
    'MSG_CATEGORIA' => $tCategoria, 'MSG_NADA_QUE_CAMBIAR' => $tNada, 'MSG_ACCION' => $tAccion, 'MSG_NO_EXISTE' => $tNoExiste,
] as $nombre => $texto) {
    $chk("la constante {$nombre} es el texto del plan", defined("ProductLote::{$nombre}") && constant("ProductLote::{$nombre}") === $texto);
}

// ===========================================================================
// validar: los ids (los dos metodos, con cada cuerpo leido de las dos maneras)
// ===========================================================================

// --- Ids buenos: enteros o texto de digitos; salen enteros, sin repetidos, en el orden en que llegaron ---------------
$idsBuenos = [
    ['[3,5,9]', [3, 5, 9]],
    ['[9,3,5]', [9, 3, 5]],
    ['[42]', [42]],
    ['["3","5"]', [3, 5]],
    ['[1,"2",3,"4"]', [1, 2, 3, 4]],
    ['[7,7,3,7,3,9]', [7, 3, 9]],
    ['[5,3,5,3]', [5, 3]],
    ['[1,"1",1,"1"]', [1]],
    ['["8",8]', [8]],
    ['[2147483647]', [2147483647]],
    ['["2147483647"]', [2147483647]],
    ['[1,2147483647]', [1, 2147483647]],
];
foreach (['actualizar', 'eliminar'] as $accion) {
    foreach ($idsBuenos as [$ids, $salen]) {
        $ambas($accion, $pedido($accion, $ids), $bien($salen, $cambiosDe($accion)), "ids={$ids}");
    }
}

// --- Ids malos: uno solo malo rechaza todo el pedido (con la respuesta de ok y error, sin ids a medias) -------------
$idsMalos = [
    '[0]', '[-1]', '["abc"]', '[1.5]', '[true]', '[null]',
    '[false]', '[2.0]', '[1e2]', '["0"]', '["-1"]', '["1.5"]', '["2.0"]', '["1e3"]', '["03"]', '["+3"]', '[" 3"]', '["3 "]', '["3\n"]',
    '[""]', '[" "]', '["3abc"]', '["abc3"]', '["0x1A"]', '["3,4"]', '["3; DROP TABLE products"]', '["١٢٣"]',
    '[[1]]', '[[]]', '[{"id":1}]', '[{}]',
    '[2147483648]', '["2147483648"]', '[9223372036854775807]', '[99999999999999999999]', '["99999999999999999999"]', '[-2147483648]',
    '[1,2,"x",4]', '[1,2,0]', '["x",1]', '[1,null]', '[1,2,3,-4]', '[5,5,"x"]', '[3,"3",1.5]',
];
foreach (['actualizar', 'eliminar'] as $accion) {
    foreach ($idsMalos as $ids) {
        $ambas($accion, $pedido($accion, $ids), $mal($tIdsInvalidos), "ids={$ids}");
    }
}

// --- Sin ids: falta, vacio o no es una lista -------------------------------------------------------------------------
$sinIds = [
    '{}', '{"ids":[]}', '{"ids":null}', '{"ids":"5"}', '{"ids":"1,2,3"}', '{"ids":5}', '{"ids":0}', '{"ids":true}', '{"ids":false}', '{"ids":""}',
    '{"ids":{}}', '{"ids":{"a":5}}', '{"id":5}', '{"IDS":[5]}', '{"ids ":[5]}',
    '{"activo":1}', '{"ids":[],"activo":1}', '{"ids":null,"category_id":null}',
    '[]', '[5]', '[1,2,3]', '[[5]]', 'null', 'true', 'false', '0', '5', '1.5', '"5"', '""', '"ids"',
];
foreach (['actualizar', 'eliminar'] as $accion) {
    foreach ($sinIds as $cuerpo) {
        $ambas($accion, $cuerpo, $mal($tSinIds));
    }
}

// --- Los cuerpos que no son un objeto ni un arreglo ni null se tratan como null; un arreglo y un objeto, igual --------
$sinCuerpo = [null, '', 'ids', '[1,2]', 0, 5, 1.5, true, false, [], [1, 2, 3], new stdClass(), new ArrayObject(['ids' => [1, 2]]), (object) ['id' => 5], ['id' => 5]];
foreach (['actualizar', 'eliminar'] as $accion) {
    foreach ($sinCuerpo as $cuerpo) {
        $r = ProductLote::validar($accion, $cuerpo);
        $chk("{$accion} con un cuerpo " . get_debug_type($cuerpo) . ' ' . $txt($cuerpo) . ' es como no mandar ids', $r === $mal($tSinIds), $r);
    }
}
foreach (['actualizar', 'eliminar'] as $accion) {
    $armados = [
        'un objeto armado a mano' => (object) ['ids' => [4, '5', 4], 'activo' => 1],
        'un arreglo armado a mano' => ['ids' => [4, '5', 4], 'activo' => 1],
    ];
    foreach ($armados as $como => $cuerpo) {
        $r = ProductLote::validar($accion, $cuerpo);
        $chk("{$accion} con {$como}", $r === $bien([4, 5], $cambiosDe($accion)), $r);
    }
}

// --- El tope: 200 ids distintos; se cuentan despues de validar y de juntar los repetidos ------------------------------
$tope = [
    ['200 ids distintos pasan', range(1, 200), $bien(range(1, 200))],
    ['201 ids distintos no', range(1, 201), $mal($tDemasiados)],
    ['201 ids distintos como texto de digitos tampoco', array_map('strval', range(1, 201)), $mal($tDemasiados)],
    ['1000 ids distintos tampoco', range(1, 1000), $mal($tDemasiados)],
    ['200 distintos y otros 100 repetidos (300 entradas) pasan', array_merge(range(1, 200), range(1, 100)), $bien(range(1, 200))],
    ['201 entradas que son 150 distintos pasan', array_merge(range(1, 150), range(1, 51)), $bien(range(1, 150))],
    ['201 veces el mismo id es un id', array_fill(0, 201, 7), $bien([7])],
    ['200 distintos y uno repetido como texto pasan', array_merge(range(1, 200), ['200']), $bien(range(1, 200))],
    ['300 entradas que no son ids: el error es el de ids malos, no el del tope', array_fill(0, 300, 'x'), $mal($tIdsInvalidos)],
    ['201 ids buenos y uno malo al final: ids malos, no el tope', array_merge(range(1, 201), ['x']), $mal($tIdsInvalidos)],
    ['un id malo y despues 300 buenos: ids malos', array_merge(['x'], range(1, 300)), $mal($tIdsInvalidos)],
];
foreach (['actualizar', 'eliminar'] as $accion) {
    foreach ($tope as [$desc, $ids, $esperado]) {
        // Al actualizar, `cambios` es el activo 1 que lleva el pedido; los rechazos no llevan cambios.
        $esperadoAqui = $esperado['ok'] ? $bien($esperado['ids'], $cambiosDe($accion)) : $esperado;
        $ambas($accion, $pedidoDe($accion, $ids), $esperadoAqui, $desc);
    }
}
$ambas('actualizar', '{"ids":' . json_encode(range(1, 201)) . ',"activo":"x","category_id":0}', $mal($tDemasiados), '201 ids con activo y category_id malos: el tope va antes');

// ===========================================================================
// validar('actualizar'): activo y category_id
// ===========================================================================

// --- activo: 0, 1, true, false, "0" y "1" (salen 0 o 1, enteros) -----------------------------------------------------
foreach ([['0', 0], ['1', 1], ['true', 1], ['false', 0], ['"0"', 0], ['"1"', 1]] as [$crudo, $sale]) {
    $ambas('actualizar', '{"ids":[7],"activo":' . $crudo . '}', $bien([7], ['activo' => $sale]), "activo={$crudo} sale {$sale}");
}
foreach (['2', '-1', '10', '"2"', '"abc"', 'null', '"true"', '"false"', '"on"', '"si"', '""', '" 1"', '"1 "', '"1\n"', '"01"',
    '1.0', '0.0', '0.5', '[1]', '[]', '{}', '{"a":1}'] as $crudo) {
    $ambas('actualizar', '{"ids":[7],"activo":' . $crudo . '}', $mal($tEstado), "activo={$crudo}");
}

// --- category_id: null (quitarla) o un id positivo, entero o texto de digitos (sale entero) ---------------------------
foreach ([['null', null], ['5', 5], ['"5"', 5], ['1', 1], ['2147483647', 2147483647], ['"2147483647"', 2147483647]] as [$crudo, $sale]) {
    $ambas('actualizar', '{"ids":[7],"category_id":' . $crudo . '}', $bien([7], ['category_id' => $sale]), "category_id={$crudo} sale " . $txt($sale));
}
foreach (['0', '-1', '"x"', '""', '"0"', '"-1"', '1.5', '2.0', '1e2', '"2.0"', '"03"', '" 3"', '"3\n"', '"1e3"', 'true', 'false', '[3]', '[]', '{"id":3}',
    '2147483648', '"2147483648"', '9223372036854775807', '"99999999999999999999"'] as $crudo) {
    $ambas('actualizar', '{"ids":[7],"category_id":' . $crudo . '}', $mal($tCategoria), "category_id={$crudo}");
}

// --- La clave "viene" si esta, aunque valga null (no es isset); la que no esta, no viene -------------------------------
$ambas('actualizar', '{"ids":[7]}', $mal($tNada), 'ni activo ni category_id');
$ambas('actualizar', '{"ids":[7],"precio":99,"nombre":"x","id":5}', $mal($tNada), 'solo claves que no son de este lote');
$ambas('actualizar', '{"ids":[7],"activo":1,"precio":99,"nombre":"x","id":5}', $bien([7], ['activo' => 1]), 'las claves ajenas no llegan a cambios');
$ambas('actualizar', '{"ids":[7],"category_id":null}', $bien([7], ['category_id' => null]), 'category_id en null viene (quita la categoria) y sale como null');
$ambas('actualizar', '{"ids":[7],"activo":null}', $mal($tEstado), 'activo en null viene y no vale');
$ambas('actualizar', '{"ids":[7],"activo":0}', $bien([7], ['activo' => 0]), 'activo 0 viene (no es "vacio")');
$ambas('actualizar', '{"ids":[7],"activo":false}', $bien([7], ['activo' => 0]), 'activo false viene');
$ambas('actualizar', '{"ids":[7],"activo":"0"}', $bien([7], ['activo' => 0]), 'activo "0" viene');
$ambas('actualizar', '{"ids":[7],"activo":1,"category_id":null}', $bien([7], ['activo' => 1, 'category_id' => null]), 'activo y quitar la categoria');
$ambas('actualizar', '{"ids":[7],"activo":0,"category_id":4}', $bien([7], ['activo' => 0, 'category_id' => 4]), 'activo y categoria');
$ambas('actualizar', '{"ids":[7],"category_id":"4","activo":"1"}', $bien([7], ['activo' => 1, 'category_id' => 4]), 'llegan en otro orden: cambios sale primero activo y luego category_id');

// El mismo par (null presente contra ausente) con cuerpos armados a mano, un objeto y un arreglo.
$chk('category_id en null presente (objeto armado a mano): quita la categoria',
    ProductLote::validar('actualizar', (object) ['ids' => [1], 'category_id' => null]) === $bien([1], ['category_id' => null]));
$chk('category_id en null presente (arreglo): quita la categoria',
    ProductLote::validar('actualizar', ['ids' => [1], 'category_id' => null]) === $bien([1], ['category_id' => null]));
$chk('category_id ausente (objeto armado a mano): nada que cambiar',
    ProductLote::validar('actualizar', (object) ['ids' => [1]]) === $mal($tNada));
$chk('category_id ausente (arreglo): nada que cambiar',
    ProductLote::validar('actualizar', ['ids' => [1]]) === $mal($tNada));
$chk('activo en null presente (objeto armado a mano): el estado no es valido',
    ProductLote::validar('actualizar', (object) ['ids' => [1], 'activo' => null]) === $mal($tEstado));
$chk('activo en null presente (arreglo): el estado no es valido',
    ProductLote::validar('actualizar', ['ids' => [1], 'activo' => null]) === $mal($tEstado));

// --- Si hay mas de un error, se contesta el primero: ids (que haya, que sean buenos, el tope), activo, category_id, nada ---
$ambas('actualizar', '{"ids":[7],"activo":"x","category_id":0}', $mal($tEstado), 'activo malo y category_id malo: el primero es activo');
$ambas('actualizar', '{"ids":[7],"activo":1,"category_id":0}', $mal($tCategoria), 'activo bueno y category_id malo');
$ambas('actualizar', '{"ids":[7],"activo":null,"category_id":null}', $mal($tEstado), 'activo null y category_id null: activo no vale aunque quitar la categoria si');
$ambas('actualizar', '{"ids":["x"],"activo":"x","category_id":0}', $mal($tIdsInvalidos), 'ids malos antes que activo y category_id');
$ambas('actualizar', '{"activo":"x"}', $mal($tSinIds), 'sin ids antes que activo');
$ambas('actualizar', '{}', $mal($tSinIds), 'un cuerpo vacio: falta ids, no "nada que cambiar"');
$ambas('actualizar', '{"ids":[]}', $mal($tSinIds), 'ids vacio y nada que cambiar: falta ids');

// ===========================================================================
// validar('eliminar'): solo cuentan los ids; cambios siempre vacio
// ===========================================================================
$ambas('eliminar', '{"ids":[1,2]}', $bien([1, 2]), 'solo ids');
$ambas('eliminar', '{"ids":[1,2],"activo":0}', $bien([1, 2]), 'activo se ignora');
$ambas('eliminar', '{"ids":[1,2],"activo":1,"category_id":4}', $bien([1, 2]), 'activo y category_id buenos se ignoran');
$ambas('eliminar', '{"ids":[1,2],"activo":"basura","category_id":-5}', $bien([1, 2]), 'activo y category_id malos tambien se ignoran');
$ambas('eliminar', '{"ids":[1,2],"category_id":null}', $bien([1, 2]), 'category_id en null se ignora');
$ambas('eliminar', '{"ids":["2",2,1],"nombre":"x"}', $bien([2, 1]), 'claves ajenas se ignoran');

// ===========================================================================
// validar: una accion que no es ninguna de las dos es un error de quien llama, y se contesta sin lanzar nada
// ===========================================================================
foreach (['borrar', 'delete', 'post', '', 'ELIMINAR', 'Actualizar', ' eliminar', 'actualizar ', "eliminar\n"] as $accion) {
    try {
        $r = ProductLote::validar($accion, ['ids' => [1], 'activo' => 1]);
    } catch (Throwable $e) {
        $r = 'lanzo ' . get_class($e);
    }
    $chk('la accion ' . $txt($accion) . ' no se reconoce y no lanza', $r === $mal($tAccion), $r);
}
$chk('la accion se revisa antes que el cuerpo', ProductLote::validar('borrar', null) === $mal($tAccion));

// --- validar no cambia lo que recibe (un objeto llega por referencia) -------------------------------------------------
$recibido = $leer('{"ids":[3,"3",5],"activo":"1","category_id":null,"otra":{"x":[1,2]}}', false);
$antes = json_encode($recibido);
ProductLote::validar('actualizar', $recibido);
ProductLote::validar('eliminar', $recibido);
$chk('validar no cambia el cuerpo que recibe', json_encode($recibido) === $antes && $antes !== false);

// ===========================================================================
// particionar: de los ids pedidos, los que existen y los que ya no, en el orden en que se pidieron
// ===========================================================================
$fallo = static fn (int $id): array => ['id' => $id, 'error' => 'Este producto ya no existe; puede que otra persona lo haya eliminado.'];

$chk('particionar: el ejemplo del plan', ProductLote::particionar([3, 5, 9], [5, 3]) === [[3, 5], [$fallo(9)]]);
$chk('particionar: el orden es el de lo pedido, no el de lo que existe',
    ProductLote::particionar([9, 3, 8, 5, 7, 1], [1, 5, 3]) === [[3, 5, 1], [$fallo(9), $fallo(8), $fallo(7)]]);
$chk('particionar: si existen todos, no hay fallidos (y los existentes que nadie pidio no cuentan)',
    ProductLote::particionar([3, 5], [5, 3, 99]) === [[3, 5], []]);
$chk('particionar: si no existe ninguno, todos fallan con el texto', ProductLote::particionar([3, 5], []) === [[], [$fallo(3), $fallo(5)]]);
$chk('particionar: sin nada pedido no hay nada', ProductLote::particionar([], [1, 2]) === [[], []] && ProductLote::particionar([], []) === [[], []]);
$chk('particionar: la base devuelve los ids como texto ("5") y salen enteros',
    ProductLote::particionar([3, 5, 9], ['5', '3']) === [[3, 5], [$fallo(9)]]);
$chk('particionar: tambien con todos como texto',
    ProductLote::particionar([3, 5, 9], ['3', '5', '9']) === [[3, 5, 9], []] && ProductLote::particionar([3, 5], ['4']) === [[], [$fallo(3), $fallo(5)]]);
$chk('particionar: los pedidos como texto tambien salen enteros', ProductLote::particionar(['3', '9'], [3]) === [[3], [$fallo(9)]]);
$chk('particionar: un id pedido una sola vez aparece una sola vez (en presentes o en fallidos, nunca en los dos)',
    ProductLote::particionar([6, 2, 4], [2, 4, 6, 8]) === [[6, 2, 4], []] && ProductLote::particionar([6, 2, 4], [8]) === [[], [$fallo(6), $fallo(2), $fallo(4)]]);
$chk('particionar: las listas salen sin huecos (list) y cada fallido es solo id y error, en ese orden', (static function () {
    [$presentes, $fallidos] = ProductLote::particionar([1, 2, 3, 4], [2, 4]);
    return array_is_list($presentes) && array_is_list($fallidos) && array_keys($fallidos[0]) === ['id', 'error'] && is_int($fallidos[0]['id']) && is_int($presentes[0]);
})());

// Todos los subconjuntos de existentes (de ints y de textos) contra una cuenta hecha aparte.
$universo = [4, 2, 9, 7, 1, 3];
$pedidos = [4, 2, 9, 7, 1];
$descuadres = [];
foreach ([false, true] as $comoTexto) {
    for ($mascara = 0; $mascara < (1 << count($universo)); $mascara++) {
        $existentes = [];
        foreach ($universo as $i => $id) {
            if (($mascara & (1 << $i)) !== 0) {
                $existentes[] = $comoTexto ? (string) $id : $id;
            }
        }
        $siguen = array_values(array_filter($pedidos, static fn (int $id): bool => in_array($id, array_map('intval', $existentes), true)));
        $faltan = array_values(array_filter($pedidos, static fn (int $id): bool => !in_array($id, $siguen, true)));
        $obtenido = ProductLote::particionar($pedidos, $existentes);
        if ($obtenido !== [$siguen, array_map($fallo, $faltan)]) {
            $descuadres[] = ['existentes' => $existentes, 'obtenido' => $obtenido];
        }
    }
}
$chk('particionar: con cada subconjunto de existentes (ints y textos) sale lo mismo que con una cuenta aparte', $descuadres === [], array_slice($descuadres, 0, 2));

// ===========================================================================
// Foco de revision 4, de punta a punta: lo pedido pasa por validar y luego por particionar
// ===========================================================================
$r = ProductLote::validar('eliminar', $leer('{"ids":[5,"5",3,9,3,"9"]}', false));
$chk('un pedido con repetidos: cada producto cuenta una sola vez', $r === $bien([5, 3, 9]), $r);
$chk('...y uno que ya no existe (el 9) falla solo el, con su texto, y los demas siguen (los ids de la base llegan como texto)',
    ProductLote::particionar($r['ids'], ['3', '5']) === [[5, 3], [$fallo(9)]]);
$r = ProductLote::validar('eliminar', $leer('{"ids":[5,"x",3]}', false));
$chk('un pedido con un id que no es un numero no deja pasar ni los ids buenos (no hay lote a medias)', $r === $mal($tIdsInvalidos) && array_keys($r) === ['ok', 'error'], $r);
$r = ProductLote::validar('eliminar', ['ids' => range(1, 201)]);
$chk('un pedido de 201 ids se rechaza entero, con el texto del tope', $r === $mal($tDemasiados), $r);

if ($fallos) {
    echo implode("\n", $fallos), "\n";
    exit(1);
}
echo "OK ($total comprobaciones)\n";
