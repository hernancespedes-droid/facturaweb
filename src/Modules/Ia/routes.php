<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Auth\Guard;
use App\Modules\Ia\IaApi as A;
use App\Modules\Ia\IaController as C;

// IA incluida (0.80.0): la API la usan los clientes con su clave de soporte (solo responde en la principal); la pantalla controla quién entra en cada acción.
return function (Router $r): void {
    $r->post('/api/v1/ia/preguntar', [A::class, 'preguntar']);
    $r->post('/api/v1/ia/saldo', [A::class, 'saldo']);
    $r->get('/sistema/ia', Guard::auth([C::class, 'index']));
    $r->post('/sistema/ia', Guard::auth([C::class, 'fijar']));
    $r->post('/sistema/ia/clave', Guard::auth([C::class, 'guardarClave']));
};
