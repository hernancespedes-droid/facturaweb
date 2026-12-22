<?php /** @var array<int,array<string,mixed>> $filas */ ?>
<div class="page-head"><div><p class="eyebrow">Mails a clientes</p><h1>No quieren recibir</h1>
    <p class="muted">A estos mails no les llegan las novedades. Las facturas y los recibos les siguen llegando igual.</p></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/mails-clientes')) ?>">Volver</a></div></div>
<form method="post" action="<?= e(url('/mails-clientes/bajas')) ?>" class="toolbar"><?= csrf_field() ?>
    <input type="email" name="mail" required placeholder="cliente@mail.com" aria-label="Mail" class="mc-prueba"><button class="btn btn-ghost">Agregar a mano</button></form>
<?php if ($filas === []): ?><p class="muted vacio">Nadie pidió la baja.</p><?php else: ?>
<div class="table-wrap"><table class="table table-cards">
    <thead><tr><th>Mail</th><th>Cliente</th><th>Desde</th><th>Cómo</th><th></th></tr></thead>
    <tbody><?php foreach ($filas as $b): ?><tr>
        <td data-label="Mail"><?= e((string) $b['mail']) ?></td><td data-label="Cliente"><?= e((string) $b['razon_social']) ?></td>
        <td data-label="Desde" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $b['creado_en']))) ?></td><td data-label="Cómo"><?= $b['origen'] === 'L' ? 'Lo pidió desde el mail' : 'Cargado a mano' ?></td>
        <td><form method="post" action="<?= e(url('/mails-clientes/bajas/quitar')) ?>" data-confirmar="¿Volver a mandarle? Hacelo solo si te lo pidió."><?= csrf_field() ?>
            <input type="hidden" name="mail" value="<?= e((string) $b['mail']) ?>"><button class="btn btn-ghost btn-sm">Volver a mandarle</button></form></td>
    </tr><?php endforeach; ?></tbody>
</table></div><?php endif; ?>
