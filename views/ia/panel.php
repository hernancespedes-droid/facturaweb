<?php
/** Sistema → IA de los clientes (master). @var string $mes @var array<string,array<string,mixed>> $resumen @var array<string,array<string,mixed>> $saldos
 *  @var array<string,string> $clientes @var string $modo */
$u = url('/sistema/ia');
$fmt = static fn (float $v, int $d = 2): string => number_format($v, $d, ',', '.');
$hosts = array_unique(array_merge(array_keys($clientes), array_keys($saldos), array_keys($resumen)));
$principal = $resumen[''] ?? null;
$tot = ['lecturas' => 0, 'costo' => 0.0, 'pedidos' => 0];
foreach ($resumen as $r) { $tot['lecturas'] += $r['lecturas']; $tot['costo'] += $r['costo_usd']; $tot['pedidos'] += $r['pedidos']; }
?>
<div class="page-head"><div><p class="eyebrow">Sistema</p><h1>IA de los clientes</h1>
    <p class="muted">Los clientes usan la IA con tu clave de Anthropic, que está solo en el master. Cada página de PDF o foto es 1 lectura; el texto, 1 cada 20.000 caracteres.</p></div></div>
<?php if ($modo !== 'produccion'): ?>
    <p class="alerta alerta-error">La IA del master está en modo «<?= e($modo) ?>»: para atender a los clientes poné <code>'ia' => ['modo' => 'produccion', 'clave' => '…']</code> en config/local.php.</p>
<?php endif; ?>
<form method="get" action="<?= e($u) ?>" class="toolbar filtros">
    <label class="field"><span>Mes</span><input name="mes" value="<?= e($mes) ?>" placeholder="AAAA-MM" pattern="\d{4}-\d{2}"></label>
    <button class="btn btn-ghost" type="submit">Ver</button>
    <p class="muted small">En <?= e($mes) ?>: <b><?= $tot['lecturas'] ?></b> lecturas en <?= $tot['pedidos'] ?> pedidos, costo US$ <b><?= $fmt($tot['costo']) ?></b><?= $tot['lecturas'] > 0 ? ' (US$ ' . $fmt($tot['costo'] / $tot['lecturas'], 3) . ' por lectura)' : '' ?>.</p>
</form>
<div class="table-wrap"><table class="table table-cards">
    <thead><tr><th>Instalación</th><th class="num">Cupo mensual</th><th class="num">Usadas del cupo</th><th class="num">Extra</th><th class="num">Disponibles</th><th class="num">Tope por día</th>
        <th class="num">Lecturas del mes</th><th class="num">US$ del mes</th><th>Cambiar</th></tr></thead>
    <tbody>
    <?php if ($principal !== null): ?>
        <tr><td data-label="Instalación"><b>Principal (master)</b></td><td colspan="5" class="muted" data-label="Saldo">Sin tope</td>
            <td class="num" data-label="Lecturas del mes"><?= $principal['lecturas'] ?></td><td class="num" data-label="US$ del mes"><?= $fmt($principal['costo_usd']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php foreach ($hosts as $h): if ($h === '') { continue; } $s = $saldos[$h] ?? null; $r = $resumen[$h] ?? null; ?>
        <tr>
            <td data-label="Instalación"><b><?= e($clientes[$h] ?? $h) ?></b><br><span class="muted small"><?= e($h) ?></span>
                <?php if ($s === null): ?><br><span class="muted small">Sin IA incluida</span><?php elseif (!$s['activo']): ?><br><span class="texto-error small">IA pausada</span><?php endif; ?></td>
            <td class="num" data-label="Cupo mensual"><?= $s['cupo_mensual'] ?? '—' ?></td>
            <td class="num" data-label="Usadas del cupo"><?= $s['usado_mes'] ?? '—' ?></td>
            <td class="num" data-label="Extra"><?= $s['extra'] ?? '—' ?></td>
            <td class="num" data-label="Disponibles"><b><?= $s['disponibles'] ?? '—' ?></b></td>
            <td class="num" data-label="Tope por día"><?= $s === null ? '—' : ($s['tope_diario'] ?: 'sin tope') ?></td>
            <td class="num" data-label="Lecturas del mes"><?= $r['lecturas'] ?? 0 ?><?= ($r['errores'] ?? 0) > 0 ? ' <span class="muted small">(' . $r['errores'] . ' con error)</span>' : '' ?></td>
            <td class="num" data-label="US$ del mes"><?= $fmt((float) ($r['costo_usd'] ?? 0)) ?></td>
            <td data-label="Cambiar"><details><summary class="btn btn-ghost btn-sm">Cupo y paquetes</summary>
                <form method="post" action="<?= e($u) ?>" class="form-grid" data-ia-form><?= csrf_field() ?>
                    <input type="hidden" name="instancia" value="<?= e($h) ?>">
                    <label class="field"><span>Cupo por mes (lecturas)</span><input name="cupo_mensual" type="number" min="0" value="<?= (int) ($s['cupo_mensual'] ?? 100) ?>"></label>
                    <label class="field"><span>Tope por día (0 = sin tope)</span><input name="tope_diario" type="number" min="0" value="<?= (int) ($s['tope_diario'] ?? 50) ?>"></label>
                    <label class="field field-check"><input type="checkbox" name="activo" value="1" <?= $s === null || $s['activo'] ? 'checked' : '' ?>> IA habilitada</label>
                    <label class="field"><span>Sumar paquete (lecturas; negativo resta)</span><input name="paquete" type="number" value="0"></label>
                    <label class="field"><span>Importe cobrado ($)</span><input name="importe" data-decimales="2" inputmode="decimal"></label>
                    <label class="field"><span>Nota</span><input name="nota" maxlength="200" placeholder="Paquete 500, pagado por transferencia"></label>
                    <div class="acciones"><button class="btn" type="submit">Guardar</button></div>
                </form></details></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<p class="muted small">Para que un cliente use la IA incluida: prendé el módulo «IA incluida» en Instalaciones → Administrar → Módulos y dale un cupo acá. Sin saldo, la IA le avisa que se quedó sin lecturas.</p>
