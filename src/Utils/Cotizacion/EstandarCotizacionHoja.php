<?php
require_once __DIR__ . '/../Pdf/libs.php';

/**
 * Hoja FPDF de la cotizacion del formato estandar.
 *
 * Solo agrega a FPDF lo que el renderizador necesita y FPDF no expone: el pie con
 * "Pagina X de Y", si un bloque cabe antes del margen inferior, el ajuste de un
 * texto a una celda y el corte de un texto en renglones. QUE se imprime lo decide
 * EstandarCotizacionPdf.
 *
 * Los textos que llegan aqui ya van en ISO-8859-1 (un byte por caracter).
 */
final class EstandarCotizacionHoja extends FPDF
{
    /** "Pagina X de Y" en el pie. Solo cuando el documento tiene mas de una pagina. */
    public bool $paginar = false;

    public function Footer(): void
    {
        if ($this->paginar) {
            // Cae en el margen inferior, fuera de la zona que miden los saltos de
            // pagina: imprimirlo o no nunca mueve el contenido.
            $this->SetY(-11);
            $this->SetFont('Helvetica', '', 8);
            $this->SetTextColor(110, 110, 110);
            $this->Cell(0, 4, mb_convert_encoding('Página ' . $this->PageNo() . ' de {nb}', 'ISO-8859-1', 'UTF-8'), 0, 0, 'C');
        }
    }

    /** Si un bloque de $alto mm cabe entre la Y actual y el margen inferior. */
    public function cabe(float $alto): bool
    {
        return $this->GetY() + $alto <= $this->PageBreakTrigger;
    }

    /**
     * El mayor tamano de letra en [$min, $max] (pasos de 0.25 pt) con el que $txt
     * cabe en una celda de $ancho mm (con el margen de celda de cada lado), con la
     * fuente actual; $min si ni con ese cabe. No cambia la fuente: mide con el
     * tamano actual y escala, asi que no deja operadores de mas en la pagina.
     */
    public function tamanoQueCabe(string $txt, float $ancho, float $max, float $min): float
    {
        $disponible = $ancho - 2 * $this->cMargin;
        $actual = $this->FontSizePt;
        $ancho0 = $this->GetStringWidth($txt);
        if ($ancho0 <= 0 || $actual <= 0) {
            return $max;
        }
        $t = $max;
        while ($t > $min && $ancho0 * $t / $actual > $disponible) {
            $t -= 0.25;
        }
        return max($min, $t);
    }

    /**
     * Corta $txt en renglones de $ancho mm con la fuente actual: respeta los saltos
     * de linea, parte por palabras y, si una palabra sola no cabe (2000 caracteres
     * sin un espacio), la parte por caracteres. Un renglon vacio es un salto de
     * linea doble.
     *
     * @return string[]
     */
    public function envolver(string $txt, float $ancho): array
    {
        $max = $ancho - 2 * $this->cMargin;
        $lineas = [];
        foreach (explode("\n", str_replace("\r", '', $txt)) as $parrafo) {
            if ($parrafo === '') {
                $lineas[] = '';
                continue;
            }
            $actual = '';
            foreach (explode(' ', $parrafo) as $palabra) {
                $candidato = $actual === '' ? $palabra : $actual . ' ' . $palabra;
                if ($this->GetStringWidth($candidato) <= $max) {
                    $actual = $candidato;
                    continue;
                }
                if ($actual !== '') {
                    $lineas[] = $actual;
                    $actual = '';
                }
                while ($this->GetStringWidth($palabra) > $max && strlen($palabra) > 1) {
                    $corte = 1;
                    $n = strlen($palabra);
                    while ($corte < $n && $this->GetStringWidth(substr($palabra, 0, $corte + 1)) <= $max) {
                        $corte++;
                    }
                    $lineas[] = substr($palabra, 0, $corte);
                    $palabra = substr($palabra, $corte);
                }
                $actual = $palabra;
            }
            $lineas[] = $actual;
        }
        return $lineas;
    }
}
