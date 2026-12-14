# Varios proveedores de IA para la lectura de facturas (cadena con respaldo)

Fecha: 2026-12-12. Estado: **diseño aprobado el 2026-12-13; construido y probado con pruebas automáticas** (sin red y sin una
sola llamada real a un proveedor). Falta **medir con facturas reales** cada par (proveedor, modelo) y probar en Demo Fiscalo:
ver [Desplegar](../integrations/ia-proveedores.md#desplegar-orden) en la guía. Plan en
`docs/superpowers/plans/2026-12-13-ia-varios-proveedores.md`; lo revisó un lector aparte el 2026-12-12 y su observación más
importante, el tope de tiempo y el salto de llave contra el de proveedor, ya está corregida. Amplía
[lectura-factura-foto.md](lectura-factura-foto.md), que ya estaba construida (API y front en `origin`) pero atada a un solo
proveedor, Anthropic. Aquí la lectura puede usar OpenAI, Gemini, NVIDIA (con un endpoint propio o de pago, ver más abajo) y los que
vengan, en una **cadena ordenada**: se prueba el primero y, si falla, el siguiente.

Repos: la API es este repo; el front es `fiscalo-react` (un solo cambio, ver «El front»).

## Qué se pidió y por qué

En palabras del usuario: «la ia no solo será de anthropic, será de gemini, nvidia, openai etc.». Al preguntarle cómo quería usarlos
eligió **«Cadena con respaldo»** (la otra opción era un solo proveedor activo que se cambia en el `.env`).

Por qué (mi lectura, que el usuario puede corregir): no depender de un solo proveedor, poder poner primero el que tenga crédito o
salga más barato, y que una caída o una cuenta sin saldo no apague la función. Hoy eso ya pasa entre las varias llaves de Anthropic;
esto lo extiende entre proveedores.

## Caminos considerados

1. **Cadena ordenada con respaldo (elegido por el usuario).** Un adaptador por familia de proveedor y una lista en el `.env`; si uno
   falla, pasa al siguiente. Cuesta más código (tres adaptadores y la cadena) y más decisiones de privacidad (cada proveedor de la
   lista puede recibir una factura), y a cambio una caída o una cuenta sin saldo no apaga la función.
2. **Un solo proveedor activo, que se cambia en el `.env`.** Es la otra opción que se le ofreció: los mismos adaptadores sin la
   cadena. No se descarta: es una cadena de un solo elemento (`IA_PROVEEDORES=gemini`), así que el camino elegido ya lo incluye.
3. **Un intermediario que da muchos modelos con una sola llave** (OpenRouter y similares). Necesitaría un solo adaptador (el
   compatible con OpenAI), pero pone a un tercero más entre la factura y el modelo, con su política de datos y su margen sobre el
   precio, y ninguno de los dos se investigó. No se descarta ni se construye aparte: se puede poner como un proveedor compatible más
   (`openrouter`, con su `IA_OPENROUTER_URL`) si el usuario lo quiere.

## Qué está atado a Anthropic hoy

| Pieza | Atado a Anthropic | Ya es neutral |
|---|---|---|
| `AnthropicClient` | el endpoint, las cabeceras (`x-api-key`, `anthropic-version`, la beta), la forma del error, las llaves `ANTHROPIC_API_KEYS` | el paso a la siguiente llave, el presupuesto de tiempo, que una llave nunca salga en un log |
| `LecturaFactura::construirPedido` y `cabecerasExtra` | el cuerpo de `/v1/messages` (bloques `image` y `document`, `output_config`, `fallbacks`) | |
| `LecturaFactura::interpretar` y `tokensDe` | cómo se leen `stop_reason`, `content[]` y `usage` | todo lo que viene después: reglas de RNC, e-NCF, fecha, montos, confianza y cuadre |
| `LecturaFactura::esquema` e `instrucciones` | | el esquema (es JSON Schema) y las reglas en español |
| Configuración | `IA_LECTURA_MODELO` (defecto `claude-opus-5-5`), `IA_LECTURA_ESFUERZO`, `IA_LECTURA_FALLBACKS` | el tope mensual y el piloto |
| `LecturaFacturaServicio` | recibe un `AnthropicClient` y anota `uso_anthropic` | las puertas, el archivo por sus bytes, reservar y devolver el cupo |
| `gastosController`, `brandingController` | construyen un `AnthropicClient` | la ruta, la bandera, las respuestas |
| Tabla `ia_lectura_uso` | | cuenta lecturas y tokens, sin proveedor |
| Front | el aviso «…(Anthropic)…» de `LecturaFacturaPanel.tsx` | todo lo demás: solo habla con nuestra API |

## Cómo se ve

En el `.env` del servidor:

```
# La cadena, en orden (el orden real sale de la medición). Vacío o ausente = solo anthropic, como hoy.
IA_PROVEEDORES=anthropic,openai,gemini

# Anthropic: igual que hoy.
ANTHROPIC_API_KEYS=...

# Los demás: una o varias llaves y el modelo. No hay modelo por defecto: los identificadores cambian.
IA_OPENAI_LLAVES=...
IA_OPENAI_MODELO=...
IA_GEMINI_LLAVES=...
IA_GEMINI_MODELO=...

# Un proveedor compatible con OpenAI que no sea openai lleva además su dirección:
# IA_<NOMBRE>_URL=https://...
```

El nombre decide el adaptador: `anthropic` y `gemini` tienen el suyo; cualquier otro nombre (`openai`, `groq`, `openrouter`…) usa el
adaptador «compatible con OpenAI». Solo `openai` trae su dirección integrada; todo lo demás, NVIDIA incluida, lleva `IA_<NOMBRE>_URL`.

| Variable | Qué es | Cambia respecto a hoy |
|---|---|---|
| `IA_PROVEEDORES` | la cadena, en orden, separada por comas | nueva; ausente o vacía = `anthropic` solo |
| `ANTHROPIC_API_KEYS` | las llaves de Anthropic, en orden | igual |
| `IA_LECTURA_MODELO` | el modelo de Anthropic (defecto `claude-opus-5-5`) | igual; sigue siendo solo de Anthropic |
| `IA_LECTURA_ESFUERZO`, `IA_LECTURA_FALLBACKS` | esfuerzo y respaldo del servidor de Anthropic | igual; solo de Anthropic |
| `IA_<NOMBRE>_LLAVES` | las llaves de ese proveedor, en orden | nueva (`<NOMBRE>` en mayúsculas: `GEMINI`, `OPENAI`, `NVIDIA`…) |
| `IA_<NOMBRE>_MODELO` | el modelo de ese proveedor; sin defecto | nueva |
| `IA_<NOMBRE>_URL` | la dirección de `chat/completions`; obligatoria en todo proveedor compatible con OpenAI menos `openai` (que la trae) | nueva |
| `IA_<NOMBRE>_PDF` | `si` si el modelo lee PDF; ausente = lo que diga la tabla del adaptador (`anthropic` y `gemini` sí; `openai` sí si su Chat Completions confirma el PDF al construir; `nvidia`, no), y para un nombre desconocido `no` | nueva |
| `IA_LECTURAS_MES_MAX`, `IA_LECTURA_EMPRESAS` | el tope mensual y el piloto | igual |

**La función se ofrece** (bandera `lectura_factura_foto` y puerta de la ruta) si la cadena tiene al menos un intento posible: un
proveedor de la lista con llaves y modelo. Hoy esa pregunta es «¿hay llaves de Anthropic?»; mañana es esta.

## La cadena: reglas

1. **Dos niveles.** Los proveedores, en el orden de `IA_PROVEEDORES`; dentro de cada uno, sus llaves en orden. Cada proveedor usa su
   modelo. El bucle de las llaves es el de hoy y vive dentro del adaptador del proveedor (el de Anthropic sigue siendo
   `AnthropicClient`): pasa a la siguiente llave si no hubo respuesta o el HTTP no es 2xx, y un 2xx con JSON es la respuesta de ese
   proveedor. Los nombres se comparan sin espacios ni mayúsculas y solo valen con letras, números y guion bajo (el nombre arma el de
   las variables, `IA_<NOMBRE>_*`); un nombre repetido cuenta una vez y una llave repetida dentro de un proveedor también, como hoy.
   Un proveedor de la lista al que le falta algo (llaves, modelo, o la URL si es compatible con OpenAI y no es `openai`) no entra: se
   anota en el log y la cadena sigue sin él.
2. **Pasa al siguiente proveedor** (el proveedor no sirvió) si ninguna de sus llaves dio un 2xx (no hubo respuesta, o llave mala, sin
   saldo o cuota, límite de uso, sobrecarga, o un 400 porque ese proveedor no acepta algo del pedido), o si dio un 2xx que no se
   puede usar (sin texto, JSON ilegible o que no es un objeto, cortado por el tope de tokens, rechazo o bloqueo del modelo). **Ante un
   2xx inutilizable no se prueba la segunda llave del mismo proveedor:** es el mismo modelo y casi seguro el mismo resultado (hoy, con
   Anthropic, tampoco se prueba).
3. **No pasa al siguiente proveedor:** una respuesta que sí se puede leer, aunque diga «no es un comprobante fiscal» o traiga campos
   inválidos o sin seguridad. Eso es el resultado de la lectura, no un fallo del proveedor; probar otro gastaría otra llamada y
   mandaría la factura a otro tercero.
4. **PDF.** Cada adaptador sabe si su modelo lee PDF. Con un PDF se saltan sin gastar nada los proveedores que no lo leen; si no queda
   ninguno, 422 con un texto nuevo (`MSG_SOLO_FOTOS`: «Por ahora solo se leen fotos (JPG, PNG o WebP). Sube una foto de la
   factura.»), antes de reservar cupo: en el servicio es el mismo paso que hoy rechaza un archivo que no es foto ni PDF.
5. **Tiempo.** El presupuesto total sigue siendo el de hoy (`LecturaFactura::presupuestoSeg`: hasta 45 s, y menos si el PHP del
   servidor corta antes, `max_execution_time` − 10). Para que un proveedor lento no se coma todo el tiempo, **cada proveedor** (no
   cada llave) recibe a lo sumo el 60 % de lo que queda, y sus llaves se reparten ese tiempo como hoy se reparte el presupuesto entre
   las llaves de Anthropic; el último proveedor posible recibe todo lo que quede, y no se empieza uno con menos de 3 s (como hoy).
   Con un solo proveedor, que es lo de hoy sin `IA_PROVEEDORES`, ese proveedor recibe todo el presupuesto: igual que hoy. El 60 % es
   una cifra de partida, fija en el código: nunca hubo una llamada real y no hay latencias medidas, así que se calibra con lo que
   mida la herramienta de prueba. Un modelo lento puesto antes de otro (Opus pensando puede acercarse a 30 s) puede cortarse y
   cobrarse sin dar resultado: otra razón para medir antes de ordenar.
6. **Cupo y tokens.** Una lectura gasta un cupo, hayan sido uno o cinco los proveedores probados. Los tokens que se suman a la tabla
   son los del proveedor que respondió.
7. **Lo que ve la persona.** Si ningún proveedor sirvió, lo de hoy: **502 «No pude leer este documento…» si algún proveedor contestó
   con un 2xx aunque no se pudiera usar** (el costo ya se pagó: el cupo queda gastado), y **503 «La lectura por foto no está
   disponible ahora. Registra la compra a mano.» si ninguno dio un 2xx** (una llave muerta o un proveedor caído no le gastan el cupo
   a la persona: se devuelve). El detalle de cada intento (proveedor, modelo, terminación de la llave, HTTP, tipo de error) va al
   `error_log` y, solo con códigos, a la bitácora `LECTURA_FOTO`. Nunca una llave, ni el archivo, ni lo que leyó el modelo.

## Los adaptadores (v1: tres)

Un adaptador traduce un **pedido neutro** al formato de su proveedor, lo manda y devuelve un **resultado neutro**. Es todo lo que
conoce cada proveedor; las reglas de validación no se enteran de cuál leyó.

- Pedido neutro: el archivo (tipo y bytes), las instrucciones (`LecturaFactura::instrucciones`), el esquema
  (`LecturaFactura::esquema`) y el tope de tokens de salida.
- Resultado neutro: el texto JSON que escribió el modelo, cómo terminó (normal, cortado, rechazado), los tokens de entrada y salida,
  y quién respondió (proveedor, modelo, número de llave). O un fallo con su código, el HTTP y un mensaje sin la llave.

Los tres:

- **`anthropic`**: lo que ya funciona, detrás de la interfaz y sin cambiar de comportamiento (esfuerzo, `fallbacks` del servidor,
  cabecera beta, varias llaves).
- **Compatible con OpenAI**: habla Chat Completions (`POST …/chat/completions`) y sirve para OpenAI y para cualquiera que copie ese
  formato (Groq, OpenRouter, Together, Mistral, un NIM de NVIDIA…), cada uno con su dirección. Las peculiaridades de un modelo (que
  no acepte el rol `system`, un parámetro que ignora) las resuelve el adaptador al construirlo, con la documentación en la mano.
- **`gemini`**: el formato propio de Google (`generateContent`).

### Lo que dice la documentación de cada proveedor (leída el 2026-12-12)

Esto lo leyó un investigador de las páginas oficiales de cada proveedor, con un resumidor automático. Sirve para decidir el diseño, no
para escribir el adaptador: **el constructor vuelve a leer la página oficial de su proveedor y fija lo que ve en las pruebas**. Lo que
el investigador no pudo confirmar está marcado «no confirmado».

**OpenAI** (`developers.openai.com/api/docs`; `platform.openai.com` redirige ahí)

- **Formato.** La guía recomienda la API Responses (`POST /v1/responses`) para proyectos nuevos; Chat Completions
  (`POST /v1/chat/completions`) sigue soportada y sin aviso de retiro. Chat Completions es el formato que copian NVIDIA, OpenRouter,
  Groq y Together (y que Mistral usa también): el adaptador «compatible con OpenAI» habla ese, y por eso sirve para todos. Si OpenAI
  algún día retirara Chat Completions, OpenAI pasaría a un adaptador Responses y los demás no se enteran.
- **Llave.** `Authorization: Bearer <llave>`; no pide cabecera de versión.
- **Archivo.** La imagen va en base64 dentro de un data URL. El PDF también (en Responses: `input_file` con `file_data`; el bloque
  equivalente de Chat Completions, no confirmado). El modelo recibe el texto extraído del PDF y una imagen de cada página. Tope del
  PDF: menos de 50 MB; páginas, no confirmado.
- **Esquema.** `json_schema` con `strict: true`: acepta `anyOf` con `null`, `enum`, todo en `required` y `additionalProperties:false`
  (nuestro esquema ya es así); rechaza `allOf`, `not`, `if/then/else`; hasta 5000 propiedades y 10 niveles.
- **Respuesta.** El texto está en `choices[0].message.content`; `finish_reason` dice `stop` (normal), `length` (cortado) o
  `content_filter` (bloqueado); un rechazo del modelo viene en `message.refusal`. Tokens: `usage.prompt_tokens` y
  `completion_tokens`.
- **Errores.** 401 llave mala; 429 sin saldo (`insufficient_quota` o `credit_balance_exhausted`) o tope de gasto (reintentar no
  sirve) o ritmo (con `Retry-After`); 500; 503 sobrecarga.
- **Modelos y precio** (USD por millón de tokens, entrada/salida, según su página de precios): `gpt-6-luna` 0,10/0,50;
  `gpt-6.1-terra` 1/5; `gpt-6.2-sol` 2/10; `gpt-6.3-astra` 8/40. Todos aceptan imagen y esquema. Los anteriores (`gpt-4o`, `gpt-4.1` y
  sus `mini`) se retiran el 2027-01-14. **Son modelos que razonan:** esos tokens cuentan contra el tope de salida y se cobran; hay que
  apagar el razonamiento (`none`: lo aceptan Luna y Terra, Sol no) o dejar mucho margen, porque si no la respuesta llega cortada y sin
  texto. Cuál lee mejor las facturas, no confirmado: se mide con Luna contra Terra.
- **Plan gratis y saldo.** Existe un plan gratis (solo países permitidos; tope de 100 USD al mes; límites y modelos, no confirmado) y
  con 5 USD comprados el nivel «Build» da 5000 pedidos por minuto en Luna. Créditos de prueba, no confirmado. República Dominicana es
  un país soportado.
- **Datos.** No entrena con los datos de la API salvo que se acepte; guarda registros de abuso hasta 30 días; con Responses `store`
  es verdadero por defecto (30 días): se manda `store:false`. Retención cero solo con aprobación de ventas. Hay un acuerdo de
  tratamiento de datos (DPA).

**Gemini** (API de Google AI Studio, `aistudio.google.com`; `ai.google.dev` redirige; no es Vertex AI)

- **Formato.** `POST https://generativelanguage.googleapis.com/v1beta/models/{modelo}:generateContent`, con la llave en la cabecera
  `x-goog-api-key`. Google marca `generateContent` como «legacy» (soportada, sin fecha de retiro) y desde junio de 2026 su API por
  defecto es Interactions (`/v1beta/interactions`; cómo avisa que terminó, no confirmado). La v1 usa `generateContent`; si Google la
  retirara, cambia solo este adaptador. Gemini ofrece también un punto compatible con OpenAI
  (`/v1beta/openai/chat/completions`, en beta), pero Google recomienda el nativo y ahí el PDF y el esquema JSON no están documentados:
  **por eso Gemini lleva su propio adaptador y no el compatible.**
- **Archivo.** `contents[].parts[]` con `inlineData` (`mimeType` y los bytes en base64) y el texto; el PDF es `application/pdf`. En
  línea caben 20 MB por pedido (otra página dice 100 MB, 50 MB por PDF): 1,5 MB cabe. PDF hasta 50 MB y 1000 páginas. Una imagen
  cuesta unos 1120 tokens y una página de PDF 560. La API de archivos solo hace falta para archivos grandes o que se reutilizan. Las
  instrucciones van en `systemInstruction.parts[].text` (la referencia REST escribe los nombres en snake_case y los ejemplos en
  camelCase; se confirma al construir).
- **Esquema.** En `generationConfig`: `responseFormat.text = {mimeType: "APPLICATION_JSON", schema}`; la referencia lista también
  `responseMimeType` con `responseJsonSchema`. Acepta `properties`, `required`, `additionalProperties`, `enum`, `items` y mínimos y
  máximos; el nulo se escribe `"type": ["string","null"]` (`anyOf` sale en ejemplos pero no en la lista de lo soportado): **el
  adaptador traduce nuestro `anyOf [X, null]` a esa forma.** Ignora `minLength`, `maxLength` y parecidos. Un esquema demasiado
  complejo da 400 `INVALID_ARGUMENT` (los topes, no confirmado).
- **Respuesta.** El texto está en `candidates[0].content.parts[0].text`. `finishReason`: `STOP` normal, `MAX_TOKENS` cortado;
  `SAFETY`, `RECITATION`, `BLOCKLIST`, `PROHIBITED_CONTENT`, `SPII`, `LANGUAGE`, `OTHER` y `MALFORMED_RESPONSE` son bloqueos. Si
  bloquean el pedido entero viene `promptFeedback.blockReason` y ningún candidato. Tokens: `usageMetadata.promptTokenCount`,
  `candidatesTokenCount` y `thoughtsTokenCount` (lo que el modelo piensa cuenta contra `maxOutputTokens` y se cobra como salida).
  Si `SPII` (información personal sensible) bloquea facturas con RNC o cédula, no confirmado: en ese caso pasa al siguiente.
- **Errores.** Cuerpo `{"error": {"code", "message", "status", "details"}}`. **Una llave inválida es 400** (`API_KEY_INVALID`), de
  ahí que la cadena avance con cualquier HTTP que no sea 2xx; 403 `PERMISSION_DENIED` (llave bloqueada o proyecto denegado);
  400 `FAILED_PRECONDITION` (país sin plan gratis y sin facturación); 402 `RESOURCE_EXHAUSTED` (prepago agotado); 429
  `RESOURCE_EXHAUSTED` (límites); 503 `UNAVAILABLE`; 504 `DEADLINE_EXCEEDED`.
- **Modelos y precio** (USD por millón, entrada/salida): `gemini-3.5-flash-lite` 0,30/2,50 (el que Google recomienda para extraer
  JSON; pensamiento mínimo); `gemini-4-hydrogen` 1,50/7,50 (el que recomienda para documentos; no se le puede apagar el pensamiento);
  `gemini-3.8-flash` 0,75/3,75 hasta 2026-12-31 y 1,50/7,50 después. Los tres leen imagen y PDF y aceptan esquema. Se evitan
  `gemini-3.1-flash-lite` (cierra el 2027-05-07) y `gemini-2.5-flash-lite` (solo para usuarios previos). Cuál lee mejor facturas en
  español, no confirmado. `temperature`, `topP` y `topK` se ignoran en los modelos nuevos (a futuro darán 400): no se mandan.
- **Plan gratis.** Existe para los tres; sus límites solo se ven en el panel del proyecto. **Con el plan gratis Google usa lo que se
  manda para mejorar sus productos, puede haber revisión humana, y sus términos (2026-03-23) prohíben mandar información sensible,
  confidencial o personal: no se ponen facturas reales en una llave del plan gratis.** Con plan de pago no se usan para mejorar; el
  registro de abuso dura 55 días; hay acuerdo de tratamiento de datos; los proyectos de pago nuevos (desde 2026-10-26) guardan los
  pedidos por defecto, así que se manda `store: false`. Retención cero garantizada solo en Vertex AI.
- **Otros.** República Dominicana está entre los países disponibles. Sirven las llaves de AI Studio; las «standard» sin restricción
  las rechaza.

**NVIDIA** (catálogo alojado: `build.nvidia.com` e `integrate.api.nvidia.com`)

- **Formato.** `POST https://integrate.api.nvidia.com/v1/chat/completions`, `Authorization: Bearer <llave>`. NVIDIA lo declara
  compatible con OpenAI en todo `/v1`. Hay que mandar `stream: false` (en varias fichas el defecto es `true`). Puede contestar 202
  con un `NVCF-REQID` para consultar el resultado después (`GET /v1/status/{id}`): en la v1 una respuesta así cuenta como intento
  fallido y no se consulta.
- **Archivo.** Las instrucciones van en `{"role": "system"}` (algunos modelos, como Llama 3.2 Vision, Gemma 3 y Phi-4 multimodal,
  solo aceptan `user` y `assistant`). La imagen va en `image_url` con un data URL en base64, solo en un mensaje `user`.
  **El tope es de 180 KB medidos sobre el base64** (la plantilla oficial pide menos de 180 000 caracteres, unos 135 KB reales; otras
  fichas dicen 200 KB): una foto de factura de 1,5 MB no cabe. La alternativa (subir el archivo con
  `POST https://api.nvcf.nvidia.com/v2/nvcf/assets` y citarlo con la cabecera `NVCF-INPUT-ASSET-REFERENCES`) solo está documentada para
  Phi-4 y VILA, que hoy no están en el catálogo. **PDF: ninguna ficha revisada lo acepta**; la de Nemotron 3 Nano Omni dice que su
  API no recibe PDF sin procesar.
- **Modelos.** `GET /v1/models` (sin llave; puede variar por cuenta) lista hoy 33. Con imagen: `nvidia/nemotron-3.5-super-vl-120b-a12b`
  (acceso anticipado), `nvidia/nemotron-3-nano-omni-30b-a3b-reasoning` (solo inglés), `mistralai/mistral-large-4-1t-a52b` (más de 160
  idiomas, sin cifras de OCR), `minimaxai/minimax-m3.1-flash` y `stepfun-ai/step-5-preview`. **Faltan** el modelo pensado para facturas
  (`nvidia/nemotron-nano-12b-v2-vl`) y los Llama 3.2 Vision, Gemma 3 y Phi-4 multimodal. Un foro (2026-10-28) cuenta que 54 de 84 modelos
  daban 404 en una cuenta gratis: el catálogo cambia.
- **Esquema.** Solo la ficha de Nemotron 3.5 Super VL documenta `response_format` con `json_schema` (`name`, `strict`, `schema`) y
  `reasoning_effort` (`none`, `low` o `high`; defecto `high`); sin ejemplo con base64 ni lista de palabras clave no soportadas (no
  confirmado). Ninguna ficha del catálogo documenta `nvext` ni `guided_json`.
- **Respuesta.** `choices[0].message.content`; un modelo que razona puede terminar con `content` nulo y `finish_reason: length`.
  `finish_reason`: `stop`, `length` y, solo en Mistral Large 4 y Step-5, `content_filter`. Tokens: `usage.prompt_tokens` y
  `completion_tokens`.
- **Errores.** Documentados: 400, 401 (llave ausente o inválida), 402 (créditos insuficientes), 422 y 429. Un foro agrega 403, 504 y
  conexiones que se cuelgan, y un 429 sin `Retry-After`. 503, no confirmado. Los cuerpos no están documentados (en el foro:
  `{"status": 401, "title": "Unauthorized", "detail": "Authentication failed"}`).
- **Plan y términos.** El personal de NVIDIA dijo en 2025-09 que ya no hay créditos (una ficha de 2026-10 aún documenta el 402); los
  límites por modelo no se publican (la comunidad habla de unos 40 pedidos por minuto); producción exige licencia NVIDIA AI
  Enterprise. **Los términos de la prueba (versión 2025-09-19) prohíben usarla en producción, prohíben mandar datos personales,
  financieros o gubernamentales, dejan que NVIDIA use el contenido para mejorar sus productos y modelos (otra cláusula dice lo
  contrario) y le permiten cambiar o cortar el servicio.**
- **Conclusión: el catálogo gratuito de NVIDIA no entra a una cadena abierta a clientes** (términos, 180 KB, sin PDF, catálogo
  inestable). NVIDIA sí puede entrar con un endpoint propio o con licencia (un NIM, configurado con `IA_NVIDIA_URL`) o a través de
  otro proveedor que sirva sus modelos con contrato de pago (con el nombre de ese proveedor, no `nvidia`). Para medir modelos con
  facturas de prueba, el catálogo sí sirve.

**Otros compatibles con OpenAI** (por si más adelante se quieren): OpenRouter, Groq y Together aceptan `chat/completions` con
`image_url` (OpenRouter ya documenta `/api/v1/responses` en su guía de imágenes); Mistral usa el mismo formato sin declararse
compatible (10 MB y 8 imágenes por pedido). Cada uno se confirma al agregarlo.

### Lo que esa lectura cambió del diseño

1. **Gemini lleva adaptador propio**, no el compatible: su punto compatible con OpenAI está en beta y no documenta ni el PDF ni el
   esquema JSON. Su esquema pide traducir `anyOf [X, null]` a `type: [X, "null"]`.
2. **NVIDIA no trae URL integrada.** Un `IA_NVIDIA_URL` (o el de otro proveedor) es obligatorio: así nadie manda facturas al catálogo de
   prueba por haber puesto un nombre. Solo `openai` trae la suya.
3. **Las llaves de plan gratis no van en una cadena abierta a clientes** (ver «Regla de apertura» en Privacidad).
4. **Los modelos que razonan gastan el tope de salida pensando** (OpenAI `gpt-6.x`, Gemini 3.x y 4, algunos de NVIDIA): un modelo que
   se queda sin tokens termina con la respuesta vacía. Cada adaptador apaga o reduce el razonamiento donde el proveedor lo permite,
   deja margen en el tope de salida, y una respuesta cortada sin texto cuenta como intento fallido (pasa al siguiente).
5. **Cada adaptador pide que el proveedor no guarde el pedido** donde el parámetro existe (`store: false` en OpenAI y en Gemini).
6. **Un 400 no siempre es culpa del pedido:** Gemini contesta 400 a una llave inválida. Por eso avanza todo HTTP que no sea 2xx.
7. **Los identificadores de modelo caducan rápido** (OpenAI retira `gpt-4o` y `gpt-4.1` el 2027-01-14; Gemini cierra
   `gemini-3.1-flash-lite` el 2027-05-07; el catálogo de NVIDIA cambia). Sin modelo por defecto y con el aviso en la bitácora de cuál
   respondió: si el primero de la cadena muere, se ve.
8. **Dos riesgos de formato vivo:** OpenAI recomienda Responses sobre Chat Completions (sigue soportada, sin aviso de retiro) y Google
   marca `generateContent` como «legacy» (soportada, sin fecha de retiro). Ambos se cambian dentro de un solo adaptador.

El esquema que manda es el nuestro; cada adaptador lo traduce al dialecto de su proveedor. Si un proveedor no puede imponer un
esquema, se le pide el JSON en las instrucciones (la regla 10 de `LecturaFactura::instrucciones`, «Responde solo con el JSON del
esquema», ya lo dice) y lo valida nuestro código; un JSON ilegible hace fallar el intento y pasa al siguiente.

## Privacidad

- **Cada proveedor de la cadena recibe las facturas.** La guía de operación los lista con su política de datos.
- **Cerrado por defecto.** Solo se usan los proveedores nombrados en `IA_PROVEEDORES`: uno con llaves puestas pero fuera de la lista no
  se usa (y uno de la lista al que le falta algo se salta, ver la regla 1).
- **Con la cadena, una factura puede viajar a un segundo proveedor** si el primero falla. Quien ponga una cadena larga está aceptando a
  todos los de la lista.
- **Planes gratuitos.** El plan gratis de Gemini y la prueba del catálogo de NVIDIA usan lo que se les manda para mejorar sus
  productos, y sus términos prohíben mandarles información personal o confidencial (NVIDIA también prohíbe la producción). OpenAI y
  Anthropic no entrenan con los datos de su API salvo que se acepte, y guardan registros unos 30 días.
- **Regla de apertura.** Una llave de plan gratis o de prueba **solo se usa** con `IA_LECTURA_EMPRESAS` limitado a la empresa de pruebas
  (Demo Fiscalo) y con facturas de prueba. Antes de abrir la función a clientes, toda llave de la cadena es de pago (o de contrato) y
  se confirma en la guía de operación. El código no puede saber si una llave es gratis: esta regla es del operador, y la guía y
  `.env.example` la repiten.
- **El aviso en pantalla** deja de nombrar a Anthropic (ver «El front»). La decisión de abrir la función a más empresas sigue siendo
  del usuario e incluye aceptar cada proveedor.

## El front

Un solo cambio de comportamiento: `LecturaFacturaPanel.tsx` dice hoy «Para leerla, la imagen se envía a un servicio de inteligencia
artificial (Anthropic). FiscalPoint no la guarda.», que dejaría de ser verdad. Pasa a «Para leerla, la imagen se envía a un servicio
de inteligencia artificial de un tercero. FiscalPoint no la guarda.» (genérico; los nombres quedan en la política de privacidad).
Ese texto lo fija una prueba (`scripts/test-lectura-factura-pantalla.ts`, «el aviso de privacidad, tal cual») y lo repite la guía del
front (`docs/gastos-module.md`, dos veces), así que el cambio son esos tres archivos. **Ese front se despliega (Vercel, con el push)
ANTES de encender cualquier proveedor que no sea Anthropic.** El resto del front no cambia: sigue leyendo la bandera
`lectura_factura_foto` y hablando con la misma ruta.

Alternativa descartada para v1: que `/api/branding` mande la lista de proveedores y el aviso los nombre. Es más transparente y tiene más
piezas; si el usuario la prefiere, se suma después.

## Calidad: lo que no se negocia

- Un par (proveedor, modelo) **no entra a la cadena en producción** sin pasar la prueba del spec original: unas 20 facturas reales,
  ningún dato aceptado (válido y con confianza alta o media) está mal. Es una regla del operador (la guía y `.env.example` la repiten),
  no un freno en el código. La herramienta `tools/probar_lectura_factura.php` gana `--proveedor=` y `--modelo=`, y
  `--tarifa-entrada=` / `--tarifa-salida=` (USD por millón) para los modelos que no estén en su tabla, y muestra cuánto tardó cada
  lectura: de ahí sale la calibración del tiempo de cada proveedor.
- La validación en código sigue siendo la última palabra, pero no reemplaza la medición: un modelo flojo puesto primero sin medir baja
  la calidad aunque la validación atrape parte de los errores.
- El orden de la cadena se decide con lo medido: primero la calidad, y entre los que empatan, el precio.
- Idea para v2, fuera de esta entrega: leer con dos proveedores y comparar; si coinciden hay más seguridad y si discrepan queda
  «escríbelo tú». Cuesta el doble.

## Bitácora y contador

- `LECTURA_FOTO` anota además `proveedor`, `modelo`, el número del intento que respondió y los intentos fallidos antes de él
  (proveedor, modelo, HTTP, tipo; sin mensajes que puedan traer datos). `uso_anthropic` pasa a llamarse `uso`.
- `ia_lectura_uso` **no cambia** (sin migración): sigue contando lecturas y tokens. Cada proveedor cobra distinto, así que los tokens
  son informativos y el tope sigue siendo de lecturas.

## Compatibilidad y despliegue

- **Sin `IA_PROVEEDORES` todo funciona como hoy**: subir el código nuevo no cambia nada hasta que el usuario edite el `.env`.
- Orden: (1) el front con el aviso genérico (Vercel); (2) el API, a mano; (3) en el `.env`, en una sola edición, `IA_PROVEEDORES`, las
  llaves, los modelos y, mientras dure el piloto, `IA_LECTURA_EMPRESAS`.
- Reversa: quitar `IA_PROVEEDORES` (vuelve a Anthropic solo) o quitar las llaves (la función se apaga).

## Metas, no metas y lo que sería un fracaso

- **Metas.** (1) Poder poner Gemini, OpenAI u otro compatible (NVIDIA con un endpoint propio o de pago) en una cadena ordenada en el
  `.env`, sin tocar código para agregar un proveedor compatible con OpenAI. (2) Que un fallo de un proveedor no apague la función
  mientras haya otro. (3) Que lo que hoy funciona con Anthropic siga igual. (4) Que se vea en el log qué proveedor leyó y qué
  intentos fallaron.
- **No metas (v1).** Elegir proveedor por empresa; enrutar solo por costo o calidad; leer con dos proveedores a la vez; streaming;
  SDKs o Composer (siguen cURL a pelo); cuentas de servicio u OAuth (Vertex AI de Google, Azure OpenAI con Entra ID): solo llave de
  API; cambiar el contrato de `POST /api/gastos/leer-factura`.
- **Anti-metas.** Usar un proveedor que el usuario no nombró. Que un modelo más flojo, puesto primero sin medirlo, deje pasar datos mal
  leídos. Un fallo escondido: cada intento queda en el log. Una llave en el repo, en un log o en una respuesta. Facturas de empresas
  reales en un plan gratuito que entrena con ellas. El aviso de privacidad nombrando a un proveedor que no es.

## Decisiones mías (y por qué)

1. **Dos niveles: proveedores y, dentro de cada uno, sus llaves.** El bucle de llaves queda dentro del adaptador, como hoy; la cadena
   solo opera por proveedor. Así, sin `IA_PROVEEDORES` y con varias llaves de Anthropic todo funciona exactamente como hoy (las 84
   pruebas de `AnthropicClient` siguen valiendo), con el presupuesto completo para esa única «cadena de un proveedor».
2. **Todo HTTP que no sea 2xx avanza (de llave, y si no quedan llaves, de proveedor), también un 400:** un 400 puede ser algo que solo
   ese proveedor no acepta (un PDF, un tamaño) y Gemini lo usa para una llave inválida.
3. **Un 2xx inutilizable salta de proveedor, no de llave; «no es un comprobante» no salta.** Lo primero es un fallo del lector (otra
   llave del mismo proveedor daría casi seguro lo mismo); lo segundo es la lectura.
4. **Un cupo por lectura**, sin importar los proveedores probados: el tope mide lo que la persona hizo, no lo que hizo la cadena.
5. **Sin modelo por defecto para los proveedores nuevos:** los identificadores cambian y no se pueden comprobar sin una llave.
   Anthropic conserva `claude-opus-5-5`.
6. **El nombre decide el adaptador** (`anthropic`, `gemini`, y todo lo demás compatible con OpenAI): agregar un proveedor compatible es
   configuración, no código.
7. **PDF:** se salta el proveedor que no lo lee y, si no queda ninguno, 422 antes de reservar cupo.
8. **502 si algún proveedor contestó con un 2xx inutilizable; 503 si ninguno dio un 2xx:** así la persona sabe si probar con otra
   foto o registrar a mano, y una llave muerta no le gasta el cupo.
9. **Aviso de privacidad genérico en el front**, no dinámico: siempre es verdad y no cambia con la cadena.
10. **Un proveedor con llaves pero fuera de `IA_PROVEEDORES` no se usa:** nada se enciende por tener una llave puesta.
11. **`IA_LECTURA_ESFUERZO` e `IA_LECTURA_FALLBACKS` siguen siendo solo de Anthropic** y conservan sus nombres.
12. **Cada proveedor, a lo sumo el 60 % del tiempo que queda** (salvo el último): sin esto un proveedor colgado se come el
    presupuesto y la cadena no llega a respaldar nada. Es por proveedor y no por llave, para que una sola cadena de Anthropic siga
    teniendo todo el presupuesto, como hoy.
13. **Sin migración:** la tabla de uso no necesita saber el proveedor; la bitácora sí.
14. **Gemini con adaptador propio**, no por su punto compatible con OpenAI (en beta, sin PDF ni esquema documentados).
15. **Solo `openai` trae dirección integrada.** NVIDIA y los demás compatibles la llevan en el `.env`: así nadie manda facturas al
    catálogo de prueba de NVIDIA por poner un nombre, y los términos de ese catálogo no permiten producción ni datos financieros.
16. **El adaptador compatible habla Chat Completions**, no Responses: es el formato que copian los demás.
17. **La «regla de apertura» la cumple el operador, no el código:** el sistema no puede saber si una llave es de plan gratis.
18. **No se mandan parámetros de muestreo** (`temperature`, `top_p`, `top_k`) a ningún proveedor: los modelos nuevos los ignoran o
    los rechazarán.
19. **El razonamiento se baja al mínimo donde el proveedor lo permite**, y el tope de tokens de salida deja margen para lo que
    razone de todos modos.
20. **«Ningún par entra sin medirse» es una regla del operador, no un freno en el código:** un freno obligaría a versionar una lista
    de pares medidos y contradice «agregar un proveedor es solo configuración». Lo que sí hace el código es anotar en la bitácora
    qué proveedor y modelo leyó cada factura.
21. **Lo específico de NVIDIA no se construye sin un modelo y un endpoint concretos** (el rol `system` que algunos modelos no aceptan,
    el tope de 180 KB, la respuesta 202). El adaptador compatible manda siempre `stream: false` y trata un 202 sin resultado como
    intento fallido.
22. **El 60 % por proveedor es una constante del código**, no una variable del `.env`, hasta que las latencias medidas pidan otra
    cosa.

## Qué queda al constructor

- La forma exacta de cada pedido y de cada respuesta: se lee de la documentación oficial de cada proveedor al construir y se fija en
  las pruebas (sin llaves no se puede comprobar en vivo).
- Nombres de clases y archivos; si `AnthropicClient` se queda como motor del adaptador de Anthropic (lo preferible: sus 84 pruebas
  siguen valiendo) o se generaliza.
- El reparto fino del tiempo dentro de un proveedor con varias llaves (hoy lo hace `AnthropicClient`); la tabla de tarifas de la
  herramienta de prueba.
- La guía de operación (`docs/integrations/ia-anthropic.md`) pasa a hablar de proveedores; si cambia de nombre, se enlaza bien.

## Lo que solo el usuario puede decir

- **Con qué proveedor empieza y si tiene una llave de pago** (el diseño no cambia, pero la etapa 2 se construye y se mide con ese). Si
  quiere NVIDIA: si tiene un endpoint concreto (un NIM propio o con licencia, o un proveedor de pago que sirva sus modelos) y cuál
  modelo; sin eso, NVIDIA queda solo como configuración posible y no se construye nada específico suyo (decisión 21).

## Cómo se verifica

- **Cada adaptador, con transporte falso:** el pedido exacto que sale (según su documentación), y la respuesta normal, cortada,
  rechazada o bloqueada, cada familia de error HTTP, un cuerpo que no es JSON, y que la llave nunca aparece en un mensaje.
- **La cadena:** el orden; qué avanza (de llave y de proveedor) y qué no; un PDF con proveedores mixtos; el presupuesto de tiempo, con
  un solo proveedor y con varios; que todos fallen (503 si ninguno dio un 2xx, 502 si alguno sí y no se pudo usar); que una lectura
  exitosa gaste un solo cupo; y que **un solo proveedor con varias llaves de Anthropic se comporte igual que hoy** (mismas 84
  pruebas de `AnthropicClient`, más una de la cadena con ese caso).
- **La configuración:** sin `IA_PROVEEDORES` es igual a hoy; nombres desconocidos, repetidos, sin llaves o sin modelo; un proveedor con
  llaves fuera de la lista no se usa.
- **Regresión:** las suites de hoy siguen en verde (solo cambian las que fijan `uso_anthropic` o la forma interna del pedido).
- **La herramienta de prueba:** `--proveedor`, `--modelo` y las tarifas.
- **En vivo:** solo con llaves del usuario y su visto bueno, un proveedor a la vez, con unas 20 facturas; después en Demo Fiscalo.
  Yo no hago llamadas reales.

## Entrega por etapas

1. **La base:** la interfaz, la cadena, Anthropic como primer adaptador (mismo comportamiento) y el aviso genérico del front. Todo lo
   de hoy sigue en verde.
2. **El adaptador del primer proveedor del usuario** (ver «Lo que solo el usuario puede decir»), **con la herramienta de prueba**
   (`--proveedor`, `--modelo`, tarifas, tiempo por lectura): sin ella no se puede medir, y sin medir no entra a la cadena.
3. **Los demás adaptadores.**
4. **La guía de operación** (proveedores, privacidad, el orden de despliegue).

Cada etapa se puede subir sola.

## Límites conocidos

- La calidad cambia por modelo y por proveedor; solo se sabe midiendo.
- El tope cuenta lecturas, no dinero: cada proveedor cobra distinto y un intento fallido pudo haberse cobrado sin que lo sepamos.
- Los planes gratuitos tienen límites bajos que no siempre se publican (Gemini: solo en su panel; NVIDIA: unos 40 pedidos por minuto,
  según la comunidad) y que cambian sin aviso: sirven para medir, no para producción.
- El PDF no lo lee cualquier modelo.
- No hay consenso entre proveedores (v2).
- Los identificadores de modelo cambian: la lista del `.env` hay que revisarla de vez en cuando.
- Una cadena larga puede tardar todo el presupuesto antes de rendirse.
- El 60 % por proveedor se fijó sin latencias medidas: un modelo lento puesto primero puede cortarse y cobrarse sin dar resultado.
