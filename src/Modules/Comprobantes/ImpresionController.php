<?php
declare(strict_types=1);

namespace App\Modules\Comprobantes;

use App\Core\Db;
use App\Core\Mailer;
use App\Core\Session;
use App\Core\Valida;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;

/** Impresión (página A4 y PDF) y envío por mail de un comprobante. Rutas en routes.php. */
final class ImpresionController
{
    private const COPIAS = ['ORIGINAL', 'DUPLICADO', 'TRIPLICADO'];

    /** Página imprimible (el navegador la imprime o la guarda como PDF). ?copia=DUPLICADO para otra copia. */
    public static function imprimir(Request $req, array $params): Response
    {
        $svc = new ComprobantesService();
        $h = $svc->obtener((int) $params['id']);
        if ($h === null) {
            return new Response(404);
        }
        $copia = self::copia($req);
        $d = ComprobanteImpreso::datos($h, $svc->emisor(), $copia);
        $papel = self::papel($req, $svc->emisor());
        $id = (int) $h['fe_clave'];
        // D-191: ?auto=1 abre la impresión sola y, al terminar, vuelve al kiosco (desde=kiosco) o al comprobante
        $auto = ($req->query['auto'] ?? '') === '1';
        $kiosco = ($req->query['desde'] ?? '') === 'kiosco';
        $vars = ['d' => $d, 'id' => $id, 'copias' => self::COPIAS, 'auto' => $auto,
            'volver' => $auto ? ($kiosco ? url('/kiosco') . '?hecho=' . $id : url('/comprobantes/' . $id)) : null,
            'volverTexto' => $kiosco ? 'Listo: volver al kiosco' : 'Listo: ver el comprobante'];
        $res = Response::html($papel === 'a4'
            ? View::render('comprobantes/imprimir', $vars, null)
            : View::render('comprobantes/imprimir_ticket', $vars + ['papel' => $papel], null));
        $res->headers['X-Frame-Options'] = 'SAMEORIGIN';
        return $res;
    }

    public static function pdf(Request $req, array $params): Response
    {
        $svc = new ComprobantesService();
        $h = $svc->obtener((int) $params['id']);
        if ($h === null) {
            return new Response(404);
        }
        $d = ComprobanteImpreso::datos($h, $svc->emisor(), self::copia($req));
        // el PDF sale siempre en A4 (es lo que se manda por mail y se guarda); el ticket en PDF se pide con ?papel=t80 o t50
        $papel = (string) ($req->query['papel'] ?? '');
        $pdf = in_array($papel, ['t80', 't50'], true) ? ComprobanteTicketPdf::generar($d, $papel === 't50' ? 50 : 80) : ComprobantePdf::generar($d);
        return new Response(200, $pdf, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $d['nombre_archivo'] . '"']);
    }

    public static function mail(Request $req, array $params): Response
    {
        $svc = new ComprobantesService();
        $id = (int) $params['id'];
        $h = $svc->obtener($id);
        if ($h === null) {
            return new Response(404);
        }
        $volver = Response::redirect(url('/comprobantes/' . $id . '#mail'));
        $mails = Valida::mails((string) ($req->post['email'] ?? ''));
        if ($mails === null || $mails === '') {
            Session::flash('error', 'Escribí uno o más mails válidos (separados por punto y coma).');
            return $volver;
        }
        $error = self::enviarPorMail($h, $mails);
        if ($error !== null) {
            Session::flash('error', $error);
            return $volver;
        }
        Session::flash('ok', 'Enviado a ' . $mails . '.');
        return $volver;
    }

    /**
     * Manda el comprobante en PDF a los mails (ya validados, «a@x.com; b@y.com») y anota el envío. null si salió; si no, el motivo.
     * Lo usan el botón «Enviar por mail» y la facturación masiva. @param array<string,mixed> $h el de ComprobantesService::obtener()
     */
    public static function enviarPorMail(array $h, string $mails): ?string
    {
        if (!Mailer::configurado()) {
            return 'El envío de mails no está configurado en este servidor.';
        }
        $svc = new ComprobantesService();
        $emisor = $svc->emisor();
        $d = ComprobanteImpreso::datos($h, $emisor);
        $titulo = Tipos::titulo($h['tipo'], $h['letra']) . ' ' . $d['numero'];
        $texto = "Estimado cliente:\r\n\r\nAdjuntamos la {$titulo} del " . $d['fecha'] . " por " . plata_dec($h['neto']) . ".\r\n\r\n"
            . (self::invitaAlPortal($h, $mails) ? 'Podés ver y descargar todos tus comprobantes en ' . url_absoluta(url('/portal')) . " (entrás con este mismo mail, sin contraseña).\r\n\r\n" : '')
            . "Saludos,\r\n" . ($emisor['empresa'] ?? '') . "\r\n";
        $error = Mailer::enviar(explode('; ', $mails), $titulo . ' - ' . ($emisor['empresa'] ?? ''), $texto, [$d['nombre_archivo'] => ComprobantePdf::generar($d)]);
        if ($error !== null) {
            return 'No se pudo enviar: ' . $error;
        }
        Db::pdo()->prepare('UPDATE subdiario SET fe_cemailenvio = ?, fe_dfechaenvio = CURDATE(), fe_limprimio = 1, actualizacion = NOW() WHERE fe_clave = ?')->execute([$mails, (int) $h['fe_clave']]);
        return null;
    }

    /** El aviso del portal va solo si alguno de los destinatarios puede entrar a ver los comprobantes de ESE cliente (D-163). @param array<string,mixed> $h */
    private static function invitaAlPortal(array $h, string $mails): bool
    {
        if (!\App\Modules\Portal\PortalService::activo() || Tipos::interno((string) $h['tipo'])) {
            return false;
        }
        $portal = new \App\Modules\Portal\PortalService();
        foreach (explode('; ', $mails) as $m) {
            if ($portal->puedeEntrar($m, (int) $h['cliente'])) {
                return true;
            }
        }
        return false;
    }

    /** Papel de la página imprimible: el de Parámetros, o el que se pida con ?papel=a4|t80|t50. @param array<string,mixed> $emisor */
    private static function papel(Request $req, array $emisor): string
    {
        $p = (string) ($req->query['papel'] ?? ($emisor['impresion'] ?? 'a4'));
        return in_array($p, ['a4', 't80', 't50'], true) ? $p : 'a4';
    }

    private static function copia(Request $req): string
    {
        $c = strtoupper((string) ($req->query['copia'] ?? 'ORIGINAL'));
        return in_array($c, self::COPIAS, true) ? $c : 'ORIGINAL';
    }
}
