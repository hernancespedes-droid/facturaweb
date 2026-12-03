<?php /** @var bool $foto */ ?>
<div class="page-head">
    <div><p class="eyebrow">Facturación · Facturación masiva</p><h1>Pegar lista de clientes</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/facturacion-masiva')) ?>">Volver a las pre-facturas</a></div>
</div>
<p class="small muted">Para la planilla que ya usás: una columna con el nombre de cada empresa (como lo tengas escrito) y otra con el importe del mes. Los títulos pueden estar donde sea.
    En el paso siguiente se reconoce cada cliente por el nombre, se elige qué columna es el importe y el artículo, y revisás todo en una grilla <b>antes</b> de armar las pre-facturas.
    El mail de cada factura sale de la ficha del cliente.</p>

<?php if ($foto): ?>
<form method="post" action="<?= e(url('/facturacion-masiva/foto')) ?>" enctype="multipart/form-data" class="card form-grid" id="foto" data-masiva-foto><?= csrf_field() ?>
    <h2 class="field-ancho">Desde una foto</h2>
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

<form method="post" action="<?= e(url('/facturacion-masiva/pegar')) ?>" enctype="multipart/form-data" class="card form-grid" id="form-masiva-pegar" data-enter="enviar"><?= csrf_field() ?>
    <label class="field field-ancho"><span>Pegá acá las filas copiadas del Excel</span>
        <textarea name="texto" rows="12" placeholder="Seleccioná en el Excel desde la columna de las empresas hasta la del importe (Ctrl+C) y pegala acá (Ctrl+V)." data-masiva-pegado></textarea>
        <small class="muted">Se puede copiar todo el bloque, con las columnas del medio y los títulos: después elegís qué columna es cada cosa.</small></label>
    <label class="field"><span>…o subí la planilla (.xlsx, .csv o .txt)</span>
        <input type="file" name="archivo" accept=".xlsx,.csv,.txt,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"></label>
    <div class="acciones"><button class="btn" type="submit">Seguir: revisar la lista</button></div>
</form>
