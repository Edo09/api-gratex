-- ============================================================================
-- 047_gastos_metodo_pago.sql — Como se pago una compra de contado o un gasto.
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos la reciben via db/tenant_schema.sql (misma columna).
--
-- POR QUE:
--   La pantalla "Pagos" muestra tambien lo que se paga al registrarlo (compras
--   de contado y gastos menores) y dice como se pago.
--   Diseno: docs/specs/pagos-a-proveedores.md
--
-- QUE HACE:
--   Agrega gastos.metodo_pago (VARCHAR(20) NULL), solo si falta. Los gastos que
--   ya estan quedan sin forma de pago. No toca ningun dato que ya exista.
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) es UNA fila: base, columnas = 1 y
--   todo_ok = SI.
--
-- SI SALE "#1049 Unknown database 'ALTO_elige_la_base_...'" o "#1146 Table
-- '...gastos' doesn't exist": la base seleccionada no es la de una empresa. NO
-- se cambio nada; elige la correcta.
--
-- ORDEN: antes de subir la API. Si faltara en una base, ahi los gastos y las
-- compras se registran igual y solo se pierde la forma de pago.
--
-- Se puede correr dos veces: lo que ya esta ejecuta DO 0.
-- ============================================================================

SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la de una empresa (ver 046).
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.gastos LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

SET @falta_gasto_metodo := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'metodo_pago');
SET @sql_gasto_metodo := IF(@falta_gasto_metodo = 1,
  CONCAT('ALTER TABLE `', @db, '`.gastos ADD COLUMN metodo_pago VARCHAR(20) NULL COMMENT ''efectivo | transferencia | cheque | tarjeta (compra de contado o gasto)'''),
  'DO 0');
PREPARE s_047_gasto_metodo FROM @sql_gasto_metodo;
EXECUTE s_047_gasto_metodo;
DEALLOCATE PREPARE s_047_gasto_metodo;

-- Resultado (la ultima consulta, la que muestra phpMyAdmin): una fila.
SET @columnas := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'metodo_pago'
);

SELECT @db AS base,
       @columnas AS columnas,
       IF(@columnas = 1, 'SI', 'NO') AS todo_ok;
