<?php
/**
 * Revisar: cómo llega, a quién va, mail de prueba y enviar.
 * @var array<string,mixed> $envio @var array<string,mixed> $quienes ver Destinatarios::buscar @var string $html @var string $asunto @var string $mailPrueba @var bool $configurado @var int $dirs
 */
$id = (int) $envio['id'];
$fuera = array_fill_keys($envio['excluidos'], true);
$adjuntos = array_filter($envio['archivos'], static fn (array $a): bool => $a['clase'] === 'A');
$conPeriodo = $envio['destino'] === 'F';
?>
<div class="page-head"><div><p class="eyebrow">Mails a clientes</p><h1>Revisar y enviar</h1></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/mails-clientes/' . $id . '/editar')) ?>">Modificar</a>
        <form method="post" action="<?= e(url('/mails-clientes/' . $id . '/accion')) ?>" data-confirmar="¿Eliminar este borrador?"><?= csrf_field() ?><button class="btn btn-ghost" name="accion" value="eliminar">Eliminar</button></form></div></div>
<?php if (!$configurado): ?><div class="alerta alerta-warn">Todavía no está cargada la casilla de salida: no se puede enviar. Pedile a O&amp;S que la configure.</div><?php endif; ?>

<section class="card">
    <h2>Así va a llegar</h2>
    <p><span class="muted">Asunto:</span> <b><?= e($asunto) ?></b></p>
    <iframe class="mc-previa" title="Vista previa del mail" sandbox="" srcdoc="<?= e($html) ?>"></iframe>
    <?php if ($adjuntos !== []): ?><p class="small">Adjuntos: <?php foreach (array_values($adjuntos) as $i => $a): ?><?= $i > 0 ? ' · ' : '' ?><a href="<?= e(url('/mails-clientes/' . $id . '/archivo/' . (int) $a['id'])) ?>" target="_blank" rel="noopener"><?= e((string) $a['nombre']) ?></a><?php endforeach; ?></p><?php endif; ?>
</section>

<form method="post" action="<?= e(url('/mails-clientes/' . $id . '/enviar')) ?>" data-mails-enviar><?= csrf_field() ?>
    <input type="hidden" name="excluidos" value="<?= e((string) json_encode($envio['excluidos'])) ?>"><input type="hidden" name="esperados" value="<?= $dirs ?>">
    <section class="card">
        <h2>Probalo primero</h2>
        <div class="toolbar"><input type="email" name="mail_prueba" value="<?= e($mailPrueba) ?>" placeholder="tu@mail.com" aria-label="Mail para la prueba" class="mc-prueba">
            <button class="btn btn-ghost" type="submit" formaction="<?= e(url('/mails-clientes/' . $id . '/prueba')) ?>"<?= $configurado ? '' : ' disabled' ?>>Mandarme una prueba</button></div>
    </section>
    <section class="card">
        <h2><?= $conPeriodo ? 'Clientes facturados del ' . e(fecha($envio['desde'])) . ' al ' . e(fecha($envio['hasta'])) : 'Todos los clientes activos' ?></h2>
        <?php if ($quienes['clientes'] === []): ?>
            <p class="muted">No hay ningún cliente con mail <?= $conPeriodo ? 'facturado en ese período' : 'cargado' ?>. <a href="<?= e(url('/mails-clientes/' . $id . '/editar')) ?>">Cambiar a quién</a></p>
        <?php else: ?>
        <div class="toolbar"><button type="button" class="btn btn-ghost btn-sm" data-mails-todos="1">Marcar todos</button><button type="button" class="btn btn-ghost btn-sm" data-mails-todos="0">Desmarcar todos</button></div>
        <div class="table-wrap"><table class="table table-cards">
            <thead><tr><th>Enviar</th><th>Cliente</th><th>Mail</th><?php if ($conPeriodo): ?><th>Última factura</th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($quienes['clientes'] as $c): ?>
                <tr><td data-label="Enviar"><input type="checkbox" data-mails-cliente="<?= $c['codigo'] ?>" data-mails="<?= e(implode(' ', $c['mails'])) ?>" aria-label="Enviar a <?= e($c['nombre']) ?>"<?= isset($fuera[$c['codigo']]) ? '' : ' checked' ?>></td>
                    <td data-label="Cliente"><?= e($c['nombre']) ?></td><td data-label="Mail"><?= e(implode('; ', $c['mails'])) ?></td>
                    <?php if ($conPeriodo): ?><td data-label="Última factura" class="nw"><?= e(fecha($c['ultima'])) ?></td><?php endif; ?></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?php if ($quienes['sin_mail'] !== []): ?><details class="mc-fuera"><summary><?= count($quienes['sin_mail']) ?> sin mail en la ficha: no les llega</summary>
            <p class="small"><?php foreach ($quienes['sin_mail'] as $i => $c): ?><?= $i > 0 ? ' · ' : '' ?><a href="<?= e(url('/clientes/' . $c['codigo'])) ?>"><?= e($c['nombre']) ?></a><?php endforeach; ?></p></details><?php endif; ?>
        <?php if ($quienes['bajas'] !== []): ?><details class="mc-fuera"><summary><?= count($quienes['bajas']) ?> pidieron no recibir más</summary>
            <p class="small"><?= e(implode(' · ', array_map(static fn (array $c): string => $c['nombre'] . ' (' . $c['mail'] . ')', $quienes['bajas']))) ?></p></details><?php endif; ?>
    </section>
    <?php if ($quienes['clientes'] !== []): ?>
    <div class="acciones"><button class="btn" type="submit" data-mails-boton data-confirmar-boton="¿Enviar?"<?= $configurado ? '' : ' disabled data-sin-casilla' ?>>Enviar a <?= $dirs ?></button>
        <small class="muted">Sale un mail por dirección: nadie ve a los demás. Hasta <?= \App\Modules\MailsClientes\EnviosService::porHora() ?> por hora.</small></div>
    <?php endif; ?>
</form>
<script src="<?= e(asset('assets/mails-clientes.js')) ?>" defer></script>
