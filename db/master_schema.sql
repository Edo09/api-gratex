-- ============================================================================
-- gratex_master — Master DB para arquitectura multi-emisor (DB-per-tenant)
-- ============================================================================
-- Enruta cada peticion al DB del tenant correcto y centraliza auth (users +
-- api_tokens) para resolver el tenant sin problema huevo-gallina en el login.
--
-- Ver: docs/architecture.md
--
-- Ejecutar UNA vez para crear la master DB. La migracion de datos de Gratex
-- (tenant #1) esta al final, comentada (ajustar nombres de DB segun entorno).
-- ============================================================================

CREATE DATABASE IF NOT EXISTS gratex_master
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE gratex_master;

-- ----------------------------------------------------------------------------
-- tenants — registro de clientes + credenciales cifradas + api_key integracion
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tenants (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  nombre              VARCHAR(100)   NOT NULL,
  rnc                 VARCHAR(11)    NOT NULL UNIQUE,
  api_key             VARCHAR(64)    NOT NULL UNIQUE
                        COMMENT 'API key de integracion (identificador publico, modo JSON->XML)',
  api_secret_hash     VARCHAR(64)    NOT NULL
                        COMMENT 'sha256 hex del api_secret (el secret en claro nunca se guarda)',
  tipo                VARCHAR(12)    NOT NULL DEFAULT 'app'
                        COMMENT 'app = DB-per-tenant propia | integracion = sin DB, solo backup de e-CF',
  grupo_id            INT            NULL
                        COMMENT 'Grupo de empresas de un mismo cliente: la credencial de cualquier tenant del grupo puede actuar por sus hermanos (el RNC del payload elige). NULL = aislado. Ver migracion 008.',
  -- Campos db_* solo aplican a tenants tipo "app". En "integracion" son NULL.
  db_host             VARCHAR(100)   NULL DEFAULT 'localhost',
  db_port             VARCHAR(10)    NULL DEFAULT '3306',
  db_name             VARCHAR(64)    NULL UNIQUE,
  db_user             VARCHAR(64)    NULL,
  db_pass_encrypted   VARBINARY(512) NULL
                        COMMENT 'AES-256-GCM: iv(12) || tag(16) || ciphertext (solo tipo app)',
  cert_path           VARCHAR(255)   NULL
                        COMMENT 'Ruta relativa al project root del .p12 (requerido en integracion para firmar)',
  cert_pass_encrypted VARBINARY(512) NULL
                        COMMENT 'AES-256-GCM igual que db_pass_encrypted',
  webhook_url         VARCHAR(255)   NULL
                        COMMENT 'Integracion: URL del cliente para push de documentos entrantes',
  webhook_secret_encrypted VARBINARY(512) NULL
                        COMMENT 'AES-256-GCM; secret para firmar (HMAC) el payload del webhook',
  logo_path           VARCHAR(255)   NULL
                        COMMENT 'Ruta relativa al project root del logo (Representacion Impresa), ej. logos/5.png',
  pdf_template        VARCHAR(40)    NOT NULL DEFAULT 'clasico'
                        COMMENT 'Plantilla Representacion Impresa: clasico | moderno | compacto | custom:<nombre>',
  pdf_accent_color    CHAR(7)        NULL
                        COMMENT 'Color de acento hex #RRGGBB (NULL = colores por defecto de la plantilla)',
  cotizacion_formato  VARCHAR(40)    NOT NULL DEFAULT 'estandar'
                        COMMENT 'Formato de cotizacion: gratex | ferreteria | estandar (src/Utils/Cotizacion/). Se cambia solo por SQL. Ver master_migrations/011 y 025',
  pos_enabled         TINYINT(1)     NOT NULL DEFAULT 0
                        COMMENT '1 = el tenant tiene el POS (pos.fiscalpoint.com.do). Se activa solo por SQL. Ver master_migrations/012',
  inventario_estricto TINYINT(1)     NOT NULL DEFAULT 0
                        COMMENT '1 = la empresa bloquea facturas (e-CF y simples) que piden mas de la existencia del sistema. 0 = vende sin existencia como siempre. Lo cambia un admin en Configuracion. Ver master_migrations/013',
  edicion             ENUM('completa','express','ambas') NOT NULL DEFAULT 'completa'
                        COMMENT 'Edicion del plan. completa = el sistema entero, como siempre. express = la empresa solo usa Express: todas sus peticiones tienen los limites de Express (modulos_habilitados puede quitar alguno y tipos_ecf_habilitados dice los tipos de e-CF). ambas = la app completa Y Express: solo las peticiones que se anuncian como Express (cabecera X-Fiscalpoint-Edicion) tienen esos limites. Un valor distinto se trata como completa. Se cambia con tools/tenant_edicion.php, que revisa antes de cambiar. Ver master_migrations/015 y 017',
  modulos_habilitados TEXT           NULL
                        COMMENT 'Solo express: modulos permitidos, separados por coma (facturacion, clientes, productos, usuarios, configuracion). Solo puede quitar modulos del plan, nunca agregar. NULL o vacio = los cinco. Ver master_migrations/015',
  tipos_ecf_habilitados VARCHAR(64)  NULL
                        COMMENT 'Solo express: tipos de e-CF que la empresa puede vender, separados por coma. Validos 31, 32, 45 y 33 (el 33 solo si se lista), ejemplo 45 o 31,32,45. El 34 (nota de credito) se deriva de la venta. NULL o vacio = no puede emitir. Ver master_migrations/015',
  cert_vence          DATE           NULL
                        COMMENT 'Fecha en que vence el certificado digital de la empresa. Es solo informativa: GET /api/emisor devuelve con ella el estado del certificado y la opcion refrescar-cert de tools/tenant_edicion.php la actualiza al renovarlo. Una fecha vieja no bloquea nada. NULL = no se sabe. Ver master_migrations/015',
  ambiente            VARCHAR(20)    NOT NULL DEFAULT 'ecf',
  activo              TINYINT(1)     NOT NULL DEFAULT 1,
  created_at          DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tenants_grupo (grupo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- users — auth centralizada. email y username UNIQUE global (el login resuelve
-- el tenant por cualquiera de los dos, sin pedir codigo de empresa / tenant_id).
-- Consecuencia: un username solo puede existir en UN tenant en todo el sistema.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  tenant_id  INT          NOT NULL,
  name       VARCHAR(70)  NOT NULL,
  last_name  VARCHAR(70)  NOT NULL,
  email      VARCHAR(255) NOT NULL,
  username   VARCHAR(50)  NOT NULL,
  password   VARCHAR(255) NOT NULL,
  role       VARCHAR(20)  DEFAULT 'user',
  acceso_global TINYINT(1) NOT NULL DEFAULT 0
               COMMENT 'Soporte: 1 = el usuario puede pasar su sesion a cualquier empresa tipo app, activa y que no sea solo Express (GET /api/auth/empresas, POST /api/auth/empresa). 0 = solo la suya. Se cambia solo por SQL. Ver master_migrations/019',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_username (username),
  KEY idx_users_tenant (tenant_id),
  CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- api_tokens — tokens de sesion (modo App). tenant_id permite token -> tenant
-- sin huevo-gallina. Conserva FK a users (ON DELETE CASCADE).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS api_tokens (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT         NOT NULL,
  tenant_id  INT         NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  created_at DATETIME    NOT NULL,
  last_used  DATETIME    DEFAULT NULL,
  is_active  TINYINT(1)  DEFAULT 1,
  UNIQUE KEY uq_token_hash (token_hash),
  KEY idx_tokens_user (user_id),
  KEY idx_tokens_tenant (tenant_id),
  CONSTRAINT fk_tokens_user   FOREIGN KEY (user_id)   REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_tokens_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- user_tenants — las empresas EXTRA a las que un usuario de un cliente (que maneja mas
-- de una empresa) pasa su sesion con el selector de empresa (GET /api/auth/empresas y
-- POST /api/auth/empresa), con su mismo rol y sin los poderes de soporte. La empresa de
-- siempre del usuario sigue siendo users.tenant_id: una fila con ella se ignora. Solo se
-- da y se quita por SQL en el master. Ver master_migrations/028 y docs/modules/acceso-global.md.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_tenants (
  user_id    INT      NOT NULL,
  tenant_id  INT      NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, tenant_id),
  KEY idx_user_tenants_tenant (tenant_id),
  CONSTRAINT user_tenants_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT user_tenants_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- landing_carousel / landing_services — contenido de marketing global (no per-cliente)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS landing_carousel (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  title      VARCHAR(255) NOT NULL,
  subtitle   VARCHAR(255) DEFAULT NULL,
  image_path VARCHAR(500) NOT NULL,
  created_at DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS landing_services (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  title      VARCHAR(255) NOT NULL,
  description TEXT        DEFAULT NULL,
  image_path VARCHAR(500) NOT NULL,
  created_at DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- auth_seeds / auth_tokens_emitidos — estado de auth DGII entrante (GLOBAL).
-- El emisor que nos factura se autentica ANTES de que sepamos el tenant
-- receptor (este se resuelve luego por RNCComprador del e-CF), por eso este
-- store es compartido y vive en master. Los e-CF recibidos en si
-- (ecf_recibidos, aprobaciones_comerciales) siguen en cada tenant DB.
-- DDL identico a db/migrations/002_add_ecf_reception.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS auth_seeds (
  id             INT(11)      NOT NULL AUTO_INCREMENT,
  seed_value     VARCHAR(64)  NOT NULL,
  xml_emitido    TEXT         NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expira_at      DATETIME     NOT NULL,
  consumida_at   DATETIME     NULL,
  rnc_consumidor VARCHAR(11)  NULL,
  token_emitido  VARCHAR(2048) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_seed_value (seed_value),
  INDEX idx_expira_at (expira_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_tokens_emitidos (
  id             INT(11)       NOT NULL AUTO_INCREMENT,
  token          VARCHAR(2048) NOT NULL,
  rnc_consumidor VARCHAR(11)   NOT NULL,
  expedido_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expira_at      DATETIME      NOT NULL,
  revocado_at    DATETIME      NULL,
  PRIMARY KEY (id),
  INDEX idx_token_prefix (token(64)),
  INDEX idx_rnc_consumidor (rnc_consumidor),
  INDEX idx_expira_at (expira_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- ecf_integracion_backup — respaldo de e-CF generados via integracion (JSON->XML).
-- Los tenants tipo "integracion" no tienen DB propia; aqui solo guardamos el
-- e-CF firmado para respaldo. El cliente maneja sus facturas en su sistema.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ecf_integracion_backup (
  id            BIGINT       NOT NULL AUTO_INCREMENT,
  tenant_id     INT          NOT NULL,
  rnc_emisor    VARCHAR(11)  NOT NULL,
  tipo_ecf      VARCHAR(3)   NULL,
  e_ncf         VARCHAR(19)  NULL,
  rnc_comprador VARCHAR(11)  NULL,
  monto_total   DECIMAL(18,2) NULL,
  track_id      VARCHAR(64)  NULL,
  -- Veredicto de la DGII (master_migrations/014): al emitir y en cada GET /integracion/estado.
  ambiente             VARCHAR(20)  NULL,
  codigo_seguridad     VARCHAR(10)  NULL,
  estado_dgii          VARCHAR(40)  NULL,
  dgii_mensajes        TEXT         NULL COMMENT 'JSON: mensajes de la DGII (motivo del rechazo)',
  dgii_respuesta       MEDIUMTEXT   NULL COMMENT 'JSON: ultima respuesta de la DGII tal cual',
  estado_consultado_at DATETIME     NULL,
  xml_firmado   MEDIUMTEXT   NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_bk_tenant (tenant_id),
  KEY idx_bk_encf (rnc_emisor, e_ncf),
  KEY idx_bk_estado (tenant_id, estado_dgii),
  CONSTRAINT fk_bk_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- integracion_request_log — cada peticion a /api/integracion/* y lo que se le
-- contesto (master_migrations/018, src/IntegracionRequestLog.php). Para ver
-- rapido por que le fallo algo a un cliente de integracion. Sin FK a tenants a
-- proposito: una bitacora nunca debe fallar por integridad. Se purga sola
-- (INTEGRACION_LOG_DIAS, 90 dias por defecto).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS integracion_request_log (
  id               BIGINT        NOT NULL AUTO_INCREMENT,
  tenant_id        INT           NULL COMMENT 'Empresa por la que se actuo (tras elegir hermana por RNC). NULL = credencial invalida',
  rnc              VARCHAR(11)   NULL,
  api_key_prefijo  VARCHAR(8)    NULL COMMENT 'Primeros 8 caracteres del X-API-KEY; el X-API-SECRET nunca se guarda',
  metodo           VARCHAR(10)   NOT NULL,
  ruta             VARCHAR(255)  NOT NULL COMMENT 'Path, p. ej. /api/integracion/estado',
  query_string     VARCHAR(1000) NULL,
  e_ncf            VARCHAR(19)   NULL,
  ip               VARCHAR(45)   NULL,
  user_agent       VARCHAR(255)  NULL,
  request_headers  TEXT          NULL COMMENT 'JSON: cabeceras utiles, sin credenciales',
  request_body     MEDIUMTEXT    NULL,
  request_bytes    INT UNSIGNED  NULL COMMENT 'Bytes originales; si es mayor que lo guardado, se recorto',
  http_status      SMALLINT      NULL,
  response_body    MEDIUMTEXT    NULL COMMENT 'Lo que se devolvio; el XML firmado va como marcador (esta en ecf_integracion_backup)',
  response_bytes   INT UNSIGNED  NULL COMMENT 'Bytes originales de la respuesta',
  error_interno    TEXT          NULL COMMENT 'Detalle del fallo que NO se le devolvio al cliente',
  duracion_ms      INT UNSIGNED  NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_irl_tenant_fecha (tenant_id, created_at),
  KEY idx_irl_encf (e_ncf),
  KEY idx_irl_status_fecha (http_status, created_at),
  KEY idx_irl_fecha (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Tablas ESPEJO para tenants "integracion" (sin DB propia). Misma estructura
-- que en cada tenant "app" (db/migrations/002), + tenant_id para aislar.
-- Los tenants "app" siguen usando estas tablas dentro de SU propia DB.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ecf_recibidos (
  id                  INT(11)      NOT NULL AUTO_INCREMENT,
  tenant_id           INT          NOT NULL,
  track_id            VARCHAR(60)  NOT NULL,
  tipo_ecf            VARCHAR(2)   NULL,
  e_ncf               VARCHAR(13)  NULL,
  rnc_emisor          VARCHAR(11)  NOT NULL,
  razon_social_emisor VARCHAR(150) NULL,
  rnc_comprador       VARCHAR(11)  NULL,
  monto_total         DECIMAL(18,2) NULL,
  fecha_emision       DATE         NULL,
  fecha_recepcion     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  estado              VARCHAR(30)  NOT NULL DEFAULT 'RECIBIDO',
  codigo_resultado    INT(11)      NULL,
  mensaje_resultado   VARCHAR(500) NULL,
  xml_firmado         MEDIUMTEXT   NULL,
  validacion_firma    VARCHAR(20)  NULL,
  ambiente            VARCHAR(20)  NULL,
  origen_ip           VARCHAR(45)  NULL
                        COMMENT 'IP del POST (X-Forwarded-For o REMOTE_ADDR)',
  origen_user_agent   VARCHAR(255) NULL
                        COMMENT 'User-Agent del software del emisor',
  origen_auth         VARCHAR(10)  NULL
                        COMMENT 'bearer = handshake completo | firma = receptor abierto',
  origen_rnc_bearer   VARCHAR(20)  NULL
                        COMMENT 'RNC del Bearer token (si autentico)',
  firma_rnc           VARCHAR(20)  NULL
                        COMMENT 'RNC/cedula del certificado firmante (X509 de la Signature)',
  firma_subject       VARCHAR(255) NULL
                        COMMENT 'CN del certificado firmante',
  aprobacion_comercial             VARCHAR(20)  NULL,
  aprobacion_comercial_detalle     VARCHAR(500) NULL,
  aprobacion_comercial_codigo_dgii VARCHAR(5)   NULL,
  aprobacion_comercial_estado_dgii VARCHAR(120) NULL,
  aprobacion_comercial_mensaje_dgii VARCHAR(500) NULL,
  aprobacion_comercial_procesada   TINYINT(1)   NULL,
  aprobacion_comercial_fecha       DATETIME     NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_track_id (track_id),
  UNIQUE KEY uk_tenant_encf_emisor (tenant_id, rnc_emisor, e_ncf),
  KEY idx_rec_tenant (tenant_id),
  KEY idx_rec_estado (estado),
  CONSTRAINT fk_rec_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aprobaciones_comerciales (
  id               INT(11)      NOT NULL AUTO_INCREMENT,
  tenant_id        INT          NOT NULL,
  factura_id       INT(11)      NULL,
  e_ncf            VARCHAR(13)  NOT NULL,
  rnc_emisor       VARCHAR(11)  NOT NULL,
  rnc_comprador    VARCHAR(11)  NOT NULL,
  estado_comercial VARCHAR(30)  NOT NULL,
  detalle_motivo   VARCHAR(500) NULL,
  xml_firmado      MEDIUMTEXT   NULL,
  validacion_firma VARCHAR(20)  NULL,
  ambiente         VARCHAR(20)  NULL,
  fecha_recepcion  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_apc_tenant (tenant_id),
  KEY idx_apc_e_ncf (e_ncf),
  CONSTRAINT fk_apc_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Catalogo DGII de unidades de medida (compartido por todos los tenants).
-- CLAVE: el `id` ES el codigo numerico DGII que va en <UnidadMedida> del e-CF
-- (id 43 = Unidad, 21 = KG, 24 = Litro...). `codigo` (UND/KG/CM) y `descripcion`
-- son solo para mostrar. Ver samples/e-CF 31 v.1.0.xsd (UnidadMedidaType).
-- Lo consume GET /api/unidades-medida y los selectores de unidad al crear e-CF.
-- (Seed de las 62 filas DGII ya cargado en produccion.)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS unidades_medida (
  id          INT(11)      NOT NULL,
  codigo      VARCHAR(20)  NOT NULL COMMENT 'Sigla DGII (UND, KG, CM...) - solo display',
  descripcion VARCHAR(100) NOT NULL,
  permite_decimales TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = la cantidad puede llevar decimales (metro, kg, litro, hora...); 0 = solo enteros (unidad, pieza, caja...). Ver master_migrations/010',
  activo      TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_codigo (codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Catalogo DGII de provincias/municipios/distritos (compartido por todos los
-- tenants). CLAVE: el `codigo` de 6 digitos (PPMMDD) ES lo que va en
-- <Municipio>/<Provincia> del e-CF (ProvinciaMunicipioType). `descripcion`/`tipo`
-- son para mostrar/agrupar. Ver samples/e-CF 31 v.1.0.xsd.
-- Lo consume GET /api/provincias-municipios y la resolucion nombre->codigo en la
-- emision (provinciaMunicipioModel::resolve). Seed: tools/migration_provincia_municipio.sql
-- (582 filas).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS dgii_provincia_municipio (
  codigo           CHAR(6)      NOT NULL,
  provincia_codigo CHAR(2)      NOT NULL,
  descripcion      VARCHAR(120) NOT NULL,
  tipo             ENUM('PROVINCIA','MUNICIPIO','DISTRITO') NOT NULL,
  PRIMARY KEY (codigo),
  KEY idx_provincia (provincia_codigo),
  KEY idx_tipo (tipo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- roles / role_permissions — RBAC per-tenant (ver db/master_migrations/003).
-- users.role guarda el NOMBRE del rol; se resuelve a permisos por (tenant_id,
-- name). El catalogo de permisos validos y el mapa ruta->permiso viven en
-- config/permissions.php. create_tenant.php siembra admin/user en cada alta.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS roles (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  tenant_id   INT          NOT NULL,
  name        VARCHAR(40)  NOT NULL,
  description VARCHAR(150) NULL,
  is_system   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'admin/user de sistema: no borrables',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_role_tenant_name (tenant_id, name),
  KEY idx_roles_tenant (tenant_id),
  CONSTRAINT fk_roles_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  role_id    INT         NOT NULL,
  permission VARCHAR(60) NOT NULL COMMENT "modulo ('facturas','gastos',...) o '*' (todos)",
  UNIQUE KEY uq_role_perm (role_id, permission),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- audit_logs — bitacora de auditoria centralizada (ver db/master_migrations/006).
-- Registro de "quien hizo que, cuando" (mutaciones, ciclo e-CF, auth). Aislada
-- por tenant_id. old_values/new_values son JSON redactado (sin passwords/secrets/
-- tokens). Escritura via src/AuditLogger.php (tolerante a fallos).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_logs (
  id                 BIGINT       NOT NULL AUTO_INCREMENT,
  tenant_id          INT          NULL,
  user_id            INT          NULL,
  username           VARCHAR(100) NULL,
  email              VARCHAR(150) NULL,
  module             VARCHAR(40)  NOT NULL,
  entity_type        VARCHAR(60)  NULL,
  entity_id          VARCHAR(64)  NULL,
  action             VARCHAR(40)  NOT NULL,
  http_method        VARCHAR(10)  NULL,
  endpoint           VARCHAR(255) NULL,
  ip_address         VARCHAR(45)  NULL,
  user_agent         VARCHAR(255) NULL,
  browser            VARCHAR(60)  NULL,
  os                 VARCHAR(60)  NULL,
  device_type        VARCHAR(20)  NULL,
  session_token_hash VARCHAR(64)  NULL,
  old_values         MEDIUMTEXT   NULL,
  new_values         MEDIUMTEXT   NULL,
  description        VARCHAR(255) NULL,
  success            TINYINT(1)   NOT NULL DEFAULT 1,
  error_message      VARCHAR(500) NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_tenant_created (tenant_id, created_at),
  KEY idx_audit_tenant_module  (tenant_id, module),
  KEY idx_audit_tenant_user    (tenant_id, user_id),
  KEY idx_audit_entity         (entity_type, entity_id),
  KEY idx_audit_action         (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- POS (master_migrations/012, docs/specs/pos.md §9.2). En el master porque se
-- resuelven ANTES de saber a que DB de tenant ir: el canje del codigo de
-- traspaso es publico y el token de equipo dice su tenant y su caja.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pos_handoff_codes (
  id          INT          NOT NULL AUTO_INCREMENT,
  code_hash   CHAR(64)     NOT NULL COMMENT 'sha256 del codigo; el codigo en claro nunca se guarda',
  user_id     INT          NOT NULL COMMENT 'Admin que pulso el boton POS',
  tenant_id   INT          NOT NULL,
  expira_at   DATETIME     NOT NULL COMMENT '60 s despues de creado',
  usado_at    DATETIME     NULL     COMMENT 'Un solo uso: lleno = ya se canjeo',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_handoff_code (code_hash),
  KEY idx_pos_handoff_expira (expira_at),
  CONSTRAINT fk_pos_handoff_user   FOREIGN KEY (user_id)   REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_pos_handoff_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_equipos (
  id                 INT          NOT NULL AUTO_INCREMENT,
  tenant_id          INT          NOT NULL,
  caja_id            INT          NOT NULL COMMENT 'pos_cajas.id en la DB del tenant (sin FK entre bases)',
  token_hash         CHAR(64)     NOT NULL COMMENT 'sha256 del token de equipo',
  nombre             VARCHAR(80)  NULL     COMMENT 'Etiqueta: navegador y sistema del equipo al habilitarlo',
  habilitado_por     INT          NULL     COMMENT 'users.id del admin que lo habilito',
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used          DATETIME     NULL,
  revocado_at        DATETIME     NULL     COMMENT 'Lleno = el token ya no abre nada',
  intentos_fallidos  INT          NOT NULL DEFAULT 0 COMMENT 'PIN fallidos seguidos en este equipo',
  bloqueado_hasta    DATETIME     NULL     COMMENT '5 fallos seguidos -> sin aceptar PIN hasta esta hora',
  bloqueos_seguidos  INT          NOT NULL DEFAULT 0 COMMENT 'Bloqueos sin un PIN valido en medio: cada uno dura el doble (5, 10, 20... min, tope 1 dia)',
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_equipo_token (token_hash),
  KEY idx_pos_equipo_tenant_caja (tenant_id, caja_id),
  CONSTRAINT fk_pos_equipo_tenant FOREIGN KEY (tenant_id)      REFERENCES tenants (id),
  CONSTRAINT fk_pos_equipo_user   FOREIGN KEY (habilitado_por) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Cobros de la PLATAFORMA a sus tenants (master_migrations/021, docs/modules/cobros.md):
-- las MISMAS cuatro tablas del modulo Cobros de cada empresa (migracion de tenant 038), pero
-- aqui el cliente es un tenant (FK a tenants) y no una fila de clients. Nada de esto vive en la
-- base de una empresa: ningun tenant ve lo que la plataforma le cobra a otro.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS cobro_config (
  client_id        INT(11)          NOT NULL COMMENT 'tenants.id: el cliente es un tenant',
  monto_mensual    DECIMAL(12,2)    NOT NULL COMMENT 'Monto del cobro de cada mes (DOP)',
  dia_vencimiento  TINYINT UNSIGNED NOT NULL COMMENT 'Dia del mes en que vence (1-31); en un mes mas corto, el ultimo dia',
  descripcion      VARCHAR(150)     NULL COMMENT 'Concepto de cada cobro mensual',
  activo           TINYINT(1)       NOT NULL DEFAULT 1 COMMENT '1 = al pagarse un cobro se genera el del mes siguiente',
  user_id          INT(11)          NULL COMMENT 'users.id del ultimo cambio (sin FK a proposito)',
  created_at       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (client_id),
  CONSTRAINT cobro_config_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT cobro_config_monto_ck CHECK (monto_mensual > 0),
  CONSTRAINT cobro_config_dia_ck CHECK (dia_vencimiento BETWEEN 1 AND 31)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cobros (
  id                    INT(11)       NOT NULL AUTO_INCREMENT,
  client_id             INT(11)       NOT NULL COMMENT 'tenants.id: el cliente es un tenant',
  periodo               CHAR(7)       NOT NULL COMMENT 'Mes del cobro, AAAA-MM',
  descripcion           VARCHAR(150)  NULL,
  monto                 DECIMAL(12,2) NOT NULL COMMENT 'Monto original de ESTE cobro (DOP)',
  monto_pagado          DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Suma de los pagos vigentes (cache recalculada en cada pago)',
  fecha_vencimiento     DATE          NOT NULL,
  cancelado_at          DATETIME      NULL DEFAULT NULL COMMENT 'NULL = activo; un cobro nunca se borra',
  motivo_cancelacion    VARCHAR(255)  NULL,
  generado_de_cobro_id  INT(11)       NULL COMMENT 'Cobro cuyo pago genero este (NULL = creado a mano)',
  user_id               INT(11)       NULL COMMENT 'users.id que lo creo o lo genero con su pago (sin FK a proposito)',
  created_at            DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME      NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cobros_cliente_periodo (client_id, periodo),
  KEY idx_cobros_vencimiento (fecha_vencimiento),
  KEY idx_cobros_origen (generado_de_cobro_id),
  CONSTRAINT cobros_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE RESTRICT,
  CONSTRAINT cobros_origen_fk FOREIGN KEY (generado_de_cobro_id) REFERENCES cobros (id) ON DELETE SET NULL,
  CONSTRAINT cobros_monto_ck CHECK (monto > 0),
  CONSTRAINT cobros_pagado_ck CHECK (monto_pagado >= 0 AND monto_pagado <= monto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cobro_pagos (
  id                INT(11)       NOT NULL AUTO_INCREMENT,
  cobro_id          INT(11)       NOT NULL,
  monto             DECIMAL(12,2) NOT NULL COMMENT 'Monto del pago (DOP)',
  fecha_pago        DATE          NOT NULL,
  metodo            ENUM('efectivo','transferencia') NOT NULL,
  observaciones     VARCHAR(255)  NULL,
  idempotency_key   CHAR(36)      NULL COMMENT 'UUID del formulario: repetir la peticion no duplica el pago',
  anulado_at        DATETIME      NULL DEFAULT NULL COMMENT 'NULL = vigente; un pago nunca se borra',
  motivo_anulacion  VARCHAR(255)  NULL,
  user_id           INT(11)       NULL COMMENT 'users.id que lo registro (sin FK a proposito)',
  created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cobro_pagos_idem (idempotency_key),
  KEY idx_cobro_pagos_cobro (cobro_id, anulado_at),
  KEY idx_cobro_pagos_fecha (fecha_pago),
  CONSTRAINT cobro_pagos_cobro_fk FOREIGN KEY (cobro_id) REFERENCES cobros (id) ON DELETE RESTRICT,
  CONSTRAINT cobro_pagos_monto_ck CHECK (monto > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cobro_recordatorios (
  id          INT(11)      NOT NULL AUTO_INCREMENT,
  cobro_id    INT(11)      NOT NULL,
  fecha_hora  DATETIME     NOT NULL COMMENT 'Cuando se hizo el recordatorio',
  canal       VARCHAR(15)  NOT NULL DEFAULT 'otro' COMMENT 'llamada | mensaje | correo | visita | otro',
  nota        VARCHAR(255) NULL,
  user_id     INT(11)      NULL COMMENT 'users.id que lo registro (sin FK a proposito)',
  user_name   VARCHAR(100) NULL COMMENT 'Nombre guardado de quien lo registro',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_cobro_recordatorios_cobro (cobro_id, fecha_hora),
  CONSTRAINT cobro_recordatorios_cobro_fk FOREIGN KEY (cobro_id) REFERENCES cobros (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cobro_excluidos (master_migrations/022): los tenants que NO son clientes de Cobros de tenants (los que se crearon solo
-- para certificar, los de prueba). Solo marca: nada se borra, y quitar la fila los devuelve a la lista de clientes.
CREATE TABLE IF NOT EXISTS cobro_excluidos (
  client_id   INT(11)      NOT NULL COMMENT 'tenants.id: el tenant que NO es un cliente al que se le cobra',
  motivo      VARCHAR(150) NULL COMMENT 'Por que no es un cliente (ej. solo certificacion); lo escribe quien lo quita de la lista',
  user_id     INT(11)      NULL COMMENT 'users.id de quien lo quito de la lista (sin FK a proposito)',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (client_id),
  CONSTRAINT cobro_excluidos_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cobro_sin_pago (master_migrations/023): las empresas de un GRUPO (tenants.grupo_id) que NO pagan la mensualidad del grupo
-- (solo certificaron). Solo marca: nada se borra, y quitar la fila la devuelve a las que pagan. SIN FILA = paga.
CREATE TABLE IF NOT EXISTS cobro_sin_pago (
  client_id   INT(11)      NOT NULL COMMENT 'tenants.id: la empresa de un grupo que NO paga la mensualidad (solo certifico)',
  motivo      VARCHAR(150) NULL COMMENT 'Por que no paga (ej. solo certificacion); lo escribe quien la marca',
  user_id     INT(11)      NULL COMMENT 'users.id de quien la marco (sin FK a proposito)',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (client_id),
  CONSTRAINT cobro_sin_pago_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- dgii_token_cache (master_migrations/024): el token de la DGII, CIFRADO, para reusarlo hasta 30 min en vez de un login por
-- emision (src/Utils/FacturacionElectronica/DgiiTokenCache.php). Una fila por (ambiente, base_url, huella del .p12).
-- Sin FK a tenants a proposito: un cache nunca debe fallar por integridad. Fechas en segundos Unix.
CREATE TABLE IF NOT EXISTS dgii_token_cache (
  cache_key      CHAR(64)     NOT NULL COMMENT 'sha256(ambiente|base_url|sha256 del .p12): de quien es el token',
  token_cifrado  TEXT         NOT NULL COMMENT 'Token de la DGII cifrado (AES-256-GCM, MASTER_ENCRYPTION_KEY), en base64',
  token_hash     CHAR(64)     NOT NULL COMMENT 'sha256 del token: para descartarlo si la DGII lo rechaza',
  ambiente       VARCHAR(20)  NOT NULL COMMENT 'testecf | certecf | ecf',
  tenant_id      INT          NULL COMMENT 'La empresa que hizo el login (informativo, sin FK)',
  emitido_en     INT UNSIGNED NOT NULL COMMENT 'Segundos Unix: cuando lo entrego la DGII',
  vence_en       INT UNSIGNED NOT NULL COMMENT 'Segundos Unix: hasta cuando se reusa (antes que su expira real)',
  meta           TEXT         NULL COMMENT 'JSON sin secretos: ambiente, endpoint, expira, expedido, semilla_fecha',
  usos           INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Veces que se reuso: logins que no se hicieron',
  ultimo_uso     INT UNSIGNED NULL COMMENT 'Segundos Unix del ultimo reuso',
  actualizado    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (cache_key),
  KEY idx_dtc_token_hash (token_hash),
  KEY idx_dtc_vence (vence_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ia_lectura_uso (master_migrations/026): el contador mensual de lecturas de facturas por foto, por empresa
-- (src/Utils/Ia/IaLecturaUso.php). Cada lectura la paga la plataforma, asi que cada empresa tiene un tope por mes
-- (IA_LECTURAS_MES_MAX). Una fila por (empresa, mes YYYY-MM en hora de RD). Sin FK a tenants a proposito: un
-- contador nunca debe fallar por integridad. Sin esta tabla la funcion queda apagada (no se lee sin contador).
CREATE TABLE IF NOT EXISTS ia_lectura_uso (
  tenant_id       INT             NOT NULL COMMENT 'La empresa (tenants.id, sin FK)',
  periodo         CHAR(7)         NOT NULL COMMENT 'El mes YYYY-MM en hora de RD',
  usadas          INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Lecturas consumidas este mes (Anthropic respondio)',
  tokens_entrada  BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Tokens de entrada gastados este mes (informativo)',
  tokens_salida   BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Tokens de salida gastados este mes (informativo)',
  actualizado     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, periodo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cobro_politica (master_migrations/027): los ajustes del aviso de vencimiento y del bloqueo de emision de los tenants APP
-- (src/Utils/Cobros/CobroPolitica.php). UNA sola fila (id = 1) con lo general. El estado de pago de una empresa NO se guarda: se
-- calcula de su cobro abierto mas antiguo. El bloqueo nace apagado. Sin FK a users a proposito.
CREATE TABLE IF NOT EXISTS cobro_politica (
  id                   TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Siempre 1: una sola fila con lo general',
  aviso_activo         TINYINT(1)       NOT NULL DEFAULT 1 COMMENT '1 = se muestra el banner de la mensualidad por vencer o vencida',
  aviso_dias_antes     TINYINT UNSIGNED NOT NULL DEFAULT 3 COMMENT 'Cuantos dias antes del vencimiento empieza el aviso (1 a 30)',
  aviso_texto          VARCHAR(500)     NULL COMMENT 'Texto del aviso; NULL = el texto por defecto',
  bloqueo_activo       TINYINT(1)       NOT NULL DEFAULT 0 COMMENT '1 = se bloquea la emision de e-CF pasada la gracia (apagado por defecto)',
  bloqueo_dias_gracia  TINYINT UNSIGNED NOT NULL DEFAULT 5 COMMENT 'Dias despues del vencimiento antes de bloquear (0 a 60)',
  bloqueo_texto        VARCHAR(500)     NULL COMMENT 'Texto cuando la emision esta bloqueada; NULL = el texto por defecto',
  user_id              INT(11)          NULL COMMENT 'users.id de quien lo cambio por ultima vez (sin FK a proposito)',
  updated_at           DATETIME         NULL DEFAULT NULL COMMENT 'Cuando se cambio por ultima vez',
  PRIMARY KEY (id),
  CONSTRAINT cobro_politica_id_ck CHECK (id = 1),
  CONSTRAINT cobro_politica_aviso_ck CHECK (aviso_dias_antes BETWEEN 1 AND 30),
  CONSTRAINT cobro_politica_gracia_ck CHECK (bloqueo_dias_gracia BETWEEN 0 AND 60)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cobro_politica_empresa (master_migrations/027): la excepcion de UNA empresa (la cabeza de su grupo, si tiene grupo). SIN FILA = lo
-- general. NULL en avisar, bloquear y dias_gracia = lo general; prorroga_hasta es inclusive (hasta ese dia no se bloquea).
CREATE TABLE IF NOT EXISTS cobro_politica_empresa (
  client_id       INT(11)          NOT NULL COMMENT 'tenants.id: la empresa con una excepcion (sin fila = lo general)',
  avisar          TINYINT(1)       NULL COMMENT 'NULL = lo general; 1 = avisar siempre; 0 = no avisar',
  bloquear        TINYINT(1)       NULL COMMENT 'NULL = lo general; 1 = bloquear aunque lo general este apagado; 0 = nunca bloquear',
  dias_gracia     TINYINT UNSIGNED NULL COMMENT 'NULL = lo general; dias de gracia propios (0 a 60)',
  prorroga_hasta  DATE             NULL COMMENT 'Hasta esta fecha (inclusive) no se bloquea; NULL = sin prorroga',
  motivo          VARCHAR(150)     NULL COMMENT 'Por que tiene la excepcion; lo escribe quien la pone',
  user_id         INT(11)          NULL COMMENT 'users.id de quien la puso o la cambio (sin FK a proposito)',
  created_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME         NULL DEFAULT NULL COMMENT 'Cuando se cambio por ultima vez',
  PRIMARY KEY (client_id),
  CONSTRAINT cobro_politica_empresa_gracia_ck CHECK (dias_gracia IS NULL OR dias_gracia BETWEEN 0 AND 60),
  CONSTRAINT cobro_politica_empresa_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- MIGRACION GRATEX = TENANT #1  (ejecutar tras crear el schema)
-- ----------------------------------------------------------------------------
-- 1) Insertar el tenant Gratex apuntando a su DB de negocio actual.
--    db_pass_encrypted / cert_pass_encrypted se generan con
--    tools/create_tenant.php o encryptCredential() (NO poner texto plano aqui).
--    Por eso esta linea queda como referencia: usar el script de onboarding.
--
-- INSERT INTO tenants (id, nombre, rnc, api_key, db_host, db_port, db_name,
--                      db_user, db_pass_encrypted, ambiente, activo)
-- VALUES (1, 'Gratex', '<RNC>', '<api_key>', 'sh00032.hostgator.com', '3306',
--         'mtldtmte_new_gratexdb', 'mtldtmte_edwin', <blob>, 'ecf', 1);
--
-- 2) Mover users / api_tokens / landing_* del DB actual a master con tenant_id=1.
--    Ajustar el nombre del DB origen segun entorno (local vs server).
--
-- INSERT INTO gratex_master.users (id, tenant_id, name, last_name, email, username, password, role)
--   SELECT id, 1, name, last_name, email, username, password, role
--   FROM mtldtmte_new_gratexdb.users;
--
-- INSERT INTO gratex_master.api_tokens (id, user_id, tenant_id, token_hash, created_at, last_used, is_active)
--   SELECT id, user_id, 1, token_hash, created_at, last_used, is_active
--   FROM mtldtmte_new_gratexdb.api_tokens;
--
-- INSERT INTO gratex_master.landing_carousel SELECT * FROM mtldtmte_new_gratexdb.landing_carousel;
-- INSERT INTO gratex_master.landing_services SELECT * FROM mtldtmte_new_gratexdb.landing_services;
--
-- 3) Verificar emails unicos globales antes de habilitar MULTI_TENANT_ENABLED:
--    SELECT email, COUNT(*) c FROM gratex_master.users GROUP BY email HAVING c > 1;
--
-- 4) (Opcional, tras validar) eliminar users/api_tokens/landing_* del DB de negocio.
-- ============================================================================
