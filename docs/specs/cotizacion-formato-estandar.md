# Formato de cotización `estandar` — Spec

| | |
|---|---|
| **Estado** | Implementado · 2026-11-30 (falta desplegar y probar la pantalla, el correo y las rutas que leen la base) |
| **Repos** | `api-gratex` (formato, papel, migraciones, pruebas) · `fiscalo` (formulario y acciones) |
| **Tamaño** | Proyecto: un formato nuevo en los dos repos, una migración de tenant (042), un cambio en master (025), un papel nuevo, pruebas y documentación |

---

## 1. Problema

Todo tenant que no es Gratex ni Ferretería cotiza hoy con el formato `gratex`, el valor por omisión de
`tenants.cotizacion_formato`: el formulario, las reglas y el papel de Gratex. Para otro contribuyente eso
falla de cuatro maneras (se vio el 2026-11-30 en la vista previa de Q & F Variedades, tenant 17):

1. **El papel imprime a Gratex.** `CotizacionPdfGenerator::generatePdf` lleva fijos en el código «+ 60% al
   ordenar / + orden de compra / + 40% a la entrega», el recuadro «Condiciones de pago» y el de «Forma y
   constancias de pago» con la cuenta corriente de Gratex EIRL, `pagoenlinea@gratex.net` y su WhatsApp. El
   runbook de alta (`docs/integrations/alta-tenant-runbook.md`) lo lista como brecha conocida; el remedio
   que da es quitar el módulo `cotizaciones` de los roles del tenant.
2. **Rótulos sin dato.** La cabecera imprime «Tel.: - E-mail:» aunque el tenant no tenga teléfono ni correo.
3. **La pantalla y el papel no dicen lo mismo.** El formulario guarda y muestra `total` = Σ cantidad × precio
   (756,000.00 en el ejemplo), el listado enseña ese total y la API documenta esos precios como «con ITBIS
   incluido» (el Facturar de Gratex los trata así); pero el PDF suma el 18% encima: Sub Total 756,000.00 +
   ITBIS 136,080.00 = Total 892,080.00.
4. **Montos que se salen de su caja.** Las celdas de valor del bloque de totales miden 20 mm; en Arial 11 pt
   un monto desde 100,000.00 mide 19.42 mm contra 18 mm útiles y pisa su borde y la etiqueta. Pasa también
   en el papel de Gratex.

Quiénes están así hoy (producción, 2026-11-30): 4 tenants `app` — Demo Fiscalo (id 5, `smhynzte_003`),
NUEVAS IDEAS NOTICIAS RD (id 9, `_004`), Q & F Variedades (id 17, `_005`) y DISTRIBUIDORA ANN (id 20,
`_006`). Solo uno tiene una cotización guardada: la de Q & F del 2026-11-30 (`formato` NULL). Gratex tiene
560 y Ferretería 20 (`ferreteria`); los 14 tenants de integración no tienen base ni cotizaciones. En las
cuatro bases la 026 y todas las demás filas de `tools/verificar_migraciones_tenant.sql` (el de `origin/master`)
dicen `APLICADA`, la 040 del POS incluida; en la master, de la 011 a la 024. La 041 no tiene fila en el verificador.

## 2. Qué se quiere

**Objetivos**

1. Un tenant sin formato propio cotiza con un papel y unas reglas neutros: ni una palabra, cuenta o dato de
   Gratex en lo que imprime.
2. Precios **sin ITBIS** y el ITBIS **encima**, por línea (18% / 16% / 0% / exento), con un descuento
   opcional. Sub-total, ITBIS y Total son los mismos en la pantalla, en lo guardado y en el papel, al
   centavo. (Decisión del usuario, 2026-11-30: «ITBIS encima».)
3. **Notas y condiciones** por cotización: texto libre (hasta 2000 caracteres) impreso en el papel. Ahí cada
   empresa escribe sus condiciones de pago, su cuenta, la validez; sustituye al texto fijo de Gratex.
   (Decisión del usuario, 2026-11-30.)
4. Número consecutivo por empresa: `COT-000001`.
5. Conservar lo que esos tenants tienen hoy: «Enviar por correo» (ahora con el papel nuevo) y Facturar
   (e-CF o factura simple).
6. Ningún monto se sale de su celda (hasta 99,999,999.99), tampoco en el papel de Gratex.
7. Todo tenant `app` nuevo cotiza con `estandar` por omisión; Gratex y Ferretería siguen con lo suyo.

**No-objetivos:** cambiar reglas, formulario o papel de Gratex o Ferretería (salvo el ancho de las celdas de
totales del papel de Gratex) · cargos, retención, abono o conduces en `estandar` · condiciones por omisión
guardadas una vez por empresa y precargadas en cada cotización (posible después) · pasar las notas a la
factura al facturar · una pantalla para elegir el formato (sigue siendo SQL en master) · pasar a `estandar`
cotizaciones ya guardadas · un campo de validez propio (va en las notas) · usar la plantilla de facturas del
tenant (`pdf_template`) en las cotizaciones · sello o firma de la empresa en el papel · otra moneda que RD$.

**Anti-objetivos** (fallaría aunque «funcione»): un dato o texto de Gratex en el papel de otro tenant · que
cualquier sentencia que ejecuten Gratex o Ferretería nombre la columna `notas` (rompería sus bases sin la
042) · un centavo de diferencia entre pantalla, guardado y papel · un monto fuera de su celda, o un rótulo
sin dato («Tel.: - E-mail:») · que cambiar el formato de un tenant reinterprete las cotizaciones que ya guardó.

## 3. Alternativas

Qué se comparte con Ferretería:

| | Qué es | Por qué sí / no |
|---|---|---|
| **A (elegida)** | Archivos propios (`EstandarFormato`, `EstandarCotizacionPdf`, formulario propio) que **toman prestadas** las reglas de Ferretería: sus funciones públicas de línea, totales, reparto del descuento, número y RNC, como ya hacen los conduces | La cuenta de los centavos es la misma que alimenta la conversión a e-CF. No se edita código vivo (Ferretería: 20 cotizaciones y conduces). El código de las notas solo corre para este formato, así que las bases de Gratex y de Ferretería no necesitan la 042 para desplegar. Costo: el formulario es una copia recortada de uno de ~850 líneas y los dos pueden separarse con el tiempo |
| B | Extraer primero un motor compartido: mover las reglas «precio sin ITBIS» de `FerreteriaFormato` a una clase común y servir los dos formatos con un formulario parametrizado | Sin duplicación, y lo más limpio si vienen más formatos. Pero reescribe código de un cliente vivo para agregar el formato de otro, y la pantalla no se puede ejercitar desde la sesión de desarrollo: solo la cubrirían `typecheck` y los scripts que ya existen |
| C | Independiente: copiar las reglas en vez de tomarlas prestadas | Aislamiento total, pero la aritmética del redondeo quedaría tres veces (PHP, TS y la copia) y cada una puede desviar un centavo |
| D | El formulario de Gratex con un papel nuevo y precios con ITBIS incluido | Solo PDF, sin pantalla nueva. Descartada por el usuario al elegir «ITBIS encima» (el formulario de Gratex muestra un solo Total) |

El usuario eligió «ITBIS encima» (2026-11-30) y, entre A, B y C, la A.

## 4. Diseño

### 4.1 Cómo se elige

- Clave `estandar` en `CotizacionFormatos::FORMATOS`. `CotizacionFormatos::DEFAULT` **sigue siendo** `gratex`:
  es lo que significan `NULL` en una fila y un tenant sin la master 011.
- **Master 025** (`db/master_migrations/025_cotizacion_formato_estandar.sql`; la 024 ya es
  `024_dgii_token_cache.sql`):
  1. `ALTER TABLE tenants ALTER COLUMN cotizacion_formato SET DEFAULT 'estandar'` (los tenants nuevos).
  2. `UPDATE tenants SET cotizacion_formato = 'estandar' WHERE tipo = 'app' AND cotizacion_formato = 'gratex'
     AND id <> 1`, con un `SELECT` antes que muestre qué cambiará (hoy exactamente los ids 5, 9, 17 y 20) y
     otro después. Gratex (id 1), Ferretería y los tenants de integración no cambian.

  Reflejada en `db/master_schema.sql` (default y comentario `gratex | ferreteria | estandar`) y en
  `tools/verificar_migraciones_master.sql` (fila 025: `APLICADA` cuando el default de la columna es
  `estandar`). Es **el interruptor**: hasta que se corre, nada cambia para nadie. Son un `ALTER` y un `UPDATE`
  que ya se pueden repetir sin error, así que no entra en la lista de migraciones idempotentes con `PREPARE`
  de `db/migrations/README.md`; si el constructor la escribe con `PREPARE`, la suma a esa lista y al texto que
  comprueba `tools/test_express_entitlements.php` (CI: `.github/workflows/express-api.yml`), en el mismo cambio.
- **Quiénes pasan:** Demo Fiscalo (id 5), NUEVAS IDEAS NOTICIAS RD (id 9), Q & F Variedades (id 17) y
  DISTRIBUIDORA ANN (id 20). El usuario decidió el 2026-11-30 que NUEVAS IDEAS pasa también, aunque pierda en
  sus cotizaciones la línea «Cuenta Banreservas: Ahorro No. …» que imprime su plantilla a la medida
  (`custom:tenant9`, solo en la cabecera de cotización): su cuenta va en las notas de cada cotización. Esa
  plantilla no cambia para sus facturas, y hoy no tiene ninguna cotización guardada.
- Una cotización guardada conserva su formato (`cotizaciones.formato`); el del tenant solo decide las
  nuevas. La guardia `409` es la de siempre.

### 4.2 API (`/api/cotizaciones`)

Cuerpo de POST, PUT y vista previa:

```json
{
  "formato": "estandar",
  "id": 12,
  "client_id": 41,
  "date": "2026-11-30 11:12:32",
  "items": [
    { "product_id": null, "description": "Pantalla Led p3.91 (Huidu)", "quantity": 24, "amount": 28000,
      "unidad_medida": "43", "indicador_facturacion": 1, "indicador_bien_servicio": 1 }
  ],
  "ajustes": { "descuento": 0 },
  "notas": "50% al ordenar y 50% contra entrega.",
  "sent_email": false
}
```

- `formato: "estandar"` es obligatorio: si no coincide con el que resolvió el servidor, `409` y no se guarda
  nada, como en los demás formatos. `id` solo en el PUT y en la vista previa de una cotización guardada.
  `date` vacío o ausente = ahora (POST) o la fecha guardada (PUT).
- `items`: las reglas de línea de Ferretería (`FerreteriaFormato::normalizarLinea`): descripción de 1 a 1000
  caracteres, cantidad > 0 con hasta 2 decimales (según la unidad), precio **sin ITBIS** > 0 con hasta 4,
  `indicador_facturacion` 1–4 (default 1), `unidad_medida` (default `43`) e `indicador_bien_servicio` (con
  `product_id`, el del catálogo).
- `ajustes`: solo `descuento` (≥ 0, 2 decimales, no mayor que el Sub-total). Cualquier otro concepto: `422`.
  Un PUT reemplaza todo: sin `ajustes` ni `notas`, quedan sin descuento y sin notas.
- `notas`: texto o `null`. Se normaliza (CRLF → LF, sin caracteres de control salvo el salto de línea,
  extremos recortados; vacío = sin notas) y admite hasta 2000 caracteres. Más, o algo que no sea texto: `422`.
- Se ignora todo `total`, `subtotal`, `itbis`, `code` o `numero` que traiga el cuerpo.
- `POST` responde `200 {status:true, data:{id, code, numero, total, correo?}}`; `correo` solo viene con
  `sent_email: true` (§4.5). El `PUT` responde igual. `404` si la cotización ya no existe (como Ferretería),
  `422` con un texto en español por regla, `500` si falla la base o el PDF.
- La vista previa devuelve el PDF en base64 como los demás; con el `id` de una guardada imprime su código, y
  sin él `VISTA PREVIA`. `GET /api/cotizaciones/{id}/pdf` usa el formato de la fila. Las lecturas traen
  `notas`, `subtotal`, `itbis` y `ajustes` (`{descuento}` cuando lo hay).
- Mismo módulo de permisos (`cotizaciones`) y misma bitácora (`CREATE` / `UPDATE` / `DELETE` de `cotizacion`).

### 4.3 Reglas: ninguna aritmética nueva

- **Totales:** `FerreteriaFormato::totales($lineas, ['descuento' => $d])`. Se usan `lineas[i].base` e `itbis`,
  `subtotal`, `descuento`, `subtotal_neto`, `itbis`, `total` y `etiqueta_itbis`; lo demás (cargos,
  retención…) sale en 0 y se ignora. La pantalla: `totalesFerreteria` con cargos, abono y retención en 0.
- **Validación:** una `validarForma` propia, pura y sin base, con las reglas de unidad inyectadas como la de
  Ferretería: cliente → fecha → líneas → ajustes → notas; y una `aplicarCatalogo` que revisa cliente y
  productos contra la base y el tope del descuento (`FerreteriaFormato::aplicarCatalogoLineas` y
  `errorDescuento`). Mensajes en español, al estilo de los de Ferretería.
- **Número y guardado:** `cotizacionModel::crearConFormato(…, 'estandar', …)` y `actualizarConFormato`:
  transacción, candado y `numero` consecutivo por empresa; el código visible (`COT-000001`) es el de
  `FerreteriaFormato::codigo`. `client_name` guardado: `FerreteriaFormato::nombreCliente`.
- **Notas en la base:** `cotizaciones.notas` (§4.6). El modelo las escribe con una sentencia aparte, dentro de
  la misma transacción, y **solo** cuando el formato le pasa la clave `notas` (texto o `null`): el `INSERT` y
  el `UPDATE` que ejecutan Gratex y Ferretería no cambian ni una letra. Las lecturas ya traen la columna
  (`SELECT c.*`) y el papel tolera que no exista.
- **Datos del cliente para el papel:** `getCliente()` solo devuelve nombre, empresa, razón social, RNC y
  correo. El papel también quiere teléfono y dirección (`clients.phone_number`, `clients.direccion`): un
  método nuevo del modelo, sin cambiar lo que `getCliente()` devuelve, para que Ferretería y su prueba no
  noten nada.
- **Conduces:** `/api/conduces` ya responde `422` a todo tenant que no es `ferreteria`; el menú Conduces no
  sale. Sin cambios.

### 4.4 El papel (`EstandarCotizacionPdf`)

Renderizador **puro**, con el esqueleto de `FerreteriaCotizacionPdf`: recibe la cotización (código o `null`,
fecha, líneas, totales, notas), el emisor, el cliente, la ruta del logo y los colores de la banda de la tabla (`fondo` y `texto` en RGB, o `null` para el neutro;
los calcula el formato con `BrandingResolver`) y devuelve los bytes; no toca la base ni `BrandingResolver`. Dos pasadas para «Página X de Y» (solo con más de
una página), sin salto de página automático, medidas en constantes. Hoja FPDF propia (la de Ferretería es
`final`).

- Carta vertical, Helvetica, texto en ISO-8859-1.
- **Cabecera** (solo la primera página): logo (caja máxima de ~45 × 22 mm; sin logo o ilegible, el nombre en
  negrita grande), nombre (`nombre_comercial`, si no `razon_social`), `RNC` con guiones, dirección y teléfono ·
  correo · sitio web. **Solo lo que existe**: una línea sin dato no se imprime, con su rótulo. A la derecha:
  «COTIZACIÓN», el código (o «VISTA PREVIA») y la fecha `dd/mm/aaaa`.
- **«COTIZADO A»:** el nombre del cliente (razón social, si no empresa, si no nombre) con su RNC o cédula con
  guiones; debajo, solo si existen: atención, teléfono, correo y dirección.
- **Tabla:** Cant. | Descripción | Precio | ITBIS | Importe. Importe = base de la línea (sin ITBIS); Precio
  con `EcfDocumento::textoPrecio`; ITBIS = la tasa de la línea («18%», «16%», «0%», «Exento»). Banda de
  cabecera con el acento del tenant (un neutro oscuro sin acento) y su texto de contraste
  (`BrandingResolver::contrastText`, calculado por el formato). Una fila nunca se parte entre páginas; la banda se repite en cada página
  que sigue con filas.
- **Totales** (a la derecha): Sub-total; Descuento (solo si hay, en negativo, entre el Sub-total y el ITBIS);
  ITBIS (rótulo `etiqueta_itbis`); TOTAL RD$ destacado. Cada monto en una celda con ancho para
  99,999,999.99; si algo aún no cabe, se baja la fuente hasta un mínimo. Medir con `GetStringWidth`, nunca
  suponer.
- **Notas y condiciones:** rótulo y texto con sus saltos de línea. A la izquierda de los totales si caben en
  su alto; si no, a todo el ancho debajo, y pueden seguir en la página siguiente. El bloque de totales no se
  parte: pasa entero a otra página si no cabe.
- **Cierre:** «Aceptada por (firma y sello)» sobre una línea, al pie de la última página. Ni sello ni firma de
  la empresa, ni cuenta bancaria, ni texto fijo aparte de los rótulos.

```
+----------------------------------------------------------+
| [logo]  Q & F Variedades SRL              COTIZACIÓN     |
|         RNC 133-45439-4                   COT-000001     |
|         Calle 39 Este, Ensanche Luperón   30/11/2026     |
|         (teléfono y correo solo si existen)              |
|----------------------------------------------------------|
| COTIZADO A                                               |
| Q & F VARIEDADES SRL                RNC 133-45439-4      |
| (contacto, teléfono y correo solo si existen)            |
|                                                          |
| [Cant.  Descripción          Precio   ITBIS    Importe]  |
|  24    Pantalla Led p3.91  28,000.00   18%  672,000.00   |
|   1    Procesador A5       24,000.00   18%   24,000.00   |
|   1    Instalación         60,000.00   18%   60,000.00   |
|                                                          |
| Notas y condiciones               Subtotal   756,000.00  |
| (el texto de esa cotización)       ITBIS 18%  136,080.00 |
|                                    TOTAL RD$  892,080.00 |
|                                                          |
| ____________________                  Página 1 de 1      |
| Aceptada por (firma y sello)                             |
+----------------------------------------------------------+
```

### 4.5 Correo

`permiteCorreo()` es `true`. Con `sent_email === true` (estricto), después de guardar: se arma el PDF desde lo
guardado (el mismo de `GET …/pdf`), se escribe en `TenantMail::carpetaPdf(<tenant>, 'cotizaciones')` como
`Cotizacion_<code>.pdf` y se envía con la rutina de Gratex (`sendCotizacionPdfEmail`: remitente
`emisor_config.correo` del tenant, destinatario el correo del cliente, sin copias a Gratex). Esa rutina es
privada del modelo: se agrega un método público delgado y el flujo de Gratex no cambia.

Un fallo del correo nunca deshace el guardado: `data.correo = {enviado: false, aviso: "<el texto que ya da
Gratex: empresa sin correo, cliente sin correo válido o el mail() que falló>"}`; si salió,
`{enviado: true, aviso: null}`. La pantalla muestra el éxito, o el aviso como advertencia. Un PUT con
`sent_email: true` vuelve a enviar.

### 4.6 Datos

**Tenant 042** (`db/migrations/042_cotizacion_notas.sql`; la 040 y la 041 son del POS):
`cotizaciones.notas TEXT NULL DEFAULT NULL`, al final de la tabla. Idempotente con el patrón de la 026
(`information_schema` + `PREPARE`, `DO 0` si ya está), con la guardia de base que pide
`db/migrations/README.md` y con una fila final de verificación (`base`, la columna, su tipo y si admite
NULL, como la 039). No toca
datos. Se refleja en `db/tenant_schema.sql` (también su encabezado, que hoy dice 012..041),
`docs/database/schema.md`, `tools/verificar_migraciones_tenant.sql` (fila 042) y en las listas de ese README
(migraciones sueltas activas e idempotentes con `PREPARE`), y se comprueba con
`tools/check_tenant_schema_orden.php`.

**Quién la necesita:** la compuerta son las 4 bases que cambian de formato (`smhynzte_003`, `_004`, `_005` y
`_006`). Por paridad con el snapshot conviene correrla también en `smhynzte_new_gratexdb` y `smhynzte_002`,
pero no es compuerta: su código no nombra `notas`.

### 4.7 Pantalla (`fiscalo`)

Rama `feat/cotizacion-estandar` desde `origin/main`, en su worktree (`.claude/worktrees/`; ver §4.11).

- **Formulario nuevo** `src/features/cotizaciones/formatos/estandar/EstandarCotizacionForm.tsx`: el editor «en
  papel» de Ferretería sin «Cargos y abonos». Cliente (`BloqueCliente`), fecha, líneas del catálogo o libres
  con unidad, ITBIS y bien/servicio, fila Descuento (`CampoDescuento`, siempre ofrecida), totales Sub-total /
  ITBIS / Total, barra de acciones (`AccionesEdicion`), aviso de salida sin guardar, `409` → «Recargar»,
  editar, eliminar y las acciones de la cotización guardada. Agrega la caja «Notas y condiciones» (contador
  0/2000) y el interruptor «Enviar por correo al guardar» (con la leyenda «Se envía a <correo>» o «El cliente
  seleccionado no tiene correo registrado»).
- **`schema.ts` propio** (cliente, fecha, líneas, descuento, notas ≤ 2000) y `cuerpoEstandar()`, que arma el
  cuerpo de §4.2 con `formato: 'estandar'`. Los tipos y funciones de Ferretería se importan donde sirvan tal
  cual.
- **Registros:** `formatoId.ts` (`'estandar'` en `FormatoId` y `CONOCIDOS`), `formatos/index.ts`
  (`FORMATOS.estandar`), `api/types.ts` (`CotizacionEstandarInput`; `notas` en `CotizacionRow`),
  `api/cotizaciones.ts` (aceptar el cuerpo nuevo) y `AccionesCotizacion.tsx` (rama `estandar`: PDF y
  «Facturar ▾» e-CF o simple con `ferreteriaAFacturaPrefill` / `ferreteriaAFacturaSimplePrefill`, sin
  Conduce).
- **Sin cambios:** `CotizacionesView` (para un formato que no es `gratex` ya muestra Número | Cliente | Fecha |
  Total), `permisosCotizacion`, `navigation.ts` y todo `formatos/ferreteria/` (salvo exportar algo privado,
  sin cambiar su comportamiento).

### 4.8 El papel de Gratex

Solo el ancho: en `CotizacionPdfGenerator::generatePdf` (bloque de totales) las celdas de valor pasan de 20 mm a
un ancho en que quepa 99,999,999.99 a 11 pt; se ajustan las etiquetas lo necesario y el borde derecho del
bloque no se mueve ni invade los recuadros de condiciones. Ningún texto ni nada más de ese papel cambia.

### 4.9 Pruebas y documentación

- **API (CLI, sin base ni red):** `tools/test_cotizacion_estandar.php`, con el estilo del de Ferretería
  (`[OK  ]` / `[FALLA]`, sale con 1 si algo falla):
  - Reglas: `validarForma` y cada `422` (cliente, fecha, líneas, concepto de ajuste desconocido, descuento >
    Sub-total, notas: tope, caracteres de control, CRLF, vacío → `NULL`, algo que no es texto).
  - Totales: iguales a los de `FerreteriaFormato` en los casos del fixture de Ferretería sin cargos,
    retención ni abono, que son 11 (`pintura`, `b150000049`, `ceramicas`, `redondeo_8475`, `mixto`, `exento`,
    `largo_60`, `descuento_captura`, `descuento_mixto`, `descuento_centavos` y `descuento_total`). No hay
    fixture nuevo.
  - Modelo con conexión falsa: `notas` se escribe solo si la clave viene, y el SQL de Gratex y de Ferretería no
    la nombra.
  - Papel: con un emisor y un cliente ajenos no sale «Gratex», `790371603`, `pagoenlinea`, `849-401-1017` ni
    «60%»; sin teléfono o correo no salen sus rótulos; montos de 0.01, 99,999.99, 100,000.00 y 99,999,999.99
    caben (medidos con `GetStringWidth` contra su celda); 1, 25 y 80 líneas (varias páginas, «Página X de
    Y»); notas de 2000 caracteres (junto a los totales, a todo el ancho, en otra página); con y sin logo;
    acento claro y oscuro. FPDF comprime los streams: la prueba los descomprime o apaga la compresión.
  - `--pdf` escribe PDFs de muestra en `tools/out/` para mirarlos.
  - Gratex: el mismo chequeo de ancho sobre las celdas de totales.
  - Regresión: `php tools/test_cotizacion_ferreteria.php` y `php tools/test_conduces.php` siguen en `N/N OK`;
    `php -l` sobre cada PHP tocado; `php tools/check_tenant_schema_orden.php`; y `php
    tools/test_express_entitlements.php`, que lee el texto del README de migraciones (lo corre el CI). La suite
    nueva se registra en `BASELINE_SUITES` de `tools/express_baseline.php` y en
    `tools/express_golden/baseline_suites.json` (el CI corre `php tools/express_baseline.php --comparar`).
- **A mano** (no se corre aquí): `tests/test_cotizaciones_estandar.http` contra un servidor con la 042: crear,
  vista previa, PDF, editar, el `409` (cuerpo de Gratex o de Ferretería contra un tenant `estandar`), cada
  `422`, el correo y la regresión de Gratex y Ferretería.
- **Front:** `node scripts/test-schema-cotizacion-estandar.ts` (esquema, cuerpo con `formato: 'estandar'`,
  tope de notas, sin cargos), `scripts/test-nav-formato.ts` con el caso `estandar`, `npm run typecheck` y
  `npm run lint`. La pantalla no se ejercita aquí: la cubre la prueba de humo del despliegue.
- **Docs:** `docs/modules/cotizaciones-formatos.md` (tabla de formatos y sección «Estándar»),
  `docs/api/cotizaciones.md` (sección «Formato `estandar`»), `docs/integrations/alta-tenant-runbook.md` (todo
  tenant nuevo cotiza con `estandar`; se quitan la brecha y su fila de problemas), `docs/database/schema.md`,
  `docs/README.md` si lo indexa; en `fiscalo`, `docs/plantillas-factura.md`.

### 4.10 Despliegue

La migración de tenant va antes que el código, como siempre:

1. **Verificar**, con los verificadores de la rama (`tools/verificar_migraciones_tenant.sql` en las 4 bases y
   `tools/verificar_migraciones_master.sql` en la master): ninguna fila de una migración de esta cadena debe
   decir `FALTA`. La rama sale de `origin/master`, así que la subida del paso 3 lleva consigo lo que ese
   `origin/master` tenga y producción aún no. Revisado el 2026-11-30: las 6 bases de tenant y la master (011 a
   024) están al día, la 040 y la master 024 incluidas.
2. **Correr la 042** (completa, con la base seleccionada, y leer su fila final) en `smhynzte_003`, `_004`,
   `_005` y `_006`; por paridad también en `smhynzte_new_gratexdb` y `smhynzte_002`. La corre el usuario; en
   `smhynzte_003` se puede ensayar antes con `tools/produccion-lectura/sql.php` si da el visto bueno.
3. **Subir `api-gratex`** (cPanel) y **después `fiscalo`** (Vercel). Hasta el paso siguiente, las
   cotizaciones no cambian para nadie.
4. **Master 025** (el usuario, en la base master): default de la columna y los 4 tenants a `estandar`.
5. **Prueba de humo.** Como Q & F: crear una cotización con notas y descuento, vista previa, su PDF (ni rastro
   de Gratex; el total es el de la pantalla), editarla, enviarla por correo a un cliente de prueba,
   Facturar ▾ (e-CF y simple, sin emitir) y eliminarla. Como Gratex: abrir un PDF de siempre (totales sin
   desborde). Como Ferretería: una cotización y su PDF. Las pestañas abiertas de los 4 tenants verán una vez
   el `409` «Recargar».
6. **La cotización de Q & F** guardada el 2026-11-30 (`formato` NULL) sigue con el formulario y el papel de
   Gratex: eliminarla si era de prueba.

**Volver atrás:** `UPDATE tenants SET cotizacion_formato = 'gratex' WHERE id IN (5, 9, 17, 20);` devuelve las
cotizaciones nuevas al papel de Gratex (con su cuenta bancaria); las creadas como `estandar` conservan su
formato. Bajar el código de `api-gratex` a una versión sin `estandar` no está soportado una vez que exista una
fila `estandar` (el código viejo la imprimiría con el papel de Gratex y le quitaría los productos al editarla).

### 4.11 Ramas y base

- **`api-gratex`:** worktree `.claude/worktrees/cotizacion-estandar`, rama `feat/cotizacion-estandar`, desde
  `origin/master` tras un `git fetch` (2026-11-30: `cd96bee`). El `master` local del checkout principal está
  16 commits atrás y lleva cambios sin commitear del usuario (docs, `public/*.html`, una plantilla): no se
  construye ahí.
- **`fiscalo`:** igual, desde `origin/main` (2026-11-30: `a0c5739`; el `main` local está 4 commits atrás).
- **Números de migración:** antes de crear una se vuelve a listar `origin` (`db/migrations/README.md`). Hoy la
  cadena de tenant llega a la 041 y la de master a la 024, así que esta spec usa la **042** y la **025**. Si otra
  rama toma uno, se corre al siguiente libre; una migración ya aplicada nunca se renumera.
- **Esta spec** vive hoy, sin commitear, en el checkout principal; pasa a la rama cuando el usuario pida
  commitearla.

## 5. Riesgos

- La pantalla y el correo no se pueden ejercitar desde la sesión de desarrollo: su primer contacto real es la
  prueba de humo del paso 5.
- `estandar` depende de funciones públicas de `FerreteriaFormato`: un cambio de regla allí cambia `estandar`.
  Es lo buscado (la misma cuenta que el e-CF) y el CLI lo vigila con el fixture, pero quien toque `totales` o
  `normalizarLinea` corre las dos pruebas.
- La copia recortada del formulario de Ferretería puede separarse de la original con el tiempo.
- Las notas son texto libre del usuario en un papel de cara a su cliente: se imprimen tal cual, sin formato. El
  tope (2000) acota el tamaño.
- El papel de Gratex cambia, solo en el ancho de las celdas de totales.
- NUEVAS IDEAS (tenant 9) pierde en sus cotizaciones la línea de su cuenta Banreservas (decisión del usuario,
  §4.1): tendrá que escribirla en las notas de cada una. Las condiciones por omisión por empresa, que lo
  evitarían, son un no-objetivo de esta spec.

## 6. Decisiones mías (revisar)

- La clave se llama `estandar`.
- Notas: tope de 2000 caracteres; el PUT sin `notas` las borra; van junto a los totales si caben y a todo el
  ancho si no.
- «Aceptada por (firma y sello)» al pie, y nada de firma o sello de la empresa.
- El papel usa el logo y el acento del tenant, no su plantilla de facturas.
- El correo se conserva y su resultado se informa en `data.correo`.
- El Descuento se ofrece siempre en este formato (no depende de `cotizacion_descuento` de branding).
- La master 025 pasa a `estandar` a los tenants `app` que están en `gratex`, salvo el id 1; los de integración
  se quedan como están.
- La 042 se corre en todas las bases por paridad, aunque Gratex y Ferretería no la necesiten.
- Base y números: worktrees nuevos desde `origin/master` y `origin/main` (los checkouts principales están
  atrasados), migraciones 042 y 025 (las siguientes libres el 2026-11-30). Lo señaló el revisor de esta spec;
  los números y el estado de producción están comprobados contra git y las bases.
- Esta spec va en `docs/specs/` (convención del repo) y no se commitea hasta que lo pidas.

## 7. Para quien lo construya

Quedan a su criterio: las medidas exactas del papel (márgenes, tamaños de letra, caja del logo, el neutro
oscuro sin acento), el texto exacto de cada mensaje, los nombres internos, cómo llega el acento al
renderizador y cómo escribe el modelo `notas` sin que Gratex ni Ferretería la nombren. Los `src/*.php` que ya
existen están en CRLF en el árbol de trabajo: se editan con la herramienta de edición, no con heredocs.
Todo lo demás está arriba.
