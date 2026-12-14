<?php
/**
 * IaProveedor — Lo que la lectura de facturas por foto le pide a un proveedor de IA (Anthropic, OpenAI, Gemini o uno
 * compatible con OpenAI): recibe el PEDIDO NEUTRO y devuelve el RESULTADO NEUTRO. Cada adaptador traduce al dialecto de su
 * proveedor y se ocupa de SUS llaves (la primera y, si no sirve, la siguiente). No valida lo que el modelo dijo (eso es de
 * LecturaFactura::interpretarTexto) ni decide pasar al siguiente proveedor (eso es de LecturaFacturaCadena).
 *
 * Origen (2026-12-13, docs/specs/ia-varios-proveedores.md): la lectura dejo de estar atada a Anthropic.
 *
 * Pedido neutro (LecturaFactura::pedidoNeutro):
 *   ['mime' => 'image/jpeg'|'image/png'|'image/webp'|'application/pdf', 'contenido' => bytes (sin base64),
 *    'instrucciones' => string, 'esquema' => array, 'maxTokens' => int]
 *
 * Resultado neutro de leer():
 *   el proveedor dio un 2xx (aunque no sirva lo que dijo):
 *     ['ok' => true, 'status' => int, 'texto' => ?string (el JSON que escribio el modelo), 'termino' => 'normal'|'cortado'|'rechazado',
 *      'entrada' => int, 'salida' => int (tokens), 'llave' => int (posicion, desde 1, de la que respondio), 'intentos' => array]
 *   ninguna llave dio un 2xx:
 *     ['ok' => false, 'codigo' => 'SIN_LLAVES'|'PEDIDO_INVALIDO'|'FALLARON_TODAS'|'SIN_TIEMPO', 'status' => int (0 = sin respuesta),
 *      'error' => string (para soporte: nunca una llave entera), 'intentos' => array]
 *   'intentos' son los de las llaves que fallaron antes, como en AnthropicClient:
 *     ['llave' => n, 'termina_en' => string, 'status' => int, 'tipo' => ?string, 'mensaje' => ?string, 'request_id' => ?string]
 *
 * Privacidad: el archivo y lo que leyo el modelo viven solo en la memoria de la peticion; del log salen proveedor, modelo,
 * terminacion de la llave, HTTP, tipo y codigo, nunca una llave entera, el cuerpo del pedido ni el de la respuesta.
 */
interface IaProveedor
{
    /** 'anthropic', 'openai', 'gemini', 'groq'...: el nombre de IA_PROVEEDORES, en minusculas. */
    public function nombre(): string;

    public function modelo(): string;

    /** ¿Tiene al menos una llave? Un proveedor sin llaves no se usa. */
    public function tieneLlaves(): bool;

    /** ¿Lee PDF? Si no, la cadena solo le manda fotos. */
    public function leePdf(): bool;

    /**
     * @param array $pedido  Pedido neutro
     * @param int $presupuestoSeg  segundos para TODAS las llaves de este proveedor juntas
     * @return array  Resultado neutro; nunca lanza por un fallo del proveedor
     */
    public function leer(array $pedido, int $presupuestoSeg): array;
}
