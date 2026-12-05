<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Core\Ia;
use App\Core\IaSinCredito;
use App\Http\Request;
use App\Modules\Ia\MedidorIa;
use App\Modules\Instancias\InstanciasService;

/**
 * IA incluida (0.80.0, D-194…D-196): el cliente pide la IA al master con su clave de soporte; el master controla el saldo de lecturas,
 * llama a Anthropic con su clave (acá Ia::$transporte), anota tokens y costo y descuenta. La «red» cliente → master es Ia::$transporteMaster.
 */
final class IaCreditosTest extends DbTestCase
{
    private const HOST = 'tia.prueba.test';

    /** @var array<int,string> cuerpos que recibió «Anthropic» */
    private array $llamadas = [];
    private int $statusAnthropic = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $this->llamadas = [];
        $this->statusAnthropic = 200;
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-del-master', 'modelo' => 'claude-sonnet-5-5']);
        Ia::$transporte = function (string $url, array $cab, string $cuerpo): array {
            $this->llamadas[] = $cuerpo;
            if ($this->statusAnthropic !== 200) {
                return ['status' => $this->statusAnthropic, 'body' => '{"error":{"message":"sobrecargado"}}'];
            }
            return ['status' => 200, 'body' => json_encode(['model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => '{"ok":1}']],
                'usage' => ['input_tokens' => 3000, 'output_tokens' => 500]])];
        };
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        Ia::$transporte = null;
        Ia::$transporteMaster = null;
        foreach (['instancia', 'soporte', 'modulos', 'ia'] as $k) {
            Config::set($k, []);
        }
        $d = InstanciasService::raiz() . '/' . self::HOST;
        @unlink($d . '/config.php');
        @unlink($d . '/info.json');
        @rmdir($d);
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        $pdo->exec('DELETE FROM ia_consumos');
        $pdo->exec('DELETE FROM ia_saldos');
        $pdo->exec('DELETE FROM ia_paquetes');
    }

    private static function pdfDe(int $paginas): string
    {
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Pages /Count $paginas >> endobj\n";
        for ($i = 0; $i < $paginas; $i++) {
            $pdf .= ($i + 2) . " 0 obj << /Type /Page /Parent 1 0 R >> endobj\n";
        }
        return $pdf . '%%EOF';
    }

    /** Instalación de cliente de mentira con su clave de soporte; esta prueba pasa a «ser» el cliente y la red llega al master en este proceso. */
    private function serCliente(): void
    {
        $d = InstanciasService::raiz() . '/' . self::HOST;
        @mkdir($d, 0775, true);
        file_put_contents($d . '/config.php', "<?php\nreturn " . var_export(['db' => ['name' => 'nada'], 'suscripcion' => ['estado' => 'activa']], true) . ";\n");
        file_put_contents($d . '/info.json', json_encode(['nombre' => 'Cliente IA']));
        InstanciasService::asegurarSoporte('https://master.prueba.test');
        $clave = (string) InstanciasService::claveSoporte(self::HOST);
        Config::set('instancia', ['host' => self::HOST, 'dir' => '/tmp/x']);
        Config::set('soporte', ['url' => 'https://master.prueba.test', 'clave' => $clave]);
        Config::set('modulos', ['ia' => true]);
        Config::set('ia', []); // el cliente no tiene la clave
        Ia::$transporteMaster = function (string $url, array $cab, array $cuerpo): array {
            $guardado = ['instancia' => Config::get('instancia'), 'ia' => Config::get('ia'), 'modulos' => Config::get('modulos')];
            Config::set('instancia', []);
            Config::set('modulos', []);
            Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-del-master']);
            try {
                $res = $this->app->handle(new Request('POST', (string) parse_url($url, PHP_URL_PATH), [], $cuerpo,
                    ['HTTP_X_FW_INSTANCIA' => $cab['X-FW-Instancia'], 'HTTP_X_FW_CLAVE' => $cab['X-FW-Clave']]));
            } finally {
                foreach ($guardado as $k => $v) {
                    Config::set($k, $v);
                }
            }
            return ['status' => $res->status, 'body' => $res->body];
        };
    }

    public function testLecturasPorPaginaYPorTexto(): void
    {
        $img = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'eA==']];
        $pdf = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode(self::pdfDe(3))]];
        $this->assertSame(1, Ia::lecturas([$img, ['type' => 'text', 'text' => 'Devolvé solo el JSON pedido.']]));
        $this->assertSame(5, Ia::lecturas([$img, $img, $pdf]));
        $this->assertSame(1, Ia::lecturas([['type' => 'text', 'text' => 'hola']]));
        $this->assertSame(3, Ia::lecturas([['type' => 'text', 'text' => str_repeat('a', 40001)]]));
        $this->assertSame(7, Ia::paginasPdf("%PDF /Type /Pages /Count 7 %%EOF")); // páginas comprimidas: usa /Count
    }

    public function testElMedidorGastaPrimeroElCupoDespuesElExtraYDevuelveSiFalla(): void
    {
        $m = new MedidorIa();
        try {
            $m->reservar(self::HOST, 1, 'x', 'ana');
            $this->fail('Sin IA incluida no tiene que reservar');
        } catch (IaSinCredito $e) {
            $this->assertStringContainsString('no tiene la IA habilitada', $e->getMessage());
        }
        $m->fijar(self::HOST, 5, 0, true);
        $m->sumarPaquete(self::HOST, 10, 5000, 'Paquete 10', null);
        $this->assertSame(15, $m->saldo(self::HOST)['disponibles']);

        $a = $m->reservar(self::HOST, 4, 'lista_precios', 'ana');
        $b = $m->reservar(self::HOST, 3, 'lista_precios', 'ana'); // 1 del cupo + 2 del extra
        $s = $m->saldo(self::HOST);
        $this->assertSame([5, 0, 8, 8], [$s['usado_mes'], $s['cupo_libre'], $s['extra'], $s['disponibles']]);
        $m->cerrar($a, 1_000_000, 100_000, 'claude-sonnet-5-5');
        $this->assertSame('3.00000', (string) Db::pdo()->query("SELECT costo_usd FROM ia_consumos WHERE id = $a")->fetchColumn());

        $m->devolver($b, 'falló');
        $s = $m->saldo(self::HOST);
        $this->assertSame([4, 1, 10], [$s['usado_mes'], $s['cupo_libre'], $s['extra']]);
        $m->devolver($b, 'otra vez'); // ya devuelto: no suma dos veces
        $this->assertSame(11, $m->saldo(self::HOST)['disponibles']);

        try {
            $m->reservar(self::HOST, 12, 'x', 'ana');
            $this->fail('Sin saldo no tiene que reservar');
        } catch (IaSinCredito $e) {
            $this->assertStringContainsString('Te quedan 11', $e->getMessage());
        }
        // Mes nuevo: el cupo se renueva, el extra sigue
        Db::pdo()->prepare('UPDATE ia_saldos SET mes = ? WHERE instancia = ?')->execute(['2000-01', self::HOST]);
        $this->assertSame([0, 15], [$m->saldo(self::HOST)['usado_mes'], $m->saldo(self::HOST)['disponibles']]);
        // Tope por día (cuenta lo de hoy que no falló: 4)
        $m->fijar(self::HOST, 5, 6, true);
        try {
            $m->reservar(self::HOST, 3, 'x', 'ana');
            $this->fail('Pasado el tope del día no tiene que reservar');
        } catch (IaSinCredito $e) {
            $this->assertStringContainsString('tope de 6', $e->getMessage());
        }
        $m->fijar(self::HOST, 5, 0, false);
        $this->assertSame(0, $m->saldo(self::HOST)['disponibles']);
    }

    public function testElClientePideAlMasterYSeDescuenta(): void
    {
        $this->serCliente();
        $this->assertTrue(Ia::porMaster());
        $this->assertSame('produccion', Ia::modo());
        $contenido = [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'eA==']], ['type' => 'text', 'text' => 'Leé.']];

        try {
            Ia::preguntar('Instrucciones', $contenido, 1000, null, 'lista_precios');
            $this->fail('Sin cupo el master tiene que negar');
        } catch (IaSinCredito $e) {
            $this->assertStringContainsString('no tiene la IA habilitada', $e->getMessage());
        }
        $this->assertCount(0, $this->llamadas);

        (new MedidorIa())->fijar(self::HOST, 2, 0, true);
        $this->assertSame('{"ok":1}', Ia::preguntar('Instrucciones', $contenido, 1000, null, 'lista_precios'));
        $this->assertCount(1, $this->llamadas);
        $this->assertStringContainsString('"system":"Instrucciones"', $this->llamadas[0]);
        $this->assertSame(['lecturas' => 1, 'disponibles' => 1], Ia::$ultimo);
        $c = Db::pdo()->query('SELECT * FROM ia_consumos ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertSame([self::HOST, 'lista_precios', 'O', 3000, 500, '0.01100'], [$c['instancia'], $c['uso'], $c['estado'], (int) $c['tokens_entrada'], (int) $c['tokens_salida'], (string) $c['costo_usd']]);

        // Anthropic falla: el cliente ve el error y la lectura vuelve al saldo
        $this->statusAnthropic = 529;
        try {
            Ia::preguntar('Instrucciones', $contenido, 1000, null, 'lista_precios');
            $this->fail('Tiene que avisar el error');
        } catch (\RuntimeException $e) {
            $this->assertFalse($e instanceof IaSinCredito);
            $this->assertStringContainsString('529', $e->getMessage());
        }
        $this->assertSame(1, (new MedidorIa())->saldo(self::HOST)['disponibles']);

        // El saldo que ve el cliente
        $d = Ia::saldoDelMaster();
        $this->assertSame(1, $d['saldo']['disponibles']);
        $this->assertCount(2, $d['ultimos']);
        $this->assertStringNotContainsString('costo', json_encode($d['ultimos']));
    }

    public function testLaApiRechazaClaveAjenaYBloquesRaros(): void
    {
        $this->serCliente();
        (new MedidorIa())->fijar(self::HOST, 5, 0, true);
        Config::set('instancia', []);
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-del-master']);
        $pedido = json_encode(['instrucciones' => 'x', 'contenido' => [['type' => 'tool_use', 'name' => 'x', 'input' => []]]]);
        $clave = (string) InstanciasService::claveSoporte(self::HOST);
        $res = $this->app->handle(new Request('POST', '/api/v1/ia/preguntar', [], ['pedido' => $pedido], ['HTTP_X_FW_INSTANCIA' => self::HOST, 'HTTP_X_FW_CLAVE' => 'otra']));
        $this->assertSame(401, $res->status);
        $res = $this->app->handle(new Request('POST', '/api/v1/ia/preguntar', [], ['pedido' => $pedido], ['HTTP_X_FW_INSTANCIA' => self::HOST, 'HTTP_X_FW_CLAVE' => $clave]));
        $this->assertSame(422, $res->status);
        $this->assertCount(0, $this->llamadas);
    }

    public function testEnLaPrincipalSeAnotaSinTopeYElPanelEsDelMaster(): void
    {
        Ia::preguntar('x', [['type' => 'text', 'text' => 'hola']], 500, null, 'conciliacion');
        $c = Db::pdo()->query('SELECT * FROM ia_consumos ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertSame(['', 'conciliacion', 'O'], [$c['instancia'], $c['uso'], $c['estado']]);

        $this->loginComo($this->crearUsuario('t_ia_oper', 'operador'));
        $this->assertSame(403, $this->get('/sistema/ia')->status);
        $this->assertSame(403, $this->post('/sistema/ia', ['instancia' => self::HOST, 'cupo_mensual' => '100'])->status);

        $this->serCliente();
        Config::set('instancia', []);
        $this->loginComo($this->crearUsuario('t_ia_master', 'master'));
        $panel = $this->get('/sistema/ia');
        $this->assertSame(200, $panel->status);
        $this->assertStringContainsString('Cliente IA', $panel->body);
        $res = $this->post('/sistema/ia', ['instancia' => self::HOST, 'cupo_mensual' => '100', 'tope_diario' => '20', 'activo' => '1', 'paquete' => '50', 'importe' => '10.000,00', 'nota' => 'Pack']);
        $this->assertRedirect('/sistema/ia', $res);
        $s = (new MedidorIa())->saldo(self::HOST);
        $this->assertSame([100, 20, 50, 150], [$s['cupo_mensual'], $s['tope_diario'], $s['extra'], $s['disponibles']]);
        $this->assertSame('10000.00', (string) Db::pdo()->query('SELECT importe FROM ia_paquetes ORDER BY id DESC LIMIT 1')->fetchColumn());
    }
}
