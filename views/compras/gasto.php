<?php
use App\Modules\Compras\GastoRapidoService as G;

/**
 * Gasto rápido (0.83.0, D-214…D-217): qué, cuánto, cuándo y de dónde salió la plata. El resto se completa solo.
 * @var array $datos @var array<string,string> $errores @var string $operacion @var array $conceptos @var array $centros @var int $general
 * @var array $pendientes @var array $fijos @var array $recordados @var array $ultimos @var bool $conCaja @var ?array $turno @var ?array $prov
 * @var bool $conFoto
 */
$d = $datos;
$v = static fn (string $k, string $def = '') => e((string) ($d[$k] ?? $def));
$err = static fn (string $k) => isset($errores[$k]) ? '<span class="field-error">' . e($errores[$k]) . '</span>' : '';
$conceptoSel = (int) ($d['concepto_id'] ?? 0);
$origenSel = (string) ($d['origen'] ?? '');
$centroSel = (int) ($d['centro_id'] ?? 0);
$sinTurno = $conCaja && $turno === null;
$m0 = static fn ($x) => '$ ' . number_format((float) $x, 0, ',', '.');
$datosJs = [
    'conceptos' => array_values(array_map(static fn ($c) => ['id' => (int) $c['id'], 'nombre' => (string) $c['nombre'], 'centro' => (int) ($c['centro_id'] ?? 0)], $conceptos)),
    'centros' => array_map(static fn ($c) => (string) $c['completo'], $centros),
    'palabras' => G::PALABRAS, 'recordados' => $recordados, 'origenes' => G::ORIGENES, 'sinTurno' => $sinTurno, 'general' => $general,
];
$haySoporte = \App\Core\Modulos::activo('soporte') && \App\Modules\Auth\Auth::puede('soporte.usar');
?>
<div class="page-head"><div><p class="eyebrow">Compras</p><h1>Gasto rápido</h1></div>
    <div class="acciones">
        <a class="btn btn-ghost" href="<?= e(url('/compras/lista?tipo=GS')) ?>">Gastos anotados</a>
        <a class="btn btn-ghost" href="<?= e(url('/compras/nueva')) ?>">Compra con factura</a>
    </div></div>
<?php if (isset($errores['general'])): ?><div class="alerta alerta-error" role="alert"><?= e($errores['general']) ?></div><?php endif; ?>

<div class="gr-grilla">
<form method="post" action="<?= e(url('/compras/gasto')) ?>" enctype="multipart/form-data" class="gr-form" id="form-gasto" data-gasto-rapido>
    <?= csrf_field() ?>
    <input type="hidden" name="operacion" value="<?= e($operacion) ?>">
    <input type="hidden" name="gasto_fijo_id" value="<?= (int) ($d['gasto_fijo_id'] ?? 0) ?: '' ?>" data-gr-fijo>
    <script type="application/json" id="gr-datos"><?= json_encode($datosJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>

    <section class="card gr-asistente">
        <div class="gr-charla">
            <span class="gr-avatar" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5h16v11H9l-5 4z"/><path d="M8 10h8"/></svg></span>
            <div class="gr-burbuja">
                <?php if ((int) ($d['gasto_fijo_id'] ?? 0) > 0): ?>
                    <p><b>Te lo dejé listo como el mes pasado.</b> Revisá el importe y anotalo.</p>
                <?php else: ?>
                    <p><b>Contame qué pagaste</b> y yo lo acomodo. Escribilo como te salga: <i>«sueldo de Franco»</i>, <i>«luz de noviembre»</i>, <i>«alquiler del local»</i>.</p>
                <?php endif; ?>
            </div>
        </div>
        <label class="field gr-que"><span>¿Qué pagaste?</span>
            <input name="detalle" value="<?= $v('detalle') ?>" maxlength="255" autocomplete="off" placeholder="Ej.: sueldo de Franco" data-gr-texto <?= (int) ($d['gasto_fijo_id'] ?? 0) > 0 ? '' : 'autofocus' ?>>
            <?= $err('detalle') ?></label>
        <div class="gr-sugerencia" data-gr-sugerencia role="status" aria-live="polite" hidden></div>

        <fieldset class="gr-conceptos">
            <legend>Es de…</legend>
            <div class="gr-chips" data-gr-conceptos>
                <?php foreach ($conceptos as $id => $c): ?>
                    <label class="gr-chip"><input type="radio" name="concepto_id" value="<?= (int) $id ?>" <?= $conceptoSel === (int) $id ? 'checked' : '' ?>><span><?= e($c['nombre']) ?></span></label>
                <?php endforeach; ?>
            </div>
            <?= $err('concepto_id') ?>
        </fieldset>

        <div class="gr-fila">
            <label class="field gr-importe"><span>¿Cuánto?</span>
                <input name="importe" value="<?= $v('importe') ?>" inputmode="decimal" data-decimales="2" placeholder="0,00" autocomplete="off" data-gr-importe required><?= $err('importe') ?></label>
            <label class="field"><span>¿Cuándo?</span>
                <input name="fecha" value="<?= $v('fecha', date('d/m/Y')) ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric" required><?= $err('fecha') ?></label>
        </div>

        <fieldset class="gr-origen">
            <legend>¿De dónde salió la plata?</legend>
            <div class="gr-chips gr-chips-grandes" data-gr-origenes>
                <?php foreach (G::ORIGENES as $k => $t): ?>
                    <label class="gr-chip gr-chip-grande"><input type="radio" name="origen" value="<?= e($k) ?>" <?= $origenSel === $k ? 'checked' : '' ?>>
                        <span><b><?= e($t) ?></b><small><?= e($k === 'E' && $sinTurno ? 'Abrí tu turno de caja primero' : G::ORIGENES_AYUDA[$k]) ?></small></span></label>
                <?php endforeach; ?>
            </div>
            <?= $err('origen') ?>
            <?php if ($sinTurno): ?><p class="small muted" data-gr-sin-turno hidden>Para que salga de la caja abrí tu turno en <a href="<?= e(url('/caja')) ?>">Caja › Mi caja</a>, o elegí otro origen.</p><?php endif; ?>
        </fieldset>

        <label class="field"><span>¿A quién? <small class="muted">(optativo: no hace falta darlo de alta)</small></span>
            <input name="a_quien" value="<?= $v('a_quien') ?>" maxlength="80" autocomplete="off" placeholder="Ej.: Franco, el dueño del local" list="gr-quienes" data-gr-quien><?= $err('a_quien') ?></label>
        <datalist id="gr-quienes"><?php foreach (array_unique(array_filter(array_column($recordados, 'a_quien'))) as $q): ?><option value="<?= e($q) ?>"><?php endforeach; ?></datalist>

        <label class="gr-repetir"><input type="checkbox" name="repetir" value="1" <?= ($d['repetir'] ?? '') === '1' ? 'checked' : '' ?> data-gr-repetir>
            <span><b>Se repite todos los meses.</b> Te lo recuerdo el mes que viene con el mismo importe.</span></label>

        <details class="gr-mas" <?= isset($errores['proveedor']) || isset($errores['centro_id']) || $centroSel > 0 || $prov !== null ? 'open' : '' ?>>
            <summary>Más opciones (proveedor, centro de costos, foto del comprobante)</summary>
            <div class="form-grid grid-campos">
                <div>
                    <?php $nombre = 'proveedor'; $titulo = 'Proveedor (si ya lo tenés cargado)'; $autofocus = false; include __DIR__ . '/_proveedor.php'; ?>
                    <?= $err('proveedor') ?>
                </div>
                <label class="field"><span>Centro de costos</span><select name="centro_id" data-gr-centro>
                    <option value="" data-gr-centro-auto>El del concepto</option>
                    <?php foreach ($centros as $id => $c): ?><option value="<?= (int) $id ?>" <?= $centroSel === (int) $id ? 'selected' : '' ?>><?= ($c['nivel'] ? '— ' : '') . e($c['nombre']) ?></option><?php endforeach; ?>
                </select><?= $err('centro_id') ?></label>
                <label class="field"><span>Foto o PDF del comprobante <small class="muted">(se guarda con el gasto)</small></span>
                    <input type="file" name="adjuntos[]" accept="image/*,application/pdf" multiple></label>
            </div>
        </details>

        <div class="gr-enviar">
            <p class="gr-resumen" data-gr-resumen aria-live="polite"></p>
            <button class="btn btn-grande" type="submit">Anotar el gasto</button>
        </div>
    </section>
</form>

<aside class="gr-lateral">
    <?php if ($pendientes !== []): ?>
        <section class="card gr-pendientes" data-gr-pendientes>
            <h2>Este mes te falta anotar</h2>
            <p class="small muted">Son los gastos que se repiten. Revisá el importe y anotalo con un clic.</p>
            <?php foreach ($pendientes as $f): ?>
                <form method="post" action="<?= e(url('/compras/gasto')) ?>" class="gr-pendiente">
                    <?= csrf_field() ?>
                    <input type="hidden" name="operacion" value="<?= e(bin2hex(random_bytes(16))) ?>">
                    <input type="hidden" name="gasto_fijo_id" value="<?= (int) $f['id'] ?>">
                    <input type="hidden" name="concepto_id" value="<?= (int) $f['concepto_id'] ?>">
                    <input type="hidden" name="centro_id" value="<?= (int) ($f['centro_id'] ?? 0) ?: '' ?>">
                    <input type="hidden" name="proveedor" value="<?= (int) ($f['proveedor_id'] ?? 0) ?: '' ?>">
                    <input type="hidden" name="a_quien" value="<?= e($f['a_quien']) ?>">
                    <input type="hidden" name="detalle" value="<?= e($f['detalle']) ?>">
                    <input type="hidden" name="origen" value="<?= e($f['origen']) ?>">
                    <input type="hidden" name="fecha" value="<?= e(date('d/m/Y')) ?>">
                    <div class="gr-pendiente-que"><b><?= e($f['concepto']) ?></b>
                        <span class="small muted"><?= e(trim(($f['a_quien'] !== '' ? $f['a_quien'] : (string) ($f['proveedor'] ?? '')) . ' · ' . (G::ORIGENES[$f['origen']] ?? ''), ' ·')) ?></span></div>
                    <input name="importe" value="<?= e(number_format((float) $f['importe'], 2, ',', '.')) ?>" inputmode="decimal" data-decimales="2" aria-label="Importe de <?= e($f['concepto']) ?>">
                    <button class="btn btn-sm" type="submit">Anotar</button>
                    <a class="small" href="<?= e(url('/compras/gasto?fijo=' . (int) $f['id'])) ?>">Cambiar algo</a>
                </form>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($conFoto): ?>
        <section class="card gr-ia">
            <p class="gr-ia-sello">IA incluida</p>
            <h2>¿Tenés el ticket o la factura?</h2>
            <p>Sacale una foto y la leo por vos: proveedor, fecha, importes e IVA. Usa una lectura de IA por foto.</p>
            <a class="btn btn-ghost" href="<?= e(url('/compras/subidas')) ?>">Subir la foto</a>
        </section>
    <?php else: ?>
        <section class="card gr-ia gr-ia-invitacion">
            <p class="gr-ia-sello">Con IA incluida</p>
            <h2>Cargá el gasto con una foto</h2>
            <p>Sacale una foto al ticket o a la factura y el asistente de IA completa todo solo. Se activa con las lecturas de IA de tu plan.</p>
            <?php if ($haySoporte): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('/soporte/nuevo')) ?>">Quiero activarlo</a><?php else: ?><p class="small muted">Consultá a O&amp;S para activarlo.</p><?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($ultimos !== []): ?>
        <section class="card">
            <h2>Lo último que anotaste</h2>
            <ul class="gr-ultimos">
                <?php foreach ($ultimos as $u): ?>
                    <li<?= $u['estado'] === 'A' ? ' class="muted"' : '' ?>><a href="<?= e(url('/compras/ver/' . (int) $u['id'])) ?>"><b><?= e((string) $u['concepto']) ?></b>
                        <?= $u['quien'] !== 'Sin proveedor' ? ' · ' . e($u['quien']) : '' ?></a>
                        <span class="gr-ultimo-imp"><?= e($m0($u['total'])) ?></span>
                        <span class="small muted"><?= e(fecha($u['fecha'])) ?><?= $u['estado'] === 'A' ? ' · anulado' : '' ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($fijos !== []): ?>
        <section class="card" id="fijos">
            <h2>Gastos que se repiten</h2>
            <ul class="gr-fijos">
                <?php foreach ($fijos as $f): ?>
                    <li><span><b><?= e($f['concepto']) ?></b><?= $f['a_quien'] !== '' ? ' · ' . e($f['a_quien']) : '' ?>
                        <span class="small muted"><?= e($m0($f['importe'])) ?><?= $f['ultimo'] ? ' · último ' . e(fecha($f['ultimo'])) : '' ?></span></span>
                        <form method="post" action="<?= e(url('/compras/gasto/dejar')) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                            <button class="btn btn-ghost btn-sm" type="submit">Dejar de repetir</button></form></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</aside>
</div>

<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/cliente-picker.js')) ?>" defer></script>
<script src="<?= e(asset('assets/gasto-rapido.js')) ?>" defer></script>
