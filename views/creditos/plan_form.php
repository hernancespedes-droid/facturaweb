<?php
/** @var array<string,mixed> $datos @var array<string,string> $errores @var ?int $id */
use App\Modules\Creditos\CreditoCalculo;

$d = $datos;
$v = static fn (string $k) => e((string) ($d[$k] ?? ''));
$err = static fn (string $k) => isset($errores[$k]) ? '<span class="field-error">' . e($errores[$k]) . '</span>' : '';
$accion = $id === null ? url('/creditos/planes') : url('/creditos/planes/' . $id);
$metodo = (string) ($d['metodo'] ?? 'coeficiente');
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales · Planes</p><h1><?= $id === null ? 'Nuevo plan de cuotas' : e((string) ($d['nombre'] ?? 'Plan')) ?></h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/creditos/planes')) ?>">Volver</a></div>
</div>
<form method="post" action="<?= e($accion) ?>" class="card form-grid grid-campos" data-plan-form><?= csrf_field() ?>
    <label class="field"><span>Nombre *</span><input name="nombre" value="<?= $v('nombre') ?>" maxlength="60" required placeholder="10 cuotas mensuales"<?= $id === null ? ' autofocus' : '' ?>><?= $err('nombre') ?></label>
    <label class="field"><span>Frecuencia *</span><select name="frecuencia">
        <?php foreach (CreditoCalculo::FRECUENCIAS as $k => $f): ?><option value="<?= e($k) ?>" <?= ($d['frecuencia'] ?? '') === $k ? 'selected' : '' ?>><?= e(ucfirst($f[0])) ?></option><?php endforeach; ?>
    </select><?= $err('frecuencia') ?></label>
    <label class="field"><span>Cantidad de cuotas *</span><input name="cuotas" value="<?= $v('cuotas') ?>" inputmode="numeric" maxlength="3" required><?= $err('cuotas') ?></label>
    <label class="field"><span>Método de cálculo *</span><select name="metodo" data-plan-metodo>
        <?php foreach (CreditoCalculo::METODOS as $k => $t): ?><option value="<?= e($k) ?>" <?= $metodo === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
    </select><?= $err('metodo') ?></label>
    <label class="field" data-plan-para="coeficiente"><span>Coeficiente</span><input name="coeficiente" value="<?= $v('coeficiente') ?>" data-decimales="4" inputmode="decimal" placeholder="2,0000"><?= $err('coeficiente') ?>
        <small class="muted">Total = precio financiado × coeficiente.</small></label>
    <label class="field" data-plan-para="directo frances"><span data-plan-tasa><?= $metodo === 'directo' ? 'Tasa mensual (%)' : 'TNA (%)' ?></span><input name="tasa" value="<?= $v('tasa') ?>" data-decimales="4" inputmode="decimal"><?= $err('tasa') ?></label>
    <label class="field"><span>Anticipo mínimo (% del precio)</span><input name="anticipo_minimo" value="<?= $v('anticipo_minimo') ?>" data-decimales="2" inputmode="decimal"><?= $err('anticipo_minimo') ?></label>
    <label class="field"><span>Monto mínimo a financiar</span><input name="monto_minimo" value="<?= $v('monto_minimo') ?>" data-decimales="2" inputmode="decimal"><?= $err('monto_minimo') ?></label>
    <label class="field"><span>Monto máximo a financiar</span><input name="monto_maximo" value="<?= $v('monto_maximo') ?>" data-decimales="2" inputmode="decimal"><?= $err('monto_maximo') ?></label>
    <label class="check"><input type="checkbox" name="exige_garante" value="1" <?= !empty($d['exige_garante']) ? 'checked' : '' ?>> Pide garante</label>
    <label class="field"><span>Garante desde (monto financiado)</span><input name="garante_desde" value="<?= $v('garante_desde') ?>" data-decimales="2" inputmode="decimal" placeholder="Siempre"><?= $err('garante_desde') ?></label>
    <label class="field"><span>Orden</span><input name="orden" value="<?= $v('orden') ?>" inputmode="numeric" maxlength="4"></label>
    <input type="hidden" name="activo" value="0">
    <label class="check"><input type="checkbox" name="activo" value="1" <?= !array_key_exists('activo', $d) || !empty($d['activo']) ? 'checked' : '' ?>> Activo (se ofrece al cobrar)</label>
    <p class="small muted" style="grid-column:1/-1">Coeficiente: el más usado en comercios (2 = el doble del precio de contado). Interés directo: un % por mes sobre lo financiado.
        Francés: cuota fija con la TNA. A mano: el valor de la cuota se pacta en cada venta (permiso «Cuota a mano») y el sistema calcula la tasa.</p>
    <div class="acciones"><button class="btn" type="submit">Guardar</button></div>
</form>
<script>
(function () {
    var f = document.querySelector('[data-plan-form]'); if (!f) return;
    var sel = f.querySelector('[data-plan-metodo]');
    function ver() {
        f.querySelectorAll('[data-plan-para]').forEach(function (el) { el.hidden = el.getAttribute('data-plan-para').split(' ').indexOf(sel.value) < 0; });
        f.querySelector('[data-plan-tasa]').textContent = sel.value === 'directo' ? 'Tasa mensual (%)' : 'TNA (%)';
    }
    sel.addEventListener('change', ver); ver();
})();
</script>
