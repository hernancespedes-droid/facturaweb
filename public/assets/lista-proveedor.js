// Artículos → Lista de precios del proveedor (0.80.0).
// 1) Subir: junta «Elegir la lista» y «Sacar una foto» (una por página), muestra lo elegido y achica las fotos grandes antes de mandarlas.
// 2) Revisar: elegir un artículo propuesto con un clic, tildar el renglón al elegir, «ver solo las variaciones grandes» y, al enviar,
//    mandar lo elegido como un solo campo JSON (una lista de miles de renglones no entra en el tope de campos del hosting).
document.addEventListener('DOMContentLoaded', function () {
  var LADO = 2000, PESADA = 1.5 * 1024 * 1024;
  var f = document.querySelector('form[data-lista-subir]');
  if (f) {
    var arch = f.querySelector('[data-lista-archivos]'), cam = f.querySelector('[data-lista-camara]');
    var lista = f.querySelector('[data-lista-elegidos]'), enviar = f.querySelector('[data-lista-enviar]');
    var elegidos = [], listo = false, puede = !!window.DataTransfer;
    var pintar = function () {
      lista.innerHTML = '';
      elegidos.forEach(function (a, i) {
        var li = document.createElement('li');
        li.textContent = a.name + ' (' + Math.max(1, Math.round(a.size / 1024)) + ' KB) ';
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'btn btn-ghost btn-sm'; b.textContent = 'Quitar';
        b.addEventListener('click', function () { elegidos.splice(i, 1); pintar(); });
        li.appendChild(b);
        lista.appendChild(li);
      });
      lista.hidden = elegidos.length === 0;
      enviar.disabled = elegidos.length === 0 || elegidos.length > 5;
      enviar.textContent = elegidos.length > 5 ? 'Hasta 5 por vez' : 'Leer la lista';
    };
    [arch, cam].forEach(function (inp) {
      inp.addEventListener('change', function () {
        for (var i = 0; i < inp.files.length; i++) elegidos.push(inp.files[i]);
        if (puede) inp.value = ''; else elegidos = [].concat(Array.prototype.slice.call(arch.files), Array.prototype.slice.call(cam.files));
        pintar();
      });
    });
    var achicar = function (a) {
      return new Promise(function (ok) {
        if (!/^image\/(jpeg|png|webp)$/.test(a.type) || a.size < PESADA || !document.createElement('canvas').toBlob) { ok(a); return; }
        var im = new Image(), u = URL.createObjectURL(a);
        im.onload = function () {
          var k = Math.min(1, LADO / Math.max(im.naturalWidth, im.naturalHeight));
          var c = document.createElement('canvas');
          c.width = Math.round(im.naturalWidth * k); c.height = Math.round(im.naturalHeight * k);
          c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
          c.toBlob(function (b) { URL.revokeObjectURL(u); ok(b ? new File([b], a.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : a); }, 'image/jpeg', 0.85);
        };
        im.onerror = function () { ok(a); };
        im.src = u;
      });
    };
    f.addEventListener('submit', function (ev) {
      if (listo || !puede) { enviar.disabled = true; f.querySelector('[data-lista-leyendo]').hidden = false; return; }
      ev.preventDefault();
      if (!elegidos.length) return;
      enviar.disabled = true;
      f.querySelector('[data-lista-leyendo]').hidden = false;
      Promise.all(elegidos.map(achicar)).then(function (archivos) {
        var dt = new DataTransfer();
        archivos.forEach(function (a) { dt.items.add(a); });
        arch.files = dt.files;
        cam.value = '';
        listo = true;
        f.submit();
      });
    });
  }

  var g = document.querySelector('form[data-lista-revisar]');
  if (!g) return;
  var marcar = function (tr) {
    tr.querySelector('[data-lp-usar]').checked = true;
    var p = tr.querySelector('[data-lp-estado]');
    if (p) { p.textContent = 'Elegido (recalculá para ver el costo)'; p.className = 'pill pill-ok'; }
  };
  g.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-lp-candidato]');
    if (!b) return;
    var tr = b.closest('tr'), a = JSON.parse(b.getAttribute('data-lp-candidato'));
    var inp = tr.querySelector('[data-lp-articulo]');
    inp.value = a.codigo;
    var host = inp.closest('.campo-con-boton') || inp;
    var et = host.parentNode.querySelector('[data-buscador-etiqueta]');
    if (!et) { et = document.createElement('small'); et.className = 'muted'; et.setAttribute('data-buscador-etiqueta', ''); host.insertAdjacentElement('afterend', et); }
    et.textContent = a.descripcion || '';
    marcar(tr);
  });
  g.addEventListener('buscador:elegido', function (ev) { var tr = ev.target.closest('tr'); if (tr) marcar(tr); });
  var solo = g.querySelector('[data-lp-solo-saltos]');
  if (solo) solo.addEventListener('change', function () {
    g.querySelectorAll('tr[data-lp-fila]').forEach(function (tr) { tr.hidden = solo.checked && !tr.hasAttribute('data-lp-salto'); });
  });
  // Corre después de la confirmación de app.js (también escucha en document): si el usuario canceló, no toca nada.
  document.addEventListener('submit', function (ev) {
    if (ev.target !== g || ev.defaultPrevented) return;
    var sel = {};
    g.querySelectorAll('tr[data-lp-fila]').forEach(function (tr) {
      var u = tr.querySelector('[data-lp-usar]'), a = tr.querySelector('[data-lp-articulo]');
      sel[tr.getAttribute('data-lp-fila')] = { usar: u.checked ? 1 : 0, articulo: a.value };
      u.disabled = true; a.disabled = true; // no viajan sueltos
    });
    g.querySelector('[data-lp-seleccion]').value = JSON.stringify(sel);
  });
});
