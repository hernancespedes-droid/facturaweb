<?php
declare(strict_types=1);

namespace App\Modules\Creditos;

use App\Core\Db;
use App\Core\Valida;
use PDO;

/**
 * Créditos personales (venta en cuotas con financiación propia del comercio), entrega A: planes, límite, garantes, otorgar y consultar.
 *
 * Cómo se otorga: en «Cómo se paga» de una factura o un presupuesto se elige «Crédito personal en cuotas» (forma_pago = 3) con el plan, el anticipo, el primer
 * vencimiento y el garante. ComprobantesService::armar() llama a preparar() (valida plan, límite y garante y calcula), agrega el renglón de financiación
 * (D-183: todo en la venta), recalcula el comprobante y fija las cuotas con finalizar(). Al grabar, en la misma transacción, grabar() deja:
 *  - la deuda del comprobante (ctact) cancelada por una fila «pasa a cuotas» (tipo CP, tico 11) con su imputación;
 *  - una fila de ctact por cuota (tipo CU, tico 6, vencimiento de la cuota): se cobran con el recibo de siempre, salen en el extracto, la deuda y el portal.
 * Por eso el saldo de cada cuota es lo que falta pagar de ella, y lo que falta del crédito es la suma de esos saldos.
 */
final class CreditosService
{
    public const TICO_CUOTA = 6;
    public const TICO_PASE = 11;
    public const TIPO_CUOTA = 'CU';
    public const TIPO_PASE = 'CP';

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    // ------------------------------------------------------------------ planes

    /** @return array<int,array<string,mixed>> */
    public function planes(bool $soloActivos = true): array
    {
        return $this->pdo->query('SELECT * FROM creditos_planes' . ($soloActivos ? ' WHERE activo = 1' : '') . ' ORDER BY activo DESC, orden, cuotas, id')->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function plan(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM creditos_planes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * Alta o modificación de un plan. Los planes no se borran (un crédito viejo los nombra): se desactivan.
     * @param array<string,mixed> $in @return array{ok:bool,errores:array<string,string>,id?:int}
     */
    public function guardarPlan(array $in, ?int $id = null): array
    {
        $err = [];
        $nombre = trim((string) ($in['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 60) {
            $err['nombre'] = 'Poné un nombre (hasta 60 letras), por ejemplo «10 cuotas mensuales».';
        }
        $frec = (string) ($in['frecuencia'] ?? '');
        if (!isset(CreditoCalculo::FRECUENCIAS[$frec])) {
            $err['frecuencia'] = 'Elegí la frecuencia.';
        }
        $cuotas = (int) ($in['cuotas'] ?? 0);
        if ($cuotas < 1 || $cuotas > CreditoCalculo::MAX_CUOTAS || !preg_match('/^\d+$/', trim((string) ($in['cuotas'] ?? '')))) {
            $err['cuotas'] = 'La cantidad de cuotas tiene que estar entre 1 y ' . CreditoCalculo::MAX_CUOTAS . '.';
        }
        $metodo = (string) ($in['metodo'] ?? '');
        if (!isset(CreditoCalculo::METODOS[$metodo])) {
            $err['metodo'] = 'Elegí el método de cálculo.';
        }
        $num = static function (string $campo, bool $obligatorio, float $min, float $max, string $msg) use ($in, &$err): ?float {
            $t = trim((string) ($in[$campo] ?? ''));
            if ($t === '') {
                if ($obligatorio) {
                    $err[$campo] = $msg;
                }
                return null;
            }
            $v = Valida::decimal($t);
            if ($v === null || $v < $min || $v > $max) {
                $err[$campo] = $msg;
                return null;
            }
            return $v;
        };
        $coef = $num('coeficiente', $metodo === 'coeficiente', 1, 1000, 'El coeficiente tiene que ser 1 o más (por ejemplo 2 = el doble del precio de contado).');
        $tasa = $num('tasa', in_array($metodo, ['directo', 'frances'], true), 0, 100000, $metodo === 'directo' ? 'Cargá la tasa mensual (%).' : 'Cargá la TNA (%).');
        $anticipo = $num('anticipo_minimo', false, 0, 99.99, 'El anticipo mínimo es un % del precio, entre 0 y 99.') ?? 0.0;
        $min = $num('monto_minimo', false, 0, 99999999999, 'El monto mínimo no es válido.');
        $max = $num('monto_maximo', false, 0, 99999999999, 'El monto máximo no es válido.');
        if ($min !== null && $max !== null && $max > 0 && $min > $max) {
            $err['monto_maximo'] = 'El máximo no puede ser menor que el mínimo.';
        }
        $garante = !empty($in['exige_garante']);
        $desde = $garante ? $num('garante_desde', false, 0, 99999999999, 'El monto desde el que se pide garante no es válido.') : null;
        $orden = (int) ($in['orden'] ?? 0);
        if ($err !== []) {
            return ['ok' => false, 'errores' => $err];
        }
        $fila = [
            'nombre' => $nombre, 'frecuencia' => $frec, 'cuotas' => $cuotas, 'metodo' => $metodo,
            'coeficiente' => $metodo === 'coeficiente' ? $coef : null, 'tasa' => in_array($metodo, ['directo', 'frances'], true) ? $tasa : null,
            'anticipo_minimo' => $anticipo, 'monto_minimo' => $min ?: null, 'monto_maximo' => $max ?: null,
            'exige_garante' => $garante ? 1 : 0, 'garante_desde' => $desde ?: null, 'activo' => !array_key_exists('activo', $in) || !empty($in['activo']) ? 1 : 0, 'orden' => $orden,
        ];
        $ahora = date('Y-m-d H:i:s');
        if ($id === null) {
            $fila['creado_en'] = $ahora;
            $cols = array_keys($fila);
            $this->pdo->prepare('INSERT INTO creditos_planes (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($fila));
            return ['ok' => true, 'errores' => [], 'id' => (int) $this->pdo->lastInsertId()];
        }
        $fila['actualizado_en'] = $ahora;
        $set = implode(', ', array_map(static fn (string $c) => "{$c} = ?", array_keys($fila)));
        $this->pdo->prepare("UPDATE creditos_planes SET {$set} WHERE id = ?")->execute([...array_values($fila), $id]);
        return ['ok' => true, 'errores' => [], 'id' => $id];
    }

    /** Opciones de cálculo de la configuración. @return array<string,mixed> */
    public static function opciones(float $iva = 0.0): array
    {
        return ['reparto' => CreditosConfig::valor('reparto'), 'redondeo' => (int) CreditosConfig::valor('redondeo'),
            'domingo_lunes' => CreditosConfig::activo('domingo_lunes'), 'iva' => $iva];
    }

    // ------------------------------------------------------------------ límite (D-180)

    /**
     * Límite de crédito personal del cliente y lo que tiene usado.
     * @param array<string,mixed> $cliente fila de clientes
     * @return array{metodo:string,consume:string,fijo:?float,propio:bool,usado_capital:float,usado_total:float,usado:float,disponible:?float,
     *   ingreso:?float,cuota_max:?float,cuotas_mes:float,cuota_disponible:?float,abiertos:int,max_abiertos:int}
     */
    public function limite(array $cliente): array
    {
        $metodo = CreditosConfig::valor('limite_metodo');
        $consume = CreditosConfig::valor('limite_consume');
        $propio = isset($cliente['limite_creditos']) && $cliente['limite_creditos'] !== null;
        $fijo = in_array($metodo, ['fijo', 'ambos'], true) ? ($propio ? (float) $cliente['limite_creditos'] : CreditosConfig::numero('limite_omision')) : null;

        $st = $this->pdo->prepare('SELECT COALESCE(SUM(IF(cc.total > 0, cc.capital * ct.saldo / cc.total, 0)), 0), COALESCE(SUM(ct.saldo), 0)
            FROM creditos cr JOIN creditos_cuotas cc ON cc.credito_id = cr.id JOIN ctact ct ON ct.fe_clave = cc.ctact_id
            WHERE cr.cliente = ? AND cr.estado = \'vigente\' AND ct.saldo > 0.004');
        $st->execute([(int) $cliente['codigo']]);
        [$capital, $total] = array_map('floatval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0]);

        $st = $this->pdo->prepare('SELECT cr.valor_cuota, cr.frecuencia FROM creditos cr WHERE cr.cliente = ? AND cr.estado = \'vigente\'
            AND EXISTS (SELECT 1 FROM creditos_cuotas cc JOIN ctact ct ON ct.fe_clave = cc.ctact_id WHERE cc.credito_id = cr.id AND ct.saldo > 0.004)');
        $st->execute([(int) $cliente['codigo']]);
        $abiertos = 0;
        $mes = 0.0;
        foreach ($st->fetchAll() as $c) {
            $abiertos++;
            $mes += CreditoCalculo::cuotaMensual((float) $c['valor_cuota'], (string) $c['frecuencia']);
        }
        $ingreso = isset($cliente['ingreso_mensual']) && $cliente['ingreso_mensual'] !== null && (float) $cliente['ingreso_mensual'] > 0 ? (float) $cliente['ingreso_mensual'] : null;
        $cuotaMax = in_array($metodo, ['cuota', 'ambos'], true) && $ingreso !== null ? round($ingreso * CreditosConfig::numero('cuota_ingreso') / 100, 2) : null;
        $usado = round($consume === 'total' ? $total : $capital, 2);
        return [
            'metodo' => $metodo, 'consume' => $consume, 'fijo' => $fijo, 'propio' => $propio,
            'usado_capital' => round($capital, 2), 'usado_total' => round($total, 2), 'usado' => $usado,
            'disponible' => $fijo !== null ? round($fijo - $usado, 2) : null,
            'ingreso' => $ingreso, 'cuota_max' => $cuotaMax, 'cuotas_mes' => round($mes, 2),
            'cuota_disponible' => $cuotaMax !== null ? round($cuotaMax - $mes, 2) : null,
            'abiertos' => $abiertos, 'max_abiertos' => (int) CreditosConfig::valor('max_abiertos'),
        ];
    }

    /**
     * Por qué el crédito nuevo se pasa del límite (vacío = entra).
     * @param array<string,mixed> $lim el de limite() @return string[]
     */
    public static function excesos(array $lim, float $capital, float $total, float $cuota, string $frec): array
    {
        $out = [];
        $plata = static fn (float $v): string => '$ ' . number_format($v, 2, ',', '.');
        if ($lim['fijo'] !== null) {
            $consume = $lim['consume'] === 'total' ? $total : $capital;
            if ($lim['fijo'] <= 0.004) {
                $out[] = $lim['propio'] ? 'El cliente tiene límite de crédito $ 0.'
                    : 'El cliente no tiene límite de crédito asignado (cargalo en su ficha o el límite por omisión en Créditos → Configuración).';
            } elseif ($lim['usado'] + $consume > $lim['fijo'] + 0.004) {
                $out[] = 'Supera el límite de crédito: límite ' . $plata($lim['fijo']) . ', usado ' . $plata($lim['usado']) . ', disponible ' . $plata(max(0.0, (float) $lim['disponible']))
                    . ' y este crédito usa ' . $plata($consume) . '.';
            }
        }
        if (in_array($lim['metodo'], ['cuota', 'ambos'], true)) {
            $mes = CreditoCalculo::cuotaMensual($cuota, $frec);
            if ($lim['cuota_max'] === null) {
                $out[] = 'Falta el ingreso mensual del cliente (el límite se calcula por capacidad de cuota): cargalo en su ficha.';
            } elseif ($lim['cuotas_mes'] + $mes > $lim['cuota_max'] + 0.004) {
                $out[] = 'Supera la capacidad de cuota: con este crédito pagaría ' . $plata($lim['cuotas_mes'] + $mes) . ' por mes y el tope es ' . $plata($lim['cuota_max'])
                    . ' (' . rtrim(rtrim(number_format(CreditosConfig::numero('cuota_ingreso'), 2, ',', ''), '0'), ',') . ' % del ingreso).';
            }
        }
        if ($lim['max_abiertos'] > 0 && $lim['abiertos'] >= $lim['max_abiertos']) {
            $out[] = 'El cliente ya tiene ' . $lim['abiertos'] . ' crédito(s) abierto(s) y el tope es ' . $lim['max_abiertos'] . '.';
        }
        return $out;
    }

    // ------------------------------------------------------------------ garantes (D-181)

    /**
     * Cómo está una persona para salir de garante: sus créditos y su deuda, y de cuántos créditos vigentes ya es garante.
     * @return array{cliente:array<string,mixed>,creditos:int,deuda:float,vencido:float,garantias:int,garantizado:float}|null
     */
    public function situacion(int $codigo): ?array
    {
        $st = $this->pdo->prepare('SELECT codigo, razon_social, cuit, domicilio, localidad, telefono, activo FROM clientes WHERE codigo = ?');
        $st->execute([$codigo]);
        $c = $st->fetch();
        if ($c === false) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT COALESCE(SUM(IF(tico < 7, saldo, -saldo)), 0), COALESCE(SUM(IF(tico < 7 AND COALESCE(vencimiento, fecha) < CURDATE(), saldo, 0)), 0) FROM ctact WHERE cliente = ? AND saldo > 0.004');
        $st->execute([$codigo]);
        [$deuda, $vencido] = array_map('floatval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0]);
        $st = $this->pdo->prepare('SELECT COUNT(DISTINCT cc.credito_id) FROM creditos cr JOIN creditos_cuotas cc ON cc.credito_id = cr.id JOIN ctact ct ON ct.fe_clave = cc.ctact_id
            WHERE cr.cliente = ? AND cr.estado = \'vigente\' AND ct.saldo > 0.004');
        $st->execute([$codigo]);
        $creditos = (int) $st->fetchColumn();
        $st = $this->pdo->prepare('SELECT COUNT(DISTINCT g.credito_id), COALESCE(SUM(ct.saldo), 0) FROM creditos_garantes g JOIN creditos cr ON cr.id = g.credito_id AND cr.estado = \'vigente\'
            JOIN creditos_cuotas cc ON cc.credito_id = cr.id JOIN ctact ct ON ct.fe_clave = cc.ctact_id AND ct.saldo > 0.004 WHERE g.cliente = ?');
        $st->execute([$codigo]);
        [$garantias, $garantizado] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        return ['cliente' => $c, 'creditos' => $creditos, 'deuda' => round($deuda, 2), 'vencido' => round($vencido, 2),
            'garantias' => (int) $garantias, 'garantizado' => round((float) $garantizado, 2)];
    }

    // ------------------------------------------------------------------ otorgar

    /**
     * Valida lo elegido en «Crédito personal en cuotas» y calcula el crédito sobre el precio de contado.
     * $in: plan, anticipo, anticipo_fpago, primer_vto (dd/mm/aaaa), garante (código de cliente), valor_cuota (plan manual), excede_ok.
     * @param array<string,mixed> $cliente @param array{exceder:bool,manual:bool} $permisos
     * @return array{ok:bool,errores:string[],excesos:string[],credito:?array<string,mixed>}
     */
    public function preparar(array $in, array $cliente, float $contado, string $fecha, array $permisos, float $iva): array
    {
        $err = [];
        $plan = (int) ($in['plan'] ?? 0) > 0 ? $this->plan((int) $in['plan']) : null;
        if ($plan === null || (int) $plan['activo'] !== 1) {
            return ['ok' => false, 'errores' => ['Elegí el plan de cuotas.'], 'excesos' => [], 'credito' => null];
        }
        $anticipo = 0.0;
        $tAnt = trim((string) ($in['anticipo'] ?? ''));
        if ($tAnt !== '') {
            $a = Valida::decimal($tAnt);
            if ($a === null || $a < 0) {
                $err[] = 'El anticipo no es válido.';
            } else {
                $anticipo = round($a, 2);
            }
        }
        $minimo = round($contado * (float) $plan['anticipo_minimo'] / 100, 2);
        if ($anticipo + 0.004 < $minimo) {
            $err[] = 'El plan pide un anticipo de al menos ' . self::plata($minimo) . ' (' . self::pct((float) $plan['anticipo_minimo']) . ' del precio).';
        }
        if ($anticipo > 0.004 && trim((string) ($in['anticipo_fpago'] ?? '')) === '') {
            $err[] = 'Elegí con qué paga el anticipo.';
        }
        if ($anticipo >= $contado - 0.004) {
            $err[] = 'El anticipo cubre todo el precio: cobralo de contado.';
        }
        $capital = round($contado - $anticipo, 2);
        if ($plan['monto_minimo'] !== null && $capital + 0.004 < (float) $plan['monto_minimo']) {
            $err[] = 'El plan «' . $plan['nombre'] . '» financia desde ' . self::plata((float) $plan['monto_minimo']) . '.';
        }
        if ($plan['monto_maximo'] !== null && $capital > (float) $plan['monto_maximo'] + 0.004) {
            $err[] = 'El plan «' . $plan['nombre'] . '» financia hasta ' . self::plata((float) $plan['monto_maximo']) . '.';
        }
        $primer = null;
        if (trim((string) ($in['primer_vto'] ?? '')) !== '') {
            $primer = Valida::fecha((string) $in['primer_vto']);
            if ($primer === null) {
                $err[] = 'La fecha del primer vencimiento no es válida.';
            } elseif ($primer <= $fecha) {
                $err[] = 'El primer vencimiento tiene que ser posterior a la venta.';
            } elseif ($primer > date('Y-m-d', (int) strtotime($fecha . ' +120 days'))) {
                $err[] = 'El primer vencimiento puede ser hasta 120 días después de la venta.';
            }
        }
        $datosPlan = ['metodo' => (string) $plan['metodo'], 'frecuencia' => (string) $plan['frecuencia'], 'cuotas' => (int) $plan['cuotas'],
            'coeficiente' => $plan['coeficiente'] !== null ? (float) $plan['coeficiente'] : null, 'tasa' => $plan['tasa'] !== null ? (float) $plan['tasa'] : null, 'cuota_manual' => null];
        if ($plan['metodo'] === 'manual') {
            if (!$permisos['manual']) {
                $err[] = 'Para pactar el valor de la cuota a mano hace falta el permiso «Pactar el valor de la cuota».';
            }
            $v = Valida::decimal(trim((string) ($in['valor_cuota'] ?? '')));
            if ($v === null || $v <= 0) {
                $err[] = 'Cargá el valor de la cuota pactada.';
            } else {
                $datosPlan['cuota_manual'] = round($v, 2);
            }
        }
        // Garante (uno, buscado entre los clientes)
        $garante = (int) ($in['garante'] ?? 0);
        $sit = null;
        if ($garante > 0) {
            $sit = $this->situacion($garante);
            if ($sit === null || (int) $sit['cliente']['activo'] !== 1) {
                $err[] = 'El garante elegido no existe o está desactivado.';
            } elseif ($garante === (int) $cliente['codigo']) {
                $err[] = 'El cliente no puede ser su propio garante.';
            } elseif (($tope = (int) CreditosConfig::valor('tope_garantias')) > 0 && $sit['garantias'] >= $tope) {
                $err[] = $sit['cliente']['razon_social'] . ' ya es garante de ' . $sit['garantias'] . ' crédito(s) vigente(s) (el tope es ' . $tope . ').';
            }
        } elseif ((int) $plan['exige_garante'] === 1 && ($plan['garante_desde'] === null || $capital + 0.004 >= (float) $plan['garante_desde'])) {
            $err[] = 'Este plan pide garante' . ($plan['garante_desde'] !== null ? ' desde ' . self::plata((float) $plan['garante_desde']) : '') . ': buscalo y elegilo.';
        }
        if ($err !== []) {
            return ['ok' => false, 'errores' => $err, 'excesos' => [], 'credito' => null];
        }
        $calc = CreditoCalculo::calcular($datosPlan, $capital, $fecha, $primer, self::opciones($iva));
        if (!$calc['ok']) {
            return ['ok' => false, 'errores' => [(string) $calc['error']], 'excesos' => [], 'credito' => null];
        }
        $lim = $this->limite($cliente);
        $excesos = self::excesos($lim, $capital, $calc['total'], $calc['valor_cuota'], $datosPlan['frecuencia']);
        $autorizado = $excesos !== [] && $permisos['exceder'] && ($in['excede_ok'] ?? '') === '1';
        if ($excesos !== [] && !$autorizado) {
            return ['ok' => false, 'errores' => [...$excesos, $permisos['exceder'] ? 'Tildá «Autorizo pasarse del límite» para otorgarlo igual.' : 'Pedile a alguien con permiso que lo autorice.'],
                'excesos' => $excesos, 'credito' => null];
        }
        return ['ok' => true, 'errores' => [], 'excesos' => $excesos, 'credito' => [
            'plan_id' => (int) $plan['id'], 'plan_nombre' => (string) $plan['nombre'], 'plan' => $datosPlan, 'cliente' => (int) $cliente['codigo'],
            'fecha' => $fecha, 'primer_vto' => $primer, 'contado' => round($contado, 2), 'anticipo' => $anticipo, 'anticipo_fpago' => trim((string) ($in['anticipo_fpago'] ?? '')),
            'capital' => $capital, 'iva' => $iva, 'garante' => $garante > 0 ? $garante : null, 'garante_nombre' => $sit['cliente']['razon_social'] ?? null,
            'excede' => $excesos, 'excede_autorizado' => $autorizado, 'limite' => $lim['fijo'], 'disponible' => $lim['disponible'], 'calculo' => $calc,
        ]];
    }

    /**
     * Fija las cuotas con el total financiado definitivo (el de la factura ya recalculada con el renglón de financiación, que puede diferir en centavos).
     * @param array<string,mixed> $credito el de preparar() @return array<string,mixed>
     */
    public static function finalizar(array $credito, float $financiado): array
    {
        $calc = CreditoCalculo::calcular($credito['plan'], (float) $credito['capital'], (string) $credito['fecha'], $credito['primer_vto'], self::opciones((float) $credito['iva']), $financiado);
        $credito['calculo'] = $calc;
        return $credito;
    }

    /**
     * Graba el crédito dentro de la transacción del comprobante: crédito, cuotas (ctact tico 6), pase a cuotas (ctact tico 11) que cancela la deuda del comprobante, garantes.
     * $controlar: se vuelve a mirar el límite con el cliente bloqueado (dos ventas a la vez no lo pasan entre las dos); con el CAE ya dado no se aborta.
     * @param array<string,mixed> $credito @param array<string,mixed> $origen la fila de ctact del comprobante (fe_clave, tipo, tico, letra, numero, fecha, sucursal, prefijo)
     */
    public function grabar(array $credito, int $subdiarioId, array $origen, int $usuarioId, bool $controlar): int
    {
        $calc = $credito['calculo'];
        $cli = (int) $credito['cliente'];
        $st = $this->pdo->prepare('SELECT * FROM clientes WHERE codigo = ? FOR UPDATE');
        $st->execute([$cli]);
        $cliente = $st->fetch();
        if ($cliente === false) {
            throw new \RuntimeException('El cliente del crédito no existe.');
        }
        if ($controlar && empty($credito['excede_autorizado'])) {
            $exc = self::excesos($this->limite($cliente), (float) $credito['capital'], (float) $calc['total'], (float) $calc['valor_cuota'], (string) $credito['plan']['frecuencia']);
            if ($exc !== []) {
                throw new CreditoExcedido(implode("\n", $exc));
            }
        }
        $ahora = date('Y-m-d H:i:s');
        $p = $credito['plan'];
        $fila = [
            'cliente' => $cli, 'subdiario_id' => $subdiarioId, 'ctact_origen' => (int) $origen['fe_clave'], 'fecha' => $credito['fecha'],
            'plan_id' => $credito['plan_id'], 'plan_nombre' => $credito['plan_nombre'], 'metodo' => $p['metodo'], 'frecuencia' => $p['frecuencia'], 'cuotas' => $p['cuotas'],
            'contado' => $credito['contado'], 'anticipo' => $credito['anticipo'], 'capital' => $credito['capital'], 'interes' => $calc['interes'], 'total' => $calc['total'],
            'valor_cuota' => $calc['valor_cuota'], 'coeficiente' => $p['coeficiente'], 'tasa' => $p['metodo'] === 'manual' ? null : $p['tasa'],
            'tasa_periodo' => $calc['tasa_periodo'], 'tna' => $calc['tna'], 'tea' => $calc['tea'], 'cft' => $calc['cft'], 'iva_interes' => $credito['iva'],
            'reparto' => CreditosConfig::valor('reparto'), 'primer_vencimiento' => $calc['cuotas'][0]['vencimiento'], 'estado' => 'vigente',
            'limite' => $credito['limite'], 'disponible' => $credito['disponible'], 'autorizo_excede' => !empty($credito['excede_autorizado']) && $usuarioId > 0 ? $usuarioId : null,
            'usuario_id' => $usuarioId > 0 ? $usuarioId : null, 'creado_en' => $ahora,
        ];
        $this->insertar('creditos', $fila);
        $id = (int) $this->pdo->lastInsertId();

        // la deuda del comprobante pasa a cuotas: fila de crédito (tico 11) imputada contra ella
        $total = (float) $calc['total'];
        $this->insertar('ctact', ['subdiario_id' => $subdiarioId, 'cliente' => $cli, 'fecha' => $credito['fecha'], 'tipo' => self::TIPO_PASE, 'tico' => self::TICO_PASE,
            'letra' => 'X', 'sucursal' => $origen['sucursal'], 'prefijo' => $origen['prefijo'], 'numero' => $id, 'neto' => $total, 'descuento' => 0, 'saldo' => 0,
            'vencimiento' => $credito['fecha'], 'valor_dolar' => 1, 'actualizacion' => $ahora, 'credito_id' => $id,
            'observaciones' => 'Pasa a ' . $p['cuotas'] . ' cuotas: crédito N.º ' . $id]);
        $paseId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE ctact SET saldo = ROUND(saldo - ?, 2), actualizacion = ? WHERE fe_clave = ?')->execute([$total, $ahora, $origen['fe_clave']]);
        $this->pdo->prepare('INSERT INTO imputaciones (clientes, tipodb, ticodb, letradb, nrcodb, fecodb, tipocr, ticocr, nrcocr, fecocr, importe, recibo, ctact_db, ctact_cr, cobra_id, usuario_id, actualizacion)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cli, $origen['tipo'], $origen['tico'], $origen['letra'], $origen['numero'], $origen['fecha'], self::TIPO_PASE, self::TICO_PASE, $id, $credito['fecha'],
                $total, 0, $origen['fe_clave'], $paseId, null, $usuarioId > 0 ? $usuarioId : null, $ahora]);

        $n = count($calc['cuotas']);
        foreach ($calc['cuotas'] as $c) {
            $this->insertar('ctact', ['subdiario_id' => $subdiarioId, 'cliente' => $cli, 'fecha' => $credito['fecha'], 'tipo' => self::TIPO_CUOTA, 'tico' => self::TICO_CUOTA,
                'letra' => 'X', 'sucursal' => $origen['sucursal'], 'prefijo' => $origen['prefijo'], 'numero' => $id, 'neto' => $c['total'], 'descuento' => 0, 'saldo' => $c['total'],
                'vencimiento' => $c['vencimiento'], 'valor_dolar' => 1, 'actualizacion' => $ahora, 'credito_id' => $id, 'cuota' => $c['numero'],
                'observaciones' => 'Cuota ' . $c['numero'] . '/' . $n . ' del crédito N.º ' . $id]);
            $ctactId = (int) $this->pdo->lastInsertId();
            $this->insertar('creditos_cuotas', ['credito_id' => $id, 'numero' => $c['numero'], 'vencimiento' => $c['vencimiento'], 'capital' => $c['capital'],
                'interes' => $c['interes'], 'total' => $c['total'], 'ctact_id' => $ctactId]);
        }
        if (!empty($credito['garante'])) {
            $this->insertar('creditos_garantes', ['credito_id' => $id, 'cliente' => (int) $credito['garante'], 'orden' => 1]);
        }
        return $id;
    }

    // ------------------------------------------------------------------ consultar

    /**
     * Créditos con lo pagado y lo que falta. Filtros: q (cliente, CUIT o número), estado (vigente|cancelado|atrasado|''), desde, hasta, orden.
     * @param array<string,mixed> $f @return array{filas:array<int,array<string,mixed>>,total:int}
     */
    public function listar(array $f, int $pagina, int $porPagina, string $orden): array
    {
        [$where, $par] = $this->filtro($f);
        $base = 'FROM creditos cr JOIN clientes k ON k.codigo = cr.cliente
            LEFT JOIN (SELECT cc.credito_id, SUM(ct.saldo) AS saldo, SUM(IF(ct.saldo > 0.004 AND ct.vencimiento < CURDATE(), ct.saldo, 0)) AS vencido,
                MIN(IF(ct.saldo > 0.004, ct.vencimiento, NULL)) AS proximo, SUM(IF(ct.saldo < 0.005, 1, 0)) AS pagas
                FROM creditos_cuotas cc JOIN ctact ct ON ct.fe_clave = cc.ctact_id GROUP BY cc.credito_id) s ON s.credito_id = cr.id' . $where;
        $st = $this->pdo->prepare('SELECT COUNT(*) ' . $base);
        $st->execute($par);
        $total = (int) $st->fetchColumn();
        $st = $this->pdo->prepare('SELECT cr.*, k.razon_social, k.cuit, COALESCE(s.saldo, 0) AS saldo, COALESCE(s.vencido, 0) AS vencido, s.proximo, COALESCE(s.pagas, 0) AS pagas '
            . $base . ' ORDER BY ' . $orden . ' LIMIT ' . max(1, $porPagina) . ' OFFSET ' . max(0, ($pagina - 1) * $porPagina));
        $st->execute($par);
        return ['filas' => $st->fetchAll(), 'total' => $total];
    }

    /** @param array<string,mixed> $f @return array{0:string,1:array<int,mixed>} */
    private function filtro(array $f): array
    {
        $w = [];
        $p = [];
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            if (preg_match('/^\d{1,9}$/', $q)) {
                $w[] = '(cr.id = ? OR cr.cliente = ? OR k.razon_social LIKE ?)';
                array_push($p, (int) $q, (int) $q, '%' . $q . '%');
            } else {
                $digitos = preg_replace('/\D/', '', $q);
                $w[] = strlen((string) $digitos) === 11 ? '(k.cuit = ? OR k.razon_social LIKE ?)' : '(? = 0 AND k.razon_social LIKE ?)';
                array_push($p, strlen((string) $digitos) === 11 ? (int) $digitos : 0, '%' . $q . '%');
            }
        }
        switch ((string) ($f['estado'] ?? '')) {
            case 'vigente':
                $w[] = "cr.estado = 'vigente' AND COALESCE(s.saldo, 0) > 0.004";
                break;
            case 'atrasado':
                $w[] = "cr.estado = 'vigente' AND COALESCE(s.vencido, 0) > 0.004";
                break;
            case 'cancelado':
                $w[] = "cr.estado = 'vigente' AND COALESCE(s.saldo, 0) <= 0.004";
                break;
        }
        foreach (['desde' => '>=', 'hasta' => '<='] as $k => $op) {
            if (!empty($f[$k])) {
                $w[] = "cr.fecha {$op} ?";
                $p[] = $f[$k];
            }
        }
        $cli = (int) ($f['cliente'] ?? 0);
        if ($cli > 0) {
            $w[] = '(cr.cliente = ? OR cr.id IN (SELECT credito_id FROM creditos_garantes WHERE cliente = ?))';
            array_push($p, $cli, $cli);
        }
        return [$w === [] ? '' : ' WHERE ' . implode(' AND ', $w), $p];
    }

    /** Un crédito con sus cuotas (lo pagado de cada una), garantes y el comprobante de la venta. @return array<string,mixed>|null */
    public function ver(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT cr.*, k.razon_social, k.cuit, k.domicilio, k.localidad, k.telefono, k.emailfc AS email, u.nombre AS usuario, ux.nombre AS autorizo
            FROM creditos cr JOIN clientes k ON k.codigo = cr.cliente LEFT JOIN usuarios u ON u.id = cr.usuario_id LEFT JOIN usuarios ux ON ux.id = cr.autorizo_excede WHERE cr.id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if ($c === false) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT cc.*, ct.saldo FROM creditos_cuotas cc LEFT JOIN ctact ct ON ct.fe_clave = cc.ctact_id WHERE cc.credito_id = ? ORDER BY cc.numero');
        $st->execute([$id]);
        $c['cantidad'] = (int) $c['cuotas']; // «cuotas» pasa a ser el detalle
        $c['cuotas'] = $st->fetchAll();
        $saldo = $vencido = 0.0;
        $hoy = date('Y-m-d');
        foreach ($c['cuotas'] as $i => $q) {
            $s = (float) ($q['saldo'] ?? $q['total']);
            $c['cuotas'][$i]['pagado'] = round((float) $q['total'] - $s, 2);
            $c['cuotas'][$i]['estado'] = $s <= 0.004 ? 'pagada' : ((string) $q['vencimiento'] < $hoy ? 'vencida' : ($s < (float) $q['total'] - 0.004 ? 'parcial' : 'a vencer'));
            $saldo += $s;
            $vencido += (string) $q['vencimiento'] < $hoy ? $s : 0.0;
        }
        $c['saldo'] = round($saldo, 2);
        $c['vencido'] = round($vencido, 2);
        $c['pagado'] = round((float) $c['total'] - $saldo, 2);
        $st = $this->pdo->prepare('SELECT g.cliente, k.razon_social, k.cuit, k.domicilio, k.localidad, k.telefono FROM creditos_garantes g JOIN clientes k ON k.codigo = g.cliente WHERE g.credito_id = ? ORDER BY g.orden');
        $st->execute([$id]);
        $c['garantes'] = $st->fetchAll();
        $st = $this->pdo->prepare('SELECT fe_clave, tipo, letra, prefijo, comprobante, fe_nrocbte, fe_ccae, fecha, neto FROM subdiario WHERE fe_clave = ?');
        $st->execute([(int) $c['subdiario_id']]);
        $c['comprobante'] = $st->fetch() ?: null;
        if ($c['comprobante'] !== null) {
            $st = $this->pdo->prepare('SELECT observaciones, unidades, total_item FROM estadistica WHERE subdiario_id = ? ORDER BY orden');
            $st->execute([(int) $c['subdiario_id']]);
            $c['renglones'] = $st->fetchAll();
        } else {
            $c['renglones'] = [];
        }
        return $c;
    }

    /** Créditos de un comprobante (para mostrarlos en su pantalla). @return array<int,array<string,mixed>> */
    public function deComprobante(int $subdiarioId): array
    {
        $st = $this->pdo->prepare('SELECT id, cuotas, valor_cuota, frecuencia, total FROM creditos WHERE subdiario_id = ?');
        $st->execute([$subdiarioId]);
        return $st->fetchAll();
    }

    /** @param array<string,mixed> $fila */
    private function insertar(string $tabla, array $fila): void
    {
        $cols = array_keys($fila);
        $this->pdo->prepare("INSERT INTO `{$tabla}` (`" . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($fila));
    }

    public static function plata(float $v): string
    {
        return '$ ' . number_format($v, 2, ',', '.');
    }

    public static function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',') . ' %';
    }

    /** ¿El usuario tiene el permiso? (por base: el servicio de comprobantes no lee la sesión) */
    public function usuarioPuede(int $usuarioId, string $permiso): bool
    {
        if ($usuarioId <= 0) {
            return false;
        }
        $st = $this->pdo->prepare('SELECT 1 FROM usuarios u JOIN rol_permisos rp ON rp.rol_id = u.rol_id JOIN permisos p ON p.id = rp.permiso_id WHERE u.id = ? AND u.activo = 1 AND p.codigo = ?');
        $st->execute([$usuarioId, $permiso]);
        return $st->fetchColumn() !== false;
    }
}
