// Stock → Cargar stock desde una imagen (0.74.0).
// 1) Subir: junta «Sacar una foto» (se puede repetir, una por página) y «Elegir fotos o PDF», muestra la lista y achica las fotos grandes (2000 px, JPG)
//    antes de mandarlas (límite de 5 MB por archivo del hosting). Sin DataTransfer se mandan como están.
// 2) Revisar: elegir un artículo propuesto con un clic, tildar el renglón al elegir uno y mostrar el costo solo en los ingresos.
document.addEventListener('DOMContentLoaded', function () {
  var LADO = 2000, PESADA = 1.5 * 1024 * 1024, MAX = 5;

  var f = document.querySelector('form[data-stock-imagen]');
  if (f) {
    var cam = f.querySelector('[data-img-camara]'), arch = f.querySelector('[data-img-archivos]');
    var lista = f.querySelector('[data-img-lista]'), enviar = f.querySelector('[data-img-enviar]');
    var elegidos = [], listo = false, puede = !!window.DataTransfer;
    function pintar() {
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
      enviar.disabled = elegidos.length === 0 || elegidos.length > MAX;
      enviar.textContent = elegidos.length > MAX ? 'Hasta ' + MAX + ' por vez' : (elegidos.length > 1 ? 'Leer las ' + elegidos.length + ' imágenes' : 'Leer la imagen');
    }
    [cam, arch].forEach(function (inp) {
      inp.addEventListener('change', function () {
        for (var i = 0; i < inp.files.length; i++) elegidos.push(inp.files[i]);
        if (puede) inp.value = ''; else elegidos = [].concat(Array.prototype.slice.call(cam.files), Array.prototype.slice.call(arch.files));
        pintar();
      });
    });
    function achicar(a) {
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
    }
    f.addEventListener('submit', function (ev) {
      if (listo || !puede) { enviar.disabled = true; f.querySelector('[data-img-leyendo]').hidden = false; return; }
      ev.preventDefault();
      if (!elegidos.length) return;
      enviar.disabled = true;
      f.querySelector('[data-img-leyendo]').hidden = false;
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

  var g = document.querySelector('form[data-stock-revisar]');
  if (!g) return;
  function elegido(tr, a) {
    var inp = tr.querySelector('[data-img-articulo]');
    inp.value = a.codigo;
    var host = inp.closest('.campo-con-boton') || inp;
    var et = host.parentNode.querySelector('[data-buscador-etiqueta]');
    if (!et) { et = document.createElement('small'); et.className = 'muted'; et.setAttribute('data-buscador-etiqueta', ''); host.insertAdjacentElement('afterend', et); }
    et.textContent = a.descripcion || '';
    marcar(tr);
  }
  function marcar(tr) {
    tr.querySelector('[data-img-usar]').checked = true;
    var p = tr.querySelector('[data-img-estado]');
    if (p) { p.textContent = 'Elegido'; p.className = 'pill pill-ok'; }
  }
  g.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-img-candidato]');
    if (!b) return;
    elegido(b.closest('tr'), JSON.parse(b.getAttribute('data-img-candidato')));
  });
  g.addEventListener('buscador:elegido', function (ev) { var tr = ev.target.closest('tr'); if (tr) marcar(tr); });
  var modo = g.querySelector('[data-img-modo]');
  function verModo() { g.querySelectorAll('[data-solo-ingreso]').forEach(function (c) { c.hidden = modo.value !== 'INGRESO'; }); }
  if (modo) { modo.addEventListener('change', verModo); verModo(); }
});
