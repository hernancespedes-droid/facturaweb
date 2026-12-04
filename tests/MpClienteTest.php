<?php
declare(strict_types=1);

namespace Tests;

use App\Modules\Instancias\InstanciasService;
use App\Modules\MercadoPago\MercadoPago;

/** Credenciales de Mercado Pago del cliente desde Administrar (0.73.0, D-171): se prueban antes de guardar y no se muestran. */
final class MpClienteTest extends DbTestCase
{
    private const HOST = 'tmpcli.prueba.test';
    private const SECRETO = 'secretofalso0123456789';

    /** @var string[] */
    private array $tokensProbados = [];

    /** Credencial inventada con el formato de Mercado Pago (se arma acá para no dejar nada con forma de clave en el código). */
    private static function token(): string
    {
        return implode('-', ['APP' . '_USR', str_repeat('1', 16), '120300', str_repeat('ab', 16), '99999']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        @mkdir(InstanciasService::raiz() . '/' . self::HOST, 0775, true);
        file_put_contents(InstanciasService::raiz() . '/' . self::HOST . '/config.php', "<?php\nreturn " . var_export(['mp' => ['expira_minutos' => 15]], true) . ";\n");
        MercadoPago::$transporte = function (string $metodo, string $url, array $cab, ?string $cuerpo): array {
            $this->tokensProbados[] = substr((string) ($cab[0] ?? ''), strlen('Authorization: Bearer '));
            $this->assertSame(['GET', 'https://api.mercadopago.com/users/me'], [$metodo, $url]);
            return str_contains($cab[0], self::token()) ? ['status' => 200, 'body' => '{"id":9391863,"nickname":"CLIENTE"}'] : ['status' => 401, 'body' => '{"message":"invalid_token"}'];
        };
    }

    protected function tearDown(): void
    {
        @unlink(InstanciasService::raiz() . '/' . self::HOST . '/config.php');
        @rmdir(InstanciasService::raiz() . '/' . self::HOST);
        MercadoPago::$transporte = null;
        parent::tearDown();
    }

    /** @param array<string,string> $mp @return array<string,string> */
    private function guardar(array $mp): array
    {
        return InstanciasService::editar(self::HOST, ['afip_modo' => 'interno', 'suscripcion' => 'activa'] + $mp);
    }

    /** @return array<string,mixed> */
    private function mp(): array
    {
        return (array) (InstanciasService::config(self::HOST)['mp'] ?? []);
    }

    public function testGuardaProbadoCompletaLaCuentaYConservaLasClavesSiVienenVacias(): void
    {
        $this->assertSame([], $this->guardar(['mp_modo' => 'produccion', 'mp_access_token' => ' ' . self::token() . ' ', 'mp_webhook_secret' => self::SECRETO, 'mp_user_id' => '', 'mp_pos_id' => 'CAJA1']));
        $mp = $this->mp();
        $this->assertSame(['produccion', self::token(), self::SECRETO, '9391863', 'CAJA1', 15], [$mp['modo'], $mp['access_token'], $mp['webhook_secret'], $mp['user_id'], $mp['pos_id'], $mp['expira_minutos']]);
        $this->assertSame([self::token()], $this->tokensProbados);
        $this->assertSame([], $this->guardar(['mp_modo' => 'simulado', 'mp_access_token' => '', 'mp_webhook_secret' => '', 'mp_user_id' => '9391863', 'mp_pos_id' => '']));
        $this->assertSame(['simulado', self::token(), self::SECRETO], [$this->mp()['modo'], $this->mp()['access_token'], $this->mp()['webhook_secret']]);
        $this->assertCount(1, $this->tokensProbados, 'sin clave nueva no se vuelve a llamar a Mercado Pago');
    }

    public function testRechazaLoQueNoSirve(): void
    {
        $malo = implode('-', ['APP' . '_USR', str_repeat('0', 28), 'mal']);
        $this->conError('mp_access_token', $this->guardar(['mp_modo' => 'produccion', 'mp_access_token' => $malo, 'mp_webhook_secret' => self::SECRETO]));
        $this->conError('mp_access_token', $this->guardar(['mp_modo' => 'produccion', 'mp_access_token' => 'cualquier cosa']));
        $this->conError('mp_webhook_secret', $this->guardar(['mp_modo' => 'apagado', 'mp_webhook_secret' => 'con espacios no']));
        $this->conError('mp_access_token', $this->guardar(['mp_modo' => 'produccion', 'mp_access_token' => self::token()]), 'producción sin clave secreta');
        $this->conError('mp_modo', $this->guardar(['mp_modo' => 'otro']));
        $this->assertFalse(isset($this->mp()['access_token']), 'nada guardado');
    }

    public function testFormularioViejoSinLaSeccionNoTocaMercadoPago(): void
    {
        $this->assertSame([], InstanciasService::editar(self::HOST, ['afip_modo' => 'interno', 'suscripcion' => 'activa']));
        $this->assertSame(['expira_minutos' => 15], $this->mp());
    }

    public function testLaPantallaNoMuestraLasClaves(): void
    {
        $this->guardar(['mp_modo' => 'produccion', 'mp_access_token' => self::token(), 'mp_webhook_secret' => self::SECRETO, 'mp_user_id' => '', 'mp_pos_id' => '']);
        $this->loginComo($this->crearUsuario('t_mas_mpc', 'master'));
        $html = $this->get('/instancias/editar', ['host' => self::HOST])->body;
        $this->assertStringContainsString('https://' . self::HOST . '/api/v1/mercadopago/webhook', $html);
        $this->assertStringContainsString('(cargado, sin cambios)', $html);
        $this->assertStringNotContainsString(self::token(), $html);
        $this->assertStringNotContainsString(self::SECRETO, $html);
        $this->loginComo($this->crearUsuario('t_adm_mpc', 'admin'));
        $this->assertSame(403, $this->post('/instancias/editar', ['host' => self::HOST, 'afip_modo' => 'interno', 'mp_modo' => 'apagado'])->status);
    }

    /** @param array<string,string> $errores */
    private function conError(string $campo, array $errores, string $msg = ''): void
    {
        $this->assertTrue(isset($errores[$campo]), $msg !== '' ? $msg : 'falta el error en ' . $campo . ': ' . json_encode($errores));
    }
}
