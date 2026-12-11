<?php
/** Simulador de transferencias (modo simulado): se abre en el celular para mostrarle al cliente que el aviso viene «de afuera». @var ?string $enviado */
?>
<div class="page-head"><div><p class="eyebrow">Mercado Pago simulado</p><h1>Simulador de transferencias</h1>
    <p class="muted small">Hace de cuenta que alguien transfiere a la cuenta de Mercado Pago. En la otra pantalla («Cobros de Mercado Pago sin asignar») suena el aviso y aparece la propuesta.
        Los pagos son de mentira: solo existe en modo simulado.</p></div></div>
<?php if ($enviado !== null): ?><p class="alerta alerta-ok" role="status" data-mp-sim-enviado><?= e($enviado) ?></p><?php endif; ?>
<form method="post" action="<?= e(url('/mercadopago/asignar/simulador')) ?>" class="card form-grid mp-simulador" data-enter="enviar">
    <?= csrf_field() ?>
    <label class="field"><span>Quién transfiere</span><input name="pagador" maxlength="100" placeholder="Pedro Gómez" autocomplete="off"></label>
    <label class="field"><span>CUIT, CUIL o DNI (opcional)</span><input name="doc" inputmode="numeric" maxlength="13" placeholder="20-12345678-9" autocomplete="off"></label>
    <label class="field"><span>Importe</span><input name="monto" inputmode="decimal" data-decimales="2" required placeholder="0,00" autocomplete="off"></label>
    <label class="field"><span>Concepto (opcional)</span><input name="concepto" maxlength="120" placeholder="cuenta Juan" autocomplete="off"></label>
    <div class="acciones"><button class="btn" type="submit" data-mp-sim-enviar>Transferir</button></div>
</form>
