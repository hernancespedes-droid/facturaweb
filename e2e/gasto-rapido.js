// Recorrido de navegador: Compras → Gasto rápido (0.83.0, D-214…D-217).
//   node e2e/gasto-rapido.js   levanta su propio servidor en el puerto 8093 (IA apagada: la foto del ticket aparece como invitación)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio claro y oscuro, celular).
// Se escribe «sueldo de Franco»: la pantalla propone el concepto y «a quién»; se anota del banco y como gasto que se repite. La segunda vez recuerda
// el importe anterior. El fijo del mes que viene se anota con un clic. De la caja sin turno no deja. El operador no entra.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_GASTO_PORT || '8093';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo]));
const limpiar = () => php(`
  $ids = $pdo->query("SELECT id FROM compras WHERE tipo = 'GS' AND (a_quien LIKE 'Franco%' OR a_quien = 'Don Pepe' OR observaciones LIKE '%e2e%')")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($ids as $id) { foreach (['compras_reparto', 'compras_adjuntos', 'compras_pagos'] as $t) { $pdo->exec("DELETE FROM {$t} WHERE compra_id = " . (int) $id); } $pdo->exec('DELETE FROM compras WHERE id = ' . (int) $id); }
  $pdo->exec("DELETE FROM gastos_fijos WHERE a_quien LIKE 'Franco%' OR a_quien = 'Don Pepe'");
`);

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

(async () => {
  const env = { ...process.env, PORT, IA_MODO: 'apagado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  limpiar();
  php(`$pdo->exec("UPDATE caja_turnos SET estado = 'C', cerrado_en = NOW() WHERE estado = 'A' AND usuario_id = (SELECT id FROM usuarios WHERE usuario = 'e2e_admin')");`);

  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    await ctx.addCookies([{ name: 'tema', value: 'claro', url: BASE }]);
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/compras/gasto');
    ok(await page.isVisible('text=Contame qué pagaste'), 'el asistente pregunta qué pagaste');
    ok(await page.isVisible('.gr-ia-invitacion'), 'sin lecturas de IA, la foto del ticket es una invitación');

    await page.fill('[data-gr-texto]', 'sueldo de Franco');
    await page.waitForSelector('[data-gr-sugerencia]:not([hidden])');
    ok((await page.textContent('[data-gr-sugerencia]')).includes('Sueldos'), 'propone el concepto Sueldos');
    ok(await page.isChecked('.gr-chip:has-text("Sueldos") input'), 'marca el concepto');
    ok((await page.inputValue('[data-gr-quien]')) === 'Franco', 'completa «a quién»');
    await page.fill('[data-gr-importe]', '450000');
    await page.click('.gr-chip:has-text("Del banco")');
    await page.check('[data-gr-repetir]');
    ok((await page.textContent('[data-gr-resumen]')).includes('450.000'), 'el resumen dice cuánto se anota');
    if (CAPTURAS) await page.evaluate(() => window.scrollTo(0, 0)); await page.waitForTimeout(400); await page.screenshot({ path: path.join(CAPTURAS, '1-gasto-escritorio.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Anotar el gasto")')]);
    ok((await page.textContent('.alerta-ok')).includes('Listo: anoté'), 'confirma lo anotado');
    ok(await page.isVisible('.gr-ultimos >> text=Franco'), 'aparece en lo último anotado');
    ok(await page.isVisible('#fijos >> text=Franco'), 'queda en los gastos que se repiten');
    const fila = php(`echo json_encode($pdo->query("SELECT c.proveedor_id, c.forma, g.medio FROM compras c JOIN compras_pagos g ON g.compra_id = c.id WHERE c.a_quien = 'Franco' LIMIT 1")->fetch());`);
    ok(fila.includes('"proveedor_id":null') && fila.includes('"medio":"T"'), 'grabado sin proveedor y pagado del banco: ' + fila);

    // la segunda vez lo recuerda
    await page.fill('[data-gr-texto]', 'adelanto a Franco');
    await page.waitForSelector('[data-gr-usar]');
    ok((await page.textContent('[data-gr-sugerencia]')).includes('450.000'), 'recuerda cuánto le pagó la última vez');
    await page.click('[data-gr-usar]');
    ok((await page.inputValue('[data-gr-importe]')).startsWith('450.000'), '«Usar» pone el importe');
    ok(await page.isChecked('.gr-chip:has-text("Del banco") input'), 'y el mismo origen');
    // de la caja sin turno no deja
    await page.click('.gr-chip:has-text("De la caja")');
    ok(await page.isVisible('[data-gr-sin-turno]'), 'avisa que hay que abrir el turno');
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Anotar el gasto")')]);
    ok((await page.textContent('.alerta-error')).includes('turno'), 'sin turno no sale de la caja');

    // el mes que viene: se pasa el gasto al mes anterior y aparece como pendiente
    php(`$pdo->exec("UPDATE compras SET fecha = DATE_SUB(fecha, INTERVAL 1 MONTH) WHERE a_quien = 'Franco'");`);
    await page.goto(BASE + '/compras/gasto');
    ok(await page.isVisible('.gr-pendientes >> text=Franco'), 'sugiere el gasto fijo que falta este mes');
    if (CAPTURAS) {
      await page.fill('[data-gr-texto]', 'luz de Edenor 85.300');
      await page.waitForSelector('[data-gr-sugerencia]:not([hidden])');
      await page.evaluate(() => window.scrollTo(0, 0)); await page.waitForTimeout(400); await page.screenshot({ path: path.join(CAPTURAS, '2-sugerencias.png'), fullPage: true });
      await page.fill('[data-gr-texto]', '');
    }
    await Promise.all([page.waitForNavigation(), page.click('.gr-pendiente button:has-text("Anotar")')]);
    ok((await page.textContent('.alerta-ok')).includes('450.000'), 'se anota con un clic');
    ok(!(await page.isVisible('.gr-pendientes')), 'ya no falta nada este mes');
    const tablero = await page.goto(BASE + '/compras');
    ok(tablero.status() === 200 && await page.isVisible('.page-head a:has-text("Gasto rápido")'), 'el tablero lleva al gasto rápido');

    // oscuro y celular
    const oscuro = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    await oscuro.addCookies([{ name: 'tema', value: 'oscuro', url: BASE }]);
    const po = await oscuro.newPage();
    po.on('pageerror', e => errores.push(e.message));
    await login(po, 'e2e_admin');
    await po.goto(BASE + '/compras/gasto');
    await po.fill('[data-gr-texto]', 'sueldo de Franco');
    await po.waitForSelector('[data-gr-usar]');
    if (CAPTURAS) await po.evaluate(() => window.scrollTo(0, 0)); await po.waitForTimeout(400); await po.screenshot({ path: path.join(CAPTURAS, '3-gasto-oscuro.png'), fullPage: true });

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    await cel.addCookies([{ name: 'tema', value: 'claro', url: BASE }]);
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/compras/gasto');
    await pc.fill('[data-gr-texto]', 'alquiler del local');
    await pc.waitForSelector('[data-gr-sugerencia]:not([hidden])');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: no se corre de costado');
    if (CAPTURAS) await pc.evaluate(() => window.scrollTo(0, 0)); await pc.waitForTimeout(400); await pc.screenshot({ path: path.join(CAPTURAS, '4-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.goto(BASE + '/compras/gasto');
    ok(r.status() === 403, 'el operador no entra (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    limpiar();
    try { process.kill(-server.pid); } catch (e) {}
  }
  console.log(fallas ? `\n${fallas} fallas en gasto rápido.` : '\nGasto rápido sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
