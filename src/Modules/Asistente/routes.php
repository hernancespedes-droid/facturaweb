<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Asistente\AsistenteController as C;
use App\Modules\Auth\Guard;

// Asistente de IA flotante (0.87.0): lo usa todo usuario con sesión; el módulo «asistente» lo apaga por cliente (prefijo /asistente).
return function (Router $r): void {
    $r->post('/asistente/preguntar', Guard::auth([C::class, 'preguntar']));
};
