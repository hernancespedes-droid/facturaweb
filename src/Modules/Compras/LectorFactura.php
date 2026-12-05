<?php
declare(strict_types=1);

namespace App\Modules\Compras;

use App\Core\Ia;
use App\Core\Valida;
use App\Modules\FacturacionMasiva\LectorFoto;

/**
 * «Subir facturas de compra» (0.74.0): lee con IA una foto o un PDF de una factura de proveedor y devuelve lo que se necesita para cargar la compra:
 * emisor (CUIT y nombre), tipo, letra, punto de venta, número, fecha, CAE, neto e IVA por alícuota, no gravado, exento, percepciones, total y renglones.
 * Nada se graba por lo que leyó la IA: queda en la bandeja (compras_subidas.lectura) y se abre la carga de la compra para revisarlo (D-173).
 * Los renglones quedan guardados para «Cargar stock desde una imagen».
 */
final class LectorFactura
{
    public const PDF_MAX = 10 * 1024 * 1024;

    /** @var null|callable para pruebas (mismo formato que Ia::$transporte) */
    public static $transporte = null;

    /**
     * @return array<string,mixed> la lectura normalizada (ver normalizar())
     */
    public function leer(string $bytes, string $mime, string $nombre = 'factura'): array
    {
        if (!Ia::disponible()) {
            throw new \RuntimeException('La lectura con IA no está activada en esta instalación: cargá la compra a mano.');
        }
        if (Ia::modo() === 'simulado') {
            return self::normalizar(self::ejemplo());
        }
        if ($mime === 'application/pdf') {
            if (strlen($bytes) > self::PDF_MAX) {
                throw new \RuntimeException('El PDF es muy pesado para leerlo (hasta 10 MB).');
            }
            $bloque = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)]];
        } else {
            $tmp = (string) tempnam(sys_get_temp_dir(), 'fwf');
            file_put_contents($tmp, $bytes);
            try {
                [$mime, $bytes] = LectorFoto::preparar($tmp, $nombre);
            } finally {
                @unlink($tmp);
            }
            $bloque = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]];
        }
        try {
            $texto = Ia::preguntar(self::instrucciones(), [$bloque, ['type' => 'text', 'text' => 'Leé este comprobante y devolvé solo el JSON pedido.']], 4000, self::$transporte, 'compras_subir');
        } catch (\App\Core\IaSinCredito $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('No se pudo leer la factura (' . rtrim(lcfirst($e->getMessage()), '.') . ').');
        }
        $d = Ia::json($texto);
        if ($d === null) {
            throw new \RuntimeException('No se pudo entender la lectura de la factura. Probá de nuevo o con una foto más clara.');
        }
        return self::normalizar($d);
    }

    /**
     * Lo que devolvió la IA, controlado y con los tipos de la web. Lo que no cierra queda en «notas» para mostrarlo al cargar.
     * @param array<string,mixed> $d
     * @return array{cuit:string,proveedor:string,receptor:string,tipo:string,letra:string,punto_venta:int,numero:int,fecha:string,cae:string,vence:string,
     *   neto:array<string,float>,iva:array<string,float>,no_gravado:float,exento:float,percepciones:array<int,array{tipo:string,detalle:string,importe:float}>,
     *   total:float,moneda:string,items:array<int,array{codigo:string,descripcion:string,cantidad:float,unitario:float,total:float}>,notas:string[],es_factura:bool}
     */
    public static function normalizar(array $d): array
    {
        $txt = static fn ($v, int $max = 120): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
        $num = static function ($v): float {
            if (is_int($v) || is_float($v)) {
                return round((float) $v, 2);
            }
            $s = trim((string) (is_scalar($v) ? $v : ''));
            if ($s === '') {
                return 0.0;
            }
            if (preg_match('/^-?\d+(\.\d+)?$/', $s) === 1) {
                return round((float) $s, 2);
            }
            return round((float) (Valida::decimal($s) ?? 0), 2);
        };
        $digitos = static fn ($v): string => preg_replace('/\D/', '', is_scalar($v) ? (string) $v : '') ?? '';
        $notas = [];
        foreach ((array) ($d['notas'] ?? []) as $n) {
            if (is_scalar($n) && trim((string) $n) !== '') {
                $notas[] = $txt($n, 200);
            }
        }

        $tipo = strtoupper($txt($d['tipo'] ?? ''));
        $tipo = ['FACTURA' => 'FC', 'NOTA DE CREDITO' => 'NC', 'NOTA DE CRÉDITO' => 'NC', 'NOTA DE DEBITO' => 'ND', 'NOTA DE DÉBITO' => 'ND', 'TIQUE' => 'TQ', 'TICKET' => 'TQ'][$tipo] ?? $tipo;
        if (!in_array($tipo, ['FC', 'NC', 'ND', 'TQ'], true)) {
            $tipo = 'FC';
            $notas[] = 'No se pudo leer el tipo de comprobante: se propuso factura.';
        }
        $letra = strtoupper($txt($d['letra'] ?? '', 1));
        if (!in_array($letra, ComprasService::LETRAS, true)) {
            $letra = '';
            $notas[] = 'No se pudo leer la letra del comprobante.';
        }
        $cuit = $digitos($d['cuit_emisor'] ?? '');
        if ($cuit !== '' && !Valida::cuit($cuit)) {
            $notas[] = 'El CUIT del emisor leído (' . $cuit . ') no es válido: revisalo.';
            $cuit = '';
        }
        $fecha = $txt($d['fecha'] ?? '', 10);
        $fecha = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) === 1 && strtotime($fecha) !== false ? $fecha : '';
        $vence = $txt($d['vencimiento_pago'] ?? '', 10);
        $vence = preg_match('/^\d{4}-\d{2}-\d{2}$/', $vence) === 1 && strtotime($vence) !== false ? $vence : '';

        $neto = [];
        $iva = [];
        foreach ((array) ($d['alicuotas'] ?? []) as $a) {
            if (!is_array($a)) {
                continue;
            }
            $k = str_replace(',', '.', rtrim(rtrim(number_format($num($a['alicuota'] ?? 0), 2, '.', ''), '0'), '.'));
            if (!isset(ComprasService::ALICUOTAS[$k])) {
                if ($num($a['neto'] ?? 0) != 0.0) {
                    $notas[] = 'Una alícuota de IVA leída (' . $k . ' %) no es de las habituales: revisala.';
                }
                continue;
            }
            $neto[$k] = ($neto[$k] ?? 0) + $num($a['neto'] ?? 0);
            $iva[$k] = ($iva[$k] ?? 0) + $num($a['iva'] ?? 0);
        }
        $perc = [];
        foreach ((array) ($d['percepciones'] ?? []) as $p) {
            if (!is_array($p) || $num($p['importe'] ?? 0) == 0.0) {
                continue;
            }
            $t = strtoupper($txt($p['tipo'] ?? '', 4));
            $perc[] = ['tipo' => isset(ComprasService::TRIBUTOS[$t]) ? $t : 'OTR', 'detalle' => $txt($p['detalle'] ?? '', 60), 'importe' => $num($p['importe'])];
        }
        $items = [];
        foreach ((array) ($d['renglones'] ?? []) as $it) {
            if (!is_array($it) || $txt($it['descripcion'] ?? '') === '') {
                continue;
            }
            $items[] = ['codigo' => $txt($it['codigo'] ?? '', 40), 'descripcion' => $txt($it['descripcion'] ?? '', 200), 'cantidad' => $num($it['cantidad'] ?? 0),
                'unitario' => $num($it['precio_unitario'] ?? 0), 'total' => $num($it['total'] ?? 0)];
            if (count($items) >= 200) {
                break;
            }
        }
        $out = [
            'cuit' => $cuit, 'proveedor' => $txt($d['razon_social_emisor'] ?? '', 120), 'receptor' => $digitos($d['cuit_receptor'] ?? ''),
            'tipo' => $tipo, 'letra' => $letra, 'punto_venta' => max(0, min(99999, (int) $digitos($d['punto_venta'] ?? ''))),
            'numero' => max(0, min(99999999, (int) $digitos($d['numero'] ?? ''))), 'fecha' => $fecha, 'cae' => substr($digitos($d['cae'] ?? ''), 0, 14), 'vence' => $vence,
            'neto' => $neto, 'iva' => $iva, 'no_gravado' => $num($d['no_gravado'] ?? 0), 'exento' => $num($d['exento'] ?? 0), 'percepciones' => $perc,
            'total' => $num($d['total'] ?? 0), 'moneda' => strtoupper($txt($d['moneda'] ?? 'ARS', 3)) ?: 'ARS', 'items' => $items, 'notas' => $notas,
            'es_factura' => ($d['es_comprobante'] ?? true) !== false,
        ];
        // control: lo leído tiene que sumar el total impreso (si no, se avisa; no se corrige solo)
        $suma = array_sum($neto) + array_sum($iva) + $out['no_gravado'] + $out['exento'] + array_sum(array_column($perc, 'importe'));
        if ($out['total'] > 0 && ($neto !== [] || $out['no_gravado'] > 0 || $out['exento'] > 0) && abs($suma - $out['total']) > 1) {
            $out['notas'][] = 'Lo leído suma $ ' . number_format($suma, 2, ',', '.') . ' y el total impreso es $ ' . number_format($out['total'], 2, ',', '.') . ': revisá los importes.';
        }
        if (!$out['es_factura']) {
            $out['notas'][] = 'La IA no reconoce el archivo como un comprobante de compra.';
        }
        return $out;
    }

    private static function instrucciones(): string
    {
        return <<<'TXT'
Sos un asistente contable argentino. Te pasan la foto o el PDF de un comprobante que RECIBIÓ una empresa de un proveedor (factura, nota de crédito, nota de débito o tique).
Devolvé SOLO un JSON, sin texto alrededor, con esta forma:
{"es_comprobante":true,"razon_social_emisor":"...","cuit_emisor":"30712345671","cuit_receptor":"...","tipo":"FC","letra":"A","punto_venta":3,"numero":14587,
 "fecha":"2026-12-01","cae":"...","vencimiento_pago":"","moneda":"ARS",
 "alicuotas":[{"alicuota":21,"neto":100000.00,"iva":21000.00}],"no_gravado":0,"exento":0,
 "percepciones":[{"tipo":"IIBB","detalle":"Buenos Aires","importe":3000.00}],"total":124000.00,
 "renglones":[{"codigo":"","descripcion":"...","cantidad":2,"precio_unitario":50000.00,"total":100000.00}],"notas":[]}

Reglas:
- El emisor es quien vende (arriba, con su CUIT, ingresos brutos e inicio de actividades); el receptor es el cliente («Señor/es», «Razón social del cliente»). No los confundas.
- tipo: FC factura, NC nota de crédito, ND nota de débito, TQ tique. letra: la del recuadro (A, B, C o M). punto_venta y numero: los del «Comp. Nro» (0003-00014587 → 3 y 14587).
- fecha: la de emisión, en formato AAAA-MM-DD. vencimiento_pago: si figura, igual formato; si no, "".
- Importes: números con punto decimal y sin separador de miles (124.000,50 → 124000.50).
- alicuotas: el neto gravado y el IVA de cada alícuota (21, 10.5, 27, 5, 2.5) tal como figuran. En factura B o C el IVA no está discriminado: alicuotas vacío y el total en "total".
- percepciones: tipo "IVA" (percepción de IVA), "IIBB" (ingresos brutos, con la provincia en detalle), "GAN" (ganancias), "MUN" (tasa municipal) u "OTR" (impuestos internos y otros).
- renglones: los ítems de la factura con código (si tiene), descripción, cantidad, precio unitario y total del renglón, sin IVA en la A y como figuran en la B o C. Hasta 200.
- notas: lo que esté borroso, tachado o dudoso, en pocas palabras. Si no es un comprobante de compra, "es_comprobante": false.
- No inventes datos: si algo no se lee, dejalo vacío ("" o 0) y avisalo en notas.
TXT;
    }

    /** El ejemplo del modo simulado: una factura A con dos alícuotas, una percepción y dos renglones. @return array<string,mixed> */
    public static function ejemplo(): array
    {
        return [
            'es_comprobante' => true, 'razon_social_emisor' => 'DISTRIBUIDORA EJEMPLO SA', 'cuit_emisor' => '30712345671', 'cuit_receptor' => '',
            'tipo' => 'FC', 'letra' => 'A', 'punto_venta' => 3, 'numero' => 14587, 'fecha' => date('Y-m-d'), 'cae' => '75123456789012', 'vencimiento_pago' => '', 'moneda' => 'ARS',
            'alicuotas' => [['alicuota' => 21, 'neto' => 100000, 'iva' => 21000], ['alicuota' => 10.5, 'neto' => 20000, 'iva' => 2100]],
            'no_gravado' => 0, 'exento' => 0, 'percepciones' => [['tipo' => 'IIBB', 'detalle' => 'Buenos Aires', 'importe' => 3000]], 'total' => 146100,
            'renglones' => [['codigo' => 'YER500', 'descripcion' => 'Yerba mate 500 g', 'cantidad' => 40, 'precio_unitario' => 2500, 'total' => 100000],
                ['codigo' => '', 'descripcion' => 'Galletitas surtidas x 12', 'cantidad' => 10, 'precio_unitario' => 2000, 'total' => 20000]],
            'notas' => [],
        ];
    }
}
