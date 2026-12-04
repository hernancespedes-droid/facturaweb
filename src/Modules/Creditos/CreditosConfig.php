<?php
declare(strict_types=1);

namespace App\Modules\Creditos;

use App\Core\Db;
use App\Core\Valida;
use App\Modules\Configuracion\Configuracion;

/**
 * Configuración de Créditos personales (Créditos → Configuración): claves «creditos.*» de la tabla configuracion, fuera de la lista general.
 * Cada instalación elige sus opciones (D-175: se vende como módulo y cada comercio decide); acá están los valores por omisión.
 */
final class CreditosConfig
{
    /** clave => [valor por omisión, descripción, tipo: opcion|importe|porcentaje|entero|si_no|texto, opciones] */
    public const CAMPOS = [
        // Cálculo (D-176)
        'reparto' => ['frances', 'Cómo se reparte el interés entre las cuotas (para quitas y para el límite)', 'opcion', ['frances' => 'Francés con la tasa del crédito (más interés en las primeras cuotas)', 'lineal' => 'Lineal (el mismo interés en cada cuota)']],
        'redondeo' => ['1', 'Redondeo del valor de la cuota (la diferencia va a la última)', 'opcion', ['0' => 'Sin redondeo (centavos)', '1' => 'A $ 1', '10' => 'A $ 10', '100' => 'A $ 100']],
        'domingo_lunes' => ['1', 'Si un vencimiento cae domingo, pasa al lunes', 'si_no', []],
        'texto_financiacion' => ['Financiación en {cuotas} cuotas {frecuencia}', 'Descripción del renglón de financiación en la factura ({cuotas}, {frecuencia}, {plan})', 'texto', []],
        // Límite (D-180)
        'limite_metodo' => ['fijo', 'Cómo se calcula el límite de crédito', 'opcion', ['fijo' => 'Monto fijo por cliente', 'cuota' => 'Capacidad de cuota (% del ingreso)', 'ambos' => 'Los dos (rige el menor)']],
        'limite_omision' => ['0', 'Límite para los clientes sin límite propio (0 = no se les otorga crédito hasta asignarles uno)', 'importe', []],
        'cuota_ingreso' => ['30', 'Capacidad de cuota: % máximo del ingreso mensual que pueden sumar las cuotas', 'porcentaje', []],
        'limite_consume' => ['capital', 'Qué consume el límite', 'opcion', ['capital' => 'El capital que falta pagar', 'total' => 'El total de las cuotas que faltan (con intereses)']],
        'max_abiertos' => ['0', 'Créditos abiertos a la vez por cliente (0 = sin tope)', 'entero', []],
        // Garantes (D-181)
        'tope_garantias' => ['0', 'Créditos vigentes que puede garantizar una misma persona (0 = sin tope)', 'entero', []],
        // Facturación de intereses (D-183) — la opción por cuota llega con la entrega B
        'facturacion_intereses' => ['venta', 'Cómo se facturan los intereses', 'opcion', ['venta' => 'Todo en la venta: la factura lleva el renglón de financiación']],
        // BCRA (D-184)
        'bcra_inscripto' => ['0', 'Inscripto en el registro de proveedores no financieros de crédito del BCRA', 'si_no', []],
        'bcra_numero' => ['', 'Número de inscripción en el BCRA (sale en el contrato)', 'texto', []],
        'jurisdiccion' => ['', 'Tribunales para el contrato (por omisión, los del domicilio del cliente, art. 36 Ley 24.240)', 'texto', []],
        'clausula' => ['', 'Cláusula adicional del contrato (hasta 255 letras)', 'texto', []],
    ];

    public static function valor(string $campo): string
    {
        $v = Configuracion::valor('creditos.' . $campo);
        return $v ?? (string) (self::CAMPOS[$campo][0] ?? '');
    }

    public static function numero(string $campo): float
    {
        return (float) self::valor($campo);
    }

    public static function activo(string $campo): bool
    {
        return self::valor($campo) === '1';
    }

    /** @return array<string,string> todos los valores */
    public static function todo(): array
    {
        $out = [];
        foreach (array_keys(self::CAMPOS) as $c) {
            $out[$c] = self::valor($c);
        }
        return $out;
    }

    /**
     * Valida y guarda. Los importes se escriben con la máscara de miles (1.500.000,50).
     * @param array<string,mixed> $in @return array<string,string> errores por campo (vacío = guardado)
     */
    public static function guardar(array $in, ?int $usuarioId): array
    {
        $err = [];
        $nuevos = [];
        foreach (self::CAMPOS as $c => [$omision, $desc, $tipo, $opciones]) {
            if (!array_key_exists($c, $in) && $tipo !== 'si_no') {
                continue;
            }
            $v = trim((string) ($in[$c] ?? ''));
            switch ($tipo) {
                case 'opcion':
                    if (!array_key_exists($v, $opciones)) {
                        $err[$c] = 'Elegí una de las opciones.';
                    }
                    break;
                case 'si_no':
                    $v = $v === '1' ? '1' : '0';
                    break;
                case 'importe':
                    $n = $v === '' ? 0.0 : Valida::decimal($v);
                    if ($n === null || $n < 0 || $n > 99999999999.0) {
                        $err[$c] = 'El importe no es válido.';
                    } else {
                        $v = (string) round($n, 2);
                    }
                    break;
                case 'porcentaje':
                    $n = Valida::decimal($v);
                    if ($n === null || $n <= 0 || $n > 100) {
                        $err[$c] = 'Tiene que ser un porcentaje entre 0 y 100.';
                    } else {
                        $v = (string) round($n, 2);
                    }
                    break;
                case 'entero':
                    if (!preg_match('/^\d{1,4}$/', $v === '' ? '0' : $v)) {
                        $err[$c] = 'Tiene que ser un número entero.';
                    } else {
                        $v = (string) (int) $v;
                    }
                    break;
                default:
                    if (mb_strlen($v) > 255) {
                        $err[$c] = 'Admite hasta 255 letras.';
                    }
            }
            $nuevos[$c] = $v;
        }
        if ($err !== []) {
            return $err;
        }
        $st = Db::pdo()->prepare("INSERT INTO configuracion (clave, valor, tipo, descripcion, actualizado_por) VALUES (?, ?, 'texto', ?, ?)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor), actualizado_por = VALUES(actualizado_por)");
        foreach ($nuevos as $c => $v) {
            $st->execute(['creditos.' . $c, $v, mb_substr(self::CAMPOS[$c][1], 0, 255), $usuarioId]);
        }
        Configuracion::reset();
        return [];
    }
}
