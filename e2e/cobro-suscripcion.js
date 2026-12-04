// Recorrido de navegador: cobro de la suscripción de FacturaWeb con Mercado Pago (0.72.0, D-168…D-170), con Mercado Pago SIMULADO.
//   node e2e/cobro-suscripcion.js   levanta su propio servidor en el puerto 8087 (MP_MODO=simulado)
// Necesita la base facturaweb_test_inst (la misma de tests/InstanciasTest.php); si no está, se saltea avisando.
// El Master crea la suscripción desde Administrar, ve el link, el cliente «adhiere la tarjeta» en el simulador, se rechaza una cuota
// (la instalación pasa a Aviso) y se cobra otra (vuelve a Activa); al final la cancela. También en celular.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const fs = require('fs');

const PORT = process.env.E2E_COBRO_PORT || '8087';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CAPTURAS = path.join(__dirname, 'capturas');
const CLAVE = 'E2e-Prueba-2026';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const sinDesborde = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));
const fixture = (arg) => String(execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_instancia.php'), arg]));
const estadoInstancia = (host) => php('echo App\\Modules\\Instancias\\Suscripcion::estado((array) (App\\Modules\\Instancias\\InstanciasService::config($argv[1])["suscripcion"] ?? []));', host).trim();

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
}

(async () => {
  const inst = JSON.parse(fixture('crear'));
  if (!inst.ok) {
    console.log('  (se saltea: falta la base facturaweb_test_inst)');
    process.exit(0);
  }
  const env = { ...process.env, PORT, MP_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  php("$pdo->exec(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\"); $pdo->prepare(\"INSERT INTO usuarios (usuario, nombre, password_hash, rol_id) SELECT 'e2e_master', 'Master E2E', ?, id FROM roles WHERE codigo = 'master'\")->execute([password_hash($argv[1], PASSWORD_DEFAULT)]);", CLAVE);
  php("$pdo->prepare(\"DELETE c FROM mp_suscripciones_cuotas c JOIN mp_suscripciones s ON s.id = c.suscripcion_id WHERE s.instancia = ?\")->execute([$argv[1]]); $pdo->prepare(\"DELETE FROM mp_suscripciones WHERE instancia = ?\")->execute([$argv[1]]);", inst.host);
  fs.mkdirSync(CAPTURAS, { recursive: true });
  const browser = await chromium.launch();
  try {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 } });
    const page = await ctx.newPage();
    const errores = [];
    page.on('pageerror', e => errores.push(e.message));
    page.on('dialog', d => d.accept());

    await login(page, 'e2e_master');
    await page.goto(BASE + '/sistema/mercadopago');
    ok(await page.locator('[data-mp-url-webhook]').count() === 1 && await page.locator('select[name=mp_modo]').count() === 1, 'Sistema → Mercado Pago del master');
    await page.screenshot({ path: path.join(CAPTURAS, 'mp-master.png'), fullPage: true });
    await page.goto(BASE + '/instancias/editar?host=' + inst.host);
    const seccion = page.locator('#cobro-mp');
    ok(await seccion.count() === 1, 'Administrar tiene «Cobro con Mercado Pago»');
    ok((await page.textContent('#mp-cliente [data-mp-url-webhook]')).includes(inst.host + '/api/v1/mercadopago/webhook'), 'Administrar tiene «Mercado Pago del cliente» con su URL de notificaciones');
    await seccion.locator('input[name=mail]').fill('cliente@ejemplo.com');
    await seccion.locator('input[name=importe]').fill('15000');
    await Promise.all([page.waitForNavigation(), seccion.locator('[data-mp-subscription-cta]').click()]);
    ok((await page.getAttribute('[data-mp-sus-estado]', 'data-mp-sus-estado')) === 'pending', 'queda esperando que el cliente adhiera la tarjeta');
    const link = await page.inputValue('[data-mp-sus-link]');
    ok(link.includes('/instancias/cobro/simulador?ref=SUS-'), 'muestra el link para el cliente');
    await page.screenshot({ path: path.join(CAPTURAS, 'cobro-suscripcion-link.png'), fullPage: true });

    await page.goto(link);
    await Promise.all([page.waitForNavigation(), page.click('button[value=autorizar]')]);
    ok((await page.getAttribute('[data-mp-sus-estado]', 'data-mp-sus-estado')) === 'authorized', 'el cliente adhirió la tarjeta: activa');
    await page.goto(link);
    await Promise.all([page.waitForNavigation(), page.click('button[value=rechazada]')]);
    ok(estadoInstancia(inst.host) === 'aviso', 'cuota rechazada: la instalación pasa a Aviso');
    await page.goto(link);
    await Promise.all([page.waitForNavigation(), page.click('button[value=cobrada]')]);
    ok(estadoInstancia(inst.host) === 'activa', 'cuota cobrada: la instalación vuelve a Activa');
    ok(await page.locator('#cobro-mp tbody tr').count() === 2, 'se ven las dos cuotas');
    await page.screenshot({ path: path.join(CAPTURAS, 'cobro-suscripcion-cuotas.png'), fullPage: true });

    await page.fill('#cobro-mp input[name=importe]', '18500');
    await Promise.all([page.waitForNavigation(), page.click('#cobro-mp button[value=importe]')]);
    ok((await page.textContent('#cobro-mp')).includes('18.500'), 'cambia el importe mensual');
    await Promise.all([page.waitForNavigation(), page.click('#cobro-mp button[value=cancelar]')]);
    ok(await page.locator('#cobro-mp [data-mp-subscription-cta]').count() === 1, 'cancelada: se puede crear otra');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));

    const movil = await browser.newContext({ ...devices['Pixel 7'] });
    const p2 = await movil.newPage();
    await login(p2, 'e2e_master');
    await p2.goto(BASE + '/sistema/mercadopago');
    ok(await sinDesborde(p2), 'celular: Sistema → Mercado Pago no se desborda');
    await p2.goto(BASE + '/instancias/editar?host=' + inst.host + '#cobro-mp');
    ok(await sinDesborde(p2), 'celular: la pantalla no se desborda');
    await p2.locator('#cobro-mp').screenshot({ path: path.join(CAPTURAS, 'cobro-suscripcion-celular.png') });
    await movil.close();
  } finally {
    await browser.close();
    php("$pdo->exec(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\");");
    php("$pdo->prepare(\"DELETE c FROM mp_suscripciones_cuotas c JOIN mp_suscripciones s ON s.id = c.suscripcion_id WHERE s.instancia = ?\")->execute([$argv[1]]); $pdo->prepare(\"DELETE FROM mp_suscripciones WHERE instancia = ?\")->execute([$argv[1]]);", inst.host);
    fixture('--limpiar');
    try { process.kill(-server.pid); } catch (e) {}
  }
  console.log(fallas === 0 ? '\nRecorrido de cobro de suscripción completo sin fallas.' : `\n${fallas} falla(s).`);
  process.exit(fallas === 0 ? 0 : 1);
})().catch(e => { console.error(e); try { fixture('--limpiar'); } catch (x) {} process.exit(1); });
