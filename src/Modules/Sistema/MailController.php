<?php
declare(strict_types=1);

namespace App\Modules\Sistema;

use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;
use App\Modules\Instancias\InstanciasService;

/** Sistema → Mail de salida (solo el Master y solo en el sitio master / la principal). Ver MailSalida. */
final class MailController
{
    private static function puede(): bool
    {
        return Auth::esMaster() && InstanciasService::disponible();
    }

    public static function form(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        return self::pantalla(MailSalida::formulario(), [], '', 200);
    }

    /** «Guardar» o «Enviar prueba y guardar» (accion=probar): con la prueba, solo se guarda si el mail salió. */
    public static function guardar(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        [$c, $errores] = MailSalida::armar($req->post);
        $probar = ($req->post['accion'] ?? '') === 'probar';
        $para = mb_strtolower(trim((string) ($req->post['prueba'] ?? '')));
        if ($probar && filter_var($para, FILTER_VALIDATE_EMAIL) === false) {
            $errores['prueba'] = 'Escribí a qué mail mandar la prueba.';
        }
        $form = ['host' => $c['host'], 'port' => (string) ($c['port'] ?: ''), 'secure' => $c['secure'], 'user' => $c['user'], 'from' => $c['from'], 'from_name' => $c['from_name']];
        $tipeada = (string) ($req->post['pass'] ?? '');
        if ($errores !== []) {
            return self::pantalla($form, $errores, $para, 422, null, $tipeada);
        }
        if ($probar) {
            $error = MailSalida::probar($c, $para);
            if ($error !== null) {
                return self::pantalla($form, [], $para, 422, 'La prueba no salió y no se guardó nada: ' . $error, $tipeada);
            }
        }
        try {
            MailSalida::guardar($c);
        } catch (\RuntimeException $ex) {
            return self::pantalla($form, [], $para, 500, $ex->getMessage(), $tipeada);
        }
        Session::flash('ok', $probar ? 'La prueba salió hacia ' . $para . ' y el mail de salida quedó guardado. Revisá que haya llegado (también en spam).' : 'Mail de salida guardado.');
        return Response::redirect(url('/sistema/mail'));
    }

    public static function quitar(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        MailSalida::quitar();
        Session::flash('ok', 'Se quitó el mail cargado en esta pantalla.');
        return Response::redirect(url('/sistema/mail'));
    }

    /** @param array<string,string> $datos @param array<string,string> $errores */
    private static function pantalla(array $datos, array $errores, string $prueba, int $status, ?string $error = null, string $tipeada = ''): Response
    {
        $res = Response::html(View::render('sistema/mail', [
            'title' => 'Mail de salida',
            'nav' => 'mail_salida',
            'datos' => $datos,
            'errores' => $errores,
            'prueba' => $prueba !== '' ? $prueba : ((string) (Auth::usuario()['email'] ?? '') ?: $datos['from']),
            'origen' => MailSalida::origen(),
            'tieneClave' => MailSalida::tieneClave(),
            'error' => $error,
            'tipeada' => $tipeada,
        ]));
        $res->status = $status;
        return $res;
    }
}
