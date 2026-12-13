<?php
declare(strict_types=1);

namespace App\Modules\Ia;

use App\Core\Ia;
use App\Core\IaSinCredito;
use App\Http\Request;
use App\Http\Response;
use App\Modules\Instancias\InstanciasService;

/**
 * IA incluida, del lado del master (0.80.0, D-194): las instalaciones de clientes piden acá la IA con su clave de soporte (sin sesión ni CSRF).
 *   POST /api/v1/ia/preguntar  pedido = JSON {instrucciones, contenido, max_tokens, uso, usuario}
 *   GET|POST /api/v1/ia/saldo  saldo de lecturas y últimos consumos
 * Solo responde en la principal. El master reserva las lecturas, llama a Anthropic con su clave, anota tokens y costo y, si la llamada falla, las devuelve.
 */
final class IaApi
{
    /** @var array<int,string> tipos de bloque que se aceptan del cliente (nada de herramientas ni otras cosas de la API) */
    private const BLOQUES = ['text', 'image', 'document'];

    private static function instancia(Request $req): ?string
    {
        if (!InstanciasService::disponible()) {
            return null;
        }
        $host = strtolower(trim((string) ($req->server['HTTP_X_FW_INSTANCIA'] ?? '')));
        $clave = (string) ($req->server['HTTP_X_FW_CLAVE'] ?? '');
        if ($host === '' || $clave === '' || !InstanciasService::hostValido($host)) {
            return null;
        }
        $esperada = InstanciasService::claveSoporte($host);
        return $esperada !== null && hash_equals($esperada, $clave) ? $host : null;
    }

    private static function rechazo(): Response
    {
        usleep(300000);
        return Response::json(['ok' => false, 'error' => 'O&S no reconoció esta instalación para usar la IA.'], 401);
    }

    public static function saldo(Request $req, array $params): Response
    {
        $i = self::instancia($req);
        if ($i === null) {
            return self::rechazo();
        }
        $m = new MedidorIa();
        return Response::json(['ok' => true, 'saldo' => $m->saldo($i), 'ultimos' => $m->ultimos($i), 'paquetes' => array_map(
            static fn (array $p): array => ['lecturas' => (int) $p['lecturas'], 'creado_en' => (string) $p['creado_en'], 'nota' => (string) $p['nota']], $m->paquetes($i))]);
    }

    public static function preguntar(Request $req, array $params): Response
    {
        $i = self::instancia($req);
        if ($i === null) {
            return self::rechazo();
        }
        if (Ia::modo() === 'apagado') {
            return Response::json(['ok' => false, 'error' => 'El servicio de IA de O&S no está disponible en este momento.'], 503);
        }
        $raw = (string) ($req->post['pedido'] ?? '');
        if (strlen($raw) > Ia::MAX_BYTES * 1.4) {
            return Response::json(['ok' => false, 'error' => 'Lo que se quiere leer es muy pesado (hasta ' . (Ia::MAX_BYTES >> 20) . ' MB por vez).'], 413);
        }
        $p = json_decode($raw, true);
        $contenido = is_array($p) ? $p['contenido'] ?? null : null;
        if (!is_array($contenido) || $contenido === [] || trim((string) ($p['instrucciones'] ?? '')) === '') {
            return Response::json(['ok' => false, 'error' => 'Pedido de IA inválido.'], 422);
        }
        foreach ($contenido as $b) {
            if (!is_array($b) || !in_array($b['type'] ?? '', self::BLOQUES, true)) {
                return Response::json(['ok' => false, 'error' => 'Pedido de IA inválido.'], 422);
            }
        }
        $lecturas = Ia::lecturas($contenido);
        if ($lecturas > Ia::MAX_PAGINAS) {
            return Response::json(['ok' => false, 'error' => 'Hasta ' . Ia::MAX_PAGINAS . ' páginas por vez: partí el documento.'], 413);
        }
        $uso = (string) ($p['uso'] ?? '');
        $m = new MedidorIa();
        try {
            $id = $m->reservar($i, $lecturas, $uso, (string) ($p['usuario'] ?? ''));
        } catch (IaSinCredito $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage(), 'sin_credito' => true, 'saldo' => $m->saldo($i)], 402);
        }
        try {
            $r = Ia::llamar((string) $p['instrucciones'], $contenido, max(256, min(16000, (int) ($p['max_tokens'] ?? 4000))), null, $uso);
        } catch (\Throwable $e) {
            $m->devolver($id, $e->getMessage());
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
        $m->cerrar($id, $r['entrada'], $r['salida'], $r['modelo']);
        return Response::json(['ok' => true, 'texto' => $r['texto'], 'lecturas' => $lecturas, 'saldo' => $m->saldo($i)]);
    }
}
