<?php
declare(strict_types=1);

namespace App\Modules\FacturacionMasiva;

use App\Core\Db;
use App\Core\Session;
use App\Core\View;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Arca\Arca;
use App\Modules\Auth\Auth;
use App\Modules\Clientes\ClientesService;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\Configuracion\Configuracion;
use App\Modules\Importacion\Lector;

/**
 * Facturación → Facturación masiva (permiso comprobantes.masiva, verificado en routes.php).
 *  1) Se sube una planilla (.xlsx, .csv o .txt): cada factura queda como pre-factura pendiente (no toca stock, caja, cuenta corriente ni ARCA).
 *  2) En la grilla se eligen, se modifican (con el formulario de la factura) o se eliminan.
 *  3) «Aprobar y facturar»: la pantalla las manda de a una a /facturacion-masiva/procesar (y muestra el avance); sin JavaScript se procesan juntas.
 */
final class FacturacionMasivaController
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    /** Segundos de facturación por pedido cuando se mandan varias juntas (sin JavaScript): lo que falta queda para el próximo clic. */
    private const SEGUNDOS_POR_PEDIDO = 40;

    /** @return array{credito:bool,stock:bool} lo que puede autorizar quien aprueba (D-156) */
    public static function permisos(): array
    {
        return ['credito' => Auth::puede('comprobantes.credito'), 'stock' => Auth::puede('stock.autorizar')];
    }

    public static function index(Request $req, array $params): Response
    {
        $f = ['estado' => (string) ($req->query['estado'] ?? ''), 'lote' => (string) ($req->query['lote'] ?? '')];
        $svc = new PreFacturasService();
        $comp = new ComprobantesService();
        return Response::html(View::render('masiva/index', [
            'title' => 'Facturación masiva', 'nav' => 'masiva', 'f' => $f, 'filas' => $svc->listar($f), 'lotes' => $svc->lotes(),
            'formas' => Planilla::formasDePago(), 'sucursales' => $comp->sucursales(), 'cobroDefecto' => 'CC',
            'etiquetaArca' => Arca::etiqueta(), 'mailConfigurado' => \App\Core\Mailer::configurado(),
        ]));
    }

    /** Planilla modelo con los títulos que se reconocen y dos facturas de ejemplo (una con dos renglones). */
    public static function plantilla(Request $req, array $params): Response
    {
        $campos = ['referencia', 'cliente', 'fecha', 'articulo', 'descripcion', 'cantidad', 'precio', 'alicuota', 'descuento', 'forma_pago', 'email', 'observaciones'];
        $x = new \App\Core\XlsxWriter('Facturas', array_map(static fn ($c) => Planilla::CAMPOS[$c][0], $campos), [14, 18, 12, 14, 34, 10, 12, 8, 12, 18, 26, 30]);
        $hoy = date('d/m/Y');
        foreach ([
            ['P-001', '30-71234567-8', $hoy, '', 'Abono mensual de mantenimiento', '1', '121000', '21', '', 'Cuenta corriente', '', 'Período ' . date('m/Y')],
            ['P-002', '1001', $hoy, 'A001', '', '2', '1500', '21', '10', 'Efectivo', '', ''],
            ['P-002', '', '', '', 'Flete', '1', '5000', '21', '', '', '', ''],
        ] as $fila) {
            $x->fila($fila);
        }
        return new Response(200, $x->contenido(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="modelo-facturacion-masiva.xlsx"', 'Cache-Control' => 'no-store']);
    }

    public static function subir(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/facturacion-masiva'));
        $f = $req->files['archivo'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) $f['tmp_name'])) {
            Session::flash('error', 'Elegí la planilla (.xlsx, .csv o .txt).');
            return $volver;
        }
        $nombre = basename(str_replace('\\', '/', (string) ($f['name'] ?? 'planilla')));
        if ((int) ($f['size'] ?? 0) > self::MAX_BYTES) {
            Session::flash('error', 'La planilla puede tener hasta 10 MB.');
            return $volver;
        }
        $cobro = (string) ($req->post['cobro'] ?? 'CC');
        $planilla = new Planilla();
        $cobro = $planilla->cobro($cobro) ?? 'CC';
        $sucursal = (string) ($req->post['sucursal'] ?? '');
        try {
            $hoja = Lector::leer((string) $f['tmp_name'], $nombre, true);
            $r = (new PreFacturasService())->cargarPlanilla($hoja, $nombre, ['cobro' => $cobro, 'sucursal' => $sucursal], (int) Auth::id(), self::permisos());
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        Session::flash($r['con_error'] > 0 ? 'info' : 'ok', 'Se cargaron ' . $r['prefacturas'] . ' pre-factura(s) de «' . $nombre . '».'
            . ($r['con_error'] > 0 ? ' ' . $r['con_error'] . ' con algo para corregir (marcadas en color): usá «Modificar» o corregí la planilla, eliminá ese lote y subila de nuevo.' : ' Revisalas y aprobalas.'));
        return Response::redirect(url('/facturacion-masiva') . '?lote=' . $r['lote']);
    }

    // ------------------------------------------------------------------ pegar la lista del cliente y revisarla (0.68.0)

    private const SESION_LISTA = 'masiva_lista';

    /** Paso 1: pegar desde el Excel o subir la planilla propia (nombres de empresas e importes, con los títulos donde estén). */
    public static function pegar(Request $req, array $params): Response
    {
        return Response::html(View::render('masiva/pegar', ['title' => 'Pegar lista de clientes', 'nav' => 'masiva_pegar']));
    }

    /** «Facturar desde una foto»: pantalla propia (módulo masiva_foto, D-166). */
    public static function foto(Request $req, array $params): Response
    {
        return Response::html(View::render('masiva/foto', ['title' => 'Facturar desde una foto', 'nav' => 'masiva_foto', 'disponible' => LectorFoto::disponible()]));
    }

    /** «Facturar desde una foto» (0.70.0): la IA lee la lista y la deja en la misma grilla para revisar (LectorFoto). */
    public static function leerFoto(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/facturacion-masiva/foto'));
        $f = $req->files['foto'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) $f['tmp_name'])) {
            Session::flash('error', ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'La foto es muy pesada para el servidor: mandá una más chica o una captura.' : 'Elegí la foto de la lista.');
            return $volver;
        }
        $nombre = basename(str_replace('\\', '/', (string) ($f['name'] ?? 'foto')));
        @set_time_limit(150);
        try {
            if ((int) ($f['size'] ?? 0) > LectorFoto::MAX_BYTES) {
                throw new \RuntimeException('La foto puede tener hasta 15 MB.');
            }
            $r = (new LectorFoto())->leer((string) $f['tmp_name'], $nombre);
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        $token = bin2hex(random_bytes(10));
        $lista = array_slice((array) Session::get(self::SESION_LISTA, []), -2, null, true);
        $lista[$token] = ['nombre' => 'Foto ' . date('d/m/Y H:i'), 'filas' => $r['filas'], 'notas' => $r['notas'],
            'columnas' => ['cliente' => 0, 'importe' => 2, 'concepto' => 1], 'precio' => $r['neto'] ? 'neto' : 'final', 'foto' => true];
        Session::set(self::SESION_LISTA, $lista);
        Session::flash('info', 'Se leyeron ' . $r['cantidad'] . ' fila(s) de la foto. Revisá cada cliente, el concepto y el importe contra la foto antes de armar las pre-facturas.');
        return Response::redirect(url('/facturacion-masiva/lista') . '?t=' . $token);
    }

    public static function leerLista(Request $req, array $params): Response
    {
        $volver = Response::redirect(url('/facturacion-masiva/pegar'));
        $f = $req->files['archivo'] ?? null;
        $hayArchivo = is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_file((string) $f['tmp_name']);
        try {
            if ($hayArchivo) {
                if ((int) ($f['size'] ?? 0) > self::MAX_BYTES) {
                    throw new \RuntimeException('La planilla puede tener hasta 10 MB.');
                }
                $nombre = basename(str_replace('\\', '/', (string) ($f['name'] ?? 'planilla')));
                $filas = Preparacion::desdeArchivo((string) $f['tmp_name'], $nombre);
            } else {
                $nombre = 'Lista pegada ' . date('d/m/Y H:i');
                $filas = Preparacion::desdeTexto((string) ($req->post['texto'] ?? ''));
            }
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
            return $volver;
        }
        $token = bin2hex(random_bytes(10));
        $lista = array_slice((array) Session::get(self::SESION_LISTA, []), -2, null, true); // como mucho 3 listas en curso por sesión
        $lista[$token] = ['nombre' => $nombre, 'filas' => $filas];
        Session::set(self::SESION_LISTA, $lista);
        return Response::redirect(url('/facturacion-masiva/lista') . '?t=' . $token);
    }

    /** @return array{nombre:string,filas:array}|null */
    private static function listaEnCurso(string $token): ?array
    {
        $x = ((array) Session::get(self::SESION_LISTA, []))[$token] ?? null;
        return is_array($x) && isset($x['filas']) ? $x : null;
    }

    /** La lista de la sesión ya no está: de vuelta a donde se cargó (pegar o foto, la que tenga el cliente). */
    private static function listaVencida(): Response
    {
        $pegar = \App\Core\Modulos::activo('masiva_lista');
        Session::flash('error', $pegar ? 'Esa lista ya no está: pegala de nuevo.' : 'Esa lista ya no está: volvé a subir la foto.');
        return Response::redirect(url($pegar ? '/facturacion-masiva/pegar' : '/facturacion-masiva/foto'));
    }

    /** Paso 2: la grilla para terminar de arreglar (columnas, cliente de cada fila, importes y qué se factura). */
    public static function lista(Request $req, array $params): Response
    {
        $token = (string) ($req->query['t'] ?? '');
        $x = self::listaEnCurso($token);
        if ($x === null) {
            return self::listaVencida();
        }
        return self::grillaLista($token, $x, $req->query, null);
    }

    public static function confirmarLista(Request $req, array $params): Response
    {
        $token = (string) ($req->post['t'] ?? '');
        $x = self::listaEnCurso($token);
        if ($x === null) {
            return self::listaVencida();
        }
        $filas = [];
        foreach ((array) ($req->post['filas'] ?? []) as $i => $f) {
            if (is_array($f)) {
                $filas[(int) $i] = ['texto' => (string) ($f['texto'] ?? ''), 'cliente' => (string) ($f['cliente'] ?? ''), 'importe' => (string) ($f['importe'] ?? ''),
                    'incluir' => ($f['incluir'] ?? '') === '1', 'concepto' => (string) ($f['concepto'] ?? '')];
            }
        }
        $op = array_map(static fn ($v) => is_string($v) ? $v : '', array_intersect_key($req->post, array_flip(['articulo', 'descripcion', 'texto', 'precio', 'fecha', 'cobro', 'sucursal', 'recordar'])));
        $r = (new Preparacion())->confirmar($filas, $op, (string) $x['nombre'], (int) Auth::id(), self::permisos());
        if (!$r['ok']) {
            return self::grillaLista($token, $x, $req->post, ['filas' => $filas, 'errores' => $r['errores'], 'filas_error' => $r['filas_error']], 422);
        }
        $lista = (array) Session::get(self::SESION_LISTA, []);
        unset($lista[$token]);
        Session::set(self::SESION_LISTA, $lista);
        $res = $r['resultado'];
        Session::flash($res['con_error'] > 0 ? 'info' : 'ok', 'Se armaron ' . $res['prefacturas'] . ' pre-factura(s).'
            . ($res['con_error'] > 0 ? ' ' . $res['con_error'] . ' con algo para corregir (marcadas en color).' : ' Revisalas y aprobalas.'));
        return Response::redirect(url('/facturacion-masiva') . '?lote=' . $res['lote']);
    }

    /**
     * @param array{nombre:string,filas:array} $x @param array<string,mixed> $in columnas y opciones (de la URL o de lo enviado)
     * @param array{filas:array,errores:array,filas_error:array}|null $enviado lo que vino del formulario con errores
     */
    private static function grillaLista(string $token, array $x, array $in, ?array $enviado, int $status = 200): Response
    {
        $adiv = Preparacion::adivinar($x['filas']);
        $adiv = array_replace($adiv, (array) ($x['columnas'] ?? [])); // la foto ya sabe qué columna es cada cosa
        $colCli = isset($in['col_cliente']) && ctype_digit((string) $in['col_cliente']) && (int) $in['col_cliente'] < $adiv['ancho'] ? (int) $in['col_cliente'] : (int) $adiv['cliente'];
        $colImp = $adiv['importe'];
        if (isset($in['col_importe']) && is_string($in['col_importe'])) {
            $colImp = ctype_digit($in['col_importe']) && (int) $in['col_importe'] < $adiv['ancho'] ? (int) $in['col_importe'] : null;
        }
        $colCon = isset($adiv['concepto']) ? (int) $adiv['concepto'] : null;
        if (isset($in['col_concepto']) && is_string($in['col_concepto'])) {
            $colCon = ctype_digit($in['col_concepto']) && (int) $in['col_concepto'] < $adiv['ancho'] ? (int) $in['col_concepto'] : null;
        }
        $filas = Preparacion::filas($x['filas'], $colCli, $colImp, $colCon);
        $notas = (array) ($x['notas'] ?? []);
        $rec = (new Coincidencias())->reconocer(array_column($filas, 'texto'));
        $clientes = new ClientesService();
        foreach ($filas as $i => &$f) {
            $c = $rec[$f['texto']] ?? ['estado' => 'ninguno', 'cliente' => null, 'candidatos' => []];
            $f += ['estado' => $c['estado'], 'cliente' => $c['cliente'], 'candidatos' => $c['candidatos'], 'error' => null, 'nota' => (string) ($notas[$f['n']] ?? ''),
                'importe_txt' => $f['importe'] !== null ? number_format($f['importe'], 2, ',', '.') : ''];
            if ($enviado !== null && isset($enviado['filas'][$i])) { // lo que el usuario ya había arreglado
                $e = $enviado['filas'][$i];
                $f['incluir'] = $e['incluir'];
                $f['importe_txt'] = $e['importe'];
                $f['concepto'] = $e['concepto'];
                $cod = (int) $e['cliente'];
                if ($cod !== (int) ($f['cliente']['codigo'] ?? 0)) {
                    $cli = $cod > 0 ? $clientes->obtener($cod) : null;
                    $f['cliente'] = $cli !== null ? ['codigo' => (int) $cli['codigo'], 'razon_social' => (string) $cli['razon_social'], 'email' => (string) $cli['emailfc']] : null;
                    $f['estado'] = $cli !== null ? 'elegido' : 'ninguno';
                }
                $f['error'] = $enviado['filas_error'][$i] ?? null;
            }
        }
        unset($f);
        $pref = Preparacion::preferencias();
        $op = [];
        foreach (['articulo', 'descripcion', 'texto', 'precio', 'cobro'] as $k) {
            $op[$k] = isset($in[$k]) && is_string($in[$k]) ? $in[$k] : $pref[$k];
        }
        if (!isset($in['precio']) && isset($x['precio'])) {
            $op['precio'] = (string) $x['precio']; // lo que dice la foto («+ IVA» → neto)
        }
        $op['fecha'] = isset($in['fecha']) && is_string($in['fecha']) ? $in['fecha'] : '';
        $op['sucursal'] = isset($in['sucursal']) && is_string($in['sucursal']) ? $in['sucursal'] : '';
        $op['recordar'] = $enviado === null || (($in['recordar'] ?? '') === '1') ? '1' : '';
        $artDesc = '';
        if ($op['articulo'] !== '') {
            $h = \App\Modules\Articulos\BuscadorArticulos::buscar($op['articulo'], true);
            $artDesc = count($h) === 1 ? (string) $h[0]['descripcion'] : '';
        }
        $ejemplos = [];
        for ($c = 0; $c < $adiv['ancho']; $c++) { // un par de valores de cada columna, para elegirla
            $vals = array_values(array_filter(array_map(static fn ($r) => (string) ($r['celdas'][$c] ?? ''), $x['filas']), static fn ($v) => $v !== ''));
            $ejemplos[$c] = \App\Modules\Importacion\Lector::letra($c) . ($vals !== [] ? ': ' . mb_substr(implode(' · ', array_slice($vals, 0, 2)), 0, 50) : ' (vacía)');
        }
        return Response::html(View::render('masiva/lista', [
            'title' => 'Revisar la lista', 'nav' => 'masiva', 't' => $token, 'nombre' => $x['nombre'], 'filas' => $filas, 'colCliente' => $colCli, 'colImporte' => $colImp,
            'colConcepto' => $colCon, 'esFoto' => (bool) ($x['foto'] ?? false),
            'ejemplos' => $ejemplos, 'op' => $op, 'artDesc' => $artDesc, 'errores' => $enviado['errores'] ?? [], 'formas' => Planilla::formasDePago(),
            'sucursales' => (new ComprobantesService())->sucursales(), 'mailConfigurado' => \App\Core\Mailer::configurado(),
        ]), $status);
    }

    // ------------------------------------------------------------------ modificar (con el formulario de la factura)

    public static function editar(Request $req, array $params): Response
    {
        $svc = new PreFacturasService();
        $p = $svc->obtener((int) $params['id']);
        if ($p === null || $p['estado'] === 'eliminada') {
            return new Response(404);
        }
        if (($b = $svc->bloqueo($p)) !== null) {
            Session::flash('error', $b);
            return Response::redirect(url('/facturacion-masiva'));
        }
        $datos = $p['datos'];
        if (($datos['fecha'] ?? '') === '') {
            unset($datos['fecha']);
        }
        $errores = [];
        if ((string) $p['errores'] !== '') {
            $errores['prefactura'] = "Para corregir:\n" . (string) $p['errores']; // lo que vino de la planilla o del último intento de facturar
        }
        return self::form($p, $datos, Planilla::codigoCobro($p['datos']), $errores);
    }

    public static function guardar(Request $req, array $params): Response
    {
        $svc = new PreFacturasService();
        $id = (int) $params['id'];
        $p = $svc->obtener($id);
        if ($p === null || $p['estado'] === 'eliminada') {
            return new Response(404);
        }
        $cobro = (string) ($req->post['cobro'] ?? '');
        $datos = $req->post;
        $r = $svc->guardar($id, $datos, $cobro, (int) Auth::id(), self::permisos());
        if (!$r['ok']) {
            return self::form($p, $datos, $cobro, $r['errores'], 422);
        }
        $q = $svc->obtener($id);
        Session::flash($q !== null && (string) $q['errores'] !== '' ? 'info' : 'ok', 'Pre-factura guardada.'
            . ($q !== null && (string) $q['errores'] !== '' ? ' Ojo: ' . str_replace("\n", ' ', (string) $q['errores']) : ''));
        return Response::redirect(url('/facturacion-masiva') . ($p['lote_id'] ? '?lote=' . (int) $p['lote_id'] : '') . '#pf-' . $id);
    }

    /** El formulario de la factura (views/comprobantes/form.php) apuntando a la pre-factura. @param array<string,mixed> $p @param array<string,mixed> $datos @param array<string,string> $errores */
    private static function form(array $p, array $datos, string $cobro, array $errores, int $status = 200): Response
    {
        $svc = new ComprobantesService();
        $pdo = Db::pdo();
        $datos['tipo'] = 'FC';
        $cliente = ctype_digit((string) ($datos['cliente'] ?? '')) && (int) $datos['cliente'] > 0 ? (new ClientesService())->obtener((int) $datos['cliente']) : null;
        $emisor = $svc->emisor();
        $letra = '';
        if ($cliente !== null && $emisor['condicion'] !== null && ($cond = $svc->condicionArca((int) $cliente['iva'])) !== null) {
            $letra = \App\Modules\Comprobantes\Tipos::letra((string) $emisor['condicion'], $cond);
        }
        $titulo = 'Modificar pre-factura' . ($p['referencia'] !== '' ? ' ' . $p['referencia'] : '');
        return Response::html(View::render('comprobantes/form', [
            'title' => $titulo, 'nav' => 'masiva', 'tipo' => 'FC', 'datos' => $datos, 'reserva' => null, 'errores' => $errores, 'cliente' => $cliente, 'asociables' => [], 'sinIva' => false,
            'sucursales' => $svc->sucursales(), 'alicuotas' => $pdo->query('SELECT codigo, descripcion, porcentaje FROM tasas_iva ORDER BY porcentaje DESC')->fetchAll(),
            'vendedores' => $pdo->query('SELECT codigo, descripcion FROM vendedores ORDER BY descripcion')->fetchAll(),
            'condiciones' => $pdo->query('SELECT codigo, descripcion FROM condicionpago ORDER BY descripcion')->fetchAll(),
            'emisor' => $emisor, 'letra' => $letra, 'modoArca' => Arca::modo(), 'etiquetaArca' => Arca::etiqueta(),
            'electronicas' => array_filter($svc->sucursales(), static fn ($s) => Arca::electronica($s)),
            'conceptoDefecto' => Configuracion::entero('comprobantes.concepto_defecto', 1), 'puedeCredito' => false,
            'deuda' => $cliente !== null ? $svc->deudaCliente((int) $cliente['codigo']) : 0.0,
            'prefactura' => ['id' => (int) $p['id'], 'titulo' => $titulo, 'cobro' => $cobro, 'formas' => Planilla::formasDePago(),
                'accion' => url('/facturacion-masiva/' . (int) $p['id'] . '/modificar'),
                'volver' => url('/facturacion-masiva') . ($p['lote_id'] ? '?lote=' . (int) $p['lote_id'] : '')],
        ]), $status);
    }

    // ------------------------------------------------------------------ acciones sobre las elegidas

    /** @return int[] */
    private static function ids(Request $req): array
    {
        return array_values(array_filter(array_map('intval', (array) ($req->post['ids'] ?? [])), static fn ($i) => $i > 0));
    }

    public static function eliminar(Request $req, array $params): Response
    {
        $ids = self::ids($req);
        if ($ids === []) {
            Session::flash('error', 'Elegí las pre-facturas a eliminar.');
            return Response::redirect(url('/facturacion-masiva'));
        }
        $r = (new PreFacturasService())->eliminar($ids, (int) Auth::id());
        Session::flash($r['no'] === [] ? 'ok' : 'info', 'Se eliminaron ' . $r['eliminadas'] . ' pre-factura(s).' . ($r['no'] !== [] ? ' No se eliminaron: ' . implode(' ', $r['no']) : ''));
        return Response::redirect(url('/facturacion-masiva') . self::volverA($req));
    }

    /** Vuelve a revisar las elegidas (por ejemplo, después de dar de alta un cliente o cargar stock). */
    public static function revisar(Request $req, array $params): Response
    {
        $svc = new PreFacturasService();
        $listas = 0;
        $ids = self::ids($req);
        foreach ($ids as $id) {
            $listas += $svc->revalidar($id, (int) Auth::id(), self::permisos()) ? 1 : 0;
        }
        Session::flash('ok', 'Revisadas: ' . count($ids) . '. Listas para facturar: ' . $listas . '.');
        return Response::redirect(url('/facturacion-masiva') . self::volverA($req));
    }

    /**
     * Aprueba y factura las elegidas, en orden de fecha. La pantalla manda una por pedido y pide JSON (avance a la vista); sin JavaScript llegan todas
     * juntas y se procesan hasta SEGUNDOS_POR_PEDIDO (lo que falta sigue elegido para el próximo clic).
     */
    public static function procesar(Request $req, array $params): Response
    {
        $svc = new PreFacturasService();
        $ids = $svc->ordenar(self::ids($req));
        $mail = ($req->post['mail'] ?? '') === '1';
        $json = ($req->post['json'] ?? '') === '1';
        @set_time_limit(self::SEGUNDOS_POR_PEDIDO + 60);
        $inicio = microtime(true);
        $resultados = [];
        foreach ($ids as $id) {
            if ($resultados !== [] && microtime(true) - $inicio > self::SEGUNDOS_POR_PEDIDO) {
                break;
            }
            $resultados[$id] = $svc->procesar($id, (int) Auth::id(), self::permisos(), $mail);
        }
        if ($json) {
            return Response::json(['resultados' => $resultados, 'faltan' => array_values(array_diff($ids, array_keys($resultados)))]);
        }
        $ok = count(array_filter($resultados, static fn ($r) => $r['ok']));
        $faltan = count($ids) - count($resultados);
        $mal = count($resultados) - $ok;
        Session::flash($mal > 0 || $faltan > 0 ? 'info' : 'ok', 'Facturadas: ' . $ok . '.' . ($mal > 0 ? ' Quedaron pendientes ' . $mal . ' (el motivo está en cada una).' : '')
            . ($faltan > 0 ? ' Faltan ' . $faltan . ': volvé a «Aprobar y facturar».' : ''));
        return Response::redirect(url('/facturacion-masiva') . self::volverA($req));
    }

    private static function volverA(Request $req): string
    {
        $lote = (string) ($req->post['lote'] ?? '');
        return ctype_digit($lote) && (int) $lote > 0 ? '?lote=' . (int) $lote : '';
    }
}
