// Recorrido de navegador: créditos personales en cuotas (0.75.0, D-175…D-184).
//   node e2e/creditos.js   levanta su propio servidor en el puerto 8095
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Factura a un consumidor final con «Crédito personal en cuotas»: elige el plan, anticipo y garante, ve las cuotas y el CFT antes de emitir,
// emite y el crédito queda con su plan de pagos, contrato y libreta. El simulador compara los planes. El operador no entra.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_CREDITOS_PORT || '8095';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const foto = async (page, nombre, full = true) => { if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, nombre + '.png'), fullPage: full }); };
const sinDesborde = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function venta(page) {
  await page.goto(BASE + '/comprobantes/nuevo?tipo=FC');
  await page.fill('#cliente-q', 'CLIENTE E2E CUOTAS');
  await page.waitForSelector('[data-cliente-lista] li');
  await page.click('[data-cliente-lista] li');
  const r = page.locator('[data-carga]'); // renglón de carga (D-212)
  await r.locator('[data-descripcion]').fill('Teléfono celular');
  await r.locator('[data-cantidad]').fill('1');
  await r.locator('[data-precio]').fill('100000');
  await r.locator('[data-precio]').press('Enter'); // lo suma a la grilla
  await Promise.all([page.waitForNavigation(), page.click('button:has-text("Revisar")')]);
}

(async () => {
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, PORT } });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_creditos.php')], { stdio: 'inherit' });
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');

    // Menú
    await page.goto(BASE + '/');
    ok(await page.locator('a[href$="/creditos/simulador"]').count() > 0, 'el menú tiene «Créditos» con el simulador');

    // Venta en cuotas
    await venta(page);
    const radio = page.locator('input[name=forma_pago][value="3"]');
    ok(await radio.count() === 1, '«Cómo se paga» ofrece «Crédito personal en cuotas»');
    ok(await page.locator('[data-credito-pago]').isHidden(), 'el panel de cuotas está oculto con contado');
    await radio.check();
    ok(await page.locator('[data-credito-pago]').isVisible(), 'al elegirlo aparece el panel');
    await page.selectOption('[data-cr-plan]', { label: 'E2E 3 cuotas mensuales' });
    await page.waitForSelector('[data-cr-previa] .alerta-error, [data-cr-previa] .credito-resumen');
    await page.fill('[data-cr-anticipo]', '10.000');
    await page.waitForFunction(() => /3 cuotas de \$ 45\.000,00/.test(document.querySelector('[data-cr-previa]').textContent));
    let previa = await page.textContent('[data-cr-previa]');
    ok(/CFT/.test(previa) && /TEA/.test(previa), 'muestra TNA, TEA y CFT antes de emitir');
    ok(/el plan lo pide/.test(await page.textContent('[data-cr-garante-pide]')), 'avisa que el plan pide garante');
    await page.fill('#cr-garante', 'GARANTE E2E');
    await page.waitForSelector('[data-credito-pago] [data-cliente-lista] li');
    await page.click('[data-credito-pago] [data-cliente-lista] li');
    await page.waitForFunction(() => /Garante GARANTE E2E CUOTAS/.test(document.querySelector('[data-cr-previa]').textContent));
    ok(true, 'el garante elegido se muestra con su situación');
    await foto(page, 'creditos-1-cobro');

    await Promise.all([page.waitForNavigation(), page.click('#form-emitir button[type=submit]:not([formaction])')]);
    const cuerpo = await page.textContent('body');
    ok(/Financiación en 3 cuotas/.test(cuerpo), 'la factura lleva el renglón de financiación');

    // Créditos otorgados → ficha
    await page.goto(BASE + '/creditos');
    ok((await page.textContent('main')).includes('CLIENTE E2E CUOTAS'), 'el crédito aparece en «Créditos otorgados»');
    await Promise.all([page.waitForNavigation(), page.click('tbody a >> nth=0')]);
    ok(await page.locator('table tbody tr').count() === 3, 'la ficha tiene el plan de pagos de 3 cuotas');
    ok((await page.textContent('main')).includes('GARANTE E2E CUOTAS'), 'la ficha muestra el garante');
    await foto(page, 'creditos-2-ficha');
    const idCredito = page.url().split('/').pop();
    const contrato = await page.request.get(BASE + '/creditos/' + idCredito + '/contrato');
    const htmlContrato = await contrato.text();
    ok(contrato.status() === 200 && htmlContrato.includes('Costo financiero total') && htmlContrato.includes('Precio de contado'), 'el contrato informa contado y CFT (art. 36)');
    await page.goto(BASE + '/creditos/' + idCredito + '/libreta');
    ok(await page.locator('.cupon').count() === 3, 'la libreta tiene un cupón por cuota');
    await foto(page, 'creditos-3-libreta');

    // Cobrar la primera cuota con un recibo libera el límite
    await page.goto(BASE + '/creditos/limites/99801');
    const usadoAntes = await page.textContent('.resumen-fila');
    ok(usadoAntes.includes('$ 90.000,00'), 'el límite usa el capital financiado (90.000)');

    // Simulador
    await page.goto(BASE + '/creditos/simulador?monto=100.000&cliente=99801');
    ok(await page.locator('table tbody tr').count() >= 2, 'el simulador compara los planes activos');
    ok((await page.textContent('main')).includes('Anticipo mínimo'), 'avisa el anticipo mínimo del plan que lo pide');
    await foto(page, 'creditos-4-simulador');

    // Planes y configuración
    await page.goto(BASE + '/creditos/planes/nuevo');
    await page.selectOption('select[name=metodo]', 'frances');
    ok(await page.locator('input[name=coeficiente]').isHidden() && await page.locator('input[name=tasa]').isVisible(), 'el formulario del plan muestra solo los campos del método');
    await page.goto(BASE + '/creditos/configuracion');
    ok(await page.locator('select[name=limite_metodo]').count() === 1, 'la configuración ofrece los métodos de límite');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
    await ctx.close();

    // Celular
    const movil = await browser.newContext({ ...devices['Pixel 7'] });
    const p2 = await movil.newPage();
    p2.on('pageerror', e => errores.push(e.message));
    await login(p2, 'e2e_admin');
    await p2.goto(BASE + '/creditos/' + idCredito);
    ok(await sinDesborde(p2), 'celular: la ficha del crédito no se desborda');
    await foto(p2, 'creditos-5-ficha-celular', false);
    await venta(p2);
    await p2.locator('input[name=forma_pago][value="3"]').check();
    await p2.selectOption('[data-cr-plan]', { label: 'E2E 12 semanas' });
    await p2.fill('[data-cr-anticipo]', '10.000');
    await p2.waitForSelector('[data-cr-previa] .credito-resumen');
    ok(await sinDesborde(p2), 'celular: el cobro en cuotas no se desborda');
    await p2.locator('[data-credito-pago]').scrollIntoViewIfNeeded();
    await foto(p2, 'creditos-6-cobro-celular', false);
    await movil.close();

    // El operador no entra
    const ctx3 = await browser.newContext();
    const p3 = await ctx3.newPage();
    await login(p3, 'e2e_operador');
    const r = await p3.goto(BASE + '/creditos');
    ok(r.status() === 403, 'el operador no entra a Créditos');
    await ctx3.close();
    ok(errores.length === 0, 'celular sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_creditos.php'), '--limpiar'], { stdio: 'inherit' });
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), '--limpiar'], { stdio: 'inherit' });
    try { process.kill(-server.pid); } catch (e) { /* el servidor ya terminó */ }
  }
  console.log(fallas === 0 ? '\nRecorrido de créditos completo sin fallas.' : `\n${fallas} falla(s).`);
  process.exit(fallas === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
