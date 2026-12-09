<?php
declare(strict_types=1);

namespace App\Modules\Compras;

use App\Core\Ia;
use App\Core\Modulos;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/** Pantalla «Gasto rápido» (0.83.0, D-214…D-217): GET/POST /compras/gasto y POST /compras/gasto/dejar, con compras.cargar. */
final class GastoRapidoController
{
    /** @param array<string,mixed> $datos @param array<string,string> $errores */
    public static function form(array $datos, array $errores, ?string $operacion, int $status = 200): Response
    {
        $svc = new GastoRapidoService();
        $cs = new CentrosService();
        $uid = (int) Auth::id();
        $conCaja = Modulos::activo('caja');
        $prov = (int) ($datos['proveedor'] ?? 0) > 0 ? (new ProveedoresService())->obtener((int) $datos['proveedor']) : null;
        return Response::html(View::render('compras/gasto', [
            'title' => 'Gasto rápido', 'nav' => 'compras_gasto', 'datos' => $datos, 'errores' => $errores, 'operacion' => $operacion ?? bin2hex(random_bytes(16)),
            'conceptos' => $cs->conceptos(true), 'centros' => $cs->centros(true), 'general' => $cs->general(),
            'pendientes' => $svc->pendientes(date('Y-m')), 'fijos' => $svc->fijos(), 'recordados' => $svc->recordados(), 'ultimos' => $svc->ultimos(),
            'conCaja' => $conCaja, 'turno' => $conCaja ? (new \App\Modules\Caja\CajaService())->turnoAbierto($uid) : null,
            'prov' => $prov,
            // la foto del ticket usa IA: solo con lecturas contratadas (regla de Hernán, D-217); si no, se muestra como invitación
            'conFoto' => Ia::disponible() && Modulos::activo('compras_subir') && Auth::puede('compras.subir'),
        ]), $status);
    }

    public static function index(Request $req, array $params): Response
    {
        $d = ['fecha' => date('d/m/Y')];
        $fijoId = (int) ($req->query['fijo'] ?? 0);
        if ($fijoId > 0 && ($f = (new GastoRapidoService())->fijo($fijoId)) !== null) {
            $d += ['gasto_fijo_id' => (int) $f['id'], 'concepto_id' => (int) $f['concepto_id'], 'centro_id' => (int) ($f['centro_id'] ?? 0), 'a_quien' => $f['a_quien'],
                'detalle' => $f['detalle'], 'importe' => number_format((float) $f['importe'], 2, ',', '.'), 'origen' => $f['origen'], 'proveedor' => (int) ($f['proveedor_id'] ?? 0)];
        }
        return self::form($d, [], null);
    }

    public static function grabar(Request $req, array $params): Response
    {
        $p = $req->post;
        $op = is_string($p['operacion'] ?? null) ? $p['operacion'] : null;
        $svc = new GastoRapidoService();
        $a = $svc->armar($p);
        if (!$a['ok']) {
            return self::form($p, $a['errores'], $op, 422);
        }
        $repetir = ($p['repetir'] ?? '') === '1';
        $g = $svc->grabar($a['compra'], (int) Auth::id(), $op, ComprasService::archivosSubidos($req->files['adjuntos'] ?? null), $repetir);
        if (!$g['ok']) {
            return self::form($p, ['general' => (string) $g['error']], $op, 422);
        }
        $c = $a['compra'];
        $quien = $c['a_quien'] !== '' ? ' a ' . $c['a_quien'] : (($c['proveedor']['razon_social'] ?? '') !== '' ? ' a ' . $c['proveedor']['razon_social'] : '');
        $de = ['E' => 'Salió de tu caja.', 'T' => 'Salió del banco.', 'M' => 'Salió de Mercado Pago.', 'O' => ''][$c['origen']] ?? '';
        $mas = $repetir && ($c['gasto_fijo_id'] ?? null) === null ? ' Te lo recuerdo el mes que viene.' : '';
        Session::flash('ok', 'Listo: anoté ' . plata_dec((float) $c['total']) . ' de ' . ($c['reparto'][0]['concepto'] ?? 'gasto') . $quien . '. ' . $de . $mas);
        return Response::redirect(url('/compras/gasto'));
    }

    public static function dejar(Request $req, array $params): Response
    {
        $ok = (new GastoRapidoService())->dejarDeRepetir((int) ($req->post['id'] ?? 0));
        Session::flash('ok', $ok ? 'Listo: ese gasto ya no se repite. Lo cargado queda como está.' : 'Ese gasto fijo ya no estaba.');
        return Response::redirect(url('/compras/gasto') . '#fijos');
    }
}
