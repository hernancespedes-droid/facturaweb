<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Db;
use App\Modules\Caja\CajaService;
use App\Modules\Compras\CentrosService;
use App\Modules\Compras\ComprasListados;
use App\Modules\Compras\ComprasService;
use App\Modules\Compras\GastoRapidoService;
use App\Modules\Compras\ProveedoresService;

/** Gasto rápido (0.83.0, D-214…D-217): sin proveedor, centro del concepto, origen de la plata, gastos fijos, sugerencias, listados y permisos. */
final class GastoRapidoTest extends ComprobantesTestCase
{
    private GastoRapidoService $g;
    private CentrosService $cs;
    private int $admin;
    private int $sueldos;
    private int $alquiler;
    private int $admCentro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $this->g = new GastoRapidoService();
        $this->cs = new CentrosService();
        $this->admin = $this->crearUsuario('t_gasto_admin', 'admin');
        $this->admCentro = $this->cs->guardarCentro(null, 'T Administración', null, true)['id'];
        $this->sueldos = $this->cs->guardarConcepto(null, 'T Sueldos del personal', true, $this->admCentro)['id'];
        $this->alquiler = $this->cs->guardarConcepto(null, 'T Alquiler del local', true)['id'];
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        foreach (['compras', 'compras_iva', 'compras_tributos', 'compras_reparto', 'compras_adjuntos', 'compras_pagos', 'compras_items', 'gastos_fijos'] as $t) {
            $pdo->exec("DELETE FROM {$t}");
        }
        $pdo->exec("DELETE FROM proveedores WHERE razon_social LIKE 'T %'");
        $pdo->exec("DELETE FROM conceptos_gasto WHERE nombre LIKE 'T %'");
        $pdo->exec("DELETE FROM centros_costo WHERE nombre LIKE 'T %'");
    }

    /** @return array<string,mixed> */
    private function datos(array $extra = []): array
    {
        return $extra + ['detalle' => 'sueldo de Franco', 'concepto_id' => (string) $this->sueldos, 'importe' => '450.000,00', 'fecha' => date('d/m/Y'),
            'origen' => 'T', 'a_quien' => 'Franco'];
    }

    /** @return array{ok:bool,id?:int,fijo?:int,error?:string} */
    private function anotar(array $extra = [], bool $repetir = false): array
    {
        $a = $this->g->armar($this->datos($extra));
        $this->assertSame([], $a['errores'], 'sin errores');
        return $this->g->grabar($a['compra'], $this->admin, bin2hex(random_bytes(16)), [], $repetir);
    }

    public function testSinProveedorConElCentroDelConceptoYPagadoDelBanco(): void
    {
        $r = $this->anotar();
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $c = (new ComprasService())->obtener($r['id']);
        $this->assertNull($c['proveedor_id'], 'sin proveedor');
        $this->assertSame(['GS', 'Franco', 'Franco', 'O', 450000.0, 450000.0, 0.0], [$c['tipo'], $c['a_quien'], $c['razon_social'], $c['forma'], (float) $c['total'],
            (float) $c['costo'], (float) $c['saldo']], 'gasto sin comprobante pagado, «a quién» en lugar del proveedor');
        $this->assertSame([$this->admCentro, $this->sueldos, 100.0], [(int) $c['reparto'][0]['centro_id'], (int) $c['reparto'][0]['concepto_id'], (float) $c['reparto'][0]['porcentaje']],
            'el centro sale del concepto (D-215)');
        $this->assertSame('T', $c['pagos'][0]['medio'], 'del banco = transferencia (lo levanta la conciliación)');
        // Mercado Pago y otro medio
        $mp = (new ComprasService())->obtener($this->anotar(['origen' => 'M', 'a_quien' => ''])['id']);
        $this->assertSame(['M', 'Sin proveedor'], [$mp['pagos'][0]['medio'], $mp['razon_social']]);
        // el listado y el análisis lo muestran aunque no tenga proveedor
        $l = (new ComprasService())->listar(['tipo' => 'GS'], 1, 50);
        $this->assertSame(2, $l['total']);
        $this->assertContains('Franco', array_column($l['filas'], 'razon_social'));
        $an = ComprasListados::analisis(['agrupar' => 'proveedor', 'desde' => date('01/m/Y'), 'hasta' => date('t/m/Y')]);
        $this->assertContains('Sin proveedor (gastos rápidos)', array_column($an['filas'], 'nombre'), 'el análisis por proveedor los junta');
    }

    public function testValidaConceptoOrigenEImporte(): void
    {
        $a = $this->g->armar(['detalle' => 'algo', 'importe' => '', 'fecha' => date('d/m/Y')]);
        $this->assertFalse($a['ok']);
        $this->assertSame(['concepto_id', 'origen', 'importe'], array_values(array_intersect(['concepto_id', 'origen', 'importe'], array_keys($a['errores']))));
        $this->assertTrue(isset($this->g->armar($this->datos(['fecha' => date('d/m/Y', strtotime('+3 days'))]))['errores']['fecha']), 'no a futuro');
        $prov = (new ProveedoresService())->guardar(null, ['codigo' => '99301', 'razon_social' => 'T EDENOR SA', 'cuit' => '30655116202', 'iva' => '1'])['id'];
        $r = $this->anotar(['proveedor' => (string) $prov, 'concepto_id' => (string) $this->alquiler, 'a_quien' => '']);
        $c = (new ComprasService())->obtener($r['id']);
        $this->assertSame([$prov, 'T EDENOR SA', $this->cs->general()], [(int) $c['proveedor_id'], $c['razon_social'], (int) $c['reparto'][0]['centro_id']],
            'con proveedor optativo; concepto sin centro → General');
    }

    public function testDeLaCajaSaleDelTurno(): void
    {
        $a = $this->g->armar($this->datos(['origen' => 'E', 'importe' => '1.500']));
        $this->assertStringContainsString('turno', $this->g->grabar($a['compra'], $this->admin, null)['error'], 'sin turno no sale de la caja');
        $caja = new CajaService();
        $t = $caja->abrir($this->admin, '5.000')['id'];
        $r = $this->g->grabar($a['compra'], $this->admin, null);
        $this->assertTrue($r['ok']);
        $this->assertSame([1500.0, 3500.0], [$caja->resumenTurno($t)['egresos'], $caja->resumenTurno($t)['esperado']], 'egreso del turno');
        $motivo = (string) Db::pdo()->query('SELECT motivo FROM caja_movimientos ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertSame('Pago de T Sueldos del personal · Franco · sueldo de Franco', $motivo, 'la caja dice qué fue y a quién');
        $this->assertTrue((new ComprasService())->anular($r['id'], $this->admin, 'error')['ok'], 'se anula como cualquier compra');
        $this->assertSame(3500.0 + 1500.0, $caja->resumenTurno($t)['esperado'], 'la anulación devuelve a la caja');
    }

    public function testGastoFijoSeSugiereHastaQueSeCargueEnElMes(): void
    {
        $r = $this->anotar([], true);
        $this->assertTrue(($r['fijo'] ?? 0) > 0, 'queda como gasto fijo');
        $this->assertSame([], $this->g->pendientes(date('Y-m')), 'este mes ya está cargado');
        $sig = date('Y-m', strtotime(date('Y-m-01') . ' +1 month'));
        $p = $this->g->pendientes($sig);
        $this->assertSame([1, 'Franco', 450000.0, 'T'], [count($p), $p[0]['a_quien'], (float) $p[0]['importe'], $p[0]['origen']], 'el mes que viene se sugiere');
        // repetir el mismo no duplica el fijo
        $r2 = $this->anotar(['importe' => '460.000'], true);
        $this->assertSame($r['fijo'], $r2['fijo']);
        $this->assertSame('1', (string) Db::pdo()->query('SELECT COUNT(*) FROM gastos_fijos')->fetchColumn());
        // cargarlo desde el fijo actualiza el importe que se propone
        $r3 = $this->anotar(['gasto_fijo_id' => (string) $r['fijo'], 'importe' => '470.000']);
        $this->assertSame(470000.0, (float) $this->g->fijo($r['fijo'])['importe']);
        $this->assertSame((string) $r['fijo'], (string) Db::pdo()->query('SELECT gasto_fijo_id FROM compras WHERE id = ' . (int) $r3['id'])->fetchColumn());
        // anulado el del mes, vuelve a sugerirse
        foreach ([$r['id'], $r2['id'], $r3['id']] as $id) {
            (new ComprasService())->anular($id, $this->admin, 'prueba');
        }
        $this->assertCount(1, $this->g->pendientes(date('Y-m')), 'anulado, falta otra vez');
        $this->assertTrue($this->g->dejarDeRepetir($r['fijo']));
        $this->assertSame([], $this->g->pendientes($sig), 'dejó de repetirse');
        $this->assertSame([], $this->g->fijos());
    }

    public function testSugerenciasPorPalabrasYRecordados(): void
    {
        $conceptos = $this->cs->conceptos(true);
        $nombre = static fn (?int $id) => $id === null ? '' : (string) $conceptos[$id]['nombre'];
        $this->assertStringContainsString('Sueldos', $nombre(GastoRapidoService::conceptoPara('Aguinaldo de Juana', $conceptos)));
        $this->assertStringContainsString('Alquiler', $nombre(GastoRapidoService::conceptoPara('expensas', $conceptos)));
        $servicios = (int) Db::pdo()->query("SELECT id FROM conceptos_gasto WHERE nombre LIKE 'Servicios%'")->fetchColumn();
        if ($servicios > 0) {
            $this->assertSame($servicios, GastoRapidoService::conceptoPara('la LUZ de Edesur', $conceptos), 'sin tildes ni mayúsculas');
        }
        $this->assertNull(GastoRapidoService::conceptoPara('zzz', $conceptos));
        $this->anotar();
        $this->anotar(['importe' => '480.000']);
        $rec = $this->g->recordados();
        $this->assertSame([1, 'Franco', 480000.0, 'T'], [count($rec), $rec[0]['quien'], $rec[0]['importe'], $rec[0]['origen']], 'uno por a quién + concepto, el último');
    }

    public function testPantallasYPermisos(): void
    {
        $id = $this->anotar([], true)['id'];
        $this->loginComo($this->admin);
        $r = $this->get('/compras/gasto');
        $this->assertSame(200, $r->status);
        foreach (['¿Qué pagaste?', '¿De dónde salió la plata?', 'Gastos que se repiten', 'T Sueldos del personal', 'gasto-rapido.js'] as $t) {
            $this->assertStringContainsString($t, $r->body);
        }
        $this->assertSame(200, $this->get('/compras/ver/' . $id)->status, 'la ficha sin proveedor');
        $this->assertStringContainsString('Franco', $this->get('/compras/lista', ['tipo' => 'GS'])->body);
        // por la pantalla
        $r = $this->post('/compras/gasto', $this->datos(['concepto_id' => (string) $this->alquiler, 'a_quien' => 'Don Pepe', 'detalle' => 'alquiler', 'operacion' => bin2hex(random_bytes(16))]));
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('1', (string) Db::pdo()->query("SELECT COUNT(*) FROM compras WHERE a_quien = 'Don Pepe' AND proveedor_id IS NULL")->fetchColumn());
        $r = $this->post('/compras/gasto', ['importe' => '', 'operacion' => bin2hex(random_bytes(16))]);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('¿Cuánto pagaste?', $r->body);
        // sin compras.cargar no entra
        $oper = $this->crearUsuario('t_gasto_oper', 'operador');
        $this->loginComo($oper);
        $this->assertSame(403, $this->get('/compras/gasto')->status);
        $this->assertSame(403, $this->post('/compras/gasto', $this->datos())->status);
        $this->assertSame(403, $this->post('/compras/gasto/dejar', ['id' => '1'])->status);
    }
}
