<?php
require_once(__DIR__ . '/../Database.php');
// El libro de inventario solo hace falta con el interruptor de existencias
// encendido (saveProduct). Un require_once que falla es un fatal que ningun
// try/catch atrapa: con un archivo que no subio (subida parcial) TODO /api/products,
// de TODAS las empresas, respondia un 500 vacio. Como en los otros consumidores
// (facturaController::inventarioModelo, fsInventario), el archivo se comprueba antes.
if (is_file(__DIR__ . '/inventoryModel.php')) {
    require_once(__DIR__ . '/inventoryModel.php');
}
// Los filtros y el orden del listado (GET /api/products) viven en su propia clase, con la misma guarda: sin ese archivo
// (subida parcial) solo se pierde lo nuevo, y el listado sigue siendo el de siempre en lugar de un 500 vacio.
if (is_file(__DIR__ . '/../Utils/ProductListFilters.php')) {
    require_once(__DIR__ . '/../Utils/ProductListFilters.php');
}
// Las reglas del lote (POST|DELETE /api/products/lote) tambien van detras de is_file(): sin ese archivo solo se pierde el lote (el
// controlador contesta que no esta disponible), no todo /api/products.
if (is_file(__DIR__ . '/../Utils/ProductLote.php')) {
    require_once(__DIR__ . '/../Utils/ProductLote.php');
}

/**
 * Catalogo de productos/servicios (tabla `products`, DB del tenant).
 * `indicador_facturacion`: 1=ITBIS 18% (gravado) | 2=16% | 3=Tasa cero | 4=Exento | 0=No facturable.
 * `indicador_bien_servicio`: 1=Bien | 2=Servicio.
 *
 * Inventario: `category_id` (FK categories, opcional) y `warehouse_id` (FK warehouses,
 * obligatorio). Si no se envia warehouse_id al crear, se asigna "Almacén Principal".
 *
 * Existencia (`stock`): con el interruptor «Bloquear ventas sin existencia» de la
 * empresa APAGADO (lo normal) el formulario escribe `products.stock` directo, como
 * siempre. Con el interruptor ENCENDIDO la existencia solo se mueve por el libro
 * (inventoryModel): la que se teclea al CREAR entra como un ajuste INVENTARIO_INICIAL
 * y al EDITAR el campo se ignora. Si el formulario pudiera escribirla sin dejar
 * rastro, el bloqueo de ventas no tendria con que cuadrar.
 */
class productModel
{
    private $conexion;

    public function __construct()
    {
        $this->conexion = Database::getInstance()->getConnection();
    }

    /** SELECT con los nombres de categoria y almacen (no solo los ids). */
    private const SELECT_JOINED =
        'SELECT p.*, c.nombre AS categoria_nombre, w.nombre AS almacen_nombre
           FROM products p
           LEFT JOIN categories c ON c.id = p.category_id
           LEFT JOIN warehouses w ON w.id = p.warehouse_id';

    public function getProducts($id = null)
    {
        try {
            if ($id === null) {
                $stmt = $this->conexion->prepare(self::SELECT_JOINED . ' ORDER BY p.id DESC');
                $stmt->execute();
            } else {
                $stmt = $this->conexion->prepare(self::SELECT_JOINED . ' WHERE p.id = :id');
                $stmt->execute([':id' => (int) $id]);
            }
            return self::existenciasComoNumero($stmt->fetchAll());
        } catch (PDOException $e) {
            // Vacio = "no existe" para quien llama: sin el log, una caida de la
            // DB se confundiria con un producto borrado.
            error_log('[productos] getProducts: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Condiciones del listado, compartidas por la pagina y el conteo: si se
     * escribieran por separado, el total dejaria de cuadrar con las filas y la
     * paginacion mostraria paginas vacias.
     *
     * $filtros es lo que devuelve ProductListFilters::desdeQuery (activo, tipo, existencia, falta, almacen): con [] (o sin
     * la clase, por una subida parcial) no suma ninguna condicion y el listado es el de siempre.
     *
     * @return array{0:string,1:array<string,mixed>} [WHERE (o vacio), parametros]
     */
    private function listFilters($query = null, $categoryId = null, array $filtros = []): array
    {
        $where = [];
        $params = [];
        if ($query !== null && $query !== '') {
            $where[] = '(p.nombre LIKE :query OR p.sku LIKE :query OR p.descripcion LIKE :query
                         OR c.nombre LIKE :query OR w.nombre LIKE :query)';
            $params[':query'] = "%{$query}%";
        }
        // Filtra por la categoria del producto, no por su nombre: `?query=` ya
        // matchea el nombre de la categoria y traeria ademas los productos que
        // la mencionan en su propio nombre o descripcion.
        if ($categoryId !== null && (int) $categoryId > 0) {
            $where[] = 'p.category_id = :category_id';
            $params[':category_id'] = (int) $categoryId;
        }
        if ($filtros && class_exists('ProductListFilters', false)) {
            [$condiciones, $parametrosFiltros] = ProductListFilters::condiciones($filtros, self::inventarioEstricto());
            $where = array_merge($where, $condiciones);
            $params = array_merge($params, $parametrosFiltros);
        }
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }

    /**
     * Una pagina del listado. Sin $filtros (o sin la clase) el orden es el de siempre: lo ultimo creado primero; con
     * ellos, el que pidan (ProductListFilters::orden, que a igual valor desempata por id para que la pagina siguiente no
     * repita ni salte filas).
     */
    public function getProductsPaginated($offset, $limit, $query = null, $categoryId = null, array $filtros = [])
    {
        try {
            [$where, $params] = $this->listFilters($query, $categoryId, $filtros);
            $orden = $filtros && class_exists('ProductListFilters', false)
                ? ProductListFilters::orden($filtros, self::inventarioEstricto())
                : 'ORDER BY p.id DESC';
            $sql = self::SELECT_JOINED . " {$where} {$orden} LIMIT :limit OFFSET :offset";
            $stmt = $this->conexion->prepare($sql);
            foreach ($params as $nombre => $valor) {
                $stmt->bindValue($nombre, $valor, is_int($valor) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            // LIMIT/OFFSET van con bindValue y PARAM_INT: execute() con array los
            // manda como string y MySQL rechaza `LIMIT '100'`.
            $stmt->bindValue(':limit', (int) $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', (int) $offset, PDO::PARAM_INT);
            $stmt->execute();
            return self::existenciasComoNumero($stmt->fetchAll());
        } catch (PDOException $e) {
            error_log('[productos] getProductsPaginated: ' . $e->getMessage());
            return [];
        }
    }

    public function getProductsCount($query = null, $categoryId = null, array $filtros = [])
    {
        try {
            [$where, $params] = $this->listFilters($query, $categoryId, $filtros);
            $sql = 'SELECT COUNT(*) AS total
                      FROM products p
                      LEFT JOIN categories c ON c.id = p.category_id
                      LEFT JOIN warehouses w ON w.id = p.warehouse_id ' . $where;
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch();
            return $row ? (int) $row['total'] : 0;
        } catch (PDOException $e) {
            error_log('[productos] getProductsCount: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Crea el producto.
     *
     * Con el interruptor de existencias de la empresa encendido y una existencia
     * inicial en el formulario, el producto se inserta con stock NULL y esa
     * cantidad se registra por el libro (ajuste INVENTARIO_INICIAL, a nombre del
     * usuario del token), todo en una sola transaccion: si el libro falla, el
     * producto tampoco se crea. En cualquier otro caso el INSERT es el de siempre.
     *
     * Con el interruptor encendido y el archivo del libro (inventoryModel.php) sin
     * subir, se rechaza antes de tocar la base con un texto llano: un producto que
     * naciera sin pasar por el libro dejaria saldo sin movimiento que lo explique.
     *
     * @param ?int $userId el usuario del token, para el ajuste (null = sin usuario)
     * @return array ['success', mensaje, id] | ['error', mensaje]
     */
    public function saveProduct($data, ?int $userId = null)
    {
        try {
            $estricto = self::inventarioEstricto();
            if ($estricto && !class_exists('inventoryModel', false)) {
                error_log('[productos] saveProduct: falta Models/inventoryModel.php (subida incompleta) y el interruptor de existencias esta encendido; el producto no se creo');
                return ['error', 'No se pudo guardar el producto: el control de existencias no está disponible en este momento. '
                    . 'Inténtalo de nuevo más tarde y, si sigue pasando, avisa a soporte.'];
            }
            $warehouseId = $this->resolveWarehouseId($data, null);
            if ($warehouseId === null) {
                // Sin almacen elegido se usa "Almacén Principal"; si no aparece es
                // que no hay almacenes o que lo renombraron. El texto cubre ambos.
                return ['error', 'Elige el almacén del producto. Si no tienes ninguno, créalo primero en Almacenes.'];
            }
            $inicial = self::existenciaInicialDelLibro($data, $estricto);
            // El controlador ya la responde con 422; esto cubre a quien llame al
            // modelo sin pasar por el.
            $problemaInicial = self::problemaExistenciaInicial($data, $estricto);
            if ($problemaInicial !== null) {
                return ['error', $problemaInicial];
            }
            $sql = "INSERT INTO products
                (sku, nombre, descripcion, category_id, warehouse_id, indicador_bien_servicio, indicador_facturacion,
                 precio, precio_2, precio_3, precio_4, costo, unidad_medida, stock, stock_minimo, activo)
                VALUES
                (:sku, :nombre, :descripcion, :category_id, :warehouse_id, :ibs, :ifact,
                 :precio, :precio_2, :precio_3, :precio_4, :costo, :unidad_medida, :stock, :stock_minimo, :activo)";
            $params = $this->bindParams($data, $warehouseId);
            if ($inicial === null) {
                $stmt = $this->conexion->prepare($sql);
                $stmt->execute($params);
                return ['success', 'Product saved', (int) $this->conexion->lastInsertId()];
            }

            // La existencia la pone el libro, no el INSERT: sin esto el producto
            // tendria saldo sin ningun movimiento que lo explique.
            $params[':stock'] = null;
            $this->conexion->beginTransaction();
            try {
                $stmt = $this->conexion->prepare($sql);
                $stmt->execute($params);
                // El id se toma ya: el libro escribe otras filas y lastInsertId()
                // devolveria el id de la ultima.
                $productoId = (int) $this->conexion->lastInsertId();
                // SU conexion y sin transaccion propia (false): el libro corre dentro
                // de esta, asi que un fallo suyo se deshace junto con el producto.
                $res = (new inventoryModel($this->conexion))->crearAjuste([
                    'motivo' => 'INVENTARIO_INICIAL',
                    'nota' => 'Existencia inicial al crear el producto.',
                    // El almacen del producto, no el primero que haya.
                    'warehouse_id' => $warehouseId,
                    'user_id' => $userId,
                    'lineas' => [['product_id' => $productoId, 'tipo' => 'INCREMENTO', 'cantidad' => $inicial]],
                ], false);
                if ($res[0] !== 'success') {
                    $this->conexion->rollBack();
                    // El texto del libro habla de un «ajuste» que quien crea un
                    // producto no pidio, y el producto no se creo: se le dice eso.
                    // Lo que dijo el libro queda en el log.
                    error_log('[productos] saveProduct: el libro no abrio la existencia inicial (' . $inicial . ') y el producto no se creo: ' . $res[1]);
                    return ['error', 'No se pudo guardar el producto con su existencia inicial. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
                }
                $this->conexion->commit();
                return ['success', 'Product saved', $productoId];
            } catch (Throwable $e) {
                if ($this->conexion->inTransaction()) {
                    $this->conexion->rollBack();
                }
                throw $e;
            }
        } catch (PDOException $e) {
            $conflicto = $this->mensajeConflicto($e);
            if ($conflicto !== null) {
                return ['error', $conflicto];
            }
            error_log('[productos] saveProduct: ' . $e->getMessage());
            return ['error', 'No se pudo guardar el producto. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
        }
    }

    /**
     * Actualiza el producto.
     *
     * Con el interruptor de existencias de la empresa encendido, el `stock` que
     * llegue se ignora en silencio y la fila conserva el que tiene (ver
     * existenciaAGuardarEnEdicion); un cliente viejo que lo siga reenviando no se
     * rompe. Ese saldo se lee con FOR UPDATE dentro de una transaccion y el UPDATE
     * va en ella: una venta que se lleva existencia entre la lectura del producto
     * y este UPDATE no queda pisada con el saldo viejo. Apagado, no hay
     * transaccion ni bloqueo: el UPDATE es el de siempre.
     */
    public function updateProduct($id, $data)
    {
        $transaccionPropia = false;
        try {
            $current = $this->getProducts($id);
            if (count($current) === 0) {
                return ['error', 'Este producto ya no existe; puede que otra persona lo haya eliminado. Cierra la ventana y actualiza la lista.'];
            }
            // En update, si no se envia warehouse_id se conserva el actual.
            $warehouseId = $this->resolveWarehouseId($data, (int) $current[0]['warehouse_id']);
            $estricto = self::inventarioEstricto();
            $actual = $current[0]['stock'] ?? null;
            if ($estricto) {
                $this->conexion->beginTransaction();
                $transaccionPropia = true;
                $bloqueo = $this->conexion->prepare('SELECT stock FROM products WHERE id = :id FOR UPDATE');
                $bloqueo->execute([':id' => (int) $id]);
                $fila = $bloqueo->fetch(PDO::FETCH_ASSOC);
                if (!$fila) {
                    // Lo borraron entre la lectura y el bloqueo.
                    $this->conexion->rollBack();
                    $transaccionPropia = false;
                    return ['error', 'Este producto ya no existe; puede que otra persona lo haya eliminado. Cierra la ventana y actualiza la lista.'];
                }
                // El saldo de ahora, ya con lo que movieron las ventas en curso.
                $actual = $fila['stock'] === null ? null : round((float) $fila['stock'], 3);
            }
            $sql = "UPDATE products SET
                sku = :sku, nombre = :nombre, descripcion = :descripcion,
                category_id = :category_id, warehouse_id = :warehouse_id,
                indicador_bien_servicio = :ibs, indicador_facturacion = :ifact,
                precio = :precio, precio_2 = :precio_2, precio_3 = :precio_3, precio_4 = :precio_4,
                costo = :costo, unidad_medida = :unidad_medida,
                stock = :stock, stock_minimo = :stock_minimo, activo = :activo
                WHERE id = :id";
            $stmt = $this->conexion->prepare($sql);
            $params = $this->bindParams($data, $warehouseId);
            $params[':stock'] = self::existenciaAGuardarEnEdicion($estricto, $data->stock ?? null, $actual);
            $params[':id'] = (int) $id;
            $stmt->execute($params);
            if ($transaccionPropia) {
                $this->conexion->commit();
            }
            return ['success', 'Product updated'];
        } catch (PDOException $e) {
            if ($transaccionPropia && $this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
            $conflicto = $this->mensajeConflicto($e);
            if ($conflicto !== null) {
                return ['error', $conflicto];
            }
            error_log('[productos] updateProduct ' . $id . ': ' . $e->getMessage());
            return ['error', 'No se pudo actualizar el producto. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
        }
    }

    /**
     * Fija (o quita, con null) la foto del producto (migracion 032). Devuelve la
     * ruta que tenia, para borrar ese archivo, o false si el producto no existe.
     *
     * @return string|null|false
     */
    public function cambiarImagen(int $id, ?string $imagenPath)
    {
        $stmt = $this->conexion->prepare('SELECT imagen_path FROM products WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($fila === false) {
            return false;
        }
        $stmt = $this->conexion->prepare('UPDATE products SET imagen_path = :p WHERE id = :id');
        $stmt->execute([':p' => $imagenPath, ':id' => $id]);
        return $fila['imagen_path'] !== null && $fila['imagen_path'] !== '' ? (string) $fila['imagen_path'] : null;
    }

    /** El texto de un producto de un lote que no se pudo cambiar porque la base fallo (el detalle queda en el log). */
    private const LOTE_NO_SE_PUDO = 'No se pudo completar el cambio. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.';

    /** Un producto que un lote no elimina porque tiene movimientos de inventario, dicho para una lista (ver motivoDeEliminarEnLote). */
    private const LOTE_CON_MOVIMIENTOS = 'Ya tiene movimientos de inventario (ventas, compras o ajustes), así que no se puede eliminar. Si ya no lo usas, desactívalo.';

    /** Un producto que un lote no elimina porque otra tabla lo referencia, dicho para una lista (ver motivoDeEliminarEnLote). */
    private const LOTE_EN_OTROS_REGISTROS = 'Se usa en otros registros, así que no se puede eliminar. Si ya no lo usas, desactívalo.';

    /**
     * ¿Existe la categoria? El lote (POST /api/products/lote) lo pregunta antes de tocar nada, para contestar «no existe» y no el
     * texto generico de una base que rechaza la llave. false tambien si la consulta falla (el detalle va al log): como en
     * getProducts, un vacio es «no existe» para quien llama.
     */
    public function categoriaExiste(int $id): bool
    {
        try {
            $stmt = $this->conexion->prepare('SELECT id FROM categories WHERE id = :id');
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[productos] categoriaExiste ' . $id . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Cambia o elimina varios productos de una vez (POST y DELETE /api/products/lote). Cada producto va por su cuenta: los que se
     * pudieron vuelven en `ok`; los que no (ya no existen, tienen movimientos de inventario), en `fallidos` con su texto. Es solo
     * base de datos: ni escribe la bitacora ni borra fotos; devuelve los eventos y las rutas, y el controlador los usa.
     *
     * 'actualizar': UNA lectura de los ids pedidos y UN `UPDATE ... WHERE id IN (...)` sobre los que existen, que escribe solo lo
     * que traiga $cambios: `activo` (0 o 1) y `category_id` (un id, o null para quitar la categoria). Es una sola sentencia: se
     * aplica a todos o a ninguno. Quien llama ya comprobo que la categoria existe (categoriaExiste).
     *
     * 'eliminar': UNA lectura de los productos (la fila vieja que guarda la bitacora, y la foto) y cada id que existe por
     * deleteProduct, que ya se niega con un producto que tiene movimientos de inventario; su texto, dicho para una lista
     * (motivoDeEliminarEnLote), es el de ese fallido.
     *
     * Si la lectura o el UPDATE fallan (PDOException) no se cambio nada: se registra en el log, ningun id queda en `ok` y todos los
     * pedidos vuelven en `fallidos` con un texto generico, sin eventos ni fotos. Como este modelo traga los errores de SQL y
     * devuelve vacio, aqui un vacio se leeria como «no habia nada que hacer» o, peor, como un lote aplicado.
     *
     * Usa ProductLote (este archivo la carga detras de is_file()): el controlador comprueba que este antes de llamar.
     *
     * @param string $accion  'actualizar' o 'eliminar'; otra cosa no se hace (todos los ids vuelven en `fallidos`)
     * @param array  $ids     los ids que deja pasar ProductLote::validar (enteros positivos, sin repetidos). Aqui se vuelven a juntar: un
     *                        repetido saldria dos veces en `ok` y dejaria dos entradas de bitacora para el mismo producto
     * @param array  $cambios 'actualizar': los cambios de ProductLote::validar (activo y/o category_id; no se lee nada mas);
     *                        'eliminar': []
     * @return array{ok: list<int>, fallidos: list<array{id: int, error: string}>, eventos: list<array<string, mixed>>, imagenes: list<string>}
     *         ok y fallidos, en el orden en que se pidieron los ids. eventos: uno de AuditLogger::log por cada producto de `ok`
     *         (UPDATE: solo las columnas pedidas, antes y despues; DELETE: la fila vieja entera, como la del DELETE de un solo
     *         producto). imagenes: la foto de los productos que SI se eliminaron y tenian una (la de uno que se queda no sale).
     */
    public function aplicarLote(string $accion, array $ids, array $cambios): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        // Lo que se escribe, normalizado y solo con las dos columnas que un lote puede cambiar. Lo que va al UPDATE y a la bitacora
        // sale de aqui y nunca de las claves de $cambios: una clave de fuera no llega al SQL.
        $nuevos = [];
        if (array_key_exists('activo', $cambios)) {
            $nuevos['activo'] = (int) (bool) $cambios['activo'];
        }
        if (array_key_exists('category_id', $cambios)) {
            $nuevos['category_id'] = $cambios['category_id'] === null ? null : (int) $cambios['category_id'];
        }
        if ($accion !== 'eliminar' && ($accion !== 'actualizar' || $nuevos === [])) {
            error_log('[productos] aplicarLote: pedido que no se puede aplicar (accion ' . $accion . ', cambios ' . json_encode(array_keys($cambios)) . ')');
            return self::loteSinAplicar($ids);
        }
        if ($ids === []) {
            return self::loteSinAplicar([]);
        }

        try {
            // UNA lectura de todos los ids pedidos. Al eliminar trae la fila entera como getProducts (la bitacora de un DELETE
            // guarda la fila vieja y de ella sale la foto); al actualizar, solo lo que hace falta para el antes y el despues.
            $marcas = implode(',', array_fill(0, count($ids), '?'));
            $sql = $accion === 'eliminar'
                ? self::SELECT_JOINED . " WHERE p.id IN ({$marcas})"
                : "SELECT id, activo, category_id FROM products WHERE id IN ({$marcas})";
            $stmt = $this->conexion->prepare($sql);
            foreach ($ids as $i => $id) {
                $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
            }
            $stmt->execute();
            $antes = [];
            foreach (self::existenciasComoNumero($stmt->fetchAll()) as $fila) {
                $antes[(int) $fila['id']] = $fila;
            }
            // particionar quiere los ids sueltos, no las filas: con filas, (int) de un arreglo es 1 y saldria un resultado
            // equivocado sin avisar.
            [$presentes, $noExisten] = ProductLote::particionar($ids, array_keys($antes));
            if ($accion === 'actualizar' && $presentes !== []) {
                $this->escribirLote($presentes, $nuevos);
            }
        } catch (PDOException $e) {
            error_log('[productos] aplicarLote ' . $accion . ': ' . $e->getMessage());
            return self::loteSinAplicar($ids);
        }

        $ok = [];
        $eventos = [];
        $imagenes = [];
        $errores = [];
        foreach ($noExisten as $falla) {
            $errores[$falla['id']] = $falla['error'];
        }
        if ($accion === 'actualizar') {
            $descripcion = self::descripcionDelLote($nuevos);
            foreach ($presentes as $id) {
                $ok[] = $id;
                $eventos[] = self::eventoDeActualizar($id, $antes[$id], $nuevos, $descripcion);
            }
        } else {
            foreach ($presentes as $id) {
                // Cada id por deleteProduct: el que tiene movimientos de inventario se queda y su texto, dicho para una lista, es el del fallido.
                $res = $this->deleteProduct($id);
                if ($res[0] !== 'success') {
                    $errores[$id] = self::motivoDeEliminarEnLote((string) $res[1]);
                    continue;
                }
                $ok[] = $id;
                $eventos[] = [
                    'module' => 'products', 'action' => 'DELETE', 'entity_type' => 'product', 'entity_id' => $id,
                    'old_values' => $antes[$id], 'description' => 'Producto eliminado (en lote).',
                ];
                $foto = $antes[$id]['imagen_path'] ?? null;
                if ($foto !== null && $foto !== '') {
                    $imagenes[] = (string) $foto;
                }
            }
        }
        $fallidos = [];
        foreach ($ids as $id) {
            if (isset($errores[$id])) {
                $fallidos[] = ['id' => $id, 'error' => $errores[$id]];
            }
        }
        return ['ok' => $ok, 'fallidos' => $fallidos, 'eventos' => $eventos, 'imagenes' => $imagenes];
    }

    /**
     * El UPDATE de un lote: UNA sentencia sobre los ids que existen, con solo las columnas de $nuevos (activo y/o category_id,
     * ya normalizadas por aplicarLote). Lanza PDOException si falla; aplicarLote la atrapa.
     */
    private function escribirLote(array $ids, array $nuevos): void
    {
        $sets = [];
        $valores = [];
        if (array_key_exists('activo', $nuevos)) {
            $sets[] = 'activo = ?';
            $valores[] = [$nuevos['activo'], PDO::PARAM_INT];
        }
        if (array_key_exists('category_id', $nuevos)) {
            $sets[] = 'category_id = ?';
            $valores[] = [$nuevos['category_id'], $nuevos['category_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT];
        }
        foreach ($ids as $id) {
            $valores[] = [$id, PDO::PARAM_INT];
        }
        $stmt = $this->conexion->prepare(
            'UPDATE products SET ' . implode(', ', $sets) . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        foreach ($valores as $i => [$valor, $tipo]) {
            $stmt->bindValue($i + 1, $valor, $tipo);
        }
        $stmt->execute();
    }

    /** Un lote que no se hizo: ninguno en `ok` y todos los ids con el texto generico (el motivo queda en el log), sin eventos ni fotos. */
    private static function loteSinAplicar(array $ids): array
    {
        $fallidos = [];
        foreach ($ids as $id) {
            $fallidos[] = ['id' => $id, 'error' => self::LOTE_NO_SE_PUDO];
        }
        return ['ok' => [], 'fallidos' => $fallidos, 'eventos' => [], 'imagenes' => []];
    }

    /**
     * El texto de un producto que un lote no pudo eliminar, dicho para una lista. deleteProduct escribe los suyos para el formulario de
     * UN producto («No puedes eliminar este producto porque...», «...desactívalo y guarda los cambios.»); en el listado salen en un aviso
     * junto al botón «Desactivar esos», y ahí «este producto» y «guarda los cambios» no dicen nada. Cambian solo los dos textos que
     * deleteProduct da para una llave foránea (movimientos de inventario y otros registros, que se reconocen por la frase que los
     * distingue); cualquier otro (ya no existe, la base falló) pasa tal cual. deleteProduct y DELETE /api/products no cambian.
     */
    private static function motivoDeEliminarEnLote(string $texto): string
    {
        if (str_contains($texto, 'movimientos de inventario')) {
            return self::LOTE_CON_MOVIMIENTOS;
        }
        if (str_contains($texto, 'se usa en otros registros')) {
            return self::LOTE_EN_OTROS_REGISTROS;
        }
        return $texto;
    }

    /** El texto de la bitacora de un lote que actualiza, segun lo que se pidio: activado, desactivado, categoria cambiada, o el estado y la categoria juntos. */
    private static function descripcionDelLote(array $nuevos): string
    {
        if (!array_key_exists('activo', $nuevos)) {
            return 'Categoría del producto cambiada (en lote).';
        }
        $estado = $nuevos['activo'] === 1 ? 'activado' : 'desactivado';
        return array_key_exists('category_id', $nuevos)
            ? "Producto {$estado} y categoría cambiada (en lote)."
            : "Producto {$estado} (en lote).";
    }

    /**
     * El evento de bitacora de un producto de un lote que actualiza: solo las columnas pedidas, con lo que valian ($antes es la fila
     * leida antes del UPDATE) y con lo que valen ahora, siempre como entero o null.
     *
     * @return array<string, mixed>
     */
    private static function eventoDeActualizar(int $id, array $antes, array $nuevos, string $descripcion): array
    {
        $viejo = [];
        if (array_key_exists('activo', $nuevos)) {
            $viejo['activo'] = (int) $antes['activo'];
        }
        if (array_key_exists('category_id', $nuevos)) {
            $viejo['category_id'] = $antes['category_id'] === null ? null : (int) $antes['category_id'];
        }
        return [
            'module' => 'products', 'action' => 'UPDATE', 'entity_type' => 'product', 'entity_id' => $id,
            'old_values' => $viejo, 'new_values' => $nuevos, 'description' => $descripcion,
        ];
    }

    public function deleteProduct($id)
    {
        try {
            if (count($this->getProducts($id)) === 0) {
                return ['error', 'Este producto ya no existe; puede que otra persona lo haya eliminado.'];
            }
            $stmt = $this->conexion->prepare("DELETE FROM products WHERE id = :id");
            $stmt->execute([':id' => (int) $id]);
            return ['success', 'Product deleted'];
        } catch (PDOException $e) {
            // En un DELETE el 23000 solo puede ser una FK que lo impide. Hoy la
            // unica sin ON DELETE es inv_mov_product_fk: un producto que ya se
            // vendio, se compro o se ajusto no se borra, porque el kardex
            // perderia su historia. Antes caia en el "no se pudo" generico y el
            // usuario reintentaba sin saber que nunca iba a poder.
            if ((string) $e->getCode() === '23000') {
                $detalle = (string) ($e->errorInfo[2] ?? $e->getMessage());
                if (stripos($detalle, 'inv_mov_product_fk') !== false || stripos($detalle, 'inventory_movements') !== false) {
                    return ['error', 'No puedes eliminar este producto porque ya tiene movimientos de inventario (ventas, compras o ajustes). '
                        . 'Si ya no lo usas, desactívalo y guarda los cambios.'];
                }
                // Otra tabla que lo referencia (una FK futura): mismo consejo.
                error_log('[productos] deleteProduct ' . $id . ' bloqueado por FK: ' . $detalle);
                return ['error', 'No puedes eliminar este producto porque se usa en otros registros. Si ya no lo usas, desactívalo y guarda los cambios.'];
            }
            error_log('[productos] deleteProduct ' . $id . ': ' . $e->getMessage());
            return ['error', 'No se pudo eliminar el producto. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
        }
    }

    /**
     * Texto para el usuario de un 23000 al guardar un producto, o null si no es
     * un conflicto conocido (el llamador lo registra y responde el generico).
     *
     * El SQLSTATE 23000 lo comparten dos casos que se arreglan distinto: el SKU
     * repetido (uk_sku, error 1062) y la categoria o el almacen que ya no
     * existen (FK, error 1452: otra persona los borro con el formulario
     * abierto). Con un solo mensaje para ambos, quien tenia la categoria borrada
     * buscaba un SKU repetido que no existia.
     */
    private function mensajeConflicto(PDOException $e): ?string
    {
        if ((string) $e->getCode() !== '23000') {
            return null;
        }
        $codigo = (int) ($e->errorInfo[1] ?? 0);
        if ($codigo === 1062) {
            return 'Ya hay otro producto con ese SKU. Usa uno diferente.';
        }
        if ($codigo === 1452) {
            // El nombre de la FK viene en el detalle de MySQL y dice cual de los dos falta.
            $detalle = (string) ($e->errorInfo[2] ?? $e->getMessage());
            if (stripos($detalle, 'fk_products_category') !== false) {
                return 'La categoría elegida ya no existe. Elige otra.';
            }
            if (stripos($detalle, 'fk_products_warehouse') !== false) {
                return 'El almacén elegido ya no existe. Elige otro.';
            }
            return 'La categoría o el almacén elegido ya no existe. Elige otro.';
        }
        return null;
    }

    /** id del almacen por defecto ("Almacén Principal"), o null si no existe. */
    private function getDefaultWarehouseId(): ?int
    {
        $stmt = $this->conexion->prepare("SELECT id FROM warehouses WHERE nombre = 'Almacén Principal' LIMIT 1");
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ? (int) $row['id'] : null;
    }

    /** Resuelve el almacen: el enviado, o el fallback (actual en update), o el por defecto. */
    private function resolveWarehouseId($d, ?int $fallback): ?int
    {
        $wid = $d->warehouse_id ?? null;
        if ($wid !== null && $wid !== '' && (int) $wid > 0) {
            return (int) $wid;
        }
        return $fallback ?? $this->getDefaultWarehouseId();
    }

    /**
     * Unidad de medida (codigo DGII) con la que se guarda el producto: la
     * enviada o 43 (Unidad). El controlador juzga los decimales de la
     * existencia con esta misma unidad; si cada uno la resolviera a su manera,
     * se validaria contra una unidad y se guardaria otra.
     */
    public static function unidadDelPayload($d): string
    {
        $u = isset($d->unidad_medida) ? trim((string) $d->unidad_medida) : '';
        return $u === '' ? '43' : $u;
    }

    /**
     * Si la empresa tiene encendido «Bloquear ventas sin existencia»
     * (tenants.inventario_estricto, via TenantResolver). Sin empresa resuelta
     * (instalacion de un solo tenant, scripts) es false. Publica: el controlador
     * lo lee por aqui para no repetir la guarda de class_exists.
     */
    public static function inventarioEstricto(): bool
    {
        // class_exists: el modelo tambien corre en scripts sin empresa resuelta,
        // como inventoryModel.
        return class_exists('TenantResolver', false) && TenantResolver::inventarioEstricto();
    }

    /**
     * La cantidad que se registra por el libro al CREAR un producto: la existencia
     * que trae el formulario, solo con el interruptor encendido, para un Bien
     * (indicador_bien_servicio distinto de 2, como en el INSERT, que por defecto
     * es 1) y si es un numero distinto de 0 una vez redondeada a 3 decimales (lo
     * que guarda la columna; el libro descarta lo que queda en 0). En cualquier
     * otro caso null: nada que registrar y el INSERT queda como hoy.
     *
     * Una cantidad negativa se devuelve tal cual: se rechaza antes de guardar
     * (problemaExistenciaInicial), porque el libro de apertura solo suma.
     *
     * @param object $data el payload del formulario (stdClass del JSON)
     */
    public static function existenciaInicialDelLibro(object $data, bool $estricto): ?float
    {
        if (!$estricto || (int) ($data->indicador_bien_servicio ?? 1) === 2) {
            return null;
        }
        $enviada = $data->stock ?? null;
        if ($enviada === null || $enviada === '' || !is_numeric($enviada)) {
            return null;
        }
        $cantidad = round((float) $enviada, 3);
        return $cantidad === 0.0 ? null : $cantidad;
    }

    /**
     * El problema, para quien llena el formulario, de la existencia con que se
     * abre un producto nuevo; null si no hay ninguno. Hoy uno solo: con el
     * interruptor encendido el libro de apertura solo suma, y un producto que nace
     * en rojo dejaria sin vender lo que el interruptor quiere proteger. El
     * controlador lo responde con 422 (es un dato del formulario) y saveProduct lo
     * vuelve a mirar por si lo llaman sin pasar por el controlador. Con el
     * interruptor apagado, un servicio o sin existencia, no hay problema: el INSERT
     * guarda lo que venga, como siempre.
     *
     * @param object $data el payload del formulario (stdClass del JSON)
     */
    public static function problemaExistenciaInicial(object $data, bool $estricto): ?string
    {
        $inicial = self::existenciaInicialDelLibro($data, $estricto);
        if ($inicial !== null && $inicial < 0) {
            return 'La existencia inicial no puede ser negativa. Escribe 0 o más; para corregir existencias usa Ajuste de inventario.';
        }
        return null;
    }

    /**
     * El stock que escribe el UPDATE de la edicion. Con el interruptor encendido,
     * el que ya tiene el producto: el campo se ignora en silencio (la existencia
     * solo cambia por el libro). Apagado, lo enviado con 3 decimales o null si
     * vino vacio, exactamente como lo calcula bindParams.
     *
     * @param mixed  $enviada el stock del payload (puede faltar, ser texto o null)
     * @param ?float $actual  el stock guardado (null si el producto nunca tuvo)
     */
    public static function existenciaAGuardarEnEdicion(bool $estricto, $enviada, ?float $actual): ?float
    {
        if ($estricto) {
            return $actual;
        }
        return ($enviada === null || $enviada === '') ? null : round((float) $enviada, 3);
    }

    /**
     * El cuerpo que la bitacora guarda como `new_values` de un PUT de producto.
     * Con el interruptor encendido el UPDATE ignora el `stock` enviado y la fila
     * conserva el suyo (existenciaAGuardarEnEdicion): si la bitacora anotara el que
     * mando el cliente, un valor viejo o reenviado se leeria como un cambio de
     * existencia que nunca ocurrio. Por eso lleva el guardado. No se quita el
     * campo: la vista de la bitacora (public/audit_logs.html, OMITTED_BECOMES) lee
     * un `stock` que falta en un UPDATE de products como «se vacio». Apagado, o sin
     * fila guardada, es el cuerpo enviado tal cual, como hoy.
     *
     * @param object $enviados el payload del PUT (no se modifica)
     * @param ?array $guardado la fila de products leida antes de guardar (getProducts)
     */
    public static function nuevosValoresParaBitacora(object $enviados, ?array $guardado, bool $estricto): object
    {
        if (!$estricto || $guardado === null) {
            return $enviados;
        }
        $valores = clone $enviados;
        $valores->stock = $guardado['stock'] ?? null;
        return $valores;
    }

    /**
     * stock y stock_minimo como numero (o null en servicios). Eran INT y el
     * front los recibia como numero; como DECIMAL(15,3) MySQL los devuelve como
     * texto ("12.500") y el front comparaba textos ("10.000" <= "9.000" daba
     * true) o los pintaba tal cual. Mismas claves, solo cambia el tipo.
     */
    private static function existenciasComoNumero(array $filas): array
    {
        foreach ($filas as &$f) {
            foreach (['stock', 'stock_minimo'] as $col) {
                if (array_key_exists($col, $f) && $f[$col] !== null) {
                    $f[$col] = (float) $f[$col];
                }
            }
        }
        unset($f);
        return $filas;
    }

    /** Normaliza el payload (stdClass del JSON) a los parametros del INSERT/UPDATE. */
    private function bindParams($d, int $warehouseId): array
    {
        $str = function ($v) {
            $v = isset($v) ? trim((string) $v) : '';
            return $v === '' ? null : $v;
        };
        // Existencia y minimo con hasta 3 decimales (DECIMAL(15,3), migracion
        // 025). Con (int) cada vez que se guardaba el producto 12,5 m quedaban
        // en 12 sin movimiento en el libro. Que la unidad admita decimales lo
        // valida el controlador antes de llegar aqui.
        $cantidadOrNull = function ($v) {
            return ($v === null || $v === '') ? null : round((float) $v, 3);
        };
        $precioOpcional = function ($v) {
            return ($v === null || $v === '' || !is_numeric($v)) ? null : (float) $v;
        };
        $catId = $d->category_id ?? null;
        return [
            ':sku'           => $str($d->sku ?? null),
            ':nombre'        => trim((string) ($d->nombre ?? '')),
            ':descripcion'   => $str($d->descripcion ?? null),
            ':category_id'   => ($catId === null || $catId === '' || (int) $catId <= 0) ? null : (int) $catId,
            ':warehouse_id'  => $warehouseId,
            ':ibs'           => (int) ($d->indicador_bien_servicio ?? 1),
            ':ifact'         => (int) ($d->indicador_facturacion ?? 1),
            ':precio'        => (float) ($d->precio ?? 0),
            // Listas 2-4: NULL = "no aplica", distinto de 0.00 (precio cero).
            // Por eso no se castea a float lo vacio.
            ':precio_2'      => $precioOpcional($d->precio_2 ?? null),
            ':precio_3'      => $precioOpcional($d->precio_3 ?? null),
            ':precio_4'      => $precioOpcional($d->precio_4 ?? null),
            ':costo'         => (float) ($d->costo ?? 0),
            ':unidad_medida' => self::unidadDelPayload($d),
            ':stock'         => $cantidadOrNull($d->stock ?? null),
            ':stock_minimo'  => $cantidadOrNull($d->stock_minimo ?? null),
            ':activo'        => isset($d->activo) ? (int) (bool) $d->activo : 1,
        ];
    }
}
