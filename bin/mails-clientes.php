<?php
declare(strict_types=1);

/*
 * Sigue el envío de «Mails a clientes» en marcha. No hace falta: lo empujan las pantallas abiertas. Sirve para un cron del hosting (cada 5 minutos),
 * así un envío largo termina aunque nadie tenga el sistema abierto. Respeta el tope por hora y nunca manda a la vez que otra pantalla:
 *
 *   php bin/mails-clientes.php                                  instalación principal
 *   FACTURAWEB_HOST=cliente.dominio.com php bin/mails-clientes.php   una instalación de cliente
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

use App\App;
use App\Core\Db;
use App\Core\Modulos;
use App\Modules\MailsClientes\EnviosService;

App::boot();
if (!Modulos::activo('mails_clientes') || \App\Modules\Instancias\Suscripcion::bloqueada()) {
    fwrite(STDOUT, "Mails a clientes no está habilitado en esta instalación.\n");
    exit(0);
}
$svc = new EnviosService();
$fin = microtime(true) + 240;
while (microtime(true) < $fin && ($id = Db::pdo()->query("SELECT id FROM envios_mail WHERE estado = 'E' ORDER BY id LIMIT 1")->fetchColumn()) !== false) {
    $r = $svc->procesar((int) $id, 20, 30);
    fwrite(STDOUT, "Envío {$id}: {$r['enviados']} de {$r['total']} enviados, {$r['fallados']} no salieron.\n");
    if (isset($r['espera'])) {
        break; // tope por hora u otra pantalla mandando: sigue en la próxima corrida
    }
}
