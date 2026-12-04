<?php
/** @var array<string,mixed> $datos */
/** @var array<string,string> $errores */
/** @var string $origen 'pantalla' | 'archivo' | '' */
/** @var bool $tieneToken */
/** @var bool $tieneSecreto */
$err = static fn (string $k): string => isset($errores[$k]) ? '<small class="field-error">' . e($errores[$k]) . '</small>' : '';
$v = static fn (string $k): string => e((string) ($datos[$k] ?? ''));
?>
<div class="page-head">
    <div>
        <p class="eyebrow">Sistema</p>
        <h1>Mercado Pago</h1>
        <p class="muted">La cuenta de Mercado Pago de este sitio: cobra las suscripciones de los clientes (Instalaciones → Administrar) y las ventas con QR o link.</p>
    </div>
</div>

<?php if ($errores !== []): ?><div class="alerta alerta-error" role="alert">Revisá los campos marcados.</div><?php endif; ?>

<section class="card">
    <p class="small">
        <?php if ($origen === 'pantalla'): ?>Hoy se usa lo cargado en esta pantalla.
        <?php elseif ($origen === 'archivo'): ?>Hoy se usa lo de <code>config/local.php</code>. Lo que guardes acá pasa a tener prioridad.
        <?php else: ?><b>Mercado Pago está apagado</b> en este sitio.<?php endif; ?>
    </p>
    <p class="small muted">Los datos salen de <a href="https://www.mercadopago.com.ar/developers/panel/app" target="_blank" rel="noopener">Tus integraciones</a> → la aplicación (FacturaWeb OyS):
        «Credenciales de producción» → Access Token, y «Webhooks» → Clave secreta. En Webhooks tiene que estar esta URL con los eventos Pagos y Planes y suscripciones:<br>
        <code data-mp-url-webhook><?= e(url_absoluta(url('/api/v1/mercadopago/webhook'))) ?></code></p>
    <p class="small muted">Cada cliente tiene su propio Mercado Pago, en Sistema → Instalaciones de clientes → Administrar.</p>
</section>

<form method="post" action="<?= e(url('/sistema/mercadopago')) ?>" class="form" autocomplete="off">
    <?= csrf_field() ?>
    <section class="card">
        <div class="grid-2">
            <label class="field"><span>Modo</span><select name="mp_modo">
                <?php foreach (['apagado' => 'Apagado', 'simulado' => 'Simulado (pruebas, no cobra)', 'produccion' => 'Producción (cobra de verdad)'] as $k => $t): ?>
                    <option value="<?= $k ?>" <?= ($datos['mp_modo'] ?? 'apagado') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select><?= $err('mp_modo') ?></label>
            <span></span>
            <label class="field"><span>Access Token (Credenciales de producción)</span>
                <input name="mp_access_token" type="password" autocomplete="new-password" placeholder="<?= $tieneToken ? '(cargado, sin cambios)' : 'APP_USR-…' ?>"><?= $err('mp_access_token') ?>
                <small>Al guardar se prueba con Mercado Pago. Vacío = queda el que estaba.</small></label>
            <label class="field"><span>Clave secreta (Webhooks)</span>
                <input name="mp_webhook_secret" type="password" autocomplete="new-password" placeholder="<?= $tieneSecreto ? '(cargada, sin cambios)' : '' ?>"><?= $err('mp_webhook_secret') ?></label>
            <label class="field"><span>Id de la cuenta (para el QR)</span><input name="mp_user_id" value="<?= $v('mp_user_id') ?>" inputmode="numeric" placeholder="se completa solo con el Access Token"></label>
            <label class="field"><span>Caja (POS) del QR</span><input name="mp_pos_id" value="<?= $v('mp_pos_id') ?>" placeholder="vacío = solo link de pago"></label>
        </div>
    </section>
    <button class="btn" type="submit">Guardar</button>
</form>
