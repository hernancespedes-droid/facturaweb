<?php
use App\Core\View;
use App\Modules\Comprobantes\Tipos;

/** @var array<string,string> $f */
/** @var array<int,array<string,mixed>> $filas */
/** @var int $total */
/** @var float $suma */
/** @var int $pagina */
/** @var int $porPagina */
/** @var array<string,array<string,mixed>> $dias total de cada día (vacío si la lista no va por fecha) */
/** @var array<string,mixed>|null $hoja el primero de la lista, en su hoja */
$link = static fn (int $p) => url('/comprobantes') . '?' . http_build_query(['pagina' => $p] + $f);
$paginas = (int) ceil($total / max(1, $porPagina));
// atajos: cambian una sola cosa y conservan el resto de los filtros
$con = static fn (array $x): string => url('/comprobantes') . '?' . http_build_query($x + $f);
$meses = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
$antes = strtotime('first day of last month');
$hoy = date('d/m/Y');
$atajos = [
    ['Hoy', $con(['desde' => $hoy, 'hasta' => $hoy]), ($f['desde'] ?? '') === $hoy && ($f['hasta'] ?? '') === $hoy],
    [$meses[(int) date('n')], $con(['desde' => date('01/m/Y'), 'hasta' => '']), ($f['desde'] ?? '') === date('01/m/Y') && ($f['hasta'] ?? '') === ''],
    [$meses[(int) date('n', $antes)], $con(['desde' => date('01/m/Y', $antes), 'hasta' => date('t/m/Y', $antes)]), ($f['desde'] ?? '') === date('01/m/Y', $antes) && ($f['hasta'] ?? '') === date('t/m/Y', $antes)],
];
?>
<div class="dos lis">
<div class="dos-izq">
<div class="page-head">
    <h1>Comprobantes</h1>
    <?php if (puede('comprobantes.emitir')): ?>
        <div class="acciones">
            <a class="btn" href="<?= e(url('/comprobantes/nuevo') . '?tipo=FC') ?>">+ Nueva factura</a>
            <a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=PR') ?>">Presupuesto</a>
            <?php if (\App\Modules\Cambios\CambiosService::habilitado() && puede('cambios.hacer')): ?><a class="btn btn-ghost" href="<?= e(url('/cambios')) ?>">Leer ticket de cambio</a><?php endif; ?>
            <a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=NC') ?>">Nota de crédito</a>
            <a class="btn btn-ghost" href="<?= e(url('/comprobantes/nuevo') . '?tipo=ND') ?>">Nota de débito</a>
        </div>
    <?php endif; ?>
</div>

<form method="get" action="<?= e(url('/comprobantes')) ?>" class="toolbar filtros">
    <input name="cliente" value="<?= e($f['cliente'] ?? '') ?>" placeholder="Buscar cliente, código o CUIT" type="search" aria-label="Cliente">
    <span class="atajos"><?php foreach ($atajos as [$t, $href, $si]): ?><a class="chip<?= $si ? ' activo' : '' ?>" href="<?= e($href) ?>"<?= $si ? ' aria-current="true"' : '' ?>><?= e($t) ?></a><?php endforeach; ?></span>
    <div class="filtros-mas">
        <label class="field"><span>Desde</span><input name="desde" value="<?= e($f['desde'] ?? '') ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric"></label>
        <label class="field"><span>Hasta</span><input name="hasta" value="<?= e($f['hasta'] ?? '') ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric"></label>
        <label class="field"><span>Qué</span><select name="tipo"><option value="">Todos los tipos</option>
            <?php foreach (Tipos::NOMBRES as $k => $t): ?><option value="<?= $k ?>" <?= ($f['tipo'] ?? '') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Número</span><input name="numero" value="<?= e($f['numero'] ?? '') ?>" inputmode="numeric" size="9"></label>
        <label class="field"><span>Estado</span><select name="estado"><?php foreach (['' => 'Vigentes', 'anulados' => 'Anulados', 'todos' => 'Todos'] as $k => $t): ?>
            <option value="<?= $k ?>" <?= ($f['estado'] ?? '') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></label>
        <button class="btn btn-ghost" type="submit">Buscar</button>
    </div>
</form>

<?php if ($filas === []): ?>
    <p class="muted vacio">No hay comprobantes para esos filtros.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table table-cards lis-tabla" data-lis data-dias="<?= e((string) json_encode($dias, JSON_UNESCAPED_UNICODE)) ?>">
            <?php $u = url('/comprobantes'); ?><thead><tr><?= th_orden('Fecha', 'fecha', $f, $u, true) ?><?= th_orden('Comprobante', 'numero', $f, $u) ?><?= th_orden('Cliente', 'cliente', $f, $u) ?><?= th_orden('Pago', 'pago', $f, $u) ?><?= th_orden('Total', 'total', $f, $u, true) ?><?= th_orden('Estado', 'estado', $f, $u) ?></tr></thead>
            <tbody>
            <?php foreach ($filas as $c): [$estadoTxt, $estadoClase] = estado_comprobante($c); ?>
                <tr data-letra="<?= e($c['letra']) ?>" data-dia="<?= e((string) $c['fecha']) ?>" data-hoja="<?= e(url('/comprobantes/' . $c['fe_clave'] . '/hoja')) ?>">
                    <td data-label="Fecha" class="nw"><?= e(fecha($c['fecha'])) ?></td>
                    <td data-label="Comprobante" class="nw"><a href="<?= e(url('/comprobantes/' . $c['fe_clave'])) ?>"><b><?= e(Tipos::titulo($c['tipo'], $c['letra'])) ?></b> <?= e(numero_visible($c)) ?></a></td>
                    <td data-label="Cliente"><?= e($c['razon_social']) ?> <small class="muted">(<?= e($c['cliente']) ?>)</small></td>
                    <td data-label="Pago"><?= (int) $c['forma_pago'] === 2 ? 'Cta. cte.' : 'Contado' ?></td>
                    <td data-label="Total" class="nw"><?= in_array($c['tipo'], ['NC', 'NX'], true) ? '−' : '' ?><?= e(plata_dec($c['neto'])) ?></td>
                    <td data-label="Estado"><span class="badge <?= e($estadoClase) ?>"><?= e($estadoTxt) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= paginador($pagina, $paginas, $total, $porPagina, $link) ?>
    <p class="small muted"><?= number_format($total, 0, ',', '.') ?> comprobante(s) · total del filtro (las notas de crédito restan): <b><?= e(plata_dec($suma)) ?></b></p>
<?php endif; ?>
</div>
<aside class="dos-der" data-lis-hoja aria-live="polite" aria-label="El comprobante elegido"><?php if ($hoja !== null): ?><?= View::render('comprobantes/_hoja', $hoja, null) ?><?php else: ?><p class="hoja-nada">Acá se ve el comprobante que elijas de la lista.</p><?php endif; ?></aside>
</div>
<script src="<?= e(asset('assets/comprobantes-lista.js')) ?>" defer></script>
