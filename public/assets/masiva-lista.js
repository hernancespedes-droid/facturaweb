// Facturación masiva → «Revisar la lista» (0.68.0): totales de lo tildado, el mail de la ficha al elegir el cliente, los candidatos «¿Es…?» con un clic
// y el cambio de columnas. El cliente de cada fila se elige con el buscador de clientes de siempre (cliente-picker.js: el usuario siempre elige).
document.addEventListener('DOMContentLoaded', function () {
  var cols = document.querySelector('form[data-masiva-columnas]');
  if (cols) cols.addEventListener('change', function () { cols.submit(); });
  var form = document.querySelector('form[data-masiva-lista]');
  if (!form) return;
  var num = function (t) { // 1.234,56 → 1234.56 (como Valida::decimal)
    t = String(t || '').replace(/[\s$]/g, '');
    if (t.indexOf(',') >= 0) t = t.replace(/\./g, '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3})+$/.test(t)) t = t.replace(/\./g, '');
    var n = parseFloat(t);
    return isNaN(n) ? 0 : n;
  };
  var filas = function () { return Array.prototype.slice.call(form.querySelectorAll('[data-lista-fila]')); };

  function resumen() {
    var n = 0, total = 0, sin = 0;
    filas().forEach(function (tr) {
      var tildada = tr.querySelector('[data-lista-incluir]').checked;
      var cli = tr.querySelector('[data-cliente]').value;
      if (!cli) sin++;
      tr.classList.toggle('fila-error', tildada && !cli);
      if (!tildada) return;
      n++;
      total += num(tr.querySelector('[data-lista-importe]').value);
    });
    form.querySelector('[data-lista-tildadas]').textContent = String(n);
    form.querySelector('[data-lista-total]').textContent = '$ ' + total.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    form.querySelector('[data-lista-sin-cliente]').textContent = String(sin);
  }

  function ponerCliente(tr, c) {
    tr.querySelector('[data-cliente]').value = c ? c.codigo : '';
    if (c) tr.querySelector('[data-cliente-q]').value = c.razon_social;
    var mail = tr.querySelector('[data-lista-mail]');
    mail.textContent = '';
    if (!c) mail.textContent = '—';
    else if (c.email) mail.textContent = c.email;
    else { var s = document.createElement('span'); s.className = 'muted'; s.textContent = 'Sin mail en la ficha'; mail.appendChild(s); }
    var b = tr.querySelector('[data-lista-estado]');
    b.className = 'badge ' + (c ? 'badge-ok' : 'badge-warn');
    b.textContent = c ? 'Elegido' : 'Elegí el cliente';
    var cod = tr.querySelector('[data-lista-codigo]');
    if (cod) cod.textContent = c ? 'código ' + c.codigo : '';
    var cand = tr.querySelector('[data-lista-candidatos]');
    if (cand && c) cand.remove();
    resumen();
  }

  form.addEventListener('picker:elegido', function (ev) { ponerCliente(ev.target.closest('[data-lista-fila]'), ev.detail); });
  form.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-candidato]');
    if (!b) return;
    ponerCliente(b.closest('[data-lista-fila]'), JSON.parse(b.getAttribute('data-candidato')));
  });
  form.addEventListener('input', function (ev) {
    if (ev.target.matches('[data-cliente-q]')) { // al escribir otro nombre hay que volver a elegir (cliente-picker.js vacía el código)
      var tr = ev.target.closest('[data-lista-fila]');
      setTimeout(function () { if (!tr.querySelector('[data-cliente]').value) { var m = tr.querySelector('[data-lista-mail]'); m.textContent = '—'; resumen(); } }, 0);
    }
    if (ev.target.matches('[data-lista-importe]')) resumen();
  });
  form.addEventListener('change', function (ev) {
    if (ev.target.matches('[data-lista-todas]')) {
      filas().forEach(function (tr) { tr.querySelector('[data-lista-incluir]').checked = ev.target.checked && num(tr.querySelector('[data-lista-importe]').value) > 0; });
    }
    resumen();
  });
  resumen();
});
