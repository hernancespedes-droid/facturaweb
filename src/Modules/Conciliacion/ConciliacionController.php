<?php
declare(strict_types=1);

namespace App\Modules\Conciliacion;

use App\Core\Ia;
use App\Core\Modulos;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/** Caja → Conciliar el banco (0.81.0, módulo conciliacion_banco, D-200…D-206). */
final class ConciliacionController
{
    /** El archivo que espera que el usuario elija las columnas (Excel/CSV con títulos que no se reconocieron). */
    private const SESION = 'conciliacion_archivo';
    private const ARCHIVO_MAX = 10 * 1024 * 1024;

    public static function index(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $editar = (int) ($req->query['cuenta'] ?? 0);
        return Response::html(View::render('conciliacion/index', ['title' => 'Conciliar el banco', 'nav' => 'conciliacion', 'cuentas' => $svc->cuentas(),
            'extractos' => $svc->extractos(), 'formas' => $svc->formasBancarias(), 'formasOmision' => $svc->formasPorOmision(), 'conIa' => Ia::disponible(),
            'editar' => $editar > 0 ? $svc->cuenta($editar) : null, 'puede' => Auth::puede('conciliacion.conciliar'), 'errores' => [], 'datos' => null]));
    }

    public static function guardarCuenta(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $id = (int) ($req->post['id'] ?? 0);
        $r = $svc->guardarCuenta($id ?: null, $req->post);
        if (!$r['ok']) {
            return Response::html(View::render('conciliacion/index', ['title' => 'Conciliar el banco', 'nav' => 'conciliacion', 'cuentas' => $svc->cuentas(),
                'extractos' => $svc->extractos(), 'formas' => $svc->formasBancarias(), 'formasOmision' => $svc->formasPorOmision(), 'conIa' => Ia::disponible(),
                'editar' => $id ? $svc->cuenta($id) : null, 'puede' => true, 'errores' => $r['errores'], 'datos' => $req->post]), 422);
        }
        Session::flash('ok', 'Se guardó la cuenta.');
        return Response::redirect(url('/conciliacion'));
    }

    /** Sube el extracto: Excel/CSV/TXT en el código, PDF con IA. */
    public static function subir(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/conciliacion'));
        $svc = new ConciliacionService();
        $cuenta = $svc->cuenta((int) ($req->post['cuenta'] ?? 0));
        if ($cuenta === null) {
            Session::flash('error', 'Elegí la cuenta del banco.');
            return $volver;
        }
        $f = $req->files['extracto'] ?? null;
        if (!is_array($f) || (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) ($f['tmp_name'] ?? ''))) {
            Session::flash('error', (int) ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'El archivo es muy pesado.' : 'Elegí el archivo del extracto.');
            return $volver;
        }
        if ((int) $f['size'] > self::ARCHIVO_MAX) {
            Session::flash('error', 'El extracto puede pesar hasta 10 MB.');
            return $volver;
        }
        $nombre = mb_substr(basename((string) $f['name']), 0, 150);
        $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        $bytes = (string) file_get_contents((string) $f['tmp_name']);
        if ($ext === 'pdf' || str_starts_with($bytes, '%PDF')) {
            @set_time_limit(240);
            try {
                $l = LectorExtracto::pdf($bytes, $nombre);
            } catch (\RuntimeException $e) {
                Session::flash('error', $e->getMessage());
                return $volver;
            }
            $n = LectorExtracto::normalizar($l['movimientos'], $l['saldo_inicial'], $l['saldo_final']);
            $n['notas'] = array_merge($l['notas'], $n['notas']);
            return self::grabar($svc, (int) $cuenta['id'], $n, $nombre, 'pdf', true);
        }
        if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
            Session::flash('error', $ext === 'xls' ? 'El Excel viejo (.xls) no se puede leer: abrilo en Excel y guardalo como .xlsx o CSV.' : 'El extracto tiene que ser Excel (.xlsx), CSV, TXT o PDF.');
            return $volver;
        }
        return self::leerPlanilla($svc, $cuenta, $bytes, $nombre, null);
    }

    /** Lee el Excel/CSV con las columnas reconocidas, las de la cuenta o las que eligió el usuario. @param array<string,mixed> $cuenta @param array<string,mixed>|null $modelo */
    private static function leerPlanilla(ConciliacionService $svc, array $cuenta, string $bytes, string $nombre, ?array $modelo): Response
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'fwc');
        file_put_contents($tmp, $bytes);
        try {
            $r = LectorExtracto::planilla($tmp, $nombre, $modelo);
            if (!$r['ok'] && $modelo === null && is_array($cuenta['modelo_datos'] ?? null)) {
                $r = LectorExtracto::planilla($tmp, $nombre, $cuenta['modelo_datos']); // las columnas que se eligieron la vez anterior
            }
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return Response::redirect(url('/conciliacion'));
        } finally {
            @unlink($tmp);
        }
        if (!$r['ok']) {
            Session::set(self::SESION, ['cuenta' => (int) $cuenta['id'], 'nombre' => $nombre, 'bytes' => base64_encode($bytes), 'filas' => $r['filas'] ?? [], 'error' => $r['error'] ?? null]);
            return Response::redirect(url('/conciliacion/columnas'));
        }
        $svc->guardarModelo((int) $cuenta['id'], $r['modelo']);
        $n = LectorExtracto::normalizar($r['movimientos'], $r['saldo_inicial'] ?? null);
        return self::grabar($svc, (int) $cuenta['id'], $n, $nombre, strtolower(pathinfo($nombre, PATHINFO_EXTENSION)), false);
    }

    /** @param array<string,mixed> $n */
    private static function grabar(ConciliacionService $svc, int $cuentaId, array $n, string $nombre, string $formato, bool $conIa): Response
    {
        $g = $svc->grabarExtracto($cuentaId, $n, $nombre, $formato, $conIa, (int) Auth::id());
        if (!$g['ok']) {
            Session::flash('error', (string) $g['error']);
            return Response::redirect(url('/conciliacion'));
        }
        Session::forget(self::SESION);
        $msg = 'Se leyeron ' . count($n['movimientos']) . (count($n['movimientos']) === 1 ? ' movimiento' : ' movimientos') . ($g['repetidos'] > 0 ? ' (' . $g['repetidos'] . ' ya estaban en otro extracto y no se repiten)' : '') . '.';
        if ($n['saldo_ok'] === true) {
            $msg .= ' El saldo cierra renglón por renglón.';
        }
        Session::flash($n['saldo_ok'] === false ? 'error' : 'ok', $msg . ($n['saldo_ok'] === false ? ' Ojo: ' . implode(' ', $n['notas']) : ''));
        return Response::redirect(url('/conciliacion/' . $g['id']));
    }

    /** Elegir las columnas a mano (los títulos no se reconocieron). */
    public static function columnas(Request $req, array $params): Response
    {
        $p = Session::get(self::SESION);
        if (!is_array($p)) {
            return Response::redirect(url('/conciliacion'));
        }
        return Response::html(View::render('conciliacion/columnas', ['title' => 'Elegir las columnas del extracto', 'nav' => 'conciliacion', 'p' => $p]));
    }

    public static function guardarColumnas(Request $req, array $params): Response
    {
        $p = Session::get(self::SESION);
        $svc = new ConciliacionService();
        $cuenta = is_array($p) ? $svc->cuenta((int) $p['cuenta']) : null;
        if ($cuenta === null) {
            return Response::redirect(url('/conciliacion'));
        }
        $col = static fn (string $k): ?int => isset($req->post[$k]) && $req->post[$k] !== '' ? (int) $req->post[$k] : null;
        $c = ['descripcion' => array_values(array_map('intval', array_filter((array) ($req->post['descripcion'] ?? []), static fn ($x) => $x !== '')))];
        foreach (['fecha', 'referencia', 'debito', 'credito', 'importe', 'saldo'] as $k) {
            if ($col($k) !== null) {
                $c[$k] = $col($k);
            }
        }
        if (!isset($c['fecha']) || (!isset($c['importe']) && !isset($c['debito']) && !isset($c['credito']))) {
            Session::flash('error', 'Elegí al menos la columna de la fecha y la del importe (o las de débito y crédito).');
            return Response::redirect(url('/conciliacion/columnas'));
        }
        if (isset($c['debito']) || isset($c['credito'])) {
            unset($c['importe']);
        }
        $modelo = ['fila' => max(0, (int) ($req->post['fila'] ?? 1) - 1), 'columnas' => $c];
        return self::leerPlanilla($svc, $cuenta, (string) base64_decode((string) $p['bytes']), (string) $p['nombre'], $modelo);
    }

    public static function ver(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $id = (int) $params['id'];
        $c = $svc->extracto($id);
        if ($c === null) {
            Session::flash('error', 'No se encontró ese extracto.');
            return Response::redirect(url('/conciliacion'));
        }
        $filtro = (string) ($req->query['ver'] ?? 'pendientes');
        $renglones = $svc->renglones($id);
        $propuestas = $svc->propuestas($id);
        $propuestos = [];
        foreach ($propuestas as $p) {
            array_push($propuestos, ...($p['claves'] ?? []));
        }
        return Response::html(View::render('conciliacion/ver', ['title' => 'Conciliación ' . $c['cuenta'], 'nav' => 'conciliacion', 'c' => $c, 'renglones' => $renglones,
            'propuestas' => $propuestas, 'resumen' => $svc->resumen($id, $propuestos), 'filtro' => in_array($filtro, ['pendientes', 'todos', 'listos'], true) ? $filtro : 'pendientes',
            'puede' => Auth::puede('conciliacion.conciliar'), 'recibos' => Modulos::activo('cuenta_corriente') && Auth::puede('ctacte.cobrar'),
            'compras' => Modulos::activo('compras') && Auth::puede('compras.cargar')]));
    }

    public static function seguras(Request $req, array $params): Response
    {
        $id = (int) $params['id'];
        $n = (new ConciliacionService())->confirmarSeguras($id, (int) Auth::id());
        Session::flash('ok', 'Se confirmaron ' . $n['conciliados'] . ' coincidencia(s) con el sistema y ' . $n['gastos'] . ' gasto(s) del banco.');
        return Response::redirect(url('/conciliacion/' . $id));
    }

    public static function conciliar(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $m = $svc->renglon((int) $params['id']);
        if ($m === null) {
            return Response::redirect(url('/conciliacion'));
        }
        $r = $svc->conciliar((int) $m['id'], (array) ($req->post['claves'] ?? []), (int) Auth::id());
        Session::flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Renglón conciliado.' : (string) $r['error']);
        if (!$r['ok'] && ($req->post['desde'] ?? '') === 'elegir') {
            return Response::redirect(url('/conciliacion/renglon/' . $m['id'] . '/elegir'));
        }
        return Response::redirect(url('/conciliacion/' . $m['conciliacion_id']) . '#r' . $m['id']);
    }

    public static function marcar(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $m = $svc->renglon((int) $params['id']);
        if ($m === null) {
            return Response::redirect(url('/conciliacion'));
        }
        $r = $svc->marcar((int) $m['id'], (string) ($req->post['categoria'] ?? ''), (int) Auth::id(), (string) ($req->post['nota'] ?? ''));
        Session::flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Renglón marcado.' : (string) $r['error']);
        return Response::redirect(url('/conciliacion/' . $m['conciliacion_id']) . '#r' . $m['id']);
    }

    public static function deshacer(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $m = $svc->renglon((int) $params['id']);
        if ($m === null) {
            return Response::redirect(url('/conciliacion'));
        }
        $svc->deshacer((int) $m['id']);
        Session::flash('info', 'El renglón volvió a pendiente.');
        return Response::redirect(url('/conciliacion/' . $m['conciliacion_id']) . '#r' . $m['id']);
    }

    public static function elegir(Request $req, array $params): Response
    {
        $svc = new ConciliacionService();
        $m = $svc->renglon((int) $params['id']);
        if ($m === null) {
            return Response::redirect(url('/conciliacion'));
        }
        return Response::html(View::render('conciliacion/elegir', ['title' => 'Elegir con qué se concilia', 'nav' => 'conciliacion', 'm' => $m,
            'opciones' => $svc->paraElegir((int) $m['id']), 'recibos' => Modulos::activo('cuenta_corriente') && Auth::puede('ctacte.cobrar')]));
    }

    public static function eliminar(Request $req, array $params): Response
    {
        (new ConciliacionService())->eliminarExtracto((int) $params['id']);
        Session::flash('info', 'Se borró el extracto y lo conciliado de sus renglones. Los movimientos del sistema no se tocaron.');
        return Response::redirect(url('/conciliacion'));
    }
}
