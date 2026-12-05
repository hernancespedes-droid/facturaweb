<?php
declare(strict_types=1);

namespace App\Modules\Ia;

use App\Core\Db;
use App\Core\IaSinCredito;
use PDO;

/**
 * Medidor de la IA incluida (0.80.0, D-194…D-196), del lado del master: saldo de lecturas por instalación, reserva antes de llamar a Anthropic,
 * cierre con los tokens y el costo en dólares, y devolución si la llamada falló.
 *
 * Saldo = cupo mensual (se renueva cada mes, no se acumula) + paquetes extra (no vencen). Se gasta primero el cupo (D-196).
 * Sin fila en ia_saldos (o inactiva) la instalación no tiene IA incluida. La principal ('') no tiene tope: solo se anota.
 */
final class MedidorIa
{
    /** Dólares por millón de tokens (entrada, salida) de la lista de Anthropic (12/2026). Un modelo que no está acá se cuenta como Sonnet. */
    public const PRECIOS = [
        'claude-sonnet-5-5' => [2.0, 10.0],
        'claude-sonnet-5' => [2.0, 10.0],
        'claude-opus-5-5' => [4.0, 20.0],
        'claude-haiku-5-5' => [0.10, 0.50],
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    public static function costo(string $modelo, int $entrada, int $salida): float
    {
        [$pe, $ps] = self::PRECIOS[$modelo] ?? self::PRECIOS['claude-sonnet-5-5'];
        return round(($entrada * $pe + $salida * $ps) / 1_000_000, 5);
    }

    public static function mesActual(): string
    {
        return date('Y-m');
    }

    /** Anota un consumo sin tope (la principal, o un cliente con clave propia). Nunca corta: si falla la base, sigue. */
    public static function anotarLibre(string $instancia, int $lecturas, string $uso, string $usuario, int $entrada, int $salida, string $modelo): void
    {
        try {
            Db::pdo()->prepare('INSERT INTO ia_consumos (instancia, uso, usuario, lecturas, tokens_entrada, tokens_salida, costo_usd, modelo, estado, creado_en)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'O\', NOW())')
                ->execute([$instancia, mb_substr($uso, 0, 40), mb_substr($usuario, 0, 60), $lecturas, $entrada, $salida, self::costo($modelo, $entrada, $salida), mb_substr($modelo, 0, 60)]);
        } catch (\Throwable) {
            // sin la tabla todavía (base sin migrar): no frena la lectura
        }
    }

    /**
     * Saldo de una instalación (con el mes ya renovado si cambió). null = no tiene IA incluida.
     * @return array{instancia:string,activo:bool,cupo_mensual:int,usado_mes:int,cupo_libre:int,extra:int,disponibles:int,tope_diario:int,hoy:int,mes:string}|null
     */
    public function saldo(string $instancia): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ia_saldos WHERE instancia = ?');
        $st->execute([$instancia]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
        return $f === false ? null : $this->armarSaldo($f);
    }

    /** @param array<string,mixed> $f */
    private function armarSaldo(array $f): array
    {
        $mes = self::mesActual();
        $usado = (string) $f['mes'] === $mes ? (int) $f['usado_mes'] : 0;
        $libre = max(0, (int) $f['cupo_mensual'] - $usado);
        $hoy = $this->pdo->prepare("SELECT COALESCE(SUM(lecturas), 0) FROM ia_consumos WHERE instancia = ? AND estado <> 'E' AND creado_en >= CURDATE()");
        $hoy->execute([(string) $f['instancia']]);
        return ['instancia' => (string) $f['instancia'], 'activo' => (bool) $f['activo'], 'cupo_mensual' => (int) $f['cupo_mensual'], 'usado_mes' => $usado,
            'cupo_libre' => $libre, 'extra' => (int) $f['extra'], 'disponibles' => (bool) $f['activo'] ? $libre + (int) $f['extra'] : 0,
            'tope_diario' => (int) $f['tope_diario'], 'hoy' => (int) $hoy->fetchColumn(), 'mes' => $mes];
    }

    /**
     * Reserva las lecturas de un pedido antes de llamar a la IA (con la fila del saldo bloqueada: dos pedidos a la vez no gastan el mismo saldo).
     * @throws IaSinCredito sin IA, sin saldo o pasado el tope del día
     * @return int id del consumo (para cerrar() o devolver())
     */
    public function reservar(string $instancia, int $lecturas, string $uso, string $usuario): int
    {
        $lecturas = max(1, $lecturas);
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM ia_saldos WHERE instancia = ? FOR UPDATE');
            $st->execute([$instancia]);
            $f = $st->fetch(PDO::FETCH_ASSOC);
            if ($f === false || !(bool) $f['activo']) {
                throw new IaSinCredito('Esta instalación no tiene la IA habilitada. Pedila a O&S.');
            }
            $s = $this->armarSaldo($f);
            if ($s['tope_diario'] > 0 && $s['hoy'] + $lecturas > $s['tope_diario']) {
                throw new IaSinCredito('Llegaste al tope de ' . $s['tope_diario'] . ' lecturas de IA por día. Probá mañana o pedile a O&S que lo suba.');
            }
            if ($s['disponibles'] < $lecturas) {
                throw new IaSinCredito('Te quedan ' . $s['disponibles'] . ' lecturas de IA y esto necesita ' . $lecturas . '. Pedile a O&S un paquete de lecturas.');
            }
            $deCupo = min($lecturas, $s['cupo_libre']);
            $deExtra = $lecturas - $deCupo;
            $this->pdo->prepare('UPDATE ia_saldos SET mes = ?, usado_mes = ?, extra = extra - ?, actualizado_en = NOW() WHERE instancia = ?')
                ->execute([$s['mes'], $s['usado_mes'] + $deCupo, $deExtra, $instancia]);
            $this->pdo->prepare('INSERT INTO ia_consumos (instancia, uso, usuario, lecturas, de_cupo, de_extra, mes_cupo, estado, creado_en)
                VALUES (?, ?, ?, ?, ?, ?, ?, \'P\', NOW())')
                ->execute([$instancia, mb_substr($uso, 0, 40), mb_substr($usuario, 0, 60), $lecturas, $deCupo, $deExtra, $s['mes']]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function cerrar(int $id, int $entrada, int $salida, string $modelo): void
    {
        $this->pdo->prepare("UPDATE ia_consumos SET estado = 'O', tokens_entrada = ?, tokens_salida = ?, costo_usd = ?, modelo = ? WHERE id = ? AND estado = 'P'")
            ->execute([$entrada, $salida, self::costo($modelo, $entrada, $salida), mb_substr($modelo, 0, 60), $id]);
    }

    /** La llamada falló: devuelve las lecturas al saldo (el cupo, si sigue siendo el mismo mes) y deja el error anotado. */
    public function devolver(int $id, string $error): void
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare("SELECT * FROM ia_consumos WHERE id = ? AND estado = 'P' FOR UPDATE");
            $st->execute([$id]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if ($c !== false) {
                $this->pdo->prepare('UPDATE ia_saldos SET usado_mes = IF(mes = ?, GREATEST(0, CAST(usado_mes AS SIGNED) - ?), usado_mes), extra = extra + ?, actualizado_en = NOW() WHERE instancia = ?')
                    ->execute([(string) $c['mes_cupo'], (int) $c['de_cupo'], (int) $c['de_extra'], (string) $c['instancia']]);
                $this->pdo->prepare("UPDATE ia_consumos SET estado = 'E', error = ? WHERE id = ?")->execute([mb_substr($error, 0, 255), $id]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Da de alta o cambia la IA incluida de una instalación (cupo mensual, tope por día, activa). */
    public function fijar(string $instancia, int $cupoMensual, int $topeDiario, bool $activo): void
    {
        $this->pdo->prepare('INSERT INTO ia_saldos (instancia, activo, cupo_mensual, tope_diario, mes, actualizado_en) VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE activo = VALUES(activo), cupo_mensual = VALUES(cupo_mensual), tope_diario = VALUES(tope_diario), actualizado_en = NOW()')
            ->execute([$instancia, $activo ? 1 : 0, max(0, $cupoMensual), max(0, $topeDiario), self::mesActual()]);
    }

    /** Suma (o resta, con lecturas negativas) un paquete de lecturas extra. */
    public function sumarPaquete(string $instancia, int $lecturas, float $importe, string $nota, ?int $usuarioId, string $origen = 'MANUAL'): void
    {
        if ($lecturas === 0) {
            return;
        }
        $this->pdo->beginTransaction();
        try {
            if ($this->saldo($instancia) === null) {
                $this->fijar($instancia, 0, 0, true);
            }
            $this->pdo->prepare('UPDATE ia_saldos SET extra = GREATEST(0, CAST(extra AS SIGNED) + ?), actualizado_en = NOW() WHERE instancia = ?')->execute([$lecturas, $instancia]);
            $this->pdo->prepare('INSERT INTO ia_paquetes (instancia, lecturas, importe, nota, origen, usuario_id, creado_en) VALUES (?, ?, ?, ?, ?, ?, NOW())')
                ->execute([$instancia, $lecturas, round($importe, 2), mb_substr($nota, 0, 200), $origen, $usuarioId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Consumo de un mes por instalación (lo de la principal va con instancia '').
     * @return array<int,array{instancia:string,pedidos:int,lecturas:int,tokens_entrada:int,tokens_salida:int,costo_usd:float,errores:int}>
     */
    public function resumen(string $mes): array
    {
        $st = $this->pdo->prepare("SELECT instancia, SUM(estado <> 'E') AS pedidos, SUM(IF(estado <> 'E', lecturas, 0)) AS lecturas,
                SUM(tokens_entrada) AS tokens_entrada, SUM(tokens_salida) AS tokens_salida, SUM(costo_usd) AS costo_usd, SUM(estado = 'E') AS errores
            FROM ia_consumos WHERE creado_en >= ? AND creado_en < ? + INTERVAL 1 MONTH GROUP BY instancia ORDER BY instancia");
        $desde = $mes . '-01';
        $st->execute([$desde, $desde]);
        return array_map(static fn (array $f): array => ['instancia' => (string) $f['instancia'], 'pedidos' => (int) $f['pedidos'], 'lecturas' => (int) $f['lecturas'],
            'tokens_entrada' => (int) $f['tokens_entrada'], 'tokens_salida' => (int) $f['tokens_salida'], 'costo_usd' => (float) $f['costo_usd'], 'errores' => (int) $f['errores']],
            $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int,array<string,mixed>> */
    public function saldos(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT * FROM ia_saldos ORDER BY instancia')->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $out[(string) $f['instancia']] = $this->armarSaldo($f);
        }
        return $out;
    }

    /** Últimos consumos de una instalación (sin tokens ni costo: es lo que ve el cliente). @return array<int,array<string,mixed>> */
    public function ultimos(string $instancia, int $limite = 30): array
    {
        $st = $this->pdo->prepare('SELECT id, uso, usuario, lecturas, estado, creado_en FROM ia_consumos WHERE instancia = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limite)));
        $st->execute([$instancia]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,array<string,mixed>> */
    public function paquetes(string $instancia, int $limite = 20): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ia_paquetes WHERE instancia = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limite)));
        $st->execute([$instancia]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
