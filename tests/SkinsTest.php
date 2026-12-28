<?php
declare(strict_types=1);

namespace Tests;

use App\App;
use App\Core\Config;
use App\Core\Db;
use App\Modules\Configuracion\Apariencia;
use App\Modules\Configuracion\Configuracion;
use App\Modules\Configuracion\Skins;
use App\Modules\Instancias\InstanciasService;
use App\Modules\Pwa\Iconos;

/** Elegir el skin (0.92.0, D-251): Original, Talonario o En vivo, con los límites que ponga el master. */
final class SkinsTest extends DbTestCase
{
    private const HOST = 'tskins.prueba.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        @unlink(InstanciasService::raiz() . '/' . self::HOST . '/config.php');
        @rmdir(InstanciasService::raiz() . '/' . self::HOST);
        parent::tearDown();
    }

    private function limpiar(): void
    {
        Db::pdo()->exec("DELETE FROM configuracion WHERE clave IN ('apariencia.menu', 'apariencia.skin')");
        Db::pdo()->exec("UPDATE configuracion SET valor = '' WHERE clave = 'apariencia.color'");
        Config::set('skins', null);
        Config::set('instancia', []);
        Configuracion::reset();
        Apariencia::reset();
    }

    private function elegir(string $skin, array $mas = []): int
    {
        return $this->post('/configuracion/apariencia', ['nombre' => '', 'logo_en_pantalla' => '1', 'skin' => $skin] + $mas)->status;
    }

    public function testSonTresYCadaUnoTieneTodoLoSuyo(): void
    {
        $this->assertSame(['original', 'talonario', 'vivo'], array_keys(Skins::LISTA));
        $comun = (string) file_get_contents(App::root() . '/public/assets/skins/comun.css');
        preg_match_all('/var\((--[\w-]+)/', $comun, $usadas);
        foreach (Skins::LISTA as $k => $s) {
            $this->assertTrue(is_file(App::root() . '/public/assets/skins/' . $k . '.webp'), "muestra de $k");
            $css = (string) file_get_contents(App::root() . '/public/' . $s['css']);
            foreach (array_unique($usadas[1]) as $v) {
                $this->assertStringContainsString($v . ':', $css, "comun.css usa $v y $k no la tiene");
            }
            preg_match_all('/url\("([^"]+)"\)/', $css, $fuentes);
            foreach ($fuentes[1] as $f) {
                $this->assertTrue(is_file(dirname(App::root() . '/public/' . $s['css']) . '/' . $f), "$k: falta $f");
            }
        }
    }

    /** Las pantallas de antes de En vivo mandan los mismos datos: un campo nuevo hay que sumarlo en las dos. */
    public function testLasPantallasClasicasTienenLosMismosCampos(): void
    {
        $campos = static function (string $f): array {
            preg_match_all('/name="([^"]+)"/', (string) file_get_contents(App::root() . '/views/' . $f . '.php'), $m);
            $c = array_values(array_diff(array_unique($m[1]), ['como_paga'])); // «¿Cómo paga?» es solo de En vivo: en las otras se elige al revisar
            sort($c);
            return $c;
        };
        foreach (['comprobantes/form', 'comprobantes/_item', 'comprobantes/revisar', 'comprobantes/index'] as $v) {
            $this->assertSame($campos($v), $campos('clasico/' . $v), $v . ': los campos de views/clasico tienen que ser los mismos');
        }
    }

    public function testElegirloCambiaElSistemaParaTodos(): void
    {
        $this->loginComo($this->crearUsuario('t_skin_adm', 'admin'));
        $this->assertSame('vivo', Skins::actual(), 'el master arranca con En vivo');
        $h = $this->get('/configuracion')->body;
        foreach (['Original', 'Talonario', 'En vivo'] as $n) {
            $this->assertStringContainsString('<b>' . $n . '</b>', $h);
        }

        $this->assertSame(302, $this->elegir('original'));
        $this->loginComo($this->crearUsuario('t_skin_op', 'operador'));
        $h = $this->get('/')->body;
        $this->assertStringContainsString('assets/skins/original.css', $h);
        $this->assertStringNotContainsString('assets/app.css', $h);
        $this->assertStringContainsString('<body class="menu-horizontal">', $h, 'el original trae el menú arriba');
        $this->assertStringNotContainsString('barra-movil', $h);
        $this->assertStringNotContainsString('menu-r', $h);
        $h = $this->get('/comprobantes/nuevo', ['tipo' => 'FC'])->body;
        $this->assertStringNotContainsString('data-h-items', $h, 'sin la hoja al costado');
        $this->assertStringContainsString('data-carga', $h);
        $this->assertSame('#2f6bff', Iconos::colorFondo());
        $this->assertStringContainsString('assets/skins/original.css', $this->get('/login')->body . $h);
        $this->assertSame(403, $this->elegir('talonario'), 'solo quien administra la configuración');

        $this->loginComo($this->crearUsuario('t_skin_adm2', 'admin'));
        $this->assertSame(302, $this->elegir('talonario'));
        $this->assertStringContainsString('assets/skins/talonario.css', $this->get('/')->body);
        $this->assertSame(302, $this->elegir('vivo'));
        $this->assertStringContainsString('data-h-items', $this->get('/comprobantes/nuevo', ['tipo' => 'FC'])->body);
        $this->assertStringContainsString('<body class="menu-lateral menu-contraido">', $this->get('/')->body, 'nunca eligió menú: sigue al skin');
    }

    public function testElMenuElegidoNoCambiaConElSkin(): void
    {
        $this->loginComo($this->crearUsuario('t_skin_menu', 'admin'));
        $this->assertSame(302, $this->elegir('original', ['menu' => 'lateral']));
        $this->assertStringContainsString('<body class="menu-lateral">', $this->get('/')->body, 'en el original el lateral arranca abierto');
        $this->assertSame(302, $this->elegir('talonario'));
        $this->assertSame('lateral', Apariencia::menu());
    }

    public function testUnClienteQueYaExistiaSigueConElOriginalHastaQueElija(): void
    {
        Config::set('instancia', ['host' => self::HOST]);
        $this->assertSame('original', Skins::actual());
        $this->assertSame('horizontal', Apariencia::menu());
        $this->loginComo($this->crearUsuario('t_skin_cli', 'admin'));
        $this->assertSame(302, $this->elegir('vivo'));
        $this->assertSame(['vivo', 'lateral'], [Skins::actual(), Apariencia::menu()]);
    }

    public function testElMasterLimitaLosQueVeElCliente(): void
    {
        Config::set('instancia', ['host' => self::HOST]);
        Config::set('skins', ['talonario', 'vivo', 'inventado']);
        $this->assertSame(['talonario', 'vivo'], Skins::permitidos());
        $this->assertSame('talonario', Skins::actual(), 'el original no está permitido: el primero de los que sí');
        $this->loginComo($this->crearUsuario('t_skin_lim', 'admin'));
        $h = $this->get('/configuracion')->body;
        $this->assertStringNotContainsString('name="skin" value="original"', $h);
        $this->assertStringContainsString('name="skin" value="vivo"', $h);
        $this->assertSame(422, $this->elegir('original'), 'mandado a mano tampoco');
        $this->assertSame(302, $this->elegir('vivo'));

        Config::set('skins', ['talonario']); // uno solo: queda fijo aunque antes hubiera elegido otro
        $this->assertSame('talonario', Skins::actual());
        $this->assertStringNotContainsString('name="skin"', $this->get('/configuracion')->body);
        $this->assertSame(302, $this->post('/configuracion/apariencia', ['nombre' => '', 'logo_en_pantalla' => '1'])->status, 'lo demás se sigue guardando');
    }

    public function testAdministrarGuardaElLimiteEnLaConfigDelCliente(): void
    {
        $dir = InstanciasService::raiz() . '/' . self::HOST;
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/config.php', "<?php\nreturn " . var_export(['app' => ['url' => 'https://x.test']], true) . ";\n");
        $guardar = static fn (array $d): array => InstanciasService::editar(self::HOST, ['afip_modo' => 'interno', 'suscripcion' => 'activa'] + $d);
        $lista = static fn (): mixed => InstanciasService::config(self::HOST)['skins'] ?? null;

        $this->assertSame([], $guardar(['skins_enviados' => '1', 'skins' => ['original' => '1', 'talonario' => '1']]));
        $this->assertSame(['original', 'talonario'], $lista());
        $this->assertSame([], $guardar([]), 'un formulario viejo no lo toca');
        $this->assertSame(['original', 'talonario'], $lista());
        $this->assertSame(['skins'], array_keys($guardar(['skins_enviados' => '1'])), 'ninguno tildado es un error');
        $this->assertSame([], $guardar(['skins_enviados' => '1', 'skins' => ['original' => '1', 'talonario' => '1', 'vivo' => '1']]));
        $this->assertNull($lista(), 'los tres = sin límite');
        $this->assertSame('https://x.test', InstanciasService::config(self::HOST)['app']['url'] ?? null);
    }

    public function testElColorPropioSeLeeEnCadaSkin(): void
    {
        $this->loginComo($this->crearUsuario('t_skin_color', 'admin'));
        foreach (Skins::LISTA as $k => $s) {
            $this->assertSame(302, $this->elegir($k, ['color_propio' => '1', 'color' => '#c0392b']));
            preg_match_all('/--brand-2:(#[0-9a-f]{6})/', Apariencia::estilo(), $m);
            $this->assertTrue(Apariencia::contraste($m[1][0], $s['oscuro']) >= 4.5 && Apariencia::contraste($m[1][1], $s['claro']) >= 4.5, $k);
        }
    }
}
