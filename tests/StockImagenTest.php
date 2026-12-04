<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Core\Ia;
use App\Core\Session;
use App\Modules\Stock\CoincidenciasArticulos;
use App\Modules\Stock\LectorStock;
use App\Modules\Stock\StockImagenService;
use App\Modules\Stock\StockService;

/** Cargar stock desde una imagen (0.75.0, módulo stock_imagen, D-175…D-178). */
final class StockImagenTest extends ComprobantesTestCase
{
    private int $admin;
    private int $principal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $this->admin = $this->crearUsuario('t_simg_admin', 'admin');
        Config::set('ia', ['modo' => 'simulado', 'clave' => '', 'modelo' => '']);
        $pdo = Db::pdo();
        $ins = $pdo->prepare("INSERT INTO articulos (codigo, descripcion, alicuota, precio_unitario, estado, costo, ean13, unidades_por_bulto) VALUES (?, ?, '21', 100, ?, ?, ?, ?)");
        $ins->execute(['IMG-YERBA', 'YERBA MATE SUAVE 500 GR', 'AC', 2000, '', 0]);
        $ins->execute(['T-IMG-GALL', 'GALLETITAS SURTIDAS', 'AC', 900, '7791234567891', 12]);
        $ins->execute(['T-IMG-AZU', 'AZUCAR COMUN 1 KG', 'AC', 1200, '', 0]);
        $ins->execute(['T-IMG-BAJA', 'ARTICULO QUE NO EXISTE EN NINGUN LADO', 'BA', 0, '', 0]);
        $this->principal = (new StockService())->depositoPrincipal();
    }

    protected function tearDown(): void
    {
        try {
            $this->limpiar();
        } finally {
            LectorStock::$transporte = null;
            Ia::$transporte = null;
            Session::forget('stock_imagen');
            parent::tearDown();
        }
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        $pdo->exec("DELETE FROM stock_movimientos WHERE articulo IN ('IMG-YERBA', 'T-IMG-GALL', 'T-IMG-AZU', 'T-IMG-BAJA')");
        $pdo->exec("DELETE FROM stock_saldos WHERE articulo IN ('IMG-YERBA', 'T-IMG-GALL', 'T-IMG-AZU', 'T-IMG-BAJA')");
        $pdo->exec("DELETE FROM articulos_precios_historial WHERE articulo IN ('IMG-YERBA', 'T-IMG-GALL', 'T-IMG-AZU', 'T-IMG-BAJA')");
        $pdo->exec("DELETE FROM articulos WHERE codigo IN ('IMG-YERBA', 'T-IMG-GALL', 'T-IMG-AZU', 'T-IMG-BAJA')");
        $pdo->exec('DELETE FROM stock_imagen_alias');
        $pdo->exec('DELETE FROM stock_cargas_imagen');
    }

    /** @return array<string,mixed> el lote del ejemplo simulado */
    private function lote(string $modo = 'INGRESO'): array
    {
        return (new StockImagenService())->armar((new LectorStock())->leer([['bytes' => 'x', 'mime' => 'image/png', 'nombre' => 'remito.png']]), $modo, $this->principal, 'remito.png');
    }

    public function testReconoceLosArticulosPorCodigoBarrasYParecido(): void
    {
        $l = $this->lote();
        $this->assertCount(4, $l['filas']);
        [$yerba, $gall, $azu, $nada] = $l['filas'];
        $this->assertSame(['codigo', 'IMG-YERBA'], [$yerba['estado'], $yerba['articulo']['codigo']], 'por el código leído');
        $this->assertSame(['codigo', 'T-IMG-GALL'], [$gall['estado'], $gall['articulo']['codigo']], 'por el código de barras');
        $this->assertTrue($gall['bultos'], 'dice «cajas» y el artículo tiene unidades por bulto');
        $this->assertSame(['parecido', 'T-IMG-AZU'], [$azu['estado'], $azu['articulo']['codigo']], 'por la descripción, para revisar');
        $this->assertSame('ninguno', $nada['estado'], 'nunca un artículo dado de baja');
        $this->assertNull($nada['articulo']);
        $this->assertFalse($nada['usar'], 'sin coincidencias no se tilda');
        $this->assertSame(['El renglón 4 está medio borroso.'], $l['notas']);
        $this->assertStringContainsString('DISTRIBUIDORA EJEMPLO SA', $l['motivo']);
    }

    public function testIngresoSumaCambiaElCostoYRecuerdaLoElegido(): void
    {
        $svc = new StockImagenService();
        $l = $this->lote();
        $post = ['modo' => 'INGRESO', 'deposito' => $this->principal, 'motivo' => 'Remito 1234', 'filas' => [
            ['usar' => '1', 'articulo' => 'IMG-YERBA', 'cantidad' => '24', 'unidad' => 'unidades', 'costo' => '2.500,00'],
            ['usar' => '1', 'articulo' => 'T-IMG-GALL', 'cantidad' => '2', 'unidad' => 'bultos', 'costo' => ''],
            ['usar' => '1', 'articulo' => 'T-IMG-AZU', 'cantidad' => '10', 'unidad' => 'unidades', 'costo' => '1.200'],
            ['articulo' => '', 'cantidad' => '3', 'unidad' => 'unidades'],
        ]];
        $r = $svc->grabar($l, $post, $this->admin, true);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(3, $r['renglones']);
        $this->assertSame(['IMG-YERBA'], $r['costos'], 'solo cambió el costo de la yerba (el del azúcar era el mismo)');
        $st = new StockService();
        $this->assertSame(24.0, $st->saldo('IMG-YERBA'));
        $this->assertSame(24.0, $st->saldo('T-IMG-GALL'), '2 bultos de 12');
        $this->assertSame(10.0, $st->saldo('T-IMG-AZU'));
        $this->assertSame(2500.0, (float) $this->fila("SELECT costo FROM articulos WHERE codigo = 'IMG-YERBA'")['costo']);
        $m = Db::pdo()->query("SELECT COUNT(*) n, COUNT(DISTINCT grupo) g, MIN(origen) o, MIN(motivo) mo FROM stock_movimientos WHERE articulo LIKE '%IMG%'")->fetch();
        $this->assertSame([3, 1, 'IMAGEN'], [(int) $m['n'], (int) $m['g'], $m['o']], 'un movimiento por renglón, en un mismo grupo y con origen IMAGEN');
        $this->assertStringContainsString('Ingreso desde una imagen: Remito 1234', (string) $m['mo']);
        $this->assertSame(1, (int) Db::pdo()->query('SELECT COUNT(*) FROM stock_cargas_imagen')->fetchColumn());
        // lo elegido por parecido se recuerda (el código leído PR-4471 y la descripción); lo que ya coincidía por código, no
        $alias = Db::pdo()->query('SELECT clave, articulo FROM stock_imagen_alias ORDER BY clave')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame('T-IMG-AZU', $alias['cod:PR-4471'] ?? null);
        $this->assertSame('T-IMG-AZU', $alias['des:azucar comun x 1 kg'] ?? null);
        $this->assertFalse(isset($alias['cod:IMG-YERBA']), 'lo que coincidía por código no se recuerda');
        $otra = $this->lote();
        $this->assertSame(['recordado', 'T-IMG-AZU'], [$otra['filas'][2]['estado'], $otra['filas'][2]['articulo']['codigo']], 'la próxima vez sale «elegido antes»');
        // cambiar a mano un renglón: se recuerda ese
        $post2 = ['modo' => 'INGRESO', 'deposito' => $this->principal, 'filas' => [3 => ['usar' => '1', 'articulo' => 'T-IMG-GALL', 'cantidad' => '3', 'unidad' => 'unidades']]];
        $this->assertTrue($svc->grabar($otra, $post2, $this->admin, false)['ok']);
        $r = (new CoincidenciasArticulos())->reconocer([['codigo' => 'ZZ-999', 'barras' => '', 'descripcion' => 'otra cosa']]);
        $this->assertSame(['recordado', 'T-IMG-GALL'], [$r[0]['estado'], $r[0]['articulo']['codigo']], 'el código leído ZZ-999 quedó recordado como las galletitas');
    }

    public function testConteoDejaElStockEnLoContadoYControla(): void
    {
        $st = new StockService();
        $st->cargar('INGRESO', 'IMG-YERBA', $this->principal, '30', 'unidades', '', null);
        $svc = new StockImagenService();
        $l = $this->lote('CONTEO');
        $base = ['modo' => 'CONTEO', 'deposito' => $this->principal];
        // errores por renglón: sin artículo, cantidad mala, el mismo artículo dos veces
        $r = $svc->grabar($l, $base + ['filas' => [
            ['usar' => '1', 'articulo' => 'IMG-YERBA', 'cantidad' => '18'],
            ['usar' => '1', 'articulo' => 'IMG-YERBA', 'cantidad' => '1'],
            ['usar' => '1', 'articulo' => 'T-IMG-AZU', 'cantidad' => 'diez'],
            ['usar' => '1', 'articulo' => ''],
        ]], $this->admin, true);
        $this->assertFalse($r['ok']);
        $this->assertSame([1, 2, 3], array_keys($r['errores']));
        $this->assertStringContainsString('un solo renglón', $r['errores'][1]);
        $this->assertSame(30.0, $st->saldo('IMG-YERBA'), 'con errores no se mueve nada');
        $r = $svc->grabar($l, $base + ['filas' => [
            ['usar' => '1', 'articulo' => 'IMG-YERBA', 'cantidad' => '18', 'costo' => '9999'],
            2 => ['usar' => '1', 'articulo' => 'T-IMG-AZU', 'cantidad' => '0'],
        ]], $this->admin, true);
        $this->assertTrue($r['ok']);
        $this->assertSame(18.0, $st->saldo('IMG-YERBA'), 'queda en lo contado');
        $this->assertSame(0.0, $st->saldo('T-IMG-AZU'));
        $this->assertSame(1, $r['movidos'], 'el azúcar ya estaba en 0');
        $this->assertSame(2000.0, (float) $this->fila("SELECT costo FROM articulos WHERE codigo = 'IMG-YERBA'")['costo'], 'en un conteo no se toca el costo');
        $this->assertFalse($svc->grabar($l, ['modo' => 'OTRO', 'deposito' => $this->principal, 'filas' => []], $this->admin, true)['ok']);
        $this->assertFalse($svc->grabar($l, $base + ['filas' => []], $this->admin, true)['ok'], 'nada tildado');
    }

    public function testLecturaRealYNormalizacion(): void
    {
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'sk-prueba', 'modelo' => '']);
        $enviado = '';
        LectorStock::$transporte = function (string $url, array $cab, string $cuerpo) use (&$enviado): array {
            $enviado = $cuerpo;
            $json = ['documento' => 'conteo', 'proveedor' => '', 'numero' => '', 'renglones' => [
                ['codigo' => 'A1', 'descripcion' => 'Uno', 'cantidad' => '1.234,5', 'unidad' => 'cajas'],
                ['codigo' => '', 'descripcion' => '', 'cantidad' => 3],
                ['codigo' => 'A2', 'descripcion' => 'Dos', 'cantidad' => -4, 'costo_unitario' => '12,50']], 'notas' => ['tachado']];
            return ['status' => 200, 'body' => (string) json_encode(['content' => [['type' => 'text', 'text' => "Listo:\n```json\n" . json_encode($json) . "\n```"]]])];
        };
        $pdf = "%PDF-1.4\n%%EOF";
        $r = (new LectorStock())->leer([['bytes' => $pdf, 'mime' => 'application/pdf', 'nombre' => 'conteo.pdf'], ['bytes' => $pdf, 'mime' => 'application/pdf', 'nombre' => 'p2.pdf']]);
        $this->assertStringContainsString('"type":"document"', $enviado);
        $this->assertStringContainsString('páginas de un mismo documento', $enviado);
        $this->assertSame('conteo', $r['documento']);
        $this->assertCount(2, $r['items'], 'el renglón vacío no cuenta');
        $this->assertSame([1234.5, true], [$r['items'][0]['cantidad'], $r['items'][0]['bultos']]);
        $this->assertSame([0.0, 12.5], [$r['items'][1]['cantidad'], $r['items'][1]['costo']]);
        $this->assertContains('tachado', $r['notas']);
        $this->assertTrue((bool) array_filter($r['notas'], static fn ($n) => str_contains($n, 'Dos')), 'avisa la cantidad negativa');
        try {
            (new LectorStock())->leer(array_fill(0, 6, ['bytes' => $pdf, 'mime' => 'application/pdf', 'nombre' => 'x.pdf']));
            $this->fail('más de 5');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Hasta 5', $e->getMessage());
        }
        Config::set('ia', ['modo' => 'apagado']);
        try {
            (new LectorStock())->leer([['bytes' => $pdf, 'mime' => 'application/pdf', 'nombre' => 'x.pdf']]);
            $this->fail('sin IA');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no está activada', $e->getMessage());
        }
    }

    public function testPantallaPermisosYModulo(): void
    {
        $this->loginComo($this->admin);
        $this->assertSame(200, $this->get('/stock/desde-imagen')->status);
        $this->assertSame(302, $this->get('/stock/desde-imagen/revisar')->status, 'sin carga en revisión vuelve');
        Session::set('stock_imagen', $this->lote());
        $res = $this->get('/stock/desde-imagen/revisar');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Parecido: revisalo', $res->body);
        $tok = Session::get('stock_imagen')['token'];
        $res = $this->post('/stock/desde-imagen/grabar', ['token' => $tok, 'modo' => 'INGRESO', 'deposito' => $this->principal, 'filas' => [['usar' => '1', 'articulo' => 'IMG-YERBA', 'cantidad' => '5']]]);
        $this->assertSame(302, $res->status, substr($res->body, 0, 2000));
        $this->assertNull(Session::get('stock_imagen'), 'grabada, la carga se cierra');
        $this->assertSame(302, $this->post('/stock/desde-imagen/grabar', ['token' => $tok, 'modo' => 'INGRESO', 'deposito' => $this->principal,
            'filas' => [['usar' => '1', 'articulo' => 'IMG-YERBA', 'cantidad' => '5']]])->status);
        $this->assertSame(5.0, (new StockService())->saldo('IMG-YERBA'), 'el doble envío no suma dos veces');

        $op = $this->crearUsuario('t_simg_op', 'operador');
        $this->loginComo($op);
        $this->assertSame(403, $this->get('/stock/desde-imagen')->status, 'el operador no mueve stock');
        // módulo apagado en un cliente (aunque tenga stock)
        $this->loginComo($this->admin);
        Config::set('instancia', ['host' => 'cliente.test', 'dir' => sys_get_temp_dir()]);
        Config::set('modulos', ['stock' => true]);
        $this->assertSame(404, $this->get('/stock/desde-imagen')->status);
        $this->assertSame(200, $this->get('/stock')->status);
        Config::set('modulos', ['stock' => true, 'stock_imagen' => true]);
        $this->assertSame(200, $this->get('/stock/desde-imagen')->status);
        Config::set('modulos', ['stock' => false, 'stock_imagen' => true]);
        $this->assertSame(404, $this->get('/stock/desde-imagen')->status, 'necesita «Stock»');
    }
}
