<?php
/**
 * test_gastos_envio_cableado.php — Que el envio diferido de gastos este cableado donde debe: el 606, la bandera de
 * capacidad y el orden de las ramas del controlador y del modelo. Las decisiones puras tienen su suite
 * (test_gastos_envio_reglas.php) y el reclamo/envio/cierre la suya (test_gastos_envio_diferido.php).
 *
 * Origen (2026-12-12): un comprobante guardado «Por emitir» (alta con emitir:false) se envia despues con
 * POST /api/gastos/{id}/emitir. Lo que esta suite fija:
 *   A) 606: Reporte606Model::fetchGastos deja fuera PENDIENTE_EMISION (sin e-NCF no hay comprobante que declarar) y deja
 *      pasar todo lo demas, incluido ERROR (entra con su advertencia: es el aviso para conciliar) y los de estado nulo.
 *      Corre sobre SQLite en memoria (se salta con aviso si falta pdo_sqlite).
 *   B) Cableado, por el texto de los archivos (el controlador y el modelo hablan con MySQL y con la DGII y no se cargan
 *      aqui): la bandera gastos_envio_diferido de /api/branding; la ruta /emitir va ANTES del alta; un emitir ilegible es
 *      422 y no «enviar de todos modos»; en createGasto el guardado sin enviar va ANTES del guard de emision y no pone aviso;
 *      un valor ilegible en el modelo no envia (el lado recuperable); la bitacora distingue enviar de registrar sin enviar.
 *
 * Uso:
 *   php tools/test_gastos_envio_cableado.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';

/** Texto de un archivo del repo con los fines de linea normalizados a \n. */
function cb_leer(string $ruta): string
{
    $texto = file_get_contents(__DIR__ . '/../' . $ruta);
    return $texto === false ? '' : str_replace("\r\n", "\n", $texto);
}

/** El cuerpo de una funcion: desde su firma hasta la siguiente que empiece en la misma sangria (o el fin del archivo). */
function cb_cuerpo(string $texto, string $firma, string $siguiente): string
{
    $ini = strpos($texto, $firma);
    if ($ini === false) {
        return '';
    }
    $fin = strpos($texto, $siguiente, $ini + strlen($firma));
    return substr($texto, $ini, ($fin === false ? strlen($texto) : $fin) - $ini);
}

// ---------------------------------------------------------------------------
echo "A) 606: fetchGastos deja fuera lo «Por emitir»\n";
if (!extension_loaded('pdo_sqlite')) {
    echo "  (SALTADA: falta pdo_sqlite; la parte A no corre)\n";
} else {
    require_once __DIR__ . '/../src/Models/Reporte606Model.php';

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE gastos (id INTEGER PRIMARY KEY AUTOINCREMENT, tipo_gasto, tipo_bienes_servicios, ncf, rnc_proveedor, nombre_proveedor,
                fecha, subtotal, itbis, total, categoria, es_auto_emision, ambiente, estado_dgii)');
    $etiqueta = [];   // id => que fila era
    $gasto = static function (string $nombre, ?string $estado, string $fecha = '2026-12-10', ?string $ambiente = 'ecf') use ($pdo, &$etiqueta): void {
        $pdo->prepare("INSERT INTO gastos (tipo_gasto, tipo_bienes_servicios, ncf, rnc_proveedor, nombre_proveedor, fecha, subtotal, itbis, total,
                         categoria, es_auto_emision, ambiente, estado_dgii)
                       VALUES ('E41', '02', NULL, '131793916', 'Proveedor de prueba', :f, 1000, 180, 1180, 'facturas_proveedores', 1, :a, :e)")
            ->execute([':f' => $fecha, ':a' => $ambiente, ':e' => $estado]);
        $etiqueta[(int) $pdo->lastInsertId()] = $nombre;
    };
    $gasto('pendiente', 'PENDIENTE_EMISION');
    $gasto('error', 'ERROR');
    $gasto('registrado', 'REGISTRADO');
    $gasto('aceptado', 'ACEPTADO');
    $gasto('estado nulo', null);
    $gasto('registrado fuera del periodo', 'REGISTRADO', '2026-11-30');
    $gasto('pendiente fuera del periodo', 'PENDIENTE_EMISION', '2027-01-01');
    $gasto('pendiente sin ambiente', 'PENDIENTE_EMISION', '2026-12-10', null);
    $gasto('registrado sin ambiente', 'REGISTRADO', '2026-12-10', null);
    $gasto('registrado de certecf', 'REGISTRADO', '2026-12-10', 'certecf');
    $gasto('pendiente de certecf', 'PENDIENTE_EMISION', '2026-12-10', 'certecf');

    $modelo = (new ReflectionClass('Reporte606Model'))->newInstanceWithoutConstructor();
    (new ReflectionProperty('Reporte606Model', 'conexion'))->setValue($modelo, $pdo);
    $fetch = new ReflectionMethod('Reporte606Model', 'fetchGastos');
    $nombres = static function (array $filas) use ($etiqueta): array {
        $n = array_map(static fn (array $f): string => $etiqueta[(int) $f['id']], $filas);
        sort($n);
        return $n;
    };

    $conAmbiente = $nombres($fetch->invoke($modelo, '2026-12-01', '2026-12-31', 'ecf'));
    wa_chk('con el ambiente ecf entran ERROR, REGISTRADO, ACEPTADO, el de estado nulo y el sin ambiente (en el periodo)',
        $conAmbiente === ['aceptado', 'error', 'estado nulo', 'registrado', 'registrado sin ambiente'], $conAmbiente);
    wa_chk('ninguna fila PENDIENTE_EMISION entra (ni con ambiente, ni sin el, ni de otro ambiente)',
        array_intersect($conAmbiente, ['pendiente', 'pendiente sin ambiente', 'pendiente de certecf', 'pendiente fuera del periodo']) === [], $conAmbiente);
    wa_chk('ERROR sigue entrando: es el aviso para conciliar un envio dudoso', in_array('error', $conAmbiente, true));
    wa_chk('lo que esta fuera del periodo sigue fuera', !in_array('registrado fuera del periodo', $conAmbiente, true));
    wa_chk('el filtro de ambiente sigue igual: lo de certecf queda fuera de ecf', !in_array('registrado de certecf', $conAmbiente, true));

    $sinFiltro = $nombres($fetch->invoke($modelo, '2026-12-01', '2026-12-31', null));
    wa_chk('sin filtro de ambiente entra todo lo del periodo menos lo pendiente (incluido certecf)',
        $sinFiltro === ['aceptado', 'error', 'estado nulo', 'registrado', 'registrado de certecf', 'registrado sin ambiente'], $sinFiltro);
}

// ---------------------------------------------------------------------------
echo "\nB) Cableado (por el texto de los archivos)\n";
$branding = cb_leer('src/Controllers/brandingController.php');
$ctrl = cb_leer('src/Controllers/gastosController.php');
$modelo606 = cb_leer('src/Models/Reporte606Model.php');
$modeloGasto = cb_leer('src/Models/gastoModel.php');
wa_chk('se leyeron los cuatro archivos', $branding !== '' && $ctrl !== '' && $modelo606 !== '' && $modeloGasto !== '');

echo "\n  /api/branding\n";
wa_chk('devuelve gastos_envio_diferido => true (capacidad del codigo: sin ella el front no ofrece el interruptor ni el boton)',
    preg_match("/'gastos_envio_diferido'\\s*=>\\s*true\\s*,/", $branding) === 1);

echo "\n  gastosController: la ruta /emitir\n";
$posPost = strpos($ctrl, "case 'POST':");
$posRuta = strpos($ctrl, 'if ($isEmitirRequest)');
$posAlta = strpos($ctrl, '$gastoModel->createGasto(');
wa_chk('el controlador conoce la ruta POST /gastos/{id}/emitir', preg_match('~preg_match\(\'#/gastos/\(\\\\d\+\)/emitir#\', \$path, \$emitirM\)~', $ctrl) === 1);
wa_chk('la rama de /emitir esta dentro del POST y va ANTES de la creacion',
    $posPost !== false && $posRuta !== false && $posAlta !== false && $posPost < $posRuta && $posRuta < $posAlta, [$posPost, $posRuta, $posAlta]);
wa_chk('la rama de /emitir llama a handleGastoEmitir y corta (no cae en las validaciones del alta)',
    preg_match('/if \(\$isEmitirRequest\) \{\s*handleGastoEmitir\(\(int\) \$emitirM\[1\], \$gastoModel, [^;]*\);\s*break;\s*\}/', $ctrl) === 1);
wa_chk('el comentario de rutas del encabezado la documenta', str_contains($ctrl, 'POST /api/gastos/{id}/emitir'));

echo "\n  gastosController: el alta\n";
$posLeer = strpos($ctrl, 'GastoEnvioReglas::leerEmitir($body)');
wa_chk('el alta lee emitir con leerEmitir ANTES de crear', $posLeer !== false && $posAlta !== false && $posLeer < $posAlta, [$posLeer, $posAlta]);
wa_chk('un emitir que no se entiende responde 422 con su texto y corta (no es «enviar de todos modos»)',
    preg_match('/\$emitir = GastoEnvioReglas::leerEmitir\(\$body\);\s*if \(\$emitir === null\) \{\s*gastoRespond\(false, \'El valor de «emitir» no es válido: usa true o false\.\', 422\);\s*break;\s*\}/u', $ctrl) === 1);
wa_chk('el valor ya normalizado a booleano viaja al modelo en $body[\'emitir\']',
    $posLeer !== false && ($posNorm = strpos($ctrl, "\$body['emitir'] = \$emitir;")) !== false && $posNorm > $posLeer && $posNorm < $posAlta);
wa_chk('la bitacora registra EMIT solo cuando de verdad se envia, y «sin enviar» como CREATE',
    str_contains($ctrl, '$envia = $auto && !$sinEnviar;') && str_contains($ctrl, 'GastoEnvioReglas::guardarSinEnviar($tipoAlta, $emitir)')
    && str_contains($ctrl, 'Gasto registrado sin enviar a la DGII')
    && preg_match("/'action' => \\\$envia \\? 'EMIT' : 'CREATE'/", $ctrl) === 1);

echo "\n  gastosController::handleGastoEmitir\n";
$handler = cb_cuerpo($ctrl, 'function handleGastoEmitir(', "\nfunction ");
wa_chk('existe handleGastoEmitir(int $gastoId, gastoModel $gastoModel, ?int $userId): void', str_contains($ctrl, 'function handleGastoEmitir(int $gastoId, gastoModel $gastoModel, ?int $userId): void'));
wa_chk('arma GastoEnvioDiferido con la conexion del tenant', $handler !== '' && str_contains($handler, 'new GastoEnvioDiferido(') && str_contains($handler, 'Database::getInstance()->getConnection()'));
wa_chk('el emisor es el adaptador del modelo y el reloj da la hora RD con un formato Y-m-d H:i:s',
    str_contains($handler, '$gastoModel->emitirGastoGuardado($gasto, $hoy)') && str_contains($handler, "date('Y-m-d H:i:s')"));
wa_chk('pasa el ambiente activo y si el envio esta habilitado',
    str_contains($handler, '->enviar($gastoId, $gastoModel->getActiveAmbiente(), $gastoModel->envioHabilitado())'));
wa_chk('responde con el http del resultado y 200 con el gasto', str_contains($handler, "gastoRespond(true, \$r['gasto'], 200)") && str_contains($handler, "gastoRespond(false, \$r['mensaje'], \$r['http'])"));
wa_chk('registra en la bitacora (modulo gastos, accion EMIT) cuando se envio o cuando el emisor llego a correr',
    str_contains($handler, "'module' => 'gastos'") && str_contains($handler, "'action' => 'EMIT'") && preg_match('/\$r\[\'ok\'\]\s*\|\|\s*\$r\[\'intento\'\]/', $handler) === 1);
wa_chk('si el envio fallo, la bitacora lleva el detalle tecnico en error_message (no el texto del usuario)',
    str_contains($handler, "(string) (\$r['detalle'] ?? \$r['mensaje'])"));
wa_chk('un envio que fallo nunca es conforme: $conforme exige $r[\'ok\']',
    str_contains($handler, "\$conforme = \$r['ok'] && GastoEnvioReglas::envioConforme("));
wa_chk('el handler no crea ni toca el alta (no llama a createGasto)', $handler !== '' && !str_contains($handler, 'createGasto('));

// El 200 tambien sale cuando la DGII contesto «rechazado» o sin veredicto: la bitacora no lo anota como un envio exitoso.
wa_chk('la bitacora de /emitir toma success de envioConforme (rechazado o sin veredicto no es exito)',
    str_contains($handler, 'GastoEnvioReglas::envioConforme(') && preg_match("/'success' => \\\$conforme,/", $handler) === 1);
wa_chk('...y su descripcion y su error dicen lo que respondio la DGII cuando no es conforme',
    str_contains($handler, 'pero la DGII respondió') && str_contains($handler, "'La DGII respondió "));

echo "\n  gastoModel\n";
$crear = cb_cuerpo($modeloGasto, 'public function createGasto(', 'private function avisoFalloEmision(');
wa_chk('createGasto se leyo', $crear !== '');
wa_chk('carga GastoEnvioReglas arriba del archivo', preg_match("~require_once\\(__DIR__ \\. '/\\.\\./Utils/Gastos/GastoEnvioReglas\\.php'\\);~", $modeloGasto) === 1);
wa_chk('un emitir ilegible NO envia: leerEmitir(...) ?? false (el lado recuperable)', str_contains($crear, '$emitir = GastoEnvioReglas::leerEmitir($data) ?? false;'));
$posSinEnviar = strpos($crear, 'GastoEnvioReglas::guardarSinEnviar($tipoGasto, $emitir)');
$posGuard = strpos($crear, 'if (!$this->emissionEnabled())');
$posRecibido = strpos($crear, 'if (!$esAutoEmision)');
wa_chk('el guardado sin enviar va DESPUES del return de los recibidos y ANTES del guard de emision',
    $posRecibido !== false && $posSinEnviar !== false && $posGuard !== false && $posRecibido < $posSinEnviar && $posSinEnviar < $posGuard, [$posRecibido, $posSinEnviar, $posGuard]);
$tramo = ($posSinEnviar !== false && $posGuard !== false) ? substr($crear, $posSinEnviar, $posGuard - $posSinEnviar) : '';
wa_chk('...lo guarda PENDIENTE_EMISION, sin numero', str_contains($tramo, "\$g['estado_dgii'] = GastoEnvioReglas::PENDIENTE;") && str_contains($tramo, "\$g['ncf'] = null;"));
wa_chk('...y NO pone aviso (guardarlo asi fue lo que se pidio, no un fallo)', $tramo !== '' && !str_contains($tramo, "'aviso'"));
wa_chk('el guard apagado conserva su aviso de siempre', preg_match("/emissionEnabled\\(\\)\\) \\{.*?'aviso'\\]/s", $crear) === 1);
wa_chk('envioHabilitado() envuelve el guard', preg_match('/public function envioHabilitado\(\): bool\s*\{\s*return \$this->emissionEnabled\(\);\s*\}/', $modeloGasto) === 1);
$adaptador = cb_cuerpo($modeloGasto, 'public function emitirGastoGuardado(array $gasto, string $hoy): array', "\n    /**");
wa_chk('emitirGastoGuardado(array $gasto, string $hoy) llama a emitirGastoDgii con la fecha del envio',
    $adaptador !== '' && str_contains($adaptador, '$this->emitirGastoDgii(') && str_contains($adaptador, "['fecha' => \$hoy]"), $adaptador);

wa_fin();
