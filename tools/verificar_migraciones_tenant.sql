-- =============================================================================
-- verificar_migraciones_tenant.sql — SOLO LECTURA. No cambia nada.
--
-- Dice que migraciones de db/migrations/ (012 a 035, la 038, la 039, la 040, la 042, la 043, la 044, la 045, la 046 y la 047; la 036 y
-- la 037 estan reservadas y no tienen archivo ni fila; la 041, "Caja 1" por defecto, es
-- solo datos y tampoco tiene fila: este verificador solo lee information_schema y contar
-- filas de pos_cajas lo romperia en una base sin la 030) ya estan aplicadas en la
-- base de UN tenant. No existe una tabla que lleve ese registro (se corren a
-- mano), asi que cada fila busca en information_schema lo que su migracion deja
-- creado: una columna, una tabla, un indice o el tipo o ancho nuevo de una columna.
--
-- Uso: en phpMyAdmin entra a la base de la empresa (la lista de bases sale de
-- la ultima consulta de tools/verificar_migraciones_master.sql, columna
-- db_name) y ejecuta todo el archivo. Repite en la base de CADA empresa.
--
-- Cada fila dice APLICADA o FALTA. Corre SOLO las que dicen FALTA, en orden de
-- numero: varias (014, 016, 019, 020, 021, 023) fallan si se corren dos veces.
-- La 025, la 026, la 027, la 028, la 029, la 030, la 031, la 032, la 033, la 034, la 035, la 038, la 039, la 040, la 042, la 043, la 044, la 045, la 046 y la 047 si se pueden repetir sin dano.
-- La 043 (un indice) no es puerta de despliegue: si dice FALTA el reporte de ventas funciona igual, solo mas lento.
-- La 044 (la retencion de ISR de las lineas de un E31) tampoco: si dice FALTA todo emite y consulta igual, pero un E31 con retencion
-- no se puede guardar. Corrala en el tenant ANTES de que use ISR.
-- La 045 (la tabla de cargos y abonos de la factura simple) tampoco: si dice FALTA todo emite y consulta igual, pero en la empresa con la hoja de
-- Ferreteria (Ventura) guardar una factura con cargos o abonos falla. Corrala ahi ANTES de subir el API; en las demas va por paridad.
-- La 046 (cuentas por cobrar y por pagar) SI es puerta de despliegue: registrar una compra nombra gastos.tipo_pago. Corrala en
-- TODAS las bases de empresa ANTES de subir el API.
-- La 047 (como se pago un gasto, para la pantalla Pagos, y rnc_proveedor opcional) va tambien ANTES de subir el API. Si falta,
-- los gastos y las compras se registran igual sin la forma de pago, y un gasto menor sin proveedor no se puede guardar.
--
-- Las de db/migrations/deprecated/ no hacen falta: son anteriores al snapshot.
-- Solo mira information_schema: funciona aunque falte una tabla entera.
-- =============================================================================

-- La columna base dice en que base se evaluo: si dice information_schema (o
-- cualquier otra que no sea la del tenant), las filas no valen. Selecciona la
-- base del tenant y vuelve a correrlo.
SELECT DATABASE() AS base, m.migracion, m.archivo, m.que_revisa,
       IF(m.ok, 'APLICADA', 'FALTA') AS estado
FROM (
  SELECT '012' AS migracion, '012_add_products.sql' AS archivo,
         'tabla products' AS que_revisa,
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products') AS ok
  UNION ALL
  SELECT '013', '013_add_proveedores.sql',
         'tabla proveedores',
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'proveedores')
  UNION ALL
  SELECT '014a', '014_add_factura_items_unidad_medida.sql',
         'columna factura_items.unidad_medida',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_items'
                   AND COLUMN_NAME = 'unidad_medida')
  UNION ALL
  SELECT '014b', '014_ncf_rangos_autorizados.sql',
         'columna ncf_sequences.no_autorizacion + indice uq_type_amb_desde',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ncf_sequences'
                   AND COLUMN_NAME = 'no_autorizacion')
         AND EXISTS (SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ncf_sequences'
                   AND INDEX_NAME = 'uq_type_amb_desde')
  UNION ALL
  SELECT '016', '016_add_gasto_items_unidad_medida.sql',
         'columna gasto_items.unidad_medida',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gasto_items'
                   AND COLUMN_NAME = 'unidad_medida')
  UNION ALL
  SELECT '017', '017_add_inventory.sql',
         'tablas categories y warehouses + indice products.idx_products_warehouse',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('categories', 'warehouses')) = 2
         AND EXISTS (SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products'
                   AND INDEX_NAME = 'idx_products_warehouse')
  UNION ALL
  SELECT '018', '018_drop_clients_rnc_company_unique.sql',
         'clients sin indice UNIQUE en rnc ni en company_name',
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients')
         AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients'
                   AND COLUMN_NAME IN ('rnc', 'company_name') AND NON_UNIQUE = 0)
  UNION ALL
  SELECT '019', '019_add_product_precios.sql',
         'columna products.precio_4',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products'
                   AND COLUMN_NAME = 'precio_4')
  UNION ALL
  SELECT '020', '020_add_clients_descuento_credito.sql',
         'columna clients.permitir_credito',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients'
                   AND COLUMN_NAME = 'permitir_credito')
  UNION ALL
  SELECT '021', '021_add_tipo_pago_descuento_factura.sql',
         'columnas facturas.tipo_pago y factura_items.descuento_monto',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas'
                   AND COLUMN_NAME = 'tipo_pago')
         AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_items'
                   AND COLUMN_NAME = 'descuento_monto')
  UNION ALL
  SELECT '022', '022_add_inventory_movements.sql',
         'tablas inventory_adjustments e inventory_movements',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('inventory_adjustments', 'inventory_movements')) = 2
  UNION ALL
  SELECT '023', '023_add_factura_items_product_id.sql',
         'columna factura_items.product_id',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_items'
                   AND COLUMN_NAME = 'product_id')
  UNION ALL
  SELECT '024', '024_add_gasto_items_product_id.sql',
         'columna gasto_items.product_id',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gasto_items'
                   AND COLUMN_NAME = 'product_id')
  UNION ALL
  SELECT '025', '025_decimales_cantidades_precios.sql',
         'factura_items.quantity es decimal(12,3) y products.stock decimal(15,3)',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_items'
                   AND COLUMN_NAME = 'quantity' AND COLUMN_TYPE LIKE 'decimal(12,3)%')
         AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products'
                   AND COLUMN_NAME = 'stock' AND COLUMN_TYPE LIKE 'decimal(15,3)%')
  UNION ALL
  SELECT '026', '026_cotizaciones_formatos.sql',
         'tabla cotizacion_ajustes + columnas cotizaciones.numero y cotizacion_items.product_id',
         EXISTS (SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cotizacion_ajustes')
         AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cotizaciones'
                   AND COLUMN_NAME = 'numero')
         AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cotizacion_items'
                   AND COLUMN_NAME = 'product_id')
  UNION ALL
  SELECT '027', '027_e_ncf_unico_por_ambiente.sql',
         'indice unico facturas.uk_e_ncf_amb (e_ncf, ambiente_dgii)',
         EXISTS (SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas'
                   AND INDEX_NAME = 'uk_e_ncf_amb')
  UNION ALL
  SELECT '028', '028_estado_dgii_ancho.sql',
         'facturas.estado_dgii y gastos.estado_dgii de 40 o mas',
         EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas'
                   AND COLUMN_NAME = 'estado_dgii' AND CHARACTER_MAXIMUM_LENGTH >= 40)
         AND EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gastos'
                   AND COLUMN_NAME = 'estado_dgii' AND CHARACTER_MAXIMUM_LENGTH >= 40)
  UNION ALL
  SELECT '029', '029_precios_4_decimales.sql',
         'products.precio, precio_2, precio_3 y precio_4 son decimal(18,4)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products'
            AND COLUMN_NAME IN ('precio', 'precio_2', 'precio_3', 'precio_4')
            AND COLUMN_TYPE LIKE 'decimal(18,4)%') = 4
  UNION ALL
  SELECT '030', '030_pos.sql',
         'tablas pos_cajas, pos_empleados, pos_sesiones, pos_turnos, pos_caja_movimientos y product_barcodes + 4 columnas POS de facturas',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('pos_cajas', 'pos_empleados', 'pos_sesiones', 'pos_turnos',
                               'pos_caja_movimientos', 'product_barcodes')) = 6
         AND (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas'
            AND COLUMN_NAME IN ('turno_id', 'pos_empleado_id', 'pos_idempotency_key', 'envio_pendiente')) = 4
  UNION ALL
  SELECT '031', '031_conduces.sql',
         'tablas conduces, conduce_items y conduce_secuencia',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('conduces', 'conduce_items', 'conduce_secuencia')) = 3
  UNION ALL
  SELECT '032', '032_producto_imagen.sql',
         'columna products.imagen_path',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'imagen_path') = 1
  UNION ALL
  SELECT '033', '033_facturas_dias_credito.sql',
         'columna facturas.dias_credito',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas' AND COLUMN_NAME = 'dias_credito') = 1
  UNION ALL
  SELECT '034', '034_categorias_color.sql',
         'columna categories.color + indice unico uk_cat_color',
         (SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND INDEX_NAME = 'uk_cat_color') > 0
  UNION ALL
  SELECT '035', '035_clients_credito_por_defecto.sql',
         'DEFAULT 1 en clients.permitir_credito',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients' AND COLUMN_NAME = 'permitir_credito'
            AND TRIM(BOTH '''' FROM COLUMN_DEFAULT) = '1') = 1
  UNION ALL
  SELECT '038', '038_cobros.sql',
         'tablas cobro_config, cobros, cobro_pagos y cobro_recordatorios + indice unico uk_cobros_cliente_periodo',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios')) = 4
         AND (SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cobros'
            AND INDEX_NAME = 'uk_cobros_cliente_periodo') > 0
  UNION ALL
  SELECT '039', '039_clients_lista_precio.sql',
         'columna clients.lista_precio',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clients' AND COLUMN_NAME = 'lista_precio') = 1
  UNION ALL
  SELECT '040', '040_pos_empleados_usuario.sql',
         'pos_empleados.user_id (unico), pin_choques y pin_choque_at, y pin_hmac y pin_generado_at que admiten NULL',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pos_empleados'
            AND COLUMN_NAME IN ('user_id', 'pin_choques', 'pin_choque_at')) = 3
         AND (SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pos_empleados' AND INDEX_NAME = 'uk_pos_empleado_user') > 0
         AND (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pos_empleados'
            AND COLUMN_NAME IN ('pin_hmac', 'pin_generado_at') AND IS_NULLABLE = 'YES') = 2
  UNION ALL
  SELECT '042', '042_cotizacion_notas.sql',
         'columna cotizaciones.notas',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cotizaciones' AND COLUMN_NAME = 'notas') = 1
  UNION ALL
  SELECT '043', '043_facturas_date_index.sql',
         'indice idx_facturas_date sobre facturas(date) (no es puerta de despliegue)',
         (SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas' AND INDEX_NAME = 'idx_facturas_date') > 0
  UNION ALL
  SELECT '044', '044_factura_items_isr_retencion.sql',
         'factura_items.isr_retencion_porcentaje e isr_retenido, retencion de ISR de un E31 (no es puerta de despliegue)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_items'
            AND COLUMN_NAME IN ('isr_retencion_porcentaje', 'isr_retenido')) = 2
  UNION ALL
  SELECT '045', '045_factura_ajustes.sql',
         'tabla factura_ajustes: cargos y abonos de la factura simple (no es puerta de despliegue)',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_ajustes'
            AND COLUMN_NAME IN ('id', 'factura_id', 'concepto', 'monto')) = 4
         AND (SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'factura_ajustes' AND INDEX_NAME = 'uk_factura_ajuste') > 0
  UNION ALL
  SELECT '046', '046_cuentas.sql',
         'tablas cuentas_config, cuentas y cuenta_abonos + condicion de pago en gastos y ecf_recibidos (puerta de despliegue)',
         (SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('cuentas_config', 'cuentas', 'cuenta_abonos')) = 3
         AND (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE()
            AND ((TABLE_NAME = 'gastos' AND COLUMN_NAME IN ('tipo_pago', 'fecha_limite_pago'))
              OR (TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME IN ('tipo_pago', 'fecha_limite_pago', 'ncf_modificado', 'monto_neto')))) = 6
  UNION ALL
  SELECT '047', '047_gastos_metodo_pago.sql',
         'gastos.metodo_pago y rnc_proveedor opcional (un gasto menor sin proveedor); antes de subir el API',
         (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gastos'
            AND (COLUMN_NAME = 'metodo_pago' OR (COLUMN_NAME = 'rnc_proveedor' AND IS_NULLABLE = 'YES'))) = 2
) m
ORDER BY m.migracion;
