<?php
declare(strict_types=1);

namespace App\Modules\Articulos;

use App\Core\Db;
use App\Modules\FacturacionMasiva\Coincidencias;
use App\Modules\Stock\CoincidenciasArticulos;
use PDO;

/**
 * Lista de precios del proveedor → costos (0.80.0, módulo lista_proveedor, D-197…D-199).
 *  armar()   empareja cada renglón leído con un artículo y calcula el costo nuevo: primero lo recordado para ESE proveedor (listas_proveedor_alias),
 *            después código / EAN / SKU y parecido por descripción (Stock\CoincidenciasArticulos, D-186). Lo dudoso no se tilda.
 *  costo()   precio de lista × cotización × (1 − bonificación %) ÷ (1 + IVA del artículo, si la lista trae IVA)  (D-198).
 *  aplicar() en una transacción: graba los costos con Precios::aplicar (origen LISTA; los artículos con precio automático recalculan sus listas),
 *            deja la lista en precios_actualizaciones (se ve y se deshace en «Actualización de precios», D-199) y recuerda lo elegido.
 */
final class ListaProveedor
{
    /** Variación que se marca para revisar (suba o baja). */
    public const SALTO = 50.0;
    public const ESTADOS = ['recordado' => 'Recordado', 'codigo' => 'Por código', 'parecido' => 'Parecido: revisalo', 'dudoso' => 'Elegí cuál', 'ninguno' => 'Sin coincidencia'];

    private PDO $pdo;
    private Precios $precios;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
        $this->precios = new Precios($this->pdo);
    }

    public static function claveProveedor(string $p): string
    {
        return mb_substr(Coincidencias::normalizar($p), 0, 120);
    }

    /**
     * Opciones de la lista, controladas.
     * @param array<string,mixed> $in
     * @return array{proveedor:string,con_iva:bool,bonificacion:float,cotizacion:float,precios:bool}
     */
    public static function opciones(array $in): array
    {
        $bonif = \App\Core\Valida::decimal((string) ($in['bonificacion'] ?? '')) ?? 0.0;
        $cot = \App\Core\Valida::decimal((string) ($in['cotizacion'] ?? '')) ?? 0.0;
        return ['proveedor' => mb_substr(trim((string) ($in['proveedor'] ?? '')), 0, 120), 'con_iva' => !empty($in['con_iva']),
            'bonificacion' => max(-100.0, min(99.0, round($bonif, 2))), 'cotizacion' => $cot > 0 ? round($cot, 4) : 1.0, 'precios' => !empty($in['precios'])];
    }

    /** @param array{con_iva:bool,bonificacion:float,cotizacion:float} $op */
    public static function costo(float $precio, array $op, float $ivaPct): float
    {
        $c = $precio * $op['cotizacion'] * (1 - $op['bonificacion'] / 100);
        if ($op['con_iva'] && $ivaPct > 0) {
            $c /= 1 + $ivaPct / 100;
        }
        return round($c, 4);
    }

    /**
     * @param array{items:array<int,array{codigo:string,barras:string,descripcion:string,precio:float}>,notas:string[],con_ia:bool} $lectura
     * @param array{proveedor:string,con_iva:bool,bonificacion:float,cotizacion:float,precios:bool} $op
     * @return array<string,mixed> el lote para revisar (va a la sesión)
     */
    public function armar(array $lectura, array $op, string $nombre): array
    {
        $items = $lectura['items'];
        $rec = $this->recordados($op['proveedor'], $items);
        $faltan = array_diff_key($items, $rec);
        $otros = $faltan !== [] ? (new CoincidenciasArticulos($this->pdo))->reconocer($faltan) : [];
        $filas = [];
        foreach ($items as $i => $it) {
            $r = $rec[$i] ?? $otros[$i] ?? ['estado' => 'ninguno', 'articulo' => null, 'candidatos' => []];
            $filas[] = ['codigo' => $it['codigo'], 'barras' => $it['barras'], 'descripcion' => $it['descripcion'], 'precio' => $it['precio'], 'estado' => $r['estado'],
                'articulo' => $r['articulo']['codigo'] ?? '', 'candidatos' => array_map(static fn ($c) => ['codigo' => $c['codigo'], 'descripcion' => $c['descripcion']], array_slice($r['candidatos'], 0, 4)),
                'usar' => in_array($r['estado'], ['recordado', 'codigo', 'parecido'], true)];
        }
        return ['token' => bin2hex(random_bytes(12)), 'creado' => time(), 'nombre' => $nombre, 'opciones' => $op, 'notas' => $lectura['notas'],
            'con_ia' => $lectura['con_ia'], 'filas' => $filas];
    }

    /**
     * Lo que se va a aplicar con lo que eligió el usuario: costo actual y nuevo, variación y cómo quedan los precios automáticos.
     * @param array<string,mixed> $lote @param array<int,array<string,mixed>>|null $post filas[i][usar|articulo]
     * @return array{filas:array<int,array<string,mixed>>,cambian:int,saltos:int,errores:array<int,string>}
     */
    public function vistaPrevia(array $lote, ?array $post = null, bool $bloquear = false): array
    {
        $op = $lote['opciones'];
        $st = $this->pdo->prepare('SELECT * FROM articulos WHERE codigo = ?' . ($bloquear ? ' FOR UPDATE' : ''));
        $vistos = [];
        $errores = [];
        $cambian = 0;
        $saltos = 0;
        $filas = [];
        foreach ($lote['filas'] as $i => $f) {
            $p = $post[$i] ?? null;
            $codigo = mb_strtoupper(trim($p !== null ? (string) ($p['articulo'] ?? '') : (string) $f['articulo']));
            $usar = $p !== null ? !empty($p['usar']) : (bool) $f['usar'];
            $x = $f + ['elegido' => $codigo, 'aplicar' => $usar, 'art' => null, 'costo_actual' => null, 'costo_nuevo' => null, 'variacion' => null, 'l1_nuevo' => null, 'automatico' => false];
            if ($codigo !== '') {
                $st->execute([$codigo]);
                $a = $st->fetch(PDO::FETCH_ASSOC);
                if ($a === false || (string) $a['estado'] === 'BA') {
                    if ($usar) {
                        $errores[$i] = 'El artículo ' . $codigo . ' no existe o está dado de baja.';
                    }
                } else {
                    $nuevo = self::costo((float) $f['precio'], $op, (int) ($a['grabado'] ?? 1) === 1 ? $this->precios->porcentajeIva($a['alicuota'] ?? null) : 0.0);
                    $actual = round((float) $a['costo'], 4);
                    $auto = (int) ($a['precio_automatico'] ?? 0) === 1;
                    $x['art'] = ['codigo' => (string) $a['codigo'], 'descripcion' => (string) $a['descripcion']];
                    $x['costo_actual'] = $actual;
                    $x['costo_nuevo'] = $nuevo;
                    $x['variacion'] = $actual > 0 ? round(($nuevo / $actual - 1) * 100, 1) : null;
                    $x['automatico'] = $auto;
                    if ($auto && $op['precios']) {
                        $x['l1_nuevo'] = $this->precios->calcular($a, $nuevo)['listas']['l1']['nuevo'];
                    }
                    $x['l1_actual'] = (float) $a['precio_de_venta_1'];
                    if ($usar) {
                        if (isset($vistos[$codigo])) {
                            $errores[$i] = 'El artículo ' . $codigo . ' ya está en el renglón ' . ($vistos[$codigo] + 1) . ': dejá uno solo tildado.';
                        }
                        $vistos[$codigo] = $i;
                        if (abs($nuevo - $actual) >= 0.00005) {
                            $cambian++;
                        }
                        if ($x['variacion'] !== null && abs($x['variacion']) >= self::SALTO) {
                            $saltos++;
                        }
                    }
                }
            } elseif ($usar) {
                $errores[$i] = 'Elegí el artículo o destildá el renglón.';
            }
            $filas[$i] = $x;
        }
        return ['filas' => $filas, 'cambian' => $cambian, 'saltos' => $saltos, 'errores' => $errores];
    }

    /**
     * Aplica los costos tildados en una transacción.
     * @param array<string,mixed> $lote @param array<int,array<string,mixed>> $post
     * @return array{ok:bool,error?:string,errores?:array<int,string>,id?:int,cambiados?:int,manuales?:string[]}
     */
    public function aplicar(array $lote, array $post, int $usuarioId): array
    {
        $this->pdo->beginTransaction();
        try {
            $v = $this->vistaPrevia($lote, $post, true);
            if ($v['errores'] !== []) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'Revisá los renglones marcados.', 'errores' => $v['errores']];
            }
            if ($v['cambian'] === 0) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'No hay costos para cambiar: tildá al menos un renglón con un costo distinto del actual.', 'errores' => []];
            }
            $op = $lote['opciones'];
            $desc = 'Lista de ' . ($op['proveedor'] !== '' ? $op['proveedor'] : 'proveedor') . ' (' . $lote['nombre'] . ')'
                . ($op['bonificacion'] != 0 ? ', bonif. ' . rtrim(rtrim(number_format($op['bonificacion'], 2, ',', ''), '0'), ',') . ' %' : '')
                . ($op['cotizacion'] != 1 ? ', cotiz. ' . number_format($op['cotizacion'], 2, ',', '.') : '') . ($op['con_iva'] ? ', con IVA' : '');
            $this->pdo->prepare('INSERT INTO precios_actualizaciones (fecha, usuario_id, descripcion, parametros, articulos, a_manual) VALUES (NOW(), ?, ?, ?, ?, 0)')
                ->execute([$usuarioId ?: null, mb_substr($desc, 0, 255), json_encode(['origen' => 'lista_proveedor'] + $op + ['archivo' => $lote['nombre'], 'renglones' => count($lote['filas'])],
                    JSON_UNESCAPED_UNICODE), $v['cambian']]);
            $id = (int) $this->pdo->lastInsertId();
            $cambiados = 0;
            $manuales = [];
            $prov = self::claveProveedor($op['proveedor']);
            foreach ($v['filas'] as $f) {
                if (!$f['aplicar'] || $f['art'] === null) {
                    continue;
                }
                $auto = $f['automatico'] ? 1 : 0;
                $r = $this->precios->aplicar($f['art']['codigo'], (float) $f['costo_nuevo'], $f['automatico'] && $op['precios'], 'LISTA', $usuarioId ?: null,
                    mb_substr('#' . $id . ' ' . $desc, 0, 160), ['actualizacion_id' => $id, 'automatico_anterior' => $auto, 'automatico' => $auto]);
                if ($r['cambio']) {
                    $cambiados++;
                    if (!$f['automatico'] || !$op['precios']) {
                        $manuales[] = $f['art']['codigo'];
                    }
                }
                if ($prov !== '') {
                    $this->recordar($prov, (string) $f['codigo'], (string) $f['descripcion'], $f['art']['codigo'], $usuarioId);
                }
            }
            $this->pdo->prepare('UPDATE precios_actualizaciones SET articulos = ? WHERE id = ?')->execute([$cambiados, $id]);
            $this->pdo->commit();
            return ['ok' => true, 'id' => $id, 'cambiados' => $cambiados, 'manuales' => $manuales];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function recordar(string $prov, string $codigoLista, string $descripcion, string $articulo, int $usuarioId): void
    {
        foreach (CoincidenciasArticulos::claves($codigoLista, $descripcion) as $k) {
            $this->pdo->prepare('INSERT INTO listas_proveedor_alias (proveedor, clave, articulo, texto_original, usos, actualizado_en, usuario_id) VALUES (?, ?, ?, ?, 1, NOW(), ?)
                ON DUPLICATE KEY UPDATE articulo = VALUES(articulo), texto_original = VALUES(texto_original), usos = usos + 1, actualizado_en = NOW(), usuario_id = VALUES(usuario_id)')
                ->execute([$prov, mb_substr($k, 0, 200), $articulo, mb_substr(trim($codigoLista . ' ' . $descripcion), 0, 200), $usuarioId > 0 ? $usuarioId : null]);
        }
    }

    /**
     * Renglones que ya se eligieron antes para este proveedor (primero por código de la lista, después por descripción).
     * @param array<int,array{codigo:string,barras:string,descripcion:string}> $items
     * @return array<int,array{estado:string,articulo:array<string,mixed>,candidatos:array<int,mixed>}>
     */
    private function recordados(string $proveedor, array $items): array
    {
        $prov = self::claveProveedor($proveedor);
        if ($prov === '') {
            return [];
        }
        $st = $this->pdo->prepare("SELECT l.clave, a.codigo, a.descripcion FROM listas_proveedor_alias l JOIN articulos a ON a.codigo = l.articulo AND a.estado <> 'BA' WHERE l.proveedor = ?");
        $st->execute([$prov]);
        $alias = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $alias[(string) $f['clave']] = ['codigo' => (string) $f['codigo'], 'descripcion' => (string) $f['descripcion']];
        }
        $out = [];
        if ($alias === []) {
            return $out;
        }
        foreach ($items as $i => $it) {
            foreach (CoincidenciasArticulos::claves($it['codigo'], $it['descripcion']) as $k) {
                if (isset($alias[$k])) {
                    $out[$i] = ['estado' => 'recordado', 'articulo' => $alias[$k], 'candidatos' => []];
                    break;
                }
            }
        }
        return $out;
    }
}
