-- ============================================================================
-- 045_factura_ajustes.sql — Tabla factura_ajustes: los cargos y abonos de una
-- factura simple (cargos bancarios, manejo bancario, mano de obra, abono y la
-- retencion de renta).
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos la reciben via db/tenant_schema.sql (misma tabla).
--
-- POR QUE:
--   Las empresas con la hoja de cotizacion "Ferreteria" (hoy Ventura) capturan
--   en la cotizacion un grupo "Cargos y abonos" fuera de las lineas. La factura
--   simple (la que no es e-CF) no tenia donde guardarlo: al Facturar una
--   cotizacion esos montos se perdian. Esta tabla es el equivalente de
--   cotizacion_ajustes (migracion 026): una fila por concepto distinto de cero.
--   facturas.total guarda el Total (Subtotal + cargos + manejo + mano de obra);
--   la retencion y el abono viven solo aqui y no cambian ese total.
--   Diseno: docs/superpowers/specs/2026-12-18-factura-simple-cargos-abonos-design.md
--
-- QUE HACE:
--   Crea la tabla factura_ajustes, solo si falta y solo si facturas es InnoDB
--   con su id legible (o se crea completa, o no se crea):
--     id          INT(11) AUTO_INCREMENT
--     factura_id  el mismo tipo que facturas.id, NOT NULL
--     concepto    VARCHAR(30) NOT NULL   (cargos_bancarios, manejo_bancario,
--                                         mano_obra, abono o retencion_isr)
--     monto       DECIMAL(18,2) NOT NULL DEFAULT 0.00
--     UNIQUE KEY uk_factura_ajuste (factura_id, concepto)
--     CONSTRAINT factura_ajustes_factura_fk FOREIGN KEY (factura_id)
--       REFERENCES facturas (id) ON DELETE CASCADE
--   No toca ninguna tabla ni dato que ya exista. Las facturas de hoy quedan sin
--   filas = sin cargos ni abonos. Si hiciera falta quitarla:
--     DROP TABLE factura_ajustes;
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) es UNA fila: base, el tipo de
--   facturas.id que copio la tabla, columnas = 4, columnas_del_indice = 2,
--   fk_al_borrar = CASCADE y todo_ok = SI. Si todo_ok sale NO no se creo la
--   tabla (facturas no es InnoDB o no se pudo leer su id): para y avisa.
--
-- SI SALE "#1049 Unknown database 'ALTO_elige_la_base_...'" (o "#1109 Unknown
-- table '...' in information_schema"): phpMyAdmin estaba parado en otra base.
-- NO se cambio nada. Haz clic en el nombre de la base correcta en el panel
-- IZQUIERDO, abre la pestana SQL de nuevo, pega todo y ejecuta.
-- "#1146 Table '...facturas' doesn't exist": la base seleccionada no es la de
-- una empresa. Tampoco se cambio nada; elige la correcta.
--
-- ORDEN: NO es puerta de despliegue (a diferencia de la 027, la 028 y la 030).
-- El codigo nombra factura_ajustes solo para las empresas cuya hoja de
-- cotizacion es "ferreteria"; en las demas nunca se consulta, asi que una base
-- sin la 045 sigue emitiendo y consultando como siempre. En las que si la usan
-- (Ventura) hay que correrla ANTES de subir el API: sin ella, guardar una
-- factura con cargos o abonos falla (la factura no se guarda) y al consultar
-- una factura salen sin ellos. En las demas va por paridad: deja el verificador
-- entero en APLICADA y los esquemas iguales.
--
-- Solo crea una tabla vacia: es segura con el codigo que corre hoy en
-- produccion. Se puede correr dos veces: si la tabla ya esta, su paso ejecuta
-- DO 0.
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
-- 1a) Tipo exacto de facturas.id (signo incluido), para que la FK sea del mismo
--     tipo. NULL = no se pudo leer: entonces no se crea nada.
SET @tipo_factura_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'facturas'
    AND COLUMN_NAME = 'id'
);

-- 1b) Motor: facturas debe ser InnoDB (1 de 1).
SET @motor_innodb := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'facturas'
    AND ENGINE = 'InnoDB'
);

-- 1c) La tabla nueva ya existe (1) o falta (0).
SET @has_factura_ajustes := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'factura_ajustes'
);

-- ----------------------------------------------------------------------------
-- 2) factura_ajustes. Se crea solo si falta y si facturas es InnoDB con su id
--    legible. Todo nombre de tabla lleva la base (`', @db, '`.tabla), tambien en
--    el REFERENCES. El UNIQUE (factura_id, concepto) sirve de indice a la FK,
--    asi que MySQL no crea otro.
-- ----------------------------------------------------------------------------
SET @crear_factura_ajustes := (@has_factura_ajustes = 0 AND @motor_innodb = 1
                               AND @tipo_factura_id IS NOT NULL);
SET @sql_factura_ajustes := IF(@crear_factura_ajustes = 1,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.factura_ajustes (',
      'id INT(11) NOT NULL AUTO_INCREMENT, ',
      'factura_id ', @tipo_factura_id, ' NOT NULL, ',
      'concepto VARCHAR(30) NOT NULL COMMENT ''cargos_bancarios, manejo_bancario, mano_obra, abono o retencion_isr'', ',
      'monto DECIMAL(18,2) NOT NULL DEFAULT 0.00, ',
      'PRIMARY KEY (id), ',
      'UNIQUE KEY uk_factura_ajuste (factura_id, concepto), ',
      'CONSTRAINT factura_ajustes_factura_fk FOREIGN KEY (factura_id) ',
        'REFERENCES `', @db, '`.facturas (id) ON DELETE CASCADE',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_045_factura_ajustes FROM @sql_factura_ajustes;
EXECUTE s_045_factura_ajustes;
DEALLOCATE PREPARE s_045_factura_ajustes;

-- ----------------------------------------------------------------------------
-- 3) Resultado: lo que quedo, leido de information_schema. Las consultas van
--    en variables y el SELECT de nivel superior es el ultimo, porque leer
--    information_schema cambia la base actual de phpMyAdmin.
-- ----------------------------------------------------------------------------
SET @columnas := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'factura_ajustes'
    AND COLUMN_NAME IN ('id', 'factura_id', 'concepto', 'monto')
);
SET @columnas_indice := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'factura_ajustes'
    AND INDEX_NAME = 'uk_factura_ajuste'
    AND NON_UNIQUE = 0
);
SET @regla_fk := (
  SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = @db
    AND TABLE_NAME = 'factura_ajustes'
    AND CONSTRAINT_NAME = 'factura_ajustes_factura_fk'
);

-- Resultado (la ultima consulta, la que muestra phpMyAdmin): una fila.
SELECT @db AS base,
       @tipo_factura_id AS tipo_facturas_id,
       @columnas AS columnas,
       @columnas_indice AS columnas_del_indice,
       @regla_fk AS fk_al_borrar,
       IF(@columnas = 4 AND @columnas_indice = 2 AND @regla_fk = 'CASCADE', 'SI', 'NO') AS todo_ok;
