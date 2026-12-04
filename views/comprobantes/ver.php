<?php
use App\Modules\Comprobantes\Tipos;

/** @var array<string,mixed> $h */
/** @var array<string,mixed> $emisor */
/** @var float $porAcreditar */
/** @var bool $puedeEmitir */
$titulo = Tipos::titulo($h['tipo'], $h['letra']);
$cli = $h['cliente_actual'];
$razon = $h['cliente_razon_social'] ?? ($cli['razon_social'] ?? '');
$disc = $h['letra'] === 'A';
$conCae = $h['fe_ccae'] !== '' && $h['fe_ccae'] !== '.';
[$estadoTxt, $estadoClase] = estado_comprobante($h);
$subtotal = \App\Modules\Comprobantes\ComprobanteImpreso::subtotal($h);
$descImporte = \App\Modules\Comprobantes\ComprobanteImpreso::descuento($h);
?>
<p><a href="<?= e(url('/comprobantes')) ?>">← Comprobantes</a></p>
<div class="page-head">
    <div>
        <p class="eyebrow"><?= e(fecha($h['fecha'])) ?> · <?= e($estadoTxt) ?><?= $h['estado'] !== '' ? ' · ANULADO' : '' ?></p>
        <h1><?= e($titulo) ?> <?= e(numero_visible($h)) ?></h1>
    </div>
    <div class="acciones">
        <a class="btn" href="<?= e(url('/comprobantes/' . $h['fe_clave'] . '/imprimir')) ?>" target="_blank" rel="noopener">Imprimir</a>
        <a class="btn btn-ghost" href="<?= e(url('/comprobantes/' . $h['fe_clave'] . '/pdf')) ?>" target="_blank" rel="noopener">PDF</a>
        <?php if (\App\Modules\Cambios\CambiosService::habilitado() && in_array($h['tipo'], ['PR', 'FC'], true) && $h['estado'] === '' && (int) $h['solo_subdiario'] === 0): ?>
            <a class="btn btn-ghost" href="<?= e(url('/cambios/ticket/' . $h['fe_clave'])) ?>" target="_blank" rel="noopener">Ticket de cambio</a>
            <?php if (\App\Modules\Auth\Auth::puede('cambios.hacer')): ?><a class="btn btn-ghost" href="<?= e(url('/cambios/nuevo') . '?cbte=' . $h['fe_clave']) ?>">Hacer un cambio</a><?php endif; ?>
        <?php endif; ?>
        <?php if ($puedeEmitir && in_array($h['tipo'], \App\Modules\Comprobantes\ComprobantesService::COPIABLES, true)): ?>
            <a class="btn btn-ghost" href="<?= e(url('/comprobantes/' . $h['fe_clave'] . '/copiar')) ?>" title="Un comprobante nuevo con los mismos datos, para revisar y cambiar lo que haga falta">Copiar comprobante</a>
        <?php endif; ?>
        <?php if ($puedeEmitir && $h['tipo'] === 'PR' && $h['estado'] === ''): ?>
            <?php if ($h['factura_generada'] === null && $h['notas'] === []): ?>
                <a class="btn" href="<?= e(url('/comprobantes/' . $h['fe_clave'] . '/facturar')) ?>">Generar factura</a>
            <?php endif; ?>
            <?php if ($porAcreditar > 0): ?>
                <a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=NX&desde=' . $h['fe_clave']) ?>">Hacer contrapartida (nota de crédito X)</a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($puedeEmitir && in_array($h['tipo'], ['FC', 'ND'], true) && $porAcreditar > 0): ?>
            <a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=NC&desde=' . $h['fe_clave']) ?>">Hacer nota de crédito</a>
            <a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=ND&desde=' . $h['fe_clave']) ?>">Hacer nota de débito</a>
        <?php endif; ?>
    </div>
</div>

<?php if (\App\Modules\Comprobantes\Tipos::interno($h['tipo'])): ?><div class="alerta alerta-info small"><?= $h['tipo'] === 'PR'
    ? 'Presupuesto' . ((int) $h['sin_iva'] === 1 ? ' sin IVA (no calcula IVA: el precio es el final)' : '') . ': no es una factura ni va al subdiario de IVA. Descuenta stock y se cobra o va a cuenta corriente.' . ($h['factura_generada'] === null ? ' Se puede generar una factura, una sola vez.' : '')
    : ($h['tipo'] === 'CM' ? 'Cambio de mercadería: lo devuelto volvió al stock, lo que se llevó salió, y el total es solo la diferencia cobrada. No es fiscal.'
        : 'Contrapartida de un presupuesto: repone el stock y deja saldo a favor del cliente. No es fiscal.') ?></div>
<?php elseif ((int) $h['solo_subdiario'] === 1): ?><div class="alerta alerta-info small">Este comprobante sale de un presupuesto: va <b>solo al subdiario</b>. No toca caja, cuenta corriente ni stock (ya los movió el presupuesto).</div>
<?php endif; ?>
<?php if (!$conCae && !\App\Modules\Comprobantes\Tipos::interno($h['tipo'])): ?><div class="alerta alerta-info small">Comprobante interno: no tiene CAE de ARCA, no tiene validez fiscal.</div>
<?php elseif ((int) $h['es_prueba'] === 1): ?><div class="alerta alerta-warn small">Comprobante de <b>prueba</b> (<?= e($h['fe_entorno'] === 'S' ? 'ARCA simulado' : 'homologación de ARCA') ?>): el CAE no tiene validez fiscal.</div><?php endif; ?>

<section class="card">
    <dl class="datos datos-col">
        <div><dt>Cliente</dt><dd><a href="<?= e(url('/clientes/' . $h['cliente'])) ?>"><?= e($razon) ?></a> <span class="muted">(<?= e($h['cliente']) ?>)</span></dd></div>
        <div><dt>CUIT</dt><dd><?= e(cuit_texto($h['cuit_cliente']) ?: 'sin CUIT') ?></dd></div>
        <?php if (!empty($h['cliente_domicilio'] ?? $cli['domicilio'] ?? '')): ?><div><dt>Domicilio</dt><dd><?= e(trim(($h['cliente_domicilio'] ?? $cli['domicilio'] ?? '') . ' ' . ($h['cliente_localidad'] ?? $cli['localidad'] ?? ''))) ?></dd></div><?php endif; ?>
        <div><dt>Forma de pago</dt><dd><?= e(forma_pago_texto($h)) ?></dd></div>
        <?php if ($h['asociado_clave'] !== null): ?>
            <div><dt>Corrige</dt><dd><a href="<?= e(url('/comprobantes/' . $h['asociado_clave'])) ?>"><?= e(Tipos::titulo($h['fe_tipocbte_asoc'], $h['letra']) . ' ' . numero_cbte($h['prefijo'], $h['fe_nrocbte_asoc'])) ?></a></dd></div>
        <?php elseif ($h['fe_nrocbte_asoc'] > 0): ?>
            <div><dt>Corrige</dt><dd><?= e(Tipos::titulo($h['fe_tipocbte_asoc'], $h['letra']) . ' ' . numero_cbte($h['prefijo'], $h['fe_nrocbte_asoc'])) ?></dd></div>
        <?php endif; ?>
        <?php if ($h['factura_generada'] !== null): ?>
            <div><dt>Factura generada</dt><dd><a href="<?= e(url('/comprobantes/' . $h['factura_generada']['fe_clave'])) ?>"><?= e(Tipos::titulo($h['factura_generada']['tipo'], $h['factura_generada']['letra']) . ' ' . numero_visible($h['factura_generada'])) ?></a></dd></div>
        <?php endif; ?>
        <?php if ($h['cambio_origen'] !== null): ?>
            <div><dt>Cambio de</dt><dd><a href="<?= e(url('/comprobantes/' . $h['cambio_origen']['fe_clave'])) ?>"><?= e(Tipos::titulo($h['cambio_origen']['tipo'], $h['cambio_origen']['letra']) . ' ' . numero_visible($h['cambio_origen'])) ?></a></dd></div>
        <?php endif; ?>
        <?php foreach ($h['cambios'] as $cm): ?>
            <div><dt>Cambio</dt><dd><a href="<?= e(url('/comprobantes/' . $cm['fe_clave'])) ?>"><?= e(Tipos::titulo('CM', 'X') . ' ' . numero_visible($cm)) ?></a> · <?= e(fecha($cm['fecha'])) ?> · diferencia <?= e(plata_dec($cm['neto'])) ?></dd></div>
        <?php endforeach; ?>
        <?php if ($h['presupuesto_origen'] !== null): ?>
            <div><dt>Sale del presupuesto</dt><dd><a href="<?= e(url('/comprobantes/' . $h['presupuesto_origen']['fe_clave'])) ?>"><?= e(Tipos::titulo('PR', 'X') . ' ' . numero_visible($h['presupuesto_origen'])) ?></a></dd></div>
        <?php endif; ?>
        <?php if ($h['observaciones']): ?><div><dt>Observaciones</dt><dd><?= e($h['observaciones']) ?></dd></div><?php endif; ?>
        <?php if ($h['orden_compra']): ?><div><dt>Orden de compra</dt><dd><?= e($h['orden_compra']) ?></dd></div><?php endif; ?>
        <?php if ((int) $h['fe_concepto'] > 1): ?><div><dt>Servicio</dt><dd><?= e(fecha($h['fe_serv_desde']) . ' al ' . fecha($h['fe_serv_hasta']) . ($h['fe_vencimiento'] ? ' · pago hasta el ' . fecha($h['fe_vencimiento']) : '')) ?></dd></div><?php endif; ?>
        <?php if (!empty($h['fe_mobservaciones'])): ?><div><dt>Observaciones de ARCA</dt><dd class="pre-linea"><?= e($h['fe_mobservaciones']) ?></dd></div><?php endif; ?>
        <?php if ($conCae): ?><div><dt>CAE</dt><dd><?= e($h['fe_ccae']) ?><?= $h['fe_dvtocae'] ? ' · vence ' . e(fecha($h['fe_dvtocae'])) : '' ?></dd></div><?php endif; ?>
    </dl>
</section>

<div class="table-wrap">
    <table class="table table-cards">
        <thead><tr><th>Descripción</th><th>Cantidad</th><th>Precio</th><th>IVA</th><th>Importe</th></tr></thead>
        <tbody>
        <?php foreach ($h['items'] as $it): ?>
            <tr><td data-label="Descripción" class="pre-linea"><?= e($it['observaciones']) ?><?= trim((string) ($it['texto_impresion'] ?? '')) !== '' ? '<div class="small muted pre-linea">' . e($it['texto_impresion']) . '</div>' : '' ?><?= $it['articulo'] ? ' <small class="muted">' . e($it['articulo']) . '</small>' : '' ?></td>
                <td data-label="Cantidad"><?= e(numero($it['unidades'], 3)) ?></td>
                <td data-label="Precio" class="nw"><?= e(numero($it['precio'], 4)) ?></td>
                <td data-label="IVA"><?= $h['letra'] === 'C' || (int) $h['sin_iva'] === 1 ? '—' : ((float) $it['por_iva'] > 0 ? e(numero($it['por_iva']) . ' %') : 'Exento') ?></td>
                <td data-label="Importe" class="nw"><?= e(plata_dec($it['total_item'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($h['items'] === []): ?><tr><td colspan="5" class="muted">Este comprobante no tiene renglones cargados.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<section class="card totales-rev">
    <dl class="datos datos-col">
        <?php if ($h['items'] !== []): ?><div><dt><?= $disc ? 'Subtotal neto' : 'Subtotal' ?></dt><dd class="nw"><?= e(plata_dec($subtotal)) ?></dd></div><?php endif; ?>
        <?php if ($descImporte > 0): ?><div><dt>Descuento <?= e(numero($h['porcentaje_descuento'])) ?> %</dt><dd class="nw">− <?= e(plata_dec($descImporte)) ?></dd></div><?php endif; ?>
        <?php if ($disc): foreach ($h['iva'] as $g): ?>
            <div><dt>IVA <?= e(numero($g['alicuota'])) ?> % <span class="muted small">(sobre <?= e(plata_dec($g['monto'])) ?>)</span></dt><dd class="nw"><?= e(plata_dec($g['importe'])) ?></dd></div>
        <?php endforeach; if ((float) $h['neto_exento'] > 0): ?><div><dt>Exento</dt><dd class="nw"><?= e(plata_dec($h['neto_exento'])) ?></dd></div><?php endif; endif; ?>
        <div class="total-final"><dt>Total</dt><dd class="nw"><b><?= e(plata_dec($h['neto'])) ?></b></dd></div>
    </dl>
    <?php if ($h['letra'] === 'B'): ?><p class="small muted">Precios con IVA incluido. IVA contenido: <?= e(plata_dec($h['iva_1'])) ?>.</p><?php endif; ?>
</section>

<?php if ($h['notas'] !== []): ?>
    <section class="card">
        <h2>Notas asociadas</h2>
        <ul class="list small">
            <?php foreach ($h['notas'] as $n): ?>
                <li><a href="<?= e(url('/comprobantes/' . $n['fe_clave'])) ?>"><?= e(Tipos::titulo($n['tipo'], $n['letra']) . ' ' . numero_visible($n)) ?></a>
                    · <?= e(fecha($n['fecha'])) ?> · <?= e(plata_dec($n['neto'])) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if ($puedeEmitir): ?>
    <?php
    $nroTxt = numero_visible($h);
    $waTexto = 'Hola' . (($razon !== '') ? ' ' . $razon : '') . '! Te paso el ' . $titulo . ' ' . $nroTxt . ' del ' . fecha($h['fecha']) . ' por ' . plata_dec($h['neto'])
        . '.' . (($emisor['empresa'] ?? '') !== '' ? ' ' . $emisor['empresa'] : '');
    $nombrePdf = preg_replace('/[^A-Za-z0-9._-]+/', '_', $titulo . '_' . $nroTxt) . '.pdf';
    ?>
    <section class="card" id="whatsapp">
        <h2>Enviar por WhatsApp</h2>
        <div class="toolbar" data-compartir data-texto="<?= e($waTexto) ?>" data-pdf="<?= e(url('/comprobantes/' . $h['fe_clave'] . '/pdf')) ?>" data-nombre="<?= e($nombrePdf) ?>">
            <label class="field"><span>WhatsApp del cliente (con código de área)</span>
                <input type="tel" value="<?= e($cli['telefono'] ?? '') ?>" maxlength="30" placeholder="11 2345 6789" data-wa-numero></label>
            <button class="btn" type="button" data-wa-abrir>Abrir WhatsApp</button>
            <button class="btn btn-ghost" type="button" data-wa-compartir hidden>Compartir el PDF</button>
        </div>
        <p class="small muted">«Abrir WhatsApp» escribe el mensaje; el PDF se adjunta a mano (bajalo con el botón PDF). En el celular, «Compartir el PDF» lo manda directo por WhatsApp.</p>
    </section>
    <script src="<?= e(asset('assets/compartir.js')) ?>" defer></script>
    <section class="card" id="mail">
        <h2>Enviar por mail</h2>
        <?php if (!\App\Core\Mailer::configurado()): ?>
            <p class="small muted">El envío por mail no está configurado en este servidor (en el sitio master: Sistema → Mail de salida; en un cliente: Sistema → Instalaciones de clientes en el master).</p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('/comprobantes/' . $h['fe_clave'] . '/mail')) ?>" class="toolbar">
            <?= csrf_field() ?>
            <label class="field"><span>Mails (separados por punto y coma)</span>
                <input name="email" value="<?= e($h['fe_cemailenvio'] ?: ($cli['emailfc'] ?? '')) ?>" maxlength="255" placeholder="cliente@mail.com"></label>
            <button class="btn" type="submit" <?= \App\Core\Mailer::configurado() ? '' : 'disabled' ?>>Enviar</button>
        </form>
        <?php if ($h['fe_dfechaenvio']): ?><p class="small muted">Último envío: <?= e(fecha($h['fe_dfechaenvio'])) ?>.</p><?php endif; ?>
    </section>
<?php endif; ?>
