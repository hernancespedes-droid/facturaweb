<?php
/** @var array<int,array<string,mixed>> $filas @var bool $configurado */
use App\Modules\MailsClientes\EnviosService as S;

$pill = ['B' => '', 'E' => 'badge-warn', 'P' => 'badge-warn', 'T' => 'badge-ok', 'X' => 'badge-off'];
?>
<div class="page-head">
    <div><p class="eyebrow">Clientes</p><h1>Mails a clientes</h1>
        <p class="muted">Novedades, ofertas o avisos con una imagen, a todos los clientes o a los que les facturaste en un período.</p></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/mails-clientes/bajas')) ?>">No quieren recibir</a>
        <a class="btn" href="<?= e(url('/mails-clientes/nuevo')) ?>">Nuevo mail</a></div>
</div>
<?php if (!$configurado): ?><div class="alerta alerta-warn">Todavía no está cargada la casilla de salida: podés preparar los mails, pero no enviarlos. Pedile a O&amp;S que la configure.</div><?php endif; ?>
<?php if ($filas === []): ?>
    <p class="muted vacio">Todavía no mandaste ninguno. Empezá con «Nuevo mail».</p>
<?php else: ?>
<div class="table-wrap"><table class="table table-cards">
    <thead><tr><th>Creado</th><th>Asunto</th><th>A quién</th><th>Estado</th><th class="num">Enviados</th><th class="num">No salieron</th><th>Usuario</th></tr></thead>
    <tbody><?php foreach ($filas as $x): ?>
        <tr>
            <td data-label="Creado" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $x['creado_en']))) ?></td>
            <td data-label="Asunto"><a href="<?= e(url('/mails-clientes/' . (int) $x['id'])) ?>"><?= e((string) $x['asunto']) ?></a></td>
            <td data-label="A quién"><?= $x['destino'] === 'T' ? 'Todos los clientes' : 'Facturados del ' . e(fecha($x['desde'])) . ' al ' . e(fecha($x['hasta'])) ?></td>
            <td data-label="Estado"><span class="badge <?= $pill[$x['estado']] ?? '' ?>"><?= e(S::ESTADOS[$x['estado']] ?? '') ?></span></td>
            <td data-label="Enviados" class="num"><?= $x['estado'] === 'B' ? '—' : (int) $x['enviados'] . ' de ' . (int) $x['total'] ?></td>
            <td data-label="No salieron" class="num"><?= (int) $x['fallados'] ?></td>
            <td data-label="Usuario"><?= e((string) $x['usuario']) ?></td>
        </tr>
    <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
