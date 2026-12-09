<?php
declare(strict_types=1);

namespace App\Modules\Sistema;

use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;
use App\Modules\Instancias\InstanciasService;

/** Sistema → Nombres del menú (solo el Master y solo en el sitio master). Ver NombresMenu. */
final class NombresMenuController
{
    private static function puede(): bool
    {
        return Auth::esMaster() && InstanciasService::disponible();
    }

    /** @return array<string,string> host => nombre */
    private static function instalaciones(): array
    {
        $out = [];
        foreach (InstanciasService::listar(false) as $i) {
            $out[(string) $i['host']] = (string) $i['nombre'];
        }
        return $out;
    }

    public static function form(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        $host = (string) ($req->query['host'] ?? '');
        $instalaciones = self::instalaciones();
        if ($host !== '' && !isset($instalaciones[$host])) {
            Session::flash('error', 'No existe la instalación ' . $host . '.');
            return Response::redirect(url('/sistema/menu-nombres'));
        }
        $carpeta = InstanciasService::codigo(InstanciasService::carpetaClientes());
        return Response::html(View::render('sistema/menu_nombres', [
            'title' => 'Nombres del menú',
            'nav' => 'menu_nombres',
            'lista' => NombresMenu::lista(),
            'todos' => NombresMenu::todos(),
            'cliente' => $host !== '' ? NombresMenu::deCliente($host) : null,
            'host' => $host,
            'instalaciones' => $instalaciones,
            'versionClientes' => $carpeta['version'],
        ]));
    }

    public static function guardar(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        $host = (string) ($req->post['host'] ?? '');
        $instalaciones = self::instalaciones();
        if ($host !== '' && !isset($instalaciones[$host])) {
            return new Response(404);
        }
        $volver = url('/sistema/menu-nombres' . ($host !== '' ? '?host=' . rawurlencode($host) : ''));
        try {
            if ($host === '') {
                $n = NombresMenu::armar($req->post);
                NombresMenu::guardarTodos($n);
                $para = 'todos los clientes';
            } else {
                $n = NombresMenu::armar($req->post, NombresMenu::todos());
                NombresMenu::guardarCliente($host, $n);
                $para = $instalaciones[$host];
            }
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return Response::redirect($volver);
        }
        $cant = count($n['opciones']) + count($n['grupos']);
        Session::flash('ok', 'Listo: el menú de ' . $para . ' ya muestra los nombres nuevos (' . ($cant === 0 ? 'todos con el nombre original' : $cant . ($cant === 1 ? ' cambiado' : ' cambiados')) . '). Se ve al abrir la próxima pantalla.');
        return Response::redirect($volver);
    }
}
