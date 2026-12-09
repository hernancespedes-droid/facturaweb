<?php
declare(strict_types=1);

namespace App\Modules\Compras;

use App\Core\Db;
use App\Core\Valida;
use PDO;

/**
 * Gasto rápido (0.83.0): sueldos, alquiler, servicios… en cuatro datos (qué, cuánto, cuándo y de dónde salió la plata), sin proveedor ni comprobante.
 * Es una compra tipo GS de siempre: suma a los centros, al tablero y a la caja; armar()/grabar() pasan por ComprasService.
 *
 * DECISIÓN D-214: el proveedor es optativo; sin él queda «a quién» como texto libre (Franco, el dueño del local) y la compra va con proveedor_id NULL.
 * DECISIÓN D-215: cada concepto puede traer su centro de costos (conceptos_gasto.centro_id, se elige en Centros de costos y conceptos); sin centro, General.
 * DECISIÓN D-216: «Se repite todos los meses» deja un gasto fijo (gastos_fijos) que se sugiere cada mes hasta que se cargue (uno por mes) o se deje de repetir.
 *   El importe que se propone es el último cargado.
 * DECISIÓN D-217: las sugerencias (qué concepto es según lo que se escribe, a quién se le pagó y cuánto la última vez) son reglas y memoria de lo cargado,
 *   no IA: no consumen lecturas. La IA (leer la foto del ticket) solo aparece con lecturas de IA contratadas; si no, se muestra como invitación.
 */
final class GastoRapidoService
{
    /** De dónde sale la plata: E caja (egreso del turno), T banco (lo levanta la conciliación), M Mercado Pago, O otro medio. */
    public const ORIGENES = ['E' => 'De la caja', 'T' => 'Del banco', 'M' => 'De Mercado Pago', 'O' => 'Otro'];
    public const ORIGENES_AYUDA = ['E' => 'Efectivo: sale de tu turno', 'T' => 'Transferencia o débito', 'M' => 'Pagaste con la cuenta', 'O' => 'Tarjeta, cheque…'];

    /**
     * Palabras que llevan a un concepto, por la raíz del nombre del concepto (los conceptos se pueden renombrar: se busca la raíz dentro del nombre).
     * @var array<string,string[]>
     */
    public const PALABRAS = [
        'sueldo' => ['sueldo', 'sueldos', 'salario', 'aguinaldo', 'sac', 'vacaciones', 'jornal', 'quincena', 'empleado', 'empleada', 'cargas sociales', 'f931', '931', 'sindicato', 'art', 'liquidacion', 'adelanto', 'vale', 'premio', 'horas extra'],
        'alquiler' => ['alquiler', 'alquileres', 'expensas', 'expensa', 'local', 'deposito alquiler', 'cochera', 'galpon'],
        'servicio' => ['luz', 'edesur', 'edenor', 'epec', 'electricidad', 'gas', 'metrogas', 'naturgy', 'camuzzi', 'agua', 'aysa', 'internet', 'wifi', 'telefono', 'celular',
            'fibertel', 'movistar', 'claro', 'personal', 'telecentro', 'telecom', 'cable', 'directv', 'abono'],
        'honorario' => ['contador', 'contadora', 'abogado', 'abogada', 'escribano', 'escribania', 'honorarios', 'gestor', 'gestoria', 'estudio contable', 'asesor', 'sistema', 'soporte'],
        'flete' => ['flete', 'fletes', 'envio', 'envios', 'correo', 'andreani', 'oca', 'encomienda', 'transporte', 'cadete', 'moto', 'mensajeria', 'rappi'],
        'publicidad' => ['publicidad', 'facebook', 'instagram', 'google', 'ads', 'folleto', 'folletos', 'cartel', 'volantes', 'diseño', 'marketing', 'radio', 'diario'],
        'mantenimiento' => ['arreglo', 'reparacion', 'plomero', 'electricista', 'pintura', 'pintor', 'mantenimiento', 'cerrajero', 'gasista', 'albañil', 'service', 'limpieza'],
        'impuesto' => ['impuesto', 'impuestos', 'arba', 'agip', 'iibb', 'ingresos brutos', 'monotributo', 'autonomos', 'municipal', 'abl', 'tasa', 'tasas', 'seguridad e higiene',
            'ganancias', 'iva', 'afip', 'arca', 'patente', 'inmobiliario', 'multa', 'plan de pagos'],
        'banc' => ['banco', 'comision', 'comisiones', 'mantenimiento de cuenta', 'chequera', 'interes', 'intereses', 'debito bancario', 'tarjeta'],
        'librer' => ['libreria', 'papel', 'resma', 'toner', 'tinta', 'birome', 'cuaderno', 'oficina', 'fotocopias', 'impresiones', 'bolsas'],
        'combustible' => ['nafta', 'combustible', 'gasoil', 'gnc', 'peaje', 'estacionamiento', 'uber', 'taxi', 'remis', 'colectivo', 'sube', 'viatico', 'viaticos'],
        'mercader' => ['mercaderia', 'mercaderias', 'reventa', 'reposicion'],
        'insumo' => ['insumo', 'insumos', 'materia prima', 'materiales'],
    ];

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Db::pdo();
    }

    /**
     * Valida y calcula: arma la entrada de ComprasService::armar (gasto sin comprobante sin proveedor). No graba nada.
     * @param array<string,mixed> $d
     * @return array{ok:bool,errores:array<string,string>,compra?:array<string,mixed>}
     */
    public function armar(array $d): array
    {
        $e = [];
        $cs = new CentrosService();
        $conceptos = $cs->conceptos(true);
        $concepto = (int) ($d['concepto_id'] ?? 0);
        if (!isset($conceptos[$concepto])) {
            $e['concepto_id'] = 'Elegí qué pagaste (sueldos, alquiler, luz…).';
            $concepto = 0;
        }
        $origen = (string) ($d['origen'] ?? '');
        if (!isset(self::ORIGENES[$origen])) {
            $e['origen'] = 'Elegí de dónde salió la plata.';
            $origen = 'O';
        }
        $centro = (int) ($d['centro_id'] ?? 0);
        if ($centro <= 0) {
            $centro = (int) ($conceptos[$concepto]['centro_id'] ?? 0) ?: $cs->general();
        }
        $entrada = [
            'gasto_rapido' => '1', 'tipo' => 'GS', 'proveedor' => (int) ($d['proveedor'] ?? 0), 'a_quien' => (string) ($d['a_quien'] ?? ''),
            'fecha' => (string) ($d['fecha'] ?? ''), 'importe' => (string) ($d['importe'] ?? ''), 'concepto_id' => $concepto ?: $cs->conceptoPorOmision(),
            'centro_id' => $centro, 'forma' => $origen === 'E' ? 'E' : 'O', 'medio' => $origen, 'observaciones' => (string) ($d['detalle'] ?? ''),
            'gasto_fijo_id' => (int) ($d['gasto_fijo_id'] ?? 0),
        ];
        $a = (new ComprasService())->armar($entrada);
        $mapa = ['observaciones' => 'detalle', 'rep' => 'centro_id'];
        foreach ($a['errores'] as $k => $msg) {
            $e[$mapa[$k] ?? $k] ??= $msg;
        }
        if (mb_strlen(trim((string) ($d['a_quien'] ?? ''))) > 80) {
            $e['a_quien'] = 'Hasta 80 letras.';
        }
        if (isset($e['importe']) && trim((string) ($d['importe'] ?? '')) === '') {
            $e['importe'] = '¿Cuánto pagaste?';
        }
        return ['ok' => $e === [], 'errores' => $e, 'compra' => $a['compra'] + ['origen' => $origen]];
    }

    /**
     * Graba el gasto y, si se pidió, lo deja como gasto fijo del mes que viene (o actualiza el fijo del que salió).
     * @param array<string,mixed> $c lo que devolvió armar()
     * @return array{ok:bool,error?:string,id?:int,repetida?:bool,fijo?:int}
     */
    public function grabar(array $c, int $usuarioId, ?string $operacion, array $archivos = [], bool $repetir = false): array
    {
        $g = (new ComprasService())->grabar($c, $usuarioId, $operacion, $archivos);
        if (!$g['ok'] || !empty($g['repetida'])) {
            return $g;
        }
        $fijo = $c['gasto_fijo_id'] ?? null;
        $r0 = $c['reparto'][0] ?? ['concepto_id' => 0, 'centro_id' => null];
        if ($fijo !== null) {
            $this->pdo->prepare('UPDATE gastos_fijos SET importe = ?, origen = ?, activo = 1, actualizado_en = NOW() WHERE id = ?')->execute([$c['total'], $c['origen'], $fijo]);
        } elseif ($repetir) {
            $st = $this->pdo->prepare('SELECT id FROM gastos_fijos WHERE concepto_id = ? AND a_quien = ? AND COALESCE(proveedor_id, 0) = ? ORDER BY activo DESC, id LIMIT 1');
            $st->execute([$r0['concepto_id'], $c['a_quien'], (int) ($c['proveedor_id'] ?? 0)]);
            $ya = $st->fetchColumn();
            if ($ya !== false) {
                $fijo = (int) $ya;
                $this->pdo->prepare('UPDATE gastos_fijos SET centro_id = ?, detalle = ?, importe = ?, origen = ?, activo = 1, actualizado_en = NOW() WHERE id = ?')
                    ->execute([$r0['centro_id'], $c['observaciones'], $c['total'], $c['origen'], $fijo]);
            } else {
                $this->pdo->prepare('INSERT INTO gastos_fijos (concepto_id, centro_id, proveedor_id, a_quien, detalle, importe, origen, usuario_id, creado_en, actualizado_en)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')
                    ->execute([$r0['concepto_id'], $r0['centro_id'], $c['proveedor_id'] ?? null, $c['a_quien'], $c['observaciones'], $c['total'], $c['origen'], $usuarioId ?: null]);
                $fijo = (int) $this->pdo->lastInsertId();
            }
        }
        if ($fijo !== null) {
            $this->pdo->prepare('UPDATE compras SET gasto_fijo_id = ? WHERE id = ?')->execute([$fijo, $g['id']]);
            $g['fijo'] = $fijo;
        }
        return $g;
    }

    /**
     * Gastos fijos activos que todavía no se cargaron en el mes (los que se sugieren).
     * @return array<int,array<string,mixed>>
     */
    public function pendientes(string $periodo): array
    {
        if (!CentrosService::periodoValido($periodo)) {
            $periodo = date('Y-m');
        }
        $desde = $periodo . '-01';
        $hasta = date('Y-m-t', strtotime($desde));
        $st = $this->pdo->prepare("SELECT f.*, cg.nombre AS concepto, p.razon_social AS proveedor
            FROM gastos_fijos f JOIN conceptos_gasto cg ON cg.id = f.concepto_id LEFT JOIN proveedores p ON p.id = f.proveedor_id
            WHERE f.activo = 1 AND NOT EXISTS (SELECT 1 FROM compras c WHERE c.gasto_fijo_id = f.id AND c.estado = 'V' AND c.fecha BETWEEN ? AND ?)
            ORDER BY cg.nombre, f.a_quien");
        $st->execute([$desde, $hasta]);
        return $st->fetchAll();
    }

    /** @return array<int,array<string,mixed>> todos los gastos fijos activos, con la fecha del último cargado */
    public function fijos(): array
    {
        return $this->pdo->query("SELECT f.*, cg.nombre AS concepto, p.razon_social AS proveedor,
                (SELECT MAX(c.fecha) FROM compras c WHERE c.gasto_fijo_id = f.id AND c.estado = 'V') AS ultimo
            FROM gastos_fijos f JOIN conceptos_gasto cg ON cg.id = f.concepto_id LEFT JOIN proveedores p ON p.id = f.proveedor_id
            WHERE f.activo = 1 ORDER BY cg.nombre, f.a_quien")->fetchAll();
    }

    public function dejarDeRepetir(int $id): bool
    {
        $st = $this->pdo->prepare('UPDATE gastos_fijos SET activo = 0, actualizado_en = NOW() WHERE id = ? AND activo = 1');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /** @return array<string,mixed>|null */
    public function fijo(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT f.*, p.razon_social AS proveedor FROM gastos_fijos f LEFT JOIN proveedores p ON p.id = f.proveedor_id WHERE f.id = ?');
        $st->execute([$id]);
        $f = $st->fetch();
        return $f ?: null;
    }

    /**
     * Lo que se recuerda de los gastos sin comprobante cargados (los últimos 300): a quién, qué se escribió, concepto, centro, importe, fecha y de dónde salió.
     * La pantalla lo usa para completar sola (D-217). Uno por «a quién + concepto», el más reciente.
     * @return array<int,array<string,mixed>>
     */
    public function recordados(): array
    {
        $st = $this->pdo->query("SELECT c.id, c.a_quien, c.observaciones, c.total, c.fecha, c.proveedor_id, p.razon_social AS proveedor, r.concepto_id, r.centro_id,
                (SELECT g.medio FROM compras_pagos g WHERE g.compra_id = c.id ORDER BY g.id LIMIT 1) AS medio
            FROM compras c JOIN compras_reparto r ON r.compra_id = c.id AND r.id = (SELECT MIN(r2.id) FROM compras_reparto r2 WHERE r2.compra_id = c.id)
            LEFT JOIN proveedores p ON p.id = c.proveedor_id
            WHERE c.tipo = 'GS' AND c.estado = 'V' ORDER BY c.fecha DESC, c.id DESC LIMIT 300");
        $out = [];
        foreach ($st->fetchAll() as $x) {
            $quien = (string) ($x['a_quien'] !== '' ? $x['a_quien'] : ($x['proveedor'] ?? ''));
            $k = mb_strtolower($quien) . '|' . $x['concepto_id'] . '|' . ($quien === '' ? mb_strtolower((string) $x['observaciones']) : '');
            if (isset($out[$k])) {
                continue;
            }
            $out[$k] = ['quien' => $quien, 'a_quien' => (string) $x['a_quien'], 'proveedor' => $x['proveedor_id'] !== null ? (int) $x['proveedor_id'] : null,
                'detalle' => (string) $x['observaciones'], 'concepto' => (int) $x['concepto_id'], 'centro' => (int) $x['centro_id'], 'importe' => (float) $x['total'],
                'fecha' => (string) $x['fecha'], 'origen' => (string) ($x['medio'] ?? 'O')];
        }
        return array_values($out);
    }

    /** @return array<int,array<string,mixed>> los últimos gastos sin comprobante cargados (para «Lo último que anotaste») */
    public function ultimos(int $n = 6): array
    {
        $st = $this->pdo->prepare("SELECT c.id, c.fecha, c.total, c.estado, c.observaciones, " . ComprasService::SQL_NOMBRE . " AS quien,
                (SELECT cg.nombre FROM compras_reparto r JOIN conceptos_gasto cg ON cg.id = r.concepto_id WHERE r.compra_id = c.id ORDER BY r.id LIMIT 1) AS concepto,
                (SELECT g.medio FROM compras_pagos g WHERE g.compra_id = c.id ORDER BY g.id LIMIT 1) AS medio
            FROM compras c LEFT JOIN proveedores p ON p.id = c.proveedor_id WHERE c.tipo = 'GS' ORDER BY c.creado_en DESC, c.id DESC LIMIT " . max(1, min(50, $n)));
        $st->execute();
        return $st->fetchAll();
    }

    /**
     * Qué concepto corresponde a un texto («sueldo de Franco» → Sueldos y cargas sociales), con las PALABRAS y los nombres de los conceptos.
     * La pantalla hace lo mismo en el navegador (gasto-rapido.js); esto queda para las pruebas y para quien lo necesite en el servidor.
     */
    public static function conceptoPara(string $texto, array $conceptos): ?int
    {
        $t = ' ' . self::normalizar($texto) . ' ';
        if (trim($t) === '') {
            return null;
        }
        $mejor = null;
        $largo = 0;
        foreach ($conceptos as $id => $c) {
            $nombre = self::normalizar((string) $c['nombre']);
            $palabras = [];
            foreach (self::PALABRAS as $raiz => $lista) {
                if (str_contains($nombre, $raiz)) {
                    $palabras = array_merge($palabras, $lista);
                }
            }
            foreach (preg_split('/[^a-z0-9]+/', $nombre) ?: [] as $w) {
                if (strlen($w) >= 4) {
                    $palabras[] = $w;
                }
            }
            foreach ($palabras as $p) {
                $p = self::normalizar($p);
                if ($p !== '' && str_contains($t, ' ' . $p . ' ') && strlen($p) > $largo) {
                    $mejor = (int) $id;
                    $largo = strlen($p);
                }
            }
        }
        return $mejor;
    }

    public static function normalizar(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /** Fecha dd/mm/aaaa válida para el formulario (o hoy). */
    public static function fechaForm(string $f): string
    {
        $v = Valida::fecha($f);
        return $v === null ? date('d/m/Y') : date('d/m/Y', strtotime($v));
    }
}
