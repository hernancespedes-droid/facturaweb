// Recorrido de navegador: Sistema → Mail de salida (0.67.0, D-159), el SMTP del sitio master cargado por pantalla.
//   node e2e/mail-salida.js   levanta su propio servidor en el puerto 8089 y un SMTP de mentira (tests/fixtures/smtp_falso.php)
//   E2E_CAPTURAS=<carpeta> guarda capturas (escritorio y celular).
// El Master la encuentra en el menú, una contraseña mala no guarda nada, la prueba buena llega y queda guardada, «Quitar» la borra;
// el Administrador no la ve; en el celular no se corre de costado. Si ya había un storage/mail.php, lo deja como estaba.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const PORT = process.env.E2E_MAIL_PORT || '8089';
const BASE = 'http://127.0.0.1:' + PORT;
const ROOT = path.resolve(__dirname, '..');
const CLAVE = 'E2e-Prueba-2026';
const CAPTURAS = process.env.E2E_CAPTURAS || '';
const ARCHIVO = path.join(ROOT, 'storage/mail.php');
let fallas = 0;
const ok = (cond, texto) => { console.log((cond ? '  OK    ' : '  FALLA ') + texto); if (!cond) fallas++; };
const php = (codigo, ...args) => String(execFileSync('php', ['-r', 'require "' + ROOT + '/src/bootstrap.php"; App\\App::boot(); $pdo = App\\Core\\Db::pdo(); ' + codigo, ...args]));

async function login(page, usuario) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=usuario]', usuario);
  await page.fill('input[name=clave]', CLAVE);
  await Promise.all([page.waitForNavigation(), page.press('input[name=clave]', 'Enter')]);
}

/** SMTP de mentira en un puerto al azar; devuelve { puerto, salida, proc }. */
async function smtp() {
  const puerto = String(20000 + Math.floor(Math.random() * 20000));
  const salida = path.join(os.tmpdir(), 'fw_e2e_smtp_' + process.pid + '_' + puerto);
  const proc = spawn('php', [path.join(ROOT, 'tests/fixtures/smtp_falso.php'), puerto, salida], { stdio: ['ignore', 'pipe', 'ignore'] });
  await new Promise(r => proc.stdout.once('data', r)); // «LISTO»
  return { puerto, salida, proc };
}

(async () => {
  const copia = fs.existsSync(ARCHIVO) ? fs.readFileSync(ARCHIVO) : null;
  if (copia) fs.unlinkSync(ARCHIVO);
  const env = { ...process.env, PORT };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php("$pdo->prepare(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\")->execute(); $pdo->prepare(\"INSERT INTO usuarios (usuario, nombre, password_hash, rol_id, activo) SELECT 'e2e_master', 'Master E2E', ?, id, 1 FROM roles WHERE codigo = 'master'\")->execute([password_hash($argv[1], PASSWORD_DEFAULT)]);", CLAVE);
  const browser = await chromium.launch();
  const errores = [];
  const servidores = [];
  try {
    const page = await (await browser.newContext({ viewport: { width: 1366, height: 768 } })).newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_master');
    const enlace = page.locator('a[href$="/sistema/mail"]').first();
    ok(await enlace.count() === 1, 'el Master tiene «Mail de salida» en el menú');
    await page.goto(BASE + '/sistema/mail');
    ok(await page.getByRole('heading', { name: 'Mail de salida' }).isVisible(), 'abre la pantalla');

    const s1 = await smtp(); servidores.push(s1);
    // el SMTP de mentira escucha sin cifrado: solo se acepta contra 127.0.0.1
    await page.evaluate(() => { const o = document.createElement('option'); o.value = ''; o.textContent = 'sin cifrado'; document.querySelector('select[name=secure]').append(o); });
    await page.fill('input[name=host]', '127.0.0.1');
    await page.fill('input[name=port]', s1.puerto);
    await page.selectOption('select[name=secure]', '');
    await page.fill('input[name=user]', 'facturas');
    await page.fill('input[name=pass]', 'mal');
    await page.fill('input[name=from]', 'facturas@empresa.com');
    await page.fill('input[name=from_name]', 'Empresa E2E');
    await page.fill('input[name=prueba]', 'yo@empresa.com');
    await Promise.all([page.waitForNavigation(), page.click('button[value=probar]')]);
    ok((await page.locator('body').innerText()).includes('La prueba no salió y no se guardó nada'), 'con la contraseña mala avisa y no guarda');
    ok(!fs.existsSync(ARCHIVO), 'no quedó nada grabado');
    ok(await page.inputValue('input[name=host]') === '127.0.0.1', 'los datos cargados siguen en el formulario');

    const s2 = await smtp(); servidores.push(s2);
    await page.evaluate(() => { const o = document.createElement('option'); o.value = ''; o.textContent = 'sin cifrado'; document.querySelector('select[name=secure]').append(o); });
    await page.fill('input[name=port]', s2.puerto);
    await page.selectOption('select[name=secure]', '');
    await page.fill('input[name=pass]', 'secreta');
    await Promise.all([page.waitForNavigation(), page.click('button[value=probar]')]);
    ok((await page.locator('body').innerText()).includes('La prueba salió hacia yo@empresa.com'), 'la prueba buena sale y avisa');
    for (let i = 0; i < 20 && !fs.existsSync(s2.salida + '.json'); i++) await new Promise(r => setTimeout(r, 100));
    ok(fs.existsSync(s2.salida + '.json') && JSON.parse(fs.readFileSync(s2.salida + '.json', 'utf8')).para.includes('<yo@empresa.com>'), 'el mail de prueba llegó al servidor');
    ok(fs.existsSync(ARCHIVO), 'quedó guardado en storage/mail.php');
    ok((await page.locator('body').innerText()).includes('Hoy se usa el mail cargado en esta pantalla'), 'dice de dónde sale el mail');
    ok(await page.inputValue('input[name=pass]') === '' && !(await page.content()).includes('secreta'), 'la contraseña no se muestra');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, '1-mail-salida.png'), fullPage: true });

    const cel = await (await browser.newContext({ ...devices['iPhone 13'] })).newPage();
    cel.on('pageerror', e => errores.push(e.message));
    await login(cel, 'e2e_master');
    await cel.goto(BASE + '/sistema/mail');
    ok(await cel.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: no se corre de costado');
    if (CAPTURAS) await cel.screenshot({ path: path.join(CAPTURAS, '2-celular.png'), fullPage: true });

    page.once('dialog', d => d.accept());
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/sistema/mail/quitar"] button')]);
    ok(!fs.existsSync(ARCHIVO), '«Quitar» borra lo cargado');

    const adm = await (await browser.newContext()).newPage();
    await login(adm, 'e2e_admin');
    ok(await adm.locator('a[href$="/sistema/mail"]').count() === 0, 'el Administrador no la ve en el menú');
    ok((await adm.goto(BASE + '/sistema/mail')).status() === 403, 'ni puede entrar');
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    await browser.close();
    for (const s of servidores) { try { s.proc.kill(); } catch (e) {} for (const f of [s.salida, s.salida + '.json']) { try { fs.unlinkSync(f); } catch (e) {} } }
    try { fs.unlinkSync(ARCHIVO); } catch (e) {}
    if (copia) fs.writeFileSync(ARCHIVO, copia, { mode: 0o640 });
    php("$pdo->prepare(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\")->execute();");
    try { process.kill(-server.pid); } catch (e) {}
  }
  console.log(fallas ? `\n${fallas} fallas en el mail de salida.` : '\nMail de salida sin fallas.');
  process.exit(fallas ? 1 : 0);
})();
