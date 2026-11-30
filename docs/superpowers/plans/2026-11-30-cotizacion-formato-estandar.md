# Cotización `estandar` Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The four `app` tenants that quote with Gratex's paper today (and every new tenant) quote with a neutral `estandar` format: prices before ITBIS with ITBIS on top, per-quote notes, `COT-000001` numbering, a paper with no Gratex data, "Enviar por correo" and Facturar kept; and Gratex's own totals stop overflowing.

**Architecture:** Part A (`api-gratex`, Tasks 1-9): `EstandarFormato` and a pure FPDF renderer borrow Ferretería's public rules; `cotizacionModel` writes `notas` in a separate statement, only when a format passes that key; migrations tenant 042 and master 025. Part B (`fiscalo`, Tasks 10-14): a trimmed copy of Ferretería's editor under `formatos/estandar/` with its own `schema.ts`, registered beside `gratex` and `ferreteria`. Part A ships first (API before front end).

**Tech Stack:** PHP 8.3 without Composer (FPDF 1.8 vendored), plain-SQL migrations, pure PHP CLI suites; React + TypeScript (Vite), zod, plain Node test scripts.

**Spec:** `docs/specs/cotizacion-formato-estandar.md` (read it first; this plan does not repeat its rules).

## Global Constraints

- PHP 8.3 syntax only: CI lints with 8.3 and the local PHP is 8.5. No property hooks, asymmetric visibility, `array_find` / `array_any`.
- No Composer. FPDF is `vendor/fpdf/fpdf.php` (tracked). Core fonts only (Helvetica); every string handed to FPDF goes through `mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8')`.
- No server, mock backend, browser or local database (the user runs those). Verification is `php -l`, pure CLI suites (`php tools/test_cotizacion_estandar.php`, no DB), and in `fiscalo` `node scripts/test-*.ts`, `npm run typecheck`, `npm run lint`.
- Migrations are written here and run by the user on the host. Never run `sql.php` with `--ejecutar` or `--probar` unless the user OKs the exact SQL (and only against `smhynzte_003`). `tools/produccion-lectura/` is git-ignored and exists only in the main checkout `C:\Users\Signos\Documents\edwin\api-gratex`: call it by absolute path, `--analizar` only.
- Migration numbers: tenant **042**, master **025** (the series end at 041 and 024 on `origin/master`, 2026-11-30). Re-list `origin` before creating them (README rule); if taken, use the next free number.
- No new arithmetic: totals are `FerreteriaFormato::totales`, lines `normalizarLinea` / `aplicarCatalogoLineas`, numbering `cotizacionModel::crearConFormato` (`COT-000001`), RNC `formatearRnc`.
- Nothing Gratex or Ferretería executes may name `notas`: only `EstandarFormato` passes the `notas` key in `$cot`, and only then the model writes it.
- `notas`: at most 2000 characters after normalization; blank → `NULL`. Format key `estandar`; body key `"formato": "estandar"` (409 guard).
- The paper never contains: `Gratex`, `790371603`, `pagoenlinea`, `849-401-1017`, `60%`. Exact labels: `COTIZACIÓN`, `VISTA PREVIA` (no code), `COTIZADO A`, `Cant.`, `Descripción`, `Precio`, `ITBIS`, `Importe`, `Subtotal`, `Descuento`, `ITBIS 18%` (only when `etiqueta_itbis` says so, else `ITBIS`), `TOTAL RD$`, `Notas y condiciones`, `Aceptada por (firma y sello)`, `Página X de Y` (only with more than one page). Date `dd/mm/aaaa`; amounts `number_format($x, 2)`; prices `EcfDocumento::textoPrecio`. Fields without data print neither value nor label.
- Amounts never leave their cell (design range up to 99,999,999.99; beyond it the font shrinks to 7 pt, never an overflow or an exception).
- Existing `src/*.php` and several docs are CRLF in the working tree: edit them with the Edit tool (no heredocs, no `sed -i`). New files are LF.
- User-facing strings and docs in Spanish with accents; code comments in ASCII Spanish like the surrounding code.
- Git: explicit paths only, never `git add -A` / `git add .`; feature branches only, never pushed or merged; **commit only if the user has asked** (style `tipo(scope): descripción en español sin tildes`, Spanish body, the session's `Co-Authored-By` trailer). `tools/out/` (sample PDFs) is never staged.
- Language of this plan: English; identifiers and literals as they are in the code.

## Review Focus

1. Notes at the edges: one unbroken 2000-character token, CRLF / tabs / control characters, accents and non-Latin-1 (emoji), whitespace-only → no wrapping failure, no exception, no overflow, blank → `NULL`. → Tasks 4 and 7.
2. `sent_email` as `"true"`, `1`, `"1"` or absent must not send mail; only the boolean `true`. → Task 4.
3. A DB without migration 042 (or any failure) while saving a quote with notes: whole transaction rolled back, nothing half-written, a generic message that names no column. → Task 5.
4. Money extremes on the paper: 1,234,567,890.12, a 100% discount (all zeros), exempt-only lines (`ITBIS`, not `ITBIS 18%`). → Task 7.
5. An unreadable logo file, and an emisor and client with every optional field empty: no exception, no empty labels. → Task 6.

## File Structure

| File | Change | Responsibility |
|---|---|---|
| `src/Utils/CotizacionPdfGenerator.php` | modify | Gratex totals geometry as named constants (T1) |
| `db/migrations/042_cotizacion_notas.sql` | create | `cotizaciones.notas TEXT NULL` (T2) |
| `db/tenant_schema.sql`, `tools/verificar_migraciones_tenant.sql`, `db/migrations/README.md`, `docs/database/schema.md` | modify | snapshot, verifier row, README lists, schema doc for 042 (T2) |
| `db/master_migrations/025_cotizacion_formato_estandar.sql` | create | column default `estandar` + the tenants switch (T3) |
| `db/master_schema.sql`, `tools/verificar_migraciones_master.sql` | modify | snapshot and verifier row for 025 (T3) |
| `src/Utils/Cotizacion/EstandarFormato.php` | create | the format: pure rules (T4) and the contract methods (T8) |
| `src/Models/cotizacionModel.php` | modify | notes write, `getClienteParaPapel`, `enviarCotizacionPorCorreo` (T5) |
| `src/Utils/Cotizacion/EstandarCotizacionHoja.php` | create | FPDF helper: footer, fit and wrap measures (T6, T7) |
| `src/Utils/Cotizacion/EstandarCotizacionPdf.php` | create | pure renderer of the paper (T6, T7) |
| `src/Utils/Cotizacion/CotizacionFormatos.php` | modify | registry line (T8) |
| `tools/test_cotizacion_estandar.php` | create | CLI suite, one section per task (T1-T8) |
| `tests/test_cotizaciones_estandar.http`, three docs, baseline registration | create / modify | manual API script, docs, CI baseline (T9) |
| `fiscalo/src/api/types.ts`, `src/api/cotizaciones.ts` | modify | input type and calls (T10) |
| `fiscalo/src/features/cotizaciones/formatos/estandar/schema.ts` | create | validation, body, mail result (T11) |
| `fiscalo/.../estandar/EstandarCotizacionForm.tsx` | create | the editor (T12) |
| `fiscalo/.../formatos/formatoId.ts`, `index.ts`, `AccionesCotizacion.tsx` | modify | registration and row actions (T13) |
| `fiscalo/scripts/test-schema-cotizacion-estandar.ts`, `scripts/test-nav-formato.ts` | create / modify | Node suites (T11, T13) |

---

## Setup (before Task 1)

- [ ] Use `superpowers:using-git-worktrees`. `git fetch origin` in both repos, then: `api-gratex` worktree `.claude/worktrees/cotizacion-estandar` on new branch `feat/cotizacion-estandar` from `origin/master`; `fiscalo` worktree `.claude/worktrees/cotizacion-estandar` on `feat/cotizacion-estandar` from `origin/main`, with `node_modules` linked: `cmd //c "mklink /J <worktree>\node_modules <fiscalo main checkout>\node_modules"`. Never build in the two main checkouts (stale and carrying the user's uncommitted work).
- [ ] Copy this plan and `docs/specs/cotizacion-formato-estandar.md` from the main `api-gratex` checkout into the new worktree (same paths). They stay untracked.
- [ ] Baseline in the `api-gratex` worktree: `php tools/test_cotizacion_ferreteria.php` ends `595/595 OK` and `php tools/test_conduces.php` ends `N/N OK` (note N). If either fails before any change, stop and tell the user.

---

### Task 1: Gratex totals cells fit their amounts

**Files:**
- Create: `tools/test_cotizacion_estandar.php` (harness and section 1; every later task adds its section above the summary line)
- Modify: `src/Utils/CotizacionPdfGenerator.php` (`generatePdf`: the four totals groups after the `// Subtotal` comment, about lines 542-576; new private consts)

**Interfaces:**
- Produces: private consts on `CotizacionPdfGenerator`: `TOTALES_BORDE_DERECHO = 207.9`, `TOTALES_ANCHO_ETIQUETA = 23.0`, `TOTALES_ANCHO_VALOR = 28.0` (mm). The suite harness: `$fallos`, `$total`, `$chk(string, bool)`, `$leer(string $rutaRelativa): string`, `$escribirPdf` (true with `--pdf`), and the closing `printf("\n%d/%d OK\n", $total - $fallos, $total); exit($fallos === 0 ? 0 : 1);` (the format `express_baseline.php` reads).

- [ ] **Step 1: Write the harness and the failing section** — harness as `tools/test_cotizacion_ferreteria.php` lines 26-45 (`$fallos`, `$total`, `$chk`), `require_once` of `src/Utils/Pdf/BrandingResolver.php`, `src/Utils/Cotizacion/Redondeo.php` and `src/Utils/CotizacionPdfGenerator.php`, `BrandingResolver::sinMarcaGlobal()`, `ini_set('error_log', sys_get_temp_dir() . '/test_cotizacion_estandar.log')`. Section `T1: papel de Gratex`:

  ```php
  $k = static fn(string $n): float => (new ReflectionClassConstant('CotizacionPdfGenerator', $n))->getValue();
  $p = new FPDF('P', 'mm', 'Letter'); $p->AddPage();
  $ancho = static function (string $estilo, string $txt) use ($p): float { $p->SetFont('Arial', $estilo, 11); return $p->GetStringWidth($txt); };
  $chk('totales: la celda de valor (1 mm de margen por lado) cubre 99,999,999.99 a 11 pt', $ancho('', '99,999,999.99') <= $k('TOTALES_ANCHO_VALOR') - 2);
  $chk('totales: la celda de etiqueta cubre la mas ancha en negrita (Descuento)',
      max(array_map(fn($t) => $ancho('B', $t), ['Sub Total', 'Descuento', 'ITBIS', 'Total RD$'])) <= $k('TOTALES_ANCHO_ETIQUETA') - 2);
  $chk('totales: el borde derecho no se mueve (207.9 mm)', $k('TOTALES_BORDE_DERECHO') === 207.9);
  $chk('totales: la etiqueta empieza a 2 mm o mas de los recuadros de condiciones (terminan en x=152)',
      $k('TOTALES_BORDE_DERECHO') - $k('TOTALES_ANCHO_VALOR') - $k('TOTALES_ANCHO_ETIQUETA') >= 154.0);
  ```

- [ ] **Step 2: Run to verify it fails** — `php tools/test_cotizacion_estandar.php`. Expected: `ReflectionException: Constant CotizacionPdfGenerator::TOTALES_ANCHO_VALOR does not exist`, exit 1.
- [ ] **Step 3: Implement** — add the three private consts (with an ASCII comment: right edge 215.9 − 8, where the block ended before) and, in the four groups, replace `SetX(-53)` by `SetX(self::TOTALES_BORDE_DERECHO - self::TOTALES_ANCHO_VALOR - self::TOTALES_ANCHO_ETIQUETA)`, `Cell(25, 5, …)` by `Cell(self::TOTALES_ANCHO_ETIQUETA, 5, …)` and `Cell(20, 7, …)` by `Cell(self::TOTALES_ANCHO_VALOR, 7, …)`. Nothing else in that file changes.
- [ ] **Step 4: Run to verify it passes** — `php -l src/Utils/CotizacionPdfGenerator.php` clean; the suite ends `4/4 OK`.
- [ ] **Step 5: Look at it** — under `--pdf` (create `tools/out/` if missing) the section writes `tools/out/gratex_totales.pdf` from `generateCotizacionPdf(['code' => 'PREVIEW', 'date' => '', 'items' => [24 × 28000 'Pantalla Led p3.91 (Huidu)', 1 × 24000 'Procesador A5 (Huidu)', 1 × 60000 'Instalación']], 'S')` (no `client_id`, so no DB). Run `php tools/test_cotizacion_estandar.php --pdf` (without `-d extension=pdo_mysql`) and open the PDF with the Read tool. Expected: `756,000.00`, `136,080.00` and `892,080.00` sit fully inside their grey boxes, labels right-aligned beside them, nothing else on the page changed.

**Checkpoint:** stage only `src/Utils/CotizacionPdfGenerator.php` and `tools/test_cotizacion_estandar.php`.

---

### Task 2: Tenant migration 042 (`cotizaciones.notas`)

**Files:**
- Create: `db/migrations/042_cotizacion_notas.sql`
- Modify: `db/tenant_schema.sql` (the `cotizaciones` table: `notas` as its last column; the header that says `012..041`), `tools/verificar_migraciones_tenant.sql` (row 042 after the 040 row), `db/migrations/README.md` (the active-migrations sentence, the idempotent-`PREPARE` list and the guard sentence: add 042), `docs/database/schema.md` (the `cotizaciones` paragraph)
- Test: `tools/test_cotizacion_estandar.php` (section 2)

**Interfaces:**
- Produces: column `cotizaciones.notas TEXT NULL DEFAULT NULL` (last column), the only schema fact Task 5 relies on.

- [ ] **Step 1: Write the failing section `T2: migracion 042`** (text checks, no DB):

  ```php
  $m042 = $leer('db/migrations/042_cotizacion_notas.sql');
  $sinComentarios = preg_replace('/--.*$/m', '', $m042);
  $chk('042: agrega cotizaciones.notas TEXT NULL', (bool) preg_match('/ADD COLUMN notas TEXT NULL/i', $m042));
  $chk('042: idempotente (information_schema.COLUMNS, PREPARE y DO 0)', str_contains($m042, 'information_schema.COLUMNS') && str_contains($m042, 'PREPARE') && str_contains($m042, 'DO 0'));
  $chk('042: lleva la guardia de base del README', str_contains($m042, 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
  $chk('042: no toca datos', !preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|INSERT)\b/i', $sinComentarios));
  $chk('snapshot: cotizaciones tiene notas TEXT', (bool) preg_match('/CREATE TABLE IF NOT EXISTS cotizaciones \(.*?\bnotas\s+TEXT\b.*?\) ENGINE/s', $leer('db/tenant_schema.sql')));
  $chk('snapshot: el encabezado dice 012..042', str_contains($leer('db/tenant_schema.sql'), '012..042'));
  $chk('verificador de tenant: fila 042', str_contains($leer('tools/verificar_migraciones_tenant.sql'), "SELECT '042', '042_cotizacion_notas.sql'"));
  $chk('README de migraciones nombra la 042', str_contains($leer('db/migrations/README.md'), '042'));
  $chk('schema.md nombra cotizaciones.notas', str_contains($leer('docs/database/schema.md'), 'notas'));
  ```

- [ ] **Step 2: Run to verify it fails** — `php tools/test_cotizacion_estandar.php`; the 042 checks fail (file missing, `file_get_contents` warning → empty string).
- [ ] **Step 3: Write the migration** modelled on `db/migrations/039_clients_lista_precio.sql` (header, `SET @db := DATABASE()`, the README guard against `cotizaciones`, one `ADD COLUMN notas TEXT NULL DEFAULT NULL COMMENT 'Notas y condiciones de la cotizacion (formato estandar), NULL = sin notas'` through `PREPARE` guarded by `information_schema.COLUMNS`, final result row `base, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE`). The header says: run in every tenant DB, gate = `smhynzte_003`, `_004`, `_005`, `_006` (the four switching to `estandar`), the others for parity, and that the code only names `notas` for `estandar`. Then the snapshot, verifier row (`COUNT(*) = 1` over `information_schema.COLUMNS` for `cotizaciones.notas`, same shape as the 039 row), README lists and `schema.md`.
- [ ] **Step 4: Run to verify it passes** — suite green; `php tools/check_tenant_schema_orden.php` exits 0; `php C:/Users/Signos/Documents/edwin/api-gratex/tools/produccion-lectura/sql.php --analizar --file=db/migrations/042_cotizacion_notas.sql` classifies every statement and says `no me conecte a ninguna base`.

**Checkpoint:** stage the migration, the four modified files and `tools/test_cotizacion_estandar.php`.

---

### Task 3: Master migration 025 (default `estandar` and the four tenants)

**Files:**
- Create: `db/master_migrations/025_cotizacion_formato_estandar.sql`
- Modify: `db/master_schema.sql` (`tenants.cotizacion_formato`: `DEFAULT 'estandar'`, comment `gratex | ferreteria | estandar`), `tools/verificar_migraciones_master.sql` (row 025)
- Test: `tools/test_cotizacion_estandar.php` (section 3)

**Interfaces:**
- Produces: nothing code relies on. It is the switch the user runs last (spec §4.1, §4.10).

- [ ] **Step 1: Write the failing section `T3: master 025`**:

  ```php
  $m025 = $leer('db/master_migrations/025_cotizacion_formato_estandar.sql');
  $sc = preg_replace('/--.*$/m', '', $m025);
  $chk("025: el default de la columna pasa a 'estandar'", (bool) preg_match("/ALTER TABLE tenants\s+ALTER COLUMN cotizacion_formato SET DEFAULT 'estandar'/i", $sc));
  $chk("025: el UPDATE toca solo tipo 'app', formato 'gratex' y deja fuera el id 1",
      (bool) preg_match("/UPDATE tenants\s+SET cotizacion_formato = 'estandar'\s+WHERE tipo = 'app' AND cotizacion_formato = 'gratex' AND id <> 1/i", $sc));
  $chk('025: un SELECT antes y otro despues del UPDATE',
      ($u = stripos($sc, 'UPDATE tenants')) !== false && stripos($sc, 'SELECT') < $u && strripos($sc, 'SELECT') > $u);
  $chk('025: solo un UPDATE y ninguna otra escritura', substr_count(strtoupper($sc), 'UPDATE ') === 1 && !preg_match('/\b(DELETE|DROP|TRUNCATE|INSERT)\b/i', $sc));
  $chk("master_schema: default 'estandar' y comentario con las tres claves",
      (bool) preg_match("/cotizacion_formato\s+VARCHAR\(40\)\s+NOT NULL DEFAULT 'estandar'/", $leer('db/master_schema.sql')) && str_contains($leer('db/master_schema.sql'), 'gratex | ferreteria | estandar'));
  $chk('verificador de master: fila 025', str_contains($leer('tools/verificar_migraciones_master.sql'), "SELECT '025', '025_cotizacion_formato_estandar.sql'"));
  ```

- [ ] **Step 2: Run to verify it fails** — the 025 checks fail.
- [ ] **Step 3: Write the migration** — plain `ALTER` and `UPDATE` (both already repeatable), the preview `SELECT` (id, nombre, tipo, db_name, cotizacion_formato of what will change; today exactly ids 5, 9, 17, 20) before and a verification `SELECT` after, and a header that says: run on the master DB only, the user runs it last (after the API and `fiscalo` are uploaded), and the rollback `UPDATE tenants SET cotizacion_formato = 'gratex' WHERE id IN (5, 9, 17, 20);`. Follow the master conventions of `db/master_migrations/011_add_tenant_cotizacion_formato.sql` and the README. Verifier row: `APLICADA` when `COLUMN_DEFAULT = 'estandar'` for `tenants.cotizacion_formato`. Because it is not written with `PREPARE`, it does not go in the README's idempotent-`PREPARE` list; if you do write it with `PREPARE`, add 025 to that list and to the text `tools/test_express_entitlements.php` checks, in the same change.
- [ ] **Step 4: Run to verify it passes** — suite green; `php tools/test_express_entitlements.php` still passes.

**Checkpoint:** stage the migration, the two modified files and `tools/test_cotizacion_estandar.php`.

---

### Task 4: `EstandarFormato` pure rules

**Files:**
- Create: `src/Utils/Cotizacion/EstandarFormato.php`
- Test: `tools/test_cotizacion_estandar.php` (section 4)

**Interfaces:**
- Consumes (public statics of `FerreteriaFormato`): `leerEntero(mixed): ?int`, `leerNumero(mixed): ?float`, `normalizarFecha(mixed): string|false|null`, `normalizarLinea(mixed $item, int $n, callable $problemaCantidad, callable $unidadValida, bool $precioCeroValido = false): array|string`, `aplicarCatalogoLineas(array, array): array|string`, `lineasDesdeFilas(array): array`, `totales(array $lineas, array $ajustes): array`, `errorDescuento(array $totales, float $pedido): ?string`, `ahoraRd(): string`; `unidadMedidaModel::decimalesDe(float): int`.
- Produces (all `public static` on `final class EstandarFormato extends CotizacionFormato`; the class declares the four contract methods too, returning `['error', 'No implementado.', 500]` until Task 8, and `permiteCorreo(): bool` true):
  - `const NOMBRE = 'estandar'`, `const MAX_NOTAS = 2000`, `__construct(cotizacionModel $modelo)`, `nombre(): string`.
  - `normalizarNotas(mixed $crudo): array` → `['ok' => true, 'notas' => ?string]` | `['ok' => false, 'error' => string]`.
  - `validarForma(object $body, callable $problemaCantidad, callable $unidadValida): array` → `['ok' => true, 'cot' => ['date' => ?string, 'client_id' => int, 'items' => array, 'ajustes' => ['descuento' => float], 'notas' => ?string]]` | `['ok' => false, 'error' => string]`. The key `notas` is always present in `cot` (the model writes it, `NULL` included).
  - `aplicarCatalogo(array $cot, ?array $cliente, array $productos): array` → `['ok', $cot, $tot]` | `['error', string, 422]`.
  - `itemsPdf(array $items): array` → list of `['description' => string, 'quantity' => float, 'amount' => float, 'indicador_facturacion' => int]` (null or `''` indicator → 1).
  - `cotizacionParaPapel(array $fila): array` → `['code' => string, 'date' => string, 'items' => itemsPdf(...), 'totales' => totales(...), 'notas' => ?string]` from a `getCotizaciones()` row (DECIMALs as text; `ajustes` an object or array; blank or absent `notas` → `null`, otherwise trimmed).
  - `pideCorreo(object $body): bool` (only `sent_email === true`); `resultadoCorreo(?string $aviso): array` → `['enviado' => true, 'aviso' => null]` or `['enviado' => false, 'aviso' => $aviso]`.

- [ ] **Step 1: Write the failing section `T4: reglas de EstandarFormato`**. Helpers: `$problemaCantidad = fn($c, $u, $d) => $c > 0 ? null : 'La cantidad debe ser mayor que 0.'`, `$unidadValida = fn($u) => in_array($u, ['43', '47'], true)`, `$cuerpo = fn(array $extra = []): object => (object) ($extra + ['formato' => 'estandar', 'client_id' => 7, 'items' => [(object) ['description' => 'Pantalla', 'quantity' => 2, 'amount' => 28000.0]]])`, `$val = fn(object $b) => EstandarFormato::validarForma($b, $problemaCantidad, $unidadValida)`, `$norma = fn($v) => EstandarFormato::normalizarNotas($v)`. Checks (one `$chk` each, messages exact):
  1. Notes (Review Focus 1): `$norma(null) === ['ok' => true, 'notas' => null]`; `$norma("  \n\t \n ")['notas'] === null`; `$norma("a\r\nb\rc")['notas'] === "a\nb\nc"`; `$norma("a\tb\x01c")['notas'] === 'a b c'`; `$norma("\n  uno\n\ndos  \n")['notas'] === "uno\n\ndos"`; `$norma(str_repeat('ñ', 2000))['ok'] === true` and `$norma(str_repeat('ñ', 2001)) === ['ok' => false, 'error' => 'Las notas admiten hasta 2000 caracteres.']`; for `5`, `true`, `[]`, `new stdClass` → `['ok' => false, 'error' => 'Las notas tienen que ser texto.']`; `$norma("a\xFFb")` does not throw and returns `ok` true with a string.
  2. Form: minimal body → `ok`, the line carries `unidad_medida '43'`, `indicador_facturacion 1`, `indicador_bien_servicio 1`, `ajustes === ['descuento' => 0.0]`, `notas === null`, and `array_key_exists('notas', $r['cot'])`. `client_id` null → error `Elige un cliente para la cotización.`; `date '2026-02-30'` → `La fecha no es válida.`; empty `items` → `Agrega al menos una línea a la cotización.`; `amount 0` → `Línea 1: el precio debe ser mayor que 0.`; `ajustes {cargos_bancarios: 5}` → an error containing `«cargos_bancarios»`; `ajustes {descuento: -1}` → `«Descuento» no puede ser negativo.`; `{descuento: 1.005}` → `«Descuento» admite hasta 2 decimales.`; `{descuento: 'x'}` → `«Descuento» no es un monto válido. Revísalo.`; `ajustes` null or absent → `descuento 0.0`; `notas` of 2001 characters → the notes error.
  3. Catalog and totals: for the 11 cases of `tools/fixtures/cotizacion_ferreteria.json` whose `ajustes` have `cargos_bancarios`, `manejo_bancario`, `mano_obra` and `abono` all 0 and `retencion_isr` false (`pintura`, `b150000049`, `ceramicas`, `redondeo_8475`, `mixto`, `exento`, `largo_60`, `descuento_captura`, `descuento_mixto`, `descuento_centavos`, `descuento_total`), build `$cot` with normalized lines and `ajustes ['descuento' => (float) ($c['ajustes']['descuento'] ?? 0)]`, call `aplicarCatalogo($cot, $cliente, [])` and compare, exactly, every key of `esperado` among `subtotal`, `descuento`, `subtotal_neto`, `itbis`, `total`, `etiqueta_itbis`. Also: `aplicarCatalogo($cot, null, [])` → `['error', 'Elige un cliente para la cotización.', 422]`; a line with `product_id 55` and no product → the Ferretería message `Línea 1: el producto ya no existe en el catálogo. Búscalo de nuevo o déjala como línea libre.`; a discount above the subtotal → `[1]` contains `no puede ser mayor que el sub-total` and `[2] === 422`.
  4. Paper data: `itemsPdf([['description' => 'Instalación', 'quantity' => '1.000', 'amount' => '60000.0000', 'indicador_facturacion' => null]])` → `[['description' => 'Instalación', 'quantity' => 1.0, 'amount' => 60000.0, 'indicador_facturacion' => 1]]`. `cotizacionParaPapel` on the row `code 'COT-000009'`, `date '2026-11-30 11:12:32'`, `notas "  Pago 50%\n"`, items 24 × `'28000.0000'` and 1 × `'60000.0000'` (both indicator 1), `ajustes (object) ['descuento' => '1000.00']` gives `totales` `subtotal 732000.0`, `descuento 1000.0`, `itbis 131580.0`, `total 862580.0`, `etiqueta_itbis 'ITBIS 18%'` and `notas 'Pago 50%'`; a row with `notas '   '` or no `notas` key gives `null`.
  5. Mail (Review Focus 2): `pideCorreo` is true only for `(object) ['sent_email' => true]`; false for `'true'`, `1`, `'1'`, `'yes'`, `null` and absent. `resultadoCorreo(null)` and `resultadoCorreo('x')` as above.
- [ ] **Step 2: Run to verify it fails** — fatal `Class "EstandarFormato" not found`, exit 1.
- [ ] **Step 3: Implement** the class in `src/Utils/Cotizacion/EstandarFormato.php` with the interfaces above (`require_once` of `FerreteriaFormato.php`, `CotizacionFormato.php`, the model). Validation order and messages are spec §4.2-§4.3, borrowing the Ferretería messages verbatim; the `descuento` messages are the ones in the checks. Notes normalization: CRLF/CR → LF, every other control character (including tab) → one space, trim, blank → `null`, then the 2000-character check by `mb_strlen`; an invalid-UTF-8 string falls back to byte-wise control stripping like `FerreteriaFormato::limpiarDescripcion`. `aplicarCatalogo` mirrors `FerreteriaFormato::aplicarCatalogo` with `['descuento' => …]` only.
- [ ] **Step 4: Run to verify it passes** — `php -l` clean; suite green.

**Checkpoint:** stage `src/Utils/Cotizacion/EstandarFormato.php` and `tools/test_cotizacion_estandar.php`.

---

### Task 5: `cotizacionModel`: notes write, client data for the paper, mail wrapper

**Files:**
- Modify: `src/Models/cotizacionModel.php` (`crearConFormato` after `insertarDetalle` and before `commit`; `actualizarConFormato` likewise; new methods)
- Test: `tools/test_cotizacion_estandar.php` (section 5)

**Interfaces:**
- Consumes: `FerreteriaFormato::codigo(int): string` (inside `crearConFormato`), `TenantMail::carpetaPdf(?array $tenant, string $carpeta): string`, `TenantMail::tenantActual(): ?array`, the private `sendCotizacionPdfEmail(string $clientEmail, string $code, string $pdfFile): ?string`.
- Produces: private `guardarNotas(int $id, array $cot): void` — returns at once unless `array_key_exists('notas', $cot)`, else executes exactly `UPDATE cotizaciones SET notas = :notas WHERE id = :id` with `[':notas' => $cot['notas'], ':id' => $id]`, inside the caller's transaction. `public function getClienteParaPapel(int $id): ?array` → `['client_name', 'company_name', 'razon_social', 'rnc', 'email', 'telefono', 'direccion']` (`telefono` ← `clients.phone_number`), `null` if the client does not exist, same no-`try/catch` rule as `getCliente`, which does not change. `public function enviarCotizacionPorCorreo(int $clientId, string $code, string $pdfBytes): ?string` — writes `Cotizacion_<code>.pdf` under `TenantMail::carpetaPdf(TenantMail::tenantActual(), 'cotizaciones')`, reads `clients.email`, calls `sendCotizacionPdfEmail`, returns `null` or its notice.

- [ ] **Step 1: Write the failing section `T5: cotizacionModel`**. Copy `ConexionFalsaT7` and `SentenciaFalsaT7` from `tools/test_cotizacion_ferreteria.php` (lines 1007-1135) under the names `ConexionFalsa` / `SentenciaFalsa` and add `public ?string $fallarSiNombra = null;` (in `prepare()`, when the SQL contains it, `throw self::error(1054, "Unknown column 'notas' in 'field list'")`). Model helper as T7 there: `newInstanceWithoutConstructor()` plus `ReflectionProperty('cotizacionModel', 'conexion')`. `$cot = ['date' => null, 'client_id' => 7, 'items' => [one normalized line], 'ajustes' => ['descuento' => 0.0], 'notas' => "Pago 50%\nCuenta X"]` and `$tot = FerreteriaFormato::totales(FerreteriaFormato::lineasDesdeFilas($cot['items']), ['descuento' => 0.0])`. Checks:
  1. `crearConFormato($cot, $tot, 'estandar', 5, 'Q & F')` → `success`, `code === 'COT-000001'`, `commits === 1`, `rollbacks === 0`, and `$c->paramsDe('UPDATE cotizaciones SET notas') === [[':notas' => "Pago 50%\nCuenta X", ':id' => 77]]`.
  2. The same call with `$cot` without the `notas` key (what Ferretería passes): `!$c->huboSql('notas')`. Same for `actualizarConFormato(4, …)` without the key.
  3. `actualizarConFormato(4, $cotConNotasNull, …)` (`'notas' => null`) → `paramsDe('UPDATE cotizaciones SET notas') === [[':notas' => null, ':id' => 4]]`.
  4. Review Focus 3: with `$c->fallarSiNombra = 'notas'`, `crearConFormato` returns `['error', …]`, `rollbacks === 1`, `commits === 0`, and the message contains neither `notas` nor `SQL`; same for `actualizarConFormato`.
  5. `getClienteParaPapel(7)` with `$c->cliente = ['client_name' => 'Q&F', 'company_name' => 'Q&F VARIEDADES', 'razon_social' => 'Q & F VARIEDADES SRL', 'rnc' => '133454394', 'email' => 'a@b.c', 'phone_number' => '809-555-0101', 'direccion' => 'Calle 39']` returns exactly the seven keys, `telefono '809-555-0101'`; with `$c->cliente = false` returns `null`; `array_keys(getCliente(7)) === ['client_name', 'company_name', 'razon_social', 'rnc', 'email']` (unchanged).
- [ ] **Step 2: Run to verify it fails** — `UPDATE … SET notas` never executed; `getClienteParaPapel` undefined.
- [ ] **Step 3: Implement** the three members. `guardarNotas` is called only from `crearConFormato` and `actualizarConFormato`; do not touch `saveCotizacion`, `updateCotizacion`, their SQL or `getCliente`. `enviarCotizacionPorCorreo` is not CLI-tested (it needs `mail()` and a tenant): it is exercised by the `.http` script in Task 9.
- [ ] **Step 4: Run to verify it passes** — `php -l` clean; suite green; `php tools/test_cotizacion_ferreteria.php` still `595/595 OK`; `php tools/test_conduces.php` unchanged.

**Checkpoint:** stage `src/Models/cotizacionModel.php` and `tools/test_cotizacion_estandar.php`.

---

### Task 6: The paper, part 1: sheet, header, client block, table, pagination

**Files:**
- Create: `src/Utils/Cotizacion/EstandarCotizacionHoja.php`, `src/Utils/Cotizacion/EstandarCotizacionPdf.php`
- Test: `tools/test_cotizacion_estandar.php` (section 6)

**Interfaces:**
- Consumes: `EcfDocumento::textoPrecio($valor): string`, `FerreteriaFormato::formatearRnc(?string): string`, `limpiarDescripcion(string): string`, `nombreCliente(array): string`, `fechaLarga` is NOT used (the date is `dd/mm/aaaa`); layout reference only: `FerreteriaCotizacionPdf` (two passes for the page count, no automatic page break, sizes as constants, unreadable logo caught).
- Produces: `final class EstandarCotizacionHoja extends FPDF` with `public bool $paginar = false`, `Footer(): void` (`Página X de {nb}`, Helvetica 8, only when `$paginar`), `cabe(float $alto): bool`, `renglones(float $w, string $txt): int` (same algorithm as `FerreteriaCotizacionHoja`), `tamanoQueCabe(string $txt, float $ancho, float $max, float $min): float` (Task 7). `final class EstandarCotizacionPdf` with `public const ANCHO_MONTO = 32.0` (mm; Precio, Importe and the totals values), `__construct(array $cotizacion, array $emisor, array $cliente, ?string $logoPath, ?array $banda)` and `render(): string`. `$cotizacion = ['code' => ?string, 'date' => string, 'items' => itemsPdf shape, 'totales' => FerreteriaFormato::totales output, 'notas' => ?string]`; `$emisor` an `emisor_config` row (`rnc`, `razon_social`, `nombre_comercial`, `direccion`, `telefono`, `correo`, `website`); `$cliente` as `getClienteParaPapel`; `$banda = ['fondo' => [r, g, b], 'texto' => [r, g, b]]` or `null` (a dark neutral with white text). The renderer never mentions `Database`, `TenantResolver`, `BrandingResolver`, `EmisorConfigModel` or `TenantMail`. A private `cierre()` hook is left empty for Task 7.

- [ ] **Step 1: Write the failing section `T6: papel (cabecera, cliente, tabla)`**. Helpers copied from section T5 of `tools/test_cotizacion_ferreteria.php` (lines 596-650): `$contarPaginas`, `$paginasPdf` (page streams, `gzuncompress`), `$iso`; new: `$tiene($pagina, $s)` = `str_contains($pagina, $iso($s))`; `$cadenas($pagina)` = the contents of every `(...) Tj` concatenated; `$pos($pagina, $s): ?array` = `[x, y]` in points of the `Td` that precedes the first `Tj` containing `$s`. Sample data: `$emisorQf` (`Q & F Variedades SRL`, `rnc '133454394'`, `direccion 'Calle 39 Este, Ensanche Luperón, Santo Domingo'`, `telefono`, `correo`, `website` all `''`, `nombre_comercial null`), `$clienteQf` (`razon_social 'Q&F VARIEDADES SRL'`, `rnc '133454394'`, the rest `''`), the three Q & F lines (24 × 28000 'Pantalla Led p3.91 (Huidu)', 1 × 24000 'Procesador A5 (Huidu)', 1 × 60000 'Instalación', indicator 1), `totales` from `FerreteriaFormato::totales`, `code 'COT-000001'`, `date '2026-11-30 11:12:32'`, `notas null`. `$papel(…)` builds the renderer from those with overrides. Checks:
  1. Purity (token scan of both new files, as the Ferretería suite does): none of the forbidden class names appears outside comments.
  2. Q & F page 1 contains: `COTIZACIÓN`, `COT-000001`, `30/11/2026`, `133-45439-4`, `COTIZADO A`, `Q&F VARIEDADES SRL`, `Cant.`, `Descripción`, `Precio`, `ITBIS`, `Importe`, `Pantalla Led p3.91 (Huidu)`, `28,000.00`, `672,000.00`, `18%`, and `$contarPaginas === 1`.
  3. With `code null`: `VISTA PREVIA` and no `COT-`. A forbidden string (`Gratex`, `790371603`, `pagoenlinea`, `849-401-1017`, `60%`) is absent from every page, for the Q & F data and for the data of check 5.
  4. Empty `telefono` / `correo` / `website`: none of `Tel`, `E-mail`, `@` appears; with `telefono '809-555-0101'` and `correo 'ventas@qf.example'` both values appear. `nombre_comercial 'Q&F Led'` is what the header prints instead of the razón social.
  5. Review Focus 5: an `$emisor` and `$cliente` with every optional field `''` render without exception and print neither `RNC` nor `Tel` nor `E-mail`; a logo path to a file with garbage bytes (`sys_get_temp_dir() . '/logo_roto.jpeg'`) renders without exception and the razón social is printed as text; `tools/fixtures/ferreteria_logo.jpeg` renders with the logo (the PDF has an image object: `/Subtype /Image`).
  6. Rates: lines with indicators 1, 2, 3, 4 print `18%`, `16%`, `0%`, `Exento` in their rows.
  7. Pagination: 3 lines → 1 page; 80 lines → 2 or more pages; with N pages (N > 1) page i contains `Página i de N`, and no page says it when N = 1; every page that has rows contains `Cant.` (the band repeats); the page-1 header text (`COTIZADO A`) appears only on page 1; a 1000-character description renders inside one page without exception.
  8. Band colors: with `$banda = ['fondo' => [20, 20, 20], 'texto' => [255, 255, 255]]` the page stream contains `0.078 0.078 0.078 rg`; with `null` it still draws a band.
- [ ] **Step 2: Run to verify it fails** — `Class "EstandarCotizacionPdf" not found`.
- [ ] **Step 3: Implement** both classes for everything above (sizes as constants, margins 15 mm, Letter, Helvetica; the table band and rows as spec §4.4; the description column takes the width the fixed ones leave; a row is never split across pages; two passes for `Página X de Y`). `render()` ends with `cierre()` as an empty hook.
- [ ] **Step 4: Run to verify it passes** — `php -l` on both; suite green.

**Checkpoint:** stage the two new files and `tools/test_cotizacion_estandar.php`.

---

### Task 7: The paper, part 2: totals, notes, closing, amount fitting

**Files:**
- Modify: `src/Utils/Cotizacion/EstandarCotizacionHoja.php` (`tamanoQueCabe`), `src/Utils/Cotizacion/EstandarCotizacionPdf.php` (`cierre()` and the amount cells)
- Test: `tools/test_cotizacion_estandar.php` (section 7)

**Interfaces:**
- Consumes: Task 6 classes and helpers.
- Produces: `EstandarCotizacionHoja::tamanoQueCabe(string $txt, float $ancho, float $max, float $min): float` — the largest size in `[min, max]` (steps of 0.25 pt) at which `GetStringWidth($txt) <= $ancho - 2 mm` with the current font, else `$min`; it leaves the current font size as it found it. Precio, Importe and every totals value are drawn through it with `ANCHO_MONTO`.

- [ ] **Step 1: Write the failing section `T7: papel (totales, notas, cierre)`**:
  1. Fit: on a Helvetica 11 sheet `tamanoQueCabe('99,999,999.99', EstandarCotizacionPdf::ANCHO_MONTO, 11.0, 7.0) === 11.0`; `tamanoQueCabe('1,234,567,890.12', 20.0, 11.0, 7.0)` is below 11 and at least 7, and at that size the width is within `20 - 2`.
  2. Totals text (Q & F case): `Subtotal`, `756,000.00`, `ITBIS 18%`, `136,080.00`, `TOTAL RD$`, `892,080.00` on the same page; no `Descuento`. With `descuento 1000`: `Descuento` and `-1,000.00` appear, `Descuento` sits between `Subtotal` and `ITBIS` by `y` (`$pos`), `TOTAL RD$` is `862,580.00` on 732,000 − 1,000 + 131,580.
  3. Review Focus 4: a line of 1 × 1,234,567,890.12 renders without exception, `1,234,567,890.12` and `1,456,790,110.34` appear, and the font size set before each of those strings in the page stream (`/F\d+ ([\d.]+) Tf`) is between 7 and 11 (the total may be larger than 11 if the design uses a bigger total, but never below 7); a 100% discount (`totales` of the fixture case `descuento_total`) prints `0.00` as TOTAL; lines all `Exento` (indicator 4) print the label `ITBIS`, not `ITBIS 18%`, with `0.00`.
  4. Notes beside the totals: notes `"Pago 50%\nCuenta X"` appear, `Notas y condiciones` is on the same page as the totals and `x(Notas y condiciones) < x(Subtotal)`; the second note line is lower than the first (`y` smaller).
  5. Long notes (Review Focus 1): `str_repeat('K', 2000)` renders; `substr_count(implode('', array_map($cadenas, $paginas)), 'K') === 2000` (no character lost); notes of `"palabra "` repeated to 2000 characters: all words present and `Notas y condiciones` appears below `TOTAL RD$` (`y` smaller on the same page) or on a later page. Notes `"Pago ✓ 50% — gracias 😀"` render without exception, `Pago` and `50%` present.
  6. Invariants swept: for N lines in 1..60 (and then again with 6 notes lines): `TOTAL RD$` occurs on exactly one page, that page also has `Subtotal` and `ITBIS`, and `Aceptada por (firma y sello)` occurs exactly once, on that page or later... never before the totals.
  7. `--pdf` writes `tools/out/estandar_qf.pdf` (Q & F, notes, discount), `estandar_largo.pdf` (80 lines, 2000-character notes) and `estandar_extremos.pdf` (the 1,234,567,890.12 line, exempt line).
- [ ] **Step 2: Run to verify it fails** — `tamanoQueCabe` undefined / totals text absent.
- [ ] **Step 3: Implement** `tamanoQueCabe` and `cierre()`: totals block right-aligned (labels and values each in their cell, TOTAL RD$ emphasized), notes to the left of the totals when they fit in the totals block's height and at full width below otherwise (flowing to the next page, never overlapping), the totals block never split (it moves whole to the next page), then the acceptance line `Aceptada por (firma y sello)` at the foot of the last page. No bank account, stamp or fixed text beyond the labels.
- [ ] **Step 4: Run to verify it passes** — `php -l`; suite green.
- [ ] **Step 5: Look at it** — `php tools/test_cotizacion_estandar.php --pdf`, then open the three PDFs with the Read tool and compare with the sketch in spec §4.4. Expected: header block (name, RNC, address, only the contact lines that exist; title, number, date at the right), `COTIZADO A`, a colored table band, amounts inside their cells, notes left of the totals, `TOTAL RD$` emphasized, the acceptance line at the foot, `Página X de Y` on the long one, and nothing from Gratex. Fix what looks wrong before moving on.

**Checkpoint:** stage the two renderer files and `tools/test_cotizacion_estandar.php` (never `tools/out/`).

---

### Task 8: `EstandarFormato` contract methods and the registry

**Files:**
- Modify: `src/Utils/Cotizacion/EstandarFormato.php` (`crear`, `actualizar`, `preview`, `pdf` replace the Task 4 stubs), `src/Utils/Cotizacion/CotizacionFormatos.php` (registry line and docblocks)
- Test: `tools/test_cotizacion_estandar.php` (section 8)

**Interfaces:**
- Consumes: Tasks 4-7 (`validarForma`, `aplicarCatalogo`, `cotizacionParaPapel`, `itemsPdf`, `pideCorreo`, `resultadoCorreo`, `getClienteParaPapel`, `crearConFormato`, `actualizarConFormato`, `enviarCotizacionPorCorreo`, `EstandarCotizacionPdf`), `unidadMedidaModel::problemaCantidad` / `isValid`, `EmisorConfigModel::get()`, `BrandingResolver::logoPath()`, `BrandingResolver::resolve()['accent']`, `BrandingResolver::contrastText(array)`, `RequestContext::userId()`.
- Produces: the `CotizacionFormato` contract for `'estandar'`. `crear` and `actualizar` return `['success', ['id' => int, 'code' => string, 'numero' => int, 'total' => float] + optional 'correo' => ['enviado' => bool, 'aviso' => ?string]]`; `actualizar` with an empty `$row` returns `['error', 'Esta cotización ya no existe. Puede que la hayan eliminado; vuelve al listado.', 404]`; `preview` prints `VISTA PREVIA` without a row and the row's code with one; `pdf` rebuilds everything from the stored row (`cotizacionParaPapel`) and falls back to the row's join fields when `getClienteParaPapel` finds no client. `$banda` is built here from `BrandingResolver` and handed to the renderer; a renderer exception returns `['error', 'No se pudo generar el PDF de la cotización. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.', 500]`. Mail: after a successful save with `pideCorreo`, build the PDF from the stored row, call `enviarCotizacionPorCorreo`, and add `correo`; a PDF or mail failure never turns the save into an error.

- [ ] **Step 1: Write the failing section `T8: registro y contrato`** (the methods that read the DB are covered by the `.http` script, as for Ferretería): with the model built without constructor, `CotizacionFormatos::existe('estandar')`; `CotizacionFormatos::para('estandar', $modelo)->nombre() === 'estandar'` and `->permiteCorreo() === true`; `CotizacionFormatos::DEFAULT === 'gratex'`; `CotizacionFormatos::deLaFila(null, (object) ['formato' => 'estandar']) === 'estandar'`; `CotizacionFormatos::para('desconocido', $modelo)->nombre() === 'gratex'` (error log redirected); `(new EstandarFormato($modelo))->actualizar([], new stdClass)` is `['error', …, 404]` without touching the DB.
- [ ] **Step 2: Run to verify it fails** — `existe('estandar')` is false.
- [ ] **Step 3: Implement** the four methods and the private helpers (`prepararDatos(object): array` = `validarForma` + `getClienteParaPapel` + `getProductosInfo` + `aplicarCatalogo`, same 500 text as Ferretería when the DB fails; `renderizar(array, array): array`; `enviarPorCorreo(int $id, int $clientId): ?string`). In `CotizacionFormatos` add `'estandar' => EstandarFormato::class` and say in the docblocks that NULL and unknown names still fall to Gratex.
- [ ] **Step 4: Run to verify it passes** — `php -l` on both; suite green; `php tools/test_cotizacion_ferreteria.php` `595/595 OK`; `php tools/test_conduces.php` unchanged.

**Checkpoint:** stage the two PHP files and `tools/test_cotizacion_estandar.php`.

---

### Task 9: Manual API script, API docs, CI baseline, whole-part verification

**Files:**
- Create: `tests/test_cotizaciones_estandar.http`
- Modify: `docs/modules/cotizaciones-formatos.md` (formats table, an «Estándar» section, the default and rollout text), `docs/api/cotizaciones.md` (a «Formato `estandar`» section: body, `correo`, errors), `docs/integrations/alta-tenant-runbook.md` (new tenants quote with `estandar`; drop the Gratex-bank-account gap and its troubleshooting row; the summary table row), `tools/express_baseline.php` (`BASELINE_SUITES`), `tools/express_golden/baseline_suites.json`
- Test: the suite itself

**Interfaces:** Consumes everything above; produces nothing code relies on.

- [ ] **Step 1: Write `tests/test_cotizaciones_estandar.http`** in the style of `tests/test_cotizaciones_ferreteria.http`, with these named requests (E for `estandar`, R for regressions): E0 branding says `estandar`; E1 create with notes and discount (`COT-000001`); E2 create with `sent_email: true` (`data.correo`); E3 `sent_email: "true"` sends nothing and has no `correo`; E4 preview with and without `id`; E5 `GET /{id}/pdf`; E6 PUT replacing notes, and a PUT without `notas` clears them; E7 409 with a Gratex body (no `formato`) and with a Ferretería body; E8 one 422 each: `ajustes {cargos_bancarios}`, notes of 2001 characters, discount above the subtotal, no lines, price 0; E9 PUT on a deleted quote → 404; R1-R2 Gratex create and PDF (totals not overflowing); R3-R4 Ferretería create and PDF. Header comment: needs migration 042 in that tenant DB and `cotizacion_formato = 'estandar'`.
- [ ] **Step 2: Write the three docs** in Spanish, with the facts of the spec (§4.2 body and answers, §4.5 `correo`, §4.1 rollout, §4.10 order). Edit CRLF files with the Edit tool.
- [ ] **Step 3: Register the suite** — add `['archivo' => 'test_cotizacion_estandar.php', 'pinned' => false],` after the Ferretería line in `BASELINE_SUITES`, and the entry `"test_cotizacion_estandar.php": {"total": N, "fallos": 0, "saltadas": 0, "pinned": false, "estado": "OK"}` (N = the suite's count) after `test_cotizacion_ferreteria.php` in the JSON.
- [ ] **Step 4: Verify the whole part** — `php -l` on every PHP file the branch touched (`git diff --name-only origin/master -- '*.php'`); `php tools/test_cotizacion_estandar.php` all green; `php tools/test_cotizacion_ferreteria.php` `595/595 OK`; `php tools/test_conduces.php` unchanged; `php tools/check_tenant_schema_orden.php` 0; `php tools/test_express_entitlements.php` OK; `php tools/express_baseline.php --comparar` with no `DIFERENCIA` for these suites (a stale `test_write_ahead_puro` line, if any, is not ours). Grep the new PHP and docs for the forbidden Gratex strings: only the spec, the tests and the Gratex generator may contain them.
- [ ] **Step 5: Hand-off note for Part B** — write the contract `fiscalo` depends on (spec §4.2, `data.correo`) at the top of `tests/test_cotizaciones_estandar.http` if not already there.

**Checkpoint:** stage the files listed above and `tools/test_cotizacion_estandar.php`; do not stage `docs/README.md` or any of the user's other uncommitted work.

---

## Part B: `fiscalo` (worktree `feat/cotizacion-estandar` from `origin/main`)

### Task 10: API types and calls

**Files:**
- Modify: `src/api/types.ts` (after `CotizacionFerreteriaInput`; `CotizacionRow`; the comment of `BrandingData.cotizacion_formato`), `src/api/cotizaciones.ts`

**Interfaces:**
- Produces: `export interface CotizacionEstandarInput { formato: 'estandar'; client_id: number; date?: string; items: CotizacionFerreteriaItemInput[]; ajustes: { descuento?: number }; notas: string | null; sent_email: boolean }`, `export interface CorreoCotizacion { enviado: boolean; aviso: string | null }`, `notas?: string | null` on `CotizacionRow`. In `cotizaciones.ts`: `createCotizacion`, `updateCotizacion` and `previewCotizacion` accept `CotizacionEstandarInput` (preview: `& { id?: number }`), and `createCotizacion` returns `{ id; code; message?; numero?; total?; correo?: CorreoCotizacion }`.

- [ ] **Step 1: Make the edits** (types follow the existing doc-comment style; the `cotizacion_formato` comment now lists `'gratex' | 'ferreteria' | 'estandar'`).
- [ ] **Step 2: Verify** — `npm run typecheck` exits 0; `npm run lint` has no errors.

**Checkpoint:** stage `src/api/types.ts` and `src/api/cotizaciones.ts`.

---

### Task 11: `estandar/schema.ts` and its Node suite

**Files:**
- Create: `src/features/cotizaciones/formatos/estandar/schema.ts`, `scripts/test-schema-cotizacion-estandar.ts`

**Interfaces:**
- Consumes: from `../ferreteria/schema.ts` (types and values, relative `.ts` imports only; `@/…` only as `import type`): `LineaFerreteriaForm`, `ReglasUnidad`, `ErroresLineaFerreteria`, `MAX_DESCRIPCION`, `lineaEnBlanco`; `fmt`, `decimalesDe` from `lib/format.ts`; `r2`, `redondear` from `invoices/montosLinea.ts`; `totalesFerreteria` from `../ferreteria/totales.ts`.
- Produces: `MAX_NOTAS = 2000`; `interface FormEstandar { cliente: Cliente | null; clienteEscrito: { buscador: string; libre: string }; fecha: string; lineas: LineaFerreteriaForm[]; descuento: number; notas: string }`; `estandarFormSchema(reglas: ReglasUnidad)` (zod, the line rules of `ferreteriaFormSchema` copied: description 1..1000, price > 0 with at most 4 decimals, indicator 1-4, the injected unit rules); `interface ErroresEstandar { cliente?; fecha?; form?; descuento?; notas?: string; lineas: Record<number, ErroresLineaFerreteria> }`; `sinErrores(): ErroresEstandar`; `mapearErrores(error: z.ZodError, lineas: { id: number }[]): ErroresEstandar`; `cuerpoEstandar(datos: { clienteId: number; lineas: LineaFerreteriaForm[]; descuento: number; notas: string; enviarCorreo: boolean; date?: string }): CotizacionEstandarInput`; `correoDe(respuesta: unknown): CorreoCotizacion | null`.

- [ ] **Step 1: Write the failing suite** in the style of `scripts/test-schema-cotizacion-ferreteria.ts` (same `chk`, the same unit catalog stub, the same `cliente` fixture):
  1. Body: `formato === 'estandar'`; no discount → `JSON.stringify(ajustes) === '{}'`; `descuento 5940.004` → `ajustes.descuento === 5940`; `notas "  Pago 50%\n "` → `'Pago 50%'`, `''` or whitespace → `null`; `sent_email` equals `enviarCorreo`; `date` only when given; each line as in `cuerpoFerreteria` (`product_id` null or number, `quantity` at 2 decimals, `amount` at 4, `unidad_medida` as text, `indicador_bien_servicio` 1 or 2).
  2. Schema: no lines → error on `['lineas']` `Agrega al menos una línea: un producto del catálogo o una línea libre.`; notes of 2000 pass and of 2001 fail on `['notas']` with `Las notas admiten hasta 2000 caracteres.` (trimmed length); discount above the subtotal → on `['descuento']` `El descuento (RD$ 1,000.00) no puede ser mayor que el sub-total (RD$ 100.00).` (use the real `fmt` output); discount equal to the subtotal passes; negative or 3 decimals fail on `['descuento']`; no client with search text → the Ferretería «no está elegido» message on `['cliente']`; a bad date → `La fecha no es válida.`; `mapearErrores` puts each issue on its field and line id.
  3. `correoDe({ correo: { enviado: false, aviso: 'x' } })` → `{ enviado: false, aviso: 'x' }`; `correoDe({ correo: { enviado: true, aviso: null } })` → `{ enviado: true, aviso: null }`; `correoDe({})`, `correoDe('texto')`, `correoDe(null)`, `{ correo: 5 }` → `null`.
- [ ] **Step 2: Run to verify it fails** — `node scripts/test-schema-cotizacion-estandar.ts` fails to import `schema.ts`.
- [ ] **Step 3: Implement** `schema.ts` per the interface (messages as in the checks; the cuerpo as spec §4.2).
- [ ] **Step 4: Run to verify it passes** — the script ends with all checks `OK`; `npm run typecheck` and `npm run lint` clean.

**Checkpoint:** stage the two files.

---

### Task 12: `EstandarCotizacionForm.tsx`

**Files:**
- Create: `src/features/cotizaciones/formatos/estandar/EstandarCotizacionForm.tsx`

**Interfaces:**
- Consumes: Task 11 (`schema.ts`), Task 10 (types and calls), and unchanged from `../ferreteria/`: `BloqueCliente`, `CampoDescuento`, `DescripcionLinea`, `AccionesEdicion`, `imprimirGuardado` (`TEXTOS_COTIZACION`), `lineas.ts` (`clienteDeFila`, `formatearRnc`, `lineaDesdeProducto`, `lineaLibre`, `lineasDeFila`), `cambios.ts`, `totales.ts` (`totalesFerreteria`); `../../AccionesCotizacion`, `../../permisosCotizacion`.
- Produces: `export function EstandarCotizacionForm({ nav, cotizacionId }: { nav: Nav; cotizacionId: number | null })`, the `Form` of `FORMATOS.estandar` (Task 13).

- [ ] **Step 1: Build it from `FerreteriaCotizacionForm.tsx`** (copy, then change): drop «Cargos y abonos» (state, `CampoAjuste`, retención, abono, cargos, mano de obra) and the Ferretería-only copy; state `descuento: number` instead of `AjustesFerreteriaForm`; totals `totalesFerreteria(lineas, { cargosBancarios: 0, manejoBancario: 0, manoObra: 0, abono: 0, retencion: false, descuento })`; the Descuento row always shown; title `Cotización`; add the «Notas y condiciones» textarea (counter `n/2000`, the `notas` error shown under it) and the «Enviar por correo al guardar» switch with the legend «Se envía a <correo>» / «El cliente seleccionado no tiene correo registrado» (as `CotizacionFormView`); the footer note says the prices do not include ITBIS and the number is assigned on saving; body from `cuerpoEstandar`; after a save with the switch on, `correoDe(res)` drives `toast.success('Cotización enviada por correo al cliente.')` or `toast.warning(aviso)`; on edit load the row's `notas` and `ajustes.descuento`; the 409 banner and «Recargar», the exit warning, delete, preview, save-and-print and the saved-quote actions stay as they are.
- [ ] **Step 2: Verify** — `npm run typecheck` and `npm run lint` clean; `grep -n -i "cargo\|retenci\|abono\|conduce" src/features/cotizaciones/formatos/estandar/EstandarCotizacionForm.tsx` finds nothing; `grep -c "formato: 'estandar'"` in that file is 0 (the literal lives only in `schema.ts`). The form is not exercised here (UI is the user's to run).

**Checkpoint:** stage the file.

---

### Task 13: Registry, row actions and the nav suite

**Files:**
- Modify: `src/features/cotizaciones/formatos/formatoId.ts` (`FormatoId`, `CONOCIDOS`), `src/features/cotizaciones/formatos/index.ts` (`FORMATOS.estandar`, header comment), `src/features/cotizaciones/AccionesCotizacion.tsx`, `scripts/test-nav-formato.ts`

**Interfaces:**
- Consumes: Task 12's `EstandarCotizacionForm`; `ferreteriaAFacturaPrefill`, `ferreteriaAFacturaSimplePrefill` (already imported in `AccionesCotizacion.tsx`).
- Produces: `FormatoId = 'gratex' | 'ferreteria' | 'estandar'`; `FORMATOS.estandar = { id: 'estandar', Form: EstandarCotizacionForm }`; `AccionesCotizacion` shows, for a row of format `estandar`, the PDF button and the «Facturar ▾» dropdown (e-CF or factura simple), and no Conduce; `ferreteria` and `gratex` rows unchanged.

- [ ] **Step 1: Write the failing assertions** in `scripts/test-nav-formato.ts` (add `'estandar'` to the `FORMATOS` list at its line 51 so the existing «no format → same as before» loops cover it; import `esFormato` and `formatoDeFila` from `../src/features/cotizaciones/formatos/formatoId.ts`): `esFormato('estandar')`; `formatoDeFila({ formato: 'estandar' }) === 'estandar'` and `formatoDeFila({ formato: 'otra' }) === 'gratex'`; `!puedeVerItem(admin, conduces, 'estandar')` and `!puedeVerItem(vendedor, conduces, 'estandar')`; `!puedeVerVista(admin, 'conduces', 'estandar')` and the same for `'conduce-editar'`; `debeSalirDeVista(admin, 'conduces', 'estandar')`.
- [ ] **Step 2: Run to verify it fails** — `node scripts/test-nav-formato.ts` (type-stripped `FormatoId` still compiles, `esFormato('estandar')` is false).
- [ ] **Step 3: Implement** the registrations and the `AccionesCotizacion` branch (`const f = formatoDeFila(c)`; the dropdown for `f === 'ferreteria' || f === 'estandar'`; the Conduce button only inside `f === 'ferreteria'`, still gated by `puedeConduce`).
- [ ] **Step 4: Run to verify it passes** — `node scripts/test-nav-formato.ts` all `OK`; every other `node scripts/test-*.ts` that passed before still passes; `npm run typecheck` and `npm run lint` clean.

**Checkpoint:** stage the four files.

---

### Task 14: `fiscalo` docs, spec status, report

**Files:**
- Modify: `docs/plantillas-factura.md` (the `GET /api/branding` row and the cotización-format paragraphs: `estandar`, its papel and notes, `gratex` no longer the default for new tenants), and in `api-gratex` `docs/specs/cotizacion-formato-estandar.md` (Estado → «Implementado · <fecha> (falta desplegar y probar en pantalla)»)

- [ ] **Step 1: Edit both docs** (Spanish).
- [ ] **Step 2: Final verification in both worktrees** — everything in Task 9 Step 4, and in `fiscalo` `npm run typecheck`, `npm run lint`, and every `node scripts/test-*.ts` and `node scripts/parity-*.ts` (all must end green).
- [ ] **Step 3: Report to the user** (what is done, what is not verified): the exact deploy order of spec §4.10 with the SQL files to run and where — 042 in `smhynzte_003`, `_004`, `_005`, `_006` (gate) and `smhynzte_new_gratexdb`, `smhynzte_002` (parity); the verifiers first (tenant and master, no `FALTA`); upload `api-gratex` then `fiscalo`; master 025 last; then the smoke test list of §4.10 step 5. State plainly that the screen, the email and the DB-reading paths were not exercised here, that nothing is committed unless the user asked, that the two worktrees and branches are `feat/cotizacion-estandar`, and that `tools/out/` holds sample PDFs.

**Checkpoint:** stage `docs/plantillas-factura.md` (fiscalo) and the spec (api-gratex).
