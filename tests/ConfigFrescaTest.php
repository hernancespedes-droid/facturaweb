<?php
declare(strict_types=1);

namespace Tests;

/**
 * El config.php de un cliente lo reescribe el master desde otro proceso de PHP (y, con dos carpetas, desde otra carpeta): su opcache_invalidate
 * no llega a la caché del cliente. Con un hosting que no revisa las fechas de los archivos (opcache.validate_timestamps = 0), el cliente seguía
 * con los módulos de cuando se creó (br.orgysis.site, 0.81.2, D-210). Se prueba en otro proceso con OPcache prendido, como en el hosting.
 */
final class ConfigFrescaTest extends TestCase
{
    private const HOST = 'tfresco.prueba.test';

    private function correr(string $extra): array
    {
        $raiz = dirname(__DIR__);
        $dir = $raiz . '/storage/instancias/' . self::HOST;
        @mkdir($dir, 0775, true);
        $script = tempnam(sys_get_temp_dir(), 'fw') . '.php';
        // Primer pedido del cliente (queda en la caché), el master graba (un rato después) y llega el segundo pedido del cliente.
        file_put_contents($script, '<?php
require ' . var_export($raiz . '/src/helpers.php', true) . ';
$f = ' . var_export($dir . '/config.php', true) . ';
file_put_contents($f, "<?php return [\'modulos\' => [\'kiosco\' => false, \'facturacion_masiva\' => true]];");
$antes = (require ' . var_export($raiz . '/config/config.php', true) . ')[\'modulos\'];
file_put_contents($f, "<?php return [\'modulos\' => [\'kiosco\' => true, \'facturacion_masiva\' => false]];");
touch($f, time() + 5);
$despues = (require ' . var_export($raiz . '/config/config.php', true) . ')[\'modulos\'];
$cacheado = function_exists("opcache_is_script_cached") ? @opcache_is_script_cached($f) : false;
echo json_encode([$antes, $despues, $cacheado]);');
        $cmd = escapeshellarg(PHP_BINARY) . ' -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.file_update_protection=0 ' . $extra
            . ' ' . escapeshellarg($script) . ' 2>/dev/null';
        $salida = (string) shell_exec('FACTURAWEB_HOST=' . self::HOST . ' ' . $cmd);
        @unlink($script);
        @unlink($dir . '/config.php');
        @rmdir($dir);
        return (array) json_decode($salida, true);
    }

    public function testElClienteVeLosModulosQueGraboElMasterAunqueOpcacheNoRevisaFechas(): void
    {
        if (!extension_loaded('Zend OPcache') && !function_exists('opcache_get_status')) {
            echo "      (se saltea: PHP sin OPcache)\n";
            return;
        }
        [$antes, $despues] = $this->correr('');
        $this->assertSame(['kiosco' => false, 'facturacion_masiva' => true], $antes);
        $this->assertSame(['kiosco' => true, 'facturacion_masiva' => false], $despues);

        // Hosting con la API de OPcache restringida a otra carpeta: se lee el archivo sin caché.
        [$antes, $despues] = $this->correr('-d opcache.restrict_api=/otra/carpeta');
        $this->assertSame(['kiosco' => true, 'facturacion_masiva' => false], $despues);
    }
}
