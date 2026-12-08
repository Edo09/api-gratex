<?php
// Reporte de ventas (gestion, no fiscal).
//   GET /api/reportes/ventas?desde=AAAA-MM-DD&hasta=AAAA-MM-DD&agrupar=<a>&format=<f>[&<filtros>]
//     agrupar: documento (detalle, por defecto) | cliente | forma_pago | usuario | vendedor | caja | tipo
//              | dia | mes | hora | producto | categoria
//     filtros: cliente | vendedor | forma_pago | tipo | caja, todos opcionales y combinados con AND; valen
//              para todas las vistas y formatos (ver ReporteVentasModel::filtrosDesdeConsulta)
//     format:  json (por defecto) | pdf | xlsx
//
// Reemplaza los cinco reportes del sistema anterior del cliente: "Ventas" es el detalle y lo demas son
// agrupaciones del mismo dato. `vendedor` es quien vendio (el empleado del POS o, en la app, el usuario que
// digito la factura); `usuario` es solo quien digito el documento: en el POS, el administrador que habilito
// el equipo.
//
// Este archivo solo valida y despacha: el calculo es de ReporteVentasModel y las columnas, las notas, el
// cuerpo del JSON, el PDF y el Excel son de ReporteVentasSalida.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-API-KEY, Authorization, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Allow: GET, OPTIONS');

require_once __DIR__ . '/../Models/ReporteVentasModel.php';
require_once __DIR__ . '/../Utils/ReporteVentasSalida.php';
require_once __DIR__ . '/../Middleware/AuthMiddleware.php';

$auth = new AuthMiddleware();
if ($_SERVER['REQUEST_METHOD'] !== 'OPTIONS') {
    $validation = $auth->validateRequest();
    if (!$validation['valid']) {
        $auth->sendUnauthorized($validation['message']);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => false, 'error' => 'Esta acción no está disponible.'], JSON_UNESCAPED_UNICODE);
    return;
}

/** Error JSON y corte. */
$rvError = static function (string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
};

/** Valida AAAA-MM-DD y que la fecha exista de verdad (no 2026-02-31). */
$rvFecha = static function (string $v): ?string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return null;
    }
    [$a, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $a) ? $v : null;
};

// Rango por defecto: el mes en curso, que es lo que se mira el 90% de las veces.
$desde = trim((string) ($_GET['desde'] ?? date('Y-m-01')));
$hasta = trim((string) ($_GET['hasta'] ?? date('Y-m-d')));

$desdeOk = $rvFecha($desde);
$hastaOk = $rvFecha($hasta);
if ($desdeOk === null || $hastaOk === null) {
    $rvError('Alguna de las fechas del reporte no es válida. Revísalas.');
    return;
}
if ($desdeOk > $hastaOk) {
    $rvError('La fecha inicial es posterior a la final. Corrige el rango de fechas.');
    return;
}
// Tope de rango: el server es compartido y un rango abierto puede tumbar la
// consulta. Cinco anos cubre cualquier consulta real de un negocio.
if ((strtotime($hastaOk) - strtotime($desdeOk)) > 5 * 366 * 86400) {
    $rvError('El reporte puede abarcar como máximo 5 años. Elige un rango más corto.');
    return;
}

$agrupar = strtolower(trim((string) ($_GET['agrupar'] ?? 'documento')));
if (!in_array($agrupar, ReporteVentasModel::AGRUPACIONES, true)) {
    $rvError('Esa forma de agrupar el reporte no existe. Elige otra en la lista.');
    return;
}

$formato = strtolower(trim((string) ($_GET['format'] ?? 'json')));
if (!in_array($formato, ['json', 'pdf', 'xlsx'], true)) {
    $rvError('Solo puedes descargar el reporte en PDF o en Excel.');
    return;
}

try {
    $filtros = ReporteVentasModel::filtrosDesdeConsulta($_GET);
} catch (InvalidArgumentException $e) {
    // El mensaje ya dice cual filtro llego mal y que hacer: se devuelve tal cual.
    $rvError($e->getMessage());
    return;
}

$reporte = (new ReporteVentasModel())->reporte($desdeOk, $hastaOk, $agrupar, $filtros);

if ($formato === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => true,
        'data'   => ReporteVentasSalida::cuerpoJson($reporte, $desdeOk, $hastaOk, $agrupar),
    ], JSON_UNESCAPED_UNICODE);
    return;
}

// Exportacion: PDF (para imprimir/archivar) y Excel (para seguir trabajando).
if ($formato === 'pdf') {
    $contenido = ReporteVentasSalida::pdf($reporte, $agrupar, $desdeOk, $hastaOk);
    $tipoContenido = 'application/pdf';
} else {
    $contenido = ReporteVentasSalida::xlsx($reporte, $agrupar, $desdeOk, $hastaOk);
    $tipoContenido = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
}

header('Content-Type: ' . $tipoContenido);
header('Content-Disposition: attachment; filename="' . ReporteVentasSalida::nombreArchivo($agrupar, $desdeOk, $hastaOk) . '.' . $formato . '"');
header('Content-Length: ' . strlen($contenido));
echo $contenido;
