<?php
/**
 * D-191: impresión automática (después de un cobro con Mercado Pago). Con $auto abre el diálogo de impresión al cargar y, al cerrarlo, vuelve a $volver.
 * Va dentro de <div class="acciones">. @var bool $auto @var ?string $volver @var string $volverTexto
 */
if (empty($volver)) {
    return;
}
?>
<a class="b volver" href="<?= e($volver) ?>" data-volver><?= e($volverTexto ?? 'Listo') ?></a>
<?php if (!empty($auto)): ?>
<script>
(function () {
  var listo = false;
  function volver() { if (!listo) { listo = true; window.location.href = <?= json_encode($volver, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>; } }
  window.addEventListener('afterprint', function () { setTimeout(volver, 300); });
  window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 400); });
})();
</script>
<?php endif; ?>
