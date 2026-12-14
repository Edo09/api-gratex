# Varios proveedores de IA para la lectura de facturas — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que la lectura de facturas por foto pueda usar Anthropic, OpenAI (y todo lo que copie su formato) y Gemini en una cadena ordenada puesta en el `.env`, pasando al siguiente proveedor si uno falla, sin cambiar nada de lo que hoy hace con Anthropic.

**Architecture:** Cada familia de proveedor tiene un adaptador detrás de la interfaz `IaProveedor`: recibe un **pedido neutro** (archivo, instrucciones, esquema, tope de tokens), lo traduce a su formato, lo manda con el bucle de llaves de hoy y devuelve un **resultado neutro** (texto JSON, cómo terminó, tokens). `LecturaFacturaCadena` recorre los proveedores en el orden de `IA_PROVEEDORES`, reparte el tiempo, salta los que no leen PDF y valida cada respuesta con las reglas de `LecturaFactura`, que dejan de conocer el formato de Anthropic. `LecturaFacturaServicio` usa la cadena en lugar de un `AnthropicClient`. Cuatro etapas, cada una se puede subir sola (ver «Puntos de control»).

**Tech Stack:** PHP 8.3 sin Composer (el PHP local es 8.5: nada de sintaxis ni funciones de 8.4+), cURL directo sin SDK, pruebas por CLI (`tools/test_*.php` con `wa_chk` y transporte falso); front React + Vite + TypeScript (un texto y su prueba).

**Spec:** `docs/specs/ia-varios-proveedores.md` (aprobado por la persona el 2026-12-13; amplía `docs/specs/lectura-factura-foto.md`, ya construido).

## Global Constraints

- **Repos y orden.** API `C:\Users\omare\Documents\gratex\api-gratex` (rama `master`); front `C:\Users\omare\Documents\facturacion\fiscalo-react` (rama `main`; carpeta adicional de la sesión). Rutas absolutas y `git -C <ruta>`; nunca `cd` en llamadas paralelas. El front con el aviso genérico (T9) se despliega (Vercel, con el push) **antes** de encender un proveedor que no sea Anthropic; el API se sube a mano.
- **PHP.** 8.3 en producción: nada de `array_find`, `array_any`, `array_all`, `mb_trim`, propiedades con hooks ni visibilidad asimétrica. Clases con `require_once __DIR__ . '/…'`; sin Composer ni SDK (cURL a pelo).
- **Fin de línea.** Cada archivo tal como está en el árbol: `.php` en LF (los nuevos de `src/` y `tools/` también); `.md`, `.env.example` y `tools/express_baseline.php` en CRLF. Se edita con un script de Python que lee los bytes, exige que cada ancla aparezca exactamente una vez y reescribe con el fin de línea original (`git ls-files --eol <archivo>` lo dice; `grep -c` con `\r` miente en Git Bash). Un `.md` nuevo se escribe en LF y se pasa a CRLF.
- **Nada se prueba contra servicios reales desde aquí:** ni API local, ni Docker, ni llamadas a ningún proveedor (no hay llaves ni facturación; yo no hago llamadas reales). Pruebas puras por CLI con transporte falso y, donde haga falta, SQLite en memoria (`php -d extension=pdo_sqlite …`). Contra el servidor solo Demo Fiscalo (tenant 5, `smhynzte_003`), por el front de producción, y es de la persona.
- **El repositorio es público:** ninguna llave real ni realista en archivos, pruebas, docs ni mensajes de commit. Pruebas: `clave-falsa-uno-AAAA1111` y parecidas; `.env.example`: variables vacías y comentarios sin ejemplos con forma de llave (la suite de cableado ya busca `sk-ant-…`; T6 le suma las formas de OpenAI y Gemini).
- **Privacidad (heredada).** El archivo y lo que leyó el modelo viven solo en la memoria de la petición: nunca a disco, base, bitácora, `error_log` ni mensajes de error. Del `error_log` salen proveedor, modelo, terminación de la llave (4 caracteres, o «llave corta»), HTTP, tipo y código; nunca una llave entera, el cuerpo del pedido ni el de la respuesta. Una llave jamás va en una URL (Gemini la manda en la cabecera `x-goog-api-key`).
- **Anthropic no cambia de comportamiento.** El cuerpo de `POST /v1/messages` (orden de claves incluido), `anthropic-version: 2026-10-21`, la cabecera beta de los `fallbacks`, el bucle de llaves y sus mensajes siguen igual; `AnthropicClient.php` **no se toca** (sus 84 pruebas valen).
- **Ningún parámetro de muestreo** (`temperature`, `top_p`, `top_k`) a ningún proveedor. El adaptador compatible con OpenAI manda siempre `stream: false`.
- **La documentación oficial manda en el detalle del formato.** El spec trae una ficha de cada proveedor leída el 2026-12-12 con un resumidor automático; el constructor de cada adaptador vuelve a leer la página oficial de su proveedor **antes de escribir las pruebas**, fija en ellas lo que ve y, si algo de la ficha no coincide, manda la página: lo anota como `Ruling:` y T14 corrige la ficha. Un parámetro que la página no documente para ese endpoint **no se manda** (por ejemplo `store` o el razonamiento mínimo).
- **Variables** (todas en el `.env` del servidor; cada comentario en su propia línea, `loadEnv` no corta comentarios al final): `IA_PROVEEDORES` (lista en orden; ausente o vacía = solo `anthropic`), `ANTHROPIC_API_KEYS` / `ANTHROPIC_API_KEY`, `IA_LECTURA_MODELO` / `IA_LECTURA_ESFUERZO` / `IA_LECTURA_FALLBACKS` (solo de Anthropic, mismos nombres y defectos), `IA_<NOMBRE>_LLAVES`, `IA_<NOMBRE>_MODELO` (sin defecto), `IA_<NOMBRE>_URL` (obligatoria en todo compatible con OpenAI salvo `openai`), `IA_<NOMBRE>_PDF`, `IA_LECTURAS_MES_MAX`, `IA_LECTURA_EMPRESAS` (sin cambios). `<NOMBRE>` = el nombre de la lista en mayúsculas.
- **Textos fijos:** `LecturaFactura::MSG_SOLO_FOTOS` = «Por ahora solo se leen fotos (JPG, PNG o WebP). Sube una foto de la factura.»; el aviso del front pasa a «Para leerla, la imagen se envía a un servicio de inteligencia artificial de un tercero. FiscalPoint no la guarda.»; los demás textos del servicio no cambian palabra por palabra.
- **Bitácora `LECTURA_FOTO`.** `AuditLogger` redacta todo campo cuyo nombre contenga `password`, `passwd`, `pwd`, `contrasena`, `secret`, `token`, `authorization`, `cert_pass`, `db_pass`, `private_key`, `api_key`, `apikey` y sus variantes: ninguna clave nueva de `new_values` los lleva (`proveedor`, `modelo`, `intento`, `llave`, `uso`, `fallidos`, `tipo`, `codigo`, `http` están bien); la suite del servicio lo comprueba contra la lista real.
- **Git.** El árbol trae cambios de la persona sin confirmar (`docs/business-rules/representacion-impresa.md`, `docs/modules/branding-plantillas.md`, `src/Utils/FacturaPdfGenerator.php`, `src/Utils/Pdf/EcfDocumento.php`, `tools/ri_desde_xml.php`, `.vscode/`) y mis documentos sin confirmar (el spec, este plan y `docs/integrations/ia-anthropic.md`): **rutas explícitas siempre**, nunca `git add -A`, `git add .` ni `commit -a`. **Sin commit ni push si la persona no lo pide**; si lo pide, directo a `master`/`main` (sin ramas ni PR), API primero, con el trailer `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Contratos compartidos

Todas las tareas usan estas formas; cada `Interfaces` las cita.

```php
// Pedido neutro  — LecturaFactura::pedidoNeutro() (T1) → IaProveedor::leer() (T2)
['mime' => 'image/jpeg'|'image/png'|'image/webp'|'application/pdf', 'contenido' => string /* bytes, sin base64 */,
 'instrucciones' => string, 'esquema' => array /* LecturaFactura::esquema() */, 'maxTokens' => int /* 8000 */]

// Resultado neutro de IaProveedor::leer(): el proveedor dio un 2xx (aunque no se pueda usar)
['ok' => true, 'status' => int, 'texto' => ?string /* el JSON que escribió el modelo */, 'termino' => 'normal'|'cortado'|'rechazado',
 'entrada' => int, 'salida' => int /* tokens */, 'llave' => int /* posición, desde 1, de la que respondió */, 'intentos' => array]
// …o ninguna llave dio un 2xx útil
['ok' => false, 'codigo' => 'SIN_LLAVES'|'PEDIDO_INVALIDO'|'FALLARON_TODAS'|'SIN_TIEMPO', 'status' => int /* el del último intento; 0 = sin respuesta */,
 'error' => string /* para soporte, sin llaves */, 'intentos' => array]
// 'intentos' = los intentos de llave que fallaron antes, igual que AnthropicClient:
//   ['llave' => n, 'termina_en' => string, 'status' => int, 'tipo' => ?string, 'mensaje' => ?string, 'request_id' => ?string]

// Especificación de un proveedor — IaProveedores::configuracion() (T3)
['nombre' => 'openai', 'adaptador' => 'anthropic'|'gemini'|'compatible', 'llaves' => string[], 'modelo' => string, 'url' => ?string, 'pdf' => bool]

// Intento fallido de un proveedor — lo que anota la cadena y la bitácora (nunca mensajes ni textos del modelo)
['proveedor' => string, 'modelo' => string, 'http' => int, 'tipo' => ?string, 'codigo' => string]

// Resultado de LecturaFacturaCadena::leer() (T4)
// Se pudo leer (ok:true incluye «no es un comprobante»: eso es la lectura, no un fallo del proveedor):
['ok' => true, 'lectura' => array /* LecturaFactura::interpretarTexto: ok:true | ok:false NO_COMPROBANTE */, 'proveedor' => string, 'modelo' => string,
 'llave' => int, 'intento' => int /* posición del proveedor en la cadena, desde 1 */, 'entrada' => int, 'salida' => int, 'fallidos' => array /* de intentos fallidos */]
// Ningún proveedor la pudo leer ('contesto' = algún proveedor dio un 2xx inutilizable → el costo ya se pagó):
['ok' => false, 'contesto' => bool, 'codigo' => string, 'status' => int, 'proveedor' => ?string, 'modelo' => ?string,
 'entrada' => int, 'salida' => int, 'fallidos' => array]
```

## Review Focus

Entradas y fallos que el spec implica y que ninguna prueba obvia de una tarea cubriría sola; cada línea tiene su prueba en la tarea que se indica.

1. **Un 2xx que no sirve:** `choices` vacío, `content: null` con `finish_reason: length`, `candidates: []` con `promptFeedback.blockReason`, un rechazo, un JSON ilegible. Pasa al **siguiente proveedor**, nunca a la segunda llave del mismo, deja el cupo **gastado** y termina en 502; sin ningún 2xx es 503 y el cupo vuelve. (T4, T5, T11, T13)
2. **Una llave que se cuela:** en un mensaje de error, el `error_log`, la bitácora, la respuesta, o una URL (Gemini). Con los tres adaptadores, incluido un proveedor que repite la llave en su mensaje de error. (T10, T11, T13, T5)
3. **Un `.env` torcido:** nombres raros en `IA_PROVEEDORES` (`../x`, `OpenAI,openai`, `lectura`, `open-ai`, vacíos), una URL `http://`, con usuario y clave, `file://` o con espacios, un modelo con caracteres que cambiarían la URL de Gemini, una URL de `openai` mal escrita (no cae en silencio a la integrada). Se omite el proveedor con una línea en el log y nunca sale un pedido hacia una dirección rara. (T3)
4. **El reloj:** un primer proveedor lento, un presupuesto de 5 s (lo que queda con un `max_execution_time` de 15 s) y muchos proveedores. Nunca se pasa del presupuesto total; ningún proveedor distinto del primero empieza con menos de 3 s; el último recibe todo lo que queda; uno solo recibe todo, como hoy. (T4)
5. **PDF con cadena mixta:** si alguno lo lee, se salta sin gastar nada a los que no; si ninguno lo lee, 422 con `MSG_SOLO_FOTOS` **antes** de reservar cupo, y una imagen va a todos. (T4, T5)

## Llamadas mías en este plan (para que las revises)

1. **Refactor en dos tiempos:** primero se agrega lo neutro (T1, T2) y al final de la etapa 1 se borra de `LecturaFactura` lo que hablaba el formato de Anthropic (T8), con sus pruebas movidas al adaptador. Así cada tarea termina en verde.
2. **Un cliente de llaves genérico nuevo** (`IaClienteLlaves`, T10) para OpenAI y Gemini; `AnthropicClient` queda intacto. Quedan dos bucles de llaves parecidos; se unifican solo si la persona lo pide.
3. **En el cliente nuevo solo el HTTP 200 con un JSON objeto cuenta como respuesta.** Un 202 (la respuesta asíncrona de NVIDIA) u otro 2xx es un intento fallido de esa llave (decisión 21 del spec: «trata un 202 sin resultado como intento fallido»).
4. **Tokens de la tabla:** los de la respuesta que terminó la cadena; si ninguna se pudo leer, los del último 2xx. Un 2xx descartado antes no suma (límite ya reconocido en el spec: el tope cuenta lecturas, no dinero).
5. **URLs:** `https://` obligatorio; `http://` solo hacia `localhost`, `127.0.0.1` o `[::1]` (un NIM propio en la misma máquina); sin usuario ni clave dentro; una `IA_<NOMBRE>_URL` inválida omite el proveedor (no cae a la integrada).
6. **Nombre reservado y largo:** `lectura` (su `IA_LECTURA_MODELO` chocaría con la variable de Anthropic) y nombres de hasta 30 caracteres (el límite es mío).
7. **La herramienta de prueba arma el proveedor desde sus propias variables aunque no esté en `IA_PROVEEDORES`:** se mide **antes** de ponerlo en la cadena.
8. **La guía se renombra a `docs/integrations/ia-proveedores.md`** con todos sus enlaces (la prueba de cableado los vigila).
9. **El adaptador compatible manda siempre `response_format` con `json_schema` estricto.** Un compatible que no lo acepte falla de forma visible (400 en el log); un interruptor por proveedor se agrega cuando haya uno concreto que lo pida (YAGNI, decisión 21).
10. **Etapas 2 y 3 se pueden intercambiar** si la persona empieza por Gemini: T13 solo necesita T10 (`IaClienteLlaves`) y T3.

## Mapa de archivos

| Archivo | Acción | Responsabilidad |
|---|---|---|
| `src/Utils/Ia/LecturaFactura.php`, `tools/test_lectura_factura.php` | modificar (T1, T8) | T1: pedido neutro, interpretación neutra, `MSG_SOLO_FOTOS`, `TEXTO_PEDIDO`, `valorEnv` público. T8: sale todo lo que hablaba el formato de Anthropic |
| `src/Utils/Ia/IaProveedor.php` | crear (T2) | la interfaz |
| `src/Utils/Ia/IaProveedorAnthropic.php`, `tools/test_ia_proveedor_anthropic.php` | crear (T2) | el adaptador de Anthropic sobre `AnthropicClient` |
| `src/Utils/Ia/IaProveedores.php`, `tools/test_ia_proveedores.php` | crear (T3; T11 y T13 lo amplían) | leer `IA_PROVEEDORES` y las variables de cada proveedor; fábrica de adaptadores |
| `src/Utils/Ia/LecturaFacturaCadena.php`, `tools/test_lectura_factura_cadena.php` | crear (T4) | la cadena: orden, tiempo, PDF, avance y resultado |
| `src/Utils/Ia/LecturaFacturaServicio.php`, `tools/test_lectura_factura_servicio.php` | modificar (T5) | el flujo usa la cadena; bitácora con `proveedor`, `intento`, `fallidos`, `uso` |
| `src/Controllers/gastosController.php`, `src/Controllers/brandingController.php`, `.env.example`, `tools/test_lectura_factura_cableado.php` | modificar (T6; T11 y T13 los amplían; T14 los cierra) | cableado, bandera y variables |
| `tools/probar_lectura_factura.php`, `tools/test_probar_lectura_factura.php` | modificar (T7, T12) | la herramienta de prueba sobre adaptadores; `--proveedor`, tarifas |
| **Front** `src/features/expenses/LecturaFacturaPanel.tsx`, `scripts/test-lectura-factura-pantalla.ts`, `docs/gastos-module.md` | modificar (T9) | el aviso de privacidad genérico |
| `src/Utils/Ia/IaClienteLlaves.php`, `tools/test_ia_cliente_llaves.php` | crear (T10) | bucle de llaves genérico y transporte cURL para OpenAI y Gemini |
| `src/Utils/Ia/IaProveedorCompatible.php`, `tools/test_ia_proveedor_compatible.php` | crear (T11) | Chat Completions (OpenAI y los que copian su formato) |
| `src/Utils/Ia/IaProveedorGemini.php`, `tools/test_ia_proveedor_gemini.php` | crear (T13) | `generateContent` de Google |
| `docs/integrations/ia-anthropic.md` → `docs/integrations/ia-proveedores.md`, `docs/modules/gastos.md`, `docs/modules/auditoria.md`, `docs/README.md`, `docs/database/schema.md`, `docs/specs/ia-varios-proveedores.md` | renombrar / modificar (T14) | guía de operación, enlaces y estado del spec |
| `tools/express_baseline.php`, `tools/express_golden/baseline_suites.json` | modificar (T14) | las suites nuevas entran al CI |

## Antes de empezar (una vez)

- [ ] **API:** `git -C <api> fetch origin`; `git -C <api> rev-list --left-right --count HEAD...origin/master` → `0 0` (o solo adelante); `git -C <api> status --short` debe mostrar solo lo descrito en «Git» (los cinco archivos de la persona, `.vscode/`, `docs/integrations/ia-anthropic.md` modificado, el spec y este plan sin seguir).
- [ ] **API:** anotar los totales de hoy: `php tools/test_anthropic_client.php` → 84; `php tools/test_lectura_factura.php` → 230; `php tools/test_probar_lectura_factura.php` → 51; `php tools/test_lectura_factura_cableado.php` → 85; `php -d extension=pdo_sqlite tools/test_ia_lectura_uso.php` → 52; `php -d extension=pdo_sqlite tools/test_lectura_factura_servicio.php` → 119. Y `PHP_INI_SCAN_DIR=<scratch>/phpini php tools/express_baseline.php --comparar` con `extension=gd` en `<scratch>/phpini/gd.ini` (el PHP local no carga `gd`: sin eso `test_cotizacion_ferreteria` da 594 en vez de 595), anotando qué suites ya difieren **antes** de tocar nada.
- [ ] **Front:** `git -C <front> status` limpio, `git -C <front> log -1` en `7280168` o posterior; `npm run typecheck`, `npm run lint`, `node scripts/test-lectura-factura.ts` y `node scripts/test-lectura-factura-pantalla.ts`, anotando la salida.
- [ ] Un directorio de trabajo temporal (el «scratchpad» de la sesión) para el `gd.ini`, las salidas largas y los scripts de edición.

---

## Etapa 1 — La base (todo lo de hoy sigue igual, con Anthropic como único adaptador)

### Task T1: `LecturaFactura` — pedido neutro, interpretación neutra y `MSG_SOLO_FOTOS`

**Files:**
- Modify: `src/Utils/Ia/LecturaFactura.php`
- Test: `tools/test_lectura_factura.php` (una sección nueva al final, antes de `wa_fin()`; usa sus ayudantes `lf_modelo()`, `RNC_EMPRESA`, `HOY`)

**Interfaces:**
- Produces (todo lo demás de la clase queda igual en esta tarea):

```php
public const MSG_SOLO_FOTOS = 'Por ahora solo se leen fotos (JPG, PNG o WebP). Sube una foto de la factura.';
/** El texto del mensaje de usuario que acompaña al archivo, igual para todos los proveedores. */
public const TEXTO_PEDIDO = 'Lee este comprobante y devuelve los datos.';
/** @return array{mime:string,contenido:string,instrucciones:string,esquema:array,maxTokens:int}  (Contratos compartidos) @throws InvalidArgumentException si $mime no es de los que se leen */
public static function pedidoNeutro(string $mime, string $contenido, string $rncEmpresa): array;
/**
 * Lo que dijo el modelo, ya validado. $termino: 'normal' | 'cortado' | 'rechazado'. Mismos resultados y códigos que interpretar():
 * ok, o fallo REHUSO (rechazado), TRUNCADA (cortado), SIN_CONTENIDO, JSON_ILEGIBLE, NO_COMPROBANTE.
 * @return array{ok:true,data:array,validos:int}|array{ok:false,http:int,codigo:string,mensaje:string}
 */
public static function interpretarTexto(?string $texto, string $termino, string $rncEmpresa, string $hoy): array;
/** true si la lectura se pudo leer de verdad: ok o NO_COMPROBANTE. false = fallo del lector: REHUSO, TRUNCADA, SIN_CONTENIDO, JSON_ILEGIBLE. */
public static function esLegible(array $lectura): bool;
/** Hoy privado: un valor del .env sin comillas, ni comentario al final, ni espacios. IaProveedores (T3) lo usa. */
public static function valorEnv($v): string;
```

- [ ] **Step 1: Ampliar la suite** (sección «Neutro»): `pedidoNeutro('image/jpeg', $jpeg, RNC_EMPRESA)` tiene exactamente las claves `mime`, `contenido`, `instrucciones`, `esquema`, `maxTokens`; `contenido` son los bytes tal cual (no base64); `instrucciones === LecturaFactura::instrucciones(RNC_EMPRESA)`; `esquema === LecturaFactura::esquema()`; `maxTokens === 8000`; un PDF vale; `image/gif` lanza `InvalidArgumentException`. `interpretarTexto(json_encode(lf_modelo()), 'normal', RNC_EMPRESA, HOY) === lf_interpretar()` (la misma matriz) y lo mismo con un RNC inválido, una moneda `USD` y `es_comprobante_fiscal:false` (422 `NO_COMPROBANTE`); `'rechazado'` → 502 `REHUSO` y `'cortado'` → 502 `TRUNCADA` aunque el texto sea un JSON sano; `null` y `'  '` con `'normal'` → `SIN_CONTENIDO`; `'Claro, aquí tienes'` → `JSON_ILEGIBLE`; `'[]'` y un objeto sin `es_comprobante_fiscal` o con `'true'` (texto) → `JSON_ILEGIBLE`; todos los fallos 502 con `mensaje === MSG_NO_LEI`. `esLegible` da `true` para un `ok` y para `NO_COMPROBANTE`, y `false` para los otros cuatro códigos. `MSG_SOLO_FOTOS` y `TEXTO_PEDIDO` palabra por palabra. `valorEnv(' "abc" # nota ')` → `abc`, `valorEnv(null)` → `''`.
- [ ] **Step 2:** `php tools/test_lectura_factura.php` → fallan solo las pruebas nuevas (método inexistente).
- [ ] **Step 3: Implementar.** `interpretarTexto` es el cuerpo de `interpretar()` desde que ya hay `$texto`; `interpretar()` conserva su forma (lee `stop_reason` y el primer bloque `text`) y llama a `interpretarTexto`, así que **sus pruebas actuales no se tocan** hasta T8. `pedidoNeutro` valida el tipo con la misma lista que `construirPedido`. `valorEnv` pasa de `private` a `public` sin cambiar su cuerpo.
- [ ] **Step 4:** la suite completa → todas OK (las 230 de antes más las nuevas). `php -l src/Utils/Ia/LecturaFactura.php tools/test_lectura_factura.php`.

### Task T2: `IaProveedor` y `IaProveedorAnthropic`

**Files:**
- Create: `src/Utils/Ia/IaProveedor.php`, `src/Utils/Ia/IaProveedorAnthropic.php`
- Test: `tools/test_ia_proveedor_anthropic.php`

**Interfaces:**
- Consumes: `AnthropicClient` (`crearMensaje($cuerpo, $presupuestoSeg, $cabecerasExtra)`, `tieneClaves()`), `LecturaFactura` (T1: `TEXTO_PEDIDO`, `MODELO_DEFECTO`, `ESFUERZOS`, `ESFUERZO_DEFECTO`).
- Produces:

```php
interface IaProveedor
{
    public function nombre(): string;       // 'anthropic', 'openai', 'gemini', 'groq'… (el de IA_PROVEEDORES, en minúsculas)
    public function modelo(): string;
    public function tieneLlaves(): bool;
    public function leePdf(): bool;
    /**
     * @param array $pedido  Pedido neutro (Contratos compartidos)
     * @param int $presupuestoSeg  segundos para TODAS las llaves de este proveedor juntas
     * @return array  Resultado neutro (Contratos compartidos); nunca lanza por un fallo del proveedor
     */
    public function leer(array $pedido, int $presupuestoSeg): array;
}

final class IaProveedorAnthropic implements IaProveedor
{
    public const NOMBRE = 'anthropic';
    public const BETA_FALLBACKS = 'server-side-fallback-2026-07-01';
    /** @param array $config  LecturaFactura::configuracion(): se usan modelo, esfuerzo y fallbacks */
    public function __construct(AnthropicClient $cliente, array $config);
    /** El cuerpo de POST /v1/messages: model, max_tokens, [fallbacks:'default'], system, messages, output_config (en ese orden de claves). */
    public static function cuerpo(array $pedido, array $config): array;
    /** ['anthropic-beta: server-side-fallback-2026-07-01'] o [] (mismo criterio que el campo fallbacks). @return string[] */
    public static function cabecerasExtra(array $config): array;
    /** @return array{texto:?string,termino:string,entrada:int,salida:int}  de stop_reason, content[] y usage de la respuesta de Anthropic */
    public static function resultadoDe(array $respuestaApi): array;
}
```

`cuerpo()` es lo que hoy arma `LecturaFactura::construirPedido`, a partir del pedido neutro: `model` = `$config['modelo']` (o `MODELO_DEFECTO` si falta o va vacío); `max_tokens` = `$pedido['maxTokens']`; `fallbacks: 'default'` solo con `($config['fallbacks'] ?? true) === true` (ausente = encendido, como hoy) y un modelo sin «haiku»; `system` = `$pedido['instrucciones']`; `messages` = un mensaje `user` con el bloque `image` (o `document` si es PDF) en base64 y después `['type' => 'text', 'text' => LecturaFactura::TEXTO_PEDIDO]`; `output_config` = `effort` (el de la configuración si está en `ESFUERZOS`, si no `ESFUERZO_DEFECTO`) y `format` = `json_schema` con `$pedido['esquema']`. `resultadoDe`: `termino` `'rechazado'` con `stop_reason: refusal`, `'cortado'` con `max_tokens`, si no `'normal'`; `texto` = el primer bloque `text` de `content[]` (saltando los de pensamiento), `null` si no hay; tokens = `usage.input_tokens` / `output_tokens` (`0` si faltan, no son números o son negativos).

- [ ] **Step 1: Escribir la suite** (esqueleto de `tools/test_anthropic_client.php`: `write_ahead_test_lib.php`, `wa_chk`, `wa_fin`; `AnthropicClient` de verdad con transporte falso, llaves `clave-falsa-uno-AAAA1111` y `clave-falsa-dos-BBBB2222`):
  - `nombre()` = `anthropic`; `modelo()` = el de la configuración o `claude-opus-5-5`; `leePdf()` = `true`; `tieneLlaves()` sigue al cliente.
  - **`cuerpo()`** (las aserciones del apartado «Pedido» de `tools/test_lectura_factura.php`, líneas ~255-291, pasadas a este archivo): modelo y `max_tokens` 8000; `output_config.effort` y `format.type = json_schema`; ninguna de las claves `temperature`, `top_p`, `top_k`, `thinking`; `fallbacks: 'default'` presente salvo con `fallbacks:false` o un modelo `claude-haiku-*` (y `cabecerasExtra` coherente en los tres casos); un JPEG va como bloque `image` con su `media_type` y un PDF como `document`, ambos en base64 **solo** en `messages[0].content[0]` (el base64 no aparece en `system` ni en el bloque de texto), y el segundo bloque es el texto `TEXTO_PEDIDO`; `system` contiene el RNC de la empresa; el orden de claves es `model, max_tokens, [fallbacks,] system, messages, output_config`. **Una aserción temporal marcada `TEMPORAL`:** `json_encode(cuerpo(...)) === json_encode(LecturaFactura::construirPedido(...))` para un JPEG, un PDF, un modelo Haiku y `fallbacks:false` (T8 la reemplaza por el orden de claves literal).
  - **`resultadoDe`** (las pruebas de `tokensDe` y de extracción de `interpretar` que hoy viven en `test_lectura_factura.php`): respuesta normal → texto y tokens; con un bloque `thinking` antes del `text` → el texto; solo `thinking` o `content` vacío → `texto` `null`; `refusal` → `rechazado`; `max_tokens` → `cortado`; sin `usage`, con tokens `-5`, `'abc'` o `null` → `0`.
  - **`leer()`:** una llave que responde → `ok` con `llave` 1, `intentos` `[]`, `status` 200 y el cuerpo exacto de `cuerpo()` en el transporte; la primera llave da 401 y la segunda responde → `llave` 2 y un solo intento fallido con su `termina_en`; todas fallan → `['ok' => false, 'codigo' => 'FALLARON_TODAS', …]`; sin llaves → `SIN_LLAVES`; la cabecera beta llega al transporte en cada intento (y no con Haiku); el `presupuestoSeg` recortado llega al transporte (el timeout nunca lo pasa); ni `error` ni `intentos` ni el log llevan una llave entera.
- [ ] **Step 2:** `php tools/test_ia_proveedor_anthropic.php` → falla (archivo inexistente).
- [ ] **Step 3: Implementar** `IaProveedor.php` (la interfaz, con el contrato de arriba en su comentario) e `IaProveedorAnthropic.php`. `leer()` arma el cuerpo, llama a `crearMensaje($cuerpo, $presupuestoSeg, self::cabecerasExtra($config))` y traduce el resultado al neutro (los campos `codigo`, `status`, `error`, `intentos` del fallo pasan tal cual).
- [ ] **Step 4:** la suite → todas OK; `php tools/test_anthropic_client.php` sigue en 84. `php -l` de los tres archivos.

### Task T3: `IaProveedores` — leer la configuración de la cadena (solo `anthropic` se construye)

**Files:**
- Create: `src/Utils/Ia/IaProveedores.php`
- Test: `tools/test_ia_proveedores.php`

**Interfaces:**
- Consumes: `AnthropicClient::parsearClaves(string ...$listas): array`; `LecturaFactura::valorEnv`, `::configuracion()`, `::MODELO_DEFECTO`; `IaProveedorAnthropic` (T2).
- Produces:

```php
final class IaProveedores
{
    public const ANTHROPIC = 'anthropic';
    public const GEMINI = 'gemini';
    public const URL_OPENAI = 'https://api.openai.com/v1/chat/completions';
    public const RESERVADOS = ['lectura'];
    /** Si el modelo lee PDF cuando IA_<NOMBRE>_PDF no dice nada; un nombre que no esté aquí = false. openai: ver T11. */
    public const PDF_POR_DEFECTO = ['anthropic' => true, 'gemini' => true, 'openai' => false];

    /**
     * @param array<string,mixed> $env  IA_PROVEEDORES, ANTHROPIC_API_KEY, ANTHROPIC_API_KEYS y, por cada nombre, IA_<NOMBRE>_LLAVES|MODELO|URL|PDF
     * @param array $configLectura  LecturaFactura::configuracion() (de ahí sale el modelo de anthropic)
     * @param ?array $nombres  si se da, se usa esta lista en lugar de IA_PROVEEDORES (la herramienta de prueba mide un proveedor que aún no está en la cadena)
     * @return array{proveedores: list<array>, omitidos: list<array{nombre:string,motivo:string}>}  (especificaciones: Contratos compartidos)
     */
    public static function configuracion(array $env, array $configLectura, ?array $nombres = null): array;
    /** Lee de getenv() y, si no está, de $_ENV (un «0» cuenta como valor) las variables que configuracion() necesita: primero IA_PROVEEDORES y, de ahí, las de cada proveedor. @return array<string,string> */
    public static function entornoActual(?array $nombres = null): array;
    /** El adaptador de una especificación, o null si esta versión no lo tiene (hoy solo anthropic; T11 y T13 suman los otros). $transporte: callable(string $clave, string $json, int $timeoutSeg, array $extra = []): array (solo pruebas). */
    public static function construir(array $spec, array $configLectura, ?callable $transporte = null, ?callable $reloj = null): ?IaProveedor;
}
```

Reglas (el spec, «La cadena: reglas», 1): sin `IA_PROVEEDORES` (ausente, vacía o solo comentario/espacios, ya con `valorEnv`) = `['anthropic']`; con texto pero sin ningún nombre válido = ninguno (lo ilegible cierra la puerta). Los nombres se separan por `[\s,;]+`, se pasan a minúsculas, valen con `^[a-z0-9_]{1,30}$` y no repetidos (cuenta el primero). `anthropic`: llaves = `parsearClaves(ANTHROPIC_API_KEY, ANTHROPIC_API_KEYS)` (la singular primero), modelo = `$configLectura['modelo']`, `pdf` = `true`, adaptador `anthropic`. `gemini`: `IA_GEMINI_LLAVES`, `IA_GEMINI_MODELO` con `^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$` (entra en la ruta de la URL: sin `/` ni `:`), `url` = `null`, adaptador `gemini`. Cualquier otro nombre: adaptador `compatible`, `IA_<N>_MODELO` con `^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,99}$` y `IA_<N>_URL` válida (ver T3 Step 1); `openai` trae `URL_OPENAI` si no se pone `IA_OPENAI_URL`. `IA_<N>_PDF`: `si`, `sí`, `true`, `1`, `on`, `yes` → `true`; `no`, `false`, `0`, `off` → `false`; otra cosa o ausente → `PDF_POR_DEFECTO[nombre] ?? false`. Un proveedor al que le falta algo (llaves, modelo, URL) o con algo inválido va a `omitidos` con un `motivo` que nombra la variable (nunca un valor de llave).

- [ ] **Step 1: Escribir la suite**, con una `$cfg = LecturaFactura::configuracion([])`:
  - `configuracion(['ANTHROPIC_API_KEYS' => 'clave-falsa-uno-AAAA1111'], $cfg)` = `['proveedores' => [['nombre' => 'anthropic', 'adaptador' => 'anthropic', 'llaves' => ['clave-falsa-uno-AAAA1111'], 'modelo' => 'claude-opus-5-5', 'url' => null, 'pdf' => true]], 'omitidos' => []]` (el caso de hoy); con `IA_LECTURA_MODELO` el modelo cambia; sin llaves → ningún proveedor y `omitidos` con `anthropic` y un motivo que nombra `ANTHROPIC_API_KEYS`; `ANTHROPIC_API_KEY` singular va antes de las de la lista; llaves con comillas, comentario `#`, repetidas, separadas por coma, punto y coma o espacio salen limpias.
  - `IA_PROVEEDORES = 'anthropic,openai,gemini'` con todas sus variables → tres especificaciones en ese orden con adaptadores `anthropic`, `compatible` (url `URL_OPENAI`) y `gemini` (url `null`); `' OpenAI , GEMINI ;openai'` → `openai` y `gemini`; `''`, `'   '`, `'# nada'` → solo `anthropic`; `','`, `'open-ai'` y `'../x'` → ninguno (los dos últimos en `omitidos` con «letras, números y guion bajo»); `'lectura'` → `omitidos` con «reservado»; un nombre de 31 caracteres → omitido.
  - **Cerrado por defecto:** `IA_OPENAI_LLAVES` y `IA_OPENAI_MODELO` puestos pero `IA_PROVEEDORES=anthropic` → `openai` no aparece (ni en `omitidos`).
  - Lo que falta: `openai` sin llaves, sin modelo; `groq` sin URL; `gemini` sin modelo o con `models/x:y` → cada uno en `omitidos` con el nombre de **su** variable (`IA_OPENAI_LLAVES`, `IA_OPENAI_MODELO`, `IA_GROQ_URL`…) y los demás siguen; un modelo con espacio o punto y coma → omitido.
  - **URLs** (compatible): válidas `https://api.groq.com/openai/v1/chat/completions`, `http://localhost:8000/v1/chat/completions`, `http://127.0.0.1:8000/x`, `http://[::1]:8000/x`; omitidas `http://ejemplo.com/x`, `https://usuario:clave@ejemplo.com/x`, `ftp://…`, `file:///etc/passwd`, `//ejemplo.com/x`, `https://ejemplo.com/con espacio`, `https://ejemplo.com/` + 300 letras, vacía y `javascript:alert(1)`; `IA_OPENAI_URL` válida manda sobre `URL_OPENAI` y una inválida **omite** `openai` (no cae a la integrada).
  - `IA_<N>_PDF` con cada valor de la lista y con basura; defectos: `gemini` `true`, `openai` el de `PDF_POR_DEFECTO`, `groq` `false`.
  - `$nombres = ['openai']` ignora `IA_PROVEEDORES`.
  - Valores que no son texto (`null`, arreglos, enteros) no lanzan; ningún `motivo` contiene una llave.
  - `entornoActual()` con `putenv` (se limpian y restauran al terminar, también `$_ENV`): lee `IA_PROVEEDORES` y, de ahí, `IA_OPENAI_LLAVES`…; un `IA_X_PDF=0` llega como `'0'`; las variables de un proveedor que no está en la lista no se leen.
  - `construir()` de `anthropic` → un `IaProveedorAnthropic` con `nombre()` `anthropic`, el modelo y las llaves de la especificación, y el transporte falso recibido; de `gemini` y `compatible` → `null` (hasta T11 y T13).
- [ ] **Step 2:** `php tools/test_ia_proveedores.php` → falla (clase inexistente).
- [ ] **Step 3: Implementar** `IaProveedores.php`. La URL se valida con `parse_url` y la lista de arriba; el motivo de cada omisión es una frase en español que nombra la variable.
- [ ] **Step 4:** la suite → todas OK. `php -l`. **Mutaciones a mano** (revertir cada una): aceptar `http://` para cualquier host; no pasar los nombres a minúsculas; dejar que un proveedor fuera de `IA_PROVEEDORES` entre. Cada una debe hacer fallar una prueba.

### Task T4: `LecturaFacturaCadena` — el orden, el tiempo, el PDF y el avance

**Files:**
- Create: `src/Utils/Ia/LecturaFacturaCadena.php`
- Test: `tools/test_lectura_factura_cadena.php`

**Interfaces:**
- Consumes: `IaProveedor` (T2), `IaProveedores` (T3), `LecturaFactura::pedidoNeutro`, `::interpretarTexto`, `::esLegible` (T1).
- Produces:

```php
final class LecturaFacturaCadena
{
    /** Cada proveedor (menos el último) recibe a lo sumo esta fracción de lo que queda. Constante del código: se calibra con la herramienta de prueba. */
    public const FRACCION_POR_PROVEEDOR = 0.6;
    /** Con menos segundos que estos no se empieza un proveedor (salvo el primero). */
    public const MIN_INTENTO_SEG = 3;

    /** @param list<IaProveedor> $proveedores  en el orden de la cadena; @param list<array{nombre:string,motivo:string}> $omitidos  @param ?callable $reloj  function(): float, segundos (defecto microtime(true)) */
    public function __construct(array $proveedores, array $omitidos = [], ?callable $reloj = null);
    /** La cadena del entorno: IaProveedores::configuracion(IaProveedores::entornoActual(), LecturaFactura::configuracionDeEntorno()) + construir() de cada uno; los que construir() no entrega van a omitidos. Sin escribir al log. */
    public static function desdeEntorno(?callable $transporte = null, ?callable $reloj = null): self;
    public function hayProveedores(): bool;   // al menos un proveedor con llaves
    public function algunoLeePdf(): bool;     // al menos un proveedor con llaves que lee PDF
    /** @return list<string> los nombres, en orden */
    public function nombres(): array;
    /** @return array  Resultado de la cadena (Contratos compartidos) */
    public function leer(string $mime, string $contenido, string $rncEmpresa, string $hoy, int $presupuestoSeg): array;
}
```

Algoritmo de `leer()`: escribe una línea `[ia] proveedor "x" omitido: …` por cada omitido; arma `LecturaFactura::pedidoNeutro` una vez; deja los proveedores **elegibles** (con llaves y, si el archivo es PDF, que lean PDF); recorre en orden. Antes de cada proveedor con `$restante = $limite - reloj()`: si ya se probó alguno y `$restante < MIN_INTENTO_SEG`, termina con `SIN_TIEMPO`. Segundos del proveedor: el último elegible recibe `max(1, (int) ceil($restante))`; los demás `min(ceil($restante), max(MIN_INTENTO_SEG, (int) ceil(FRACCION_POR_PROVEEDOR * $restante)))`. `leer()` del proveedor dentro de `try/catch (Throwable)` (una excepción es un intento fallido `ERROR_INTERNO`, con solo la clase y el mensaje recortado en el log). Fallo sin 2xx: se anota en `fallidos` (`http` = `status` del resultado, `tipo` = el `tipo` del último intento de llave o `null`, `codigo` = el del resultado) y sigue. Con 2xx: `LecturaFactura::interpretarTexto($texto, $termino, …)`; si `esLegible` → termina con `ok:true` (tokens y `llave` de esa respuesta); si no → intento fallido con el código de la interpretación, `contesto = true`, se recuerdan sus tokens y sigue **al siguiente proveedor, nunca a otra llave**. Sin ninguno legible: `ok:false`, `contesto`, y `codigo` = el del último 2xx inutilizable si `contesto`; si no, `SIN_TIEMPO` cuando la cadena se cortó por tiempo, `SIN_PROVEEDORES` cuando ninguno era elegible y, en cualquier otro caso, el código del último intento fallido (con un solo proveedor es exactamente el que daba `AnthropicClient`: `FALLARON_TODAS`, `SIN_TIEMPO`…); `status` = el HTTP del último intento; `proveedor` y `modelo` = los del último intentado. Una línea de log por proveedor que no sirvió o que respondió: solo nombre, modelo, código, HTTP e intento «N de M».

- [ ] **Step 1: Escribir la suite** con un `FalsoProveedor implements IaProveedor` de la prueba (guion de resultados, cuenta de llamadas, anota el pedido y el presupuesto que recibió y avanza un reloj falso lo que se le diga) y respuestas neutras armadas por ayudantes (`texto` = `json_encode(lf_modelo())`):
  - Orden: responde el primero → `ok:true`, `intento` 1, `fallidos` `[]`, tokens de esa respuesta, los demás nunca se llaman. Falla el primero sin 2xx (con un intento de llave 401 `authentication_error`) y responde el segundo → `intento` 2 y un `fallidos[0]` con `proveedor`, `modelo`, `http` 401, `tipo` `authentication_error`, `codigo` `FALLARON_TODAS`; los tokens son los del segundo.
  - **Un 2xx que no sirve** — `rechazado`, `cortado`, texto `null`, `'Claro, aquí tienes'`, `'{}'` — pasa al **siguiente proveedor**: `fallidos[0].codigo` = `REHUSO`, `TRUNCADA`, `SIN_CONTENIDO`, `JSON_ILEGIBLE`, `JSON_ILEGIBLE`; el primer proveedor se llamó **una sola vez**.
  - Una lectura que se puede leer **no** avanza: «no es un comprobante» → `ok:true` con `lectura.codigo === 'NO_COMPROBANTE'` y el segundo sin llamar; un RNC inválido o una confianza baja → `ok:true`, tampoco avanza.
  - Todos fallan sin 2xx → `ok:false`, `contesto:false`, `codigo` `FALLARON_TODAS`, `status` el del último, `fallidos` en orden; un solo proveedor que devuelve `SIN_TIEMPO` deja `codigo` `SIN_TIEMPO` (la bitácora de hoy no cambia). Uno con 2xx inutilizable y otro sin 2xx → `contesto:true` y el `codigo` del 2xx. Todos con 2xx inutilizable → `contesto:true`, el `codigo` y los tokens del último. Una excepción del proveedor → intento `ERROR_INTERNO` y la cadena sigue; ninguna excepción escapa.
  - **PDF:** `[anthropic (lee), compatible (no lee)]` con un PDF llama solo al primero (el segundo, nunca); con una imagen, ambos son elegibles; `[compatible]` con un PDF → `ok:false`, `contesto:false`, `SIN_PROVEEDORES` sin llamar a nadie; `algunoLeePdf()` en cada caso; un proveedor sin llaves no cuenta para `hayProveedores()` ni se llama.
  - **Tiempo** (reloj falso): un solo proveedor recibe todo el presupuesto; dos con 45 s → el primero recibe 27 y, si gastó 20, el segundo recibe 25; tres → 27, `ceil(0.6 × lo que quede)` y el resto; con 4 s restantes y más proveedores por delante, el siguiente recibe 3 (`min(ceil(restante), max(3, ceil(0.6 × restante)))`); con 2 s restantes después del primero → no se llama al segundo y sale `SIN_TIEMPO` (o conserva el código del 2xx inutilizable si lo hubo); el primero se llama aunque el presupuesto sea de 1 s; presupuesto 5 con dos proveedores nunca pasa de 5 en total.
  - El pedido neutro es **el mismo** para todos (mismo `contenido`, `instrucciones` con el RNC, `maxTokens` 8000) y se arma una vez.
  - `desdeEntorno()` con `putenv` (limpiando y restaurando todas las `IA_*` y `ANTHROPIC_*`, también `$_ENV`): sin nada → `hayProveedores()` falso; solo `ANTHROPIC_API_KEYS` → `nombres()` `['anthropic']` (lo de hoy); `IA_PROVEEDORES=anthropic,openai` con `IA_OPENAI_LLAVES` pero sin `IA_OPENAI_MODELO` → `openai` queda en `omitidos` y `leer()` lo anota en el log una vez por lectura (la prueba no depende de qué adaptadores existan: sigue valiendo cuando T11 y T13 agreguen los suyos).
  - **Privacidad:** con `wa_con_log`, el log de una lectura con varios fallos nombra proveedores, modelos y códigos, y no lleva ni los bytes del archivo (una marca dentro), ni el texto del modelo, ni una llave.
- [ ] **Step 2:** `php tools/test_lectura_factura_cadena.php` → falla (clase inexistente).
- [ ] **Step 3: Implementar** `LecturaFacturaCadena.php` con el algoritmo de arriba.
- [ ] **Step 4:** la suite → todas OK. `php -l`. **Mutaciones a mano:** `FRACCION_POR_PROVEEDOR` 0.6 → 1.0; que `NO_COMPROBANTE` avance; que un 2xx inutilizable pruebe otra llave (volver a llamar al mismo proveedor); no filtrar por PDF; dejar pasar un proveedor con menos de 3 s. Cada una debe hacer fallar una prueba.

### Task T5: `LecturaFacturaServicio` usa la cadena

**Files:**
- Modify: `src/Utils/Ia/LecturaFacturaServicio.php`, `tools/test_lectura_factura_servicio.php`

**Interfaces:**
- Consumes: `LecturaFacturaCadena` (T4), `LecturaFactura::MSG_SOLO_FOTOS` (T1).
- Produces:

```php
public function __construct(LecturaFacturaCadena $cadena, IaLecturaUso $uso, array $config, int $topeBytes, int $presupuestoSeg,
    callable $bitacora, ?callable $lector = null, ?callable $hoy = null);   // lo demás igual; $cadena reemplaza a AnthropicClient
```

Cambios de comportamiento (todo lo demás queda **igual**): la puerta usa `$cadena->hayProveedores()`; después del tipo por contenido, un PDF con `!$cadena->algunoLeePdf()` es **422 `MSG_SOLO_FOTOS` antes de reservar cupo** (sin bitácora, como los otros rechazos de archivo); la llamada es `$cadena->leer($mime, $bytes, $rnc, ($this->hoy)(), $this->presupuestoSeg)`. Resultados: `ok:false` y `contesto:false` → se devuelve el cupo, 503 `MSG_NO_DISPONIBLE`, bitácora con el código; `ok:false` y `contesto:true` → el cupo queda gastado, se suman los tokens, 502 `MSG_NO_LEI`, bitácora con el código del 2xx inutilizable; `ok:true` → se suman los tokens y la lectura sigue como hoy (422 `NO_COMPROBANTE`, o 200 con `uso`). `new_values` de `LECTURA_FOTO`: `archivo` {`tipo`, `bytes`}, `proveedor`, `modelo`, `segundos`, `intento`, `llave`, `uso` {`entrada`, `salida`} (antes `uso_anthropic`), `fallidos` (la lista de intentos fallidos, solo con `proveedor`, `modelo`, `http`, `tipo`, `codigo`), `campos_validos` en el éxito, y `http` (el último) si no se pudo leer. `proveedor` y `modelo` son los de quien respondió o, si nadie, los del último intentado.

- [ ] **Step 1: Ajustar la suite** (`lfs_nuevo` arma `new LecturaFacturaCadena([new IaProveedorAnthropic($cliente, $config)], [], $o['reloj'])` en vez de pasar el cliente; los 119 casos de hoy siguen valiendo con esos dos retoques): el chequeo de la fila de bitácora pasa de `uso_anthropic` a `uso` y suma `proveedor` = `anthropic`, `modelo` = `claude-opus-5-5`, `intento` = 1 y `fallidos` = `[]`; una prueba nueva para cada cosa que cambia:
  - Cadena de dos (`anthropic` con 401 en su única llave, y un segundo proveedor falso que responde): una sola reserva, 200, `proveedor` = el segundo, `intento` 2, `fallidos` con un elemento `{proveedor, modelo, http:401, tipo, codigo:'FALLARON_TODAS'}` sin ningún mensaje, y los tokens del segundo en el contador.
  - Ningún proveedor dio un 2xx → 503 y el contador queda en 0 (cupo devuelto), `error_message` = `FALLARON_TODAS`.
  - Un proveedor da un 2xx inutilizable (un `refusal`) y el otro falla sin 2xx → 502 `MSG_NO_LEI`, contador en 1 con los tokens del 2xx, `error_message` = `REHUSO`.
  - PDF con una cadena que no lo lee → 422 `MSG_SOLO_FOTOS`, sin reservar, sin llamar y sin fila; con una cadena que sí → 200.
  - Una cadena sin proveedores con llaves → 503 antes de mirar el archivo; las claves de `new_values` (todas, recursivamente, incluidas las de `fallidos`) no contienen ninguna subcadena de la lista `SENSITIVE` real de `AuditLogger`; ni el log ni la fila llevan la marca del archivo, el nombre del proveedor que dijo el modelo ni una llave.
- [ ] **Step 2:** `php -d extension=pdo_sqlite tools/test_lectura_factura_servicio.php` → fallan las pruebas que cambian (constructor y `uso`).
- [ ] **Step 3: Implementar.** `require_once` de `LecturaFacturaCadena.php` en lugar de `AnthropicClient.php`; mismo cierre de reserva (`pendiente`, `liberarPendiente`, `cerrarPendiente`) y mismas garantías del docblock (actualizar el texto «Anthropic» por «el proveedor»).
- [ ] **Step 4:** la suite → todas OK (119 − lo reemplazado + lo nuevo). `php -l`.

### Task T6: Controladores, `.env.example` y la suite de cableado

**Files:**
- Modify: `src/Controllers/gastosController.php`, `src/Controllers/brandingController.php`, `.env.example`, `tools/test_lectura_factura_cableado.php`

**Interfaces:**
- Consumes: `LecturaFacturaCadena::desdeEntorno()`, `->hayProveedores()` (T4), el constructor de T5.
- Produces: nada nuevo hacia afuera; el cableado cambia así.

- [ ] **Step 1: Ajustar la suite de cableado primero** (fallan): sección A — los `require_once` que el manejador pide **dentro** de la función pasan a `TenantResolver.php`, `AuditLogger.php`, `Utils/Ia/LecturaFactura.php`, `Utils/Ia/IaLecturaUso.php`, `Utils/Ia/LecturaFacturaCadena.php`, `Utils/Ia/LecturaFacturaServicio.php` (sale `AnthropicClient.php`: lo pide la cadena); «usa las llaves del entorno» → `LecturaFacturaCadena::desdeEntorno()` y `new IaLecturaUso()`; en la lista `$orden` de los argumentos de `new LecturaFacturaServicio(` el segundo elemento pasa de `AnthropicClient::desdeEntorno()` a `LecturaFacturaCadena::desdeEntorno()`; sección B — `->tieneClaves()` → `->hayProveedores()`, `AnthropicClient::desdeEntorno()` → `LecturaFacturaCadena::desdeEntorno()`; `is_file` antes de cada `require_once` y que **cada** archivo de la lista de etapa 1 (`LecturaFactura.php`, `AnthropicClient.php`, `IaLecturaUso.php`, `LecturaFacturaServicio.php`, `IaProveedor.php`, `IaProveedorAnthropic.php`, `IaProveedores.php`, `LecturaFacturaCadena.php`) esté en esa lista; sección C — una comprobación aparte de que `.env.example` documenta `IA_PROVEEDORES` comentada y en su propia línea (el detector de comentarios al final de línea ya cubre `IA_[A-Z_]+`); sección E — el detector de llaves suma las formas de OpenAI y Gemini (`/(?<![A-Za-z0-9_-])sk-(?:proj-)?[A-Za-z0-9_-]{40,}/` y `/AIza[0-9A-Za-z_-]{35}/`; la guarda del primero evita que `task-` o `risk-` seguidos de un nombre largo con guiones cuenten como llave) con su prueba de que reconoce una inventada de cada forma y no reconoce `sk-ant-api03-...`, un texto corto ni `task-brief-for-the-very-long-name-of-the-plan-file-2026-12-13`, y que ningún archivo del repo las trae.
- [ ] **Step 2:** `php tools/test_lectura_factura_cableado.php` → fallan las comprobaciones nuevas.
- [ ] **Step 3: Implementar.** `handleGastoLeerFactura` pide los seis archivos de arriba y arma `LecturaFacturaCadena::desdeEntorno()` donde estaba `AnthropicClient::desdeEntorno()`; `@set_time_limit(60)` se queda (la cadena no pasa de `presupuestoSeg`, 45 s como mucho); los comentarios dejan de decir «Anthropic» donde ahora es «el proveedor». `brLecturaFacturaFoto`: la lista `$archivos` de la etapa 1, `require_once` de `LecturaFactura.php` y `LecturaFacturaCadena.php`, y `LecturaFactura::disponibilidad(LecturaFactura::configuracionDeEntorno(), LecturaFacturaCadena::desdeEntorno()->hayProveedores(), $tenantId)`; su comentario explica que la bandera es «hay al menos un proveedor con llaves y modelo». `.env.example`: antes de «Reglas de la lectura de facturas por foto», un bloque que explica `IA_PROVEEDORES` (lista en orden; vacío = solo anthropic; cada proveedor de la lista recibe las facturas; **una llave de plan gratis o de prueba solo va con `IA_LECTURA_EMPRESAS` limitado a la empresa de pruebas y facturas de prueba**) y la deja comentada (`# IA_PROVEEDORES=anthropic`). En el bloque de `ANTHROPIC_API_KEYS` corrige «Vacío = la lectura por foto queda apagada» (ya no es cierto si hay otro proveedor en la lista) y marca como «de Anthropic» los comentarios de `IA_LECTURA_MODELO`, `IA_LECTURA_ESFUERZO` e `IA_LECTURA_FALLBACKS`; el enlace a la guía no cambia hasta T14.
- [ ] **Step 4:** la suite → todas OK. `php -l` de los dos controladores. `git -C <api> diff --stat` solo muestra los archivos de la tarea.

### Task T7: La herramienta de prueba usa adaptadores

**Files:**
- Modify: `tools/probar_lectura_factura.php`, `tools/test_probar_lectura_factura.php`

**Interfaces:**
- Consumes: `IaProveedor`, `IaProveedorAnthropic` (T2), `IaProveedores` (T3), `LecturaFactura::pedidoNeutro` y `::interpretarTexto` (T1).
- Produces: `plf_principal(array $argv, ?IaProveedor $proveedor = null): int` (antes recibía un `AnthropicClient`); las opciones, la salida y los códigos de salida **no cambian** (0 bien, 1 datos aceptados mal, 2 uso o archivos, 3 sin llaves, 4 falló alguna lectura).

- [ ] **Step 1: Ajustar la suite:** donde pasaba un `AnthropicClient` pasa `new IaProveedorAnthropic($cliente, LecturaFactura::configuracion([]))` (incluido el cliente sin llaves → código 3); todo lo demás que ya comprueba (nombre, tokens, costo, campos, `--max`, `--esperado`, llaves que no salen) vale igual.
- [ ] **Step 2:** `php tools/test_probar_lectura_factura.php` → falla (tipo del argumento).
- [ ] **Step 3: Implementar.** Sin `$proveedor` dado, carga el `.env` (`Database::loadEnv()`), arma la configuración (con `--modelo`, `--esfuerzo` y `--sin-fallbacks` como hoy) y obtiene el adaptador de `anthropic` con `IaProveedores::configuracion(IaProveedores::entornoActual(['anthropic']), $config, ['anthropic'])` + `construir()`; cada lectura es `$proveedor->leer(LecturaFactura::pedidoNeutro(...), LecturaFactura::PRESUPUESTO_SEG)` seguido de `interpretarTexto`; el mensaje de «sin llaves» sigue nombrando `ANTHROPIC_API_KEYS`.
- [ ] **Step 4:** la suite → todas OK (51). `php -l`.

### Task T8: Limpieza — `LecturaFactura` ya no habla el formato de Anthropic

**Files:**
- Modify: `src/Utils/Ia/LecturaFactura.php`, `tools/test_lectura_factura.php`, `tools/test_ia_proveedor_anthropic.php`

- [ ] **Step 1: Comprobar que nada usa lo viejo:** `grep -rn "construirPedido\|LecturaFactura::cabecerasExtra\|LecturaFactura::tokensDe\|LecturaFactura::interpretar(\|BETA_FALLBACKS" src tools` solo debe encontrar el propio `LecturaFactura.php`, su suite y `IaProveedorAnthropic` (su propia constante). Si encuentra otro llamador, esa tarea no terminó: volver a ella.
- [ ] **Step 2: Ajustar las pruebas antes de borrar:** en `tools/test_lectura_factura.php`, `lf_resp()` pasa a `lf_texto(array $json): string` (el JSON de la respuesta del modelo) y `lf_interpretar()` llama a `LecturaFactura::interpretarTexto(lf_texto(lf_modelo($cambios)), 'normal', $rncEmpresa ?? RNC_EMPRESA, HOY)`; las llamadas sueltas a `interpretar(lf_resp(...))` pasan a `interpretarTexto(...)` con su `$termino`; se **borran** de esa suite las secciones que ya viven en `test_ia_proveedor_anthropic.php` (el apartado «Pedido» de `construirPedido`/`cabecerasExtra`, `tokensDe`, y los casos de `interpretar` que arman `stop_reason`, `content` vacío, solo `thinking` y `thinking` + `text`); en `test_ia_proveedor_anthropic.php` la aserción `TEMPORAL` de equivalencia se reemplaza por el orden de claves literal (`['model', 'max_tokens', 'fallbacks', 'system', 'messages', 'output_config']` y la variante sin `fallbacks`).
- [ ] **Step 3: Borrar de `LecturaFactura.php`** `construirPedido`, `cabecerasExtra`, `tokensDe`, `interpretar`, `BETA_FALLBACKS`, `usaFallbacks` y `modeloDe`; se quedan `MODELO_DEFECTO`, `ESFUERZOS` y `ESFUERZO_DEFECTO` (los usa `configuracion()` para el modelo de Anthropic). El docblock de la clase habla de «el proveedor» y no de Claude ni de `AnthropicClient`; las variables `IA_LECTURA_MODELO`, `IA_LECTURA_ESFUERZO` e `IA_LECTURA_FALLBACKS` se describen como «de Anthropic».
- [ ] **Step 4:** `php tools/test_lectura_factura.php`, `php tools/test_ia_proveedor_anthropic.php`, `php tools/test_probar_lectura_factura.php`, `php -d extension=pdo_sqlite tools/test_lectura_factura_servicio.php`, `php tools/test_lectura_factura_cableado.php` y `php tools/test_anthropic_client.php` → todas OK. `php -l` de los archivos tocados. Repetir el `grep` del Step 1: ya no encuentra nada en `src` ni `tools` fuera del adaptador.

### Task T9: Front — aviso de privacidad genérico

**Files** (repo del front):
- Modify: `scripts/test-lectura-factura-pantalla.ts`, `src/features/expenses/LecturaFacturaPanel.tsx`, `docs/gastos-module.md`

- [ ] **Step 1: La prueba primero.** En `scripts/test-lectura-factura-pantalla.ts` (línea ~752, «el aviso de privacidad, tal cual») el texto esperado pasa a `Para leerla, la imagen se envía a un servicio de inteligencia artificial de un tercero. FiscalPoint no la guarda.` y se suma una comprobación de que el panel **ya no** nombra `Anthropic`.
- [ ] **Step 2:** `node scripts/test-lectura-factura-pantalla.ts` → falla (el panel dice «(Anthropic)»).
- [ ] **Step 3:** `LecturaFacturaPanel.tsx` (línea ~73): el nuevo texto. `docs/gastos-module.md`: el texto de la privacidad (línea ~254), la bandera («si hay un proveedor de IA configurado en el servidor», línea ~206) y «lo que lee la IA» donde dice «lo que Claude lee» (línea ~202).
- [ ] **Step 4:** `node scripts/test-lectura-factura-pantalla.ts`, `node scripts/test-lectura-factura.ts`, `npm run typecheck`, `npm run lint` y `npm run build` → sin errores.

### Punto de control 1 — la etapa 1 se puede subir sola

- [ ] Correr **todas**: `php tools/test_lectura_factura.php`, `php tools/test_ia_proveedor_anthropic.php`, `php tools/test_ia_proveedores.php`, `php tools/test_lectura_factura_cadena.php`, `php tools/test_probar_lectura_factura.php`, `php tools/test_lectura_factura_cableado.php`, `php tools/test_anthropic_client.php` (84, intacta), `php -d extension=pdo_sqlite tools/test_ia_lectura_uso.php` (52, intacta) y `php -d extension=pdo_sqlite tools/test_lectura_factura_servicio.php`; `php -l` de cada `.php` tocado; `PHP_INI_SCAN_DIR=<scratch>/phpini php tools/express_baseline.php --comparar` (solo difieren las suites que esta entrega cambió, más lo que ya difería antes); el front con `npm run typecheck`, `npm run lint`, `npm run build` y sus dos suites.
- [ ] **Sin `IA_PROVEEDORES` y con las llaves de hoy todo es igual**: lo prueban la aserción de equivalencia del cuerpo (T2, ya literal en T8), la configuración de un solo `anthropic` (T3), el presupuesto completo para un solo proveedor (T4) y los 119 casos del servicio (T5).
- [ ] **Commit solo si la persona lo autoriza:** `git add` con las rutas de la etapa (nunca `-A`), mensaje en el estilo del repositorio y el trailer de «Git» en Global Constraints; el front, en su repositorio y rama `main`; la línea base se recaptura al final (T14).
- [ ] Anotar en el cierre de la etapa los archivos que la persona sube a mano, **en este orden**: (1) el front (Vercel, con el push); (2) `src/Utils/Gastos/GastoEnvioReglas.php`, `src/Utils/Gastos/GastoEnvioDiferido.php`, `src/Models/gastoModel.php`, `src/Models/Reporte606Model.php` (el envío diferido, si aún no están); (3) `src/Utils/Ia/AnthropicClient.php`, `LecturaFactura.php`, `IaProveedor.php`, `IaProveedorAnthropic.php`, `IaProveedores.php`, `LecturaFacturaCadena.php`, `IaLecturaUso.php`, `LecturaFacturaServicio.php`; (4) `src/Controllers/gastosController.php` y, **al final**, `src/Controllers/brandingController.php`. La migración master 026 ya está aplicada.

---

## Etapa 2 — El cliente de llaves, el adaptador compatible con OpenAI y la herramienta de prueba

### Task T10: `IaClienteLlaves` — el bucle de llaves para los demás proveedores

**Files:**
- Create: `src/Utils/Ia/IaClienteLlaves.php`
- Test: `tools/test_ia_cliente_llaves.php`

**Interfaces:**
- Produces:

```php
final class IaClienteLlaves
{
    public const PRESUPUESTO_SEG = 30;
    public const MIN_INTENTO_SEG = 3;
    public const SIN_LLAVES = 'SIN_LLAVES';  public const PEDIDO_INVALIDO = 'PEDIDO_INVALIDO';
    public const FALLARON_TODAS = 'FALLARON_TODAS';  public const SIN_TIEMPO = 'SIN_TIEMPO';

    /**
     * @param string $nombre  el del proveedor: sale en el log como «[ia:openai]»
     * @param string[] $claves  cada elemento trae una llave o varias separadas por coma (AnthropicClient::parsearClaves)
     * @param callable $transporte  function (string $clave, string $json, int $timeoutSeg): array{status:int, body:string, error:string}  (status 0 = sin respuesta)
     * @param ?callable $reloj  function(): float
     */
    public function __construct(string $nombre, array $claves, callable $transporte, ?callable $reloj = null);
    public function tieneClaves(): bool;
    public function cantidadClaves(): int;
    /**
     * Manda $cuerpo (JSON, sin stream) con la primera llave y, si no sirve, con las siguientes. Mismo contrato que AnthropicClient::crearMensaje:
     * ok: ['ok' => true, 'status' => 200, 'datos' => array, 'llave' => n, 'intentos' => [...]]
     * fallo: ['ok' => false, 'status' => int, 'codigo' => SIN_LLAVES|PEDIDO_INVALIDO|FALLARON_TODAS|SIN_TIEMPO, 'error' => string, 'intentos' => [...]]
     */
    public function enviar(array $cuerpo, int $presupuestoSeg = self::PRESUPUESTO_SEG): array;
    /** POST con cURL a $url (sin seguir redirecciones). $cabecerasDe(string $clave): string[] arma las cabeceras de cada llave (el adaptador decide Bearer o x-goog-api-key; siempre `Expect:` vacío). */
    public static function transporteCurl(string $url, callable $cabecerasDe): callable;
}
```

Reglas (las de `AnthropicClient`, con estas diferencias): solo un **HTTP 200** con un JSON objeto no vacío es una respuesta (un 202, otro 2xx o un 200 con otra cosa es un intento fallido de esa llave, con `tipo` `sin_resultado` o `respuesta_invalida`); el `tipo` del error sale de `error.type`, si no de `error.status` (Gemini) y si no de `error.code` cuando es texto; el mensaje del error se limpia (sin la llave, una línea, 300 caracteres como máximo); el presupuesto es de todas las llaves juntas y con menos de `MIN_INTENTO_SEG` no se prueba otra; el log lleva `[ia:<nombre>] llave #N (termina en XXXX) fallo: HTTP … tipo …; paso a la siguiente | no quedan mas llaves`, nunca el cuerpo ni la llave entera.

- [ ] **Step 1: Escribir la suite** (un subconjunto de `tools/test_anthropic_client.php` con el transporte falso de tres argumentos): sin llaves → `SIN_LLAVES`; un cuerpo que no se puede pasar a JSON → `PEDIDO_INVALIDO` sin llamar; la primera llave responde → `llave` 1; fallan en orden 400, 401, 402, 403, 404, 429, 500, 503, un transporte con `status` 0, una excepción del transporte, un 200 con cuerpo que no es JSON, un 200 con `[]` y con `{}`, y un 202 → cada uno pasa a la segunda llave y deja su intento (`status`, `tipo`, `termina_en`); todas fallan → `FALLARON_TODAS` con el último `status`; un proveedor que repite la llave en su mensaje de error → el mensaje sale con `***` y la llave no está en `error`, `intentos` ni en el log; el presupuesto es de todas las llaves juntas (reloj falso: con 2 s restantes no se prueba la segunda → `SIN_TIEMPO`; la primera siempre se prueba); el timeout que recibe el transporte nunca pasa del presupuesto; la terminación de una llave corta es «llave corta»; `transporteCurl('http://127.0.0.1:1/x', $cabecerasDe)` contra un puerto cerrado devuelve `status` 0 con un motivo que no lleva la llave (sin red, como la última sección de `test_anthropic_client.php`) y llama a `$cabecerasDe($clave)` una vez, antes de abrir la conexión (la prueba lo ve con un `$cabecerasDe` que anota lo que recibe).
- [ ] **Step 2:** `php tools/test_ia_cliente_llaves.php` → falla (clase inexistente).
- [ ] **Step 3: Implementar** `IaClienteLlaves.php` (el esqueleto es `AnthropicClient`; no lo importa ni lo hereda). `CURLOPT_FOLLOWLOCATION` apagado, `CURLOPT_CONNECTTIMEOUT` = `min(5, timeout)`, el cierre del handle solo antes de PHP 8.5 como hace `AnthropicClient`.
- [ ] **Step 4:** la suite → todas OK. `php -l`. **Mutación:** contar cualquier 2xx como respuesta → falla la prueba del 202.

### Task T11: `IaProveedorCompatible` — Chat Completions (OpenAI y los que copian su formato)

**Files:**
- Create: `src/Utils/Ia/IaProveedorCompatible.php`
- Modify: `src/Utils/Ia/IaProveedores.php` (`construir()` y `PDF_POR_DEFECTO['openai']`), `src/Controllers/brandingController.php` (la lista `is_file`), `.env.example`, `tools/test_ia_proveedores.php`, `tools/test_lectura_factura_cableado.php`
- Test: `tools/test_ia_proveedor_compatible.php`

**Interfaces:**
- Consumes: `IaProveedor` (T2), `IaClienteLlaves` (T10), `LecturaFactura::TEXTO_PEDIDO` (T1).
- Produces:

```php
final class IaProveedorCompatible implements IaProveedor
{
    /** @param string $nombre  en minúsculas: «openai» usa max_completion_tokens y store:false; los demás max_tokens */
    public function __construct(string $nombre, IaClienteLlaves $cliente, string $modelo, bool $pdf);
    /** Cuerpo de POST …/chat/completions. @param array $pedido  Pedido neutro */
    public static function cuerpo(string $nombre, string $modelo, array $pedido): array;
    /** ['Content-Type: application/json', 'Authorization: Bearer <clave>', 'Expect:'] */
    public static function cabeceras(string $clave): array;
    /** @return array{texto:?string,termino:string,entrada:int,salida:int} de choices[0], usage */
    public static function resultadoDe(array $respuestaApi): array;
}
```

- [ ] **Step 1: Leer la documentación oficial** de Chat Completions de OpenAI (y, para lo que difiere, la ficha de NVIDIA del spec) y anotar en un `Ruling:` lo que se confirma: el nombre del tope de tokens (`max_completion_tokens` para los modelos que razonan), el rol de las instrucciones (`system` o `developer`), la parte `file` del PDF, el nombre y los valores del parámetro de razonamiento y qué modelos lo aceptan, `store`, y cómo trae `refusal` y `finish_reason` una respuesta.
- [ ] **Step 2: Escribir la suite** con lo confirmado: `nombre()`, `modelo()`, `leePdf()` (el recibido), `tieneLlaves()`; `cuerpo()` — `model`; `messages[0]` = las instrucciones con el rol confirmado y `messages[1]` = el mensaje `user` con la parte `image_url` (`data:<mime>;base64,<bytes>`) y después `['type' => 'text', 'text' => TEXTO_PEDIDO]`; `response_format.type = json_schema` con `strict: true`, un `name` de `[A-Za-z0-9_-]{1,64}` y `schema` = `$pedido['esquema']`; `stream === false`; ninguna de `temperature`, `top_p`, `top_k`; para `openai` el tope va en `max_completion_tokens` (y no hay `max_tokens`) y `store === false`, para otro nombre va en `max_tokens` (y no hay `max_completion_tokens` ni `store`); el razonamiento mínimo solo en los modelos que la página documenta (los demás, sin ese parámetro); un PDF va con la parte confirmada y la imagen nunca la lleva; el base64 no aparece fuera de su parte. `cabeceras('k')` trae `Authorization: Bearer k` y la llave no está en ninguna otra. `resultadoDe`: `content` texto → `normal`; `finish_reason: length` → `cortado`; `content_filter` o un `message.refusal` con texto → `rechazado`; `choices: []`, `content: null` o vacío → `texto` `null`; `content` como lista de partes → el texto de las partes `text`; tokens de `usage.prompt_tokens` y `completion_tokens` (`0` si faltan o son basura). `leer()` con un `IaClienteLlaves` y transporte falso: una llave responde → `ok` con `llave` 1; 401 y luego 200 → `llave` 2; 429 `insufficient_quota` en todas → `FALLARON_TODAS` con el `tipo` y sin llave en ningún texto; un 202 → fallo; un cuerpo sin JSON → fallo; un proveedor que repite la llave en su error → enmascarada; el cuerpo que sale al transporte es el de `cuerpo()`.
- [ ] **Step 3:** `php tools/test_ia_proveedor_compatible.php` → falla (clase inexistente).
- [ ] **Step 4: Implementar** `IaProveedorCompatible.php`; `IaProveedores::construir()` entrega, para el adaptador `compatible`, un `IaProveedorCompatible` con un `IaClienteLlaves` cuyo transporte es `$transporte` si se dio o `IaClienteLlaves::transporteCurl($spec['url'], [IaProveedorCompatible::class, 'cabeceras'])`; `PDF_POR_DEFECTO['openai']` pasa a `true` **solo si** el Step 1 confirmó la parte `file` de PDF en Chat Completions (si no, queda `false` y la prueba lo dice). `IaProveedores` pide el archivo nuevo con `require_once`.
- [ ] **Step 5: Cablear lo que ya existe:** en `tools/test_ia_proveedores.php`, `construir()` de un `compatible` entrega la clase nueva (con `openai` y con `groq` + URL); en `brLecturaFacturaFoto` la lista `$archivos` suma `IaClienteLlaves.php` e `IaProveedorCompatible.php`, y la suite de cableado exige ambos; `.env.example` suma, comentado y con la regla de apertura, el bloque de `IA_OPENAI_LLAVES`, `IA_OPENAI_MODELO` (sin valor sugerido: los identificadores cambian), `IA_<NOMBRE>_LLAVES|MODELO|URL|PDF` genérico y la advertencia de NVIDIA (su catálogo gratis no sirve para facturas reales; solo un endpoint propio o de pago, con su `IA_NVIDIA_URL`).
- [ ] **Step 6:** `php tools/test_ia_proveedor_compatible.php`, `php tools/test_ia_proveedores.php`, `php tools/test_lectura_factura_cableado.php` y `php tools/test_lectura_factura_cadena.php` → todas OK. `php -l`. **Mutaciones:** quitar `stream:false`; mandar `max_tokens` a `openai`; no enmascarar la llave en un error. Cada una debe hacer fallar una prueba.

### Task T12: La herramienta de prueba mide cualquier proveedor

**Files:**
- Modify: `tools/probar_lectura_factura.php`, `tools/test_probar_lectura_factura.php`

**Interfaces:**
- Consumes: `IaProveedores::configuracion(..., ?array $nombres)`, `::entornoActual(?array $nombres)`, `::construir()` (T3, T11).
- Produces: opciones nuevas `--proveedor=NOMBRE` (defecto `anthropic`), `--tarifa-entrada=USD` y `--tarifa-salida=USD` (USD por millón de tokens, para un modelo que no esté en la tabla); `--modelo` vale para el proveedor elegido; la tabla de tarifas suma los modelos del spec; cada lectura ya muestra su tiempo y el resumen su promedio y su máximo (de ahí sale la calibración de `FRACCION_POR_PROVEEDOR`).

- [ ] **Step 1: Ajustar la suite:** con un `IaProveedor` falso dado, `--proveedor` se ignora para elegir el adaptador pero aparece en el encabezado; `plf_costo('gpt-6-luna', 1_000_000, 1_000_000)` = 0.6, `gpt-6.1-terra` = 6.0, `gpt-6.2-sol` = 12.0, `gpt-6.3-astra` = 48.0, `gemini-3.5-flash-lite` = 2.8, `gemini-4-hydrogen` = 9.0, `gemini-3.8-flash` = 4.5 (con tolerancia de 1e-9) y un modelo desconocido `null`; con `--tarifa-entrada=1 --tarifa-salida=2` un modelo desconocido da su costo (y un modelo conocido usa las tarifas de la línea de comandos si se dan); `--tarifa-entrada` sin valor, negativa o no numérica → código 2; `--proveedor` sin valor o con un nombre inválido → 2; sin llaves para ese proveedor → 3 y el mensaje nombra la variable de **ese** proveedor (`IA_OPENAI_LLAVES`), sin imprimir ninguna llave; el resumen dice por proveedor cuántos segundos tardó en promedio y como máximo. `gemini-3.8-flash` lleva en su comentario la fecha del cambio de tarifa (2026-12-31).
- [ ] **Step 2:** la suite → fallan las pruebas nuevas.
- [ ] **Step 3: Implementar.** Sin proveedor dado, arma el adaptador con `IaProveedores::configuracion(IaProveedores::entornoActual([$nombre]), $config, [$nombre])` + `construir()`, aunque el nombre no esté en `IA_PROVEEDORES` (se mide **antes** de ponerlo en la cadena); si `construir()` da `null` o el proveedor sale en `omitidos`, dice por qué (la variable que falta) y sale con 3. `--esfuerzo` y `--sin-fallbacks` solo valen con `anthropic` (con otro, se avisa y se ignoran). El uso (`--ayuda`) lista las opciones nuevas.
- [ ] **Step 4:** la suite → todas OK. `php -l`.

### Punto de control 2 — la etapa 2 se puede subir sola

- [ ] Las suites de T10, T11, T12 y las de T3, T4, T6 en verde; `php tools/test_anthropic_client.php` (84) y `php -d extension=pdo_sqlite tools/test_lectura_factura_servicio.php` sin cambios de resultado; `--comparar` como en el punto 1; `git -C <api> diff --stat` solo con archivos de este plan.
- [ ] Archivos nuevos para subir a mano: `IaClienteLlaves.php`, `IaProveedorCompatible.php` y los modificados `IaProveedores.php`, `brandingController.php` (**al final**). Lo que sigue es de la persona: con `php tools/probar_lectura_factura.php <carpeta> --proveedor=openai --modelo=<el que elija> --rnc-empresa=<RNC>` mide unas 20 facturas reales; **ningún par proveedor-modelo entra a la cadena sin pasar esa prueba**.

---

## Etapa 3 — Gemini

### Task T13: `IaProveedorGemini` — `generateContent`

**Files:**
- Create: `src/Utils/Ia/IaProveedorGemini.php`
- Modify: `src/Utils/Ia/IaProveedores.php` (`construir()`), `src/Controllers/brandingController.php` (la lista `is_file`), `.env.example`, `tools/test_ia_proveedores.php`, `tools/test_lectura_factura_cableado.php`
- Test: `tools/test_ia_proveedor_gemini.php`

**Interfaces:**
- Consumes: `IaProveedor` (T2), `IaClienteLlaves` (T10), `LecturaFactura::TEXTO_PEDIDO`.
- Produces:

```php
final class IaProveedorGemini implements IaProveedor
{
    public const BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';
    public function __construct(IaClienteLlaves $cliente, string $modelo, bool $pdf);
    /** BASE . rawurlencode($modelo) . ':generateContent' */
    public static function url(string $modelo): string;
    /** ['Content-Type: application/json', 'x-goog-api-key: <clave>', 'Expect:'] — la llave nunca va en la URL */
    public static function cabeceras(string $clave): array;
    /** El esquema de Gemini: el nuestro con cada anyOf [X, null] escrito como type [X, 'null'] (recursivo, sin tocar el original). */
    public static function esquema(array $esquema): array;
    public static function cuerpo(array $pedido): array;
    /** @return array{texto:?string,termino:string,entrada:int,salida:int} */
    public static function resultadoDe(array $respuestaApi): array;
}
```

- [ ] **Step 1: Leer la documentación oficial** de `generateContent` en Google AI Studio y anotar en un `Ruling:` lo que se confirma: los nombres de los campos (`systemInstruction`, `inlineData`, `generationConfig`; camelCase o snake_case), la forma vigente de pedir JSON con esquema (`responseMimeType` + `responseJsonSchema`, o `responseFormat`), si `generateContent` documenta `store` y el razonamiento mínimo (`thinkingConfig`) y para qué modelos, y cómo vienen `finishReason`, `promptFeedback` y `usageMetadata`.
- [ ] **Step 2: Escribir la suite** con lo confirmado: `url('gemini-3.5-flash-lite')` exacta y `url` con un modelo raro queda codificada; `cabeceras('k')` con `x-goog-api-key: k` y la llave en ninguna otra parte (ni en la URL); **`esquema()`**: ningún `anyOf` en la salida (revisión recursiva), cada campo nulable queda con `type` = `[X, 'null']` y conserva su `description`, se conservan `properties`, `required`, `enum` y `additionalProperties`, y el arreglo de entrada no cambia; **`cuerpo()`**: instrucciones en `systemInstruction.parts[0].text`, un mensaje `user` con `inlineData` (`mimeType` y los bytes en base64) y después el texto `TEXTO_PEDIDO`, `generationConfig` con el tope de tokens de `$pedido['maxTokens']`, el JSON con el esquema traducido, ninguna de `temperature`, `topP`, `topK`, y `store`/razonamiento mínimo **solo** si el Step 1 los confirmó para `generateContent`; un PDF como `application/pdf`. **`resultadoDe`**: `STOP` → `normal`; `MAX_TOKENS` → `cortado`; `SAFETY`, `RECITATION`, `BLOCKLIST`, `PROHIBITED_CONTENT`, `SPII`, `LANGUAGE`, `OTHER` y `MALFORMED_RESPONSE` → `rechazado`; sin candidatos con `promptFeedback.blockReason` → `rechazado`; sin candidatos y sin motivo → `texto` `null`; el texto es el de la primera parte de texto que no sea de pensamiento (`thought: true`); `entrada` = `promptTokenCount`, `salida` = `candidatesTokenCount` + `thoughtsTokenCount` (lo que piensa se cobra como salida). **`leer()`** con transporte falso: 200 sano → `ok`; una llave inválida (400 `API_KEY_INVALID`) pasa a la siguiente llave; 403, 429, 503 y 504 fallan; un 200 con `candidates: []` → `ok` con `texto` `null`; el cuerpo que sale es el de `cuerpo()` y la URL que usa el transporte es la de `url($modelo)`; una llave que Google repitiera en su mensaje sale enmascarada.
- [ ] **Step 3:** `php tools/test_ia_proveedor_gemini.php` → falla (clase inexistente).
- [ ] **Step 4: Implementar** `IaProveedorGemini.php`. `IaProveedores::construir()` entrega, para el adaptador `gemini`, un `IaProveedorGemini` con un `IaClienteLlaves` cuyo transporte es `$transporte` si se dio o `IaClienteLlaves::transporteCurl(IaProveedorGemini::url($spec['modelo']), [IaProveedorGemini::class, 'cabeceras'])`.
- [ ] **Step 5: Cablear:** `tools/test_ia_proveedores.php` (`construir()` de `gemini` entrega la clase nueva), `brLecturaFacturaFoto` (suma `IaProveedorGemini.php` a `$archivos`) y la suite de cableado (lo exige), y `.env.example` (el bloque de `IA_GEMINI_LLAVES` y `IA_GEMINI_MODELO`, con la advertencia de que el plan gratis de Gemini usa lo que se le manda para mejorar sus productos y sus términos prohíben información personal o confidencial: solo una llave de pago sirve para facturas reales; y que, mientras dure el piloto, solo con `IA_LECTURA_EMPRESAS` limitado a la empresa de pruebas).
- [ ] **Step 6:** las suites de T13, T3, T4 y de cableado → todas OK. `php -l`. **Mutaciones:** dejar un `anyOf` en el esquema; poner la llave en la URL; no sumar `thoughtsTokenCount`. Cada una debe hacer fallar una prueba.

### Punto de control 3

- [ ] Todas las suites del plan en verde; `--comparar`; `git diff --stat`. Archivos nuevos para subir a mano: `IaProveedorGemini.php` y los modificados `IaProveedores.php` y `brandingController.php` (al final). La persona mide Gemini con la herramienta antes de ponerlo en `IA_PROVEEDORES`.

---

## Etapa 4 — Guía de operación y línea base

### Task T14: Documentación, enlaces, línea base y estado del spec

**Files:**
- Rename + rewrite: `docs/integrations/ia-anthropic.md` → `docs/integrations/ia-proveedores.md` (`git mv`: el archivo trae una edición mía sin confirmar y viaja con él)
- Modify: `docs/modules/gastos.md`, `docs/modules/auditoria.md`, `docs/README.md`, `docs/database/schema.md`, `src/Controllers/gastosController.php` (los dos comentarios que citan la guía), `.env.example` (el enlace), `docs/specs/ia-varios-proveedores.md` (estado), `tools/test_lectura_factura_cableado.php`, `tools/express_baseline.php`

- [ ] **Step 1: La suite de cableado primero** (sección D y F): la guía es `docs/integrations/ia-proveedores.md`; `schema.md`, `README.md` y `gastos.md` la enlazan con ese nombre; la guía nombra `IA_PROVEEDORES`, `IA_<NOMBRE>_LLAVES`, `IA_<NOMBRE>_MODELO`, `IA_<NOMBRE>_URL`, `IA_<NOMBRE>_PDF`, `ANTHROPIC_API_KEYS` y las cinco de siempre, los prefijos `[ia]`, `[ia:` y `[anthropic]` además de `[IaLecturaUso]` y `LECTURA_FOTO`, la **regla de apertura** («plan gratis», «de prueba», «de pago» o «de contrato» y `IA_LECTURA_EMPRESAS`), el orden de despliegue (front → API → `.env`), una tabla de privacidad con un renglón por proveedor, que NVIDIA solo entra con endpoint propio o de pago, y la regla de las ~20 facturas; la sección F suma las seis suites nuevas (`test_ia_proveedor_anthropic`, `test_ia_proveedores`, `test_lectura_factura_cadena`, `test_ia_cliente_llaves`, `test_ia_proveedor_compatible`, `test_ia_proveedor_gemini`) a las que ya comprueba en `BASELINE_SUITES` y en el JSON. Falla.
- [ ] **Step 2: La guía.** Reescribirla para varios proveedores, conservando lo vigente (tope y contador, apagar la función, consultar el uso): qué hace; la cadena y sus reglas en lenguaje llano (el spec, «La cadena: reglas»); las variables con el ejemplo del `.env`; el aviso de que los tokens del contador son informativos (cada proveedor cobra distinto) y que la consulta de costo vale solo para Anthropic; privacidad por proveedor y la regla de apertura; cómo medir un par (`--proveedor`, `--modelo`, tarifas); el orden de despliegue y los archivos que se suben a mano; qué mirar si falla (el prefijo `[ia]`, el `new_values` nuevo de `LECTURA_FOTO` con `proveedor`, `modelo`, `intento` y `fallidos`, y los códigos `SIN_PROVEEDORES`, `ERROR_INTERNO`); los límites conocidos del spec; y corregir ahí cualquier dato de las fichas que las páginas oficiales hayan desmentido (`Ruling:` de T11 y T13).
- [ ] **Step 3: El resto de la documentación.** `docs/modules/gastos.md` (sección «Lectura de factura por foto (IA)»): «con IA» sin nombrar a Claude, una fila 422 de `MSG_SOLO_FOTOS`, la fila 503 como «sin proveedores, sin empresa, sin contador o ningún proveedor respondió», la 502 como «un proveedor respondió pero no se pudo leer», la bandera como «hay al menos un proveedor con llaves y modelo», y la bitácora; `docs/modules/auditoria.md` (renglón de `LECTURA_FOTO`: `proveedor`, `modelo`, `intento`, `uso` y `fallidos`); `docs/README.md` y `docs/database/schema.md` (el enlace y su descripción); los dos comentarios de `gastosController.php` y el enlace de `.env.example`. `grep -rn "ia-anthropic\|uso_anthropic" docs src tools .env.example` solo debe encontrar el spec original `docs/specs/lectura-factura-foto.md`, este plan y el spec nuevo en su texto histórico.
- [ ] **Step 4: La constante de la línea base:** las seis suites nuevas en `BASELINE_SUITES` de `tools/express_baseline.php` (CRLF), cada una `['archivo' => '…', 'pinned' => false]`.
- [ ] **Step 5:** el estado del spec (`docs/specs/ia-varios-proveedores.md`) pasa de «diseño pendiente de aprobación» a «aprobado el 2026-12-13; construido (falta medir con facturas reales y la prueba en Demo Fiscalo)»; no se declara «implementado» hasta la Task V de la persona.
- [ ] **Step 6:** todas las suites del plan y `php -l` de todo lo tocado. **Réplica del CI antes de cualquier push**, en un `git worktree add --detach <scratch>/wt HEAD` donde se copian solo los archivos que se van a confirmar (así el árbol no lleva lo sin confirmar de la persona): el `find … php -l` del workflow, `PHP_INI_SCAN_DIR=<scratch>/phpini php tools/express_baseline.php --comparar` (las suites nuevas dan «sin base»; las cambiadas, su total nuevo), las cinco suites puras de Express, `test_express_entitlements` (1047), `test_cobros_tenants` (61) y `test_clientes_empresa_opcional` (34), con `-d extension=pdo_sqlite -d extension=pdo_mysql -d extension=curl -d extension=openssl`; un fallo que también da en un worktree de `origin/master` sin cambios no es de este plan. **La base se recaptura solo después del commit que la persona autorice** (`--capturar` exige árbol limpio) y **en el mismo push**: los totales de `test_lectura_factura`, `test_lectura_factura_servicio` y `test_probar_lectura_factura` cambiaron y el CI compara contra el JSON. Receta: con el commit hecho, `git worktree add --detach <scratch>/wt <sha>`; ahí `--comparar` y luego `--capturar`; copiar `tools/express_golden/baseline_suites.json` al árbol principal y confirmarlo en un commit aparte; `git worktree remove --force` y `git worktree prune`.

---

## Cierre: lo que solo la persona puede hacer

1. **Elegir con qué proveedor empieza y si su llave es de pago.** Si quiere NVIDIA: un endpoint concreto (NIM propio o con licencia, o un proveedor de pago que sirva sus modelos) y el modelo; sin eso, NVIDIA queda solo como configuración posible.
2. **Medir cada par proveedor-modelo** con `tools/probar_lectura_factura.php` y unas 20 facturas reales (cada lectura gasta dinero real de su cuenta; yo no la corro), antes de ponerlo en la cadena.
3. **Subir a mano**, en el orden de cada punto de control, y editar el `.env` del servidor **en una sola edición**: `IA_PROVEEDORES`, las llaves, los modelos y, mientras dure el piloto, `IA_LECTURA_EMPRESAS=5` (solo Demo Fiscalo). Una llave de plan gratis o de prueba solo va con ese piloto y facturas de prueba.
4. **Probar en Demo Fiscalo** por el front de producción: (V1) solo Anthropic, igual que hoy; (V2) una llave mala puesta primero → la lectura sale por el siguiente y la bitácora muestra `fallidos`; (V3) un PDF con una cadena que no lo lee → «Por ahora solo se leen fotos…»; (V4) todas las llaves malas → «La lectura por foto no está disponible ahora…» y el contador no se mueve; (V5) el aviso de privacidad dice «de un tercero».
5. **Autorizar el commit y el push** (API primero, con la línea base recapturada en el mismo push) y decidir el resto de abrir la función a más empresas.
