<?php
declare(strict_types=1);

namespace App\Modules\Compartir;

use App\Http\Request;
use App\Http\Response;

/** «Compartir» de los listados (D-193): por mail, enlace para WhatsApp y la descarga pública del enlace. */
final class CompartirController
{
    public static function mail(Request $req, array $params): Response
    {
        try {
            $msg = CompartirService::porMail((string) ($req->post['url'] ?? ''), (string) ($req->post['titulo'] ?? ''),
                (string) ($req->post['para'] ?? ''), (string) ($req->post['mensaje'] ?? ''), $req->server);
            return Response::json(['ok' => true, 'mensaje' => $msg]);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function enlace(Request $req, array $params): Response
    {
        try {
            return Response::json(['ok' => true] + CompartirService::enlace((string) ($req->post['url'] ?? ''), (string) ($req->post['titulo'] ?? ''), $req->server));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /** Sin sesión: quien tiene el enlace baja el archivo mientras no venza. */
    public static function descargar(Request $req, array $params): Response
    {
        $f = CompartirService::descargar((string) ($params['token'] ?? ''));
        if ($f === null) {
            $empresa = e(CompartirService::empresa());
            return new Response(404, '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>Enlace vencido</title><style>body{font-family:system-ui,sans-serif;background:#f4f6fa;color:#1d2433;display:grid;place-items:center;min-height:100vh;margin:0}'
                . '.c{background:#fff;border-radius:14px;padding:28px;max-width:420px;box-shadow:0 6px 24px rgba(0,0,0,.08);text-align:center}h1{font-size:1.3rem}</style></head>'
                . '<body><div class="c"><h1>Este enlace ya no está disponible</h1><p>Los listados compartidos se pueden bajar durante ' . CompartirService::DIAS
                . ' días. Pedile a quien te lo mandó que lo vuelva a compartir.</p>' . ($empresa !== '' ? '<p><small>' . $empresa . '</small></p>' : '') . '</div></body></html>',
                ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
        }
        $nombre = str_replace(['"', "\r", "\n"], '', (string) $f['nombre']);
        $pdf = $f['tipo'] === 'application/pdf';
        return new Response(200, (string) $f['contenido'], [
            'Content-Type' => (string) $f['tipo'],
            'Content-Disposition' => ($pdf ? 'inline' : 'attachment') . '; filename="' . $nombre . '"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
