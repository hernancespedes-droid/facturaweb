<?php
declare(strict_types=1);

namespace App\Modules\Ia;

use App\Core\Ia;
use App\Core\Modulos;
use App\Core\Session;
use App\Core\Valida;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;
use App\Modules\Instancias\InstanciasService;

/**
 * Sistema → IA (0.80.0). En el master (Master en la principal): lecturas de cada cliente, consumo del mes en lecturas y en dólares, cupo, tope y paquetes.
 * En un cliente (configuracion.administrar): su saldo de lecturas y los últimos usos, que le cuenta el master.
 */
final class IaController
{
    private static function esPanel(): bool
    {
        return Auth::esMaster() && InstanciasService::disponible();
    }

    public static function index(Request $req, array $params): Response
    {
        if (self::esPanel()) {
            $mes = (string) ($req->query['mes'] ?? '');
            $mes = preg_match('/^\d{4}-\d{2}$/', $mes) === 1 ? $mes : MedidorIa::mesActual();
            $m = new MedidorIa();
            $resumen = [];
            foreach ($m->resumen($mes) as $r) {
                $resumen[$r['instancia']] = $r;
            }
            $clientes = [];
            foreach (InstanciasService::listar(false) as $c) {
                $clientes[$c['host']] = $c['nombre'];
            }
            return Response::html(View::render('ia/panel', ['title' => 'IA de los clientes', 'nav' => 'ia', 'mes' => $mes, 'resumen' => $resumen,
                'saldos' => $m->saldos(), 'clientes' => $clientes, 'modo' => Ia::modo()]));
        }
        if (!Auth::puede('configuracion.administrar')) {
            return new Response(403);
        }
        $datos = null;
        $error = '';
        try {
            $datos = Ia::saldoDelMaster();
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        return Response::html(View::render('ia/cliente', ['title' => 'IA', 'nav' => 'ia', 'datos' => $datos, 'error' => $error,
            'porMaster' => Ia::porMaster(), 'modo' => Ia::modo(), 'esCliente' => Modulos::esCliente()]));
    }

    public static function fijar(Request $req, array $params): Response
    {
        if (!self::esPanel()) {
            return new Response(403);
        }
        $host = strtolower(trim((string) ($req->post['instancia'] ?? '')));
        if (!InstanciasService::hostValido($host) || !is_file(InstanciasService::raiz() . '/' . $host . '/config.php')) {
            Session::flash('error', 'Elegí una instalación.');
            return Response::redirect(url('/sistema/ia'));
        }
        $cupo = (int) ($req->post['cupo_mensual'] ?? 0);
        $tope = (int) ($req->post['tope_diario'] ?? 0);
        $m = new MedidorIa();
        $m->fijar($host, $cupo, $tope, !empty($req->post['activo']));
        $extra = (int) ($req->post['paquete'] ?? 0);
        if ($extra !== 0) {
            $m->sumarPaquete($host, $extra, (float) (Valida::decimal((string) ($req->post['importe'] ?? '')) ?? 0), (string) ($req->post['nota'] ?? ''),
                (int) (Auth::usuario()['id'] ?? 0) ?: null);
        }
        Session::flash('ok', 'IA de ' . InstanciasService::nombreDe($host) . ' guardada' . ($extra !== 0 ? ' (' . ($extra > 0 ? '+' : '') . $extra . ' lecturas extra)' : '') . '.');
        return Response::redirect(url('/sistema/ia'));
    }
}
