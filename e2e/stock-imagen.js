// Recorrido de navegador: Stock → Cargar stock desde una imagen (0.74.0, D-174…D-177).
//   node e2e/stock-imagen.js   levanta su propio servidor en el puerto 8093 con IA_MODO=simulado (la IA devuelve un remito fijo de cuatro renglones)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se sube una foto, la grilla muestra cada renglón con su artículo (por código, por código de barras, parecido, sin coincidencias), se elige uno de la
// lista para el que no tenía, se corrige una cantidad y se carga: el stock sube y la próxima vez lo elegido sale «Elegido antes». El operador no entra.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
const fs = require('fs');

const PORT = process.env.E2E_STOCK_IMAGEN_PORT || '8093';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const ARTS = "('IMG-YERBA', 'E2E-IMG-GALL', 'E2E-IMG-AZU', 'E2E-IMG-OTRO')";
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo]));
const limpiar = () => php(`
  foreach (['stock_movimientos', 'stock_saldos', 'articulos_precios_historial'] as $t) { $pdo->exec("DELETE FROM {$t} WHERE articulo IN ${ARTS}"); }
  $pdo->exec("DELETE FROM articulos WHERE codigo IN ${ARTS}");
  $pdo->exec("DELETE FROM stock_imagen_alias");
  $pdo->exec("DELETE FROM stock_cargas_imagen");
`);
const saldo = (cod) => +php(`echo (float) $pdo->query("SELECT COALESCE(SUM(saldo), 0) FROM stock_saldos WHERE articulo = '${cod}'")->fetchColumn();`);

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function leer(page, foto) {
  await page.goto(BASE + '/stock/desde-imagen');
  await page.setInputFiles('[data-img-archivos]', [foto]);
  await Promise.all([page.waitForURL(/\/revisar/), page.click('[data-img-enviar]')]);
}

(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-stock-imagen-'));
  const FOTO = path.join(dir, 'remito.png');
  execFileSync('php', ['-r', '$i = imagecreatetruecolor(800, 600); imagefill($i, 0, 0, 0xFFFFFF); imagepng($i, $argv[1]);', FOTO]);

  const env = { ...process.env, PORT, IA_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  limpiar();
  php(`$ins = $pdo->prepare("INSERT INTO articulos (codigo, descripcion, alicuota, precio_unitario, estado, costo, ean13, unidades_por_bulto) VALUES (?, ?, '21', 100, 'AC', ?, ?, ?)");
    $ins->execute(['IMG-YERBA', 'YERBA MATE SUAVE 500 GR', 2000, '', 0]);
    $ins->execute(['E2E-IMG-GALL', 'GALLETITAS SURTIDAS', 900, '7791234567891', 12]);
    $ins->execute(['E2E-IMG-AZU', 'AZUCAR COMUN 1 KG', 1200, '', 0]);
    $ins->execute(['E2E-IMG-OTRO', 'FIDEOS TALLARINES E2E', 800, '', 0]);`);

  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/stock/desde-imagen');
    ok(await page.isDisabled('[data-img-enviar]'), 'sin imagen el botón está apagado');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'stock-imagen-1.png'), fullPage: true });
    await leer(page, FOTO);
    ok((await page.locator('tr[data-img-fila]').count()) === 4, 'la grilla tiene los cuatro renglones leídos');
    const estado = async (i) => (await page.textContent(`tr[data-img-fila="${i}"] [data-img-estado]`)).trim();
    ok(await estado(0) === 'Por código' && (await page.inputValue('tr[data-img-fila="0"] [data-img-articulo]')) === 'IMG-YERBA', 'la yerba, por el código leído');
    ok(await estado(1) === 'Por código' && (await page.inputValue('tr[data-img-fila="1"] select')) === 'bultos', 'las galletitas, por el código de barras y en bultos');
    ok(await estado(2) === 'Parecido: revisalo' && (await page.inputValue('tr[data-img-fila="2"] [data-img-articulo]')) === 'E2E-IMG-AZU', 'el azúcar, parecido, para revisar');
    ok(await estado(3) === 'Sin coincidencias' && !(await page.isChecked('tr[data-img-fila="3"] [data-img-usar]')), 'el cuarto, sin coincidencias y sin tildar');
    ok((await page.textContent('.alerta-info')).includes('borroso'), 'muestra lo que avisó la lectura');
    // el cuarto: el usuario lo busca y lo elige de la lista
    await page.fill('tr[data-img-fila="3"] [data-img-articulo]', 'tallarines');
    await page.waitForSelector('ul.sugerencias:not([hidden]) li[role=option], ul.sugerencias:not([hidden]) li:not(.muted)');
    await page.locator('ul.sugerencias li', { hasText: 'FIDEOS TALLARINES E2E' }).first().click();
    ok(await page.isChecked('tr[data-img-fila="3"] [data-img-usar]') && await estado(3) === 'Elegido', 'al elegirlo se tilda el renglón');
    await page.fill('tr[data-img-fila="0"] input[name$="[cantidad]"]', '20');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'stock-imagen-2.png'), fullPage: true });
    // en conteo el costo no se pide
    await page.selectOption('[data-img-modo]', 'CONTEO');
    ok(!(await page.isVisible('tr[data-img-fila="0"] input[name$="[costo]"]')), 'en un conteo no se pide el costo');
    await page.selectOption('[data-img-modo]', 'INGRESO');
    await Promise.all([page.waitForNavigation(), page.click('#form-stock-revisar button[type=submit]')]);
    ok((await page.textContent('body')).includes('Se cargaron 4 renglón(es)'), 'cargó los cuatro renglones (' + page.url().replace(BASE, '') + ')');
    ok(saldo('IMG-YERBA') === 20 && saldo('E2E-IMG-GALL') === 24 && saldo('E2E-IMG-AZU') === 10 && saldo('E2E-IMG-OTRO') === 3, 'el stock subió (20, 2 bultos de 12, 10 y 3)');
    ok((await page.textContent('table')).includes('remito.png'), 'figura en las últimas cargas');

    // la próxima vez, lo elegido sale «Elegido antes»
    await leer(page, FOTO);
    ok(await estado(3) === 'Elegido antes' && (await page.inputValue('tr[data-img-fila="3"] [data-img-articulo]')) === 'E2E-IMG-OTRO', 'recuerda lo elegido para la próxima imagen');
    page.once('dialog', d => d.accept());
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Descartar")')]);
    ok((await page.textContent('.alerta')).includes('no se movió nada'), 'descartar no mueve nada');

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/stock/desde-imagen');
    ok(await pc.isVisible('label:has-text("Sacar una foto")'), 'celular: el botón para sacar la foto');
    await leer(pc, FOTO);
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la grilla de revisión no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'stock-imagen-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.goto(BASE + '/stock/desde-imagen');
    ok(r.status() === 403, 'el operador no entra (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    limpiar();
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
  }
  console.log(fallas ? `\n${fallas} fallas en cargar stock desde una imagen.` : '\nCargar stock desde una imagen sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
