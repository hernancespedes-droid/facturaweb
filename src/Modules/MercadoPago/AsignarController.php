<?php
declare(strict_types=1);

namespace App\Modules\MercadoPago;

use App\Core\Session;
use App\Core\Valida;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;
use App\Modules\CuentaCorriente\CuentaCorrienteService;

/** Cobros de Mercado Pago sin asignar (0.85.0, módulo mp_asignar, permiso mercadopago.asignar) y el simulador de transferencias para mostrarlo. */
final class AsignarController
{
    private static function apagado(): ?Response
    {
        return MercadoPago::activo() ? null : new Response(404, View::render('mercadopago/apagado', ['title' => 'Mercado Pago', 'nav' => 'mp_asignar']));
    }

    public static function index(Request $req, array $params): Response
    {
        if ($r = self::apagado()) {
            return $r;
        }
        $svc = new AsignarService();
        (new IngresosService())->consultarSiToca();
        $bandeja = $svc->bandeja();
        if (($n = $svc->asignarSolas((int) Auth::id(), $bandeja)) > 0) {
            Session::flash('ok', $n === 1 ? 'Se asignó solo 1 cobro de confianza alta.' : "Se asignaron solos {$n} cobros de confianza alta.");
            $bandeja = $svc->bandeja();
        }
        $datos = ['bandeja' => $bandeja, 'recientes' => $svc->recientes(), 'simulado' => MercadoPago::modo() === 'simulado', 'solo' => AsignarService::soloActivo(),
            // la IA solo con lecturas contratadas (regla de Hernán, D-224); si no, invitación
            'conIa' => \App\Core\Ia::disponible(), 'haySoporte' => \App\Core\Modulos::activo('soporte') && Auth::puede('soporte.usar')];
        if (($req->query['parcial'] ?? '') === '1') {
            return Response::html(View::render('mercadopago/_asignar_bandeja', $datos, null));
        }
        return Response::html(View::render('mercadopago/asignar', $datos + ['title' => 'Cobros de Mercado Pago sin asignar', 'nav' => 'mp_asignar', 'etiqueta' => MercadoPago::etiqueta()]));
    }

    /** Elegir el cliente y qué facturas cancela un ingreso. */
    public static function ver(Request $req, array $params): Response
    {
        if ($r = self::apagado()) {
            return $r;
        }
        $svc = new AsignarService();
        $x = $svc->ingreso((int) $params['id']);
        if ($x === null) {
            return new Response(404);
        }
        $p = $svc->proponer($x);
        $ia = $svc->propuestasIa([(int) $x['id']])[(int) $x['id']] ?? null;
        $cc = new CuentaCorrienteService();
        $codigo = (int) ($req->query['cliente'] ?? ($ia['cliente'] ?? null) ?? ($p['cliente'] ?? 0));
        $cli = $codigo > 0 ? $cc->cliente($codigo) : null;
        $pend = $cli !== null ? $cc->pendientes((int) $cli['codigo'])['debitos'] : [];
        // lo que se propone cancelar: lo de la IA o la propuesta si es de este cliente; si no, por antigüedad
        $plan = $cli !== null && $ia !== null && $ia['cliente'] === (int) $cli['codigo'] ? $ia['imputar'] : ($cli !== null && $p['cliente'] === (int) $cli['codigo'] ? $p['imputar']
            : array_map(static fn ($c) => $c / 100, Asignador::porAntiguedad(array_map(static fn ($f) => ['id' => (int) $f['fe_clave'], 'saldo' => $f['saldo'], 'fecha' => $f['fecha']], $pend),
                Asignador::centavos($x['monto']))));
        return Response::html(View::render('mercadopago/asignar_ver', [
            'title' => 'Asignar un cobro de Mercado Pago', 'nav' => 'mp_asignar', 'x' => $x, 'p' => $p, 'ia' => $ia, 'cli' => $cli, 'pend' => $pend, 'plan' => $plan,
            'saldo' => $cli !== null ? $cc->saldo((int) $cli['codigo']) : 0.0,
        ]));
    }

    public static function confirmar(Request $req, array $params): Response
    {
        $id = (int) $params['id'];
        $imputar = isset($req->post['imputar']) && is_array($req->post['imputar']) && ($req->post['modo'] ?? '') === 'elegido' ? $req->post['imputar'] : null;
        $r = (new AsignarService())->confirmar($id, (int) ($req->post['cliente'] ?? 0), $imputar, (int) Auth::id(), substr((string) ($req->post['confianza'] ?? ''), 0, 1));
        if (($req->post['ajax'] ?? '') === '1') {
            return Response::json($r, $r['ok'] ? 200 : 422);
        }
        if (!$r['ok']) {
            Session::flash('error', $r['error'] ?? 'No se pudo asignar.');
            return Response::redirect(url('/mercadopago/asignar/' . $id) . (($c = (int) ($req->post['cliente'] ?? 0)) > 0 ? '?cliente=' . $c : ''));
        }
        Session::flash('ok', 'Listo: recibo ' . $r['numero'] . ' emitido y la deuda bajó.');
        return Response::redirect(url('/mercadopago/asignar'));
    }

    /** Confirma todas las propuestas de confianza alta que se ven en la bandeja. */
    public static function confirmarAltas(Request $req, array $params): Response
    {
        $svc = new AsignarService();
        $ids = array_map('intval', (array) ($req->post['ids'] ?? []));
        $n = 0;
        $errores = [];
        foreach ($svc->bandeja() as $x) {
            $p = $x['propuesta'];
            if (in_array((int) $x['id'], $ids, true) && $p['confianza'] === Asignador::ALTA && $p['cliente'] !== null) {
                $r = $svc->confirmar((int) $x['id'], (int) $p['cliente'], null, (int) Auth::id(), Asignador::ALTA);
                $r['ok'] ? $n++ : $errores[] = $r['error'] ?? '';
            }
        }
        Session::flash($errores === [] ? 'ok' : 'error', ($n === 1 ? 'Se asignó 1 cobro.' : "Se asignaron {$n} cobros.") . ($errores !== [] ? ' ' . implode(' ', array_unique($errores)) : ''));
        return Response::redirect(url('/mercadopago/asignar'));
    }

    /** «Preguntarle a la IA» por un cobro (gasta una lectura, D-224). */
    public static function ia(Request $req, array $params): Response
    {
        $r = (new AsignarService())->preguntarIa((int) $params['id'], (int) Auth::id());
        if (!$r['ok']) {
            Session::flash('error', $r['error'] ?? 'La IA no pudo contestar.');
        } else {
            $p = $r['propuesta'];
            Session::flash('ok', $p['cliente'] !== null ? 'La IA propone un cliente: revisalo y confirmalo.' : 'La IA tampoco encontró a quién corresponde: elegilo a mano.');
        }
        return Response::redirect(url('/mercadopago/asignar'));
    }

    /** «Preguntarle a la IA por las de confianza baja» (hasta AsignadorIa::TOPE_TODAS por toque). */
    public static function iaTodas(Request $req, array $params): Response
    {
        $r = (new AsignarService())->preguntarIaTodas((int) Auth::id());
        $n = $r['preguntadas'];
        $txt = $n === 0 ? '' : ($n === 1 ? 'La IA revisó 1 cobro' : "La IA revisó {$n} cobros") . ' y propone cliente para ' . $r['con_cliente'] . '.';
        Session::flash($r['error'] === '' ? 'ok' : 'error', trim($txt . ' ' . $r['error']) ?: 'No hay cobros de confianza baja sin revisar.');
        return Response::redirect(url('/mercadopago/asignar'));
    }

    public static function noEs(Request $req, array $params): Response
    {
        $r = (new AsignarService())->noEsCobranza((int) $params['id'], (int) Auth::id());
        Session::flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Quedó como que no es cobranza (se puede deshacer abajo).' : ($r['error'] ?? ''));
        return Response::redirect(url('/mercadopago/asignar'));
    }

    public static function deshacer(Request $req, array $params): Response
    {
        $r = (new AsignarService())->deshacer((int) $params['id'], (int) Auth::id());
        Session::flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Deshecho: el recibo quedó anulado y el cobro volvió a la bandeja.' : ($r['error'] ?? ''));
        return Response::redirect(url('/mercadopago/asignar'));
    }

    public static function buscarCliente(Request $req, array $params): Response
    {
        return \App\Modules\Comprobantes\ComprobantesController::buscarCliente($req, $params);
    }

    // ---------------------------------------------------------------- simulador para mostrar (modo simulado)

    /** Pantalla para el celular: «manda una transferencia» a la cuenta de Mercado Pago (solo en modo simulado). */
    public static function simulador(Request $req, array $params): Response
    {
        if (MercadoPago::modo() !== 'simulado') {
            return new Response(404, View::render('mercadopago/apagado', ['title' => 'Mercado Pago', 'nav' => 'mp_asignar']));
        }
        $enviado = Session::get('mp_sim_enviado');
        Session::forget('mp_sim_enviado');
        return Response::html(View::render('mercadopago/asignar_simulador', ['title' => 'Simulador de transferencias', 'nav' => 'mp_asignar',
            'enviado' => is_string($enviado) ? $enviado : null]));
    }

    /**
     * «Preparar la demo» / «Limpiar la demo» (0.86.1, D-227): lo mismo que bin/demo-cobros-mp.php, desde la web (el hosting no tiene SSH).
     * Solo en modo simulado y solo Administrador o Master.
     */
    public static function demo(Request $req, array $params): Response
    {
        if (MercadoPago::modo() !== 'simulado') {
            return new Response(404);
        }
        if (!Auth::esAdmin() && !Auth::esMaster()) {
            return new Response(403, 'Solo un Administrador puede preparar la demo.');
        }
        $demo = new DemoCobros();
        if (($req->post['accion'] ?? '') === 'limpiar') {
            $r = $demo->limpiar((int) Auth::id());
            Session::flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Demo limpia: se anuló lo cobrado y los clientes de la demo quedaron inactivos.' : (string) $r['error']);
        } else {
            $r = $demo->preparar((int) Auth::id());
            Session::flash($r['ok'] ? 'ok' : 'error', $r['ok']
                ? 'Demo lista: ' . implode(', ', array_map(static fn (string $n, float $s) => $n . ' debe ' . plata_dec($s), array_keys($r['deudas']), $r['deudas'])) . '.'
                : (string) $r['error']);
        }
        return Response::redirect(url('/mercadopago/asignar'));
    }

    public static function simularTransferencia(Request $req, array $params): Response
    {
        if (MercadoPago::modo() !== 'simulado') {
            return new Response(404);
        }
        $monto = Valida::decimal((string) ($req->post['monto'] ?? ''));
        $nombre = trim((string) ($req->post['pagador'] ?? ''));
        $doc = Asignador::numeros((string) ($req->post['doc'] ?? ''));
        if ($monto === null || $monto <= 0 || $monto > 99999999) {
            Session::flash('error', 'Escribí un importe mayor que cero.');
        } elseif ($doc !== '' && (strlen($doc) < 7 || strlen($doc) > 11)) {
            Session::flash('error', 'El CUIT, CUIL o DNI no es válido.');
        } else {
            $tipo = strlen($doc) === 11 ? 'CUIT ' : (strlen($doc) > 0 ? 'DNI ' : '');
            $id = (new IngresosService())->simular((float) $monto, $nombre !== '' ? $nombre : 'Transferencia de prueba', trim((string) ($req->post['concepto'] ?? '')), '', $tipo . $doc, 'bank_transfer');
            Session::set('mp_sim_enviado', 'Transferencia de ' . plata_dec((float) $monto) . ($nombre !== '' ? ' de ' . $nombre : '') . ' enviada' . ($id === null ? ' (no se registró)' : '') . '.');
        }
        return Response::redirect(url('/mercadopago/asignar/simulador'));
    }
}
