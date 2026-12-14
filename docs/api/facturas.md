# e-CF API — Referencia de Endpoints y Payloads

## Autenticación

Todos los endpoints (salvo `/api/auth/login`) requieren credenciales. Dos esquemas:

| Esquema | Headers | Uso |
|---------|---------|-----|
| **Sesión de app** | `Authorization: Bearer <token>` (o `X-API-KEY: <token>`) | Apps con usuarios (ej. fiscalo-react). El token sale del login. |
| **Integración** | `X-API-KEY: <api_key>` + `X-API-SECRET: <api_secret>` | Clientes máquina-a-máquina (credenciales por tenant, ver `/api/integracion/*`). |

> OJO: si se envía `X-API-KEY`, tiene prioridad sobre el `Authorization: Bearer`.

### Login — `POST /api/auth/login`

```json
{ "emailOrUsername": "ana@empresa.do", "password": "..." }
```

`emailOrUsername` acepta email o username; **ambos son únicos globales**, así
que el login resuelve el tenant sin `tenant_id`. (`tenant_id` se sigue aceptando
por compatibilidad, pero se ignora.) Respuesta (envoltorio `{success,...}`,
distinto al `{status,...}` del resto):

```json
{
  "success": true,
  "data": {
    "token": "988f9777dea9383661bc2d6e735f1d3b",
    "user": { "id": 2, "email": "ana@empresa.do", "username": "ana", "name": "Ana Reyes", "role": "admin" }
  }
}
```

`POST /api/auth/signout` (con el token) revoca la sesión.

---

## Endpoints disponibles

### Facturas — `/api/facturas`

| Método | Endpoint | Descripción |
|--------|----------|-------------|
| `POST` | `/api/facturas` | Crear y emitir nueva factura e-CF |
| `POST` | `/api/facturas/preview` | Generar PDF de prueba sin emitir (no consume NCF) |
| `GET` | `/api/facturas` | Listar facturas (paginado) |
| `GET` | `/api/facturas?id={id}` | Obtener factura por ID |
| `GET` | `/api/facturas/stats` | Estadísticas de e-CFs emitidos |
| `GET` | `/api/facturas/modificables?client_id=` | Facturas del cliente que una nota E33/E34 puede modificar |
| `GET` | `/api/facturas/{id}/estado` | Consultar estado DGII actualizado |
| `GET` | `/api/facturas/{id}/pdf` | Descargar PDF de factura |
| `GET` | `/api/facturas/{id}/xml` | Descargar XML firmado (ECF) |
| `GET` | `/api/facturas/{id}/xml?type=rfce` | Descargar XML RFCE (solo E32 < 250k) |

#### Parámetros de listado (`GET /api/facturas`)

| Param | Default | Descripción |
|-------|---------|-------------|
| `page` | `1` | Página |
| `pageSize` | `10` | Resultados por página |
| `query` | — | Busca en e-NCF, nº factura, cliente (nombre/razón social/RNC/correo/teléfono) y **descripción de los ítems** |
| `estado` | `todos` | `aprobado` (incluye `ACEPTADO`, `ACEPTADO_CONDICIONAL` y `RFCE_*` aceptados), `rechazado` (incluye `RFCE_RECHAZADO`), `pendiente` o `todos`. `pendiente` = sin resultado final de la DGII (ni aceptada ni rechazada): `PENDIENTE_ENVIO`, `ENVIO_INCIERTO`, `ENVIADO`, `EN_PROCESO`, `RFCE_ENVIADO` y `RFCE_EN_PROCESO` (`EstadosEcf::SIN_VEREDICTO`). No incluye `NO_ENCONTRADO`, `RFCE_NO_ENCONTRADO` ni el `PENDIENTE` heredado, que el front también rotula "Pendiente": esos ya tienen respuesta. Cualquier otro valor → `422` |
| `tipo_ecf` | — | Filtra por tipo: `E31`, `E32`, … `E47` (también acepta `31`, `32`, …) |

#### Notas vinculadas: `notas` y `modifica` (listado y detalle)

Cada fila del listado y `data[0]` del detalle traen dos campos más, para saber
qué comprobantes tienen nota de crédito/débito y a cuál modifica cada nota:

```json
{
  "id": 1201, "e_ncf": "E440000000001", "tipo_ecf": "44", "total": "82200.00",
  "notas": [
    { "id": 1203, "e_ncf": "E340000000001", "tipo_ecf": "34", "codigo_modificacion": "1",
      "total": "82200.00", "estado_dgii": "ACEPTADO", "date": "2026-10-05 10:10:38" }
  ],
  "modifica": null
}
```

```json
{
  "id": 1203, "e_ncf": "E340000000001", "tipo_ecf": "34", "ncf_modificado": "E440000000001",
  "notas": [],
  "modifica": { "id": 1201, "e_ncf": "E440000000001", "tipo_ecf": "44",
                "total": "82200.00", "date": "2026-10-01 09:00:00" }
}
```

- `notas` — siempre presente (lista, puede venir vacía), ordenada por `id`
  ascendente: las E33/E34 cuyo `ncf_modificado` es el `e_ncf` de la fila, en el
  mismo `ambiente_dgii` (NULL con NULL), y solo si la DGII las tiene o pudo
  recibirlas: `estado_dgii` en `ACEPTADO`, `ACEPTADO_CONDICIONAL`, `EN_PROCESO`,
  `ENVIADO`, `PENDIENTE_ENVIO` o `ENVIO_INCIERTO` (`facturaModel::ESTADOS_NOTA_VIGENTE`,
  la misma regla que el saldo de `/api/facturas/modificables`). Una nota en vuelo
  (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`) ya aparece y ya resta saldo: el front la
  rotula "(sin confirmar)" y no dice "Anulada por" hasta que la DGII la acepte.
  Una nota rechazada, en `ERROR`, `NO_ENCONTRADO` o archivada no aparece. Fila sin
  `e_ncf` → `[]`.
  - `tipo_ecf`: `"34"` nota de crédito, `"33"` nota de débito.
  - `codigo_modificacion`: `"1"` anula, `"2"` corrige texto, `"3"` corrige montos,
    `"4"` reemplazo de contingencia, `"5"` referencia a factura de consumo; `null`
    si la nota no lo guardó.
- `modifica` — `null`, salvo en una E33/E34 con `ncf_modificado`: el comprobante
  que modifica, buscado por `e_ncf = ncf_modificado` en el mismo ambiente.
  `e_ncf` siempre viene; `id`, `tipo_ecf`, `total` y `date` vienen `null` si ese
  comprobante no está en el sistema (p. ej. un NCF de papel).
- Como el resto de la fila, `id` llega como número pero `total` llega como texto
  (`"82200.00"`): convertir con `Number()` antes de sumar. El `total` de la nota
  viene **positivo**; restarlo cuando `tipo_ecf` es `"34"`.
- Se resuelven con dos consultas por página (notas y comprobantes modificados),
  no una por fila.

#### Detalle por ID (`GET /api/facturas?id={id}`)

`data` es un **array** con la factura (compatibilidad histórica; tomar `data[0]`).
A diferencia del listado, el detalle viene **enriquecido** para pintar el
documento completo en una sola llamada:

```json
{
  "status": true,
  "data": [
    {
      "id": 1154, "e_ncf": "E310000000335", "tipo_ecf": "31", "total": "2950.00",
      "estado_dgii": "ACEPTADO", "codigo_seguridad": "mG2wqe",
      "items": [
        { "description": "Servicio profesional", "quantity": "5.000", "amount": "1500.0000",
          "subtotal": "7500.00", "itbis_amount": "1350.00", "indicador_facturacion": 1 }
      ],
      "cliente": { "id": 3511, "client_name": "...", "razon_social": "...", "rnc": "...", "direccion": "..." },
      "emisor": { "rnc": "...", "razon_social": "...", "nombre_comercial": "...", "direccion": "...", "correo": "..." }
    }
  ]
}
```

- `items` — líneas de `factura_items`. Desde la migración 025 `quantity` llega
  como texto con 3 decimales (`"5.000"`, `"1.500"`) y `amount` con 4
  (`"84.7458"`): convertirlos a número antes de operar (`Number()`, nunca `+`
  entre textos) y darles formato al mostrarlos. Las facturas anteriores guardaron
  el precio con 2 decimales y la cantidad entera; el valor exacto está en
  `xml_firmado` (`CantidadItem` / `PrecioUnitarioItem`, mismo orden que `items`).
- `cliente` — registro completo de `clients` (solo si la factura tiene `client_id`).
- `emisor` — fila de `emisor_config` del tenant.
- `notas` / `modifica` — igual que en el listado (ver
  [Notas vinculadas](#notas-vinculadas-notas-y-modifica-listado-y-detalle)).

#### Parámetro `?format=base64`

Aplica a `/pdf` y `/xml`. En lugar de descarga directa, retorna JSON:

```json
{
  "status": true,
  "data": {
    "filename": "E310000000335.xml",
    "content": "<base64>",
    "mime_type": "application/xml"
  }
}
```

---

### Estado DGII — respuesta de `/api/facturas/{id}/estado`

```json
{
  "status": true,
  "data": {
    "factura_id": 1154,
    "e_ncf": "E310000000335",
    "track_id": "fb2e8a7e-...",
    "estado_dgii": "ACEPTADO",
    "secuencia_utilizada": true,
    "consulta": {
      "trackId": "fb2e8a7e-...",
      "codigo": "1",
      "estado": "Aceptado",
      "rnc": "131256432",
      "encf": "E310000000335",
      "secuenciaUtilizada": true,
      "fechaRecepcion": "5/27/2026 3:00:00 PM",
      "mensajes": [{ "valor": "", "codigo": 0 }]
    }
  }
}
```

Valores de `estado_dgii`: `PENDIENTE_ENVIO` · `ENVIO_INCIERTO` (en vuelo, ver abajo) · `ENVIADO` · `ACEPTADO` · `ACEPTADO_CONDICIONAL` · `EN_PROCESO` · `RECHAZADO` · `NO_ENCONTRADO` · `ERROR` · y variantes RFCE `RFCE_ENVIADO` / `RFCE_EN_PROCESO` / `RFCE_ACEPTADO` / `RFCE_ACEPTADO_CONDICIONAL` / `RFCE_RECHAZADO` / `RFCE_NO_ENCONTRADO` / `RFCE_ERROR`.

#### Manejo de RECHAZADO (importante)

`secuencia_utilizada` (bool|null) indica si el e-NCF puede reusarse cuando DGII rechaza:

- `false` → **reutilizable** (rechazo por firma/certificado o estructura XML inválida). Reemitir con el **mismo** `e_ncf`: `POST /api/facturas` incluyendo `"e_ncf": "<el mismo>"`.
- `true` → secuencia **consumida**. Reemitir **sin** `e_ncf` (toma una nueva).
- `null` → aún no consultado / no aplica.

El motivo del rechazo viene en `consulta.mensajes[].valor` (+ `codigo`). Muéstralo al usuario.

> RFCE (E32 <250k): se consulta por RNC + e-NCF + código de seguridad (no usa `track_id`). La respuesta trae los mismos campos.

#### Filas sin veredicto que no se pueden consultar (`en_vuelo`)

Para una fila en vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`) o en `ENVIADO` sin
`track_id`, `/estado` no llama a la DGII: responde `200` con el estado guardado y
una nota. Nunca responde `422` para una factura que existe.

```json
{
  "status": true,
  "data": {
    "factura_id": 41, "e_ncf": "E310000000123", "tipo_ecf": "31", "track_id": null,
    "estado_dgii": "ENVIO_INCIERTO", "secuencia_utilizada": null, "en_vuelo": true,
    "nota": "La DGII todavía no ha confirmado este comprobante. No lo emitas de nuevo; si sigue así en unos minutos, avisa a soporte con el número E310000000123."
  }
}
```

- `en_vuelo: true` en `PENDIENTE_ENVIO`/`ENVIO_INCIERTO`. `en_vuelo: false` en
  `ENVIADO` sin `track_id`, con esta nota: "La DGII recibió este comprobante, pero no
  devolvió su número de seguimiento y por eso no se puede consultar su estado desde
  aquí. Si necesitas confirmarlo, avisa a soporte con el número E310000000123."
- Ninguna respuesta trae un campo que diga si se puede reenviar: el front decide por `estado_dgii`.
  La app **nunca reenvía una factura sin confirmar**: `POST /api/facturas/{id}/reenviar` responde
  `409` sobre `PENDIENTE_ENVIO`, `ENVIO_INCIERTO`, `ENVIADO`, `EN_PROCESO`, `RFCE_ENVIADO` y
  `RFCE_EN_PROCESO`; solo una **rechazada** se reemite (sección «Reenviar a la DGII»). Soporte
  resuelve la fila ([../integrations/dgii-ecf.md](../integrations/dgii-ecf.md), "Resolver una
  factura sin confirmar").
- Cuando la consulta normal pasa una factura a `ACEPTADO`/`ACEPTADO_CONDICIONAL` (o
  sus `RFCE_`) desde un estado sin aceptar, mueve el inventario de esa venta, una
  sola vez.
- **Excepción, solo en certificación (`ambiente_dgii = certecf`):** un RFCE (E32 < 250k) en
  `ENVIO_INCIERTO` **sí** se consulta en la DGII, por e-NCF + código de seguridad, y la respuesta es
  la de un RFCE normal (`flujo: "RFCE"`, `consulta`), con `estado_dgii` `RFCE_ACEPTADO`,
  `RFCE_RECHAZADO` o `RFCE_NO_ENCONTRADO`. Si la consulta falla, responde el estado guardado con
  `nota`. No aplica a una venta del POS ni a una `PENDIENTE_ENVIO`. Lo usa el asistente de
  certificación para no reenviar un RFCE que la DGII ya tiene
  ([../integrations/dgii-ecf.md](../integrations/dgii-ecf.md), «Set de pruebas — un envío sin
  confirmar en una empresa `app`»).

---

### Estadísticas e-CF — `GET /api/facturas/stats`

Retorna un resumen de todos los e-CFs emitidos: totales por tipo, por estado DGII, evolución mensual y estado de las secuencias NCF.

```
GET /api/facturas/stats
X-API-KEY: <key>
```

#### Respuesta

```json
{
  "status": true,
  "data": {
    "resumen": {
      "total_ecf": 45,
      "monto_total": 1250000.00,
      "monto_neto": 1085600.00,
      "tipos_distintos": 8,
      "primer_ecf": "2026-05-01 09:00:00",
      "ultimo_ecf": "2026-05-28 14:30:00"
    },
    "por_tipo": [
      {
        "tipo_ecf": "31",
        "nombre": "Factura de Crédito Fiscal",
        "total": 12,
        "monto_total": 750000.00,
        "aceptados": 11,
        "rfce": 0,
        "rechazados": 0,
        "enviados": 1,
        "ultimo_emitido": "2026-05-28 14:30:00"
      }
    ],
    "por_estado": [
      { "estado": "ACEPTADO", "total": 38, "monto_total": 1100000.00 },
      { "estado": "RFCE_ACEPTADO", "total": 4, "monto_total": 80000.00 },
      { "estado": "ENVIADO", "total": 2, "monto_total": 50000.00 },
      { "estado": "RECHAZADO", "total": 1, "monto_total": 20000.00 }
    ],
    "por_mes": [
      { "mes": "2026-05", "total": 45, "monto_total": 1250000.00 },
      { "mes": "2026-04", "total": 30, "monto_total": 800000.00 }
    ],
    "ventas_por_mes": [
      { "mes": "2026-05", "total": 40, "monto_total": 1180000.00 },
      { "mes": "2026-04", "total": 27, "monto_total": 760000.00 }
    ],
    "ventas_por_dia": [
      { "dia": "2026-05-28", "total": 3, "monto_total": 45000.00 }
    ],
    "secuencias": [
      { "type": "E31", "nombre": "Factura de Crédito Fiscal", "secuencia_actual": 12, "total_emitidos": 12 },
      { "type": "E32", "nombre": "Factura de Consumo",         "secuencia_actual": 8,  "total_emitidos": 8  }
    ]
  }
}
```

#### Campos

| Campo | Descripción |
|-------|-------------|
| `resumen.total_ecf` | Total de e-CFs emitidos (todos los tipos): cuenta filas, las en vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`) incluidas |
| `resumen.monto_total` | Suma de los montos emitidos (RD$): la nota de crédito (E34) suma y los rechazados también. **No** suma las filas de la app en vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`): la app todavía no sabe si la DGII las recibió, así que no son dinero. Las del POS en vuelo (`pos_idempotency_key` no nulo) **sí** suman: el recibo ya se imprimió y el dinero ya se cobró |
| `resumen.monto_neto` | Monto neto de los mismos e-CF (RD$): la nota de crédito (E34) **resta** y no cuentan los rechazados (`estado_dgii` con `RECHAZADO`: `RECHAZADO`, `RECHAZADO_ARCHIVADO`, `RFCE_RECHAZADO`) ni las filas de la app en vuelo (`PENDIENTE_ENVIO`, `ENVIO_INCIERTO`; las del POS sí cuentan). Es el "Monto total" que muestra el listado de comprobantes. Llega como texto (igual que `monto_total`): usar `Number()`. Un backend anterior no lo trae |
| `resumen.tipos_distintos` | Cantidad de tipos e-CF distintos utilizados |
| `por_tipo[].tipo_ecf` | Código del tipo (31, 32, 33, …) |
| `por_tipo[].nombre` | Nombre del tipo |
| `por_tipo[].total` | Total emitido de este tipo (filas, las en vuelo incluidas) |
| `por_tipo[].monto_total` | Monto de este tipo (RD$), sin las filas de la app en vuelo (las del POS en vuelo suman) |
| `por_tipo[].aceptados` | Cuántos tienen `estado_dgii = ACEPTADO` |
| `por_tipo[].rfce` | Cuántos pasaron por flujo RFCE (E32 < 250k) |
| `por_tipo[].rechazados` | Cuántos fueron rechazados por DGII |
| `por_mes[].mes` | Año-Mes (`YYYY-MM`) — últimos 12 meses. e-CF emitidos de **todos** los tipos (incluye E41/E43/E47 de compras), sin rechazados ni filas de la app en vuelo (las del POS sí cuentan), por `fecha_emision_dgii`. No son ventas |
| `ventas_por_mes[]` | Ventas en e-CF por mes (`mes`, `total` = documentos, `monto_total` neto), últimos 12 meses. Mismas reglas que el reporte de ventas (`ReporteVentasModel`): suman E31/E32/E44/E45/E46 y E33, **resta** E34, no entran E41/E43/E47, los rechazados ni las filas de la app en vuelo (las del POS en vuelo sí entran: ya se cobraron). Por `date`, como el reporte. No incluye facturas simples (ver `GET /api/facturas-simples/stats`) |
| `ventas_por_dia[]` | Igual que `ventas_por_mes`, por día (`dia` = `YYYY-MM-DD`), últimos 31 días. Los días sin ventas no vienen |
| `secuencias[].secuencia_actual` | Último número de secuencia asignado |
| `por_estado[]` | `estado`, `total` y `monto_total` por cada `estado_dgii`. Trae `PENDIENTE_ENVIO` y `ENVIO_INCIERTO` cuando hay filas en vuelo: el front suma esas dos cubetas para el KPI "Sin confirmar" |
| `secuencias[].total_emitidos` | Facturas guardadas en DB para ese tipo (filas: cuenta también las en vuelo) |

---

### Avisos del e-CF — `GET /api/facturas/avisos`

Lo que el admin ve en el panel de e-CF de app.\* (nunca en la caja del POS), autenticado como el resto
de `/api/facturas`.

```json
{ "status": true, "data": {
    "certificado_fallo": { "ventas_hoy": 3 },
    "secuencias": [ { "tipo": "E32", "ambiente": "certecf", "restantes": 12, "estado": "pocos" } ],
    "sin_rango": { "ventas": 2 } } }
```

- `certificado_fallo.ventas_hoy`: ventas del POS que **hoy** salieron como factura simple porque no se
  pudo generar el e-CF («El certificado falló: N ventas del POS salieron como factura simple»). El día
  es el del servidor.
- `secuencias[]`: solo el **ambiente activo** y un renglón por tipo con **50 o menos** números libres
  (`estado: "pocos"`; se suman los rangos vigentes con límite y los vencidos no cuentan) o sin ninguno
  (`"agotada"`, si el tipo ya usó algún número). `restantes` es un entero. Un tipo con un rango sin
  límite no avisa.
- `sin_rango.ventas`: ventas del POS con un número fuera de rango que siguen sin enviarse
  (`PENDIENTE_ENVIO` con `sin_rango` en su meta); salen solas al registrar un rango autorizado que las
  incluya.
- Sin token responde `401`. Si la base no responde, `500` (`No se pudieron cargar los avisos del
  e-CF…`) y la pantalla simplemente no muestra avisos.

### Reenviar a la DGII — `POST /api/facturas/{id}/reenviar`

Reemite una factura **rechazada** con el mismo e-NCF y los datos de la rechazada (por ejemplo, tras
corregir un dato del cliente). Sin cuerpo. Sale por la misma emisión write-ahead que
`POST /api/facturas` y responde igual: `200` con `data`, `422` si la DGII la rechaza otra vez, `502`
con `data.factura_id` si queda sin confirmar. **La revisión de existencia no se aplica al reenvío**
(con «Bloquear ventas sin existencia» encendido, el `422` `STOCK_INSUFICIENTE` y el `422`
`LINEA_SIN_PRODUCTO` de `POST /api/facturas` nunca salen aquí: es una obligación fiscal por
mercancía ya vendida). Otros códigos: `404` (no existe); `409` (ya se está
reenviando, ya se reenvió, no está rechazada, **incluida toda factura sin confirmar**, la DGII consumió
el e-NCF o se envió en otro ambiente); `422` (no es electrónica, no tiene líneas o no guarda su
e-NCF). Cuando la nueva se guarda, la rechazada queda archivada (`..._ARCHIVADO`), su inventario se
devuelve y el número no vuelve al contador (lo usa la nueva). El rechazo sin consumir había devuelto
el número al contador (valor → valor − 1): el reenvío lo vuelve a tomar (`ncfModel::retomarECF`) y,
si lo aceptan, el contador queda en ese número, así que el formulario ofrece el siguiente y «Quedan N»
cuenta bien. Si lo rechazan otra vez sin consumirlo, vuelve a devolverlo como una emisión normal.

### Facturas que una nota puede modificar — `GET /api/facturas/modificables`

Para el selector "Comprobante que modifica" de las notas E33/E34. Devuelve las
facturas **de venta** (E31/E32/E44/E45/E46) del cliente, **aceptadas** por la
DGII (`ACEPTADO`, `ACEPTADO_CONDICIONAL`, `RFCE_ACEPTADO`) y del ambiente activo,
de la más reciente a la más vieja.

| Parámetro | Descripción |
|-----------|-------------|
| `client_id` | Obligatorio. Cliente de la nota |
| `query` | Opcional. Parte del e-NCF (`E3100000003`) |
| `limit` | Opcional, 1 a 50 (default 20) |

```json
{
  "status": true,
  "data": [
    {
      "id": 318, "client_id": 12, "tipo_ecf": "31", "e_ncf": "E310000000318",
      "fecha_emision": "02-08-2026", "estado_dgii": "ACEPTADO",
      "total": 5900.00, "notas_credito": 1500.00, "notas_debito": 0.00, "saldo": 4400.00
    }
  ]
}
```

- `fecha_emision`: la `FechaEmision` del XML firmado (dd-mm-aaaa), la que va en
  `informacion_referencia.fecha_ncf_modificado`.
- `saldo` = `total` + notas de débito − notas de crédito que ya la referencian
  (solo las aceptadas o en proceso en la DGII: una rechazada, en ERROR o
  NO_ENCONTRADO no cuenta y se puede reintentar). Es el tope de
  una nota de crédito nueva.

---

### Otros controladores

| Método | Endpoint | Descripción |
|--------|----------|-------------|
| `POST` | `/api/auth/login` · `/signout` | Autenticación de usuarios (ver sección Autenticación) |
| `GET/POST/PUT/DELETE` | `/api/clients` | CRUD clientes (`?page,?pageSize,?query` para listado) |
| `GET/POST/PUT/DELETE` | `/api/products` | CRUD catálogo de productos/servicios (`?page,?pageSize,?query,?category_id`) |
| `GET/POST/PUT/DELETE` | `/api/proveedores` | CRUD directorio de proveedores (`?page,?pageSize,?query`; lista incluye `compras` derivado de gastos) |
| `GET` | `/api/unidades-medida` | Catálogo DGII de unidades de medida (solo lectura) — ver nota abajo |
| `GET` | `/api/provincias-municipios` | Catálogo DGII de provincias/municipios/distritos (solo lectura) — ver nota abajo |
| `GET` | `/api/rnc/consulta?rnc=` | Consulta de RNC/cédula (servicio externo) para autocompletar altas de clientes y proveedores — ver nota abajo |
| `GET/POST/PUT/DELETE` | `/api/users` | CRUD usuarios |
| `GET/POST` | `/api/gastos` (+ `/stats`, `/{id}/estado`, `/{id}/xml`) | Gastos menores y facturas de proveedores — ver [../modules/gastos.md](../modules/gastos.md) |
| `GET/POST` | `/api/cotizaciones` | Cotizaciones |
| `GET/POST/PUT/DELETE` | `/api/facturas-simples` | Facturas NO electrónicas — ver [facturas-simples.md](facturas-simples.md) |
| `GET/POST/PUT` | `/api/ncf/rangos` | Rangos e-NCF autorizados por DGII (listar / registrar / corregir) — ver sección abajo |
| `GET/PUT` | `/api/ncf` | Gestión legacy de secuencias NCF (B01) |
| `POST` | `/api/aprobaciones-comerciales` | Enviar ACECF a DGII (aprobación comercial saliente) |
| `POST` | `/api/ecf/recepcion` | Recibir e-CFs entrantes de otros emisores |
| `POST` | `/api/ecf/aprobacion-comercial` | Aprobación comercial entrante |
| `GET/POST` | `/api/ecf/autenticacion` | Flujo seed/validación DGII |
| `POST/GET` | `/api/integracion/ecf` · `/aprobacion-comercial` · `/recibidos` · `/aprobaciones` | Modo integración (X-API-KEY + X-API-SECRET, sin DB propia) |
| `GET/POST` | `/api/landing` | Configuración de landing page |

---

### Rangos e-NCF autorizados — `/api/ncf/rangos`

Las secuencias e-NCF funcionan como en DGII: por cada tipo se **solicita un rango**
(Número Desde/Hasta) que llega con **No. Autorización** y **Fecha Vencimiento**.
La emisión dispensa números del rango ACTIVO (con capacidad y no vencido); cuando
se agota, la emisión falla con un error claro hasta que se registre el siguiente
rango aprobado. El `FechaVencimientoSecuencia` del XML sale del rango que dispensó
(fallback: `emisor_config.fecha_vencimiento_secuencia`; si tampoco está configurada —o tiene
el `2030-12-31` por defecto del esquema—, el `31-12-2028` por defecto del sistema,
`ECFXmlBuilder::VENCIMIENTO_SECUENCIA_POR_DEFECTO`).

**`GET /api/ncf/rangos`** (ambiente activo; filtro opcional `?type=E31`):

```json
{
  "status": true,
  "ambiente": "ecf",
  "data": [
    { "type": "E31", "numero_desde": 1, "numero_hasta": 100, "current_value": 3,
      "usados": 3, "restantes": 97, "fecha_vencimiento": "2027-12-31",
      "no_solicitud": "6009804999", "no_autorizacion": "6005308087", "estado": "activo" }
  ]
}
```

`estado`: `activo` (dispensando) · `pendiente` (rango futuro en cola) · `agotado` ·
`vencido` · `sin_limite` (fila legacy sin rango registrado; emite sin tope).

**`POST /api/ncf/rangos`** — registrar un rango aprobado por DGII:

```json
{
  "type": "E31",
  "numero_desde": 101,
  "numero_hasta": 200,
  "fecha_vencimiento": "2028-12-31",
  "no_solicitud": "6009805000",
  "no_autorizacion": "6005308099"
}
```

Validaciones: `numero_desde` debe ser **mayor** que el final autorizado (`numero_hasta`) de todo
rango del tipo en el ambiente (422 si no), y que lo consumido por una fila legacy "sin límite". Los
números que una venta del POS usó fuera de rango no cuentan como tope: con la secuencia agotada el POS
sigue vendiendo con el número siguiente al último y no los envía (`sin_rango`), y un rango nuevo puede
empezar dentro de ellos para cubrirlos. Arranca a dispensar después del último que caiga dentro de él
(nunca reparte dos veces un número ya usado), y el reenvío automático del POS envía esas ventas en su
siguiente vuelta. Si existía una fila legacy "sin límite", se cierra en su consumo actual y el rango
nuevo pasa a dispensar al agotarse el activo.

**`PUT /api/ncf/rangos/{id}`** — corregir un rango ya registrado (mismo módulo `ncf` que el POST).
Cuerpo **parcial**, solo lo que cambia:

```json
{ "fecha_vencimiento": "2027-12-31", "numero_hasta": 100, "no_autorizacion": "6005308087" }
```

Campos: `fecha_vencimiento` (`Y-m-d`; cualquier fecha válida, también una pasada, para corregir un rango
que una fecha mal puesta dejó `vencido`), `no_solicitud` y `no_autorizacion` (hasta 20 caracteres; vacío =
sin dato), `numero_hasta` y `numero_desde`. `type`, `ambiente` y `current_value` en el cuerpo dan `422`: no
se cambian. Una fila `sin_limite` tampoco se edita: se formaliza con el `POST`.

Reglas (todas en `ncfModel::updateRange`, dentro de una transacción con los rangos del tipo bloqueados):

- **Último usado** = el mayor entre `current_value` y el mayor e-NCF emitido dentro del rango, sin los
  estados reintentables: el de `facturas` y, en los tipos de gastos (E41/E43/E47), el de `gastos` (solo lo que
  la empresa emite; lo recibido trae el NCF del proveedor). Así un contador atrasado no deja reescribir lo ya
  emitido.
- `numero_hasta`: entero, ≥ «Desde», ≥ último usado y menor que el «Desde» del rango siguiente del tipo.
  Puede subir para cubrir números que el POS usó sin rango.
- `numero_desde`: solo si el rango no tiene números usados; mayor que el «Hasta» del rango anterior y ≤
  «Hasta». Al cambiarlo, el contador queda en «Desde» − 1.
- Sin cambios reales: `200` con el rango, sin escribir ni auditar.

Respuesta `200`: `{ "status": true, "data": <rango, como en GET> }`. `404` si el `id` no es un rango del
ambiente activo, `422` con el motivo en español y `400` si el cuerpo no se lee. Cada cambio queda en la
bitácora como `NCF_RANGE_UPDATE` (módulo `ncf`, entidad `ncf_rango`) con los valores de antes y de después
y el `rango_id`.

> `GET /api/facturas/stats` y `/api/gastos/stats` ahora incluyen por secuencia
> `restantes` (capacidad vigente; `null` = sin rango con límite) y `vencimiento`.

---

### Unidades de medida — `GET /api/unidades-medida`

Catálogo DGII compartido (vive en el DB master). Cada ítem de un e-CF lleva
`unidad_medida` = **código numérico DGII** = el `id` de este catálogo
(43 = Unidad por defecto, 21 = KG, 24 = Litro…). `codigo`/`descripcion` son solo
para mostrar; **no** se envían al XML.

```json
{ "status": true, "data": [
  { "id": 21, "codigo": "KG", "descripcion": "Kilogramo", "permite_decimales": true },
  { "id": 43, "codigo": "UND", "descripcion": "Unidad", "permite_decimales": false }
]}
```

- En `POST /api/facturas` y `POST /api/gastos`, cada `items[].unidad_medida` debe
  ser un `id` válido del catálogo (si se omite/queda vacío, default `43`). Un
  código fuera del catálogo devuelve **422**.
- `permite_decimales` dice si una cantidad en esa unidad puede llevar decimales
  (1.5 metros sí, 1.5 unidades no). Una línea con decimales en una unidad que no
  los admite devuelve **422** (ver "Cantidad y precio de las líneas"). Es `null`
  mientras la master no tenga la migración 010: entonces no se bloquea nada.
- Aplica también a la auto-emisión de gastos (E41/E43/E47) y se persiste en
  `factura_items.unidad_medida` / `gasto_items.unidad_medida`.

---

### Consulta de RNC / cédula — `GET /api/rnc/consulta?rnc=`

Autocompleta el alta de clientes y proveedores. Consulta un servicio **externo de terceros**
(hoy `rnc.megaplus.com.do`, sin SLA): el front nunca depende de que responda y cae a llenado
manual. No toca la DB. Módulo RBAC: `unidades`, como los catálogos.

`rnc` puede traer guiones o espacios: se limpian antes de consultar (el servicio solo acepta
dígitos). Tiene que quedar en 9 dígitos (RNC) u 11 (cédula).

| HTTP | Cuándo | Cuerpo |
|---|---|---|
| `200` | encontrado | `{status:true, data:{rnc, tipo: "RNC"\|"CEDULA", razon_social, nombre_comercial, estado, facturador_electronico, actividad_economica, regimen_pagos}}` |
| `404` | no inscrito como contribuyente | `{status:false, error}` |
| `422` | no tiene 9 u 11 dígitos (no se llama al servicio) | `{status:false, error}` |
| `502` | el servicio falló, respondió algo inesperado o tardó más de 5 s | `{status:false, error}` |

Implementación en `src/Utils/RncConsultaService.php`: cambiar de proveedor es tocar solo ese
archivo.

### Provincias / municipios — `GET /api/provincias-municipios`

Catálogo DGII compartido (vive en el DB master, tabla `dgii_provincia_municipio`,
582 códigos). El **`codigo` de 6 dígitos** (`PPMMDD`) es lo que va en
`<Municipio>`/`<Provincia>` (y `<MunicipioComprador>`/`<ProvinciaComprador>`) del
XML — es el valor `ProvinciaMunicipioType` que exige el XSD. `descripcion`/`tipo`
son para mostrar/agrupar.

Filtros opcionales: `?tipo=PROVINCIA|MUNICIPIO|DISTRITO` y `?provincia=25` (código
de 2 dígitos).

```json
{ "status": true, "data": [
  { "codigo": "250000", "provincia_codigo": "25", "descripcion": "PROVINCIA SANTIAGO", "tipo": "PROVINCIA" },
  { "codigo": "250100", "provincia_codigo": "25", "descripcion": "MUNICIPIO SANTIAGO", "tipo": "MUNICIPIO" }
]}
```

- En la emisión, `emisor.municipio/provincia` y `comprador.municipio/provincia` se
  **resuelven al código** contra este catálogo: si el valor ya es un código válido
  se usa tal cual; si es un nombre (`"Santiago"`) se sustituye por su código; si no
  hay match se deja intacto (**fail-open** — la validación final la hace el XSD DGII).
  No devuelve 422 (a diferencia de `unidad_medida`).

---

## Crear factura — `POST /api/facturas`

`Content-Type: application/json`
`X-API-KEY: <key>`

### Payload mínimo (lo que el front DEBE enviar)

El backend calcula totales e ITBIS, y rellena los datos del comprador desde el cliente. El front solo necesita enviar **identidad + items**:

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "31",
  "items": [
    {
      "nombre_item": "Servicio profesional",
      "indicador_facturacion": 1,
      "indicador_bien_servicio": 2,
      "cantidad": 5,
      "unidad_medida": "43",
      "precio_unitario": 1500.00
    }
  ]
}
```

Todo lo demás (`fecha_emision`, `tipo_pago`, `tipo_ingresos`, `totales`, `comprador`, `e_ncf`) es opcional y tiene defaults. Ver "Lo que el backend rellena solo" abajo.

---

## Campos comunes (todos los tipos)

| Campo | Req | Tipo | Default | Descripción |
|-------|-----|------|---------|-------------|
| `client_id` | **sí** | int | — | ID del cliente emisor (de él se toman RNC, razón social, dirección) |
| `tipo_ecf` | **sí** | string | — | Tipo de comprobante (ver tabla abajo) |
| `items` | **sí** | array | — | Al menos 1 item |
| `user_id` | no | int | `null` | ID del usuario que emite |
| `fecha_emision` | no | string | hoy | Formato `DD-MM-YYYY` |
| `tipo_pago` | no | int | `1` | `1`=Contado, `2`=Crédito, `3`=Gratuito, `4`=Permuta, `5`=Otros. **`2` solo si el cliente tiene `permitir_credito=1`**, si no responde 422 |
| `descuento` | no | number | el del cliente | % de descuento de la factura (0-100). Si se omite se usa `clients.descuento`; mandar `0` lo anula. Se reparte por línea como `DescuentoMonto` y baja la base del ITBIS. Una línea con su propio `descuento_monto` no se toca |
| `tipo_ingresos` | no | string | `"01"` | `"01"` Operaciones (no aplica a E43/E47) |
| `indicador_monto_gravado` | no | string | `"0"` | Se ignora: el XML lleva `"0"` (XSD: `"0"` = los montos de las líneas **no** incluyen ITBIS, `"1"` = sí), porque `precio_unitario` se toma **sin ITBIS** y el ITBIS se suma encima. Para precios con ITBIS usa `precios_incluyen_itbis`. Solo `strict_input` respeta el valor enviado (E31/32/33/34/41/45) |
| `precios_incluyen_itbis` | no | bool | `false` | `true` = cada `precio_unitario` ya trae el ITBIS (precio de góndola) y el XML sale con `IndicadorMontoGravado = 1`. Solo E31, E32, E33 y E34 (otro tipo → 422). El total es la suma exacta de las líneas (7 × 25.00 = 175.00); los montos gravados se sacan **por tasa**, como la DGII (`round(suma / 1.18, 2)`), y el ITBIS es la diferencia. `factura_items.subtotal` guarda igual la base **sin** ITBIS. Lo usa el POS ([specs/pos.md](../specs/pos.md), F4). También en `POST /api/facturas/preview`. No se lee de `indicador_monto_gravado` a propósito: un front viejo mandaba ese en `"1"` con precios sin ITBIS |
| `comprador` | no | object | del cliente | Sobrescribe datos del comprador (ver abajo) |
| `totales` | no | object | calculado | Sobrescribe tasas/totales (ver abajo) |
| `e_ncf` | no | string | autodispensado | Forzar un e-NCF específico (normalmente NO enviar) |
| `date` | no | string | ahora | Fecha de registro en DB (`YYYY-MM-DD H:i:s`) |
| `strict_input` | no | bool | `false` | Si `true`, usa `totales`/`comprador` tal cual se envían, sin mezclar |

#### Campos de pago opcionales (crédito)

`fecha_limite_pago`, `termino_pago`, `tipo_cuenta_pago`, `numero_cuenta_pago`, `banco_pago`, `fecha_desde`, `fecha_hasta`, `total_paginas`.

### Cantidad y precio de las líneas

- `cantidad` (o `quantity`): mayor que 0 y **hasta 2 decimales** (`CantidadItem`
  es `Decimal18D1or2` en el XSD). Si la unidad de la línea no admite fracciones
  (`permite_decimales = false`: Unidad, Caja, Par…) tiene que ser entera; una
  línea sin `unidad_medida` no se juzga por unidad. Si no se cumple responde
  **422** con el texto para el usuario (p. ej. `"Línea 2: la cantidad admite
  hasta 2 decimales."`) **antes** de reservar el e-NCF. No se redondea en
  silencio: 1.125 se rechaza, no se firma como 1.13.
- `precio_unitario` (o `amount`): se redondea a **4 decimales**
  (`PrecioUnitarioItem` es `Decimal20D1or4`).
- Las dos se normalizan **una sola vez**, antes del descuento del cliente, los
  totales, el XML y el guardado (`EcfItemMapper::normalizarCantidadPrecio`):
  `MontoItem = round(cantidad × precio, 2) − descuento` sale de los mismos
  valores que imprime el XML y que quedan en `factura_items`
  (`quantity` DECIMAL(12,3), `amount` DECIMAL(18,4)).
- Aplica igual a `POST /api/facturas/preview`.
- `strict_input` (set de pruebas DGII) no pasa por esta validación ni por el
  redondeo: `cantidad_raw` / `precio_unitario_raw` y los montos del set van tal cual.

---

## Lo que el backend rellena solo

El front NO necesita calcular nada de esto:

- **`totales`** — Se calcula desde los items: monto gravado por tasa, ITBIS (18% si `indicador_facturacion=1`, 16% si `=2`, 0% si `=3`, exento si `=4`), monto exento y monto total. Solo envía `totales` si quieres forzar tasas distintas a las default (`itbis1:18, itbis2:16, itbis3:0`).
- **`comprador`** — Se toma del registro del cliente (`client_id`): `rnc`, `razon_social`, `direccion`, `municipio`, `provincia`, `correo`, `contacto`. Solo envía `comprador` para sobrescribir un campo puntual (ej. otro RNC).
- **Retención E41/E47** — Si no envías `monto_itbis_retenido`/`monto_isr_retenido`, el API los calcula (E41: ITBIS por tasa; E47: 27% ISR).
- **`e_ncf`** — La secuencia NCF se asigna sola según `tipo_ecf` y ambiente activo.

> **Importante E31:** el cliente (`client_id`) debe tener RNC en su registro. Si no, devuelve 422. Puedes suplirlo con `comprador.rnc`.

### Objeto `comprador` (override)

Campo de nombre es **`razon_social`** (no `nombre`). Campos aceptados:

| Campo | Descripción |
|-------|-------------|
| `rnc` | RNC del comprador (11 u 9 dígitos) |
| `razon_social` | Nombre/razón social |
| `identificador_extranjero` | Para comprador no residente (E46/E47), en vez de `rnc` |
| `direccion`, `municipio`, `provincia`, `correo`, `contacto` | Datos adicionales |

## Tabla de tipos e-CF

| Código | Nombre |
|--------|--------|
| `31` | Factura de Crédito Fiscal |
| `32` | Factura de Consumo (≥250k → DGII directo; <250k → RFCE) |
| `33` | Nota de Débito |
| `34` | Nota de Crédito |
| `41` | Comprobante de Compras |
| `43` | Gastos Menores |
| `44` | Regímenes Especiales |
| `45` | Gubernamental |
| `46` | Comprobante de Exportaciones |
| `47` | Comprobante para Pagos al Exterior |

## `indicador_facturacion` por tipo de ITBIS

| Valor | Significado |
|-------|-------------|
| `1` | Gravado ITBIS 18% |
| `2` | Gravado ITBIS 16% |
| `3` | Tasa cero (exportaciones) |
| `4` | Exento |

## `indicador_bien_servicio`

| Valor | Significado |
|-------|-------------|
| `1` | Bien |
| `2` | Servicio |

---

## E31 — Factura de Crédito Fiscal

B2B. Requiere RNC del comprador.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "31",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "indicador_monto_gravado": "0",
  "comprador": {
    "rnc": "131880681",
    "razon_social": "EMPRESA COMPRADORA SRL"
  },
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 1,
      "nombre_item": "Servicio profesional",
      "indicador_bien_servicio": 2,
      "cantidad": 5,
      "unidad_medida": "43",
      "precio_unitario": 1500.00
    }
  ],
  "totales": {
    "itbis1": "18",
    "itbis2": "16",
    "itbis3": "0"
  }
}
```

**Notas:**
- `comprador` es **opcional**: si el cliente (`client_id`) ya tiene RNC y razón social en su registro, se toman de ahí. Envía `comprador` solo para sobrescribir.
- El RNC del comprador es necesario para que DGII pueda vincular notas de crédito/débito futuras (viene del cliente o de `comprador.rnc`).
- `totales` es opcional (calculado). El ejemplo lo muestra solo para ilustrar las tasas.
- Mezcla de `indicador_facturacion` 1, 2, 3, 4 permitida en mismo comprobante.

### Retención de ISR en el E31

Una línea de **servicio** (`indicador_bien_servicio: 2`) puede llevar `isr_retencion_porcentaje`, un número de 0 a 100 con hasta 2 decimales (`10`, `"10"` y `10.5` valen; vacío y `0` = sin retención):

```json
{
  "numero_linea": 1,
  "indicador_facturacion": 1,
  "nombre_item": "Honorarios",
  "indicador_bien_servicio": 2,
  "cantidad": 1,
  "precio_unitario": 10000.00,
  "isr_retencion_porcentaje": 10
}
```

- El API calcula `MontoISRRetenido = round(base × porcentaje / 100, 2)`. La base es la de la línea **sin ITBIS y neta de descuento**: 10 000.00 al 10 % retiene 1 000.00. Con `precios_incluyen_itbis` la base es la parte sin ITBIS.
- El XML lleva por línea `Retencion/IndicadorAgenteRetencionoPercepcion = 1`, `MontoITBISRetenido` (`0.00`: la DGII lo pide con el bloque aunque solo se retenga ISR, y rechaza con el código 260 si falta) y `MontoISRRetenido`, y en el encabezado `TotalITBISRetenido` (`0.00`) y `TotalISRRetencion` (la suma de las líneas que traen **porcentaje**; un `monto_isr_retenido` a mano en otra línea no entra en esa suma, y un `totales.total_isr_retencion` que mandes reemplaza al calculado). **No** cambian `MontoTotal` ni `ValorPagar`: el formato e-CF de la DGII calcula `ValorPagar` sin restar retenciones.
- Si mandas el porcentaje **y** `monto_isr_retenido` en la misma línea, manda el porcentaje. Si mandas solo `monto_isr_retenido`, se firma tal cual.
- La 607 ya toma `TotalISRRetencion` del XML firmado para su columna "Retención renta": estos E31 saldrán ahí con la retención y, como el e-CF no lleva la fecha de retención, con el aviso de que falta esa fecha.
- Se guarda por línea (`factura_items.isr_retencion_porcentaje` e `isr_retenido`, migración 044) y se vuelve a calcular igual si el comprobante se reenvía.
- `422`, antes de gastar el e-NCF: porcentaje que no es un número de 0 a 100 con hasta 2 decimales, porcentaje en una línea de producto, o porcentaje en un tipo que no sea E31. E33 y E34 admiten lo mismo en el XSD, pero todavía no se habilitan.
- Fuente: *Formato Comprobante Fiscal Electrónico (e-CF) V1.0* de la DGII (el bloque `Retencion` y `TotalISRRetencion` son "condicionales a que exista retención"). Las consultas técnicas 14/2024 y 23/2025 aclaran que el Estado no aplica el 5 % a un proveedor con e-CF aceptado (Ley 32-23); las demás retenciones siguen vigentes, así que el porcentaje lo decide quien emite.

---

## E32 — Factura de Consumo

B2C. Sin comprador identificado. Dos flujos según monto total:
- **≥ RD$250,000**: envío directo a DGII certecf, retorna `track_id`
- **< RD$250,000**: flujo RFCE vía `fc.dgii.gov.do`, retorna `rfce_track_id`. En producción la DGII solo recibe ese resumen; el XML íntegro queda firmado en la factura (`GET /api/facturas/{id}/xml`). Subirlo al portal fue un paso de la certificación, no de la operación.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "32",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "indicador_monto_gravado": "0",
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 1,
      "nombre_item": "Producto A",
      "indicador_bien_servicio": 1,
      "cantidad": 2,
      "unidad_medida": "43",
      "precio_unitario": 1200.00
    }
  ],
  "totales": {
    "itbis1": "18",
    "itbis2": "16",
    "itbis3": "0"
  }
}
```

---

## E33 — Nota de Débito

Modifica (aumenta) una factura E31 previa. Requiere `informacion_referencia`.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "33",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "indicador_monto_gravado": "0",
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 1,
      "nombre_item": "Ajuste de cargo",
      "indicador_bien_servicio": 2,
      "cantidad": 1,
      "unidad_medida": "43",
      "precio_unitario": 500.00
    }
  ],
  "informacion_referencia": {
    "ncf_modificado": "E310000000321",
    "rnc_otro_contribuyente": null,
    "fecha_ncf_modificado": "27-05-2026",
    "codigo_modificacion": "3",
    "razon_modificacion": "Nota de debito por ajuste de monto"
  },
  "totales": {
    "itbis1": "18",
    "itbis2": "16",
    "itbis3": "0"
  }
}
```

**Notas:**
- `ncf_modificado`: e-NCF del E31 original (debe estar ACEPTADO en DGII). XSD: 11 a 19 caracteres.
- `rnc_otro_contribuyente`: **siempre null** en ambiente certecf — si se envía el RNC, DGII retorna error 614
- `fecha_ncf_modificado`: `FechaEmision` del e-CF original, `dd-mm-aaaa` (también se acepta `aaaa-mm-dd`). No puede ser posterior a la nota.
- `codigo_modificacion` (catálogo DGII `CodigoModificacionType`): `"1"`=Anula el NCF modificado, `"2"`=Corrige texto del comprobante modificado, `"3"`=Corrige montos del NCF modificado, `"4"`=Reemplazo de un NCF emitido en contingencia, `"5"`=Referencia factura de consumo electrónica
- `razon_modificacion`: opcional en el XSD, máx. 90 caracteres. Vacía → el backend pone un texto por defecto (salvo `strict_input`).

**Validación antes de reservar el e-NCF** (`InformacionReferencia::normalizar`, ruta app): si
`informacion_referencia` falta o no cumple lo anterior, la emisión responde `422` sin
dispensar número. Si la factura original está en la base, además debe estar aceptada,
ser del mismo `client_id` y su fecha coincidir con `fecha_ncf_modificado`. En la ruta de
integración el builder valida los campos obligatorios igual que antes (mismo mensaje).

---

## E34 — Nota de Crédito

Modifica (reduce) una factura E31 previa.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "34",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "indicador_nota_credito": "0",
  "indicador_monto_gravado": "0",
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 1,
      "nombre_item": "Descuento aplicado",
      "indicador_bien_servicio": 1,
      "cantidad": 1,
      "unidad_medida": "43",
      "precio_unitario": 75.00
    }
  ],
  "informacion_referencia": {
    "ncf_modificado": "E310000000321",
    "rnc_otro_contribuyente": null,
    "fecha_ncf_modificado": "27-05-2026",
    "codigo_modificacion": "3",
    "razon_modificacion": "Nota de credito por ajuste de monto"
  },
  "totales": {
    "itbis1": "18",
    "itbis2": "16",
    "itbis3": "0"
  }
}
```

**Notas:**
- `indicador_nota_credito` (XSD `IndicadorNotaCreditoType`): `"0"` = la nota se emite dentro de los **30 días calendario** de la factura modificada, `"1"` = después. Si no se envía, la ruta app lo calcula con `fecha_emision` y `fecha_ncf_modificado` (en `strict_input` no se deriva).
- `rnc_otro_contribuyente`: **siempre null** (igual que E33)
- `informacion_referencia`: mismas reglas y validación que en E33.
- El monto total de la nota no puede pasar del **saldo** de la factura referenciada (su total + notas de débito − notas de crédito previas aceptadas o en proceso en la DGII; ver `GET /api/facturas/modificables`). Si pasa, `422`. Así el reporte de ventas y el dashboard, que **restan** el E34, nunca restan más de lo vendido.
- **Inventario.** Una nota de crédito devuelve al almacén las líneas con `product_id` de un Bien (movimiento `DEVOLUCION`, sin revisar existencia), pero **a lo sumo lo que sacó la factura referenciada** según el libro de inventario (menos lo que ya devolvieron otras notas de esa factura), producto por producto. Si esa factura nunca movió existencia (de antes del inventario, o con líneas libres), la nota se emite igual y no devuelve nada; si no está en la base (un NCF de papel), no se recorta. Detalle y registro en el log en [../modules/inventario.md](../modules/inventario.md#la-devolución-nunca-supera-lo-que-el-libro-tiene-sacado).

---

## E41 — Comprobante de Compras

Para registrar compras a proveedores. DGII actúa como agente de retención.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "41",
  "fecha_emision": "27-05-2026",
  "tipo_pago": 1,
  "indicador_monto_gravado": "0",
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 1,
      "nombre_item": "Compra de insumos",
      "indicador_bien_servicio": 1,
      "cantidad": 10,
      "unidad_medida": "43",
      "precio_unitario": 800.00,
      "indicador_agente_retencion_percepcion": "1",
      "monto_itbis_retenido": 1440.00,
      "monto_isr_retenido": 0.00
    }
  ],
  "totales": {
    "itbis1": "18",
    "itbis2": "16",
    "itbis3": "0",
    "total_itbis_retenido": 1440.00,
    "total_isr_retencion": 0.00
  }
}
```

**Notas:**
- `indicador_agente_retencion_percepcion`: requerido por item. `"1"`=Agente de retención
- `monto_itbis_retenido`: ITBIS retenido = base × tasa (18% para ind_fact=1, 16% para ind_fact=2)
- `monto_isr_retenido`: ISR retenido (normalmente 0 para compras locales)
- Si no se envían, el API los calcula automáticamente

---

## E43 — Gastos Menores

Para gastos pequeños sin RNC del proveedor. Solo items exentos.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "43",
  "fecha_emision": "27-05-2026",
  "tipo_pago": 1,
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 4,
      "nombre_item": "Compra de papeleria",
      "indicador_bien_servicio": 1,
      "cantidad": 3,
      "unidad_medida": "43",
      "precio_unitario": 150.00
    }
  ]
}
```

**Notas:**
- `indicador_facturacion` debe ser `4` (exento) — no se grava ITBIS
- Sin `totales` — no aplican tasas de ITBIS
- Sin `tipo_ingresos` ni `comprador`

---

## E44 — Regímenes Especiales

Para empresas en zonas francas u otros regímenes especiales. Solo items exentos.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "44",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 4,
      "nombre_item": "Producto en régimen especial",
      "indicador_bien_servicio": 1,
      "cantidad": 5,
      "unidad_medida": "43",
      "precio_unitario": 3000.00
    }
  ]
}
```

**Notas:**
- `indicador_facturacion` debe ser `4` (exento)
- Sin `totales` de ITBIS

---

## E45 — Gubernamental

Para ventas al gobierno. Igual estructura que E31 pero sin `comprador`.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "45",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "indicador_monto_gravado": "0",
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 1,
      "nombre_item": "Servicio gubernamental",
      "indicador_bien_servicio": 2,
      "cantidad": 1,
      "unidad_medida": "43",
      "precio_unitario": 5000.00
    }
  ],
  "totales": {
    "itbis1": "18",
    "itbis2": "16",
    "itbis3": "0"
  }
}
```

---

## E46 — Comprobante de Exportaciones

Para ventas al exterior. Solo tasa cero (`indicador_facturacion: 3`). Sin ITBIS.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "46",
  "fecha_emision": "27-05-2026",
  "tipo_ingresos": "01",
  "tipo_pago": 1,
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 3,
      "nombre_item": "Mercaderia exportada",
      "indicador_bien_servicio": 1,
      "cantidad": 10,
      "unidad_medida": "43",
      "precio_unitario": 2500.00
    }
  ],
  "totales": {
    "itbis3": "0"
  }
}
```

**Notas:**
- `indicador_facturacion` debe ser `3` (tasa cero)
- `totales` solo acepta `itbis3: "0"` — no `itbis1`, no `itbis2`, no `monto_exento`

---

## E47 — Comprobante para Pagos al Exterior

Para pagos a personas o empresas no residentes. ISR retenido obligatorio por item.

```json
{
  "client_id": 3511,
  "user_id": 2,
  "tipo_ecf": "47",
  "fecha_emision": "27-05-2026",
  "tipo_pago": 1,
  "items": [
    {
      "numero_linea": 1,
      "indicador_facturacion": 4,
      "nombre_item": "Servicio de consultoría exterior",
      "indicador_bien_servicio": 2,
      "cantidad": 1,
      "unidad_medida": "43",
      "precio_unitario": 10000.00,
      "indicador_agente_retencion_percepcion": "1",
      "monto_isr_retenido": 2700.00
    }
  ],
  "totales": {
    "total_isr_retencion": 2700.00
  }
}
```

**Notas:**
- `indicador_bien_servicio` **debe ser `2` (Servicio)** — bienes no permitidos (error 294)
- `indicador_facturacion` debe ser `4` (exento de ITBIS)
- `monto_isr_retenido` requerido por item (típicamente 27% del monto base)
- **No** incluir `monto_itbis_retenido` — solo ISR aplica
- Sin `tipo_ingresos`

---

## Respuesta exitosa — `POST /api/facturas`

HTTP `200` con `status: true`. El front debe guardar `factura_id` (para PDF/XML/estado) y mostrar `e_ncf`.

```json
{
  "status": true,
  "data": {
    "factura_id": 1154,
    "e_ncf": "E310000000335",
    "track_id": "fb2e8a7e-18f1-442c-82b1-9d337b376f9d",
    "estado_dgii": "ENVIADO",
    "codigo_seguridad": "nAOIob",
    "total": 8850.00,
    "tipo_ecf": "31",
    "ambiente": "certecf",
    "fecha_emision_dgii": "27-05-2026",
    "dgii_response": { }
  }
}
```

| Campo | Descripción |
|-------|-------------|
| `factura_id` | ID interno — úsalo en `/pdf`, `/xml`, `/estado` |
| `e_ncf` | e-NCF asignado (ej. `E310000000335`) |
| `track_id` | ID de seguimiento DGII (null en E32 RFCE) |
| `estado_dgii` | `ENVIADO` recién emitido; consultar `/estado` para el final |
| `codigo_seguridad` | Código de seguridad del comprobante (va en el QR/PDF) |
| `total` | Monto total con ITBIS |
| `ambiente` | `certecf` (cert) o producción |
| `dgii_response` | Respuesta cruda de DGII (debug) |

Para **E32 RFCE (<250k)** el campo relevante es `rfce_track_id` y `estado_dgii` = `"RFCE_ACEPTADO"` (sin `track_id`). El XML firmado se obtiene en `GET /api/facturas/{factura_id}/xml`.

### Respuesta de error

HTTP `4xx`/`5xx` con `status: false` y un mensaje en `error`. El texto está
pensado para mostrarse tal cual al usuario (español llano, sin nombres de campos):

```json
{ "status": false, "error": "Este cliente no tiene RNC ni cédula, y la factura de crédito fiscal los necesita. Agrégale el RNC o emite una factura de consumo." }
```

Códigos comunes: `400` JSON inválido · `422` validación (tipo_ecf, client_id, items, unidad de medida, cantidad de una línea, RNC faltante, datos de la nota E33/E34, total que no se pudo calcular, rechazo de la DGII, y existencia insuficiente cuando la empresa bloquea las ventas sin existencia: `codigo` `STOCK_INSUFICIENTE` con `data.faltantes`, ver [más abajo](#422-por-existencia-insuficiente-solo-con-el-bloqueo-encendido); y una línea sin producto del catálogo cuando la empresa bloquea las ventas sin existencia: `codigo` `LINEA_SIN_PRODUCTO` con `data.lineas`, ver [más abajo](#422-por-línea-sin-producto-solo-con-el-bloqueo-encendido)) · `404` cliente no encontrado · `502` fallo en emisión DGII: sin `data` no se guardó nada; con `data` la factura quedó guardada sin confirmación (ver abajo) · `500` error interno no manejado (`error_id`, sin `data`).

En un `502` el texto depende del caso: los que el usuario puede resolver o
reportar (rango e-NCF agotado, emisor o certificado sin configurar) traen su
propio mensaje (`EcfUsuarioException`); el
resto es un texto genérico. El detalle técnico no va en la respuesta: queda en
el `error_log` y en el audit log (`error_message`). Los integradores
(`/api/integracion/*`) siguen recibiendo el texto técnico.

Si la empresa tiene la emisión **bloqueada por falta de pago** (módulo Cobros de tenants), el `502` trae el texto de bloqueo que configura soporte y
`"codigo": "EMISION_BLOQUEADA_PAGO"`, sin `data`: no se guardó nada (el candado corre antes de reservar el e-NCF). La pantalla de la app muestra ese texto
tal cual. Ver [Bloqueo de la emisión](../modules/cobros.md#bloqueo-de-la-emisión).

#### `502` con la factura guardada (envío sin confirmar)

La fila se guarda **antes** de enviar el e-CF a la DGII (write-ahead). Si el envío o
la confirmación fallan (timeout, la DGII responde HTML, la base se cae después de la
respuesta), la factura queda guardada en `ENVIO_INCIERTO`, o en `PENDIENTE_ENVIO` si ni
eso se pudo escribir, y la respuesta trae `data`:

```json
{
  "status": false,
  "error": "No se pudo confirmar si la DGII recibió la factura E310000000123. No la emitas de nuevo: ya quedó guardada. Búscala en Facturación con el filtro Pendientes y, si sigue sin confirmar, avisa a soporte con ese número.",
  "data": { "factura_id": 41, "e_ncf": "E310000000123", "tipo_ecf": "31", "estado_dgii": "ENVIO_INCIERTO" }
}
```

- `data.factura_id` es la fila guardada: el front abre su detalle ("Ver factura").
- Un `502` **sin** `data` es un fallo antes del envío: nada llegó a la DGII y se puede
  reintentar. Incluye `'No se pudo asignar el número de comprobante. Inténtalo de
  nuevo.'`: otra fila ya tiene ese e-NCF y el reintento toma el siguiente.
- `422` `'El RNC del emisor que viene en la factura (…) no es el de esta empresa (…)…'`: el body
  trae `emisor.rnc` (lo manda el set de pruebas DGII, `strict_input`) y no es el RNC de
  `emisor_config`. Se corta antes de tomar el número: una empresa nunca emite con el RNC de otra.
- `422` `'No se pudo calcular el total de la factura. Revisa las líneas e inténtalo de
  nuevo.'`: un `strict_input` cuyo `totales` no trae un `monto_total` numérico. Se
  corta antes de tomar el número.
- La app no reenvía una factura sin confirmar: `POST /api/facturas/{id}/reenviar` responde
  `409`. Las facturas sin confirmar las resuelve soporte
  ([../integrations/dgii-ecf.md](../integrations/dgii-ecf.md)).

#### `422` por existencia insuficiente (solo con el bloqueo encendido)

Cada empresa decide si bloquea las ventas sin existencia («Bloquear ventas sin existencia»;
**apagado por defecto**, y `GET /api/branding` lo trae como `inventario_estricto`). Con el bloqueo
**encendido**, `POST /api/facturas` revisa la existencia **antes de armar el payload y de reservar
el e-NCF**; si una línea pide más de lo que hay, responde `422` y **no emite nada**: no se consume un
e-NCF (el contador de la serie no se mueve), no se guarda ninguna fila y no se manda nada a la DGII.

```json
{
  "status": false,
  "error": "No hay existencia suficiente de «Cemento gris»: pides 5 y hay 2.",
  "codigo": "STOCK_INSUFICIENTE",
  "data": { "faltantes": [
    { "product_id": 12, "nombre": "Cemento gris", "sku": "CEM-01", "unidad_medida": "43",
      "solicitado": 5, "disponible": 2, "faltante": 3 } ] }
}
```

- Es el mismo cuerpo que el de las facturas simples; el significado de cada campo, la comparación en
  milésimas y el resto del contrato están en
  [inventario.md](inventario.md#el-rechazo-por-existencia-http-422). Un `product_id` que no existe o
  una cantidad ≤ 0 dan un `422` llano, sin `codigo` ni `data`.
- Se revisan las líneas con `product_id` (el vínculo con el catálogo) de un **Bien**, en todos los
  tipos **menos E34 y E41**: son entradas de mercancía y nunca se revisan. Los servicios y las líneas
  sin `product_id` tampoco se revisan por existencia (las sin `product_id` las rechaza otra regla:
  [`422` por línea sin producto](#422-por-línea-sin-producto-solo-con-el-bloqueo-encendido)).
  Corre también con `strict_input`.
- **El reenvío no se revisa:** `POST /api/facturas/{id}/reenviar` nunca responde este `422` (es una
  obligación fiscal por mercancía ya vendida).
- La existencia **no baja al guardar** sino cuando la DGII responde (como siempre). Entre la revisión
  y ese descuento pasa lo que tarde la DGII (más de 30 s si va lenta), y dos ventas de la última unidad
  dentro de esa ventana pueden pasar las dos ([../modules/inventario.md](../modules/inventario.md#cuándo-se-revisa-y-cuándo-baja-la-existencia)).
- Si la revisión misma falla (la base no responde), no se rechaza: la factura sigue y el fallo queda
  en el log del servidor.
- El rechazo deja una fila `EMIT` con `success=0` y `faltantes` en la bitácora
  ([../modules/auditoria.md](../modules/auditoria.md)).
- Con el bloqueo **apagado**, nada de esto aplica: la factura se emite y la existencia puede quedar
  en negativo.

#### `422` por línea sin producto (solo con el bloqueo encendido)

Con el mismo bloqueo **encendido**, cada línea de la factura tiene que ser de un producto del
catálogo (`product_id`): una línea escrita a mano no mueve el inventario. `POST /api/facturas` lo
revisa junto a la existencia, **antes de armar el payload y de reservar el e-NCF**; si una línea no
tiene producto responde `422` y **no emite nada** (no se consume un e-NCF, no se guarda ninguna fila
y no se manda nada a la DGII). Misma forma que el de existencia:

```json
{
  "status": false,
  "error": "La línea 2 («Tornillo») no tiene producto del catálogo. Con el bloqueo de ventas sin existencia activo, cada línea tiene que ser de un producto del catálogo.",
  "codigo": "LINEA_SIN_PRODUCTO",
  "data": { "lineas": [ { "linea": 2, "descripcion": "Tornillo" } ] }
}
```

- `linea` es la posición (desde 1) en `items`; con varias, el mensaje dice «Las líneas 1, 2 y 3 …».
  Sin producto es `product_id` ausente, `null`, vacío, `0` o algo que no es un entero positivo. La
  descripción sale de `nombre_item` (o `descripcion`).
- **Exentos:** E34 y E41 (entradas de mercancía) y el reenvío de un rechazado. Corre también con
  `strict_input`. Un cargo que no es mercancía (flete, instalación) se emite como un **servicio del
  catálogo**.
- Si la revisión misma falla (falta el archivo de la regla, error inesperado), no se rechaza: la
  factura sigue y el fallo queda en el log (`[inventario] no se pudo revisar las lineas sin producto
  del e-CF tipo …`).
- El rechazo deja una fila `EMIT` con `success=0` y `lineas` en la bitácora
  ([../modules/auditoria.md](../modules/auditoria.md)).
- Con el bloqueo **apagado**, nada de esto aplica. Detalle y la regla equivalente de las facturas
  simples: [../modules/inventario.md](../modules/inventario.md#solo-productos-del-catálogo).

---

## Flujo recomendado para el front

1. `POST /api/facturas` con el payload mínimo → recibe `factura_id`, `e_ncf`, `estado_dgii`. Un `502` con `data.factura_id` es una factura guardada sin confirmar: no reintentar; mostrar el texto (pide no emitirla de nuevo) y ofrecer "Ver factura" con `data.factura_id`. Un timeout del lado del front se trata igual: revisar el filtro `pendiente` antes de volver a emitir.
2. (Opcional) Polling a `GET /api/facturas/{factura_id}/estado` hasta `ACEPTADO`/`RECHAZADO`.
3. Mostrar/descargar PDF: `GET /api/facturas/{factura_id}/pdf` (o `?format=base64` para incrustar).
4. E32 RFCE: nada más. El XML firmado queda disponible en `GET /api/facturas/{factura_id}/xml` por si la DGII lo pide.

> Para previsualizar el PDF **antes** de emitir (sin consumir secuencia NCF), usa `POST /api/facturas/preview` con `client_id` + `items` (+ `tipo_ecf`, `ncf` opcionales). Devuelve el PDF en base64.

## Consultar estado DGII

```
GET /api/facturas/{factura_id}/estado
X-API-KEY: <key>
```

`estado_dgii` posibles valores: `PENDIENTE_ENVIO`, `ENVIO_INCIERTO`, `ENVIADO`, `ACEPTADO`, `ACEPTADO_CONDICIONAL`, `EN_PROCESO`, `RECHAZADO`, `NO_ENCONTRADO`, `ERROR`, y sus `RFCE_*`. La respuesta incluye `secuencia_utilizada` (ver "Manejo de RECHAZADO" arriba). Para una fila en vuelo, o `ENVIADO` sin `track_id`, no consulta a la DGII: responde el estado guardado con `en_vuelo` y `nota` (ver "Filas sin veredicto" arriba).
