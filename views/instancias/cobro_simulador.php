<?php
/** @var array<string,mixed> $s */
use App\Modules\Instancias\CobroSuscripcion;
?>
<p><a href="<?= e(url('/instancias/editar?host=' . rawurlencode((string) $s['instancia']))) ?>#cobro-mp">← Volver a <?= e((string) $s['instancia']) ?></a></p>
<div class="page-head"><div><p class="eyebrow">MERCADO PAGO SIMULADO: nada de esto es un cobro real</p><h1>Suscripción de <?= e((string) $s['instancia']) ?></h1></div></div>
<section class="card">
    <p><b><?= e((string) $s['motivo']) ?></b> · <?= e(plata_dec((float) $s['importe'])) ?> por mes · <?= e((string) $s['pagador_mail']) ?></p>
    <p>Estado: <b data-mp-sim-estado="<?= e((string) $s['estado']) ?>"><?= e(CobroSuscripcion::ESTADOS[$s['estado']] ?? $s['estado']) ?></b></p>
    <form method="post" action="<?= e(url('/instancias/cobro/simulador')) ?>" class="acciones">
        <?= csrf_field() ?><input type="hidden" name="ref" value="<?= e((string) $s['referencia']) ?>">
        <?php if ($s['estado'] === 'pending'): ?>
            <button class="btn" name="que" value="autorizar" type="submit">Adherir la tarjeta (como el cliente)</button>
        <?php elseif ($s['estado'] === 'authorized'): ?>
            <button class="btn" name="que" value="cobrada" type="submit">Debitar una cuota: cobrada</button>
            <button class="btn btn-danger" name="que" value="rechazada" type="submit">Debitar una cuota: rechazada</button>
        <?php else: ?>
            <p class="small">En este estado no hay nada para simular.</p>
        <?php endif; ?>
    </form>
</section>
