<?php
// CRUD de facturas NO electronicas (no e-CF).
// Ruta: /api/facturas-simples
//   GET    /api/facturas-simples              -> lista paginada (?page,?pageSize,?query)
//   GET    /api/facturas-simples/stats         -> cuantas hay y cuanto suman (total, por mes y por dia), para el dashboard
//   GET    /api/facturas-simples/{id}          -> una factura con sus lineas
//   GET    /api/facturas-simples?id={id}       -> idem
//   GET    /api/facturas-simples/{id}/pdf      -> PDF de la factura guardada (?format=download|base64|datos, ?formato=pos|pos76|pos72)
//   POST   /api/facturas-simples              -> crear
//   POST   /api/facturas-simples/preview      -> PDF previo sin guardar (?format=download|base64|datos, ?formato=pos|pos76|pos72;
//                                               factura_id opcional en el body: la que se edita, para juzgar las cantidades como el PUT)
//   PUT    /api/facturas-simples/{id}          -> actualizar (id tambien valido en el body)
//   DELETE /api/facturas-simples/{id}          -> eliminar (id tambien valido en el body)
//
// Una "factura simple" es una factura interna que NO se emitio a la DGII
// (tipo_ecf IS NULL). El modelo nunca toca un e-CF emitido por esta via.
//
// Existencia: con "Bloquear ventas sin existencia" encendido para la empresa
// (TenantResolver::inventarioEstricto), POST y PUT (cuando reemplazan las lineas)
// revisan y descuentan el inventario DENTRO de la transaccion de la factura: si
// falta existencia no se guarda nada y se responde 422 con codigo STOCK_INSUFICIENTE
// y data.faltantes (spec 4.4). Apagado, todo sigue como siempre (descuento despues
// de guardar, sin revision).
//
// Solo productos del catalogo: con el mismo bloqueo encendido, cada linea de POST y
// PUT (cuando reemplaza las lineas) es de un producto del catalogo, porque una linea
// escrita a mano no mueve el inventario (VentaSoloProductos). Una linea sin product_id
// se rechaza con 422, codigo LINEA_SIN_PRODUCTO y data.lineas (cuales), antes de guardar
// nada. El PUT tolera la linea escrita que la factura ya tenia y no se toco.
//
// Cargos y abonos (migracion 045, FacturaSimpleAjustes): las empresas con la hoja de cotizacion «ferreteria»
// mandan en POST, PUT y la vista previa `ajustes: {cargos_bancarios, manejo_bancario, mano_obra, abono,
// retencion_isr: bool}`, el grupo «Cargos y abonos» de su cotizacion (sin descuento ni ITBIS aparte). El
// Total que se guarda es Subtotal + cargos + manejo + mano de obra y el `total` del cuerpo se ignora; la
// retencion (5% del Subtotal) y el abono no lo cambian, y el abono no puede pasar de lo adeudado (422). En el
// PUT, sin la llave se conservan los guardados y con ella se reemplazan; el GET devuelve `ajustes` como
// objeto. Las demas empresas pueden mandar la llave en ceros (se ignora); con un monto, 422.
//
// ?formato=pos (o 80mm/tirilla) devuelve la tirilla termica de 80 mm en vez de
// la hoja carta; pos76 y pos72, la de ese ancho. Mismo contenido, otro papel.
// Con format=datos, en vez del PDF de la tirilla devuelve sus datos para
// imprimirla como pagina web. Ver RepresentacionImpresa.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-API-KEY, Authorization, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE');
header('Allow: GET, POST, OPTIONS, PUT, DELETE');
header('content-type: application/json; charset=utf-8');

require_once __DIR__ . '/../Models/facturaModel.php';
require_once __DIR__ . '/../Models/clientModel.php';
require_once __DIR__ . '/../Middleware/AuthMiddleware.php';
require_once __DIR__ . '/../AuditLogger.php';
require_once __DIR__ . '/../Utils/FacturaSimpleAjustes.php';

$facturaModel = new facturaModel();
$clientModel = new clientModel();
$auth = new AuthMiddleware();

$authUserId = null;
if ($_SERVER['REQUEST_METHOD'] !== 'OPTIONS') {
    $validation = $auth->validateRequest();
    if (!$validation['valid']) {
        $auth->sendUnauthorized($validation['message']);
    }
    $authUserId = $validation['user_id'] ?? null;
}

// Id opcional desde la ruta /facturas-simples/{id}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$pathId = preg_match('#/facturas-simples/(\d+)#', $path, $m) ? (int) $m[1] : null;
// POST /api/facturas-simples/preview -> PDF previo (sin guardar). "preview" no
// es numerico, asi que nunca colisiona con la ruta /{id}.
$isPreview = (bool) preg_match('#/facturas-simples/preview$#', $path);
// GET /api/facturas-simples/{id}/pdf -> PDF de la factura guardada.
$isPdf = (bool) preg_match('#/facturas-simples/\d+/pdf$#', $path);
// GET /api/facturas-simples/stats -> resumen para el dashboard. Como "preview",
// no es numerico: no colisiona con /{id}.
$isStats = (bool) preg_match('#/facturas-simples/stats$#', $path);

function fsBody(): array
{
    $data = InputSanitizer::jsonInput();
    return is_array($data) ? $data : [];
}

function fsRespond(bool $ok, $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($ok ? ['status' => true, 'data' => $payload] : ['status' => false, 'error' => $payload]);
}

/**
 * Responde un rechazo de la regla de existencia (spec 4.4): HTTP 422 (el 409 en
 * esta app significa "la pantalla esta desactualizada") y el cuerpo de
 * inventoryModel::respuestaExistencia, que lleva `codigo` y `data.faltantes` cuando
 * hay faltantes y es solo {status, error} en el caso llano (producto inexistente o
 * cantidad <= 0). fsRespond no puede cargar `codigo` ni `data`, de ahi esta aparte.
 *
 * @param array $res ['error', mensaje, 422] | ['error', mensaje, 422, ['codigo' =>, 'faltantes' =>]]
 */
function fsRespondExistencia(array $res): void
{
    http_response_code(422);
    echo json_encode(inventoryModel::respuestaExistencia($res));
}

/**
 * Responde el rechazo de VentaSoloProductos: HTTP 422 y un cuerpo con `codigo` LINEA_SIN_PRODUCTO y
 * `data.lineas` (las lineas sin producto, con su numero). Aparte de fsRespond por la misma razon que
 * fsRespondExistencia: fsRespond no puede cargar `codigo` ni `data`.
 *
 * @param array $rechazo ['error', mensaje, 422, ['codigo' =>, 'lineas' =>]] (lo que da fsRevisarSoloProductos)
 */
function fsRespondSinProducto(array $rechazo): void
{
    http_response_code(422);
    echo json_encode(VentaSoloProductos::cuerpo($rechazo));
}

/**
 * Cargos y abonos del cuerpo (POST, PUT y vista previa): FacturaSimpleAjustes::revisar con lo que este
 * controlador sabe: si la empresa tiene el grupo (hoja de Ferreteria), lo guardado de la factura que se edita
 * ($previa: sus ajustes y sus lineas) y el Subtotal de las lineas del cuerpo, o el de las guardadas si el cuerpo
 * no trae las suyas.
 *
 * Con un cuerpo no valido responde el 422 y devuelve null: quien llama corta. Si no, deja en $body los ajustes
 * normalizados (o sin la llave, si la empresa no los usa) y devuelve la revision.
 *
 * @return array{ok:true,ajustes:?array,totales:?array}|null
 */
function fsRevisarAjustes(array &$body, facturaModel $facturaModel, ?array $previa = null): ?array
{
    $revision = FacturaSimpleAjustes::revisar(
        $body,
        FacturaSimpleAjustes::habilitado(),
        $previa['ajustes'] ?? null,
        static fn(): float => $facturaModel->sumSimpleTotal(
            isset($body['items']) && is_array($body['items'])
                ? $facturaModel->normalizeSimpleItems($body['items'])
                : ($previa['items'] ?? [])
        )
    );
    if (!$revision['ok']) {
        fsRespond(false, $revision['error'], 422);
        return null;
    }
    $body = FacturaSimpleAjustes::aplicarAlCuerpo($body, $revision);
    return $revision;
}

/**
 * Con "Bloquear ventas sin existencia" encendido, cada linea de la factura es de un producto del catalogo (ver
 * VentaSoloProductos): una linea escrita a mano no mueve el inventario. Devuelve el rechazo o null (todo bien,
 * bloqueo apagado o no se pudo revisar).
 *
 * $guardadas son las lineas guardadas de la factura que se edita (PUT, como las da getFacturaSimple): una linea
 * escrita que sigue igual no se rechaza, tampoco la de una factura anterior a la migracion 025, que el formulario
 * manda con la cantidad y el precio que muestra y no con los guardados (VentaSoloProductos::guardadasConVariantes).
 *
 * Es un resguardo y no una dependencia de la venta, como la existencia: si la clase no esta (subida incompleta) o
 * la revision falla, se anota y la factura sigue. Con el bloqueo apagado no se carga nada.
 */
function fsRevisarSoloProductos(array $items, array $guardadas = []): ?array
{
    try {
        if (!TenantResolver::inventarioEstricto()) {
            return null;
        }
        $ruta = __DIR__ . '/../Utils/VentaSoloProductos.php';
        if (!is_file($ruta)) {
            throw new RuntimeException('falta ' . $ruta);
        }
        require_once $ruta;
        if ($guardadas !== []) {
            require_once __DIR__ . '/../Utils/Pdf/EcfDocumento.php';
            $guardadas = VentaSoloProductos::guardadasConVariantes(
                $guardadas,
                EcfDocumento::cantidadesYPrecios($guardadas, '', EcfDocumento::MODO_SIMPLE)
            );
        }
        return VentaSoloProductos::revisar(true, false, false, $items, $guardadas);
    } catch (Throwable $e) {
        error_log('[inventario] factura simple: no se pudo revisar las lineas sin producto: ' . $e->getMessage());
        return null;
    }
}

/**
 * Completa client_name desde el cliente cuando se envia client_id sin nombre.
 */
function fsResolveClientName(array $body, clientModel $clientModel): array
{
    if (!empty($body['client_id']) && empty($body['client_name'])) {
        $clients = $clientModel->getClients($body['client_id']);
        if (!empty($clients)) {
            // La empresa es opcional (se guarda ''): el `??` no la saltaba y la
            // factura quedaba sin nombre de cliente. Primero la empresa; si no
            // hay, el contacto.
            $nombre = '';
            foreach ([$clients[0]['company_name'] ?? null, $clients[0]['client_name'] ?? null] as $candidato) {
                if (trim((string) $candidato) !== '') {
                    $nombre = (string) $candidato;
                    break;
                }
            }
            $body['client_name'] = $nombre;
        }
    }
    return $body;
}

/**
 * Valida que el cliente admita credito cuando la factura se marca como tal.
 * Devuelve el mensaje de error, o null si esta bien.
 *
 * El cliente sale del body o, si el PUT no lo reenvia, de la factura guardada
 * ($previa): el front omite client_id cuando no se cambio de cliente, y sin ese
 * respaldo bastaba con editar el metodo de pago para saltarse el permiso.
 *
 * Sin cliente en ninguno de los dos no hay nada que validar: una factura a
 * nombre libre (mostrador) no tiene ficha donde consultar el permiso, y esas
 * son de contado por definicion.
 *
 * Tambien el plazo (dias_credito, migracion 033): un valor que no es un numero
 * de dias se rechaza en vez de guardarse en silencio como "sin plazo".
 */
function fsValidarCredito(array $body, clientModel $clientModel, ?array $previa = null): ?string
{
    if (!facturaModel::diasCreditoValido($body['dias_credito'] ?? null)) {
        return 'El plazo de crédito no es válido. Elige 30, 45 o 60 días.';
    }
    $clientId = $body['client_id'] ?? ($previa['client_id'] ?? null);
    if ((int) ($body['tipo_pago'] ?? 1) !== 2 || empty($clientId)) {
        return null;
    }
    $clients = $clientModel->getClients($clientId);
    $client = $clients[0] ?? null;
    if (!$client) {
        return null; // el cliente inexistente lo reporta el flujo normal
    }
    if ((int) ($client['permitir_credito'] ?? 0) === 1) {
        return null;
    }
    // Mismo texto que la emision e-CF (facturaController): sale de clientModel.
    return clientModel::mensajeSinCredito($client['client_name'] ?? null);
}

/**
 * La factura simple no se pudo encontrar por su id, al abrirla o al pedir su
 * PDF. El PUT y el DELETE usan los textos del modelo (facturaModel::MSG_SIMPLE_*).
 */
const FS_NO_ENCONTRADA = 'No encontramos esta factura. Puede que la hayan eliminado; vuelve al listado.';

/** Recibo de tirilla como pagina web (format=datos) sin ancho de papel. */
const FS_RECIBO_SIN_ANCHO = 'No se pudo preparar el recibo. Revisa el ancho de papel en Configuración → Impresora de recibos o imprime en hoja carta.';

/** Sin lineas: mismo texto en la vista previa, al crear y al editar. */
const FS_SIN_LINEAS = 'Agrega al menos una línea a la factura.';

/**
 * Codigo HTTP para un fallo del modelo. El modelo marca el "no existe" con un
 * tercer elemento ('no_encontrada') en vez de que aqui se compare el texto:
 * asi el mensaje se puede reescribir sin romper el 404.
 */
function fsCodigoError(array $result): int
{
    return match ($result[2] ?? null) {
        facturaModel::ERROR_NO_ENCONTRADA => 404,
        // Una venta del POS no se edita ni se elimina desde aqui: el estado de la fila no lo permite.
        facturaModel::ERROR_VENTA_POS => 409,
        // Con abonos en Por cobrar no se borra ni cambia lo que se cobra (CuentaGuardas).
        facturaModel::ERROR_CUENTA_CON_ABONOS => 409,
        default => 400,
    };
}

/**
 * inventoryModel listo para usar, o null si el modulo no esta desplegado.
 *
 * Ver facturaController: un require fallido es fatal y no lo atrapa un
 * try/catch, asi que el archivo se comprueba antes. El inventario NUNCA puede
 * tumbar la operacion sobre la factura: si falla, se registra y se sigue.
 */
function fsInventario(): ?inventoryModel
{
    try {
        $ruta = __DIR__ . '/../Models/inventoryModel.php';
        if (!is_file($ruta)) {
            throw new RuntimeException('falta ' . $ruta);
        }
        require_once $ruta;
        return new inventoryModel();
    } catch (Throwable $e) {
        error_log('[inventario] factura simple: ' . $e->getMessage());
        return null;
    }
}

/**
 * El callback de la venta atomica (spec C2 y C20) que createFacturaSimple y
 * updateFacturaSimple llaman DENTRO de su transaccion cuando el interruptor de
 * existencia esta encendido: revisa y descuenta el inventario en la misma conexion y
 * la misma transaccion que la factura. Si falta existencia (o el producto no existe,
 * o la cantidad es <= 0), el modelo deshace la factura y devuelve este error tal cual.
 *
 * El inventoryModel se arma con la conexion $conexion que le da el modelo, nunca con
 * fsInventario(): el modelo se construyo ANTES de validateRequest(), cuya resolucion
 * del tenant reinicia el singleton de Database, asi que un inventoryModel sin
 * argumentos abriria OTRA conexion. En esa la transaccion de la factura no existe:
 * el bloqueo de la fila se soltaria al instante y un rollback de la factura no
 * desharia el descuento.
 *
 * @param array|null $itemsViejos lineas guardadas de la factura que se edita (PUT; se
 *                                devuelven al almacen antes de revisar las nuevas), o
 *                                null si la factura es nueva
 * @return Closure|null null si falta el archivo del modelo de inventario: se guarda como
 *                      sin la regla, igual que fsInventario (la regla es un resguardo,
 *                      no una dependencia de la venta)
 */
function fsMovimientoEnTransaccion(?array $itemsViejos, $userId): ?Closure
{
    $ruta = __DIR__ . '/../Models/inventoryModel.php';
    if (!is_file($ruta)) {
        error_log('[inventario] factura simple: falta ' . $ruta . '; se guarda sin revisar la existencia');
        return null;
    }
    require_once $ruta;
    $userId = $userId !== null ? (int) $userId : null;
    return static function (PDO $conexion, int $facturaId, array $items) use ($itemsViejos, $userId): ?array {
        $res = (new inventoryModel($conexion))->moverVentaEnTransaccion($facturaId, $items, $userId, $itemsViejos);
        return $res[0] === 'success' ? null : $res;
    };
}

/**
 * POST /api/facturas-simples/preview
 * Genera el PDF de una factura simple desde el body, SIN guardarla. Devuelve
 * base64 por defecto, o el PDF crudo con ?format=download.
 *
 * Ojo: el PDF sale identico al de una factura ya guardada. El timbre "PREVIEW -
 * Sin validez fiscal" es del e-CF sin firmar; EcfDocumento::timbre() devuelve
 * null en cuanto el documento es no-electronico, asi que aqui no se estampa
 * nada. Las lineas pasan por el mismo normalizador que el guardado.
 */
function fsHandlePreview(clientModel $clientModel, facturaModel $facturaModel): void
{
    $body = fsBody();

    if (empty($body['client_id']) && empty($body['client_name'])) {
        fsRespond(false, 'Elige un cliente o escribe su nombre para ver la vista previa.', 422);
        return;
    }
    if (!isset($body['items']) || !is_array($body['items']) || count($body['items']) === 0) {
        fsRespond(false, FS_SIN_LINEAS, 422);
        return;
    }
    // Misma regla de cantidades que al guardar: la vista previa no puede
    // mostrar una linea que despues no se deja guardar, ni negarse a mostrar
    // una que si. Al editar, el front manda factura_id y las lineas se juzgan
    // contra las guardadas, igual que en el PUT.
    $previa = null;
    if (isset($body['factura_id']) && is_numeric($body['factura_id']) && (int) $body['factura_id'] > 0) {
        $previa = $facturaModel->getFacturaSimple((int) $body['factura_id']);
    }
    $errorCantidad = $facturaModel->problemaCantidadesSimples($body['items'], $previa['items'] ?? []);
    if ($errorCantidad !== null) {
        fsRespond(false, $errorCantidad, 422);
        return;
    }
    // Cargos y abonos: los mismos que juzga el guardado (ver FacturaSimpleAjustes), para que la vista previa no
    // muestre un documento que despues no se deja guardar.
    $revision = fsRevisarAjustes($body, $facturaModel, $previa);
    if ($revision === null) {
        return;
    }

    // Si llega client_id se completan los datos desde la BD; si no, se arma uno
    // minimo con client_name (igual que el create de simples acepta ambos).
    $client = [];
    if (!empty($body['client_id'])) {
        $clients = $clientModel->getClients($body['client_id']);
        if (!empty($clients)) {
            $client = $clients[0];
        }
    }

    // Las lineas pasan por el MISMO normalizador que el guardado. La copia que
    // vivia aqui se quedo atras (no mapeaba unidad_medida ni el indicador) y la
    // vista previa dejaba de parecerse al documento final.
    $items = $facturaModel->normalizeSimpleItems($body['items']);
    // Sin impuestos: el total es la suma de los subtotales, igual que el que
    // calcula facturaModel::sumSimpleTotal al guardar.
    $total = isset($body['total']) && $body['total'] !== ''
        ? (float) $body['total']
        : array_reduce($items, static fn($c, $it) => $c + $it['subtotal'], 0.0);
    // Con cargos o abonos el Total es el del servidor (Subtotal + cargos + manejo + mano de obra), como al guardar.
    if ($revision['totales'] !== null) {
        $total = $revision['totales']['total'];
    }

    $factura = [
        'no_factura'   => $body['no_factura'] ?? 'PREVIEW',
        'NCF'          => $body['NCF'] ?? null,  // NCF tradicional (no e-CF), opcional
        'tipo_ecf'     => null,                  // factura simple: nunca e-CF
        'date'         => $body['date'] ?? date('Y-m-d'),
        'tipo_pago'    => $body['tipo_pago'] ?? 1,   // fecha limite de pago del pie
        'dias_credito' => $body['dias_credito'] ?? null,
        'total'        => round($total, 2),
        'client_id'    => $body['client_id'] ?? null,
        'client_name'  => $body['client_name'] ?? ($client['client_name'] ?? ''),
        'company_name' => $client['company_name'] ?? ($body['client_name'] ?? null),
        'items'        => $items,
    ];
    if ($revision['ajustes'] !== null) {
        $factura['ajustes'] = $revision['ajustes'];
    }

    // ?formato=pos (80 mm), pos76 o pos72 -> tirilla termica de ese ancho; por
    // defecto, la hoja carta. true = diseño NCF, sin timbre ni etiquetas de e-CF.
    require_once __DIR__ . '/../Utils/Pdf/RepresentacionImpresa.php';
    $anchoPos = RepresentacionImpresa::anchoPos($body);
    $base = 'Preview_factura_simple' . RepresentacionImpresa::sufijo($anchoPos);
    $format = $_GET['format'] ?? $body['format'] ?? 'base64';

    // format=datos -> datos del recibo de tirilla para imprimirlo como pagina web.
    if ($format === 'datos') {
        if ($anchoPos === null) {
            fsRespond(false, FS_RECIBO_SIN_ANCHO, 422);
            return;
        }
        fsRespond(true, RepresentacionImpresa::datosRecibo($factura, $client ?: [], true, $anchoPos, $base));
        return;
    }

    $pdfContent = RepresentacionImpresa::generar($factura, $client ?: [], true, $anchoPos);
    $nombre = $base . '.pdf';
    if ($format === 'download') {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '"');
        header('Content-Length: ' . strlen($pdfContent));
        echo $pdfContent;
        return;
    }

    fsRespond(true, [
        'filename'  => $nombre,
        'content'   => base64_encode($pdfContent),
        'mime_type' => 'application/pdf',
    ]);
}

/**
 * GET /api/facturas-simples/{id}/pdf
 * Genera el PDF de una factura simple YA guardada. Misma factura que persiste
 * el create (tipo_ecf null), con diseño NCF y sin etiquetas de e-CF. Devuelve el
 * PDF crudo con ?format=download, o base64 por defecto.
 */
function fsHandlePdf(int $id, facturaModel $facturaModel, clientModel $clientModel): void
{
    $factura = $facturaModel->getFacturaSimple($id);
    if ($factura === null) {
        fsRespond(false, FS_NO_ENCONTRADA, 404);
        return;
    }

    // getFacturaSimple ya trae los items en la forma que entiende el generador
    // (description/amount/quantity/subtotal). Se completan los datos del cliente
    // desde la BD para el encabezado (rnc/telefono/email/direccion), igual que el
    // preview cuando llega client_id.
    $client = [];
    if (!empty($factura['client_id'])) {
        $clients = $clientModel->getClients($factura['client_id']);
        if (!empty($clients)) {
            $client = $clients[0];
        }
    }

    // ?formato=pos (80 mm), pos76 o pos72 -> tirilla termica de ese ancho; por
    // defecto, la hoja carta. true = diseño NCF, sin timbre ni etiquetas de e-CF.
    require_once __DIR__ . '/../Utils/Pdf/RepresentacionImpresa.php';
    $anchoPos = RepresentacionImpresa::anchoPos();
    $base = 'Factura_' . ($factura['no_factura'] ?? $id) . RepresentacionImpresa::sufijo($anchoPos);
    $format = $_GET['format'] ?? 'base64';

    // ?format=datos -> datos del recibo de tirilla para imprimirlo como pagina web.
    if ($format === 'datos') {
        if ($anchoPos === null) {
            fsRespond(false, FS_RECIBO_SIN_ANCHO, 422);
            return;
        }
        fsRespond(true, RepresentacionImpresa::datosRecibo($factura, $client ?: [], true, $anchoPos, $base));
        return;
    }

    $pdfContent = RepresentacionImpresa::generar($factura, $client ?: [], true, $anchoPos);
    $filename = $base . '.pdf';
    if ($format === 'download') {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfContent));
        echo $pdfContent;
        return;
    }

    fsRespond(true, [
        'filename'  => $filename,
        'content'   => base64_encode($pdfContent),
        'mime_type' => 'application/pdf',
    ]);
}

/**
 * GET /api/facturas-simples/stats
 * Mismos nombres de campo que /api/facturas/stats (total, monto_total, mes)
 * para que el dashboard los sume sin traducir. Ver facturaModel::getFacturasSimplesStats.
 */
function fsHandleStats(facturaModel $facturaModel): void
{
    $stats = $facturaModel->getFacturasSimplesStats();

    if ($stats['resumen']) {
        $stats['resumen']['total'] = (int) $stats['resumen']['total'];
        $stats['resumen']['monto_total'] = (float) $stats['resumen']['monto_total'];
    }
    foreach (['por_mes', 'por_dia'] as $serie) {
        foreach ($stats[$serie] as &$fila) {
            $fila['total'] = (int) $fila['total'];
            $fila['monto_total'] = (float) $fila['monto_total'];
        }
        unset($fila);
    }

    fsRespond(true, $stats);
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if ($isStats) {
            fsHandleStats($facturaModel);
            break;
        }
        if ($isPdf && $pathId !== null) {
            fsHandlePdf($pathId, $facturaModel, $clientModel);
            break;
        }
        $id = $pathId ?? (isset($_GET['id']) && is_numeric($_GET['id']) ? (int) $_GET['id'] : null);
        if ($id !== null) {
            $factura = $facturaModel->getFacturaSimple($id);
            if ($factura === null) {
                fsRespond(false, FS_NO_ENCONTRADA, 404);
                break;
            }
            fsRespond(true, $factura);
            break;
        }
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int) $_GET['page'] : 1;
        $pageSize = isset($_GET['pageSize']) && is_numeric($_GET['pageSize']) && $_GET['pageSize'] > 0 ? (int) $_GET['pageSize'] : 10;
        $query = $_GET['query'] ?? null;
        $offset = ($page - 1) * $pageSize;
        $facturas = $facturaModel->getFacturasSimplesPaginated($offset, $pageSize, $query);
        $total = $facturaModel->getFacturasSimplesCount($query);
        echo json_encode([
            'status' => true,
            'data' => $facturas,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'total' => $total,
                'totalPages' => (int) ceil($total / $pageSize),
            ],
        ]);
        break;

    case 'POST':
        if ($isPreview) {
            fsHandlePreview($clientModel, $facturaModel);
            break;
        }
        $body = fsBody();
        // no_factura NO se espera del front: el backend lo genera (ver
        // facturaModel::createFacturaSimple -> nextSimpleFacturaNumber).
        if (empty($body['client_id']) && empty($body['client_name'])) {
            fsRespond(false, 'Elige un cliente o escribe su nombre antes de guardar la factura.', 422);
            break;
        }
        if (!isset($body['items']) || !is_array($body['items']) || count($body['items']) === 0) {
            fsRespond(false, FS_SIN_LINEAS, 422);
            break;
        }
        // Cantidad > 0, hasta 3 decimales y entera si la unidad no admite
        // fracciones (ver facturaModel::problemaCantidadesSimples).
        $errorCantidad = $facturaModel->problemaCantidadesSimples($body['items']);
        if ($errorCantidad !== null) {
            fsRespond(false, $errorCantidad, 422);
            break;
        }
        // Cargos y abonos (solo las empresas con la hoja de Ferreteria; ver FacturaSimpleAjustes): su forma, que el
        // abono no pase de lo adeudado y que una empresa sin el grupo no los mande. Deja $body con los ajustes normalizados.
        $revision = fsRevisarAjustes($body, $facturaModel);
        if ($revision === null) {
            break;
        }
        // Con el bloqueo de ventas sin existencia encendido solo se vende lo que esta en el catalogo: una linea
        // escrita no mueve el inventario (ver VentaSoloProductos). Antes de resolver el usuario y de guardar.
        $sinProducto = fsRevisarSoloProductos($body['items']);
        if ($sinProducto !== null) {
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'CREATE', 'entity_type' => 'factura_simple',
                'new_values' => [
                    'client_id' => $body['client_id'] ?? null, 'client_name' => $body['client_name'] ?? null,
                    'lineas' => $sinProducto[3]['lineas'] ?? null,
                ],
                'success' => false, 'error_message' => $sinProducto[1],
                'description' => 'Factura simple no guardada: tiene líneas sin producto del catálogo.',
            ]);
            fsRespondSinProducto($sinProducto);
            break;
        }
        $userId = $authUserId ?? ($body['user_id'] ?? null);
        if (!$userId) {
            // 401: el front cierra la sesion al recibirlo, asi que el texto
            // tiene que explicar por que.
            fsRespond(false, 'Tu sesión no es válida. Vuelve a iniciar sesión.', 401);
            break;
        }
        // Credito: misma regla que la emision e-CF. Una factura simple no va a
        // DGII, pero el permiso es del cliente, no del tipo de documento.
        $errorCredito = fsValidarCredito($body, $clientModel);
        if ($errorCredito !== null) {
            fsRespond(false, $errorCredito, 422);
            break;
        }
        $body = fsResolveClientName($body, $clientModel);
        $body['user_id'] = $userId;

        // Con el interruptor de existencia de la empresa encendido, la factura y la
        // venta del inventario van en UNA transaccion (callback del modelo): si falta
        // existencia la factura no se guarda. Apagado, $enTransaccion es null y el
        // descuento sigue siendo el de siempre, despues de guardar.
        $enTransaccion = TenantResolver::inventarioEstricto() ? fsMovimientoEnTransaccion(null, $userId) : null;
        $result = $facturaModel->createFacturaSimple($body, $enTransaccion);
        // Rechazada por la regla (existencia, producto inexistente o cantidad <= 0): el
        // modelo ya deshizo la factura. Es 422 y es un intento fallido auditado (C12).
        if ($result[0] === 'error' && ($result[2] ?? null) === 422) {
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'CREATE', 'entity_type' => 'factura_simple',
                'new_values' => [
                    'client_id' => $body['client_id'] ?? null, 'client_name' => $body['client_name'] ?? null,
                    'faltantes' => $result[3]['faltantes'] ?? null,
                ],
                'success' => false, 'error_message' => $result[1],
                'description' => 'Factura simple no guardada: la verificación de existencia la rechazó.',
            ]);
            fsRespondExistencia($result);
            break;
        }
        // Una factura simple no va a DGII, pero la mercancia sale del almacen
        // igual: descuenta inventario como cualquier venta. Con el callback ya salio,
        // dentro de la transaccion: descontarla otra vez aqui la contaria doble.
        if ($result[0] === 'success') {
            if ($enTransaccion === null) {
                fsInventario()?->registrarVenta(
                    (int) ($result[1]['id'] ?? 0),
                    $result[1]['items'] ?? [],
                    null,
                    $userId
                );
            }
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'CREATE',
                'entity_type' => 'factura_simple', 'entity_id' => $result[1]['id'] ?? null,
                'new_values' => $result[1],
                'description' => 'Factura simple ' . ($result[1]['no_factura'] ?? '') . ' creada.',
            ]);
        }
        fsRespond($result[0] === 'success', $result[1], $result[0] === 'success' ? 201 : 400);
        break;

    case 'PUT':
        $body = fsBody();
        $id = $pathId ?? (isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : null);
        if (!$id) {
            fsRespond(false, 'No se pudo identificar la factura que quieres modificar. Ábrela de nuevo desde el listado.', 422);
            break;
        }
        if (isset($body['items']) && (!is_array($body['items']) || count($body['items']) === 0)) {
            fsRespond(false, FS_SIN_LINEAS, 422);
            break;
        }
        // Estado previo: hace falta para tres cosas distintas. El cliente
        // guardado es contra quien se valida el credito cuando el PUT no reenvia
        // client_id (el front lo omite si no se cambio de cliente), las lineas
        // guardadas son las que hay que devolver al almacen si se reemplazan, y
        // son tambien contra las que se juzgan las cantidades.
        $previa = $facturaModel->getFacturaSimple($id);
        if ($previa === null) {
            fsRespond(false, facturaModel::MSG_SIMPLE_YA_NO_EXISTE, 404);
            break;
        }
        // Venta de respaldo del POS: no se edita (el modelo lo vuelve a comprobar; aqui se corta
        // antes de que las validaciones del body contesten otra cosa).
        if (!empty($previa['pos_idempotency_key'])) {
            fsRespond(false, facturaModel::MSG_SIMPLE_VENTA_POS, 409);
            break;
        }
        // Misma regla de cantidades que al crear (solo si se reemplazan las
        // lineas), salvo la de la unidad en una linea que conserva su cantidad
        // guardada: una factura vieja con 1.5 en un producto que hoy se cuenta
        // entero se tiene que poder reguardar (ver problemaCantidadesSimples).
        $errorCantidad = isset($body['items'])
            ? $facturaModel->problemaCantidadesSimples($body['items'], $previa['items'] ?? [])
            : null;
        if ($errorCantidad !== null) {
            fsRespond(false, $errorCantidad, 422);
            break;
        }
        // Cargos y abonos: con la llave `ajustes` el conjunto se reemplaza; sin ella se conservan los guardados
        // ($previa) y el abono se vuelve a juzgar contra el Subtotal de ahora (ver FacturaSimpleAjustes::revisar).
        $revision = fsRevisarAjustes($body, $facturaModel, $previa);
        if ($revision === null) {
            break;
        }
        // Solo productos del catalogo (ver VentaSoloProductos), cuando el PUT reemplaza las lineas: sin `items` no
        // se revisa nada. La linea escrita que la factura ya tenia y sigue igual se tolera: corregir la fecha o el
        // pago de una factura vieja no puede pedir cambiar lo que no se toco.
        $sinProducto = isset($body['items']) ? fsRevisarSoloProductos($body['items'], $previa['items'] ?? []) : null;
        if ($sinProducto !== null) {
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'UPDATE', 'entity_type' => 'factura_simple',
                'entity_id' => $id,
                'new_values' => ['lineas' => $sinProducto[3]['lineas'] ?? null],
                'success' => false, 'error_message' => $sinProducto[1],
                'description' => 'Factura simple ' . ($previa['no_factura'] ?? $id) . ' no actualizada: tiene líneas sin producto del catálogo.',
            ]);
            fsRespondSinProducto($sinProducto);
            break;
        }

        $errorCredito = fsValidarCredito($body, $clientModel, $previa);
        if ($errorCredito !== null) {
            fsRespond(false, $errorCredito, 422);
            break;
        }
        $body = fsResolveClientName($body, $clientModel);

        // Con el interruptor de existencia encendido y lineas nuevas, el PUT y el
        // movimiento del inventario van en UNA transaccion (callback del modelo): se
        // devuelven las lineas guardadas, se revisan las nuevas y se descuentan, asi
        // que solo el aumento neto puede faltar (spec C13). Un PUT sin `items` no
        // mueve nada. Apagado, $enTransaccion es null y todo sigue como siempre.
        $enTransaccion = null;
        if (TenantResolver::inventarioEstricto() && isset($body['items'])) {
            $enTransaccion = fsMovimientoEnTransaccion($previa['items'] ?? [], $authUserId);
        }
        $result = $facturaModel->updateFacturaSimple($id, $body, $enTransaccion);
        // Rechazado por la regla: el modelo ya deshizo todo el PUT (datos y lineas).
        if ($result[0] === 'error' && ($result[2] ?? null) === 422) {
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'UPDATE', 'entity_type' => 'factura_simple',
                'entity_id' => $id,
                'new_values' => ['faltantes' => $result[3]['faltantes'] ?? null],
                'success' => false, 'error_message' => $result[1],
                'description' => 'Factura simple ' . ($previa['no_factura'] ?? $id) . ' no actualizada: la verificación de existencia la rechazó.',
            ]);
            fsRespondExistencia($result);
            break;
        }
        // Reemplazar las lineas es devolver la mercancia vieja y sacar la nueva.
        // Quedan los dos movimientos en el kardex (DEVOLUCION + VENTA) en vez de
        // un salto de saldo sin explicacion. Con el callback ya se hicieron dentro de
        // la transaccion; repetirlos aqui los contaria doble. Una sola llamada
        // (reemplazarVenta) que lee el libro una vez: solo se devuelve lo que la factura
        // saco de verdad, y una factura vieja sin libro no mueve nada si no cambian lineas.
        if ($result[0] === 'success' && isset($body['items']) && $enTransaccion === null) {
            $inventario = fsInventario();
            $inventario?->reemplazarVenta($id, $previa['items'] ?? [], $result[1]['items'] ?? [], $authUserId);
        }
        if ($result[0] === 'success') {
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'UPDATE',
                'entity_type' => 'factura_simple', 'entity_id' => $id,
                'old_values' => $previa,
                'new_values' => $result[1],
                'description' => 'Factura simple ' . ($previa['no_factura'] ?? $id) . ' actualizada.',
            ]);
        }
        $code = $result[0] === 'success' ? 200 : fsCodigoError($result);
        fsRespond($result[0] === 'success', $result[1], $code);
        break;

    case 'DELETE':
        $body = fsBody();
        $id = $pathId ?? (isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : null);
        if (!$id) {
            fsRespond(false, 'No se pudo identificar la factura que quieres eliminar. Actualiza el listado e inténtalo de nuevo.', 422);
            break;
        }
        // Las lineas hay que leerlas ANTES: el delete se lleva factura_items por
        // delante y despues ya no hay con que reponer el almacen.
        $previa = $facturaModel->getFacturaSimple($id);

        $result = $facturaModel->deleteFacturaSimple($id);
        // La venta se deshizo: lo que salio del almacen vuelve.
        if ($result[0] === 'success' && $previa !== null) {
            fsInventario()?->revertirVenta($id, $previa['items'] ?? [], $authUserId);
        }
        if ($result[0] === 'success') {
            AuditLogger::log([
                'module' => 'facturas-simples', 'action' => 'DELETE',
                'entity_type' => 'factura_simple', 'entity_id' => $id,
                'old_values' => $previa,
                'description' => 'Factura simple ' . ($previa['no_factura'] ?? $id) . ' eliminada.',
            ]);
        }
        $code = $result[0] === 'success' ? 200 : fsCodigoError($result);
        fsRespond($result[0] === 'success', $result[1], $code);
        break;

    default:
        fsRespond(false, 'Esta acción no está disponible.', 405);
}
