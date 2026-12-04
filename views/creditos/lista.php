<?php
/** @var array<string,string> $f @var array<int,array<string,mixed>> $filas @var int $total @var int $pagina @var int $porPagina */
use App\Modules\Creditos\CreditoCalculo;

$link = static fn (int $p) => url('/creditos') . '?' . http_build_query(['pagina' => $p] + $f);
$paginas = (int) ceil($total / max(1, $porPagina));
$u = url('/creditos');
$hoy = date('Y-m-d');
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales</p><h1>Créditos otorgados</h1>
        <p class="muted small">Se otorgan al cobrar una factura o un presupuesto con «Crédito personal en cuotas». Cada cuota se cobra con el recibo de siempre.</p></div>
    <div class="acciones">
        <?php if (puede('comprobantes.emitir') && puede('creditos.otorgar')): ?><a class="btn" href="<?= e(url('/comprobantes/nuevo?tipo=PR')) ?>">+ Vender en cuotas</a><?php endif; ?>
        <a class="btn btn-ghost" href="<?= e(url('/creditos/simulador')) ?>">Simulador</a>
    </div>
</div>
<form method="get" action="<?= e($u) ?>" class="toolbar filtros">
    <input name="q" value="<?= e($f['q'] ?? '') ?>" placeholder="Cliente, CUIT o N.º de crédito" type="search" aria-label="Buscar">
    <label class="field"><span>Estado</span>
        <select name="estado">
            <?php foreach (['vigente' => 'Con saldo', 'atrasado' => 'Con cuotas vencidas', 'cancelado' => 'Cancelados', '' => 'Todos'] as $k => $t): ?>
                <option value="<?= e($k) ?>" <?= ($f['estado'] ?? '') === $k ? 'selected' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
        </select></label>
    <label class="field"><span>Desde</span><input name="desde" value="<?= e($f['desde'] ?? '') ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric"></label>
    <label class="field"><span>Hasta</span><input name="hasta" value="<?= e($f['hasta'] ?? '') ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric"></label>
    <input type="hidden" name="orden" value="<?= e($f['orden'] ?? '') ?>">
    <button class="btn btn-ghost" type="submit">Buscar</button>
</form>
<?php if ($filas === []): ?>
    <p class="muted vacio">No hay créditos para esos filtros.</p>
<?php else: ?>
    <?= paginador($pagina, $paginas, $total, $porPagina, $link, true) ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><?= th_orden('N.º', 'numero', $f, $u, true) ?><?= th_orden('Fecha', 'fecha', $f, $u, true) ?><?= th_orden('Cliente', 'cliente', $f, $u) ?>
            <th>Plan</th><?= th_orden('Total', 'total', $f, $u, true) ?><th>Pagas</th><?= th_orden('Saldo', 'saldo', $f, $u, true) ?><?= th_orden('Vencido', 'vencido', $f, $u, true) ?><?= th_orden('Próximo vto.', 'proximo', $f, $u) ?></tr></thead>
        <tbody>
        <?php foreach ($filas as $r): $saldo = (float) $r['saldo']; $venc = (float) $r['vencido']; ?>
            <tr>
                <td data-label="N.º" class="nw"><a href="<?= e(url('/creditos/' . (int) $r['id'])) ?>"><b><?= (int) $r['id'] ?></b></a></td>
                <td data-label="Fecha" class="nw"><?= e(fecha($r['fecha'])) ?></td>
                <td data-label="Cliente"><?= e($r['razon_social']) ?> <small class="muted">(<?= (int) $r['cliente'] ?>)</small></td>
                <td data-label="Plan"><?= (int) $r['cuotas'] ?> <?= e(CreditoCalculo::textoFrecuencia((string) $r['frecuencia'])) ?> de <?= e(plata_dec($r['valor_cuota'])) ?></td>
                <td data-label="Total" class="num nw"><?= e(plata_dec($r['total'])) ?></td>
                <td data-label="Pagas" class="num"><?= (int) $r['pagas'] ?>/<?= (int) $r['cuotas'] ?></td>
                <td data-label="Saldo" class="num nw"><?= $saldo <= 0.004 ? '<span class="badge badge-ok">Cancelado</span>' : e(plata_dec($saldo)) ?></td>
                <td data-label="Vencido" class="num nw"><?= $venc > 0.004 ? '<span class="badge badge-off">' . e(plata_dec($venc)) . '</span>' : '' ?></td>
                <td data-label="Próximo vto." class="nw"><?= $r['proximo'] !== null ? e(fecha($r['proximo'])) . ((string) $r['proximo'] < $hoy ? ' <small class="muted">vencido</small>' : '') : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
