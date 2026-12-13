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
                'saldos' => $m->saldos(), 'clientes' => $clientes, 'modo' => Ia::modo(), 'clave' => self::claveActual()]));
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

    /**
     * Qué clave usa hoy el master, sin mostrarla: de dónde sale (pantalla / local.php / ninguna), sus últimos 4 caracteres, modo y modelos.
     * @return array<string,string>
     */
    public static function claveActual(): array
    {
        $guardado = is_file(Ia::archivo()) ? leer_php_fresco(Ia::archivo()) : null;
        $guardado = is_array($guardado) ? $guardado : [];
        $clave = trim((string) Ia::cfg('clave', ''));
        $origen = trim((string) ($guardado['clave'] ?? '')) !== '' ? 'pantalla' : ($clave !== '' ? 'local' : 'ninguna');
        return ['origen' => $origen, 'final' => $clave !== '' ? substr($clave, -4) : '', 'modo' => (string) Ia::cfg('modo', 'apagado'),
            'modelo' => (string) Ia::cfg('modelo', ''), 'modelo_asistente' => (string) Ia::cfg('modelo_asistente', ''), 'hay_archivo' => $guardado !== [] ? '1' : ''];
    }

    /**
     * Sistema → IA (master): la clave de Anthropic, el modo y los modelos se cargan por pantalla (0.87.0, D-229) en storage/ia.php, que gana sobre
     * config/local.php. Clave vacía = se conserva la guardada. «Probar y guardar» hace un pedido mínimo a Anthropic y solo guarda si contestó.
     */
    public static function guardarClave(Request $req, array $params): Response
    {
        if (!self::esPanel()) {
            return new Response(403);
        }
        if (!empty($req->post['quitar'])) {
            @unlink(Ia::archivo());
            Session::flash('ok', 'Se quitó la clave cargada por pantalla: la IA usa lo de config/local.php (si hay).');
            return Response::redirect(url('/sistema/ia'));
        }
        $anterior = is_file(Ia::archivo()) ? leer_php_fresco(Ia::archivo()) : null;
        $anterior = is_array($anterior) ? $anterior : [];
        $modo = (string) ($req->post['ia_modo'] ?? 'produccion');
        if (!in_array($modo, ['apagado', 'simulado', 'produccion'], true)) {
            $modo = 'produccion';
        }
        $clave = trim((string) ($req->post['ia_clave'] ?? ''));
        $modelo = trim((string) ($req->post['ia_modelo'] ?? ''));
        $modeloAsis = trim((string) ($req->post['ia_modelo_asistente'] ?? ''));
        foreach ([$modelo, $modeloAsis] as $m) {
            if ($m !== '' && preg_match('/^claude-[a-z0-9.\-]{2,60}$/', $m) !== 1) {
                Session::flash('error', 'El modelo tiene que ser un nombre de modelo de Claude, por ejemplo claude-sonnet-5-5.');
                return Response::redirect(url('/sistema/ia') . '#clave');
            }
        }
        if ($clave !== '' && preg_match('/^[A-Za-z0-9_\-]{20,300}$/', $clave) !== 1) {
            Session::flash('error', 'Esa clave no tiene la forma de una clave de API de Anthropic (se copia de console.anthropic.com → API keys).');
            return Response::redirect(url('/sistema/ia') . '#clave');
        }
        $nuevo = ['modo' => $modo, 'clave' => $clave !== '' ? $clave : (string) ($anterior['clave'] ?? ''), 'modelo' => $modelo, 'modelo_asistente' => $modeloAsis];
        if ($modo === 'produccion' && $nuevo['clave'] === '' && trim((string) \App\Core\Config::get('ia.clave', '')) === '') {
            Session::flash('error', 'Para el modo producción hace falta la clave de Anthropic.');
            return Response::redirect(url('/sistema/ia') . '#clave');
        }
        $msg = '';
        if (!empty($req->post['probar'])) {
            $previo = Ia::$archivo;
            $tmp = self::escribir($nuevo, Ia::archivo() . '.prueba');
            Ia::$archivo = $tmp;
            try {
                $r = Ia::llamar('Contestá solo con la palabra OK.', [['type' => 'text', 'text' => 'Probando la conexión.']], 16, null, 'prueba');
                $msg = ' Anthropic contestó «' . mb_substr(trim($r['texto']), 0, 20) . '» con ' . $r['modelo'] . '.';
            } catch (\Throwable $e) {
                Session::flash('error', 'No se guardó: la prueba falló. ' . $e->getMessage());
                return Response::redirect(url('/sistema/ia') . '#clave');
            } finally {
                Ia::$archivo = $previo;
                @unlink($tmp);
            }
        }
        self::escribir($nuevo, Ia::archivo());
        Session::flash('ok', 'IA del master guardada (modo ' . $modo . ').' . $msg);
        return Response::redirect(url('/sistema/ia') . '#clave');
    }

    /** @param array<string,string> $datos */
    private static function escribir(array $datos, string $archivo): string
    {
        @mkdir(dirname($archivo), 0775, true);
        $tmp = $archivo . '.tmp';
        file_put_contents($tmp, "<?php\n// Sistema → IA (lo graba la pantalla; no va al repositorio).\nreturn " . var_export($datos, true) . ";\n", LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $archivo);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($archivo, true);
        }
        return $archivo;
    }
}
