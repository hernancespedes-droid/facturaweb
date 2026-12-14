/*
 * Cobros de Mercado Pago sin asignar (0.85.0).
 *  - Bandeja: pregunta cada 10 segundos (la campanita de mp-ingresos.js) y, cuando entra plata, vuelve a pedir la bandeja y la reemplaza sin recargar
 *    (así el sonido sigue habilitado). «Probar sonido» habilita y prueba el audio del navegador.
 *  - Asignar a mano: suma lo que se cancela y lo que queda a cuenta; no deja cancelar más de lo que entró.
 */
(function () {
  'use strict';
  function num(v) { return window.Vuelto && Vuelto.num ? Vuelto.num(v) : parseFloat(String(v || '').replace(/\./g, '').replace(',', '.')) || 0; }
  function plata(v) { return '$ ' + v.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

  var probar = document.querySelector('[data-mp-probar-sonido]');
  if (probar) probar.addEventListener('click', function () { if (window.MpIngresos) window.MpIngresos.probar(); });

  var bandeja = document.querySelector('[data-mp-bandeja]');
  if (bandeja) {
    // mp-ingresos.js se carga después del contenido: se le pide el intervalo cuando ya corrieron todos los scripts
    document.addEventListener('DOMContentLoaded', function () { if (window.MpIngresos && window.MpIngresos.intervalo) window.MpIngresos.intervalo(10000); });
    var conocidos = {};
    bandeja.querySelectorAll('[data-mp-fila]').forEach(function (tr) { conocidos[tr.getAttribute('data-mp-fila')] = true; });
    var actualizar = function () {
      var foco = document.activeElement;
      if (foco && bandeja.contains(foco) && /INPUT|SELECT|TEXTAREA/.test(foco.tagName)) return;
      fetch(bandeja.getAttribute('data-url'), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.text() : null; })
        .then(function (html) {
          if (html === null) return;
          bandeja.innerHTML = html;
          bandeja.querySelectorAll('[data-mp-fila]').forEach(function (tr) {
            var id = tr.getAttribute('data-mp-fila');
            if (!conocidos[id]) { tr.classList.add('mp-fila-nueva'); conocidos[id] = true; }
          });
          document.dispatchEvent(new CustomEvent('mp-bandeja-actualizada'));
        })
        .catch(function () {});
    };
    document.addEventListener('mp-ingresos', actualizar);

    // Confirmar, «No es cobranza» y «Deshacer» se mandan sin salir de la pantalla: si la página se recargara, el navegador volvería a dejar
    // el sonido en pausa hasta el próximo toque y la siguiente transferencia no sonaría. Se toma de la respuesta la bandeja, lo reciente y los mensajes.
    var mensajes = document.querySelector('[data-mp-mensajes]');
    var recientes = document.querySelector('[data-mp-recientes-caja]');
    document.addEventListener('submit', function (ev) {
      var f = ev.target;
      if (ev.defaultPrevented || !(bandeja.contains(f) || (recientes && recientes.contains(f))) || (f.method || '').toLowerCase() !== 'post' || !window.fetch || !window.DOMParser) return;
      ev.preventDefault();
      var b = f.querySelector('button[type=submit]');
      if (b) b.disabled = true;
      fetch(f.action, { method: 'POST', body: new FormData(f), credentials: 'same-origin' })
        .then(function (r) { return r.text(); })
        .then(function (html) {
          var doc = new DOMParser().parseFromString(html, 'text/html');
          var nb = doc.querySelector('[data-mp-bandeja]'), nr = doc.querySelector('[data-mp-recientes-caja]');
          if (!nb) { location.reload(); return; }
          bandeja.innerHTML = nb.innerHTML;
          bandeja.querySelectorAll('[data-mp-fila]').forEach(function (tr) { conocidos[tr.getAttribute('data-mp-fila')] = true; });
          if (nr && recientes) recientes.innerHTML = nr.innerHTML;
          if (mensajes) {
            mensajes.innerHTML = '';
            doc.querySelectorAll('main > .alerta').forEach(function (a) { mensajes.appendChild(document.importNode(a, true)); });
          }
          document.dispatchEvent(new CustomEvent('mp-bandeja-actualizada'));
        })
        .catch(function () { f.submit(); });
    });
  }

  var form = document.querySelector('[data-mp-asignar-form]');
  if (form) {
    var monto = parseFloat(form.getAttribute('data-monto')) || 0;
    var cancela = form.querySelector('[data-mp-cancela]');
    var aCuenta = form.querySelector('[data-mp-a-cuenta]');
    var deMas = form.querySelector('[data-mp-de-mas]');
    var boton = form.querySelector('[data-mp-asignar-confirmar]');
    var sumar = function () {
      var t = 0;
      form.querySelectorAll('[data-mp-imputar]').forEach(function (i) { t += num(i.value); });
      t = Math.round(t * 100) / 100;
      cancela.textContent = plata(t);
      aCuenta.textContent = plata(Math.max(0, Math.round((monto - t) * 100) / 100));
      var mal = t > monto + 0.004;
      deMas.hidden = !mal;
      boton.disabled = mal;
    };
    form.addEventListener('input', sumar);
    sumar();
  }
})();
