<?php
/** @var string $t */
/** @var string $nombre */
/** @var array<int,array<string,mixed>> $filas */
/** @var int $colCliente */
/** @var ?int $colImporte */
/** @var ?int $colConcepto */
/** @var bool $esFoto */
/** @var array<int,string> $ejemplos */
/** @var array<string,string> $op */
/** @var string $artDesc */
/** @var array<string,string> $errores */
/** @var array<int,array<string,mixed>> $formas */
/** @var array<int,array<string,mixed>> $sucursales */
$err = static fn (string $k): string => isset($errores[$k]) ? '<small class="field-error">' . e($errores[$k]) . '</small>' : '';
$estados = [
    'recordado' => ['badge-ok', 'Recordado', 'Ya lo elegiste antes para este nombre'],
    'igual' => ['badge-ok', 'Encontrado', 'La razón social o el nombre de fantasía es igual'],
    'elegido' => ['badge-ok', 'Elegido', 'Lo elegiste vos'],
    'parecido' => ['badge-warn', 'Parecido: revisalo', 'Es el más parecido: confirmá que sea ese'],
    'dudoso' => ['badge-warn', 'Elegí uno', 'Hay varios parecidos'],
    'ninguno' => ['badge-warn', 'No se encontró', 'Buscalo por nombre, código o CUIT (o dalo de alta)'],
];
$sinCliente = count(array_filter($filas, static fn ($f) => $f['cliente'] === null));
?>
<div class="page-head">
    <div><p class="eyebrow">Facturación masiva · <?= e($nombre) ?></p><h1>Revisar la lista</h1></div>
    <div class="acciones"><?php if ($esFoto): ?><a class="btn btn-ghost" href="<?= e(url('/facturacion-masiva/foto')) ?>">Otra foto</a><?php else: ?><a class="btn btn-ghost" href="<?= e(url('/facturacion-masiva/pegar')) ?>">Pegar otra</a><?php endif; ?></div>
</div>
<p class="small muted">Todavía no se armó nada. Revisá cada fila: el cliente (los marcados en color hay que confirmarlos o buscarlos), el importe y qué filas se facturan.
    Al final, «Armar las pre-facturas» las deja pendientes de aprobar en Facturación masiva.</p>

<form method="get" action="<?= e(url('/facturacion-masiva/lista')) ?>" class="toolbar filtros" data-masiva-columnas>
    <input type="hidden" name="t" value="<?= e($t) ?>">
    <label class="field"><span>Columna del cliente</span>
        <select name="col_cliente"><?php foreach ($ejemplos as $i => $ej): ?><option value="<?= $i ?>" <?= $i === $colCliente ? 'selected' : '' ?>><?= e($ej) ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Columna del importe</span>
        <select name="col_importe"><option value="" <?= $colImporte === null ? 'selected' : '' ?>>Sin importe (lo cargo en la grilla)</option>
            <?php foreach ($ejemplos as $i => $ej): ?><option value="<?= $i ?>" <?= $i === $colImporte ? 'selected' : '' ?>><?= e($ej) ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Columna del concepto</span>
        <select name="col_concepto"><option value="" <?= $colConcepto === null ? 'selected' : '' ?>>Sin concepto (el mismo para todos)</option>
            <?php foreach ($ejemplos as $i => $ej): ?><option value="<?= $i ?>" <?= $i === $colConcepto ? 'selected' : '' ?>><?= e($ej) ?></option><?php endforeach; ?></select></label>
    <button class="btn btn-ghost" type="submit">Cambiar columnas</button>
    <small class="muted">Cambiar las columnas vuelve a armar la grilla (se pierde lo que arreglaste abajo).</small>
</form>

<?php if (isset($errores['filas'])): ?><div class="alerta alerta-error" role="alert"><?= e($errores['filas']) ?></div><?php endif; ?>
<form method="post" action="<?= e(url('/facturacion-masiva/lista')) ?>" id="form-masiva-lista" data-masiva-lista><?= csrf_field() ?>
    <input type="hidden" name="t" value="<?= e($t) ?>">
    <input type="hidden" name="col_cliente" value="<?= $colCliente ?>"><input type="hidden" name="col_importe" value="<?= $colImporte ?? '' ?>">
    <input type="hidden" name="col_concepto" value="<?= $colConcepto ?? '' ?>">
    <section class="card">
        <h2 class="field-ancho">Qué se factura a todos</h2>
        <div class="grid-2 field-ancho">
        <label class="field<?= isset($errores['articulo']) ? ' has-error' : '' ?>"><span>Artículo<?= $colConcepto === null ? ' *' : '' ?></span>
            <input name="articulo" value="<?= e($op['articulo']) ?>" autocomplete="off" placeholder="Código, código de barras, SKU o descripción" data-buscador-url="<?= e(url('/comprobantes/buscar-articulo')) ?>">
            <?php if ($artDesc !== ''): ?><small class="muted" data-buscador-etiqueta><?= e($artDesc) ?></small><?php endif; ?><?= $err('articulo') ?></label>
        <label class="field<?= isset($errores['descripcion']) ? ' has-error' : '' ?>"><span>Descripción en la factura</span>
            <input name="descripcion" value="<?= e($op['descripcion']) ?>" maxlength="255" placeholder="<?= $colConcepto !== null ? 'Para las filas sin concepto' : 'Vacía: la del artículo' ?>"><?= $err('descripcion') ?>
            <?php if ($colConcepto !== null): ?><small class="muted">Cada fila lleva su concepto como descripción del renglón (lo podés corregir en la grilla).</small><?php endif; ?></label>
        <label class="field"><span>Texto adicional (se imprime debajo)</span>
            <input name="texto" value="<?= e($op['texto']) ?>" maxlength="255" placeholder="Por ejemplo: Período diciembre <?= date('Y') ?>"></label>
        <fieldset class="field"><legend><span>El importe de la planilla es</span></legend>
            <label class="check"><input type="radio" name="precio" value="final" <?= $op['precio'] !== 'neto' ? 'checked' : '' ?>> Final, con IVA (lo que paga el cliente)</label>
            <label class="check"><input type="radio" name="precio" value="neto" <?= $op['precio'] === 'neto' ? 'checked' : '' ?>> Neto, sin IVA (se le suma el IVA)</label></fieldset>
        <label class="field<?= isset($errores['fecha']) ? ' has-error' : '' ?>"><span>Fecha de las facturas</span>
            <input name="fecha" value="<?= e($op['fecha']) ?>" placeholder="dd/mm/aaaa (vacía: el día que se aprueban)" data-fecha inputmode="numeric"><?= $err('fecha') ?></label>
        <label class="field<?= isset($errores['cobro']) ? ' has-error' : '' ?>"><span>Cómo se cobra</span>
            <select name="cobro"><option value="CC" <?= $op['cobro'] === 'CC' ? 'selected' : '' ?>>Cuenta corriente</option>
                <?php foreach ($formas as $fp): if ((int) $fp['tipo'] === 6) { continue; } ?>
                    <option value="<?= e($fp['codigo']) ?>" <?= $op['cobro'] === (string) $fp['codigo'] ? 'selected' : '' ?>><?= e(ucfirst(mb_strtolower((string) $fp['descripcion']))) ?></option>
                <?php endforeach; ?></select><?= $err('cobro') ?></label>
        <?php if (count($sucursales) > 1): ?>
            <label class="field"><span>Punto de venta</span>
                <select name="sucursal"><?php foreach ($sucursales as $cod => $s): ?><option value="<?= e($cod) ?>" <?= $op['sucursal'] === (string) $cod ? 'selected' : '' ?>><?= e($s['descripcion'] . ' · PV ' . sprintf('%04d', $s['prefijo'])) ?></option><?php endforeach; ?></select></label>
        <?php endif; ?>
        </div>
        <div class="field field-ancho"><label class="check"><input type="checkbox" name="recordar" value="1" <?= $op['recordar'] === '1' ? 'checked' : '' ?>> Recordar el cliente de cada nombre para la próxima vez</label></div>
    </section>

    <div class="card masiva-barra">
        <p><b data-lista-tildadas>0</b> para facturar · total <b data-lista-total>$ 0,00</b> · <span data-lista-sin-cliente><?= $sinCliente ?></span> sin cliente</p>
        <div class="acciones"><button class="btn" type="submit">Armar las pre-facturas</button></div>
    </div>
    <div class="table-wrap">
        <table class="table table-cards" data-masiva-filas>
            <thead><tr><th><input type="checkbox" data-lista-todas aria-label="Tildar todas" title="Tildar todas las que tienen importe"></th><th>Fila</th><th><?= $esFoto ? 'En la foto' : 'En la planilla' ?></th><?php if ($colConcepto !== null): ?><th>Concepto</th><?php endif; ?><th>Cliente</th><th>Mail (de la ficha)</th><th class="num">Importe</th></tr></thead>
            <tbody>
            <?php foreach ($filas as $i => $f): [$clase, $txt, $ayuda] = $estados[$f['estado']] ?? $estados['ninguno']; $cli = $f['cliente']; ?>
                <tr data-lista-fila class="<?= $f['error'] !== null || ($f['incluir'] && $cli === null) ? 'fila-error' : '' ?>">
                    <td data-label="Facturar"><input type="checkbox" name="filas[<?= $i ?>][incluir]" value="1" <?= $f['incluir'] ? 'checked' : '' ?> data-lista-incluir aria-label="Facturar <?= e($f['texto']) ?>"></td>
                    <td data-label="Fila" class="muted"><?= (int) $f['n'] ?></td>
                    <td data-label="<?= $esFoto ? 'En la foto' : 'En la planilla' ?>"><b><?= e($f['texto']) ?></b><input type="hidden" name="filas[<?= $i ?>][texto]" value="<?= e($f['texto']) ?>">
                        <?php if (($f['nota'] ?? '') !== ''): ?><br><small class="badge badge-warn" title="Lo marcó la lectura de la foto: controlalo">Ojo: <?= e($f['nota']) ?></small><?php endif; ?></td>
                    <?php if ($colConcepto !== null): ?>
                    <td data-label="Concepto"><textarea name="filas[<?= $i ?>][concepto]" rows="2" maxlength="255" class="masiva-concepto" aria-label="Concepto de <?= e($f['texto']) ?>"><?= e($f['concepto']) ?></textarea></td>
                    <?php endif; ?>
                    <td data-label="Cliente">
                        <div class="has-picker" data-picker data-url="<?= e(url('/comprobantes/buscar-cliente')) ?>">
                            <div class="campo-con-boton">
                                <input type="search" autocomplete="off" placeholder="Buscar por nombre, código o CUIT…" value="<?= e($cli['razon_social'] ?? '') ?>" data-cliente-q aria-label="Cliente de <?= e($f['texto']) ?>">
                                <?= icono_lista('data-lista-clientes', 'clientes') ?>
                                <ul class="picker-lista" data-cliente-lista hidden></ul>
                            </div>
                            <input type="hidden" name="filas[<?= $i ?>][cliente]" value="<?= e((string) ($cli['codigo'] ?? '')) ?>" data-cliente>
                        </div>
                        <span class="badge <?= e($clase) ?>" title="<?= e($ayuda) ?>" data-lista-estado><?= e($txt) ?></span>
                        <?php if ($cli !== null): ?><small class="muted" data-lista-codigo>código <?= (int) $cli['codigo'] ?></small><?php endif; ?>
                        <?php if (($f['estado'] === 'dudoso' || $f['estado'] === 'parecido') && $f['candidatos'] !== []): ?>
                            <div class="chips small" data-lista-candidatos>¿Es…?
                                <?php foreach ($f['candidatos'] as $c): ?>
                                    <button type="button" class="btn btn-ghost btn-sm" data-candidato="<?= e((string) json_encode(['codigo' => $c['codigo'], 'razon_social' => $c['razon_social'], 'email' => $c['email']], JSON_UNESCAPED_UNICODE)) ?>"><?= e($c['razon_social']) ?></button>
                                <?php endforeach; ?></div>
                        <?php endif; ?>
                        <?php if ($f['error'] !== null): ?><br><small class="field-error"><?= e($f['error']) ?></small><?php endif; ?>
                    </td>
                    <td data-label="Mail" class="small" data-lista-mail><?= $cli !== null ? ($cli['email'] !== '' ? e($cli['email']) : '<span class="muted">Sin mail en la ficha</span>') : '—' ?></td>
                    <td data-label="Importe" class="num"><input name="filas[<?= $i ?>][importe]" value="<?= e($f['importe_txt']) ?>" inputmode="decimal" data-decimales="2" data-lista-importe size="12" aria-label="Importe de <?= e($f['texto']) ?>"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="acciones"><button class="btn" type="submit">Armar las pre-facturas</button>
        <a class="btn btn-ghost" href="<?= e(url('/facturacion-masiva')) ?>">Cancelar</a></div>
</form>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/buscador.js')) ?>" defer></script>
<script src="<?= e(asset('assets/cliente-picker.js')) ?>" defer></script>
<script src="<?= e(asset('assets/masiva-lista.js')) ?>" defer></script>
