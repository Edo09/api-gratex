# Cuentas por cobrar y por pagar — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que cada factura y compra a crédito tenga saldo, vencimiento, abonos y estado, con totales, antigüedad, estado de cuenta por cliente y proveedor, y saldos iniciales.

**Architecture:** Una cuenta por documento en tres tablas nuevas de cada empresa. La API las pone al día al abrir la pantalla, no al emitir: crea las que faltan, actualiza las que cambiaron, anula las que dejaron de valer y aplica las notas de crédito. La web agrega «Por cobrar» y «Por pagar» con los patrones de Cobros, y la condición de pago en Compras.

**Tech Stack:** PHP 8.3 sin Composer, MySQL (pruebas en SQLite en memoria); React 18, TypeScript, TanStack Query, Zod 4, Zustand, sonner.

**Spec:** `docs/specs/cuentas-por-cobrar-pagar.md` (aprobado el 2026-12-22)

## Global Constraints

- PHP 8.3 (sin sintaxis de 8.4), MySQL, sin Composer.
- Las migraciones van primero: 046 en todas las bases de tenant (y la 029 en el master) antes de subir la API. La API se sube a mano; el front sale solo al empujar a `main`, así que se empuja cuando la API ya está arriba.
- Construir sobre `origin/master` y `origin/main` actuales (`git fetch` antes de empezar).
- No se prueba en local contra el servidor: reglas y modelo en `tools/` y verificación en Demo Fiscalo.
- Las empresas de integración no tienen base: no aplica.
- El código de emisión de facturas no se toca.
- Dinero en centavos enteros. «Hoy» es la fecha de la República Dominicana (`src/ZonaHoraria.php`). Los estados se derivan, no se guardan.
- Commits locales en la rama `cuentas`; nada se empuja sin que el usuario lo pida.
- `.php` en LF; `.md` y `tools/express_baseline.php` en CRLF.

## Review Focus

1. Una E41 o E47 rechazada por la DGII se registra otra vez: la compra debe dos veces y no se puede borrar. Se espera: la rechazada avisa, se puede pasar a contado y así sale de Por pagar. (Tareas 4 y 9)
2. Se borra un cliente con facturas a crédito: la cuenta sigue con el nombre guardado en la factura y la sincronización no falla. (Tarea 3)
3. Una base sin las tablas nuevas edita o borra una factura simple: funciona como hoy. (Tarea 8)
4. Una nota de crédito mayor que lo que queda libre, y después se anula un abono manual: la nota se vuelve a aplicar al hueco y nunca pasa del saldo. (Tarea 5)
5. Un e-CF recibido sin `TipoPago` o con XML ilegible, o el mismo proveedor escrito con guiones: lo ilegible no genera cuenta y lo duplicado sale una vez. (Tarea 4)

## Decisiones tomadas al planificar (revísalas)

1. Hoy una compra registrada no se puede editar ni borrar. Se agrega solo cambiar su **condición y vencimiento** desde el detalle (en E41 y E47, mientras la DGII no la haya aceptado). No hay borrado que bloquear en compras.
2. Con esa misma acción se saca de Por pagar una compra que la DGII rechazó y se volvió a registrar.
3. La lista abre en «Abiertas» e incluye las anuladas que tienen abonos, para que el aviso se vea.
4. Las notas de crédito automáticas no impiden corregir la fecha de arranque (se vuelven a aplicar solas).
5. La sincronización retira primero y crea después (el diseño lo lista al revés), para liberar la clave de la compra.

---

## API (`api-gratex`)

### Task 1: Esquema, permisos y verificadores

**Files:**
- Create: `db/migrations/046_cuentas.sql`, `db/master_migrations/029_cuentas_permisos.sql`
- Modify: `db/tenant_schema.sql` (sección nueva y cabecera `012..046`), `tools/verificar_migraciones_tenant.sql` (fila `046` y cabecera), `tools/verificar_migraciones_master.sql` (fila `029`), `db/migrations/README.md:20`, `tools/test_express_entitlements.php:321-324`
- Test: `tools/check_tenant_schema_orden.php`

**Interfaces:**
- Produces: las tablas `cuentas_config`, `cuentas`, `cuenta_abonos`; `gastos.tipo_pago`, `gastos.fecha_limite_pago`; `ecf_recibidos.tipo_pago`, `.fecha_limite_pago`, `.ncf_modificado`, `.monto_neto`.

- [ ] **Step 1: Rama de trabajo**

`git fetch origin`, worktree `../api-gratex-cuentas` desde `origin/master` (rama `cuentas`); copiar allí el diseño y este plan y confirmar `docs(cuentas): diseño y plan`.

- [ ] **Step 2: Escribir la comprobación que falla**

En `tools/check_tenant_schema_orden.php`, sección «Migración 046»: en `$columnas` las tres tablas con los tipos del DDL de abajo y las seis columnas nuevas; y para `046_cuentas.sql` los mismos chequeos de forma que ya tiene la 045 (guardia primero, cada `PREPARE` con su `EXECUTE` y `DEALLOCATE`, un solo `SELECT` final con `todo_ok`).

Run: `php tools/check_tenant_schema_orden.php` → FAIL en «existe db/migrations/046_cuentas.sql».

- [ ] **Step 3: DDL en el snapshot y en la 046**

```sql
CREATE TABLE IF NOT EXISTS cuentas_config (
  id TINYINT UNSIGNED NOT NULL,
  fecha_arranque DATE NOT NULL,
  user_id INT(11) NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cuentas (
  id INT(11) NOT NULL AUTO_INCREMENT,
  tipo ENUM('cobrar','pagar') NOT NULL,
  origen ENUM('factura','gasto','recibido','saldo') NOT NULL,
  factura_id INT(11) NULL,
  gasto_id INT(11) NULL,
  recibido_id INT(11) NULL,
  clave_compra VARCHAR(40) NULL,
  client_id INT(11) NULL,
  tercero_nombre VARCHAR(255) NOT NULL,
  tercero_rnc VARCHAR(20) NULL,
  documento VARCHAR(40) NOT NULL,
  tipo_documento VARCHAR(10) NOT NULL,
  fecha DATE NOT NULL,
  fecha_vencimiento DATE NOT NULL,
  monto DECIMAL(18,2) NOT NULL,
  abonado DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  aviso VARCHAR(255) NULL,
  anulada_at DATETIME NULL,
  anulada_motivo VARCHAR(255) NULL,
  idempotency_key CHAR(36) NULL,
  user_id INT(11) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_cuentas_factura (factura_id),
  UNIQUE KEY uk_cuentas_gasto (gasto_id),
  UNIQUE KEY uk_cuentas_recibido (recibido_id),
  UNIQUE KEY uk_cuentas_clave (clave_compra),
  UNIQUE KEY uk_cuentas_idem (idempotency_key),
  KEY idx_cuentas_lista (tipo, anulada_at, fecha_vencimiento),
  KEY idx_cuentas_client (client_id),
  CONSTRAINT cuentas_factura_fk FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE SET NULL,
  CONSTRAINT cuentas_gasto_fk FOREIGN KEY (gasto_id) REFERENCES gastos (id) ON DELETE SET NULL,
  CONSTRAINT cuentas_recibido_fk FOREIGN KEY (recibido_id) REFERENCES ecf_recibidos (id) ON DELETE SET NULL,
  CONSTRAINT cuentas_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cuenta_abonos (
  id INT(11) NOT NULL AUTO_INCREMENT,
  cuenta_id INT(11) NOT NULL,
  monto DECIMAL(18,2) NOT NULL,
  fecha DATE NOT NULL,
  metodo ENUM('efectivo','transferencia','cheque','tarjeta','retencion','nota_credito') NOT NULL,
  observaciones VARCHAR(255) NULL,
  automatico TINYINT(1) NOT NULL DEFAULT 0,
  nota_ref VARCHAR(40) NULL,
  nota_ncf VARCHAR(19) NULL,
  idempotency_key CHAR(36) NULL,
  anulado_at DATETIME NULL,
  motivo_anulacion VARCHAR(255) NULL,
  anulado_por INT(11) NULL,
  user_id INT(11) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_abono_idem (idempotency_key),
  UNIQUE KEY uk_abono_nota (nota_ref),
  KEY idx_abono_cuenta (cuenta_id, anulado_at),
  CONSTRAINT abono_cuenta_fk FOREIGN KEY (cuenta_id) REFERENCES cuentas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- gastos:        tipo_pago TINYINT NOT NULL DEFAULT 1, fecha_limite_pago DATE NULL
-- ecf_recibidos: tipo_pago TINYINT NULL (NULL = XML sin leer, 0 = sin TipoPago), fecha_limite_pago DATE NULL,
--                ncf_modificado VARCHAR(19) NULL, monto_neto DECIMAL(18,2) NULL
```

`cuentas_config` tiene una sola fila (`id = 1`). `clave_compra` es `'RNC|NCF'` y queda NULL en una cuenta anulada. `nota_ref` es `'factura:{id}'` o `'recibido:{id}'`. En el snapshot no van comentarios al final de línea: el traductor a SQLite no los quita.

La 046 sigue la forma de la 045: guardia sobre `facturas`; las referencias copian el `COLUMN_TYPE` de `facturas.id`, `gastos.id`, `ecf_recibidos.id` y `clients.id`; no crea nada si alguna de esas tablas no es InnoDB; cada `ADD COLUMN` se salta si la columna ya está; un solo `SELECT` final (`base`, `tablas` = 3, `columnas` = 6, `todo_ok`).

- [ ] **Step 4: Master 029, README y verificadores**

029 con la forma de `020_cobros_permiso.sql` (guardia, `INSERT ... NOT EXISTS`, `SELECT` final): da `cuentas-cobrar` y `cuentas-pagar` al rol `user` de las empresas `tipo = 'app'`. En `db/migrations/README.md:20` sumar `046` y `027, 028 y 029`, y actualizar el mismo texto en `test_express_entitlements.php`. Filas nuevas en los dos verificadores.

- [ ] **Step 5: Verificar**

Run: `php tools/check_tenant_schema_orden.php` y `php -d extension=pdo_sqlite tools/test_express_entitlements.php` → ambos terminan «N de N pruebas OK» (salida 0).

- [ ] **Step 6: Commit** — `feat(db): tablas de cuentas por cobrar y por pagar (046) y permisos (029)`

---

### Task 2: Reglas puras y andamio de pruebas

**Files:**
- Create: `src/Utils/Cuentas/CuentaReglas.php`, `tools/cuentas_test_lib.php`, `tools/test_cuentas.php`
- Modify: `tools/express_baseline.php` (en `BASELINE_SUITES`: `['archivo' => 'test_cuentas.php', 'pinned' => false]`)

**Interfaces:**
- Consumes: `CobroReglas::centavos`, `fechaValida`, `sumarDias`, `diasEntre`, `clave`, `texto255`, `idDe`, `paginacion`, `ruta`.
- Produces:

```php
final class CuentaReglas {
    public const METODOS = ['efectivo','transferencia','cheque','tarjeta','retencion','nota_credito'];
    public static function leerXmlEcf(string $xml): ?array; // total_c, itbis_retenido_c, isr_retenido_c, neto_c, tipo_pago (0 si falta), fecha_limite (Y-m-d|null), ncf_modificado; null sin MontoTotal
    public static function montoSimple(int $totalC, array $ajustes): int;          // $ajustes = getAjustesSimple()
    public static function vence(string $fecha, ?string $limite, ?int $dias = null): string; // $limite, o $fecha + ($dias o 30)
    public static function ventaValida(string $estado, bool $esPos): bool;
    public static function estadoRecibido(string $estado, ?string $aprobacion): string;  // 'vale' | 'invalido' | 'rechazado_por_la_empresa'
    public static function claveCompra(?string $rnc, ?string $ncf): ?string;
    public static function estado(bool $anulada, int $montoC, int $abonadoC, string $vencimiento, string $hoy): string;
    public static function tramo(string $vencimiento, string $hoy): string;          // vigente|d1_30|d31_60|d61_90|d90_mas
    public static function validarAbono(object $b, string $hoy): array;             // ['success', [monto_c, fecha, metodo, observaciones, clave]] | ['error', msg, 422]
    public static function validarSaldo(string $tipo, object $b, string $hoy): array; // tercero_id, monto_c, fecha, fecha_vencimiento, documento, clave
    public static function validarArranque(object $b, string $hoy): array;
    public static function validarFiltros(array $q): array;                          // query, estado (def. 'abiertas'), page, pageSize
    public static function problemaCambio(array $antes, array $despues, int $abonadoC, bool $esCompra = false): ?string; // tipo_pago, monto_c, retencion_c, abono_doc_c
    public static function ruta(string $metodo, string $path, string $segmento): array;  // ver Task 7
}
```

`tools/cuentas_test_lib.php` (lo usan las tareas 3 a 10):

```php
function cuentas_ddl(string $snapshot, array $tablas): array; // cobros_ddl_sqlite sin «ON UPDATE CURRENT_TIMESTAMP» y con índices "{tabla}_{indice}"
function cuentas_base(): PDO;   // SQLite en memoria, FK encendidas: clients, proveedores, facturas, factura_ajustes, gastos, ecf_recibidos y las 3 nuevas
function cuentas_xml(float $total, array $extra = []): string;          // itbis_retenido, isr_retenido, tipo_pago, fecha_limite (d-m-Y), ncf_modificado
function cuentas_factura(PDO $db, array $cambios = []): int;            // por defecto: E31 aceptada, a crédito, ambiente 'ecf', 2026-12-05
function cuentas_gasto(PDO $db, array $cambios = []): int;              // por defecto: compra E31 a crédito
function cuentas_recibido(PDO $db, array $cambios = []): int;           // por defecto: E31 ACEPTADO a crédito
function cuentas_filas(PDO $db, string $tabla = 'cuentas', string $where = '1'): array;
```

- [ ] **Step 1: Pruebas que fallan** (parte 1 de `tools/test_cuentas.php`)

```php
$x = CuentaReglas::leerXmlEcf(cuentas_xml(11800, ['itbis_retenido' => 540, 'isr_retenido' => 200, 'tipo_pago' => 2, 'fecha_limite' => '15-01-2027']));
wa_chk('neto = MontoTotal - retenciones', $x['neto_c'] === 1106000 && $x['fecha_limite'] === '2027-01-15' && $x['tipo_pago'] === 2);
wa_chk('XML ilegible: null', CuentaReglas::leerXmlEcf('<no') === null);
wa_chk('simple: total - retención - abono', CuentaReglas::montoSimple(1180000, ['retencion_isr' => '500.00', 'abono' => '1000.00']) === 1030000);
wa_chk('vence: +30, +dias y límite', [CuentaReglas::vence('2026-12-01', null), CuentaReglas::vence('2026-12-01', null, 15), CuentaReglas::vence('2026-12-01', '2027-02-01', 15)] === ['2026-12-31', '2026-12-16', '2027-02-01']);
foreach (['RECHAZADO','RFCE_RECHAZADO','NO_ENCONTRADO','RFCE_NO_ENCONTRADO','ERROR','RFCE_ERROR','ACEPTADO_ARCHIVADO','PENDIENTE_ENVIO','ENVIO_INCIERTO'] as $e) wa_chk("venta $e no vale", !CuentaReglas::ventaValida($e, false));
wa_chk('en vuelo del POS vale', CuentaReglas::ventaValida('PENDIENTE_ENVIO', true) && CuentaReglas::ventaValida('ENVIADO', false));
wa_chk('recibido', [CuentaReglas::estadoRecibido('ACEPTADO', null), CuentaReglas::estadoRecibido('ERROR_XSD', null), CuentaReglas::estadoRecibido('RECHAZADO', 'RECHAZADO')] === ['vale', 'invalido', 'rechazado_por_la_empresa']);
wa_chk('clave de compra sin guiones y en mayúsculas', CuentaReglas::claveCompra('1-01-02345-6', ' e310000000001 ') === '101023456|E310000000001');
wa_chk('sin RNC o sin NCF no hay clave', CuentaReglas::claveCompra('', 'E31') === null && CuentaReglas::claveCompra('101', null) === null);
$e = fn($a, $m, $ab, $v) => CuentaReglas::estado($a, $m, $ab, $v, '2026-12-22');
wa_chk('estados', [$e(false,100,0,'2026-12-22'), $e(false,100,0,'2026-12-21'), $e(false,100,50,'2026-12-21'), $e(false,100,50,'2027-01-01'), $e(false,100,100,'2026-01-01'), $e(true,100,0,'2027-01-01')] === ['Pendiente','Vencida','Vencida','Parcial','Saldada','Anulada']);
wa_chk('tramos', array_map(fn($v) => CuentaReglas::tramo($v, '2026-12-22'), ['2026-12-22','2026-11-22','2026-11-21','2026-10-22','2026-09-22']) === ['vigente','d1_30','d31_60','d61_90','d90_mas']);
$ok = ['monto' => 100, 'fecha' => '2026-12-22', 'metodo' => 'retencion'];
wa_chk('abono válido; sin fecha usa hoy', CuentaReglas::validarAbono((object) $ok, '2026-12-22')[0] === 'success' && CuentaReglas::validarAbono((object) ['monto' => 100, 'metodo' => 'efectivo'], '2026-12-22')[1]['fecha'] === '2026-12-22');
foreach ([['monto' => ''], ['monto' => '10.999'], ['fecha' => '2026-12-23'], ['metodo' => 'bitcoin'], ['idempotency_key' => 'x']] as $mal) wa_chk('abono mal: ' . json_encode($mal), CuentaReglas::validarAbono((object) array_merge($ok, $mal), '2026-12-22')[0] === 'error');
wa_chk('saldo por cobrar pide cliente y por pagar proveedor', CuentaReglas::validarSaldo('cobrar', (object) ['monto' => 1, 'fecha_vencimiento' => '2026-12-05'], '2026-12-22')[1] === 'Elige un cliente.' && CuentaReglas::validarSaldo('pagar', (object) ['monto' => 1, 'fecha_vencimiento' => '2026-12-05'], '2026-12-22')[1] === 'Elige un proveedor.');
wa_chk('arranque futuro no', CuentaReglas::validarArranque((object) ['fecha_arranque' => '2026-12-23'], '2026-12-22')[0] === 'error');
$antes = ['tipo_pago' => 2, 'monto_c' => 100000, 'retencion_c' => 0, 'abono_doc_c' => 0];
$p = fn(array $c, int $ab) => CuentaReglas::problemaCambio($antes, array_merge($antes, $c), $ab);
wa_chk('con abonos: ni contado, ni bajar de lo abonado, ni tocar retención', str_contains((string) $p(['tipo_pago' => 1], 1), 'contado') && str_contains((string) $p(['monto_c' => 30000], 40000), 'abonado') && str_contains((string) $p(['retencion_c' => 100], 1), 'retención'));
wa_chk('monto igual a lo abonado sí; sin abonos todo sí', $p(['monto_c' => 40000], 40000) === null && $p(['tipo_pago' => 1], 0) === null);
```

- [ ] **Step 2:** Run: `php -d extension=pdo_sqlite tools/test_cuentas.php` → FAIL («Class "CuentaReglas" not found»).
- [ ] **Step 3:** Implementar `CuentaReglas` y el andamio. Mensajes en el tono de `CobroReglas`; los de cambio con abonos dicen «factura… Por cobrar» o «compra… Por pagar» según `$esCompra`.
- [ ] **Step 4:** Run de nuevo → «N de N pruebas OK».
- [ ] **Step 5: Commit** — `feat(cuentas): reglas puras de cuentas por cobrar y por pagar`

---

### Task 3: Sincronización por cobrar

**Files:**
- Create: `src/Utils/Cuentas/CuentaSincronizador.php`
- Test: `tools/test_cuentas.php` (parte 2)

**Interfaces:**
- Consumes: `CuentaReglas`, el andamio.
- Produces:

```php
final class CuentaSincronizador {
    public function __construct(PDO $db, string $ambiente, ?callable $reloj = null); // reloj: fn(): 'Y-m-d H:i:s'
    public function sincronizar(): void;                 // sin fila en cuentas_config no hace nada; se puede repetir
    public function revisarCuenta(int $cuentaId): void;  // vuelve a derivar esa cuenta desde su documento
}
```

Reglas que las firmas no dicen:
- Entran las `facturas` con `tipo_pago = 2` y `date >= fecha_arranque`: e-CF de tipo 31, 32, 33, 44, 45 o 46 del ambiente activo y con `ventaValida`, y las simples (`tipo_ecf IS NULL`).
- Monto: e-CF = `neto_c` del XML (sin XML, `total`); simple = `montoSimple`. Si es 0 o menos, no hay cuenta. El XML solo se lee al crear o revivir: un e-CF no cambia.
- Vence: e-CF `vence(date, fecha_limite del XML, dias_credito)`; simple `vence(date, null, dias_credito)`.
- Tercero: `LEFT JOIN clients`; `client_id` solo si el cliente existe; nombre de la ficha, o `facturas.client_name`. `documento` = `e_ncf`; en simples, `NCF` o `no_factura`.
- Cuenta cuyo documento ya no vale: estado inválido → anulada con motivo. Documento borrado o pasado a contado → si nunca tuvo abonos manuales se borra (con sus automáticos); si los tuvo, aunque estén anulados, se anula. Si vuelve a valer, revive. Anular una cuenta anula sus abonos automáticos.
- Cada cuenta en su propia transacción; una clave duplicada al insertar (otra sesión) se ignora.

- [ ] **Step 1: Pruebas que fallan.** Casos y aserciones:

| Caso | Se espera |
|---|---|
| sin fila en `cuentas_config` | 0 cuentas |
| arranque 2026-12-01; E31 (11800, ISR 500, límite 15-01-2027) y simple (5000, retención 250, abono 1000) a crédito; contado, rechazada, `certecf`, 2026-11-30 y E34 aparte | 2 cuentas: 11300.00 vence 2027-01-15; 3750.00 vence fecha+30. Repetir: siguen 2 |
| la E31 pasa a `RECHAZADO` y luego vuelve a `ACEPTADO` | anulada con motivo; revive |
| reenvío: fila vieja `RECHAZADO_ARCHIVADO` y fila nueva aceptada | una sola cuenta abierta |
| simple borrada sin abonos / con un abono anulado | la cuenta se borra / queda anulada |
| simple pasa a contado sin abonos; cambian total y `dias_credito` | se borra; se actualizan monto y vencimiento |
| `DELETE` del cliente (Review Focus 2) | sin error; `client_id` NULL y el nombre de la factura |
| POS `PENDIENTE_ENVIO` / sin POS | cuenta / no |
| otra sesión inserta la misma cuenta justo antes (subclase de PDO que la inserta al preparar el primer `INSERT`, como `AgPdoCarrera`) | sin error y una sola |

- [ ] **Step 2:** Run: `php -d extension=pdo_sqlite tools/test_cuentas.php` → FAIL (clase no existe).
- [ ] **Step 3:** Implementar. Orden: primero retirar, después crear y actualizar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** — `feat(cuentas): sincronizar las cuentas por cobrar`

---

### Task 4: Sincronización por pagar (compras y e-CF recibidos)

**Files:** Modify `src/Utils/Cuentas/CuentaSincronizador.php`; Test `tools/test_cuentas.php` (parte 3).

**Interfaces:** Consumes y produce la misma clase de la Task 3.

Reglas:
- Compras: `categoria = 'facturas_proveedores'`, `tipo_gasto <> 'E34'`, `tipo_pago = 2`, ambiente activo, `fecha >= arranque`, estado sin `_ARCHIVADO`; cuentan aunque estén «Por emitir», `ERROR` o `RECHAZADO`. Monto `total`; vence `fecha_limite_pago` o fecha+30; `documento` = NCF o «Por emitir».
- Recibidos: monto `monto_neto`; vence `vence(fecha_emision, fecha_limite_pago)`. En las dos fuentes, 0 o menos no genera cuenta.
- E41/E47 con estado `RECHAZADO` o `NO_ENCONTRADO`: `aviso` = «La DGII no aceptó este comprobante. Si registraste la compra otra vez, pasa esta a contado para no contarla dos veces.»
- Recibidos (tipo ≠ 34, ambiente activo, `fecha_emision >= arranque`): primero se llenan una sola vez `tipo_pago`, `fecha_limite_pago`, `ncf_modificado` y `monto_neto` de las filas con `tipo_pago` NULL (XML ilegible o sin `TipoPago` → 0).
- Dos puertas, por `claveCompra`: el recibido que `vale` manda sobre la compra; `rechazado_por_la_empresa` → ninguno genera cuenta; `invalido` → cuenta la compra. Si la compra ya tenía cuenta, **la misma** pasa a `origen = 'recibido'` y conserva sus abonos.
- Recibido de contado: sin cuenta; si la que había tiene abonos, se conserva con `aviso` «El e-CF recibido dice que fue de contado y esta cuenta ya tiene abonos.» Monto menor que lo abonado: `aviso` «El e-CF recibido dice que se deben RD$X y ya hay RD$Y abonados.»

- [ ] **Step 1: Pruebas que fallan.**

| Caso | Se espera |
|---|---|
| compra E31 a crédito (RNC `1-01-02345-6`, 2360, 2026-12-05) | cuenta `pagar` 2360.00, vence 2027-01-04, clave `101023456\|E310000000009` |
| E43, E31 contado, E34, `_ARCHIVADO`, `certecf` | ninguna |
| E41 «Por emitir» a crédito | cuenta, documento «Por emitir», sin clave |
| llega el recibido de la misma compra (2360 − 360 ITBIS retenido, límite 10-01-2027), con abono previo en la compra | una cuenta, `recibido`, 2000.00, vence 2027-01-10, conserva el abono |
| mismo caso con 2200.00 abonados | `aviso` contiene «2,000.00» y «2,200.00» |
| recibido de contado, sin abonos / con abonos | sin cuenta / con `aviso` «contado» |
| recibido `ERROR_XSD` | cuenta la compra |
| recibido rechazado por la empresa | ninguna; si había abonos, anulada |
| recibido con XML ilegible (Review Focus 5) | sin cuenta y `tipo_pago` = 0; cambiar el XML después no cambia lo guardado |
| E41 `RECHAZADO` a crédito (Review Focus 1) | cuenta con `aviso` «pasa esta a contado»; con `tipo_pago = 1` la cuenta se borra |

- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** — `feat(cuentas): sincronizar las cuentas por pagar (compras y e-CF recibidos)`

---

### Task 5: Notas de crédito

**Files:** Modify `src/Utils/Cuentas/CuentaSincronizador.php`; Test `tools/test_cuentas.php` (parte 4).

**Interfaces:**
- Produces: `public function notasDeCuenta(int $cuentaId): array; // [['ncf','fecha','monto_c','aplicado_c','excedente_c'], …]`

Reglas:
- Ventas: E34 del ambiente activo, `ventaValida`, con `ncf_modificado` igual al e-NCF de la cuenta. Monto = `neto_c` de su XML (sin XML, `total`).
- Por pagar: recibidos tipo 34 que `valen`, con `ncf_modificado` igual al documento **y** el mismo RNC. Monto = `monto_neto`.
- Disponible = monto − abonos manuales vigentes; por fecha e id, cada nota aplica `min(nota, disponible restante)`.
- Abono automático: `metodo = 'nota_credito'`, `automatico = 1`, `nota_ref`, `nota_ncf`, fecha de la nota. Nunca se edita: si el monto cambia o la nota deja de valer, se anula (motivo, `nota_ref` NULL) y se crea otro si toca.
- La cuenta se bloquea (`FOR UPDATE` en MySQL) y `abonado` se recalcula desde los abonos vigentes.

- [ ] **Step 1: Pruebas que fallan.**

| Caso | Se espera |
|---|---|
| E31 de 10000 y E34 aceptada de 3000 | abono automático 3000.00; repetir no duplica |
| la E34 pasa a `RECHAZADO` | abono anulado con `nota_ref` NULL; abonado 0 |
| E34 de 12000 sobre 10000 | aplica 10000.00 y `excedente_c` = 200000 |
| abono manual 8000 y E34 de 3000; luego se anula el manual y se llama `revisarCuenta` (Review Focus 4) | primero 2000.00; después 3000.00 |
| recibido 34 con el mismo NCF y RNC / con otro RNC | se aplica / no |
| cuenta anulada | no recibe notas y sus automáticos quedan anulados |

- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** — `feat(cuentas): aplicar las notas de crédito a las cuentas`

---

### Task 6: Modelo: arranque, listas, abonos y saldos iniciales

**Files:** Create `src/Models/cuentaModel.php`; Test `tools/test_cuentas.php` (parte 5).

**Interfaces:**
- Consumes: `CuentaReglas`, `CuentaSincronizador`.
- Produces (resultados `['success', data]` o `['error', mensaje, http, codigo, data]`):

```php
class cuentaModel {
    public function __construct(?PDO $conexion = null, ?callable $reloj = null, ?string $ambiente = null); // como cobroModel
    public function sincronizar(): ?string;   // null = bien; si falla, el aviso para la pantalla (no lanza, va al log)
    public function arranque(): ?string;
    public function arranqueEditable(bool $esAdmin): bool;
    public function guardarArranque(string $fecha, bool $esAdmin, ?int $userId): array;
    public function listar(string $tipo, array $filtros): array;
    public function resumen(string $tipo): array;
    public function estadoCuenta(string $tipo, array $tercero): array; // client_id | rnc | nombre
    public function detalle(string $tipo, int $id): array;
    public function registrarAbono(string $tipo, int $cuentaId, array $datos, ?int $userId): array;
    public function anularAbono(string $tipo, int $abonoId, string $motivo, ?int $userId): array;
    public function crearSaldo(string $tipo, array $datos, ?int $userId): array;
    public function anularSaldo(string $tipo, int $cuentaId, string $motivo, ?int $userId): array;
}
```

Contrato con la web (montos como números):

```
Cuenta  {id, tipo, origen, documento, tipo_documento, fecha, fecha_vencimiento, tercero:{client_id, nombre, rnc},
         monto, abonado, saldo, estado, con_abonos, aviso}
Abono   {id, monto, fecha, metodo, observaciones, automatico, nota_ncf, anulado, motivo_anulacion, created_at}
listar          {filas: Cuenta[], pagination:{page, pageSize, total, totalPages}}
resumen         {total, vencido, tramos:{vigente, d1_30, d31_60, d61_90, d90_mas}}
estadoCuenta    {tercero, resumen, filas}
detalle         {cuenta, abonos: Abono[], desglose:{total, retencion_itbis, retencion_isr, abono_documento}, notas:[{ncf, fecha, monto, aplicado, excedente}]}
registrarAbono, anularAbono   {cuenta, abono, repetido}
crearSaldo {cuenta, repetido} · anularSaldo {cuenta} · guardarArranque {fecha_arranque, editable}
```

| Error | HTTP | codigo |
|---|---|---|
| cuenta o abono inexistente, o del otro tipo | 404 | — |
| saldo inicial sin fecha de arranque | 409 | `FALTA_ARRANQUE` |
| corregir el arranque sin ser admin | 403 | — |
| corregir el arranque con abonos manuales (también anulados) o saldos iniciales | 409 | `ARRANQUE_FIJO` |
| abono a una cuenta anulada | 409 | `CUENTA_ANULADA` |
| abono mayor que el saldo | 422 | `EXCEDE_SALDO` |
| misma clave con otros datos / de un abono anulado | 409 | `CLAVE_CON_OTROS_DATOS` / `ABONO_ANULADO` |
| anular un abono automático | 409 | `ABONO_AUTOMATICO` |
| anular un saldo con abonos / una cuenta de documento | 409 | `TIENE_ABONOS` / `CUENTA_DE_DOCUMENTO` |

Reglas:
- `estado` del filtro: `abiertas` (por defecto), los cinco estados o `todas`. `abiertas` = sin anular y con saldo, más las anuladas con abonos manuales vigentes (fuera de los totales, `aviso` «Esta cuenta se anuló y tiene abonos: regístralos en la cuenta nueva.»). Orden: vencimiento, id. Búsqueda en nombre, RNC y documento.
- `registrarAbono`: `revisarCuenta`; luego fila bloqueada, repetición por clave, validaciones, insertar y recalcular (patrón de `cobroModel::registrarPago`). `anularAbono`: anular, recalcular y después `revisarCuenta`.
- Saldo inicial: cliente existente (cobrar) o proveedor existente (pagar); `documento` por defecto «Saldo inicial»; repetir la clave devuelve la misma cuenta.
- Arranque: fecha no futura; la primera vez la pone cualquiera. Corregirla borra todos los abonos automáticos y las cuentas que no son de saldo; la sincronización las rehace.
- `desglose`: e-CF y recibido, del XML; factura simple, de la fila y sus ajustes; compra y saldo inicial, `total` = monto y el resto en 0.

- [ ] **Step 1: Pruebas que fallan.**

| Caso | Se espera |
|---|---|
| arranque: primera vez; corregir sin admin; con un abono manual; con un saldo; solo con automáticos | ok; 403; `ARRANQUE_FIJO`; `ARRANQUE_FIJO`; ok y cuentas rehechas |
| abono parcial; repetir la clave; misma clave otro monto | `Parcial`; `repetido` y abonado igual; 409 |
| abono mayor que el saldo; retención por el resto | 422; `Saldada` |
| anular; anular otra vez | vuelve a `Pendiente` o `Vencida`; `repetido` |
| la factura baja de monto y se abona el saldo viejo | 422 (se revisó antes) |
| saldo inicial con cliente inexistente; dos veces con la misma clave; anular con abono | 422; una sola cuenta; 409 |
| lista por defecto; filtro `Vencida`; resumen y tramos | sin saldadas ni anuladas sin abonos; anuladas con abonos marcadas y fuera de los totales |
| abonar una cuenta por pagar desde `cobrar` | 404 |

- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** — `feat(cuentas): modelo de cuentas, abonos, saldos iniciales y fecha de arranque`

---

### Task 7: Controlador, rutas y permisos

**Files:**
- Create: `src/Controllers/cuentasController.php`
- Modify: `src/Router.php` (casos `cuentas-cobrar` y `cuentas-pagar`), `config/permissions.php` (catálogo, rol `user` y mapa de rutas)
- Test: `tools/test_cuentas.php` (parte 6)

**Interfaces:**
- Consumes: `cuentaModel`, `CuentaReglas::ruta`.
- Produces: bajo `/api/cuentas-cobrar` y `/api/cuentas-pagar`, respuestas `{status, data | error, codigo?}`:

| Método | Ruta | `accion` de `ruta()` |
|---|---|---|
| GET | `/` (`page`, `pageSize`, `query`, `estado`) | `lista` |
| GET | `/resumen` | `resumen` |
| GET | `/estado-cuenta` (`client_id`, `rnc` o `nombre`) | `estado_cuenta` |
| GET | `/{id}` | `detalle` |
| POST | `/{id}/abonos` | `abonar` |
| POST | `/abonos/{id}/anular` (`motivo`) | `anular_abono` |
| POST | `/saldos` | `crear_saldo` |
| POST | `/{id}/anular` (`motivo`) | `anular_saldo` |
| GET / PUT | `/arranque` (`fecha_arranque`) | `arranque` / `guardar_arranque` |

`lista`, `resumen` y `estado_cuenta` sincronizan antes y agregan a `data` `arranque` y `aviso`. Autenticación, exigencia del módulo (también en modo sombra, con `logAccessDenied`) y forma de responder como `cobroController`. Admin = rol `admin`. Auditoría con `module` = el segmento: `CREATE_ABONO`, `ANNUL_ABONO`, `CREATE_SALDO`, `ANNUL_SALDO`, `UPDATE_ARRANQUE`.

- [ ] **Step 1: Pruebas que fallan:** `ruta()` devuelve la `accion` y el `id` de cada fila de la tabla (404 para otra ruta, 405 para otro método); `Router.php` tiene los dos `case`; `permissions.php` los tiene en `catalog`, `defaults.user` y `routes`; el controlador llama `permMatches` y `sincronizar()` antes de `listar(`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** — `feat(cuentas): endpoints de cuentas por cobrar y por pagar`

---

### Task 8: Guardas en facturas simples

**Files:**
- Create: `src/Utils/Cuentas/CuentaGuardas.php`
- Modify: `src/Models/facturaModel.php` (`updateFacturaSimple`, `deleteFacturaSimple`, `const ERROR_CUENTA_CON_ABONOS = 'cuenta_con_abonos'`), `src/Controllers/facturaSimpleController.php` (`fsCodigoError` → 409)
- Test: `tools/test_cuentas.php` (parte 7)

**Interfaces:**
- Consumes: `CuentaReglas::problemaCambio`.
- Produces:

```php
final class CuentaGuardas {
    // null = se puede. Se llaman DENTRO de la transacción del documento (bloquean la cuenta). Sin las tablas devuelven null.
    // Solo cuentan los abonos manuales: los de notas de crédito se recalculan solos.
    public static function antesDeCambiar(PDO $db, string $columna, int $docId, array $antes, array $despues): ?string; // 'factura_id' | 'gasto_id'
    public static function antesDeBorrar(PDO $db, string $columna, int $docId): ?string; // además borra (sin abonos) o anula la cuenta
}
```

- [ ] **Step 1: Pruebas que fallan.**

| Caso | Se espera |
|---|---|
| borrar con un abono manual vigente | mensaje con «abonos»; la cuenta intacta |
| borrar con solo abonos manuales anulados / sin abonos o solo automáticos | null y cuenta anulada / borrada |
| SQLite sin las tablas de cuentas (Review Focus 3) | las dos devuelven null |
| cambiar a contado con abono | mensaje con «contado» |
| cableado | en `updateFacturaSimple` y `deleteFacturaSimple` la guarda va después de `beginTransaction` y antes del `UPDATE` o `DELETE`, y deshace la transacción al rechazar |

- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar. `antes` sale de la fila y sus ajustes; `despues`, del total y los ajustes ya calculados; monto = total − retención − abono.
- [ ] **Step 4:** Run `php -d extension=pdo_sqlite tools/test_cuentas.php` → PASS.
- [ ] **Step 5: Commit** — `feat(cuentas): una factura simple con abonos no se borra ni pasa a contado`

---

### Task 9: Compras a crédito y E41/E47

**Files:**
- Create: `src/Utils/Gastos/GastoCondicion.php`
- Modify: `src/Models/gastoModel.php` (`createGasto`, `persistGasto`, `emitirGastoDgii`, `emitirGastoGuardado`), `src/Controllers/gastosController.php`, `src/Utils/Gastos/GastoEnvioDiferido.php` (`cerrarConExito`)
- Test: `tools/test_cuentas.php` (parte 8), `tools/test_gastos_envio_diferido.php`

**Interfaces:**
- Consumes: `CuentaGuardas::antesDeCambiar`.
- Produces:

```php
final class GastoCondicion {
    public static function leer(object $b, string $tipoGasto, string $fechaDoc): array; // ['success', ['tipo_pago'=>1|2, 'fecha_limite_pago'=>?string]] | ['error', msg, 422]
    public static function vencimientoDeEnvio(?string $guardado, string $hoy): string;  // el mayor de los dos; sin guardado, hoy + 30
    public static function editable(array $gasto): bool;
    public function __construct(PDO $db);
    public function cambiar(int $gastoId, object $b): array; // ['success', fila] | ['error', msg, http]
}
```

`POST /api/gastos` acepta `tipo_pago` y `fecha_limite_pago`. Nuevo `POST /api/gastos/{id}/condicion` con los mismos dos campos (auditoría `gastos`/`UPDATE`); va antes de las validaciones del alta, como `/emitir`.

Reglas: la condición solo aplica a `facturas_proveedores` distinta de E34; contado deja el vencimiento NULL; a crédito sin fecha, fecha+30; no puede vencer antes de la compra. Editable: compra registrada a mano, o E41/E47 en `PENDIENTE_EMISION`, `ERROR`, `RECHAZADO` o `NO_ENCONTRADO`; si no, 422 «La condición ya viajó en el e-CF a la DGII y no se puede cambiar.»; mientras se envía, 409. A crédito, el payload del e-CF lleva `tipo_pago = 2` y `fecha_limite_pago` (en el envío diferido, `vencimientoDeEnvio`); a contado queda como hoy.

- [ ] **Step 1: Pruebas que fallan.**

```php
$leer = fn(array $b, string $t = 'E31') => GastoCondicion::leer((object) $b, $t, '2026-12-01');
wa_chk('sin condición: contado', $leer([]) === ['success', ['tipo_pago' => 1, 'fecha_limite_pago' => null]]);
wa_chk('crédito sin fecha: +30', $leer(['tipo_pago' => 2])[1]['fecha_limite_pago'] === '2026-12-31');
wa_chk('E34 a crédito, vence antes de la compra y tipo_pago 7: error', $leer(['tipo_pago' => 2], 'E34')[0] === 'error' && $leer(['tipo_pago' => 2, 'fecha_limite_pago' => '2026-11-30'])[0] === 'error' && $leer(['tipo_pago' => 7])[0] === 'error');
wa_chk('envío diferido: vencimiento pasado usa el día del envío', GastoCondicion::vencimientoDeEnvio('2026-12-05', '2026-12-20') === '2026-12-20');
```

Con SQLite, `cambiar`: E31 a contado → ok y vencimiento NULL; con abono vigente → 422; E41 `ACEPTADO` → 422; E41 `RECHAZADO` → ok (Review Focus 1); en envío → 409; gasto menor → 422. En `test_gastos_envio_diferido.php`: un E41 a crédito que vencía el 2026-12-05 y se envía el 2026-12-20 queda con `fecha_limite_pago = '2026-12-20'`; uno de contado no cambia. Cableado: `persistGasto` nombra las dos columnas y `emitirGastoDgii` solo las manda cuando es crédito.

- [ ] **Step 2:** Run de las dos suites → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run: `php -d extension=pdo_sqlite tools/test_cuentas.php`, `tools/test_gastos_envio_diferido.php`, `tools/test_gastos_envio_cableado.php`, `tools/test_cobros_bloqueo.php` → todas PASS.
- [ ] **Step 5: Commit** — `feat(gastos): compras a crédito y E41/E47 declaradas como crédito`

---

### Task 10: Documentación, respuestas de ejemplo y línea base

**Files:**
- Create: `docs/modules/cuentas.md`
- Modify: `docs/README.md`, `tools/test_cuentas.php` (opción `--fixtures`), `tools/express_golden/baseline_suites.json`

**Interfaces:**
- Produces: `php -d extension=pdo_sqlite tools/test_cuentas.php --fixtures=<carpeta>` escribe `lista.json`, `resumen.json`, `estado-cuenta.json`, `detalle.json` y `arranque.json` con las respuestas reales del modelo (`{status:true, data}`; `lista`, `resumen` y `estado-cuenta` con `arranque` y `aviso`, como los agrega el controlador), sembradas con los cinco estados y un aviso.

- [ ] **Step 1:** `docs/modules/cuentas.md`: rutas, formas, códigos, reglas de sincronización y el orden 046 → 029 → API → web. Enlazarlo en `docs/README.md`.
- [ ] **Step 2:** `--fixtures` en la suite (como `test_cobros.php`). Run con una carpeta temporal → escribe los cinco archivos.
- [ ] **Step 3:** Commit — `docs(cuentas): módulo y respuestas de ejemplo`
- [ ] **Step 4: Recapturar la línea base** en una copia limpia en LF: `git -c core.autocrlf=false worktree add --detach <tmp> cuentas`; con `PHP_INI_SCAN_DIR` apuntando a un `.ini` que cargue `gd`, `pdo_sqlite`, `curl`, `openssl` y `pdo_mysql`, `php tools/express_baseline.php --capturar`; copiar el JSON, borrar la copia.
- [ ] **Step 5:** Commit `test(baseline): recapturar con test_cuentas`, y Run: `php tools/express_baseline.php --comparar` → salida 0.

---

## Web (`C:\Users\omare\Documents\facturacion\fiscalo-react`)

### Task 11: Capa de datos

**Files:**
- Create: `src/api/schemas/cuentas.ts`, `src/api/cuentas.ts`, `scripts/test-cuentas.ts`, `scripts/fixtures/cuentas/*.json`
- Modify: `src/api/index.ts`, `src/config/cache.ts` (`'cuentas-cobrar'` y `'cuentas-pagar'`: `FRESCURA.VOLATIL`)

**Interfaces:**
- Consumes: el contrato de la Task 6 (más `arranque` y `aviso` en lista, resumen y estado de cuenta) y los fixtures de la Task 10; `aCentavos`, `centavosDeTexto`, `textoDinero` de `schemas/cobros.ts`.
- Produces:

```ts
export type TipoCuenta = 'cobrar' | 'pagar'
export const ESTADOS_CUENTA, METODOS_ABONO, cuentaSchema, listaCuentasSchema, resumenCuentasSchema, estadoCuentaSchema,
             cuentaDetalleSchema, abonoResultadoSchema, arranqueSchema
export function abonoFormSchema(saldoCentavos: number, hoy: string)
export function saldoFormSchema(tipo: TipoCuenta, hoy: string)
export function apiCuentas(tipo: TipoCuenta): { listar, resumen, estadoCuenta, detalle, registrarAbono, anularAbono,
                                              crearSaldo, anularSaldo, arranque, guardarArranque }
```

- [ ] **Step 1:** Rama `cuentas` desde `origin/main` (tras `git fetch`); generar los fixtures.
- [ ] **Step 2: Prueba que falla** (`scripts/test-cuentas.ts`, con la forma de `test-cobros.ts`): cada fixture pasa por su esquema; la lista trae los cinco estados; `abonoFormSchema(10000, '2026-12-22')` rechaza `'100.01'`, una fecha `2026-12-23` y el método vacío, y acepta `retencion`.
- [ ] **Step 3:** Run: `node scripts/test-cuentas.ts` → FAIL. Implementar (validar toda respuesta con Zod y `ApiError` claro, como `api/cobros.ts`).
- [ ] **Step 4:** Run: `node scripts/test-cuentas.ts` y `npm run typecheck` → sin fallos.
- [ ] **Step 5: Commit** — `feat(cuentas): esquemas y servicio de cuentas por cobrar y por pagar`

---

### Task 12: Pantallas «Por cobrar» y «Por pagar»

**Files:**
- Create: `src/features/cuentas/CuentasView.tsx` (`CuentasCobrarView`, `CuentasPagarView`), `hooks.ts`, `claves.ts`, `format.ts`, `components/{ResumenCuentas,TablaCuentas,CuentaDrawer,AbonoModal,SaldoInicialModal,EstadoCuentaPanel,ArranqueAviso}.tsx`
- Modify: `src/config/navigation.ts`, `src/config/permissions.ts`, `src/App.tsx`, `scripts/test-cuentas.ts`

**Interfaces:**
- Consumes: `apiCuentas(tipo)` y los esquemas de la Task 11; `nuevaClave` de `features/cobros/clave.ts`; `useAccionUnica`, `useApiQuery`.
- Produces: vistas `'por-cobrar'` y `'por-pagar'` en el grupo Finanzas, antes de Tesorería: `{ id: 'por-cobrar', label: 'Por cobrar', icon: 'hand-coins', module: 'cuentas-cobrar' }` y `{ id: 'por-pagar', label: 'Por pagar', icon: 'banknote', module: 'cuentas-pagar' }`; en `MODULE_CATALOG`, «Cuentas por cobrar» y «Cuentas por pagar».

Comportamiento (boceto del diseño): búsqueda, filtro Estado («Abiertas» por defecto) y «+ Saldo inicial»; totales (por cobrar o pagar, vencido, vigente, 1-30, 31-60, 61-90, más de 90); tabla Cliente o Proveedor, Documento, Vence, A cobrar o A pagar, Abonado, Saldo, Estado, «Abonar». Tocar la fila abre abonos (con «Anular» y motivo; los anulados quedan tachados), desglose, notas con su excedente y aviso; tocar el nombre, el estado de cuenta. Con el método «Nota de crédito» se pide anotar el NCF en observaciones. Sin fecha de arranque se pregunta antes que nada (por defecto, hoy); si es editable, se puede corregir. El `aviso` de sincronización se muestra arriba. El abono lleva una clave por apertura, y ante `CLAVE_CON_OTROS_DATOS` o `ABONO_ANULADO` genera otra (como `PagoFormModal`). Toda mutación invalida la raíz de ese tipo.

- [ ] **Step 1: Prueba que falla:** `NAV` Finanzas tiene las dos vistas con su módulo, `TITLES` sus nombres, `puedeVerVista` es falso sin el módulo y `MODULE_CATALOG` los trae.
- [ ] **Step 2:** Run: `node scripts/test-cuentas.ts` → FAIL.
- [ ] **Step 3:** Implementar menú, permisos y pantallas.
- [ ] **Step 4:** Run: `node scripts/test-cuentas.ts`, `node scripts/test-nav-formato.ts`, `npm run typecheck`, `npm run lint`, `npm run build` → sin fallos.
- [ ] **Step 5:** Revisar las dos pantallas en el panel del navegador con `fetch` sustituido por los fixtures (el proxy local apunta a producción: no iniciar sesión ahí), en escritorio y móvil.
- [ ] **Step 6: Commit** — `feat(cuentas): pantallas Por cobrar y Por pagar`

---

### Task 13: Condición de pago en Compras

**Files:**
- Create: `src/features/expenses/condicion.ts`
- Modify: `src/api/schemas/gasto.ts`, `src/api/types.ts` (`GastoRow.tipo_pago`, `fecha_limite_pago`), `src/api/gastos.ts`, `src/features/expenses/{gasto.schema.ts,GastoFormView.tsx,GastoDetailDrawer.tsx}`, `scripts/test-cuentas.ts`

**Interfaces:**
- Produces: `puedeCambiarCondicion(g: GastoRow): boolean` (misma regla que `GastoCondicion::editable`), `vencimientoPorDefecto(fecha: string): string`, `cambiarCondicionGasto(id: number, c: { tipo_pago: 1 | 2; fecha_limite_pago?: string }): Promise<GastoRow>`; en `createGastoSchema`, `tipo_pago` y `fecha_limite_pago` opcionales (Zod descarta las claves que no conoce).

En una compra que no es E34: «Condición: Contado | Crédito» y, a crédito, «Vence» (fecha+30, y sigue a la fecha mientras no se toque). Solo a crédito viajan los dos campos, así que contado manda lo mismo que hoy. El detalle muestra condición y vencimiento y, si se puede, «Cambiar condición». Registrar o cambiar invalida `['cuentas-pagar']`.

- [ ] **Step 1: Prueba que falla:** `createGastoSchema` conserva `tipo_pago: 2`; `vencimientoPorDefecto('2026-12-01') === '2026-12-31'`; `puedeCambiarCondicion` verdadero para E31 y E41 `RECHAZADO`, falso para E41 `ACEPTADO` y un gasto menor.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run: `node scripts/test-cuentas.ts`, `node scripts/test-gasto-envio-diferido.ts`, `npm run typecheck`, `npm run lint`, `npm run build` → sin fallos.
- [ ] **Step 5: Commit** — `feat(compras): condición de pago y vencimiento`

---

## Salida

### Task 14: Publicar y comprobar en Demo Fiscalo

Cada paso que publica necesita el visto bueno del usuario.

- [ ] **Step 1:** Integrar `cuentas` en `master` de la API y empujar; CI en verde.
- [ ] **Step 2 (usuario):** 046 en cada base de tenant; `tools/verificar_migraciones_tenant.sql` muestra la 046 `APLICADA` en todas. 029 en el master.
- [ ] **Step 3 (usuario):** subir la API a mano.
- [ ] **Step 4:** Integrar la web en `main` y empujar; Vercel desplegado.
- [ ] **Step 5:** En Demo Fiscalo, los criterios del diseño:
  1. Una factura simple y un e-CF a crédito aparecen en Por cobrar con su vencimiento; con retención o abono, el monto es lo que falta.
  2. Un abono parcial deja «Parcial»; anularlo la devuelve; una retención puede saldarla.
  3. Una E34 sobre ese e-CF resta del saldo.
  4. Una compra a crédito y un e-CF recibido a crédito aparecen en Por pagar; la misma factura por las dos puertas sale una vez.
  5. Borrar un documento con abonos vigentes se rechaza con un mensaje claro.
  6. Una venta rechazada y reenviada aparece una sola vez.

Los criterios 3, 4 (recibido) y 6 dependen de lo que la DGII responda en Demo Fiscalo; lo que no se pueda provocar se anota como no comprobado.
