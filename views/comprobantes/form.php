<?php
use App\Modules\Clientes\ClientesService;
use App\Modules\Comprobantes\Tipos;

/** @var string $tipo */
/** @var array<string,mixed> $datos */
/** @var array<string,string> $errores */
/** @var array<string,mixed>|null $cliente */
/** @var array<int,array<string,mixed>> $asociables */
/** @var array<int,array<string,mixed>> $sucursales */
/** @var array<int,array<string,mixed>> $alicuotas */
/** @var array<string,mixed> $emisor */
/** @var string $letra */
/** @var float $deuda */
$err = static fn (string $k): string => isset($errores[$k]) ? '<small class="field-error">' . nl2br(e($errores[$k])) . '</small>' : '';
$v = static fn (string $k, string $d = ''): string => (string) ($datos[$k] ?? $d);
$nombre = $tipo === 'NX' ? 'Nota de crédito' : Tipos::NOMBRES[$tipo];
$interno = Tipos::interno($tipo);
$credito = Tipos::credito($tipo);
$alicDefecto = '';
foreach ($alicuotas as $a) {
    if ($alicDefecto === '' || abs((float) $a['porcentaje'] - 21) < 0.001) {
        $alicDefecto = (string) $a['codigo'];
    }
}
$formaPago = $v('forma_pago', '2');
$fpagoElegida = $v('fpago');
$sinSucursal = $sucursales === [];
$errorGeneral = array_intersect_key($errores, array_flip(['arca', 'licencia', 'tipo', 'emisor', 'sucursal', 'forma_pago', 'credito']));
$concepto = $v('concepto', (string) $conceptoDefecto);
$hoyIso = date('Y-m-d');
/** @var array<string,mixed>|null $prefactura pre-factura de la facturación masiva: el mismo formulario guarda en vez de ir a revisar */
$prefactura = $prefactura ?? null;
if ($prefactura !== null) {
    $errorGeneral += array_intersect_key($errores, array_flip(['stock', 'pagos', 'fpago', 'prefactura']));
}
?>
<form method="post" action="<?= e($prefactura['accion'] ?? url('/comprobantes/revisar')) ?>" class="dos fac<?= $cliente !== null && !isset($errores['cliente']) ? ' con-cliente' : '' ?>" id="form-comprobante" novalidate
      data-condicion-emisor="<?= e($emisor['condicion'] ?? '') ?>" data-tipo="<?= e($tipo) ?>" data-letra="<?= e($letra) ?>" data-sin-iva="<?= !empty($sinIva) ? '1' : '0' ?>"
      data-url-cliente="<?= e(url('/comprobantes/buscar-cliente')) ?>" data-url-articulo="<?= e(url('/comprobantes/buscar-articulo') . '?reserva=' . $reserva) ?>"
      data-url-asociables="<?= e(url('/comprobantes/asociables')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="tipo" value="<?= e($tipo) ?>">
    <?php if ($prefactura === null && in_array($tipo, ['FC', 'PR'], true) && \App\Modules\Stock\StockService::activo()): ?>
        <input type="hidden" name="reserva" value="<?= e((string) $reserva) ?>" data-reserva data-url="<?= e(url('/stock/reservar')) ?>" data-csrf-nombre="<?= e(\App\Core\Csrf::CAMPO) ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>">
    <?php endif; ?>

    <div class="dos-izq fac-izq">
    <?php /* La frase dice qué se está haciendo; cada dato subrayado lleva a su campo (comprobante.js, data-ir) */ ?>
    <h1><?= $prefactura !== null ? e($prefactura['titulo']) . ' · ' : '' ?><?= e($nombre) ?> <span data-letra-titulo><?= e($letra) ?></span>
        para <a role="button" tabindex="0" class="frase-dato<?= $cliente === null ? ' falta' : '' ?>" data-ir="cliente" data-f-cliente title="Cambiar el cliente"><?= e($cliente['razon_social'] ?? 'elegí el cliente') ?></a><?php if (!$interno): ?>, con fecha de <a role="button" tabindex="0" class="frase-dato" data-ir="fecha" data-f-fecha title="Cambiar la fecha">hoy</a>, por <a role="button" tabindex="0" class="frase-dato" data-ir="concepto" data-f-concepto title="Cambiar el concepto"><?= e([1 => 'productos', 2 => 'servicios', 3 => 'productos y servicios'][(int) $concepto] ?? 'productos') ?></a><?php endif; ?>.</h1>
    <div class="picker-info muted" data-cliente-info><?php if ($cliente !== null): ?>Código <?= e($cliente['codigo']) ?> · <?= e(ClientesService::CONDICIONES_IVA[(int) $cliente['iva']] ?? '') ?><?= $cliente['cuit'] ? ' · CUIT ' . e(cuit_texto($cliente['cuit'])) : '' ?><?php
        if ((float) $cliente['credito'] > 0): ?> · <span<?= $deuda > (float) $cliente['credito'] ? ' class="debe"' : '' ?>>crédito <?= e(plata($cliente['credito'])) ?>, deuda <?= e(plata($deuda)) ?></span><?php endif; endif; ?></div>

    <?php if (($datos['copia_de'] ?? '') !== '' && $errores === []): ?>
        <div class="alerta alerta-info small">Copia de <b><?= e((string) $datos['copia_de']) ?></b>: revisá y cambiá lo que haga falta. La fecha es la de hoy y cómo se paga se elige al revisar.</div>
    <?php endif; ?>
    <?php foreach ($errorGeneral as $mensaje): ?><div class="alerta alerta-error" role="alert"><?= nl2br(e($mensaje)) ?></div><?php endforeach; ?>
    <?php if ($interno): ?>
        <div class="alerta alerta-info small"><?= $tipo === 'PR'
            ? 'El presupuesto <b>no se factura en ARCA</b> ni va al subdiario: es una venta interna (letra X). Descuenta stock y se cobra o va a cuenta corriente. Después se puede generar una factura, una sola vez.'
                . (!empty($sinIva) ? ' <b>«Presupuestos sin IVA» está activo:</b> no se calcula IVA, el precio de cada renglón es el final.' : '')
            : 'Contrapartida de un presupuesto (como una nota de crédito): repone el stock y deja saldo a favor del cliente. No es fiscal.' ?></div>
    <?php elseif ($modoArca !== 'interno' && $electronicas === []): ?>
        <div class="alerta alerta-warn">ARCA está en modo <b><?= e($modoArca) ?></b> pero ninguna sucursal tiene tildada "Factura electrónica": los comprobantes salen internos. Se tilda en Tablas → Sucursales.</div>
    <?php endif; ?>
    <?php if ($sinSucursal): ?><div class="alerta alerta-error">No hay ninguna sucursal con punto de venta: cargala en Tablas → Sucursales.</div><?php endif; ?>

    <div class="field fac-cliente<?= isset($errores['cliente']) ? ' has-error' : '' ?>" data-picker>
        <label for="cliente-q" class="sr-only">Buscar cliente por nombre, código o CUIT</label>
        <div class="campo-con-boton pildora">
            <input id="cliente-q" type="search" autocomplete="off" placeholder="¿A quién? Nombre, código o CUIT" value="<?= e($cliente['razon_social'] ?? '') ?>" data-cliente-q>
            <?= icono_lista('data-lista-clientes', 'clientes') ?>
            <?= in_array($tipo, ['FC', 'PR'], true) ? icono_nuevo_cliente() : '' ?>
            <ul class="picker-lista" data-cliente-lista hidden></ul>
        </div>
        <input type="hidden" name="cliente" value="<?= e($cliente['codigo'] ?? '') ?>" data-cliente>
        <?= $err('cliente') ?>
    </div>

    <?php if (in_array($tipo, ['NC', 'ND', 'NX'], true)): ?>
        <label class="field<?= isset($errores['asociado']) ? ' has-error' : '' ?>" for="asociado"><span><?= $tipo === 'NX' ? 'Presupuesto que se corrige *' : 'Comprobante que se corrige *' ?></span>
            <select id="asociado" name="asociado" data-asociado>
                <option value=""><?= $tipo === 'NX' ? 'Elegí el presupuesto' : 'Elegí la factura o nota de débito' ?></option>
                <?php foreach ($asociables as $a): ?>
                    <option value="<?= e($a['fe_clave']) ?>" data-letra="<?= e($a['letra']) ?>" data-sin-iva="<?= (int) $a['sin_iva'] ?>" <?= $v('asociado') === (string) $a['fe_clave'] ? 'selected' : '' ?>>
                        <?= e(Tipos::titulo($a['tipo'], $a['letra']) . ' ' . numero_visible($a) . ' del ' . fecha($a['fecha']) . ' · ' . plata($a['neto'])) ?></option>
                <?php endforeach; ?>
            </select><?= $err('asociado') ?></label>
    <?php endif; ?>

    <div class="grid-2">
        <?php if (in_array($tipo, ['FC', 'PR'], true) && count($sucursales) > 1): ?>
            <label class="field" for="sucursal"><span>Sucursal (punto de venta)</span>
                <select id="sucursal" name="sucursal">
                    <?php foreach ($sucursales as $s): ?>
                        <option value="<?= e($s['codigo']) ?>" <?= $v('sucursal') === (string) $s['codigo'] ? 'selected' : '' ?>><?= e($s['descripcion'] . ' · PV ' . sprintf('%04d', $s['prefijo'])) ?></option>
                    <?php endforeach; ?>
                </select></label>
        <?php elseif (count($sucursales) === 1): ?>
            <input type="hidden" name="sucursal" value="<?= e(array_key_first($sucursales)) ?>">
        <?php endif; ?>
        <?php if ($credito): ?>
        <fieldset class="field" data-forma-pago>
            <legend><span>Forma de pago *</span></legend>
            <label class="check"><input type="radio" name="forma_pago" value="2" <?= $formaPago === '2' ? 'checked' : '' ?>> Cuenta corriente</label>
            <label class="check"><input type="radio" name="forma_pago" value="1" <?= $formaPago === '1' ? 'checked' : '' ?>> Contado</label>
        </fieldset>
        <?php endif; ?>
    </div>

    <div class="alerta alerta-warn small" role="status" data-reserva-aviso hidden>Hay productos reservados por otro puesto o sin stock suficiente: para venderlos igual, al emitir hace falta la autorización de un supervisor.</div>
    <?php if (isset($errores['items'])): ?><div class="alerta alerta-error" role="alert"><?= nl2br(e($errores['items'])) ?></div><?php endif; ?>
        <?php /* Renglón de carga (0.82.0, D-212): se completa acá y Enter lo suma a la grilla; no viaja al servidor (name="carga[…]") */ ?>
    <div class="carga-item" data-carga>
        <label class="field ci-articulo"><span class="ci-rot">Artículo</span>
            <span class="campo-con-boton pildora"><input name="carga[articulo]" maxlength="60" placeholder="¿Qué lleva? Código, nombre o pistola" data-articulo autocomplete="off" role="combobox" aria-autocomplete="list">
                <button type="button" class="btn btn-tinta" data-lista-articulos title="Ver la lista de artículos">Ver artículos</button></span></label>
        <div class="carga-fila">
            <label class="field ci-descripcion"><span>Descripción</span>
                <input name="carga[descripcion]" maxlength="255" data-descripcion placeholder="La del artículo, o un ítem libre"></label>
            <label class="field ci-cantidad"><span>Cantidad</span>
                <input name="carga[cantidad]" inputmode="decimal" data-decimales="3" data-cantidad></label>
            <label class="field ci-precio"><span data-th-precio>Precio</span>
                <input name="carga[precio]" inputmode="decimal" data-decimales="4" data-precio></label>
            <label class="field ci-iva"><span>IVA</span>
                <select name="carga[alicuota]" data-alicuota data-defecto="<?= e($alicDefecto) ?>">
                    <?php foreach ($alicuotas as $a): ?><option value="<?= e($a['codigo']) ?>" data-pct="<?= e((float) $a['porcentaje']) ?>" <?= (string) $a['codigo'] === $alicDefecto ? 'selected' : '' ?>><?= e(numero($a['porcentaje']) . ' %') ?></option><?php endforeach; ?>
                </select></label>
            <div class="ci-agregar">
                <button type="button" class="btn btn-sm" data-agregar title="Sumar el ítem (Enter)">Agregar</button>
                <span class="ci-importe nw" data-carga-importe></span>
            </div>
        </div>
        <details class="carga-mas" data-carga-mas><summary>Sumar un texto debajo del ítem</summary>
            <label class="field ci-texto"><textarea name="carga[texto]" rows="1" maxlength="2000" placeholder="Se imprime debajo de la descripción" data-texto aria-label="Texto adicional del ítem"></textarea></label></details>
        <small class="texto-error ci-error" data-carga-error hidden></small>
    </div>

    <div class="items-caja" data-items-caja>
        <table class="table items-tabla" data-items data-grilla="no">
            <thead><tr><th class="it-n">#</th><th>Artículo</th><th>Descripción</th><th class="num">Cant.</th><th class="num" data-th-precio>Precio</th><th class="num">IVA</th><th class="num">Importe</th><th></th></tr></thead>
            <tbody data-renglones-cuerpo>
            <?php $i = 0; foreach ((array) ($datos['items'] ?? []) as $it) {
                $it = is_array($it) ? $it : [];
                if (trim((string) ($it['articulo'] ?? '')) === '' && trim((string) ($it['descripcion'] ?? '')) === '' && trim((string) ($it['cantidad'] ?? '')) === '' && trim((string) ($it['precio'] ?? '')) === '') {
                    continue;
                }
                $alicCod = (string) ($it['alicuota'] ?? $alicDefecto);
                $alicPct = 0.0;
                foreach ($alicuotas as $a) { if ((string) $a['codigo'] === $alicCod) { $alicPct = (float) $a['porcentaje']; } }
                require __DIR__ . '/_item.php';
                $i++;
            } ?>
            </tbody>
        </table>
        <p class="items-vacio muted small" data-items-vacio>Buscá el artículo, poné la cantidad y apretá <b>Enter</b>: se va sumando acá y en la hoja.</p>
    </div>
    <p class="small muted" data-leyenda-precio></p>
    <ul class="sugerencias" id="articulos-sugerencias" role="listbox" hidden></ul>

    <?php if (!$credito && $prefactura === null): $comoPaga = $v('como_paga', $cliente !== null && (int) $cliente['forma_pago'] === 1 ? '1' : '2'); ?>
    <fieldset class="field fac-paga">
        <legend>¿Cómo paga?</legend>
        <div class="opciones">
            <label class="opcion"><input type="radio" name="como_paga" value="1" data-como-paga <?= $comoPaga === '1' ? 'checked' : '' ?>>Contado<small>Efectivo, tarjeta, transferencia, Mercado Pago</small></label>
            <label class="opcion"><input type="radio" name="como_paga" value="2" data-como-paga <?= $comoPaga !== '1' ? 'checked' : '' ?>>Cuenta corriente<small>Queda como deuda del cliente</small></label>
        </div>
    </fieldset>
    <?php endif; ?>

    <div class="fac-mas">
    <h2>Otros datos</h2>
    <?php if (!$interno): ?>
    <div class="grid-2">
        <label class="field<?= isset($errores['concepto']) ? ' has-error' : '' ?>"><span>Concepto</span>
            <select name="concepto" data-concepto>
                <?php foreach ([1 => 'Productos', 2 => 'Servicios', 3 => 'Productos y servicios'] as $k => $t): ?>
                    <option value="<?= $k ?>" <?= $concepto === (string) $k ? 'selected' : '' ?>><?= e($t) ?></option>
                <?php endforeach; ?>
            </select><?= $err('concepto') ?></label>
        <?php $diasF = \App\Modules\Comprobantes\ComprobantesService::diasFecha((int) $concepto); ?>
        <label class="field<?= isset($errores['fecha']) ? ' has-error' : '' ?>"><span>Fecha</span>
            <input type="date" name="fecha" value="<?= e($v('fecha', $hoyIso)) ?>" data-fecha-cbte data-hoy="<?= e($hoyIso) ?>"
                   min="<?= e(date('Y-m-d', strtotime("-{$diasF} days"))) ?>" max="<?= e(date('Y-m-d', strtotime("+{$diasF} days"))) ?>">
            <small class="muted" data-fecha-ayuda>ARCA acepta hasta <b data-fecha-dias><?= $diasF ?></b> días antes o después de hoy, y siempre en orden.</small>
            <?= $err('fecha') ?></label>
    </div>
    <div class="grid-2" data-servicios <?= (int) $concepto > 1 ? '' : 'hidden' ?>>
        <label class="field<?= isset($errores['serv_desde']) ? ' has-error' : '' ?>"><span>Servicio desde</span>
            <input type="date" name="serv_desde" value="<?= e($v('serv_desde', $v('fecha', $hoyIso))) ?>"><?= $err('serv_desde') ?></label>
        <label class="field<?= isset($errores['serv_hasta']) ? ' has-error' : '' ?>"><span>Servicio hasta</span>
            <input type="date" name="serv_hasta" value="<?= e($v('serv_hasta', $v('fecha', $hoyIso))) ?>"><?= $err('serv_hasta') ?></label>
        <label class="field<?= isset($errores['vto_pago']) ? ' has-error' : '' ?>"><span>Vencimiento del pago</span>
            <input type="date" name="vto_pago" value="<?= e($v('vto_pago', $v('fecha', $hoyIso))) ?>"><?= $err('vto_pago') ?></label>
    </div>
    <?php endif; ?>
    <div class="grid-2">
        <label class="field<?= isset($errores['descuento']) ? ' has-error' : '' ?>"><span>Descuento general (%)</span>
            <input name="descuento" value="<?= e($v('descuento')) ?>" inputmode="decimal" data-decimales="2" data-descuento><?= $err('descuento') ?></label>
        <label class="field"><span>Vendedor</span>
            <select name="vendedor" data-vendedor><option value="">—</option>
                <?php foreach ($vendedores as $x): ?><option value="<?= e($x['codigo']) ?>" <?= $v('vendedor') === (string) $x['codigo'] ? 'selected' : '' ?>><?= e($x['codigo'] . ' - ' . $x['descripcion']) ?></option><?php endforeach; ?>
            </select></label>
        <label class="field"><span>Condición de pago</span>
            <select name="cond_pago" data-cond-pago><option value="">—</option>
                <?php foreach ($condiciones as $x): ?><option value="<?= e($x['codigo']) ?>" <?= $v('cond_pago') === (string) $x['codigo'] ? 'selected' : '' ?>><?= e($x['descripcion']) ?></option><?php endforeach; ?>
            </select></label>
        <label class="field<?= isset($errores['orden_compra']) ? ' has-error' : '' ?>"><span>Orden de compra</span>
            <input name="orden_compra" value="<?= e($v('orden_compra')) ?>" maxlength="20"><?= $err('orden_compra') ?></label>
        <label class="field<?= isset($errores['email']) ? ' has-error' : '' ?>"><span>Mails del cliente para enviarlo</span>
            <input name="email" value="<?= e($v('email')) ?>" maxlength="255" placeholder="uno@mail.com; otro@mail.com" data-email><?= $err('email') ?></label>
    </div>
    <label class="field<?= isset($errores['observaciones']) ? ' has-error' : '' ?>"><span>Observaciones</span>
        <input name="observaciones" value="<?= e($v('observaciones')) ?>" maxlength="255"><?= $err('observaciones') ?></label>

    <?php if (isset($errores['credito']) && $puedeCredito): ?>
        <label class="check"><input type="checkbox" name="excede_ok" value="1" <?= $v('excede_ok') === '1' ? 'checked' : '' ?>> <b>Autorizo exceder el crédito del cliente</b></label>
    <?php endif; ?>

    <?php if ($prefactura !== null): ?>
        <h2>Cómo se cobra</h2>
        <label class="field<?= isset($errores['cobro']) ? ' has-error' : '' ?>"><span>Al facturarla se cobra con *</span>
            <select name="cobro" data-prefactura-cobro>
                <?php foreach ($prefactura['formas'] as $fp): $cod = (int) $fp['tipo'] === 6 ? 'CC' : (string) $fp['codigo']; ?>
                    <option value="<?= e($cod) ?>" <?= $prefactura['cobro'] === $cod ? 'selected' : '' ?>><?= e((int) $fp['tipo'] === 6 ? 'Cuenta corriente' : ucfirst(mb_strtolower((string) $fp['descripcion']))) ?></option>
                <?php endforeach; ?>
                <?php if (!in_array(6, array_map(static fn ($fp) => (int) $fp['tipo'], $prefactura['formas']), true)): ?><option value="CC" <?= $prefactura['cobro'] === 'CC' ? 'selected' : '' ?>>Cuenta corriente</option><?php endif; ?>
            </select>
            <small class="muted">Cuenta corriente: queda como deuda del cliente. Cualquier otra: entra a la caja por el total al facturar.</small><?= $err('cobro') ?></label>
    <?php endif; ?>
    </div>
    </div>

    <?php /* La hoja que se va armando: la llena comprobante.js con lo mismo que se carga a la izquierda */ ?>
    <aside class="dos-der fac-der">
        <div class="hoja" data-hoja aria-label="Así va quedando">
            <div class="hoja-cab">
                <div><b class="hoja-t"><?= e($emisor['empresa'] ?: 'Empresa sin cargar') ?></b><?= e(ClientesService::CONDICIONES_IVA[(int) ($emisor['iva'] ?? 0)] ?? '') ?><?= !empty($emisor['cuit']) ? '<br>CUIT ' . e(cuit_texto($emisor['cuit'])) : '' ?></div>
                <div class="hoja-letra" data-h-letra><?= e($letra) ?></div>
                <div><b class="hoja-t"><?= e($nombre) ?></b>El número sale al emitir<br><span data-h-fecha><?= e(date('d/m/Y')) ?></span></div>
            </div>
            <div class="hoja-cli"><b data-h-cliente><?= e($cliente['razon_social'] ?? '') ?></b><br><span data-h-cliente-datos></span></div>
            <div class="hoja-items" data-h-items-caja>
                <table data-grilla="no"><thead><tr><th>Cant.</th><th>Detalle</th><th>Precio</th><th>Importe</th></tr></thead><tbody data-h-items></tbody></table>
                <p class="hoja-vacia" data-h-vacia>Todavía no lleva nada.</p>
            </div>
            <div class="hoja-pie">
                <div class="hoja-qr"><?= $interno ? 'No fiscal' : 'El QR y el CAE aparecen al emitir' ?></div>
                <div class="totales" data-totales aria-live="polite">
                    <div class="muted" data-items-cuenta></div>
                    <div class="tf-subtotal"><span>Subtotal</span><b data-t-subtotal>—</b></div>
                    <div data-t-desc-fila hidden><span>Descuento</span><b data-t-desc>—</b></div>
                    <div data-t-iva-filas></div>
                    <div class="total-final"><span>Total</span><b data-t-total>—</b></div>
                </div>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-total" type="submit" <?= $sinSucursal ? 'disabled' : '' ?>><span><?= $prefactura !== null ? 'Guardar pre-factura' : ($credito ? 'Revisar' : 'Revisar y cobrar') ?></span><b data-f-total></b></button>
        </div>
        <p class="fac-entorno"><span><?= e($etiquetaArca) ?></span><a href="<?= e($prefactura['volver'] ?? url('/comprobantes')) ?>">Cancelar</a></p>
    </aside>
</form>

<template id="renglon-plantilla"><?php $i = '__I__'; $it = []; $alicCod = ''; $alicPct = 0.0; require __DIR__ . '/_item.php'; ?></template>
<script src="<?= e(asset('assets/stock-articulo.js')) ?>" defer></script>
<script src="<?= e(asset('assets/ventana-lista.js')) ?>" defer></script>
<script src="<?= e(asset('assets/reservas.js')) ?>" defer></script>
<?php if (in_array($tipo, ['FC', 'PR'], true)) { require __DIR__ . '/../clientes/_alta_rapida.php'; } ?>
<script src="<?= e(asset('assets/comprobante.js')) ?>" defer></script>
