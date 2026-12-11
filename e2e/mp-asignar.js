// Recorrido de navegador: cobros de Mercado Pago sin asignar (0.85.0, D-219…D-223), en modo simulado, como en la demo para un cliente.
//   node e2e/mp-asignar.js   levanta su propio servidor en el puerto 8097
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio, oscuro y celular).
// Una «compu» mira la bandeja; un «celular» manda transferencias con el simulador. La bandeja avisa (sonido contado en MpIngresos.sonados: el audio
// de verdad no se escucha en el navegador de pruebas), propone el cliente y al confirmar baja la deuda. La segunda vez del mismo pagador ya es confianza alta.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_MP_ASIGNAR_PORT || '8097';
const BASE = 'http://127.0.0.1:' + PORT;
// la parte con IA (0.86.0) usa otro servidor con IA_MODO=simulado sobre la misma base: sin IA la bandeja muestra la invitación
const PORT_IA = process.env.E2E_MP_ASIGNAR_IA_PORT || '8098';
const BASE_IA = 'http://127.0.0.1:' + PORT_IA;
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

// las acciones de la bandeja no recargan la pantalla (el sonido quedaría en pausa): se espera el mensaje
async function accion(page, boton, texto) {
  await page.evaluate(() => { const m = document.querySelector('[data-mp-mensajes]'); if (m) m.innerHTML = ''; });
  await boton.click();
  await page.waitForFunction((t) => (document.querySelector('[data-mp-mensajes]') || {}).textContent.includes(t), texto, { timeout: 10000 });
  return true;
}

async function transferir(cel, pagador, doc, monto, concepto) {
  await cel.goto(BASE + '/mercadopago/asignar/simulador');
  await cel.fill('input[name=pagador]', pagador);
  await cel.fill('input[name=doc]', doc);
  await cel.fill('input[name=monto]', monto);
  await cel.fill('input[name=concepto]', concepto);
  await Promise.all([cel.waitForNavigation(), cel.click('[data-mp-sim-enviar]')]);
  return (await cel.textContent('body')).includes('enviada');
}

(async () => {
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, PORT } });
  const serverIa = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env: { ...process.env, PORT: PORT_IA, IA_MODO: 'simulado' } });
  for (const b of [BASE, BASE_IA]) {
    for (let i = 0; i < 40; i++) { try { if ((await fetch(b + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_mp_recibo.php')], { stdio: 'inherit' }); // Mercado Pago simulado (guarda la configuración)
  execFileSync('php', [path.join(ROOT, 'bin/demo-cobros-mp.php')], { stdio: 'inherit' });
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    page.on('dialog', d => d.accept());
    const sonados = () => page.evaluate(() => (window.MpIngresos ? window.MpIngresos.sonados : -1));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/mercadopago/asignar');
    ok((await page.textContent('h1')).includes('Cobros de Mercado Pago sin asignar'), 'abre la bandeja');
    ok(await page.locator('[data-mp-bandeja-vacia]').count() === 1, 'arranca vacía');
    ok(await page.locator('.mp-sim-qr svg').count() === 1, 'en modo simulado muestra el código para abrir el simulador en el celular');
    await page.click('[data-mp-probar-sonido]');
    ok(await sonados() === 1, '«Probar sonido» suena (y habilita el audio del navegador)');
    ok(await page.evaluate(() => !window.MpIngresos.bloqueado()), 'el audio queda habilitado después del toque');

    const movil = await browser.newContext({ ...devices['Pixel 7'] });
    const cel = await movil.newPage();
    cel.on('pageerror', e => errores.push(e.message));
    await login(cel, 'e2e_admin');

    // 1. Pedro transfiere 30.000 «cuenta Juan»: la bandeja se entera sola (pregunta cada 10 s), suena y propone a Juan
    ok(await transferir(cel, 'Pedro Gómez', '20-12345678-9', '30.000', 'cuenta Juan'), 'celular: transferencia de Pedro enviada');
    await foto(cel, 'mp-asignar-0-simulador-celular');
    await page.waitForSelector('[data-mp-fila]', { timeout: 20000 });
    ok(await sonados() === 2, 'sonó al entrar la transferencia');
    ok(await page.locator('.mp-aviso').count() >= 1, 'muestra el cartel del ingreso');
    let fila = page.locator('[data-mp-fila]').first();
    ok((await fila.textContent()).includes('JUAN MERCERIA') && await fila.getAttribute('data-confianza') === 'M', 'propone a JUAN MERCERIA con confianza media');
    ok((await fila.textContent()).includes('Cancela 1 factura'), 'cancela la factura de 30.000');
    await foto(page, 'mp-asignar-1-bandeja');
    const url = page.url();
    ok(await accion(page, fila.locator('[data-mp-confirmar]'), 'emitido y la deuda bajó'), 'confirmar emite el recibo');
    ok(page.url() === url && await sonados() === 2, 'sin recargar la pantalla (el sonido sigue habilitado)');
    ok((await page.textContent('[data-mp-recientes]')).includes('JUAN MERCERIA'), 'queda en «Asignados hace poco»');

    // 2. Pedro otra vez, 70.000 sin concepto: ya sabe que paga por Juan → confianza alta
    ok(await transferir(cel, 'Pedro Gómez', '20-12345678-9', '70.000', ''), 'celular: segunda transferencia de Pedro');
    await page.waitForSelector('[data-mp-fila][data-confianza="A"]', { timeout: 20000 });
    ok(await sonados() === 3, 'sonó otra vez');
    ok((await page.locator('[data-mp-fila]').first().textContent()).includes('Este pagador ya pagó por este cliente'), 'explica que lo aprendió');
    ok(await accion(page, page.locator('[data-mp-confirmar-altas]'), 'Se asignó 1 cobro'), 'confirma la de confianza alta');

    // 3. Carlos, 8.000: nada coincide → elegir a Lucas a mano (queda debiendo 4.000)
    ok(await transferir(cel, 'Carlos Díaz', '', '8.000', ''), 'celular: transferencia de Carlos');
    await page.waitForSelector('[data-mp-fila][data-confianza="B"]', { timeout: 20000 });
    fila = page.locator('[data-mp-fila]').first();
    ok((await fila.textContent()).includes('¿Es de'), 'confianza baja: sugiere candidatos');
    ok(await page.locator('[data-mp-ia-invitacion]').count() === 1 && await page.locator('[data-mp-ia-preguntar]').count() === 0,
      'sin lecturas de IA: invitación «Con IA incluida» y ningún botón de IA');
    await Promise.all([page.waitForNavigation(), fila.locator('[data-mp-elegir]').click()]);
    await page.fill('#cliente-q', 'LUCAS');
    await page.waitForSelector('[data-cliente-lista] li');
    await Promise.all([page.waitForNavigation(), page.click('[data-cliente-lista] li')]);
    ok((await page.inputValue('[data-mp-imputar]')) === '8.000,00', 'propone cancelar 8.000 de la deuda de Lucas (por antigüedad)');
    ok((await page.textContent('[data-mp-a-cuenta]')).includes('0,00'), 'no queda nada a cuenta');
    await page.fill('[data-mp-imputar]', '9.000');
    ok(await page.locator('[data-mp-asignar-confirmar]').isDisabled(), 'no deja cancelar más de lo que entró');
    await page.fill('[data-mp-imputar]', '8.000');
    await foto(page, 'mp-asignar-2-elegir');
    await Promise.all([page.waitForNavigation(), page.click('[data-mp-asignar-confirmar]')]);
    ok(page.url().endsWith('/mercadopago/asignar') && (await page.textContent('[data-mp-recientes]')).includes('LUCAS MODAS'), 'asignado a Lucas');

    // 4. Deshacer: el recibo de Lucas se anula y el cobro vuelve a la bandeja
    ok(await accion(page, page.locator('[data-mp-deshacer]').first(), 'Deshecho'), 'deshacer anula el recibo');
    ok(await page.locator('[data-mp-fila]').count() === 1, 'el cobro de Carlos vuelve a la bandeja');
    await accion(page, page.locator('[data-mp-no-es]').first(), 'no es cobranza');
    ok(await page.locator('[data-mp-bandeja-vacia]').count() === 1, '«No es cobranza» lo saca de la bandeja');

    // La cuenta de Juan quedó en cero
    await page.goto(BASE + '/cuenta-corriente?cliente=99751');
    ok(/Saldo[\s\S]{0,80}\$\s*0(,00)?\b/.test(await page.textContent('body')) || !(await page.textContent('body')).includes('100.000'), 'la deuda de Juan bajó a cero');

    // «Simular ingreso» de la pantalla de ingresos: vuelve y lo anuncia (antes no sonaba)
    await page.goto(BASE + '/mercadopago/ingresos');
    await page.fill('input[name=monto]', '1.234');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Simular ingreso")')]);
    await page.waitForSelector('.mp-aviso', { timeout: 5000 });
    ok((await page.textContent('.mp-avisos')).includes('1.234,00'), '«Simular ingreso» se anuncia al volver (cartel; antes no aparecía ni sonaba)');

    // Con IA (simulada): «Preguntarle a la IA» por un cobro que las reglas no saben de quién es, sin recargar, y confirmar lo que propone
    ok(await transferir(cel, 'Rosa Ibáñez', '', '5.000', 'lo de la semana'), 'celular: transferencia de Rosa');
    await page.goto(BASE_IA + '/mercadopago/asignar');
    await page.click('[data-mp-probar-sonido]');
    fila = page.locator('[data-mp-fila][data-confianza="B"]').first();
    ok(await page.locator('[data-mp-ia-invitacion]').count() === 0 && await page.locator('[data-mp-ia-todas]').count() === 1, 'con IA: sin invitación y con «Preguntarle a la IA por…»');
    const urlIa = page.url();
    ok(await accion(page, fila.locator('[data-mp-ia-preguntar]'), 'La IA propone'), '«Preguntarle a la IA» contesta');
    fila = page.locator('[data-mp-fila]', { has: page.locator('[data-mp-ia]') }).first();
    ok((await fila.locator('[data-mp-ia-motivo]').textContent()).includes('IA simulada'), 'muestra lo que propone la IA y por qué');
    ok(page.url() === urlIa && await page.evaluate(() => !window.MpIngresos.bloqueado()), 'sin recargar (el sonido sigue habilitado)');
    await foto(page, 'mp-asignar-5-ia');
    const propuesto = (await fila.locator('[data-mp-ia-cliente]').textContent()).trim();
    ok(await accion(page, fila.locator('[data-mp-confirmar-ia]'), 'emitido y la deuda bajó'), 'confirmar lo de la IA emite el recibo');
    ok((await page.textContent('[data-mp-recientes]')).includes('lo propuso la IA') && (await page.textContent('[data-mp-recientes]')).includes(propuesto),
      'queda en «Asignados hace poco» como propuesto por la IA');
    ok(await accion(page, page.locator('[data-mp-deshacer]').first(), 'Deshecho'), 'lo de la IA también se deshace');
    ok(await page.locator('[data-mp-fila] [data-mp-ia]').count() === 1, 'vuelve a la bandeja con la propuesta guardada (no gasta otra lectura)');

    // Oscuro y celular
    await page.goto(BASE + '/mercadopago/asignar');
    await page.evaluate(() => { document.documentElement.setAttribute('data-tema', 'oscuro'); });
    await foto(page, 'mp-asignar-3-oscuro');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
    await ctx.close();

    ok(await transferir(cel, 'María López', '', '45.500', ''), 'celular: transferencia de María');
    await cel.goto(BASE + '/mercadopago/asignar');
    fila = cel.locator('[data-mp-fila]').first();
    ok((await fila.textContent()).includes('ANA TEXTIL SRL'), 'celular: propone a ANA TEXTIL (el monto es justo su deuda)');
    ok(await sinDesborde(cel), 'celular: la bandeja no se desborda');
    await foto(cel, 'mp-asignar-4-bandeja-celular');
    await movil.close();
    ok(errores.length === 0, 'celular sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    execFileSync('php', [path.join(ROOT, 'bin/demo-cobros-mp.php'), '--limpiar'], { stdio: 'ignore' }); // los clientes de la demo quedan inactivos (el kiosco elige un consumidor final)
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_mp_recibo.php'), '--limpiar'], { stdio: 'inherit' });
    execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), '--limpiar'], { stdio: 'inherit' });
    try { process.kill(-server.pid); } catch (e) { /* el servidor ya terminó */ }
    try { process.kill(-serverIa.pid); } catch (e) { /* el servidor ya terminó */ }
  }
  console.log(fallas === 0 ? '\nRecorrido de cobros de Mercado Pago sin asignar completo sin fallas.' : `\n${fallas} falla(s).`);
  process.exit(fallas === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
