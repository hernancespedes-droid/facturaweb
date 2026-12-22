<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Mailer;
use App\Core\Menu;
use App\Http\Request;
use App\Http\Response;
use App\Modules\MailsClientes\ArmadorMail;
use App\Modules\MailsClientes\Destinatarios;
use App\Modules\MailsClientes\EnviosService;

/** Mails a clientes (0.89.0, D-243…D-248): a quién va, cómo se arma, la cola, el tope por hora, las fallas y la baja. */
final class MailsClientesTest extends ComprobantesTestCase
{
    private EnviosService $envios;
    /** @var resource|null */
    private $smtp = null;
    private string $dir = '';
    /** @var string[] */
    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $pdo = Db::pdo();
        // los demás clientes de la base de pruebas no tienen mail; estos sí
        $pdo->exec("INSERT INTO clientes (codigo, razon_social, iva, forma_pago, emailfc, emaillis, activo) VALUES
            (990011, 'T ANA', 3, 1, 'Ana@Prueba.com; compras@prueba.com', NULL, 1),
            (990012, 'T BETO', 3, 1, NULL, 'beto@prueba.com', 1),
            (990013, 'T CARLA (MISMO MAIL QUE ANA)', 3, 1, 'ana@prueba.com', NULL, 1),
            (990014, 'T SIN MAIL', 3, 1, 'no tiene', NULL, 1),
            (990015, 'T INACTIVO', 3, 1, 'inactivo@prueba.com', NULL, 0)");
        $this->envios = new EnviosService();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->smtp)) {
            proc_terminate($this->smtp);
            proc_close($this->smtp);
        }
        foreach ([...(glob($this->dir . '/*') ?: []), ...$this->temporales] as $f) {
            if ($this->dir !== '' || in_array($f, $this->temporales, true)) {
                @unlink($f);
            }
        }
        if ($this->dir !== '') {
            rmdir($this->dir);
        }
        $this->limpiar();
        Config::load(require dirname(__DIR__) . '/config/config.php');
        parent::tearDown();
    }

    private function limpiar(): void
    {
        foreach (['envios_mail', 'envios_mail_archivos', 'envios_mail_destinos', 'mails_bajas'] as $t) {
            Db::pdo()->exec("DELETE FROM {$t}");
        }
        Db::pdo()->exec("UPDATE configuracion SET valor = '100' WHERE clave = 'mails_clientes.por_hora'");
        \App\Modules\Configuracion\Configuracion::reset();
    }

    private function servidor(): void
    {
        $this->dir = sys_get_temp_dir() . '/fw_varios_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $puerto = random_int(20000, 40000);
        $this->smtp = proc_open([PHP_BINARY, __DIR__ . '/fixtures/smtp_varios.php', (string) $puerto, $this->dir], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertSame("LISTO\n", fgets($pipes[1]));
        Config::set('mail', ['host' => '127.0.0.1', 'port' => $puerto, 'secure' => '', 'user' => 'u', 'pass' => 'c', 'from' => 'ventas@empresa.com', 'from_name' => 'Empresa']);
    }

    /** @return string[] */
    private function recibidos(): array
    {
        return array_map(static fn (string $f): string => (string) preg_replace('/^\d+-|\.eml$/', '', basename($f)), glob($this->dir . '/*.eml') ?: []);
    }

    private function facturar(int $cliente, string $fecha, string $tipo = 'FC', string $estado = ''): void
    {
        static $n = 0;
        Db::pdo()->prepare('INSERT INTO subdiario (fecha, tipo, letra, sucursal, comprobante, cliente, estado) VALUES (?, ?, ?, 99, ?, ?, ?)')->execute([$fecha, $tipo, $tipo === 'PR' ? 'X' : 'B', ++$n, $cliente, $estado]);
    }

    /** @return array<string,mixed> un archivo subido */
    private function subida(string $nombre, string $bin): array
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'fw_mc_');
        file_put_contents($f, $bin);
        $this->temporales[] = $f;
        return ['name' => $nombre, 'type' => '', 'tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bin)];
    }

    private function imagen(string $formato, int $w = 1600, int $h = 3200): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, (int) imagecolorallocate($im, 200, 30, 60));
        ob_start();
        $formato === 'webp' ? imagewebp($im) : ($formato === 'png' ? imagepng($im) : imagejpeg($im));
        return (string) ob_get_clean();
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $files */
    private function borrador(array $post = [], array $files = []): int
    {
        $r = $this->envios->guardar(null, $post + ['asunto' => 'Novedades para {cliente}', 'texto' => 'Hola {cliente}', 'destino' => 'F', 'desde' => '01/12/2026', 'hasta' => '31/12/2026'], $files, 0);
        $this->assertSame([], $r['errores']);
        return (int) $r['id'];
    }

    public function testAQuienVa(): void
    {
        $this->facturar(990011, '2026-12-01');
        $this->facturar(990011, '2026-12-31');
        $this->facturar(990012, '2026-11-30');
        $this->facturar(990013, '2026-12-10', 'FC', 'A'); // anulada
        $this->facturar(990014, '2026-12-10');
        $this->facturar(990015, '2026-12-10');
        $e = ['destino' => 'F', 'desde' => '2026-12-01', 'hasta' => '2026-12-31', 'con_presupuestos' => 0];
        $q = Destinatarios::buscar($e);
        $this->assertSame([['codigo' => 990011, 'nombre' => 'T ANA', 'mails' => ['ana@prueba.com', 'compras@prueba.com'], 'ultima' => '2026-12-31']], $q['clientes'], 'los bordes del período entran, una vez cada cliente');
        $this->assertSame([990014], array_column($q['sin_mail'], 'codigo'));

        $this->facturar(990012, '2026-12-15', 'PR');
        $this->assertCount(1, Destinatarios::buscar($e)['clientes']);
        $this->assertSame([990011, 990012], array_column(Destinatarios::buscar(['con_presupuestos' => 1] + $e)['clientes'], 'codigo'), 'con presupuestos; sin mail de facturas usa el de resúmenes');

        $todos = Destinatarios::buscar(['destino' => 'T'] + $e)['clientes'];
        $this->assertSame([990011, 990012, 990013], array_values(array_filter(array_column($todos, 'codigo'), static fn (int $c): bool => $c >= 990011)), 'todos los activos con mail');
        $this->assertSame(['ana@prueba.com', 'compras@prueba.com', 'beto@prueba.com'], array_keys(Destinatarios::direcciones($todos, [])), 'cada dirección una sola vez');
        $this->assertSame(['beto@prueba.com', 'ana@prueba.com'], array_keys(Destinatarios::direcciones($todos, [990011])));

        $this->envios->cargarBaja('ANA@prueba.com', 0);
        $q = Destinatarios::buscar(['destino' => 'T'] + $e);
        $this->assertSame(['compras@prueba.com'], $q['clientes'][0]['mails']);
        $this->assertSame([990013], array_column($q['bajas'], 'codigo'));
    }

    public function testValidaLoCargado(): void
    {
        $mal = fn (array $p, array $f = []): array => $this->envios->guardar(null, $p + ['asunto' => 'A', 'texto' => 'T', 'destino' => 'T'], $f, 0)['errores'];
        $this->assertTrue(isset($mal(['asunto' => ' '])['asunto']));
        $this->assertTrue(isset($mal(['texto' => ''])['texto']), 'sin texto ni imagen');
        $this->assertTrue(isset($mal(['responder_a' => 'x'])['responder_a']));
        $this->assertTrue(isset($mal(['destino' => 'F', 'desde' => '', 'hasta' => ''])['desde']));
        $this->assertTrue(isset($mal(['destino' => 'F', 'desde' => '02/12/2026', 'hasta' => '01/12/2026'])['desde']));
        $this->assertTrue(isset($mal([], ['imagen' => $this->subida('x.jpg', '<?php echo 1;')])['imagen']));
        $this->assertTrue(isset($mal([], ['adjuntos' => $this->subida('virus.exe', 'MZ')])['adjuntos']));
        $this->assertTrue(isset($mal([], ['adjuntos' => $this->subida('lista.pdf', 'no es un pdf')])['adjuntos'], ), 'la extensión no alcanza');
        $this->assertTrue(isset($mal([], ['adjuntos' => $this->subida('lista.pdf', '%PDF-' . str_repeat('x', EnviosService::MAX_BYTES_ADJUNTOS))])['adjuntos']));
        $this->assertSame(0, (int) $this->fila('SELECT COUNT(*) n FROM envios_mail')['n']);
    }

    public function testLaImagenWebpSaleAdentroDelMailComoJpg(): void
    {
        $this->servidor();
        $id = $this->borrador(['destino' => 'T', 'texto' => "Hola {cliente} <b>\nMirá https://empresa.com/x?a=1&b=2.", 'responder_a' => 'ventas2@empresa.com', 'publicidad' => '1'],
            ['imagen' => $this->subida('promo.webp', $this->imagen('webp')), 'adjuntos' => $this->subida('Catálogo ñ.pdf', '%PDF-1.4 prueba')]);
        $this->assertNull($this->envios->probar($id, 'yo@empresa.com'));
        $m = (string) file_get_contents($this->dir . '/001-yo@empresa.com.eml');
        $this->assertStringContainsString('Reply-To: ventas2@empresa.com', $m);
        $this->assertSame(1, preg_match('/^Subject: (.*)\r$/m', $m, $a));
        $this->assertSame('Publicidad: Novedades para Nombre del Cliente', $a[1]);
        $this->assertSame(1, preg_match('/multipart\/mixed.*multipart\/alternative.*text\/plain.*multipart\/related.*text\/html.*image\/jpeg.*application\/pdf/s', $m), 'la estructura que entienden Gmail y Outlook');
        $this->assertStringContainsString("Content-ID: <" . ArmadorMail::CID . ">\r\nContent-Disposition: inline", $m);
        $this->assertStringContainsString("filename*=UTF-8''Cat%C3%A1logo%20%C3%B1.pdf", $m);
        preg_match('/Content-Type: text\/html[^\r]*\r\n[^\r]*\r\n\r\n(.*?)\r\n--/s', $m, $h);
        $html = (string) base64_decode($h[1]);
        $this->assertStringContainsString('src="cid:' . ArmadorMail::CID . '"', $html);
        $this->assertStringContainsString('Hola Nombre del Cliente &lt;b&gt;<br>', $html);
        $this->assertStringContainsString('<a href="https://empresa.com/x?a=1&amp;b=2" ', $html, 'el punto final no es del enlace');
        preg_match('/Content-Disposition: inline[^\r]*\r\n\r\n(.*?)\r\n--/s', $m, $i);
        $info = getimagesizefromstring((string) base64_decode($i[1]));
        $this->assertSame([1200, 2400, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]], 'JPG de 1200 de ancho, aunque sea alta');
        $this->assertSame('B', $this->envios->obtener($id)['estado'], 'la prueba no manda nada a los clientes');
    }

    public function testModificarYCopiarConservanLosArchivos(): void
    {
        $id = $this->borrador([], ['imagen' => $this->subida('a.png', $this->imagen('png', 50, 50)), 'adjuntos' => $this->subida('a.pdf', '%PDF-1')]);
        $post = ['asunto' => 'Otro', 'texto' => '', 'destino' => 'T'];
        $this->assertSame([], $this->envios->guardar($id, $post, [], 0)['errores'], 'la imagen guardada alcanza');
        $e = $this->envios->obtener($id);
        $this->assertSame(['I', 'A'], array_column($e['archivos'], 'clase'));
        $this->assertTrue(isset($this->envios->guardar($id, $post + ['quitar' => [$e['archivos'][0]['id']]], [], 0)['errores']['texto']), 'sin imagen ni texto no');
        $nuevo = (int) $this->envios->copiar($id, 0);
        $c = $this->envios->obtener($nuevo);
        $this->assertSame(['Otro', 'T', 2], [$c['asunto'], $c['destino'], count($c['archivos'])]);
        $this->envios->guardar($nuevo, ['texto' => 'x'] + $post + ['quitar' => array_column($e['archivos'], 'id')], [], 0);
        $this->assertCount(2, $this->envios->obtener($id)['archivos'], 'no se tocan los archivos de otro mail');
        $this->assertTrue($this->envios->eliminarBorrador($nuevo));
        $this->assertSame(2, (int) $this->fila('SELECT COUNT(*) n FROM envios_mail_archivos')['n']);
    }

    private function lanzado(): int
    {
        $this->facturar(990011, '2026-12-05');
        $this->facturar(990012, '2026-12-05');
        $id = $this->borrador();
        $this->assertTrue($this->envios->lanzar($id, 3)['ok']);
        return $id;
    }

    public function testEnviaUnoPorDireccionYTermina(): void
    {
        $this->servidor();
        $id = $this->lanzado();
        $this->assertFalse($this->envios->lanzar($id, 3)['ok'], 'dos clics no lo mandan dos veces');
        $this->assertSame(3, $this->envios->progreso($id)['total']);
        $this->assertTrue(isset($this->envios->guardar($id, ['asunto' => 'x', 'texto' => 'x', 'destino' => 'T'], [], 0)['errores']['general']), 'enviado no se cambia');
        $this->assertFalse($this->envios->eliminarBorrador($id));
        $p = $this->envios->procesar($id, 2);
        $this->assertSame(['E', 2, 1], [$p['estado'], $p['enviados'], $p['pendientes']]);
        $this->assertSame('T', $this->envios->procesar($id)['estado']);
        $this->envios->procesar($id);
        $this->assertSame(['ana@prueba.com', 'compras@prueba.com', 'beto@prueba.com'], $this->recibidos());
        $m = (string) file_get_contents($this->dir . '/003-beto@prueba.com.eml');
        $this->assertStringContainsString('Subject: Novedades para T BETO', $m);
        $this->assertStringNotContainsString('ana@', $m, 'nadie ve a los demás');
        $token = (string) $this->fila("SELECT token FROM envios_mail_destinos WHERE mail = 'beto@prueba.com'")['token'];
        $this->assertSame(1, preg_match('#List-Unsubscribe: <https?://[^>]+/api/v1/mails/baja/' . $token . '>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click#', $m));
    }

    public function testSiLaListaCambioNoSale(): void
    {
        $this->servidor();
        $this->facturar(990011, '2026-12-05');
        $id = $this->borrador();
        $this->facturar(990012, '2026-12-06');
        $r = $this->envios->lanzar($id, 2);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('ahora son 3', $r['mensaje']);
        $this->envios->excluir($id, '[990011]');
        $this->assertTrue($this->envios->lanzar($id, 1)['ok'], 'los destildados no van');
        $this->assertSame(['beto@prueba.com'], array_column($this->envios->destinos($id), 'mail'));
    }

    public function testTopePorHoraPausaYBajaEnElMedio(): void
    {
        $this->servidor();
        Db::pdo()->exec("UPDATE configuracion SET valor = '1' WHERE clave = 'mails_clientes.por_hora'");
        \App\Modules\Configuracion\Configuracion::reset();
        $id = $this->lanzado();
        $p = $this->envios->procesar($id);
        $this->assertSame([1, 60, true], [$p['enviados'], $p['espera'] ?? 0, $p['tope'] ?? false]);
        Db::pdo()->exec('UPDATE envios_mail_destinos SET enviado_en = NOW() - INTERVAL 2 HOUR WHERE enviado_en IS NOT NULL');
        $this->assertTrue($this->envios->accion($id, 'pausar'));
        $this->assertSame(1, $this->envios->procesar($id)['enviados'], 'en pausa no sale nada');
        $this->envios->cargarBaja('compras@prueba.com', 0);
        $this->assertTrue($this->envios->accion($id, 'seguir'));
        $p = $this->envios->procesar($id);
        $this->assertSame([2, 1, 'T'], [$p['enviados'], $p['bajas'], $p['estado']], 'la baja vale aunque ya estuviera en la cola');
        $this->assertSame(['ana@prueba.com', 'beto@prueba.com'], $this->recibidos());
    }

    public function testFallas(): void
    {
        $this->servidor();
        Db::pdo()->exec("UPDATE clientes SET emailfc = 'rechazado@prueba.com' WHERE codigo = 990011");
        $this->facturar(990011, '2026-12-05');
        $this->facturar(990012, '2026-12-05');
        $id = $this->borrador();
        $this->envios->lanzar($id, 2);
        touch($this->dir . '/caido');
        $p = $this->envios->procesar($id);
        $this->assertSame(['P', 0, 2], [$p['estado'], $p['fallados'], $p['pendientes']], 'si la casilla no anda se frena y no se pierde ninguno');
        $this->assertStringContainsString('rechazó el usuario o la contraseña', $p['motivo']);
        unlink($this->dir . '/caido');
        $this->envios->accion($id, 'seguir');
        $p = $this->envios->procesar($id);
        $this->assertSame(['T', 1, 1], [$p['estado'], $p['enviados'], $p['fallados']], 'uno malo no frena a los demás');

        Db::pdo()->exec("UPDATE envios_mail_destinos SET mail = 'ahora@prueba.com' WHERE estado = 'F'");
        $this->assertTrue($this->envios->accion($id, 'reintentar'));
        $this->envios->procesar($id);
        $this->assertSame(['beto@prueba.com', 'ahora@prueba.com'], $this->recibidos(), 'reintentar no repite los que ya salieron');

        $this->envios->accion($id, 'reintentar');
        Db::pdo()->exec("UPDATE envios_mail_destinos SET estado = 'V' WHERE mail = 'ahora@prueba.com'"); // se cortó el servidor en la mitad
        $this->envios->procesar($id);
        $this->assertCount(2, $this->recibidos(), 'lo que quedó a medias no se repite solo');
        $this->assertStringContainsString('puede haber llegado', (string) $this->fila("SELECT error FROM envios_mail_destinos WHERE mail = 'ahora@prueba.com'")['error']);
    }

    public function testMuchasFallasSeguidasFrenan(): void
    {
        $this->servidor();
        $mails = implode('; ', array_map(static fn (int $i): string => "rechazado{$i}@prueba.com", range(1, 8)));
        Db::pdo()->prepare('UPDATE clientes SET emailfc = ? WHERE codigo = 990011')->execute([$mails]);
        $this->facturar(990011, '2026-12-05');
        $id = $this->borrador();
        $this->envios->lanzar($id, 8);
        $p = $this->envios->procesar($id, 20);
        $this->assertSame(['P', EnviosService::FALLAS_PARA_PAUSAR, 3], [$p['estado'], $p['fallados'], $p['pendientes']]);
    }

    public function testDosPantallasNoMandanALaVez(): void
    {
        $this->servidor();
        $id = $this->lanzado();
        $otra = new \PDO('mysql:host=' . env('DB_HOST') . ';port=' . env('DB_PORT') . ';dbname=facturaweb_test', (string) env('DB_USER'), (string) env('DB_PASS'));
        $otra->query("SELECT GET_LOCK('fw_mails:" . md5('facturaweb_test') . "', 0)")->fetchAll();
        $p = $this->envios->procesar($id);
        $this->assertSame([0, 10], [$p['enviados'], $p['espera'] ?? 0]);
        $otra->query("SELECT RELEASE_LOCK('fw_mails:" . md5('facturaweb_test') . "')")->fetchAll();
        $this->assertSame(3, $this->envios->procesar($id)['enviados']);
    }

    public function testBajaDesdeElMail(): void
    {
        $this->servidor();
        $id = $this->lanzado();
        $token = (string) $this->fila("SELECT token FROM envios_mail_destinos WHERE mail = 'beto@prueba.com'")['token'];
        $res = $this->get('/mails/baja/' . $token);
        $this->assertSame(200, $res->status, 'sin sesión');
        $this->assertStringContainsString('beto@prueba.com', $res->body);
        $this->assertCount(0, $this->envios->bajas(), 'abrir el enlace no da de baja (los antivirus lo abren solos)');
        $this->assertSame(200, $this->post('/api/v1/mails/baja/' . $token, ['List-Unsubscribe' => 'One-Click'], false)->status, 'el botón de Gmail no trae el token del formulario');
        $this->post('/api/v1/mails/baja/' . $token, [], false);
        $this->assertSame(['beto@prueba.com'], array_column($this->envios->bajas(), 'mail'));
        $this->assertStringContainsString('Listo', $this->get('/mails/baja/' . $token)->body);
        $this->assertSame(404, $this->get('/mails/baja/' . str_repeat('0', 32))->status);
        $this->assertSame(404, $this->post('/api/v1/mails/baja/x', [], false)->status);
        $this->assertSame(200, $this->get('/mails/baja/prueba')->status);
    }

    public function testPermisosYModulo(): void
    {
        $id = $this->borrador(['destino' => 'T']);
        $this->loginComo($this->crearUsuario('t_ope', 'operador'));
        foreach (['', '/nuevo', '/bajas', '/' . $id, '/' . $id . '/editar'] as $r) {
            $this->assertSame(403, $this->get('/mails-clientes' . $r)->status, $r);
        }
        foreach (['/nuevo', '/bajas', '/bajas/quitar', '/' . $id . '/enviar', '/' . $id . '/prueba', '/' . $id . '/procesar', '/' . $id . '/accion'] as $r) {
            $this->assertSame(403, $this->post('/mails-clientes' . $r)->status, $r);
        }
        $this->assertFalse(Menu::visible('mails_clientes'));
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        foreach (['', '/nuevo', '/bajas', '/' . $id, '/' . $id . '/editar'] as $r) {
            $this->assertSame(200, $this->get('/mails-clientes' . $r)->status, $r);
        }
        $this->assertTrue(Menu::visible('mails_clientes'));
        $this->assertSame(404, $this->get('/mails-clientes/999999')->status);

        Config::set('instancia', ['host' => 'cliente.ejemplo.com', 'dir' => sys_get_temp_dir()]);
        $this->assertSame(404, $this->get('/mails-clientes')->status, 'al cliente le llega apagado');
        Config::set('modulos', ['mails_clientes' => true]);
        $this->assertSame(200, $this->get('/mails-clientes')->status);
    }

    public function testDesdeLaPantalla(): void
    {
        $this->servidor();
        $this->facturar(990011, '2026-12-05');
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $id = $this->borrador();
        $res = $this->get('/mails-clientes/' . $id);
        $this->assertStringContainsString('T ANA', $res->body);
        $this->assertStringNotContainsString('mails-clientes-envio.js', $res->body);
        $this->assertRedirect('/mails-clientes/' . $id, $this->post('/mails-clientes/' . $id . '/enviar', ['excluidos' => '[]', 'esperados' => '2']));
        $this->assertStringContainsString('mails-clientes-envio.js', $this->get('/')->body, 'cualquier pantalla abierta lo sigue mandando');
        $j = json_decode($this->post('/mails-clientes/' . $id . '/procesar')->body, true);
        $this->assertSame(['T', 2, null], [$j['estado'], $j['enviados'], $j['siguiente']]);
        $res = $this->get('/mails-clientes/' . $id);
        $this->assertStringContainsString('Terminado', $res->body);
        $this->assertStringNotContainsString('mails-clientes-envio.js', $res->body);
    }
}
