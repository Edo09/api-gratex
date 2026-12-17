# Retención de ISR en el E31 — diseño

Fecha: 2026-12-17. Estado: **pendiente de aprobación**.

## Intención

Un cliente necesita emitir facturas de crédito fiscal (E31) con retención de ISR y el
sistema no tiene la opción. El formato e-CF de la DGII (Formato Comprobante Fiscal
Electrónico V1.0) y el XSD de ejemplo (`samples/e-CF 31 v.1.0.xsd`) ya lo admiten, así que
el trabajo es que el API lo calcule, lo firme, lo guarde y lo devuelva.

Tamaño: **cambio pequeño-mediano** (un campo nuevo por línea, una suma en los totales, dos
columnas y su lectura). Diseño corto, plan corto.

## Lo que dice la DGII (leído, no supuesto)

- Bloque `Retencion` por ítem y `TotalISRRetencion` en el encabezado: "condicionales a que
  exista retención". Aplican a E31, E33, E34, E41 y E47.
- `MontoISRRetenido` es el ISR de la prestación o locación de **servicios**. El formato
  nombra la condición `IndicadorBienoServicio = 2` solo para el E41; para el E31 la tomo igual
  por prudencia (ver "Mis calls").
- `IndicadorAgenteRetencionoPercepcion`: `1` = retención (R). La percepción (`2`) no está vigente.
- `ValorPagar = MontoTotal - MontoAvancePago ± SaldoAnterior`: **no resta retenciones**.
  `MontoTotal` y `ValorPagar` no cambian.
- Consultas DGII 14/2024 y 23/2025: el Estado no aplica el 5 % a proveedores con e-CF
  "Aceptado" (Ley 32-23, E31 o E45). Las demás retenciones siguen vigentes. Esto no cambia
  el diseño: el porcentaje lo escribe quien emite.
- No confirmado por la DGII en lo que leí: quién llena el campo en un E31. Mi lectura: el
  emisor lo declara cuando existe retención.

## Objetivos

1. En un E31, cada línea de servicio acepta `isr_retencion_porcentaje` (0 a 100).
2. El API calcula el monto y lo firma en el XML: `Retencion/IndicadorAgenteRetencionoPercepcion = 1`
   y `MontoISRRetenido` por línea, y `TotalISRRetencion` en el encabezado.
3. La factura guarda el porcentaje y el monto por línea y los devuelve al consultarla.
4. Sin porcentaje, el comprobante sale exactamente como hoy (cero cambio para quien no lo usa).

## No-objetivos

- E33, E34, E41 y E47: el E41 y el E47 ya tienen su regla; E33/E34 admiten lo mismo y se
  pueden sumar después.
- Retención de ITBIS en el E31 (`MontoITBISRetenido`).
- La pantalla de captura: vive en el repo front (fiscalo), aparte.
- Cambiar `MontoTotal` o `ValorPagar`.
- Reportes 606/607 (ver "Fuera de esta entrega").

## Anti-objetivos

- Que un E31 sin retención cambie su XML, sus totales o su firma.
- Que el cliente pueda mandar un monto retenido que no cuadra con el porcentaje (la DGII
  rechaza el comprobante con el e-NCF ya consumido).

## Restricciones

- Migración 044 (la última en origin/master es la 043). Se escribe idempotente y se refleja
  en `db/tenant_schema.sql`. Corre en **cada** DB de tenant **antes** de subir el código
  (`tools/verificar_migraciones_tenant.sql`). Las columnas son opcionales (`NULL`), así que el
  código viejo sigue funcionando con la migración ya corrida.
- Las filas viejas quedan con `NULL`: "sin retención".
- Trabajar sobre main y empujar a origin/main; el API lo sube el dueño a cPanel.

## Enfoques considerados

| | A: solo XML | B: XML y guardado (elegido) |
|---|---|---|
| Migración | No | Sí, 044, en cada tenant antes del código |
| XML firmado con retención | Sí | Sí |
| Factura guardada y GET | Sin retención | Con porcentaje y monto |
| Editar una factura | El cliente reescribe el porcentaje | Se conserva |
| Costo | Bajo | Medio |

Se elige B: el cliente va a querer ver la retención en el historial de la factura y no tener
que reescribirla al editar. A se descarta porque deja el dato solo dentro del XML.

## Diseño

**Entrada.** Cada ítem de un E31 puede traer `isr_retencion_porcentaje`. Se acepta como
número (también `"10"` y `"10.5"`), con 0 a 100 y hasta 2 decimales. Un valor vacío o `null`
es "sin retención". `0` se trata como sin retención y no genera el bloque.

**Cálculo** (en `EcfItemMapper::map`, el punto por donde pasan app, integración y POS):

- Base = monto de la línea sin ITBIS y neto de descuento (la misma base imponible que se
  guarda en `subtotal`).
- `monto_isr_retenido = round(base × porcentaje / 100, 2)`.
- `indicador_agente_retencion_percepcion = '1'` cuando hay retención.
- Si el cliente manda `monto_isr_retenido` a mano **y** el porcentaje, manda el porcentaje
  (el monto se recalcula). Si manda solo el monto, se respeta tal cual (compatibilidad con la
  integración actual, que ya lo hace).

**Totales.** `EcfItemMapper::totales` suma `monto_isr_retenido` y devuelve
`total_isr_retencion` solo si la suma es mayor que cero. `MontoTotal` queda igual.

**Validación** (422 antes de firmar y de consumir el e-NCF):

- Porcentaje fuera de 0 a 100, o no numérico.
- Porcentaje en una línea de producto (`indicador_bien_servicio = 1`).
- Porcentaje en un tipo que no sea E31 (por ahora).

**Guardado.** Migración 044: `factura_items.isr_retencion_porcentaje DECIMAL(5,2) NULL` y
`factura_items.isr_retenido DECIMAL(18,2) NULL`. Los dos `INSERT` de `factura_items`
(`facturaModel.php`, la edición y la emisión) las llevan, y el `SELECT` de lectura las devuelve.

**Documentación.** `docs/api/facturas.md` (el campo, un ejemplo y la regla) y
`docs/api/referencia-endpoints-integracion.md` (la tabla de tipos del E31).

**Pruebas** (`tools/test_*.php`, al estilo del repo, sin servidor): cálculo y redondeo,
suma en totales, 422 de cada caso, que un E31 sin porcentaje no cambie su XML, y que el XML
con retención valide contra `samples/e-CF 31 v.1.0.xsd`.

## Fuera de esta entrega (y por qué)

- **PDF.** Los totales del PDF ya salen del XML firmado (`EcfDocumento::totalesDesdeXml`),
  así que mostrar "Retención ISR" en el pie es barato, pero cada plantilla (`FacturaTemplate`,
  `Tenant1Template` y las de marca) lo imprime a su manera y no verifiqué la regla de la
  representación impresa de la DGII. Va en un segundo paso, con su decisión.
- **606/607.** (Corregido tras la revisión final.) Me equivoqué al escribir que la 607 "hoy no sale
  de aquí": `Reporte607Model` ya toma `TotalISRRetencion` del XML firmado para su columna
  "Retención renta". Un E31 aceptado con retención aparece en la 607 con ese monto y, como el e-CF
  no tiene `FechaRetencion`, con el aviso "le falta la fecha de retención". No se cambió nada ahí:
  declarar la retención es el comportamiento que ese reporte ya tenía, y la fecha la completa quien
  presenta la 607.

## Mis calls (para que las revises)

1. Solo E31 al principio; 422 en los otros tipos.
2. La retención se limita a líneas de servicio, aunque el formato nombra esa condición solo
   para el E41.
3. `0` equivale a "sin retención".
4. El PDF y la 607 quedan fuera de la primera entrega.

## Pendiente del usuario

- Aprobar el diseño, y decir si el PDF va en esta entrega o en la siguiente.
