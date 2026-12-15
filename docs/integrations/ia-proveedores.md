# IA para leer facturas por foto: proveedores y cadena

> **Estado (2026-12-13):** construida y probada con pruebas automáticas (sin red y sin una sola llamada real a ningún proveedor).
> Falta subirla al servidor, poner las llaves, **medir cada proveedor con facturas reales** y probar en Demo Fiscalo: ver
> [Desplegar](#desplegar-orden). Diseño y decisiones: [lectura-factura-foto](../specs/lectura-factura-foto.md) (la lectura, sus
> reglas y su validación) y [ia-varios-proveedores](../specs/ia-varios-proveedores.md) (la cadena de proveedores).
>
> El perfil «gasto» (2026-12-14, [lectura-factura-gastos](../specs/lectura-factura-gastos.md)) está construido y probado igual: con
> pruebas automáticas y sin una llamada real; se mide con `--perfil=gasto`.

## Qué hace

En el formulario de compra la persona sube la **foto o el PDF** de la factura de un proveedor. La API se la manda a un
**proveedor de IA**, **valida** lo que leyó (RNC, e-NCF, fecha, montos y que el subtotal cuadre) y devuelve cada dato con su
confianza para que el formulario lo rellene. **No guarda nada y no registra la compra**: la persona revisa y registra como
siempre. Ruta: `POST /api/gastos/leer-factura` (contrato y respuestas en
[modules/gastos.md](../modules/gastos.md#lectura-de-factura-por-foto-ia)).

La misma lectura sirve a **dos formularios**, con el campo `perfil` de la ruta: **`compra`** (por defecto: la factura de un
proveedor, con NCF y fecha) y **`gasto`** (el ticket, recibo o factura de «Registrar gasto», sin NCF ni fecha obligatorios).
Todo lo de esta guía vale para los dos: la cadena, las llaves, el piloto y el tope del mes (**un solo cupo**: una lectura de cada
perfil son dos lecturas). Solo cambian lo que se le pide al modelo y tres textos de error. Diseño:
[lectura-factura-gastos](../specs/lectura-factura-gastos.md).

Los proveedores forman una **cadena ordenada** que se escribe en el `.env` (`IA_PROVEEDORES`): se prueba el primero y, si
falla, el siguiente. Hay tres adaptadores:

| Adaptador | Para qué proveedores | Su dirección |
|---|---|---|
| `anthropic` | Anthropic (Claude) | integrada |
| `gemini` | Google Gemini (API de Google AI Studio, no Vertex AI) | integrada |
| compatible con OpenAI | OpenAI y cualquiera que copie su `chat/completions` (Groq, OpenRouter, Together, Mistral, un NIM de NVIDIA…) | solo `openai` la trae; los demás llevan `IA_<NOMBRE>_URL` |

El **nombre** del proveedor decide el adaptador: `anthropic` y `gemini` tienen el suyo y cualquier otro nombre usa el
compatible con OpenAI. Agregar un proveedor compatible es solo configuración, no código.

Cada lectura **la paga la plataforma** (las cuentas con los proveedores de quien opera el servidor), no la empresa. Por eso hay
un tope mensual por empresa y un piloto por lista de empresas.

## La cadena de proveedores

Sin tocar nada rige lo de antes: **sin `IA_PROVEEDORES` (ausente o vacía) la cadena es `anthropic` solo**, con sus llaves de
siempre. Subir el código nuevo no cambia nada hasta que alguien edita el `.env`. Las reglas (el diseño completo está en
[ia-varios-proveedores](../specs/ia-varios-proveedores.md#la-cadena-reglas)):

1. **Dos niveles.** Primero los proveedores, en el orden de `IA_PROVEEDORES`; dentro de cada uno, sus llaves en orden. Cada
   proveedor usa su modelo. Los nombres se comparan sin espacios ni mayúsculas y solo valen con letras, números y guion bajo
   (el nombre arma el de las variables, `IA_<NOMBRE>_*`; `lectura` está reservado porque `IA_LECTURA_*` ya son las reglas de la
   lectura); un nombre repetido cuenta una vez, y una llave repetida dentro de un proveedor también. Un proveedor de la lista al que le falta algo (llaves, modelo, o la dirección si es compatible y no es
   `openai`) **no entra**: queda omitido, se anota en el log (`[ia] proveedor "x" omitido: …`) y la cadena sigue sin él. Si no queda
   ninguno y `IA_PROVEEDORES` está escrita, la función queda **apagada** (el botón desaparece y la ruta contesta 503) y el log lo
   dice (`[ia] la lectura de facturas por foto está apagada: …`) cada vez que alguien pide `GET /api/branding` o
   `POST /api/gastos/leer-factura`; sin `IA_PROVEEDORES` no dice nada: es la función sin configurar.
2. **Pasa al siguiente proveedor** (el proveedor no sirvió) si ninguna de sus llaves dio una respuesta (no hubo respuesta, o
   llave mala, sin saldo o cuota, límite de uso, sobrecarga, o un 400 porque ese proveedor no acepta algo del pedido), o si dio
   un 2xx que no se puede usar: sin texto, JSON ilegible, cortado por el tope de tokens, rechazo o bloqueo del modelo. Ante un
   2xx inutilizable **no se prueba otra llave del mismo proveedor**: es el mismo modelo y casi seguro el mismo resultado.
3. **No pasa al siguiente proveedor** una respuesta que sí se puede leer, aunque diga «no es un comprobante fiscal» o traiga
   campos inválidos o sin seguridad: eso es el resultado de la lectura, no un fallo del proveedor. Probar otro gastaría otra
   llamada y mandaría la factura a otro tercero.
4. **PDF.** Cada adaptador sabe si su modelo lee PDF. Con un PDF se saltan, sin gastar nada, los proveedores que no lo leen; si
   no queda ninguno, **422** con «Por ahora solo se leen fotos (JPG, PNG o WebP). Sube una foto de la factura.», **antes de
   reservar** cupo y sin fila en la bitácora.
5. **Tiempo.** El presupuesto total es el de siempre: hasta **45 segundos** para todos los proveedores y sus llaves juntos
   (menos, si el PHP del servidor corta antes: `max_execution_time` menos 10). Para que un proveedor lento no se coma todo el
   tiempo, cada proveedor (no cada llave) recibe a lo sumo el **60 %** de lo que queda, y sus llaves se reparten ese tiempo; el
   último proveedor posible recibe todo lo que quede, y no se empieza uno nuevo con menos de **3 segundos**. Con un solo
   proveedor (lo de antes) recibe todo el presupuesto. El 60 % es una cifra de partida, fija en el código: nunca hubo una llamada
   real, así que se calibra con lo que mida la herramienta de prueba. Un modelo lento puesto antes que otro puede cortarse y
   cobrarse sin dar resultado: otra razón para medir antes de ordenar.
6. **Cupo y tokens.** Una lectura gasta **un solo cupo**, hayan sido uno o cinco los proveedores probados. Los tokens que se
   suman a la tabla son los del proveedor que respondió, y cada proveedor cobra distinto: son **informativos**; el tope cuenta
   lecturas, no dinero.
7. **Lo que ve la persona.** Si ningún proveedor sirvió: **502** «No pude leer este documento…» si algún proveedor contestó con
   un 2xx aunque no se pudiera usar (el costo ya se pagó: el cupo queda gastado), y **503** «La lectura por foto no está
   disponible ahora. Registra la compra a mano.» si ninguno dio una respuesta (una llave muerta o un proveedor caído no le
   gastan el cupo a la persona: **se devuelve**). El detalle de cada intento va al `error_log` y, solo con códigos, a la
   bitácora; nunca una llave, ni el archivo, ni lo que leyó el modelo.

## Llaves de la API

- **Anthropic:** `ANTHROPIC_API_KEYS` en el `.env` **del servidor**: **una o varias** llaves separadas por coma, en orden de
  prioridad. `ANTHROPIC_API_KEY` (en singular) también se lee y su llave va primero.
- **Los demás proveedores:** `IA_<NOMBRE>_LLAVES` (`IA_OPENAI_LLAVES`, `IA_GEMINI_LLAVES`…), con el mismo formato.
- Dentro de un proveedor, cada llamada usa la primera llave; si no sirve (revocada o mal escrita, sin saldo, límite de uso o de
  gasto, servicio caído, sin respuesta) **pasa a la siguiente**, y así hasta la última. La llamada siguiente vuelve a empezar por
  la primera. Con Anthropic cuenta como respuesta un 2xx con un JSON; con los demás, **solo un HTTP 200 con un objeto JSON**:
  cualquier otra cosa (un 400, y también un 202, que algunos servicios devuelven al aceptar el pedido sin entregar el resultado)
  es un fallo de esa llave y se pasa a la siguiente.
- Hay **45 segundos** para todo (ver la regla de tiempo).
- El `error_log` dice cuál llave falló y por qué, **solo con su terminación**; nunca la llave entera.
- **Son secretos**: van únicamente en el `.env` del servidor. El repositorio es público: `.env.example` lleva el formato sin
  llaves reales, y la suite `tools/test_lectura_factura_cableado.php` falla si algo con forma de llave de Anthropic, de OpenAI
  o de Google entra al repositorio. Una llave **nunca va en una dirección (URL)**: cada adaptador la manda en una cabecera.

## Las variables

Todas son opcionales (en `.env.example` están comentadas): sin tocar nada rigen los valores por defecto. **Cada comentario va en
su propia línea**: `loadEnv` no corta los comentarios al final de una línea.

| Variable | Por defecto | Qué hace |
|---|---|---|
| `IA_PROVEEDORES` | vacía = `anthropic` solo | La cadena, en orden, separada por comas: `anthropic,openai,gemini`. Solo se usan los nombres de esta lista: un proveedor con llaves puestas pero fuera de ella no se toca. |
| `ANTHROPIC_API_KEYS` | — | Las llaves de Anthropic, en orden de prioridad (`ANTHROPIC_API_KEY`, en singular, también se lee y va primero). |
| `IA_<NOMBRE>_LLAVES` | — | Las llaves de ese proveedor, en orden (`<NOMBRE>` en mayúsculas: `OPENAI`, `GEMINI`, `GROQ`…). |
| `IA_<NOMBRE>_MODELO` | — (**sin defecto**) | El modelo de ese proveedor. Los identificadores de modelo cambian y no se pueden comprobar sin una llave: no hay modelo por defecto, ni en el código ni en `.env.example`. |
| `IA_<NOMBRE>_URL` | — | La dirección de `chat/completions`. **Obligatoria** en todo proveedor compatible con OpenAI **menos `openai`**, que ya la trae integrada (`IA_OPENAI_URL` solo para un proxy propio). Va por `https` (`http` solo hacia `localhost`). `anthropic` y `gemini` no la llevan. |
| `IA_<NOMBRE>_PDF` | según el adaptador | `si` o `no`: si el modelo lee PDF. Ausente: `anthropic`, `gemini` y `openai` leen PDF; todos los demás (un nombre que no sea de esos tres) no. |
| `IA_LECTURAS_MES_MAX` | `100` | Tope de lecturas por **empresa y mes** (mes de la República Dominicana). `0` apaga la función para todas. |
| `IA_LECTURA_EMPRESAS` | vacía = **todas** | Piloto: ids de empresa (`master.tenants.id`) separados por coma. `5` = solo Demo Fiscalo; `1,5` = Gratex y Demo Fiscalo. Un texto sin ningún id válido (por ejemplo `0`) = ninguna. |
| `IA_LECTURA_MODELO` | `claude-opus-5-5` | Modelo de Claude. **Solo Anthropic.** Se puede comparar con la herramienta de prueba antes de cambiarlo. |
| `IA_LECTURA_ESFUERZO` | `medium` | Esfuerzo de razonamiento de Claude: `low`, `medium`, `high`, `xhigh` o `max`. **Solo Anthropic.** |
| `IA_LECTURA_FALLBACKS` | encendido | Si el modelo rehúsa una lectura, Anthropic prueba otro modelo por su cuenta. `0`, `false`, `no` u `off` lo apaga. **Solo Anthropic.** |

Ejemplo (los `<...>` son marcadores: ahí van los valores reales, en el `.env` del servidor y nunca en el repositorio):

```
# La cadena, en orden (el orden real sale de la medición).
IA_PROVEEDORES=anthropic,openai,gemini

ANTHROPIC_API_KEYS=<llave1>,<llave2>

IA_OPENAI_LLAVES=<llave1>
IA_OPENAI_MODELO=<identificador del modelo>

IA_GEMINI_LLAVES=<llave1>
IA_GEMINI_MODELO=<identificador del modelo>

# Un compatible con OpenAI que no sea openai lleva además su dirección (y PDF si su modelo lo lee):
# IA_GROQ_LLAVES=<llave1>
# IA_GROQ_MODELO=<identificador del modelo>
# IA_GROQ_URL=https://<su-host>/<su-ruta>/chat/completions
# IA_GROQ_PDF=no

# Mientras dure el piloto, solo la empresa de pruebas (ver Privacidad y Desplegar):
IA_LECTURA_EMPRESAS=5
```

## El tope del mes y el contador

La tabla **`ia_lectura_uso`** (base **master**, migración master `026_ia_lectura_uso.sql`) guarda una fila por empresa y mes
(`YYYY-MM` en hora de RD) con `usadas`, `tokens_entrada` y `tokens_salida`. **No distingue proveedores**: la cadena no necesitó
una migración nueva.

- Al empezar una lectura se **reserva** un cupo con un `UPDATE` condicional (`usadas < tope`): dos lecturas a la vez no pasan
  del tope. Sin cupo: **429**.
- Si algún proveedor **respondió** (un 2xx) la lectura **queda consumida** y se suman los tokens del que respondió, **diga lo
  que diga el modelo** (por ejemplo «esto no es una factura»): el costo ya se pagó.
- Si **ningún proveedor respondió**, o algo falló antes de confirmar, el cupo **se devuelve**. Si el script muere a medias
  (error fatal, tiempo agotado), una función de cierre lo devuelve (ante la duda se favorece a la persona).
- **Límite conocido: una lectura que se agota.** Si la petición a un proveedor **no responde en el tiempo permitido**, el cupo
  se devuelve como en cualquier otra falta de respuesta, pero ese proveedor pudo haber procesado (y cobrado) la lectura. El
  contador de esta tabla puede quedar por **debajo** del consumo real: no distingue «la petición nunca llegó» de «llegó y no
  contestó a tiempo». Esta ruta no tiene un limitador de peticiones propio: lo acotan el piloto (una sola empresa), el tope de
  45 s por lectura y que la pantalla manda una lectura a la vez. Durante el piloto, **compara el contador con el uso y el costo
  de la consola de cada proveedor**; si se separan, la diferencia son estas lecturas.
- **Sin la tabla** (migración sin correr) o con la base master sin responder, la función queda **apagada** (503) y el
  `error_log` lo dice una sola vez por petición: no se lee sin contador.

### Consultar el uso y el costo

En el master. El contador cuenta lecturas y tokens, pero **no sabe qué proveedor respondió**, y cada proveedor cobra distinto:
los tokens son **informativos**. La estimación de costo de abajo usa las tarifas de Claude Opus 5.5 (4 USD por millón de tokens
de entrada y 20 de salida, a 2026-12; Sonnet 5.5: 2 y 10; Haiku 5.5: 0,10 y 0,50) y **solo vale si respondió Anthropic**.
Verifícalas en la consola de Anthropic.

```sql
SELECT u.periodo, u.tenant_id AS empresa, t.nombre, u.usadas, u.tokens_entrada, u.tokens_salida,
       ROUND(u.tokens_entrada / 1000000 * 4 + u.tokens_salida / 1000000 * 20, 4) AS costo_usd
FROM ia_lectura_uso u LEFT JOIN tenants t ON t.id = u.tenant_id
ORDER BY u.periodo DESC, u.usadas DESC;
```

Para saber **cuántas lecturas hizo cada proveedor** (la bitácora sí lo anota), cuéntalas en `audit_logs` (en producción vive en
el master). La consulta lee el `proveedor` de primer nivel de `new_values`, que es el que respondió (si ninguno sirvió, el último
que se probó): buscar el nombre con `LIKE` sobre el texto contaría también a los de `fallidos`, que son los que fallaron antes, y
daría de más justo cuando la cadena hace respaldo. Necesita las funciones JSON (MySQL 5.7 o MariaDB 10.2 en adelante; si el
servidor contesta que `JSON_EXTRACT` no existe, no sirve en él) y **no se corrió contra la base real**. `leidas` son las que
salieron bien; un `proveedor` `NULL` es una lectura que falló por dentro antes de llegar a uno (`ERROR_INTERNO`).

```sql
SELECT DATE_FORMAT(created_at, '%Y-%m') AS mes,
       JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.proveedor')) AS proveedor,
       COUNT(*) AS lecturas, SUM(success = 1) AS leidas, SUM(success = 0) AS fallidas
FROM audit_logs
WHERE module = 'gastos' AND action = 'LECTURA_FOTO' AND JSON_VALID(new_values)
GROUP BY mes, proveedor ORDER BY mes DESC, lecturas DESC;
```

Todavía **no hay cifras reales** de tokens por factura: se miden con la herramienta de prueba (abajo) antes de abrir la
función.

## Apagar la función

Tres formas, de la más drástica a la más fina. En las tres, `GET /api/branding` devuelve `lectura_factura_foto: false` y el
front no ofrece el botón en la siguiente carga:

1. **Quitar las llaves de todos los proveedores de la cadena** (`ANTHROPIC_API_KEYS`, `IA_<NOMBRE>_LLAVES`…): apaga todo y la
   ruta responde 503. Quitar solo las de uno saca a ese de la cadena y los demás siguen.
2. **`IA_LECTURAS_MES_MAX=0`**: el tope en cero. La ruta responde 503.
3. **Un piloto sin empresas**: `IA_LECTURA_EMPRESAS=0` (un texto sin ningún id válido). La ruta responde 403.

> **Ojo: vaciar `IA_LECTURA_EMPRESAS` no apaga: la abre a todas las empresas.** Vacía significa «sin piloto».

> **Quitar `IA_PROVEEDORES` tampoco apaga:** vuelve a la cadena de Anthropic solo, con sus llaves de siempre si las tiene.

## Privacidad

- La foto vive en la **memoria de la petición**: no se guarda en disco, ni en la base, ni en la bitácora, ni en el `error_log`
  (nada de base64 ni de texto leído). Las pruebas lo comprueban con marcas puestas dentro del archivo.
- **Sí se envía a un tercero**, el proveedor de IA que la lee, y **cada proveedor de la cadena la recibe si le toca**: con la
  cadena, una factura puede viajar a un **segundo proveedor** si el primero falla. Quien ponga una cadena larga está aceptando
  a todos los de la lista. El front lo avisa junto al botón sin nombrar a ninguno («Para leerla, la imagen se envía a un
  servicio de inteligencia artificial de un tercero. FiscalPoint no la guarda.»); los nombres quedan en la política de
  privacidad del producto, y el texto de esa política y la decisión de aceptar a cada proveedor son de quien decide el producto.
- **Cerrado por defecto:** solo se usan los proveedores nombrados en `IA_PROVEEDORES`. Uno con llaves puestas pero **fuera de
  `IA_PROVEEDORES`** no se usa, y uno de la lista al que le falta algo se salta (queda en el log).
- La respuesta solo lleva el contrato (campos, cuadre, avisos y uso): lo que el modelo escriba fuera de él, o el texto hostil
  que venga dentro de una imagen, no llega al front ni cambia las reglas.

### Qué recibe cada proveedor

Lo que sigue sale de las páginas oficiales de cada proveedor, **leídas el 2026-12-12 y el 2026-12-13 con un resumidor
automático** (no es su texto literal): sirve para decidir, no reemplaza leer el contrato. **Antes de abrir la función a
clientes, quien decide el producto lee y acepta las condiciones de cada proveedor de su cadena.**

| Proveedor | Qué pasa con lo que se le manda |
|---|---|
| **Anthropic** | De pago (API). No entrena con los datos de la API salvo que se acepte y guarda registros unos 30 días: es la lectura del diseño, **a confirmar en las condiciones de Anthropic** antes de abrir la función. |
| **OpenAI** | De pago (API). No entrena con los datos de la API salvo que se acepte; guarda registros de abuso hasta 30 días; el adaptador manda `store: false`. Retención cero solo con aprobación de ventas; hay acuerdo de tratamiento de datos (DPA). Su plan gratis y sus créditos de prueba: no confirmado, no se usan. |
| **Gemini** | **Plan gratis:** Google usa lo que se manda para mejorar sus productos, puede haber revisión humana, y sus términos (2026-03-23) prohíben mandar información personal o confidencial: **no se ponen facturas reales en una llave del plan gratis.** **Plan de pago:** no se usa para mejorar los productos; el registro de abuso dura 55 días; hay acuerdo de tratamiento de datos; el adaptador manda `store: false` (los proyectos de pago nuevos guardan los pedidos por defecto). Retención cero garantizada solo en Vertex AI, que este adaptador no usa. |
| **NVIDIA** | El catálogo gratis (`build.nvidia.com`) **no entra a la cadena**: sus términos de prueba prohíben la producción y mandar datos personales, financieros o gubernamentales, dejan que NVIDIA use el contenido para mejorar sus productos y le permiten cortar el servicio; además el tope es de 180 KB, sin PDF, y el catálogo cambia. **NVIDIA solo entra con un endpoint propio o de pago** (un NIM propio o con licencia, o un proveedor de pago que sirva sus modelos, con el nombre de ese proveedor), puesto con su `IA_<NOMBRE>_URL` (`IA_NVIDIA_URL`). Para medir modelos con facturas de prueba, el catálogo sí sirve. |
| **Otro compatible con OpenAI** | Se confirma al agregarlo (OpenRouter, Groq, Together, Mistral…): un intermediario pone a un tercero más entre la factura y el modelo, con su política de datos y su margen sobre el precio. |

### Regla de apertura

**Regla de apertura.** Una llave de plan gratis o de prueba **solo se usa** con `IA_LECTURA_EMPRESAS` limitado a la empresa de
pruebas (Demo Fiscalo) y con facturas de prueba. Antes de abrir la función a clientes, toda llave de la cadena es de pago o de
contrato, y se confirma en las condiciones de su proveedor. **El código no puede saber si una llave es de plan gratis**: esta
regla es de quien opera el servidor, y esta guía y `.env.example` la repiten.

## Medir un proveedor antes de ponerlo en la cadena

`tools/probar_lectura_factura.php <archivo|carpeta> [opciones]` hace la lectura **real** con el proveedor y el modelo que
elijas, con las mismas reglas y la misma validación de la API, y muestra por factura lo leído, lo válido, los tokens, el costo
estimado y el **tiempo**. **No toca la base de datos ni el contador.** Lo corre quien tiene las llaves, en su máquina (las lee
del `.env` del repositorio o del entorno): **cada lectura gasta dinero real**, y con una llave de plan gratis **solo se miden
facturas de prueba** (la regla de apertura de [Privacidad](#privacidad)).

```
php tools/probar_lectura_factura.php C:\facturas-de-prueba --rnc-empresa=<RNC>
php tools/probar_lectura_factura.php C:\tickets-de-prueba --perfil=gasto --rnc-empresa=<RNC>
php tools/probar_lectura_factura.php C:\facturas-de-prueba --proveedor=openai --modelo=<modelo>
php tools/probar_lectura_factura.php C:\facturas-de-prueba --proveedor=gemini --modelo=<modelo> --esperado=esperado.json
php tools/probar_lectura_factura.php C:\facturas-de-prueba --proveedor=groq --modelo=<modelo> --tarifa-entrada=<USD> --tarifa-salida=<USD>
```

Opciones: `--proveedor=NOMBRE` (defecto `anthropic`; se mide aunque aún no esté en `IA_PROVEEDORES`, así se prueba **antes** de
ponerlo en la cadena; usa sus `IA_<NOMBRE>_LLAVES`, `IA_<NOMBRE>_MODELO` y, si no es `openai`, `IA_<NOMBRE>_URL`),
`--modelo=ID`, `--esfuerzo` y `--sin-fallbacks` (solo Anthropic), `--tarifa-entrada=USD` y `--tarifa-salida=USD` (USD por millón
de tokens; van juntas y valen para un modelo que no esté en la tabla de tarifas de la herramienta, o con otra tarifa),
`--rnc-empresa`, `--perfil=compra|gasto` (defecto `compra`; con `gasto` se lee un ticket con las reglas de «Registrar gasto» y
`--esperado` compara `rnc_proveedor`, `total`, `itbis`, `bien_servicio` e `itbis_impreso`), `--max=N` (freno de 30 archivos por corrida), `--esperado=ARCHIVO.json` (lo correcto de cada factura, para
contar aciertos) y `--ayuda`. Códigos de salida: 0 bien, 1 hay datos aceptados que están mal, 2 uso o archivos, 3 sin llaves o
proveedor sin configurar, 4 falló alguna lectura.

**La regla: ningún par (proveedor, modelo) entra a la cadena en producción sin pasar esta prueba**: unas 20 facturas reales de
proveedores distintos, y ningún dato aceptado (válido y con confianza alta o media) mal leído. Es una regla de quien opera, no
un freno en el código (un freno obligaría a versionar una lista de pares medidos); lo que sí hace el código es anotar en la
bitácora qué proveedor y modelo leyó cada factura.

- **El orden de la cadena sale de lo medido:** primero la calidad y, entre los que empatan, el precio. Un modelo flojo puesto
  primero sin medirlo baja la calidad aunque la validación atrape parte de los errores.
- **El perfil `gasto` se mide aparte, con tickets reales** (peajes, colmados, parqueos, recibos): le pide otra cosa al modelo y el
  mismo par puede leerlo distinto que una factura. La regla de arriba vale igual para este perfil.
- **El tiempo** de cada lectura es lo que calibra el 60 % de la regla de tiempo.
- La herramienta trae las tarifas, a 2026-12, de diez modelos (Claude, OpenAI y Gemini); para cualquier otro, o si el precio
  cambió, usa las dos opciones de tarifa. `gemini-3.8-flash` cambia de tarifa el 2027-01-01 y la herramienta no lo hace sola:
  pásale la tarifa nueva.

## Desplegar (orden)

El servidor se sube a mano y por partes (sin SSH); este orden evita ofrecer algo cuya ruta falta, y que una factura salga hacia
un proveedor con un aviso al usuario que ya no es cierto. **Sin `IA_PROVEEDORES` todo sigue como antes**: subir el código no
cambia nada hasta que se edita el `.env`.

**Antes que nada.** `gastosController.php` y `brandingController.php` llevan también el envío diferido de compras (otra
entrega, ya en el repositorio). Si sus archivos todavía no están en el servidor (`src/Utils/Gastos/GastoEnvioReglas.php`,
`src/Utils/Gastos/GastoEnvioDiferido.php`, `src/Models/gastoModel.php` y `src/Models/Reporte606Model.php`), se suben
**primero** y con las comprobaciones de [Subir a mano](../modules/gastos.md#subir-a-mano-orden-comprobación-y-reversa): con el
`gastosController.php` nuevo y sin ellos **falla registrar cualquier compra** (`GastoEnvioReglas` no existe). Volver a subir un
archivo que ya está no hace daño.

1. **El front** (Vercel, con el push del front) **primero**: su aviso de privacidad junto al botón deja de nombrar a
   Anthropic («…a un servicio de inteligencia artificial de un tercero. FiscalPoint no la guarda.»). Tiene que estar
   **antes de encender cualquier proveedor que no sea Anthropic**; con solo Anthropic no cambia nada para quien lo usa.
2. **Migración master `026_ia_lectura_uso.sql`** con `mysql.exe`, contra la base master. Revisarla con
   `tools/verificar_migraciones_master.sql`: la fila 026 debe decir `APLICADA`. La cadena **no** necesita una migración nueva.
3. **Subir los archivos de la API**: `src/Utils/Ia/AnthropicClient.php` (cambió: ahora acepta cabeceras extra),
   `LecturaFactura.php` (cambió: el perfil), `LecturaGasto.php` (nuevo: las reglas del perfil «gasto»), `IaLecturaUso.php`, `IaProveedor.php`, `IaProveedorAnthropic.php`, `IaClienteLlaves.php`,
   `IaProveedorCompatible.php`, `IaProveedorGemini.php`, `IaProveedores.php`, `LecturaFacturaCadena.php`,
   `LecturaFacturaServicio.php`, luego `src/Controllers/gastosController.php` y, **al final**,
   `src/Controllers/brandingController.php` (es el que enciende la bandera y comprueba con `is_file` que estén todos). Sin tocar
   el `.env` la función queda como antes.
4. **Medir** cada proveedor con la herramienta y unas 20 facturas reales (ver
   [Medir un proveedor](#medir-un-proveedor-antes-de-ponerlo-en-la-cadena)): ningún par entra sin pasar.
5. **Llaves, modelos y piloto en la MISMA edición del `.env`** del servidor: `IA_PROVEEDORES` con los que pasaron, sus llaves y
   modelos, **y** `IA_LECTURA_EMPRESAS=5` (solo Demo Fiscalo). **Si se guardan las llaves sin `IA_LECTURA_EMPRESAS`, la función
   queda abierta a TODAS las empresas** (vacía significa «sin piloto») y sus facturas empiezan a salir hacia esos proveedores.
   Con una llave de plan gratis el piloto es obligatorio (regla de apertura). Sin llaves la bandera es `false` y nada se ofrece.
6. **Probar en Demo Fiscalo**, desde la pantalla de compras y desde «Registrar gasto» (perfil `gasto`): que el botón aparezca (si no aparece, el `error_log` dice por qué:
   la línea `[ia] … apagada` de [Qué mirar si falla](#qué-mirar-si-falla)), la foto, la lectura, que el formulario se rellene, la
   bitácora y el `error_log`.
7. **Sumar empresas** (por ejemplo Gratex, id 1) y, mucho después, **abrir a todas** (vaciar `IA_LECTURA_EMPRESAS`): solo con
   el costo y la calidad medidos, toda llave de la cadena de pago o de contrato, y las condiciones de cada proveedor aceptadas
   por quien decide el producto.

**Reversa:** quitar `IA_PROVEEDORES` (vuelve a Anthropic solo) o apagar con una de las tres formas de
[arriba](#apagar-la-función). La tabla puede quedarse; `DROP TABLE ia_lectura_uso;` solo si se desiste del todo (el contador
se pierde). El front con el aviso genérico puede quedarse: siempre es verdad.

## Qué mirar si falla

1. **El `error_log`** (`/home1/smhynzte/public_html/api/error_log`), por prefijo:
   - `[ia] …` (la cadena):
     - `[ia] proveedor "x" omitido: …`: a un proveedor de `IA_PROVEEDORES` le falta algo; el motivo nombra **su variable**,
       nunca el valor. La cadena sigue sin él. Sale en cada lectura si queda otro proveedor que sirva y, si no queda ninguno,
       junto con la línea de abajo.
     - `[ia] la lectura de facturas por foto está apagada: IA_PROVEEDORES no deja ningún proveedor con llaves y modelo`: la lista
       escrita a mano no deja ninguno (un nombre mal escrito, una llave o un modelo que faltan, o una lista de solo comas); las
       líneas de «omitido» que la preceden dicen qué falta. Es **la única huella**: el botón no aparece y la ruta contesta 503
       sin leer nada. Se repite en cada `GET /api/branding` (cada pantalla que lo pide) y en cada `POST /api/gastos/leer-factura`
       mientras siga así, de una a cuatro líneas por pedido, y se acaba al corregir el `.env`; sin `IA_PROVEEDORES` no sale nada
       (es la función sin configurar).
     - `[ia] ningún proveedor sirve para este archivo (N en la cadena, PDF: sí|no)`: es defensivo; solo sale si algo llama a la
       cadena sin pasar por la ruta (la ruta corta antes: sin proveedores con un 503, y con un PDF que nadie lee con un 422), así
       que en producción no debería verse.
     - `[ia] proveedor "x" (modelo) no sirvió: CÓDIGO, HTTP n, intento i de N`: ese proveedor falló y se pasó al siguiente (el
       HTTP es el último que dio; `0` = sin respuesta).
     - `[ia] proveedor "x" (modelo) respondió: intento i de N`: uno anterior falló, pero este leyó.
     - `[ia] sin tiempo: faltan k de N proveedores por probar`: se acabó el presupuesto antes de probarlos todos.
   - `[ia:<nombre>] llave #N (…ABCD) fallo: …; paso a la siguiente` o `no quedan mas llaves`: las llaves de un proveedor que no
     es Anthropic (`openai`, `gemini`, `groq`…): cuál llave falló y por qué (HTTP y tipo de error). `respondio la llave #N …
     despues de K fallos`: una llave anterior falló pero la lectura salió. `sin tiempo`: se acabó el tiempo de ese proveedor
     antes de probar todas sus llaves.
   - `[anthropic] …`: lo mismo para las llaves de Anthropic (401 = llave mala, 429 o 529 = límite o sobrecarga, sin saldo, sin
     respuesta).
   - `[IaLecturaUso] sin contador de lecturas (…)`: falta la tabla (migración 026) o la base master no respondió. La función
     queda apagada hasta que se arregle.
   - `[LecturaFacturaServicio] …`: una excepción dentro de la lectura (clase y mensaje recortado), o «se devolvio una lectura
     que quedo sin cerrar» (el script terminó antes de confirmarla; el cupo ya se devolvió).
   - `[LecturaFactura] …`: la ruta no pudo ni armar el servicio (por ejemplo, un archivo sin subir).
2. **La bitácora**, en el master (`audit_logs` vive allí en producción). Una fila por lectura que llegó a reservar cupo:

   ```sql
   SELECT created_at, tenant_id, user_id, success, error_message, new_values
   FROM audit_logs WHERE module = 'gastos' AND action = 'LECTURA_FOTO' ORDER BY id DESC LIMIT 50;
   ```

   `new_values` trae, nunca el archivo ni lo que leyó el modelo: `archivo` (`tipo`, `bytes`) y `segundos`; `proveedor` y
   `modelo` (el que respondió; si ninguno sirvió, los del último que se probó); `intento` (cuál fue, entre los proveedores
   probados, desde 1) y `llave` (cuál llave de ese proveedor respondió; 1 = la primera), solo si respondió algo legible; `uso`
   (`entrada` y `salida`: los tokens) cuando algún proveedor respondió; `fallidos` (los intentos que no sirvieron antes:
   `proveedor`, `modelo`, `http`, `tipo` y `codigo`, sin mensajes que puedan traer datos); `campos_validos` (0 a 6; 0 a 4 en las de gasto,
   que tienen cuatro campos) si salió bien y `http` si ningún proveedor sirvió. Las lecturas del perfil `gasto` agregan además
   `perfil` (`"gasto"`); las de compra no lo llevan, y así se separan:

   ```sql
   SELECT created_at, tenant_id, success, error_message, new_values
   FROM audit_logs WHERE module = 'gastos' AND action = 'LECTURA_FOTO' AND JSON_VALID(new_values)
     AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.perfil')) = 'gasto' ORDER BY id DESC LIMIT 50;
   ```

   `error_message` trae solo el **código** del fallo: `SIN_PROVEEDORES` (defensivo: la ruta lo corta antes con un 503 o un 422,
   así que no debería verse),
   `FALLARON_TODAS` (ninguna llave del último proveedor respondió; en `new_values.http` el último estado), `SIN_TIEMPO`,
   `PEDIDO_INVALIDO`, `NO_COMPROBANTE` (el modelo dijo que no es una factura con comprobante fiscal), `REHUSO` (negativa del
   modelo), `TRUNCADA` (se cortó por el tope de tokens), `SIN_CONTENIDO`, `JSON_ILEGIBLE` y `ERROR_INTERNO` (una excepción dentro
   de un adaptador). Un 429 (sin cupo) o el 422 de «solo fotos» no dejan fila: no hubo lectura.
3. **La respuesta que vio la persona**: la tabla de [modules/gastos.md](../modules/gastos.md#lectura-de-factura-por-foto-ia).
   Si dice «no está disponible ahora», empieza por `[ia]`, `[IaLecturaUso]` y el prefijo del proveedor (`[anthropic]` o
   `[ia:<nombre>]`).

## Lo que la documentación no confirmó

Cada adaptador se escribió leyendo la documentación oficial de su proveedor (con un resumidor automático, el 2026-12-13) y se
fijó en pruebas **sin llamar a ningún proveedor**. Lo que esas páginas **no confirmaron** solo lo despeja una llamada real: por
eso `tools/probar_lectura_factura.php --proveedor=<nombre>` **antes** de poner un proveedor en `IA_PROVEEDORES` no es opcional,
y por eso cada punto dice qué se vería y qué cambia.

**OpenAI** (adaptador compatible):

- **Las instrucciones van con el rol `developer`**, no `system`: la página de OpenAI dice que `developer` reemplaza a `system`
  desde la serie o1, y no se halló que la familia `gpt-6` acepte `system`. Si OpenAI lo rechazara, cada intento daría 400 y la
  cadena pasaría al siguiente; la herramienta de prueba lo muestra antes.
- **El PDF va como `file_data` en un data URL** (`data:application/pdf;base64,…`) con el nombre fijo `comprobante.pdf`: los
  ejemplos oficiales de PDF usan esa forma, pero la referencia de Chat Completions solo dice «base64», sin decir si lleva el
  prefijo. Si un PDF diera 400, `IA_OPENAI_PDF=no` lo apaga y ese PDF salta a otro proveedor.
- **El razonamiento se baja al mínimo de cada modelo** según una tabla del adaptador (`none` o `low`); un modelo que no esté en
  ella corre con su esfuerzo por defecto: más lento y más caro, pero lee. Si la respuesta llega cortada, es eso.
- Cuál modelo lee mejor las facturas, no confirmado: se mide.

**Gemini**:

- **La llave va en la cabecera `x-goog-api-key`.** Todos los ejemplos de `generateContent` de Google usan `?key=` en la
  dirección; la cabecera solo está documentada para su otro punto de entrada. Si Google la rechazara (401 o 403 con una llave
  buena), la alternativa documentada pone la llave **en la dirección**, y eso **no se hace sin decidirlo antes**: la llave
  quedaría en los registros de cualquier intermediario.
- **El esquema usa `type: ["string","null"]`** para los campos que pueden venir vacíos (la referencia describe un solo tipo más
  `nullable`): si Google lo rechazara con un 400 `INVALID_ARGUMENT` que habla del esquema, el cambio está dentro de
  `IaProveedorGemini::esquema()`.
- **Los tokens de pensamiento** (`thoughtsTokenCount`) se suman a la salida al contar, pero no se sabe si cuentan contra el tope
  de salida. Si con Gemini la lectura llega **cortada** (`TRUNCADA`), es lo primero que se mira.
- **El archivo va antes del texto** en el pedido (los ejemplos de Google ponen el texto primero), y si un candidato cortado
  conserva su texto parcial: no confirmado.
- Si el bloqueo `SPII` (información personal sensible) frenara facturas con RNC, esa lectura cuenta como fallo del proveedor y
  pasa al siguiente. Tampoco se confirmó con qué estado ni con qué cuerpo contesta una llave inválida (la página de problemas de
  Google no lo da y otra de sus páginas habla de 401); no importa: todo lo que no sea un 200 pasa a la siguiente llave.

## Límites conocidos

- La calidad cambia por modelo y por proveedor; solo se sabe midiendo.
- El tope cuenta **lecturas, no dinero**: cada proveedor cobra distinto, y un intento fallido o que se agotó esperando pudo
  haberse cobrado sin que lo sepamos.
- Los planes gratuitos tienen límites bajos que no siempre se publican (Gemini: solo en el panel del proyecto; NVIDIA: unos 40
  pedidos por minuto, según la comunidad) y que cambian sin aviso: sirven para medir, no para producción.
- El PDF no lo lee cualquier modelo: `IA_<NOMBRE>_PDF` es `no` por defecto para todo proveedor que no sea `anthropic`, `gemini` u
  `openai`, y un PDF que ningún proveedor con llaves lee da el 422 de «solo fotos».
- Los identificadores de modelo caducan rápido (OpenAI retira `gpt-4o` y `gpt-4.1` el 2027-01-14; Gemini cierra
  `gemini-3.1-flash-lite` el 2027-05-07; el catálogo de NVIDIA cambia): por eso no hay modelo por defecto y la bitácora dice
  cuál respondió. Si el primero de la cadena muere, se ve; la lista del `.env` hay que revisarla de vez en cuando.
- No hay consenso entre proveedores (idea para una v2: leer con dos y comparar; cuesta el doble).
- Una cadena larga puede tardar todo el presupuesto (45 s) antes de rendirse, y el 60 % por proveedor se fijó sin latencias
  medidas: un modelo lento puesto primero puede cortarse y cobrarse sin dar resultado.
- Dos formatos están vivos: OpenAI recomienda Responses sobre Chat Completions (sigue soportada, sin aviso de retiro) y Google
  marca `generateContent` como «legacy» (soportada, sin fecha de retiro). Cada uno se cambia dentro de un solo adaptador.
- De NVIDIA no se construyó nada específico (el rol `system` que algunos modelos no aceptan, el tope de 180 KB, la respuesta 202
  que se consulta después): un 202 cuenta como intento fallido. Para usarlo hace falta un modelo y un endpoint concretos.
