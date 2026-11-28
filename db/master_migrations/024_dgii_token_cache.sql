-- =============================================================================
-- Master Migration 024: el token de la DGII se reutiliza (cache del login saliente).
-- Tabla dgii_token_cache en la base MASTER.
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
-- POR QUE: cada emision y cada consulta de estado hacian un login nuevo a
-- ecf.dgii.gov.do/<ambiente>/autenticacion (dos llamadas: semilla y validarsemilla).
-- El 2026-11-28 ese servicio dejo caer ~2 de cada 3 conexiones durante horas (testecf y
-- certecf, bien) y con un login por factura una mala racha las tumbo todas (tenants 15,
-- 17 y 18). El token dura una hora (su campo `expira`): una llamada buena puede cubrir
-- las emisiones y consultas de media hora. Esta tabla guarda ese token, CIFRADO, para
-- reusarlo (src/Utils/FacturacionElectronica/DgiiTokenCache.php).
--
-- QUE HACE: crea dgii_token_cache, UNA fila por (ambiente, base_url, huella del .p12):
--   cache_key       sha256(ambiente|base_url|sha256 del .p12). Quien firma con otro certificado
--                   no comparte token.
--   token_cifrado   el token de la DGII cifrado con AES-256-GCM (MASTER_ENCRYPTION_KEY, el mismo
--                   cifrado de las credenciales de los tenants), en base64. Nunca en claro.
--   token_hash      sha256 del token: para descartarlo cuando la DGII lo rechaza (401/403).
--   ambiente        testecf | certecf | ecf.
--   tenant_id       la empresa que hizo el login (informativo; sin FK a proposito).
--   emitido_en      segundos Unix: cuando lo entrego la DGII.
--   vence_en        segundos Unix: hasta cuando se reusa. Lo menor entre 30 min despues de emitido_en
--                   y 5 min antes del `expira` del token; nunca se entrega uno que venza en menos de
--                   2 min. Segundos Unix y no DATETIME: no dependen de la zona de PHP ni de la de MySQL.
--   meta            JSON sin secretos: ambiente, endpoint, expira, expedido, semilla_fecha.
--   usos            veces que se reuso (cada una es un login que no se hizo).
--   ultimo_uso      segundos Unix del ultimo reuso.
-- Sin FK a tenants a proposito: un cache nunca debe fallar por integridad. Las filas vencidas hace mas
-- de un dia se borran solas al guardar un token nuevo.
--
-- ORDEN: antes o despues de subir el codigo. El codigo tolera que la tabla no exista (o que falte
-- MASTER_ENCRYPTION_KEY): el cache se apaga solo, deja UNA linea [DgiiTokenCache] en el error_log y cada
-- login va a la DGII como antes. Solo ahorra logins desde que la tabla existe. No hay migracion de tenant.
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

SET @sql := CONCAT('CREATE TABLE IF NOT EXISTS `', @db, '`.dgii_token_cache (',
  'cache_key      CHAR(64)     NOT NULL COMMENT ''sha256(ambiente|base_url|sha256 del .p12): de quien es el token'', ',
  'token_cifrado  TEXT         NOT NULL COMMENT ''Token de la DGII cifrado (AES-256-GCM, MASTER_ENCRYPTION_KEY), en base64'', ',
  'token_hash     CHAR(64)     NOT NULL COMMENT ''sha256 del token: para descartarlo si la DGII lo rechaza'', ',
  'ambiente       VARCHAR(20)  NOT NULL COMMENT ''testecf | certecf | ecf'', ',
  'tenant_id      INT          NULL COMMENT ''La empresa que hizo el login (informativo, sin FK)'', ',
  'emitido_en     INT UNSIGNED NOT NULL COMMENT ''Segundos Unix: cuando lo entrego la DGII'', ',
  'vence_en       INT UNSIGNED NOT NULL COMMENT ''Segundos Unix: hasta cuando se reusa (antes que su expira real)'', ',
  'meta           TEXT         NULL COMMENT ''JSON sin secretos: ambiente, endpoint, expira, expedido, semilla_fecha'', ',
  'usos           INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''Veces que se reuso: logins que no se hicieron'', ',
  'ultimo_uso     INT UNSIGNED NULL COMMENT ''Segundos Unix del ultimo reuso'', ',
  'actualizado    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ',
  'PRIMARY KEY (cache_key), ',
  'KEY idx_dtc_token_hash (token_hash), ',
  'KEY idx_dtc_vence (vence_en)',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- Verificacion (la ultima consulta, la que muestra phpMyAdmin): tabla_ok = 1, columnas_ok = 11, indices_ok = 3.
SELECT
  @db AS base,
  (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dgii_token_cache') AS tabla_ok,
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dgii_token_cache') AS columnas_ok,
  (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dgii_token_cache'
      AND INDEX_NAME IN ('PRIMARY', 'idx_dtc_token_hash', 'idx_dtc_vence')) AS indices_ok;
