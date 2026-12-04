<?php
declare(strict_types=1);

namespace App\Modules\Creditos;

/**
 * Cálculo de un crédito personal (lógica pura, sin base): cuotas, vencimientos, capital e interés de cada cuota, tasas y CFT.
 *
 * DECISIÓN D-176 (métodos que se ofrecen, cada plan elige el suyo):
 *  - coeficiente: total = capital × coeficiente (como los coeficientes de la tarjeta; el más usado en comercios).
 *  - directo: interés directo, un % por mes sobre el capital: total = capital × (1 + tasa/100 × meses del plan).
 *  - frances: sistema francés con TNA: cuota fija = capital × i / (1 − (1 + i)^−n), i = TNA / períodos del año.
 *  - manual: el valor de la cuota se pacta a mano (permiso creditos.cuota_manual); el sistema calcula la tasa que resulta.
 * Todos terminan igual: cada cuota partida en capital + interés. El interés se reparte francés con la tasa implícita (más interés al principio)
 * o lineal (el mismo en cada cuota), según la configuración. La cuota se redondea (a $ 1, 10 o 100) y la diferencia va a la última.
 *
 * Las cuotas son importes finales: si la venta lleva IVA, el interés de cada cuota ya lo incluye. Por eso el CFT (con IVA) sale de las cuotas tal cual
 * y la TNA/TEA, de las cuotas con el interés sin IVA (art. 36 de la Ley 24.240: se informan la tasa efectiva anual y el costo financiero total).
 */
final class CreditoCalculo
{
    /** frecuencia => [texto, días entre cuotas, cuotas por año] */
    public const FRECUENCIAS = [
        'diaria' => ['diarias', 1, 365],
        'semanal' => ['semanales', 7, 52],
        'quincenal' => ['quincenales', 15, 24],
        'mensual' => ['mensuales', 30, 12],
    ];
    public const METODOS = [
        'coeficiente' => 'Coeficiente sobre el precio',
        'directo' => 'Interés directo (% por mes sobre el capital)',
        'frances' => 'Sistema francés (TNA, cuota fija)',
        'manual' => 'Cuota pactada a mano',
    ];
    public const MAX_CUOTAS = 400;
    private const MAX_TASA = 99999999.0;

    /**
     * @param array{metodo:string,frecuencia:string,cuotas:int,coeficiente?:?float,tasa?:?float,cuota_manual?:?float} $plan
     * @param array{reparto?:string,redondeo?:int|string,domingo_lunes?:bool,iva?:float} $opc iva = alícuota de IVA del interés (0 si no lleva)
     * @param float|null $totalForzado total de las cuotas ya fijado (después de recalcular la factura con el renglón de financiación)
     * @return array{ok:bool,error:?string,capital:float,total:float,interes:float,valor_cuota:float,tasa_periodo:float,tna:float,tea:float,cft:float,
     *   cuotas:array<int,array{numero:int,vencimiento:string,capital:float,interes:float,total:float}>}
     */
    public static function calcular(array $plan, float $capital, string $fecha, ?string $primerVto = null, array $opc = [], ?float $totalForzado = null): array
    {
        $vacio = ['ok' => false, 'error' => null, 'capital' => round($capital, 2), 'total' => 0.0, 'interes' => 0.0, 'valor_cuota' => 0.0,
            'tasa_periodo' => 0.0, 'tna' => 0.0, 'tea' => 0.0, 'cft' => 0.0, 'cuotas' => []];
        $n = (int) $plan['cuotas'];
        $frec = (string) $plan['frecuencia'];
        $metodo = (string) $plan['metodo'];
        if (!isset(self::FRECUENCIAS[$frec])) {
            return ['error' => 'La frecuencia del plan no es válida.'] + $vacio;
        }
        if ($n < 1 || $n > self::MAX_CUOTAS) {
            return ['error' => 'La cantidad de cuotas tiene que estar entre 1 y ' . self::MAX_CUOTAS . '.'] + $vacio;
        }
        if ($capital <= 0.004) {
            return ['error' => 'No queda nada para financiar: el anticipo cubre todo el precio.'] + $vacio;
        }
        [, $dias, $porAnio] = self::FRECUENCIAS[$frec];
        $capital = round($capital, 2);

        if ($totalForzado !== null) {
            $total = round($totalForzado, 2);
        } else {
            switch ($metodo) {
                case 'coeficiente':
                    $coef = (float) ($plan['coeficiente'] ?? 0);
                    if ($coef < 1) {
                        return ['error' => 'El coeficiente del plan tiene que ser 1 o más.'] + $vacio;
                    }
                    $total = $capital * $coef;
                    break;
                case 'directo':
                    $tasa = (float) ($plan['tasa'] ?? -1);
                    if ($tasa < 0) {
                        return ['error' => 'Falta la tasa mensual del plan.'] + $vacio;
                    }
                    $total = $capital * (1 + $tasa / 100 * $n * $dias / 30);
                    break;
                case 'frances':
                    $tna = (float) ($plan['tasa'] ?? -1);
                    if ($tna < 0) {
                        return ['error' => 'Falta la TNA del plan.'] + $vacio;
                    }
                    $i = $tna / 100 / $porAnio;
                    $total = $i < 1e-12 ? $capital : $capital * $i / (1 - (1 + $i) ** -$n) * $n;
                    break;
                case 'manual':
                    $cuota = (float) ($plan['cuota_manual'] ?? 0);
                    if ($cuota <= 0) {
                        return ['error' => 'Cargá el valor de la cuota pactada.'] + $vacio;
                    }
                    $total = $cuota * $n;
                    break;
                default:
                    return ['error' => 'El método de cálculo del plan no es válido.'] + $vacio;
            }
            $total = round($total, 2);
        }
        if ($total < $capital - 0.004) {
            return ['error' => 'Las cuotas suman menos que lo financiado (' . number_format($total, 2, ',', '.') . ' contra ' . number_format($capital, 2, ',', '.') . ').'] + $vacio;
        }
        if ($total > 99999999999.0) {
            return ['error' => 'El total es demasiado grande.'] + $vacio;
        }

        // Valor de cada cuota (redondeado; la última se lleva la diferencia)
        $red = (int) ($opc['redondeo'] ?? 1);
        if ($metodo === 'manual' && $totalForzado === null) {
            $valor = round((float) $plan['cuota_manual'], 2);
        } else {
            $valor = $red > 0 ? round($total / $n / $red) * $red : round($total / $n, 2);
        }
        $ultima = round($total - $valor * ($n - 1), 2);
        if ($n > 1 && ($ultima <= 0 || $ultima > $valor * 2)) { // el redondeo no puede dejar una última cuota absurda: se vuelve a centavos
            $valor = round($total / $n, 2);
            $ultima = round($total - $valor * ($n - 1), 2);
        }
        $importes = array_fill(0, $n, $valor);
        $importes[$n - 1] = $ultima;

        // Tasa implícita por período: con IVA (CFT) y sin IVA (TNA, TEA)
        $rFinal = self::tasaImplicita($capital, $importes);
        $partes = self::repartir($capital, $importes, $rFinal, (string) ($opc['reparto'] ?? 'frances'));
        $iva = max(0.0, (float) ($opc['iva'] ?? 0));
        $sinIva = [];
        foreach ($importes as $k => $imp) {
            $sinIva[] = $imp - $partes[$k]['interes'] * $iva / (100 + $iva);
        }
        $r = $iva > 0 ? self::tasaImplicita($capital, $sinIva) : $rFinal;
        $anual = static fn (float $t): float => min(self::MAX_TASA, round(((1 + $t) ** $porAnio - 1) * 100, 2));

        $vtos = self::vencimientos($fecha, $primerVto, $frec, $n, !empty($opc['domingo_lunes']));
        $cuotas = [];
        foreach ($importes as $k => $imp) {
            $cuotas[] = ['numero' => $k + 1, 'vencimiento' => $vtos[$k], 'capital' => $partes[$k]['capital'], 'interes' => $partes[$k]['interes'], 'total' => $imp];
        }
        return ['ok' => true, 'error' => null, 'capital' => $capital, 'total' => $total, 'interes' => round($total - $capital, 2), 'valor_cuota' => $valor,
            'tasa_periodo' => round($r, 8), 'tna' => min(self::MAX_TASA, round($r * $porAnio * 100, 2)), 'tea' => $anual($r), 'cft' => $anual($rFinal), 'cuotas' => $cuotas];
    }

    /** Tasa por período que iguala el capital con las cuotas (una cuota por período, la primera a un período). */
    public static function tasaImplicita(float $capital, array $cuotas): float
    {
        $suma = array_sum($cuotas);
        if ($suma <= $capital + 0.004) {
            return 0.0;
        }
        $vp = static function (float $r) use ($cuotas): float {
            $v = 0.0;
            $f = 1.0;
            foreach ($cuotas as $c) {
                $f /= (1 + $r);
                $v += $c * $f;
            }
            return $v;
        };
        $lo = 0.0;
        $hi = 1.0;
        while ($vp($hi) > $capital && $hi < 1e6) {
            $hi *= 2;
        }
        for ($i = 0; $i < 200; $i++) {
            $m = ($lo + $hi) / 2;
            if ($vp($m) > $capital) {
                $lo = $m;
            } else {
                $hi = $m;
            }
        }
        return ($lo + $hi) / 2;
    }

    /**
     * Capital e interés de cada cuota. Francés: interés = saldo × tasa; lineal: el mismo capital en cada cuota. La última cuota cierra el capital justo.
     * @param float[] $importes @return array<int,array{capital:float,interes:float}>
     */
    public static function repartir(float $capital, array $importes, float $r, string $reparto): array
    {
        $n = count($importes);
        $out = [];
        $saldo = $capital;
        $fijo = round($capital / $n, 2);
        foreach ($importes as $k => $imp) {
            if ($k === $n - 1) {
                $cap = round($saldo, 2);
            } elseif ($reparto === 'lineal') {
                $cap = min($fijo, $imp);
            } else {
                $cap = round(max(0.0, min($imp, $imp - $saldo * $r)), 2);
            }
            $cap = min($cap, round($saldo, 2));
            $out[] = ['capital' => $cap, 'interes' => round($imp - $cap, 2)];
            $saldo = round($saldo - $cap, 2);
        }
        return $out;
    }

    /**
     * Fechas de vencimiento. La primera: la elegida o un período después de la venta. Mensuales: el mismo día de cada mes (fin de mes si no existe);
     * las demás, cada tantos días. Domingo → lunes si se pide (en las diarias el domingo se saltea).
     * @return string[]
     */
    public static function vencimientos(string $fecha, ?string $primerVto, string $frec, int $n, bool $domingoLunes): array
    {
        $dias = self::FRECUENCIAS[$frec][1];
        $primero = $primerVto ?? ($frec === 'mensual' ? self::sumarMeses($fecha, 1) : date('Y-m-d', (int) strtotime($fecha . ' +' . $dias . ' days')));
        $out = [];
        if ($frec === 'diaria') {
            $d = $primero;
            for ($k = 0; $k < $n; $k++) {
                if ($k > 0) {
                    $d = date('Y-m-d', (int) strtotime($d . ' +1 day'));
                }
                if ($domingoLunes && date('w', (int) strtotime($d)) === '0') {
                    $d = date('Y-m-d', (int) strtotime($d . ' +1 day'));
                }
                $out[] = $d;
            }
            return $out;
        }
        for ($k = 0; $k < $n; $k++) {
            $d = $frec === 'mensual' ? ($primerVto === null ? self::sumarMeses($fecha, $k + 1) : self::sumarMeses($primero, $k)) : date('Y-m-d', (int) strtotime($primero . ' +' . ($dias * $k) . ' days'));
            if ($domingoLunes && date('w', (int) strtotime($d)) === '0') {
                $d = date('Y-m-d', (int) strtotime($d . ' +1 day'));
            }
            $out[] = $d;
        }
        return $out;
    }

    /** Suma meses conservando el día (si el mes no lo tiene, el último día del mes). */
    public static function sumarMeses(string $fecha, int $meses): string
    {
        [$a, $m, $d] = array_map('intval', explode('-', substr($fecha, 0, 10)));
        $m += $meses;
        $a += intdiv($m - 1, 12);
        $m = ($m - 1) % 12 + 1;
        $ultimo = (int) date('t', (int) mktime(0, 0, 0, $m, 1, $a));
        return sprintf('%04d-%02d-%02d', $a, $m, min($d, $ultimo));
    }

    /** Cuota llevada a mes (para la capacidad de cuota): semanal × 52/12, quincenal × 2, diaria × 365/12. */
    public static function cuotaMensual(float $cuota, string $frec): float
    {
        return $cuota * (self::FRECUENCIAS[$frec][2] ?? 12) / 12;
    }

    public static function textoFrecuencia(string $frec): string
    {
        return self::FRECUENCIAS[$frec][0] ?? $frec;
    }
}
