-- =============================================================================
-- Master Migration 028: un usuario de un cliente que entra a MAS DE UNA empresa.
-- Tabla user_tenants en la base MASTER.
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
-- POR QUE: cada usuario pertenece a UNA empresa (users.tenant_id) y su sesion queda
-- atada a la empresa de su token (api_tokens.tenant_id). Un usuario de un cliente
-- que maneja dos empresas tendria que cerrar sesion y entrar con otra cuenta cada
-- vez. El usuario de soporte (users.acceso_global = 1, master 019) entra a TODAS las
-- empresas, pero esa marca tambien abre Cobros de tenants, esconde sus movimientos
-- de la bitacora de las empresas y la web lo rotula "Soporte": no sirve para el
-- usuario de un cliente. Esta tabla es la lista de las empresas EXTRA a las que un
-- usuario puede pasar su sesion con el selector de empresa (GET /api/auth/empresas
-- y POST /api/auth/empresa), con su mismo rol (users.role buscado por nombre en
-- cada empresa) y sin ningun poder de soporte (docs/modules/acceso-global.md).
--   user_id    users.id. FK a users ON DELETE CASCADE: si se borra el usuario, se van
--              sus filas.
--   tenant_id  tenants.id: la empresa EXTRA. FK a tenants ON DELETE CASCADE (la fila es
--              una marca, no historial). La empresa de siempre del usuario sigue siendo
--              users.tenant_id: una fila con ella se ignora.
--   created_at cuando se dio el acceso.
--   PRIMARY KEY (user_id, tenant_id): una empresa extra, una sola vez por usuario.
--
-- QUE HACE (mira information_schema; solo CREA la tabla, no cambia ni borra nada de lo
-- que ya existe):
--   1) Guarda el motor de tenants y de users (deben ser InnoDB: MyISAM ignora las FK en
--      silencio) y el tipo exacto de tenants.id y de users.id, que se COPIAN a
--      user_tenants.tenant_id y user_tenants.user_id (la FK no se crea si los tipos
--      difieren).
--   2) Crea user_tenants si falta. Si alguna de las dos no es InnoDB o un id no se puede
--      leer, NO la crea y el resultado final lo muestra con todo_ok = NO.
--
-- RESULTADO (la ultima consulta, una sola fila): base = la master; motor_tenants y
--   motor_users = InnoDB; tipo_tenants_id y tipo_users_id = el tipo de cada id;
--   user_tenants = InnoDB; fks = 2; todo_ok = SI. Si algun motor no sale InnoDB o un
--   tipo sale NULL, no se creo la tabla y todo_ok = NO: para y avisa.
--
-- ORDEN: ANTES de subir el codigo de la API que la lee (AccesoGlobal::leerMiembro). Solo
-- crea una tabla, asi que es segura con el codigo de hoy, y el codigo nuevo sin ella no
-- rompe nada (nadie es miembro: el login y las sesiones de todos salen igual). No hay
-- nada que correr en las bases de las empresas. Toma un respaldo de la master antes.
--
-- COMO SE DA Y SE QUITA EL ACCESO (a mano, en la master; nunca desde la app):
--   -- Antes de darlo: el rol del usuario TIENE que existir en la empresa extra (si no,
--   -- queda sin permisos alla) y la empresa de siempre del usuario debe ser completa o ambas.
--   SELECT r.id, r.name FROM roles r JOIN users u ON u.role = r.name
--    WHERE u.username = '<usuario>' AND r.tenant_id = <empresa_id>;
--   -- Y su clave: quien conoce la clave de este usuario entra con ella a todas sus empresas (la cuenta
--   -- protegida solo impide CAMBIARLA desde Usuarios, no que la sepa quien la creo). Que la cambie la propia
--   -- persona, o restablecela tu por SQL y se la entregas, ANTES de darle el acceso.
--   -- Dar: una fila por empresa extra (la empresa tiene que ser app, activa y no solo Express;
--   -- nunca la propia del usuario).
--   INSERT INTO user_tenants (user_id, tenant_id)
--   SELECT u.id, t.id FROM users u
--     JOIN tenants t ON t.id = <empresa_id> AND t.tipo = 'app' AND t.activo = 1 AND t.edicion <> 'express'
--    WHERE u.username = '<usuario>' AND u.tenant_id <> t.id;
--   -- Y cerrarle las sesiones que ya tenia abiertas (una de su empresa de siempre, abierta antes, podria abrir
--   -- sesion en la extra; entra de nuevo y ahi le llega el selector):
--   UPDATE api_tokens SET is_active = 0 WHERE user_id = (SELECT id FROM users WHERE username = '<usuario>');
--   -- Quitar (y cerrar sus sesiones en esa empresa: la siguiente peticion ya no vale):
--   DELETE FROM user_tenants WHERE tenant_id = <empresa_id> AND user_id = (SELECT id FROM users WHERE username = '<usuario>');
--   UPDATE api_tokens SET is_active = 0 WHERE tenant_id = <empresa_id> AND user_id = (SELECT id FROM users WHERE username = '<usuario>');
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
SET @tipo_users_id := (
  SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'users'
    AND COLUMN_NAME = 'id'
);
SET @motores_innodb := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME IN ('tenants', 'users')
    AND ENGINE = 'InnoDB'
);
SET @has_user_tenants := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'user_tenants'
);

-- 2) La tabla, solo si falta y si tenants y users son InnoDB con su id legible. Todo
--    nombre de tabla lleva la base (`', @db, '`.tabla), tambien en las REFERENCES.
SET @listo := (@motores_innodb = 2 AND @tipo_tenant_id IS NOT NULL AND @tipo_users_id IS NOT NULL);
SET @crear_user_tenants := (@listo = 1 AND @has_user_tenants = 0);
SET @sql_user_tenants := IF(@crear_user_tenants = 1,
  CONCAT(
    'CREATE TABLE IF NOT EXISTS `', @db, '`.user_tenants (',
      'user_id ', @tipo_users_id, ' NOT NULL COMMENT ''users.id: el usuario que entra a mas de una empresa'', ',
      'tenant_id ', @tipo_tenant_id, ' NOT NULL COMMENT ''tenants.id: una empresa EXTRA a la que puede pasar su sesion (la de siempre es users.tenant_id)'', ',
      'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, ',
      'PRIMARY KEY (user_id, tenant_id), ',
      'KEY idx_user_tenants_tenant (tenant_id), ',
      'CONSTRAINT user_tenants_user_fk FOREIGN KEY (user_id) ',
        'REFERENCES `', @db, '`.users (id) ON DELETE CASCADE, ',
      'CONSTRAINT user_tenants_tenant_fk FOREIGN KEY (tenant_id) ',
        'REFERENCES `', @db, '`.tenants (id) ON DELETE CASCADE',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
  'DO 0');
PREPARE s_028_user_tenants FROM @sql_user_tenants;
EXECUTE s_028_user_tenants;
DEALLOCATE PREPARE s_028_user_tenants;

-- Resultado (la ultima consulta, la que muestra phpMyAdmin): una sola fila.
SELECT r.*,
       IF(r.motor_tenants = 'InnoDB' AND r.motor_users = 'InnoDB' AND r.user_tenants = 'InnoDB' AND r.fks = 2, 'SI', 'NO') AS todo_ok
FROM (
  SELECT @db AS base,
         (SELECT ENGINE FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants') AS motor_tenants,
         (SELECT ENGINE FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users') AS motor_users,
         @tipo_tenant_id AS tipo_tenants_id,
         @tipo_users_id AS tipo_users_id,
         (SELECT ENGINE FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'user_tenants') AS user_tenants,
         (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = @db
            AND CONSTRAINT_NAME IN ('user_tenants_user_fk', 'user_tenants_tenant_fk')) AS fks
) r;
