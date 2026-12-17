# Retención de ISR en el E31 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Una línea de servicio de un E31 acepta `isr_retencion_porcentaje`; el API calcula el monto, lo firma en el XML (por línea y en el total), lo guarda en `factura_items` y lo devuelve.

**Architecture:** Todo el cálculo vive en `EcfItemMapper` (el punto por donde pasan la app y la integración): `map()` resuelve el monto de cada línea y `totales()` suma `total_isr_retencion`. `ECFXmlBuilder` ya escribe el bloque `Retencion` y el total si los datos llegan, así que no se toca. Una validación común da el 422 en las dos rutas. La migración 044 agrega dos columnas opcionales a `factura_items`; el código solo las nombra cuando hay retención.

**Tech Stack:** PHP 8.3 (sin sintaxis 8.4+), MySQL, sin Composer. Pruebas en `tools/test_*.php` sin base de datos ni servidor.

**Spec:** `docs/superpowers/specs/2026-12-17-isr-retencion-e31-design.md`

## Global Constraints

- PHP 8.3 en producción: nada de sintaxis 8.4+. Sin Composer.
- Solo E31. Un porcentaje en otro tipo → 422. Un porcentaje en línea de producto (`indicador_bien_servicio = 1`) → 422.
- Porcentaje: número de 0 a 100 con hasta 2 decimales; `"10"` y `"10.5"` valen; `0`, `''` y `null` = sin retención.
- Monto = `round(base × porcentaje / 100, 2)`, base = lo que se guarda como `subtotal`: sin ITBIS y neta de descuento (`monto_neto` con precios con ITBIS incluido, `monto_item` si no; igual que `facturaController.php` donde arma `'subtotal'`).
- El XML lleva `IndicadorAgenteRetencionoPercepcion = 1` y `MontoISRRetenido` por línea, y `TotalISRRetencion` en el encabezado solo si la suma es mayor que 0. `MontoTotal` y `ValorPagar` no cambian.
- Un E31 sin porcentaje sale exactamente como hoy; un `monto_isr_retenido` mandado a mano sin porcentaje se respeta (integración actual, E41/E47). Si vienen los dos, manda el porcentaje.
- Migración **044** (última en origin/master: 043). Idempotente, con `@db`, y reflejada en `db/tenant_schema.sql`. Columnas `NULL`, filas viejas = sin retención. **No es puerta de despliegue**: el `INSERT` nombra las columnas solo cuando hay retención y la lectura usa `SELECT *`, así un tenant sin la 044 que no usa ISR no nota nada.
- Mensajes al usuario en español llano, sin nombres de tablas.
- **Git:** la copia local de `master` está atrasada y diverge de origin; `src/Controllers/facturaController.php` y `src/Models/facturaModel.php` ya tienen cambios sin commitear del dueño. Se edita el árbol de trabajo, pero cada commit lleva solo los hunks de esta tarea (compara con `git diff HEAD`, nunca archivos enteros) y se construye sobre `origin/master` con un índice temporal; se empuja a origin/main. Numerar migraciones desde origin. No ramas, no worktrees, no servidores.

## Review Focus

- **Reenvío** de un E31 rechazado que llevaba ISR: `armarInputReenvio` rearma los ítems desde lo guardado; sin el porcentaje, el reenvío sale sin retención y distinto del original. Se prueba en la Task 3 (función extraída).
- **Precios con ITBIS incluido** (`precios_incluyen_itbis`, POS e integración): la base es la parte neta, no el MontoItem. Task 1.
- **Descuento** de línea: la base es neta de descuento. Task 1.
- **Tenant sin la 044** y línea sin ISR: emisión y lectura de facturas no cambian. Task 3 (revisión de las sentencias) y la verificación en 003.
- **Porcentaje como texto o en los bordes** (`"10.5"`, `"abc"`, `100`, `100.01`, `-1`, `10.123`, `0`). Task 2.

---

### Task 1: Cálculo del ISR en `EcfItemMapper`

**Files:**
- Modify: `src/Utils/FacturacionElectronica/EcfItemMapper.php`
- Create: `tools/test_isr_retencion_e31.php`

**Interfaces:**
- Produces:
  - `EcfItemMapper::porcentajeIsr(array $raw): ?float` (público, estático): el `isr_retencion_porcentaje` de una línea como número, o `null` si falta, es `''`, `0` o no es numérico.
  - `EcfItemMapper::map()` agrega a cada línea mapeada `isr_retencion_porcentaje` (`?float`); con porcentaje, `monto_isr_retenido` (`float`) e `indicador_agente_retencion_percepcion = '1'` se resuelven aquí (ver Global Constraints).
  - `EcfItemMapper::totales()` agrega `total_isr_retencion` (`float`, 2 decimales) solo si hay alguna línea con porcentaje y la suma es mayor que 0. Acepta líneas crudas **o ya mapeadas** y da el mismo resultado.

- [ ] **Step 1: Escribir las pruebas que fallan** en `tools/test_isr_retencion_e31.php`, con el mismo arnés (`$chk`, `$xmlDe`, salida 1 si hay fallos) que `tools/test_ecf_montos_descuento.php`. Pruebas de esta tarea, con sus valores:
  - `map`: línea de servicio `precio_unitario '1000.00'`, `cantidad 1`, `isr_retencion_porcentaje '10'` → `monto_isr_retenido == 100.00`, `indicador_agente_retencion_percepcion == '1'`, `isr_retencion_porcentaje == 10.0`.
  - Con `descuento_monto 200` → `80.00`. `333.33` al `2` → `6.67`.
  - Con `$preciosConItbis = true`, `precio_unitario '1180.00'`, `indicador_facturacion 1`, porcentaje `2` → `20.00` (base neta 1000.00).
  - Porcentaje `'0'`, `''` y ausente → `monto_isr_retenido === null` e `indicador_agente_retencion_percepcion === null`.
  - Solo `monto_isr_retenido => 50` (sin porcentaje) → se queda en `50`. Porcentaje 10 y monto 50 a la vez → `100.00`.
  - `totales`: una línea de 1000 al 10 % y otra de 500 al 2 % → `total_isr_retencion == 110.00` y `monto_total` igual al de las mismas líneas sin porcentaje; sin porcentajes, la clave no existe.
  - Idempotencia: `totales(map($items))['total_isr_retencion']` es igual a `totales($items)['total_isr_retencion']`, con y sin `$preciosConItbis`.
  - XML E31 (arnés `$xmlDe`, con `totales` de `EcfItemMapper::totales`): con las dos líneas anteriores, `//Item/Retencion/IndicadorAgenteRetencionoPercepcion` vale `1` en ambas, `MontoISRRetenido` vale `100.00` y `10.00`, y `//Totales/TotalISRRetencion` vale `110.00`; sin porcentaje no hay `//Retencion` ni `TotalISRRetencion`. Además el XML se valida contra `samples/e-CF 31 v.1.0.xsd` con `DOMDocument::schemaValidate` y ningún error de libxml nombra `Retencion`, `MontoISRRetenido` ni `TotalISRRetencion`.

- [ ] **Step 2: Correr la prueba y ver que falla.** Run: `php tools/test_isr_retencion_e31.php`. Expected: sale con 1 y muestra `FALLO` en los casos de cálculo y totales.

- [ ] **Step 3: Implementar** `porcentajeIsr` y los cambios de `map()` y `totales()` en `EcfItemMapper.php`. En `map()` el monto se resuelve en un paso final, después del reparto de ITBIS incluido (la base de `preciosConItbis` sale de `monto_neto`). En `totales()`, cuando alguna línea trae porcentaje, la suma sale de `self::map($items, false, $preciosConItbis)` y solo cuenta las líneas con porcentaje.

- [ ] **Step 4: Correr la prueba y ver que pasa.** Run: `php tools/test_isr_retencion_e31.php`. Expected: sale con 0, todo `OK`.

- [ ] **Step 5: Que nada existente cambie.** Run: `php tools/test_ecf_montos_descuento.php && php tools/test_ecf_tipo_ingresos.php`. Expected: ambos salen con 0.

- [ ] **Step 6: Commit** (procedimiento de Git de Global Constraints): `feat(isr): el E31 calcula y firma la retencion de ISR por linea`.

---

### Task 2: Validación y 422 en las dos rutas

**Files:**
- Modify: `src/Utils/FacturacionElectronica/EcfItemMapper.php`, `src/Controllers/facturaController.php` (`emitirFacturaEcf`), `src/Utils/FacturacionElectronica/ECFEmissionService.php` (`prepararItemsIntegracion`)
- Test: `tools/test_isr_retencion_e31.php`

**Interfaces:**
- Consumes: `EcfItemMapper::porcentajeIsr` (Task 1).
- Produces: `EcfItemMapper::problemaIsrRetencion(array $items, string $tipoEcf): ?string` (público, estático): `null` si todo está bien o el texto de la primera línea con problema, empezando con `"Línea N: "` (N = `numero_linea` si viene, si no la posición). Reglas, en este orden, solo para líneas que traen el campo con un valor que no es vacío ni `0`: (1) no numérico, fuera de 0 a 100 o con más de 2 decimales; (2) `$tipoEcf` distinto de `'31'`; (3) `indicador_bien_servicio` (default 2, como `map`) distinto de 2.

- [ ] **Step 1: Escribir las pruebas que fallan** (mismo archivo): `problemaIsrRetencion` devuelve `null` para `'10'`, `10.5`, `100`, `0`, `''` y ausente; devuelve un texto que empieza con `Línea 1:` para `'abc'`, `-1`, `100.01`, `10.123`; devuelve texto para un E32 con porcentaje `10` y para una línea con `indicador_bien_servicio 1`; con la segunda línea mala dice `Línea 2:`. `ECFEmissionService::prepararItemsIntegracion` lanza `EcfUsuarioException` con un E31 cuya línea trae un porcentaje fuera de rango, y devuelve `items[0]['monto_isr_retenido'] == 100.00` y `totales['total_isr_retencion'] == 100.00` con un E31 válido al 10 % sobre 1000.00.

- [ ] **Step 2: Correr y ver que falla.** Run: `php tools/test_isr_retencion_e31.php`. Expected: FALLO en estas pruebas.

- [ ] **Step 3: Implementar** `problemaIsrRetencion`. En `emitirFacturaEcf`, justo después de `if (!assertUnidadesMedida($items)) { return; }`, responder `respond(false, $problema, 422)` y salir si hay problema. En `prepararItemsIntegracion`, al leer `$items` y antes de cualquier cálculo, lanzar `EcfUsuarioException` con el mismo texto como mensaje técnico y de usuario.

- [ ] **Step 4: Correr y ver que pasa.** Run: `php tools/test_isr_retencion_e31.php && php -l src/Controllers/facturaController.php && php -l src/Utils/FacturacionElectronica/ECFEmissionService.php`. Expected: salida 0 y "No syntax errors".

- [ ] **Step 5: Commit** solo con los hunks de esta tarea: `feat(isr): 422 si el porcentaje de ISR no es valido o no va en esa linea`.

---

### Task 3: Guardado, lectura y reenvío

**Files:**
- Create: `db/migrations/044_factura_items_isr_retencion.sql`
- Modify: `db/tenant_schema.sql`, `src/Models/facturaModel.php` (el `INSERT` de `reservarFacturaECF`, cerca de `INSERT INTO factura_items` con `pos_idempotency_key` más arriba, y `getFacturaItems`), `src/Controllers/facturaController.php` (el arreglo `'items'` de `$facturaInput` y `armarInputReenvio`), `tools/verificar_migraciones_tenant.sql`, `db/migrations/README.md`
- Test: `tools/test_isr_retencion_e31.php`

**Interfaces:**
- Consumes: ítems mapeados con `isr_retencion_porcentaje` y `monto_isr_retenido` (Task 1).
- Produces: columnas `factura_items.isr_retencion_porcentaje DECIMAL(5,2) NULL` y `factura_items.isr_retenido DECIMAL(18,2) NULL`; `getFacturaItems()` devuelve ambas; `armarInputReenvio()` vuelve a poner `isr_retencion_porcentaje` en cada ítem que lo tenía guardado.

- [ ] **Step 1: Escribir la migración 044** con el molde de `043_facturas_date_index.sql` (guardia de base, `SET @db := DATABASE();`, `information_schema`, `PREPARE/EXECUTE`, resultado final con las dos columnas). Cabecera con POR QUÉ, QUÉ HACE y CÓMO CORRERLA, y la nota de orden: **no es puerta de despliegue** (a diferencia de la 027, 028 y 030) pero hay que correrla en un tenant antes de que use ISR. Reflejar las dos columnas, con sus `COMMENT`, al final de `factura_items` en `db/tenant_schema.sql`; agregar la 044 al listado de `db/migrations/README.md` y su fila (`'044'`, columnas presentes) a `tools/verificar_migraciones_tenant.sql`, con su aviso de que no es puerta.

- [ ] **Step 2: Revisar el esquema.** Run: `php tools/check_tenant_schema_orden.php`. Expected: sin errores.

- [ ] **Step 3: Guardar.** En el arreglo `'items'` de `$facturaInput` (`facturaController.php`) agregar `'isr_retencion_porcentaje' => $item['isr_retencion_porcentaje'] ?? null` y `'isr_retenido' => $item['monto_isr_retenido'] ?? null` **solo cuando hay porcentaje** (si no, ambos `null`). En el `INSERT INTO factura_items` de `facturaModel.php` (el de la reserva e-CF) agregar `isr_retencion_porcentaje, isr_retenido` y sus parámetros únicamente si alguna línea de la factura trae porcentaje; sin porcentajes la sentencia queda idéntica a la de hoy.

- [ ] **Step 4: Leer.** En `getFacturaItems()` cambiar la lista de columnas por `SELECT * FROM factura_items WHERE factura_id = :factura_id ORDER BY id ASC` (así un tenant sin la 044 sigue leyendo).

- [ ] **Step 5: Reenviar.** Dentro del `foreach` de `armarInputReenvio`, si `$g['isr_retencion_porcentaje']` no es `null` ni `''`, agregar `$item['isr_retencion_porcentaje'] = (float) $g['isr_retencion_porcentaje']`. Para poder probarlo: como `facturaController.php` no se puede incluir en una prueba (manda cabeceras y enruta), mover `armarInputReenvio` y su ayudante `campoXmlReenvio` tal cual a una clase `FacturaReenvio` (`src/Utils/FacturacionElectronica/FacturaReenvio.php`, métodos estáticos `armarInput(array $f, array $guardadas, ?int $userId): array` y `campoXml(string $xml, string $tag): string`) y dejar en el controlador funciones delgadas con los mismos nombres que llaman a la clase. La prueba: una factura E31 rechazada con una línea guardada con `isr_retencion_porcentaje '10.00'` y otra con `NULL` produce un input cuya primera línea trae `isr_retencion_porcentaje == 10.0` y la segunda no trae la clave; pasar ese input por `EcfItemMapper::map` da `monto_isr_retenido == 100.00` para una base de 1000.00.

- [ ] **Step 6: Correr y ver que pasa.** Run: `php tools/test_isr_retencion_e31.php && php -l src/Models/facturaModel.php && php -l src/Controllers/facturaController.php`. Expected: salida 0 y "No syntax errors".

- [ ] **Step 7: Revisar a mano las sentencias.** Leer el diff del `INSERT` y comprobar que, sin porcentajes, el texto de la sentencia y el arreglo de parámetros son idénticos a los de antes (es lo que protege a los tenants sin la 044).

- [ ] **Step 8: Commit** solo con los hunks de esta tarea: `feat(isr): guardar y reenviar la retencion de ISR del E31 (migracion 044)`.

---

### Task 4: Documentación, migración en las bases y verificación final

**Files:**
- Modify: `docs/api/facturas.md` (sección "E31 — Factura de Crédito Fiscal"), `docs/api/referencia-endpoints-integracion.md` (tabla de tipos, fila del E31), `CLAUDE.md` solo si hace falta una línea (no se espera)

- [ ] **Step 1: Documentar** en `docs/api/facturas.md`: el campo `isr_retencion_porcentaje` por línea (0 a 100, hasta 2 decimales, solo servicios, solo E31), un ejemplo con una línea de 10 000.00 al 10 % (`monto_isr_retenido` 1 000.00, `total_isr_retencion` 1 000.00), que `MontoTotal` y `ValorPagar` no cambian, los 422 y el fundamento (formato e-CF de la DGII). Una línea equivalente en la fila del E31 de la referencia de integración.

- [ ] **Step 2: Correr la migración** con `tools/produccion-lectura/sql.php` (ruta absoluta, la lista de la línea 33; léela sin editarla) en la base demo `smhynzte_003` y repetirla para comprobar que es idempotente. Después, con el resultado de `tools/verificar_migraciones_tenant.sql`, comprobar que la 044 dice aplicada. Las demás bases de tenant se corren igual, una por una, y se reporta el resultado de cada una.

- [ ] **Step 3: Verificación final.** Run: `php tools/test_isr_retencion_e31.php && php tools/test_ecf_montos_descuento.php && php tools/test_ecf_tipo_ingresos.php && php tools/express_baseline.php --comparar`. Expected: todo en 0 y "sin diferencias" en la línea base (si dice que hay que recapturar porque entró una suite nueva, avisar; no recapturar con el árbol sucio).

- [ ] **Step 4: Commit** de la documentación: `docs(isr): retencion de ISR en el E31`. Empujar a origin/main y avisar al dueño de que **ya puede subir el API a cPanel**; recordarle que la pantalla del front (porcentaje por línea) está en el repo fiscalo, aparte.

- [ ] **Step 5: Pedirle al dueño la prueba manual** en la demo después de subir: emitir por `POST /api/facturas` un E31 con una línea de servicio de 1 000.00 al 10 %, abrir su XML y ver `MontoISRRetenido 100.00` y `TotalISRRetencion 100.00`, y consultar la factura para ver el porcentaje y el monto guardados.
