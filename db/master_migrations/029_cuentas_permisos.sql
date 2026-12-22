-- =============================================================================
-- Master Migration 029: permisos de Cuentas por cobrar y por pagar al rol 'user'.
--
-- Ejecutar contra la base MASTER, UNA vez. Idempotente: se puede correr dos
-- veces sin error, y la segunda no toca nada. Es solo DATOS (filas de
-- role_permissions): no cambia el esquema, asi que no tiene fila en
-- tools/verificar_migraciones_master.sql (el resultado de abajo dice cuantos
-- roles 'user' tienen cada permiso y cuantos faltan).
--
-- NOTA: el nombre de la master DB cambia por entorno (en el server:
-- smhynzte_master_gratex). Selecciona la base ANTES de correr esto: clic en su
-- nombre en el panel IZQUIERDO de phpMyAdmin (o pasa el nombre a mysql.exe).
--
-- SI SALE "#1049 Unknown database 'ALTO_elige_la_base_...'" (o "#1142 SELECT command
-- denied ... for table 'x'", segun los permisos del usuario): estabas parado en otra
-- base. NO se cambio nada. Elige la master, abre la pestana SQL de nuevo, pega todo
-- y ejecuta. SI SALE "#1146 Table '<base>.tenants' doesn't exist": esa base no es la
-- master. Tampoco se cambio nada; elige la master y vuelve a correrla.
--
-- POR QUE: las pantallas "Por cobrar" y "Por pagar" (docs/modules/cuentas.md) usan los
-- permisos 'cuentas-cobrar' y 'cuentas-pagar' (config/permissions.php: rutas
-- /api/cuentas-cobrar y /api/cuentas-pagar). Son modulos OPERATIVOS, como Cobros: los
-- usa quien registra pagos. Las empresas NUEVAS los reciben en el rol 'user' al crearse
-- (defaults.user de config/permissions.php). El rol 'admin' ya los tiene por el comodin
-- '*'. Esta migracion cubre los roles 'user' de las empresas YA creadas, como la 020 hizo
-- con Cobros.
--
-- QUE HACE: inserta (role_id, 'cuentas-cobrar') y (role_id, 'cuentas-pagar') en
-- role_permissions para el rol de sistema 'user' de cada empresa tipo app, salvo donde
-- ya esten. No toca roles personalizados, ni a 'admin', ni a las empresas de integracion.
--
-- SI NO SE CORRE: nadie pierde nada de lo que ya tenia, pero los usuarios con rol 'user'
-- reciben 403 en esas pantallas (y la web las oculta) hasta que un admin les de el modulo
-- desde Usuarios y roles, o hasta que se corra esto. El controlador exige el modulo
-- SIEMPRE, aunque PERMISSIONS_ENFORCE este en modo sombra.
--
-- QUITAR EL PERMISO (si hiciera falta, en la master):
--   DELETE rp FROM role_permissions rp
--     JOIN roles r ON r.id = rp.role_id
--    WHERE rp.permission IN ('cuentas-cobrar', 'cuentas-pagar') AND r.name = 'user' AND r.is_system = 1;
--
-- ORDEN: antes de subir la API (con la 046 ya aplicada en las bases de tenant).
-- =============================================================================

SET @db := DATABASE();

-- Guardia: la base seleccionada tiene que ser la master. Si no lo es, esta
-- sentencia falla con un nombre de tabla que dice que hacer, ANTES de tocar
-- nada. No consulta information_schema: phpMyAdmin no cambia de base aqui. Pide
-- tenants (la base de negocio de Gratex tambien tiene tablas heredadas).
SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'),
  'DO (SELECT 1 FROM `ALTO_elige_la_base_master_en_el_panel`.`x` LIMIT 1)',
  CONCAT('DO (SELECT 1 FROM `', @db, '`.tenants LIMIT 1)'));
PREPARE s_guardia FROM @guardia;
EXECUTE s_guardia;
DEALLOCATE PREPARE s_guardia;

-- 1) Los permisos, para el rol 'user' de cada empresa tipo app (idempotente). Con
--    SQL armado y la base nombrada: nada depende de cual sea la base "actual".
SET @sql_permisos := CONCAT(
  'INSERT INTO `', @db, '`.role_permissions (role_id, permission) ',
  'SELECT r.id, p.permission ',
  'FROM `', @db, '`.roles r ',
  'JOIN `', @db, '`.tenants t ON t.id = r.tenant_id ',
  'CROSS JOIN (SELECT ''cuentas-cobrar'' AS permission UNION ALL SELECT ''cuentas-pagar'') p ',
  'WHERE t.tipo = ''app'' AND r.name = ''user'' ',
  'AND NOT EXISTS (SELECT 1 FROM `', @db, '`.role_permissions rp ',
  'WHERE rp.role_id = r.id AND rp.permission = p.permission)');
PREPARE s_permisos FROM @sql_permisos;
EXECUTE s_permisos;
DEALLOCATE PREPARE s_permisos;

-- Verificacion (la ultima consulta, la que muestra phpMyAdmin): roles 'user' de
-- empresas app y cuantos tienen cada permiso (los dos deben ser iguales a roles_user_app).
SET @sql_resultado := CONCAT(
  'SELECT ''', @db, ''' AS base, ',
  'COUNT(*) AS roles_user_app, ',
  'SUM(EXISTS (SELECT 1 FROM `', @db, '`.role_permissions rp ',
  'WHERE rp.role_id = r.id AND rp.permission = ''cuentas-cobrar'')) AS con_cuentas_cobrar, ',
  'SUM(EXISTS (SELECT 1 FROM `', @db, '`.role_permissions rp ',
  'WHERE rp.role_id = r.id AND rp.permission = ''cuentas-pagar'')) AS con_cuentas_pagar ',
  'FROM `', @db, '`.roles r ',
  'JOIN `', @db, '`.tenants t ON t.id = r.tenant_id ',
  'WHERE t.tipo = ''app'' AND r.name = ''user''');
PREPARE s_resultado FROM @sql_resultado;
EXECUTE s_resultado;
DEALLOCATE PREPARE s_resultado;
