<?php
require_once __DIR__ . '/../Pdf/libs.php';
require_once __DIR__ . '/../Pdf/EcfDocumento.php';
require_once __DIR__ . '/FerreteriaFormato.php';
require_once __DIR__ . '/EstandarCotizacionHoja.php';

/**
 * PDF de la cotizacion del formato estandar (spec docs/specs/cotizacion-formato-estandar.md, 4.4).
 *
 * Renderizador puro, con el esqueleto de FerreteriaCotizacionPdf: recibe la
 * cotizacion con sus totales ya calculados (FerreteriaFormato::totales), el emisor,
 * el cliente, la ruta del logo y los colores de la banda de la tabla, y devuelve los
 * bytes. No toca la base de datos ni el tenant ni la marca: el mismo dibujo sirve
 * para el PDF guardado, la vista previa y el que va por correo.
 *
 * Los saltos de pagina los decide esta clase, no FPDF: una fila nunca se parte, el
 * bloque de totales pasa entero a otra pagina si no cabe, y las notas pueden seguir
 * en la pagina siguiente. Ningun monto se sale de su celda: se mide y, si hace falta,
 * baja la letra (tamanoQueCabe). No imprime nada de Gratex ni de ningun tenant: solo
 * rotulos fijos y los datos que recibe, y un dato vacio no imprime ni su rotulo.
 */
final class EstandarCotizacionPdf
{
    /** Ancho (mm) de las celdas de Precio, Importe y del valor de cada fila de totales. */
    public const ANCHO_MONTO = 32.0;

    private const MARGEN = 15.0;
    private const MARGEN_SUP = 12.0;
    private const MARGEN_INF = 15.0;

    private const ANCHO_CANTIDAD = 18.0;
    private const ANCHO_ITBIS = 16.0;
    private const ANCHO_ETIQUETA_TOTAL = 40.0;

    /** Caja maxima del logo (mm); se respeta su proporcion. */
    private const LOGO_MAX_W = 45.0;
    private const LOGO_MAX_H = 22.0;

    private const ALTO_RENGLON = 4.6;
    private const ALTO_FILA_MIN = 7.0;
    private const ALTO_CABECERA_TABLA = 7.0;
    private const ALTO_TOTAL = 6.5;
    private const ALTO_TOTAL_FINAL = 8.5;
    private const ALTO_NOTAS = 4.2;
    private const LETRA_MINIMA = 7.0;

    private const TEXTO = [33, 37, 41];
    private const GRIS = [110, 110, 110];
    private const FILETE = [215, 218, 222];
    /** Banda sin acento del tenant: un neutro oscuro con letra blanca. */
    private const BANDA_NEUTRA = ['fondo' => [38, 50, 56], 'texto' => [255, 255, 255]];

    private array $cotizacion;
    private array $emisor;
    private array $cliente;
    private ?string $logoPath;
    /** @var array{fondo:int[],texto:int[]} */
    private array $banda;

    /** Un logo que FPDF no pudo leer en la primera pasada no se reintenta en la segunda. */
    private bool $logoFallo = false;

    /**
     * @param array $cotizacion code (?string; null => 'VISTA PREVIA'), date, items
     *                          [{description, quantity, amount, indicador_facturacion}],
     *                          totales (salida exacta de FerreteriaFormato::totales) y
     *                          notas (?string)
     * @param array $emisor     Fila de emisor_config: rnc, razon_social, nombre_comercial, direccion, telefono, correo, website.
     * @param array $cliente    client_name, company_name, razon_social, rnc, email, telefono, direccion.
     * @param ?string $logoPath Ruta absoluta del logo; null o ilegible => el nombre en texto.
     * @param ?array $banda     ['fondo' => [r, g, b], 'texto' => [r, g, b]] de la banda de la tabla; null => neutro oscuro.
     */
    public function __construct(array $cotizacion, array $emisor, array $cliente, ?string $logoPath, ?array $banda)
    {
        $this->cotizacion = $cotizacion;
        $this->emisor = $emisor;
        $this->cliente = $cliente;
        $this->logoPath = $logoPath;
        $this->banda = $banda ?? self::BANDA_NEUTRA;
    }

    /** Bytes del PDF. */
    public function render(): string
    {
        // "Pagina X de Y" solo va si hay mas de una pagina, y eso no se sabe hasta
        // terminar de dibujar: la primera pasada cuenta, la segunda imprime. Las dos
        // dibujan exactamente lo mismo (el pie cae en el margen inferior).
        $paginas = $this->dibujar(false)->PageNo();
        return $this->dibujar($paginas > 1)->Output('S');
    }

    private function dibujar(bool $paginar): EstandarCotizacionHoja
    {
        $pdf = new EstandarCotizacionHoja('P', 'mm', 'Letter');
        $pdf->paginar = $paginar;
        $pdf->AliasNbPages();
        $pdf->SetMargins(self::MARGEN, self::MARGEN_SUP, self::MARGEN);
        // Sin salto automatico: FPDF cortaria una celda a la mitad. El margen igual
        // se pasa porque fija el limite que mide cabe().
        $pdf->SetAutoPageBreak(false, self::MARGEN_INF);
        $pdf->AddPage();
        $pdf->SetTextColor(...self::TEXTO);
        $pdf->SetDrawColor(...self::FILETE);

        $this->encabezado($pdf);
        $this->bloqueCliente($pdf);
        $this->tabla($pdf);
        $this->cierre($pdf);
        return $pdf;
    }

    // ------------------------------------------------------------------------
    // Encabezado y cliente (primera pagina)
    // ------------------------------------------------------------------------

    /** Logo, nombre, RNC, direccion y contacto del emisor a la izquierda; titulo, numero y fecha a la derecha. */
    private function encabezado(EstandarCotizacionHoja $pdf): void
    {
        $x0 = self::MARGEN;
        $y0 = $pdf->GetY();
        $anchoDerecha = 62.0;
        $xDerecha = $pdf->GetPageWidth() - self::MARGEN - $anchoDerecha;

        $x = $x0;
        $altoLogo = 0.0;
        $logo = $this->medidasLogo();
        if ($logo !== null && $this->ponerLogo($pdf, $logo, $x0, $y0)) {
            $x = $x0 + $logo['w'] + 4;
            $altoLogo = $logo['h'];
        }
        $ancho = $xDerecha - $x - 4;

        $y = $y0;
        $nombre = $this->texto($this->emisor['nombre_comercial'] ?? '');
        if ($nombre === '') {
            $nombre = $this->texto($this->emisor['razon_social'] ?? '');
        }
        if ($nombre !== '') {
            $pdf->SetFont('Helvetica', 'B', 14);
            $y = $this->lineas($pdf, $x, $y, $ancho, 6.0, $nombre);
        }
        $pdf->SetFont('Helvetica', '', 9);
        $rnc = $this->rnc($this->emisor['rnc'] ?? null);
        if ($rnc !== '') {
            $y = $this->lineas($pdf, $x, $y, $ancho, 4.2, 'RNC ' . $rnc);
        }
        $direccion = (string) preg_replace('/\s+/', ' ', $this->texto($this->emisor['direccion'] ?? ''));
        if ($direccion !== '') {
            $y = $this->lineas($pdf, $x, $y, $ancho, 4.2, $direccion);
        }
        $contacto = [];
        $telefono = $this->texto($this->emisor['telefono'] ?? '');
        if ($telefono !== '') {
            $contacto[] = 'Tel. ' . $telefono;
        }
        foreach (['correo', 'website'] as $campo) {
            $valor = $this->texto($this->emisor[$campo] ?? '');
            if ($valor !== '') {
                $contacto[] = $valor;
            }
        }
        if ($contacto !== []) {
            $y = $this->lineas($pdf, $x, $y, $ancho, 4.2, implode('  ·  ', $contacto));
        }
        $yIzquierda = max($y, $y0 + $altoLogo);

        // Derecha: titulo, numero (o VISTA PREVIA) y fecha.
        $pdf->SetXY($xDerecha, $y0);
        $pdf->SetFont('Helvetica', 'B', 18);
        $pdf->Cell($anchoDerecha, 8, $this->enc('COTIZACIÓN'), 0, 2, 'R');
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->SetX($xDerecha);
        $pdf->Cell($anchoDerecha, 6, $this->enc($this->codigo()), 0, 2, 'R');
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->SetX($xDerecha);
        $pdf->Cell($anchoDerecha, 5, $this->enc($this->fecha()), 0, 2, 'R');

        $yFin = max($yIzquierda, $pdf->GetY()) + 3;
        $pdf->SetDrawColor(...$this->banda['fondo']);
        $pdf->SetLineWidth(0.5);
        $pdf->Line($x0, $yFin, $x0 + $this->anchoUtil($pdf), $yFin);
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(...self::FILETE);
        $pdf->SetY($yFin + 4);
    }

    /** «COTIZADO A»: nombre y RNC a la izquierda; atencion, telefono, correo y direccion (solo los que existen) a la derecha. */
    private function bloqueCliente(EstandarCotizacionHoja $pdf): void
    {
        $x0 = self::MARGEN;
        $y0 = $pdf->GetY();
        $anchoIzquierda = 100.0;
        $xDerecha = $x0 + 108.0;
        $anchoDerecha = $this->anchoUtil($pdf) - 108.0;

        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetTextColor(...self::GRIS);
        $pdf->SetXY($x0, $y0);
        $pdf->Cell(40, 4, $this->enc('COTIZADO A'), 0, 0, 'L');
        $pdf->SetTextColor(...self::TEXTO);

        $y = $y0 + 5;
        $nombre = $this->nombreCliente();
        if ($nombre !== '') {
            $pdf->SetFont('Helvetica', 'B', 11);
            $y = $this->lineas($pdf, $x0, $y, $anchoIzquierda, 5.0, $nombre);
        }
        $pdf->SetFont('Helvetica', '', 9);
        $rnc = $this->rnc($this->cliente['rnc'] ?? null);
        if ($rnc !== '') {
            $y = $this->lineas($pdf, $x0, $y, $anchoIzquierda, 4.5, 'RNC ' . $rnc);
        }

        $datos = [];
        $atencion = $this->texto($this->cliente['client_name'] ?? '');
        if ($atencion !== '' && mb_strtolower($atencion) !== mb_strtolower($nombre)) {
            $datos[] = 'Atención: ' . $atencion;
        }
        foreach (['telefono' => 'Tel.: ', 'email' => 'Correo: ', 'direccion' => 'Dirección: '] as $campo => $rotulo) {
            $valor = $this->texto($this->cliente[$campo] ?? '');
            if ($valor !== '') {
                $datos[] = $rotulo . $valor;
            }
        }
        $yd = $y0 + 5;
        foreach ($datos as $linea) {
            $yd = $this->lineas($pdf, $xDerecha, $yd, $anchoDerecha, 4.5, $linea);
        }
        $pdf->SetY(max($y, $yd) + 4);
    }

    // ------------------------------------------------------------------------
    // Tabla
    // ------------------------------------------------------------------------

    /** Filas de items con sus saltos de pagina; la banda de columnas se repite donde siguen filas. */
    private function tabla(EstandarCotizacionHoja $pdf): void
    {
        $anchos = $this->anchos($pdf);
        $items = array_values($this->cotizacion['items'] ?? []);
        $lineasTotales = $this->cotizacion['totales']['lineas'] ?? [];

        $pdf->SetFont('Helvetica', '', 9.5);
        $filas = [];
        foreach ($items as $i => $item) {
            $renglones = $pdf->envolver($this->enc($this->texto($item['description'] ?? '')), $anchos[1]);
            $filas[] = [
                'item' => $item,
                'renglones' => $renglones,
                'base' => (float) ($lineasTotales[$i]['base'] ?? 0.0),
                'alto' => max(self::ALTO_FILA_MIN, count($renglones) * self::ALTO_RENGLON + 2.4),
            ];
        }

        // La banda se dibuja junto con la fila que la sigue: nunca queda sola al pie
        // de una pagina, y solo se repite donde continuan filas.
        $bandaPendiente = true;
        foreach ($filas as $fila) {
            $necesario = $fila['alto'] + ($bandaPendiente ? self::ALTO_CABECERA_TABLA : 0.0);
            if (!$pdf->cabe($necesario)) {
                $this->paginaNueva($pdf);
                $bandaPendiente = true;
            }
            if ($bandaPendiente) {
                $this->bandaTabla($pdf, $anchos);
                $bandaPendiente = false;
            }
            $this->fila($pdf, $anchos, $fila);
        }
    }

    /** Cant. | Descripcion | Precio | ITBIS | Importe, con el acento del tenant. */
    private function bandaTabla(EstandarCotizacionHoja $pdf, array $anchos): void
    {
        $pdf->SetFillColor(...$this->banda['fondo']);
        $pdf->SetTextColor(...$this->banda['texto']);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->SetX(self::MARGEN);
        $alto = self::ALTO_CABECERA_TABLA;
        $pdf->Cell($anchos[0], $alto, $this->enc('Cant.'), 0, 0, 'R', true);
        $pdf->Cell($anchos[1], $alto, $this->enc('Descripción'), 0, 0, 'L', true);
        $pdf->Cell($anchos[2], $alto, $this->enc('Precio'), 0, 0, 'R', true);
        $pdf->Cell($anchos[3], $alto, $this->enc('ITBIS'), 0, 0, 'C', true);
        $pdf->Cell($anchos[4], $alto, $this->enc('Importe'), 0, 1, 'R', true);
        $pdf->SetTextColor(...self::TEXTO);
    }

    private function fila(EstandarCotizacionHoja $pdf, array $anchos, array $fila): void
    {
        $item = $fila['item'];
        $x = self::MARGEN;
        $y = $pdf->GetY();
        $yTexto = $y + 1.2;
        $pdf->SetFont('Helvetica', '', 9.5);

        $pdf->SetXY($x, $yTexto);
        $pdf->Cell($anchos[0], self::ALTO_RENGLON, $this->enc(EcfDocumento::textoCantidad((float) ($item['quantity'] ?? 0))), 0, 0, 'R');
        foreach ($fila['renglones'] as $n => $renglon) {
            $pdf->SetXY($x + $anchos[0], $yTexto + $n * self::ALTO_RENGLON);
            $pdf->Cell($anchos[1], self::ALTO_RENGLON, $renglon, 0, 0, 'L');
        }
        $this->monto($pdf, $x + $anchos[0] + $anchos[1], $yTexto, $anchos[2], EcfDocumento::textoPrecio($item['amount'] ?? 0), '', 9.5);
        $pdf->SetXY($x + $anchos[0] + $anchos[1] + $anchos[2], $yTexto);
        $pdf->Cell($anchos[3], self::ALTO_RENGLON, $this->enc(self::tasa((int) ($item['indicador_facturacion'] ?? 1))), 0, 0, 'C');
        $this->monto($pdf, $x + $anchos[0] + $anchos[1] + $anchos[2] + $anchos[3], $yTexto, $anchos[4], number_format($fila['base'], 2), '', 9.5);

        $pdf->SetDrawColor(...self::FILETE);
        $pdf->Line($x, $y + $fila['alto'], $x + $this->anchoUtil($pdf), $y + $fila['alto']);
        $pdf->SetY($y + $fila['alto']);
    }

    // ------------------------------------------------------------------------
    // Cierre: totales, notas y aceptacion
    // ------------------------------------------------------------------------

    private function cierre(EstandarCotizacionHoja $pdf): void
    {
        $filas = $this->filasTotales();
        $altoTotales = self::ALTO_TOTAL * (count($filas) - 1) + self::ALTO_TOTAL_FINAL;
        $x0 = self::MARGEN;
        $util = $this->anchoUtil($pdf);
        $anchoBloque = self::ANCHO_ETIQUETA_TOTAL + self::ANCHO_MONTO;
        $xBloque = $x0 + $util - $anchoBloque;
        $anchoLado = $xBloque - $x0 - 6.0;

        $notas = $this->cotizacion['notas'] ?? null;
        $notas = is_string($notas) && trim($notas) !== '' ? $this->enc(trim($notas)) : null;
        $renglonesLado = [];
        $caben = false;
        if ($notas !== null) {
            $pdf->SetFont('Helvetica', '', 9);
            $renglonesLado = $pdf->envolver($notas, $anchoLado);
            $caben = 5.0 + count($renglonesLado) * self::ALTO_NOTAS <= $altoTotales + 1.0;
        }

        $pdf->Ln(3);
        $necesario = $caben ? max($altoTotales, 5.0 + count($renglonesLado) * self::ALTO_NOTAS) : $altoTotales;
        if (!$pdf->cabe($necesario)) {
            $this->paginaNueva($pdf);
        }
        $y = $pdf->GetY();
        $this->dibujarTotales($pdf, $xBloque, $y, $filas);
        $yFin = $y + $altoTotales;
        if ($notas !== null && $caben) {
            $this->rotuloNotas($pdf, $x0, $y);
            $pdf->SetFont('Helvetica', '', 9);
            foreach ($renglonesLado as $n => $renglon) {
                $pdf->SetXY($x0, $y + 5.0 + $n * self::ALTO_NOTAS);
                $pdf->Cell($anchoLado, self::ALTO_NOTAS, $renglon, 0, 0, 'L');
            }
            $yFin = max($yFin, $y + 5.0 + count($renglonesLado) * self::ALTO_NOTAS);
        } elseif ($notas !== null) {
            $yFin = $this->notasAnchas($pdf, $yFin + 6.0, $notas);
        }
        $this->aceptada($pdf, $yFin);
    }

    /** [rotulo, valor, 'normal'|'total'] de cada fila de totales; el descuento solo si hay. */
    private function filasTotales(): array
    {
        $t = $this->cotizacion['totales'] ?? [];
        $filas = [['Subtotal', number_format((float) ($t['subtotal'] ?? 0), 2), 'normal']];
        if ((float) ($t['descuento'] ?? 0) > 0) {
            $filas[] = ['Descuento', '-' . number_format((float) $t['descuento'], 2), 'normal'];
        }
        $filas[] = [(string) ($t['etiqueta_itbis'] ?? 'ITBIS'), number_format((float) ($t['itbis'] ?? 0), 2), 'normal'];
        $filas[] = ['TOTAL RD$', number_format((float) ($t['total'] ?? 0), 2), 'total'];
        return $filas;
    }

    private function dibujarTotales(EstandarCotizacionHoja $pdf, float $x, float $y, array $filas): void
    {
        foreach ($filas as [$rotulo, $valor, $tipo]) {
            if ($tipo === 'total') {
                $pdf->SetFillColor(...$this->banda['fondo']);
                $pdf->SetTextColor(...$this->banda['texto']);
                $pdf->Rect($x, $y, self::ANCHO_ETIQUETA_TOTAL + self::ANCHO_MONTO, self::ALTO_TOTAL_FINAL, 'F');
                $pdf->SetFont('Helvetica', 'B', 11);
                $pdf->SetXY($x, $y + 1.8);
                $pdf->Cell(self::ANCHO_ETIQUETA_TOTAL, 5, $this->enc($rotulo), 0, 0, 'L');
                $this->monto($pdf, $x + self::ANCHO_ETIQUETA_TOTAL, $y + 1.8, self::ANCHO_MONTO, $valor, 'B', 12.0, 5.0);
                $pdf->SetTextColor(...self::TEXTO);
                $y += self::ALTO_TOTAL_FINAL;
                continue;
            }
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->SetXY($x, $y + 1.0);
            $pdf->Cell(self::ANCHO_ETIQUETA_TOTAL, 4.5, $this->enc($rotulo), 0, 0, 'L');
            $this->monto($pdf, $x + self::ANCHO_ETIQUETA_TOTAL, $y + 1.0, self::ANCHO_MONTO, $valor, '', 10.0, 4.5);
            $pdf->SetDrawColor(...self::FILETE);
            $pdf->Line($x, $y + self::ALTO_TOTAL, $x + self::ANCHO_ETIQUETA_TOTAL + self::ANCHO_MONTO, $y + self::ALTO_TOTAL);
            $y += self::ALTO_TOTAL;
        }
    }

    private function rotuloNotas(EstandarCotizacionHoja $pdf, float $x, float $y): void
    {
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->SetXY($x, $y);
        $pdf->Cell(60, 4.5, $this->enc('Notas y condiciones'), 0, 0, 'L');
    }

    /** Notas a todo el ancho debajo de los totales; siguen en la pagina siguiente si hace falta. Devuelve la Y final. */
    private function notasAnchas(EstandarCotizacionHoja $pdf, float $y, string $notas): float
    {
        $util = $this->anchoUtil($pdf);
        $pdf->SetFont('Helvetica', '', 9);
        $renglones = $pdf->envolver($notas, $util);
        $pdf->SetY($y);
        // El rotulo va con al menos dos renglones: nunca queda solo al pie de una pagina.
        if (!$pdf->cabe(5.0 + 2 * self::ALTO_NOTAS)) {
            $this->paginaNueva($pdf);
        }
        $this->rotuloNotas($pdf, self::MARGEN, $pdf->GetY());
        $y = $pdf->GetY() + 5.0;
        $pdf->SetFont('Helvetica', '', 9);
        foreach ($renglones as $renglon) {
            $pdf->SetY($y);
            if (!$pdf->cabe(self::ALTO_NOTAS)) {
                $this->paginaNueva($pdf);
                $y = $pdf->GetY();
                $pdf->SetFont('Helvetica', '', 9);
            }
            $pdf->SetXY(self::MARGEN, $y);
            $pdf->Cell($util, self::ALTO_NOTAS, $renglon, 0, 0, 'L');
            $y += self::ALTO_NOTAS;
        }
        return $y;
    }

    /** «Aceptada por (firma y sello)» al pie de la ultima pagina (pasa a otra si el contenido llega hasta ahi). */
    private function aceptada(EstandarCotizacionHoja $pdf, float $yContenido): void
    {
        $yLinea = $pdf->GetPageHeight() - self::MARGEN_INF - 8.0;
        if ($yContenido + 12.0 > $yLinea) {
            $this->paginaNueva($pdf);
        }
        $pdf->SetDrawColor(...self::GRIS);
        $pdf->Line(self::MARGEN, $yLinea, self::MARGEN + 70.0, $yLinea);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetTextColor(...self::GRIS);
        $pdf->SetXY(self::MARGEN, $yLinea + 1.0);
        $pdf->Cell(70.0, 4, $this->enc('Aceptada por (firma y sello)'), 0, 0, 'L');
        $pdf->SetTextColor(...self::TEXTO);
        $pdf->SetDrawColor(...self::FILETE);
    }

    // ------------------------------------------------------------------------
    // Piezas
    // ------------------------------------------------------------------------

    /** Pagina de continuacion: una linea que dice de que cotizacion es. La banda de la tabla la repone quien la necesita. */
    private function paginaNueva(EstandarCotizacionHoja $pdf): void
    {
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetTextColor(...self::GRIS);
        $pdf->SetXY(self::MARGEN, self::MARGEN_SUP);
        $pdf->Cell($this->anchoUtil($pdf), 4, $this->enc('COTIZACIÓN ' . $this->codigo() . ' · continuación'), 0, 0, 'L');
        $pdf->SetTextColor(...self::TEXTO);
        $pdf->SetY(self::MARGEN_SUP + 7.0);
    }

    /** Una celda sola de $ancho mm, a la derecha, con la letra mas grande que quepa entre $max y LETRA_MINIMA. */
    private function monto(EstandarCotizacionHoja $pdf, float $x, float $y, float $ancho, string $texto, string $estilo, float $max, float $alto = self::ALTO_RENGLON): void
    {
        $pdf->SetFont('Helvetica', $estilo, $max);
        $tamano = $pdf->tamanoQueCabe($this->enc($texto), $ancho, $max, self::LETRA_MINIMA);
        $pdf->SetFont('Helvetica', $estilo, $tamano);
        $pdf->SetXY($x, $y);
        $pdf->Cell($ancho, $alto, $this->enc($texto), 0, 0, 'R');
        $pdf->SetFont('Helvetica', $estilo, $max);
    }

    /** Texto (UTF-8) en renglones de $ancho mm desde ($x, $y), con la fuente actual; devuelve la Y siguiente. */
    private function lineas(EstandarCotizacionHoja $pdf, float $x, float $y, float $ancho, float $alto, string $texto): float
    {
        foreach ($pdf->envolver($this->enc($texto), $ancho) as $renglon) {
            $pdf->SetXY($x, $y);
            $pdf->Cell($ancho, $alto, $renglon, 0, 0, 'L');
            $y += $alto;
        }
        return $y;
    }

    /** @return float[] Cant. | Descripcion (el resto) | Precio | ITBIS | Importe */
    private function anchos(EstandarCotizacionHoja $pdf): array
    {
        $descripcion = $this->anchoUtil($pdf) - self::ANCHO_CANTIDAD - self::ANCHO_MONTO - self::ANCHO_ITBIS - self::ANCHO_MONTO;
        return [self::ANCHO_CANTIDAD, $descripcion, self::ANCHO_MONTO, self::ANCHO_ITBIS, self::ANCHO_MONTO];
    }

    private function anchoUtil(EstandarCotizacionHoja $pdf): float
    {
        return $pdf->GetPageWidth() - 2 * self::MARGEN;
    }

    /** La tasa de ITBIS de la linea, como se lee en el papel. */
    private static function tasa(int $indicador): string
    {
        return match ($indicador) {
            2 => '16%',
            3 => '0%',
            4 => 'Exento',
            default => '18%',
        };
    }

    /** @return array{w:float,h:float}|null */
    private function medidasLogo(): ?array
    {
        if ($this->logoPath === null || $this->logoFallo) {
            return null;
        }
        $info = @getimagesize($this->logoPath);
        if ($info === false || $info[0] <= 0 || $info[1] <= 0) {
            return null;
        }
        $proporcion = $info[0] / $info[1];
        $w = self::LOGO_MAX_W;
        $h = $w / $proporcion;
        if ($h > self::LOGO_MAX_H) {
            $h = self::LOGO_MAX_H;
            $w = $h * $proporcion;
        }
        return ['w' => $w, 'h' => $h];
    }

    private function ponerLogo(EstandarCotizacionHoja $pdf, array $logo, float $x, float $y): bool
    {
        try {
            $pdf->Image((string) $this->logoPath, $x, $y, $logo['w'], $logo['h']);
            return true;
        } catch (Throwable $e) {
            $this->logoFallo = true;
            error_log('[EstandarCotizacionPdf] logo ilegible (' . $this->logoPath . '): ' . $e->getMessage());
            return false;
        }
    }

    /** El numero de la cotizacion, o VISTA PREVIA si todavia no tiene. */
    private function codigo(): string
    {
        $code = trim((string) ($this->cotizacion['code'] ?? ''));
        return $code !== '' ? $code : 'VISTA PREVIA';
    }

    /** dd/mm/aaaa; sin fecha valida (vacia, en ceros, ilegible) hoy en hora de RD, nunca el 31/12/1969. */
    private function fecha(): string
    {
        $ymd = substr(trim((string) ($this->cotizacion['date'] ?? '')), 0, 10);
        $dia = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if ($dia === false || $dia->format('Y-m-d') !== $ymd) {
            $dia = new DateTimeImmutable('now', new DateTimeZone('America/Santo_Domingo'));
        }
        return $dia->format('d/m/Y');
    }

    /** Razon social, si no empresa, si no nombre del cliente (el orden de FerreteriaFormato::nombreCliente, sin recortar). */
    private function nombreCliente(): string
    {
        foreach (['razon_social', 'company_name', 'client_name'] as $campo) {
            $v = $this->texto($this->cliente[$campo] ?? '');
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    private function rnc($valor): string
    {
        return FerreteriaFormato::formatearRnc(is_scalar($valor) ? (string) $valor : null);
    }

    /** Texto de un dato: sin controles ni saltos (una descripcion con "\n" estiraria la fila). */
    private function texto($valor): string
    {
        return is_scalar($valor) ? FerreteriaFormato::limpiarDescripcion((string) $valor) : '';
    }

    /** UTF-8 -> ISO-8859-1, lo que FPDF imprime con las fuentes nucleo. */
    private function enc(string $s): string
    {
        return mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
    }
}
