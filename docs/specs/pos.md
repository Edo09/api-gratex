# POS FiscalPoint — Spec v1

| | |
|---|---|
| **Estado** | Aprobado para iniciar · 2026-10-08 |
| **URL** | `pos.fiscalpoint.com.do` (la app sigue en `app.fiscalpoint.com.do`) |
| **Repos** | `api-gratex` (backend) · `fiscalo-react` (front: segundo punto de entrada) |
| **Vertical** | Colmado / tienda: venta rápida en mostrador |
| **Piloto** | Gratex · térmica de 80 mm · catálogo de menos de 500 productos |
| **Piloto vendiendo** | **jueves 2026-11-05** (4 semanas) |
| **Lanzamiento v1** | 2026-11-19, tras 2 semanas de piloto sin incidentes fiscales |

Cada decisión de este documento salió de una pregunta respondida por el dueño del
producto (2026-10-07/08). Las que se tomaron **por defecto, sin preguntar**, están en
[§8](#8-decisiones-por-defecto--revisar) para revisarlas antes de construir.

---

## 1. Problema

Un colmado que factura con FiscalPoint tiene que usar el formulario de factura de
app.\*, pensado para oficina: cliente, ítems uno a uno, tipo de comprobante. No hay
escáner, ni cálculo de devuelta, ni control de caja. Con el cliente delante eso no
funciona, así que el negocio factura con otro sistema o a mano, o no factura.

Además, el dueño no tiene cómo controlar al cajero: no hay apertura ni cierre de
caja, ni cuadre del efectivo contra lo vendido.

**Evidencia:** la petición viene del negocio, con un POS de la competencia como
referencia (captura "DEMO F2"). No hay datos de uso: el piloto los produce. Por eso
las metas de [§10](#10-métricas-de-éxito) son hipótesis y se ajustan tras el piloto.

## 2. Objetivos

1. **Cobrar rápido.** Mediana de **15 s o menos** desde el primer artículo hasta la
   respuesta de emisión, en ventas de hasta 3 artículos (por toque; ver decisión 6).
2. **Cero errores fiscales.** 0 ventas rechazadas por la DGII. El total impreso, el
   total del e-CF y el precio de góndola × cantidad coinciden **al centavo**.
3. **Caja controlada.** El 100 % de los turnos cierran con conteo y diferencia
   calculada, y cada diferencia tiene **un** responsable.
4. **Ninguna venta duplicada** ni e-NCF gastado por reintentos de red.
5. **Negocio.** El POS se activa por tenant y se vende como complemento.
   Hipótesis: 3 tenants usándolo a 60 días del lanzamiento v1.

## 3. Fuera de alcance (v1)

| Qué | Por qué no ahora | Cuándo |
|---|---|---|
| Fiado / cuentas por cobrar | No existe CxC en el sistema. Fiar sin llevar el saldo es peor que no fiar | Fase 2 |
| Órdenes en espera (C001/C002) | No es crítico para el piloto | Fase 2 |
| Pago mixto (efectivo + tarjeta) | Una forma de pago por venta cubre el piloto | Fase 2 |
| Retiros / entradas de efectivo | Decisión de producto: en v1 todo efectivo que sale aparece como faltante | Fase 2 |
| Asignar códigos de barras desde el POS | Decisión: los códigos se cargan en la ficha del producto | Fase 2 |
| Imágenes de producto | Iniciales + color de categoría | Fase 2 |
| Integración con datafono (Azul, CardNet) | Requiere acuerdos con el adquirente | Posterior |
| Vender sin internet (cola local) | La firma vive en el servidor: sin internet no hay e-CF | Posterior, tras validar la norma |
| Lector de código de barras (C5, C6) | Decisión del 2026-10-08: el piloto vende **por toque** | Después del piloto |
| Tablet / Android, gaveta, báscula | Caja = PC Windows táctil | Posterior |
| Impresora de 58 mm | No soportada hoy (solo 72/76/80). El piloto usa 80 mm | Cuando un cliente la tenga |
| Varias sucursales con stock separado | `products.stock` es único por producto | Posterior |
| Restaurante (mesas, comandas, propina) | Es otro producto | — |
| Recargas telefónicas | No es facturación | — |

## 4. Usuarios

| Persona | Qué es en el sistema | Qué hace |
|---|---|---|
| **Dueño / admin** | Usuario de app.\* con módulo RBAC `pos` (admin tiene `*`) | Activa equipos de caja, gestiona cajas y empleados POS, revisa cierres |
| **Supervisor** | Empleado POS con rol `supervisor` | Vende, y autoriza con su PIN lo sensible |
| **Cajero** | Empleado POS con rol `cajero` | Abre turno, vende, cobra, cierra su turno |
| **Cliente** | Consumidor final (E32) o empresa con RNC (E31) | Compra; pide crédito fiscal si quiere |

Los **empleados POS no son usuarios de app.\***: no tienen correo ni usuario, no
entran a app.\* y no ocupan un `users.email`/`username` del master (ambos son
`NOT NULL UNIQUE` en todo el sistema).

**Desde A5b (2026-11-19), los usuarios de FiscalPoint también son empleados del POS:**
todo usuario de la empresa tiene su empleado (se crea solo, con el PIN pendiente) y
elige su propio PIN la primera vez que entra. Los empleados creados a mano siguen sin
usuario y con el PIN que genera el sistema.

## 5. Historias de usuario

### Cajero
- Como cajero, quiero **escanear un artículo y que aparezca en la venta** sin tocar la pantalla, para atender rápido.
- Como cajero, quiero **ver el precio que dice la góndola** (con ITBIS), para que el total no sorprenda al cliente.
- Como cajero, quiero **escribir con cuánto paga el cliente y ver la devuelta**, para no equivocarme con el cambio.
- Como cajero, quiero que **el recibo salga solo al cobrar**, sin diálogos de impresión.
- Como cajero, quiero **emitir crédito fiscal escribiendo solo el RNC**, aunque el cliente no esté registrado.
- Como cajero, quiero **saber al instante si un código no existe**, para no cobrar algo equivocado.
- Como cajero, quiero que **un producto agotado igual se pueda vender** con aviso, porque el inventario rara vez está al día.
- Como cajero, quiero **cerrar mi turno contando billete por billete**, y que el sistema sume.
- Como cajero, quiero **bloquear la pantalla al alejarme** y volver con mi PIN.
- Como cajero, cuando **se cae el internet**, quiero que el POS me lo diga claro y no se quede colgado.
- Como cajero, si la venta **se queda pegada y reintento**, quiero que no salgan dos facturas.

### Supervisor
- Como supervisor, quiero **autorizar con mi PIN** un cambio de precio, un descuento, un artículo "Varios" o una devolución **en la caja del cajero**, sin que él cierre sesión.
- Como supervisor, quiero **cerrar el turno que otro cajero dejó abierto**, contando el efectivo, para que el nuevo cajero empiece con su propio turno.
- Como supervisor, quiero **devolver productos de una venta de hace menos de 30 días**, y que la existencia vuelva sola.

### Dueño / admin
- Como dueño, quiero **activar una PC como "Caja 1"** una sola vez, y que después solo se entre con PIN.
- Como dueño, quiero **crear empleados y que el sistema les genere un PIN**, sin que yo tenga que inventarlo.
- Como dueño, quiero **ver cada cierre**: cuánto se vendió por forma de pago, cuánto faltó o sobró y quién era el cajero.
- Como dueño, quiero **ver quién autorizó cada descuento, cambio de precio y devolución**.
- Como dueño, quiero **escribir el precio de góndola en la ficha del producto** y que el sistema calcule el neto.
- Como dueño, quiero **revocar un equipo** si la PC se pierde o se reemplaza.

### Usuario de FiscalPoint
- Como usuario de FiscalPoint, quiero **entrar al POS sin que nadie me dé de alta**, para vender con mi propio acceso.
- Como usuario de FiscalPoint, quiero **crear mi PIN ahí mismo la primera vez que entro al POS**, escribiéndolo dos veces, y entrar con él sin pasos de más.
- Como administrador, quiero **restablecer el PIN de un usuario que lo olvidó** sin conocerlo, para que cree otro al entrar.

### Casos límite
- Como cajero, si llego y **la caja tiene un turno abierto de otro cajero**, quiero que me diga de quién es y que necesito un supervisor.
- Como cajero, si **mi turno quedó abierto desde ayer**, quiero seguir vendiendo, pero con un aviso visible.
- Como cajero, quiero que **la venta salga siempre**: si la DGII la rechaza o no responde, la venta se entrega igual (recibo, caja e inventario) y el rechazo lo atiende el administrador en app.\* (decisiones 38 y 39, 2026-10-12).
- Como supervisor, si **alguien prueba PINs al azar**, quiero que el equipo se bloquee.

---

## 6. Requisitos

**Hito:** `Piloto` = tiene que estar el 2026-11-05. `v1` = entra durante el piloto y
tiene que estar antes del lanzamiento (2026-11-19). Todos son P0 salvo los de §6.10–6.11.

### 6.1 Acceso, equipos y empleados

**A1 · Botón POS en app.\*** — `Piloto`
- [ ] En el navbar, junto a "Nueva": botón con texto **POS** e ícono de impresora (`printer`).
- [ ] Visible si el tenant tiene `pos_enabled = 1`. Hasta 2026-11-18 pedía además el módulo `pos`; desde A5b es para **todo usuario de la empresa** (cada uno es empleado del POS). Administrar el POS en app.\* (cajas, empleados, equipos) sigue pidiendo el módulo `pos`. Oculto en móvil.
- [ ] Abre `pos.fiscalpoint.com.do` en una pestaña nueva con un código de un solo uso (A2).

**A2 · Paso de sesión de app.\* a pos.\*** — `Piloto`
- [ ] El código vence en **60 s** y sirve **una sola vez**. Se guarda solo su hash.
- [ ] Viaja después del `#` (`/#code=…`): no llega a ningún servidor ni queda en logs. El POS lo quita de la URL al leerlo.
- [ ] Código vencido, usado o inválido → pantalla de login de admin (A3) con el mensaje "El enlace venció, entra con tu usuario".
- [ ] Si el equipo **ya está habilitado** para ese tenant, el código identifica al usuario (A5b): el POS lo canjea, ve si le toca crear su PIN (primera vez) o escribir el que ya tiene, y cierra esa sesión de FiscalPoint. Sin código, va directo a la pantalla de PIN.

**A3 · Login de admin en pos.\*** — `Piloto`
- [ ] Usuario o correo + clave, con el login que ya existe (`POST /api/auth/login`).
- [ ] Sirve **solo para habilitar el equipo**. No hay ventas con la sesión de un admin.

**A4 · Habilitar equipo** — `Piloto`
- [ ] Con sesión de admin, el POS pide elegir la caja ("Caja 1"…) o crear una. Toda empresa nace con una "Caja 1" (migración 041 y `db/tenant_schema.sql`), así que lo normal es elegirla; "crear una" queda para más cajas.
- [ ] El servidor entrega un **token de equipo** atado a tenant + caja. Se guarda en el `localStorage` de pos.\*; la sesión de FiscalPoint de quien lo habilitó solo se conserva hasta saber si le toca crear su PIN (A5b) y se cierra en seguida.
- [ ] El token de equipo **solo** sirve para rutas `/api/pos/*`. No abre app.\* ni otras rutas.
- [x] Revocable desde app.\* (M1). Tras revocarlo, la siguiente petición del equipo vuelve a "Equipo no habilitado".
- [ ] Una caja puede tener **un solo** equipo habilitado a la vez. Habilitar otro equipo para esa caja revoca el anterior, con confirmación.

**A5 · Empleados POS** — `Piloto`
- [x] El admin los crea en app.\* (M1) con nombre y rol (`cajero` | `supervisor`).
- [x] Al crearlo, el sistema **genera un PIN aleatorio de 4 dígitos, único en el tenant**, y lo muestra **una sola vez**. El admin puede regenerarlo; el anterior deja de servir y el nuevo nunca es igual al anterior.
- [ ] El admin nunca elige el PIN, así que el sistema nunca dice "ese PIN ya existe" y no revela el de nadie. (Salvo en A5b: el usuario de FiscalPoint elige el suyo; ahí el servidor sí puede decir "no disponible", y por eso se limita.)
- [ ] Un empleado desactivado no entra ni autoriza. Sus turnos e históricos se conservan.

**A5b · Usuarios de FiscalPoint como empleados** — `v1` (2026-11-19)
- [x] Todo usuario de la empresa (`users.tenant_id`) es empleado del POS **sin que nadie lo dé de alta**: su empleado (`pos_empleados.user_id`, migración 040) se crea solo, con el PIN **pendiente**, la primera vez que llega al POS o cuando un administrador abre Empleados en app.\* (`POST /api/pos-admin/empleados/sincronizar`). Rol: `supervisor` si el rol de FiscalPoint del usuario administra el POS (módulo `pos` o `*`), `cajero` en los demás; el administrador lo cambia después y la sincronización no lo pisa.
- [x] **Primera vez, o PIN restablecido = crea su PIN ahí mismo.** El botón POS de app.\* (o, en el teclado del PIN, "Crear mi PIN con mi usuario", que además se sugiere tras un PIN incorrecto: "¿Sin PIN o te lo restablecieron?") identifica al usuario; si su PIN está pendiente, el POS le pide escribir 4 dígitos y confirmarlos, lo guarda (`POST /api/pos/yo/pin`) y **entra con él sin pedirlo otra vez**. "Ahora no" vuelve al teclado del PIN. Si ya tiene PIN, el teclado del PIN lo saluda por su nombre y le recuerda que, si lo olvidó, lo restablece un administrador (por esta vía no se crea otro).
- [x] El PIN se elige **una sola vez**: con PIN, el administrador solo puede **restablecerlo** (se borra, sus sesiones se cierran y el usuario crea otro con el botón POS de FiscalPoint o con "Crear mi PIN con mi usuario" en el teclado del PIN). Si la persona estaba dentro del POS, su siguiente petición (o el sondeo de `GET /api/pos/estado`) responde `SESION_REQUERIDA` con `pin_restablecido` y el POS la lleva directo a "Crea tu PIN con tu usuario", con el aviso "Un administrador restableció tu PIN", en vez de pedirle un PIN que ya no existe. Nunca se genera ni se muestra el PIN de un usuario.
- [x] El PIN elegido: 4 dígitos, nada obvio (las mismas reglas que el generado: ni 0000, ni 1234, ni 4321…) y único en la empresa. Si ya lo usa otro empleado el servidor responde "no está disponible" sin decir de quién, y tras 5 PIN no disponibles en 15 minutos pide esperar (`PIN_DEMASIADOS_INTENTOS`, con `espera_segundos`). Elegirlo queda en la bitácora **sin** el PIN.
- [x] El nombre del empleado sigue al de su usuario (la sincronización lo pone al día; no se edita en el POS). Un usuario que se borra deja de entrar en el acto: se desactiva el empleado y se cierran sus sesiones. Un empleado que un administrador desactivó no se reactiva solo, ni siquiera al crear PIN (`ACCESO_DESACTIVADO`).
- [x] **El usuario de soporte no aparece en ningún lado de una empresa que no es la suya** (decisión 43, 2026-11-21). Dentro de la empresa de un cliente no es empleado: puede habilitar el equipo, pero no crear PIN ni vender, y la sincronización nunca le crea uno (si apareciera uno, lo da de baja). Si habilita la caja de un cliente, la lista de equipos de ese cliente no dice quién la habilitó, y las ventas de esa caja quedan a nombre del primer administrador del cliente (decisión 45). La bitácora del cliente ya no lo mostraba (docs/modules/acceso-global.md).
- [x] **Equipo de otra empresa** (decisión 44): si el equipo guardado es caja de otra empresa que la del usuario que entra (`EQUIPO_OTRA_EMPRESA`), el POS muestra "Este equipo es de otra empresa" con "Habilitar este equipo para mi empresa" (con su misma sesión: elige la caja; sin permiso de Punto de venta, se le dice que hace falta un administrador) o "Volver al PIN". Al soporte no se le ofrece habilitarlo (haría de la PC de un cliente una caja de su propia empresa): se le dice que en las empresas de sus clientes no vende.
- Los empleados creados a mano (A5) siguen igual, sin usuario y con el PIN generado; no se funden con los usuarios aunque se llamen igual.

**A6 · Entrada con PIN** — `Piloto`
- [ ] Pantalla con teclado numérico grande. Solo PIN, sin elegir nombre.
- [ ] PIN correcto → sesión de empleado en ese equipo.
- [x] **5 intentos fallidos seguidos en un equipo → equipo bloqueado, y cada bloqueo seguido dura el doble: 5, 10, 20, 40… minutos, hasta un día.** Entrar con un PIN válido devuelve la cuenta a cero. Cuentan también los fallos de PIN de supervisor (S1). Cada bloqueo queda auditado.
- Por qué progresivo: con PIN de 4 dígitos (10⁴ combinaciones) y "solo PIN", un bloqueo fijo de 5 minutos deja ~1,440 intentos al día por equipo y con 10 empleados alguien atina en menos de un día. Progresivo, son ~40 al día.

**A7 · Bloqueo de pantalla** — `Piloto`
- [x] Manual (botón) y automático tras **10 min** sin actividad.
- [ ] Desbloquea el mismo empleado con su PIN. Si entra otro PIN, se aplican las reglas de turno (K4).
- [x] El carrito en curso se conserva al bloquear.

**A8 · Activación por tenant** — `Piloto`
- [ ] `tenants.pos_enabled` (master), por defecto 0. Se activa por SQL, como `cotizacion_formato`.
- [ ] Tenant sin POS: el botón no aparece y `/api/pos/*` responde 403 "El POS no está activo para esta empresa".
- [ ] Solo tenants `tipo = 'app'`. Los de `integracion` no tienen BD.

### 6.2 Catálogo

**C1 · Carga del catálogo** — `Piloto`
- [x] Productos con `activo = 1` e `indicador_facturacion ≠ 0` (no facturable queda fuera), con las categorías activas. (Los códigos de barras, con C5.)
- [ ] Se carga al entrar. Se refresca cada 5 min y después de cada venta (por la existencia).
- [x] Búsqueda **en memoria**, sin ir al servidor (el piloto tiene menos de 500 productos).

**C2 · Precio final** — `Piloto`
- [x] Precio mostrado = `round(precio × (1 + tasa), 2)`, con tasa según `indicador_facturacion`: 1 → 18 %, 2 → 16 %, 3 y 4 → 0 %. Lo calcula **el servidor**, no el navegador.
- [x] El catálogo trae el precio de la lista 1 (`products.precio`) y las listas 2 a 4 que tengan un precio vendible (`listas`, con el mismo cálculo). La línea de la venta lleva `lista` (un índice de 1 a 4, nunca un monto) y el servidor la cobra (2026-11-18).
- [ ] Con el neto a 4 decimales (C7), el precio final es exactamente el que escribió el dueño.

**C3 · Grilla táctil** — `Piloto`
- [x] Tarjetas de al menos 48 px de alto en cada zona tocable, sin depender del hover. Cada tarjeta muestra iniciales con el color de su categoría, nombre, `sku`, precio final y existencia.
- [x] Chips de categoría con su conteo, más "Todos".
- [x] Buscar por nombre o `sku`: busca "contiene", sin distinguir acentos ni mayúsculas.

**C4 · Semáforo de existencia** — `Piloto`
- [x] **Agotado** si `stock ≤ 0` · **Bajo** si `stock ≤ stock_minimo` · **Disponible** en otro caso. Sin `stock_minimo`, no hay "Bajo".
- [x] Servicios (`stock` NULL): etiqueta "Servicio", sin semáforo.
- [x] Se usa el `stock_minimo` de cada producto, no umbrales fijos.

**C5 · Lector de código de barras** — `Posterior` (baja prioridad desde el 2026-10-08: el piloto vende por toque)
- [ ] Detecta la lectura (teclas rápidas terminadas en Enter) aunque el foco no esté en el buscador. No interfiere cuando se escribe en un campo numérico (cantidad, efectivo recibido).
- [ ] Busca primero en `product_barcodes` y después un `sku` exacto. Si encuentra → agrega 1 unidad.
- [ ] Si no encuentra → aviso visual y sonoro "Código 7501234567890 no encontrado". **No agrega nada ni ofrece asignarlo.**

**C6 · Códigos de barras en la ficha del producto (app.\*)** — `Posterior` (va con C5; la tabla `product_barcodes` ya existe)
- [ ] Agregar y quitar **varios** códigos por producto.
- [ ] Un código es único en el tenant. Si ya pertenece a otro producto: "Ese código ya está en «Agua Planeta Azul»".

**C7 · Precio con ITBIS incluido en la ficha** — `Piloto`
- [ ] Casilla **"Este precio incluye ITBIS"** junto a "Precio (RD$)" (y a las listas 2–4).
- [ ] Marcada: se escribe 25.00 y se guarda el neto con 4 decimales (21.1864).
- [x] `products.precio`, `precio_2`, `precio_3` y `precio_4` pasan a `DECIMAL(18,4)`.
- [ ] Hoy los dueños escriben el precio **sin** ITBIS, así que la casilla arranca desmarcada y no cambia nada de lo existente.

**C8 · Reporte "Precios a revisar"** — `Piloto`
- [ ] Lista los productos gravados con su precio final calculado. Marca como "probable centavo" los que no terminan en .00 ni .50.
- [ ] Motivo: con el neto a 2 decimales, **el 15 % de los precios finales no vuelve a su valor**, entre ellos RD$10 → 9.99, RD$100 → 100.01 y RD$250 → 249.99 (simulación de RD$1 a RD$10,000). El dueño lo corrige escribiendo el precio con la casilla C7.
- [ ] Se corre sobre el catálogo de Gratex antes del piloto.

### 6.3 Venta

**V1 · Carrito** — `Piloto`
- [x] Agregar por toque (el escaneo llega con C5). Repetir un producto suma cantidad.
- [x] `+` / `−` y cantidad editable con teclado en pantalla. Se admiten decimales solo si la unidad tiene `permite_decimales`, con máximo 2 (`CantidadItem` del XSD). Si no, cantidades enteras.
- [x] Eliminar línea. Las líneas eliminadas quedan registradas (V4).
- [ ] Importe de la línea = precio final × cantidad − descuento.

**V2 · Totales** — `Piloto`
- [x] Subtotal, Descuentos, "ITBIS (incluido)" informativo y **Total**. *Desde 2026-10-09, como el recibo: **Subtotal** (sin ITBIS: gravado sin ITBIS + exento) + **ITBIS** = **Total**, siempre. El descuento del cliente (V5) se dice en su barra ("Descuento 10% · −RD$ 34.80"), porque ya va aplicado en los precios. Precios del catálogo y de la venta con "RD$".*
- [x] Total = suma de las líneas **al centavo**. Es el mismo total que dice el e-CF (F4).

**V3 · Existencia** — `Piloto`
- [x] Agregar un producto con existencia ≤ 0 está permitido. La línea muestra "Sin existencia".
- [ ] Al emitir, la existencia baja aunque quede negativa (ya pasa así).

*Nota 2026-10-19 (control de existencias en las ventas):* la decisión 7 y este criterio **siguen
valiendo para el POS**. «Bloquear ventas sin existencia» (`master.tenants.inventario_estricto`) se
revisa solo en `POST /api/facturas` y en las facturas simples; `src/Pos/*` no lo consulta ni revisa
la existencia, y la venta del POS baja la existencia por el mismo `registrarVenta` de siempre,
después de guardar. Consecuencia que se acepta y se dice en el texto de ayuda del interruptor: una
venta del POS puede dejar un producto en 0 o bajo 0, y las facturas de ese producto se rechazan hasta
que un Ajuste de inventario lo reponga. Detalle en
[../modules/inventario.md](../modules/inventario.md#control-de-existencias-en-las-ventas).

**V4 · Cancelar venta** — `Piloto`
- [x] ESC o botón, con confirmación si hay artículos. Sin PIN.
- [x] Ventas canceladas y líneas eliminadas quedan en la auditoría y salen en el reporte de cierre (cantidad y monto).

**V5 · Cliente** — `Piloto`
- [x] Buscar cliente por ~~nombre o~~ RNC. Opcional: sin cliente, es consumidor final. *En el piloto el cliente entra solo por RNC o cédula, con el crédito fiscal (F2): en el POS un cliente sin E31 no cambia nada del comprobante.*
- [x] Con cliente, su `clients.descuento` se aplica solo a las líneas sin descuento propio (el backend ya lo hace). Ese descuento no pide PIN porque lo configuró el admin. *Hoy ninguna línea del POS trae descuento propio (llega con v1). Si el admin cambia el descuento a mitad de una venta, `TOTAL_DISTINTO` trae la ficha nueva y la caja recalcula.*

**V6 · Atajos de teclado** — `Piloto`
- [x] F9 Efectivo · F2 Tarjeta · F3 Transferencia · ESC Cancelar · F1 ir al buscador. *Más F4 crédito fiscal (RNC).*

**V7 · Cambiar el precio de una línea** — `v1`
- [ ] El cajero escribe el nuevo precio final y un **supervisor lo autoriza con PIN** (S1).
- [ ] Se audita: producto, precio original, precio nuevo, cajero y supervisor.

**V8 · Descuentos** — `v1`
- [ ] Por línea o al total, en % o en monto. Siempre con **PIN de supervisor**.
- [ ] Se envía como `descuento_monto` por línea (el descuento al total se reparte entre las líneas). Es lo que ya admite `EcfItemMapper`.

**V9 · Artículo "Varios"** — `v1`
- [ ] Descripción, precio final y ITBIS 18 % o exento. Con **PIN de supervisor**.
- [ ] Va sin `product_id`, así que no mueve inventario.

### 6.4 Comprobante fiscal

**F1 · E32 por defecto** — `Piloto`
- [x] Sin cliente → E32 a consumidor final (sin `client_id`, como ya permite la emisión).

**F2 · E31 con RNC** — `Piloto`
- [x] Casilla "Crédito fiscal" → RNC o cédula. *Botón "Crédito fiscal (RNC)" en el carrito (o F4) con teclado de 9 u 11 dígitos; el cliente queda en una barra con "Quitar".*
- [x] Si el cliente existe, se usa. Si no, se consulta la DGII (`/api/rnc/consulta`) y **se crea el cliente** con la razón social que devuelve, con correo y teléfono vacíos (el correo es opcional; verificar que el modelo acepte el teléfono vacío). *`POST /api/pos/clientes/rnc` (`src/Pos/PosCliente.php`); el modelo acepta los dos vacíos.*
- [x] RNC no encontrado en la DGII → no se puede emitir E31; la venta puede salir como E32. *Con la consulta caída, tampoco (Q6 sigue abierta: hoy no se escribe la razón social a mano).*
- [x] El E31 va como e-CF completo (Recepción → `trackId`); la DGII da el veredicto después, así que la venta sale `ENVIADO` con `envio_pendiente` y el reenvío de F7 la confirma por `ConsultaResultado`, sin reenviarla. Sin respuesta al enviar → `ENVIO_INCIERTO` (la fila ya estaba guardada con el XML firmado); el reenvío pregunta primero a `ConsultaTrackIds` si la DGII ya lo tiene.

**F3 · E32 de RD$250,000 o más** — `Piloto`
- [ ] Exige identificar al comprador (RNC o cédula) antes de cobrar. **Regla a confirmar en la fase 0** contra el formato e-CF. *Por ahora el POS no cobra un E32 de RD$250,000 o más (`COMPRADOR_REQUERIDO`; el diálogo de cobro ya lo avisa y no deja cobrar): se hace como crédito fiscal (F2) o por app.\*.*

**F4 · Precios con ITBIS incluido en el XML** — `Piloto` · *go/no-go en la fase 0*
- [ ] Las ventas del POS (E32, E31 y sus E34) se emiten con **`IndicadorMontoGravado = 1`**: el precio unitario del XML es el precio final. *E32 y E31 hechos; E34 con su entrega.*
- [x] Total del e-CF = total del carrito, al centavo. Prueba obligatoria: **7 × RD$25 = RD$175.00**. Con el cálculo actual (`= 0`, neto + 18 % encima) ese total es imposible: da 174.99 o 175.01.
- [x] El indicador **no** necesita columna: se lee del XML firmado. `factura_items.subtotal` sigue guardando la base **sin** ITBIS (lo que suman el reporte de ventas y el 607) e `itbis_amount` el ITBIS, repartidos para sumar exacto el encabezado. La RI y el detalle en app.\* vuelven a juntarlos (ver [§9.5](#95-emisión-post-apiposventas)). *Hecho en la fase 0: campo `precios_incluyen_itbis` de `POST /api/facturas`.*
- [ ] **Si la DGII lo rechaza en la fase 0**, el plan B es `= 0` con el neto a 4 decimales. El total puede variar ±1 centavo respecto a la góndola, y se cobra lo que diga el e-CF. Esto se decide antes del lunes 2026-10-12.

**F5 · Idempotencia** — `Piloto`
- [x] Cada intento de venta lleva una clave única generada por el POS.
- [x] Repetir con la misma clave devuelve **la misma factura** y sus datos de recibo, **nunca otro e-NCF**.
- [x] Un doble toque en "Cobrar" emite una sola vez.

**F6 · DGII lenta** — `Piloto` · *requiere el visto bueno del contador (Q1)*
- [x] Espera máxima a la DGII en ventas POS: **5 s** (configurable, `POS_DGII_TIMEOUT`). El resto del sistema sigue en 30 s.
- [x] La factura se **guarda antes** de enviarla (write-ahead): la DGII nunca decide si hay venta (spec `2026-10-12-pos-y-reenvio-sobre-write-ahead-design.md`, U3 y U8).
- [x] Respuesta **aceptada**, **rechazada**, de error o **sin respuesta en 5 s** → la venta se entrega igual: caja, inventario y recibo, como una factura normal. Lo no confirmado queda como *envío pendiente* (`ENVIO_INCIERTO`) y el reenvío automático lo resuelve (F7). El cajero no ve nada de la DGII.
- [x] Un **rechazo** no devuelve el número al contador (ya está impreso): el cierre la lista como rechazada y en app.\* aparece «Rechazada» con «Reenviar a la DGII».
- [x] **Sin certificado** (o cualquier fallo antes de guardar el e-CF) → la venta sale como **factura simple**, con su clave, turno, caja e inventario, y el admin ve un aviso en app.\* (decisión 38).
- [x] **Secuencia agotada o vencida** → número siguiente al último: se guarda y se imprime, y **no se envía** hasta que un rango autorizado registrado lo incluya (decisión 39).

**F7 · Reintento de envíos pendientes** — `Piloto`
- [x] Un proceso reenvía las ventas con *envío pendiente* hasta tener respuesta: cron de cPanel, o el propio POS cuando está libre si no hay cron (Q4). *Hoy lo dispara el POS: al abrir, cada 2 minutos y tras cada venta.*
- [x] Consulta primero, reenvía el XML guardado (nunca re-firma) y no devuelve números. Salta las `PENDIENTE_ENVIO` y `ENVIO_INCIERTO` de menos de 2 minutos y las `sin_rango` hasta que un rango autorizado las cubra; no escribe como final el rechazo de un reenvío con la secuencia ya consumida (duplicado); escribe con compare-and-set.
- [x] Si después llega un **rechazo**, el POS no muestra nada (el cajero no ve la DGII): se ve solo en app.\*, donde la factura aparece «Rechazada» con «Reenviar a la DGII» en su detalle, y el reporte del cierre la lista en `rechazadas`.

**F8 · Corregir el aviso de "carga manual"** — `Piloto`
- [ ] Quitar el aviso *"La factura íntegra debe cargarse manualmente al portal DGII"* de `ECFEmissionService` y corregir el comentario de `RFCEXmlBuilder`. En producción basta el RFCE.

**F9 · Sin internet** — `Piloto`
- [ ] Detecta la pérdida de conexión (`navigator.onLine` más un ping al API).
- [ ] Banner fijo: "Sin conexión. No se puede emitir. Usa el procedimiento de contingencia." Los botones de cobro quedan deshabilitados y el carrito se conserva.
- [ ] Al volver la conexión, el banner desaparece solo.

### 6.5 Cobro e impresión

**P1 · Forma de pago** — `Piloto`
- [x] Una por venta: **Efectivo** (código DGII 1), **Tarjeta** (3), **Transferencia / depósito** (2).
- [x] Se envía en `TablaFormasPago`, así el 607 la reparte bien sin tocarlo.

**P2 · Efectivo y devuelta** — `Piloto`
- [x] Monto recibido: botones Exacto, 100, 200, 500, 1000, 2000 y teclado numérico.
- [x] No se puede cobrar si lo recibido es menor que el total.
- [x] La devuelta se ve en grande. Se guardan el recibido y la devuelta.

**P3 · Tarjeta y transferencia** — `Piloto`
- [x] Monto = total. Sin número de referencia.

**P4 · Impresión automática** — `Piloto`
- [x] Al emitir, el recibo se imprime **siempre**, en tirilla, con el modo página web que ya existe (`imprimirRecibo` → `reciboHtml` → `printHtml`).
- [x] Sale con el **diálogo de impresión normal** del navegador, con la térmica POS 80 como impresora predeterminada (el cajero solo confirma). Decisión del 2026-10-08.
- [x] `--kiosk-printing` (sin diálogo) queda como opción del montaje: no cambia el código.

**P5 · Reimpresión** — `Piloto`
- [x] Desde "Ventas del turno" (K9).

**P6 · Impresora del equipo** — `Piloto`
- [x] El POS tiene su propia configuración de impresora (ancho 72/76/80, **80 por defecto**, y hoja de prueba), porque la de app.\* vive en el `localStorage` de otro dominio.
- [ ] Se pide la primera vez que se habilita el equipo.

**P7 · Guía para montar la caja** — `Piloto`
- [ ] Documento: acceso directo a `https://pos.fiscalpoint.com.do` (opcional: `chrome.exe --kiosk --kiosk-printing …` para imprimir sin diálogo), térmica POS 80 como impresora predeterminada, ajustes del driver (sin papel en blanco al final) y prueba del QR con el celular.

### 6.6 Caja y turnos

**K1 · Cajas** — `Piloto`
- [x] El admin las crea en app.\* (nombre, activa). Una caja = un puesto físico con su gaveta.

**K2 · Apertura** — `Piloto`
- [x] Si el empleado entra en una caja sin turno abierto → pide el fondo inicial (monto) → abre el turno (caja + empleado).

**K3 · Reglas del turno** — `Piloto`
- [x] Un turno abierto **por caja** y un turno abierto **por empleado**.
- [x] No se vende sin un turno propio abierto en esa caja.

**K4 · Turno abierto de otro empleado** — `Piloto`
- [x] El empleado que entra **no puede vender**. Ve "Turno abierto de *María* desde las 8:05 a. m. Un supervisor debe cerrarlo".
- [x] Un supervisor, con su PIN, cierra ese turno con conteo a ciegas (K6). Después el nuevo empleado abre el suyo.

**K5 · Turno propio de un día anterior** — `Piloto`
- [x] Se puede seguir vendiendo, con un banner fijo: "Turno abierto desde ayer, 8:05 p. m.".

**K6 · Cierre** — `Piloto`
- [x] **Conteo a ciegas:** se cuenta sin ver cuánto debería haber.
- [x] **Por denominaciones:** billetes de 2000, 1000, 500, 200, 100 y 50; monedas de 25, 10, 5 y 1; y un campo "otros / centavos" en monto. El sistema suma. *El billete de 20 salió el 2026-10-13 (no circula). Los cierres anteriores que lo contaron lo siguen mostrando al reimprimir.*
- [x] Al confirmar el conteo se muestran el esperado y la diferencia. **El conteo no se puede editar después.**
- [x] La diferencia **solo se registra** (no pide supervisor). Se puede escribir una nota.

**K7 · Efectivo esperado** — `Piloto`
- [x] `esperado = fondo + ventas en efectivo − devoluciones en efectivo`.
- [x] Una venta con *envío pendiente* cuenta igual: el dinero ya entró.
- [x] Tarjeta y transferencia se muestran como totales informativos; no se cuentan.

**K8 · Reporte de cierre** — `Piloto`
- [x] En tirilla al cerrar, y reimprimible desde app.\*.
- [x] Contenido:
  - caja, empleado, apertura, cierre y quién cerró;
  - fondo;
  - ventas por forma de pago (cantidad y monto);
  - cantidad de E32, E31 y E34;
  - devoluciones por forma de pago;
  - descuentos, cambios de precio y "Varios" (cantidad, monto y quién autorizó);
  - ventas canceladas y líneas eliminadas;
  - ventas con envío pendiente o rechazadas;
  - conteo por denominación, esperado y diferencia.

**K9 · Ventas del turno** — `Piloto`
- [x] Lista de las ventas del turno actual con hora, e-NCF, total, forma de pago y estado DGII. Permite reimprimir.

### 6.7 Autorizaciones

**S1 · PIN de supervisor** — `Piloto`
- [x] Ventana con teclado numérico, en la sesión del cajero.
- [x] Solo valen los empleados activos con rol `supervisor`. Un PIN de cajero responde "Ese PIN no puede autorizar".
- [x] Los fallos cuentan para el bloqueo del equipo (A6).

**S2 · Qué pide supervisor** — K4 desde el `Piloto`; el resto desde `v1`
- [x] Cerrar el turno de otro empleado (K4).
- [ ] Cambio de precio (V7), descuento (V8), "Varios" (V9) y devolución (D3).

**S3 · Auditoría** — `Piloto`
- [ ] Toda autorización, entrada con PIN (correcta o fallida), bloqueo, apertura y cierre de turno, cancelación, habilitación o revocación de equipo, y creación o regeneración de PIN va a `audit_logs`.
- [ ] Cada registro guarda la acción, el empleado, el supervisor, la caja, el turno y los valores de antes y después.

### 6.8 Devoluciones

**D1 · Buscar la venta** — `v1`
- [ ] Por e-NCF (tecleado) o en la lista de ventas recientes. Solo ventas hechas en el POS (ver §8).

**D2 · Plazo** — `v1`
- [ ] **Hasta 30 días** desde la emisión (`indicador_nota_credito = 0`).
- [ ] Después de eso: "Fuera de plazo: hazla desde app.\* con un administrador".

**D3 · Emitir la devolución** — `v1`
- [ ] Elegir las líneas y cantidades, hasta lo vendido menos lo ya devuelto. Con **PIN de supervisor**.
- [ ] Emite una E34 con `IndicadorMontoGravado = 1`: código de modificación **1** si devuelve todo, **3** si es parcial (*confirmar en la fase 0*).
- [ ] Nunca supera el saldo de la venta (validación que ya existe → 422 con mensaje).
- [ ] La E34 se imprime en tirilla.

**D4 · Existencia** — `v1`
- [ ] Vuelve sola: `inventoryModel::registrarVenta` ya trata la E34 como entrada.

**D5 · Dinero por la misma vía** — `v1`
- [ ] Venta en efectivo → el dinero sale del turno **actual** y cuenta en el esperado.
- [ ] Tarjeta o transferencia → solo se registra, con el aviso "Reversar en el datafono / banco". No toca el efectivo.

**D6 · Centavo residual al devolver por partes** — `v1` (comportamiento conocido, no se corrige)
- [x] Con precios con ITBIS, cada E34 calcula su propia base: `round(total / 1.18, 2)`. Devolver una venta por partes puede dejar **±0.01 entre base e ITBIS**, aunque el total quede en cero.
- Caso real del 2026-10-08: E320000000001 (175.00 → 148.31 + 26.69), devuelta con E340000000007 (50.00 → 42.37 + 7.63) y E340000000008 (125.00 → 105.93 + 19.07). Neto en el 607: base +0.01, ITBIS −0.01, total 0.00.
- No se fuerza que la última nota "cierre" la base de la original, porque la DGII valida cada documento con su propia regla (`round(suma / 1.18, 2)`) y una base distinta arriesga un rechazo.

### 6.9 Administración en app.\*

**Principio (decisión del 2026-10-08):** el POS solo vende. Empleados, cajas, equipos,
productos, ventas y turnos se administran y se ven en app.\*, con los mismos datos.

**M1 · Sección POS (módulo `pos`)** — `Piloto`. En app.\* es **Ventas → Punto de venta**
(ícono de impresora), visible con el módulo `pos` y solo si la empresa tiene `pos_enabled`.
- [x] **Cajas**: crear, renombrar, desactivar.
- [x] **Equipos**: lista de equipos habilitados (caja, fecha, quién lo habilitó, último uso, bloqueo por PIN) con opción de revocar. Revocar también sirve para quitar un bloqueo sin esperar.
- [x] **Empleados**: crear (el PIN se muestra una vez), regenerar PIN, cambiar rol, desactivar.
- [x] **Turnos**: lista con filtros (caja, empleado, fecha) y el detalle del cierre (K8), reimprimible.

**M2 · Ficha del producto** — `Piloto`
- [ ] Códigos de barras (C6) y casilla de ITBIS incluido (C7).

**M3 · Las ventas POS en el resto del sistema** — `Piloto`
- [ ] Son facturas normales: salen en Facturación, Dashboard, reporte de ventas y 607 sin cambios.

### 6.10 Nice-to-have (P1)

| ID | Qué |
|---|---|
| ~~N1~~ | ~~Reporte de ventas agrupado por **cajero** y por **caja**. Hoy "por usuario" usa `facturas.user_id`, que no aplica a empleados POS~~ **Hecho** con el [reporte de ventas ampliado](reporte-ventas-ampliado.md) (entrega 1): las vistas `vendedor` (el cajero) y `caja`, y los filtros por vendedor y por caja, en [reporte-ventas.md](../modules/reporte-ventas.md). «Por usuario» queda como estaba: dice quién digitó, no quién vendió |
| N2 | Corte X: ver el resumen del turno sin cerrarlo |
| N3 | Modo práctica para entrenar sin emitir e-CF reales |
| N4 | Panel de métricas del POS (tiempo por venta, pendientes, diferencias) |
| N5 | Ícono instalable (PWA) en el escritorio de la caja |

### 6.11 Más adelante (P2): que el diseño no les cierre la puerta

| Qué | Qué decisión de v1 lo hace posible |
|---|---|
| Pago mixto | `pos_caja_movimientos` admite varias filas por venta |
| Fiado y abonos | `tipo` de `pos_caja_movimientos` es extensible (`ABONO`); `clients.permitir_credito` ya existe |
| Retiros y entradas | Mismo `tipo` extensible (`RETIRO`, `ENTRADA`); el esperado ya se calcula por movimientos |
| Órdenes en espera | El carrito vive en el cliente; guardar varios es un cambio local |
| Listas de precio | El catálogo del POS ya trae `listas` (los precios 2 a 4), la venta cobra la `lista` de cada línea y `clients.lista_precio` (migración 039) es la lista por defecto de cada cliente: el POS la usa al tocar un producto que la ofrece |
| Asignar códigos desde el POS | `product_barcodes` ya es una tabla aparte |
| Pasar un E32 a E31 (código de modificación 5) | La E34 del POS ya referencia ventas por e-NCF |
| 58 mm, tablet, imágenes, sucursales | Ver §3 |

---

## 7. Registro de decisiones

| # | Tema | Decisión |
|---|---|---|
| 1 | Vertical | Colmado / tienda |
| 2 | Comprobante | E32 por defecto; E31 si dan RNC |
| 3 | Caja | Apertura con fondo, cierre con conteo y cuadre |
| 4 | Acceso | El botón de app.\* pasa la sesión; pos.\* tiene login de admin propio |
| 5 | Impresión | Se imprime **siempre**, con el diálogo normal del navegador en la térmica POS 80. `--kiosk-printing` es opcional (cambiado el 2026-10-08; antes: silenciosa) |
| 6 | Hardware | PC Windows táctil; se vende **por toque**. El lector de barras queda para después del piloto (cambiado el 2026-10-08). Sin gaveta ni báscula |
| 7 | Existencia en 0 | Se vende y se avisa. **Sigue valiendo** aunque la empresa encienda «Bloquear ventas sin existencia» (2026-10-19): ese interruptor aplica a facturas e-CF y facturas simples, no al POS, que no lo consulta |
| 8 | Sin internet | Aviso + contingencia. Sin cola local |
| 9 | Precio en pantalla | Final, con ITBIS |
| 10 | Códigos de barras | Varios por producto, en tabla aparte. Un código desconocido **solo avisa** |
| 11 | En v1 | Descuentos, cliente (su descuento), devoluciones |
| 12 | Fase 2 | Fiado, órdenes en espera, pago mixto, retiros (las listas de precio, con la lista por defecto de cada cliente, ya están: decisión 22) |
| 13 | Roles | Cajero y supervisor; el supervisor autoriza con PIN |
| 14 | Cobro | Una forma de pago por venta + devuelta. Sin referencia de tarjeta |
| 15 | Lanzamiento | `pos_enabled` por tenant; piloto con Gratex |
| 16 | E32 de menos de RD$250k | En producción basta el RFCE; el aviso de "carga manual" se corrige |
| 17 | DGII lenta | Esperar ~5 s; después imprimir y reintentar solo. Desde 2026-10-12 la venta se guarda antes de enviar y se entrega pase lo que pase con la DGII (decisiones 38 y 39) |
| 18 | Centavos | `IndicadorMontoGravado = 1` en las ventas POS |
| 19 | RNC nuevo | Se crea el cliente con los datos de la DGII |
| 20 | Plazo de devolución | 30 días |
| 21 | Reembolso | Por la misma vía; solo el efectivo sale de la caja |
| 22 | Listas de precio | Sí (2026-11-18): el cajero elige la lista al tocar un producto con varias; una lista por producto por venta; sin PIN; la lista usada queda en la bitácora. El cliente puede traer su lista por defecto (`clients.lista_precio`): al tocar un producto que la ofrece entra directo en ella, y al elegir al cliente en una venta con productos el POS pregunta si pasa a esa lista los que la ofrecen; una línea se puede cambiar de lista a mano |
| 23 | Cambio de precio | Permitido, con PIN de supervisor |
| 24 | "Varios" | Sí, con PIN de supervisor |
| 25 | Descuentos | Con PIN de supervisor |
| 26 | Turno | Pertenece a una caja y a un cajero |
| 27 | Cierre | A ciegas y por denominaciones; la diferencia solo se registra |
| 28 | Turno propio de ayer | Se permite, con aviso |
| 29 | Turno de otro cajero | Un supervisor lo cierra primero |
| 30 | Entrada | Equipo habilitado + PIN |
| 31 | Cajeros | Empleados POS, sin cuenta de app.\* (los usuarios de FiscalPoint también son empleados: decisión 40) |
| 32 | Identificación | Solo PIN, único en el tenant |
| 33 | PIN | Lo genera el sistema, de **4 dígitos** (cambiado de 6 el 2026-10-08, por rapidez en mostrador), con bloqueo progresivo por equipo; el de un usuario de FiscalPoint lo elige él (decisión 41) |
| 34 | Retiros | No en v1 |
| 35 | Imágenes | No en v1 (iniciales + color) |
| 36 | Precio en la ficha | Hoy se escribe sin ITBIS. Se agrega una casilla y se guarda el neto a 4 decimales |
| 37 | Piloto | Gratex, térmica de 80 mm, menos de 500 productos, 4 semanas |
| 38 | La venta no se detiene | Si falla el certificado, o cualquier cosa impide generar el e-CF, la venta sale como factura simple: sin e-NCF, sin ITBIS y sin envío a la DGII. El cajero no ve nada; el admin ve un aviso en app.\* (2026-10-12) |
| 39 | Secuencia agotada | Número siguiente al último: se guarda y se imprime, y no se envía hasta que un rango autorizado registrado lo incluya. La app avisa cuando quedan pocos números y cuando se agotan (2026-10-12) |
| 40 | Usuarios de FiscalPoint en el POS | Todo usuario de la empresa es empleado del POS sin alta previa y entra con un PIN que elige él mismo la primera vez (2026-11-19). Cambia las decisiones 31 y 33 solo para estos empleados; los creados a mano siguen igual y no se funden con los usuarios |
| 41 | PIN elegido por el usuario | Una sola vez; con PIN solo el administrador lo restablece (nunca lo genera ni lo ve); 4 dígitos, no obvio, único en la empresa; "no disponible" no dice de quién y tras 5 no disponibles en 15 min hay que esperar; la bitácora nunca lo guarda. Es el contrapeso de la decisión 32 («solo PIN, único») ahora que alguien lo elige |
| 42 | Quién ve el botón POS | Todo usuario de la empresa con el POS activo; administrar (cajas, empleados, equipos) sigue pidiendo el módulo `pos`. `PosUsuarios::puedeUsarPos()` es el único sitio a tocar si se quisiera exigir un módulo |
| 43 | El soporte no aparece en otras empresas | El usuario de soporte (acceso global; hoy uno solo) no aparece en ningún lado de una empresa que no es la suya (2026-11-21). Dentro de un cliente no es empleado del POS: habilita la caja, no crea PIN ni vende. Un "sí" previo a que vendiera en clientes se retiró el mismo día por esta regla |
| 44 | Equipo de otra empresa | El POS ofrece habilitarlo para la empresa del usuario con su misma sesión, o volver al PIN (2026-11-21); al soporte no se le ofrece habilitarlo |
| 45 | Ventas de una caja que habilitó soporte | Quedan a nombre del primer administrador del cliente (o de su primer usuario si no hay administrador), no del soporte; la lista de equipos no dice quién la habilitó. Las ventas ya hechas no se tocan (2026-11-21) |

## 8. Decisiones por defecto — revisar

Se tomaron sin preguntar. Cambiarlas ahora es barato; después del piloto no tanto.

1. **Eliminar líneas y cancelar ventas no pide PIN.** Quedan registradas y salen en el cierre. (Es la vía clásica de fraude: escanear, quitar, guardarse el efectivo. Si preocupa, pasa a PIN.)
2. **Formas de pago:** solo Efectivo, Tarjeta y Transferencia. Sin "Otro" (código 8).
3. **Fondo inicial:** un monto, sin contarlo por denominación.
4. ~~PIN de 6 dígitos~~ → **decidido: 4 dígitos** (decisión 33). 5 fallos → bloqueo progresivo: 5, 10, 20… min, tope 1 día.
5. **Bloqueo automático** tras 10 min sin actividad.
6. **Un empleado, un turno abierto** a la vez, aunque haya varias cajas.
7. **Un equipo habilitado por caja.**
8. **Devoluciones solo de ventas hechas en el POS** (las de app.\* se devuelven desde app.\*). Evita mezclar notas con `IndicadorMontoGravado` distinto al de la venta.
9. **RNC no encontrado en la DGII → no hay E31.** Si el servicio de consulta está caído, tampoco: queda como pregunta abierta (Q6).
10. **El descuento del cliente se aplica sin PIN**, porque lo configuró el admin.
11. **El supervisor que cierra un turno ajeno también cuenta a ciegas.**
12. **El catálogo se refresca** cada 5 min y después de cada venta.

---

## 9. Diseño técnico (propuesta para ingeniería)

### 9.1 Frontend (`fiscalo-react`)

- **Segundo punto de entrada:** `pos.html` → `src/pos/main.tsx` (Vite multipágina). Reutiliza `src/api`, `components/ui`, `styles`, `montosLinea`, `reciboHtml`, `printHtml` e `imprimirRecibo`, pero **no** importa `App.tsx` ni las vistas de app.\*: bundle chico y arranque rápido.
- **Un solo proyecto de Vercel para los dos dominios.** En `vercel.json`, **antes** de la regla que atrapa todo:
  ```json
  { "source": "/(.*)", "has": [{ "type": "host", "value": "pos.fiscalpoint.com.do" }], "destination": "/pos.html" }
  ```
  La regla `/api/:path*` → `gratex.net` sirve igual para los dos. DNS: `CNAME pos` → Vercel.
- **Ojo: Vercel sirve primero el archivo que exista y después aplica los `rewrites`.** Con un
  `index.html` en la raíz, `pos.fiscalpoint.com.do/` entregaba la app (pedía login) y la
  regla de host solo funcionaba en otras rutas (`/caja`). Por eso el build saca la app como
  **`app.html`** (plugin `appHtmlSinIndex` en `vite.config.ts`) y la regla que atrapa todo
  apunta a `/app.html`. En desarrollo Vite sigue sirviendo `index.html` en `/`.
- **Almacenamiento en pos.\*:** `fiscalpoint.pos.equipo` (token de equipo + caja) y `fiscalo.impresora` (propio de este dominio). La sesión del empleado vive **solo en memoria**: recargar la página vuelve a pedir PIN.
- **Botón POS en app.\*:** `src/components/layout/Navbar.tsx`, junto al dropdown "Nueva".

### 9.2 Autenticación: tres niveles

```
app.* (admin con módulo pos)
   │  POST /api/auth/pos-handoff            -> código de 60 s, un solo uso
   ▼
pos.*/#code=…  ──canje──►  sesión de admin (solo en memoria, solo para habilitar)
   │  POST /api/pos-admin/equipos           -> token de EQUIPO (tenant + caja), en localStorage
   ▼
Pantalla de PIN
   │  POST /api/pos/sesion {pin}            -> token de SESIÓN de empleado (en memoria)
   ▼
Ventas: Authorization: Bearer <token equipo>  +  X-POS-Sesion: <token sesión>
```

- `auth` es `public` en `config/permissions.php`: `pos-handoff` valida el token del usuario **en el controller** y exige ser usuario de la empresa (hasta A5b, el módulo `pos`).
- **Usuarios de FiscalPoint (A5b):** `POST /api/pos/yo` y `POST /api/pos/yo/pin` llevan **a la vez** el token del equipo y el `Bearer` del usuario (el que saca el canje del código o su login). El controller valida el Bearer con `AuthMiddleware` y exige que sea de la empresa del equipo (`EQUIPO_OTRA_EMPRESA`); el gate no cambia (`'pos' => 'pos-caja'`). pos.\* cierra esa sesión de FiscalPoint en cuanto sabe qué le toca.
- **Principal nuevo `pos-caja`** en `PermissionGate`, análogo a `integration`: el gate resuelve el tenant desde el token de equipo (tabla del master) y el controller valida la sesión del empleado.
- **Mapa de rutas** (toda ruta nueva **tiene** que estar mapeada, o el tenant no se resuelve y el 500 sale vacío):
  - `'pos' => 'pos-caja'`
  - `'pos-admin' => 'pos'`
  - `'pos'` se agrega al `catalog` como módulo de administración.
- **PIN:** se guarda `pin_hmac = HMAC-SHA256(pin, POS_PIN_PEPPER ‖ tenant_id)` con índice `UNIQUE`. Así se busca al empleado por PIN en una sola consulta y la unicidad la garantiza la BD. Un volcado de la BD sin el pepper no permite probar los 10⁴ PINs. `POS_PIN_PEPPER` es un secreto **nuevo** en `.env`: no reutilizar ninguno de los que estuvieron expuestos.
- **Bloqueo:** el contador de fallos va por equipo, en el servidor (no en el navegador): `pos_equipos.intentos_fallidos`, `bloqueado_hasta` y `bloqueos_seguidos` (progresivo).

### 9.3 Modelo de datos

**Master — `db/master_migrations/012_pos.sql`**

| Tabla / columna | Contenido |
|---|---|
| `tenants.pos_enabled` | `TINYINT(1) NOT NULL DEFAULT 0` |
| `pos_handoff_codes` | `code_hash`, `user_id`, `tenant_id`, `expira_at`, `usado_at` |
| `pos_equipos` | `tenant_id`, `caja_id`, `token_hash` UNIQUE, `habilitado_por` (user_id), `created_at`, `last_used`, `revocado_at`, `intentos_fallidos`, `bloqueado_hasta` |

**Tenant — `db/migrations/030_pos.sql`** (y reflejado en `db/tenant_schema.sql`)

| Tabla / columna | Contenido |
|---|---|
| `pos_cajas` | `nombre` UNIQUE, `activa`. Nace con una fila "Caja 1" si la empresa no tiene ninguna (migración 041; se renombra y se desactiva, no se borra) |
| `pos_empleados` | `nombre`, `rol` (`cajero`/`supervisor`), `pin_hmac` CHAR(64) UNIQUE, `activo`, `created_at` |
| `pos_sesiones` | `empleado_id`, `equipo_id`, `token_hash`, `created_at`, `cerrada_at` |
| `pos_turnos` | `caja_id`, `empleado_id`, `abierto_at`, `fondo_inicial`, `estado`, `cerrado_at`, `cerrado_por`, `conteo_json` (denominaciones), `efectivo_contado`, `efectivo_esperado`, `diferencia`, `totales_json` (foto del cierre), `nota`. Un solo turno abierto por caja y por empleado (se garantiza con una columna `abierto` NULL/1 en `UNIQUE(caja_id, abierto)` y `UNIQUE(empleado_id, abierto)`) |
| `pos_caja_movimientos` | `turno_id`, `factura_id`, `tipo` (`VENTA`/`DEVOLUCION`; extensible), `forma_pago` (código DGII), `monto`, `monto_recibido`, `devuelta`, `iniciada_at` (primer artículo, para la métrica), `created_at` |
| `product_barcodes` | `product_id` (FK `ON DELETE CASCADE`), `codigo` VARCHAR(64) UNIQUE |
| `facturas` + | `turno_id`, `pos_empleado_id`, `pos_idempotency_key` CHAR(36) UNIQUE, `envio_pendiente` TINYINT DEFAULT 0 (el indicador de precios con ITBIS se lee del XML: no lleva columna) |

**Tenant — `db/migrations/040_pos_empleados_usuario.sql`** (A5b; y reflejado en `db/tenant_schema.sql`)

| Columna | Contenido |
|---|---|
| `pos_empleados.user_id` | `INT(11) NULL`, UNIQUE: el usuario de FiscalPoint (`master.users.id`) del que es empleado; `NULL` = creado a mano |
| `pos_empleados.pin_hmac`, `pin_generado_at` | Ahora aceptan `NULL`: PIN **pendiente** (un usuario que todavía no lo creó). El UNIQUE de `pin_hmac` admite varios `NULL`, y un PIN pendiente nunca coincide al entrar |
| `pos_empleados.pin_choques`, `pin_choque_at` | Cuántos PIN no disponibles eligió y cuándo fue el último (el límite de A5b) |

**Tenant — `db/migrations/029_precios_4_decimales.sql`** (aparte: afecta a toda la app) — *escrita en la fase 0*
- `products.precio`, `precio_2`, `precio_3` y `precio_4` → `DECIMAL(18,4)`. Antes de correrla, revisar todo lo que lee esas columnas (Q5).

### 9.4 Rutas

| Método y ruta | Principal | Qué hace |
|---|---|---|
| `POST /api/auth/pos-handoff` | usuario de la empresa | Genera el código de traspaso |
| `POST /api/auth/pos-handoff/canje` | público | Código → sesión del usuario (para habilitar el equipo si administra, o para crear su PIN, A5b) |
| `POST /api/pos-admin/equipos` | usuario (`pos`) | Habilita el equipo → token de equipo |
| `GET/POST/PUT /api/pos-admin/cajas` | usuario (`pos`) | Gestión de cajas |
| `GET/POST/PUT /api/pos-admin/empleados` | usuario (`pos`) | Empleados; `POST …/{id}/pin` regenera el PIN (a un usuario de FiscalPoint se lo restablece); `POST …/sincronizar` crea los empleados de los usuarios (A5b) |
| `GET /api/pos-admin/turnos` · `/{id}` | usuario (`pos`) | Cierres y su detalle |
| `DELETE /api/pos-admin/equipos/{id}` | usuario (`pos`) | Revoca un equipo |
| `POST /api/pos/sesion` · `DELETE` | `pos-caja` | Entrar con PIN · bloquear o salir |
| `POST /api/pos/yo` · `POST /api/pos/yo/pin` | `pos-caja` + `Bearer` de usuario | Qué le toca a un usuario de FiscalPoint (se crea su empleado) y crear su PIN (A5b) |
| `GET /api/pos/catalogo` | `pos-caja` | Productos, precio final, códigos, categorías |
| `GET/POST /api/pos/turno` · `POST /api/pos/turno/cerrar` | `pos-caja` | Turno actual, apertura y cierre |
| `POST /api/pos/autorizar` | `pos-caja` | Valida un PIN de supervisor para una acción y devuelve un permiso de un solo uso |
| `POST /api/pos/clientes/rnc` | `pos-caja` | Busca el cliente o lo crea desde la DGII (F2) |
| `POST /api/pos/ventas` | `pos-caja` | Emite (§9.5) |
| `GET /api/pos/ventas?turno=actual` | `pos-caja` | Ventas del turno |
| `POST /api/pos/devoluciones` | `pos-caja` | E34 (D3) |
| `POST /api/pos/pendientes/reenviar` | `pos-caja` | Reintenta los envíos pendientes (F7) |

El recibo sale de los endpoints que ya existen: `GET /api/facturas/{id}/pdf?formato=pos&format=datos`. Desde el principal `pos-caja` hay que permitirlo solo para facturas del tenant del equipo.

### 9.5 Emisión: `POST /api/pos/ventas`

1. Valida equipo, sesión, turno propio abierto y conexión.
2. **Idempotencia:** si `pos_idempotency_key` ya existe, devuelve esa factura tal cual.
3. Arma las líneas **en el servidor** desde `product_id` (el POS manda también `lista`, un índice de 1 a 4, nunca un monto), porque el navegador no manda precios. La excepción son V7 y V9, que llegan con su permiso de supervisor de un solo uso.
4. Precio unitario = precio final. Con `IndicadorMontoGravado = 1`:
   - `MontoItem = round(cant × precio_final, 2) − descuento`;
   - por tasa: `gravado = round(Σ MontoItem / (1 + tasa), 2)` e `ITBIS = Σ MontoItem − gravado`;
   - el total es la suma exacta de las líneas.

   Hoy `EcfItemMapper::totales` solo sabe calcular sobre el neto, y el builder solo respeta `indicador_monto_gravado` con `strict_input`. Hay que agregar el modo "precios con ITBIS" sin tocar la ruta de app.\*. El RFCE (`RFCEXmlBuilder`) recibe los mismos totales.
5. `TablaFormasPago` con la forma elegida y el monto total.
6. Llama a `ECFEmissionService::emitir` con el gancho write-ahead (`reservar` / `confirmar` / `incierto`), un timeout de DGII de 5 s y las opciones del POS: `reclamar_secuencia = false` (el número impreso nunca vuelve al contador), `autenticar_despues_de_reservar = true`, `numerar_sin_rango = true` y `validar_vigencia_certificado = true` (un certificado vencido sale como factura simple). La factura se guarda **antes** de enviarla, con `pos_idempotency_key`, `turno_id`, `pos_empleado_id`, `indicador_monto_gravado = 1` y `envio_pendiente = 1`; una reserva con la misma clave es una venta repetida.
7. **Entrega** (`PosVenta::entregarVenta`, idempotente bajo el candado de la clave): el movimiento de caja si la factura aún no tiene uno, la salida de inventario una sola vez y la auditoría `POS_VENTA`, tras cualquier resultado guardado (aceptada, rechazada o sin respuesta). Si el e-CF no se pudo generar antes de guardar, la misma entrega sobre una factura simple.
8. Responde con la factura y los datos del recibo (`ReciboDatos`) **en la misma respuesta**, para imprimir sin otra petición.

**Lo que lee precios de `factura_items`** (revisado en la fase 0, V-3): `ReporteVentasModel` y `Reporte607Model` suman `subtotal` como base e `itbis_amount` aparte, así que funcionan sin cambios porque `subtotal` sigue siendo neto. `EcfDocumento` (RI carta, tirilla y recibo web) y el detalle del front (`InvoiceDetailView`) muestran como valor de la línea `subtotal + itbis_amount` cuando el XML dice `IndicadorMontoGravado = 1`. `facturaSimpleController` y `FerreteriaFormato` no tocan e-CF. Las notas de crédito de app.\* no copian las líneas de la original.

### 9.6 Reintentos

- Si cPanel tiene cron: `tools/pos_reenviar_pendientes.php` cada 5 min, para todos los tenants con `pos_enabled`.
- Si no: el POS llama a `/api/pos/pendientes/reenviar` al abrir, cada 2 min mientras está abierto y tras cada venta (es lo que hay hoy).
- Usa `consultarEstadoRFCE` / `consultarEstado` / `consultarTrackIds`, que ya existen, antes de reenviar, para no duplicar un envío que sí llegó, y reenvía el XML ya firmado: el RFCE si hay `rfce_xml`, el e-CF completo si no.
- Elige las ventas del POS con `envio_pendiente = 1`, salta las `PENDIENTE_ENVIO` y `ENVIO_INCIERTO` de menos de 2 minutos, las ventas cuya petición sigue viva y las `sin_rango` sin un rango que las cubra, y escribe con compare-and-set (detalle en `docs/integrations/pos-write-ahead.md` del API).

### 9.7 Auditoría

`AuditLogger` → `audit_logs` (master), módulo `pos`. Los empleados no son usuarios del master: `user_id` NULL y en el detalle van `pos_empleado_id`, nombre, `caja_id`, `turno_id` y `autorizado_por`.

---

## 10. Métricas de éxito

| Métrica | Cómo se mide | Meta del piloto | Ideal |
|---|---|---|---|
| **Tiempo por venta** (primer artículo → respuesta de emisión) | `pos_caja_movimientos.iniciada_at` → `created_at` | Mediana ≤ 15 s (≤ 3 artículos) | ≤ 10 s |
| Tiempo de emisión en el servidor | Log por venta | p95 ≤ 5 s | p95 ≤ 2 s |
| Ventas con envío pendiente | `facturas.envio_pendiente` | < 2 % | < 0.5 % |
| Rechazos de la DGII | `estado_dgii` de las ventas POS | **0** | 0 |
| Diferencia total ≠ al centavo (góndola vs e-CF) | Prueba 7 × RD$25 y muestreo de ventas | **0 casos** | 0 |
| Turnos que cierran con diferencia ≠ 0 | `pos_turnos.diferencia` | Línea base | Tendencia a la baja |
| Ventas con cambio de precio o "Varios" | Auditoría | < 5 % (más indica un catálogo incompleto) | < 2 % |
| Tenants usando el POS | `pos_enabled` + ventas en 30 días | — | 3 a los 60 días de v1 |

**Revisiones:** al final de cada semana del piloto, y una revisión final el
2026-11-19, que decide el lanzamiento.

## 11. Fase 0: validaciones con criterio de salida

Antes de construir la pantalla de venta. Fecha límite: **lunes 2026-10-12** para F4.

| # | Validación | Cómo | Pasa si | Si falla |
|---|---|---|---|---|
| V-1 | `IndicadorMontoGravado = 1` | En producción (Gratex, certecf ya no recibe envíos): un E32 por RFCE de 7 × RD$25, un E31 de 3 × RD$10 y una E34 parcial sobre el E32 | Los tres ACEPTADOS y el total es exacto | Plan B de F4 (`= 0`, neto a 4 decimales, ±1 centavo) |
| V-2 | RI y 607 con `= 1` | Imprimir carta y tirilla de V-1 y generar el 607 del día | Líneas, ITBIS y totales correctos | Ajustar `EcfDocumento` / `Reporte607Model` |
| V-3 | Lectores de `factura_items` | Revisar los 6 archivos de §9.5 | Ninguno asume neto sin mirar el indicador | Ajustarlos antes del piloto |
| V-4 | Latencia | Medir 20 emisiones E32 reales | p95 ≤ 5 s | Revisar el token DGII (caché) y el orden firma → envío |
| V-5 | Impresión | Diálogo normal del navegador + la térmica POS 80 del piloto | Imprime a 80 mm, corta al final y el QR escanea | Ajustar el driver (márgenes, papel en blanco al final) |
| V-6 | Comprador en E32 ≥ RD$250k | Formato e-CF / XSD | Regla confirmada | Ajustar F3 |
| V-7 | E34 sobre un E32 de consumidor final | Emitirla con el flujo actual | ACEPTADA, con el código de modificación correcto | Ajustar D3 |
| V-8 | Lectores de `products.precio` | Revisar el front y el back antes de la migración 029 | Inventario completo | No correr la 029 hasta tenerlo |

### Resultado al 2026-10-08

| # | Estado | Qué salió |
|---|---|---|
| V-1 | **PASA** | Probado en producción el 2026-10-08, todo con `IndicadorMontoGravado = 1` y sin un solo reparo de montos. **E320000000001** (E32 por RFCE, 7 × 25.00 = **175.00** exacto): *Aceptado*, sin mensajes. **E340000000007** (devolución 2 × 25.00 = 50.00): *Aceptado*. **E310000000058** (E31 gravado + exento, 60.00) y **E340000000006** (su anulación): *Aceptado Condicional* solo por el RNC del comprador de prueba (131880681, código 1385). El rango E32 (autorización 6005547018, 1–100) se registró ese día con vencimiento 2099-12-31 porque la DGII lo da sin vencimiento (N/A). **Plan B descartado**: el POS emite con precios con ITBIS incluido |
| V-2 | **PASA** | Recibos de E32 y E34 en tirilla: "Consumidor Final", 7 × 25.00 = 175.00 con ITBIS 26.69 y pie 148.31 / 26.69 / 175.00; la devolución 2 × 25.00 = 50.00 con 42.37 / 7.63. Timbre con código y QR. El 607 de octubre trae E310000000058 y E340000000006 con 55.42 / 4.58 / 60.00, compensándose |
| V-3 | **Hecho** | Ver §9.5. Se corrigió `EcfDocumento` y el detalle del front (`InvoiceDetailView`); los reportes no cambian |
| V-4 | Primeros datos | Emisiones reales del 2026-10-08, medidas desde el cliente (incluye la red): E32 por RFCE 1.45 s, E34 1.68 s y 2.31 s, E31 1.49 s. Todas por debajo de la meta (p95 ≤ 5 s). Falta una muestra mayor durante el piloto |
| V-5 | Pendiente | Se prueba con la impresora física |
| V-6 | **Hecho** | Sí, es obligatorio (norma de la RI). Destapó un error que ya existía: un E32 ≥ RD$250k sin cliente salía sin `<Comprador>` y la DGII lo rechazaba. Ahora responde 422 antes de reservar el e-NCF |
| V-7 | **PASA** | E340000000007 sobre E320000000001, **sin cliente y sin `<Comprador>`**: *Aceptado*. Antes era imposible (la E34 exigía `client_id` y el builder escribía `<RazonSocialComprador>` vacío). Código de modificación usado en la parcial: 3 (Q3 sigue abierta para la total) |
| Incidente | **Resuelto** | La prueba del E31 no mandaba `user_id`; en producción `facturas.user_id` es `NOT NULL`, así que el INSERT falló **después** de que la DGII recibió E310000000058. Se consultó con `consultar_ecf_dgii`, se anuló con E340000000006 y se registró con `tools/rescate_E310000000058.sql` (factura 1385). Arreglo desplegado: la emisión toma el usuario del token si el body no trae `user_id`, y responde 422 antes de reservar el e-NCF |
| V-8 | **Hecho** | Las tres tablas de líneas ya guardan 4 decimales. Migración `029_precios_4_decimales.sql` escrita (idempotente, para phpMyAdmin) |
| F8 | **Hecho** | Aviso de "carga manual" corregido en el código y en `docs/api/facturas.md` y `docs/integrations/dgii-ecf.md` |

## 12. Plan: 4 semanas hasta el piloto

**Avance al 2026-10-08:** fase 0 cerrada (§11). Del backend de la semana 1 está
hecho y probado: migraciones `master 012`, `029` y `030` (en MySQL 8, dos corridas
cada una e idénticas al snapshot), traspaso de sesión (A2), administración de cajas,
empleados y equipos (K1, A5, A4), PIN con bloqueo y sesiones (A6, A7), `pos_enabled`
(A8) y el principal `pos-caja` en el gate. Contrato en [../api/pos.md](../api/pos.md);
`tools/test_pos_backend.php` da 89/89 con el gate en enforce y en sombra (PIN de 4 dígitos con bloqueo progresivo, cambiado el mismo día).

**Semana 2, front (2026-10-08):** `pos.html` + `src/pos/` en fiscalo-react (bundle propio:
19 KB + el bloque compartido), regla de host en `vercel.json` y botón **POS** en el navbar
de app.\* (A1). Pantallas: habilitar el equipo (login de admin o código del botón; elegir o
crear la caja; reemplazar con confirmación), PIN de 4 dígitos (teclado en pantalla y
físico, intentos restantes, cuenta regresiva del bloqueo que sobrevive a la recarga),
pantalla del cajero con bloqueo manual y a los 10 min, aviso sin conexión. Probado de
punta a punta en el navegador contra el API local (Docker). **Falta:** configuración de
impresora del equipo (P6) y, en la semana 3, la venta.

**app.\*: Punto de venta (M1, 2026-10-08):** `src/features/pos/` en fiscalo-react, item
`punto-venta` en Ventas (módulo `pos` + `requierePos`: no se ve ni redirige mientras no se
sabe si la empresa tiene POS). Pestañas **Empleados** (alta con PIN visible una sola vez,
editar nombre/rol, activar/desactivar, PIN nuevo con confirmación) y **Cajas y equipos**
(alta/edición de cajas, equipo de cada caja con último uso y bloqueo, revocar con
confirmación, guía para habilitar una PC). `scripts/test-nav-formato.ts` 75/75 (18 casos
nuevos de la puerta del POS). Probado en el navegador contra el API local. **Falta:**
pestaña Turnos (con la semana 3) y M2/M3.

**Catálogo táctil y carrito (2026-10-08):** `GET /api/pos/catalogo` (C1–C4) con el precio
final calculado en enteros (`src/Pos/PosPrecio.php`, mitad hacia arriba; la venta tiene
que usar la misma función) y `tools/test_pos_backend.php` en 100/100. En el POS:
buscador "contiene" sin acentos (Enter con un solo resultado lo agrega), chips por
categoría, grilla con iniciales de color y semáforo de existencia; carrito con − / + /
teclado de cantidad (decimales solo si la unidad los admite), aviso "Sin existencia" /
"Solo hay N", total al centavo e ITBIS incluido con la regla de la DGII (por tasa, sobre
la suma). El carrito sobrevive al bloqueo. Cuentas en `src/pos/montos.ts`
(`scripts/test-pos-montos.ts` 37/37, con los montos reales de la fase 0). De paso: el PIN
se mandaba dos veces (el efecto dependía de un callback que cambiaba en cada render) y
la segunda sesión cerraba la primera; ahora se envía una vez por PIN tecleado.
**Falta para cobrar:** `POST /api/pos/ventas`, cobro y devuelta, impresión, turnos, y
registrar en la bitácora las ventas canceladas y las líneas quitadas (V4).

**Cobro (2026-10-08):** apertura de turno con fondo (`POST /api/pos/turno`, K2/K3; turno
ajeno bloquea el cobro, K4; banner de turno de ayer, K5) y `POST /api/pos/ventas`
(`src/Pos/PosVenta.php`): E32 a consumidor final < RD$250k, líneas armadas en el
servidor, clave de idempotencia + candado `GET_LOCK`, `TablaFormasPago` en RFCE **y**
e-CF, factura reservada antes de enviarla (`reservarFacturaECF` con el gancho write-ahead; el 10-08 salió como factura + caja en una transacción, ver `docs/integrations/pos-write-ahead.md`;
las columnas POS solo se escriben en ventas POS, app.\* intacto) y caja entregada de forma
idempotente, venta a nombre del admin
que habilitó la caja (`facturas.user_id` es NOT NULL; desde la decisión 45, si no es de la empresa, a nombre de su primer administrador). DGII sin respuesta en
`POS_DGII_TIMEOUT` → `ENVIO_INCIERTO` impreso y reenviado por
`/api/pos/pendientes/reenviar` (consulta antes de reenviar). En el POS: diálogo de cobro
(efectivo con devuelta y billetes, tarjeta, transferencia; F9/F2/F3), impresión del
recibo de app.\* (`reciboHtml` + `printHtml`), cobro "sin confirmar" que congela el
carrito y reintenta con la misma clave, configuración de impresora con hoja de prueba.
Pruebas: `tools/test_pos_venta.php` 48/48 contra la DGII simulada
(`tools/mock_dgii_local.php`), `test_pos_backend.php` 100/100, una emisión normal de app.\*
sin cambios, y de punta a punta en el navegador (venta en efectivo, respuesta perdida →
reintento → misma venta, DGII lenta → pendiente → aceptada sin reenvío).
**Falta:** cierre de turno (K6-K8) — hoy un turno no se puede cerrar —, ventas del turno y
reimpresión (K9/P5), E31 con RNC (F2), alerta de rechazo tardío en app.\*, V4 en la
bitácora, F9 (deshabilitar el cobro sin conexión; hoy queda "sin confirmar").

**Cierre de turno (2026-10-08):** las tres decisiones por defecto de §8 confirmadas por el
usuario (fondo como monto; cancelar y quitar líneas sin PIN pero registrado; el cajero ve
esperado y diferencia después de confirmar). Backend: `POST /api/pos/turno/cerrar`
(`src/Pos/PosCierre.php`) con conteo a ciegas por denominación, esperado (fondo + efectivo
− devoluciones; la pendiente cuenta), diferencia y la foto del reporte en
`pos_turnos.totales_json` (centavos); `POST /api/pos/autorizar` con PIN de supervisor
(fallos al bloqueo del equipo, un PIN de cajero responde `PIN_SIN_PERMISO`) → permiso
firmado de un solo propósito (`src/Pos/PosAutorizacion.php`, sin tabla); un supervisor con
sesión cierra sin permiso aparte; candado `GET_LOCK` por turno compartido con la venta (un
cierre espera a la venta en curso y una venta no entra a un turno cerrado); nota una vez,
hasta 30 min; `GET /api/pos/ventas` (K9); `POST /api/pos/eventos` (V4: canceladas y
líneas quitadas en `pos_caja_movimientos` con forma 0, sin migración); `GET
/api/pos-admin/turnos` y `/{id}`. POS: botón **Turno** (ventas del turno con reimpresión,
cerrar), conteo táctil con teclado, confirmación, resultado, nota, reporte impreso
(`src/pos/reporteCierre.ts`, el mismo que reimprime app.\*), y al terminar el turno propio
se bloquea la caja. app.\*: pestaña **Turnos** con filtros, diferencia resaltada y
detalle reimprimible. Pruebas: `tools/test_pos_cierre.php` 44/44,
`scripts/test-pos-cierre.ts` 18/18, venta 48/48, POS 100/100, y de punta a punta en el
navegador (cierre propio con faltante y nota, cierre ajeno con PIN de supervisor, lista y
reimpresión en app.\*).
**Falta:** E31 con RNC (F2), devoluciones E34 (D1-D5) y su efecto en el cierre, alerta de
rechazo tardío en app.\*, F9 sin conexión, y v1 (descuentos, cambio de precio, "Varios").

**E31 con RNC (2026-10-09):** `POST /api/pos/clientes/rnc` (`src/Pos/PosCliente.php`):
cliente existente por RNC (con o sin guiones) o creado desde el registro de contribuyentes
(`RNC_NO_ENCONTRADO` / `RNC_NO_DISPONIBLE`: sin crédito fiscal). `POST /api/pos/ventas`
con `tipo_ecf: "31"` + `client_id` (`CLIENTE_REQUERIDO`, `CLIENTE_NO_EXISTE`,
`CLIENTE_SIN_RNC`, `AUTOFACTURA`): e-CF completo con `IndicadorMontoGravado = 1`,
`TablaFormasPago` y el descuento del cliente por línea (V5, mismo redondeo que app.\*). La
emisión completa también tolera la DGII lenta (`ENVIO_INCIERTO`, con el XML ya
firmado y guardado) y el reenvío distingue RFCE de e-CF (`ConsultaResultado` por `trackId`;
`ConsultaTrackIds` antes de reenviar). POS: botón **Crédito fiscal (RNC)** / F4, ficha
del cliente (nuevo, descuento, aviso si el registro no lo da como activo), barra del
cliente en el carrito con subtotal y descuento, cobro "crédito fiscal" con su nombre,
aviso de RD$250,000 sin comprador, y "la DGII la está validando" en lugar de "no
respondió". El recibo lleva RNC y razón social del comprador. Pruebas:
`tools/test_pos_e31.php` 35/35 (cliente nuevo/existente/no inscrito/servicio caído,
validaciones, aceptado, descuento 10 %, rechazo al recibir y después, DGII lenta y caída
con su reenvío sin duplicar), venta 48/48, cierre 44/44, POS 100/100, y en el navegador
(E31 en efectivo → `ENVIADO` → aceptado por consulta; cliente con 10 % → 101.70; descuento
cambiado a 15 % a mitad de venta → `TOTAL_DISTINTO` → 96.05 → cobrado con tarjeta).
**Falta:** devoluciones E34 (D1-D5) y su efecto en el cierre, alerta de rechazo tardío en
app.\*, F9 sin conexión, y v1 (descuentos, cambio de precio, "Varios").

**Ajustes de la caja pedidos por el usuario (2026-10-09):**
- **Tarjeta del catálogo** (después de dos vueltas el mismo día): vertical, con la foto o las
  iniciales grande y centrada (72 % del ancho; crece con la tarjeta). Con el producto en la
  venta, montados sobre el borde: arriba a la derecha el **−** (con 1, lo saca) y el contador;
  arriba a la izquierda **quitar** (fuera con todas sus unidades). Las dos salidas se
  registran como línea quitada (V4). Van como botones aparte encima de la tarjeta; tocar la
  tarjeta agrega. La grilla deja aire entre tarjetas para que los botones no se monten.
- **Ventas del día** (botón en la barra de arriba): `GET /api/pos/ventas/dia`, las ventas de
  hoy del cajero en esa caja, de todos sus turnos, con total, resumen por forma de pago,
  crédito fiscal con su cliente, estado DGII y reimpresión. Solo lectura.
- **Vistas del catálogo:** tarjetas, compacta (más productos por pantalla, sin código) y
  lista (una fila por producto); **orden** por nombre, precio (menor o mayor primero),
  código o existencia (menor primero; servicios al final); **Mostrar** 200 / 300 / 500 /
  Todos (por defecto 200; si quedan fuera, la grilla lo dice y ofrece "Mostrar todos").
  Es preferencia del equipo (`localStorage` de pos.\*, `src/pos/catalogoVista.ts`).
- **Categorías:** si no caben en la fila, el botón **Todas (N)** las despliega en varias
  filas; al elegir una se pliega y la elegida queda a la vista.
- **Modo oscuro "gris"** (botón sol/luna en la barra de la caja; preferencia del equipo,
  `src/pos/tema.ts`): gris frío (fondo `#24272d`) en vez del casi negro de app.\*, mismo azul
  de acento y semánticos aclarados para contraste de 4.5:1 o más. Se aplica antes de pintar
  (no destella en blanco) y los colores se funden al cambiar.
- **Foto del producto** (una por producto, migración 032): se sube en app.\* (Productos y
  servicios) y reemplaza las iniciales en las tarjetas del POS; sin foto, o si no carga,
  siguen las iniciales. Ver [../modules/inventario.md](../modules/inventario.md).
Pruebas: `tools/test_pos_cierre.php` 50/50 (6 nuevas de ventas del día: turnos cerrados,
ayer no, otro cajero no, otra caja no, sin sesión 401), `scripts/test-pos-catalogo.ts`
17/17, y en el navegador con 262 productos y 17 categorías (de prueba, borrados después).

| Semana | Fechas | Qué |
|---|---|---|
| **1** | jue 8 – mié 14 oct | **Fase 0** (§11) · F8 (aviso) · migraciones: master 012, tenant 029 (precios, lista) y 030 (POS) · empleados, PIN y equipos en el backend · contador (Q1) · cron (Q4) |
| **2** | 15 – 21 oct | Subdominio y Vercel · `pos.html` · paso de sesión y habilitar equipo · pantalla de PIN y bloqueo · catálogo táctil, grilla y búsqueda · carrito (el escáner pasó a después del piloto) |
| **3** | 22 – 28 oct | `POST /api/pos/ventas` (precio con ITBIS, idempotencia, timeout de 5 s, pendientes) · cobro y devuelta · impresión · E31 con RNC · turnos (apertura, cierre a ciegas, denominaciones, reporte) · app.\*: cajas, empleados, equipos, ficha del producto · C8 sobre el catálogo de Gratex |
| **4** | 29 oct – 4 nov | Turno ajeno con supervisor · auditoría · banner sin conexión · reintentos · guía de la caja · pruebas de punta a punta · montar la caja del piloto |
| **Piloto** | **jue 5 nov** | Gratex vendiendo |
| 5–6 | 5 – 18 nov | **v1 durante el piloto:** cambio de precio, descuentos, "Varios", devoluciones E34 · correcciones del piloto |
| **v1** | **jue 19 nov** | Revisión de métricas → activar como complemento |

**El riesgo de la fecha:** V-1. Si `IndicadorMontoGravado = 1` no pasa el lunes 12,
el plan B no mueve la fecha, pero acepta ±1 centavo frente a la góndola.

## 13. Preguntas abiertas

| # | Pregunta | Quién | ¿Bloquea? | Para cuándo |
|---|---|---|---|---|
| Q1 | ¿Se puede entregar el recibo firmado **antes** de que la DGII responda (F6) y enviarlo después? Si no, F6 pasa a "bloquear hasta que responda" | Contador | **Sí**, para la semana 3 | 2026-10-21 |
| ~~Q2~~ | ~~¿Es obligatorio identificar al comprador en un E32 ≥ RD$250,000?~~ **Sí** (norma de la RI). Resuelto en la fase 0: la emisión responde 422 sin RNC/cédula | Ingeniería | — | Resuelta |
| Q3 | Código de modificación de la E34 de devolución: ¿1 total y 3 parcial? | Ingeniería / contador | No (es de v1) | 2026-11-05 |
| Q4 | ¿Hay cron en el cPanel de `smhynzte`? | Ingeniería | No (hay plan B) | Semana 1 |
| ~~Q5~~ | ~~Todo lo que lee `products.precio`~~ Resuelto en la fase 0 (V-8): las tres tablas de líneas ya guardan 4 decimales y nada lo recorta a 2. Migración 029 lista | Ingeniería | — | Resuelta |
| Q6 | Si el servicio de consulta de RNC está caído, ¿se permite escribir la razón social a mano para el E31? | Negocio | No | Semana 3 |
| Q7 | En efectivo los centavos no circulan: ¿cómo se cobra RD$10.50? ¿Redondeo al peso en el conteo? | Negocio / contador | No (el campo "otros/centavos" lo absorbe) | Piloto |
| Q8 | ¿Cómo se entrena a un cajero sin emitir e-CF reales? (N3) | Negocio | No | Antes de v1 |
| Q9 | Precio del complemento POS | Negocio | No | Antes de v1 |
