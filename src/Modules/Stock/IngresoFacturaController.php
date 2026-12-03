<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/** Stock → «Desde la factura del proveedor» (0.71.0): subir foto/imagen/PDF → revisar renglones → ingresar al stock (o abrir «Nueva compra»). */
final class IngresoFacturaController
{
    private const SESION = 'stock_factura';

    public static function compras(): bool
    {
        return \App\Core\Modulos::activo('compras') && Auth::puede('compras.cargar');
    }

    public static function subir(Request $req, array $params): Response
    {
        return Response::html(View::render('stock/factura', ['title' => 'Ingreso desde la factura del proveedor', 'nav' => 'stock_factura',
            'disponible' => LectorFacturaProveedor::disponible()]));
    }

    /** Lee los archivos con la IA y deja la lectura en la sesión (no se guarda nada más). */
    public static function leer(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/stock/desde-factura'));
        $archivos = [];
        $f = $req->files['archivos'] ?? null;
        if (is_array($f) && is_array($f['tmp_name'] ?? null)) {
            foreach ($f['tmp_name'] as $i => $tmp) {
                $err = (int) ($f['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($err !== UPLOAD_ERR_OK || !is_file((string) $tmp)) {
                    Session::flash('error', in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                        ? 'El archivo es muy pesado para el servidor: mandá una foto más chica, una captura o el PDF.' : 'No se pudo subir el archivo: probá de nuevo.');
                    return $volver;
                }
                if ((int) ($f['size'][$i] ?? 0) > \App\Core\Ia::MAX_BYTES) {
                    Session::flash('error', 'Cada archivo puede tener hasta 15 MB.');
                    return $volver;
                }
                $archivos[] = [(string) $tmp, basename(str_replace('\\', '/', (string) ($f['name'][$i] ?? 'factura')))];
            }
        }
        @set_time_limit(180);
        try {
            $lectura = (new LectorFacturaProveedor())->leer($archivos);
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        $token = bin2hex(random_bytes(10));
        $lotes = array_slice((array) Session::get(self::SESION, []), -2, null, true);
        $lotes[$token] = ['lectura' => $lectura, 'operacion' => bin2hex(random_bytes(16)), 'archivos' => array_column($archivos, 1), 'leido' => date('d/m/Y H:i')];
        Session::set(self::SESION, $lotes);
        Session::flash('info', 'Se leyeron ' . count($lectura['renglones']) . ' renglón(es). Revisá el artículo, la cantidad y el costo de cada uno contra la factura antes de cargarlos.');
        return Response::redirect(url('/stock/desde-factura/revisar') . '?t=' . $token);
    }

    /** @return array<string,mixed>|null */
    private static function lote(string $t): ?array
    {
        $l = ((array) Session::get(self::SESION, []))[$t] ?? null;
        return is_array($l) ? $l : null;
    }

    public static function revisar(Request $req, array $params): Response
    {
        $t = (string) ($req->query['t'] ?? '');
        $lote = self::lote($t);
        if ($lote === null) {
            Session::flash('error', 'Esa lectura ya no está (se cerró la sesión o pasó mucho tiempo): volvé a subir la factura.');
            return Response::redirect(url('/stock/desde-factura'));
        }
        return self::pantalla($t, $lote, null, null);
    }

    /** @param ?array<string,mixed> $post lo enviado (para volver a mostrar lo que el usuario cambió) */
    private static function pantalla(string $t, array $lote, ?array $post, ?string $error, int $status = 200, bool $preguntarRepetida = false): Response
    {
        $svc = new IngresoFactura();
        $stock = new StockService();
        $lectura = $lote['lectura'];
        return Response::html(View::render('stock/factura_revisar', ['title' => 'Revisar la factura del proveedor', 'nav' => 'stock_factura', 't' => $t,
            'lectura' => $lectura, 'filas' => $svc->reconocer($lectura), 'post' => $post, 'error' => $error, 'archivos' => (array) ($lote['archivos'] ?? []),
            'operacion' => (string) $lote['operacion'], 'ya' => $svc->yaCargada($lectura), 'preguntarRepetida' => $preguntarRepetida,
            'depositos' => $stock->depositos(), 'principal' => $stock->depositoPrincipal(), 'activo' => StockService::activo(),
            'puedeCosto' => Auth::puede('articulos.precios'), 'compras' => self::compras()]), $status);
    }

    /** «Cargar al stock»: un movimiento por renglón tildado, todo junto. */
    public static function grabar(Request $req, array $params): Response
    {
        $p = $req->post;
        $t = (string) ($p['t'] ?? '');
        $lote = self::lote($t);
        if ($lote === null) {
            Session::flash('error', 'Esa lectura ya no está: volvé a subir la factura.');
            return Response::redirect(url('/stock/desde-factura'));
        }
        $svc = new IngresoFactura();
        $lectura = $lote['lectura'];
        $filas = is_array($p['filas'] ?? null) ? $p['filas'] : [];
        $conCosto = Auth::puede('articulos.precios');
        $v = $svc->validar($filas, $conCosto);
        if (!$v['ok']) {
            return self::pantalla($t, $lote, $p, $v['error'], 422);
        }
        $ya = $svc->yaCargada($lectura);
        if ($ya !== null && ($p['repetir'] ?? '') !== '1') {
            $dupl = Session::get('stock_factura_hecha') === $lote['operacion'];
            if (!$dupl) {
                return self::pantalla($t, $lote, $p, 'Esta factura ya se cargó al stock el ' . date('d/m/Y H:i', (int) strtotime((string) $ya['creado_en']))
                    . '. Si de verdad hay que cargarla otra vez, tildá «Cargarla igual».', 422, true);
            }
        }
        $r = $svc->grabar($lectura, $v['renglones'], (int) ($p['deposito'] ?? 0), (string) ($p['modo'] ?? 'INGRESO'), $conCosto && ($p['actualizar_costo'] ?? '') === '1',
            Auth::id(), (string) $lote['operacion']);
        if (!$r['ok']) {
            return self::pantalla($t, $lote, $p, $r['error'], 422);
        }
        Session::set('stock_factura_hecha', $lote['operacion']);
        $titulo = IngresoFactura::titulo($lectura);
        Session::flash('ok', ($r['ya'] ? 'Esa factura ya estaba cargada (se envió dos veces): no se repitió. ' : '')
            . count($v['renglones']) . ' renglón(es) de ' . $titulo . ' ' . (($p['modo'] ?? '') === 'EGRESO' ? 'descontados del' : 'cargados al') . ' stock.'
            . ($r['costos'] !== [] ? ' Se actualizó el costo de ' . count($r['costos']) . ' artículo(s).' : ''));
        $volver = url('/stock/movimientos') . '?origen=' . IngresoFactura::ORIGEN;
        if ($r['costos'] !== []) {
            $preguntar = \App\Modules\Articulos\ArticulosController::preguntarPrecios($r['costos'], 'Costo de ' . $titulo, $volver);
            if ($preguntar !== null) {
                return Response::redirect($preguntar);
            }
        }
        return Response::redirect($volver);
    }

    /** «Cargar como compra»: abre «Nueva compra» con el proveedor, el comprobante, el IVA y los artículos (la compra suma el stock al grabarla). */
    public static function compra(Request $req, array $params): Response
    {
        if (!self::compras()) {
            return new Response(403);
        }
        $p = $req->post;
        $t = (string) ($p['t'] ?? '');
        $lote = self::lote($t);
        if ($lote === null) {
            Session::flash('error', 'Esa lectura ya no está: volvé a subir la factura.');
            return Response::redirect(url('/stock/desde-factura'));
        }
        $lectura = $lote['lectura'];
        if ($lectura['comprobante']['tipo'] === 'REM') {
            return self::pantalla($t, $lote, $p, 'Un remito no es una compra: cargalo al stock y la compra cuando llegue la factura.', 422);
        }
        $svc = new IngresoFactura();
        $v = $svc->validar(is_array($p['filas'] ?? null) ? $p['filas'] : [], true);
        if (!$v['ok']) {
            return self::pantalla($t, $lote, $p, $v['error'], 422);
        }
        $avisos = [];
        $provId = 0;
        $cuit = (string) $lectura['proveedor']['cuit'];
        $c = $lectura['comprobante'];
        if ($cuit !== '') {
            $prov = \App\Modules\Compras\ComprobanteArca::proveedor($cuit);
            if ($prov !== null && (int) $c['numero'] > 0) {
                $st = \App\Core\Db::pdo()->prepare("SELECT id FROM compras WHERE proveedor_id = ? AND tipo = ? AND letra = ? AND punto_venta = ? AND numero = ? AND estado = 'V' LIMIT 1");
                $st->execute([(int) $prov['id'], $c['tipo'], $c['letra'], (int) $c['punto_venta'], (int) $c['numero']]);
                if (($ya = $st->fetchColumn()) !== false) {
                    Session::flash('ok', 'Esa factura ya está cargada como compra.');
                    return Response::redirect(url('/compras/ver/' . (int) $ya));
                }
            }
            $alta = \App\Modules\Compras\ComprobanteArca::proveedorOAlta($cuit, (string) $lectura['proveedor']['nombre'], (string) $c['letra']);
            if ($alta['ok']) {
                $provId = (int) $alta['proveedor']['id'];
                if ($alta['nuevo']) {
                    $avisos[] = 'Se dio de alta el proveedor ' . $alta['proveedor']['razon_social'] . ' (C.U.I.T. ' . cuit_texto($cuit) . '): revisá sus datos en Proveedores.';
                }
            } else {
                $avisos[] = $alta['error'];
            }
        }
        if ($provId === 0) {
            $avisos[] = 'No se leyó un CUIT válido del proveedor (' . ($lectura['proveedor']['nombre'] ?: 'sin nombre') . '): elegilo o dalo de alta.';
        }
        $svc->recordar($lectura, $v['renglones'], Auth::id());
        $d = IngresoFactura::datosCompra($lectura, $v['renglones'], (int) ($p['deposito'] ?? 0), Auth::puede('articulos.precios') && ($p['actualizar_costo'] ?? '') === '1', $provId);
        $avisos[] = 'Controlá los importes y el IVA contra la factura y elegí el centro de costos. El stock se suma al grabar la compra.';
        $d['avisos_arca'] = $avisos;
        $d['origen_arca'] = 'ia';
        return \App\Modules\Compras\ComprasController::form($d, [], null);
    }
}
