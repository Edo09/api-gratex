<?php
require_once __DIR__ . '/CotizacionFormato.php';
// FerreteriaFormato.php carga el modelo de cotizaciones, unidadMedidaModel,
// EmisorConfigModel, BrandingResolver y RequestContext, y trae las reglas
// publicas que este formato toma prestadas.
require_once __DIR__ . '/FerreteriaFormato.php';

/**
 * Formato de cotizacion `estandar`: el de todo tenant que no es Gratex ni
 * Ferreteria (spec docs/specs/cotizacion-formato-estandar.md).
 *
 * Precios SIN ITBIS con el ITBIS encima por linea (18% / 16% / 0% / exento), un
 * descuento opcional, notas y condiciones por cotizacion (texto libre), numero
 * consecutivo COT-000001 y un papel (EstandarCotizacionPdf) sin ningun dato de
 * Gratex.
 *
 * No tiene aritmetica propia: toma prestadas las reglas publicas de
 * FerreteriaFormato (lineas, totales, reparto del descuento, numero, RNC), como
 * ya hacen los conduces, de modo que los centavos salgan de la misma cuenta que
 * alimenta la conversion a e-CF. Las funciones estaticas son las reglas puras (no
 * tocan la DB: tools/test_cotizacion_estandar.php las prueba por CLI); lo que
 * necesita la DB va en los metodos de instancia.
 *
 * Gratex y Ferreteria no nombran la columna cotizaciones.notas: solo este
 * formato pasa la clave `notas` al modelo, y solo entonces el modelo la escribe.
 */
final class EstandarFormato extends CotizacionFormato
{
    public const NOMBRE = 'estandar';
    /** Tope de las notas, en caracteres, ya normalizadas. */
    public const MAX_NOTAS = 2000;

    private cotizacionModel $modelo;

    public function __construct(cotizacionModel $modelo)
    {
        $this->modelo = $modelo;
    }

    public function nombre(): string
    {
        return self::NOMBRE;
    }

    /** Este formato conserva el "Enviar por correo" que esos tenants tenian con Gratex. */
    public function permiteCorreo(): bool
    {
        return true;
    }

    // ------------------------------------------------------------------------
    // Reglas puras
    // ------------------------------------------------------------------------

    /**
     * Las notas listas para guardar e imprimir: CRLF y CR pasan a LF, cada otro
     * caracter de control (el tabulador incluido) a un espacio, se recortan los
     * extremos y vacio es NULL. Tope: MAX_NOTAS caracteres ya normalizadas.
     *
     * @return array{ok:true, notas:?string}|array{ok:false, error:string}
     */
    public static function normalizarNotas(mixed $crudo): array
    {
        if ($crudo === null) {
            return ['ok' => true, 'notas' => null];
        }
        if (!is_string($crudo)) {
            return ['ok' => false, 'error' => 'Las notas tienen que ser texto.'];
        }
        $s = str_replace(["\r\n", "\r"], "\n", $crudo);
        $limpia = preg_replace('/(?!\n)[\p{Cc}\x{2028}\x{2029}]/u', ' ', $s);
        if ($limpia === null) {
            // UTF-8 invalido: preg_replace /u devuelve null. Se quitan los
            // controles ASCII byte a byte (la conversion a ISO-8859-1 del PDF
            // cambia el resto por '?'), como limpiarDescripcion.
            $limpia = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $s) ?? $s;
        }
        $limpia = trim($limpia);
        if (mb_strlen($limpia) > self::MAX_NOTAS) {
            return ['ok' => false, 'error' => 'Las notas admiten hasta ' . self::MAX_NOTAS . ' caracteres.'];
        }
        return ['ok' => true, 'notas' => $limpia === '' ? null : $limpia];
    }

    /**
     * Forma y rangos del cuerpo de crear, actualizar y vista previa, sin DB,
     * con sus defaults ya puestos. Que el cliente y los productos existan se
     * revisa aparte, contra la DB (aplicarCatalogo). Las reglas de unidades
     * llegan inyectadas, como en FerreteriaFormato::validarForma.
     *
     * `cot` siempre trae la clave `notas` (texto o null): el modelo la escribe
     * solo cuando esta, y un PUT sin notas tiene que poder borrarlas.
     *
     * @param callable(float $cantidad, string $unidad, int $maxDec): ?string $problemaCantidad
     * @param callable(string $unidad): bool $unidadValida
     * @return array{ok:true, cot:array}|array{ok:false, error:string}
     */
    public static function validarForma(object $body, callable $problemaCantidad, callable $unidadValida): array
    {
        $clientId = FerreteriaFormato::leerEntero($body->client_id ?? null);
        if ($clientId === null || $clientId <= 0) {
            return ['ok' => false, 'error' => 'Elige un cliente para la cotización.'];
        }
        $fecha = FerreteriaFormato::normalizarFecha($body->date ?? null);
        if ($fecha === false) {
            return ['ok' => false, 'error' => 'La fecha no es válida.'];
        }
        $items = $body->items ?? null;
        if (!is_array($items) || $items === []) {
            return ['ok' => false, 'error' => 'Agrega al menos una línea a la cotización.'];
        }
        $lineas = [];
        foreach (array_values($items) as $i => $item) {
            // Las lineas se numeran desde 1, como las ve el usuario en el formulario.
            $linea = FerreteriaFormato::normalizarLinea($item, $i + 1, $problemaCantidad, $unidadValida);
            if (is_string($linea)) {
                return ['ok' => false, 'error' => $linea];
            }
            $lineas[] = $linea;
        }
        $ajustes = self::normalizarAjustes($body->ajustes ?? null);
        if (is_string($ajustes)) {
            return ['ok' => false, 'error' => $ajustes];
        }
        $notas = self::normalizarNotas($body->notas ?? null);
        if (!$notas['ok']) {
            return ['ok' => false, 'error' => $notas['error']];
        }
        return ['ok' => true, 'cot' => [
            'date' => $fecha,
            'client_id' => $clientId,
            'items' => $lineas,
            'ajustes' => $ajustes,
            'notas' => $notas['notas'],
        ]];
    }

    /** El unico ajuste de este formato: `descuento` (RD$, >= 0, 2 decimales), o el mensaje para el usuario. */
    private static function normalizarAjustes(mixed $ajustes): array|string
    {
        $out = ['descuento' => 0.0];
        if ($ajustes === null) {
            return $out;
        }
        if (is_object($ajustes)) {
            $ajustes = get_object_vars($ajustes);
        }
        if (!is_array($ajustes)) {
            return 'Los ajustes de la cotización no son válidos. Revísalos.';
        }
        foreach ($ajustes as $clave => $valor) {
            $clave = (string) $clave;
            if ($clave !== 'descuento') {
                return 'Los ajustes de la cotización traen un concepto que este formato no conoce («' . mb_substr($clave, 0, 40) . '»).';
            }
            if ($valor === null) {
                continue;   // campo vacio = 0
            }
            $monto = FerreteriaFormato::leerNumero($valor);
            if ($monto === null) {
                return '«Descuento» no es un monto válido. Revísalo.';
            }
            if ($monto < 0) {
                return '«Descuento» no puede ser negativo.';
            }
            if (unidadMedidaModel::decimalesDe($monto) > 2) {
                return '«Descuento» admite hasta 2 decimales.';
            }
            $out['descuento'] = $monto;
        }
        return $out;
    }

    /**
     * Reglas que dependen de lo que contesto la DB, ya con ello: el cliente
     * existe, cada producto existe (y de el sale bien/servicio), los totales y el
     * tope del descuento. Pura: el CLI la prueba sin base de datos.
     *
     * @param array      $cot       'cot' de validarForma
     * @param array|null $cliente   getClienteParaPapel() (null = no existe)
     * @param array      $productos getProductosInfo()
     * @return array ['ok', array $cot, array $tot] | ['error', string, int]
     */
    public static function aplicarCatalogo(array $cot, ?array $cliente, array $productos): array
    {
        if ($cliente === null) {
            return ['error', 'Elige un cliente para la cotización.', 422];
        }
        $items = FerreteriaFormato::aplicarCatalogoLineas($cot['items'], $productos);
        if (is_string($items)) {
            return ['error', $items, 422];
        }
        $cot['items'] = $items;
        $descuento = (float) ($cot['ajustes']['descuento'] ?? 0);
        $tot = FerreteriaFormato::totales(FerreteriaFormato::lineasDesdeFilas($items), ['descuento' => $descuento]);
        $error = FerreteriaFormato::errorDescuento($tot, $descuento);
        if ($error !== null) {
            return ['error', $error, 422];
        }
        return ['ok', $cot, $tot];
    }

    /**
     * Lineas en la forma de EstandarCotizacionPdf, desde las del cuerpo ya
     * validado o desde filas guardadas (DECIMAL como texto). Sin indicador (fila
     * vieja o NULL) cuenta como 18%, el mismo default que al guardar.
     *
     * @return array<int,array{description:string,quantity:float,amount:float,indicador_facturacion:int}>
     */
    public static function itemsPdf(array $items): array
    {
        $out = [];
        foreach (array_values($items) as $item) {
            $item = (array) $item;
            $ind = $item['indicador_facturacion'] ?? null;
            $out[] = [
                'description' => (string) ($item['description'] ?? ''),
                'quantity' => (float) ($item['quantity'] ?? 0),
                'amount' => (float) ($item['amount'] ?? 0),
                'indicador_facturacion' => ($ind === null || $ind === '') ? 1 : (int) $ind,
            ];
        }
        return $out;
    }

    /**
     * Lo que recibe EstandarCotizacionPdf, desde una fila de getCotizaciones()
     * (con `items`, `ajustes` y `notas`). Los totales se recalculan desde lo
     * guardado con las reglas del guardado: lo impreso y lo guardado salen de la
     * misma cuenta.
     *
     * @return array{code:string,date:string,items:array,totales:array,notas:?string}
     */
    public static function cotizacionParaPapel(array $fila): array
    {
        $items = $fila['items'] ?? [];
        $ajustes = (array) ($fila['ajustes'] ?? []);
        $notas = $fila['notas'] ?? null;
        return [
            'code' => (string) ($fila['code'] ?? ''),
            'date' => (string) ($fila['date'] ?? FerreteriaFormato::ahoraRd()),
            'items' => self::itemsPdf($items),
            'totales' => FerreteriaFormato::totales(
                FerreteriaFormato::lineasDesdeFilas($items),
                ['descuento' => (float) ($ajustes['descuento'] ?? 0)]
            ),
            'notas' => is_string($notas) && trim($notas) !== '' ? trim($notas) : null,
        ];
    }

    /** Solo el booleano `true` pide el correo: "true", 1, "1" o la ausencia no envian nada. */
    public static function pideCorreo(object $body): bool
    {
        return ($body->sent_email ?? null) === true;
    }

    /** El resultado del correo para la respuesta: null = salio; si no, el aviso para el usuario. */
    public static function resultadoCorreo(?string $aviso): array
    {
        return $aviso === null
            ? ['enviado' => true, 'aviso' => null]
            : ['enviado' => false, 'aviso' => $aviso];
    }

    // ------------------------------------------------------------------------
    // Contrato de CotizacionFormato: crear, actualizar, vista previa y PDF.
    // Tocan la DB (cliente, productos, guardar, emisor); las reglas que
    // dependen de lo que la DB contesta van en las funciones puras de arriba.
    // ------------------------------------------------------------------------

    public function crear(object $body): array
    {
        $datos = $this->prepararDatos($body);
        if ($datos[0] !== 'ok') {
            return $datos;
        }
        [, $cot, $tot, $cliente] = $datos;
        // user_id sale del token, nunca del cuerpo. total, subtotal e itbis del
        // cuerpo se ignoran: el servidor calcula.
        $r = $this->modelo->crearConFormato($cot, $tot, self::NOMBRE, RequestContext::userId(), FerreteriaFormato::nombreCliente($cliente));
        return $this->conCorreo($r, $body, (int) $cot['client_id']);
    }

    public function actualizar(array $row, object $body): array
    {
        // Sin fila: la borraron antes del PUT (el controller resuelve entonces el
        // formato del cuerpo). Antes de validar ni leer la DB: no hay nada que guardar.
        if (empty($row['id'])) {
            return ['error', 'Esta cotización ya no existe. Puede que la hayan eliminado; vuelve al listado.', 404];
        }
        $datos = $this->prepararDatos($body);
        if ($datos[0] !== 'ok') {
            return $datos;
        }
        [, $cot, $tot, $cliente] = $datos;
        // numero y code no cambian nunca; date null conserva la guardada.
        $r = $this->modelo->actualizarConFormato((int) $row['id'], $cot, $tot, RequestContext::userId(), FerreteriaFormato::nombreCliente($cliente));
        return $this->conCorreo($r, $body, (int) $cot['client_id']);
    }

    public function preview(object $body, ?array $row): array
    {
        $datos = $this->prepararDatos($body);
        if ($datos[0] !== 'ok') {
            return $datos;
        }
        [, $cot, $tot, $cliente] = $datos;
        return $this->renderizar([
            // Sin id todavia no hay numero: el papel imprime VISTA PREVIA.
            'code' => $row !== null ? (string) $row['code'] : null,
            // La fecha que se guardaria: la del cuerpo; si no, la guardada; si no, hoy.
            'date' => $cot['date'] ?? (string) ($row['date'] ?? FerreteriaFormato::ahoraRd()),
            'items' => self::itemsPdf($cot['items']),
            'totales' => $tot,
            'notas' => $cot['notas'],
        ], $cliente);
    }

    public function pdf(array $cotizacion): array
    {
        $cliente = null;
        if (!empty($cotizacion['client_id'])) {
            try {
                $cliente = $this->modelo->getClienteParaPapel((int) $cotizacion['client_id']);
            } catch (Throwable $e) {
                error_log('[cotizaciones] cliente del PDF de la cotizacion ' . ($cotizacion['id'] ?? '?') . ': ' . $e->getMessage());
            }
        }
        // Cliente borrado (cotizaciones.client_id no tiene FK) o lectura fallida:
        // lo que trajo el JOIN de getCotizaciones, y el papel sale igual.
        $cliente ??= [
            'client_name' => $cotizacion['client_name'] ?? null,
            'company_name' => $cotizacion['company_name'] ?? null,
            'razon_social' => null,
            'rnc' => $cotizacion['rnc'] ?? null,
            'email' => null,
            'telefono' => null,
            'direccion' => null,
        ];
        return $this->renderizar(self::cotizacionParaPapel($cotizacion), $cliente);
    }

    /**
     * Lo comun de crear, actualizar y vista previa: la forma del cuerpo
     * (validarForma, sin DB), lo que solo sabe la DB (el cliente y los
     * productos) y las reglas que dependen de eso (aplicarCatalogo).
     *
     * @return array ['ok', array $cot, array $tot, ?array $cliente] | ['error', string, int]
     */
    private function prepararDatos(object $body): array
    {
        try {
            $unidades = new unidadMedidaModel();
            $forma = self::validarForma($body, [$unidades, 'problemaCantidad'], [$unidades, 'isValid']);
            if (!$forma['ok']) {
                return ['error', $forma['error'], 422];
            }
            $cot = $forma['cot'];
            $cliente = $this->modelo->getClienteParaPapel($cot['client_id']);
            $productos = $this->modelo->getProductosInfo(array_column($cot['items'], 'product_id'));
        } catch (Throwable $e) {
            // getClienteParaPapel y getProductosInfo no atrapan a proposito: una DB
            // caida no puede contestarse "el cliente no existe".
            error_log('[cotizaciones] estandar: no se pudo revisar la cotizacion contra la DB: ' . $e->getMessage());
            return ['error', 'No se pudo revisar la cotización. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.', 500];
        }
        $r = self::aplicarCatalogo($cot, $cliente, $productos);
        if ($r[0] !== 'ok') {
            return $r;
        }
        return ['ok', $r[1], $r[2], $cliente];
    }

    /**
     * El papel con los datos del tenant. El renderizador es puro; aqui se junta lo
     * que vive en la DB del tenant (emisor_config) y en master (logo y acento).
     *
     * @return array ['success', string $pdf] | ['error', string, int]
     */
    private function renderizar(array $cotizacion, array $cliente): array
    {
        try {
            require_once __DIR__ . '/EstandarCotizacionPdf.php';
            $emisor = (new EmisorConfigModel())->get() ?? [];
            $acento = BrandingResolver::resolve()['accent'];
            $banda = $acento !== null ? ['fondo' => $acento, 'texto' => BrandingResolver::contrastText($acento)] : null;
            $pdf = new EstandarCotizacionPdf($cotizacion, $emisor, $cliente, BrandingResolver::logoPath(), $banda);
            return ['success', $pdf->render()];
        } catch (Throwable $e) {
            error_log('[cotizaciones] no se pudo generar el PDF estandar (' . ($cotizacion['code'] ?? 'vista previa') . '): ' . $e->getMessage());
            return ['error', 'No se pudo generar el PDF de la cotización. Inténtalo de nuevo y, si sigue pasando, avisa a soporte.', 500];
        }
    }

    /**
     * Respuesta de crear/actualizar: lo que devolvio el modelo, y con
     * sent_email === true el resultado del correo. El guardado ya esta hecho: un
     * fallo del PDF o del correo nunca lo convierte en error.
     *
     * @param array $r resultado de crearConFormato / actualizarConFormato
     */
    private function conCorreo(array $r, object $body, int $clientId): array
    {
        if ($r[0] !== 'success') {
            return ['error', $r[1], $r[2] ?? 500];
        }
        $data = $r[1];
        if (self::pideCorreo($body)) {
            $data['correo'] = self::resultadoCorreo($this->enviarPorCorreo((int) $data['id'], $clientId));
        }
        return ['success', $data];
    }

    /** null si el correo salio; si no, el aviso para el usuario (la cotizacion ya quedo guardada). */
    private function enviarPorCorreo(int $id, int $clientId): ?string
    {
        $generico = 'La cotización se guardó, pero no se pudo enviar por correo. Inténtalo de nuevo más tarde y, si sigue pasando, avisa a soporte.';
        try {
            $fila = $this->modelo->getCotizaciones($id)[0] ?? null;
            if ($fila === null) {
                return $generico;
            }
            $pdf = $this->pdf($fila);
            if ($pdf[0] !== 'success') {
                return 'La cotización se guardó, pero no se pudo generar el PDF para enviarla por correo.';
            }
            return $this->modelo->enviarCotizacionPorCorreo($clientId, (string) $fila['code'], $pdf[1]);
        } catch (Throwable $e) {
            error_log('[cotizaciones] estandar: no se pudo enviar por correo la cotizacion ' . $id . ': ' . $e->getMessage());
            return $generico;
        }
    }
}
