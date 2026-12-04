<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Ia;
use App\Core\Modulos;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Core\Session;
use App\Modules\Articulos\ArticulosController;
use App\Modules\Auth\Auth;
use App\Modules\Compras\ComprasService;

/** Stock → Cargar stock desde una imagen (0.75.0, módulo stock_imagen, D-175…D-178). */
final class StockImagenController
{
    private const SESION = 'stock_imagen';
    private const VENCE = 4 * 3600;

    public static function index(Request $req, array $params): Response
    {
        $svc = new StockService();
        return Response::html(View::render('stock/imagen', ['title' => 'Cargar stock desde una imagen', 'nav' => 'stock_imagen', 'disponible' => Ia::disponible(),
            'depositos' => $svc->depositos(), 'principal' => $svc->depositoPrincipal(), 'activo' => StockService::activo(), 'lote' => self::lote(),
            'ultimas' => (new StockImagenService())->ultimas()]));
    }

    /** Lee las fotos o el PDF con la IA y deja el lote para revisar. */
    public static function leer(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/stock/desde-imagen'));
        $archivos = [];
        foreach (ComprasService::archivosSubidos($req->files['archivos'] ?? null) as $f) {
            $a = ComprasService::leerArchivo($f);
            if (isset($a['error'])) {
                Session::flash('error', (string) ($f['name'] ?? 'Archivo') . ': ' . $a['error']);
                return $volver;
            }
            if ($a !== []) {
                $archivos[] = ['bytes' => $a['contenido'], 'mime' => $a['mime'], 'nombre' => $a['nombre']];
            }
        }
        @set_time_limit(180);
        try {
            $lectura = (new LectorStock())->leer($archivos);
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        $nombre = count($archivos) === 1 ? $archivos[0]['nombre'] : count($archivos) . ' imágenes';
        $lote = (new StockImagenService())->armar($lectura, (string) ($req->post['modo'] ?? ''), (int) ($req->post['deposito'] ?? 0), $nombre);
        Session::set(self::SESION, $lote);
        Session::flash('info', 'Se leyeron ' . count($lote['filas']) . ' renglón(es). Revisá cada artículo y cada cantidad contra la imagen antes de cargar.');
        return Response::redirect(url('/stock/desde-imagen/revisar'));
    }

    /** Desde «Subir facturas de compra»: los renglones ya leídos de la factura (D-178). */
    public static function desdeSubida(Request $req, array $params): Response
    {
        $svc = new StockImagenService();
        $r = $svc->lecturaDeSubida((int) $params['id']);
        if (!$r['ok']) {
            Session::flash('error', (string) $r['error']);
            return Response::redirect(url('/compras/subidas'));
        }
        $lote = $svc->armar($r['lectura'], 'INGRESO', (new StockService())->depositoPrincipal(), (string) $r['nombre'], (int) $params['id']);
        Session::set(self::SESION, $lote);
        $ya = $r['ya'];
        Session::flash($ya ? 'error' : 'info', $ya ? 'Ojo: esta factura ya se pasó al stock el ' . date('d/m/Y H:i', (int) strtotime((string) $ya['creado_en']))
            . ($ya['usuario'] ? ' (' . $ya['usuario'] . ')' : '') . '. Si la cargás de nuevo, se suma otra vez.' : 'Revisá cada artículo y cada cantidad antes de cargar.');
        return Response::redirect(url('/stock/desde-imagen/revisar'));
    }

    public static function revisar(Request $req, array $params): Response
    {
        $lote = self::lote();
        if ($lote === null) {
            Session::flash('error', 'No hay ninguna carga para revisar (o pasó mucho tiempo): leé la imagen de nuevo.');
            return Response::redirect(url('/stock/desde-imagen'));
        }
        return self::grilla($lote, $lote['filas'], null, []);
    }

    public static function grabar(Request $req, array $params): Response
    {
        $lote = self::lote();
        if ($lote === null || !hash_equals((string) $lote['token'], (string) ($req->post['token'] ?? ''))) {
            Session::flash('error', 'Esa carga ya se grabó o se descartó.');
            return Response::redirect(url('/stock/desde-imagen'));
        }
        $puedeCosto = Auth::puede('articulos.precios');
        $r = (new StockImagenService())->grabar($lote, $req->post, (int) Auth::id(), $puedeCosto);
        if (!$r['ok']) {
            // se vuelve a mostrar con lo que escribió el usuario
            $lote['modo'] = (string) ($req->post['modo'] ?? $lote['modo']);
            $lote['deposito'] = (int) ($req->post['deposito'] ?? $lote['deposito']);
            $lote['motivo'] = (string) ($req->post['motivo'] ?? $lote['motivo']);
            return self::grilla($lote, $lote['filas'], (string) $r['error'], $r['errores'] ?? [], (array) ($req->post['filas'] ?? []), 422);
        }
        Session::forget(self::SESION);
        $msg = 'Se cargaron ' . $r['renglones'] . ' renglón(es) al stock' . ($r['movidos'] < $r['renglones'] ? ' (' . ($r['renglones'] - $r['movidos']) . ' ya tenían ese stock)' : '') . '.';
        if ($r['costos'] !== []) {
            $msg .= ' Cambió el costo de ' . count($r['costos']) . ' artículo(s).';
            $ir = ArticulosController::preguntarPrecios($r['costos'], 'Costo desde una imagen', url('/stock/desde-imagen'));
            if ($ir !== null) {
                Session::flash('ok', $msg . ' Revisá si actualizás los precios.');
                return Response::redirect($ir);
            }
        }
        Session::flash('ok', $msg);
        return Response::redirect(url('/stock/desde-imagen'));
    }

    public static function descartar(Request $req, array $params): Response
    {
        Session::forget(self::SESION);
        Session::flash('info', 'Se descartó la carga: no se movió nada.');
        return Response::redirect(url('/stock/desde-imagen'));
    }

    /** @return array<string,mixed>|null el lote en revisión, si no venció */
    private static function lote(): ?array
    {
        $l = Session::get(self::SESION);
        if (!is_array($l) || (int) ($l['creado'] ?? 0) < time() - self::VENCE) {
            return null;
        }
        return $l;
    }

    /**
     * @param array<string,mixed> $lote @param array<int,array<string,mixed>> $filas @param array<int,string> $errores
     * @param array<int,array<string,mixed>>|null $post lo que mandó el usuario (al volver con errores)
     */
    private static function grilla(array $lote, array $filas, ?string $error, array $errores, ?array $post = null, int $status = 200): Response
    {
        $svc = new StockService();
        $saldos = [];
        foreach ($filas as $f) {
            if (($f['articulo']['codigo'] ?? '') !== '') {
                $saldos[$f['articulo']['codigo']] = $svc->saldo((string) $f['articulo']['codigo'], (int) $lote['deposito']);
            }
        }
        return Response::html(View::render('stock/imagen_revisar', ['title' => 'Revisar la carga de stock', 'nav' => 'stock_imagen', 'lote' => $lote, 'filas' => $filas,
            'error' => $error, 'errores' => $errores, 'post' => $post, 'saldos' => $saldos, 'depositos' => $svc->depositos(), 'puedeCosto' => Auth::puede('articulos.precios'),
            'conSubidas' => Modulos::activo('compras_subir')]), $status);
    }
}
