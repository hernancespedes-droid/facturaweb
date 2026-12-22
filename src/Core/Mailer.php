<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Envío de mails por SMTP, sin librerías: SSL directo (puerto 465), STARTTLS (587) o sin cifrado (solo para pruebas locales),
 * con usuario y contraseña (AUTH LOGIN). El certificado del servidor siempre se verifica. Se configura en config/local.php
 * (o, en el sitio master, en Sistema → Mail de salida, que lo guarda en storage/mail.php y tiene prioridad; 0.67.0, D-159):
 *
 *   'mail' => ['host' => 'smtp.hosting.com', 'port' => 587, 'secure' => 'tls', 'user' => 'facturas@dominio.com',
 *              'pass' => '...', 'from' => 'facturas@dominio.com', 'from_name' => 'Mi Empresa SA']
 */
final class Mailer
{
    /**
     * En qué paso falló el último envío (0 = salió): sirve para saber si conviene seguir con otro destinatario.
     * FALLA_SERVIDOR no se pudo entrar (nada salió), FALLA_DESTINO no acepta ese mail, FALLA_MENSAJE falló al entregar el mensaje (raro: podría haber salido).
     */
    public static int $falla = 0;
    public const FALLA_SERVIDOR = 1;
    public const FALLA_DESTINO = 2;
    public const FALLA_MENSAJE = 3;

    /** Archivo del mail cargado por pantalla (null = App::storage('mail.php')). Las pruebas lo cambian. */
    public static ?string $archivo = null;

    public static function archivo(): string
    {
        return self::$archivo ?? \App\App::storage('mail.php');
    }

    /** El mail de salida que se usa: el de la pantalla si se cargó; si no, la sección mail de la configuración. @return array<string,mixed> */
    public static function config(): array
    {
        $f = self::archivo();
        if (is_file($f)) {
            $c = @include $f;
            if (is_array($c) && trim((string) ($c['host'] ?? '')) !== '') {
                return $c;
            }
        }
        return (array) Config::get('mail', []);
    }

    /** @param array<string,mixed>|null $c otra configuración (la que se está probando), o null para la vigente */
    public static function configurado(?array $c = null): bool
    {
        $c ??= self::config();
        return trim((string) ($c['host'] ?? '')) !== '' && filter_var((string) ($c['from'] ?? ''), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param string[] $para
     * @param array<string,string> $adjuntos nombre de archivo => contenido
     * @param array<string,mixed>|null $config otra configuración (probarla antes de guardarla), o null para la vigente
     * @param ?string $responderA mail al que van las respuestas (Reply-To), p. ej. el del usuario que comparte un listado
     * @param array{html?:string,inline?:array<string,array{nombre:string,mime:string,contenido:string}>,cabeceras?:array<string,string>} $extra versión con diseño,
     *        imágenes que se ven adentro del cuerpo (la clave es el cid: <img src="cid:clave">) y cabeceras propias, p. ej. List-Unsubscribe (0.89.0)
     * @return string|null el motivo del error, o null si el servidor aceptó el mensaje
     */
    public static function enviar(array $para, string $asunto, string $texto, array $adjuntos = [], ?array $config = null, ?string $responderA = null, array $extra = []): ?string
    {
        self::$falla = self::FALLA_SERVIDOR;
        $c = $config ?? self::config();
        if (!self::configurado($c)) {
            return 'El envío de mails no está configurado en este servidor.';
        }
        $para = array_values(array_filter($para, static fn ($m) => filter_var($m, FILTER_VALIDATE_EMAIL) !== false));
        if ($para === []) {
            self::$falla = self::FALLA_DESTINO;
            return 'No hay ningún mail válido para enviar.';
        }
        $mensaje = self::mensaje((string) $c['from'], (string) ($c['from_name'] ?? ''), $para, $asunto, $texto, $adjuntos, $responderA, $extra);
        try {
            self::smtp($c, (string) $c['from'], $para, $mensaje);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::$falla = 0;
        return null;
    }

    /** El mensaje completo (cabeceras y cuerpo MIME). @param string[] $para @param array<string,string> $adjuntos @param array<string,mixed> $extra ver enviar() */
    public static function mensaje(string $de, string $nombreDe, array $para, string $asunto, string $texto, array $adjuntos = [], ?string $responderA = null, array $extra = []): string
    {
        $limpio = static fn (string $s): string => trim(str_replace(["\r", "\n"], ' ', $s));
        $codificar = static fn (string $s): string => preg_match('/^[\x20-\x7e]*$/', $s) === 1 ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
        $borde = 'fw_' . bin2hex(random_bytes(12));
        $dominio = substr((string) strrchr($de, '@'), 1) ?: 'localhost';
        $h = [
            'From: ' . ($nombreDe !== '' ? $codificar($limpio($nombreDe)) . ' <' . $de . '>' : $de),
            'To: ' . implode(', ', $para),
            'Subject: ' . $codificar($limpio($asunto)),
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dominio . '>',
            ...($responderA !== null && filter_var($responderA, FILTER_VALIDATE_EMAIL) !== false ? ['Reply-To: ' . $responderA] : []),
            ...array_map(static fn (string $k, string $v): string => $limpio($k) . ': ' . $limpio($v), array_keys($extra['cabeceras'] ?? []), $extra['cabeceras'] ?? []),
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $borde . '"',
        ];
        $m = implode("\r\n", $h) . "\r\n\r\n--{$borde}\r\n" . self::cuerpo($texto, (string) ($extra['html'] ?? ''), $extra['inline'] ?? [], $borde);
        foreach ($adjuntos as $nombre => $contenido) {
            $n = $limpio(str_replace('"', '', (string) $nombre));
            // nombre con acentos: uno sin acentos para los programas viejos y el verdadero codificado (RFC 2231)
            $ascii = preg_replace('/[^\x20-\x7e]+/', '_', $n) ?? 'adjunto';
            $real = $ascii === $n ? '' : "; filename*=UTF-8''" . rawurlencode($n);
            $m .= "--{$borde}\r\nContent-Type: " . self::tipo($n) . "; name=\"{$ascii}\"\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"{$ascii}\"{$real}\r\n\r\n" . chunk_split(base64_encode($contenido), 76, "\r\n");
        }
        return $m . "--{$borde}--\r\n";
    }

    /**
     * El cuerpo: solo texto o, con versión con diseño, texto + HTML con sus imágenes pegadas (multipart/related, se ven sin bajarlas de internet).
     * @param array<string,array{nombre:string,mime:string,contenido:string}> $inline
     */
    private static function cuerpo(string $texto, string $html, array $inline, string $borde): string
    {
        $parte = static fn (string $tipo, string $s): string => "Content-Type: {$tipo}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($s), 76, "\r\n");
        if ($html === '') {
            return $parte('text/plain', $texto);
        }
        $alt = $borde . '_a';
        $m = "Content-Type: multipart/alternative; boundary=\"{$alt}\"\r\n\r\n--{$alt}\r\n" . $parte('text/plain', $texto) . "--{$alt}\r\n";
        if ($inline === []) {
            return $m . $parte('text/html', $html) . "--{$alt}--\r\n";
        }
        $rel = $borde . '_r';
        $m .= "Content-Type: multipart/related; type=\"text/html\"; boundary=\"{$rel}\"\r\n\r\n--{$rel}\r\n" . $parte('text/html', $html);
        foreach ($inline as $cid => $i) {
            $m .= "--{$rel}\r\nContent-Type: {$i['mime']}; name=\"{$i['nombre']}\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <{$cid}>\r\n"
                . "Content-Disposition: inline; filename=\"{$i['nombre']}\"\r\n\r\n" . chunk_split(base64_encode($i['contenido']), 76, "\r\n");
        }
        return $m . "--{$rel}--\r\n--{$alt}--\r\n";
    }

    /** Content-Type del adjunto por la extensión (PDF de los comprobantes; Excel, CSV o ZIP de los listados compartidos). */
    public static function tipo(string $nombre): string
    {
        return match (strtolower(pathinfo($nombre, PATHINFO_EXTENSION))) {
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'csv' => 'text/csv',
            'txt' => 'text/plain',
            'zip' => 'application/zip',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'doc' => 'application/msword',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/pdf',
        };
    }

    /** @param array<string,mixed> $c @param string[] $para */
    private static function smtp(array $c, string $de, array $para, string $mensaje): void
    {
        $host = (string) $c['host'];
        $secure = (string) ($c['secure'] ?? 'tls');
        $port = (int) ($c['port'] ?? ($secure === 'ssl' ? 465 : 587));
        $timeout = (int) ($c['timeout'] ?? 20);
        $errno = 0;
        $errstr = '';
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            throw new \RuntimeException("No se pudo conectar con el servidor de mail ({$host}:{$port}): {$errstr}");
        }
        stream_set_timeout($s, $timeout);
        try {
            self::esperar($s, [220]);
            $yo = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
            self::cmd($s, 'EHLO ' . $yo, [250]);
            if ($secure === 'tls') {
                self::cmd($s, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('No se pudo establecer la conexión segura (TLS) con el servidor de mail.');
                }
                self::cmd($s, 'EHLO ' . $yo, [250]);
            }
            if (($c['user'] ?? '') !== '') {
                self::cmd($s, 'AUTH LOGIN', [334]);
                self::cmd($s, base64_encode((string) $c['user']), [334]);
                self::cmd($s, base64_encode((string) ($c['pass'] ?? '')), [235], 'El servidor de mail rechazó el usuario o la contraseña.');
            }
            self::cmd($s, 'MAIL FROM:<' . $de . '>', [250]);
            foreach ($para as $p) {
                self::$falla = self::FALLA_DESTINO;
                self::cmd($s, 'RCPT TO:<' . $p . '>', [250, 251], "El servidor de mail no acepta el destinatario {$p}.");
            }
            self::$falla = self::FALLA_MENSAJE;
            self::cmd($s, 'DATA', [354]);
            // punto al comienzo de un renglón: se duplica (transparencia SMTP)
            fwrite($s, preg_replace('/^\./m', '..', $mensaje) . "\r\n.\r\n");
            self::esperar($s, [250]);
            @fwrite($s, "QUIT\r\n");
        } finally {
            fclose($s);
        }
    }

    /** @param resource $s @param int[] $ok */
    private static function cmd($s, string $linea, array $ok, ?string $mensajeError = null): void
    {
        fwrite($s, $linea . "\r\n");
        self::esperar($s, $ok, $mensajeError);
    }

    /** Lee la respuesta (puede tener varios renglones) y comprueba el código. @param resource $s @param int[] $ok */
    private static function esperar($s, array $ok, ?string $mensajeError = null): void
    {
        $resp = '';
        while (($l = fgets($s, 1024)) !== false) {
            $resp .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') {
                break;
            }
        }
        $codigo = (int) substr($resp, 0, 3);
        if (!in_array($codigo, $ok, true)) {
            $detalle = trim(preg_replace('/\s+/', ' ', $resp) ?? '');
            throw new \RuntimeException(($mensajeError ?? 'El servidor de mail respondió con un error') . ($detalle !== '' ? " ({$detalle})" : ' (sin respuesta: se cortó la conexión o tardó demasiado)'));
        }
    }
}
