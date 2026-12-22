# Módulo de Cuentas por cobrar y por pagar

Cada factura y cada compra **a crédito** tiene su saldo, su vencimiento, sus abonos y su estado, con totales, antigüedad, estado
de cuenta por cliente o proveedor y saldos iniciales, y la lista de [pagos a proveedores](#pagos-a-proveedores). Todo en
**RD$**. Diseño (y el porqué de cada regla): [specs/cuentas-por-cobrar-pagar.md](../specs/cuentas-por-cobrar-pagar.md) y
[specs/pagos-a-proveedores.md](../specs/pagos-a-proveedores.md). No confundir con [Cobros](cobros.md), que lleva un cobro
mensual por cliente.

- Rutas: `/api/cuentas-cobrar` y `/api/cuentas-pagar` · módulos RBAC con el mismo nombre (operativos; `admin` los tiene por `*`).
  El módulo se exige siempre, también con `PERMISSIONS_ENFORCE` en sombra.
- Código: `src/Controllers/cuentasController.php`, `src/Models/cuentaModel.php` (SQL y transacciones),
  `src/Utils/Cuentas/CuentaReglas.php` (reglas puras), `CuentaSincronizador.php` (documentos → cuentas),
  `CuentaGuardas.php` (protege facturas y compras con abonos) y `src/Utils/Gastos/GastoCondicion.php` (condición de la compra).
- Base de datos: migración de tenant **046** (`db/migrations/046_cuentas.sql`, reflejada en `db/tenant_schema.sql`); permisos de los
  roles existentes: master **029** (`db/master_migrations/029_cuentas_permisos.sql`).
- Las empresas de integración no tienen base: el módulo no aplica.

## Modelo de datos

| Tabla | Qué guarda |
|---|---|
| `cuentas_config` | La fecha de arranque (una sola fila, `id = 1`) |
| `cuentas` | Una cuenta por documento: `tipo` (`cobrar`/`pagar`), `origen` (`factura`, `gasto`, `recibido`, `saldo`) con su referencia, `clave_compra` (RNC\|NCF), tercero (nombre y RNC copiados), `documento`, `fecha`, `fecha_vencimiento`, `monto`, `abonado`, `anulada_at` y motivo, `aviso`, clave de idempotencia |
| `cuenta_abonos` | Abonos: `monto`, `fecha`, `metodo`, `observaciones`, `automatico` (nota de crédito aplicada sola), `nota_ncf`, clave de idempotencia y anulación |

Además la 046 agrega `gastos.tipo_pago` y `gastos.fecha_limite_pago`, y en `ecf_recibidos` `tipo_pago`, `fecha_limite_pago`,
`ncf_modificado` y `monto_neto` (lo que se lee del XML una sola vez). La **047** agrega `gastos.metodo_pago` (cómo se pagó una
compra de contado o un gasto) y deja `gastos.rnc_proveedor` opcional (un gasto menor sin proveedor).

Los índices únicos (`factura_id`, `gasto_id`, `recibido_id`, `clave_compra`, `idempotency_key`) impiden dos cuentas para lo mismo.
`cuentas.abonado` es una caché que se recalcula desde los abonos vigentes en cada cambio, con la fila bloqueada. El estado no se
guarda: se deriva.

| Estado | Cuándo (en orden) |
|---|---|
| `Anulada` | la cuenta está anulada |
| `Saldada` | no queda saldo |
| `Vencida` | queda saldo y venció antes de hoy (fecha de RD); con abonos sigue «Vencida» |
| `Parcial` | queda saldo y tiene abonos |
| `Pendiente` | queda saldo y no tiene abonos |

## Qué genera una cuenta

Solo documentos a crédito, del ambiente activo y con fecha igual o posterior a la de arranque. Lo anterior que aún se deba entra
como saldo inicial. Sin fecha de arranque no se crea nada.

| | Documentos | Monto | Vence |
|---|---|---|---|
| Por cobrar | e-CF 31, 32, 33, 44, 45, 46 que valen (las ventas del punto de venta valen aunque estén en vuelo) | `MontoTotal` − retenciones de ITBIS e ISR del XML | `FechaLimitePago` del XML; si no, fecha + `dias_credito` (30) |
| Por cobrar | Facturas simples | total; con cargos y abonos de la hoja, el «Restante» | fecha + `dias_credito` (30) |
| Por pagar | Compras de «facturas de proveedores» (E31, E33, E41, E47) a crédito | total (las retenciones se anotan como abono) | `gastos.fecha_limite_pago` (fecha + 30) |
| Por pagar | e-CF recibidos (menos E34) | `MontoTotal` − retenciones | `FechaLimitePago`; si no, emisión + 30 |
| Ambas | Saldo inicial | lo que escribe el usuario | lo que escribe el usuario |

- Si da cero o menos, no hay cuenta.
- La misma compra por dos puertas (mismo RNC y NCF) es **una** cuenta y manda el e-CF recibido. Un recibido sin `TipoPago` o con
  XML ilegible no genera cuenta ni pisa la compra registrada a mano.
- La compra rechazada comercialmente no se debe. Una E41/E47 rechazada por la DGII sigue en Por pagar con un aviso: se saca
  pasándola a contado (ver abajo).

## Sincronización

Las cuentas se ponen al día **al abrir** la lista, el resumen o el estado de cuenta, antes de abonar y después de anular un abono.
**El código de emisión no cambia.** En orden: retira las cuentas cuyo documento dejó de valer, actualiza las que cambiaron, crea
las que faltan y aplica las notas de crédito. Repetirla no cambia nada.

- Retirar: sin abonos manuales, la cuenta se borra; con abonos manuales vigentes o anulados, queda **Anulada** (nada de la historia
  se borra). Si tiene abonos vigentes, la pantalla avisa que se registren en la cuenta nueva; no se traspasan solos.
- Si la sincronización falla, la respuesta llega igual con `aviso` y el error va al `error_log`.

### Notas de crédito y de débito

- Una E34 cuyo `ncf_modificado` es el documento de una cuenta abierta se aplica como abono automático, hasta el saldo. El exceso se
  muestra en `notas[].excedente` (no hay saldo a favor). Si la nota deja de valer, el abono se anula solo; no se anula a mano.
- Las compras E34 registradas a mano no dicen qué compra corrigen: el usuario la aplica como abono «nota de crédito».
- Una E33 es su propia cuenta. Los saldos iniciales no reciben notas automáticas.

## API

Sobre `{status, data}`; los errores `{status:false, error, codigo?, data?}`. Orden de revisión: token (401), módulo (403), ruta
(404) o método (405), y recién entonces la base. `{seg}` es `cuentas-cobrar` o `cuentas-pagar`.

| Método y ruta | Cuerpo / consulta | `data` |
|---|---|---|
| `GET /api/{seg}` | `?estado` (`abiertas` por defecto, un estado o `todas`), `?query`, `?page`, `?pageSize` | `filas`, `pagination`, `arranque`, `aviso` |
| `GET /api/{seg}/resumen` | | `total`, `vencido`, `tramos` (`vigente`, `d1_30`, `d31_60`, `d61_90`, `d90_mas`), `arranque`, `aviso` |
| `GET /api/{seg}/estado-cuenta` | `?client_id` \| `?rnc` \| `?nombre` | `tercero`, `resumen`, `filas`, `arranque`, `aviso` |
| `GET /api/{seg}/{id}` | | `cuenta`, `abonos`, `desglose` (`total`, `retencion_itbis`, `retencion_isr`, `abono_documento`), `notas` (`ncf`, `fecha`, `monto`, `aplicado`, `excedente`) |
| `POST /api/{seg}/{id}/abonos` | `monto`, `fecha`, `metodo`, `observaciones?`, `idempotency_key?` | `cuenta`, `abono`, `repetido` |
| `POST /api/{seg}/abonos/{id}/anular` | `motivo?` | `cuenta`, `abono`, `repetido` |
| `POST /api/{seg}/saldos` | `client_id` (cobrar) o `proveedor_id` (pagar), `monto`, `fecha`, `fecha_vencimiento`, `documento?`, `idempotency_key?` | `cuenta`, `repetido` |
| `POST /api/{seg}/{id}/anular` | `motivo?` (solo saldos iniciales sin abonos) | `cuenta`, `repetido` |
| `GET /api/{seg}/arranque` | | `fecha_arranque`, `editable` |
| `PUT /api/{seg}/arranque` | `fecha_arranque` (no futura) | `fecha_arranque`, `editable` |

Una cuenta: `id`, `tipo`, `origen`, `documento`, `tipo_documento`, `fecha`, `fecha_vencimiento`, `tercero` (`client_id`, `nombre`,
`rnc`), `monto`, `abonado`, `saldo`, `estado`, `con_abonos`, `aviso`. La lista va de la que vence antes a la que vence después.
`abiertas` son las no anuladas con saldo más las anuladas que tienen abonos vigentes, para que su aviso se vea.

Un abono: `id`, `monto`, `fecha`, `metodo` (`efectivo`, `transferencia`, `cheque`, `tarjeta`, `retencion`, `nota_credito`),
`observaciones`, `automatico`, `nota_ncf`, `anulado`, `motivo_anulacion`, `created_at`. La fecha no puede ser futura y el monto no
puede pasar del saldo. `retencion` salda sin que entre dinero.

**Fecha de arranque:** la primera vez la pone cualquiera. Corregirla es de un administrador y solo mientras no haya abonos puestos
a mano (también anulados) ni saldos iniciales; las cuentas se rehacen.

**Repeticiones:** con la misma `idempotency_key` y los mismos datos, abonar o cargar un saldo devuelve lo ya registrado con
`repetido: true` y no anota otro evento. Anular dos veces también responde `repetido: true`.

| `codigo` | HTTP | Cuándo |
|---|---|---|
| `EXCEDE_SALDO` | 422 | el abono pasa del saldo; `data.saldo` dice cuánto queda |
| `CLAVE_CON_OTROS_DATOS` | 409 | la clave ya se usó con otros datos |
| `ABONO_ANULADO` | 409 | la clave es de un abono que se anuló |
| `ABONO_AUTOMATICO` | 409 | se intentó anular una nota de crédito aplicada sola |
| `CUENTA_ANULADA` | 409 | abonar a una cuenta anulada |
| `CUENTA_DE_DOCUMENTO` | 409 | anular una cuenta que no es saldo inicial |
| `TIENE_ABONOS` | 409 | anular un saldo inicial con abonos |
| `FALTA_ARRANQUE` | 409 | cargar un saldo sin fecha de arranque |
| `ARRANQUE_FIJO` | 409 | corregir la fecha cuando ya hay abonos o saldos |

## Pagos a proveedores

`GET /api/cuentas-pagar/pagos` (en `cuentas-cobrar` no existe; permiso `cuentas-pagar`). Consulta: `proveedor_rnc` (con o sin
guiones) o `proveedor` (nombre exacto; solo busca entre los que no tienen RNC), `documento` (parte del número), `desde` y `hasta` (inclusive),
`page`, `pageSize`. `desde` posterior a `hasta` → 422. `data`: `filas`, `totales` (`pagado` y `no_monetario`, en texto),
`proveedores` (`nombre`, `rnc`: todos los que tienen alguna fila, sin aplicar filtros, por nombre), `pagination`, `arranque`,
`aviso`. Sincroniza antes de leer. No hay tabla de pagos: la lista se arma al leer.

Una fila: `tipo` (`abono` o `contado`), `id` (del abono o de la compra), `cuenta_id`, `gasto_id`, `fecha`, `proveedor`
(`nombre`, `rnc`), `documento` (NCF o «Por emitir»), `metodo`, `monto`, `anulado`, `anulado_motivo`, `observaciones`. De la
fecha más nueva a la más vieja.

- **`abono`:** los abonos puestos a mano en las cuentas por pagar (no las notas de crédito aplicadas solas). Uno anulado, o de una
  cuenta anulada (motivo «Cuenta anulada»), llega con `anulado: true`.
- **`contado`:** lo que se pagó al registrarlo, desde la fecha de arranque y del ambiente activo: gastos menores y compras de
  contado (todo menos E34). La misma compra escrita dos veces (RNC con y sin guiones) cuenta una. No sale si es a crédito o si
  tiene una cuenta viva (su e-CF recibido dice crédito). Sin forma guardada, `metodo` es `null`. Una E41/E43/E47 que la DGII no
  aceptó llega anulada («La DGII no la aceptó»).
- **Totales:** de todo el filtro (no de la página), sin lo anulado. `no_monetario` son las retenciones y notas de crédito puestas
  a mano; `pagado`, todo lo demás.

## Documentos con abonos

Con abonos manuales vigentes (también en Por pagar):

- Una factura simple o una compra **no se borra** y no pasa a contado; su monto no baja de lo abonado; la factura no cambia su
  retención ni su abono, ni se le pone una fecha anterior a la de arranque (la cuenta dejaría de seguirse). La factura simple
  responde **409** con el motivo.
- Borrar un documento sin abonos vigentes se lleva su cuenta (si tenía abonos anulados, queda Anulada).

## Condición de las compras

Ver [Gastos](gastos.md). Al registrar una compra (`POST /api/gastos`) viajan `tipo_pago` (1 contado, 2 crédito),
`fecha_limite_pago` y, a contado, `metodo_pago` (también en un gasto menor); `POST /api/gastos/{id}/condicion` los cambia. El
crédito no aplica a la E34 ni a los gastos menores. A crédito sin fecha:
fecha + 30. A crédito, la E41/E47 sale con `TipoPago = 2` y su `FechaLimitePago`; en el envío diferido el vencimiento no queda
antes del día del envío. Una E41/E47 solo se cambia mientras la DGII no la haya aceptado (`PENDIENTE_EMISION`, `ERROR`,
`RECHAZADO`, `NO_ENCONTRADO`) y no mientras se envía (409).

## Permisos y bitácora

Roles nuevos: `defaults.user` de `config/permissions.php` ya trae los dos módulos; los existentes los reciben con la 029. Eventos
(módulo = segmento de la ruta): `CREATE_ABONO`, `ANNUL_ABONO`, `CREATE_SALDO`, `ANNUL_SALDO`, `UPDATE_ARRANQUE`; la condición de una
compra es `gastos` / `UPDATE`.

## Despliegue

Este orden no se cambia:

1. **046** y **047** en la base de cada empresa (registrar una compra a crédito usa las columnas de la 046; la 047 deja
   guardar un gasto menor sin proveedor). Comprobar con `tools/verificar_migraciones_tenant.sql`: las dos deben decir
   `APLICADA` en todas.
2. **029** en la master.
3. Subir la API, **los archivos nuevos primero**: `src/Utils/Cuentas/`, `src/Utils/Gastos/GastoCondicion.php`,
   `src/Models/cuentaModel.php` y `src/Controllers/cuentasController.php`; después `facturaModel.php`, `gastoModel.php` y
   `GastoEnvioDiferido.php`; al final los controladores de facturas simples y gastos, `src/Router.php` y
   `config/permissions.php`. Los modificados exigen a los nuevos: al revés, fallan las facturas (también la emisión) hasta
   completar la subida.
4. Publicar la web.

Actualización «Pagos» (047), sobre una API que ya tiene cuentas: después de la 047, subir en este orden
`CuentaReglas.php`, `GastoCondicion.php`, `CuentaSincronizador.php`, `cuentaModel.php`, `cuentasController.php` y
`gastoModel.php`. Los cuatro últimos usan lo nuevo de los dos primeros: al revés, registrar un gasto o abrir las cuentas
falla hasta completar la subida.

## Pruebas

`php -d extension=pdo_sqlite tools/test_cuentas.php` (reglas, sincronización, notas, modelo, protecciones, condición de compra
y lista de pagos, sobre SQLite en memoria). Con `--fixtures=<carpeta>` escribe las respuestas reales del modelo que usa la web.

## Límites conocidos

- Los bloqueos de fila (`FOR UPDATE`) solo corren en MySQL: las pruebas en SQLite no los ejercen.
- La lista sincroniza en cada apertura; con muchos documentos a crédito es el primer lugar a mirar si va lenta.
- Sin estado de cuenta imprimible, envíos automáticos, mora ni saldo a favor.
- Una compra registrada a crédito cuyo e-CF recibido dice contado no sale en «Por pagar» ni en «Pagos» (manda el e-CF).
