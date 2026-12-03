// Stock → «Ingreso desde la factura del proveedor» (0.71.0).
// Subir: junta las fotos de la cámara (una por hoja) y los archivos elegidos (imágenes o PDF, hasta 5) en el mismo campo; las fotos grandes se achican
// en el navegador (1600 px, JPG) para no chocar con el límite de subida del hosting. Revisar: tildados, suma de cantidad × costo, elegir un candidato.
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var MAX = 5, LADO = 1600;

  var f = document.querySelector('form[data-stock-factura]');
  if (f) {
    var campo = f.querySelector('[data-factura-archivos]'), camara = f.querySelector('[data-factura-camara]');
    var listaUl = f.querySelector('[data-factura-lista]'), enviar = f.querySelector('[data-factura-enviar]');
    var puede = !!(window.DataTransfer && document.createElement('canvas').toBlob);
    var archivos = [];
    if (!puede && camara) { camara.name = 'archivos[]'; } // navegador viejo: cada campo sube lo suyo

    function achicar(a) {
      return new Promise(function (ok) {
        if (!puede || !/^image\/(jpeg|png|webp)$/.test(a.type) || a.size < 1.5 * 1024 * 1024) { ok(a); return; }
        var im = new Image(), u = URL.createObjectURL(a);
        im.onload = function () {
          var k = Math.min(1, LADO / Math.max(im.naturalWidth, im.naturalHeight));
          var c = document.createElement('canvas');
          c.width = Math.round(im.naturalWidth * k); c.height = Math.round(im.naturalHeight * k);
          c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
          c.toBlob(function (b) { ok(b ? new File([b], (a.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : a); }, 'image/jpeg', 0.85);
        };
        im.onerror = function () { ok(a); };
        im.src = u;
      });
    }
    function dibujar() {
      if (puede) {
        var dt = new DataTransfer();
        archivos.forEach(function (a) { dt.items.add(a); });
        campo.files = dt.files;
      }
      listaUl.innerHTML = '';
      archivos.forEach(function (a, i) {
        var li = document.createElement('li');
        if (/^image\//.test(a.type)) {
          var img = document.createElement('img'); img.src = URL.createObjectURL(a); img.alt = 'Hoja ' + (i + 1); img.className = 'foto-vista'; li.appendChild(img);
        } else {
          var s = document.createElement('span'); s.className = 'badge'; s.textContent = 'PDF'; li.appendChild(s);
        }
        var n = document.createElement('span'); n.textContent = ' ' + (a.name || 'archivo') + ' '; li.appendChild(n);
        var q = document.createElement('button'); q.type = 'button'; q.className = 'btn btn-ghost btn-sm'; q.textContent = 'Quitar';
        q.addEventListener('click', function () { archivos.splice(i, 1); dibujar(); });
        li.appendChild(q);
        listaUl.appendChild(li);
      });
      listaUl.hidden = archivos.length === 0;
      enviar.disabled = puede ? archivos.length === 0 : false;
    }
    function sumar(lista) {
      var nuevos = Array.prototype.slice.call(lista || []);
      if (!puede) { enviar.disabled = false; return; }
      Promise.all(nuevos.map(achicar)).then(function (listos) {
        var sobran = 0;
        listos.forEach(function (a) { if (archivos.length < MAX) archivos.push(a); else sobran++; });
        if (sobran) alert('Se leen hasta ' + MAX + ' archivos juntos (las hojas de una misma factura).');
        dibujar();
      });
    }
    campo.addEventListener('change', function () { if (puede) { sumar(campo.files); } else { enviar.disabled = false; } });
    if (camara) camara.addEventListener('change', function () { if (puede) { sumar(camara.files); camara.value = ''; } else { enviar.disabled = false; } });
    f.addEventListener('submit', function () {
      enviar.disabled = true;
      f.querySelector('[data-factura-leyendo]').hidden = false;
    });
  }

  var r = document.querySelector('form[data-factura-revisar]');
  if (!r) return;
  var num = function (s) { return window.Vuelto && Vuelto.num ? Vuelto.num(s) : parseFloat(String(s || '').replace(/\./g, '').replace(',', '.')) || 0; };
  function filas() { return Array.prototype.slice.call(r.querySelectorAll('[data-factura-fila]')); }
  function recalcular() {
    var t = 0, suma = 0, sin = 0;
    filas().forEach(function (tr) {
      var usar = tr.querySelector('[data-factura-usar]').checked, art = tr.querySelector('[data-factura-articulo]').value.trim();
      tr.classList.toggle('fila-error', usar && art === '');
      tr.classList.toggle('muted', !usar);
      if (!usar) return;
      t++;
      if (art === '') sin++;
      var c = tr.querySelector('[data-factura-costo]');
      if (c) suma += num(tr.querySelector('[data-factura-cant]').value) * num(c.value);
    });
    r.querySelector('[data-factura-tildados]').textContent = t;
    r.querySelector('[data-factura-sin-articulo]').textContent = sin;
    var s = r.querySelector('[data-factura-suma]');
    if (s) s.textContent = '$ ' + suma.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function marcarElegido(tr) {
    var b = tr.querySelector('[data-factura-estado]');
    if (b) { b.textContent = 'Elegido'; b.className = 'badge badge-ok'; }
    tr.querySelector('[data-factura-usar]').checked = true;
  }
  r.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-candidato]');
    if (!b) return;
    var a = JSON.parse(b.getAttribute('data-candidato')), tr = b.closest('[data-factura-fila]'), inp = tr.querySelector('[data-factura-articulo]');
    inp.value = a.codigo;
    var host = inp.closest('.campo-con-boton') || inp, et = host.parentNode.querySelector('[data-buscador-etiqueta]');
    if (!et) { et = document.createElement('small'); et.className = 'muted'; et.setAttribute('data-buscador-etiqueta', ''); host.insertAdjacentElement('afterend', et); }
    et.textContent = a.descripcion || '';
    marcarElegido(tr);
    recalcular();
  });
  r.addEventListener('buscador:elegido', function (ev) { var tr = ev.target.closest('[data-factura-fila]'); if (tr) { marcarElegido(tr); recalcular(); } });
  r.addEventListener('input', recalcular);
  r.addEventListener('change', recalcular);
  var todas = r.querySelector('[data-factura-todas]');
  if (todas) todas.addEventListener('change', function () { filas().forEach(function (tr) { tr.querySelector('[data-factura-usar]').checked = todas.checked; }); recalcular(); });
  recalcular();
});
