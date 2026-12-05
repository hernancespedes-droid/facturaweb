<?php
/**
 * Conciliar el banco → un extracto (0.81.0, D-200…D-206): cada renglón con lo que se propone; el usuario confirma, elige otro o lo marca.
 * @var array<string,mixed> $c @var array<int,array<string,mixed>> $renglones @var array<int,array<string,mixed>> $propuestas @var array<string,mixed> $resumen
 * @var string $filtro @var bool $puede @var bool $recibos @var bool $compras
 */
use App\Modules\Conciliacion\ConciliacionService as S;
use App\Modules\Conciliacion\Emparejador as E;

$seguras = count(array_filter($propuestas, static fn ($p) => !empty($p['segura'])));
$pend = $resumen['por_estado']['P']['cantidad'];
$visibles = array_filter($renglones, static fn ($m) => $filtro === 'todos' || ($filtro === 'pendientes' ? $m['estado'] === 'P' : $m['estado'] !== 'P'));
$pill = ['P' => 'pill-warn', 'C' => 'pill-ok', 'G' => '', 'I' => ''];
$tab = static fn (string $k, string $t) => '<a class="btn btn-sm ' . ($filtro === $k ? '' : 'btn-ghost') . '" href="' . e(url('/conciliacion/' . (int) $c['id'] . '?ver=' . $k)) . '">' . $t . '</a>';
$marcar = static function (int $id) {
    $h = '<form method="post" action="' . e(url('/conciliacion/renglon/' . $id . '/marcar')) . '" class="en-linea" data-marcar>' . csrf_field()
        . '<select name="categoria" aria-label="Marcar como"><option value="">Es otra cosa…</option>';
    foreach (E::CATEGORIAS as $k => $t) {
        $h .= '<option value="' . e($k) . '">' . e($t) . '</option>';
    }
    return $h . '<option value="ignorar">No va (no se concilia)</option></select> <button class="btn btn-sm btn-ghost" type="submit">Marcar</button></form>';
};
?>
<div class="page-head">
    <div><p class="eyebrow">Conciliar el banco · <?= e($c['cuenta']) ?></p><h1>Extracto del <?= e(fecha($c['desde'])) ?> al <?= e(fecha($c['hasta'])) ?></h1>
        <p class="muted small"><?= e($c['archivo']) ?><?= (int) $c['con_ia'] === 1 ? ' · leído con IA: revisá los importes contra el PDF' : '' ?><?= (int) $c['repetidos'] > 0 ? ' · ' . (int) $c['repetidos'] . ' renglones ya estaban en otro extracto' : '' ?></p></div>
    <div class="acciones">
        <a class="btn btn-ghost" href="<?= e(url('/conciliacion')) ?>">Volver</a>
        <?php if ($puede): ?><form method="post" action="<?= e(url('/conciliacion/' . (int) $c['id'] . '/eliminar')) ?>" class="en-linea"><?= csrf_field() ?>
            <button class="btn btn-ghost" type="submit" data-confirmar-boton="¿Borrar este extracto? Se suelta lo conciliado de sus renglones; los cobros y pagos del sistema no se tocan.">Borrar el extracto</button></form><?php endif; ?>
    </div>
</div>
<?php if (!empty($c['notas'])): ?><div class="alerta alerta-info"><b>Al leerlo:</b> <?= e(str_replace("\n", ' · ', (string) $c['notas'])) ?></div><?php endif; ?>

<section class="kpis">
    <div class="kpi"><span class="kpi-l">Saldo inicial</span><b><?= $c['saldo_inicial'] !== null ? e(plata_dec($c['saldo_inicial'])) : '—' ?></b></div>
    <div class="kpi"><span class="kpi-l">Entró</span><b><?= e(plata_dec($resumen['entradas'])) ?></b></div>
    <div class="kpi"><span class="kpi-l">Salió</span><b><?= e(plata_dec(-$resumen['salidas'])) ?></b></div>
    <div class="kpi"><span class="kpi-l">Saldo final</span><b><?= $c['saldo_final'] !== null ? e(plata_dec($c['saldo_final'])) : '—' ?></b></div>
    <div class="kpi"><span class="kpi-l">Falta conciliar</span><b data-pendientes><?= (int) $pend ?></b></div>
</section>

<div class="toolbar">
    <?= $tab('pendientes', 'Pendientes (' . (int) $pend . ')') ?><?= $tab('listos', 'Conciliados y marcados') ?><?= $tab('todos', 'Todos') ?>
    <?php if ($puede && $seguras > 0): ?>
    <form method="post" action="<?= e(url('/conciliacion/' . (int) $c['id'] . '/seguras')) ?>" class="en-linea"><?= csrf_field() ?>
        <button class="btn" type="submit" data-confirmar-seguras>Confirmar las <?= $seguras ?> propuestas seguras</button></form>
    <?php endif; ?>
</div>

<div class="table-wrap"><table class="table table-cards" id="tabla-conciliacion">
    <thead><tr><th>Fecha</th><th>En el banco</th><th class="num">Entra</th><th class="num">Sale</th><th>Qué es</th><?php if ($puede): ?><th>Acción</th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($visibles as $id => $m):
        $p = $propuestas[$id] ?? null;
        $imp = (float) $m['importe']; ?>
        <tr id="r<?= (int) $id ?>" data-renglon="<?= (int) $id ?>" data-estado="<?= e($m['estado']) ?>">
            <td data-label="Fecha" class="nw"><?= e(fecha($m['fecha'])) ?></td>
            <td data-label="En el banco"><?= e($m['descripcion']) ?><?= $m['referencia'] !== '' ? '<br><small class="muted">Ref. ' . e($m['referencia']) . '</small>' : '' ?></td>
            <td data-label="Entra" class="num"><?= $imp > 0 ? e(plata_dec($imp)) : '' ?></td>
            <td data-label="Sale" class="num"><?= $imp < 0 ? e(plata_dec(-$imp)) : '' ?></td>
            <td data-label="Qué es">
            <?php if ($m['estado'] === 'C'): ?>
                <span class="pill pill-ok">Conciliado</span>
                <?php foreach ($m['vinculos'] as $v): ?><br><small><?= e($v['texto']) ?><?= !empty($v['nombre']) ? ' · ' . e($v['nombre']) : '' ?><?= !empty($v['fecha']) ? ' · ' . e(fecha($v['fecha'])) : '' ?>
                    <?= !empty($v['falta']) ? ' <span class="pill pill-mal">revisar</span>' : '' ?></small><?php endforeach; ?>
            <?php elseif ($m['estado'] === 'G'): ?>
                <span class="pill"><?= e(E::CATEGORIAS[$m['categoria']] ?? 'Gasto del banco') ?></span>
            <?php elseif ($m['estado'] === 'I'): ?>
                <span class="pill">No va</span><?= $m['nota'] !== '' ? ' <small class="muted">' . e($m['nota']) . '</small>' : '' ?>
            <?php elseif ($p === null): ?>
                <span class="pill pill-warn">Sin coincidencias</span>
                <?php if ($imp > 0): ?><br><small class="muted">No hay un cobro de ese importe cerca de esa fecha. Si es de un cliente, hacé el recibo y volvé.</small><?php endif; ?>
            <?php elseif ($p['tipo'] === 'sistema'): $s = $p['movs'][0]; ?>
                <span class="pill <?= $p['segura'] ? 'pill-ok' : 'pill-warn' ?>"><?= $p['segura'] ? 'Coincide' : 'Puede ser' ?></span>
                <br><b><?= e($s['texto']) ?></b><?= $s['nombre'] !== '' ? ' · ' . e($s['nombre']) : '' ?> <small class="muted">(<?= e(fecha($s['fecha'])) ?>)</small>
                <?php if ($p['otras'] !== []): ?><br><small class="muted">Hay <?= count($p['otras']) ?> opción(es) más del mismo importe.</small><?php endif; ?>
            <?php elseif ($p['tipo'] === 'gasto'): ?>
                <span class="pill pill-ok"><?= e(E::CATEGORIAS[$p['categoria']] ?? '') ?></span><?= !empty($p['recordado']) ? ' <small class="muted">(como la vez anterior)</small>' : '' ?>
            <?php elseif ($p['tipo'] === 'ignorar'): ?>
                <span class="pill">No va</span> <small class="muted">(como la vez anterior)</small>
            <?php elseif ($p['tipo'] === 'recibo'): ?>
                <span class="pill pill-warn">Sin recibo</span><br>Parece de <b><?= e($p['cliente']['razon_social']) ?></b>
                <small class="muted">(<?= $p['por'] === 'cuit' ? 'por el CUIT' : 'como la vez anterior' ?>)</small>
            <?php endif; ?>
            </td>
            <?php if ($puede): ?><td data-label="Acción" class="acciones-celda">
            <?php if ($m['estado'] !== 'P'): ?>
                <form method="post" action="<?= e(url('/conciliacion/renglon/' . (int) $id . '/deshacer')) ?>" class="en-linea"><?= csrf_field() ?>
                    <button class="btn btn-sm btn-ghost" type="submit">Deshacer</button></form>
            <?php else: ?>
                <?php if ($p !== null && $p['tipo'] === 'sistema'): ?>
                    <form method="post" action="<?= e(url('/conciliacion/renglon/' . (int) $id . '/conciliar')) ?>" class="en-linea"><?= csrf_field() ?>
                        <?php foreach ($p['claves'] as $k): ?><input type="hidden" name="claves[]" value="<?= e($k) ?>"><?php endforeach; ?>
                        <button class="btn btn-sm" type="submit" data-confirmar>Confirmar</button></form>
                <?php elseif ($p !== null && in_array($p['tipo'], ['gasto', 'ignorar'], true)): ?>
                    <form method="post" action="<?= e(url('/conciliacion/renglon/' . (int) $id . '/marcar')) ?>" class="en-linea"><?= csrf_field() ?>
                        <input type="hidden" name="categoria" value="<?= e($p['categoria']) ?>"><button class="btn btn-sm" type="submit" data-confirmar>Confirmar</button></form>
                <?php elseif ($p !== null && $p['tipo'] === 'recibo' && $recibos): ?>
                    <a class="btn btn-sm" href="<?= e(url('/recibos/nuevo?cliente=' . (int) $p['cliente']['codigo'])) ?>" target="_blank" rel="noopener">Hacer el recibo</a>
                <?php elseif ($p === null && $imp > 0 && $recibos): ?>
                    <a class="btn btn-sm btn-ghost" href="<?= e(url('/recibos/nuevo')) ?>" target="_blank" rel="noopener">Hacer un recibo</a>
                <?php endif; ?>
                <a class="btn btn-sm btn-ghost" href="<?= e(url('/conciliacion/renglon/' . (int) $id . '/elegir')) ?>">Elegir</a>
                <?= $marcar((int) $id) ?>
            <?php endif; ?>
            </td><?php endif; ?>
        </tr>
    <?php endforeach; ?>
    <?php if ($visibles === []): ?><tr><td colspan="6" class="muted"><?= $filtro === 'pendientes' ? 'No queda nada por conciliar en este extracto.' : 'No hay renglones.' ?></td></tr><?php endif; ?>
    </tbody>
</table></div>

<div class="grid-2">
<section class="card">
    <h2>Gastos e impuestos del banco</h2>
    <?php if ($resumen['gastos'] === []): ?><p class="muted small">Todavía no se marcó ninguno.</p><?php else: ?>
    <table class="table" id="tabla-gastos-banco"><thead><tr><th>Concepto</th><th class="num">Importe</th></tr></thead><tbody>
        <?php foreach ($resumen['gastos'] as $k => $v): ?><tr><td><?= e(E::CATEGORIAS[$k] ?? $k) ?></td><td class="num"><?= e(plata_dec(-$v)) ?></td></tr><?php endforeach; ?>
        <tr><td><b>Total</b></td><td class="num"><b><?= e(plata_dec(-array_sum($resumen['gastos']))) ?></b></td></tr>
    </tbody></table>
    <p class="small muted">Para el contador: el IVA y las percepciones del banco son crédito fiscal o pagos a cuenta.<?= $compras ? ' Si querés que vayan a compras y gastos, cargalos ahí como un gasto del banco.' : '' ?></p>
    <?php endif; ?>
</section>
<section class="card">
    <h2>En el sistema y no en el banco</h2>
    <?php if ($resumen['sin_banco'] === []): ?><p class="muted small">Todo lo del período que pasa por esta cuenta está en el extracto.</p><?php else: ?>
    <p class="small muted">Cobros y pagos del período que no aparecen en el extracto: pueden acreditarse en el mes que viene o haber ido a otra cuenta.</p>
    <table class="table" id="tabla-sin-banco"><thead><tr><th>Fecha</th><th>Movimiento</th><th class="num">Importe</th></tr></thead><tbody>
        <?php foreach ($resumen['sin_banco'] as $s): ?><tr><td class="nw"><?= e(fecha($s['fecha'])) ?></td><td><?= e($s['texto']) ?><?= $s['nombre'] !== '' ? '<br><small class="muted">' . e($s['nombre']) . '</small>' : '' ?></td>
            <td class="num"><?= e(plata_dec($s['importe'])) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
</section>
</div>
<script src="<?= e(asset('assets/conciliacion.js')) ?>" defer></script>
