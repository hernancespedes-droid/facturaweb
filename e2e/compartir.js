// Recorrido de navegador: compartir listados por WhatsApp o mail (0.79.0, D-193; public/assets/compartir-listado.js).
//   node e2e/compartir.js   levanta su propio servidor en el puerto 8093
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Al lado de cada «Excel» hay «Compartir»: la ventana arma un enlace de descarga (que se baja sin sesión), abre WhatsApp con el enlace,
// ofrece Excel o PDF en las grillas y manda por mail (el envío en sí lo prueban las pruebas de PHP con un SMTP de mentira).
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_COMPARTIR_PORT || '8093';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const foto = async (page, nombre) => { if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, nombre + '.png') }); };

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function copiarEnlace(page) {
  await page.locator('dialog.ventana-compartir [data-enlace]').evaluate(i => { i.value = ''; });
  await page.locator('dialog.ventana-compartir [data-copiar]').click();
  await page.waitForFunction(() => /\/compartido\//.test(document.querySelector('dialog.ventana-compartir [data-enlace]').value), null, { timeout: 10000 });
  return page.locator('dialog.ventana-compartir [data-enlace]').inputValue();
}

(async () => {
  const env = { ...process.env, PORT };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 } });
    await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: BASE });
    // WhatsApp no se abre de verdad: se responde acá y se mira la dirección.
    await ctx.route('https://wa.me/**', r => r.fulfill({ status: 200, contentType: 'text/html', body: '<p>wa</p>' }));
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');

    // Grilla común (usuarios): «Compartir» al lado de «Excel»
    await page.goto(BASE + '/usuarios');
    const btn = page.locator('.grilla-barra [data-compartir-listado]').first();
    ok(await btn.isVisible(), 'grilla: «Compartir» al lado de «Excel»');
    await btn.click();
    const dlg = page.locator('dialog.ventana-compartir');
    ok(await dlg.isVisible(), 'abre la ventana para compartir');
    ok((await dlg.locator('[data-que]').textContent()).trim().length > 0, 'muestra qué se comparte');
    ok(await dlg.locator('[data-formatos]').isVisible(), 'en una grilla se elige Excel o PDF');
    ok(!(await dlg.locator('[data-compartir-archivo]').isVisible()), 'en la PC no aparece «Compartir el archivo…» (es del celular)');
    await foto(page, '1-compartir-escritorio');

    const enlace = await copiarEnlace(page);
    ok(/^http:\/\/127\.0\.0\.1:\d+\/compartido\/[0-9a-f]{48}$/.test(enlace), 'crea el enlace de descarga');
    ok(/Enlace copiado/.test(await dlg.locator('[data-estado]').textContent()), 'avisa que lo copió');
    const r1 = await fetch(enlace); // sin sesión, como quien lo recibe por WhatsApp
    ok(r1.status === 200 && /spreadsheetml/.test(r1.headers.get('content-type') || ''), 'el enlace baja el Excel sin entrar al sistema');

    await dlg.locator('[data-formato="pdf"]').click();
    const enlacePdf = await copiarEnlace(page);
    ok(enlacePdf !== enlace, 'al cambiar el formato arma otro enlace');
    const r2 = await fetch(enlacePdf);
    const cuerpo = Buffer.from(await r2.arrayBuffer()).toString('latin1');
    ok(r2.status === 200 && (r2.headers.get('content-type') || '') === 'application/pdf' && cuerpo.startsWith('%PDF'), 'en PDF baja el PDF de la grilla');

    // WhatsApp: abre wa.me con el número y el enlace
    await dlg.locator('[data-wa-numero]').fill('11 15 2345-6789');
    const [wa] = await Promise.all([ctx.waitForEvent('page'), dlg.locator('[data-wa]').click()]);
    await wa.waitForURL(/wa\.me/, { timeout: 10000 });
    const u = new URL(wa.url());
    ok(u.pathname === '/5491123456789', 'WhatsApp con el número en formato internacional (' + u.pathname + ')');
    ok(/\/compartido\/[0-9a-f]{48}/.test(u.searchParams.get('text') || '') && /vale hasta el \d{2}\/\d{2}\/\d{4}/.test(u.searchParams.get('text')), 'el mensaje lleva el enlace y hasta cuándo vale');
    await wa.close();
    ok(/se abrió WhatsApp/.test(await dlg.locator('[data-estado]').textContent()), 'avisa que abrió WhatsApp');

    // Mail: sin destinatario no envía; sin SMTP lo explica
    const mailBtn = dlg.locator('[data-enviar-mail]');
    if (await mailBtn.isDisabled()) {
      ok(await dlg.locator('[data-sin-mail]').isVisible(), 'sin mail de salida: explica dónde se configura');
    } else {
      await dlg.locator('[data-para]').fill('');
      await mailBtn.click();
      ok(/Escribí a qué mail/.test(await dlg.locator('[data-estado]').textContent()), 'mail: pide el destinatario');
    }
    await dlg.locator('[data-cerrar]').click();
    ok(!(await dlg.isVisible()), 'se cierra');

    // Listado con Excel propio (recibos): también se comparte, en Excel o en el PDF de su grilla
    await page.goto(BASE + '/recibos');
    const btn2 = page.locator('a[href*="excel=1"] + [data-compartir-listado]');
    ok(await btn2.count() === 1, 'listado con Excel propio: «Compartir» al lado');
    await btn2.click();
    const conGrilla = await page.locator('main table.table').count() > 0; // sin recibos no hay grilla: solo Excel
    ok(await page.locator('dialog.ventana-compartir [data-formatos]').isVisible() === conGrilla, conGrilla ? 'con grilla también ofrece PDF' : 'sin grilla, solo Excel');
    if (conGrilla) await page.locator('dialog.ventana-compartir [data-formato="xlsx"]').click();
    const enlace3 = await copiarEnlace(page);
    const r3 = await fetch(enlace3);
    ok(r3.status === 200, 'el enlace del listado de recibos baja el archivo');
    if (conGrilla) {
      await page.locator('dialog.ventana-compartir [data-formato="pdf"]').click();
      const r3b = await fetch(await copiarEnlace(page));
      ok(r3b.status === 200 && (r3b.headers.get('content-type') || '') === 'application/pdf', 'recibos en PDF');
    }
    await page.locator('dialog.ventana-compartir [data-cerrar]').click();

    // Subdiario de IVA ventas: el PDF es el de «Imprimir para el libro»
    await page.goto(BASE + '/listados/iva-ventas');
    await page.locator('a[href*="excel=1"] + [data-compartir-listado]').click();
    ok(await page.locator('dialog.ventana-compartir [data-formatos]').isVisible(), 'subdiario: ofrece Excel o PDF');
    await page.locator('dialog.ventana-compartir [data-formato="pdf"]').click();
    const r5 = await fetch(await copiarEnlace(page));
    const pdf5 = Buffer.from(await r5.arrayBuffer()).toString('latin1');
    ok(r5.status === 200 && pdf5.startsWith('%PDF') && /subdiario-iva-ventas-/.test(r5.headers.get('content-disposition') || ''), 'subdiario en PDF: el del libro');
    await foto(page, '3-compartir-subdiario');
    await page.locator('dialog.ventana-compartir [data-cerrar]').click();

    // Enlace inventado: página amable
    const r4 = await fetch(BASE + '/compartido/' + 'f'.repeat(48));
    ok(r4.status === 404 && /ya no está disponible/.test(await r4.text()), 'enlace vencido o inventado: lo explica');

    // Celular
    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/usuarios');
    await pc.locator('[data-compartir-listado]').first().tap();
    const caja = await pc.locator('dialog.ventana-compartir').boundingBox();
    const vp = pc.viewportSize();
    ok(caja && caja.x >= 0 && caja.x + caja.width <= vp.width + 1, 'celular: la ventana entra en la pantalla');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'celular: sin scroll horizontal');
    await foto(pc, '2-compartir-celular');
    await cel.close();

    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    try { process.kill(-server.pid); } catch (e) {}
  }
  console.log(fallas ? `\n${fallas} falla(s) al compartir.` : '\nCompartir sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
