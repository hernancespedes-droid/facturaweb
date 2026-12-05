<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Core\Ia;
use App\Core\Session;
use App\Modules\Conciliacion\ConciliacionService;
use App\Modules\Conciliacion\Emparejador;
use App\Modules\Conciliacion\LectorExtracto;

/** Conciliar el extracto del banco (0.81.0, módulo conciliacion_banco, D-200…D-206). */
final class ConciliacionTest extends ComprobantesTestCase
{
    private int $admin;
    private ConciliacionService $con;
    private int $cuenta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $this->admin = $this->crearUsuario('t_conc_admin', 'admin');
        Config::set('ia', ['modo' => 'simulado', 'clave' => '', 'modelo' => '']);
        $pdo = Db::pdo();
        $pdo->exec("INSERT IGNORE INTO forma_de_pagos (codigo, descripcion, tipo) VALUES ('TR', 'TRANSFERENCIA', 10)");
        $pdo->exec("INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, cuit, forma_pago, vendedor) VALUES
            (990010, 'EJEMPLO CONCILIACION SA', 'CALLE 1', 'CABA', 1, 30712345671, 2, NULL),
            (990011, 'GOMEZ MARIA', 'CALLE 2', 'CABA', 3, NULL, 2, NULL)");
        $this->con = new ConciliacionService();
        $this->cuenta = (int) $this->con->guardarCuenta(null, ['nombre' => 'T Banco prueba', 'banco' => 'Ejemplo', 'formas' => ['TR']])['id'];
    }

    protected function tearDown(): void
    {
        try {
            $this->limpiar();
        } finally {
            Ia::$transporte = null;
            LectorExtracto::$transporte = null;
            Session::forget('conciliacion_archivo');
            parent::tearDown();
        }
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        foreach (['conciliaciones_vinculos', 'conciliaciones_movs', 'conciliaciones', 'bancos_cuentas', 'conciliacion_alias'] as $t) {
            $pdo->exec("DELETE FROM `{$t}`");
        }
        $pdo->exec("DELETE FROM ordenes_pago_medios WHERE orden_id IN (SELECT id FROM ordenes_pago WHERE numero >= 990000)");
        $pdo->exec('DELETE FROM ordenes_pago WHERE numero >= 990000');
        $pdo->exec("DELETE FROM proveedores WHERE codigo = 990050");
    }

    private function cobro(string $fecha, float $importe, int $cliente, string $forma = 'TR', int $numero = 1): int
    {
        Db::pdo()->prepare("INSERT INTO caja (fecha, tipo, letra, sucursal, prefijo, comprobante, cliente, p_fpago, p_importe) VALUES (?, 'FC', 'A', 99, 9, ?, ?, ?, ?)")
            ->execute([$fecha, $numero, $cliente, $forma, $importe]);
        return (int) Db::pdo()->lastInsertId();
    }

    private function dias(int $n): string
    {
        return date('Y-m-d', strtotime("-{$n} days"));
    }

    /** El extracto simulado (el PDF «leído» con la IA en modo simulado). */
    private function subirPdf(): int
    {
        $l = LectorExtracto::pdf('%PDF-1.4 falso', 'extracto.pdf');
        $n = LectorExtracto::normalizar($l['movimientos'], $l['saldo_inicial'], $l['saldo_final']);
        $this->assertTrue($n['saldo_ok'], 'el ejemplo cierra: ' . implode(' ', $n['notas']));
        return (int) $this->con->grabarExtracto($this->cuenta, $n, 'extracto.pdf', 'pdf', true, $this->admin)['id'];
    }

    public function testNumerosYFechasDeLosBancos(): void
    {
        $this->assertSame(1234.56, LectorExtracto::numero('1.234,56'));
        $this->assertSame(-1234.56, LectorExtracto::numero('-1.234,56'));
        $this->assertSame(-1234.56, LectorExtracto::numero('(1.234,56)'));
        $this->assertSame(-50.0, LectorExtracto::numero('50,00-'));
        $this->assertSame(1234.56, LectorExtracto::numero('$ 1,234.56'));
        $this->assertSame(1234.0, LectorExtracto::numero('1.234'));
        $this->assertSame(12.5, LectorExtracto::numero('12.5'));
        $this->assertNull(LectorExtracto::numero(''));
        $this->assertNull(LectorExtracto::numero('abc'));
        $this->assertSame('2026-11-03', LectorExtracto::fecha('03/11/2026'));
        $this->assertSame('2026-11-03', LectorExtracto::fecha('3/11/26'));
        $this->assertSame('2026-11-03', LectorExtracto::fecha('2026-11-03 10:20'));
        $this->assertNull(LectorExtracto::fecha('31/02/2026'));
        $this->assertNull(LectorExtracto::fecha('Saldo anterior'));
    }

    public function testCsvDelBancoConTitulosAbajoYDelMasNuevoAlMasViejo(): void
    {
        $csv = "Banco Ejemplo;;;;\nCuenta corriente en pesos 123-4;;;;\n;;;;\nFecha;Descripción;Comprobante;Débito;Crédito;Saldo\n"
            . "05/11/2026;COMISION MANTENIMIENTO;;5.000,00;;145.200,00\n"
            . "04/11/2026;TRANSFERENCIA RECIBIDA CUIT 30-71234567-1;0001;;25.200,00;150.200,00\n"
            . "02/11/2026;PAGO PROVEEDOR;0002;10.000,00;;125.000,00\n";
        $f = tempnam(sys_get_temp_dir(), 'tc');
        file_put_contents($f, $csv);
        try {
            $r = LectorExtracto::planilla($f, 'extracto.csv');
        } finally {
            unlink($f);
        }
        $this->assertTrue($r['ok']);
        $col = $r['modelo']['columnas'];
        ksort($col);
        $this->assertSame(['credito' => 4, 'debito' => 3, 'descripcion' => [1], 'fecha' => 0, 'referencia' => 2, 'saldo' => 5], $col, 'columnas reconocidas');
        $n = LectorExtracto::normalizar($r['movimientos']);
        $this->assertSame('2026-11-02', $n['desde'], 'se ordena del más viejo al más nuevo');
        $this->assertSame([-10000.0, 25200.0, -5000.0], array_map(static fn ($m) => $m['importe'], $n['movimientos']));
        $this->assertSame(135000.0, $n['saldo_inicial']);
        $this->assertSame(145200.0, $n['saldo_final']);
        $this->assertTrue($n['saldo_ok']);
        // falta un renglón: el control lo avisa
        $roto = $n['movimientos'];
        unset($roto[1]);
        $x = LectorExtracto::normalizar(array_values($roto));
        $this->assertFalse($x['saldo_ok']);
        $this->assertStringContainsString('no cierra en el renglón 2', implode(' ', $x['notas']));
    }

    public function testTitulosRarosSeEligenAMano(): void
    {
        $csv = "Dia,Texto,Plata\n01/11/2026,DEPOSITO,1000\n02/11/2026,EXTRACCION,-300\n";
        $f = tempnam(sys_get_temp_dir(), 'tc');
        file_put_contents($f, $csv);
        try {
            $this->assertFalse(LectorExtracto::planilla($f, 'x.csv')['ok'], '«Plata» no se reconoce: lo elige el usuario');
            $r = LectorExtracto::planilla($f, 'x.csv', ['fila' => 0, 'columnas' => ['fecha' => 0, 'descripcion' => [1], 'importe' => 2]]);
        } finally {
            unlink($f);
        }
        $this->assertTrue($r['ok']);
        $this->assertSame([1000.0, -300.0], array_map(static fn ($m) => $m['importe'], $r['movimientos']));
    }

    public function testGastosDelBancoCuitYClave(): void
    {
        $this->assertSame('comision', Emparejador::categoria('COMISION MANTENIMIENTO CUENTA'));
        $this->assertSame('impuesto_cheque', Emparejador::categoria('IMP. LEY 25.413 DEB 0,6%'));
        $this->assertSame('impuesto_cheque', Emparejador::categoria('IMPUESTO DEBITOS Y CREDITOS'));
        $this->assertSame('iva', Emparejador::categoria('IVA TASA GENERAL'));
        $this->assertSame('percepcion', Emparejador::categoria('PERCEPCION IVA RG 2408'));
        $this->assertSame('percepcion', Emparejador::categoria('SIRCREB IIBB'));
        $this->assertSame('', Emparejador::categoria('TRANSFERENCIA RECIBIDA DE GOMEZ MARIA'));
        $this->assertSame('', Emparejador::categoria('DEPOSITO DE CHEQUE 123'));
        $this->assertSame('30712345671', Emparejador::cuit('TRANSF CUIT 30-71234567-1 EJEMPLO'));
        $this->assertSame('', Emparejador::cuit('TRANSF CUIT 30-71234567-2 (mal el dígito)'));
        $this->assertSame(Emparejador::clave('COMISION MANT 11/2026 CTA 1234'), Emparejador::clave('COMISION MANT 12/2026 CTA 1234'), 'sin números: sirve el mes que viene');
    }

    public function testEmparejaPorImporteFechaYCuit(): void
    {
        $movs = [1 => ['fecha' => '2026-11-10', 'importe' => 5000.0, 'descripcion' => 'TRANSF DE PEREZ JUAN', 'cuit' => ''],
                 2 => ['fecha' => '2026-11-12', 'importe' => 5000.0, 'descripcion' => 'TRANSF CUIT 30712345671', 'cuit' => '30712345671']];
        $cands = ['caja:1' => ['fecha' => '2026-11-09', 'importe' => 5000.0, 'cuit' => '30712345671', 'nombre' => 'EJEMPLO SA'],
                  'caja:2' => ['fecha' => '2026-11-09', 'importe' => 5000.0, 'cuit' => '20111111112', 'nombre' => 'PEREZ JUAN'],
                  'caja:3' => ['fecha' => '2026-11-09', 'importe' => 4999.0, 'cuit' => '', 'nombre' => ''],
                  'op:4' => ['fecha' => '2026-11-10', 'importe' => -5000.0, 'cuit' => '', 'nombre' => '']];
        $a = Emparejador::asignar($movs, $cands);
        $this->assertSame('caja:1', $a[2]['clave'], 'por el CUIT');
        $this->assertSame('caja:2', $a[1]['clave'], 'por el nombre, y cada movimiento se usa una vez');
        $this->assertTrue($a[2]['segura']);
        $this->assertSame(0.0, Emparejador::puntaje($movs[1], ['fecha' => '2026-10-01', 'importe' => 5000.0]), 'muy lejos en el tiempo');
        // dos iguales sin nada que los distinga: no es segura
        $b = Emparejador::asignar([1 => ['fecha' => '2026-11-10', 'importe' => 700.0, 'descripcion' => 'DEPOSITO', 'cuit' => '']],
            ['caja:8' => ['fecha' => '2026-11-09', 'importe' => 700.0], 'caja:9' => ['fecha' => '2026-11-09', 'importe' => 700.0]]);
        $this->assertFalse($b[1]['segura']);
    }

    public function testConciliaElExtractoDeEjemplo(): void
    {
        $c1 = $this->cobro($this->dias(7), 12100.00, 990010, 'TR', 11);   // coincide por importe y CUIT
        $c2 = $this->cobro($this->dias(5), 66000.00, 990011, 'TR', 12);   // coincide por importe y nombre
        $this->cobro($this->dias(5), 66000.00, 990001, 'EF', 13);         // efectivo: no pasa por el banco
        $this->cobro($this->dias(3), 777.00, 990001, 'TR', 14);           // en el sistema y no en el banco
        $id = $this->subirPdf();
        $p = $this->con->propuestas($id);
        $movs = array_values($this->con->renglones($id));
        $this->assertCount(6, $movs);
        $porDesc = [];
        foreach ($movs as $m) {
            $porDesc[(string) $m['descripcion']] = (int) $m['id'];
        }
        $this->assertSame(['caja:' . $c1], $p[$porDesc['TRANSFERENCIA RECIBIDA CUIT 30712345671 EJEMPLO CONCILIACION SA']]['claves'] ?? null, implode(' | ', array_keys($porDesc)));
        $this->assertSame(['caja:' . $c2], $p[$porDesc['TRANSF. INMEDIATA RECIBIDA DE GOMEZ MARIA']]['claves'] ?? null);
        $this->assertSame('comision', $p[$porDesc['COMISION MANTENIMIENTO CUENTA']]['categoria']);
        $this->assertSame('iva', $p[$porDesc['IVA TASA GENERAL']]['categoria']);
        $this->assertSame('impuesto_cheque', $p[$porDesc['IMP. LEY 25.413 DEB 0,6%']]['categoria']);

        $n = $this->con->confirmarSeguras($id, $this->admin);
        $this->assertSame(['conciliados' => 2, 'gastos' => 3], $n);
        $r = $this->con->resumen($id);
        $this->assertSame(1, $r['por_estado']['P']['cantidad'], 'queda la transferencia desconocida');
        $this->assertSame(-6086.30, round(array_sum($r['gastos']), 2));
        $this->assertSame(['caja:' . $this->cobroId(14)], array_column($r['sin_banco'], 'clave'), 'el cobro de 777 no apareció en el banco');

        // un movimiento del sistema se concilia una sola vez
        $pend = array_values(array_filter($this->con->renglones($id), static fn ($m) => $m['estado'] === 'P'))[0];
        $x = $this->con->conciliar((int) $pend['id'], ['caja:' . $c1], $this->admin);
        $this->assertFalse($x['ok']);
        // la suma tiene que dar
        $this->assertStringContainsString('suma', (string) $this->con->conciliar((int) $pend['id'], ['caja:' . $this->cobroId(14)], $this->admin)['error']);
        // deshacer y volver a conciliar
        $this->assertTrue($this->con->deshacer($porDesc['TRANSFERENCIA RECIBIDA CUIT 30712345671 EJEMPLO CONCILIACION SA']));
        $this->assertTrue($this->con->conciliar($porDesc['TRANSFERENCIA RECIBIDA CUIT 30712345671 EJEMPLO CONCILIACION SA'], ['caja:' . $c1], $this->admin)['ok']);
    }

    private function cobroId(int $numero): int
    {
        return (int) Db::pdo()->query("SELECT fe_clave FROM caja WHERE sucursal = 99 AND comprobante = {$numero}")->fetchColumn();
    }

    public function testRecuerdaLoMarcadoYNoRepiteRenglones(): void
    {
        $id = $this->subirPdf();
        $desconocida = array_values(array_filter($this->con->renglones($id), static fn ($m) => str_contains((string) $m['descripcion'], 'DESCONOCIDO')))[0];
        $this->assertTrue($this->con->marcar((int) $desconocida['id'], 'ignorar', $this->admin, 'devolución')['ok']);
        $this->assertFalse($this->con->marcar((int) $desconocida['id'], 'comision', $this->admin)['ok'], 'ya marcado');
        // el mismo extracto otra vez: nada nuevo
        $l = LectorExtracto::pdf('%PDF-1.4', 'extracto.pdf');
        $g = $this->con->grabarExtracto($this->cuenta, LectorExtracto::normalizar($l['movimientos']), 'otra vez.pdf', 'pdf', true, $this->admin);
        $this->assertFalse($g['ok'], 'todo repetido: no se crea otro extracto');
        $this->assertStringContainsString('ya estaban cargados', (string) $g['error']);
        $l['movimientos'][] = ['fecha' => date('Y-m-d'), 'descripcion' => 'UNO NUEVO', 'referencia' => '', 'importe' => 1.0, 'saldo' => null];
        $g = $this->con->grabarExtracto($this->cuenta, LectorExtracto::normalizar($l['movimientos']), 'con uno más.pdf', 'pdf', true, $this->admin);
        $this->assertSame([1, 6], [$g['nuevos'], $g['repetidos']]);
        // el mes que viene, la misma descripción se propone como la vez anterior
        $n = LectorExtracto::normalizar([['fecha' => date('Y-m-d'), 'descripcion' => 'TRANSFERENCIA RECIBIDA DE DESCONOCIDO SRL', 'referencia' => '999', 'importe' => 10.0, 'saldo' => null]]);
        $id2 = (int) $this->con->grabarExtracto($this->cuenta, $n, 'mes.csv', 'csv', false, $this->admin)['id'];
        $p = array_values($this->con->propuestas($id2))[0];
        $this->assertSame('ignorar', $p['tipo']);
        // un cliente por CUIT sin cobro cargado: se propone hacerle el recibo
        $n = LectorExtracto::normalizar([['fecha' => date('Y-m-d'), 'descripcion' => 'TRANSF CUIT 30712345671', 'referencia' => '', 'importe' => 3333.0, 'saldo' => null]]);
        $id3 = (int) $this->con->grabarExtracto($this->cuenta, $n, 'mes2.csv', 'csv', false, $this->admin)['id'];
        $p = array_values($this->con->propuestas($id3))[0];
        $this->assertSame(['recibo', 990010], [$p['tipo'], $p['cliente']['codigo']]);
    }

    public function testPagosAProveedoresYVariosCobrosJuntos(): void
    {
        $pdo = Db::pdo();
        $pdo->exec("INSERT INTO proveedores (codigo, razon_social, cuit, creado_en) VALUES (990050, 'T PROVEEDOR SA', '30708805587', NOW())");
        $prov = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO ordenes_pago (numero, proveedor_id, fecha, pagado, estado, creado_en) VALUES (990001, ?, ?, 8000, 'V', NOW())")->execute([$prov, $this->dias(3)]);
        $op = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO ordenes_pago_medios (orden_id, medio, importe) VALUES (?, 'T', 8000)")->execute([$op]);
        $medio = (int) $pdo->lastInsertId();
        $a = $this->cobro($this->dias(4), 1000.0, 990001, 'TR', 21);
        $b = $this->cobro($this->dias(4), 2500.5, 990001, 'TR', 22);
        $n = LectorExtracto::normalizar([
            ['fecha' => $this->dias(2), 'descripcion' => 'TRANSFERENCIA A T PROVEEDOR SA', 'referencia' => '', 'importe' => -8000.0, 'saldo' => null],
            ['fecha' => $this->dias(2), 'descripcion' => 'ACREDITACION VARIAS', 'referencia' => '', 'importe' => 3500.5, 'saldo' => null],
        ]);
        $id = (int) $this->con->grabarExtracto($this->cuenta, $n, 'x.csv', 'csv', false, $this->admin)['id'];
        $movs = array_values($this->con->renglones($id));
        $p = $this->con->propuestas($id);
        $this->assertSame(['op:' . $medio], $p[(int) $movs[0]['id']]['claves'], 'la orden de pago por transferencia');
        $this->assertCount(2, $this->con->paraElegir((int) $movs[1]['id']), 'para elegir a mano están los cobros que entran');
        $this->assertTrue($this->con->conciliar((int) $movs[1]['id'], ['caja:' . $a, 'caja:' . $b], $this->admin)['ok'], 'dos cobros que el banco acreditó juntos');
    }

    public function testPantallasPermisosYModulo(): void
    {
        $this->loginComo($this->admin);
        $this->assertSame(200, $this->get('/conciliacion')->status);
        $id = $this->subirPdf();
        $res = $this->get('/conciliacion/' . $id);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Confirmar las', $res->body);
        $this->assertSame(302, $this->post('/conciliacion/' . $id . '/seguras')->status);
        $this->assertSame(200, $this->get('/conciliacion/' . $id, ['ver' => 'todos'])->status);
        $m = array_values($this->con->renglones($id))[0];
        $this->assertSame(200, $this->get('/conciliacion/renglon/' . $m['id'] . '/elegir')->status);
        // subir un CSV por HTTP no es posible acá (sin archivo real): la lectura está probada arriba
        $op = $this->crearUsuario('t_conc_op', 'operador');
        $this->loginComo($op);
        $this->assertSame(403, $this->get('/conciliacion')->status, 'el operador no concilia');
        $this->assertSame(403, $this->post('/conciliacion/' . $id . '/eliminar')->status);
        $this->loginComo($this->admin);
        Config::set('instancia', ['host' => 'cliente.test', 'dir' => sys_get_temp_dir()]);
        Config::set('modulos', []);
        $this->assertSame(404, $this->get('/conciliacion')->status, 'apagado por omisión en los clientes');
        Config::set('modulos', ['conciliacion_banco' => true]);
        $this->assertSame(200, $this->get('/conciliacion')->status);
        $this->assertSame(302, $this->post('/conciliacion/' . $id . '/eliminar')->status);
        $this->assertNull($this->con->extracto($id));
    }

    public function testSinIaElPdfNoSeLee(): void
    {
        Config::set('ia', ['modo' => 'apagado']);
        try {
            LectorExtracto::pdf('%PDF', 'x.pdf');
            $this->fail('sin IA');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Excel o CSV', $e->getMessage());
        }
    }
}
