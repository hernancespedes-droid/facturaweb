<?php
/**
 * Caja → Conciliar el banco (0.81.0, D-200…D-206): cuentas, subir el extracto y los extractos subidos.
 * @var array<int,array<string,mixed>> $cuentas @var array<int,array<string,mixed>> $extractos @var array<int,array<string,mixed>> $formas
 * @var string[] $formasOmision @var bool $conIa @var ?array $editar @var bool $puede @var array<string,string> $errores @var ?array $datos
 */
$activas = array_values(array_filter($cuentas, static fn ($c) => (int) $c['activa'] === 1));
$formaNombre = array_column($formas, 'descripcion', 'codigo');
$form = $datos ?? $editar ?? ['id' => 0, 'nombre' => '', 'banco' => '', 'numero' => '', 'activa' => 1, 'formas_lista' => $formasOmision];
$formaElegida = isset($datos) ? (array) ($datos['formas'] ?? []) : (array) ($form['formas_lista'] ?? []);
$abrirCuenta = $editar !== null || $errores !== [] || $cuentas === [];
?>
<div class="page-head">
    <div><p class="eyebrow">Caja</p><h1>Conciliar el banco</h1>
        <p class="muted small">Subí el extracto y el sistema te muestra con qué cobro, recibo o pago se corresponde cada renglón. Vos confirmás.</p></div>
</div>

<?php if ($puede && $activas !== []): ?>
<form method="post" action="<?= e(url('/conciliacion/subir')) ?>" enctype="multipart/form-data" class="card form-grid" id="form-extracto" data-enter="enviar"><?= csrf_field() ?>
    <h2 class="field-ancho">Subir el extracto</h2>
    <p class="small muted field-ancho">Bajalo del home banking en <b>Excel o CSV</b> (se lee al instante, sin costo)<?= $conIa ? ' o subí el <b>PDF</b> del resumen (lo lee la IA y descuenta lecturas de tu plan)' : '' ?>.
        Si subís dos extractos que se pisan, los renglones repetidos no se cargan dos veces.</p>
    <label class="field"><span>Cuenta</span><select name="cuenta" required><?php foreach ($activas as $c): ?>
        <option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Archivo</span><input type="file" name="extracto" required accept=".xlsx,.csv,.txt<?= $conIa ? ',.pdf,application/pdf' : '' ?>"></label>
    <div class="acciones field-ancho"><button class="btn" type="submit" data-leyendo="Leyendo el extracto…">Leer el extracto</button></div>
</form>
<?php endif; ?>

<?php if ($extractos !== []): ?>
<h2>Extractos</h2>
<div class="table-wrap"><table class="table table-cards" id="tabla-extractos">
    <thead><tr><th>Cuenta</th><th>Período</th><th>Archivo</th><th class="num">Renglones</th><th class="num">Falta conciliar</th><th class="num">Saldo final</th><th>Subido</th><th></th></tr></thead>
    <tbody><?php foreach ($extractos as $x): ?>
        <tr><td data-label="Cuenta"><?= e($x['cuenta']) ?></td>
            <td data-label="Período" class="nw"><?= e(fecha($x['desde'])) ?> al <?= e(fecha($x['hasta'])) ?></td>
            <td data-label="Archivo"><?= e($x['archivo']) ?><?= (int) $x['con_ia'] === 1 ? ' <span class="pill">leído con IA</span>' : '' ?></td>
            <td data-label="Renglones" class="num"><?= (int) $x['renglones'] ?></td>
            <td data-label="Falta conciliar" class="num"><?= (int) $x['pendientes'] > 0 ? '<span class="pill pill-warn">' . (int) $x['pendientes'] . '</span>' : '<span class="pill pill-ok">listo</span>' ?></td>
            <td data-label="Saldo final" class="num"><?= $x['saldo_final'] !== null ? e(plata_dec($x['saldo_final'])) : '' ?></td>
            <td data-label="Subido" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $x['creado_en']))) ?><?= $x['usuario'] ? '<br><small class="muted">' . e($x['usuario']) . '</small>' : '' ?></td>
            <td><a class="btn btn-sm" href="<?= e(url('/conciliacion/' . (int) $x['id'])) ?>"><?= (int) $x['pendientes'] > 0 && $puede ? 'Conciliar' : 'Ver' ?></a></td></tr>
    <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<h2>Cuentas del banco</h2>
<?php if ($cuentas !== []): ?>
<div class="table-wrap"><table class="table table-cards" id="tabla-cuentas">
    <thead><tr><th>Cuenta</th><th>Banco</th><th>Número / CBU</th><th>Lo que se acredita acá</th><th>Estado</th><?php if ($puede): ?><th></th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($cuentas as $c): ?>
        <tr><td data-label="Cuenta"><?= e($c['nombre']) ?></td><td data-label="Banco"><?= e($c['banco']) ?></td><td data-label="Número"><?= e($c['numero']) ?></td>
            <td data-label="Se acredita"><?= e(implode(', ', array_map(static fn ($f) => $formaNombre[$f] ?? $f, $c['formas_lista']))) ?: '<span class="muted">—</span>' ?>
                <br><small class="muted">+ cheques depositados y pagos a proveedores</small></td>
            <td data-label="Estado"><?= (int) $c['activa'] === 1 ? 'Activa' : '<span class="muted">Inactiva</span>' ?></td>
            <?php if ($puede): ?><td><a class="btn btn-sm btn-ghost" href="<?= e(url('/conciliacion?cuenta=' . (int) $c['id'])) ?>#cuenta">Modificar</a></td><?php endif; ?></tr>
    <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<?php if ($puede): ?>
<details class="card" id="cuenta" <?= $abrirCuenta ? 'open' : '' ?>>
    <summary><b><?= (int) ($form['id'] ?? 0) > 0 ? 'Modificar la cuenta' : ($cuentas === [] ? 'Empezá cargando tu cuenta del banco' : 'Agregar otra cuenta') ?></b></summary>
    <form method="post" action="<?= e(url('/conciliacion/cuentas')) ?>" class="form-grid" id="form-cuenta"><?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) ($form['id'] ?? 0) ?>">
        <label class="field <?= isset($errores['nombre']) ? 'has-error' : '' ?>"><span>Nombre</span>
            <input name="nombre" value="<?= e((string) ($form['nombre'] ?? '')) ?>" maxlength="80" placeholder="Ej.: Galicia cuenta corriente" required>
            <?php if (isset($errores['nombre'])): ?><small class="field-error"><?= e($errores['nombre']) ?></small><?php endif; ?></label>
        <label class="field"><span>Banco</span><input name="banco" value="<?= e((string) ($form['banco'] ?? '')) ?>" maxlength="60"></label>
        <label class="field"><span>Número, CBU o alias</span><input name="numero" value="<?= e((string) ($form['numero'] ?? '')) ?>" maxlength="40"></label>
        <label class="field"><span>Estado</span><select name="activa"><option value="1">Activa</option><option value="0" <?= (string) ($form['activa'] ?? '1') === '0' ? 'selected' : '' ?>>Inactiva</option></select></label>
        <fieldset class="field-ancho"><legend class="small">¿Qué formas de pago se acreditan en esta cuenta?</legend>
            <div class="chips"><?php foreach ($formas as $f): ?>
                <label class="chip-check"><input type="checkbox" name="formas[]" value="<?= e($f['codigo']) ?>" <?= in_array($f['codigo'], $formaElegida, true) ? 'checked' : '' ?>> <?= e($f['descripcion']) ?></label>
            <?php endforeach; ?></div>
            <small class="muted">Los cobros con esas formas (ventas y recibos) se buscan en el extracto. Los cheques depositados y los pagos a proveedores por transferencia se buscan siempre.</small>
        </fieldset>
        <div class="acciones field-ancho"><button class="btn" type="submit">Guardar la cuenta</button></div>
    </form>
</details>
<?php endif; ?>
