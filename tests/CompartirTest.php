<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Db;
use App\Core\GrillaExcel;
use App\Core\GrillaPdf;
use App\Core\Mailer;
use App\Core\Session;
use App\Modules\Compartir\CompartirService;

/** Compartir listados por mail o WhatsApp sin salir del sistema (0.79.0, D-193). */
final class CompartirTest extends ComprobantesTestCase
{
    use ConServidorSmtp;

    private string $archivoMail = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Sin el mail de salida de la pantalla (storage/mail.php) de esta máquina: cada prueba decide si hay SMTP.
        $this->archivoMail = sys_get_temp_dir() . '/fw_mail_' . bin2hex(random_bytes(4)) . '.php';
        Mailer::$archivo = $this->archivoMail;
        Db::pdo()->exec('DELETE FROM compartidos');
    }

    protected function tearDown(): void
    {
        $this->cerrarSmtp();
        Mailer::$archivo = null;
        Db::pdo()->exec('DELETE FROM compartidos');
        parent::tearDown();
    }

    public function testSoloSeCompartenDescargas(): void
    {
        $this->assertSame(['/comprobantes', ['excel' => 'grilla', 'tabla' => '0']], CompartirService::ruta('/comprobantes?excel=grilla&tabla=0'));
        $this->assertSame('/listados/iva-ventas/pdf', CompartirService::ruta('/listados/iva-ventas/pdf?desde=01/12/2026')[0]);
        $this->assertSame(['excel' => 'grilla', 'formato' => 'pdf'], CompartirService::ruta('/stock?excel=grilla&formato=pdf')[1]);
        $this->assertSame(['excel' => '1'], CompartirService::ruta('/recibos?excel=1&formato=pdf')[1], 'el PDF solo sale de las grillas');
        foreach (['/comprobantes', 'https://otro.com/x?excel=1', '//otro.com/x?excel=1', '/api/v1/vfp/pendientes?excel=1', '/compartido/abc?excel=1', '/salir?excel=1', ''] as $mal) {
            try {
                CompartirService::ruta($mal);
                $this->fail('debió rechazar ' . $mal);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('No se puede compartir', $e->getMessage());
            }
        }
    }

    public function testMailsSeparadosYValidados(): void
    {
        $this->assertSame(['a@x.com', 'b@y.com'], CompartirService::mails(' a@x.com; b@y.com,A@x.com '));
        try {
            CompartirService::mails('a@x.com; no-es-mail');
            $this->fail('debió rechazar el mail inválido');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('no-es-mail', $e->getMessage());
        }
    }

    public function testEnlaceParaWhatsAppSeBajaSinSesionHastaQueVence(): void
    {
        $this->emitir($this->pedido());
        $this->emitir($this->pedido());
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $r = $this->post('/compartir/enlace', ['url' => '/comprobantes?excel=grilla&tabla=0', 'titulo' => 'Comprobantes']);
        $this->assertSame(200, $r->status, $r->body);
        $j = json_decode($r->body, true);
        $this->assertTrue($j['ok']);
        $this->assertSame('Comprobantes', $j['titulo']);
        $this->assertSame(1, preg_match('#/compartido/([0-9a-f]{48})$#', $j['url'], $m));
        $this->assertSame(date('d/m/Y', strtotime('+7 days')), $j['vence']);
        $this->assertSame(1, preg_match('/\.xlsx$/', $j['nombre']));
        $fila = Db::pdo()->query("SELECT * FROM compartidos")->fetch();
        $this->assertSame('enlace', $fila['medio']);
        $this->assertSame(hash('sha256', $m[1]), $fila['token_hash'], 'en la base queda el hash, no el token');
        $this->assertSame('/comprobantes?excel=grilla&tabla=0', $fila['ruta']);

        Session::clear(); // quien recibe el enlace no tiene sesión
        $d = $this->get('/compartido/' . $m[1]);
        $this->assertSame(200, $d->status);
        $this->assertStringContainsString('spreadsheetml', $d->headers['Content-Type']);
        $this->assertStringStartsWith('PK', $d->body);
        $this->assertSame(1, (int) Db::pdo()->query('SELECT descargas FROM compartidos')->fetchColumn());

        $this->assertSame(404, $this->get('/compartido/' . str_repeat('a', 48))->status);
        Db::pdo()->exec('UPDATE compartidos SET vence_en = NOW() - INTERVAL 1 MINUTE');
        $vencido = $this->get('/compartido/' . $m[1]);
        $this->assertSame(404, $vencido->status);
        $this->assertStringContainsString('ya no está disponible', $vencido->body);
    }

    public function testPdfDeLaGrillaConTituloYFiltros(): void
    {
        $this->emitir($this->pedido());
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $r = $this->post('/compartir/enlace', ['url' => '/comprobantes?excel=grilla&formato=pdf&desde=' . date('d/m/Y'), 'titulo' => 'Comprobantes']);
        $j = json_decode($r->body, true);
        $this->assertTrue($j['ok'], $r->body);
        $this->assertSame(1, preg_match('/\.pdf$/', $j['nombre']));
        preg_match('#/compartido/([0-9a-f]{48})$#', $j['url'], $m);
        Session::clear();
        $d = $this->get('/compartido/' . $m[1]);
        $this->assertSame('application/pdf', $d->headers['Content-Type']);
        $this->assertStringStartsWith('inline', $d->headers['Content-Disposition'], 'el PDF se abre en el celular');
        $this->assertStringStartsWith('%PDF', $d->body);

        $html = '<html><head><title>Deuda de clientes - FacturaWeb</title></head><body><main><form method="get"><label class="field"><span>Desde</span><input name="desde" value="01/12/2026"></label>'
            . '<select name="pv" aria-label="Punto de venta"><option value="">Todos</option><option value="4" selected>0004</option></select>'
            . '<label class="check"><input type="checkbox" name="pruebas" value="1" checked> Incluir pruebas</label><input type="hidden" name="orden" value="x"></form>'
            . '<table class="table"><thead><tr><th>Cliente</th><th>Saldo</th></tr></thead><tbody><tr><td>Ñandú SA</td><td>1.234,50</td></tr></tbody>'
            . '<tfoot><tr><td>Total</td><td>1.234,50</td></tr></tfoot></table></main></body></html>';
        $this->assertSame(['Desde: 01/12/2026', 'Punto de venta: 0004', 'Incluir pruebas'], GrillaExcel::filtros($html));
        $pdf = (string) GrillaPdf::desdeHtml($html, 0, 'Empresa SA');
        $this->assertStringStartsWith('%PDF', $pdf);
        $texto = '';
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $mm);
        foreach ($mm[1] as $st) {
            $texto .= (string) @gzuncompress($st);
        }
        $this->assertStringContainsString('(Deuda de clientes)', $texto);
        $this->assertStringContainsString('(Empresa SA)', $texto);
        $this->assertStringContainsString('Desde: 01/12/2026', $texto, 'con los filtros');
        $this->assertStringContainsString('(1.234,50)', $texto, 'los importes como se ven en la pantalla');
        $this->assertNull(GrillaPdf::desdeHtml('<p>sin grilla</p>', 0));
    }

    public function testSubdiarioEnPdfEsElDelLibro(): void
    {
        $this->loginComo($this->crearUsuario('t_adm', 'admin'));
        $hoy = date('d/m/Y');
        $r = $this->post('/compartir/enlace', ['url' => '/listados/iva-ventas/pdf?desde=' . $hoy . '&hasta=' . $hoy . '&pruebas=1&folio=1', 'titulo' => 'Subdiario de IVA ventas']);
        $j = json_decode($r->body, true);
        $this->assertTrue($j['ok'], $r->body);
        $this->assertSame(1, preg_match('/^subdiario-iva-ventas-.+\.pdf$/', $j['nombre']), $j['nombre']);
        preg_match('#/compartido/([0-9a-f]{48})$#', $j['url'], $m);
        Session::clear();
        $this->assertStringStartsWith('%PDF', $this->get('/compartido/' . $m[1])->body);
    }

    public function testRespetaLosPermisosDeQuienComparte(): void
    {
        $this->loginComo($this->crearUsuario('t_ope', 'operador'));
        $r = $this->post('/compartir/enlace', ['url' => '/stock?excel=grilla', 'titulo' => 'Stock']);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('No tenés permiso', json_decode($r->body, true)['error']);
        $this->assertSame(422, $this->post('/compartir/enlace', ['url' => '/comprobantes', 'titulo' => 'x'])->status, 'una pantalla, no una descarga');
        $this->assertSame(0, (int) Db::pdo()->query('SELECT COUNT(*) FROM compartidos')->fetchColumn());

        Session::clear();
        $this->assertSame(302, $this->post('/compartir/enlace', ['url' => '/comprobantes?excel=grilla'])->status, 'sin sesión, al ingreso');
        $this->assertSame(403, $this->post('/compartir/mail', ['url' => '/comprobantes?excel=grilla'], false)->status, 'sin CSRF no');
    }

    public function testPorMailConElExcelAdjuntoYRespuestaAlUsuario(): void
    {
        $this->emitir($this->pedido());
        $id = $this->crearUsuario('t_adm', 'admin');
        Db::pdo()->prepare('UPDATE usuarios SET email = ? WHERE id = ?')->execute(['vendedor@empresa.com', $id]);
        $this->loginComo($id);

        $sin = $this->post('/compartir/mail', ['url' => '/comprobantes?excel=grilla', 'titulo' => 'Comprobantes', 'para' => 'contador@estudio.com']);
        $this->assertSame(422, $sin->status);
        $this->assertStringContainsString('Mail de salida', json_decode($sin->body, true)['error']);

        $this->servidorSmtp();
        $this->assertSame(422, $this->post('/compartir/mail', ['url' => '/comprobantes?excel=grilla', 'para' => 'mal'])->status);
        $r = $this->post('/compartir/mail', ['url' => '/comprobantes?excel=grilla', 'titulo' => 'Comprobantes', 'para' => 'contador@estudio.com', 'mensaje' => 'Te paso lo del mes']);
        $j = json_decode($r->body, true);
        $this->assertTrue($j['ok'], $r->body);
        $this->assertStringContainsString('contador@estudio.com', $j['mensaje']);
        $msg = $this->esperarArchivo($this->salidaSmtp);
        $this->assertStringContainsString('Reply-To: vendedor@empresa.com', $msg);
        $this->assertStringContainsString('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; name="comprobantes-', $msg);
        $this->assertStringContainsString(base64_encode("Hola:\r\n\r\n"), $msg);
        $fila = Db::pdo()->query("SELECT medio, destino, contenido, token_hash FROM compartidos")->fetch();
        $this->assertSame(['mail', 'contador@estudio.com', null, null], [$fila['medio'], $fila['destino'], $fila['contenido'], $fila['token_hash']], 'del mail no se guarda el archivo');
        Config::load(require dirname(__DIR__) . '/config/config.php');
    }
}
