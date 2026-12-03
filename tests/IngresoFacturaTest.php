<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Ia;
use App\Core\Session;
use App\Http\Request;
use App\Modules\Stock\IngresoFactura;
use App\Modules\Stock\LectorFacturaProveedor;
use App\Modules\Stock\StockService;

/** Stock → «Ingreso desde la factura del proveedor» (0.71.0): lectura con IA (foto o PDF), reconocer artículos, grabar, no duplicar, recordar y pasar a compras. */
final class IngresoFacturaTest extends DbTestCase
{
    private int $principal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $pdo = Db::pdo();
        $pdo->exec("INSERT INTO articulos (codigo, descripcion, alicuota, precio_unitario, costo, ean13, unidades_por_bulto) VALUES
            ('T-FAC1', 'YERBA MATE SUAVE 1 KG', '21', 3000, 1200, NULL, 0),
            ('T-FAC2', 'GALLETITAS AGUA 300 G', '21', 900, 400, '7790000000017', 12),
            ('T-FAC3', 'FIDEOS TIRABUZON 500 G', '21', 1500, 700, NULL, 0),
            ('T-FAC4', 'FIDEOS MOÑO 500 G', '21', 1500, 700, NULL, 0),
            ('T-FAC5', 'ACEITE GIRASOL 1,5 L', '21', 4000, 2000, NULL, 0)");
        $this->principal = (new StockService())->depositoPrincipal();
        Config::set('ia', ['modo' => 'simulado', 'clave' => '', 'modelo' => '']);
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        Config::set('ia', ['modo' => 'apagado', 'clave' => '', 'modelo' => '']);
        LectorFacturaProveedor::$transporte = null;
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        $pdo->exec("DELETE FROM stock_movimientos WHERE articulo LIKE 'T-FAC%'");
        $pdo->exec("DELETE FROM stock_saldos WHERE articulo LIKE 'T-FAC%'");
        $pdo->exec("DELETE FROM articulos_precios_historial WHERE articulo LIKE 'T-FAC%'");
        $pdo->exec('DELETE FROM stock_facturas');
        $pdo->exec('DELETE FROM stock_facturas_alias');
        $pdo->exec("DELETE FROM articulos WHERE codigo LIKE 'T-FAC%'");
    }

    /** Una lectura como la que deja LectorFacturaProveedor::normalizar. */
    private function lectura(array $renglones, string $cuit = '30718888889', string $tipo = 'factura'): array
    {
        return LectorFacturaProveedor::normalizar(['proveedor' => ['nombre' => 'DISTRIBUIDORA T SA', 'cuit' => $cuit],
            'comprobante' => ['tipo' => $tipo, 'letra' => 'A', 'punto_venta' => 3, 'numero' => 1234, 'fecha' => date('Y-m-d'), 'total' => '12.100,00',
                'alicuotas' => [['alicuota' => 21, 'neto' => 10000, 'iva' => 2100]]],
            'renglones' => $renglones]);
    }

    private function assertThrows(callable $f, string $clase): void
    {
        try {
            $f();
        } catch (\Throwable $e) {
            $this->assertTrue($e instanceof $clase, 'tira ' . get_class($e));
            return;
        }
        $this->assertTrue(false, 'tendría que tirar ' . $clase);
    }

    private function saldo(string $art): float
    {
        return (new StockService())->saldo($art);
    }

    public function testNormalizaLoQueLeeLaIa(): void
    {
        $l = LectorFacturaProveedor::normalizar(['proveedor' => ['nombre' => ' DIST  SA ', 'cuit' => '30-71888888-9'],
            'comprobante' => ['tipo' => 'nota_credito', 'letra' => 'a', 'punto_venta' => '0003', 'numero' => '00001234', 'fecha' => '2026-11-30', 'total' => '1.234,56',
                'alicuotas' => [['alicuota' => 10.5, 'neto' => 1000], ['alicuota' => 99, 'neto' => 5]]],
            'renglones' => [
                ['codigo' => 'X1', 'descripcion' => 'Algo', 'cantidad' => '2', 'precio_unitario' => 100, 'bonificacion' => 10],
                ['codigo' => '', 'descripcion' => 'Sin precio', 'cantidad' => 4, 'precio_unitario' => null, 'importe' => 200],
                ['codigo' => '', 'descripcion' => ''],
            ]]);
        $this->assertSame(['nombre' => 'DIST SA', 'cuit' => '30718888889'], $l['proveedor']);
        $c = $l['comprobante'];
        $this->assertSame(['NC', 'A', 3, 1234, '2026-11-30', 1234.56], [$c['tipo'], $c['letra'], $c['punto_venta'], $c['numero'], $c['fecha'], $c['total']]);
        $this->assertSame(['10.5' => ['neto' => 1000.0, 'iva' => 105.0]], $c['alicuotas'], 'una alícuota que no existe no entra');
        $this->assertCount(2, $l['renglones'], 'un renglón vacío no entra');
        $this->assertSame([2.0, 90.0], [$l['renglones'][0]['cantidad'], $l['renglones'][0]['costo']], 'costo = precio menos la bonificación');
        $this->assertSame(50.0, $l['renglones'][1]['costo'], 'sin precio: importe / cantidad');
        $mal = LectorFacturaProveedor::normalizar(['proveedor' => ['cuit' => '30718888888'], 'renglones' => [['descripcion' => 'x', 'cantidad' => 1]]]);
        $this->assertSame('', $mal['proveedor']['cuit'], 'un CUIT inválido no se usa');
        $this->assertStringContainsString('no es válido', $mal['nota']);
        $this->assertThrows(static fn () => LectorFacturaProveedor::normalizar(['renglones' => []]), \RuntimeException::class);
    }

    public function testEnProduccionMandaElPdfComoDocumento(): void
    {
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'sk-prueba', 'modelo' => 'modelo-x']);
        $pdf = (string) tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $visto = null;
        LectorFacturaProveedor::$transporte = static function (string $url, array $cab, string $cuerpo) use (&$visto): array {
            $visto = json_decode($cuerpo, true);
            return ['status' => 200, 'body' => (string) json_encode(['content' => [['type' => 'text', 'text' => "```json\n" . json_encode([
                'proveedor' => ['nombre' => 'P', 'cuit' => ''], 'comprobante' => ['tipo' => 'remito'],
                'renglones' => [['codigo' => 'A', 'descripcion' => 'Uno', 'cantidad' => 3]]]) . "\n```"]]])];
        };
        $l = (new LectorFacturaProveedor())->leer([[$pdf, 'factura.pdf']]);
        $this->assertSame('REM', $l['comprobante']['tipo']);
        $this->assertSame(['document', 'application/pdf'], [$visto['messages'][0]['content'][0]['type'], $visto['messages'][0]['content'][0]['source']['media_type']]);
        $this->assertSame('modelo-x', $visto['model']);
        $txt = (string) tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($txt, 'hola');
        $this->assertThrows(static fn () => (new LectorFacturaProveedor())->leer([[$txt, 'nota.txt']]), \RuntimeException::class);
        $this->assertThrows(static fn () => (new LectorFacturaProveedor())->leer(array_fill(0, 6, [$pdf, 'f.pdf'])), \RuntimeException::class);
        Config::set('ia', ['modo' => 'produccion', 'clave' => '']);
        $this->assertFalse(Ia::disponible(), 'sin clave no se ofrece');
        @unlink($pdf);
        @unlink($txt);
    }

    public function testReconoceArticulosYRecuerdaLoElegido(): void
    {
        $l = $this->lectura([
            ['codigo' => '7790000000017', 'descripcion' => 'Galletitas', 'cantidad' => 2, 'precio_unitario' => 450],      // código de barras
            ['codigo' => 'PRV-1', 'descripcion' => 'Yerba mate suave x 1 kg', 'cantidad' => 10, 'precio_unitario' => 1300], // parecido
            ['codigo' => 'PRV-2', 'descripcion' => 'Fideos 500 g', 'cantidad' => 5, 'precio_unitario' => 800],             // dos parecidos
            ['codigo' => 'PRV-3', 'descripcion' => 'Lavandina 2 litros', 'cantidad' => 1, 'precio_unitario' => 900],       // nada
            ['codigo' => 'T-FAC5', 'descripcion' => 'Tornillos', 'cantidad' => 1, 'precio_unitario' => 900],               // nuestro código, otra cosa
        ]);
        $svc = new IngresoFactura();
        $r = $svc->reconocer($l);
        $this->assertSame(['encontrado', 'parecido', 'dudoso', 'ninguno', 'parecido'], array_column($r, 'estado'));
        $this->assertSame('T-FAC2', $r[0]['articulo']['codigo']);
        $this->assertSame('T-FAC1', $r[1]['articulo']['codigo']);
        $this->assertSame(['T-FAC3', 'T-FAC4'], array_values(array_intersect(['T-FAC3', 'T-FAC4'], array_column($r[2]['candidatos'], 'codigo'))));
        $this->assertNull($r[2]['articulo'], 'con varios parecidos no se propone ninguno');
        $this->assertSame('T-FAC5', $r[4]['articulo']['codigo'], 'el mismo código pero otra descripción: se propone para confirmar');

        $v = $svc->validar([
            1 => ['usar' => '1', 'articulo' => 'T-FAC2', 'cantidad' => '2', 'unidad' => 'bultos', 'costo' => '4.800,00', 'clave' => $r[0]['clave'], 'original' => 'x'],
            2 => ['usar' => '1', 'articulo' => 'T-FAC1', 'cantidad' => '10', 'unidad' => 'unidades', 'costo' => '1.300', 'clave' => $r[1]['clave'], 'original' => 'x'],
            3 => ['usar' => '1', 'articulo' => 'T-FAC3', 'cantidad' => '5', 'unidad' => 'unidades', 'costo' => '700', 'clave' => $r[2]['clave'], 'original' => 'x'],
            4 => ['usar' => '', 'articulo' => '', 'cantidad' => '1'],
        ], true);
        $this->assertTrue($v['ok'], (string) $v['error']);
        $this->assertSame([24.0, 400.0], [$v['renglones'][0]['unidades'], $v['renglones'][0]['costo']], 'bultos: unidades y costo por unidad');
        $g = $svc->grabar($l, $v['renglones'], $this->principal, 'INGRESO', true, null, str_repeat('a', 32));
        $this->assertTrue($g['ok']);
        $this->assertSame([24.0, 10.0, 5.0], [$this->saldo('T-FAC2'), $this->saldo('T-FAC1'), $this->saldo('T-FAC3')]);
        $this->assertSame(['T-FAC1'], $g['costos'], 'solo cambia el costo que es distinto (T-FAC2 y T-FAC3 ya tenían ese costo)');
        $this->assertSame('1300.0000', (string) Db::pdo()->query("SELECT costo FROM articulos WHERE codigo = 'T-FAC1'")->fetchColumn());
        $mov = Db::pdo()->query("SELECT origen, grupo, motivo FROM stock_movimientos WHERE articulo = 'T-FAC1'")->fetch();
        $this->assertSame(['FACTPROV', 'factura:' . $g['id']], [$mov['origen'], $mov['grupo']]);
        $this->assertStringContainsString('FC A 0003-00001234 · DISTRIBUIDORA T SA', (string) $mov['motivo']);

        // el mismo formulario enviado otra vez no duplica
        $otra = $svc->grabar($l, $v['renglones'], $this->principal, 'INGRESO', true, null, str_repeat('a', 32));
        $this->assertTrue($otra['ya']);
        $this->assertSame(10.0, $this->saldo('T-FAC1'));
        $this->assertNotNull($svc->yaCargada($l), 'la misma factura se reconoce como cargada');

        // la próxima factura del mismo proveedor reconoce sola lo elegido
        $r2 = $svc->reconocer($l);
        $this->assertSame(['recordado', 'recordado', 'recordado'], array_slice(array_column($r2, 'estado'), 0, 3));
        $this->assertSame('T-FAC3', $r2[2]['articulo']['codigo']);
        $otroProv = $svc->reconocer($this->lectura([['codigo' => 'PRV-2', 'descripcion' => 'Fideos 500 g', 'cantidad' => 1]], '30714357537'));
        $this->assertSame('dudoso', $otroProv[0]['estado'], 'lo recordado es por proveedor');
    }

    public function testValidaYNotaDeCreditoDescuenta(): void
    {
        $svc = new IngresoFactura();
        $this->assertStringContainsString('elegí el artículo', (string) $svc->validar([1 => ['usar' => '1', 'articulo' => '', 'cantidad' => '1']], true)['error']);
        $this->assertStringContainsString('no es un artículo', (string) $svc->validar([1 => ['usar' => '1', 'articulo' => 'NO-EXISTE', 'cantidad' => '1']], true)['error']);
        $this->assertStringContainsString('mayor que cero', (string) $svc->validar([1 => ['usar' => '1', 'articulo' => 'T-FAC1', 'cantidad' => '0']], true)['error']);
        $this->assertStringContainsString('unidades por bulto', (string) $svc->validar([1 => ['usar' => '1', 'articulo' => 'T-FAC1', 'cantidad' => '1', 'unidad' => 'bultos']], true)['error']);
        $this->assertStringContainsString('Tildá', (string) $svc->validar([1 => ['usar' => '', 'articulo' => 'T-FAC1', 'cantidad' => '1']], true)['error']);
        $sinCosto = $svc->validar([1 => ['usar' => '1', 'articulo' => 'T-FAC1', 'cantidad' => '3', 'costo' => '999']], false);
        $this->assertNull($sinCosto['renglones'][0]['costo'], 'sin articulos.precios el costo no se toma');

        $l = $this->lectura([['codigo' => 'X', 'descripcion' => 'Yerba', 'cantidad' => 3]], '30718888889', 'nota_credito');
        $svc->grabar($l, $svc->validar([1 => ['usar' => '1', 'articulo' => 'T-FAC1', 'cantidad' => '3']], false)['renglones'], $this->principal, 'EGRESO', false, null, str_repeat('b', 32));
        $this->assertSame(-3.0, $this->saldo('T-FAC1'), 'la devolución al proveedor resta');
        $this->assertSame('EGRESO', (string) Db::pdo()->query('SELECT modo FROM stock_facturas')->fetchColumn());
    }

    public function testPantallasPermisosYNoCargarDosVeces(): void
    {
        $op = $this->crearUsuario('t_op_fac', 'operador');
        $this->loginComo($op);
        $this->assertSame(403, $this->get('/stock/desde-factura')->status, 'sin stock.mover no entra');
        $this->assertSame(403, $this->post('/stock/desde-factura/grabar', ['t' => 'x'])->status);

        $adm = $this->crearUsuario('t_adm_fac', 'admin');
        $this->loginComo($adm);
        $g = $this->get('/stock/desde-factura');
        $this->assertStringContainsString('Leer la factura', $g->body, 'status ' . $g->status . ' ' . json_encode($g->headers));
        // sube una «foto» (modo simulado: devuelve la factura de ejemplo)
        $img = imagecreatetruecolor(40, 30);
        $foto = (string) tempnam(sys_get_temp_dir(), 'fac');
        imagepng($img, $foto);
        $res = $this->app->handle(Request::make('POST', '/stock/desde-factura', [Csrf::CAMPO => Csrf::token()], [],
            ['archivos' => ['name' => ['factura.png'], 'type' => ['image/png'], 'tmp_name' => [$foto], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($foto)]]]));
        $this->assertSame(302, $res->status);
        $loc = (string) ($res->headers['Location'] ?? '');
        $this->assertStringContainsString('/stock/desde-factura/revisar?t=', $loc);
        $t = substr($loc, strpos($loc, '?t=') + 3);
        $pantalla = $this->get('/stock/desde-factura/revisar', ['t' => $t])->body;
        $this->assertStringContainsString('DISTRIBUIDORA DEL OESTE SA', $pantalla);
        $this->assertStringContainsString('Yerba mate suave 1 kg', $pantalla);
        $this->assertStringContainsString('Cargar como compra', $pantalla, 'el master tiene compras');

        $filas = [1 => ['usar' => '1', 'articulo' => 'T-FAC1', 'cantidad' => '12', 'unidad' => 'unidades', 'costo' => '1.500,00', 'clave' => 'e2efac1', 'original' => 'x'],
            2 => ['usar' => '1', 'articulo' => 'T-FAC2', 'cantidad' => '20', 'unidad' => 'unidades', 'costo' => '450', 'clave' => 'do 778', 'original' => 'x'],
            3 => ['usar' => '', 'articulo' => '', 'cantidad' => '8', 'unidad' => 'unidades', 'costo' => '850', 'clave' => 'do 990', 'original' => 'x']];
        $res = $this->post('/stock/desde-factura/grabar', ['t' => $t, 'modo' => 'INGRESO', 'deposito' => (string) $this->principal, 'actualizar_costo' => '1', 'filas' => $filas]);
        $this->assertSame(302, $res->status);
        $this->assertStringContainsString('/stock/movimientos?origen=FACTPROV', (string) $res->headers['Location'], 'sin márgenes no hay precios que preguntar');
        $this->assertSame('1500.0000', (string) Db::pdo()->query("SELECT costo FROM articulos WHERE codigo = 'T-FAC1'")->fetchColumn(), 'el costo cambió');
        $this->assertSame([12.0, 20.0, 0.0], [$this->saldo('T-FAC1'), $this->saldo('T-FAC2'), $this->saldo('T-FAC3')]);

        // la misma factura leída de nuevo (otra lectura, otra operación): no se carga dos veces sin confirmarlo
        $res = $this->app->handle(Request::make('POST', '/stock/desde-factura', [Csrf::CAMPO => Csrf::token()], [],
            ['archivos' => ['name' => ['factura.png'], 'type' => ['image/png'], 'tmp_name' => [$foto], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($foto)]]]));
        $loc = (string) ($res->headers['Location'] ?? '');
        $t2 = substr($loc, strpos($loc, '?t=') + 3);
        $this->assertStringContainsString('ya se cargó al stock', $this->get('/stock/desde-factura/revisar', ['t' => $t2])->body);
        $r = $this->post('/stock/desde-factura/grabar', ['t' => $t2, 'modo' => 'INGRESO', 'deposito' => (string) $this->principal, 'filas' => $filas]);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Cargarla igual', $r->body);
        $this->assertSame(12.0, $this->saldo('T-FAC1'));
        $this->assertSame(302, $this->post('/stock/desde-factura/grabar', ['t' => $t2, 'modo' => 'INGRESO', 'deposito' => (string) $this->principal, 'filas' => $filas, 'repetir' => '1'])->status);
        $this->assertSame(24.0, $this->saldo('T-FAC1'), 'confirmado: se carga otra vez');

        // «Cargar como compra»: abre Nueva compra con el proveedor, el IVA y los artículos (sin tocar el stock)
        $c = $this->post('/stock/desde-factura/compra', ['t' => $t2, 'deposito' => (string) $this->principal, 'actualizar_costo' => '1', 'filas' => $filas]);
        $this->assertSame(200, $c->status);
        $this->assertStringContainsString('Datos leídos de la factura con IA', $c->body);
        $this->assertStringContainsString('value="T-FAC1"', $c->body);
        $this->assertStringContainsString('DISTRIBUIDORA DEL OESTE SA', $c->body, 'dio de alta el proveedor por el CUIT');
        $this->assertSame(24.0, $this->saldo('T-FAC1'), 'la compra suma el stock recién al grabarla');
        Db::pdo()->exec('DELETE FROM proveedores WHERE cuit = 30718888889');
        @unlink($foto);
        Session::clear();
    }
}
