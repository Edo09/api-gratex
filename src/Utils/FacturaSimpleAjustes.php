<?php
require_once __DIR__ . '/Cotizacion/Redondeo.php';
require_once __DIR__ . '/../Models/unidadMedidaModel.php';
require_once __DIR__ . '/../TenantResolver.php';

/**
 * Cargos y abonos de la factura simple (facturas.tipo_ecf IS NULL): las reglas
 * puras. Solo las usan las empresas con la hoja de cotizacion "ferreteria" (hoy
 * Ventura), que en su cotizacion capturan el grupo "Cargos y abonos".
 *
 * Los montos viven en factura_ajustes (migracion 045), una fila por concepto
 * distinto de cero, y facturas.total guarda el Total:
 *
 *   Subtotal   = suma de las lineas, con el ITBIS que ya llevan los precios
 *   Total      = Subtotal + cargos bancarios + manejo bancario + mano de obra
 *   Retencion  = casilla marcada ? 5% del Subtotal : 0
 *   Adeudado   = Total - Retencion
 *   Restante   = Adeudado - Abono       (el abono no puede pasar de lo adeudado)
 *
 * La retencion y el abono no cambian el Total: solo lo que queda por pagar. A
 * diferencia de la cotizacion no hay "Descuento" (la linea ya lleva el suyo) ni
 * ITBIS aparte (va dentro del precio de cada linea).
 *
 * Las funciones no tocan la base de datos, para que
 * tools/test_factura_simple_ajustes.php las pruebe por CLI. Todo monto se
 * redondea con Redondeo (la copia de montosLinea.redondear), no con round(): la
 * pantalla calcula lo mismo con totalesFacturaSimple() (fiscalo
 * src/features/invoices/ajustesFactura.ts) y tiene que dar igual al centavo; las
 * dos lados leen tools/fixtures/factura_simple_ajustes.json. Un cambio de regla
 * va en los dos lados en el mismo cambio.
 */
final class FacturaSimpleAjustes
{
    /** La hoja de cotizacion (tenants.cotizacion_formato) cuyas empresas tienen este grupo en la factura. */
    public const FORMATO = 'ferreteria';
    /** Conceptos con monto (factura_ajustes.concepto), en el orden en que se guardan. */
    public const MONTOS = ['cargos_bancarios', 'manejo_bancario', 'mano_obra', 'abono'];
    /** La retencion llega como casilla (bool) y se guarda como monto. */
    public const RETENCION = 'retencion_isr';
    /** Retencion Renta por Tercero: 5% del Subtotal impreso. Es la de FerreteriaFormato::TASA_RETENCION. */
    public const TASA_RETENCION = 0.05;
    /** 422 cuando una empresa sin la hoja de Ferreteria manda cargos o abonos. */
    public const MSG_SIN_AJUSTES = 'Tu empresa no usa cargos ni abonos en las facturas simples.';

    /** Nombre de cada concepto en la pantalla (los mismos de la cotizacion), para los mensajes. */
    private const ETIQUETAS = [
        'cargos_bancarios' => 'Cargos bancarios',
        'manejo_bancario' => 'Manejos de operaciones bancarias',
        'mano_obra' => 'Costo mano de obra',
        'abono' => 'Abono realizado',
    ];

    /**
     * Etiqueta de cada fila en el papel y la tirilla. Cortas a proposito: la celda
     * de etiqueta de los totales mide 28 a 38 mm segun la plantilla (la prueba de
     * tools/test_factura_simple_ajustes.php las mide contra cada una).
     */
    private const ETIQUETAS_PAPEL = [
        'subtotal' => 'Subtotal',
        'cargos_bancarios' => 'Cargos bancarios',
        'manejo_bancario' => 'Manejo bancario',
        'mano_obra' => 'Mano de obra',
        'total' => 'Total',
        'retencion_isr' => 'Retención 5%',
        'abono' => 'Abono',
        'restante' => 'Restante',
    ];

    /** ¿Esta hoja de cotizacion tiene el grupo "Cargos y abonos" en la factura simple? */
    public static function habilitadoParaFormato(?string $formato): bool
    {
        return $formato === self::FORMATO;
    }

    /**
     * ¿La empresa de la peticion lo tiene? Solo las de tipo 'app' (una de
     * integracion no tiene facturas simples) y con la hoja de Ferreteria. Sin
     * empresa resuelta, o con la columna ausente (master sin la 011), es false:
     * el codigo nuevo puede subir sin cambiar nada a nadie mas.
     */
    public static function habilitado(): bool
    {
        $tenant = TenantResolver::current();
        if ($tenant === null || ($tenant['tipo'] ?? 'app') !== 'app') {
            return false;
        }
        $formato = $tenant['cotizacion_formato'] ?? null;
        return self::habilitadoParaFormato(is_string($formato) ? $formato : null);
    }

    /**
     * Los cuatro montos y la casilla de retencion del cuerpo, o el mensaje para el
     * usuario. Sin ajustes (null o vacio) = todo en cero: un PUT reemplaza el
     * conjunto completo. Que el abono no pase de lo adeudado no se juzga aqui
     * (hace falta el Subtotal): ver errorAbono().
     *
     * @return array{cargos_bancarios:float,manejo_bancario:float,mano_obra:float,abono:float,retencion_isr:bool}|string
     */
    public static function normalizar(mixed $ajustes): array|string
    {
        $out = [
            'cargos_bancarios' => 0.0,
            'manejo_bancario' => 0.0,
            'mano_obra' => 0.0,
            'abono' => 0.0,
            self::RETENCION => false,
        ];
        if ($ajustes === null) {
            return $out;
        }
        if (is_object($ajustes)) {
            $ajustes = get_object_vars($ajustes);
        }
        if (!is_array($ajustes)) {
            return 'Los cargos y abonos de la factura no son válidos. Revísalos.';
        }
        foreach ($ajustes as $clave => $valor) {
            $clave = (string) $clave;
            if ($clave === self::RETENCION) {
                // Una casilla: "0", 1 o null no se adivinan, se rechazan.
                if (!is_bool($valor)) {
                    return 'La casilla «Retención Renta 5%» no es válida: tiene que ser sí o no.';
                }
                $out[self::RETENCION] = $valor;
                continue;
            }
            if (!in_array($clave, self::MONTOS, true)) {
                return 'Los cargos y abonos traen un concepto que las facturas no conocen («' . mb_substr($clave, 0, 40) . '»).';
            }
            if ($valor === null) {
                continue;   // campo vacio = 0
            }
            $etiqueta = self::ETIQUETAS[$clave];
            $monto = self::leerNumero($valor);
            if ($monto === null) {
                return '«' . $etiqueta . '» no es un monto válido. Revísalo.';
            }
            if ($monto < 0) {
                return '«' . $etiqueta . '» no puede ser negativo.';
            }
            if (unidadMedidaModel::decimalesDe($monto) > 2) {
                return '«' . $etiqueta . '» admite hasta 2 decimales.';
            }
            $out[$clave] = $monto;
        }
        return $out;
    }

    /** Un numero finito del JSON (int, float o texto numerico); null si no lo es. Copia de FerreteriaFormato::leerNumero. */
    public static function leerNumero(mixed $v): ?float
    {
        if (is_string($v)) {
            $v = trim($v);
            if (!is_numeric($v)) {
                return null;
            }
        } elseif (!is_int($v) && !is_float($v)) {
            return null;
        }
        $n = (float) $v;
        return is_finite($n) ? $n : null;
    }

    /** ¿Algun concepto trae valor? Todo en cero y sin la casilla es "sin cargos ni abonos". */
    public static function hayAjustes(array $ajustes): bool
    {
        foreach (self::MONTOS as $concepto) {
            if ((float) ($ajustes[$concepto] ?? 0) > 0) {
                return true;
            }
        }
        return !empty($ajustes[self::RETENCION]);
    }

    /**
     * Ajustes para totales() desde lo guardado ([concepto => monto] con el monto
     * como texto, como lo devuelve getAjustesSimple, o el objeto `ajustes` de la
     * fila del GET) o desde el cuerpo ya normalizado. La retencion se guarda como
     * monto; aqui vuelve a ser la casilla (marcada si el monto es > 0) y totales()
     * la recalcula desde el Subtotal.
     *
     * @return array{cargos_bancarios:float,manejo_bancario:float,mano_obra:float,abono:float,retencion_isr:bool}
     */
    public static function desdeFilas(array|object|null $filas): array
    {
        $guardados = $filas === null ? [] : (array) $filas;
        $out = [];
        foreach (self::MONTOS as $concepto) {
            $v = $guardados[$concepto] ?? 0;
            $out[$concepto] = is_numeric($v) ? (float) $v : 0.0;
        }
        $ret = $guardados[self::RETENCION] ?? false;
        $out[self::RETENCION] = is_bool($ret) ? $ret : (is_numeric($ret) && (float) $ret > 0);
        return $out;
    }

    /**
     * Las cuentas, sobre el Subtotal impreso. La retencion y el abono no cambian
     * el Total: solo lo que queda por pagar. Los montos van redondeados a centavos
     * ANTES de restarlos, como la pantalla.
     *
     * @param array $ajustes salida de normalizar() o de desdeFilas()
     * @return array{subtotal:float,cargos_bancarios:float,manejo_bancario:float,mano_obra:float,total:float,retencion_isr:float,adeudado:float,abono:float,restante:float,mostrar_restante:bool}
     */
    public static function totales(float $subtotal, array $ajustes): array
    {
        $subtotal = Redondeo::r2($subtotal);
        $cargos = Redondeo::r2((float) ($ajustes['cargos_bancarios'] ?? 0));
        $manejo = Redondeo::r2((float) ($ajustes['manejo_bancario'] ?? 0));
        $manoObra = Redondeo::r2((float) ($ajustes['mano_obra'] ?? 0));
        $total = Redondeo::r2($subtotal + $cargos + $manejo + $manoObra);
        $retencion = !empty($ajustes[self::RETENCION]) ? Redondeo::r2($subtotal * self::TASA_RETENCION) : 0.0;
        $adeudado = Redondeo::r2($total - $retencion);
        $abono = Redondeo::r2((float) ($ajustes['abono'] ?? 0));
        return [
            'subtotal' => $subtotal,
            'cargos_bancarios' => $cargos,
            'manejo_bancario' => $manejo,
            'mano_obra' => $manoObra,
            'total' => $total,
            'retencion_isr' => $retencion,
            'adeudado' => $adeudado,
            'abono' => $abono,
            'restante' => Redondeo::r2($adeudado - $abono),
            // "Restante" solo dice algo distinto del Total si hubo retencion o abono.
            'mostrar_restante' => $retencion > 0 || $abono > 0,
        ];
    }

    /**
     * El abono no puede pasar de lo adeudado (Total - retencion). Se comparan los
     * montos ya redondeados de totales(): 15.37 contra 16.17 - 0.81 no cuadra por
     * un centavo y un resto binario no da un error de mas. Mismo texto que la
     * cotizacion.
     *
     * @return string|null el mensaje para el usuario, o null si esta bien
     */
    public static function errorAbono(array $totales): ?string
    {
        $abono = (float) ($totales['abono'] ?? 0);
        $adeudado = (float) ($totales['adeudado'] ?? 0);
        if ($abono <= $adeudado) {
            return null;
        }
        return 'El abono (RD$ ' . number_format($abono, 2) . ') no puede ser mayor que lo adeudado (RD$ '
            . number_format($adeudado, 2) . ').';
    }

    /**
     * Lo que se guarda en factura_ajustes: [concepto => monto] solo de los
     * conceptos con valor, en el orden de MONTOS y la retencion (el monto
     * calculado, no la casilla) al final. Vacio = ninguna fila.
     *
     * @param array $totales salida de totales()
     * @return array<string,float>
     */
    public static function filasAGuardar(array $totales): array
    {
        $filas = [];
        foreach (self::MONTOS as $concepto) {
            $monto = (float) ($totales[$concepto] ?? 0);
            if ($monto > 0) {
                $filas[$concepto] = $monto;
            }
        }
        $retencion = (float) ($totales[self::RETENCION] ?? 0);
        if ($retencion > 0) {
            $filas[self::RETENCION] = $retencion;
        }
        return $filas;
    }

    /**
     * Lo que el controlador pregunta antes de guardar o de calcular una vista
     * previa: ¿el cuerpo trae ajustes validos para esta empresa y para este
     * Subtotal?
     *
     *  - Con la llave `ajustes` en el cuerpo (aunque sea null o en ceros): se
     *    valida su forma. Empresa sin la hoja: ceros se ignoran (ajustes = null) y
     *    cualquier valor es MSG_SIN_AJUSTES. Con la hoja: el conjunto normalizado,
     *    aunque este en ceros (asi el modelo borra las filas guardadas); si trae
     *    valores, tambien se juzga el abono contra el Subtotal.
     *  - Sin la llave: la empresa sin la hoja no tiene nada; la que la tiene sigue
     *    con lo guardado ($guardados) y el abono se vuelve a juzgar contra el
     *    Subtotal de ahora (un PUT que cambia las lineas puede dejarlo de mas).
     *
     * $subtotal (fn(): float) se llama una sola vez y solo si hay ajustes con valor.
     *
     * @param array<string,mixed> $body
     * @param array|object|null $guardados lo guardado ([concepto => monto]) o el objeto `ajustes` del GET
     * @return array{ok:true,ajustes:?array,totales:?array}|array{ok:false,error:string}
     */
    public static function revisar(array $body, bool $habilitado, array|object|null $guardados, callable $subtotal): array
    {
        if (array_key_exists('ajustes', $body)) {
            $ajustes = self::normalizar($body['ajustes']);
            if (is_string($ajustes)) {
                return ['ok' => false, 'error' => $ajustes];
            }
            if (!$habilitado) {
                return self::hayAjustes($ajustes)
                    ? ['ok' => false, 'error' => self::MSG_SIN_AJUSTES]
                    : ['ok' => true, 'ajustes' => null, 'totales' => null];
            }
        } else {
            $ajustes = $habilitado ? self::desdeFilas($guardados) : null;
            if ($ajustes === null || !self::hayAjustes($ajustes)) {
                return ['ok' => true, 'ajustes' => null, 'totales' => null];
            }
        }
        if (!self::hayAjustes($ajustes)) {
            return ['ok' => true, 'ajustes' => $ajustes, 'totales' => null];
        }
        $totales = self::totales((float) $subtotal(), $ajustes);
        $error = self::errorAbono($totales);
        return $error === null
            ? ['ok' => true, 'ajustes' => $ajustes, 'totales' => $totales]
            : ['ok' => false, 'error' => $error];
    }

    /**
     * El cuerpo que llega al modelo: con la llave `ajustes`, el conjunto normalizado de la revision (o sin
     * la llave, si la empresa no tiene el grupo); sin la llave no se agrega nada: el modelo conserva lo guardado.
     *
     * @param array<string,mixed> $body
     * @param array{ok:true,ajustes:?array,totales:?array} $revision salida de revisar()
     * @return array<string,mixed>
     */
    public static function aplicarAlCuerpo(array $body, array $revision): array
    {
        if (array_key_exists('ajustes', $body)) {
            if ($revision['ajustes'] === null) {
                unset($body['ajustes']);
            } else {
                $body['ajustes'] = $revision['ajustes'];
            }
        }
        return $body;
    }

    /**
     * Las filas de totales del papel y de la tirilla, como las dibujan todas las
     * plantillas: [etiqueta, valor, esTotal]. Solo las filas con valor: Subtotal,
     * cargos bancarios, manejo bancario, mano de obra, Total (negrita), Retencion
     * y Abono (valores negativos) y Restante (negrita, solo con retencion o abono).
     *
     * @param array|object|null $ajustes lo guardado (texto), el objeto del GET o el cuerpo normalizado
     * @return array<int,array{0:string,1:float,2:bool}>
     */
    public static function filasPapel(float $subtotal, array|object|null $ajustes): array
    {
        $t = self::totales($subtotal, self::desdeFilas($ajustes));
        $filas = [[self::ETIQUETAS_PAPEL['subtotal'], $t['subtotal'], false]];
        foreach (['cargos_bancarios', 'manejo_bancario', 'mano_obra'] as $concepto) {
            if ($t[$concepto] > 0) {
                $filas[] = [self::ETIQUETAS_PAPEL[$concepto], $t[$concepto], false];
            }
        }
        $filas[] = [self::ETIQUETAS_PAPEL['total'], $t['total'], true];
        if ($t['retencion_isr'] > 0) {
            $filas[] = [self::ETIQUETAS_PAPEL['retencion_isr'], -$t['retencion_isr'], false];
        }
        if ($t['abono'] > 0) {
            $filas[] = [self::ETIQUETAS_PAPEL['abono'], -$t['abono'], false];
        }
        if ($t['mostrar_restante']) {
            $filas[] = [self::ETIQUETAS_PAPEL['restante'], $t['restante'], true];
        }
        return $filas;
    }
}
