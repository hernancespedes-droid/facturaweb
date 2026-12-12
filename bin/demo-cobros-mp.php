<?php
declare(strict_types=1);

/*
 * Datos de ejemplo para mostrar «Cobros de Mercado Pago sin asignar» (0.85.0). Ver docs/demo-cobros-mercadopago.md.
 * Lo mismo hacen los botones «Preparar la demo» y «Limpiar la demo» de la bandeja (0.86.1, en modo simulado): la lógica está en MercadoPago\DemoCobros.
 *   php bin/demo-cobros-mp.php                 crea (o deja como al principio) los tres clientes de la demo con su deuda
 *   FACTURAWEB_HOST=demo.orgysis.site php bin/demo-cobros-mp.php   en una instalación de cliente
 *   php bin/demo-cobros-mp.php --limpiar       después de la demo: anula lo cobrado y deja los tres clientes inactivos (no aparecen en buscadores,
 *                                              el kiosco ni la bandeja). Correrlo sin --limpiar los vuelve a activar.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\App;
use App\Modules\MercadoPago\DemoCobros;
use App\Modules\MercadoPago\MercadoPago;

App::boot();
$demo = new DemoCobros();
if (($argv[1] ?? '') === '--limpiar') {
    $r = $demo->limpiar(0);
    if (!$r['ok']) {
        fwrite(STDERR, $r['error'] . "\n");
        exit(1);
    }
    echo "Demo limpia: los clientes de la demo quedaron inactivos.\n";
    exit(0);
}
$r = $demo->preparar(0);
if (!$r['ok']) {
    fwrite(STDERR, $r['error'] . "\n");
    exit(1);
}
foreach ($r['deudas'] as $nombre => $saldo) {
    printf("  %-16s debe $ %s\n", $nombre, number_format($saldo, 2, ',', '.'));
}
echo MercadoPago::modo() === 'simulado' ? "Listo. Abrí «Cobros de Mercado Pago sin asignar» y el simulador en el celular.\n"
    : "Listo. Ojo: Mercado Pago está en modo «" . MercadoPago::modo() . "»; el simulador de transferencias solo existe en modo simulado.\n";
