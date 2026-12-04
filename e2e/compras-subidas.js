// Recorrido de navegador: Compras → Subir facturas de compra (0.72.0, D-168…D-170).
//   node e2e/compras-subidas.js   levanta su propio servidor en el puerto 8092 con IA_MODO=simulado (la IA devuelve una factura A fija de DISTRIBUIDORA EJEMPLO SA)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se suben una foto grande (el navegador la achica) y un PDF, la pantalla las lee de a una, «Cargar» abre la compra con todo lo leído y la factura a la vista,
// se graba y la subida queda cargada con el archivo como adjunto; la otra se descarta y vuelve. El operador no entra.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
const fs = require('fs');

const PORT = process.env.E2E_SUBIDAS_PORT || '8092';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const CUIT = '30712345671';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));
const limpiar = () => php(`
  $ids = $pdo->query("SELECT c.id FROM compras c JOIN proveedores p ON p.id = c.proveedor_id WHERE p.cuit = ${CUIT}")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($ids as $id) { foreach (['compras_iva', 'compras_tributos', 'compras_reparto', 'compras_adjuntos', 'compras_pagos', 'compras_items'] as $t) { $pdo->exec("DELETE FROM {$t} WHERE compra_id = " . (int) $id); } $pdo->exec('DELETE FROM compras WHERE id = ' . (int) $id); }
  $pdo->exec("DELETE FROM compras_subidas");
  $pdo->exec("DELETE FROM proveedores WHERE cuit = ${CUIT}");
`);

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-subidas-'));
  const FOTO = path.join(dir, 'factura.png');
  const PDF = path.join(dir, 'factura-luz.pdf');
  execFileSync('php', ['-r', '$i = imagecreatetruecolor(2400, 1800); for ($y = 0; $y < 1800; $y += 2) { for ($x = 0; $x < 2400; $x += 2) { imagefilledrectangle($i, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xFFFFFF)); } } imagepng($i, $argv[1]);', FOTO]);
  fs.writeFileSync(PDF, '%PDF-1.4\n% factura de prueba ' + Date.now() + '\n%%EOF');
  ok(fs.statSync(FOTO).size > 1.5 * 1024 * 1024, 'la foto de prueba pesa más de 1,5 MB');

  const env = { ...process.env, PORT, IA_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  limpiar();

  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/compras/subidas');
    ok(await page.isDisabled('[data-subir-enviar]'), 'sin archivos el botón Subir está apagado');
    await page.setInputFiles('[data-subir-archivos]', [FOTO, PDF]);
    ok((await page.locator('[data-subir-lista] li').count()) === 2, 'muestra los dos archivos elegidos');
    ok((await page.textContent('[data-subir-enviar]')).includes('Subir 2 facturas'), 'el botón dice cuántas sube');
    await page.fill('input[name=nota]', 'Llegó con la mercadería');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'subidas-1.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('[data-subir-enviar]')]);
    ok((await page.textContent('.alerta')).includes('Se subieron 2 facturas'), 'se subieron las dos');
    const tam = php('echo $pdo->query("SELECT MAX(tamano) FROM compras_subidas WHERE mime = \'image/jpeg\'")->fetchColumn();').trim();
    ok(+tam > 0 && +tam < fs.statSync(FOTO).size, 'el navegador achicó la foto antes de subirla (' + Math.round(+tam / 1024) + ' KB)');
    await page.waitForFunction(() => document.querySelectorAll('tr[data-estado="L"]').length === 2, null, { timeout: 20000 });
    ok(true, 'la pantalla leyó las dos con la IA');
    ok((await page.textContent('[data-subidas-avance]')).includes('Listo'), 'avisa que terminó de leer');
    ok((await page.textContent('tbody')).includes('DISTRIBUIDORA EJEMPLO SA'), 'muestra lo leído: proveedor, comprobante y total');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'subidas-2.png'), fullPage: true });

    // cargar la primera
    await Promise.all([page.waitForNavigation(), page.locator('tr[data-subida] a:has-text("Cargar")').first().click()]);
    ok(page.url().includes('/cargar'), 'abre la carga de la compra');
    ok(await page.isVisible('[data-subida-vista]'), 'con la factura subida a la vista');
    ok((await page.inputValue('input[name=numero]')).replace(/^0+/, '') === '14587', 'el número leído');
    ok((await page.inputValue('input[name="neto[21]"]')) === '100.000,00', 'el neto al 21 % leído');
    ok((await page.inputValue('input[name="trib[0][importe]"]')) === '3.000,00', 'la percepción leída');
    ok((await page.textContent('.alerta-info')).includes('Se dio de alta el proveedor'), 'avisa el alta del proveedor');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'subidas-3.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('#form-compra button[type=submit]:not([name])')]);
    ok(/\/compras\/ver\/\d+/.test(page.url()), 'grabó la compra (' + page.url().replace(BASE, '') + ')');
    ok((await page.textContent('body')).includes('146.100,00'), 'con el total de la factura');
    const est = php(`echo json_encode($pdo->query("SELECT s.estado, (SELECT COUNT(*) FROM compras_adjuntos a WHERE a.compra_id = s.compra_id) AS adj FROM compras_subidas s WHERE s.compra_id IS NOT NULL")->fetch(PDO::FETCH_ASSOC));`);
    ok(est.includes('"estado":"C"') && est.includes('"adj":1'), 'la subida quedó cargada y el archivo como adjunto de la compra ' + est);

    // la otra es la misma factura (en el simulado): se reconoce como ya cargada
    await page.goto(BASE + '/compras/subidas');
    await Promise.all([page.waitForNavigation(), page.locator('tr[data-subida] a:has-text("Cargar")').first().click()]);
    ok(/\/compras\/ver\/\d+/.test(page.url()) && (await page.textContent('.alerta')).includes('ya está cargada'), 'la misma factura en otro archivo lleva a la compra ya cargada (D-170)');

    // descartar y volver
    const otra = php('$pdo->exec("UPDATE compras_subidas SET estado = \'L\', compra_id = NULL WHERE estado = \'C\' AND id = (SELECT m FROM (SELECT MAX(id) m FROM compras_subidas) x)"); echo "ok";');
    ok(otra.trim() === 'ok', 'preparada una subida para descartar');
    await page.goto(BASE + '/compras/subidas');
    page.once('dialog', d => d.accept());
    await page.locator('tbody input[name="ids[]"]').first().check();
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Descartar las elegidas")')]);
    ok((await page.textContent('.alerta')).includes('Descartadas: 1'), 'se descartó');
    await page.goto(BASE + '/compras/subidas?ver=descartadas');
    await page.locator('tbody input[name="ids[]"]').first().check();
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Volver a la bandeja")')]);
    ok((await page.textContent('.alerta')).includes('Volvieron a la bandeja: 1'), 'y volvió a la bandeja');

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/compras/subidas');
    ok(await pc.isVisible('label:has-text("Sacar una foto")'), 'celular: el botón para sacar la foto');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la bandeja no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'subidas-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.goto(BASE + '/compras/subidas');
    ok(r.status() === 403, 'el operador no entra (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    limpiar();
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
  }
  console.log(fallas ? `\n${fallas} fallas en subir facturas de compra.` : '\nSubir facturas de compra sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
