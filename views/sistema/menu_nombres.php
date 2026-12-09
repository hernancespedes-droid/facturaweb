<?php
/** @var array<string,array<string,string>> $lista grupo => [clave => nombre original] */
/** @var array{opciones:array<string,string>,grupos:array<string,string>} $todos */
/** @var array{opciones:array<string,string>,grupos:array<string,string>}|null $cliente */
/** @var string $host */
/** @var array<string,string> $instalaciones */
/** @var string $versionClientes */
// Nombres del menú (0.84.0, D-218): para todos los clientes o, eligiendo uno, solo para él (gana sobre «para todos»).
$paraUno = $cliente !== null;
$viejos = $versionClientes !== '' && version_compare($versionClientes, '0.84.0', '<');
$fila = static function (string $name, string $original, string $todosTxt, string $valor) use ($paraUno): string {
    $hereda = $paraUno && $todosTxt !== '' ? $todosTxt : $original;
    $h = '<div class="mn-fila' . ($valor !== '' ? ' mn-cambiado' : '') . '" data-mn-fila data-mn-buscar="' . e(mb_strtolower($original . ' ' . $todosTxt . ' ' . $valor)) . '">';
    $h .= '<div class="mn-original"><span>' . e($original) . '</span>';
    if ($paraUno && $todosTxt !== '') {
        $h .= '<small class="muted">Para todos: «' . e($todosTxt) . '»</small>';
    }
    $h .= '</div>';
    $h .= '<input name="' . e($name) . '" value="' . e($valor) . '" placeholder="' . e($hereda) . '" maxlength="' . \App\Modules\Sistema\NombresMenu::LARGO . '" aria-label="Nombre nuevo para «' . e($original) . '»" autocomplete="off">';
    $h .= '<button type="button" class="btn btn-ghost btn-sm mn-volver" data-mn-volver title="Volver a «' . e($hereda) . '»">↺ <span>' . ($paraUno && $todosTxt !== '' ? 'Como todos' : 'Original') . '</span></button>';
    return $h . '</div>';
};
$propios = $paraUno ? $cliente : $todos;
?>
<div class="page-head">
    <div>
        <p class="eyebrow">Sistema</p>
        <h1>Nombres del menú</h1>
        <p class="muted">Si a un cliente no le gusta cómo se llama una opción, escribí acá el nombre que prefiera. Solo cambia el nombre que ve en el menú y en el inicio: la pantalla y los permisos siguen iguales. Vacío = el nombre original.</p>
    </div>
</div>

<?php if ($viejos): ?>
    <div class="alerta alerta-warn" role="status">Los clientes están en la versión <?= e($versionClientes) ?>: los nombres nuevos se van a ver cuando les pases la 0.84.0 con «Pasar a clientes». Lo que guardes ahora queda listo.</div>
<?php endif; ?>

<form method="get" action="<?= e(url('/sistema/menu-nombres')) ?>" class="card mn-quien" data-mn-quien>
    <label class="field"><span>¿Para quién son los nombres?</span>
        <select name="host">
            <option value="">Para todos los clientes</option>
            <?php foreach ($instalaciones as $h => $nombre): ?>
                <option value="<?= e($h) ?>" <?= $h === $host ? 'selected' : '' ?>>Solo para <?= e($nombre) ?> (<?= e($h) ?>)</option>
            <?php endforeach; ?>
        </select>
    </label>
    <noscript><button class="btn btn-ghost">Ver</button></noscript>
    <p class="small muted"><?= $paraUno
        ? 'Lo que escribas acá vale solo para este cliente y gana sobre los nombres «para todos». Vacío = usa el de todos.'
        : 'Lo que escribas acá lo ven todos los clientes (y este sitio). Si un cliente quiere otro nombre, elegilo arriba.' ?></p>
</form>

<form method="post" action="<?= e(url('/sistema/menu-nombres')) ?>" class="form mn-form" data-mn-form>
    <?= csrf_field() ?>
    <input type="hidden" name="host" value="<?= e($host) ?>">
    <div class="mn-barra">
        <input type="search" placeholder="Buscar una opción…" data-mn-buscador aria-label="Buscar una opción del menú">
        <span class="small muted" data-mn-cuenta></span>
        <button class="btn">Guardar</button>
    </div>
    <?php foreach ($lista as $grupo => $items): ?>
        <section class="card mn-grupo" data-mn-grupo>
            <h2 class="mn-titulo">Grupo</h2>
            <?= $fila('grupos[' . $grupo . ']', $grupo, $paraUno ? (string) ($todos['grupos'][$grupo] ?? '') : '', (string) ($propios['grupos'][$grupo] ?? '')) ?>
            <h3 class="mn-titulo">Opciones</h3>
            <?php foreach ($items as $k => $original): ?>
                <?= $fila('opciones[' . $k . ']', $original, $paraUno ? (string) ($todos['opciones'][$k] ?? '') : '', (string) ($propios['opciones'][$k] ?? '')) ?>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    <div class="actions"><button class="btn">Guardar</button></div>
</form>
<script src="<?= e(asset('assets/menu-nombres.js')) ?>" defer></script>
