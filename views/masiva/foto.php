<?php /** @var bool $disponible */ ?>
<div class="page-head">
    <div><p class="eyebrow">Facturación · Facturación masiva</p><h1>Facturar desde una foto</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/facturacion-masiva')) ?>">Ver las pre-facturas</a></div>
</div>
<?php if (!$disponible): ?>
<p class="alerta alerta-error">La lectura de fotos todavía no está activada en esta instalación. Pedíselo a O&amp;S por Ayuda → Soporte.</p>
<?php else: ?>
<form method="post" action="<?= e(url('/facturacion-masiva/foto')) ?>" enctype="multipart/form-data" class="card form-grid" id="foto" data-masiva-foto><?= csrf_field() ?>
    <h2 class="field-ancho">La foto de la lista</h2>
    <p class="small muted field-ancho">Sacale una foto a la lista (anotada a mano, impresa o en pantalla): cliente, lo que se hizo e importe. La lee la IA y la deja en la misma grilla,
        con el concepto de cada cliente, para que elijas el cliente y controles cada importe <b>antes</b> de armar nada. La foto no se guarda.</p>
    <label class="field"><span>Foto o captura (JPG, PNG o WEBP)</span>
        <input type="file" name="foto" accept="image/jpeg,image/png,image/webp,image/gif" capture="environment" required data-foto-archivo></label>
    <img class="foto-vista" alt="Vista previa de la foto" hidden data-foto-vista>
    <div class="acciones"><button class="btn" type="submit" data-foto-enviar>Leer la foto</button>
        <small class="muted" hidden data-foto-leyendo>Leyendo la foto… puede tardar unos segundos.</small></div>
</form>
<script src="<?= e(asset('assets/masiva-foto.js')) ?>" defer></script>
<?php endif; ?>
