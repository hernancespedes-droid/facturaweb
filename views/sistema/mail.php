<?php
/** @var array<string,string> $datos */
/** @var array<string,string> $errores */
/** @var string $prueba */
/** @var string $origen 'pantalla' | 'archivo' | '' */
/** @var bool $tieneClave */
/** @var string|null $error */
/** @var string $tipeada contraseña que se acaba de escribir (solo al volver con un error, para no tener que tipearla de nuevo) */
use App\Modules\Sistema\MailSalida;

$err = static fn (string $k): string => isset($errores[$k]) ? '<small class="field-error">' . e($errores[$k]) . '</small>' : '';
$v = static fn (string $k, string $def = ''): string => e((string) (($datos[$k] ?? '') !== '' ? $datos[$k] : $def));
?>
<div class="page-head">
    <div>
        <p class="eyebrow">Sistema</p>
        <h1>Mail de salida</h1>
        <p class="muted">La casilla desde la que salen las facturas, los recibos, las órdenes de pago, los links del portal y los avisos de este sitio.</p>
    </div>
</div>

<?php if ($error !== null): ?><div class="alerta alerta-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($errores !== []): ?><div class="alerta alerta-error" role="alert">Revisá los campos marcados.</div><?php endif; ?>

<section class="card">
    <p class="small">
        <?php if ($origen === 'pantalla'): ?>Hoy se usa el mail cargado en esta pantalla.
        <?php elseif ($origen === 'archivo'): ?>Hoy se usa el mail de <code>config/local.php</code>. Lo que guardes acá pasa a tener prioridad.
        <?php else: ?><b>Todavía no hay mail de salida:</b> las facturas no se pueden enviar por mail.<?php endif; ?>
    </p>
    <p class="small muted">Los datos los da el hosting al crear la casilla (en Ferozo: Correo → la casilla → «Configurar cliente de correo»). Los clientes tienen su propio mail, en Sistema → Instalaciones de clientes.</p>
</section>

<form method="post" action="<?= e(url('/sistema/mail')) ?>" class="form" autocomplete="off">
    <?= csrf_field() ?>
    <section class="card">
        <h2>Casilla</h2>
        <div class="grid-2">
            <label class="field"><span>Servidor SMTP</span><input name="host" value="<?= $v('host') ?>" maxlength="120" placeholder="mail.tudominio.com" autocapitalize="off" spellcheck="false" required><?= $err('host') ?></label>
            <label class="field"><span>Puerto y seguridad</span>
                <span class="toolbar"><input name="port" value="<?= $v('port', '587') ?>" inputmode="numeric" maxlength="5" style="max-width:6em" aria-label="Puerto">
                <select name="secure" aria-label="Seguridad"><?php foreach (MailSalida::SEGURIDAD as $k => $t): ?><option value="<?= e($k) ?>" <?= ($datos['secure'] ?? 'tls') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
                    <?php if (($datos['secure'] ?? 'tls') === ''): ?><option value="" selected>Sin cifrado (solo en esta máquina)</option><?php endif; ?></select></span>
                <?= $err('port') ?><?= $err('secure') ?></label>
            <label class="field"><span>Usuario (casilla)</span><input name="user" value="<?= $v('user') ?>" maxlength="120" placeholder="facturas@tudominio.com" autocapitalize="off" spellcheck="false"><?= $err('user') ?></label>
            <label class="field"><span>Contraseña</span><input name="pass" type="password" value="<?= e($tipeada) ?>" autocomplete="new-password" placeholder="<?= $tieneClave ? '(sin cambios)' : '' ?>"><?= $err('pass') ?>
                <?php if ($tieneClave): ?><small class="muted">Vacía = se conserva la que está guardada.</small><?php endif; ?></label>
            <label class="field"><span>Remitente (mail)</span><input name="from" type="email" value="<?= $v('from') ?>" maxlength="120" placeholder="facturas@tudominio.com" autocapitalize="off" spellcheck="false"><?= $err('from') ?>
                <small class="muted">Normalmente el mismo mail de la casilla.</small></label>
            <label class="field"><span>Nombre del remitente</span><input name="from_name" value="<?= $v('from_name') ?>" maxlength="80" placeholder="Nombre de la empresa"></label>
        </div>
    </section>
    <section class="card">
        <h2>Probar</h2>
        <label class="field"><span>Mandar la prueba a</span><input name="prueba" type="email" value="<?= e($prueba) ?>" maxlength="120" placeholder="tu@mail.com"><?= $err('prueba') ?>
            <small class="muted">Se manda un mail con estos datos y, si sale, se guardan. Si falla, no se guarda nada y se muestra qué contestó el servidor.</small></label>
    </section>
    <div class="toolbar">
        <button class="btn" type="submit" name="accion" value="probar">Enviar prueba y guardar</button>
        <button class="btn btn-ghost" type="submit" name="accion" value="guardar">Guardar sin probar</button>
    </div>
</form>

<?php if ($origen === 'pantalla'): ?>
<section class="card">
    <h2>Quitar</h2>
    <p class="small">Borra lo cargado en esta pantalla<?= \App\Core\Config::get('mail.host', '') !== '' ? ' y vuelve a usarse el mail de <code>config/local.php</code>' : ' (se deja de enviar mail)' ?>.</p>
    <form method="post" action="<?= e(url('/sistema/mail/quitar')) ?>" onsubmit="return confirm('¿Quitar el mail de salida cargado en esta pantalla?')">
        <?= csrf_field() ?><button class="btn btn-ghost" type="submit">Quitar</button></form>
</section>
<?php endif; ?>
