// Recorrido de navegador: Sistema → Nombres del menú (0.84.0, D-218).
//   node e2e/menu-nombres.js   levanta su propio servidor en el puerto 8091.
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio claro/oscuro y celular).
// El Master renombra «Nueva factura» y el grupo «Facturación» para todos y los ve en el menú; elige un cliente y le pone otro nombre
// (gana sobre «para todos»); «↺ Original» vuelve al nombre de siempre. El Administrador no la ve. En el celular no se corre de costado.
// Deja storage/instancias/_menu.php como estaba y borra la instalación de prueba (solo archivos: no necesita base de cliente).
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const PORT = process.env.E2E_MENU_PORT || '8091';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const RAIZ = path.join(ROOT, 'storage/instancias');
const ARCHIVO = path.join(RAIZ, '_menu.php');
const HOST = 'e2emenu.prueba.test';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}
const menuTexto = (page) => page.locator('nav.menu').innerText();

(async () => {
  const copia = fs.existsSync(ARCHIVO) ? fs.readFileSync(ARCHIVO) : null;
  if (copia) fs.unlinkSync(ARCHIVO);
  const dirCliente = path.join(RAIZ, HOST);
  fs.mkdirSync(dirCliente, { recursive: true });
  fs.writeFileSync(path.join(dirCliente, 'config.php'), "<?php\nreturn ['db' => ['name' => 'no_se_usa']];\n");
  fs.writeFileSync(path.join(dirCliente, 'info.json'), JSON.stringify({ nombre: 'Ferretería de prueba' }));
  const env = { ...process.env, PORT };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php("$pdo->prepare(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\")->execute(); $pdo->prepare(\"INSERT INTO usuarios (usuario, nombre, password_hash, rol_id, activo) SELECT 'e2e_master', 'Master E2E', ?, id, 1 FROM roles WHERE codigo = 'master'\")->execute([password_hash($argv[1], PASSWORD_DEFAULT)]);", CLAVE);
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 }, deviceScaleFactor: CAPTURAS ? 2 : 1 });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_master');
    ok(await page.locator('nav.menu a[href$="/sistema/menu-nombres"]').count() === 1, 'el Master tiene «Nombres del menú» en el menú');
    await page.goto(BASE + '/sistema/menu-nombres');
    ok(await page.getByRole('heading', { name: 'Nombres del menú' }).isVisible(), 'abre la pantalla');

    // para todos: «Nueva factura» → «Facturar» y el grupo «Facturación» → «Ventas»
    await page.fill('input[name="opciones[comprobantes_fc]"]', 'Facturar');
    await page.fill('input[name="grupos[Facturación]"]', 'Ventas');
    ok(await page.locator('[data-mn-fila].mn-cambiado').count() === 2, 'marca los dos cambiados');
    ok((await page.locator('[data-mn-cuenta]').innerText()).includes('2 nombres'), 'cuenta lo cambiado');
    await page.fill('[data-mn-buscador]', 'recibo');
    ok(await page.locator('input[name="opciones[recibos_nuevo]"]').isVisible() && !(await page.locator('input[name="opciones[articulos]"]').isVisible()), 'el buscador filtra las opciones');
    await page.fill('[data-mn-buscador]', '');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, '1-para-todos.png') });
    await Promise.all([page.waitForNavigation(), page.locator('.mn-barra button.btn').click()]);
    ok((await page.locator('main .alerta, .avisos-flotantes .alerta').first().innerText()).includes('todos los clientes'), 'avisa que quedó guardado');
    await page.evaluate(() => document.querySelectorAll('.avisos-flotantes').forEach(a => a.remove()));
    ok((await page.locator('.menu-grupo[data-grupo="Facturación"] .menu-grupo-txt').textContent()).trim() === 'Ventas', 'el grupo se llama «Ventas» en el menú');
    await page.locator('.menu-grupo[data-grupo="Facturación"] .menu-grupo-btn').click();
    ok(await page.locator('.menu-grupo[data-grupo="Facturación"] a', { hasText: 'Facturar' }).first().isVisible(), 'la opción se llama «Facturar»');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, '2-menu-renombrado.png') });
    await page.locator('.menu-grupo[data-grupo="Facturación"] a', { hasText: 'Facturar' }).first().click();
    ok(page.url().includes('/comprobantes/nuevo?tipo=FC'), 'lleva a la misma pantalla de siempre');

    // solo para un cliente
    await page.goto(BASE + '/sistema/menu-nombres');
    await Promise.all([page.waitForNavigation(), page.selectOption('[data-mn-quien] select', HOST)]);
    ok(page.url().includes('host=' + HOST), 'elegir el cliente cambia la pantalla');
    ok((await page.locator('body').innerText()).includes('Para todos: «Facturar»'), 'muestra el nombre que ya tiene para todos');
    await page.fill('input[name="opciones[comprobantes_fc]"]', 'Hacer factura');
    await page.fill('input[name="opciones[clientes]"]', 'Socios');
    if (CAPTURAS) { await page.evaluate(() => { document.activeElement.blur(); window.scrollTo(0, 0); }); await page.screenshot({ path: path.join(CAPTURAS, '3-un-cliente.png'), fullPage: true, clip: { x: 0, y: 0, width: 1366, height: 1500 } }); }
    await Promise.all([page.waitForNavigation(), page.locator('.mn-barra button.btn').click()]);
    const cfg = php("echo json_encode(App\\Modules\\Instancias\\InstanciasService::config($argv[1])['menu_nombres'] ?? null);", HOST);
    ok(cfg.includes('Hacer factura') && cfg.includes('Socios'), 'queda en el config del cliente');
    const menu = await menuTexto(page);
    ok(!menu.includes('Socios'), 'el nombre de un cliente no cambia el menú del master');

    // ↺ Original
    await page.evaluate(() => document.querySelectorAll('.avisos-flotantes').forEach(a => a.remove()));
    await page.locator('[data-mn-fila]:has(input[name="opciones[clientes]"]) [data-mn-volver]').click();
    ok(await page.inputValue('input[name="opciones[clientes]"]') === '', '«↺» deja el campo vacío');
    await Promise.all([page.waitForNavigation(), page.locator('.mn-barra button.btn').click()]);
    const cfg2 = php("echo json_encode(App\\Modules\\Instancias\\InstanciasService::config($argv[1])['menu_nombres'] ?? null);", HOST);
    ok(!cfg2.includes('Socios') && cfg2.includes('Hacer factura'), 'vuelve al original sin tocar lo demás');

    // oscuro
    if (CAPTURAS) {
      await page.goto(BASE + '/sistema/menu-nombres?host=' + HOST);
      await page.evaluate(() => document.documentElement.setAttribute('data-tema', 'oscuro'));
      await page.locator('[data-mn-fila]:has(input[name="opciones[comprobantes_fc]"])').scrollIntoViewIfNeeded();
      await page.screenshot({ path: path.join(CAPTURAS, '4-oscuro.png') });
    }

    // celular
    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    await login(pc, 'e2e_master');
    await pc.goto(BASE + '/sistema/menu-nombres');
    const ancho = await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
    ok(ancho, 'en el celular no se corre de costado');
    if (CAPTURAS) {
      await pc.fill('input[name="opciones[comprobantes_fc]"]', 'Facturar al toque');
      await pc.locator('[data-mn-fila]:has(input[name="opciones[comprobantes_fc]"])').evaluate(e => e.scrollIntoView({ block: 'center' }));
      await pc.screenshot({ path: path.join(CAPTURAS, '5-celular.png') });
    }
    await cel.close();

    // el Administrador no la ve
    const adm = await (await browser.newContext()).newPage();
    await login(adm, 'e2e_admin');
    ok(await adm.locator('nav.menu a[href$="/sistema/menu-nombres"]').count() === 0, 'el Administrador no la tiene en el menú');
    const r = await adm.goto(BASE + '/sistema/menu-nombres');
    ok(r.status() === 403, 'y no puede entrar');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } catch (e) {
    console.error(e);
    fallas++;
  } finally {
    await browser.close();
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dirCliente, { recursive: true, force: true });
    if (fs.existsSync(ARCHIVO)) fs.unlinkSync(ARCHIVO);
    if (copia) fs.writeFileSync(ARCHIVO, copia);
  }
  console.log(fallas === 0 ? 'Nombres del menú: todo OK' : 'Nombres del menú: ' + fallas + ' falla(s)');
  process.exit(fallas === 0 ? 0 : 1);
})();
