<?php
declare(strict_types=1);

namespace App\Modules\Sistema;

use App\Core\Menu;
use App\Modules\Instancias\InstanciasService;

/**
 * Sistema → Nombres del menú (0.84.0, D-218): el Master del sitio master cambia cómo se llama cada opción y cada grupo del menú,
 * para todos los clientes o solo para uno. Solo cambia el texto: la ruta, el permiso y el grupo siguen siendo los del sistema.
 *
 * «Para todos» se graba en storage/instancias/_menu.php de las dos carpetas del código (la del master y la de los clientes, si son
 * distintas) y lo de un cliente en la sección 'menu_nombres' de su config.php. Menu::nombres() junta las dos capas.
 * Vacío o igual al nombre que heredaría = no se guarda (vuelve al original).
 */
final class NombresMenu
{
    public const LARGO = 60;

    /** Opciones que solo ve el Master de la principal: no se ofrecen (ningún cliente las ve). */
    public const SOLO_MASTER = ['instancias', 'mail_salida', 'mp_master', 'soporte_bandeja', 'menu_nombres'];

    /** @var string[]|null archivos donde se graba «para todos» (pruebas) */
    public static ?array $archivos = null;

    /** @return string[] */
    public static function archivos(): array
    {
        return self::$archivos ?? array_values(array_unique([Menu::archivoTodos(), InstanciasService::raiz() . '/_menu.php']));
    }

    /** Lo que se puede renombrar, en el orden del menú. @return array<string,array<string,string>> grupo => [clave => nombre original] */
    public static function lista(): array
    {
        $out = [];
        foreach (Menu::originales() as $k => $o) {
            if (!in_array($k, self::SOLO_MASTER, true)) {
                $out[$o['grupo']][$k] = $o['texto'];
            }
        }
        return $out;
    }

    /** @return array{opciones:array<string,string>,grupos:array<string,string>} */
    public static function todos(): array
    {
        $f = Menu::archivoTodos();
        return self::forma(is_file($f) ? (array) leer_php_fresco($f) : []);
    }

    /** @return array{opciones:array<string,string>,grupos:array<string,string>} */
    public static function deCliente(string $host): array
    {
        return self::forma((array) (InstanciasService::config($host)['menu_nombres'] ?? []));
    }

    /**
     * Lo que vino del formulario (opciones[clave], grupos[grupo]) contra los nombres que heredaría cada uno: vacío o igual = no se guarda.
     * @param array<string,mixed> $post
     * @param array{opciones:array<string,string>,grupos:array<string,string>} $base nombres de la capa de abajo (nada = los originales)
     * @return array{opciones:array<string,string>,grupos:array<string,string>}
     */
    public static function armar(array $post, array $base = ['opciones' => [], 'grupos' => []]): array
    {
        $out = ['opciones' => [], 'grupos' => []];
        foreach (self::lista() as $grupo => $items) {
            $t = self::limpiar($post['grupos'][$grupo] ?? '');
            if ($t !== '' && $t !== ($base['grupos'][$grupo] ?? $grupo)) {
                $out['grupos'][$grupo] = $t;
            }
            foreach ($items as $k => $original) {
                $t = self::limpiar($post['opciones'][$k] ?? '');
                if ($t !== '' && $t !== ($base['opciones'][$k] ?? $original)) {
                    $out['opciones'][$k] = $t;
                }
            }
        }
        return $out;
    }

    /** @param array{opciones:array<string,string>,grupos:array<string,string>} $n */
    public static function guardarTodos(array $n): void
    {
        foreach (self::archivos() as $f) {
            if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0775, true)) {
                throw new \RuntimeException('No se pudo crear ' . dirname($f) . ' (permisos).');
            }
            InstanciasService::escribirPhp($f, $n);
        }
        Menu::olvidarNombres();
    }

    /** @param array{opciones:array<string,string>,grupos:array<string,string>} $n */
    public static function guardarCliente(string $host, array $n): void
    {
        InstanciasService::guardarNombresMenu($host, $n);
    }

    /** Sin saltos ni caracteres de control, espacios simples y hasta LARGO letras. */
    public static function limpiar(mixed $t): string
    {
        $t = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($t) ? $t : '') ?? '';
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');
        return mb_substr($t, 0, self::LARGO);
    }

    /** @param array<string,mixed> $a @return array{opciones:array<string,string>,grupos:array<string,string>} */
    private static function forma(array $a): array
    {
        $out = ['opciones' => [], 'grupos' => []];
        foreach (['opciones', 'grupos'] as $p) {
            foreach ((array) ($a[$p] ?? []) as $k => $t) {
                if (is_string($k) && is_string($t) && $t !== '') {
                    $out[$p][$k] = $t;
                }
            }
        }
        return $out;
    }
}
