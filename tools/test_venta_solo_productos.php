<?php
/**
 * test_venta_solo_productos.php — La regla "solo productos del catalogo" de las facturas con el
 * bloqueo de ventas sin existencia activo (VentaSoloProductos), sin base de datos ni red.
 * Spec: fiscalo/docs/superpowers/specs/2026-12-14-facturas-solo-productos-design.md
 *
 * Con el bloqueo activo una linea escrita a mano no mueve el inventario: la venta "no existe" para el
 * libro y la existencia deja de ser cierta (Ferreteria Ventura, 2026-12-14: 155 lineas escritas). La
 * regla es una clase pura: el llamador le pasa los hechos (bloqueo, tipo de documento, reenvio, lineas
 * y las lineas guardadas de la factura que se edita) y ella dice que lineas no tienen producto.
 *
 * Secciones, en orden:
 *   1) aplica: cuando vale la regla.
 *   2) lineasSinProducto: que cuenta como "sin producto" y la tolerancia a las lineas ya guardadas.
 *   3) rechazo, cuerpo y revisar: el 422 y su cuerpo JSON.
 *   4) guardadasConVariantes: las filas de antes de la migracion 025 (el formulario manda lo que muestra).
 *   5) El cableado en facturaSimpleController (POST y PUT) y facturaController (emitirFacturaEcf): el texto, y las
 *      funciones nuevas sacadas del texto y corridas de verdad en otro proceso.
 *
 * Uso:
 *   php tools/test_venta_solo_productos.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/../src/Utils/VentaSoloProductos.php';

$vs = ['total' => 0, 'fallos' => 0];

/** Anota una prueba: "[OK  ]" o "[FALLO]" (con lo obtenido), y la cuenta. */
function chk(string $desc, bool $ok, $obtenido = null): void
{
    global $vs;
    $vs['total']++;
    if (!$ok) {
        $vs['fallos']++;
    }
    printf("  [%s] %s\n", $ok ? 'OK  ' : 'FALLO', $desc);
    if (!$ok && $obtenido !== null) {
        echo '         obtenido: ' . json_encode($obtenido, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}

$COLA = 'Con el bloqueo de ventas sin existencia activo, cada línea tiene que ser de un producto del catálogo.';

// ---------------------------------------------------------------------------
// 1) aplica: solo con la regla activa y ni entrada ni reenvio
// ---------------------------------------------------------------------------
echo "== aplica\n";
chk('aplica con la regla activa', VentaSoloProductos::aplica(true, false, false) === true);
chk('no aplica apagada, en entradas (E34, E41) ni en reenvíos',
    !VentaSoloProductos::aplica(false, false, false)
    && !VentaSoloProductos::aplica(true, true, false)
    && !VentaSoloProductos::aplica(true, false, true));

// ---------------------------------------------------------------------------
// 2) lineasSinProducto
// ---------------------------------------------------------------------------
echo "== lineasSinProducto\n";
chk('sin líneas no hay nada que marcar', VentaSoloProductos::lineasSinProducto([]) === []);
chk('con producto (número o texto) pasa',
    VentaSoloProductos::lineasSinProducto([['product_id' => 12], ['product_id' => '12'], ['product_id' => ' 7 ']]) === []);

$libres = [
    ['description' => 'Uno'],
    ['product_id' => null, 'description' => 'Dos'],
    ['product_id' => '', 'nombre_item' => 'Tres'],
    ['product_id' => 0],
    ['product_id' => '0', 'descripcion' => ' Cinco '],
];
$obt = VentaSoloProductos::lineasSinProducto($libres);
chk('ausente, null, vacío, 0 y "0" son sin producto; lee las tres claves de descripción',
    $obt === [
        ['linea' => 1, 'descripcion' => 'Uno'], ['linea' => 2, 'descripcion' => 'Dos'], ['linea' => 3, 'descripcion' => 'Tres'],
        ['linea' => 4, 'descripcion' => ''], ['linea' => 5, 'descripcion' => 'Cinco'],
    ], $obt);
$obt = VentaSoloProductos::lineasSinProducto([
    ['product_id' => 'abc', 'description' => 'A'], ['product_id' => -3, 'description' => 'B'],
    ['product_id' => false, 'description' => 'C'], ['product_id' => 0.0, 'description' => 'D'], ['product_id' => [], 'description' => 'E'],
]);
chk('un product_id que no es un entero positivo (texto, negativo, false, 0.0, arreglo) no cuenta como producto',
    array_column($obt, 'linea') === [1, 2, 3, 4, 5], $obt);
chk('la descripción sale de description antes que de nombre_item y de descripcion',
    VentaSoloProductos::lineasSinProducto([['description' => 'A', 'nombre_item' => 'B', 'descripcion' => 'C']])[0]['descripcion'] === 'A'
    && VentaSoloProductos::lineasSinProducto([['nombre_item' => 'B', 'descripcion' => 'C']])[0]['descripcion'] === 'B');
$obt = VentaSoloProductos::lineasSinProducto(json_decode('[{"description":"Uno"},{"product_id":5,"description":"Dos"},{"description":"Tres"}]'));
chk('las líneas pueden venir como objetos (json_decode sin asociativo)',
    $obt === [['linea' => 1, 'descripcion' => 'Uno'], ['linea' => 3, 'descripcion' => 'Tres']], $obt);
$obt = VentaSoloProductos::lineasSinProducto(['a' => ['description' => 'Uno'], 'b' => ['product_id' => 2], 'c' => ['description' => 'Tres']]);
chk('el número de línea es la posición (desde 1), no la clave',
    $obt === [['linea' => 1, 'descripcion' => 'Uno'], ['linea' => 3, 'descripcion' => 'Tres']], $obt);

// La factura guardada: una línea escrita que sigue igual no se rechaza (corregir la fecha o el pago de una factura
// vieja no puede pedirle al usuario que reemplace lo que no tocó). Se compara con lo que se guardaría.
$guardada = ['description' => 'Tornillo', 'quantity' => '1.500', 'amount' => '84.7500', 'descuento_monto' => '0.00', 'product_id' => null];
chk('la misma línea escrita de la factura guardada se tolera',
    VentaSoloProductos::lineasSinProducto([['description' => ' Tornillo ', 'quantity' => 1.5, 'amount' => 84.75]], [$guardada]) === []);
chk('también cuando lo guardado es número y lo que llega es texto',
    VentaSoloProductos::lineasSinProducto([['description' => 'Tornillo', 'quantity' => '1.500', 'amount' => '84.7500', 'descuento_monto' => '0.00']],
        [['description' => 'Tornillo', 'quantity' => 1.5, 'amount' => 84.75, 'descuento_monto' => 0, 'product_id' => null]]) === []);
chk('cambiar el precio la deja de tolerar',
    count(VentaSoloProductos::lineasSinProducto([['description' => 'Tornillo', 'quantity' => 1.5, 'amount' => 90]], [$guardada])) === 1);
chk('cambiar la cantidad la deja de tolerar',
    count(VentaSoloProductos::lineasSinProducto([['description' => 'Tornillo', 'quantity' => 2, 'amount' => 84.75]], [$guardada])) === 1);
chk('cambiar el descuento la deja de tolerar',
    count(VentaSoloProductos::lineasSinProducto([['description' => 'Tornillo', 'quantity' => 1.5, 'amount' => 84.75, 'descuento_monto' => 5]], [$guardada])) === 1);
chk('cambiar la descripción la deja de tolerar',
    count(VentaSoloProductos::lineasSinProducto([['description' => 'Tornillo 2"', 'quantity' => 1.5, 'amount' => 84.75]], [$guardada])) === 1);
$dos = ['description' => 'Tornillo', 'quantity' => 1.5, 'amount' => 84.75];
chk('una guardada tolera una sola entrante',
    VentaSoloProductos::lineasSinProducto([$dos, $dos], [$guardada]) === [['linea' => 2, 'descripcion' => 'Tornillo']]);
chk('con dos guardadas iguales se toleran dos entrantes y la tercera no',
    VentaSoloProductos::lineasSinProducto([$dos, $dos, $dos], [$guardada, $guardada]) === [['linea' => 3, 'descripcion' => 'Tornillo']]);
chk('una guardada con producto no tolera una escrita',
    count(VentaSoloProductos::lineasSinProducto([$dos], [['product_id' => 5] + $guardada])) === 1);
$obt = VentaSoloProductos::lineasSinProducto(
    [['description' => 'Clavo', 'quantity' => 1, 'amount' => 5], ['product_id' => 9], $dos, ['description' => 'Martillo nuevo', 'quantity' => 1, 'amount' => 700]],
    [$guardada, ['description' => 'Clavo', 'quantity' => '1.000', 'amount' => '5.0000', 'product_id' => null]]);
chk('en una factura mezclada solo se marca la línea escrita que es nueva, con su número',
    $obt === [['linea' => 4, 'descripcion' => 'Martillo nuevo']], $obt);
chk('sin cantidad se guarda 1: una línea sin quantity iguala a la guardada con 1.000',
    VentaSoloProductos::lineasSinProducto([['description' => 'Cinta', 'amount' => 10]],
        [['description' => 'Cinta', 'quantity' => '1.000', 'amount' => '10.0000', 'product_id' => null]]) === []);
chk('la cantidad se compara a 3 decimales y el precio a 4, como se guardan',
    VentaSoloProductos::lineasSinProducto([['description' => 'Cable', 'quantity' => 0.30000000000000004, 'amount' => 84.74580000000001]],
        [['description' => 'Cable', 'quantity' => '0.300', 'amount' => '84.7458', 'product_id' => null]]) === []
    && count(VentaSoloProductos::lineasSinProducto([['description' => 'Cable', 'quantity' => 0.3, 'amount' => 84.746]],
        [['description' => 'Cable', 'quantity' => '0.300', 'amount' => '84.7458', 'product_id' => null]])) === 1);
chk('un salto de línea \\r\\n guardado y \\n recibido son la misma descripción',
    VentaSoloProductos::lineasSinProducto([['description' => "Tubo\nPVC", 'quantity' => 1, 'amount' => 10]],
        [['description' => "Tubo\r\nPVC", 'quantity' => '1.000', 'amount' => '10.0000', 'product_id' => null]]) === []);

// ---------------------------------------------------------------------------
// 3) rechazo, cuerpo y revisar
// ---------------------------------------------------------------------------
echo "== rechazo, cuerpo y revisar\n";
$r = VentaSoloProductos::rechazo([['linea' => 2, 'descripcion' => 'Tornillo']]);
chk('el rechazo es un 422 con el código propio',
    $r[0] === 'error' && $r[2] === 422 && $r[3]['codigo'] === 'LINEA_SIN_PRODUCTO' && VentaSoloProductos::CODIGO === 'LINEA_SIN_PRODUCTO', $r);
chk('mensaje de una línea', $r[1] === 'La línea 2 («Tornillo») no tiene producto del catálogo. ' . $COLA, $r[1]);
chk('el rechazo lleva las líneas', $r[3]['lineas'] === [['linea' => 2, 'descripcion' => 'Tornillo']]);
$m3 = VentaSoloProductos::rechazo([['linea' => 1, 'descripcion' => 'A'], ['linea' => 2, 'descripcion' => ''], ['linea' => 3, 'descripcion' => 'C']])[1];
chk('mensaje de varias líneas', $m3 === 'Las líneas 1, 2 y 3 no tienen producto del catálogo. ' . $COLA, $m3);
$m2 = VentaSoloProductos::rechazo([['linea' => 1, 'descripcion' => 'A'], ['linea' => 4, 'descripcion' => 'B']])[1];
chk('mensaje de dos líneas: "1 y 4", sin coma', $m2 === 'Las líneas 1 y 4 no tienen producto del catálogo. ' . $COLA, $m2);
$m1 = VentaSoloProductos::rechazo([['linea' => 4, 'descripcion' => '']])[1];
chk('sin descripción no hay paréntesis', $m1 === 'La línea 4 no tiene producto del catálogo. ' . $COLA, $m1);
$mv = VentaSoloProductos::rechazo([])[1];
chk('sin líneas (no debería pasar) el mensaje no queda roto', $mv === 'Hay líneas sin producto del catálogo. ' . $COLA, $mv);
$largo = str_repeat('Tubo ', 30) . 'final';
$rl = VentaSoloProductos::rechazo([['linea' => 1, 'descripcion' => $largo]]);
chk('un nombre largo se corta en el mensaje (60 caracteres y «…») pero las líneas lo llevan completo',
    str_starts_with($rl[1], 'La línea 1 («' . mb_substr($largo, 0, 60) . '…») no tiene producto del catálogo.')
    && $rl[3]['lineas'][0]['descripcion'] === $largo, $rl[1]);
$rs = VentaSoloProductos::rechazo([['linea' => 1, 'descripcion' => "Tubo PVC\n   de 2 pulgadas"]])[1];
chk('en el mensaje los saltos de línea y espacios seguidos se vuelven un espacio',
    str_starts_with($rs, 'La línea 1 («Tubo PVC de 2 pulgadas») no tiene'), $rs);
chk('un nombre de exactamente 60 caracteres no se corta',
    str_contains(VentaSoloProductos::rechazo([['linea' => 1, 'descripcion' => str_repeat('ñ', 60)]])[1], '«' . str_repeat('ñ', 60) . '»'));

chk('el cuerpo JSON lleva código y líneas',
    VentaSoloProductos::cuerpo($r) === ['status' => false, 'error' => $r[1], 'codigo' => 'LINEA_SIN_PRODUCTO', 'data' => ['lineas' => [['linea' => 2, 'descripcion' => 'Tornillo']]]],
    VentaSoloProductos::cuerpo($r));

chk('revisar: todo con producto pasa', VentaSoloProductos::revisar(true, false, false, [['product_id' => 1]]) === null);
chk('revisar: sin líneas pasa (eso lo dice otra regla)', VentaSoloProductos::revisar(true, false, false, []) === null);
chk('revisar: apagada pasa', VentaSoloProductos::revisar(false, false, false, [['description' => 'x']]) === null);
chk('revisar: entradas y reenvíos pasan',
    VentaSoloProductos::revisar(true, true, false, [['description' => 'x']]) === null
    && VentaSoloProductos::revisar(true, false, true, [['description' => 'x']]) === null);
$rv = VentaSoloProductos::revisar(true, false, false, [['description' => 'x']]);
chk('revisar: una línea escrita se rechaza', $rv !== null && $rv[3]['codigo'] === 'LINEA_SIN_PRODUCTO' && $rv[3]['lineas'] === [['linea' => 1, 'descripcion' => 'x']], $rv);
chk('revisar: pasa las guardadas (la línea escrita que sigue igual no se rechaza)',
    VentaSoloProductos::revisar(true, false, false, [$dos], [$guardada]) === null
    && VentaSoloProductos::revisar(true, false, false, [$dos, $dos], [$guardada]) !== null);

// ---------------------------------------------------------------------------
// 4) guardadasConVariantes: las filas de antes de la migracion 025
// ---------------------------------------------------------------------------
// Hasta la 025 factura_items guardaba la cantidad en INT y el precio con 2 decimales: 1.5 m a 100 quedo como 2 x 100
// con subtotal 150. El papel y el formulario muestran lo que explica el subtotal (EcfDocumento::resolverLinea: 1.5 x 100)
// y el formulario manda eso al guardar. Sin esa segunda version, corregir solo la fecha de una factura asi daria 422.
echo "== guardadasConVariantes\n";
$vieja = ['description' => 'Cable', 'quantity' => '2', 'amount' => '100.00', 'subtotal' => '150.00', 'descuento_monto' => '0.00', 'product_id' => null];
$viejaVista = ['cantidad' => 1.5, 'precio' => 100.0, 'valor' => 150.0, 'descuento' => 0.0, 'origen' => 'cantidad_derivada'];
$g = VentaSoloProductos::guardadasConVariantes([$vieja], [$viejaVista]);
chk('una fila vieja entra con lo guardado y con lo que muestra la pantalla',
    count($g) === 2 && $g[0] === $vieja && $g[1]['quantity'] === 1.5 && $g[1]['amount'] === 100.0
    && $g[1]['description'] === 'Cable' && $g[1]['descuento_monto'] === '0.00', $g);
chk('el formulario manda 1.5 x 100 de esa factura vieja y no se rechaza',
    VentaSoloProductos::lineasSinProducto([['description' => 'Cable', 'quantity' => 1.5, 'amount' => 100]], $g) === []);
chk('lo guardado tal cual (2 x 100) tampoco',
    VentaSoloProductos::lineasSinProducto([['description' => 'Cable', 'quantity' => 2, 'amount' => 100]], $g) === []);
chk('cambiar el precio de esa fila vieja sí la rechaza',
    count(VentaSoloProductos::lineasSinProducto([['description' => 'Cable', 'quantity' => 1.5, 'amount' => 110]], $g)) === 1);
chk('una fila que ya cuadra no duplica su versión',
    count(VentaSoloProductos::guardadasConVariantes([$guardada], [['cantidad' => 1.5, 'precio' => 84.75]])) === 1);
$conProducto = ['description' => 'Clavo', 'quantity' => '1.000', 'amount' => '5.0000', 'product_id' => 9];
$g2 = VentaSoloProductos::guardadasConVariantes([$conProducto, $vieja], [['cantidad' => 1.0, 'precio' => 5.0], $viejaVista]);
chk('las filas con producto no pasan y cada fila usa su propia versión (por posición)',
    count($g2) === 2 && $g2[0] === $vieja && $g2[1]['quantity'] === 1.5, $g2);
chk('sin versiones para una fila (lista corta o vacía), queda solo lo guardado',
    VentaSoloProductos::guardadasConVariantes([$vieja], []) === [$vieja]);
chk('sin filas no hay nada', VentaSoloProductos::guardadasConVariantes([], []) === []);
$g3 = VentaSoloProductos::guardadasConVariantes([$vieja], [['cantidad' => 1.5, 'precio' => 100.0]]);
chk('guardar solo la fecha de la factura vieja (mismas líneas que muestra la pantalla) pasa la revisión',
    VentaSoloProductos::revisar(true, false, false, [['description' => 'Cable', 'quantity' => 1.5, 'amount' => 100, 'unidad_medida' => '43']], $g3) === null);

// ---------------------------------------------------------------------------
// 5) Cableado en los controladores
// ---------------------------------------------------------------------------
// Los controladores piden base de datos y sesion y no se pueden incluir aqui: se leen como texto (lo que importa es el
// orden de las llamadas: antes de gastar el e-NCF, antes de resolver el usuario) y las funciones nuevas se sacan del
// texto y se corren en OTRO proceso de PHP (en este ya hubo salida y http_response_code no deja fijar el codigo), con
// un TenantResolver de mentira que solo dice si el bloqueo esta activo y las demas clases de verdad.
echo "== cableado en los controladores\n";

/** Texto de un archivo del proyecto con saltos de linea LF (o '' si no existe). */
function vs_fuente(string $rutaRelativa): string
{
    $ruta = __DIR__ . '/../' . $rutaRelativa;
    return is_file($ruta) ? str_replace("\r\n", "\n", (string) file_get_contents($ruta)) : '';
}

/** La funcion de nivel superior $nombre tal como esta escrita en $fuente ('' si no esta). */
function vs_funcion(string $fuente, string $nombre): string
{
    return preg_match('/\nfunction ' . preg_quote($nombre, '/') . '\(.*?\n\}\n/s', $fuente, $m) === 1 ? ltrim($m[0], "\n") : '';
}

/** ¿Las marcas aparecen todas en $texto y en ese orden? (strpos da false si falta una: no se compara a ciegas). */
function vs_orden(string $texto, array $marcas): bool
{
    $desde = 0;
    foreach ($marcas as $marca) {
        $pos = strpos($texto, $marca, $desde);
        if ($pos === false) {
            return false;
        }
        $desde = $pos + 1;
    }
    return true;
}

/**
 * Corre $codigo en otro proceso de PHP. Las rutas del codigo extraido de un controlador (__DIR__ . '/../...') se
 * apuntan al src/ de este proyecto, o a $raizSrc (una carpeta sin archivos, para probar una subida incompleta).
 *
 * @return array{0:string,1:string} salida estandar y salida de error
 */
function vs_hijo(string $codigo, ?string $raizSrc = null): array
{
    $raizSrc ??= dirname(__DIR__) . '/src/';
    $codigo = str_replace("__DIR__ . '/../", var_export($raizSrc, true) . " . '", $codigo);
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vs_hijo_' . getmypid() . '_' . mt_rand() . '.php';
    file_put_contents($tmp, "<?php\n" . $codigo);
    $proc = proc_open([PHP_BINARY, $tmp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $salida = $errores = '';
    if (is_resource($proc)) {
        $salida = (string) stream_get_contents($pipes[1]);
        $errores = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    unlink($tmp);
    return [$salida, $errores];
}

$vsTenant = "class TenantResolver { public static bool \$estricto = false; public static function inventarioEstricto(): bool { return self::\$estricto; } }\n";
$vsNoExiste = dirname(__DIR__) . '/src_que_no_existe/';

// --- Factura simple ---
$fs = vs_fuente('src/Controllers/facturaSimpleController.php');
chk('factura simple: se lee facturaSimpleController.php', $fs !== '');
$fsPost = preg_match("/\n    case 'POST':\n.*?\n    case 'PUT':\n/s", $fs, $m) === 1 ? $m[0] : '';
$fsPut = preg_match("/\n    case 'PUT':\n.*?\n    case 'DELETE':\n/s", $fs, $m) === 1 ? $m[0] : '';
chk('factura simple: se encontraron los casos POST y PUT', $fsPost !== '' && $fsPut !== '');
$fsRevisar = vs_funcion($fs, 'fsRevisarSoloProductos');
$fsResponder = vs_funcion($fs, 'fsRespondSinProducto');

chk('POST: revisa las líneas del body DESPUÉS de la cantidad y ANTES de resolver el usuario y guardar',
    str_contains($fsPost, "fsRevisarSoloProductos(\$body['items'])")
    && vs_orden($fsPost, ['problemaCantidadesSimples(', 'fsRevisarSoloProductos(', '$userId = $authUserId', 'createFacturaSimple(']));
preg_match('/\$sinProducto = fsRevisarSoloProductos\(.*?\bbreak;/s', $fsPost, $m);
$bloque = $m[0] ?? '';
chk('POST: el rechazo se audita (facturas-simples / CREATE / success false, con el texto) ANTES de responder 422 con fsRespondSinProducto y salir',
    $bloque !== '' && str_contains($bloque, "'module' => 'facturas-simples'") && str_contains($bloque, "'action' => 'CREATE'")
    && str_contains($bloque, "'success' => false") && str_contains($bloque, "'error_message' => \$sinProducto[1]")
    && vs_orden($bloque, ['AuditLogger::log(', 'fsRespondSinProducto($sinProducto)', 'break;']), $bloque);
chk('PUT: solo revisa si el PUT reemplaza las líneas (isset items) y le pasa las líneas guardadas',
    str_contains($fsPut, "\$sinProducto = isset(\$body['items']) ? fsRevisarSoloProductos(\$body['items'], \$previa['items'] ?? []) : null;"));
chk('PUT: la revisión va DESPUÉS de la cantidad y ANTES del crédito y de actualizar',
    vs_orden($fsPut, ['problemaCantidadesSimples(', 'fsRevisarSoloProductos(', 'fsValidarCredito(', 'updateFacturaSimple(']));
preg_match('/\$sinProducto = isset\(.*?\bbreak;/s', $fsPut, $m);
$bloque = $m[0] ?? '';
chk('PUT: el rechazo se audita (facturas-simples / UPDATE / success false, con el id) ANTES de responder 422 y salir',
    $bloque !== '' && str_contains($bloque, "'module' => 'facturas-simples'") && str_contains($bloque, "'action' => 'UPDATE'")
    && str_contains($bloque, "'entity_id' => \$id") && str_contains($bloque, "'success' => false")
    && vs_orden($bloque, ['AuditLogger::log(', 'fsRespondSinProducto($sinProducto)', 'break;']), $bloque);
chk('la clase no se carga al inicio del archivo: solo dentro de fsRevisarSoloProductos (una subida incompleta no afecta a quien no usa el bloqueo)',
    $fsRevisar !== '' && !str_contains(str_replace($fsRevisar, '', $fs), 'VentaSoloProductos.php'));
chk('el interruptor de la regla se lee dentro de la función: POST y PUT siguen leyéndolo una sola vez, para la existencia',
    str_contains($fsRevisar, 'TenantResolver::inventarioEstricto()')
    && substr_count($fsPost, 'TenantResolver::inventarioEstricto()') === 1 && substr_count($fsPut, 'TenantResolver::inventarioEstricto()') === 1);

if ($fsResponder !== '') {
    $codigoR = "require_once " . var_export(dirname(__DIR__) . '/src/Utils/VentaSoloProductos.php', true) . ";\n" . $fsResponder
        . "\nfsRespondSinProducto(VentaSoloProductos::rechazo([['linea' => 2, 'descripcion' => 'Tornillo']]));\necho \"\\n\" . http_response_code();\n";
    [$salida] = vs_hijo($codigoR);
    $partes = explode("\n", rtrim($salida, "\n"));
    $codigoHttp = (int) array_pop($partes);
    $json = json_decode(implode("\n", $partes), true);
    chk('fsRespondSinProducto: responde 422 con status false, el mensaje, el código y data.lineas',
        $codigoHttp === 422 && is_array($json) && $json['status'] === false && $json['codigo'] === 'LINEA_SIN_PRODUCTO'
        && str_starts_with($json['error'], 'La línea 2 («Tornillo») no tiene producto del catálogo.')
        && $json['data']['lineas'] === [['linea' => 2, 'descripcion' => 'Tornillo']], $salida);
} else {
    chk('fsRespondSinProducto: existe', false);
}

if ($fsRevisar !== '') {
    $vieja = ['id' => 7, 'description' => 'Cable', 'quantity' => '2.000', 'amount' => '100.0000', 'subtotal' => '150.00',
        'descuento_monto' => '0.00', 'product_id' => null, 'unidad_medida' => '43'];
    $conProducto = ['id' => 8, 'description' => 'Clavo', 'quantity' => '1.000', 'amount' => '5.0000', 'subtotal' => '5.00',
        'descuento_monto' => '0.00', 'product_id' => '9', 'unidad_medida' => '43'];
    $codigoH = $vsTenant . $fsRevisar . "\n" . '$vieja = ' . var_export($vieja, true) . ";\n" . '$clavo = ' . var_export($conProducto, true) . ";\n"
        . <<<'FIN'
$r = [];
$escrita = [['description' => 'Tornillo', 'quantity' => 1, 'amount' => 5]];
TenantResolver::$estricto = false;
$r['apagado'] = fsRevisarSoloProductos($escrita);
TenantResolver::$estricto = true;
$r['conProducto'] = fsRevisarSoloProductos([['product_id' => 9, 'quantity' => 1, 'amount' => 5]]);
$r['escrita'] = fsRevisarSoloProductos($escrita);
// PUT: la factura vieja (1.5 m guardado como 2 x 100, subtotal 150) con lo que muestra el formulario y con lo guardado
$r['viejaComoLaMuestra'] = fsRevisarSoloProductos([['description' => 'Cable', 'quantity' => 1.5, 'amount' => 100], ['product_id' => 9, 'description' => 'Clavo', 'quantity' => 1, 'amount' => 5]], [$vieja, $clavo]);
$r['viejaComoSeGuardo'] = fsRevisarSoloProductos([['description' => 'Cable', 'quantity' => 2, 'amount' => 100]], [$vieja]);
$r['viejaTocada'] = fsRevisarSoloProductos([['description' => 'Cable', 'quantity' => 1.5, 'amount' => 110]], [$vieja]);
$r['viejaMasUnaNueva'] = fsRevisarSoloProductos([['description' => 'Cable', 'quantity' => 1.5, 'amount' => 100], ['description' => 'Martillo', 'quantity' => 1, 'amount' => 700]], [$vieja]);
echo json_encode($r);
FIN;
    [$salida, $errores] = vs_hijo($codigoH);
    $r = json_decode($salida, true);
    chk('fsRevisarSoloProductos corre: la salida del proceso es JSON', is_array($r), [$salida, $errores]);
    $r = is_array($r) ? $r : [];
    chk('con el bloqueo apagado no revisa nada', array_key_exists('apagado', $r) && $r['apagado'] === null);
    chk('con el bloqueo activo, una factura de productos pasa', array_key_exists('conProducto', $r) && $r['conProducto'] === null);
    chk('con el bloqueo activo, una línea escrita se rechaza: 422 y código propio',
        ($r['escrita'][2] ?? null) === 422 && ($r['escrita'][3]['codigo'] ?? null) === 'LINEA_SIN_PRODUCTO'
        && ($r['escrita'][3]['lineas'] ?? null) === [['linea' => 1, 'descripcion' => 'Tornillo']], $r['escrita'] ?? null);
    chk('PUT de una factura anterior a la 025: guardar con lo que muestra el formulario (1.5 x 100) no se rechaza',
        array_key_exists('viejaComoLaMuestra', $r) && $r['viejaComoLaMuestra'] === null, $r['viejaComoLaMuestra'] ?? null);
    chk('PUT de esa factura con lo guardado tal cual (2 x 100) tampoco', array_key_exists('viejaComoSeGuardo', $r) && $r['viejaComoSeGuardo'] === null);
    chk('PUT que cambia el precio de la línea escrita antigua se rechaza', ($r['viejaTocada'][3]['lineas'] ?? null) === [['linea' => 1, 'descripcion' => 'Cable']], $r['viejaTocada'] ?? null);
    chk('PUT que deja la línea antigua y agrega una escrita nueva: solo se rechaza la nueva, con su número',
        ($r['viejaMasUnaNueva'][3]['lineas'] ?? null) === [['linea' => 2, 'descripcion' => 'Martillo']], $r['viejaMasUnaNueva'] ?? null);

    // Subida incompleta: el controlador nuevo y la clase sin subir. La factura sigue su camino y queda anotado.
    [$salida, $errores] = vs_hijo($vsTenant . $fsRevisar . "\nTenantResolver::\$estricto = true;\nvar_dump(fsRevisarSoloProductos([['description' => 'x']]));\n", $vsNoExiste);
    chk('si la clase no está (subida incompleta) no frena la factura y lo anota en el log con [inventario]',
        trim($salida) === 'NULL' && str_contains($errores, '[inventario]'), [$salida, $errores]);
} else {
    chk('factura simple: existe fsRevisarSoloProductos(array $items, array $guardadas = []): ?array', false);
}

// --- e-CF ---
$ctl = vs_fuente('src/Controllers/facturaController.php');
chk('e-CF: se lee facturaController.php', $ctl !== '');
$emitir = vs_funcion($ctl, 'emitirFacturaEcf');
$ecfRevisar = vs_funcion($ctl, 'revisarSoloProductos');
$ecfResponder = vs_funcion($ctl, 'respondSinProducto');
chk('e-CF: se encontró emitirFacturaEcf', $emitir !== '');
$posGuarda = strpos($emitir, 'No se pudo calcular el total de la factura');
$posSin = strpos($emitir, 'revisarSoloProductos($items, $tipoEcf, $reenvioDe)');
$posExist = strpos($emitir, 'verificarVentaEcf(');
$posPayload = strpos($emitir, '$payload = [');
$posEmitir = strpos($emitir, '->emitir(');
chk('e-CF: la revisión se llama UNA vez, con los ítems ya normalizados, el tipo y el reenvío',
    substr_count($emitir, 'revisarSoloProductos(') === 1 && $posSin !== false);
chk('e-CF: va DESPUÉS de la guarda del total, antes de la existencia, de armar el payload y de emitir (antes de gastar el e-NCF)',
    $posGuarda !== false && $posSin !== false && $posExist !== false && $posPayload !== false && $posEmitir !== false
    && $posGuarda < $posSin && $posSin < $posExist && $posExist < $posPayload && $posPayload < $posEmitir, [$posGuarda, $posSin, $posExist, $posPayload, $posEmitir]);
chk('e-CF: corre también con strict_input (no hay ningún strictInput entre la guarda del total y la revisión)',
    $posGuarda !== false && $posSin !== false && !str_contains(substr($emitir, $posGuarda, $posSin - $posGuarda), 'strictInput'));
preg_match('/\$sinProducto = revisarSoloProductos\(.*?\n    \}\n/s', $emitir, $m);
$bloque = $m[0] ?? '';
chk('e-CF: el rechazo se audita (facturas / EMIT / success false, con el texto) ANTES de responder 422 y de salir con return (antes de reservar el e-NCF)',
    $bloque !== '' && str_contains($bloque, "'module' => 'facturas'") && str_contains($bloque, "'action' => 'EMIT'")
    && str_contains($bloque, "'success' => false") && str_contains($bloque, "'error_message' => \$sinProducto[1]")
    && vs_orden($bloque, ['AuditLogger::log(', 'respondSinProducto($sinProducto)', 'return;']), $bloque);
chk('e-CF: la clase no se carga al inicio del archivo: solo dentro de revisarSoloProductos',
    $ecfRevisar !== '' && !str_contains(str_replace($ecfRevisar, '', $ctl), 'VentaSoloProductos.php'));
chk('e-CF: hay una sola llamada a ->emitir( en el archivo (la regla no agrega una segunda emisión)', substr_count($ctl, '->emitir(') === 1);

if ($ecfResponder !== '') {
    $codigoR = "require_once " . var_export(dirname(__DIR__) . '/src/Utils/VentaSoloProductos.php', true) . ";\n" . $ecfResponder
        . "\nrespondSinProducto(VentaSoloProductos::rechazo([['linea' => 1, 'descripcion' => '']]));\necho \"\\n\" . http_response_code();\n";
    [$salida] = vs_hijo($codigoR);
    $partes = explode("\n", rtrim($salida, "\n"));
    $codigoHttp = (int) array_pop($partes);
    $json = json_decode(implode("\n", $partes), true);
    chk('respondSinProducto: responde 422 con status false, el mensaje, el código y data.lineas',
        $codigoHttp === 422 && is_array($json) && $json['status'] === false && $json['codigo'] === 'LINEA_SIN_PRODUCTO'
        && str_starts_with($json['error'], 'La línea 1 no tiene producto del catálogo.')
        && $json['data']['lineas'] === [['linea' => 1, 'descripcion' => '']], $salida);
} else {
    chk('respondSinProducto: existe', false);
}

if ($ecfRevisar !== '') {
    $codigoE = $vsTenant . $ecfRevisar . "\n" . <<<'FIN'
$r = [];
$escrita = [['nombre_item' => 'Tornillo', 'cantidad' => 1, 'precio_unitario' => 5]];
$conProducto = [['nombre_item' => 'Tornillo', 'product_id' => 9, 'cantidad' => 1, 'precio_unitario' => 5]];
TenantResolver::$estricto = false;
$r['apagado'] = revisarSoloProductos($escrita, '31', null);
TenantResolver::$estricto = true;
$r['e31'] = revisarSoloProductos($escrita, '31', null);
$r['e32'] = revisarSoloProductos($escrita, '32', null);
$r['e33'] = revisarSoloProductos($escrita, '33', null);
$r['e34'] = revisarSoloProductos($escrita, '34', null);
$r['e41'] = revisarSoloProductos($escrita, '41', null);
$r['reenvio'] = revisarSoloProductos($escrita, '31', 123);
$r['conProducto'] = revisarSoloProductos($conProducto, '31', null);
echo json_encode($r);
FIN;
    [$salida, $errores] = vs_hijo($codigoE);
    $r = json_decode($salida, true);
    chk('revisarSoloProductos corre: la salida del proceso es JSON', is_array($r), [$salida, $errores]);
    $r = is_array($r) ? $r : [];
    chk('e-CF con el bloqueo apagado no revisa nada', array_key_exists('apagado', $r) && $r['apagado'] === null);
    chk('e-CF E31, E32 y E33 con una línea escrita se rechazan (422, código propio, línea 1 con su nombre)',
        ($r['e31'][2] ?? null) === 422 && ($r['e32'][2] ?? null) === 422 && ($r['e33'][2] ?? null) === 422
        && ($r['e31'][3]['codigo'] ?? null) === 'LINEA_SIN_PRODUCTO' && ($r['e31'][3]['lineas'] ?? null) === [['linea' => 1, 'descripcion' => 'Tornillo']], $r['e31'] ?? null);
    chk('e-CF E34 (nota de crédito) y E41 (compras) quedan exentos: aceptan líneas escritas',
        array_key_exists('e34', $r) && $r['e34'] === null && array_key_exists('e41', $r) && $r['e41'] === null);
    chk('e-CF el reenvío de un rechazado queda exento', array_key_exists('reenvio', $r) && $r['reenvio'] === null);
    chk('e-CF con producto pasa', array_key_exists('conProducto', $r) && $r['conProducto'] === null);
    [$salida, $errores] = vs_hijo($vsTenant . $ecfRevisar . "\nTenantResolver::\$estricto = true;\nvar_dump(revisarSoloProductos([['nombre_item' => 'x']], '31', null));\n", $vsNoExiste);
    chk('e-CF si la clase no está (subida incompleta) no frena la emisión y lo anota en el log con [inventario]',
        trim($salida) === 'NULL' && str_contains($errores, '[inventario]'), [$salida, $errores]);
} else {
    chk('e-CF: existe revisarSoloProductos(array $items, string $tipoEcf, ?int $reenvioDe): ?array', false);
}

// ---------------------------------------------------------------------------
// Cierre (cada ronda de pruebas agrega su seccion justo encima de este bloque)
// ---------------------------------------------------------------------------
printf("\n%d de %d pruebas OK\n", $vs['total'] - $vs['fallos'], $vs['total']);
exit($vs['fallos'] === 0 ? 0 : 1);
