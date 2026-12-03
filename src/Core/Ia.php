<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Lo común de las lecturas con IA (API de Claude, Anthropic): configuración, preparar el archivo (foto achicada o PDF) y el pedido.
 * Lo usan «Facturar desde una foto» (FacturacionMasiva\LectorFoto, 0.70.0) y «Ingreso de stock desde la factura del proveedor» (Stock\LectorFacturaProveedor, 0.71.0).
 *
 * Configuración (config/local.php o la config de la instalación del cliente), sección 'ia':
 *   modo   apagado | simulado | produccion  (simulado: cada lector devuelve un ejemplo fijo, para pruebas sin internet)
 *   clave  clave de la API de Anthropic (console.anthropic.com), nunca al repositorio
 *   modelo modelo con visión (por omisión claude-sonnet-5-5; Haiku inventa en fotos a mano, ver la nota de 0.70.0)
 *
 * Los archivos no se guardan: se mandan y se descartan.
 */
final class Ia
{
    private const API = 'https://api.anthropic.com/v1/messages';
    public const MAX_BYTES = 15 * 1024 * 1024;
    private const LADO_MAX = 1600;
    private const IMAGENES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const MAX_PDF = 10 * 1024 * 1024;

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
     * Controla el tipo y achica las fotos (las del celular pesan varios MB; la API acepta hasta 5 MB por imagen). Con $pdf también acepta PDF.
     * @return array{0:string,1:string} [mime, bytes]
     */
    public static function preparar(string $archivo, string $nombre, bool $pdf = false): array
    {
        $bytes = (string) file_get_contents($archivo);
        if ($pdf && str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) {
            if (strlen($bytes) > self::MAX_PDF) {
                throw new \RuntimeException('El PDF «' . $nombre . '» es muy pesado (hasta 10 MB).');
            }
            return ['application/pdf', $bytes];
        }
        $info = @getimagesize($archivo);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        if (!in_array($mime, self::IMAGENES, true)) {
            $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            throw new \RuntimeException(in_array($ext, ['heic', 'heif'], true)
                ? 'Las fotos HEIC del iPhone no se pueden leer: sacala en JPG (Ajustes → Cámara → Formatos → «Más compatible») o mandá una captura de pantalla.'
                : ($pdf ? 'Subí una imagen JPG, PNG o WEBP, o un PDF.' : 'Subí una imagen JPG, PNG o WEBP.'));
        }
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

    /**
     * Manda los archivos y la pregunta; devuelve el texto de la respuesta.
     * @param array<int,array{0:string,1:string}> $adjuntos [mime, bytes] (imágenes o PDF)
     * @param null|callable $transporte el de quien llama (pruebas de cada lector); si no, Ia::$transporte o curl
     */
    public static function pedir(string $sistema, array $adjuntos, string $texto, int $maxTokens = 4000, ?callable $transporte = null): string
    {
        $contenido = [];
        foreach ($adjuntos as [$mime, $bytes]) {
            $contenido[] = $mime === 'application/pdf'
                ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)]]
                : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]];
        }
        $contenido[] = ['type' => 'text', 'text' => $texto];
        $cuerpo = (string) json_encode([
            'model' => (string) Config::get('ia.modelo', 'claude-sonnet-5-5') ?: 'claude-sonnet-5-5',
            'max_tokens' => $maxTokens,
            'system' => $sistema,
            'messages' => [['role' => 'user', 'content' => $contenido]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cab = ['x-api-key: ' . trim((string) Config::get('ia.clave', '')), 'anthropic-version: 2023-06-01', 'content-type: application/json'];
        $t = $transporte ?? self::$transporte;
        $r = $t !== null ? $t(self::API, $cab, $cuerpo) : self::curl($cab, $cuerpo);
        $d = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($d) ? (string) ($d['error']['message'] ?? '') : '';
            throw new \RuntimeException('No se pudo leer el archivo (la IA respondió ' . $r['status'] . ($msg !== '' ? ': ' . mb_substr($msg, 0, 160) : '') . ').');
        }
        $out = '';
        foreach ((array) ($d['content'] ?? []) as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'text') {
                $out .= (string) $c['text'];
            }
        }
        return $out;
    }

    /** El objeto JSON de una respuesta (tolera texto o ```json alrededor). @return array<string,mixed>|null */
    public static function json(string $texto): ?array
    {
        $i = strpos($texto, '{');
        $j = strrpos($texto, '}');
        $d = $i !== false && $j !== false && $j > $i ? json_decode(substr($texto, $i, $j - $i + 1), true) : null;
        return is_array($d) ? $d : null;
    }

    /** @param string[] $cabeceras @return array{status:int,body:string} */
    private static function curl(array $cabeceras, string $cuerpo): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Este servidor no tiene curl: no se puede leer el archivo.');
        }
        $ch = curl_init(self::API);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $cabeceras, CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('No se pudo conectar con el servicio de IA' . ($err !== '' ? ' (' . $err . ')' : '') . '.');
        }
        return ['status' => $status, 'body' => (string) $body];
    }
}
