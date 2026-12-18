<?php
// Branding de la Representacion Impresa por tenant (plantilla, color, logo).
// Ruta: /api/branding (requiere token; el tenant sale SIEMPRE del token,
// nunca del body).
//   GET    /api/branding          -> branding actual + plantillas disponibles
//                                    + cotizacion_formato, pos_enabled,
//                                    inventario_estricto y factura_simple_ajustes
//                                    (solo lectura)
//   PUT    /api/branding          -> {template?, accent_color?} (422 si invalido)
//   POST   /api/branding/logo     -> multipart campo "logo" (png/jpg, max 2 MB)
//   DELETE /api/branding/logo     -> elimina el logo (vuelve al global)
//   POST   /api/branding/preview  -> {template?, accent_color?, no_electronica?, grid?}
//                                    PDF de muestra base64 (?format=download),
//                                    SIN persistir nada. grid=true superpone una
//                                    rejilla de calibracion (disenar a la medida).
//
// Requiere modo multi-tenant: el branding vive en master.tenants
// (pdf_template, pdf_accent_color, logo_path). En single-tenant responde 409.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-API-KEY, X-API-SECRET, Authorization, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE');
header('Allow: GET, POST, OPTIONS, PUT, DELETE');
header('content-type: application/json; charset=utf-8');

require_once __DIR__ . '/../Middleware/AuthMiddleware.php';
require_once __DIR__ . '/../MasterDatabase.php';
require_once __DIR__ . '/../Utils/Pdf/BrandingResolver.php';
require_once __DIR__ . '/../Utils/LogoStorage.php';
require_once __DIR__ . '/../Utils/FacturaSimpleAjustes.php';

$auth = new AuthMiddleware();
$tenantId = null;
if ($_SERVER['REQUEST_METHOD'] !== 'OPTIONS') {
    $validation = $auth->validateRequest();
    if (!$validation['valid']) {
        $auth->sendUnauthorized($validation['message']);
    }
    $tenantId = isset($validation['tenant_id']) && $validation['tenant_id'] !== null
        ? (int) $validation['tenant_id']
        : null;
    if ($tenantId === null) {
        http_response_code(409);
        echo json_encode([
            'status' => false,
            // Instalacion single-tenant: el branding vive en master.tenants.
            'error' => 'La personalización del diseño de facturas no está disponible en esta instalación.',
        ]);
        exit;
    }
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$isLogo = (bool) preg_match('#/branding/logo$#', $path);
$isPreview = (bool) preg_match('#/branding/preview$#', $path);

function brBody(): array
{
    $data = InputSanitizer::jsonInput();
    return is_array($data) ? $data : [];
}

function brRespond(bool $ok, $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($ok ? ['status' => true, 'data' => $payload] : ['status' => false, 'error' => $payload]);
    exit;
}

/** Branding actual del tenant, leido fresco de master. */
function brCurrent(int $tenantId): array
{
    $tenant = MasterDatabase::getInstance()->getTenantById($tenantId);
    if (!$tenant) {
        brRespond(false, 'No se encontró tu empresa o está desactivada. Comunícate con soporte.', 404);
    }
    return [
        'template'            => $tenant['pdf_template'] ?? BrandingResolver::DEFAULT_TEMPLATE,
        'accent_color'        => $tenant['pdf_accent_color'] ?? null,
        'logo_path'           => $tenant['logo_path'] ?? null,
        'has_custom_logo'     => !empty($tenant['logo_path']),
        // El logo vive en logos/<id>.<ext>, fuera de /api/public/, asi que el
        // .htaccess manda cualquier request a index.php y un <img src> no lo puede
        // cargar. Tampoco sirve un endpoint aparte: <img> no manda X-API-KEY y el
        // token no va en la URL. Se devuelve embebido en esta respuesta, que el
        // front ya pide autenticado.
        'logo_data_uri'       => brLogoDataUri($tenant['logo_path'] ?? null),
        'available_templates' => BrandingResolver::availableTemplates($tenantId),
        // Formato de cotizacion del tenant (master.tenants.cotizacion_formato,
        // migracion master 011): con esto el front elige la pantalla de
        // cotizacion. Sale de la misma fila que TenantResolver::current(), de
        // donde el backend elige el formato al guardar, asi que los dos lados
        // ven el mismo valor. Solo lectura: se cambia por SQL y el PUT no lo
        // acepta. Sin la columna (011 sin correr) todo tenant es 'gratex'.
        'cotizacion_formato'  => (string) ($tenant['cotizacion_formato'] ?? 'gratex'),
        // Este backend guarda el ajuste `descuento` de la cotizacion de
        // Ferreteria (la fila "Descuento", FerreteriaFormato::totales) y lo
        // imprime en el PDF. El front solo ofrece la fila si lee esto en true:
        // un backend anterior rechaza el concepto desconocido con 422, asi que
        // no puede mostrarla. No depende del tenant: es una capacidad del
        // codigo, no un ajuste; el front solo la mira en el formato 'ferreteria'.
        'cotizacion_descuento' => true,
        // Este backend entiende `emitir: false` en el alta de gastos y compras (se guardan «Por emitir», sin enviarse a
        // la DGII) y POST /api/gastos/{id}/emitir (enviarlos despues). El front solo ofrece el interruptor «Emitir a la
        // DGII» y el boton «Enviar a la DGII» si lee esto en true: un backend anterior ignora `emitir` y enviaria a la
        // DGII un comprobante que la persona quiso dejar sin enviar. Capacidad del codigo, no del tenant.
        'gastos_envio_diferido' => true,
        // Este backend lee una factura de una foto o PDF (POST /api/gastos/leer-factura). El front solo ofrece «Leer factura»
        // en el formulario de compra si lee esto en true. Es capacidad del codigo Y de la empresa:
        // hay al menos un proveedor con llaves y modelo en el servidor (IA_PROVEEDORES; sin esa variable, solo Anthropic con
        // ANTHROPIC_API_KEYS), la empresa esta en el piloto (IA_LECTURA_EMPRESAS) y el tope del mes (IA_LECTURAS_MES_MAX) no es 0.
        // Ante cualquier duda es false. El front la lee al cargar: un cambio de llaves, de piloto o de tope se ve al recargar.
        'lectura_factura_foto' => brLecturaFacturaFoto($tenantId),
        // Lo mismo para el formulario «Registrar gasto» (POST /api/gastos/leer-factura con perfil «gasto»). Comparte con la compra las
        // puertas, las llaves, el piloto y el cupo del mes: es la MISMA regla (brLecturaFacturaFoto), con su propio nombre para que cada
        // formulario del front lea la suya y un dia puedan separarse sin tocar al otro.
        'lectura_factura_gasto' => brLecturaFacturaFoto($tenantId),
        // POS activo para la empresa (master.tenants.pos_enabled, migracion
        // master 012): con esto el front decide si muestra el boton POS (A1).
        // Solo lectura: se activa por SQL. Sin la columna, nadie tiene POS.
        'pos_enabled'         => (int) ($tenant['pos_enabled'] ?? 0) === 1,
        // Bloqueo de ventas sin existencia (master.tenants.inventario_estricto,
        // migracion master 013): con esto el front sabe si debe mostrar la
        // existencia y avisar en las facturas. Solo empresas tipo 'app' (una de
        // integracion no tiene catalogo ni stock). Solo lectura aqui: lo cambia un
        // admin con PUT /api/inventario/configuracion y el PUT de branding no lo
        // acepta. Sin la columna (013 sin correr), nadie lo tiene.
        'inventario_estricto' => ($tenant['tipo'] ?? 'app') === 'app'
            && (int) ($tenant['inventario_estricto'] ?? 0) === 1,
        // Cargos y abonos en la factura simple (migracion 045, FacturaSimpleAjustes): el grupo «Cargos y abonos» de la
        // cotizacion de Ferreteria, tambien en la factura. El front solo lo muestra si lee esto en true; el API los guarda
        // solo para estas empresas (y da 422 a las demas), asi que el orden de despliegue entre el API y la web no importa.
        // Sale de la misma fila de master que TenantResolver::current(), de donde el modelo decide si lee y escribe
        // factura_ajustes: solo empresas tipo 'app' con la hoja de cotizacion 'ferreteria'. Sin la columna (011 sin correr),
        // nadie lo tiene.
        'factura_simple_ajustes' => ($tenant['tipo'] ?? 'app') === 'app'
            && FacturaSimpleAjustes::habilitadoParaFormato($tenant['cotizacion_formato'] ?? null),
    ];
}

/**
 * ¿Esta empresa puede leer facturas por foto? Es la bandera `lectura_factura_foto`: las mismas puertas de la ruta
 * POST /api/gastos/leer-factura (LecturaFactura::disponibilidad: al menos un proveedor con llaves y modelo en el servidor,
 * empresa, tope del mes distinto de 0 y empresa dentro del piloto). Ante cualquier duda (un archivo que falta porque el servidor se sube a mano y
 * por partes, un entorno ilegible, un error) es false: un boton que no aparece cuesta menos que uno que da error.
 * Si IA_PROVEEDORES se escribio a mano y no deja ningun proveedor con llaves y modelo, el boton desaparece sin mas: la cadena lo
 * anota en el log (avisarSiApagada), que es el unico lugar donde se ve el porque; sin IA_PROVEEDORES no escribe nada.
 * La bandera `lectura_factura_gasto` (el formulario «Registrar gasto») es esta misma funcion: la ruta comparte con el perfil «gasto»
 * las puertas, las llaves, el piloto y el cupo del mes.
 */
function brLecturaFacturaFoto(int $tenantId): bool
{
    try {
        // Todo lo que necesita la cadena de proveedores (la ruta pide LecturaFacturaCadena y esta trae al resto): si falta uno
        // solo, la bandera es false en vez de un error fatal.
        $archivos = [
            __DIR__ . '/../Utils/Ia/LecturaFactura.php',
            __DIR__ . '/../Utils/Ia/LecturaFacturaCadena.php',
            __DIR__ . '/../Utils/Ia/AnthropicClient.php',
            __DIR__ . '/../Utils/Ia/IaLecturaUso.php',
            __DIR__ . '/../Utils/Ia/LecturaFacturaServicio.php',
            __DIR__ . '/../Utils/Ia/IaProveedor.php',
            __DIR__ . '/../Utils/Ia/IaProveedorAnthropic.php',
            __DIR__ . '/../Utils/Ia/IaClienteLlaves.php',
            __DIR__ . '/../Utils/Ia/IaProveedorCompatible.php',
            __DIR__ . '/../Utils/Ia/IaProveedorGemini.php',
            __DIR__ . '/../Utils/Ia/IaProveedores.php',
            __DIR__ . '/../Utils/Ia/LecturaGasto.php', // la cadena la carga para el perfil «gasto»: sin ella la ruta tambien fallaria
        ];
        foreach ($archivos as $archivo) {
            // is_file antes del require: uno fallido es fatal y el try no lo atrapa.
            if (!is_file($archivo)) {
                return false;
            }
        }
        require_once $archivos[0];
        require_once $archivos[1];
        $cadena = LecturaFacturaCadena::desdeEntorno();
        $hayProveedores = $cadena->hayProveedores();
        if (!$hayProveedores) {
            $cadena->avisarSiApagada();
        }
        $puerta = LecturaFactura::disponibilidad(LecturaFactura::configuracionDeEntorno(), $hayProveedores, $tenantId);
        return $puerta['activa'] === true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Valida template + accent_color del body. Devuelve solo los campos presentes
 * (PUT parcial) ya normalizados; corta con 422 si algo es invalido.
 * accent_color null/"" limpia el color.
 */
function brValidateBranding(array $body, int $tenantId): array
{
    $fields = [];
    if (array_key_exists('template', $body)) {
        $template = trim((string) $body['template']);
        // Sin listar las disponibles en el texto: son claves internas
        // (custom:tenant<id>) y el front ya las ofrece en su selector.
        if (!BrandingResolver::isValidTemplate($template)) {
            brRespond(false, 'Esa plantilla no está disponible. Elige una de la lista.', 422);
        }
        // Una plantilla custom solo puede usarla su propio tenant
        // (custom:tenant<id>); las predefinidas son de todos.
        if (strpos($template, BrandingResolver::CUSTOM_PREFIX) === 0
            && $template !== BrandingResolver::CUSTOM_PREFIX . 'tenant' . $tenantId) {
            brRespond(false, 'Esa plantilla personalizada no está disponible para tu empresa. Elige otra.', 422);
        }
        $fields['pdf_template'] = $template;
    }
    if (array_key_exists('accent_color', $body)) {
        $accent = $body['accent_color'];
        if ($accent === null || $accent === '') {
            $fields['pdf_accent_color'] = null;
        } else {
            $accent = trim((string) $accent);
            if (!BrandingResolver::isValidHex($accent)) {
                brRespond(false, 'El color no es válido. Elígelo en el selector o escribe un código como #1F6FEB.', 422);
            }
            $fields['pdf_accent_color'] = strtoupper($accent);
        }
    }
    return $fields;
}

/**
 * POST /api/branding/preview — PDF de muestra con la plantilla/color del body
 * (o los persistidos del tenant si no vienen), sin guardar nada. La factura es
 * canned y sin e_ncf, asi el generador estampa "PREVIEW - Sin validez fiscal".
 */
function brHandlePreview(int $tenantId): void
{
    $body = brBody();

    $template = null;
    if (array_key_exists('template', $body)) {
        $template = trim((string) $body['template']);
        if (!BrandingResolver::isValidTemplate($template)) {
            brRespond(false, 'Esa plantilla no está disponible. Elige una de la lista.', 422);
        }
        if (strpos($template, BrandingResolver::CUSTOM_PREFIX) === 0
            && $template !== BrandingResolver::CUSTOM_PREFIX . 'tenant' . $tenantId) {
            brRespond(false, 'Esa plantilla personalizada no está disponible para tu empresa. Elige otra.', 422);
        }
    }
    $accent = null;
    if (!empty($body['accent_color'])) {
        $hex = trim((string) $body['accent_color']);
        if (!BrandingResolver::isValidHex($hex)) {
            brRespond(false, 'El color no es válido. Elígelo en el selector o escribe un código como #1F6FEB.', 422);
        }
        $accent = BrandingResolver::hexToRgb(strtoupper($hex));
    }

    require_once __DIR__ . '/../Utils/FacturaPdfGenerator.php';

    // Factura de muestra: sin e_ncf/codigo_seguridad -> timbre PREVIEW.
    $factura = [
        'no_factura' => 'PREVIEW',
        'tipo_ecf'   => '31',
        'e_ncf'      => '',
        'date'       => date('Y-m-d'),
        'total'      => 2950.00,
        'items'      => [
            [
                'description'   => 'Producto de muestra',
                'quantity'      => 2,
                'amount'        => 1000.00,
                'subtotal'      => 2000.00,
                'itbis_amount'  => 360.00,
                'unidad_medida' => '43',
            ],
            [
                'description'   => 'Servicio de muestra',
                'quantity'      => 1,
                'amount'        => 500.00,
                'subtotal'      => 500.00,
                'itbis_amount'  => 90.00,
                'unidad_medida' => '43',
            ],
        ],
    ];

    $pdf = new FacturaPdfGenerator('P', 'mm', 'Letter');
    if (!empty($body['no_electronica'])) {
        $pdf->setNoElectronica(true);
    }
    // {"grid":true}: superpone una rejilla de calibracion (10 mm / cm) para
    // disenar plantillas a la medida replicando el formato de un cliente.
    // Ver docs/modules/branding-plantillas.md ("Replicar el formato existente").
    if (!empty($body['grid'])) {
        $pdf->setDebugGrid(true);
    }
    $pdf->setFactura($factura);
    $pdf->setClientData([
        'client_name'  => 'Cliente de Muestra',
        'company_name' => 'Empresa de Muestra SRL',
        'rnc'          => '101000001',
        'phone_number' => '809-000-0000',
        'email'        => 'cliente@ejemplo.com',
    ]);
    // template/accent del body; si no vienen, los persistidos del tenant.
    $pdf->setTemplate(FacturaTemplateFactory::create($template, $accent));
    $pdfContent = $pdf->generatePdf();

    $format = $_GET['format'] ?? $body['format'] ?? 'base64';
    if ($format === 'download') {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="Preview_branding.pdf"');
        header('Content-Length: ' . strlen($pdfContent));
        echo $pdfContent;
        exit;
    }

    brRespond(true, [
        'filename'  => 'Preview_branding.pdf',
        'content'   => base64_encode($pdfContent),
        'mime_type' => 'application/pdf',
        'template'  => $template ?? BrandingResolver::resolve()['template'],
    ]);
}

/**
 * Logo del tenant como data URI listo para <img src>, o null si no tiene.
 * Lee del disco: logo_path es relativo a la raiz del proyecto.
 */
function brLogoDataUri(?string $logoPath): ?string
{
    if ($logoPath === null || $logoPath === '') {
        return null;
    }
    $abs = dirname(__DIR__, 2) . '/' . ltrim($logoPath, '/');
    if (!is_file($abs)) {
        return null;
    }
    $info = @getimagesize($abs);
    $mime = $info['mime'] ?? null;
    if ($mime === null || !in_array($mime, ['image/png', 'image/jpeg'], true)) {
        return null;
    }
    $bytes = @file_get_contents($abs);
    if ($bytes === false) {
        return null;
    }
    return 'data:' . $mime . ';base64,' . base64_encode($bytes);
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        brRespond(true, brCurrent($tenantId));
        break;

    case 'PUT':
        if ($isLogo || $isPreview) {
            brRespond(false, 'Metodo no soportado en esta sub-ruta.', 405);
        }
        $fields = brValidateBranding(brBody(), $tenantId);
        if (!$fields) {
            brRespond(false, 'No hay cambios para guardar.', 422);
        }
        $oldBranding = brCurrent($tenantId);
        MasterDatabase::getInstance()->updateTenantBranding($tenantId, $fields);
        AuditLogger::log([
            'module' => 'branding', 'action' => 'UPDATE',
            'entity_type' => 'tenant_branding', 'entity_id' => $tenantId,
            'old_values' => $oldBranding, 'new_values' => $fields,
            'description' => 'Branding de la representacion impresa actualizado.',
        ]);
        // Responder con lo recien escrito (TenantResolver::$current queda
        // obsoleto dentro de este request; no re-resolver).
        brRespond(true, brCurrent($tenantId));
        break;

    case 'POST':
        if ($isPreview) {
            brHandlePreview($tenantId);
            break;
        }
        if (!$isLogo) {
            brRespond(false, 'Sub-ruta no encontrada. Use /api/branding/logo o /api/branding/preview.', 404);
        }
        // POST (no PUT): PHP solo llena $_FILES en POST multipart.
        $result = LogoStorage::store($tenantId, $_FILES['logo'] ?? []);
        if (!$result['ok']) {
            brRespond(false, $result['error'], $result['code'] ?? 422);
        }
        MasterDatabase::getInstance()->updateTenantBranding($tenantId, ['logo_path' => $result['logo_path']]);
        AuditLogger::log([
            'module' => 'branding', 'action' => 'LOGO_UPLOAD',
            'entity_type' => 'tenant_branding', 'entity_id' => $tenantId,
            'new_values' => ['logo_path' => $result['logo_path']],
            'description' => 'Logo de branding actualizado.',
        ]);
        brRespond(true, ['logo_path' => $result['logo_path']]);
        break;

    case 'DELETE':
        if (!$isLogo) {
            brRespond(false, 'DELETE solo aplica a /api/branding/logo.', 405);
        }
        LogoStorage::removeFiles($tenantId);
        MasterDatabase::getInstance()->updateTenantBranding($tenantId, ['logo_path' => null]);
        AuditLogger::log([
            'module' => 'branding', 'action' => 'LOGO_DELETE',
            'entity_type' => 'tenant_branding', 'entity_id' => $tenantId,
            'description' => 'Logo de branding eliminado (vuelve al global).',
        ]);
        brRespond(true, ['logo_path' => null, 'message' => 'Logo eliminado; se usara el logo global.']);
        break;

    default:
        brRespond(false, 'Metodo no soportado', 405);
}
