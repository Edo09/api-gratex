# Gratex API — Estructura de Base de Datos

MySQL / MariaDB (InnoDB), accedido por el singleton PDO `src/Database.php` (negocio del
tenant) y `src/MasterDatabase.php` (master / routing).

El sistema es **multi-tenant (DB-per-tenant)** en producción. Hay **dos clases de base**:

- **Master (`gratex_master`)** — directorio de tenants + autenticación + datos globales.
  Cero datos de negocio. Esquema: `db/master_schema.sql` (+ `db/master_migrations/`).
- **DB del tenant** (ej. la de Gratex: `smhynzte_new_gratexdb`) — datos de negocio de
  **una** empresa: facturas, clientes, NCF, e-CF, gastos, etc. Esquema:
  `db/tenant_schema.sql` (+ `db/migrations/`).

> **Modo single-tenant (fallback):** con `MULTI_TENANT_ENABLED=false`, todo vive en una
> sola DB (la del tenant incluye también `users`/`api_tokens`/`landing_*`/`auth_*`). El
> esquema `tenant_schema.sql` por eso incluye esas tablas — sirven al fallback. En
> multi-tenant, la fuente de verdad de esas tablas es el master.

- **Charset:** tablas base `latin1`; tablas e-CF `utf8mb4` (`utf8mb4_unicode_ci`).
- Detalle de la arquitectura multi-tenant: [../architecture.md](../architecture.md).

---

## Master DB (`gratex_master`)

Fuente: `db/master_schema.sql`. Solo routing, auth y datos globales.

| Tabla | Para qué |
|---|---|
| `tenants` | Registro de cada empresa: `tipo` (app/integración), key+secret, credenciales DB cifradas, cert, ambiente, branding |
| `users` | Usuarios de login (+ `tenant_id`); email único global |
| `api_tokens` | Tokens de sesión (+ `tenant_id`); FK a `users` |
| `user_tenants` | Las empresas **extra** a las que un usuario de un cliente (que maneja más de una empresa) pasa su sesión con el selector de empresa: una fila por usuario y empresa; la de siempre es `users.tenant_id` y una fila con ella se ignora. FK a `users` y a `tenants` con CASCADE. Solo por SQL; el usuario con filas no se edita, borra ni cambia de rol desde la app y no abre Cobros de tenants (master_migration 028, ver [../modules/acceso-global.md](../modules/acceso-global.md)) |
| `landing_carousel` / `landing_services` | Contenido de marketing (global) |
| `auth_seeds` / `auth_tokens_emitidos` | Flujo semilla/token DGII entrante (global, antes de resolver tenant) |
| `ecf_integracion_backup` | Respaldo de e-CF emitidos por tenants `integracion` (sin DB propia), con el último estado de la DGII y el motivo de un rechazo (master_migrations/014) |
| `ecf_recibidos` (+ `tenant_id`) | Espejo: e-CF recibidos de tenants `integracion` |
| `aprobaciones_comerciales` (+ `tenant_id`) | Espejo: aprobaciones de tenants `integracion` |
| `unidades_medida` | Catálogo DGII de unidades de medida (compartido por todos los tenants) |
| `roles` / `role_permissions` | RBAC per-tenant: roles del tenant + sus permisos (ver [../modules/roles-permisos.md](../modules/roles-permisos.md)) |
| `audit_logs` | Bitácora de auditoría centralizada: quién hizo qué y cuándo (mutaciones, ciclo e-CF, auth), aislada por `tenant_id` (master_migration 006) |
| `pos_handoff_codes` | Códigos de traspaso de un solo uso (60 s) con los que el admin abre el POS desde la app; solo guarda el sha256 del código (master_migration 012) |
| `pos_equipos` | Equipos habilitados para el POS (token + caja) por tenant, con el bloqueo por PIN fallidos (master_migration 012) |
| `cobro_config` / `cobros` / `cobro_pagos` / `cobro_recordatorios` | Cobros de la **plataforma** a sus tenants: las mismas cuatro tablas del módulo Cobros de cada empresa, pero el cliente es un `tenants.id` (FK a `tenants`). Solo las usa la cuenta de soporte, por `/api/cobros-tenants` (master_migration 021, ver [../modules/cobros.md](../modules/cobros.md)) |
| `cobro_excluidos` | Los tenants que **no son clientes** de Cobros de tenants (se crearon solo para certificar, son de prueba): una fila por tenant (`client_id` PK, FK a `tenants` ON DELETE CASCADE, `motivo`, `user_id`). Solo marca: nada se borra y quitar la fila los devuelve a la lista (master_migration 022) |
| `cobro_sin_pago` | Las empresas de un **grupo** (`tenants.grupo_id`) que **no pagan** la mensualidad del grupo (solo certificaron): una fila por empresa (`client_id` PK, FK a `tenants` ON DELETE CASCADE, `motivo`, `user_id`). Sin fila = paga. Solo marca: nada se borra y quitar la fila la devuelve a las que pagan (master_migration 023) |
| `dgii_token_cache` | El token de la DGII (cifrado) que se **reutiliza** hasta 30 min en vez de un login por emisión: una fila por (ambiente, `base_url`, huella del `.p12`), con `token_hash` para descartarlo si la DGII lo rechaza, `vence_en` en segundos Unix y `usos` (logins ahorrados); sin FK a propósito. Lo escribe `DgiiTokenCache` (master_migration 024; ver [../integrations/dgii-ecf.md](../integrations/dgii-ecf.md#token-reutilizado-y-reintento-del-login)) |
| `ia_lectura_uso` | El contador **mensual** de lecturas de facturas por foto, por empresa: una fila por (`tenant_id`, `periodo` = mes `YYYY-MM` en hora de RD) con `usadas` (lecturas consumidas) y los tokens de entrada y de salida (**informativos**: no distingue qué proveedor respondió y cada uno cobra distinto); sin FK a propósito. Cada lectura la paga la plataforma: el código toma el cupo antes de llamar al proveedor de IA con un `UPDATE` condicional (`IaLecturaUso`, tope `IA_LECTURAS_MES_MAX`) y, sin esta tabla, la función queda apagada (master_migration 026; ver [../integrations/ia-proveedores.md](../integrations/ia-proveedores.md)) |
| `cobro_politica` / `cobro_politica_empresa` | Los **ajustes** del aviso de vencimiento y del bloqueo de emisión de los tenants `app`: `cobro_politica` es UNA fila (`id = 1`) con lo general (`aviso_activo`, `aviso_dias_antes`, `aviso_texto`, `bloqueo_activo` —apagado por defecto—, `bloqueo_dias_gracia`, `bloqueo_texto`) y `cobro_politica_empresa` la excepción de una empresa (`client_id` PK, FK a `tenants` ON DELETE CASCADE; `avisar`, `bloquear`, `dias_gracia`, `prorroga_hasta`, `motivo`; sin fila o con NULL = lo general). El estado de pago **no se guarda**: se calcula del cobro abierto más antiguo de la unidad, así que quitar un ajuste nunca deja un estado viejo (master_migration 027; ver [../modules/cobros.md](../modules/cobros.md)) |

### `tenants`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `nombre` | varchar(100) | |
| `rnc` | varchar(11) | UNIQUE |
| `api_key` | varchar(64) | UNIQUE — identificador público (integración) |
| `api_secret_hash` | varchar(64) | sha256 del `api_secret` (se muestra el secret una sola vez) |
| `tipo` | varchar(12) | `app` \| `integracion` |
| `grupo_id` | int NULL | Grupo de empresas de un mismo cliente: la credencial de cualquier tenant del grupo puede actuar por sus hermanos (el RNC del payload elige). `NULL` = aislado (master_migration 008) |
| `db_host`/`db_name`/`db_user` | varchar | Solo `app`; `db_name` UNIQUE |
| `db_pass_encrypted` | varbinary | AES-256-GCM: `iv(12)‖tag(16)‖ct` |
| `cert_path` | varchar(255) | `.p12` del tenant (`certificado_dgii/<rnc>/cert.p12`) |
| `cert_pass_encrypted` | varbinary | AES-256-GCM |
| `ambiente` | varchar(20) | `certecf` mientras certifica → `ecf` en producción (per-tenant) |
| `pdf_template` | varchar | `clasico`/`moderno`/`compacto`/`custom:tenant<id>` (master_migration 002) |
| `pdf_accent_color` | varchar(7) | `#RRGGBB` opcional |
| `cotizacion_formato` | varchar(40) | `gratex` (default) \| `ferreteria`: formato de cotización (master_migration 011). Solo por SQL; lo devuelve `GET /api/branding` |
| `pos_enabled` | tinyint(1) | Default 0. `1` = el tenant tiene el POS. Se activa solo por SQL (master_migration 012) |
| `inventario_estricto` | tinyint(1) | Default 0. `1` = la empresa bloquea facturas (e-CF y simples) que piden más de la existencia del sistema; `0` = vende sin existencia como siempre. Lo cambia un admin en Configuración (master_migration 013) |
| `edicion` | enum | `completa` (default, el sistema entero) \| `express` (solo el plan Express). Un valor distinto se trata como `completa` (master_migration 015) |
| `modulos_habilitados` | text NULL | Solo `express`: módulos permitidos, separados por coma. Solo puede quitar módulos del plan, nunca agregar. `NULL` o vacío = los cinco (master_migration 015) |
| `tipos_ecf_habilitados` | varchar(64) NULL | Solo `express`: tipos de e-CF que puede vender, separados por coma (`31`, `32`, `45` y `33` solo si se lista; ej. `31,32,45`). `NULL` o vacío = no puede emitir (master_migration 015) |
| `cert_vence` | date NULL | Vencimiento del certificado de la empresa. Informativa: nunca bloquea nada; la actualiza `tools/tenant_edicion.php` (master_migration 015) |
| `logo_path` | varchar | `logos/<tenant_id>.<ext>` |
| `webhook_url`/`webhook_secret_encrypted` | varchar/varbinary | Push de documentos entrantes (integración) |
| `activo` | tinyint(1) | |
| `created_at` | datetime | |

`users` y `api_tokens` conservan su forma (ver abajo) + columna `tenant_id`.

---

## DB del tenant — Tablas de negocio

Fuente: `db/tenant_schema.sql` (snapshot consolidado, base + migraciones 001–035).

| Tabla | Dominio |
|---|---|
| `clients` | Clientes (+ datos fiscales para e-CF) |
| `cotizaciones` / `cotizacion_items` / `cotizacion_ajustes` | Cotizaciones; el formato del tenant decide qué columnas usa (migración 026) |
| `conduces` / `conduce_items` / `conduce_secuencia` | Conduces de mercancía del formato Ferretería; ninguna fila se borra (migración 031) |
| `facturas` / `factura_items` | Facturas (+ tracking e-CF completo) |
| `factura_ajustes` | Cargos y abonos de una factura simple, solo en las empresas con la hoja de cotización Ferretería (migración 045) |
| `ncf_sequences` | Secuencias NCF / e-NCF como **rangos autorizados** por DGII |
| `emisor_config` | Config fiscal del emisor (fila única) |
| `ecf_recibidos` | e-CF entrantes de otros emisores (rol receptor) |
| `aprobaciones_comerciales` | Aprobaciones comerciales (ACECF) recibidas |
| `gastos` / `gasto_items` | Gastos menores y facturas de proveedores |
| `products` | Catálogo de productos/servicios (migración 012; + `category_id`/`warehouse_id` en 017) |
| `proveedores` | Directorio de proveedores (migración 013) |
| `categories` | Categorías de inventario (migración 017) |
| `warehouses` | Almacenes de inventario; default `Almacén Principal` (migración 017) |
| `auth_seeds` / `auth_tokens_emitidos` | Auth DGII (solo fallback single-tenant) |

---

## Tablas de autenticación

### `users` (master)
| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `name` / `last_name` | varchar(70) | |
| `email` | varchar(300) | único **global** (resuelve el tenant en el login) |
| `username` | varchar(50) | único **global** (login resuelve el tenant sin tenant_id; un username vive en un solo tenant) |
| `password` | varchar(255) | hash bcrypt |
| `role` | varchar(20) | default `user` |
| `acceso_global` | tinyint(1) | default 0. `1` = soporte: puede abrir sesión en cualquier empresa tipo app, activa y que no sea solo Express (`/api/auth/empresas`, `/api/auth/empresa`). Solo por SQL; no se edita, borra ni cambia de rol desde la app (master_migration 019, ver [../modules/acceso-global.md](../modules/acceso-global.md)) |
| `tenant_id` | int | tenant al que pertenece |

### `api_tokens` (master)
| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `user_id` | int | FK → users(id) CASCADE |
| `token_hash` | varchar(64) | UNIQUE, sha256 del token |
| `created_at` / `last_used` | datetime | `last_used` se actualiza en cada validación |
| `is_active` | tinyint(1) | default 1 |
| `tenant_id` | int | tenant del token = empresa de la sesión (sin huevo-gallina). Es el de `users.tenant_id`, salvo en un usuario con `acceso_global` o con filas en `user_tenants`, que puede tener sesiones en otras empresas |

---

## Tablas comerciales (DB del tenant)

### `clients`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `email` / `client_name` / `company_name` / `phone_number` | varchar | |
| `rnc` | varchar(11) | ID fiscal — requerido para E31 |
| `razon_social` | varchar(150) | |
| `direccion` / `municipio` / `provincia` | varchar | datos fiscales |

### `cotizaciones` / `cotizacion_items` / `cotizacion_ajustes` (025 + 026)
Cada tenant tiene un **formato de cotización** (`master.tenants.cotizacion_formato`,
master_migration 011; código en `src/Utils/Cotizacion/`). Las filas del formato original
(Gratex) dejan en `NULL` todas las columnas que agregó la 026.

`cotizaciones`: `id`, `code`, `formato` (varchar(40), `NULL` = gratex), `numero` (int unsigned,
UNIQUE `uk_cotizaciones_numero`: consecutivo `COT-000001`, `NULL` en Gratex), `date`,
`client_id` (nullable), `client_name` (nullable desde la 026), `subtotal` / `itbis`
(decimal(18,2): antes de ITBIS y suma del ITBIS de las líneas), `total` decimal(18,2) (025),
`user_id` (referencia a `master.users.id`, sin FK cross-DB), `updated_at`, `notas` (text, `NULL`: notas y
condiciones de la cotización, solo del formato `estandar`; migración 042).

`cotizacion_items`: `id`, `cotizacion_id` (FK CASCADE), `product_id` (FK `products` `ON DELETE SET
NULL`, índice `idx_cotizacion_items_product`; `NULL` = línea libre), `description`, `amount`
decimal(18,4), `quantity` decimal(12,3), `subtotal` decimal(18,2) (025), `unidad_medida` (código
DGII, ej. `43`), `indicador_facturacion` (1=ITBIS18 2=ITBIS16 3=ITBIS0 4=Exento),
`indicador_bien_servicio` (1=Bien 2=Servicio), `itbis_amount` decimal(18,2).

`cotizacion_ajustes` (026): `id`, `cotizacion_id` (FK `cotizaciones` CASCADE), `concepto`
varchar(30) (clave del formato; Ferretería: `cargos_bancarios`, `manejo_bancario`, `mano_obra`,
`abono`, `descuento`, `retencion_isr`), `monto` decimal(18,2). UNIQUE `uk_cotizacion_ajuste
(cotizacion_id, concepto)`; solo se guardan los montos distintos de cero. `descuento` (el
renglón "Descuento", se resta del Sub-total antes del ITBIS) no necesitó migración. Detalle:
[../modules/cotizaciones-formatos.md](../modules/cotizaciones-formatos.md).

### `conduces` / `conduce_items` / `conduce_secuencia` (031)
El conduce de mercancía del formato Ferretería: la nota de entrega que sale de una
cotización, o se crea sin ella, y no imprime precios. **Ninguna fila se borra:** Eliminar pone
`conduces.activo = 0`, y editar pone `activo = 0` a las líneas anteriores e inserta las
nuevas. Por eso un número `CON-…` nunca se vuelve a usar. Las tablas de cotizaciones no
cambian.

`conduces`: `id`, `numero` (int unsigned, UNIQUE `uk_conduces_numero`: consecutivo
`CON-000001`), `code` varchar(20), `date` datetime (índice `idx_conduces_date`),
`cotizacion_id` (mismo tipo que `cotizaciones.id`; FK `conduces_cotizacion_fk` `ON DELETE SET
NULL`, índice `idx_conduces_cotizacion`; `NULL` = sin cotización: se creó sin ella o la cotización se eliminó), `client_id`
(nullable, sin FK), `client_name` varchar(100) (nombre guardado, por si el cliente se borra),
`user_id` (referencia a `master.users.id`, sin FK cross-DB), `activo` tinyint(1) default 1
(índice `idx_conduces_activo`; 0 = eliminado), `created_at`, `updated_at`.

`conduce_items`: `id`, `conduce_id` (FK `conduce_items_conduce_fk` a `conduces` `ON DELETE
RESTRICT`), `product_id` (mismo tipo que `products.id`; FK `conduce_items_product_fk` `ON
DELETE SET NULL`, índice `idx_conduce_items_product`; `NULL` = línea libre), `description`
text, `quantity` decimal(12,3), `unidad_medida` varchar(10) default `'43'`, `amount`
decimal(18,4) (precio interno sin ITBIS, solo para Facturar: el conduce nunca lo imprime),
`indicador_facturacion`, `indicador_bien_servicio`, `activo` tinyint(1) default 1 (0 = línea
reemplazada por una edición). Índice `idx_conduce_items_conduce (conduce_id, activo)`.

`conduce_secuencia`: una sola fila (`id` = 1) con `ultimo` int unsigned, el último número
dado (la 031 y el snapshot la siembran con `(1, 0)`). Crear un conduce la bloquea
(`SELECT … FOR UPDATE`) y toma `GREATEST(ultimo, MAX(numero)) + 1`; el UNIQUE de `numero`
es la red de seguridad.

### `products` (migración 012)
Catálogo de productos/servicios del tenant: `id`, `nombre`, `descripcion`, `precio`,
`unidad_medida` (código DGII), `indicador_facturacion` (1=ITBIS18, 4=Exento, 2=16%,
3=Tasa cero, 0=No facturable), `indicador_bien_servicio`, `activo`, timestamps.
`precio` .. `precio_4` van **sin ITBIS** y con **4 decimales** desde la migración 029
(`DECIMAL(18,4)`): con 2, el precio de góndola no se recuperaba exacto (RD$10 → 8.47 → 9.99).

### `proveedores` (migración 013)
Directorio para autocompletar/gestionar proveedores: `id`, `rnc`, `nombre`, contacto…
Los gastos siguen guardando `rnc_proveedor`/`nombre_proveedor` inline (desnormalizado);
esta tabla es solo el directorio. El listado deriva `compras` desde `gastos`.

### `categories` / `warehouses` (migración 017 — Inventario)
`id`, `nombre` (UNIQUE), `descripcion?`, `estado` (1/0), `created_at`, `updated_at`. `products`
gana `category_id` (FK `categories` `ON DELETE SET NULL`, opcional) y `warehouse_id` (FK
`warehouses` `ON DELETE RESTRICT`, obligatorio). El texto libre `products.categoria` se migró a
`categories` y se eliminó. Cada empresa tiene un `Almacén Principal` por defecto. Detalle:
[../modules/inventario.md](../modules/inventario.md).

---

## Tablas de factura (núcleo e-CF)

### `facturas`
Columnas base + tracking e-CF (migraciones 001/003/005/006).

| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `no_factura` | varchar(50) | |
| `date` | datetime | default CURRENT_TIMESTAMP — INDEX `idx_facturas_date` (migración 043: el reporte de ventas lee por rango de fechas; no es puerta de despliegue) |
| `client_id` | int | nullable |
| `client_name` | varchar(100) | |
| `total` | decimal(18,2) | (025; antes 10,2) |
| `NCF` | varchar(50) | nullable tras 001 (facturas simples) |
| `user_id` | int | nullable (referencia a `master.users.id`, sin FK cross-DB) |
| **e-CF (001)** | | |
| `tipo_ecf` | varchar(2) | 31,32,33,34,41,43,44,45,46,47 |
| `e_ncf` | varchar(13) | UNIQUE con `ambiente_dgii`: `uk_e_ncf_amb (e_ncf, ambiente_dgii)` (migración 027; certificación y producción numeran aparte) |
| `track_id` | varchar(60) | TrackId DGII — INDEX |
| `estado_dgii` | varchar(40) | `PENDIENTE` (default heredado) · `PENDIENTE_ENVIO` (fila guardada, todavía sin enviar) · `ENVIO_INCIERTO` (enviada sin confirmación de la DGII) · `ENVIADO` · `EN_PROCESO` · `ACEPTADO` · `ACEPTADO_CONDICIONAL` · `RECHAZADO` · `NO_ENCONTRADO` · `ERROR`; `RFCE_` + estado (E32 < 250k); estado + `_ARCHIVADO` al reutilizar el número. 40 desde la migración 028. Las listas viven en `src/Utils/FacturacionElectronica/EstadosEcf.php` — INDEX |
| `codigo_seguridad` | varchar(10) | para QR / RI |
| `fecha_emision_dgii` | datetime | debe coincidir con `FechaHoraFirma` del XML |
| `ambiente_dgii` | varchar(20) | testecf/certecf/ecf |
| `xml_firmado` | mediumtext | XML firmado enviado |
| `respuesta_dgii` | text | última respuesta DGII (JSON). Mientras la fila está en vuelo guarda la meta del envío (nunca XML): `fase`, `desde`, `flujo`, `ambiente_secuencia`, `dispensado`, `rango_id`, `secuencia_valor`, `sin_rango` (solo ventas del POS que tomaron un número fuera de rango) y, en `ENVIO_INCIERTO`, además `fase_fallida`, `clase`, `error`, `resultado_parcial`, `intentos`. Se lee con `facturaModel::metaEnvio()` |
| **RFCE (003)** | | E32 < 250k |
| `rfce_xml` / `rfce_track_id` / `rfce_estado` / `rfce_respuesta` | | resumen |
| **Estado (005)** | | |
| `secuencia_utilizada` | tinyint(1) | DGII: false = e-NCF reutilizable |
| **Ref. nota (006)** | | E33/E34 |
| `ncf_modificado` | varchar(19) | e-NCF que modifica la nota |
| `fecha_ncf_modificado` | date | |
| `codigo_modificacion` | varchar(2) | 1=Anula 2=Texto 3=Montos 4=Contingencia 5=Ref consumo |
| `razon_modificacion` | varchar(90) | sale en la RI |

### `factura_items`
| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `factura_id` | int | FK → facturas(id) CASCADE |
| `description` | text | |
| `amount` | decimal(18,4) | precio unitario, hasta 4 decimales (025) |
| `quantity` | decimal(12,3) | default 1.000; decimales solo si la unidad lo admite (025) |
| `subtotal` | decimal(18,2) | (025) |
| `indicador_facturacion` | tinyint | (001) 0=No fact 1=ITBIS18 2=ITBIS16 3=ITBIS0 4=Exento |
| `indicador_bien_servicio` | tinyint | (001) 1=Bien 2=Servicio |
| `unidad_medida` | varchar(10) | (014) código DGII (43 = Unidad); columna "Und. Medida" de la RI |
| `itbis_amount` | decimal(18,2) | (001) |
| `isr_retencion_porcentaje` | decimal(5,2) NULL | (044) % de ISR retenido en la línea (E31, servicios); NULL = sin retención |
| `isr_retenido` | decimal(18,2) NULL | (044) monto de ISR retenido en la línea (`MontoISRRetenido`); NULL = sin retención |

### `factura_ajustes` (045)
Cargos y abonos de una **factura simple** (`tipo_ecf IS NULL`), solo para las empresas cuya hoja de
cotización es `ferreteria`. Una fila por concepto distinto de cero, como `cotizacion_ajustes`.

| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `factura_id` | int (el tipo de `facturas.id`) | FK → facturas(id) CASCADE |
| `concepto` | varchar(30) | `cargos_bancarios`, `manejo_bancario`, `mano_obra`, `abono` o `retencion_isr` |
| `monto` | decimal(18,2) | default 0.00; en `retencion_isr` es el monto calculado (5 % del Subtotal) |

UNIQUE `uk_factura_ajuste (factura_id, concepto)`. `facturas.total` guarda el Total (Subtotal + cargos
bancarios + manejo bancario + mano de obra); la retención y el abono no lo cambian. Reglas y cuentas:
`docs/api/facturas-simples.md`.

### `ncf_sequences` — rangos autorizados (migración 014)
Cada fila representa **un rango autorizado** por DGII para un tipo y ambiente.

| Columna | Tipo | Notas |
|---|---|---|
| `id` | int PK AI | |
| `type` | varchar(10) | tipo de comprobante |
| `prefix` | varchar(10) | |
| `current_value` | int | último número usado (próximo = +1) |
| `numero_desde` / `numero_hasta` | int | límites del rango (`numero_hasta` NULL = sin límite, fila legacy) |
| `no_solicitud` / `no_autorizacion` | varchar | identificadores DGII del rango |
| `fecha_vencimiento` | date | vencimiento del rango |
| `ambiente` | varchar(20) | secuencias **per-ambiente** (testecf/certecf/ecf) |
| `description` | varchar(100) | |
| `created_at` / `updated_at` | datetime | |

La emisión dispensa del rango ACTIVO (con capacidad y no vencido); al agotarse, falla con
error claro hasta registrar el siguiente rango (en el POS no falla: la venta toma el número siguiente
y espera ese rango, ver [../integrations/pos-write-ahead.md](../integrations/pos-write-ahead.md)).
Ver `POST /api/ncf/rangos` (registrar) y `PUT /api/ncf/rangos/{id}` (corregir) en [../api/facturas.md](../api/facturas.md).

Tipos B (legacy): `B01` Crédito Fiscal, `B02` Consumidor Final, `B14` Reg. Especiales, `B15` Gubernamental.
Tipos e-NCF: `E31` Crédito Fiscal, `E32` Consumo, `E33` Nota Débito, `E34` Nota Crédito,
`E41` Compras, `E43` Gastos Menores, `E44` Reg. Especiales, `E45` Gubernamental,
`E46` Exportaciones, `E47` Pagos al Exterior.

### `emisor_config`
Fila única (`id=1`) con los datos fiscales del emisor: `rnc`, `razon_social`,
`nombre_comercial`, `sucursal`, `direccion`, `municipio`, `provincia`, `telefono`,
`correo`, `website`, `actividad_economica`, `fecha_vencimiento_secuencia`.

---

## Tablas de receptor e-CF (rol receptor)

### `ecf_recibidos`
e-CF entrantes de otros emisores (URL de recepción DGII). Columnas clave: `track_id`
(UNIQUE), `tipo_ecf`, `e_ncf`, `rnc_emisor`, `razon_social_emisor`, `rnc_comprador`
(debe coincidir con el emisor_config), `monto_total`, `fecha_emision`, `fecha_recepcion`,
`estado` (RECIBIDO/EN_PROCESO/ACEPTADO/RECHAZADO/ERROR_FIRMA/ERROR_XSD), `codigo_resultado`,
`mensaje_resultado`, `xml_firmado`, `validacion_firma` (OK/INVALIDA/NO_VERIFICADA),
`ambiente` (migración 010), `origen` (migración 011), y las columnas salientes
`aprobacion_comercial*` (migración 009: tu decisión sobre cada e-CF recibido).

### `aprobaciones_comerciales`
Aprobaciones/rechazos (ACECF) que los compradores envían sobre **tus** facturas:
`factura_id` (nullable, soft link por `e_ncf`), `e_ncf`, `rnc_emisor` (tu RNC),
`rnc_comprador`, `estado_comercial`, `detalle_motivo`, `xml_firmado`, `validacion_firma`,
`ambiente`, `fecha_recepcion`.

> La diferencia entre `ecf_recibidos` y `aprobaciones_comerciales` (roles opuestos) está
> explicada en [../api/recepcion-aprobacion.md](../api/recepcion-aprobacion.md).

### `auth_seeds` / `auth_tokens_emitidos`
Semillas y tokens Bearer emitidos a consumidores autenticados (flujo DGII semilla→token).
En multi-tenant viven en el master; en el tenant existen para el fallback single-tenant.

---

## Tablas de gastos

### `gastos` (migraciones 007 + 008)
`id`, `categoria` (`gastos_menores`/`facturas_proveedores`), `tipo_gasto`, `ncf`,
`rnc_proveedor`, `nombre_proveedor`, `fecha`, `subtotal`, `itbis`, `total`,
`es_auto_emision`, `ambiente`, `user_id`, timestamps + (008) `estado_dgii`, `track_id`,
`codigo_seguridad`, `fecha_emision_dgii`, `xml_firmado`, `respuesta_dgii`,
`secuencia_utilizada`. UNIQUE `(rnc_proveedor, ncf)`.

### `gasto_items` (007 + 008/016/024)
`id`, `gasto_id` (FK CASCADE), `description`, `amount`, `quantity`, `subtotal`,
`itbis_amount` + (008) `indicador_facturacion`, `indicador_bien_servicio` + (016)
`unidad_medida` + (024) `product_id` (FK `products`, SET NULL).

Detalle del módulo: [../modules/gastos.md](../modules/gastos.md).

---

## Relaciones (DB del tenant)

```
clients      1───* cotizaciones / facturas / conduces  (client_id, nullable)
cotizaciones 1───* cotizacion_items               (FK CASCADE)
cotizaciones 1───* cotizacion_ajustes             (FK CASCADE, 026)
cotizaciones 1───* conduces                       (cotizacion_id, FK SET NULL, 031)
conduces     1───* conduce_items                  (FK RESTRICT, 031: nunca se borran)
facturas     1───* factura_items                  (FK CASCADE)
facturas     1───* factura_ajustes                (FK CASCADE, 045)
facturas     1───* aprobaciones_comerciales        (factura_id, soft link por e_ncf)
gastos       1───* gasto_items                     (FK CASCADE)
products     1───* cotizacion_items / factura_items / gasto_items / conduce_items  (product_id, SET NULL)
ncf_sequences / emisor_config / ecf_recibidos / proveedores / conduce_secuencia — standalone
```

En master: `users 1───* api_tokens` (FK CASCADE); `tenants` referenciado por `tenant_id`
(int suelto, sin FK cross-DB).

En master: `users 1───* user_tenants` y `tenants 1───* user_tenants` (FK CASCADE, master_migration 028): las empresas
extra a las que entra un usuario de un cliente.

---

## Fuentes de esquema y migraciones

| Artefacto | Para qué |
|---|---|
| `db/tenant_schema.sql` | Snapshot consolidado de la DB de tenant (base + 001–035). Lo aplica `tools/create_tenant.php` a tenants **nuevos** |
| `db/master_schema.sql` | Crea la DB master + tablas (instalaciones nuevas) |
| `db/migrations/NNN_*.sql` | Cambios incrementales para DBs de tenant **ya desplegados** (Gratex). Activas: 012–035 |
| `db/migrations/deprecated/001–011` | Ya consolidadas en `tenant_schema.sql` (2026-06-09). Historial; **no** correr en tenants nuevos |
| `db/master_migrations/NNN_*.sql` | Cambios incrementales del master |

Reglas de migración: ver [../../db/migrations/README.md](../../db/migrations/README.md).
Todas las migraciones son **aditivas**; las de DDL puro omiten transacción (auto-commit en MySQL 8).
