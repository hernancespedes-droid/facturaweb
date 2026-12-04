<?php
/**
 * Compras → Subir facturas de compra (0.74.0, D-172…D-174).
 * @var string $filtro @var array<int,array<string,mixed>> $filas @var bool $conIa @var bool $puedeCargar
 */
use App\Modules\Compras\SubidasController;
use App\Modules\Compras\SubidasService as S;

$alStock = \App\Core\Modulos::activo('stock_imagen') && \App\Core\Modulos::activo('stock') && puede('stock.mover'); // «Al stock» (D-178)
$pill = ['P' => 'pill-warn', 'L' => 'pill-ok', 'E' => 'pill-mal', 'C' => '', 'D' => ''];
$leer = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['leer'] ?? '')))));
?>
<div class="page-head">
    <div><p class="eyebrow">Compras</p><h1>Subir facturas de compra</h1></div>
    <?php if ($puedeCargar): ?><div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/compras/nueva')) ?>">Cargar una compra a mano</a></div><?php endif; ?>
</div>

<form method="post" action="<?= e(url('/compras/subidas')) ?>" enctype="multipart/form-data" class="card form-grid" id="form-subir-facturas" data-subir-facturas><?= csrf_field() ?>
    <h2 class="field-ancho">Subí las facturas</h2>
    <p class="small muted field-ancho">Sacale una foto a cada factura de proveedor (derecha, de cerca y con buena luz) o subí el PDF. Pueden ser varias juntas.
        <?= $conIa ? 'Cada una se lee sola con IA y queda lista para <b>revisar y cargar</b> como compra; nada se carga sin que alguien la revise.'
            : 'Quedan acá hasta que alguien las cargue como compra, con la factura a la vista.' ?></p>
    <div class="toolbar field-ancho">
        <label class="btn">Sacar una foto<input type="file" name="archivos[]" accept="image/*" capture="environment" hidden data-subir-camara></label>
        <label class="btn btn-ghost">Elegir fotos o PDF<input type="file" name="archivos[]" accept="image/jpeg,image/png,image/webp,application/pdf" multiple hidden data-subir-archivos></label>
    </div>
    <ul class="subir-elegidos field-ancho" data-subir-lista hidden></ul>
    <label class="field field-ancho"><span>Nota (opcional)</span><input name="nota" maxlength="255" placeholder="Ej.: llegó con la mercadería del martes, falta el remito"></label>
    <div class="acciones"><button class="btn" type="submit" data-subir-enviar disabled>Subir</button>
        <small class="muted" hidden data-subir-subiendo>Subiendo…</small></div>
</form>

<form method="get" action="<?= e(url('/compras/subidas')) ?>" class="toolbar filtros">
    <select name="ver" aria-label="Qué mostrar"><?php foreach (['' => 'Para cargar', 'cargadas' => 'Cargadas', 'descartadas' => 'Descartadas', 'todas' => 'Todas'] as $k => $t): ?>
        <option value="<?= $k ?>" <?= $filtro === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
    <button class="btn btn-ghost" type="submit">Ver</button>
</form>

<?php if ($filas === []): ?>
    <p class="muted vacio"><?= $filtro === '' ? 'No hay facturas para cargar.' : 'No hay facturas para ese filtro.' ?></p>
<?php else: ?>
<form method="post" action="<?= e(url('/compras/subidas/descartar')) ?>" id="form-subidas" data-subidas data-url-leer="<?= e(url('/compras/subidas/leer')) ?>"
      data-leer="<?= e(implode(',', $leer)) ?>" data-con-ia="<?= $conIa ? '1' : '0' ?>"><?= csrf_field() ?>
    <input type="hidden" name="ver" value="<?= e($filtro) ?>">
    <?php if ($puedeCargar): ?>
    <div class="toolbar">
        <?php if ($filtro === 'descartadas'): ?>
            <button class="btn btn-ghost" type="submit" name="accion" value="restaurar" data-requiere-tildadas="ids[]">Volver a la bandeja</button>
        <?php elseif ($filtro === ''): ?>
            <button class="btn btn-ghost" type="submit" data-requiere-tildadas="ids[]" data-confirmar-boton="¿Descartar las facturas elegidas? No se cargan como compra.">Descartar las elegidas</button>
            <?php if ($conIa): ?><button class="btn btn-ghost" type="button" data-subidas-leer-todas>Leer las que faltan</button><?php endif; ?>
        <?php endif; ?>
        <span class="small muted" data-subidas-avance aria-live="polite"></span>
    </div>
    <?php endif; ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><?php if ($puedeCargar): ?><th></th><?php endif; ?><th>Subida</th><th>Factura</th><th>Lo leído</th><th>Estado</th><th></th></tr></thead>
        <tbody><?php foreach ($filas as $x): $id = (int) $x['id']; $url = url('/compras/subidas/' . $id . '/archivo'); $abierta = in_array($x['estado'], ['P', 'L', 'E'], true); ?>
            <tr data-subida="<?= $id ?>" data-estado="<?= e($x['estado']) ?>">
                <?php if ($puedeCargar): ?><td><?php if ($abierta || $x['estado'] === 'D'): ?><input type="checkbox" name="ids[]" value="<?= $id ?>" aria-label="Elegir"><?php endif; ?></td><?php endif; ?>
                <td data-label="Subida" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $x['creado_en']))) ?><br><small class="muted"><?= e((string) ($x['usuario'] ?? '')) ?></small>
                    <?php if ((string) $x['nota'] !== ''): ?><br><small><?= e((string) $x['nota']) ?></small><?php endif; ?></td>
                <td data-label="Factura"><a href="<?= e($url) ?>" target="_blank" rel="noopener" class="subida-mini">
                    <?php if (str_starts_with((string) $x['mime'], 'image/')): ?><img src="<?= e($url) ?>" alt="" loading="lazy"><?php else: ?><span class="pill">PDF</span><?php endif; ?>
                    <span class="small"><?= e((string) $x['nombre']) ?></span></a></td>
                <td data-label="Lo leído" data-subida-resumen><?php if ($x['estado'] === 'C' && $x['compra_id']): ?>
                        <a href="<?= e(url('/compras/ver/' . (int) $x['compra_id'])) ?>"><?= e(trim($x['c_tipo'] . ' ' . $x['c_letra']) . ' ' . sprintf('%05d-%08d', (int) $x['c_pv'], (int) $x['c_numero'])) ?></a>
                        · <?= e(plata_dec((float) $x['c_total'])) ?>
                    <?php elseif (is_array($x['leido'])): ?><?= e(SubidasController::resumen($x['leido'])) ?>
                        <?php if (($x['leido']['notas'] ?? []) !== []): ?><br><small class="badge badge-warn" title="<?= e(implode(' · ', (array) $x['leido']['notas'])) ?>">Ojo: <?= count((array) $x['leido']['notas']) ?> cosa(s) para revisar</small><?php endif; ?>
                    <?php elseif ($x['estado'] === 'E'): ?><small class="muted"><?= e((string) $x['error']) ?></small>
                    <?php else: ?><small class="muted"><?= $conIa ? 'Sin leer todavía' : 'Sin lectura (se carga a mano)' ?></small><?php endif; ?></td>
                <td data-label="Estado"><span class="pill <?= $pill[$x['estado']] ?? '' ?>" data-subida-estado><?= e(S::ESTADOS[$x['estado']] ?? $x['estado']) ?></span></td>
                <td><?php if ($abierta && $puedeCargar): ?><a class="btn btn-sm" href="<?= e(url('/compras/subidas/' . $id . '/cargar')) ?>">Cargar</a><?php endif; ?>
                    <?php if ($alStock && in_array($x['estado'], ['L', 'C'], true) && (($x['leido']['items'] ?? []) !== [])): ?>
                        <a class="btn btn-ghost btn-sm" href="<?= e(url('/stock/desde-imagen/subida/' . $id)) ?>" title="Pasar los renglones de esta factura al stock">Al stock</a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
</form>
<?php endif; ?>
<script src="<?= e(asset('assets/compras-subidas.js')) ?>" defer></script>
