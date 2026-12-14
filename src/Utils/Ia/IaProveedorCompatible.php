<?php
require_once __DIR__ . '/IaClienteLlaves.php';
require_once __DIR__ . '/IaProveedor.php';
require_once __DIR__ . '/LecturaFactura.php';

/**
 * IaProveedorCompatible — El adaptador de los proveedores que hablan el formato de Chat Completions de OpenAI (POST
 * .../chat/completions): OpenAI mismo y cualquier otro que lo copie (Groq, NVIDIA con una direccion propia...). Arma el cuerpo
 * desde el pedido neutro de la lectura de facturas, se lo manda a IaClienteLlaves (que ya sabe de varias llaves y de pasar a la
 * siguiente) y devuelve el resultado neutro.
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md, «El adaptador compatible», decisiones 16 a 22). Lo que se manda a OpenAI sale
 * de su documentacion de Chat Completions leida ese dia (los rulings de la ejecucion guardan lo que se confirmo y lo que no):
 *   - El archivo va SOLO en el mensaje del usuario: una imagen como parte image_url con data URL; un PDF como parte file (Chat
 *     Completions solo acepta PDF como file) con data URL y un nombre fijo. Las reglas van en el primer mensaje: rol developer
 *     con openai (que lo trae como reemplazo de system) y rol system con los demas, que solo hablan el dialecto comun.
 *   - Salida estructurada: response_format json_schema estricto con el esquema del pedido.
 *   - stream siempre false. Nunca temperature, top_p, top_k ni n: los modelos nuevos los rechazan o los ignoran.
 *   - El tope de salida es el maxTokens del pedido: max_completion_tokens con openai (cuenta tambien el razonamiento) y
 *     max_tokens con los demas.
 *   - Solo con openai: store false y, en los cuatro modelos cuya pagina lo documenta, reasoning_effort al minimo de cada uno
 *     (ESFUERZO_MINIMO). Cualquier otro modelo corre sin ese parametro, con su esfuerzo por defecto.
 *
 * Direccion: la de IA_<NOMBRE>_URL (openai trae la suya); esta clase no la conoce: el transporte (IaClienteLlaves::transporteCurl)
 * la lleva. Llaves: IA_<NOMBRE>_LLAVES, en la cabecera Authorization: Bearer, nunca en la direccion.
 *
 * Cosas de un proveedor concreto que NO se construyen aqui (se ven con la prueba de la herramienta antes de ponerlo en la cadena):
 * el rol system rechazado por algunos modelos de NVIDIA y su tope de 180 KB por pedido.
 */
final class IaProveedorCompatible implements IaProveedor
{
    /** El nombre del esquema de la salida estructurada: OpenAI pide letras, numeros, guion y guion bajo, hasta 64. */
    public const NOMBRE_ESQUEMA = 'lectura_factura';
    /** El nombre con el que viaja un PDF: fijo, para no mandar el nombre del archivo del cliente. */
    public const NOMBRE_ARCHIVO_PDF = 'comprobante.pdf';
    /** El unico nombre que usa el dialecto propio de OpenAI (developer, max_completion_tokens, store, reasoning_effort). */
    public const OPENAI = 'openai';
    /**
     * reasoning_effort mas bajo que documenta la pagina de OpenAI (2026-12-13) para cada modelo: luna y terra aceptan none; sol
     * lo rechaza y astra no lo lista, asi que low. «minimal» no figura en ninguno. Nombre exacto: un modelo que no este aqui
     * no recibe el parametro.
     */
    public const ESFUERZO_MINIMO = [
        'gpt-6-luna' => 'none',
        'gpt-6.1-terra' => 'none',
        'gpt-6.2-sol' => 'low',
        'gpt-6.3-astra' => 'low',
    ];

    private string $nombre;
    private IaClienteLlaves $cliente;
    private string $modelo;
    private bool $pdf;

    /**
     * @param string $nombre  el de la especificacion, en minusculas («openai», «groq», «nvidia»...): decide el dialecto
     * @param bool   $pdf     si el modelo lee PDF (IA_<NOMBRE>_PDF o la tabla de IaProveedores)
     */
    public function __construct(string $nombre, IaClienteLlaves $cliente, string $modelo, bool $pdf)
    {
        $this->nombre = $nombre;
        $this->cliente = $cliente;
        $this->modelo = $modelo;
        $this->pdf = $pdf;
    }

    public function nombre(): string
    {
        return $this->nombre;
    }

    public function modelo(): string
    {
        return $this->modelo;
    }

    public function tieneLlaves(): bool
    {
        return $this->cliente->tieneClaves();
    }

    public function leePdf(): bool
    {
        return $this->pdf;
    }

    public function leer(array $pedido, int $presupuestoSeg): array
    {
        $r = $this->cliente->enviar(self::cuerpo($this->nombre, $this->modelo, $pedido), $presupuestoSeg);
        $intentos = is_array($r['intentos'] ?? null) ? $r['intentos'] : [];
        if (($r['ok'] ?? false) !== true) {
            return [
                'ok' => false,
                'codigo' => (string) ($r['codigo'] ?? ''),
                'status' => (int) ($r['status'] ?? 0),
                'error' => (string) ($r['error'] ?? ''),
                'intentos' => $intentos,
            ];
        }
        $res = self::resultadoDe(is_array($r['datos'] ?? null) ? $r['datos'] : []);
        return [
            'ok' => true,
            'status' => (int) ($r['status'] ?? 200),
            'texto' => $res['texto'],
            'termino' => $res['termino'],
            'entrada' => $res['entrada'],
            'salida' => $res['salida'],
            'llave' => (int) ($r['llave'] ?? 1),
            'intentos' => $intentos,
        ];
    }

    /**
     * El cuerpo de POST .../chat/completions desde el pedido neutro. Orden de las claves: model, messages, response_format, el
     * tope (max_completion_tokens o max_tokens), stream y, solo con openai, store y reasoning_effort.
     *
     * @param string $nombre  el del proveedor en minusculas: «openai» usa el dialecto de OpenAI; cualquier otro, el comun
     * @param string $modelo  el modelo tal cual lo puso IA_<NOMBRE>_MODELO
     * @param array  $pedido  Pedido neutro (LecturaFactura::pedidoNeutro)
     */
    public static function cuerpo(string $nombre, string $modelo, array $pedido): array
    {
        $mime = (string) ($pedido['mime'] ?? '');
        $datos = base64_encode((string) ($pedido['contenido'] ?? ''));
        $archivo = $mime === 'application/pdf'
            ? ['type' => 'file', 'file' => ['file_data' => 'data:application/pdf;base64,' . $datos, 'filename' => self::NOMBRE_ARCHIVO_PDF]]
            : ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $datos]];

        $esOpenai = $nombre === self::OPENAI;
        $cuerpo = [
            'model' => $modelo,
            'messages' => [
                ['role' => $esOpenai ? 'developer' : 'system', 'content' => (string) ($pedido['instrucciones'] ?? '')],
                ['role' => 'user', 'content' => [$archivo, ['type' => 'text', 'text' => LecturaFactura::TEXTO_PEDIDO]]],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => self::NOMBRE_ESQUEMA,
                    'schema' => is_array($pedido['esquema'] ?? null) ? $pedido['esquema'] : [],
                    'strict' => true,
                ],
            ],
        ];
        $cuerpo[$esOpenai ? 'max_completion_tokens' : 'max_tokens'] = (int) ($pedido['maxTokens'] ?? LecturaFactura::MAX_TOKENS);
        $cuerpo['stream'] = false;
        if ($esOpenai) {
            $cuerpo['store'] = false;
            if (isset(self::ESFUERZO_MINIMO[$modelo])) {
                $cuerpo['reasoning_effort'] = self::ESFUERZO_MINIMO[$modelo];
            }
        }
        return $cuerpo;
    }

    /** Las cabeceras de un intento con esa llave: la llave va en Authorization y en ningun otro lado. @return string[] */
    public static function cabeceras(string $clave): array
    {
        return ['Content-Type: application/json', 'Authorization: Bearer ' . $clave, 'Expect:'];
    }

    /**
     * Lo que contesto el proveedor, sin su formato: el texto de la primera choice (string, o las partes de texto si viniera
     * en lista; vacio o ausente = null), como acabo (content_filter o un message.refusal con texto = rechazado, length =
     * cortado) y los tokens de usage (0 si faltan o no son numeros; completion_tokens ya incluye el razonamiento).
     *
     * @return array{texto:?string,termino:string,entrada:int,salida:int}
     */
    public static function resultadoDe(array $respuestaApi): array
    {
        $choices = is_array($respuestaApi['choices'] ?? null) ? $respuestaApi['choices'] : [];
        $eleccion = is_array($choices[0] ?? null) ? $choices[0] : [];
        $mensaje = is_array($eleccion['message'] ?? null) ? $eleccion['message'] : [];
        $acabo = $eleccion['finish_reason'] ?? null;
        $rehuso = is_string($mensaje['refusal'] ?? null) && trim($mensaje['refusal']) !== '';
        $termino = $rehuso || $acabo === 'content_filter' ? 'rechazado' : ($acabo === 'length' ? 'cortado' : 'normal');

        $uso = is_array($respuestaApi['usage'] ?? null) ? $respuestaApi['usage'] : [];
        $entero = static fn ($v): int => is_numeric($v) && $v > 0 ? (int) $v : 0;
        return [
            'texto' => self::textoDe($mensaje['content'] ?? null),
            'termino' => $termino,
            'entrada' => $entero($uso['prompt_tokens'] ?? 0),
            'salida' => $entero($uso['completion_tokens'] ?? 0),
        ];
    }

    /** El texto de content: un string, o la suma de las partes text de una lista; vacio, en blanco o de otro tipo = null. */
    private static function textoDe($contenido): ?string
    {
        if (is_array($contenido)) {
            $texto = '';
            foreach ($contenido as $parte) {
                if (is_array($parte) && ($parte['type'] ?? null) === 'text' && is_string($parte['text'] ?? null)) {
                    $texto .= $parte['text'];
                }
            }
            $contenido = $texto;
        }
        return is_string($contenido) && trim($contenido) !== '' ? $contenido : null;
    }
}
