-- =============================================================================
-- verificar_migraciones_master.sql — SOLO LECTURA. No cambia nada.
--
-- Dice que migraciones de db/master_migrations/ ya estan aplicadas en la base
-- MASTER. No existe una tabla que lleve ese registro (las migraciones se corren
-- a mano), asi que cada fila busca en information_schema lo que su migracion
-- deja creado: una columna, una tabla o un indice.
--
-- Uso: en phpMyAdmin entra a la base master (en el server:
-- smhynzte_master_gratex; en local: gratex_master) y ejecuta todo el archivo.
-- Cada fila dice APLICADA o FALTA. Corre SOLO las que dicen FALTA, en orden:
-- varias de las viejas (001 a 006) estan hechas para correr UNA sola vez y
-- fallan, o duplican filas, si se repiten. Las nuevas (007 en adelante) se
-- pueden repetir sin dano.
--
-- La 015 (edicion Express) agrega cuatro columnas a tenants (edicion,
-- modulos_habilitados, tipos_ecf_habilitados y cert_vence): su fila dice APLICADA
-- solo con las cuatro. Si dice FALTA porque quedo a medias, correrla de nuevo
-- completa las que faltan.
-- La 017 (edicion 'ambas') solo amplia el ENUM de tenants.edicion: su fila dice
-- APLICADA cuando el tipo de la columna ya trae el valor 'ambas'. Necesita la 015.
-- La 016 sigue reservada para el plan ITBIS (no esta escrita): no tiene fila aqui.
-- La 020 (permiso cobros al rol user) y la 029 (permisos de cuentas por cobrar y por pagar) son solo datos: no tienen fila. La 021 (Cobros de la plataforma a sus
-- tenants) crea cuatro tablas: su fila dice APLICADA con las cuatro y la UNIQUE uk_cobros_cliente_periodo.
-- La 022 (tenants que no son clientes) crea la tabla cobro_excluidos: su fila dice APLICADA con la tabla.
-- La 023 (empresas de un grupo que no pagan la mensualidad) crea la tabla cobro_sin_pago: su fila dice APLICADA con la tabla.
-- La 024 (el token de la DGII reutilizado entre emisiones) crea la tabla dgii_token_cache: su fila dice APLICADA con la tabla.
-- La 025 (el formato de cotizacion estandar como default) cambia el DEFAULT de tenants.cotizacion_formato: su fila dice APLICADA
-- cuando el default ya es estandar. Que los tenants app pasaran a estandar lo muestra el SELECT final de la propia 025.
-- La 026 (el contador mensual de lecturas de facturas por foto) crea la tabla ia_lectura_uso: su fila dice APLICADA con la tabla y sus 6 columnas.
-- La 027 (los ajustes del aviso de vencimiento y del bloqueo de emision de los tenants app) crea las tablas cobro_politica y
-- cobro_politica_empresa: su fila dice APLICADA con las dos y sus 9 columnas cada una.
-- La 028 (el usuario de un cliente que entra a mas de una empresa) crea la tabla user_tenants: su fila dice APLICADA con la tabla,
-- sus 3 columnas y sus 2 FK.
--
-- Solo mira information_schema: funciona aunque falte una tabla entera.
-- =============================================================================

SELECT m.migracion, m.archivo, m.que_revisa,
       CASE WHEN m.ok IS NULL THEN 'VER CONSULTA 2'
            WHEN m.ok THEN 'APLICADA'
            ELSE 'FALTA' END AS estado
FROM (
  SELECT '001' AS migracion, '001_add_origen_recepcion.sql' AS archivo,
         'columna ecf_recibidos.firma_subject' AS que_revisa,
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ecf_recibidos'
                   AND COLUMN_NAME = 'firma_subject') AS ok
  UNION ALL
  SELECT '002', '002_add_tenant_branding.sql',
         'columna tenants.pdf_accent_color',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
                   AND COLUMN_NAME = 'pdf_accent_color')
  UNION ALL
  SELECT '003', '003_add_roles_permissions.sql',
         'tablas roles y role_permissions',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('roles', 'role_permissions')) = 2
  UNION ALL
  SELECT '004+005', '004_add_inventory_permission.sql + 005_split_inventory_modules.sql',
         'son datos (permisos): ver la consulta 2 al final',
         NULL
  UNION ALL
  SELECT '006', '006_add_audit_logs.sql',
         'tabla audit_logs',
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs')
  UNION ALL
  SELECT '007', '007_username_global_unique.sql',
         'indice unico users.uq_users_username (y sin uq_users_tenant_username)',
         EXISTS (SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                   AND INDEX_NAME = 'uq_users_username')
         AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                   AND INDEX_NAME = 'uq_users_tenant_username')
  UNION ALL
  SELECT '008', '008_add_tenant_grupo.sql',
         'columna tenants.grupo_id',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
                   AND COLUMN_NAME = 'grupo_id')
  UNION ALL
  SELECT '009', '009_backfill_audit_login_tenant.sql',
         'tabla de respaldo audit_logs_backfill_009',
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs_backfill_009')
  UNION ALL
  SELECT '010', '010_add_unidades_medida_permite_decimales.sql',
         'columna unidades_medida.permite_decimales',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'unidades_medida'
                   AND COLUMN_NAME = 'permite_decimales')
  UNION ALL
  SELECT '011', '011_add_tenant_cotizacion_formato.sql',
         'columna tenants.cotizacion_formato',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
                   AND COLUMN_NAME = 'cotizacion_formato')
  UNION ALL
  SELECT '012', '012_pos.sql',
         'columnas tenants.pos_enabled y pos_equipos.bloqueos_seguidos + tablas pos_handoff_codes y pos_equipos',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
                   AND COLUMN_NAME = 'pos_enabled')
         AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pos_equipos'
                   AND COLUMN_NAME = 'bloqueos_seguidos')
         AND (SELECT COUNT(*) FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME IN ('pos_handoff_codes', 'pos_equipos')) = 2
  UNION ALL
  SELECT '013', '013_tenants_inventario_estricto.sql',
         'columna tenants.inventario_estricto',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
                   AND COLUMN_NAME = 'inventario_estricto')
  UNION ALL
  SELECT '014', '014_integracion_backup_estado_dgii.sql',
         'columna ecf_integracion_backup.estado_dgii',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ecf_integracion_backup'
                   AND COLUMN_NAME = 'estado_dgii')
  UNION ALL
  SELECT '015', '015_tenants_edicion.sql',
         'columnas tenants.edicion, modulos_habilitados, tipos_ecf_habilitados y cert_vence',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
            AND COLUMN_NAME IN ('edicion', 'modulos_habilitados', 'tipos_ecf_habilitados', 'cert_vence')) = 4
  UNION ALL
  SELECT '017', '017_tenants_edicion_ambas.sql',
         'tenants.edicion acepta el valor ambas',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants'
                   AND COLUMN_NAME = 'edicion' AND LOCATE('''ambas''', COLUMN_TYPE) > 0)
  UNION ALL
  SELECT '018', '018_integracion_request_log.sql',
         'tabla integracion_request_log',
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'integracion_request_log')
  UNION ALL
  SELECT '019', '019_users_acceso_global.sql',
         'columna users.acceso_global',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                   AND COLUMN_NAME = 'acceso_global')
  UNION ALL
  SELECT '021', '021_cobros_tenants.sql',
         'tablas cobro_config, cobros, cobro_pagos y cobro_recordatorios + indice unico uk_cobros_cliente_periodo',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios')) = 4
         AND (SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cobros'
                AND INDEX_NAME = 'uk_cobros_cliente_periodo') > 0
  UNION ALL
  SELECT '022', '022_cobro_excluidos.sql', 'tabla cobro_excluidos (los tenants que no son clientes de Cobros de tenants)',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cobro_excluidos') = 1
  UNION ALL
  SELECT '023', '023_cobro_sin_pago.sql', 'tabla cobro_sin_pago (las empresas de un grupo que no pagan la mensualidad)',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cobro_sin_pago') = 1
  UNION ALL
  SELECT '024', '024_dgii_token_cache.sql', 'tabla dgii_token_cache (el token de la DGII reutilizado entre emisiones)',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dgii_token_cache') = 1
  UNION ALL
  SELECT '025', '025_cotizacion_formato_estandar.sql', 'default estandar en tenants.cotizacion_formato (los tenants nuevos cotizan con estandar)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenants' AND COLUMN_NAME = 'cotizacion_formato'
            AND TRIM(BOTH '''' FROM COLUMN_DEFAULT) = 'estandar') = 1
  UNION ALL
  SELECT '026', '026_ia_lectura_uso.sql', 'tabla ia_lectura_uso (el contador mensual de lecturas de facturas por foto, 6 columnas)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ia_lectura_uso') = 6
  UNION ALL
  SELECT '027', '027_cobro_politica.sql', 'tablas cobro_politica y cobro_politica_empresa (los ajustes del aviso de vencimiento y del bloqueo de emision, 9 columnas cada una)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cobro_politica') = 9
         AND (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cobro_politica_empresa') = 9
  UNION ALL
  SELECT '028', '028_user_tenants.sql', 'tabla user_tenants (las empresas extra a las que entra un usuario de un cliente, 3 columnas y 2 FK)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_tenants') = 3
         AND (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
              WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME IN ('user_tenants_user_fk', 'user_tenants_tenant_fk')) = 2
) m
ORDER BY m.migracion;

-- -----------------------------------------------------------------------------
-- Consulta 2 (004 + 005): correrla SOLO si la 003 salio APLICADA (si no existe
-- role_permissions esta consulta da error, y eso ya dice que falta la 003).
-- Esperado si 004 y 005 estan aplicadas: permiso_inventory_legacy = 0 y
-- roles_user_sin_categories = 0 y roles_user_sin_warehouses = 0.
-- -----------------------------------------------------------------------------
-- SELECT
--   (SELECT COUNT(*) FROM role_permissions WHERE permission = 'inventory') AS permiso_inventory_legacy,
--   (SELECT COUNT(*) FROM roles r JOIN tenants t ON t.id = r.tenant_id
--     WHERE t.tipo = 'app' AND r.name = 'user'
--       AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission = 'categories')) AS roles_user_sin_categories,
--   (SELECT COUNT(*) FROM roles r JOIN tenants t ON t.id = r.tenant_id
--     WHERE t.tipo = 'app' AND r.name = 'user'
--       AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission = 'warehouses')) AS roles_user_sin_warehouses;

-- -----------------------------------------------------------------------------
-- Consulta 3: que base de datos usa cada tenant, para correr luego
-- tools/verificar_migraciones_tenant.sql dentro de cada una (solo tipo 'app';
-- los de tipo 'integracion' no tienen base propia).
-- -----------------------------------------------------------------------------
SELECT id, nombre, rnc, tipo, db_name FROM tenants ORDER BY id;

-- -----------------------------------------------------------------------------
-- Consulta 4 (edicion Express): las empresas que no son completa, para revisarlas
-- despues de aplicar la 015, de convertir una empresa o de restaurar un respaldo
-- de la master. Correrla SOLO si la fila 015 de arriba dice APLICADA: nombra
-- columnas de la 015 y en una master que no las tiene daria error (por eso va
-- comentada: para correrla quita el "-- " del principio de sus lineas y ejecutala
-- sola; la ultima consulta que se ejecuta de este archivo sigue siendo la 3).
-- Que mirar en cada fila (tools/verificar_express.php dice lo mismo y ademas
-- revisa los modulos, el certificado y los rangos de ecf):
--   edicion vacia ................... valor desconocido: la API la trata como completa, sin restricciones
--   tipos_vacios = 1 ................ la empresa no puede emitir nada (tipos NULL o vacio)
--   tipos_ecf_habilitados ........... solo 31, 32, 45 y 33, escritos exactos
--   pos_enabled = 1 ................. Express no tiene POS
--   cert_vence ...................... a 30 dias o menos, o ya pasada: renovar el certificado
-- -----------------------------------------------------------------------------
-- SELECT id, nombre, rnc, edicion, tipos_ecf_habilitados, modulos_habilitados, pos_enabled, cert_vence,
--        (tipos_ecf_habilitados IS NULL OR TRIM(tipos_ecf_habilitados) = '') AS tipos_vacios
-- FROM tenants WHERE edicion <> 'completa' ORDER BY id;
