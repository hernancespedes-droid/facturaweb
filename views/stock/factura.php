<?php /** @var bool $disponible */ ?>
<div class="page-head">
    <div><p class="eyebrow">Stock</p><h1>Ingreso desde la factura del proveedor</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/stock/ajuste')) ?>">Ingreso a mano</a></div>
</div>
<?php if (!$disponible): ?>
    <div class="alerta alerta-info">La lectura con IA no está activada en esta instalación. Se activa con la sección <code>ia</code> de la configuración
        (la misma que «Facturar desde una foto»). Mientras tanto, el stock se carga con «Ingreso a mano».</div>
<?php else: ?>
<form method="post" action="<?= e(url('/stock/desde-factura')) ?>" enctype="multipart/form-data" class="card form-grid" data-stock-factura data-enter="enviar"><?= csrf_field() ?>
    <p class="small muted field-ancho">Sacale una foto a la factura (o al remito) del proveedor, o subí la imagen o el PDF que te mandó. La IA lee el proveedor, el número
        y cada renglón (código, descripción, cantidad y precio) y te los muestra en una grilla para que elijas <b>tu</b> artículo de cada uno y controles
        cantidades y costos <b>antes</b> de cargar nada. Lo que elijas se recuerda para la próxima factura de ese proveedor. El archivo no se guarda.</p>
    <div class="field field-ancho">
        <span>Foto, imagen o PDF de la factura (si son varias hojas, elegilas todas: hasta 5)</span>
        <div class="foto-opciones">
            <label class="btn foto-boton">Sacar foto<input type="file" accept="image/*" capture="environment" data-factura-camara aria-label="Sacar una foto de la factura"></label>
            <label class="btn btn-ghost foto-boton">Elegir archivo<input type="file" name="archivos[]" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf,.pdf" multiple data-factura-archivos aria-label="Elegir la imagen o el PDF de la factura"></label>
        </div>
        <small class="muted">En el celular, «Sacar foto» abre la cámara (podés sacar una por hoja); «Elegir archivo» abre la galería o los archivos (PDF que te llegó por mail o WhatsApp).</small>
    </div>
    <ul class="factura-archivos field-ancho" data-factura-lista hidden></ul>
    <div class="acciones field-ancho">
        <button class="btn" type="submit" data-factura-enviar disabled>Leer la factura</button>
        <span class="muted small" data-factura-leyendo hidden>Leyendo la factura… puede tardar hasta un minuto.</span>
    </div>
</form>
<?php endif; ?>
<script src="<?= e(asset('assets/stock-factura.js')) ?>" defer></script>
