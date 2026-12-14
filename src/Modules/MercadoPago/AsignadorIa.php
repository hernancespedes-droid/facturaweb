<?php
declare(strict_types=1);

namespace App\Modules\MercadoPago;

use App\Core\Ia;

/**
 * La IA para «Cobros de Mercado Pago sin asignar» (0.86.0, entrega 2): cuando las reglas (Asignador) no alcanzan, la IA lee el cobro, lo que se sabe del
 * pagador, lo que ya se asignó antes y los clientes que deben, y propone el cliente y qué facturas cancela.
 *
 * DECISIÓN D-224 (Claude, a confirmar por Hernán): la IA solo se usa con lecturas de IA contratadas (regla de Hernán, Ia::disponible()) y solo cuando alguien
 *   toca «Preguntarle a la IA» (de a uno, o «a todas las de confianza baja», hasta TOPE_TODAS por toque). Cada pregunta es un texto de menos de 20.000
 *   caracteres = 1 lectura (D-195). Lo que propone la IA nunca se asigna solo: siempre se confirma a mano, y se controla contra la deuda de verdad.
 * DECISIÓN D-225: qué ve la IA. El cobro (importe, fecha, quién pagó, documento, concepto), la memoria del pagador, las pistas de las reglas, los últimos
 *   cobros ya asignados (pagador → cliente, para que aprenda cómo paga la gente de este cliente) y los clientes que deben con sus comprobantes con saldo,
 *   primero los candidatos y los de la memoria, después los de más deuda, hasta llenar el texto. No ve mails ni teléfonos.
 */
final class AsignadorIa
{
    public const USO = 'mp_asignar';
    /** Caracteres del texto que se manda: por debajo de una lectura (Ia::CARACTERES_LECTURA). */
    public const MAX_TEXTO = 19000;
    public const MAX_FACTURAS = 12;
    public const MAX_HISTORIAL = 40;
    /** Cuántos cobros pregunta «Preguntarle a la IA por todas» en un toque. */
    public const TOPE_TODAS = 10;

    /** @var null|callable para pruebas (el mismo formato que Ia::$transporte) */
    public static $transporte = null;

    public static function instrucciones(): string
    {
        return <<<TXT
Sos el asistente de cobranzas de un comercio argentino que vende a cuenta corriente. Sus clientes (y muchas veces terceros: los clientes del cliente,
un familiar, un empleado) le transfieren a su cuenta de Mercado Pago para pagar la deuda de un cliente. Tu tarea: decir de qué cliente es el cobro y
qué comprobantes cancela.

Pistas que valen, de más a menos: el pagador ya pagó antes por ese cliente; el CUIT, CUIL o DNI del pagador o del concepto es el del cliente (el DNI
está dentro del CUIT: 20-12345678-9 contiene el DNI 12345678); el concepto nombra al cliente, a su negocio o a su nombre de fantasía (aunque esté mal
escrito, abreviado o en minúsculas); el importe cierra justo uno o varios comprobantes o toda la deuda; el pagador se llama como el cliente; los cobros
asignados antes muestran cómo paga la gente de cada cliente. Un importe que coincide con la deuda de varios clientes no alcanza solo.

Confianza: "alta" solo si hay una pista fuerte (documento, memoria o el concepto nombra claramente al cliente) y nada en contra; "media" si es lo más
probable pero falta confirmación; "baja" si es una suposición. Si no hay ninguna pista razonable, devolvé "cliente": null. No inventes clientes:
usá solo códigos de la lista.

Facturas: cancelá los comprobantes que cierran justo con el importe; si no, los más viejos primero. Nunca más que el saldo de cada uno ni, en total,
más que el importe (lo que sobra queda a cuenta del cliente). Usá los id de la lista.

Respondé SOLO con un JSON, sin texto alrededor:
{"cliente": 123 o null, "confianza": "alta" | "media" | "baja", "motivo": "una o dos frases en castellano para el que confirma", "facturas": [{"id": 456, "importe": 1234.50}]}
TXT;
    }

    /**
     * El texto que lee la IA.
     * @param array<string,mixed> $ingreso fila de mp_ingresos
     * @param array<string,mixed> $reglas la propuesta de Asignador::proponer (candidatos con puntos y motivos)
     * @param array<int,int> $memoria cliente => veces
     * @param array<int,array<string,mixed>> $clientes los de AsignarService::clientes() (con 'facturas')
     * @param array<int,array<string,mixed>> $historial cobros ya asignados: pagador, pagador_doc, descripcion, monto, cliente, razon_social
     */
    public static function contexto(array $ingreso, array $reglas, array $memoria, array $clientes, array $historial = []): string
    {
        $p = static fn ($v) => number_format((float) $v, 2, '.', '');
        $linea = static fn (string $t) => trim(preg_replace('/\s+/u', ' ', $t) ?? '');
        $nombre = static fn (int $c) => $linea((string) ($clientes[$c]['razon_social'] ?? '')) ?: 'cliente ' . $c;
        $t = "COBRO\n";
        $t .= 'Importe: ' . $p($ingreso['monto']) . "\n";
        $t .= 'Fecha: ' . substr((string) ($ingreso['fecha'] ?? ''), 0, 16) . "\n";
        $t .= 'Medio: ' . IngresosService::medio((string) ($ingreso['medio'] ?? '')) . "\n";
        $t .= 'Pagador: ' . ($linea((string) ($ingreso['pagador'] ?? '')) ?: '(sin nombre)') . "\n";
        $t .= 'Documento del pagador: ' . ($linea((string) ($ingreso['pagador_doc'] ?? '')) ?: '(no vino)') . "\n";
        $t .= 'Concepto: ' . ($linea((string) ($ingreso['descripcion'] ?? '')) ?: '(vacío)') . "\n";

        $t .= "\nESTE PAGADOR PAGÓ ANTES POR\n";
        if ($memoria === []) {
            $t .= "(nunca se le asignó un cobro)\n";
        }
        foreach ($memoria as $c => $veces) {
            $t .= '- ' . $c . ' ' . $nombre($c) . ': ' . $veces . ($veces === 1 ? " vez\n" : " veces\n");
        }

        $t .= "\nPISTAS DE LAS REGLAS (puntos: 80 o más es fuerte)\n";
        if (($reglas['candidatos'] ?? []) === []) {
            $t .= "(ninguna)\n";
        }
        foreach ((array) ($reglas['candidatos'] ?? []) as $c) {
            $t .= '- ' . $c['codigo'] . ' ' . $nombre((int) $c['codigo']) . ': ' . (int) $c['puntos'] . ' puntos (' . implode('; ', (array) $c['motivos']) . ")\n";
        }

        $hist = '';
        foreach (array_slice($historial, 0, self::MAX_HISTORIAL) as $h) {
            $hist .= '- ' . ($linea((string) $h['pagador']) ?: '(sin nombre)') . ($h['pagador_doc'] !== '' ? ' (' . $linea((string) $h['pagador_doc']) . ')' : '')
                . ' → ' . (int) $h['cliente'] . ' ' . $linea((string) $h['razon_social']) . ', ' . $p($h['monto'])
                . ((string) $h['descripcion'] !== '' ? ', «' . mb_substr($linea((string) $h['descripcion']), 0, 60) . '»' : '') . "\n";
        }
        if ($hist !== '') {
            $t .= "\nCOBROS YA ASIGNADOS (los más nuevos primero: pagador → cliente, importe, concepto)\n" . $hist;
        }

        // los clientes: candidatos y memoria primero, después los de más deuda, hasta llenar el texto
        $deuda = static fn (array $c) => array_sum(array_map(static fn ($f) => (float) $f['saldo'], $c['facturas'] ?? []));
        $orden = array_keys($clientes);
        $primero = array_merge(array_map(static fn ($c) => (int) $c['codigo'], (array) ($reglas['candidatos'] ?? [])), array_keys($memoria));
        usort($orden, static function (int $a, int $b) use ($primero, $clientes, $deuda): int {
            $pa = array_search($a, $primero, true);
            $pb = array_search($b, $primero, true);
            if ($pa !== false || $pb !== false) {
                return $pa === false ? 1 : ($pb === false ? -1 : $pa <=> $pb);
            }
            return $deuda($clientes[$b]) <=> $deuda($clientes[$a]) ?: $a <=> $b;
        });
        $t .= "\nCLIENTES (código | nombre | fantasía | CUIT | deuda total | comprobantes con saldo id:fecha:saldo)\n";
        $faltan = 0;
        foreach ($orden as $i => $cod) {
            $c = $clientes[$cod];
            $fs = array_slice((array) ($c['facturas'] ?? []), 0, self::MAX_FACTURAS);
            $r = $cod . ' | ' . $linea((string) $c['razon_social']) . ' | ' . $linea((string) ($c['nombre_fantasia'] ?? '')) . ' | ' . (string) ($c['cuit'] ?? '')
                . ' | ' . $p($deuda($c)) . ' | ' . ($fs === [] ? '(no debe)' : implode('; ', array_map(static fn ($f) => $f['id'] . ':' . substr((string) ($f['fecha'] ?? ''), 0, 10) . ':' . $p($f['saldo']), $fs)))
                . (count((array) ($c['facturas'] ?? [])) > count($fs) ? '; y ' . (count($c['facturas']) - count($fs)) . ' más' : '') . "\n";
            if (mb_strlen($t) + mb_strlen($r) > self::MAX_TEXTO - 200) {
                $faltan = count($orden) - $i;
                break;
            }
            $t .= $r;
        }
        if ($faltan > 0) {
            $t .= '(y ' . $faltan . " clientes más con menos deuda, que no entran)\n";
        }
        return $t;
    }

    /**
     * Pregunta a la IA y devuelve la propuesta ya controlada. Sin IA disponible, RuntimeException; sin lecturas, IaSinCredito.
     * @param array<string,mixed> $ingreso @param array<string,mixed> $reglas @param array<int,int> $memoria @param array<int,array<string,mixed>> $clientes @param array<int,array<string,mixed>> $historial
     * @return array{cliente:?int,confianza:string,motivo:string,imputar:array<int,float>,anticipo:float,lecturas:int}
     */
    public static function preguntar(array $ingreso, array $reglas, array $memoria, array $clientes, array $historial = []): array
    {
        if (!Ia::disponible()) {
            throw new \RuntimeException('La IA no está activada en esta instalación.');
        }
        $monto = Asignador::centavos($ingreso['monto']);
        if (Ia::modo() === 'simulado') {
            return self::normalizar(self::simulada($reglas, $clientes), $clientes, $monto) + ['lecturas' => 0];
        }
        $bloques = [['type' => 'text', 'text' => self::contexto($ingreso, $reglas, $memoria, $clientes, $historial)]];
        try {
            $texto = Ia::preguntar(self::instrucciones(), $bloques, 1000, self::$transporte, self::USO);
        } catch (\App\Core\IaSinCredito $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('La IA no pudo contestar (' . rtrim(lcfirst($e->getMessage()), '.') . ').');
        }
        $d = Ia::json($texto);
        if ($d === null) {
            throw new \RuntimeException('No se pudo entender la respuesta de la IA. Probá de nuevo.');
        }
        return self::normalizar($d, $clientes, $monto) + ['lecturas' => Ia::lecturas($bloques)];
    }

    /**
     * Lo que dijo la IA, controlado contra la deuda: solo clientes y comprobantes de la lista, nunca más que el saldo ni que el importe.
     * Si la IA no eligió comprobantes válidos, se cancela por antigüedad.
     * @param array<string,mixed> $d @param array<int,array<string,mixed>> $clientes
     * @return array{cliente:?int,confianza:string,motivo:string,imputar:array<int,float>,anticipo:float}
     */
    public static function normalizar(array $d, array $clientes, int $monto): array
    {
        $cliente = isset($d['cliente']) && is_numeric($d['cliente']) && isset($clientes[(int) $d['cliente']]) ? (int) $d['cliente'] : null;
        $conf = ['alta' => Asignador::ALTA, 'media' => Asignador::MEDIA, 'baja' => Asignador::BAJA][mb_strtolower(trim((string) ($d['confianza'] ?? '')))] ?? Asignador::BAJA;
        $motivo = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($d['motivo'] ?? '')) ?? ''), 0, 500);
        if ($cliente === null) {
            return ['cliente' => null, 'confianza' => Asignador::BAJA, 'motivo' => $motivo !== '' ? $motivo : 'La IA tampoco encontró a quién corresponde.', 'imputar' => [], 'anticipo' => round($monto / 100, 2)];
        }
        $saldos = [];
        foreach ((array) ($clientes[$cliente]['facturas'] ?? []) as $f) {
            $saldos[(int) $f['id']] = Asignador::centavos($f['saldo']);
        }
        $imputar = [];
        $usado = 0;
        foreach ((array) ($d['facturas'] ?? []) as $f) {
            $id = is_array($f) && is_numeric($f['id'] ?? null) ? (int) $f['id'] : 0;
            $imp = is_array($f) && is_numeric($f['importe'] ?? null) ? Asignador::centavos((float) $f['importe']) : 0;
            if (!isset($saldos[$id]) || $imp <= 0) {
                continue;
            }
            $imp = min($imp, $saldos[$id] - ($imputar[$id] ?? 0), $monto - $usado);
            if ($imp > 0) {
                $imputar[$id] = ($imputar[$id] ?? 0) + $imp;
                $usado += $imp;
            }
        }
        if ($imputar === [] && $saldos !== []) {
            $imputar = Asignador::porAntiguedad(array_map(static fn ($f) => ['id' => (int) $f['id'], 'saldo' => $f['saldo'], 'fecha' => (string) ($f['fecha'] ?? '')],
                (array) $clientes[$cliente]['facturas']), $monto);
            $usado = array_sum($imputar);
        }
        return ['cliente' => $cliente, 'confianza' => $conf, 'motivo' => $motivo !== '' ? $motivo : 'Sin explicación.',
            'imputar' => array_map(static fn (int $c) => round($c / 100, 2), $imputar), 'anticipo' => round(($monto - $usado) / 100, 2)];
    }

    /**
     * Modo simulado (pruebas y demo sin internet): «contesta» con el mejor candidato de las reglas, o nada.
     * @param array<string,mixed> $reglas @param array<int,array<string,mixed>> $clientes @return array<string,mixed>
     */
    public static function simulada(array $reglas, array $clientes): array
    {
        $c = $reglas['cliente'] ?? (($reglas['candidatos'] ?? [])[0]['codigo'] ?? null);
        if ($c === null || !isset($clientes[(int) $c])) {
            return ['cliente' => null, 'confianza' => 'baja', 'motivo' => 'IA simulada: no hay ninguna pista de a quién corresponde.'];
        }
        return ['cliente' => (int) $c, 'confianza' => 'media', 'facturas' => [],
            'motivo' => 'IA simulada: ' . trim((string) ($clientes[(int) $c]['razon_social'] ?? '')) . ' es el que más pistas tiene; las facturas, por antigüedad.'];
    }
}
