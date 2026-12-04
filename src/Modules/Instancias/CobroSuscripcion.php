<?php
declare(strict_types=1);

namespace App\Modules\Instancias;

use App\Core\Db;
use App\Core\Mailer;
use App\Modules\MercadoPago\MercadoPago;
use App\Modules\MercadoPago\MercadoPagoError;
use PDO;

/**
 * Cobro de la suscripción de FacturaWeb con Mercado Pago (0.72.0, D-168…D-170). Vive en el master (Instalaciones de clientes → Administrar).
 *
 * Modelo: suscripción SIN plan y CON PAGO PENDIENTE (POST /preapproval, status pending). Cada cliente tiene su importe, O&S le manda el link
 * (init_point), el cliente elige su tarjeta en Mercado Pago y desde ahí se debita sola todos los meses. Acá nunca pasa un dato de tarjeta.
 *
 *   - Las notificaciones subscription_preapproval (cambia la suscripción) y subscription_authorized_payment (una cuota) llegan por el mismo
 *     /api/v1/mercadopago/webhook firmado; siempre se vuelve a consultar a Mercado Pago (nunca se confía en el cuerpo).
 *   - Cuota cobrada → la instalación vuelve a «activa» (D-168). Cuota rechazada sin más reintentos → pasa a «aviso» si estaba activa (D-169);
 *     la suspensión (sin emitir / bloqueada) la sigue decidiendo el master a mano o con las fechas.
 *   - Una sola suscripción viva por instalación (pending, authorized o paused): para cambiar de tarjeta o de mail se cancela y se crea otra (D-170).
 */
final class CobroSuscripcion
{
    public const VIVAS = ['pending', 'authorized', 'paused'];
    public const ESTADOS = ['pending' => 'Esperando que el cliente adhiera la tarjeta', 'authorized' => 'Activa: se debita sola cada mes',
        'paused' => 'Pausada', 'cancelled' => 'Cancelada'];
    public const CUOTAS = ['aprobada' => 'Cobrada', 'rechazada' => 'Rechazada', 'reintentando' => 'Rechazada, Mercado Pago reintenta', 'programada' => 'Programada'];
    private const ACCIONES = ['pausar' => ['paused', ['authorized']], 'reactivar' => ['authorized', ['paused']], 'cancelar' => ['cancelled', ['pending', 'authorized', 'paused']]];

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Db::pdo();
    }

    /** La última suscripción de la instalación (viva o no). @return array<string,mixed>|null */
    public function actual(string $host): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mp_suscripciones WHERE instancia = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$host]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /** Estado de cobro por instalación, para la lista del panel. @return array<string,string> host => estado */
    public function estadosPorInstancia(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT instancia, estado FROM mp_suscripciones ORDER BY id') as $r) {
            $out[(string) $r['instancia']] = (string) $r['estado'];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function cuotas(int $suscripcionId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM mp_suscripciones_cuotas WHERE suscripcion_id = ? ORDER BY fecha DESC, id DESC LIMIT 36');
        $st->execute([$suscripcionId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Crea la suscripción y devuelve el link para el cliente. El importe, la frecuencia (mensual) y la moneda los pone el master, nunca el cliente.
     * @param array<string,mixed> $d mail, importe, motivo
     * @return array{ok:bool,errores:array<string,string>,suscripcion:?array}
     */
    public function crear(string $host, array $d, string $por): array
    {
        InstanciasService::config($host); // que exista
        $mail = strtolower(trim((string) ($d['mail'] ?? '')));
        $importe = \App\Core\Valida::decimal((string) ($d['importe'] ?? ''));
        $motivo = trim((string) ($d['motivo'] ?? ''));
        $errores = [];
        if (filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            $errores['mail'] = 'Poné el mail del cliente (con ese mail entra a Mercado Pago a adherir la tarjeta).';
        }
        if ($importe === null || (float) $importe < 1 || (float) $importe > 99999999) {
            $errores['importe'] = 'Importe mensual inválido.';
        }
        if ($motivo === '') {
            $motivo = 'FacturaWeb - suscripción mensual - ' . InstanciasService::nombreDe($host);
        }
        $viva = $this->actual($host);
        if ($viva !== null && in_array($viva['estado'], self::VIVAS, true)) {
            $errores['mail'] = 'Esta instalación ya tiene una suscripción de Mercado Pago. Cancelala antes de crear otra.';
        }
        if (!MercadoPago::activo()) {
            $errores['mail'] = 'Mercado Pago está apagado en el master (config/local.php → mp.modo).';
        }
        if ($errores !== []) {
            return ['ok' => false, 'errores' => $errores, 'suscripcion' => null];
        }
        $ref = 'SUS-' . strtoupper(bin2hex(random_bytes(8)));
        try {
            $mp = MercadoPago::crearSuscripcion(['referencia' => $ref, 'motivo' => $motivo, 'importe' => (float) $importe, 'mail' => $mail,
                'volver' => 'https://' . $host . '/']);
        } catch (MercadoPagoError $e) {
            return ['ok' => false, 'errores' => ['mail' => $e->getMessage()], 'suscripcion' => null];
        }
        $ahora = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO mp_suscripciones (instancia, referencia, preapproval_id, modo, estado, motivo, importe, moneda, pagador_mail, link, creado_por, creado_en, actualizado_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$host, $ref, $mp['id'], MercadoPago::letraModo(), $mp['estado'], mb_substr($motivo, 0, 120), (float) $importe, 'ARS', $mail, mb_substr($mp['link'], 0, 500),
                mb_substr($por, 0, 40), $ahora, $ahora]);
        return ['ok' => true, 'errores' => [], 'suscripcion' => $this->actual($host)];
    }

    /** Pausar, reactivar o cancelar (solo esas tres, y solo desde el estado que corresponde). @return ?string error */
    public function accion(string $host, string $accion): ?string
    {
        $s = $this->actual($host);
        if ($s === null || !isset(self::ACCIONES[$accion])) {
            return 'No hay suscripción para eso.';
        }
        [$nuevo, $desde] = self::ACCIONES[$accion];
        if (!in_array($s['estado'], $desde, true)) {
            return 'La suscripción está «' . (self::ESTADOS[$s['estado']] ?? $s['estado']) . '»: no se puede ' . $accion . '.';
        }
        try {
            MercadoPago::cambiarSuscripcion((string) $s['preapproval_id'], ['estado' => $nuevo]);
        } catch (MercadoPagoError $e) {
            return $e->getMessage();
        }
        $this->guardarEstado((int) $s['id'], $nuevo);
        return null;
    }

    /** Cambia el importe de las cuotas que vienen. @return ?string error */
    public function cambiarImporte(string $host, string $texto): ?string
    {
        $s = $this->actual($host);
        $importe = \App\Core\Valida::decimal($texto);
        if ($s === null || !in_array($s['estado'], self::VIVAS, true)) {
            return 'No hay una suscripción vigente.';
        }
        if ($importe === null || (float) $importe < 1 || (float) $importe > 99999999) {
            return 'Importe mensual inválido.';
        }
        try {
            MercadoPago::cambiarSuscripcion((string) $s['preapproval_id'], ['importe' => (float) $importe]);
        } catch (MercadoPagoError $e) {
            return $e->getMessage();
        }
        $this->pdo->prepare('UPDATE mp_suscripciones SET importe = ?, actualizado_en = ? WHERE id = ?')->execute([(float) $importe, date('Y-m-d H:i:s'), $s['id']]);
        return null;
    }

    /** Manda el link al mail del cliente. @return ?string error */
    public function enviarLink(string $host): ?string
    {
        $s = $this->actual($host);
        if ($s === null || $s['estado'] !== 'pending') {
            return 'No hay un link pendiente para mandar.';
        }
        $texto = "Hola,\n\nPara pagar la suscripción mensual de FacturaWeb (" . $host . ") con débito automático entrá a este link de Mercado Pago y elegí tu tarjeta:\n\n"
            . $s['link'] . "\n\nImporte mensual: " . plata_dec((float) $s['importe']) . ".\nDesde ahí la cuota se debita sola todos los meses; podés darla de baja cuando quieras desde Mercado Pago.\n\n"
            . "Organización & Sistemas";
        return Mailer::enviar([(string) $s['pagador_mail']], 'Suscripción de FacturaWeb: adherí el débito automático', $texto);
    }

    /** Trae el estado de Mercado Pago (botón «Actualizar» y notificación subscription_preapproval). @return ?string error */
    public function sincronizar(string $preapprovalId): ?string
    {
        $s = $this->porPreapproval($preapprovalId);
        if ($s === null) {
            return 'La suscripción no es de este sistema.';
        }
        if ($s['modo'] === 'S') {
            return null; // la simulada no existe en Mercado Pago
        }
        $mp = MercadoPago::suscripcion($preapprovalId);
        if ($mp === null || $mp['referencia'] !== $s['referencia']) {
            return 'Mercado Pago no reconoce esa suscripción.';
        }
        $this->guardarEstado((int) $s['id'], $mp['estado']);
        if ($mp['importe'] > 0) {
            $this->pdo->prepare('UPDATE mp_suscripciones SET importe = ? WHERE id = ?')->execute([$mp['importe'], $s['id']]);
        }
        return null;
    }

    /** Notificación subscription_authorized_payment: consulta la cuota en Mercado Pago y la registra. */
    public function notificacionCuota(string $cuotaId): void
    {
        $c = MercadoPago::cuota($cuotaId);
        if ($c !== null) {
            $this->registrarCuota($c);
        }
    }

    /**
     * Registra una cuota (idempotente: la misma cuota con el mismo estado no hace nada dos veces) y mueve el estado de la instalación.
     * @param array{id:string,suscripcion:string,estado:string,pago_id:?string,pago_estado:string,detalle:string,importe:float,fecha:string} $c
     * @return ?string el estado registrado, o null si la cuota no es de una suscripción de acá
     */
    public function registrarCuota(array $c): ?string
    {
        $s = $this->porPreapproval($c['suscripcion']);
        if ($s === null) {
            return null;
        }
        $estado = match (true) {
            $c['pago_estado'] === 'approved' => 'aprobada',
            $c['estado'] === 'recycling' => 'reintentando',
            in_array($c['pago_estado'], ['rejected', 'cancelled'], true) => 'rechazada',
            default => 'programada',
        };
        $st = $this->pdo->prepare('SELECT estado FROM mp_suscripciones_cuotas WHERE cuota_id = ?');
        $st->execute([$c['id']]);
        $antes = $st->fetchColumn();
        if ($antes === 'aprobada' || $antes === $estado) {
            return $estado; // ya registrada (una cobrada no vuelve atrás)
        }
        $ahora = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO mp_suscripciones_cuotas (suscripcion_id, cuota_id, mp_pago_id, estado, detalle, importe, fecha, actualizado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE mp_pago_id = VALUES(mp_pago_id), estado = VALUES(estado), detalle = VALUES(detalle), importe = VALUES(importe), actualizado_en = VALUES(actualizado_en)')
            ->execute([$s['id'], $c['id'], $c['pago_id'], $estado, $c['detalle'], $c['importe'], $c['fecha'], $ahora]);
        $host = (string) $s['instancia'];
        try {
            $hoy = Suscripcion::estado((array) (InstanciasService::config($host)['suscripcion'] ?? []));
        } catch (\RuntimeException) {
            return $estado; // la instalación ya no existe (baja): queda el registro
        }
        if ($estado === 'aprobada') {
            if ($s['estado'] === 'pending') {
                $this->guardarEstado((int) $s['id'], 'authorized');
            }
            if ($hoy !== 'activa') {
                InstanciasService::fijarSuscripcion($host, 'activa'); // D-168
            }
        } elseif ($estado === 'rechazada' && $hoy === 'activa') {
            InstanciasService::fijarSuscripcion($host, 'aviso', 'No se pudo cobrar la cuota de FacturaWeb con tu tarjeta en Mercado Pago. Revisá la tarjeta o comunicate con O&S.'); // D-169
        }
        return $estado;
    }

    // ---------------------------------------------------------------- simulador (mp.modo = simulado)

    /** El cliente «adhiere la tarjeta» en el simulador. */
    public function simularAutorizar(string $referencia): bool
    {
        $s = $this->porReferencia($referencia);
        if ($s === null || $s['modo'] !== 'S' || $s['estado'] !== 'pending') {
            return false;
        }
        $this->guardarEstado((int) $s['id'], 'authorized');
        return true;
    }

    /** Simula el débito de una cuota (cobrada o rechazada definitiva). */
    public function simularCuota(string $referencia, bool $cobrada): ?string
    {
        $s = $this->porReferencia($referencia);
        if ($s === null || $s['modo'] !== 'S' || $s['estado'] !== 'authorized') {
            return null;
        }
        return $this->registrarCuota(['id' => (string) random_int(100000000, 999999999), 'suscripcion' => (string) $s['preapproval_id'], 'estado' => 'processed',
            'pago_id' => (string) random_int(100000000, 999999999), 'pago_estado' => $cobrada ? 'approved' : 'rejected', 'detalle' => $cobrada ? 'accredited' : 'cc_rejected_insufficient_amount',
            'importe' => (float) $s['importe'], 'fecha' => date('Y-m-d H:i:s')]);
    }

    /** @return array<string,mixed>|null */
    public function porReferencia(string $referencia): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mp_suscripciones WHERE referencia = ?');
        $st->execute([$referencia]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /** @return array<string,mixed>|null */
    private function porPreapproval(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        $st = $this->pdo->prepare('SELECT * FROM mp_suscripciones WHERE preapproval_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    private function guardarEstado(int $id, string $estado): void
    {
        $estado = $estado === 'canceled' ? 'cancelled' : $estado; // Mercado Pago usa «cancelled»; por las dudas se acepta la otra grafía
        if (!isset(self::ESTADOS[$estado])) {
            return; // un estado que Mercado Pago agregue y no conocemos: no se pisa el último conocido
        }
        $this->pdo->prepare('UPDATE mp_suscripciones SET estado = ?, actualizado_en = ? WHERE id = ?')->execute([$estado, date('Y-m-d H:i:s'), $id]);
    }
}
