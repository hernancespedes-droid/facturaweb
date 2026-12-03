<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Ia;
use App\Core\Valida;

/**
 * «Ingreso de stock desde la factura del proveedor» (0.71.0): una o varias fotos (las hojas de una factura larga), una imagen o un PDF de la factura
 * (o del remito) de un proveedor se mandan a la API de Claude, que devuelve la cabecera (proveedor, CUIT, tipo, letra, número, fecha, total, IVA por alícuota)
 * y un renglón por artículo (código del proveedor, descripción, cantidad, precio unitario, bonificación). Lo leído va a una grilla de revisión
 * (IngresoFactura) donde el usuario elige nuestro artículo de cada renglón: nada entra al stock por lo que leyó la IA sin que el usuario lo vea.
 *
 * DECISIÓN D-166 (Claude, a confirmar por Hernán): el costo propuesto es el precio unitario impreso menos la bonificación del renglón (sin IVA en A y M,
 * como lo imprime la factura en B y C); los descuentos generales al pie y los fletes no se prorratean (quedan en la nota). Hasta 5 archivos por lectura.
 */
final class LectorFacturaProveedor
{
    public const MAX_ARCHIVOS = 5;
    public const MAX_RENGLONES = 300;
    public const TIPOS = ['factura' => 'FC', 'nota_credito' => 'NC', 'nota_debito' => 'ND', 'remito' => 'REM', 'otro' => 'OTR'];
    public const NOMBRES = ['FC' => 'Factura', 'NC' => 'Nota de crédito', 'ND' => 'Nota de débito', 'REM' => 'Remito', 'OTR' => 'Comprobante'];

    /** @var null|callable(string $url, string[] $cabeceras, string $cuerpo): array{status:int,body:string} para pruebas */
    public static $transporte = null;

    public static function disponible(): bool
    {
        return Ia::disponible();
    }

    /**
     * @param array<int,array{0:string,1:string}> $archivos [ruta temporal, nombre original]
     * @return array<string,mixed> ver normalizar()
     */
    public function leer(array $archivos): array
    {
        if (!self::disponible()) {
            throw new \RuntimeException('La lectura con IA no está activada en esta instalación (falta la sección «ia» en la configuración).');
        }
        if ($archivos === []) {
            throw new \RuntimeException('Elegí la foto, la imagen o el PDF de la factura.');
        }
        if (count($archivos) > self::MAX_ARCHIVOS) {
            throw new \RuntimeException('Se pueden leer hasta ' . self::MAX_ARCHIVOS . ' archivos juntos (las hojas de una misma factura).');
        }
        $adj = [];
        foreach ($archivos as [$ruta, $nombre]) {
            $adj[] = Ia::preparar($ruta, $nombre, true);
        }
        if (Ia::modo() === 'simulado') {
            return self::normalizar(self::ejemplo());
        }
        $texto = Ia::pedir(self::instrucciones(), $adj, count($adj) > 1
            ? 'Son las hojas de una misma factura (o remito) de un proveedor, en orden. Leela entera y devolvé solo el JSON pedido.'
            : 'Leé esta factura (o remito) de un proveedor y devolvé solo el JSON pedido.', 12000, self::$transporte);
        $d = Ia::json($texto);
        if ($d === null || !is_array($d['renglones'] ?? null)) {
            throw new \RuntimeException('No se pudo entender la lectura de la factura. Probá de nuevo o con una foto más clara (derecha, de cerca y con buena luz).');
        }
        return self::normalizar($d);
    }

    /**
     * Lo que devolvió la IA → datos limpios (números como float, CUIT solo dígitos y válido, fecha Y-m-d, tipo de los nuestros).
     * @param array<string,mixed> $d
     * @return array{proveedor:array{nombre:string,cuit:string},comprobante:array<string,mixed>,renglones:array<int,array<string,mixed>>,nota:string}
     */
    public static function normalizar(array $d): array
    {
        $p = is_array($d['proveedor'] ?? null) ? $d['proveedor'] : [];
        $c = is_array($d['comprobante'] ?? null) ? $d['comprobante'] : [];
        $cuit = preg_replace('/\D/', '', (string) ($p['cuit'] ?? '')) ?? '';
        $letra = strtoupper(substr(trim((string) ($c['letra'] ?? '')), 0, 1));
        $fecha = (string) ($c['fecha'] ?? '');
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? strtotime($fecha) : false;
        $alic = [];
        foreach ((array) ($c['alicuotas'] ?? []) as $a) {
            $tasa = is_array($a) ? self::num($a['alicuota'] ?? null) : null;
            $neto = is_array($a) ? self::num($a['neto'] ?? null) : null;
            if ($tasa !== null && $neto !== null && in_array((string) $tasa, ['21', '10.5', '27', '5', '2.5'], true)) {
                $alic[(string) $tasa] = ['neto' => $neto, 'iva' => self::num($a['iva'] ?? null) ?? round($neto * $tasa / 100, 2)];
            }
        }
        $comp = [
            'tipo' => self::TIPOS[(string) ($c['tipo'] ?? '')] ?? 'FC',
            'letra' => in_array($letra, ['A', 'B', 'C', 'M', 'X'], true) ? $letra : '',
            'punto_venta' => max(0, min(99999, (int) self::num($c['punto_venta'] ?? 0))),
            'numero' => max(0, min(99999999, (int) self::num($c['numero'] ?? 0))),
            'fecha' => $ts !== false && $ts <= time() + 86400 ? date('Y-m-d', $ts) : '',
            'total' => self::num($c['total'] ?? null),
            'precios_con_iva' => (bool) ($c['precios_con_iva'] ?? false),
            'alicuotas' => $alic,
        ];
        $renglones = [];
        foreach ((array) ($d['renglones'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $desc = self::linea((string) ($r['descripcion'] ?? ''), 255);
            $cod = self::linea((string) ($r['codigo'] ?? ''), 60);
            if ($desc === '' && $cod === '') {
                continue;
            }
            $cant = self::num($r['cantidad'] ?? null);
            $precio = self::num($r['precio_unitario'] ?? null);
            $bonif = self::num($r['bonificacion'] ?? null) ?? 0.0;
            $importe = self::num($r['importe'] ?? null);
            if ($precio === null && $importe !== null && $cant !== null && $cant > 0) {
                $precio = $importe / $cant;
            }
            $costo = $precio === null ? null : round($precio * (1 - max(0, min(100, $bonif)) / 100), 4);
            $renglones[] = ['codigo' => $cod, 'descripcion' => $desc, 'cantidad' => $cant, 'unidad' => self::linea((string) ($r['unidad'] ?? ''), 20),
                'precio' => $precio, 'bonificacion' => $bonif, 'costo' => $costo, 'importe' => $importe, 'nota' => self::linea((string) ($r['nota'] ?? ''), 200)];
            if (count($renglones) >= self::MAX_RENGLONES) {
                break;
            }
        }
        if ($renglones === []) {
            throw new \RuntimeException('No se encontró ningún artículo en la factura. Probá con una foto más derecha, de cerca y con buena luz, o con el PDF.');
        }
        return [
            'proveedor' => ['nombre' => self::linea((string) ($p['nombre'] ?? ''), 120), 'cuit' => Valida::cuit($cuit) ? $cuit : ''],
            'comprobante' => $comp,
            'renglones' => $renglones,
            'nota' => self::linea((string) ($d['nota'] ?? ''), 400) . (strlen($cuit) === 11 && !Valida::cuit($cuit) ? ' El CUIT leído (' . $cuit . ') no es válido.' : ''),
        ];
    }

    private static function num(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v) && trim($v) !== '') {
            $s = trim($v);
            // «1.234,56» (argentino) o «1234.56»
            $s = str_contains($s, ',') ? str_replace(['.', ','], ['', '.'], $s) : $s;
            return is_numeric($s) ? (float) $s : null;
        }
        return null;
    }

    private static function linea(string $s, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $max);
    }

    private static function instrucciones(): string
    {
        return <<<'TXT'
Sos un asistente de compras de una empresa argentina. Te pasan la foto, imagen o PDF de una factura (o nota de crédito, o remito) que le hizo un PROVEEDOR a la empresa.
Hay que cargar al stock lo que se compró, así que lo importante son los renglones de artículos.

Devolvé SOLO un JSON, sin texto alrededor, con esta forma:
{"proveedor":{"nombre":"...","cuit":"30712345678"},
 "comprobante":{"tipo":"factura","letra":"A","punto_venta":3,"numero":1234,"fecha":"2026-12-01","total":12345.67,"precios_con_iva":false,
   "alicuotas":[{"alicuota":21,"neto":10000,"iva":2100}]},
 "renglones":[{"codigo":"AB-123","descripcion":"...","cantidad":12,"unidad":"un","precio_unitario":850.5,"bonificacion":10,"importe":9185.4,"nota":""}],
 "nota":""}

Reglas:
- «proveedor»: el EMISOR de la factura (el que vende, arriba), NO el cliente/receptor. «cuit»: solo los 11 dígitos, sin guiones.
- «tipo»: "factura", "nota_credito", "nota_debito", "remito" u "otro". «letra»: A, B, C, M o X (vacía si no tiene). «punto_venta» y «numero»: números enteros (0003-00001234 → 3 y 1234).
- «fecha»: AAAA-MM-DD (la fecha de emisión). «total»: el total final. «alicuotas»: el neto gravado y el IVA de cada alícuota del pie (21, 10.5, 27, 5, 2.5); [] si no discrimina IVA.
- «precios_con_iva»: true si los precios de los renglones incluyen IVA (facturas B o C, o si lo dice), false si son netos.
- «renglones»: uno por renglón de artículo, en orden. «codigo»: el código del artículo del proveedor tal como está (vacío si no hay). «descripcion»: como está escrita.
  «cantidad»: número. «unidad»: la unidad si figura (un, kg, caja x 12…). «precio_unitario»: el precio por unidad impreso, antes de la bonificación del renglón.
  «bonificacion»: el % de descuento del renglón (0 si no hay). «importe»: el total del renglón.
- Los números sin separador de miles y con punto decimal (1.234,56 → 1234.56). Si un dato no está o no se lee, null (o "" en los textos).
- No pongas como renglón los subtotales, el IVA, las percepciones, los fletes ni los descuentos generales: si hay un descuento general o un flete, contalo en «nota».
- «nota» del renglón: vacía, salvo que algo sea dudoso (un número que no se lee bien, una cantidad rara): ahí explicalo en pocas palabras.
- Si hay varias hojas, son de la misma factura: no repitas renglones ni sumes los «transporte».
- No inventes datos.
TXT;
    }

    /** Lo que devuelve el modo simulado (una factura A con tres renglones). @return array<string,mixed> */
    private static function ejemplo(): array
    {
        return [
            'proveedor' => ['nombre' => 'DISTRIBUIDORA DEL OESTE SA', 'cuit' => '30718888889'],
            'comprobante' => ['tipo' => 'factura', 'letra' => 'A', 'punto_venta' => 3, 'numero' => 1234, 'fecha' => date('Y-m-d'), 'total' => 40898,
                'precios_con_iva' => false, 'alicuotas' => [['alicuota' => 21, 'neto' => 33800, 'iva' => 7098]]],
            'renglones' => [
                ['codigo' => 'E2EFAC1', 'descripcion' => 'Yerba mate suave 1 kg', 'cantidad' => 12, 'unidad' => 'un', 'precio_unitario' => 1500, 'bonificacion' => 0, 'importe' => 18000, 'nota' => ''],
                ['codigo' => 'DO-778', 'descripcion' => 'Galletitas de agua x 300 g', 'cantidad' => 20, 'unidad' => 'un', 'precio_unitario' => 500, 'bonificacion' => 10, 'importe' => 9000, 'nota' => ''],
                ['codigo' => 'DO-990', 'descripcion' => 'Fideos tirabuzón 500 g', 'cantidad' => 8, 'unidad' => 'un', 'precio_unitario' => 850, 'bonificacion' => 0, 'importe' => 6800, 'nota' => 'La cantidad se lee mal: revisala'],
            ],
            'nota' => '',
        ];
    }
}
