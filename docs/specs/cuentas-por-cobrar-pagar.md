# Cuentas por cobrar y por pagar (una cuenta por documento)

Fecha: 2026-12-22. Estado: **aprobado** el 2026-12-22 (revisado por un segundo lector y corregido). Lo de «cómo está hoy»
se verificó contra `origin/master` de la API y `origin/main` del front, no contra las copias locales, que están atrasadas.

Repos: la API es este repo (rama `master`); el front es `fiscalo-react`
(`C:\Users\omare\Documents\facturacion\fiscalo-react`, rama `main`).

## Qué se pidió y por qué

Un cliente escribió: «El sistemas tiene Compras y cuenta por pagar y cuenta por cobrar».

Lectura mía, no contradicha: se quiere poder contestarle que sí con algo real, que sirva también a las demás empresas. Hoy
Compras existe, pero no hay saldo de las facturas a crédito ni de las compras a crédito. El módulo Cobros lleva mensualidades,
no facturas.

## Objetivos, lo que no entra y lo que sería un fracaso

**Objetivos**

- Por cada factura o compra a crédito: saldo, vencimiento, abonos y estado.
- Totales y antigüedad, y el estado de cuenta de cada cliente y de cada proveedor (en pantalla).
- Cargar lo que ya se debía antes de empezar (saldos iniciales).

**No entra en esta versión**

- Avisos o correos automáticos, conciliación bancaria, contabilidad.
- Cambios en los reportes 606 y 607: quedan para el final (hoy ningún cliente los usa).
- PDF del estado de cuenta, cambiar a mano el vencimiento de una cuenta, fiado en el punto de venta, otras monedas (todo en RD$).
- Cambios en Cobros (mensualidades): sigue aparte.

**Sería un fracaso si**

- Cambiara la forma de emitir las facturas de venta.
- Se perdiera o sobrescribiera un abono.
- Un cliente apareciera debiendo más de lo que dice su factura.
- Apareciera por cobrar una venta que no vale, o por pagar una compra reemplazada o que la empresa rechazó.
- Una misma venta o compra se contara dos veces.

## Cómo está hoy (verificado el 2026-12-22)

- **Cobros:** un solo cobro por cliente y mes (índice único). Sus reglas sirven de modelo: dinero en centavos enteros, estado
  derivado y no guardado, abonos con clave de idempotencia que se anulan y nunca se borran, y antigüedad por tramos.
- **Facturas:** `tipo_pago = 2` es crédito. Las simples guardan `dias_credito` (30 si no hay). Los e-CF llevan `FechaLimitePago`
  en el XML firmado. Un e-CF no se edita ni se borra; una factura simple sí.
- **Facturas simples con cargos y abonos** (empresas con la hoja de Ferretería, tabla `factura_ajustes`): `facturas.total`
  incluye los cargos, pero no resta la retención del 5 % ni el abono; el papel imprime el «Restante».
- **E31:** una línea de servicio puede llevar retención de ISR firmada en el XML; `MontoTotal` no la resta.
- **Compras:** las que se registran a mano (`gastos`) no guardan si fueron a crédito ni cuándo vencen. Además llegan solas las de
  los proveedores (`ecf_recibidos`), que traen la condición en su XML. Las E41 y E47 que emite la empresa se envían hoy siempre
  como contado.
- **Web:** el menú tiene Cobros en Ventas, Compras en el grupo Compras y, en Finanzas, una pantalla de Tesorería todavía vacía.

## Enfoques

| Enfoque | A favor | En contra |
|---|---|---|
| A. Calcular todo desde las facturas y compras, guardando solo los abonos | Nada que sincronizar | Las listas juntan tres fuentes; los saldos iniciales son un caso aparte |
| **B. Una cuenta por documento (elegido)** | Listas y totales sencillos; los saldos iniciales encajan igual que los demás | Las cuentas pueden desalinearse del documento |
| C. Colgar las facturas de Cobros | Reutiliza una pantalla | Cobros es de mensualidades; cambiarlo arriesga lo que funciona, y lo por pagar quedaría aparte igual |

El riesgo de B se atiende sincronizando **al abrir la pantalla** (abajo), no dentro de la emisión.

## Qué genera una cuenta

Solo documentos **a crédito** y del ambiente activo. Una factura de contado no genera cuenta, aunque tenga abono o «Restante».

**Por cobrar**

- e-CF de venta (31, 32, 44, 45, 46) y notas de débito (33).
- Facturas simples.
- El punto de venta no vende a crédito hoy. Si algún día lo hace, entra solo.

Una venta **no vale** si su e-CF está `RECHAZADO`, `NO_ENCONTRADO` o `ERROR` (también sus variantes `RFCE_`), `_ARCHIVADO` o en
vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`), salvo las ventas del punto de venta. Son las listas de `EstadosEcf`.

**Por pagar**

- Compras registradas de la categoría «facturas de proveedores» (E31, E33, E41, E47). Los gastos menores (E43) nunca.
- e-CF recibidos (todos los tipos menos la nota de crédito).

La deuda nace de la compra, no del comprobante propio: una compra registrada cuenta aunque su E41 o E47 esté «Por emitir»,
`ERROR` o `RECHAZADO`; solo no cuenta la reemplazada (`_ARCHIVADO`). Un e-CF recibido no cuenta si su estado es `RECHAZADO`,
`ERROR_FIRMA` o `ERROR_XSD` (si además se registró a mano, cuenta la registrada). Si la empresa lo rechazó comercialmente, esa
compra no se debe, tampoco la registrada a mano.

**La misma compra por dos puertas:** con el mismo RNC de proveedor y el mismo NCF, hay **una sola cuenta**. Manda el e-CF
recibido, aunque la compra a mano diga contado. Si la cuenta ya existía y el XML contradice lo abonado, la pantalla lo avisa.

## Cuánto se debe

| Origen | Monto de la cuenta |
|---|---|
| e-CF emitido o recibido | `MontoTotal` menos las retenciones de ITBIS e ISR declaradas en el XML |
| Factura simple | su total; con cargos y abonos, el «Restante» (total − retención − abono) |
| Compra registrada | su total (las retenciones se anotan como abono) |
| Saldo inicial | lo que escribe el usuario |

Si da cero o menos, no hay cuenta. La retención y el abono puestos en el documento **no** se registran como abonos: el detalle de
la cuenta muestra el desglose.

## Fecha de arranque

Cada empresa elige desde qué fecha lleva sus cuentas. La primera vez, la pantalla lo pregunta (por defecto: hoy). Generan cuenta
los documentos con fecha igual o posterior. Lo anterior que todavía se deba entra como **saldo inicial**.

Un administrador puede corregir la fecha **solo mientras no haya ningún abono ni saldo inicial**; las cuentas se rehacen.
Después queda fija.

## Vencimiento

| Origen | Vence |
|---|---|
| e-CF emitido | `FechaLimitePago` del XML; si no, fecha + `dias_credito`, o 30 días (la regla de la representación impresa) |
| Factura simple | fecha + `dias_credito` (30 si no hay) |
| Compra registrada | el campo nuevo (por defecto, fecha + 30) |
| e-CF recibido | `FechaLimitePago` del XML; si no, fecha de emisión + 30 |
| Saldo inicial | lo escribe el usuario |

## Sincronización al abrir

Corre antes de responder cualquier lista, total o estado de cuenta. Se puede repetir sin efectos dobles:

1. Crea las cuentas que falten (los índices únicos impiden duplicados aunque dos personas abran a la vez).
2. Pone al día monto, vencimiento y tercero de las cuentas cuyo documento cambió (solo cambian las facturas simples y las
   compras).
3. Anula las cuentas cuyo documento dejó de valer. No entran en los totales. Si tenían abonos (por ejemplo, un e-CF rechazado y
   reenviado), se ven en su detalle con un aviso para registrarlos en la cuenta nueva; no se traspasan solos.
4. Aplica las notas de crédito.

Registrar un abono vuelve a revisar antes esa cuenta. Si la sincronización falla, la pantalla responde igual, con un aviso, y el
error va al log. **El código de emisión de facturas no se toca.**

## Notas de crédito y de débito

- **Ventas:** una E34 cuyo `ncf_modificado` es el e-NCF de una cuenta se aplica como abono automático «nota de crédito», por su
  monto (mismo cálculo de arriba) y hasta el saldo. Lo que exceda se muestra en el detalle (no se maneja saldo a favor). Si la nota
  deja de valer, el abono se anula.
- **Compras recibidas:** igual, con `NCFModificado` del XML.
- **Compras registradas a mano (E34):** no guardan a qué compra corrigen. El usuario la aplica como abono «nota de crédito» y
  anota el NCF.
- **Nota de débito (E33):** es su propia cuenta.

## Abonos

- Métodos: efectivo, transferencia, cheque, tarjeta, **retención** y nota de crédito. La retención salda sin que entre dinero; la
  persona escribe el monto (no se calculan porcentajes ni se separan ITBIS e ISR).
- Datos: monto, fecha (nunca futura; puede ser anterior), método, observaciones y clave de idempotencia.
- No se puede abonar más que el saldo (422).
- No se editan ni se borran: se **anulan** con motivo y quedan tachados a la vista.
- Como en Cobros: la fila de la cuenta se bloquea y el total abonado se recalcula desde los abonos vigentes.

## Estados y antigüedad

Derivados, no guardados, con la fecha de la República Dominicana: **Pendiente, Parcial, Vencida, Saldada, Anulada**. Una cuenta que
vence hoy no está vencida; una vencida con abonos sigue «Vencida». Antigüedad: vigente, 1-30, 31-60, 61-90 y más de 90 días.

## Cambios en pantallas que ya existen

- **Compras (registrar y editar):** «Condición: contado o crédito» y «Vence» (solo a crédito). Por defecto contado, que es lo que
  pasa hoy. No se ofrece en la E34.
- **E41 y E47 a crédito:** el e-CF se envía con `TipoPago = 2` y su `FechaLimitePago`; hoy sale como contado. En el envío diferido,
  si el vencimiento guardado es anterior al día del envío, se usa el día del envío.
- **Facturas simples y compras con abonos vigentes:** no se pueden borrar ni pasar a contado, su monto no puede bajar de lo
  abonado, y en una factura no se puede cambiar su retención ni su abono (los pagos nuevos se registran en la cuenta). El mensaje
  lo dice en palabras claras.
- **Borrar un documento sin abonos vigentes:** su cuenta se va con él; si tenía abonos anulados, queda como «Anulada» (nada de la
  historia se borra).

## Pantallas nuevas

En el menú, grupo **Finanzas**: **Por cobrar** y **Por pagar**, con los patrones de Cobros (`src/features/cobros`,
`src/api/cobros.ts`, esquemas Zod).

```
Por cobrar                                   [Buscar cliente…] [Estado ▾]  [+ Saldo inicial]
Por cobrar 38,200.00 · Vencido 8,200.00 · Vigente 30,000.00 · 1-30 días 8,200.00
Cliente    Documento        Vence       A cobrar   Abonado     Saldo      Estado
ACME SRL   E310000000012    15/01/2027  50,000.00  20,000.00   30,000.00  Parcial   [Abonar]
Pérez      Saldo inicial    05/12/2026   8,200.00       0.00    8,200.00  Vencida   [Abonar]
```

Al tocar una fila se ven sus abonos (con «Anular») y el desglose del documento. Al tocar el nombre, el estado de cuenta: todas sus
cuentas y sus totales. **Por pagar** es igual, con proveedores.

## Datos y API

**Migración de tenant 046** (idempotente; reflejada en `db/tenant_schema.sql` y en `tools/verificar_migraciones_tenant.sql`):

- Configuración: la fecha de arranque.
- `cuentas`: tipo (cobrar o pagar), origen (factura, compra, e-CF recibido, saldo inicial) con su referencia, clave de compra
  (RNC y NCF, única), tercero (cliente o proveedor), documento, fecha, monto, abonado (recalculado), vencimiento, anulación.
  Cada documento de origen tiene a lo sumo una cuenta. La referencia se suelta si el documento se borra; una cuenta anulada
  libera su clave, para que el documento registrado de nuevo tenga la suya.
- `cuenta_abonos`: monto, fecha, método, observaciones, clave de idempotencia, referencia de la nota de crédito aplicada (única),
  anulación. No se borran.
- `gastos`: condición de pago (contado por defecto) y vencimiento.
- `ecf_recibidos`: tipo de pago y fecha límite, que la sincronización lee del XML una sola vez.
- Las FK exigen InnoDB: comprobarlo como hace la 038.

**Migración de master 029:** da los permisos nuevos al rol `user` de las empresas existentes, como la 020.

**Permisos y rutas:** módulos `cuentas-cobrar` y `cuentas-pagar` (en `config/permissions.php`, lista de usuario y mapa de rutas;
casos en `src/Router.php`), bajo `/api/cuentas-cobrar` y `/api/cuentas-pagar`:

- Lista con filtros y paginación; resumen con totales y antigüedad; estado de cuenta por cliente o RNC; detalle.
- Registrar y anular un abono.
- Crear un saldo inicial (por cobrar, con un cliente existente; por pagar, con un proveedor) y anularlo si no tiene abonos.
- Leer y corregir la fecha de arranque.

## Restricciones

- PHP 8.3 (sin sintaxis de 8.4), MySQL, sin Composer.
- **Las migraciones van primero**: 046 en todas las bases de tenant (y la 029 en el master) antes de subir la API, porque el
  registro de compras nombra columnas nuevas. La API se sube a mano; el front sale solo al empujar a `main`, así que se empuja
  cuando la API ya está arriba.
- Construir sobre `origin/master` y `origin/main` actuales (`git fetch` antes de empezar).
- No se prueba en local: reglas puras en `tools/` (como `test_cobros.php`, con su línea base) y verificación en Demo Fiscalo.
- Las empresas de integración no tienen base: no aplica.

## Cómo sabremos que está hecho (en Demo Fiscalo)

1. Una factura simple y un e-CF a crédito aparecen en Por cobrar con su vencimiento; con retención o abono en el documento, el
   monto es lo que falta por pagar.
2. Un abono parcial deja la cuenta «Parcial»; anularlo la devuelve; una retención puede saldarla.
3. Una E34 sobre ese e-CF resta del saldo.
4. Una compra a crédito y un e-CF recibido a crédito aparecen en Por pagar; la misma factura por las dos puertas sale una vez.
5. Borrar un documento con abonos vigentes se rechaza con un mensaje claro.
6. Una venta rechazada y reenviada aparece una sola vez.

## Decisiones que tomé por mi cuenta (revísalas)

1. Las cuentas se sincronizan al abrir la pantalla, sin tocar la emisión.
2. La cuenta cobra lo que el documento dice que falta; una factura de contado con abono no genera cuenta.
3. La deuda con un proveedor no depende de que la DGII acepte tu E41 o E47.
4. Una venta rechazada sale de los totales aunque tenga abonos; se vuelven a registrar a mano en la cuenta nueva.
5. La fecha de arranque solo se corrige antes del primer abono o saldo inicial.
6. Los abonos anulados no bloquean borrar ni editar; los vigentes sí.
7. Las E41 y E47 a crédito se declaran a la DGII como crédito.
8. La retención es un método de abono sin porcentajes, y una nota de crédito mayor que el saldo no deja saldo a favor.

## Queda para quien lo construya

Nombres exactos de columnas, rutas y clases; la forma de leer por lotes al sincronizar; el detalle visual dentro del patrón de
Cobros; los textos; y el orden de entregas (la API antes que el front).
