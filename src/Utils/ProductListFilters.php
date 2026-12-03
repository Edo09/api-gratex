<?php

/**
 * ProductListFilters — filtros y orden del listado de productos (GET /api/products): lo que el servidor
 * entiende de la URL y el texto SQL de cada condicion y de cada ORDER BY.
 *
 * Parametros. Todo llega como texto; lo que no se entiende se ignora y queda el valor por omision, igual que
 * category_id en el listado de siempre (un filtro que no se entiende no debe vaciar el catalogo sin decir por que):
 *   activo        0 | 1
 *   tipo          lista separada por comas: bien, servicio
 *   existencia    lista: agotado, bajo, disponible, sin_control
 *   falta         lista (productos a los que les falta ese dato): sku, categoria, costo
 *   warehouse_id  entero positivo: el almacen
 *   sort          nombre | precio | costo | existencia
 *   dir           asc | desc (en mayusculas tambien vale)
 *   lista         1 a 4: la lista de precio por la que ordena sort=precio
 * Las listas salen en un orden canonico (el de arriba) y sin repetidos, lleguen como lleguen.
 *
 * Existencia: es la regla de la pantalla (estadoExistencia y armarProducto, en el front). Con el interruptor
 * "Bloquear ventas sin existencia" de la empresa ENCENDIDO ($estricto), un Bien sin dato de stock se ve en 0
 * (agotado) y solo un Servicio sin dato queda sin_control; con el interruptor apagado todo producto sin dato es
 * sin_control. Quien llama pasa $estricto (productModel::inventarioEstricto()).
 *   agotado      stock <= 0 (y, con el interruptor encendido, un Bien sin dato)
 *   bajo         stock > 0, con minimo, y stock <= minimo
 *   disponible   stock > 0 y (sin minimo o stock > minimo)
 *   sin_control  sin dato de stock (con el interruptor encendido, solo un Servicio)
 *
 * Seguridad: ningun texto de la URL llega al SQL. Cada fragmento es un texto literal de esta clase; los unicos
 * valores que viajan son enteros, como parametros enlazados (:f_activo, :f_warehouse); y lo demas se elige de
 * listas fijas, de modo que un valor que no esta en ellas no produce nada.
 *
 * Clase pura: sin base de datos, sin sesion y sin leer la peticion (recibe el arreglo de la URL). Se prueba sin
 * servidor (tools/test_product_list_filters.php).
 */
final class ProductListFilters
{
    /** Las claves de la URL que entiende el listado. */
    public const PARAMETROS = ['activo', 'tipo', 'existencia', 'falta', 'warehouse_id', 'sort', 'dir', 'lista'];

    /** Los valores de cada lista, en el orden canonico. */
    private const TIPOS = ['bien', 'servicio'];
    private const EXISTENCIAS = ['agotado', 'bajo', 'disponible', 'sin_control'];
    private const FALTAS = ['sku', 'categoria', 'costo'];
    private const ORDENES = ['nombre', 'precio', 'costo', 'existencia'];

    /** El id mas grande que cabe en una columna INT(11): un numero mayor no puede ser un almacen. */
    private const ENTERO_MAXIMO = 2147483647;

    /** tipo: indicador_bien_servicio es 1 (Bien) o 2 (Servicio). */
    private const SQL_TIPO = [
        'bien' => 'p.indicador_bien_servicio = 1',
        'servicio' => 'p.indicador_bien_servicio = 2',
    ];

    /** falta: lo que cuenta como "no tiene el dato". */
    private const SQL_FALTA = [
        'sku' => "(p.sku IS NULL OR p.sku = '')",
        'categoria' => 'p.category_id IS NULL',
        'costo' => '(p.costo IS NULL OR p.costo = 0)',
    ];

    /** existencia con el interruptor de existencias apagado: un producto sin dato (stock NULL) es sin_control. */
    private const SQL_EXISTENCIA = [
        'agotado' => 'p.stock <= 0',
        'bajo' => '(p.stock > 0 AND p.stock_minimo IS NOT NULL AND p.stock <= p.stock_minimo)',
        'disponible' => '(p.stock > 0 AND (p.stock_minimo IS NULL OR p.stock > p.stock_minimo))',
        'sin_control' => 'p.stock IS NULL',
    ];

    /** ...y encendido: cambian los dos valores que miran el dato que falta (bajo y disponible ya exigen stock > 0). */
    private const SQL_EXISTENCIA_ESTRICTA = [
        'agotado' => '(p.stock <= 0 OR (p.stock IS NULL AND p.indicador_bien_servicio <> 2))',
        'sin_control' => '(p.stock IS NULL AND p.indicador_bien_servicio = 2)',
    ];

    /**
     * sort=precio: lo que se ordena en cada lista. En las cuatro, NULL y 0 son "sin precio" (en las listas 2 a 4, "la lista
     * no aplica a este producto"): NULLIF los junta y orden() los manda al final, en los dos sentidos. La pantalla muestra
     * "—" para un precio en 0 en cualquiera de las cuatro, y de menor a mayor no puede empezar por lo que no tiene precio.
     * La columna precio (lista 1) es NOT NULL, asi que ahi solo llega el 0; el NULL queda cubierto igual.
     */
    private const SQL_PRECIO = [
        1 => 'NULLIF(p.precio, 0)',
        2 => 'NULLIF(p.precio_2, 0)',
        3 => 'NULLIF(p.precio_3, 0)',
        4 => 'NULLIF(p.precio_4, 0)',
    ];

    /** sort=existencia con el interruptor encendido: un Bien sin dato cuenta como 0 y un Servicio sin dato sigue sin dato. */
    private const SQL_STOCK_VISTO = 'COALESCE(p.stock, CASE WHEN p.indicador_bien_servicio <> 2 THEN 0 END)';

    /** true si la URL trae alguna de las claves del listado, aunque su valor no se entienda. */
    public static function hayParametros(array $get): bool
    {
        foreach (self::PARAMETROS as $clave) {
            if (array_key_exists($clave, $get)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lo que el servidor entiende de la URL: siempre las ocho claves de PARAMETROS, en ese orden.
     *
     * @param array $get la URL ya separada (los valores llegan como texto, o como arreglo si la URL repite la clave con [])
     * @return array{activo: ?int, tipo: list<string>, existencia: list<string>, falta: list<string>, warehouse_id: ?int, sort: ?string, dir: string, lista: int}
     */
    public static function desdeQuery(array $get): array
    {
        $sort = $get['sort'] ?? null;
        $dir = $get['dir'] ?? null;
        return [
            'activo' => self::entero($get['activo'] ?? null, 0, 1),
            'tipo' => self::lista($get['tipo'] ?? null, self::TIPOS),
            'existencia' => self::lista($get['existencia'] ?? null, self::EXISTENCIAS),
            'falta' => self::lista($get['falta'] ?? null, self::FALTAS),
            'warehouse_id' => self::entero($get['warehouse_id'] ?? null, 1, self::ENTERO_MAXIMO),
            'sort' => is_string($sort) && in_array($sort, self::ORDENES, true) ? $sort : null,
            'dir' => is_string($dir) && strtolower($dir) === 'desc' ? 'desc' : 'asc',
            'lista' => self::entero($get['lista'] ?? null, 1, 4) ?? 1,
        ];
    }

    /**
     * Las condiciones de WHERE de los filtros, cada una un fragmento booleano completo para unir con AND.
     * Los filtros de una misma clase se juntan con OR en un solo grupo (existencia: agotado o bajo; falta: sin
     * sku o sin costo); las clases entre si, con AND.
     *
     * @param array $f       lo que devolvio desdeQuery()
     * @param bool  $estricto el interruptor "Bloquear ventas sin existencia" de la empresa (ver la cabecera)
     * @return array{0: list<string>, 1: array<string, int>} [condiciones, parametros enlazados (nombre con los dos puntos => entero)]
     */
    public static function condiciones(array $f, bool $estricto): array
    {
        $condiciones = [];
        $parametros = [];

        $activo = $f['activo'] ?? null;
        if ($activo === 0 || $activo === 1) {
            $condiciones[] = 'p.activo = :f_activo';
            $parametros[':f_activo'] = $activo;
        }
        $almacen = $f['warehouse_id'] ?? null;
        if (is_int($almacen) && $almacen > 0) {
            $condiciones[] = 'p.warehouse_id = :f_warehouse';
            $parametros[':f_warehouse'] = $almacen;
        }

        // Los dos tipos a la vez es lo mismo que ninguno: sin condicion.
        $tipos = self::elegidos($f['tipo'] ?? null, self::TIPOS);
        if (count($tipos) === 1) {
            $condiciones[] = self::SQL_TIPO[$tipos[0]];
        }

        $faltas = [];
        foreach (self::elegidos($f['falta'] ?? null, self::FALTAS) as $dato) {
            $faltas[] = self::SQL_FALTA[$dato];
        }
        if ($faltas) {
            $condiciones[] = '(' . implode(' OR ', $faltas) . ')';
        }

        $sqlExistencia = $estricto ? array_merge(self::SQL_EXISTENCIA, self::SQL_EXISTENCIA_ESTRICTA) : self::SQL_EXISTENCIA;
        $existencias = [];
        foreach (self::elegidos($f['existencia'] ?? null, self::EXISTENCIAS) as $valor) {
            $existencias[] = $sqlExistencia[$valor];
        }
        if ($existencias) {
            $condiciones[] = '(' . implode(' OR ', $existencias) . ')';
        }

        return [$condiciones, $parametros];
    }

    /**
     * El ORDER BY completo. Sin sort (o con uno que no se entiende) es el listado de siempre: lo ultimo creado
     * primero. Con sort, el dato que no existe (NULL; en sort=precio, de las cuatro listas, tambien el 0) va al final en
     * los dos sentidos, y a igual valor manda el id descendente, para que la pagina siguiente no repita ni salte.
     * Un costo 0 no es "sin dato": es un valor y se ordena como cualquier otro (para buscarlos esta falta=costo).
     *
     * @param array $f        lo que devolvio desdeQuery()
     * @param bool  $estricto el interruptor "Bloquear ventas sin existencia" de la empresa (solo cambia sort=existencia)
     */
    public static function orden(array $f, bool $estricto): string
    {
        $sentido = ($f['dir'] ?? null) === 'desc' ? 'DESC' : 'ASC';
        $sort = $f['sort'] ?? null;

        if ($sort === 'nombre') {
            return 'ORDER BY p.nombre ' . $sentido . ', p.id DESC';
        }
        if ($sort === 'costo') {
            $expresion = 'p.costo';
        } elseif ($sort === 'precio') {
            $lista = $f['lista'] ?? null;
            $expresion = is_int($lista) && isset(self::SQL_PRECIO[$lista]) ? self::SQL_PRECIO[$lista] : self::SQL_PRECIO[1];
        } elseif ($sort === 'existencia') {
            $expresion = $estricto ? self::SQL_STOCK_VISTO : 'p.stock';
        } else {
            return 'ORDER BY p.id DESC';
        }
        return 'ORDER BY (' . $expresion . ' IS NULL), ' . $expresion . ' ' . $sentido . ', p.id DESC';
    }

    /**
     * Un entero entre $min y $max. Se entiende el texto de digitos tal cual ("3"; no "03", "+3", "3.0" ni " 3") y
     * un entero de PHP; todo lo demas es null.
     */
    private static function entero($crudo, int $min, int $max): ?int
    {
        if (is_string($crudo) && preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $crudo) === 1) {
            $crudo = (int) $crudo;
        }
        return is_int($crudo) && $crudo >= $min && $crudo <= $max ? $crudo : null;
    }

    /** Una lista separada por comas, ya en orden canonico y solo con valores de $canonicos; si no es texto, vacia. */
    private static function lista($crudo, array $canonicos): array
    {
        return self::elegidos(is_string($crudo) ? explode(',', $crudo) : null, $canonicos);
    }

    /** De $canonicos, los que estan en $dados, en el orden canonico y sin repetir; si $dados no es un arreglo, ninguno. */
    private static function elegidos($dados, array $canonicos): array
    {
        if (!is_array($dados)) {
            return [];
        }
        return array_values(array_filter($canonicos, static fn (string $valor): bool => in_array($valor, $dados, true)));
    }
}
