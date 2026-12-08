# Reporte de ventas ampliado Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `GET /api/reportes/ventas` gains six document views (`vendedor`, `caja`, `tipo`, `dia`, `mes`, `hora`), two line views (`producto`, `categoria`), five filters, the `devoluciones` and `descuentos` totals, filtered PDF/Excel exports, and the performance work (range-bounded line aggregate, one streaming pass, migration 043).

**Architecture:** One generator, `ReporteVentasModel::fetchDocumentos()`, yields every document that counts as a sale, already normalized (sign, base/ITBIS split, vendedor, caja). `reporte()` folds that stream into the requested view while it reads, so only `documento` keeps a list. The line views add one range-bounded aggregate over `factura_items` and close the gap to the document totals with four named rows. A new pure helper, `ReporteVentasSalida`, owns column definitions, titles, filter header, info lines, notes, the JSON body and the PDF/XLSX bytes; the controller only validates and dispatches.

**Tech Stack:** PHP 8.3 (no Composer), PDO (MySQL in production, in-memory SQLite in tests), FPDF, the in-house `XlsxWriter`. Suites run as `php -d extension=pdo_sqlite tools/<suite>.php`.

**Spec:** `docs/specs/reporte-ventas-ampliado.md` (approved 2026-12-08). Read it before Task 1; every `§` below points into it. Part A (Tasks 0–11) is entrega 1, Part B (Tasks 12–13) is entrega 2; each part deploys on its own.

## Global Constraints

- PHP 8.3 syntax only (no 8.4+); no Composer. Report SQL must also run on SQLite: no `DATE_FORMAT`, `HOUR`, or other MySQL-only functions.
- Public constants `ReporteVentasModel::TIPOS_VENTA`, `TIPOS_NOTA`, `TIPO_RESTA`, `FORMAS_PAGO` keep their names and values (`facturaModel` reads them).
- Range is `f.date >= '<desde> 00:00:00' AND f.date < '<hasta + 1 day> 00:00:00'`; the 5-year cap and every existing 400 message stay as they are.
- What counts as a sale does not change. This SQL fragment stays byte-for-byte (modulo whitespace) in the document `WHERE`, because `tools/test_write_ahead_puro.php` §10 pins it: `AND f.estado_dgii NOT LIKE '%RECHAZADO%' AND (f.estado_dgii NOT IN ('PENDIENTE_ENVIO', 'ENVIO_INCIERTO') OR f.pos_idempotency_key IS NOT NULL)`.
- The response only grows: the four existing views keep fields, order and numbers. New: `data.filtros`, `totales.devoluciones`, `totales.descuentos`, `vendedor` and `caja` on detail rows.
- Every view's rows sum to `totales` (base, itbis, total) to the cent; money is rounded to 2 decimals. New cubeta keys are text and "no data" is the key `sin`, never null (the four existing views keep their keys).
- All user-visible copy is Spanish with the exact labels written in the tasks.
- Workflow: work in a throwaway detached worktree at `origin/master` (Task 0); stage explicit paths, never `git add -A`; end every commit message with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`; **no push without the user's explicit go**; never touch the user's uncommitted edits in the main checkout; no servers and no local MySQL; never read the `.env`.
- Tenant DBs are production except `smhynzte_003` (the demo). The plan runs SQL only on 003, through `tools/produccion-lectura/sql.php`, and never edits that tool's `BASES_ESCRITURA`.
- New suites print one line per check with `wa_chk` (`tools/write_ahead_test_lib.php`), end with `wa_fin()`, and without `pdo_sqlite` print `[SALTA]` and exit 0.
- Commit style (see `git log`): `tipo(ambito): mensaje en español`, scope `reportes` unless a task says otherwise.

## Review Focus

Inputs the spec implies but its test list does not name, most likely first. Each is pinned by a test in the task named after it.

1. **Nothing to report** (a range with no sales): every view returns `filas: []` and all six totals at `0`, and PDF and Excel still generate. A view whose rows net to 0 prints no `% total` instead of dividing by zero (Task 7). → Task 5 (model), Task 8 (exports), Task 13 (line views).
2. **Fractional quantities** (`factura_items.quantity` is `DECIMAL(12,3)`): `unidades` keeps its decimals in JSON, PDF and Excel; a credit note's units go negative. → Task 12, Task 13.
3. **Names with `&`, `<`, `"`, accents or characters outside Latin-1** (clients, products, vendors): the xlsx stays valid XML and the PDF still generates. → Task 8.
4. **Names that cannot be resolved**: the users table unreadable (master down), an employee linked to a user that no longer exists, an employee row that is missing: the report still renders with the documented fallbacks. → Task 3.
5. **Same label, different entity** (two products, two categories with one name): they stay two rows, grouped by key and never by label. → Task 12.

## Decisions of this plan (not in the spec)

Say these to the user at the end; any can change without redoing the design.

- The `usuario` view's export title and column become «Usuario» (they said «Usuario / vendedor», which is now wrong: for POS sales it shows the administrator).
- An empty filter value (`cliente=`) means "no filter", not 400, so a screen can send every parameter.
- Label fallbacks when a name cannot be found: «Cliente #12», «Empleado #9», «Usuario #7», «Caja #99».
- In `producto`/`categoria`, `cantidad` counts distinct documents, and the `ajustes` row counts the documents whose adjustment is not zero.
- `ReporteVentasModel::__construct(?PDO)` and `ReporteVentasPdf::__construct(string, ?array $emisor)` accept injection, so tests never open a real DB connection.
- The new suites run from a new CI step, not from `tools/express_golden/baseline_suites.json` (that list is explicit and pinned).

## File Structure

| File | | Responsibility |
|---|---|---|
| `src/Models/ReporteVentasModel.php` | modify | the document stream, filters, every view, the totals |
| `src/Utils/ReporteVentasSalida.php` | create | columns, titles, filter header, info lines, notes, JSON body, PDF and XLSX bytes |
| `src/Utils/Pdf/ReporteVentasPdf.php` | modify | filter header line, info lines under TOTAL, injectable emisor |
| `src/Controllers/reporteVentasController.php` | modify | validate, call the model, dispatch to `ReporteVentasSalida` |
| `db/migrations/043_facturas_date_index.sql` | create | index `idx_facturas_date` on `facturas(date)` |
| `db/tenant_schema.sql`, `db/migrations/README.md`, `tools/verificar_migraciones_tenant.sql`, `docs/database/schema.md`, `docs/integrations/alta-tenant-runbook.md`, `tools/test_cotizacion_estandar.php` | modify | 043 bookkeeping |
| `tools/lib_reporte_ventas_sqlite.php` | create | the in-memory fixture |
| `tools/test_reporte_ventas_modelo.php`, `tools/test_reporte_ventas_salida.php` | create | the two suites |
| `tools/test_write_ahead_puro.php` | modify | §10: fake statement + two expectations (same 459 checks) |
| `.github/workflows/express-api.yml` | modify | one step for the new suites |
| `docs/modules/reporte-ventas.md`, `docs/specs/pos.md`, `docs/README.md` | modify | documentation |

## The fixture (shared by Tasks 1–13)

`reporteVentasSqlite(): PDO` in `tools/lib_reporte_ventas_sqlite.php` returns a fresh in-memory SQLite (`ERRMODE_EXCEPTION`, `FETCH_ASSOC`; no indexes, no foreign keys) with the tables and columns below; the file also defines `const RV_DESDE = '2026-11-30'` and `const RV_HASTA = '2026-12-07'`. Column types: ids `INTEGER`, text `TEXT`, money and quantities `NUMERIC`.

- `users(id PK, name, last_name)` · `clients(id PK, company_name, rnc)` · `categories(id PK, nombre)` · `products(id PK, sku, nombre, category_id NULL)`
- `pos_cajas(id PK, nombre)` · `pos_turnos(id PK, caja_id)` · `pos_empleados(id PK, nombre, user_id NULL)`
- `facturas(id PK, no_factura, date, tipo_ecf NULL, e_ncf NULL, NCF NULL, client_id NULL, client_name NULL, total, tipo_pago, user_id NULL, pos_empleado_id NULL, turno_id NULL, pos_idempotency_key NULL, estado_dgii NOT NULL, ambiente_dgii NULL)`
- `factura_items(id PK autoinc, factura_id, product_id NULL, description, quantity, subtotal, descuento_monto DEFAULT 0, itbis_amount DEFAULT 0)`

```php
$users      = [[1,'Admin','Uno'], [2,'Ana','Pérez'], [3,'Luis','Gómez']];
$clients    = [[1,'Ferretería Alfa SRL','101000001'], [2,'Beta Comercial','131000002']];
$categories = [[1,'Alimentos'], [2,'Ferretería']];
$products   = [[1,'A-1','Arroz selecto',1], [2,'A-2','Aceite 1 L',1], [3,'H-1','Martillo',2], [4,'S-1','Servicio técnico',null]];
$cajas      = [[1,'Caja 1'], [2,'Caja 2']];
$turnos     = [[10,1], [11,2]];
$empleados  = [[1,'Carla Cajera',null], [2,'Ana P.',2]];            // there is no employee 9 on purpose
// facturas: id, date, tipo_ecf, estado_dgii, ambiente_dgii, client_id, client_name, tipo_pago, user_id, pos_empleado_id, turno_id, pos_idempotency_key, total
// no_factura = sprintf('F-%04d', id); e_ncf = tipo_ecf === null ? null : sprintf('E%s%010d', tipo_ecf, id); NCF = null
$facturas = [
  [1,  '2026-11-30 23:59:59', '31', 'ACEPTADO',       'ecf',     1,    null,              1, 3,    null, null, null,      1590.00], // app, last second of the month
  [2,  '2026-12-01 00:00:00', null, 'PENDIENTE',      null,      2,    null,              2, 2,    null, null, null,       200.00], // simple, date without time
  [3,  '2026-12-01 00:00:01', '32', 'ACEPTADO',       'ecf',     null, 'Juan Consumidor', 1, 3,    null, null, null,       472.00], // consumidor with a free-text name, free line
  [4,  '2026-12-02 10:15:00', '31', 'ACEPTADO',       'ecf',     1,    null,              2, 3,    null, null, null,      1580.40], // total 0.40 above its lines, 50.00 discount
  [5,  '2026-12-02 11:30:00', '33', 'ACEPTADO',       'ecf',     1,    null,              1, 3,    null, null, null,       118.00], // nota de débito, free line
  [6,  '2026-12-03 09:00:00', '34', 'ACEPTADO',       'ecf',     1,    null,              1, 3,    null, null, null,       236.00], // nota de crédito, free line
  [7,  '2026-12-03 15:45:00', '34', 'ACEPTADO',       'ecf',     2,    null,              1, 3,    null, null, null,       177.00], // nota de crédito with a product and a 20.00 discount
  [8,  '2026-12-04 08:05:00', '31', 'ACEPTADO',       'ecf',     2,    null,              1, 3,    null, null, null,      1770.00], // includes a product without category
  [9,  '2026-12-05 12:10:00', '32', 'ACEPTADO',       'ecf',     null, null,              1, 1,    1,    10,   'pos-9',   2000.00], // POS: Carla (no user), Caja 1, user_id = the administrator, 100.00 discount
  [10, '2026-12-05 12:40:00', '32', 'ACEPTADO',       'ecf',     null, null,              1, 1,    2,    11,   'pos-10',   708.00], // POS: Ana (linked to user 2), Caja 2
  [11, '2026-12-07 14:00:00', '32', 'ENVIO_INCIERTO', 'ecf',     null, null,              1, 1,    9,    10,   'pos-11',   118.00], // POS in flight (counts), employee row missing
  [12, '2026-12-07 23:59:59', '31', 'ACEPTADO',       'ecf',     1,    null,              1, null, null, null, null,      5000.00], // no lines, no user, last second of hasta
  // Excluded, each with one 7777.00 line so any leak is obvious:
  [13, '2026-12-03 10:00:00', '41', 'ACEPTADO',       'ecf',     1,    null,              1, 3,    null, null, null,      7777.00], // E41: not a sale
  [14, '2026-12-03 11:00:00', '31', 'RECHAZADO',      'ecf',     1,    null,              1, 3,    null, null, null,      7777.00],
  [15, '2026-12-03 12:00:00', '31', 'PENDIENTE_ENVIO','ecf',     1,    null,              1, 3,    null, null, null,      7777.00], // app in flight
  [16, '2026-12-03 13:00:00', '31', 'ACEPTADO',       'certecf', 1,    null,              1, 3,    null, null, null,      7777.00], // other ambiente
  [17, '2026-11-29 23:59:59', '31', 'ACEPTADO',       'ecf',     1,    null,              1, 3,    null, null, null,      7777.00], // one second before the range
  [18, '2026-12-08 00:00:00', '31', 'ACEPTADO',       'ecf',     1,    null,              1, 3,    null, null, null,      7777.00], // first second after the range
];
// factura_items: factura_id, product_id, description, quantity, subtotal, descuento_monto, itbis_amount
$items = [
  [1,1,'Arroz',10,1000.00,0,0],        [1,2,'Aceite',5,500.00,0,90.00],
  [2,2,'Aceite',2,200.00,0,0],
  [3,3,'Martillo',1,300.00,0,54.00],   [3,null,'Flete',1,100.00,0,18.00],
  [4,2,'Aceite',10,1000.00,50.00,180.00], [4,1,'Arroz',4,400.00,0,0],
  [5,null,'Cargo por mora',1,100.00,0,18.00],
  [6,null,'Devolución parcial',2,200.00,0,36.00],
  [7,3,'Martillo',1,150.00,20.00,27.00],
  [8,3,'Martillo',3,900.00,0,162.00],  [8,4,'Servicio',1,600.00,0,108.00],
  [9,1,'Arroz',20,2000.00,100.00,0],
  [10,2,'Aceite',6,600.00,0,108.00],
  [11,2,'Aceite',1,100.00,0,18.00],
  // documents 13 to 18: one line each, [N,1,'Arroz',1,7777.00,0,0]
];
```

What counts, normalized (E34 negative; document 12 has no lines so its base is its total): totals over documents 1–12 are **cantidad 12, base 12450.00, itbis 693.00, total 13143.40, devoluciones 413.00, descuentos 150.00**. Run every suite with `putenv('MULTI_TENANT_ENABLED=false'); putenv('DGII_ECF_ENVIRONMENT=ecf');` before the model is used (`nombresUsuarios()` then reads the fixture's `users`; the ambiente filter is `ecf`).

---

# Part A — Entrega 1

### Task 0: Workspace and baseline

**Files:** none changed except two documents committed.

- [ ] **Step 1: Cut the worktree from origin.** In the main checkout (`C:\Users\Signos\Documents\edwin\api-gratex`): `git fetch origin`, then `git worktree add --detach .claude/worktrees/reporte-ventas origin/master`. Every later command runs from that worktree's root. Note `BASE=$(git rev-parse origin/master)` (Task 10 compares against the old model at that commit). Check `git ls-tree --name-only HEAD db/migrations/ | tail -3`: if a tenant migration newer than 042 exists, use the next free number wherever this plan says 043 (and tell the user).
- [ ] **Step 2: Bring the two untracked documents in.** Copy `docs/specs/reporte-ventas-ampliado.md` and `docs/superpowers/plans/2026-12-08-reporte-ventas-ampliado.md` from the main checkout into the same paths of the worktree.
- [ ] **Step 3: Record the green starting point.** In the worktree run `php tools/express_baseline.php --comparar`, `php -d extension=pdo_sqlite tools/test_express_entitlements.php`, `php tools/check_tenant_schema_orden.php`. Expected: exit 0 each. A failure that exists before any change is recorded and left alone.
- [ ] **Step 4: Commit.** `git add docs/specs/reporte-ventas-ampliado.md docs/superpowers/plans/2026-12-08-reporte-ventas-ampliado.md`; message `docs(reportes): especificacion y plan del reporte de ventas ampliado`.

### Task 1: SQLite fixture and a characterization of the current report

**Files:**
- Modify: `src/Models/ReporteVentasModel.php` (constructor only)
- Create: `tools/lib_reporte_ventas_sqlite.php`, `tools/test_reporte_ventas_modelo.php`

**Interfaces:**
- Produces: `ReporteVentasModel::__construct(?PDO $conexion = null)` (uses `$conexion`, else `Database::getInstance()->getConnection()`); `reporteVentasSqlite(): PDO` and `RV_DESDE`/`RV_HASTA` (see the fixture); in the suite, `rv_modelo(?PDO $pdo = null): ReporteVentasModel` (builds over `$pdo ?? reporteVentasSqlite()`), `rv_filas(array $filas, array $campos): array` (one `'a|b|c'` string per row; `base`/`itbis`/`total` as `number_format($v, 2, '.', '')`, `unidades` with trailing zeros trimmed, `null` as `''`), `rv_ids(array $filas): array` (the `id` of each detail row), `rv_invariante(array $reporte): bool` (Σ `filas.base|itbis|total` equals `totales.*` within 0.005; for grouped views only).

Do not run the suite before Step 1: without injection the model opens the real DB from `.env`.

- [ ] **Step 1: Make the model injectable** — the constructor change above.
- [ ] **Step 2: Write the fixture and the characterization.** The suite skips (`[SALTA]`, exit 0) without `pdo_sqlite`, then sets the two `putenv`s and asserts on the **unchanged** logic over `RV_DESDE..RV_HASTA`:

```php
$r = rv_modelo()->reporte(RV_DESDE, RV_HASTA, 'documento');
wa_chk('documento: ids en orden de fecha y sin los excluidos', rv_ids($r['filas']) === [1,2,3,4,5,6,7,8,9,10,11,12]);
wa_chk('documento: los 17 campos de siempre', array_keys($r['filas'][0]) === ['id','fecha','documento','tipo','estado','client_id','cliente','cliente_rnc','tipo_pago','forma_pago','user_id','usuario','es_devolucion','sin_lineas','base','itbis','total']);
wa_chk('documento: filas', rv_filas($r['filas'], ['id','tipo','estado','base','itbis','total','usuario']) === [
  '1|E31|ACEPTADO|1500.00|90.00|1590.00|Luis Gómez',   '2|Simple|PENDIENTE|200.00|0.00|200.00|Ana Pérez',
  '3|E32|ACEPTADO|400.00|72.00|472.00|Luis Gómez',     '4|E31|ACEPTADO|1400.00|180.00|1580.40|Luis Gómez',
  '5|E33|ACEPTADO|100.00|18.00|118.00|Luis Gómez',     '6|E34|ACEPTADO|-200.00|-36.00|-236.00|Luis Gómez',
  '7|E34|ACEPTADO|-150.00|-27.00|-177.00|Luis Gómez',  '8|E31|ACEPTADO|1500.00|270.00|1770.00|Luis Gómez',
  '9|E32|ACEPTADO|2000.00|0.00|2000.00|Admin Uno',     '10|E32|ACEPTADO|600.00|108.00|708.00|Admin Uno',
  '11|E32|ENVIO_INCIERTO|100.00|18.00|118.00|Admin Uno', '12|E31|ACEPTADO|5000.00|0.00|5000.00|Sin usuario']);
wa_chk('totales (cantidad, base, itbis, total)', [$r['totales']['cantidad'], $r['totales']['base'], $r['totales']['itbis'], $r['totales']['total']] === [12, 12450.0, 693.0, 13143.4]);
wa_chk('advertencia: un documento sin líneas', count($r['advertencias']) === 1 && str_contains($r['advertencias'][0], '1 documento(s) sin líneas guardadas'));
// grouped, campos clave|etiqueta|cantidad|base|itbis|total (a null key prints empty)
cliente:    ['1|Ferretería Alfa SRL|5|7800.00|252.00|8052.40', '|Consumidor Final|3|2700.00|126.00|2826.00', '2|Beta Comercial|3|1550.00|243.00|1793.00', '|Juan Consumidor|1|400.00|72.00|472.00']
forma_pago: ['1|Contado|10|10850.00|513.00|11363.00', '2|Crédito|2|1600.00|180.00|1780.40']
usuario:    ['3|Luis Gómez|7|4550.00|567.00|5117.40', '|Sin usuario|1|5000.00|0.00|5000.00', '1|Admin Uno|3|2700.00|126.00|2826.00', '2|Ana Pérez|1|200.00|0.00|200.00']
// cliente rows also carry cliente_rnc: '101000001', '', '131000002', ''; and rv_invariante is true for the three grouped views
```

- [ ] **Step 3: Run it against the unchanged logic.** `php -d extension=pdo_sqlite tools/test_reporte_ventas_modelo.php`. Expected: every check OK. If one fails, the fixture or an expectation is wrong (the current model is the reference): fix the test, not the model.
- [ ] **Step 4: Commit.** `git add src/Models/ReporteVentasModel.php tools/lib_reporte_ventas_sqlite.php tools/test_reporte_ventas_modelo.php`; `test(reportes): base SQLite y caracterizacion del reporte de ventas actual`.

### Task 2: One streaming pass and a range-bounded line aggregate

**Files:**
- Modify: `src/Models/ReporteVentasModel.php`, `tools/test_write_ahead_puro.php` (§10, lines ~928–970), `tools/test_reporte_ventas_modelo.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `private function fetchDocumentos(string $desde, string $hasta): Generator` yielding each normalized detail row (the 17 keys, same values as today) ordered `f.date, f.id`; `reporte(string $desde, string $hasta, string $agrupar): array` keeps its signature and result.

- [ ] **Step 1: Write the failing checks.** In the model suite add `wa_chk('fetchDocumentos es un Generator', ... instanceof Generator)` (call the private method with `ReflectionMethod`). In `tools/test_write_ahead_puro.php` §10: give `WaS10SentenciaReporte` a `fetch(int $modo = PDO::FETCH_DEFAULT): mixed { return false; }`; wrap the invocation as `iterator_to_array((new ReflectionMethod(ReporteVentasModel::class, 'fetchDocumentos'))->invoke($s10Rep, '2026-10-01', '2026-10-31'))`; change the params expectation (and its description to `'reporte de ventas: los parametros (el rango dos veces: el agregado de lineas va acotado)'`) to `['2026-10-01 00:00:00','2026-11-01 00:00:00','2026-10-01 00:00:00','2026-11-01 00:00:00','31','32','44','45','46','33','34','ecf']`. No check is added or removed there.
- [ ] **Step 2: Run to see them fail.** `php -d extension=pdo_sqlite tools/test_reporte_ventas_modelo.php` (new check FAILS, characterization OK) and `php tools/express_baseline.php --comparar --suites=test_write_ahead_puro` (the params check FAILS).
- [ ] **Step 3: Implement.** (a) The `factura_items` derived table becomes `SELECT fi.factura_id, SUM(fi.subtotal) AS base, SUM(fi.itbis_amount) AS itbis FROM factura_items fi INNER JOIN facturas ff ON ff.id = fi.factura_id WHERE ff.date >= ? AND ff.date < ? GROUP BY fi.factura_id`; its two placeholders come first in the SQL text, so the params are the range twice, then the types, then the ambiente. (b) `fetchDocumentos` becomes a generator over `$stmt->fetch(PDO::FETCH_ASSOC)`, resolving `nombresUsuarios()` before the loop; keep the buffered connection (an unbuffered one would break the user-names query that shares it). (c) `reporte()` folds in one loop: `documento` collects rows, every other view accumulates its groups as it reads, and totals and the sin-líneas count accumulate in the same loop; grouping, sort (total descending, stable) and the `cliente_rnc` field stay exactly as today. (d) Any new property needs a default value (the pinned test builds the model with `newInstanceWithoutConstructor`).
- [ ] **Step 4: Run.** Both commands above, plus `php -d extension=pdo_sqlite tools/test_reporte_ventas_modelo.php`. Expected: all OK and `test_write_ahead_puro.php` still 459 checks.
- [ ] **Step 5: Commit.** `git add src/Models/ReporteVentasModel.php tools/test_write_ahead_puro.php tools/test_reporte_ventas_modelo.php`; `perf(reportes): el reporte de ventas recorre los documentos una vez y acota el agregado de lineas al rango`.

### Task 3: Who sold and where — views `vendedor`, `caja`, `tipo`

**Files:** Modify `src/Models/ReporteVentasModel.php`, `tools/test_reporte_ventas_modelo.php`.

**Interfaces:**
- Consumes: Task 2's generator and fold.
- Produces: `fetchDocumentos()` now yields `['fila' => array, 'vendedor_clave' => string, 'caja_clave' => string]`; `fila` is the 17 keys plus `vendedor` and `caja` (names), and is what the `documento` view returns. `ReporteVentasModel::AGRUPACIONES` becomes `['documento','cliente','forma_pago','usuario','vendedor','caja','tipo']`. `public const TIPOS_ETIQUETA = ['E31'=>'E31 · Crédito fiscal','E32'=>'E32 · Consumo','E33'=>'E33 · Nota de débito','E34'=>'E34 · Nota de crédito','E44'=>'E44 · Regímenes especiales','E45'=>'E45 · Gubernamental','E46'=>'E46 · Exportaciones','Simple'=>'Factura simple']`. New group rows are `{clave: string, etiqueta, cantidad, base, itbis, total}`, ordered total descending.

Identity (§4.2). The SQL adds `LEFT JOIN pos_turnos t ON t.id = f.turno_id`, `LEFT JOIN pos_cajas pc ON pc.id = t.caja_id`, `LEFT JOIN pos_empleados pe ON pe.id = f.pos_empleado_id` and selects `f.pos_empleado_id`, `t.caja_id`, `pc.nombre AS caja_nombre`, `pe.nombre AS empleado_nombre`, `pe.user_id AS empleado_user_id`:

| Document | `vendedor_clave` | `fila['vendedor']` |
|---|---|---|
| employee with a linked user | `usr:<pe.user_id>` | the user's name from `$usuarios`, else `pe.nombre` |
| employee without a linked user (or no employee row) | `pos:<pos_empleado_id>` | `pe.nombre`, else «Empleado #id» |
| no employee, `user_id` set | `usr:<user_id>` | `$usuarios[id]`, else «Usuario #id» |
| neither | `sin` | «Sin vendedor» |

Caja: `t.caja_id` set → key `(string) caja_id`, name `pc.nombre` else «Caja #id»; otherwise `sin` and «Sin caja (fuera del POS)» (the same string in the detail row and the group label). `tipo`: key `E31`… or `Simple` (the detail row's `tipo`), label from `TIPOS_ETIQUETA`.

- [ ] **Step 1: Write the failing tests** (fixture, `RV_DESDE..RV_HASTA`; row format `clave|etiqueta|cantidad|base|itbis|total`):

```php
vendedor: ['usr:3|Luis Gómez|7|4550.00|567.00|5117.40', 'sin|Sin vendedor|1|5000.00|0.00|5000.00', 'pos:1|Carla Cajera|1|2000.00|0.00|2000.00', 'usr:2|Ana Pérez|2|800.00|108.00|908.00', 'pos:9|Empleado #9|1|100.00|18.00|118.00']
caja:     ['sin|Sin caja (fuera del POS)|9|9750.00|567.00|10317.40', '1|Caja 1|2|2100.00|18.00|2118.00', '2|Caja 2|1|600.00|108.00|708.00']
tipo:     ['E31|E31 · Crédito fiscal|4|9400.00|540.00|9940.40', 'E32|E32 · Consumo|4|3100.00|198.00|3298.00', 'Simple|Factura simple|1|200.00|0.00|200.00', 'E33|E33 · Nota de débito|1|100.00|18.00|118.00', 'E34|E34 · Nota de crédito|2|-350.00|-63.00|-413.00']
// detail rows gain vendedor and caja: rv_filas($r['filas'], ['id','vendedor','caja']) === ["$i|$v|$c", …] with $sc = 'Sin caja (fuera del POS)':
['1|Luis Gómez|'.$sc, '2|Ana Pérez|'.$sc, '3|Luis Gómez|'.$sc, '4|Luis Gómez|'.$sc, '5|Luis Gómez|'.$sc, '6|Luis Gómez|'.$sc, '7|Luis Gómez|'.$sc, '8|Luis Gómez|'.$sc,
 '9|Carla Cajera|Caja 1', '10|Ana Pérez|Caja 2', '11|Empleado #9|Caja 1', '12|Sin vendedor|'.$sc]
// the 17 old keys keep their order and the two new ones come last; rv_invariante is true for vendedor, caja and tipo
```

Identity and robustness (Review Focus 4), each on a fresh fixture:
- `usuario` still has «Admin Uno» with 3 documents while `vendedor` has no «Admin Uno» row (the defect the spec removes).
- `usr:2` holds documents 2 and 10 (an employee linked to a user and that user are one row).
- Single day `2026-12-05..2026-12-05`, `vendedor`: `['pos:1|Carla Cajera|1|2000.00|0.00|2000.00', 'usr:2|Ana Pérez|1|600.00|108.00|708.00']`.
- `UPDATE pos_empleados SET user_id = 99 WHERE id = 2`: document 10 moves to key `usr:99` with name «Ana P.», and `usr:2` keeps only document 2 (200.00).
- `DROP TABLE users` (point `error_log` at a temp file for this check; the model logs the failed lookup): the report still returns, `usr:3` is named «Usuario #3» and the keys do not change.
- [ ] **Step 2: Run to see them fail.** `php -d extension=pdo_sqlite tools/test_reporte_ventas_modelo.php` — the new checks FAIL (`UnhandledMatchError` or missing keys).
- [ ] **Step 3: Implement** the joins, the identity table, the wrapper, the two detail fields and the three views (a small per-view rule that yields `[clave, etiqueta]` keeps this and Task 4 short). Detail rows returned by `documento` are `fila`.
- [ ] **Step 4: Run.** The model suite and `php tools/express_baseline.php --comparar --suites=test_write_ahead_puro`. Expected: all OK.
- [ ] **Step 5: Commit.** `git add src/Models/ReporteVentasModel.php tools/test_reporte_ventas_modelo.php`; `feat(reportes): ventas por vendedor, por caja y por tipo, y vendedor y caja en el detalle`.

### Task 4: Time views — `dia`, `mes`, `hora`

**Files:** Modify `src/Models/ReporteVentasModel.php`, `tools/test_reporte_ventas_modelo.php`.

**Interfaces:** Consumes Task 3's fold. Produces `AGRUPACIONES` gaining `dia`, `mes`, `hora`; `public const RELOJ_CORREGIDO_DESDE = '2026-11-05'`. Rules (§4.3), all in PHP on `fila['fecha']`: `dia` key `AAAA-MM-DD` label `DD/MM/AAAA`; `mes` key `AAAA-MM` label like «Dic 2026» (abbreviations Ene Feb Mar Abr May Jun Jul Ago Sep Oct Nov Dic); `hora` key `00`…`23` label like «14:00–14:59» (an en dash), and a time part that is absent or `00:00:00` goes to key `sin` labelled «Sin hora registrada». Order: key ascending (`sin` last); empty periods do not appear. When `agrupar === 'hora'` and `desde < RELOJ_CORREGIDO_DESDE`, `advertencias` gains «Las ventas anteriores al 04/11/2026 se guardaron con la hora del hosting (1 o 2 horas menos que la de República Dominicana): la vista por hora las muestra corridas.»

- [ ] **Step 1: Write the failing tests** (`clave|etiqueta|cantidad|base|itbis|total`; `hora` shows `clave|etiqueta|cantidad|total`):

```php
dia: ['2026-11-30|30/11/2026|1|1500.00|90.00|1590.00', '2026-12-01|01/12/2026|2|600.00|72.00|672.00', '2026-12-02|02/12/2026|2|1500.00|198.00|1698.40',
      '2026-12-03|03/12/2026|2|-350.00|-63.00|-413.00', '2026-12-04|04/12/2026|1|1500.00|270.00|1770.00', '2026-12-05|05/12/2026|2|2600.00|108.00|2708.00',
      '2026-12-07|07/12/2026|2|5100.00|18.00|5118.00']            // no 2026-12-06 row
mes: ['2026-11|Nov 2026|1|1500.00|90.00|1590.00', '2026-12|Dic 2026|11|10950.00|603.00|11553.40']
hora: ['00|00:00–00:59|1|472.00', '08|08:00–08:59|1|1770.00', '09|09:00–09:59|1|-236.00', '10|10:00–10:59|1|1580.40', '11|11:00–11:59|1|118.00',
       '12|12:00–12:59|2|2708.00', '14|14:00–14:59|1|118.00', '15|15:00–15:59|1|-177.00', '23|23:00–23:59|2|6590.00', 'sin|Sin hora registrada|1|200.00']
// 23:59:59 (documents 1 and 12) → 23; 00:00:01 (document 3) → 00; 00:00:00 (document 2) → sin. rv_invariante true for all three.
// hasta is inclusive: reporte(RV_DESDE, '2026-12-06', 'documento') totals.total === 8025.40 (documents 11 and 12 fall out); RV_HASTA includes document 12 (23:59:59) and excludes 18 (00:00:00 the next day).
// clock: reporte('2026-11-04', RV_HASTA, 'hora') has the clock warning (str_contains 'hora del hosting'); desde '2026-11-05' has none; reporte('2026-11-04', RV_HASTA, 'dia') has none.
```

- [ ] **Step 2: Run to see them fail.** Model suite — new checks FAIL.
- [ ] **Step 3: Implement** the three rules and the warning. No SQL date function.
- [ ] **Step 4: Run.** Model suite: all OK.
- [ ] **Step 5: Commit.** `git add src/Models/ReporteVentasModel.php tools/test_reporte_ventas_modelo.php`; `feat(reportes): ventas por dia, por mes y por hora`.

### Task 5: `devoluciones` and `descuentos` totals

**Files:** Modify `src/Models/ReporteVentasModel.php`, `tools/test_reporte_ventas_modelo.php`.

**Interfaces:** Consumes Task 3's wrapper. Produces: the derived table also selects `SUM(fi.descuento_monto) AS descuento`; the wrapper gains `'descuento' => float` (never negative; `0` for E34 documents and for documents without lines); `reporte()['totales']` becomes `['cantidad','base','itbis','total','devoluciones','descuentos']` in that key order, for every view. `devoluciones` = Σ of the E34 documents' totals, positive; `descuentos` = Σ `descuento` of the other documents (§4.6).

- [ ] **Step 1: Write the failing tests:**

```php
wa_chk('totales: seis claves en orden', array_keys($r['totales']) === ['cantidad','base','itbis','total','devoluciones','descuentos']);
wa_chk('devoluciones 413.00 y descuentos 150.00 (el 20.00 de la E34 no suma; el documento sin líneas aporta 0)', [$r['totales']['devoluciones'], $r['totales']['descuentos']] === [413.0, 150.0]);
wa_chk('los totales son los mismos en cada vista', /* every value of AGRUPACIONES gives the same totales */);
wa_chk('solo notas de crédito (2026-12-03): devoluciones 413.00, descuentos 0.00, total -413.00', /* totales of that day */);
// Review Focus 1: for every view, reporte('2027-01-01', '2027-01-31', $vista) → filas === [] and the six totales are 0
```

- [ ] **Step 2: Run to see them fail.** Model suite.
- [ ] **Step 3: Implement** the SQL column, the wrapper key and the two accumulators.
- [ ] **Step 4: Run.** Model suite and the pinned suite (`--suites=test_write_ahead_puro`): all OK.
- [ ] **Step 5: Commit.** `git add src/Models/ReporteVentasModel.php tools/test_reporte_ventas_modelo.php`; `feat(reportes): totales de devoluciones y descuentos`.

### Task 6: The five filters

**Files:** Modify `src/Models/ReporteVentasModel.php`, `tools/test_reporte_ventas_modelo.php`.

**Interfaces:**
- Consumes: Tasks 3 and 5.
- Produces: `public const FILTROS = ['cliente','vendedor','forma_pago','tipo','caja']`; `public static function filtrosDesdeConsulta(array $consulta): array` — reads those five keys of `$_GET`, returns only the active ones as normalized **strings**: `cliente` and `caja` a positive integer or `sin`, `vendedor` `pos:<id>` / `usr:<id>` / `sin`, `forma_pago` `1`–`5`, `tipo` `E31 E32 E33 E34 E44 E45 E46` or `Simple` (any case in, canonical out). Values are trimmed, an empty value is ignored, any other value throws `InvalidArgumentException` with one of: «El cliente del filtro no es válido. Elígelo de la lista.», «El vendedor del filtro no es válido. Elígelo de la lista.», «La forma de pago del filtro no es válida. Elígela de la lista.», «El tipo de comprobante del filtro no es válido. Elígelo de la lista.», «La caja del filtro no es válida. Elígela de la lista.» (a non-string value, such as `cliente[]=1`, is invalid too).
- Produces: `reporte(string $desde, string $hasta, string $agrupar, array $filtros = []): array` whose result also carries `'filtros' => array<string, array{valor: string, etiqueta: string}>` (PHP `[]` when none); `private function fetchDocumentos(string $desde, string $hasta, array $filtros = []): Generator`.

The document `WHERE` (range, types, estado exclusions, ambiente and these filters) moves into `private function condicionesDocumento(string $desde, string $hasta, array $filtros): array`, returning `[string $where, array $params]` written against the aliases `f` (`facturas`), `t` (`pos_turnos`) and `pe` (`pos_empleados`), so Task 12's `fetchLineas` reuses it; `fetchDocumentos` puts the derived table's two range params in front of `$params`. The filter conditions go after the ambiente condition (no filters adds nothing, so the pinned parameter list is unchanged): `cliente` → `f.client_id = ?` or `f.client_id IS NULL`; `forma_pago` → `f.tipo_pago = ?`; `tipo` → `f.tipo_ecf = ?` (the number without `E`) or `f.tipo_ecf IS NULL` for `Simple`; `caja` → `t.caja_id = ?` or `t.caja_id IS NULL`; `vendedor` mirrors the identity table: `pos:<id>` → `f.pos_empleado_id = ? AND pe.user_id IS NULL`, `usr:<id>` → `((f.pos_empleado_id IS NULL AND f.user_id = ?) OR pe.user_id = ?)`, `sin` → `f.pos_empleado_id IS NULL AND f.user_id IS NULL`. Labels for `filtros` (each lookup guarded so a missing name never fails the report): `cliente` `clients.company_name` else «Cliente #id», `sin` → «Sin cliente (consumidor final)»; `vendedor` as the identity table's names, `sin` → «Sin vendedor»; `forma_pago` `FORMAS_PAGO`; `tipo` `TIPOS_ETIQUETA`; `caja` `pos_cajas.nombre` else «Caja #id», `sin` → «Sin caja (fuera del POS)».

- [ ] **Step 1: Write the failing tests** (fixture, `RV_DESDE..RV_HASTA`, view `documento`; `ids` are `rv_ids`):

```php
['cliente'=>'1']  → ids [1,4,5,6,12]; totales cantidad 5, base 7800.00, itbis 252.00, total 8052.40, devoluciones 236.00, descuentos 50.00
['cliente'=>'sin'] → [3,9,10,11]; total 3298.00, devoluciones 0.00, descuentos 100.00
['vendedor'=>'usr:3'] → [1,3,4,5,6,7,8]   ['vendedor'=>'usr:2'] → [2,10]   ['vendedor'=>'pos:1'] → [9]   ['vendedor'=>'pos:9'] → [11]   ['vendedor'=>'sin'] → [12]
['vendedor'=>'usr:1'] → []   // the administrator who enabled the POS: his POS sales do not count as his
['vendedor'=>'pos:2'] → []   // employee 2 is linked to user 2, so she is usr:2
['forma_pago'=>'2'] → [2,4]    ['tipo'=>'E34'] → [6,7] with devoluciones 413.00 and descuentos 0.00    ['tipo'=>'Simple'] → [2]    ['tipo'=>'E31'] → [1,4,8,12]
['caja'=>'1'] → [9,11]   ['caja'=>'2'] → [10]   ['caja'=>'sin'] → [1,2,3,4,5,6,7,8,12]   ['caja'=>'99'] → [] (six totales at 0)
['vendedor'=>'usr:2','caja'=>'2'] → [10]     ['cliente'=>'sin','tipo'=>'E32','caja'=>'1'] → [9,11]     ['cliente'=>'1','forma_pago'=>'2'] → [4]
agrupar 'cliente' with ['cliente'=>'1'] → ['1|Ferretería Alfa SRL|5|7800.00|252.00|8052.40']
property: for every row of the unfiltered 'vendedor' view, reporte(..., 'documento', ['vendedor'=>$row['clave']]) has the same cantidad and total as that row
labels: ['caja'=>'2'] → ['caja'=>['valor'=>'2','etiqueta'=>'Caja 2']]; vendedor usr:2 'Ana Pérez', pos:1 'Carla Cajera', pos:9 'Empleado #9', sin 'Sin vendedor'; cliente 1 'Ferretería Alfa SRL', sin 'Sin cliente (consumidor final)', 77 'Cliente #77'; caja sin 'Sin caja (fuera del POS)', 99 'Caja #99'; forma_pago 2 'Crédito'; tipo E31 'E31 · Crédito fiscal'; no filters → []
parser OK: filtrosDesdeConsulta(['cliente'=>' 12 ','vendedor'=>'POS:3','forma_pago'=>'2','tipo'=>'e31','caja'=>'SIN','otro'=>'x']) === ['cliente'=>'12','vendedor'=>'pos:3','forma_pago'=>'2','tipo'=>'E31','caja'=>'sin']; ['tipo'=>'simple'] → ['tipo'=>'Simple']; ['cliente'=>'','caja'=>' '] → []
parser 400: cliente 'abc' '0' '-1' '1.5'; vendedor 'abc' 'pos:' 'pos:0' 'usr:x' 'admin'; forma_pago '0' '6' '9' 'sin'; tipo 'E41' 'E35' 'E3' 'x'; caja 'x' '0'; ['cliente'=>['1']] → each throws InvalidArgumentException and the message contains 'cliente' / 'vendedor' / 'forma de pago' / 'tipo de comprobante' / 'caja'
// Review Focus 1: for every view, ['caja'=>'99'] gives filas === [] and zero totales; invariant holds for every view under ['cliente'=>'1']
```

- [ ] **Step 2: Run to see them fail.** Model suite.
- [ ] **Step 3: Implement** the parser, the SQL conditions, the labels and the `filtros` key.
- [ ] **Step 4: Run.** Model suite and the pinned suite: all OK.
- [ ] **Step 5: Commit.** `git add src/Models/ReporteVentasModel.php tools/test_reporte_ventas_modelo.php`; `feat(reportes): filtros por cliente, vendedor, forma de pago, tipo y caja`.

### Task 7: `ReporteVentasSalida` — the pure half of the exports

**Files:** Create `src/Utils/ReporteVentasSalida.php`, `tools/test_reporte_ventas_salida.php`.

**Interfaces:** Consumes the model's result shape. Produces, all `public static` on `ReporteVentasSalida` (moving the controller's inline definitions here, widths in mm as today):
- `etiquetaGrupo(string $agrupar): string` — `cliente` «Cliente», `forma_pago` «Forma de pago», `usuario` «Usuario», `vendedor` «Vendedor», `caja` «Caja», `tipo` «Tipo de comprobante», `dia` «Día», `mes` «Mes», `hora` «Hora».
- `rotulo(string $agrupar): string` — «Ventas» for `documento`, else «Ventas por » + the lower-cased `etiquetaGrupo`.
- `columnas(string $agrupar): array{columnas: array, orientacion: string}` — `documento`: the ten current columns but the sixth is `['ancho'=>30,'titulo'=>'Vendedor','campo'=>'vendedor']` (was Usuario), widths summing 263, `'L'`; every grouped view: `etiqueta` (77; for `cliente` 55 plus `RNC` 22 on `cliente_rnc`), `Docs.` 18, `Base` 28, `ITBIS` 26, `Total` 30, `% total` 16 (sum 195), `'P'`.
- `rango(string $desde, string $hasta): string` — «Del 01/12/2026 al 07/12/2026»; `nombreArchivo(string $agrupar, string $desde, string $hasta): string` — `ventas_<agrupar>_<desde>_a_<hasta>`.
- `encabezadoFiltros(array $filtros): string` — «Filtros: Vendedor Ana Pérez · Caja Caja 2»: names Cliente, Vendedor, Forma de pago, Tipo, Caja in that order, each followed by its `etiqueta`, joined by « · »; `''` when empty.
- `lineasInformativas(array $totales): array` — `[['Devoluciones (ya restadas del total)', <devoluciones>], ['Descuentos (ya descontados)', <descuentos>]]`.
- `notas(string $agrupar): array` — list of footnote paragraphs: the current note text (moved verbatim from the controller) first, then, for every view, a paragraph saying the discounts are summed as each document shows them (with the ITBIS inside for the POS and for prices that include ITBIS); for `hora` a paragraph naming «Sin hora registrada» and the clock; line-view paragraphs arrive in Task 13.
- `conPorcentaje(array $filas, float $totalGeneral): array` — adds `porcentaje` (`number_format($total / $totalGeneral * 100, 1) . '%'`, `''` when the general total is 0).
- `cuerpoJson(array $reporte, string $desde, string $hasta, string $agrupar): array` — the `data` object in the order `desde, hasta, agrupar, filtros, totales, advertencias, filas`, with `filtros` as an object (`(object) []` when empty, so it encodes as `{}`).

- [ ] **Step 1: Write the failing suite** (pure checks; no DB needed except the last one):

```php
wa_chk('documento: 10 columnas, 263 mm, apaisado, la sexta es Vendedor', /* titles ['Fecha','Documento','Tipo','Cliente','Forma de pago','Vendedor','Estado','Base','ITBIS','Total'], widths sum 263, 'L', sixth campo 'vendedor' */);
wa_chk('vendedor: etiqueta, Docs., Base, ITBIS, Total, % total; 195 mm; vertical', /* widths [77,18,28,26,30,16] */);
wa_chk('cliente: con RNC', /* widths [55,22,18,28,26,30,16] */);
wa_chk('rótulos', rotulo('documento') === 'Ventas' && rotulo('vendedor') === 'Ventas por vendedor' && rotulo('tipo') === 'Ventas por tipo de comprobante' && rotulo('dia') === 'Ventas por día' && rotulo('usuario') === 'Ventas por usuario');
wa_chk('filtros del encabezado', encabezadoFiltros(['vendedor'=>['valor'=>'usr:2','etiqueta'=>'Ana Pérez'],'caja'=>['valor'=>'2','etiqueta'=>'Caja 2']]) === 'Filtros: Vendedor Ana Pérez · Caja Caja 2' && encabezadoFiltros([]) === '');
wa_chk('líneas informativas', lineasInformativas(['devoluciones'=>413.0,'descuentos'=>150.0]) === [['Devoluciones (ya restadas del total)',413.0],['Descuentos (ya descontados)',150.0]]);
wa_chk('% total: 5117.40 de 13143.40 es 38.9%, y sin total no hay porcentaje', /* conPorcentaje */);
wa_chk('JSON: sin filtros sale {} y con filtro un objeto', /* json_encode(cuerpoJson(...)) contains '"filtros":{}' / '"filtros":{"caja":{"valor":"2","etiqueta":"Caja 2"}}'; key order as above */);
wa_chk('notas: la base, los descuentos y, en hora, «Sin hora registrada»', /* str_contains on notas('vendedor') and notas('hora') */);
wa_chk('nombre de archivo y rango', nombreArchivo('vendedor','2026-12-01','2026-12-07') === 'ventas_vendedor_2026-12-01_a_2026-12-07' && rango('2026-12-01','2026-12-07') === 'Del 01/12/2026 al 07/12/2026');
```

- [ ] **Step 2: Run to see it fail.** `php -d extension=pdo_sqlite tools/test_reporte_ventas_salida.php` — class not found.
- [ ] **Step 3: Implement** the class.
- [ ] **Step 4: Run.** Expected: all OK.
- [ ] **Step 5: Commit.** `git add src/Utils/ReporteVentasSalida.php tools/test_reporte_ventas_salida.php`; `feat(reportes): definiciones de salida compartidas por el PDF y el Excel`.

### Task 8: PDF, Excel and a slim controller

**Files:** Modify `src/Utils/Pdf/ReporteVentasPdf.php`, `src/Utils/ReporteVentasSalida.php`, `src/Controllers/reporteVentasController.php`, `tools/test_reporte_ventas_salida.php`.

**Interfaces:**
- Consumes: Task 7.
- Produces: `ReporteVentasPdf::__construct(string $orientacion, ?array $emisor = null)` (`['razon_social'=>string,'rnc'=>string]`; when given, no DB is touched); `configurar(string $titulo, string $subtitulo, array $columnas, string $filtros = ''): void` (a non-empty `$filtros` prints as one more right-aligned header line, and the column band starts below it); `lineasInformativas(array $lineas): void` (called after `tabla()`: one small italic line per `[label, amount]`, label right-aligned up to the Total column, amount in the Total column); `ReporteVentasSalida::pdf(array $reporte, string $agrupar, string $desde, string $hasta, ?array $emisor = null): string` and `ReporteVentasSalida::xlsx(array $reporte, string $agrupar, string $desde, string $hasta): string` returning the file bytes.

Excel layout (`xlsx`): title row, range row, a `Filtros: …` row only when filters exist, a blank row, the header row (frozen with the rows above it), the data rows (dates as `DD/MM/AAAA`, money as numbers in `XlsxWriter::DINERO`), a blank row, the `TOTAL` row, then the two info lines (label in the first column, amount in the Total column), a blank row, the warnings, and each note on its own row. The PDF mirrors that: title, range, the filters line, the table, the TOTAL row, the info lines, warnings, notes. The controller keeps its auth, OPTIONS, 405 and date/agrupar/format validation untouched; it calls `ReporteVentasModel::filtrosDesdeConsulta($_GET)` (an `InvalidArgumentException` becomes the 400 through `$rvError`), then `ReporteVentasModel::reporte(...)`, then `cuerpoJson` / `pdf` / `xlsx`; its inline column and note definitions are deleted and its header comment stops saying vendedor and usuario are the same thing.

- [ ] **Step 1: Write the failing checks** in the salida suite (fixture model + `ReporteVentasSalida`, PDF built with `$emisor = ['razon_social'=>'Empresa de Prueba SRL','rnc'=>'101000000']`). Test helpers local to the suite: `rv_hoja(string $xlsx): array` (rows of cell strings, empty cells as `''`: walk the zip's local headers — signature `PK\x03\x04`, method at offset 8, compressed size at 18, name length at 26, extra length at 28, `gzinflate` when the method is 8 — take `xl/worksheets/sheet1.xml`, read each `<row>`'s `<c>` elements from `<is><t>` or `<v>`) and `rv_pdf_textos(string $pdf): string` (as `tools/test_cotizacion_estandar.php` lines 456–475: split the `stream … endstream` blocks, `gzuncompress`, join every `(…) Tj` string with `\(`, `\)`, `\\` unescaped; search it for `mb_convert_encoding($needle, 'ISO-8859-1', 'UTF-8')`).

```php
wa_chk('xlsx: empieza con PK y el título, el rango y el encabezado son los de la vista', /* vendedor over RV_DESDE..RV_HASTA: row 1 'Ventas por vendedor', 'Del 30/11/2026 al 07/12/2026', header ['Vendedor','Docs.','Base','ITBIS','Total','% total'] */);
wa_chk('xlsx: TOTAL y, justo debajo, las dos líneas informativas con su monto en la columna Total', /* TOTAL row: 12, 12450, 693, 13143.4, '100%'; next rows: 'Devoluciones (ya restadas del total)' → 413 and 'Descuentos (ya descontados)' → 150 in column index 4 */);
wa_chk('xlsx: sin filtros no hay fila «Filtros:»; con ["caja"=>"2"] hay «Filtros: Caja Caja 2»', ...);
wa_chk('pdf: empieza con %PDF y trae las dos líneas informativas', /* rv_pdf_textos contains both labels */);
wa_chk('pdf: filtrado, el encabezado dice «Filtros: Vendedor Ana Pérez»', ...);
wa_chk('detalle: el PDF y el Excel dicen Vendedor y no Usuario', ...);
wa_chk('controlador (leído como texto): usa filtrosDesdeConsulta y ReporteVentasSalida, ya no define columnas ni «Usuario / vendedor»', /* str_contains / !str_contains on src/Controllers/reporteVentasController.php */);
// Review Focus 1: reporte('2027-01-01','2027-01-31', $vista) exported with pdf() and xlsx() for 'documento', 'vendedor' and 'hora': nothing throws, the bytes start with %PDF / PK, and the xlsx has its header row and a TOTAL row with 0
// Review Focus 3: with 'UPDATE clients SET company_name = ? WHERE id = 1' set to 'Ferretería "Alfa" & Hijos <SRL> € 😀', agrupar 'cliente': xlsx bytes parse as XML (simplexml_load_string over the sheet part) and the cell text equals the name; the pdf still generates
```

- [ ] **Step 2: Run to see them fail.** Salida suite — `pdf`/`xlsx` missing.
- [ ] **Step 3: Implement** the PDF changes, `pdf()`/`xlsx()` and the slim controller. `php -l` each touched file.
- [ ] **Step 4: Run.** Both suites and `php tools/express_baseline.php --comparar --suites=test_write_ahead_puro`: all OK.
- [ ] **Step 5: Commit.** `git add src/Utils/Pdf/ReporteVentasPdf.php src/Utils/ReporteVentasSalida.php src/Controllers/reporteVentasController.php tools/test_reporte_ventas_salida.php`; `feat(reportes): PDF y Excel con filtros, devoluciones y descuentos; el controlador solo despacha`.

### Task 9: Migration 043 and its bookkeeping

**Files:** Create `db/migrations/043_facturas_date_index.sql`; modify `db/tenant_schema.sql`, `db/migrations/README.md`, `tools/verificar_migraciones_tenant.sql`, `docs/database/schema.md`, `docs/integrations/alta-tenant-runbook.md`, `tools/test_cotizacion_estandar.php` (line 86), `tools/test_reporte_ventas_modelo.php`.

**Interfaces:** Produces index `idx_facturas_date` on `facturas(date)` and a verifier row `043`. 043 is **not** a deployment gate (§4.8).

- [ ] **Step 1: Write the failing text checks** (new section «Migración 043 y sus registros» in the model suite, in the style of `tools/test_cotizacion_estandar.php` lines 75–88):

```php
wa_chk('043: agrega idx_facturas_date sobre date', preg_match('/ADD KEY idx_facturas_date \(`?date`?\)/i', $m043) === 1);
wa_chk('043: idempotente (information_schema.STATISTICS, PREPARE, EXECUTE, DEALLOCATE, DO 0)', ...);
wa_chk('043: lleva la guardia de base del README', str_contains($m043, 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
wa_chk('043: no toca datos', !preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|INSERT)\b/i', $sinComentarios));
wa_chk('043: el encabezado dice que no es puerta de despliegue', str_contains($m043, 'NO es puerta'));
wa_chk('snapshot: encabezado 012..043 y KEY idx_facturas_date (date) en facturas', ...);
wa_chk('verificador de tenant: fila 043', str_contains($verificador, "SELECT '043', '043_facturas_date_index.sql'"));
wa_chk('README de migraciones nombra la 043', ...);
```

- [ ] **Step 2: Run to see them fail.** Model suite — the 043 section FAILS.
- [ ] **Step 3: Implement.** The migration follows `db/migrations/042_cotizacion_notas.sql` exactly in shape: header (POR QUÉ, QUÉ HACE, CÓMO CORRERLA, ORDEN: «NO es puerta de despliegue: el reporte funciona sin el índice, solo más lento; va antes o después del código»), `SET @db := DATABASE();`, the README guard, a `@falta_043` from `information_schema.STATISTICS` (`TABLE_NAME = 'facturas' AND INDEX_NAME = 'idx_facturas_date'`), `ALTER TABLE \`db\`.facturas ADD KEY idx_facturas_date (\`date\`)` or `DO 0`, `PREPARE/EXECUTE/DEALLOCATE`, and a final `SELECT @db AS base, …` showing the index. Registries: `db/tenant_schema.sql` header line 8 `012..042` → `012..043` and `KEY idx_facturas_date (date)` after `idx_facturas_turno` in `facturas`; `db/migrations/README.md` lines 7, 8, 20, 30 and 139–141 (counts «hasta la 043», the idempotent-with-`PREPARE/EXECUTE` list, the guard list) plus a «Tenant 043» paragraph after the 042 one saying it is not a gate; `tools/verificar_migraciones_tenant.sql` header text (it mentions up to 040/041/042, and which ones are repeatable) and a row `043` after the 042 row checking the index in `information_schema.STATISTICS`; `docs/database/schema.md` `### facturas` mentions `idx_facturas_date` (migración 043) beside the other index notes; `docs/integrations/alta-tenant-runbook.md` step 3 (it says **all** rows must say `APLICADA`): add that 043 only speeds up the sales report, so `FALTA` there does not block emitting; `tools/test_cotizacion_estandar.php:86` expects `'012..043'`.
- [ ] **Step 4: Run.** Model suite, `php -d extension=pdo_sqlite tools/test_cotizacion_estandar.php`, `php tools/check_tenant_schema_orden.php`, `php -d extension=pdo_sqlite tools/test_express_entitlements.php`, `php tools/express_baseline.php --comparar`: all OK.
- [ ] **Step 5: Apply to the demo only.** From the **main checkout** (it holds the `.env`), run the console on `smhynzte_003` with a scratch copy of the file where `'performance_schema', ` is removed with `sed` (the console's static check rejects that word in the README guard; show the one-line diff), `--ejecutar`, **twice** to prove it repeats; then run the worktree's `tools/verificar_migraciones_tenant.sql` read-only on 003 (`--file` with its absolute path) and report: row 043 `APLICADA`, no row `FALTA`. Every other DB is production: hand the user the file and say plainly it is not a gate.
- [ ] **Step 6: Commit.** `git add db/migrations/043_facturas_date_index.sql db/tenant_schema.sql db/migrations/README.md tools/verificar_migraciones_tenant.sql docs/database/schema.md docs/integrations/alta-tenant-runbook.md tools/test_cotizacion_estandar.php tools/test_reporte_ventas_modelo.php`; `feat(reportes): migracion 043, indice por fecha de las facturas (no es puerta de despliegue)`.

### Task 10: Validate the real SQL against the demo (read-only)

**Files:** none (scratch work in the session scratchpad; nothing committed).

- [ ] **Step 1: Print the new SQL.** A scratch script that builds `ReporteVentasModel` over a recording connection (like `WaS10Reporte` in `tools/test_write_ahead_puro.php` §10) and runs `fetchDocumentos` for a day, a month and a year of the demo's data, once with no filters and once with `['caja'=>'1']`, writing each SQL with its parameters inlined (`quote`) to a `.sql` file. Take the old SQL from `git show $BASE:src/Models/ReporteVentasModel.php` for the same ranges.
- [ ] **Step 2: Compare on 003.** From the main checkout run `php -d extension=pdo_mysql tools/produccion-lectura/sql.php --db=smhynzte_003 --file=<scratch>.sql` (read-only). For each range wrap old and new as `SELECT COUNT(*), SUM(id), SUM(total), SUM(base), SUM(itbis) FROM (<query>) x`. Expected: identical numbers old versus new without filters; with `['caja'=>'1']` a subset whose figures match a plain `WHERE`.
- [ ] **Step 3: Check the index is used.** `EXPLAIN` the new query for the day range: `f` and the derived table's `ff` show `idx_facturas_date` in `key`. Report anything else to the user instead of changing the SQL silently.

### Task 11: Documentation, the CI step, and the entrega 1 handoff

**Files:** Modify `docs/modules/reporte-ventas.md`, `docs/specs/pos.md`, `docs/README.md`, `.github/workflows/express-api.yml`.

- [ ] **Step 1: Rewrite `docs/modules/reporte-ventas.md`** for entrega 1: parameters, the ten `agrupar` values (`documento` plus nine groupings) with their keys and labels, the five filters and their 400s, `data.filtros`, the six totals (and that `descuentos` mixes price bases, §4.6), the exports (Vendedor in the detail, filters header, info lines), the identity rule (§4.2), the clock warning, performance and the 043 index. Keep the sentence about `ENVIO_INCIERTO` (a check in `tools/test_write_ahead_puro.php` §13 reads it). Say that the detail export now shows Vendedor where it showed Usuario. In `docs/specs/pos.md` mark N1 (the sales by cashier and by caja) as done by this report. In `docs/README.md` update the `reporte-ventas.md` module row and add this spec to the specs table.
- [ ] **Step 2: Add the CI step** after the «Productos» step:

```yaml
      - name: "Reporte de ventas: modelo sobre SQLite (vistas, filtros, totales) y exportaciones PDF y Excel"
        run: |
          for f in tools/test_reporte_ventas_modelo.php tools/test_reporte_ventas_salida.php; do
            php "$f" || exit 1
          done
```

- [ ] **Step 3: Run everything.** Both new suites, `php tools/express_baseline.php --comparar`, `php tools/check_tenant_schema_orden.php`, `php -d extension=pdo_sqlite tools/test_express_entitlements.php`, and `php -l` on every touched `.php`. Expected: all OK, `test_write_ahead_puro.php` still 459. In the main checkout `git status --short` shows the same files it showed at the start (plus the two untracked documents).
- [ ] **Step 4: Commit.** `git add docs/modules/reporte-ventas.md docs/specs/pos.md docs/README.md .github/workflows/express-api.yml`; `docs(reportes): reporte de ventas ampliado (entrega 1) y su paso de CI`.
- [ ] **Step 5: Hand off entrega 1 to the user.** Report: the commits on the worktree's `HEAD`; the files to upload as whole files (`src/Models/ReporteVentasModel.php`, `src/Controllers/reporteVentasController.php`, `src/Utils/ReporteVentasSalida.php`, `src/Utils/Pdf/ReporteVentasPdf.php`); the gate (migrations **030 and 040** must say `APLICADA` in every tenant DB, checked with `tools/verificar_migraciones_tenant.sql`; 043 is optional and can run any time); that the `fiscalo` screen was not touched and must be opened against the new API before release (§7); that `docs/README.md` overlaps the user's own uncommitted edit (check with `git merge-file -p` after `tr -d '\r'`, per the stale-checkout notes, before they merge). **Ask for the go to push** (`git fetch origin`, rebase on `origin/master` if it moved, `git push origin HEAD:master`). After the push, delete the two untracked copies of the spec and the plan from the main checkout once `git hash-object` equals the pushed blobs, so the user's next `git merge --ff-only origin/master` is not refused.

---

# Part B — Entrega 2

### Task 12: Line views — `producto` and `categoria`

**Files:** Modify `src/Models/ReporteVentasModel.php`, `tools/test_reporte_ventas_modelo.php`.

**Interfaces:**
- Consumes: Tasks 3, 5, 6.
- Produces: `AGRUPACIONES` gains `producto`, `categoria`; `private function fetchLineas(string $desde, string $hasta, array $filtros, string $por): array` returning one entry per product (`$por = 'producto'`) or per category (`'categoria'`): `['clave'=>string,'etiqueta'=>string,'sku'=>?string,'cantidad'=>int,'unidades'=>float,'base'=>float,'itbis'=>float]`, aggregated in SQL with the same document `WHERE` as `fetchDocumentos` (shared builder, so the filters and the range bound the lines too), signed by the document type (E34 negative), lines without a product keyed `libre` or, for E34, `nc_sin_producto`; `cantidad` counts distinct documents.

Rows (§4.4): `{clave, etiqueta, [sku in producto], cantidad, unidades, base, itbis, total}` with `total = round(base + itbis, 2)`, ordered total descending, plus these rows built from the **document** pass, shown only when their base, itbis or total is not zero: `libre` «Línea libre (sin producto)», `nc_sin_producto` «Notas de crédito sin producto», `sin_lineas` «Documentos sin líneas guardadas» (the documents without lines: `base = total`, `itbis 0`, `unidades 0`, `cantidad` = how many), `ajustes` «Ajustes y otros cargos» (Σ over documents with lines of `total − (base + itbis)`, already signed; `base 0`, `itbis 0`, `unidades 0`, `cantidad` = documents whose adjustment is not zero). In `producto` the `sku` of special rows is `null`; in `categoria` products without category go to key `sin` «Sin categoría» and the label is the category's name today. `totales` still come from the documents.

- [ ] **Step 1: Write the failing tests** (`clave|etiqueta[|sku]|cantidad|unidades|base|itbis|total`, fixture, `RV_DESDE..RV_HASTA`):

```php
producto:  ['sin_lineas|Documentos sin líneas guardadas||1|0|5000.00|0.00|5000.00', '1|Arroz selecto|A-1|3|34|3400.00|0.00|3400.00', '2|Aceite 1 L|A-2|5|24|2400.00|396.00|2796.00',
            '3|Martillo|H-1|3|3|1050.00|189.00|1239.00', '4|Servicio técnico|S-1|1|1|600.00|108.00|708.00', 'libre|Línea libre (sin producto)||2|2|200.00|36.00|236.00',
            'ajustes|Ajustes y otros cargos||1|0|0.00|0.00|0.40', 'nc_sin_producto|Notas de crédito sin producto||1|-2|-200.00|-36.00|-236.00']
categoria: ['1|Alimentos|6|58|5800.00|396.00|6196.00', 'sin_lineas|Documentos sin líneas guardadas|1|0|5000.00|0.00|5000.00', '2|Ferretería|3|3|1050.00|189.00|1239.00',
            'sin|Sin categoría|1|1|600.00|108.00|708.00', 'libre|Línea libre (sin producto)|2|2|200.00|36.00|236.00', 'ajustes|Ajustes y otros cargos|1|0|0.00|0.00|0.40',
            'nc_sin_producto|Notas de crédito sin producto|1|-2|-200.00|-36.00|-236.00']
// rv_invariante is true for both (base 12450.00, itbis 693.00, total 13143.40); none of the 7777.00 lines of documents 13–18 appears anywhere
filtered: ['caja'=>'1'] producto → ['1|Arroz selecto|A-1|1|20|2000.00|0.00|2000.00', '2|Aceite 1 L|A-2|1|1|100.00|18.00|118.00'], totales cantidad 2, base 2100.00, itbis 18.00, total 2118.00, descuentos 100.00
          ['tipo'=>'E34'] producto → ['3|Martillo|H-1|1|-1|-150.00|-27.00|-177.00', 'nc_sin_producto|Notas de crédito sin producto||1|-2|-200.00|-36.00|-236.00'], devoluciones 413.00, descuentos 0.00
// Review Focus 2: UPDATE factura_items SET quantity = 2.5 WHERE factura_id = 1 AND product_id = 1 → Arroz unidades 26.5 (34 − 10 + 2.5), not 26 or 27
// Review Focus 5: UPDATE products SET nombre = 'Aceite 1 L' WHERE id = 1 → still two rows (keys '1' and '2') both labelled 'Aceite 1 L'; UPDATE categories SET nombre = 'Alimentos' WHERE id = 2 → two 'Alimentos' rows in categoria
// Review Focus 1: reporte('2027-01-01','2027-01-31', 'producto'|'categoria') → filas === [] and zero totales; ['caja'=>'99'] too
```

- [ ] **Step 2: Run to see them fail.** Model suite.
- [ ] **Step 3: Implement** `fetchLineas`, the special rows (accumulated in the document loop) and the two views.
- [ ] **Step 4: Run.** Model suite and the pinned suite: all OK.
- [ ] **Step 5: Commit.** `git add src/Models/ReporteVentasModel.php tools/test_reporte_ventas_modelo.php`; `feat(reportes): ventas por producto y por categoria con sus filas de cuadre`.

### Task 13: Exports for the line views and the entrega 2 documentation

**Files:** Modify `src/Utils/ReporteVentasSalida.php`, `src/Utils/Pdf/ReporteVentasPdf.php` (the cell format of `unidades`), `tools/test_reporte_ventas_salida.php`, `docs/modules/reporte-ventas.md`, `docs/README.md`.

**Interfaces:** `etiquetaGrupo` gains `producto` «Producto» and `categoria` «Categoría» (so `rotulo` gives «Ventas por producto» and «Ventas por categoría»); `columnas('producto'|'categoria')` is the grouped layout with `Unidades` (`campo` `unidades`, width 18, right-aligned) before `Docs.` and the first column narrowed to 59 (widths `[59,18,18,28,26,30,16]`, sum 195, `'P'`); `notas()` gains a paragraph for these views naming the four special rows and saying product and category are today's, not the sale date's. Units print with up to three decimals, trailing zeros trimmed (`26.5`, `34`, `-2`), as numbers in the xlsx.

- [ ] **Step 1: Write the failing checks:** the two layouts above; `notas('producto')` mentions «Línea libre (sin producto)» and «Notas de crédito sin producto»; the xlsx of `producto` over the fixture has the row `Notas de crédito sin producto` with `-2` in the Unidades column and its TOTAL row equals the totales; the PDF text contains «Línea libre (sin producto)»; Review Focus 2 and 1 again on exports (a quantity of `2.5` shows `26.5` in both files; an empty `producto` report exports without error).
- [ ] **Step 2: Run to see them fail.** Salida suite.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Documentation.** In `docs/modules/reporte-ventas.md` add `producto` and `categoria` (rows, the four special rows, the invariant, units, "today's" names) and update the `docs/README.md` module row.
- [ ] **Step 5: Run everything** as in Task 11 Step 3, then commit: `git add src/Utils/ReporteVentasSalida.php src/Utils/Pdf/ReporteVentasPdf.php tools/test_reporte_ventas_salida.php docs/modules/reporte-ventas.md docs/README.md`; `feat(reportes): exportaciones de producto y categoria; documentacion de la entrega 2`.
- [ ] **Step 6: Hand off entrega 2.** Same shape as Task 11 Step 5 (files to upload: `src/Models/ReporteVentasModel.php`, `src/Utils/ReporteVentasSalida.php`, `src/Utils/Pdf/ReporteVentasPdf.php`; no new migration or gate), ask for the push go, then remove the worktree (`git worktree remove .claude/worktrees/reporte-ventas`) and any scratch files.
