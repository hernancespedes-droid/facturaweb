<?php
declare(strict_types=1);

/*
 * Datos del recorrido «recibo con Mercado Pago» (base de desarrollo). Va después de e2e_usuarios.php.
 *   php tests/fixtures/e2e_mp_recibo.php            Mercado Pago en modo simulado (guarda la configuración anterior) y el cliente «CLIENTE E2E MP» con una factura B de $1.000 a cuenta corriente
 *   php tests/fixtures/e2e_mp_recibo.php --limpiar  devuelve la configuración de Mercado Pago y el kiosco como estaban
 *   (también enciende el kiosco: el recorrido cobra una venta del kiosco con Mercado Pago)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2) . '/src/bootstrap.php';

use App\App;
use App\Core\Db;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\MercadoPago\MercadoPago;

App::boot();
$pdo = Db::pdo();
$archivo = MercadoPago::archivo();
$copia = $archivo . '.e2e';
$nada = $archivo . '.e2e-nada';

if (($argv[1] ?? '') === '--limpiar') {
    $pdo->exec("DELETE FROM mp_cobros WHERE descripcion LIKE '%E2E%'");
    $k = $archivo . '.e2e-kiosco';
    if (is_file($k)) { // el kiosco vuelve a como estaba
        $pdo->prepare('UPDATE parametros SET kiosco = ? WHERE id = 1')->execute([(int) file_get_contents($k)]);
        unlink($k);
    }
    if (is_file($copia)) {
        rename($copia, $archivo);
    } elseif (is_file($nada)) {
        @unlink($archivo);
    }
    @unlink($nada);
    exit(0);
}
if (!is_file($copia) && !is_file($nada)) { // la configuración real se guarda una sola vez (si el recorrido anterior se cortó, ya está guardada)
    is_file($archivo) ? copy($archivo, $copia) : touch($nada);
}
file_put_contents($archivo, "<?php\nreturn " . var_export(['modo' => 'simulado', 'expira_minutos' => 30], true) . ";\n");

if (!is_file($archivo . '.e2e-kiosco')) {
    file_put_contents($archivo . '.e2e-kiosco', (string) (int) $pdo->query('SELECT kiosco FROM parametros WHERE id = 1')->fetchColumn());
}
$pdo->exec('UPDATE parametros SET kiosco = 1 WHERE id = 1');
$pdo->exec("UPDATE parametros SET empresa = 'EMPRESA DE PRUEBA E2E SA', cuit = 30707656480, iva = 1 WHERE id = 1");
$pdo->exec('DELETE FROM clientes WHERE codigo = 99811');
$pdo->exec("INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, forma_pago, activo) VALUES (99811, 'CLIENTE E2E MP', 'CALLE FALSA 789', 'MORENO', 3, 1, 1)");
$suc = (int) $pdo->query('SELECT codigo FROM sucursales ORDER BY codigo LIMIT 1')->fetchColumn();
$svc = new ComprobantesService();
$r = $svc->armar(['tipo' => 'FC', 'cliente' => '99811', 'sucursal' => (string) $suc, 'forma_pago' => '2',
    'items' => [['articulo' => '', 'descripcion' => 'Servicio E2E Mercado Pago', 'cantidad' => '1', 'precio' => '1000', 'alicuota' => '21']]], true);
if (!$r['ok']) {
    fwrite(STDERR, 'No se pudo armar la factura E2E: ' . json_encode($r['errores'], JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}
$svc->emitir($r['cbte'], bin2hex(random_bytes(16)), 0);
echo "Recibo con Mercado Pago E2E listo.\n";
