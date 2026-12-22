# db/migrations

Migraciones incrementales para DBs de **tenant** (tipo app) **ya desplegados**.

- Los tenants **nuevos** NO corren migraciones: `tools/create_tenant.php` aplica
  `db/tenant_schema.sql`, que es el snapshot completo consolidado (base + todas las
  migraciones ya incluidas, hasta la 047: la 036 y la 037 están reservadas, ver más abajo).
  Las migraciones sueltas activas (012–047, salvo la 036 y la 037, que están reservadas) son solo para DBs de tenant **ya desplegados**.
- Un cambio de esquema nuevo se hace en DOS lugares:
  1. `db/migrations/NNN_descripcion.sql` — para aplicar a mano en los DBs de
     tenant existentes (Gratex, etc.).
  2. `db/tenant_schema.sql` — reflejar el mismo cambio para tenants futuros, con
     los mismos nombres de índices y FKs. El snapshot no desactiva
     `FOREIGN_KEY_CHECKS`: la tabla referenciada por una FK debe crearse antes
     (p. ej. `products` va antes de `cotizacion_items`, `factura_items` y
     `gasto_items`). `php tools/check_tenant_schema_orden.php` lo revisa sin
     MySQL.
- Si la DDL de producción puede no ser la del repo, la migración se escribe
  idempotente: cada cambio se condiciona a `information_schema` y se ejecuta con
  `PREPARE/EXECUTE` (ver 018, 026, 027, 028, 029, 030, 031, 032, 033, 034, 035, 038, 039, 040, 042, 043, 044, 045, 046 y 047; en el master, 007, 008, 010, 011, 012, 013, 014, 015, 017, 018, 019, 020, 021, 022, 023, 024, 026, 027, 028 y 029).
- En phpMyAdmin, un `SELECT` sobre `information_schema` cambia la base actual a
  `information_schema` para las sentencias que siguen (la 028 falló así el
  2026-10-05: "#1109 - Unknown table 'FACTURAS' in information_schema"). Una
  migración que dependa de la base del tenant la fija en la PRIMERA sentencia,
  `SET @db := DATABASE();`, nombra todo con `@db` (`TABLE_SCHEMA = @db`,
  `` `', @db, '`.tabla `` en el SQL dinámico) y deja el `SELECT` de resultado
  para el final. Ver 028 y 031 (la 031 también nombra con `@db` las tablas de
  sus `REFERENCES`, y lee con SQL armado la fila que muestra al final: una
  tabla que quizá no se creó no se puede nombrar en el `SELECT` final).
- Desde la 029/030/031/032/033/034/035/038/039/040/041/042/043/044/045/046/047 (y la master 012) la segunda sentencia es una **guardia**: si
  `@db` es `information_schema` u otra base de sistema, o no tiene la tabla que
  la migracion espera, falla con `#1049 Unknown database 'ALTO_elige_la_base_...'`
  o `#1146 Table '<base>.<tabla>' doesn't exist` ANTES de tocar nada. Paso el
  2026-10-08 con la 029: phpMyAdmin seguia parado en information_schema despues
  de la migracion anterior. Los CREATE TABLE van antes de cualquier consulta a
  information_schema y todo lo posterior nombra la base con `@db` (probado
  inyectando un `USE information_schema` a mitad del lote).
- Cambios al **master** (`gratex_master`): `db/master_migrations/` (+ reflejar
  en `db/master_schema.sql` para instalaciones nuevas).

## Números reservados (2026-10-27)

Fiscalpoint Express reserva dos números antes de que existan sus archivos, para
que ningún otro plan los tome:

- **Tenant 036**: `db/migrations/036_facturas_idempotency.sql`. Agrega a
  `facturas` las columnas `idempotency_key CHAR(36) NULL` e
  `idempotency_hash CHAR(64) NULL`, y el índice
  `UNIQUE KEY uk_facturas_idem (idempotency_key)`.
- **Master 015**: `db/master_migrations/015_tenants_edicion.sql`. Agrega a
  `tenants` las columnas `edicion ENUM('completa','express') NOT NULL DEFAULT 'completa'`,
  `modulos_habilitados TEXT NULL`, `tipos_ecf_habilitados VARCHAR(64) NULL` y
  `cert_vence DATE NULL`.
- La master 014 es `014_integracion_backup_estado_dgii.sql`: la tomó integración en
  master el 2026-10-31, antes de que esta reserva llegara a master, y por eso la de
  Express es la 015. Una migración ya aplicada nunca se renumera.
- El plan ITBIS de facturas simples (todavía sin mergear) pidió master 013 (ya
  ocupada por `013_tenants_inventario_estricto.sql`) y tenant 036, así que al
  aterrizar toma master 016 y tenant 037.
- **Master 017**: `db/master_migrations/017_tenants_edicion_ambas.sql` (2026-11-02).
  Amplía `tenants.edicion` a `ENUM('completa','express','ambas')`: una empresa
  `ambas` usa la app completa Y Express (el dueño pidió que una empresa pueda
  usar las dos versiones; `express` limita a la empresa entera). Toma la 017 y
  no la 016 a propósito: la 016 sigue reservada para el plan ITBIS, que todavía
  no tiene archivo, y así ninguna reserva se renumera. Necesita la 015.
- **Master 019**: `db/master_migrations/019_users_acceso_global.sql` (2026-11-14).
  Agrega `users.acceso_global TINYINT(1) NOT NULL DEFAULT 0`: el usuario de soporte
  que entra a todas las empresas (`docs/modules/acceso-global.md`). No enciende a
  nadie. La 018 es `018_integracion_request_log.sql`; la 016 sigue reservada.
- Antes de crear una migración: `git fetch` y las dos listas, una por serie (con
  la barra final, que lista los archivos y no el directorio):
  `git ls-tree --name-only origin/master db/migrations/ | tail -4` (tenant) y
  `git ls-tree --name-only origin/master db/master_migrations/ | tail -2` (master).
  Un solo comando con los dos directorios no sirve: `git ls-tree` lista el master
  primero y `tail -4` solo alcanza el final del tenant.
- El tenant tiene dos 014 (`014_add_factura_items_unidad_medida.sql` y
  `014_ncf_rangos_autorizados.sql`) y ninguna 015; el master es otra serie, con
  su propia numeración.
- **Tenant 038**: `db/migrations/038_cobros.sql` (2026-11-16). Crea `cobro_config`,
  `cobros`, `cobro_pagos` y `cobro_recordatorios` (Cobros, `docs/modules/cobros.md`).
  Toma la 038 porque la 036 es de Express y la 037 del plan ITBIS: ninguna de las
  dos tiene archivo todavía, y un hueco en la numeración no rompe nada (cada base
  se revisa con `tools/verificar_migraciones_tenant.sql`, fila por fila). Va en la
  base de CADA empresa antes de subir el código de Cobros.
- **Master 020**: `db/master_migrations/020_cobros_permiso.sql` (2026-11-16). Solo
  datos: da el permiso `cobros` al rol de sistema `user` de las empresas app ya
  creadas (las nuevas lo reciben de `config/permissions.php`). La 016 sigue
  reservada para el plan ITBIS.
- **Master 021**: `db/master_migrations/021_cobros_tenants.sql` (2026-11-17). Cobros de la
  PLATAFORMA a sus tenants: las mismas cuatro tablas del modulo Cobros (`cobro_config`,
  `cobros`, `cobro_pagos`, `cobro_recordatorios`), pero en la master y con FK a `tenants` (el
  cliente es un tenant). Solo las usa la cuenta de soporte (acceso global) por
  `/api/cobros-tenants`; no hay migracion de tenant. Va ANTES de subir el codigo que la usa.
- **Master 022**: `db/master_migrations/022_cobro_excluidos.sql` (2026-11-18). La tabla
  `cobro_excluidos` de Cobros de tenants: marca los tenants que NO son clientes (los que se
  crearon solo para certificar, los de prueba) para que no salgan en la pestana Clientes; no
  borra nada. Va ANTES de subir el codigo que la usa: el directorio de tenants la consulta.
- **Master 023**: `db/master_migrations/023_cobro_sin_pago.sql` (2026-11-19). La tabla
  `cobro_sin_pago` de Cobros de tenants: marca las empresas de un GRUPO (`tenants.grupo_id`) que NO
  pagan la mensualidad del grupo (solo certificaron); sin fila = paga; no borra nada. Va ANTES de
  subir el codigo que la usa: cada consulta de Cobros de tenants la lee, y sin la tabla responde 500.
- **Master 024**: `db/master_migrations/024_dgii_token_cache.sql` (2026-11-28). La tabla
  `dgii_token_cache`: el token de la DGII, cifrado, para reusarlo hasta 30 min en vez de hacer un login por
  emision (el servicio de autenticacion de la DGII dejo caer ~2 de cada 3 conexiones ese dia). Antes o
  despues de subir el codigo: sin la tabla el cache se apaga solo y cada login va a la DGII como antes.
  Pide `MASTER_ENCRYPTION_KEY` en el `.env` (ya esta: cifra las credenciales de los tenants).
- **Master 025**: `db/master_migrations/025_cotizacion_formato_estandar.sql` (2026-11-30). Pone
  `tenants.cotizacion_formato` en `DEFAULT 'estandar'` y pasa a `estandar` a los tenants `app` que
  estan en `gratex`, salvo Gratex (id 1): hoy los ids 5, 9, 17 y 20. Es **el interruptor** del formato
  `estandar`: va al FINAL, despues de la tenant 042 y de subir el API y el front. Son un `ALTER` y un
  `UPDATE` repetibles sin `PREPARE`, asi que no esta en la lista de las idempotentes con `PREPARE`.
- **Master 026**: `db/master_migrations/026_ia_lectura_uso.sql` (2026-12-12). La tabla
  `ia_lectura_uso`: el contador mensual, por empresa, de lecturas de facturas por foto (cada lectura la paga la
  plataforma y tiene tope: `IA_LECTURAS_MES_MAX`, 100 por defecto). Va ANTES de subir el codigo que la usa y de
  abrir la funcion: sin la tabla el contador queda apagado y no se lee nada (una sola linea `[IaLecturaUso]` en el
  `error_log`), al reves del cache de tokens, que sigue sin cache. Sin FK a proposito. Reversa: `DROP TABLE
  ia_lectura_uso`. No hay migracion de tenant.
- **Master 027**: `db/master_migrations/027_cobro_politica.sql` (2026-12-14). Las tablas `cobro_politica` (una fila
  con lo general) y `cobro_politica_empresa` (la excepcion de cada empresa) del aviso de vencimiento y del bloqueo de
  emision de los tenants `app`: solo ajustes, el estado de pago se calcula del cobro abierto. Crea las dos tablas y la
  fila general (`INSERT IGNORE`; el bloqueo nace apagado) y no borra nada. Antes o despues de subir el codigo que las
  usa: sin ellas el codigo falla abierto (ni banner ni bloqueo). Reversa: `DROP TABLE cobro_politica_empresa` y
  `DROP TABLE cobro_politica`. No hay migracion de tenant.
- **Master 028**: `db/master_migrations/028_user_tenants.sql` (2026-12-18). La tabla `user_tenants`: las empresas
  EXTRA a las que un usuario de un cliente (que maneja mas de una empresa) pasa su sesion con el selector de empresa,
  con su mismo rol y sin los poderes de soporte (`docs/modules/acceso-global.md`, «Usuario con varias empresas»). La
  de siempre sigue siendo `users.tenant_id`. Va ANTES de subir el codigo que la lee: sin la tabla nadie es miembro (el
  login y las sesiones de todos salen como siempre, con una sola linea `[AccesoGlobal]` en el `error_log`) y no se
  revoca ningun token. Solo crea la tabla. Reversa: `DROP TABLE user_tenants`. No hay migracion de tenant: nada que
  correr en las bases de las empresas.
- **Tenant 039**: `db/migrations/039_clients_lista_precio.sql` (2026-11-18). Agrega la
  columna `clients.lista_precio` (la lista de precio por defecto del cliente, 1 a 4;
  NULL = preguntar cada vez). Toma la 039 porque la 036 es de Express, la 037 del plan
  ITBIS y la 038 de Cobros. Va en la base de CADA empresa antes de subir el API que
  guarda la lista.
- **Tenant 040**: `db/migrations/040_pos_empleados_usuario.sql` (2026-11-19). Prepara
  `pos_empleados` para los usuarios de FiscalPoint como empleados del POS: agrega
  `user_id` (único; el usuario del master), deja `pin_hmac` y `pin_generado_at` nulos
  (NULL = PIN pendiente: el usuario lo crea al entrar al POS) y agrega `pin_choques` y
  `pin_choque_at` (el límite de PIN elegidos que ya usa otro empleado). Toma la 040
  porque la 036 es de Express, la 037 del plan ITBIS, la 038 de Cobros y la 039 de las
  listas de precio. Va en la base de CADA empresa **antes** de subir el API: el API nuevo
  nombra `user_id` en toda consulta de empleados y, sin la columna, el POS no entra.
- **Tenant 041**: `db/migrations/041_pos_caja_por_defecto.sql` (2026-11-24). Crea la caja
  "Caja 1" del POS en la empresa que no tiene ninguna (`INSERT … WHERE NOT EXISTS (SELECT 1
  FROM pos_cajas)`); una caja se renombra y se desactiva pero no se borra, así que no
  reaparece. Es **solo datos**: no tiene fila en `tools/verificar_migraciones_tenant.sql`
  (el verificador solo lee `information_schema` y contar filas lo rompería en una base sin
  la 030; mismo caso que la master 020), y su resultado es la última consulta del archivo.
  Toma la 041 porque la 040 es de los usuarios como empleados del POS. Va en la base de CADA
  empresa; no depende del código del API.
- **Tenant 042**: `db/migrations/042_cotizacion_notas.sql` (2026-11-30). Agrega
  `cotizaciones.notas TEXT NULL`: las notas y condiciones que imprime el papel del formato
  `estandar` (`docs/specs/cotizacion-formato-estandar.md`). Toma la 042 porque la 040 y la 041
  son del POS. Va en la base de CADA empresa y es compuerta de las cuatro que pasan a
  `estandar` (master 025); en las demás (Gratex, Ferretería) va por paridad con
  `db/tenant_schema.sql`: su código no nombra la columna, solo el formato `estandar` la escribe.
- **Tenant 043**: `db/migrations/043_facturas_date_index.sql` (2026-12-08). Agrega el índice
  `idx_facturas_date` sobre `facturas(date)`: el reporte de ventas
  (`docs/specs/reporte-ventas-ampliado.md`) lee las facturas de un rango de fechas y, sin el
  índice, recorre toda la tabla. **No es compuerta de despliegue**: el reporte funciona sin el
  índice, solo más lento, así que (a diferencia de la 027, la 028 y la 030) puede correrse antes
  o después de subir el código. No toca datos; va en la base de CADA empresa y tiene fila en
  `tools/verificar_migraciones_tenant.sql`.
- **Tenant 044**: `db/migrations/044_factura_items_isr_retencion.sql` (2026-12-17). Agrega a
  `factura_items` `isr_retencion_porcentaje` (DECIMAL(5,2)) e `isr_retenido` (DECIMAL(18,2)), ambas
  `NULL`: la retención de ISR por línea de un E31 (`docs/superpowers/specs/2026-12-17-isr-retencion-e31-design.md`).
  **No es compuerta de despliegue**: el código nombra las columnas solo cuando una factura trae
  retención y lee las líneas con `SELECT *`, así que una base sin la 044 emite y consulta como siempre
  (a diferencia de la 027, la 028 y la 030). Hay que correrla en un tenant ANTES de que use ISR: sin
  ella, emitir un E31 con retención falla al guardar la fila, antes de enviar nada a la DGII. Va en la
  base de CADA empresa y tiene fila en `tools/verificar_migraciones_tenant.sql`.
- **Tenant 045**: `db/migrations/045_factura_ajustes.sql` (2026-12-18). Crea la tabla `factura_ajustes`
  (`factura_id`, `concepto`, `monto`; `UNIQUE (factura_id, concepto)`; FK a `facturas` con `ON DELETE CASCADE`):
  los cargos y abonos de una factura simple (cargos bancarios, manejo bancario, mano de obra, abono y retención
  de renta), una fila por concepto distinto de cero, como `cotizacion_ajustes` de la 026
  (`docs/superpowers/specs/2026-12-18-factura-simple-cargos-abonos-design.md`). **No es compuerta de despliegue**:
  el código nombra la tabla solo para las empresas cuya hoja de cotización es `ferreteria` (hoy Ventura), así que
  una base sin la 045 emite y consulta como siempre. En esas empresas hay que correrla ANTES de subir el API: sin
  ella, guardar una factura con cargos o abonos falla y al consultar una factura salen sin ellos. En las demás va
  por paridad. Va en la base de CADA empresa y tiene fila en `tools/verificar_migraciones_tenant.sql`.
- **Tenant 046**: `db/migrations/046_cuentas.sql` (2026-12-22). Crea `cuentas_config`, `cuentas` y `cuenta_abonos`
  (cuentas por cobrar y por pagar, una por documento; `docs/specs/cuentas-por-cobrar-pagar.md`) y agrega la condición de
  pago a `gastos` (`tipo_pago`, `fecha_limite_pago`) y lo que se lee del XML a `ecf_recibidos` (`tipo_pago`,
  `fecha_limite_pago`, `ncf_modificado`, `monto_neto`). **Es compuerta de despliegue**: registrar una compra nombra
  `gastos.tipo_pago`, así que se corre en TODAS las bases de empresa (y la master 029, los permisos) ANTES de subir el
  API. Las tablas exigen InnoDB en `facturas`, `gastos`, `ecf_recibidos` y `clients`; sus columnas se agregan igual.
  Va en la base de CADA empresa y tiene fila en `tools/verificar_migraciones_tenant.sql`.
- **Tenant 047**: `db/migrations/047_gastos_metodo_pago.sql` (2026-12-22). Agrega `gastos.metodo_pago` (cómo se pagó una
  compra de contado o un gasto menor; pantalla Pagos, `docs/specs/pagos-a-proveedores.md`) y deja `gastos.rnc_proveedor`
  opcional: la API guarda `NULL` en un gasto menor sin proveedor y la columna era `NOT NULL` en todas las bases menos la de
  Gratex, así que ese gasto no se podía guardar. Se corre antes de subir la API. Una base sin ella registra igual, sin la
  forma de pago (se guarda en un UPDATE aparte). Va en la base de CADA empresa y tiene fila en
  `tools/verificar_migraciones_tenant.sql`.
- Los encabezados que dicen "hasta la 047" (este README y `db/tenant_schema.sql`) cuentan la
  038, la 039, la 040, la 041, la 042, la 043, la 044, la 045, la 046 y la 047, que sí tienen archivo; `tools/verificar_migraciones_tenant.sql`
  llega hasta la 047 (la 041 no tiene fila).
  Siguen sin nombrar la 036 ni la 037: un snapshot o un verificador no debe nombrar
  una migración cuyo archivo no existe. Los planes de Express que crean la master
  015 y la tenant 036 los suben junto con el SQL; mientras tanto, este bloque y
  `tools/test_express_reservas.php` llevan la reserva.

## deprecated/

Migraciones 001–011, ya consolidadas dentro de `tenant_schema.sql` (2026-06-09).
Se conservan como historial de los DBs que se actualizaron incrementalmente.
NO ejecutarlas en tenants nuevos.
