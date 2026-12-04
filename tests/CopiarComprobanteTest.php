<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Db;

/** «Copiar comprobante» (0.78.0, D-192): el formulario de uno nuevo con los datos de otro. */
final class CopiarComprobanteTest extends ComprobantesTestCase
{
    protected function tearDown(): void
    {
        Db::pdo()->exec('DELETE FROM creditos WHERE cliente BETWEEN 990001 AND 990099');
        Db::pdo()->exec("DELETE FROM usuarios WHERE rol_id IN (SELECT id FROM roles WHERE codigo LIKE 't\\_%')");
        Db::pdo()->exec("DELETE FROM roles WHERE codigo LIKE 't\\_%'");
        parent::tearDown();
    }

    public function testCopiaUnaFacturaYSeEmiteOtraIgual(): void
    {
        $this->loginComo($this->crearUsuario('t_op', 'operador'));
        $fc = $this->emitir($this->pedido(['observaciones' => 'Abono mensual', 'orden_compra' => 'OC-7', 'descuento' => '10',
            'items' => [['articulo' => 'T-ART', 'descripcion' => 'MANTENIMIENTO', 'texto' => 'Detalle largo', 'cantidad' => '3', 'precio' => '150,5', 'alicuota' => '21']]]));
        $ver = $this->get('/comprobantes/' . $fc['id']);
        $this->assertStringContainsString('/comprobantes/' . $fc['id'] . '/copiar', $ver->body, 'la ficha ofrece copiar');

        $form = $this->get('/comprobantes/' . $fc['id'] . '/copiar');
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('Copia de <b>Factura A 0009-00000001', $form->body);
        foreach (['MANTENIMIENTO', 'Detalle largo', '150,5000', '3,000', 'Abono mensual', 'OC-7', 'T CLIENTE RI SA', 'action="' . url('/comprobantes/revisar')] as $t) {
            $this->assertStringContainsString($t, $form->body, $t);
        }
        $this->assertStringContainsString('value="' . date('Y-m-d') . '"', $form->body, 'la fecha es la de hoy');

        // lo copiado se emite tal cual: mismo total
        $h = $this->svc->obtener($fc['id']);
        $entrada = $this->svc->entradaParaCopiar($h);
        unset($entrada['copia_de']);
        $nueva = $this->emitir($entrada + ['forma_pago' => '2']);
        $this->assertSame(2, $nueva['numero']);
        $total = Db::pdo()->query('SELECT fe_clave, neto FROM subdiario ORDER BY fe_clave')->fetchAll();
        $this->assertSame($total[0]['neto'], $total[1]['neto']);
        $this->assertSame('Abono mensual', $this->fila('SELECT observaciones FROM subdiario WHERE fe_clave = ?', [$nueva['id']])['observaciones']);
    }

    public function testSiElClienteCambioDeLetraElTotalSeMantiene(): void
    {
        $fc = $this->emitir($this->pedido()); // A: 2 x 100 neto
        Db::pdo()->exec('UPDATE clientes SET iva = 3, cuit = NULL WHERE codigo = 990001'); // pasó a consumidor final: B
        $e = $this->svc->entradaParaCopiar($this->svc->obtener($fc['id']));
        $this->assertSame('121,0000', $e['items'][0]['precio'], 'de neto a final');
        $nueva = $this->emitir($e + ['forma_pago' => '2']);
        $f = $this->fila('SELECT letra, neto FROM subdiario WHERE fe_clave = ?', [$nueva['id']]);
        $this->assertSame(['B', 242.0], [$f['letra'], (float) $f['neto']]);

        $b = $this->emitir($this->pedido(['cliente' => '990002', 'items' => [['articulo' => 'T-ART', 'descripcion' => '', 'cantidad' => '1', 'precio' => '121', 'alicuota' => '21']]]));
        Db::pdo()->exec('UPDATE clientes SET iva = 1, cuit = 30708805587 WHERE codigo = 990002');
        $this->assertSame('100,0000', $this->svc->entradaParaCopiar($this->svc->obtener($b['id']))['items'][0]['precio'], 'de final a neto');
    }

    public function testPresupuestoNotaDeDebitoYLoQueNoSeCopia(): void
    {
        $this->loginComo($this->crearUsuario('t_op', 'operador'));
        $pr = $this->emitir($this->pedido(['tipo' => 'PR', 'forma_pago' => '2']));
        $form = $this->get('/comprobantes/' . $pr['id'] . '/copiar');
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('Copia de <b>Presupuesto', $form->body);
        $this->assertStringContainsString('name="tipo" value="PR"', $form->body);

        $fc = $this->emitir($this->pedido());
        $nd = $this->emitir($this->pedido(['tipo' => 'ND', 'asociado' => (string) $fc['id']]));
        $e = $this->svc->entradaParaCopiar($this->svc->obtener($nd['id']));
        $this->assertSame((string) $fc['id'], $e['asociado'], 'la nota de débito propone la misma factura');
        $this->assertSame(200, $this->get('/comprobantes/' . $nd['id'] . '/copiar')->status);

        // la nota de crédito no se copia (tiene que elegir qué corrige)
        $nc = $this->emitir($this->pedido(['tipo' => 'NC', 'asociado' => (string) $fc['id'], 'items' => [['articulo' => 'T-ART', 'descripcion' => '', 'cantidad' => '1', 'precio' => '100', 'alicuota' => '21']]]));
        $this->assertSame(404, $this->get('/comprobantes/' . $nc['id'] . '/copiar')->status);
        $this->assertStringNotContainsString('/copiar', $this->get('/comprobantes/' . $nc['id'])->body);
        $this->assertSame(404, $this->get('/comprobantes/999999/copiar')->status);
    }

    public function testNoCopiaElRenglonDeFinanciacion(): void
    {
        $fc = $this->emitir($this->pedido(['items' => [
            ['articulo' => 'T-ART', 'descripcion' => '', 'cantidad' => '1', 'precio' => '100', 'alicuota' => '21'],
            ['articulo' => '', 'descripcion' => 'Financiación en 3 cuotas', 'cantidad' => '1', 'precio' => '20', 'alicuota' => '21'],
        ]]));
        $this->assertCount(2, $this->svc->entradaParaCopiar($this->svc->obtener($fc['id']))['items'], 'sin crédito, un renglón sin artículo se copia');
        Db::pdo()->prepare("INSERT INTO creditos (cliente, fecha, subdiario_id, metodo, frecuencia, cuotas, contado, capital, interes, total, valor_cuota, primer_vencimiento, creado_en)
            VALUES (990001, CURDATE(), ?, 'coeficiente', 'mensual', 3, 121, 121, 24.2, 145.2, 48.4, CURDATE(), NOW())")->execute([$fc['id']]);
        $items = $this->svc->entradaParaCopiar($this->svc->obtener($fc['id']))['items'];
        $this->assertCount(1, $items, 'el renglón de financiación de un crédito no se copia');
        $this->assertSame('T-ART', $items[0]['articulo']);
    }

    public function testSinPermisoDeEmitirNoCopia(): void
    {
        $fc = $this->emitir($this->pedido());
        $pdo = Db::pdo();
        $pdo->exec("INSERT INTO roles (codigo, nombre) VALUES ('t_consulta', 'T consulta')");
        $rol = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO rol_permisos (rol_id, permiso_id) SELECT ?, id FROM permisos WHERE codigo = 'comprobantes.ver'")->execute([$rol]);
        $u = $this->crearUsuario('t_consulta', 'operador');
        $pdo->prepare('UPDATE usuarios SET rol_id = ? WHERE id = ?')->execute([$rol, $u]);
        $this->loginComo($u);
        $this->assertSame(403, $this->get('/comprobantes/' . $fc['id'] . '/copiar')->status);
        $this->assertStringNotContainsString('Copiar comprobante', $this->get('/comprobantes/' . $fc['id'])->body);
    }
}
