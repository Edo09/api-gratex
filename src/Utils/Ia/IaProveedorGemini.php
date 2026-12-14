<?php
require_once __DIR__ . '/IaClienteLlaves.php';
require_once __DIR__ . '/IaProveedor.php';
require_once __DIR__ . '/LecturaFactura.php';

/**
 * IaProveedorGemini — El adaptador de Gemini (Google AI Studio): POST .../v1beta/models/{modelo}:generateContent. Arma el cuerpo
 * desde el pedido neutro de la lectura de facturas, se lo manda a IaClienteLlaves (que ya sabe de varias llaves y de pasar a la
 * siguiente) y devuelve el resultado neutro.
 *
 * Por que un adaptador propio y no el punto compatible con OpenAI de Google: ese esta en beta y no documenta ni el PDF ni el
 * esquema de la salida (docs/specs/ia-varios-proveedores.md, «Gemini»).
 *
 * Origen (2026-12-13, T13). Lo que se manda sale de la referencia de generateContent y del documento de descubrimiento de la
 * v1beta leidos ese dia (el libro de la ejecucion guarda los rulings: lo confirmado y lo que no):
 *   - Campos en camelCase: systemInstruction, contents, generationConfig. El archivo va como inlineData {mimeType, data base64}
 *     en el mensaje del usuario, antes de la frase corta del pedido; las reglas van en systemInstruction.
 *   - JSON con esquema: generationConfig.responseFormat.text = {mimeType: APPLICATION_JSON, schema}. Es la via vigente: los
 *     campos responseSchema y _responseJsonSchema figuran como obsoletos («usa response_format»).
 *   - El nulo se escribe type: [X, 'null'] (esquema()): el anyOf [X, null] del esquema neutro es lo que Gemini entiende peor.
 *   - store false (es un booleano de la solicitud: «configura el registro de esta peticion»). Nunca temperature, topP ni topK.
 *   - El pensamiento al minimo que permite cada modelo que la guia documenta (NIVEL_MINIMO); cualquier otro modelo corre con
 *     su nivel por defecto, sin thinkingConfig (un modelo anterior a Gemini 3 contesta error a ese campo).
 *   - Lo que piensa el modelo se cobra como salida: thoughtsTokenCount se suma a candidatesTokenCount.
 *
 * Direccion: la del modelo (url()), sin la llave. La llave va en la cabecera x-goog-api-key y en ningun otro lado.
 *
 * Lo que la documentacion NO confirmo y solo la prueba real (tools/probar_lectura_factura.php --proveedor=gemini) puede cerrar,
 * ANTES de poner a Gemini en IA_PROVEEDORES; cada punto es un cambio de una linea aqui:
 *   - la cabecera x-goog-api-key en generateContent (los ejemplos de la referencia usan ?key=);
 *   - type [X, 'null'] dentro de responseFormat.text.schema (el esquema de OpenAPI de Google solo lista un type y nullable);
 *   - el archivo antes del texto (los ejemplos de la referencia ponen el texto primero);
 *   - si lo que piensa el modelo cuenta contra maxOutputTokens, y si una respuesta cortada conserva texto parcial;
 *   - si Google rechaza (SPII) una factura con RNC.
 */
final class IaProveedorGemini implements IaProveedor
{
    /** La base de la v1beta de Google AI Studio; url() le agrega el modelo y :generateContent. */
    public const BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';
    /**
     * thinkingLevel mas bajo que documenta la guia de pensamiento (2026-12-13) para cada modelo, escrito como lo escribe el enum
     * de Google: gemini-3.5-flash-lite admite MINIMAL; gemini-4-hydrogen y gemini-3.8-flash empiezan en LOW. Ninguno deja
     * apagarlo. Nombre exacto: un modelo que no este aqui no recibe thinkingConfig.
     */
    public const NIVEL_MINIMO = [
        'gemini-3.5-flash-lite' => 'MINIMAL',
        'gemini-4-hydrogen' => 'LOW',
        'gemini-3.8-flash' => 'LOW',
    ];

    private IaClienteLlaves $cliente;
    private string $modelo;
    private bool $pdf;

    /** @param bool $pdf  si el modelo lee PDF (IA_GEMINI_PDF o la tabla de IaProveedores) */
    public function __construct(IaClienteLlaves $cliente, string $modelo, bool $pdf)
    {
        $this->cliente = $cliente;
        $this->modelo = $modelo;
        $this->pdf = $pdf;
    }

    public function nombre(): string
    {
        return 'gemini';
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
        $r = $this->cliente->enviar(self::cuerpo($this->modelo, $pedido), $presupuestoSeg);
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

    /** La direccion de generateContent de ese modelo: sin llave, con el modelo codificado para que no abra una ruta ni una consulta. */
    public static function url(string $modelo): string
    {
        return self::BASE . rawurlencode($modelo) . ':generateContent';
    }

    /** Las cabeceras de un intento con esa llave: la llave va en x-goog-api-key y en ningun otro lado. @return string[] */
    public static function cabeceras(string $clave): array
    {
        return ['Content-Type: application/json', 'x-goog-api-key: ' . $clave, 'Expect:'];
    }

    /**
     * El esquema neutro de la lectura, escrito como Gemini lo lee: cada nulable «anyOf [X, {type: null}]» pasa a «type [X, null]»
     * con las demas palabras de X y despues las del nodo (description), a cualquier profundidad. Solo se reescribe lo que se
     * traduce sin perder nada: un anyOf de otra forma (tres ramas, una rama sin type, un nodo que ya trae su type, palabras que
     * chocan) se deja igual, que Gemini lo lista como soportado, y sus ramas si se traducen. El original no se toca.
     */
    public static function esquema(array $esquema): array
    {
        $fusion = self::nulableComoTipo($esquema);
        if ($fusion !== null) {
            $esquema = $fusion;
        }
        foreach ($esquema as $clave => $valor) {
            if (is_array($valor)) {
                $esquema[$clave] = self::esquema($valor);
            }
        }
        return $esquema;
    }

    /** El nodo «anyOf [X, {type: null}]» (en cualquier orden) como «type [X, null]»; null si no es exactamente eso. */
    private static function nulableComoTipo(array $nodo): ?array
    {
        $ramas = $nodo['anyOf'] ?? null;
        if (!is_array($ramas) || !array_is_list($ramas) || count($ramas) !== 2 || array_key_exists('type', $nodo)) {
            return null;
        }
        foreach ([0, 1] as $i) {
            $rama = $ramas[$i];
            if ($ramas[1 - $i] !== ['type' => 'null'] || !is_string($rama['type'] ?? null) || $rama['type'] === 'null') {
                continue;
            }
            $propias = $rama;
            unset($propias['type']);
            $delNodo = $nodo;
            unset($delNodo['anyOf']);
            if (array_intersect_key($propias, $delNodo) !== []) {
                return null;
            }
            return ['type' => [$rama['type'], 'null']] + $propias + $delNodo;
        }
        return null;
    }

    /**
     * El cuerpo de POST .../models/{modelo}:generateContent desde el pedido neutro. Orden de las claves: systemInstruction,
     * contents, generationConfig (maxOutputTokens, responseFormat y, en los modelos de NIVEL_MINIMO, thinkingConfig) y store.
     *
     * @param string $modelo  el tal cual lo puso IA_GEMINI_MODELO: decide el nivel de pensamiento
     * @param array  $pedido  Pedido neutro (LecturaFactura::pedidoNeutro)
     */
    public static function cuerpo(string $modelo, array $pedido): array
    {
        $generacion = [
            'maxOutputTokens' => (int) ($pedido['maxTokens'] ?? LecturaFactura::MAX_TOKENS),
            'responseFormat' => ['text' => [
                'mimeType' => 'APPLICATION_JSON',
                'schema' => self::esquema(is_array($pedido['esquema'] ?? null) ? $pedido['esquema'] : []),
            ]],
        ];
        if (isset(self::NIVEL_MINIMO[$modelo])) {
            $generacion['thinkingConfig'] = ['thinkingLevel' => self::NIVEL_MINIMO[$modelo]];
        }
        return [
            'systemInstruction' => ['parts' => [['text' => (string) ($pedido['instrucciones'] ?? '')]]],
            'contents' => [['role' => 'user', 'parts' => [
                ['inlineData' => ['mimeType' => (string) ($pedido['mime'] ?? ''), 'data' => base64_encode((string) ($pedido['contenido'] ?? ''))]],
                ['text' => LecturaFactura::TEXTO_PEDIDO],
            ]]],
            'generationConfig' => $generacion,
            'store' => false,
        ];
    }

    /**
     * Lo que contesto Google, sin su formato: el texto del primer candidato (la primera parte de texto que no sea de pensamiento
     * ni este en blanco; ninguna = null), como acabo (STOP o sin motivo = normal; MAX_TOKENS y CONTINUATION = cortado; cualquier
     * otro motivo = rechazado) y los tokens de usageMetadata (0 si faltan o no son numeros). Sin candidatos, un
     * promptFeedback.blockReason real es rechazado; sin eso, texto null y normal. Lo que piensa el modelo (thoughtsTokenCount)
     * no va dentro de candidatesTokenCount y se cobra como salida: se suma a ella.
     *
     * @return array{texto:?string,termino:string,entrada:int,salida:int}
     */
    public static function resultadoDe(array $respuestaApi): array
    {
        $candidatos = is_array($respuestaApi['candidates'] ?? null) ? $respuestaApi['candidates'] : [];
        $candidato = is_array($candidatos[0] ?? null) ? $candidatos[0] : null;
        if ($candidato !== null) {
            $acabo = is_string($candidato['finishReason'] ?? null) ? $candidato['finishReason'] : '';
            if ($acabo === '' || $acabo === 'STOP' || $acabo === 'FINISH_REASON_UNSPECIFIED') {
                $termino = 'normal';
            } else {
                $termino = $acabo === 'MAX_TOKENS' || $acabo === 'CONTINUATION' ? 'cortado' : 'rechazado';
            }
            $texto = self::textoDe($candidato['content'] ?? null);
        } else {
            $aviso = is_array($respuestaApi['promptFeedback'] ?? null) ? $respuestaApi['promptFeedback'] : [];
            $motivo = is_string($aviso['blockReason'] ?? null) ? trim($aviso['blockReason']) : '';
            $termino = $motivo !== '' && $motivo !== 'BLOCK_REASON_UNSPECIFIED' ? 'rechazado' : 'normal';
            $texto = null;
        }

        $uso = is_array($respuestaApi['usageMetadata'] ?? null) ? $respuestaApi['usageMetadata'] : [];
        $entero = static fn ($v): int => is_numeric($v) && $v > 0 ? (int) $v : 0;
        return [
            'texto' => $texto,
            'termino' => $termino,
            'entrada' => $entero($uso['promptTokenCount'] ?? 0),
            'salida' => $entero($uso['candidatesTokenCount'] ?? 0) + $entero($uso['thoughtsTokenCount'] ?? 0),
        ];
    }

    /** El texto de content.parts: la primera parte con un text que no sea de pensamiento (thought: true) ni este en blanco. */
    private static function textoDe($contenido): ?string
    {
        $partes = is_array($contenido) && is_array($contenido['parts'] ?? null) ? $contenido['parts'] : [];
        foreach ($partes as $parte) {
            if (is_array($parte) && is_string($parte['text'] ?? null) && ($parte['thought'] ?? false) !== true && trim($parte['text']) !== '') {
                return $parte['text'];
            }
        }
        return null;
    }
}
