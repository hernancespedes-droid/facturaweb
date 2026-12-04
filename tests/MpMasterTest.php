<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Modules\MercadoPago\MercadoPago;

/** Sistema → Mercado Pago del sitio master (0.73.0, D-171): pantalla con prioridad sobre config/local.php, solo Master en la principal. */
final class MpMasterTest extends DbTestCase
{
    private const SECRETO = 'secretofalso0123456789';
    private string $archivo;

    private static function token(): string
    {
        return implode('-', ['APP' . '_USR', str_repeat('2', 16), '120300', str_repeat('cd', 16), '77777']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->archivo = sys_get_temp_dir() . '/fw_mp_' . bin2hex(random_bytes(4)) . '.php';
        MercadoPago::$archivo = $this->archivo;
        Config::set('mp', ['modo' => 'apagado']);
        MercadoPago::$transporte = static fn (string $m, string $u, array $cab, ?string $c): array => str_contains($cab[0], self::token())
            ? ['status' => 200, 'body' => '{"id":9391863,"nickname":"OYS"}'] : ['status' => 401, 'body' => '{}'];
    }

    protected function tearDown(): void
    {
        @unlink($this->archivo);
        MercadoPago::$archivo = null;
        MercadoPago::$transporte = null;
        Config::set('instancia', []);
        Config::set('mp', ['modo' => 'apagado']);
        parent::tearDown();
    }

    public function testSoloElMasterYSoloEnLaPrincipal(): void
    {
        $this->loginComo($this->crearUsuario('t_adm_mpm', 'admin'));
        $this->assertSame(403, $this->get('/sistema/mercadopago')->status);
        $this->assertSame(403, $this->post('/sistema/mercadopago', ['mp_modo' => 'simulado'])->status);
        $this->assertFalse(\App\Core\Menu::visible('mp_master'));
        $this->assertFalse(is_file($this->archivo));

        $this->loginComo($this->crearUsuario('t_mas_mpm', 'master'));
        $this->assertSame(200, $this->get('/sistema/mercadopago')->status);
        $this->assertTrue(\App\Core\Menu::visible('mp_master'));
        Config::set('instancia', ['host' => 'cliente.ejemplo.com', 'dir' => sys_get_temp_dir()]);
        $this->assertSame(403, $this->get('/sistema/mercadopago')->status, 'en un cliente se carga desde Instalaciones del master');
    }

    public function testGuardaConPrioridadYNoMuestraLasClaves(): void
    {
        $this->loginComo($this->crearUsuario('t_mas_mpm2', 'master'));
        $res = $this->post('/sistema/mercadopago', ['mp_modo' => 'produccion', 'mp_access_token' => self::token(), 'mp_webhook_secret' => self::SECRETO, 'mp_user_id' => '', 'mp_pos_id' => '']);
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame(['produccion', self::token(), self::SECRETO, '9391863'], [MercadoPago::modo(), MercadoPago::cfg('access_token'), MercadoPago::cfg('webhook_secret'), MercadoPago::cfg('user_id')]);
        $html = $this->get('/sistema/mercadopago')->body;
        $this->assertStringContainsString('(cargado, sin cambios)', $html);
        $this->assertStringContainsString('/api/v1/mercadopago/webhook', $html);
        $this->assertStringNotContainsString(self::token(), $html);
        $this->assertStringNotContainsString(self::SECRETO, $html);
        // pasar a simulado sin volver a escribir las claves
        $this->assertSame(302, $this->post('/sistema/mercadopago', ['mp_modo' => 'simulado', 'mp_user_id' => '9391863'])->status);
        $this->assertSame(['simulado', self::token()], [MercadoPago::modo(), MercadoPago::cfg('access_token')]);
        // token que Mercado Pago no acepta: no se guarda nada
        $malo = implode('-', ['APP' . '_USR', str_repeat('0', 28), 'mal']);
        $this->assertSame(422, $this->post('/sistema/mercadopago', ['mp_modo' => 'produccion', 'mp_access_token' => $malo])->status);
        $this->assertSame('simulado', MercadoPago::modo());
        // en un cliente la pantalla del master no cuenta
        Config::set('instancia', ['host' => 'cliente.ejemplo.com', 'dir' => sys_get_temp_dir()]);
        $this->assertSame('apagado', MercadoPago::modo());
    }
}
