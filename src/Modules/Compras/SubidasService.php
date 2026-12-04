<?php
declare(strict_types=1);

namespace App\Modules\Compras;

use App\Core\Db;
use App\Core\Ia;
use PDO;

/**
 * «Subir facturas de compra» (0.72.0, módulo compras_subir): bandeja de fotos y PDF de facturas de proveedores (compras_subidas).
 *
 * DECISIÓN D-168: sube quien tiene compras.subir (permiso nuevo: el empleado que recibe la mercadería puede sacarle la foto sin poder cargar compras);
 *   carga o descarta quien tiene compras.cargar. Se puede usar sin IA: el archivo queda en la bandeja y se carga a mano con la factura a la vista.
 * DECISIÓN D-169: con IA, cada archivo se lee al subirlo (de a uno, desde la pantalla) y la lectura se guarda; «Cargar» abre la carga de la compra
 *   con todo lo leído para revisar (proveedor por CUIT, con alta automática como en el QR, D-124) y el archivo queda como adjunto de la compra.
 *   Nada se graba como compra sin que alguien lo revise y lo grabe.
 * DECISIÓN D-170: el mismo archivo subido dos veces se avisa (hash) y no se vuelve a guardar; si lo leído ya está cargado como compra, la subida queda
 *   «cargada» apuntando a esa compra y no se abre otra carga.
 */
final class SubidasService
{
    public const ESTADOS = ['P' => 'Sin leer', 'L' => 'Leída', 'E' => 'No se pudo leer', 'C' => 'Cargada', 'D' => 'Descartada'];
    public const MAX_POR_VEZ = 20;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Db::pdo();
    }

    /**
     * Guarda los archivos en la bandeja.
     * @param array<int,array<string,mixed>> $archivos $_FILES normalizado (ComprasService::archivosSubidos)
     * @return array{ok:bool,ids:int[],repetidos:string[],errores:string[]}
     */
    public function subir(array $archivos, int $usuarioId, string $nota = ''): array
    {
        $ids = [];
        $repetidos = [];
        $errores = [];
        $archivos = array_values(array_filter($archivos, static fn ($f) => (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if ($archivos === []) {
            return ['ok' => false, 'ids' => [], 'repetidos' => [], 'errores' => ['Elegí una o varias fotos o PDF de facturas.']];
        }
        if (count($archivos) > self::MAX_POR_VEZ) {
            return ['ok' => false, 'ids' => [], 'repetidos' => [], 'errores' => ['Se pueden subir hasta ' . self::MAX_POR_VEZ . ' archivos por vez.']];
        }
        $nota = mb_substr(trim($nota), 0, 255);
        $buscar = $this->pdo->prepare("SELECT id FROM compras_subidas WHERE hash = ? AND estado <> 'D' LIMIT 1");
        $ins = $this->pdo->prepare('INSERT INTO compras_subidas (nombre, mime, tamano, contenido, hash, nota, usuario_id, creado_en) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
        foreach ($archivos as $f) {
            $nombreOriginal = (string) ($f['name'] ?? 'archivo');
            $a = ComprasService::leerArchivo($f);
            if (isset($a['error'])) {
                $errores[] = $nombreOriginal . ': ' . $a['error'];
                continue;
            }
            $hash = hash('sha256', $a['contenido']);
            $buscar->execute([$hash]);
            if ($buscar->fetchColumn() !== false) {
                $repetidos[] = $a['nombre'];
                continue;
            }
            $ins->bindValue(1, $a['nombre']);
            $ins->bindValue(2, $a['mime']);
            $ins->bindValue(3, strlen($a['contenido']), PDO::PARAM_INT);
            $ins->bindValue(4, $a['contenido'], PDO::PARAM_LOB);
            $ins->bindValue(5, $hash);
            $ins->bindValue(6, $nota);
            $ins->bindValue(7, $usuarioId ?: null, $usuarioId ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->execute();
            $ids[] = (int) $this->pdo->lastInsertId();
        }
        return ['ok' => $ids !== [], 'ids' => $ids, 'repetidos' => $repetidos, 'errores' => $errores];
    }

    /**
     * La bandeja (sin el contenido de los archivos).
     * @param string $filtro '' = para cargar (sin leer, leídas y con error) | 'cargadas' | 'descartadas' | 'todas'
     * @return array<int,array<string,mixed>>
     */
    public function listar(string $filtro = ''): array
    {
        $w = match ($filtro) {
            'cargadas' => "s.estado = 'C'",
            'descartadas' => "s.estado = 'D'",
            'todas' => '1 = 1',
            default => "s.estado IN ('P', 'L', 'E')",
        };
        $filas = $this->pdo->query("SELECT s.id, s.nombre, s.mime, s.tamano, s.estado, s.lectura, s.error, s.nota, s.compra_id, s.creado_en, s.leido_en,
                u.nombre AS usuario, c.tipo AS c_tipo, c.letra AS c_letra, c.punto_venta AS c_pv, c.numero AS c_numero, c.total AS c_total
            FROM compras_subidas s LEFT JOIN usuarios u ON u.id = s.usuario_id LEFT JOIN compras c ON c.id = s.compra_id
            WHERE {$w} ORDER BY s.creado_en DESC, s.id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($filas as &$f) {
            $f['leido'] = $f['lectura'] !== null ? (json_decode((string) $f['lectura'], true) ?: null) : null;
            unset($f['lectura']);
        }
        return $filas;
    }

    public function pendientesDeLeer(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM compras_subidas WHERE estado = 'P'")->fetchColumn();
    }

    public function paraCargar(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM compras_subidas WHERE estado IN ('P', 'L', 'E')")->fetchColumn();
    }

    /** @return array<string,mixed>|null con el contenido */
    public function obtener(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM compras_subidas WHERE id = ?');
        $st->execute([$id]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
        if ($f === false) {
            return null;
        }
        $f['leido'] = $f['lectura'] !== null ? (json_decode((string) $f['lectura'], true) ?: null) : null;
        return $f;
    }

    /**
     * Lee el archivo con la IA y guarda la lectura (o el error). Se puede volver a leer mientras no esté cargada ni descartada.
     * @return array{ok:bool,error?:string,estado:string,leido?:array<string,mixed>}
     */
    public function leer(int $id, ?LectorFactura $lector = null): array
    {
        $s = $this->obtener($id);
        if ($s === null || !in_array($s['estado'], ['P', 'L', 'E'], true)) {
            return ['ok' => false, 'error' => 'Esa factura ya no está para leer.', 'estado' => (string) ($s['estado'] ?? '')];
        }
        if (!Ia::disponible()) {
            return ['ok' => false, 'error' => 'La lectura con IA no está activada: cargala a mano.', 'estado' => (string) $s['estado']];
        }
        try {
            $leido = ($lector ?? new LectorFactura())->leer((string) $s['contenido'], (string) $s['mime'], (string) $s['nombre']);
        } catch (\RuntimeException $e) {
            $this->pdo->prepare("UPDATE compras_subidas SET estado = 'E', error = ?, leido_en = NOW() WHERE id = ? AND estado IN ('P', 'L', 'E')")
                ->execute([mb_substr($e->getMessage(), 0, 255), $id]);
            return ['ok' => false, 'error' => $e->getMessage(), 'estado' => 'E'];
        }
        $this->pdo->prepare("UPDATE compras_subidas SET estado = 'L', lectura = ?, error = '', leido_en = NOW() WHERE id = ? AND estado IN ('P', 'L', 'E')")
            ->execute([json_encode($leido, JSON_UNESCAPED_UNICODE), $id]);
        return ['ok' => true, 'estado' => 'L', 'leido' => $leido];
    }

    /**
     * Lo que necesita la carga de la compra a partir de la subida: los datos del formulario o, si ya está cargada, la compra existente (D-170).
     * @return array{ok:bool,error?:string,datos?:array<string,mixed>,compra_id?:int}
     */
    public function datosCompra(int $id, int $usuarioId): array
    {
        $s = $this->obtener($id);
        if ($s === null) {
            return ['ok' => false, 'error' => 'No se encontró esa factura subida.'];
        }
        if ($s['estado'] === 'C') {
            return ['ok' => true, 'compra_id' => (int) $s['compra_id']];
        }
        if ($s['estado'] === 'D') {
            return ['ok' => false, 'error' => 'Esa factura está descartada.'];
        }
        $m = static fn (float $v) => number_format($v, 2, ',', '.');
        $d = ['fecha' => date('d/m/Y'), 'tipo' => 'FC', 'forma' => 'C', 'subida_id' => $id, 'origen_arca' => 'subida', 'subida_pdf' => $s['mime'] === 'application/pdf' ? '1' : ''];
        $avisos = [];
        $x = is_array($s['leido']) ? $s['leido'] : null;
        if ($x === null) {
            $avisos[] = $s['estado'] === 'E' ? 'No se pudo leer el archivo (' . $s['error'] . '): completá los datos mirando la factura.'
                : 'Completá los datos mirando la factura (no se leyó con IA).';
            $d['avisos_arca'] = $avisos;
            return ['ok' => true, 'datos' => $d];
        }
        $letra = (string) $x['letra'];
        $prov = null;
        if ($x['cuit'] !== '') {
            $existente = ComprobanteArca::proveedor((string) $x['cuit']);
            if ($existente !== null && $x['numero'] > 0 && $letra !== '') {
                $st = $this->pdo->prepare("SELECT id FROM compras WHERE proveedor_id = ? AND tipo = ? AND letra = ? AND punto_venta = ? AND numero = ? AND estado = 'V' LIMIT 1");
                $st->execute([(int) $existente['id'], $x['tipo'], $letra, $x['punto_venta'], $x['numero']]);
                $ya = $st->fetchColumn();
                if ($ya !== false) {
                    $this->marcarCargada($id, (int) $ya, $usuarioId);
                    return ['ok' => true, 'compra_id' => (int) $ya];
                }
            }
            $p = ComprobanteArca::proveedorOAlta((string) $x['cuit'], (string) $x['proveedor'], $letra !== '' ? $letra : 'A');
            if ($p['ok']) {
                $prov = $p['proveedor'];
                if ($p['nuevo']) {
                    $avisos[] = 'Se dio de alta el proveedor ' . $prov['razon_social'] . ' (C.U.I.T. ' . cuit_texto((string) $x['cuit']) . '): revisá sus datos en Proveedores.';
                }
            } else {
                $avisos[] = $p['error'] . ' Elegí el proveedor de la lista.';
            }
        } else {
            $avisos[] = 'No se leyó el CUIT del proveedor' . ($x['proveedor'] !== '' ? ' («' . $x['proveedor'] . '»)' : '') . ': elegilo de la lista.';
        }
        if ($prov !== null) {
            $d['proveedor'] = (int) $prov['id'];
        }
        $d['tipo'] = (string) $x['tipo'];
        if ($letra !== '') {
            $d['letra'] = $letra;
        }
        if ($x['punto_venta'] > 0) {
            $d['punto_venta'] = (string) $x['punto_venta'];
        }
        if ($x['numero'] > 0) {
            $d['numero'] = (string) $x['numero'];
        }
        if ($x['fecha'] !== '') {
            $d['fecha'] = date('d/m/Y', (int) strtotime((string) $x['fecha']));
        }
        if ($x['cae'] !== '') {
            $d['cae'] = (string) $x['cae'];
        }
        if ($x['vence'] !== '') {
            $d['vence'] = date('d/m/Y', (int) strtotime((string) $x['vence']));
        } elseif ($prov !== null && (int) ($prov['plazo_dias'] ?? 0) > 0 && $x['fecha'] !== '') {
            $d['vence'] = date('d/m/Y', (int) strtotime($x['fecha'] . ' +' . (int) $prov['plazo_dias'] . ' days'));
        }
        if ((float) $x['total'] > 0) {
            $d['total_impreso'] = $m((float) $x['total']);
        }
        $percepciones = array_sum(array_column((array) $x['percepciones'], 'importe'));
        if ($letra !== '' && ComprasService::discrimina((string) $x['tipo'], $letra)) {
            foreach ((array) $x['neto'] as $k => $v) {
                $d['neto'][(string) $k] = $m((float) $v);
                $d['iva'][(string) $k] = $m((float) ($x['iva'][$k] ?? 0));
            }
            if ((float) $x['no_gravado'] > 0) {
                $d['no_gravado'] = $m((float) $x['no_gravado']);
            }
            if ((float) $x['exento'] > 0) {
                $d['exento'] = $m((float) $x['exento']);
            }
        } elseif ((float) $x['total'] > 0) {
            $d['importe'] = $m(max(0, (float) $x['total'] - $percepciones));
        }
        foreach (array_values((array) $x['percepciones']) as $i => $t) {
            $d['trib'][$i] = ['tipo' => (string) $t['tipo'], 'detalle' => (string) $t['detalle'], 'importe' => $m((float) $t['importe'])];
        }
        $nuestro = preg_replace('/\D/', '', (string) $this->pdo->query('SELECT cuit FROM parametros WHERE id = 1')->fetchColumn()) ?? '';
        if ((string) $x['receptor'] !== '' && $nuestro !== '' && $nuestro !== '0' && (string) $x['receptor'] !== $nuestro) {
            $avisos[] = 'Atención: la factura está a nombre de otro CUIT (' . cuit_texto((string) $x['receptor']) . '), no del de la empresa.';
        }
        if (!in_array((string) $x['moneda'], ['ARS', 'PES', '$', ''], true)) {
            $avisos[] = 'La factura está en ' . $x['moneda'] . ': pasá los importes a pesos.';
        }
        foreach ((array) $x['notas'] as $n) {
            $avisos[] = 'Lectura: ' . $n;
        }
        if ((array) $x['items'] !== []) {
            $avisos[] = 'La factura tiene ' . count((array) $x['items']) . ' renglón(es) leído(s): quedan guardados para cargar el stock.';
        }
        $avisos[] = 'Revisá cada dato contra la factura y elegí el centro de costos antes de grabar.';
        $d['avisos_arca'] = $avisos;
        return ['ok' => true, 'datos' => $d];
    }

    /** Marca la subida como cargada en esa compra (solo si seguía para cargar). */
    public function marcarCargada(int $id, int $compraId, int $usuarioId): bool
    {
        $st = $this->pdo->prepare("UPDATE compras_subidas SET estado = 'C', compra_id = ?, cerrado_por = ?, cerrado_en = NOW() WHERE id = ? AND estado IN ('P', 'L', 'E')");
        $st->execute([$compraId, $usuarioId ?: null, $id]);
        return $st->rowCount() > 0;
    }

    /** @param int[] $ids @return int cuántas se descartaron */
    public function descartar(array $ids, int $usuarioId): int
    {
        $n = 0;
        $st = $this->pdo->prepare("UPDATE compras_subidas SET estado = 'D', cerrado_por = ?, cerrado_en = NOW() WHERE id = ? AND estado IN ('P', 'L', 'E')");
        foreach (array_unique(array_filter(array_map('intval', $ids))) as $id) {
            $st->execute([$usuarioId ?: null, $id]);
            $n += $st->rowCount();
        }
        return $n;
    }

    /** @param int[] $ids @return int cuántas volvieron a la bandeja */
    public function restaurar(array $ids): int
    {
        $n = 0;
        $st = $this->pdo->prepare("UPDATE compras_subidas SET estado = IF(lectura IS NULL, IF(error = '', 'P', 'E'), 'L'), cerrado_por = NULL, cerrado_en = NULL WHERE id = ? AND estado = 'D'");
        foreach (array_unique(array_filter(array_map('intval', $ids))) as $id) {
            $st->execute([$id]);
            $n += $st->rowCount();
        }
        return $n;
    }

    /**
     * El archivo como «subido» (para que ComprasService::grabar lo guarde como adjunto de la compra): se escribe en un temporal que se borra al terminar el pedido.
     * @return array<string,mixed>|null
     */
    public function comoAdjunto(int $id): ?array
    {
        $s = $this->obtener($id);
        if ($s === null || !in_array($s['estado'], ['P', 'L', 'E'], true)) {
            return null;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'fwsub');
        file_put_contents($tmp, (string) $s['contenido']);
        register_shutdown_function(static fn () => @unlink($tmp));
        return ['name' => (string) $s['nombre'], 'type' => (string) $s['mime'], 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int) $s['tamano']];
    }
}
