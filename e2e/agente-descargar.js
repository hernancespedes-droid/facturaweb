// Recorrido de navegador: Sistema → Agente → Descargar el agente (0.69.0, D-164).
//   node e2e/agente-descargar.js   levanta su propio servidor en el puerto 8090.  E2E_CAPTURAS=<carpeta> guarda capturas.
// El Master crea una clave y baja el .zip (con la clave y la carpeta del VFP en config.json), baja también el paquete sin clave;
// el Operador no ve la opción; en el celular no se corre de costado.
const { chromium, devices } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const PORT = process.env.E2E_AGENTE_PORT || '8090';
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

/** Lee config.json de un zip con PHP (ZipArchive). */
function configDelZip(archivo) {
  return JSON.parse(php('$z = new ZipArchive(); $z->open($argv[1]); echo $z->getFromName("FacturaWebAgente/config.json");', archivo));
}

(async () => {
  const env = { ...process.env, PORT };
  const server = spawn('bash', [path.join(ROOT, 'bin/dev-server.sh')], { stdio: 'ignore', detached: true, env });
  for (let i = 0; i < 40; i++) { try { if ((await fetch(BASE + '/salud')).ok) break; } catch (e) {} await new Promise(r => setTimeout(r, 250)); }
  execFileSync('php', [path.join(ROOT, 'tests/fixtures/e2e_usuarios.php'), CLAVE], { stdio: 'inherit' });
  php("$pdo->prepare(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\")->execute(); $pdo->prepare(\"INSERT INTO usuarios (usuario, nombre, password_hash, rol_id, activo) SELECT 'e2e_master', 'Master E2E', ?, id, 1 FROM roles WHERE codigo = 'master'\")->execute([password_hash($argv[1], PASSWORD_DEFAULT)]);", CLAVE);
  const browser = await chromium.launch();
  const errores = [];
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'fw_e2e_agente_'));
  try {
    const page = await (await browser.newContext({ viewport: { width: 1366, height: 768 }, acceptDownloads: true })).newPage();
    page.on('pageerror', e => errores.push(e.message));
    await login(page, 'e2e_master');
    await page.goto(BASE + '/agente');
    ok(await page.getByRole('heading', { name: 'Descargar el agente' }).isVisible(), 'el Master ve «Descargar el agente»');
    if (CAPTURAS) await page.screenshot({ path: path.join(CAPTURAS, 'agente-escritorio.png'), fullPage: true });

    await page.fill('form[action$="/agente/descargar"] input[name=nombre]', 'E2E PC del VFP');
    await page.fill('form[action$="/agente/descargar"] input[name=carpeta_vfp]', 'X:\\orgisys');
    const [d1] = await Promise.all([page.waitForEvent('download'), page.click('form[action$="/agente/descargar"] button[type=submit]')]);
    ok(d1.suggestedFilename() === 'FacturaWebAgente.zip', 'baja FacturaWebAgente.zip');
    const z1 = path.join(tmp, 'con-clave.zip');
    await d1.saveAs(z1);
    const c1 = configDelZip(z1);
    ok(/^fwk_[a-f0-9]{48}$/.test(c1.clave), 'config.json trae la clave nueva');
    ok(c1.carpeta_vfp === 'X:\\orgisys', 'config.json trae la carpeta del VFP');
    ok(c1.url === BASE, 'config.json trae la dirección de la instalación');
    const resp = await fetch(BASE + '/api/v1/ping', { headers: { Authorization: 'Bearer ' + c1.clave } });
    ok(resp.ok, 'la clave del paquete sirve para el agente');

    const [d2] = await Promise.all([page.waitForEvent('download'), page.click('a[href$="/agente/descargar"]')]);
    const z2 = path.join(tmp, 'sin-clave.zip');
    await d2.saveAs(z2);
    ok(configDelZip(z2).clave === 'fwk_PEGAR_LA_CLAVE_AQUI', '«descargar sin clave» deja la clave por completar');

    const op = await (await browser.newContext()).newPage();
    await login(op, 'e2e_operador');
    const r = await op.goto(BASE + '/agente/descargar');
    ok(r.status() === 403, 'el Operador no baja el agente');

    const cel = await (await browser.newContext({ ...devices['iPhone 13'] })).newPage();
    await login(cel, 'e2e_master');
    await cel.goto(BASE + '/agente');
    ok(await cel.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'celular: no se corre de costado');
    if (CAPTURAS) await cel.screenshot({ path: path.join(CAPTURAS, 'agente-celular.png'), fullPage: true });
    ok(errores.length === 0, 'sin errores de JavaScript' + (errores.length ? ': ' + errores.join(' | ') : ''));
  } finally {
    php("$pdo->exec(\"DELETE FROM api_claves WHERE nombre = 'E2E PC del VFP'\"); $pdo->exec(\"DELETE FROM usuarios WHERE usuario = 'e2e_master'\");");
    fs.rmSync(tmp, { recursive: true, force: true });
    await browser.close();
    try { process.kill(-server.pid); } catch (e) {}
  }
  process.exit(fallas ? 1 : 0);
})();
