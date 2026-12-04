// Compras → Subir facturas de compra (0.74.0).
// 1) Subir: junta lo de «Sacar una foto» (se puede repetir) y «Elegir fotos o PDF», muestra la lista y achica las fotos grandes (2000 px, JPG)
//    antes de mandarlas, para no chocar con el límite de subida del hosting (5 MB por archivo). Sin DataTransfer se manda como está.
// 2) Leer: las recién subidas (data-leer) y «Leer las que faltan» se leen de a una (POST /compras/subidas/leer → JSON), con el avance a la vista.
document.addEventListener('DOMContentLoaded', function () {
  var LADO = 2000, PESADA = 1.5 * 1024 * 1024;

  var f = document.querySelector('form[data-subir-facturas]');
  if (f) {
    var cam = f.querySelector('[data-subir-camara]'), arch = f.querySelector('[data-subir-archivos]');
    var lista = f.querySelector('[data-subir-lista]'), enviar = f.querySelector('[data-subir-enviar]');
    var elegidos = [], listo = false;
    var puede = !!window.DataTransfer;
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
      enviar.disabled = elegidos.length === 0;
      enviar.textContent = elegidos.length > 1 ? 'Subir ' + elegidos.length + ' facturas' : 'Subir';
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
      if (listo || !puede) { enviar.disabled = true; f.querySelector('[data-subir-subiendo]').hidden = false; return; }
      ev.preventDefault();
      if (!elegidos.length) return;
      enviar.disabled = true;
      f.querySelector('[data-subir-subiendo]').hidden = false;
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

  var g = document.querySelector('form[data-subidas]');
  if (!g || !window.fetch || g.getAttribute('data-con-ia') !== '1') return;
  var avance = g.querySelector('[data-subidas-avance]');
  var token = g.querySelector('input[type=hidden]:not([name=ver])');
  function fila(id) { return g.querySelector('tr[data-subida="' + id + '"]'); }
  function leerUna(id) {
    var tr = fila(id);
    if (tr) tr.querySelector('[data-subida-estado]').textContent = 'Leyendo…';
    var fd = new FormData();
    if (token) fd.append(token.name, token.value);
    fd.append('id', id);
    return fetch(g.getAttribute('data-url-leer'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, estado: 'E', estado_texto: 'No se pudo leer', error: 'Sin conexión: probá de nuevo.' }; })
      .then(function (r) {
        if (!tr) return;
        tr.setAttribute('data-estado', r.estado || 'E');
        var p = tr.querySelector('[data-subida-estado]');
        p.textContent = r.estado_texto || 'No se pudo leer';
        p.className = 'pill ' + (r.ok ? 'pill-ok' : 'pill-mal');
        var c = tr.querySelector('[data-subida-resumen]');
        c.textContent = r.ok ? r.resumen : (r.error || '');
      });
  }
  function leer(ids) {
    var i = 0;
    var botones = g.querySelectorAll('button');
    botones.forEach(function (b) { b.disabled = true; });
    function siguiente() {
      if (i >= ids.length) {
        if (avance) avance.textContent = ids.length ? 'Listo: revisalas y tocá «Cargar» en cada una.' : '';
        botones.forEach(function (b) { b.disabled = false; });
        return;
      }
      if (avance) avance.textContent = 'Leyendo ' + (i + 1) + ' de ' + ids.length + '…';
      leerUna(ids[i++]).then(siguiente);
    }
    siguiente();
  }
  var todas = g.querySelector('[data-subidas-leer-todas]');
  if (todas) {
    todas.addEventListener('click', function () {
      leer(Array.prototype.map.call(g.querySelectorAll('tr[data-estado="P"], tr[data-estado="E"]'), function (tr) { return tr.getAttribute('data-subida'); }));
    });
  }
  var inicio = (g.getAttribute('data-leer') || '').split(',').filter(Boolean);
  if (inicio.length) {
    if (history.replaceState) history.replaceState(null, '', location.pathname); // que un F5 no las vuelva a leer
    leer(inicio);
  }
});
