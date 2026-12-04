<?php
/**
 * Stock → Cargar stock desde una imagen (0.74.0, D-174…D-177).
 * @var bool $disponible @var array $depositos @var int $principal @var bool $activo @var ?array $lote @var array<int,array<string,mixed>> $ultimas
 */
use App\Modules\Stock\StockImagenService as S;
?>
<div class="page-head">
    <div><p class="eyebrow">Stock</p><h1>Cargar stock desde una imagen</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/stock/ajuste')) ?>">Cargar a mano</a></div>
</div>
<?php if (!$activo): ?><p class="alerta alerta-info">El control de stock está apagado en Parámetros: los movimientos se registran igual, pero no se controlan al vender.</p><?php endif; ?>
<?php if ($lote !== null): ?>
<p class="alerta alerta-info">Tenés una carga sin terminar (<?= e((string) $lote['nombre']) ?>, <?= count($lote['filas']) ?> renglones).
    <a class="btn btn-sm" href="<?= e(url('/stock/desde-imagen/revisar')) ?>">Seguir revisando</a></p>
<?php endif; ?>
<?php if (!$disponible): ?>
<p class="alerta alerta-error">La lectura con IA todavía no está activada en esta instalación. Pedíselo a O&amp;S por Ayuda → Soporte.</p>
<?php else: ?>
<form method="post" action="<?= e(url('/stock/desde-imagen')) ?>" enctype="multipart/form-data" class="card form-grid" id="form-stock-imagen" data-stock-imagen><?= csrf_field() ?>
    <h2 class="field-ancho">La imagen</h2>
    <p class="small muted field-ancho">Sacale una foto al remito, a la factura, a la nota de pedido o a la planilla de conteo (derecha, de cerca y con buena luz), o subí el PDF.
        Si tiene varias páginas, elegí todas juntas (hasta 5). La IA lee los artículos y las cantidades y te muestra cada renglón con el artículo que le corresponde
        para que lo <b>revises antes</b> de mover el stock. La imagen no se guarda.</p>
    <div class="toolbar field-ancho">
        <label class="btn">Sacar una foto<input type="file" name="archivos[]" accept="image/*" capture="environment" hidden data-img-camara></label>
        <label class="btn btn-ghost">Elegir fotos o PDF<input type="file" name="archivos[]" accept="image/jpeg,image/png,image/webp,application/pdf" multiple hidden data-img-archivos></label>
    </div>
    <ul class="subir-elegidos field-ancho" data-img-lista hidden></ul>
    <label class="field"><span>Qué es</span><select name="modo"><?php foreach (S::MODOS as $k => $t): ?><option value="<?= $k ?>"><?= e($t) ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Depósito</span><select name="deposito"><?php foreach ($depositos as $d): ?>
        <option value="<?= (int) $d['id'] ?>" <?= (int) $d['id'] === $principal ? 'selected' : '' ?>><?= e($d['nombre']) ?></option><?php endforeach; ?></select></label>
    <div class="acciones field-ancho"><button class="btn" type="submit" data-img-enviar disabled>Leer la imagen</button>
        <small class="muted" hidden data-img-leyendo>Leyendo… puede tardar unos segundos.</small></div>
</form>
<script src="<?= e(asset('assets/stock-imagen.js')) ?>" defer></script>
<?php endif; ?>

<?php if ($ultimas !== []): ?>
<h2>Últimas cargas desde una imagen</h2>
<div class="table-wrap"><table class="table table-cards">
    <thead><tr><th>Fecha</th><th>Imagen</th><th>Qué</th><th>Depósito</th><th class="num">Renglones</th><th>Usuario</th></tr></thead>
    <tbody><?php foreach ($ultimas as $u): ?>
        <tr><td data-label="Fecha" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $u['creado_en']))) ?></td>
            <td data-label="Imagen"><?= e((string) $u['nombre']) ?><?php if ((string) $u['motivo'] !== ''): ?><br><small class="muted"><?= e((string) $u['motivo']) ?></small><?php endif; ?></td>
            <td data-label="Qué"><?= $u['modo'] === 'CONTEO' ? 'Conteo' : 'Ingreso' ?></td>
            <td data-label="Depósito"><?= e((string) ($u['deposito'] ?? '')) ?></td>
            <td data-label="Renglones" class="num"><?= (int) $u['renglones'] ?></td>
            <td data-label="Usuario"><?= e((string) ($u['usuario'] ?? '')) ?></td></tr>
    <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
