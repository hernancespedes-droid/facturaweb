// Recorrido de navegador: Stock → «Ingreso desde la factura del proveedor» (0.71.0, D-166, D-167).
//   node e2e/stock-factura.js   levanta su propio servidor en el puerto 8092 con IA_MODO=simulado (la IA devuelve una factura A fija de 3 renglones)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se suben dos hojas (una foto grande, que el navegador achica, y un PDF), la grilla muestra cada renglón con el artículo reconocido (encontrado, parecido,
// elegí uno), se elige el que falta, se carga al stock y la misma factura leída otra vez avisa que ya se cargó. En el celular se usa «Sacar foto».
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
const fs = require('fs');

const PORT = process.env.E2E_FACTURA_PORT || '8092';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));
const saldo = art => parseFloat(php(`echo (float) $pdo->query("SELECT COALESCE(SUM(saldo), 0) FROM stock_saldos WHERE articulo = '${art}'")->fetchColumn();`));
const limpiar = `
  $pdo->exec("DELETE FROM stock_movimientos WHERE articulo LIKE 'E2EFAC%'");
  $pdo->exec("DELETE FROM stock_saldos WHERE articulo LIKE 'E2EFAC%'");
  $pdo->exec("DELETE FROM articulos_precios_historial WHERE articulo LIKE 'E2EFAC%'");
  $pdo->exec("DELETE FROM stock_facturas WHERE cuit = '30718888889'");
  $pdo->exec("DELETE FROM stock_facturas_alias WHERE proveedor = '30718888889'");
  $pdo->exec("DELETE FROM articulos WHERE codigo LIKE 'E2EFAC%'");`;

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-factura-'));
  const FOTO = path.join(dir, 'hoja1.png');
  const PDF = path.join(dir, 'hoja2.pdf');
  execFileSync('php', ['-r', '$i = imagecreatetruecolor(2400, 1800); for ($y = 0; $y < 1800; $y += 2) { for ($x = 0; $x < 2400; $x += 2) { imagefilledrectangle($i, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xFFFFFF)); } } imagepng($i, $argv[1]);', FOTO]);
  fs.writeFileSync(PDF, '%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n');

  const env = { ...process.env, PORT, IA_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php(limpiar + `
    $pdo->exec("INSERT INTO articulos (codigo, descripcion, alicuota, precio_unitario, costo) VALUES
      ('E2EFAC1', 'E2E YERBA MATE SUAVE 1 KG', '21', 3000, 1400),
      ('E2EFAC2', 'E2E GALLETITAS DE AGUA 300 G', '21', 900, 400),
      ('E2EFAC3', 'E2E FIDEOS TIRABUZON 500 G', '21', 1500, 700),
      ('E2EFAC4', 'E2E FIDEOS MOÑO 500 G', '21', 1500, 700)");`);
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/stock');
    await Promise.all([page.waitForNavigation(), page.click('a:has-text("Desde la factura del proveedor")')]);
    ok(page.url().endsWith('/stock/desde-factura'), 'Stock → «Desde la factura del proveedor»');
    ok(await page.isDisabled('[data-factura-enviar]'), 'sin archivo no se puede leer');
    await page.setInputFiles('[data-factura-archivos]', [FOTO, PDF]);
    await page.waitForFunction(() => document.querySelectorAll('[data-factura-lista] li').length === 2);
    ok(await page.isEnabled('[data-factura-enviar]'), 'muestra las dos hojas y habilita «Leer la factura»');
    const subidos = await page.evaluate(() => Array.from(document.querySelector('[data-factura-archivos]').files).map(f => f.size + ' ' + f.type));
    ok(subidos.length === 2 && subidos[0].endsWith('image/jpeg') && +subidos[0].split(' ')[0] < fs.statSync(FOTO).size && subidos[1].endsWith('application/pdf'),
      'la foto se achicó en el navegador y el PDF va como está (' + subidos.join(', ') + ')');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'factura-1.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('[data-factura-enviar]')]);
    ok(page.url().includes('/stock/desde-factura/revisar?t='), 'pasa a la grilla de revisión');
    ok((await page.textContent('.alerta')).includes('Se leyeron 3 renglón'), 'avisa cuántos renglones leyó');
    ok((await page.textContent('.factura-cabecera')).includes('DISTRIBUIDORA DEL OESTE SA') && (await page.textContent('.factura-cabecera')).includes('0003-00001234'), 'muestra proveedor y número');
    const fila = n => page.locator('tr[data-factura-fila]').nth(n - 1);
    ok((await fila(1).locator('[data-factura-estado]').textContent()).trim() === 'Encontrado' && (await fila(1).locator('[data-factura-articulo]').inputValue()) === 'E2EFAC1', 'renglón 1: el código del proveedor es el nuestro');
    ok((await fila(2).locator('[data-factura-estado]').textContent()).includes('Parecido') && (await fila(2).locator('[data-factura-articulo]').inputValue()) === 'E2EFAC2', 'renglón 2: propone el parecido por la descripción');
    ok((await fila(3).locator('[data-factura-estado]').textContent()).includes('Parecido') && (await fila(3).locator('[data-factura-articulo]').inputValue()) === 'E2EFAC3', 'renglón 3: propone el fideo más parecido');
    ok(await fila(3).locator('[data-candidato]', { hasText: 'MOÑO' }).count() === 1, 'renglón 3: y ofrece el otro fideo para elegir');
    ok((await fila(2).locator('[data-factura-costo]').inputValue()) === '450', 'el costo resta la bonificación del 10 %');
    ok((await fila(3).textContent()).includes('La cantidad se lee mal'), 'la nota de la IA se ve en el renglón');
    await fila(3).locator('[data-factura-articulo]').fill('');
    ok((await page.textContent('[data-factura-sin-articulo]')).trim() === '1', 'cuenta el renglón sin artículo');
    await fila(3).locator('[data-candidato]', { hasText: 'TIRABUZON' }).click();
    ok((await fila(3).locator('[data-factura-articulo]').inputValue()) === 'E2EFAC3' && (await fila(3).locator('[data-factura-estado]').textContent()).trim() === 'Elegido', 'elige el candidato con un clic');
    ok((await page.textContent('[data-factura-suma]')).includes('33.800,00'), 'la suma da el neto de la factura');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'factura-2.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('.masiva-barra button[type=submit]')]);
    ok(page.url().includes('/stock/movimientos?origen=FACTPROV') || page.url().includes('/articulos/precios'), 'graba y va a los movimientos (o a preguntar los precios)');
    ok(saldo('E2EFAC1') === 12 && saldo('E2EFAC2') === 20 && saldo('E2EFAC3') === 8, 'suma el stock de los tres renglones');
    ok(php(`echo $pdo->query("SELECT costo FROM articulos WHERE codigo = 'E2EFAC1'")->fetchColumn();`).trim() === '1500.0000', 'actualiza el costo con el de la factura');

    // en el celular: «Sacar foto»; la misma factura otra vez avisa que ya se cargó y reconoce todo lo elegido
    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/stock/desde-factura');
    await pc.setInputFiles('[data-factura-camara]', FOTO);
    await pc.waitForFunction(() => document.querySelectorAll('[data-factura-lista] li').length === 1);
    await Promise.all([pc.waitForNavigation(), pc.click('[data-factura-enviar]')]);
    ok(pc.url().includes('/stock/desde-factura/revisar?t='), 'celular: saca la foto y pasa a la grilla');
    ok((await pc.textContent('main')).includes('ya se cargó al stock'), 'celular: avisa que esa factura ya se cargó');
    const estados = await pc.locator('[data-factura-estado]').allTextContents();
    ok(estados.every(t => t.trim() === 'Recordado'), 'reconoce los tres renglones por lo elegido la vez anterior (' + estados.join(', ') + ')');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la grilla no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'factura-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.request.post(BASE + '/stock/desde-factura', { maxRedirects: 0 });
    ok(r.status() === 403 || r.status() === 419, 'el operador no puede cargar stock desde facturas (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    php(limpiar);
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
  }
  console.log(fallas ? `\n${fallas} fallas en el ingreso desde la factura del proveedor.` : '\nIngreso desde la factura del proveedor sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
