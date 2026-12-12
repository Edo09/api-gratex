# Compras y gastos en una página, E31 «solo el total» y envío diferido — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Registrar compras y gastos en una página (no en un modal), registrar un E31 con solo el total, y poder guardar un comprobante propio (E41/E43/E47) sin enviarlo a la DGII y enviarlo después desde el listado con un botón verde.

**Architecture:** Tres entregas en orden. **A** (front, sin tocar la API): vistas `gasto-nuevo`/`compra-nueva`, `GastoFormView` y el modo «solo el total», con su lógica pura aparte para probarla en node. **B** (API): `POST /api/gastos` acepta `emitir`; `POST /api/gastos/{id}/emitir` envía un gasto «Por emitir» con reclamo atómico (`PENDIENTE_EMISION` → `ERROR` como marca → resultado real); el 606 deja fuera lo pendiente; `GET /api/branding` anuncia la capacidad. **C** (front, sobre B): interruptor, botón verde y confirmación, gobernados por esa bandera.

**Tech Stack:** Front: React + Vite + TypeScript, Zod, TanStack Query; pruebas puras con `node scripts/test-*.ts`. API: PHP 8.3 sin Composer, MySQL; pruebas por CLI (`tools/test_*.php` con `wa_chk`, SQLite en memoria).

**Spec:** `docs/specs/compras-gastos-pagina.md` (repo api-gratex).

## Global Constraints

- Repos: API `C:\Users\omare\Documents\gratex\api-gratex` (rama `master`); front `C:\Users\omare\Documents\facturacion\fiscalo-react` (rama `main`, fuera de la carpeta de la sesión: pedir acceso antes de editar).
- Orden A → B → C. **B se despliega a mano y primero**; el front no ofrece interruptor ni botón sin `gastos_envio_diferido: true` en `GET /api/branding`.
- PHP 8.3 (nada de sintaxis 8.4+), sin Composer, clases cargadas con `require_once`. Cada marcador `:nombre` de PDO aparece **una sola vez** por sentencia. Respetar el fin de línea de cada archivo tal como está en el árbol (`git ls-files --eol`); los nuevos, como sus vecinos.
- Sin migración: `PENDIENTE_EMISION` y `ERROR` ya son valores de `estado_dgii`. No se toca `DGII_ECF_EMISSION_ENABLED` ni el write-ahead de facturas. RBAC: `config/permissions.php` ya mapea el segmento `gastos`; la ruta nueva no necesita entrada.
- **No se prueba en local** (ni API ni Docker): pruebas puras o SQLite en memoria; contra el servidor solo en Demo Fiscalo (`smhynzte_003`, tenant 5).
- Textos fijados: interruptor «Emitir a la DGII» (solo E41/E43/E47; encendido al abrir; no se recuerda); botones «Registrar sin enviar» / «Registrar y enviar»; caja del NCF «Se asigna al enviarlo»; enlaces «Detallar líneas» / «Solo el total»; botón verde «Enviar a la DGII» (variante `success` de `Btn`); estado «Por emitir».
- Línea de «solo el total»: descripción `Factura <NCF>`, cantidad 1, unidad `'43'`, importe `r2(total − ITBIS)`, `itbis_amount` = ITBIS, `indicador_bien_servicio` = 2 (Servicio) por defecto; sin producto, sin inventario. Total > 0; ITBIS ≥ 0 y menor que el total (vacío = 0).
- Envío: `emitir` por defecto `true`, solo cuenta en E41/E43/E47. Reclamo atómico `UPDATE gastos SET estado_dgii='ERROR', respuesta_dgii=<marca> WHERE id=? AND estado_dgii='PENDIENTE_EMISION' AND ncf IS NULL`. FechaEmision = día del envío y `gastos.fecha` se actualiza a ese día. Bitácora: módulo `gastos`, acción `EMIT`. El 606 excluye `PENDIENTE_EMISION` (`ERROR` sigue entrando con su advertencia).
- Respuestas de `POST /api/gastos/{id}/emitir`: 404 no existe · 409 recibido / no está «Por emitir» / otro ambiente / envío apagado en el servidor / otro envío en curso · 422 falla que no llegó a la DGII (`EcfUsuarioException`; sigue «Por emitir») · 502 falla dudosa (queda `ERROR`; «no lo envíes de nuevo: avisa a soporte») · 200 enviado. Textos en español llano, sin nombres de campos, tablas ni variables.
- Git: el árbol del API trae cambios del usuario sin confirmar (5 archivos, `.vscode/` y el spec): **añadir siempre rutas explícitas**, nunca `git add -A`, `git add .` ni `commit -a`. Los commits son locales y solo si la persona lo autoriza al elegir la ejecución; push solo cuando lo pida (directo a master/main, sin ramas ni PR). Cada mensaje termina con la línea `Co-Authored-By` de la sesión.

## Review Focus

1. **Doble clic o dos envíos a la vez del mismo comprobante:** sale un solo e-NCF; el segundo recibe 409 y la DGII no se vuelve a llamar. (B2; el botón, con acción única, en C3.)
2. **`emitir` como texto o basura** (`"false"`, `"0"`, `"no"`, `""`, `[]`): `"false"`/`"0"` = no enviar; lo que no se entiende = 422, nunca «enviar de todos modos». (B1)
3. **Montos de «solo el total» raros:** ITBIS igual o mayor que el total, negativo o vacío; total vacío, 0 o NaN; más de 2 decimales. Mensaje claro, jamás una línea con importe ≤ 0. (A1)
4. **Cruzar la medianoche entre el reclamo y el cierre del envío:** `FechaEmision` y `gastos.fecha` son el mismo día (el del reclamo). (B2)
5. **Atrás/adelante del navegador tras registrar:** no reabre el detalle ni el formulario ya enviado. (A2)

## Mapa de archivos

| Archivo | Acción | Responsabilidad |
|---|---|---|
| **Front** `src/features/expenses/montoTotal.ts` | crear (A1) | reglas puras de «solo el total» |
| `scripts/test-gasto-solo-total.ts` | crear (A1) | pruebas de lo anterior |
| `src/config/navigation.ts` | modificar (A2) | vistas `gasto-nuevo`/`compra-nueva`, payload `gasto-creado` |
| `scripts/test-nav-gastos.ts` | crear (A2) | pruebas de navegación |
| `src/features/expenses/GastoFormView.tsx` | crear (A3; C2 lo amplía) | la página de registro |
| `GastosListado.tsx`, `ExpensesView.tsx`, `src/features/purchases/PurchasesView.tsx`, `src/App.tsx`, `src/components/layout/Navbar.tsx`, `scripts/responsive-sweep/sweep.html` | modificar (A4) | cablear la página, quitar `autoNew` |
| `src/features/expenses/GastoFormModal.tsx` | borrar (A4) | lo reemplaza la página |
| `src/api/schemas/gasto.ts`, `src/api/types.ts`, `src/api/gastos.ts`, `src/api/index.ts` | modificar (C1) | `emitir`, bandera, `emitirGasto` |
| `src/features/expenses/envioDiferido.ts`, `useEnvioDiferido.ts` | crear (C1) | reglas puras y hook de la bandera |
| `scripts/test-gasto-envio-diferido.ts` | crear (C1) | pruebas de lo anterior |
| `src/components/ui/Btn.tsx`, `src/styles/styles.css`, `src/styles/brand.css` | modificar (C3) | variante `success` |
| `src/features/expenses/EnviarGastoBtn.tsx` | crear (C3) | botón verde + confirmación |
| `GastosListado.tsx`, `GastoDetailDrawer.tsx` | modificar (C3) | colocar el botón |
| `docs/gastos-module.md` | modificar (A4, C3) | documentación del front |
| **API** `src/Utils/Gastos/GastoEnvioReglas.php` | crear (B1) | reglas puras del envío diferido |
| `src/Utils/Gastos/GastoEnvioDiferido.php` | crear (B2) | reclamar, enviar y cerrar un gasto pendiente |
| `src/Models/gastoModel.php`, `src/Controllers/gastosController.php`, `src/Models/Reporte606Model.php`, `src/Controllers/brandingController.php` | modificar (B3) | `emitir`, ruta nueva, 606, bandera |
| `tools/test_gastos_envio_reglas.php`, `tools/test_gastos_envio_diferido.php`, `tools/test_gastos_envio_cableado.php` | crear (B1, B2, B3) | las tres suites |
| `tools/express_baseline.php`, `tools/express_golden/baseline_suites.json` | modificar (B1–B3) | registrar las suites en la línea base del CI |
| `docs/modules/gastos.md`, `docs/api/reportes-606-607.md`, `docs/README.md` | modificar (B3) | documentación |

## Antes de empezar (una vez)

- [ ] **API:** `git fetch origin` y `git merge --ff-only origin/master` (el master local está 30 commits atrás; esos commits no tocan los 5 archivos modificados del usuario ni los de este plan). Esperado: `git rev-list --left-right --count master...origin/master` → `0 0`, y los 5 archivos del usuario siguen modificados.
- [ ] **API:** correr `php tools/express_baseline.php --comparar` y anotar qué suites ya difieren antes de cambiar nada (referencia para el final).
- [ ] **Front:** pedir la carpeta `fiscalo-react` a la sesión; `git status` limpio y `git log -1` en `e382263` o posterior.
- [ ] Preguntar a la persona si los commits van por tarea (ver Global Constraints).

---

## Entrega A — la página y el E31 «solo el total» (front)

### Task A1: Reglas puras de «solo el total»

**Files:**
- Create: `src/features/expenses/montoTotal.ts`
- Test: `scripts/test-gasto-solo-total.ts` (esqueleto de `scripts/test-nav-ajuste.ts`: `chk`, resumen `N/M OK`, salida 1 si algo falla)

**Interfaces:**
- Produces, todo en `montoTotal.ts` (imports de valor solo por ruta relativa con `.ts` para que corra en node: `r2` de `../invoices/montosLinea.ts`, `decimalesDe` de `../../lib/format.ts`; `GastoItemInput` como `import type`):

```ts
export type ModoMonto = 'solo-total' | 'lineas'
export interface MontoSoloTotal { total: number; itbis: number; bienServicio: 1 | 2 }
export function modoDeMonto(tipo: string, detallar: boolean): ModoMonto            // 'solo-total' solo si tipo === 'E31' y !detallar
export function validarSoloTotal(m: Pick<MontoSoloTotal, 'total' | 'itbis'>): { total?: string; itbis?: string }  // {} = válido
export function baseSoloTotal(m: Pick<MontoSoloTotal, 'total' | 'itbis'>): number   // r2(total − itbis)
export function lineaDeSoloTotal(ncf: string, m: MontoSoloTotal): GastoItemInput
```

- [ ] **Step 1: Escribir el test** con estas comprobaciones (valores exactos):
  - `modoDeMonto('E31', false)` = `'solo-total'`; `('E31', true)` = `'lineas'`; `('E41' | 'E43' | 'E47' | 'E33' | 'E34', false)` = `'lineas'`.
  - Válidos (`{}`): `{total:127500, itbis:19449.15}`, `{total:100, itbis:0}`, `{total:0.01, itbis:0}`.
  - `{total:0, itbis:0}`, `{total:-5, itbis:0}`, `{total:NaN, itbis:0}` → `total` = `'El total debe ser mayor que 0.'`.
  - `{total:100, itbis:-1}` → `itbis` = `'El ITBIS no puede ser negativo.'`; `{total:100, itbis:100}` y `{total:100, itbis:100.01}` → `itbis` = `'El ITBIS debe ser menor que el total.'`.
  - `{total:100.005, itbis:0}` → `total` = `'El total admite hasta 2 decimales.'`; `{total:100, itbis:0.001}` → `itbis` = `'El ITBIS admite hasta 2 decimales.'`.
  - `baseSoloTotal({total:127500, itbis:19449.15})` = `108050.85`.
  - `lineaDeSoloTotal(' e310000000123 ', {total:127500, itbis:19449.15, bienServicio:2})` es exactamente `{description:'Factura E310000000123', quantity:1, unidad_medida:'43', amount:108050.85, itbis_amount:19449.15, indicador_bien_servicio:2}` (sin `product_id`); con `itbis:0`, `amount` = total.
  - Cierre: para `(100.1, 18.02)`, `(127500, 19449.15)`, `(0.07, 0.01)`, `(999999.99, 152542.37)` se cumple `r2(l.quantity * l.amount + l.itbis_amount) === total`.
- [ ] **Step 2:** `node scripts/test-gasto-solo-total.ts` → falla (módulo inexistente).
- [ ] **Step 3: Implementar `montoTotal.ts`.** Un total o ITBIS con más de 2 decimales se rechaza (redondear en silencio cambiaría lo que la persona escribió); NaN o no finito cuenta como vacío (0).
- [ ] **Step 4:** el mismo comando → todo OK.
- [ ] **Step 5: Commit** (`git add src/features/expenses/montoTotal.ts scripts/test-gasto-solo-total.ts`): `feat(gastos): reglas puras de «solo el total» para el E31`.

### Task A2: Vistas y payload de navegación

**Files:**
- Modify: `src/config/navigation.ts`
- Test: `scripts/test-nav-gastos.ts`

**Interfaces:**
- Produces:

```ts
// ViewId += 'gasto-nuevo' | 'compra-nueva'   (subvistas de 'gastos' y 'compras'; TITLES: 'Registrar gasto' / 'Registrar compra')
export interface GastoCreado { kind: 'gasto-creado'; gasto: GastoRow }   // GastoRow como `import type` de '@/api'; entra en NavPayload
export function isGastoCreado(p: NavPayload): p is GastoCreado
```

- [ ] **Step 1: Escribir el test:**
  - `navTopFor('gasto-nuevo')` = `'gastos'`, `navTopFor('compra-nueva')` = `'compras'`; `navModuleFor` de cada una = `navModuleFor` de su vista madre = `'gastos'`; `TITLES` de ambas no vacío.
  - `isGastoCreado`: true para `{kind:'gasto-creado', gasto:{id:7}}`; false para `null`, `undefined`, `{kind:'nuevo'}`, `{kind:'gasto-creado'}` (sin `gasto`) y `'gasto-creado'`.
  - `payloadAlVolver('compras', creado)` y `('gastos', creado)` = `null`; `('compras', null)` = `null`.
  - Regresión de lo existente: `payloadAlVolver('cobros', {kind:'nuevo'})` = `null`; `payloadAlVolver('conduce-editar', señal)` devuelve la misma señal.
- [ ] **Step 2:** `node scripts/test-nav-gastos.ts` → falla.
- [ ] **Step 3: Implementar** en `navigation.ts`: las dos vistas en `ViewId`, `SUBVISTA_DE` y `TITLES` (el compilador marca cualquier `Record<ViewId, …>` que falte); `GastoCreado` e `isGastoCreado`; `payloadAlVolver` devuelve `null` también para `GastoCreado` en cualquier vista. Buscar con `grep -rn "'ajuste-nuevo'" src scripts`: cada lugar de configuración que nombra esa subvista debe nombrar también las dos nuevas (la lista de `sweep.html` va en A4).
- [ ] **Step 4:** el test → OK; `node scripts/test-nav-ajuste.ts` y `node scripts/test-nav-formato.ts` siguen en OK; `npx tsc --noEmit` sin errores.
- [ ] **Step 5: Commit:** `feat(gastos): vistas gasto-nuevo y compra-nueva y el payload gasto-creado`.

### Task A3: `GastoFormView`, la página de registro

**Files:**
- Create: `src/features/expenses/GastoFormView.tsx`

**Interfaces:**
- Consumes: A1 (`modoDeMonto`, `validarSoloTotal`, `baseSoloTotal`, `lineaDeSoloTotal`, `MontoSoloTotal`); A2 (`Nav`, `GastoCreado`); `useAvisoSalida` y `useAccionUnica` de `@/hooks`.
- Produces: `export function GastoFormView(props: { categoria: GastoCategoria; nav: Nav }): JSX.Element`.

- [ ] **Step 1: Crear la vista a partir de `GastoFormModal.tsx`** (leerlo entero): misma lógica (estado, `gastoFormSchema`, unidades y cantidades, secuencias del próximo NCF, líneas con producto e inventario, todos los textos), distinta cáscara: `<div className="page page-wide">`, `PageHead` (título «Registrar compra» / «Registrar gasto»; acciones Cancelar y Registrar), `Card` «Comprobante» y `Card` «Monto», y la misma fila de acciones al pie, como `AdjustmentFormView.tsx`. Leer `docs/responsive-densidad.md` antes de maquetar.
- [ ] **Step 2: Modo de monto.** Estado `detallar: boolean` (false) y `soloTotal: MontoSoloTotal` (`{total:0, itbis:0, bienServicio:2}`) junto a `lineas`; `modo = modoDeMonto(tipo, detallar)`. En «solo el total»: campos Total, ITBIS (opcional), Servicio/Bien (Servicio marcado), la nota «Sin detalle no se suma inventario» y el enlace «Detallar líneas»; con líneas, un E31 muestra el enlace «Solo el total». Cada modo conserva su estado al alternar; el cuerpo usa solo el del modo activo: en «solo el total», `items: [lineaDeSoloTotal(ncf.trim().toUpperCase(), soloTotal)]`.
- [ ] **Step 3: Validación en «solo el total».** `gastoFormSchema.safeParse` con UNA línea sintética (`{id:0, description:'Factura '+ncf, quantity:1, amount: baseSoloTotal(soloTotal), itbis_amount: soloTotal.itbis, unidad_medida:43}`) para que proveedor, NCF, fecha y tipo de costo se validen igual que hoy; se descartan los errores de `lineas`, y bajo Total e ITBIS se muestran los de `validarSoloTotal`. No se corren las comprobaciones de unidad ni de cantidad.
- [ ] **Step 4: Guardado.** Envolver el envío con `useAccionUnica` (un doble clic en «Registrar» emitiría dos e-CF; el `disabled={saving}` del modal no basta) y mantener `saving` para el botón. Al terminar: los mismos toasts (`avisoNoEnviado` en auto-emisión), invalidar `['gastos']` (y `['products']`, `['inventario']` si una línea con producto movió existencias), `liberar()` y `nav(esCompra ? 'compras' : 'gastos', { kind: 'gasto-creado', gasto: g }, { replace: true })`. Un error del API se muestra en la tarjeta roja de arriba, como en el modal.
- [ ] **Step 5: Aviso de salida.** `useAvisoSalida(hayAlgoEscrito, 'Tienes un gasto sin registrar. Si sales, se pierde lo escrito.', saving)` sin `guardarBorrador` (el formulario no ofrece «Dejar como borrador»). `hayAlgoEscrito` = NCF, proveedor, tipo de costo, líneas con contenido, o total/ITBIS mayores que 0. Cancelar = `nav(esCompra ? 'compras' : 'gastos')`.
- [ ] **Step 6:** `npx tsc --noEmit` y `npx eslint src/features/expenses/GastoFormView.tsx` sin errores (aún no está montada: el cableado es A4).
- [ ] **Step 7: Commit:** `feat(gastos): GastoFormView, el registro de compras y gastos como página con modo «solo el total»`.

### Task A4: Cablear la página, quitar el modal y verificar

**Files:**
- Modify: `src/App.tsx`, `src/features/expenses/GastosListado.tsx`, `src/features/expenses/ExpensesView.tsx`, `src/features/purchases/PurchasesView.tsx`, `src/components/layout/Navbar.tsx`, `scripts/responsive-sweep/sweep.html`, `docs/gastos-module.md`
- Delete: `src/features/expenses/GastoFormModal.tsx`

- [ ] **Step 1: `App.tsx`:** `case 'gasto-nuevo'` → `<GastoFormView categoria="gastos_menores" nav={nav} />`; `case 'compra-nueva'` → `categoria="facturas_proveedores"`; `case 'gastos'` y `'compras'` pasan `nav` y `creado={isGastoCreado(payload) ? payload.gasto : null}` (se quita `autoNew`).
- [ ] **Step 2: `ExpensesView`, `PurchasesView`, `GastosListado`:** props `nav: Nav`, `vistaNueva: 'gasto-nuevo' | 'compra-nueva'` y `creado?: GastoRow | null` (valor inicial de `detail`, así se abre el detalle del registro recién creado). «Registrar gasto/compra» (cabecera y estado vacío) hacen `nav(vistaNueva)`. Fuera `autoNew`, `formOpen`, `onCreated` y el montaje de `GastoFormModal`.
- [ ] **Step 3: `Navbar.tsx`:** en `NUEVOS`, `{view:'gasto-nuevo', icon:'receipt', label:'Gasto menor'}` y `{view:'compra-nueva', icon:'shopping-cart', label:'Compra'}`, sin payload. Cobros conserva su señal `nuevo`.
- [ ] **Step 4:** borrar `GastoFormModal.tsx`; agregar `'gasto-nuevo'` y `'compra-nueva'` a la lista de vistas de `scripts/responsive-sweep/sweep.html`; en `docs/gastos-module.md` describir la página (en vez del modal), el modo «solo el total» y el aviso de salida.
- [ ] **Step 5: Verificar:** `grep -rn "GastoFormModal\|autoNew" src` sin resultados de gastos/compras (Cobros y conduce siguen con `isNuevoSignal`); `npx tsc --noEmit`; `npx eslint` de los archivos tocados; `node scripts/test-gasto-solo-total.ts`; `node scripts/test-nav-gastos.ts`; `node scripts/test-nav-ajuste.ts`; `node scripts/test-formularios-movil.ts`; `npm run build`. Todo en 0 / OK.
- [ ] **Step 6: Verificación visual** en el navegador integrado con el dev server del front (su `/api` apunta a producción: **no registrar nada** desde ahí): Compras → «Registrar compra» → elegir E31 abre «Solo el total»; «Detallar líneas» y «Solo el total» alternan y conservan lo escrito; Nueva ▸ Compra y Nueva ▸ Gasto menor abren la página; ancho 1280 y 375, tema claro y oscuro. Guardar capturas.
- [ ] **Step 7: Commit:** `feat(gastos): registrar compras y gastos en una página; se va el modal y el autoNew`.

---

## Entrega B — la API

### Task B1: Reglas puras del envío diferido

**Files:**
- Create: `src/Utils/Gastos/GastoEnvioReglas.php`
- Test: `tools/test_gastos_envio_reglas.php` (esqueleto de `tools/test_dgii_token_cache.php`: `require_once __DIR__ . '/write_ahead_test_lib.php'`, `wa_chk(...)`, `wa_fin()`)
- Modify: `tools/express_baseline.php` (agregar `['archivo' => 'test_gastos_envio_reglas.php', 'pinned' => false]` a `BASELINE_SUITES`), `tools/express_golden/baseline_suites.json`

**Interfaces:**
- Produces:

```php
final class GastoEnvioReglas
{
    public const TIPOS_EMITIBLES = ['E41', 'E43', 'E47'];
    public const PENDIENTE = 'PENDIENTE_EMISION';
    public const EN_ENVIO = 'ERROR';   // marca del envío en curso o interrumpido

    /** emitir del cuerpo del alta: true/false, o null si no se entiende (el controlador responde 422). Ausente o null = true. */
    public static function leerEmitir(array $body): ?bool;
    /** ¿El alta se guarda sin enviar? Solo cuenta en E41/E43/E47 (el tipo se normaliza: trim + mayúsculas). */
    public static function guardarSinEnviar(string $tipoGasto, bool $emitir): bool;
    /** @return array{ok:true}|array{ok:false,http:int,mensaje:string} — orden: 404, recibido, estado/NCF, ambiente, envío apagado */
    public static function evaluarEnvio(?array $gasto, ?string $ambienteActivo, bool $envioHabilitado): array;
    /** JSON para respuesta_dgii mientras dura el reclamo: {"envio_en_curso": <$ahora>, "nota": …}. */
    public static function marcaEnvio(string $ahora): string;
    /** @return array{http:int,restaurar:bool,mensaje:string} — EcfUsuarioException → 422, restaurar, su texto llano; cualquier otra → 502, sin restaurar, texto genérico con «soporte». */
    public static function clasificarFallo(Throwable $e): array;
}
```

- [ ] **Step 1: Escribir la suite** (`require_once` de `EcfUsuarioException.php` y de la clase):
  - `leerEmitir`: ausente, `null`, `true`, `1`, `'true'`, `'1'`, `' TRUE '` → `true`; `false`, `0`, `'false'`, `'FALSE'`, `'0'` → `false`; `''`, `'no'`, `'si'`, `2`, `1.0`, `[]` → `null`.
  - `guardarSinEnviar`: `('E41'|'E43'|'E47'|' e41 ', false)` → true; `('E31'|'E33'|'E34'|'B01', false)` → false; `('E41', true)` → false.
  - `evaluarEnvio` (gasto de prueba E41, `estado_dgii` `PENDIENTE_EMISION`, `ncf` null, `ambiente` `ecf`; activo `ecf`; envío habilitado) → `ok`. Y: `null` → 404; E31/E33/E34 → 409 y el mensaje contiene `proveedor`; `ACEPTADO`, `REGISTRADO` o `PENDIENTE_EMISION` con `ncf` puesto → 409; `ERROR` → 409 y el mensaje contiene `soporte`; ambiente del gasto `certecf` con activo `ecf` → 409; ambiente del gasto `null` o activo `null` → `ok`; envío no habilitado → 409; recibido con envío apagado → gana el mensaje del proveedor (precedencia).
  - `marcaEnvio('2026-12-12 10:00:00')` es JSON válido y `envio_en_curso` es ese texto.
  - `clasificarFallo`: `new EcfUsuarioException('x', 'Se acabaron los números.')` → `{http:422, restaurar:true, mensaje:'Se acabaron los números.'}`; `new RuntimeException('cURL error 28: timeout https://dgii…')` → `{http:502, restaurar:false}` con mensaje que contiene `soporte` y no contiene `cURL`.
- [ ] **Step 2:** `php tools/test_gastos_envio_reglas.php` → falla (clase inexistente).
- [ ] **Step 3: Implementar `GastoEnvioReglas.php`** (textos en español llano; los 409 y el 502 los fija la tabla de Global Constraints).
- [ ] **Step 4:** la suite → `N de N pruebas OK`.
- [ ] **Step 5: Registrar la suite:** agregarla a `BASELINE_SUITES` y a `baseline_suites.json` a mano (`total` = el N impreso, `fallos` 0, `saltadas` 0, `pinned` false, `estado` "OK"; `--capturar` exige árbol limpio y el del usuario no lo está); `php tools/express_baseline.php --comparar --suites=test_gastos_envio_reglas` → salida 0. `php -l` de los archivos nuevos.
- [ ] **Step 6: Commit** (`git add src/Utils/Gastos/GastoEnvioReglas.php tools/test_gastos_envio_reglas.php tools/express_baseline.php tools/express_golden/baseline_suites.json`): `feat(gastos): reglas puras del envío diferido a la DGII`.

### Task B2: El envío de un gasto pendiente (reclamo, emisión y cierre)

**Files:**
- Create: `src/Utils/Gastos/GastoEnvioDiferido.php`
- Test: `tools/test_gastos_envio_diferido.php` (SQLite en memoria; se salta con aviso si falta `pdo_sqlite`, como `test_dgii_token_cache.php`); registrar la suite como en B1.

**Interfaces:**
- Consumes: `GastoEnvioReglas` (B1).
- Produces:

```php
final class GastoEnvioDiferido
{
    /**
     * @param callable(array,string):array $emisor  recibe el gasto (con 'items') y la fecha del envío 'Y-m-d'; devuelve lo de
     *        ECFEmissionService::emitir (e_ncf, track_id, estado, codigo_seguridad, fecha_emision_dgii, signed_xml, dgii_response)
     * @param callable():string $reloj              'Y-m-d H:i:s' en hora RD; se lee UNA vez por envío
     */
    public function __construct(PDO $db, callable $emisor, callable $reloj);

    /** @return array{ok:true,gasto:array}|array{ok:false,http:int,mensaje:string,detalle:?string,intento:bool}  (intento = el emisor llegó a correr) */
    public function enviar(int $id, ?string $ambienteActivo, bool $envioHabilitado): array;
}
```

- [ ] **Step 1: Escribir la suite** sobre SQLite con `gastos` y `gasto_items` (mismas columnas que `db/tenant_schema.sql`, más `UNIQUE (rnc_proveedor, ncf)`), un emisor falso que cuenta llamadas y un reloj falso:
  1. Una comprobación de que cada columna que escribe o lee el servicio existe en el `CREATE TABLE gastos` de `db/tenant_schema.sql`.
  2. **Camino feliz:** E41 pendiente con 2 líneas → `ok`; el emisor corrió 1 vez con la fecha del reloj y con las 2 líneas; la fila queda con `ncf`, `track_id`, `codigo_seguridad`, `xml_firmado`, `estado_dgii` = el del emisor (o `ENVIADO` si no trae), `respuesta_dgii` = JSON de `dgii_response` y `fecha` = día del envío (antes otro); el `gasto` devuelto trae `items`.
  3. **Doble envío:** un segundo `enviar` del mismo id → `http` 409 y el emisor sigue en 1 llamada.
  4. **Concurrencia (Review Focus 1):** un emisor que, mientras corre, llama `enviar` del mismo id → ese envío anidado da 409 y el emisor corrió una sola vez en total; la fila con la marca puesta a mano y `ERROR` → 409 sin llamar al emisor.
  5. **Falla que no llegó a la DGII:** el emisor lanza `EcfUsuarioException('x','Texto llano')` → `{ok:false, http:422, mensaje:'Texto llano', intento:true}`; la fila vuelve a `PENDIENTE_EMISION` con `respuesta_dgii` y `ncf` nulos; un `enviar` posterior con un emisor sano sí envía.
  6. **Falla dudosa:** el emisor lanza `RuntimeException('timeout')` → 502 (mensaje con `soporte`, sin `timeout`); la fila queda en `ERROR` con el texto técnico en `respuesta_dgii`; un `enviar` posterior → 409 y el emisor no vuelve a correr.
  7. **Medianoche (Review Focus 4):** el reloj da `2026-12-12 23:59:59` al reclamar y el emisor lo adelanta a `2026-12-13 00:00:05`; el emisor recibió `2026-12-12` y `gastos.fecha` quedó `2026-12-12`.
  8. **Reintento rechazado:** otra fila `RECHAZADO` con el mismo RNC y e-NCF que devuelve el emisor → el envío cierra bien y esa fila queda con `ncf` nulo y `estado_dgii` `RECHAZADO_ARCHIVADO`.
  9. **Emitido pero no guardado:** el e-NCF devuelto choca con una fila `ACEPTADO` → `http` 502, mensaje con el e-NCF y «soporte»; la fila queda en `ERROR` con la marca; el `error_log` (desviado a un archivo temporal con `ini_set`) contiene `emitido pero NO guardado: ncf=`.
  10. **No elegibles** (E31, otro ambiente, envío apagado, id inexistente → 404): el emisor no corre y la fila no cambia.
- [ ] **Step 2:** `php -d extension=pdo_sqlite tools/test_gastos_envio_diferido.php` → falla (clase inexistente).
- [ ] **Step 3: Implementar `GastoEnvioDiferido::enviar`.** Orden: leer el gasto y sus líneas (`SELECT *`) → `GastoEnvioReglas::evaluarEnvio` → leer el reloj **una vez** (`$hoy` = sus 10 primeros caracteres) → reclamo atómico (el `UPDATE` de Global Constraints con la marca de `marcaEnvio`; 0 filas = 409 «ya se está enviando o ya se envió») **sin transacción abierta**, para que lo vean los demás procesos → emisor → cierre. Cierre exitoso en una transacción: archivar, como hace `gastoModel::persistGasto`, la otra fila `RECHAZADO`/`NO_ENCONTRADO` con el mismo RNC y NCF (`ncf = NULL`, `estado_dgii` + `_ARCHIVADO` armado en PHP, no con `CONCAT`) y luego `UPDATE … SET ncf, track_id, estado_dgii, codigo_seguridad, fecha_emision_dgii, xml_firmado, respuesta_dgii, fecha = :hoy WHERE id = :id AND estado_dgii = 'ERROR' AND respuesta_dgii = :marca`; sin filas o con `PDOException` → registrar en `error_log` `[ECF GASTO] emitido pero NO guardado: ncf=… track_id=… detalle=…` y responder 502. Fallo del emisor: `GastoEnvioReglas::clasificarFallo`; si `restaurar`, devolver la fila a `PENDIENTE_EMISION` con `respuesta_dgii` nulo **solo si** sigue con la marca; si no, dejar `ERROR` y guardar `json_encode(['error' => $e->getMessage()])` en `respuesta_dgii`.
- [ ] **Step 4:** la suite → todo OK.
- [ ] **Step 5: Registrar la suite** (como en B1, `--comparar --suites=test_gastos_envio_diferido` → 0) y `php -l`.
- [ ] **Step 6: Commit** (`git add` de la clase, la suite, `tools/express_baseline.php` y el JSON): `feat(gastos): el envío diferido reclama, envía y cierra un gasto pendiente`.

### Task B3: Cableado — `emitir`, la ruta nueva, el 606 y la bandera

**Files:**
- Modify: `src/Models/gastoModel.php`, `src/Controllers/gastosController.php`, `src/Models/Reporte606Model.php`, `src/Controllers/brandingController.php`, `docs/modules/gastos.md`, `docs/api/reportes-606-607.md`, `docs/README.md`, `tools/express_baseline.php`, `tools/express_golden/baseline_suites.json`
- Test: `tools/test_gastos_envio_cableado.php`

**Interfaces:**
- Consumes: B1, B2.
- Produces en `gastoModel`: `public function envioHabilitado(): bool` (envuelve `emissionEnabled()`), `public function emitirGastoGuardado(array $gasto, string $hoy): array` (adaptador: llama a `emitirGastoDgii` con el tipo, RNC, nombre y líneas del gasto y `['fecha' => $hoy]`). En el controlador: `handleGastoEmitir(int $gastoId, gastoModel $gastoModel, ?int $userId): void`.

- [ ] **Step 1: Escribir la suite:**
  - **606 sobre SQLite** (instancia de `Reporte606Model` sin constructor, `conexion` inyectada por reflexión, `fetchGastos` invocado por reflexión): filas `PENDIENTE_EMISION` fuera; `ERROR`, `REGISTRADO`, `ACEPTADO` y `estado_dgii` nulo dentro; fuera del periodo, fuera; el filtro de ambiente sigue igual.
  - **Cableado** (aserciones sobre el texto de los archivos, como `test_dgii_token_cache.php`): `brandingController.php` devuelve `'gastos_envio_diferido' => true`; en `gastosController.php` la rama de `/emitir` va **antes** de la creación y se responde 422 cuando `leerEmitir` da `null`; en `createGasto` la rama de `guardarSinEnviar` queda **antes** del chequeo de `emissionEnabled()` y no pone `aviso`.
- [ ] **Step 2:** la suite → falla.
- [ ] **Step 3: `gastoModel.php`:** `require_once` de `Utils/Gastos/GastoEnvioReglas.php` arriba; en `createGasto`, `$emitir = GastoEnvioReglas::leerEmitir($data) ?? false` (ante un valor ilegible, **no** enviar: es el lado recuperable) y, tras el `return` de los recibidos y antes del guard, si `guardarSinEnviar($tipoGasto, $emitir)`: `estado_dgii` = `PENDIENTE_EMISION`, `ncf` nulo, `persistGasto` y devolver **sin** `aviso`. Más `envioHabilitado()` y `emitirGastoGuardado()`.
- [ ] **Step 4: `gastosController.php`:** comentario de rutas con `POST /api/gastos/{id}/emitir`; `$isEmitirRequest = preg_match('#/gastos/(\d+)/emitir#', $path, $emitirM)`; en `case 'POST'`, primero la ruta de emitir (`handleGastoEmitir`) y, en el alta, `leerEmitir($body)` con 422 `El valor de «emitir» no es válido: usa true o false.` y `$body['emitir']` normalizado. `handleGastoEmitir` arma `GastoEnvioDiferido` con `Database::getInstance()->getConnection()`, el emisor `fn($g, $hoy) => $gastoModel->emitirGastoGuardado($g, $hoy)` y el reloj `fn() => date('Y-m-d H:i:s')` (hora RD por `ZonaHoraria.php`), llama `enviar($gastoId, $gastoModel->getActiveAmbiente(), $gastoModel->envioHabilitado())`, responde con `gastoRespond` y el `http` del resultado (200 con el gasto), y registra en `AuditLogger` módulo `gastos`, acción `EMIT` cuando `ok` o `intento` (con `success=false` y `error_message` = `detalle` si falló). El alta con `emitir:false` se registra en la bitácora como `CREATE` («Gasto registrado sin enviar a la DGII»), no como `EMIT`.
- [ ] **Step 5: `Reporte606Model::fetchGastos`:** agregar `AND (estado_dgii IS NULL OR estado_dgii <> 'PENDIENTE_EMISION')` y un comentario con el porqué. **`brandingController.php`:** `'gastos_envio_diferido' => true,` con un comentario como el de `cotizacion_descuento` (capacidad del código, no del tenant).
- [ ] **Step 6: Docs.** `docs/modules/gastos.md`: sección «Envío diferido a la DGII» (parámetro `emitir`, la ruta con su tabla de respuestas, el reclamo con `ERROR`, la fecha del envío, que el inventario no se toca al enviar, la bitácora, la bandera, el límite conocido de «emitido pero no guardado»). `docs/api/reportes-606-607.md`: `PENDIENTE_EMISION` no entra al 606 y `ERROR` sí, con advertencia; nota de que las filas «Por emitir» que ya existían de antes (envío apagado en el servidor) dejan de aparecer. `docs/README.md`: fila de `specs/compras-gastos-pagina.md` en «specs».
- [ ] **Step 7: Verificar:** `php tools/test_gastos_envio_cableado.php`, las otras dos suites, `php -l` de cada `.php` tocado, registrar esta suite en la línea base y `php tools/express_baseline.php --comparar` completo: solo pueden diferir las suites que ya diferían al empezar. Revisar con `git diff` que ninguno de los 5 archivos del usuario cambió.
- [ ] **Step 8: Commit** (rutas explícitas): `feat(gastos): POST /api/gastos acepta emitir y POST /api/gastos/{id}/emitir envía un gasto pendiente; el 606 deja fuera lo pendiente`.
- [ ] **Step 9: Entregar a la persona** la lista de archivos de `src/` para subir a mano (B va primero); no se despliega desde aquí. Tras subirlos, `GET /api/branding` debe traer `gastos_envio_diferido: true`.

---

## Entrega C — el interruptor y el botón verde (front, sobre B)

### Task C1: Cliente, tipos, bandera y reglas puras

**Files:**
- Modify: `src/api/schemas/gasto.ts`, `src/api/types.ts`, `src/api/gastos.ts`, `src/api/index.ts`
- Create: `src/features/expenses/envioDiferido.ts`, `src/features/expenses/useEnvioDiferido.ts`
- Test: `scripts/test-gasto-envio-diferido.ts`

**Interfaces:**
- Produces:

```ts
// schemas/gasto.ts: createGastoSchema += emitir: z.boolean().optional()  (sin esto Zod lo descarta antes de enviar)
// types.ts: BrandingData += gastos_envio_diferido?: boolean
// gastos.ts (re-exportada en api/index.ts): emitirGasto(id: number): Promise<GastoRow>   // postJson(`/api/gastos/${id}/emitir`, {})
// envioDiferido.ts (solo imports relativos con .ts; tipos con import type):
export function admiteEnvioDiferido(tipo: string | null | undefined): boolean          // E41, E43, E47
export function envioDiferidoActivo(b: { gastos_envio_diferido?: boolean } | null | undefined): boolean   // === true
export function puedeEnviarDesdeListado(g: Pick<GastoRow, 'tipo_gasto' | 'estado_dgii' | 'ncf' | 'track_id'>): boolean
export function etiquetaRegistrar(o: { admite: boolean; emitirADgii: boolean }): string
export function cuerpoEmitir(o: { admite: boolean; emitirADgii: boolean }): { emitir?: false }
export function avisoGuardadoSinEnviar(esCompra: boolean): string
// useEnvioDiferido.ts: useEnvioDiferido(): boolean   (misma consulta ['branding'] que usePosActivo; false mientras no responde)
```

- [ ] **Step 1: Escribir el test:**
  - `admiteEnvioDiferido`: `E41`, `E43`, `E47` → true; `E31`, `E33`, `E34`, `B01`, `null`, `''` → false.
  - `envioDiferidoActivo`: `{gastos_envio_diferido:true}` → true; `{}`, `{gastos_envio_diferido:false}`, `null`, `undefined` → false.
  - `puedeEnviarDesdeListado`: E41/E43/E47 con `estado_dgii:'PENDIENTE_EMISION'`, sin `ncf` ni `track_id` → true; con estado `ERROR`, `ACEPTADO`, `REGISTRADO` o `ENVIADO` → false; con `ncf` o `track_id` → false; `E31` pendiente → false.
  - `etiquetaRegistrar`: `{admite:false}` → `'Registrar'`; `{admite:true, emitirADgii:true}` → `'Registrar y enviar'`; `{admite:true, emitirADgii:false}` → `'Registrar sin enviar'`.
  - `cuerpoEmitir`: solo `{admite:true, emitirADgii:false}` da `{emitir:false}`; todo lo demás `{}` (el cuerpo con el interruptor encendido o sin bandera queda idéntico al de hoy).
  - `avisoGuardadoSinEnviar(true)` contiene `Compra` y `pendiente de envío`; `(false)` contiene `Gasto`.
- [ ] **Step 2:** `node scripts/test-gasto-envio-diferido.ts` → falla.
- [ ] **Step 3: Implementar** `envioDiferido.ts`, el hook (calcado de `usePosActivo.ts`) y los cambios de `schemas/gasto.ts`, `types.ts`, `gastos.ts`, `index.ts`.
- [ ] **Step 4:** el test → OK; `npx tsc --noEmit` y `npx eslint` de los archivos tocados sin errores.
- [ ] **Step 5: Commit:** `feat(gastos): cliente del envío diferido, bandera y reglas puras`.

### Task C2: El interruptor «Emitir a la DGII»

**Files:**
- Modify: `src/features/expenses/GastoFormView.tsx`

**Interfaces:**
- Consumes: C1 (`useEnvioDiferido`, `admiteEnvioDiferido`, `etiquetaRegistrar`, `cuerpoEmitir`, `avisoGuardadoSinEnviar`), `Switch` de `@/components/ui`.

- [ ] **Step 1:** estado `emitirADgii` (true al abrir; no se persiste). `admite = useEnvioDiferido() && admiteEnvioDiferido(tipo)`. Con `admite`, un `<Switch on={emitirADgii} onChange={setEmitirADgii} label="Emitir a la DGII" />` en la tarjeta «Comprobante»; sin `admite` (bandera ausente o tipo recibido) no se dibuja y todo funciona como en A3.
- [ ] **Step 2: Apagado.** La caja «NCF a asignar» dice «Se asigna al enviarlo»; el aviso de «no hay números autorizados» sigue visible pero **no bloquea** (los números se necesitan al enviar; el texto lo dice); el botón principal usa `etiquetaRegistrar`; al armar el payload se mezcla `...cuerpoEmitir({admite, emitirADgii})`.
- [ ] **Step 3: Tras guardar sin enviar:** `toast.success(avisoGuardadoSinEnviar(esCompra))` y no se muestra además el aviso `avisoNoEnviado` (diría lo mismo).
- [ ] **Step 4:** `npx tsc --noEmit`, `npx eslint src/features/expenses/GastoFormView.tsx`, `node scripts/test-formularios-movil.ts` sin errores.
- [ ] **Step 5: Commit:** `feat(gastos): interruptor «Emitir a la DGII» en el registro de compras y gastos`.

### Task C3: El botón verde «Enviar a la DGII»

**Files:**
- Modify: `src/components/ui/Btn.tsx`, `src/styles/styles.css`, `src/styles/brand.css`, `src/features/expenses/GastosListado.tsx`, `src/features/expenses/GastoDetailDrawer.tsx`, `docs/gastos-module.md`
- Create: `src/features/expenses/EnviarGastoBtn.tsx`

**Interfaces:**
- Consumes: C1 (`emitirGasto`, `puedeEnviarDesdeListado`, `useEnvioDiferido`), `Modal`, `useAccionUnica`.
- Produces: `Btn` acepta `variant="success"`; `export function EnviarGastoBtn(props: { gasto: GastoRow; size?: 'sm' | '' }): JSX.Element | null` (null sin bandera o si `puedeEnviarDesdeListado` es false).

- [ ] **Step 1: Variante `success`.** Agregarla al tipo de `variant` en `Btn.tsx` y definir `.btn-success` junto a `.btn-danger` en `styles.css` y en `brand.css` (fondo `var(--success)`, texto blanco, hover como el de `.btn-danger`; revisar el tema oscuro y el de marca).
- [ ] **Step 2: `EnviarGastoBtn`.** Botón `Btn variant="success" icon="send"` «Enviar a la DGII» que, en la fila del listado, detiene la propagación (si no, abre el detalle) y abre un `Modal` de confirmación («Se asignará un e-NCF y se enviará <tipo> de <proveedor> por <total>. No se puede deshacer.» con Cancelar / Enviar). «Enviar» corre `emitirGasto(gasto.id)` envuelto en `useAccionUnica`, con el modal bloqueado (`bloqueado`) mientras envía. Éxito: `toast.success` con el e-NCF e invalidar `['gastos']` (lista, stats y detalle). Error: `toast.error` con el texto del API (409, 422 o 502) e invalidar igual, porque el estado pudo cambiar.
- [ ] **Step 3: Colocarlo.** En `GastosListado`, dentro de la celda «Estado» de cada fila «Por emitir» (esa columna no lleva clase `pl-*`: no se pliega en pantallas angostas); en `GastoDetailDrawer`, en el pie junto a los botones de siempre.
- [ ] **Step 4:** `docs/gastos-module.md`: el interruptor, el botón verde, la confirmación y la bandera.
- [ ] **Step 5: Verificar:** `npx tsc --noEmit`; `npx eslint` de los archivos tocados; los cuatro `node scripts/test-*.ts` de A y C; `npm run build`. Revisión visual (sin enviar nada): el botón en tema claro, oscuro y marca, y la fila en 1280 y 375.
- [ ] **Step 6: Commit:** `feat(gastos): botón verde «Enviar a la DGII» con confirmación en el listado y el detalle`.

---

## Task V: Verificación en Demo Fiscalo y cierre

Con la persona presente (hay que iniciar sesión en Demo Fiscalo, tenant 5, en el navegador integrado) y **después** de que B esté subido.

- [ ] **V1:** `GET /api/branding` de esa sesión trae `gastos_envio_diferido: true`; el formulario de una compra E41 muestra el interruptor y un E31 no.
- [ ] **V2 (E31 solo total):** registrar un E31 con total, ITBIS y Servicio. El detalle muestra una línea `Factura <NCF>` y los totales escritos; el inventario no se movió; en el 606 del mes sale con servicio (campo 8) e ITBIS (campo 11) correctos.
- [ ] **V3 (sin enviar):** registrar un E41 con el interruptor apagado. La petición lleva `emitir:false` (pestaña de red), queda «Por emitir» sin NCF, y el cuadro «NCF a asignar» no avanzó. El 606 del mes **no** lo incluye.
- [ ] **V4 (envío):** el botón verde pide confirmación; al confirmar, el gasto toma e-NCF, `track_id` y estado de la DGII, `fecha` = hoy, y el detalle ofrece «Consultar estado» y «XML». Dos clics rápidos en «Enviar» consumen **un solo** e-NCF.
- [ ] **V5 (cierre):** el botón ya no aparece en esa fila; un E31, un gasto en `ERROR` o uno ya enviado nunca lo muestran; al volver atrás desde el listado tras registrar, no se reabre el formulario ni el detalle.
- [ ] **V6:** cambiar la línea «Estado» del spec a «implementado» con la fecha; cualquier hallazgo de V1–V5 se anota en el spec. El spec y este plan siguen sin versionar: se confirman con rutas explícitas (`docs/specs/compras-gastos-pagina.md`, `docs/superpowers/plans/2026-12-12-compras-gastos-pagina.md`). Push solo cuando la persona lo pida.
