<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Modules\Instancias\CobroSuscripcion;
use App\Modules\Instancias\InstanciasService;
use App\Modules\Instancias\Suscripcion;
use App\Modules\MercadoPago\MercadoPago;
use App\Modules\MercadoPago\MercadoPagoController;

/** Cobro de la suscripción de FacturaWeb con Mercado Pago (0.72.0): suscripción sin plan con pago pendiente, cuotas que mueven el estado, notificación firmada y permisos. */
final class CobroSuscripcionTest extends DbTestCase
{
    private const HOST = 'tcobro.prueba.test';
    private const SECRETO = 'secreto-de-prueba';
    private const CREDENCIAL = 'credencial-falsa-de-prueba';

    /** @var array<int,array{metodo:string,url:string,cuerpo:?array}> */
    private array $llamadas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $dir = InstanciasService::raiz() . '/' . self::HOST;
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/config.php', "<?php\nreturn " . var_export(['suscripcion' => ['estado' => 'activa']], true) . ";\n");
        $this->limpiar();
        Config::set('mp', ['modo' => 'simulado']);
        MercadoPago::$transporte = null;
        MercadoPagoController::$cuerpoCrudo = null;
    }

    protected function tearDown(): void
    {
        $dir = InstanciasService::raiz() . '/' . self::HOST;
        @unlink($dir . '/config.php');
        @rmdir($dir);
        $this->limpiar();
        Config::set('mp', ['modo' => 'apagado']);
        MercadoPago::$transporte = null;
        MercadoPagoController::$cuerpoCrudo = null;
        parent::tearDown();
    }

    private function limpiar(): void
    {
        Db::pdo()->exec("DELETE c FROM mp_suscripciones_cuotas c JOIN mp_suscripciones s ON s.id = c.suscripcion_id WHERE s.instancia LIKE '%.prueba.test'");
        Db::pdo()->exec("DELETE FROM mp_suscripciones WHERE instancia LIKE '%.prueba.test'");
    }

    private function estadoInstancia(): string
    {
        return Suscripcion::estado((array) (InstanciasService::config(self::HOST)['suscripcion'] ?? []));
    }

    /** Mercado Pago de producción con respuestas de ejemplo de su API. */
    private function produccion(string $estadoPre = 'pending', string $pagoCuota = 'approved', string $estadoCuota = 'processed'): void
    {
        Config::set('mp', ['modo' => 'produccion', 'access_token' => self::CREDENCIAL, 'webhook_secret' => self::SECRETO]);
        MercadoPago::$transporte = function (string $metodo, string $url, array $cab, ?string $cuerpo) use ($estadoPre, $pagoCuota, $estadoCuota): array {
            $datos = $cuerpo !== null ? json_decode($cuerpo, true) : null;
            $this->llamadas[] = ['metodo' => $metodo, 'url' => $url, 'cuerpo' => $datos];
            $this->assertContains('Authorization: Bearer ' . self::CREDENCIAL, $cab);
            $pre = '2c938084726fca480172750000000000';
            if ($metodo === 'POST' && str_ends_with($url, '/preapproval')) {
                return ['status' => 201, 'body' => (string) json_encode(['id' => $pre, 'status' => 'pending', 'external_reference' => $datos['external_reference'],
                    'init_point' => 'https://www.mercadopago.com.ar/subscriptions/checkout?preapproval_id=' . $pre])];
            }
            if ($metodo === 'GET' && str_contains($url, '/preapproval/')) {
                $ref = (string) Db::pdo()->query("SELECT referencia FROM mp_suscripciones WHERE instancia = '" . self::HOST . "' ORDER BY id DESC LIMIT 1")->fetchColumn();
                return ['status' => 200, 'body' => (string) json_encode(['id' => $pre, 'status' => $estadoPre, 'external_reference' => $ref,
                    'auto_recurring' => ['transaction_amount' => 15000, 'currency_id' => 'ARS']])];
            }
            if ($metodo === 'PUT') {
                return ['status' => 200, 'body' => (string) json_encode(['id' => $pre])];
            }
            if ($metodo === 'GET' && str_contains($url, '/authorized_payments/')) {
                return ['status' => 200, 'body' => (string) json_encode(['id' => 6114264375, 'preapproval_id' => $pre, 'status' => $estadoCuota,
                    'transaction_amount' => 15000, 'debit_date' => '2026-12-05T10:00:00.000-03:00', 'payment' => ['id' => 13311500000, 'status' => $pagoCuota, 'status_detail' => 'accredited']])];
            }
            return ['status' => 404, 'body' => '{"message":"no"}'];
        };
    }

    /** @return array<string,mixed> */
    private function crear(): array
    {
        $r = (new CobroSuscripcion())->crear(self::HOST, ['mail' => 'cliente@ejemplo.com', 'importe' => '15.000,00', 'motivo' => ''], 'master');
        $this->assertTrue($r['ok'], (string) json_encode($r['errores']));
        return $r['suscripcion'];
    }

    public function testCreaLaSuscripcionPendienteConElImporteDelMasterYSinTarjeta(): void
    {
        $this->produccion();
        $s = $this->crear();
        $this->assertSame(['pending', 15000.0, 'P'], [$s['estado'], (float) $s['importe'], $s['modo']]);
        $this->assertStringStartsWith('https://www.mercadopago.com.ar/subscriptions/checkout', $s['link']);
        $body = $this->llamadas[0]['cuerpo'];
        $this->assertSame('https://api.mercadopago.com/preapproval', $this->llamadas[0]['url']);
        $this->assertSame('pending', $body['status']);
        $this->assertFalse(isset($body['card_token_id']), 'sin tarjeta: pago pendiente');
        $this->assertSame(['frequency' => 1, 'frequency_type' => 'months', 'transaction_amount' => 15000, 'currency_id' => 'ARS'], $body['auto_recurring']);
        $this->assertSame($s['referencia'], $body['external_reference']);
        $this->assertSame('https://' . self::HOST . '/', $body['back_url']);
        $r = (new CobroSuscripcion())->crear(self::HOST, ['mail' => 'otro@ejemplo.com', 'importe' => '1000'], 'master');
        $this->assertFalse($r['ok'], 'una sola viva por instalación');
    }

    public function testValida(): void
    {
        $r = (new CobroSuscripcion())->crear(self::HOST, ['mail' => 'no-es-mail', 'importe' => '0'], 'master');
        $this->assertFalse($r['ok']);
        $this->assertTrue(isset($r['errores']['mail'], $r['errores']['importe']));
        Config::set('mp', ['modo' => 'apagado']);
        $this->assertFalse((new CobroSuscripcion())->crear(self::HOST, ['mail' => 'a@b.com', 'importe' => '100'], 'master')['ok']);
    }

    public function testCuotaCobradaReactivaYRechazadaPoneEnAviso(): void
    {
        $cobro = new CobroSuscripcion();
        $s = $this->crear();
        $this->assertNull($cobro->simularCuota($s['referencia'], true), 'sin tarjeta adherida no hay cuotas');
        $this->assertTrue($cobro->simularAutorizar($s['referencia']));
        $this->assertSame('rechazada', $cobro->simularCuota($s['referencia'], false));
        $this->assertSame('aviso', $this->estadoInstancia());
        InstanciasService::fijarSuscripcion(self::HOST, 'sin_emision');
        $this->assertSame('aprobada', $cobro->simularCuota($s['referencia'], true));
        $this->assertSame('activa', $this->estadoInstancia());
        $this->assertCount(2, $cobro->cuotas((int) $s['id']));
    }

    public function testRechazadaNoEmpeoraUnaSuspensionManualYReintentoNoTocaNada(): void
    {
        $this->produccion('authorized', 'rejected', 'recycling');
        $cobro = new CobroSuscripcion();
        $this->crear();
        $cobro->notificacionCuota('6114264375');
        $this->assertSame('activa', $this->estadoInstancia(), 'mientras Mercado Pago reintenta no se avisa');
        InstanciasService::fijarSuscripcion(self::HOST, 'sin_emision');
        $this->produccion('authorized', 'rejected', 'processed');
        $cobro->notificacionCuota('6114264375');
        $this->assertSame('sin_emision', $this->estadoInstancia());
    }

    public function testNotificacionFirmadaConsultaAMercadoPago(): void
    {
        $this->produccion('authorized', 'approved');
        $this->crear();
        InstanciasService::fijarSuscripcion(self::HOST, 'aviso');
        $res = $this->app->handle(new \App\Http\Request('POST', '/api/v1/mercadopago/webhook', ['data.id' => '6114264375', 'type' => 'subscription_authorized_payment'], []));
        $this->assertSame(401, $res->status, 'sin firma no se toca nada');
        $this->assertSame('aviso', $this->estadoInstancia());

        $ts = '1733260000';
        $reqId = 'req-123';
        foreach ([['subscription_preapproval', '2c938084726fca480172750000000000'], ['subscription_authorized_payment', '6114264375']] as [$tipo, $id]) {
            $v1 = hash_hmac('sha256', 'id:' . $id . ';request-id:' . $reqId . ';ts:' . $ts . ';', self::SECRETO);
            MercadoPagoController::$cuerpoCrudo = (string) json_encode(['type' => $tipo, 'data' => ['id' => $id]]);
            $res = $this->app->handle(new \App\Http\Request('POST', '/api/v1/mercadopago/webhook', ['data.id' => $id, 'type' => $tipo], [],
                ['HTTP_X_SIGNATURE' => 'ts=' . $ts . ',v1=' . $v1, 'HTTP_X_REQUEST_ID' => $reqId]));
            $this->assertSame(200, $res->status, $res->body);
        }
        $s = (new CobroSuscripcion())->actual(self::HOST);
        $this->assertSame('authorized', $s['estado']);
        $this->assertSame('activa', $this->estadoInstancia());
        (new CobroSuscripcion())->notificacionCuota('6114264375');
        $this->assertCount(1, (new CobroSuscripcion())->cuotas((int) $s['id']), 'repetida: idempotente');
    }

    public function testPausarReactivarCancelarYCambiarImporte(): void
    {
        $this->produccion('authorized');
        $cobro = new CobroSuscripcion();
        $s = $this->crear();
        $this->assertNotNull($cobro->accion(self::HOST, 'pausar'), 'pendiente no se pausa');
        $this->assertNull($cobro->sincronizar((string) $s['preapproval_id']));
        $this->assertNull($cobro->accion(self::HOST, 'pausar'));
        $this->assertSame(['status' => 'paused'], end($this->llamadas)['cuerpo']);
        $this->assertNull($cobro->accion(self::HOST, 'reactivar'));
        $this->assertSame(['status' => 'authorized'], end($this->llamadas)['cuerpo']);
        $this->assertNull($cobro->cambiarImporte(self::HOST, '18.500,50'));
        $this->assertSame(['auto_recurring' => ['transaction_amount' => 18500.5, 'currency_id' => 'ARS']], end($this->llamadas)['cuerpo']);
        $this->assertNotNull($cobro->accion(self::HOST, 'cualquiera'));
        $this->assertNull($cobro->accion(self::HOST, 'cancelar'));
        $this->assertSame('cancelled', $cobro->actual(self::HOST)['estado']);
        Config::set('mp', ['modo' => 'simulado']);
        $this->assertTrue($cobro->crear(self::HOST, ['mail' => 'nuevo@ejemplo.com', 'importe' => '20000'], 'master')['ok'], 'cancelada → se puede crear otra');
    }

    public function testSoloElMaster(): void
    {
        $this->loginComo($this->crearUsuario('t_adm_mp', 'admin'));
        $this->assertSame(403, $this->post('/instancias/cobro/crear', ['host' => self::HOST, 'mail' => 'a@b.com', 'importe' => '100'])->status);
        $this->assertSame(403, $this->post('/instancias/cobro/accion', ['host' => self::HOST, 'accion' => 'cancelar'])->status);
        $this->assertSame(403, $this->get('/instancias/cobro/simulador', ['ref' => 'x'])->status);

        $this->loginComo($this->crearUsuario('t_mas_mp', 'master'));
        $res = $this->post('/instancias/cobro/crear', ['host' => self::HOST, 'mail' => 'a@b.com', 'importe' => '100']);
        $this->assertSame(302, $res->status);
        $s = (new CobroSuscripcion())->actual(self::HOST);
        $this->assertSame('pending', $s['estado']);
        $pantalla = $this->get('/instancias/editar', ['host' => self::HOST]);
        $this->assertStringContainsString('data-mp-sus-link', $pantalla->body);
        $this->assertSame(200, $this->get('/instancias/cobro/simulador', ['ref' => $s['referencia']])->status);
        $this->post('/instancias/cobro/simulador', ['ref' => $s['referencia'], 'que' => 'autorizar']);
        $this->assertSame('authorized', (new CobroSuscripcion())->actual(self::HOST)['estado']);
    }
}
