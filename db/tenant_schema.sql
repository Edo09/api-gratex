-- ============================================================================
-- tenant_schema.sql — Esquema COMPLETO (consolidado) para un DB de tenant nuevo.
-- ============================================================================
-- Snapshot del esquema de negocio final: equivale a la base original MAS las
-- migraciones ya aplicadas:
--   - 001..011  hoy en db/migrations/deprecated/ (solo historial de los DBs que
--               se actualizaron incrementalmente, ej. Gratex).
--   - 012..047  en db/migrations/ (activas solo para DBs de tenant ya desplegados;
--               la 036 y la 037 estan reservadas y no tienen archivo: ver el README).
--
-- Un tenant nuevo corre SOLO este archivo (tools/create_tenant.php lo aplica);
-- ya no se reproducen las migraciones una por una.
--
-- Cambios futuros de esquema: crear db/migrations/NNN_*.sql (para DBs de
-- tenant ya desplegados) Y reflejar el cambio aqui (para tenants nuevos), con
-- los mismos nombres de indices y FKs que la migracion.
--
-- ORDEN: aqui no se desactiva FOREIGN_KEY_CHECKS, asi que toda tabla referenciada
-- por una FK se crea ANTES que quien la referencia. Por eso el catalogo
-- (categories, warehouses, products) va antes de cotizaciones, facturas, gastos
-- e inventario. tools/check_tenant_schema_orden.php lo revisa sin MySQL.
--
-- SIN users / api_tokens / landing_* (viven en gratex_master). NO incluye
-- CREATE DATABASE / USE: el onboarding crea el DB y selecciona su conexion.
--
-- Ver: docs/architecture.md
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1) Clientes (con datos fiscales para e-CF; E31 requiere RNC + razon social)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clients (
  id            INT(11)      NOT NULL AUTO_INCREMENT,
  email         VARCHAR(100) NOT NULL,
  client_name   VARCHAR(100) NOT NULL,
  company_name  VARCHAR(100) NOT NULL,
  rnc           VARCHAR(11)  NULL,
  razon_social  VARCHAR(150) NULL,
  direccion     VARCHAR(100) NULL,
  municipio     VARCHAR(50)  NULL,
  provincia     VARCHAR(50)  NULL,
  descuento     DECIMAL(5,2) NOT NULL DEFAULT 0.00
                  COMMENT 'Descuento fijo del cliente en % (0 = sin descuento)',
  permitir_credito TINYINT(1) NOT NULL DEFAULT 1
                  COMMENT '1 = se le puede facturar a credito; 0 = solo contado',
  lista_precio  TINYINT      NULL DEFAULT NULL
                  COMMENT 'Lista de precio por defecto del cliente (1-4); NULL = preguntar cada vez',
  phone_number  VARCHAR(20)  NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2b) Inventario: Categorias + Almacenes (DB del tenant = empresa; sin company_id).
--     Van antes de products (sus FKs), y products antes de cotizaciones/facturas/gastos.
--     Ver db/migrations/017_add_inventory.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
  id INT(11) NOT NULL AUTO_INCREMENT,
  nombre VARCHAR(100) NOT NULL,
  descripcion VARCHAR(255) NULL,
  color CHAR(7) NULL DEFAULT NULL
    COMMENT 'Color en el POS, #RRGGBB en mayusculas; unico por categoria. NULL = calculado del nombre',
  estado TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=activo | 0=inactivo',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cat_nombre (nombre),
  UNIQUE KEY uk_cat_color (color),
  KEY idx_cat_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS warehouses (
  id INT(11) NOT NULL AUTO_INCREMENT,
  nombre VARCHAR(100) NOT NULL,
  descripcion VARCHAR(255) NULL,
  estado TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=activo | 0=inactivo',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_wh_nombre (nombre),
  KEY idx_wh_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Almacen por defecto de la empresa (los productos sin almacen caen aqui).
INSERT INTO warehouses (nombre, descripcion)
SELECT 'Almacén Principal', 'Almacén por defecto de la empresa'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM warehouses WHERE nombre = 'Almacén Principal');

-- ----------------------------------------------------------------------------
-- 2c) Catalogo de productos/servicios (para la facturacion). `indicador_facturacion`
--     define el gravamen ITBIS igual que en factura_items (1=18% gravado, 4=Exento).
--     category_id (FK categories, opcional) + warehouse_id (FK warehouses, obligatorio).
--     Lo referencian por FK cotizacion_items, factura_items, gasto_items e
--     inventory_movements: por eso se crea antes que ellas.
--     Ver db/migrations/012_add_products.sql, 017_add_inventory.sql y
--     019_add_product_precios.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
  id INT(11) NOT NULL AUTO_INCREMENT,
  sku VARCHAR(50) NULL,
  nombre VARCHAR(150) NOT NULL,
  descripcion VARCHAR(255) NULL,
  category_id INT(11) NULL,
  warehouse_id INT(11) NOT NULL,
  indicador_bien_servicio TINYINT NOT NULL DEFAULT 1
    COMMENT '1=Bien | 2=Servicio',
  indicador_facturacion TINYINT NOT NULL DEFAULT 1
    COMMENT '0=No facturable | 1=ITBIS 18% | 2=ITBIS 16% | 3=Tasa cero | 4=Exento (gravado=1, exento=4)',
  -- 4 decimales (migracion 029): el precio va SIN ITBIS y con 2 decimales el
  -- precio de gondola no se recuperaba exacto (RD$10 -> 8.47 -> 9.99).
  precio DECIMAL(18,4) NOT NULL DEFAULT 0.0000
    COMMENT 'Lista de precio 1, SIN ITBIS (la que usan facturas y cotizaciones). 4 decimales: el precio con ITBIS se recupera exacto',
  precio_2 DECIMAL(18,4) NULL DEFAULT NULL
    COMMENT 'Lista de precio 2 (NULL = no aplica)',
  precio_3 DECIMAL(18,4) NULL DEFAULT NULL
    COMMENT 'Lista de precio 3 (NULL = no aplica)',
  precio_4 DECIMAL(18,4) NULL DEFAULT NULL
    COMMENT 'Lista de precio 4 (NULL = no aplica)',
  costo DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  unidad_medida VARCHAR(10) NOT NULL DEFAULT '43'
    COMMENT 'Codigo de unidad de medida DGII (43 = unidad)',
  stock DECIMAL(15,3) NULL COMMENT 'NULL para servicios (sin inventario)',
  stock_minimo DECIMAL(15,3) NULL,
  -- Migracion 032: foto del producto (src/Utils/ProductImageStorage.php).
  imagen_path VARCHAR(255) NULL DEFAULT NULL
    COMMENT 'Foto del producto: ruta relativa al API (public/uploads/productos/...). NULL = sin foto',
  activo TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_sku (sku),
  KEY idx_products_category (category_id),
  KEY idx_products_warehouse (warehouse_id),
  KEY idx_activo (activo),
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL,
  CONSTRAINT fk_products_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2d) Cotizaciones. Van despues del catalogo: cotizacion_items.product_id es FK
--     a products. formato NULL = Gratex (lineas de texto libre y codigo
--     aleatorio); los demas formatos (src/Utils/Cotizacion/) numeran con
--     `numero`, guardan subtotal/itbis, los datos fiscales de cada linea y sus
--     cargos y abonos en cotizacion_ajustes.
--     Ver db/migrations/025_decimales_cantidades_precios.sql y
--     026_cotizaciones_formatos.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS cotizaciones (
  id           INT(11)        NOT NULL AUTO_INCREMENT,
  code         VARCHAR(50)    NOT NULL,
  formato      VARCHAR(40)    NULL DEFAULT NULL
                 COMMENT 'Formato de cotizacion (src/Utils/Cotizacion/), NULL = gratex',
  numero       INT UNSIGNED   NULL DEFAULT NULL
                 COMMENT 'Consecutivo del tenant (COT-000001), NULL = codigo aleatorio de Gratex',
  date         DATETIME       DEFAULT CURRENT_TIMESTAMP,
  client_id    INT(11)        DEFAULT NULL,
  client_name  VARCHAR(100)   NULL DEFAULT NULL,
  subtotal     DECIMAL(18,2)  NULL DEFAULT NULL
                 COMMENT 'Antes de ITBIS, NULL en cotizaciones de Gratex',
  itbis        DECIMAL(18,2)  NULL DEFAULT NULL
                 COMMENT 'Suma del ITBIS de las lineas, NULL en cotizaciones de Gratex',
  total        DECIMAL(18,2)  NOT NULL DEFAULT 0.00,
  user_id      INT(11)        NULL DEFAULT NULL
                 COMMENT 'Referencia a gratex_master.users.id (sin FK cross-DB)',
  updated_at   DATETIME       NULL DEFAULT NULL,
  notas        TEXT           NULL DEFAULT NULL
                 COMMENT 'Notas y condiciones de la cotizacion (formato estandar), NULL = sin notas',
  PRIMARY KEY (id),
  UNIQUE KEY uk_cotizaciones_numero (numero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cotizacion_items (
  id             INT(11)        NOT NULL AUTO_INCREMENT,
  cotizacion_id  INT(11)        NOT NULL,
  product_id     INT(11)        NULL DEFAULT NULL
                   COMMENT 'FK al catalogo, NULL = linea libre o de Gratex',
  description    TEXT           NOT NULL,
  amount         DECIMAL(18,4)  NOT NULL,
  quantity       DECIMAL(12,3)  NOT NULL DEFAULT 1.000,
  subtotal       DECIMAL(18,2)  NOT NULL,
  unidad_medida  VARCHAR(10)    NULL DEFAULT NULL
                   COMMENT 'Codigo de unidad DGII (ej. 43 = Unidad), NULL = linea de Gratex',
  indicador_facturacion TINYINT NULL DEFAULT NULL
                   COMMENT '1=ITBIS 18% | 2=ITBIS 16% | 3=ITBIS 0% | 4=Exento, NULL = linea de Gratex',
  indicador_bien_servicio TINYINT NULL DEFAULT NULL
                   COMMENT '1=Bien | 2=Servicio, NULL = linea de Gratex',
  itbis_amount   DECIMAL(18,2)  NULL DEFAULT NULL
                   COMMENT 'ITBIS de la linea, NULL = linea de Gratex',
  PRIMARY KEY (id),
  KEY cotizacion_id (cotizacion_id),
  KEY idx_cotizacion_items_product (product_id),
  CONSTRAINT cotizacion_items_ibfk_1 FOREIGN KEY (cotizacion_id) REFERENCES cotizaciones (id) ON DELETE CASCADE,
  CONSTRAINT cotizacion_items_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Montos fuera de las lineas (cargos bancarios, mano de obra, abono,
-- retencion...): una fila por concepto, solo los distintos de cero. Cada
-- formato declara que conceptos acepta.
CREATE TABLE IF NOT EXISTS cotizacion_ajustes (
  id             INT(11)        NOT NULL AUTO_INCREMENT,
  cotizacion_id  INT(11)        NOT NULL,
  concepto       VARCHAR(30)    NOT NULL
                   COMMENT 'Clave definida por el formato (ej. mano_obra, abono)',
  monto          DECIMAL(18,2)  NOT NULL DEFAULT 0.00,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cotizacion_ajuste (cotizacion_id, concepto),
  CONSTRAINT cotizacion_ajustes_cot_fk FOREIGN KEY (cotizacion_id) REFERENCES cotizaciones (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2e) Conduces de mercancia (formato ferreteria). Van despues de cotizaciones
--     y del catalogo: conduces.cotizacion_id es FK a cotizaciones y
--     conduce_items.product_id es FK a products. Ninguna fila se borra:
--     Eliminar pone conduces.activo = 0 y editar pone activo = 0 a las lineas
--     anteriores (por eso conduce_items -> conduces es ON DELETE RESTRICT).
--     conduce_secuencia guarda el ultimo numero dado (CON-000001): un numero
--     nunca se vuelve a usar. Ver db/migrations/031_conduces.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS conduces (
  id             INT(11)       NOT NULL AUTO_INCREMENT,
  numero         INT UNSIGNED  NOT NULL,
  code           VARCHAR(20)   NOT NULL COMMENT 'CON-000001',
  date           DATETIME      NOT NULL,
  cotizacion_id  INT(11)       NULL COMMENT 'Cotizacion de origen; NULL si se elimino la cotizacion',
  client_id      INT(11)       NULL,
  client_name    VARCHAR(100)  NULL COMMENT 'Nombre guardado (el cliente se puede borrar)',
  user_id        INT(11)       NULL COMMENT 'master users.id (sin FK cross-DB)',
  activo         TINYINT(1)    NOT NULL DEFAULT 1 COMMENT '0 = eliminado (nunca se borra la fila)',
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME      NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_conduces_numero (numero),
  KEY idx_conduces_cotizacion (cotizacion_id),
  KEY idx_conduces_date (date),
  KEY idx_conduces_activo (activo),
  CONSTRAINT conduces_cotizacion_fk FOREIGN KEY (cotizacion_id) REFERENCES cotizaciones (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lineas del conduce. amount y los dos indicadores son internos (para
-- Facturar); el conduce nunca los imprime.
CREATE TABLE IF NOT EXISTS conduce_items (
  id                      INT(11)       NOT NULL AUTO_INCREMENT,
  conduce_id              INT(11)       NOT NULL,
  product_id              INT(11)       NULL COMMENT 'NULL = linea libre',
  description             TEXT          NOT NULL,
  quantity                DECIMAL(12,3) NOT NULL DEFAULT 1.000,
  unidad_medida           VARCHAR(10)   NOT NULL DEFAULT '43',
  amount                  DECIMAL(18,4) NOT NULL DEFAULT 0.0000 COMMENT 'Precio interno (sin ITBIS) para facturar; nunca se imprime',
  indicador_facturacion   TINYINT       NOT NULL DEFAULT 1,
  indicador_bien_servicio TINYINT       NOT NULL DEFAULT 1,
  activo                  TINYINT(1)    NOT NULL DEFAULT 1 COMMENT '0 = linea reemplazada por una edicion',
  PRIMARY KEY (id),
  KEY idx_conduce_items_conduce (conduce_id, activo),
  KEY idx_conduce_items_product (product_id),
  CONSTRAINT conduce_items_conduce_fk FOREIGN KEY (conduce_id) REFERENCES conduces (id) ON DELETE RESTRICT,
  CONSTRAINT conduce_items_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una sola fila (id = 1) con el ultimo numero dado; conduceModel la bloquea
-- (SELECT ... FOR UPDATE) al crear un conduce.
CREATE TABLE IF NOT EXISTS conduce_secuencia (
  id      TINYINT       NOT NULL COMMENT 'Siempre 1: una sola fila',
  ultimo  INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT 'Ultimo numero de conduce asignado',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO conduce_secuencia (id, ultimo) VALUES (1, 0);

-- ----------------------------------------------------------------------------
-- 3) Facturas (con tracking e-CF, RFCE, secuencia y notas E33/E34).
--    factura_items.product_id = vinculo opcional al catalogo (NULL = linea libre).
--    Ver db/migrations/023_add_factura_items_product_id.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS facturas (
  id           INT(11)        NOT NULL AUTO_INCREMENT,
  no_factura   VARCHAR(50)    NOT NULL,
  date         DATETIME       DEFAULT CURRENT_TIMESTAMP,
  client_id    INT(11)        DEFAULT NULL,
  client_name  VARCHAR(100)   NOT NULL,
  total        DECIMAL(18,2)  NOT NULL DEFAULT 0.00,
  tipo_pago TINYINT NOT NULL DEFAULT 1
    COMMENT '1=Contado 2=Credito 3=Gratuito 4=Permuta 5=Otros (codigos DGII)',
  dias_credito SMALLINT       NULL DEFAULT NULL
    COMMENT 'Plazo de credito en dias (factura simple). NULL = contado o sin plazo: 30',
  NCF          VARCHAR(50)    NULL,
  tipo_ecf     VARCHAR(2)     NULL
                 COMMENT '31, 32, 33, 34, 41, 43, 44, 45, 46, 47',
  e_ncf        VARCHAR(13)    NULL,
  track_id     VARCHAR(60)    NULL
                 COMMENT 'TrackId que devuelve DGII al recibir el e-CF',
  -- 40 y no 20: RFCE_ACEPTADO_CONDICIONAL y los *_ARCHIVADO pasan de 20 (migracion 028).
  estado_dgii  VARCHAR(40)    NOT NULL DEFAULT 'PENDIENTE'
                 COMMENT 'PENDIENTE | ENVIADO | EN_PROCESO | ACEPTADO | ACEPTADO_CONDICIONAL | RECHAZADO | NO_ENCONTRADO | ERROR; RFCE_<estado> en E32 < 250k; <estado>_ARCHIVADO al reutilizar el numero',
  codigo_seguridad VARCHAR(10) NULL
                 COMMENT 'Codigo de seguridad para representacion impresa y QR',
  fecha_emision_dgii DATETIME NULL,
  ambiente_dgii VARCHAR(20)   NULL COMMENT 'testecf | certecf | ecf',
  xml_firmado  MEDIUMTEXT     NULL COMMENT 'XML firmado enviado a DGII',
  respuesta_dgii TEXT         NULL COMMENT 'Ultima respuesta de DGII (JSON serializado)',
  rfce_xml     MEDIUMTEXT     NULL,
  rfce_track_id VARCHAR(60)   NULL,
  rfce_estado  VARCHAR(30)    NULL,
  rfce_respuesta TEXT         NULL,
  secuencia_utilizada TINYINT(1) NULL
                 COMMENT 'DGII: false => el e-NCF puede reutilizarse en un nuevo envio',
  ncf_modificado VARCHAR(19)  NULL
                 COMMENT 'e-NCF del comprobante que esta nota (E33/E34) modifica',
  fecha_ncf_modificado DATE   NULL
                 COMMENT 'Fecha de emision del NCF modificado',
  codigo_modificacion VARCHAR(2) NULL
                 COMMENT '1=Anula | 2=Corrige texto | 3=Corrige montos | 4=Reemplazo contingencia | 5=Ref. Factura Consumo',
  razon_modificacion VARCHAR(90) NULL
                 COMMENT 'Motivo/descripcion de la modificacion (se muestra en la RI)',
  user_id      INT(11)        DEFAULT NULL
                 COMMENT 'Referencia a gratex_master.users.id (sin FK cross-DB)',
  -- POS (migracion 030). Sin FK: pos_turnos va al final del snapshot.
  turno_id     INT(11)        NULL
                 COMMENT 'pos_turnos.id: venta hecha en el POS',
  pos_empleado_id INT(11)     NULL
                 COMMENT 'pos_empleados.id que cobro (user_id es el usuario del master)',
  pos_idempotency_key CHAR(36) NULL
                 COMMENT 'Clave del intento de venta del POS: reintentar devuelve la misma factura',
  envio_pendiente TINYINT(1)  NOT NULL DEFAULT 0
                 COMMENT '1 = firmada e impresa, la DGII no respondio a tiempo: se reintenta sola',
  PRIMARY KEY (id),
  -- Por ambiente: certificacion y produccion numeran aparte (migracion 027).
  UNIQUE KEY uk_e_ncf_amb (e_ncf, ambiente_dgii),
  UNIQUE KEY uk_facturas_pos_idem (pos_idempotency_key),
  KEY idx_track_id (track_id),
  KEY idx_estado_dgii (estado_dgii),
  KEY idx_rfce_track_id (rfce_track_id),
  KEY idx_facturas_turno (turno_id),
  -- El reporte de ventas lee por rango de fechas (migracion 043).
  KEY idx_facturas_date (date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS factura_items (
  id          INT(11)        NOT NULL AUTO_INCREMENT,
  factura_id  INT(11)        NOT NULL,
  product_id  INT(11)        NULL DEFAULT NULL
                 COMMENT 'FK al catalogo; NULL = linea libre (no mueve inventario)',
  description TEXT           NOT NULL,
  amount      DECIMAL(18,4)  NOT NULL
                 COMMENT 'Precio unitario; hasta 4 decimales (PrecioUnitarioItem del e-CF)',
  quantity    DECIMAL(12,3)  NOT NULL DEFAULT 1.000
                 COMMENT 'Hasta 3 decimales si la unidad lo admite (el e-CF lleva 2)',
  subtotal    DECIMAL(18,2)  NOT NULL,
  descuento_monto DECIMAL(18,2) NOT NULL DEFAULT 0.00
    COMMENT 'Descuento de la linea en monto; subtotal ya va neto de el',
  indicador_facturacion TINYINT NOT NULL DEFAULT 1
                 COMMENT '0=No facturable | 1=ITBIS 18% | 2=ITBIS 16% | 3=ITBIS 0% | 4=Exento',
  indicador_bien_servicio TINYINT NOT NULL DEFAULT 1
                 COMMENT '1=Bien | 2=Servicio',
  unidad_medida VARCHAR(10) NOT NULL DEFAULT '43'
                 COMMENT 'Codigo de unidad de medida DGII (43 = unidad)',
  itbis_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  -- Retencion de ISR de la linea (E31, servicios). Ver db/migrations/044_factura_items_isr_retencion.sql.
  isr_retencion_porcentaje DECIMAL(5,2) NULL DEFAULT NULL
                 COMMENT 'Porcentaje de ISR retenido en la linea (E31, servicios); NULL = sin retencion',
  isr_retenido DECIMAL(18,2) NULL DEFAULT NULL
                 COMMENT 'Monto de ISR retenido en la linea (MontoISRRetenido del e-CF); NULL = sin retencion',
  PRIMARY KEY (id),
  KEY factura_id (factura_id),
  KEY idx_factura_items_product (product_id),
  CONSTRAINT factura_items_ibfk_1 FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE CASCADE,
  CONSTRAINT factura_items_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cargos y abonos de la factura simple (empresas con la hoja de cotizacion
-- Ferreteria): una fila por concepto distinto de cero, como cotizacion_ajustes.
-- facturas.total guarda el Total (Subtotal + cargos + manejo + mano de obra); la
-- retencion y el abono viven solo aqui y no lo cambian.
-- Ver db/migrations/045_factura_ajustes.sql.
CREATE TABLE IF NOT EXISTS factura_ajustes (
  id          INT(11)        NOT NULL AUTO_INCREMENT,
  factura_id  INT(11)        NOT NULL,
  concepto    VARCHAR(30)    NOT NULL
                COMMENT 'cargos_bancarios, manejo_bancario, mano_obra, abono o retencion_isr',
  monto       DECIMAL(18,2)  NOT NULL DEFAULT 0.00,
  PRIMARY KEY (id),
  UNIQUE KEY uk_factura_ajuste (factura_id, concepto),
  CONSTRAINT factura_ajustes_factura_fk FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4) Secuencias NCF / e-NCF — RANGOS AUTORIZADOS por ambiente.
--    Modelo DGII real: cada fila es UN rango aprobado (Numero Desde/Hasta, No.
--    Autorizacion y Fecha Vencimiento). El dispensador (ncfModel) toma el rango
--    activo (capacidad restante + no vencido, menor numero_desde) e incrementa
--    current_value acotado por numero_hasta; agotado el rango se registra el
--    siguiente (POST /api/ncf/rangos). numero_hasta NULL = sin limite (modo
--    pruebas/legacy: certecf y testecf). current_value = ultimo dispensado;
--    en rangos nuevos arranca en numero_desde - 1.
--    Ver db/migrations/014_ncf_rangos_autorizados.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ncf_sequences (
  id            INT(11)      NOT NULL AUTO_INCREMENT,
  type          VARCHAR(10)  NOT NULL,
  prefix        VARCHAR(10)  NOT NULL,
  current_value INT(11)      NOT NULL DEFAULT 0,
  numero_desde  INT(11)      NOT NULL DEFAULT 1
                  COMMENT 'Inicio del rango autorizado por DGII',
  numero_hasta  INT(11)      NULL
                  COMMENT 'Fin del rango autorizado; NULL = sin limite (legacy/pruebas)',
  fecha_vencimiento DATE     NULL
                  COMMENT 'Vencimiento del rango (FechaVencimientoSecuencia del XML)',
  no_solicitud  VARCHAR(20)  NULL COMMENT 'No. Solicitud DGII del rango',
  no_autorizacion VARCHAR(20) NULL COMMENT 'No. Autorizacion DGII del rango',
  description   VARCHAR(100) DEFAULT NULL,
  ambiente      VARCHAR(20)  NOT NULL DEFAULT 'certecf'
                  COMMENT 'testecf | certecf | ecf — las secuencias son independientes por ambiente',
  created_at    DATETIME     DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_type_amb_desde (type, ambiente, numero_desde)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO ncf_sequences (type, prefix, current_value, description, ambiente) VALUES
  -- NCF tradicionales (no electronicos; una sola fila, certecf por paridad con Gratex)
  ('B01', 'B01', 0, 'Facturas de Credito Fiscal', 'certecf'),
  ('B02', 'B02', 0, 'Facturas de Consumidor Final', 'certecf'),
  ('B14', 'B14', 0, 'Regimenes Especiales', 'certecf'),
  ('B15', 'B15', 0, 'Gubernamental', 'certecf'),
  -- e-CF en ambiente de certificacion
  ('E31', 'E31', 0, 'Credito Fiscal Electronico', 'certecf'),
  ('E32', 'E32', 0, 'Consumo Electronico', 'certecf'),
  ('E33', 'E33', 0, 'Nota de Debito Electronica', 'certecf'),
  ('E34', 'E34', 0, 'Nota de Credito Electronica', 'certecf'),
  ('E41', 'E41', 0, 'Compras Electronico', 'certecf'),
  ('E43', 'E43', 0, 'Gastos Menores Electronico', 'certecf'),
  ('E44', 'E44', 0, 'Regimenes Especiales Electronico', 'certecf'),
  ('E45', 'E45', 0, 'Gubernamental Electronico', 'certecf'),
  ('E46', 'E46', 0, 'Comprobante de Exportaciones', 'certecf'),
  ('E47', 'E47', 0, 'Comprobante para Pagos al Exterior', 'certecf'),
  -- e-CF en produccion (arrancan en 0 al promover el tenant a ecf)
  ('E31', 'E31', 0, 'Credito Fiscal Electronico', 'ecf'),
  ('E32', 'E32', 0, 'Consumo Electronico', 'ecf'),
  ('E33', 'E33', 0, 'Nota de Debito Electronica', 'ecf'),
  ('E34', 'E34', 0, 'Nota de Credito Electronica', 'ecf'),
  ('E41', 'E41', 0, 'Compras Electronico', 'ecf'),
  ('E43', 'E43', 0, 'Gastos Menores Electronico', 'ecf'),
  ('E44', 'E44', 0, 'Regimenes Especiales Electronico', 'ecf'),
  ('E45', 'E45', 0, 'Gubernamental Electronico', 'ecf'),
  ('E46', 'E46', 0, 'Comprobante de Exportaciones', 'ecf'),
  ('E47', 'E47', 0, 'Comprobante para Pagos al Exterior', 'ecf'),
  -- e-CF en testecf (pruebas libres / tenants demo)
  ('E31', 'E31', 0, 'Credito Fiscal Electronico', 'testecf'),
  ('E32', 'E32', 0, 'Consumo Electronico', 'testecf'),
  ('E33', 'E33', 0, 'Nota de Debito Electronica', 'testecf'),
  ('E34', 'E34', 0, 'Nota de Credito Electronica', 'testecf'),
  ('E41', 'E41', 0, 'Compras Electronico', 'testecf'),
  ('E43', 'E43', 0, 'Gastos Menores Electronico', 'testecf'),
  ('E44', 'E44', 0, 'Regimenes Especiales Electronico', 'testecf'),
  ('E45', 'E45', 0, 'Gubernamental Electronico', 'testecf'),
  ('E46', 'E46', 0, 'Comprobante de Exportaciones', 'testecf'),
  ('E47', 'E47', 0, 'Comprobante para Pagos al Exterior', 'testecf')
ON DUPLICATE KEY UPDATE type = type;

-- ----------------------------------------------------------------------------
-- 5) Configuracion del emisor (1 registro, id=1).
--    Placeholder: tools/create_tenant.php lo actualiza con los datos reales
--    del tenant inmediatamente despues de aplicar este schema.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS emisor_config (
  id INT(11) NOT NULL AUTO_INCREMENT,
  rnc VARCHAR(11) NOT NULL,
  razon_social VARCHAR(150) NOT NULL,
  nombre_comercial VARCHAR(150) NULL,
  sucursal VARCHAR(20) NULL,
  direccion VARCHAR(100) NOT NULL,
  municipio VARCHAR(50) NULL,
  provincia VARCHAR(50) NULL,
  telefono VARCHAR(12) NULL COMMENT 'Formato: 999-999-9999',
  correo VARCHAR(80) NULL,
  website VARCHAR(50) NULL,
  actividad_economica VARCHAR(100) NULL,
  fecha_vencimiento_secuencia DATE NOT NULL DEFAULT '2030-12-31'
    COMMENT 'Fecha de vencimiento de la secuencia autorizada por DGII',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO emisor_config (
  id, rnc, razon_social, nombre_comercial,
  direccion, municipio, provincia, telefono, correo, website
) VALUES (
  1, '000000000', 'PENDIENTE ONBOARDING', NULL,
  'Pendiente', NULL, NULL, NULL, NULL, NULL
) ON DUPLICATE KEY UPDATE id = id;

-- ----------------------------------------------------------------------------
-- 6) Clientes de prueba DGII (set de certificacion Fase 2; el wizard de cert
--    usa el id del cliente RNC 131880681 como client_id).
-- ----------------------------------------------------------------------------
INSERT INTO clients (
  client_name, company_name, rnc, razon_social,
  direccion, municipio, provincia, email, phone_number
) VALUES (
  'DOCUMENTOS ELECTRONICOS DE 03', 'DOCUMENTOS ELECTRONICOS DE 03',
  '131880681', 'DOCUMENTOS ELECTRONICOS DE 03',
  'CALLE JACINTO DE LA CONCHA FELIZ ESQUINA 27 DE FEBRERO',
  '010100', '010000', 'fase2-comprador@example.com', ''
);

INSERT INTO clients (
  client_name, company_name, rnc, razon_social,
  direccion, email, phone_number
) VALUES (
  'PROVEEDOR PRUEBA 533', 'PROVEEDOR PRUEBA 533',
  '533445861', 'PROVEEDOR PRUEBA 533',
  'Direccion de prueba', 'fase2-prov@example.com', ''
);

-- ----------------------------------------------------------------------------
-- 7) Recepcion: e-CF recibidos (otros emisores nos facturan), con aprobacion
--    comercial saliente, ambiente y origen (auditoria).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ecf_recibidos (
  id INT(11) NOT NULL AUTO_INCREMENT,
  track_id VARCHAR(60) NOT NULL,
  tipo_ecf VARCHAR(2) NULL,
  e_ncf VARCHAR(13) NULL,
  rnc_emisor VARCHAR(11) NOT NULL,
  razon_social_emisor VARCHAR(150) NULL,
  rnc_comprador VARCHAR(11) NULL
    COMMENT 'Debe coincidir con el RNC en emisor_config',
  monto_total DECIMAL(18,2) NULL,
  fecha_emision DATE NULL,
  fecha_recepcion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  estado VARCHAR(30) NOT NULL DEFAULT 'RECIBIDO'
    COMMENT 'RECIBIDO | EN_PROCESO | ACEPTADO | RECHAZADO | ERROR_FIRMA | ERROR_XSD',
  codigo_resultado INT(11) NULL
    COMMENT 'Codigo numerico devuelto al emisor (1=Aceptado, 2=Rechazado)',
  mensaje_resultado VARCHAR(500) NULL,
  xml_firmado MEDIUMTEXT NULL,
  validacion_firma VARCHAR(20) NULL
    COMMENT 'OK | INVALIDA | NO_VERIFICADA',
  ambiente VARCHAR(20) NULL
    COMMENT 'testecf | certecf | ecf — modo del server al recibir el e-CF',
  origen_ip VARCHAR(45) NULL
    COMMENT 'IP del POST (X-Forwarded-For o REMOTE_ADDR)',
  origen_user_agent VARCHAR(255) NULL
    COMMENT 'User-Agent del software del emisor',
  origen_auth VARCHAR(10) NULL
    COMMENT 'bearer = handshake completo | firma = receptor abierto | manual = import_recibido.php',
  origen_rnc_bearer VARCHAR(20) NULL
    COMMENT 'RNC del Bearer token (si autentico)',
  firma_rnc VARCHAR(20) NULL
    COMMENT 'RNC/cedula del certificado firmante (X509 de la Signature)',
  firma_subject VARCHAR(255) NULL
    COMMENT 'CN del certificado firmante',
  aprobacion_comercial VARCHAR(20) NULL
    COMMENT 'Decision del comprador: ACEPTADO | RECHAZADO. NULL = sin responder',
  aprobacion_comercial_detalle VARCHAR(500) NULL
    COMMENT 'Motivo del rechazo comercial (requerido por DGII cuando se rechaza)',
  aprobacion_comercial_codigo_dgii VARCHAR(5) NULL
    COMMENT 'codigo de RespuestaAprobacionComercial (1=procesada, 2=no procesada)',
  aprobacion_comercial_estado_dgii VARCHAR(120) NULL
    COMMENT 'estado textual devuelto por DGII (ej: "Aprobacion Comercial Rechazada.")',
  aprobacion_comercial_mensaje_dgii VARCHAR(500) NULL
    COMMENT 'mensaje[] de DGII unido por " | "',
  aprobacion_comercial_procesada TINYINT(1) NULL
    COMMENT '1 si DGII codigo=1 (procesada OK), 0 si no se pudo procesar',
  aprobacion_comercial_fecha DATETIME NULL
    COMMENT 'Fecha/hora en que se envio la aprobacion/rechazo a DGII',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- 046: lo que Por pagar lee del XML una sola vez.
  tipo_pago TINYINT NULL COMMENT 'TipoPago del XML: NULL = sin leer, 0 = sin TipoPago',
  fecha_limite_pago DATE NULL,
  ncf_modificado VARCHAR(19) NULL,
  monto_neto DECIMAL(18,2) NULL COMMENT 'MontoTotal menos las retenciones del XML',
  PRIMARY KEY (id),
  UNIQUE KEY uk_track_id (track_id),
  UNIQUE KEY uk_e_ncf_emisor (rnc_emisor, e_ncf),
  KEY idx_estado (estado),
  KEY idx_fecha_recepcion (fecha_recepcion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8) Aprobaciones comerciales recibidas (compradores responden a e-CF nuestros)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS aprobaciones_comerciales (
  id INT(11) NOT NULL AUTO_INCREMENT,
  factura_id INT(11) NULL
    COMMENT 'FK a facturas si encontramos coincidencia por e-NCF',
  e_ncf VARCHAR(13) NOT NULL
    COMMENT 'e-NCF que el comprador esta aceptando o rechazando',
  rnc_emisor VARCHAR(11) NOT NULL
    COMMENT 'Nuestro RNC; debe coincidir con emisor_config',
  rnc_comprador VARCHAR(11) NOT NULL
    COMMENT 'RNC del comprador que envia la aprobacion',
  estado_comercial VARCHAR(30) NOT NULL
    COMMENT 'ACEPTADO | ACEPTADO_CONDICIONAL | RECHAZADO',
  detalle_motivo VARCHAR(500) NULL,
  xml_firmado MEDIUMTEXT NULL,
  validacion_firma VARCHAR(20) NULL,
  ambiente VARCHAR(20) NULL
    COMMENT 'testecf | certecf | ecf — modo del server al recibir la aprobacion',
  fecha_recepcion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_e_ncf (e_ncf),
  KEY idx_factura_id (factura_id),
  KEY idx_rnc_comprador (rnc_comprador)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9) Autenticacion entrante (semilla -> token). NOTA: en multi-tenant el flujo
--    vivo usa las tablas del MASTER (authSeedModel); estas quedan por paridad
--    con el esquema original y por si el modo single-tenant se reactiva.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS auth_seeds (
  id INT(11) NOT NULL AUTO_INCREMENT,
  seed_value VARCHAR(64) NOT NULL
    COMMENT 'Valor unico (random) que aparece dentro del XML semilla',
  xml_emitido TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expira_at DATETIME NOT NULL
    COMMENT 'Por defecto 5 minutos despues de creada',
  consumida_at DATETIME NULL
    COMMENT 'NULL = no consumida; fecha = ya se emitio token con esta semilla',
  rnc_consumidor VARCHAR(11) NULL
    COMMENT 'RNC extraido del certificado al validar',
  token_emitido VARCHAR(2048) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_seed_value (seed_value),
  KEY idx_expira_at (expira_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_tokens_emitidos (
  id INT(11) NOT NULL AUTO_INCREMENT,
  token VARCHAR(2048) NOT NULL,
  rnc_consumidor VARCHAR(11) NOT NULL,
  expedido_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expira_at DATETIME NOT NULL,
  revocado_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_token_prefix (token(64)),
  KEY idx_rnc_consumidor (rnc_consumidor),
  KEY idx_expira_at (expira_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10) Modulo de Gastos (emitidos E41/E43/E47 con emision e-CF; recibidos
--     B01/E31/E33/E34 registrados)
--     gastos.tipo_bienes_servicios = campo 3 del 606 (catalogo en el MASTER:
--     dgii_tipo_bienes_servicios). Ver tools/migration_tipo_bienes_servicios.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS gastos (
  id INT(11) NOT NULL AUTO_INCREMENT,
  categoria VARCHAR(30) NOT NULL
    COMMENT 'gastos_menores (E43) | facturas_proveedores (E41, E47, E31, B01, E33, E34)',
  tipo_gasto VARCHAR(3) NOT NULL
    COMMENT 'E41, E43, E47 (auto-emision) | B01, E31, E33, E34 (recibido)',
  tipo_bienes_servicios CHAR(2) NULL DEFAULT NULL
    COMMENT 'Codigo DGII 01..11 (campo 3 del 606). NULL = historico previo al campo',
  ncf VARCHAR(19) NULL
    COMMENT 'Auto-emision: secuencia interna generada. Recibido: NCF del proveedor',
  rnc_proveedor VARCHAR(11) NULL
    COMMENT 'RNC/Cedula del proveedor (informal en compras 11/41); NULL en un gasto menor sin proveedor',
  nombre_proveedor VARCHAR(150) NOT NULL,
  fecha DATE NOT NULL,
  subtotal DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  itbis DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  total DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  es_auto_emision TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = la empresa emite y genera la secuencia | 0 = recibido del proveedor',
  ambiente VARCHAR(20) NULL COMMENT 'testecf | certecf | ecf',
  estado_dgii VARCHAR(40) NOT NULL DEFAULT 'REGISTRADO'
    COMMENT 'REGISTRADO (recibido) | PENDIENTE_EMISION | ENVIADO | EN_PROCESO | ACEPTADO | ACEPTADO_CONDICIONAL | RECHAZADO | NO_ENCONTRADO | ERROR; <estado>_ARCHIVADO al reutilizar el numero',
  track_id VARCHAR(60) NULL
    COMMENT 'TrackId que devuelve DGII al recibir el e-CF emitido',
  codigo_seguridad VARCHAR(10) NULL
    COMMENT 'Codigo de seguridad para representacion impresa y QR',
  fecha_emision_dgii DATETIME NULL,
  xml_firmado MEDIUMTEXT NULL COMMENT 'XML firmado enviado a DGII',
  respuesta_dgii TEXT NULL COMMENT 'Ultima respuesta de DGII (JSON serializado)',
  secuencia_utilizada TINYINT(1) NULL
    COMMENT 'DGII: false => el e-NCF puede reutilizarse en un nuevo envio',
  user_id INT(11) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  -- 046: condicion de la compra (Por pagar).
  tipo_pago TINYINT NOT NULL DEFAULT 1 COMMENT '1=Contado 2=Credito (condicion de la compra)',
  fecha_limite_pago DATE NULL COMMENT 'Vencimiento de una compra a credito',
  -- 047: como se pago una compra de contado o un gasto (pantalla Pagos).
  metodo_pago VARCHAR(20) NULL COMMENT 'efectivo | transferencia | cheque | tarjeta (compra de contado o gasto)',
  PRIMARY KEY (id),
  UNIQUE KEY uk_proveedor_ncf (rnc_proveedor, ncf),
  KEY idx_categoria (categoria),
  KEY idx_tipo_gasto (tipo_gasto),
  KEY idx_rnc_proveedor (rnc_proveedor),
  KEY idx_ambiente (ambiente),
  KEY idx_estado_dgii (estado_dgii),
  KEY idx_track_id (track_id),
  KEY idx_tipo_bienes_servicios (tipo_bienes_servicios)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- gasto_items.product_id = vinculo opcional al catalogo (NULL = linea libre); las
-- compras con producto mueven inventario. Ver db/migrations/024_add_gasto_items_product_id.sql.
CREATE TABLE IF NOT EXISTS gasto_items (
  id INT(11) NOT NULL AUTO_INCREMENT,
  gasto_id INT(11) NOT NULL,
  product_id INT(11) NULL DEFAULT NULL
    COMMENT 'FK al catalogo; NULL = linea libre (no mueve inventario)',
  description TEXT NOT NULL,
  amount DECIMAL(18,4) NOT NULL,
  quantity DECIMAL(12,3) NOT NULL DEFAULT 1.000,
  subtotal DECIMAL(18,2) NOT NULL,
  itbis_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  indicador_facturacion TINYINT NOT NULL DEFAULT 1
    COMMENT '1=ITBIS 18% | 2=ITBIS 16% | 3=ITBIS 0% | 4=Exento | 0=No facturable',
  indicador_bien_servicio TINYINT NOT NULL DEFAULT 2
    COMMENT '1=Bien | 2=Servicio',
  unidad_medida VARCHAR(10) NOT NULL DEFAULT '43'
    COMMENT 'Codigo DGII de unidad de medida (id del catalogo unidades_medida; 43 = Unidad)',
  PRIMARY KEY (id),
  KEY idx_gasto_id (gasto_id),
  KEY idx_gasto_items_product (product_id),
  CONSTRAINT gasto_items_ibfk_1 FOREIGN KEY (gasto_id) REFERENCES gastos (id) ON DELETE CASCADE,
  CONSTRAINT gasto_items_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11) Inventario: Ajustes + libro de movimientos (ledger). Requiere warehouses y
--     products (secciones 2b/2c).
--     inventory_adjustments = el documento (cabecera: motivo, nota, totales).
--     inventory_movements   = el ledger Y las lineas del ajuste; cantidad CON
--     signo y foto del saldo antes/despues. El saldo sigue siendo products.stock.
--     Un ajuste no se edita ni se borra: se anula con un ajuste inverso (anula_a_id).
--     Ver db/migrations/022_add_inventory_movements.sql (contexto y decisiones).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS inventory_adjustments (
  id            INT(11)      NOT NULL AUTO_INCREMENT,
  codigo        VARCHAR(20)  NOT NULL
                  COMMENT 'Consecutivo visible: AJ-000001',
  fecha         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                  COMMENT 'Siempre el momento de captura (no hay retroactivos)',
  motivo        VARCHAR(20)  NOT NULL
                  COMMENT 'CONTEO_FISICO | MERMA | DANO | ROBO | DEVOLUCION | ERROR_CAPTURA | ANULACION | OTRO',
  nota          VARCHAR(500) NULL
                  COMMENT 'Detalle libre: "conteo del 03/09, pasillo 4"',
  warehouse_id  INT(11)      NOT NULL,
  user_id       INT(11)      NULL
                  COMMENT 'Referencia a gratex_master.users.id (sin FK cross-DB)',
  total_lineas  INT(11)         NOT NULL DEFAULT 0,
  total_valor   DECIMAL(18,2)   NOT NULL DEFAULT 0.00
                  COMMENT 'Suma con signo de valor_movimiento: el "Total RD$" de la pantalla',
  anula_a_id    INT(11)      NULL
                  COMMENT 'Este ajuste es la anulacion de aquel',
  anulado_por_id INT(11)     NULL
                  COMMENT 'Ajuste que anulo a este (se llena al anular)',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_codigo (codigo),
  KEY idx_fecha (fecha),
  KEY idx_motivo (motivo),
  KEY idx_warehouse (warehouse_id),
  CONSTRAINT inv_adj_warehouse_fk FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT inv_adj_anula_fk FOREIGN KEY (anula_a_id) REFERENCES inventory_adjustments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_movements (
  id            INT(11)      NOT NULL AUTO_INCREMENT,
  product_id    INT(11)      NOT NULL,
  warehouse_id  INT(11)      NOT NULL,
  tipo_movimiento VARCHAR(20) NOT NULL DEFAULT 'AJUSTE'
                  COMMENT 'AJUSTE hoy. Manana: VENTA | COMPRA | DEVOLUCION | TRASLADO',
  referencia_tipo VARCHAR(20) NULL
                  COMMENT 'ajuste | factura | gasto',
  referencia_id INT(11)      NULL,
  cantidad      DECIMAL(15,3) NOT NULL
                  COMMENT 'Con signo: positivo suma al stock, negativo resta',
  cantidad_anterior DECIMAL(15,3) NOT NULL,
  cantidad_nueva    DECIMAL(15,3) NOT NULL,
  costo_unitario DECIMAL(18,2) NOT NULL DEFAULT 0.00
                  COMMENT 'Costo con que se valoriza el movimiento (NO cambia products.costo)',
  valor_movimiento DECIMAL(18,2) NOT NULL DEFAULT 0.00
                  COMMENT 'cantidad * costo_unitario, con signo',
  user_id       INT(11)      NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_producto_fecha (product_id, created_at)
                  COMMENT 'Kardex de un producto en orden cronologico',
  KEY idx_referencia (referencia_tipo, referencia_id),
  KEY idx_tipo (tipo_movimiento),
  CONSTRAINT inv_mov_product_fk FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT inv_mov_warehouse_fk FOREIGN KEY (warehouse_id) REFERENCES warehouses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12) Directorio de proveedores (los gastos guardan el proveedor inline; esta
--     tabla es el catalogo para autocompletar/gestionar). El conteo de compras
--     se deriva uniendo gastos por rnc_proveedor.
--     Ver db/migrations/013_add_proveedores.sql.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS proveedores (
  id INT(11) NOT NULL AUTO_INCREMENT,
  rnc VARCHAR(11) NULL,
  nombre VARCHAR(150) NOT NULL,
  contacto VARCHAR(100) NULL,
  telefono VARCHAR(20) NULL,
  correo VARCHAR(100) NULL,
  direccion VARCHAR(150) NULL,
  notas VARCHAR(255) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_rnc (rnc),
  KEY idx_activo (activo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Tabla: Unidades de Medida (basado en Unidades.xml - DGII)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `unidades_medida` (
  `id` TINYINT UNSIGNED NOT NULL,
  `codigo` VARCHAR(10) NOT NULL COMMENT 'Código abreviado de la unidad',
  `descripcion` VARCHAR(100) NOT NULL COMMENT 'Descripción completa de la unidad',
  `activo` BOOLEAN NOT NULL DEFAULT TRUE,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_codigo` (`codigo`),
  INDEX `idx_descripcion` (`descripcion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Unidades de medida para facturación electrónica DGII';

-- =============================================================================
-- Insertar todas las unidades de medida (1-62)
-- =============================================================================

INSERT INTO `unidades_medida` (`id`, `codigo`, `descripcion`) VALUES
(1, 'BARR', 'Barril'),
(2, 'BOL', 'Bolsa'),
(3, 'BOT', 'Bote'),
(4, 'BULTO', 'Bultos'),
(5, 'BOTELLA', 'Botella'),
(6, 'CAJ', 'Caja/Cajón'),
(7, 'CAJETILLA', 'Cajetilla'),
(8, 'CM', 'Centímetro'),
(9, 'CIL', 'Cilindro'),
(10, 'CONJ', 'Conjunto'),
(11, 'CONT', 'Contenedor'),
(12, 'DÍA', 'Día'),
(13, 'DOC', 'Docena'),
(14, 'FARD', 'Fardo'),
(15, 'GL', 'Galones'),
(16, 'GRAD', 'Grado'),
(17, 'GR', 'Gramo'),
(18, 'GRAN', 'Granel'),
(19, 'HOR', 'Hora'),
(20, 'HUAC', 'Huacal'),
(21, 'KG', 'Kilogramo'),
(22, 'kWh', 'Kilovatio Hora'),
(23, 'LB', 'Libra'),
(24, 'LITRO', 'Litro'),
(25, 'LOT', 'Lote'),
(26, 'M', 'Metro'),
(27, 'M2', 'Metro Cuadrado'),
(28, 'M3', 'Metro Cúbico'),
(29, 'MMBTU', 'Millones de Unidades Térmicas'),
(30, 'MIN', 'Minuto'),
(31, 'PAQ', 'Paquete'),
(32, 'PAR', 'Par'),
(33, 'PIE', 'Pie'),
(34, 'PZA', 'Pieza'),
(35, 'ROL', 'Rollo'),
(36, 'SOBR', 'Sobre'),
(37, 'SEG', 'Segundo'),
(38, 'TANQUE', 'Tanque'),
(39, 'TONE', 'Tonelada'),
(40, 'TUB', 'Tubo'),
(41, 'YD', 'Yarda'),
(42, 'YD2', 'Yarda cuadrada'),
(43, 'UND', 'Unidad'),
(44, 'EA', 'Elemento'),
(45, 'MILLAR', 'Millar'),
(46, 'SAC', 'Saco'),
(47, 'LAT', 'Lata'),
(48, 'DIS', 'Display'),
(49, 'BID', 'Bidón'),
(50, 'RAC', 'Ración'),
(51, 'Q', 'Quintal'),
(52, 'GRT', 'Toneladas de registro bruto'),
(53, 'P2', 'Pie Cuadrado'),
(54, 'PAX', 'Pasajero'),
(55, 'PULG', 'Pulgadas'),
(56, 'STAY', 'Parqueo Barcos En Muelle'),
(57, 'BDJ', 'Bandeja'),
(58, 'HA', 'Hectárea'),
(59, 'ML', 'Mililitro'),
(60, 'MG', 'Miligramo'),
(61, 'OZ', 'Onzas'),
(62, 'OZT', 'Onzas Troy')
ON DUPLICATE KEY UPDATE
  `codigo` = VALUES(`codigo`),
  `descripcion` = VALUES(`descripcion`);

-- =============================================================================
-- Consultas útiles:
-- =============================================================================

-- Ver todas las unidades activas:
-- SELECT * FROM unidades_medida WHERE activo = TRUE ORDER BY id;

-- Buscar por código:
-- SELECT * FROM unidades_medida WHERE codigo = 'KG';

-- Buscar por descripción (LIKE):
-- SELECT * FROM unidades_medida WHERE descripcion LIKE '%metro%';

-- =============================================================================
-- roles / role_permissions — RBAC (FALLBACK single-tenant).
-- En modo multi-tenant los roles viven en el MASTER (gratex_master). Estas
-- tablas solo se usan cuando MULTI_TENANT_ENABLED=false (todo en una DB).
-- tenant_id = 0 = el unico tenant logico del modo single-tenant.
-- =============================================================================
CREATE TABLE IF NOT EXISTS roles (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  tenant_id   INT          NOT NULL DEFAULT 0,
  name        VARCHAR(40)  NOT NULL,
  description VARCHAR(150) NULL,
  is_system   TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_role_tenant_name (tenant_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  role_id    INT         NOT NULL,
  permission VARCHAR(60) NOT NULL,
  UNIQUE KEY uq_role_perm (role_id, permission),
  CONSTRAINT fk_rp_role_t FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO roles (tenant_id, name, description, is_system)
SELECT 0, 'admin', 'Acceso total', 1
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE tenant_id = 0 AND name = 'admin');
INSERT INTO roles (tenant_id, name, description, is_system)
SELECT 0, 'user', 'Operacion (sin administracion)', 1
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE tenant_id = 0 AND name = 'user');

INSERT INTO role_permissions (role_id, permission)
SELECT r.id, '*' FROM roles r
WHERE r.tenant_id = 0 AND r.name = 'admin'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission = '*');

INSERT INTO role_permissions (role_id, permission)
SELECT r.id, p.perm
FROM roles r
JOIN (
  SELECT 'facturas' AS perm UNION ALL SELECT 'facturas-simples'
  UNION ALL SELECT 'gastos' UNION ALL SELECT 'clients'
  UNION ALL SELECT 'products' UNION ALL SELECT 'proveedores'
  UNION ALL SELECT 'cotizaciones' UNION ALL SELECT 'aprobaciones'
  UNION ALL SELECT 'reportes' UNION ALL SELECT 'ncf' UNION ALL SELECT 'unidades'
  UNION ALL SELECT 'categories' UNION ALL SELECT 'warehouses'
) p
WHERE r.tenant_id = 0 AND r.name = 'user'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission = p.perm);

-- =============================================================================
-- audit_logs — bitacora de auditoria (FALLBACK single-tenant).
-- En multi-tenant esta tabla vive en el MASTER (db/master_migrations/006). Aqui
-- solo se usa cuando MULTI_TENANT_ENABLED=false (todo en una DB). tenant_id=0 =
-- el unico tenant logico. Escritura via src/AuditLogger.php (tolerante a fallos);
-- old_values/new_values son JSON redactado (sin passwords/secrets/tokens).
-- =============================================================================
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
-- 13) POS (migracion 030, docs/specs/pos.md §9.3): cajas, empleados con PIN,
--     sesiones, turnos con cierre a ciegas, dinero del turno y codigos de
--     barras. Al final: pos_caja_movimientos referencia facturas y
--     product_barcodes referencia products.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pos_cajas (
  id          INT(11)      NOT NULL AUTO_INCREMENT,
  nombre      VARCHAR(60)  NOT NULL,
  activa      TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_pos_caja_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Caja por defecto de la empresa: solo si no tiene ninguna (migracion 041). Una caja se
-- renombra y se desactiva pero no se borra, asi que no reaparece despues de un cambio.
INSERT INTO pos_cajas (nombre)
SELECT 'Caja 1' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM pos_cajas);

CREATE TABLE IF NOT EXISTS pos_empleados (
  id               INT(11)      NOT NULL AUTO_INCREMENT,
  nombre           VARCHAR(80)  NOT NULL,
  rol              VARCHAR(12)  NOT NULL DEFAULT 'cajero' COMMENT 'cajero | supervisor',
  -- Migracion 040: un empleado puede ser un usuario de FiscalPoint (user_id) y
  -- tener el PIN pendiente (pin_hmac NULL) hasta que el propio usuario lo cree.
  user_id          INT(11)      NULL DEFAULT NULL COMMENT 'users.id del master: el empleado es un usuario de FiscalPoint (sin FK, otra base). NULL = creado a mano',
  pin_hmac         CHAR(64)     NULL DEFAULT NULL COMMENT 'HMAC-SHA256(pin, POS_PIN_PEPPER + tenant). NULL = el usuario de FiscalPoint todavia no creo su PIN',
  pin_generado_at  DATETIME     NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Cuando se fijo el PIN actual. NULL = PIN pendiente',
  pin_choques      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'PIN elegidos que ya usaba otro empleado, dentro de la ventana de pin_choque_at',
  pin_choque_at    DATETIME     NULL DEFAULT NULL COMMENT 'Ultimo PIN elegido que ya estaba en uso; inicia la ventana del limite',
  activo           TINYINT(1)   NOT NULL DEFAULT 1,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_pos_empleado_pin (pin_hmac),
  UNIQUE KEY uk_pos_empleado_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_sesiones (
  id           INT(11)   NOT NULL AUTO_INCREMENT,
  empleado_id  INT(11)   NOT NULL,
  equipo_id    INT(11)   NOT NULL COMMENT 'pos_equipos.id del master (sin FK entre bases)',
  token_hash   CHAR(64)  NOT NULL,
  created_at   DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo_uso   DATETIME  NULL,
  cerrada_at   DATETIME  NULL COMMENT 'Bloqueo, salida, cambio de empleado o equipo revocado',
  PRIMARY KEY (id),
  UNIQUE KEY uk_pos_sesion_token (token_hash),
  KEY idx_pos_sesion_empleado (empleado_id),
  CONSTRAINT fk_pos_sesion_empleado FOREIGN KEY (empleado_id) REFERENCES pos_empleados (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_turnos (
  id                 INT(11)        NOT NULL AUTO_INCREMENT,
  caja_id            INT(11)        NOT NULL,
  empleado_id        INT(11)        NOT NULL,
  abierto_at         DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fondo_inicial      DECIMAL(18,2)  NOT NULL DEFAULT 0.00,
  abierto            TINYINT(1)     NULL DEFAULT 1
                       COMMENT '1 = abierto; NULL = cerrado. Con los UNIQUE: un abierto por caja y uno por empleado',
  cerrado_at         DATETIME       NULL,
  cerrado_por        INT(11)        NULL COMMENT 'Empleado que conto: el del turno o un supervisor (turno ajeno)',
  conteo_json        TEXT           NULL COMMENT 'Conteo a ciegas por denominacion: {"2000":1,"1000":3,...,"otros":12.50}',
  efectivo_contado   DECIMAL(18,2)  NULL,
  efectivo_esperado  DECIMAL(18,2)  NULL COMMENT 'fondo + ventas en efectivo - devoluciones en efectivo',
  diferencia         DECIMAL(18,2)  NULL COMMENT 'contado - esperado: + sobra, - falta',
  totales_json       TEXT           NULL COMMENT 'Foto del reporte de cierre (por forma de pago, devoluciones, autorizaciones)',
  nota               VARCHAR(255)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_pos_turno_caja_abierto (caja_id, abierto),
  UNIQUE KEY uk_pos_turno_empleado_abierto (empleado_id, abierto),
  KEY idx_pos_turno_abierto_at (abierto_at),
  CONSTRAINT fk_pos_turno_caja     FOREIGN KEY (caja_id)     REFERENCES pos_cajas (id),
  CONSTRAINT fk_pos_turno_empleado FOREIGN KEY (empleado_id) REFERENCES pos_empleados (id),
  CONSTRAINT fk_pos_turno_cerro    FOREIGN KEY (cerrado_por) REFERENCES pos_empleados (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_caja_movimientos (
  id              INT(11)        NOT NULL AUTO_INCREMENT,
  turno_id        INT(11)        NOT NULL,
  factura_id      INT(11)        NULL,
  tipo            VARCHAR(12)    NOT NULL COMMENT 'VENTA | DEVOLUCION (luego RETIRO | ENTRADA | ABONO)',
  forma_pago      TINYINT        NOT NULL COMMENT 'Codigo DGII: 1 efectivo, 2 cheque/transferencia/deposito, 3 tarjeta',
  monto           DECIMAL(18,2)  NOT NULL COMMENT 'Positivo; el tipo dice si entra o sale',
  monto_recibido  DECIMAL(18,2)  NULL COMMENT 'Efectivo: con cuanto pago el cliente',
  devuelta        DECIMAL(18,2)  NULL,
  iniciada_at     DATETIME       NULL COMMENT 'Primer articulo de la venta: para medir el tiempo por venta',
  created_at      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pos_mov_turno (turno_id),
  KEY idx_pos_mov_factura (factura_id),
  CONSTRAINT fk_pos_mov_turno   FOREIGN KEY (turno_id)   REFERENCES pos_turnos (id),
  CONSTRAINT fk_pos_mov_factura FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_barcodes (
  id          INT(11)      NOT NULL AUTO_INCREMENT,
  product_id  INT(11)      NOT NULL,
  codigo      VARCHAR(64)  NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_product_barcode (codigo),
  KEY idx_product_barcode_product (product_id),
  CONSTRAINT fk_product_barcode_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8) Cobros (cuentas por cobrar por cliente). Van al final: todas cuelgan de
--    clients (que se crea primero) y entre si (cobro_pagos y cobro_recordatorios
--    despues de cobros). Nada se borra: un cobro se CANCELA (cancelado_at), un
--    pago se ANULA (anulado_at) y por eso las FK hacia cobros son RESTRICT; un
--    cliente con cobros no se puede borrar (cobros_client_fk RESTRICT), pero su
--    configuracion si cae con el (cobro_config_client_fk CASCADE). El estado
--    (Pendiente, Pagado, Vencido, Parcial, Cancelado) no se guarda: se deriva.
--    monto_pagado es una cache que el modelo recalcula desde los pagos vigentes
--    en la misma transaccion. Ver db/migrations/038_cobros.sql y
--    docs/modules/cobros.md.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS cobro_config (
  client_id        INT(11)          NOT NULL,
  monto_mensual    DECIMAL(12,2)    NOT NULL COMMENT 'Monto del cobro de cada mes (DOP)',
  dia_vencimiento  TINYINT UNSIGNED NOT NULL COMMENT 'Dia del mes en que vence (1-31); en un mes mas corto, el ultimo dia',
  descripcion      VARCHAR(150)     NULL COMMENT 'Concepto de cada cobro mensual',
  activo           TINYINT(1)       NOT NULL DEFAULT 1 COMMENT '1 = al pagarse un cobro se genera el del mes siguiente',
  user_id          INT(11)          NULL COMMENT 'master users.id del ultimo cambio (sin FK cross-DB)',
  created_at       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME         NULL DEFAULT NULL,
  PRIMARY KEY (client_id),
  CONSTRAINT cobro_config_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE CASCADE,
  CONSTRAINT cobro_config_monto_ck CHECK (monto_mensual > 0),
  CONSTRAINT cobro_config_dia_ck CHECK (dia_vencimiento BETWEEN 1 AND 31)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cobros (
  id                    INT(11)       NOT NULL AUTO_INCREMENT,
  client_id             INT(11)       NOT NULL,
  periodo               CHAR(7)       NOT NULL COMMENT 'Mes del cobro, AAAA-MM',
  descripcion           VARCHAR(150)  NULL,
  monto                 DECIMAL(12,2) NOT NULL COMMENT 'Monto original de ESTE cobro (DOP)',
  monto_pagado          DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Suma de los pagos vigentes (cache recalculada en cada pago)',
  fecha_vencimiento     DATE          NOT NULL,
  cancelado_at          DATETIME      NULL DEFAULT NULL COMMENT 'NULL = activo; un cobro nunca se borra',
  motivo_cancelacion    VARCHAR(255)  NULL,
  generado_de_cobro_id  INT(11)       NULL COMMENT 'Cobro cuyo pago genero este (NULL = creado a mano)',
  user_id               INT(11)       NULL COMMENT 'master users.id que lo creo o lo genero con su pago (sin FK cross-DB)',
  created_at            DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME      NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cobros_cliente_periodo (client_id, periodo),
  KEY idx_cobros_vencimiento (fecha_vencimiento),
  KEY idx_cobros_origen (generado_de_cobro_id),
  CONSTRAINT cobros_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE RESTRICT,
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
  user_id           INT(11)       NULL COMMENT 'master users.id que lo registro (sin FK cross-DB)',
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
  user_id     INT(11)      NULL COMMENT 'master users.id que lo registro (sin FK cross-DB)',
  user_name   VARCHAR(100) NULL COMMENT 'Nombre guardado de quien lo registro',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_cobro_recordatorios_cobro (cobro_id, fecha_hora),
  CONSTRAINT cobro_recordatorios_cobro_fk FOREIGN KEY (cobro_id) REFERENCES cobros (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Cuentas por cobrar y por pagar (migracion 046). Una cuenta por documento a
-- credito; las sincroniza la API al abrir la pantalla (docs/modules/cuentas.md).
-- ----------------------------------------------------------------------------
-- La fecha desde la que la empresa lleva sus cuentas: una sola fila (id = 1).
CREATE TABLE IF NOT EXISTS cuentas_config (
  id TINYINT UNSIGNED NOT NULL,
  fecha_arranque DATE NOT NULL,
  user_id INT(11) NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- clave_compra es 'RNC|NCF' (una compra por dos puertas sale una vez) y queda NULL en una cuenta anulada.
CREATE TABLE IF NOT EXISTS cuentas (
  id INT(11) NOT NULL AUTO_INCREMENT,
  tipo ENUM('cobrar','pagar') NOT NULL,
  origen ENUM('factura','gasto','recibido','saldo') NOT NULL,
  factura_id INT(11) NULL,
  gasto_id INT(11) NULL,
  recibido_id INT(11) NULL,
  clave_compra VARCHAR(40) NULL,
  client_id INT(11) NULL,
  tercero_nombre VARCHAR(255) NOT NULL,
  tercero_rnc VARCHAR(20) NULL,
  documento VARCHAR(40) NOT NULL,
  tipo_documento VARCHAR(10) NOT NULL,
  fecha DATE NOT NULL,
  fecha_vencimiento DATE NOT NULL,
  monto DECIMAL(18,2) NOT NULL,
  abonado DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  aviso VARCHAR(255) NULL,
  anulada_at DATETIME NULL,
  anulada_motivo VARCHAR(255) NULL,
  idempotency_key CHAR(36) NULL,
  user_id INT(11) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cuentas_factura (factura_id),
  UNIQUE KEY uk_cuentas_gasto (gasto_id),
  UNIQUE KEY uk_cuentas_recibido (recibido_id),
  UNIQUE KEY uk_cuentas_clave (clave_compra),
  UNIQUE KEY uk_cuentas_idem (idempotency_key),
  KEY idx_cuentas_lista (tipo, anulada_at, fecha_vencimiento),
  KEY idx_cuentas_client (client_id),
  CONSTRAINT cuentas_factura_fk FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE SET NULL,
  CONSTRAINT cuentas_gasto_fk FOREIGN KEY (gasto_id) REFERENCES gastos (id) ON DELETE SET NULL,
  CONSTRAINT cuentas_recibido_fk FOREIGN KEY (recibido_id) REFERENCES ecf_recibidos (id) ON DELETE SET NULL,
  CONSTRAINT cuentas_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Un abono no se edita ni se borra: se anula. nota_ref ('factura:{id}' o 'recibido:{id}') es la nota de credito aplicada.
CREATE TABLE IF NOT EXISTS cuenta_abonos (
  id INT(11) NOT NULL AUTO_INCREMENT,
  cuenta_id INT(11) NOT NULL,
  monto DECIMAL(18,2) NOT NULL,
  fecha DATE NOT NULL,
  metodo ENUM('efectivo','transferencia','cheque','tarjeta','retencion','nota_credito') NOT NULL,
  observaciones VARCHAR(255) NULL,
  automatico TINYINT(1) NOT NULL DEFAULT 0,
  nota_ref VARCHAR(40) NULL,
  nota_ncf VARCHAR(19) NULL,
  idempotency_key CHAR(36) NULL,
  anulado_at DATETIME NULL,
  motivo_anulacion VARCHAR(255) NULL,
  anulado_por INT(11) NULL,
  user_id INT(11) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_abono_idem (idempotency_key),
  UNIQUE KEY uk_abono_nota (nota_ref),
  KEY idx_abono_cuenta (cuenta_id, anulado_at),
  CONSTRAINT abono_cuenta_fk FOREIGN KEY (cuenta_id) REFERENCES cuentas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
