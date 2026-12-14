<?php
/** Sistema → IA (cliente). @var array<string,mixed>|null $datos @var string $error @var bool $porMaster @var string $modo @var bool $esCliente */
$s = is_array($datos) ? ($datos['saldo'] ?? null) : null;
$usos = ['lista_precios' => 'Lista de precios del proveedor', 'conciliacion' => 'Conciliación de extractos', 'stock_imagen' => 'Stock desde una imagen',
    'compras_subir' => 'Facturas de compra', 'masiva_foto' => 'Facturar desde una foto', 'mp_asignar' => 'Cobros de Mercado Pago'];
?>
<div class="page-head"><div><p class="eyebrow">Sistema</p><h1>IA</h1>
    <p class="muted">Cada página de PDF o foto que lee la IA es 1 lectura; un texto o Excel leído con IA, 1 cada 20.000 caracteres. Un Excel que se reconoce solo no gasta lecturas.</p></div></div>
<?php if (!$porMaster): ?>
    <p class="card"><?= $modo === 'apagado' ? 'La IA no está habilitada en esta instalación. Pedila a O&S.' : ($esCliente ? 'Esta instalación usa la IA con su propia configuración (' . e($modo) . ').' : 'Esta es la instalación principal: la IA usa la clave de config/local.php, sin tope.') ?></p>
<?php elseif ($error !== ''): ?>
    <p class="alerta alerta-error"><?= e($error) ?></p>
<?php elseif ($s === null): ?>
    <p class="card">O&S todavía no le dio lecturas de IA a esta instalación.</p>
<?php else: ?>
    <div class="tarjetas">
        <div class="card"><p class="muted small">Disponibles</p><p class="grande"><b><?= (int) $s['disponibles'] ?></b> lecturas</p></div>
        <div class="card"><p class="muted small">Cupo de <?= e($s['mes']) ?></p><p><?= (int) $s['usado_mes'] ?> usadas de <?= (int) $s['cupo_mensual'] ?> (se renueva el día 1)</p></div>
        <div class="card"><p class="muted small">Paquetes extra</p><p><?= (int) $s['extra'] ?> lecturas (no vencen)</p></div>
        <div class="card"><p class="muted small">Hoy</p><p><?= (int) $s['hoy'] ?> usadas<?= (int) $s['tope_diario'] > 0 ? ' de ' . (int) $s['tope_diario'] . ' por día' : '' ?></p></div>
    </div>
    <?php if (!$s['activo']): ?><p class="alerta alerta-error">La IA está pausada para esta instalación. Consultá a O&S.</p><?php endif; ?>
    <h2>Últimos usos</h2>
    <?php if (($datos['ultimos'] ?? []) === []): ?><p class="muted vacio">Todavía no se usó la IA.</p><?php else: ?>
    <div class="table-wrap"><table class="table table-cards">
        <thead><tr><th>Fecha</th><th>Para qué</th><th>Usuario</th><th class="num">Lecturas</th><th>Estado</th></tr></thead>
        <tbody><?php foreach ($datos['ultimos'] as $x): ?>
            <tr><td data-label="Fecha"><?= e(date('d/m/Y H:i', strtotime((string) $x['creado_en']))) ?></td><td data-label="Para qué"><?= e($usos[$x['uso']] ?? ($x['uso'] ?: 'Lectura')) ?></td>
                <td data-label="Usuario"><?= e((string) $x['usuario']) ?></td><td class="num" data-label="Lecturas"><?= (int) $x['lecturas'] ?></td>
                <td data-label="Estado"><?= $x['estado'] === 'E' ? 'Falló (devueltas)' : ($x['estado'] === 'P' ? 'En curso' : 'Hecha') ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
<?php endif; ?>
