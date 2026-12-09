<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Auth\Guard;
use App\Modules\Sistema\SistemaController as C;

// Master y Administrador (cada acción controla el rol; migrar es solo del Master).
return function (Router $r): void {
    $r->get('/sistema', Guard::auth([C::class, 'index']));
    $r->post('/sistema/migrar', Guard::auth([C::class, 'migrar']));
    $r->post('/sistema/migrar-vfp', Guard::auth([C::class, 'migrarVfp']));
    // Mail de salida del sitio master (solo el Master en la principal; cada acción lo controla).
    $r->get('/sistema/mail', Guard::auth([\App\Modules\Sistema\MailController::class, 'form']));
    $r->post('/sistema/mail', Guard::auth([\App\Modules\Sistema\MailController::class, 'guardar']));
    $r->get('/sistema/mercadopago', Guard::auth([\App\Modules\Sistema\MercadoPagoController::class, 'form']));
    $r->post('/sistema/mercadopago', Guard::auth([\App\Modules\Sistema\MercadoPagoController::class, 'guardar']));
    // Nombres del menú para todos los clientes o para uno (0.84.0, D-218; solo el Master en la principal).
    $r->get('/sistema/menu-nombres', Guard::auth([\App\Modules\Sistema\NombresMenuController::class, 'form']));
    $r->post('/sistema/menu-nombres', Guard::auth([\App\Modules\Sistema\NombresMenuController::class, 'guardar']));
    $r->post('/sistema/mail/quitar', Guard::auth([\App\Modules\Sistema\MailController::class, 'quitar']));
    // Instalación sin SSH: solo con instalar_token en config/local.php y sin ningún Master todavía.
    $r->get('/instalar', [\App\Modules\Sistema\InstalarController::class, 'form']);
    $r->post('/instalar', [\App\Modules\Sistema\InstalarController::class, 'instalar']);
};
