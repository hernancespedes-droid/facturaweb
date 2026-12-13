<?php
/**
 * Asistente de IA flotante (0.87.0, D-228…D-230): burbuja abajo a la derecha en todas las pantallas con sesión.
 * Con IA incluida contesta (asistente.js); sin ella muestra la invitación a contratarla (regla de Hernán: nunca gratis).
 */
use App\Core\Modulos;
use App\Modules\Asistente\Asistente;

$asisEstado = Asistente::estado();
$asisSoporte = \App\Core\Menu::visible('soporte');
?>
<div class="asis" data-asistente data-estado="<?= e($asisEstado) ?>" data-url="<?= e(url('/asistente/preguntar')) ?>"
    data-csrf-campo="<?= e(\App\Core\Csrf::CAMPO) ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>" data-usuario="<?= (int) \App\Modules\Auth\Auth::id() ?>">
    <button type="button" class="asis-burbuja" data-asis-abrir aria-expanded="false" aria-controls="asis-panel" title="Preguntale al asistente cómo se hace algo">
        <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M4 5h16v11H9l-5 4z"/><path d="M12 8.2l.8 1.8 1.8.8-1.8.8-.8 1.8-.8-1.8-1.8-.8 1.8-.8z"/></svg>
        <span class="asis-burbuja-txt">¿Cómo se hace?</span>
    </button>
    <section class="asis-panel" id="asis-panel" role="dialog" aria-modal="false" aria-labelledby="asis-titulo" hidden>
        <header class="asis-cab">
            <div><p class="asis-sello">✨ Con IA</p><h2 id="asis-titulo">Asistente de FacturaWeb</h2></div>
            <?php if ($asisEstado === 'activo'): ?><button type="button" class="btn btn-ghost btn-sm" data-asis-nueva title="Empezar una conversación nueva">Nueva</button><?php endif; ?>
            <button type="button" class="asis-cerrar" data-asis-cerrar aria-label="Cerrar el asistente">✕</button>
        </header>
        <?php if ($asisEstado === 'activo'): ?>
            <div class="asis-mensajes" data-asis-mensajes aria-live="polite">
                <div class="asis-msg asis-msg-ia asis-hola">
                    <p>¡Hola! Preguntame cómo se hace algo en el sistema, dónde está una opción o qué significa esta pantalla.</p>
                </div>
            </div>
            <div class="asis-sugerencias" data-asis-sugerencias>
                <button type="button" data-asis-sugerencia>¿Qué puedo hacer en esta pantalla?</button>
                <button type="button" data-asis-sugerencia>¿Cómo hago una nota de crédito?</button>
                <button type="button" data-asis-sugerencia>¿Cómo cobro una factura a cuenta corriente?</button>
                <?php if (Modulos::activo('caja')): ?><button type="button" data-asis-sugerencia>¿Cómo cierro la caja?</button><?php endif; ?>
            </div>
            <form class="asis-form" data-asis-form>
                <textarea name="pregunta" rows="2" maxlength="<?= Asistente::MAX_PREGUNTA ?>" placeholder="Escribí tu consulta…" aria-label="Tu consulta" data-asis-pregunta></textarea>
                <button type="submit" class="btn" data-asis-enviar aria-label="Enviar consulta">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 12l16-8-6 16-2-6z"/></svg>
                </button>
            </form>
            <p class="asis-pie">Responde sobre cómo usar el sistema. Cada pregunta usa 1 lectura de IA.</p>
        <?php else: ?>
            <div class="asis-invitacion" data-asis-invitacion>
                <p class="gr-ia-sello">Con IA incluida</p>
                <h3>Tu ayudante para usar FacturaWeb</h3>
                <p>Preguntale en tus palabras cómo hacer una nota de crédito, dónde está el cierre de caja o qué significa una opción, y te contesta al instante con el enlace a la pantalla.</p>
                <p>Se activa con las lecturas de IA de tu plan.</p>
                <?php if ($asisSoporte): ?><a class="btn btn-sm" href="<?= e(url('/soporte/nuevo')) ?>">Quiero activarlo</a>
                <?php else: ?><p class="small muted">Consultá a O&amp;S para activarlo.</p><?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
<script src="<?= e(asset('assets/asistente.js')) ?>" defer></script>
