<?php
declare(strict_types=1);

namespace App\Modules\Asistente;

use App\Core\IaSinCredito;
use App\Http\Request;
use App\Http\Response;

/** Asistente de IA flotante (0.87.0): POST /asistente/preguntar (pregunta, historial JSON, pantalla, titulo) → JSON. */
final class AsistenteController
{
    public static function preguntar(Request $req, array $params): Response
    {
        if (Asistente::estado() !== 'activo') {
            return Response::json(['ok' => false, 'invitacion' => true, 'error' => 'El asistente se activa con la IA incluida de O&S.'], 402);
        }
        $historial = json_decode((string) ($req->post['historial'] ?? '[]'), true);
        $historial = is_array($historial) ? array_filter($historial, 'is_array') : [];
        if (!Asistente::dentroDelTope(time())) {
            return Response::json(['ok' => false, 'error' => 'Hiciste muchas preguntas seguidas. Esperá un rato y volvé a probar.'], 429);
        }
        try {
            $r = Asistente::preguntar((string) ($req->post['pregunta'] ?? ''), $historial, (string) ($req->post['pantalla'] ?? ''), (string) ($req->post['titulo'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (IaSinCredito $e) {
            return Response::json(['ok' => false, 'sin_credito' => true, 'error' => $e->getMessage()], 402);
        } catch (\RuntimeException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
        return Response::json(['ok' => true] + $r);
    }
}
