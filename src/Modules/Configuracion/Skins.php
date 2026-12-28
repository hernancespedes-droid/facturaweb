<?php
declare(strict_types=1);

namespace App\Modules\Configuracion;

use App\Core\Config;
use App\Modules\Instancias\InstanciasService;

/**
 * Los tres aspectos del sistema que puede elegir cada cliente (0.92.0, D-251): el original (0.89.0), «Talonario» (0.90.0) y «En vivo» (0.91.0).
 * Se guarda en configuracion (`apariencia.skin`), como el menú y el color. Cada uno tiene su hoja de estilos completa, así se ve tal como era;
 * los «clásicos» usan además las pantallas de antes de En vivo (views/clasico/, ver App\Core\View).
 *
 * El master puede limitar los que ve un cliente: sección `skins` de su config.php (lista de claves; uno solo = queda fijo; sin la sección = los tres).
 */
final class Skins
{
    public const CLAVE = 'apariencia.skin';

    /**
     * color = el de fábrica (Apariencia puede cambiarlo); icono = fondo del ícono de la app sin logo; barra = color fijo de la barra del
     * navegador en el celular (null = el de la marca); oscuro/claro = fondos contra los que se controla el contraste de los enlaces.
     */
    public const LISTA = [
        'original' => ['nombre' => 'Original', 'texto' => 'El de siempre: azul, tarjetas y menú arriba.', 'css' => 'assets/skins/original.css',
            'color' => '#2f6bff', 'icono' => '#2f6bff', 'barra' => null, 'oscuro' => '#171b22', 'claro' => '#ffffff', 'clasico' => true, 'menu' => 'horizontal'],
        'talonario' => ['nombre' => 'Talonario', 'texto' => 'Como el formulario preimpreso: verde, casilleros y renglones.', 'css' => 'assets/skins/talonario.css',
            'color' => '#00664a', 'icono' => '#00664a', 'barra' => null, 'oscuro' => '#202b26', 'claro' => '#e9ece6', 'clasico' => true, 'menu' => 'horizontal'],
        'vivo' => ['nombre' => 'En vivo', 'texto' => 'La factura se va armando a la vista mientras se carga. Menú al costado.', 'css' => 'assets/app.css',
            'color' => '#ff5d2a', 'icono' => '#0c2a33', 'barra' => '#0c2a33', 'oscuro' => '#21404a', 'claro' => '#dfe6e8', 'clasico' => false, 'menu' => 'lateral'],
    ];

    /** Con el que nace un cliente nuevo y el del sitio master. */
    public const NUEVO = 'vivo';

    /** Los que puede usar esta instalación. @return string[] nunca vacío */
    public static function permitidos(): array
    {
        return self::validos(Config::get('skins'));
    }

    /** Claves conocidas de una lista guardada, en el orden de LISTA; sin lista (o sin ninguna conocida) valen todos. @return string[] */
    public static function validos(mixed $lista): array
    {
        $ok = is_array($lista) ? array_values(array_intersect(array_keys(self::LISTA), $lista)) : [];
        return $ok !== [] ? $ok : array_keys(self::LISTA);
    }

    /**
     * El que se usa: el elegido si está permitido. Sin elegir, el master ve «En vivo» y un cliente que ya existía sigue con el original
     * hasta que elija (a los nuevos se les graba «En vivo» en el alta).
     */
    public static function actual(): string
    {
        $permitidos = self::permitidos();
        foreach ([(string) Configuracion::valor(self::CLAVE), InstanciasService::disponible() ? self::NUEVO : 'original'] as $s) {
            if (in_array($s, $permitidos, true)) {
                return $s;
            }
        }
        return $permitidos[0];
    }

    /** Un dato del skin en uso (o del que se pida). */
    public static function dato(string $que, ?string $skin = null): mixed
    {
        return self::LISTA[$skin ?? self::actual()][$que];
    }

    /** Usa las pantallas anteriores a «En vivo». */
    public static function clasico(): bool
    {
        return (bool) self::dato('clasico');
    }
}
