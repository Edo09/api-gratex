-- =============================================================================
-- Master Migration 026: contador mensual de lecturas de facturas por foto (IA).
-- Tabla ia_lectura_uso en la base MASTER.
--
-- Ejecutar contra la base MASTER, UNA vez. Idempotente: se puede correr dos
-- veces sin error, y la segunda no toca nada. Solo CREA una tabla.
-- Reflejado en db/master_schema.sql (instalaciones nuevas).
--
-- NOTA: el nombre de la master DB cambia por entorno (en el server:
-- smhynzte_master_gratex). Selecciona la base ANTES de correr esto: clic en su
-- nombre en el panel IZQUIERDO de phpMyAdmin (o pasa el nombre a mysql.exe).
--
-- SI SALE "#1049 Unknown database 'ALTO_elige_la_base_...'" (o "#1146 Table
-- '<base>.tenants' doesn't exist"): estabas parado en otra base. NO se cambio
-- nada. Elige la master, abre la pestana SQL de nuevo, pega todo y ejecuta.
--
-- POR QUE: leer una factura de una foto (POST /api/gastos/leer-factura) llama a Claude, y cada
-- lectura cuesta dinero que paga la PLATAFORMA (la llave de Anthropic es suya, no de la empresa).
-- Para que ninguna empresa gaste sin limite, cada una tiene un tope por mes (IA_LECTURAS_MES_MAX,
-- 100 por defecto; 0 apaga la funcion). Esta tabla es el contador. El codigo toma el cupo ANTES de
-- llamar a Anthropic con un UPDATE condicional (usadas < tope), asi un doble clic, dos pestanas o dos
-- usuarios a la vez no pueden gastar mas lecturas que el tope; si ninguna llave de Anthropic
-- contesta, el cupo se devuelve (src/Utils/Ia/IaLecturaUso.php).
--
-- QUE HACE: crea ia_lectura_uso, UNA fila por (empresa, mes):
--   tenant_id       la empresa (tenants.id; sin FK a proposito).
--   periodo         el mes 'YYYY-MM' en hora de Republica Dominicana: al cambiar el mes se empieza de 1
--                   y la fila del mes anterior se conserva como historial.
--   usadas          lecturas consumidas este mes (una vez que Anthropic respondio).
--   tokens_entrada  tokens de entrada que gasto este mes (informativo, para estimar el costo).
--   tokens_salida   tokens de salida que gasto este mes (informativo).
--   actualizado     ultima vez que cambio la fila.
-- Sin FK a tenants a proposito: un contador nunca debe fallar por integridad.
--
-- ORDEN: ANTES de subir el codigo que la usa y antes de abrir la funcion a ninguna empresa. A
-- diferencia del cache de tokens de la DGII (024), aqui SIN la tabla NO se lee: el codigo no gasta
-- sin tope, asi que con la tabla ausente (o el master sin contestar) cada lectura responde 503 sin
-- llamar a Anthropic y deja UNA linea [IaLecturaUso] en el error_log por proceso. OJO: la bandera
-- lectura_factura_foto de GET /api/branding NO mira esta tabla, asi que la pantalla seguiria
-- ofreciendo leer. Por eso la migracion va primero y el brandingController al final. No hay
-- migracion de tenant.
--
-- REVERSA: solo se pierde el conteo (y el historial de tokens); la funcion queda apagada hasta volver
-- a crear la tabla:
--   DROP TABLE ia_lectura_uso;
-- =============================================================================

SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la master (la que tiene tenants). Si
-- no lo es, esta sentencia falla con un nombre de tabla que dice que hacer, ANTES
-- de tocar nada. No consulta information_schema: phpMyAdmin no cambia de base aqui.
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_master_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.tenants LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

SET @sql := CONCAT('CREATE TABLE IF NOT EXISTS `', @db, '`.ia_lectura_uso (',
  'tenant_id       INT             NOT NULL COMMENT ''La empresa (tenants.id, sin FK)'', ',
  'periodo         CHAR(7)         NOT NULL COMMENT ''El mes YYYY-MM en hora de RD'', ',
  'usadas          INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT ''Lecturas consumidas este mes (Anthropic respondio)'', ',
  'tokens_entrada  BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''Tokens de entrada gastados este mes (informativo)'', ',
  'tokens_salida   BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''Tokens de salida gastados este mes (informativo)'', ',
  'actualizado     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ',
  'PRIMARY KEY (tenant_id, periodo)',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- Verificacion (la ultima consulta, la que muestra phpMyAdmin): tabla_ok = 1, columnas_ok = 6, clave_ok = 2
-- (la clave primaria tiene dos columnas: tenant_id y periodo).
SELECT
  @db AS base,
  (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ia_lectura_uso') AS tabla_ok,
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ia_lectura_uso') AS columnas_ok,
  (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'ia_lectura_uso' AND INDEX_NAME = 'PRIMARY') AS clave_ok;
