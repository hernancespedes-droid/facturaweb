<?php
declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Db;
use App\Modules\FacturacionMasiva\Coincidencias;
use PDO;

/**
 * Reconoce el artículo de cada renglón leído de una imagen («Yerba mate 500 g», código del proveedor «PR-4471», EAN…).
 *
 * DECISIÓN D-176 (Claude, a confirmar por Hernán): cómo se reconoce, igual que los clientes de la lista pegada (D-161).
 *  1. Lo que ya se eligió antes para ese código o esa descripción (stock_imagen_alias) → ese artículo («recordado»).
 *  2. Código, código de barras (EAN-13, DUN-14) o SKU igual a uno solo de los artículos activos → ese («por código»).
 *  3. Si no, parecido por palabras de la descripción: uno claramente mejor queda propuesto «parecido: revisalo»; varios parecidos se muestran
 *     para elegir con un clic y no se propone ninguno. Nunca un artículo dado de baja.
 * El usuario revisa todo en la grilla (buscador + lupa en cada fila) y puede cambiar cualquiera antes de mover el stock.
 */
final class CoincidenciasArticulos
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    /** La clave con que se recuerda un renglón: el código leído (si tiene) o la descripción normalizada. */
    public static function claves(string $codigo, string $descripcion): array
    {
        $c = [];
        $cod = mb_strtoupper(trim($codigo));
        if ($cod !== '') {
            $c[] = 'cod:' . mb_substr($cod, 0, 60);
        }
        $d = Coincidencias::normalizar($descripcion);
        if ($d !== '' && !ctype_digit(str_replace(' ', '', $d))) {
            $c[] = 'des:' . mb_substr($d, 0, 140);
        }
        return $c;
    }

    /**
     * @param array<int,array{codigo:string,barras:string,descripcion:string}> $items
     * @return array<int,array{estado:string,articulo:?array<string,mixed>,candidatos:array<int,array<string,mixed>>}> por índice
     */
    public function reconocer(array $items): array
    {
        $alias = $this->alias($items);
        $out = [];
        foreach ($items as $i => $it) {
            foreach (self::claves($it['codigo'], $it['descripcion']) as $k) {
                if (isset($alias[$k])) {
                    $out[$i] = ['estado' => 'recordado', 'articulo' => $alias[$k], 'candidatos' => []];
                    continue 2;
                }
            }
            foreach (array_filter([$it['barras'], $it['codigo']]) as $q) {
                $a = $this->porCodigo($q);
                if ($a !== null) {
                    $out[$i] = ['estado' => 'codigo', 'articulo' => $a, 'candidatos' => []];
                    continue 2;
                }
            }
            $out[$i] = $this->porDescripcion($it['descripcion']);
        }
        return $out;
    }

    /** Recuerda «este código / esta descripción es este artículo» para la próxima imagen. */
    public function recordar(string $codigoLeido, string $descripcion, string $articulo, int $usuarioId): void
    {
        foreach (self::claves($codigoLeido, $descripcion) as $k) {
            if ($k === 'cod:' . mb_strtoupper($articulo)) {
                continue; // el código leído ya es el del artículo: no hace falta recordarlo
            }
            $this->pdo->prepare('INSERT INTO stock_imagen_alias (clave, texto_original, articulo, usos, actualizado_en, usuario_id) VALUES (?, ?, ?, 1, NOW(), ?)
                ON DUPLICATE KEY UPDATE articulo = VALUES(articulo), texto_original = VALUES(texto_original), usos = usos + 1, actualizado_en = NOW(), usuario_id = VALUES(usuario_id)')
                ->execute([$k, mb_substr(trim($codigoLeido . ' ' . $descripcion), 0, 150), $articulo, $usuarioId > 0 ? $usuarioId : null]);
        }
    }

    /** @param array<int,array{codigo:string,barras:string,descripcion:string}> $items @return array<string,array<string,mixed>> clave → artículo */
    private function alias(array $items): array
    {
        $claves = [];
        foreach ($items as $it) {
            array_push($claves, ...self::claves($it['codigo'], $it['descripcion']));
        }
        $claves = array_values(array_unique($claves));
        if ($claves === []) {
            return [];
        }
        $st = $this->pdo->prepare("SELECT s.clave, a.* FROM stock_imagen_alias s JOIN articulos a ON a.codigo = s.articulo AND a.estado = 'AC'
            WHERE s.clave IN (" . implode(',', array_fill(0, count($claves), '?')) . ')');
        $st->execute($claves);
        $out = [];
        foreach ($st->fetchAll() as $f) {
            $out[(string) $f['clave']] = self::publico($f);
        }
        return $out;
    }

    /** @return array<string,mixed>|null el artículo activo con ese código, código de barras o SKU, si es uno solo */
    private function porCodigo(string $q): ?array
    {
        $q = trim($q);
        $st = $this->pdo->prepare("SELECT * FROM articulos WHERE estado = 'AC' AND (codigo = ? OR ean13 = ? OR dun14 = ? OR sku = ? OR codigo_de_barras = ?) LIMIT 2");
        $st->execute([mb_strtoupper($q), $q, $q, $q, $q]);
        $f = $st->fetchAll();
        return count($f) === 1 ? self::publico($f[0]) : null;
    }

    /** @return array{estado:string,articulo:?array<string,mixed>,candidatos:array<int,array<string,mixed>>} */
    private function porDescripcion(string $desc): array
    {
        $pal = Coincidencias::palabras($desc);
        $buscar = array_slice(array_values(array_filter($pal, static fn ($p) => strlen($p) >= 3 && !ctype_digit($p))), 0, 6);
        if ($buscar === []) {
            return ['estado' => 'ninguno', 'articulo' => null, 'candidatos' => []];
        }
        // primero se acotan en la base los que tienen alguna de las palabras (con miles de artículos no se puede comparar con todos)
        $st = $this->pdo->prepare("SELECT * FROM articulos WHERE estado = 'AC' AND (" . implode(' OR ', array_fill(0, count($buscar), 'descripcion LIKE ?')) . ') LIMIT 400');
        $st->execute(array_map(static fn ($p) => '%' . addcslashes(mb_substr($p, 0, 6), '%_\\') . '%', $buscar));
        $clave = implode(' ', $pal);
        $puntos = [];
        $filas = [];
        foreach ($st->fetchAll() as $a) {
            $ap = Coincidencias::palabras((string) $a['descripcion']);
            $p = Coincidencias::puntaje($pal, $clave, ['claves' => [implode(' ', $ap)], 'palabras' => [$ap]]);
            if ($p >= Coincidencias::PARECIDO_MINIMO) {
                $puntos[(string) $a['codigo']] = $p;
                $filas[(string) $a['codigo']] = $a;
            }
        }
        arsort($puntos);
        $cands = [];
        foreach (array_slice($puntos, 0, 5, true) as $cod => $p) {
            $cands[] = self::publico($filas[$cod]) + ['puntaje' => round($p, 2)];
        }
        $primero = $cands[0]['puntaje'] ?? 0.0;
        $cands = array_values(array_filter($cands, static fn ($c) => $c['puntaje'] >= $primero - 0.2));
        $segundo = $cands[1]['puntaje'] ?? 0.0;
        if ($cands !== [] && $primero >= 0.75 && $primero - $segundo >= 0.15) {
            return ['estado' => 'parecido', 'articulo' => $cands[0], 'candidatos' => $cands];
        }
        return ['estado' => $cands === [] ? 'ninguno' : 'dudoso', 'articulo' => null, 'candidatos' => $cands];
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private static function publico(array $a): array
    {
        return ['codigo' => (string) $a['codigo'], 'descripcion' => (string) $a['descripcion'], 'bulto' => (int) ($a['unidades_por_bulto'] ?? 0), 'costo' => (float) ($a['costo'] ?? 0)];
    }
}
