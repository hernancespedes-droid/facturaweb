<?php
/** Cobros de Mercado Pago sin asignar (0.85.0). @var array<int,array<string,mixed>> $bandeja @var array<int,array<string,mixed>> $recientes @var bool $simulado @var bool $solo @var string $etiqueta */
$plata = static fn ($v) => number_format((float) $v, 2, ',', '.');
$simUrl = url_absoluta(url('/mercadopago/asignar/simulador'));
?>
<div class="page-head"><div><p class="eyebrow">Cuenta corriente</p><h1>Cobros de Mercado Pago sin asignar</h1>
    <p class="muted small">La plata que entra a Mercado Pago y no es una venta cobrada desde acá. Para cada cobro se propone qué cliente pagó (o por quién pagó otro) y qué facturas cancela;
        al confirmar se emite el recibo y baja la deuda. <?= e($etiqueta) ?>.</p></div>
    <div class="toolbar">
        <button type="button" class="btn btn-ghost" data-mp-probar-sonido>Probar sonido</button>
        <?php if ($simulado): ?><a class="btn btn-ghost" href="<?= e(url('/mercadopago/asignar/simulador')) ?>" target="_blank" rel="noopener" data-mp-simulador>Simulador de transferencias</a><?php endif; ?>
    </div>
</div>
<?php if ($simulado): ?>
<details class="card mp-sim-qr">
    <summary><b>Para mostrarlo:</b> abrí el simulador de transferencias en el celular (escaneá el código) y mandá transferencias; esta pantalla avisa con sonido y las propone sola.</summary>
    <div class="mp-sim-qr-cuerpo"><?= \App\Core\Qr::svg($simUrl, 4, 'Simulador de transferencias') ?><p class="small muted"><?= e($simUrl) ?><br>Ingresá con el mismo usuario. Solo existe en modo simulado.</p></div>
    <?php if (\App\Modules\Auth\Auth::esAdmin() || \App\Modules\Auth\Auth::esMaster()): ?>
    <div class="mp-demo" data-mp-demo>
        <p class="small"><b>Datos de la demo</b> (0.86.1): «Preparar la demo» crea JUAN MERCERIA ($ 100.000), ANA TEXTIL SRL ($ 45.500) y LUCAS MODAS ($ 12.000) con su deuda
            y deja todo como al principio: anula los recibos de esos clientes, borra las transferencias simuladas y lo que se aprendió de sus pagadores. Usalo antes de cada ensayo.
            «Limpiar la demo», al terminar, hace lo mismo y deja esos clientes inactivos. Ver docs/demo-cobros-mercadopago.md.</p>
        <div class="toolbar">
            <form method="post" action="<?= e(url('/mercadopago/asignar/demo')) ?>" data-confirmar="¿Preparar la demo? Se anulan los recibos de los clientes de la demo y se borran todas las transferencias simuladas."><?= csrf_field() ?>
                <input type="hidden" name="accion" value="preparar"><button type="submit" class="btn" data-mp-demo-preparar>Preparar la demo</button></form>
            <form method="post" action="<?= e(url('/mercadopago/asignar/demo')) ?>" data-confirmar="¿Limpiar la demo? Se anula lo cobrado y los clientes de la demo quedan inactivos."><?= csrf_field() ?>
                <input type="hidden" name="accion" value="limpiar"><button type="submit" class="btn btn-ghost" data-mp-demo-limpiar>Limpiar la demo</button></form>
        </div>
    </div>
    <?php endif; ?>
</details>
<?php endif; ?>
<p class="small muted"><?= $solo ? 'Los cobros de confianza alta se asignan solos (Configuración → «mercadopago.asignar_solo»); quedan abajo, con «Deshacer».'
    : 'Nada se asigna sin que alguien lo confirme. Para que los de confianza alta se asignen solos, prendé «mercadopago.asignar_solo» en Configuración.' ?></p>
<div data-mp-mensajes aria-live="polite"></div>
<div data-mp-bandeja data-url="<?= e(url('/mercadopago/asignar')) ?>?parcial=1">
    <?php require __DIR__ . '/_asignar_bandeja.php'; ?>
</div>

<div data-mp-recientes-caja>
<h2>Asignados hace poco</h2>
<?php if ($recientes === []): ?>
    <p class="muted vacio">Todavía no se asignó ningún cobro.</p>
<?php else: ?>
    <div class="table-wrap"><table class="table table-cards" data-mp-recientes>
        <thead><tr><th>Entró</th><th>Importe</th><th>Quién pagó</th><th>Cliente</th><th>Recibo</th><th>Cómo</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($recientes as $a): ?>
            <tr>
                <td data-label="Entró" class="nw"><?= e(date('d/m/Y H:i', (int) strtotime((string) $a['fecha']))) ?></td>
                <td data-label="Importe" class="num"><?= e($plata($a['monto'])) ?></td>
                <td data-label="Quién pagó"><?= e((string) $a['pagador']) ?><?= $a['pagador_doc'] !== '' ? '<br><span class="small muted">' . e((string) $a['pagador_doc']) . '</span>' : '' ?></td>
                <td data-label="Cliente"><?= $a['estado'] === 'I' ? '<span class="muted">No es cobranza</span>' : e((string) $a['razon_social']) ?></td>
                <td data-label="Recibo"><?php if ($a['cobra_id'] !== null): ?><a href="<?= e(url('/recibos/' . (int) $a['cobra_id'])) ?>">N.º <?= (int) $a['recibo'] ?></a><?= $a['recibo_estado'] === 'A' ? ' <span class="badge badge-off">anulado</span>' : '' ?><?php else: ?>—<?php endif; ?></td>
                <td data-label="Cómo" class="small"><?= (int) $a['automatica'] === 1 ? 'Sola (confianza alta)' : e((string) ($a['usuario'] ?? '')) ?><?= $a['confianza'] === 'I' ? ' · lo propuso la IA' : ($a['confianza'] !== '' && (int) $a['automatica'] === 0 ? ' · confianza ' . e(mb_strtolower(\App\Modules\MercadoPago\Asignador::NOMBRES[$a['confianza']] ?? '')) : '') ?></td>
                <td data-label=""><form method="post" action="<?= e(url('/mercadopago/asignar/' . (int) $a['ingreso_id'] . '/deshacer')) ?>"><?= csrf_field() ?>
                    <button class="btn btn-sm btn-ghost" type="submit" data-mp-deshacer data-confirmar-boton="<?= $a['estado'] === 'A' ? '¿Deshacer? Se anula el recibo, la deuda vuelve a como estaba y el cobro vuelve a la bandeja.' : '¿Volver a poner este cobro en la bandeja?' ?>">Deshacer</button></form></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
</div>
<script src="<?= e(asset('assets/mp-asignar.js')) ?>" defer></script>
