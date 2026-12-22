<?php /** Página pública de la baja. @var string $paso preguntar|hecha|no_existe|prueba @var string $token @var string $mail @var string $empresa */
$de = $empresa !== '' ? ' de ' . $empresa : ''; ?>
<section class="card">
<?php if ($paso === 'preguntar'): ?>
    <h1>¿No querés recibir más estos mails?</h1>
    <p>No le vamos a mandar más novedades<?= e($de) ?> a <b><?= e($mail) ?></b>. Las facturas y los recibos te siguen llegando.</p>
    <form method="post" action="<?= e(url('/api/v1/mails/baja/' . $token)) ?>"><button class="btn">No recibir más</button></form>
<?php elseif ($paso === 'hecha'): ?>
    <h1>Listo</h1><p>No le mandamos más novedades<?= e($de) ?> a <b><?= e($mail) ?></b>. Las facturas y los recibos te siguen llegando.</p>
<?php elseif ($paso === 'prueba'): ?>
    <h1>Esto es una prueba</h1><p>En el mail de verdad, acá cada cliente puede pedir no recibir más novedades.</p>
<?php else: ?>
    <h1>Este enlace no sirve</h1><p>Puede estar incompleto. Probá tocarlo de nuevo desde el mail o respondé el mail pidiendo la baja.</p>
<?php endif; ?>
</section>
