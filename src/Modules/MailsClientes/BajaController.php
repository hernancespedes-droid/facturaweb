<?php
declare(strict_types=1);

namespace App\Modules\MailsClientes;

use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Compartir\CompartirService;

/** «No quiero recibir más estos mails» (0.89.0, D-246): sin sesión, con el enlace que llegó en el mail. */
final class BajaController
{
    public static function ver(Request $req, array $params): Response
    {
        $token = (string) ($params['token'] ?? '');
        $d = (new EnviosService())->porToken($token);
        return self::pagina($token === 'prueba' ? 'prueba' : ($d === null ? 'no_existe' : ((int) $d['de_baja'] === 1 ? 'hecha' : 'preguntar')), $token, (string) ($d['mail'] ?? ''));
    }

    public static function confirmar(Request $req, array $params): Response
    {
        $token = (string) ($params['token'] ?? '');
        $mail = (new EnviosService())->darDeBaja($token);
        return self::pagina($mail === null ? 'no_existe' : 'hecha', $token, (string) $mail);
    }

    private static function pagina(string $paso, string $token, string $mail): Response
    {
        $res = Response::html(View::render('mails_clientes/baja', ['title' => 'Mails de novedades', 'empresa' => CompartirService::empresa(), 'paso' => $paso, 'token' => $token, 'mail' => $mail],
            'portal/layout'), $paso === 'no_existe' ? 404 : 200);
        $res->headers['X-Robots-Tag'] = 'noindex';
        return $res;
    }
}
