<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Db;
use App\Core\Valida;
use App\Modules\FacturacionMasiva\Coincidencias;
use PDO;

/**
 * Ingreso de stock desde la factura del proveedor (0.71.0): reconoce nuestro artículo en cada renglón leído (LectorFacturaProveedor) y graba el ingreso.
 *
 * Reconocer (el usuario igual elige o confirma cada renglón en la grilla, regla de los buscadores):
 *   recordado  ya se eligió ese artículo para ese código/descripción de ese proveedor (stock_facturas_alias)
 *   encontrado el código del proveedor es nuestro código de barras, DUN-14 o SKU; o es nuestro código y la descripción tiene palabras en común
 *   parecido   el más parecido por la descripción, propuesto para confirmar
 *   dudoso     hay varios parecidos: elegí uno
 *   ninguno    no hay nada parecido: buscalo (o dalo de alta)
 *
 * DECISIÓN D-167 (Claude, a confirmar por Hernán): todo el ingreso en una transacción con origen «FACTPROV» (Factura de proveedor) y grupo 'factura:<id>';
 * la misma factura (CUIT + tipo + letra + punto de venta + número) no se carga dos veces sin confirmarlo; una nota de crédito del proveedor propone
 * «Egreso (devolución al proveedor)»; el costo del artículo se actualiza solo si se tilda (y si el usuario tiene articulos.precios), después se pregunta
 * por los precios como en el ingreso manual. Con el módulo de compras, la misma lectura puede abrir «Nueva compra» con todo cargado (ahí la compra mueve el stock).
 */
final class IngresoFactura
{
    public const ORIGEN = 'FACTPROV';
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    /** Clave del proveedor para recordar: el CUIT o, sin CUIT, su nombre normalizado. */
    public static function claveProveedor(array $prov): string
    {
        $cuit = (string) ($prov['cuit'] ?? '');
        return $cuit !== '' ? $cuit : mb_substr('n:' . Coincidencias::normalizar((string) ($prov['nombre'] ?? '')), 0, 120);
    }

    /** Clave del renglón para recordar: el código del proveedor o, sin código, la descripción (normalizados). */
    public static function claveRenglon(array $r): string
    {
        $cod = Coincidencias::normalizar((string) ($r['codigo'] ?? ''));
        return $cod !== '' ? $cod : mb_substr('d:' . Coincidencias::normalizar((string) ($r['descripcion'] ?? '')), 0, 150);
    }

    /**
     * @param array<string,mixed> $lectura lo de LectorFacturaProveedor::normalizar
     * @return array<int,array<string,mixed>> un elemento por renglón: los datos leídos + clave, estado, articulo (propuesto) y candidatos
     */
    public function reconocer(array $lectura): array
    {
        $prov = self::claveProveedor((array) $lectura['proveedor']);
        $renglones = (array) $lectura['renglones'];
        $claves = array_map([self::class, 'claveRenglon'], $renglones);
        $alias = [];
        if ($claves !== []) {
            $st = $this->pdo->prepare("SELECT x.texto, a.codigo, a.descripcion, a.unidades_por_bulto, a.costo FROM stock_facturas_alias x JOIN articulos a ON a.codigo = x.articulo AND a.estado <> 'BA'
                WHERE x.proveedor = ? AND x.texto IN (" . implode(',', array_fill(0, count($claves), '?')) . ')');
            $st->execute([$prov, ...array_values(array_unique($claves))]);
            foreach ($st->fetchAll() as $a) {
                $alias[(string) $a['texto']] = self::publico($a);
            }
        }
        $out = [];
        foreach ($renglones as $i => $r) {
            $fila = $r + ['n' => $i + 1, 'clave' => $claves[$i], 'estado' => 'ninguno', 'articulo' => null, 'candidatos' => []];
            if (isset($alias[$claves[$i]])) {
                $out[] = ['estado' => 'recordado', 'articulo' => $alias[$claves[$i]]] + $fila;
                continue;
            }
            $cands = $this->parecidos((string) $r['descripcion']);
            $exacto = $this->porCodigo((string) $r['codigo']);
            if ($exacto !== null) {
                $porBarras = $exacto['por'] !== 'codigo';
                $comparte = array_intersect(self::palabras((string) $r['descripcion']), self::palabras((string) $exacto['descripcion'])) !== [];
                $art = self::publico($exacto);
                if ($porBarras || $comparte || trim((string) $r['descripcion']) === '') {
                    $out[] = ['estado' => 'encontrado', 'articulo' => $art] + $fila;
                } else {
                    // nuestro código coincide con el del proveedor pero la descripción no tiene nada que ver: puede ser casualidad, que lo confirme
                    $out[] = ['estado' => 'parecido', 'articulo' => $art, 'candidatos' => array_values(array_filter([$art + ['puntaje' => 1.0], ...$cands],
                        static fn ($c, $k) => $k === 0 || $c['codigo'] !== $art['codigo'], ARRAY_FILTER_USE_BOTH))] + $fila;
                }
                continue;
            }
            $primero = $cands[0]['puntaje'] ?? 0.0;
            $segundo = $cands[1]['puntaje'] ?? 0.0;
            if ($cands !== [] && $primero >= 0.6 && $primero - $segundo >= 0.15) {
                $out[] = ['estado' => 'parecido', 'articulo' => $cands[0], 'candidatos' => $cands] + $fila;
            } else {
                $out[] = ['estado' => $cands === [] ? 'ninguno' : 'dudoso', 'candidatos' => $cands] + $fila;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null el artículo activo cuyo código de barras, DUN-14, SKU o código es el del proveedor (único) */
    private function porCodigo(string $cod): ?array
    {
        $cod = trim($cod);
        if ($cod === '') {
            return null;
        }
        $st = $this->pdo->prepare("SELECT codigo, descripcion, unidades_por_bulto, costo, (ean13 = ? OR dun14 = ? OR sku = ? OR codigo_de_barras = ?) AS barras
            FROM articulos WHERE estado <> 'BA' AND (codigo = ? OR ean13 = ? OR dun14 = ? OR sku = ? OR codigo_de_barras = ?) LIMIT 3");
        $st->execute([$cod, $cod, $cod, $cod, mb_strtoupper($cod), $cod, $cod, $cod, $cod]);
        $f = $st->fetchAll();
        if (count($f) !== 1) {
            return null; // nada, o repetido en varios artículos: que elija
        }
        return $f[0] + ['por' => (int) $f[0]['barras'] === 1 ? 'barras' : 'codigo'];
    }

    /** Hasta 4 artículos con palabras de la descripción en común, del más parecido al menos. @return array<int,array<string,mixed>> */
    private function parecidos(string $descripcion): array
    {
        $pal = self::palabras($descripcion);
        if ($pal === []) {
            return [];
        }
        usort($pal, static fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $buscar = array_slice($pal, 0, 6);
        $st = $this->pdo->prepare("SELECT codigo, descripcion, unidades_por_bulto, costo FROM articulos WHERE estado <> 'BA' AND ("
            . implode(' OR ', array_fill(0, count($buscar), 'descripcion LIKE ?')) . ') LIMIT 400');
        $st->execute(array_map(static fn ($p) => '%' . addcslashes($p, '%_\\') . '%', $buscar));
        $puntos = [];
        foreach ($st->fetchAll() as $a) {
            $suyas = self::palabras((string) $a['descripcion']);
            if ($suyas === []) {
                continue;
            }
            $comunes = count(array_intersect($pal, $suyas));
            // palabras en común sobre las del renglón y sobre las del artículo (así «yerba» sola no gana contra «yerba mate suave 1 kg»)
            $p = $comunes / count($pal) * 0.6 + $comunes / count($suyas) * 0.4;
            if ($p >= 0.3) {
                $puntos[] = self::publico($a) + ['puntaje' => round($p, 2)];
            }
        }
        usort($puntos, static fn ($a, $b) => $b['puntaje'] <=> $a['puntaje'] ?: strcmp($a['codigo'], $b['codigo']));
        return array_slice($puntos, 0, 4);
    }

    /** Palabras que cuentan para comparar descripciones (normalizadas, sin unidades sueltas ni conectores). @return string[] */
    public static function palabras(string $t): array
    {
        $fuera = ['de', 'del', 'la', 'el', 'los', 'las', 'con', 'sin', 'por', 'para', 'en', 'y', 'x', 'un', 'una', 'kg', 'gr', 'g', 'cc', 'ml', 'lt', 'l', 'cm', 'mm', 'mts', 'm', 'u', 'un', 'unid', 'uni'];
        $n = Coincidencias::normalizar($t);
        return array_values(array_unique(array_filter(explode(' ', $n), static fn ($p) => $p !== '' && !in_array($p, $fuera, true) && (mb_strlen($p) >= 3 || ctype_digit($p)))));
    }

    /** @return array{codigo:string,descripcion:string,unidades_por_bulto:int,costo:float} */
    private static function publico(array $a): array
    {
        return ['codigo' => (string) $a['codigo'], 'descripcion' => (string) $a['descripcion'], 'unidades_por_bulto' => (int) ($a['unidades_por_bulto'] ?? 0),
            'costo' => (float) ($a['costo'] ?? 0)];
    }

    /** «FC A 0003-00001234 · PROVEEDOR» para el motivo de los movimientos y los avisos. */
    public static function titulo(array $lectura): string
    {
        $c = (array) $lectura['comprobante'];
        $t = trim($c['tipo'] . ' ' . $c['letra']);
        if ((int) $c['numero'] > 0) {
            $t .= ' ' . sprintf('%04d-%08d', (int) $c['punto_venta'], (int) $c['numero']);
        }
        $p = trim((string) $lectura['proveedor']['nombre']);
        return mb_substr($t . ($p !== '' ? ' · ' . $p : ''), 0, 255);
    }

    /** La misma factura ya cargada al stock. @return array<string,mixed>|null */
    public function yaCargada(array $lectura): ?array
    {
        $c = (array) $lectura['comprobante'];
        $cuit = (string) $lectura['proveedor']['cuit'];
        if ($cuit === '' || (int) $c['numero'] <= 0) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT id, creado_en, renglones FROM stock_facturas WHERE cuit = ? AND tipo = ? AND letra = ? AND punto_venta = ? AND numero = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$cuit, $c['tipo'], $c['letra'], (int) $c['punto_venta'], (int) $c['numero']]);
        $f = $st->fetch();
        return $f ?: null;
    }

    /**
     * Valida lo que quedó en la grilla. Solo los renglones tildados («usar»).
     * @param array<int,array<string,mixed>> $filas lo que llega del formulario: usar, articulo, cantidad, unidad, costo, clave, original
     * @return array{ok:bool,error:?string,renglones:array<int,array<string,mixed>>}
     */
    public function validar(array $filas, bool $conCosto): array
    {
        $stock = new StockService($this->pdo);
        $out = [];
        foreach ($filas as $n => $f) {
            if (!is_array($f) || ($f['usar'] ?? '') !== '1') {
                continue;
            }
            $num = is_int($n) ? $n : (int) $n;
            $txt = trim((string) ($f['articulo'] ?? ''));
            if ($txt === '') {
                return ['ok' => false, 'error' => "Renglón {$num}: elegí el artículo (o destildalo para no cargarlo).", 'renglones' => []];
            }
            $art = $stock->resolverArticulo($txt);
            if ($art === null || ($art['estado'] ?? '') === 'BA') {
                return ['ok' => false, 'error' => "Renglón {$num}: «{$txt}» no es un artículo activo; elegilo de la lista.", 'renglones' => []];
            }
            $cant = Valida::decimal((string) ($f['cantidad'] ?? ''));
            if ($cant === null || $cant <= 0 || $cant > 999999999) {
                return ['ok' => false, 'error' => "Renglón {$num}: la cantidad de {$art['codigo']} tiene que ser mayor que cero.", 'renglones' => []];
            }
            $unidad = ($f['unidad'] ?? '') === 'bultos' ? 'bultos' : 'unidades';
            [$u, $err] = $stock->aUnidades((string) $art['codigo'], $cant, $unidad);
            if ($u === null) {
                return ['ok' => false, 'error' => "Renglón {$num} ({$art['codigo']}): {$err}", 'renglones' => []];
            }
            $costo = null;
            $costoTxt = trim((string) ($f['costo'] ?? ''));
            if ($conCosto && $costoTxt !== '') {
                $costo = Valida::decimal($costoTxt);
                if ($costo === null || $costo < 0 || $costo > 99999999999) {
                    return ['ok' => false, 'error' => "Renglón {$num}: el costo de {$art['codigo']} no es válido.", 'renglones' => []];
                }
                if ($unidad === 'bultos') {
                    $costo = round($costo * $cant / $u, 4); // el costo es por bulto: se guarda por unidad
                }
            }
            $out[] = ['n' => $num, 'articulo' => (string) $art['codigo'], 'descripcion' => (string) $art['descripcion'], 'unidades' => $u, 'costo' => $costo,
                'costo_actual' => (float) $art['costo'], 'clave' => mb_substr(trim((string) ($f['clave'] ?? '')), 0, 150), 'original' => mb_substr(trim((string) ($f['original'] ?? '')), 0, 255)];
        }
        if ($out === []) {
            return ['ok' => false, 'error' => 'Tildá al menos un renglón para cargar.', 'renglones' => []];
        }
        return ['ok' => true, 'error' => null, 'renglones' => $out];
    }

    /**
     * Graba el ingreso (o egreso) de todos los renglones en una transacción.
     * @param array<int,array<string,mixed>> $renglones los de validar()
     * @return array{ok:bool,error:?string,id:int,ya:bool,costos:string[]}
     */
    public function grabar(array $lectura, array $renglones, int $deposito, string $modo, bool $actualizarCosto, ?int $usuarioId, string $operacion): array
    {
        $stock = new StockService($this->pdo);
        if (!in_array($deposito, array_map(static fn ($d) => (int) $d['id'], $stock->depositos()), true)) {
            return ['ok' => false, 'error' => 'Elegí un depósito.', 'id' => 0, 'ya' => false, 'costos' => []];
        }
        $modo = $modo === 'EGRESO' ? 'EGRESO' : 'INGRESO';
        $operacion = preg_match('/^[a-f0-9]{32}$/', $operacion) ? $operacion : bin2hex(random_bytes(16));
        $ya = $this->pdo->prepare('SELECT id FROM stock_facturas WHERE operacion = ?');
        $ya->execute([$operacion]);
        if (($id = $ya->fetchColumn()) !== false) {
            return ['ok' => true, 'error' => null, 'id' => (int) $id, 'ya' => true, 'costos' => []]; // el mismo formulario enviado dos veces
        }
        $c = (array) $lectura['comprobante'];
        $titulo = self::titulo($lectura);
        $prov = self::claveProveedor((array) $lectura['proveedor']);
        $costos = [];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO stock_facturas (operacion, proveedor, cuit, tipo, letra, punto_venta, numero, fecha, total, modo, deposito_id, renglones, actualizo_costo, usuario_id, creado_en)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                ->execute([$operacion, mb_substr((string) $lectura['proveedor']['nombre'], 0, 120), (string) $lectura['proveedor']['cuit'], (string) $c['tipo'], (string) $c['letra'],
                    (int) $c['punto_venta'], (int) $c['numero'], $c['fecha'] !== '' ? $c['fecha'] : null, $c['total'], $modo, $deposito, count($renglones),
                    $actualizarCosto ? 1 : 0, $usuarioId]);
            $id = (int) $this->pdo->lastInsertId();
            $precios = new \App\Modules\Articulos\Precios($this->pdo);
            $alias = $this->pdo->prepare('INSERT INTO stock_facturas_alias (proveedor, texto, texto_original, articulo, usos, actualizado_en, usuario_id) VALUES (?, ?, ?, ?, 1, NOW(), ?)
                ON DUPLICATE KEY UPDATE articulo = VALUES(articulo), texto_original = VALUES(texto_original), usos = usos + 1, actualizado_en = NOW(), usuario_id = VALUES(usuario_id)');
            foreach ($renglones as $r) {
                $stock->mover($r['articulo'], $deposito, ($modo === 'EGRESO' ? -1 : 1) * (float) $r['unidades'], self::ORIGEN, null, $usuarioId, $titulo, 'factura:' . $id);
                if ($actualizarCosto && $modo === 'INGRESO' && $r['costo'] !== null && $r['costo'] > 0 && abs((float) $r['costo'] - (float) $r['costo_actual']) >= 0.00005) {
                    $precios->aplicar($r['articulo'], (float) $r['costo'], false, 'STOCK', $usuarioId, $titulo);
                    $costos[] = $r['articulo'];
                }
                if ($r['clave'] !== '' && $prov !== '' && $prov !== 'n:') {
                    $alias->execute([$prov, $r['clave'], $r['original'], $r['articulo'], $usuarioId]);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['ok' => true, 'error' => null, 'id' => $id, 'ya' => false, 'costos' => array_values(array_unique($costos))];
    }

    /** Recuerda los artículos elegidos sin grabar el stock (al pasar a «Nueva compra»). @param array<int,array<string,mixed>> $renglones los de validar() */
    public function recordar(array $lectura, array $renglones, ?int $usuarioId): void
    {
        $prov = self::claveProveedor((array) $lectura['proveedor']);
        if ($prov === '' || $prov === 'n:') {
            return;
        }
        $st = $this->pdo->prepare('INSERT INTO stock_facturas_alias (proveedor, texto, texto_original, articulo, usos, actualizado_en, usuario_id) VALUES (?, ?, ?, ?, 1, NOW(), ?)
            ON DUPLICATE KEY UPDATE articulo = VALUES(articulo), texto_original = VALUES(texto_original), usos = usos + 1, actualizado_en = NOW(), usuario_id = VALUES(usuario_id)');
        foreach ($renglones as $r) {
            if ($r['clave'] !== '') {
                $st->execute([$prov, $r['clave'], $r['original'], $r['articulo'], $usuarioId]);
            }
        }
    }

    /**
     * Los datos del formulario de «Nueva compra» (módulo Compras) con lo leído y los artículos elegidos: la compra registra el IVA, la deuda
     * con el proveedor, el stock y el costo (ComprasService). @param array<int,array<string,mixed>> $renglones los de validar()
     * @return array<string,mixed>
     */
    public static function datosCompra(array $lectura, array $renglones, int $deposito, bool $actualizarCosto, int $proveedorId): array
    {
        $c = (array) $lectura['comprobante'];
        $m = static fn (float $v, int $dec = 2) => number_format($v, $dec, ',', '.');
        $tipo = in_array($c['tipo'], ['FC', 'NC', 'ND'], true) ? $c['tipo'] : 'FC';
        $letra = in_array($c['letra'], ['A', 'B', 'C', 'M'], true) ? $c['letra'] : 'B';
        $d = ['proveedor' => $proveedorId, 'tipo' => $tipo, 'letra' => $letra, 'punto_venta' => (string) ((int) $c['punto_venta'] ?: ''),
            'numero' => (string) ((int) $c['numero'] ?: ''), 'fecha' => $c['fecha'] !== '' ? date('d/m/Y', (int) strtotime($c['fecha'])) : date('d/m/Y'),
            'forma' => 'C', 'a_revisar' => '1', 'con_articulos' => '1', 'deposito' => (string) $deposito, 'actualizar_costo' => $actualizarCosto ? '1' : '0', 'items' => []];
        if ($c['total'] !== null) {
            $d['total_impreso'] = $m((float) $c['total']);
        }
        if (\App\Modules\Compras\ComprasService::discrimina($tipo, $letra)) {
            foreach ((array) $c['alicuotas'] as $k => $a) {
                $d['neto'][(string) $k] = $m((float) $a['neto']);
                $d['iva'][(string) $k] = $m((float) $a['iva']);
            }
        } elseif ($c['total'] !== null) {
            $d['importe'] = $m((float) $c['total']);
        }
        foreach ($renglones as $r) {
            // la compra va en unidades: lo cargado en bultos ya quedó pasado a unidades y el costo, por unidad
            $d['items'][] = ['articulo' => $r['articulo'], 'cantidad' => $m((float) $r['unidades'], 3), 'costo' => $r['costo'] !== null ? $m((float) $r['costo'], 4) : ''];
        }
        return $d;
    }
}
