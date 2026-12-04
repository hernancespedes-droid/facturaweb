<?php
/**
 * Stock → Cargar stock desde una imagen → revisar (0.76.0, D-185…D-188). Cada renglón: lo leído, el artículo (buscador + lupa, el usuario elige), cantidad y costo.
 * @var array<string,mixed> $lote @var array<int,array<string,mixed>> $filas @var ?string $error @var array<int,string> $errores @var ?array $post
 * @var array<string,float> $saldos @var array $depositos @var bool $puedeCosto @var bool $conSubidas
 */
use App\Modules\Stock\StockImagenService as S;

$num = static fn (float $n, int $d = 3): string => rtrim(rtrim(number_format($n, $d, ',', '.'), '0'), ',');
$pill = ['recordado' => 'pill-ok', 'codigo' => 'pill-ok', 'parecido' => 'pill-warn', 'dudoso' => 'pill-warn', 'ninguno' => 'pill-mal'];
$conteo = $lote['modo'] === 'CONTEO';
?>
<div class="page-head">
    <div><p class="eyebrow">Stock · Cargar desde una imagen</p><h1>Revisar antes de cargar</h1>
        <p class="muted small"><?= e((string) $lote['nombre']) ?><?= (string) $lote['motivo'] !== '' ? ' · ' . e((string) $lote['motivo']) : '' ?></p></div>
    <div class="acciones">
        <?php if (!empty($lote['subida_id']) && $conSubidas): ?><a class="btn btn-ghost" href="<?= e(url('/compras/subidas/' . (int) $lote['subida_id'] . '/archivo')) ?>" target="_blank" rel="noopener">Ver la factura</a><?php endif; ?>
        <form method="post" action="<?= e(url('/stock/desde-imagen/descartar')) ?>" class="en-linea"><?= csrf_field() ?>
            <button class="btn btn-ghost" type="submit" data-confirmar-boton="¿Descartar esta carga? No se mueve nada.">Descartar</button></form>
    </div>
</div>
<?php if ($error): ?><div class="alerta alerta-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($lote['notas'] !== []): ?><div class="alerta alerta-info"><b>Lo que avisó la lectura:</b> <?= e(implode(' · ', (array) $lote['notas'])) ?></div><?php endif; ?>

<form method="post" action="<?= e(url('/stock/desde-imagen/grabar')) ?>" id="form-stock-revisar" data-stock-revisar><?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e((string) $lote['token']) ?>">
    <div class="card form-grid">
        <label class="field"><span>Qué es</span><select name="modo" data-img-modo><?php foreach (S::MODOS as $k => $t): ?>
            <option value="<?= $k ?>" <?= $lote['modo'] === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Depósito</span><select name="deposito"><?php foreach ($depositos as $d): ?>
            <option value="<?= (int) $d['id'] ?>" <?= (int) $d['id'] === (int) $lote['deposito'] ? 'selected' : '' ?>><?= e($d['nombre']) ?></option><?php endforeach; ?></select></label>
        <label class="field field-ancho"><span>Motivo</span><input name="motivo" value="<?= e((string) $lote['motivo']) ?>" maxlength="200"></label>
        <?php if ($puedeCosto && !empty($lote['con_iva'])): ?><p class="small muted field-ancho" data-solo-ingreso>Los precios de la imagen incluyen IVA: el costo no se propone. Si lo escribís, va sin IVA.</p><?php endif; ?>
    </div>

    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>Cargar</th><th>Leído</th><th>Artículo</th><th class="num">Stock ahora</th><th class="num">Cantidad</th><th>En</th>
            <?php if ($puedeCosto): ?><th class="num" data-solo-ingreso>Costo unitario</th><?php endif; ?></tr></thead>
        <tbody><?php foreach ($filas as $i => $f):
            $p = $post[$i] ?? null;
            $art = $f['articulo'];
            $codigo = $p !== null ? (string) ($p['articulo'] ?? '') : (string) ($art['codigo'] ?? '');
            $usar = $p !== null ? !empty($p['usar']) : (bool) $f['usar'];
            $cant = $p !== null ? (string) ($p['cantidad'] ?? '') : $num((float) $f['cantidad']);
            $bultos = $p !== null ? ($p['unidad'] ?? '') === 'bultos' : (bool) $f['bultos'];
            $costo = $p !== null ? (string) ($p['costo'] ?? '') : ((float) $f['costo'] > 0 ? number_format((float) $f['costo'], 2, ',', '.') : '');
            $err = $errores[$i] ?? null; ?>
            <tr data-img-fila="<?= $i ?>" class="<?= $err ? 'has-error' : '' ?>">
                <td data-label="Cargar"><input type="checkbox" name="filas[<?= $i ?>][usar]" value="1" <?= $usar ? 'checked' : '' ?> aria-label="Cargar este renglón" data-img-usar></td>
                <td data-label="Leído"><?php if ($f['codigo'] !== '' || $f['barras'] !== ''): ?><small class="muted"><?= e(trim($f['codigo'] . ' ' . $f['barras'])) ?></small><br><?php endif; ?><?= e((string) $f['descripcion']) ?></td>
                <td data-label="Artículo">
                    <input name="filas[<?= $i ?>][articulo]" value="<?= e($codigo) ?>" autocomplete="off" placeholder="Código, código de barras o descripción" aria-label="Artículo"
                        data-buscador-url="<?= e(url('/stock/buscar-articulo')) ?>" data-img-articulo>
                    <?php if ($art !== null && $codigo === (string) $art['codigo']): ?><small class="muted" data-buscador-etiqueta><?= e((string) $art['descripcion']) ?></small><?php endif; ?>
                    <br><span class="pill <?= $pill[$f['estado']] ?? '' ?>" data-img-estado><?= e(S::ESTADOS[$f['estado']] ?? '') ?></span>
                    <?php if (in_array($f['estado'], ['dudoso', 'parecido'], true) && $f['candidatos'] !== []): ?>
                        <div class="chips small">¿Es…?
                            <?php foreach ($f['candidatos'] as $c): ?>
                                <button type="button" class="btn btn-ghost btn-sm" data-img-candidato="<?= e((string) json_encode(['codigo' => $c['codigo'], 'descripcion' => $c['descripcion']], JSON_UNESCAPED_UNICODE)) ?>"><?= e($c['descripcion']) ?></button>
                            <?php endforeach; ?></div>
                    <?php endif; ?>
                    <?php if ($err): ?><small class="field-error"><?= e($err) ?></small><?php endif; ?>
                </td>
                <td data-label="Stock ahora" class="num"><?= isset($saldos[$codigo]) ? e($num($saldos[$codigo])) : '<span class="muted">—</span>' ?></td>
                <td data-label="Cantidad" class="num"><input name="filas[<?= $i ?>][cantidad]" value="<?= e($cant) ?>" inputmode="decimal" size="7" aria-label="Cantidad" class="num"></td>
                <td data-label="En"><select name="filas[<?= $i ?>][unidad]" aria-label="Unidad"><option value="unidades">Unidades</option>
                    <option value="bultos" <?= $bultos ? 'selected' : '' ?>>Bultos</option></select></td>
                <?php if ($puedeCosto): ?><td data-label="Costo unitario" class="num" data-solo-ingreso><input name="filas[<?= $i ?>][costo]" value="<?= e($costo) ?>" inputmode="decimal" data-decimales="4" size="9" aria-label="Costo unitario" class="num"
                    placeholder="<?= $art !== null ? e(number_format((float) $art['costo'], 2, ',', '.')) : '' ?>"></td><?php endif; ?>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <p class="small muted"><?= $conteo ? 'En un conteo, el stock de cada artículo tildado queda en la cantidad escrita.' : 'Cada cantidad tildada se suma al stock del depósito.' ?>
        <?= $puedeCosto ? 'El costo es opcional: si cambia el del artículo, al terminar te pregunto si actualizo los precios.' : '' ?>
        Lo que elijas para cada renglón se recuerda para la próxima imagen.</p>
    <div class="acciones"><button class="btn" type="submit">Cargar al stock</button></div>
</form>
<script src="<?= e(asset('assets/stock-articulo.js')) ?>" defer></script>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/buscador.js')) ?>" defer></script>
<script src="<?= e(asset('assets/stock-imagen.js')) ?>" defer></script>
