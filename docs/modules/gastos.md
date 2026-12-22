# Módulo de Gastos

Gestiona los gastos de la empresa en dos categorías:

1. **Gastos Menores** — pagos del personal (peajes, suministros). Tipo `E43`.
2. **Facturas de Proveedores** — comprobantes emitidos por la empresa a proveedores (`E41`, `E47`) y comprobantes recibidos del proveedor: Crédito Fiscal (`E31`) y notas (`E33`, `E34`).

La empresa actúa como **emisor** para `E41/E43/E47` (el sistema genera la secuencia interna) y como **receptor** para `E31/E33/E34` (el usuario digita el NCF que entregó el proveedor; es un registro interno, **no se envía a la DGII**).

> **2026-09-14:** `E31` (Crédito Fiscal recibido) **vuelve a registrarse como compra**.
> Se había bloqueado el 2026-06-12 suponiendo que toda factura de crédito fiscal
> llega por la recepción e-CF, pero no todos los sistemas de los proveedores la
> envían. Se registra **sin mirar la recepción**: si la misma factura también llega
> por ahí, el 606 la declara una sola vez (gana la de recepción, que trae el XML
> firmado). `B01` sigue bloqueado (400); sus filas históricas se conservan y quedan
> fuera de `/stats`.

---

## Mapa de categorías y tipos

| categoria | tipo_gasto permitidos | NCF DGII | es_auto_emisión | NCF de dónde sale |
|---|---|---|---|---|
| `gastos_menores` | `E43` | 13 | **true** | secuencia interna (ncfModel) |
| `facturas_proveedores` | `E41` | 11 | **true** | secuencia interna (ncfModel) |
| `facturas_proveedores` | `E47` | 17 | **true** | secuencia interna (ncfModel) |
| `facturas_proveedores` | `E31` | 01 | false | lo digita el usuario (Crédito Fiscal recibido; `E31` + 10 dígitos) |
| `facturas_proveedores` | `E33` | 03 | false | lo digita el usuario (Nota de Débito recibida) |
| `facturas_proveedores` | `E34` | 04 | false | lo digita el usuario (Nota de Crédito recibida) |

Notas (E33/E34): el proveedor las emite contra una compra previa, por eso entran
como **recibidas** (el usuario digita el NCF). La Nota de Débito (03) y la Nota de
Crédito (04) existen también del lado de ingresos (`/api/facturas`); aquí se
registran cuando llegan **de un proveedor**.

`es_auto_emision` se **deriva** del `tipo_gasto` en el servidor (no se confía en el cliente):
tipos emitidos por la empresa = `E41, E43, E47`. El resto se considera recibido.

Combinación inválida → `400`. Ej:
`El tipo de comprobante E41 no se puede usar en gastos menores. Elige otro.`

---

## Endpoints

Base: `/api/gastos`. Todas las rutas requieren token vía `AuthMiddleware`
(`X-API-KEY: <token>` o `Authorization: Bearer <token>`).

| Método | Ruta | Acción |
|---|---|---|
| `GET` | `/api/gastos` | Lista paginada (`?page`, `?pageSize`, `?query`, `?categoria`) |
| `GET` | `/api/gastos/{id}` | Un gasto con sus líneas |
| `GET` | `/api/gastos?id={id}` | Igual que el anterior |
| `GET` | `/api/gastos/stats` | Estadísticas de gastos |
| `GET` | `/api/gastos/{id}/estado` | Consulta estado del e-CF en DGII (auto-emision) |
| `GET` | `/api/gastos/{id}/xml` | XML firmado del e-CF emitido |
| `POST` | `/api/gastos` | Crear un gasto (con `emitir: false` se guarda «Por emitir», sin enviarlo a la DGII) |
| `POST` | `/api/gastos/{id}/condicion` | Cambia contado o crédito de una compra (`tipo_pago`, `fecha_limite_pago?`, `metodo_pago?`) — ver [Cuentas](cuentas.md#condición-de-las-compras) |
| `POST` | `/api/gastos/{id}/emitir` | Envía a la DGII un gasto guardado «Por emitir» (sin cuerpo) — ver [Envío diferido](#envío-diferido-a-la-dgii) |
| `POST` | `/api/gastos/leer-factura` | Lee una factura de una foto o PDF con IA y devuelve los datos para rellenar la compra o, con el campo `perfil` = `gasto`, un gasto menor (no guarda nada) — ver [Lectura de factura por foto](#lectura-de-factura-por-foto-ia) |

Otros métodos → `405`.

### Parámetros de la lista
- `page` (default 1), `pageSize` (default 10)
- `query` — busca en `ncf`, `rnc_proveedor`, `nombre_proveedor`, `tipo_gasto`
- `categoria` — filtra por `gastos_menores` o `facturas_proveedores`

La lista también filtra por **ambiente activo** (`DGII_ECF_ENVIRONMENT`), igual que el resto de endpoints e-CF.

---

## Cuerpo del POST

### Campos
| Campo | Requerido | Notas |
|---|---|---|
| `categoria` | sí | `gastos_menores` \| `facturas_proveedores` |
| `tipo_gasto` | sí | debe estar permitido para la categoría |
| `tipo_bienes_servicios` | sí | **Tipo de Costos y Gastos** DGII (`'01'`..`'11'`). Cadena de 2 dígitos, no número. Se declara en el campo 3 del 606. Catálogo: `GET /api/tipos-bienes-servicios` |
| `rnc_proveedor` | sí | RNC/Cédula. En Compras (11/E41) = proveedor informal |
| `nombre_proveedor` | sí | |
| `ncf` | solo si recibido (E31/E33/E34) | el que entregó el proveedor; se guarda en mayúsculas. `E31` debe ser `E31` + 10 dígitos (400 si no). En auto-emisión se ignora y se genera |
| `items[]` | sí (≥1) | líneas del gasto |
| `fecha` | no | default: hoy (`Y-m-d`) |
| `tipo_pago` | no | `1` contado (default) o `2` crédito; solo compras (no E34 ni gastos menores). A crédito, la E41/E47 sale con `TipoPago = 2` y la compra aparece en [Por pagar](cuentas.md) |
| `fecha_limite_pago` | no | solo a crédito; default: `fecha` + 30, no puede ser anterior a `fecha` |
| `metodo_pago` | no | cómo se pagó a contado: `efectivo` \| `transferencia` \| `cheque` \| `tarjeta` (otro → 422). Vale también en los gastos menores; a crédito y en una E34 se ignora. No viaja en el e-CF. Sale en [Pagos](cuentas.md) |
| `subtotal` | no | default: suma de `subtotal` de los items |
| `itbis` | no | default: suma de `itbis_amount` de los items |
| `total` | no | default: `subtotal + itbis` |
| `user_id` | no | default: el del token |
| `emitir` | no | **Solo cuenta en E41/E43/E47** (en E31/E33/E34 se ignora). `true` (default) envía a la DGII como siempre; `false` lo guarda «Por emitir» (`PENDIENTE_EMISION`, `ncf` nulo) sin llamar a la DGII ni gastar número, y **sin `aviso`**. Se entienden `true`/`false`, `1`/`0` y `"true"`/`"false"`/`"1"`/`"0"`; otra cosa → **422**. Ver [Envío diferido](#envío-diferido-a-la-dgii) |

### Línea (item)
| Campo | Requerido | Notas |
|---|---|---|
| `description` | sí | (también acepta `descripcion`) |
| `amount` | sí | precio unitario (también `precio_unitario`) |
| `quantity` | no | default 1 (también `cantidad`). Mayor que 0; **hasta 2 decimales** en lo que se emite a la DGII (E41/E43/E47: `CantidadItem` admite 2) y hasta 3 en lo recibido (E31/E33/E34). Entera si la `unidad_medida` de la línea no admite fracciones (`permite_decimales = 0`). Si no, **422** antes de reservar el e-NCF (p. ej. `"Línea 2: la cantidad admite hasta 2 decimales."`) |
| `unidad_medida` | no | código DGII (id de `GET /api/unidades-medida`), default `43` |
| `subtotal` | no | default `amount * quantity` (con `amount` a 4 decimales y `quantity` a 3, lo que guarda la base) |
| `itbis_amount` | no | default 0 |
| `indicador_bien_servicio` | no | `1` = Bien, `2` = Servicio (default `2`). En el 606 separa bienes (campo 9) de servicios (campo 8) |
| `product_id` | no | producto del catálogo. En compras mueve inventario — ver [Inventario](#inventario) |

---

## Ejemplos

### 1. Gasto Menor (E43 — auto-emisión)
La empresa emite, el sistema genera la secuencia. **No** se manda `ncf`.

```http
POST /api/gastos
X-API-KEY: <tu-token>
Content-Type: application/json

{
  "categoria": "gastos_menores",
  "tipo_gasto": "E43",
  "tipo_bienes_servicios": "02",
  "rnc_proveedor": "00112345678",
  "nombre_proveedor": "Juan Perez (peajes)",
  "fecha": "2026-06-03",
  "items": [
    { "description": "Peaje Las Americas", "amount": 60, "quantity": 2 },
    { "description": "Suministros oficina", "amount": 350, "quantity": 1 }
  ]
}
```
Total calculado = 470.

### 2. Nota de Crédito de Proveedor (E34 — recibida)

Nota recibida del proveedor. **Sí** se manda el `ncf` del proveedor.

```http
POST /api/gastos
X-API-KEY: <tu-token>
Content-Type: application/json

{
  "categoria": "facturas_proveedores",
  "tipo_gasto": "E34",
  "ncf": "E340000000045",
  "rnc_proveedor": "131880681",
  "nombre_proveedor": "Suplidora XYZ SRL",
  "fecha": "2026-06-03",
  "items": [
    { "description": "Devolucion materiales", "amount": 1000, "quantity": 1, "itbis_amount": 180 }
  ]
}
```
subtotal = 1000, itbis = 180, total = 1180.

### curl
```bash
# Gasto menor
curl -X POST http://localhost/api/gastos \
  -H "X-API-KEY: TU_TOKEN" -H "Content-Type: application/json" \
  -d '{"categoria":"gastos_menores","tipo_gasto":"E43","tipo_bienes_servicios":"02","rnc_proveedor":"00112345678","nombre_proveedor":"Juan Perez","items":[{"description":"Peaje","amount":60,"quantity":2}]}'

# Nota de credito de proveedor (recibida)
curl -X POST http://localhost/api/gastos \
  -H "X-API-KEY: TU_TOKEN" -H "Content-Type: application/json" \
  -d '{"categoria":"facturas_proveedores","tipo_gasto":"E34","ncf":"E340000000045","rnc_proveedor":"131880681","nombre_proveedor":"Suplidora XYZ","items":[{"description":"Devolucion","amount":1000,"quantity":1,"itbis_amount":180}]}'
```

---

## Inventario

Las líneas con `product_id` mueven existencias **al registrar** (requiere la migración
`db/migrations/024_add_gasto_items_product_id.sql`). Lo hace el controlador después de
guardar, con `inventoryModel::registrarCompra`:

| Tipo | Efecto | `tipo_movimiento` |
|---|---|---|
| `E31`, `E41`, `E47` | entra (+) | `COMPRA` |
| `E34` | sale (−): devolución al proveedor | `DEVOLUCION` |
| `E33`, `E43` | no mueve | — |

- Solo líneas de productos tipo **bien** según el catálogo: un servicio no tiene existencias.
- Se valoriza al `amount` de la línea (costo real de compra), que alimenta el costo promedio
  de *Valor de inventario*. `products.costo` **no** se modifica.
- Una compra que nace en `ERROR` o `RECHAZADO` no mueve inventario. Un rechazo posterior
  (vía `/estado`) no revierte el movimiento: se corrige con un ajuste, igual que en facturas.
- Nunca tumba el registro: si el inventario falla, la compra queda guardada y el error va al log.
- Una `E34` que solo es un descuento (sin devolver mercancía) se registra con líneas **sin**
  producto.
- La cantidad entra con sus decimales (hasta 3; `products.stock` es DECIMAL(12,3) desde la
  migración 025).

## Emisión a DGII (auto-emision)

Los gastos que **emite la empresa** (E41/E43/E47) se envían a la DGII como e-CF real,
reusando el mismo pipeline de facturas (`ECFEmissionService`: build XML → firmar →
token → enviar). Los **recibidos** (E31/E33/E34) solo se registran — ya los
emitió el proveedor.

### Guard de seguridad — `DGII_ECF_EMISSION_ENABLED`
La emisión real solo corre si la variable de entorno `DGII_ECF_EMISSION_ENABLED=true`.

- **`false` / ausente (default)**: los auto-emision se guardan como
  `estado_dgii = PENDIENTE_EMISION`, **sin llamar a DGII ni consumir secuencia**. La
  respuesta incluye un `aviso`. Protege el ambiente de producción `ecf`.
- **`true`**: emite de verdad (probar primero en `testecf`/`certecf`).

### Estados (`estado_dgii`)
`REGISTRADO` (recibido) · `PENDIENTE_EMISION` (guard apagado, o «Por emitir» a pedido con `emitir: false`) · `ENVIADO` ·
`ACEPTADO` · `ACEPTADO_CONDICIONAL` · `RECHAZADO` · `EN_PROCESO` · `NO_ENCONTRADO` ·
`ERROR` (falló la emisión; se guarda igual para trazabilidad; también marca un envío diferido en curso o dudoso, ver
[Envío diferido](#envío-diferido-a-la-dgii)). La respuesta `201` trae un
`aviso` en español llano para el usuario (el caso que él puede resolver, como el rango
e-NCF agotado, o un texto genérico); el detalle técnico queda en `respuesta_dgii` y en el log.

### Consultar estado / XML
```
GET /api/gastos/{id}/estado   -> consulta DGII por track_id + NCF, actualiza el registro
GET /api/gastos/{id}/xml      -> XML firmado (Content-Type: application/xml)
```

### Mapeo gasto → e-CF
`rnc_proveedor`→`comprador.rnc`, `nombre_proveedor`→`comprador.razon_social`.
E43 (Gastos Menores) se emite **sin comprador** y `rnc_proveedor` es opcional.
El ITBIS por línea se calcula del `indicador_facturacion` (1=18%, 2=16%, 3/4=0) si
no se envía `itbis_amount`.
`CantidadItem` y `PrecioUnitarioItem` salen de la misma normalización que las facturas
(`EcfItemMapper::normalizarCantidadPrecio`: cantidad a 2 decimales, precio a 4), así que el
XML firma exactamente lo que se guardó en `gasto_items`.

## Envío diferido a la DGII

Un comprobante de los que **emite la empresa** (`E41`/`E43`/`E47`) puede registrarse **sin enviarlo** y enviarse
después con un botón: es el interruptor «Emitir a la DGII» de la página de registro (spec:
[`specs/compras-gastos-pagina.md`](../specs/compras-gastos-pagina.md)). Un e-NCF gastado en la DGII no se deshace, así
que el envío está pensado para que **dos clics den un solo envío** y para que **lo dudoso nunca se reenvíe a ciegas**.

### Registrar sin enviar — `emitir: false`
`POST /api/gastos` acepta `emitir` (booleano, `true` por defecto). **Solo cuenta en E41/E43/E47**: en E31/E33/E34 se
ignora. Con `false` el gasto se guarda con `estado_dgii = PENDIENTE_EMISION` y `ncf` nulo, **sin llamar a la DGII, sin
gastar número y sin exigir rango**, y la respuesta es `201` **sin** `aviso` (no es un fallo). Es lo que ya hacía el guard
apagado, pero por documento. Se entienden `true`/`false`, `1`/`0` y los textos `"true"`/`"false"`/`"1"`/`"0"` (sin
importar mayúsculas ni espacios); cualquier otra cosa (`"no"`, `""`, `2`, `[]`) es `422`: jamás se toma como «enviar de
todos modos». La bitácora lo registra como `CREATE` («Gasto registrado sin enviar a la DGII»), no como `EMIT`.

### Enviar — `POST /api/gastos/{id}/emitir`
Sin cuerpo. Responde `200` con el gasto actualizado o uno de estos errores (el cuerpo es `{ "status": false, "error": "<texto llano>" }`):

| Situación | Respuesta | Estado del gasto |
|---|---|---|
| No existe | `404` | — |
| Recibido (E31/E33/E34) | `409`, «lo emitió el proveedor» | sin cambio |
| No está «Por emitir» (ya enviado, `ERROR`…) o ya tiene número | `409` | sin cambio |
| Se guardó en otro ambiente que el activo | `409` | sin cambio |
| Envío apagado en el servidor (`DGII_ECF_EMISSION_ENABLED`) | `409`, texto llano | sin cambio |
| Otro envío del mismo gasto en curso (o ya terminado) | `409` | — |
| Falla antes de llegar a la DGII (`EcfUsuarioException`: rango agotado, emisor sin configurar) | `422`, texto llano | sigue «Por emitir» |
| Falla dudosa (red, DGII, servidor; o enviado pero no se pudo guardar). También la que falló **antes de salir** por algo que no es `EcfUsuarioException` (el login de la DGII caído, la firma): hoy no se distingue y se trata igual | `502`, «no lo envíes de nuevo: avisa a soporte» | **`ERROR`** (ver «Conciliar un comprobante en `ERROR`») |
| Enviado: la DGII contestó | `200` con el gasto (`ncf`, `track_id`, estado de la DGII). **Su `estado_dgii` es lo que contestó la DGII y puede ser `RECHAZADO` o `ERROR` (sin veredicto)**: el e-NCF ya está gastado y ya no se reenvía; el front avisa según ese estado | el que devuelve la DGII |

Los textos no nombran campos, tablas ni variables; el detalle técnico va a `respuesta_dgii`, a la bitácora y al `error_log`.

**Cómo se evita el doble envío** (`GastoEnvioDiferido`, `src/Utils/Gastos/`):

1. Lee el gasto con sus líneas y le pregunta a `GastoEnvioReglas` si puede enviarse (las negativas de la tabla).
2. Lee el reloj **una sola vez** (hora RD): de ahí salen el día del envío y la marca del reclamo.
3. **Reclama** con un `UPDATE` atómico y **sin transacción abierta**, para que lo vea cualquier otro proceso antes de
   llamar a la DGII: `UPDATE gastos SET estado_dgii = 'ERROR', respuesta_dgii = <marca> WHERE id = ? AND estado_dgii =
   'PENDIENTE_EMISION' AND ncf IS NULL`. Cero filas = otro envío lo tomó → `409` y la DGII no se llama dos veces.
   `ERROR` es a propósito el estado del envío en curso: si el proceso muere a mitad, el gasto queda marcado «no lo
   reenvíes a ciegas» y se concilia a mano (no hay un estado nuevo que toque el 606, las estadísticas ni las etiquetas).
4. Llama al emisor (`gastoModel::emitirGastoGuardado`, que reusa `ECFEmissionService` con la fecha del envío).
5. **Cierra.** Éxito: en una transacción archiva el gasto `RECHAZADO`/`NO_ENCONTRADO` que tuviera el mismo proveedor y
   número (`<estado>_ARCHIVADO`, como al registrar) y escribe `ncf`, `track_id`, `estado_dgii` (el de la DGII, o
   `ENVIADO` si no trae), `codigo_seguridad`, `fecha_emision_dgii`, `xml_firmado`, `respuesta_dgii` y `fecha`, **solo si**
   la fila sigue en `ERROR` con la marca de este envío. Falla que no llegó a la DGII: vuelve a `PENDIENTE_EMISION`
   (también solo si sigue con la marca). Falla dudosa: queda en `ERROR` con el texto técnico en `respuesta_dgii`.

**Fecha.** La `FechaEmision` del e-CF es el **día del envío** y `gastos.fecha` pasa a ese día, para que el 606 declare la
fecha del comprobante que la DGII conoce. Como el reloj se lee una vez, si la DGII responde pasada la medianoche las dos
fechas siguen siendo el día en que se pulsó enviar. El e-NCF también se asigna al enviar.

**Inventario.** Ya se movió al registrar el gasto (como siempre con «Por emitir»); enviar no lo toca. Si el envío termina
`RECHAZADO` o `ERROR`, el movimiento **no se revierte** (igual que un rechazo posterior, ver «Inventario»): como esa fila
ya no se puede reenviar, quien registre la compra otra vez sumará las existencias dos veces; se corrige con un ajuste.
Revertir al rechazar o mover el inventario al enviar (como en facturas) es una decisión de producto pendiente.

**Bitácora.** `audit_logs`, módulo `gastos`, acción `EMIT`, con el id del gasto, cuando se envió o cuando el emisor llegó
a correr. `success = 0` cuando falló (con el detalle técnico) y también cuando el envío se hizo pero la DGII respondió
`RECHAZADO` o sin veredicto (`ERROR`): la descripción dice «…pero la DGII respondió <estado>» y `error_message` lo repite.
Un `404` o un `409` no dejan evento.

**606.** `Reporte606Model::fetchGastos` no incluye `PENDIENTE_EMISION` (sin e-NCF no hay comprobante que declarar); `ERROR`
sí entra, con la advertencia «comprobante sin NCF», que es el aviso para conciliar. Ver
[Reportes 606 y 607](../api/reportes-606-607.md).

**Sin migración.** `PENDIENTE_EMISION` y `ERROR` ya son valores de `estado_dgii` (`VARCHAR(40)`, migración 028).

**RBAC.** La ruta cuelga del segmento `gastos`, ya mapeado al módulo `gastos` en `config/permissions.php`: quien puede
registrar un gasto puede enviarlo.

### Bandera de capacidad — `gastos_envio_diferido`
`GET /api/branding` devuelve `gastos_envio_diferido: true` (capacidad del código, no del tenant; mismo patrón que
`cotizacion_descuento`). El front solo ofrece el interruptor «Emitir a la DGII» y el botón «Enviar a la DGII» si la lee
en `true`: una API anterior ignoraría `emitir: false` y enviaría a la DGII un comprobante que la persona quiso dejar sin
enviar. Por eso la API se sube **antes** que el front.

### Subir a mano: orden, comprobación y reversa
El servidor no tiene SSH y los archivos se suben a mano, y el orden importa: una API a medias **ignora `emitir: false` y
envía a la DGII** un comprobante que la persona pidió dejar sin enviar (el formulario lo avisa si pasa, pero ya no se deshace).

1. **Antes de subir**, contar en la base de cada tenant los «Por emitir» que ya existen (el guard apagado los dejaba así):
   `SELECT COUNT(*) FROM gastos WHERE estado_dgii = 'PENDIENTE_EMISION' AND tipo_gasto IN ('E41','E43','E47');`. Con esta
   función **dejan de salir en el 606** y reciben el botón verde (al enviarse, `fecha` pasa a ser el día del envío): si hay,
   avisar a contabilidad.
2. **Orden de subida:** (a) `src/Utils/Gastos/GastoEnvioReglas.php` y `GastoEnvioDiferido.php` (`gastoModel.php` carga el
   primero arriba: si faltara, caería todo `/api/gastos`); (b) `src/Models/gastoModel.php`,
   `src/Controllers/gastosController.php` y `src/Models/Reporte606Model.php`; (c) **al final**
   `src/Controllers/brandingController.php`, que enciende la bandera.
3. **Comprobar:** `GET /api/branding` trae `gastos_envio_diferido: true`.
4. **Reversa, al revés:** primero se quita la bandera (se vuelve `brandingController.php`) y solo después el resto. Las
   pestañas abiertas guardan la bandera hasta recargar (`staleTime: Infinity`): tras una reversa, pedir que recarguen.
5. El front (Vercel) puede subir antes o después: sin la bandera no ofrece interruptor ni botón y se comporta como antes.

### Conciliar un comprobante en `ERROR` (soporte)
Un envío diferido que falla de forma dudosa deja el gasto en `ERROR` y **no vuelve solo a «Por emitir»**. Eso incluye una
falla que seguro no salió hacia la DGII pero que no es una `EcfUsuarioException` (el login de la DGII, intermitente: mirar
`audit_logs`, módulo `dgii-auth`; o un fallo de firma): `ECFEmissionService` devuelve el número a la secuencia (el
`error_log` dice `[ECF] fallo antes de enviar a DGII (...): e-NCF … devuelto a la secuencia`), pero el gasto queda en `ERROR`.
Para resolver una fila, en la base de ese tenant y **después de comprobar** en el `error_log` y en el portal de la DGII qué
pasó con ese envío:

- **No salió nada** (el log dice «devuelto a la secuencia» y el portal no tiene el comprobante): se libera para que se
  envíe con el botón.
  ```sql
  UPDATE gastos SET estado_dgii = 'PENDIENTE_EMISION', respuesta_dgii = NULL
  WHERE id = <id> AND estado_dgii = 'ERROR' AND ncf IS NULL;
  ```
- **Sí salió** (el portal lo tiene, o el log dice `emitido pero NO guardado: ncf=… track_id=…`): se cierra a mano con lo
  que dice la DGII.
  ```sql
  UPDATE gastos SET ncf = '<e-NCF>', track_id = '<track id>', estado_dgii = '<estado de la DGII>', fecha = '<día del envío>'
  WHERE id = <id> AND estado_dgii = 'ERROR' AND ncf IS NULL;
  ```

Jamás se libera una fila sin confirmar antes que el comprobante no está en la DGII: un segundo envío gasta otro e-NCF y no
se deshace. Mejora pendiente (decisión de producto, toca `ECFEmissionService`): que el servicio diga si el envío llegó a
salir, para devolver sola a «Por emitir» la falla que seguro no salió y guardar el e-NCF gastado en la fila cuando sí salió.

### Límite conocido: «emitido pero no guardado»
Si la DGII recibió el comprobante pero el cierre no se pudo guardar (el e-NCF choca con otro gasto vivo del mismo
proveedor, la fila la tocó otro proceso o falló la base), la respuesta es `502` con el número a la vista («se envió a la
DGII, pero no se pudo guardar… avisa a soporte con el número»), el gasto queda en `ERROR` con la marca y el `error_log`
dice `[ECF GASTO] emitido pero NO guardado: ncf=… track_id=… detalle=…`. **El e-NCF y el `track_id` solo quedan en ese
log**, no en la fila: hay que conciliarlo a mano contra la DGII antes de tocar nada.

## Lectura de factura por foto (IA)

`POST /api/gastos/leer-factura` lee la **foto o el PDF de una factura de proveedor** con IA y devuelve
los datos para **rellenar** el formulario de compra. **No guarda nada**: la persona revisa y registra la compra como siempre
(`POST /api/gastos`). Los permisos son los del módulo `gastos`: quien puede registrar compras puede leer facturas, y no hay
mapeo nuevo en `config/permissions.php`. La lectura la hace una **cadena de proveedores de IA** que se configura en el
servidor (`IA_PROVEEDORES`): se prueba el primero y, si falla, el siguiente; quien sube la factura no ve cuál la leyó. Guía
de operación (proveedores, llaves, tope, piloto, costo, privacidad, despliegue):
[integrations/ia-proveedores.md](../integrations/ia-proveedores.md). Diseño y decisiones:
[specs/lectura-factura-foto.md](../specs/lectura-factura-foto.md) (la lectura),
[specs/ia-varios-proveedores.md](../specs/ia-varios-proveedores.md) (la cadena) y
[specs/lectura-factura-gastos.md](../specs/lectura-factura-gastos.md) (el perfil `gasto`).

La misma ruta sirve a dos formularios con el campo opcional `perfil`: **`compra`** (por defecto: lo de siempre, para el formulario de
compra) y **`gasto`** (el de «Registrar gasto»): ver [El perfil `gasto`](#el-perfil-gasto).

### Pedido

`multipart/form-data` con el campo `archivo` (JPG, PNG, WebP o PDF) y, si se quiere, el campo de texto `perfil` (ver [El perfil `gasto`](#el-perfil-gasto)). El tipo se decide por el **contenido** del
archivo, no por la extensión ni por lo que declare el navegador. Máximo **3 MB** (menos, si `upload_max_filesize` o
`post_max_size` del servidor son menores). Hay un **tope de lecturas por empresa y mes** (`IA_LECTURAS_MES_MAX`, 100 por
defecto) y un piloto por lista de empresas (`IA_LECTURA_EMPRESAS`). Una lectura espera a los proveedores de IA, todos juntos, hasta 45 segundos.

### Respuestas

| HTTP | Cuándo | Texto (`error`) |
|---|---|---|
| 200 | Se leyó | `data`: ver [abajo](#respuesta-200) |
| 400 | Sin archivo, o vacío | Elige una foto o un PDF de la factura. |
| 400 | El campo `perfil` no es `compra` ni `gasto` (vacío, con otras mayúsculas, un arreglo u otro valor) | No se reconoce el tipo de lectura. |
| 403 | La empresa está fuera del piloto | Esta función no está activada para tu empresa. |
| 413 | El archivo pasa el tope de bytes | El archivo pesa demasiado (máximo N MB). |
| 422 | Un tipo que no se lee | Solo se leen fotos (JPG, PNG o WebP) y PDF. |
| 422 | Un PDF y ningún proveedor con llaves lo lee | Por ahora solo se leen fotos (JPG, PNG o WebP). Sube una foto de la factura. |
| 422 | El modelo dice que no es un comprobante fiscal | No parece una factura con comprobante fiscal. {motivo} |
| 429 | Sin lecturas este mes | Se acabaron las lecturas por foto de este mes (N). Registra la compra a mano. |
| 502 | Un proveedor respondió pero no se pudo leer (negativa del modelo, `max_tokens` o JSON ilegible) | No pude leer este documento. Prueba con una foto más clara o regístralo a mano. |
| 503 | La lectura no pudo hacerse: sin proveedores, sin empresa, sin contador o ningún proveedor respondió | La lectura por foto no está disponible ahora. Registra la compra a mano. |

Los textos son llanos y los ve la persona tal cual; el detalle técnico va a la bitácora y al `error_log`, sin el archivo
ni lo que leyó el modelo. Un `{motivo}` lo escribió el modelo: se limpia y se acota antes de salir.

El cupo del mes se **reserva** antes de llamar a un proveedor. Si **ningún proveedor respondió** (el 503) el cupo se devuelve;
si **alguno respondió** aunque no se pudiera leer (el 502), o si leyó y dijo que no era un comprobante (el 422), la lectura
queda gastada: el costo ya se pagó. Los rechazos que se deciden antes de reservar (400, 403, 413, los 422 de tipo y de «solo
fotos», y el 429) no gastan cupo ni dejan fila en la bitácora.

### Respuesta 200

```json
{ "status": true, "data": {
  "tipo_comprobante": "E31",
  "moneda": "DOP",
  "nombre_proveedor": "Acme Comercial S.R.L.",
  "campos": {
    "rnc_proveedor": { "valor": "131234567", "confianza": "alta",  "valido": true },
    "ncf":           { "valor": "E310000000123", "confianza": "alta",  "valido": true },
    "fecha":         { "valor": null, "posible": "2026-12-10", "confianza": "baja", "valido": true },
    "total":         { "valor": 1180.00, "confianza": "alta",  "valido": true },
    "itbis":         { "valor": 180.00, "confianza": "media", "valido": true },
    "bien_servicio": { "valor": null, "confianza": "baja", "valido": false, "motivo": "No se pudo leer." }
  },
  "cuadre": { "estado": "cuadra", "subtotal": 1000.00, "otros_cargos": 0, "diferencia": 0.00 },
  "avisos": [],
  "uso": { "limite": 100, "restantes": 87 } } }
```

- `valido` dice si el valor pasó las reglas de validación (RNC, e-NCF, fecha, rango del monto); `confianza` (`alta`,
  `media` o `baja`) es la que declara el modelo. Con confianza `baja` el valor sale como `posible` y `valor` queda en
  `null`: es una sugerencia, no un dato para rellenar solo.
- `cuadre.estado` dice si las cifras se pudieron comparar: `cuadra` o `no_cuadra` (subtotal + ITBIS + otros cargos contra el
  total); `sin_subtotal` (no hay con qué comprobarlas: la factura no imprime un subtotal, o el total o el ITBIS no se
  leyeron); y `cifra_invalida` (el total, o el ITBIS frente a un total válido, se leyeron pero no pasan las reglas: un ITBIS
  mayor que el posible, un total en cero, una moneda que no es el peso). Con `cifra_invalida` no hay cuadre y el front no
  rellena ninguno de los dos montos: una cifra imposible deja en duda a la otra, y un ITBIS en blanco vale 0 en el 606.
- `avisos` son textos para la persona (por ejemplo, una factura en moneda extranjera).
- `uso` son las lecturas que quedan este mes para la empresa.
- **El servidor da los hechos; qué se rellena lo decide el front.** Lo que el modelo escriba fuera de este contrato, o el texto
  de una imagen que pida hacer otra cosa, no llega a la respuesta ni cambia las reglas.

### El perfil `gasto`

El campo `perfil` dice para qué formulario se lee: **`compra`** (por defecto; sin el campo todo es lo de arriba) o **`gasto`**, el de
«Registrar gasto» (gasto menor, E43). Con `gasto` se lee un ticket, un recibo o una factura **sin exigir NCF ni fecha** (el e-NCF lo
asigna el sistema y la fecha la pone el servidor al registrar): se pide el proveedor (nombre y RNC, si lo trae), el total, el ITBIS,
si es un bien o un servicio y un concepto corto. Cualquier otro valor (vacío, con otras mayúsculas, un arreglo) da el **400** de la
tabla de arriba, y se decide **antes** de todo lo demás: no gasta cupo ni llama a ningún proveedor.

Es **la misma función**, no una paralela: **un solo cupo** del mes para compras y gastos (una lectura de compra y otra de gasto dejan
el contador en 2), las mismas llaves, el mismo piloto, la misma cadena de proveedores y los mismos rechazos de archivo. Solo cambian lo que se le
pide al modelo y tres textos, que se leen mejor con «gasto»:

| HTTP | Cuándo | Texto (`error`) con `perfil=gasto` |
|---|---|---|
| 422 | El modelo dice que no es un documento de compra | No parece una factura, un ticket ni un recibo. {motivo} |
| 429 | Sin lecturas este mes | Se acabaron las lecturas por foto de este mes (N). Registra el gasto a mano. |
| 503 | La lectura no pudo hacerse | La lectura por foto no está disponible ahora. Registra el gasto a mano. |

Respuesta `200` (no lleva `ncf`, `fecha` ni `tipo_comprobante`; la de compras no cambia y no lleva `perfil`):

```json
{ "status": true, "data": {
  "perfil": "gasto",
  "moneda": "DOP",
  "nombre_proveedor": "Ferretería Ejemplo SRL",
  "concepto": "Materiales de ferretería",
  "itbis_impreso": true,
  "campos": {
    "rnc_proveedor": { "valor": "131234567", "confianza": "alta",  "valido": true },
    "total":         { "valor": 4879.30, "confianza": "alta",  "valido": true },
    "itbis":         { "valor": 744.30,  "confianza": "alta",  "valido": true },
    "bien_servicio": { "valor": 1, "confianza": "media", "valido": true }
  },
  "cuadre": { "estado": "cuadra", "subtotal": 4135.00, "otros_cargos": 0, "diferencia": 0.00 },
  "avisos": [],
  "uso": { "limite": 100, "restantes": 87 } } }
```

- `itbis_impreso` dice si el papel **imprime** ITBIS (un peaje o un parqueo no). Con `false`, `campos.itbis` sale como un dato no
  leído y el cuadre cuenta el ITBIS como 0: no es una falta.
- `concepto` es una línea corta (hasta 80 caracteres), limpia de caracteres de control; `nombre_proveedor` es solo referencia, igual
  que en compras. El resto de `campos` es como en compras: `valido`, `confianza` y, con confianza `baja`, `posible`.
- **El ITBIS impreso no se separa.** El E43 solo lleva monto exento y total, no ITBIS: el front pone el **total completo como
  importe y el ITBIS en 0**, aunque el papel imprima ITBIS, y lo avisa. El servidor lo lee y lo valida de todos modos (`itbis` y
  `cuadre`) para saber si el total es de fiar: el front solo rellena el importe cuando el total es usable y las cifras cuadran.
- **Límites conocidos.** Un mismo ticket subido dos veces da dos gastos (el E43 no tiene NCF del proveedor y no hay cómo detectar el
  duplicado); la fecha la pone el servidor al registrar, así que un ticket de la semana pasada se registra con la fecha de hoy; y
  con «Emitir a la DGII» encendido, registrar un gasto gasta un e-NCF que no se deshace: la persona revisa antes de registrar.

### Bandera de capacidad — `lectura_factura_foto`

`GET /api/branding` devuelve `lectura_factura_foto: boolean`: `true` si hay **al menos un proveedor con llaves y modelo** en
el servidor (los de `IA_PROVEEDORES`, que explica la guía), la empresa está en el piloto y el tope del mes
no es 0; **`false` ante cualquier duda**. A diferencia de `gastos_envio_diferido`, es
capacidad del código **y** de la empresa. El front solo ofrece «Leer factura» si la lee en `true`, y la lee al cargar: un
cambio de llaves, de piloto o de tope se ve al recargar la página.

`GET /api/branding` devuelve además la bandera `lectura_factura_gasto` (`boolean`), calculada con **la misma función** y por lo tanto con el
mismo valor que `lectura_factura_foto` (mismas puertas, llaves, piloto y cupo). Va aparte para que el formulario de «Registrar
gasto» lea la suya: una API anterior no la manda, y un front nuevo contra una API vieja no ofrece el panel en gastos.

### Bitácora

Una fila `LECTURA_FOTO` (módulo `gastos`) por cada lectura que llegó a reservar cupo, con el tipo y los bytes del archivo,
el proveedor y el modelo que leyeron, cuál intento y cuál llave respondió, los tokens, los intentos fallidos antes de él (solo
con códigos) y cuántos campos salieron válidos; si falla, el código del fallo. Ver
[auditoria.md](auditoria.md#vocabulario-de-acciones) y, para leerla,
[Qué mirar si falla](../integrations/ia-proveedores.md#qué-mirar-si-falla). Las filas de una lectura del perfil `gasto` agregan
`perfil: "gasto"` al detalle; las de compra quedan como siempre, sin `perfil`.

## Estadísticas — `GET /api/gastos/stats`

Análogo a `GET /api/facturas/stats`, pero sobre la tabla `gastos`. Cada comprobante
usa su propio tipo: `E41` (Compras/11), `E43` (Gastos Menores/13), `E47` (Pagos
Exterior/17), `E31` (Crédito Fiscal/01, recibido) y `E33`/`E34` (notas recibidas).
Las filas históricas `B01` (alta bloqueada) se **excluyen de todas las agregaciones**.
Filtra por ambiente activo.

Devuelve:
- `resumen` — `total_gastos`, `monto_total`, `subtotal_total`, `itbis_total`, `tipos_distintos`, `primer_gasto`, `ultimo_gasto`
- `por_tipo` — por `tipo_gasto`: `total`, `monto_total`, `subtotal_total`, `itbis_total`, `auto_emitidos`, `recibidos`, `nombre`
- `por_categoria` — por `categoria`: `total`, `monto_total`, `itbis_total`, `nombre`
- `por_mes` — últimos 12 meses: `mes`, `total`, `monto_total`
- `secuencias` — solo tipos auto-emitidos (`E41/E43/E47`): `type`, `secuencia_actual`, `total_emitidos`, `nombre`
- `ambiente_activo`

```json
{
  "status": true,
  "data": {
    "resumen": { "total_gastos": 12, "monto_total": 45200.00, "subtotal_total": 39800.00, "itbis_total": 5400.00, "tipos_distintos": 3, "primer_gasto": "2026-01-05", "ultimo_gasto": "2026-06-03" },
    "por_tipo": [
      { "tipo_gasto": "E41", "total": 5, "monto_total": 18000.00, "subtotal_total": 16000.00, "itbis_total": 2000.00, "auto_emitidos": 5, "recibidos": 0, "nombre": "Comprobante de Compras (11)" },
      { "tipo_gasto": "E43", "total": 3, "monto_total": 7200.00, "subtotal_total": 6800.00, "itbis_total": 400.00, "auto_emitidos": 3, "recibidos": 0, "nombre": "Comprobante para Gastos Menores (13)" }
    ],
    "por_categoria": [
      { "categoria": "facturas_proveedores", "total": 9, "monto_total": 38000.00, "itbis_total": 5000.00, "nombre": "Facturas de Proveedores" },
      { "categoria": "gastos_menores", "total": 3, "monto_total": 7200.00, "itbis_total": 400.00, "nombre": "Gastos Menores" }
    ],
    "por_mes": [ { "mes": "2026-06", "total": 2, "monto_total": 5000.00 } ],
    "secuencias": [
      { "type": "E41", "secuencia_actual": 5, "total_emitidos": 5, "nombre": "Comprobante de Compras (11)" },
      { "type": "E43", "secuencia_actual": 3, "total_emitidos": 3, "nombre": "Comprobante para Gastos Menores (13)" },
      { "type": "E47", "secuencia_actual": 0, "total_emitidos": 0, "nombre": "Comprobante para Pagos al Exterior (17)" }
    ],
    "ambiente_activo": "ecf"
  }
}
```

> Nota INGRESOS vs GASTOS: `/api/facturas/stats` cubre lo que la empresa **emite al
> vender** (01/E31, 02/E32, 15/E45, 14/E44, 16/E46, 03/E33, 04/E34). `/api/gastos/stats`
> cubre lo que **justifica costos** (11/E41, 13/E43, 17/E47 emitidos; 01/E31, 03/E33,
> 04/E34 recibidos). Crédito Fiscal y Notas de Débito/Crédito aparecen en ambos lados.

## Respuestas

### Éxito (POST) → `201`
Ejemplo de gasto auto-emision **con el guard apagado** (default en producción):
`estado_dgii = PENDIENTE_EMISION`, `ncf = null` y un `aviso`. Con el guard en `true`
el `ncf` sería el e-NCF asignado y `estado_dgii` el devuelto por DGII (`ENVIADO`/`ACEPTADO`…),
más `track_id` y `codigo_seguridad`.

```json
{
  "status": true,
  "data": {
    "id": 1,
    "categoria": "gastos_menores",
    "tipo_gasto": "E43",
    "ncf": null,
    "rnc_proveedor": null,
    "nombre_proveedor": "Juan Perez (peajes)",
    "fecha": "2026-06-03",
    "subtotal": "470.00",
    "itbis": "0.00",
    "total": "470.00",
    "es_auto_emision": 1,
    "estado_dgii": "PENDIENTE_EMISION",
    "track_id": null,
    "codigo_seguridad": null,
    "ambiente": "ecf",
    "user_id": 3,
    "items": [
      { "id": 1, "description": "Peaje Las Americas", "amount": "60.0000", "quantity": "2.000", "subtotal": "120.00", "itbis_amount": "0.00", "indicador_facturacion": 4, "indicador_bien_servicio": 2 }
    ],
    "aviso": "El gasto se guardó, pero no se envió a la DGII porque el envío de comprobantes electrónicos está desactivado. No se usó ningún número de comprobante."
  }
}
```

### Errores
| Código | Cuándo |
|---|---|
| `401` | token ausente o inválido |
| `404` | `GET /api/gastos/{id}` no existe |
| `405` | método no soportado |
| `422` | falta `categoria`, `tipo_gasto`, `rnc_proveedor`, `nombre_proveedor` o `items`, la cantidad de una línea no es válida, o `emitir` no es un booleano claro |
| `400` | `tipo_gasto` no permitido para la categoría, falta `ncf` en recibido, NCF ya registrado para ese proveedor, o fallo al guardar (la bitácora guarda el detalle técnico; el `error` es texto para el usuario) |
| `404`/`409`/`422`/`502` | solo en `POST /api/gastos/{id}/emitir`: ver la tabla de [Envío diferido](#envío-diferido-a-la-dgii) |

Formato de error: `{ "status": false, "error": "<mensaje>" }`.

---

## Detalles de implementación

### Archivos
| Archivo | Rol |
|---|---|
| `db/migrations/007_add_gastos_module.sql` | tablas `gastos` + `gasto_items` |
| `db/migrations/008_add_gastos_ecf_emission.sql` | columnas de tracking DGII + indicadores fiscales |
| `db/migrations/024_add_gasto_items_product_id.sql` | `gasto_items.product_id` (vínculo con el catálogo / inventario) |
| `src/Models/gastoModel.php` | CRUD + emisión e-CF + stats |
| `src/Controllers/gastosController.php` | GET lista/id/stats/estado/xml, POST (alta) y POST `/{id}/emitir` |
| `src/Utils/Gastos/GastoEnvioReglas.php` | decisiones puras del envío diferido: leer `emitir`, quién puede enviarse, qué hacer con un fallo y los textos |
| `src/Utils/Gastos/GastoEnvioDiferido.php` | reclamo atómico, emisión y cierre del envío de un gasto «Por emitir» |
| `tools/test_gastos_envio_reglas.php`, `tools/test_gastos_envio_diferido.php`, `tools/test_gastos_envio_cableado.php` | pruebas del envío diferido (en la línea base de suites; las dos últimas corren con `pdo_sqlite`) |
| `src/Router.php` | case `gastos` |
| `.env.example` | flag `DGII_ECF_EMISSION_ENABLED` |

### Ruta (Router.php)
```php
    case 'gastos':
        // Modulo de Gastos (emitidos 11/13/17 y recibidos 01) - token required
        require_once 'src/Controllers/gastosController.php';
        break;
```
`/api/gastos/{id}/estado`, `/xml` y `/emitir` caen en el mismo controlador (el router despacha
por el primer segmento `gastos`).

### Esquema
**`gastos`** (007): `id`, `categoria`, `tipo_gasto`, `ncf`, `rnc_proveedor`,
`nombre_proveedor`, `fecha`, `subtotal`, `itbis`, `total`, `es_auto_emision`,
`ambiente`, `user_id`, `created_at`, `updated_at`.
(008) `estado_dgii`, `track_id`, `codigo_seguridad`, `fecha_emision_dgii`,
`xml_firmado`, `respuesta_dgii`, `secuencia_utilizada`.
UNIQUE `(rnc_proveedor, ncf)`. Índices: `categoria`, `tipo_gasto`, `rnc_proveedor`,
`ambiente`, `estado_dgii`, `track_id`.

**`gasto_items`**: `id`, `gasto_id` (FK → `gastos.id` ON DELETE CASCADE),
`description`, `amount`, `quantity`, `subtotal`, `itbis_amount` + (008)
`indicador_facturacion`, `indicador_bien_servicio` + (024) `product_id`
(FK → `products.id` ON DELETE SET NULL). Desde (025) `quantity` es DECIMAL(12,3) y
`amount` DECIMAL(18,4): llegan como texto (`"2.000"`, `"60.0000"`).

### Flujo de emisión
La emisión real reusa `ECFEmissionService::emitir()` — que internamente **dispensa
la secuencia y envía** a DGII. Por eso el modelo, para auto-emision con el guard
encendido, llama `emitir()` **primero** y luego guarda con el resultado. Las facturas
ya no lo hacen así: guardan la fila antes del envío (write-ahead, hook `$persistencia`
de `emitir()`); los gastos adoptarán el mismo patrón en un cambio aparte. Si `emitir()` lanza, el gasto se guarda con
`estado_dgii = ERROR` para trazabilidad.

```php
if (!$esAutoEmision)        return $this->persistGasto($g, $items);     // recibido
if (!$this->emissionEnabled()) { /* PENDIENTE_EMISION, sin DGII */ }
$ecf = $this->emitirGastoDgii(...);   // build + firmar + enviar
// guarda ncf=e_ncf, track_id, estado, codigo_seguridad, xml_firmado
```

### Métodos del modelo
Lectura/CRUD: `getGasto`, `getGastoItems`, `getGastosPaginated`, `getGastosCount`,
`createGasto`, `updateGasto`, `deleteGasto`. Validación: `problemaCantidades` (la llama
el controlador antes de `createGasto`, y `updateGasto` si reemplaza las líneas).
Emisión/e-CF: `getEcfData`, `updateEcfEstado`, `getXmlFirmado`, `getGastosStats`,
`getActiveAmbiente` (+ privados `emissionEnabled`, `emitirGastoDgii`,
`mapItemsForEcf`, `computeTotalesEcf`).
(`updateGasto`/`deleteGasto` existen para CRUD completo; el controlador no los
expone — un e-CF emitido es inmutable, se corrige emitiendo una E34.)

---

## Antes de usar
- Correr las migraciones `db/migrations/007_add_gastos_module.sql` y
  `db/migrations/008_add_gastos_ecf_emission.sql` (007 = registro, 008 = columnas
  de emisión e-CF).
- Correr `db/migrations/024_add_gasto_items_product_id.sql` **antes** de desplegar el PHP
  que la usa. Sin ella se siguen registrando gastos sin productos, pero una compra con
  productos falla.
- Para auto-emisión (`E41/E43/E47`): `ncf_sequences` debe tener la fila del tipo en
  el ambiente activo (ya viene de `tools/migration_ncf_ambiente.sql`).
- ⚠️ **Producción `ecf`**: dejar `DGII_ECF_EMISSION_ENABLED=false` hasta probar en
  `testecf`/`certecf`. Con el guard apagado nada se envía a DGII.
- Estilo: sin librerías externas; errores con try-catch; respuestas JSON con
  `http_response_code`; rutas protegidas con `AuthMiddleware`.
