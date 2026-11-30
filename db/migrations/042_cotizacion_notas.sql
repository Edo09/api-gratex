-- ============================================================================
-- 042_cotizacion_notas.sql — cotizaciones.notas: las notas y condiciones que
-- salen impresas en el papel de la cotizacion del formato `estandar`.
-- ============================================================================
-- Para DBs de tenant YA desplegados: correr en la base de CADA empresa. Los
-- tenants nuevos lo reciben via db/tenant_schema.sql (mismo tipo y COMMENT).
--
-- POR QUE:
--   Todo tenant que no es Gratex ni Ferreteria cotizaba con el papel de Gratex,
--   con su cuenta de banco y sus condiciones de pago escritas en el codigo. El
--   formato `estandar` (src/Utils/Cotizacion/EstandarFormato.php) no imprime
--   nada de Gratex: cada cotizacion lleva sus propias notas y condiciones
--   (condiciones de pago, cuenta, validez), texto libre de hasta 2000
--   caracteres que el papel imprime bajo la tabla.
--   NULL = la cotizacion no tiene notas.
--
-- QUE HACE:
--   Agrega la columna notas TEXT NULL al final de cotizaciones, solo si falta.
--   No toca ningun valor: todas las cotizaciones quedan con notas NULL.
--
-- COMO CORRERLA (phpMyAdmin):
--   Entra a la base del tenant, pestana SQL, pega TODO el archivo y ejecuta.
--   La primera sentencia guarda la base seleccionada en @db. Para no depender
--   de la base seleccionada, cambia esa linea por el nombre:
--     SET @db := 'smhynzte_005';
--   El resultado (la ultima consulta) es una fila: base, notas, text y YES.
--
-- ORDEN: va ANTES de pasar un tenant a `estandar` (master 025), asi que es
-- compuerta de las cuatro bases que cambian de formato: smhynzte_003, _004,
-- _005 y _006. En smhynzte_new_gratexdb (Gratex) y smhynzte_002 (Ferreteria)
-- conviene correrla por paridad con db/tenant_schema.sql, pero el codigo de
-- esos dos formatos no nombra la columna: no la necesitan para desplegar. Solo
-- el formato `estandar` la escribe.
--
-- Se puede correr dos veces: si la columna ya esta, el paso ejecuta DO 0.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 0) La base del tenant: la que esta seleccionada.
-- ----------------------------------------------------------------------------
SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la correcta. Si no lo es, esta
-- sentencia falla con un nombre de tabla que dice que hacer, ANTES de tocar nada.
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.cotizaciones LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

-- ----------------------------------------------------------------------------
-- 1) La columna, solo si falta.
-- ----------------------------------------------------------------------------
SET @falta_042 := (
  SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cotizaciones' AND COLUMN_NAME = 'notas'
);
SET @sql_042 := IF(@falta_042,
  CONCAT('ALTER TABLE `', @db, '`.cotizaciones ',
    'ADD COLUMN notas TEXT NULL DEFAULT NULL ',
    'COMMENT ''Notas y condiciones de la cotizacion (formato estandar), NULL = sin notas'''),
  'DO 0');
PREPARE s_042 FROM @sql_042;
EXECUTE s_042;
DEALLOCATE PREPARE s_042;

-- ----------------------------------------------------------------------------
-- Resultado (la ultima consulta, la que muestra phpMyAdmin).
-- ----------------------------------------------------------------------------
SELECT @db AS base, c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE
FROM information_schema.COLUMNS c
WHERE c.TABLE_SCHEMA = @db AND c.TABLE_NAME = 'cotizaciones' AND c.COLUMN_NAME = 'notas';
