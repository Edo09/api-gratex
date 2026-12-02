<?php

/**
 * ProductLote — las reglas del pedido de POST|DELETE /api/products/lote (cambiar o eliminar varios productos a la
 * vez): que ids y que cambios se aceptan, y cuales de los ids pedidos ya no existen. Aqui no se escribe nada.
 *
 * El pedido (el cuerpo ya leido: un objeto, un arreglo o null; cualquier otra cosa se trata como null):
 *   ids          lista de 1 a 200 ids de producto, enteros positivos. Tiene que ser una lista (un arreglo de JSON):
 *                un objeto no lo es, lo lea el servidor como objeto o como arreglo. Los repetidos se juntan en el
 *                primero y el tope cuenta los distintos: 201 entradas que son 150 ids son 150.
 *   activo       0 | 1 | true | false | "0" | "1"    (solo al actualizar)
 *   category_id  null (quita la categoria) o un id de categoria    (solo al actualizar)
 * Al actualizar tiene que venir al menos uno de los dos cambios, y a `cambios` no llega nada mas. Al eliminar solo
 * cuentan los ids: lo demas se ignora y `cambios` sale vacio.
 *
 * Un id (de producto o de categoria) es un entero de PHP o un texto de digitos tal cual ("3"; no "03", "+3", "3.0" ni
 * " 3") de 1 a 2147483647, lo que cabe en una columna INT(11). Un decimal, aunque sea entero (2.0), un booleano o null
 * no son un id. Es la misma regla de warehouse_id en ProductListFilters.
 *
 * Una clave "viene" si esta en el cuerpo, aunque valga null: category_id en null es "quita la categoria", no "no
 * mandaron nada", y activo en null viene y no es valido. Por eso se mira la clave y no isset().
 *
 * Si el pedido tiene varios errores se contesta el primero, en este orden: la accion; ids (que haya, que cada uno sea
 * valido y, juntados los repetidos, el tope); activo; category_id; que haya algo que cambiar. Un id malo rechaza todo
 * el pedido: nunca se contesta una lista de ids a medias.
 *
 * Clase pura: sin base de datos, sin sesion y sin leer la peticion (recibe el cuerpo ya leido). Se prueba sin
 * servidor (tools/test_product_lote.php).
 */
final class ProductLote
{
    /** Los productos que caben en un pedido (ids distintos). */
    public const MAX_IDS = 200;

    /** Los textos que lee la persona: llegan tal cual a la respuesta 422 y a cada fallido. */
    public const MSG_SIN_IDS = 'Elige al menos un producto.';
    public const MSG_IDS_INVALIDOS = 'Los productos elegidos no son válidos.';
    public const MSG_DEMASIADOS = 'Puedes elegir hasta ' . self::MAX_IDS . ' productos a la vez.';
    public const MSG_ESTADO = 'El estado tiene que ser activo o inactivo.';
    public const MSG_CATEGORIA = 'La categoría elegida no es válida. Elige otra de la lista.';
    public const MSG_NADA_QUE_CAMBIAR = 'No hay nada que cambiar: manda «activo» o «category_id».';
    public const MSG_ACCION = 'No se reconoce lo que se quiere hacer con los productos.';
    public const MSG_NO_EXISTE = 'Este producto ya no existe; puede que otra persona lo haya eliminado.';

    /** El id mas grande que cabe en una columna INT(11): un numero mayor no puede ser un producto ni una categoria. */
    private const ENTERO_MAXIMO = 2147483647;

    /**
     * Lo que se acepta de un pedido de lote: los ids y, al actualizar, los cambios.
     *
     * @param string $accion 'actualizar' o 'eliminar'. Otra cosa es un error de quien llama: se contesta como error
     *                       (no se lanza nada).
     * @param mixed  $cuerpo el cuerpo ya leido: stdClass, arreglo o null (otro tipo cuenta como null). Un objeto y un
     *                       arreglo con lo mismo dan lo mismo.
     * @return array{ok: true, ids: list<int>, cambios: array{activo?: int, category_id?: ?int}}|array{ok: false, error: string}
     *         ids: enteros, sin repetidos, en el orden en que llegaron. cambios: solo lo que vino, activo primero.
     */
    public static function validar(string $accion, $cuerpo): array
    {
        if ($accion !== 'actualizar' && $accion !== 'eliminar') {
            return self::rechazo(self::MSG_ACCION);
        }

        [$hayIds, $crudos] = self::clave($cuerpo, 'ids');
        if (!$hayIds || !is_array($crudos) || $crudos === [] || !array_is_list($crudos)) {
            return self::rechazo(self::MSG_SIN_IDS);
        }

        // Cada elemento tiene que ser un id, aunque sobren (un id malo rechaza todo el pedido); los repetidos se
        // juntan en el primero, y solo despues se cuentan contra el tope.
        $ids = [];
        $vistos = [];
        foreach ($crudos as $crudo) {
            $id = self::entero($crudo);
            if ($id === null) {
                return self::rechazo(self::MSG_IDS_INVALIDOS);
            }
            if (!isset($vistos[$id])) {
                $vistos[$id] = true;
                $ids[] = $id;
            }
        }
        if (count($ids) > self::MAX_IDS) {
            return self::rechazo(self::MSG_DEMASIADOS);
        }

        if ($accion === 'eliminar') {
            return ['ok' => true, 'ids' => $ids, 'cambios' => []];
        }

        $cambios = [];
        [$hayActivo, $activo] = self::clave($cuerpo, 'activo');
        if ($hayActivo) {
            $estado = self::estado($activo);
            if ($estado === null) {
                return self::rechazo(self::MSG_ESTADO);
            }
            $cambios['activo'] = $estado;
        }
        [$hayCategoria, $categoria] = self::clave($cuerpo, 'category_id');
        if ($hayCategoria) {
            if ($categoria !== null) {
                $categoria = self::entero($categoria);
                if ($categoria === null) {
                    return self::rechazo(self::MSG_CATEGORIA);
                }
            }
            $cambios['category_id'] = $categoria;
        }
        if ($cambios === []) {
            return self::rechazo(self::MSG_NADA_QUE_CAMBIAR);
        }
        return ['ok' => true, 'ids' => $ids, 'cambios' => $cambios];
    }

    /**
     * De los ids pedidos, los que existen y los que ya no, en el orden en que se pidieron.
     *
     * @param array $pedidos    los ids que dejo pasar validar() (enteros, sin repetidos)
     * @param array $existentes los ids que de verdad estan en la tabla; de la base pueden llegar como texto ("5"), y
     *                          se comparan como enteros
     * @return array{0: list<int>, 1: list<array{id: int, error: string}>} [los que existen, los que ya no: cada uno con su texto]
     */
    public static function particionar(array $pedidos, array $existentes): array
    {
        $hay = [];
        foreach ($existentes as $id) {
            $hay[(int) $id] = true;
        }

        $presentes = [];
        $fallidos = [];
        foreach ($pedidos as $pedido) {
            $id = (int) $pedido;
            if (isset($hay[$id])) {
                $presentes[] = $id;
            } else {
                $fallidos[] = ['id' => $id, 'error' => self::MSG_NO_EXISTE];
            }
        }
        return [$presentes, $fallidos];
    }

    /** La respuesta de un pedido rechazado: solo ok y el texto. */
    private static function rechazo(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }

    /**
     * Si el cuerpo trae la clave y lo que vale. Mira la clave, no isset(): una clave en null viene.
     *
     * @param mixed $cuerpo stdClass, arreglo o null (otro tipo no trae nada)
     * @return array{0: bool, 1: mixed} [la clave viene, su valor]
     */
    private static function clave($cuerpo, string $clave): array
    {
        if ($cuerpo instanceof stdClass) {
            return property_exists($cuerpo, $clave) ? [true, $cuerpo->{$clave}] : [false, null];
        }
        if (is_array($cuerpo)) {
            return array_key_exists($clave, $cuerpo) ? [true, $cuerpo[$clave]] : [false, null];
        }
        return [false, null];
    }

    /**
     * Un id: de 1 a ENTERO_MAXIMO. Se entiende el texto de digitos tal cual ("3"; no "03", "+3", "3.0" ni " 3") y un
     * entero de PHP; todo lo demas (un decimal, un booleano, null, una lista) es null.
     */
    private static function entero($crudo): ?int
    {
        if (is_string($crudo) && preg_match('/^[1-9][0-9]{0,9}$/D', $crudo) === 1) {
            $crudo = (int) $crudo;
        }
        return is_int($crudo) && $crudo >= 1 && $crudo <= self::ENTERO_MAXIMO ? $crudo : null;
    }

    /** El estado: 0 o 1 si es uno de 0, 1, true, false, "0" o "1" (igualdad estricta, y no 1.0 ni "true"); si no, null. */
    private static function estado($crudo): ?int
    {
        if (!in_array($crudo, [0, 1, true, false, '0', '1'], true)) {
            return null;
        }
        return $crudo === 1 || $crudo === true || $crudo === '1' ? 1 : 0;
    }
}
