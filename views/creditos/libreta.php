<?php
/** Libreta de pagos: un cupón por cuota (talón para el cliente y para el comercio). @var array<string,mixed> $c @var array<string,mixed> $empresa */
$p = static fn ($x) => '$ ' . number_format((float) $x, 2, ',', '.');
?><!doctype html>
<html lang="es-AR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Libreta de pagos del crédito N.º <?= (int) $c['id'] ?></title>
    <?php require __DIR__ . '/_imprimir_estilo.php'; ?>
    <style>
        .cupon { display: grid; grid-template-columns: 1fr 1.6fr; border: 1px dashed #000; margin-bottom: 3mm; break-inside: avoid; }
        .cupon > div { padding: 2.5mm 3mm; }
        .cupon > div + div { border-left: 1px dashed #000; }
        .cupon .t { font-size: 10px; text-transform: uppercase; letter-spacing: .05em; }
        .cupon .imp { font-size: 17px; font-weight: 700; }
        .cupon .pagada { font-weight: 700; }
    </style>
</head>
<body>
<div class="acciones"><button type="button" onclick="window.print()">Imprimir</button><a href="<?= e(url('/creditos/' . (int) $c['id'])) ?>">Volver al crédito</a></div>
<main class="hoja">
    <header class="cab">
        <div><div class="empresa"><?= e((string) ($empresa['empresa'] ?? '')) ?></div><div><?= !empty($empresa['tk_direccion']) ? e($empresa['tk_direccion']) : '' ?><?= !empty($empresa['tk_telefono']) ? ' · Tel. ' . e($empresa['tk_telefono']) : '' ?></div></div>
        <div class="dato"><h1>Libreta de pagos</h1>Crédito N.º <?= (int) $c['id'] ?> · <?= e($c['razon_social']) ?> (<?= (int) $c['cliente'] ?>)</div>
    </header>
    <?php foreach ($c['cuotas'] as $q): ?>
        <div class="cupon">
            <div><div class="t">Talón para el comercio</div>Crédito <?= (int) $c['id'] ?> · cuota <?= (int) $q['numero'] ?>/<?= (int) $c['cantidad'] ?><br>
                <?= e($c['razon_social']) ?><br>Vence <?= e(fecha($q['vencimiento'])) ?> · <b><?= e($p($q['total'])) ?></b></div>
            <div><div class="t">Cuota <?= (int) $q['numero'] ?> de <?= (int) $c['cantidad'] ?> · para el cliente</div>
                <div>Vencimiento <b><?= e(fecha($q['vencimiento'])) ?></b></div>
                <div class="imp"><?= e($p($q['total'])) ?></div>
                <div><?= $q['estado'] === 'pagada' ? '<span class="pagada">PAGADA</span>' : 'Pagado el ____/____/______ · Recibió ______________' ?></div></div>
        </div>
    <?php endforeach; ?>
    <p style="font-size:10.5px">Pasado el vencimiento, la cuota devenga intereses por mora. Conservá esta libreta y pedí el recibo de cada pago.</p>
</main>
</body>
</html>
