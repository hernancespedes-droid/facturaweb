/* Asistente de IA flotante (0.87.0, D-228…D-230).
 * La burbuja abre el panel; la conversación queda en sessionStorage (por usuario y pestaña) para seguirla al cambiar de pantalla.
 * Cada pregunta va por fetch a /asistente/preguntar con las últimas preguntas y respuestas, la pantalla actual y su título.
 * Las respuestas vienen en markdown simple: se escapa todo y solo se arman negritas, listas y enlaces a direcciones del sistema (empiezan con «/»). */
(function () {
  'use strict';

  var MAX_TURNOS = 6;
  /** Barras fijas al pie (totales de la factura, cobrar, carrito del kiosco en el celular…): la burbuja se corre arriba de ellas para no taparlas. */
  var AL_PIE = '.totales-fijos, .fac-der .actions, .barra-cobrar, .grilla-guardar, .kiosco-carrito, .cobro-resumen, .mp-avisos, .scroll-flotante';

  function iniciar(raiz) {
    var abrir = raiz.querySelector('[data-asis-abrir]');
    var panel = raiz.querySelector('.asis-panel');
    var cerrar = raiz.querySelector('[data-asis-cerrar]');
    var lista = raiz.querySelector('[data-asis-mensajes]');
    var form = raiz.querySelector('[data-asis-form]');
    var campo = raiz.querySelector('[data-asis-pregunta]');
    var sugerencias = raiz.querySelector('[data-asis-sugerencias]');
    var nueva = raiz.querySelector('[data-asis-nueva]');
    var clave = 'fw-asistente-' + (raiz.getAttribute('data-usuario') || '0');
    var estado = leer();
    var ocupado = false;

    function leer() {
      try {
        var d = JSON.parse(sessionStorage.getItem(clave) || '{}');
        return { abierto: !!d.abierto, turnos: Array.isArray(d.turnos) ? d.turnos : [] };
      } catch (e) {
        return { abierto: false, turnos: [] };
      }
    }

    function guardar() {
      try { sessionStorage.setItem(clave, JSON.stringify(estado)); } catch (e) { /* navegador sin almacenamiento: sigue igual */ }
    }

    function mostrar(abierto, enfocar) {
      estado.abierto = abierto;
      guardar();
      panel.hidden = !abierto;
      raiz.classList.toggle('abierto', abierto);
      raiz.style.bottom = '';
      abrir.setAttribute('aria-expanded', abierto ? 'true' : 'false');
      if (abierto) {
        abajo();
        if (enfocar !== false) {
          (campo || cerrar).focus();
        }
      } else if (enfocar !== false) {
        abrir.focus();
      }
    }

    function esc(t) {
      return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function enLinea(t) {
      t = esc(t);
      t = t.replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
      return t.replace(/\[([^\]]+)\]\((\/[^)\s]*)\)/g, function (m, texto, dir) {
        if (dir.indexOf('//') === 0) {
          return texto;
        }
        return '<a href="' + dir + '">' + texto + '</a>';
      });
    }

    /** Markdown simple → HTML seguro (párrafos, listas con «- » o «1. », negrita y enlaces internos). */
    function html(md) {
      var out = [];
      var tipo = null;
      String(md).split(/\r?\n/).forEach(function (renglon) {
        var r = renglon.trim();
        var m = r.match(/^(?:[-*•]\s+|(\d+)[.)]\s+)(.*)$/);
        if (m) {
          var t = m[1] ? 'ol' : 'ul';
          if (tipo !== t) {
            if (tipo) { out.push('</' + tipo + '>'); }
            out.push('<' + t + '>');
            tipo = t;
          }
          out.push('<li>' + enLinea(m[2]) + '</li>');
          return;
        }
        if (tipo) { out.push('</' + tipo + '>'); tipo = null; }
        if (r !== '') { out.push('<p>' + enLinea(r.replace(/^#+\s*/, '')) + '</p>'); }
      });
      if (tipo) { out.push('</' + tipo + '>'); }
      return out.join('');
    }

    function burbuja(clase, contenido, comoHtml) {
      var d = document.createElement('div');
      d.className = 'asis-msg ' + clase;
      if (comoHtml) { d.innerHTML = contenido; } else { d.textContent = contenido; }
      lista.appendChild(d);
      abajo();
      return d;
    }

    function abajo() {
      if (lista) { lista.scrollTop = lista.scrollHeight; }
    }

    function dibujar() {
      lista.querySelectorAll('.asis-msg:not(.asis-hola)').forEach(function (n) { n.remove(); });
      estado.turnos.forEach(function (t) {
        burbuja('asis-msg-yo', t.p);
        burbuja('asis-msg-ia', html(t.r), true);
      });
      if (sugerencias) { sugerencias.hidden = estado.turnos.length > 0; }
    }

    function titulo() {
      var h = document.querySelector('main h1');
      return h ? h.textContent.trim().slice(0, 120) : document.title.slice(0, 120);
    }

    function enviar(pregunta) {
      pregunta = (pregunta || '').trim();
      if (pregunta === '' || ocupado) { return; }
      ocupado = true;
      if (sugerencias) { sugerencias.hidden = true; }
      burbuja('asis-msg-yo', pregunta);
      var espera = burbuja('asis-msg-ia', '<span class="asis-pensando" aria-label="Pensando"><i></i><i></i><i></i></span>', true);
      campo.value = '';
      ajustar();
      var datos = new FormData();
      datos.append(raiz.getAttribute('data-csrf-campo'), raiz.getAttribute('data-csrf'));
      datos.append('pregunta', pregunta);
      datos.append('historial', JSON.stringify(estado.turnos.slice(-MAX_TURNOS)));
      datos.append('pantalla', location.pathname + location.search);
      datos.append('titulo', titulo());
      fetch(raiz.getAttribute('data-url'), { method: 'POST', body: datos, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) {
          return r.json().catch(function () { return { ok: false, error: r.status === 419 || r.status === 403 ? 'La sesión venció: recargá la página.' : 'No se pudo consultar al asistente.' }; });
        })
        .then(function (d) {
          espera.remove();
          if (d && d.ok) {
            estado.turnos.push({ p: pregunta, r: String(d.texto || '') });
            estado.turnos = estado.turnos.slice(-20);
            guardar();
            burbuja('asis-msg-ia', html(d.texto || ''), true);
            return;
          }
          error((d && d.error) || 'No se pudo consultar al asistente.', pregunta, d && (d.sin_credito || d.invitacion));
        })
        .catch(function () {
          espera.remove();
          error('No hay conexión con el sistema. Revisá internet y volvé a probar.', pregunta, false);
        })
        .then(function () {
          ocupado = false;
          campo.focus();
        });
    }

    function error(texto, pregunta, sinCredito) {
      var d = burbuja('asis-msg-error', '<p>' + esc(texto) + '</p>', true);
      d.setAttribute('data-asis-error', '');
      if (sinCredito) {
        d.insertAdjacentHTML('beforeend', '<p>Pedile más lecturas de IA a O&amp;S desde Ayuda → Soporte.</p>');
        return;
      }
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-ghost btn-sm';
      b.textContent = 'Volver a probar';
      b.addEventListener('click', function () {
        d.remove();
        lista.querySelectorAll('.asis-msg-yo').forEach(function (n, i, todos) { if (i === todos.length - 1) { n.remove(); } });
        enviar(pregunta);
      });
      d.appendChild(b);
    }

    function ajustar() {
      if (!campo) { return; }
      campo.style.height = 'auto';
      campo.style.height = Math.min(campo.scrollHeight + 2, 140) + 'px';
    }

    abrir.addEventListener('click', function () { mostrar(true); });
    cerrar.addEventListener('click', function () { mostrar(false); });
    raiz.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !panel.hidden) {
        e.preventDefault();
        mostrar(false);
      }
    });
    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        enviar(campo.value);
      });
      campo.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
          e.preventDefault();
          enviar(campo.value);
        }
      });
      campo.addEventListener('input', ajustar);
      if (sugerencias) {
        sugerencias.addEventListener('click', function (e) {
          var b = e.target.closest('[data-asis-sugerencia]');
          if (b) { enviar(b.textContent); }
        });
      }
      if (nueva) {
        nueva.addEventListener('click', function () {
          estado.turnos = [];
          guardar();
          dibujar();
          campo.focus();
        });
      }
      dibujar();
    }
    if (estado.abierto) { mostrar(true, false); }

    var pendiente = false;
    function acomodar() {
      pendiente = false;
      if (raiz.classList.contains('abierto')) { raiz.style.bottom = ''; return; }
      var margen = window.innerWidth <= 640 ? 12 : 18;
      var b = abrir.getBoundingClientRect();
      if (window.innerWidth > 820 && document.documentElement.getAttribute('data-skin') !== 'original') { margen = 0; } // lengüeta pegada al borde (0.90.0)
      var alto = b.height || 52;
      var abajoPx = margen;
      document.querySelectorAll(AL_PIE).forEach(function (el) {
        var r = el.getBoundingClientRect();
        if (r.width === 0 || r.height === 0 || r.right < b.left || r.left > b.right || r.top >= window.innerHeight) { return; }
        if (r.bottom > window.innerHeight - margen - alto) {
          abajoPx = Math.max(abajoPx, window.innerHeight - r.top + 10);
        }
      });
      raiz.style.bottom = Math.min(abajoPx, window.innerHeight * 0.7) + 'px';
    }
    function pedir() {
      if (!pendiente) { pendiente = true; window.requestAnimationFrame(acomodar); }
    }
    window.addEventListener('scroll', pedir, { passive: true });
    window.addEventListener('resize', pedir);
    setInterval(pedir, 800);
    acomodar();
  }

  function arrancar() {
    document.querySelectorAll('[data-asistente]').forEach(iniciar);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', arrancar);
  } else {
    arrancar();
  }
})();
