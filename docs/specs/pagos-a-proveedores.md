# Pagos a proveedores

Aprobado el 2026-12-22. Amplía `docs/specs/cuentas-por-cobrar-pagar.md`.

## Intención

Pedido del usuario: «se crea una factura en el módulo de compras, a esa factura se le pueden hacer pagos desde el módulo de
pagos, y los pagos listados se pueden filtrar por factura o proveedor y fecha». Las compras de contado también salen, y
(pedido durante la construcción) «los gastos que se registren ya deberían aparecer como pagados».

Se busca un solo lugar para pagar y para ver cuánto se pagó, a quién y cuándo.

## Qué ve la persona

Menú **Finanzas → Pagos** (título «Pagos a proveedores»), después de «Por pagar». Mismo permiso que «Por pagar»
(`cuentas-pagar`): no hay permiso nuevo.

```
Pagos                                                  [+ Registrar pago]
Proveedor [Todos ▾]   Factura [________]   Desde [____]   Hasta [____]

Fecha   Proveedor        Factura         Cómo             Monto
22/12   Pimentel & Co    E310000099901   Transferencia   500.00   Anular
22/12   Ferretería X     E310000000456   Efectivo      1,180.00
22/12   Gasto menor      E430000000012   Efectivo        150.00
                                   Pagado 1,830.00 · Retenciones y notas 0.00
```

`Por pagar` sigue siendo lo que se debe; `Pagos`, lo que ya se pagó.

## Qué sale en la lista

1. Los abonos puestos a mano en las cuentas por pagar (compras a crédito, e-CF recibidos a crédito y saldos iniciales).
2. Lo que se pagó al registrarlo: las compras de contado (módulo Compras) y los gastos menores (módulo Gastos), desde la
   fecha de arranque, del ambiente activo, con su total y su fecha. No hay que anotar un pago aparte.
   - No sale como contado la compra que tiene una cuenta viva (por ejemplo, su e-CF recibido llegó a crédito): se debe.
   - Una E34 (nota de crédito) no es un pago.

No salen los abonos automáticos (las notas de crédito que el sistema aplica solo).

## Reglas

- Un abono anulado, o de una cuenta anulada, se ve tachado y no suma (lo de una cuenta anulada se vuelve a registrar en la
  cuenta nueva: sumar los dos lo contaría doble).
- Un comprobante propio (E41, E43 o E47) que la DGII no aceptó sale tachado y no suma (si se registró otra vez, contarlo lo
  pagaría dos veces).
- Totales del filtro completo, no de la página: «Pagado» (efectivo, transferencia, cheque, tarjeta y contado sin forma) y
  aparte «Retenciones y notas de crédito», que saldan sin que salga dinero.
- Filtros: proveedor (una lista con los que tienen pagos; se compara por RNC, o por nombre si no tiene), factura (parte del
  NCF o número) y fecha **del pago** desde/hasta. Orden: lo más reciente primero.
- **Registrar pago:** se escribe el proveedor (o el número de factura) → salen sus facturas pendientes con saldo → una → el
  formulario de abono de siempre (monto, fecha, cómo, observaciones). Cada pago va a una factura.
- **Anular:** desde la lista, con motivo, como en el detalle de la cuenta. Una compra de contado no se anula ahí: se le
  cambia la condición en Compras.
- Sin fecha de arranque la pantalla la pide, igual que «Por pagar».

## Cambios en Compras y Gastos

- Al registrar una compra de **contado** o un gasto menor: «¿Cómo se pagó?» (Efectivo preseleccionado, Transferencia,
  Cheque, Tarjeta). En las compras, lo mismo en «Cambiar condición». La forma de pago no viaja en el e-CF.
- Las compras de contado y los gastos anteriores a este cambio salen como «Contado», sin forma.

## Datos y API

- Migración de tenant **047**: `gastos.metodo_pago VARCHAR(20) NULL`. Se corre en todas las bases antes de subir la API. La
  forma se guarda en un UPDATE aparte, después de registrar: si a una base le falta la 047, el gasto o la compra se registra
  (y se emite) igual que hoy.
- `GET /api/cuentas-pagar/pagos`: filtros, filas, totales, paginación y fecha de arranque. Pone las cuentas al día antes de
  listar, como la lista de «Por pagar».
- Registrar y anular usan las rutas que ya existen. Sin migración de master.

## Cómo se arma la lista (enfoques)

- **Elegido:** al leer, se juntan los abonos, las compras de contado y los gastos. No hay nada nuevo que sincronizar. Se junta
  en PHP, sin UNION ni comparaciones de texto entre tablas (las pruebas corren en SQLite y las bases reales en MySQL).
- Descartado: crear para cada compra de contado una cuenta saldada con un abono automático. Llenaría «Por pagar» y los
  estados de cuenta de cuentas saldadas y complicaría la sincronización.
- Descartado: una tabla de pagos propia. Duplicaría los abonos.

## Fuera de alcance

- Un pago que cubra varias facturas.
- Lo mismo del lado de los clientes (cobros recibidos).
- Imprimir o exportar la lista.
- Mandar la forma de pago en el e-CF.
