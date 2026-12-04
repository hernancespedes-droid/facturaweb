// Recorrido de navegador: facturación masiva → «Desde una foto» (0.70.0, D-165).
//   node e2e/masiva-foto.js   levanta su propio servidor en el puerto 8091 con IA_MODO=simulado (la IA devuelve una lista fija: Becher, Capri, Squash)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se sube una foto grande (el navegador la achica antes de mandarla), la lista leída entra a la grilla con el concepto de cada cliente y la nota de la IA,
// arranca en «importe neto» (la foto dice + IVA), se elige el cliente de cada fila y se arman las pre-facturas con el concepto como descripción.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
const fs = require('fs');

const PORT = process.env.E2E_FOTO_PORT || '8091';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-foto-'));
  const FOTO = path.join(dir, 'lista.png');
  // una foto «de celular»: grande y con ruido (pesa más de 1,5 MB, así el navegador la achica)
  execFileSync('php', ['-r', '$i = imagecreatetruecolor(2400, 1800); for ($y = 0; $y < 1800; $y += 2) { for ($x = 0; $x < 2400; $x += 2) { imagefilledrectangle($i, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xFFFFFF)); } } imagepng($i, $argv[1]);', FOTO]);
  ok(fs.statSync(FOTO).size > 1.5 * 1024 * 1024, 'la foto de prueba pesa más de 1,5 MB');

  const env = { ...process.env, PORT, IA_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php(`
    $pdo->exec("UPDATE parametros SET empresa = IF(empresa = '' OR empresa IS NULL, 'EMPRESA DE PRUEBA E2E SA', empresa), cuit = COALESCE(NULLIF(cuit, 0), 30707656480), iva = COALESCE(NULLIF(iva, 0), 1) WHERE id = 1");
    if (!$pdo->query('SELECT COUNT(*) FROM sucursales WHERE prefijo > 0')->fetchColumn()) { $pdo->exec("INSERT INTO sucursales (codigo, descripcion, prefijo) VALUES (1, 'CASA CENTRAL', 1)"); }
    $pdo->exec("INSERT IGNORE INTO clientes (codigo, razon_social, nombre_fantasia, domicilio, localidad, iva, cuit, forma_pago, emailfc) VALUES
      (991030, 'E2E FOTO CAPRI SRL', 'Capri', 'CALLE 1', 'CABA', 1, 30715966574, 2, 'capri@e2e.com'),
      (991031, 'E2E FOTO SQUASH SA', NULL, 'CALLE 2', 'CABA', 1, NULL, 2, 'squash@e2e.com'),
      (991032, 'E2E FOTO BECHER SA', NULL, 'CALLE 3', 'CABA', 1, NULL, 2, NULL)");
    $pdo->exec("DELETE FROM prefacturas WHERE cliente BETWEEN 991030 AND 991039");
    $pdo->exec("DELETE FROM prefacturas_alias WHERE cliente BETWEEN 991030 AND 991039");
    $pdo->exec("DELETE FROM configuracion WHERE clave = 'interno.masiva_preparar'"); // lo que dejó e2e/masiva-lista.js (un artículo que ya no está)
  `);
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/facturacion-masiva');
    await Promise.all([page.waitForNavigation(), page.click('.page-head a:has-text("Desde una foto")')]);
    await page.setInputFiles('[data-foto-archivo]', FOTO);
    ok(await page.isVisible('[data-foto-vista]'), 'muestra la vista previa de la foto');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'foto-1.png'), fullPage: true });
    await page.evaluate(() => { // anota el tamaño de lo que de verdad se manda (el cuerpo multipart no se ve desde Playwright)
      const enviar = HTMLFormElement.prototype.submit;
      HTMLFormElement.prototype.submit = function () {
        const i = this.querySelector('[data-foto-archivo]');
        sessionStorage.setItem('e2e_foto', i && i.files[0] ? i.files[0].size + ' ' + i.files[0].type : '');
        return enviar.call(this);
      };
    });
    await Promise.all([page.waitForNavigation(), page.click('[data-foto-enviar]')]);
    ok(page.url().includes('/facturacion-masiva/lista?t='), 'pasa a la grilla de revisión');
    const [subido, tipo] = String(await page.evaluate(() => sessionStorage.getItem('e2e_foto') || '0 ')).split(' ');
    ok(+subido > 0 && +subido < fs.statSync(FOTO).size && tipo === 'image/jpeg', 'el navegador achicó la foto antes de subirla (' + Math.round(+subido / 1024) + ' KB)');
    ok((await page.textContent('.alerta')).includes('Se leyeron 3 fila(s)'), 'avisa cuántas filas leyó');
    const fila = t => page.locator('tr[data-lista-fila]').filter({ has: page.locator('td[data-label="En la foto"] b', { hasText: new RegExp('^' + t) }) });
    ok(await page.locator('tr[data-lista-fila]').count() === 3, 'una fila por cliente');
    ok((await fila('Becher').locator('textarea').inputValue()).includes('Generación certificado digital locales'), 'el concepto de cada cliente queda editable en la fila');
    ok((await fila('Becher').textContent()).includes('Calculado: 23 hs'), 'la nota de la IA se ve en la fila');
    ok(await page.isChecked('input[name=precio][value=neto]'), 'la foto dice + IVA: el importe arranca como neto');
    ok((await fila('Capri').locator('[data-cliente]').inputValue()) === '991030', 'reconoce al cliente por el nombre de fantasía');

    // elegir los que faltan con el buscador de la fila
    for (const [t, nombre] of [['Squash', 'E2E FOTO SQUASH SA'], ['Becher', 'E2E FOTO BECHER SA']]) {
      if ((await fila(t).locator('[data-cliente]').inputValue()) !== '') continue;
      await fila(t).locator('[data-cliente-q]').fill(nombre);
      await fila(t).locator('[data-cliente-lista] li', { hasText: nombre }).first().click();
    }
    ok((await page.textContent('[data-lista-sin-cliente]')).trim() === '0', 'todas las filas con cliente');
    await fila('Squash').locator('textarea').fill('Modificación AFIP IVA receptor · Actualización de versión');
    await page.fill('input[name=descripcion]', 'Servicios informáticos');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'foto-2.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('#form-masiva-lista .masiva-barra button[type=submit]')]);
    ok(page.url().includes('/facturacion-masiva?lote='), 'arma las pre-facturas');
    ok((await page.textContent('.alerta')).includes('Se armaron 3 pre-factura(s)'), 'tres pre-facturas');
    const d = JSON.parse(JSON.parse(php("echo json_encode($pdo->query('SELECT datos FROM prefacturas WHERE cliente = 991031')->fetchColumn());")));
    ok(d.items[0].descripcion === 'Modificación AFIP IVA receptor · Actualización de versión', 'la descripción del renglón es el concepto corregido');
    const tot = php("echo $pdo->query('SELECT total FROM prefacturas WHERE cliente = 991030')->fetchColumn();").trim();
    ok(tot === '338800.00', 'neto 280.000 + IVA = 338.800 (' + tot + ')');

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/facturacion-masiva/foto');
    await pc.setInputFiles('[data-foto-archivo]', FOTO);
    await Promise.all([pc.waitForNavigation(), pc.click('[data-foto-enviar]')]);
    ok(pc.url().includes('/facturacion-masiva/lista?t='), 'celular: sube la foto y pasa a la grilla');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la grilla no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'foto-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.request.post(BASE + '/facturacion-masiva/foto', { maxRedirects: 0 });
    ok(r.status() === 403 || r.status() === 419, 'el operador no puede leer fotos (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    php('$pdo->exec("DELETE FROM prefacturas WHERE cliente BETWEEN 991030 AND 991039");');
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
  }
  console.log(fallas ? `\n${fallas} fallas en facturar desde una foto.` : '\nFacturar desde una foto sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
