-- ============================================================================
-- 046_cuentas.sql — Cuentas por cobrar y por pagar (una cuenta por documento) y
-- la condicion de pago de las compras.
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos la reciben via db/tenant_schema.sql (mismas tablas y columnas).
--
-- POR QUE:
--   Cada factura y cada compra a credito pasa a tener saldo, vencimiento, abonos
--   y estado (pantallas "Por cobrar" y "Por pagar"). La API crea y pone al dia
--   las cuentas al abrir la pantalla; emitir facturas no cambia.
--   Diseno: docs/specs/cuentas-por-cobrar-pagar.md
--
-- QUE HACE:
--   1) Crea tres tablas, solo si faltan y solo si facturas, gastos,
--      ecf_recibidos y clients son InnoDB con su id legible (las claves foraneas
--      lo exigen): cuentas_config (la fecha de arranque), cuentas y
--      cuenta_abonos. cuentas copia el tipo exacto de esos cuatro id.
--   2) Agrega a gastos tipo_pago y fecha_limite_pago (la condicion de la compra)
--      y a ecf_recibidos tipo_pago, fecha_limite_pago, ncf_modificado y
--      monto_neto (lo que la app lee del XML una sola vez). Cada columna solo si
--      falta. Las compras que ya estan quedan de contado.
--   No toca ningun dato que ya exista.
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) es UNA fila: base, tablas = 3,
--   columnas = 6 y todo_ok = SI. Si todo_ok sale NO falta algo (una tabla que no
--   es InnoDB, o un id que no se pudo leer): para y avisa.
--
-- SI SALE "#1049 Unknown database 'ALTO_elige_la_base_...'" (o "#1109 Unknown
-- table '...' in information_schema"): phpMyAdmin estaba parado en otra base.
-- NO se cambio nada. Haz clic en el nombre de la base correcta en el panel
-- IZQUIERDO, abre la pestana SQL de nuevo, pega todo y ejecuta.
-- "#1146 Table '...facturas' doesn't exist": la base seleccionada no es la de
-- una empresa. Tampoco se cambio nada; elige la correcta.
--
-- ORDEN: SI es puerta de despliegue: registrar una compra nombra
-- gastos.tipo_pago, asi que se corre en TODAS las bases de empresa ANTES de
-- subir la API (y la 029 en el master).
--
-- Se puede correr dos veces: lo que ya esta ejecuta DO 0.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 0) La base del tenant: la que esta seleccionada en phpMyAdmin.
-- ----------------------------------------------------------------------------
SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la correcta. Si no lo es, esta
-- sentencia falla con un nombre de tabla que dice que hacer, ANTES de tocar
-- nada. No consulta information_schema: phpMyAdmin no cambia de base aqui.
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.facturas LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

-- ----------------------------------------------------------------------------
-- 1) Lo que hay hoy (solo lectura).
-- ----------------------------------------------------------------------------
-- 1a) Tipo exacto de los id referenciados (signo incluido). NULL = no se pudo
--     leer: entonces no se crea ninguna tabla.
SET @tipo_factura_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'facturas' AND COLUMN_NAME = 'id'
);
SET @tipo_gasto_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'id'
);
SET @tipo_recibido_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME = 'id'
);
SET @tipo_client_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clients' AND COLUMN_NAME = 'id'
);

-- 1b) Motor: las cuatro tablas referenciadas deben ser InnoDB (4 de 4).
SET @motor_innodb := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME IN ('facturas', 'gastos', 'ecf_recibidos', 'clients')
    AND ENGINE = 'InnoDB'
);

-- 1c) Las tablas nuevas que ya existen.
SET @has_config := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cuentas_config'
);
SET @has_cuentas := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cuentas'
);
SET @has_abonos := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cuenta_abonos'
);

-- ----------------------------------------------------------------------------
-- 2) Las tres tablas. Todo nombre de tabla lleva la base (`', @db, '`.tabla),
--    tambien en los REFERENCES.
-- ----------------------------------------------------------------------------
SET @puede_crear := (@motor_innodb = 4 AND @tipo_factura_id IS NOT NULL AND @tipo_gasto_id IS NOT NULL
                     AND @tipo_recibido_id IS NOT NULL AND @tipo_client_id IS NOT NULL);

SET @crear_config := (@has_config = 0 AND @puede_crear = 1);
SET @sql_config := IF(@crear_config = 1,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.cuentas_config (',
      'id TINYINT UNSIGNED NOT NULL, ',
      'fecha_arranque DATE NOT NULL, ',
      'user_id INT(11) NULL, ',
      'updated_at DATETIME NOT NULL, ',
      'PRIMARY KEY (id)',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_046_config FROM @sql_config;
EXECUTE s_046_config;
DEALLOCATE PREPARE s_046_config;

SET @crear_cuentas := (@has_cuentas = 0 AND @puede_crear = 1);
SET @sql_cuentas := IF(@crear_cuentas = 1,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.cuentas (',
      'id INT(11) NOT NULL AUTO_INCREMENT, ',
      'tipo ENUM(''cobrar'',''pagar'') NOT NULL, ',
      'origen ENUM(''factura'',''gasto'',''recibido'',''saldo'') NOT NULL, ',
      'factura_id ', @tipo_factura_id, ' NULL, ',
      'gasto_id ', @tipo_gasto_id, ' NULL, ',
      'recibido_id ', @tipo_recibido_id, ' NULL, ',
      'clave_compra VARCHAR(40) NULL, ',
      'client_id ', @tipo_client_id, ' NULL, ',
      'tercero_nombre VARCHAR(255) NOT NULL, ',
      'tercero_rnc VARCHAR(20) NULL, ',
      'documento VARCHAR(40) NOT NULL, ',
      'tipo_documento VARCHAR(10) NOT NULL, ',
      'fecha DATE NOT NULL, ',
      'fecha_vencimiento DATE NOT NULL, ',
      'monto DECIMAL(18,2) NOT NULL, ',
      'abonado DECIMAL(18,2) NOT NULL DEFAULT 0.00, ',
      'aviso VARCHAR(255) NULL, ',
      'anulada_at DATETIME NULL, ',
      'anulada_motivo VARCHAR(255) NULL, ',
      'idempotency_key CHAR(36) NULL, ',
      'user_id INT(11) NULL, ',
      'created_at DATETIME NOT NULL, ',
      'updated_at DATETIME NOT NULL, ',
      'PRIMARY KEY (id), ',
      'UNIQUE KEY uk_cuentas_factura (factura_id), ',
      'UNIQUE KEY uk_cuentas_gasto (gasto_id), ',
      'UNIQUE KEY uk_cuentas_recibido (recibido_id), ',
      'UNIQUE KEY uk_cuentas_clave (clave_compra), ',
      'UNIQUE KEY uk_cuentas_idem (idempotency_key), ',
      'KEY idx_cuentas_lista (tipo, anulada_at, fecha_vencimiento), ',
      'KEY idx_cuentas_client (client_id), ',
      'CONSTRAINT cuentas_factura_fk FOREIGN KEY (factura_id) REFERENCES `', @db, '`.facturas (id) ON DELETE SET NULL, ',
      'CONSTRAINT cuentas_gasto_fk FOREIGN KEY (gasto_id) REFERENCES `', @db, '`.gastos (id) ON DELETE SET NULL, ',
      'CONSTRAINT cuentas_recibido_fk FOREIGN KEY (recibido_id) REFERENCES `', @db, '`.ecf_recibidos (id) ON DELETE SET NULL, ',
      'CONSTRAINT cuentas_client_fk FOREIGN KEY (client_id) REFERENCES `', @db, '`.clients (id) ON DELETE SET NULL',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_046_cuentas FROM @sql_cuentas;
EXECUTE s_046_cuentas;
DEALLOCATE PREPARE s_046_cuentas;

SET @crear_abonos := (@has_abonos = 0 AND @puede_crear = 1);
SET @sql_abonos := IF(@crear_abonos = 1,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.cuenta_abonos (',
      'id INT(11) NOT NULL AUTO_INCREMENT, ',
      'cuenta_id INT(11) NOT NULL, ',
      'monto DECIMAL(18,2) NOT NULL, ',
      'fecha DATE NOT NULL, ',
      'metodo ENUM(''efectivo'',''transferencia'',''cheque'',''tarjeta'',''retencion'',''nota_credito'') NOT NULL, ',
      'observaciones VARCHAR(255) NULL, ',
      'automatico TINYINT(1) NOT NULL DEFAULT 0, ',
      'nota_ref VARCHAR(40) NULL, ',
      'nota_ncf VARCHAR(19) NULL, ',
      'idempotency_key CHAR(36) NULL, ',
      'anulado_at DATETIME NULL, ',
      'motivo_anulacion VARCHAR(255) NULL, ',
      'anulado_por INT(11) NULL, ',
      'user_id INT(11) NULL, ',
      'created_at DATETIME NOT NULL, ',
      'PRIMARY KEY (id), ',
      'UNIQUE KEY uk_abono_idem (idempotency_key), ',
      'UNIQUE KEY uk_abono_nota (nota_ref), ',
      'KEY idx_abono_cuenta (cuenta_id, anulado_at), ',
      'CONSTRAINT abono_cuenta_fk FOREIGN KEY (cuenta_id) REFERENCES `', @db, '`.cuentas (id)',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_046_abonos FROM @sql_abonos;
EXECUTE s_046_abonos;
DEALLOCATE PREPARE s_046_abonos;

-- ----------------------------------------------------------------------------
-- 3) La condicion de pago: una columna por sentencia, solo si falta.
-- ----------------------------------------------------------------------------
SET @falta_gasto_tipo := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'tipo_pago');
SET @sql_gasto_tipo := IF(@falta_gasto_tipo = 1,
  CONCAT('ALTER TABLE `', @db, '`.gastos ADD COLUMN tipo_pago TINYINT NOT NULL DEFAULT 1 COMMENT ''1=Contado 2=Credito (condicion de la compra)'''),
  'DO 0');
PREPARE s_046_gasto_tipo FROM @sql_gasto_tipo;
EXECUTE s_046_gasto_tipo;
DEALLOCATE PREPARE s_046_gasto_tipo;

SET @falta_gasto_limite := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'fecha_limite_pago');
SET @sql_gasto_limite := IF(@falta_gasto_limite = 1,
  CONCAT('ALTER TABLE `', @db, '`.gastos ADD COLUMN fecha_limite_pago DATE NULL COMMENT ''Vencimiento de una compra a credito'''),
  'DO 0');
PREPARE s_046_gasto_limite FROM @sql_gasto_limite;
EXECUTE s_046_gasto_limite;
DEALLOCATE PREPARE s_046_gasto_limite;

SET @falta_rec_tipo := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME = 'tipo_pago');
SET @sql_rec_tipo := IF(@falta_rec_tipo = 1,
  CONCAT('ALTER TABLE `', @db, '`.ecf_recibidos ADD COLUMN tipo_pago TINYINT NULL COMMENT ''TipoPago del XML: NULL = sin leer, 0 = sin TipoPago'''),
  'DO 0');
PREPARE s_046_rec_tipo FROM @sql_rec_tipo;
EXECUTE s_046_rec_tipo;
DEALLOCATE PREPARE s_046_rec_tipo;

SET @falta_rec_limite := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME = 'fecha_limite_pago');
SET @sql_rec_limite := IF(@falta_rec_limite = 1,
  CONCAT('ALTER TABLE `', @db, '`.ecf_recibidos ADD COLUMN fecha_limite_pago DATE NULL'),
  'DO 0');
PREPARE s_046_rec_limite FROM @sql_rec_limite;
EXECUTE s_046_rec_limite;
DEALLOCATE PREPARE s_046_rec_limite;

SET @falta_rec_ncf := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME = 'ncf_modificado');
SET @sql_rec_ncf := IF(@falta_rec_ncf = 1,
  CONCAT('ALTER TABLE `', @db, '`.ecf_recibidos ADD COLUMN ncf_modificado VARCHAR(19) NULL'),
  'DO 0');
PREPARE s_046_rec_ncf FROM @sql_rec_ncf;
EXECUTE s_046_rec_ncf;
DEALLOCATE PREPARE s_046_rec_ncf;

SET @falta_rec_neto := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME = 'monto_neto');
SET @sql_rec_neto := IF(@falta_rec_neto = 1,
  CONCAT('ALTER TABLE `', @db, '`.ecf_recibidos ADD COLUMN monto_neto DECIMAL(18,2) NULL COMMENT ''MontoTotal menos las retenciones del XML'''),
  'DO 0');
PREPARE s_046_rec_neto FROM @sql_rec_neto;
EXECUTE s_046_rec_neto;
DEALLOCATE PREPARE s_046_rec_neto;

-- ----------------------------------------------------------------------------
-- 4) Resultado: lo que quedo, leido de information_schema. Las consultas van
--    en variables y el SELECT de nivel superior es el ultimo, porque leer
--    information_schema cambia la base actual de phpMyAdmin.
-- ----------------------------------------------------------------------------
SET @tablas := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME IN ('cuentas_config', 'cuentas', 'cuenta_abonos')
);
SET @columnas := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db
    AND ((TABLE_NAME = 'gastos' AND COLUMN_NAME IN ('tipo_pago', 'fecha_limite_pago'))
      OR (TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME IN ('tipo_pago', 'fecha_limite_pago', 'ncf_modificado', 'monto_neto')))
);

-- Resultado (la ultima consulta, la que muestra phpMyAdmin): una fila.
SELECT @db AS base,
       @tablas AS tablas,
       @columnas AS columnas,
       IF(@tablas = 3 AND @columnas = 6, 'SI', 'NO') AS todo_ok;
