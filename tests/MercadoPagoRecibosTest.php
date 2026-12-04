<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\CuentaCorriente\CuentaCorrienteService;
use App\Modules\MercadoPago\MercadoPago;
use App\Modules\MercadoPago\MercadoPagoController;
use App\Modules\MercadoPago\MercadoPagoService;

/**
 * D-189 (0.77.0): el recibo de cuenta corriente con Mercado Pago se emite solo cuando se acredita el pago, y con Mercado Pago encendido
 * «MERCADO PAGO» no se elige a mano en ninguna forma de pago (venta, cambio, recibo, facturación masiva).
 */
final class MercadoPagoRecibosTest extends ComprobantesTestCase
{
    private MercadoPagoService $mp;
    private int $ana;
    private int $beto;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('mp', ['modo' => 'simulado', 'expira_minutos' => 30]);
        MercadoPago::$transporte = null;
        MercadoPagoController::$cuerpoCrudo = null;
        Db::pdo()->exec('DELETE FROM mp_cobros');
        $this->mp = new MercadoPagoService();
        $this->ana = $this->crearUsuario('t_mpr_ana', 'operador');
        $this->beto = $this->crearUsuario('t_mpr_beto', 'admin');
    }

    protected function tearDown(): void
    {
        Config::set('mp', ['modo' => 'apagado']);
        MercadoPago::$transporte = null;
        Db::pdo()->exec('DELETE FROM mp_cobros');
        parent::tearDown();
    }

    /** Factura a cuenta corriente de 242 del cliente 990001. @return int ctact.fe_clave */
    private function deuda(): int
    {
        $fc = $this->emitir($this->pedido());
        return (int) $this->fila('SELECT fe_clave FROM ctact WHERE subdiario_id = ?', [$fc['id']])['fe_clave'];
    }

    /** @return array<string,mixed> */
    private function datosRecibo(int $ctact, string $importe = '242', array $extra = []): array
    {
        return $extra + ['cliente' => '990001', 'fecha' => date('d/m/Y'), 'sucursal' => '99', 'imputar' => [$ctact => $importe]];
    }

    private function saldo(int $ctact): float
    {
        return (float) $this->fila('SELECT saldo FROM ctact WHERE fe_clave = ?', [$ctact])['saldo'];
    }

    private function recibos(): int
    {
        return (int) Db::pdo()->query('SELECT COUNT(*) FROM cobra')->fetchColumn();
    }

    private function aprobado(array $cobro, ?float $monto = null): array
    {
        return ['id' => '777001', 'estado' => 'approved', 'referencia' => (string) $cobro['token'], 'monto' => $monto ?? (float) $cobro['importe']];
    }

    public function testElReciboNoSeEmiteHastaQueSeAcreditaElPago(): void
    {
        $ct = $this->deuda();
        $cajaAntes = (int) Db::pdo()->query('SELECT COUNT(*) FROM caja')->fetchColumn();
        // los medios de pago que vengan cargados se ignoran: es todo Mercado Pago por lo que se cobra (242 - 10 de descuento)
        $r = $this->mp->iniciarRecibo($this->datosRecibo($ct, '242', ['descuento' => '10', 'pagos' => [['fpago' => 'EF', 'importe' => '5']]]), $this->ana);
        $this->assertTrue($r['ok'], json_encode($r['errores']));
        $c = $r['cobro'];
        $this->assertSame(['pendiente', 232.0, 'recibo'], [$c['estado'], (float) $c['importe'], $c['origen']]);
        $this->assertStringStartsWith('Recibo a ', $c['descripcion']);
        $this->assertStringNotContainsString('pagos', $c['datos'], 'los medios de pago no se guardan');
        $this->assertSame(0, $this->recibos(), 'sin acreditación no hay recibo');
        $this->assertSame(242.0, $this->saldo($ct), 'la factura sigue debiéndose');
        $this->assertSame($cajaAntes, (int) Db::pdo()->query('SELECT COUNT(*) FROM caja')->fetchColumn(), 'nada entra a la caja');
        $this->assertStringContainsString('/recibos/nuevo?cliente=990001', MercadoPagoService::urlVolver($c));

        $ok = $this->mp->confirmar($c['token'], $this->aprobado($c));
        $this->assertTrue($ok['ok'], $ok['mensaje']);
        $this->assertSame('emitido', $ok['cobro']['estado']);
        $this->assertSame(1, $this->recibos());
        $this->assertSame(0.0, $this->saldo($ct), 'el recibo canceló la factura');
        $cobra = $this->fila('SELECT id, neto, usuario_id, operacion FROM cobra');
        $this->assertSame([(int) $cobra['id'], '232.00', $this->ana, $c['token']], [(int) $ok['cobro']['recibo_id'], $cobra['neto'], (int) $cobra['usuario_id'], $cobra['operacion']]);
        $caja = $this->fila("SELECT p_fpago, p_importe, usuario_id FROM caja WHERE tipo = 'RC'");
        $this->assertSame(['MP', '232.00', $this->ana], [$caja['p_fpago'], $caja['p_importe'], (int) $caja['usuario_id']], 'en caja como Mercado Pago, a nombre de quien cobró');
        $this->assertSame(url('/recibos/' . (int) $cobra['id'] . '/imprimir') . '?auto=1', MercadoPagoService::urlFinal($ok['cobro']), 'acreditado, va directo a imprimir el recibo');
        $this->assertNull(\App\Modules\Caja\CajaService::$actor);
        // la notificación repetida no emite otro recibo
        $this->assertTrue($this->mp->confirmar($c['token'], $this->aprobado($c))['ok']);
        $this->assertSame(1, $this->recibos());
    }

    public function testElPresupuestoSeCobraConMercadoPagoAlEmitirloOConElRecibo(): void
    {
        // 1) al emitirlo: «Cobrar con Mercado Pago» en la revisión, el presupuesto sale recién al acreditarse
        $r = $this->mp->iniciar($this->pedido(['tipo' => 'PR', 'forma_pago' => null]), $this->ana);
        $this->assertTrue($r['ok'], json_encode($r['errores']));
        $this->assertSame(0, (int) Db::pdo()->query("SELECT COUNT(*) FROM subdiario WHERE tipo = 'PR'")->fetchColumn(), 'sin acreditación no hay presupuesto');
        $this->assertTrue($this->mp->confirmar($r['cobro']['token'], $this->aprobado($r['cobro']))['ok']);
        $pr = $this->fila("SELECT fe_clave FROM subdiario WHERE tipo = 'PR'");
        $this->assertSame('MP', $this->fila('SELECT p_fpago FROM caja WHERE subdiario_id = ?', [$pr['fe_clave']])['p_fpago']);
        // 2) un presupuesto que quedó a cuenta corriente se cobra después con el recibo y Mercado Pago
        $pr2 = $this->emitir($this->pedido(['tipo' => 'PR']));
        $ct = (int) $this->fila('SELECT fe_clave FROM ctact WHERE subdiario_id = ?', [$pr2['id']])['fe_clave'];
        $deuda = $this->saldo($ct);
        $this->assertTrue($deuda > 0, 'el presupuesto quedó debiéndose');
        $ini = $this->mp->iniciarRecibo($this->datosRecibo($ct, number_format($deuda, 2, ',', '')), $this->ana);
        $this->assertTrue($ini['ok'], json_encode($ini['errores']));
        $c = $ini['cobro'];
        $this->assertSame($deuda, $this->saldo($ct), 'hasta que se acredita el presupuesto se sigue debiendo');
        $this->assertTrue($this->mp->confirmar($c['token'], $this->aprobado($c))['ok']);
        $this->assertSame(0.0, $this->saldo($ct), 'el recibo canceló el presupuesto');
    }

    public function testACuentaSinDeudaYErroresDelRecibo(): void
    {
        $r = $this->mp->iniciarRecibo(['cliente' => '990001', 'fecha' => date('d/m/Y'), 'sucursal' => '99', 'anticipo' => '500'], $this->ana);
        $this->assertTrue($r['ok'], json_encode($r['errores']));
        $this->mp->confirmar($r['cobro']['token'], $this->aprobado($r['cobro']));
        $this->assertSame(500.0, (float) $this->fila("SELECT saldo FROM ctact WHERE tipo = 'RC'")['saldo'], 'queda como saldo a favor');

        $e = $this->mp->iniciarRecibo(['cliente' => '990001', 'fecha' => date('d/m/Y'), 'sucursal' => '99'], $this->ana);
        $this->assertFalse($e['ok']);
        $this->assertTrue(isset($e['errores']['imputar']), 'sin nada para cobrar');
        $e = $this->mp->iniciarRecibo(['cliente' => '990001', 'fecha' => date('d/m/Y'), 'sucursal' => '99', 'anticipo' => '50', 'descuento' => '50'], $this->ana);
        $this->assertFalse($e['ok']);
        $this->assertTrue(isset($e['errores']['pagos']), 'con todo cubierto por el descuento no hay nada que cobrar con Mercado Pago');
        $this->assertSame(1, (int) Db::pdo()->query('SELECT COUNT(*) FROM mp_cobros')->fetchColumn(), 'lo que no valida no deja cobro');
    }

    public function testSiLaFacturaSeCobroMientrasTantoQuedaParaResolver(): void
    {
        $ct = $this->deuda();
        $c = $this->mp->iniciarRecibo($this->datosRecibo($ct), $this->ana)['cobro'];
        // otro cajero cobra la misma factura en efectivo antes de que se acredite el pago
        $cc = new CuentaCorrienteService();
        $r = $cc->armarRecibo($this->datosRecibo($ct) + ['pagos' => [['fpago' => 'EF', 'importe' => '242']]]);
        $this->assertSame([], $r['errores']);
        $cc->emitirRecibo($r['recibo'], bin2hex(random_bytes(16)), $this->beto);
        $res = $this->mp->confirmar($c['token'], $this->aprobado($c));
        $this->assertFalse($res['ok']);
        $this->assertSame('error_emision', $res['cobro']['estado']);
        $this->assertStringContainsString('ya no se puede emitir', (string) $res['cobro']['error']);
        $this->assertSame(1, $this->recibos(), 'no se cobra dos veces la misma factura');
        // importe acreditado distinto: tampoco emite
        $ct2 = $this->deuda();
        $c2 = $this->mp->iniciarRecibo($this->datosRecibo($ct2), $this->ana)['cobro'];
        $this->assertSame('error_emision', $this->mp->confirmar($c2['token'], $this->aprobado($c2, 100.0))['cobro']['estado']);
        $this->assertSame(242.0, $this->saldo($ct2));
    }

    public function testConMercadoPagoEncendidoNoSeEligeAMano(): void
    {
        $ct = $this->deuda();
        $formas = (new CuentaCorrienteService())->formasDePago();
        $this->assertContains('MP', array_column($formas, 'codigo'));
        $this->assertNotContains('MP', array_column(MercadoPago::formasElegibles($formas), 'codigo'), 'encendido: no se ofrece');
        $this->assertContains('TR', array_column(MercadoPago::formasElegibles($formas), 'codigo'), 'la transferencia sigue');
        // recibo
        $r = (new CuentaCorrienteService())->armarRecibo($this->datosRecibo($ct) + ['pagos' => [['fpago' => 'MP', 'importe' => '242']]]);
        $this->assertStringContainsString('Cobrar con Mercado Pago', $r['errores']['pagos'] ?? '');
        // venta (también mezclado con otra forma)
        $v = (new ComprobantesService())->armar($this->pedido(['forma_pago' => '1', 'fpago' => 'MP']));
        $this->assertFalse($v['ok']);
        $this->assertStringContainsString('Cobrar con Mercado Pago', json_encode($v['errores'], JSON_UNESCAPED_UNICODE));
        $v = (new ComprobantesService())->armar($this->pedido(['forma_pago' => '1', 'pagos' => [['fpago' => 'EF', 'importe' => '100'], ['fpago' => 'MP', 'importe' => '142']]]));
        $this->assertFalse($v['ok']);
        // apagado: es una forma más (la anotan a mano)
        Config::set('mp', ['modo' => 'apagado']);
        $this->assertContains('MP', array_column(MercadoPago::formasElegibles($formas), 'codigo'));
        $this->assertSame([], (new CuentaCorrienteService())->armarRecibo($this->datosRecibo($ct) + ['pagos' => [['fpago' => 'MP', 'importe' => '242']]])['errores']);
        $this->assertTrue((new ComprobantesService())->armar($this->pedido(['forma_pago' => '1', 'fpago' => 'MP']))['ok']);
    }

    public function testLaVentanaCobrarVentaOfreceMercadoPago(): void
    {
        $this->loginComo($this->ana);
        $r = (new ComprobantesService())->armar($this->pedido(['forma_pago' => null]), false, $this->ana);
        $html = \App\Modules\Comprobantes\ComprobantesController::pantallaRevisar($r['cbte'], $this->pedido(['forma_pago' => null]))->body;
        $ventana = substr($html, (int) strpos($html, 'data-cobro '), (int) strpos($html, '</dialog>') - (int) strpos($html, 'data-cobro '));
        $this->assertStringContainsString('data-cobro-mp', $ventana, 'el botón está adentro de la ventana (en el kiosco se abre sola)');
        $this->assertStringContainsString('/mercadopago/iniciar', $ventana);
        $this->assertStringNotContainsString('value="MP"', $html);
        Config::set('mp', ['modo' => 'apagado']);
        $html = \App\Modules\Comprobantes\ComprobantesController::pantallaRevisar($r['cbte'], $this->pedido(['forma_pago' => null]))->body;
        $this->assertStringNotContainsString('data-cobro-mp', $html, 'apagado no se ofrece');
    }

    public function testAcreditadoVaAImprimirYVuelve(): void
    {
        $this->loginComo($this->beto);
        $fc = $this->emitir($this->pedido(['forma_pago' => '1', 'fpago' => 'EF']));
        $t = $this->get('/comprobantes/' . $fc['id'] . '/imprimir', ['auto' => '1', 'desde' => 'kiosco']);
        $this->assertStringContainsString('window.print()', $t->body);
        $this->assertStringContainsString('afterprint', $t->body, 'al terminar de imprimir vuelve solo');
        $this->assertStringContainsString('/kiosco?hecho=' . $fc['id'], $t->body);
        $this->assertStringContainsString('Listo: volver al kiosco', $t->body);
        $sin = $this->get('/comprobantes/' . $fc['id'] . '/imprimir');
        $this->assertStringNotContainsString('afterprint', $sin->body, 'sin ?auto=1 no imprime solo');
        $this->assertStringNotContainsString('data-volver', $sin->body);
        $v = $this->get('/comprobantes/' . $fc['id'] . '/imprimir', ['auto' => '1', 'desde' => 'https://otro.sitio']);
        $this->assertStringNotContainsString('otro.sitio', $v->body, 'desde solo elige entre destinos fijos');
        $this->assertStringContainsString('/comprobantes/' . $fc['id'], $v->body);
        $a4 = $this->get('/comprobantes/' . $fc['id'] . '/imprimir', ['auto' => '1', 'papel' => 'a4']);
        $this->assertStringContainsString('afterprint', $a4->body, 'también en A4');
    }

    public function testFlujoPorHttpYPermisos(): void
    {
        $ct = $this->deuda();
        $this->loginComo($this->ana);
        $form = $this->get('/recibos/nuevo', ['cliente' => '990001']);
        $this->assertStringContainsString('/mercadopago/recibo', $form->body, 'el recibo ofrece el botón');
        $this->assertStringNotContainsString('value="MP"', $form->body, 'y no deja elegir Mercado Pago a mano');
        $post = ['cliente' => '990001', 'fecha' => date('d/m/Y'), 'sucursal' => '99', 'imputar' => [$ct => '242']];
        $r = $this->post('/mercadopago/recibo', $post);
        $this->assertSame(302, $r->status);
        $token = substr((string) $r->headers['Location'], -32);
        $pag = $this->get('/mercadopago/cobro/' . $token);
        $this->assertStringContainsString('no tiene número ni cancela la deuda', $pag->body);
        $this->assertStringContainsString('tu%20cuenta', $pag->body, 'el WhatsApp habla de la cuenta, no de una compra');
        $this->post('/mercadopago/simulador/' . $token . '/pagar');
        $est = json_decode($this->get('/mercadopago/cobro/' . $token . '/estado')->body, true);
        $this->assertSame('emitido', $est['estado']);
        $this->assertStringContainsString('/recibos/', (string) $est['url_final']);
        $this->assertSame(0.0, $this->saldo($ct));
        // un error vuelve al formulario del recibo con el aviso
        $mal = $this->post('/mercadopago/recibo', ['cliente' => '990001', 'fecha' => date('d/m/Y'), 'sucursal' => '99']);
        $this->assertSame(422, $mal->status);
        $this->assertStringContainsString('Indicá cuánto cobrás', $mal->body);
        // el listado lleva al recibo
        $this->loginComo($this->beto);
        $this->assertStringContainsString('Ver recibo', $this->get('/mercadopago')->body);
        // sin permiso de cobrar recibos, no
        Db::pdo()->exec("DELETE rp FROM rol_permisos rp JOIN roles r ON r.id = rp.rol_id JOIN permisos p ON p.id = rp.permiso_id WHERE r.codigo = 'operador' AND p.codigo = 'ctacte.cobrar'");
        try {
            \App\Modules\Auth\Auth::reset();
            $this->loginComo($this->ana);
            $this->assertSame(403, $this->post('/mercadopago/recibo', $post)->status);
        } finally {
            Db::pdo()->exec("INSERT IGNORE INTO rol_permisos (rol_id, permiso_id) SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'ctacte.cobrar' WHERE r.codigo = 'operador'");
            \App\Modules\Auth\Auth::reset();
        }
        // apagado: ni botón ni ruta
        Config::set('mp', ['modo' => 'apagado']);
        $this->assertStringNotContainsString('/mercadopago/recibo', $this->get('/recibos/nuevo', ['cliente' => '990001'])->body);
        $this->assertSame(404, $this->post('/mercadopago/recibo', $post)->status);
    }
}
