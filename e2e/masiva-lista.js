// Recorrido de navegador: facturación masiva → «Pegar lista de clientes» (0.68.0, D-161, D-162).
//   node e2e/masiva-lista.js   levanta su propio servidor en el puerto 8089
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se pega lo copiado de la planilla propia del cliente (empresa + importes por mes, títulos arriba): se reconoce cada cliente por el nombre, se arregla en la
// grilla (candidato con un clic, buscador en la fila, artículo para todas) y recién al confirmar se arman las pre-facturas con el mail de la ficha.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');

const PORT = process.env.E2E_LISTA_PORT || '8089';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

const PEGADO = [
  '\t\t\tseptiembre\t\tdiciembre',
  'Empresa\t\t\t\t\t',
  'E2E LISTA RECOPILTAE\t10\t\t$ 300.000,00\t\t$ 324.597,70',
  'E2E Lista Nuevo Chacho\t10\t\t$ 190.000,00\t\t$ 197.547,68',
  'E2E LISTA INSTITUTO\t10\t\t$ 320.000,00\t\t$ 328.553,06',
  'ZZ NADIE QUE EXISTA\t10\t\t$ 100,00\t\t$ 1.620,94',
  'E2E LISTA SIN IMPORTE\t10\t\t\t\t',
].join('\n');

(async () => {
  const env = { ...process.env, PORT };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php(`
    $pdo->exec("UPDATE parametros SET empresa = IF(empresa = '' OR empresa IS NULL, 'EMPRESA DE PRUEBA E2E SA', empresa), cuit = COALESCE(NULLIF(cuit, 0), 30707656480), iva = COALESCE(NULLIF(iva, 0), 1) WHERE id = 1");
    if (!$pdo->query('SELECT COUNT(*) FROM sucursales WHERE prefijo > 0')->fetchColumn()) { $pdo->exec("INSERT INTO sucursales (codigo, descripcion, prefijo) VALUES (1, 'CASA CENTRAL', 1)"); }
    $pdo->exec("INSERT IGNORE INTO clientes (codigo, razon_social, nombre_fantasia, domicilio, localidad, iva, cuit, forma_pago, emailfc) VALUES
      (991020, 'E2E LISTA RECOPILTAE SA', NULL, 'CALLE 1', 'CABA', 1, 30715966574, 2, 'pagos@recopiltae-e2e.com'),
      (991021, 'E2E LISTA EL NUEVO CHACHO SRL', 'E2E Lista Nuevo Chacho', 'CALLE 2', 'CABA', 1, NULL, 2, 'chacho@e2e.com'),
      (991022, 'E2E LISTA INSTITUTO CERVANTES', NULL, 'CALLE 3', 'CABA', 3, NULL, 2, 'cervantes@e2e.com'),
      (991023, 'E2E LISTA INSTITUTO CERVANTINO', NULL, 'CALLE 4', 'CABA', 3, NULL, 2, NULL),
      (991024, 'E2E LISTA BECHER SA', NULL, 'CALLE 5', 'CABA', 3, NULL, 2, 'becher@e2e.com')");
    $pdo->exec("INSERT IGNORE INTO articulos (codigo, descripcion, alicuota, precio_unitario) VALUES ('E2E-LABONO', 'ABONO MENSUAL E2E LISTA', '21', 0)");
    $pdo->exec("DELETE FROM prefacturas WHERE cliente BETWEEN 991020 AND 991029");
    $pdo->exec("DELETE FROM prefacturas_alias WHERE cliente BETWEEN 991020 AND 991029");
  `);
  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/facturacion-masiva');
    await Promise.all([page.waitForNavigation(), page.click('a:has-text("Pegar lista de clientes")')]);
    await page.fill('[data-masiva-pegado]', PEGADO);
    await Promise.all([page.waitForNavigation(), page.click('#form-masiva-pegar button[type=submit]')]);
    ok(page.url().includes('/facturacion-masiva/lista?t='), 'pasa a la grilla de revisión');
    const fila = t => page.locator('tr[data-lista-fila]').filter({ has: page.locator('td[data-label="En la planilla"] b', { hasText: new RegExp('^' + t) }) });
    ok(await page.locator('tr[data-lista-fila]').count() === 5, 'una fila por empresa (sin los títulos)');
    ok((await page.$eval('select[name=col_importe]', s => s.options[s.selectedIndex].text)).includes('324.597,70'), 'el importe sale de la última columna con números (diciembre)');
    ok((await fila('E2E LISTA RECOPILTAE').locator('[data-lista-estado]').textContent()).includes('Encontrado') && (await fila('E2E LISTA RECOPILTAE').locator('[data-lista-mail]').textContent()).includes('pagos@recopiltae-e2e.com'), 'reconoce por el nombre y trae el mail de la ficha');
    ok((await fila('E2E Lista Nuevo Chacho').locator('[data-cliente-q]').inputValue()) === 'E2E LISTA EL NUEVO CHACHO SRL', 'reconoce por el nombre de fantasía');
    ok((await fila('E2E LISTA INSTITUTO$').locator('[data-cliente]').inputValue()) === '' && await fila('E2E LISTA INSTITUTO$').locator('[data-candidato]').count() >= 2, 'con dos parecidos no elige: muestra los candidatos');
    ok(!(await fila('E2E LISTA SIN IMPORTE').locator('[data-lista-incluir]').isChecked()), 'la fila sin importe queda sin tildar');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'lista-1.png'), fullPage: true });

    // arreglar: candidato con un clic, buscador en la fila que no se encontró, artículo para todas
    await fila('E2E LISTA INSTITUTO$').locator('[data-candidato]', { hasText: 'CERVANTES' }).click();
    ok((await fila('E2E LISTA INSTITUTO$').locator('[data-lista-mail]').textContent()).includes('cervantes@e2e.com'), 'el candidato elegido trae su mail');
    const q = fila('ZZ NADIE QUE EXISTA').locator('[data-cliente-q]');
    await q.fill('E2E LISTA BECHER');
    await fila('ZZ NADIE QUE EXISTA').locator('[data-cliente-lista] li', { hasText: 'E2E LISTA BECHER SA' }).first().click();
    ok((await fila('ZZ NADIE QUE EXISTA').locator('[data-cliente]').inputValue()) === '991024', 'el buscador de la fila elige el cliente');
    ok((await page.textContent('[data-lista-sin-cliente]')).trim() === '1', 'queda una sola fila sin cliente (la sin importe)');
    await page.fill('input[name=articulo]', 'E2E-LABONO');
    await page.locator('ul.sugerencias li', { hasText: 'E2E-LABONO' }).first().click();
    await page.fill('input[name=texto]', 'Período diciembre');
    ok((await page.textContent('[data-lista-tildadas]')).trim() === '4', 'cuatro tildadas para facturar');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'lista-2.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('#form-masiva-lista .masiva-barra button[type=submit]')]);
    ok(page.url().includes('/facturacion-masiva?lote='), 'arma las pre-facturas y vuelve a la grilla de pre-facturas');
    ok((await page.textContent('.alerta')).includes('Se armaron 4 pre-factura(s)'), 'cuatro pre-facturas');
    const p = JSON.parse(php("echo json_encode($pdo->query('SELECT datos FROM prefacturas WHERE cliente = 991020')->fetchColumn());"));
    const d = JSON.parse(p);
    ok(d.email === 'pagos@recopiltae-e2e.com' && d.items[0].articulo === 'E2E-LABONO' && d.items[0].texto === 'Período diciembre', 'la pre-factura lleva el artículo, el texto y el mail de la ficha');
    ok(php("echo $pdo->query(\"SELECT cliente FROM prefacturas_alias WHERE texto = 'zz nadie que exista'\")->fetchColumn();").trim() === '991024', 'recuerda el nombre corregido para la próxima');

    // la próxima vez se reconoce solo
    await page.goto(BASE + '/facturacion-masiva/pegar');
    await page.fill('[data-masiva-pegado]', PEGADO);
    await Promise.all([page.waitForNavigation(), page.click('#form-masiva-pegar button[type=submit]')]);
    ok((await fila('ZZ NADIE QUE EXISTA').locator('[data-lista-estado]').textContent()).includes('Recordado') && (await page.inputValue('input[name=articulo]')) === 'E2E-LABONO', 'la segunda vez: el nombre corregido y el artículo ya vienen');

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    await pc.goto(BASE + '/facturacion-masiva/pegar');
    await pc.fill('[data-masiva-pegado]', PEGADO);
    await Promise.all([pc.waitForNavigation(), pc.click('#form-masiva-pegar button[type=submit]')]);
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la grilla no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'lista-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    ok((await op.goto(BASE + '/facturacion-masiva/pegar')).status() === 403, 'el operador no entra');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    php('$pdo->exec("DELETE FROM prefacturas WHERE cliente BETWEEN 991020 AND 991029");');
    try { process.kill(-server.pid); } catch (e) {}
  }
  console.log(fallas ? `\n${fallas} fallas en la lista de clientes.` : '\nLista de clientes sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
