<?php
/**
 * Conciliar el banco → elegir a mano con qué movimientos del sistema se concilia un renglón (uno o varios que sumen lo mismo).
 * @var array<string,mixed> $m @var array<int,array<string,mixed>> $opciones @var bool $recibos
 */
$imp = (float) $m['importe'];
?>
<div class="page-head">
    <div><p class="eyebrow">Conciliar el banco</p><h1>¿Con qué se concilia?</h1>
        <p><?= e(fecha($m['fecha'])) ?> · <?= e($m['descripcion']) ?> · <b><?= $imp > 0 ? 'Entra' : 'Sale' ?> <?= e(plata_dec(abs($imp))) ?></b></p></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/conciliacion/' . (int) $m['conciliacion_id']) . '#r' . (int) $m['id']) ?>">Volver</a></div>
</div>
<?php if ($opciones === []): ?>
<p class="alerta alerta-info">No hay movimientos del sistema sin conciliar <?= $imp > 0 ? 'que entren' : 'que salgan' ?> por esta cuenta en los 45 días alrededor de esa fecha.
    <?= $imp > 0 && $recibos ? 'Si es el pago de un cliente, <a href="' . e(url('/recibos/nuevo')) . '" target="_blank" rel="noopener">hacé el recibo</a> con transferencia y volvé.' : '' ?></p>
<?php else: ?>
<form method="post" action="<?= e(url('/conciliacion/renglon/' . (int) $m['id'] . '/conciliar')) ?>" id="form-elegir" data-elegir data-objetivo="<?= e(number_format($imp, 2, '.', '')) ?>"><?= csrf_field() ?>
    <input type="hidden" name="desde" value="elegir">
    <p class="small muted">Tildá uno o varios (por ejemplo, varios cobros con tarjeta que el banco acreditó juntos): tienen que sumar lo mismo que el renglón del banco.</p>
    <div class="table-wrap"><table class="table table-cards" id="tabla-elegir">
        <thead><tr><th></th><th>Fecha</th><th>Movimiento</th><th>Cliente o proveedor</th><th class="num">Importe</th><th class="num">Días</th></tr></thead>
        <tbody><?php foreach ($opciones as $o): ?>
            <tr><td><input type="checkbox" name="claves[]" value="<?= e($o['clave']) ?>" data-importe="<?= e(number_format($o['importe'], 2, '.', '')) ?>" aria-label="Elegir"></td>
                <td data-label="Fecha" class="nw"><?= e(fecha($o['fecha'])) ?></td>
                <td data-label="Movimiento"><?= e($o['texto']) ?><?= abs($o['importe'] - $imp) < 0.01 ? ' <span class="pill pill-ok">mismo importe</span>' : '' ?></td>
                <td data-label="Cliente o proveedor"><?= e($o['nombre']) ?></td>
                <td data-label="Importe" class="num"><?= e(plata_dec(abs($o['importe']))) ?></td>
                <td data-label="Días" class="num"><?= (int) $o['dias'] ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <div class="toolbar"><span>Elegido: <b data-elegido>$ 0,00</b> de <b><?= e(plata_dec(abs($imp))) ?></b></span>
        <button class="btn" type="submit" data-conciliar disabled>Conciliar</button></div>
</form>
<script src="<?= e(asset('assets/conciliacion.js')) ?>" defer></script>
<?php endif; ?>
