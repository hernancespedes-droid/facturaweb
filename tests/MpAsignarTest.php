<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Modules\Configuracion\Configuracion;
use App\Core\Ia;
use App\Modules\MercadoPago\Asignador;
use App\Modules\MercadoPago\AsignadorIa;
use App\Modules\MercadoPago\AsignarService;
use App\Modules\MercadoPago\IngresosService;
use App\Modules\MercadoPago\MercadoPago;

/**
 * Cobros de Mercado Pago sin asignar (0.85.0, D-219…D-223): un tercero transfiere a la cuenta de Mercado Pago para saldar la deuda de un cliente;
 * la bandeja propone el cliente (memoria de pagadores, montos, nombre y CUIT) y al confirmar se emite el recibo y baja la deuda.
 */
final class MpAsignarTest extends ComprobantesTestCase
{
    private const JUAN = 990010;
    private const ANA = 990011;
    private AsignarService $asig;
    private IngresosService $ing;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('mp', ['modo' => 'simulado']);
        $this->limpiar();
        Db::pdo()->exec("INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, cuit, forma_pago, vendedor) VALUES
            (990010, 'JUAN MERCERIA', 'CALLE 10', 'MORENO', 3, NULL, 2, NULL),
            (990011, 'ANA TEXTIL SRL', 'CALLE 11', 'MORENO', 7, 27222222223, 2, NULL)");
        $this->asig = new AsignarService();
        $this->ing = new IngresosService();
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        Config::set('mp', ['modo' => 'apagado']);
        Config::set('ia', []);
        AsignadorIa::$transporte = null;
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        foreach (['mp_ingresos', 'mp_ingresos_vistos', 'mp_cobros', 'mp_asignaciones', 'mp_pagadores', 'mp_ia_propuestas'] as $t) {
            $pdo->exec("DELETE FROM {$t}");
        }
        $pdo->exec("DELETE FROM ia_consumos WHERE uso = 'mp_asignar'");
        $pdo->exec("UPDATE configuracion SET valor = '0' WHERE clave = 'mercadopago.asignar_solo'");
        Configuracion::reset();
    }

    /** Factura B a cuenta corriente por $importe (precio final). @return int ctact.fe_clave */
    private function factura(int $cliente, float $importe): int
    {
        $fc = $this->emitir($this->pedido(['cliente' => (string) $cliente,
            'items' => [['articulo' => '', 'descripcion' => 'Mercadería', 'cantidad' => '1', 'precio' => number_format($importe, 2, ',', ''), 'alicuota' => '21']]]));
        return (int) $this->fila('SELECT fe_clave FROM ctact WHERE subdiario_id = ?', [$fc['id']])['fe_clave'];
    }

    private function transferencia(float $monto, string $pagador, string $concepto = '', string $doc = ''): int
    {
        $id = $this->ing->simular($monto, $pagador, $concepto, '', $doc, 'bank_transfer');
        $this->assertNotNull($id, 'se registra el ingreso simulado');
        return (int) $id;
    }

    /** @return array<string,mixed> la fila de la bandeja de ese ingreso */
    private function enBandeja(int $id): array
    {
        foreach ((new AsignarService())->bandeja() as $x) {
            if ((int) $x['id'] === $id) {
                return $x;
            }
        }
        return [];
    }

    private function saldo(int $ctact): float
    {
        return (float) $this->fila('SELECT saldo FROM ctact WHERE fe_clave = ?', [$ctact])['saldo'];
    }

    // ---------------------------------------------------------------- lógica pura

    public function testLaConfianzaSaleDeLaMemoriaDelMontoYDelDocumento(): void
    {
        $clientes = [
            1 => ['codigo' => 1, 'razon_social' => 'JUAN MERCERIA', 'cuit' => '', 'facturas' => [['id' => 10, 'saldo' => 30000, 'fecha' => '2026-12-01'], ['id' => 11, 'saldo' => 70000, 'fecha' => '2026-12-02']]],
            2 => ['codigo' => 2, 'razon_social' => 'ANA TEXTIL SRL', 'cuit' => '27222222223', 'facturas' => [['id' => 20, 'saldo' => 45500, 'fecha' => '2026-12-01']]],
            3 => ['codigo' => 3, 'razon_social' => 'LUCAS MODAS', 'cuit' => '', 'facturas' => [['id' => 30, 'saldo' => 12000, 'fecha' => '2026-12-01']]],
        ];
        // monto que cierra justo en un solo cliente: media, cancela esa factura
        $p = Asignador::proponer(['monto' => 30000, 'pagador' => 'Pedro Gómez', 'descripcion' => 'cuenta Juan'], [], $clientes);
        $this->assertSame([1, Asignador::MEDIA, [10 => 30000.0], 0.0], [$p['cliente'], $p['confianza'], $p['imputar'], $p['anticipo']]);
        // el mismo pagador ya pagó por Juan y el monto cierra la otra factura: alta
        $p = Asignador::proponer(['monto' => 70000, 'pagador' => 'Pedro Gómez'], [1 => 1], $clientes);
        $this->assertSame([1, Asignador::ALTA, [11 => 70000.0]], [$p['cliente'], $p['confianza'], $p['imputar']]);
        // el CUIT del pagador es el del cliente: alta aunque el monto no cierre (a cuenta, por antigüedad)
        $p = Asignador::proponer(['monto' => 1000, 'pagador' => 'Ana', 'pagador_doc' => 'CUIT 27-22222222-3'], [], $clientes);
        $this->assertSame([2, Asignador::ALTA, [20 => 1000.0]], [$p['cliente'], $p['confianza'], $p['imputar']]);
        // el DNI está dentro del CUIT
        $p = Asignador::proponer(['monto' => 1000, 'pagador' => 'X', 'pagador_doc' => 'DNI 22222222'], [], $clientes);
        $this->assertSame(2, $p['cliente']);
        // nada coincide: baja, sin cliente, con candidatos que deben más que el monto
        $p = Asignador::proponer(['monto' => 8000, 'pagador' => 'Carlos Díaz'], [], $clientes);
        $this->assertSame([null, Asignador::BAJA, 8000.0], [$p['cliente'], $p['confianza'], $p['anticipo']]);
        $this->assertCount(3, $p['candidatos']);
    }

    public function testCombinacionesYReparto(): void
    {
        $f = [['id' => 1, 'saldo' => 100, 'fecha' => '2026-01-01'], ['id' => 2, 'saldo' => 250.5, 'fecha' => '2026-01-02'], ['id' => 3, 'saldo' => 40, 'fecha' => '2026-01-03'],
            ['id' => 4, 'saldo' => 60, 'fecha' => '2026-01-04']];
        $this->assertSame([1 => 10000, 3 => 4000], Asignador::combinacion($f, 14000));
        $this->assertSame([1 => 10000, 3 => 4000, 4 => 6000], Asignador::combinacion($f, 20000), "tres facturas");
        $this->assertNull(Asignador::combinacion($f, 12345));
        $this->assertSame([1 => 10000, 2 => 5000], Asignador::porAntiguedad($f, 15000));
        $this->assertSame('D:20123456789', Asignador::clavePagador('Pedro', 'CUIT 20-12345678-9'));
        $this->assertSame('N:pedro gomez', Asignador::clavePagador('Pedro Gómez', ''));
        $this->assertSame('', Asignador::clavePagador('', ''));
        $c = ['codigo' => 1, 'razon_social' => 'JUAN', 'facturas' => $f];
        $p = Asignador::proponer(['monto' => 140], [], [1 => $c]);
        $this->assertSame([1 => 100.0, 3 => 40.0], $p['imputar'], 'la combinación más vieja que suma justo');
    }

    // ---------------------------------------------------------------- servicio

    public function testConfirmarEmiteElReciboBajaLaDeudaYAprendeAlPagador(): void
    {
        $f1 = $this->factura(self::JUAN, 30000);
        $f2 = $this->factura(self::JUAN, 70000);
        $this->factura(self::ANA, 45500);
        $id = $this->transferencia(30000, 'Pedro Gómez', 'cuenta Juan', 'CUIT 20-12345678-9');
        $x = $this->enBandeja($id);
        $this->assertSame([self::JUAN, Asignador::MEDIA], [$x['propuesta']['cliente'], $x['propuesta']['confianza']]);

        $r = $this->asig->confirmar($id, self::JUAN, null, 0, Asignador::MEDIA);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame([0.0, 70000.0], [$this->saldo($f1), $this->saldo($f2)]);
        $rc = $this->fila('SELECT * FROM cobra WHERE id = ?', [$r['recibo_id']]);
        $this->assertSame([self::JUAN, '30000.00'], [(int) $rc['cliente'], (string) $rc['neto']]);
        $this->assertStringContainsString('pagó Pedro Gómez', (string) $rc['observaciones']);
        $caja = $this->fila('SELECT p_fpago, p_importe FROM caja WHERE cobra_id = ?', [$r['recibo_id']]);
        $this->assertSame(['MP', '30000.00'], [$caja['p_fpago'], (string) $caja['p_importe']], 'entra a la caja como Mercado Pago');
        $this->assertSame([], $this->enBandeja($id), 'sale de la bandeja');
        $this->assertSame([self::JUAN => 1], $this->asig->memoria('Pedro Gómez', 'CUIT 20-12345678-9'));

        // la segunda vez ya sabe que Pedro paga por Juan: confianza alta y cierra la otra factura
        $id2 = $this->transferencia(70000, 'Pedro Gómez', '', 'CUIT 20-12345678-9');
        $p = $this->enBandeja($id2)['propuesta'];
        $this->assertSame([self::JUAN, Asignador::ALTA, [$f2 => 70000.0]], [$p['cliente'], $p['confianza'], $p['imputar']]);

        // confirmar dos veces el mismo no emite dos recibos
        $this->assertTrue($this->asig->confirmar($id2, self::JUAN, null, 0)['ok']);
        $otra = $this->asig->confirmar($id2, self::JUAN, null, 0);
        $this->assertFalse($otra['ok']);
        $this->assertSame(2, (int) Db::pdo()->query('SELECT COUNT(*) FROM cobra')->fetchColumn());
    }

    public function testLoQueSobraQuedaACuentaYNoSeCancelaMasDeLoQueEntro(): void
    {
        $f1 = $this->factura(self::JUAN, 30000);
        $id = $this->transferencia(35000, 'Pedro Gómez');
        $mal = $this->asig->confirmar($id, self::JUAN, [$f1 => '40000'], 0);
        $this->assertFalse($mal['ok']);
        $r = $this->asig->confirmar($id, self::JUAN, null, 0);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(0.0, $this->saldo($f1));
        $rc = $this->fila("SELECT saldo FROM ctact WHERE cobra_id = ? AND tipo = 'RC'", [$r['recibo_id']]);
        $this->assertSame('5000.00', (string) $rc['saldo'], 'los 5.000 de más quedan como anticipo del cliente');
    }

    public function testDeshacerAnulaElReciboYVuelveALaBandeja(): void
    {
        $f1 = $this->factura(self::JUAN, 30000);
        $id = $this->transferencia(30000, 'Pedro Gómez');
        $r = $this->asig->confirmar($id, self::JUAN, null, 0);
        $this->assertTrue($r['ok']);
        $d = $this->asig->deshacer($id, 0);
        $this->assertTrue($d['ok'], json_encode($d));
        $this->assertSame(30000.0, $this->saldo($f1), 'la deuda vuelve');
        $this->assertSame('A', (string) $this->fila('SELECT estado FROM cobra WHERE id = ?', [$r['recibo_id']])['estado'], 'el recibo queda anulado');
        $this->assertSame([], $this->asig->memoria('Pedro Gómez', ''), 'el pagador se olvida');
        $this->assertTrue($this->enBandeja($id) !== [], 'vuelve a la bandeja');
        // y se puede volver a asignar (otra clave de operación: un recibo nuevo)
        $r2 = $this->asig->confirmar($id, self::JUAN, null, 0);
        $this->assertTrue($r2['ok'], json_encode($r2));
        $this->assertTrue($r2['recibo_id'] !== $r['recibo_id']);
        $this->assertSame(0.0, $this->saldo($f1));
    }

    public function testNoEsCobranzaYLasVentasDeLaWebNoEntranALaBandeja(): void
    {
        $id = $this->transferencia(500, 'Alguien');
        $this->assertTrue($this->asig->noEsCobranza($id, 0)['ok']);
        $this->assertSame([], $this->enBandeja($id));
        $this->assertFalse($this->asig->confirmar($id, self::JUAN, null, 0)['ok']);
        $this->assertTrue($this->asig->deshacer($id, 0)['ok']);
        $this->assertTrue($this->enBandeja($id) !== []);

        // un ingreso que es un cobro de la web (mp_cobros) no aparece
        Db::pdo()->exec("INSERT INTO mp_cobros (token, estado, modo, importe, descripcion, datos, usuario_id, creado_en, vence_en)
            VALUES ('tokwebasignar0000000000000000000', 'emitido', 'S', 100, 'venta', '{}', 1, NOW(), NOW())");
        $web = $this->ing->simular(100, 'Cliente web', '', 'tokwebasignar0000000000000000000');
        $this->assertSame([], $this->enBandeja((int) $web));
        $this->assertSame(1, $this->asig->pendientes());
    }

    public function testAsignarSolasSoloConLaConfiguracionYSoloLasAltas(): void
    {
        $this->factura(self::JUAN, 30000);
        $this->factura(self::ANA, 45500);
        $alta = $this->transferencia(45500, 'Ana', '', 'CUIT 27-22222222-3');
        $media = $this->transferencia(30000, 'Pedro Gómez');
        $this->assertSame(0, $this->asig->asignarSolas(0), 'apagado por omisión (D-220)');
        Db::pdo()->exec("UPDATE configuracion SET valor = '1' WHERE clave = 'mercadopago.asignar_solo'");
        Configuracion::reset();
        $this->assertSame(1, $this->asig->asignarSolas(0));
        $this->assertSame([], $this->enBandeja($alta));
        $this->assertTrue($this->enBandeja($media) !== []);
        $this->assertSame(1, (int) $this->fila('SELECT automatica FROM mp_asignaciones WHERE ingreso_id = ?', [$alta])['automatica']);
    }

    // ---------------------------------------------------------------- pantallas y permisos

    public function testPermisosPantallasYSimulador(): void
    {
        $admin = $this->crearUsuario('t_mpa_admin', 'admin');
        $oper = $this->crearUsuario('t_mpa_oper', 'operador');
        $this->factura(self::JUAN, 30000);
        $id = $this->transferencia(30000, 'Pedro Gómez', 'cuenta Juan');

        $this->loginComo($oper);
        $this->assertSame(403, $this->get('/mercadopago/asignar')->status, 'sin mercadopago.asignar no entra');
        $this->assertSame(403, $this->post('/mercadopago/asignar/' . $id . '/confirmar', ['cliente' => (string) self::JUAN])->status);

        $this->loginComo($admin);
        $res = $this->get('/mercadopago/asignar');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('JUAN MERCERIA', $res->body);
        $this->assertStringContainsString('Simulador de transferencias', $res->body);
        $this->assertStringContainsString('data-mp-fila="' . $id . '"', $this->get('/mercadopago/asignar', ['parcial' => '1'])->body);
        $ver = $this->get('/mercadopago/asignar/' . $id);
        $this->assertSame(200, $ver->status);
        $this->assertStringContainsString('data-mp-imputar', $ver->body);

        $res = $this->post('/mercadopago/asignar/' . $id . '/confirmar', ['cliente' => (string) self::JUAN, 'confianza' => 'M']);
        $this->assertRedirect('/mercadopago/asignar', $res);
        $this->assertSame('A', (string) $this->fila('SELECT estado FROM mp_asignaciones WHERE ingreso_id = ?', [$id])['estado']);

        // simulador de transferencias: registra el ingreso con documento y medio transferencia
        $this->assertSame(200, $this->get('/mercadopago/asignar/simulador')->status);
        $this->post('/mercadopago/asignar/simulador', ['pagador' => 'María López', 'doc' => '20-12345678-9', 'monto' => '45.500,00', 'concepto' => 'Ana']);
        $m = $this->fila("SELECT * FROM mp_ingresos WHERE pagador = 'María López'");
        $this->assertSame(['45500.00', 'bank_transfer', 'CUIT 20123456789', 'Ana', 'S'], [(string) $m['monto'], $m['medio'], $m['pagador_doc'], $m['descripcion'], $m['modo']]);

        // en producción el simulador no existe
        Config::set('mp', ['modo' => 'produccion']);
        $this->assertSame(404, $this->get('/mercadopago/asignar/simulador')->status);
        Config::set('mp', ['modo' => 'simulado']);
    }

    public function testPrepararYLimpiarLaDemoDesdeLaWeb(): void
    {
        // 0.86.1, D-227: lo de bin/demo-cobros-mp.php con un botón (el hosting no tiene SSH), en modo simulado y solo Administrador o Master
        $pdo = Db::pdo();
        $borrarDemo = static fn () => $pdo->exec('DELETE FROM clientes WHERE codigo IN (99751, 99753, 99754)');
        $borrarDemo();
        $deuda = function (int $cod): float {
            return (float) $this->fila('SELECT COALESCE(SUM(IF(tico < 7, saldo, -saldo)), 0) AS s FROM ctact WHERE cliente = ? AND saldo > 0.004', [$cod])['s'];
        };
        try {
            $admin = $this->crearUsuario('t_mpa_demo', 'admin');
            $oper = $this->crearUsuario('t_mpa_demo_op', 'operador');
            $this->loginComo($oper);
            $this->assertSame(403, $this->post('/mercadopago/asignar/demo', ['accion' => 'preparar'])->status, 'sin mercadopago.asignar no entra');

            $this->loginComo($admin);
            $this->assertStringContainsString('data-mp-demo-preparar', $this->get('/mercadopago/asignar')->body, 'en simulado el Administrador ve los botones');
            $this->assertRedirect('/mercadopago/asignar', $this->post('/mercadopago/asignar/demo', ['accion' => 'preparar']));
            $this->assertSame([100000.0, 45500.0, 12000.0], [$deuda(99751), $deuda(99753), $deuda(99754)], 'los tres clientes con su deuda');
            $this->assertSame('DEMO', (string) $this->fila('SELECT domicilio FROM clientes WHERE codigo = 99751')['domicilio']);

            // un ensayo: Pedro paga por Juan y el sistema lo aprende
            $id = $this->transferencia(30000, 'Pedro Gómez', 'cuenta Juan', 'CUIT 20123456789');
            $r = $this->asig->confirmar($id, 99751, null, $admin, 'M');
            $this->assertTrue($r['ok'], json_encode($r));
            $this->assertSame(70000.0, $deuda(99751));
            $this->assertTrue((int) $this->fila('SELECT COUNT(*) AS n FROM mp_pagadores WHERE cliente = 99751')['n'] > 0, 'aprendió al pagador');

            // preparar otra vez deja todo como al principio
            $this->post('/mercadopago/asignar/demo', ['accion' => 'preparar']);
            $this->assertSame(100000.0, $deuda(99751), 'el recibo del ensayo se anuló y la deuda volvió');
            $this->assertSame(0, (int) $this->fila("SELECT COUNT(*) AS n FROM mp_ingresos WHERE modo = 'S'")['n'], 'sin transferencias simuladas');
            $this->assertSame(0, (int) $this->fila('SELECT COUNT(*) AS n FROM mp_pagadores WHERE cliente IN (99751, 99753, 99754)')['n'], 'olvidó a los pagadores');
            $this->assertSame(2, (int) $this->fila("SELECT COUNT(*) AS n FROM ctact WHERE cliente = 99751 AND tipo = 'PR'")['n'], 'no duplica la deuda');

            // limpiar: clientes inactivos
            $this->post('/mercadopago/asignar/demo', ['accion' => 'limpiar']);
            $this->assertSame(0, (int) $this->fila('SELECT SUM(activo) AS n FROM clientes WHERE codigo IN (99751, 99753, 99754)')['n']);

            // un código de la demo ocupado por un cliente real frena todo y no toca nada
            $borrarDemo();
            $pdo->exec("INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, forma_pago, activo) VALUES (99754, 'CLIENTE REAL', 'CALLE 1', 'MORENO', 3, 2, 1)");
            $this->post('/mercadopago/asignar/demo', ['accion' => 'preparar']);
            $this->assertSame('CLIENTE REAL', (string) $this->fila('SELECT razon_social FROM clientes WHERE codigo = 99754')['razon_social'], 'no pisa al cliente real');
            $this->assertNull($this->fila('SELECT codigo FROM clientes WHERE codigo = 99751') ?: null, 'no crea nada');
            $this->assertSame(['ok' => false], array_intersect_key((new \App\Modules\MercadoPago\DemoCobros())->limpiar(0), ['ok' => 1]));
            $this->assertSame(1, (int) $this->fila('SELECT activo FROM clientes WHERE codigo = 99754')['activo'], 'limpiar tampoco lo toca');

            // fuera del modo simulado no existe
            Config::set('mp', ['modo' => 'produccion']);
            $this->assertSame(404, $this->post('/mercadopago/asignar/demo', ['accion' => 'preparar'])->status);
            Config::set('mp', ['modo' => 'simulado']);
        } finally {
            $borrarDemo();
        }
    }

    public function testSimularIngresoVuelveYLoAnunciaConSonido(): void
    {
        $admin = $this->crearUsuario('t_mpa_admin2', 'admin');
        $this->loginComo($admin);
        $this->transferencia(10, 'Viejo');
        $this->post('/mercadopago/ingresos/simular', ['monto' => '1.500', 'pagador' => 'Nuevo']);
        $nuevo = (int) $this->fila("SELECT id FROM mp_ingresos WHERE pagador = 'Nuevo'")['id'];
        $body = $this->get('/mercadopago/ingresos')->body;
        $this->assertStringContainsString('data-ultimo="' . ($nuevo - 1) . '" data-anunciar', $body, 'la campanita arranca antes del simulado para anunciarlo');
        $this->assertStringNotContainsString('data-anunciar', $this->get('/mercadopago/ingresos')->body, 'una sola vez');
    }
    // ---------------------------------------------------------------- IA (0.86.0, D-224…D-227)

    /** La IA «contesta» $respuesta (texto) y se guarda lo que se le mandó. */
    private function conIa(string $respuesta, int $status = 200): \ArrayObject
    {
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-de-prueba', 'modelo' => 'claude-sonnet-5-5']);
        $enviado = new \ArrayObject();
        AsignadorIa::$transporte = static function (string $url, array $cab, string $cuerpo) use ($respuesta, $status, $enviado): array {
            $enviado->append(json_decode($cuerpo, true));
            return $status !== 200 ? ['status' => $status, 'body' => '{"error":{"message":"sobrecargado"}}']
                : ['status' => 200, 'body' => json_encode(['model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => $respuesta]], 'usage' => ['input_tokens' => 2000, 'output_tokens' => 100]])];
        };
        return $enviado;
    }

    public function testSinLecturasDeIaEsUnaInvitacionYNoSeLlama(): void
    {
        $admin = $this->crearUsuario('t_mpa_ia1', 'admin');
        $this->factura(self::JUAN, 30000);
        $id = $this->transferencia(8000, 'Carlos Díaz');
        $this->assertFalse(Ia::disponible());
        $r = $this->asig->preguntarIa($id, 0);
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['sin_credito'] ?? false);
        $this->assertSame(0, (int) $this->fila('SELECT COUNT(*) n FROM mp_ia_propuestas')['n']);

        $this->loginComo($admin);
        $body = $this->get('/mercadopago/asignar')->body;
        $this->assertStringContainsString('data-mp-ia-invitacion', $body, 'con un cobro de confianza baja y sin IA: invitación');
        $this->assertStringNotContainsString('data-mp-ia-preguntar', $body);
        $this->assertStringNotContainsString('data-mp-ia-todas', $body);

        Config::set('ia', ['modo' => 'simulado']);
        $body = $this->get('/mercadopago/asignar')->body;
        $this->assertStringNotContainsString('data-mp-ia-invitacion', $body);
        $this->assertStringContainsString('data-mp-ia-preguntar', $body);
        $this->assertStringContainsString('data-mp-ia-todas', $body);
    }

    public function testLaIaProponeYSeControlaContraLaDeuda(): void
    {
        $f1 = $this->factura(self::ANA, 20000);
        $f2 = $this->factura(self::ANA, 25500);
        $this->factura(self::JUAN, 45500);
        $saldoF2 = $this->saldo($f2);
        // nada de las reglas alcanza: los dos deben más que el monto y el concepto es un apodo
        $id = $this->transferencia(10000, 'Roberto Pérez', 'lo de la flaca');
        $this->assertSame(Asignador::BAJA, $this->enBandeja($id)['propuesta']['confianza'], json_encode($this->enBandeja($id)['propuesta'], JSON_UNESCAPED_UNICODE));

        $enviado = $this->conIa('Claro: ```json {"cliente": ' . self::ANA . ', "confianza": "media", "motivo": "«La flaca» pagó antes por ANA TEXTIL SRL.",
            "facturas": [{"id": ' . $f2 . ', "importe": 99999}, {"id": 1, "importe": 500}, {"id": ' . $f1 . ', "importe": 20000}]} ```');
        $r = $this->asig->preguntarIa($id, 0);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertCount(1, $enviado);
        $texto = $enviado[0]['messages'][0]['content'][0]['text'];
        foreach (['Roberto Pérez', 'lo de la flaca', 'ANA TEXTIL SRL', '27222222223', 'JUAN MERCERIA', $f1 . ':'] as $t) {
            $this->assertStringContainsString((string) $t, $texto, 'la IA ve ' . $t);
        }
        $this->assertTrue(mb_strlen($texto) < Ia::CARACTERES_LECTURA, 'una sola lectura');
        $this->assertStringContainsString('SOLO con un JSON', $enviado[0]['system']);

        // no cancela más que el importe ni facturas de otro
        $ia = $this->enBandeja($id)['ia'];
        $this->assertSame([self::ANA, Asignador::MEDIA, [$f2 => 10000.0], 0.0], [$ia['cliente'], $ia['confianza'], $ia['imputar'], $ia['anticipo']]);
        $this->assertSame(1, (int) $this->fila('SELECT lecturas FROM mp_ia_propuestas WHERE ingreso_id = ?', [$id])['lecturas']);
        $this->assertSame(1, (int) $this->fila("SELECT COUNT(*) n FROM ia_consumos WHERE uso = 'mp_asignar'")['n'], 'se anota el consumo');

        // recargar la bandeja no vuelve a preguntar
        $this->enBandeja($id);
        $this->assertCount(1, $enviado);

        // nunca se asigna sola, ni con asignar_solo ni con «confirmar las de confianza alta»
        Db::pdo()->exec("UPDATE configuracion SET valor = '1' WHERE clave = 'mercadopago.asignar_solo'");
        Configuracion::reset();
        $this->assertSame(0, $this->asig->asignarSolas(0));

        // confirmar lo de la IA (como el botón de la bandeja)
        $c = $this->asig->confirmar($id, self::ANA, array_map(static fn ($v) => number_format($v, 2, ',', ''), $ia['imputar']), 0, 'I');
        $this->assertTrue($c['ok'], $c['error'] ?? '');
        $this->assertSame(round($saldoF2 - 10000, 2), $this->saldo($f2));
        $this->assertSame('I', $this->asig->recientes()[0]['confianza']);
        $this->assertSame([self::ANA => 1], $this->asig->memoria('Roberto Pérez', ''), 'y aprende al pagador como siempre');
    }

    public function testLaIaNoPuedeInventarClientesNiRomperAlFallar(): void
    {
        $this->factura(self::JUAN, 30000);
        $id = $this->transferencia(5000, 'Nadie');
        $this->conIa('{"cliente": 123456, "confianza": "alta", "motivo": "invento", "facturas": []}');
        $r = $this->asig->preguntarIa($id, 0);
        $this->assertTrue($r['ok']);
        $this->assertNull($r['propuesta']['cliente'], 'un cliente que no está en la lista no vale');
        $this->assertSame(Asignador::BAJA, $r['propuesta']['confianza']);

        $id2 = $this->transferencia(6000, 'Otro');
        $this->conIa('', 529);
        $r = $this->asig->preguntarIa($id2, 0);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('La IA no pudo contestar', $r['error']);
        $this->assertNull($this->enBandeja($id2)['ia']);

        $this->conIa('no sé');
        $this->assertStringContainsString('No se pudo entender', $this->asig->preguntarIa($id2, 0)['error']);

        // sin facturas elegidas: por antigüedad
        $p = AsignadorIa::normalizar(['cliente' => self::JUAN, 'confianza' => 'media'], [self::JUAN => ['facturas' => [['id' => 7, 'saldo' => 100.0, 'fecha' => '2026-01-01'], ['id' => 8, 'saldo' => 50.0, 'fecha' => '2026-02-01']]]], 12000);
        $this->assertSame([[7 => 100.0, 8 => 20.0], 0.0], [$p['imputar'], $p['anticipo']]);
    }

    public function testPreguntarPorTodasLasDeConfianzaBaja(): void
    {
        $admin = $this->crearUsuario('t_mpa_ia2', 'admin');
        $oper = $this->crearUsuario('t_mpa_ia3', 'operador');
        $this->factura(self::JUAN, 30000);
        $media = $this->transferencia(30000, 'Pedro Gómez', 'cuenta Juan');
        $b1 = $this->transferencia(1000, 'Uno');
        $b2 = $this->transferencia(2000, 'Dos');
        $this->assertSame(Asignador::MEDIA, $this->enBandeja($media)['propuesta']['confianza']);
        $enviado = $this->conIa('{"cliente": ' . self::JUAN . ', "confianza": "baja", "motivo": "Es el único que debe.", "facturas": []}');

        $this->loginComo($oper);
        $this->assertSame(403, $this->post('/mercadopago/asignar/ia-todas')->status);
        $this->assertSame(403, $this->post('/mercadopago/asignar/' . $b1 . '/ia')->status);

        $this->loginComo($admin);
        $this->assertRedirect('/mercadopago/asignar', $this->post('/mercadopago/asignar/ia-todas'));
        $this->assertCount(2, $enviado, 'solo las de confianza baja');
        $this->assertNull($this->enBandeja($media)['ia']);
        $body = $this->get('/mercadopago/asignar', ['parcial' => '1'])->body;
        $this->assertSame(2, substr_count($body, 'data-mp-confirmar-ia'));
        $this->assertStringContainsString('Es el único que debe.', $body);
        $this->assertStringNotContainsString('data-mp-ia-todas', $body, 'ya no quedan bajas sin revisar');
        $this->assertStringContainsString('mp-ia-sello">IA', $this->get('/mercadopago/asignar/' . $b2)->body);

        // la de a una vuelve a preguntar (otra lectura) y el confirmar de la bandeja manda lo de la IA
        $this->post('/mercadopago/asignar/' . $b1 . '/ia');
        $this->assertCount(3, $enviado);
        $this->assertSame(2, (int) $this->fila('SELECT lecturas FROM mp_ia_propuestas WHERE ingreso_id = ?', [$b1])['lecturas']);
        $res = $this->post('/mercadopago/asignar/' . $b1 . '/confirmar', ['cliente' => (string) self::JUAN, 'confianza' => 'I', 'modo' => 'elegido', 'imputar' => array_map(static fn ($v) => number_format($v, 2, ',', ''), $this->enBandeja($b1)['ia']['imputar'])]);
        $this->assertRedirect('/mercadopago/asignar', $res);
        $this->assertSame('I', (string) $this->fila('SELECT confianza FROM mp_asignaciones WHERE ingreso_id = ?', [$b1])['confianza']);
    }
}
