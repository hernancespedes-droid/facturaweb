<?php
/** @var string $t @var array<string,mixed> $lectura @var array<int,array<string,mixed>> $filas @var ?array $post @var ?string $error @var string[] $archivos
 *  @var string $operacion @var ?array $ya @var bool $preguntarRepetida @var array $depositos @var int $principal @var bool $activo @var bool $puedeCosto @var bool $compras */
use App\Modules\Stock\LectorFacturaProveedor as L;

$c = $lectura['comprobante'];
$prov = $lectura['proveedor'];
$num = static fn (?float $v, int $dec = 2): string => $v === null ? '' : rtrim(rtrim(number_format($v, $dec, ',', '.'), '0'), ',');
$m = static fn (?float $v): string => $v === null ? '—' : '$ ' . number_format($v, 2, ',', '.');
$estados = [
    'recordado' => ['badge-ok', 'Recordado', 'Ya lo elegiste antes para este renglón de este proveedor'],
    'encontrado' => ['badge-ok', 'Encontrado', 'El código del proveedor es tu código de barras, SKU o código'],
    'parecido' => ['badge-warn', 'Parecido: revisalo', 'Es el más parecido por la descripción: confirmá que sea ese'],
    'dudoso' => ['badge-warn', 'Elegí uno', 'Hay varios parecidos'],
    'ninguno' => ['badge-warn', 'No se encontró', 'Buscalo por código, código de barras o descripción (o destildalo)'],
];
$pv = is_array($post) ? (is_array($post['filas'] ?? null) ? $post['filas'] : []) : null;
$modo = (string) ($post['modo'] ?? ($c['tipo'] === 'NC' ? 'EGRESO' : 'INGRESO'));
$dep = (int) ($post['deposito'] ?? $principal);
$actCosto = $post !== null ? ($post['actualizar_costo'] ?? '') === '1' : $c['tipo'] !== 'NC';
$verCosto = $puedeCosto || $compras;
$numero = (int) $c['numero'] > 0 ? sprintf('%04d-%08d', (int) $c['punto_venta'], (int) $c['numero']) : 'sin número';
$netoFactura = array_sum(array_map(static fn ($a) => (float) $a['neto'], (array) $c['alicuotas']));
?>
<div class="page-head">
    <div><p class="eyebrow">Stock · Factura de proveedor</p><h1>Revisar antes de cargar</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/stock/desde-factura')) ?>">Leer otra</a></div>
</div>
<?php if ($error): ?><div class="alerta alerta-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($ya !== null && !$preguntarRepetida): ?>
    <div class="alerta alerta-warn" role="alert">Atención: esta factura ya se cargó al stock el <?= e(date('d/m/Y H:i', (int) strtotime((string) $ya['creado_en']))) ?>
        (<?= (int) $ya['renglones'] ?> renglón/es). Cargarla de nuevo duplica el stock.</div>
<?php endif; ?>

<section class="card factura-cabecera">
    <div><span class="muted small">Proveedor</span><br><b><?= e($prov['nombre'] !== '' ? $prov['nombre'] : 'Sin nombre') ?></b>
        <br><span class="small"><?= $prov['cuit'] !== '' ? 'C.U.I.T. ' . e(cuit_texto($prov['cuit'])) : '<span class="badge badge-warn">No se leyó el C.U.I.T.</span>' ?></span></div>
    <div><span class="muted small">Comprobante</span><br><b><?= e(L::NOMBRES[$c['tipo']] ?? 'Comprobante') ?> <?= e($c['letra']) ?> <?= e($numero) ?></b>
        <br><span class="small"><?= $c['fecha'] !== '' ? e(date('d/m/Y', (int) strtotime($c['fecha']))) : 'sin fecha' ?></span></div>
    <div><span class="muted small">Total de la factura</span><br><b><?= e($m($c['total'])) ?></b>
        <?php if ($netoFactura > 0): ?><br><span class="small">Neto gravado <?= e($m($netoFactura)) ?></span><?php endif; ?></div>
    <div><span class="muted small">Leído de</span><br><span class="small"><?= e(implode(', ', $archivos)) ?></span></div>
    <?php if (trim((string) $lectura['nota']) !== ''): ?><p class="field-ancho"><span class="badge badge-warn">Ojo</span> <?= e((string) $lectura['nota']) ?></p><?php endif; ?>
</section>

<form method="post" action="<?= e(url('/stock/desde-factura/grabar')) ?>" data-factura-revisar><?= csrf_field() ?>
    <input type="hidden" name="t" value="<?= e($t) ?>">
    <section class="card form-grid">
        <label class="field"><span>Qué hacer</span><select name="modo" data-factura-modo>
            <option value="INGRESO" <?= $modo !== 'EGRESO' ? 'selected' : '' ?>>Ingreso (suma al stock)</option>
            <option value="EGRESO" <?= $modo === 'EGRESO' ? 'selected' : '' ?>>Egreso (devolución al proveedor, resta)</option></select></label>
        <label class="field"><span>Depósito</span><select name="deposito"><?php foreach ($depositos as $d): ?><option value="<?= (int) $d['id'] ?>" <?= $dep === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['nombre']) ?></option><?php endforeach; ?></select></label>
        <?php if ($puedeCosto): ?>
            <div class="field"><label class="check"><input type="checkbox" name="actualizar_costo" value="1" <?= $actCosto ? 'checked' : '' ?>> Actualizar el costo de los artículos con el de la factura</label>
                <small class="muted">Costo por unidad<?= in_array($c['letra'], ['A', 'M'], true) ? ', sin IVA' : ($c['letra'] !== '' ? ', como lo imprime la factura ' . e($c['letra']) : '') ?>, con la bonificación del renglón ya restada. Si cambia, después te pregunto por los precios.</small></div>
        <?php endif; ?>
        <?php if (!$activo): ?><p class="small muted field-ancho">El control de stock está apagado: el ingreso se registra igual (sirve para el stock inicial).</p><?php endif; ?>
    </section>

    <div class="card masiva-barra">
        <p><b data-factura-tildados>0</b> renglón(es) para cargar<?php if ($verCosto): ?> · suma <b data-factura-suma>$ 0,00</b><?php if ($netoFactura > 0): ?> <span class="muted small">(neto de la factura <?= e($m($netoFactura)) ?>)</span><?php endif; ?><?php endif; ?>
            · <span data-factura-sin-articulo>0</span> sin artículo</p>
        <div class="acciones"><button class="btn" type="submit">Cargar al stock</button></div>
    </div>

    <div class="table-wrap">
        <table class="table table-cards" data-factura-filas>
            <thead><tr><th><input type="checkbox" data-factura-todas checked aria-label="Tildar todos"></th><th>#</th><th>En la factura</th><th>Tu artículo</th>
                <th class="num">Cantidad</th><th>En</th><?php if ($verCosto): ?><th class="num">Costo unitario</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($filas as $f): $n = (int) $f['n']; $p = $pv[$n] ?? null; [$clase, $txt, $ayuda] = $estados[$f['estado']] ?? $estados['ninguno'];
                $art = $f['articulo'];
                $usar = $p !== null ? ($p['usar'] ?? '') === '1' : ($pv === null);
                $artTxt = $p !== null ? (string) ($p['articulo'] ?? '') : (string) ($art['codigo'] ?? '');
                $cant = $p !== null ? (string) ($p['cantidad'] ?? '') : $num($f['cantidad'], 3);
                $unidad = $p !== null ? (string) ($p['unidad'] ?? 'unidades') : 'unidades';
                $costo = $p !== null ? (string) ($p['costo'] ?? '') : $num($f['costo'], 4);
                $original = trim(($f['codigo'] !== '' ? $f['codigo'] . ' · ' : '') . $f['descripcion']); ?>
                <tr data-factura-fila>
                    <td data-label="Cargar"><input type="checkbox" name="filas[<?= $n ?>][usar]" value="1" <?= $usar ? 'checked' : '' ?> data-factura-usar aria-label="Cargar el renglón <?= $n ?>"></td>
                    <td data-label="#" class="muted"><?= $n ?></td>
                    <td data-label="En la factura"><?php if ($f['codigo'] !== ''): ?><code><?= e($f['codigo']) ?></code> <?php endif; ?><b><?= e($f['descripcion']) ?></b>
                        <br><small class="muted"><?= e($num($f['cantidad'], 3) ?: '¿?') ?> <?= e($f['unidad'] !== '' ? $f['unidad'] : '') ?>
                            <?php if ($f['precio'] !== null): ?> × <?= e($m($f['precio'])) ?><?= (float) $f['bonificacion'] > 0 ? ' − ' . e($num((float) $f['bonificacion'])) . ' %' : '' ?><?php endif; ?>
                            <?php if ($f['importe'] !== null): ?> = <?= e($m($f['importe'])) ?><?php endif; ?></small>
                        <?php if ($f['nota'] !== ''): ?><br><small class="badge badge-warn" title="Lo marcó la lectura: controlalo">Ojo: <?= e($f['nota']) ?></small><?php endif; ?>
                        <input type="hidden" name="filas[<?= $n ?>][clave]" value="<?= e($f['clave']) ?>"><input type="hidden" name="filas[<?= $n ?>][original]" value="<?= e($original) ?>"></td>
                    <td data-label="Tu artículo">
                        <input name="filas[<?= $n ?>][articulo]" value="<?= e($artTxt) ?>" autocomplete="off" placeholder="Código, código de barras, SKU o descripción" data-buscador-url="<?= e(url('/stock/buscar-articulo')) ?>" data-factura-articulo aria-label="Artículo del renglón <?= $n ?>">
                        <?php if ($art !== null && $artTxt === $art['codigo']): ?><small class="muted" data-buscador-etiqueta><?= e($art['descripcion']) ?></small><?php endif; ?>
                        <span class="badge <?= e($p !== null && $artTxt !== '' && $artTxt !== ($art['codigo'] ?? '') ? 'badge-ok' : $clase) ?>" title="<?= e($ayuda) ?>" data-factura-estado><?= e($p !== null && $artTxt !== '' && $artTxt !== ($art['codigo'] ?? '') ? 'Elegido' : $txt) ?></span>
                        <?php if (in_array($f['estado'], ['parecido', 'dudoso'], true) && $f['candidatos'] !== []): ?>
                            <div class="chips small" data-factura-candidatos>¿Es…?
                                <?php foreach ($f['candidatos'] as $cand): ?>
                                    <button type="button" class="btn btn-ghost btn-sm" data-candidato="<?= e((string) json_encode(['codigo' => $cand['codigo'], 'descripcion' => $cand['descripcion']], JSON_UNESCAPED_UNICODE)) ?>"><?= e($cand['codigo'] . ' · ' . $cand['descripcion']) ?></button>
                                <?php endforeach; ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Cantidad" class="num"><input name="filas[<?= $n ?>][cantidad]" value="<?= e($cant) ?>" inputmode="decimal" data-decimales="3" size="8" data-factura-cant aria-label="Cantidad del renglón <?= $n ?>"></td>
                    <td data-label="En"><select name="filas[<?= $n ?>][unidad]" aria-label="Unidad del renglón <?= $n ?>"><option value="unidades">Unidades</option><option value="bultos" <?= $unidad === 'bultos' ? 'selected' : '' ?>>Bultos</option></select></td>
                    <?php if ($verCosto): ?><td data-label="Costo unitario" class="num"><input name="filas[<?= $n ?>][costo]" value="<?= e($costo) ?>" inputmode="decimal" data-decimales="4" size="10" data-factura-costo aria-label="Costo del renglón <?= $n ?>">
                        <?php if ($art !== null && (float) $art['costo'] > 0): ?><br><small class="muted">Hoy: <?= e($m((float) $art['costo'])) ?></small><?php endif; ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($preguntarRepetida): ?>
        <label class="check alerta alerta-warn"><input type="checkbox" name="repetir" value="1"> Cargarla igual (ya se cargó una vez: se duplica el stock)</label>
    <?php endif; ?>
    <div class="acciones">
        <button class="btn" type="submit">Cargar al stock</button>
        <?php if ($compras && $c['tipo'] !== 'REM'): ?>
            <button class="btn btn-ghost" type="submit" formaction="<?= e(url('/stock/desde-factura/compra')) ?>" title="Abre «Nueva compra» con el proveedor, el IVA y estos artículos: la compra suma el stock al grabarla">Cargar como compra</button>
        <?php endif; ?>
        <a class="btn btn-ghost" href="<?= e(url('/stock')) ?>">Cancelar</a>
    </div>
    <?php if ($compras && $c['tipo'] !== 'REM'): ?><p class="small muted">«Cargar como compra» registra además el IVA, la deuda con el proveedor y el centro de costos (módulo Compras): elegí una de las dos, no las dos.</p><?php endif; ?>
</form>
<script src="<?= e(asset('assets/stock-articulo.js')) ?>" defer></script>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/buscador.js')) ?>" defer></script>
<script src="<?= e(asset('assets/stock-factura.js')) ?>" defer></script>
