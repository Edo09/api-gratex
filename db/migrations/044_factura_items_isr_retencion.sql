-- ============================================================================
-- 044_factura_items_isr_retencion.sql — factura_items: el porcentaje de ISR
-- retenido de cada linea y el monto retenido.
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos lo reciben via db/tenant_schema.sql (mismas columnas).
--
-- POR QUE:
--   Una linea de servicio de un E31 puede llevar retencion de ISR
--   (`isr_retencion_porcentaje` en POST /api/facturas). El API calcula el monto,
--   lo firma en el XML (MontoISRRetenido por linea y TotalISRRetencion en el
--   encabezado) y lo guarda aqui para mostrarlo al consultar la factura y para
--   volver a calcularlo igual si el comprobante se reenvia a la DGII.
--   Diseno: docs/superpowers/specs/2026-12-17-isr-retencion-e31-design.md
--
-- QUE HACE:
--   Agrega dos columnas opcionales a factura_items, solo si faltan:
--     isr_retencion_porcentaje DECIMAL(5,2) NULL   (0.01 a 100.00)
--     isr_retenido             DECIMAL(18,2) NULL  (round(base x porcentaje / 100, 2))
--   Las filas que ya existen quedan en NULL = sin retencion. No toca ningun otro
--   dato. Si hiciera falta quitarlas:
--     ALTER TABLE factura_items DROP COLUMN isr_retencion_porcentaje, DROP COLUMN isr_retenido;
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) son dos filas: base, columna, tipo y si
--   admite NULL.
--
-- ORDEN: NO es puerta de despliegue (a diferencia de la 027, la 028 y la 030). El
-- codigo solo nombra estas columnas cuando una factura trae retencion de ISR y
-- lee factura_items con SELECT *, asi que una base sin la 044 sigue emitiendo y
-- consultando como siempre. Hay que correrla en un tenant ANTES de que use ISR:
-- sin ella, emitir un E31 con retencion falla al guardar la fila, antes de
-- mandar nada a la DGII.
--
-- Se puede correr dos veces: si una columna ya esta, su paso ejecuta DO 0.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 0) La base del tenant: la que esta seleccionada.
-- ----------------------------------------------------------------------------
SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la correcta. Si no lo es, esta
-- sentencia falla con un nombre de tabla que dice que hacer, ANTES de tocar nada.
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.factura_items LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

-- ----------------------------------------------------------------------------
-- 1) isr_retencion_porcentaje, solo si falta.
-- ----------------------------------------------------------------------------
SET @falta_044a := (
  SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'factura_items' AND COLUMN_NAME = 'isr_retencion_porcentaje'
);
SET @sql_044a := IF(@falta_044a,
  CONCAT('ALTER TABLE `', @db, '`.factura_items ADD COLUMN isr_retencion_porcentaje DECIMAL(5,2) NULL DEFAULT NULL ',
         'COMMENT ''Porcentaje de ISR retenido en la linea (E31, servicios); NULL = sin retencion'''),
  'DO 0');
PREPARE s_044a FROM @sql_044a;
EXECUTE s_044a;
DEALLOCATE PREPARE s_044a;

-- ----------------------------------------------------------------------------
-- 2) isr_retenido, solo si falta.
-- ----------------------------------------------------------------------------
SET @falta_044b := (
  SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'factura_items' AND COLUMN_NAME = 'isr_retenido'
);
SET @sql_044b := IF(@falta_044b,
  CONCAT('ALTER TABLE `', @db, '`.factura_items ADD COLUMN isr_retenido DECIMAL(18,2) NULL DEFAULT NULL ',
         'COMMENT ''Monto de ISR retenido en la linea (MontoISRRetenido del e-CF); NULL = sin retencion'''),
  'DO 0');
PREPARE s_044b FROM @sql_044b;
EXECUTE s_044b;
DEALLOCATE PREPARE s_044b;

-- ----------------------------------------------------------------------------
-- Resultado (la ultima consulta, la que muestra phpMyAdmin).
-- ----------------------------------------------------------------------------
SELECT @db AS base, c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE
FROM information_schema.COLUMNS c
WHERE c.TABLE_SCHEMA = @db AND c.TABLE_NAME = 'factura_items'
  AND c.COLUMN_NAME IN ('isr_retencion_porcentaje', 'isr_retenido')
ORDER BY c.ORDINAL_POSITION;
