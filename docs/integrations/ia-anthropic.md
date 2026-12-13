# IA con Anthropic: lectura de facturas por foto

> **Estado (2026-12-12):** construida y probada con pruebas automáticas (sin red ni llamadas reales). Falta subirla al
> servidor, poner las llaves y medir la calidad con facturas reales: ver [Desplegar](#desplegar-orden).
> Diseño y decisiones: [lectura-factura-foto](../specs/lectura-factura-foto.md).

## Qué hace

En el formulario de compra la persona sube la **foto o el PDF** de la factura de un proveedor. La API se la manda a Claude
(Anthropic), **valida** lo que leyó (RNC, e-NCF, fecha, montos y que el subtotal cuadre) y devuelve cada dato con su
confianza para que el formulario lo rellene. **No guarda nada y no registra la compra**: la persona revisa y registra como
siempre. Ruta: `POST /api/gastos/leer-factura` (contrato y respuestas en
[modules/gastos.md](../modules/gastos.md#lectura-de-factura-por-foto-ia)).

Cada lectura **la paga la plataforma** (la cuenta de Anthropic de quien opera el servidor), no la empresa. Por eso hay un
tope mensual por empresa y un piloto por lista de empresas.

## Llaves de la API

- `ANTHROPIC_API_KEYS` en el `.env` **del servidor**: **una o varias** llaves separadas por coma, en orden de prioridad.
  `ANTHROPIC_API_KEY` (en singular) también se lee y su llave va primero.
- Cada llamada usa la primera llave; si no sirve (revocada o mal escrita, sin saldo, límite de uso o de gasto, servicio caído,
  sin respuesta) **pasa a la siguiente**, y así hasta la última. La llamada siguiente vuelve a empezar por la primera.
- Hay **45 segundos** para todas las llaves juntas (menos, si `max_execution_time` del servidor es menor).
- El `error_log` dice cuál llave falló y por qué, **solo con su terminación**; nunca la llave entera.
- **Es un secreto**: va únicamente en el `.env` del servidor. El repositorio es público: `.env.example` lleva el formato sin
  llaves reales, y la suite `tools/test_lectura_factura_cableado.php` falla si algo con forma de llave de Anthropic entra al
  repositorio.

## Las cinco variables

Todas son opcionales (en `.env.example` están comentadas): sin tocar nada rigen los valores por defecto. **Cada comentario
va en su propia línea**: `loadEnv` no corta los comentarios al final de una línea.

| Variable | Por defecto | Qué hace |
|---|---|---|
| `IA_LECTURAS_MES_MAX` | `100` | Tope de lecturas por **empresa y mes** (mes de la República Dominicana). `0` apaga la función para todas. |
| `IA_LECTURA_EMPRESAS` | vacía = **todas** | Piloto: ids de empresa (`master.tenants.id`) separados por coma. `5` = solo Demo Fiscalo; `1,5` = Gratex y Demo Fiscalo. Un texto sin ningún id válido (por ejemplo `0`) = ninguna. |
| `IA_LECTURA_MODELO` | `claude-opus-5-5` | Modelo de Claude. Se puede comparar con la herramienta de prueba antes de cambiarlo. |
| `IA_LECTURA_ESFUERZO` | `medium` | Esfuerzo de razonamiento: `low`, `medium`, `high`, `xhigh` o `max`. |
| `IA_LECTURA_FALLBACKS` | encendido | Si el modelo rehúsa una lectura, Anthropic prueba otro modelo por su cuenta. `0`, `false`, `no` u `off` lo apaga. |

## El tope del mes y el contador

La tabla **`ia_lectura_uso`** (base **master**, migración master `026_ia_lectura_uso.sql`) guarda una fila por empresa y mes
(`YYYY-MM` en hora de RD) con `usadas`, `tokens_entrada` y `tokens_salida`.

- Al empezar una lectura se **reserva** un cupo con un `UPDATE` condicional (`usadas < tope`): dos lecturas a la vez no pasan
  del tope. Sin cupo: **429**.
- Si Anthropic **respondió** (HTTP 200) la lectura **queda consumida** y se suman sus tokens, **diga lo que diga el modelo**
  (por ejemplo «esto no es una factura»): el costo ya se pagó.
- Si **ninguna llave respondió**, o algo falló antes de confirmar, el cupo **se devuelve**. Si el script muere a medias
  (error fatal, tiempo agotado), una función de cierre lo devuelve (ante la duda se favorece a la persona).
- **Límite conocido: una lectura que se agota.** Si la petición a Anthropic **no responde en el tiempo permitido** (45 s en el
  servidor), el cupo se devuelve como en cualquier otra falta de respuesta, pero Anthropic pudo haber procesado (y cobrado) esa
  lectura. El contador de esta tabla puede quedar por **debajo** del consumo real: no distingue «la petición nunca llegó» de
  «llegó y no contestó a tiempo». Esta ruta no tiene un limitador de peticiones propio: lo acotan el piloto (una sola empresa),
  el tope de 45 s por lectura y que la pantalla manda una lectura a la vez. Durante el piloto, **compara el contador con el uso
  y el costo de la consola de Anthropic**; si se separan, la diferencia son estas lecturas.
- **Sin la tabla** (migración sin correr) o con la base master sin responder, la función queda **apagada** (503) y el
  `error_log` lo dice una sola vez por petición: no se lee sin contador.

### Consultar el uso y el costo

En el master. El costo es una **estimación** con las tarifas de Claude Opus 5.5 (4 USD por millón de tokens de entrada y 20
de salida, a 2026-12; Sonnet 5.5: 2 y 10; Haiku 5.5: 0,10 y 0,50). Verifícalas en la consola de Anthropic.

```sql
SELECT u.periodo, u.tenant_id AS empresa, t.nombre, u.usadas, u.tokens_entrada, u.tokens_salida,
       ROUND(u.tokens_entrada / 1000000 * 4 + u.tokens_salida / 1000000 * 20, 4) AS costo_usd
FROM ia_lectura_uso u LEFT JOIN tenants t ON t.id = u.tenant_id
ORDER BY u.periodo DESC, u.usadas DESC;
```

Todavía **no hay cifras reales** de tokens por factura: se miden con la herramienta de prueba (abajo) antes de abrir la
función.

## Apagar la función

Tres formas, de la más drástica a la más fina. En las tres, `GET /api/branding` devuelve `lectura_factura_foto: false` y el
front no ofrece el botón en la siguiente carga:

1. **Quitar las llaves**: dejar `ANTHROPIC_API_KEYS=` (y `ANTHROPIC_API_KEY`) vacías. Apaga todo; la ruta responde 503.
2. **`IA_LECTURAS_MES_MAX=0`**: el tope en cero. La ruta responde 503.
3. **Un piloto sin empresas**: `IA_LECTURA_EMPRESAS=0` (un texto sin ningún id válido). La ruta responde 403.

> **Ojo: vaciar `IA_LECTURA_EMPRESAS` no apaga: la abre a todas las empresas.** Vacía significa «sin piloto».

## Privacidad

- La foto vive en la **memoria de la petición**: no se guarda en disco, ni en la base, ni en la bitácora, ni en el
  `error_log` (nada de base64 ni de texto leído). Las pruebas lo comprueban con marcas puestas dentro del archivo.
- **Sí se envía a la API de Anthropic**, un tercero, para poder leerla. Antes de abrir la función a empresas reales hay que
  revisar las condiciones de Anthropic sobre retención y uso de los datos de la API, y decidir el texto de la política de
  privacidad del producto. El front muestra un aviso junto al botón; el texto del aviso y la política son decisión del dueño
  del producto.
- La respuesta solo lleva el contrato (campos, cuadre, avisos y uso): lo que el modelo escriba fuera de él, o el texto
  hostil que venga dentro de una imagen, no llega al front ni cambia las reglas.

## Probar la calidad antes de abrirla

`tools/probar_lectura_factura.php <archivo|carpeta> [opciones]` hace la lectura **real** con las mismas reglas y la misma
validación, y muestra por factura lo leído, lo válido, los tokens, el costo estimado y el tiempo. **No toca la base de datos
ni el contador.** Lo corre quien tiene las llaves: **cada lectura gasta dinero real**.

```
php tools/probar_lectura_factura.php C:\facturas-de-prueba
php tools/probar_lectura_factura.php C:\facturas-de-prueba --modelo=claude-sonnet-5-5 --esfuerzo=low
php tools/probar_lectura_factura.php C:\facturas-de-prueba --esperado=esperado.json
```

Opciones: `--modelo`, `--esfuerzo`, `--sin-fallbacks`, `--rnc-empresa`, `--max=N` (freno de 30 archivos por corrida),
`--esperado=ARCHIVO.json` (lo correcto de cada factura, para contar aciertos) y `--ayuda`. Códigos de salida: 0 bien, 1 hay
datos aceptados que están mal, 2 uso o archivos, 3 sin llaves, 4 falló alguna lectura. La prueba útil: **unas 20 facturas
reales** de proveedores distintos, comparando `claude-opus-5-5` con un modelo más barato sobre las mismas facturas.

## Desplegar (orden)

El servidor se sube a mano y por partes (sin SSH); este orden evita ofrecer algo cuya ruta falta.

1. **Migración master `026_ia_lectura_uso.sql`** con `mysql.exe`, contra la base master. Revisarla con
   `tools/verificar_migraciones_master.sql`: la fila 026 debe decir `APLICADA`.
2. **Subir los archivos**: `src/Utils/Ia/AnthropicClient.php` (cambió: ahora acepta cabeceras extra),
   `src/Utils/Ia/LecturaFactura.php`, `src/Utils/Ia/IaLecturaUso.php`, `src/Utils/Ia/LecturaFacturaServicio.php`,
   `src/Controllers/gastosController.php` y, **al final**, `src/Controllers/brandingController.php` (es el que enciende la
   bandera).
3. **Llaves y piloto en la MISMA edición** del `.env` del servidor: `ANTHROPIC_API_KEYS=…` **y** `IA_LECTURA_EMPRESAS=5` (solo
   Demo Fiscalo). **Si se guardan las llaves sin `IA_LECTURA_EMPRESAS`, la función queda abierta a TODAS las empresas** (vacía
   significa «sin piloto») y sus facturas empiezan a salir hacia Anthropic. Sin llaves la bandera es `false` y nada se ofrece.
4. **Probar la calidad** con la herramienta y unas 20 facturas reales, y después en Demo Fiscalo desde la pantalla.
5. **Sumar empresas** (por ejemplo Gratex, id 1) y, mucho después, **abrir a todas** (vaciar `IA_LECTURA_EMPRESAS`): solo con
   el costo y la calidad medidos y el aviso de privacidad decidido.

Reversa: apagar con una de las tres formas de arriba. La tabla puede quedarse; `DROP TABLE ia_lectura_uso;` solo si se
desiste del todo (el contador se pierde).

## Qué mirar si falla

1. **El `error_log`** (`/home1/smhynzte/public_html/api/error_log`), por prefijo:
   - `[anthropic] llave #N (…ABCD) fallo: …; paso a la siguiente` o `no quedan mas llaves`: qué llave falló y por qué (401 =
     llave mala, 429 o 529 = límite o sobrecarga, sin saldo, sin respuesta). `respondio la llave #N … despues de K fallos`: una
     llave anterior falló pero la lectura salió. `sin tiempo`: se acabaron los 45 s antes de probar todas.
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

   `error_message` trae solo el **código** del fallo: `FALLARON_TODAS` (ninguna llave respondió; en `new_values.http` el
   último estado), `SIN_TIEMPO`, `PEDIDO_INVALIDO`, `NO_COMPROBANTE` (el modelo dijo que no es una factura con comprobante
   fiscal), `REHUSO` (negativa del modelo), `TRUNCADA` (se cortó por `max_tokens`), `SIN_CONTENIDO`, `JSON_ILEGIBLE` y
   `ERROR_INTERNO`. Un 429 (sin cupo) no deja fila: no hubo lectura.
3. **La respuesta que vio la persona**: la tabla de [modules/gastos.md](../modules/gastos.md#lectura-de-factura-por-foto-ia).
   Si dice «no está disponible ahora», empieza por `[IaLecturaUso]` y `[anthropic]`.
