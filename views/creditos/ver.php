<?php
/** @var array<string,mixed> $c el de CreditosService::ver() */
use App\Modules\Comprobantes\Tipos;
use App\Modules\Creditos\CreditoCalculo;
use App\Modules\Creditos\CreditosService;

$cb = $c['comprobante'];
$badge = ['pagada' => 'badge-ok', 'vencida' => 'badge-off', 'parcial' => 'badge-warn', 'a vencer' => ''];
$saldo = (float) $c['saldo'];
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales</p>
        <h1>Crédito N.º <?= (int) $c['id'] ?> <?= $saldo <= 0.004 ? '<span class="badge badge-ok">Cancelado</span>' : ((float) $c['vencido'] > 0.004 ? '<span class="badge badge-off">Con cuotas vencidas</span>' : '<span class="badge">Al día</span>') ?></h1>
        <p class="muted small"><?= e(fecha($c['fecha'])) ?> · <?= e($c['plan_nombre']) ?><?= $c['usuario'] ? ' · otorgó ' . e($c['usuario']) : '' ?></p></div>
    <div class="acciones">
        <a class="btn" href="<?= e(url('/creditos/' . (int) $c['id'] . '/contrato')) ?>" target="_blank" rel="noopener">Contrato para firmar</a>
        <a class="btn btn-ghost" href="<?= e(url('/creditos/' . (int) $c['id'] . '/libreta')) ?>" target="_blank" rel="noopener">Libreta de pagos</a>
        <?php if ($saldo > 0.004 && puede('ctacte.cobrar')): ?><a class="btn btn-ghost" href="<?= e(url('/recibos/nuevo') . '?cliente=' . (int) $c['cliente']) ?>">Cobrar cuotas</a><?php endif; ?>
    </div>
</div>

<div class="grid-2">
    <section class="card">
        <h2>Cliente</h2>
        <p><b><?= e($c['razon_social']) ?></b> <small class="muted">(<?= (int) $c['cliente'] ?>)</small><br>
            <?= $c['cuit'] ? 'CUIT ' . e(cuit_texto($c['cuit'])) . '<br>' : '' ?>
            <?= e(trim((string) $c['domicilio'] . ' ' . (string) $c['localidad'])) ?><?= $c['telefono'] ? '<br>Tel. ' . e($c['telefono']) : '' ?></p>
        <p class="small">
            <?php if (puede('ctacte.ver')): ?><a href="<?= e(url('/cuenta-corriente/cliente/' . (int) $c['cliente'])) ?>">Cuenta corriente</a> · <?php endif; ?>
            <a href="<?= e(url('/creditos/limites/' . (int) $c['cliente'])) ?>">Límite de crédito</a>
        </p>
        <?php if ($c['garantes'] !== []): ?>
            <h3>Garante</h3>
            <?php foreach ($c['garantes'] as $g): ?>
                <p><b><?= e($g['razon_social']) ?></b> <small class="muted">(<?= (int) $g['cliente'] ?>)</small><?= $g['cuit'] ? ' · CUIT ' . e(cuit_texto($g['cuit'])) : '' ?><?= $g['telefono'] ? ' · Tel. ' . e($g['telefono']) : '' ?></p>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($cb !== null): ?>
            <h3>Venta</h3>
            <p><a href="<?= e(url('/comprobantes/' . (int) $cb['fe_clave'])) ?>"><?= e(Tipos::titulo((string) $cb['tipo'], (string) $cb['letra'])) ?> <?= e(numero_visible($cb)) ?></a>
                del <?= e(fecha($cb['fecha'])) ?> por <?= e(plata_dec($cb['neto'])) ?></p>
        <?php endif; ?>
    </section>
    <section class="card">
        <h2>Condiciones</h2>
        <dl class="datos">
            <div><dt>Precio de contado</dt><dd><?= e(plata_dec($c['contado'])) ?></dd></div>
            <div><dt>Anticipo</dt><dd><?= e(plata_dec($c['anticipo'])) ?></dd></div>
            <div><dt>Monto financiado</dt><dd><?= e(plata_dec($c['capital'])) ?></dd></div>
            <div><dt>Intereses</dt><dd><?= e(plata_dec($c['interes'])) ?></dd></div>
            <div><dt>Cuotas</dt><dd><?= (int) $c['cantidad'] ?> <?= e(CreditoCalculo::textoFrecuencia((string) $c['frecuencia'])) ?> de <?= e(plata_dec($c['valor_cuota'])) ?> (total <?= e(plata_dec($c['total'])) ?>)</dd></div>
            <div><dt>Tasas</dt><dd>TNA <?= e(CreditosService::pct((float) $c['tna'])) ?> · TEA <?= e(CreditosService::pct((float) $c['tea'])) ?> · <b>CFT <?= e(CreditosService::pct((float) $c['cft'])) ?></b></dd></div>
            <div><dt>Pagado</dt><dd><?= e(plata_dec($c['pagado'])) ?></dd></div>
            <div><dt>Falta pagar</dt><dd><b><?= e(plata_dec($saldo)) ?></b><?= (float) $c['vencido'] > 0.004 ? ' · vencido ' . e(plata_dec($c['vencido'])) : '' ?></dd></div>
            <?php if ($c['autorizo']): ?><div><dt>Límite</dt><dd>Se pasó del límite con autorización de <?= e($c['autorizo']) ?></dd></div><?php endif; ?>
        </dl>
    </section>
</div>

<section class="card">
    <h2>Plan de pagos</h2>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>Cuota</th><th>Vencimiento</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">Cuota</th><th class="num">Pagado</th><th class="num">Falta</th><th>Estado</th></tr></thead>
        <tbody>
        <?php foreach ($c['cuotas'] as $q): ?>
            <tr><td data-label="Cuota" class="nw"><?= (int) $q['numero'] ?>/<?= (int) $c['cantidad'] ?></td>
                <td data-label="Vencimiento" class="nw"><?= e(fecha($q['vencimiento'])) ?></td>
                <td data-label="Capital" class="num nw"><?= e(plata_dec($q['capital'])) ?></td>
                <td data-label="Interés" class="num nw"><?= e(plata_dec($q['interes'])) ?></td>
                <td data-label="Cuota" class="num nw"><?= e(plata_dec($q['total'])) ?></td>
                <td data-label="Pagado" class="num nw"><?= e(plata_dec($q['pagado'])) ?></td>
                <td data-label="Falta" class="num nw"><?= e(plata_dec((float) ($q['saldo'] ?? $q['total']))) ?></td>
                <td data-label="Estado"><span class="badge <?= e($badge[$q['estado']] ?? '') ?>"><?= e(ucfirst($q['estado'])) ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th colspan="2">Totales</th><th class="num nw"><?= e(plata_dec($c['capital'])) ?></th><th class="num nw"><?= e(plata_dec($c['interes'])) ?></th>
            <th class="num nw"><?= e(plata_dec($c['total'])) ?></th><th class="num nw"><?= e(plata_dec($c['pagado'])) ?></th><th class="num nw"><?= e(plata_dec($saldo)) ?></th><th></th></tr></tfoot>
    </table></div>
</section>
