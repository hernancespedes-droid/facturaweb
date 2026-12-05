<?php
/**
 * Artículos → Lista de precios del proveedor (0.80.0, D-197…D-199).
 * @var bool $conIa @var ?array $lote @var array<int,array<string,mixed>> $ultimas @var string[] $proveedores
 */
?>
<div class="page-head">
    <div><p class="eyebrow">Maestros</p><h1>Lista de precios del proveedor</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/articulos/actualizacion')) ?>">Actualización de precios</a></div>
</div>
<?php if ($lote !== null): ?>
<p class="alerta alerta-info">Tenés una lista sin terminar (<?= e((string) $lote['nombre']) ?>, <?= count($lote['filas']) ?> renglones).
    <a class="btn btn-sm" href="<?= e(url('/articulos/lista-proveedor/revisar')) ?>">Seguir revisando</a></p>
<?php endif; ?>
<form method="post" action="<?= e(url('/articulos/lista-proveedor')) ?>" enctype="multipart/form-data" class="card" data-lista-subir><?= csrf_field() ?>
    <h2 class="field-ancho">La lista</h2>
    <p class="small muted field-ancho">Subí la lista que te mandó el proveedor. Un <b>Excel o CSV</b> con una fila de títulos (Código, Descripción, Precio) se lee al instante y
        <b>no gasta lecturas de IA</b>. Un <b>PDF o fotos</b> (hasta 5 páginas juntas) los lee la IA<?= $conIa ? '' : ', que todavía no está habilitada en esta instalación (pedila a O&amp;S)' ?>.
        Después ves cada artículo con su costo actual y el nuevo, y <b>nada cambia hasta que confirmás</b>.</p>
    <div class="toolbar field-ancho">
        <label class="btn">Elegir la lista<input type="file" name="archivos[]" accept=".xlsx,.csv,.txt,application/pdf,image/jpeg,image/png,image/webp" multiple hidden data-lista-archivos></label>
        <label class="btn btn-ghost">Sacar una foto<input type="file" name="archivos[]" accept="image/*" capture="environment" hidden data-lista-camara></label>
    </div>
    <ul class="subir-elegidos field-ancho" data-lista-elegidos hidden></ul>
    <div class="grid-2">
    <label class="field"><span>Proveedor</span><input name="proveedor" maxlength="120" list="lista-proveedores" placeholder="Se recuerda lo que elijas para cada proveedor">
        <datalist id="lista-proveedores"><?php foreach ($proveedores as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?></datalist></label>
    <label class="field"><span>Bonificación de la lista (%)</span><input name="bonificacion" data-decimales="2" inputmode="decimal" placeholder="Ej.: 10 (negativo = recargo)"></label>
    <label class="field"><span>Cotización (si la lista está en dólares)</span><input name="cotizacion" data-decimales="2" inputmode="decimal" placeholder="Vacío = en pesos"></label>
    </div>
    <div class="checks"><label class="check"><input type="checkbox" name="con_iva" value="1"> Los precios de la lista incluyen IVA</label></div>
    <div class="acciones field-ancho"><button class="btn" type="submit" data-lista-enviar disabled>Leer la lista</button>
        <small class="muted" hidden data-lista-leyendo>Leyendo… una lista en PDF puede tardar hasta un minuto.</small></div>
</form>

<?php if ($ultimas !== []): ?>
<h2>Últimas listas aplicadas</h2>
<div class="table-wrap"><table class="table table-cards">
    <thead><tr><th>Fecha</th><th>Lista</th><th class="num">Artículos</th><th>Usuario</th><th>Estado</th></tr></thead>
    <tbody><?php foreach ($ultimas as $u): ?>
        <tr><td data-label="Fecha" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $u['fecha']))) ?></td>
            <td data-label="Lista"><?= e((string) $u['descripcion']) ?></td>
            <td data-label="Artículos" class="num"><?= (int) $u['articulos'] ?></td>
            <td data-label="Usuario"><?= e((string) ($u['usuario'] ?? '')) ?></td>
            <td data-label="Estado"><?= $u['deshecha_en'] ? 'Deshecha' : 'Vigente' ?></td></tr>
    <?php endforeach; ?></tbody>
</table></div>
<p class="small muted">La última vigente se puede deshacer desde <a href="<?= e(url('/articulos/actualizacion')) ?>">Actualización de precios</a>.</p>
<?php endif; ?>
<script src="<?= e(asset('assets/lista-proveedor.js')) ?>" defer></script>
