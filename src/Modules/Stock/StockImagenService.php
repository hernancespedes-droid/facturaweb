<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Db;
use App\Core\Valida;
use App\Modules\Articulos\Precios;
use App\Modules\Compras\SubidasService;
use PDO;

/**
 * Cargar stock desde una imagen (0.74.0, módulo stock_imagen, D-174…D-177).
 *
 * Una carga es un «lote» que vive en la sesión mientras se revisa: lo leído de la imagen (LectorStock) o de una factura subida
 * (compras_subidas.lectura), con el artículo reconocido de cada renglón (CoincidenciasArticulos). Al grabar, todo se mueve en una sola
 * transacción con origen IMAGEN y un mismo grupo, y queda registrado en stock_cargas_imagen.
 *
 * DECISIÓN D-174: la pantalla usa el permiso de siempre para mover stock (stock.mover); el costo, solo con articulos.precios.
 * DECISIÓN D-176: dos formas, como el «Ingreso» y el «Ajuste» manuales: «Ingreso» suma lo leído (remito, factura, lo que llegó) y «Conteo»
 *   deja el stock del depósito en lo contado (planilla de inventario). En conteo un artículo no puede estar en dos renglones.
 * DECISIÓN D-177: desde «Subir facturas de compra», «Al stock» arma la carga con los renglones ya leídos (sin volver a pagar la IA). El costo se
 *   propone solo de una factura A (el unitario es sin IVA); de una B o C queda vacío. Se avisa si esa factura ya se pasó al stock.
 */
final class StockImagenService
{
    public const MODOS = ['INGRESO' => 'Ingreso: sumar lo que llegó (remito, factura)', 'CONTEO' => 'Conteo: dejar el stock en lo contado'];
    public const ESTADOS = ['recordado' => 'Elegido antes', 'codigo' => 'Por código', 'parecido' => 'Parecido: revisalo', 'dudoso' => 'Elegí uno', 'ninguno' => 'Sin coincidencias', 'manual' => 'Elegido'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    /**
     * El lote para revisar a partir de una lectura.
     * @param array{documento:string,proveedor:string,numero:string,fecha?:string,con_iva:bool,items:array<int,array<string,mixed>>,notas:string[]} $lectura
     * @return array<string,mixed>
     */
    public function armar(array $lectura, string $modo, int $deposito, string $nombre, ?int $subidaId = null): array
    {
        $items = array_values($lectura['items']);
        $rec = (new CoincidenciasArticulos($this->pdo))->reconocer(array_map(static fn ($it) => ['codigo' => (string) $it['codigo'], 'barras' => (string) ($it['barras'] ?? ''),
            'descripcion' => (string) $it['descripcion']], $items));
        $filas = [];
        foreach ($items as $i => $it) {
            $r = $rec[$i];
            $art = $r['articulo'];
            $filas[] = ['codigo' => (string) $it['codigo'], 'barras' => (string) ($it['barras'] ?? ''), 'descripcion' => (string) $it['descripcion'],
                'cantidad' => (float) $it['cantidad'], 'bultos' => (bool) ($it['bultos'] ?? false) && $art !== null && (int) $art['bulto'] > 0,
                'costo' => (float) ($it['costo'] ?? 0), 'estado' => $r['estado'], 'articulo' => $art, 'candidatos' => $r['candidatos'], 'usar' => $art !== null || $r['estado'] !== 'ninguno'];
        }
        $titulo = trim(ucfirst($lectura['documento']) . ' ' . $lectura['numero'] . ($lectura['proveedor'] !== '' ? ' de ' . $lectura['proveedor'] : ''));
        return [
            'token' => bin2hex(random_bytes(12)), 'creado' => time(), 'nombre' => mb_substr($nombre, 0, 150), 'subida_id' => $subidaId,
            'modo' => isset(self::MODOS[$modo]) ? $modo : 'INGRESO', 'deposito' => $deposito, 'motivo' => mb_substr($titulo, 0, 200),
            'con_iva' => (bool) $lectura['con_iva'], 'notas' => $lectura['notas'], 'filas' => $filas,
        ];
    }

    /**
     * La lectura de una factura de «Subir facturas de compra», con la forma de LectorStock (D-177).
     * @return array{ok:bool,error?:string,lectura?:array<string,mixed>,nombre?:string,ya?:array<string,mixed>|null}
     */
    public function lecturaDeSubida(int $id): array
    {
        $s = (new SubidasService())->obtener($id);
        if ($s === null) {
            return ['ok' => false, 'error' => 'No existe esa factura subida.'];
        }
        $x = $s['leido'];
        if (!is_array($x) || ($x['items'] ?? []) === []) {
            return ['ok' => false, 'error' => 'Esa factura no tiene renglones leídos para pasar al stock.'];
        }
        $conCosto = ($x['letra'] ?? '') === 'A';
        $items = [];
        foreach ((array) $x['items'] as $it) {
            $items[] = ['codigo' => (string) ($it['codigo'] ?? ''), 'barras' => '', 'descripcion' => (string) ($it['descripcion'] ?? ''), 'cantidad' => (float) ($it['cantidad'] ?? 0),
                'bultos' => false, 'costo' => $conCosto ? (float) ($it['unitario'] ?? 0) : 0.0];
        }
        $notas = $conCosto ? [] : ['La factura no es A: el costo no se propone (los precios incluyen IVA).'];
        $numero = (int) ($x['punto_venta'] ?? 0) > 0 ? sprintf('%05d-%08d', (int) $x['punto_venta'], (int) $x['numero']) : '';
        $ya = $this->pdo->prepare('SELECT c.creado_en, u.nombre AS usuario FROM stock_cargas_imagen c LEFT JOIN usuarios u ON u.id = c.usuario_id WHERE c.subida_id = ? ORDER BY c.id DESC LIMIT 1');
        $ya->execute([$id]);
        return ['ok' => true, 'nombre' => (string) $s['nombre'], 'ya' => $ya->fetch() ?: null, 'lectura' => [
            'documento' => 'factura', 'proveedor' => (string) ($x['proveedor'] ?? ''), 'numero' => trim(($x['tipo'] ?? '') . ' ' . ($x['letra'] ?? '') . ' ' . $numero),
            'con_iva' => !$conCosto, 'items' => $items, 'notas' => $notas]];
    }

    /**
     * Mueve el stock con lo revisado. $post trae modo, deposito, motivo y filas[i][usar|articulo|cantidad|unidad|costo].
     * @param array<string,mixed> $lote @param array<string,mixed> $post
     * @return array{ok:bool,error?:string,errores?:array<int,string>,movidos?:int,costos?:string[],id?:int}
     */
    public function grabar(array $lote, array $post, int $usuarioId, bool $puedeCosto): array
    {
        $stock = new StockService($this->pdo);
        $modo = (string) ($post['modo'] ?? '');
        if (!isset(self::MODOS[$modo])) {
            return ['ok' => false, 'error' => 'Elegí si es un ingreso o un conteo.'];
        }
        $deposito = (int) ($post['deposito'] ?? 0);
        if (!in_array($deposito, array_map(static fn ($d) => (int) $d['id'], $stock->depositos()), true)) {
            return ['ok' => false, 'error' => 'Elegí el depósito.'];
        }
        $motivo = mb_substr(trim((string) ($post['motivo'] ?? '')), 0, 200);
        $errores = [];
        $renglones = [];
        $vistos = [];
        foreach ((array) $lote['filas'] as $i => $fila) {
            $p = (array) (($post['filas'] ?? [])[$i] ?? []);
            if (empty($p['usar'])) {
                continue;
            }
            $art = $stock->resolverArticulo((string) ($p['articulo'] ?? ''));
            if ($art === null) {
                $errores[$i] = 'Elegí el artículo (o destildá el renglón para no cargarlo).';
                continue;
            }
            $cant = Valida::decimal((string) ($p['cantidad'] ?? ''));
            if ($cant === null || $cant < 0 || $cant > 999999999 || ($modo === 'INGRESO' && $cant <= 0)) {
                $errores[$i] = 'La cantidad no es válida.';
                continue;
            }
            [$u, $err] = $stock->aUnidades((string) $art['codigo'], $cant, ($p['unidad'] ?? '') === 'bultos' ? 'bultos' : 'unidades');
            if ($u === null) {
                $errores[$i] = (string) $err;
                continue;
            }
            $costo = null;
            if ($puedeCosto && $modo === 'INGRESO' && trim((string) ($p['costo'] ?? '')) !== '') {
                $costo = Valida::decimal((string) $p['costo']);
                if ($costo === null || $costo < 0 || $costo > 99999999999) {
                    $errores[$i] = 'El costo no es válido.';
                    continue;
                }
                if (($p['unidad'] ?? '') === 'bultos' && $cant > 0) {
                    $costo = round($costo * $cant / $u, 4); // el costo escrito es por bulto
                }
            }
            $codigo = (string) $art['codigo'];
            if ($modo === 'CONTEO' && isset($vistos[$codigo])) {
                $errores[$i] = 'En un conteo cada artículo va en un solo renglón (ya está en el renglón ' . ($vistos[$codigo] + 1) . ').';
                continue;
            }
            $vistos[$codigo] = $i;
            $renglones[] = ['i' => $i, 'codigo' => $codigo, 'unidades' => $u, 'costo' => $costo, 'fila' => $fila];
        }
        if ($errores !== []) {
            return ['ok' => false, 'error' => 'Hay renglones para corregir.', 'errores' => $errores];
        }
        if ($renglones === []) {
            return ['ok' => false, 'error' => 'No hay renglones tildados para cargar.'];
        }
        $grupo = bin2hex(random_bytes(16));
        $texto = ($modo === 'CONTEO' ? 'Conteo desde una imagen' : 'Ingreso desde una imagen') . ($motivo !== '' ? ': ' . $motivo : '');
        $costos = [];
        $movidos = 0;
        $coinc = new CoincidenciasArticulos($this->pdo);
        $this->pdo->beginTransaction();
        try {
            $saldo = $this->pdo->prepare('SELECT saldo FROM stock_saldos WHERE articulo = ? AND deposito_id = ? FOR UPDATE');
            foreach ($renglones as $r) {
                $mov = $r['unidades'];
                if ($modo === 'CONTEO') {
                    $saldo->execute([$r['codigo'], $deposito]);
                    $mov = $r['unidades'] - (float) ($saldo->fetchColumn() ?: 0);
                }
                if (abs($mov) > 0.0004) {
                    $stock->mover($r['codigo'], $deposito, $mov, 'IMAGEN', null, $usuarioId, $texto, $grupo);
                    $movidos++;
                }
                if ($r['costo'] !== null) {
                    $actual = $this->pdo->prepare('SELECT costo FROM articulos WHERE codigo = ?');
                    $actual->execute([$r['codigo']]);
                    if (abs((float) $actual->fetchColumn() - $r['costo']) >= 0.00005) {
                        (new Precios($this->pdo))->aplicar($r['codigo'], $r['costo'], false, 'STOCK', $usuarioId, $texto);
                        $costos[] = $r['codigo'];
                    }
                }
                // se recuerda lo que eligió el usuario (salvo que el código leído ya fuera el del artículo)
                $f = $r['fila'];
                if ($f['estado'] !== 'codigo' || ($f['articulo']['codigo'] ?? null) !== $r['codigo']) {
                    $coinc->recordar((string) $f['codigo'], (string) $f['descripcion'], $r['codigo'], $usuarioId);
                }
            }
            $this->pdo->prepare('INSERT INTO stock_cargas_imagen (nombre, modo, deposito_id, motivo, renglones, grupo, subida_id, usuario_id, creado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                ->execute([(string) $lote['nombre'], $modo, $deposito, $motivo, count($renglones), $grupo, $lote['subida_id'] ?? null, $usuarioId > 0 ? $usuarioId : null]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['ok' => true, 'movidos' => $movidos, 'renglones' => count($renglones), 'costos' => array_values(array_unique($costos)), 'id' => $id];
    }

    /** Las últimas cargas, para la pantalla. @return array<int,array<string,mixed>> */
    public function ultimas(int $cuantas = 10): array
    {
        $st = $this->pdo->prepare('SELECT c.*, u.nombre AS usuario, d.nombre AS deposito FROM stock_cargas_imagen c LEFT JOIN usuarios u ON u.id = c.usuario_id
            LEFT JOIN depositos d ON d.id = c.deposito_id ORDER BY c.id DESC LIMIT ' . max(1, min(50, $cuantas)));
        $st->execute();
        return $st->fetchAll();
    }
}
