<?php
declare(strict_types=1);

namespace App\Core;

/**
 * PDF de cualquier grilla (lo pide «Compartir» con ?excel=grilla&formato=pdf, D-193): la misma tabla que sale en Excel, en A4 (apaisada si tiene
 * muchas columnas), con el nombre de la empresa, el título de la página, los filtros con que se pidió, títulos repetidos en cada hoja y número de hoja.
 * Pensado para mandar por WhatsApp o mail a alguien que lo va a leer en el celular, sin Excel.
 */
final class GrillaPdf
{
    private const M = 10.0;
    private const FILA = 5.0;
    private const LETRA = 7.5;

    public static function desdeHtml(string $html, int $indice, string $empresa = ''): ?string
    {
        $t = GrillaExcel::tabla($html, $indice);
        if ($t === null || $t['titulos'] === []) {
            return null;
        }
        $titulo = GrillaExcel::titulo($html);
        $filtros = GrillaExcel::filtros($html);
        $n = count($t['titulos']);
        $apaisada = $n > 6 || array_sum($t['anchos']) > 95;
        $pdf = new Pdf($apaisada);
        $util = $pdf->anchoHoja - 2 * self::M;

        // Columnas numéricas (todo lo que tiene dato es número): a la derecha. Anchos proporcionales al contenido, con tope.
        $num = [];
        foreach (array_keys($t['titulos']) as $k) {
            $hay = false;
            $todos = true;
            foreach ($t['filas'] as $f) {
                if ($f[$k] === '') {
                    continue;
                }
                $hay = true;
                $todos = $todos && is_float($f[$k]);
            }
            $num[$k] = $hay && $todos;
        }
        $pesos = array_map(static fn ($a) => min(40, max(6, $a)), $t['anchos']);
        $total = array_sum($pesos);
        $anchos = array_map(static fn ($p) => $util * $p / $total, $pesos);
        $letra = $n > 14 ? 6.0 : self::LETRA;

        $hoja = 1;
        $y = self::cabecera($pdf, $empresa, $titulo, $filtros, $t['titulos'], $anchos, $num, $letra);
        $limite = $pdf->altoHoja - self::M - 6;
        foreach ($t['textos'] as $i => $f) {
            if ($y + self::FILA > $limite) {
                self::pie($pdf, $hoja);
                $pdf->pagina();
                $hoja++;
                $y = self::cabecera($pdf, $empresa, $titulo, [], $t['titulos'], $anchos, $num, $letra);
            }
            $esPie = $t['pie'][$i] ?? false;
            if ($esPie) {
                $pdf->rect(self::M, $y, $util, self::FILA, 0, 0.93);
            } elseif ($i % 2 === 1) {
                $pdf->rect(self::M, $y, $util, self::FILA, 0, 0.97);
            }
            $x = self::M;
            foreach ($f as $k => $v) {
                $w = $anchos[$k];
                $txt = $pdf->ajustar((string) $v, $w - 1.6, $letra, $esPie);
                $pdf->texto($x + 0.8, $y + 3.5, $txt, $letra, $esPie, $num[$k] ? 'R' : 'L', $w - 1.6);
                $x += $w;
            }
            $y += self::FILA;
        }
        if ($t['textos'] === []) {
            $pdf->texto(self::M, $y + 5, 'No hay datos con estos filtros.', 9);
        }
        $pdf->linea(self::M, $y, self::M + $util, $y, 0.2, 0.6);
        self::pie($pdf, $hoja);
        return $pdf->salida($titulo);
    }

    /**
     * @param string[] $filtros @param string[] $titulos @param float[] $anchos @param bool[] $num
     */
    private static function cabecera(Pdf $pdf, string $empresa, string $titulo, array $filtros, array $titulos, array $anchos, array $num, float $letra): float
    {
        $m = self::M;
        $util = $pdf->anchoHoja - 2 * $m;
        $y = $m + 4;
        if ($empresa !== '') {
            $pdf->texto($m, $y, $empresa, 9, false, 'L', null, 0.35);
            $y += 5.5;
        }
        $pdf->texto($m, $y, $titulo, 13, true);
        $y += 2;
        if ($filtros !== []) {
            foreach ($pdf->partir(implode('   ·   ', $filtros), $util, 8) as $renglon) {
                $y += 4;
                $pdf->texto($m, $y, $renglon, 8, false, 'L', null, 0.3);
            }
        }
        $y += 4;
        $pdf->rect($m, $y, $util, 6, 0, 0.88);
        $x = $m;
        foreach ($titulos as $k => $tt) {
            $w = $anchos[$k];
            $pdf->texto($x + 0.8, $y + 4, $pdf->ajustar($tt, $w - 1.6, $letra, true), $letra, true, $num[$k] ? 'R' : 'L', $w - 1.6);
            $x += $w;
        }
        return $y + 6.5;
    }

    private static function pie(Pdf $pdf, int $hoja): void
    {
        $y = $pdf->altoHoja - self::M;
        $pdf->texto(self::M, $y, 'Emitido el ' . date('d/m/Y H:i'), 6.5, false, 'L', null, 0.4);
        $pdf->texto($pdf->anchoHoja - self::M - 40, $y, 'Hoja ' . $hoja, 6.5, false, 'R', 40, 0.4);
    }
}
