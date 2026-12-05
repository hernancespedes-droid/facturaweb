<?php
declare(strict_types=1);

namespace App\Modules\Conciliacion;

use App\Core\Valida;
use App\Modules\FacturacionMasiva\Coincidencias;

/**
 * Lógica pura de la conciliación (0.81.0): qué gasto del banco es cada renglón, qué CUIT trae y con qué movimiento del sistema se corresponde.
 * DECISIÓN D-202: el emparejamiento es en el código, sin IA (no gasta lecturas): el importe tiene que ser igual al centavo; suman la cercanía de la fecha
 * (el banco acredita después: hasta 10 días después o 5 antes), el CUIT de la descripción y el nombre parecido. Cada movimiento del sistema se usa una vez
 * (se asigna de mayor a menor puntaje). Es «segura» la propuesta con 50 puntos o más que no compite con otra parecida: esas se confirman todas juntas.
 */
final class Emparejador
{
    public const DIAS_DESPUES = 10;
    public const DIAS_ANTES = 5;
    public const SEGURA = 50;

    /** DECISIÓN D-203: gastos e impuestos del banco que se reconocen solos por la descripción (el usuario puede cambiarlos y se recuerda). */
    public const CATEGORIAS = [
        'comision' => 'Comisiones y mantenimiento',
        'impuesto_cheque' => 'Impuesto a los débitos y créditos (Ley 25.413)',
        'iva' => 'IVA del banco',
        'percepcion' => 'Percepciones y retenciones (IVA, IIBB, SIRCREB)',
        'intereses' => 'Intereses',
        'sellos' => 'Impuesto de sellos',
        'otro_gasto' => 'Otro gasto del banco',
    ];

    /** @var array<string,string> expresión (sobre la descripción normalizada) => categoría, en orden: gana la primera */
    private const REGLAS = [
        '/\b(ley 25 ?413|imp(uesto)? (s )?(deb|cred|db|cr)|impuesto (a los )?debitos|idcb|imp dbcr|imp ley|dbcr)/' => 'impuesto_cheque',
        '/\b(percep|perc|retencion|ret|sircreb|iibb|ingresos brutos|rg 2408|rg 4815|rg 5617)\b/' => 'percepcion',
        '/\b(sellos)\b/' => 'sellos',
        '/\b(i ?v ?a|iva)\b/' => 'iva',
        '/\b(interes|intereses)\b/' => 'intereses',
        '/\b(comision|comisiones|com|mantenimiento|mant|cargo|cargos|gasto|gastos|serv|servicio|paquete|cuota|costo)\b/' => 'comision',
    ];

    /** La categoría de gasto del banco que corresponde a la descripción, o '' si parece un movimiento comercial (transferencia, depósito, cheque…). */
    public static function categoria(string $descripcion): string
    {
        $n = Coincidencias::normalizar($descripcion);
        if (preg_match('/\b(transf|transferencia|deposito|cheque|acredit|debin|pago a proveedor|haberes|echeq|cobranza|recaudacion|liquidacion)/', $n) === 1
            && preg_match('/\b(comision|com|iva|imp|impuesto|ley 25)/', $n) !== 1) {
            return '';
        }
        foreach (self::REGLAS as $re => $cat) {
            if (preg_match($re, $n) === 1) {
                return $cat;
            }
        }
        return '';
    }

    /** El primer CUIT válido de la descripción (con o sin guiones), o ''. */
    public static function cuit(string $descripcion): string
    {
        if (preg_match_all('/(?<!\d)(2[0347]|3[034])-?(\d{8})-?(\d)(?!\d)/', $descripcion, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $x) {
                $c = $x[1] . $x[2] . $x[3];
                if (Valida::cuit($c)) {
                    return $c;
                }
            }
        }
        return '';
    }

    /** La clave para recordar lo que se eligió: la descripción sin números (sin fechas, CBU ni referencias), así sirve para el mes que viene. */
    public static function clave(string $descripcion): string
    {
        $n = Coincidencias::normalizar(preg_replace('/\d+/', ' ', $descripcion) ?? $descripcion);
        return mb_substr(trim(preg_replace('/\s+/', ' ', $n) ?? $n), 0, 150);
    }

    /**
     * Puntaje de un renglón del banco contra un movimiento del sistema (0 = no puede ser).
     * @param array{fecha:string,importe:float|string,descripcion:string,cuit?:string} $mov
     * @param array{fecha:string,importe:float|string,cuit?:string,nombre?:string} $cand
     */
    public static function puntaje(array $mov, array $cand): float
    {
        if (abs(round((float) $mov['importe'] - (float) $cand['importe'], 2)) >= 0.01) {
            return 0.0;
        }
        $dias = (int) round(((int) strtotime((string) $mov['fecha']) - (int) strtotime((string) $cand['fecha'])) / 86400);
        if ($dias > self::DIAS_DESPUES || -$dias > self::DIAS_ANTES) {
            return 0.0;
        }
        $p = 60 - ($dias >= 0 ? 3 * $dias : 6 * -$dias);
        $cuitMov = (string) ($mov['cuit'] ?? '');
        $cuitCand = preg_replace('/\D/', '', (string) ($cand['cuit'] ?? '')) ?? '';
        if ($cuitMov !== '' && $cuitCand !== '') {
            $p += $cuitMov === $cuitCand ? 35 : -15;
        }
        $nombre = (string) ($cand['nombre'] ?? '');
        if ($nombre !== '') {
            $pal = Coincidencias::palabras($nombre);
            $palMov = Coincidencias::palabras((string) $mov['descripcion']);
            $comunes = $pal !== [] ? count(array_filter($pal, static fn ($w) => strlen($w) >= 3 && in_array($w, $palMov, true))) / count($pal) : 0.0;
            $p += (int) round(25 * $comunes);
        }
        return (float) max(1, min(100, $p));
    }

    /**
     * Asigna a cada renglón del banco el mejor movimiento del sistema (cada uno se usa una vez).
     * @param array<int,array<string,mixed>> $movs  por id: fecha, importe, descripcion, cuit
     * @param array<string,array<string,mixed>> $cands por clave «origen:id»: fecha, importe, cuit, nombre
     * @return array<int,array{clave:string,puntaje:float,segura:bool,otras:string[]}> por id del renglón
     */
    public static function asignar(array $movs, array $cands): array
    {
        $pares = [];
        $porMov = [];
        $porCand = [];
        foreach ($movs as $id => $m) {
            foreach ($cands as $k => $c) {
                if (((float) $m['importe'] > 0) !== ((float) $c['importe'] > 0)) {
                    continue;
                }
                $p = self::puntaje($m, $c);
                if ($p > 0) {
                    $pares[] = [$id, $k, $p];
                    $porMov[$id][] = $p;
                    $porCand[$k][] = $p;
                }
            }
        }
        usort($pares, static fn ($a, $b) => $b[2] <=> $a[2] ?: ((string) $movs[$a[0]]['fecha'] <=> (string) $movs[$b[0]]['fecha']));
        $out = [];
        $usado = [];
        foreach ($pares as [$id, $k, $p]) {
            if (isset($out[$id]) || isset($usado[$k])) {
                continue;
            }
            $usado[$k] = true;
            // compite si hay otra opción a menos de 15 puntos, del lado del banco o del lado del sistema
            $compite = static function (array $lista) use ($p): bool {
                $cerca = array_filter($lista, static fn ($x) => $x >= $p - 15);
                return count($cerca) > 1;
            };
            $out[$id] = ['clave' => (string) $k, 'puntaje' => $p, 'segura' => $p >= self::SEGURA && !$compite($porMov[$id]) && !$compite($porCand[$k]), 'otras' => []];
        }
        foreach ($pares as [$id, $k, $p]) {
            if (isset($out[$id]) && $out[$id]['clave'] !== $k && count($out[$id]['otras']) < 5) {
                $out[$id]['otras'][] = (string) $k;
            }
        }
        return $out;
    }
}
