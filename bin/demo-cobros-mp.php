<?php
declare(strict_types=1);

/*
 * Datos de ejemplo para mostrar «Cobros de Mercado Pago sin asignar» (0.85.0). Ver docs/demo-cobros-mercadopago.md.
 *   php bin/demo-cobros-mp.php                 crea (o deja como al principio) los tres clientes de la demo con su deuda
 *   FACTURAWEB_HOST=demo.orgysis.site php bin/demo-cobros-mp.php   en una instalación de cliente
 *   php bin/demo-cobros-mp.php --limpiar       después de la demo: anula lo cobrado y deja los tres clientes inactivos (no aparecen en buscadores,
 *                                              el kiosco ni la bandeja). Correrlo sin --limpiar los vuelve a activar.
 *
 * Clientes 99751 JUAN MERCERIA (debe 30.000 + 70.000), 99753 ANA TEXTIL SRL (45.500, CUIT 30-71111115-4) y 99754 LUCAS MODAS (12.000)
 * (códigos y CUIT sin el dígito 2: el recorrido general busca «E2E» y el listado también compara los números del texto con el código).
 * La deuda son presupuestos a cuenta corriente (PR: comprobante interno, nunca va a ARCA ni al IVA), así la demo no toca nada fiscal.
 * Correrlo otra vez deja todo como al principio: anula los recibos de esos clientes, borra los ingresos simulados y la memoria de pagadores.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\App;
use App\Core\Db;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\CuentaCorriente\CuentaCorrienteService;
use App\Modules\MercadoPago\MercadoPago;

App::boot();
$pdo = Db::pdo();
const CLIENTES = [
    99751 => ['JUAN MERCERIA', null, [30000, 70000]],
    99753 => ['ANA TEXTIL SRL', 30711111154, [45500]],
    99754 => ['LUCAS MODAS', null, [12000]],
];
$codigos = implode(',', array_keys(CLIENTES));

// 1. Lo de una demo anterior: recibos anulados (la deuda vuelve), ingresos simulados, asignaciones y memoria de pagadores
$cc = new CuentaCorrienteService();
foreach ($pdo->query("SELECT id FROM cobra WHERE cliente IN ({$codigos}) AND estado <> 'A' ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    $r = $cc->anularRecibo((int) $id, 0);
    if (!$r['ok']) {
        fwrite(STDERR, "No se pudo anular el recibo {$id}: {$r['error']}\n");
    }
}
$pdo->exec("DELETE a FROM mp_asignaciones a JOIN mp_ingresos i ON i.id = a.ingreso_id WHERE i.modo = 'S'");
$pdo->exec("DELETE p FROM mp_ia_propuestas p JOIN mp_ingresos i ON i.id = p.ingreso_id WHERE i.modo = 'S'");
$pdo->exec("DELETE FROM mp_ingresos WHERE modo = 'S'");
$pdo->exec("DELETE FROM mp_pagadores WHERE cliente IN ({$codigos})");
if (($argv[1] ?? '') === '--limpiar') {
    $pdo->exec("UPDATE clientes SET activo = 0 WHERE codigo IN ({$codigos})");
    echo "Demo limpia: los clientes de la demo quedaron inactivos.\n";
    exit(0);
}

// 2. Los clientes y su deuda (un presupuesto a cuenta corriente por importe, solo si no está)
$suc = (int) $pdo->query('SELECT codigo FROM sucursales WHERE prefijo > 0 ORDER BY codigo LIMIT 1')->fetchColumn();
if ($suc === 0) {
    fwrite(STDERR, "No hay sucursales: cargá una en Tablas → Sucursales.\n");
    exit(1);
}
$svc = new ComprobantesService();
foreach (CLIENTES as $cod => [$nombre, $cuit, $importes]) {
    $pdo->prepare('INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, cuit, forma_pago, activo) VALUES (?, ?, ?, ?, ?, ?, 2, 1)
        ON DUPLICATE KEY UPDATE razon_social = VALUES(razon_social), cuit = VALUES(cuit), activo = 1')
        ->execute([$cod, $nombre, 'DEMO', 'DEMO', $cuit !== null ? 7 : 3, $cuit]);
    // la deuda de una demo anterior (0.85.0) con el CUIT viejo de ANA: el recorrido general busca «E2E» y el listado compara el CUIT con el «2»
    $pdo->prepare("UPDATE subdiario SET cuit_cliente = ? WHERE cliente = ? AND tipo = 'PR'")->execute([$cuit, $cod]);
    $st = $pdo->prepare("SELECT COUNT(*) FROM ctact WHERE cliente = ? AND tipo = 'PR'");
    $st->execute([$cod]);
    if ((int) $st->fetchColumn() > 0) {
        continue;
    }
    foreach ($importes as $i => $imp) {
        $r = $svc->armar(['tipo' => 'PR', 'cliente' => (string) $cod, 'sucursal' => (string) $suc, 'forma_pago' => '2',
            'items' => [['articulo' => '', 'descripcion' => 'Mercadería (demo ' . ($i + 1) . ')', 'cantidad' => '1', 'precio' => number_format($imp, 2, ',', ''), 'alicuota' => '21']]], true);
        if (!$r['ok']) {
            fwrite(STDERR, "No se pudo armar la deuda de {$nombre}: " . json_encode($r['errores'], JSON_UNESCAPED_UNICODE) . "\n");
            exit(1);
        }
        $svc->emitir($r['cbte'], bin2hex(random_bytes(16)), 0);
    }
}
foreach (CLIENTES as $cod => [$nombre]) {
    $st = $pdo->prepare('SELECT COALESCE(SUM(IF(tico < 7, saldo, -saldo)), 0) FROM ctact WHERE cliente = ? AND saldo > 0.004');
    $st->execute([$cod]);
    printf("  %-16s debe $ %s\n", $nombre, number_format((float) $st->fetchColumn(), 2, ',', '.'));
}
echo MercadoPago::modo() === 'simulado' ? "Listo. Abrí «Cobros de Mercado Pago sin asignar» y el simulador en el celular.\n"
    : "Listo. Ojo: Mercado Pago está en modo «" . MercadoPago::modo() . "»; el simulador de transferencias solo existe en modo simulado.\n";
