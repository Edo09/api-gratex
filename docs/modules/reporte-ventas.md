# Reporte de Ventas (gestión)

Responde **"cuánto vendí y a quién"** —y también quién vendió, en qué caja y cuándo—, no "qué le declaro a la
DGII". Para lo fiscal está el [607](../../docs/README.md); este es el reporte de negocio.

Diseño, alternativas y decisiones: [specs/reporte-ventas-ampliado.md](../specs/reporte-ventas-ampliado.md).

Reemplaza cinco entradas del sistema anterior del cliente — *Ventas*, *Ventas por
cliente*, *Ventas por forma de pago*, *Ventas por vendedor* y *Ventas por
usuario* — con un endpoint: el detalle y varias agrupaciones del mismo dato.

**Vendedor y usuario no son lo mismo.** `usuario` es quien digitó el documento
(`facturas.user_id`); en una venta del POS es el administrador que habilitó el equipo,
no quien cobró. `vendedor` dice quién vendió de verdad: el empleado del POS
(`facturas.pos_empleado_id`) o, en la app, quien digitó la factura (ver
[Quién vendió y dónde](#quién-vendió-y-dónde)). Un vendedor *elegido* en cada factura no
existe: `emisor_config.codigo_vendedor` es un campo único de la empresa para el XML de la
DGII, no de cada venta.

## Endpoint

```
GET /api/reportes/ventas?desde=AAAA-MM-DD&hasta=AAAA-MM-DD&agrupar=<a>&format=<f>&cliente=&vendedor=&forma_pago=&tipo=&caja=
```

| Parámetro | Valores | Por defecto |
|---|---|---|
| `desde` / `hasta` | `AAAA-MM-DD`, ambos extremos incluidos | mes en curso |
| `agrupar` | `documento` (detalle) · `cliente` · `forma_pago` · `usuario` · `vendedor` · `caja` · `tipo` · `dia` · `mes` · `hora` · `producto` · `categoria` | `documento` |
| `format` | `json` · `pdf` · `xlsx` | `json` |
| `cliente` | `clients.id`, o `sin` (documentos sin cliente: consumidor final) | todos |
| `vendedor` | la `clave` de la vista `vendedor`: `pos:<id>`, `usr:<id>` o `sin` | todos |
| `forma_pago` | `1` a `5` (`tipo_pago`) | todas |
| `tipo` | `E31` `E32` `E33` `E34` `E44` `E45` `E46` o `Simple`, sin distinguir mayúsculas | todos |
| `caja` | `pos_cajas.id`, o `sin` (venta fuera del POS) | todas |

Va bajo `reportes`, que ya está en `config/permissions.php` — sin ruta nueva no
hay mapeo RBAC que olvidar (ver [roles-permisos.md](roles-permisos.md)).

Topes: rango máximo de 5 años, y fechas validadas con `checkdate` (un
`2026-02-31` se rechaza, no se corrige en silencio).

Respuesta (`format=json`). Conserva su forma y solo crece:

```json
{ "status": true, "data": {
    "desde": "2026-12-01", "hasta": "2026-12-07", "agrupar": "vendedor",
    "filtros": { "caja": { "valor": "2", "etiqueta": "Caja 2" } },
    "totales": { "cantidad": 0, "base": 0, "itbis": 0, "total": 0, "devoluciones": 0, "descuentos": 0 },
    "advertencias": [],
    "filas": []
} }
```

`filtros` es un objeto con **solo** los filtros activos y su etiqueta legible; sin filtros
sale `{}` (no `[]`).

## Vistas (`agrupar`)

`documento` es el detalle: una fila por documento. Cada fila gana `vendedor` y `caja` (los
nombres) y no pierde ni cambia ningún campo.

Las demás son agrupaciones. Fila: `{clave, etiqueta, cantidad, base, itbis, total}`, donde
`cantidad` cuenta **documentos** (en `cliente` también viene `cliente_rnc`). `producto` y
`categoria` agrupan **líneas**, no documentos, y tienen su propia sección más abajo.

| Vista | `clave` | `etiqueta` | Orden |
|---|---|---|---|
| `cliente` | `clients.id` (`null` sin cliente: agrupa por nombre) | nombre del cliente | total ↓ |
| `forma_pago` | `1` a `5` (`tipo_pago`) | Contado · Crédito · Gratuito · Permuta · Otros | total ↓ |
| `usuario` | `users.id` (`null` sin usuario: agrupa por nombre) | nombre de quien digitó | total ↓ |
| `vendedor` | `pos:<id>` · `usr:<id>` · `sin` | nombre de la persona · «Sin vendedor» | total ↓ |
| `caja` | id de la caja · `sin` | nombre de la caja · «Sin caja (fuera del POS)» | total ↓ |
| `tipo` | `E31`… · `Simple` | «E31 · Crédito fiscal», «E32 · Consumo», «E33 · Nota de débito», «E34 · Nota de crédito», «E44 · Regímenes especiales», «E45 · Gubernamental», «E46 · Exportaciones», «Factura simple» | total ↓ |
| `dia` | `AAAA-MM-DD` | `DD/MM/AAAA` | fecha ↑ |
| `mes` | `AAAA-MM` | «Dic 2026» | fecha ↑ |
| `hora` | `00`…`23` · `sin` | «14:00–14:59» · «Sin hora registrada» | hora ↑, `sin` al final |
| `producto` | `products.id` · `libre` · `nc_sin_producto` · `sin_lineas` · `ajustes` | nombre de hoy del producto (y su `sku`) · el rótulo de cada fila de cuadre | total ↓ |
| `categoria` | `categories.id` · `sin` · las cuatro de cuadre | nombre de hoy de la categoría · «Sin categoría» · el rótulo de cada fila de cuadre | total ↓ |

- Las `clave` de las vistas nuevas son **texto** y la cubeta sin dato es `sin`, nunca
  `null`. Las vistas de siempre (`cliente`, `forma_pago`, `usuario`) conservan las suyas.
- `dia`, `mes` y `hora` se calculan en PHP con la fecha del documento (`facturas.date`), sin
  funciones de fecha de MySQL. Los períodos sin ventas no aparecen (no se rellenan huecos).
  `hora` junta todos los días del rango en 24 cubetas (el perfil del día) más la cubeta `sin`.
- **Documentos sin hora.** Hay documentos que guardan solo la fecha, o sea `00:00:00`: las
  facturas simples digitadas en la app y cualquier cliente de la API que mande `date` sin
  hora (la emisión e-CF y el POS sellan la hora real). Van a la cubeta `sin`, no a `00`: si
  no, un tenant que emite facturas simples vería un pico falso a medianoche. Una venta real
  a las 00:00:00 en punto cae ahí también y se acepta. `dia` y `mes` no se ven afectados.
- **Reloj.** Antes del 2026-11-04 `facturas.date` se guardó en hora del hosting (1 h menos
  que en República Dominicana con el horario de verano de EE. UU., 2 h fuera de él; ver
  `src/ZonaHoraria.php`). Si el rango de una vista `hora` empieza antes del 2026-11-05,
  `advertencias` lo dice.

### Vistas por línea: `producto` y `categoria`

Estas dos no agrupan documentos sino las **líneas** de los documentos (`factura_items`): una
fila por producto del catálogo (`factura_items.product_id` → `products`) o por categoría
(`products.category_id` → `categories`). Fila: `{clave, etiqueta, cantidad, unidades, base,
itbis, total}`, más `sku` en `producto` (`null` en las filas de cuadre). Las `clave` son texto.

- `base` es el `subtotal` de la línea (ya neto del descuento), `itbis` su `itbis_amount` y
  `total` = base + ITBIS. Las líneas de una nota de crédito (E34) van en **negativo**, las de
  una nota de débito en positivo.
- `unidades` es la cantidad vendida (`factura_items.quantity`, con hasta tres decimales: 2.5
  kg) y también lleva el signo de la nota de crédito.
- `cantidad` cuenta **documentos distintos**: una factura con arroz y aceite cuenta en la fila
  de cada uno, así que esa columna no suma `totales.cantidad`.
- Los nombres son los **de hoy**, no los de la fecha de la venta: un producto que cambió de
  nombre o de categoría arrastra toda su historia al nombre y a la categoría nuevos.
  Dos productos con el mismo nombre siguen siendo dos filas (se agrupa por id). Los productos
  sin categoría van a `sin`, «Sin categoría».
- Los filtros acotan por el **documento** al que pertenece la línea (rango, cliente,
  vendedor, forma de pago, tipo y caja).

Para que la vista sume lo mismo que el detalle, lo que no es un producto del catálogo tiene
fila propia, igual en las dos vistas, y solo aparece si su monto no es cero:

| `clave` | `etiqueta` | Qué contiene |
|---|---|---|
| `libre` | Línea libre (sin producto) | líneas sin producto de ventas y notas de débito |
| `nc_sin_producto` | Notas de crédito sin producto | líneas sin producto de notas de crédito (el caso normal de una E34 emitida desde la app: una línea de texto libre) |
| `sin_lineas` | Documentos sin líneas guardadas | el total completo de los documentos que no tienen líneas (`base` = `total`, `itbis` 0, como en el detalle) |
| `ajustes` | Ajustes y otros cargos | por documento con líneas, `total − (Σ subtotal + Σ itbis_amount)`: redondeos y todo lo que `facturas.total` lleva y las líneas no |

`sin_lineas` y `ajustes` van con `unidades` 0 (`ajustes` también con `base` e `itbis` en 0).
Todas se ordenan por total como las demás filas.

**Invariante:** con cualquier combinación de filtros, Σ `base`, Σ `itbis` y Σ `total` de las
filas son los de `totales` y los del detalle con esos mismos filtros (el modelo lo prueba con
doce combinaciones en cada vista). `totales` sigue saliendo de los **documentos**, no de las
líneas, igual que en las demás vistas.

Una nota de crédito que lleva un producto del catálogo **resta unidades de ese producto**,
como el inventario la trata (una devolución). Una E34 de «corrección de monto» con un
producto de catálogo restaría unidades que no se devolvieron; el caso normal desde la app
(línea libre) cae en «Notas de crédito sin producto».

## Filtros

Cinco, todos opcionales, un solo valor cada uno, combinados con **Y** y válidos para
cualquier vista y cualquier formato.

- Se aplican **antes** de agrupar: el detalle, los grupos, los totales y las exportaciones
  los reflejan. `sin` selecciona los documentos que no tienen ese dato.
- Filtrar y agrupar por lo mismo es válido (`agrupar=cliente&cliente=12` da una fila).
- Un filtro vacío (`caja=`) se ignora.
- Un valor **mal formado** responde `400` con un texto en español; uno bien formado que no
  existe (`caja=99`) no es error: el reporte sale vacío.

| Filtro | Se rechaza con 400 si… | Mensaje |
|---|---|---|
| `cliente` | no es un entero positivo ni `sin` | El cliente del filtro no es válido. Elígelo de la lista. |
| `vendedor` | no es `pos:<id>`, `usr:<id>` ni `sin` | El vendedor del filtro no es válido. Elígelo de la lista. |
| `forma_pago` | no es `1` a `5` | La forma de pago del filtro no es válida. Elígela de la lista. |
| `tipo` | no es `E31`/`E32`/`E33`/`E34`/`E44`/`E45`/`E46`/`Simple` (`E41` tampoco) | El tipo de comprobante del filtro no es válido. Elígelo de la lista. |
| `caja` | no es un entero positivo ni `sin` | La caja del filtro no es válida. Elígela de la lista. |

Un arreglo (`cliente[]=1`) tampoco es un valor válido. El valor se normaliza (`012` → `12`,
`e31` → `E31`) y `data.filtros` devuelve la forma normalizada con su etiqueta: nombre del
cliente, de la caja o del vendedor («Cliente #id», «Caja #id», «Empleado #id», «Usuario #id»
si no se puede leer el nombre: rotular un filtro no puede tumbar el reporte).

## Quién vendió y dónde

De una venta se guarda esto:

| Dato | Venta del **POS** | Venta de la **app** |
|---|---|---|
| `facturas.user_id` | el administrador que habilitó el equipo | quien la digitó |
| `facturas.pos_empleado_id` | quien cobró | `NULL` |
| `facturas.turno_id` → `pos_turnos.caja_id` → `pos_cajas.nombre` | la caja del turno | `NULL` |

**Vendedor**, por documento:

1. Con `pos_empleado_id`: ese empleado. Si está ligado a un usuario
   (`pos_empleados.user_id`, migración 040) es **la misma persona que ese usuario**: clave
   `usr:<user_id>` y el nombre del usuario (el del master; si no aparece, el del empleado).
   Si no está ligado: clave `pos:<empleado>` y `pos_empleados.nombre` («Empleado #id» si la
   fila no existe).
2. Sin empleado y con `user_id`: clave `usr:<user_id>` y el nombre del usuario («Usuario #id»
   si no aparece).
3. Ninguno de los dos: clave `sin`, «Sin vendedor».

El `user_id` de una venta del POS **no cuenta** para el vendedor: es el administrador, no
quien vendió. Por eso `usuario` queda tal cual y `vendedor` es la vista que dice la verdad.

**Caja:** la del turno. Sin turno (toda venta de la app y las notas de crédito, que hoy se
emiten desde la app) cae en `sin`, «Sin caja (fuera del POS)».

El filtro y la agrupación usan **la misma regla**: la `clave` que devuelve una fila agrupada
es el valor del filtro. Con ese valor el filtro `vendedor` deja:

- `pos:<id>`: `pos_empleado_id = id` y el empleado sin usuario ligado.
- `usr:<id>`: sin empleado y `user_id = id`, **o** empleado ligado a ese usuario.
- `sin`: sin empleado y sin `user_id`.

## Qué cuenta como venta

| Documento | Entra | Signo |
|---|---|---|
| E31, E32, E44, E45, E46 | sí | suma |
| Facturas simples (`tipo_ecf IS NULL`) | sí | suma |
| E33 nota de débito | sí | suma |
| E34 nota de crédito | sí | **resta** |
| E41 compras, E43 gastos menores, E47 pagos al exterior | **no** | — |
| Cualquiera con estado `%RECHAZADO%` | **no** | — |
| Filas de la **app** en vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`) | **no** | — |
| Filas del **POS** en vuelo (`pos_idempotency_key` no nulo), incluidas las `sin_rango` | sí | suma |

E41/E43/E47 los genera el emisor por lo que **compra**, no por lo que vende;
incluirlos inflaría las ventas con gasto propio.

A diferencia del 607, aquí **sí** entran las facturas simples y las que están en
`ENVIADO` sin respuesta de la DGII: son ventas reales del negocio aunque el acuse
no haya llegado. El 607 exige `ACEPTADO` porque es una declaración fiscal.

Las filas de la **app** en vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`: guardadas antes
del envío y sin confirmación de la DGII) no entran: no se sabe si la DGII las tiene y el
usuario recibió un error. Entran cuando soporte las resuelve a un estado de la DGII.

Las del **POS** sí entran aunque sigan en vuelo: el recibo ya se imprimió y el dinero ya se
cobró. Eso incluye las ventas `sin_rango` (el rango autorizado se agotó) que esperan, días
si hace falta, a que se registre un rango nuevo. La misma regla aplica a las ventas del
dashboard (`GET /api/facturas/stats`). Si la DGII luego rechaza una venta del POS, sale del
reporte como cualquier rechazada.

También se aplica el filtro de ambiente (`AmbienteResolver::active()`), igual que
listados y stats: la data de certificación no puede contaminar los montos.

## Montos y totales

`facturas.total` manda — es el MontoTotal firmado. Las líneas
(`factura_items`) solo reparten ese total entre base e ITBIS, con un único
`LEFT JOIN` agregado (nada de una consulta por factura).

Una factura sin líneas guardadas no tiene desglose posible: todo el total va a
base, ITBIS queda en 0, y el reporte lo dice en `advertencias` en vez de fingir
un desglose que no tiene.

`totales` = `{cantidad, base, itbis, total, devoluciones, descuentos}`:

- `cantidad`: documentos, notas incluidas. `base`, `itbis` y `total` son **netos**: ventas
  más notas de débito menos notas de crédito.
- `devoluciones`: suma de los totales de las notas de crédito (E34), **en positivo**.
  Informativo: ya está restado dentro de `total`.
- `descuentos`: suma de `descuento_monto` de las líneas de los documentos que no son E34,
  **tal como lo muestra cada documento**. Informativo: ya está descontado de `base` y de
  `total`. Un documento sin líneas aporta 0, y una nota de crédito no «descuenta»: lo suyo
  ya va en `devoluciones`.
- Los dos nuevos respetan los filtros, como todo lo demás.

**`descuentos` mezcla bases de precios.** `descuento_monto` está en la base de precios del
documento: en las ventas del POS y en las facturas con precios con ITBIS incluido
(`EcfItemMapper::map(…, $preciosConItbis)`) **trae el ITBIS adentro**, mientras que
`subtotal` va siempre neto; en una factura con precios sin ITBIS no lo trae, y las facturas
simples no tienen ITBIS. Con qué modo se emitió un documento no es una columna (solo está en
el XML firmado), así que no se convierte a base: se suma tal cual y el pie de las
exportaciones lo dice.

**Advertencias** (`advertencias`): la de los documentos sin líneas guardadas y, en la vista
`hora` con un rango anterior al 2026-11-05, la del reloj.

## Agrupación

Se agrupa en PHP, no con un `GROUP BY` paralelo. El signo de las notas de crédito
y el arreglo de las facturas sin líneas ya se aplicaron al leer, así que agrupar
sobre esas filas garantiza que **el detalle y los agrupados siempre cuadran**: la suma
de `base`, `itbis` y `total` de las filas de cualquier vista es la de `totales` (se prueba
en cada vista). Un `GROUP BY` en SQL tendría que repetir esas reglas y podría divergir.

**La excepción son `producto` y `categoria`**, que agrupan líneas: llevar cada línea del
rango a PHP sería lo que el agregado evita, así que un `GROUP BY` sobre `factura_items`
—acotado con el mismo `WHERE` de los documentos, rango y filtros— devuelve una fila por
producto o por categoría. Esa consulta repite el signo de las notas de crédito, y por eso el
cuadre no se da por supuesto: lo que las líneas no pueden atribuir a un producto (los
documentos sin líneas y la diferencia entre el total de un documento y sus líneas) sale de la
pasada de documentos y va a las filas `sin_lineas` y `ajustes`. `totales` siempre sale de los
documentos.

Los clientes sin `client_id` (consumidor final) agrupan por nombre; si no, todos
caerían en el mismo saco.

## Nombres de usuario

En multi-tenant los usuarios viven en el **master**, así que no hay JOIN posible
con `facturas`: se traen aparte y se mapean en PHP (cacheado por instancia). Si el
master no responde, el reporte sale igual con `Usuario #<id>` — un reporte de
ventas no puede caerse porque falten los nombres.

## Rendimiento

El servidor es compartido y las vistas nuevas invitan a rangos largos (por mes, por día del
año). Cuatro cosas lo cuidan:

1. **El agregado de líneas va acotado al rango.** La tabla derivada de `factura_items` se
   une con `facturas` y solo suma las líneas de las facturas del rango pedido (el rango
   viaja dos veces entre los parámetros). Antes sumaba toda la tabla aunque se pidiera un
   día. Mismos documentos y mismos montos: se validó contra la demo (003), en solo lectura,
   comparando la consulta anterior con la nueva sobre un día, un mes y un año, sin filtros
   y con `caja`.
2. **Índice `facturas(date)`** (`idx_facturas_date`, migración de tenant **043**). El `EXPLAIN`
   de la consulta nueva lo usa en `facturas` y en el agregado de líneas. **No es una puerta
   de despliegue**: sin el índice el reporte funciona, solo más lento, y puede correrse
   antes o después de subir el código. A diferencia de la 027, la 028 y la 030. Importa más
   cuanto más largo es el rango: con el punto 3 cada mes es su propia lectura, y sin el índice
   cada una recorre `facturas` entera.
3. **Memoria: los documentos se leen mes a mes.** Las vistas distintas de `documento` suman cada
   fila en su grupo al leerla y no guardan la lista de documentos; pero el driver de MySQL
   trae completo el resultado de cada consulta antes de entregar la primera fila (y eso cuenta
   contra el `memory_limit`), así que sumar al leer no basta. Por eso leen los documentos con
   **una consulta por mes calendario**: las lecturas se pegan en la medianoche del día 1, sin
   hueco ni traslape y en el mismo orden (fecha, id) de una sola consulta, y en memoria vive el
   resultado de un mes, no el del rango. Un rango que cabe en un mes sigue siendo una consulta.
   `documento` conserva su lista y su única consulta, como siempre. El agregado de líneas de
   `producto` y `categoria` no se parte: ya devuelve una fila por producto o categoría.
4. **Una sola foto de la base.** Todas las lecturas de un reporte (los meses de documentos y,
   en `producto` y `categoria`, el agregado de líneas) corren dentro de **una transacción**.
   InnoDB, con su nivel por defecto (REPEATABLE READ), le da a todas los mismos datos: una venta
   que se emite a la mitad no entra en una lectura y falta en la otra, y las vistas siguen
   sumando lo mismo que el detalle, al centavo. Las lecturas no bloquean a quien está emitiendo.
   Si quien llama ya abrió una transacción, el modelo lee dentro de la suya; si el reporte
   falla a la mitad, deshace la que abrió. La garantía es de InnoDB en ese nivel (así está la
   demo: MySQL 8.0, `REPEATABLE-READ`, `facturas`, `factura_items`, `products` y `categories` en
   InnoDB); en un tenant con otro nivel (READ COMMITTED) o con otro motor las lecturas podrían ver
   ventas distintas y una vista dejaría de cuadrar con el detalle.

`producto` y `categoria` leen dos veces, una consulta después de la otra: los documentos de
siempre (totales, `sin_lineas` y `ajustes`) y el agregado de `factura_items` con el mismo
`WHERE` y el mismo índice por fecha. El agregado devuelve una fila por producto o categoría y
no una por línea: su tamaño lo manda el catálogo, no el volumen de ventas.

El detalle **no se pagina** (ya era así): sale entero, con el tope de 5 años. El detalle de
un año de un POS concurrido puede ser enorme; las vistas agrupadas no lo empeoran.

## Frontend

`src/features/reports/VentasView.tsx` (repo `fiscalo`), colgado de **Reportes › Ventas**. Está en
`main` desde el 2026-12-09 (`1bcf25e`). Cómo se arma, sus archivos y la lista de lo que hay que
mirar al desplegar están en `docs/reporte-ventas-frontend.md` de ese repositorio.

Consume este endpoint completo:

- Las **doce vistas**: cinco pestañas (detalle, cliente, vendedor, producto y categoría) y «Más ▾»
  con las otras siete (forma de pago, tipo de comprobante, caja, usuario, día, mes y hora).
- Los **cinco filtros** (`cliente`, `vendedor`, `forma_pago`, `tipo`, `caja`), de uno por filtro, en
  un panel «Filtrar» con chips bajo las fechas. Valen para todas las vistas y viajan igual en las
  descargas, así que el PDF y el Excel traen lo mismo que la pantalla. Cambiar de pestaña o de
  fechas no los quita. Las listas de cliente, vendedor y caja salen de las propias vistas agrupadas
  del rango (la `clave` de cada fila es el valor del filtro, y no piden permisos de otros módulos);
  las de forma de pago y tipo son las fijas de este API.
- Tocar una fila de las vistas cliente, vendedor, forma de pago, tipo o caja la aplica como filtro
  y salta al detalle. En cliente, una fila sin `clave` (consumidor final) aplica `cliente=sin`.
- Las tarjetas de totales: base, ITBIS, total, **devoluciones** y **descuentos**.
- `vendedor` y `caja` en el detalle (en lugar del usuario); `unidades` en `producto` y `categoria`, y
  `sku` solo en `producto`; las filas de cuadre (`libre`, `nc_sin_producto`, `sin_lineas`,
  `ajustes`) en tono tenue.
- Un gráfico de barras en `dia`, `mes` y `hora`, con 2 a 31 periodos y alguno con ventas.

La tabla se elige por el `agrupar` **de la respuesta**, no por el de la pestaña: al cambiar de
pestaña la respuesta anterior sigue en pantalla hasta que llega la nueva, y con la tabla de la
pestaña nueva saldrían filas de una vista bajo las columnas de otra. Al cambiar un filtro o una
fecha, lo de antes se deja ver y se atenúa mientras llega lo nuevo.

**Orden de despliegue:** primero este API, con las migraciones 030 y 040 en cada base de tenant;
después la pantalla. Con la pantalla antes, las pestañas nuevas reciben un 400 de un API viejo. De
la pantalla se probó su lógica pura (pruebas de Node), `typecheck` y `eslint`; el recorrido contra
el API nuevo es manual y está en la lista de `docs/reporte-ventas-frontend.md`.

El rango no puede quedar invertido: mover un extremo más allá del otro lo
arrastra, así que no hay estado de error que mostrar ni petición que el API vaya a
rechazar con un 400.

## Descargas

Dos formatos, y las dos salidas comparten la misma definición
(`src/Utils/ReporteVentasSalida.php`: columnas de cada vista, rótulos, encabezado de filtros,
líneas informativas, notas al pie, porcentaje y cuerpo del JSON) para que la pantalla, el
papel y la hoja de cálculo digan lo mismo, en el mismo orden. Esa clase no toca la base de
datos: recibe lo que devuelve el modelo. El archivo se llama
`ventas_<agrupar>_<desde>_a_<hasta>.<pdf|xlsx>`.

Lo que traen las vistas nuevas:

- **El detalle exportado muestra *Vendedor* donde mostraba *Usuario*.** En una venta del POS
  el usuario era el administrador que habilitó el equipo, no quien vendió. Solo cambia la
  columna impresa: el JSON del detalle sigue trayendo `usuario` (y gana `vendedor` y `caja`).
- **Vistas nuevas por documento** (`vendedor`, `caja`, `tipo`, `dia`, `mes`, `hora`): el mismo
  diseño vertical de las agrupadas (etiqueta, Docs., Base, ITBIS, Total, % total) con el
  rótulo de la vista («Ventas por vendedor», «Ventas por tipo de comprobante», «Ventas por
  día»…).
- **Vistas por línea** (`producto` y `categoria`): la misma hoja vertical con una columna
  **Unidades** antes de Docs. (a costa de la primera columna: Base, ITBIS, Total y % total no se
  mueven) y las cuatro filas de cuadre como cualquier otra fila. Las unidades salen con hasta
  tres decimales y sin ceros de más (`26.5`, `34`, `-2`) y son números en el Excel. La fila
  TOTAL deja **Unidades en blanco** (sumar kilos con piezas no dice nada) y cuenta cada
  documento una sola vez: la columna Docs. de las filas puede sumar más, porque una factura
  con varios productos cuenta en cada uno. La nota al pie nombra las cuatro filas de cuadre y
  avisa que producto y categoría son los de hoy.
- **Un reporte filtrado dice que lo está.** El encabezado lleva una línea como «Filtros:
  Vendedor Ana Pérez · Caja Caja 2» (en el orden cliente, vendedor, forma de pago, tipo,
  caja): un papel filtrado que parece el negocio entero es un error de lectura.
- **Dos líneas informativas bajo TOTAL**, en el PDF y en el Excel y en todas las vistas:
  «Devoluciones (ya restadas del total)» y «Descuentos (ya descontados)».
- **Nota al pie** de toda vista: qué entra y qué no, y que los descuentos se suman como los
  muestra cada documento (con el ITBIS adentro en el POS y en los precios con ITBIS incluido).
  La vista `hora` añade la regla del reloj y de la cubeta «Sin hora registrada».

**PDF** (`src/Utils/Pdf/ReporteVentasPdf.php`) — para imprimir o archivar. Lleva
el membrete del emisor (logo, razón social, RNC) porque es un documento que sale
de la empresa. El detalle va apaisado (diez columnas no caben a lo ancho de una
carta) y las agrupaciones en vertical. La banda de columnas se repite en cada
página: sin eso, un reporte de 300 líneas obliga a volver a la primera hoja para
saber qué columna es cuál. Los montos negativos (notas de crédito) salen en rojo.

**Excel** (`src/Utils/XlsxWriter.php`) — `.xlsx` nativo, no un CSV renombrado:
Excel lo abre sin avisos de formato, los montos son **números de verdad** (se
pueden sumar y filtrar) con formato `#,##0.00` (las unidades también son números, en
formato General), y el encabezado queda congelado al hacer scroll.

Ese escritor es propio y son ~250 líneas. No hay Composer, así que no hay
PhpSpreadsheet, y un `.xlsx` es un ZIP con unos cuantos XML dentro — mucho menos
que vendorizar una librería entera. **El ZIP se arma a mano en vez de con
`ZipArchive`**: esa extensión puede no estar en un hosting compartido y no hay
forma de comprobarlo desde fuera. zlib sí está (FPDF ya comprime los PDF con
`gzcompress`) y, si faltara, el archivo sale sin comprimir pero igual de válido.

Detalles de OOXML que Excel exige y que ya están resueltos ahí, no tocar:

- Los rellenos 0 y 1 de `styles.xml` tienen que ser `none` y `gray125`, en ese
  orden, aunque no se usen: si faltan, Excel considera el libro corrupto.
- Los caracteres de control ASCII (por debajo de 0x20, salvo tabulador, salto
  de linea y retorno) estan prohibidos en el XML; uno pegado desde otro sistema
  deja el archivo ilegible para Excel. Se limpian al escapar.
- El nombre de hoja se limita a 31 caracteres y se le quitan `\ / ? * [ ] :`.

## Despliegue

El código nuevo lee `pos_turnos`, `pos_cajas`, `pos_empleados` y las columnas POS de
`facturas` (migración **030**, que ya es puerta del write-ahead según `CLAUDE.md`) y
`pos_empleados.user_id` (migración **040**). **Las dos tienen que decir `APLICADA` en todas
las bases de tenant**, usen el POS o no, antes de subir el código: se comprueba con
`tools/verificar_migraciones_tenant.sql`. La 043 (el índice) no es puerta y puede correrse
cuando se quiera: ver [db/migrations/README.md](../../db/migrations/README.md).

Archivos de la entrega 1 (se suben enteros): `src/Models/ReporteVentasModel.php`,
`src/Controllers/reporteVentasController.php`, `src/Utils/ReporteVentasSalida.php` y
`src/Utils/Pdf/ReporteVentasPdf.php`.

Archivos de la entrega 2 (`producto` y `categoria`; **se suben juntos**): `src/Models/ReporteVentasModel.php`,
`src/Utils/ReporteVentasSalida.php` y `src/Utils/Pdf/ReporteVentasPdf.php`. No lleva migración
ni puerta nueva, y el controlador solo cambia un comentario. Subir el modelo sin
los otros dos deja `agrupar=producto&format=pdf` (y `xlsx`) en error 500: el modelo ya acepta
la vista y la salida todavía no la conoce.

## Pruebas

Sin MySQL local: SQLite en memoria y conexiones que solo graban el SQL.

- `tools/test_reporte_ventas_modelo.php`: vistas (también `producto` y `categoria`, con sus filas
  de cuadre y unidades decimales), identidad del vendedor y de la caja, cubetas de tiempo, los
  cinco filtros, totales, la regla de que toda vista suma lo mismo que el detalle con cualquier
  combinación de filtros y la forma del SQL (agregado acotado, orden de los parámetros). Un PDO
  que anota lo que se le pide fija que cada reporte abre una sola transacción con todas sus
  consultas dentro (y la deshace si falla, o usa la de quien llama), y que los documentos se leen
  un mes por consulta, empalmados sin hueco ni traslape; sobre cuatro meses con uno vacío los
  totales de cada vista son los del detalle. SQLite en memoria no muestra el aislamiento: eso lo
  pone InnoDB.
- `tools/test_reporte_ventas_salida.php`: columnas, rótulos, notas, cuerpo del JSON y los
  PDF y xlsx generados (se leen de vuelta: texto, posiciones, hoja de cálculo), con las
  unidades decimales, el rango vacío y los nombres con caracteres raros en todas las vistas.
- `tools/test_write_ahead_puro.php` (sección 10) fija el fragmento del `WHERE` y la lista de
  parámetros de la consulta de documentos.

Los tres corren en CI (`.github/workflows/express-api.yml`).

## Pendiente

- **Ver la pantalla de `fiscalo` contra este API:** su lógica tiene pruebas de Node, pero no se
  ha recorrido con el API nuevo. La lista de lo que hay que mirar (cada pestaña, los filtros, las
  descargas con la línea «Filtros: …», la vista de teléfono) está en su
  `docs/reporte-ventas-frontend.md`, sección «Antes de empujar».
- Un vendedor *elegido* en cada factura (distinto de quien digitó o cobró) exige decidir el
  modelo (catálogo propio de vendedores, o elegido entre los usuarios) y agregar
  `facturas.vendedor_id` + el selector en el formulario. El histórico no se puede rellenar:
  nunca se registró.
- Ventas por **medio de pago** (efectivo, tarjeta, transferencia): para el POS se puede sacar
  de `pos_caja_movimientos`; para la app no se guarda.
