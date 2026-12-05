<?php
declare(strict_types=1);

namespace App\Modules\Conciliacion;

use App\Core\Ia;
use App\Modules\FacturacionMasiva\Coincidencias;
use App\Modules\Importacion\Lector;

/**
 * Lee el extracto del banco (0.81.0, módulo conciliacion_banco).
 * DECISIÓN D-201: Excel, CSV y TXT se leen en el código (sin IA ni créditos): se busca la fila de títulos (fecha + débito/crédito o importe) y se
 * reconocen las columnas por sus nombres habituales en los bancos argentinos; si no se reconocen, el usuario elige las columnas una vez y quedan
 * en la cuenta (`bancos_cuentas.modelo`). Solo el PDF va a la IA (Core\Ia, uso «conciliacion»). En los dos casos el resultado pasa por
 * `normalizar()`, que ordena por fecha y controla el saldo renglón por renglón.
 */
final class LectorExtracto
{
    public const EXTENSIONES = ['xlsx', 'csv', 'txt', 'pdf'];
    private const PDF_MAX = 10 * 1024 * 1024;

    /** @var null|callable para pruebas (el formato de Ia::$transporte) */
    public static $transporte = null;

    /** Los títulos que usan los bancos para cada dato (normalizados con Coincidencias::normalizar). */
    public const TITULOS = [
        'fecha' => ['fecha', 'fecha mov', 'fecha movimiento', 'fecha de movimiento', 'fecha operacion', 'fecha de operacion', 'fecha contable', 'dia'],
        'descripcion' => ['descripcion', 'concepto', 'detalle', 'movimiento', 'leyenda', 'descripcion del movimiento', 'causal', 'operacion', 'leyendas adicionales',
            'leyendas adicionales1', 'leyenda adicional', 'informacion adicional', 'observaciones', 'detalle adicional'],
        'referencia' => ['referencia', 'comprobante', 'nro comprobante', 'numero de comprobante', 'n comprobante', 'nro de comprobante', 'nro operacion', 'numero', 'nro', 'cod operacion'],
        'debito' => ['debito', 'debitos', 'debe', 'egreso', 'egresos', 'retiro', 'importe debito', 'debito en pesos', 'debitos en pesos'],
        'credito' => ['credito', 'creditos', 'haber', 'ingreso', 'ingresos', 'deposito', 'importe credito', 'credito en pesos', 'creditos en pesos'],
        'importe' => ['importe', 'monto', 'importe en pesos', 'importe pesos', 'valor'],
        'saldo' => ['saldo', 'saldo en pesos', 'saldo pesos', 'saldo parcial'],
    ];

    /**
     * Excel, CSV o TXT. Con $modelo (lo que eligió el usuario) usa esas columnas; si no, las reconoce por los títulos.
     * @param array{fila:int,columnas:array<string,int|int[]>}|null $modelo fila de títulos (0 = la primera) y columna de cada dato
     * @return array{ok:bool,movimientos?:array<int,array<string,mixed>>,modelo?:array<string,mixed>,filas?:array<int,string[]>,error?:string}
     *   ok false sin error = no se reconocieron las columnas: «filas» trae el principio del archivo para elegirlas a mano
     */
    public static function planilla(string $archivo, string $nombre, ?array $modelo = null): array
    {
        $l = Lector::leer($archivo, $nombre, false);
        $filas = array_map(static fn ($f) => $f['celdas'], $l['filas']);
        $m = $modelo ?? self::reconocer($filas);
        if ($m === null) {
            return ['ok' => false, 'filas' => array_slice($filas, 0, 25)];
        }
        $c = $m['columnas'];
        $movs = [];
        $saldoAnterior = null;
        foreach (array_slice($filas, (int) $m['fila'] + 1) as $f) {
            $celda = static fn (string $k): string => isset($c[$k]) && !is_array($c[$k]) ? trim((string) ($f[$c[$k]] ?? '')) : '';
            $desc = [];
            foreach ((array) ($c['descripcion'] ?? []) as $i) {
                $t = trim((string) ($f[$i] ?? ''));
                if ($t !== '' && !in_array($t, $desc, true)) {
                    $desc[] = $t;
                }
            }
            $descripcion = implode(' · ', $desc);
            $fecha = self::fecha($celda('fecha'));
            if ($fecha === null) {
                // «Saldo anterior» o «Saldo inicial» sin fecha: da el saldo de partida
                if (preg_match('/saldo (anterior|inicial)/', Coincidencias::normalizar($descripcion . ' ' . implode(' ', $f))) === 1 && self::numero($celda('saldo')) !== null) {
                    $saldoAnterior = self::numero($celda('saldo'));
                }
                continue;
            }
            if (isset($c['importe'])) {
                $imp = self::numero($celda('importe'));
            } else {
                $db = self::numero($celda('debito'));
                $cr = self::numero($celda('credito'));
                $imp = $db === null && $cr === null ? null : round(abs((float) $cr) - abs((float) $db), 2);
            }
            if ($imp === null || abs($imp) < 0.005) {
                if (preg_match('/saldo (anterior|inicial)/', Coincidencias::normalizar($descripcion)) === 1 && self::numero($celda('saldo')) !== null) {
                    $saldoAnterior = self::numero($celda('saldo'));
                }
                continue;
            }
            $movs[] = ['fecha' => $fecha, 'descripcion' => $descripcion, 'referencia' => $celda('referencia'), 'importe' => $imp, 'saldo' => self::numero($celda('saldo'))];
        }
        if ($movs === []) {
            return ['ok' => false, 'filas' => array_slice($filas, 0, 25), 'error' => 'No se encontraron movimientos con fecha e importe con esas columnas.'];
        }
        return ['ok' => true, 'movimientos' => $movs, 'modelo' => $m, 'saldo_inicial' => $saldoAnterior];
    }

    /**
     * La fila de títulos y la columna de cada dato, por los nombres. @param array<int,string[]> $filas
     * @return array{fila:int,columnas:array<string,int|int[]>}|null
     */
    public static function reconocer(array $filas): ?array
    {
        foreach (array_slice($filas, 0, 40, true) as $n => $f) {
            $col = [];
            foreach ($f as $i => $t) {
                $t = Coincidencias::normalizar((string) $t);
                if ($t === '') {
                    continue;
                }
                foreach (self::TITULOS as $dato => $nombres) {
                    if (!in_array($t, $nombres, true)) {
                        continue;
                    }
                    if ($dato === 'descripcion') {
                        $col['descripcion'][] = $i;
                    } elseif (!isset($col[$dato])) {
                        $col[$dato] = $i;
                    }
                    break;
                }
            }
            if (isset($col['fecha']) && (isset($col['importe']) || isset($col['debito']) || isset($col['credito']))) {
                if (isset($col['debito']) || isset($col['credito'])) {
                    unset($col['importe']); // con débito/crédito separados, «importe» suele ser otra cosa
                }
                $col['descripcion'] ??= [];
                return ['fila' => (int) $n, 'columnas' => $col];
            }
        }
        return null;
    }

    /**
     * El PDF, leído con la IA. @return array{movimientos:array<int,array<string,mixed>>,saldo_inicial:?float,saldo_final:?float,banco:string,notas:string[]}
     */
    public static function pdf(string $bytes, string $nombre): array
    {
        if (!Ia::disponible()) {
            throw new \RuntimeException('El PDF se lee con IA y no está activada en esta instalación: bajá el extracto en Excel o CSV desde el home banking, o pedí la IA a O&S.');
        }
        if (strlen($bytes) > self::PDF_MAX) {
            throw new \RuntimeException('El PDF «' . $nombre . '» es muy pesado para leerlo (hasta 10 MB).');
        }
        if (Ia::modo() === 'simulado') {
            $d = self::ejemplo();
        } else {
            $bloques = [
                ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)]],
                ['type' => 'text', 'text' => 'Devolvé solo el JSON pedido, con todos los movimientos del extracto.'],
            ];
            try {
                $texto = self::preguntar($bloques);
            } catch (\RuntimeException $e) {
                if (is_a($e, 'App\Core\IaSinCredito')) {
                    throw $e; // sin lecturas: el texto ya dice qué hacer
                }
                throw new \RuntimeException('No se pudo leer el PDF (' . rtrim(lcfirst($e->getMessage()), '.') . ').');
            }
            $d = Ia::json($texto);
            if ($d === null) {
                throw new \RuntimeException('No se pudo entender la lectura del PDF. Probá de nuevo o bajá el extracto en Excel o CSV.');
            }
        }
        $movs = [];
        foreach ((array) ($d['movimientos'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $fecha = self::fecha((string) ($m['fecha'] ?? ''));
            $imp = round(abs((float) self::numero((string) ($m['credito'] ?? ''))) - abs((float) self::numero((string) ($m['debito'] ?? ''))), 2);
            if ($fecha === null || abs($imp) < 0.005) {
                continue;
            }
            $movs[] = ['fecha' => $fecha, 'descripcion' => trim((string) ($m['descripcion'] ?? '')), 'referencia' => trim((string) ($m['referencia'] ?? '')),
                'importe' => $imp, 'saldo' => self::numero((string) ($m['saldo'] ?? ''))];
        }
        $notas = [];
        foreach ((array) ($d['notas'] ?? []) as $n) {
            if (is_scalar($n) && trim((string) $n) !== '') {
                $notas[] = mb_substr(trim((string) $n), 0, 200);
            }
        }
        return ['movimientos' => $movs, 'saldo_inicial' => self::numero((string) ($d['saldo_inicial'] ?? '')), 'saldo_final' => self::numero((string) ($d['saldo_final'] ?? '')),
            'banco' => mb_substr(trim((string) ($d['banco'] ?? '')), 0, 60), 'notas' => $notas];
    }

    /** Ia::preguntar con el uso «conciliacion» cuando la base del plan «IA incluida» ya lo acepta (medidor de lecturas del master). @param array<int,array<string,mixed>> $bloques */
    private static function preguntar(array $bloques): string
    {
        $r = new \ReflectionMethod(Ia::class, 'preguntar');
        foreach ($r->getParameters() as $p) {
            if ($p->getName() === 'uso') {
                return Ia::preguntar(self::instrucciones(), $bloques, 16000, self::$transporte, uso: 'conciliacion');
            }
        }
        return Ia::preguntar(self::instrucciones(), $bloques, 16000, self::$transporte);
    }

    /**
     * Ordena por fecha (los bancos que listan del más nuevo al más viejo se dan vuelta), calcula saldo inicial y final y controla el saldo de cada renglón.
     * @param array<int,array<string,mixed>> $movs
     * @return array{movimientos:array<int,array<string,mixed>>,desde:?string,hasta:?string,saldo_inicial:?float,saldo_final:?float,saldo_ok:?bool,notas:string[]}
     */
    public static function normalizar(array $movs, ?float $saldoInicial = null, ?float $saldoFinal = null): array
    {
        $notas = [];
        if ($movs === []) {
            return ['movimientos' => [], 'desde' => null, 'hasta' => null, 'saldo_inicial' => $saldoInicial, 'saldo_final' => $saldoFinal, 'saldo_ok' => null, 'notas' => ['El extracto no tiene movimientos.']];
        }
        $primera = (string) $movs[0]['fecha'];
        $ultima = (string) $movs[count($movs) - 1]['fecha'];
        if ($primera > $ultima) {
            $movs = array_reverse($movs);
        } elseif ($primera === $ultima && count($movs) > 1 && $movs[0]['saldo'] !== null && $movs[1]['saldo'] !== null
            && abs((float) $movs[0]['saldo'] + (float) $movs[1]['importe'] - (float) $movs[1]['saldo']) > 0.009
            && abs((float) $movs[1]['saldo'] + (float) $movs[0]['importe'] - (float) $movs[0]['saldo']) < 0.01) {
            $movs = array_reverse($movs); // todo el mismo día: el saldo dice el orden
        }
        $conSaldo = array_values(array_filter($movs, static fn ($m) => $m['saldo'] !== null));
        $ok = null;
        if (count($conSaldo) === count($movs)) {
            $saldoInicial ??= round((float) $movs[0]['saldo'] - (float) $movs[0]['importe'], 2);
            $corrido = $saldoInicial;
            $ok = true;
            foreach ($movs as $i => $m) {
                $corrido = round($corrido + (float) $m['importe'], 2);
                if (abs($corrido - (float) $m['saldo']) > 0.009) {
                    $notas[] = 'El saldo no cierra en el renglón ' . ($i + 1) . ' (' . date('d/m/Y', (int) strtotime((string) $m['fecha'])) . ', ' . mb_substr((string) $m['descripcion'], 0, 40)
                        . '): falta o sobra un movimiento antes de ese renglón.';
                    $ok = false;
                    $corrido = (float) $m['saldo'];
                }
                if (count($notas) >= 5) {
                    break;
                }
            }
            $saldoFinal ??= (float) $movs[count($movs) - 1]['saldo'];
        } elseif ($saldoInicial !== null && $saldoFinal !== null) {
            $suma = round($saldoInicial + array_sum(array_map(static fn ($m) => (float) $m['importe'], $movs)), 2);
            $ok = abs($suma - $saldoFinal) < 0.01;
            if (!$ok) {
                $notas[] = 'Saldo inicial + movimientos = ' . number_format($suma, 2, ',', '.') . ', pero el extracto dice ' . number_format($saldoFinal, 2, ',', '.') . ': falta o sobra algún movimiento.';
            }
        }
        foreach ($movs as &$m) {
            $m['descripcion'] = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $m['descripcion'])), 0, 200);
            $m['referencia'] = mb_substr(trim((string) $m['referencia']), 0, 40);
        }
        unset($m);
        return ['movimientos' => array_values($movs), 'desde' => (string) $movs[0]['fecha'], 'hasta' => (string) $movs[count($movs) - 1]['fecha'],
            'saldo_inicial' => $saldoInicial, 'saldo_final' => $saldoFinal, 'saldo_ok' => $ok, 'notas' => $notas];
    }

    /** dd/mm/aaaa, dd/mm/aa, dd-mm-aaaa, aaaa-mm-dd (con o sin hora) → aaaa-mm-dd. */
    public static function fecha(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m) === 1) {
            [$a, $me, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})(\D|$)/', $v, $m) === 1) {
            [$d, $me, $a] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $a = $a < 100 ? 2000 + $a : $a;
        } else {
            return null;
        }
        return checkdate($me, $d, $a) && $a > 1990 && $a < 2100 ? sprintf('%04d-%02d-%02d', $a, $me, $d) : null;
    }

    /** «1.234,56», «-1.234,56», «(1.234,56)», «$ 1234.56», «1234,5-» → float. */
    public static function numero(string $v): ?float
    {
        $s = trim(str_replace(["\u{a0}", ' ', '$', 'ARS', 'U$S'], '', $v));
        if ($s === '' || $s === '-') {
            return null;
        }
        $neg = false;
        if (preg_match('/^\((.*)\)$/', $s, $m) === 1) {
            [$s, $neg] = [$m[1], true];
        }
        if (str_ends_with($s, '-')) {
            [$s, $neg] = [substr($s, 0, -1), true];
        }
        if (str_starts_with($s, '-')) {
            [$s, $neg] = [substr($s, 1), !$neg];
        }
        $s = ltrim($s, '+');
        if (preg_match('/^[\d.,]+$/', $s) !== 1) {
            return null;
        }
        $coma = strrpos($s, ',');
        $punto = strrpos($s, '.');
        if ($coma !== false && $punto !== false) {
            $s = $coma > $punto ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
        } elseif ($coma !== false) {
            $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        } elseif ($punto !== false && (substr_count($s, '.') > 1 || preg_match('/^\d{1,3}\.\d{3}$/', $s) === 1)) {
            $s = str_replace('.', '', $s); // 1.234 = mil doscientos treinta y cuatro
        }
        if (!is_numeric($s)) {
            return null;
        }
        return round(($neg ? -1 : 1) * (float) $s, 2);
    }

    private static function instrucciones(): string
    {
        return <<<'TXT'
Sos un asistente contable de un comercio argentino. Te pasan el PDF del extracto (resumen) de una cuenta bancaria. Hay que conciliarlo con el sistema.
Devolvé SOLO un JSON, sin texto alrededor, con esta forma:
{"banco":"Banco Galicia","cuenta":"CC $ 1234-5 001-2","desde":"2026-11-01","hasta":"2026-11-30","saldo_inicial":150000.00,"saldo_final":98765.43,
 "movimientos":[{"fecha":"2026-11-03","descripcion":"TRANSFERENCIA RECIBIDA DE PEREZ JUAN CUIT 20123456786","referencia":"123456","debito":0,"credito":25000.00,"saldo":175000.00}],
 "notas":[]}

Reglas:
- movimientos: TODOS los renglones del extracto, de todas las páginas, en el orden en que aparecen. No incluyas renglones de «saldo anterior», «saldo al», subtotales ni totales.
- fecha en formato AAAA-MM-DD (la del movimiento, no la fecha valor). descripcion: el texto completo del renglón, con las leyendas adicionales (nombre, CUIT, CBU) si las hay.
- debito: lo que sale de la cuenta (número positivo); credito: lo que entra (número positivo). Uno de los dos en 0. Números con punto decimal y sin separador de miles.
- saldo: el saldo que muestra ese renglón, o null si el extracto no lo muestra en cada renglón.
- saldo_inicial y saldo_final: los del período (null si no figuran).
- notas: lo que no se lea bien o parezca cortado, en pocas palabras. No inventes renglones ni importes.
TXT;
    }

    /** El ejemplo del modo simulado (para pruebas y para mostrar la pantalla sin internet). @return array<string,mixed> */
    public static function ejemplo(): array
    {
        $d = static fn (int $n): string => date('Y-m-d', strtotime("-{$n} days"));
        return [
            'banco' => 'BANCO DE EJEMPLO', 'saldo_inicial' => 100000.00, 'saldo_final' => 172539.50,
            'movimientos' => [
                ['fecha' => $d(6), 'descripcion' => 'TRANSFERENCIA RECIBIDA CUIT 30712345671 EJEMPLO CONCILIACION SA', 'referencia' => '000111', 'debito' => 0, 'credito' => 12100.00, 'saldo' => 112100.00],
                ['fecha' => $d(5), 'descripcion' => 'TRANSF. INMEDIATA RECIBIDA DE GOMEZ MARIA', 'referencia' => '000112', 'debito' => 0, 'credito' => 66000.00, 'saldo' => 178100.00],
                ['fecha' => $d(4), 'descripcion' => 'COMISION MANTENIMIENTO CUENTA', 'referencia' => '', 'debito' => 5000.00, 'credito' => 0, 'saldo' => 173100.00],
                ['fecha' => $d(4), 'descripcion' => 'IVA TASA GENERAL', 'referencia' => '', 'debito' => 1050.00, 'credito' => 0, 'saldo' => 172050.00],
                ['fecha' => $d(3), 'descripcion' => 'IMP. LEY 25.413 DEB 0,6%', 'referencia' => '', 'debito' => 36.30, 'credito' => 0, 'saldo' => 172013.70],
                ['fecha' => $d(2), 'descripcion' => 'TRANSFERENCIA RECIBIDA DE DESCONOCIDO SRL', 'referencia' => '000113', 'debito' => 0, 'credito' => 525.80, 'saldo' => 172539.50],
            ],
            'notas' => [],
        ];
    }
}
