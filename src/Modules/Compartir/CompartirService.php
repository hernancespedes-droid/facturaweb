<?php
declare(strict_types=1);

namespace App\Modules\Compartir;

use App\App;
use App\Core\Config;
use App\Core\Db;
use App\Core\GrillaExcel;
use App\Core\Mailer;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/**
 * Compartir un listado sin salir del sistema (0.79.0, D-193): el mismo archivo que da el botón «Excel» (o el PDF de la grilla) se manda por mail
 * como adjunto o queda detrás de un enlace de descarga que vence, para pegar en WhatsApp. El archivo se vuelve a pedir ACÁ ADENTRO con la sesión del
 * usuario (mismas rutas, permisos y filtros que si lo bajara él): nunca se acepta un archivo armado en el navegador ni una pantalla cualquiera.
 */
final class CompartirService
{
    /** Días que dura un enlace (D-193). */
    public const DIAS = 7;
    /** Tope del archivo compartido. */
    public const MAX_BYTES = 15 * 1024 * 1024;
    public const MAX_MAILS = 10;

    /** Despachador de los pedidos internos (las pruebas ponen el suyo). @var null|callable(Request):Response */
    public static $despachar = null;

    /** Nombre de la empresa para los textos (la apariencia o, si no hay, los parámetros). */
    public static function empresa(): string
    {
        try {
            $n = \App\Modules\Configuracion\Apariencia::nombre();
            if ($n !== '') {
                return $n;
            }
            return trim((string) Db::pdo()->query('SELECT empresa FROM parametros WHERE id = 1')->fetchColumn());
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Valida la dirección que manda la pantalla y la deja como ruta + consulta. Solo descargas: el Excel de una grilla o listado (?excel=…) o un
     * PDF de listado (…/pdf). Así un «compartir» no puede disparar otra pantalla.
     * @return array{0:string,1:array<string,mixed>} ruta y consulta
     */
    public static function ruta(string $url): array
    {
        $url = trim($url);
        if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//') || strlen($url) > 2000) {
            throw new \InvalidArgumentException('No se puede compartir esta pantalla.');
        }
        $path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
        $base = (string) Config::get('app.base_path', '');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $path = Request::normalize($path);
        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $q);
        $esExcel = in_array((string) ($q['excel'] ?? ''), ['grilla', '1'], true);
        $esPdf = str_ends_with($path, '/pdf');
        if ((!$esExcel && !$esPdf) || preg_match('#^/(api|compartir|compartido|salir|instalar)(/|$)#', $path) === 1) {
            throw new \InvalidArgumentException('No se puede compartir esta pantalla.');
        }
        if (($q['formato'] ?? '') !== '' && ($q['formato'] !== 'pdf' || ($q['excel'] ?? '') !== 'grilla')) {
            unset($q['formato']);
        }
        return [$path, $q];
    }

    /**
     * Arma el archivo pidiendo la descarga con la sesión del usuario.
     * @return array{nombre:string,tipo:string,contenido:string,ruta:string}
     */
    public static function archivo(string $url, array $server = []): array
    {
        [$path, $q] = self::ruta($url);
        $antes = GrillaExcel::$pedido;
        try {
            $req = new Request('GET', $path, $q, [], $server);
            $res = self::$despachar !== null ? (self::$despachar)($req) : (new App())->handle($req);
        } finally {
            GrillaExcel::$pedido = $antes;
        }
        $tipo = strtolower(trim(explode(';', (string) ($res->headers['Content-Type'] ?? ''))[0]));
        $esArchivo = in_array($tipo, ['application/pdf', 'application/zip', 'text/csv', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], true)
            || str_contains((string) ($res->headers['Content-Disposition'] ?? ''), 'attachment');
        if ($res->status === 403) {
            throw new \InvalidArgumentException('No tenés permiso para ese listado.');
        }
        if ($res->status !== 200 || !$esArchivo || $res->body === '') {
            throw new \InvalidArgumentException('No se pudo armar el archivo para compartir (¿la grilla está vacía?).');
        }
        if (strlen($res->body) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('El archivo es demasiado grande para compartir: achicá el período o los filtros.');
        }
        $nombre = preg_match('/filename="?([^";]+)"?/', (string) ($res->headers['Content-Disposition'] ?? ''), $m) === 1 ? basename($m[1]) : '';
        if ($nombre === '') {
            $nombre = 'listado-' . date('Ymd-Hi') . ($tipo === 'application/pdf' ? '.pdf' : '.xlsx');
        }
        return ['nombre' => $nombre, 'tipo' => $tipo !== '' ? $tipo : Mailer::tipo($nombre), 'contenido' => $res->body, 'ruta' => $path . ($q !== [] ? '?' . http_build_query($q) : '')];
    }

    /** Mails separados por coma, punto y coma o espacio, validados. @return string[] */
    public static function mails(string $texto): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $texto) ?: [] as $m) {
            $m = trim($m);
            if ($m === '') {
                continue;
            }
            if (filter_var($m, FILTER_VALIDATE_EMAIL) === false) {
                throw new \InvalidArgumentException('«' . $m . '» no es un mail válido.');
            }
            $out[strtolower($m)] ??= $m;
        }
        if ($out === []) {
            throw new \InvalidArgumentException('Escribí a qué mail lo mandás.');
        }
        if (count($out) > self::MAX_MAILS) {
            throw new \InvalidArgumentException('Hasta ' . self::MAX_MAILS . ' mails por envío.');
        }
        return array_values($out);
    }

    /** Manda el listado por mail como adjunto. Devuelve el texto para el aviso. */
    public static function porMail(string $url, string $titulo, string $para, string $mensaje, array $server = []): string
    {
        if (!Mailer::configurado()) {
            throw new \InvalidArgumentException('El envío de mails no está configurado: pedile al administrador que lo cargue en Sistema → Mail de salida.');
        }
        $mails = self::mails($para);
        $a = self::archivo($url, $server);
        $titulo = self::titulo($titulo, $a['nombre']);
        $u = Auth::usuario() ?? [];
        $empresa = self::empresa();
        $texto = "Hola:\r\n\r\nTe envío «{$titulo}» (adjunto).\r\n\r\n"
            . (trim($mensaje) !== '' ? trim(str_replace("\r\n", "\n", $mensaje)) . "\r\n\r\n" : '')
            . "Saludos,\r\n" . trim((string) ($u['nombre'] ?? '')) . ($empresa !== '' ? "\r\n" . $empresa : '') . "\r\n";
        $responder = isset($u['email']) && filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL) !== false ? (string) $u['email'] : null;
        $error = Mailer::enviar($mails, $titulo . ($empresa !== '' ? ' - ' . $empresa : ''), $texto, [$a['nombre'] => $a['contenido']], null, $responder);
        if ($error !== null) {
            throw new \RuntimeException('No se pudo enviar: ' . $error);
        }
        self::registrar('mail', $titulo, $a, implode('; ', $mails));
        return 'Listo: se mandó «' . $titulo . '» a ' . implode(', ', $mails) . '.';
    }

    /**
     * Guarda el archivo y devuelve el enlace de descarga (vence en DIAS días) para WhatsApp o para copiar.
     * @return array{url:string,vence:string,nombre:string,titulo:string}
     */
    public static function enlace(string $url, string $titulo, array $server = []): array
    {
        $a = self::archivo($url, $server);
        $titulo = self::titulo($titulo, $a['nombre']);
        $token = bin2hex(random_bytes(24));
        $vence = (new \DateTimeImmutable())->modify('+' . self::DIAS . ' days');
        self::registrar('enlace', $titulo, $a, '', hash('sha256', $token), $vence);
        return [
            'url' => url_absoluta(url('/compartido/' . $token)),
            'vence' => $vence->format('d/m/Y'),
            'nombre' => $a['nombre'],
            'titulo' => $titulo,
        ];
    }

    /** El archivo de un enlace vigente (y cuenta la descarga), o null si no existe o venció. @return array<string,mixed>|null */
    public static function descargar(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{48}$/', $token) !== 1) {
            return null;
        }
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT id, nombre, tipo, contenido FROM compartidos WHERE medio = 'enlace' AND token_hash = ? AND vence_en > NOW() AND contenido IS NOT NULL");
        $st->execute([hash('sha256', $token)]);
        $f = $st->fetch();
        if (!$f) {
            return null;
        }
        $pdo->prepare('UPDATE compartidos SET descargas = descargas + 1 WHERE id = ?')->execute([(int) $f['id']]);
        return $f;
    }

    private static function titulo(string $titulo, string $nombre): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $titulo) ?? '');
        return mb_substr($t !== '' ? $t : pathinfo($nombre, PATHINFO_FILENAME), 0, 150);
    }

    /** @param array{nombre:string,tipo:string,contenido:string,ruta:string} $a */
    private static function registrar(string $medio, string $titulo, array $a, string $destino, ?string $tokenHash = null, ?\DateTimeImmutable $vence = null): void
    {
        $pdo = Db::pdo();
        // Los archivos de enlaces vencidos no se guardan más (el registro queda).
        $pdo->exec("UPDATE compartidos SET contenido = NULL WHERE medio = 'enlace' AND contenido IS NOT NULL AND vence_en < NOW()");
        $pdo->prepare('INSERT INTO compartidos (medio, titulo, nombre, tipo, ruta, destino, token_hash, contenido, bytes, vence_en, usuario_id, creado_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')->execute([
            $medio, $titulo, mb_substr($a['nombre'], 0, 150), mb_substr($a['tipo'], 0, 100), mb_substr($a['ruta'], 0, 1000), mb_substr($destino, 0, 500),
            $tokenHash, $medio === 'enlace' ? $a['contenido'] : null, strlen($a['contenido']), $vence?->format('Y-m-d H:i:s'),
            isset((Auth::usuario() ?? [])['id']) ? (int) Auth::usuario()['id'] : null,
        ]);
    }
}
