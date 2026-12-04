<?php
declare(strict_types=1);

namespace App\Modules\Sistema;

use App\Core\Config;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;
use App\Modules\Instancias\InstanciasService;
use App\Modules\MercadoPago\MercadoPago;

/**
 * Sistema → Mercado Pago (0.73.0, D-171): el Master carga las credenciales del sitio master (cobro de suscripciones y ventas del master) sin tocar
 * config/local.php. Se guardan en storage/mercadopago.php (fuera de public y del repositorio) y MercadoPago::cfg() las usa antes que local.php.
 * Misma validación que la de los clientes (InstanciasService::mpDe): el token nuevo se prueba con Mercado Pago y las claves no se muestran.
 */
final class MercadoPagoController
{
    private static function puede(): bool
    {
        return Auth::esMaster() && InstanciasService::disponible();
    }

    /** Lo vigente (pantalla o local.php) sin las claves. @return array<string,mixed> */
    private static function vigente(): array
    {
        $c = [];
        foreach (['modo', 'access_token', 'webhook_secret', 'user_id', 'pos_id', 'expira_minutos'] as $k) {
            $c[$k] = MercadoPago::cfg($k, $k === 'modo' ? 'apagado' : '');
        }
        return $c;
    }

    public static function form(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        $c = self::vigente();
        return self::pantalla(['mp_modo' => (string) $c['modo'], 'mp_user_id' => (string) $c['user_id'], 'mp_pos_id' => (string) $c['pos_id']], [], 200);
    }

    public static function guardar(Request $req, array $params): Response
    {
        if (!self::puede()) {
            return new Response(403);
        }
        $mp = InstanciasService::mpDe($req->post + ['mp_modo' => ''], self::vigente());
        if (isset($mp['error'])) {
            return self::pantalla($req->post, $mp['error'], 422);
        }
        $archivo = MercadoPago::archivo();
        @mkdir(dirname($archivo), 0775, true);
        $tmp = $archivo . '.tmp';
        file_put_contents($tmp, "<?php\n// Sistema → Mercado Pago (lo graba la pantalla; no va al repositorio).\nreturn " . var_export($mp, true) . ";\n", LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $archivo);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($archivo, true);
        }
        Session::flash('ok', 'Mercado Pago guardado (' . ['apagado' => 'apagado', 'simulado' => 'simulado', 'produccion' => 'producción'][$mp['modo']] . ').');
        return Response::redirect(url('/sistema/mercadopago'));
    }

    /** @param array<string,mixed> $datos @param array<string,string> $errores */
    private static function pantalla(array $datos, array $errores, int $status): Response
    {
        $c = self::vigente();
        return Response::html(View::render('sistema/mercadopago', ['title' => 'Mercado Pago', 'nav' => 'mp_master', 'datos' => $datos, 'errores' => $errores,
            'origen' => is_file(MercadoPago::archivo()) ? 'pantalla' : ((string) Config::get('mp.access_token', '') !== '' || (string) Config::get('mp.modo', 'apagado') !== 'apagado' ? 'archivo' : ''),
            'tieneToken' => (string) $c['access_token'] !== '', 'tieneSecreto' => (string) $c['webhook_secret'] !== '']), $status);
    }
}
