<?php
declare(strict_types=1);

namespace App\Modules\Creditos;

use App\Core\Db;
use App\Core\Orden;
use App\Core\Session;
use App\Core\Valida;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;
use App\Modules\Comprobantes\ComprobantesController;
use App\Modules\Configuracion\Configuracion;

/**
 * Créditos personales (módulo «creditos»): créditos otorgados, ficha con el plan de pagos, contrato y libreta para imprimir, simulador,
 * planes, límites de los clientes y configuración. Se otorgan desde «Cómo se paga» de la factura o el presupuesto (ComprobantesService).
 */
final class CreditosController
{
    private const ORDEN = [
        'numero' => 'cr.id', 'fecha' => 'cr.fecha, cr.id', 'cliente' => 'k.razon_social, cr.id', 'total' => 'cr.total', 'saldo' => 's.saldo',
        'vencido' => 's.vencido', 'proximo' => 's.proximo IS NULL, s.proximo',
    ];

    /** @param string[] $claves @return array<string,string> */
    private static function filtros(Request $req, array $claves): array
    {
        return array_map(static fn ($x) => is_string($x) ? trim($x) : '', array_intersect_key($req->query, array_flip($claves)));
    }

    // ------------------------------------------------------------------ créditos

    public static function index(Request $req, array $params): Response
    {
        $f = self::filtros($req, ['q', 'estado', 'desde', 'hasta', 'orden', 'cliente']);
        if (!array_key_exists('estado', $req->query)) {
            $f['estado'] = 'vigente';
        }
        $iso = $f;
        foreach (['desde', 'hasta'] as $k) {
            $iso[$k] = ($f[$k] ?? '') !== '' ? (Valida::fecha($f[$k]) ?? '') : '';
        }
        $pagina = max(1, (int) ($req->query['pagina'] ?? 1));
        $por = Configuracion::porPagina();
        $r = (new CreditosService())->listar($iso, $pagina, $por, Orden::sql(self::ORDEN, (string) ($f['orden'] ?? ''), 'cr.id DESC'));
        return Response::html(View::render('creditos/lista', ['title' => 'Créditos otorgados', 'nav' => 'creditos', 'f' => $f,
            'filas' => $r['filas'], 'total' => $r['total'], 'pagina' => $pagina, 'porPagina' => $por]));
    }

    public static function ver(Request $req, array $params): Response
    {
        $c = (new CreditosService())->ver((int) $params['id']);
        if ($c === null) {
            return new Response(404);
        }
        return Response::html(View::render('creditos/ver', ['title' => 'Crédito N.º ' . (int) $c['id'], 'nav' => 'creditos', 'c' => $c]));
    }

    /** Contrato / solicitud de crédito para imprimir y firmar (art. 36 de la Ley 24.240: precio de contado, financiado, TEA, CFT, cuotas). */
    public static function contrato(Request $req, array $params): Response
    {
        $c = (new CreditosService())->ver((int) $params['id']);
        if ($c === null) {
            return new Response(404);
        }
        return Response::html(View::render('creditos/contrato', ['c' => $c, 'empresa' => self::empresa(), 'cfg' => CreditosConfig::todo()], null));
    }

    /** Libreta de pagos: un cupón por cuota con el vencimiento y el importe. */
    public static function libreta(Request $req, array $params): Response
    {
        $c = (new CreditosService())->ver((int) $params['id']);
        if ($c === null) {
            return new Response(404);
        }
        return Response::html(View::render('creditos/libreta', ['c' => $c, 'empresa' => self::empresa()], null));
    }

    /** @return array<string,mixed> */
    private static function empresa(): array
    {
        return Db::pdo()->query('SELECT empresa, cuit, tk_direccion, tk_telefono, mail FROM parametros WHERE id = 1')->fetch() ?: [];
    }

    // ------------------------------------------------------------------ simulador

    /** Simulador: cuánto queda la cuota en cada plan para un precio (y, con cliente, si le alcanza el límite). */
    public static function simulador(Request $req, array $params): Response
    {
        $svc = new CreditosService();
        $f = self::filtros($req, ['monto', 'anticipo', 'cliente', 'plan', 'iva']);
        $monto = Valida::decimal($f['monto'] ?? '') ?? 0.0;
        $anticipo = Valida::decimal($f['anticipo'] ?? '') ?? 0.0;
        $iva = ($f['iva'] ?? '') === '' ? 0.0 : (float) (Valida::decimal($f['iva']) ?? 0);
        $cliente = (int) ($f['cliente'] ?? 0) > 0 ? self::cliente((int) $f['cliente']) : null;
        $lim = $cliente !== null ? $svc->limite($cliente) : null;
        $planes = [];
        $detalle = null;
        if ($monto > 0) {
            $capital = round($monto - $anticipo, 2);
            foreach ($svc->planes() as $p) {
                if ($p['metodo'] === 'manual') {
                    continue;
                }
                $calc = CreditoCalculo::calcular(self::datosPlan($p), $capital, date('Y-m-d'), null, CreditosService::opciones($iva));
                $obs = [];
                if ($anticipo + 0.004 < round($monto * (float) $p['anticipo_minimo'] / 100, 2)) {
                    $obs[] = 'Anticipo mínimo ' . CreditosService::pct((float) $p['anticipo_minimo']);
                }
                if ($p['monto_minimo'] !== null && $capital + 0.004 < (float) $p['monto_minimo']) {
                    $obs[] = 'Desde ' . CreditosService::plata((float) $p['monto_minimo']);
                }
                if ($p['monto_maximo'] !== null && $capital > (float) $p['monto_maximo'] + 0.004) {
                    $obs[] = 'Hasta ' . CreditosService::plata((float) $p['monto_maximo']);
                }
                if ($calc['ok'] && $lim !== null) {
                    foreach (CreditosService::excesos($lim, $capital, $calc['total'], $calc['valor_cuota'], (string) $p['frecuencia']) as $x) {
                        $obs[] = $x;
                    }
                }
                $planes[] = ['plan' => $p, 'calc' => $calc, 'obs' => $obs];
                if ((int) ($f['plan'] ?? 0) === (int) $p['id'] && $calc['ok']) {
                    $detalle = ['plan' => $p, 'calc' => $calc];
                }
            }
        }
        return Response::html(View::render('creditos/simulador', ['title' => 'Simulador de cuotas', 'nav' => 'creditos_simulador', 'f' => $f, 'monto' => $monto,
            'anticipo' => $anticipo, 'cliente' => $cliente, 'lim' => $lim, 'planes' => $planes, 'detalle' => $detalle]));
    }

    /**
     * Cálculo para la pantalla de cobro (JSON): plan, contado, anticipo, primer_vto, cliente, garante, valor_cuota, iva.
     * Muestra las cuotas aunque el límite no alcance (lo dice en «excesos»); el servidor vuelve a validar todo al emitir.
     */
    public static function simular(Request $req, array $params): Response
    {
        $svc = new CreditosService();
        $q = $req->query;
        $plan = $svc->plan((int) ($q['plan'] ?? 0));
        if ($plan === null || (int) $plan['activo'] !== 1) {
            return Response::json(['ok' => false, 'errores' => ['Elegí el plan de cuotas.']]);
        }
        $contado = Valida::decimal((string) ($q['contado'] ?? '')) ?? 0.0;
        $anticipo = Valida::decimal((string) ($q['anticipo'] ?? '')) ?? 0.0;
        $iva = (float) (Valida::decimal((string) ($q['iva'] ?? '')) ?? 0);
        $primer = trim((string) ($q['primer_vto'] ?? '')) !== '' ? Valida::fecha((string) $q['primer_vto']) : null;
        $dp = self::datosPlan($plan);
        if ($plan['metodo'] === 'manual') {
            $dp['cuota_manual'] = Valida::decimal((string) ($q['valor_cuota'] ?? '')) ?? 0.0;
        }
        $capital = round($contado - $anticipo, 2);
        $calc = CreditoCalculo::calcular($dp, $capital, date('Y-m-d'), $primer !== null && $primer > date('Y-m-d') ? $primer : null, CreditosService::opciones($iva));
        $out = ['ok' => $calc['ok'], 'errores' => $calc['ok'] ? [] : [(string) $calc['error']], 'avisos' => [], 'excesos' => [], 'capital' => $capital,
            'total' => $calc['total'], 'interes' => $calc['interes'], 'valor_cuota' => $calc['valor_cuota'], 'tna' => $calc['tna'], 'tea' => $calc['tea'], 'cft' => $calc['cft'],
            'cuotas' => array_map(static fn (array $c) => ['numero' => $c['numero'], 'vencimiento' => fecha($c['vencimiento']), 'total' => $c['total']], $calc['cuotas']),
            'plan' => ['metodo' => $plan['metodo'], 'anticipo_minimo' => (float) $plan['anticipo_minimo'], 'exige_garante' => (int) $plan['exige_garante'] === 1
                && ($plan['garante_desde'] === null || $capital + 0.004 >= (float) $plan['garante_desde'])]];
        $minimo = round($contado * (float) $plan['anticipo_minimo'] / 100, 2);
        if ($anticipo + 0.004 < $minimo) {
            $out['avisos'][] = 'El plan pide un anticipo de al menos ' . CreditosService::plata($minimo) . '.';
        }
        $cliente = self::cliente((int) ($q['cliente'] ?? 0));
        if ($cliente !== null) {
            $lim = $svc->limite($cliente);
            $out['limite'] = $lim;
            if ($calc['ok']) {
                $out['excesos'] = CreditosService::excesos($lim, $capital, $calc['total'], $calc['valor_cuota'], (string) $plan['frecuencia']);
            }
        }
        $g = (int) ($q['garante'] ?? 0);
        if ($g > 0 && ($sit = $svc->situacion($g)) !== null) {
            $out['garante'] = ['nombre' => $sit['cliente']['razon_social'], 'creditos' => $sit['creditos'], 'deuda' => $sit['deuda'], 'vencido' => $sit['vencido'],
                'garantias' => $sit['garantias'], 'garantizado' => $sit['garantizado']];
        }
        $out['puede_exceder'] = Auth::puede('creditos.exceder');
        return Response::json($out);
    }

    public static function buscarCliente(Request $req, array $params): Response
    {
        return ComprobantesController::buscarCliente($req, $params);
    }

    /** @return array<string,mixed>|null */
    private static function cliente(int $codigo): ?array
    {
        if ($codigo <= 0) {
            return null;
        }
        $st = Db::pdo()->prepare('SELECT * FROM clientes WHERE codigo = ?');
        $st->execute([$codigo]);
        return $st->fetch() ?: null;
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private static function datosPlan(array $p): array
    {
        return ['metodo' => (string) $p['metodo'], 'frecuencia' => (string) $p['frecuencia'], 'cuotas' => (int) $p['cuotas'],
            'coeficiente' => $p['coeficiente'] !== null ? (float) $p['coeficiente'] : null, 'tasa' => $p['tasa'] !== null ? (float) $p['tasa'] : null, 'cuota_manual' => null];
    }

    // ------------------------------------------------------------------ planes

    public static function planes(Request $req, array $params): Response
    {
        return Response::html(View::render('creditos/planes', ['title' => 'Planes de cuotas', 'nav' => 'creditos_planes', 'planes' => (new CreditosService())->planes(false)]));
    }

    public static function planNuevo(Request $req, array $params): Response
    {
        return self::formPlan(['frecuencia' => 'mensual', 'metodo' => 'coeficiente', 'activo' => '1'], [], null);
    }

    public static function planEditar(Request $req, array $params): Response
    {
        $p = (new CreditosService())->plan((int) $params['id']);
        if ($p === null) {
            return new Response(404);
        }
        foreach (['coeficiente', 'tasa', 'anticipo_minimo', 'monto_minimo', 'monto_maximo', 'garante_desde'] as $k) {
            $p[$k] = $p[$k] === null ? '' : numero($p[$k], $k === 'coeficiente' || $k === 'tasa' ? 4 : 2);
        }
        return self::formPlan($p, [], (int) $params['id']);
    }

    public static function planGuardar(Request $req, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $svc = new CreditosService();
        if ($id !== null && $svc->plan($id) === null) {
            return new Response(404);
        }
        $r = $svc->guardarPlan($req->post, $id);
        if (!$r['ok']) {
            return self::formPlan($req->post, $r['errores'], $id, 422);
        }
        Session::flash('ok', 'Plan guardado.');
        return Response::redirect(url('/creditos/planes'));
    }

    /** @param array<string,mixed> $datos @param array<string,string> $errores */
    private static function formPlan(array $datos, array $errores, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('creditos/plan_form', ['title' => $id === null ? 'Nuevo plan de cuotas' : 'Modificar plan', 'nav' => 'creditos_planes',
            'datos' => $datos, 'errores' => $errores, 'id' => $id]), $status);
    }

    // ------------------------------------------------------------------ límites

    public static function limites(Request $req, array $params): Response
    {
        $f = self::filtros($req, ['q', 'ver', 'orden']);
        if (!array_key_exists('ver', $req->query)) {
            $f['ver'] = 'con_creditos';
        }
        $w = ['k.activo = 1'];
        $p = [];
        if (($f['q'] ?? '') !== '') {
            $w[] = '(k.razon_social LIKE ? OR k.codigo = ? OR k.cuit = ?)';
            $digitos = (string) preg_replace('/\D/', '', $f['q']);
            array_push($p, '%' . $f['q'] . '%', ctype_digit($f['q']) ? (int) $f['q'] : -1, strlen($digitos) === 11 ? (int) $digitos : -1);
        }
        if ($f['ver'] === 'con_creditos') {
            $w[] = 'EXISTS (SELECT 1 FROM creditos cr WHERE cr.cliente = k.codigo)';
        } elseif ($f['ver'] === 'con_limite') {
            $w[] = '(k.limite_creditos IS NOT NULL OR k.ingreso_mensual IS NOT NULL)';
        }
        $pdo = Db::pdo();
        $where = ' WHERE ' . implode(' AND ', $w);
        $st = $pdo->prepare('SELECT COUNT(*) FROM clientes k' . $where);
        $st->execute($p);
        $total = (int) $st->fetchColumn();
        $pagina = max(1, (int) ($req->query['pagina'] ?? 1));
        $por = Configuracion::porPagina();
        $orden = Orden::sql(['cliente' => 'k.razon_social', 'codigo' => 'k.codigo', 'limite' => 'k.limite_creditos IS NULL, k.limite_creditos', 'ingreso' => 'k.ingreso_mensual IS NULL, k.ingreso_mensual'],
            (string) ($f['orden'] ?? ''), 'k.razon_social, k.codigo');
        $st = $pdo->prepare('SELECT k.* FROM clientes k' . $where . ' ORDER BY ' . $orden . ' LIMIT ' . $por . ' OFFSET ' . (($pagina - 1) * $por));
        $st->execute($p);
        $svc = new CreditosService();
        $filas = array_map(static fn (array $k) => $k + ['lim' => $svc->limite($k)], $st->fetchAll());
        return Response::html(View::render('creditos/limites', ['title' => 'Límites de crédito', 'nav' => 'creditos_limites', 'f' => $f, 'filas' => $filas,
            'total' => $total, 'pagina' => $pagina, 'porPagina' => $por]));
    }

    public static function limite(Request $req, array $params): Response
    {
        $k = self::cliente((int) $params['codigo']);
        if ($k === null) {
            return new Response(404);
        }
        return self::formLimite($k, ['limite_creditos' => $k['limite_creditos'] === null ? '' : numero($k['limite_creditos']),
            'ingreso_mensual' => $k['ingreso_mensual'] === null ? '' : numero($k['ingreso_mensual'])], []);
    }

    public static function limiteGuardar(Request $req, array $params): Response
    {
        $k = self::cliente((int) $params['codigo']);
        if ($k === null) {
            return new Response(404);
        }
        $err = [];
        $val = [];
        foreach (['limite_creditos' => 'El límite', 'ingreso_mensual' => 'El ingreso'] as $c => $txt) {
            $t = trim((string) ($req->post[$c] ?? ''));
            if ($t === '') {
                $val[$c] = null;
                continue;
            }
            $v = Valida::decimal($t);
            if ($v === null || $v < 0 || $v > 99999999999.0) {
                $err[$c] = $txt . ' no es válido.';
            } else {
                $val[$c] = round($v, 2);
            }
        }
        if ($err !== []) {
            return self::formLimite($k, $req->post, $err, 422);
        }
        Db::pdo()->prepare('UPDATE clientes SET limite_creditos = ?, ingreso_mensual = ? WHERE codigo = ?')->execute([$val['limite_creditos'], $val['ingreso_mensual'], $k['codigo']]);
        Session::flash('ok', 'Límite de ' . $k['razon_social'] . ' guardado.');
        return Response::redirect(url('/creditos/limites/' . (int) $k['codigo']));
    }

    /** @param array<string,mixed> $k @param array<string,mixed> $datos @param array<string,string> $errores */
    private static function formLimite(array $k, array $datos, array $errores, int $status = 200): Response
    {
        $svc = new CreditosService();
        $creditos = $svc->listar(['cliente' => (int) $k['codigo']], 1, 100, 'cr.id DESC')['filas'];
        return Response::html(View::render('creditos/limite', ['title' => 'Límite de ' . $k['razon_social'], 'nav' => 'creditos_limites', 'k' => $k,
            'lim' => $svc->limite($k), 'datos' => $datos, 'errores' => $errores, 'creditos' => $creditos, 'situacion' => $svc->situacion((int) $k['codigo'])]), $status);
    }

    // ------------------------------------------------------------------ configuración

    public static function configuracion(Request $req, array $params): Response
    {
        return Response::html(View::render('creditos/configuracion', ['title' => 'Configuración de créditos', 'nav' => 'creditos_config', 'valores' => CreditosConfig::todo(), 'errores' => []]));
    }

    public static function configuracionGuardar(Request $req, array $params): Response
    {
        $err = CreditosConfig::guardar($req->post, Auth::id());
        if ($err !== []) {
            return Response::html(View::render('creditos/configuracion', ['title' => 'Configuración de créditos', 'nav' => 'creditos_config',
                'valores' => array_merge(CreditosConfig::todo(), array_map('strval', array_intersect_key($req->post, CreditosConfig::CAMPOS))), 'errores' => $err]), 422);
        }
        Session::flash('ok', 'Configuración de créditos guardada.');
        return Response::redirect(url('/creditos/configuracion'));
    }
}
