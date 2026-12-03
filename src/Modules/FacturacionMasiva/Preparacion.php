<?php
declare(strict_types=1);

namespace App\Modules\FacturacionMasiva;

use App\Core\Db;
use App\Core\Valida;
use App\Modules\Importacion\Lector;

/**
 * «Pegar lista de clientes»: la planilla propia del cliente (nombre de la empresa en una columna, importe del mes en otra, títulos donde sea) pegada desde
 * el Excel o subida. Se adivinan las columnas, se reconoce cada cliente por el nombre (Coincidencias) y se muestra una grilla para terminar de arreglar
 * todo; recién al confirmar se arman las pre-facturas (con la misma lectura de la planilla de siempre: Planilla + PreFacturasService::cargarPlanilla).
 *
 * DECISIÓN D-162 (Claude, aprobada por Hernán el 02/12/2026): una pre-factura por fila con un solo renglón: el artículo elegido para todas (se recuerda para la próxima),
 * cantidad 1 y el importe de la fila (final con IVA, o neto si se elige así). El mail sale de la ficha del cliente. Las filas sin importe, con importe en
 * cero o que dicen «total» quedan sin tildar; las filas cuyo importe no es un número se toman como títulos y no se muestran.
 */
final class Preparacion
{
    public const MAX_FILAS = 2000;
    private const PREFERENCIAS = 'interno.masiva_preparar';

    /** Lo pegado desde el Excel (columnas separadas por tabulador) o un CSV. @return array<int,array{n:int,celdas:string[]}> */
    public static function desdeTexto(string $texto): array
    {
        if (trim($texto) === '') {
            throw new \RuntimeException('Pegá las filas copiadas del Excel (por ejemplo, la columna de las empresas y la del importe).');
        }
        [$filas] = Lector::delimitado($texto);
        return self::limpiar($filas);
    }

    /** @return array<int,array{n:int,celdas:string[]}> */
    public static function desdeArchivo(string $archivo, string $nombre): array
    {
        $l = Lector::leer($archivo, $nombre, false);
        return self::limpiar(array_column($l['filas'], 'celdas', 'n'));
    }

    /** @param array<int,array<int,string>> $filas @return array<int,array{n:int,celdas:string[]}> */
    private static function limpiar(array $filas): array
    {
        $out = [];
        foreach ($filas as $n => $celdas) {
            $celdas = array_map(static fn ($c) => trim(str_replace("\u{00A0}", ' ', (string) $c)), $celdas);
            if (implode('', $celdas) === '') {
                continue;
            }
            $out[] = ['n' => (int) $n, 'celdas' => $celdas];
            if (count($out) > self::MAX_FILAS) {
                throw new \RuntimeException('Son más de ' . self::MAX_FILAS . ' filas: partilo en varias veces.');
            }
        }
        if ($out === []) {
            throw new \RuntimeException('No hay filas con datos.');
        }
        $ancho = max(array_map(static fn ($f) => count($f['celdas']), $out));
        foreach ($out as &$f) {
            $f['celdas'] = array_pad($f['celdas'], $ancho, '');
        }
        unset($f);
        return $out;
    }

    /** Importe de una celda («$ 324.597,70», «1.620,94», «1620.94»), o null si no es un número. */
    public static function importe(string $v): ?float
    {
        $v = trim(str_replace(["\u{00A0}", '$', 'ARS', ' '], '', $v));
        if ($v === '' || $v === '-') {
            return null;
        }
        $neg = str_starts_with($v, '(') && str_ends_with($v, ')');
        $x = Valida::decimal(trim($v, '()'));
        return $x === null ? null : ($neg ? -$x : $x);
    }

    /**
     * Columna del nombre (la que más textos tiene) y del importe (la que más números tiene; si hay varias, la de más a la derecha: el último mes).
     * @param array<int,array{n:int,celdas:string[]}> $filas @return array{cliente:int,importe:?int,ancho:int}
     */
    public static function adivinar(array $filas): array
    {
        $ancho = count($filas[0]['celdas']);
        $textos = array_fill(0, $ancho, 0);
        $numeros = array_fill(0, $ancho, 0);
        foreach ($filas as $f) {
            foreach ($f['celdas'] as $i => $c) {
                if ($c === '') {
                    continue;
                }
                if (self::importe($c) !== null) {
                    $numeros[$i]++;
                } elseif (preg_match('/\p{L}/u', $c) === 1) {
                    $textos[$i]++;
                }
            }
        }
        $cliente = (int) array_search(max($textos), $textos, true);
        $numeros[$cliente] = 0;
        $max = max($numeros);
        $importe = null;
        if ($max > 0) {
            for ($i = $ancho - 1; $i >= 0; $i--) {
                if ($numeros[$i] >= $max * 0.5) {
                    $importe = $i;
                    break;
                }
            }
        }
        return ['cliente' => $cliente, 'importe' => $importe, 'ancho' => $ancho];
    }

    /**
     * Las filas para la grilla: nombre, importe y (si se eligió esa columna) el concepto propio de cada una. Se saltean las que no tienen nombre y las de títulos
     * (importe que no es un número).
     * @param array<int,array{n:int,celdas:string[]}> $filas @return array<int,array{n:int,texto:string,importe:?float,incluir:bool,concepto:string}>
     */
    public static function filas(array $filas, int $colCliente, ?int $colImporte, ?int $colConcepto = null): array
    {
        $out = [];
        foreach ($filas as $f) {
            $texto = trim((string) ($f['celdas'][$colCliente] ?? ''));
            if ($texto === '' || self::importe($texto) !== null) {
                continue;
            }
            $celda = $colImporte !== null ? (string) ($f['celdas'][$colImporte] ?? '') : '';
            $imp = self::importe($celda);
            if ($celda !== '' && $imp === null) {
                continue; // fila de títulos («Empresa» / «diciembre»)
            }
            $norm = Coincidencias::normalizar($texto);
            if ($imp === null && in_array($norm, ['empresa', 'empresas', 'cliente', 'clientes', 'razon social', 'nombre'], true)) {
                continue;
            }
            $total = preg_match('/^(sub ?)?total(es)?\b/', $norm) === 1;
            $concepto = $colConcepto !== null && $colConcepto !== $colCliente ? mb_substr(trim((string) ($f['celdas'][$colConcepto] ?? '')), 0, 255) : '';
            $out[] = ['n' => $f['n'], 'texto' => mb_substr($texto, 0, 150), 'importe' => $imp, 'incluir' => !$total && $imp !== null && $imp > 0.004, 'concepto' => $concepto];
        }
        return $out;
    }

    /** ¿Hay alguna fila tildada sin concepto propio? (entonces hace falta el artículo o la descripción general) @param array<int,array<string,mixed>> $filas */
    private static function algunaSinConcepto(array $filas): bool
    {
        foreach ($filas as $f) {
            if (($f['incluir'] ?? false) && trim((string) ($f['concepto'] ?? '')) === '') {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ preferencias (lo elegido la última vez)

    /** @return array{articulo:string,descripcion:string,texto:string,precio:string,cobro:string} */
    public static function preferencias(): array
    {
        $v = Db::pdo()->prepare('SELECT valor FROM configuracion WHERE clave = ?');
        $v->execute([self::PREFERENCIAS]);
        $d = json_decode((string) $v->fetchColumn(), true);
        $d = is_array($d) ? $d : [];
        return ['articulo' => (string) ($d['articulo'] ?? ''), 'descripcion' => (string) ($d['descripcion'] ?? ''), 'texto' => (string) ($d['texto'] ?? ''),
            'precio' => ($d['precio'] ?? '') === 'neto' ? 'neto' : 'final', 'cobro' => (string) ($d['cobro'] ?? 'CC')];
    }

    /** @param array<string,string> $p */
    private static function guardarPreferencias(array $p): void
    {
        $json = (string) json_encode(array_map(static fn ($x) => mb_substr((string) $x, 0, 60), array_intersect_key($p, array_flip(['articulo', 'descripcion', 'texto', 'precio', 'cobro']))), JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 255) {
            return;
        }
        Db::pdo()->prepare("INSERT INTO configuracion (clave, valor, tipo, descripcion) VALUES (?, ?, 'texto', 'Facturación masiva: lo elegido la última vez al pegar la lista (uso interno)')
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)")->execute([self::PREFERENCIAS, $json]);
    }

    // ------------------------------------------------------------------ confirmar

    /**
     * Valida la grilla y arma las pre-facturas. $filas: las de la grilla con lo elegido (texto, cliente, importe, incluir y, opcional, el concepto de la fila:
     * va como descripción del renglón en lugar de la general).
     * @param array<int,array{texto:string,cliente:string,importe:string,incluir:bool,concepto?:string}> $filas
     * @param array<string,string> $op articulo, descripcion, texto, precio (final|neto), fecha, cobro, sucursal, recordar
     * @param array{credito:bool,stock:bool} $permisos
     * @return array{ok:bool,errores:array<string,string>,filas_error:array<int,string>,resultado:?array}
     */
    public function confirmar(array $filas, array $op, string $nombre, int $usuarioId, array $permisos): array
    {
        $err = [];
        $errFila = [];
        $art = trim((string) ($op['articulo'] ?? ''));
        $desc = trim((string) ($op['descripcion'] ?? ''));
        if ($art !== '') {
            $h = \App\Modules\Articulos\BuscadorArticulos::buscar($art, true);
            if (count($h) !== 1) {
                $err['articulo'] = 'Elegí el artículo de la lista (el código «' . $art . '» ' . ($h === [] ? 'no existe' : 'coincide con varios') . ').';
            } else {
                $art = (string) $h[0]['codigo'];
            }
        } elseif ($desc === '' && self::algunaSinConcepto($filas)) {
            $err['articulo'] = 'Elegí el artículo que se factura (o escribí la descripción).';
        }
        if (mb_strlen($desc) > 255) {
            $err['descripcion'] = 'La descripción admite hasta 255 letras.';
        }
        $fecha = trim((string) ($op['fecha'] ?? ''));
        if ($fecha !== '' && Valida::fecha($fecha) === null) {
            $err['fecha'] = 'La fecha no es válida (dd/mm/aaaa).';
        }
        $cobro = (new Planilla())->cobro((string) ($op['cobro'] ?? 'CC'));
        if ($cobro === null) {
            $err['cobro'] = 'Elegí cómo se cobra.';
        }
        $elegidas = [];
        $st = Db::pdo()->prepare('SELECT codigo FROM clientes WHERE codigo = ? AND activo = 1');
        foreach ($filas as $i => $f) {
            if (!$f['incluir']) {
                continue;
            }
            $cli = (int) $f['cliente'];
            $st->execute([$cli]);
            $imp = self::importe((string) $f['importe']);
            if ($cli <= 0 || $st->fetchColumn() === false) {
                $errFila[$i] = 'Elegí el cliente.';
            } elseif ($imp === null || $imp <= 0.004) {
                $errFila[$i] = 'El importe tiene que ser mayor que cero.';
            } elseif (mb_strlen(trim((string) ($f['concepto'] ?? ''))) > 255) {
                $errFila[$i] = 'El concepto admite hasta 255 letras.';
            } else {
                $elegidas[$i] = ['texto' => $f['texto'], 'cliente' => $cli, 'importe' => round($imp, 2), 'concepto' => trim((string) ($f['concepto'] ?? ''))];
            }
        }
        if ($elegidas === [] && $errFila === []) {
            $err['filas'] = 'Tildá al menos una fila para facturar.';
        }
        if ($err !== [] || $errFila !== []) {
            return ['ok' => false, 'errores' => $err, 'filas_error' => $errFila, 'resultado' => null];
        }
        $precio = ($op['precio'] ?? '') === 'neto' ? 'Precio neto' : 'Precio';
        $hoja = ['titulos' => ['Referencia', 'Cliente', 'Artículo', 'Descripción', 'Texto adicional', 'Cantidad', $precio, 'Fecha'], 'filas' => []];
        $n = 1;
        foreach ($elegidas as $i => $e) {
            $hoja['filas'][] = ['n' => ++$n, 'celdas' => [mb_substr($e['texto'], 0, 40) . ' · ' . ($i + 1), (string) $e['cliente'], $art, $e['concepto'] !== '' ? $e['concepto'] : $desc, trim((string) ($op['texto'] ?? '')),
                '1', number_format($e['importe'], 2, ',', ''), $fecha]];
        }
        $r = (new PreFacturasService())->cargarPlanilla($hoja, $nombre, ['cobro' => $cobro, 'sucursal' => (string) ($op['sucursal'] ?? '')], $usuarioId, $permisos);
        if (($op['recordar'] ?? '') === '1') {
            $co = new Coincidencias();
            foreach ($elegidas as $e) {
                $co->recordar($e['texto'], $e['cliente'], $usuarioId);
            }
        }
        self::guardarPreferencias(['articulo' => $art, 'descripcion' => $desc, 'texto' => (string) ($op['texto'] ?? ''), 'precio' => (string) ($op['precio'] ?? 'final'), 'cobro' => (string) $cobro]);
        return ['ok' => true, 'errores' => [], 'filas_error' => [], 'resultado' => $r];
    }
}
