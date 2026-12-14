<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-API-KEY, Authorization, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Allow: GET, OPTIONS');
header('content-type: application/json; charset=utf-8');
// El estado cambia con cada pago (o con cada cambio de ajustes): ni el navegador ni un intermediario guardan la respuesta.
header('Cache-Control: no-store');
require_once(__DIR__ . '/../Models/cobroPoliticaModel.php');
require_once(__DIR__ . '/../Utils/Cobros/CobroPolitica.php');
require_once(__DIR__ . '/../Middleware/AuthMiddleware.php');
require_once(__DIR__ . '/../RequestContext.php');
require_once(__DIR__ . '/../AmbienteResolver.php');
require_once(__DIR__ . '/../ZonaHoraria.php');

/*
 * GET /api/aviso-pago: el banner de la mensualidad de la empresa de quien abre la app (docs/modules/cobros.md, "Aviso de
 * vencimiento"). Lo pide la app de cualquier usuario de la empresa, sea cual sea su rol (config/permissions.php: 'authenticated'),
 * y no esta en la lista de Express (config/editions.php): esa edicion no recibe el banner.
 *
 *   -> {status: true, data: {mostrar: false, nivel: 'al_dia', hoy}}   no hay nada que mostrar
 *   -> {status: true, data: {mostrar: true, nivel, vence, dias_para_vencer, dias_atraso, bloqueo_desde, bloqueada, mensaje, hoy}}
 *
 * La empresa es la de la SESION (RequestContext::tenantId()), nunca un dato de la peticion: nadie pregunta por otra empresa. El
 * ambiente es el de la peticion, de la misma fuente que la emision (AmbienteResolver::active(), 'certecf' si no hay). La
 * respuesta no lleva montos ni la fecha en que se bloquearia una empresa a la que el bloqueo no le esta habilitado.
 *
 * Si algo falla (la migracion master 027 sin aplicar, la master sin responder, cualquier error) se responde 200 con "nada que
 * mostrar" y el error va al error_log: este aviso es un recordatorio, y quien usa la app jamas ve un error ni un banner por esto.
 * Lo unico que no es 200 es lo que le toca a cualquier ruta: sin sesion valida, 401; con otro metodo que GET, 405.
 */

$auth = new AuthMiddleware();

// El Router responde el preflight (OPTIONS) antes de incluir un controller. Si llegara uno hasta aqui, no lleva token ni
// datos: no hay nada que revisar.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    return;
}

$validation = $auth->validateRequest();
if (!$validation['valid']) {
    $auth->sendUnauthorized($validation['message']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['status' => false, 'error' => 'Esta dirección solo admite consultas (GET).']);
    return;
}

try {
    $tenantId = RequestContext::tenantId();
    $modelo = new cobroPoliticaModel();
    $datos = $tenantId === null
        ? CobroPolitica::sinAviso($modelo->hoy())
        : $modelo->avisoDeEmpresa($tenantId, AmbienteResolver::active() ?? 'certecf');
    echo json_encode(['status' => true, 'data' => $datos]);
} catch (Throwable $e) {
    error_log('[aviso-pago] ' . $e->getMessage());
    echo json_encode(['status' => true, 'data' => CobroPolitica::sinAviso(date('Y-m-d'))]);
}
