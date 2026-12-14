<?php
declare(strict_types=1);

namespace App\Modules\MercadoPago;

use App\Modules\FacturacionMasiva\Coincidencias;

/**
 * Lógica pura de «Cobros de Mercado Pago sin asignar» (0.85.0): a qué cliente que debe corresponde un ingreso de Mercado Pago y qué facturas cancela.
 * Sin IA: suma puntos por tres caminos y de ahí sale la confianza.
 *
 * DECISIÓN D-219 (Claude, a confirmar por Hernán): el que paga suele ser un tercero (un cliente del deudor, un familiar, su empleado), no el deudor.
 *   La memoria guarda pagador → clientes con cuántas veces pagó por cada uno; un mismo pagador puede pagar por varios.
 *   1. Memoria de pagadores: hasta 50 puntos (50 × la parte de las veces que pagó por este cliente).
 *   2. CUIT/CUIL/DNI del pagador o un CUIT en la descripción igual al del cliente: 80. Nombre del pagador parecido al cliente (pagó él mismo): hasta 40.
 *      La descripción menciona al cliente («cuenta Juan»): hasta 25 según cuántas palabras del cliente nombra.
 *   3. Montos (al centavo): cierra una factura o toda la deuda 30; una combinación de 2 a 4 facturas que suma exacto 25; menos que la deuda 5.
 *      Si el monto cierra justo en un solo cliente: 15 más.
 *   Confianza alta: 80 puntos o más y 30 de ventaja sobre el segundo. Media: 40 y 15 de ventaja. Si no, baja (queda para elegir a mano).
 */
final class Asignador
{
    public const ALTA = 'A';
    public const MEDIA = 'M';
    public const BAJA = 'B';
    public const NOMBRES = [self::ALTA => 'Alta', self::MEDIA => 'Media', self::BAJA => 'Baja'];

    private const MAX_FACTURAS_COMBINAR = 20;
    /** Palabras que se escriben en el concepto de una transferencia y no dicen de quién es. */
    private const RELLENO = ['cuenta', 'cta', 'cte', 'pago', 'pagos', 'transferencia', 'transf', 'saldo', 'factura', 'facturas', 'fc', 'fact', 'deuda', 'por', 'para', 'a', 'en',
        'varios', 'mercado', 'pagado', 'cancelacion', 'cancela', 'abono', 'entrega', 'seña', 'sena', 'resto', 'parte', 'total', 'mes', 'cuota', 'con', 'su', 'mi'];

    /** La clave con que se recuerda al pagador: 'D:' + los números del documento (CUIT, CUIL o DNI) o 'N:' + el nombre normalizado. '' si no hay ninguno. */
    public static function clavePagador(string $nombre, string $doc): string
    {
        $num = self::numeros($doc);
        if (strlen($num) >= 7) {
            return 'D:' . $num;
        }
        $n = Coincidencias::normalizar($nombre);
        return $n !== '' ? 'N:' . $n : '';
    }

    public static function numeros(string $t): string
    {
        return preg_replace('/\D+/', '', $t) ?? '';
    }

    /**
     * Propuesta para un ingreso.
     * @param array{monto:float|string,pagador?:string,pagador_doc?:string,descripcion?:string} $ingreso
     * @param array<int,int> $memoria cliente => veces que este pagador pagó por él
     * @param array<int,array{codigo:int,razon_social:string,nombre_fantasia?:string,cuit?:string|int|null,facturas:array<int,array{id:int,saldo:float|string,fecha?:string}>}> $clientes por código
     * @return array{cliente:?int,confianza:string,puntos:int,motivos:string[],imputar:array<int,float>,anticipo:float,candidatos:array<int,array{codigo:int,puntos:int,motivos:string[]}>}
     */
    public static function proponer(array $ingreso, array $memoria, array $clientes): array
    {
        $monto = self::centavos($ingreso['monto']);
        $doc = self::numeros((string) ($ingreso['pagador_doc'] ?? ''));
        $cuitDesc = \App\Modules\Conciliacion\Emparejador::cuit((string) ($ingreso['descripcion'] ?? ''));
        $palPagador = Coincidencias::palabras((string) ($ingreso['pagador'] ?? ''));
        $clavePagador = Coincidencias::normalizar((string) ($ingreso['pagador'] ?? ''));
        $palDesc = array_values(array_diff(Coincidencias::palabras((string) ($ingreso['descripcion'] ?? '')), self::RELLENO));
        $totalMemoria = array_sum($memoria);

        $res = [];
        $exactos = [];
        foreach ($clientes as $cod => $c) {
            $cod = (int) $cod;
            $pts = 0.0;
            $mot = [];
            $plan = null; // facturas que cierra justo
            // 1. memoria
            if (($memoria[$cod] ?? 0) > 0 && $totalMemoria > 0) {
                $pts += max(25.0, 50.0 * $memoria[$cod] / $totalMemoria);
                $mot[] = 'Este pagador ya pagó por este cliente (' . $memoria[$cod] . ($memoria[$cod] === 1 ? ' vez' : ' veces') . ')';
            }
            // 2. documento y nombre
            $cuit = self::numeros((string) ($c['cuit'] ?? ''));
            $mismoDoc = strlen($doc) >= 7 && ($doc === $cuit || (strlen($doc) <= 8 && substr($cuit, 2, 8) === str_pad($doc, 8, '0', STR_PAD_LEFT))); // DNI dentro del CUIT
            if (strlen($cuit) === 11 && ($mismoDoc || $cuitDesc === $cuit)) {
                $pts += 80;
                $mot[] = $cuitDesc === $cuit ? 'El CUIT del cliente está en la descripción' : 'El documento del pagador es el del cliente';
            }
            $cc = ['claves' => [], 'palabras' => [Coincidencias::palabras((string) $c['razon_social']), Coincidencias::palabras((string) ($c['nombre_fantasia'] ?? ''))]];
            if ($palPagador !== []) {
                $sim = Coincidencias::puntaje($palPagador, $clavePagador, $cc);
                if ($sim >= Coincidencias::PARECIDO_MINIMO) {
                    $pts += round(40 * $sim);
                    $mot[] = 'El pagador se llama parecido al cliente';
                }
            }
            if ($palDesc !== []) {
                $mejor = 0.0;
                foreach ($cc['palabras'] as $cpal) {
                    $cpal = array_values(array_filter($cpal, static fn ($p) => strlen($p) >= 3));
                    if ($cpal === []) {
                        continue;
                    }
                    $esta = count(array_filter($cpal, static fn ($p) => in_array($p, $palDesc, true)));
                    $mejor = max($mejor, $esta / count($cpal));
                }
                if ($mejor > 0) {
                    $pts += round(25 * $mejor);
                    $mot[] = 'La descripción nombra al cliente';
                }
            }
            // 3. montos
            $facturas = array_values($c['facturas']);
            usort($facturas, static fn ($a, $b) => [(string) ($a['fecha'] ?? ''), (int) $a['id']] <=> [(string) ($b['fecha'] ?? ''), (int) $b['id']]);
            $deuda = array_sum(array_map(static fn ($f) => self::centavos($f['saldo']), $facturas));
            if ($monto > 0 && $deuda > 0) {
                foreach ($facturas as $f) {
                    if (self::centavos($f['saldo']) === $monto) {
                        $plan = [(int) $f['id'] => $monto];
                        break;
                    }
                }
                if ($plan !== null) {
                    $pts += 30;
                    $mot[] = count($facturas) === 1 ? 'El monto cancela toda la deuda' : 'El monto cierra justo una factura';
                } elseif ($deuda === $monto) {
                    $plan = [];
                    foreach ($facturas as $f) {
                        $plan[(int) $f['id']] = self::centavos($f['saldo']);
                    }
                    $pts += 30;
                    $mot[] = 'El monto cancela toda la deuda';
                } elseif (($comb = self::combinacion($facturas, $monto)) !== null) {
                    $plan = $comb;
                    $pts += 25;
                    $mot[] = 'El monto suma justo ' . count($comb) . ' facturas';
                } elseif ($monto < $deuda) {
                    $pts += 5;
                    $mot[] = 'Debe más que el monto (pago a cuenta)';
                }
            }
            if ($plan !== null) {
                $exactos[] = $cod;
            }
            if ($pts > 0) {
                $res[$cod] = ['codigo' => $cod, 'puntos' => (int) round($pts), 'motivos' => $mot, 'plan' => $plan, 'facturas' => $facturas];
            }
        }
        if (count($exactos) === 1 && isset($res[$exactos[0]])) {
            $res[$exactos[0]]['puntos'] += 15;
            $res[$exactos[0]]['motivos'][] = 'Es el único cliente en el que el monto cierra justo';
        }
        uasort($res, static fn ($a, $b) => [$b['puntos'], $a['codigo']] <=> [$a['puntos'], $b['codigo']]);
        $lista = array_values($res);
        $top = $lista[0] ?? null;
        $segundo = $lista[1]['puntos'] ?? 0;
        $conf = self::BAJA;
        if ($top !== null && $top['puntos'] >= 80 && $top['puntos'] - $segundo >= 30) {
            $conf = self::ALTA;
        } elseif ($top !== null && $top['puntos'] >= 40 && $top['puntos'] - $segundo >= 15) {
            $conf = self::MEDIA;
        }
        $candidatos = array_map(static fn ($x) => ['codigo' => $x['codigo'], 'puntos' => $x['puntos'], 'motivos' => $x['motivos']], array_slice($lista, 0, 3));
        if ($conf === self::BAJA || $top === null) {
            return ['cliente' => null, 'confianza' => self::BAJA, 'puntos' => (int) ($top['puntos'] ?? 0), 'motivos' => $top['motivos'] ?? [], 'imputar' => [], 'anticipo' => round($monto / 100, 2),
                'candidatos' => $candidatos];
        }
        $imputar = $top['plan'] ?? self::porAntiguedad($top['facturas'], $monto);
        $usado = array_sum($imputar);
        return ['cliente' => $top['codigo'], 'confianza' => $conf, 'puntos' => $top['puntos'], 'motivos' => $top['motivos'],
            'imputar' => array_map(static fn ($v) => round($v / 100, 2), $imputar), 'anticipo' => round(max(0, $monto - $usado) / 100, 2), 'candidatos' => $candidatos];
    }

    /**
     * Reparte el monto entre las facturas, de la más vieja a la más nueva. @param array<int,array{id:int,saldo:float|string,fecha?:string}> $facturas
     * @return array<int,int> id => centavos
     */
    public static function porAntiguedad(array $facturas, int $centavos): array
    {
        usort($facturas, static fn ($a, $b) => [(string) ($a['fecha'] ?? ''), (int) $a['id']] <=> [(string) ($b['fecha'] ?? ''), (int) $b['id']]);
        $out = [];
        foreach ($facturas as $f) {
            if ($centavos <= 0) {
                break;
            }
            $v = min($centavos, self::centavos($f['saldo']));
            if ($v > 0) {
                $out[(int) $f['id']] = $v;
                $centavos -= $v;
            }
        }
        return $out;
    }

    /**
     * De 2 a 4 facturas que sumen justo el monto (las más viejas primero; mira las 20 más viejas). @param array<int,array{id:int,saldo:float|string}> $facturas ordenadas
     * @return array<int,int>|null id => centavos
     */
    public static function combinacion(array $facturas, int $monto): ?array
    {
        $f = array_slice(array_values($facturas), 0, self::MAX_FACTURAS_COMBINAR);
        $v = array_map(static fn ($x) => self::centavos($x['saldo']), $f);
        $n = count($f);
        for ($k = 2; $k <= min(4, $n); $k++) {
            $sel = self::buscar($v, $monto, $k, 0, []);
            if ($sel !== null) {
                $out = [];
                foreach ($sel as $i) {
                    $out[(int) $f[$i]['id']] = $v[$i];
                }
                return $out;
            }
        }
        return null;
    }

    /** @param int[] $v @param int[] $elegidos @return int[]|null */
    private static function buscar(array $v, int $resto, int $faltan, int $desde, array $elegidos): ?array
    {
        if ($faltan === 0) {
            return $resto === 0 ? $elegidos : null;
        }
        for ($i = $desde, $n = count($v); $i <= $n - $faltan; $i++) {
            if ($v[$i] <= 0 || $v[$i] > $resto) {
                continue;
            }
            $r = self::buscar($v, $resto - $v[$i], $faltan - 1, $i + 1, [...$elegidos, $i]);
            if ($r !== null) {
                return $r;
            }
        }
        return null;
    }

    public static function centavos(float|int|string $v): int
    {
        return (int) round((float) $v * 100);
    }
}
