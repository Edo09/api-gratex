# Cargos y abonos en la factura simple — diseño

Fecha: 2026-12-18. Estado: **aprobado por Edwin el 2026-12-18** (en la conversación, sobre el
diseño que se resume abajo).

## Intención

FERREHERRAMIENTAS VENTURA (el único tenant `app` con la hoja de cotización «Ferretería») pidió
que la factura simple tenga el mismo grupo **«Cargos y abonos»** que su cotización «Cotización
mercancías»: cargos bancarios, manejos de operaciones bancarias, costo de mano de obra, la casilla
«Retención Renta 5%» y el abono realizado. Hoy la factura simple solo tiene Subtotal y Total, y al
Facturar una cotización los cargos se pierden con un aviso («agrégalos como línea») y la
retención y el abono se descartan.

Tamaño: **cambio mediano** (tabla nueva, API, papel y tirilla, pantalla y conversión). Diseño
corto, plan con pruebas.

## Cómo es hoy (leído en origin/master)

- Factura simple = fila de `facturas` con `tipo_ecf IS NULL`. No va a la DGII ni al 607. No
  desglosa ITBIS: `total` = suma de las líneas. Una cotización que se factura pasa el ITBIS
  **dentro de cada precio** (`precio × (1 + tasa)`).
- La cotización de Ferretería guarda sus cargos en `cotizacion_ajustes` (una fila por concepto
  distinto de cero) y calcula con `FerreteriaFormato::totales()` (PHP) = `totalesFerreteria()`
  (TS), con el mismo redondeo (`Redondeo::r2`).
- Todos los papeles (Clásico, Compacto, Moderno, el de Ferreventura, el de Tenant9, el de Tenant1)
  y la tirilla de 80 mm sacan sus totales de las filas de `EcfDocumento::filasTotales()`. Para una
  factura simple esas filas son solo «Subtotal» y «Total».
- Uso real de Ventura (`smhynzte_002`, 2026-12-18): 122 facturas simples en tres meses, 17 a
  crédito; en sus 32 cotizaciones solo se usó mano de obra (3); nunca retención, abono ni cargos
  bancarios. Cerca de 4 de cada 10 líneas de sus cotizaciones son 0 % o exentas.

## Objetivos

1. Las empresas con la hoja de Ferretería ven en la factura simple, bajo el Subtotal, el grupo
   plegable «Cargos y abonos» igual que en la cotización.
2. Las cuentas son las de la cotización sin el ITBIS aparte (ver «Cuentas»).
3. El papel y la tirilla imprimen las filas que tengan valor.
4. Al Facturar una cotización, los cargos, la casilla de retención y el abono pasan a la factura.
5. `facturas.total` guarda el Total, así que el listado, el tablero y los reportes lo suman igual
   que hoy.

## No-objetivos

- Historial de pagos, cuentas por cobrar o mostrar el «Restante» en el listado: el abono es un solo
  monto, como en la cotización.
- E-CF (E31, E32…): no cambian.
- Una fila «Descuento» del documento: la factura simple ya tiene Desc. % por línea y la
  cotización, al facturarse, reparte su descuento entre las líneas.
- Otros formatos de cotización (Gratex, Estándar): no ven el grupo.

## Anti-objetivos

- Que una factura simple sin cargos ni abonos cambie su total, su papel o su respuesta.
- Que la cuenta de la pantalla y la del servidor difieran en un centavo.
- Que el orden de subida (API o pantalla primero) importe.

## Restricciones

- Migración de tenant **045** (la última en origin/master es la 044), idempotente, reflejada en
  `db/tenant_schema.sql`, `db/migrations/README.md`, `docs/database/schema.md` y
  `tools/verificar_migraciones_tenant.sql`. Corre **antes** de subir el código (CLAUDE.md).
- Sin Composer, PHP 8.3, sin sintaxis de PHP 8.4. Las pruebas son por CLI y no levantan servidor.
- Las etiquetas del papel caben en celdas angostas (28–34 mm en las cartas, 38 en la tirilla):
  son cortas y se miden con `GetStringWidth` en cada papel.
- fiscalo: `main` local tiene 6 commits de Cobros (Entrega 2, para enero): se trabaja desde
  `origin/main` y nunca se empuja `main` tal cual.

## Enfoques considerados

**Dónde se guardan los cargos y abonos**

| | A: tabla `factura_ajustes` (elegido) | B: 5 columnas en `facturas` | C: líneas de factura |
|---|---|---|---|
| Migración | Tabla nueva, vacía | `ALTER` a la tabla más usada, en cada tenant | Ninguna |
| Igual a la cotización | Sí (`cotizacion_ajustes`) | No | No |
| Retención y abono | Sí | Sí | No caben como línea |
| Reportes y existencias | No los toca | No los toca | Contarían como venta de producto |
| Costo | Medio | Medio | Bajo, pero pierde el dato |

Se elige A: espeja lo que ya funciona en la cotización, no ensancha `facturas` y no mezcla
cargos con productos. C es lo que hoy sugiere el aviso del Facturar y es lo que se quiere dejar.

**Base de la retención (decisión de Edwin: se acepta mi propuesta)**

La cotización calcula el 5 % del Sub-total **sin ITBIS**. La factura simple lleva el ITBIS dentro
del precio y no se puede separar (y cerca del 37 % de las líneas son 0 % o exentas). Se elige el
**5 % del Subtotal impreso** (5 % de 118,000.00 = 5,900.00). Al facturar una cotización con
retención el monto sale mayor que el de la cotización y la pantalla lo avisa. La alternativa
(teclear el monto de la retención en vez de marcar la casilla) es exacta pero se aleja de «justo
como en las cotizaciones»; queda descartada por ahora.

**Quién ve el grupo**

La API expone `factura_simple_ajustes` en `GET /api/branding` (verdadero solo si el formato de
cotización de la empresa es `ferreteria`) y la pantalla solo muestra el grupo si lo lee en
verdadero. Así el orden de subida no importa: una API vieja no manda la bandera y la pantalla
nueva no ofrece lo que la API no sabe guardar. La API, por su parte, rechaza con 422 cargos o
abonos distintos de cero de una empresa sin la hoja.

## Cuentas

```
Subtotal   = suma de las líneas (lo impreso, con el ITBIS ya dentro)
Total      = Subtotal + cargos bancarios + manejo bancario + mano de obra     (= facturas.total)
Retención  = casilla marcada ? r2(Subtotal × 5 %) : 0
Adeudado   = Total − Retención
Abono      ≤ Adeudado                       (422: «El abono (RD$ X) no puede ser mayor que lo adeudado (RD$ Y).»)
Restante   = Adeudado − Abono               (solo se imprime si hay retención o abono)
```

La retención y el abono nunca cambian `total`. Los montos son ≥ 0 con hasta 2 decimales, la
retención llega como booleano `retencion_isr` y los conceptos son los de la cotización sin
`descuento`.

## Diseño

- **Datos.** `factura_ajustes (factura_id, concepto, monto)` con `UNIQUE (factura_id, concepto)` y
  `ON DELETE CASCADE`, una fila por concepto distinto de cero (la retención se guarda como monto,
  como en `cotizacion_ajustes`). Solo se lee y se escribe para empresas con la hoja de Ferretería.
- **API.** `POST` y `PUT /api/facturas-simples` aceptan `ajustes` con la forma de la cotización.
  En el `PUT`, sin la llave `ajustes` se conservan los guardados (y el total se recalcula con las
  líneas nuevas); con la llave se reemplaza el conjunto completo. Si la factura tiene ajustes, el
  servidor calcula el `total` e ignora el que mande el cliente. `GET` devuelve `ajustes` (y
  `total` ya es el Total guardado); la vista previa calcula el Total con los mismos `ajustes`.
- **Papel y tirilla.** `EcfDocumento::filasTotales()` agrega, para una factura simple con ajustes,
  las filas con valor: cargos bancarios, manejo bancario, mano de obra, Total, «Retención 5%»
  (negativa), «Abono» (negativa) y «Restante». Sin ajustes salen las dos filas de hoy.
- **Pantalla (fiscalo).** El grupo plegable de la cotización (el mismo `CampoAjuste` y las mismas
  clases de `factura-doc.css`), una función pura de totales con la misma cuenta, el cuerpo del
  guardado, de la vista previa y del borrador, y el «Facturar» de la cotización pasa los tres
  conceptos con un aviso solo si la retención difiere.
- **Orden de subida.** Migración 045 (la corro yo con la consola SQL) → API (la sube Edwin a
  cPanel) → pantalla. Por la bandera de `branding`, la pantalla puede salir antes sin riesgo.

## Lo que queda al constructor

Los textos exactos de las etiquetas de papel (se ajustan al ancho de cada celda; el boceto de la
conversación es indicativo), el orden interno de las pruebas, y los mensajes de error que no
estén ya en la cotización.

## Mis calls (para que Edwin los revise)

- Las empresas con la hoja de Ferretería son la puerta; no hay un ajuste nuevo por empresa.
- El conduce no tiene cargos ni abonos, así que su «Facturar» no cambia.
- Un `total` en el cuerpo se ignora solo cuando la factura tiene ajustes; sin ajustes sigue
  mandando como hoy.
