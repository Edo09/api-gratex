<?php
require_once __DIR__ . '/AnthropicClient.php';
require_once __DIR__ . '/IaProveedor.php';
require_once __DIR__ . '/LecturaFactura.php';

/**
 * IaProveedorAnthropic — El adaptador de Anthropic de la lectura de facturas: arma el cuerpo de POST /v1/messages desde
 * el pedido neutro, se lo manda a AnthropicClient (que ya sabe de varias llaves y de pasar a la siguiente) y devuelve el
 * resultado neutro.
 *
 * Es lo que antes hacia LecturaFactura (construirPedido, cabecerasExtra, tokensDe, la lectura de stop_reason y de los
 * bloques de content): el cuerpo, la cabecera beta de los fallbacks y las llaves son EXACTAMENTE los de siempre; lo unico
 * nuevo es que ahora es un adaptador mas detras de IaProveedor. Sin IA_PROVEEDORES, la cadena es solo este.
 *
 * Variables (de LecturaFactura::configuracion): IA_LECTURA_MODELO (defecto claude-opus-5-5), IA_LECTURA_ESFUERZO (defecto
 * medium) e IA_LECTURA_FALLBACKS. Llaves: ANTHROPIC_API_KEYS y ANTHROPIC_API_KEY, que lee AnthropicClient.
 */
final class IaProveedorAnthropic implements IaProveedor
{
    public const NOMBRE = 'anthropic';
    /** La beta del servidor de Anthropic que prueba otro modelo si el primero rehusa (campo fallbacks del cuerpo). */
    public const BETA_FALLBACKS = 'server-side-fallback-2026-07-01';

    private AnthropicClient $cliente;
    /** @var array lo de LecturaFactura::configuracion() */
    private array $config;

    /** @param array $config  LecturaFactura::configuracion(): se usan modelo, esfuerzo y fallbacks */
    public function __construct(AnthropicClient $cliente, array $config)
    {
        $this->cliente = $cliente;
        $this->config = $config;
    }

    public function nombre(): string
    {
        return self::NOMBRE;
    }

    public function modelo(): string
    {
        return self::modeloDe($this->config);
    }

    public function tieneLlaves(): bool
    {
        return $this->cliente->tieneClaves();
    }

    public function leePdf(): bool
    {
        return true;
    }

    public function leer(array $pedido, int $presupuestoSeg): array
    {
        $r = $this->cliente->crearMensaje(self::cuerpo($pedido, $this->config), $presupuestoSeg, self::cabecerasExtra($this->config));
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
     * El cuerpo de POST /v1/messages desde el pedido neutro. El archivo va SOLO en el mensaje del usuario; las reglas, en
     * system. Orden de las claves: model, max_tokens, [fallbacks], system, messages, output_config.
     *
     * @param array $pedido  Pedido neutro
     * @param array $config  LecturaFactura::configuracion()
     */
    public static function cuerpo(array $pedido, array $config): array
    {
        $mime = (string) ($pedido['mime'] ?? '');
        $fuente = ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode((string) ($pedido['contenido'] ?? ''))];
        $bloque = $mime === 'application/pdf' ? ['type' => 'document', 'source' => $fuente] : ['type' => 'image', 'source' => $fuente];

        $esfuerzo = (string) ($config['esfuerzo'] ?? LecturaFactura::ESFUERZO_DEFECTO);
        $cuerpo = ['model' => self::modeloDe($config), 'max_tokens' => (int) ($pedido['maxTokens'] ?? LecturaFactura::MAX_TOKENS)];
        if (self::usaFallbacks($config)) {
            $cuerpo['fallbacks'] = 'default';
        }
        $cuerpo['system'] = (string) ($pedido['instrucciones'] ?? '');
        $cuerpo['messages'] = [[
            'role' => 'user',
            'content' => [$bloque, ['type' => 'text', 'text' => LecturaFactura::TEXTO_PEDIDO]],
        ]];
        $cuerpo['output_config'] = [
            'effort' => in_array($esfuerzo, LecturaFactura::ESFUERZOS, true) ? $esfuerzo : LecturaFactura::ESFUERZO_DEFECTO,
            'format' => ['type' => 'json_schema', 'schema' => is_array($pedido['esquema'] ?? null) ? $pedido['esquema'] : []],
        ];
        return $cuerpo;
    }

    /** La cabecera beta de los fallbacks, con el mismo criterio que el campo fallbacks del cuerpo. @return string[] */
    public static function cabecerasExtra(array $config): array
    {
        return self::usaFallbacks($config) ? ['anthropic-beta: ' . self::BETA_FALLBACKS] : [];
    }

    /**
     * Lo que contesto Anthropic, sin su formato: el primer bloque de texto del modelo (los de pensamiento no cuentan),
     * como acabo (refusal = rechazado, max_tokens = cortado) y los tokens de usage (0 si faltan o no son numeros).
     *
     * @return array{texto:?string,termino:string,entrada:int,salida:int}
     */
    public static function resultadoDe(array $respuestaApi): array
    {
        $stop = $respuestaApi['stop_reason'] ?? null;
        $termino = $stop === 'refusal' ? 'rechazado' : ($stop === 'max_tokens' ? 'cortado' : 'normal');
        $texto = null;
        foreach (is_array($respuestaApi['content'] ?? null) ? $respuestaApi['content'] : [] as $bloque) {
            if (is_array($bloque) && ($bloque['type'] ?? null) === 'text' && is_string($bloque['text'] ?? null)) {
                $texto = $bloque['text'];
                break;
            }
        }
        $uso = is_array($respuestaApi['usage'] ?? null) ? $respuestaApi['usage'] : [];
        $entero = static fn ($v): int => is_numeric($v) && $v > 0 ? (int) $v : 0;
        return ['texto' => $texto, 'termino' => $termino, 'entrada' => $entero($uso['input_tokens'] ?? 0), 'salida' => $entero($uso['output_tokens'] ?? 0)];
    }

    private static function modeloDe(array $config): string
    {
        $m = (string) ($config['modelo'] ?? '');
        return $m !== '' ? $m : LecturaFactura::MODELO_DEFECTO;
    }

    /** Fallbacks del servidor de Anthropic: activos salvo que se apaguen y salvo en los modelos Haiku. */
    private static function usaFallbacks(array $config): bool
    {
        return ($config['fallbacks'] ?? true) === true && stripos(self::modeloDe($config), 'haiku') === false;
    }
}
