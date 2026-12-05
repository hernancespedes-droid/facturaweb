// Recorrido de navegador: Caja → Conciliar el banco (0.81.0, D-200…D-206).
//   node e2e/conciliacion.js   levanta su propio servidor en el puerto 8098 con IA_MODO=simulado (el PDF «leído» es un extracto fijo de seis renglones)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// Se carga la cuenta, se sube el extracto en CSV (sin IA), se confirman las propuestas seguras (dos cobros por transferencia y tres gastos del banco),
// se marca la transferencia desconocida, se deshace y se vuelve a elegir a mano una conciliación; el mismo extracto en PDF no repite renglones;
// un CSV con títulos raros pide elegir las columnas. El operador no entra.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const path = require('path');
const os = require('os');
const fs = require('fs');

const PORT = process.env.E2E_CONCILIACION_PORT || '8098';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo]));
const limpiar = () => php(`
  foreach (['conciliaciones_vinculos', 'conciliaciones_movs', 'conciliaciones', 'bancos_cuentas', 'conciliacion_alias'] as $t) { $pdo->exec("DELETE FROM {$t}"); }
  $pdo->exec("DELETE FROM caja WHERE sucursal = 98 AND comprobante BETWEEN 99000 AND 99099");
  $pdo->exec("DELETE FROM clientes WHERE codigo IN (990110, 990111)");
`);
const dia = (n) => { const d = new Date(Date.now() - n * 86400000); return [String(d.getDate()).padStart(2, '0'), String(d.getMonth() + 1).padStart(2, '0'), d.getFullYear()].join('/'); };
const iso = (n) => dia(n).split('/').reverse().join('-');

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

async function subir(page, archivo) {
  await page.goto(BASE + '/conciliacion');
  await page.setInputFiles('#form-extracto input[type=file]', archivo);
  await Promise.all([page.waitForNavigation(), page.click('#form-extracto button[type=submit]')]);
}

(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-conciliacion-'));
  // el mismo extracto que devuelve la IA simulada, pero en CSV del home banking (del más nuevo al más viejo, con títulos más abajo)
  const CSV = path.join(dir, 'extracto-noviembre.csv');
  fs.writeFileSync(CSV, [
    'Banco de Ejemplo - Movimientos;;;;;', 'Cuenta Corriente en Pesos;;;;;', ';;;;;',
    'Fecha;Descripción;Comprobante;Débito;Crédito;Saldo',
    `${dia(2)};TRANSFERENCIA RECIBIDA DE DESCONOCIDO SRL;000113;;525,80;172.539,50`,
    `${dia(3)};IMP. LEY 25.413 DEB 0,6%;;36,30;;172.013,70`,
    `${dia(4)};IVA TASA GENERAL;;1.050,00;;172.050,00`,
    `${dia(4)};COMISION MANTENIMIENTO CUENTA;;5.000,00;;173.100,00`,
    `${dia(5)};TRANSF. INMEDIATA RECIBIDA DE GOMEZ MARIA;000112;;66.000,00;178.100,00`,
    `${dia(6)};TRANSFERENCIA RECIBIDA CUIT 30712345671 EJEMPLO CONCILIACION SA;000111;;12.100,00;112.100,00`,
  ].join('\r\n'));
  const PDF = path.join(dir, 'resumen.pdf');
  fs.writeFileSync(PDF, '%PDF-1.4\n% extracto de prueba\n');
  const RARO = path.join(dir, 'raro.csv');
  fs.writeFileSync(RARO, `Dia,Texto,Plata\n${dia(1)},DEPOSITO EN EFECTIVO,1000\n`);
  const RARO2 = path.join(dir, 'raro2.csv');
  fs.writeFileSync(RARO2, `Dia,Texto,Plata\n${dia(0)},DEPOSITO EN EFECTIVO,2000\n`);

  const env = { ...process.env, PORT, IA_MODO: 'simulado' };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  limpiar();
  php(`$pdo->exec("INSERT IGNORE INTO forma_de_pagos (codigo, descripcion, tipo) VALUES ('TR', 'TRANSFERENCIA', 10)");
    $pdo->exec("INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, cuit, forma_pago) VALUES (990110, 'EJEMPLO CONCILIACION SA', 'CALLE 1', 'CABA', 1, 30712345671, 2), (990111, 'GOMEZ MARIA', 'CALLE 2', 'CABA', 3, NULL, 2)");
    $ins = $pdo->prepare("INSERT INTO caja (fecha, tipo, letra, sucursal, prefijo, comprobante, cliente, p_fpago, p_importe) VALUES (?, 'FC', 'B', 98, 98, ?, ?, 'TR', ?)");
    $ins->execute(['${iso(7)}', 99001, 990110, 12100]);
    $ins->execute(['${iso(5)}', 99002, 990111, 66000]);
    $ins->execute(['${iso(4)}', 99003, 990111, 3000]);`);

  const browser = await chromium.launch();
  const errores = [];
  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('pageerror', e => errores.push(e.message));
    page.on('dialog', d => d.accept());
    await login(page, 'e2e_admin');
    await page.goto(BASE + '/conciliacion');
    ok(await page.isVisible('#form-cuenta'), 'sin cuentas, abre el alta de la cuenta');
    ok(await page.isChecked('#form-cuenta input[value=TR]'), 'transferencia viene tildada');
    await page.fill('#form-cuenta input[name=nombre]', 'Banco de Ejemplo CC');
    await page.fill('#form-cuenta input[name=banco]', 'Ejemplo');
    await Promise.all([page.waitForNavigation(), page.click('#form-cuenta button[type=submit]')]);
    ok((await page.textContent('#tabla-cuentas')).includes('Banco de Ejemplo CC'), 'la cuenta quedó');

    await subir(page, CSV);
    ok(/\/conciliacion\/\d+/.test(page.url()), 'el CSV se leyó y abre la conciliación');
    ok((await page.textContent('body')).includes('Se leyeron 6 movimientos') && (await page.textContent('body')).includes('El saldo cierra'), 'seis movimientos y el saldo cierra');
    const boton = page.locator('[data-confirmar-seguras]');
    ok((await boton.textContent()).includes('5 propuestas'), 'cinco propuestas seguras (' + (await boton.textContent()).trim() + ')');
    ok((await page.textContent('#tabla-conciliacion')).includes('Coincide') && (await page.textContent('#tabla-conciliacion')).includes('Comisiones y mantenimiento'), 'propone cobros y gastos');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'conciliacion-1-propuestas.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), boton.click()]);
    ok((await page.textContent('body')).includes('2 coincidencia(s) con el sistema y 3 gasto(s)'), 'confirmó 2 cobros y 3 gastos');
    ok((await page.textContent('[data-pendientes]')).trim() === '1', 'queda una pendiente');
    const fila = page.locator('#tabla-conciliacion tr[data-estado=P]').first();
    ok((await fila.textContent()).includes('DESCONOCIDO'), 'la que queda es la transferencia desconocida');
    ok(!(await fila.locator('[data-marcar] button').isVisible()), '«Es otra cosa…» marca al elegir, sin botón');
    await Promise.all([page.waitForNavigation(), fila.locator('select[name=categoria]').selectOption('ignorar')]);
    ok((await page.textContent('[data-pendientes]')).trim() === '0', 'marcada como «no va», no queda nada pendiente');
    ok((await page.textContent('#tabla-gastos-banco')).includes('6.086,30'), 'gastos del banco: 6.086,30');
    ok((await page.textContent('#tabla-sin-banco')).includes('3.000,00'), 'el cobro de 3.000 está en el sistema y no en el banco');
    ok(!(await page.textContent('#tabla-sin-banco')).includes('66.000,00'), 'lo conciliado no figura como «no está en el banco»');

    // deshacer y elegir a mano
    await page.goto(page.url().split('?')[0].split('#')[0] + '?ver=listos');
    const gomez = page.locator('#tabla-conciliacion tr', { hasText: 'GOMEZ MARIA' }).first();
    await Promise.all([page.waitForNavigation(), gomez.locator('button:has-text("Deshacer")').click()]);
    await page.goto(page.url().split('?')[0].split('#')[0] + '?ver=pendientes');
    await Promise.all([page.waitForNavigation(), page.locator('#tabla-conciliacion tr', { hasText: 'GOMEZ MARIA' }).locator('a:has-text("Elegir")').click()]);
    ok(await page.isDisabled('[data-conciliar]'), 'elegir: sin tildar, «Conciliar» apagado');
    await page.locator('#tabla-elegir tr', { hasText: '3.000,00' }).locator('input[type=checkbox]').check();
    ok(await page.isDisabled('[data-conciliar]'), 'con 3.000 no alcanza');
    await page.locator('#tabla-elegir tr', { hasText: '3.000,00' }).locator('input[type=checkbox]').uncheck();
    await page.locator('#tabla-elegir tr', { hasText: '66.000,00' }).locator('input[type=checkbox]').check();
    ok(!(await page.isDisabled('[data-conciliar]')), 'con el de 66.000 se habilita');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'conciliacion-2-elegir.png'), fullPage: true });
    await Promise.all([page.waitForNavigation(), page.click('[data-conciliar]')]);
    ok((await page.textContent('body')).includes('Renglón conciliado'), 'conciliado a mano');

    // el mismo extracto en PDF (IA simulada): los renglones ya cargados no se repiten
    await subir(page, PDF);
    ok((await page.textContent('body')).includes('ya estaban cargados'), 'el PDF con los mismos renglones no se carga otra vez');
    // títulos raros: se eligen las columnas
    await subir(page, RARO);
    ok(page.url().includes('/conciliacion/columnas'), 'títulos que no reconoce: pide las columnas');
    await page.selectOption('#form-columnas select[name=fecha]', '0');
    await page.selectOption('#form-columnas select[name="descripcion[]"] >> nth=0', '1');
    await page.selectOption('#form-columnas select[name=importe]', '2');
    await Promise.all([page.waitForNavigation(), page.click('#form-columnas button[type=submit]')]);
    ok((await page.textContent('body')).includes('Se leyeron 1 movimiento.'), 'con las columnas elegidas lo lee');
    await subir(page, RARO2);
    ok(/\/conciliacion\/\d+/.test(page.url()), 'la segunda vez usa las columnas guardadas');
    await page.goto(BASE + '/conciliacion');
    ok((await page.locator('#tabla-extractos tbody tr').count()) === 3, 'los tres extractos en la lista');

    const cel = await browser.newContext({ ...devices['iPhone 13'] });
    const pc = await cel.newPage();
    pc.on('pageerror', e => errores.push(e.message));
    await login(pc, 'e2e_admin');
    const primero = php(`echo (int) $pdo->query("SELECT MIN(id) FROM conciliaciones")->fetchColumn();`).trim();
    await pc.goto(BASE + '/conciliacion/' + primero + '?ver=todos');
    ok(await pc.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: la conciliación no se corre de costado');
    if (CAPTURAS) await pc.screenshot({ path: path.join(CAPTURAS, 'conciliacion-celular.png'), fullPage: true });

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.goto(BASE + '/conciliacion');
    ok(r.status() === 403, 'el operador no entra (' + r.status() + ')');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    limpiar();
    try { process.kill(-server.pid); } catch (e) {}
    fs.rmSync(dir, { recursive: true, force: true });
  }
  console.log(fallas ? `\n${fallas} fallas en conciliar el banco.` : '\nConciliar el banco sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
