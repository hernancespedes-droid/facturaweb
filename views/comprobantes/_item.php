<?php
/** Un ítem de la grilla del comprobante (0.82.0, D-212). Lo usan form.php y la plantilla de comprobante.js.
 * @var int|string $i  @var array<string,mixed> $it  @var string $alicCod  @var float $alicPct */
$cod = (string) ($it['articulo'] ?? '');
$desc = (string) ($it['descripcion'] ?? '');
$txt = (string) ($it['texto'] ?? '');
?>
<tr data-renglon>
    <td class="it-n" data-it-n></td>
    <td data-label="Artículo" class="it-cod"><span data-v-articulo><?= e($cod) ?></span>
        <input type="hidden" name="items[<?= $i ?>][articulo]" value="<?= e($cod) ?>" data-articulo></td>
    <td data-label="Descripción" class="it-desc"><span data-v-descripcion><?= e($desc) ?></span><small class="it-texto muted pre-linea" data-v-texto><?= e($txt) ?></small>
        <input type="hidden" name="items[<?= $i ?>][descripcion]" value="<?= e($desc) ?>" data-descripcion>
        <input type="hidden" name="items[<?= $i ?>][texto]" value="<?= e($txt) ?>" data-texto>
        <small data-reserva-estado hidden></small></td>
    <td data-label="Cant." class="num it-cant"><button type="button" class="paso" data-paso="-1" tabindex="-1" aria-label="Uno menos">−</button><input name="items[<?= $i ?>][cantidad]" value="<?= e((string) ($it['cantidad'] ?? '')) ?>" inputmode="decimal" data-decimales="3" data-cantidad aria-label="Cantidad"><button type="button" class="paso" data-paso="1" tabindex="-1" aria-label="Uno más">+</button></td>
    <td data-label="Precio" class="num it-precio"><input name="items[<?= $i ?>][precio]" value="<?= e((string) ($it['precio'] ?? '')) ?>" inputmode="decimal" data-decimales="4" data-precio aria-label="Precio"></td>
    <td data-label="IVA" class="num it-iva"><span data-v-alicuota><?= $alicCod !== '' ? e(numero($alicPct) . ' %') : '' ?></span>
        <input type="hidden" name="items[<?= $i ?>][alicuota]" value="<?= e($alicCod) ?>" data-alicuota data-pct="<?= e($alicPct) ?>"></td>
    <td data-label="Importe" class="num nw it-importe" data-importe>—</td>
    <td class="it-acciones nw"><button type="button" class="btn btn-ghost btn-sm" data-editar aria-label="Corregir el ítem" title="Corregir (vuelve al renglón de carga)">✎</button><button type="button" class="btn btn-ghost btn-sm" data-quitar aria-label="Quitar el ítem" title="Quitar">✕</button></td>
</tr>
