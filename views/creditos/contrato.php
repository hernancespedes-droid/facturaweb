<?php
/** Solicitud y contrato de venta en cuotas para firmar. @var array<string,mixed> $c @var array<string,mixed> $empresa @var array<string,string> $cfg */
use App\Modules\Comprobantes\Tipos;
use App\Modules\Creditos\CreditoCalculo;
use App\Modules\Creditos\CreditosService;

$p = static fn ($x) => '$ ' . number_format((float) $x, 2, ',', '.');
$pct = static fn ($x) => CreditosService::pct((float) $x);
$cb = $c['comprobante'];
$frec = CreditoCalculo::textoFrecuencia((string) $c['frecuencia']);
$jurisdiccion = trim((string) ($cfg['jurisdiccion'] ?? '')) !== '' ? (string) $cfg['jurisdiccion'] : 'los tribunales ordinarios correspondientes al domicilio real del comprador';
$n = 0;
?><!doctype html>
<html lang="es-AR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Contrato del crédito N.º <?= (int) $c['id'] ?></title>
    <?php require __DIR__ . '/_imprimir_estilo.php'; ?>
</head>
<body>
<div class="acciones"><button type="button" onclick="window.print()">Imprimir</button><a href="<?= e(url('/creditos/' . (int) $c['id'])) ?>">Volver al crédito</a></div>
<main class="hoja">
    <header class="cab">
        <div><div class="empresa"><?= e((string) ($empresa['empresa'] ?? '')) ?></div>
            <div><?= !empty($empresa['cuit']) ? 'CUIT ' . e(cuit_texto($empresa['cuit'])) : '' ?><?= !empty($empresa['tk_direccion']) ? ' · ' . e($empresa['tk_direccion']) : '' ?><?= !empty($empresa['tk_telefono']) ? ' · Tel. ' . e($empresa['tk_telefono']) : '' ?></div>
            <?php if (($cfg['bcra_inscripto'] ?? '0') === '1'): ?><div>Proveedor no financiero de crédito inscripto en el BCRA<?= trim((string) ($cfg['bcra_numero'] ?? '')) !== '' ? ' N.º ' . e($cfg['bcra_numero']) : '' ?></div><?php endif; ?></div>
        <div class="dato"><h1>Contrato de venta en cuotas</h1>Crédito N.º <?= (int) $c['id'] ?> · <?= e(fecha($c['fecha'])) ?>
            <?php if ($cb !== null): ?><br><?= e(Tipos::titulo((string) $cb['tipo'], (string) $cb['letra'])) ?> <?= e(numero_visible($cb)) ?><?php endif; ?></div>
    </header>

    <h2>Comprador</h2>
    <p><b><?= e($c['razon_social']) ?></b> (cliente <?= (int) $c['cliente'] ?>)<?= $c['cuit'] ? ' · CUIT/DNI ' . e(cuit_texto($c['cuit'])) : '' ?><br>
        Domicilio: <?= e(trim((string) $c['domicilio'] . ' ' . (string) $c['localidad'])) ?: '______________________________' ?><?= $c['telefono'] ? ' · Tel. ' . e($c['telefono']) : '' ?></p>
    <?php foreach ($c['garantes'] as $g): ?>
        <h2>Garante (fiador solidario, liso, llano y principal pagador)</h2>
        <p><b><?= e($g['razon_social']) ?></b><?= $g['cuit'] ? ' · CUIT/DNI ' . e(cuit_texto($g['cuit'])) : '' ?><br>
            Domicilio: <?= e(trim((string) $g['domicilio'] . ' ' . (string) $g['localidad'])) ?: '______________________________' ?><?= $g['telefono'] ? ' · Tel. ' . e($g['telefono']) : '' ?></p>
    <?php endforeach; ?>

    <h2>Lo que se compra</h2>
    <?php if ($c['renglones'] !== []): ?>
        <table><thead><tr><th>Detalle</th><th class="num">Cantidad</th><th class="num">Importe</th></tr></thead><tbody>
            <?php foreach ($c['renglones'] as $r): ?><tr><td><?= e((string) $r['observaciones']) ?></td><td class="num"><?= e(numero((float) $r['unidades'])) ?></td><td class="num"><?= e($p($r['total_item'])) ?></td></tr><?php endforeach; ?>
        </tbody></table>
    <?php else: ?><p>Según comprobante de la venta.</p><?php endif; ?>

    <h2>Condiciones de la financiación (art. 36, Ley 24.240)</h2>
    <div class="grandes">
        <div><span>Precio de contado</span><b><?= e($p($c['contado'])) ?></b></div>
        <div><span>Anticipo</span><b><?= e($p($c['anticipo'])) ?></b></div>
        <div><span>Saldo financiado</span><b><?= e($p($c['capital'])) ?></b></div>
        <div><span>Cuotas</span><b><?= (int) $c['cantidad'] ?> <?= e($frec) ?> de <?= e($p($c['valor_cuota'])) ?></b></div>
        <div><span>Total a pagar en cuotas</span><b><?= e($p($c['total'])) ?></b></div>
        <div><span>Precio total financiado</span><b><?= e($p((float) $c['anticipo'] + (float) $c['total'])) ?></b></div>
        <div><span>Intereses<?= (float) $c['iva_interes'] > 0 ? ' (con IVA ' . e($pct($c['iva_interes'])) . ')' : '' ?></span><b><?= e($p($c['interes'])) ?></b></div>
        <div><span>Tasa nominal anual (TNA) / efectiva anual (TEA)</span><b><?= e($pct($c['tna'])) ?> / <?= e($pct($c['tea'])) ?></b></div>
        <div><span>Costo financiero total efectivo anual (CFT)</span><b><?= e($pct($c['cft'])) ?></b></div>
    </div>

    <h2>Plan de pagos</h2>
    <table><thead><tr><th>Cuota</th><th>Vencimiento</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">Importe</th></tr></thead><tbody>
        <?php foreach ($c['cuotas'] as $q): ?><tr><td><?= (int) $q['numero'] ?>/<?= (int) $c['cantidad'] ?></td><td><?= e(fecha($q['vencimiento'])) ?></td>
            <td class="num"><?= e($p($q['capital'])) ?></td><td class="num"><?= e($p($q['interes'])) ?></td><td class="num"><b><?= e($p($q['total'])) ?></b></td></tr><?php endforeach; ?>
    </tbody></table>

    <h2>Cláusulas</h2>
    <p class="clausula"><?= ++$n ?>. El comprador recibe de conformidad lo detallado y se obliga a pagar el saldo financiado en las cuotas y fechas del plan de pagos, en el domicilio del vendedor o por los medios que éste habilite.</p>
    <p class="clausula"><?= ++$n ?>. La mora se produce de pleno derecho por el solo vencimiento de cualquier cuota, sin necesidad de interpelación (art. 886 del Código Civil y Comercial). Las cuotas impagas devengan el interés punitorio que informe el vendedor, que no podrá superar los límites legales.</p>
    <p class="clausula"><?= ++$n ?>. El comprador puede pagar cuotas por adelantado o cancelar el total anticipadamente, con la reducción de los intereses no devengados que corresponda (art. 36, Ley 24.240).</p>
    <p class="clausula"><?= ++$n ?>. Los datos de este contrato pueden ser informados a centrales de información crediticia, con los alcances de la Ley 25.326.</p>
    <?php if ($c['garantes'] !== []): ?><p class="clausula"><?= ++$n ?>. El garante se constituye en fiador solidario, liso, llano y principal pagador de todas las obligaciones del comprador, con renuncia a los beneficios de excusión y división.</p><?php endif; ?>
    <?php if (trim((string) ($cfg['clausula'] ?? '')) !== ''): ?><p class="clausula"><?= ++$n ?>. <?= e($cfg['clausula']) ?></p><?php endif; ?>
    <p class="clausula"><?= ++$n ?>. Para cualquier controversia son competentes <?= e($jurisdiccion) ?>. Se firman tantos ejemplares como partes, de un mismo tenor.</p>

    <div class="firmas"><div>Comprador<br>Firma y aclaración</div><?php if ($c['garantes'] !== []): ?><div>Garante<br>Firma y aclaración</div><?php else: ?><div></div><?php endif; ?><div>Por el vendedor</div></div>
</main>
</body>
</html>
