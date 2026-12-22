<?php
// CRUD de Gastos.
// Ruta: /api/gastos  (requiere token X-API-KEY / Bearer via AuthMiddleware)
//   GET  /api/gastos               -> lista paginada (?page,?pageSize,?query,?categoria)
//   GET  /api/gastos/{id}          -> un gasto con sus lineas
//   GET  /api/gastos?id={id}       -> idem
//   GET  /api/gastos/stats         -> estadisticas
//   GET  /api/gastos/{id}/estado   -> consulta estado en DGII (e-CF emitido)
//   GET  /api/gastos/{id}/xml      -> XML firmado (e-CF emitido)
//   POST /api/gastos               -> crear (emitir:false lo guarda «Por emitir», sin enviarlo a la DGII)
//   POST /api/gastos/{id}/emitir   -> envia a la DGII un gasto guardado «Por emitir» (sin cuerpo)
//   POST /api/gastos/{id}/condicion -> cambia la condicion de una compra {tipo_pago 1|2, fecha_limite_pago?}
//                                     (docs/modules/cuentas.md: las compras a credito aparecen en Por pagar)
//   POST /api/gastos/leer-factura  -> lee una factura de una foto o PDF con IA (multipart, campo «archivo») y devuelve los
//                                     datos para rellenar la compra; no guarda nada (docs/integrations/ia-proveedores.md)
//                                     (campo opcional «perfil»: «compra», por defecto, o «gasto», el de «Registrar gasto»)
//
// Dos categorias (campo `categoria`):
//   - gastos_menores       -> E43 (peajes, suministros, pagos del personal).
//   - facturas_proveedores -> E41/E47 (emitidos por la empresa) y E31/E33/E34
//                             (recibidos del proveedor).
//
// Reglas de negocio (DGII):
//   - Compras (11/E41), Gastos Menores (13/E43) y Pagos Exterior (17/E47): la
//     empresa los EMITE a DGII como e-CF (firmar + enviar) reusando
//     ECFEmissionService. Guard DGII_ECF_EMISSION_ENABLED protege produccion.
//   - Recibidos (E31 Credito Fiscal, E33/E34 notas): es_auto_emision=false;
//     registro interno, no se envian a la DGII (ya los emitio el proveedor). El
//     usuario digita el NCF. E31 volvio el 2026-09-14: no todos los proveedores
//     lo envian por la recepcion e-CF. B01 sigue bloqueado.
//   - Inventario: las lineas con producto del catalogo suman (E31/E41/E47) o
//     restan (E34) existencias al registrar. Ver gastoMoverInventario.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-API-KEY, Authorization, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Allow: GET, POST, OPTIONS');
header('content-type: application/json; charset=utf-8');

require_once __DIR__ . '/../Models/gastoModel.php';
require_once __DIR__ . '/../Middleware/AuthMiddleware.php';

$gastoModel = new gastoModel();
$auth = new AuthMiddleware();

$authUserId = null;
if ($_SERVER['REQUEST_METHOD'] !== 'OPTIONS') {
    $validation = $auth->validateRequest();
    if (!$validation['valid']) {
        $auth->sendUnauthorized($validation['message']);
    }
    $authUserId = $validation['user_id'] ?? null;
}

// Id opcional desde la ruta /gastos/{id}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$pathId = preg_match('#/gastos/(\d+)#', $path, $m) ? (int) $m[1] : null;
// GET /api/gastos/stats -> estadisticas (stats no es numerico, no choca con /{id})
$isStatsRequest = (bool) preg_match('#/gastos/stats#', $path);
$isEstadoRequest = preg_match('#/gastos/(\d+)/estado#', $path, $estadoM);
$isXmlRequest = preg_match('#/gastos/(\d+)/xml#', $path, $xmlM);
$isEmitirRequest = preg_match('#/gastos/(\d+)/emitir#', $path, $emitirM);
$isCondicionRequest = preg_match('#/gastos/(\d+)/condicion#', $path, $condicionM);
$isLeerFacturaRequest = (bool) preg_match('#/gastos/leer-factura#', $path);

function gastoBody(): array
{
    $data = InputSanitizer::jsonInput();
    return is_array($data) ? $data : [];
}

function gastoRespond(bool $ok, $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($ok ? ['status' => true, 'data' => $payload] : ['status' => false, 'error' => $payload]);
}

/**
 * GET /api/gastos/stats
 * Estadisticas de gastos. Cada comprobante usa su propio tipo: E41 (Compras/11),
 * E43 (Gastos Menores/13), E47 (Pagos Exterior/17), E31 (Credito Fiscal/01) y
 * E33/E34 (notas). B01 queda fuera (el modelo lo excluye de las agregaciones).
 */
function handleGastosStats(gastoModel $gastoModel): void
{
    $stats = $gastoModel->getGastosStats();

    $labels = [
        'E41' => 'Comprobante de Compras (11)',
        'E43' => 'Comprobante para Gastos Menores (13)',
        'E47' => 'Comprobante para Pagos al Exterior (17)',
        'E31' => 'Crédito Fiscal (01)',
        'E33' => 'Nota de Débito (03)',
        'E34' => 'Nota de Crédito (04)',
    ];
    $categoriaLabels = [
        'gastos_menores' => 'Gastos Menores',
        'facturas_proveedores' => 'Facturas de Proveedores',
    ];

    foreach ($stats['por_tipo'] as &$tipo) {
        $tipo['nombre'] = $labels[$tipo['tipo_gasto']] ?? 'Desconocido';
        $tipo['total'] = (int) $tipo['total'];
        $tipo['monto_total'] = (float) $tipo['monto_total'];
        $tipo['subtotal_total'] = (float) $tipo['subtotal_total'];
        $tipo['itbis_total'] = (float) $tipo['itbis_total'];
        $tipo['auto_emitidos'] = (int) $tipo['auto_emitidos'];
        $tipo['recibidos'] = (int) $tipo['recibidos'];
    }
    unset($tipo);

    foreach ($stats['por_categoria'] as &$cat) {
        $cat['nombre'] = $categoriaLabels[$cat['categoria']] ?? 'Desconocido';
        $cat['total'] = (int) $cat['total'];
        $cat['monto_total'] = (float) $cat['monto_total'];
        $cat['itbis_total'] = (float) $cat['itbis_total'];
    }
    unset($cat);

    foreach ($stats['por_mes'] as &$mes) {
        $mes['total'] = (int) $mes['total'];
        $mes['monto_total'] = (float) $mes['monto_total'];
    }
    unset($mes);

    foreach ($stats['secuencias'] as &$seq) {
        $seq['secuencia_actual'] = (int) $seq['secuencia_actual'];
        $seq['total_emitidos'] = (int) $seq['total_emitidos'];
        $seq['nombre'] = $labels[$seq['type']] ?? 'Desconocido';
    }
    unset($seq);

    if ($stats['resumen']) {
        $stats['resumen']['total_gastos'] = (int) $stats['resumen']['total_gastos'];
        $stats['resumen']['monto_total'] = (float) $stats['resumen']['monto_total'];
        $stats['resumen']['subtotal_total'] = (float) $stats['resumen']['subtotal_total'];
        $stats['resumen']['itbis_total'] = (float) $stats['resumen']['itbis_total'];
        $stats['resumen']['tipos_distintos'] = (int) $stats['resumen']['tipos_distintos'];
    }

    $stats['ambiente_activo'] = $gastoModel->getActiveAmbiente();
    echo json_encode(['status' => true, 'data' => $stats]);
}

/**
 * GET /api/gastos/{id}/estado
 * Consulta el estado del e-CF emitido en DGII y actualiza el registro.
 */
function handleGastoEstado(int $gastoId, gastoModel $gastoModel): void
{
    $ecf = $gastoModel->getEcfData($gastoId);
    if (!$ecf) {
        gastoRespond(false, 'Gasto no encontrado', 404);
        return;
    }
    if (empty($ecf['track_id']) || empty($ecf['ncf'])) {
        gastoRespond(false, 'Este gasto todavía no se ha enviado a la DGII, así que no tiene estado que consultar.', 422);
        return;
    }
    // Antes del try: si la clase no esta cargada, el catch de abajo no la reconoce.
    require_once __DIR__ . '/../Utils/FacturacionElectronica/EcfUsuarioException.php';
    try {
        require_once __DIR__ . '/../Utils/FacturacionElectronica/ECFEmissionService.php';
        $service = new ECFEmissionService();
        $consulta = $service->consultarEstado($ecf['track_id'], $ecf['ncf'], $ecf['ambiente'] ?? null);
        $estadoNuevo = mapEstadoConsultaGasto($consulta);
        if ($estadoNuevo !== null) {
            $estadoAnterior = $ecf['estado_dgii'] ?? '';
            $gastoModel->updateEcfEstado($gastoId, $estadoNuevo, $consulta['data']);
            $ecf['estado_dgii'] = $estadoNuevo;
            if ($estadoAnterior !== $estadoNuevo) {
                AuditLogger::log([
                    'module' => 'gastos', 'action' => 'STATUS_CHANGE', 'entity_type' => 'gasto',
                    'entity_id' => $ecf['ncf'] ?? $gastoId,
                    'old_values' => ['estado_dgii' => $estadoAnterior],
                    'new_values' => ['estado_dgii' => $estadoNuevo],
                    'description' => 'Transicion de estado e-CF gasto: ' . $estadoAnterior . ' -> ' . $estadoNuevo . '.',
                ]);
            }

            // Si el e-CF es rechazado asincronamente y la secuencia no se consumió, revertir el contador
            $secuenciaUtilizada = normalizeSecuenciaUtilizadaGasto($consulta['data']['secuenciaUtilizada'] ?? null);
            if (($estadoNuevo === 'RECHAZADO' || $estadoNuevo === 'NO_ENCONTRADO') && 
                ($estadoAnterior !== 'RECHAZADO' && $estadoAnterior !== 'NO_ENCONTRADO')) {
                if ($secuenciaUtilizada === false) {
                    require_once __DIR__ . '/../Models/ncfModel.php';
                    $ncfModel = new ncfModel();
                    $tipoEcf = substr($ecf['ncf'], 0, 3);
                    $valor = (int) substr($ecf['ncf'], 3);
                    
                    $resultado = $ncfModel->rollbackECFSequence($tipoEcf, $valor, $ecf['ambiente'] ?? null);
                    error_log(sprintf(
                        '[ECF GASTO] consulta estado rollback: gasto_id=%d ncf=%s estado=%s -> %s',
                        $gastoId, $ecf['ncf'], $estadoNuevo, $resultado ? 'revertido' : 'rollback_sin_coincidencia'
                    ));
                }
            }
        }
        gastoRespond(true, [
            'gasto_id' => $gastoId,
            'ncf' => $ecf['ncf'],
            'track_id' => $ecf['track_id'],
            'estado_dgii' => $ecf['estado_dgii'],
            'secuencia_utilizada' => normalizeSecuenciaUtilizadaGasto($consulta['data']['secuenciaUtilizada'] ?? null),
            'consulta' => $consulta['data'],
        ]);
    } catch (EcfUsuarioException $e) {
        // Un caso que el usuario entiende (p. ej. el emisor sin configurar): su
        // texto llano. El tecnico sigue en getMessage(), para el log.
        error_log('[ECF GASTO] consulta estado gasto_id=' . $gastoId . ': ' . $e->getMessage());
        gastoRespond(false, $e->getMensajeUsuario(), 502);
    } catch (Throwable $e) {
        // Fallo de transporte o interno: el detalle (codigos HTTP de la DGII,
        // rutas, excepciones de PHP) no le sirve a quien consulta y no debe
        // salir del servidor.
        error_log('[ECF GASTO] consulta estado gasto_id=' . $gastoId . ': ' . $e->getMessage());
        gastoRespond(false, 'No se pudo consultar el estado en la DGII. Inténtalo de nuevo en unos minutos.', 502);
    }
}

/**
 * Mapea el codigo de la consulta de estado DGII a nuestro estado interno.
 */
function mapEstadoConsultaGasto(array $consulta): ?string
{
    $data = is_array($consulta['data'] ?? null) ? $consulta['data'] : [];
    $codigo = $data['codigo'] ?? $data['estado'] ?? null;
    if (!is_numeric($codigo)) {
        return null;
    }
    // Codigos DGII: 0=No encontrado, 1=Aceptado, 2=Rechazado, 3=En Proceso, 4=Aceptado Condicional.
    switch ((int) $codigo) {
        case 0: return 'NO_ENCONTRADO';
        case 1: return 'ACEPTADO';
        case 2: return 'RECHAZADO';
        case 3: return 'EN_PROCESO';
        case 4: return 'ACEPTADO_CONDICIONAL';
        default: return null;
    }
}

/**
 * Normaliza el flag `secuenciaUtilizada` de DGII a bool|null.
 * false => el e-NCF puede reutilizarse en un nuevo envio; true => consumido.
 */
function normalizeSecuenciaUtilizadaGasto($value): ?bool
{
    if ($value === null || $value === '') {
        return null;
    }
    return (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

/**
 * GET /api/gastos/{id}/xml
 * Devuelve el XML firmado del e-CF emitido.
 */
function handleGastoXml(int $gastoId, gastoModel $gastoModel): void
{
    $xml = $gastoModel->getXmlFirmado($gastoId);
    if (!$xml) {
        gastoRespond(false, 'Este gasto todavía no se ha enviado a la DGII, así que no hay comprobante firmado para descargar.', 404);
        return;
    }
    header('Content-Type: application/xml; charset=utf-8');
    $filename = ($xml['e_ncf'] ?? 'gasto') . '.xml';
    header('Content-Disposition: inline; filename="' . $filename . '"');
    echo $xml['xml'];
}

/**
 * POST /api/gastos/{id}/emitir
 * Envia a la DGII un gasto guardado «Por emitir» (alta con emitir:false). Sin cuerpo. Un envio repetido gasta un
 * e-NCF y no se deshace: GastoEnvioDiferido lo reclama con un UPDATE atomico antes de llamar a la DGII, y lo dudoso
 * queda en ERROR sin reenviarse. Respuestas: 200 con el gasto (su estado_dgii es lo que contesto la DGII: tambien
 * puede ser RECHAZADO o ERROR, y el front avisa segun ese estado); 404 (no existe); 409 (no se puede enviar: recibido,
 * ya enviado, otro ambiente, envio apagado, otro envio en curso); 422 (falla que no llego a la DGII: sigue «Por
 * emitir»); 502 (falla dudosa: queda en ERROR). Los textos son llanos; el detalle tecnico va a la bitacora y al
 * error_log. El inventario ya se movio al registrar el gasto: enviar no lo toca.
 */
function handleGastoEmitir(int $gastoId, gastoModel $gastoModel, ?int $userId): void
{
    // Aqui y no arriba: si falta el archivo solo falla esta ruta, no todas las de /api/gastos.
    require_once __DIR__ . '/../Utils/Gastos/GastoEnvioDiferido.php';

    try {
        $servicio = new GastoEnvioDiferido(
            Database::getInstance()->getConnection(),
            static fn (array $gasto, string $hoy): array => $gastoModel->emitirGastoGuardado($gasto, $hoy),
            static fn (): string => date('Y-m-d H:i:s') // hora RD: ZonaHoraria.php fija la zona de PHP
        );
        $r = $servicio->enviar($gastoId, $gastoModel->getActiveAmbiente(), $gastoModel->envioHabilitado());
    } catch (Throwable $e) {
        error_log('[ECF GASTO] emitir gasto_id=' . $gastoId . ': ' . $e->getMessage());
        gastoRespond(false, 'No se pudo enviar el comprobante. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.', 500);
        return;
    }

    // Solo hay evento si se envio o si el emisor llego a correr: un 404 o un 409 no cambian nada.
    if ($r['ok'] || $r['intento']) {
        $g = $r['ok'] ? $r['gasto'] : [];
        // El 200 tambien sale cuando la DGII contesto «rechazado» o no dio un veredicto: el e-NCF ya esta gastado, pero la
        // bitacora no puede anotarlo como un envio que salio bien (la pantalla lo avisa segun este mismo estado).
        $estadoFinal = (string) ($g['estado_dgii'] ?? '');
        $conforme = $r['ok'] && GastoEnvioReglas::envioConforme($estadoFinal);
        $veredicto = $estadoFinal !== '' ? $estadoFinal : 'sin un veredicto';
        AuditLogger::log([
            'module' => 'gastos', 'action' => 'EMIT', 'entity_type' => 'gasto', 'entity_id' => $gastoId,
            'user_id' => $userId,
            'old_values' => ['estado_dgii' => GastoEnvioReglas::PENDIENTE],
            'new_values' => $r['ok'] ? [
                'ncf' => $g['ncf'] ?? null, 'track_id' => $g['track_id'] ?? null,
                'estado_dgii' => $g['estado_dgii'] ?? null, 'fecha' => $g['fecha'] ?? null,
            ] : null,
            'success' => $conforme,
            'error_message' => $conforme ? null : ($r['ok']
                ? 'La DGII respondió ' . $veredicto . ' al comprobante ' . (string) ($g['ncf'] ?? '') . '.'
                : (string) ($r['detalle'] ?? $r['mensaje'])),
            'description' => $r['ok']
                ? 'Gasto ' . (string) ($g['tipo_gasto'] ?? '') . ' enviado a la DGII (' . (string) ($g['ncf'] ?? '') . ')'
                    . ($conforme ? '.' : ' pero la DGII respondió ' . $veredicto . '.')
                : 'Fallo enviando a la DGII el gasto ' . $gastoId . '.',
        ]);
    }

    if ($r['ok']) {
        gastoRespond(true, $r['gasto'], 200);
        return;
    }
    gastoRespond(false, $r['mensaje'], $r['http']);
}

/**
 * POST /api/gastos/{id}/condicion {tipo_pago, fecha_limite_pago?}: cambia la condicion (contado o credito) de una compra ya
 * registrada. Es lo unico que se edita de una compra: en una E41/E47 solo mientras la DGII no la haya aceptado, y con
 * abonos en Por pagar no pasa a contado (GastoCondicion). Responde el gasto como quedo.
 */
function handleGastoCondicion(int $gastoId, gastoModel $gastoModel): void
{
    $antes = $gastoModel->getGasto($gastoId);
    $r = (new GastoCondicion(Database::getInstance()->getConnection()))->cambiar($gastoId, (object) gastoBody());
    if ($r[0] !== 'success') {
        gastoRespond(false, $r[1], $r[2]);
        return;
    }
    $gasto = $gastoModel->getGasto($gastoId) ?? $r[1];
    AuditLogger::log([
        'module' => 'gastos', 'action' => 'UPDATE', 'entity_type' => 'gasto', 'entity_id' => $gastoId,
        'old_values' => ['tipo_pago' => $antes['tipo_pago'] ?? null, 'fecha_limite_pago' => $antes['fecha_limite_pago'] ?? null],
        'new_values' => ['tipo_pago' => $gasto['tipo_pago'] ?? null, 'fecha_limite_pago' => $gasto['fecha_limite_pago'] ?? null],
        'description' => 'Condición de pago de la compra cambiada a '
            . ((int) ($gasto['tipo_pago'] ?? 1) === GastoCondicion::CREDITO ? 'crédito.' : 'contado.'),
    ]);
    gastoRespond(true, $gasto);
}

/**
 * POST /api/gastos/leer-factura (multipart, campo «archivo»): lee una factura de una foto o PDF con IA y devuelve los datos
 * para rellenar la compra. No guarda nada: la persona revisa y registra la compra como siempre. Todo el flujo (puertas,
 * archivo, tope mensual, lectura con los proveedores de IA, validacion) vive en LecturaFacturaServicio; aqui solo se arma con lo del entorno
 * y se responde. Spec: docs/specs/lectura-factura-foto.md y docs/specs/ia-varios-proveedores.md; guia: docs/integrations/ia-proveedores.md.
 *
 * Campo opcional «perfil» (multipart): «compra» (por defecto: la factura de un proveedor, con NCF) o «gasto» (el ticket o recibo de un
 * gasto menor, E43, del formulario «Registrar gasto»: sin NCF ni fecha obligatorios). Es el MISMO flujo, con el mismo cupo del mes y las
 * mismas llaves; cambian las reglas de lectura y los textos de error. El valor se lee aqui tal cual (puede llegar hasta un arreglo si
 * alguien manda perfil[]=...) y el servicio decide si vale: cualquier otro valor es un 400 que no gasta cupo ni llama a nadie.
 * Spec: docs/specs/lectura-factura-gastos.md.
 *
 * Respuestas: 200 {status, data}; 400 sin archivo o un perfil que no se reconoce; 403 la empresa esta fuera del piloto; 413 el archivo pesa demasiado;
 * 422 un tipo que no se lee o no es un comprobante; 429 sin lecturas este mes; 502 el modelo no pudo leerlo; 503 la funcion
 * no esta disponible. Los textos son llanos; el detalle tecnico va a la bitacora (LECTURA_FOTO) y al error_log, sin el
 * archivo ni lo que leyo el modelo.
 */
function handleGastoLeerFactura(?int $userId): void
{
    // El perfil tal cual llego (un texto, o hasta un arreglo): el servicio lo valida. Va antes del try porque el catch de abajo elige
    // el texto del 503 (el del formulario de compra o el del de gasto).
    $perfil = $_POST['perfil'] ?? null;
    try {
        // Aqui y no arriba: si falta un archivo solo falla esta ruta, no todas las de /api/gastos.
        require_once __DIR__ . '/../TenantResolver.php';
        require_once __DIR__ . '/../AuditLogger.php';
        require_once __DIR__ . '/../Utils/Ia/LecturaFactura.php';
        require_once __DIR__ . '/../Utils/Ia/IaLecturaUso.php';
        require_once __DIR__ . '/../Utils/Ia/LecturaFacturaCadena.php';
        require_once __DIR__ . '/../Utils/Ia/LecturaFacturaServicio.php';

        // La lectura espera a los proveedores de IA hasta 45 s en total: sin esto el limite de PHP (30 s por defecto) cortaria el script a medias.
        @set_time_limit(60);
        $servicio = new LecturaFacturaServicio(
            LecturaFacturaCadena::desdeEntorno(),
            new IaLecturaUso(),
            LecturaFactura::configuracionDeEntorno(),
            LecturaFactura::limiteBytes((string) ini_get('upload_max_filesize'), (string) ini_get('post_max_size')),
            LecturaFactura::presupuestoSeg((int) ini_get('max_execution_time')),
            static function (array $fila) use ($userId): void {
                AuditLogger::log($fila + ['user_id' => $userId]);
            }
        );
        // Si el script muere antes de confirmar la lectura (error fatal, tiempo agotado), el cierre devuelve el cupo.
        register_shutdown_function([$servicio, 'cerrarPendiente']);

        $subida = isset($_FILES['archivo']) && is_array($_FILES['archivo']) ? $_FILES['archivo'] : null;
        if ($subida === null && LecturaFactura::pasaPostMax((int) ($_SERVER['CONTENT_LENGTH'] ?? 0), (string) ini_get('post_max_size'))) {
            // Si la peticion entera pasa post_max_size, PHP descarta $_FILES y $_POST: parece «sin archivo» y era muy pesada.
            $subida = ['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0, 'tmp_name' => ''];
        }
        $empresa = TenantResolver::current();
        $r = $servicio->leer($subida, $empresa === null ? null : ['id' => (int) ($empresa['id'] ?? 0), 'rnc' => (string) ($empresa['rnc'] ?? '')], $perfil);
    } catch (Throwable $e) {
        // Solo la clase y el mensaje recortado: nunca el archivo, el pedido ni lo que leyo el modelo.
        error_log('[LecturaFactura] ' . get_class($e) . ': ' . substr((string) preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200));
        if (is_string($perfil) && trim($perfil) === 'gasto') {
            // El texto habla del formulario desde el que se pidio la lectura.
            gastoRespond(false, 'La lectura por foto no está disponible ahora. Registra el gasto a mano.', 503);
            return;
        }
        gastoRespond(false, 'La lectura por foto no está disponible ahora. Registra la compra a mano.', 503);
        return;
    }
    gastoRespond($r['ok'], $r['payload'], $r['http']);
}

/**
 * Mueve el inventario de la compra recien guardada (ver
 * inventoryModel::registrarCompra). Va DESPUES de guardar: el gasto ya existe,
 * asi que un problema de inventario no puede tumbar la respuesta; queda en el
 * log y se corrige con un ajuste. is_file antes del require porque un require
 * fallido es fatal y no lo atrapa el try/catch (mismo criterio que facturaController).
 */
function gastoMoverInventario(array $gasto, ?int $userId): void
{
    try {
        $ruta = __DIR__ . '/../Models/inventoryModel.php';
        if (!is_file($ruta)) {
            throw new RuntimeException('falta ' . $ruta);
        }
        require_once $ruta;
        (new inventoryModel())->registrarCompra(
            (int) ($gasto['id'] ?? 0),
            $gasto['items'] ?? [],
            (string) ($gasto['tipo_gasto'] ?? ''),
            isset($gasto['estado_dgii']) ? (string) $gasto['estado_dgii'] : null,
            $userId
        );
    } catch (Throwable $e) {
        error_log('[inventario] no se pudo mover el inventario del gasto: ' . $e->getMessage());
    }
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if ($isStatsRequest) {
            handleGastosStats($gastoModel);
            break;
        }
        if ($isEstadoRequest) {
            handleGastoEstado((int) $estadoM[1], $gastoModel);
            break;
        }
        if ($isXmlRequest) {
            handleGastoXml((int) $xmlM[1], $gastoModel);
            break;
        }
        $id = $pathId ?? (isset($_GET['id']) && is_numeric($_GET['id']) ? (int) $_GET['id'] : null);
        if ($id !== null) {
            $gasto = $gastoModel->getGasto($id);
            if ($gasto === null) {
                gastoRespond(false, 'Gasto no encontrado', 404);
                break;
            }
            gastoRespond(true, $gasto);
            break;
        }
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int) $_GET['page'] : 1;
        $pageSize = isset($_GET['pageSize']) && is_numeric($_GET['pageSize']) && $_GET['pageSize'] > 0 ? (int) $_GET['pageSize'] : 10;
        $query = $_GET['query'] ?? null;
        // Filtro opcional por categoria (gastos_menores | facturas_proveedores).
        $categoria = isset($_GET['categoria']) ? strtolower(trim((string) $_GET['categoria'])) : null;
        $offset = ($page - 1) * $pageSize;
        $gastos = $gastoModel->getGastosPaginated($offset, $pageSize, $query, $categoria);
        $total = $gastoModel->getGastosCount($query, $categoria);
        echo json_encode([
            'status' => true,
            'data' => $gastos,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'total' => $total,
                'totalPages' => (int) ceil($total / $pageSize),
            ],
        ]);
        break;

    case 'POST':
        // POST /api/gastos/{id}/emitir: envia un gasto guardado «Por emitir». Va ANTES del alta: la ruta tambien empieza
        // por /gastos y no trae cuerpo, asi que caeria en las validaciones del alta y se rechazaria.
        if ($isEmitirRequest) {
            handleGastoEmitir((int) $emitirM[1], $gastoModel, $authUserId !== null ? (int) $authUserId : null);
            break;
        }
        // POST /api/gastos/{id}/condicion: cambia contado/credito de una compra. Antes del alta, como /emitir.
        if ($isCondicionRequest) {
            handleGastoCondicion((int) $condicionM[1], $gastoModel);
            break;
        }
        // POST /api/gastos/leer-factura: lee una factura de una foto o PDF (multipart, campo «archivo») y devuelve los datos
        // para rellenar la compra; no guarda nada. Va ANTES del alta por lo mismo: no trae el cuerpo JSON de un gasto, asi
        // que caeria en las validaciones del alta y se rechazaria.
        if ($isLeerFacturaRequest) {
            handleGastoLeerFactura($authUserId !== null ? (int) $authUserId : null);
            break;
        }
        $body = gastoBody();
        // Los textos de estas validaciones llegan tal cual al formulario de
        // gasto/compra: hablan de lo que se elige en pantalla, no de los campos.
        if (empty($body['categoria'])) {
            gastoRespond(false, 'Elige si es un gasto menor o una compra a proveedor.', 422);
            break;
        }
        if (empty($body['tipo_gasto'])) {
            gastoRespond(false, 'Elige el tipo de comprobante.', 422);
            break;
        }
        // Tipo de Bienes y Servicios Comprados (campo 3 del 606). El codigo
        // exacto lo valida el modelo contra el catalogo; aqui solo se corta
        // temprano con un 422 en vez de un 400 generico.
        if (empty($body['tipo_bienes_servicios'])) {
            gastoRespond(false, 'Elige el tipo de costo o gasto.', 422);
            break;
        }
        // rnc_proveedor: requerido salvo Gastos Menores (E43).
        if (empty($body['rnc_proveedor']) && strtoupper(trim((string) $body['tipo_gasto'])) !== 'E43') {
            gastoRespond(false, 'Elige un proveedor que tenga RNC. Solo los gastos menores se pueden registrar sin proveedor.', 422);
            break;
        }
        if (empty($body['nombre_proveedor']) && strtoupper(trim((string) $body['tipo_gasto'])) !== 'E43') {
            gastoRespond(false, 'Falta el nombre del proveedor. Complétalo en Proveedores y vuelve a intentarlo.', 422);
            break;
        }
        if (!isset($body['items']) || !is_array($body['items']) || count($body['items']) === 0) {
            gastoRespond(false, 'Agrega al menos una línea con descripción e importe.', 422);
            break;
        }
        // Cantidades: mayor que 0, entera si la unidad no admite fracciones y
        // hasta 2 decimales en lo que se emite a la DGII (3 en lo recibido).
        // Aqui y no dentro de createGasto: la auto-emision reserva el e-NCF alla,
        // y este corte tiene que ser un 422 antes de tocar la secuencia.
        $problemaCantidad = $gastoModel->problemaCantidades($body['items'], (string) $body['tipo_gasto']);
        if ($problemaCantidad !== null) {
            gastoRespond(false, $problemaCantidad, 422);
            break;
        }
        // «Emitir a la DGII» (solo cuenta en E41/E43/E47; true si no viene). Algo que no es un booleano claro es 422 y no
        // «enviar de todos modos»: un envio gasta un e-NCF y no se deshace.
        $emitir = GastoEnvioReglas::leerEmitir($body);
        if ($emitir === null) {
            gastoRespond(false, 'El valor de «emitir» no es válido: usa true o false.', 422);
            break;
        }
        $body['emitir'] = $emitir;
        $body['user_id'] = $authUserId ?? ($body['user_id'] ?? null);

        $result = $gastoModel->createGasto($body);
        $tipoAlta = strtoupper(trim((string) ($body['tipo_gasto'] ?? '')));
        $auto = in_array($tipoAlta, ['E41', 'E43', 'E47'], true);
        // Registrar sin enviar (interruptor apagado) no es una emision: en la bitacora es un CREATE.
        $sinEnviar = GastoEnvioReglas::guardarSinEnviar($tipoAlta, $emitir);
        $envia = $auto && !$sinEnviar;
        if ($result[0] !== 'success') {
            // Sin esto un gasto que la DGII rechaza (o que no pasa la validacion)
            // desaparece sin rastro: el usuario ve el error y la bitacora nada.
            // A la bitacora va el detalle tecnico cuando el modelo lo trae
            // ($result[2]: excepcion de la DB, estado del duplicado); al usuario,
            // solo el texto llano de $result[1].
            $detalle = $result[2] ?? $result[1];
            AuditLogger::log([
                'module' => 'gastos', 'action' => $envia ? 'EMIT' : 'CREATE',
                'entity_type' => 'gasto',
                'new_values' => $body,
                'success' => false,
                'error_message' => is_string($detalle) ? $detalle : json_encode($detalle),
                'description' => ($envia ? 'Fallo emitiendo gasto como e-CF ' : 'Fallo registrando gasto ')
                    . (string) ($body['tipo_gasto'] ?? '') . '.',
            ]);
        }
        if ($result[0] === 'success') {
            AuditLogger::log([
                'module' => 'gastos', 'action' => $envia ? 'EMIT' : 'CREATE',
                'entity_type' => 'gasto',
                'entity_id' => is_array($result[1]) ? ($result[1]['id'] ?? null) : null,
                'new_values' => is_array($result[1]) ? $result[1] : $body,
                'description' => ($envia ? 'Gasto emitido como e-CF '
                    : ($sinEnviar ? 'Gasto registrado sin enviar a la DGII ' : 'Gasto registrado '))
                    . (string) ($body['tipo_gasto'] ?? '') . '.',
            ]);
            if (is_array($result[1])) {
                gastoMoverInventario($result[1], $authUserId !== null ? (int) $authUserId : null);
            }
        }
        gastoRespond($result[0] === 'success', $result[1], $result[0] === 'success' ? 201 : 400);
        break;

    default:
        gastoRespond(false, 'Esta acción no está disponible.', 405);
}
