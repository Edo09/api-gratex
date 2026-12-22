# Pagos a proveedores — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un menú «Pagos» con todo lo pagado a proveedores (abonos, compras de contado y gastos menores), filtrado por proveedor, factura y fecha, desde donde se registran y anulan pagos.

**Architecture:** La API arma la lista al leer: junta los abonos de las cuentas por pagar con lo pagado al registrarlo (compras de contado y gastos menores); no hay tabla de pagos ni nada nuevo que sincronizar. La forma de pago de una compra de contado o un gasto es una columna nueva de `gastos`. La web agrega la pantalla y reutiliza el formulario de abono.

**Tech Stack:** PHP 8.3 sin Composer, MySQL (pruebas en SQLite en memoria); React 18, TypeScript, TanStack Query, Zod 4, sonner.

**Spec:** `docs/specs/pagos-a-proveedores.md` (aprobado el 2026-12-22)

## Global Constraints

- PHP 8.3 (sin sintaxis de 8.4; el PHP local es 8.5), MySQL, sin Composer.
- La migración va primero: 047 en las seis bases de tenant antes de subir la API. La API la sube el usuario a mano; la web sale sola al empujar a `main`, así que se empuja cuando la API ya está arriba.
- Permiso `cuentas-pagar`; ningún permiso ni migración de master nuevos.
- El XML del e-CF no cambia.
- Sin UNION ni comparaciones de texto entre tablas distintas en SQL (las bases reales pueden mezclar collations y las pruebas son SQLite).
- Dinero en centavos enteros. «Hoy» es la fecha de la República Dominicana.
- Textos exactos: menú «Pagos», título «Pagos a proveedores», botón «Registrar pago», pregunta «¿Cómo se pagó?», totales «Pagado» y «Retenciones y notas de crédito».
- Commits locales en la rama `cuentas` de cada repo; nada se empuja ni se corre en producción sin el visto bueno del usuario.
- `.php` en LF; `.md` en CRLF.

## Review Focus

1. Una E41, E43 o E47 que la DGII no aceptó y se registró otra vez: la rechazada (también si se pasó a contado) sale tachada y no suma. (Tarea 2)
2. Compra de contado cuyo e-CF llegó a crédito (mismo RNC y NCF): se debe; no sale como pagada. (Tarea 2)
3. Una base sin la 047: registrar, emitir y cambiar la condición funcionan como hoy. (Tarea 1)
4. Un pago hecho en una cuenta que después quedó anulada y se volvió a registrar no suma dos veces. (Tarea 2)
5. Un proveedor que solo llegó por e-CF recibido (no está en el catálogo): se puede filtrar y pagarle. (Tareas 2, 4 y 5)

## Decisiones tomadas al planificar (revísalas)

1. Las compras de contado salen desde la fecha de arranque, como las cuentas: antes de ella «contado» era el valor por defecto y no dice si se pagó.
2. Lo pagado a una cuenta anulada se ve tachado y no suma.
3. Una compra marcada a crédito cuyo e-CF recibido dice contado no sale en ningún lado (hoy tampoco sale en «Por pagar»).
4. Una E41, E43 o E47 que la DGII no aceptó sale tachada y no suma.
5. La lista de proveedores del filtro sale de los pagos, y «Registrar pago» busca entre las facturas pendientes (por proveedor o número): así salen también los que no están en el catálogo.
6. (Pedido del usuario durante la construcción) Los gastos menores salen como pagados al registrarse, y también se les pregunta cómo se pagaron (Efectivo preseleccionado).

---

## API (`api-gratex`, rama `cuentas`)

### Task 1: Forma de pago de las compras de contado

**Files:**
- Create: `db/migrations/047_gastos_metodo_pago.sql` (idempotente, con la guarda de `information_schema` de la 046)
- Modify: `db/tenant_schema.sql` (`gastos.metodo_pago VARCHAR(20) NULL`, después de `fecha_limite_pago`), `tools/verificar_migraciones_tenant.sql` (fila de la 047), `src/Utils/Gastos/GastoCondicion.php`, `src/Models/gastoModel.php`
- Test: `tools/test_cuentas.php`

**Interfaces:**
- Produces: `GastoCondicion::METODOS_CONTADO = ['efectivo', 'transferencia', 'cheque', 'tarjeta']`
- Produces: `GastoCondicion::leer()` agrega `'metodo_pago' => ?string` a su resultado (contado de E31/E33/E41/E43/E47; a crédito, en una E34 o sin método: `null`)
- Produces: `GastoCondicion::guardarMetodo(PDO $db, int $gastoId, ?string $metodo): void` — UPDATE aparte; si la columna no existe, lo anota en `error_log` y sigue; cualquier otro error se relanza (quien lo llama después de guardar la compra lo anota y no la devuelve como error)

- [ ] **Step 1: Pruebas que fallan** (parte de la condición en `tools/test_cuentas.php`; las aserciones que comparan el arreglo de `leer` completo ganan la clave nueva)

```php
$leer(['tipo_pago' => 1, 'metodo_pago' => 'transferencia'])[1]['metodo_pago'] === 'transferencia'
$leer(['tipo_pago' => 1])[1]['metodo_pago'] === null
$leer(['tipo_pago' => 1, 'metodo_pago' => 'retencion']) === ['error', CuentaReglas::MSG_METODO, 422]
$leer(['tipo_pago' => 2, 'metodo_pago' => 'cheque'])[1]['metodo_pago'] === null
```
Más: `cambiar` contado→contado guarda `cheque`; contado→crédito deja `metodo_pago` en NULL; con `ALTER TABLE gastos DROP COLUMN metodo_pago`, `guardarMetodo` y `cambiar` no lanzan y la condición queda guardada; en la fuente de `persistGasto`, `guardarMetodo(` aparece después del `commit()`.

- [ ] **Step 2:** Run: `php -d extension=php_pdo_sqlite.dll tools/test_cuentas.php` → las nuevas en `[FALLA]`.
- [ ] **Step 3: Implementar.** `createGasto` pone `metodo_pago` de la condición en `$g`; `persistGasto` llama a `guardarMetodo` después del `commit()`, en su propio `try/catch` que solo anota (una compra ya guardada, o una E41/E47 ya emitida, nunca se devuelve como error por la forma de pago); `cambiar` lo llama con el método nuevo, o `null` a crédito.
- [ ] **Step 4:** Run: la misma suite → `N de N pruebas OK` (hoy 194).
- [ ] **Step 5:** `git add` de los seis archivos; `git commit -m "feat(compras): forma de pago de las compras de contado (047)"`

### Task 2: La lista de pagos

**Files:**
- Modify: `src/Utils/Cuentas/CuentaReglas.php`, `src/Models/cuentaModel.php`, `src/Controllers/cuentasController.php`, `docs/modules/cuentas.md`
- Test: `tools/test_cuentas.php` (parte nueva y `pagos.json` en la parte de `--fixtures`)

**Interfaces:**
- Consumes: `gastos.metodo_pago` (Task 1), `CuentaReglas::claveCompra`, `cuentaModel::sincronizar()`
- Produces: `GET /api/cuentas-pagar/pagos?proveedor_rnc=&proveedor=&documento=&desde=&hasta=&page=&pageSize=` (en `cuentas-cobrar` la ruta no existe)
- Produces: `CuentaReglas::validarFiltrosPagos(array $q): array` (`desde` > `hasta` → 422 «La fecha «Desde» no puede ser posterior a «Hasta».»)
- Produces: `cuentaModel::pagos(array $filtros): array` → `['success', ['filas' => [...], 'totales' => ['pagado' => '0.00', 'no_monetario' => '0.00'], 'proveedores' => [['nombre' => string, 'rnc' => ?string]], 'pagination' => [...]]]`; el controller agrega `arranque` y `aviso`. `proveedores`: los distintos de todas las filas, sin aplicar filtros, por nombre
- Fila: `{tipo: 'abono'|'contado', id, cuenta_id: ?int, gasto_id: ?int, fecha, proveedor: {nombre, rnc: ?string}, documento, metodo: ?string, monto, anulado: bool, anulado_motivo: ?string, observaciones: ?string}` (`id` es el del abono o el de la compra; una fila de cuenta anulada llega con `anulado: true` y motivo «Cuenta anulada»)

**Reglas** (spec): abonos con `automatico = 0` de cuentas `pagar`; gastos (compras y gastos menores) menos E34 del ambiente activo, desde el arranque, no archivados, con total > 0, agrupados por `claveCompra` (como el sincronizador): el grupo sale como contado solo si ninguno es a crédito y no hay cuenta viva por `gasto_id` ni por `clave_compra`. Sin columna `metodo_pago`, `metodo` es `null`. Una E41/E43/E47 en `RECHAZADO` o `NO_ENCONTRADO` llega con `anulado: true` y motivo «La DGII no la aceptó». Se junta, filtra, ordena (fecha y luego id, de mayor a menor) y pagina en PHP; los totales son del filtro completo.

- [ ] **Step 1: Pruebas que fallan.** Siembra con arranque `2026-12-01`: contado E31 de 1,180 con `transferencia`; crédito de 1,000 con abono de 500, uno de 100 de retención y uno anulado de 50; contado con e-CF recibido `TipoPago=2` del mismo RNC (con guiones) y NCF; contado anterior al arranque; E34; un gasto menor de 150 sin proveedor («Gasto menor»); nota de crédito automática; abono en cuenta anulada; una E41 de contado de 200 rechazada y la misma compra registrada otra vez; una cuenta de un e-CF recibido cuyo proveedor no está en el catálogo, con un abono anulado. Aserciones: salen los dos abonos vigentes, los dos anulados, el de la cuenta anulada, las contado de 1,180 y de 200, el gasto menor de 150 y la rechazada tachada con su motivo; `pagado === '2030.00'`, `no_monetario === '100.00'`; `proveedores` trae cada uno una vez, también el que no está en el catálogo, aunque el filtro deje uno; filtrar por `proveedor_rnc` con guiones da lo mismo que sin ellos; `documento` en minúsculas encuentra; `desde` y `hasta` incluyen sus días; `pageSize=1&page=2` trae la segunda fila con los mismos totales; `desde` > `hasta` → 422; `CuentaReglas::ruta('GET', '/api/cuentas-cobrar/pagos', 'cuentas-cobrar')['accion'] === 'desconocida'`.
- [ ] **Step 2:** Run: la suite → las nuevas en `[FALLA]`.
- [ ] **Step 3: Implementar** reglas, modelo y caso `pagos` del controller (sincroniza antes de listar, como `lista`). Documentar la ruta y las reglas en `docs/modules/cuentas.md`.
- [ ] **Step 4:** Run: la suite → todas OK.
- [ ] **Step 5:** `git commit -m "feat(cuentas): lista de pagos a proveedores"`

## Web (`fiscalo-react`, rama `cuentas`)

### Task 3: «¿Cómo se pagó?» en Compras y Gastos

**Files:**
- Modify: `src/api/schemas/gasto.ts`, `src/features/expenses/condicion.ts`, `GastoFormView.tsx`, `CambiarCondicionModal.tsx`, `GastoDetailDrawer.tsx`
- Test: `scripts/test-cuentas.ts`

**Interfaces:**
- Produces: `cuerpoCondicion(condicion: Condicion, vence: string, metodo?: string): { tipo_pago; fecha_limite_pago?; metodo_pago? }`

- [ ] **Step 1: Prueba que falla:** `cuerpoCondicion(1, '', 'cheque')` → `{ tipo_pago: 1, metodo_pago: 'cheque' }`; `cuerpoCondicion(2, '2027-01-01', 'cheque')` → sin `metodo_pago`.
- [ ] **Step 2:** Run: `node scripts/test-cuentas.ts` → FALLA.
- [ ] **Step 3: Implementar.** Selector «¿Cómo se pagó?» (Efectivo preseleccionado; Transferencia, Cheque, Tarjeta; etiquetas de `ETIQUETA_METODO_ABONO`) visible a contado y en los gastos menores (no en E34), en el formulario y en «Cambiar condición»; el detalle dice «Contado · Transferencia».
- [ ] **Step 4:** Run: `node scripts/test-cuentas.ts` y `npm run typecheck` → sin fallos.
- [ ] **Step 5:** `git commit -m "feat(compras): como se pago una compra de contado"`

### Task 4: La pantalla «Pagos»

**Files:**
- Create: `src/features/cuentas/PagosView.tsx`
- Modify: `src/api/rutas-cuentas.ts`, `src/api/schemas/cuentas.ts`, `src/api/cuentas.ts`, `src/features/cuentas/{hooks.ts,claves.ts}`, `src/config/navigation.ts`, `src/App.tsx`
- Test: `scripts/test-cuentas.ts`, fixture `scripts/fixtures/cuentas/pagos.json` (se regenera con `--fixtures`)

**Interfaces:**
- Consumes: la ruta y la fila de Task 2
- Produces: `listaPagosSchema`, `apiCuentas('pagar').listarPagos(params)`, `useListaPagos(params, habilitada)` bajo la clave `todo` de `cuentas-pagar` (abonar y anular la refrescan)
- Menú: `{ id: 'pagos', label: 'Pagos', icon: 'credit-card', module: 'cuentas-pagar' }` después de «Por pagar»; título «Pagos a proveedores»

- [ ] **Step 1: Pruebas que fallan:** `pagos.json` pasa por `listaPagosSchema`; la ruta se arma con los cinco filtros y omite los vacíos; `navModuleFor('pagos') === 'cuentas-pagar'` y sin el permiso no se ve.
- [ ] **Step 2:** Run: `node scripts/test-cuentas.ts` → FALLA.
- [ ] **Step 3: Implementar** la pantalla con los patrones de `CuentasView`: filtros (proveedor: `select` con «Todos» y los `proveedores` de la respuesta; factura con la misma espera de búsqueda; desde; hasta), tabla Fecha · Proveedor · Factura · Cómo · Monto (en «Cómo», una compra de contado sin forma dice «Contado»), «Anular» en los abonos vigentes (`MotivoModal` y `useAnularAbono`), tachado lo anulado, línea de totales, paginación y `ArranqueAviso` sin fecha de arranque.
- [ ] **Step 4:** Run: `node scripts/test-cuentas.ts`, `npm run typecheck`, `npm run lint` → sin fallos.
- [ ] **Step 5:** `git commit -m "feat(pagos): pantalla de pagos a proveedores"`

### Task 5: «Registrar pago»

**Files:**
- Create: `src/features/cuentas/components/RegistrarPagoModal.tsx`
- Modify: `src/features/cuentas/PagosView.tsx`, `src/features/cuentas/format.ts`
- Test: `scripts/test-cuentas.ts`

**Interfaces:**
- Consumes: `useListaCuentas('pagar', { estado: 'abiertas', query, page: 1, pageSize: 100 }, true)`, `AbonoModal`, `admiteAbono`
- Produces: `cuentasPagables(filas: Cuenta[]): Cuenta[]` — las que admiten abono, por vencimiento

- [ ] **Step 1: Prueba que falla:** de cuatro cuentas (saldada, anulada, pendiente que vence después, parcial que vence antes) `cuentasPagables` devuelve la parcial y la pendiente, en ese orden.
- [ ] **Step 2:** Run: `node scripts/test-cuentas.ts` → FALLA.
- [ ] **Step 3: Implementar:** un campo «Proveedor o número de factura» sobre las facturas pendientes (proveedor, documento, vence, saldo); elegir una abre `AbonoModal`; si ninguna coincide: «Ninguna factura pendiente coincide.», y sin ninguna: «No tienes facturas pendientes de pago.».
- [ ] **Step 4:** Run: `node scripts/test-cuentas.ts`, `npm run typecheck`, `npm run lint`, `npm run build` → sin fallos.
- [ ] **Step 5:** `git commit -m "feat(pagos): registrar un pago desde la pantalla"`

## Cierre

### Task 6: Verificación y salida

- [ ] **Step 1:** API: la suite de cuentas y los pasos de `.github/workflows/express-api.yml` en local; si `express_baseline.php --comparar` pide recapturar, recapturar y commitear.
- [ ] **Step 2:** Web: probar la pantalla en el navegador con las respuestas de ejemplo (sin servidor).
- [ ] **Step 3:** Revisión independiente de las dos ramas; arreglar lo crítico e importante con su prueba.
- [ ] **Step 4 (con visto bueno):** correr la 047 en las seis bases y comprobarla con `tools/verificar_migraciones_tenant.sql`.
- [ ] **Step 5 (con visto bueno):** empujar la API a `origin/master`; el usuario la despliega.
- [ ] **Step 6:** comprobar el despliegue y solo entonces empujar la web a `origin/main`; probar en Demo Fiscalo: una compra de contado aparece en «Pagos», registrar y anular un pago, filtrar.
