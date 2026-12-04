<?php
/** @var array<string,mixed> $datos */
// Módulos agrupados (D-166, D-167): cada uno se vende por separado; los que dicen «necesita…» solo andan con el otro prendido.
?>
<input type="hidden" name="modulos_enviados" value="1">
<?php foreach (\App\Core\Modulos::porGrupo() as $grupo => $mods): ?>
    <h3 class="modulos-grupo"><?= e($grupo) ?></h3>
    <div class="grid-2">
    <?php foreach ($mods as $k => $m): ?>
        <label><input type="checkbox" name="modulos[<?= e($k) ?>]" value="1" <?= !empty($datos['modulos'][$k]) ? 'checked' : '' ?>> <?= e($m['nombre']) ?>
            <?php if (isset($m['requiere'])): ?><small class="muted">(necesita «<?= e(trim((string) preg_replace('/\s*\(.*$/', '', \App\Core\Modulos::LISTA[$m['requiere']]['nombre']))) ?>»)</small><?php endif; ?></label>
    <?php endforeach; ?>
    </div>
<?php endforeach; ?>
