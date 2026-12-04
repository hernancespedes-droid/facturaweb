<?php
/**
 * @var array<string,mixed> $k @var array<string,mixed> $lim @var array<string,mixed> $datos @var array<string,string> $errores
 * @var array<int,array<string,mixed>> $creditos @var ?array $situacion
 */
use App\Modules\Creditos\CreditoCalculo;
use App\Modules\Creditos\CreditosConfig;

$err = static fn (string $c) => isset($errores[$c]) ? '<span class="field-error">' . e($errores[$c]) . '</span>' : '';
$editar = puede('creditos.configurar');
$metodo = (string) $lim['metodo'];
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales · Límites</p><h1><?= e($k['razon_social']) ?> <small class="muted">(<?= (int) $k['codigo'] ?>)</small></h1>
        <p class="muted small">Método: <?= e(CreditosConfig::CAMPOS['limite_metodo'][3][$metodo] ?? $metodo) ?> · consume <?= $lim['consume'] === 'total' ? 'el total de las cuotas que faltan' : 'el capital que falta pagar' ?>.</p></div>
    <div class="acciones">
        <?php if (puede('ctacte.ver')): ?><a class="btn btn-ghost" href="<?= e(url('/cuenta-corriente/cliente/' . (int) $k['codigo'])) ?>">Cuenta corriente</a><?php endif; ?>
        <a class="btn btn-ghost" href="<?= e(url('/creditos/simulador?cliente=' . (int) $k['codigo'])) ?>">Simular</a>
        <a class="btn btn-ghost" href="<?= e(url('/creditos/limites')) ?>">Volver</a>
    </div>
</div>

<section class="card resumen-fila">
    <?php if ($lim['fijo'] !== null): ?>
        <div><span class="muted small">Límite<?= $lim['propio'] ? '' : ' (por omisión)' ?></span><b><?= e(plata_dec($lim['fijo'])) ?></b></div>
        <div><span class="muted small">Usado</span><b><?= e(plata_dec($lim['usado'])) ?></b></div>
        <div><span class="muted small">Disponible</span><b><?= e(plata_dec(max(0, (float) $lim['disponible']))) ?></b></div>
    <?php endif; ?>
    <?php if (in_array($metodo, ['cuota', 'ambos'], true)): ?>
        <div><span class="muted small">Cuota máxima por mes</span><b><?= $lim['cuota_max'] !== null ? e(plata_dec($lim['cuota_max'])) : 'Falta el ingreso' ?></b></div>
        <div><span class="muted small">Ya paga por mes</span><b><?= e(plata_dec($lim['cuotas_mes'])) ?></b></div>
    <?php endif; ?>
    <div><span class="muted small">Créditos abiertos</span><b><?= (int) $lim['abiertos'] ?><?= $lim['max_abiertos'] > 0 ? ' de ' . (int) $lim['max_abiertos'] : '' ?></b></div>
</section>

<form method="post" action="<?= e(url('/creditos/limites/' . (int) $k['codigo'])) ?>" class="card form-grid grid-campos"><?= csrf_field() ?>
    <label class="field"><span>Límite de crédito</span><input name="limite_creditos" value="<?= e((string) ($datos['limite_creditos'] ?? '')) ?>" data-decimales="2" inputmode="decimal" placeholder="Por omisión"<?= $editar ? '' : ' disabled' ?>><?= $err('limite_creditos') ?>
        <small class="muted">Vacío = el límite por omisión de la configuración (<?= e(plata_dec(CreditosConfig::numero('limite_omision'))) ?>).</small></label>
    <label class="field"><span>Ingreso mensual</span><input name="ingreso_mensual" value="<?= e((string) ($datos['ingreso_mensual'] ?? '')) ?>" data-decimales="2" inputmode="decimal"<?= $editar ? '' : ' disabled' ?>><?= $err('ingreso_mensual') ?>
        <small class="muted">Para la capacidad de cuota: las cuotas no pueden pasar del <?= e(numero(CreditosConfig::numero('cuota_ingreso'))) ?> % del ingreso.</small></label>
    <?php if ($editar): ?><div class="acciones"><button class="btn" type="submit">Guardar</button></div><?php endif; ?>
</form>

<?php if ($situacion !== null && $situacion['garantias'] > 0): ?>
    <p class="alerta alerta-info">Es garante de <?= (int) $situacion['garantias'] ?> crédito(s) vigente(s) que deben <?= e(plata_dec($situacion['garantizado'])) ?>.</p>
<?php endif; ?>

<h2>Créditos</h2>
<?php if ($creditos === []): ?>
    <p class="muted vacio">Todavía no tiene créditos.</p>
<?php else: ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>N.º</th><th>Fecha</th><th>Plan</th><th class="num">Total</th><th class="num">Saldo</th><th class="num">Vencido</th></tr></thead>
        <tbody><?php foreach ($creditos as $r): ?>
            <tr><td data-label="N.º"><a href="<?= e(url('/creditos/' . (int) $r['id'])) ?>"><b><?= (int) $r['id'] ?></b></a></td>
                <td data-label="Fecha"><?= e(fecha($r['fecha'])) ?></td>
                <td data-label="Plan"><?= (int) $r['cuotas'] ?> <?= e(CreditoCalculo::textoFrecuencia((string) $r['frecuencia'])) ?> de <?= e(plata_dec($r['valor_cuota'])) ?></td>
                <td data-label="Total" class="num nw"><?= e(plata_dec($r['total'])) ?></td>
                <td data-label="Saldo" class="num nw"><?= (float) $r['saldo'] <= 0.004 ? '<span class="badge badge-ok">Cancelado</span>' : e(plata_dec($r['saldo'])) ?></td>
                <td data-label="Vencido" class="num nw"><?= (float) $r['vencido'] > 0.004 ? '<span class="badge badge-off">' . e(plata_dec($r['vencido'])) . '</span>' : '' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
<?php endif; ?>
