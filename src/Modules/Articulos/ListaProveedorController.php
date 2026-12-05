<?php
declare(strict_types=1);

namespace App\Modules\Articulos;

use App\Core\Db;
use App\Core\Ia;
use App\Core\IaSinCredito;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/** Artículos → Lista de precios del proveedor (0.80.0, módulo lista_proveedor, permiso articulos.precios, D-197…D-199). */
final class ListaProveedorController
{
    private const SESION = 'lista_proveedor';
    private const VENCE = 6 * 3600;
    private const ARCHIVO_MAX = 10 * 1024 * 1024;
    private const MIMES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public static function index(Request $req, array $params): Response
    {
        $ultimas = Db::pdo()->query("SELECT pa.*, u.nombre AS usuario FROM precios_actualizaciones pa LEFT JOIN usuarios u ON u.id = pa.usuario_id
            WHERE pa.parametros LIKE '%\"origen\":\"lista_proveedor\"%' ORDER BY pa.id DESC LIMIT 10")->fetchAll();
        return Response::html(View::render('articulos/lista_proveedor', ['title' => 'Lista de precios del proveedor', 'nav' => 'articulos_lista_proveedor',
            'conIa' => Ia::disponible(), 'lote' => self::lote(), 'ultimas' => $ultimas, 'proveedores' => self::proveedores()]));
    }

    public static function leer(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/articulos/lista-proveedor'));
        try {
            $subidos = self::subidos($req->files['archivos'] ?? null);
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        if ($subidos === []) {
            Session::flash('error', 'Elegí la lista del proveedor (Excel, PDF o fotos).');
            return $volver;
        }
        $op = ListaProveedor::opciones($req->post + ['precios' => '1']);
        $lector = new LectorListaPrecios();
        @set_time_limit(240);
        try {
            $planillas = array_filter($subidos, static fn ($f) => LectorListaPrecios::esPlanilla((string) $f['name']));
            if ($planillas !== []) {
                if (count($subidos) > 1) {
                    throw new \RuntimeException('Una planilla por vez (las fotos o PDF sí pueden ir juntos).');
                }
                $f = $subidos[0];
                $lectura = $lector->planilla((string) $f['tmp_name'], (string) $f['name']);
            } else {
                $archivos = [];
                foreach ($subidos as $f) {
                    $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
                    if (!isset(self::MIMES[$ext])) {
                        throw new \RuntimeException('«' . $f['name'] . '»: la lista tiene que ser Excel (.xlsx), CSV, PDF o una foto.');
                    }
                    $archivos[] = ['bytes' => (string) file_get_contents((string) $f['tmp_name']), 'mime' => self::MIMES[$ext], 'nombre' => (string) $f['name']];
                }
                $lectura = $lector->imagenes($archivos);
            }
        } catch (IaSinCredito $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        if ($lectura['items'] === []) {
            Session::flash('error', 'No se encontraron artículos con precio en la lista. ' . implode(' ', $lectura['notas']));
            return $volver;
        }
        if ($op['proveedor'] === '' && $lectura['proveedor'] !== '') {
            $op['proveedor'] = $lectura['proveedor'];
        }
        if ($lectura['con_iva'] === true && !$op['con_iva']) {
            $lectura['notas'][] = 'La lista dice que los precios incluyen IVA: tildá «Los precios incluyen IVA» y recalculá.';
        }
        if ($lectura['moneda'] === 'USD' && $op['cotizacion'] == 1.0) {
            $lectura['notas'][] = 'La lista parece estar en dólares: poné la cotización y recalculá.';
        }
        $nombre = count($subidos) === 1 ? (string) $subidos[0]['name'] : count($subidos) . ' archivos';
        $lote = (new ListaProveedor())->armar($lectura, $op, mb_substr($nombre, 0, 80));
        Session::set(self::SESION, $lote);
        $leidos = count($lote['filas']);
        $con = count(array_filter($lote['filas'], static fn ($f) => $f['articulo'] !== ''));
        Session::flash('info', 'Se leyeron ' . $leidos . ' renglón(es)' . ($lectura['con_ia'] ? ' con IA' . (Ia::$ultimo !== null ? ' (' . Ia::$ultimo['lecturas'] . ' lectura(s))' : '') : ' sin usar IA')
            . '; ' . $con . ' tienen un artículo propuesto. Revisá antes de aplicar.');
        return Response::redirect(url('/articulos/lista-proveedor/revisar'));
    }

    public static function revisar(Request $req, array $params): Response
    {
        $lote = self::lote();
        if ($lote === null) {
            Session::flash('error', 'No hay ninguna lista para revisar (o pasó mucho tiempo): subila de nuevo.');
            return Response::redirect(url('/articulos/lista-proveedor'));
        }
        return self::grilla($lote, null, null, []);
    }

    /** «Recalcular» (cambia las opciones o los artículos y vuelve a mostrar) o «Aplicar costos». */
    public static function aplicar(Request $req, array $params): Response
    {
        $lote = self::lote();
        if ($lote === null || !hash_equals((string) $lote['token'], (string) ($req->post['token'] ?? ''))) {
            Session::flash('error', 'Esa lista ya se aplicó o se descartó.');
            return Response::redirect(url('/articulos/lista-proveedor'));
        }
        $post = self::seleccion($req->post);
        $lote['opciones'] = ListaProveedor::opciones($req->post);
        // lo elegido queda en el lote (si recalcula o vuelve con errores, no lo pierde)
        foreach ($post as $i => $p) {
            if (isset($lote['filas'][$i])) {
                $lote['filas'][$i]['articulo'] = mb_strtoupper(trim((string) ($p['articulo'] ?? '')));
                $lote['filas'][$i]['usar'] = !empty($p['usar']);
            }
        }
        Session::set(self::SESION, $lote);
        if (($req->post['accion'] ?? '') !== 'aplicar') {
            return Response::redirect(url('/articulos/lista-proveedor/revisar'));
        }
        $r = (new ListaProveedor())->aplicar($lote, $post, (int) Auth::id());
        if (!$r['ok']) {
            return self::grilla($lote, null, (string) $r['error'], $r['errores'] ?? [], 422);
        }
        Session::forget(self::SESION);
        $msg = 'Se actualizó el costo de ' . $r['cambiados'] . ' artículo(s). Si algo salió mal, se deshace en «Actualización de precios».';
        if ($r['manuales'] !== []) {
            $ir = ArticulosController::preguntarPrecios($r['manuales'], 'Lista del proveedor', url('/articulos/lista-proveedor'));
            if ($ir !== null) {
                Session::flash('ok', $msg . ' Revisá si actualizás los precios de venta de los que no son automáticos.');
                return Response::redirect($ir);
            }
        }
        Session::flash('ok', $msg);
        return Response::redirect(url('/articulos/lista-proveedor'));
    }

    public static function descartar(Request $req, array $params): Response
    {
        Session::forget(self::SESION);
        Session::flash('info', 'Se descartó la lista: no se cambió nada.');
        return Response::redirect(url('/articulos/lista-proveedor'));
    }

    /**
     * Lo elegido en la grilla: llega como JSON en «seleccion» (la arma el navegador, así una lista de miles de renglones no pasa el tope de campos del hosting)
     * o, sin JavaScript, como filas[i][usar|articulo].
     * @param array<string,mixed> $in @return array<int,array{usar:bool,articulo:string}>
     */
    public static function seleccion(array $in): array
    {
        $s = json_decode((string) ($in['seleccion'] ?? ''), true);
        $filas = is_array($s) ? $s : (array) ($in['filas'] ?? []);
        $out = [];
        foreach ($filas as $i => $f) {
            if (is_array($f) && is_numeric($i)) {
                $out[(int) $i] = ['usar' => !empty($f['usar']), 'articulo' => mb_substr(trim((string) ($f['articulo'] ?? '')), 0, 15)];
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function lote(): ?array
    {
        $l = Session::get(self::SESION);
        return is_array($l) && (int) ($l['creado'] ?? 0) >= time() - self::VENCE ? $l : null;
    }

    /** @param array<string,mixed> $lote @param array<int,string> $errores */
    private static function grilla(array $lote, ?array $post, ?string $error, array $errores, int $status = 200): Response
    {
        $v = (new ListaProveedor())->vistaPrevia($lote, $post);
        return Response::html(View::render('articulos/lista_proveedor_revisar', ['title' => 'Revisar la lista del proveedor', 'nav' => 'articulos_lista_proveedor',
            'lote' => $lote, 'v' => $v, 'error' => $error, 'errores' => $errores + $v['errores'], 'proveedores' => self::proveedores()]), $status);
    }

    /** Proveedores para sugerir (los de compras, si existen, y los de listas anteriores). @return string[] */
    private static function proveedores(): array
    {
        $out = [];
        try {
            foreach (Db::pdo()->query('SELECT razon_social FROM proveedores WHERE activo = 1 ORDER BY razon_social LIMIT 300')->fetchAll(\PDO::FETCH_COLUMN) as $p) {
                $out[] = (string) $p;
            }
        } catch (\Throwable) {
            // sin compras
        }
        return $out;
    }

    /** @return array<int,array{name:string,tmp_name:string,size:int}> */
    private static function subidos(mixed $f): array
    {
        $out = [];
        if (!is_array($f) || !isset($f['name'])) {
            return $out;
        }
        $nombres = (array) $f['name'];
        foreach (array_keys($nombres) as $i) {
            $err = (int) (is_array($f['error']) ? $f['error'][$i] : $f['error']);
            $tmp = (string) (is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name']);
            $size = (int) (is_array($f['size']) ? $f['size'][$i] : $f['size']);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || $size > self::ARCHIVO_MAX) {
                throw new \RuntimeException('Cada archivo puede pesar hasta 10 MB.');
            }
            if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
                continue;
            }
            $out[] = ['name' => (string) $nombres[$i], 'tmp_name' => $tmp, 'size' => $size];
        }
        return $out;
    }
}
