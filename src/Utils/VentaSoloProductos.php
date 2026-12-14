<?php

/**
 * Con "Bloquear ventas sin existencia" activo, una factura solo lleva lineas de productos del catalogo.
 *
 * Motivo (2026-12-14, Ferreteria Ventura): una linea escrita a mano no mueve el inventario, asi que el libro
 * de existencias deja de reflejar lo que se vende. Con el bloqueo activo la unica forma de vender es elegir un
 * producto (y, si no tiene existencia, agregarsela en el momento). La pantalla ya no ofrece escribir lineas; esta
 * regla es la misma en el servidor para que ningun otro cliente la salte.
 *
 * Aplica a POST y PUT de facturas simples y al POST de e-CF. Exentos: los comprobantes que ENTRAN mercancia
 * (E41 compras) o la devuelven (E34 notas de credito), que no revisan existencia, y el reenvio de un e-CF
 * rechazado, que repite lo ya emitido. Con el bloqueo apagado, nada cambia.
 *
 * Clase pura (sin base de datos ni sesion): el llamador le pasa los hechos y ella dice que lineas no tienen
 * producto. La usan facturaSimpleController y facturaController, y la prueba tools/test_venta_solo_productos.php.
 */
final class VentaSoloProductos
{
    /** Codigo del 422 (junto a STOCK_INSUFICIENTE: el front distingue uno de otro por este campo). */
    public const CODIGO = 'LINEA_SIN_PRODUCTO';

    private const COLA = 'Con el bloqueo de ventas sin existencia activo, cada línea tiene que ser de un producto del catálogo.';

    /** Un nombre mas largo que esto se corta en el mensaje (las lineas del cuerpo lo llevan completo). */
    private const NOMBRE_MAX = 60;

    /** ¿Vale la regla? Solo con el bloqueo activo y ni entrada de mercancia ni reenvio de un rechazado. */
    public static function aplica(bool $estricto, bool $esEntrada, bool $esReenvio): bool
    {
        return $estricto && !$esEntrada && !$esReenvio;
    }

    /**
     * Las lineas que no tienen producto del catalogo, en el orden en que llegaron.
     *
     * Sin producto = product_id ausente, null, vacio, 0 o algo que no es un entero positivo. Una linea sin producto
     * se TOLERA si es una de las que la factura ya tiene guardada, sin tocar: la misma descripcion (recortada), la
     * misma cantidad, el mismo precio y el mismo descuento, comparados con los decimales con que se guardan. Asi
     * corregir la fecha o el pago de una factura vieja con lineas escritas no se bloquea, y tocar una de esas
     * lineas si. Cada linea guardada tolera una sola entrante: repetirla es una linea nueva.
     *
     * @param array $items     lineas que llegan: facturas simples (description, quantity, amount, descuento_monto,
     *                         product_id) o e-CF (nombre_item, descripcion, cantidad, product_id); arreglos u objetos
     * @param array $guardadas filas guardadas de la factura que se edita (PUT); las que tienen producto no cuentan
     * @return array<int,array{linea:int,descripcion:string}> numero de linea (desde 1, por posicion) y su descripcion
     */
    public static function lineasSinProducto(array $items, array $guardadas = []): array
    {
        $toleradas = [];
        foreach ($guardadas as $guardada) {
            $guardada = (array) $guardada;
            if (!self::tieneProducto($guardada['product_id'] ?? null)) {
                $toleradas[] = self::huella($guardada);
            }
        }

        $sinProducto = [];
        foreach (array_values($items) as $i => $item) {
            $item = (array) $item;
            if (self::tieneProducto($item['product_id'] ?? null)) {
                continue;
            }
            $igual = array_search(self::huella($item), $toleradas, true);
            if ($igual !== false) {
                unset($toleradas[$igual]);
                continue;
            }
            $sinProducto[] = ['linea' => $i + 1, 'descripcion' => self::descripcion($item)];
        }
        return $sinProducto;
    }

    /**
     * Las filas guardadas de una factura simple, listas para el $guardadas de lineasSinProducto (PUT). Solo
     * pasan las que no tienen producto. Una fila de antes de la migracion 025 se guardo con otra cantidad y otro
     * precio de los que muestran el papel y el formulario (1.5 x 100 quedo como 2 x 100, con subtotal 150), y
     * el formulario manda lo que muestra: esa fila entra tambien con esa version (como en
     * facturaModel::cantidadesHeredadas), o corregir solo la fecha de una factura asi daria 422.
     *
     * @param array $filas     factura_items de la factura (product_id, description, quantity, amount, descuento_monto)
     * @param array $resueltas EcfDocumento::cantidadesYPrecios(filas, '', MODO_SIMPLE): de cada fila, en el mismo
     *                         orden, su 'cantidad' y su 'precio' tal como los muestra la pantalla
     * @return array las filas sin producto y, si la pantalla las muestra distinto, la fila con esa version
     */
    public static function guardadasConVariantes(array $filas, array $resueltas): array
    {
        $resueltas = array_values($resueltas);
        $salida = [];
        foreach (array_values($filas) as $i => $fila) {
            $fila = (array) $fila;
            if (self::tieneProducto($fila['product_id'] ?? null)) {
                continue;
            }
            $salida[] = $fila;
            $vista = (array) ($resueltas[$i] ?? []);
            if (isset($vista['cantidad'], $vista['precio'])) {
                $otra = ['quantity' => $vista['cantidad'], 'amount' => $vista['precio']] + $fila;
                if (self::huella($otra) !== self::huella($fila)) {
                    $salida[] = $otra;
                }
            }
        }
        return $salida;
    }

    /**
     * El rechazo, con la forma de verificarDisponibilidad: ['error', mensaje, 422, datos].
     *
     * @param array<int,array{linea:int,descripcion:string}> $sinProducto lo que dio lineasSinProducto
     * @return array{0:string,1:string,2:int,3:array{codigo:string,lineas:array}}
     */
    public static function rechazo(array $sinProducto): array
    {
        $numeros = array_map(static fn($l) => (int) ($l['linea'] ?? 0), array_values($sinProducto));
        if (count($numeros) === 0) {
            $inicio = 'Hay líneas sin producto del catálogo.';
        } elseif (count($numeros) === 1) {
            $nombre = self::nombreParaMensaje((string) ($sinProducto[array_key_first($sinProducto)]['descripcion'] ?? ''));
            $inicio = 'La línea ' . $numeros[0] . ($nombre !== '' ? ' («' . $nombre . '»)' : '') . ' no tiene producto del catálogo.';
        } else {
            $ultima = array_pop($numeros);
            $inicio = 'Las líneas ' . implode(', ', $numeros) . ' y ' . $ultima . ' no tienen producto del catálogo.';
        }
        return ['error', $inicio . ' ' . self::COLA, 422, ['codigo' => self::CODIGO, 'lineas' => array_values($sinProducto)]];
    }

    /**
     * Revisa las lineas de un documento: null si la regla no aplica o todas tienen producto, y si no el rechazo.
     *
     * @param array $items     lineas que llegan (ver lineasSinProducto)
     * @param array $guardadas filas guardadas de la factura que se edita (solo en el PUT)
     * @return array|null el rechazo (ver rechazo) o null
     */
    public static function revisar(bool $estricto, bool $esEntrada, bool $esReenvio, array $items, array $guardadas = []): ?array
    {
        if (!self::aplica($estricto, $esEntrada, $esReenvio)) {
            return null;
        }
        $sinProducto = self::lineasSinProducto($items, $guardadas);
        return $sinProducto === [] ? null : self::rechazo($sinProducto);
    }

    /**
     * El cuerpo JSON del 422: lo que imprimen los controladores. Misma forma que
     * inventoryModel::respuestaExistencia (status, error, codigo, data).
     *
     * @param array $rechazo lo que dio rechazo o revisar
     * @return array{status:false,error:string,codigo:string,data:array{lineas:array}}
     */
    public static function cuerpo(array $rechazo): array
    {
        return [
            'status' => false,
            'error' => (string) ($rechazo[1] ?? ''),
            'codigo' => self::CODIGO,
            'data' => ['lineas' => $rechazo[3]['lineas'] ?? []],
        ];
    }

    /** ¿Tiene producto del catalogo? Un entero positivo (numero o texto); cualquier otra cosa, no. */
    private static function tieneProducto($productId): bool
    {
        return is_numeric($productId) && (int) $productId > 0;
    }

    /** Descripcion de una linea (description, si no nombre_item, si no descripcion), recortada y con \n por salto. */
    private static function descripcion(array $item): string
    {
        $texto = $item['description'] ?? $item['nombre_item'] ?? $item['descripcion'] ?? '';
        return is_scalar($texto) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $texto)) : '';
    }

    /** El nombre como va en el mensaje: en una sola linea y de a lo mas NOMBRE_MAX caracteres. */
    private static function nombreParaMensaje(string $descripcion): string
    {
        $una = trim((string) preg_replace('/\s+/u', ' ', $descripcion));
        return mb_strlen($una) > self::NOMBRE_MAX ? mb_substr($una, 0, self::NOMBRE_MAX) . '…' : $una;
    }

    /**
     * Lo que identifica una linea para saber si es la guardada: descripcion y los tres numeros con los decimales
     * con que se guardan (cantidad 3, precio 4, descuento 2), leidos como normalizeSimpleItems: sin cantidad es 1,
     * sin precio ni descuento es 0.
     */
    private static function huella(array $linea): string
    {
        $numero = static fn($v, float $porDefecto): float => is_numeric($v) ? (float) $v : ($v === null ? $porDefecto : 0.0);
        return sprintf(
            '%.3F|%.4F|%.2F|%s',
            round($numero($linea['quantity'] ?? $linea['cantidad'] ?? null, 1.0), 3) + 0.0,
            round($numero($linea['amount'] ?? $linea['precio_unitario'] ?? null, 0.0), 4) + 0.0,
            round($numero($linea['descuento_monto'] ?? null, 0.0), 2) + 0.0,
            self::descripcion($linea)
        );
    }
}
