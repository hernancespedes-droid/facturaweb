<?php
/**
 * Artículos → Lista de precios del proveedor → revisar (0.80.0, D-197…D-199). Cada renglón: lo leído, el artículo (buscador + lupa, el usuario elige),
 * costo actual y nuevo, variación y cómo queda la lista 1 si el artículo tiene precio automático.
 * @var array<string,mixed> $lote @var array{filas:array,cambian:int,saltos:int} $v @var ?string $error @var array<int,string> $errores @var string[] $proveedores
 */
use App\Modules\Articulos\ListaProveedor as L;

$op = $lote['opciones'];
$m = static fn (?float $n, int $d = 2): string => $n === null ? '—' : number_format($n, $d, ',', '.');
$pill = ['recordado' => 'pill-ok', 'codigo' => 'pill-ok', 'parecido' => 'pill-warn', 'dudoso' => 'pill-warn', 'ninguno' => 'pill-mal'];
$con = [];
$sin = [];
foreach ($v['filas'] as $i => $f) {
    if ($f['elegido'] !== '' || $f['candidatos'] !== [] || isset($errores[$i])) { $con[$i] = $f; } else { $sin[$i] = $f; }
}
$fila = static function (int $i, array $f) use ($m, $pill, $errores): void {
    $err = $errores[$i] ?? null;
    $var = $f['variacion'];
    $salto = $var !== null && abs($var) >= L::SALTO; ?>
    <tr data-lp-fila="<?= $i ?>" class="<?= $err ? 'has-error' : '' ?><?= $salto ? ' fila-alerta' : '' ?>" <?= $salto ? 'data-lp-salto' : '' ?>>
        <td data-label="Aplicar"><input type="checkbox" name="filas[<?= $i ?>][usar]" value="1" <?= $f['aplicar'] ? 'checked' : '' ?> aria-label="Aplicar este renglón" data-lp-usar></td>
        <td data-label="En la lista"><?php if ($f['codigo'] !== '' || $f['barras'] !== ''): ?><small class="muted"><?= e(trim($f['codigo'] . ' ' . $f['barras'])) ?></small><br><?php endif; ?><?= e((string) $f['descripcion']) ?>
            <br><b>$ <?= $m((float) $f['precio']) ?></b></td>
        <td data-label="Artículo">
            <input name="filas[<?= $i ?>][articulo]" value="<?= e((string) $f['elegido']) ?>" autocomplete="off" placeholder="Código, código de barras o descripción" aria-label="Artículo"
                data-buscador-url="<?= e(url('/articulos/actualizacion/buscar-articulo')) ?>" data-lp-articulo>
            <?php if ($f['art'] !== null): ?><small class="muted" data-buscador-etiqueta><?= e((string) $f['art']['descripcion']) ?></small><?php endif; ?>
            <br><span class="pill <?= $pill[$f['estado']] ?? '' ?>" data-lp-estado><?= e(L::ESTADOS[$f['estado']] ?? '') ?></span>
            <?php if (in_array($f['estado'], ['dudoso', 'parecido'], true) && $f['candidatos'] !== []): ?>
                <div class="chips small">¿Es…?<?php foreach ($f['candidatos'] as $c): ?>
                    <button type="button" class="btn btn-ghost btn-sm" data-lp-candidato="<?= e((string) json_encode($c, JSON_UNESCAPED_UNICODE)) ?>"><?= e($c['descripcion']) ?></button><?php endforeach; ?></div>
            <?php endif; ?>
            <?php if ($err): ?><small class="field-error"><?= e($err) ?></small><?php endif; ?>
        </td>
        <td data-label="Costo actual" class="num"><?= $m($f['costo_actual']) ?></td>
        <td data-label="Costo nuevo" class="num"><b><?= $m($f['costo_nuevo']) ?></b></td>
        <td data-label="Variación" class="num <?= $salto ? 'texto-error' : '' ?>"><?= $var === null ? '—' : ($var > 0 ? '+' : '') . $m($var, 1) . ' %' ?></td>
        <td data-label="Lista 1" class="num"><?php if ($f['art'] === null): ?>—<?php elseif ($f['l1_nuevo'] !== null): ?><?= $m((float) ($f['l1_actual'] ?? 0)) ?> → <b><?= $m((float) $f['l1_nuevo']) ?></b><?php else: ?><?= $m((float) ($f['l1_actual'] ?? 0)) ?> <small class="muted"><?= $f['automatico'] ? '' : '(manual)' ?></small><?php endif; ?></td>
    </tr>
<?php };
$cab = '<thead><tr><th>Aplicar</th><th>En la lista</th><th>Artículo</th><th class="num">Costo actual</th><th class="num">Costo nuevo</th><th class="num">Variación</th><th class="num">Lista 1</th></tr></thead>';
?>
<div class="page-head">
    <div><p class="eyebrow">Maestros · Lista de precios del proveedor</p><h1>Revisar antes de aplicar</h1>
        <p class="muted small"><?= e((string) $lote['nombre']) ?> · <?= count($lote['filas']) ?> renglones · <?= $lote['con_ia'] ? 'leída con IA' : 'leída sin IA' ?></p></div>
    <div class="acciones">
        <form method="post" action="<?= e(url('/articulos/lista-proveedor/descartar')) ?>" class="en-linea"><?= csrf_field() ?>
            <button class="btn btn-ghost" type="submit" data-confirmar-boton="¿Descartar esta lista? No se cambia nada.">Descartar</button></form>
    </div>
</div>
<?php if ($error): ?><div class="alerta alerta-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($lote['notas'] !== []): ?><div class="alerta alerta-info"><b>Lo que avisó la lectura:</b> <?= e(implode(' · ', (array) $lote['notas'])) ?></div><?php endif; ?>

<form method="post" action="<?= e(url('/articulos/lista-proveedor/aplicar')) ?>" data-lista-revisar><?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e((string) $lote['token']) ?>">
    <input type="hidden" name="seleccion" value="" data-lp-seleccion>
    <div class="card">
        <div class="grid-2">
        <label class="field"><span>Proveedor</span><input name="proveedor" value="<?= e($op['proveedor']) ?>" maxlength="120" list="lista-proveedores">
            <datalist id="lista-proveedores"><?php foreach ($proveedores as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?></datalist></label>
        <label class="field"><span>Bonificación (%)</span><input name="bonificacion" value="<?= $op['bonificacion'] != 0 ? e(number_format($op['bonificacion'], 2, ',', '.')) : '' ?>" data-decimales="2" inputmode="decimal"></label>
        <label class="field"><span>Cotización</span><input name="cotizacion" value="<?= $op['cotizacion'] != 1 ? e(number_format($op['cotizacion'], 2, ',', '.')) : '' ?>" data-decimales="2" inputmode="decimal" placeholder="En pesos"></label>
        </div>
        <div class="checks"><label class="check"><input type="checkbox" name="con_iva" value="1" <?= $op['con_iva'] ? 'checked' : '' ?>> Los precios incluyen IVA (se descuenta el de cada artículo)</label>
        <label class="check"><input type="checkbox" name="precios" value="1" <?= $op['precios'] ? 'checked' : '' ?>> Recalcular los precios de venta de los artículos con precio automático</label></div>
        <div class="acciones"><button class="btn btn-ghost" type="submit" name="accion" value="recalcular">Recalcular</button></div>
    </div>

    <p class="small">Cambian <b><?= (int) $v['cambian'] ?></b> costo(s)<?= $v['saltos'] > 0 ? ' · <span class="texto-error"><b>' . (int) $v['saltos'] . '</b> con una variación de ' . (int) L::SALTO . ' % o más: revisalos</span>' : '' ?>.
        Costo nuevo = precio de lista<?= $op['cotizacion'] != 1 ? ' × cotización' : '' ?><?= $op['bonificacion'] != 0 ? ' − bonificación' : '' ?><?= $op['con_iva'] ? ' sin IVA' : '' ?>.
        <?php if ($v['saltos'] > 0): ?><label class="en-linea"><input type="checkbox" data-lp-solo-saltos> Ver solo esos</label><?php endif; ?></p>

    <div class="table-wrap"><table class="table table-cards"><?= $cab ?>
        <tbody><?php foreach ($con as $i => $f) { $fila($i, $f); } ?></tbody>
    </table></div>
    <?php if ($sin !== []): ?>
    <details class="card">
        <summary><b><?= count($sin) ?></b> renglón(es) de la lista sin un artículo tuyo parecido (lo normal: el proveedor vende cosas que vos no). Si alguno es tuyo, elegilo acá.</summary>
        <div class="table-wrap"><table class="table table-cards"><?= $cab ?>
            <tbody><?php foreach (array_slice($sin, 0, 300, true) as $i => $f) { $fila($i, $f); } ?></tbody>
        </table></div>
        <?php if (count($sin) > 300): ?><p class="small muted">Se muestran los primeros 300.</p><?php endif; ?>
    </details>
    <?php endif; ?>
    <p class="small muted">Lo que elijas para cada renglón se recuerda para la próxima lista de este proveedor. Los artículos sin precio automático mantienen su precio:
        al terminar te pregunto si los actualizás con su margen. Todo se puede deshacer desde «Actualización de precios».</p>
    <div class="acciones"><button class="btn" type="submit" name="accion" value="aplicar" data-confirmar-boton="¿Aplicar los costos tildados?">Aplicar costos</button></div>
</form>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/buscador.js')) ?>" defer></script>
<script src="<?= e(asset('assets/lista-proveedor.js')) ?>" defer></script>
