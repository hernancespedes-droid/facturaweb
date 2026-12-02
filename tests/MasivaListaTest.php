<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Db;
use App\Modules\FacturacionMasiva\Coincidencias;
use App\Modules\FacturacionMasiva\Preparacion;

/** Facturación masiva → «Pegar lista de clientes»: reconocer al cliente por el nombre, adivinar columnas, revisar en la grilla y armar las pre-facturas. */
final class MasivaListaTest extends ComprobantesTestCase
{
    private const PERM = ['credito' => false, 'stock' => false];

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = Db::pdo();
        foreach (['prefacturas', 'prefacturas_lotes', 'prefacturas_alias'] as $t) {
            $pdo->exec("DELETE FROM {$t}");
        }
        $pdo->exec("DELETE FROM configuracion WHERE clave = 'interno.masiva_preparar'");
        $pdo->exec("INSERT INTO clientes (codigo, razon_social, nombre_fantasia, domicilio, iva, cuit, forma_pago, emailfc) VALUES
            (990010, 'RECOPILTAE SA', NULL, 'C 1', 1, 30715966574, 2, 'pagos@recopiltae.com'),
            (990011, 'FRARE HNOS SRL', NULL, 'C 2', 1, NULL, 2, 'frare@ejemplo.com'),
            (990012, 'EL NUEVO CHACHO SRL', 'Nuevo Chacho', 'C 3', 1, NULL, 2, NULL),
            (990013, 'INSTITUTO CERVANTES', NULL, 'C 4', 3, NULL, 2, 'cervantes@ejemplo.com'),
            (990014, 'INSTITUTO CERVANTINO', NULL, 'C 5', 3, NULL, 2, NULL),
            (990015, 'PROCESADORA AVELLANEDA SA', NULL, 'C 6', 1, NULL, 2, 'proc@ejemplo.com'),
            (990016, 'TWENTY SIX TW SA', NULL, 'C 7', 1, NULL, 2, NULL)");
    }

    protected function tearDown(): void
    {
        $pdo = Db::pdo();
        foreach (['prefacturas', 'prefacturas_lotes', 'prefacturas_alias'] as $t) {
            $pdo->exec("DELETE FROM {$t}");
        }
        $pdo->exec("DELETE FROM configuracion WHERE clave = 'interno.masiva_preparar'");
        parent::tearDown();
    }

    /** Como sale al copiar del Excel del cliente: títulos arriba, columnas del medio y el importe del último mes a la derecha. */
    private function pegado(): string
    {
        return implode("\n", [
            "\t\t\tseptiembre\t\tdiciembre",
            "Empresa\t\t\t\t\t",
            "RECOPILTAE\t10\t\t$ 300.000,00\t\t$ 324.597,70",
            "FRARE\t10\t\t$ 380.000,00\t\t$ 381.870,80",
            "Nuevo chacho\t10\t\t$ 190.000,00\t\t$ 197.547,68",
            "INSTITUTO CERVANTES\t10\t\t$ 320.000,00\t\t$ 328.553,06",
            "procesadora avelaneda\t10\t\t$ 800.000,00\t\t$ 815.803,65",
            "INSTITUTO\t10\t\t\t\t$ 1.000,00",
            "26 TW\t10\t\t$ 190.000,00\t\t$ 195.936,44",
            "BECHER\t10\t\t\t\t",
            "Total\t\t\t\t\t$ 2.243.373,89",
        ]);
    }

    public function testReconoceAlClientePorElNombre(): void
    {
        $r = (new Coincidencias())->reconocer(['RECOPILTAE', 'Nuevo chacho', 'INSTITUTO CERVANTES', 'FRARE', 'procesadora avelaneda', 'INSTITUTO', 'XYZ ZETA']);
        $this->assertSame(['igual', 990010], [$r['RECOPILTAE']['estado'], $r['RECOPILTAE']['cliente']['codigo']], 'sin «SA» es igual');
        $this->assertSame(['igual', 990012], [$r['Nuevo chacho']['estado'], $r['Nuevo chacho']['cliente']['codigo']], 'por el nombre de fantasía');
        $this->assertSame(['igual', 990013], [$r['INSTITUTO CERVANTES']['estado'], $r['INSTITUTO CERVANTES']['cliente']['codigo']]);
        $this->assertSame(['parecido', 990011], [$r['FRARE']['estado'], $r['FRARE']['cliente']['codigo']], 'una palabra de más en la ficha: propuesto para revisar');
        $this->assertSame(['parecido', 990015], [$r['procesadora avelaneda']['estado'], $r['procesadora avelaneda']['cliente']['codigo']], 'tolera un error de tipeo');
        $this->assertSame('dudoso', $r['INSTITUTO']['estado'], 'dos parecidos: no se elige ninguno');
        $this->assertNull($r['INSTITUTO']['cliente']);
        $this->assertSame([990013, 990014], array_values(array_intersect([990013, 990014], array_column($r['INSTITUTO']['candidatos'], 'codigo'))));
        $this->assertSame('ninguno', $r['XYZ ZETA']['estado']);
        $this->assertSame('pagos@recopiltae.com', $r['RECOPILTAE']['cliente']['email'], 'trae el mail de la ficha');

        // lo elegido una vez se recuerda: «26 TW» no se parece a nada, pero la próxima vez sale solo
        (new Coincidencias())->recordar('26 TW', 990016, 0);
        $r = (new Coincidencias())->reconocer(['26 tw', '26 TW']);
        $this->assertSame(['recordado', 990016], [$r['26 TW']['estado'], $r['26 TW']['cliente']['codigo']]);
        Db::pdo()->exec('UPDATE clientes SET activo = 0 WHERE codigo = 990016');
        $this->assertSame('ninguno', (new Coincidencias())->reconocer(['26 TW'])['26 TW']['estado'], 'nunca un cliente desactivado');
    }

    public function testAdivinaColumnasYSalteaTitulosYTotal(): void
    {
        $t = Preparacion::desdeTexto($this->pegado());
        $c = Preparacion::adivinar($t);
        $this->assertSame([0, 5], [$c['cliente'], $c['importe']], 'cliente a la izquierda, importe del último mes a la derecha');
        $f = Preparacion::filas($t, $c['cliente'], $c['importe']);
        $this->assertSame(['RECOPILTAE', 'FRARE', 'Nuevo chacho', 'INSTITUTO CERVANTES', 'procesadora avelaneda', 'INSTITUTO', '26 TW', 'BECHER', 'Total'], array_column($f, 'texto'));
        $this->assertSame(324597.70, $f[0]['importe']);
        $this->assertTrue($f[0]['incluir']);
        $this->assertFalse($f[7]['incluir'], 'sin importe: sin tildar');
        $this->assertFalse($f[8]['incluir'], 'el total no se factura');
        $this->assertSame(1620.94, Preparacion::importe('$ 1.620,94'));
        $this->assertSame(1620.94, Preparacion::importe('1620.94'));
        $this->assertNull(Preparacion::importe('diciembre'));
    }

    public function testConfirmarArmaUnaPreFacturaPorFilaConElArticuloYElMailDeLaFicha(): void
    {
        $filas = [
            ['texto' => 'RECOPILTAE', 'cliente' => '990010', 'importe' => '324.597,70', 'incluir' => true],
            ['texto' => 'INSTITUTO', 'cliente' => '', 'importe' => '1.000,00', 'incluir' => true],
            ['texto' => 'BECHER', 'cliente' => '', 'importe' => '', 'incluir' => false],
        ];
        $op = ['articulo' => 'T-ART', 'descripcion' => 'Abono mensual', 'texto' => 'Período diciembre', 'precio' => 'final', 'fecha' => '', 'cobro' => 'CC', 'sucursal' => '99', 'recordar' => '1'];
        $mal = (new Preparacion())->confirmar($filas, $op, 'Lista pegada', 0, self::PERM);
        $this->assertFalse($mal['ok']);
        $this->assertSame([1 => 'Elegí el cliente.'], $mal['filas_error']);
        $this->assertSame(0, (int) Db::pdo()->query('SELECT COUNT(*) FROM prefacturas')->fetchColumn(), 'con errores no se arma nada');

        $filas[1]['cliente'] = '990013';
        $r = (new Preparacion())->confirmar($filas, $op, 'Lista pegada', 0, self::PERM);
        $this->assertTrue($r['ok']);
        $this->assertSame(2, $r['resultado']['prefacturas']);
        $p = Db::pdo()->query('SELECT * FROM prefacturas ORDER BY id')->fetchAll();
        $a = json_decode((string) $p[0]['datos'], true);
        $this->assertSame(['990010', 'pagos@recopiltae.com', '2'], [$a['cliente'], $a['email'], $a['forma_pago']]);
        $this->assertSame(['T-ART', 'Abono mensual', 'Período diciembre', '1'], [$a['items'][0]['articulo'], $a['items'][0]['descripcion'], $a['items'][0]['texto'], $a['items'][0]['cantidad']]);
        $this->assertSame(['A', '324597.70', null], [$p[0]['letra'], $p[0]['total'], $p[0]['errores']], 'factura A: el importe final se pasa a neto y el total da igual');
        $this->assertSame(['B', '1000.00'], [$p[1]['letra'], $p[1]['total']]);
        $this->assertStringStartsWith('RECOPILTAE', (string) $p[0]['referencia']);
        // recordó «INSTITUTO» → Instituto Cervantes, y las opciones para la próxima
        $this->assertSame('recordado', (new Coincidencias())->reconocer(['INSTITUTO'])['INSTITUTO']['estado']);
        $this->assertSame(['T-ART', 'Período diciembre'], [Preparacion::preferencias()['articulo'], Preparacion::preferencias()['texto']]);
    }

    public function testPantallasDePegarYRevisar(): void
    {
        $this->loginComo($this->crearUsuario('t_op', 'operador'));
        $this->assertSame(403, $this->get('/facturacion-masiva/pegar')->status);
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $this->assertSame(200, $this->get('/facturacion-masiva/pegar')->status);
        $r = $this->post('/facturacion-masiva/pegar', ['texto' => $this->pegado()]);
        $this->assertSame(302, $r->status);
        $loc = (string) ($r->headers['Location'] ?? '');
        $this->assertTrue(preg_match('/lista\?t=([0-9a-f]{20})$/', $loc, $m) === 1, 'va a la grilla: ' . $loc);
        $g = $this->get('/facturacion-masiva/lista', ['t' => $m[1]]);
        $this->assertSame(200, $g->status);
        foreach (['RECOPILTAE SA', 'Encontrado', 'Parecido: revisalo', 'Elegí uno', 'INSTITUTO CERVANTINO', 'pagos@recopiltae.com', '324.597,70', 'Armar las pre-facturas'] as $txt) {
            $this->assertStringContainsString($txt, $g->body);
        }
        // otra columna de importe (septiembre)
        $this->assertStringContainsString('300.000,00', $this->get('/facturacion-masiva/lista', ['t' => $m[1], 'col_importe' => '3'])->body);
        // confirmar con una fila sin cliente: vuelve a la grilla marcándola, sin armar nada
        $post = ['t' => $m[1], 'articulo' => 'T-ART', 'precio' => 'final', 'cobro' => 'CC', 'sucursal' => '99', 'recordar' => '1', 'filas' => [
            0 => ['texto' => 'RECOPILTAE', 'cliente' => '990010', 'importe' => '324.597,70', 'incluir' => '1'],
            5 => ['texto' => 'INSTITUTO', 'cliente' => '', 'importe' => '1.000,00', 'incluir' => '1'],
        ]];
        $mal = $this->post('/facturacion-masiva/lista', $post);
        $this->assertSame(422, $mal->status);
        $this->assertStringContainsString('Elegí el cliente.', $mal->body);
        $post['filas'][5]['cliente'] = '990014';
        $ok = $this->post('/facturacion-masiva/lista', $post);
        $this->assertSame(302, $ok->status);
        $this->assertStringContainsString('/facturacion-masiva?lote=', (string) ($ok->headers['Location'] ?? ''));
        $this->assertSame(2, (int) Db::pdo()->query("SELECT COUNT(*) FROM prefacturas WHERE estado = 'pendiente'")->fetchColumn());
        $this->assertSame(302, $this->get('/facturacion-masiva/lista', ['t' => $m[1]])->status, 'la lista ya usada no se puede volver a confirmar');
    }
}
