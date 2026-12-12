<?php
declare(strict_types=1);

namespace App\Modules\MercadoPago;

use App\Core\Db;
use App\Modules\Comprobantes\ComprobantesService;
use App\Modules\CuentaCorriente\CuentaCorrienteService;
use PDO;

/**
 * Datos de ejemplo para mostrar «Cobros de Mercado Pago sin asignar» (0.85.0) a un cliente. Ver docs/demo-cobros-mercadopago.md.
 * Lo usan bin/demo-cobros-mp.php (consola) y los botones «Preparar la demo» / «Limpiar la demo» de la bandeja (0.86.1, D-227: el hosting no tiene SSH).
 *
 * Clientes 99751 JUAN MERCERIA (debe 30.000 + 70.000), 99753 ANA TEXTIL SRL (45.500, CUIT 30-71111115-4) y 99754 LUCAS MODAS (12.000)
 * (códigos y CUIT sin el dígito 2: el recorrido general busca «E2E» y el listado también compara los números del texto con el código).
 * La deuda son presupuestos a cuenta corriente (PR: comprobante interno, nunca va a ARCA ni al IVA), así la demo no toca nada fiscal.
 * Preparar otra vez deja todo como al principio: anula los recibos de esos clientes, borra los ingresos simulados, sus asignaciones,
 * las propuestas de la IA y la memoria de pagadores de esos clientes. Limpiar hace lo mismo y deja los tres clientes inactivos.
 *
 * DECISIÓN D-227 (Claude, a confirmar por Hernán): un código de la demo que ya existe y no es de la demo (domicilio distinto de «DEMO») frena todo,
 * sin tocar nada: nunca se pisa un cliente real.
 */
final class DemoCobros
{
    /** codigo => [razón social, CUIT o null, importes de la deuda] */
    public const CLIENTES = [
        99751 => ['JUAN MERCERIA', null, [30000, 70000]],
        99753 => ['ANA TEXTIL SRL', 30711111154, [45500]],
        99754 => ['LUCAS MODAS', null, [12000]],
    ];

    /** Marca de los clientes de la demo (domicilio y localidad). */
    public const MARCA = 'DEMO';

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    /** Códigos de la demo que ya usa un cliente que no es de la demo. @return array<int,string> codigo => razón social */
    public function ocupados(): array
    {
        $st = $this->pdo->query('SELECT codigo, razon_social, domicilio FROM clientes WHERE codigo IN (' . $this->codigos() . ')');
        $ocupados = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (trim((string) $c['domicilio']) !== self::MARCA) {
                $ocupados[(int) $c['codigo']] = trim((string) $c['razon_social']);
            }
        }
        return $ocupados;
    }

    /**
     * Crea (o deja como al principio) los tres clientes de la demo con su deuda.
     * @return array{ok:bool,error?:string,deudas?:array<string,float>}
     */
    public function preparar(int $usuario): array
    {
        if (($e = $this->frenar()) !== null) {
            return ['ok' => false, 'error' => $e];
        }
        if (($e = $this->reiniciar($usuario)) !== null) {
            return ['ok' => false, 'error' => $e];
        }
        $suc = (int) $this->pdo->query('SELECT codigo FROM sucursales WHERE prefijo > 0 ORDER BY codigo LIMIT 1')->fetchColumn();
        if ($suc === 0) {
            return ['ok' => false, 'error' => 'No hay sucursales: cargá una en Tablas → Sucursales.'];
        }
        $svc = new ComprobantesService();
        foreach (self::CLIENTES as $cod => [$nombre, $cuit, $importes]) {
            $this->pdo->prepare('INSERT INTO clientes (codigo, razon_social, domicilio, localidad, iva, cuit, forma_pago, activo) VALUES (?, ?, ?, ?, ?, ?, 2, 1)
                ON DUPLICATE KEY UPDATE razon_social = VALUES(razon_social), cuit = VALUES(cuit), activo = 1')
                ->execute([$cod, $nombre, self::MARCA, self::MARCA, $cuit !== null ? 7 : 3, $cuit]);
            // la deuda de una demo anterior (0.85.0) con el CUIT viejo de ANA: el recorrido general busca «E2E» y el listado compara el CUIT con el «2»
            $this->pdo->prepare("UPDATE subdiario SET cuit_cliente = ? WHERE cliente = ? AND tipo = 'PR'")->execute([$cuit, $cod]);
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM ctact WHERE cliente = ? AND tipo = 'PR'");
            $st->execute([$cod]);
            if ((int) $st->fetchColumn() > 0) {
                continue;
            }
            foreach ($importes as $i => $imp) {
                $r = $svc->armar(['tipo' => 'PR', 'cliente' => (string) $cod, 'sucursal' => (string) $suc, 'forma_pago' => '2',
                    'items' => [['articulo' => '', 'descripcion' => 'Mercadería (demo ' . ($i + 1) . ')', 'cantidad' => '1',
                        'precio' => number_format($imp, 2, ',', ''), 'alicuota' => '21']]], true);
                if (!$r['ok']) {
                    return ['ok' => false, 'error' => "No se pudo armar la deuda de {$nombre}: " . implode(' ', array_map('strval', (array) $r['errores']))];
                }
                $svc->emitir($r['cbte'], bin2hex(random_bytes(16)), $usuario);
            }
        }
        return ['ok' => true, 'deudas' => $this->deudas()];
    }

    /**
     * Después de la demo: anula lo cobrado, borra lo simulado y deja inactivos los clientes de la demo (no aparecen en buscadores, el kiosco ni la bandeja).
     * @return array{ok:bool,error?:string}
     */
    public function limpiar(int $usuario): array
    {
        if (($e = $this->frenar()) !== null) {
            return ['ok' => false, 'error' => $e];
        }
        if (($e = $this->reiniciar($usuario)) !== null) {
            return ['ok' => false, 'error' => $e];
        }
        $this->pdo->exec('UPDATE clientes SET activo = 0 WHERE codigo IN (' . $this->codigos() . ')');
        return ['ok' => true];
    }

    /** Lo que debe cada cliente de la demo. @return array<string,float> razón social => saldo */
    public function deudas(): array
    {
        $st = $this->pdo->prepare('SELECT COALESCE(SUM(IF(tico < 7, saldo, -saldo)), 0) FROM ctact WHERE cliente = ? AND saldo > 0.004');
        $out = [];
        foreach (self::CLIENTES as $cod => [$nombre]) {
            $st->execute([$cod]);
            $out[$nombre] = round((float) $st->fetchColumn(), 2);
        }
        return $out;
    }

    private function frenar(): ?string
    {
        $ocupados = $this->ocupados();
        if ($ocupados === []) {
            return null;
        }
        $lista = implode(', ', array_map(static fn (int $c, string $n) => "{$c} ({$n})", array_keys($ocupados), $ocupados));
        return 'La demo usa los códigos de cliente 99751, 99753 y 99754, y acá ya hay clientes reales con ' . (count($ocupados) === 1 ? 'uno de ellos' : 'esos códigos')
            . ": {$lista}. No se tocó nada.";
    }

    /** Lo de una demo anterior: recibos anulados (la deuda vuelve), ingresos simulados, asignaciones, propuestas de la IA y memoria de pagadores. */
    private function reiniciar(int $usuario): ?string
    {
        $cc = new CuentaCorrienteService();
        foreach ($this->pdo->query('SELECT id FROM cobra WHERE cliente IN (' . $this->codigos() . ") AND estado <> 'A' ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $r = $cc->anularRecibo((int) $id, $usuario);
            if (!$r['ok']) {
                return "No se pudo anular el recibo {$id}: " . ($r['error'] ?? 'error desconocido') . '.';
            }
        }
        $this->pdo->exec("DELETE a FROM mp_asignaciones a JOIN mp_ingresos i ON i.id = a.ingreso_id WHERE i.modo = 'S'");
        $this->pdo->exec("DELETE p FROM mp_ia_propuestas p JOIN mp_ingresos i ON i.id = p.ingreso_id WHERE i.modo = 'S'");
        $this->pdo->exec("DELETE FROM mp_ingresos WHERE modo = 'S'");
        $this->pdo->exec('DELETE FROM mp_pagadores WHERE cliente IN (' . $this->codigos() . ')');
        return null;
    }

    private function codigos(): string
    {
        return implode(',', array_map('intval', array_keys(self::CLIENTES)));
    }
}
