<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Ia;
use App\Core\Valida;
use App\Modules\FacturacionMasiva\LectorFoto;

/**
 * Cargar stock desde una imagen (0.76.0, módulo stock_imagen): lee con IA la foto o el PDF de un remito, una factura, una nota de pedido,
 * una planilla de conteo o una lista escrita a mano y devuelve los renglones (código, código de barras, descripción, cantidad, bultos, costo).
 * Pasa siempre por Core\Ia. Nada se mueve por lo que leyó: los renglones van a la grilla de revisión (StockImagenService) y el usuario elige
 * cada artículo (D-186). Las imágenes no se guardan (como en «Facturar desde una foto», D-165).
 */
final class LectorStock
{
    public const MAX_ARCHIVOS = 5;
    private const PDF_MAX = 10 * 1024 * 1024;

    /** @var null|callable para pruebas (el mismo formato que Ia::$transporte) */
    public static $transporte = null;

    /**
     * @param array<int,array{bytes:string,mime:string,nombre:string}> $archivos las páginas (fotos o PDF) de un mismo documento
     * @return array{documento:string,proveedor:string,numero:string,fecha:string,con_iva:bool,items:array<int,array{codigo:string,barras:string,descripcion:string,cantidad:float,bultos:bool,costo:float}>,notas:string[]}
     */
    public function leer(array $archivos): array
    {
        if (!Ia::disponible()) {
            throw new \RuntimeException('La lectura con IA no está activada en esta instalación.');
        }
        if ($archivos === []) {
            throw new \RuntimeException('Elegí al menos una foto o un PDF.');
        }
        if (count($archivos) > self::MAX_ARCHIVOS) {
            throw new \RuntimeException('Hasta ' . self::MAX_ARCHIVOS . ' fotos o PDF por vez (las páginas de un mismo remito o lista).');
        }
        if (Ia::modo() === 'simulado') {
            return self::normalizar(self::ejemplo());
        }
        $bloques = [];
        foreach ($archivos as $a) {
            if ($a['mime'] === 'application/pdf') {
                if (strlen($a['bytes']) > self::PDF_MAX) {
                    throw new \RuntimeException('El PDF «' . $a['nombre'] . '» es muy pesado para leerlo (hasta 10 MB).');
                }
                $bloques[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($a['bytes'])]];
                continue;
            }
            $tmp = (string) tempnam(sys_get_temp_dir(), 'fws');
            file_put_contents($tmp, $a['bytes']);
            try {
                [$mime, $bytes] = LectorFoto::preparar($tmp, $a['nombre']);
            } finally {
                @unlink($tmp);
            }
            $bloques[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]];
        }
        $bloques[] = ['type' => 'text', 'text' => count($archivos) > 1 ? 'Son las páginas de un mismo documento, en orden. Devolvé solo el JSON pedido.' : 'Devolvé solo el JSON pedido.'];
        try {
            $texto = Ia::preguntar(self::instrucciones(), $bloques, 8000, self::$transporte, 'stock_imagen');
        } catch (\App\Core\IaSinCredito $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('No se pudo leer la imagen (' . rtrim(lcfirst($e->getMessage()), '.') . ').');
        }
        $d = Ia::json($texto);
        if ($d === null) {
            throw new \RuntimeException('No se pudo entender la lectura. Probá de nuevo o con una foto más clara.');
        }
        return self::normalizar($d);
    }

    /**
     * Lo que devolvió la IA, controlado: sin renglones vacíos ni cantidades raras; lo dudoso queda en notas.
     * @param array<string,mixed> $d
     * @return array{documento:string,proveedor:string,numero:string,fecha:string,con_iva:bool,items:array<int,array{codigo:string,barras:string,descripcion:string,cantidad:float,bultos:bool,costo:float}>,notas:string[]}
     */
    public static function normalizar(array $d): array
    {
        $txt = static fn ($v, int $max = 120): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
        $num = static function ($v): float {
            if (is_int($v) || is_float($v)) {
                return (float) $v;
            }
            $s = trim((string) (is_scalar($v) ? $v : ''));
            if ($s === '') {
                return 0.0;
            }
            return preg_match('/^-?\d+(\.\d+)?$/', $s) === 1 ? (float) $s : (float) (Valida::decimal($s) ?? 0);
        };
        $notas = [];
        foreach ((array) ($d['notas'] ?? []) as $n) {
            if (is_scalar($n) && trim((string) $n) !== '') {
                $notas[] = $txt($n, 200);
            }
        }
        $items = [];
        foreach ((array) ($d['renglones'] ?? []) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $desc = $txt($it['descripcion'] ?? '');
            $cod = $txt($it['codigo'] ?? '', 40);
            $barras = preg_replace('/\D/', '', $txt($it['codigo_barras'] ?? '', 20)) ?? '';
            if ($desc === '' && $cod === '' && $barras === '') {
                continue;
            }
            $cant = round($num($it['cantidad'] ?? 0), 3);
            if ($cant < 0 || $cant > 999999) {
                $notas[] = 'La cantidad de «' . ($desc !== '' ? $desc : $cod) . '» no se entendió: completala.';
                $cant = 0.0;
            }
            $costo = round($num($it['costo_unitario'] ?? 0), 4);
            $items[] = ['codigo' => $cod, 'barras' => strlen($barras) >= 8 ? $barras : '', 'descripcion' => $desc, 'cantidad' => $cant,
                'bultos' => in_array(mb_strtolower($txt($it['unidad'] ?? '', 20)), ['bultos', 'bulto', 'cajas', 'caja'], true), 'costo' => $costo > 0 && $costo < 99999999999 ? $costo : 0.0];
            if (count($items) >= 300) {
                $notas[] = 'Se leyeron los primeros 300 renglones.';
                break;
            }
        }
        if ($items === []) {
            $notas[] = 'No se encontraron renglones con artículos.';
        }
        $doc = mb_strtolower($txt($d['documento'] ?? '', 20));
        $fecha = $txt($d['fecha'] ?? '', 10);
        return [
            'documento' => in_array($doc, ['remito', 'factura', 'pedido', 'conteo', 'lista'], true) ? $doc : 'lista',
            'proveedor' => $txt($d['proveedor'] ?? ''),
            'numero' => $txt($d['numero'] ?? '', 30),
            'fecha' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) === 1 ? $fecha : '',
            'con_iva' => (bool) ($d['costos_con_iva'] ?? false),
            'items' => $items,
            'notas' => array_values(array_unique($notas)),
        ];
    }

    private static function instrucciones(): string
    {
        return <<<'TXT'
Sos un asistente de un comercio argentino. Te pasan la foto o el PDF de un documento con mercadería: un remito, una factura de compra, una nota de pedido,
una planilla de conteo de inventario o una lista escrita a mano. Hay que cargar esas cantidades al stock.
Devolvé SOLO un JSON, sin texto alrededor, con esta forma:
{"documento":"remito","proveedor":"...","numero":"0001-00001234","fecha":"2026-12-01","costos_con_iva":false,
 "renglones":[{"codigo":"YER500","codigo_barras":"7790000000000","descripcion":"Yerba mate 500 g","cantidad":12,"unidad":"unidades","costo_unitario":2500.00}],
 "notas":[]}

Reglas:
- documento: remito, factura, pedido, conteo o lista.
- renglones: uno por artículo, en el orden del documento. codigo: el código del artículo tal como figura (del proveedor o interno); codigo_barras: el EAN si se ve; si no, "".
- cantidad: la cantidad recibida o contada (número con punto decimal, sin separador de miles). Si dice «cajas» o «bultos», unidad "bultos"; si no, "unidades".
- costo_unitario: el precio unitario si figura (sin IVA en una factura A); si no figura, 0. costos_con_iva: true si los precios incluyen IVA (factura B o C, lista de precios final).
- No sumes renglones de subtotales, fletes, descuentos ni totales.
- notas: lo que esté borroso, tachado o dudoso, en pocas palabras. No inventes datos: si algo no se lee, dejalo vacío o en 0 y avisalo en notas.
TXT;
    }

    /** El ejemplo del modo simulado: un remito con cuatro renglones (para las pruebas y para mostrar la pantalla sin internet). @return array<string,mixed> */
    public static function ejemplo(): array
    {
        return [
            'documento' => 'remito', 'proveedor' => 'DISTRIBUIDORA EJEMPLO SA', 'numero' => '0003-00001234', 'fecha' => date('Y-m-d'), 'costos_con_iva' => false,
            'renglones' => [
                ['codigo' => 'IMG-YERBA', 'codigo_barras' => '', 'descripcion' => 'Yerba mate 500 g', 'cantidad' => 24, 'unidad' => 'unidades', 'costo_unitario' => 2500],
                ['codigo' => '', 'codigo_barras' => '7791234567891', 'descripcion' => 'Galletitas surtidas', 'cantidad' => 2, 'unidad' => 'cajas', 'costo_unitario' => 0],
                ['codigo' => 'PR-4471', 'codigo_barras' => '', 'descripcion' => 'Azucar comun x 1 kg', 'cantidad' => 10, 'unidad' => 'unidades', 'costo_unitario' => 1200],
                ['codigo' => 'ZZ-999', 'codigo_barras' => '', 'descripcion' => 'Articulo que no existe en ningun lado', 'cantidad' => 3, 'unidad' => 'unidades', 'costo_unitario' => 0],
            ],
            'notas' => ['El renglón 4 está medio borroso.'],
        ];
    }
}
