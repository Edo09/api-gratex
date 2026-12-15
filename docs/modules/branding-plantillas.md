# Plantillas de Factura (Representación Impresa) por Tenant

Cada tenant elige cómo se ve su factura PDF (y su cotización): una plantilla
predefinida + un color de acento + su logo. Para clientes que pidan un diseño
totalmente a la medida existe la vía `custom:*` (sección final).

> Esto describe la **hoja carta**. La misma factura se puede imprimir en tirilla
> de 80, 76 o 72 mm con `?formato=pos` / `pos76` / `pos72`; el branding (plantilla, acento) no aplica
> ahí. Ver [representacion-impresa-pos.md](representacion-impresa-pos.md).

## Arquitectura

- **Contenido:** `src/Utils/Pdf/EcfDocumento.php`. Dueño de TODO lo que exige la
  norma DGII de Representación Impresa: identificación del e-CF (título, e-NCF,
  fechas), receptor, líneas con sus 6 datos obligatorios (Cantidad | Descripción
  | Und. Medida | Precio | ITBIS | Valor), totales (Subtotal Gravado / Monto
  Exento / Total ITBIS / Total), timbre (URL del QR + Código de Seguridad +
  Fecha Firma) y NCF Modificado / Motivo (E33/E34). Lo comparten la hoja carta y
  la tirilla POS: una regla de la norma se cambia una sola vez.
- **Motor de la hoja carta:** `src/Utils/FacturaPdfGenerator.php`. Coloca ese
  contenido en 8½×11 y agrega la paginación "Página X de Y".
- **Plantillas:** `src/Utils/Pdf/` — estrategia de dibujo (`FacturaTemplate`).
  Una plantilla solo decide CÓMO se ve cada bloque; por construcción no puede
  eliminar un elemento obligatorio de la RI.
- **Branding:** `BrandingResolver` lee `master.tenants` (`pdf_template`,
  `pdf_accent_color`, `logo_path`). Sin tenant resuelto (single-tenant) usa
  defaults: `clasico`, sin acento, logo global.

## Plantillas predefinidas

| Nombre | Diseño |
|---|---|
| `clasico` | El diseño histórico: logo izquierda, banda de tabla negra, sello + dos firmas. Default de todos los tenants. |
| `moderno` | Banda de acento a todo lo ancho (logo en recuadro blanco, contacto a la derecha), tabla y fila Total en acento, pie con regla fina sin sello. |
| `compacto` | Logo 45 mm, emisor condensado (Arial Narrow 8pt), cuerpo 8.5pt — más líneas por página. Pie mínimo. |

El acento (`pdf_accent_color`, hex `#RRGGBB`) colorea bandas/rellenos; el color
del texto sobre el acento lo decide `BrandingResolver::contrastText()`
(luminancia YIQ) — siempre legible, el tenant no lo elige.

## API — `/api/branding` (token del tenant; solo multi-tenant)

| Método | Ruta | Body | Notas |
|---|---|---|---|
| GET | `/api/branding` | — | `{template, accent_color, logo_path, has_custom_logo, logo_data_uri, available_templates, cotizacion_formato}`. `logo_data_uri` es el logo listo para `<img src>`: `logos/` no esta bajo `/api/public/`, asi que el `.htaccess` manda cualquier URL directa a `index.php`, y un `<img>` no puede mandar `X-API-KEY`. Null si el tenant no tiene logo. `cotizacion_formato` (`gratex` \| `ferreteria`, master_migration 011) es el formato de cotización del tenant: con él el front elige la pantalla. Solo lectura (se cambia por SQL; el PUT no lo acepta). `cotizacion_descuento` (booleano, siempre `true` en este código) avisa que el backend guarda el ajuste `descuento` de la cotización de Ferretería y lo imprime: el front solo ofrece el renglón "Descuento" si lo lee en `true` (un backend anterior no devuelve la clave y rechazaría el concepto). Ver [cotizaciones-formatos.md](cotizaciones-formatos.md) |
| PUT | `/api/branding` | `{template?, accent_color?}` | 422 si plantilla desconocida o hex inválido. `accent_color: null` limpia. |
| POST | `/api/branding/logo` | multipart `logo` | PNG/JPG real (getimagesize), máx 2 MB. Guarda `logos/<tenant_id>.<ext>`. |
| DELETE | `/api/branding/logo` | — | Borra el logo; vuelve al global. |
| POST | `/api/branding/preview` | `{template?, accent_color?, no_electronica?, grid?}` | PDF de muestra base64 (`?format=download`), **sin persistir**. `grid:true` superpone una rejilla de calibración (ver replicación abajo). |

La herramienta de operaciones `public/upload_logo.php` (token propio) sigue
funcionando y puede fijar el logo de cualquier tenant (útil en onboarding de
integración). Ambas vías comparten `src/Utils/LogoStorage.php`.

Para plantilla/acento existe la herramienta hermana `public/plantillas.php`
(token de operaciones propio, sin token del tenant): ver el branding actual,
previsualizar cualquier plantilla (incl. rejilla de calibración) y activarla
para cualquier tenant — el equivalente de operaciones de `/api/branding`.
Su UI web es `public/plantillas.html` (mismo patrón que `onboard.html` →
`create_tenant.php`): tarjetas de plantilla, selector de color y vista previa
del PDF embebida en la página.

Dimensiones y composición del logo (cajas por plantilla, proporción ~3:1,
lockup horizontal): ver la sección [Guía del logo del tenant](#guía-del-logo-del-tenant) abajo.

## Diseños a la medida (`custom:*`)

Cuando un cliente pide su propio formato de factura:

1. **Generar el andamiaje:** `php tools/new_custom_template.php <id>` crea
   `src/Utils/Pdf/Custom/Tenant<id>Template.php` (clase `Tenant<id>Template`,
   anotada y lista para personalizar; rehúsa sobrescribir). Convención de
   nombre: `custom:tenant<id>` → `Tenant<id>Template.php` (snake_case →
   StudlyCaps + `Template`). La base manual es
   `src/Utils/Pdf/Custom/EjemploTemplate.php` si prefieres copiar a mano.
2. **Diseñar** sobreescribiendo los hooks:
   - `drawCompanyHeader($pdf, $emisor, $logoPath, $variant)` — identidad del
     emisor (corre en cada página; `$variant` es `factura` o `cotizacion`).
   - `drawFooter($pdf)` — firmas/sello (el motor agrega la paginación después).
     Si el pie necesita datos del comprobante, `$this->documento()` devuelve
     el `EcfDocumento` en curso (p.ej. `fechaLimitePago()`, `tipoEcf()`); ver
     `Custom/Tenant1Template.php` (Gratex: aviso de fecha límite de pago).
   - `mostrarVencimientoPago()` — `true` por defecto: en ventas a crédito el
     motor imprime bajo las fechas "Crédito · Pago vence: dd/mm/aaaa" (gris,
     8 pt). Una plantilla que ya lo dice a su manera la apaga (Gratex).
   - `usaDisposicionNorma()` — `false` por defecto; `clasico` lo activa (la
     disposición del modelo de RI de la DGII) y toda `Tenant<id>` generada, que
     lo extiende, lo hereda. Para conservar un diseño propio sobre
     `ClasicoTemplate`, sobreescribirlo a `false`: así el clásico dibuja su
     emisor, banda de tabla y totales históricos (el diseño que tenía Gratex
     antes del modelo).
   - `ajustes()` — solo en subclases de `ClasicoTemplate`: medidas y etiquetas
     del clásico que una `Tenant<id>` retoca sin redibujar (caja del logo, nombre
     del emisor con logo, etiquetas de dirección/teléfono/correo, caja del sello,
     Y de las firmas, y letra/anchos/negrita de los totales). Se sobreescribe con
     `array_merge(parent::ajustes(), [...])`; lo que trae por defecto es lo que
     el clásico imprime hoy. Ejemplo: `Custom/Tenant1Template.php` (Gratex).
   - `drawItemsTableHeader($pdf, $widths, $labels)` — banda de la tabla
     (anchos y etiquetas los fija el motor: no se puede quitar una columna).
   - `drawTotals($pdf, $filas)` — cuadro de totales (filas DGII del motor).
   - `style()` — `body_font_size`, `line_height`, `title_font_size`.
   - `layout()` — `doc_id_y` (inicio del bloque e-NCF/fechas), `table_start_y`
     (el motor lo acota a [36, 120] mm; la zona de totales/QR es intocable) y
     `pie_y`: la Y donde empieza lo que `drawFooter` dibuja en cada hoja (sello,
     reglas, "Recibido por:", firmas). Las filas de la tabla pasan a la hoja
     siguiente antes de que su texto llegue ahí; el motor lo acota a
     [150, 259.4] mm y, sin la clave, usa 243. Si el pie de la plantilla cambia
     de altura, `pie_y` cambia con él: si queda por debajo del pie, las filas se
     imprimen encima. El 245 (con sello) / 258.5 (sin sello) del clásico solo
     vale para su propio pie: una subclase que redefine `drawFooter` (toda
     `Tenant<id>` generada) se queda en 243 hasta que declare su `pie_y`.
     En la última hoja el motor además deja libre la zona del QR y de los
     totales: si la tabla llega hasta ahí, totales y timbre van en una hoja nueva.
3. **Activar:** `UPDATE tenants SET pdf_template = 'custom:tenant<id>' WHERE id = <id>;`
   o `PUT /api/branding {"template": "custom:tenant<id>"}` (la API solo acepta
   la custom del propio tenant; las predefinidas son de todos).
4. **Verificar:** el cliente revisa con
   `POST /api/branding/preview {"template": "custom:tenant<id>"}` antes del
   go-live. Checklist DGII: emisor, e-NCF/fechas arriba a la derecha, receptor,
   6 columnas de items, totales, QR + código de seguridad + fecha firma,
   NCF Modificado en notas, "Página X de Y" en multipágina.

Si el archivo custom falta o la clase no extiende `FacturaTemplate`, el motor
cae a `clasico` — una factura siempre se puede imprimir.

Diseños a la medida que existen hoy:

| Valor | Tenant | Qué calca |
|---|---|---|
| `custom:tenant1` | Gratex | `clasico` (modelo DGII) con ajustes: logo y sello más grandes, sin nombre en texto bajo el logo ni etiquetas de dirección/teléfono/correo, totales más grandes y en negrita, y aviso de fecha límite de pago en el pie |
| `custom:tenant9` | Nuevas Ideas Noticias R.D. | Su factura de Excel: logo + nombre grande, columna de etiquetas en negrita (con su cuenta Banreservas), tabla y totales en blanco, "Entregado por / Recibido por". Disposición de la norma |
| `custom:ferreventura` | Ferretería Ventura | Su factura de Excel (serif, bandas azules). No sigue la convención `tenant<id>`: solo se activa por SQL |

## Replicar el formato existente de un cliente (PDF/escaneo)

Caso típico: el cliente ya tiene su factura impresa y quiere que su
Representación Impresa se vea igual. No es una capacidad nueva del motor — es
una plantilla `custom:tenant<id>` que **calca** su diseño. Lo que se reproduce
es lo **visual**; el contenido obligatorio DGII lo sigue poniendo el motor (ver
"Reglas duras").

**Lo que se puede calcar vs. lo que es fijo**

| Se puede calcar (visual) | Fijo por norma (no se mueve/cubre/quita) |
|---|---|
| Logo y su posición/tamaño | QR del timbre (y=205, x=20, 30 mm) y, debajo, Código de Seguridad + Fecha de Firma (hasta y≈243, x 20–110) |
| Colores (acento) y tipografías core | Cuadro de totales (anclado a y=-40) |
| Disposición del encabezado y del pie | Las 6 columnas obligatorias de items |
| Firmas/sello, reglas, banda de tabla | Paginación "Página X de Y" |
| Fuentes/interlineado (`style()`), márgenes verticales (`layout()`) | Etiquetas y orden de columnas/totales (los fija el motor) |

Si el formato del cliente choca con un elemento fijo, **gana la norma**: se le
explica el límite, no se fuerza.

**Pasos**

1. **Intake.** Conseguir el formato del cliente — lo usual es un **PDF** de una
   factura ya impresa o un **escaneo/imagen**. Identificar: logo, paleta de
   colores (en hex), tipografías (se mapean a las core de FPDF), y los bloques
   (encabezado, tabla, totales, pie, firmas, notas).
2. **Medir.** La página es **Letter = 215.9 × 279.4 mm**, origen (0,0)
   arriba-izquierda, todo en mm.
   - De un **PDF**: medir posiciones y márgenes en mm directamente (visor con
     regla, o exportar a imagen a 300 dpi: 1 mm ≈ 11.81 px).
   - De un **escaneo/imagen** (sin medidas exactas): encender la **rejilla de
     calibración** (abajo), superponer la vista previa sobre la imagen del
     cliente y leer las coordenadas a ojo; se afina iterando.
3. **Generar.** `php tools/new_custom_template.php <id>` crea
   `src/Utils/Pdf/Custom/Tenant<id>Template.php` (extiende `ClasicoTemplate`, ya
   imprime; cada hook trae un ejemplo comentado). Rellenar hook por hook:
   `drawCompanyHeader` (¡ambas variantes, `factura` **y** `cotizacion`!),
   `drawFooter`, `drawItemsTableHeader`, `drawTotals`, `style()`, `layout()`.
   Recordar: solo fuentes core + Arial Narrow con guard; color sobre acento
   siempre con `textOver()`.
4. **Rejilla de calibración.**
   `POST /api/branding/preview {"template":"custom:tenant<id>","grid":true}`
   superpone una rejilla cada 10 mm con números en cm. Imprescindible para el
   caso escaneo/imagen; quitar `"grid"` para ver el resultado limpio. La rejilla
   **nunca** aparece en una factura real (solo cuando el preview la pide).
5. **Activar.** `UPDATE tenants SET pdf_template='custom:tenant<id>' WHERE id=<id>;`
   o `PUT /api/branding {"template":"custom:tenant<id>"}`, o el cliente hace
   clic en la tarjeta **"A la medida"** en Configuración → Plantillas PDF.
6. **Verificar.** Vista previa sin rejilla + el **checklist DGII** (emisor,
   e-NCF/fechas, receptor, 6 columnas, totales, QR + código de seguridad +
   fecha firma, NCF Modificado en notas, "Página X de Y"). Confirmar que la
   **cotización** del mismo tenant también se ve bien (usa la misma plantilla,
   variante `cotizacion`).

> **Loop operativo (la máquina local no tiene BD):** la vista previa corre contra
> el **server**. El ciclo es: editar `Tenant<id>Template.php` → desplegar **ese
> único archivo** a `/home1/smhynzte/public_html/api/src/Utils/Pdf/Custom/` →
> previsualizar con rejilla (`curl -X POST ".../api/branding/preview?format=download"
> -H "Authorization: Bearer <tenant-token>" -d '{"template":"custom:tenant<id>","grid":true}'`)
> → superponer sobre la muestra del cliente → ajustar y repetir. No hace falta
> activar la plantilla para previsualizar; basta con que el archivo exista y el
> token sea del tenant. Archivos: `tools/new_custom_template.php` (generador),
> `src/Utils/Pdf/Custom/Tenant<id>Template.php` (lo que editas),
> `src/Utils/Pdf/Custom/EjemploTemplate.php` (base), `src/Utils/FacturaPdfGenerator.php`
> (motor + rejilla `setDebugGrid`), `src/Controllers/brandingController.php` (preview).

## Reglas duras (no negociables)

- Fuentes: solo core de FPDF (Arial/Helvetica/Times/Courier) + la Arial Narrow
  vendorizada (`vendor/fpdf/font/arial-narrow.php`); cargarla con guard
  (`is_file` + try/catch), como hace `CompactoTemplate::narrowFont()`.
- No mover/cubrir/escalar la zona del QR del timbre (y=205, x=20, 30 mm), las dos
  líneas de Código de Seguridad y Fecha de Firma que van debajo (hasta y≈243,
  x 20–110; la DGII exige que vayan bajo el QR) ni el cuadro de totales (anclado
  a y=-40): el motor los dibuja en posición fija. Un `drawFooter` no dibuja nada
  en x < 100 por encima de y=244.
- Texto sobre acento: usar `textOver()` — nunca un color de texto fijo.
- DB: el branding vive en **master** (`tenants`), no en la DB del tenant
  (los tenants tipo `integracion` no tienen DB propia).

---

## Guía del logo del tenant

Especificaciones para que el logo de un tenant se vea bien en facturas y cotizaciones PDF (compartir con el cliente en el onboarding).
### Especificación recomendada (sirve para todas las plantillas)

| Propiedad | Valor |
|---|---|
| Proporción | **~3:1 horizontal** (ancho : alto) |
| Formato | **PNG con fondo transparente** (JPG aceptado, pero sin transparencia) |
| Tamaño | **≥ 1000 px de ancho** (ideal 1300 × 400 px) |
| Peso máximo | 2 MB (lo valida el endpoint) |
| Composición | **Lockup horizontal**: isotipo a la izquierda + nombre al lado |

Subida: `POST /api/branding/logo` (multipart, campo `logo`, token del tenant)
o `public/upload_logo.php` (herramienta de operaciones, cualquier tenant).
Se guarda como `logos/<tenant_id>.<ext>` y se registra en `tenants.logo_path`.

### Caja del logo por plantilla

El motor ajusta cualquier logo DENTRO de su caja preservando la proporción
(`FacturaTemplate::drawLogo()`): un logo ancho llena el ancho; uno alto se
limita por altura. Nunca se desborda sobre el bloque del emisor ni la tabla.

| Plantilla | Caja máxima (mm) | Proporción ideal | Píxeles recomendados |
|---|---|---|---|
| `clasico` | 65 × 18 | ~3.5 : 1 | 1300 × 360 |
| `moderno` | 50 × 16 (sobre recuadro blanco en la banda) | ~3 : 1 | 1200 × 400 |
| `compacto` | 45 × 14 | ~3 : 1 | 1100 × 350 |
| `custom:tenant1` (Gratex) | 70 × 20 | ~3.9 : 1 | 1886 × 486 (el de hoy) |

Un solo archivo ~3:1 funciona bien en las tres.

### Texto al lado, NO debajo del logo

**Usar lockup horizontal (isotipo + nombre al lado).** Razones:

- La caja es ~3:1. Un logo cuadrado o apilado (texto debajo, ~1:1) se reduce
  por altura y queda diminuto (~18 mm de ancho en clasico).
- El lockup horizontal llena los 65 mm a altura completa — máxima presencia
  de marca.

Si el cliente solo tiene logo cuadrado/apilado: rearmar el lienzo como
isotipo a la izquierda + nombre a la derecha en ~3:1, exportar PNG
transparente y resubir.

### Detalles técnicos

- FPDF embebe el archivo tal cual: más resolución = impresión más nítida
  (1300 px de ancho ≈ 300 DPI a 65 mm). No subir menos de ~600 px de ancho.
- Validación del endpoint: extensión png/jpg/jpeg + MIME real
  (`getimagesize`) + máx 2 MB. Cero bytes y archivos no-imagen se rechazan
  con 422 (ver `src/Utils/LogoStorage.php`).
- Fondos blancos sólidos se notan en `clasico`/`compacto` (dibujan sobre la
  página) — preferir transparencia. En `moderno` el logo va sobre un recuadro
  blanco dentro de la banda de color, así que ahí el fondo blanco no se nota.
- Probar sin persistir nada: `POST /api/branding/preview` después de subir
  el logo (el preview usa el logo ya guardado del tenant).

