<?php
use App\Modules\Comprobantes\Tipos;

/** @var array<string,mixed> $c cbte armado */
/** @var string $datos JSON del formulario */
/** @var string $operacion */
$k = $c['calculo'];
$cli = $c['cliente'];
$disc = $c['letra'] === 'A';
?>
<div class="dos rev">
<div class="dos-izq">
<div class="page-head">
    <div>
        <p class="eyebrow">Revisá antes de emitir · todavía no se grabó nada</p>
        <h1><?= e(Tipos::titulo($c['tipo'], $c['letra'])) ?> a <?= e($cli['razon_social']) ?></h1>
    </div>
</div>

<?php if (isset($errores['mp'])): ?><div class="alerta alerta-error" role="alert"><b>Mercado Pago:</b> <?= e($errores['mp']) ?></div><?php endif; ?>
<?php if (!empty($c['stock_faltantes']) && !empty($c['stock_autorizado']['automatica'])): ?>
<div class="alerta alerta-warn" role="status" id="venta-sin-stock"><b>Se vende sin stock disponible:</b> tu rol puede hacerlo sin pedir autorización. Queda registrado con tu nombre.
    <ul class="list small"><?php foreach ($c['stock_faltantes'] as $f): ?><li><?= e($f['mensaje']) ?></li><?php endforeach; ?></ul></div>
<?php elseif (!empty($c['stock_faltantes'])): ?>
<section class="card alerta-stock" id="autorizacion-stock">
    <h2>Stock no disponible</h2>
    <ul class="list small">
        <?php foreach ($c['stock_faltantes'] as $f): ?><li><?= e($f['mensaje']) ?></li><?php endforeach; ?>
    </ul>
    <?php if (isset($errores['stock'])): ?><div class="alerta alerta-error" role="alert"><?= nl2br(e($errores['stock'])) ?></div><?php endif; ?>
    <p class="small">Venderlo igual necesita la <b>autorización de un supervisor</b>. Queda registrada con su nombre.</p>
    <?php if (puede('stock.autorizar')): ?>
        <label class="check"><input type="checkbox" name="autoriza_yo" form="form-emitir" value="1" <?= !empty($pagoCargado['autoriza_yo']) ? 'checked' : '' ?>> <b>Autorizo vender de todos modos</b> (lo autorizo yo)</label>
        <p class="small muted">O que lo autorice otro supervisor con su usuario y su clave:</p>
    <?php endif; ?>
    <div class="grid-2">
        <label class="field"><span>Usuario que autoriza</span><input name="autoriza_usuario" form="form-emitir" value="<?= e((string) ($pagoCargado['autoriza_usuario'] ?? '')) ?>" autocomplete="off"></label>
        <label class="field"><span>Su clave</span><input type="password" name="autoriza_clave" form="form-emitir" autocomplete="new-password"></label>
    </div>
</section>
<?php endif; ?>
<?php if (!empty($c['advertencias'])): ?>
<div class="alerta alerta-info" role="status"><b>Stock:</b> <?= e(implode(' · ', $c['advertencias'])) ?></div>
<?php endif; ?>
<?php if (!\App\Modules\Comprobantes\Tipos::interno($c['tipo']) && $c['fecha'] > date('Y-m-d')): ?>
<div class="alerta alerta-warn" role="status"><b>Fecha adelantada:</b> este comprobante sale con fecha <?= e(fecha($c['fecha'])) ?>. Hasta ese día no vas a poder emitir otra
    <?= e(\App\Modules\Comprobantes\Tipos::titulo($c['tipo'], $c['letra'])) ?> del punto de venta <?= e(sprintf('%04d', $c['prefijo'])) ?> con fecha anterior, tampoco con la de hoy (ARCA exige que las fechas vayan en orden).
    Si vas a seguir facturando hoy, conviene emitirlo en otro punto de venta.</div>
<?php elseif (!\App\Modules\Comprobantes\Tipos::interno($c['tipo']) && $c['fecha'] < date('Y-m-d')): ?>
<div class="alerta alerta-info" role="status"><b>Fecha anterior a hoy:</b> este comprobante sale con fecha <?= e(fecha($c['fecha'])) ?>.</div>
<?php endif; ?>
<?php if ($c['excede_credito']): ?><div class="alerta alerta-warn">Este comprobante excede el crédito del cliente y lo autorizaste.</div><?php endif; ?>
<?php if ($c['electronica']): ?>
    <div class="alerta alerta-info small">Al emitir se pide el <b>CAE a ARCA</b> (<?= e($etiquetaArca) ?>) y el comprobante toma el número que dé ARCA. Si ARCA no lo autoriza, no se graba nada.</div>
<?php elseif (!empty($c['interno'])): ?>
    <div class="alerta alerta-info small"><?= $c['tipo'] === 'PR'
        ? 'El presupuesto <b>no va a ARCA ni al subdiario</b>: tiene numeración propia (letra X) y descuenta stock.'
        : 'La nota de crédito X <b>no va a ARCA ni al subdiario</b>: repone el stock y deja saldo a favor del cliente.' ?></div>
<?php else: ?>
    <div class="alerta alerta-info small">Este comprobante queda como <b>interno, sin CAE ni validez fiscal</b>, con numeración propia (<?= e($etiquetaArca) ?>).</div>
<?php endif; ?>
<?php if (!empty($c['presupuesto'])): ?>
    <div class="alerta alerta-warn small">Factura generada desde el presupuesto: va <b>solo al subdiario</b> (sin caja, sin cuenta corriente y sin stock) y <b>un presupuesto se factura una sola vez</b>.</div>
<?php endif; ?>

<?php if (!empty($pagar)):
    $totalPago = (float) $k['total'];
    $comoPaga = (string) (json_decode($datos, true)['como_paga'] ?? ''); // lo elegido en «¿Cómo paga?» (0.91.0); si no, la del cliente
    $formaDefecto = in_array($comoPaga, ['1', '2'], true) ? $comoPaga : ((int) ($cli['forma_pago'] ?? 2) === 1 ? '1' : '2');
    $formId = 'form-emitir';
    $enfocarRecibido = !empty($urlVolver); // desde el kiosco la ventana «Cobrar venta» se abre sola
    // D-190: «Cobrar venta» ofrece Mercado Pago (QR / link) adentro de la ventana, que en el kiosco se abre sola y tapa el botón de abajo
    $mpUrl = \App\Modules\MercadoPago\MercadoPago::activo() && puede('mercadopago.cobrar') ? url('/mercadopago/iniciar') : null;
    require __DIR__ . '/_pago.php';
endif; ?>

<div class="actions">
    <form method="post" action="<?= e($urlEmitir ?? url('/comprobantes')) ?>" class="inline" id="form-emitir">
        <?= csrf_field() ?>
        <input type="hidden" name="datos" value="<?= e($datos) ?>">
        <input type="hidden" name="operacion" value="<?= e($operacion) ?>">
        <button class="btn btn-total" type="submit" data-un-solo-envio><span>Emitir <?= e(Tipos::titulo($c['tipo'], $c['letra'])) ?></span><b><?= e(plata_dec($k['total'])) ?></b></button>
        <?php if (!empty($pagar) && \App\Modules\MercadoPago\MercadoPago::activo() && puede('mercadopago.cobrar')): ?>
            <button class="btn btn-mp" type="submit" formaction="<?= e(url('/mercadopago/iniciar')) ?>" title="Genera el QR y el link de pago; la venta se emite cuando Mercado Pago confirma la acreditación">Cobrar con Mercado Pago (QR / link)</button>
        <?php endif; ?>
    </form>
    <?php if (!empty($urlVolver)): ?>
        <a class="btn btn-ghost" href="<?= e($urlVolver) ?>">Volver al kiosco</a>
    <?php elseif (!empty($c['presupuesto'])): ?>
        <a class="btn btn-ghost" href="<?= e(url('/comprobantes/' . (int) $c['presupuesto'])) ?>">Volver al presupuesto</a>
    <?php else: ?>
    <form method="post" action="<?= e(url('/comprobantes/editar')) ?>" class="inline">
        <?= csrf_field() ?>
        <input type="hidden" name="datos" value="<?= e($datos) ?>">
        <button class="btn btn-ghost" type="submit">Volver a editar</button>
    </form>
    <?php endif; ?>
</div>
</div>
<?php $em = (new \App\Modules\Comprobantes\ComprobantesService())->emisor(); $nom = Tipos::NOMBRES[$c['tipo']] ?? 'Comprobante'; ?>
<aside class="dos-der">
    <div class="hoja" aria-label="Así va a salir">
        <div class="hoja-cab">
            <div><b class="hoja-t"><?= e($em['empresa'] ?? '') ?></b><?= e(\App\Modules\Clientes\ClientesService::CONDICIONES_IVA[(int) ($em['iva'] ?? 0)] ?? '') ?><?= !empty($em['cuit']) ? '<br>CUIT ' . e(cuit_texto($em['cuit'])) : '' ?></div>
            <div class="hoja-letra"><?= e($c['letra']) ?></div>
            <div><b class="hoja-t"><?= e($nom) ?></b>Punto de venta <?= e(sprintf('%04d', $c['prefijo'])) ?><br><?= e(fecha($c['fecha'])) ?><?= $c['fecha'] !== date('Y-m-d') ? ' <b>(no es la de hoy)</b>' : '' ?></div>
        </div>
        <div class="hoja-cli"><b><?= e($cli['razon_social']) ?></b> <span class="muted">(<?= e($cli['codigo']) ?>)</span><br><?= cuit_texto($cli['cuit']) !== '' ? 'CUIT ' . e(cuit_texto($cli['cuit'])) : 'Sin CUIT' ?>
            <?php if ($c['forma_pago'] !== null && empty($pagar)): ?><br>Forma de pago: <?= $c['forma_pago'] === 2 ? 'Cuenta corriente' : 'Contado' . ($c['pago'] ? ' · ' . e($c['pago']['descripcion']) : '') ?><?php endif; ?>
            <?php if ($c['asociado']): ?><br>Corrige: <?= e(Tipos::titulo($c['asociado']['tipo'], $c['asociado']['letra']) . ' ' . numero_cbte($c['prefijo'], $c['asociado']['comprobante']) . ' del ' . fecha($c['asociado']['fecha'])) ?><?php endif; ?>
            <?php if ($c['concepto'] > 1): ?><br>Servicio: <?= e(fecha($c['serv_desde']) . ' al ' . fecha($c['serv_hasta']) . ' · pago hasta el ' . fecha($c['vto_pago'])) ?><?php endif; ?>
            <?php if ($c['observaciones'] !== ''): ?><br>Observaciones: <?= e($c['observaciones']) ?><?php endif; ?>
            <?php if ($c['email']): ?><br>Se manda a: <?= e($c['email']) ?><?php endif; ?></div>
        <div class="hoja-items">
            <table data-grilla="no"><thead><tr><th>Cant.</th><th>Detalle</th><th><?= $disc ? 'Precio neto' : 'Precio' ?></th><th>Importe</th></tr></thead><tbody>
            <?php foreach ($k['items'] as $it): ?>
                <tr><td><?= e(numero($it['cantidad'], 3)) ?></td>
                    <td><?= e($it['descripcion']) ?><?= ($it['texto'] ?? '') !== '' ? '<small>' . e($it['texto']) . '</small>' : '' ?><small><?= e(implode(' · ', array_filter([(string) $it['articulo'], $c['letra'] === 'C' || !empty($c['sin_iva']) ? '' : ($it['exento'] ? 'Exento' : 'IVA ' . numero($it['alicuota']) . ' %')]))) ?></small></td>
                    <td class="nw"><?= e(numero($it['precio'], 4)) ?></td><td class="nw"><?= e(numero($it['importe'], 2)) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <div class="hoja-pie">
            <div class="hoja-qr"><?= !empty($c['interno']) ? 'No fiscal' : 'El QR y el CAE aparecen al emitir' ?></div>
            <div class="totales-rev">
    <dl class="datos datos-col">
        <div><dt><?= $disc ? 'Subtotal neto' : 'Subtotal' ?></dt><dd class="nw"><?= e(plata_dec($k['subtotal'])) ?></dd></div>
        <?php if ($k['descuento_importe'] > 0): ?><div><dt>Descuento <?= e(numero($k['descuento'])) ?> %</dt><dd class="nw">− <?= e(plata_dec($k['descuento_importe'])) ?></dd></div><?php endif; ?>
        <?php if ($disc): foreach ($k['iva'] as $g): ?>
            <div><dt>IVA <?= e(numero($g['alicuota'])) ?> % <span class="muted small">(sobre <?= e(plata_dec($g['base'])) ?>)</span></dt><dd class="nw"><?= e(plata_dec($g['importe'])) ?></dd></div>
        <?php endforeach; if ($k['neto_exento'] > 0): ?><div><dt>Exento</dt><dd class="nw"><?= e(plata_dec($k['neto_exento'])) ?></dd></div><?php endif; endif; ?>
        <div class="total-final"><dt>Total</dt><dd class="nw"><b><?= e(plata_dec($k['total'])) ?></b></dd></div>
    </dl>
    <?php if ($c['letra'] === 'B'): ?><p class="small muted">Los precios incluyen IVA. IVA contenido: <?= e(plata_dec($k['iva_total'])) ?> (Ley 27.743).</p><?php endif; ?>
            </div>
        </div>
    </div>
</aside>
</div>
