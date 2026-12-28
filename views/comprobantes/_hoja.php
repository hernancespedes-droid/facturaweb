<?php
/** El comprobante en su hoja, al costado de la lista (0.91.0, D-250). Dice lo mismo que la impresión (ComprobanteImpreso).
 * @var array<string,mixed> $h  @var array<string,mixed> $d  @var bool $puedeEmitir  @var float $porAcreditar */
use App\Core\Qr;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\Comprobantes\Tipos;

$u = url('/comprobantes/' . (int) $h['fe_clave']);
$titulo = mb_strtoupper(mb_substr($t = Tipos::NOMBRES[$h['tipo']] ?? $d['titulo'], 0, 1)) . mb_substr($t, 1);
$cli = $d['cliente'];
?>
<div class="hoja">
    <div class="hoja-cab">
        <div><b class="hoja-t"><?= e($d['emisor']['nombre']) ?></b><?= e($d['emisor']['condicion']) ?><?= $d['emisor']['cuit'] !== '' ? '<br>CUIT ' . e($d['emisor']['cuit']) : '' ?></div>
        <div class="hoja-letra"><?= e($d['letra']) ?></div>
        <div><b class="hoja-t"><?= e($titulo) ?></b><b><?= e($d['numero']) ?></b><br><?= e($d['fecha']) ?></div>
    </div>
    <div class="hoja-cli"><b><?= e($cli['razon_social']) ?></b><br><?= e(implode(' · ', array_filter([$cli['condicion'], $cli['cuit'] !== '' ? 'CUIT ' . $cli['cuit'] : '']))) ?>
        <br><?= e((string) $d['condicion_pago']) ?><?= $h['estado'] !== '' ? ' · <b class="texto-error">Anulado</b>' : '' ?></div>
    <div class="hoja-items">
        <table data-grilla="no"><thead><tr><th>Cant.</th><th>Detalle</th><th>Precio</th><th>Importe</th></tr></thead><tbody>
        <?php foreach ($d['items'] as $it): ?>
            <tr><td><?= e(numero($it['cantidad'], 3)) ?></td><td><?= e($it['descripcion']) ?><?= $it['texto'] !== '' ? '<small>' . e($it['texto']) . '</small>' : '' ?></td><td><?= e(numero($it['precio'], 2)) ?></td><td><?= e(numero($it['importe'], 2)) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php if ($d['items'] === []): ?><p class="hoja-vacia">Sin detalle de artículos.</p><?php endif; ?>
    </div>
    <div class="hoja-pie">
        <div class="hoja-qr<?= $d['qr'] !== null ? ' con-qr' : '' ?>"><?= $d['qr'] !== null ? Qr::svg($d['qr'], 3, 'QR de ARCA') : ($d['interno'] ? 'No fiscal' : 'Sin CAE') ?></div>
        <div class="totales">
            <?php foreach ($d['totales'] as [$rotulo, $importe, $final]): ?>
                <div<?= $final ? ' class="total-final"' : '' ?>><span><?= e($final ? 'Total' : $rotulo) ?></span><b><?= e(plata_dec($importe)) ?></b></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<div class="acciones-hoja">
    <a class="btn" href="<?= e($u . '/imprimir') ?>" target="_blank" rel="noopener">Imprimir</a>
    <a class="btn btn-ghost" href="<?= e($u) ?>">Abrir</a>
    <a class="btn btn-ghost" href="<?= e($u . '/pdf') ?>" target="_blank" rel="noopener">PDF</a>
    <?php if ($puedeEmitir && in_array($h['tipo'], ComprobantesService::COPIABLES, true)): ?><a class="btn btn-ghost" href="<?= e($u . '/copiar') ?>">Copiar</a><?php endif; ?>
    <?php if ($puedeEmitir && in_array($h['tipo'], ['FC', 'ND'], true) && $porAcreditar > 0): ?><a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=NC&desde=' . (int) $h['fe_clave']) ?>">Nota de crédito</a><?php endif; ?>
    <?php if ($puedeEmitir && $h['tipo'] === 'PR' && $h['estado'] === '' && $h['factura_generada'] === null && $h['notas'] === []): ?><a class="btn btn-ghost" href="<?= e($u . '/facturar') ?>">Generar factura</a><?php endif; ?>
</div>
