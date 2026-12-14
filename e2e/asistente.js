// Recorrido de navegador: asistente de IA flotante (0.87.0, D-228…D-230).
//   node e2e/asistente.js   levanta dos servidores propios: 8099 con la IA simulada (contesta con el manual) y 8079 con la IA apagada (invitación).
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio claro y oscuro, celular, invitación).
// La burbuja está en todas las pantallas; abre el panel con sugerencias; la pregunta vuelve con un enlace a la pantalla; la conversación sigue al
// cambiar de pantalla; Esc la cierra. En el celular es una hoja desde abajo. Sin IA incluida se ve la invitación a contratarla.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_ASIS_PORT || '8099';
const PORT_SIN = process.env.E2E_ASIS_PORT_SIN || '8079';
const BASE = 'http://127.0.0.1:' + PORT;
const BASE_SIN = 'http://127.0.0.1:' + PORT_SIN;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const foto = async (page, nombre) => { if (CAPTURAS) { await page.waitForTimeout(350); await page.screenshot({ path: path.join(CAPTURAS, nombre) }); } };

async function levantar(port, modo) {
  const env = { ...process.env, PORT: port, IA_MODO: modo };
  const s = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch('http://127.0.0.1:' + port + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  return s;
}

async function login(page, base, usuario) {
  await page.goto(base + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function preguntar(page, texto) {
  const antes = await page.locator('.asis-msg-ia').count();
  await page.fill('[data-asis-pregunta]', texto);
  await page.press('[data-asis-pregunta]', 'Enter');
  await page.waitForFunction(n => document.querySelectorAll('.asis-msg-ia').length > n && !document.querySelector('.asis-pensando'), antes);
  return page.locator('.asis-msg-ia').last();
}

(async () => {
  const servidores = [await levantar(PORT, 'simulado'), await levantar(PORT_SIN, 'apagado')];
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  const browser = await chromium.launch();
  const errores = [];
  try {
    // Escritorio, fondo claro
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
    await ctx.addCookies([{ name: 'tema', value: 'claro', url: BASE }]);
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, BASE, 'e2e_admin');
    ok(await page.isVisible('[data-asis-abrir]'), 'la burbuja está en el inicio');
    ok((await page.getAttribute('[data-asistente]', 'data-estado')) === 'activo', 'con IA contesta');
    await page.goto(BASE + '/comprobantes');
    ok(await page.isVisible('[data-asis-abrir]'), 'y en las demás pantallas');
    await page.click('[data-asis-abrir]');
    ok(await page.isVisible('.asis-panel'), 'abre el panel');
    ok(await page.isVisible('[data-asis-sugerencia]'), 'con sugerencias');
    ok(await page.evaluate(() => document.activeElement && document.activeElement.matches('[data-asis-pregunta]')), 'el cursor queda en la consulta');
    await foto(page, '1-panel-escritorio.png');

    const r = await preguntar(page, '¿Cómo hago una nota de crédito?');
    ok((await r.textContent()).includes('nota de crédito'), 'contesta con el manual');
    const enlace = r.locator('a').first();
    ok(await enlace.count() === 1 && (await enlace.getAttribute('href')).startsWith('/comprobantes/nuevo'), 'con el enlace a la pantalla');
    ok(await page.isHidden('[data-asis-sugerencias]'), 'las sugerencias se esconden al conversar');
    await foto(page, '2-respuesta-escritorio.png');

    // la conversación sigue al ir a otra pantalla
    await Promise.all([page.waitForNavigation(), enlace.click()]);
    ok(await page.isVisible('.asis-panel'), 'el panel sigue abierto en la pantalla nueva');
    ok(await page.locator('.asis-msg-yo').count() === 1, 'con la conversación');
    const r2 = await preguntar(page, 'quiero hacer un recibo');
    ok((await r2.innerHTML()).includes('/recibos/nuevo'), 'la segunda respuesta lleva a Nuevo recibo');
    // un enlace de la respuesta que no es del sistema no se arma
    ok(!(await page.innerHTML('[data-asis-mensajes]')).includes('href="http'), 'ningún enlace fuera del sistema');
    await page.keyboard.press('Escape');
    ok(await page.isHidden('.asis-panel'), 'Esc cierra el panel');
    await page.click('[data-asis-abrir]');
    await page.click('[data-asis-nueva]');
    ok(await page.locator('.asis-msg-yo').count() === 0 && await page.isVisible('[data-asis-sugerencia]'), '«Nueva» empieza de cero');

    // Fondo oscuro
    await ctx.addCookies([{ name: 'tema', value: 'oscuro', url: BASE }]);
    await page.goto(BASE + '/');
    await preguntar(page, '¿Cómo cierro la caja?');
    await foto(page, '3-oscuro.png');
    await ctx.close();

    // Celular
    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    await cel.addCookies([{ name: 'tema', value: 'claro', url: BASE }]);
    const p2 = await cel.newPage();
    p2.on('pageerror', e => errores.push(e.message));
    await login(p2, BASE, 'e2e_operador');
    const caja = await p2.locator('[data-asis-abrir]').boundingBox();
    ok(caja && caja.width < 80 && caja.x + caja.width <= 390, 'en el celular la burbuja es solo el ícono');
    await foto(p2, '4-celular-burbuja.png');
    await p2.click('[data-asis-abrir]');
    const hoja = await p2.locator('.asis-panel').boundingBox();
    ok(hoja && Math.abs(hoja.width - 390) < 2, 'el panel ocupa el ancho del celular');
    await preguntar(p2, '¿Cómo agrego un cliente nuevo?');
    const ancho = await p2.evaluate(() => document.documentElement.scrollWidth);
    ok(ancho <= 390, 'no se corre de costado (' + ancho + ')');
    await foto(p2, '5-celular-panel.png');
    await cel.close();

    // Sin IA incluida: invitación
    const inv = await browser.newContext({ viewport: { width: 1366, height: 860 } });
    await inv.addCookies([{ name: 'tema', value: 'claro', url: BASE_SIN }]);
    const p3 = await inv.newPage();
    p3.on('pageerror', e => errores.push(e.message));
    await login(p3, BASE_SIN, 'e2e_admin');
    ok((await p3.getAttribute('[data-asistente]', 'data-estado')) === 'invitacion', 'sin IA es una invitación');
    await p3.click('[data-asis-abrir]');
    ok(await p3.isVisible('[data-asis-invitacion]') && !(await p3.isVisible('[data-asis-pregunta]')), 'no deja preguntar: invita a activarlo');
    ok(await p3.isVisible('.asis-invitacion a:has-text("Quiero activarlo")'), '«Quiero activarlo» lleva al soporte');
    await foto(p3, '6-invitacion.png');
    await inv.close();

    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } catch (e) {
    console.error(e);
    fallas++;
  } finally {
    await browser.close();
    for (const s of servidores) { try { process.kill(-s.pid); } catch (e) {} }
  }
  console.log(fallas === 0 ? 'Asistente: todo bien.' : 'Asistente: ' + fallas + ' con problemas.');
  process.exit(fallas === 0 ? 0 : 1);
})();
