<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Auth\Guard;
use App\Modules\Creditos\CreditosController as C;

// Créditos personales (módulo «creditos», apagado por omisión en los clientes). Ver: creditos.ver; planes, límites y configuración: creditos.configurar.
// Se otorgan desde «Cómo se paga» de la factura o el presupuesto (creditos.otorgar). Las rutas fijas van antes que /{id}.
return function (Router $r): void {
    $ver = ['creditos.ver', 'creditos.otorgar'];
    $r->get('/creditos', Guard::permiso('creditos.ver', [C::class, 'index']));
    $r->get('/creditos/simulador', Guard::algun($ver, [C::class, 'simulador']));
    $r->get('/creditos/simular', Guard::algun($ver, [C::class, 'simular']));
    $r->get('/creditos/buscar-cliente', Guard::algun($ver, [C::class, 'buscarCliente']));
    $r->get('/creditos/planes', Guard::permiso('creditos.configurar', [C::class, 'planes']));
    $r->get('/creditos/planes/nuevo', Guard::permiso('creditos.configurar', [C::class, 'planNuevo']));
    $r->post('/creditos/planes', Guard::permiso('creditos.configurar', [C::class, 'planGuardar']));
    $r->get('/creditos/planes/{id}', Guard::permiso('creditos.configurar', [C::class, 'planEditar']));
    $r->post('/creditos/planes/{id}', Guard::permiso('creditos.configurar', [C::class, 'planGuardar']));
    $r->get('/creditos/limites', Guard::permiso('creditos.ver', [C::class, 'limites']));
    $r->get('/creditos/limites/{codigo}', Guard::permiso('creditos.ver', [C::class, 'limite']));
    $r->post('/creditos/limites/{codigo}', Guard::permiso('creditos.configurar', [C::class, 'limiteGuardar']));
    $r->get('/creditos/configuracion', Guard::permiso('creditos.configurar', [C::class, 'configuracion']));
    $r->post('/creditos/configuracion', Guard::permiso('creditos.configurar', [C::class, 'configuracionGuardar']));
    $r->get('/creditos/{id}', Guard::algun($ver, [C::class, 'ver']));
    $r->get('/creditos/{id}/contrato', Guard::algun($ver, [C::class, 'contrato']));
    $r->get('/creditos/{id}/libreta', Guard::algun($ver, [C::class, 'libreta']));
};
