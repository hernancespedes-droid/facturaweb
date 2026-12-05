// Recorrido de navegador: Artículos → Lista de precios del proveedor (0.80.0, D-197…D-199).
//   node e2e/lista-proveedor.js   levanta su propio servidor en el puerto 8098 con IA_MODO=simulado
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se sube un CSV (se lee sin IA): la grilla trae cada renglón con su artículo y la variación; se elige uno dudoso, se recalcula con bonificación
// y se aplica: cambian los costos, el automático recalcula su precio y la lista queda para deshacer. La próxima lista del proveedor sale «Recordado».
// Un PDF va a la IA (simulada). El operador no entra.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
const fs = require('fs');

const PORT = process.env.E2E_LISTA_PORT || '8098';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const ARTS = "('E2E-LP-TOR', 'E2E-LP-ARA', 'E2E-LP-TUE', 'LP-YERBA')";
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo]));
const limpiar = () => php(`
  $ids = $pdo->query("SELECT DISTINCT actualizacion_id FROM articulos_precios_historial WHERE articulo IN ${ARTS} AND actualizacion_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
  $pdo->exec("DELETE FROM articulos_precios_historial WHERE articulo IN ${ARTS}");
  if ($ids) { $pdo->exec('DELETE FROM precios_actualizaciones WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')'); }
  $pdo->exec("DELETE FROM listas_proveedor_alias WHERE articulo IN ${ARTS}");
  $pdo->exec("DELETE FROM articulos WHERE codigo IN ${ARTS}");
`);
const costo = (cod) => +php(`echo (float) $pdo->query("SELECT costo FROM articulos WHERE codigo = '${cod}'")->fetchColumn();`);
const l1 = (cod) => +php(`echo (float) $pdo->query("SELECT precio_de_venta_1 FROM articulos WHERE codigo = '${cod}'")->fetchColumn();`);

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function leer(page, archivo, proveedor) {
  await page.goto(BASE + '/articulos/lista-proveedor');
  await page.setInputFiles('[data-lista-archivos]', [archivo]);
  if (proveedor) await page.fill('input[name=proveedor]', proveedor);
  await Promise.all([page.waitForURL(/\/revisar/), page.click('[data-lista-enviar]')]);
}

(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-lista-'));
  const CSV = path.join(dir, 'lista-ferreteria.csv');
  fs.writeFileSync(CSV, 'FERRETERIA MAYORISTA E2E;;\nLista diciembre;;\nCódigo;Descripción;Precio + IVA\n'
    + 'E2E-LP-TOR;Tornillo hexagonal 10 mm;1.000,00\nF-22;Arandela plana zincada 8 mm;150\nF-30;Tuerca autofrenante;80\nF-99;Bulón que no vende;5000\n');
  const PDF = path.join(dir, 'lista.pdf');
  fs.writeFileSync(PDF, '%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n%%EOF');

  const env = { ...process.env, PORT, IA_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  limpiar();
  php(`$ins = $pdo->prepare("INSERT INTO articulos (codigo, descripcion, alicuota, grabado, estado, costo, precio_de_venta_1, margen_l1, precio_automatico) VALUES (?, ?, '21', 1, 'AC', ?, ?, ?, ?)");
    $ins->execute(['E2E-LP-TOR', 'TORNILLO HEXAGONAL 10 MM', 800, 1500, null, 0]);
    $ins->execute(['E2E-LP-ARA', 'ARANDELA PLANA ZINCADA 8 MM', 100, 145.2, 20, 1]);
    $ins->execute(['E2E-LP-TUE', 'TUERCA AUTOFRENANTE 6 MM', 60, 120, null, 0]);
    $ins->execute(['LP-YERBA', 'YERBA E2E LISTA', 2000, 3000, null, 0]);`);

  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/articulos/lista-proveedor');
    ok(await page.isDisabled('[data-lista-enviar]'), 'sin archivo el botón está apagado');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'lista-1-subir.png'), fullPage: true });
    await leer(page, CSV, 'Ferretería Mayorista E2E');
    ok((await page.textContent('.alerta')).includes('sin usar IA'), 'el CSV se leyó sin IA');
    const fila = (i) => `tr[data-lp-fila="${i}"]`;
    ok((await page.inputValue(fila(0) + ' [data-lp-articulo]')) === 'E2E-LP-TOR', 'el tornillo, por código');
    ok((await page.inputValue(fila(1) + ' [data-lp-articulo]')) === 'E2E-LP-ARA', 'la arandela, por parecido');
    ok(await page.isVisible('summary:has-text("sin un artículo tuyo parecido")'), 'lo que no vende queda aparte');
    // la tuerca: elegirla con el buscador si no la propuso
    if ((await page.inputValue(fila(2) + ' [data-lp-articulo]')) !== 'E2E-LP-TUE') {
      if (!(await page.isVisible(fila(2) + ' [data-lp-articulo]'))) await page.click('summary:has-text("sin un artículo tuyo parecido")');
      await page.fill(fila(2) + ' [data-lp-articulo]', 'autofrenante');
      await page.waitForSelector('ul.sugerencias:not([hidden]) li:not(.muted)');
      await page.locator('ul.sugerencias li', { hasText: 'TUERCA AUTOFRENANTE' }).first().click();
    }
    ok(await page.isChecked(fila(2) + ' [data-lp-usar]'), 'la tuerca elegida queda tildada');
    // los precios traen IVA: tildar y recalcular con 10 % de bonificación
    await page.check('input[name=con_iva]');
    await page.fill('input[name=bonificacion]', '10');
    await Promise.all([page.waitForNavigation(), page.click('button[value=recalcular]')]);
    ok((await page.textContent(fila(0))).includes('743,80'), 'costo nuevo: 1.000 − 10 % sin IVA = 743,80');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'lista-2-revisar.png'), fullPage: true });
    page.once('dialog', d => d.accept());
    await Promise.all([page.waitForNavigation(), page.click('button[value=aplicar]')]);
    const c3 = [costo('E2E-LP-TOR'), costo('E2E-LP-ARA'), costo('E2E-LP-TUE')];
    ok(Math.abs(c3[0] - 743.80) < 0.01 && Math.abs(c3[1] - 111.57) < 0.01 && Math.abs(c3[2] - 59.50) < 0.01, 'cambiaron los tres costos (' + c3.join(' · ') + ')');
    ok(l1('E2E-LP-ARA') === 161.99 || l1('E2E-LP-ARA') > 145.2, 'la arandela (automática) recalculó su precio');
    ok(l1('E2E-LP-TOR') === 1500, 'el tornillo (manual) mantiene su precio');
    ok((await page.textContent('body')).includes('Se actualizó el costo de 3 artículo(s)'), 'avisa cuántos costos cambiaron (los manuales sin margen no tienen precio para preguntar)');

    // la próxima lista del mismo proveedor: recordado
    await leer(page, CSV, 'Ferretería Mayorista E2E');
    ok((await page.textContent(fila(1) + ' [data-lp-estado]')).trim() === 'Recordado', 'recuerda lo elegido para ese proveedor');
    page.once('dialog', d => d.accept());
    await Promise.all([page.waitForNavigation(), page.click('button:has-text("Descartar")')]);
    ok((await page.textContent('table')).includes('Ferretería Mayorista E2E'), 'figura en las últimas listas');

    // deshacer desde «Actualización de precios»
    await page.goto(BASE + '/articulos/actualizacion');
    page.once('dialog', d => d.accept());
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/deshacer"] button')]);
    ok(costo('E2E-LP-TOR') === 800 && costo('E2E-LP-ARA') === 100, 'se deshizo la lista');

    // un PDF va a la IA (simulada)
    await leer(page, PDF, '');
    ok((await page.textContent('main')).includes('+ IVA') && (await page.inputValue('input[name=proveedor]')) === 'DISTRIBUIDORA EJEMPLO SA', 'el PDF lo leyó la IA');
    ok((await page.inputValue(fila(0) + ' [data-lp-articulo]')) === 'LP-YERBA', 'la IA: la yerba por código');

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await leer(pc, CSV, 'Ferretería Mayorista E2E');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la grilla no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'lista-3-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.goto(BASE + '/articulos/lista-proveedor');
    ok(r.status() === 403, 'el operador no entra (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    limpiar();
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
  }
  console.log(fallas ? `\n${fallas} fallas en la lista de precios del proveedor.` : '\nLista de precios del proveedor sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
