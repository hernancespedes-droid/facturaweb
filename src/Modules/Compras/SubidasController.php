<?php
declare(strict_types=1);

namespace App\Modules\Compras;

use App\Core\Ia;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Auth\Auth;

/** Compras → Subir facturas de compra (0.72.0, módulo compras_subir, D-168…D-170). */
final class SubidasController
{
    private static function uid(): int
    {
        return (int) Auth::id();
    }

    public static function index(Request $req, array $params): Response
    {
        $filtro = (string) ($req->query['ver'] ?? '');
        $filtro = in_array($filtro, ['cargadas', 'descartadas', 'todas'], true) ? $filtro : '';
        $svc = new SubidasService();
        return Response::html(View::render('compras/subidas', ['title' => 'Subir facturas de compra', 'nav' => 'compras_subidas', 'filtro' => $filtro,
            'filas' => $svc->listar($filtro), 'conIa' => Ia::disponible(), 'puedeCargar' => Auth::puede('compras.cargar')]));
    }

    public static function subir(Request $req, array $params): Response
    {
        $r = (new SubidasService())->subir(ComprasService::archivosSubidos($req->files['archivos'] ?? null), self::uid(), (string) ($req->post['nota'] ?? ''));
        $partes = [];
        if ($r['ids'] !== []) {
            $partes[] = count($r['ids']) === 1 ? 'Se subió 1 factura.' : 'Se subieron ' . count($r['ids']) . ' facturas.';
        }
        if ($r['repetidos'] !== []) {
            $partes[] = 'Ya estaban subidas: ' . implode(', ', $r['repetidos']) . '.';
        }
        if ($r['errores'] !== []) {
            $partes[] = implode(' ', $r['errores']);
        }
        Session::flash($r['ids'] === [] ? 'error' : ($r['errores'] !== [] || $r['repetidos'] !== [] ? 'info' : 'ok'), implode(' ', $partes));
        return Response::redirect(url('/compras/subidas') . ($r['ids'] !== [] && Ia::disponible() ? '?leer=' . implode(',', $r['ids']) : ''));
    }

    /** Lee una (la pantalla las va pidiendo de a una, para no chocar con el tiempo máximo del hosting). Responde JSON. */
    public static function leer(Request $req, array $params): Response
    {
        $id = (int) ($req->post['id'] ?? 0);
        $r = (new SubidasService())->leer($id);
        $x = $r['leido'] ?? null;
        $resumen = is_array($x) ? self::resumen($x) : '';
        return Response::json(['ok' => $r['ok'], 'id' => $id, 'estado' => $r['estado'], 'estado_texto' => SubidasService::ESTADOS[$r['estado']] ?? '',
            'error' => $r['error'] ?? '', 'resumen' => $resumen]);
    }

    /** Una línea con lo leído, para la grilla. @param array<string,mixed> $x */
    public static function resumen(array $x): string
    {
        $comp = trim(($x['tipo'] ?? '') . ' ' . ($x['letra'] ?? '')) . ((int) ($x['numero'] ?? 0) > 0 ? ' ' . sprintf('%05d-%08d', (int) $x['punto_venta'], (int) $x['numero']) : '');
        $prov = (string) ($x['proveedor'] ?? '') !== '' ? (string) $x['proveedor'] : ((string) ($x['cuit'] ?? '') !== '' ? 'CUIT ' . cuit_texto((string) $x['cuit']) : 'Proveedor sin leer');
        return $prov . ' · ' . $comp . ((float) ($x['total'] ?? 0) > 0 ? ' · $ ' . number_format((float) $x['total'], 2, ',', '.') : '');
    }

    public static function archivo(Request $req, array $params): Response
    {
        $s = (new SubidasService())->obtener((int) ($params['id'] ?? 0));
        if ($s === null) {
            return new Response(404);
        }
        $nombre = str_replace(['"', "\r", "\n"], '', (string) $s['nombre']);
        return new Response(200, (string) $s['contenido'], ['Content-Type' => (string) $s['mime'], 'Content-Disposition' => 'inline; filename="' . $nombre . '"',
            'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Abre la carga de la compra con lo leído (o vacía con el archivo a la vista). */
    public static function cargar(Request $req, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $r = (new SubidasService())->datosCompra($id, self::uid());
        if (!$r['ok']) {
            Session::flash('error', (string) $r['error']);
            return Response::redirect(url('/compras/subidas'));
        }
        if (isset($r['compra_id'])) {
            Session::flash('info', 'Esa factura ya está cargada como compra.');
            return Response::redirect(url('/compras/ver/' . $r['compra_id']));
        }
        return ComprasController::form($r['datos'], [], null);
    }

    public static function descartar(Request $req, array $params): Response
    {
        $ids = array_map('intval', (array) ($req->post['ids'] ?? []));
        $svc = new SubidasService();
        if (($req->post['accion'] ?? '') === 'restaurar') {
            $n = $svc->restaurar($ids);
            Session::flash($n > 0 ? 'ok' : 'error', $n > 0 ? 'Volvieron a la bandeja: ' . $n . '.' : 'Elegí las facturas descartadas que vuelven.');
        } else {
            $n = $svc->descartar($ids, self::uid());
            Session::flash($n > 0 ? 'ok' : 'error', $n > 0 ? 'Descartadas: ' . $n . '. No se cargan como compra (se pueden volver a la bandeja).' : 'Elegí las facturas que se descartan.');
        }
        return Response::redirect(url('/compras/subidas') . (($req->post['ver'] ?? '') === 'descartadas' ? '?ver=descartadas' : ''));
    }
}
