<?php
/**
 * Conciliar el banco → elegir las columnas del Excel/CSV cuando los títulos no se reconocieron (D-201). Se recuerdan en la cuenta.
 * @var array{cuenta:int,nombre:string,filas:array<int,string[]>,error:?string} $p
 */
use App\Modules\Importacion\Lector;

$ancho = $p['filas'] !== [] ? max(array_map('count', $p['filas'])) : 0;
$opciones = static function (string $name, bool $vacia = true) use ($ancho): string {
    $h = '<select name="' . e($name) . '">' . ($vacia ? '<option value="">—</option>' : '');
    for ($i = 0; $i < $ancho; $i++) {
        $h .= '<option value="' . $i . '">Columna ' . e(Lector::letra($i)) . '</option>';
    }
    return $h . '</select>';
};
?>
<div class="page-head">
    <div><p class="eyebrow">Conciliar el banco</p><h1>¿Qué hay en cada columna?</h1>
        <p class="muted small"><?= e($p['nombre']) ?>: no reconocí los títulos de este extracto. Elegí las columnas una vez y la próxima vez lo leo solo.</p></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/conciliacion')) ?>">Volver</a></div>
</div>
<?php if (!empty($p['error'])): ?><div class="alerta alerta-error"><?= e((string) $p['error']) ?></div><?php endif; ?>
<form method="post" action="<?= e(url('/conciliacion/columnas')) ?>" class="card form-grid" id="form-columnas"><?= csrf_field() ?>
    <label class="field"><span>Fila de los títulos</span><input name="fila" value="1" inputmode="numeric" size="3"></label>
    <label class="field"><span>Fecha</span><?= $opciones('fecha') ?></label>
    <label class="field"><span>Descripción</span><?= $opciones('descripcion[]') ?></label>
    <label class="field"><span>Descripción adicional</span><?= $opciones('descripcion[]') ?></label>
    <label class="field"><span>Referencia o comprobante</span><?= $opciones('referencia') ?></label>
    <label class="field"><span>Débito (sale)</span><?= $opciones('debito') ?></label>
    <label class="field"><span>Crédito (entra)</span><?= $opciones('credito') ?></label>
    <label class="field"><span>Importe con signo (si no hay débito y crédito)</span><?= $opciones('importe') ?></label>
    <label class="field"><span>Saldo</span><?= $opciones('saldo') ?></label>
    <div class="acciones field-ancho"><button class="btn" type="submit">Leer con estas columnas</button></div>
</form>
<h2>Así empieza el archivo</h2>
<div class="table-wrap"><table class="table" data-grilla="no">
    <thead><tr><th>Fila</th><?php for ($i = 0; $i < $ancho; $i++): ?><th><?= e(Lector::letra($i)) ?></th><?php endfor; ?></tr></thead>
    <tbody><?php foreach ($p['filas'] as $n => $f): ?><tr><td class="muted"><?= $n + 1 ?></td><?php for ($i = 0; $i < $ancho; $i++): ?><td><?= e((string) ($f[$i] ?? '')) ?></td><?php endfor; ?></tr><?php endforeach; ?></tbody>
</table></div>
