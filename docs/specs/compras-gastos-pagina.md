# Compras y gastos en una página, E31 «solo el total» y envío diferido a la DGII

Fecha: 2026-12-12. Estado: **diseño aprobado; las tres entregas están implementadas (2026-12-12) y falta verificarlas en Demo Fiscalo (Task V)**. Tres entregas en orden: **A** (solo front) → **B** (API)
→ **C** (front, sobre B). **B se despliega a mano y primero**: hasta que esté en producción, el front no ofrece el
interruptor ni el botón (los gobierna la bandera `gastos_envio_diferido` de `GET /api/branding`).

Repos: el front es `fiscalo-react` (`C:\Users\omare\Documents\facturacion\fiscalo-react`, rama `main`); la API es este repo.

## Qué se pidió y por qué

Tres pedidos, en las palabras del usuario (resumidas):

1. "En vez de un modal quiero que sea en una página, para registrar gastos y compras."
2. "Si lo que se va a registrar es un E31 de un proveedor, no obligar al usuario a poner los detalles, solo el monto total."
3. "Un switch «Emitir a la DGII»: si no es un E31, permitir crear el comprobante pero sin enviarlo a la DGII; en el listado,
   un botón tipo «Enviar a la DGII» en verde."

Por qué: un E31 de alquiler, luz o internet no tiene nada que detallar y la tabla de líneas estorba; y un comprobante
propio (E41, E43, E47) se quiere poder preparar sin gastar su e-NCF hasta revisarlo y enviarlo.

La frase del interruptor decía «si está **encendido**»; se leyó «**apagado**» (lo único que cuadra con «sin enviarlo») y el
usuario aprobó el diseño con esa lectura. Los recibidos E33 y E34 tampoco van a la DGII: el interruptor no aparece en E31,
E33 ni E34 (el pedido solo nombraba el E31).

## Metas, no metas y lo que sería un fracaso

- **Metas.** Registrar compras y gastos en una página con las mismas validaciones de hoy; un E31 se registra con total,
  ITBIS y servicio/bien; un comprobante propio puede quedar guardado sin enviar y enviarse después desde el listado.
- **No metas.** No se editan ni se borran compras o gastos (hoy tampoco se puede). El modo «solo el total» no tiene campo
  «concepto». E33, E34 y los gastos menores (E43) conservan sus líneas obligatorias. No se toca el guard del servidor
  (`DGII_ECF_EMISSION_ENABLED`) ni el write-ahead de facturas. El formulario no ofrece «Dejar como borrador». Un gasto en
  `ERROR` no se reenvía desde la pantalla.
- **Anti-metas** (fracaso aunque todo «funcione»): que un comprobante se envíe dos veces; que uno sin enviar salga en el
  606; que el interruptor apagado envíe de todos modos (API vieja con front nuevo); que el ITBIS quede en 0 sin que la
  persona lo vea.

## Entrega A: la página y el E31 «solo el total» (solo front)

```
← Compras
Registrar compra                          [Cancelar] [Registrar]
┌ Comprobante ─────────────────────────────────────────┐
│ Tipo [E31 · Crédito Fiscal (recibido) ▾]              │
│ NCF del proveedor […]            Fecha [12/12/2026]   │
│ Proveedor [buscar…]                                   │
│ Tipo de Costos y Gastos [03 - Arrendamientos ▾]       │
└───────────────────────────────────────────────────────┘
┌ Monto ─────────────────────────────── Detallar líneas ┐
│ Total [127,500.00]    ITBIS [19,449.15]               │
│ (● Servicio ○ Bien)   Sin detalle no se suma inventario│
└───────────────────────────────────────────────────────┘
```

- **Vistas nuevas** `gasto-nuevo` y `compra-nueva`, subvistas de `gastos` y `compras` (heredan menú, módulo RBAC `gastos` y
  buscador). `GastoFormModal` desaparece; su lógica (Zod, unidades, secuencias, inventario) pasa íntegra a una vista
  `GastoFormView` con `categoria`. «Registrar gasto/compra» y «Nueva ▸ Gasto menor / Compra» navegan a la vista; el
  `autoNew` y la señal `nuevo` de Gastos y Compras se quitan (Cobros y el conduce siguen usándola).
- **Al guardar** se vuelve al listado reemplazando la entrada del historial («atrás» no regresa al formulario ya enviado) y
  se abre el detalle del registro creado, como hoy. Ese payload no se repite al ir atrás/adelante.
- **Aviso de salida** con lo escrito (el mismo de las facturas), sin «Dejar como borrador».
- **E31 → modo «Solo el total» por defecto**, con el enlace «Detallar líneas» (y «Solo el total» para volver). Los demás
  tipos no tienen el modo: siempre líneas. Cada modo conserva su estado al alternar; solo se envía el del modo activo.

| Campo (modo «solo el total») | Regla |
|---|---|
| Total | Obligatorio, > 0. Es el de la factura, con el ITBIS dentro. |
| ITBIS | Opcional (vacío = 0), ≥ 0 y menor que el total (la base `total − ITBIS` debe ser > 0). |
| Servicio / Bien | Servicio por defecto. Separa los campos 8 y 9 del 606. |
| Línea que viaja | Una sola: descripción «Factura <NCF>», cantidad 1, unidad 43, importe `r2(total − ITBIS)`, `itbis_amount` = lo escrito, `indicador_bien_servicio` = lo elegido. La API calcula subtotal, ITBIS y total desde ella. |
| Inventario | No se mueve (no hay producto). «Detallar líneas» abre la tabla de hoy, con el buscador de productos. |

Se mantienen: Tipo de Costos y Gastos obligatorio, NCF `E31` + 10 dígitos, fecha, proveedor con RNC.

## Entrega B: la API

**`POST /api/gastos`** acepta `emitir` (booleano, por defecto `true`). Solo cuenta en E41/E43/E47 (en E31/E33/E34 se
ignora). Con `false` guarda `estado_dgii = PENDIENTE_EMISION`, `ncf` nulo, sin llamar a la DGII, sin gastar número y sin
exigir rango; responde 201 **sin** `aviso` (no es un fallo). Es lo que hoy hace el guard apagado, pero por documento.

**`POST /api/gastos/{id}/emitir`** (sin cuerpo) envía un gasto «Por emitir»:

| Situación | Respuesta | Estado del gasto |
|---|---|---|
| No existe | 404 | — |
| Recibido (E31/E33/E34) | 409, «lo emitió el proveedor» | sin cambio |
| No está «Por emitir» (ya enviado, `ERROR`…) | 409 | sin cambio |
| Se guardó en otro ambiente que el activo | 409 | sin cambio |
| Envío apagado en el servidor (guard) | 409, texto llano | sin cambio |
| Otro envío del mismo gasto en curso | 409 | — |
| Falla antes de llegar a la DGII (`EcfUsuarioException`: rango agotado, emisor sin configurar) | 422, texto llano | sigue «Por emitir» |
| Falla dudosa (red, DGII, servidor) | 502, «no lo envíes de nuevo: avisa a soporte» | **`ERROR`** |
| Enviado | 200 con el gasto (`ncf`, `track_id`, estado de la DGII) | el que devuelve la DGII |

Reglas del envío:

- **Reclamo atómico antes de llamar a la DGII:** `UPDATE gastos SET estado_dgii = 'ERROR', respuesta_dgii = <marca>
  WHERE id = ? AND estado_dgii = 'PENDIENTE_EMISION' AND ncf IS NULL`. Cero filas = otro envío lo tomó (409). Dos clics
  dan un solo envío; si el proceso muere a mitad, el gasto queda en `ERROR` y no se reenvía a ciegas. Al terminar se
  escribe el resultado real (o se devuelve a `PENDIENTE_EMISION` si la falla fue de las que no llegan a la DGII).
- **Fecha:** la `FechaEmision` del e-CF es el día del envío y `gastos.fecha` se actualiza a ese día, para que el 606
  declare la fecha del comprobante que la DGII conoce. El e-NCF también se asigna al enviar.
- **Inventario:** ya se movió al registrar (como hoy con «por emitir»); enviar no lo toca.
- **Bitácora:** `audit_logs`, módulo `gastos`, acción `EMIT`, con el id del gasto.
- **Sin migración:** `PENDIENTE_EMISION` y `ERROR` ya son valores de `estado_dgii` (migración 028). No hay estado nuevo.
- **RBAC:** la ruta cuelga del segmento `gastos`, ya mapeado al módulo `gastos` en `config/permissions.php`.

**606:** `Reporte606Model::fetchGastos` excluye `PENDIENTE_EMISION` (sin NCF no hay comprobante que declarar). `ERROR`
sigue entrando con la advertencia «comprobante sin NCF»: es el aviso para conciliar.

**Bandera:** `GET /api/branding` devuelve `gastos_envio_diferido: true` (mismo patrón que `cotizacion_descuento`).

## Entrega C: el interruptor y el botón verde (front, sobre B)

- **Interruptor «Emitir a la DGII»**: solo en E41/E43/E47; encendido al abrir la página (no se recuerda). Encendido es
  como hoy. Apagado: el cuadro «NCF a asignar» dice «Se asigna al enviarlo», el aviso de «no hay números autorizados» no
  bloquea (los números se necesitan al enviar), el botón principal dice «Registrar sin enviar» (encendido:
  «Registrar y enviar») y el cuerpo lleva `emitir: false`. Tras guardar sin enviar, aviso de éxito que dice que quedó
  pendiente de envío.
- **Botón verde «Enviar a la DGII»** (variante `success` nueva de `Btn`): en la celda Estado de cada fila «Por emitir»
  (esa columna no se pliega en pantallas angostas) y en el pie del detalle. Pide confirmación (el envío no se deshace:
  gasta un e-NCF). Acción única contra el doble clic. Éxito: aviso con el e-NCF y listados al día. Error: el texto del API.
- **Sin la bandera `gastos_envio_diferido`** no se muestran ni el interruptor ni el botón.

## Decisiones (y por qué)

- **«Solo el total» pide también ITBIS y Servicio/Bien.** El 606 los usa (campos 8, 9 y 11) y una compra guardada no se
  puede editar: un ITBIS en 0 no tendría arreglo. Es lo mínimo que hace honesta la palabra «solo».
- **Una línea por dentro, sin tocar el contrato.** `createGasto` exige al menos una línea y el 606 reparte bienes y
  servicios por línea. (El 606 tiene un respaldo para gastos sin líneas, pero manda todo a bienes salvo el E43: un
  alquiler saldría mal.)
- **Servicio por defecto en «solo el total»**: lo habitual de un E31 sin detalle (alquiler, luz, internet). Con líneas
  sigue Bien por defecto para las compras, como hoy.
- **Sin campo «concepto».** Lo aprobado fue total, ITBIS y servicio/bien; la descripción sale sola.
- **Fecha del comprobante = día del envío.** Es cuando se asigna el e-NCF y se firma; un e-CF con fecha de días atrás
  arriesga el rechazo de la DGII y desalinea el 606.
- **`ERROR` como marca del envío en curso, no un estado nuevo.** Falla cerrado (nunca se reenvía a ciegas) y no toca el 606,
  las estadísticas ni las etiquetas.
- **Bandera de capacidad.** Una API vieja ignora `emitir: false` y enviaría a la DGII un comprobante que la persona quiso
  dejar sin enviar. El front sale solo (Vercel); la API va a mano. Sin la bandera, no se ofrece.
- **Confirmación en el botón verde**: un clic perdido en una tabla densa (o en el teléfono) no debe gastar un e-NCF.
- **Solo `PENDIENTE_EMISION` se envía desde el botón.** Un gasto en `ERROR` pudo llegar a la DGII: sigue siendo «avisa a
  soporte».

## Otros caminos considerados

1. **Estado nuevo `EN_ENVIO`** para el envío en curso: descartado; `ERROR` ya falla cerrado y un estado nuevo toca el 606,
   las estadísticas y las etiquetas.
2. **Que el botón «reenvíe registrando de nuevo»** (POST `/api/gastos` otra vez): descartado; duplicaría el gasto en los
   totales y en el 606.
3. **Que la API acepte compras sin líneas, solo con totales:** descartado; cambia el contrato y el 606 las mandaría a bienes.
4. **Ofrecer siempre el interruptor y confiar en la API:** descartado; ver «Bandera de capacidad».

## Qué queda al constructor

- Los textos exactos en pantalla, en el tono de la app.
- La disposición en teléfono, dentro de las reglas responsive existentes (`docs/responsive-densidad.md`, `scripts/test-formularios-movil.ts`).
- Los colores de `.btn-success` en cada tema (claro, oscuro, marca).
- Las pruebas: reglas puras en la API (sin base de datos, como el resto de suites, y registradas en la línea base del CI) y
  lógica pura en el front (`scripts/test-*.ts`). **No se prueba en local**: la verificación contra el servidor se hace en
  Demo Fiscalo (`smhynzte_003`, tenant 5).
- Documentación: `docs/modules/gastos.md` y `docs/api/reportes-606-607.md` (API), `docs/gastos-module.md` (front).

## Límite conocido

Si el guardado final falla después de que la DGII aceptó el e-CF, el gasto queda en `ERROR` y el e-NCF solo en el log
(`[ECF GASTO] emitido pero NO guardado`). Es el mismo límite del alta con envío inmediato: el write-ahead de facturas no
está en gastos.
