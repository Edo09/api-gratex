-- =============================================================================
-- Master Migration 027: Cobros de tenants: los ajustes del aviso de vencimiento y del bloqueo de emision.
-- Tablas cobro_politica (una sola fila, lo general) y cobro_politica_empresa (la excepcion de cada empresa)
-- en la base MASTER.
--
-- Ejecutar contra la base MASTER, UNA vez. Idempotente: se puede correr dos veces sin error, y la segunda
-- no toca nada. Solo CREA dos tablas y la fila general (INSERT IGNORE: si ya existe no la pisa).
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
-- POR QUE: las empresas tipo app pagan una mensualidad que se cobra desde Cobros de tenants. Soporte quiere
-- (1) avisarles dentro de la app que la mensualidad esta por vencer o ya vencio y (2) poder bloquearles la emision
-- de e-CF pasados unos dias del vencimiento. Todo configurable, y el bloqueo nace APAGADO. El estado de pago de
-- una empresa NO se guarda: se calcula en cada consulta desde su cobro abierto mas antiguo; estas tablas solo
-- guardan los ajustes.
--   cobro_politica          UNA fila (id = 1) con lo general:
--     aviso_activo          1 = se muestra el banner.
--     aviso_dias_antes      cuantos dias antes del vencimiento empieza el aviso (1 a 30; por defecto 3).
--     aviso_texto           el texto del aviso; NULL = el texto por defecto (hasta 500 caracteres).
--     bloqueo_activo        1 = se bloquea la emision pasada la gracia (por defecto 0: apagado).
--     bloqueo_dias_gracia   dias despues del vencimiento antes de bloquear (0 a 60; por defecto 5).
--     bloqueo_texto         el texto cuando la emision esta bloqueada; NULL = el texto por defecto.
--     user_id, updated_at   quien y cuando lo cambio por ultima vez (user_id sin FK a proposito).
--   cobro_politica_empresa  la excepcion de UNA empresa (la cabeza de su grupo, si tiene grupo). SIN FILA = lo
--                           general, asi que no hay nada que rellenar y todo sigue igual hasta que soporte ponga una:
--     client_id             tenants.id. PK: una fila por empresa. FK a tenants ON DELETE CASCADE (la excepcion
--                           no es historial: si un dia se borra la empresa, se va con ella).
--     avisar, bloquear      NULL = lo general; 1 = si; 0 = no.
--     dias_gracia           dias de gracia propios (0 a 60); NULL = lo general.
--     prorroga_hasta        hasta esta fecha (inclusive) no se bloquea; NULL = sin prorroga.
--     motivo                por que tiene la excepcion (opcional, hasta 150 caracteres).
--     user_id, created_at, updated_at   quien la puso y cuando.
--
-- QUE HACE (mira information_schema; solo CREA las tablas y la fila general, no cambia ni borra nada de lo
-- que ya existe):
--   1) Guarda el motor de tenants (debe ser InnoDB: MyISAM ignora las FK en silencio) y
--      el tipo exacto de tenants.id, que se COPIA a cobro_politica_empresa.client_id (la FK no
--      se crea si los tipos difieren).
--   2) Crea cobro_politica si falta, y cobro_politica_empresa si falta. Si tenants no es InnoDB o su id no
--      se puede leer, NO crea cobro_politica_empresa y el resultado final lo muestra con todo_ok = NO.
--   3) Inserta la fila general (id = 1) si la tabla existe y no la tiene.
--
-- RESULTADO (la ultima consulta, una sola fila): base = la master; motor_tenants = InnoDB y
--   tipo_tenants_id = el tipo de tenants.id; cobro_politica = InnoDB; cobro_politica_empresa = InnoDB;
--   fks = 1; fila_general = 1; todo_ok = SI. Si algo sale distinto o NULL, para y avisa.
--
-- ORDEN: antes o despues de subir el codigo de la API de este cambio: sin las tablas el codigo falla ABIERTO
-- (no hay banner ni bloqueo, y la app sigue como hoy). Para ver el aviso hay que haberla corrido. Toma un
-- respaldo de la master antes. Reversa: DROP TABLE cobro_politica_empresa; DROP TABLE cobro_politica; (el codigo
-- vuelve a no avisar ni bloquear). No hay migracion de tenant.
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

-- 1) Lo que hay hoy (solo lectura).
SET @tipo_tenant_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'tenants'
    AND COLUMN_NAME = 'id'
);
SET @motor_innodb := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'tenants'
    AND ENGINE = 'InnoDB'
);
SET @has_cobro_politica := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cobro_politica'
);
SET @has_cobro_politica_empresa := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cobro_politica_empresa'
);

-- 2) Las tablas, solo si faltan. cobro_politica no tiene FK; cobro_politica_empresa si, asi que ademas
--    exige que tenants sea InnoDB con su id legible. Todo nombre de tabla lleva la base (`', @db, '`.tabla),
--    tambien en la REFERENCES. Los CHECK los hace cumplir MySQL 8.0.16+ (uno mas viejo los ignora); el
--    codigo valida los mismos rangos antes de escribir.
SET @sql_cobro_politica := IF(@has_cobro_politica = 0,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.cobro_politica (',
      'id TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Siempre 1: una sola fila con lo general'', ',
      'aviso_activo TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''1 = se muestra el banner de la mensualidad por vencer o vencida'', ',
      'aviso_dias_antes TINYINT UNSIGNED NOT NULL DEFAULT 3 COMMENT ''Cuantos dias antes del vencimiento empieza el aviso (1 a 30)'', ',
      'aviso_texto VARCHAR(500) NULL COMMENT ''Texto del aviso; NULL = el texto por defecto'', ',
      'bloqueo_activo TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = se bloquea la emision de e-CF pasada la gracia (apagado por defecto)'', ',
      'bloqueo_dias_gracia TINYINT UNSIGNED NOT NULL DEFAULT 5 COMMENT ''Dias despues del vencimiento antes de bloquear (0 a 60)'', ',
      'bloqueo_texto VARCHAR(500) NULL COMMENT ''Texto cuando la emision esta bloqueada; NULL = el texto por defecto'', ',
      'user_id INT(11) NULL COMMENT ''users.id de quien lo cambio por ultima vez (sin FK a proposito)'', ',
      'updated_at DATETIME NULL DEFAULT NULL COMMENT ''Cuando se cambio por ultima vez'', ',
      'PRIMARY KEY (id), ',
      'CONSTRAINT cobro_politica_id_ck CHECK (id = 1), ',
      'CONSTRAINT cobro_politica_aviso_ck CHECK (aviso_dias_antes BETWEEN 1 AND 30), ',
      'CONSTRAINT cobro_politica_gracia_ck CHECK (bloqueo_dias_gracia BETWEEN 0 AND 60)',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_027_politica FROM @sql_cobro_politica;
EXECUTE s_027_politica;
DEALLOCATE PREPARE s_027_politica;

SET @listo := (@motor_innodb = 1 AND @tipo_tenant_id IS NOT NULL);
SET @crear_cobro_politica_empresa := (@listo = 1 AND @has_cobro_politica_empresa = 0);
SET @sql_cobro_politica_empresa := IF(@crear_cobro_politica_empresa = 1,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.cobro_politica_empresa (',
      'client_id ', @tipo_tenant_id, ' NOT NULL COMMENT ''tenants.id: la empresa con una excepcion (sin fila = lo general)'', ',
      'avisar TINYINT(1) NULL COMMENT ''NULL = lo general; 1 = avisar siempre; 0 = no avisar'', ',
      'bloquear TINYINT(1) NULL COMMENT ''NULL = lo general; 1 = bloquear aunque lo general este apagado; 0 = nunca bloquear'', ',
      'dias_gracia TINYINT UNSIGNED NULL COMMENT ''NULL = lo general; dias de gracia propios (0 a 60)'', ',
      'prorroga_hasta DATE NULL COMMENT ''Hasta esta fecha (inclusive) no se bloquea; NULL = sin prorroga'', ',
      'motivo VARCHAR(150) NULL COMMENT ''Por que tiene la excepcion; lo escribe quien la pone'', ',
      'user_id INT(11) NULL COMMENT ''users.id de quien la puso o la cambio (sin FK a proposito)'', ',
      'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, ',
      'updated_at DATETIME NULL DEFAULT NULL COMMENT ''Cuando se cambio por ultima vez'', ',
      'PRIMARY KEY (client_id), ',
      'CONSTRAINT cobro_politica_empresa_gracia_ck CHECK (dias_gracia IS NULL OR dias_gracia BETWEEN 0 AND 60), ',
      'CONSTRAINT cobro_politica_empresa_client_fk FOREIGN KEY (client_id) ',
        'REFERENCES `', @db, '`.tenants (id) ON DELETE CASCADE',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_027_empresa FROM @sql_cobro_politica_empresa;
EXECUTE s_027_empresa;
DEALLOCATE PREPARE s_027_empresa;

-- 3) La fila general (id = 1) con los valores por defecto de la tabla, solo si la tabla existe. INSERT IGNORE:
--    si ya esta (porque ya la corriste o porque soporte la cambio), no la toca.
SET @tiene_politica := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cobro_politica'
);
SET @sql_fila_general := IF(@tiene_politica = 1,
  CONCAT('INSERT IGNORE INTO `', @db, '`.cobro_politica (id) VALUES (1)'),
  'DO 0');
PREPARE s_027_fila FROM @sql_fila_general;
EXECUTE s_027_fila;
DEALLOCATE PREPARE s_027_fila;

-- Cuantas filas generales hay (0 si la tabla no existe): para el resultado de abajo.
SET @fila_general := 0;
SET @sql_contar_fila := IF(@tiene_politica = 1,
  CONCAT('SELECT COUNT(*) INTO @fila_general FROM `', @db, '`.cobro_politica WHERE id = 1'),
  'DO 0');
PREPARE s_027_contar FROM @sql_contar_fila;
EXECUTE s_027_contar;
DEALLOCATE PREPARE s_027_contar;

-- Resultado (la ultima consulta, la que muestra phpMyAdmin): una sola fila.
SELECT r.*,
       IF(r.motor_tenants = 'InnoDB' AND r.cobro_politica = 'InnoDB' AND r.cobro_politica_empresa = 'InnoDB'
          AND r.fks = 1 AND r.fila_general = 1, 'SI', 'NO') AS todo_ok
FROM (
  SELECT @db AS base,
         (SELECT ENGINE FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants') AS motor_tenants,
         @tipo_tenant_id AS tipo_tenants_id,
         (SELECT ENGINE FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cobro_politica') AS cobro_politica,
         (SELECT ENGINE FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cobro_politica_empresa') AS cobro_politica_empresa,
         (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = @db AND CONSTRAINT_NAME = 'cobro_politica_empresa_client_fk') AS fks,
         @fila_general AS fila_general
) r;
