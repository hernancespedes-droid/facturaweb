<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Mailer;

/** Sistema → Mail de salida (0.67.0, D-159): el Master del sitio master carga y prueba el SMTP sin tocar config/local.php. */
final class MailSalidaTest extends DbTestCase
{
    use ConServidorSmtp;

    private string $archivo = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->archivo = sys_get_temp_dir() . '/fw_mail_' . bin2hex(random_bytes(4)) . '.php';
        Mailer::$archivo = $this->archivo;
    }

    protected function tearDown(): void
    {
        $this->cerrarSmtp();
        if (is_file($this->archivo)) {
            unlink($this->archivo);
        }
        Mailer::$archivo = null;
        Config::set('instancia', []);
        parent::tearDown();
    }

    /** @return array<string,string> */
    private function datos(array $cambios = []): array
    {
        $c = (array) Config::get('mail');
        return $cambios + ['host' => (string) $c['host'], 'port' => (string) $c['port'], 'secure' => '', 'user' => 'facturas', 'pass' => 'secreta',
            'from' => 'facturas@empresa.com', 'from_name' => 'Empresa Ñandú SA', 'prueba' => 'yo@empresa.com', 'accion' => 'guardar'];
    }

    public function testSoloElMasterYSoloEnLaPrincipal(): void
    {
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $this->assertSame(403, $this->get('/sistema/mail')->status);
        $this->assertSame(403, $this->post('/sistema/mail', $this->datos())->status);
        $this->assertSame(403, $this->post('/sistema/mail/quitar')->status);
        $this->assertFalse(\App\Core\Menu::visible('mail_salida'));
        $this->assertFalse(is_file($this->archivo));

        $this->loginComo($this->crearUsuario('t_mas', 'master'));
        $res = $this->get('/sistema/mail');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Enviar prueba y guardar', $res->body);
        $this->assertTrue(\App\Core\Menu::visible('mail_salida'));

        Config::set('instancia', ['host' => 'cliente.ejemplo.com', 'dir' => sys_get_temp_dir()]);
        $this->assertSame(403, $this->get('/sistema/mail')->status, 'en un cliente el mail se carga desde Instalaciones del master');
        $this->assertFalse(\App\Core\Menu::visible('mail_salida'));
    }

    public function testValidaYConservaLaClaveSiNoCambiaLaCasilla(): void
    {
        $this->servidorSmtp();
        $this->loginComo($this->crearUsuario('t_mas', 'master'));
        $mal = $this->post('/sistema/mail', $this->datos(['host' => 'https://smtp', 'from' => 'no-es-mail', 'port' => '0']));
        $this->assertStringContainsString('Elegí TLS o SSL', $this->post('/sistema/mail', $this->datos(['host' => 'smtp.ejemplo.com']))->body, 'sin cifrado solo en la misma máquina');
        $this->assertSame(422, $mal->status);
        $this->assertStringContainsString('sin «https://»', $mal->body);
        $this->assertStringContainsString('remitente tiene que ser un mail', $mal->body);
        $this->assertFalse(is_file($this->archivo));

        $this->assertRedirect('/sistema/mail', $this->post('/sistema/mail', $this->datos(['from_name' => "Otra\r\nBcc: x@y.com"])));
        $guardado = require $this->archivo;
        $this->assertSame('OtraBcc: x@y.com', $guardado['from_name'], 'sin saltos de línea');
        $this->assertSame('secreta', Mailer::config()['pass'], 'el archivo de la pantalla gana sobre config/local.php');

        // contraseña vacía con la misma casilla = la conserva; con otra casilla la pide
        $this->assertRedirect('/sistema/mail', $this->post('/sistema/mail', $this->datos(['pass' => '', 'from_name' => 'Empresa'])));
        $this->assertSame('secreta', (require $this->archivo)['pass']);
        $res = $this->post('/sistema/mail', $this->datos(['pass' => '', 'user' => 'otra']));
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('Escribí la contraseña', $res->body);
        $this->assertStringNotContainsString('secreta', $this->get('/sistema/mail')->body, 'la contraseña guardada nunca se muestra');
    }

    public function testLaPruebaSoloGuardaSiElMailSale(): void
    {
        $this->servidorSmtp();
        $this->loginComo($this->crearUsuario('t_mas', 'master'));
        $res = $this->post('/sistema/mail', $this->datos(['accion' => 'probar', 'pass' => 'mal']));
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('La prueba no salió y no se guardó nada', $res->body);
        $this->assertStringContainsString('rechazó el usuario o la contraseña', $res->body);
        $this->assertFalse(is_file($this->archivo));
        $this->cerrarSmtp();

        $this->servidorSmtp();
        $this->assertRedirect('/sistema/mail', $this->post('/sistema/mail', $this->datos(['accion' => 'probar'])));
        $sobre = json_decode($this->esperarArchivo($this->salidaSmtp . '.json'), true);
        $this->assertSame(['<yo@empresa.com>'], $sobre['para']);
        $this->assertStringContainsString('Subject: =?UTF-8?B?' . base64_encode('Prueba de mail de salida - Empresa Ñandú SA') . '?=', $this->esperarArchivo($this->salidaSmtp));
        $this->assertTrue(is_file($this->archivo));

        // con lo de la pantalla y sin nada en local.php, el Mailer sigue configurado; «Quitar» lo borra
        $cfg = require dirname(__DIR__) . '/config/config.php';
        $cfg['mail'] = ['host' => '', 'from' => ''];
        Config::load($cfg);
        $this->assertTrue(Mailer::configurado());
        $this->assertSame('pantalla', \App\Modules\Sistema\MailSalida::origen());
        $this->assertRedirect('/sistema/mail', $this->post('/sistema/mail/quitar'));
        $this->assertFalse(is_file($this->archivo));
        $this->assertFalse(Mailer::configurado());
        $this->assertSame('', \App\Modules\Sistema\MailSalida::origen());
    }
}
