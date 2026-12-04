<?php
/**
 * «Crédito personal en cuotas» dentro de «Cómo se paga» (forma de pago 3). Lo incluye views/comprobantes/_pago.php.
 * Espera $formId, $pagoCargado, $errores, $formas, $c (cbte armado) y $planesCredito (planes activos).
 * El cálculo que se ve es una vista previa (/creditos/simular); el servidor vuelve a calcular y validar todo al emitir.
 */
$cq = (array) ($pagoCargado['cuotas'] ?? []);
$cv = static fn (string $k): string => (string) ($cq[$k] ?? '');
$garanteNombre = '';
if ($cv('garante') !== '' && ctype_digit($cv('garante'))) {
    $sit = (new \App\Modules\Creditos\CreditosService())->situacion((int) $cv('garante'));
    $garanteNombre = $sit['cliente']['razon_social'] ?? '';
}
$cli = $c['cliente'] ?? [];
?>
<div class="credito-pago" data-credito-pago hidden
     data-url="<?= e(url('/creditos/simular')) ?>" data-cr-contado="<?= e((string) $totalPago) ?>" data-cliente="<?= (int) ($cli['codigo'] ?? 0) ?>"
     data-iva="<?= e((string) ($c['iva_financiacion'] ?? 0)) ?>">
    <h3>Crédito personal en cuotas</h3>
    <div class="form-grid grid-campos">
        <label class="field"><span>Plan *</span>
            <select name="cuotas[plan]" form="<?= e($formId) ?>" data-cr-plan>
                <option value="">Elegí el plan…</option>
                <?php foreach ($planesCredito as $p): ?>
                    <option value="<?= (int) $p['id'] ?>" data-metodo="<?= e($p['metodo']) ?>" <?= $cv('plan') === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['nombre']) ?></option>
                <?php endforeach; ?>
            </select></label>
        <label class="field"><span>Anticipo</span>
            <input name="cuotas[anticipo]" form="<?= e($formId) ?>" value="<?= e($cv('anticipo')) ?>" data-decimales="2" inputmode="decimal" placeholder="0,00" data-cr-anticipo autocomplete="off"></label>
        <label class="field"><span>Anticipo con</span>
            <select name="cuotas[anticipo_fpago]" form="<?= e($formId) ?>">
                <?php $primera = true; foreach ($formas as $f): if ((int) $f['tipo'] === 6) { continue; } ?>
                    <option value="<?= e($f['codigo']) ?>" <?= $cv('anticipo_fpago') === (string) $f['codigo'] || ($cv('anticipo_fpago') === '' && $primera && (int) $f['tipo'] === 1) ? 'selected' : '' ?>><?= e($f['descripcion']) ?></option>
                <?php if ((int) $f['tipo'] === 1) { $primera = false; } endforeach; ?>
            </select></label>
        <label class="field"><span>Primer vencimiento</span>
            <input name="cuotas[primer_vto]" form="<?= e($formId) ?>" value="<?= e($cv('primer_vto')) ?>" placeholder="Según el plan" data-fecha inputmode="numeric" data-cr-primer autocomplete="off"></label>
        <label class="field" data-cr-manual hidden><span>Valor de la cuota *</span>
            <input name="cuotas[valor_cuota]" form="<?= e($formId) ?>" value="<?= e($cv('valor_cuota')) ?>" data-decimales="2" inputmode="decimal" data-cr-valor autocomplete="off"></label>
        <div class="field has-picker" data-picker data-url="<?= e(url('/creditos/buscar-cliente')) ?>" data-cr-garante-picker>
            <label for="cr-garante"><span>Garante <small class="muted" data-cr-garante-pide></small></span></label>
            <div class="campo-con-boton">
                <input id="cr-garante" type="search" autocomplete="off" placeholder="Buscar garante (nombre, código o CUIT)" value="<?= e($garanteNombre) ?>" data-cliente-q>
                <?= icono_lista('data-lista-clientes', 'clientes') ?>
                <ul class="picker-lista" data-cliente-lista hidden></ul>
            </div>
            <input type="hidden" name="cuotas[garante]" form="<?= e($formId) ?>" value="<?= e($cv('garante')) ?>" data-cliente data-cr-garante>
        </div>
    </div>
    <div class="credito-previa" data-cr-previa aria-live="polite"></div>
    <?php if (puede('creditos.exceder')): ?>
        <label class="check" data-cr-excede hidden><input type="checkbox" name="cuotas[excede_ok]" form="<?= e($formId) ?>" value="1" <?= $cv('excede_ok') === '1' ? 'checked' : '' ?>> <b>Autorizo pasar el límite de crédito del cliente</b></label>
    <?php endif; ?>
    <p class="small muted">Los intereses se suman a la venta como un renglón de financiación. Al emitir se graban las cuotas en la cuenta corriente del cliente; cada una se cobra con un recibo.</p>
</div>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/cliente-picker.js')) ?>" defer></script>
<script src="<?= e(asset('assets/creditos-pago.js')) ?>" defer></script>
