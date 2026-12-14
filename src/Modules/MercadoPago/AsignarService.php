<?php
declare(strict_types=1);

namespace App\Modules\MercadoPago;

use App\Core\Db;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\Configuracion\Configuracion;
use App\Modules\CuentaCorriente\CuentaCorrienteError;
use App\Modules\CuentaCorriente\CuentaCorrienteService;
use PDO;

/**
 * Cobros de Mercado Pago sin asignar (0.85.0): la bandeja con los ingresos de Mercado Pago que no son ventas de la web, la propuesta de a qué cliente
 * corresponde cada uno (Asignador) y la confirmación, que emite el recibo de cuenta corriente con la forma «MERCADO PAGO» y aprende al pagador.
 *
 * DECISIÓN D-220 (Claude, a confirmar por Hernán): asignar solas las propuestas de confianza alta viene apagado (mercadopago.asignar_solo).
 *   Prendido, se asignan cuando alguien con el permiso abre la bandeja (quedan marcadas como automáticas y se pueden deshacer).
 * DECISIÓN D-221: lo que sobra después de cancelar facturas queda como anticipo del cliente (el saldo propio del recibo); lo que falta deja la factura con saldo.
 * DECISIÓN D-222: el recibo lleva la fecha del ingreso, la forma «MERCADO PAGO» (como el recibo cobrado con el botón, D-189), la primera sucursal y en las
 *   observaciones quién pagó y la operación. Los ingresos que son cobros de la web (mp_cobros) no entran a la bandeja. Deshacer = anular el recibo.
 */
final class AsignarService
{
    public const CLAVE_SOLO = 'mercadopago.asignar_solo';
    public const ESTADOS = ['A' => 'Asignado', 'I' => 'No es cobranza', 'D' => 'Deshecho'];

    private PDO $pdo;
    /** @var array<int,array<string,mixed>>|null clientes con deuda (y los que se agregan) por código, una vez por pedido */
    private ?array $clientes = null;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    public static function soloActivo(): bool
    {
        return Configuracion::valor(self::CLAVE_SOLO) === '1';
    }

    // ---------------------------------------------------------------- bandeja

    /**
     * Ingresos sin asignar, del más nuevo al más viejo, cada uno con su propuesta.
     * @return array<int,array<string,mixed>>
     */
    public function bandeja(int $limite = 200): array
    {
        $st = $this->pdo->query("SELECT i.id, i.mp_pago_id, i.modo, i.fecha, i.monto, i.medio, i.pagador, i.pagador_mail, i.pagador_doc, i.descripcion
            FROM mp_ingresos i
            LEFT JOIN mp_asignaciones a ON a.ingreso_id = i.id
            LEFT JOIN mp_cobros c ON i.referencia <> '' AND c.token = i.referencia
            WHERE i.estado = 'approved' AND i.moneda = 'ARS' AND c.id IS NULL AND (a.ingreso_id IS NULL OR a.estado = 'D')
            ORDER BY i.fecha DESC, i.id DESC LIMIT " . max(1, $limite));
        $out = [];
        $filas = $st->fetchAll();
        $ia = $this->propuestasIa(array_map(static fn ($x) => (int) $x['id'], $filas));
        foreach ($filas as $x) {
            $x['propuesta'] = $this->proponer($x);
            $x['ia'] = $ia[(int) $x['id']] ?? null;
            $out[] = $x;
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> lo último asignado (o marcado como que no es cobranza), para ver y deshacer */
    public function recientes(int $limite = 30): array
    {
        $st = $this->pdo->query('SELECT a.*, i.fecha, i.monto, i.pagador, i.pagador_doc, i.descripcion, i.modo, cl.razon_social, co.recibo, co.estado AS recibo_estado, u.nombre AS usuario
            FROM mp_asignaciones a JOIN mp_ingresos i ON i.id = a.ingreso_id
            LEFT JOIN clientes cl ON cl.codigo = a.cliente LEFT JOIN cobra co ON co.id = a.cobra_id LEFT JOIN usuarios u ON u.id = a.usuario_id
            WHERE a.estado IN (\'A\', \'I\') ORDER BY a.actualizado_en DESC, a.ingreso_id DESC LIMIT ' . max(1, $limite));
        return $st->fetchAll();
    }

    /** @return array<string,mixed>|null el ingreso con su asignación (si tiene) */
    public function ingreso(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT i.*, a.estado AS asignacion, a.cliente AS asignado_a, a.cobra_id, a.intentos, c.id AS cobro_web
            FROM mp_ingresos i LEFT JOIN mp_asignaciones a ON a.ingreso_id = i.id LEFT JOIN mp_cobros c ON i.referencia <> \'\' AND c.token = i.referencia WHERE i.id = ?');
        $st->execute([$id]);
        $x = $st->fetch();
        return $x ?: null;
    }

    // ---------------------------------------------------------------- propuesta

    /**
     * @param array<string,mixed> $ingreso fila de mp_ingresos
     * @return array<string,mixed> lo de Asignador::proponer + 'nombres' (código => razón social de los candidatos y del propuesto)
     */
    public function proponer(array $ingreso): array
    {
        $memoria = $this->memoria((string) $ingreso['pagador'], (string) $ingreso['pagador_doc']);
        $clientes = $this->clientes(array_keys($memoria), (string) $ingreso['pagador_doc'] . ' ' . (string) $ingreso['descripcion']);
        $p = Asignador::proponer($ingreso, $memoria, $clientes);
        $p['nombres'] = [];
        foreach ($p['candidatos'] as $c) {
            $p['nombres'][$c['codigo']] = (string) ($clientes[$c['codigo']]['razon_social'] ?? '');
        }
        if ($p['cliente'] !== null) {
            $p['nombres'][$p['cliente']] = (string) ($clientes[$p['cliente']]['razon_social'] ?? '');
            $p['deuda'] = round(array_sum(array_map(static fn ($f) => (float) $f['saldo'], $clientes[$p['cliente']]['facturas'] ?? [])), 2);
        }
        return $p;
    }

    /** @return array<int,int> cliente => veces que este pagador pagó por él (solo clientes activos) */
    public function memoria(string $nombre, string $doc): array
    {
        $clave = Asignador::clavePagador($nombre, $doc);
        if ($clave === '') {
            return [];
        }
        $st = $this->pdo->prepare('SELECT p.cliente, p.veces FROM mp_pagadores p JOIN clientes c ON c.codigo = p.cliente AND c.activo = 1 WHERE p.clave = ? AND p.veces > 0');
        $st->execute([$clave]);
        $out = [];
        foreach ($st->fetchAll() as $f) {
            $out[(int) $f['cliente']] = (int) $f['veces'];
        }
        return $out;
    }

    /**
     * Los clientes que se comparan: todos los que deben (con sus comprobantes con saldo), más los de la memoria y los que tienen un CUIT de $texto aunque no deban.
     * @param int[] $extra @return array<int,array<string,mixed>>
     */
    public function clientes(array $extra = [], string $texto = ''): array
    {
        if ($this->clientes === null) {
            $this->clientes = [];
            $st = $this->pdo->query('SELECT c.fe_clave, c.cliente, c.fecha, c.saldo FROM ctact c WHERE c.tico < 7 AND c.saldo > 0.004 ORDER BY c.cliente, c.fecha, c.fe_clave');
            $deudas = [];
            foreach ($st->fetchAll() as $f) {
                $deudas[(int) $f['cliente']][] = ['id' => (int) $f['fe_clave'], 'saldo' => (float) $f['saldo'], 'fecha' => (string) $f['fecha']];
            }
            // un cliente con saldo a favor (anticipos, notas de crédito) igual se compara con sus facturas: el recibo nuevo las cancela
            foreach ($this->datosClientes(array_keys($deudas)) as $cod => $c) {
                $this->clientes[$cod] = $c + ['facturas' => $deudas[$cod]];
            }
        }
        $faltan = array_values(array_diff(array_map('intval', $extra), array_keys($this->clientes)));
        $cuits = [];
        if (preg_match_all('/(?<!\d)(\d{11})(?!\d)|(?<!\d)(\d{2})-(\d{8})-(\d)(?!\d)/', $texto, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $x) {
                $cuits[] = ($x[1] ?? '') !== '' ? $x[1] : $x[2] . $x[3] . $x[4];
            }
        }
        if ($cuits !== []) {
            $st = $this->pdo->prepare('SELECT codigo FROM clientes WHERE activo = 1 AND cuit IN (' . implode(',', array_fill(0, count($cuits), '?')) . ')');
            $st->execute($cuits);
            $faltan = array_values(array_unique([...$faltan, ...array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), array_keys($this->clientes))]));
        }
        $out = $this->clientes;
        foreach ($this->datosClientes($faltan) as $cod => $c) {
            $out[$cod] = $c + ['facturas' => []];
        }
        return $out;
    }

    /** @param int[] $codigos @return array<int,array<string,mixed>> */
    private function datosClientes(array $codigos): array
    {
        $out = [];
        foreach (array_chunk($codigos, 500) as $lote) {
            $st = $this->pdo->prepare('SELECT codigo, razon_social, nombre_fantasia, cuit FROM clientes WHERE activo = 1 AND codigo IN (' . implode(',', array_fill(0, count($lote), '?')) . ')');
            $st->execute($lote);
            foreach ($st->fetchAll() as $c) {
                $out[(int) $c['codigo']] = ['codigo' => (int) $c['codigo'], 'razon_social' => (string) $c['razon_social'], 'nombre_fantasia' => (string) ($c['nombre_fantasia'] ?? ''),
                    'cuit' => $c['cuit'] !== null ? (string) $c['cuit'] : ''];
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- confirmar

    /**
     * Asigna el ingreso al cliente y emite el recibo con «MERCADO PAGO» por el monto. Sin $imputar usa la propuesta (si es de este cliente) o reparte por antigüedad.
     * @param array<int|string,float|string>|null $imputar ctact_id => importe a cancelar (lo que sobra queda a cuenta)
     * @return array{ok:bool,error?:string,recibo_id?:int,numero?:int,cliente?:int}
     */
    public function confirmar(int $ingresoId, int $cliente, ?array $imputar, int $usuarioId, string $confianza = '', bool $automatica = false): array
    {
        $x = $this->ingreso($ingresoId);
        if ($x === null) {
            return ['ok' => false, 'error' => 'El ingreso no existe.'];
        }
        if ($x['estado'] !== 'approved' || $x['cobro_web'] !== null) {
            return ['ok' => false, 'error' => 'Este ingreso no se puede asignar (es una venta cobrada desde acá o Mercado Pago lo devolvió).'];
        }
        if (in_array($x['asignacion'], ['A', 'I'], true)) {
            return ['ok' => false, 'error' => $x['asignacion'] === 'A' ? 'Este ingreso ya está asignado.' : 'Este ingreso está marcado como que no es cobranza.'];
        }
        $monto = Asignador::centavos($x['monto']);
        $cc = new CuentaCorrienteService($this->pdo);
        $cc->cobroMercadoPago = true; // D-189: el ingreso ya está acreditado en Mercado Pago
        $cli = $cc->cliente($cliente);
        if ($cli === null) {
            return ['ok' => false, 'error' => 'Elegí el cliente.'];
        }
        $pend = $cc->pendientes($cliente)['debitos'];
        if ($imputar === null) {
            $p = $this->proponer($x);
            $imputar = $p['cliente'] === $cliente ? array_map(static fn ($v) => Asignador::centavos($v), $p['imputar'])
                : Asignador::porAntiguedad(array_map(static fn ($f) => ['id' => (int) $f['fe_clave'], 'saldo' => $f['saldo'], 'fecha' => $f['fecha']], $pend), $monto);
        } else {
            $limpio = [];
            foreach ($imputar as $id => $v) {
                $c = Asignador::centavos(\App\Core\Valida::decimal((string) $v) ?? 0);
                if ($c > 0) {
                    $limpio[(int) $id] = $c;
                }
            }
            $imputar = $limpio;
        }
        $usado = array_sum($imputar);
        if ($usado > $monto) {
            return ['ok' => false, 'error' => 'Lo que se cancela (' . plata_dec($usado / 100) . ') supera lo que entró (' . plata_dec($monto / 100) . ').'];
        }
        $dec = static fn (int $c) => number_format($c / 100, 2, ',', '');
        $sucs = (new ComprobantesService($this->pdo))->sucursales();
        $obs = 'Mercado Pago op. ' . $x['mp_pago_id'] . ($x['pagador'] !== '' ? ' · pagó ' . $x['pagador'] : '') . ($x['pagador_doc'] !== '' ? ' (' . $x['pagador_doc'] . ')' : '');
        $r = $cc->armarRecibo([
            'cliente' => (string) $cliente, 'fecha' => date('d/m/Y', min(time(), (int) strtotime((string) $x['fecha']))), 'sucursal' => (string) (array_key_first($sucs) ?? 0),
            'imputar' => array_map($dec, $imputar), 'anticipo' => $dec($monto - $usado),
            'pagos' => [['fpago' => MercadoPagoService::FORMA, 'importe' => $dec($monto)]], 'observaciones' => mb_substr($obs, 0, 255),
        ]);
        if ($r['errores'] !== []) {
            return ['ok' => false, 'error' => implode(' ', array_unique(array_values($r['errores'])))];
        }
        $operacion = md5('mp-asignar:' . $ingresoId . ':' . (int) ($x['intentos'] ?? 0));
        try {
            $e = $cc->emitirRecibo($r['recibo'], $operacion, $usuarioId);
        } catch (CuentaCorrienteError $ex) {
            return ['ok' => false, 'error' => $ex->getMessage()];
        }
        if ($e['repetido']) { // otro usuario lo confirmó al mismo tiempo: vale su recibo y su cliente
            $st = $this->pdo->prepare('SELECT cliente FROM cobra WHERE id = ?');
            $st->execute([$e['id']]);
            $cliente = (int) $st->fetchColumn();
        }
        $this->pdo->prepare("INSERT INTO mp_asignaciones (ingreso_id, estado, cliente, cobra_id, confianza, automatica, motivo, intentos, usuario_id, actualizado_en)
                VALUES (?, 'A', ?, ?, ?, ?, '', ?, ?, NOW())
                ON DUPLICATE KEY UPDATE estado = 'A', cliente = VALUES(cliente), cobra_id = VALUES(cobra_id), confianza = VALUES(confianza), automatica = VALUES(automatica),
                    usuario_id = VALUES(usuario_id), actualizado_en = NOW()")
            ->execute([$ingresoId, $cliente, $e['id'], mb_substr($confianza, 0, 1), $automatica ? 1 : 0, (int) ($x['intentos'] ?? 0), $usuarioId > 0 ? $usuarioId : null]);
        if (!$e['repetido']) {
            $this->aprender((string) $x['pagador'], (string) $x['pagador_doc'], $cliente, 1);
        }
        return ['ok' => true, 'recibo_id' => $e['id'], 'numero' => $e['numero'], 'cliente' => $cliente];
    }

    /** Suma (o resta) una vez a la memoria del pagador para este cliente. */
    private function aprender(string $nombre, string $doc, int $cliente, int $delta): void
    {
        $clave = Asignador::clavePagador($nombre, $doc);
        if ($clave === '') {
            return;
        }
        if ($delta > 0) {
            $this->pdo->prepare('INSERT INTO mp_pagadores (clave, cliente, nombre, veces, ultima_vez) VALUES (?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE veces = veces + VALUES(veces), nombre = VALUES(nombre), ultima_vez = NOW()')->execute([$clave, $cliente, mb_substr($nombre, 0, 150), $delta]);
        } else {
            $this->pdo->prepare('UPDATE mp_pagadores SET veces = GREATEST(0, CAST(veces AS SIGNED) + ?) WHERE clave = ? AND cliente = ?')->execute([$delta, $clave, $cliente]);
            $this->pdo->prepare('DELETE FROM mp_pagadores WHERE clave = ? AND cliente = ? AND veces = 0')->execute([$clave, $cliente]);
        }
    }

    /**
     * D-220: con «asignar solo» prendido, confirma las propuestas de confianza alta de la bandeja. @return int cuántas asignó
     * @param array<int,array<string,mixed>>|null $bandeja la ya calculada
     */
    public function asignarSolas(int $usuarioId, ?array $bandeja = null): int
    {
        if (!self::soloActivo()) {
            return 0;
        }
        $n = 0;
        foreach ($bandeja ?? $this->bandeja() as $x) {
            $p = $x['propuesta'];
            if ($p['confianza'] === Asignador::ALTA && $p['cliente'] !== null) {
                $r = $this->confirmar((int) $x['id'], (int) $p['cliente'], null, $usuarioId, Asignador::ALTA, true);
                $n += $r['ok'] ? 1 : 0;
            }
        }
        return $n;
    }

    // ---------------------------------------------------------------- no es cobranza / deshacer

    /** El ingreso no es el pago de una deuda (una venta cobrada por otro lado, un préstamo, plata propia): sale de la bandeja. */
    public function noEsCobranza(int $ingresoId, int $usuarioId): array
    {
        $x = $this->ingreso($ingresoId);
        if ($x === null || in_array($x['asignacion'], ['A', 'I'], true)) {
            return ['ok' => false, 'error' => 'Este ingreso ya no está en la bandeja.'];
        }
        $this->pdo->prepare("INSERT INTO mp_asignaciones (ingreso_id, estado, cliente, cobra_id, usuario_id, actualizado_en) VALUES (?, 'I', NULL, NULL, ?, NOW())
            ON DUPLICATE KEY UPDATE estado = 'I', cliente = NULL, cobra_id = NULL, usuario_id = VALUES(usuario_id), actualizado_en = NOW()")->execute([$ingresoId, $usuarioId > 0 ? $usuarioId : null]);
        return ['ok' => true];
    }

    /** Deshace: si está asignado anula el recibo (la deuda vuelve) y el pagador se «olvida» una vez; el ingreso vuelve a la bandeja. */
    public function deshacer(int $ingresoId, int $usuarioId): array
    {
        $x = $this->ingreso($ingresoId);
        if ($x === null || !in_array($x['asignacion'], ['A', 'I'], true)) {
            return ['ok' => false, 'error' => 'Este ingreso no está asignado.'];
        }
        if ($x['asignacion'] === 'A' && $x['cobra_id'] !== null) {
            $r = (new CuentaCorrienteService($this->pdo))->anularRecibo((int) $x['cobra_id'], $usuarioId);
            if (!$r['ok']) {
                return $r;
            }
            $this->aprender((string) $x['pagador'], (string) $x['pagador_doc'], (int) $x['asignado_a'], -1);
        }
        $this->pdo->prepare("UPDATE mp_asignaciones SET intentos = intentos + IF(estado = 'A', 1, 0), estado = 'D', cliente = NULL, cobra_id = NULL, usuario_id = ?, actualizado_en = NOW()
            WHERE ingreso_id = ?")->execute([$usuarioId > 0 ? $usuarioId : null, $ingresoId]);
        return ['ok' => true];
    }

    // ---------------------------------------------------------------- IA (0.86.0, D-224…D-227)

    /**
     * Las propuestas de la IA ya pedidas (no se vuelve a gastar al recargar), con el nombre del cliente.
     * @param int[] $ids @return array<int,array{cliente:?int,nombre:string,confianza:string,motivo:string,imputar:array<int,float>,anticipo:float,creado_en:string}>
     */
    public function propuestasIa(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT p.*, i.monto, c.razon_social FROM mp_ia_propuestas p JOIN mp_ingresos i ON i.id = p.ingreso_id LEFT JOIN clientes c ON c.codigo = p.cliente
            WHERE p.ingreso_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute(array_values($ids));
        $out = [];
        foreach ($st->fetchAll() as $f) {
            $imp = [];
            foreach ((array) json_decode((string) ($f['imputar'] ?? ''), true) as $k => $v) {
                $imp[(int) $k] = (float) $v;
            }
            $out[(int) $f['ingreso_id']] = ['cliente' => $f['cliente'] !== null ? (int) $f['cliente'] : null, 'nombre' => (string) ($f['razon_social'] ?? ''),
                'confianza' => (string) $f['confianza'], 'motivo' => (string) $f['motivo'], 'imputar' => $imp,
                'anticipo' => round((float) $f['monto'] - array_sum($imp), 2), 'creado_en' => (string) $f['creado_en']];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> los últimos cobros asignados (pagador → cliente), para que la IA vea cómo paga la gente de cada cliente */
    public function historial(int $limite = AsignadorIa::MAX_HISTORIAL): array
    {
        return $this->pdo->query("SELECT i.pagador, i.pagador_doc, i.descripcion, i.monto, a.cliente, COALESCE(c.razon_social, '') AS razon_social
            FROM mp_asignaciones a JOIN mp_ingresos i ON i.id = a.ingreso_id LEFT JOIN clientes c ON c.codigo = a.cliente
            WHERE a.estado = 'A' AND a.cliente IS NOT NULL ORDER BY a.actualizado_en DESC, a.ingreso_id DESC LIMIT " . max(1, $limite))->fetchAll();
    }

    /**
     * «Preguntarle a la IA» por un cobro de la bandeja (D-224): gasta una lectura y guarda la propuesta, que se confirma a mano.
     * @return array{ok:bool,error?:string,sin_credito?:bool,propuesta?:array<string,mixed>}
     */
    public function preguntarIa(int $ingresoId, int $usuarioId): array
    {
        $x = $this->ingreso($ingresoId);
        if ($x === null || in_array($x['asignacion'], ['A', 'I'], true) || $x['cobro_web'] !== null || $x['estado'] !== 'approved') {
            return ['ok' => false, 'error' => 'Este cobro ya no está en la bandeja.'];
        }
        if (!\App\Core\Ia::disponible()) {
            return ['ok' => false, 'sin_credito' => true, 'error' => 'La IA no está activada en esta instalación: se activa con las lecturas de IA de tu plan.'];
        }
        $memoria = $this->memoria((string) $x['pagador'], (string) $x['pagador_doc']);
        $clientes = $this->clientes(array_keys($memoria), (string) $x['pagador_doc'] . ' ' . (string) $x['descripcion']);
        $reglas = Asignador::proponer($x, $memoria, $clientes);
        try {
            $p = AsignadorIa::preguntar($x, $reglas, $memoria, $clientes, $this->historial());
        } catch (\App\Core\IaSinCredito $e) {
            return ['ok' => false, 'sin_credito' => true, 'error' => $e->getMessage()];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->pdo->prepare('INSERT INTO mp_ia_propuestas (ingreso_id, cliente, confianza, imputar, motivo, lecturas, usuario_id, creado_en) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE cliente = VALUES(cliente), confianza = VALUES(confianza), imputar = VALUES(imputar), motivo = VALUES(motivo),
                lecturas = lecturas + VALUES(lecturas), usuario_id = VALUES(usuario_id), creado_en = NOW()')
            ->execute([$ingresoId, $p['cliente'], $p['confianza'], json_encode($p['imputar']), $p['motivo'], $p['lecturas'], $usuarioId > 0 ? $usuarioId : null]);
        return ['ok' => true, 'propuesta' => $p];
    }

    /**
     * Pregunta a la IA por los cobros de confianza baja que todavía no tienen respuesta, hasta AsignadorIa::TOPE_TODAS por toque. Se corta sin lecturas.
     * @return array{preguntadas:int,con_cliente:int,error:string}
     */
    public function preguntarIaTodas(int $usuarioId): array
    {
        $n = 0;
        $con = 0;
        foreach ($this->bandeja() as $x) {
            if ($n >= AsignadorIa::TOPE_TODAS) {
                break;
            }
            if ($x['propuesta']['confianza'] !== Asignador::BAJA || $x['ia'] !== null) {
                continue;
            }
            $r = $this->preguntarIa((int) $x['id'], $usuarioId);
            if (!$r['ok']) {
                return ['preguntadas' => $n, 'con_cliente' => $con, 'error' => (string) ($r['error'] ?? '')];
            }
            $n++;
            $con += $r['propuesta']['cliente'] !== null ? 1 : 0;
        }
        return ['preguntadas' => $n, 'con_cliente' => $con, 'error' => ''];
    }

    /** Cuántos esperan en la bandeja (para la campanita y el tablero). */
    public function pendientes(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM mp_ingresos i LEFT JOIN mp_asignaciones a ON a.ingreso_id = i.id
            LEFT JOIN mp_cobros c ON i.referencia <> '' AND c.token = i.referencia
            WHERE i.estado = 'approved' AND i.moneda = 'ARS' AND c.id IS NULL AND (a.ingreso_id IS NULL OR a.estado = 'D')")->fetchColumn();
    }
}
