<?php
declare(strict_types=1);

namespace App\Modules\Sistema;

use App\Core\Config;
use App\Core\Mailer;

/**
 * Sistema → Mail de salida (0.67.0, D-159): el Master carga desde la pantalla el SMTP del sitio master (la principal), sin tocar
 * config/local.php. Se guarda en storage/mail.php (fuera de public y del repositorio) y Mailer::config() lo usa antes que local.php.
 * Los clientes siguen con el mail de su config, que se carga en Sistema → Instalaciones de clientes.
 */
final class MailSalida
{
    public const SEGURIDAD = ['tls' => 'TLS (puerto 587)', 'ssl' => 'SSL (puerto 465)'];

    /** De dónde sale el mail que se usa hoy: 'pantalla', 'archivo' (config/local.php) o '' (no hay). */
    public static function origen(): string
    {
        if (is_file(Mailer::archivo())) {
            $c = @include Mailer::archivo();
            if (is_array($c) && trim((string) ($c['host'] ?? '')) !== '') {
                return 'pantalla';
            }
        }
        return trim((string) Config::get('mail.host', '')) !== '' ? 'archivo' : '';
    }

    /** Lo que se muestra en el formulario (sin la contraseña). @return array<string,string> */
    public static function formulario(): array
    {
        $c = Mailer::config();
        return [
            'host' => (string) ($c['host'] ?? ''), 'port' => (string) ($c['port'] ?? '587'), 'secure' => (string) ($c['secure'] ?? 'tls'),
            'user' => (string) ($c['user'] ?? ''), 'from' => (string) ($c['from'] ?? ''), 'from_name' => (string) ($c['from_name'] ?? ''),
        ];
    }

    public static function tieneClave(): bool
    {
        return (string) (Mailer::config()['pass'] ?? '') !== '';
    }

    /**
     * Valida lo cargado y arma la configuración. La contraseña vacía conserva la vigente si no cambiaron servidor ni usuario.
     * @param array<string,mixed> $d @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    public static function armar(array $d): array
    {
        $limpio = static fn (string $k, int $max): string => mb_substr(trim(str_replace(["\r", "\n", "\0"], '', (string) ($d[$k] ?? ''))), 0, $max);
        $c = [
            'host' => mb_strtolower($limpio('host', 120)),
            'port' => (int) ($d['port'] ?? 0),
            'secure' => (string) ($d['secure'] ?? 'tls'),
            'user' => $limpio('user', 120),
            'pass' => str_replace(["\r", "\n", "\0"], '', (string) ($d['pass'] ?? '')),
            'from' => mb_strtolower($limpio('from', 120)),
            'from_name' => $limpio('from_name', 80),
        ];
        $e = [];
        if ($c['host'] === '' || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $c['host']) !== 1) {
            $e['host'] = 'Escribí el servidor SMTP, sin «https://» (por ejemplo smtp.tudominio.com o mail.tudominio.com).';
        }
        // sin cifrado solo contra un servidor de la misma máquina (pruebas locales), nunca por internet
        if (!isset(self::SEGURIDAD[$c['secure']]) && !($c['secure'] === '' && in_array($c['host'], ['127.0.0.1', 'localhost'], true))) {
            $e['secure'] = 'Elegí TLS o SSL.';
        }
        if ($c['port'] < 1 || $c['port'] > 65535) {
            $e['port'] = 'Puerto inválido (suele ser 587 con TLS o 465 con SSL).';
        }
        if ($c['user'] === '') {
            $e['user'] = 'Escribí el usuario de la casilla (normalmente el mail completo).';
        }
        if (filter_var($c['from'], FILTER_VALIDATE_EMAIL) === false) {
            $e['from'] = 'El remitente tiene que ser un mail válido (normalmente el mismo de la casilla).';
        }
        if ($c['pass'] === '') {
            $actual = Mailer::config();
            if ($c['host'] === (string) ($actual['host'] ?? '') && $c['user'] === (string) ($actual['user'] ?? '')) {
                $c['pass'] = (string) ($actual['pass'] ?? '');
            }
            if ($c['pass'] === '') {
                $e['pass'] = 'Escribí la contraseña de la casilla.';
            }
        }
        return [$c, $e];
    }

    /** Graba storage/mail.php (escritura atómica, permisos 0640). @param array<string,mixed> $c */
    public static function guardar(array $c): void
    {
        $f = Mailer::archivo();
        $dir = dirname($f);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $tmp = $f . '.tmp' . bin2hex(random_bytes(3));
        $php = "<?php\n// Mail de salida cargado en Sistema → Mail de salida. Tiene la contraseña: NO va al repositorio.\nreturn " . var_export($c, true) . ";\n";
        if (@file_put_contents($tmp, $php) === false || !@rename($tmp, $f)) {
            @unlink($tmp);
            throw new \RuntimeException('No se pudo grabar el mail de salida en la carpeta storage (permisos).');
        }
        @chmod($f, 0640);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($f, true);
        }
    }

    /** Borra lo cargado por pantalla: vuelve a usarse lo de config/local.php (si hay). */
    public static function quitar(): void
    {
        $f = Mailer::archivo();
        if (is_file($f)) {
            @unlink($f);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($f, true);
            }
        }
    }

    /** Manda el mail de prueba con la configuración dada (todavía sin guardar). null si salió. @param array<string,mixed> $c */
    public static function probar(array $c, string $para): ?string
    {
        $empresa = (string) ($c['from_name'] ?? '') !== '' ? (string) $c['from_name'] : 'FacturaWeb';
        $texto = "Este es un mail de prueba de FacturaWeb.\r\n\r\nSi te llegó, el mail de salida está bien configurado y las facturas se van a poder enviar desde "
            . (string) $c['from'] . ".\r\n\r\nServidor: " . (string) $c['host'] . ':' . (int) $c['port'] . ' (' . strtoupper((string) $c['secure']) . ")\r\n"
            . 'Fecha: ' . date('d/m/Y H:i') . "\r\n";
        return Mailer::enviar([$para], 'Prueba de mail de salida - ' . $empresa, $texto, [], $c);
    }
}
