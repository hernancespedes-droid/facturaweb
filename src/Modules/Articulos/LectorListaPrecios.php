<?php
declare(strict_types=1);

namespace App\Modules\Articulos;

use App\Core\Ia;
use App\Core\Valida;
use App\Modules\FacturacionMasiva\LectorFoto;
use App\Modules\Importacion\Lector;

/**
 * Lista de precios del proveedor (0.80.0, módulo lista_proveedor, D-197): saca los renglones (código, código de barras, descripción, precio) de la lista.
 *  - Excel / CSV / TXT con columnas que se reconocen por el título → se leen acá, SIN IA y sin gastar lecturas.
 *  - PDF, fotos o una planilla desordenada → la IA (Core\Ia, uso 'lista_precios'), que gasta lecturas.
 * Nada se aplica por lo que leyó: los renglones van a la grilla de revisión (ListaProveedor) y el usuario confirma.
 */
final class LectorListaPrecios
{
    public const MAX_RENGLONES = 5000;
    public const MAX_ARCHIVOS = 5;
    private const PDF_MAX = 10 * 1024 * 1024;

    /** Títulos de columna que se reconocen (normalizados: minúsculas, sin acentos ni signos). */
    private const TITULOS = [
        'codigo' => ['codigo', 'cod', 'cod art', 'codigo articulo', 'cod articulo', 'articulo', 'art', 'item', 'ref', 'referencia', 'sku', 'codigo interno', 'cod prov', 'codigo proveedor'],
        'barras' => ['ean', 'ean13', 'codigo de barras', 'cod barras', 'barras', 'cod de barras', 'gtin', 'upc'],
        'descripcion' => ['descripcion', 'detalle', 'producto', 'nombre', 'articulo descripcion', 'desc', 'descripcion articulo'],
        'precio' => ['precio', 'precio lista', 'precio de lista', 'lista', 'p lista', 'precio unitario', 'precio unit', 'costo', 'importe', 'valor', 'precio neto', 'neto',
            'precio final', 'pvp', 'precio sin iva', 'precio con iva', 'unitario', 'p unitario', 'precio mayorista', 'mayorista', '$'],
    ];

    /** @var null|callable para pruebas (mismo formato que Ia::$transporte) */
    public static $transporte = null;

    public static function esPlanilla(string $nombre): bool
    {
        return in_array(strtolower(pathinfo($nombre, PATHINFO_EXTENSION)), ['xlsx', 'csv', 'txt', 'xls'], true);
    }

    /**
     * Una planilla: si reconoce las columnas la lee sin IA; si no, se la pasa a la IA como texto.
     * @return array{items:array<int,array{codigo:string,barras:string,descripcion:string,precio:float}>,notas:string[],proveedor:string,con_iva:?bool,moneda:string,con_ia:bool}
     */
    public function planilla(string $archivo, string $nombre): array
    {
        $l = Lector::leer($archivo, $nombre, false);
        $filas = array_map(static fn (array $f): array => $f['celdas'], $l['filas']);
        $sinIa = self::porColumnas($filas);
        if ($sinIa !== null) {
            return ['items' => $sinIa['items'], 'notas' => $sinIa['notas'], 'proveedor' => '', 'con_iva' => $sinIa['con_iva'], 'moneda' => '', 'con_ia' => false];
        }
        // planilla desordenada: la IA la lee como texto (1 lectura cada 20.000 caracteres)
        $texto = '';
        foreach ($filas as $f) {
            $c = array_values(array_filter(array_map(static fn ($x) => trim((string) $x), $f), static fn ($x) => $x !== ''));
            if ($c !== []) {
                $texto .= implode(' | ', $c) . "\n";
            }
        }
        if (trim($texto) === '') {
            throw new \RuntimeException('La planilla está vacía.');
        }
        if (mb_strlen($texto) > Ia::CARACTERES_LECTURA * Ia::MAX_PAGINAS) {
            throw new \RuntimeException('La planilla es muy grande para leerla con IA y no se reconocieron sus columnas. Dejá una fila de títulos (Código, Descripción, Precio) y subila de nuevo.');
        }
        return $this->conIa([['type' => 'text', 'text' => "Lista de precios (cada renglón, las celdas separadas por |):\n" . $texto]]);
    }

    /**
     * PDF o fotos (las páginas de una misma lista) → con IA.
     * @param array<int,array{bytes:string,mime:string,nombre:string}> $archivos
     */
    public function imagenes(array $archivos): array
    {
        if ($archivos === []) {
            throw new \RuntimeException('Elegí la lista (Excel, PDF o fotos).');
        }
        if (count($archivos) > self::MAX_ARCHIVOS) {
            throw new \RuntimeException('Hasta ' . self::MAX_ARCHIVOS . ' archivos por vez (las páginas de una misma lista).');
        }
        $bloques = [];
        foreach ($archivos as $a) {
            if ($a['mime'] === 'application/pdf') {
                if (strlen($a['bytes']) > self::PDF_MAX) {
                    throw new \RuntimeException('El PDF «' . $a['nombre'] . '» es muy pesado (hasta 10 MB).');
                }
                $bloques[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($a['bytes'])]];
                continue;
            }
            $tmp = (string) tempnam(sys_get_temp_dir(), 'fwl');
            file_put_contents($tmp, $a['bytes']);
            try {
                [$mime, $bytes] = LectorFoto::preparar($tmp, $a['nombre']);
            } finally {
                @unlink($tmp);
            }
            $bloques[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]];
        }
        $bloques[] = ['type' => 'text', 'text' => count($archivos) > 1 ? 'Son las páginas de una misma lista, en orden. Devolvé solo el JSON pedido.' : 'Devolvé solo el JSON pedido.'];
        return $this->conIa($bloques);
    }

    /** @param array<int,array<string,mixed>> $bloques */
    private function conIa(array $bloques): array
    {
        if (!Ia::disponible()) {
            throw new \RuntimeException('Esta lista necesita la IA (PDF, foto o planilla sin títulos) y la IA no está habilitada en esta instalación. Si es un Excel, dejale una fila de títulos (Código, Descripción, Precio).');
        }
        if (Ia::modo() === 'simulado') {
            return self::normalizar(self::ejemplo()) + ['con_ia' => true];
        }
        if (Ia::lecturas($bloques) > Ia::MAX_PAGINAS) {
            throw new \RuntimeException('Hasta ' . Ia::MAX_PAGINAS . ' páginas por vez: partí la lista en partes.');
        }
        try {
            $texto = Ia::preguntar(self::instrucciones(), $bloques, 16000, self::$transporte, 'lista_precios');
        } catch (\App\Core\IaSinCredito $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('No se pudo leer la lista (' . rtrim(lcfirst($e->getMessage()), '.') . ').');
        }
        $d = Ia::json($texto);
        if ($d === null) {
            throw new \RuntimeException('No se pudo entender la lectura. Probá de nuevo o con una imagen más clara.');
        }
        return self::normalizar($d) + ['con_ia' => true];
    }

    public static function titulo(string $t): string
    {
        $t = mb_strtolower(trim($t));
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $t = preg_replace('/[^a-z0-9$ ]+/', ' ', $t) ?? $t;
        return trim(preg_replace('/\s+/', ' ', $t) ?? $t);
    }

    /**
     * Busca la fila de títulos en las primeras 20 (las listas suelen traer el logo y los datos del proveedor arriba) y lee los renglones.
     * Hace falta descripción (o código) y precio. Si hay varias columnas de precio, toma la primera.
     * @param array<int,array<int,string>> $filas
     * @return array{items:array<int,array{codigo:string,barras:string,descripcion:string,precio:float}>,notas:string[],con_iva:?bool}|null null = no se reconocieron
     */
    public static function porColumnas(array $filas): ?array
    {
        foreach (array_slice($filas, 0, 20, true) as $n => $f) {
            $col = [];
            foreach ($f as $i => $celda) {
                $t = self::titulo((string) $celda);
                if ($t === '') {
                    continue;
                }
                foreach (self::TITULOS as $campo => $sinonimos) {
                    if (!isset($col[$campo]) && in_array($t, $sinonimos, true)) {
                        $col[$campo] = $i;
                        continue 2;
                    }
                }
                // «Precio lista 12/2026», «Precio c/IVA»…: empieza con precio
                if (!isset($col['precio']) && str_starts_with($t, 'precio')) {
                    $col['precio'] = $i;
                }
            }
            if (!isset($col['precio']) || (!isset($col['descripcion']) && !isset($col['codigo']))) {
                continue;
            }
            $items = [];
            $notas = [];
            $conIva = null;
            $tituloPrecio = self::titulo((string) $f[$col['precio']]);
            if (preg_match('/\b(con|c) iva\b|final|pvp/', $tituloPrecio) === 1) {
                $conIva = true;
            } elseif (preg_match('/\b(sin|s) iva\b|neto|\+ ?iva/', $tituloPrecio) === 1) {
                $conIva = false;
            }
            foreach (array_slice($filas, $n + 1) as $r) {
                $precio = self::numero((string) ($r[$col['precio']] ?? ''));
                $desc = trim((string) ($r[$col['descripcion'] ?? -1] ?? ''));
                $cod = trim((string) ($r[$col['codigo'] ?? -1] ?? ''));
                if ($precio === null || $precio <= 0 || ($desc === '' && $cod === '')) {
                    continue; // títulos de rubro, renglones vacíos, «consultar»
                }
                $barras = preg_replace('/\D/', '', (string) ($r[$col['barras'] ?? -1] ?? '')) ?? '';
                $items[] = ['codigo' => mb_substr($cod, 0, 40), 'barras' => strlen($barras) >= 8 ? substr($barras, 0, 14) : '', 'descripcion' => mb_substr($desc, 0, 120),
                    'precio' => round($precio, 4)];
                if (count($items) >= self::MAX_RENGLONES) {
                    $notas[] = 'Se leyeron los primeros ' . self::MAX_RENGLONES . ' renglones.';
                    break;
                }
            }
            if ($items === []) {
                return null;
            }
            return ['items' => $items, 'notas' => $notas, 'con_iva' => $conIva];
        }
        return null;
    }

    /** «$ 1.234,56», «1234,56» (así deja el Lector los números del Excel) o «1234.56» → número; null si no es un número. */
    public static function numero(string $s): ?float
    {
        $s = trim(str_replace(['$', 'US', 'u$s', 'U$S', ' '], '', $s));
        if ($s === '' || preg_match('/^-?[\d.,]+$/', $s) !== 1) {
            return null;
        }
        return Valida::decimal($s);
    }

    /**
     * Lo que devolvió la IA, controlado.
     * @param array<string,mixed> $d
     * @return array{items:array<int,array{codigo:string,barras:string,descripcion:string,precio:float}>,notas:string[],proveedor:string,con_iva:?bool,moneda:string}
     */
    public static function normalizar(array $d): array
    {
        $txt = static fn ($v, int $max = 120): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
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
            $p = $it['precio'] ?? 0;
            $precio = is_int($p) || is_float($p) ? (float) $p : (self::numero($txt($p, 30)) ?? 0.0);
            if (($desc === '' && $cod === '') || $precio <= 0 || $precio > 99999999999) {
                continue;
            }
            $items[] = ['codigo' => $cod, 'barras' => strlen($barras) >= 8 ? substr($barras, 0, 14) : '', 'descripcion' => $desc, 'precio' => round($precio, 4)];
            if (count($items) >= self::MAX_RENGLONES) {
                $notas[] = 'Se leyeron los primeros ' . self::MAX_RENGLONES . ' renglones.';
                break;
            }
        }
        if ($items === []) {
            $notas[] = 'No se encontraron renglones con precio.';
        }
        $iva = $d['precios_con_iva'] ?? null;
        $moneda = mb_strtoupper($txt($d['moneda'] ?? '', 5));
        return ['items' => $items, 'notas' => array_values(array_unique($notas)), 'proveedor' => $txt($d['proveedor'] ?? ''),
            'con_iva' => is_bool($iva) ? $iva : null, 'moneda' => in_array($moneda, ['USD', 'ARS'], true) ? $moneda : ''];
    }

    private static function instrucciones(): string
    {
        return <<<'TXT'
Sos un asistente de un comercio argentino. Te pasan la lista de precios de un proveedor (PDF, foto o una planilla como texto). Hay que sacar el precio de cada artículo
para actualizar los costos.
Devolvé SOLO un JSON, sin texto alrededor, con esta forma:
{"proveedor":"DISTRIBUIDORA SA","moneda":"ARS","precios_con_iva":false,
 "renglones":[{"codigo":"YER500","codigo_barras":"7790000000000","descripcion":"Yerba mate 500 g","precio":2500.00}],
 "notas":[]}

Reglas:
- renglones: uno por artículo con precio, en el orden de la lista. codigo: el código tal como figura en la lista; codigo_barras: el EAN si figura; si no, "".
- descripcion: completa, con la presentación (peso, medida, unidades por caja) si figura.
- precio: el precio unitario de lista, número con punto decimal y sin separador de miles. Si hay varias columnas de precio (por ejemplo mayorista y minorista,
  o contado y lista), usá la de lista o mayorista para el comerciante y avisalo en notas. Si el precio es por caja o bulto y figura cuántas unidades trae, dejá el precio
  por bulto y avisalo en notas.
- moneda: "USD" si los precios están en dólares, "ARS" si están en pesos. precios_con_iva: true si dice que incluyen IVA, false si dice que son netos o «+ IVA», null si no dice.
- No incluyas títulos de rubro, subtotales, condiciones de venta ni renglones sin precio («consultar», «sin stock»).
- notas: bonificaciones o descuentos generales que diga la lista, lo borroso o dudoso, en pocas palabras. No inventes datos.
TXT;
    }

    /** El ejemplo del modo simulado (pruebas y la pantalla sin internet). @return array<string,mixed> */
    public static function ejemplo(): array
    {
        return [
            'proveedor' => 'DISTRIBUIDORA EJEMPLO SA', 'moneda' => 'ARS', 'precios_con_iva' => false,
            'renglones' => [
                ['codigo' => 'LP-YERBA', 'codigo_barras' => '', 'descripcion' => 'Yerba mate 500 g', 'precio' => 2800],
                ['codigo' => 'LP-AZUCAR', 'codigo_barras' => '', 'descripcion' => 'Azucar comun x 1 kg', 'precio' => 1350],
                ['codigo' => 'LP-NADA', 'codigo_barras' => '', 'descripcion' => 'Producto que no vende el comercio', 'precio' => 999],
            ],
            'notas' => ['Precios + IVA. Bonificación 5 % pago contado.'],
        ];
    }
}
