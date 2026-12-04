<?php
/** @var array<string,string> $valores @var array<string,string> $errores */
use App\Modules\Creditos\CreditosConfig;

$grupos = [
    'Cálculo de las cuotas' => ['reparto', 'redondeo', 'domingo_lunes', 'texto_financiacion'],
    'Límite de crédito' => ['limite_metodo', 'limite_omision', 'cuota_ingreso', 'limite_consume', 'max_abiertos'],
    'Garantes' => ['tope_garantias'],
    'Facturación de los intereses' => ['facturacion_intereses'],
    'Contrato y BCRA' => ['bcra_inscripto', 'bcra_numero', 'jurisdiccion', 'clausula'],
];
$campo = static function (string $c) use ($valores, $errores): string {
    [, $desc, $tipo, $opciones] = CreditosConfig::CAMPOS[$c];
    $v = (string) ($valores[$c] ?? '');
    $err = isset($errores[$c]) ? '<span class="field-error">' . e($errores[$c]) . '</span>' : '';
    if ($tipo === 'si_no') {
        return '<input type="hidden" name="' . e($c) . '" value="0"><label class="check"><input type="checkbox" name="' . e($c) . '" value="1"' . ($v === '1' ? ' checked' : '') . '> ' . e($desc) . '</label>' . $err;
    }
    $h = '<label class="field"><span>' . e($desc) . '</span>';
    if ($tipo === 'opcion') {
        $h .= '<select name="' . e($c) . '">';
        foreach ($opciones as $k => $t) {
            $h .= '<option value="' . e((string) $k) . '"' . ((string) $k === $v ? ' selected' : '') . '>' . e($t) . '</option>';
        }
        $h .= '</select>';
    } elseif ($tipo === 'importe' || $tipo === 'porcentaje') {
        $mostrar = $v !== '' && is_numeric($v) ? numero((float) $v) : $v;
        $h .= '<input name="' . e($c) . '" value="' . e($mostrar) . '" data-decimales="2" inputmode="decimal">';
    } elseif ($tipo === 'entero') {
        $h .= '<input name="' . e($c) . '" value="' . e($v) . '" inputmode="numeric" maxlength="4">';
    } else {
        $h .= '<input name="' . e($c) . '" value="' . e($v) . '" maxlength="255">';
    }
    return $h . $err . '</label>';
};
?>
<div class="page-head">
    <div><p class="eyebrow">Créditos personales</p><h1>Configuración de créditos</h1>
        <p class="muted small">Cómo calcula este comercio las cuotas y el límite de sus clientes. Los planes se cargan en <a href="<?= e(url('/creditos/planes')) ?>">Planes de cuotas</a>.</p></div>
</div>
<?php if ($errores !== []): ?><div class="alerta alerta-error">Revisá los campos marcados.</div><?php endif; ?>
<form method="post" action="<?= e(url('/creditos/configuracion')) ?>"><?= csrf_field() ?>
    <?php foreach ($grupos as $titulo => $campos): ?>
        <section class="card">
            <h2><?= e($titulo) ?></h2>
            <div class="form-grid grid-campos"><?php foreach ($campos as $c): ?><?= $campo($c) ?><?php endforeach; ?></div>
            <?php if ($titulo === 'Facturación de los intereses'): ?>
                <p class="small muted">Los intereses van en la factura de la venta como un renglón más (con su IVA): es lo más usado y el IVA se paga al vender. Facturarlos con cada cuota llega en la próxima entrega.</p>
            <?php elseif ($titulo === 'Contrato y BCRA'): ?>
                <p class="small muted">El contrato informa precio de contado, anticipo, monto financiado, cuotas, TNA, TEA y CFT (art. 36 de la Ley 24.240). Si el comercio está inscripto en el BCRA como proveedor no financiero de crédito, el número sale en el contrato.</p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <div class="acciones"><button class="btn" type="submit">Guardar</button></div>
</form>
