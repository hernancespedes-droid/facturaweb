/* Lista de comprobantes (0.91.0, D-250): el título de cada día con su total, y al tocar un renglón su hoja se ve al costado.
   Los títulos se agregan acá (no los dibuja el servidor) para que no se mezclen con los renglones del Excel. */
(function () {
  'use strict';
  var tabla = document.querySelector('[data-lis]');
  if (!tabla) { return; }
  var cuerpo = tabla.tBodies[0];
  var filas = Array.prototype.slice.call(cuerpo.rows);
  var dias = {};
  try { dias = JSON.parse(tabla.getAttribute('data-dias') || '{}') || {}; } catch (e) { dias = {}; }

  var anterior = null;
  filas.forEach(function (tr) {
    var k = tr.getAttribute('data-dia'), d = dias[k];
    if (!d || k === anterior) { return; }
    anterior = k;
    var t = document.createElement('tr'), c = document.createElement('td');
    t.className = 'dia';
    c.colSpan = 6;
    [['b', d.texto], ['span', d.fecha + ', ' + d.cantidad + (d.cantidad === 1 ? ' comprobante' : ' comprobantes')], ['strong', d.total]].forEach(function (p) {
      var el = document.createElement(p[0]); el.textContent = p[1]; c.appendChild(el);
    });
    t.appendChild(c);
    cuerpo.insertBefore(t, tr);
  });
  if (Object.keys(dias).length) { tabla.classList.add('por-dia'); }

  var lugar = document.querySelector('[data-lis-hoja]');
  if (!lugar) { return; }
  var pedido = 0;
  function alCostado() { return window.matchMedia('(min-width: 1081px)').matches; }
  function marcar(tr) { filas.forEach(function (x) { x.classList.toggle('elegida', x === tr); if (x === tr) { x.setAttribute('aria-selected', 'true'); } else { x.removeAttribute('aria-selected'); } }); }
  function mostrar(tr) {
    marcar(tr);
    var n = ++pedido;
    lugar.classList.add('cargando');
    fetch(tr.getAttribute('data-hoja'), { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
      .then(function (h) { if (n === pedido) { lugar.innerHTML = h; } })
      .catch(function () { if (n === pedido) { lugar.innerHTML = '<p class="hoja-nada">No se pudo traer el comprobante. Tocá su número para abrirlo.</p>'; } })
      .then(function () { if (n === pedido) { lugar.classList.remove('cargando'); } });
  }
  filas.forEach(function (tr) {
    tr.tabIndex = 0;
    tr.addEventListener('click', function (ev) {
      if (ev.target.closest('a, button, input')) { return; }
      if (alCostado()) { mostrar(tr); } else { window.location.href = tr.querySelector('a').href; }
    });
    tr.addEventListener('keydown', function (ev) {
      if (ev.target !== tr) { return; }
      var i = filas.indexOf(tr), otra = ev.key === 'ArrowDown' ? filas[i + 1] : (ev.key === 'ArrowUp' ? filas[i - 1] : null);
      if (otra) { ev.preventDefault(); otra.focus(); if (alCostado()) { mostrar(otra); } }
      else if (ev.key === 'Enter') { ev.preventDefault(); window.location.href = tr.querySelector('a').href; }
    });
  });
  if (filas[0]) { marcar(filas[0]); }
})();
