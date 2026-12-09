<?php
declare(strict_types=1);

namespace App\Modules\Conciliacion;

use App\Core\Db;
use PDO;

/**
 * Conciliación del extracto del banco (0.81.0, módulo conciliacion_banco, D-200…D-206).
 * Cuentas bancarias, extractos subidos (`conciliaciones` + `conciliaciones_movs`), movimientos del sistema que pasan por el banco y lo conciliado
 * (`conciliaciones_vinculos`, un movimiento del sistema una sola vez). Nada de esto cambia la caja, la cuenta corriente ni las compras: solo marca.
 */
final class ConciliacionService
{
    public const ESTADOS = ['P' => 'Pendiente', 'C' => 'Conciliado', 'G' => 'Gasto del banco', 'I' => 'No va'];
    /** Cuánto antes y después del período del extracto se buscan los movimientos del sistema. */
    private const MARGEN_DIAS = 12;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    // ---------------------------------------------------------------- cuentas

    /** @return array<int,array<string,mixed>> */
    public function cuentas(bool $soloActivas = false): array
    {
        $rows = $this->pdo->query('SELECT * FROM bancos_cuentas' . ($soloActivas ? ' WHERE activa = 1' : '') . ' ORDER BY activa DESC, nombre')->fetchAll();
        foreach ($rows as &$r) {
            $r['formas_lista'] = array_values(array_filter(explode(',', (string) $r['formas'])));
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public function cuenta(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM bancos_cuentas WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $r['formas_lista'] = array_values(array_filter(explode(',', (string) $r['formas'])));
        $r['modelo_datos'] = $r['modelo'] ? json_decode((string) $r['modelo'], true) : null;
        return $r;
    }

    /**
     * Formas de pago que pueden acreditarse en el banco (sin efectivo, cuenta corriente, ajustes ni cheques: los cheques entran al depositarlos).
     * @return array<int,array{codigo:string,descripcion:string,tipo:int}>
     */
    public function formasBancarias(): array
    {
        return $this->pdo->query('SELECT codigo, descripcion, tipo FROM forma_de_pagos WHERE tipo NOT IN (1, 5, 6, 7) ORDER BY descripcion')->fetchAll();
    }

    /** DECISIÓN D-200: una cuenta nueva propone transferencia y tarjetas; Mercado Pago y billeteras no, porque se acreditan en Mercado Pago (segunda entrega). @return string[] */
    public function formasPorOmision(): array
    {
        $out = [];
        foreach ($this->formasBancarias() as $f) {
            if ($f['codigo'] === 'TR' || (int) $f['tipo'] === 3) {
                $out[] = (string) $f['codigo'];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $d @return array{ok:bool,errores:array<string,string>,id?:int} */
    public function guardarCuenta(?int $id, array $d): array
    {
        $nombre = mb_substr(trim((string) ($d['nombre'] ?? '')), 0, 80);
        $errores = [];
        if ($nombre === '') {
            $errores['nombre'] = 'Poné un nombre para reconocer la cuenta (por ejemplo «Galicia cuenta corriente»).';
        }
        $validas = array_column($this->formasBancarias(), 'codigo');
        $formas = array_values(array_intersect(array_map('strval', (array) ($d['formas'] ?? [])), $validas));
        if ($errores !== []) {
            return ['ok' => false, 'errores' => $errores];
        }
        $datos = [$nombre, mb_substr(trim((string) ($d['banco'] ?? '')), 0, 60), mb_substr(trim((string) ($d['numero'] ?? '')), 0, 40), implode(',', $formas),
            ($d['activa'] ?? '1') === '1' ? 1 : 0];
        if ($id !== null && $id > 0) {
            if ($this->cuenta($id) === null) {
                return ['ok' => false, 'errores' => ['nombre' => 'No se encontró esa cuenta.']];
            }
            $this->pdo->prepare('UPDATE bancos_cuentas SET nombre = ?, banco = ?, numero = ?, formas = ?, activa = ? WHERE id = ?')->execute([...$datos, $id]);
            return ['ok' => true, 'errores' => [], 'id' => $id];
        }
        $this->pdo->prepare('INSERT INTO bancos_cuentas (nombre, banco, numero, formas, activa, creado_en) VALUES (?, ?, ?, ?, ?, ?)')->execute([...$datos, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'errores' => [], 'id' => (int) $this->pdo->lastInsertId()];
    }

    /** Las columnas que eligió el usuario para el Excel/CSV de esta cuenta (se usan si los títulos no se reconocen solos). @param array<string,mixed> $modelo */
    public function guardarModelo(int $cuentaId, array $modelo): void
    {
        $this->pdo->prepare('UPDATE bancos_cuentas SET modelo = ? WHERE id = ?')->execute([json_encode($modelo), $cuentaId]);
    }

    // ---------------------------------------------------------------- extractos

    /**
     * Graba el extracto leído (ya normalizado). Los renglones que ya estaban en otro extracto de la misma cuenta no se repiten (D-205).
     * @param array{movimientos:array<int,array<string,mixed>>,desde:?string,hasta:?string,saldo_inicial:?float,saldo_final:?float,saldo_ok:?bool,notas:string[]} $l
     * @return array{ok:bool,id?:int,nuevos?:int,repetidos?:int,error?:string}
     */
    public function grabarExtracto(int $cuentaId, array $l, string $archivo, string $formato, bool $conIa, int $usuarioId): array
    {
        if ($this->cuenta($cuentaId) === null) {
            return ['ok' => false, 'error' => 'Elegí la cuenta del banco.'];
        }
        if ($l['movimientos'] === []) {
            return ['ok' => false, 'error' => 'El extracto no tiene movimientos.'];
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO conciliaciones (cuenta_id, desde, hasta, saldo_inicial, saldo_final, archivo, formato, con_ia, notas, usuario_id, creado_en)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$cuentaId, $l['desde'], $l['hasta'], $l['saldo_inicial'], $l['saldo_final'], mb_substr($archivo, 0, 150),
                $formato, $conIa ? 1 : 0, $l['notas'] !== [] ? implode("\n", $l['notas']) : null, $usuarioId ?: null, date('Y-m-d H:i:s')]);
            $id = (int) $this->pdo->lastInsertId();
            $ins = $this->pdo->prepare('INSERT IGNORE INTO conciliaciones_movs (conciliacion_id, cuenta_id, renglon, fecha, descripcion, referencia, importe, saldo, cuit, huella)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $vistas = [];
            $nuevos = 0;
            foreach ($l['movimientos'] as $i => $m) {
                $base = $m['fecha'] . '|' . number_format((float) $m['importe'], 2, '.', '') . '|' . mb_strtolower((string) $m['descripcion']) . '|'
                    . ($m['saldo'] === null ? '' : number_format((float) $m['saldo'], 2, '.', ''));
                $vistas[$base] = ($vistas[$base] ?? 0) + 1; // dos renglones iguales el mismo día (sin saldo) son dos
                $ins->execute([$id, $cuentaId, $i + 1, $m['fecha'], $m['descripcion'], $m['referencia'], $m['importe'], $m['saldo'], Emparejador::cuit((string) $m['descripcion']),
                    sha1($base . '|' . $vistas[$base])]);
                $nuevos += $ins->rowCount();
            }
            $repetidos = count($l['movimientos']) - $nuevos;
            if ($nuevos === 0) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'Todos los renglones de ese extracto ya estaban cargados en otro de esta cuenta: no hay nada nuevo para conciliar.'];
            }
            $this->pdo->prepare('UPDATE conciliaciones SET renglones = ?, repetidos = ? WHERE id = ?')->execute([$nuevos, $repetidos, $id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['ok' => true, 'id' => $id, 'nuevos' => $nuevos, 'repetidos' => $repetidos];
    }

    /** @return array<int,array<string,mixed>> los últimos extractos, con lo que falta conciliar */
    public function extractos(int $limite = 30): array
    {
        return $this->pdo->query("SELECT c.*, b.nombre AS cuenta, u.nombre AS usuario,
                (SELECT COUNT(*) FROM conciliaciones_movs m WHERE m.conciliacion_id = c.id AND m.estado = 'P') AS pendientes
            FROM conciliaciones c JOIN bancos_cuentas b ON b.id = c.cuenta_id LEFT JOIN usuarios u ON u.id = c.usuario_id
            ORDER BY c.id DESC LIMIT " . max(1, $limite))->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function extracto(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT c.*, b.nombre AS cuenta, b.banco, b.formas FROM conciliaciones c JOIN bancos_cuentas b ON b.id = c.cuenta_id WHERE c.id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    /** Borra un extracto subido por error (y lo conciliado de sus renglones). */
    public function eliminarExtracto(int $id): bool
    {
        if ($this->extracto($id) === null) {
            return false;
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE v FROM conciliaciones_vinculos v JOIN conciliaciones_movs m ON m.id = v.mov_id WHERE m.conciliacion_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM conciliaciones_movs WHERE conciliacion_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM conciliaciones WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return true;
    }

    /** @return array<int,array<string,mixed>> los renglones del extracto (con lo vinculado), por id */
    public function renglones(int $conciliacionId): array
    {
        $st = $this->pdo->prepare('SELECT m.*, u.nombre AS usuario FROM conciliaciones_movs m LEFT JOIN usuarios u ON u.id = m.usuario_id WHERE m.conciliacion_id = ? ORDER BY m.fecha, m.renglon');
        $st->execute([$conciliacionId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $r['vinculos'] = [];
            $out[(int) $r['id']] = $r;
        }
        if ($out !== []) {
            $ids = implode(',', array_map('intval', array_keys($out)));
            $v = $this->pdo->query("SELECT * FROM conciliaciones_vinculos WHERE mov_id IN ({$ids}) ORDER BY id")->fetchAll();
            $desc = $this->describir(array_map(static fn ($x) => $x['origen'] . ':' . $x['origen_id'], $v));
            foreach ($v as $x) {
                $k = $x['origen'] . ':' . $x['origen_id'];
                $out[(int) $x['mov_id']]['vinculos'][] = $desc[$k] ?? ['clave' => $k, 'texto' => 'Movimiento que ya no existe (anulado o borrado)', 'importe' => (float) $x['importe'], 'fecha' => null, 'falta' => true];
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- movimientos del sistema

    /**
     * Movimientos del sistema que pasan por esta cuenta entre dos fechas: cobros con las formas de la cuenta (ventas y recibos), cheques depositados,
     * órdenes de pago con transferencia o cheque propio y pagos de compras por transferencia. Importe con signo (+ entra, − sale).
     * DECISIÓN D-206: los cheques depositados y los pagos a proveedores se proponen en todas las cuentas (el sistema no registra a qué cuenta fueron).
     * @param bool $libres solo los que no están conciliados todavía
     * @return array<string,array{clave:string,origen:string,id:int,fecha:string,importe:float,texto:string,nombre:string,cuit:string,cliente:int}>
     */
    public function delSistema(int $cuentaId, string $desde, string $hasta, bool $libres = true): array
    {
        $cuenta = $this->cuenta($cuentaId);
        if ($cuenta === null) {
            return [];
        }
        $libre = static fn (string $origen, string $col): string => $libres ? " AND NOT EXISTS (SELECT 1 FROM conciliaciones_vinculos v WHERE v.origen = '{$origen}' AND v.origen_id = {$col})" : '';
        $out = [];
        $formas = $cuenta['formas_lista'];
        if ($formas !== []) {
            $in = implode(',', array_fill(0, count($formas), '?'));
            $st = $this->pdo->prepare("SELECT c.fe_clave, c.fecha, c.tipo, c.letra, c.prefijo, c.comprobante, c.cliente, c.cobra_id, ROUND(c.p_importe - COALESCE(c.p_vuelto, 0), 2) AS importe,
                    f.descripcion AS forma, k.razon_social, k.cuit, s.fe_ccae, s.fe_nrocbte
                FROM caja c JOIN forma_de_pagos f ON f.codigo = c.p_fpago LEFT JOIN clientes k ON k.codigo = c.cliente LEFT JOIN subdiario s ON s.fe_clave = c.subdiario_id
                WHERE c.p_fpago IN ({$in}) AND c.fecha BETWEEN ? AND ? AND c.p_importe <> 0" . $libre('caja', 'c.fe_clave') . ' ORDER BY c.fecha, c.fe_clave');
            $st->execute([...$formas, $desde, $hasta]);
            foreach ($st->fetchAll() as $r) {
                $num = $r['fe_ccae'] !== null ? numero_visible(['prefijo' => $r['prefijo'], 'comprobante' => $r['comprobante'], 'fe_ccae' => $r['fe_ccae'], 'fe_nrocbte' => $r['fe_nrocbte']])
                    : numero_cbte($r['prefijo'], $r['comprobante']);
                $que = $r['cobra_id'] !== null ? 'Recibo ' . $num : trim($r['tipo'] . ' ' . $r['letra']) . ' ' . $num;
                $k = 'caja:' . $r['fe_clave'];
                $out[$k] = ['clave' => $k, 'origen' => 'caja', 'id' => (int) $r['fe_clave'], 'fecha' => (string) $r['fecha'], 'importe' => (float) $r['importe'],
                    'texto' => $que . ' · ' . $r['forma'], 'nombre' => (string) ($r['razon_social'] ?? ''), 'cuit' => (string) ($r['cuit'] ?? ''), 'cliente' => (int) $r['cliente']];
            }
        }
        // cheques de terceros depositados
        $st = $this->pdo->prepare("SELECT c.fe_clave, c.cheque_fecha, c.p_nro, c.p_importe, c.cliente, k.razon_social, k.cuit, b.descripcion AS banco
            FROM caja c JOIN forma_de_pagos f ON f.codigo = c.p_fpago LEFT JOIN clientes k ON k.codigo = c.cliente LEFT JOIN bancos b ON b.codigo = c.p_banco
            WHERE f.tipo = 5 AND c.cheque_estado = 'D' AND c.cheque_fecha BETWEEN ? AND ? AND c.p_importe <> 0" . $libre('cheque', 'c.fe_clave') . ' ORDER BY c.cheque_fecha');
        $st->execute([$desde, $hasta]);
        foreach ($st->fetchAll() as $r) {
            $k = 'cheque:' . $r['fe_clave'];
            $out[$k] = ['clave' => $k, 'origen' => 'cheque', 'id' => (int) $r['fe_clave'], 'fecha' => (string) $r['cheque_fecha'], 'importe' => (float) $r['p_importe'],
                'texto' => 'Cheque depositado Nº ' . $r['p_nro'] . ($r['banco'] ? ' (' . $r['banco'] . ')' : ''), 'nombre' => (string) ($r['razon_social'] ?? ''), 'cuit' => (string) ($r['cuit'] ?? ''), 'cliente' => (int) $r['cliente']];
        }
        // órdenes de pago: transferencias y cheques propios (el cheque propio sale del banco el día de pago)
        $st = $this->pdo->prepare("SELECT m.id, m.medio, m.importe, m.numero, m.detalle, COALESCE(IF(m.medio = 'P', m.vence, NULL), o.fecha) AS fecha, o.numero AS op, p.razon_social, p.cuit
            FROM ordenes_pago_medios m JOIN ordenes_pago o ON o.id = m.orden_id JOIN proveedores p ON p.id = o.proveedor_id
            WHERE o.estado = 'V' AND m.medio IN ('T', 'P') AND COALESCE(IF(m.medio = 'P', m.vence, NULL), o.fecha) BETWEEN ? AND ?" . $libre('op', 'm.id') . ' ORDER BY fecha');
        $st->execute([$desde, $hasta]);
        foreach ($st->fetchAll() as $r) {
            $k = 'op:' . $r['id'];
            $out[$k] = ['clave' => $k, 'origen' => 'op', 'id' => (int) $r['id'], 'fecha' => (string) $r['fecha'], 'importe' => -(float) $r['importe'],
                'texto' => 'Orden de pago Nº ' . $r['op'] . ' · ' . ($r['medio'] === 'P' ? 'cheque propio ' . $r['numero'] : 'transferencia'), 'nombre' => (string) $r['razon_social'],
                'cuit' => (string) ($r['cuit'] ?? ''), 'cliente' => 0];
        }
        // pagos de compras por transferencia (sin orden de pago)
        $st = $this->pdo->prepare("SELECT x.id, x.fecha, x.importe, c.tipo, c.letra, c.punto_venta, c.numero, " . \App\Modules\Compras\ComprasService::SQL_NOMBRE . " AS razon_social, p.cuit
            FROM compras_pagos x JOIN compras c ON c.id = x.compra_id LEFT JOIN proveedores p ON p.id = c.proveedor_id
            WHERE x.medio = 'T' AND x.anulado = 0 AND c.estado = 'V' AND x.fecha BETWEEN ? AND ?" . $libre('compra', 'x.id') . ' ORDER BY x.fecha');
        $st->execute([$desde, $hasta]);
        foreach ($st->fetchAll() as $r) {
            $k = 'compra:' . $r['id'];
            $out[$k] = ['clave' => $k, 'origen' => 'compra', 'id' => (int) $r['id'], 'fecha' => (string) $r['fecha'], 'importe' => -(float) $r['importe'],
                'texto' => 'Pago de compra ' . trim($r['tipo'] . ' ' . $r['letra']) . ' ' . numero_cbte($r['punto_venta'], $r['numero']) . ' · transferencia', 'nombre' => (string) $r['razon_social'],
                'cuit' => (string) ($r['cuit'] ?? ''), 'cliente' => 0];
        }
        return $out;
    }

    /** @param string[] $claves «origen:id» @return array<string,array<string,mixed>> los datos de cada movimiento del sistema (aunque esté conciliado) */
    private function describir(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $out = [];
        foreach ($this->cuentas() as $c) {
            foreach ($this->delSistema((int) $c['id'], '1990-01-01', '2100-12-31', false) as $k => $m) {
                if (in_array($k, $claves, true)) {
                    $out[$k] = $m;
                }
            }
            if (count($out) === count(array_unique($claves))) {
                break;
            }
        }
        if (count($out) < count(array_unique($claves))) { // cuenta sin formas: igual se describen los cobros
            foreach ($claves as $k) {
                if (!isset($out[$k]) && str_starts_with($k, 'caja:')) {
                    $st = $this->pdo->prepare('SELECT c.fecha, c.tipo, c.letra, c.prefijo, c.comprobante, ROUND(c.p_importe - COALESCE(c.p_vuelto, 0), 2) AS importe, k.razon_social
                        FROM caja c LEFT JOIN clientes k ON k.codigo = c.cliente WHERE c.fe_clave = ?');
                    $st->execute([(int) substr($k, 5)]);
                    if ($r = $st->fetch()) {
                        $out[$k] = ['clave' => $k, 'fecha' => $r['fecha'], 'importe' => (float) $r['importe'], 'texto' => trim($r['tipo'] . ' ' . $r['letra']) . ' ' . numero_cbte($r['prefijo'], $r['comprobante']),
                            'nombre' => (string) ($r['razon_social'] ?? '')];
                    }
                }
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- propuestas

    /**
     * Qué se propone para cada renglón pendiente del extracto: el movimiento del sistema (D-202), la categoría de gasto del banco (D-203, o lo recordado, D-204)
     * o, para lo que entra sin nada que coincida, el cliente (por el CUIT de la descripción o lo recordado) para hacerle el recibo.
     * @return array<int,array<string,mixed>> por id del renglón: tipo (sistema|gasto|ignorar|recibo), claves, texto, segura, otras, cliente
     */
    public function propuestas(int $conciliacionId): array
    {
        $c = $this->extracto($conciliacionId);
        if ($c === null) {
            return [];
        }
        $movs = array_filter($this->renglones($conciliacionId), static fn ($m) => $m['estado'] === 'P');
        if ($movs === []) {
            return [];
        }
        $alias = $this->alias(array_map(static fn ($m) => Emparejador::clave((string) $m['descripcion']), $movs));
        $cands = $this->delSistema((int) $c['cuenta_id'], date('Y-m-d', strtotime((string) $c['desde'] . ' -' . self::MARGEN_DIAS . ' days')),
            date('Y-m-d', strtotime((string) $c['hasta'] . ' +' . self::MARGEN_DIAS . ' days')));
        $asig = Emparejador::asignar($movs, $cands);
        $out = [];
        foreach ($movs as $id => $m) {
            $a = $alias[Emparejador::clave((string) $m['descripcion'])] ?? null;
            if (isset($asig[$id])) {
                $x = $asig[$id];
                $out[$id] = ['tipo' => 'sistema', 'claves' => [$x['clave']], 'movs' => [$cands[$x['clave']]], 'segura' => $x['segura'], 'puntaje' => $x['puntaje'],
                    'otras' => array_map(static fn ($k) => $cands[$k], $x['otras'])];
                continue;
            }
            $cat = $a !== null && $a['categoria'] !== '' ? (string) $a['categoria'] : Emparejador::categoria((string) $m['descripcion']);
            if ($cat !== '') {
                // un gasto reconocido por la descripción es seguro; lo recordado también
                $out[$id] = ['tipo' => $cat === 'ignorar' ? 'ignorar' : 'gasto', 'categoria' => $cat, 'segura' => true, 'recordado' => $a !== null];
                continue;
            }
            if ((float) $m['importe'] > 0) {
                $cli = $this->clientePorCuit((string) $m['cuit']) ?? ($a !== null && $a['cliente'] ? $this->clientePorCodigo((int) $a['cliente']) : null);
                if ($cli !== null) {
                    $out[$id] = ['tipo' => 'recibo', 'cliente' => $cli, 'segura' => false, 'por' => (string) $m['cuit'] !== '' && $cli['cuit'] === $m['cuit'] ? 'cuit' : 'recordado'];
                }
            }
        }
        return $out;
    }

    /** @param string[] $claves @return array<string,array{categoria:string,cliente:?int}> */
    private function alias(array $claves): array
    {
        $claves = array_values(array_unique(array_filter($claves)));
        if ($claves === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT clave, categoria, cliente FROM conciliacion_alias WHERE clave IN (' . implode(',', array_fill(0, count($claves), '?')) . ')');
        $st->execute($claves);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(string) $r['clave']] = ['categoria' => (string) $r['categoria'], 'cliente' => $r['cliente'] !== null ? (int) $r['cliente'] : null];
        }
        return $out;
    }

    private function recordar(string $descripcion, string $categoria, ?int $cliente): void
    {
        $k = Emparejador::clave($descripcion);
        if (mb_strlen($k) < 4) {
            return;
        }
        $this->pdo->prepare('INSERT INTO conciliacion_alias (clave, categoria, cliente, usos, actualizado_en) VALUES (?, ?, ?, 1, ?)
            ON DUPLICATE KEY UPDATE categoria = VALUES(categoria), cliente = VALUES(cliente), usos = usos + 1, actualizado_en = VALUES(actualizado_en)')
            ->execute([$k, $categoria, $cliente, date('Y-m-d H:i:s')]);
    }

    /** @return array{codigo:int,razon_social:string,cuit:string}|null */
    private function clientePorCuit(string $cuit): ?array
    {
        if ($cuit === '') {
            return null;
        }
        $st = $this->pdo->prepare('SELECT codigo, razon_social, cuit FROM clientes WHERE REPLACE(cuit, \'-\', \'\') = ? AND activo = 1 ORDER BY codigo LIMIT 1');
        $st->execute([$cuit]);
        $r = $st->fetch();
        return $r ? ['codigo' => (int) $r['codigo'], 'razon_social' => (string) $r['razon_social'], 'cuit' => preg_replace('/\D/', '', (string) $r['cuit']) ?? ''] : null;
    }

    /** @return array{codigo:int,razon_social:string,cuit:string}|null */
    private function clientePorCodigo(int $codigo): ?array
    {
        $st = $this->pdo->prepare('SELECT codigo, razon_social, cuit FROM clientes WHERE codigo = ?');
        $st->execute([$codigo]);
        $r = $st->fetch();
        return $r ? ['codigo' => (int) $r['codigo'], 'razon_social' => (string) $r['razon_social'], 'cuit' => preg_replace('/\D/', '', (string) $r['cuit']) ?? ''] : null;
    }

    // ---------------------------------------------------------------- conciliar

    /**
     * Concilia un renglón con uno o varios movimientos del sistema: tienen que sumar lo mismo que el renglón.
     * @param string[] $claves «origen:id»
     * @return array{ok:bool,error?:string}
     */
    public function conciliar(int $movId, array $claves, int $usuarioId): array
    {
        $claves = array_values(array_unique(array_filter(array_map('strval', $claves))));
        if ($claves === []) {
            return ['ok' => false, 'error' => 'Elegí al menos un movimiento del sistema.'];
        }
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM conciliaciones_movs WHERE id = ? FOR UPDATE');
            $st->execute([$movId]);
            $m = $st->fetch();
            if (!$m) {
                throw new \DomainException('No se encontró ese renglón del extracto.');
            }
            if ($m['estado'] !== 'P') {
                throw new \DomainException('Ese renglón ya está conciliado o marcado.');
            }
            $f = (string) $m['fecha'];
            $todos = $this->delSistema((int) $m['cuenta_id'], date('Y-m-d', strtotime("{$f} -120 days")), date('Y-m-d', strtotime("{$f} +120 days")));
            $suma = 0.0;
            $elegidos = [];
            foreach ($claves as $k) {
                if (!isset($todos[$k])) {
                    throw new \DomainException('Uno de los movimientos elegidos ya está conciliado o no existe: volvé a elegir.');
                }
                $elegidos[] = $todos[$k];
                $suma = round($suma + $todos[$k]['importe'], 2);
            }
            if (abs($suma - (float) $m['importe']) >= 0.01) {
                throw new \DomainException('Lo elegido suma $ ' . number_format($suma, 2, ',', '.') . ' y el renglón del banco es de $ ' . number_format((float) $m['importe'], 2, ',', '.') . '.');
            }
            $ins = $this->pdo->prepare('INSERT INTO conciliaciones_vinculos (mov_id, origen, origen_id, importe) VALUES (?, ?, ?, ?)');
            foreach ($elegidos as $e) {
                try {
                    $ins->execute([$movId, $e['origen'], $e['id'], $e['importe']]);
                } catch (\PDOException $ex) {
                    if ($ex->getCode() === '23000') {
                        throw new \DomainException('Ese movimiento del sistema ya se concilió con otro renglón.');
                    }
                    throw $ex;
                }
            }
            $this->pdo->prepare("UPDATE conciliaciones_movs SET estado = 'C', categoria = '', usuario_id = ?, conciliado_en = ? WHERE id = ?")
                ->execute([$usuarioId ?: null, date('Y-m-d H:i:s'), $movId]);
            // una transferencia de un cliente: se recuerda quién la manda
            $clientes = array_values(array_unique(array_filter(array_map(static fn ($e) => (int) $e['cliente'], $elegidos))));
            if ((float) $m['importe'] > 0 && count($clientes) === 1 && $m['cuit'] === '') {
                $this->recordar((string) $m['descripcion'], '', $clientes[0]);
            }
            $this->pdo->commit();
        } catch (\DomainException $e) {
            $this->pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['ok' => true];
    }

    /**
     * Marca un renglón como gasto del banco (categoría) o «no va» (ignorar). Lo elegido se recuerda para la misma descripción (D-204).
     * @return array{ok:bool,error?:string}
     */
    public function marcar(int $movId, string $categoria, int $usuarioId, string $nota = ''): array
    {
        $ignorar = $categoria === 'ignorar';
        if (!$ignorar && !isset(Emparejador::CATEGORIAS[$categoria])) {
            return ['ok' => false, 'error' => 'Elegí qué es ese movimiento.'];
        }
        $st = $this->pdo->prepare("UPDATE conciliaciones_movs SET estado = ?, categoria = ?, nota = ?, usuario_id = ?, conciliado_en = ? WHERE id = ? AND estado = 'P'");
        $st->execute([$ignorar ? 'I' : 'G', $ignorar ? '' : $categoria, mb_substr(trim($nota), 0, 160), $usuarioId ?: null, date('Y-m-d H:i:s'), $movId]);
        if ($st->rowCount() === 0) {
            return ['ok' => false, 'error' => 'Ese renglón ya está conciliado o marcado.'];
        }
        $d = $this->pdo->prepare('SELECT descripcion FROM conciliaciones_movs WHERE id = ?');
        $d->execute([$movId]);
        $this->recordar((string) $d->fetchColumn(), $categoria, null);
        return ['ok' => true];
    }

    /** Vuelve el renglón a pendiente (suelta lo conciliado). */
    public function deshacer(int $movId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM conciliaciones_vinculos WHERE mov_id = ?')->execute([$movId]);
            $st = $this->pdo->prepare("UPDATE conciliaciones_movs SET estado = 'P', categoria = '', nota = '', usuario_id = NULL, conciliado_en = NULL WHERE id = ?");
            $st->execute([$movId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $st->rowCount() > 0;
    }

    /** Confirma todas las propuestas seguras del extracto (movimiento del sistema único, gasto reconocido o recordado). @return array{conciliados:int,gastos:int} */
    public function confirmarSeguras(int $conciliacionId, int $usuarioId): array
    {
        $n = ['conciliados' => 0, 'gastos' => 0];
        foreach ($this->propuestas($conciliacionId) as $id => $p) {
            if (empty($p['segura'])) {
                continue;
            }
            if ($p['tipo'] === 'sistema' && $this->conciliar($id, $p['claves'], $usuarioId)['ok']) {
                $n['conciliados']++;
            } elseif (in_array($p['tipo'], ['gasto', 'ignorar'], true) && $this->marcar($id, (string) $p['categoria'], $usuarioId)['ok']) {
                $n['gastos']++;
            }
        }
        return $n;
    }

    /** @return array<string,mixed>|null el renglón */
    public function renglon(int $movId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM conciliaciones_movs WHERE id = ?');
        $st->execute([$movId]);
        $r = $st->fetch();
        return $r ?: null;
    }

    /**
     * Para elegir a mano: los movimientos del sistema del mismo sentido, sin conciliar, cerca de la fecha del renglón, primero los más parecidos.
     * @return array<int,array<string,mixed>>
     */
    public function paraElegir(int $movId, int $dias = 45): array
    {
        $m = $this->renglon($movId);
        if ($m === null) {
            return [];
        }
        $f = (string) $m['fecha'];
        $c = $this->delSistema((int) $m['cuenta_id'], date('Y-m-d', strtotime("{$f} -{$dias} days")), date('Y-m-d', strtotime("{$f} +{$dias} days")));
        $c = array_values(array_filter($c, static fn ($x) => ($x['importe'] > 0) === ((float) $m['importe'] > 0)));
        $mov = ['fecha' => $f, 'importe' => (float) $m['importe'], 'descripcion' => (string) $m['descripcion'], 'cuit' => (string) $m['cuit']];
        foreach ($c as &$x) {
            $x['puntaje'] = Emparejador::puntaje($mov, $x);
            $x['dias'] = abs((int) round(((int) strtotime($f) - (int) strtotime($x['fecha'])) / 86400));
        }
        unset($x);
        usort($c, static fn ($a, $b) => $b['puntaje'] <=> $a['puntaje'] ?: $a['dias'] <=> $b['dias']);
        return $c;
    }

    // ---------------------------------------------------------------- resumen

    /**
     * Totales del extracto: lo conciliado, los gastos del banco por categoría, lo pendiente y lo que está en el sistema y no apareció en el banco.
     * @param string[] $propuestos movimientos del sistema ya propuestos para un renglón (no se cuentan como «no está en el banco»)
     * @return array<string,mixed>
     */
    public function resumen(int $conciliacionId, array $propuestos = []): array
    {
        $c = $this->extracto($conciliacionId);
        $movs = $this->renglones($conciliacionId);
        $r = ['entradas' => 0.0, 'salidas' => 0.0, 'por_estado' => [], 'gastos' => [], 'sin_banco' => []];
        foreach (self::ESTADOS as $k => $t) {
            $r['por_estado'][$k] = ['cantidad' => 0, 'importe' => 0.0];
        }
        foreach ($movs as $m) {
            $i = (float) $m['importe'];
            $r[$i > 0 ? 'entradas' : 'salidas'] = round($r[$i > 0 ? 'entradas' : 'salidas'] + $i, 2);
            $r['por_estado'][$m['estado']]['cantidad']++;
            $r['por_estado'][$m['estado']]['importe'] = round($r['por_estado'][$m['estado']]['importe'] + $i, 2);
            if ($m['estado'] === 'G') {
                $r['gastos'][$m['categoria']] = round(($r['gastos'][$m['categoria']] ?? 0) + $i, 2);
            }
        }
        if ($c !== null && $c['desde'] !== null) {
            // en el sistema y no en el banco: del período del extracto, sin conciliar (pueden estar en el extracto del mes que viene)
            $r['sin_banco'] = array_values(array_diff_key($this->delSistema((int) $c['cuenta_id'], (string) $c['desde'], (string) $c['hasta']), array_flip($propuestos)));
        }
        return $r;
    }
}
