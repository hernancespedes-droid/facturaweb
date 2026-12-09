<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Menu;
use App\Modules\Instancias\InstanciasService;
use App\Modules\Sistema\NombresMenu;

/** Sistema → Nombres del menú (0.84.0, D-218): el Master cambia los nombres del menú para todos o para un cliente; ruta y permiso no cambian. */
final class NombresMenuTest extends DbTestCase
{
    private const HOST = 'tmenu.prueba.test';
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/fw_menu_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/clientes/storage/instancias/' . self::HOST, 0775, true);
        mkdir($this->tmp . '/master', 0775, true);
        file_put_contents($this->tmp . '/clientes/VERSION', "0.83.0\n");
        file_put_contents($this->tmp . '/clientes/storage/instancias/' . self::HOST . '/config.php', "<?php\nreturn " . var_export(['db' => ['name' => 'x'], 'modulos' => ['compras' => true]], true) . ";\n");
        file_put_contents($this->tmp . '/clientes/storage/instancias/' . self::HOST . '/info.json', json_encode(['nombre' => 'Ferretería Prueba']));
        Config::set('panel', ['carpeta_clientes' => $this->tmp . '/clientes']);
        Menu::$archivoTodos = $this->tmp . '/master/_menu.php';
        NombresMenu::$archivos = [Menu::$archivoTodos, $this->tmp . '/clientes/storage/instancias/_menu.php'];
        Menu::olvidarNombres();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
        Menu::$archivoTodos = null;
        NombresMenu::$archivos = null;
        foreach (['instancia', 'panel', 'menu_nombres'] as $k) {
            Config::set($k, []);
        }
        Menu::olvidarNombres();
        parent::tearDown();
    }

    private function configCliente(): array
    {
        return InstanciasService::config(self::HOST);
    }

    public function testSoloElMasterYSoloEnLaPrincipal(): void
    {
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $this->assertSame(403, $this->get('/sistema/menu-nombres')->status);
        $this->assertSame(403, $this->post('/sistema/menu-nombres', ['opciones' => ['clientes' => 'Socios']])->status);
        $this->assertFalse(Menu::visible('menu_nombres'));
        $this->assertFalse(is_file(Menu::archivoTodos()));

        $this->loginComo($this->crearUsuario('t_mas', 'master'));
        $res = $this->get('/sistema/menu-nombres');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Solo para Ferretería Prueba', $res->body);
        $this->assertStringContainsString('versión 0.83.0', $res->body, 'avisa que los clientes todavía no tienen la versión que lo muestra');
        $this->assertStringNotContainsString('opciones[instancias]', $res->body, 'lo que solo ve el master no se ofrece');
        $this->assertTrue(Menu::visible('menu_nombres'));
        $this->assertSame(404, $this->post('/sistema/menu-nombres', ['host' => 'otro.prueba.test'])->status);

        Config::set('instancia', ['host' => self::HOST, 'dir' => $this->tmp]);
        $this->assertSame(403, $this->get('/sistema/menu-nombres')->status, 'dentro de un cliente no existe');
        $this->assertFalse(Menu::visible('menu_nombres'));
    }

    public function testParaTodosCambiaSoloElTexto(): void
    {
        $this->loginComo($this->crearUsuario('t_mas', 'master'));
        $antes = Menu::opciones()['comprobantes_fc'];
        $this->assertRedirect('/sistema/menu-nombres', $this->post('/sistema/menu-nombres', [
            'opciones' => ['comprobantes_fc' => "  Facturar\r\n  ya ", 'clientes' => 'Clientes', 'instancias' => 'Otro', 'inventada' => 'X', 'recibos' => str_repeat('a', 90)],
            'grupos' => ['Facturación' => 'Ventas', 'Maestros' => ''],
        ]));
        foreach (NombresMenu::$archivos as $f) {
            $g = require $f;
            $this->assertSame(['comprobantes_fc' => 'Facturar ya', 'recibos' => str_repeat('a', 60)], $g['opciones'], 'sin saltos, sin los iguales al original, sin claves ajenas ni del master; en las dos carpetas');
            $this->assertSame(['Facturación' => 'Ventas'], $g['grupos']);
        }
        Menu::olvidarNombres();
        $o = Menu::opciones()['comprobantes_fc'];
        $this->assertSame('Facturar ya', $o['texto']);
        $this->assertSame([$antes['ruta'], $antes['permiso'], $antes['grupo']], [$o['ruta'], $o['permiso'], $o['grupo']], 'ruta, permiso y grupo no cambian');
        $this->assertSame('Ventas', Menu::nombreGrupo('Facturación'));
        $this->assertSame('Nueva factura', Menu::originales()['comprobantes_fc']['texto']);
        $home = $this->get('/')->body;
        $this->assertStringContainsString('Facturar ya', $home);
        $this->assertStringContainsString('>Ventas<', $home);

        // vacío = vuelve al original
        $this->post('/sistema/menu-nombres', ['opciones' => ['comprobantes_fc' => ''], 'grupos' => []]);
        Menu::olvidarNombres();
        $this->assertSame('Nueva factura', Menu::texto('comprobantes_fc'));
        $this->assertSame('Facturación', Menu::nombreGrupo('Facturación'));
    }

    public function testUnClienteGanaSobreTodos(): void
    {
        $this->loginComo($this->crearUsuario('t_mas', 'master'));
        $this->post('/sistema/menu-nombres', ['opciones' => ['comprobantes_fc' => 'Facturar', 'recibos_nuevo' => 'Cobrar']]);
        $this->assertRedirect('/sistema/menu-nombres?host=' . self::HOST, $this->post('/sistema/menu-nombres', [
            'host' => self::HOST,
            'opciones' => ['comprobantes_fc' => 'Facturar', 'recibos_nuevo' => 'Cobrar a un cliente', 'clientes' => 'Socios'],
            'grupos' => ['Maestros' => 'Fichas'],
        ]));
        $c = $this->configCliente();
        $this->assertSame(['clientes' => 'Socios', 'recibos_nuevo' => 'Cobrar a un cliente'], $c['menu_nombres']['opciones'], 'lo igual a «para todos» no se repite');
        $this->assertSame(['compras' => true], $c['modulos'], 'el resto del config queda igual');
        $res = $this->get('/sistema/menu-nombres', ['host' => self::HOST]);
        $this->assertStringContainsString('Para todos: «Facturar»', $res->body);
        $this->assertStringContainsString('value="Socios"', $res->body);

        // dentro del cliente: su config manda, después «para todos», después el original
        Config::set('menu_nombres', $c['menu_nombres']);
        Menu::olvidarNombres();
        $this->assertSame('Cobrar a un cliente', Menu::texto('recibos_nuevo'));
        $this->assertSame('Facturar', Menu::texto('comprobantes_fc'));
        $this->assertSame('Socios', Menu::texto('clientes'));
        $this->assertSame('Fichas', Menu::nombreGrupo('Maestros'));
        $this->assertSame('Artículos', Menu::texto('articulos'));

        // todo vacío: se saca la sección del config
        $this->post('/sistema/menu-nombres', ['host' => self::HOST, 'opciones' => [], 'grupos' => []]);
        $this->assertFalse(isset($this->configCliente()['menu_nombres']));
    }

    public function testArchivoRotoNoDejaSinMenu(): void
    {
        file_put_contents(Menu::archivoTodos(), "<?php\nreturn 'no es un arreglo';\n");
        Menu::olvidarNombres();
        $this->assertSame('Nueva factura', Menu::texto('comprobantes_fc'));
    }
}
