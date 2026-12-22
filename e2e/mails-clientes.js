// Recorrido de navegador: Maestros → Mails a clientes (0.89.0, D-243…D-248).
//   node e2e/mails-clientes.js   levanta su propio servidor en el puerto 8100 y un SMTP de mentira (tests/fixtures/smtp_varios.php)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio, oscuro y celular).
// Arma un mail con una imagen WEBP, lo ve, se manda una prueba, saca un cliente, lo envía a los facturados del período y sigue solo desde otra pantalla;
// un cliente pide la baja desde el mail y deja de aparecer. Si ya había un storage/mail.php, lo deja como estaba.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const PORT = process.env.E2E_MAILS_PORT || '8100';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const ARCHIVO = path.join(ROOT, 'storage/mail.php');
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));
const foto = async (page, nombre, full = true) => { if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, nombre + '.png'), fullPage: full }); };
const sinDesborde = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const LIMPIAR = `$ids = $pdo->query("SELECT id FROM envios_mail WHERE asunto LIKE '%E2E%'")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($ids as $i) { foreach (['envios_mail_archivos', 'envios_mail_destinos'] as $t) { $pdo->exec("DELETE FROM $t WHERE envio_id = " . (int) $i); } $pdo->exec('DELETE FROM envios_mail WHERE id = ' . (int) $i); }
  $pdo->exec("DELETE FROM mails_bajas WHERE mail LIKE '%@e2e-mails.com'"); $pdo->exec("DELETE FROM subdiario WHERE cliente BETWEEN 980001 AND 980009"); $pdo->exec("DELETE FROM clientes WHERE codigo BETWEEN 980001 AND 980009");`;

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

(async () => {
  const copia = fs.existsSync(ARCHIVO) ? fs.readFileSync(ARCHIVO) : null;
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'fw_e2e_mails_'));
  const puertoSmtp = String(20000 + Math.floor(Math.random() * 20000));
  const smtp = spawn('php', [path.join(ROOT, 'tests/fixtures/smtp_varios.php'), puertoSmtp, dir], { stdio: ['ignore', 'pipe', 'ignore'] });
  await new Promise(r => smtp.stdout.once('data', r));
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, PORT } });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php(LIMPIAR + `$pdo->exec("INSERT INTO clientes (codigo, razon_social, iva, forma_pago, emailfc, activo) VALUES
    (980001, 'FERRETERIA DEL SUR', 3, 1, 'compras@e2e-mails.com', 1), (980002, 'KIOSCO LA ESQUINA', 3, 1, 'kiosco@e2e-mails.com; dueno@e2e-mails.com', 1),
    (980003, 'LIBRERIA NORTE', 3, 1, 'libreria@e2e-mails.com', 1), (980004, 'BAZAR SIN MAIL', 3, 1, NULL, 1), (980005, 'PANADERIA VIEJA', 3, 1, 'vieja@e2e-mails.com', 1)");
    foreach ([980001 => '2031-03-10', 980002 => '2031-03-15', 980003 => '2031-03-20', 980004 => '2031-03-20', 980005 => '2030-01-10'] as $c => $f) {
      $pdo->prepare("INSERT INTO subdiario (fecha, tipo, letra, sucursal, comprobante, cliente) VALUES (?, 'FC', 'B', 99, ?, ?)")->execute([$f, $c, $c]); }`);
  fs.writeFileSync(ARCHIVO, `<?php return ['host' => '127.0.0.1', 'port' => ${puertoSmtp}, 'secure' => '', 'user' => 'u', 'pass' => 'c', 'from' => 'ventas@e2e-mails.com', 'from_name' => 'Empresa E2E'];`);
  const recibidos = () => fs.readdirSync(dir).filter(f => f.endsWith('.eml')).map(f => f.replace(/^\d+-|\.eml$/g, ''));
  const browser = await chromium.launch();
  const errores = [];
  try {
    const page = await (await browser.newContext({ viewport: { width: 1366, height: 860 }, deviceScaleFactor: CAPTURAS ? 2 : 1 })).newPage();
    page.on('pageerror', e => errores.push(e.message));
    page.on('dialog', d => d.accept());
    await login(page, 'e2e_admin');
    ok(await page.locator('a[href$="/mails-clientes"]').count() >= 1, 'está en el menú');
    await page.goto(BASE + '/mails-clientes/nuevo');
    const webp = await page.evaluate(() => {
      const c = document.createElement('canvas'); c.width = 1600; c.height = 900; const x = c.getContext('2d');
      const g = x.createLinearGradient(0, 0, 1600, 900); g.addColorStop(0, '#0f4c81'); g.addColorStop(1, '#2fb59b'); x.fillStyle = g; x.fillRect(0, 0, 1600, 900);
      x.fillStyle = '#fff'; x.textAlign = 'center'; x.font = 'bold 150px Arial'; x.fillText('OFERTAS', 800, 400); x.font = '80px Arial'; x.fillText('20 % de descuento hasta el viernes', 800, 560);
      return c.toDataURL('image/webp', 0.9).split(',')[1];
    });
    await page.fill('input[name=asunto]', 'Ofertas de marzo E2E');
    await page.fill('textarea[name=texto]', 'Hola {cliente}:\n\nEsta semana tenés 20 % en toda la línea.\nMirá el catálogo en https://empresa.com/catalogo\n\n¡Gracias por comprarnos!');
    await page.setInputFiles('input[name=imagen]', { name: 'promo.webp', mimeType: 'image/webp', buffer: Buffer.from(webp, 'base64') });
    await page.waitForFunction(() => document.querySelector('input[name=imagen]').files[0].type === 'image/jpeg' && document.querySelector('[data-mails-miniatura]').naturalWidth > 0);
    ok(true, 'la imagen WEBP se ve antes de guardar');
    await page.setInputFiles('input[name="adjuntos[]"]', { name: 'Catálogo.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 e2e') });
    await page.check('input[name=destino][value=T]');
    ok(!await page.isVisible('input[name=desde]'), 'a todos: no pide período');
    await page.check('input[name=destino][value=F]');
    await page.fill('input[name=desde]', '01/03/2031');
    await page.fill('input[name=hasta]', '31/03/2031');
    await page.keyboard.press('Escape');
    await foto(page, '1-armar');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Guardar y revisar")')]);
    ok((await page.textContent('h1')).includes('Revisar y enviar'), 'pasa a revisar');
    const previa = page.frameLocator('iframe.mc-previa');
    ok((await previa.locator('body').innerText()).includes('Hola FERRETERIA DEL SUR:'), 'la vista previa trae el nombre del cliente');
    ok(await previa.locator('img').evaluate(i => i.complete && i.naturalWidth) === 1200, 'y la imagen se ve en el cuerpo');
    const boton = page.locator('[data-mails-boton]');
    ok((await boton.textContent()).trim() === 'Enviar a 4 mails', 'cuenta las direcciones de los 3 facturados');
    const cuerpo = await page.locator('main').innerText();
    ok(!cuerpo.includes('PANADERIA VIEJA') && cuerpo.includes('1 sin mail en la ficha'), 'afuera los de otro período y avisa los que no tienen mail');
    await page.uncheck('[data-mails-cliente="980001"]');
    ok((await boton.textContent()).trim() === 'Enviar a 3 mails', 'al destildar baja la cuenta');
    await foto(page, '2-revisar');
    await page.fill('input[name=mail_prueba]', 'yo@e2e-mails.com');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Mandarme una prueba")')]);
    ok(recibidos().join() === 'yo@e2e-mails.com', 'la prueba llega solo a quien la pidió');
    ok(!await page.isChecked('[data-mails-cliente="980001"]'), 'después de la prueba sigue destildado');
    // el mail de verdad, abierto como lo haría un programa de correo: la imagen sale del propio mensaje
    const eml = fs.readFileSync(path.join(dir, fs.readdirSync(dir).find(f => f.endsWith('.eml'))), 'utf8');
    const parte = (re) => Buffer.from(eml.match(re)[1].replace(/\s/g, ''), 'base64');
    const html = parte(/Content-Type: text\/html[^\r]*\r\n[^\r]*\r\n\r\n([\s\S]*?)\r\n--/).toString();
    const jpg = parte(/Content-Disposition: inline[^\r]*\r\n\r\n([\s\S]*?)\r\n--/);
    const correo = await browser.newPage({ viewport: { width: 760, height: 760 }, deviceScaleFactor: 2 });
    await correo.setContent(html.replace('cid:imagen@facturaweb', 'data:image/jpeg;base64,' + jpg.toString('base64')));
    ok(await correo.locator('img').evaluate(i => i.naturalWidth) === 1200, 'el mail recibido trae la imagen adentro');
    await foto(correo, '3-mail-recibido', false);
    await correo.close();

    await Promise.all([page.waitForNavigation(), page.click('[data-mails-boton]')]);
    await page.goto(BASE + '/clientes'); // otra pantalla: sigue solo
    for (let i = 0; i < 60 && recibidos().length < 4; i++) await new Promise(r => setTimeout(r, 200));
    ok(recibidos().slice(1).sort().join() === 'dueno@e2e-mails.com,kiosco@e2e-mails.com,libreria@e2e-mails.com', 'sale a los elegidos, desde otra pantalla: ' + recibidos().slice(1).join());
    await page.goto(BASE + '/mails-clientes');
    await page.click('a:has-text("Ofertas de marzo E2E")');
    await page.waitForFunction(() => document.querySelector('[data-mails-titulo]').textContent === 'Terminado');
    ok((await page.locator('[data-mails-envio]').innerText()).includes('3 de 3 enviados'), 'queda terminado con el detalle');
    await foto(page, '4-enviado');

    // la baja, desde el mail y sin sesión
    const uno = fs.readFileSync(path.join(dir, fs.readdirSync(dir).find(f => f.includes('libreria'))), 'utf8');
    const baja = uno.match(/List-Unsubscribe: <([^>]+)>/)[1].replace('/api/v1', '');
    const cel = await (await browser.newContext({ ...devices['iPhone 13'] })).newPage();
    cel.on('pageerror', e => errores.push(e.message));
    await cel.goto(baja);
    ok((await cel.locator('main').innerText()).includes('libreria@e2e-mails.com'), 'el enlace de baja abre sin sesión');
    await foto(cel, '5-baja-celular');
    await Promise.all([cel.waitForNavigation(), cel.click('button:has-text("No recibir más")')]);
    ok((await cel.locator('h1').textContent()) === 'Listo', 'y confirma la baja');
    await page.click('button:has-text("Usar de nuevo")');
    await page.waitForURL(/\/editar$/);
    ok(await page.inputValue('input[name=asunto]') === 'Ofertas de marzo E2E' && await page.locator('[data-mails-miniatura]').isVisible(), '«Usar de nuevo» trae el texto y la imagen');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Guardar y revisar")')]);
    ok((await page.locator('main').innerText()).includes('1 pidieron no recibir más') && await page.locator('[data-mails-cliente="980003"]').count() === 0, 'el que se dio de baja ya no va');
    const borrador = page.url();

    await login(cel, 'e2e_admin');
    for (const [u, n] of [['/mails-clientes/nuevo', '6-armar-celular'], [borrador.replace(BASE, ''), '7-revisar-celular'], ['/mails-clientes', ''], ['/mails-clientes/bajas', '']]) {
      await cel.goto(BASE + u);
      ok(await sinDesborde(cel), 'celular: ' + (n || u) + ' no se corre de costado');
      if (n) await foto(cel, n);
    }
    const osc = await (await browser.newContext({ viewport: { width: 1366, height: 860 } })).newPage();
    await osc.context().addCookies([{ name: 'tema', value: 'oscuro', url: BASE }]);
    await login(osc, 'e2e_admin');
    await osc.goto(borrador);
    await foto(osc, '8-oscuro');
    const ope = await (await browser.newContext()).newPage();
    await login(ope, 'e2e_operador');
    ok((await ope.goto(BASE + '/mails-clientes')).status() === 403, 'el Operador no entra');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } catch (e) {
    ok(false, e.message);
  } finally {
    await browser.close();
    try { smtp.kill(); } catch (e) {}
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
    if (copia) fs.writeFileSync(ARCHIVO, copia, { mode: 0o640 }); else fs.unlinkSync(ARCHIVO);
    php(LIMPIAR);
  }
  console.log(fallas ? `\n${fallas} fallas en los mails a clientes.` : '\nMails a clientes sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
