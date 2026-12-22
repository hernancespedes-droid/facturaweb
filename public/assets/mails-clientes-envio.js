// Mails a clientes (0.89.0, D-247): mientras hay un envío en marcha, cualquier pantalla abierta de quien tiene el permiso pide «mandá los que siguen».
// El servidor deja mandar a uno solo por vez, así que varias pestañas no repiten nada. En la pantalla del envío, además, muestra el avance.
(function () {
  var s = document.currentScript, id = parseInt(s.getAttribute('data-id'), 10), url = s.getAttribute('data-url');
  var campo = s.getAttribute('data-csrf-campo'), csrf = s.getAttribute('data-csrf'), errores = 0;

  function pintar(r) {
    var p = document.querySelector('[data-mails-envio="' + r.id + '"]');
    if (!p) return;
    if (r.estado !== 'E') { window.location.reload(); return; }
    p.querySelector('[data-mails-barra]').value = r.total - r.pendientes;
    ['enviados', 'fallados'].forEach(function (k) { p.querySelector('[data-mails-n=' + k + ']').textContent = r[k]; });
    p.querySelector('[data-mails-aviso]').textContent = r.tope
      ? 'Se llegó al tope de mails por hora: espera y sigue solo mientras haya alguna pantalla del sistema abierta.'
      : 'Podés seguir trabajando: sale solo mientras haya alguna pantalla del sistema abierta.';
  }
  function pedir() {
    var fd = new FormData();
    fd.append(campo, csrf);
    fetch(url.replace(/\/\d+\/procesar$/, '/' + id + '/procesar'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
      .then(function (r) {
        errores = 0;
        pintar(r);
        if (r.siguiente) { id = r.siguiente; setTimeout(pedir, (r.espera || 1) * 1000); }
      })
      .catch(function () { if (++errores < 6) setTimeout(pedir, 15000 * errores); });
  }
  setTimeout(pedir, 800);
})();
