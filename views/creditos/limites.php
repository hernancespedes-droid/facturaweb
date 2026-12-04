<?php
/** @var array<string,string> $f @var array<int,array<string,mixed>> $filas @var int $total @var int $pagina @var int $porPagina */
use App\Modules\Creditos\CreditosConfig;

$link = static fn (int $p) => url('/creditos/limites') . '?' . http_build_query(['pagina' => $p] + $f);
$paginas = (int) ceil($total / max(1, $porPagina));
$u = url('/creditos/limites');
$metodo = CreditosConfig::valor('limite_metodo');
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales</p><h1>Límites de crédito</h1>
        <p class="muted small">Método: <b><?= e(CreditosConfig::CAMPOS['limite_metodo'][3][$metodo] ?? $metodo) ?></b>.
            El límite se libera a medida que el cliente paga las cuotas.<?php if (puede('creditos.configurar')): ?> <a href="<?= e(url('/creditos/configuracion')) ?>">Cambiar</a><?php endif; ?></p></div>
</div>
<form method="get" action="<?= e($u) ?>" class="toolbar filtros">
    <input name="q" value="<?= e($f['q'] ?? '') ?>" placeholder="Cliente, código o CUIT" type="search" aria-label="Buscar">
    <label class="field"><span>Ver</span><select name="ver">
        <?php foreach (['con_creditos' => 'Con créditos', 'con_limite' => 'Con límite o ingreso cargado', '' => 'Todos los clientes'] as $k => $t): ?>
            <option value="<?= e($k) ?>" <?= ($f['ver'] ?? '') === $k ? 'selected' : '' ?>><?= e($t) ?></option>
        <?php endforeach; ?></select></label>
    <input type="hidden" name="orden" value="<?= e($f['orden'] ?? '') ?>">
    <button class="btn btn-ghost" type="submit">Buscar</button>
</form>
<?php if ($filas === []): ?>
    <p class="muted vacio">No hay clientes para esos filtros.</p>
<?php else: ?>
    <?= paginador($pagina, $paginas, $total, $porPagina, $link, true) ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><?= th_orden('Código', 'codigo', $f, $u, true) ?><?= th_orden('Cliente', 'cliente', $f, $u) ?><?= th_orden('Límite', 'limite', $f, $u, true) ?>
            <th class="num">Usado</th><th class="num">Disponible</th><?= th_orden('Ingreso', 'ingreso', $f, $u, true) ?><th class="num">Cuota máx./mes</th><th class="num">Paga por mes</th><th class="num">Créditos</th></tr></thead>
        <tbody>
        <?php foreach ($filas as $k): $l = $k['lim']; ?>
            <tr>
                <td data-label="Código" class="nw"><?= (int) $k['codigo'] ?></td>
                <td data-label="Cliente"><a href="<?= e(url('/creditos/limites/' . (int) $k['codigo'])) ?>"><?= e($k['razon_social']) ?></a></td>
                <td data-label="Límite" class="num nw"><?= $l['fijo'] !== null ? e(plata_dec($l['fijo'])) . ($l['propio'] ? '' : ' <small class="muted">por omisión</small>') : '' ?></td>
                <td data-label="Usado" class="num nw"><?= e(plata_dec($l['usado'])) ?></td>
                <td data-label="Disponible" class="num nw"><?= $l['disponible'] !== null ? ((float) $l['disponible'] <= 0.004 ? '<span class="badge badge-off">' . e(plata_dec($l['disponible'])) . '</span>' : e(plata_dec($l['disponible']))) : '' ?></td>
                <td data-label="Ingreso" class="num nw"><?= $l['ingreso'] !== null ? e(plata_dec($l['ingreso'])) : '' ?></td>
                <td data-label="Cuota máx./mes" class="num nw"><?= $l['cuota_max'] !== null ? e(plata_dec($l['cuota_max'])) : '' ?></td>
                <td data-label="Paga por mes" class="num nw"><?= $l['cuotas_mes'] > 0 ? e(plata_dec($l['cuotas_mes'])) : '' ?></td>
                <td data-label="Créditos" class="num"><?= (int) $l['abiertos'] ?: '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
