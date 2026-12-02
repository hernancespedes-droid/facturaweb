<?php
declare(strict_types=1);

namespace App\Modules\FacturacionMasiva;

use App\Core\Db;
use PDO;

/**
 * Reconoce al cliente por el nombre como lo escribe la planilla («Nuevo chacho», «RECOPILTAE», «procesadora avellaneda»…).
 *
 * DECISIÓN D-161 (Claude, aprobada por Hernán el 02/12/2026): cómo se reconoce.
 *  1. Un nombre que ya se eligió antes en la grilla de revisión (prefacturas_alias) → ese cliente («recordado»).
 *  2. Razón social o nombre de fantasía igual, sin importar mayúsculas, acentos, signos ni «SA», «SRL», «SAS»… → ese cliente («igual»).
 *  3. Si no, se busca el parecido por palabras: si hay uno claramente mejor que los demás queda propuesto, marcado «parecido: revisalo»;
 *     si hay varios parecidos no se elige ninguno y se muestran para elegir con un clic. Nunca se usa un cliente desactivado.
 * El usuario termina de arreglar todo en la grilla antes de que se armen las pre-facturas (buscador + lupa en cada fila).
 */
final class Coincidencias
{
    private const SUFIJOS = ['sa', 'srl', 'sas', 'sh', 'saic', 'saci', 'sacif', 'scs', 'sca', 'sau', 'ltda', 'cia', 'y', 'de', 'del', 'la', 'el', 'los', 'las'];
    public const PARECIDO_MINIMO = 0.55;

    private PDO $pdo;
    /** @var array<int,array{codigo:int,razon_social:string,nombre_fantasia:string,emailfc:string,claves:string[],palabras:string[][]}>|null */
    private ?array $clientes = null;

    public function __construct()
    {
        $this->pdo = Db::pdo();
    }

    /** Minúsculas, sin acentos ni signos, espacios simples. */
    public static function normalizar(string $t): string
    {
        $t = mb_strtolower(trim($t));
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ò' => 'o', '&' => ' y ']);
        $t = preg_replace('/[^a-z0-9]+/', ' ', $t) ?? '';
        return mb_substr(trim(preg_replace('/\s+/', ' ', $t) ?? ''), 0, 150);
    }

    /** Las palabras que cuentan (sin «sa», «srl», «de»…; «s a» y «s r l» sueltas también se van). @return string[] */
    public static function palabras(string $t): array
    {
        $n = self::normalizar($t);
        $n = preg_replace('/\b(s a|s r l|s a s|s h|s a u)\b/', ' ', $n) ?? $n;
        return array_values(array_filter(explode(' ', $n), static fn ($p) => $p !== '' && !in_array($p, self::SUFIJOS, true)));
    }

    /**
     * Para cada texto: estado (recordado | igual | parecido | dudoso | ninguno), el cliente propuesto y los candidatos (los más parecidos).
     * @param string[] $textos
     * @return array<string,array{estado:string,cliente:?array<string,mixed>,candidatos:array<int,array<string,mixed>>}> por texto
     */
    public function reconocer(array $textos): array
    {
        $alias = [];
        $norm = array_values(array_unique(array_filter(array_map([self::class, 'normalizar'], $textos))));
        if ($norm !== []) {
            $st = $this->pdo->prepare('SELECT a.texto, a.cliente FROM prefacturas_alias a JOIN clientes c ON c.codigo = a.cliente AND c.activo = 1
                WHERE a.texto IN (' . implode(',', array_fill(0, count($norm), '?')) . ')');
            $st->execute($norm);
            foreach ($st->fetchAll() as $a) {
                $alias[(string) $a['texto']] = (int) $a['cliente'];
            }
        }
        $clientes = $this->clientes();
        $out = [];
        foreach ($textos as $t) {
            $n = self::normalizar($t);
            if (isset($out[$t])) {
                continue;
            }
            if ($n === '') {
                $out[$t] = ['estado' => 'ninguno', 'cliente' => null, 'candidatos' => []];
                continue;
            }
            if (isset($alias[$n], $clientes[$alias[$n]])) {
                $out[$t] = ['estado' => 'recordado', 'cliente' => self::publico($clientes[$alias[$n]]), 'candidatos' => []];
                continue;
            }
            $pal = self::palabras($t);
            $clave = implode(' ', $pal);
            $iguales = array_values(array_filter($clientes, static fn ($c) => in_array($n, $c['claves'], true) || ($clave !== '' && in_array($clave, $c['claves'], true))));
            if (count($iguales) === 1) {
                $out[$t] = ['estado' => 'igual', 'cliente' => self::publico($iguales[0]), 'candidatos' => []];
                continue;
            }
            $puntos = [];
            $codIguales = array_column($iguales, 'codigo');
            foreach ($clientes as $cod => $c) {
                // varios con el mismo nombre: esos son los candidatos (el usuario elige)
                $p = $codIguales !== [] ? (in_array($cod, $codIguales, true) ? 1.0 : 0.0) : self::puntaje($pal, $clave, $c);
                if ($p >= self::PARECIDO_MINIMO) {
                    $puntos[$cod] = $p;
                }
            }
            arsort($puntos);
            $cands = [];
            foreach (array_slice($puntos, 0, 5, true) as $cod => $p) {
                $cands[] = self::publico($clientes[$cod]) + ['puntaje' => round($p, 2)];
            }
            $primero = $cands[0]['puntaje'] ?? 0.0;
            $cands = array_values(array_filter($cands, static fn ($c) => $c['puntaje'] >= $primero - 0.2)); // solo los que compiten con el mejor
            $segundo = $cands[1]['puntaje'] ?? 0.0;
            if ($codIguales === [] && $cands !== [] && $primero >= 0.75 && $primero - $segundo >= 0.15) {
                $out[$t] = ['estado' => 'parecido', 'cliente' => $cands[0], 'candidatos' => $cands];
            } else {
                $out[$t] = ['estado' => $cands === [] ? 'ninguno' : 'dudoso', 'cliente' => null, 'candidatos' => $cands];
            }
        }
        return $out;
    }

    /**
     * Qué tan parecido es el texto a un cliente (0 a 1): la mejor entre razón social y fantasía, mezclando palabras en común (con tolerancia a un
     * error de tipeo o a la palabra empezada) y el parecido de todo el texto. @param string[] $pal
     * @param array{claves:string[],palabras:string[][]} $c
     */
    private static function puntaje(array $pal, string $clave, array $c): float
    {
        if ($pal === []) {
            return 0.0;
        }
        $mejor = 0.0;
        foreach ($c['palabras'] as $i => $cpal) {
            if ($cpal === []) {
                continue;
            }
            $comunes = 0.0;
            foreach ($pal as $p) {
                $m = 0.0;
                foreach ($cpal as $q) {
                    if ($p === $q) {
                        $m = 1.0;
                        break;
                    }
                    $corta = min(strlen($p), strlen($q));
                    if ($corta >= 4 && (str_starts_with($q, $p) || str_starts_with($p, $q))) {
                        $m = max($m, 0.85);
                    } elseif ($corta >= 5 && levenshtein($p, $q) <= 1 + intdiv($corta, 8)) {
                        $m = max($m, 0.8);
                    }
                }
                $comunes += $m;
            }
            // palabras del texto que están en el cliente y del cliente que están en el texto (que el cliente no tenga muchas palabras de más)
            $cubre = $comunes / count($pal);
            $exceso = $comunes / max(count($pal), count($cpal));
            similar_text($clave, implode(' ', $cpal), $pct);
            $mejor = max($mejor, 0.55 * $cubre + 0.25 * $exceso + 0.20 * ($pct / 100));
        }
        return $mejor;
    }

    /** @return array<int,array<string,mixed>> los clientes activos con sus claves de comparación (una sola vez por pedido) */
    private function clientes(): array
    {
        if ($this->clientes !== null) {
            return $this->clientes;
        }
        $this->clientes = [];
        foreach ($this->pdo->query('SELECT codigo, razon_social, nombre_fantasia, emailfc, cuit FROM clientes WHERE activo = 1') as $c) {
            $nombres = array_values(array_filter([(string) $c['razon_social'], (string) $c['nombre_fantasia']], static fn ($x) => trim($x) !== ''));
            $claves = [];
            $palabras = [];
            foreach ($nombres as $nom) {
                $claves[] = self::normalizar($nom);
                $p = self::palabras($nom);
                $claves[] = implode(' ', $p);
                $palabras[] = $p;
            }
            $this->clientes[(int) $c['codigo']] = ['codigo' => (int) $c['codigo'], 'razon_social' => (string) $c['razon_social'], 'nombre_fantasia' => (string) $c['nombre_fantasia'],
                'emailfc' => (string) $c['emailfc'], 'cuit' => $c['cuit'], 'claves' => array_values(array_unique(array_filter($claves))), 'palabras' => $palabras];
        }
        return $this->clientes;
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private static function publico(array $c): array
    {
        return ['codigo' => (int) $c['codigo'], 'razon_social' => (string) $c['razon_social'], 'nombre_fantasia' => (string) ($c['nombre_fantasia'] ?? ''),
            'email' => (string) ($c['emailfc'] ?? ''), 'cuit' => $c['cuit'] !== null && (string) $c['cuit'] !== '' ? cuit_texto($c['cuit']) : ''];
    }

    /** Recuerda «este texto es este cliente» para la próxima planilla (solo si el texto no es ya la razón social o el código). */
    public function recordar(string $texto, int $cliente, int $usuarioId): void
    {
        $n = self::normalizar($texto);
        if ($n === '' || $cliente <= 0 || ctype_digit(str_replace(' ', '', $n))) {
            return;
        }
        $this->pdo->prepare('INSERT INTO prefacturas_alias (texto, texto_original, cliente, usos, actualizado_en, usuario_id) VALUES (?, ?, ?, 1, NOW(), ?)
            ON DUPLICATE KEY UPDATE cliente = VALUES(cliente), texto_original = VALUES(texto_original), usos = usos + 1, actualizado_en = NOW(), usuario_id = VALUES(usuario_id)')
            ->execute([$n, mb_substr(trim($texto), 0, 150), $cliente, $usuarioId > 0 ? $usuarioId : null]);
    }
}
