<?php
declare(strict_types=1);

namespace App\Modules\Agente;

use App\App;

/**
 * El agente listo para bajar desde Sistema → Agente (0.69.0, D-164): un .zip con la carpeta «FacturaWebAgente» (se descomprime en C:\),
 * el script, un config.json con la dirección de ESTA instalación (y la clave, si se creó una al bajarlo), accesos .cmd para probar y
 * ejecutar, y el importador del VFP (IMPORTAR_WEB.PRG) con su guía. Sale de los archivos del repositorio: siempre la versión instalada.
 */
final class PaqueteAgente
{
    public const CARPETA = 'FacturaWebAgente';
    public const CARPETA_VFP_EJEMPLO = 'C:\\SistemaVFP\\Datos';

    /** Archivos del repositorio que van en el paquete: origen relativo a la raíz => destino dentro de la carpeta. */
    private const ARCHIVOS = [
        'agente-windows/FacturaWebAgente.ps1' => 'FacturaWebAgente.ps1',
        'agente-windows/LEEME.md' => 'LEEME.md',
        'agente-windows/config.ejemplo.json' => 'config.ejemplo.json',
        'vfp-importador/IMPORTAR_WEB.PRG' => 'vfp/IMPORTAR_WEB.PRG',
        'vfp-importador/LEEME.md' => 'vfp/LEEME.md',
        'vfp-importador/ejemplo/lote_ejemplo.txt' => 'vfp/ejemplo/lote_ejemplo.txt',
    ];

    /** Normaliza la carpeta de los DBF que escribe el usuario; null si no tiene forma de carpeta de Windows (X:\… o \\servidor\…). */
    public static function carpetaVfp(string $texto): ?string
    {
        $c = rtrim(trim(str_replace('/', '\\', $texto)), '\\');
        if (preg_match('/^[A-Za-z]:$/', $c) === 1) {
            return $c . '\\';
        }
        if ($c === '' || mb_strlen($c) > 200 || preg_match('/^([A-Za-z]:\\\\|\\\\\\\\[^\\\\]+\\\\)[^<>"|?*\x00-\x1F]*$/u', $c) !== 1) {
            return null;
        }
        return $c;
    }

    /** config.json del agente para esta instalación. */
    public static function config(string $url, ?string $clave, string $carpetaVfp): string
    {
        return json_encode([
            'url' => rtrim($url, '/'),
            'clave' => $clave ?? 'fwk_PEGAR_LA_CLAVE_AQUI',
            'carpeta_vfp' => $carpetaVfp,
            'carpeta_intercambio' => 'C:\\' . self::CARPETA . '\\intercambio',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\r\n";
    }

    /** Contenido del .zip (null si el servidor no tiene ZipArchive o falta un archivo del agente). */
    public static function zip(string $url, ?string $clave, string $carpetaVfp): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'fwag');
        $z = new \ZipArchive();
        if ($tmp === false || $z->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            return null;
        }
        $d = self::CARPETA . '/';
        foreach (self::ARCHIVOS as $origen => $destino) {
            $ruta = App::root() . '/' . $origen;
            if (!is_file($ruta)) {
                $z->close();
                @unlink($tmp);
                return null;
            }
            $z->addFile($ruta, $d . $destino);
        }
        $z->addFromString($d . 'config.json', self::config($url, $clave, $carpetaVfp));
        $ps = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0FacturaWebAgente.ps1"';
        $z->addFromString($d . 'probar.cmd', "@echo off\r\n{$ps} -Probar\r\npause\r\n");
        $z->addFromString($d . 'ejecutar.cmd', "@echo off\r\n{$ps}\r\npause\r\n");
        $z->addFromString($d . 'intercambio/entrada/LEAME.txt', "Aca deja el agente los lotes de la web para que el VFP los importe (DO IMPORTAR_WEB).\r\n");
        $z->addFromString($d . 'intercambio/salida/LEAME.txt', "Aca deja el VFP el resultado de cada lote; el agente se lo devuelve a la web.\r\n");
        $z->addFromString($d . 'EMPEZAR.txt', self::empezar($url, $clave !== null, $carpetaVfp));
        $z->close();
        $bin = (string) file_get_contents($tmp);
        unlink($tmp);
        return $bin;
    }

    private static function empezar(string $url, bool $conClave, string $carpetaVfp): string
    {
        $l = [
            'AGENTE FACTURAWEB - ' . rtrim($url, '/'),
            '',
            '1. Descomprimi este .zip en C:\\ (tiene que quedar C:\\' . self::CARPETA . '\\FacturaWebAgente.ps1).',
            '2. Abri config.json con el Bloc de notas y revisa:',
            '   - carpeta_vfp: la carpeta donde esta subdiario.dbf del VFP (ahora dice ' . $carpetaVfp . ').',
            $conClave ? '   - clave: ya viene puesta (se creo al bajar este archivo; guardalo como una contrasena).'
                : '   - clave: crea una en la web (Sistema > Agente de sincronizacion > Crear clave) y pegala.',
            '3. Doble clic en probar.cmd: tiene que decir "Conexion correcta".',
            '4. Doble clic en ejecutar.cmd: manda lo nuevo del VFP a la web y baja lo emitido en la web a intercambio\\entrada.',
            '5. En el VFP: copia vfp\\IMPORTAR_WEB.PRG a la carpeta del sistema, abri la base y ejecuta',
            '      DO IMPORTAR_WEB WITH .T.   (simula, no graba)',
            '      DO IMPORTAR_WEB            (graba)',
            '   Hace antes una copia de la carpeta del VFP. Despues volve a ejecutar ejecutar.cmd para que la web sepa que quedo grabado.',
            '6. Para que corra solo: Programador de tareas > Crear tarea basica > powershell.exe con',
            '      -NoProfile -ExecutionPolicy Bypass -File C:\\' . self::CARPETA . '\\FacturaWebAgente.ps1',
            '   Si carpeta_vfp es una unidad de red (X:, G:...), en la tarea programada usa la ruta \\\\servidor\\carpeta: la tarea no ve las unidades mapeadas.',
            '',
            'Detalle: LEEME.md (agente) y vfp\\LEEME.md (importador).',
        ];
        return implode("\r\n", $l) . "\r\n";
    }
}
