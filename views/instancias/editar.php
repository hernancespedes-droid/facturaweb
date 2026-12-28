<?php
/** @var string $host */
/** @var array<string,mixed> $datos */
/** @var array<string,string> $errores */
/** @var bool $tieneClaveMail */
/** @var array<string,mixed> $mpCliente */
/** @var string $rutaAfipSugerida */
/** @var array<string,mixed> $info */
/** @var array<string,mixed>|null $mpSuscripcion */
/** @var array<int,array<string,mixed>> $mpCuotas */
/** @var array<string,string> $mpErrores */
/** @var array<string,string> $mpDatos */
use App\Modules\Instancias\CobroSuscripcion;
use App\Modules\Instancias\Suscripcion;
use App\Modules\MercadoPago\MercadoPago;

$err = static fn (string $k): string => isset($errores[$k]) ? '<small class="field-error">' . e($errores[$k]) . '</small>' : '';
$v = static fn (string $k, string $def = ''): string => e((string) ($datos[$k] ?? $def));
$cliente = (int) ($info['cliente'] ?? 0);
?>
<p><a href="<?= e(url('/instancias')) ?>">← Instalaciones de clientes</a></p>
<div class="page-head">
    <div>
        <p class="eyebrow"><?= e((string) ($info['nombre'] ?? '')) ?> · CUIT <?= e((string) ($info['cuit'] ?? '')) ?></p>
        <h1><?= e($host) ?></h1>
    </div>
    <div class="acciones">
        <a class="btn btn-ghost" href="<?= e(url('/instancias/usuarios?host=' . rawurlencode($host))) ?>">Usuarios y contraseñas</a>
        <a class="btn btn-ghost" href="<?= e(url('/sistema/menu-nombres?host=' . rawurlencode($host))) ?>">Nombres del menú</a>
        <?php if ($cliente > 0): ?>
            <a class="btn btn-ghost" href="<?= e(url('/clientes/' . $cliente)) ?>">Cliente <?= $cliente ?></a>
            <a class="btn" href="<?= e(url('/comprobantes/nuevo?tipo=FC&cliente=' . $cliente)) ?>">Facturarle</a>
        <?php else: ?>
            <form method="post" action="<?= e(url('/instancias/cliente')) ?>"><?= csrf_field() ?><input type="hidden" name="host" value="<?= e($host) ?>">
                <button class="btn" type="submit">Crear como cliente del master</button></form>
        <?php endif; ?>
    </div>
</div>

<?php if ($errores !== []): ?><div class="alerta alerta-error" role="alert">Revisá los campos marcados.</div><?php endif; ?>

<form method="post" action="<?= e(url('/instancias/editar')) ?>" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="host" value="<?= e($host) ?>">
    <section class="card">
        <h2>Suscripción</h2>
        <?php if (isset($datos['efectivo'])): ?><p class="small">Hoy está: <b><?= e(Suscripcion::ESTADOS[$datos['efectivo']] ?? '') ?></b></p><?php endif; ?>
        <div class="grid-2">
            <label class="field"><span>Estado</span>
                <select name="suscripcion"><?php foreach (Suscripcion::ESTADOS as $k => $t): ?>
                    <option value="<?= $k ?>" <?= ($datos['suscripcion'] ?? 'activa') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select><?= $err('suscripcion') ?>
                <small class="muted">Aviso: cartel en todas las pantallas. Sin emitir: consultan e imprimen pero no facturan. Bloqueada: solo entra el Master de O&amp;S.</small></label>
            <label class="field"><span>Mensaje para el cliente (opcional)</span>
                <input name="suscripcion_mensaje" value="<?= $v('suscripcion_mensaje') ?>" maxlength="300" placeholder="Tu suscripción tiene un pago pendiente…"></label>
            <label class="field"><span>Pasa solo a «sin emitir» el</span><input type="date" name="sin_emision_desde" value="<?= $v('sin_emision_desde') ?>"><?= $err('sin_emision_desde') ?></label>
            <label class="field"><span>Pasa solo a «bloqueada» el</span><input type="date" name="bloqueo_desde" value="<?= $v('bloqueo_desde') ?>"><?= $err('bloqueo_desde') ?></label>
        </div>
        <p class="small muted">Para reactivar: estado «Activa» y fechas vacías.</p>
    </section>

    <section class="card">
        <h2>Módulos</h2>
        <?php require __DIR__ . '/_modulos.php'; ?>
    </section>

    <section class="card" id="skins">
        <h2>Skins que puede elegir</h2>
        <input type="hidden" name="skins_enviados" value="1">
        <p class="small muted">El cliente elige entre los tildados en Sistema → Configuración → Apariencia. Con uno solo queda fijo y el cliente no ve la opción.</p>
        <div class="skins">
            <?php foreach (\App\Modules\Configuracion\Skins::LISTA as $k => $s): ?>
                <label class="skin"><input type="checkbox" name="skins[<?= e($k) ?>]" value="1" <?= !empty($datos['skins'][$k]) ? 'checked' : '' ?>>
                    <img src="<?= e(asset('assets/skins/' . $k . '.webp')) ?>" alt="" width="640" height="400" loading="lazy">
                    <b><?= e($s['nombre']) ?></b><small><?= e($s['texto']) ?></small></label>
            <?php endforeach; ?>
        </div><?= $err('skins') ?>
    </section>

    <section class="card">
        <h2>ARCA y licencia</h2>
        <div class="grid-2">
            <label class="field"><span>Modo de ARCA</span>
                <select name="afip_modo"><?php foreach (['interno' => 'Interno (sin CAE)', 'simulado' => 'Simulado (prueba sin ARCA)', 'homologacion' => 'Homologación', 'produccion' => 'Producción'] as $k => $t): ?>
                    <option value="<?= $k ?>" <?= ($datos['afip_modo'] ?? 'interno') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select><?= $err('afip_modo') ?></label>
            <label class="field"><span>Ruta del config_afip.php del cliente</span><input name="afip_config" value="<?= $v('afip_config') ?>" placeholder="<?= e($rutaAfipSugerida) ?>"><?= $err('afip_config') ?>
                <small class="muted">Fuera de public. Sugerida: <code><?= e($rutaAfipSugerida) ?></code></small></label>
            <label class="field"><span>Licencia mensual</span>
                <span><input type="checkbox" name="licencia" value="1" <?= !empty($datos['licencia']) ? 'checked' : '' ?>> Exigir licencia</span></label>
        </div>
    </section>

    <section class="card">
        <h2>Mail para enviar facturas</h2>
        <div class="grid-2">
            <label class="field"><span>Servidor SMTP</span><input name="mail_host" value="<?= $v('mail_host') ?>"></label>
            <label class="field"><span>Puerto y seguridad</span>
                <span><input name="mail_port" value="<?= $v('mail_port', '587') ?>" inputmode="numeric" style="max-width:6em">
                <select name="mail_secure"><?php foreach (['tls' => 'TLS (587)', 'ssl' => 'SSL (465)'] as $k => $t): ?><option value="<?= $k ?>" <?= ($datos['mail_secure'] ?? 'tls') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></span></label>
            <label class="field"><span>Usuario (casilla)</span><input name="mail_user" value="<?= $v('mail_user') ?>" autocomplete="off"></label>
            <label class="field"><span>Contraseña</span><input name="mail_pass" type="password" autocomplete="new-password" placeholder="<?= $tieneClaveMail ? '(sin cambios)' : '' ?>"></label>
            <label class="field"><span>Remitente</span><input name="mail_from" value="<?= $v('mail_from') ?>"></label>
            <label class="field"><span>Nombre del remitente</span><input name="mail_from_name" value="<?= $v('mail_from_name') ?>"></label>
        </div>
    </section>
    <section class="card" id="mp-cliente">
        <h2>Mercado Pago del cliente</h2>
        <p class="small">Para que el cliente cobre con QR o link en su FacturaWeb (módulo «Mercado Pago»). Los datos salen de la aplicación de Mercado Pago <b>del cliente</b>
            (Tus integraciones → su aplicación). En esa aplicación, en Webhooks, cargá esta URL con el evento «Pagos»:<br>
            <code data-mp-url-webhook>https://<?= e($host) ?>/api/v1/mercadopago/webhook</code></p>
        <div class="grid-2">
            <label class="field"><span>Modo</span><select name="mp_modo">
                <?php foreach (['apagado' => 'Apagado', 'simulado' => 'Simulado (pruebas, no cobra)', 'produccion' => 'Producción (cobra de verdad)'] as $k => $t): ?>
                    <option value="<?= $k ?>" <?= ($datos['mp_modo'] ?? 'apagado') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select><?= $err('mp_modo') ?></label>
            <span></span>
            <label class="field"><span>Access Token (Credenciales de producción)</span>
                <input name="mp_access_token" type="password" autocomplete="new-password" placeholder="<?= ($mpCliente['access_token'] ?? '') !== '' ? '(cargado, sin cambios)' : 'APP_USR-…' ?>"><?= $err('mp_access_token') ?>
                <small>Al guardar se prueba con Mercado Pago. Vacío = queda el que estaba.</small></label>
            <label class="field"><span>Clave secreta (Webhooks)</span>
                <input name="mp_webhook_secret" type="password" autocomplete="new-password" placeholder="<?= ($mpCliente['webhook_secret'] ?? '') !== '' ? '(cargada, sin cambios)' : '' ?>"><?= $err('mp_webhook_secret') ?></label>
            <label class="field"><span>Id de la cuenta (para el QR)</span><input name="mp_user_id" value="<?= $v('mp_user_id') ?>" inputmode="numeric" placeholder="se completa solo con el Access Token"></label>
            <label class="field"><span>Caja (POS) del QR</span><input name="mp_pos_id" value="<?= $v('mp_pos_id') ?>" placeholder="external_id de la caja; vacío = solo link de pago"></label>
        </div>
    </section>
    <button class="btn" type="submit">Guardar</button>
</form>

<section class="card" id="cobro-mp" data-mp-subscriptions-page="without-plan-pending">
    <h2>Cobro con Mercado Pago</h2>
    <?php $ms = $mpSuscripcion ?? null; $viva = $ms !== null && in_array($ms['estado'], CobroSuscripcion::VIVAS, true);
    $mpErr = static fn (string $k): string => isset($mpErrores[$k]) ? '<small class="field-error">' . e($mpErrores[$k]) . '</small>' : ''; ?>
    <?php if (!MercadoPago::activo()): ?>
        <p class="small">Mercado Pago está apagado en este servidor (<code>config/local.php</code> → <code>mp.modo</code>). Ver <code>docs/MERCADOPAGO-SUSCRIPCIONES.md</code>.</p>
    <?php elseif ($viva): ?>
        <?php $badge = ['pending' => 'badge-warn', 'authorized' => 'badge-ok', 'paused' => 'badge-warn'][$ms['estado']] ?? 'badge-off'; ?>
        <p><span class="badge <?= $badge ?>" data-mp-sus-estado="<?= e((string) $ms['estado']) ?>"><?= e(CobroSuscripcion::ESTADOS[$ms['estado']] ?? $ms['estado']) ?></span>
            <?php if ($ms['modo'] === 'S'): ?> <span class="badge badge-warn">SIMULADO</span><?php endif; ?></p>
        <p class="small"><?= e(plata_dec((float) $ms['importe'])) ?> por mes · <?= e((string) $ms['pagador_mail']) ?> · <?= e((string) $ms['motivo']) ?></p>
        <?php if ($ms['estado'] === 'pending'): ?>
            <label class="field"><span>Link para el cliente (entra, elige su tarjeta y queda el débito mensual)</span>
                <input readonly value="<?= e((string) $ms['link']) ?>" onclick="this.select()" data-mp-sus-link></label>
            <div class="acciones">
                <a class="btn btn-ghost" href="<?= e((string) $ms['link']) ?>" target="_blank" rel="noopener">Abrir el link</a>
                <form method="post" action="<?= e(url('/instancias/cobro/accion')) ?>"><?= csrf_field() ?><input type="hidden" name="host" value="<?= e($host) ?>">
                    <button class="btn" name="accion" value="mail" type="submit">Mandar el link por mail</button></form>
            </div>
        <?php endif; ?>
        <div class="acciones">
            <form method="post" action="<?= e(url('/instancias/cobro/accion')) ?>" class="acciones"><?= csrf_field() ?><input type="hidden" name="host" value="<?= e($host) ?>">
                <?php if ($ms['modo'] === 'P'): ?><button class="btn btn-ghost" name="accion" value="actualizar" type="submit">Actualizar desde Mercado Pago</button><?php endif; ?>
                <?php if ($ms['estado'] === 'authorized'): ?><button class="btn btn-ghost" name="accion" value="pausar" type="submit">Pausar</button><?php endif; ?>
                <?php if ($ms['estado'] === 'paused'): ?><button class="btn btn-ghost" name="accion" value="reactivar" type="submit">Reactivar</button><?php endif; ?>
            </form>
            <form method="post" action="<?= e(url('/instancias/cobro/accion')) ?>" data-confirmar="Se cancela la suscripción en Mercado Pago y no se cobran más cuotas. ¿Seguro?">
                <?= csrf_field() ?><input type="hidden" name="host" value="<?= e($host) ?>">
                <button class="btn btn-danger" name="accion" value="cancelar" type="submit">Cancelar suscripción</button></form>
        </div>
        <form method="post" action="<?= e(url('/instancias/cobro/accion')) ?>" class="form acciones"><?= csrf_field() ?><input type="hidden" name="host" value="<?= e($host) ?>">
            <label class="field"><span>Nuevo importe mensual (desde la próxima cuota)</span><input name="importe" data-decimales="2" inputmode="decimal" required style="max-width:10em"></label>
            <button class="btn btn-ghost" name="accion" value="importe" type="submit">Cambiar importe</button></form>
        <?php if ($ms['modo'] === 'S'): ?>
            <p class="small"><a href="<?= e(url('/instancias/cobro/simulador?ref=' . rawurlencode((string) $ms['referencia']))) ?>">Abrir el simulador de Mercado Pago</a></p>
        <?php endif; ?>
    <?php else: ?>
        <?php if ($ms !== null): ?><p class="small">La última suscripción quedó <b><?= e(CobroSuscripcion::ESTADOS[$ms['estado']] ?? $ms['estado']) ?></b>. Podés crear otra.</p><?php endif; ?>
        <p class="small">Se crea una suscripción mensual en Mercado Pago con el importe que pongas. El cliente recibe un link, elige su tarjeta y la cuota se debita sola cada mes:
            cada cuota cobrada vuelve la instalación a «Activa»; una rechazada la pasa a «Aviso».<?php if (MercadoPago::modo() === 'simulado'): ?> <b>Mercado Pago está SIMULADO.</b><?php endif; ?></p>
        <form method="post" action="<?= e(url('/instancias/cobro/crear')) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="host" value="<?= e($host) ?>">
            <div class="grid-2">
                <label class="field"><span>Mail del cliente (el de su cuenta de Mercado Pago)</span><input name="mail" type="email" required value="<?= e((string) ($mpDatos['mail'] ?? '')) ?>"><?= $mpErr('mail') ?></label>
                <label class="field"><span>Importe mensual ($, con IVA)</span><input name="importe" data-decimales="2" inputmode="decimal" required value="<?= e((string) ($mpDatos['importe'] ?? '')) ?>"><?= $mpErr('importe') ?></label>
                <label class="field"><span>Concepto (lo ve el cliente en Mercado Pago)</span><input name="motivo" maxlength="120" placeholder="FacturaWeb - suscripción mensual - <?= e((string) ($info['nombre'] ?? $host)) ?>" value="<?= e((string) ($mpDatos['motivo'] ?? '')) ?>"></label>
            </div>
            <button class="btn" type="submit" data-mp-subscription-cta="without-plan-pending">Crear suscripción y obtener el link</button>
        </form>
    <?php endif; ?>
    <?php if (($mpCuotas ?? []) !== []): ?>
        <h3>Cuotas</h3>
        <table class="table" data-grilla="no">
            <thead><tr><th>Fecha</th><th>Estado</th><th class="num">Importe</th><th>Pago</th></tr></thead>
            <tbody><?php foreach ($mpCuotas as $q): ?>
                <tr><td><?= e(fecha((string) $q['fecha'])) ?></td><td><?= e(CobroSuscripcion::CUOTAS[$q['estado']] ?? $q['estado']) ?><?= $q['detalle'] !== '' && $q['estado'] !== 'aprobada' ? ' <small>(' . e((string) $q['detalle']) . ')</small>' : '' ?></td>
                    <td class="num"><?= e(plata_dec((float) $q['importe'])) ?></td><td><?= e((string) ($q['mp_pago_id'] ?? '')) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Copia de los datos</h2>
    <p class="small">Toda la base del cliente en un archivo <code>.sql.gz</code> (para entregársela o guardarla antes de la baja).</p>
    <a class="btn btn-ghost" href="<?= e(url('/instancias/copia?host=' . rawurlencode($host))) ?>">Descargar copia</a>
</section>

<section class="card">
    <h2>Dar de baja</h2>
    <p class="small"><b>Borra todos los datos del cliente</b> (las tablas de su base y su carpeta: configuración, licencia, logs). No se puede deshacer.
        Antes bajá la copia: los comprobantes fiscales se tienen que conservar y conviene entregársela al cliente.</p>
    <form method="post" action="<?= e(url('/instancias/baja')) ?>" class="form" data-confirmar="Se borran TODOS los datos de <?= e($host) ?>. ¿Seguro?">
        <?= csrf_field() ?>
        <input type="hidden" name="host" value="<?= e($host) ?>">
        <label class="field"><span>Para confirmar, escribí <b><?= e($host) ?></b></span><input name="confirmacion" autocomplete="off" required></label>
        <button class="btn btn-danger" type="submit">Dar de baja y borrar los datos</button>
    </form>
</section>
