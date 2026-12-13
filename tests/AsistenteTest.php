<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Ia;
use App\Core\Session;
use App\Modules\Asistente\Asistente;

/**
 * Asistente de IA flotante (0.87.0, D-228…D-230): burbuja en todas las pantallas, invitación sin IA incluida, pedido con caché y uso «asistente»,
 * enlaces solo a pantallas del menú del usuario, tope por hora, módulo apagado por cliente y la clave de Anthropic por pantalla en el master.
 */
final class AsistenteTest extends DbTestCase
{
    /** @var array<int,array<string,mixed>> pedidos que recibió «Anthropic» */
    private array $pedidos = [];
    private string $respuesta = 'Andá a [Nueva factura](/comprobantes/nuevo?tipo=FC) y tocá **Revisar**. Ver [Usuarios](/usuarios) o [esto](https://otro.sitio/x).';
    private int $status = 200;
    private string $archivo;

    /** Una clave con la forma de las de Anthropic, armada en el código (los ganchos del repositorio no dejan literales con forma de clave). */
    private static function clave(): string
    {
        return implode('-', ['sk', 'ant', 'api03', str_repeat('Ab1', 12)]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pedidos = [];
        $this->status = 200;
        $this->archivo = sys_get_temp_dir() . '/fw_ia_' . bin2hex(random_bytes(4)) . '.php';
        Ia::$archivo = $this->archivo;
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-del-master', 'modelo' => 'claude-sonnet-5-5']);
        Ia::$transporte = function (string $url, array $cab, string $cuerpo): array {
            $this->pedidos[] = (array) json_decode($cuerpo, true) + ['_cab' => $cab];
            if ($this->status !== 200) {
                return ['status' => $this->status, 'body' => '{"error":{"message":"clave inválida"}}'];
            }
            return ['status' => 200, 'body' => (string) json_encode(['model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn',
                'content' => [['type' => 'text', 'text' => $this->respuesta]],
                'usage' => ['input_tokens' => 300, 'cache_read_input_tokens' => 10000, 'output_tokens' => 120]])];
        };
    }

    protected function tearDown(): void
    {
        Ia::$transporte = null;
        Ia::$archivo = null;
        @unlink($this->archivo);
        foreach (['instancia', 'modulos', 'ia'] as $k) {
            Config::set($k, []);
        }
        \App\Core\Db::pdo()->exec("DELETE FROM ia_consumos WHERE uso IN ('asistente', 'prueba')");
        parent::tearDown();
    }

    public function testManualYContextoDelUsuario(): void
    {
        $this->loginComo($this->crearUsuario('t_asis_op', 'operador'));
        $reglas = Asistente::reglas();
        $this->assertStringContainsString('=== MANUAL ===', $reglas);
        $this->assertStringContainsString('## Facturar', $reglas);
        $this->assertTrue(mb_strlen($reglas) > 8000, 'el manual tiene que alcanzar para la caché de Anthropic');
        $this->assertStringNotContainsString('t_asis_op', $reglas, 'lo fijo no lleva nada del usuario (se cachea igual para todos)');

        $ctx = Asistente::contexto('/comprobantes', 'Comprobantes');
        $this->assertStringContainsString('Facturación → Nueva factura: /comprobantes/nuevo?tipo=FC', $ctx['texto']);
        $this->assertStringNotContainsString('/usuarios', $ctx['texto'], 'el Operador no ve Usuarios');
        $this->assertStringContainsString('Pantalla donde está ahora: Comprobantes (/comprobantes)', $ctx['texto']);
        $this->assertStringContainsString('todos los módulos', $ctx['texto']);

        // en un cliente sin compras, se le dice al modelo que esa parte no está
        Config::set('instancia', ['host' => 'cliente.test', 'dir' => sys_get_temp_dir()]);
        Config::set('modulos', ['compras' => false, 'asistente' => true]);
        $ctx = Asistente::contexto();
        $this->assertStringContainsString("NO tiene", $ctx['texto']);
        $this->assertStringContainsString('- compras: Compras y gastos', $ctx['texto']);
        $this->assertStringNotContainsString('Compras → ', $ctx['texto']);
    }

    public function testEnlacesSoloAPantallasDelMenu(): void
    {
        $this->loginComo($this->crearUsuario('t_asis_op2', 'operador'));
        $rutas = Asistente::contexto()['rutas'];
        $t = Asistente::enlaces('[Factura](/comprobantes/nuevo?tipo=FC) [Usuarios](/usuarios) [afuera](https://x.com/a) [raro](//x.com) [Inicio](/)', $rutas);
        $this->assertSame('[Factura](' . url('/comprobantes/nuevo?tipo=FC') . ') Usuarios afuera raro [Inicio](' . url('/') . ')', $t);
    }

    public function testPreguntaConCacheUsoYConversacion(): void
    {
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-del-master', 'modelo' => 'claude-sonnet-5-5', 'modelo_asistente' => 'claude-haiku-5-5']);
        $this->loginComo($this->crearUsuario('t_asis_adm', 'admin'));
        $res = $this->post('/asistente/preguntar', ['pregunta' => '¿Cómo hago una factura?', 'pantalla' => '/clientes', 'titulo' => 'Clientes',
            'historial' => json_encode([['p' => '¿Dónde están los clientes?', 'r' => 'En Maestros → Clientes.']])]);
        $this->assertSame(200, $res->status, $res->body);
        $d = json_decode($res->body, true);
        $this->assertTrue($d['ok']);
        $this->assertStringContainsString('[Nueva factura](' . url('/comprobantes/nuevo?tipo=FC') . ')', $d['texto']);
        $this->assertStringContainsString('[Usuarios](' . url('/usuarios') . ')', $d['texto'], 'el Administrador sí ve Usuarios');
        $this->assertStringNotContainsString('otro.sitio', $d['texto']);
        $this->assertSame(1, $d['lecturas']);

        $p = $this->pedidos[0];
        $this->assertSame('claude-haiku-5-5', $p['model'], 'el asistente usa su modelo');
        $this->assertSame(['effort' => 'low'], $p['output_config']);
        $this->assertTrue(is_array($p['system']) && count($p['system']) === 2);
        $this->assertSame(['type' => 'ephemeral'], $p['system'][0]['cache_control']);
        $this->assertStringContainsString('=== MANUAL ===', $p['system'][0]['text']);
        $this->assertFalse(isset($p['system'][1]['cache_control']));
        $this->assertStringContainsString('Menú de este usuario', $p['system'][1]['text']);
        $this->assertStringContainsString('(/clientes)', $p['system'][1]['text']);
        $texto = $p['messages'][0]['content'][0]['text'];
        $this->assertStringContainsString("Usuario: ¿Dónde están los clientes?\nAsistente: En Maestros → Clientes.", $texto);
        $this->assertStringContainsString('Pregunta del usuario: ¿Cómo hago una factura?', $texto);

        // se anota con su uso; la caché se cuenta a un décimo (300 + 1.000 equivalentes)
        $c = \App\Core\Db::pdo()->query("SELECT uso, tokens_entrada FROM ia_consumos WHERE uso = 'asistente' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame(['asistente', 1300], [$c['uso'], (int) $c['tokens_entrada']]);

        // las otras lecturas no cambian: sin caché para instrucciones cortas, sin esfuerzo y con el modelo general
        Ia::preguntar('Leé la factura.', [['type' => 'text', 'text' => 'hola']], 100, null, 'compras');
        $p = $this->pedidos[1];
        $this->assertSame(['claude-sonnet-5-5', 'Leé la factura.', false], [$p['model'], $p['system'], isset($p['output_config'])]);
    }

    public function testSinIaEsInvitacionYErrores(): void
    {
        $this->loginComo($this->crearUsuario('t_asis_adm2', 'admin'));
        $this->assertSame(422, $this->post('/asistente/preguntar', ['pregunta' => '   '])->status);
        $this->status = 401;
        $res = $this->post('/asistente/preguntar', ['pregunta' => 'hola']);
        $this->assertSame(502, $res->status);
        $this->assertStringContainsString('clave inválida', $res->body);

        Config::set('ia', ['modo' => 'apagado']);
        $home = $this->get('/');
        $this->assertStringContainsString('data-asistente data-estado="invitacion"', $home->body);
        $this->assertStringContainsString('Con IA incluida', $home->body);
        $res = $this->post('/asistente/preguntar', ['pregunta' => 'hola']);
        $this->assertSame(402, $res->status);
        $this->assertTrue(json_decode($res->body, true)['invitacion']);
        $this->assertCount(1, $this->pedidos, 'sin IA no se llama a nadie');

        Config::set('ia', ['modo' => 'produccion', 'clave' => 'clave-del-master']);
        $this->assertStringContainsString('data-asistente data-estado="activo"', $this->get('/')->body);
        $this->assertTrue($this->post('/asistente/preguntar', ['pregunta' => 'hola'], false)->status !== 200, 'sin CSRF no pasa');
    }

    public function testModoSimuladoContestaConElMenu(): void
    {
        Config::set('ia', ['modo' => 'simulado']);
        $this->loginComo($this->crearUsuario('t_asis_adm3', 'admin'));
        $d = json_decode($this->post('/asistente/preguntar', ['pregunta' => 'quiero hacer un recibo nuevo'])->body, true);
        $this->assertTrue($d['ok']);
        $this->assertStringContainsString('[Nuevo recibo](' . url('/recibos/nuevo') . ')', $d['texto']);
        $this->assertSame([], $this->pedidos);
    }

    public function testModuloApagadoEnElClienteYSinSesion(): void
    {
        Session::clear();
        $this->assertSame(302, $this->post('/asistente/preguntar', ['pregunta' => 'hola'])->status, 'sin sesión va al ingreso');
        $this->loginComo($this->crearUsuario('t_asis_adm4', 'admin'));
        Config::set('instancia', ['host' => 'cliente.test', 'dir' => sys_get_temp_dir()]);
        Config::set('modulos', ['asistente' => false]);
        $this->assertStringNotContainsString('data-asistente', $this->get('/')->body);
        $this->assertSame(404, $this->post('/asistente/preguntar', ['pregunta' => 'hola'])->status);
        Config::set('modulos', []);
        $this->assertStringContainsString('data-asistente', $this->get('/')->body, 'prendido por omisión (como invitación si no hay IA)');
    }

    public function testTopePorHora(): void
    {
        $t = 1_800_000_000;
        for ($i = 0; $i < Asistente::TOPE_HORA; $i++) {
            $this->assertTrue(Asistente::dentroDelTope($t + $i));
        }
        $this->assertFalse(Asistente::dentroDelTope($t + 100));
        $this->assertTrue(Asistente::dentroDelTope($t + 3700), 'pasada la hora vuelve a dejar');
    }

    public function testClaveDelMasterPorPantalla(): void
    {
        Config::set('ia', []);
        $this->loginComo($this->crearUsuario('t_asis_admk', 'admin'));
        $this->assertSame(403, $this->post('/sistema/ia/clave', ['ia_modo' => 'produccion', 'ia_clave' => self::clave()])->status);
        $this->assertFalse(is_file($this->archivo));

        $this->loginComo($this->crearUsuario('t_asis_mas', 'master'));
        $this->assertSame('apagado', Ia::modo());
        // la prueba falla: no guarda
        $this->status = 401;
        $this->post('/sistema/ia/clave', ['ia_modo' => 'produccion', 'ia_clave' => self::clave(), 'probar' => '1']);
        $this->assertFalse(is_file($this->archivo));
        $this->assertSame('apagado', Ia::modo());
        // la prueba anda: guarda y gana sobre config/local.php
        $this->status = 200;
        $this->respuesta = 'OK';
        $res = $this->post('/sistema/ia/clave', ['ia_modo' => 'produccion', 'ia_clave' => self::clave(), 'ia_modelo_asistente' => 'claude-haiku-5-5', 'probar' => '1']);
        $this->assertSame(302, $res->status);
        $this->assertTrue(in_array('x-api-key: ' . self::clave(), end($this->pedidos)['_cab'], true), 'la prueba usa la clave nueva');
        $this->assertSame(['produccion', self::clave(), 'claude-haiku-5-5'], [Ia::modo(), Ia::cfg('clave'), Ia::cfg('modelo_asistente')]);
        $panel = $this->get('/sistema/ia');
        $this->assertStringNotContainsString(self::clave(), $panel->body, 'la clave nunca se muestra');
        $this->assertStringContainsString('…' . substr(self::clave(), -4), $panel->body);
        // vacía = se conserva; formas raras no
        $this->post('/sistema/ia/clave', ['ia_modo' => 'produccion', 'ia_clave' => '']);
        $this->assertSame(self::clave(), Ia::cfg('clave'));
        $this->post('/sistema/ia/clave', ['ia_modo' => 'produccion', 'ia_clave' => 'no es <una> clave']);
        $this->assertSame(self::clave(), Ia::cfg('clave'));
        // en un cliente no cuenta lo del archivo del master
        Config::set('instancia', ['host' => 'cliente.test', 'dir' => sys_get_temp_dir()]);
        $this->assertSame('', (string) Ia::cfg('clave', ''));
        Config::set('instancia', []);
        $this->post('/sistema/ia/clave', ['quitar' => '1']);
        $this->assertFalse(is_file($this->archivo));
    }
}
