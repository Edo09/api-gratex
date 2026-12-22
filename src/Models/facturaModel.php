<?php
require_once(__DIR__ . '/../Database.php');
require_once(__DIR__ . '/../AmbienteResolver.php');
require_once(__DIR__ . '/ReporteVentasModel.php');
require_once(__DIR__ . '/ncfModel.php');
require_once(__DIR__ . '/../Utils/FacturacionElectronica/EstadosEcf.php');
require_once(__DIR__ . '/../Utils/FacturacionElectronica/EcfNumeroOcupadoException.php');
require_once(__DIR__ . '/../Utils/FacturacionElectronica/EcfVentaRepetidaException.php');
require_once(__DIR__ . '/../Utils/FacturaSimpleAjustes.php');
require_once(__DIR__ . '/../Utils/Cuentas/CuentaGuardas.php');

class facturaModel
{
    private $conexion;

    /**
     * Tercer elemento de ['error', mensaje, codigo] cuando la factura simple no
     * existe. facturaSimpleController decide el 404 por este codigo y no por el
     * texto, para que el mensaje se pueda reescribir sin romper nada.
     */
    public const ERROR_NO_ENCONTRADA = 'no_encontrada';

    /** La factura simple desaparecio entre que se abrio y se guardo/elimino. */
    public const MSG_SIMPLE_YA_NO_EXISTE = 'Esta factura ya no existe. Puede que la hayan eliminado; vuelve al listado.';

    /**
     * Tercer elemento de ['error', mensaje, codigo] cuando la factura simple es una
     * venta del POS (pos_idempotency_key no nulo): facturaSimpleController responde 409.
     */
    public const ERROR_VENTA_POS = 'venta_pos';

    /** La factura simple tiene abonos en Por cobrar: el cambio o el borrado no se hace (CuentaGuardas). */
    public const ERROR_CUENTA_CON_ABONOS = 'cuenta_con_abonos';

    /**
     * Una factura simple con la clave de idempotencia del POS es la venta de respaldo
     * del POS (el e-CF no se pudo generar). Su movimiento de caja, su inventario y su
     * clave dependen de ella: editarla o eliminarla desde "Facturas simples" los
     * dejaria desfasados (la caja cuenta una venta que ya no existe, el reintento de
     * la clave crearia otra venta).
     */
    public const MSG_SIMPLE_VENTA_POS = 'Esta factura viene de una venta del POS y no se puede editar ni eliminar.';

    /**
     * Decimales de cantidad de una factura simple: los de
     * factura_items.quantity DECIMAL(12,3). No va a la DGII, asi que no la ata
     * el limite de 2 del e-CF (EcfItemMapper::DECIMALES_CANTIDAD).
     */
    public const DECIMALES_CANTIDAD_SIMPLE = 3;

    /** Tipos e-CF que modifican otro comprobante: nota de debito y de credito. */
    public const TIPOS_NOTA = ['33', '34'];

    /**
     * Estados en que una nota E33/E34 cuenta contra la factura que modifica:
     * los que la DGII tiene (aceptada o en proceso) y los en vuelo
     * (EstadosEcf::EN_VUELO: guardada antes de enviar, sin respuesta todavia).
     * Una nota en vuelo reserva saldo, para que no salga una segunda nota sobre
     * el mismo monto mientras la primera no se resuelve, y sale vinculada en el
     * listado y el detalle; el frontend la marca "sin confirmar". Una en ERROR
     * o NO_ENCONTRADO (o su intento archivado) no llego a valer. Lo usan
     * sqlReferencia() (saldo para una nota nueva) y vincularNotas() (listado y
     * detalle), para que pantalla y emision cuenten las mismas notas.
     */
    public const ESTADOS_NOTA_VIGENTE = ['ACEPTADO', 'ACEPTADO_CONDICIONAL', 'EN_PROCESO', 'ENVIADO', ...EstadosEcf::EN_VUELO];

    /**
     * Set de pruebas DGII re-corrido en certecf (reservarFacturaECF): segundos
     * desde la reserva (meta 'desde') a partir de los cuales una fila
     * PENDIENTE_ENVIO ya no puede seguir enviandose: su peticion murio sin
     * marcarla. Es la regla de 5 minutos del procedimiento manual de
     * docs/integrations/dgii-ecf.md ("Resolver una factura sin confirmar").
     */
    public const SET_PRUEBAS_PENDIENTE_VIEJA_SEG = 300;

    public function __construct()
    {
        $this->conexion = Database::getInstance()->getConnection();
    }

    public function getFacturas($id = null)
    {
        try {
            if ($id == null) {
                $sql = "SELECT f.*, cl.client_name, cl.company_name FROM facturas f LEFT JOIN clients cl ON f.client_id = cl.id";
                $stmt = $this->conexion->prepare($sql);
                $stmt->execute();
                $facturas = $stmt->fetchAll();
            } else {
                $sql = "SELECT f.*, cl.client_name, cl.company_name FROM facturas f LEFT JOIN clients cl ON f.client_id = cl.id WHERE f.id = :id";
                $stmt = $this->conexion->prepare($sql);
                $stmt->execute([':id' => $id]);
                $facturas = $stmt->fetchAll();
            }
            // Add concatenated description for each factura
            foreach ($facturas as &$factura) {
                $factura['description'] = $this->getFacturaItemsDescription($factura['id']);
            }
            return $facturas;
        } catch (PDOException $e) {
            return [];
        }
    }

    public function saveFactura($no_factura, $date, $client_id, $client_name, $total, $NCF)
    {
        try {
            $sql = "INSERT INTO facturas(no_factura, date, client_id, client_name, total, NCF) VALUES(:no_factura, :date, :client_id, :client_name, :total, :NCF)";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([
                ':no_factura' => $no_factura,
                ':date' => $date,
                ':client_id' => $client_id,
                ':client_name' => $client_name,
                ':total' => $total,
                ':NCF' => $NCF
            ]);
            return ['success', 'Factura saved'];
        } catch (PDOException $e) {
            return ['error', 'Failed to save factura'];
        }
    }
        public function getFacturaItemsDescription($factura_id)
    {
        try {
            $sql = "SELECT description FROM factura_items WHERE factura_id = :factura_id ORDER BY id ASC";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([':factura_id' => $factura_id]);
            $descriptions = array_map(function($row) { return $row['description']; }, $stmt->fetchAll());
            return implode("\n", $descriptions);
        } catch (PDOException $e) {
            return '';
        }
    }

    /**
     * Get full item details for a factura
     * @param int $factura_id Factura ID
     * @param bool $estricto true: un fallo de lectura se propaga (PDOException) en vez de devolver [].
     *                       Lo usa updateFacturaSimple para el Subtotal de los cargos y abonos: con [] el
     *                       Total quedaria en solo los cargos y se guardaria asi.
     * @return array Array of items with id, description, amount, quantity, subtotal
     */
    public function getFacturaItems($factura_id, bool $estricto = false)
    {
        try {
            // SELECT *: trae isr_retencion_porcentaje e isr_retenido (migracion 044) cuando la base los
            // tiene, y sigue leyendo en un tenant que aun no la corrio (una lista fija lo dejaria sin lineas).
            $sql = "SELECT * FROM factura_items WHERE factura_id = :factura_id ORDER BY id ASC";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([':factura_id' => $factura_id]);
            return $stmt->fetchAll();
        } catch (PDOException $e) {
            if ($estricto) {
                throw $e;
            }
            return [];
        }
    }
    public function saveFacturaWithItems($no_factura, $date, $client_id, $client_name, $total, $NCF, $items, $user_id = null)
    {
        try {
            $this->conexion->beginTransaction();
            $sql = "INSERT INTO facturas(no_factura, date, client_id, client_name, total, NCF, user_id) VALUES(:no_factura, :date, :client_id, :client_name, :total, :NCF, :user_id)";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([
                ':no_factura' => $no_factura,
                ':date' => $date,
                ':client_id' => $client_id,
                ':client_name' => $client_name,
                ':total' => $total,
                ':NCF' => $NCF,
                ':user_id' => $user_id
            ]);
            $factura_id = $this->conexion->lastInsertId();
            $sql_item = "INSERT INTO factura_items(factura_id, description, amount, quantity, subtotal) VALUES(:factura_id, :description, :amount, :quantity, :subtotal)";
            $stmt_item = $this->conexion->prepare($sql_item);
            foreach ($items as $item) {
                $subtotal = $item->amount * $item->quantity;
                $stmt_item->execute([
                    ':factura_id' => $factura_id,
                    ':description' => $item->description,
                    ':amount' => $item->amount,
                    ':quantity' => $item->quantity,
                    ':subtotal' => $subtotal
                ]);
            }
            $this->conexion->commit();

            // --- PDF Generation and Email Sending ---
            require_once(__DIR__ . '/../Utils/FacturaPdfGenerator.php');

            // Fetch full factura data with items
            $facturaData = $this->getFacturas($factura_id);
            if ($facturaData && isset($facturaData[0])) {
                $facturaForPdf = $facturaData[0];
                $facturaForPdf['items'] = $this->getFacturaItems($factura_id);
                $facturaForPdf['NCF'] = $NCF;
                $facturaForPdf['no_factura'] = $no_factura;

                // Generate PDF and save to facturas/<tenant_id>/ (los numeros se
                // repiten entre tenants)
                require_once(__DIR__ . '/../Utils/TenantMail.php');
                $pdfPath = TenantMail::carpetaPdf(TenantMail::tenantActual(), 'facturas');
                $pdfFile = $pdfPath . 'Factura_' . $no_factura . '.pdf';
                $pdfContent = generateFacturaPdf($facturaForPdf, null, 'S');
                file_put_contents($pdfFile, $pdfContent);

                // Send email with PDF attached
                $clientEmail = '';
                $clientSql = "SELECT email FROM clients WHERE id = :id";
                $clientStmt = $this->conexion->prepare($clientSql);
                $clientStmt->execute([':id' => $client_id]);
                $clientRow = $clientStmt->fetch();
                if ($clientRow && !empty($clientRow['email'])) {
                    $clientEmail = $clientRow['email'];
                }

                // Identidad del tenant (TenantMail): Gratex como siempre; otro
                // tenant desde su emisor_config.correo y sin copias a Gratex.
                $remitente = TenantMail::remitenteDelTenant();
                $to = TenantMail::destinatarios(TenantMail::tenantActual(), $clientEmail, TenantMail::COPIAS_GRATEX_DOCUMENTOS);
                $subject = 'Factura anexa';
                $htmlContent = '<p>Estimado cliente:<br/> Su Factura <b>' . $no_factura . '</b> se encuentra anexa a este mensaje.</p>';

                $headers = $remitente !== null ? TenantMail::cabeceraFrom($remitente) : '';
                $headers .= "MIME-Version: 1.0\r\n";
                $semi_rand = md5(time());
                $mime_boundary = "==Multipart_Boundary_x{$semi_rand}x";
                $headers .= "Content-Type: multipart/mixed;\r\n boundary=\"{$mime_boundary}\"";

                $message = "--{$mime_boundary}\r\n";
                $message .= "Content-Type: text/html; charset=\"UTF-8\"\r\n";
                $message .= "Content-Transfer-Encoding: 7bit\r\n\r\n";
                $message .= $htmlContent . "\r\n\r\n";

                if (!empty($pdfFile) && is_file($pdfFile)) {
                    $fp = fopen($pdfFile, 'rb');
                    $data = fread($fp, filesize($pdfFile));
                    fclose($fp);
                    $data = chunk_split(base64_encode($data));
                    $message .= "--{$mime_boundary}\r\n";
                    $message .= "Content-Type: application/octet-stream; name=\"" . basename($pdfFile) . "\"\r\n";
                    $message .= "Content-Description: " . basename($pdfFile) . "\r\n";
                    $message .= "Content-Disposition: attachment; filename=\"" . basename($pdfFile) . "\"; size=" . filesize($pdfFile) . ";\r\n";
                    $message .= "Content-Transfer-Encoding: base64\r\n\r\n";
                    $message .= $data . "\r\n\r\n";
                }
                $message .= "--{$mime_boundary}--\r\n";
                // Envio desactivado. Si se reactiva: sin remitente (tenant sin
                // correo) o sin destinatarios no se manda.
                // if ($remitente !== null && $to !== '') {
                //     @mail($to, $subject, $message, $headers, TenantMail::parametroEnvelope($remitente));
                // }
            }

            return ['success', [
                'factura_id' => $factura_id,
                'no_factura' => $no_factura,
                'total' => $total
            ]];
        } catch (PDOException $e) {
            $this->conexion->rollBack();
            return ['error', 'Failed to save factura and items'];
        }
    }

    public function updateFactura($id, $no_factura, $date, $client_id, $client_name, $total, $NCF, $user_id = null)
    {
        try {
            $sql = "UPDATE facturas SET no_factura = :no_factura, date = :date, client_id = :client_id, client_name = :client_name, total = :total, NCF = :NCF, user_id = :user_id WHERE id = :id";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([
                ':id' => $id,
                ':no_factura' => $no_factura,
                ':date' => $date,
                ':client_id' => $client_id,
                ':client_name' => $client_name,
                ':total' => $total,
                ':NCF' => $NCF,
                ':user_id' => $user_id
            ]);
            return ['success', 'Factura updated'];
        } catch (PDOException $e) {
            return ['error', 'Failed to update factura'];
        }
    }

    public function deleteFactura($id)
    {
        try {
            $sql = "DELETE FROM facturas WHERE id = :id";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([':id' => $id]);
            return ['success', 'Factura deleted'];
        } catch (PDOException $e) {
            return ['error', 'Failed to delete factura'];
        }
    }

    // =========================================================================
    // CRUD de facturas NO electronicas (no e-CF).
    // Una factura simple es la que tiene `tipo_ecf IS NULL`: una factura interna
    // que NO se emitio a la DGII. Todos los metodos filtran/validan por ese
    // discriminador para no tocar nunca un e-CF emitido.
    // =========================================================================

    /**
     * Normaliza las lineas recibidas a la forma de factura_items.
     * @param array $items Lineas crudas (description, quantity, amount, ...)
     * @return array Lineas normalizadas listas para insertar
     */
    /**
     * Normaliza las lineas de una factura simple al formato que se persiste y
     * que entiende el generador de PDF. Publica a proposito: el preview del
     * controller la usa tal cual, porque una vista previa que no pase por las
     * mismas reglas que el guardado deja de parecerse al documento final.
     *
     * Una factura simple NO lleva ITBIS: es un documento interno, no se emite a
     * la DGII y no entra en el 606/607. `itbis_amount` se fija en 0 (la columna
     * es comun con el e-CF) y no se deriva de ninguna tasa.
     */
    public function normalizeSimpleItems(array $items): array
    {
        $normalized = [];
        // La unidad de una linea del catalogo es la del producto: el formulario
        // de la factura simple no la manda, y sin esto todo se guardaba (e
        // imprimia) como "Unidad" (43), aunque fueran metros o kilos.
        $unidadesProducto = $this->unidadesDeProductos(
            array_map(static fn($it) => ((array) $it)['product_id'] ?? null, $items)
        );
        foreach ($items as $raw) {
            $raw = (array) $raw;
            // Cantidad a 3 decimales y precio a 4: lo que guardan
            // factura_items.quantity DECIMAL(12,3) y amount DECIMAL(18,4). Asi el
            // subtotal se calcula con lo mismo que queda en la base (y que ve la
            // vista previa). La cantidad ya llego validada
            // (problemaCantidadesSimples): esto solo limpia el ruido binario.
            $quantity = round((float) ($raw['quantity'] ?? $raw['cantidad'] ?? 1), self::DECIMALES_CANTIDAD_SIMPLE);
            $amount = round((float) ($raw['amount'] ?? $raw['precio_unitario'] ?? 0), 4);
            // Descuento en MONTO, acotado a [0, bruto]. El subtotal va neto de el.
            $bruto = round($quantity * $amount, 2);
            $descuento = isset($raw['descuento_monto']) && is_numeric($raw['descuento_monto'])
                ? max(0.0, min($bruto, round((float) $raw['descuento_monto'], 2)))
                : 0.0;
            $subtotal = isset($raw['subtotal']) && $raw['subtotal'] !== ''
                ? (float) $raw['subtotal']
                : round($bruto - $descuento, 2);
            $normalized[] = [
                // Linea del catalogo: se guarda para poder descontar inventario.
                'product_id' => !empty($raw['product_id']) ? (int) $raw['product_id'] : null,
                'description' => (string) ($raw['description'] ?? $raw['descripcion'] ?? ''),
                'amount' => $amount,
                'quantity' => $quantity,
                'subtotal' => $subtotal,
                'descuento_monto' => $descuento,
                // Columnas compartidas con el e-CF. En una factura simple no
                // significan nada fiscal: se guardan en su valor neutro para no
                // dejar NULL en el esquema comun.
                'indicador_facturacion' => 1,
                'indicador_bien_servicio' => (int) ($raw['indicador_bien_servicio'] ?? 1),
                'unidad_medida' => (string) (($raw['unidad_medida'] ?? '') !== ''
                    ? $raw['unidad_medida']
                    : ($unidadesProducto[(int) ($raw['product_id'] ?? 0)] ?? '43')),
                'itbis_amount' => 0.0,
            ];
        }
        return $normalized;
    }

    /**
     * Que esta mal en las cantidades de una factura simple, en palabras del
     * usuario ("Línea 2: la unidad «Unidad» no admite fracciones…"), o null si
     * todas estan bien. Se mira lo que mando el usuario, ANTES de que
     * normalizeSimpleItems redondee: 1.2345 no pasa en silencio a 1.235.
     *
     * Unidad con la que se juzga cada linea: la suya si viene; si no, la del
     * producto del catalogo (el formulario de la factura simple no manda la
     * unidad); una linea libre sin ninguna de las dos no tiene regla de unidad,
     * solo mayor que 0 y hasta 3 decimales. Fail-open como el catalogo: si no se
     * pueden leer los productos, se juzga sin unidad.
     *
     * $previas: las lineas guardadas de la factura que se edita. Una linea que
     * repite la cantidad de una de ellas (ver cantidadesHeredadas) tampoco se
     * juzga con la regla de la unidad: una factura vieja pudo guardar 1.5 m en
     * un producto que hoy se cuenta entero, y sin esto no se podia cambiar ni
     * la fecha. Mayor que 0 y hasta 3 decimales se exigen igual; una linea
     * nueva o con otra cantidad lleva la regla completa. El formulario hace lo
     * mismo (fiscalo SimpleInvoiceFormView, cantidadHeredada).
     */
    public function problemaCantidadesSimples(array $items, array $previas = []): ?string
    {
        require_once __DIR__ . '/unidadMedidaModel.php';
        $items = array_values(array_map(static fn($it) => (array) $it, $items));
        $unidadesProducto = $this->unidadesDeProductos(array_column($items, 'product_id'));
        $heredadas = self::cantidadesHeredadas($previas);
        $unidades = new unidadMedidaModel();
        foreach ($items as $i => $raw) {
            $unidad = $raw['unidad_medida'] ?? null;
            if (($unidad === null || $unidad === '') && !empty($raw['product_id'])) {
                $unidad = $unidadesProducto[(int) $raw['product_id']] ?? null;
            }
            // Misma lectura que normalizeSimpleItems (sin cantidad = 1).
            $cantidad = (float) ($raw['quantity'] ?? $raw['cantidad'] ?? 1);
            if (self::esCantidadHeredada($raw['product_id'] ?? null, $cantidad, $heredadas)) {
                // Sin unidad no hay regla de fracciones; lo demas se juzga igual.
                $unidad = null;
            }
            $problema = $unidades->problemaCantidad($cantidad, $unidad, self::DECIMALES_CANTIDAD_SIMPLE);
            if ($problema !== null) {
                // "Línea 2: la cantidad…", igual que arma el front sus avisos por línea.
                return 'Línea ' . ($i + 1) . ': '
                    . mb_strtolower(mb_substr($problema, 0, 1)) . mb_substr($problema, 1);
            }
        }
        return null;
    }

    /**
     * [product_id => cantidades] de las lineas guardadas de una factura simple
     * (0 = linea libre). Por cada fila, dos: la guardada y la que resuelve
     * EcfDocumento::resolverLinea en MODO_SIMPLE, que es la que imprime el papel
     * y la que carga el formulario al editar (lineaQueCuadra en modo 'simple'):
     * 2 / 100 / 150 de antes de la 025 vuelve del formulario como 1.5.
     * Estatica y sin BD para poder probarla sola.
     *
     * @param array $previas Filas de factura_items (quantity, amount, subtotal, descuento_monto, product_id).
     * @return array<int,float[]>
     */
    public static function cantidadesHeredadas(array $previas): array
    {
        if ($previas === []) {
            return [];
        }
        require_once __DIR__ . '/../Utils/Pdf/EcfDocumento.php';
        $previas = array_values(array_map(static fn($it) => (array) $it, $previas));
        $resueltas = EcfDocumento::cantidadesYPrecios($previas, '', EcfDocumento::MODO_SIMPLE);
        $mapa = [];
        foreach ($previas as $i => $fila) {
            $producto = (int) ($fila['product_id'] ?? 0);
            $guardada = $fila['quantity'] ?? $fila['cantidad'] ?? null;
            if (is_numeric($guardada)) {
                $mapa[$producto][] = (float) $guardada;
            }
            $mapa[$producto][] = (float) $resueltas[$i]['cantidad'];
        }
        return $mapa;
    }

    /**
     * ¿La cantidad es la de una linea guardada del mismo producto? (ver
     * cantidadesHeredadas). Tolerancia de 1e-9: ambas llegan ya a 3 decimales.
     *
     * @param array<int,float[]> $heredadas
     */
    public static function esCantidadHeredada($productId, float $cantidad, array $heredadas): bool
    {
        foreach ($heredadas[(int) ($productId ?? 0)] ?? [] as $q) {
            if (abs($q - $cantidad) < 1e-9) {
                return true;
            }
        }
        return false;
    }

    /**
     * [product_id => unidad_medida] de los productos del catalogo que usan las
     * lineas. Vacio si no hay productos o si la consulta falla (fail-open: una
     * lectura fallida no puede impedir vender).
     */
    private function unidadesDeProductos(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
        if (!$ids) {
            return [];
        }
        try {
            $marcas = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->conexion->prepare("SELECT id, unidad_medida FROM products WHERE id IN ({$marcas})");
            $stmt->execute($ids);
            $mapa = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $mapa[(int) $p['id']] = (string) $p['unidad_medida'];
            }
            return $mapa;
        } catch (PDOException $e) {
            error_log('[facturas] unidades de productos (fail-open): ' . $e->getMessage());
            return [];
        }
    }

    private function insertSimpleItems(int $facturaId, array $items): void
    {
        $sql = 'INSERT INTO factura_items
                (factura_id, product_id, description, amount, quantity, subtotal, descuento_monto,
                 indicador_facturacion, indicador_bien_servicio, unidad_medida, itbis_amount)
                VALUES
                (:factura_id, :product_id, :description, :amount, :quantity, :subtotal, :descuento_monto,
                 :indicador_facturacion, :indicador_bien_servicio, :unidad_medida, :itbis_amount)';
        $stmt = $this->conexion->prepare($sql);
        foreach ($items as $it) {
            $stmt->execute([
                ':factura_id' => $facturaId,
                ':product_id' => $it['product_id'] ?? null,
                ':description' => $it['description'],
                ':amount' => $it['amount'],
                ':quantity' => $it['quantity'],
                ':subtotal' => $it['subtotal'],
                ':descuento_monto' => (float) ($it['descuento_monto'] ?? 0),
                ':indicador_facturacion' => $it['indicador_facturacion'],
                ':indicador_bien_servicio' => $it['indicador_bien_servicio'],
                ':unidad_medida' => $it['unidad_medida'] ?? '43',
                ':itbis_amount' => $it['itbis_amount'],
            ]);
        }
    }

    /**
     * Total de una factura simple: la suma de los subtotales, sin impuestos.
     * No hay ITBIS que sumar (ver normalizeSimpleItems). Con cargos y abonos
     * (FacturaSimpleAjustes) esta suma es el Subtotal sobre el que se calculan; el
     * controlador la usa para juzgarlos antes de guardar.
     */
    public function sumSimpleTotal(array $items): float
    {
        $total = 0.0;
        foreach ($items as $it) {
            $total += (float) $it['subtotal'];
        }
        return round($total, 2);
    }

    /** Plazo de credito mas largo que se acepta, en dias. */
    public const DIAS_CREDITO_MAX = 365;

    /**
     * true si $valor sirve como plazo de credito: un entero de 1 a
     * DIAS_CREDITO_MAX. Vacio tambien sirve (credito sin plazo = 30 dias).
     */
    public static function diasCreditoValido($valor): bool
    {
        if ($valor === null || $valor === '') {
            return true;
        }
        $dias = filter_var($valor, FILTER_VALIDATE_INT);
        return $dias !== false && $dias >= 1 && $dias <= self::DIAS_CREDITO_MAX;
    }

    /**
     * Plazo que se guarda en facturas.dias_credito (migracion 033). De contado
     * no hay plazo, y uno invalido tampoco se guarda (el controller ya lo
     * rechazo). NULL a credito = 30 dias en la RI (EcfDocumento::fechaLimitePago).
     */
    private static function diasCredito($valor, int $tipoPago): ?int
    {
        if ($tipoPago !== 2 || $valor === null || $valor === '' || !self::diasCreditoValido($valor)) {
            return null;
        }
        return (int) $valor;
    }

    /**
     * Crea una factura no electronica con sus lineas.
     *
     * $enTransaccion (opcional, spec C2/C20): gancho que el llamador usa para hacer
     * algo MAS dentro de la misma transaccion; con el interruptor de existencia
     * encendido es la venta (revisar y descontar el inventario). Se llama despues de
     * insertar la factura y ANTES de escribir las lineas (y siempre antes del
     * commit), con function (PDO $conexion, int $facturaId, array $items): ?array:
     * la conexion del propio modelo (la que tiene la transaccion abierta), el id
     * recien insertado y las lineas normalizadas, las mismas que insertSimpleItems
     * va a escribir. Va antes de las lineas a proposito: factura_items.product_id
     * tiene FK a products, y un producto inexistente haria saltar ese INSERT con un
     * error de base de datos (el 400 generico) antes de que el gancho pudiera dar su
     * 422 llano (spec 4.2 y C17); el gancho no lee factura_items, solo necesita el
     * id y las lineas. Devuelve null, o un ['error', mensaje, 422, datos?] que aqui
     * se devuelve SIN tocar, despues de deshacer la factura. Sin el (null) el camino
     * es el de siempre.
     *
     * @param array $data {no_factura, client_id?, client_name, user_id, date?, NCF?, total?, tipo_pago?, dias_credito?, items[]}
     * @return array ['success', payload] | ['error', mensaje] | el error del callback
     */
    public function createFacturaSimple(array $data, ?callable $enTransaccion = null): array
    {
        $items = $this->normalizeSimpleItems($data['items'] ?? []);
        if (empty($items)) {
            return ['error', 'Agrega al menos una línea a la factura.'];
        }
        // Cargos y abonos (solo las empresas con la hoja de Ferreteria; el controlador ya los
        // valido y entrega el cuerpo normalizado). Con ellos el Total lo calcula el servidor y el
        // `total` del cuerpo se ignora; la retencion y el abono no lo cambian.
        $ajustes = FacturaSimpleAjustes::desdeFilas($data['ajustes'] ?? null);
        $totalesAjustes = null;
        if (FacturaSimpleAjustes::hayAjustes($ajustes)) {
            $totalesAjustes = FacturaSimpleAjustes::totales($this->sumSimpleTotal($items), $ajustes);
            $errorAbono = FacturaSimpleAjustes::errorAbono($totalesAjustes);
            if ($errorAbono !== null) {
                return ['error', $errorAbono];
            }
        }
        if ($totalesAjustes !== null) {
            $total = $totalesAjustes['total'];
        } elseif (isset($data['total']) && $data['total'] !== '') {
            $total = (float) $data['total'];
        } else {
            $total = $this->sumSimpleTotal($items);
        }

        // El front no envia no_factura: se genera aqui como "{secuencia}-{ddmmaa}".
        // Si llega uno explicito (p.ej. migracion/correccion) se respeta.
        $generaNumero = !(isset($data['no_factura']) && $data['no_factura'] !== '');

        // La numeracion se serializa entre conexiones. Antes el MAX+1 se leia
        // FUERA de la transaccion y sin ningun candado: dos cajas guardando a la
        // vez leian el mismo maximo, las dos insertaban el mismo numero y como
        // facturas.no_factura no tiene indice unico, MySQL no se quejaba. La
        // siguiente venta tomaba MAX+1 y el duplicado quedaba enterrado.
        $lock = $generaNumero ? $this->tomarLockSecuenciaSimple() : false;

        try {
            $this->conexion->beginTransaction();
            // Dentro del candado Y de la transaccion: entre leer el maximo y
            // grabar la fila no puede colarse otra conexion.
            $noFactura = $generaNumero
                ? $this->nextSimpleFacturaNumber()
                : (string) $data['no_factura'];
            $tipoPago = (int) ($data['tipo_pago'] ?? 1);
            $sql = 'INSERT INTO facturas
                    (no_factura, date, client_id, client_name, user_id, total, tipo_pago, dias_credito, NCF, tipo_ecf)
                    VALUES
                    (:no_factura, :date, :client_id, :client_name, :user_id, :total, :tipo_pago, :dias_credito, :NCF, NULL)';
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([
                ':no_factura' => $noFactura,
                // '' cuenta como sin fecha: MySQL lo rechaza y la venta no se guardaria.
                ':date' => ($data['date'] ?? '') !== '' ? $data['date'] : date('Y-m-d H:i:s'),
                ':client_id' => $data['client_id'] ?? null,
                ':client_name' => $data['client_name'] ?? '',
                ':user_id' => $data['user_id'],
                ':total' => $total,
                // Contado por defecto: es la venta de mostrador tipica y el lado
                // seguro (el credito exige que el cliente lo tenga habilitado).
                ':tipo_pago' => $tipoPago,
                ':dias_credito' => self::diasCredito($data['dias_credito'] ?? null, $tipoPago),
                ':NCF' => $data['NCF'] ?? null,
            ]);
            $facturaId = (int) $this->conexion->lastInsertId();
            // Antes de las lineas (ver el docblock): un producto inexistente tiene
            // que llegar al callback, que lo rechaza con su 422 llano, y no al FK.
            if ($enTransaccion !== null) {
                $rechazo = $enTransaccion($this->conexion, $facturaId, $items);
                if ($rechazo !== null) {
                    // Sin commit: la factura no queda, ni lo que el callback haya
                    // movido dentro de la transaccion. Si el servidor ya deshizo la
                    // transaccion (interbloqueo: elige una victima), no hay nada que
                    // deshacer y rollBack() lanzaria 'There is no active transaction',
                    // que taparia el mensaje del callback con el error generico.
                    if ($this->conexion->inTransaction()) {
                        $this->conexion->rollBack();
                    }
                    return $rechazo;
                }
            }
            $this->insertSimpleItems($facturaId, $items);
            if ($totalesAjustes !== null) {
                $this->guardarAjustesSimple($facturaId, FacturaSimpleAjustes::filasAGuardar($totalesAjustes));
            }
            $this->conexion->commit();

            return ['success', $this->getFacturaSimple($facturaId)];
        } catch (PDOException $e) {
            if ($this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
            // El texto de PDO (SQL, tablas) solo al log; al usuario, uno claro.
            error_log('[facturas] no se pudo crear la factura simple: ' . $e->getMessage());
            return ['error', 'No se pudo guardar la factura. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
        } finally {
            // Se suelta pase lo que pase: si una excepcion se lo llevara puesto,
            // la conexion quedaria con el candado tomado y la siguiente venta
            // esperaria los 5 segundos completos.
            if ($lock) {
                $this->soltarLockSecuenciaSimple();
            }
        }
    }

    /**
     * Factura simple de una venta del POS cuyo e-CF no se pudo generar (spec
     * 2026-10-12, 4.2.5): la misma factura interna de createFacturaSimple
     * (tipo_ecf NULL, sin e-NCF, sin ITBIS, sin DGII) con las columnas del POS
     * (turno, empleado y la clave de idempotencia) escritas en el MISMO INSERT.
     * Una venta repetida con esa clave nunca crea una segunda factura, y factura
     * y lineas van en una transaccion: no puede quedar una fila a medias.
     *
     * @param array $input {date, client_id, client_name, total, user_id, items[],
     *                      pos: {turno_id, pos_empleado_id, pos_idempotency_key}}.
     *                     items: description, amount (el precio FINAL, con ITBIS:
     *                     la factura simple no desglosa impuestos), quantity,
     *                     descuento_monto, product_id, unidad_medida,
     *                     indicador_bien_servicio.
     * @return int id de la factura (tipo_ecf NULL, envio_pendiente 0, estado_dgii con su default 'PENDIENTE')
     * @throws EcfVentaRepetidaException la clave ya tiene factura (1062 en uk_facturas_pos_idem)
     * @throws InvalidArgumentException sin lineas o sin los datos del POS
     * @throws RuntimeException la base no pudo guardarla (el detalle va a error_log)
     */
    public function crearFacturaSimplePos(array $input): int
    {
        $pos = is_array($input['pos'] ?? null) ? $input['pos'] : [];
        $clave = (string) ($pos['pos_idempotency_key'] ?? '');
        if ($clave === '' || empty($pos['turno_id']) || empty($pos['pos_empleado_id'])) {
            throw new InvalidArgumentException('crearFacturaSimplePos: faltan turno_id, pos_empleado_id o pos_idempotency_key');
        }
        $items = $this->normalizeSimpleItems($input['items'] ?? []);
        if ($items === []) {
            throw new InvalidArgumentException('crearFacturaSimplePos: la venta no tiene lineas');
        }
        $total = isset($input['total']) && $input['total'] !== ''
            ? round((float) $input['total'], 2)
            : $this->sumSimpleTotal($items);

        $lock = $this->tomarLockSecuenciaSimple();
        try {
            $this->conexion->beginTransaction();
            $stmt = $this->conexion->prepare(
                'INSERT INTO facturas
                    (no_factura, date, client_id, client_name, user_id, total, tipo_pago, NCF, tipo_ecf,
                     turno_id, pos_empleado_id, pos_idempotency_key, envio_pendiente)
                 VALUES
                    (:no_factura, :date, :client_id, :client_name, :user_id, :total, 1, NULL, NULL,
                     :turno_id, :pos_empleado_id, :pos_idempotency_key, 0)'
            );
            $stmt->execute([
                // Dentro del candado Y de la transaccion, como createFacturaSimple.
                ':no_factura' => $this->nextSimpleFacturaNumber(),
                ':date' => ($input['date'] ?? '') !== '' ? $input['date'] : date('Y-m-d H:i:s'),
                ':client_id' => $input['client_id'] ?? null,
                // facturas.client_name es VARCHAR(100): una razon social larga no puede tumbar la venta.
                ':client_name' => mb_substr((string) ($input['client_name'] ?? ''), 0, 100),
                ':user_id' => $input['user_id'] ?? null,
                ':total' => $total,
                ':turno_id' => (int) $pos['turno_id'],
                ':pos_empleado_id' => (int) $pos['pos_empleado_id'],
                ':pos_idempotency_key' => $clave,
            ]);
            $facturaId = (int) $this->conexion->lastInsertId();
            $this->insertSimpleItems($facturaId, $items);
            $this->conexion->commit();
            return $facturaId;
        } catch (PDOException $e) {
            if ($this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
            // Codigo del driver, no el SQLSTATE: 23000 cubre tambien otras claves. MySQL 8 nombra la
            // clave 'facturas.uk_facturas_pos_idem'; MariaDB y MySQL 5.7 solo 'uk_facturas_pos_idem'.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains((string) ($e->errorInfo[2] ?? $e->getMessage()), 'uk_facturas_pos_idem')) {
                throw new EcfVentaRepetidaException($clave);
            }
            // El texto de PDO (SQL, tablas) solo al log.
            error_log('[facturas] no se pudo crear la factura simple del POS: ' . $e->getMessage());
            throw new RuntimeException('No se pudo guardar la venta como factura simple.', 0, $e);
        } finally {
            if ($lock) {
                $this->soltarLockSecuenciaSimple();
            }
        }
    }

    /** Nombre del candado, por base de datos: un tenant no serializa a otro. */
    private const LOCK_SECUENCIA_SIMPLE = "CONCAT(DATABASE(), ':factura_simple_seq')";

    /**
     * Candado del reenvio de un e-CF rechazado (facturaController::handleReenviar):
     * dos clics seguidos, o dos usuarios a la vez, mandarian el mismo
     * comprobante dos veces a la DGII. No espera: si otro reenvio lo tiene, este
     * se rechaza. Se suelta solo al cerrarse la conexion, al final del request.
     */
    public function tomarLockReenvio(int $facturaId): bool
    {
        try {
            $stmt = $this->conexion->prepare("SELECT GET_LOCK(CONCAT(DATABASE(), ':reenvio_ecf:', :id), 0)");
            $stmt->execute([':id' => $facturaId]);
            return (int) $stmt->fetchColumn() === 1;
        } catch (PDOException $e) {
            error_log('[facturas] no se pudo tomar el lock de reenvio ' . $facturaId . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Archiva el intento rechazado que un reenvio ya reemplazo, para que no se
     * pueda reenviar otra vez. Solo si sigue en rechazo: cuando el envio nuevo
     * reuso su e-NCF, reservarFacturaECF ya lo archivo y esto no hace nada.
     */
    public function archivarRechazoReenviado(int $facturaId): void
    {
        try {
            $this->conexion->prepare(
                "UPDATE facturas SET estado_dgii = CONCAT(estado_dgii, '_ARCHIVADO')
                 WHERE id = :id AND estado_dgii IN ('RECHAZADO', 'RFCE_RECHAZADO', 'NO_ENCONTRADO')"
            )->execute([':id' => $facturaId]);
        } catch (PDOException $e) {
            error_log('[facturas] no se pudo archivar el rechazo reenviado ' . $facturaId . ': ' . $e->getMessage());
        }
    }

    /**
     * Toma el candado con nombre que serializa la numeracion de facturas
     * simples. Es un lock de MySQL a nivel de CONEXION, no de tabla: no bloquea
     * filas, asi que la emision de e-CF sigue su curso mientras tanto.
     *
     * Espera hasta 5 segundos. Si no lo consigue NO aborta la venta: sigue sin
     * candado, que es exactamente como se comportaba antes. Un mostrador no se
     * queda sin poder facturar por un candado ocupado; el riesgo que se acepta
     * es el duplicado que ya existia.
     *
     * @return bool true si hay que soltarlo despues.
     */
    private function tomarLockSecuenciaSimple(): bool
    {
        try {
            $stmt = $this->conexion->query('SELECT GET_LOCK(' . self::LOCK_SECUENCIA_SIMPLE . ', 5)');
            // 1 = tomado; 0 = expiro la espera; NULL = error del servidor.
            if ((int) $stmt->fetchColumn() === 1) {
                return true;
            }
            error_log('[facturas] lock de numeracion ocupado: se numera sin serializar');
            return false;
        } catch (PDOException $e) {
            error_log('[facturas] no se pudo tomar el lock de numeracion: ' . $e->getMessage());
            return false;
        }
    }

    private function soltarLockSecuenciaSimple(): void
    {
        try {
            $this->conexion->query('SELECT RELEASE_LOCK(' . self::LOCK_SECUENCIA_SIMPLE . ')');
        } catch (PDOException $e) {
            error_log('[facturas] no se pudo soltar el lock de numeracion: ' . $e->getMessage());
        }
    }

    /**
     * Genera el proximo numero de factura simple con formato "{secuencia}-{ddmmaa}".
     * La secuencia es 1 + el mayor prefijo numerico (antes del "-") entre las
     * facturas NO electronicas existentes (tipo_ecf IS NULL), con un minimo de 4
     * digitos. La fecha es la de hoy sin guiones (dia+mes+anio de 2 digitos).
     * Ej: si la ultima es "0916-010626", hoy (02-06-2026) devuelve "0917-020626".
     */
    private function nextSimpleFacturaNumber(): string
    {
        $max = 0;
        try {
            $stmt = $this->conexion->query(
                "SELECT MAX(CAST(SUBSTRING_INDEX(no_factura, '-', 1) AS UNSIGNED)) AS max_num
                 FROM facturas
                 WHERE tipo_ecf IS NULL AND no_factura REGEXP '^[0-9]+-[0-9]+$'"
            );
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['max_num'] !== null) {
                $max = (int) $row['max_num'];
            }
        } catch (PDOException $e) {
            $max = 0;
        }
        $secuencia = str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        return $secuencia . '-' . date('dmy');
    }

    /**
     * Obtiene una factura no electronica por id, con sus lineas.
     * @return array|null Null si no existe o si es un e-CF.
     */
    public function getFacturaSimple(int $id): ?array
    {
        try {
            $sql = 'SELECT f.*, cl.company_name, cl.email AS client_email,
                           cl.phone_number AS client_phone, cl.rnc AS client_rnc
                    FROM facturas f LEFT JOIN clients cl ON f.client_id = cl.id
                    WHERE f.id = :id AND f.tipo_ecf IS NULL';
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            if (!$row) {
                return null;
            }
            $row['items'] = $this->getFacturaItems($id);
            // Cargos y abonos: solo para las empresas con la hoja de Ferreteria; las demas reciben la
            // factura exactamente como antes (sin la llave y sin consultar la tabla).
            if (FacturaSimpleAjustes::habilitado()) {
                $row['ajustes'] = (object) $this->getAjustesSimple($id);
            }
            return $row;
        } catch (PDOException $e) {
            return null;
        }
    }

    /**
     * Cargos y abonos guardados de una factura simple: [concepto => monto] (el monto como texto
     * DECIMAL; la retencion es el monto calculado). Una base sin la migracion 045 (la tabla no existe)
     * devuelve [] y deja una linea en el log: la factura se sigue leyendo, sin cargos. CUALQUIER OTRO
     * fallo de lectura se propaga: devolver [] por un corte de la base mostraria la factura sin sus cargos
     * y la siguiente edicion los borraria (la pantalla manda la llave `ajustes` en ceros). Quien llama lo
     * recoge: getFacturaSimple devuelve null y updateFacturaSimple contesta con su mensaje de error.
     *
     * @return array<string,string>
     * @throws PDOException si la lectura falla por otra razon que la tabla ausente
     */
    public function getAjustesSimple(int $facturaId): array
    {
        try {
            $stmt = $this->conexion->prepare(
                'SELECT concepto, monto FROM factura_ajustes WHERE factura_id = :id ORDER BY id ASC'
            );
            $stmt->execute([':id' => $facturaId]);
            return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            if (!self::esTablaInexistente($e)) {
                throw $e;
            }
            error_log('[facturas] no se pudieron leer los cargos y abonos de la factura simple ' . $facturaId . ': ' . $e->getMessage());
            return [];
        }
    }

    /** true si $e es el "la tabla no existe" de MySQL (SQLSTATE 42S02, error 1146): una base sin la migracion. */
    private static function esTablaInexistente(PDOException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '42S02'
            || (int) ($e->errorInfo[1] ?? 0) === 1146
            || str_contains($e->getMessage(), 'SQLSTATE[42S02]');
    }

    /**
     * Reemplaza los cargos y abonos de una factura simple por $filas ([concepto => monto], la salida
     * de FacturaSimpleAjustes::filasAGuardar; vacio = borrarlos). Va DENTRO de la transaccion de quien
     * llama: si falla, la factura entera se deshace.
     *
     * @param array<string,float> $filas
     */
    private function guardarAjustesSimple(int $facturaId, array $filas): void
    {
        $this->conexion->prepare('DELETE FROM factura_ajustes WHERE factura_id = :factura_id')
            ->execute([':factura_id' => $facturaId]);
        if ($filas === []) {
            return;
        }
        $stmt = $this->conexion->prepare(
            'INSERT INTO factura_ajustes (factura_id, concepto, monto) VALUES (:factura_id, :concepto, :monto)'
        );
        foreach ($filas as $concepto => $monto) {
            $stmt->execute([':factura_id' => $facturaId, ':concepto' => $concepto, ':monto' => $monto]);
        }
    }

    public function getFacturasSimplesPaginated(int $offset, int $limit, ?string $query = null): array
    {
        try {
            $conditions = ['f.tipo_ecf IS NULL'];
            $params = [];
            if ($query) {
                $conditions[] = '(f.no_factura LIKE :query OR f.NCF LIKE :query OR f.client_name LIKE :query OR cl.company_name LIKE :query OR EXISTS (SELECT 1 FROM factura_items fi WHERE fi.factura_id = f.id AND fi.description LIKE :query))';
                $params[':query'] = "%{$query}%";
            }
            $whereClause = 'WHERE ' . implode(' AND ', $conditions);
            // 'description' = descripciones de las lineas concatenadas (resumen para
            // la lista). GROUP_CONCAT respeta group_concat_max_len (1024 por defecto);
            // el detalle completo va por GET /facturas-simples/{id}.
            $sql = "SELECT f.*, cl.company_name,
                           (SELECT GROUP_CONCAT(fi.description ORDER BY fi.id SEPARATOR '\n')
                              FROM factura_items fi WHERE fi.factura_id = f.id) AS description
                    FROM facturas f
                    LEFT JOIN clients cl ON f.client_id = cl.id
                    {$whereClause} ORDER BY f.id DESC LIMIT :limit OFFSET :offset";
            $stmt = $this->conexion->prepare($sql);
            foreach ($params as $key => $val) {
                $stmt->bindValue($key, $val, \PDO::PARAM_STR);
            }
            $stmt->bindValue(':limit', (int) $limit, \PDO::PARAM_INT);
            $stmt->bindValue(':offset', (int) $offset, \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll();
        } catch (PDOException $e) {
            return [];
        }
    }

    public function getFacturasSimplesCount(?string $query = null): int
    {
        try {
            $conditions = ['f.tipo_ecf IS NULL'];
            $params = [];
            if ($query) {
                $conditions[] = '(f.no_factura LIKE :query OR f.NCF LIKE :query OR f.client_name LIKE :query OR cl.company_name LIKE :query OR EXISTS (SELECT 1 FROM factura_items fi WHERE fi.factura_id = f.id AND fi.description LIKE :query))';
                $params[':query'] = "%{$query}%";
            }
            $whereClause = 'WHERE ' . implode(' AND ', $conditions);
            $sql = "SELECT COUNT(*) AS total FROM facturas f
                    LEFT JOIN clients cl ON f.client_id = cl.id {$whereClause}";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch();
            return $row ? (int) $row['total'] : 0;
        } catch (PDOException $e) {
            return 0;
        }
    }

    /**
     * Cuantas facturas simples hay y cuanto suman, para el dashboard: en total,
     * por mes (ultimos 12) y por dia (ultimos 31). getECFStats solo mira e-CF
     * (tipo_ecf IS NOT NULL), asi que sin esto las ventas de mostrador no
     * aparecian en "Ventas del dia/mes" ni en el grafico.
     *
     * Se agrupan por `date`, la fecha de la factura: una simple nunca tiene
     * fecha_emision_dgii. Sin filtro de ambiente, igual que ReporteVentasModel:
     * no se envian a la DGII, asi que no pertenecen a ninguno. Por dia y no solo
     * "hoy": el "hoy" lo decide el navegador, y el reloj del server puede ir
     * en otra zona horaria.
     */
    public function getFacturasSimplesStats(): array
    {
        try {
            $resumen = $this->conexion->query(
                "SELECT COUNT(*) AS total, COALESCE(SUM(total), 0) AS monto_total
                 FROM facturas WHERE tipo_ecf IS NULL"
            )->fetch(PDO::FETCH_ASSOC);

            $porMes = $this->conexion->query(
                "SELECT DATE_FORMAT(date, '%Y-%m') AS mes,
                        COUNT(*) AS total,
                        COALESCE(SUM(total), 0) AS monto_total
                 FROM facturas
                 WHERE tipo_ecf IS NULL AND date >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                 GROUP BY mes ORDER BY mes DESC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $porDia = $this->conexion->query(
                "SELECT DATE_FORMAT(date, '%Y-%m-%d') AS dia,
                        COUNT(*) AS total,
                        COALESCE(SUM(total), 0) AS monto_total
                 FROM facturas
                 WHERE tipo_ecf IS NULL AND date >= DATE_SUB(CURDATE(), INTERVAL 31 DAY)
                 GROUP BY dia ORDER BY dia DESC"
            )->fetchAll(PDO::FETCH_ASSOC);

            return ['resumen' => $resumen, 'por_mes' => $porMes, 'por_dia' => $porDia];
        } catch (PDOException $e) {
            return ['resumen' => null, 'por_mes' => [], 'por_dia' => []];
        }
    }

    /**
     * Actualiza una factura no electronica. Campos no enviados conservan su valor.
     * Si se envia `items`, reemplaza todas las lineas. Rechaza e-CF emitidos.
     *
     * $enTransaccion: el mismo gancho que en createFacturaSimple (ver ahi), con el
     * id de la factura que se edita. Solo corre cuando se reemplazan las lineas,
     * despues de borrar las viejas y ANTES de escribir las nuevas (por la misma razon:
     * el FK de factura_items.product_id) y antes del commit; un PUT sin `items` no
     * mueve nada. Un error suyo deshace todo el PUT (datos y lineas) y se devuelve igual.
     *
     * @return array ['success', payload] | ['error', mensaje] | ['error', mensaje, self::ERROR_NO_ENCONTRADA]
     *               | el error del callback
     */
    public function updateFacturaSimple(int $id, array $data, ?callable $enTransaccion = null): array
    {
        try {
            $cur = $this->conexion->prepare('SELECT * FROM facturas WHERE id = :id');
            $cur->execute([':id' => $id]);
            $row = $cur->fetch();
            if (!$row) {
                return ['error', self::MSG_SIMPLE_YA_NO_EXISTE, self::ERROR_NO_ENCONTRADA];
            }
            if ($row['tipo_ecf'] !== null) {
                return ['error', 'Esta factura electrónica ya se envió a la DGII y no se puede editar. Si hay que corregirla, emite una nota de crédito.'];
            }
            if (!empty($row['pos_idempotency_key'])) {
                return ['error', self::MSG_SIMPLE_VENTA_POS, self::ERROR_VENTA_POS];
            }

            $noFactura = $data['no_factura'] ?? $row['no_factura'];
            $date = ($data['date'] ?? '') !== '' ? $data['date'] : $row['date'];
            $clientId = array_key_exists('client_id', $data) ? $data['client_id'] : $row['client_id'];
            $clientName = $data['client_name'] ?? $row['client_name'];
            $ncf = array_key_exists('NCF', $data) ? $data['NCF'] : $row['NCF'];
            $tipoPago = array_key_exists('tipo_pago', $data) ? (int) $data['tipo_pago'] : (int) $row['tipo_pago'];
            // Pasar a contado borra el plazo; seguir a credito sin mandarlo lo conserva.
            $diasCredito = self::diasCredito(
                array_key_exists('dias_credito', $data) ? $data['dias_credito'] : ($row['dias_credito'] ?? null),
                $tipoPago
            );

            $replaceItems = isset($data['items']) && is_array($data['items']);
            $items = $replaceItems ? $this->normalizeSimpleItems($data['items']) : [];

            // Cargos y abonos (empresas con la hoja de Ferreteria; el controlador ya los valido):
            //  - con la llave `ajustes` el conjunto se REEMPLAZA (en ceros = se borra);
            //  - sin la llave se conservan los guardados y, si se reemplazan las lineas, se vuelven a
            //    calcular con el Subtotal nuevo (la retencion es el 5% de el).
            // Con cargos o abonos el Total lo calcula el servidor y el `total` del cuerpo se ignora.
            $tieneLlave = array_key_exists('ajustes', $data);
            $quedan = null;           // los cargos y abonos con que queda la factura; null = ninguno con valor
            $reescribir = false;      // si hay que reescribir las filas de factura_ajustes
            $teniaAjustes = false;    // la llave vino en ceros y la factura tenia filas que borrar
            $totalesAjustes = null;
            if ($tieneLlave) {
                $enviados = FacturaSimpleAjustes::desdeFilas($data['ajustes']);
                if (FacturaSimpleAjustes::hayAjustes($enviados)) {
                    $quedan = $enviados;
                    $reescribir = true;
                } else {
                    // Sin nada que guardar solo se toca la tabla si hay algo que borrar.
                    $teniaAjustes = $this->getAjustesSimple($id) !== [];
                    $reescribir = $teniaAjustes;
                }
            } elseif (FacturaSimpleAjustes::habilitado() && ($replaceItems || (isset($data['total']) && $data['total'] !== ''))) {
                $guardados = FacturaSimpleAjustes::desdeFilas($this->getAjustesSimple($id));
                if (FacturaSimpleAjustes::hayAjustes($guardados)) {
                    $quedan = $guardados;
                    $reescribir = $replaceItems;
                }
            }

            if ($quedan !== null) {
                $subtotal = $this->sumSimpleTotal($replaceItems ? $items : $this->getFacturaItems($id, true));
                $totalesAjustes = FacturaSimpleAjustes::totales($subtotal, $quedan);
                $errorAbono = FacturaSimpleAjustes::errorAbono($totalesAjustes);
                if ($errorAbono !== null) {
                    return ['error', $errorAbono];
                }
                $total = $totalesAjustes['total'];
            } elseif (isset($data['total']) && $data['total'] !== '') {
                $total = (float) $data['total'];
            } elseif ($replaceItems) {
                $total = $this->sumSimpleTotal($items);
            } elseif ($teniaAjustes) {
                // Se quitan los cargos de una factura que no cambia de lineas: el Total vuelve a ser la suma de las lineas.
                $total = $this->sumSimpleTotal($this->getFacturaItems($id, true));
            } else {
                $total = (float) $row['total'];
            }

            $this->conexion->beginTransaction();
            // Por cobrar: con abonos no pasa a contado, no baja de lo abonado, no cambia su retencion o abono ni se fecha
            // antes del arranque.
            $choque = CuentaGuardas::antesDeCambiar($this->conexion, 'factura_id', $id,
                function () use ($id, $row, $total, $tipoPago, $date, $reescribir, $totalesAjustes): array {
                    $antes = $this->getAjustesSimple($id);
                    $despues = !$reescribir ? $antes
                        : ($totalesAjustes !== null ? FacturaSimpleAjustes::filasAGuardar($totalesAjustes) : []);
                    return [
                        self::cuentaDeSimple((float) $row['total'], (int) $row['tipo_pago'], $antes),
                        self::cuentaDeSimple($total, $tipoPago, $despues) + ['fecha' => $date],
                    ];
                });
            if ($choque !== null) {
                $this->conexion->rollBack();
                return ['error', $choque, self::ERROR_CUENTA_CON_ABONOS];
            }
            $upd = $this->conexion->prepare(
                'UPDATE facturas SET no_factura = :no_factura, date = :date,
                        client_id = :client_id, client_name = :client_name,
                        total = :total, tipo_pago = :tipo_pago, dias_credito = :dias_credito, NCF = :NCF
                 WHERE id = :id AND tipo_ecf IS NULL'
            );
            $upd->execute([
                ':no_factura' => $noFactura,
                ':date' => $date,
                ':client_id' => $clientId,
                ':client_name' => $clientName,
                ':total' => $total,
                ':tipo_pago' => $tipoPago,
                ':dias_credito' => $diasCredito,
                ':NCF' => $ncf,
                ':id' => $id,
            ]);

            if ($replaceItems) {
                $del = $this->conexion->prepare('DELETE FROM factura_items WHERE factura_id = :id');
                $del->execute([':id' => $id]);
                // Antes de las lineas nuevas (ver el docblock): un producto inexistente
                // llega al callback y se rechaza con su 422 llano, no con el FK.
                if ($enTransaccion !== null) {
                    $rechazo = $enTransaccion($this->conexion, $id, $items);
                    if ($rechazo !== null) {
                        // Igual que en createFacturaSimple: tras un interbloqueo ya
                        // no hay transaccion que deshacer.
                        if ($this->conexion->inTransaction()) {
                            $this->conexion->rollBack();
                        }
                        return $rechazo;
                    }
                }
                $this->insertSimpleItems($id, $items);
            }
            if ($reescribir) {
                $this->guardarAjustesSimple($id, $totalesAjustes !== null ? FacturaSimpleAjustes::filasAGuardar($totalesAjustes) : []);
            }

            $this->conexion->commit();
            return ['success', $this->getFacturaSimple($id)];
        } catch (PDOException $e) {
            if ($this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
            error_log('[facturas] no se pudo actualizar la factura simple ' . $id . ': ' . $e->getMessage());
            return ['error', 'No se pudieron guardar los cambios de la factura. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
        }
    }

    /** Lo que CuentaReglas::problemaCambio compara de una factura simple, en centavos. */
    private static function cuentaDeSimple(float $total, int $tipoPago, array $ajustes): array
    {
        return [
            'tipo_pago' => $tipoPago,
            'monto_c' => CuentaReglas::montoSimple(CobroReglas::centavosDb($total), $ajustes),
            'retencion_c' => CobroReglas::centavosDb($ajustes['retencion_isr'] ?? 0),
            'abono_doc_c' => CobroReglas::centavosDb($ajustes['abono'] ?? 0),
        ];
    }

    /**
     * Elimina una factura no electronica y sus lineas. Rechaza e-CF emitidos y las ventas del POS.
     * @return array ['success', mensaje] | ['error', mensaje] | ['error', mensaje, self::ERROR_NO_ENCONTRADA | self::ERROR_VENTA_POS
     *               | self::ERROR_CUENTA_CON_ABONOS]
     */
    public function deleteFacturaSimple(int $id): array
    {
        try {
            $cur = $this->conexion->prepare('SELECT tipo_ecf, pos_idempotency_key FROM facturas WHERE id = :id');
            $cur->execute([':id' => $id]);
            $row = $cur->fetch();
            if (!$row) {
                return ['error', 'Esta factura ya no existe. Puede que otra persona la haya eliminado; actualiza el listado.', self::ERROR_NO_ENCONTRADA];
            }
            if ($row['tipo_ecf'] !== null) {
                return ['error', 'Esta factura electrónica ya se envió a la DGII y no se puede eliminar. Para anularla, emite una nota de crédito.'];
            }
            if (!empty($row['pos_idempotency_key'])) {
                return ['error', self::MSG_SIMPLE_VENTA_POS, self::ERROR_VENTA_POS];
            }

            $this->conexion->beginTransaction();
            // Con abonos en Por cobrar no se borra; sin ellos, su cuenta se va con ella.
            $choque = CuentaGuardas::antesDeBorrar($this->conexion, 'factura_id', $id);
            if ($choque !== null) {
                $this->conexion->rollBack();
                return ['error', $choque, self::ERROR_CUENTA_CON_ABONOS];
            }
            $this->conexion->prepare('DELETE FROM factura_items WHERE factura_id = :id')->execute([':id' => $id]);
            $this->conexion->prepare('DELETE FROM facturas WHERE id = :id AND tipo_ecf IS NULL')->execute([':id' => $id]);
            $this->conexion->commit();
            return ['success', 'Factura eliminada'];
        } catch (PDOException $e) {
            if ($this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
            error_log('[facturas] no se pudo eliminar la factura simple ' . $id . ': ' . $e->getMessage());
            return ['error', 'No se pudo eliminar la factura. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.'];
        }
    }

    public function getFacturasPaginated($offset, $limit, $query = null, $estado = null, $tipoEcf = null)
    {
        try {
            $ambiente = $this->resolveActiveAmbiente();
            // Este listado es el de COMPROBANTES. Las facturas simples
            // (tipo_ecf NULL) tienen su propio modulo y su propio endpoint.
            //
            // El filtro es explicito a proposito: antes quedaban fuera solo de
            // rebote, porque el INSERT de simples no escribe ambiente_dgii y la
            // condicion de ambiente no las alcanzaba. Con el ambiente sin
            // resolver (sin DGII_ECF_ENVIRONMENT, o un tenant con ambiente
            // vacio) esa condicion se salta entera y las simples aparecian
            // mezcladas con los e-CF y contadas en la paginacion.
            $conditions = ['f.tipo_ecf IS NOT NULL'];
            $params = [];

            if ($query) {
                $conditions[] = "(f.no_factura LIKE :query OR cl.client_name LIKE :query OR f.NCF LIKE :query OR cl.rnc LIKE :query OR cl.company_name LIKE :query OR cl.phone_number LIKE :query OR cl.email LIKE :query OR EXISTS (SELECT 1 FROM factura_items fi WHERE fi.factura_id = f.id AND fi.description LIKE :query))";
                $params[':query'] = "%{$query}%";
            }
            if ($ambiente !== null) {
                $conditions[] = "f.ambiente_dgii = :ambiente";
                $params[':ambiente'] = $ambiente;
            }
            $this->applyEstadoTipoFilters($conditions, $params, $estado, $tipoEcf);

            $whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
            $sql = "SELECT f.*, cl.client_name, cl.company_name FROM facturas f LEFT JOIN clients cl ON f.client_id = cl.id {$whereClause} ORDER BY f.id DESC LIMIT :limit OFFSET :offset";
            $stmt = $this->conexion->prepare($sql);
            foreach ($params as $key => $val) {
                $stmt->bindValue($key, $val, \PDO::PARAM_STR);
            }
            $stmt->bindValue(':limit', (int)$limit, \PDO::PARAM_INT);
            $stmt->bindValue(':offset', (int)$offset, \PDO::PARAM_INT);
            $stmt->execute();
            $facturas = $stmt->fetchAll();
            foreach ($facturas as &$factura) {
                $factura['description'] = $this->getFacturaItemsDescription($factura['id']);
            }
            unset($factura);
            return $this->adjuntarNotasVinculadas($facturas);
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Pega a cada fila de facturas sus notas ("notas") y, si es una nota, el
     * comprobante que modifica ("modifica"). Ver vincularNotas() para la forma.
     *
     * Dos consultas por pagina (notas y originales), con IN (...): nunca una
     * por fila. Cada fila necesita id, e_ncf, tipo_ecf, ncf_modificado y
     * ambiente_dgii. Si la base falla, las filas salen igual, sin notas y con
     * "modifica" de solo el e-NCF: el listado no se cae por esto.
     */
    public function adjuntarNotasVinculadas(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $eNcfs = [];
        $modificados = [];
        foreach ($rows as $row) {
            $eNcf = trim((string) ($row['e_ncf'] ?? ''));
            if ($eNcf !== '') {
                $eNcfs[$eNcf] = true;
            }
            $ref = trim((string) ($row['ncf_modificado'] ?? ''));
            if ($ref !== '' && in_array((string) ($row['tipo_ecf'] ?? ''), self::TIPOS_NOTA, true)) {
                $modificados[$ref] = true;
            }
        }

        $notas = [];
        $originales = [];
        try {
            if ($eNcfs !== []) {
                $tipos = "'" . implode("', '", self::TIPOS_NOTA) . "'";
                $stmt = $this->conexion->prepare(
                    'SELECT id, e_ncf, tipo_ecf, codigo_modificacion, total, estado_dgii, date,
                            ncf_modificado, ambiente_dgii
                     FROM facturas
                     WHERE tipo_ecf IN (' . $tipos . ')
                       AND ncf_modificado IN (' . self::placeholders(count($eNcfs)) . ')
                       AND estado_dgii IN (' . self::sqlEstadosNotaVigente() . ')
                     ORDER BY id ASC'
                );
                $stmt->execute(array_keys($eNcfs));
                $notas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            if ($modificados !== []) {
                $stmt = $this->conexion->prepare(
                    'SELECT id, e_ncf, tipo_ecf, total, date, ambiente_dgii
                     FROM facturas
                     WHERE e_ncf IN (' . self::placeholders(count($modificados)) . ')
                     ORDER BY id ASC'
                );
                $stmt->execute(array_keys($modificados));
                $originales = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (PDOException $e) {
            error_log('[facturas] adjuntarNotasVinculadas: ' . $e->getMessage());
            $notas = [];
            $originales = [];
        }

        return self::vincularNotas($rows, $notas, $originales);
    }

    /**
     * Emparejamiento puro de adjuntarNotasVinculadas (se prueba sin DB en
     * tools/test_notas_vinculadas.php).
     *
     * $rows:       filas de facturas (id, e_ncf, tipo_ecf, ncf_modificado, ambiente_dgii).
     * $notas:      candidatas a nota (id, e_ncf, tipo_ecf, codigo_modificacion,
     *              total, estado_dgii, date, ncf_modificado, ambiente_dgii).
     * $originales: comprobantes que las notas de $rows modifican (id, e_ncf,
     *              tipo_ecf, total, date, ambiente_dgii).
     *
     * Devuelve $rows en el mismo orden, cada una con:
     *   notas    lista (quiza vacia), por id ascendente, de las E33/E34 vigentes
     *            (ESTADOS_NOTA_VIGENTE) cuyo ncf_modificado es el e_ncf de la fila
     *            en el mismo ambiente_dgii (NULL con NULL, como <=>):
     *            {id, e_ncf, tipo_ecf, codigo_modificacion, total, estado_dgii, date}.
     *            Fila sin e_ncf (p.ej. un intento archivado): [].
     *   modifica null, salvo en una E33/E34 con ncf_modificado:
     *            {id, e_ncf (= ncf_modificado), tipo_ecf, total, date}, con
     *            id/tipo_ecf/total/date null si el comprobante no esta en
     *            facturas en ese ambiente (p.ej. un NCF de papel).
     * El e-NCF se compara sin mayusculas/minusculas ni espacios en los bordes,
     * como la collation de la columna. total queda como texto (DECIMAL).
     */
    public static function vincularNotas(array $rows, array $notas, array $originales): array
    {
        $clave = static function ($eNcf, $ambiente): ?string {
            $eNcf = strtoupper(trim((string) ($eNcf ?? '')));
            if ($eNcf === '') {
                return null;
            }
            $ambiente = $ambiente === null ? "\0" : strtolower(trim((string) $ambiente));
            return $eNcf . '|' . $ambiente;
        };
        $texto = static fn($v): ?string => $v === null ? null : (string) $v;

        usort($notas, static fn($a, $b) => (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
        $notasPorOriginal = [];
        foreach ($notas as $n) {
            if (!in_array((string) ($n['tipo_ecf'] ?? ''), self::TIPOS_NOTA, true)
                || !in_array((string) ($n['estado_dgii'] ?? ''), self::ESTADOS_NOTA_VIGENTE, true)) {
                continue;
            }
            $k = $clave($n['ncf_modificado'] ?? null, $n['ambiente_dgii'] ?? null);
            if ($k === null) {
                continue;
            }
            $notasPorOriginal[$k][] = [
                'id' => (int) $n['id'],
                'e_ncf' => (string) $n['e_ncf'],
                'tipo_ecf' => (string) $n['tipo_ecf'],
                'codigo_modificacion' => $texto($n['codigo_modificacion'] ?? null),
                'total' => (string) $n['total'],
                'estado_dgii' => (string) $n['estado_dgii'],
                'date' => $texto($n['date'] ?? null),
            ];
        }

        $originalPorClave = [];
        foreach ($originales as $o) {
            $k = $clave($o['e_ncf'] ?? null, $o['ambiente_dgii'] ?? null);
            // El primero por id si hubiera repetidos (uk_e_ncf_amb no los
            // impide con ambiente NULL).
            if ($k !== null && (!isset($originalPorClave[$k]) || (int) $o['id'] < (int) $originalPorClave[$k]['id'])) {
                $originalPorClave[$k] = $o;
            }
        }

        foreach ($rows as &$row) {
            $ambiente = $row['ambiente_dgii'] ?? null;
            $k = $clave($row['e_ncf'] ?? null, $ambiente);
            $row['notas'] = $k !== null ? ($notasPorOriginal[$k] ?? []) : [];

            $row['modifica'] = null;
            $ref = trim((string) ($row['ncf_modificado'] ?? ''));
            if ($ref !== '' && in_array((string) ($row['tipo_ecf'] ?? ''), self::TIPOS_NOTA, true)) {
                $o = $originalPorClave[$clave($ref, $ambiente)] ?? null;
                $row['modifica'] = [
                    'id' => $o !== null ? (int) $o['id'] : null,
                    'e_ncf' => $ref,
                    'tipo_ecf' => $o !== null ? $texto($o['tipo_ecf'] ?? null) : null,
                    'total' => $o !== null ? $texto($o['total'] ?? null) : null,
                    'date' => $o !== null ? $texto($o['date'] ?? null) : null,
                ];
            }
        }
        unset($row);
        return $rows;
    }

    /** "?, ?, ?" para un IN (...) de $n valores. */
    private static function placeholders(int $n): string
    {
        return implode(', ', array_fill(0, $n, '?'));
    }

    /** ESTADOS_NOTA_VIGENTE como lista SQL: 'ACEPTADO', 'ACEPTADO_CONDICIONAL', ... */
    private static function sqlEstadosNotaVigente(): string
    {
        return EstadosEcf::sql(self::ESTADOS_NOTA_VIGENTE);
    }

    public function getFacturasCount($query = null, $estado = null, $tipoEcf = null)
    {
        try {
            $ambiente = $this->resolveActiveAmbiente();
            // Este listado es el de COMPROBANTES. Las facturas simples
            // (tipo_ecf NULL) tienen su propio modulo y su propio endpoint.
            //
            // El filtro es explicito a proposito: antes quedaban fuera solo de
            // rebote, porque el INSERT de simples no escribe ambiente_dgii y la
            // condicion de ambiente no las alcanzaba. Con el ambiente sin
            // resolver (sin DGII_ECF_ENVIRONMENT, o un tenant con ambiente
            // vacio) esa condicion se salta entera y las simples aparecian
            // mezcladas con los e-CF y contadas en la paginacion.
            $conditions = ['f.tipo_ecf IS NOT NULL'];
            $params = [];

            if ($query) {
                $conditions[] = "(f.no_factura LIKE :query OR cl.client_name LIKE :query OR f.NCF LIKE :query OR cl.rnc LIKE :query OR cl.company_name LIKE :query OR cl.phone_number LIKE :query OR cl.email LIKE :query OR EXISTS (SELECT 1 FROM factura_items fi WHERE fi.factura_id = f.id AND fi.description LIKE :query))";
                $params[':query'] = "%{$query}%";
            }
            if ($ambiente !== null) {
                $conditions[] = "f.ambiente_dgii = :ambiente";
                $params[':ambiente'] = $ambiente;
            }
            $this->applyEstadoTipoFilters($conditions, $params, $estado, $tipoEcf);

            $whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
            $sql = "SELECT COUNT(*) as total FROM facturas f LEFT JOIN clients cl ON f.client_id = cl.id {$whereClause}";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch();
            return $row ? (int)$row['total'] : 0;
        } catch (PDOException $e) {
            return 0;
        }
    }

    /**
     * Filtros compartidos del listado: estado ('aprobado'|'rechazado'|'pendiente',
     * ya normalizado por el controller) y tipo_ecf ('31'..'47', sin la 'E').
     * 'aprobado' incluye ACEPTADO_CONDICIONAL y los estados RFCE_*. 'pendiente'
     * es EstadosEcf::SIN_VEREDICTO: todo lo que no tiene veredicto de la DGII,
     * las filas en vuelo incluidas.
     *
     * Solo marcadores con nombre (:est0, :tipo_ecf): los mismos $params van a
     * bindValue() en getFacturasPaginated y a execute() en getFacturasCount.
     */
    private function applyEstadoTipoFilters(array &$conditions, array &$params, $estado, $tipoEcf): void
    {
        if ($estado === 'aprobado') {
            $conditions[] = "f.estado_dgii LIKE '%ACEPTADO%'";
        } elseif ($estado === 'rechazado') {
            $conditions[] = "f.estado_dgii LIKE '%RECHAZADO%'";
        } elseif ($estado === 'pendiente') {
            $marcas = [];
            foreach (EstadosEcf::SIN_VEREDICTO as $i => $estadoSinVeredicto) {
                $marcas[] = ":est{$i}";
                $params[":est{$i}"] = $estadoSinVeredicto;
            }
            $conditions[] = 'f.estado_dgii IN (' . implode(', ', $marcas) . ')';
        }
        if ($tipoEcf !== null && $tipoEcf !== '') {
            $conditions[] = "f.tipo_ecf = :tipo_ecf";
            $params[':tipo_ecf'] = $tipoEcf;
        }
    }

    /**
     * Get NCF information for a specific factura
     * @param int $factura_id The factura ID
     * @return array|null NCF data or null if not found
     */
    public function getNCF($factura_id)
    {
        try {
            $sql = "SELECT id, no_factura, NCF FROM facturas WHERE id = :id";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([':id' => $factura_id]);
            $result = $stmt->fetch();
            return $result ? $result : null;
        } catch (PDOException $e) {
            return null;
        }
    }

    /**
     * Campos de InformacionReferencia (notas E33/E34) tal como los guarda la
     * fila. Se persisten para mostrar el NCF modificado y el motivo en la
     * representacion impresa (norma DGII). Pura: no toca la DB.
     *
     * La razon se completa con un default si viene vacia, igual que
     * ECFXmlBuilder::normalizeNotaReferenceData(), para que el PDF y el XML
     * firmado muestren el mismo texto. El payload trae la fecha en d-m-Y y la
     * columna es DATE (Y-m-d); una fecha que no se puede leer queda null.
     *
     * @param array $factura lee solo 'informacion_referencia' (arreglo o ausente)
     * @return array{ncf_modificado:?string, fecha_ncf_modificado:?string, codigo_modificacion:?string, razon_modificacion:?string}
     */
    public static function normalizarNotaReferencia(array $factura, string $tipoEcf): array
    {
        $infoRef = is_array($factura['informacion_referencia'] ?? null) ? $factura['informacion_referencia'] : [];
        $razon = (string) ($infoRef['razon_modificacion'] ?? '');
        if ($razon === '' && in_array($tipoEcf, self::TIPOS_NOTA, true)) {
            $razon = $tipoEcf === '34'
                ? 'Nota de credito por ajuste de monto'
                : 'Nota de debito por ajuste de monto';
        }
        $fecha = null;
        if (($infoRef['fecha_ncf_modificado'] ?? '') !== '') {
            $dt = DateTime::createFromFormat('d-m-Y', (string) $infoRef['fecha_ncf_modificado']);
            $fecha = $dt ? $dt->format('Y-m-d') : null;
        }
        return [
            'ncf_modificado' => ($infoRef['ncf_modificado'] ?? '') !== '' ? (string) $infoRef['ncf_modificado'] : null,
            'fecha_ncf_modificado' => $fecha,
            'codigo_modificacion' => ($infoRef['codigo_modificacion'] ?? '') !== '' ? (string) $infoRef['codigo_modificacion'] : null,
            'razon_modificacion' => $razon !== '' ? $razon : null,
        ];
    }

    /**
     * Write-ahead (spec 4.6): guarda la fila del e-CF ANTES de enviarlo a la
     * DGII, en PENDIENTE_ENVIO, con el XML firmado (y el RFCE), el
     * codigo_seguridad y los items. Es una sola transaccion y se confirma aqui
     * mismo: al volver, la fila ya ocupa el numero y no queda ninguna
     * transaccion abierta durante el envio.
     *
     * Otra fila del mismo ambiente (o sin ambiente) con el mismo e-NCF:
     *   - reintentable (EstadosEcf::REINTENTABLES): se archiva
     *     (<estado>_ARCHIVADO, e_ncf NULL) y se inserta la nueva;
     *   - set de pruebas DGII re-corrido ($factura['set_pruebas'] y ambiente
     *     'certecf', la fila previa tambien 'certecf'): se archiva igual en
     *     cualquier estado (ACEPTADO, ENVIADO, ERROR...). La DGII reinicia el
     *     set entero ante un solo rechazo y exige reenviar los MISMOS e-NCF; en
     *     certificacion nada es fiscal. Tambien una ENVIO_INCIERTO: su envio ya
     *     termino sin respuesta de la DGII (timeout) y, si bloqueara, ese e-NCF
     *     del set no podria salir nunca mas (RFCE E32 de la empresa 133454394,
     *     2026-11-12: tres timeouts de RecepcionFC dejaron el set sin poder
     *     completarse). De las en vuelo solo bloquea la PENDIENTE_ENVIO
     *     reciente (pendienteSigueEnviando): su peticion puede seguir enviando;
     *   - cualquier otro caso: EcfNumeroOcupadoException, sin tocar nada. Fuera
     *     del set, una fila en vuelo (EstadosEcf::EN_VUELO) bloquea siempre; una
     *     sin estado o una venta del POS (pos_idempotency_key) bloquea siempre,
     *     tambien en el set.
     *
     * SELECT ... FOR UPDATE sobre un e-NCF que no existe toma gap locks que dos
     * sesiones pueden tener a la vez (REPEATABLE READ): el arbitro es la clave
     * unica uk_e_ncf_amb al insertar. 1062 es "ocupado"; 1213 (deadlock: InnoDB
     * ya deshizo la transaccion) se reintenta una vez y la segunda es "ocupado".
     * Cualquier otro PDOException (1048, 1452 de un producto borrado, 1205,
     * 1406 sin la migracion 028, la DB caida) se relanza: no queda fila, y la
     * emision devuelve el numero a la secuencia.
     *
     * Un 1062 sobre uk_facturas_pos_idem (la clave de idempotencia de la venta del
     * POS, migracion 030) no es "numero ocupado": esa venta ya tiene factura.
     * Sale EcfVentaRepetidaException con la clave; la transaccion se deshace
     * entera (tambien el archivo de una fila previa del numero) y la emision
     * devuelve el numero a la secuencia, porque ninguna fila lo ocupa.
     *
     * @param array $factura {date, client_id, client_name, total, tipo_pago, user_id, informacion_referencia, items[],
     *                       pos?: {turno_id, pos_empleado_id, pos_idempotency_key}, set_pruebas?: bool}
     *                       ($facturaInput del controller; sin 'no_factura', que toma el e-NCF). Con 'pos' la
     *                       fila es una venta del POS: el mismo INSERT guarda las columnas de la migracion 030
     *                       y envio_pendiente = 1 (nace sin veredicto; el reenvio del POS la busca). Sin 'pos'
     *                       el INSERT es el de siempre y no nombra ninguna de ellas. set_pruebas: el
     *                       strict_input del set de pruebas DGII (ver arriba); solo cuenta en 'certecf'.
     * @param array $ctx     ctx 'reservar' de ECFEmissionService::emitir: tipo_ecf, e_ncf, ambiente,
     *                       ambiente_secuencia, signed_xml, codigo_seguridad, fecha_emision_dgii, flujo,
     *                       rfce_xml, dispensado, rango_id, secuencia_valor, desde
     * @return array{factura_id:int, e_ncf:string, desde:string}
     * @throws EcfNumeroOcupadoException|EcfVentaRepetidaException|PDOException|InvalidArgumentException
     */
    public function reservarFacturaECF(array $factura, array $ctx): array
    {
        // Con ambiente NULL la clave (e_ncf, ambiente_dgii) no protege la fila:
        // un indice unico deja repetir NULL.
        if (trim((string) ($ctx['ambiente'] ?? '')) === '') {
            throw new InvalidArgumentException('reservarFacturaECF: ambiente vacio; uk_e_ncf_amb no protegeria la fila');
        }
        $eNcf = (string) ($ctx['e_ncf'] ?? '');
        $ambiente = trim((string) $ctx['ambiente']);
        $ambienteSecuencia = (string) ($ctx['ambiente_secuencia'] ?? '');
        if ($ambiente !== $ambienteSecuencia) {
            // Riesgo 6 del spec: el numero salio de la secuencia de un ambiente
            // y la fila queda en el ambiente del token. Se avisa y se sigue.
            error_log(sprintf('[ECF e-NCF=%s] reservar: ambiente del token %s distinto del de la secuencia %s',
                $eNcf, $ambiente, $ambienteSecuencia));
        }
        $nota = self::normalizarNotaReferencia($factura, (string) ($ctx['tipo_ecf'] ?? ''));
        // Re-correr el set de pruebas: solo en certificacion, nunca en ecf ni testecf.
        $setPruebas = ($factura['set_pruebas'] ?? false) === true && $ambiente === 'certecf';

        // Venta del POS: el bloque 'pos' agrega al INSERT las columnas de la migracion 030.
        // Sin clave de idempotencia no habria idempotencia ni 1062 que distinguir: se rechaza
        // antes de tocar la base (pos_idempotency_key es CHAR(36)).
        $pos = is_array($factura['pos'] ?? null) ? $factura['pos'] : null;
        $clavePos = null;
        if ($pos !== null) {
            $clavePos = trim((string) ($pos['pos_idempotency_key'] ?? ''));
            if ($clavePos === '' || strlen($clavePos) > 36) {
                throw new InvalidArgumentException('reservarFacturaECF: pos.pos_idempotency_key vacia o de mas de 36 caracteres');
            }
        }

        for ($intento = 1; ; $intento++) {
            try {
                $this->conexion->beginTransaction();

                // respuesta_dgii: la meta 'desde' de una fila en vuelo (pendienteSigueEnviando).
                $previas = $this->conexion->prepare(
                    'SELECT id, ambiente_dgii, pos_idempotency_key, estado_dgii, respuesta_dgii FROM facturas
                     WHERE e_ncf = :e AND (ambiente_dgii = :amb OR ambiente_dgii IS NULL) FOR UPDATE'
                );
                $previas->execute([':e' => $eNcf, ':amb' => $ambiente]);
                foreach ($previas->fetchAll(PDO::FETCH_ASSOC) as $previa) {
                    $estadoPrevio = (string) ($previa['estado_dgii'] ?? '');
                    $reintentable = in_array($estadoPrevio, EstadosEcf::REINTENTABLES, true);
                    // Corrida anterior del set: una fila sin ambiente puede ser de
                    // produccion y una venta del POS (envio_pendiente, su reenvio
                    // automatico) no es del set. De las en vuelo solo bloquea la
                    // PENDIENTE_ENVIO reciente, que puede estar enviandose ahora
                    // mismo; una ENVIO_INCIERTO ya termino su intento sin respuesta
                    // y el set tiene que poder reenviar ese mismo e-NCF.
                    $delSetAnterior = !$reintentable && $setPruebas && $estadoPrevio !== ''
                        && ($previa['ambiente_dgii'] ?? null) === 'certecf'
                        && ($previa['pos_idempotency_key'] ?? null) === null
                        && !self::pendienteSigueEnviando($estadoPrevio, $previa['respuesta_dgii'] ?? null);
                    if (!$reintentable && !$delSetAnterior) {
                        $this->deshacer();
                        throw new EcfNumeroOcupadoException($eNcf, $ambiente, 'fila ' . (int) $previa['id'] . ' en ' . $estadoPrevio);
                    }
                    if ($delSetAnterior) {
                        error_log(sprintf('[ECF e-NCF=%s] reservar: set de pruebas re-corrido, se archiva la fila %d en %s',
                            $eNcf, (int) $previa['id'], $estadoPrevio));
                    }
                    // Intento anterior que la DGII no uso (o de un set que reinicio):
                    // se archiva para guardar la historia, y e_ncf NULL libera la clave unica. El estado
                    // leido va en el WHERE (compare-and-set) aunque el FOR UPDATE
                    // ya lo proteja.
                    $archivo = $this->conexion->prepare(
                        "UPDATE facturas SET e_ncf = NULL, estado_dgii = CONCAT(estado_dgii, '_ARCHIVADO') WHERE id = :id AND estado_dgii = :visto"
                    );
                    $archivo->execute([':id' => (int) $previa['id'], ':visto' => $estadoPrevio]);
                    if ($archivo->rowCount() === 0) {
                        $this->deshacer();
                        throw new EcfNumeroOcupadoException($eNcf, $ambiente, 'archivo sin coincidencia');
                    }
                }

                $stmt = $this->conexion->prepare('INSERT INTO facturas
                    (no_factura, date, client_id, client_name, total, tipo_pago, NCF, user_id,
                     tipo_ecf, e_ncf, track_id, estado_dgii, codigo_seguridad,
                     fecha_emision_dgii, ambiente_dgii, xml_firmado, respuesta_dgii,
                     rfce_xml, rfce_track_id, rfce_estado, rfce_respuesta, secuencia_utilizada,
                     ncf_modificado, fecha_ncf_modificado, codigo_modificacion, razon_modificacion'
                    . ($pos !== null ? ', turno_id, pos_empleado_id, pos_idempotency_key, envio_pendiente' : '') . ')
                    VALUES
                    (:no_factura, :date, :client_id, :client_name, :total, :tipo_pago, NULL, :user_id,
                     :tipo_ecf, :e_ncf, :track_id, :estado_dgii, :codigo_seguridad,
                     :fecha_emision_dgii, :ambiente_dgii, :xml_firmado, :respuesta_dgii,
                     :rfce_xml, :rfce_track_id, :rfce_estado, :rfce_respuesta, :secuencia_utilizada,
                     :ncf_modificado, :fecha_ncf_modificado, :codigo_modificacion, :razon_modificacion'
                    . ($pos !== null ? ', :turno_id, :pos_empleado_id, :pos_idempotency_key, :envio_pendiente' : '') . ')');
                $stmt->execute([
                    ':no_factura' => $eNcf,
                    ':date' => $factura['date'],
                    ':client_id' => $factura['client_id'],
                    ':client_name' => $factura['client_name'],
                    ':total' => $factura['total'],
                    ':tipo_pago' => (int) ($factura['tipo_pago'] ?? 1),
                    ':user_id' => $factura['user_id'] ?? null,
                    ':tipo_ecf' => (string) ($ctx['tipo_ecf'] ?? ''),
                    ':e_ncf' => $eNcf,
                    ':track_id' => null,
                    ':estado_dgii' => EstadosEcf::PENDIENTE_ENVIO,
                    ':codigo_seguridad' => $ctx['codigo_seguridad'] ?? null,
                    ':fecha_emision_dgii' => $ctx['fecha_emision_dgii'] ?? null,
                    ':ambiente_dgii' => $ambiente,
                    ':xml_firmado' => $ctx['signed_xml'] ?? null,
                    // Solo la meta del envio (spec 6.3), nunca XML.
                    ':respuesta_dgii' => self::json(['fase' => EstadosEcf::PENDIENTE_ENVIO] + self::metaEnVuelo($ctx)),
                    ':rfce_xml' => $ctx['rfce_xml'] ?? null,
                    ':rfce_track_id' => null,
                    ':rfce_estado' => null,
                    ':rfce_respuesta' => null,
                    ':secuencia_utilizada' => null,
                    ':ncf_modificado' => $nota['ncf_modificado'],
                    ':fecha_ncf_modificado' => $nota['fecha_ncf_modificado'],
                    ':codigo_modificacion' => $nota['codigo_modificacion'],
                    ':razon_modificacion' => $nota['razon_modificacion'],
                ] + ($pos === null ? [] : [
                    ':turno_id' => isset($pos['turno_id']) ? (int) $pos['turno_id'] : null,
                    ':pos_empleado_id' => isset($pos['pos_empleado_id']) ? (int) $pos['pos_empleado_id'] : null,
                    ':pos_idempotency_key' => $clavePos,
                    // La venta nace sin veredicto: el reenvio automatico del POS la busca.
                    ':envio_pendiente' => EstadosEcf::envioPendiente(EstadosEcf::PENDIENTE_ENVIO),
                ]));
                $facturaId = (int) $this->conexion->lastInsertId();

                // Retencion de ISR (migracion 044): las columnas se nombran SOLO si alguna linea la
                // trae. Asi un tenant que aun no corrio la 044 y no usa ISR emite igual que siempre.
                $conIsr = false;
                foreach ($factura['items'] as $item) {
                    if (($item['isr_retencion_porcentaje'] ?? null) !== null && $item['isr_retencion_porcentaje'] !== '') {
                        $conIsr = true;
                        break;
                    }
                }
                $itemSql = 'INSERT INTO factura_items
                    (factura_id, product_id, description, amount, quantity, subtotal, descuento_monto,
                     indicador_facturacion, indicador_bien_servicio, unidad_medida, itbis_amount'
                    . ($conIsr ? ', isr_retencion_porcentaje, isr_retenido' : '') . ')
                    VALUES
                    (:factura_id, :product_id, :description, :amount, :quantity, :subtotal, :descuento_monto,
                     :indicador_facturacion, :indicador_bien_servicio, :unidad_medida, :itbis_amount'
                    . ($conIsr ? ', :isr_retencion_porcentaje, :isr_retenido' : '') . ')';
                $itemStmt = $this->conexion->prepare($itemSql);
                foreach ($factura['items'] as $item) {
                    // Precio a 4 y cantidad a 3, lo que guardan amount DECIMAL(18,4) y
                    // quantity DECIMAL(12,3). La emision ya los manda normalizados
                    // (EcfItemMapper::normalizarCantidadPrecio: 4 y 2, lo del XML);
                    // esto solo deja explicito lo que queda en la base.
                    $amount = round((float) ($item['amount'] ?? 0), 4);
                    $quantity = round((float) ($item['quantity'] ?? 1), 3);
                    $subtotal = isset($item['subtotal']) ? (float) $item['subtotal'] : round($amount * $quantity, 2);
                    $itemStmt->execute([
                        ':factura_id' => $facturaId,
                        ':product_id' => $item['product_id'] ?? null,
                        ':description' => $item['description'] ?? '',
                        ':amount' => $amount,
                        ':quantity' => $quantity,
                        ':subtotal' => $subtotal,
                        ':descuento_monto' => (float) ($item['descuento_monto'] ?? 0),
                        ':indicador_facturacion' => (int) ($item['indicador_facturacion'] ?? 1),
                        ':indicador_bien_servicio' => (int) ($item['indicador_bien_servicio'] ?? 2),
                        ':unidad_medida' => (string) ($item['unidad_medida'] ?? '43'),
                        ':itbis_amount' => (float) ($item['itbis_amount'] ?? 0),
                    ] + (!$conIsr ? [] : [
                        ':isr_retencion_porcentaje' => ($item['isr_retencion_porcentaje'] ?? null) !== null && $item['isr_retencion_porcentaje'] !== ''
                            ? round((float) $item['isr_retencion_porcentaje'], 2) : null,
                        ':isr_retenido' => ($item['isr_retenido'] ?? null) !== null && $item['isr_retenido'] !== ''
                            ? round((float) $item['isr_retenido'], 2) : null,
                    ]));
                }

                $this->conexion->commit();
                return ['factura_id' => $facturaId, 'e_ncf' => $eNcf, 'desde' => (string) ($ctx['desde'] ?? '')];
            } catch (PDOException $e) {
                $this->deshacer();
                // Codigo del driver, no el SQLSTATE: 23000 tambien cubre 1048 y 1452.
                $codigo = (int) ($e->errorInfo[1] ?? 0);
                if ($codigo === 1062) {
                    // La clave unica de la venta del POS no es "numero ocupado": esa venta
                    // ya tiene factura. MySQL 8 nombra la clave 'facturas.uk_facturas_pos_idem',
                    // MariaDB y MySQL 5.7 solo 'uk_facturas_pos_idem'.
                    if ($clavePos !== null && str_contains((string) ($e->errorInfo[2] ?? $e->getMessage()), 'uk_facturas_pos_idem')) {
                        throw new EcfVentaRepetidaException($clavePos, $e);
                    }
                    throw new EcfNumeroOcupadoException($eNcf, $ambiente, 'clave duplicada (1062)', $e);
                }
                if ($codigo === 1213 && $intento === 1) {
                    error_log(sprintf('[ECF e-NCF=%s] reservar: deadlock (1213), reintento', $eNcf));
                    continue;
                }
                if ($codigo === 1213) {
                    throw new EcfNumeroOcupadoException($eNcf, $ambiente, 'deadlock (1213) dos veces', $e);
                }
                throw $e;
            } catch (Throwable $e) {
                $this->deshacer();
                throw $e;
            }
        }
    }

    /**
     * true si una fila en vuelo puede estar enviandose todavia en otra peticion:
     * una PENDIENTE_ENVIO reservada hace menos de SET_PRUEBAS_PENDIENTE_VIEJA_SEG
     * (meta 'desde', hora de este servidor PHP, la misma de time()), o sin
     * 'desde' legible (no se sabe: se trata como viva). Una ENVIO_INCIERTO
     * nunca: su peticion ya termino de enviar, o murio y el registro de cierre
     * la marco. Cualquier otro estado tampoco. Pura: no toca la DB; $ahora es
     * time() salvo en las pruebas.
     */
    public static function pendienteSigueEnviando(string $estado, ?string $respuestaDgii, ?int $ahora = null): bool
    {
        if ($estado !== EstadosEcf::PENDIENTE_ENVIO) {
            return false;
        }
        $texto = self::metaEnvio($respuestaDgii)['desde'] ?? null;
        $desde = is_string($texto) ? strtotime($texto) : false;
        if ($desde === false) {
            return true;
        }
        return (($ahora ?? time()) - $desde) < self::SET_PRUEBAS_PENDIENTE_VIEJA_SEG;
    }

    /** Meta del envio para respuesta_dgii (spec 6.3), sin XML. La lee metaEnvio(). */
    private static function metaEnVuelo(array $ctx): array
    {
        $meta = [
            'desde' => $ctx['desde'] ?? null,
            'flujo' => $ctx['flujo'] ?? null,
            'ambiente_secuencia' => $ctx['ambiente_secuencia'] ?? null,
            'dispensado' => $ctx['dispensado'] ?? null,
            'rango_id' => $ctx['rango_id'] ?? null,
            'secuencia_valor' => $ctx['secuencia_valor'] ?? null,
        ];
        // Venta del POS numerada fuera de rango (ncfModel::dispenseSinRango): la marca solo
        // existe cuando es true, asi el resto de las filas guarda la meta de siempre.
        if (!empty($ctx['sin_rango'])) {
            $meta['sin_rango'] = true;
        }
        return $meta;
    }

    /** JSON para respuesta_dgii / rfce_respuesta: null queda null; UTF-8 invalido se sustituye en vez de fallar. */
    private static function json(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $json = json_encode($valor, JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? null : $json;
    }

    /** rollBack si hay transaccion abierta; un fallo del rollBack no tapa el error original. */
    private function deshacer(): void
    {
        try {
            if ($this->conexion->inTransaction()) {
                $this->conexion->rollBack();
            }
        } catch (Throwable $e) {
            error_log('[ECF] reservarFacturaECF: rollBack fallo: ' . $e->getMessage());
        }
    }

    /**
     * Anota la respuesta de la DGII en una fila en vuelo (hook 'confirmar').
     * Un solo UPDATE en autocommit con la precondicion de estado: si otra
     * escritura ya movio la fila no la pisa y devuelve false (el servicio lo
     * registra como CONFIRM_RACE y no toca la secuencia). Reemplaza la meta de
     * respuesta_dgii por la respuesta: quien necesite rango_id o
     * secuencia_valor la lee antes con metaEnvio().
     *
     * Un cuerpo de texto (2xx sin JSON, un error en HTML) se recorta a 4000
     * caracteres antes de codificarlo: respuesta_dgii es TEXT. Una respuesta
     * NULL (el flujo RFCE no tiene respuesta del e-CF) queda NULL.
     * secuencia_utilizada va como entero o NULL: con prepares emulados un false
     * llegaria como '' y el modo estricto lo rechaza (1366); updateECFEstado
     * castea igual.
     *
     * En el mismo UPDATE (nunca en otro) se escribe envio_pendiente, solo en filas
     * del POS (pos_idempotency_key NOT NULL; las de la app no lo tocan):
     * EstadosEcf::envioPendiente del estado nuevo, o sea 1 si el veredicto sigue
     * abierto (ENVIADO, EN_PROCESO, RFCE_ENVIADO, RFCE_EN_PROCESO) y 0 en
     * cualquier otro. Nombra pos_idempotency_key y envio_pendiente, asi que la
     * migracion 030 es parte de la compuerta de despliegue de este cambio.
     *
     * Un PDOException se propaga: el servicio lo trata como fallo al confirmar.
     *
     * @param array $ctx lee estado, track_id, dgii_response, rfce_track_id, rfce_estado, rfce_response
     *                   y secuencia_utilizada (?bool); el resto del ctx 'confirmar' se ignora
     * @return bool false si la fila ya no estaba en vuelo
     */
    public function confirmarFacturaECF(int $id, array $ctx): bool
    {
        $recortar = static fn($cuerpo) => is_string($cuerpo) ? mb_substr($cuerpo, 0, 4000) : $cuerpo;
        $secuencia = $ctx['secuencia_utilizada'] ?? null;
        $estado = (string) ($ctx['estado'] ?? '');
        $stmt = $this->conexion->prepare(
            'UPDATE facturas SET estado_dgii = :estado, track_id = :track_id, respuesta_dgii = :resp,
                    secuencia_utilizada = :sec, rfce_track_id = :rtid, rfce_estado = :rest, rfce_respuesta = :rresp,
                    envio_pendiente = CASE WHEN pos_idempotency_key IS NOT NULL THEN :pend ELSE envio_pendiente END
              WHERE id = :id AND estado_dgii IN (' . EstadosEcf::sql(EstadosEcf::EN_VUELO) . ')'
        );
        $stmt->execute([
            ':estado' => $estado,
            ':track_id' => $ctx['track_id'] ?? null,
            ':resp' => self::json($recortar($ctx['dgii_response'] ?? null)),
            ':sec' => $secuencia === null ? null : (int) $secuencia,
            ':rtid' => $ctx['rfce_track_id'] ?? null,
            ':rest' => $ctx['rfce_estado'] ?? null,
            ':rresp' => self::json($recortar($ctx['rfce_response'] ?? null)),
            ':pend' => EstadosEcf::envioPendiente($estado),
            ':id' => $id,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Deja la fila en ENVIO_INCIERTO (hook 'incierto'): el envio o la
     * confirmacion fallaron y no se sabe si la DGII tiene el e-CF. Solo desde
     * PENDIENTE_ENVIO. respuesta_dgii guarda la meta del envio y el fallo
     * (spec 6.3), nunca XML: signed_xml, rfce_xml y xml_firmado se quitan del
     * ctx por si acaso, y el error se recorta a 2000 caracteres.
     *
     * En el mismo UPDATE deja envio_pendiente = 1 (EstadosEcf::envioPendiente de
     * ENVIO_INCIERTO), solo en filas del POS (pos_idempotency_key NOT NULL): el
     * reenvio automatico del POS consulta y reenvia esa venta.
     *
     * Nunca lanza: lo llaman el catch del envio y el registro de cierre
     * (shutdown), donde una excepcion taparia el fallo original. Si no puede
     * escribir deja una linea en el log con el e-NCF y devuelve false; la fila
     * queda en PENDIENTE_ENVIO.
     *
     * @param array $ctx ctxSinXml(ctx 'reservar') + reserva + fase_fallida + clase + error
     *                   + resultado_parcial (no viene desde el registro de cierre)
     */
    public function marcarEnvioIncierto(int $id, array $ctx): bool
    {
        try {
            unset($ctx['signed_xml'], $ctx['rfce_xml'], $ctx['xml_firmado']);
            $meta = ['fase' => EstadosEcf::ENVIO_INCIERTO] + self::metaEnVuelo($ctx) + [
                'fase_fallida' => $ctx['fase_fallida'] ?? null,
                'clase' => $ctx['clase'] ?? null,
                'error' => isset($ctx['error']) ? mb_substr((string) $ctx['error'], 0, 2000) : null,
                'resultado_parcial' => $ctx['resultado_parcial'] ?? null,
                'intentos' => 0,
            ];
            $stmt = $this->conexion->prepare(
                "UPDATE facturas SET estado_dgii = 'ENVIO_INCIERTO', respuesta_dgii = :json,
                        envio_pendiente = CASE WHEN pos_idempotency_key IS NOT NULL THEN :pend ELSE envio_pendiente END
                  WHERE id = :id AND estado_dgii = 'PENDIENTE_ENVIO'"
            );
            $stmt->execute([
                ':json' => self::json($meta),
                ':pend' => EstadosEcf::envioPendiente(EstadosEcf::ENVIO_INCIERTO),
                ':id' => $id,
            ]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            error_log(sprintf('[ECF e-NCF=%s factura_id=%d] marcarEnvioIncierto fallo: %s',
                (string) ($ctx['e_ncf'] ?? ($ctx['reserva']['e_ncf'] ?? '?')), $id, $e->getMessage()));
            return false;
        }
    }

    /**
     * true si la fila existe. El catch de la emision lo usa para saber si una
     * reserva sobrevivio (spec 4.7). Un PDOException se propaga.
     */
    public function existeFactura(int $id): bool
    {
        $stmt = $this->conexion->prepare('SELECT 1 FROM facturas WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Estado que la consulta de la app (GET /estado) trajo de la DGII. En el MISMO UPDATE (nunca en otro)
     * se escribe envio_pendiente, solo en filas del POS (pos_idempotency_key NOT NULL; las de la app no lo
     * tocan): EstadosEcf::envioPendiente del estado nuevo, o sea 1 si el veredicto sigue abierto y 0 en
     * cualquier otro (ERROR y NO_ENCONTRADO incluidos: ese numero no se reenvia solo). Asi una venta del POS
     * que la app resuelve antes que el reenvio automatico sale de la lista de pendientes. Nombra
     * pos_idempotency_key y envio_pendiente: la migracion 030 es parte de la compuerta de despliegue.
     */
    public function updateECFEstado(int $facturaId, string $estado, ?array $dgiiResponse = null): bool
    {
        try {
            // DGII devuelve `secuenciaUtilizada` (bool) en la consulta de estado.
            // false => el e-NCF puede reutilizarse en un nuevo envio. NULL si no viene.
            $secuenciaUtilizada = null;
            if (is_array($dgiiResponse) && array_key_exists('secuenciaUtilizada', $dgiiResponse)) {
                $secuenciaUtilizada = (int) filter_var($dgiiResponse['secuenciaUtilizada'], FILTER_VALIDATE_BOOLEAN);
            }
            $sql = 'UPDATE facturas SET estado_dgii = :estado, respuesta_dgii = :resp,
                           secuencia_utilizada = :secuencia,
                           envio_pendiente = CASE WHEN pos_idempotency_key IS NULL THEN envio_pendiente ELSE :pend END
                    WHERE id = :id';
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([
                ':estado' => $estado,
                ':resp' => $dgiiResponse !== null ? json_encode($dgiiResponse) : null,
                ':secuencia' => $secuenciaUtilizada,
                ':pend' => EstadosEcf::envioPendiente($estado),
                ':id' => $facturaId,
            ]);
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Completa rfce_estado y rfce_respuesta de un RFCE que nunca tuvo respuesta de
     * RecepcionFC (quedo ENVIO_INCIERTO) con lo que la DGII contesto despues en la
     * consulta por codigo de seguridad. Solo si rfce_estado sigue NULL: el de un
     * envio que si tuvo respuesta no se pisa. Sin esto la fila resuelta quedaba con
     * estado_dgii RFCE_ACEPTADO y rfce_estado NULL, y lo que lista los RFCE por esa
     * columna (el ZIP de XML integros de cert.html) no la veia. Nunca lanza: el
     * veredicto ya quedo en estado_dgii (updateECFEstado); esto es un dato de apoyo.
     *
     * @param string $estado el de la consulta, sin el prefijo RFCE_ (ACEPTADO, RECHAZADO, NO_ENCONTRADO...)
     */
    public function completarRfceConsultado(int $facturaId, string $estado, ?array $respuesta): bool
    {
        try {
            $stmt = $this->conexion->prepare(
                'UPDATE facturas SET rfce_estado = :estado, rfce_respuesta = :resp WHERE id = :id AND rfce_estado IS NULL'
            );
            $stmt->execute([':estado' => $estado, ':resp' => self::json($respuesta), ':id' => $facturaId]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('[ECF] completarRfceConsultado factura_id=' . $facturaId . ' fallo: ' . $e->getMessage());
            return false;
        }
    }

    public function getXmlFirmado(int $facturaId, string $type = 'ecf'): ?array
    {
        $column = $type === 'rfce' ? 'rfce_xml' : 'xml_firmado';
        $sql = "SELECT e_ncf, tipo_ecf, {$column} AS xml FROM facturas WHERE id = :id";
        $stmt = $this->conexion->prepare($sql);
        $stmt->execute([':id' => $facturaId]);
        $row = $stmt->fetch();
        if (!$row || empty($row['xml'])) {
            return null;
        }
        return $row;
    }

    public function getActiveAmbiente(): ?string
    {
        return $this->resolveActiveAmbiente();
    }

    /** Ambiente activo: per-tenant (tenants.ambiente) o global del .env. */
    private function resolveActiveAmbiente(): ?string
    {
        return AmbienteResolver::active();
    }

    public function getECFStats(): array
    {
        try {
            $ambiente = $this->resolveActiveAmbiente();
            $ambFilter = $ambiente !== null ? "AND ambiente_dgii = '{$ambiente}'" : '';
            // Filas en vuelo (PENDIENTE_ENVIO, ENVIO_INCIERTO) de la APP: la DGII aun
            // no dio veredicto, asi que no son dinero ni ventas. Se cuentan como
            // filas (total_ecf, por_tipo.total, por_estado, total_emitidos)
            // pero no suman en ningun monto ni serie de ventas. Las del POS
            // (pos_idempotency_key no nulo) SI suman, como en el reporte de
            // ventas: el recibo ya se imprimio y el dinero ya se cobro.
            $enVuelo = EstadosEcf::sql(EstadosEcf::EN_VUELO);
            // Los dos criterios que repiten varias consultas, armados una sola vez.
            // $montoSinVuelo: SUM(total) sin las filas en vuelo (resumen.monto_total
            // y por_tipo.monto_total). $estadoCuenta: el estado de una fila que si
            // cuenta (resumen.monto_neto y, con el AND, $notRechazado). "IS NULL OR
            // (...)": NULL NOT IN (...) da NULL y dejaria fuera una fila sin estado
            // que hoy si cuenta; en el CASE de $montoSinVuelo el NULL cae en ELSE.
            $montoSinVuelo = "COALESCE(SUM(CASE WHEN estado_dgii IN ({$enVuelo}) AND pos_idempotency_key IS NULL THEN 0 ELSE total END), 0)";
            $estadoCuenta = "estado_dgii IS NULL OR (estado_dgii NOT LIKE '%RECHAZADO%' AND (estado_dgii NOT IN ({$enVuelo}) OR pos_idempotency_key IS NOT NULL))";

            // monto_total: la suma de los e-CF, sin las filas en vuelo de la app (la
            // nota de credito suma y los rechazados tambien, como siempre).
            // monto_neto: lo que de verdad se emitio. La nota de credito (E34)
            // resta; no cuentan los rechazados (RECHAZADO, RECHAZADO_ARCHIVADO,
            // RFCE_RECHAZADO, el mismo criterio de $notRechazado mas abajo) ni
            // las filas en vuelo de la app.
            $resumen = $this->conexion->query(
                "SELECT COUNT(*) as total_ecf,
                        {$montoSinVuelo} as monto_total,
                        COALESCE(SUM(CASE WHEN {$estadoCuenta}
                                          THEN CASE WHEN tipo_ecf = '34' THEN -total ELSE total END
                                          ELSE 0 END), 0) as monto_neto,
                        COUNT(DISTINCT tipo_ecf) as tipos_distintos,
                        MIN(fecha_emision_dgii) as primer_ecf,
                        MAX(fecha_emision_dgii) as ultimo_ecf
                 FROM facturas WHERE tipo_ecf IS NOT NULL {$ambFilter}"
            )->fetch(PDO::FETCH_ASSOC);

            $porTipo = $this->conexion->query(
                "SELECT tipo_ecf,
                        COUNT(*) as total,
                        {$montoSinVuelo} as monto_total,
                        SUM(CASE WHEN estado_dgii = 'ACEPTADO' THEN 1 ELSE 0 END) as aceptados,
                        SUM(CASE WHEN estado_dgii LIKE 'RFCE_%' THEN 1 ELSE 0 END) as rfce,
                        SUM(CASE WHEN estado_dgii LIKE '%RECHAZADO%' THEN 1 ELSE 0 END) as rechazados,
                        SUM(CASE WHEN estado_dgii = 'ENVIADO' THEN 1 ELSE 0 END) as enviados,
                        MAX(fecha_emision_dgii) as ultimo_emitido
                 FROM facturas WHERE tipo_ecf IS NOT NULL {$ambFilter}
                 GROUP BY tipo_ecf ORDER BY tipo_ecf"
            )->fetchAll(PDO::FETCH_ASSOC);

            $porEstado = $this->conexion->query(
                "SELECT COALESCE(estado_dgii, 'PENDIENTE') as estado,
                        COUNT(*) as total,
                        COALESCE(SUM(total), 0) as monto_total
                 FROM facturas WHERE tipo_ecf IS NOT NULL {$ambFilter}
                 GROUP BY estado_dgii ORDER BY total DESC"
            )->fetchAll(PDO::FETCH_ASSOC);

            // e-CF emitidos por mes, de todos los tipos (compras E41/E43/E47
            // incluidas). Sin los rechazados (RECHAZADO, RECHAZADO_ARCHIVADO,
            // RFCE_RECHAZADO) ni las filas en vuelo de la app; conserva NULL/PENDIENTE.
            // NO son ventas: para eso estan ventas_por_mes / ventas_por_dia, que
            // usan este mismo filtro por $esVenta.
            $notRechazado = "AND ({$estadoCuenta})";
            $porMes = $this->conexion->query(
                "SELECT DATE_FORMAT(fecha_emision_dgii, '%Y-%m') as mes,
                        COUNT(*) as total,
                        COALESCE(SUM(total), 0) as monto_total
                 FROM facturas
                 WHERE tipo_ecf IS NOT NULL {$ambFilter} {$notRechazado}
                   AND fecha_emision_dgii >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                 GROUP BY mes ORDER BY mes DESC"
            )->fetchAll(PDO::FETCH_ASSOC);

            // Ventas en e-CF para el dashboard, con las reglas de ReporteVentasModel
            // (sus constantes, no una copia): suman los tipos de venta y las notas,
            // la nota de credito resta y E41/E43/E47 no entran. Agrupa por `date`
            // como el reporte, para que "Ventas del mes" cuadre con el. Las simples
            // no van aqui: las suma /api/facturas-simples/stats. Por dia y no solo
            // "hoy" por lo mismo que alli: el "hoy" lo decide el navegador.
            $tiposVenta = implode(',', array_map(
                [$this->conexion, 'quote'],
                array_merge(ReporteVentasModel::TIPOS_VENTA, ReporteVentasModel::TIPOS_NOTA)
            ));
            $tipoResta = $this->conexion->quote(ReporteVentasModel::TIPO_RESTA);
            $esVenta = "tipo_ecf IN ({$tiposVenta}) {$ambFilter} {$notRechazado}";
            $montoVenta = "COALESCE(SUM(CASE WHEN tipo_ecf = {$tipoResta} THEN -total ELSE total END), 0)";

            $ventasPorMes = $this->conexion->query(
                "SELECT DATE_FORMAT(date, '%Y-%m') as mes,
                        COUNT(*) as total,
                        {$montoVenta} as monto_total
                 FROM facturas
                 WHERE {$esVenta} AND date >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                 GROUP BY mes ORDER BY mes DESC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $ventasPorDia = $this->conexion->query(
                "SELECT DATE_FORMAT(date, '%Y-%m-%d') as dia,
                        COUNT(*) as total,
                        {$montoVenta} as monto_total
                 FROM facturas
                 WHERE {$esVenta} AND date >= DATE_SUB(CURDATE(), INTERVAL 31 DAY)
                 GROUP BY dia ORDER BY dia DESC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $ambSeqFilter = $ambiente !== null ? "AND ns.ambiente = '{$ambiente}'" : "AND ns.ambiente = 'certecf'";
            $secuenciaActual = ncfModel::sqlSecuenciaActual($this->conexion, $ambiente ?? 'certecf');
            // Varias filas por tipo = rangos autorizados DGII: se agregan por tipo.
            // restantes = capacidad disponible en rangos vigentes (NULL = sin limite
            // registrado); vencimiento = el del rango vigente mas proximo a dispensar.
            $secuencias = $this->conexion->query(
                "SELECT ns.type,
                        {$secuenciaActual} as secuencia_actual,
                        COALESCE(MAX(f.total_emitidos), 0) as total_emitidos,
                        SUM(CASE WHEN ns.numero_hasta IS NOT NULL
                                  AND (ns.fecha_vencimiento IS NULL OR ns.fecha_vencimiento >= CURDATE())
                                 THEN GREATEST(ns.numero_hasta - ns.current_value, 0) END) as restantes,
                        MIN(CASE WHEN (ns.numero_hasta IS NULL OR ns.current_value < ns.numero_hasta)
                                  AND (ns.fecha_vencimiento IS NULL OR ns.fecha_vencimiento >= CURDATE())
                                 THEN ns.fecha_vencimiento END) as vencimiento
                 FROM ncf_sequences ns
                 LEFT JOIN (
                     SELECT CONCAT('E', tipo_ecf) as type, COUNT(*) as total_emitidos
                     FROM facturas WHERE tipo_ecf IS NOT NULL {$ambFilter} GROUP BY tipo_ecf
                 ) f ON ns.type = f.type
                 WHERE ns.type LIKE 'E%' {$ambSeqFilter}
                 GROUP BY ns.type
                 ORDER BY ns.type"
            )->fetchAll(PDO::FETCH_ASSOC);

            // Si el ambiente activo aun no tiene secuencias NCF (p.ej. testecf sin
            // migrar), devolvemos todos los tipos e-CF en 0 en vez de una lista
            // vacia, para que el front muestre "0" y no interprete "sin datos".
            // total_emitidos se toma de $porTipo (ya consultado para este ambiente).
            if (empty($secuencias)) {
                $emitidosPorTipo = [];
                foreach ($porTipo as $t) {
                    $emitidosPorTipo['E' . $t['tipo_ecf']] = (int) $t['total'];
                }
                $secuencias = array_map(
                    fn($tipo) => [
                        'type' => 'E' . $tipo,
                        'secuencia_actual' => 0,
                        'total_emitidos' => $emitidosPorTipo['E' . $tipo] ?? 0,
                        'restantes' => null,
                        'vencimiento' => null,
                    ],
                    ['31', '32', '33', '34', '41', '43', '44', '45', '46', '47']
                );
            }

            return [
                'resumen'   => $resumen,
                'por_tipo'  => $porTipo,
                'por_estado' => $porEstado,
                'por_mes'   => $porMes,
                'ventas_por_mes' => $ventasPorMes,
                'ventas_por_dia' => $ventasPorDia,
                'secuencias' => $secuencias,
            ];
        } catch (PDOException $e) {
            return [
                'resumen'   => null,
                'por_tipo'  => [],
                'por_estado' => [],
                'por_mes'   => [],
                'ventas_por_mes' => [],
                'ventas_por_dia' => [],
                'secuencias' => [],
            ];
        }
    }

    /**
     * Meta del envio que respuesta_dgii guarda mientras la fila esta en vuelo
     * (spec 6.3): fase, desde, flujo, ambiente_secuencia, dispensado, rango_id,
     * secuencia_valor, sin_rango (solo cuando es true: venta del POS numerada
     * fuera de rango, sin enviar) y, en ENVIO_INCIERTO, el fallo. [] si no hay
     * meta: NULL,
     * JSON roto o el JSON de un texto (filas ENVIADO viejas, de una DGII que
     * respondio 2xx sin JSON). Quien lea rango_id, secuencia_valor o
     * ambiente_secuencia pasa por aqui, y antes de que la confirmacion pise la
     * columna con la respuesta de la DGII. Sin rango_id = rollback heredado por
     * tipo + ambiente (ncfModel::rollbackECFSequence).
     */
    public static function metaEnvio(?string $respuestaDgii): array
    {
        if ($respuestaDgii === null || $respuestaDgii === '') {
            return [];
        }
        $meta = json_decode($respuestaDgii, true);
        return is_array($meta) ? $meta : [];
    }

    public function getECFData(int $facturaId): ?array
    {
        try {
            // pos_idempotency_key: las consultas de estado no devuelven al contador el
            // numero de una venta del POS (ya esta impreso en su recibo).
            $sql = 'SELECT id, no_factura, tipo_ecf, e_ncf, track_id, rfce_track_id, estado_dgii,
                           secuencia_utilizada, codigo_seguridad, fecha_emision_dgii, ambiente_dgii, respuesta_dgii,
                           pos_idempotency_key
                    FROM facturas WHERE id = :id';
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([':id' => $facturaId]);
            $row = $stmt->fetch();
            return $row ?: null;
        } catch (PDOException $e) {
            return null;
        }
    }

    /** Umbral de "quedan pocos numeros" de un tipo de e-CF (spec 4.6). */
    public const AVISO_SECUENCIA_POCOS = 50;

    /**
     * Avisos para quien administra el e-CF (spec 4.6, GET /api/facturas/avisos).
     * Solo lectura: no cambia nada ni llama a la DGII.
     *
     *  - certificado_fallo.ventas_hoy: ventas del POS de hoy que salieron como
     *    factura simple porque el e-CF no se pudo generar (tipo_ecf NULL con la
     *    clave de idempotencia del POS). "Hoy" es el dia de este servidor PHP,
     *    el mismo reloj que escribe facturas.date (date('Y-m-d H:i:s')).
     *  - secuencias: tipos del ambiente activo con pocos numeros o agotados
     *    (clasificarSecuencias). El vencimiento de un rango se compara con
     *    CURDATE() de la base, como dispenseNextECF y GET /api/facturas/stats.
     *  - sin_rango.ventas: ventas del POS que usaron el numero siguiente al
     *    ultimo de su rango y esperan un rango autorizado: PENDIENTE_ENVIO con
     *    'sin_rango' en la meta de respuesta_dgii, en el ambiente activo. La
     *    meta se decodifica en PHP (respuesta_dgii es TEXT); el LIKE solo
     *    descarta de antemano las filas que no la traen.
     *
     * @return array{certificado_fallo: array{ventas_hoy: int}, secuencias: array, sin_rango: array{ventas: int}}
     * @throws PDOException si la base no responde: el controller responde 500 y la
     *                      pantalla simplemente no muestra avisos.
     */
    public function getAvisosEcf(): array
    {
        $ambiente = $this->resolveActiveAmbiente() ?? 'certecf';

        $simples = $this->conexion->prepare(
            'SELECT COUNT(*) FROM facturas
              WHERE tipo_ecf IS NULL AND pos_idempotency_key IS NOT NULL AND date >= :desde'
        );
        $simples->execute([':desde' => date('Y-m-d') . ' 00:00:00']);
        $ventasHoy = (int) $simples->fetchColumn();

        $enEspera = $this->conexion->prepare(
            "SELECT respuesta_dgii FROM facturas
              WHERE pos_idempotency_key IS NOT NULL AND tipo_ecf IS NOT NULL
                AND estado_dgii = :estado AND ambiente_dgii = :amb
                AND respuesta_dgii LIKE '%sin_rango%'"
        );
        $enEspera->execute([':estado' => EstadosEcf::PENDIENTE_ENVIO, ':amb' => $ambiente]);
        $sinRango = 0;
        foreach ($enEspera->fetchAll(PDO::FETCH_COLUMN) as $respuesta) {
            $meta = self::metaEnvio($respuesta === null ? null : (string) $respuesta);
            if (($meta['sin_rango'] ?? null) === true) {
                $sinRango++;
            }
        }

        $rangos = $this->conexion->prepare(
            "SELECT type, numero_desde, numero_hasta, current_value, fecha_vencimiento FROM ncf_sequences
              WHERE type LIKE 'E%' AND ambiente = :amb ORDER BY type, numero_desde"
        );
        $rangos->execute([':amb' => $ambiente]);
        $hoyBase = (string) $this->conexion->query('SELECT CURDATE()')->fetchColumn();

        return [
            'certificado_fallo' => ['ventas_hoy' => $ventasHoy],
            'secuencias' => self::clasificarSecuencias($rangos->fetchAll(PDO::FETCH_ASSOC), $ambiente, $hoyBase),
            'sin_rango' => ['ventas' => $sinRango],
        ];
    }

    /**
     * Que tipos de e-CF avisan por su secuencia (spec 4.6). Pura: no toca la base.
     *
     * Por tipo se suman los numeros libres de los rangos NO vencidos que tienen
     * limite (el mismo "restantes" de GET /api/facturas/stats), asi que un rango
     * en cola cuenta. Un rango vigente sin limite (numero_hasta NULL) significa
     * que nunca se agota y el tipo no avisa. "Vencido" es fecha_vencimiento < hoy,
     * el mismo criterio de ncfModel::dispenseNextECF.
     *  - 1..$umbral libres: 'pocos'.
     *  - 0 libres: 'agotada', pero solo si el tipo ya uso algun numero. Un rango
     *    registrado y vencido sin usar no avisa: ese tipo no se usa.
     *
     * Un current_value por encima de numero_hasta (ventas del POS que tomaron el
     * numero siguiente al ultimo) no resta: los libres nunca son negativos.
     *
     * @param array  $rangos filas de ncf_sequences: type, numero_desde, numero_hasta, current_value, fecha_vencimiento
     * @param string $hoy    'Y-m-d'
     * @return array lista de ['tipo' => 'E31', 'ambiente' => ..., 'restantes' => int, 'estado' => 'pocos'|'agotada'], por tipo
     */
    public static function clasificarSecuencias(array $rangos, string $ambiente, string $hoy, int $umbral = self::AVISO_SECUENCIA_POCOS): array
    {
        $porTipo = [];
        foreach ($rangos as $r) {
            $porTipo[(string) $r['type']][] = $r;
        }
        ksort($porTipo);

        $avisos = [];
        foreach ($porTipo as $tipo => $filas) {
            $restantes = 0;
            $usados = 0;
            $sinLimite = false;
            foreach ($filas as $r) {
                $actual = (int) $r['current_value'];
                $usados += max(0, $actual - ((int) $r['numero_desde'] - 1));
                $vence = $r['fecha_vencimiento'] ?? null;
                if ($vence !== null && (string) $vence < $hoy) {
                    continue;
                }
                if ($r['numero_hasta'] === null) {
                    $sinLimite = true;
                    continue;
                }
                $restantes += max(0, (int) $r['numero_hasta'] - $actual);
            }
            if ($sinLimite) {
                continue;
            }
            if ($restantes === 0 && $usados > 0) {
                $avisos[] = ['tipo' => (string) $tipo, 'ambiente' => $ambiente, 'restantes' => 0, 'estado' => 'agotada'];
            } elseif ($restantes > 0 && $restantes <= $umbral) {
                $avisos[] = ['tipo' => (string) $tipo, 'ambiente' => $ambiente, 'restantes' => $restantes, 'estado' => 'pocos'];
            }
        }
        return $avisos;
    }

    /** Estados en que la DGII acepto el e-CF: los unicos que una nota puede modificar. */
    public const ESTADOS_MODIFICABLES = ['ACEPTADO', 'ACEPTADO_CONDICIONAL', 'RFCE_ACEPTADO'];

    /**
     * Facturas de un cliente que una nota (E33/E34) puede modificar: de venta
     * (ReporteVentasModel::TIPOS_VENTA), aceptadas por la DGII y del ambiente
     * activo, de la mas reciente a la mas vieja. Ver mapReferencia().
     *
     * @param string|null $query parte del e-NCF
     * @return array|null null si fallo la consulta (no es lo mismo que "no hay")
     */
    public function getFacturasModificables(int $clientId, ?string $query = null, int $limit = 20): ?array
    {
        try {
            $where = ['f.client_id = :client_id', 'f.e_ncf IS NOT NULL'];
            $params = [];
            foreach (ReporteVentasModel::TIPOS_VENTA as $i => $t) {
                $params[":t{$i}"] = $t;
            }
            $where[] = 'f.tipo_ecf IN (' . implode(',', array_keys($params)) . ')';
            $marcasEstado = [];
            foreach (self::ESTADOS_MODIFICABLES as $i => $e) {
                $marcasEstado[] = ":e{$i}";
                $params[":e{$i}"] = $e;
            }
            $where[] = 'f.estado_dgii IN (' . implode(',', $marcasEstado) . ')';

            $ambiente = $this->resolveActiveAmbiente();
            if ($ambiente !== null) {
                $where[] = 'f.ambiente_dgii = :ambiente';
                $params[':ambiente'] = $ambiente;
            }
            // Un e-NCF es alfanumerico: se descarta lo demas (tambien % y _).
            $query = preg_replace('/[^A-Za-z0-9]/', '', (string) $query);
            if ($query !== '') {
                $where[] = 'f.e_ncf LIKE :query';
                $params[':query'] = '%' . $query . '%';
            }

            $sql = $this->sqlReferencia() . ' WHERE ' . implode(' AND ', $where)
                . ' ORDER BY f.id DESC LIMIT :limit';
            $stmt = $this->conexion->prepare($sql);
            $stmt->bindValue(':client_id', $clientId, PDO::PARAM_INT);
            foreach ($params as $key => $val) {
                $stmt->bindValue($key, $val, PDO::PARAM_STR);
            }
            $stmt->bindValue(':limit', max(1, min($limit, 50)), PDO::PARAM_INT);
            $stmt->execute();
            return array_map([$this, 'mapReferencia'], $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            error_log('[facturas] getFacturasModificables client_id=' . $clientId . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * La factura que modifica una nota, buscada por su e-NCF en el ambiente
     * activo (ver mapReferencia()). null si no esta en la base, p.ej. porque se
     * emitio en otro sistema: esa la valida la DGII.
     */
    public function getReferenciaOriginal(string $eNcf): ?array
    {
        try {
            $sql = $this->sqlReferencia() . ' WHERE f.e_ncf = :e_ncf';
            $params = [':e_ncf' => $eNcf];
            $ambiente = $this->resolveActiveAmbiente();
            if ($ambiente !== null) {
                $sql .= ' AND f.ambiente_dgii = :ambiente';
                $params[':ambiente'] = $ambiente;
            }
            $stmt = $this->conexion->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? $this->mapReferencia($row) : null;
        } catch (PDOException $e) {
            error_log('[facturas] getReferenciaOriginal ' . $eNcf . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Factura + lo que ya le ajustaron las notas que la referencian. Cuentan
     * las notas de ESTADOS_NOTA_VIGENTE: aceptadas, en proceso o en vuelo (una
     * en vuelo reserva saldo hasta que se resuelva). Una rechazada, en ERROR o
     * NO_ENCONTRADO no ajusto nada y el usuario debe poder reintentarla.
     */
    private function sqlReferencia(): string
    {
        // FechaEmision se lee del XML firmado: es la que tiene la DGII y la que
        // pide FechaNCFModificado. SUBSTRING/LOCATE evita traer el XML entero.
        $estados = self::sqlEstadosNotaVigente();
        return "SELECT f.id, f.client_id, f.tipo_ecf, f.e_ncf, f.date, f.fecha_emision_dgii,
                       f.total, f.estado_dgii,
                       SUBSTRING(f.xml_firmado, LOCATE('<FechaEmision>', f.xml_firmado) + 14, 10) AS fecha_xml,
                       COALESCE(n.notas_credito, 0) AS notas_credito,
                       COALESCE(n.notas_debito, 0) AS notas_debito
                FROM facturas f
                LEFT JOIN (
                    SELECT ncf_modificado, ambiente_dgii,
                           SUM(CASE WHEN tipo_ecf = '34' THEN total ELSE 0 END) AS notas_credito,
                           SUM(CASE WHEN tipo_ecf = '33' THEN total ELSE 0 END) AS notas_debito
                    FROM facturas
                    WHERE tipo_ecf IN ('33', '34') AND ncf_modificado IS NOT NULL
                      -- Solo notas vigentes: aceptadas, en proceso o en vuelo (en vuelo
                      -- reserva saldo). Una en ERROR o NO_ENCONTRADO (o su intento archivado)
                      -- no llego a valer, y contarla bloquearia el reintento que el propio
                      -- mensaje le pide al usuario.
                      AND estado_dgii IN ({$estados})
                    GROUP BY ncf_modificado, ambiente_dgii
                ) n ON n.ncf_modificado = f.e_ncf AND n.ambiente_dgii <=> f.ambiente_dgii";
    }

    /**
     * Fila de sqlReferencia() para la API: fecha_emision en dd-mm-aaaa (la de
     * FechaNCFModificado) y saldo = total + notas de debito - notas de credito.
     */
    private function mapReferencia(array $r): array
    {
        $fecha = (string) ($r['fecha_xml'] ?? '');
        if (!preg_match('/^\d{2}-\d{2}-\d{4}$/', $fecha)) {
            // Sin XML legible: la fecha de firma es del mismo dia que FechaEmision.
            $ts = strtotime((string) ($r['fecha_emision_dgii'] ?: $r['date']));
            $fecha = $ts ? date('d-m-Y', $ts) : '';
        }
        $total = round((float) $r['total'], 2);
        $credito = round((float) $r['notas_credito'], 2);
        $debito = round((float) $r['notas_debito'], 2);
        return [
            'id' => (int) $r['id'],
            'client_id' => $r['client_id'] !== null ? (int) $r['client_id'] : null,
            'tipo_ecf' => (string) $r['tipo_ecf'],
            'e_ncf' => (string) $r['e_ncf'],
            'fecha_emision' => $fecha,
            'estado_dgii' => (string) $r['estado_dgii'],
            'total' => $total,
            'notas_credito' => $credito,
            'notas_debito' => $debito,
            'saldo' => round($total + $debito - $credito, 2),
        ];
    }

    /**
     * Update only the NCF field for a factura
     * @param int $factura_id The factura ID
     * @param string $ncf The new NCF value
     * @return array Status array [status, message/data]
     */
    public function updateNCF($factura_id, $ncf)
    {
        try {
            // First check if factura exists
            $check_sql = "SELECT id FROM facturas WHERE id = :id";
            $check_stmt = $this->conexion->prepare($check_sql);
            $check_stmt->execute([':id' => $factura_id]);
            
            if (!$check_stmt->fetch()) {
                return ['error', 'Factura not found'];
            }

            // Update NCF
            $sql = "UPDATE facturas SET NCF = :ncf WHERE id = :id";
            $stmt = $this->conexion->prepare($sql);
            $stmt->execute([
                ':id' => $factura_id,
                ':ncf' => $ncf
            ]);
            
            return ['success', [
                'id' => $factura_id,
                'NCF' => $ncf
            ]];
        } catch (PDOException $e) {
            return ['error', 'Failed to update NCF'];
        }
    }
}
