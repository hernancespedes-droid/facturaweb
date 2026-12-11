<?php
/** La bandeja (también la devuelve ?parcial=1 cuando entra plata). @var array<int,array<string,mixed>> $bandeja */
use App\Modules\MercadoPago\Asignador;
use App\Modules\MercadoPago\IngresosService;

$plata = static fn ($v) => number_format((float) $v, 2, ',', '.');
$altas = array_values(array_filter($bandeja, static fn ($x) => $x['propuesta']['confianza'] === Asignador::ALTA));
$clase = [Asignador::ALTA => 'badge-ok', Asignador::MEDIA => 'badge-warn', Asignador::BAJA => 'badge-off'];
?>
<div class="kpis">
    <div class="kpi"><span>Sin asignar</span><b data-mp-sin-asignar><?= count($bandeja) ?></b></div>
    <div class="kpi"><span>Importe</span><b>$ <?= e($plata(array_sum(array_column($bandeja, 'monto')))) ?></b></div>
    <div class="kpi"><span>Confianza alta</span><b><?= count($altas) ?></b></div>
</div>
<?php if ($altas !== []): ?>
<form method="post" action="<?= e(url('/mercadopago/asignar/confirmar-altas')) ?>" class="toolbar"><?= csrf_field() ?>
    <?php foreach ($altas as $x): ?><input type="hidden" name="ids[]" value="<?= (int) $x['id'] ?>"><?php endforeach; ?>
    <button class="btn" type="submit" data-mp-confirmar-altas>Confirmar <?= count($altas) === 1 ? 'la de confianza alta' : 'las ' . count($altas) . ' de confianza alta' ?></button>
</form>
<?php endif; ?>
<?php if ($bandeja === []): ?>
    <p class="muted vacio" data-mp-bandeja-vacia>No hay cobros de Mercado Pago sin asignar. Cuando entre una transferencia va a sonar y aparecer acá.</p>
<?php else: ?>
<div class="table-wrap"><table class="table table-cards" data-mp-tabla>
    <thead><tr><th>Entró</th><th>Importe</th><th>Quién pagó</th><th>Concepto</th><th>Propuesta</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($bandeja as $x): $p = $x['propuesta']; ?>
        <tr data-mp-fila="<?= (int) $x['id'] ?>" data-confianza="<?= e($p['confianza']) ?>">
            <td data-label="Entró" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $x['fecha']))) ?><br><span class="small muted"><?= e(IngresosService::medio((string) $x['medio'])) ?><?= $x['modo'] === 'S' ? ' · simulado' : '' ?></span></td>
            <td data-label="Importe" class="num"><b><?= e($plata($x['monto'])) ?></b></td>
            <td data-label="Quién pagó"><?= e((string) $x['pagador']) ?><?= $x['pagador_doc'] !== '' ? '<br><span class="small muted">' . e((string) $x['pagador_doc']) . '</span>' : '' ?></td>
            <td data-label="Concepto"><?= $x['descripcion'] !== '' ? e((string) $x['descripcion']) : '<span class="muted">—</span>' ?></td>
            <td data-label="Propuesta">
                <span class="badge <?= $clase[$p['confianza']] ?>" title="<?= (int) $p['puntos'] ?> puntos">Confianza <?= e(mb_strtolower(Asignador::NOMBRES[$p['confianza']])) ?></span>
                <?php if ($p['cliente'] !== null): ?>
                    <b data-mp-propuesto><?= e($p['nombres'][$p['cliente']] ?? '') ?></b>
                    <br><span class="small"><?php $n = count($p['imputar']); ?><?= $n > 0 ? 'Cancela ' . $n . ($n === 1 ? ' factura' : ' facturas') : 'Sin facturas que cancelar' ?><?= $p['anticipo'] > 0 ? ' · ' . e(plata_dec($p['anticipo'])) . ' a cuenta' : '' ?><?= isset($p['deuda']) ? ' · debía ' . e(plata_dec($p['deuda'])) : '' ?></span>
                <?php elseif ($p['candidatos'] !== []): ?>
                    <span class="small">¿Es de <?php foreach ($p['candidatos'] as $i => $c): ?><?= $i > 0 ? ($i === count($p['candidatos']) - 1 ? ' o ' : ', ') : '' ?><a href="<?= e(url('/mercadopago/asignar/' . (int) $x['id'] . '?cliente=' . (int) $c['codigo'])) ?>"><?= e($p['nombres'][$c['codigo']] ?? '') ?></a><?php endforeach; ?>?</span>
                <?php else: ?>
                    <span class="small muted">No se encontró a quién corresponde.</span>
                <?php endif; ?>
                <?php if ($p['motivos'] !== [] && $p['cliente'] !== null): ?><br><span class="small muted"><?= e(implode(' · ', $p['motivos'])) ?></span><?php endif; ?>
            </td>
            <td data-label="" class="acciones-fila">
                <?php if ($p['cliente'] !== null): ?>
                <form method="post" action="<?= e(url('/mercadopago/asignar/' . (int) $x['id'] . '/confirmar')) ?>"><?= csrf_field() ?>
                    <input type="hidden" name="cliente" value="<?= (int) $p['cliente'] ?>"><input type="hidden" name="confianza" value="<?= e($p['confianza']) ?>">
                    <button class="btn btn-sm" type="submit" data-mp-confirmar>Confirmar</button></form>
                <?php endif; ?>
                <a class="btn btn-sm btn-ghost" href="<?= e(url('/mercadopago/asignar/' . (int) $x['id'])) ?>" data-mp-elegir><?= $p['cliente'] !== null ? 'Cambiar' : 'Elegir cliente' ?></a>
                <form method="post" action="<?= e(url('/mercadopago/asignar/' . (int) $x['id'] . '/no-es')) ?>"><?= csrf_field() ?>
                    <button class="btn btn-sm btn-ghost" type="submit" title="Una venta cobrada por otro lado, plata propia, un préstamo…" data-mp-no-es>No es cobranza</button></form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
