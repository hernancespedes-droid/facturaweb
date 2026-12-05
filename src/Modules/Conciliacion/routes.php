<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Auth\Guard;
use App\Modules\Conciliacion\ConciliacionController as C;

// Conciliar el banco (0.81.0, módulo conciliacion_banco, D-200…D-206). conciliacion.ver: mirar; conciliacion.conciliar: subir, conciliar y las cuentas.
return function (Router $r): void {
    $r->get('/conciliacion', Guard::permiso('conciliacion.ver', [C::class, 'index']));
    $r->post('/conciliacion/cuentas', Guard::permiso('conciliacion.conciliar', [C::class, 'guardarCuenta']));
    $r->post('/conciliacion/subir', Guard::permiso('conciliacion.conciliar', [C::class, 'subir']));
    $r->get('/conciliacion/columnas', Guard::permiso('conciliacion.conciliar', [C::class, 'columnas']));
    $r->post('/conciliacion/columnas', Guard::permiso('conciliacion.conciliar', [C::class, 'guardarColumnas']));
    $r->get('/conciliacion/renglon/{id}/elegir', Guard::permiso('conciliacion.conciliar', [C::class, 'elegir']));
    $r->post('/conciliacion/renglon/{id}/conciliar', Guard::permiso('conciliacion.conciliar', [C::class, 'conciliar']));
    $r->post('/conciliacion/renglon/{id}/marcar', Guard::permiso('conciliacion.conciliar', [C::class, 'marcar']));
    $r->post('/conciliacion/renglon/{id}/deshacer', Guard::permiso('conciliacion.conciliar', [C::class, 'deshacer']));
    $r->get('/conciliacion/{id}', Guard::permiso('conciliacion.ver', [C::class, 'ver']));
    $r->post('/conciliacion/{id}/seguras', Guard::permiso('conciliacion.conciliar', [C::class, 'seguras']));
    $r->post('/conciliacion/{id}/eliminar', Guard::permiso('conciliacion.conciliar', [C::class, 'eliminar']));
};
