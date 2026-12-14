<?php
/**
 * Asignar un cobro de Mercado Pago a mano: elegir el cliente y qué facturas cancela.
 * @var array<string,mixed> $x el ingreso @var array<string,mixed> $p la propuesta @var ?array $ia la de la IA @var ?array $cli @var array<int,array<string,mixed>> $pend @var array<int,float> $plan @var float $saldo
 */
use App\Modules\MercadoPago\Asignador;
use App\Modules\MercadoPago\IngresosService;

$cerrado = in_array($x['asignacion'], ['A', 'I'], true) || $x['cobro_web'] !== null || $x['estado'] !== 'approved';
$coma = static fn ($v) => number_format((float) $v, 2, ',', '.');
?>
<div class="page-head"><div><p class="eyebrow"><a href="<?= e(url('/mercadopago/asignar')) ?>">Cobros de Mercado Pago sin asignar</a></p>
    <h1><?= e(plata_dec($x['monto'])) ?> de <?= e($x['pagador'] !== '' ? (string) $x['pagador'] : 'alguien sin nombre') ?></h1>
    <p class="muted small"><?= e(date('d/m/Y H:i', (int) strtotime((string) $x['fecha']))) ?> · <?= e(IngresosService::medio((string) $x['medio'])) ?><?= $x['pagador_doc'] !== '' ? ' · ' . e((string) $x['pagador_doc']) : '' ?>
        <?= $x['descripcion'] !== '' ? ' · «' . e((string) $x['descripcion']) . '»' : '' ?> · operación <?= e((string) $x['mp_pago_id']) ?><?= $x['modo'] === 'S' ? ' (simulada)' : '' ?></p></div>
    <div class="toolbar"><a class="btn btn-ghost" href="<?= e(url('/mercadopago/asignar')) ?>">Volver</a></div>
</div>
<?php if ($cerrado): ?>
    <p class="alerta">Este cobro ya no está en la bandeja (<?= $x['asignacion'] === 'A' ? 'ya está asignado' : ($x['asignacion'] === 'I' ? 'está marcado como que no es cobranza' : 'es una venta cobrada desde acá o se devolvió') ?>).</p>
<?php else: ?>
<?php if ($ia !== null): ?>
    <div class="mp-ia card" data-mp-ia><span class="mp-ia-sello">✨ IA</span>
        <?php if ($ia['cliente'] !== null): ?><a href="<?= e(url('/mercadopago/asignar/' . (int) $x['id'] . '?cliente=' . (int) $ia['cliente'])) ?>"><b><?= e($ia['nombre']) ?></b></a>
            · confianza <?= e(mb_strtolower(Asignador::NOMBRES[$ia['confianza']] ?? '')) ?><?php endif; ?>
        <br><span class="small muted"><?= e($ia['motivo']) ?></span></div>
<?php endif; ?>
<?php if ($p['candidatos'] !== []): ?>
    <p class="small">Propuestos:
    <?php foreach ($p['candidatos'] as $c): ?>
        <a class="chip" href="<?= e(url('/mercadopago/asignar/' . (int) $x['id'] . '?cliente=' . (int) $c['codigo'])) ?>" title="<?= e(implode(' · ', $c['motivos'])) ?>"><?= e($p['nombres'][$c['codigo']] ?? '') ?> (<?= (int) $c['puntos'] ?>)</a>
    <?php endforeach; ?></p>
<?php endif; ?>
<?php
$accion = '/mercadopago/asignar/' . (int) $x['id'];
$boton = 'Ver lo que debe';
$buscarUrl = '/mercadopago/asignar/buscar-cliente';
require dirname(__DIR__) . '/ctacte/_picker.php';
?>
<?php if ($cli !== null): ?>
<form method="post" action="<?= e(url('/mercadopago/asignar/' . (int) $x['id'] . '/confirmar')) ?>" class="card" data-mp-asignar-form data-monto="<?= e((string) $x['monto']) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="cliente" value="<?= (int) $cli['codigo'] ?>">
    <input type="hidden" name="modo" value="elegido">
    <input type="hidden" name="confianza" value="<?= $ia !== null && $ia['cliente'] === (int) $cli['codigo'] ? 'I' : ($p['cliente'] === (int) $cli['codigo'] ? e($p['confianza']) : '') ?>">
    <h2><?= e((string) $cli['razon_social']) ?></h2>
    <p class="small muted"><?= $saldo > 0 ? 'Debe ' . e(plata_dec($saldo)) : ($saldo < 0 ? 'Tiene ' . e(plata_dec(-$saldo)) . ' a favor' : 'No debe nada') ?>.
        <?= $p['cliente'] === (int) $cli['codigo'] && $p['motivos'] !== [] ? 'Por qué se propone: ' . e(implode(' · ', $p['motivos'])) . '.' : '' ?></p>
    <?php if ($pend === []): ?>
        <p class="muted">No tiene facturas con saldo: todo queda a cuenta (saldo a favor del cliente).</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>Comprobante</th><th>Fecha</th><th>Saldo</th><th>Cancelar</th></tr></thead>
        <tbody>
        <?php foreach ($pend as $f): $id = (int) $f['fe_clave']; ?>
            <tr>
                <td data-label="Comprobante"><?= e(\App\Modules\CuentaCorriente\CuentaCorrienteService::TIPOS[$f['tipo']] ?? (string) $f['tipo']) ?> <?= e((string) $f['letra']) ?> <?= e((string) $f['numero_visible']) ?></td>
                <td data-label="Fecha"><?= e(fecha((string) $f['fecha'])) ?></td>
                <td data-label="Saldo" class="num"><?= e($coma($f['saldo'])) ?></td>
                <td data-label="Cancelar"><input name="imputar[<?= $id ?>]" value="<?= isset($plan[$id]) ? e($coma($plan[$id])) : '' ?>" inputmode="decimal" data-decimales="2" data-mp-imputar data-saldo="<?= e((string) $f['saldo']) ?>" placeholder="0,00" aria-label="Importe a cancelar"></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <div class="kpis">
        <div class="kpi"><span>Entró</span><b><?= e(plata_dec($x['monto'])) ?></b></div>
        <div class="kpi"><span>Se cancela</span><b data-mp-cancela>—</b></div>
        <div class="kpi"><span>Queda a cuenta</span><b data-mp-a-cuenta>—</b></div>
    </div>
    <p class="field-error" data-mp-de-mas hidden>Lo que se cancela supera lo que entró.</p>
    <div class="acciones"><button class="btn" type="submit" data-mp-asignar-confirmar>Emitir el recibo</button></div>
</form>
<?php endif; ?>
<script src="<?= e(asset('assets/mp-asignar.js')) ?>" defer></script>
<?php endif; ?>
