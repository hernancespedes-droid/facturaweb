<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Ia;
use App\Http\Request;
use App\Modules\Compras\LectorFactura;
use App\Modules\Compras\SubidasService;

/** Subir facturas de compra (0.74.0, módulo compras_subir, D-172…D-174). */
final class ComprasSubidasTest extends ComprobantesTestCase
{
    private const CUIT = '30712345671'; // el del ejemplo simulado
    private int $admin;
    /** @var string[] */
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiar();
        $this->admin = $this->crearUsuario('t_csub_admin', 'admin');
        Config::set('ia', ['modo' => 'simulado', 'clave' => '', 'modelo' => '']);
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        LectorFactura::$transporte = null;
        Ia::$transporte = null;
        array_map(static fn ($f) => @unlink($f), $this->tmp);
        parent::tearDown();
    }

    private function limpiar(): void
    {
        $pdo = Db::pdo();
        foreach (['compras_subidas', 'compras', 'compras_iva', 'compras_tributos', 'compras_reparto', 'compras_adjuntos', 'compras_pagos', 'compras_items'] as $t) {
            $pdo->exec("DELETE FROM {$t}");
        }
        $pdo->exec('DELETE FROM proveedores WHERE cuit = ' . self::CUIT . " OR razon_social LIKE 'T %'");
    }

    /** Un archivo «subido» (PNG chico distinto cada vez, o PDF). @return array<string,mixed> */
    private function archivo(string $tipo = 'png', string $nombre = ''): array
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'fwt');
        $this->tmp[] = $f;
        if ($tipo === 'pdf') {
            file_put_contents($f, "%PDF-1.4\n% factura " . bin2hex(random_bytes(6)) . "\n%%EOF");
        } elseif ($tipo === 'txt') {
            file_put_contents($f, 'hola');
        } else {
            $i = imagecreatetruecolor(40, 30);
            imagefilledrectangle($i, 0, 0, 39, 29, random_int(0, 0xFFFFFF));
            imagepng($i, $f);
        }
        return ['name' => $nombre !== '' ? $nombre : 'factura.' . $tipo, 'type' => '', 'tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($f)];
    }

    public function testSubirAvisaRepetidosYRechazaLoQueNoEsFactura(): void
    {
        $svc = new SubidasService();
        $a = $this->archivo();
        $r = $svc->subir([$a, $this->archivo('pdf'), $this->archivo('txt', 'nota.txt')], $this->admin, 'llegó con la mercadería');
        $this->assertCount(2, $r['ids']);
        $this->assertCount(1, $r['errores']);
        $this->assertStringContainsString('nota.txt', $r['errores'][0]);
        $r2 = $svc->subir([$a], $this->admin);
        $this->assertSame([], $r2['ids'], 'el mismo archivo no se guarda dos veces (D-174)');
        $this->assertSame(['factura.png'], $r2['repetidos']);
        $this->assertSame(2, $svc->paraCargar());
        $this->assertSame(['P', 'P'], array_column($svc->listar(), 'estado'));
        $this->assertSame('llegó con la mercadería', $svc->listar()[0]['nota']);
        $this->assertFalse($svc->subir([], $this->admin)['ok']);
    }

    public function testLeeConIaYArmaLaCargaDeLaCompra(): void
    {
        $svc = new SubidasService();
        $id = $svc->subir([$this->archivo()], $this->admin)['ids'][0];
        $l = $svc->leer($id);
        $this->assertTrue($l['ok']);
        $this->assertSame('L', $svc->obtener($id)['estado']);
        $this->assertSame(['21' => 100000.0, '10.5' => 20000.0], $l['leido']['neto']);
        $this->assertCount(2, $l['leido']['items'], 'los renglones quedan guardados para el stock');

        $d = $svc->datosCompra($id, $this->admin);
        $this->assertTrue($d['ok']);
        $x = $d['datos'];
        $prov = Db::pdo()->query('SELECT id, razon_social FROM proveedores WHERE cuit = ' . self::CUIT)->fetch();
        $this->assertNotNull($prov ?: null, 'se dio de alta el proveedor por el CUIT leído');
        $this->assertSame((int) $prov['id'], $x['proveedor']);
        $this->assertSame(['FC', 'A', '3', '14587'], [$x['tipo'], $x['letra'], $x['punto_venta'], $x['numero']]);
        $this->assertSame(['21' => '100.000,00', '10.5' => '20.000,00'], $x['neto']);
        $this->assertSame(['21' => '21.000,00', '10.5' => '2.100,00'], $x['iva']);
        $this->assertSame([['tipo' => 'IIBB', 'detalle' => 'Buenos Aires', 'importe' => '3.000,00']], $x['trib']);
        $this->assertSame('146.100,00', $x['total_impreso']);
        $this->assertSame($id, $x['subida_id']);
        $this->assertStringContainsString('Se dio de alta el proveedor', implode(' ', $x['avisos_arca']));

        // la pantalla de carga muestra la factura subida
        $this->loginComo($this->admin);
        $res = $this->get('/compras/subidas/' . $id . '/cargar');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('name="subida_id" value="' . $id . '"', $res->body);
        $this->assertStringContainsString('Factura subida.', $res->body);
        $this->assertSame(200, $this->get('/compras/subidas/' . $id . '/archivo')->status);
    }

    public function testGrabarLaCompraAdjuntaElArchivoYLaCierra(): void
    {
        $svc = new SubidasService();
        $id = $svc->subir([$this->archivo()], $this->admin)['ids'][0];
        $svc->leer($id);
        $d = $svc->datosCompra($id, $this->admin)['datos'];
        unset($d['avisos_arca']);
        $this->loginComo($this->admin);
        $res = $this->post('/compras/nueva', $d + ['operacion' => bin2hex(random_bytes(16))]);
        $this->assertSame(302, $res->status, substr($res->body, 0, 3000));
        $s = $svc->obtener($id);
        $this->assertSame('C', $s['estado']);
        $compra = (int) $s['compra_id'];
        $this->assertTrue($compra > 0);
        $c = Db::pdo()->query('SELECT total, (SELECT COUNT(*) FROM compras_adjuntos a WHERE a.compra_id = c.id) AS adj FROM compras c WHERE id = ' . $compra)->fetch();
        $this->assertSame(['146100.00', 1], [(string) $c['total'], (int) $c['adj']], 'el archivo subido quedó como adjunto');
        $this->assertSame(0, $svc->paraCargar());
        // volver a «Cargar» lleva a la compra
        $this->assertRedirect('/compras/ver/' . $compra, $this->get('/compras/subidas/' . $id . '/cargar'));
        // la misma factura en otra foto: se reconoce como ya cargada (D-174)
        $otra = $svc->subir([$this->archivo()], $this->admin)['ids'][0];
        $svc->leer($otra);
        $this->assertSame($compra, $svc->datosCompra($otra, $this->admin)['compra_id'] ?? null);
        $this->assertSame('C', $svc->obtener($otra)['estado']);
    }

    public function testDescartarRestaurarYSinIa(): void
    {
        $svc = new SubidasService();
        $ids = $svc->subir([$this->archivo(), $this->archivo()], $this->admin)['ids'];
        $this->assertSame(1, $svc->descartar([$ids[0], 999999], $this->admin));
        $this->assertSame('D', $svc->obtener($ids[0])['estado']);
        $this->assertFalse($svc->leer($ids[0])['ok'], 'una descartada no se lee');
        $this->assertFalse($svc->datosCompra($ids[0], $this->admin)['ok']);
        $this->assertSame(1, $svc->restaurar([$ids[0]]));
        $this->assertSame('P', $svc->obtener($ids[0])['estado']);

        Config::set('ia', ['modo' => 'apagado']);
        $this->assertFalse($svc->leer($ids[1])['ok']);
        $d = $svc->datosCompra($ids[1], $this->admin)['datos'];
        $this->assertStringContainsString('no se leyó con IA', implode(' ', $d['avisos_arca']), 'sin IA se carga a mano con la factura a la vista');
        $this->assertSame($ids[1], $d['subida_id']);
    }

    public function testLecturaRealPdfYControles(): void
    {
        Config::set('ia', ['modo' => 'produccion', 'clave' => 'sk-test', 'modelo' => '']);
        $visto = null;
        $resp = LectorFactura::ejemplo();
        $resp['alicuotas'] = [['alicuota' => 21, 'neto' => '100000', 'iva' => '21000'], ['alicuota' => 19, 'neto' => 5, 'iva' => 1]];
        $resp['total'] = 999;
        $resp['cuit_emisor'] = '30-71234567-0';
        LectorFactura::$transporte = static function (string $url, array $cab, string $cuerpo) use (&$visto, $resp): array {
            $visto = json_decode($cuerpo, true);
            return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'text', 'text' => "```json\n" . json_encode($resp) . "\n```"]]])];
        };
        $pdf = $this->archivo('pdf');
        $x = (new LectorFactura())->leer((string) file_get_contents($pdf['tmp_name']), 'application/pdf');
        $this->assertSame('document', $visto['messages'][0]['content'][0]['type'], 'el PDF va como documento');
        $this->assertSame(['21' => 100000.0], $x['neto'], 'una alícuota rara no se toma');
        $this->assertSame('', $x['cuit'], 'CUIT inválido');
        $notas = implode(' | ', $x['notas']);
        foreach (['19 %', 'no es válido', 'total impreso'] as $t) {
            $this->assertStringContainsString($t, $notas);
        }
        LectorFactura::$transporte = static fn () => ['status' => 401, 'body' => '{"error":{"message":"invalid x-api-key"}}'];
        $svc = new SubidasService();
        $id = $svc->subir([$this->archivo()], $this->admin)['ids'][0];
        $r = $svc->leer($id);
        $this->assertFalse($r['ok']);
        $this->assertSame('E', $svc->obtener($id)['estado']);
        $this->assertStringContainsString('401', $svc->obtener($id)['error']);
    }

    public function testPermisosYModulo(): void
    {
        $op = $this->crearUsuario('t_csub_op', 'operador');
        $this->loginComo($op);
        $this->assertSame(403, $this->get('/compras/subidas')->status, 'el operador no tiene compras.subir');
        $this->loginComo($this->admin);
        $this->assertSame(200, $this->get('/compras/subidas')->status);
        // solo subir: sube y ve la bandeja, pero no carga ni descarta
        $pdo = Db::pdo();
        $pdo->prepare('INSERT IGNORE INTO rol_permisos (rol_id, permiso_id) SELECT ?, id FROM permisos WHERE codigo = ?')->execute([$this->rolId('operador'), 'compras.subir']);
        try {
            $this->loginComo($op);
            $f = $this->archivo();
            $res = $this->app->handle(Request::make('POST', '/compras/subidas', [Csrf::CAMPO => Csrf::token(), 'nota' => ''], [], ['archivos' => [
                'name' => [$f['name']], 'type' => [''], 'tmp_name' => [$f['tmp_name']], 'error' => [UPLOAD_ERR_OK], 'size' => [$f['size']]]]));
            $this->assertSame(302, $res->status);
            $id = (int) $pdo->query('SELECT MAX(id) FROM compras_subidas')->fetchColumn();
            $this->assertTrue($id > 0);
            $this->assertSame(200, $this->get('/compras/subidas')->status);
            $this->assertSame(403, $this->get('/compras/subidas/' . $id . '/cargar')->status);
            $this->assertSame(403, $this->post('/compras/subidas/descartar', ['ids' => [$id]])->status);
        } finally {
            $pdo->prepare('DELETE rp FROM rol_permisos rp JOIN permisos p ON p.id = rp.permiso_id WHERE rp.rol_id = ? AND p.codigo = ?')->execute([$this->rolId('operador'), 'compras.subir']);
        }
        // módulo apagado en un cliente: no está; con compras sola tampoco (no hereda)
        $this->loginComo($this->admin);
        Config::set('instancia', ['host' => 'cliente.test', 'dir' => sys_get_temp_dir()]);
        Config::set('modulos', ['compras' => true]);
        $this->assertSame(404, $this->get('/compras/subidas')->status);
        Config::set('modulos', ['compras' => true, 'compras_subir' => true]);
        $this->assertSame(200, $this->get('/compras/subidas')->status);
    }
}
