-- ============================================================================
-- 047_gastos_metodo_pago.sql — Como se pago una compra de contado o un gasto.
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos la reciben via db/tenant_schema.sql (misma columna).
--
-- POR QUE:
--   1. La pantalla "Pagos" muestra tambien lo que se paga al registrarlo (compras
--      de contado y gastos menores) y dice como se pago.
--      Diseno: docs/specs/pagos-a-proveedores.md
--   2. Un gasto menor (E43) puede no tener proveedor y la API guarda NULL en
--      gastos.rnc_proveedor, pero la columna nacio NOT NULL (007): solo Gratex la
--      tenia cambiada. En las demas empresas ese gasto no se podia guardar (y si
--      ya se habia enviado a la DGII, quedaba enviado y sin guardar).
--
-- QUE HACE:
--   Agrega gastos.metodo_pago (VARCHAR(20) NULL), solo si falta. Los gastos que
--   ya estan quedan sin forma de pago.
--   Deja gastos.rnc_proveedor opcional (mismo tipo y cotejo), solo si era
--   obligatorio. No toca ningun dato que ya exista.
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) es UNA fila: base, columnas = 2 y
--   todo_ok = SI.
--
-- SI SALE "#1049 Unknown database 'ALTO_elige_la_base_...'" o "#1146 Table
-- '...gastos' doesn't exist": la base seleccionada no es la de una empresa. NO
-- se cambio nada; elige la correcta.
--
-- ORDEN: antes de subir la API. Si faltara en una base, ahi los gastos y las
-- compras se registran igual y solo se pierde la forma de pago (y un gasto menor
-- sin proveedor sigue sin guardarse).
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

-- rnc_proveedor opcional. Se repite su tipo y su cotejo para no cambiarle nada mas.
SET @rnc_obligatorio := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'rnc_proveedor' AND IS_NULLABLE = 'NO');
SET @rnc_tipo := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'rnc_proveedor');
SET @rnc_cotejo := (SELECT CONCAT(' CHARACTER SET ', CHARACTER_SET_NAME, ' COLLATE ', COLLATION_NAME) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'rnc_proveedor');
SET @sql_rnc_opcional := IF(@rnc_obligatorio = 1,
  CONCAT('ALTER TABLE `', @db, '`.gastos MODIFY rnc_proveedor ', @rnc_tipo, @rnc_cotejo, ' NULL COMMENT ''RNC/Cedula del proveedor (informal en compras 11/41); NULL en un gasto menor sin proveedor'''),
  'DO 0');
PREPARE s_047_rnc_opcional FROM @sql_rnc_opcional;
EXECUTE s_047_rnc_opcional;
DEALLOCATE PREPARE s_047_rnc_opcional;

-- Resultado (la ultima consulta, la que muestra phpMyAdmin): una fila.
SET @columnas := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'gastos'
    AND (COLUMN_NAME = 'metodo_pago' OR (COLUMN_NAME = 'rnc_proveedor' AND IS_NULLABLE = 'YES'))
);

SELECT @db AS base,
       @columnas AS columnas,
       IF(@columnas = 2, 'SI', 'NO') AS todo_ok;
