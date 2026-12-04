<div class="page-head">
    <div><p class="eyebrow">Facturación · Facturación masiva</p><h1>Pegar lista de clientes</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/facturacion-masiva')) ?>">Volver a las pre-facturas</a></div>
</div>
<p class="small muted">Para la planilla que ya usás: una columna con el nombre de cada empresa (como lo tengas escrito) y otra con el importe del mes. Los títulos pueden estar donde sea.
    En el paso siguiente se reconoce cada cliente por el nombre, se elige qué columna es el importe y el artículo, y revisás todo en una grilla <b>antes</b> de armar las pre-facturas.
    El mail de cada factura sale de la ficha del cliente.</p>


<form method="post" action="<?= e(url('/facturacion-masiva/pegar')) ?>" enctype="multipart/form-data" class="card form-grid" id="form-masiva-pegar" data-enter="enviar"><?= csrf_field() ?>
    <label class="field field-ancho"><span>Pegá acá las filas copiadas del Excel</span>
        <textarea name="texto" rows="12" placeholder="Seleccioná en el Excel desde la columna de las empresas hasta la del importe (Ctrl+C) y pegala acá (Ctrl+V)." data-masiva-pegado></textarea>
        <small class="muted">Se puede copiar todo el bloque, con las columnas del medio y los títulos: después elegís qué columna es cada cosa.</small></label>
    <label class="field"><span>…o subí la planilla (.xlsx, .csv o .txt)</span>
        <input type="file" name="archivo" accept=".xlsx,.csv,.txt,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"></label>
    <div class="acciones"><button class="btn" type="submit">Seguir: revisar la lista</button></div>
</form>
