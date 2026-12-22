<?php
/**
 * config/permissions.php — Catalogo de modulos + mapa ruta->modulo (RBAC).
 *
 * Modelo: el permiso es ACCESO A MODULO (ver/usar el modulo), no acciones
 * read/write separadas. Un rol = lista de modulos que puede acceder. Lo que si
 * puede separar por metodo es el mapa `routes` (ej. 'emisor': GET abierto a
 * cualquier usuario, escritura con el modulo).
 *
 * Lo ESTATICO (en codigo, igual para todos los tenants):
 *   - catalog : modulos validos (para validar al asignar permisos a un rol).
 *   - routes  : que modulo cubre cada ruta (segmento de /api/<seg>) y metodo.
 *   - defaults: definicion de los 2 roles de sistema (admin/user) que siembra
 *               la migracion 003 y tools/create_tenant.php.
 *
 * Lo PER-TENANT (en la DB master: roles + role_permissions): que modulos tiene
 * cada rol de cada tenant. users.role guarda el NOMBRE del rol.
 *
 * Permiso = nombre de modulo ('facturas', 'gastos', ...) o comodin '*' (todos).
 *
 * Valores del mapa `routes` (por segmento, o por metodo dentro del segmento):
 *   '<modulo>'     -> ruta de usuario-app: exige token valido + acceso a ese modulo
 *   'authenticated'-> ruta de usuario-app sin modulo: exige token valido de un
 *                     usuario (no principal maquina), cualquier rol. No esta en
 *                     el catalogo: no se asigna a roles, solo se usa aqui.
 *   'public'       -> sin auth (login, docs)
 *   'dgii'         -> principal DGII entrante (firma/Bearer); el controller valida
 *   'integration'  -> principal integracion (X-API-SECRET); el controller valida
 */

// Modulos que un usuario operativo ve por defecto (sin administracion).
$USER_MODULES = [
    'facturas',
    'facturas-simples',
    'gastos',
    'clients',
    // Cobros (docs/modules/cobros.md): cuentas por cobrar por cliente, pagos y
    // recordatorios. Operativo, como facturas: lo usa quien registra los pagos.
    'cobros',
    // Cuentas por cobrar (facturas a credito) y por pagar (compras y e-CF recibidos), docs/modules/cuentas.md.
    'cuentas-cobrar',
    'cuentas-pagar',
    'products',
    'proveedores',
    'cotizaciones',
    'aprobaciones',
    'reportes',
    'ncf',
    'unidades',
    'categories',
    'warehouses',
];

// Modulos solo-admin (configuracion / administracion). De 'emisor' y 'branding'
// solo la escritura: su GET esta abierto a todo usuario (ver 'routes').
$ADMIN_MODULES = [
    'emisor',
    'branding',
    'landing',
    'users',
    'roles',
    'audit',
    // POS (docs/specs/pos.md): cajas, empleados con PIN y equipos de caja, y el
    // boton POS de app.*. Los empleados del POS NO son usuarios: entran con
    // PIN en un equipo habilitado (ruta 'pos', principal 'pos-caja').
    'pos',
];

return [
    // Catalogo de modulos validos.
    'catalog' => array_merge($USER_MODULES, $ADMIN_MODULES),

    // Mapa ruta -> modulo requerido. Toda ruta de la app DEBE estar aqui:
    // una ruta ausente es deny (fail-closed) en modo enforce.
    'routes' => [
        'auth'                     => 'public',
        'landing'                  => ['GET' => 'public', '*' => 'landing'],

        'clients'                  => 'clients',
        // Cobros por cliente (configuracion mensual, cobros, pagos, recordatorios).
        // Modulo propio: sin esta entrada la ruta quedaria sin RBAC y el gate no
        // resolveria el tenant antes del controller.
        'cobros'                   => 'cobros',
        // Cuentas por cobrar y por pagar: un modulo cada una (docs/modules/cuentas.md).
        'cuentas-cobrar'           => 'cuentas-cobrar',
        'cuentas-pagar'            => 'cuentas-pagar',
        // Cobros de la plataforma a sus tenants (base master): token de un usuario-app y nada mas aqui;
        // cobroController exige ademas master.users.acceso_global = 1 (soporte), siempre, aunque el gate
        // este en modo sombra. No es un modulo del catalogo: no se asigna a ningun rol.
        'cobros-tenants'           => 'authenticated',
        // El banner de la mensualidad de la empresa (GET /api/aviso-pago): lo pide la app de cualquier usuario, sea cual sea su rol,
        // y el controlador solo lee la empresa de la sesion. OBLIGATORIA: con PERMISSIONS_ENFORCE una ruta sin entrada se niega. No esta
        // en config/editions.php: una empresa Express no lo recibe.
        'aviso-pago'               => 'authenticated',
        'products'                 => 'products',
        'proveedores'              => 'proveedores',
        'unidades-medida'          => 'unidades',
        'tipos-bienes-servicios'   => 'unidades',
        // Catálogo DGII de ubicaciones (solo lectura): comparte el token de
        // catálogos 'unidades' para no requerir un módulo/seed RBAC nuevo.
        'provincias-municipios'    => 'unidades',
        // Consulta de RNC/cedula (servicio externo) al dar de alta clientes y
        // proveedores: es de solo lectura como los catalogos, asi que comparte el
        // token 'unidades' y no hace falta un modulo/seed RBAC nuevo.
        'rnc'                      => 'unidades',
        'categories'               => 'categories',
        'warehouses'               => 'warehouses',
        // Ajustes y libro de movimientos: mueven el stock de products, asi que
        // comparten su modulo y no hacen falta un modulo/seed RBAC nuevos (mismo
        // criterio que 'provincias-municipios'). Sin esta entrada la ruta queda
        // sin mapeo, el gate no resuelve el tenant y el modelo del controller
        // conecta al fallback del .env en vez de a la DB del tenant.
        'inventario'               => 'products',
        'cotizaciones'             => 'cotizaciones',
        // Conduces de mercancia (Ferreteria): salen de una cotizacion (o se
        // crean sin ella) y viven bajo su permiso, sin modulo/seed RBAC nuevos (spec conduces 4.1). Sin
        // esta entrada la ruta quedaria sin RBAC: PermissionGate solo anotaria
        // "ruta sin mapeo RBAC" en el error_log y cualquier rol con un token
        // valido podria usar los conduces, tuviera o no el modulo cotizaciones.
        'conduces'                 => 'cotizaciones',
        'facturas'                 => 'facturas',
        'facturas-simples'         => 'facturas-simples',
        'gastos'                   => 'gastos',
        'ncf'                      => 'ncf',
        'facturacion-electronica'  => 'facturas',
        'aprobaciones-comerciales' => 'aprobaciones',
        'reportes'                 => 'reportes',
        // GET abierto a cualquier usuario-app: navbar, facturas y cotizaciones
        // muestran nombre, RNC, direccion y logo del emisor a TODO rol. Con el
        // modulo como requisito, un cajero recibia 403 (la hoja salia "Tu
        // empresa" sin logo y cada carga dejaba un 403 en la bitacora). Ninguno
        // de los dos GET trae certificado ni secretos: esos viven en
        // master.tenants y estos controllers no los leen. La escritura
        // (PUT/POST/DELETE: logo, plantilla, color, preview) sigue solo-admin.
        'emisor'                   => ['GET' => 'authenticated', '*' => 'emisor'],
        'branding'                 => ['GET' => 'authenticated', '*' => 'branding'],
        'users'                    => 'users',
        'roles'                    => 'roles',
        'audit-logs'               => 'audit',

        // Handshake de autenticacion de DGII: SIEMPRE principal externo, en
        // cualquier metodo. La semilla se pide con GET, asi que sin esta entrada
        // caia en el 'aprobaciones' de abajo y DGII recibia 401 ("fallo en la
        // comunicacion con su servicio de autenticacion"). El controller valida
        // la firma del certificado y la vigencia de la semilla por su cuenta.
        'ecf/autenticacion'        => 'dgii',
        // Mixta: GET = listado de recibidos/aprobaciones para la app; POST = e-CF
        // entrante de DGII (firma/Bearer, lo valida el controller).
        'ecf'                      => ['GET' => 'aprobaciones', '*' => 'dgii'],
        // Solo principal integracion (X-API-SECRET); el controller filtra por tenant.
        'integracion'              => 'integration',

        // POS. 'pos' lo llama el equipo de caja con su token (X-POS-EQUIPO), no un
        // usuario: el gate resuelve el tenant del equipo y el controller valida
        // equipo y sesion del empleado (PosAuth). 'pos-admin' es de usuario-app
        // con el modulo 'pos' (el controller lo exige aunque el gate este en sombra).
        'pos'                      => 'pos-caja',
        'pos-admin'                => 'pos',
    ],

    // Roles de sistema sembrados por tenant (migracion 003 + create_tenant.php).
    'defaults' => [
        'admin' => ['*'],
        'user'  => $USER_MODULES,
    ],
];
