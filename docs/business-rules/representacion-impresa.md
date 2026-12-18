# Representación Impresa (RI) del e-CF — Requerimientos DGII

Reglas de negocio de la norma DGII para la **Representación Impresa** de un e-CF: qué
elementos debe contener todo documento impreso/PDF. El motor que las implementa es
`src/Utils/FacturaPdfGenerator.php`; cómo se aplican por plantilla y branding está en
[../modules/branding-plantillas.md](../modules/branding-plantillas.md).

## 0. Disposición del modelo DGII (hoja carta, plantilla `clasico`)

La plantilla `clasico` (la de todo tenant sin otra configurada y la de `ri_desde_xml.php`) sigue el
modelo de RI de la DGII; moderno, compacto y los diseños a la medida que no extienden `clasico`
conservan el suyo (`FacturaTemplate::usaDisposicionNorma()`):

*   **Izquierda:** nombre del emisor (azul), RNC, Dirección, Teléfono/Correo y **Fecha Emisión** (DD-MM-AAAA).
*   **Derecha:** título del comprobante, **e-NCF**, **NCF Modificado** (E33/E34, justo bajo el e-NCF) y
    **Fecha Vencimiento** (DD-MM-AAAA; no va en E32/E34).
*   **Franja del cliente** entre dos reglas de color: *Razón Social Cliente* y *RNC Cliente*.
*   **Tabla con bordes** (Cantidad, Descripción, Unidad de Medida, Precio, ITBIS, Valor; Valor sombreado).
    La unidad sale como la sigla del catálogo; sin catálogo o con un código que no está en él (p.ej. `43`) sale
    **"Unidad"**, nunca el código.
*   **Pie:** QR a la izquierda con *Código de Seguridad* y *Fecha Firma* debajo; a la derecha el cuadro de
    totales (Subtotal Gravado, Total ITBIS, Total), con borde.

Un diseño a la medida que extiende `clasico` (toda `Tenant<id>` generada con
`tools/new_custom_template.php`) hereda este modelo; para conservar el suyo sobreescribe
`usaDisposicionNorma()` a `false`. Gratex (`custom:tenant1`, `Tenant1Template`) lo hereda: usa este
modelo, con ajustes propios (logo y sello más grandes, sin el nombre en texto bajo el logo, sin las
etiquetas de dirección/teléfono/correo, totales más grandes y en negrita: `Tenant1Template::ajustes()`).
Su diseño anterior (cliente a la derecha, "Tel.:" y "E-mail:" en una línea, banda de tabla negra, fecha
de emisión en fecha larga) vuelve con `usaDisposicionNorma()` en `false` en esa clase.

## 1. Encabezado de la Identidad Legal (Emisor)

Debe identificar claramente a la entidad que emite el documento:
*   **Nombre/Razón Social del Emisor:** Nombre legal de la empresa o persona física.
*   **RNC del Emisor:** Registro Nacional de Contribuyentes.
*   **Dirección Comercial:** Ubicación física, ciudad y sector.
*   **Información de Contacto:** Teléfono **obligatorio**; correo electrónico opcional. La DGII
    rechazó RI de certificación que no mostraban dirección ni teléfono del emisor ("N/D" no
    cuenta como dirección). Para una RI desde XML sin esos datos: `tools/ri_desde_xml.php
    --direccion=... --telefono=...`.

## 2. Identificación del Comprobante (e-CF)

Debe ubicarse generalmente en la parte superior derecha:
*   **Denominación del Tipo de e-CF:** Ejemplo: "Factura de Crédito Fiscal Electrónica".
*   **e-NCF:** El número de comprobante fiscal electrónico (ej: E310000000001).
*   **Fecha de Emisión:** Formato DD-MM-AAAA.
*   **Fecha de Vencimiento:** Requerida para facturas con valor fiscal. **No** va en E32 ni en E34:
    su e-CF no lleva `FechaVencimientoSecuencia` y la DGII observa la RI que la imprime (misma
    tabla que el XML, `ECFXmlBuilder::llevaFechaVencimientoSecuencia`).

## 3. Información del Receptor (Cliente)

*   **RNC/Cédula del Receptor:** Obligatorio para crédito fiscal y facturas de consumo $\ge$ RD$250,000.
*   **Razón Social/Nombre:** Nombre legal del cliente.

## 4. Detalle de Bienes o Servicios (Estructura de Tabla)

La tabla debe estar estandarizada con las siguientes columnas mínimas:
1.  **Cantidad:** Número de unidades.
2.  **Descripción:** Detalle claro del producto o servicio.
3.  **Unidad de Medida:** Siglas estándar (ej: UND, PZA, CAJ, PAQ).
4.  **Precio:** Costo unitario sin impuestos.
5.  **ITBIS:** El monto del impuesto calculado para esa línea.
6.  **Valor:** El subtotal de la línea (Cantidad x Precio) sin incluir el impuesto.

## 5. Cuadro de Totales

*   **Subtotal Gravado:** Suma de los montos antes de impuestos.
*   **Total ITBIS:** Sumatoria de los impuestos de todas las líneas.
*   **Total:** Monto final a pagar en pesos dominicanos (DOP).
*   **Factura simple (no e-CF):** no declara impuestos, así que su cuadro lleva solo **Subtotal** y
    **Total**; con cargos y abonos, una fila más por concepto (ver la sección 8).

## 6. Pie de Documento y Seguridad

Todo documento electrónico válido debe contener estos tres elementos en su RI:
*   **Código QR:** Un código de respuesta rápida para validación externa.
*   **Código de Seguridad:** Una cadena de 6 caracteres generada por la firma electrónica.
*   **Fecha Firma:** La marca de tiempo exacta de la firma digital con formato DD-MM-AAAA HH:MM:SS.

El Código de Seguridad y la Fecha de Firma van **debajo** del QR, no a su lado: la DGII observó
la RI que los tenía a la derecha. Vale para la hoja carta y para la tirilla POS.

## 7. Variaciones según Casos Especiales

*   **Notas de Crédito (E34) / Débito (E33):** Deben incluir el campo **"NCF Modificado"** para referenciar la factura original, **al lado del e-NCF** de la nota (justo debajo, en la identificación del comprobante). La DGII rechazó la RI que lo ponía aparte, bajo los datos del emisor.
*   **Modalidad de Envío Diferido:** Debe incluir una leyenda informativa indicando que la validez fiscal podrá consultarse tras 24 horas.
*   **Modalidad de Contingencia (Incapacidad Técnica):** Si el sistema falla, el modelo cambia a un formato **no electrónico** (Serie B), eliminando el QR y la firma digital en ese momento.
*   **Paginación:** Si el documento tiene más de una hoja, debe indicar "Página X de Y".

## 8. Factura simple con cargos y abonos

La factura simple (`tipo_ecf IS NULL`) no usa las etiquetas de la DGII (Subtotal Gravado, Total ITBIS):
imprime **Subtotal** y **Total**. Las empresas con la hoja de cotización «Ferretería» pueden agregarle
cargos y abonos (`ajustes`; ver [../api/facturas-simples.md](../api/facturas-simples.md#cargos-y-abonos-ajustes)).
Entonces el cuadro lleva **una fila por concepto con valor**, en este orden, con la letra y el ancho de cada
plantilla (hoja carta) y de cada rollo (tirilla POS):

| Fila | Valor | Negrita |
|------|-------|:-------:|
| Subtotal | suma de las líneas | no |
| Cargos bancarios | monto | no |
| Manejo bancario | monto | no |
| Mano de obra | monto | no |
| Total | Subtotal + los tres cargos (es `facturas.total`) | sí |
| Retención 5% | −5% del Subtotal | no |
| Abono | −monto | no |
| Restante | Total − retención − abono (solo si hubo retención o abono) | sí |

Sin cargos ni abonos el cuadro es el de siempre, de dos filas, idéntico. Las filas salen de
`FacturaSimpleAjustes::filasPapel` (a través de `EcfDocumento::filasTotales()`), así que la carta, la vista
previa y la tirilla dicen lo mismo; cada plantilla solo decide cómo se ven.

*   **Etiquetas cortas a propósito.** Cada una cabe en la celda de etiqueta de cada plantilla (28 a 38 mm) y en
    la columna de etiquetas de los tres rollos; `tools/test_factura_simple_ajustes.php` las mide contra las
    celdas reales. Un texto más largo se corta o se sale de la celda: hay que acortarlo, no ensanchar la celda.
*   **El cuadro sube desde el pie.** Cada fila de más lo sube 5 mm (la fila de abajo queda fija). Si la tabla
    llega a esa zona, el cuadro pasa a una hoja nueva, como ya pasa con el e-CF: no tapa ninguna línea. Con
    ocho filas y líneas de un solo renglón, desde unas 19 líneas el cuadro ya va a la segunda hoja.
*   **En la tirilla** cada fila es un renglón con su etiqueta y dos puntos; el Total y el Restante llevan
    `RD$` y van en negrita.
