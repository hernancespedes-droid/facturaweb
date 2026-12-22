<?php
/** Un envío en marcha o terminado. @var array<string,mixed> $envio @var array<string,mixed> $p progreso @var array<int,array<string,mixed>> $destinos @var string $html */
use App\Modules\MailsClientes\EnviosService as S;

$id = (int) $envio['id'];
$badge = ['E' => 'badge-ok', 'F' => 'badge-off', 'B' => 'badge-warn'];
$boton = static fn (string $a, string $t, string $clase = 'btn-ghost', string $preg = ''): string => '<button class="btn ' . $clase . '" name="accion" value="' . $a . '"'
    . ($preg !== '' ? ' data-confirmar-boton="' . e($preg) . '"' : '') . '>' . e($t) . '</button>';
$hechos = $p['total'] - $p['pendientes'];
?>
<div class="page-head"><div><p class="eyebrow">Mails a clientes</p><h1><?= e((string) $envio['asunto']) ?></h1>
    <p class="muted"><?= $envio['destino'] === 'T' ? 'A todos los clientes activos' : 'A los facturados del ' . e(fecha($envio['desde'])) . ' al ' . e(fecha($envio['hasta'])) ?>
        · <?= e(date('d/m/Y H:i', (int) strtotime((string) $envio['lanzado_en']))) ?><?= (string) $envio['usuario'] !== '' ? ' · ' . e((string) $envio['usuario']) : '' ?></p></div>
    <div class="acciones"><a class="btn btn-ghost" href="<?= e(url('/mails-clientes')) ?>">Volver</a></div></div>

<section class="card" data-mails-envio="<?= $id ?>" data-estado="<?= e($p['estado']) ?>">
    <h2 data-mails-titulo><?= e(S::ESTADOS[$p['estado']]) ?></h2>
    <progress class="mc-barra" data-mails-barra max="<?= max(1, $p['total']) ?>" value="<?= $hechos ?>" aria-label="Avance del envío"></progress>
    <p><b data-mails-n="enviados"><?= $p['enviados'] ?></b> de <?= $p['total'] ?> enviados · <b data-mails-n="fallados"><?= $p['fallados'] ?></b> no salieron<?= $p['bajas'] > 0 ? ' · ' . $p['bajas'] . ' se dieron de baja' : '' ?></p>
    <p class="small muted" data-mails-aviso aria-live="polite"><?= $p['estado'] === 'E' ? 'Podés seguir trabajando: sale solo mientras haya alguna pantalla del sistema abierta.' : '' ?></p>
    <?php if ($p['estado'] === 'P' && $p['motivo'] !== ''): ?><div class="alerta alerta-error">Se frenó: <?= e($p['motivo']) ?></div><?php endif; ?>
    <form method="post" action="<?= e(url('/mails-clientes/' . $id . '/accion')) ?>" class="acciones"><?= csrf_field() ?>
        <?php if ($p['estado'] === 'E') { echo $boton('pausar', 'Pausar'); } ?>
        <?php if ($p['estado'] === 'P') { echo $boton('seguir', 'Seguir enviando', ''); } ?>
        <?php if (in_array($p['estado'], ['E', 'P'], true)) { echo $boton('cancelar', 'Cancelar lo que falta', 'btn-ghost', '¿Cancelar los que faltan? Los que ya salieron no se pueden frenar.'); } ?>
        <?php if (in_array($p['estado'], ['T', 'P'], true) && $p['fallados'] > 0) { echo $boton('reintentar', 'Reintentar los que no salieron', 'btn-ghost', '¿Volver a mandar a los que no salieron?'); } ?>
        <?= $boton('copiar', 'Usar de nuevo') ?>
    </form>
</section>

<section class="card"><h2>A quién</h2>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>Cliente</th><th>Mail</th><th>Estado</th><th>Enviado</th></tr></thead>
        <tbody><?php foreach ($destinos as $d): ?>
            <tr><td data-label="Cliente"><?= e((string) $d['nombre']) ?></td><td data-label="Mail"><?= e((string) $d['mail']) ?></td>
                <td data-label="Estado"><span class="badge <?= $badge[$d['estado']] ?? '' ?>"><?= e(S::ESTADOS_DESTINO[$d['estado']] ?? '') ?></span><?php if ((string) $d['error'] !== ''): ?> <small class="muted"><?= e((string) $d['error']) ?></small><?php endif; ?></td>
                <td data-label="Enviado" class="nw"><?= $d['enviado_en'] !== null ? e(date('d/m/Y H:i', (int) strtotime((string) $d['enviado_en']))) : '—' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
<section class="card"><h2>El mail</h2><iframe class="mc-previa" title="El mail enviado" sandbox="" srcdoc="<?= e($html) ?>"></iframe></section>
