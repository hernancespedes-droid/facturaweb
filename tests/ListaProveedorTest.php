<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Session;
use App\Http\Request;
use App\Modules\Articulos\ActualizacionMasiva;
use App\Modules\Articulos\LectorListaPrecios as L;
use App\Modules\Articulos\ListaProveedor;

/** Lista de precios del proveedor → costos (0.80.0, D-197…D-199): lectura sin IA del Excel, cálculo del costo, emparejado, aplicar, recordar, deshacer y permisos. */
final class ListaProveedorTest extends DbTestCase
{
    private array $param;
    /** @var string[] */
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = Db::pdo();
        $this->param = $pdo->query('SELECT iva, margen_l1, precio_redondeo, precios_con_iva FROM parametros WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
        $this->limpiar();
        $pdo->exec('UPDATE parametros SET iva = 1, margen_l1 = NULL, precio_redondeo = 0, precios_con_iva = 1 WHERE id = 1');
        $ins = $pdo->prepare("INSERT INTO articulos (codigo, descripcion, estado, moneda, alicuota, grabado, costo, precio_de_venta_1, precio_de_venta_2, precio_de_venta_3,
            precio_de_oferta, margen_l1, precio_automatico) VALUES (?, ?, ?, '$', '21', 1, ?, ?, 0, 0, 0, ?, ?)");
        $ins->execute(['T-LP1', 'Tornillo hexagonal galvanizado 10 mm', 'AC', 100, 500, null, 0]);
        $ins->execute(['T-LP2', 'Arandela plana zincada 8 mm', 'AC', 50, 72.6, 20, 1]);
        $ins->execute(['T-LP3', 'Tuerca autofrenante 6 mm', 'BA', 10, 20, null, 0]);
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        foreach ($this->tmp as $t) {
            @unlink($t);
        }
        Db::pdo()->prepare('UPDATE parametros SET iva = ?, margen_l1 = ?, precio_redondeo = ?, precios_con_iva = ? WHERE id = 1')->execute(array_values($this->param));
        Config::set('ia', []);
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        $ids = $pdo->query("SELECT DISTINCT actualizacion_id FROM articulos_precios_historial WHERE articulo LIKE 'T-LP%' AND actualizacion_id IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec("DELETE FROM articulos_precios_historial WHERE articulo LIKE 'T-LP%'");
        if ($ids !== []) {
            $pdo->exec('DELETE FROM precios_actualizaciones WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
        }
        $pdo->exec("DELETE FROM listas_proveedor_alias WHERE articulo LIKE 'T-LP%'");
        $pdo->exec("DELETE FROM articulos WHERE codigo LIKE 'T-LP%'");
    }

    private function art(string $c): array
    {
        return Db::pdo()->query("SELECT * FROM articulos WHERE codigo = '{$c}'")->fetch(\PDO::FETCH_ASSOC);
    }

    private function csv(string $texto): string
    {
        $t = (string) tempnam(sys_get_temp_dir(), 'lpt');
        file_put_contents($t, $texto);
        return $this->tmp[] = $t;
    }

    private const CSV = "FERRETERÍA MAYORISTA SA;;\nLista de precios diciembre;;\n;;\nCód.;Descripción;Precio lista\nTORNILLOS;;\n"
        . "T-LP1;Tornillo hexa galv. 10mm;$ 1.210,00\nX-99;Arandela plana zincada 8 mm;121\nZ-1;Bulón que no vende;5000\nZ-2;Consultar;consultar\n";

    public function testLeeElExcelSinIaYBuscaLaFilaDeTitulos(): void
    {
        $r = (new L())->planilla($this->csv(self::CSV), 'lista.csv');
        $this->assertFalse($r['con_ia']);
        $this->assertSame(['T-LP1', 'Tornillo hexa galv. 10mm', 1210.0], [$r['items'][0]['codigo'], $r['items'][0]['descripcion'], $r['items'][0]['precio']]);
        $this->assertCount(3, $r['items']); // ni el título de rubro ni «consultar»
        $this->assertSame(null, $r['con_iva']);
        $this->assertSame(true, L::porColumnas([['Código', 'Producto', 'Precio c/IVA'], ['A', 'x', '10']])['con_iva']);
        $this->assertNull(L::porColumnas([['a', 'b'], ['c', 'd']]), 'sin títulos reconocibles va a la IA');
        $this->assertSame(1234.5, L::numero('$ 1.234,50'));
        $this->assertSame(1000.0, L::numero('1.000'));
        $this->assertNull(L::numero('consultar'));
    }

    public function testElCostoDescuentaBonificacionEIvaYConvierteDolares(): void
    {
        $op = ListaProveedor::opciones(['bonificacion' => '10', 'cotizacion' => '', 'con_iva' => '']);
        $this->assertSame(90.0, ListaProveedor::costo(100, $op, 21));
        $op = ListaProveedor::opciones(['bonificacion' => '', 'cotizacion' => '1.000,00', 'con_iva' => '1']);
        $this->assertSame(10000.0, ListaProveedor::costo(12.1, $op, 21));
    }

    public function testEmparejaAplicaRecuerdaYSeDeshace(): void
    {
        $lect = (new L())->planilla($this->csv(self::CSV), 'lista.csv');
        $svc = new ListaProveedor();
        $op = ListaProveedor::opciones(['proveedor' => 'Ferretería Mayorista SA', 'bonificacion' => '', 'con_iva' => '1', 'precios' => '1']);
        $lote = $svc->armar($lect, $op, 'lista.csv');
        $this->assertSame(['codigo', 'T-LP1', true], [$lote['filas'][0]['estado'], $lote['filas'][0]['articulo'], $lote['filas'][0]['usar']]);
        $this->assertSame('T-LP2', $lote['filas'][1]['articulo'], 'por parecido de descripción');
        $this->assertSame('', $lote['filas'][2]['articulo']);

        $v = $svc->vistaPrevia($lote);
        $this->assertSame([1000.0, 100.0, 900.0], [$v['filas'][0]['costo_nuevo'], $v['filas'][0]['costo_actual'], $v['filas'][0]['variacion']]);
        $this->assertSame(2, $v['saltos'], '+900 % y +100 %');
        $this->assertSame(145.2, $v['filas'][1]['l1_nuevo'], 'automático: 100 + 20 % + IVA');

        // dos renglones al mismo artículo, o tildado sin artículo: no se aplica nada
        $r = $svc->aplicar($lote, [0 => ['usar' => true, 'articulo' => 'T-LP1'], 1 => ['usar' => true, 'articulo' => 'T-LP1']], 1);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('ya está en el renglón 1', $r['errores'][1]);
        $r = $svc->aplicar($lote, [2 => ['usar' => true, 'articulo' => 'T-LP3']], 1);
        $this->assertStringContainsString('dado de baja', $r['errores'][2]);
        $this->assertSame(100.0, (float) $this->art('T-LP1')['costo']);

        $r = $svc->aplicar($lote, [0 => ['usar' => true, 'articulo' => 'T-LP1'], 1 => ['usar' => true, 'articulo' => 'T-LP2'], 2 => ['usar' => false, 'articulo' => '']], 1);
        $this->assertTrue($r['ok']);
        $this->assertSame([2, ['T-LP1']], [$r['cambiados'], $r['manuales']]);
        $a1 = $this->art('T-LP1');
        $a2 = $this->art('T-LP2');
        $this->assertSame([1000.0, 500.0], [(float) $a1['costo'], (float) $a1['precio_de_venta_1']], 'manual: cambia el costo, no el precio');
        $this->assertSame([100.0, 145.2], [(float) $a2['costo'], (float) $a2['precio_de_venta_1']]);
        $h = Db::pdo()->query("SELECT origen, actualizacion_id FROM articulos_precios_historial WHERE articulo = 'T-LP2' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame(['LISTA', $r['id']], [$h['origen'], (int) $h['actualizacion_id']]);

        // la próxima lista del mismo proveedor lo reconoce aunque cambie el código de la arandela
        $otra = ['items' => [['codigo' => 'X-99', 'barras' => '', 'descripcion' => 'Arandela', 'precio' => 130.0]], 'notas' => [], 'con_ia' => false];
        $l2 = $svc->armar($otra, $op, 'otra.csv');
        $this->assertSame(['recordado', 'T-LP2'], [$l2['filas'][0]['estado'], $l2['filas'][0]['articulo']]);
        $l3 = $svc->armar($otra, ListaProveedor::opciones(['proveedor' => 'Otro proveedor']), 'otra.csv');
        $this->assertSame('', $l3['filas'][0]['articulo'], 'lo recordado es de ese proveedor');

        // se deshace como cualquier actualización de precios
        $d = (new ActualizacionMasiva())->deshacer($r['id'], 1);
        $this->assertSame([true, 2], [$d['ok'], $d['deshechos']]);
        $this->assertSame([100.0, 50.0, 72.6], [(float) $this->art('T-LP1')['costo'], (float) $this->art('T-LP2')['costo'], (float) $this->art('T-LP2')['precio_de_venta_1']]);
    }

    public function testPantallaConPermisoYConIaSimulada(): void
    {
        $this->loginComo($this->crearUsuario('t_lp_oper', 'operador'));
        $this->assertSame(403, $this->get('/articulos/lista-proveedor')->status);

        $this->loginComo($this->crearUsuario('t_lp_admin', 'admin'));
        $r0 = $this->get('/articulos/lista-proveedor');
        $this->assertSame(200, $r0->status, (string) ($r0->headers['Location'] ?? ''));
        $res = $this->app->handle(Request::make('POST', '/articulos/lista-proveedor', [Csrf::CAMPO => Csrf::token(), 'proveedor' => 'Ferretería Mayorista SA', 'con_iva' => '1'], [],
            ['archivos' => ['name' => ['lista.csv'], 'type' => ['text/csv'], 'tmp_name' => [$this->csv(self::CSV)], 'error' => [0], 'size' => [200]]]));
        $this->assertRedirect('/articulos/lista-proveedor/revisar', $res);
        $rev = $this->get('/articulos/lista-proveedor/revisar');
        $this->assertSame(200, $rev->status);
        $this->assertStringContainsString('Tornillo hexa galv. 10mm', $rev->body);
        $this->assertStringContainsString('sin un artículo tuyo parecido', $rev->body);
        $tok = Session::get('lista_proveedor')['token'];
        $sel = json_encode([0 => ['usar' => 1, 'articulo' => 'T-LP1'], 1 => ['usar' => 0, 'articulo' => 'T-LP2']]);
        $res = $this->post('/articulos/lista-proveedor/aplicar', ['token' => $tok, 'seleccion' => $sel, 'proveedor' => 'Ferretería Mayorista SA', 'con_iva' => '1', 'precios' => '1',
            'accion' => 'aplicar']);
        $this->assertSame(302, $res->status);
        $this->assertSame(1000.0, (float) $this->art('T-LP1')['costo']);
        $this->assertSame(50.0, (float) $this->art('T-LP2')['costo'], 'destildado: no cambia');
        $this->assertNull(Session::get('lista_proveedor'));

        // PDF sin IA habilitada: avisa; con IA simulada: lee el ejemplo
        $pdf = $this->csv("%PDF-1.4\n/Type /Page\n%%EOF");
        $subir = fn () => $this->app->handle(Request::make('POST', '/articulos/lista-proveedor', [Csrf::CAMPO => Csrf::token()], [],
            ['archivos' => ['name' => ['lista.pdf'], 'type' => ['application/pdf'], 'tmp_name' => [$pdf], 'error' => [0], 'size' => [30]]]));
        $this->assertRedirect('/articulos/lista-proveedor', $subir());
        $this->assertStringContainsString('la IA no está habilitada', json_encode(Session::takeFlash(), JSON_UNESCAPED_UNICODE));
        Config::set('ia', ['modo' => 'simulado']);
        $this->assertRedirect('/articulos/lista-proveedor/revisar', $subir());
        $this->assertSame('DISTRIBUIDORA EJEMPLO SA', Session::get('lista_proveedor')['opciones']['proveedor']);
    }
}
