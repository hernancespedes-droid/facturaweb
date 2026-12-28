<?php
/** @var string $content */
/** @var string|null $title */
use App\Core\Menu;
use App\Core\Session;
use App\Modules\Auth\Auth;
use App\Modules\Configuracion\Apariencia;
use App\Modules\Configuracion\Skins;

$usuarioActual = Auth::usuario();
$flashes = Session::takeFlash();
$navActual = $nav ?? '';
// Apariencia de esta instalación (Sistema → Configuración → Apariencia): logo, color y nombre del cliente.
$nombreSistema = Apariencia::nombreSistema();
$nombreCliente = Apariencia::nombre();
$logoUrl = Apariencia::urlLogo();
$iconoUrl = Apariencia::urlIcono();
$estiloMarca = Apariencia::estilo();
$skin = Skins::LISTA[Skins::actual()]; // original, talonario o en vivo (0.92.0, D-251)
// Tema que eligió este usuario en este navegador (botón Oscuro/Claro): cookie "tema", claro si no eligió.
$tema = ($_COOKIE['tema'] ?? '') === 'oscuro' ? 'oscuro' : 'claro';
// Menú lateral angosto: en «En vivo» sí, salvo que se haya tocado «Expandir menú»; en los otros solo si se tocó «Contraer menú»: cookie "menu_contraido" de este navegador (D-139, D-250).
$menuLateral = $usuarioActual !== null && Apariencia::menu() === 'lateral';
$menuContraido = $menuLateral && ($_COOKIE['menu_contraido'] ?? ($skin['clasico'] ? '0' : '1')) !== '0';
$alDia = $usuarioActual !== null && (int) $usuarioActual['debe_cambiar_clave'] === 0;
// Campanita de ingresos de Mercado Pago (permiso mercadopago.ingresos, con Mercado Pago encendido)
$mpAvisos = null;
if ($alDia && Menu::visible('mp_ingresos')) {
    try {
        $mpAvisos = (new \App\Modules\MercadoPago\IngresosService())->novedades((int) Auth::id());
        // 0.85.0: después de «Simular ingreso» la pantalla vuelve con el ingreso ya contado; se arranca antes de él para que se anuncie (cartel y sonido)
        $anunciar = \App\Core\Session::get('mp_anunciar');
        if (is_int($anunciar)) {
            \App\Core\Session::forget('mp_anunciar');
            $mpAvisos['ultimo_id'] = min($mpAvisos['ultimo_id'], $anunciar);
            $mpAvisos['anunciar'] = true;
        }
    } catch (\PDOException) {
        $mpAvisos = null; // antes de migrar
    }
}
?><!doctype html>
<html lang="es-AR" data-tema="<?= $tema ?>" data-skin="<?= e(Skins::actual()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(($title ?? '') !== '' ? $title . ' - ' : '') ?><?= e($nombreSistema) ?></title>
    <link rel="stylesheet" href="<?= e(asset($skin['css'])) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/skins/comun.css')) ?>">
    <?php if ($estiloMarca !== ''): ?><style><?= $estiloMarca /* solo #rrggbb validados */ ?></style><?php endif; ?>
    <meta name="theme-color" content="<?= e($skin['barra'] ?? \App\Modules\Pwa\Iconos::colorFondo()) ?>">
    <?php /* Instalar como app (0.62.0): manifiesto e íconos de esta instalación; app.js registra el service worker. */ ?>
    <link rel="manifest" href="<?= e(url('/manifest.webmanifest')) ?>">
    <link rel="apple-touch-icon" href="<?= e(url('/app/icono-apple.png') . '?v=' . \App\Modules\Pwa\Iconos::version()) ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="<?= e($nombreSistema) ?>">
    <?php if ($iconoUrl !== null): ?><link rel="icon" type="image/png" href="<?= e($iconoUrl) ?>"><?php endif; ?>
    <script src="<?= e(asset('assets/app.js')) ?>" defer data-sw="<?= e(url('/sw.js')) ?>"></script>
    <script src="<?= e(asset('assets/grilla.js')) ?>" defer></script>
    <?php if ($alDia): /* Compartir listados por mail o WhatsApp (0.79.0, D-193): botón al lado de cada «Excel». */ ?>
    <script src="<?= e(asset('assets/compartir-listado.js')) ?>" defer data-url-mail="<?= e(url('/compartir/mail')) ?>" data-url-enlace="<?= e(url('/compartir/enlace')) ?>"
        data-mail="<?= \App\Core\Mailer::configurado() ? '1' : '0' ?>" data-csrf-campo="<?= e(\App\Core\Csrf::CAMPO) ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>"
        data-dias="<?= \App\Modules\Compartir\CompartirService::DIAS ?>"></script>
    <?php endif; ?>
    <script src="<?= e(asset('assets/carga.js')) ?>" defer></script>
    <script src="<?= e(asset('assets/calendario.js')) ?>" defer></script>
</head>
<body class="menu-<?= $menuLateral ? 'lateral' : 'horizontal' ?><?= $menuContraido ? ' menu-contraido' : '' ?>">
    <header class="topbar">
        <div class="wrap topbar-in">
            <a class="brand<?= $logoUrl !== null ? ' brand-con-logo' : '' ?>" href="<?= e(url('/')) ?>" title="<?= e($nombreSistema) ?>">
                <?php if ($logoUrl !== null): ?><img class="brand-logo<?= Apariencia::logoPlaca() ? ' brand-logo-placa' : '' ?>" src="<?= e($logoUrl) ?>" alt="<?= e($nombreSistema) ?>"><?php endif; ?>
                <?php if ($nombreCliente !== ''): ?><span class="brand-nombre"><?= e($nombreCliente) ?></span>
                <?php elseif ($logoUrl === null): ?><span>Factura<b>Web</b></span><?php endif; ?>
            </a>
            <?php if ($usuarioActual !== null): ?>
                <input type="checkbox" id="menu-toggle" class="menu-toggle" aria-label="Abrir menú">
                <label for="menu-toggle" class="menu-btn" aria-hidden="true"><span></span><span></span><span></span></label>
                <nav class="menu" aria-label="Menú principal">
                    <?php if ($menuLateral): ?>
                        <button type="button" class="menu-contraer" data-menu-contraer aria-expanded="<?= $menuContraido ? 'false' : 'true' ?>"
                            aria-label="<?= $menuContraido ? 'Expandir menú' : 'Contraer menú' ?>" title="<?= $menuContraido ? 'Expandir menú' : 'Contraer menú' ?>">
                            <svg class="menu-ico" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M11 17l-5-5 5-5M18 17l-5-5 5-5"/></svg>
                            <span>Contraer menú</span>
                        </button>
                    <?php endif; ?>
                    <?php if ($alDia): ?>
                        <a href="<?= e(url('/')) ?>" class="menu-inicio <?= $navActual === 'inicio' ? 'activo' : '' ?>"><?= Menu::iconoGrupo('Inicio') ?><span>Inicio</span></a>
                        <?php foreach (Menu::grupos() as $grupo => $items): $activo = isset($items[$navActual]) || ($grupo === 'Tablas' && $navActual === 'tablas'); ?>
                            <div class="menu-grupo <?= $activo ? 'activo' : '' ?>" data-grupo="<?= e($grupo) ?>">
                                <button type="button" class="menu-grupo-btn" aria-expanded="false"><span class="menu-grupo-ico"><?= Menu::iconoGrupo($grupo) ?></span><span class="menu-grupo-txt"><?= e(Menu::nombreGrupo($grupo)) ?></span></button>
                                <div class="menu-sub" data-titulo="<?= e(Menu::nombreGrupo($grupo)) ?>">
                                    <?php foreach ($items as $clave => $o): ?>
                                        <a href="<?= e(url($o['ruta'])) ?>" class="<?= $navActual === $clave ? 'activo' : '' ?>"><?= Menu::icono($clave, $grupo) ?><span><?= e($o['texto']) ?></span></a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <div class="menu-sep"></div>
                    <span class="chip"><?= e(Auth::rol()['nombre'] ?? '') ?></span>
                    <a href="<?= e(url('/mi-clave')) ?>" class="menu-user" title="Cambiar mi contraseña"><?= e($usuarioActual['nombre']) ?></a>
                    <form method="post" action="<?= e(url('/salir')) ?>">
                        <?= csrf_field() ?>
                        <button class="btn btn-ghost btn-sm" type="submit">Salir</button>
                    </form>
                </nav>
            <?php endif; ?>
            <?php if ($mpAvisos !== null): ?>
                <a class="mp-campana" href="<?= e(url('/mercadopago/ingresos')) ?>" title="Ingresos de Mercado Pago sin ver" aria-label="Ingresos de Mercado Pago: <?= (int) $mpAvisos['sin_ver'] ?> sin ver"
                    data-mp-campana data-url="<?= e(url('/mercadopago/ingresos/novedades')) ?>" data-ultimo="<?= (int) $mpAvisos['ultimo_id'] ?>"<?= !empty($mpAvisos['anunciar']) ? ' data-anunciar' : '' ?>>
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="square" aria-hidden="true" focusable="false"><path d="M6 17V11a6 6 0 0 1 12 0v6M4 17h16M10 20.5h4"/></svg><b class="mp-campana-n" data-mp-n<?= $mpAvisos['sin_ver'] > 0 ? '' : ' hidden' ?>><?= $mpAvisos['sin_ver'] > 99 ? '99+' : (int) $mpAvisos['sin_ver'] ?></b>
                </a>
            <?php endif; ?>
            <button type="button" class="btn btn-ghost tema-btn" data-tema-cambiar aria-label="<?= $tema === 'claro' ? 'Pasar a fondo oscuro' : 'Pasar a fondo blanco' ?>"
                title="Fondo oscuro o blanco"><span aria-hidden="true" data-tema-icono><?= $tema === 'claro' ? '☾' : '☀' ?></span><span class="tema-txt" data-tema-texto><?= $tema === 'claro' ? 'Oscuro' : 'Claro' ?></span></button>
        </div>
    </header>
    <main class="wrap">
        <?php $avisoLicencia = $usuarioActual !== null ? \App\Modules\Licencia\Licencia::aviso(Auth::esMaster() || Auth::esAdmin()) : null; ?>
        <?php if ($avisoLicencia !== null): ?>
            <div class="alerta alerta-<?= e($avisoLicencia['tipo']) ?>" role="alert"><?= e($avisoLicencia['texto']) ?><?php if ((Auth::esMaster() || Auth::esAdmin()) && empty($avisoLicencia['suscripcion'])): ?> <a href="<?= e(url('/sistema/licencia')) ?>">Ver licencia</a><?php endif; ?></div>
        <?php endif; ?>
        <?php foreach ($flashes as $f): if ($f['tipo'] === 'vuelto') { continue; } ?>
            <div class="alerta alerta-<?= e($f['tipo']) ?>" role="status"><?= e($f['texto']) ?></div>
        <?php endforeach; ?>
        <?php foreach ($flashes as $f): if ($f['tipo'] !== 'vuelto' || (float) $f['texto'] <= 0) { continue; } // vuelto a entregar después de cobrar (D-134) ?>
            <div class="vuelto-final" data-vuelto-final role="alertdialog" aria-modal="true" aria-labelledby="vuelto-final-t">
                <div class="vuelto-final-caja">
                    <p id="vuelto-final-t">Vuelto</p>
                    <b class="vuelto-final-monto"><?= e(plata_dec((float) $f['texto'])) ?></b>
                    <p class="small muted">Es informativo: si la diferencia es un recargo, no se entrega.</p>
                    <button type="button" class="btn" data-vuelto-listo autofocus>Listo</button>
                </div>
            </div>
        <?php endforeach; ?>
        <?= $content ?>
    </main>
    <?php if ($mpAvisos !== null): ?>
        <div class="mp-avisos" data-mp-avisos aria-live="polite"></div>
        <script src="<?= e(asset('assets/mp-ingresos.js')) ?>" defer></script>
    <?php endif; ?>
    <?php if ($alDia && ($mailsEnviando = \App\Modules\MailsClientes\EnviosService::enviandoPara()) !== null): /* sigue mandando los mails a clientes desde cualquier pantalla (D-247) */ ?>
        <script src="<?= e(asset('assets/mails-clientes-envio.js')) ?>" defer data-url="<?= e(url('/mails-clientes/' . $mailsEnviando . '/procesar')) ?>"
            data-id="<?= $mailsEnviando ?>" data-csrf-campo="<?= e(\App\Core\Csrf::CAMPO) ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>"></script>
    <?php endif; ?>
    <?php if ($alDia && \App\Core\Modulos::activo('asistente')): /* Asistente de IA flotante (0.87.0, D-228) */ require __DIR__ . '/asistente/_burbuja.php'; endif; ?>
    <?php if ($alDia && !$skin['clasico'] && ($barraMovil = Menu::barraMovil($navActual)) !== []): /* celular: lo de todos los días, al alcance del pulgar (D-250) */ ?>
        <nav class="barra-movil" aria-label="Accesos del celular">
            <?php foreach ($barraMovil as $b): ?><a href="<?= e(url($b['ruta'])) ?>"<?= $b['activo'] ? ' class="activo" aria-current="page"' : '' ?>><?= $b['icono'] ?><span><?= e($b['texto']) ?></span></a><?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <footer class="pie wrap">Factura<b>Web</b> · Organización &amp; Sistemas</footer>
</body>
</html>
