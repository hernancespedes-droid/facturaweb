// Recorrido de navegador: «Copiar comprobante» (0.78.0, D-192). Se emite una factura, se copia desde su ficha, se cambia
// la cantidad y se emite la copia.
//   node e2e/copiar-comprobante.js   levanta su propio servidor en el puerto 8097 (ARCA en modo interno)
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const fs = require('fs');

const PORT = process.env.E2E_COPIAR_PORT || '8097';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CAPTURAS = path.join(__dirname, 'capturas');
const CLAVE = 'E2e-Prueba-2026';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };

function cuitAlAzar() {
  for (;;) {
    const base = '30' + String(Math.floor(Math.random() * 1e8)).padStart(8, '0');
    const pesos = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
    let dv = 11 - (base.split('').reduce((a, d, i) => a + Number(d) * pesos[i], 0) % 11);
    if (dv === 10) continue;
    if (dv === 11) dv = 0;
    return base + dv;
  }
}

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
}
const enviar = (page, sel = 'form.card button[type=submit]') => Promise.all([page.waitForNavigation(), page.click(sel)]);
async function emitirCobro(page) {
  await page.click('button:has-text("Emitir")');
  let abierta = false;
  try { abierta = await page.isVisible('dialog[data-cobro][open]'); } catch (e) { abierta = false; }
  if (abierta) await page.click('[data-confirmar-cobro]');
}

(async () => {
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, AFIP_MODO: 'interno', PORT } });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  fs.mkdirSync(CAPTURAS, { recursive: true });
  const browser = await chromium.launch();
  try {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 } });
    const page = await ctx.newPage();
    const errores = [];
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');

    await page.goto(BASE + '/tablas/parametros');
    await page.fill('#f-empresa', 'EMPRESA DE PRUEBA E2E SA');
    await page.fill('#f-cuit', '30-70765648-0');
    await page.selectOption('#f-iva', '1');
    await enviar(page);
    await page.goto(BASE + '/clientes/nuevo');
    await page.fill('#f-razon_social', 'CLIENTE E2E COPIAR SRL');
    await page.selectOption('#f-iva', '1');
    await page.fill('#f-cuit', cuitAlAzar());
    await enviar(page);

    // la factura original
    await page.goto(BASE + '/comprobantes/nuevo?tipo=FC');
    await page.fill('#cliente-q', 'E2E COPIAR');
    await page.waitForSelector('[data-cliente-lista] li');
    await page.click('[data-cliente-lista] li');
    const r = page.locator('[data-carga]'); // renglón de carga (D-212)
    await r.locator('[data-descripcion]').fill('Abono mensual de mantenimiento');
    await r.locator('[data-cantidad]').fill('1');
    await r.locator('[data-precio]').fill('1000');
    await r.locator('[data-precio]').press('Enter'); // lo suma a la grilla
    await page.fill('textarea[name=observaciones], input[name=observaciones]', 'Contrato 15');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Revisar")')]);
    await Promise.all([page.waitForNavigation(), emitirCobro(page)]);
    const urlOriginal = page.url();
    ok(/\/comprobantes\/\d+$/.test(urlOriginal), 'la factura original queda emitida');

    // copiar desde la ficha
    await Promise.all([page.waitForNavigation(), page.click('a:has-text("Copiar comprobante")')]);
    let cuerpo = await page.textContent('body');
    ok(cuerpo.includes('Copia de'), 'el formulario avisa de qué es copia');
    ok(await page.inputValue('#cliente-q') !== '' || cuerpo.includes('CLIENTE E2E COPIAR SRL'), 'viene el cliente');
    const r2 = page.locator('[data-renglon]').nth(0);
    ok(await r2.locator('[data-descripcion]').inputValue() === 'Abono mensual de mantenimiento', 'viene el renglón con su descripción');
    ok((await page.inputValue('textarea[name=observaciones], input[name=observaciones]')) === 'Contrato 15', 'vienen las observaciones');
    await page.screenshot({ path: path.join(CAPTURAS, 'copiar-comprobante-form.png'), fullPage: true });

    // se cambia algo y se emite la copia
    await r2.locator('[data-cantidad]').fill('2');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Revisar")')]);
    await Promise.all([page.waitForNavigation(), emitirCobro(page)]);
    cuerpo = await page.textContent('body');
    ok(/\/comprobantes\/\d+$/.test(page.url()) && page.url() !== urlOriginal, 'la copia es un comprobante nuevo');
    ok(cuerpo.includes('Abono mensual de mantenimiento') && cuerpo.includes('2.000,00'), 'la copia sale con el cambio (2 × 1.000)');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
    const urlCopia = page.url();
    await ctx.close();

    const movil = await browser.newContext({ ...devices['Pixel 7'] });
    const p2 = await movil.newPage();
    await login(p2, 'e2e_admin');
    await p2.goto(urlCopia);
    ok(await p2.isVisible('a:has-text("Copiar comprobante")'), 'celular: el botón está en la ficha');
    await p2.click('a:has-text("Copiar comprobante")');
    await p2.waitForLoadState();
    ok(await p2.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: el formulario copiado no se desborda');
    await p2.screenshot({ path: path.join(CAPTURAS, 'copiar-comprobante-celular.png') });
    await movil.close();
  } finally {
    await browser.close();
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), '--limpiar'], { stdio: 'inherit' });
    process.kill(-server.pid);
  }
  console.log(fallas === 0 ? '\nRecorrido de copiar comprobante completo sin fallas.' : `\n${fallas} falla(s).`);
  process.exit(fallas === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
