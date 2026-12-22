<?php
/**
 * Armar el mail: texto, imagen, adjuntos y a quién.
 * @var array<string,mixed>|null $envio lo guardado (con sus archivos) @var array<string,mixed> $v @var array<string,string> $errores
 */
use App\Modules\MailsClientes\ArmadorMail;

$err = static fn (string $k): string => isset($errores[$k]) ? '<small class="field-error">' . e($errores[$k]) . '</small>' : '';
$val = static fn (string $k): string => e((string) ($v[$k] ?? ''));
$tildado = static fn (string $k): string => (string) ($v[$k] ?? '') === '1' ? ' checked' : '';
$accion = $envio === null ? '/mails-clientes/nuevo' : '/mails-clientes/' . (int) $envio['id'] . '/editar';
$archivos = $envio['archivos'] ?? [];
$imagen = array_values(array_filter($archivos, static fn (array $a): bool => $a['clase'] === 'I'))[0] ?? null;
$adjuntos = array_filter($archivos, static fn (array $a): bool => $a['clase'] === 'A');
$urlArchivo = static fn (array $a): string => url('/mails-clientes/' . (int) $envio['id'] . '/archivo/' . (int) $a['id']);
$todos = ($v['destino'] ?? 'F') === 'T';
?>
<div class="page-head"><div><p class="eyebrow">Mails a clientes</p><h1><?= $envio === null ? 'Nuevo mail' : 'Modificar el mail' ?></h1>
    <p class="muted">Nada sale todavía: en el paso siguiente lo ves como va a llegar, elegís a quién y podés mandarte una prueba.</p></div></div>
<?php if ($errores !== []): ?><div class="alerta alerta-error" role="alert"><?= e($errores['general'] ?? 'Revisá los campos marcados.') ?>
    <?php if (!isset($errores['general'])): ?> Si habías elegido una imagen o un adjunto, elegilo de nuevo.<?php endif; ?></div><?php endif; ?>

<form method="post" action="<?= e(url($accion)) ?>" enctype="multipart/form-data" class="form mc-form" data-mails-form><?= csrf_field() ?>
    <section class="card">
        <h2>1. Qué les mandás</h2>
        <label class="field"><span>Asunto</span><input name="asunto" value="<?= $val('asunto') ?>" maxlength="150" required placeholder="Ej.: Ofertas de fin de año"><?= $err('asunto') ?></label>
        <label class="field"><span>Texto</span><textarea name="texto" rows="8" maxlength="10000" placeholder="Hola <?= e(ArmadorMail::NOMBRE) ?>:&#10;&#10;Te contamos las novedades de este mes…"><?= $val('texto') ?></textarea>
            <small class="muted">Donde escribas <b><?= e(ArmadorMail::NOMBRE) ?></b> sale el nombre de cada uno. Los enlaces (https://…) quedan para tocar.</small><?= $err('texto') ?></label>
        <div class="mc-imagen">
            <div class="field"><span>Imagen que se ve adentro del mail</span>
                <div class="toolbar"><label class="btn btn-ghost">Elegir imagen<input type="file" name="imagen" accept="image/jpeg,image/webp,image/png" class="mc-archivo" data-mails-imagen></label>
                    <span class="small muted" data-mails-imagen-nombre aria-live="polite">JPG, WEBP o PNG</span></div><?= $err('imagen') ?></div>
            <img alt="La imagen elegida" class="mc-miniatura" data-mails-miniatura <?= $imagen !== null ? 'src="' . e($urlArchivo($imagen)) . '"' : 'hidden' ?>>
            <?php if ($imagen !== null): ?><label class="field-inline"><input type="checkbox" name="quitar[]" value="<?= (int) $imagen['id'] ?>"> Quitar la imagen</label><?php endif; ?>
            <label class="field"><span>Dónde va</span><select name="imagen_abajo"><option value="0">Arriba del texto</option><option value="1"<?= (string) ($v['imagen_abajo'] ?? '') === '1' ? ' selected' : '' ?>>Abajo del texto</option></select></label>
        </div>
        <div class="field"><span>Documentos adjuntos (opcional)</span>
            <?php foreach ($adjuntos as $a): ?><p class="small mc-adjunto"><a href="<?= e($urlArchivo($a)) ?>" target="_blank" rel="noopener"><?= e((string) $a['nombre']) ?></a>
                <label class="field-inline"><input type="checkbox" name="quitar[]" value="<?= (int) $a['id'] ?>"> Quitar</label></p><?php endforeach; ?>
            <input type="file" name="adjuntos[]" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.webp" aria-label="Documentos adjuntos">
            <small class="muted">PDF, Word, Excel o imágenes, hasta 5 MB entre todos.</small><?= $err('adjuntos') ?></div>
    </section>

    <section class="card" data-mails-destino>
        <h2>2. A quién</h2>
        <div class="mc-opciones" role="radiogroup" aria-label="A quién">
            <label class="field-inline"><input type="radio" name="destino" value="F"<?= $todos ? '' : ' checked' ?>> Solo a los que les facturé en un período</label>
            <label class="field-inline"><input type="radio" name="destino" value="T"<?= $todos ? ' checked' : '' ?>> A todos los clientes activos</label>
        </div>
        <div data-mails-periodo<?= $todos ? ' hidden' : '' ?>>
            <div class="grid-2">
                <label class="field"><span>Desde</span><input name="desde" value="<?= $val('desde') ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric"></label>
                <label class="field"><span>Hasta</span><input name="hasta" value="<?= $val('hasta') ?>" placeholder="dd/mm/aaaa" data-fecha inputmode="numeric"></label>
            </div><?= $err('desde') ?>
            <label class="field-inline"><input type="checkbox" name="con_presupuestos" value="1"<?= $tildado('con_presupuestos') ?>> También a los que tienen un presupuesto en ese período</label>
        </div>
        <p class="small muted">Se usa el mail para las facturas de la ficha del cliente (si no tiene, el de resúmenes). En el paso siguiente podés sacar a los que no quieras.</p>
    </section>

    <section class="card">
        <h2>3. Detalles</h2>
        <label class="field"><span>Las respuestas llegan a (opcional)</span><input name="responder_a" type="email" value="<?= $val('responder_a') ?>" maxlength="150" placeholder="ventas@tuempresa.com"><?= $err('responder_a') ?></label>
        <label class="field-inline"><input type="checkbox" name="publicidad" value="1"<?= $tildado('publicidad') ?>> Agregar «Publicidad:» al asunto</label>
        <p class="small muted">Marcalo si es publicidad y no te dieron permiso para mandársela: la norma argentina pide avisarlo en el asunto. El enlace para no recibir más va siempre al pie.</p>
    </section>
    <div class="acciones"><button class="btn" type="submit">Guardar y revisar</button>
        <a class="btn btn-ghost" href="<?= e(url('/mails-clientes' . ($envio !== null ? '/' . (int) $envio['id'] : ''))) ?>">Volver</a></div>
</form>
<script src="<?= e(asset('assets/mails-clientes.js')) ?>" defer></script>
