<?php
/** @var array<int,array<string,mixed>> $planes */
use App\Modules\Creditos\CreditoCalculo;
use App\Modules\Creditos\CreditosService;

$detalle = static function (array $p): string {
    return match ((string) $p['metodo']) {
        'coeficiente' => 'Coeficiente ' . numero((float) $p['coeficiente'], 4),
        'directo' => CreditosService::pct((float) $p['tasa']) . ' por mes',
        'frances' => 'TNA ' . CreditosService::pct((float) $p['tasa']),
        default => 'Cuota a mano',
    };
};
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales</p><h1>Planes de cuotas</h1>
        <p class="muted small">Los planes que se ofrecen al cobrar en cuotas. Cada plan elige su método de cálculo; el simulador los compara.</p></div>
    <div class="acciones"><a class="btn" href="<?= e(url('/creditos/planes/nuevo')) ?>">+ Nuevo plan</a>
        <a class="btn btn-ghost" href="<?= e(url('/creditos/simulador')) ?>">Simulador</a></div>
</div>
<?php if ($planes === []): ?>
    <p class="muted vacio">Todavía no hay planes. Cargá el primero (por ejemplo «10 cuotas mensuales», coeficiente 2).</p>
<?php else: ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>Plan</th><th>Cuotas</th><th>Cálculo</th><th class="num">Anticipo mín.</th><th>Montos</th><th>Garante</th><th>Estado</th></tr></thead>
        <tbody>
        <?php foreach ($planes as $p): ?>
            <tr<?= (int) $p['activo'] === 1 ? '' : ' class="muted"' ?>>
                <td data-label="Plan"><a href="<?= e(url('/creditos/planes/' . (int) $p['id'])) ?>"><b><?= e($p['nombre']) ?></b></a></td>
                <td data-label="Cuotas" class="nw"><?= (int) $p['cuotas'] ?> <?= e(CreditoCalculo::textoFrecuencia((string) $p['frecuencia'])) ?></td>
                <td data-label="Cálculo"><?= e(CreditoCalculo::METODOS[$p['metodo']] ?? $p['metodo']) ?><br><small class="muted"><?= e($detalle($p)) ?></small></td>
                <td data-label="Anticipo mín." class="num"><?= (float) $p['anticipo_minimo'] > 0 ? e(CreditosService::pct((float) $p['anticipo_minimo'])) : '' ?></td>
                <td data-label="Montos" class="nw"><?= $p['monto_minimo'] !== null ? 'desde ' . e(plata_dec($p['monto_minimo'])) . ' ' : '' ?><?= $p['monto_maximo'] !== null ? 'hasta ' . e(plata_dec($p['monto_maximo'])) : '' ?></td>
                <td data-label="Garante"><?= (int) $p['exige_garante'] === 1 ? 'Sí' . ($p['garante_desde'] !== null ? ' desde ' . e(plata_dec($p['garante_desde'])) : '') : '' ?></td>
                <td data-label="Estado"><?= (int) $p['activo'] === 1 ? '<span class="badge badge-ok">Activo</span>' : '<span class="badge">Inactivo</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
