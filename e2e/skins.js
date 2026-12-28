// Recorrido de navegador: elegir el skin (0.92.0, D-251; Configuración → Apariencia → Skin).
//   node e2e/skins.js   levanta su propio servidor en el puerto 8106 (ARCA en modo interno)
//   E2E_CAPTURAS=<carpeta> guarda capturas.
// En cada uno de los tres (Original, Talonario, En vivo) se elige desde la pantalla, se hace una factura al contado completa en escritorio y se
// carga otra en el celular; se ve en el listado. Después el Master limita los skins de un cliente desde Administrar.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const PORT = process.env.E2E_SKINS_PORT || '8106';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const HOST = 'e2eskins.prueba.test';
const DIR = path.join(ROOT, 'storage/instancias', HOST);
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));
const foto = async (page, nombre) => { if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, nombre + '.png') }); };
const sinDesborde = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const GUARDADAS = "'apariencia.skin', 'apariencia.menu'";

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function cargarFactura(page) {
  await page.goto(BASE + '/comprobantes/nuevo?tipo=FC');
  await page.fill('[data-cliente-q]', 'CONSUMIDOR');
  await page.locator('[data-cliente-lista] li').first().click();
  const carga = page.locator('[data-carga]');
  for (const [nombre, precio] of [['Mostrador uno', '1210'], ['Mostrador dos', '605']]) {
    await carga.locator('[data-descripcion]').fill(nombre);
    await carga.locator('[data-cantidad]').fill('1');
    await carga.locator('[data-precio]').fill(precio);
    await carga.locator('[data-precio]').press('Enter');
  }
}

(async () => {
  fs.mkdirSync(DIR, { recursive: true });
  fs.writeFileSync(path.join(DIR, 'config.php'), "<?php\nreturn ['db' => ['name' => 'no_se_usa']];\n");
  fs.writeFileSync(path.join(DIR, 'info.json'), JSON.stringify({ nombre: 'Ferretería de prueba' }));
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, AFIP_MODO: 'interno', PORT } });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php("$pdo->exec(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\"); $pdo->prepare(\"INSERT INTO usuarios (usuario, nombre, password_hash, rol_id) SELECT 'e2e_master', 'Master E2E', ?, id FROM roles WHERE codigo = 'master'\")->execute([password_hash($argv[1], PASSWORD_DEFAULT)]);", CLAVE);
  const antes = php('echo json_encode($pdo->query("SELECT clave, valor, tipo, descripcion FROM configuracion WHERE clave IN (' + GUARDADAS + ')")->fetchAll(PDO::FETCH_NUM));');
  php('$pdo->exec("DELETE FROM configuracion WHERE clave IN (' + GUARDADAS + ')");');
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
    const page = await ctx.newPage();
    page.setDefaultTimeout(8000);
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_master');
    const cel = await browser.newContext({ ...devices['Pixel 7'] });
    const pc = await cel.newPage();
    pc.setDefaultTimeout(8000);
    pc.on('pageerror', e => errores.push('celular: ' + e.message));
    await login(pc, 'e2e_admin');

    for (const [skin, menu, hoja] of [['original', 'horizontal', false], ['talonario', 'horizontal', false], ['vivo', 'lateral', true]]) {
      await page.goto(BASE + '/configuracion#apariencia');
      ok(await page.locator('.skin').count() === 3, skin + ': la pantalla ofrece los tres');
      ok(await page.locator('.skin img').evaluateAll(xs => Promise.all(xs.map(x => { x.loading = 'eager'; return x.decode().then(() => x.naturalWidth > 0, () => false); })).then(v => v.every(Boolean))), skin + ': cada uno con su muestra');
      await page.check('input[name=skin][value=' + skin + ']');
      ok(await page.isChecked('input[name=menu][value=' + menu + ']'), skin + ': al elegirlo marca su menú (' + menu + ')');
      await foto(page, skin + '-elegir');
      await Promise.all([page.waitForNavigation(), page.click('form[action$="/configuracion/apariencia"] button[type=submit]')]);
      const e = await page.evaluate(() => ({ skin: document.documentElement.dataset.skin, menu: document.body.className }));
      ok(e.skin === skin && e.menu.includes('menu-' + menu), skin + ': queda puesto con su menú');

      await page.goto(BASE + '/');
      ok(await sinDesborde(page), skin + ': el inicio entra en la pantalla');
      await foto(page, skin + '-inicio');
      await cargarFactura(page);
      ok(await page.locator('[data-renglon]').count() === 2, skin + ': se cargan dos ítems');
      ok((await page.locator('[data-h-items]').count() === 1) === hoja, skin + (hoja ? ': muestra la hoja al costado' : ': la pantalla de siempre, sin la hoja'));
      await page.locator('[data-renglon] [data-editar]').first().click();
      await page.locator('[data-carga] [data-cantidad]').fill('2');
      await page.locator('[data-carga] [data-precio]').press('Enter');
      ok(await page.locator('[data-renglon]').count() === 2, skin + ': un ítem se corrige y vuelve a la lista');
      await foto(page, skin + '-factura');
      const contado = page.locator('[data-como-paga][value="1"]');
      if (await contado.count()) await contado.check({ force: true });
      await Promise.all([page.waitForNavigation(), page.click('button:has-text("Revisar")')]);
      ok((await page.locator('main').innerText()).includes('3.025,00'), skin + ': revisar muestra el total');
      await foto(page, skin + '-revisar');
      const fp = page.locator('select[name=forma_pago], input[name=forma_pago][value="1"]').first();
      if (await fp.count() && (await fp.evaluate(x => x.tagName)) === 'SELECT') await fp.selectOption('1');
      else if (await fp.count()) await fp.check({ force: true });
      await page.click('button:has-text("Emitir")');
      await page.waitForSelector('dialog[data-cobro][open]');
      await foto(page, skin + '-cobrar');
      await Promise.all([page.waitForNavigation(), page.click('[data-confirmar-cobro]')]);
      ok(/\/comprobantes\/\d+$/.test(page.url()), skin + ': la factura al contado queda emitida');
      await page.goto(BASE + '/comprobantes');
      ok((await page.locator('main table tbody tr:not(.dia)').first().innerText()).includes('3.025,00') && await sinDesborde(page), skin + ': está en el listado');

      await cargarFactura(pc);
      ok(await pc.locator('[data-renglon]').count() === 2 && await sinDesborde(pc), skin + ': en el celular se carga y entra en la pantalla');
      ok((await pc.locator('.barra-movil').count() === 1) === hoja, skin + (hoja ? ': en el celular tiene la barra de abajo' : ': en el celular, el menú ☰ de siempre'));
      await foto(pc, skin + '-celular');
      await pc.goto(BASE + '/configuracion');
      ok(await sinDesborde(pc), skin + ': elegir skin entra en el celular');
    }

    // el master limita los de un cliente
    await page.goto(BASE + '/instancias/editar?host=' + HOST);
    ok(await page.locator('#skins input[type=checkbox]:checked').count() === 3, 'Administrar: un cliente sin límite tiene los tres tildados');
    await page.uncheck('#skins input[name="skins[talonario]"]');
    await page.uncheck('#skins input[name="skins[vivo]"]');
    await foto(page, 'administrar');
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/instancias/editar"] > button[type=submit]')]);
    ok(/'skins' =>\s*array \(\s*0 => 'original',\s*\)/.test(fs.readFileSync(path.join(DIR, 'config.php'), 'utf8')), 'Administrar: el límite queda en la configuración del cliente');
    await page.goto(BASE + '/instancias/editar?host=' + HOST);
    ok(await page.locator('#skins input[type=checkbox]:checked').count() === 1, 'Administrar: al volver se ve tildado solo el que quedó');
    await cel.close();
    await ctx.close();
  } finally {
    await browser.close();
    php('$pdo->exec("DELETE FROM configuracion WHERE clave IN (' + GUARDADAS + ')"); $st = $pdo->prepare("INSERT INTO configuracion (clave, valor, tipo, descripcion) VALUES (?, ?, ?, ?)"); foreach (json_decode($argv[1], true) as $f) { $st->execute($f); }', antes);
    php("$pdo->exec(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\");");
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), '--limpiar'], { stdio: 'inherit' });
    fs.rmSync(DIR, { recursive: true, force: true });
    try { process.kill(-server.pid); } catch (e) {}
  }
  ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ' (' + errores.join('; ') + ')' : ''));
  if (fallas) { console.error(`\n${fallas} falla(s) en el recorrido de los skins.`); process.exit(1); }
  console.log('\nRecorrido de los skins completo sin fallas.');
})();
