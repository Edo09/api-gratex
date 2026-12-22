<?php
header('Access-Control-Allow-Origin: *');
header("Access-Control-Allow-Headers: X-API-KEY, Authorization, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
header("Allow: GET, POST, OPTIONS, PUT, DELETE");
header('content-type: application/json; charset=utf-8');
require_once(__DIR__ . '/../Models/cuentaModel.php');
require_once(__DIR__ . '/../Utils/Cuentas/CuentaReglas.php');
require_once(__DIR__ . '/../Middleware/AuthMiddleware.php');
require_once(__DIR__ . '/../Utils/InputSanitizer.php');
require_once(__DIR__ . '/../RequestContext.php');
require_once(__DIR__ . '/../Models/RoleModel.php');
require_once(__DIR__ . '/../PermissionGate.php');

/*
 * /api/cuentas-cobrar y /api/cuentas-pagar (docs/modules/cuentas.md): el Router define CUENTAS_SEGMENTO antes de incluir
 * este archivo, y el modulo RBAC se llama igual que el segmento.
 *
 *   GET  /?page&pageSize&query&estado          la lista (abiertas, por defecto)
 *   GET  /resumen                              total, vencido y antiguedad
 *   GET  /estado-cuenta?client_id|rnc|nombre   las cuentas de un cliente o proveedor
 *   GET  /pagos?proveedor_rnc|proveedor&documento&desde&hasta&page&pageSize
 *                                              lo pagado a proveedores (solo /api/cuentas-pagar)
 *   GET  /{id}                                 una cuenta con sus abonos, desglose y notas
 *   POST /{id}/abonos                          registrar un abono
 *   POST /abonos/{id}/anular                   anular un abono (nunca se borra)
 *   POST /saldos                               cargar un saldo inicial
 *   POST /{id}/anular                          anular un saldo inicial sin abonos
 *   GET  /arranque, PUT /arranque              desde que fecha se llevan las cuentas
 *
 * Las reglas viven en CuentaReglas, el SQL en cuentaModel y la sincronizacion con los documentos en
 * CuentaSincronizador. La lista, el resumen, el estado de cuenta y los pagos sincronizan antes de leer. Orden de las revisiones,
 * como cobroController: token (401), modulo (403), ruta (404 / 405) y recien entonces la base.
 */

function cuentasResponderError(array $resultado): void
{
    http_response_code((int) ($resultado[2] ?? 500));
    $sobre = ['status' => false, 'error' => $resultado[1]];
    if (!empty($resultado[3])) {
        $sobre['codigo'] = $resultado[3];
    }
    if (isset($resultado[4])) {
        $sobre['data'] = $resultado[4];
    }
    echo json_encode($sobre);
}

function cuentasResponder(mixed $datos): void
{
    echo json_encode(['status' => true, 'data' => $datos]);
}

/** Lo que va a la bitacora de una cuenta (sin abonos: cada uno tiene su evento). */
function cuentasResumenAuditoria(array $c): array
{
    return array_intersect_key($c, array_flip(['id', 'documento', 'tipo_documento', 'monto', 'abonado', 'saldo', 'estado', 'fecha_vencimiento']))
        + ['tercero' => $c['tercero']['nombre'] ?? null];
}

$auth = new AuthMiddleware();

// El Router responde el preflight antes de incluir un controller; si llegara aqui no lleva token ni datos.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    return;
}

$validation = $auth->validateRequest();
if (!$validation['valid']) {
    $auth->sendUnauthorized($validation['message']);
}

$segmento = defined('CUENTAS_SEGMENTO') && CUENTAS_SEGMENTO === 'cuentas-pagar' ? 'cuentas-pagar' : 'cuentas-cobrar';
$tipo = $segmento === 'cuentas-pagar' ? 'pagar' : 'cobrar';

// El modulo se exige SIEMPRE, tambien con PERMISSIONS_ENFORCE en modo sombra (como cobroController).
$permisos = ($validation['user_id'] ?? null) === null
    ? []
    : (new RoleModel())->getPermissionsForRole($validation['tenant_id'] ?? null, (string) ($validation['role'] ?? ''));
if (!PermissionGate::permMatches($permisos, $segmento)) {
    AuditMiddleware::logAccessDenied(
        $segmento,
        'rol sin permiso',
        ['permiso_requerido' => $segmento, 'metodo' => $_SERVER['REQUEST_METHOD']],
        "Acceso denegado: el rol no tiene el modulo {$segmento}."
    );
    cuentasResponderError(['error', CuentaReglas::MSG_SIN_PERMISO, 403]);
    return;
}

$ruta = CuentaReglas::ruta($_SERVER['REQUEST_METHOD'], (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $segmento);
if ($ruta['accion'] === 'desconocida') {
    cuentasResponderError(['error', CuentaReglas::MSG_RUTA, 404]);
    return;
}
if ($ruta['accion'] === 'metodo') {
    cuentasResponderError(['error', CuentaReglas::MSG_METODO_HTTP, 405]);
    return;
}

$body = InputSanitizer::jsonInput(false);
if (!is_object($body)) {
    $body = new stdClass();
}

try {
    $modelo = new cuentaModel();
    $usuarioId = RequestContext::userId();
    $esAdmin = strtolower((string) ($validation['role'] ?? '')) === 'admin';

    switch ($ruta['accion']) {
        case 'lista':
        case 'resumen':
        case 'estado_cuenta':
        case 'pagos':
            $filtros = null;
            if ($ruta['accion'] === 'lista' || $ruta['accion'] === 'pagos') {
                $filtros = $ruta['accion'] === 'lista' ? CuentaReglas::validarFiltros($_GET) : CuentaReglas::validarFiltrosPagos($_GET);
                if ($filtros[0] !== 'success') {
                    cuentasResponderError($filtros);
                    break;
                }
            }
            $aviso = $modelo->sincronizar();
            if ($ruta['accion'] === 'lista') {
                $r = $modelo->listar($tipo, $filtros[1]);
            } elseif ($ruta['accion'] === 'resumen') {
                $r = $modelo->resumen($tipo);
            } elseif ($ruta['accion'] === 'pagos') {
                $r = $modelo->pagos($filtros[1]);
            } else {
                $tercero = [];
                foreach (['client_id', 'rnc', 'nombre'] as $clave) {
                    $valor = $_GET[$clave] ?? null;
                    if (is_string($valor) && trim($valor) !== '' && ($clave !== 'client_id' || CobroReglas::idDe($valor) !== null)) {
                        $tercero = [$clave => $clave === 'client_id' ? CobroReglas::idDe($valor) : trim($valor)];
                        break;
                    }
                }
                $r = $modelo->estadoCuenta($tipo, $tercero);
            }
            if ($r[0] !== 'success') {
                cuentasResponderError($r);
                break;
            }
            cuentasResponder($r[1] + ['arranque' => $modelo->arranque(), 'aviso' => $aviso]);
            break;

        case 'detalle':
            $r = $modelo->detalle($tipo, $ruta['id']);
            $r[0] === 'success' ? cuentasResponder($r[1]) : cuentasResponderError($r);
            break;

        case 'arranque':
            cuentasResponder(['fecha_arranque' => $modelo->arranque(), 'editable' => $modelo->arranqueEditable($esAdmin)]);
            break;

        case 'guardar_arranque':
            $v = CuentaReglas::validarArranque($body, $modelo->hoy());
            if ($v[0] !== 'success') {
                cuentasResponderError($v);
                break;
            }
            $anterior = $modelo->arranque();
            $r = $modelo->guardarArranque($v[1]['fecha_arranque'], $esAdmin, $usuarioId);
            if ($r[0] !== 'success') {
                cuentasResponderError($r);
                break;
            }
            if ($anterior !== $r[1]['fecha_arranque']) {
                AuditLogger::log([
                    'module' => $segmento, 'action' => 'UPDATE_ARRANQUE', 'entity_type' => 'cuentas_config', 'entity_id' => 1,
                    'old_values' => ['fecha_arranque' => $anterior], 'new_values' => ['fecha_arranque' => $r[1]['fecha_arranque']],
                    'description' => $anterior === null
                        ? 'Las cuentas se llevan desde el ' . $r[1]['fecha_arranque'] . '.'
                        : 'La fecha de arranque de las cuentas pasó del ' . $anterior . ' al ' . $r[1]['fecha_arranque'] . '.',
                ]);
            }
            cuentasResponder($r[1]);
            break;

        case 'abonar':
            $v = CuentaReglas::validarAbono($body, $modelo->hoy());
            if ($v[0] !== 'success') {
                cuentasResponderError($v);
                break;
            }
            $r = $modelo->registrarAbono($tipo, $ruta['id'], $v[1], $usuarioId);
            if ($r[0] !== 'success') {
                cuentasResponderError($r);
                break;
            }
            // Una repeticion (misma clave) devuelve el abono de la primera vez: no se anota otra vez.
            if (!$r[1]['repetido']) {
                AuditLogger::log([
                    'module' => $segmento, 'action' => 'CREATE_ABONO', 'entity_type' => 'cuenta_abono', 'entity_id' => $r[1]['abono']['id'],
                    'new_values' => ['abono' => $r[1]['abono'], 'cuenta' => cuentasResumenAuditoria($r[1]['cuenta'])],
                    'description' => 'Abono de ' . CobroReglas::texto(CobroReglas::centavos($r[1]['abono']['monto']) ?? 0) . ' a ' . $r[1]['cuenta']['documento'] . '.',
                ]);
            }
            cuentasResponder($r[1]);
            break;

        case 'anular_abono':
        case 'anular_saldo':
            $motivo = CobroReglas::texto255($body->motivo ?? null, 255);
            if ($motivo[0] !== 'ok') {
                cuentasResponderError(['error', 'El motivo puede tener como máximo 255 caracteres.', 422]);
                break;
            }
            $r = $ruta['accion'] === 'anular_abono'
                ? $modelo->anularAbono($tipo, $ruta['id'], $motivo[1], $usuarioId)
                : $modelo->anularSaldo($tipo, $ruta['id'], $motivo[1], $usuarioId);
            if ($r[0] !== 'success') {
                cuentasResponderError($r);
                break;
            }
            if (!$r[1]['repetido']) {
                $abono = $ruta['accion'] === 'anular_abono';
                AuditLogger::log([
                    'module' => $segmento, 'action' => $abono ? 'ANNUL_ABONO' : 'ANNUL_SALDO',
                    'entity_type' => $abono ? 'cuenta_abono' : 'cuenta', 'entity_id' => $ruta['id'],
                    'new_values' => ($abono ? ['abono' => $r[1]['abono']] : []) + ['cuenta' => cuentasResumenAuditoria($r[1]['cuenta']), 'motivo' => $motivo[1]],
                    'description' => $abono
                        ? 'Abono anulado de ' . $r[1]['cuenta']['documento'] . '.'
                        : 'Saldo inicial anulado: ' . $r[1]['cuenta']['documento'] . '.',
                ]);
            }
            cuentasResponder($r[1]);
            break;

        case 'crear_saldo':
            $v = CuentaReglas::validarSaldo($tipo, $body, $modelo->hoy());
            if ($v[0] !== 'success') {
                cuentasResponderError($v);
                break;
            }
            $r = $modelo->crearSaldo($tipo, $v[1], $usuarioId);
            if ($r[0] !== 'success') {
                cuentasResponderError($r);
                break;
            }
            if (!$r[1]['repetido']) {
                AuditLogger::log([
                    'module' => $segmento, 'action' => 'CREATE_SALDO', 'entity_type' => 'cuenta', 'entity_id' => $r[1]['cuenta']['id'],
                    'new_values' => cuentasResumenAuditoria($r[1]['cuenta']),
                    'description' => 'Saldo inicial de ' . ($r[1]['cuenta']['tercero']['nombre'] ?? '') . ' cargado.',
                ]);
            }
            cuentasResponder($r[1]);
            break;
    }
} catch (Throwable $e) {
    error_log('[cuentas] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    cuentasResponderError(['error', 'No se pudo completar. Intenta de nuevo.', 500]);
}
