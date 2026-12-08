# Reporte de ventas ampliado — Spec

| | |
|---|---|
| **Estado** | Aprobada por el usuario el 2026-12-08 (la alternativa A y esta especificación). Sigue el plan: `docs/superpowers/plans/2026-12-08-reporte-ventas-ampliado.md` |
| **Repos** | `api-gratex` (endpoint, exportaciones, migración 043) · `fiscalo` (`src/features/reports/VentasView.tsx`: queda para cuando haya acceso al repo) |
| **Tamaño** | Proyecto: ocho vistas nuevas, cinco filtros y dos totales sobre un endpoint que ya existe, más una migración de rendimiento. Dos entregas |

---

## 1. Problema

El reporte de ventas de hoy (`GET /api/reportes/ventas`, ver [reporte-ventas.md](../modules/reporte-ventas.md))
responde «cuánto vendí y a quién»: el detalle y tres agrupaciones (cliente, forma de pago, usuario) sobre un
rango de fechas. Una empresa le pide más a sus ventas: quién vendió, en qué caja, qué se vendió, cómo va por
día, mes u hora, y cuánto se devolvió o se descontó. Lo que hay falla en cuatro puntos:

1. **«Por usuario» no dice quién vendió en el POS.** `facturas.user_id` de una venta del POS es el
   administrador que habilitó el equipo (`src/Pos/PosVenta.php:147`); quien cobró está en
   `facturas.pos_empleado_id`. Un tenant con tres cajeros ve todas sus ventas del POS bajo un solo nombre.
   `docs/specs/pos.md` lo tiene pendiente como **N1** («ventas por cajero y por caja»).
2. **No hay filtros.** Solo el rango de fechas: «las ventas de Ana en la Caja 2» se resuelve exportando y
   filtrando a mano.
3. **No se ve qué se vendió.** Cada línea de `factura_items` guarda su producto (`product_id`) y nadie lo
   agrega: no hay ventas por producto ni por categoría.
4. **Los totales no separan lo devuelto ni lo descontado.** `total` ya es neto de notas de crédito y el
   `subtotal` de cada línea ya viene neto de descuento: el dueño no ve cuánto fue cada cosa.

Hay además un problema de rendimiento que este cambio volvería visible: la consulta suma **todas** las líneas
de `factura_items` aunque el rango sea un día (tabla derivada sin acotar, `ReporteVentasModel::fetchDocumentos`)
y `facturas.date`, por la que se filtra, no tiene índice. Las vistas nuevas invitan a rangos largos (por mes,
por producto del año).

## 2. Qué se quiere

**Objetivos**

1. El mismo endpoint, las mismas exportaciones, más vistas: `vendedor`, `caja`, `tipo`, `dia`, `mes`, `hora`
   (entrega 1) y `producto`, `categoria` (entrega 2).
2. Cinco filtros que se combinan entre sí y con cualquier vista y exportación: cliente, vendedor, forma de
   pago, tipo de comprobante y caja.
3. `totales` muestra también lo devuelto y lo descontado, sin cambiar el significado de `total` (neto).
4. **Toda vista suma lo mismo que el detalle**, al centavo, en base, ITBIS y total. Lo que no se puede
   atribuir a un producto, a una caja o a un vendedor sale como una fila con nombre; no desaparece.
5. PDF y Excel de cada vista nueva. Una exportación filtrada dice qué filtros lleva.
6. Un rango largo no tumba el servidor compartido: el agregado de líneas toca solo el rango pedido, hay índice
   por fecha y las vistas agrupadas no cargan todos los documentos en memoria.

**No-objetivos**

- Los formatos 606/607 y cualquier otro envío a la DGII.
- Capturar datos nuevos: vendedor elegido por factura, cuentas por cobrar y abonos de facturas (el módulo Cobros, migración 038, lleva un cobro mensual por cliente y no se
  liga a las facturas), costo en la
  línea de la factura, cuentas por pagar, enlace cotización → factura. Este reporte lee lo que ya se guarda.
- Utilidad o margen; comparativo contra el período anterior; gráficas.
- Ventas por **medio de pago** (efectivo, tarjeta, transferencia): ese dato solo se guarda para el POS
  (`pos_caja_movimientos.forma_pago`). «Forma de pago» sigue siendo `facturas.tipo_pago` (Contado, Crédito,
  Gratuito, Permuta, Otros).
- Paginar el detalle (riesgo que ya existe: §7).
- La pantalla de `fiscalo` dentro de estas entregas.
- Cambiar lo que hoy devuelven las cuatro vistas existentes.

**Anti-objetivos** (fallaría aunque «funcione»)

- Una vista cuyo total no es el del detalle.
- Un «vendedor» que, en una venta del POS, muestre el nombre del administrador: es el defecto que se quiere quitar.
- Ventas por producto que callen las notas de crédito, las líneas libres o los ajustes: sale bonito pero no cuadra.
- Que la pantalla actual de `fiscalo` se rompa al desplegar la API: la respuesta solo puede crecer.
- Tocar el flujo de emisión e-CF (obligaría a migrar todas las bases y a recertificar).
- Un reporte que no abre en un tenant con un año de ventas del POS.

## 3. Alternativas

| | Qué es | Por qué sí / no |
|---|---|---|
| **A (elegida)** | Extender `GET /api/reportes/ventas`: más valores de `agrupar` y filtros. Todo sale de una sola lista de documentos normalizada | La regla de «qué cuenta como venta» (tipos, signo, rechazados, en vuelo, ambiente) vive en un solo lugar y las vistas no pueden discrepar. La respuesta conserva su forma: la pantalla solo añade pestañas |
| B | Un endpoint por vista (`/ventas/por-vendedor`, `/ventas/por-producto`…) | Copia la regla de «qué cuenta como venta» en cada uno: el día que se corrija en uno solo, dos pantallas del mismo negocio dan cifras distintas |
| C | Una tabla resumen diaria que se llene al emitir | Toca el flujo de emisión e-CF —lo más delicado del sistema— y exige migrar todas las bases. Para el volumen de estos tenants una consulta acotada por fecha alcanza |

El usuario aprobó A el 2026-12-08 después de ver las tres.

## 4. Diseño

### 4.1 Contrato del endpoint

```
GET /api/reportes/ventas?desde=&hasta=&agrupar=&format=&cliente=&vendedor=&forma_pago=&tipo=&caja=
```

| Parámetro | Valores | Por defecto |
|---|---|---|
| `desde`, `hasta`, `format` | sin cambios (mes en curso; `json` · `pdf` · `xlsx`; tope de 5 años) | — |
| `agrupar` | existentes: `documento` · `cliente` · `forma_pago` · `usuario`. **Entrega 1:** `vendedor` · `caja` · `tipo` · `dia` · `mes` · `hora`. **Entrega 2:** `producto` · `categoria` | `documento` |
| `cliente` | `clients.id`, o `sin` (documentos sin cliente: consumidor final) | todos |
| `vendedor` | la `clave` de la vista `vendedor`: `pos:<id>`, `usr:<id>` o `sin` | todos |
| `forma_pago` | `1`–`5` (`tipo_pago`) | todas |
| `tipo` | `E31` `E32` `E33` `E34` `E44` `E45` `E46` `Simple` (sin distinguir mayúsculas) | todos |
| `caja` | `pos_cajas.id`, o `sin` (venta fuera del POS) | todas |

- Un valor con formato inválido (`vendedor=abc`, `tipo=E41`, `forma_pago=9`) responde **400** con texto en
  español, como el resto de la validación del controller. Un valor bien formado que no existe (`caja=99`) no es
  error: el reporte sale vacío.
- Un solo valor por filtro; los filtros se combinan con Y. `sin` selecciona los documentos que no tienen ese dato.
- Va bajo `reportes`, que ya está en `config/permissions.php`: ni ruta ni permiso nuevos.
- La respuesta conserva su forma y solo crece:

```json
{ "status": true, "data": {
    "desde": "2026-12-01", "hasta": "2026-12-07", "agrupar": "vendedor",
    "filtros": { "caja": { "valor": "2", "etiqueta": "Caja 2" } },
    "totales": { "cantidad": 0, "base": 0, "itbis": 0, "total": 0, "devoluciones": 0, "descuentos": 0 },
    "advertencias": [],
    "filas": []
} }
```

  `filtros` es un objeto con solo los filtros activos y su etiqueta legible (vacío si no hay; ojo con el `[]` de
  PHP). Las filas agrupadas siguen siendo `{clave, etiqueta, cantidad, base, itbis, total}`.

### 4.2 Quién vendió y dónde

Hoy, de una venta se guarda esto:

| Dato | Venta del **POS** | Venta de la **app** |
|---|---|---|
| `facturas.user_id` | el administrador que habilitó el equipo | quien la digitó |
| `facturas.pos_empleado_id` | quien cobró | NULL |
| `facturas.turno_id` → `pos_turnos.caja_id` → `pos_cajas.nombre` | la caja del turno | NULL |

**Vendedor** (la persona a la que se le atribuye la venta), por documento:

1. Con `pos_empleado_id`: ese empleado. Si el empleado está ligado a un usuario (`pos_empleados.user_id`,
   migración 040) es **la misma persona que ese usuario**: clave `usr:<user_id>`, nombre del usuario (el del
   master) y, si no aparece, el del empleado. Si no está ligado: clave `pos:<empleado>`, nombre
   `pos_empleados.nombre` (o «Empleado #id» si la fila no existe).
2. Sin empleado y con `user_id`: clave `usr:<user_id>`, nombre del usuario (o «Usuario #id», como hoy).
3. Ninguno de los dos: clave `sin`, «Sin vendedor».

El `user_id` de una venta del POS **no cuenta**: es el administrador, no quien vendió. Por eso `usuario` queda
tal cual (es lo que hoy ve la pantalla) y `vendedor` es la vista que dice la verdad.

**Caja:** la del turno (`turno_id`). Sin turno (toda venta de la app, y las notas de crédito, que hoy se emiten
desde la app) cae en `sin`, «Sin caja (fuera del POS)». Si el POS llega a emitir notas de crédito con turno y
empleado (la devolución D3 de `docs/specs/pos.md`, todavía sin hacer), restarán de su caja y de su cajero sin
tocar este reporte.

El filtro y la agrupación usan **la misma regla**: la clave que devuelve una fila agrupada es el valor del filtro.
Los nombres de usuario siguen viniendo del master y mapeándose en PHP (`nombresUsuarios()`), como hoy.

### 4.3 Vistas por documento (entrega 1)

Se agrupan en PHP sobre la lista de documentos ya normalizada (signo de las notas de crédito, facturas sin
líneas), como hoy: así el detalle y los grupos no pueden divergir. Fila: `{clave, etiqueta, cantidad (documentos),
base, itbis, total}`.

| Vista | `clave` | `etiqueta` | Orden |
|---|---|---|---|
| `vendedor` | `pos:<id>` · `usr:<id>` · `sin` | nombre de la persona | total ↓ |
| `caja` | id de la caja · `sin` | nombre de la caja · «Sin caja (fuera del POS)» | total ↓ |
| `tipo` | `E31`… · `Simple` | «E31 · Crédito fiscal», «E32 · Consumo», «E33 · Nota de débito», «E34 · Nota de crédito», «E44 · Regímenes especiales», «E45 · Gubernamental», «E46 · Exportaciones», «Factura simple» | total ↓ |
| `dia` | `AAAA-MM-DD` | `DD/MM/AAAA` | fecha ↑ |
| `mes` | `AAAA-MM` | «Dic 2026» | fecha ↑ |
| `hora` | `00`…`23` · `sin` | «14:00–14:59» · «Sin hora registrada» | hora ↑, `sin` al final |

- Todas las `clave` nuevas son texto, y la cubeta sin dato es `sin`, nunca `null`. Las cuatro vistas existentes
  conservan las suyas.
- `dia`, `mes` y `hora` se calculan en PHP con la fecha del documento (`facturas.date`), sin funciones de fecha
  de MySQL. `hora` junta todos los días del rango en 24 cubetas (el perfil del día) más la cubeta `sin`. Los
  períodos sin ventas no aparecen.
- **Documentos sin hora.** Hay documentos que guardan solo la fecha, o sea `00:00:00`: las facturas simples
  digitadas en la app (`facturaModel::createFacturaSimple` guarda `date` tal como llega, y el formulario de
  `fiscalo` manda `AAAA-MM-DD`, dato que no se comprobó desde este repo) y cualquier cliente de la API que
  mande `date` sin hora. La emisión e-CF y el POS sellan la hora real cuando no mandan `date`. Esos documentos
  van a la cubeta `sin`, no a `00`: si no, un tenant que emite facturas simples vería un pico falso a
  medianoche. Una venta real a las 00:00:00 en punto cae ahí también y se acepta. `dia` y `mes` no se ven
  afectados.
- **Reloj:** antes del 2026-11-04 `facturas.date` se guardó en hora del hosting (1 h menos que en República
  Dominicana con el horario de verano de EE. UU., 2 h fuera de él; `src/ZonaHoraria.php`). Si el rango de una
  vista `hora` empieza antes del 2026-11-05, `advertencias` lo dice.
- En el detalle (`documento`) cada fila gana `vendedor` y `caja` (los nombres). No pierde ni cambia ningún campo.

### 4.4 Vistas por línea (entrega 2)

`producto` y `categoria` suman las **líneas** (`factura_items`) de los documentos que cuentan como venta, con el
mismo filtro de rango, ambiente, tipos, estados y filtros que el resto. Fila:
`{clave, etiqueta, cantidad (documentos distintos), unidades, base, itbis, total}`, más `sku` en `producto`.

Por línea: `base = subtotal` (ya neto de descuento), `itbis = itbis_amount`, `total = base + itbis`, `unidades =
quantity`. Las líneas de una nota de crédito (E34) llevan signo negativo; las de una nota de débito (E33), positivo.

- `producto`: una fila por producto del catálogo (`factura_items.product_id` → `products`; nombre y SKU de hoy).
- `categoria`: lo mismo, agrupado por `products.category_id` → `categories.nombre`; los productos sin categoría
  van a `sin`, «Sin categoría». La categoría y el nombre son los **de hoy**, no los de la fecha de la venta.

Para que la vista sume lo mismo que el detalle, lo que no es un producto del catálogo tiene fila propia (aparece
solo si su monto no es cero), igual en las dos vistas:

| `clave` | `etiqueta` | Qué contiene |
|---|---|---|
| `libre` | Línea libre (sin producto) | líneas con `product_id` NULL de ventas y notas de débito |
| `nc_sin_producto` | Notas de crédito sin producto | líneas con `product_id` NULL de notas de crédito (el caso normal de una E34 emitida desde la app: una línea de texto libre) |
| `sin_lineas` | Documentos sin líneas guardadas | el total completo de los documentos sin líneas (hoy su base es el total y salta la advertencia) |
| `ajustes` | Ajustes y otros cargos | por documento con líneas, `total − (Σ subtotal + Σ itbis_amount)`: redondeos y todo lo que `facturas.total` lleva y las líneas no |

Las filas especiales usan las mismas columnas: `ajustes` y `sin_lineas` van con `unidades` 0; `sin_lineas` con
`base = total` e `itbis = 0` (como el detalle) y `ajustes` con `base = 0` e `itbis = 0`. Se ordenan por total
como las demás.

**Invariante (se prueba):** en toda vista, Σ `filas.base` = `totales.base`, Σ `filas.itbis` = `totales.itbis` y
Σ `filas.total` = `totales.total`. Los totales salen de los documentos, no de las líneas.

Ilustrativo (los números son inventados; lo que importa es que cuadra):

```
Ventas por producto · Del 01/12/2026 al 07/12/2026
Producto                        Unid.  Docs.       Base     ITBIS       Total  % total
Arroz selecto 5 lb                100     40  20,000.00      0.00   20,000.00    59.6%
Aceite 1 L                         50     30  10,000.00  1,800.00   11,800.00    35.2%
Línea libre (sin producto)          4      3   2,000.00    360.00    2,360.00     7.0%
Notas de crédito sin producto      -2      2    -500.00    -90.00     -590.00    -1.8%
Ajustes y otros cargos              0      5       0.00      0.00        0.40     0.0%
TOTAL                                       31,500.00  2,070.00   33,570.40   100.0%
  Devoluciones (ya restadas del total)                               590.00
  Descuentos (ya descontados)                                        150.00
```

### 4.5 Filtros

- Se aplican **antes** de agrupar: detalle, grupos, totales y exportaciones los reflejan. En las vistas por línea
  filtran por el documento al que pertenece la línea.
- Filtrar y agrupar por lo mismo es válido (`agrupar=cliente&cliente=12` da una fila).
- Las columnas simples (`client_id`, `tipo_pago`, `tipo_ecf`, caja por `pos_turnos.caja_id`) se filtran con
  `WHERE`. El filtro `vendedor` expresa la regla de §4.2 sobre `facturas.pos_empleado_id`, `facturas.user_id` y
  `pos_empleados.user_id`:
  - `pos:<id>`: `pos_empleado_id = id` y el empleado sin usuario ligado.
  - `usr:<id>`: sin empleado y `user_id = id`, **o** empleado ligado a ese usuario.
  - `sin`: sin empleado y sin `user_id`.

### 4.6 Totales y advertencias

`totales` = `{cantidad, base, itbis, total, devoluciones, descuentos}`:

- `total` sigue siendo neto (ventas + notas de débito − notas de crédito), con el mismo significado de hoy.
- `devoluciones`: suma de los totales de las notas de crédito (E34), **en positivo**. Informativo: ya está
  restado dentro de `total`.
- `descuentos`: suma de `descuento_monto` de las líneas de los documentos que no son E34, **tal como lo
  muestra cada documento**. Informativo: ya está descontado de `base` y de `total`. Ojo con la base de ese monto:
  `descuento_monto` está en la base de precios del documento. En las ventas del POS y en las facturas con precios
  con ITBIS incluido (`EcfItemMapper::map(…, $preciosConItbis)`) **trae el ITBIS adentro**, mientras que
  `subtotal` va siempre neto; en una factura con precios sin ITBIS no lo trae, y las facturas simples no tienen
  ITBIS. Con qué modo se emitió un documento no es una columna (solo está en el XML firmado), así que no se
  convierte a base: se suma tal cual y el pie de las exportaciones lo dice.
- Los dos nuevos respetan los filtros, como todo lo demás. Un documento sin líneas aporta 0 a `descuentos`.

`advertencias` conserva la de documentos sin líneas y gana la del reloj (§4.3).

### 4.7 PDF y Excel

Las dos salidas siguen compartiendo una sola definición de columnas en el controller.

- Vistas por documento nuevas: el mismo diseño vertical de las agrupadas (etiqueta, Docs., Base, ITBIS, Total,
  % total) con el rótulo de la vista («Vendedor», «Caja», «Tipo de comprobante», «Día», «Mes», «Hora»).
- Vistas por línea: añaden la columna **Unidades** antes de Docs.
- El detalle exporta **Vendedor** en lugar de **Usuario** (para el POS el usuario era el administrador).
- Si hay filtros, el encabezado los nombra («Filtros: Vendedor Ana Pérez · Caja Caja 2»), tomándolos de
  `filtros`. Un papel filtrado que parece el negocio entero es un error de lectura.
- Bajo TOTAL, en el PDF y en el Excel y en todas las vistas, dos líneas informativas con `devoluciones`
  («Devoluciones (ya restadas del total)») y `descuentos` («Descuentos (ya descontados)»): sin ellas, el
  problema 4 solo se resolvería en pantalla.
- La nota al pie de cada vista nueva dice su regla cuando no es obvia: las filas especiales de producto y
  categoría; el reloj y la cubeta «Sin hora registrada» en `hora`; y que los descuentos se suman como los muestra
  cada documento (con el ITBIS adentro en el POS y en los precios con ITBIS).
- Los montos negativos siguen en rojo en el PDF y como número en Excel.

### 4.8 Rendimiento

1. **Agregado acotado.** La tabla derivada de `factura_items` debe tocar solo las líneas de las facturas del
   rango pedido (hoy suma toda la tabla). Mismos documentos y mismos montos que antes (se prueba contra la
   consulta anterior).
2. **Índice `facturas(date)`**: migración de tenant **043** (`idx_facturas_date`), idempotente como las anteriores
   (`db/migrations/030_pos.sql` es el modelo). **No es una puerta de despliegue:** el código funciona sin el índice
   (más lento), así que a diferencia de 027/028/030 puede ir después del código. Se corre en la demo (003) y la
   corre el usuario en las demás bases (todas producción). Se registra donde se registran las migraciones de
   tenant: `db/migrations/README.md` (con su lista de las idempotentes con `PREPARE/EXECUTE`),
   `db/tenant_schema.sql` (la tabla `facturas` gana el índice), `docs/database/schema.md`,
   `docs/integrations/alta-tenant-runbook.md` y `tools/verificar_migraciones_tenant.sql`.
   `tools/test_express_entitlements.php` lee ese README: se corre para confirmar que sigue verde.
3. **Memoria.** Las vistas distintas de `documento` suman cada fila en su grupo al leerla; no guardan la lista
   de todos los documentos. `documento` conserva su lista, como hoy.

### 4.9 Compatibilidad

- Las cuatro vistas existentes devuelven los mismos campos, el mismo orden y los mismos números que hoy sobre los
  mismos datos (prueba comparativa).
- Cambios que solo suman: `data.filtros`, `totales.devoluciones`, `totales.descuentos`, y `vendedor` y `caja` en
  el detalle.
- Cambia, y se avisa en la documentación: el detalle exportado muestra Vendedor en lugar de Usuario.

## 5. Entregas y despliegue

| | Contenido |
|---|---|
| **1** | `vendedor`, `caja`, `tipo`, `dia`, `mes`, `hora`; los cinco filtros; `devoluciones` y `descuentos`; filtros en las exportaciones; rendimiento (agregado acotado, memoria, migración 043); documentación |
| **2** | `producto` y `categoria` con sus filas especiales; exportaciones; pruebas del invariante; documentación |

Cada entrega se puede desplegar sola. Primero la API; la pantalla de `fiscalo` (pestañas, filtros, `VentasView.tsx`)
va después y es otro trabajo: el contrato de §4.1 está pensado para que la pantalla actual siga funcionando sin
tocarla. La entrega 1 cierra N1 de `docs/specs/pos.md`.

**Puertas de despliegue de la entrega 1.** El código nuevo lee `pos_turnos`, `pos_cajas`, `pos_empleados` y las
columnas POS de `facturas` (migración **030**, que ya es puerta del write-ahead según `CLAUDE.md`) y
`pos_empleados.user_id` (migración **040**). Las dos tienen que decir `APLICADA` en **todas** las bases de tenant,
usen el POS o no, antes de subir el código; se comprueba con `tools/verificar_migraciones_tenant.sql`. La 043
(índice) no es puerta (§4.8).

Documentación que se actualiza: `docs/modules/reporte-ventas.md` (hoy dice que vendedor y usuario son lo mismo),
`docs/specs/pos.md` (N1), `docs/README.md` (índice de módulos y de specs) y los registros de la migración 043.

## 6. Pruebas

Sin MySQL local: conexión falsa como la de `tools/test_write_ahead_puro.php` (sección 10) o SQLite en memoria como
`tools/lib_productos_sqlite.php`; para poder usar SQLite, el SQL nuevo evita las funciones propias de MySQL
(`DATE_FORMAT`, `HOUR`…). El SQL real se valida contra la demo (003), en solo lectura, con
`tools/produccion-lectura/sql.php`, comparando la consulta nueva con la anterior sobre el mismo rango.

Propiedades que se prueban:

- **Invariante** (§4.4) en cada valor de `agrupar`, sobre datos con: E31, E32, E33, E34 con y sin producto,
  factura simple, línea libre, documento sin líneas, venta del POS (con empleado y turno), venta de la app y un
  redondeo que no cuadre con las líneas.
- **Identidad:** una venta del POS cuenta para su cajero y no para el administrador; un empleado ligado a un
  usuario y ese usuario son la misma fila; `sin` en vendedor, caja, cliente.
- **Filtros:** cada uno, combinados, con `sin`, formato inválido (400) y valor inexistente (vacío); el filtro
  `vendedor` y la agrupación `vendedor` coinciden.
- **Cubetas:** `hora` a las 23:59:59 (`23`), 00:00:01 (`00`) y 00:00:00 (`sin`); `mes` en el cambio de mes;
  `hasta` incluyente; la advertencia del reloj.
- **Totales nuevos:** `devoluciones` y `descuentos`, con y sin filtros; una E34 no suma a `descuentos`; un
  documento sin líneas aporta 0.
- **Compatibilidad:** las cuatro vistas existentes dan lo mismo que antes (prueba comparativa).
- **Forma del SQL:** el agregado de líneas va acotado al rango; la lista de parámetros. La prueba de la sección 10
  de `test_write_ahead_puro.php` fija hoy el orden de parámetros de `fetchDocumentos`: se actualiza.
- **Exportaciones:** columnas de cada vista, encabezado con filtros, las dos líneas informativas bajo TOTAL
  (devoluciones y descuentos), PDF y xlsx que se generan.
- La línea base de CI sigue verde: `php tools/express_baseline.php --comparar` fija el total de cada suite; si se
  agregan aserciones a una suite o hay una nueva, se recaptura (como en el commit 567e438).

## 7. Riesgos y lo que queda abierto

- **El detalle no se pagina** (ya era así): sale entero, con tope de 5 años. Las vistas nuevas son agregadas y no
  lo empeoran, pero el detalle de un año de un POS concurrido puede ser enorme. No se resuelve aquí.
- **Reloj antes del 2026-11-04 y documentos que solo guardan la fecha** (§4.3): solo afectan a `hora`; el primero
  avisa y los segundos van a la cubeta «Sin hora registrada».
- **`descuentos` mezcla bases** si un tenant emite unos documentos con precios con ITBIS (el POS, siempre) y otros
  sin él: cada `descuento_monto` está en la base de precios de su documento y esa base no se guarda en una
  columna (§4.6). Se suma tal cual y el pie de las exportaciones lo dice.
- **Producto y categoría son los de hoy**, no los de la fecha de la venta: un producto que cambió de categoría
  arrastra su historia a la categoría nueva.
- **Nota de crédito con producto:** resta unidades del producto, igual que el inventario la trata como devolución
  (`inventoryModel`). Una E34 de «corrección de monto» que lleve un producto de catálogo restará unidades que no se
  devolvieron; el caso normal desde la app (línea libre) cae en «Notas de crédito sin producto».
- **Sin acceso a `fiscalo`:** el contrato es aditivo para no romper la pantalla actual, pero no se ha probado
  contra ella. Antes de desplegar la entrega 1 hay que abrir la pantalla de ventas contra la API nueva y comprobar
  que se ve igual.
- **Sin MySQL local:** el SQL se prueba con conexión falsa o SQLite, y se valida a mano contra la demo.
- **Ventas por medio de pago** (efectivo, tarjeta, transferencia) es una petición probable: para el POS se
  puede sacar de `pos_caja_movimientos`; para la app no se guarda. Queda fuera.

## 8. Lo que se deja al constructor

- Dónde se aplica cada filtro (SQL o PHP) y cómo se agregan las líneas (`GROUP BY` con el mismo `WHERE`, o por
  lotes de ids), mientras el resultado sea idéntico y la memoria no crezca con el número de documentos.
- La forma exacta de acotar la tabla derivada de `factura_items`.
- Anchos de columna del PDF, formato de `unidades` en Excel y el nombre de los métodos internos.
- Si las pruebas van en una suite nueva o en la existente, y el orden de trabajo dentro de cada entrega.

## 9. Decisiones mías

Lo que el usuario no dijo y yo fijé. Cualquiera se puede cambiar sin rehacer el diseño.

| # | Decisión | Por qué |
|---|---|---|
| 1 | Un empleado del POS ligado a un usuario cuenta como ese usuario | Evita que la misma persona salga en dos filas, una por lo que digitó en la app y otra por lo que cobró en el POS |
| 2 | Claves `pos:<id>` / `usr:<id>` / `sin`, y `sin` también como valor de filtro; las `clave` nuevas son texto | El filtro de una fila agrupada es su `clave`, sin traducciones |
| 3 | Un solo valor por filtro | Una pantalla con listas desplegables no necesita más; varios valores se pueden añadir después |
| 4 | Vistas de tiempo en orden cronológico y sin rellenar los períodos vacíos; las demás por total descendente | Una tendencia se lee en orden de tiempo; rellenar huecos es cosa de la gráfica |
| 5 | `descuentos` = suma de `descuento_monto` de los documentos que no son E34, tal como lo muestra cada documento (sin convertirlo a base); informativo | Una devolución no «descuenta»; ya está en `devoluciones`. Convertir a base exigiría adivinar el modo de precios de cada línea, y ese dato solo está en el XML firmado |
| 6 | Cuatro filas especiales en producto y categoría (`libre`, `nc_sin_producto`, `sin_lineas`, `ajustes`), ordenadas como el resto | Es lo que permite que la vista cuadre con el detalle sin esconder nada |
| 7 | El detalle exportado muestra Vendedor en lugar de Usuario | Para el POS «Usuario» era el administrador |
| 8 | Las exportaciones nombran los filtros; la respuesta incluye `data.filtros` | Un papel filtrado no debe parecer el negocio entero |
| 9 | Las vistas agrupadas no guardan todos los documentos en memoria | Con las vistas por mes y por producto se piden años; el POS puede tener cientos de miles de documentos |
| 10 | La migración 043 no es puerta de despliegue | El código funciona sin el índice; exigirlo bloquearía el despliegue por una mejora |
| 11 | Etiquetas de `tipo` («E31 · Crédito fiscal»…) y de mes («Dic 2026») | No hay catálogo en el repo; son los nombres de la DGII y abreviaturas de mes |
| 12 | La advertencia del reloj solo en `hora`, con la fecha 2026-11-05 | Es la única vista que el desfase de 1–2 h falsea |
| 13 | Las exportaciones imprimen `devoluciones` y `descuentos` bajo TOTAL | Sin eso, el problema 4 solo se resolvería en pantalla |
| 14 | En `hora`, los documentos con `00:00:00` exacto van a la cubeta `sin` («Sin hora registrada») | Las facturas simples guardan solo la fecha; en `00` fabricarían un pico falso a medianoche |
