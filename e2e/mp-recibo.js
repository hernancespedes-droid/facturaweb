// Recorrido de navegador: recibo de cuenta corriente con Mercado Pago (0.77.0, D-189), en modo simulado.
//   node e2e/mp-recibo.js   levanta su propio servidor en el puerto 8096
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// El recibo no deja elegir «MERCADO PAGO» a mano: «Cobrar con Mercado Pago» deja el cobro pendiente (la factura sigue debiéndose) y el recibo
// se emite recién cuando se acredita el pago (botón del simulador). La venta tampoco ofrece Mercado Pago entre los medios de pago.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_MP_RECIBO_PORT || '8096';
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

(async () => {
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, PORT } });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_mp_recibo.php')], { stdio: 'inherit' });
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    page.on('dialog', d => d.accept());
    // la impresión del navegador no se puede tocar: se reemplaza por una que cuenta y avisa que terminó (como cuando el cajero cierra el diálogo)
    await page.addInitScript(() => { window.print = () => { sessionStorage.setItem('impresos', String(+(sessionStorage.getItem('impresos') || 0) + 1)); window.dispatchEvent(new Event('afterprint')); }; });
    const impresos = () => page.evaluate(() => +(sessionStorage.getItem('impresos') || 0));
    await login(page, 'e2e_admin');

    // Recibo: la factura B de 1.000 del cliente E2E MP
    await page.goto(BASE + '/recibos/nuevo?cliente=99811');
    ok(await page.locator('[data-fpago] option[value="MP"]').count() === 0, 'el recibo no deja elegir «MERCADO PAGO» a mano');
    const boton = page.locator('[data-recibo-mp]');
    ok(await boton.count() === 1, 'el recibo ofrece «Cobrar con Mercado Pago»');
    await page.click('[data-cobrar-todo]');
    ok((await page.textContent('[data-t-neto]')).includes('1.000,00'), 'se cobra toda la deuda (factura B de 1.000)');
    await foto(page, 'mp-recibo-1-formulario');
    await Promise.all([page.waitForNavigation(), boton.click()]);
    ok(page.url().includes('/mercadopago/cobro/'), 'va a la pantalla del cobro');
    const cuerpo = await page.textContent('body');
    ok(cuerpo.includes('Pendiente de pago') && cuerpo.includes('Recibo a CLIENTE E2E MP') && cuerpo.includes('no tiene número ni cancela la deuda'), 'el cobro queda pendiente y explica que el recibo todavía no existe');
    ok(cuerpo.includes('1.000,00'), 'por el importe del recibo');
    await foto(page, 'mp-recibo-2-cobro');
    const urlCobro = page.url();

    // Mientras tanto la factura sigue debiéndose
    await page.goto(BASE + '/cuenta-corriente/cliente/99811');
    ok(!(await page.textContent('body')).includes('Recibo 0'), 'todavía no hay recibo en la cuenta');

    // Se acredita el pago (simulador): el recibo se emite solo
    await page.goto(urlCobro.replace('/cobro/', '/simulador/'));
    const antes = await impresos();
    await page.click('button:has-text("Simular pago aprobado")');
    // D-191: acreditado → imprime el recibo solo → al terminar vuelve al recibo
    await page.waitForURL(/\/recibos\/\d+$/, { timeout: 15000 });
    ok(await impresos() === antes + 1, 'pago acreditado: el recibo se imprimió solo y volvió al recibo');
    ok((await page.textContent('body')).includes('MERCADO PAGO'), 'el recibo dice que se pagó con Mercado Pago');
    await page.goto(BASE + '/recibos/nuevo?cliente=99811');
    ok((await page.textContent('body')).includes('no tiene deuda pendiente'), 'la factura quedó cancelada');

    // Listado de cobros: lleva al recibo
    await page.goto(BASE + '/mercadopago');
    ok(await page.locator('a:has-text("Ver recibo")').count() > 0, 'Cobros con Mercado Pago lleva al recibo');

    // Venta: «Cómo se paga» tampoco ofrece Mercado Pago a mano
    await page.goto(BASE + '/comprobantes/nuevo?tipo=FC');
    await page.fill('#cliente-q', 'CLIENTE E2E MP');
    await page.waitForSelector('[data-cliente-lista] li');
    await page.click('[data-cliente-lista] li');
    const r = page.locator('[data-carga]'); // renglón de carga (D-212)
    await r.locator('[data-descripcion]').fill('Servicio E2E');
    await r.locator('[data-cantidad]').fill('1');
    await r.locator('[data-precio]').fill('100');
    await r.locator('[data-precio]').press('Enter'); // lo suma a la grilla
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Revisar")')]);
    ok(await page.locator('option[value="MP"]').count() === 0, 'la venta no deja elegir «MERCADO PAGO» entre los medios');
    ok(await page.locator('button.btn-mp').count() >= 1, 'la venta se cobra con Mercado Pago solo con el botón');

    // Kiosco (D-190): «Cobrar venta» se abre sola y trae «Cobrar con Mercado Pago» adentro; la venta sale recién al acreditarse
    await page.goto(BASE + '/kiosco');
    await page.fill('[data-buscar]', 'ABONO');
    await page.waitForSelector('.k-tarjeta');
    await page.locator('.k-tarjeta').first().click();
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Cobrar")')]);
    await page.waitForSelector('dialog[data-cobro][open]');
    const mpVentana = page.locator('dialog[data-cobro] [data-cobro-mp]');
    ok(await mpVentana.isVisible(), 'kiosco: la ventana «Cobrar venta» ofrece «Cobrar con Mercado Pago»');
    ok(await page.locator('dialog[data-cobro] option[value="MP"]').count() === 0, 'kiosco: Mercado Pago no está entre los medios a mano');
    if (CAPTURAS) await page.locator('dialog[data-cobro]').screenshot({ path: path.join(CAPTURAS, 'mp-recibo-5-kiosco-ventana.png') });
    await Promise.all([page.waitForNavigation(), mpVentana.click()]);
    ok(page.url().includes('/mercadopago/cobro/') && (await page.textContent('body')).includes('Pendiente de pago'), 'kiosco: queda el cobro pendiente con el QR');
    await page.click('a:has-text("Ir al simulador de pago")');
    const antesK = await impresos();
    await page.click('button:has-text("Simular pago aprobado")');
    await page.waitForURL(/\/kiosco\?hecho=/, { timeout: 15000 });
    ok(await impresos() === antesK + 1 && (await page.textContent('body')).includes('Venta registrada'), 'kiosco: acreditado, imprime el ticket solo y vuelve al kiosco listo para otra venta');
    // la hoja de impresión tiene el botón para volver por si no se imprime
    const hecho = page.url().split('hecho=')[1];
    await page.goto(BASE + '/comprobantes/' + hecho + '/imprimir?desde=kiosco');
    ok(await page.locator('[data-volver]').count() === 0, 'sin auto, la hoja no vuelve sola');
    // un cobro pendiente se simula desde el listado
    await page.goto(BASE + '/kiosco');
    await page.fill('[data-buscar]', 'ABONO');
    await page.waitForSelector('.k-tarjeta');
    await page.locator('.k-tarjeta').first().click();
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Cobrar")')]);
    await Promise.all([page.waitForNavigation(), page.locator('dialog[data-cobro] [data-cobro-mp]').click()]);
    await page.goto(BASE + '/mercadopago');
    ok(await page.locator('a:has-text("Simular pago")').count() > 0, 'Cobros con Mercado Pago: el pendiente tiene «Simular pago»');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
    await ctx.close();

    // Celular
    const movil = await browser.newContext({ ...devices['Pixel 7'] });
    const p2 = await movil.newPage();
    p2.on('pageerror', e => errores.push(e.message));
    p2.on('dialog', d => d.accept());
    await login(p2, 'e2e_admin');
    await p2.goto(BASE + '/recibos/nuevo?cliente=99811');
    await p2.fill('input[name=anticipo]', '500');
    await Promise.all([p2.waitForNavigation(), p2.click('[data-recibo-mp]')]);
    ok(p2.url().includes('/mercadopago/cobro/') && (await p2.textContent('body')).includes('500,00'), 'celular: cobro a cuenta con Mercado Pago');
    ok(await sinDesborde(p2), 'celular: la pantalla del cobro no se desborda');
    await foto(p2, 'mp-recibo-4-cobro-celular');
    await Promise.all([p2.waitForNavigation(), p2.click('button:has-text("Cancelar el cobro")')]);
    ok(p2.url().includes('/recibos/nuevo?cliente=99811') && (await p2.textContent('body')).includes('No se emitió nada'), 'cancelar vuelve al recibo del mismo cliente sin emitir nada');
    await movil.close();
    ok(errores.length === 0, 'celular sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_mp_recibo.php'), '--limpiar'], { stdio: 'inherit' });
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), '--limpiar'], { stdio: 'inherit' });
    try { process.kill(-server.pid); } catch (e) { /* el servidor ya terminó */ }
  }
  console.log(fallas === 0 ? '\nRecorrido de recibo con Mercado Pago completo sin fallas.' : `\n${fallas} falla(s).`);
  process.exit(fallas === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
