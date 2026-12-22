<?php
declare(strict_types=1);

use App\Http\Router;
use App\Modules\Auth\Guard;
use App\Modules\MailsClientes\BajaController as B;
use App\Modules\MailsClientes\MailsClientesController as C;

// Mails a clientes (0.89.0, D-243…D-248), módulo mails_clientes, permiso clientes.mails.
return function (Router $r): void {
    $p = static fn (string $m): \Closure => Guard::permiso('clientes.mails', [C::class, $m]);
    $r->get('/mails-clientes', $p('index'));
    $r->get('/mails-clientes/nuevo', $p('nuevo'));
    $r->post('/mails-clientes/nuevo', $p('grabar'));
    $r->get('/mails-clientes/bajas', $p('bajas'));
    $r->post('/mails-clientes/bajas', $p('cargarBaja'));
    $r->post('/mails-clientes/bajas/quitar', $p('quitarBaja'));
    $r->get('/mails-clientes/{id}', $p('ver'));
    $r->get('/mails-clientes/{id}/editar', $p('editar'));
    $r->post('/mails-clientes/{id}/editar', $p('grabar'));
    $r->get('/mails-clientes/{id}/archivo/{archivo}', $p('archivo'));
    $r->post('/mails-clientes/{id}/prueba', $p('prueba'));
    $r->post('/mails-clientes/{id}/enviar', $p('enviar'));
    $r->post('/mails-clientes/{id}/procesar', $p('procesar'));
    $r->post('/mails-clientes/{id}/accion', $p('accion'));
    // Sin sesión: el enlace de baja del mail muestra un botón (los antivirus abren los enlaces solos) y el botón o el programa de correo
    // (List-Unsubscribe-Post, sin formulario nuestro) mandan el POST. Va por /api/v1 porque ese POST no puede traer el token del formulario.
    $r->get('/mails/baja/{token}', [B::class, 'ver']);
    $r->post('/api/v1/mails/baja/{token}', [B::class, 'confirmar']);
};
