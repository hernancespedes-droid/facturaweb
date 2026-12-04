<?php
/**
 * @var array<string,string> $f @var float $monto @var float $anticipo @var ?array $cliente @var ?array $lim
 * @var array<int,array{plan:array,calc:array,obs:string[]}> $planes @var ?array $detalle
 */
use App\Modules\Creditos\CreditoCalculo;
use App\Modules\Creditos\CreditosService;

$base = array_intersect_key($f, array_flip(['monto', 'anticipo', 'cliente', 'iva']));
$pct = static fn ($v) => $v === null ? '—' : CreditosService::pct((float) $v);
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales</p><h1>Simulador de cuotas</h1>
        <p class="muted small">Cuánto queda la cuota en cada plan para un precio de contado. Con el cliente, avisa si se pasa de su límite.</p></div>
    <div class="acciones"><?php if (puede('comprobantes.emitir') && puede('creditos.otorgar')): ?><a class="btn" href="<?= e(url('/comprobantes/nuevo?tipo=PR')) ?>">+ Vender en cuotas</a><?php endif; ?></div>
</div>
<form method="get" action="<?= e(url('/creditos/simulador')) ?>" class="card form-grid grid-campos">
    <label class="field"><span>Precio de contado *</span><input name="monto" value="<?= e($f['monto'] ?? '') ?>" data-decimales="2" inputmode="decimal" required autofocus></label>
    <label class="field"><span>Anticipo</span><input name="anticipo" value="<?= e($f['anticipo'] ?? '') ?>" data-decimales="2" inputmode="decimal"></label>
    <label class="field"><span>IVA del interés</span><select name="iva">
        <?php foreach (['' => 'No lleva (C, interno o exento)', '21' => '21 %', '10.5' => '10,5 %'] as $k => $t): ?><option value="<?= e($k) ?>" <?= ($f['iva'] ?? '') === (string) $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
    </select></label>
    <div class="field has-picker" data-picker data-url="<?= e(url('/creditos/buscar-cliente')) ?>">
        <label for="sim-cliente"><span>Cliente (opcional)</span></label>
        <div class="campo-con-boton">
            <input id="sim-cliente" type="search" autocomplete="off" placeholder="Nombre, código o CUIT" value="<?= e($cliente['razon_social'] ?? '') ?>" data-cliente-q>
            <?= icono_lista('data-lista-clientes', 'clientes') ?>
            <ul class="picker-lista" data-cliente-lista hidden></ul>
        </div>
        <input type="hidden" name="cliente" value="<?= e((string) ($cliente['codigo'] ?? '')) ?>" data-cliente>
    </div>
    <div class="acciones"><button class="btn" type="submit">Calcular</button></div>
</form>

<?php if ($cliente !== null && $lim !== null): ?>
    <section class="card resumen-fila">
        <div><span class="muted small">Cliente</span><b><?= e($cliente['razon_social']) ?></b></div>
        <?php if ($lim['fijo'] !== null): ?>
            <div><span class="muted small">Límite</span><b><?= e(plata_dec($lim['fijo'])) ?></b></div>
            <div><span class="muted small">Usado</span><b><?= e(plata_dec($lim['usado'])) ?></b></div>
            <div><span class="muted small">Disponible</span><b><?= e(plata_dec(max(0, (float) $lim['disponible']))) ?></b></div>
        <?php endif; ?>
        <?php if ($lim['cuota_max'] !== null): ?>
            <div><span class="muted small">Cuota máxima por mes</span><b><?= e(plata_dec($lim['cuota_max'])) ?></b></div>
            <div><span class="muted small">Ya paga por mes</span><b><?= e(plata_dec($lim['cuotas_mes'])) ?></b></div>
        <?php endif; ?>
        <div><a href="<?= e(url('/creditos/limites/' . (int) $cliente['codigo'])) ?>">Ver límite</a></div>
    </section>
<?php endif; ?>

<?php if ($monto > 0): ?>
    <?php if ($planes === []): ?>
        <p class="muted vacio">No hay planes activos. <?php if (puede('creditos.configurar')): ?><a href="<?= e(url('/creditos/planes/nuevo')) ?>">Cargá uno</a>.<?php endif; ?></p>
    <?php else: ?>
        <h2>A financiar <?= e(plata_dec($monto - $anticipo)) ?></h2>
        <div class="table-wrap"><table class="table table-cards">
            <thead><tr><th>Plan</th><th class="num">Cuota</th><th class="num">Total financiado</th><th class="num">Intereses</th><th class="num">TNA</th><th class="num">TEA</th><th class="num">CFT</th><th>Observaciones</th></tr></thead>
            <tbody>
            <?php foreach ($planes as $x): $p = $x['plan']; $c = $x['calc']; ?>
                <tr>
                    <td data-label="Plan"><a href="<?= e(url('/creditos/simulador') . '?' . http_build_query($base + ['plan' => (int) $p['id']])) ?>"><b><?= e($p['nombre']) ?></b></a></td>
                    <?php if ($c['ok']): ?>
                        <td data-label="Cuota" class="num nw"><b><?= (int) $p['cuotas'] ?> × <?= e(plata_dec($c['valor_cuota'])) ?></b></td>
                        <td data-label="Total financiado" class="num nw"><?= e(plata_dec($c['total'])) ?></td>
                        <td data-label="Intereses" class="num nw"><?= e(plata_dec($c['interes'])) ?></td>
                        <td data-label="TNA" class="num nw"><?= e($pct($c['tna'])) ?></td>
                        <td data-label="TEA" class="num nw"><?= e($pct($c['tea'])) ?></td>
                        <td data-label="CFT" class="num nw"><b><?= e($pct($c['cft'])) ?></b></td>
                    <?php else: ?>
                        <td colspan="6" data-label="Cálculo"><span class="field-error"><?= e((string) $c['error']) ?></span></td>
                    <?php endif; ?>
                    <td data-label="Observaciones"><?php foreach ($x['obs'] as $o): ?><span class="badge badge-warn"><?= e($o) ?></span> <?php endforeach; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="small muted">Los vencimientos se cuentan desde hoy. Elegí un plan para ver el detalle de cada cuota.</p>
    <?php endif; ?>
<?php endif; ?>

<?php if ($detalle !== null): $p = $detalle['plan']; $c = $detalle['calc']; ?>
    <section class="card">
        <h2><?= e($p['nombre']) ?>: <?= (int) $p['cuotas'] ?> cuotas <?= e(CreditoCalculo::textoFrecuencia((string) $p['frecuencia'])) ?> de <?= e(plata_dec($c['valor_cuota'])) ?></h2>
        <div class="table-wrap"><table class="table table-cards">
            <thead><tr><th>Cuota</th><th>Vencimiento</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">Cuota</th></tr></thead>
            <tbody><?php foreach ($c['cuotas'] as $q): ?>
                <tr><td data-label="Cuota"><?= (int) $q['numero'] ?></td><td data-label="Vencimiento"><?= e(fecha($q['vencimiento'])) ?></td>
                    <td data-label="Capital" class="num nw"><?= e(plata_dec($q['capital'])) ?></td><td data-label="Interés" class="num nw"><?= e(plata_dec($q['interes'])) ?></td>
                    <td data-label="Cuota" class="num nw"><?= e(plata_dec($q['total'])) ?></td></tr>
            <?php endforeach; ?></tbody>
            <tfoot><tr><th colspan="2">Totales</th><th class="num nw"><?= e(plata_dec($c['capital'])) ?></th><th class="num nw"><?= e(plata_dec($c['interes'])) ?></th><th class="num nw"><?= e(plata_dec($c['total'])) ?></th></tr></tfoot>
        </table></div>
    </section>
<?php endif; ?>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/cliente-picker.js')) ?>" defer></script>
