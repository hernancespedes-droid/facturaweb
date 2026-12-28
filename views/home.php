<?php
use App\Core\Db;
use App\Core\Menu;
use App\Core\View;
use App\Modules\Auth\Auth;
use App\Modules\Tablero\Graficos;
use App\Modules\Tablero\Tablero;

/** @var array<string,mixed> $tb */
$pdo = Db::pdo();
$emp = $pdo->query('SELECT empresa, cuit FROM parametros WHERE id = 1')->fetch() ?: ['empresa' => '', 'cuit' => null];
$per = $tb['periodo'];
$dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
$meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$ts = strtotime($tb['hoy']);
$fechaTexto = ucfirst($dias[(int) date('w', $ts)]) . ' ' . (int) date('j', $ts) . ' de ' . $meses[(int) date('n', $ts)];
$qs = static fn (array $extra): string => url('/') . '?' . http_build_query(array_filter($extra + ['periodo' => $per['clave'], 'sucursal' => $tb['sucursal'] ?: null], static fn ($v) => $v !== null && $v !== ''));
$v = $tb['ventas'];
?>
<div class="tb">
<div class="dos tb-arriba">
<div class="dos-izq">
    <?php if ($v !== null || $tb['conteo'] !== null): ?>
    <form class="tb-filtros" method="get" action="<?= e(url('/')) ?>">
        <nav class="tb-periodos" aria-label="Período">
            <?php foreach (Tablero::PERIODOS as $k => $t): ?>
                <a href="<?= e($qs(['periodo' => $k])) ?>"<?= $k === $per['clave'] ? ' class="activo" aria-current="true"' : '' ?>><?= e($t) ?></a>
            <?php endforeach; ?>
        </nav>
        <input type="hidden" name="periodo" value="<?= e($per['clave']) ?>">
        <?php if (count($tb['sucursales']) > 1): ?>
            <label class="tb-suc">Sucursal
                <select name="sucursal" data-tb-enviar>
                    <option value="">Todas</option>
                    <?php foreach ($tb['sucursales'] as $c => $d): ?>
                        <option value="<?= (int) $c ?>"<?= (int) $c === $tb['sucursal'] ? ' selected' : '' ?>><?= e(str_pad((string) $c, 4, '0', STR_PAD_LEFT) . ' · ' . $d) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <noscript><button class="btn" type="submit">Ver</button></noscript>
        <?php endif; ?>
    </form>
    <?php endif; ?>

    <?php if ($v !== null): $fr = Tablero::frase($per, $v); $ac = $tb['acumulado']; ?>
    <section class="tb-hero">
        <h1><?= e($fr[0]) ?><?= $fr[1] !== '' ? '<em>' . e($fr[1]) . '</em>' : '' ?><?= e($fr[2]) ?></h1>
        <p class="tb-hero-sub"><span class="tb-label"><?= e($per['titulo']) ?>:</span> <b class="tb-hero-n"><?= e(Tablero::pesos($v['actual']['neto'])) ?></b> en <?= e(Tablero::cantidad($v['actual']['comprobantes'], 'comprobante', 'comprobantes')) ?>.
            <?= $v['delta'] !== null ? e(ucfirst(preg_replace('/^vs\. /', '', $per['vs']))) . ': <span class="nw">' . e(Tablero::pesos($v['anterior']['neto'])) . '</span>.' : 'No hay ventas para comparar.' ?></p>
    </section>
    <figure class="tb-curva">
        <div class="tb-lienzo" data-tb-grafico="lineas"><?= Graficos::lineas($ac['actual'], $ac['anterior'], $ac['dias_mes'], $ac['nombre'], $ac['nombre_anterior'], true) ?><div class="tb-tip" hidden></div></div>
        <details class="tb-datos">
            <summary>Ver como tabla</summary>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Día</th><th class="num"><?= e(ucfirst($ac['nombre'])) ?></th><th class="num"><?= e(ucfirst($ac['nombre_anterior'])) ?></th></tr></thead>
                <tbody>
                <?php for ($i = 0, $n = max(count($ac['actual']), count($ac['anterior'])); $i < $n; $i++): ?>
                    <tr><td><?= $i + 1 ?></td><td class="num"><?= isset($ac['actual'][$i]) ? e(Tablero::pesos($ac['actual'][$i])) : '' ?></td><td class="num"><?= isset($ac['anterior'][$i]) ? e(Tablero::pesos($ac['anterior'][$i])) : '' ?></td></tr>
                <?php endfor; ?>
                </tbody>
            </table></div>
        </details>
        <figcaption class="tb-leyenda"><span>Venta acumulada, día por día:</span><span><i class="tb-key tb-key-marca"></i><?= e(ucfirst($ac['nombre'])) ?></span><span><i class="tb-key tb-key-comp"></i><?= e(ucfirst($ac['nombre_anterior'])) ?></span></figcaption>
    </figure>
    <?php else: ?>
    <section class="tb-hero">
        <h1>Hola, <?= e(Auth::usuario()['nombre'] ?? '') ?>.</h1>
        <p class="tb-hero-sub"><?= e($fechaTexto) ?>. Estás trabajando como <b><?= e(Auth::rol()['nombre'] ?? '') ?></b><?= $emp['empresa'] !== '' ? ' en ' . e($emp['empresa']) : '' ?>.</p>
    </section>
    <?php endif; ?>
    <?php if ($tb['tiles'] !== []): ?>
    <section class="tb-numeros">
        <?php foreach ($tb['tiles'] as $k): ?>
            <a class="tb-tile" href="<?= e(url($k['url'])) ?>"><span class="tb-tile-n"><?= e($k['valor']) ?></span><span class="tb-label"><?= e($k['label']) ?></span><span class="tb-sub"><?= e($k['sub']) ?></span></a>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
</div>
<aside class="dos-der tb-hacer">
    <h2>Para hacer hoy</h2>
    <?php if ($tb['alertas'] === []): ?>
        <p class="tb-ok"><b>Nada pendiente por ahora.</b><br><span class="muted"><?= e($fechaTexto) ?></span></p>
    <?php else: ?>
        <ul class="tb-alertas">
            <?php foreach ($tb['alertas'] as $a): ?>
                <li class="tb-nivel-<?= e($a['nivel']) ?>"><b><?= e($a['titulo']) ?></b><span class="muted"><?= e($a['sub']) ?></span><a href="<?= e(url($a['url'])) ?>"><?= e($a['cta']) ?></a></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($tb['accesos'] !== []): $primero = array_shift($tb['accesos']); ?>
        <div class="tb-accesos">
            <?php foreach ($tb['accesos'] as $q): ?><a href="<?= e(url($q['ruta'])) ?>"><?= e($q['texto']) ?></a><?php endforeach; ?>
        </div>
        <a class="btn btn-total" href="<?= e(url($primero['ruta'])) ?>"><span><?= e($primero['texto']) ?></span><b aria-hidden="true">+</b></a>
    <?php endif; ?>
</aside>
</div>
<div class="tb-resto">
<?php if ($v !== null): ?>
<section class="tb-fila tb-fila-2">
    <figure class="tb-card tb-graf">
        <figcaption class="tb-graf-cab">
            <span class="tb-titulo">Venta por mes</span>
            <span class="muted tb-chico">Últimos 12 meses · con IVA y las NC restadas</span>
        </figcaption>
        <div class="tb-lienzo" data-tb-grafico="columnas"><?= Graficos::columnas($tb['meses']) ?><div class="tb-tip" hidden></div></div>
        <details class="tb-datos">
            <summary>Ver como tabla</summary>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Mes</th><th class="num">Venta</th></tr></thead>
                <tbody>
                <?php foreach ($tb['meses'] as $m): ?>
                    <tr><td><?= e(ucfirst(Tablero::mesLargo($m['mes'])) . ($m['parcial'] ? ' (en curso)' : '')) ?></td><td class="num"><?= e(Tablero::pesos($m['neto'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </details>
    </figure>
</section>

<section class="tb-fila tb-fila-3">
    <?php foreach ($tb['rankings'] as $r):
        $tope = $r['filas'] === [] ? 1.0 : max(1.0, ...array_map(static fn ($x) => (float) $x['total'], $r['filas'])); ?>
        <div class="tb-card">
            <div class="tb-graf-cab"><h2 class="tb-titulo"><?= e($r['titulo']) ?></h2><a class="tb-chico" href="<?= e(url($r['url'])) ?>">Ver estadística</a></div>
            <p class="muted tb-chico"><?= e($r['sub']) ?></p>
            <?php if ($r['filas'] === []): ?>
                <p class="muted">Sin ventas en el período.</p>
            <?php else: ?>
                <ol class="tb-barras">
                    <?php foreach ($r['filas'] as $x): ?>
                        <li><span class="tb-barra-nombre"><?= e((string) ($x['nombre'] ?? $x['grupo'])) ?></span>
                            <span class="tb-barra"><i style="width: <?= number_format(max(1.0, (float) $x['total'] / $tope * 78), 1, '.', '') ?>%"></i><b><?= e(Tablero::corto((float) $x['total'])) ?></b></span></li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($tb['cobros'] !== null):
        $c = $tb['cobros']; ?>
        <div class="tb-card">
            <div class="tb-graf-cab"><h2 class="tb-titulo">Cómo te pagaron</h2><a class="tb-chico" href="<?= e(url('/listados/caja-diaria?' . http_build_query(['desde' => date('d/m/Y', strtotime($per['desde'])), 'hasta' => date('d/m/Y', strtotime($per['hasta']))]))) ?>">Caja diaria</a></div>
            <p class="muted tb-chico">Cobrado en el período: <?= e(Tablero::pesos($c['total'])) ?></p>
            <?php if ($c['total'] <= 0): ?>
                <p class="muted">Todavía no hay cobros en el período.</p>
            <?php else:
                $partes = [];
                foreach ($c['grupos'] as $i => $g) {
                    if ($g['importe'] > 0) {
                        $partes[] = $g + ['i' => $i + 1, 'pct' => $g['importe'] / $c['total'] * 100];
                    }
                } ?>
                <div class="tb-seg" role="img" aria-label="<?= e(implode('; ', array_map(static fn ($p) => $p['nombre'] . ' ' . Tablero::pesos($p['importe']) . ' (' . round($p['pct']) . ' %)', $partes))) ?>">
                    <?php foreach ($partes as $p): ?>
                        <span class="tb-seg-<?= (int) $p['i'] ?>" style="flex: <?= number_format($p['pct'], 2, '.', '') ?> 1 0" title="<?= e($p['nombre'] . ': ' . Tablero::pesos($p['importe'])) ?>"><?= $p['pct'] >= 12 ? round($p['pct']) . ' %' : '' ?></span>
                    <?php endforeach; ?>
                </div>
                <ul class="tb-ley-lista">
                    <?php foreach ($partes as $p): ?>
                        <li><i class="tb-seg-<?= (int) $p['i'] ?>"></i><span><?= e($p['nombre']) ?></span><span class="num muted"><?= e(Tablero::corto($p['importe'])) ?> · <?= round($p['pct']) ?> %</span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php foreach ($tb['extras'] as $x): ?>
    <section class="tb-fila"><?= View::render($x['vista'], ['tb' => $tb], null) ?></section>
<?php endforeach; ?>


<details class="tb-menu"<?= $v === null && $tb['tiles'] === [] ? ' open' : '' ?>>
    <summary>Todo el menú</summary>
    <?php foreach (Menu::grupos() as $grupo => $items): ?>
        <h2><?= e(Menu::nombreGrupo($grupo)) ?></h2>
        <div class="tiles">
            <?php foreach ($items as $o): ?>
                <a class="tile" href="<?= e(url($o['ruta'])) ?>"><span class="tile-title"><?= e($o['texto']) ?></span></a>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</details>
</div>
</div>
<script src="<?= e(asset('assets/tablero.js')) ?>" defer></script>
