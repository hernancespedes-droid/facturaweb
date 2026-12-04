<?php
declare(strict_types=1);

namespace App\Core;

/**
 * La API de Claude (Anthropic), común a todo lo que lee imágenes o PDF con IA: «Facturar desde una foto» (FacturacionMasiva\LectorFoto)
 * «Subir facturas de compra» (Compras\LectorFactura) y «Cargar stock desde una imagen» (Stock\LectorStock).
 *
 * Configuración, sección 'ia' (config/local.php del master o la config de la instalación del cliente):
 *   modo   apagado | simulado | produccion  (simulado: cada lector devuelve un ejemplo fijo, para pruebas sin internet)
 *   clave  clave de la API de Anthropic (console.anthropic.com), nunca al repositorio
 *   modelo modelo con visión (por omisión claude-sonnet-5-5)
 */
final class Ia
{
    private const API = 'https://api.anthropic.com/v1/messages';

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
     * Manda un mensaje (instrucciones + contenido: imágenes, documentos y texto) y devuelve el texto de la respuesta.
     * @param array<int,array<string,mixed>> $contenido bloques de la API (image, document, text)
     * @param null|callable $transporte el de quien llama (si tiene uno para pruebas); si no, Ia::$transporte o curl
     */
    public static function preguntar(string $instrucciones, array $contenido, int $maxTokens = 4000, ?callable $transporte = null): string
    {
        $cuerpo = (string) json_encode([
            'model' => (string) Config::get('ia.modelo', 'claude-sonnet-5-5') ?: 'claude-sonnet-5-5',
            'max_tokens' => $maxTokens,
            'system' => $instrucciones,
            'messages' => [['role' => 'user', 'content' => $contenido]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cab = ['x-api-key: ' . trim((string) Config::get('ia.clave', '')), 'anthropic-version: 2023-06-01', 'content-type: application/json'];
        $t = $transporte ?? self::$transporte;
        $r = $t !== null ? $t(self::API, $cab, $cuerpo) : self::curl($cab, $cuerpo);
        $d = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($d) ? (string) ($d['error']['message'] ?? '') : '';
            throw new \RuntimeException('La IA respondió ' . $r['status'] . ($msg !== '' ? ': ' . mb_substr($msg, 0, 160) : '') . '.');
        }
        $texto = '';
        foreach ((array) ($d['content'] ?? []) as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'text') {
                $texto .= (string) $c['text'];
            }
        }
        return $texto;
    }

    /** El primer objeto JSON de la respuesta (tolera texto o ```json alrededor). @return array<string,mixed>|null */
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
            throw new \RuntimeException('Este servidor no tiene curl: no se puede usar la lectura con IA.');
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
