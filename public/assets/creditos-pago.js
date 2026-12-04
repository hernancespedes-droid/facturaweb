/*
 * «Crédito personal en cuotas» en «Cómo se paga» (views/creditos/_en_pago.php): muestra el panel con la forma de pago 3 y la vista previa
 * de las cuotas (/creditos/simular: cuotas, vencimientos, TNA, TEA, CFT, límite y garante). El servidor vuelve a calcular y validar todo al emitir.
 */
(function () {
  'use strict';
  var panel = document.querySelector('[data-credito-pago]');
  if (!panel) return;
  var previa = panel.querySelector('[data-cr-previa]');
  var plan = panel.querySelector('[data-cr-plan]');
  var anticipo = panel.querySelector('[data-cr-anticipo]');
  var primer = panel.querySelector('[data-cr-primer]');
  var valor = panel.querySelector('[data-cr-valor]');
  var manual = panel.querySelector('[data-cr-manual]');
  var garante = panel.querySelector('[data-cr-garante]');
  var pide = panel.querySelector('[data-cr-garante-pide]');
  var excede = panel.querySelector('[data-cr-excede]');
  var timer = null, pedido = 0;

  function esc(t) { return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function plata(v) { return '$ ' + Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function pct(v) { return v === null || v === undefined ? '—' : Number(v).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' %'; }
  function elegida() { var r = document.querySelector('[name="forma_pago"]:checked'); return !!r && r.value === '3'; }

  function mostrar() {
    panel.hidden = !elegida();
    if (!panel.hidden) calcular();
  }

  function calcular() {
    clearTimeout(timer);
    timer = setTimeout(pedir, 250);
  }

  function pedir() {
    var op = plan.options[plan.selectedIndex];
    manual.hidden = !op || op.getAttribute('data-metodo') !== 'manual';
    if (!plan.value) { previa.innerHTML = '<p class="muted small">Elegí el plan para ver las cuotas.</p>'; if (excede) excede.hidden = true; return; }
    var q = new URLSearchParams({
      plan: plan.value, contado: panel.getAttribute('data-cr-contado'), anticipo: anticipo.value, primer_vto: primer.value,
      cliente: panel.getAttribute('data-cliente'), garante: garante.value, valor_cuota: valor ? valor.value : '', iva: panel.getAttribute('data-iva')
    });
    var n = ++pedido;
    fetch(panel.getAttribute('data-url') + '?' + q.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (n === pedido) dibujar(d); })
      .catch(function () { if (n === pedido) previa.innerHTML = '<p class="field-error">No se pudo calcular. Probá de nuevo.</p>'; });
  }

  function dibujar(d) {
    var h = '';
    (d.errores || []).forEach(function (m) { h += '<div class="alerta alerta-error">' + esc(m) + '</div>'; });
    (d.avisos || []).forEach(function (m) { h += '<div class="alerta alerta-warn">' + esc(m) + '</div>'; });
    if (pide) pide.textContent = d.plan && d.plan.exige_garante ? '(el plan lo pide)' : '(opcional)';
    if (d.ok) {
      var n = d.cuotas.length;
      h += '<p class="credito-resumen"><b>' + n + ' cuota' + (n === 1 ? '' : 's') + ' de ' + plata(d.valor_cuota) + '</b> · financiado ' + plata(d.capital)
        + ' · total en cuotas ' + plata(d.total) + ' · intereses ' + plata(d.interes) + '</p>';
      h += '<p class="small">TNA ' + pct(d.tna) + ' · TEA ' + pct(d.tea) + ' · <b>CFT ' + pct(d.cft) + '</b>'
        + (d.interes > 0.004 ? ' · la venta suma un renglón de financiación' : '') + '</p>';
      h += '<details><summary>Ver vencimientos</summary><div class="table-wrap"><table class="table" data-grilla="no"><thead><tr><th>Cuota</th><th>Vencimiento</th><th class="num">Importe</th></tr></thead><tbody>';
      d.cuotas.forEach(function (c) { h += '<tr><td>' + c.numero + '/' + n + '</td><td>' + esc(c.vencimiento) + '</td><td class="num">' + plata(c.total) + '</td></tr>'; });
      h += '</tbody></table></div></details>';
    }
    if (d.limite) {
      var l = d.limite, partes = [];
      if (l.fijo !== null) partes.push('límite ' + plata(l.fijo) + ', usado ' + plata(l.usado) + ', disponible ' + plata(Math.max(0, l.disponible)));
      if (l.cuota_max !== null) partes.push('cuota máxima ' + plata(l.cuota_max) + ' por mes, ya paga ' + plata(l.cuotas_mes));
      if (partes.length) h += '<p class="small muted">Cliente: ' + esc(partes.join(' · ')) + '.</p>';
    }
    (d.excesos || []).forEach(function (m) { h += '<div class="alerta alerta-warn">' + esc(m) + (d.puede_exceder ? '' : ' Pedile a quien pueda autorizarlo.') + '</div>'; });
    if (excede) excede.hidden = !(d.excesos && d.excesos.length && d.puede_exceder);
    if (d.garante) {
      var g = d.garante;
      h += '<p class="small">Garante <b>' + esc(g.nombre) + '</b>: ' + (g.deuda > 0.004 ? 'debe ' + plata(g.deuda) + (g.vencido > 0.004 ? ' (vencido ' + plata(g.vencido) + ')' : '') : 'sin deuda')
        + (g.creditos ? ' · ' + g.creditos + ' crédito(s) propio(s)' : '') + (g.garantias ? ' · ya garantiza ' + g.garantias + ' crédito(s) por ' + plata(g.garantizado) : '') + '</p>';
    }
    previa.innerHTML = h;
  }

  document.querySelectorAll('[name="forma_pago"]').forEach(function (r) { r.addEventListener('change', mostrar); });
  [plan, primer].forEach(function (x) { x.addEventListener('change', calcular); });
  [anticipo, valor, primer].forEach(function (x) { if (x) x.addEventListener('input', calcular); });
  panel.addEventListener('picker:elegido', calcular);
  panel.querySelector('[data-cliente-q]').addEventListener('input', function () { if (this.value.trim() === '') calcular(); });
  mostrar();
})();
