<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Auth\Guard;
use App\Modules\Compartir\CompartirController as C;

return function (Router $r): void {
    // Compartir un listado (D-193): cualquiera con sesión; el archivo se arma con SUS permisos (si no puede ver el listado, no lo comparte).
    $r->post('/compartir/mail', Guard::auth([C::class, 'mail']));
    $r->post('/compartir/enlace', Guard::auth([C::class, 'enlace']));
    // Sin sesión: el enlace que se manda por WhatsApp (token largo, vence en 7 días).
    $r->get('/compartido/{token}', [C::class, 'descargar']);
};
