<?php
declare(strict_types=1);

/*
 * Datos del recorrido de créditos personales (base de desarrollo). Va después de e2e_usuarios.php (que guarda y devuelve los parámetros).
 *   php tests/fixtures/e2e_creditos.php            cliente y garante «E2E CUOTAS» y dos planes «E2E …»
 *   php tests/fixtures/e2e_creditos.php --limpiar  borra los créditos de los clientes E2E y los planes E2E (antes de e2e_usuarios.php --limpiar)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2) . '/src/bootstrap.php';

use App\App;
use App\Core\Db;

App::boot();
$pdo = Db::pdo();

$ids = $pdo->query("SELECT cr.id FROM creditos cr JOIN clientes k ON k.codigo = cr.cliente WHERE k.razon_social LIKE '%E2E%'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($ids as $id) {
    foreach (['creditos_garantes', 'creditos_cuotas'] as $t) {
        $pdo->prepare("DELETE FROM {$t} WHERE credito_id = ?")->execute([$id]);
    }
    $pdo->prepare('DELETE FROM creditos WHERE id = ?')->execute([$id]);
}
$pdo->exec("DELETE FROM creditos_planes WHERE nombre LIKE 'E2E%'");
if (($argv[1] ?? '') === '--limpiar') {
    exit(0);
}
$pdo->exec("UPDATE parametros SET empresa = 'EMPRESA DE PRUEBA E2E SA', cuit = 30707656480, iva = 1 WHERE id = 1");
$pdo->exec("DELETE FROM clientes WHERE codigo IN (99801, 99802)");
$pdo->exec("INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, forma_pago, limite_creditos, ingreso_mensual, activo) VALUES
    (99801, 'CLIENTE E2E CUOTAS', 'CALLE FALSA 123', 'MORENO', 3, 1, 500000, NULL, 1),
    (99802, 'GARANTE E2E CUOTAS', 'CALLE FALSA 456', 'MORENO', 3, 1, NULL, NULL, 1)");
$ahora = date('Y-m-d H:i:s');
$st = $pdo->prepare('INSERT INTO creditos_planes (nombre, frecuencia, cuotas, metodo, coeficiente, tasa, anticipo_minimo, exige_garante, activo, orden, creado_en) VALUES (?,?,?,?,?,?,?,?,1,?,?)');
$st->execute(['E2E 3 cuotas mensuales', 'mensual', 3, 'coeficiente', 1.5, null, 0, 1, 1, $ahora]);
$st->execute(['E2E 12 semanas', 'semanal', 12, 'frances', null, 120, 10, 0, 2, $ahora]);
echo "Créditos E2E listos.\n";
