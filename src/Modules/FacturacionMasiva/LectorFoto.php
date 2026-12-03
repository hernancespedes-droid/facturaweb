<?php
declare(strict_types=1);

namespace App\Modules\FacturacionMasiva;

use App\Core\Config;

/**
 * «Facturar desde una foto» (0.70.0): una foto o captura de una lista de lo que hay que facturar (anotada a mano, un papel, una pantalla) se manda a la
 * API de Claude (Anthropic), que devuelve una fila por cliente: nombre como está escrito, concepto, importe y si dice «+ IVA». Esas filas entran a la misma
 * grilla de «Pegar lista de clientes» (Preparacion + Coincidencias): ahí se elige el cliente de cada una y se revisa todo antes de armar las pre-facturas.
 * Nada se factura por lo que leyó la IA sin que el usuario lo vea.
 *
 * Configuración (config/local.php o la config de la instalación del cliente), sección 'ia':
 *   modo   apagado | simulado | produccion  (simulado: devuelve una lista fija, para pruebas sin internet)
 *   clave  clave de la API de Anthropic (console.anthropic.com), nunca al repositorio
 *   modelo modelo con visión (por omisión claude-sonnet-5-5)
 *
 * DECISIÓN D-165 (Claude, a confirmar por Hernán): la foto no se guarda en ningún lado (se manda y se descarta); se achica a 1600 px de lado antes de mandarla;
 * un importe escrito como «23 hs × 30.000» lo calcula la IA y deja la cuenta en la nota de la fila; si la mayoría de las filas dicen «+ IVA», la grilla
 * arranca con «El importe es neto».
 */
final class LectorFoto
{
    private const API = 'https://api.anthropic.com/v1/messages';
    public const MAX_BYTES = 15 * 1024 * 1024;
    private const LADO_MAX = 1600;
    private const TIPOS = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** @var null|callable(string $url, string[] $cabeceras, string $cuerpo): array{status:int,body:string} para pruebas */
    public static $transporte = null;

    public static function modo(): string
    {
        $m = (string) Config::get('ia.modo', 'apagado');
        if ($m === 'produccion' && trim((string) Config::get('ia.clave', '')) === '') {
            return 'apagado';
        }
        return in_array($m, ['simulado', 'produccion'], true) ? $m : 'apagado';
    }

    public static function disponible(): bool
    {
        return self::modo() !== 'apagado';
    }

    /**
     * Lee la foto y devuelve las filas para la grilla.
     * @return array{filas:array<int,array{n:int,celdas:string[]}>,notas:array<int,string>,neto:bool,cantidad:int}
     */
    public function leer(string $archivo, string $nombre): array
    {
        if (!self::disponible()) {
            throw new \RuntimeException('La lectura de fotos no está activada en esta instalación (falta la sección «ia» en la configuración).');
        }
        [$mime, $datos] = self::preparar($archivo, $nombre);
        $items = self::modo() === 'simulado' ? self::ejemplo() : $this->preguntar($mime, $datos);
        return self::aFilas($items);
    }

    /**
     * Las filas de la IA → filas de Preparacion: celdas [cliente, concepto, importe]. Fila 1 = títulos (para que la grilla muestre «Cliente / Concepto / Importe» al elegir columnas).
     * @param array<int,array<string,mixed>> $items
     * @return array{filas:array<int,array{n:int,celdas:string[]}>,notas:array<int,string>,neto:bool,cantidad:int}
     */
    public static function aFilas(array $items): array
    {
        $filas = [['n' => 1, 'celdas' => ['Cliente', 'Concepto', 'Importe']]];
        $notas = [];
        $masIva = 0;
        $n = 1;
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $cli = self::linea((string) ($it['cliente'] ?? ''), 150);
            if ($cli === '') {
                continue;
            }
            $imp = $it['importe'] ?? null;
            $imp = is_int($imp) || is_float($imp) ? (float) $imp : (is_string($imp) ? Preparacion::importe($imp) : null);
            $n++;
            $filas[] = ['n' => $n, 'celdas' => [$cli, self::linea((string) ($it['concepto'] ?? ''), 255), $imp !== null ? number_format($imp, 2, ',', '.') : '']];
            $nota = self::linea((string) ($it['nota'] ?? ''), 200);
            if ($nota !== '') {
                $notas[$n] = $nota;
            }
            $masIva += ($it['iva'] ?? '') === 'mas_iva' ? 1 : 0;
            if ($n > Preparacion::MAX_FILAS) {
                break;
            }
        }
        if ($n === 1) {
            throw new \RuntimeException('No se encontró ninguna fila con un cliente en la foto. Probá con una foto más derecha, de cerca y con buena luz.');
        }
        return ['filas' => $filas, 'notas' => $notas, 'neto' => $masIva * 2 > $n - 1, 'cantidad' => $n - 1];
    }

    private static function linea(string $s, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $max);
    }

    /** Controla el tipo y la achica (las fotos del celular pesan varios MB; la API acepta hasta 5 MB). @return array{0:string,1:string} [mime, bytes] */
    public static function preparar(string $archivo, string $nombre): array
    {
        $info = @getimagesize($archivo);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        if (!in_array($mime, self::TIPOS, true)) {
            $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            throw new \RuntimeException(in_array($ext, ['heic', 'heif'], true)
                ? 'Las fotos HEIC del iPhone no se pueden leer: sacala en JPG (Ajustes → Cámara → Formatos → «Más compatible») o mandá una captura de pantalla.'
                : 'Subí una imagen JPG, PNG o WEBP.');
        }
        $bytes = (string) file_get_contents($archivo);
        [$ancho, $alto] = [(int) $info[0], (int) $info[1]];
        if (function_exists('imagecreatefromstring') && (max($ancho, $alto) > self::LADO_MAX || strlen($bytes) > 4 * 1024 * 1024)) {
            $img = @imagecreatefromstring($bytes);
            if ($img !== false) {
                $f = min(1, self::LADO_MAX / max($ancho, $alto));
                $nuevo = imagescale($img, max(1, (int) round($ancho * $f)), max(1, (int) round($alto * $f)));
                if ($nuevo !== false) {
                    ob_start();
                    imagejpeg($nuevo, null, 85);
                    $bytes = (string) ob_get_clean();
                    $mime = 'image/jpeg';
                }
            }
        }
        if (strlen($bytes) > 5 * 1024 * 1024) {
            throw new \RuntimeException('La imagen es muy pesada: mandá una foto más chica o una captura.');
        }
        return [$mime, $bytes];
    }

    /** @return array<int,array<string,mixed>> */
    private function preguntar(string $mime, string $bytes): array
    {
        $cuerpo = (string) json_encode([
            'model' => (string) Config::get('ia.modelo', 'claude-sonnet-5-5') ?: 'claude-sonnet-5-5',
            'max_tokens' => 4000,
            'system' => self::instrucciones(),
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]],
                ['type' => 'text', 'text' => 'Leé esta lista de lo que hay que facturar y devolvé solo el JSON pedido.'],
            ]]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cab = ['x-api-key: ' . trim((string) Config::get('ia.clave', '')), 'anthropic-version: 2023-06-01', 'content-type: application/json'];
        $r = self::$transporte !== null ? (self::$transporte)(self::API, $cab, $cuerpo) : self::curl($cab, $cuerpo);
        $d = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($d) ? (string) ($d['error']['message'] ?? '') : '';
            throw new \RuntimeException('No se pudo leer la foto (la IA respondió ' . $r['status'] . ($msg !== '' ? ': ' . mb_substr($msg, 0, 160) : '') . ').');
        }
        $texto = '';
        foreach ((array) ($d['content'] ?? []) as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'text') {
                $texto .= (string) $c['text'];
            }
        }
        return self::interpretar($texto);
    }

    /** El JSON de la respuesta (tolera texto o ```json alrededor). @return array<int,array<string,mixed>> */
    public static function interpretar(string $texto): array
    {
        $i = strpos($texto, '{');
        $j = strrpos($texto, '}');
        $d = $i !== false && $j !== false && $j > $i ? json_decode(substr($texto, $i, $j - $i + 1), true) : null;
        if (!is_array($d) || !is_array($d['filas'] ?? null)) {
            throw new \RuntimeException('No se pudo entender la lectura de la foto. Probá de nuevo o con una foto más clara.');
        }
        return array_values(array_filter($d['filas'], 'is_array'));
    }

    private static function instrucciones(): string
    {
        return <<<'TXT'
Sos un asistente de facturación de una empresa argentina. Te pasan una foto de una lista (a mano, impresa o en pantalla) de lo que hay que facturar a cada cliente.
Cada bloque suele ser: el nombre del cliente (a veces subrayado o con un guion adelante), uno o varios renglones con lo que se hizo y un importe, muchas veces con «+ IVA».

Devolvé SOLO un JSON, sin texto alrededor, con esta forma:
{"filas":[{"cliente":"...","concepto":"...","importe":123456.78,"iva":"mas_iva","nota":""}]}

Reglas:
- Una fila por cliente, en el orden de la foto. «cliente»: el nombre tal como está escrito (corregí solo letras claramente mal leídas).
- «concepto»: los renglones de trabajo de ese cliente unidos con « · », con mayúscula inicial y sin abreviaturas raras (por ejemplo «Facturación electrónica IVA receptor»). Hasta 250 letras.
- «importe»: un número sin separador de miles y con punto decimal (250.000 → 250000). Si está tachado, usá el que quedó sin tachar. Si dice algo como «23 hs x 30.000», hacé la cuenta (690000) y explicala en «nota». Si no hay importe, null.
- «iva»: "mas_iva" si el importe dice + IVA, "con_iva" si dice que es final o IVA incluido, "" si no dice nada.
- «nota»: vacía, salvo que algo sea dudoso (un nombre o un número que no se lee bien, una cuenta que hiciste): ahí explicalo en pocas palabras.
- No inventes clientes ni importes. No sumes totales.
TXT;
    }

    /** Lo que devuelve el modo simulado (una lista como las que anota Hernán). @return array<int,array<string,mixed>> */
    private static function ejemplo(): array
    {
        return [
            ['cliente' => 'Becher', 'concepto' => 'Generación certificado digital locales · Retenciones sistema mayorista', 'importe' => 690000, 'iva' => 'mas_iva', 'nota' => 'Calculado: 23 hs × 30.000'],
            ['cliente' => 'Capri', 'concepto' => 'Instalación modificación AFIP IVA receptor', 'importe' => 280000, 'iva' => 'mas_iva', 'nota' => ''],
            ['cliente' => 'Squash', 'concepto' => 'Modificación AFIP IVA receptor · Actualización versión', 'importe' => 250000, 'iva' => 'mas_iva', 'nota' => ''],
        ];
    }

    /** @param string[] $cabeceras @return array{status:int,body:string} */
    private static function curl(array $cabeceras, string $cuerpo): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Este servidor no tiene curl: no se puede leer la foto.');
        }
        $ch = curl_init(self::API);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $cabeceras, CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 90]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('No se pudo conectar con el servicio que lee la foto' . ($err !== '' ? ' (' . $err . ')' : '') . '.');
        }
        return ['status' => $status, 'body' => (string) $body];
    }
}
