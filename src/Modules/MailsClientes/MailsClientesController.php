<?php
declare(strict_types=1);

namespace App\Modules\MailsClientes;

use App\Core\Mailer;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/** Maestros → Mails a clientes (0.89.0, módulo mails_clientes, permiso clientes.mails, D-243…D-248). */
final class MailsClientesController
{
    private static function vista(string $v, string $titulo, array $datos, int $status = 200): Response
    {
        return Response::html(View::render('mails_clientes/' . $v, $datos + ['title' => $titulo, 'nav' => 'mails_clientes']), $status);
    }

    private static function a(string $ruta): Response
    {
        return Response::redirect(url('/mails-clientes' . $ruta));
    }

    public static function index(Request $req, array $params): Response
    {
        return self::vista('index', 'Mails a clientes', ['filas' => (new EnviosService())->listar(), 'configurado' => Mailer::configurado()]);
    }

    public static function nuevo(Request $req, array $params): Response
    {
        return self::form(null, ['destino' => 'F', 'desde' => date('01/m/Y'), 'hasta' => date('d/m/Y'), 'responder_a' => (string) ((Auth::usuario() ?? [])['email'] ?? '')], []);
    }

    public static function editar(Request $req, array $params): Response
    {
        $e = (new EnviosService())->obtener((int) $params['id']);
        if ($e === null || $e['estado'] !== 'B') {
            return $e === null ? new Response(404) : self::a('/' . (int) $e['id']);
        }
        return self::form($e, ['desde' => fecha($e['desde']), 'hasta' => fecha($e['hasta'])] + $e, []);
    }

    public static function grabar(Request $req, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $svc = new EnviosService();
        $r = $svc->guardar($id, $req->post, $req->files, (int) Auth::id());
        if ($r['errores'] !== []) {
            return self::form($id !== null ? $svc->obtener($id) : null, $req->post, $r['errores']);
        }
        return self::a('/' . $r['id']);
    }

    /** @param array<string,mixed>|null $e el guardado @param array<string,mixed> $v lo que se muestra en los campos @param array<string,string> $errores */
    private static function form(?array $e, array $v, array $errores): Response
    {
        return self::vista('form', $e === null ? 'Nuevo mail a clientes' : 'Modificar el mail', ['envio' => $e, 'v' => $v, 'errores' => $errores], $errores === [] ? 200 : 422);
    }

    public static function ver(Request $req, array $params): Response
    {
        $svc = new EnviosService();
        $e = $svc->obtener((int) $params['id']);
        if ($e === null) {
            return new Response(404);
        }
        $datos = ['envio' => $e, 'svc' => $svc, 'configurado' => Mailer::configurado()];
        if ($e['estado'] === 'B') {
            $quienes = Destinatarios::buscar($e);
            $nombre = $quienes['clientes'][0]['nombre'] ?? 'Nombre del Cliente';
            return self::vista('borrador', 'Revisar y enviar', $datos + ['quienes' => $quienes, 'mailPrueba' => (string) ((Auth::usuario() ?? [])['email'] ?? ''),
                'asunto' => ArmadorMail::asunto($e, $nombre), 'html' => $svc->vistaPrevia($e, $nombre), 'dirs' => count(Destinatarios::direcciones($quienes['clientes'], $e['excluidos']))]);
        }
        $destinos = $svc->destinos((int) $e['id']);
        $nombre = (string) ($destinos[0]['nombre'] ?? 'Nombre del Cliente');
        return self::vista('envio', (string) $e['asunto'], $datos + ['destinos' => $destinos, 'p' => $svc->progreso((int) $e['id']), 'html' => $svc->vistaPrevia($e, $nombre)]);
    }

    public static function archivo(Request $req, array $params): Response
    {
        $a = (new EnviosService())->archivo((int) $params['id'], (int) $params['archivo']);
        if ($a === null) {
            return new Response(404);
        }
        $enPantalla = in_array($a['mime'], ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true);
        return new Response(200, (string) $a['contenido'], ['Content-Type' => (string) $a['mime'], 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($enPantalla ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode((string) $a['nombre'])]);
    }

    public static function prueba(Request $req, array $params): Response
    {
        $id = (int) $params['id'];
        $svc = new EnviosService();
        if (isset($req->post['excluidos'])) {
            $svc->excluir($id, (string) $req->post['excluidos']);
        }
        $mail = trim((string) ($req->post['mail_prueba'] ?? ''));
        $error = $svc->probar($id, $mail);
        Session::flash($error === null ? 'ok' : 'error', $error === null ? 'La prueba salió hacia ' . $mail . '. Fijate cómo llegó (también en correo no deseado) antes de enviarlo a los clientes.'
            : 'No se pudo mandar la prueba: ' . $error);
        return self::a('/' . $id);
    }

    public static function enviar(Request $req, array $params): Response
    {
        $id = (int) $params['id'];
        $svc = new EnviosService();
        $svc->excluir($id, (string) ($req->post['excluidos'] ?? '[]'));
        $r = $svc->lanzar($id, (int) ($req->post['esperados'] ?? -1));
        Session::flash($r['ok'] ? 'ok' : 'error', $r['mensaje']);
        return self::a('/' . $id);
    }

    /** Manda los que siguen (la llaman las pantallas abiertas, una vez atrás de otra). JSON. */
    public static function procesar(Request $req, array $params): Response
    {
        Session::cerrar(); // puede tardar varios segundos
        @set_time_limit(120);
        $r = (new EnviosService())->procesar((int) $params['id']);
        return Response::json($r + ['siguiente' => EnviosService::enviandoPara()]);
    }

    public static function accion(Request $req, array $params): Response
    {
        $id = (int) $params['id'];
        $svc = new EnviosService();
        $accion = (string) ($req->post['accion'] ?? '');
        if ($accion === 'eliminar') {
            $ok = $svc->eliminarBorrador($id);
            Session::flash($ok ? 'ok' : 'error', $ok ? 'Se eliminó el borrador.' : 'Solo se pueden eliminar los borradores.');
            return self::a($ok ? '' : '/' . $id);
        }
        if ($accion === 'copiar') {
            $nuevo = $svc->copiar($id, (int) Auth::id());
            if ($nuevo === null) {
                return new Response(404);
            }
            Session::flash('ok', 'Quedó un borrador nuevo con lo mismo: cambiá lo que haga falta.');
            return self::a('/' . $nuevo . '/editar');
        }
        if (!$svc->accion($id, $accion)) {
            Session::flash('info', 'El envío ya no está en ese estado.');
        }
        return self::a('/' . $id);
    }

    public static function bajas(Request $req, array $params): Response
    {
        return self::vista('bajas', 'No quieren recibir mails', ['filas' => (new EnviosService())->bajas()]);
    }

    public static function cargarBaja(Request $req, array $params): Response
    {
        $ok = (new EnviosService())->cargarBaja((string) ($req->post['mail'] ?? ''), (int) Auth::id());
        Session::flash($ok ? 'ok' : 'error', $ok ? 'Listo: no se le mandan más mails de novedades.' : 'Escribí un mail válido.');
        return self::a('/bajas');
    }

    public static function quitarBaja(Request $req, array $params): Response
    {
        (new EnviosService())->quitarBaja((string) ($req->post['mail'] ?? ''));
        Session::flash('ok', 'Vuelve a recibir los mails de novedades.');
        return self::a('/bajas');
    }
}
