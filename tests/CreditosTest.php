<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Db;
use App\Modules\Configuracion\Configuracion;
use App\Modules\CuentaCorriente\CuentaCorrienteService;
use App\Modules\Creditos\CreditoCalculo;
use App\Modules\Creditos\CreditosConfig;
use App\Modules\Creditos\CreditosService;

/** Créditos personales en cuotas: el cálculo, los planes, el límite, la venta en cuotas (ctact, caja), el cobro de una cuota y qué puede cada rol. */
final class CreditosTest extends ComprobantesTestCase
{
    private CreditosService $cr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $this->cr = new CreditosService();
        Db::pdo()->exec('UPDATE clientes SET limite_creditos = 100000 WHERE codigo IN (990001, 990002)');
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        foreach (['creditos_garantes', 'creditos_cuotas', 'creditos', 'creditos_planes'] as $t) {
            $pdo->exec("DELETE FROM `{$t}`");
        }
        $pdo->exec("DELETE FROM configuracion WHERE clave LIKE 'creditos.%'");
        $pdo->exec('DELETE FROM cobra');
        Configuracion::reset();
    }

    /** @param array<string,mixed> $extra */
    private function plan(array $extra = []): int
    {
        $r = $this->cr->guardarPlan($extra + ['nombre' => '3 cuotas', 'frecuencia' => 'mensual', 'cuotas' => '3', 'metodo' => 'coeficiente', 'coeficiente' => '1,5', 'activo' => '1']);
        $this->assertSame([], $r['errores']);
        return (int) $r['id'];
    }

    /** Venta B a consumidor final: 2 × 100 (con IVA) = 200 de contado. @param array<string,mixed> $cuotas */
    private function pedidoCuotas(array $cuotas): array
    {
        return $this->pedido(['cliente' => '990002', 'forma_pago' => '3', 'cuotas' => $cuotas]);
    }

    // ------------------------------------------------------------------ cálculo

    public function testCoeficienteConTasasDelEjemplo(): void
    {
        $c = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'mensual', 'cuotas' => 10, 'coeficiente' => 2.0], 100000, '2026-01-15', null, ['redondeo' => 1]);
        $this->assertTrue($c['ok']);
        $this->assertSame(200000.0, (float) $c['total']);
        $this->assertSame(20000.0, (float) $c['valor_cuota']);
        $this->assertSame(100000.0, (float) $c['interes']);
        $this->assertSame(181.18, round((float) $c['tna'], 2));
        $this->assertSame(440.55, round((float) $c['tea'], 2));
        $this->assertSame('2026-02-15', $c['cuotas'][0]['vencimiento']);
        $suma = array_sum(array_map(static fn ($q) => (float) $q['capital'], $c['cuotas']));
        $this->assertSame(100000.0, round($suma, 2), 'el capital de las cuotas suma lo financiado');
        $this->assertTrue($c['cuotas'][0]['interes'] > $c['cuotas'][9]['interes'], 'francés: más interés al principio');
    }

    public function testConIvaElCftEsMayorQueLaTea(): void
    {
        $c = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'mensual', 'cuotas' => 10, 'coeficiente' => 2.0], 100000, '2026-01-15', null, ['redondeo' => 1, 'iva' => 21]);
        $this->assertSame(440.55, round((float) $c['cft'], 2));
        $this->assertTrue($c['tea'] < $c['cft']);
    }

    public function testDirectoFrancesYRedondeo(): void
    {
        $d = CreditoCalculo::calcular(['metodo' => 'directo', 'frecuencia' => 'mensual', 'cuotas' => 10, 'tasa' => 5.0], 100000, '2026-01-15', null, ['redondeo' => 1]);
        $this->assertSame(150000.0, (float) $d['total']);
        $f = CreditoCalculo::calcular(['metodo' => 'frances', 'frecuencia' => 'mensual', 'cuotas' => 12, 'tasa' => 120.0], 100000, '2026-01-15', null, ['redondeo' => 0]);
        $i = 0.10;
        $this->assertSame(round(100000 * $i / (1 - (1 + $i) ** -12), 2), (float) $f['valor_cuota']);
        $r = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'mensual', 'cuotas' => 3, 'coeficiente' => 1.0], 1000, '2026-01-15', null, ['redondeo' => 10]);
        $this->assertSame([330.0, 330.0, 340.0], array_map(static fn ($q) => (float) $q['total'], $r['cuotas']), 'la última absorbe el redondeo');
    }

    public function testVencimientos(): void
    {
        $m = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'mensual', 'cuotas' => 3, 'coeficiente' => 1.2], 900, '2026-01-31', null, ['domingo_lunes' => false]);
        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], array_column($m['cuotas'], 'vencimiento'), 'del 31 no se corre al 28 para siempre');
        $s = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'semanal', 'cuotas' => 2, 'coeficiente' => 1.2], 900, '2026-01-07', null, ['domingo_lunes' => false]);
        $this->assertSame(['2026-01-14', '2026-01-21'], array_column($s['cuotas'], 'vencimiento'));
        $dom = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'semanal', 'cuotas' => 1, 'coeficiente' => 1.2], 900, '2026-01-04', null, ['domingo_lunes' => true]);
        $this->assertSame('2026-01-12', $dom['cuotas'][0]['vencimiento'], 'domingo 11 pasa al lunes 12');
        $p = CreditoCalculo::calcular(['metodo' => 'coeficiente', 'frecuencia' => 'mensual', 'cuotas' => 2, 'coeficiente' => 1.2], 900, '2026-01-07', '2026-01-20', ['domingo_lunes' => false]);
        $this->assertSame(['2026-01-20', '2026-02-20'], array_column($p['cuotas'], 'vencimiento'), 'primer vencimiento elegido');
    }

    public function testValidacionDePlanes(): void
    {
        $e = $this->cr->guardarPlan(['nombre' => '', 'frecuencia' => 'anual', 'cuotas' => '0', 'metodo' => 'coeficiente', 'coeficiente' => '0,5'])['errores'];
        foreach (['nombre', 'frecuencia', 'cuotas', 'coeficiente'] as $k) {
            $this->assertTrue(isset($e[$k]), "error en {$k}");
        }
        $e = $this->cr->guardarPlan(['nombre' => 'x', 'frecuencia' => 'mensual', 'cuotas' => '3', 'metodo' => 'frances'])['errores'];
        $this->assertTrue(isset($e['tasa']), 'francés pide la TNA');
        $e = $this->cr->guardarPlan(['nombre' => 'x', 'frecuencia' => 'mensual', 'cuotas' => '3', 'metodo' => 'manual', 'monto_minimo' => '500', 'monto_maximo' => '100'])['errores'];
        $this->assertTrue(isset($e['monto_maximo']));
    }

    // ------------------------------------------------------------------ venta en cuotas

    public function testFacturaEnCuotasConAnticipo(): void
    {
        $plan = $this->plan();
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan, 'anticipo' => '50', 'anticipo_fpago' => 'EF']) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertSame([], $r['errores']);
        $cb = $r['cbte'];
        $this->assertSame(275.0, (float) $cb['calculo']['total'], 'contado 200 + financiación 75 (150 × 1,5 − 150)');
        $this->assertSame(225.0, (float) $cb['credito_personal']['calculo']['total']);
        $e = $this->svc->emitir($cb, bin2hex(random_bytes(16)), $this->supervisorId());

        $credito = $this->fila('SELECT * FROM creditos WHERE subdiario_id = ?', [$e['id']]);
        $this->assertSame(3, (int) $credito['cuotas']);
        $this->assertSame('75.00', (string) $credito['valor_cuota']);
        $this->assertSame('150.00', (string) $credito['capital']);
        $this->assertSame('50.00', (string) $credito['anticipo']);
        $fc = $this->fila("SELECT * FROM ctact WHERE subdiario_id = ? AND tico = 1", [$e['id']]);
        $this->assertSame(0.0, (float) $fc['saldo'], 'la deuda de la factura pasó a cuotas');
        $cuotas = Db::pdo()->query('SELECT saldo, vencimiento, cuota FROM ctact WHERE tico = 6 ORDER BY cuota')->fetchAll();
        $this->assertCount(3, $cuotas);
        $this->assertSame(225.0, array_sum(array_map(static fn ($x) => (float) $x['saldo'], $cuotas)));
        $this->assertSame(1, (int) $this->fila('SELECT COUNT(*) n FROM ctact WHERE tico = 11')['n']);
        $this->assertSame(225.0, (float) $this->fila('SELECT importe FROM imputaciones WHERE ticocr = 11')['importe']);
        $this->assertSame(50.0, (float) $this->fila("SELECT COALESCE(SUM(p_importe), 0) t FROM caja WHERE subdiario_id = ? AND p_fpago <> 'CC'", [$e['id']])['t'], 'el anticipo entra en caja');
        $this->assertSame(3, (int) $this->fila('SELECT COUNT(*) n FROM creditos_cuotas WHERE credito_id = ?', [$credito['id']])['n']);
        $this->assertStringContainsString('Financiación en 3 cuotas', (string) $this->fila("SELECT observaciones FROM estadistica WHERE subdiario_id = ? ORDER BY fe_clave DESC LIMIT 1", [$e['id']])['observaciones']);

        // Cobrar la primera cuota libera el límite
        $antes = $this->cr->limite($this->fila('SELECT * FROM clientes WHERE codigo = 990002'));
        $this->assertSame(150.0, $antes['usado']);
        $cuota1 = (int) $this->fila('SELECT fe_clave FROM ctact WHERE tico = 6 AND cuota = 1')['fe_clave'];
        $cc = new CuentaCorrienteService();
        $rr = $cc->armarRecibo(['cliente' => '990002', 'fecha' => date('d/m/Y'), 'sucursal' => '99', 'imputar' => [$cuota1 => '75'], 'pagos' => [['fpago' => 'EF', 'importe' => '75']]]);
        $this->assertSame([], $rr['errores']);
        $cc->emitirRecibo($rr['recibo'], bin2hex(random_bytes(16)), 0);
        $despues = $this->cr->limite($this->fila('SELECT * FROM clientes WHERE codigo = 990002'));
        $this->assertTrue($despues['usado'] < $antes['usado'] - 1, 'el límite se libera al pagar');
        $ver = $this->cr->ver((int) $credito['id']);
        $this->assertSame('pagada', $ver['cuotas'][0]['estado']);
        $this->assertSame(150.0, (float) $ver['saldo']);
    }

    public function testPresupuestoEnCuotasSinIva(): void
    {
        $plan = $this->plan();
        $r = $this->svc->armar(array_merge($this->pedidoCuotas(['plan' => (string) $plan]), ['tipo' => 'PR', 'autoriza_yo' => '1']), false, $this->supervisorId());
        $this->assertSame([], $r['errores']);
        $this->assertSame(0.0, (float) $r['cbte']['credito_personal']['iva'], 'el presupuesto no lleva IVA en los intereses');
        $e = $this->svc->emitir($r['cbte'], bin2hex(random_bytes(16)), $this->supervisorId());
        $this->assertSame(1, (int) $this->fila('SELECT COUNT(*) n FROM creditos WHERE subdiario_id = ?', [$e['id']])['n']);
    }

    public function testLimiteYAutorizacion(): void
    {
        $plan = $this->plan();
        Db::pdo()->exec('UPDATE clientes SET limite_creditos = 100 WHERE codigo = 990002');
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan]) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertTrue(isset($r['errores']['cuotas']));
        $this->assertStringContainsString('Supera el límite', $r['errores']['cuotas']);
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan, 'excede_ok' => '1']) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertSame([], $r['errores'], 'el administrador lo autoriza');
        $this->svc->emitir($r['cbte'], bin2hex(random_bytes(16)), $this->supervisorId());
        $this->assertSame($this->supervisorId(), (int) $this->fila('SELECT autorizo_excede FROM creditos')['autorizo_excede']);

        // Sin límite propio y con límite por omisión 0, no se otorga
        Db::pdo()->exec('UPDATE clientes SET limite_creditos = NULL WHERE codigo = 990001');
        $r = $this->svc->armar($this->pedido(['forma_pago' => '3', 'cuotas' => ['plan' => (string) $plan]]) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertStringContainsString('no tiene límite', $r['errores']['cuotas'] ?? '');

        // Capacidad de cuota: 30 % de 500 = 150 por mes; ya paga 100 del crédito anterior (200 × 1,5 en 3): entra una de 50, una de 60 no
        CreditosConfig::guardar(['limite_metodo' => 'cuota'], null);
        Db::pdo()->exec('UPDATE clientes SET ingreso_mensual = 500 WHERE codigo = 990002');
        $lim = $this->cr->limite($this->fila('SELECT * FROM clientes WHERE codigo = 990002'));
        $this->assertSame(150.0, $lim['cuota_max']);
        $this->assertSame(100.0, $lim['cuotas_mes']);
        $this->assertSame([], CreditosService::excesos($lim, 10, 50, 50, 'mensual'));
        $this->assertStringContainsString('capacidad de cuota', CreditosService::excesos($lim, 10, 60, 60, 'mensual')[0] ?? '');
        $this->assertSame(1, count(CreditosService::excesos($lim, 10, 100, 25, 'semanal')), 'semanal: 25 × 52 / 12 por mes');
    }

    public function testGaranteYAnticipoMinimo(): void
    {
        $plan = $this->plan(['exige_garante' => '1', 'anticipo_minimo' => '10']);
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan]) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertStringContainsString('pide garante', $r['errores']['cuotas'] ?? '');
        $this->assertStringContainsString('anticipo de al menos', $r['errores']['cuotas'] ?? '');
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan, 'garante' => '990002', 'anticipo' => '30', 'anticipo_fpago' => 'EF']) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertStringContainsString('su propio garante', $r['errores']['cuotas'] ?? '');
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan, 'garante' => '990003', 'anticipo' => '30', 'anticipo_fpago' => 'EF']) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->assertSame([], $r['errores']);
        $this->svc->emitir($r['cbte'], bin2hex(random_bytes(16)), $this->supervisorId());
        $this->assertSame(990003, (int) $this->fila('SELECT cliente FROM creditos_garantes')['cliente']);
        $this->assertSame(1, $this->cr->situacion(990003)['garantias']);
    }

    public function testSinPermisoNoOtorga(): void
    {
        $plan = $this->plan();
        $op = $this->crearUsuario('t_op_cr', 'operador');
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan]) + ['autoriza_yo' => '1'], false, $op);
        $this->assertStringContainsString('No tenés habilitada', $r['errores']['cuotas'] ?? '');
    }

    // ------------------------------------------------------------------ pantallas y permisos

    public function testPantallasPorRol(): void
    {
        $plan = $this->plan();
        $r = $this->svc->armar($this->pedidoCuotas(['plan' => (string) $plan]) + ['autoriza_yo' => '1'], false, $this->supervisorId());
        $this->svc->emitir($r['cbte'], bin2hex(random_bytes(16)), $this->supervisorId());
        $id = (int) $this->fila('SELECT id FROM creditos')['id'];

        $this->loginComo($this->crearUsuario('t_op_cr', 'operador'));
        foreach (['/creditos', '/creditos/simulador', '/creditos/planes', '/creditos/limites', '/creditos/configuracion', '/creditos/' . $id, '/creditos/' . $id . '/contrato'] as $ruta) {
            $this->assertSame(403, $this->get($ruta)->status, "operador sin acceso a {$ruta}");
        }
        $this->assertSame(403, $this->post('/creditos/planes', ['nombre' => 'x'])->status);
        $this->assertSame(403, $this->post('/creditos/configuracion', ['redondeo' => '10'])->status);
        $this->assertSame(403, $this->post('/creditos/limites/990002', ['limite_creditos' => '999999'])->status);

        $this->loginComo($this->crearUsuario('t_adm_cr', 'admin'));
        foreach (['/creditos', '/creditos/planes', '/creditos/planes/nuevo', '/creditos/planes/' . $plan,
            '/creditos/limites/990002', '/creditos/configuracion', '/creditos/' . $id, '/creditos/' . $id . '/contrato', '/creditos/' . $id . '/libreta'] as $ruta) {
            $this->assertSame(200, $this->get($ruta)->status, "admin entra a {$ruta}");
        }
        $this->assertSame(200, $this->get('/creditos', ['estado' => '', 'orden' => 'saldo_desc'])->status);
        $this->assertSame(200, $this->get('/creditos/limites', ['ver' => '', 'orden' => 'limite'])->status);
        $sim = $this->get('/creditos/simulador', ['monto' => '200', 'cliente' => '990002', 'plan' => (string) $plan]);
        $this->assertSame(200, $sim->status);
        $this->assertStringContainsString('3 × $ 100,00', $sim->body);
        $this->assertStringContainsString('T CONSUMIDOR FINAL', $this->get('/creditos')->body);
        $this->assertStringContainsString('Costo financiero total', $this->get('/creditos/' . $id . '/contrato')->body);
        $sim = json_decode($this->get('/creditos/simular', ['plan' => (string) $plan, 'contado' => '200', 'cliente' => '990002'])->body, true);
        $this->assertTrue($sim['ok']);
        $this->assertSame(3, count($sim['cuotas']));
        $this->assertRedirect('/creditos/limites/990002', $this->post('/creditos/limites/990002', ['limite_creditos' => '1.500,50', 'ingreso_mensual' => '']));
        $this->assertSame('1500.50', (string) $this->fila('SELECT limite_creditos FROM clientes WHERE codigo = 990002')['limite_creditos']);
        $this->assertRedirect('/creditos/configuracion', $this->post('/creditos/configuracion', ['redondeo' => '10', 'limite_metodo' => 'ambos', 'cuota_ingreso' => '40']));
        $this->assertSame('10', CreditosConfig::valor('redondeo'));
        $this->assertSame(422, $this->post('/creditos/configuracion', ['cuota_ingreso' => '150'])->status);
    }
}
