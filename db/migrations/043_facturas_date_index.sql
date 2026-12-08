-- ============================================================================
-- 043_facturas_date_index.sql — facturas(date): el indice con que el reporte de
-- ventas lee solo las facturas del periodo que se pide.
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos lo reciben via db/tenant_schema.sql (mismo nombre de indice).
--
-- POR QUE:
--   El reporte de ventas (GET /api/reportes/ventas) filtra las facturas por
--   rango de fechas (date >= ? AND date < ?) y esa columna no tiene indice: cada
--   consulta recorre TODA la tabla facturas aunque se pida un solo dia, y la
--   tabla crece con cada venta. Con el indice MySQL ubica el rango y lee solo
--   esas filas. El agregado de lineas de factura_items, que tambien va acotado
--   al rango, se apoya en lo mismo (docs/specs/reporte-ventas-ampliado.md, 4.8).
--
-- QUE HACE:
--   Agrega el indice idx_facturas_date sobre facturas(date), solo si falta.
--   No toca ningun dato ni ninguna columna. Si hiciera falta quitarlo:
--     ALTER TABLE facturas DROP INDEX idx_facturas_date;
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) es una fila: base, idx_facturas_date, 1 y
--   date. En una base con muchas facturas el ALTER puede tardar unos segundos.
--
-- ORDEN: NO es puerta de despliegue. El reporte funciona sin el indice, solo
-- mas lento: puede correrse antes o despues de subir el codigo. A diferencia de
-- la 027, la 028 y la 030, que si deben estar en TODAS las bases antes del codigo.
--
-- Se puede correr dos veces: si el indice ya esta, el paso ejecuta DO 0.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 0) La base del tenant: la que esta seleccionada.
-- ----------------------------------------------------------------------------
SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la correcta. Si no lo es, esta
-- sentencia falla con un nombre de tabla que dice que hacer, ANTES de tocar nada.
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.facturas LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

-- ----------------------------------------------------------------------------
-- 1) El indice, solo si falta.
-- ----------------------------------------------------------------------------
SET @falta_043 := (
  SELECT COUNT(*) = 0 FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'facturas' AND INDEX_NAME = 'idx_facturas_date'
);
SET @sql_043 := IF(@falta_043,
  CONCAT('ALTER TABLE `', @db, '`.facturas ADD KEY idx_facturas_date (`date`)'),
  'DO 0');
PREPARE s_043 FROM @sql_043;
EXECUTE s_043;
DEALLOCATE PREPARE s_043;

-- ----------------------------------------------------------------------------
-- Resultado (la ultima consulta, la que muestra phpMyAdmin).
-- ----------------------------------------------------------------------------
SELECT @db AS base, s.INDEX_NAME, s.SEQ_IN_INDEX, s.COLUMN_NAME
FROM information_schema.STATISTICS s
WHERE s.TABLE_SCHEMA = @db AND s.TABLE_NAME = 'facturas' AND s.INDEX_NAME = 'idx_facturas_date'
ORDER BY s.SEQ_IN_INDEX;
