// Gasto rápido (0.83.0, D-214…D-217). Completa solo a partir de lo que se escribe en «¿Qué pagaste?»:
//   1) lo recordado de gastos anteriores (a quién, concepto, importe y de dónde salió la plata la última vez);
//   2) si no, el concepto por palabras («luz» → Servicios, «sueldo» → Sueldos) y «a quién» si viene después de «de» o «a» («sueldo de Franco»).
// Son reglas y memoria de lo cargado, no IA (D-217). Lo que el usuario elige a mano no se pisa.
(function () {
  'use strict';
  var form = document.querySelector('[data-gasto-rapido]');
  var datosEl = document.getElementById('gr-datos');
  if (!form || !datosEl) return;
  var D = JSON.parse(datosEl.textContent);
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  var texto = $('[data-gr-texto]', form), quien = $('[data-gr-quien]', form), importe = $('[data-gr-importe]', form);
  var sugerencia = $('[data-gr-sugerencia]', form), resumen = $('[data-gr-resumen]', form), centro = $('[data-gr-centro]', form);
  var centroAuto = $('[data-gr-centro-auto]', form), sinTurno = $('[data-gr-sin-turno]', form), fijo = $('[data-gr-fijo]', form);
  var manual = { concepto: false, quien: false, origen: false };
  var autoQuien = '';

  var norm = function (s) {
    return String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, ' ').trim();
  };
  var num = function (s) { var t = String(s || '').replace(/[^\d,.-]/g, '').replace(/\./g, '').replace(',', '.'); var n = parseFloat(t); return isNaN(n) ? 0 : n; };
  var plata = function (n) { return '$ ' + n.toLocaleString('es-AR', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); };
  var campo = function (n) { return n.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  var fechaCorta = function (iso) { var p = String(iso).split('-'); return p.length === 3 ? p[2] + '/' + p[1] : iso; };
  var conceptoDe = function (id) { for (var i = 0; i < D.conceptos.length; i++) if (D.conceptos[i].id === id) return D.conceptos[i]; return null; };
  var elegido = function (name) { var r = $('input[name="' + name + '"]:checked', form); return r ? r.value : ''; };
  var marcar = function (name, valor) {
    var r = $('input[name="' + name + '"][value="' + valor + '"]', form);
    if (r && !r.checked) { r.checked = true; r.closest('label').classList.add('gr-auto'); }
  };

  // palabras de cada concepto: las de su raíz (D.palabras) + las palabras largas de su nombre
  var claves = D.conceptos.map(function (c) {
    var n = norm(c.nombre), lista = [];
    Object.keys(D.palabras).forEach(function (raiz) { if (n.indexOf(raiz) >= 0) lista = lista.concat(D.palabras[raiz]); });
    n.split(' ').forEach(function (w) { if (w.length >= 4) lista.push(w); });
    return { id: c.id, palabras: lista.map(norm).filter(Boolean) };
  });
  function conceptoPara(t) {
    var s = ' ' + norm(t) + ' ', mejor = null, largo = 0;
    claves.forEach(function (c) {
      c.palabras.forEach(function (p) { if (s.indexOf(' ' + p + ' ') >= 0 && p.length > largo) { mejor = c.id; largo = p.length; } });
    });
    return mejor;
  }
  function recordadoPara(t) {
    var s = ' ' + norm(t) + ' ', mejor = null, largo = 0;
    D.recordados.forEach(function (r) {
      var q = norm(r.quien), det = norm(r.detalle);
      if (q.length >= 3 && s.indexOf(' ' + q + ' ') >= 0 && q.length > largo) { mejor = r; largo = q.length; }
      else if (det.length >= 3 && norm(t) === det && det.length > largo) { mejor = r; largo = det.length; }
    });
    return mejor;
  }
  // «sueldo de Franco», «pago a Juan Pérez»: el nombre propio que sigue a «de» o «a»
  function nombreEn(t) {
    var m = /(?:^|\s)(?:de|a|para)\s+([A-ZÁÉÍÓÚÑ][\wáéíóúñü]+(?:\s+[A-ZÁÉÍÓÚÑ][\wáéíóúñü]+)?)/.exec(t);
    if (!m) return '';
    var meses = /^(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre)$/i;
    return meses.test(m[1].split(' ')[0]) ? '' : m[1];
  }
  // un importe escrito en el texto («luz 45.000»)
  function importeEn(t) {
    var m = /(?:^|\s)\$?\s?(\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d{4,}(?:,\d{1,2})?)(?:\s|$)/.exec(t);
    return m ? num(m[1]) : 0;
  }

  var recordado = null;
  function pensar() {
    var t = texto.value;
    recordado = null;
    if (norm(t) === '') { sugerencia.hidden = true; actualizar(); return; }
    var r = recordadoPara(t), cid = r ? r.concepto : conceptoPara(t);
    recordado = r;
    if (cid && !manual.concepto) marcar('concepto_id', String(cid));
    var puse = [];
    if (!manual.quien && (quien.value === '' || quien.value === autoQuien)) {
      var n = r && r.a_quien ? r.a_quien : nombreEn(t);
      quien.value = n; autoQuien = n;
      if (n && !r) puse.push('le pagaste a <b>' + esc(n) + '</b>');
    }
    if (r && r.origen && !manual.origen && !elegido('origen')) marcar('origen', r.origen);
    var imp = importeEn(t);
    if (imp > 0 && (num(importe.value) === 0 || importe.dataset.auto === '1')) { importe.value = campo(imp); importe.dataset.auto = '1'; puse.push('son <b>' + plata(imp) + '</b>'); }
    var c = conceptoDe(parseInt(elegido('concepto_id') || '0', 10));
    var h = '';
    if (c) h += 'Lo anoto en <b>' + esc(c.nombre) + '</b>' + (D.centros[c.centro] ? ', centro <b>' + esc(D.centros[c.centro]) + '</b>' : '') + '.';
    else h += 'No me doy cuenta de qué es: elegilo abajo y la próxima vez lo recuerdo.';
    if (puse.length) h += ' Entendí que ' + puse.join(' y ') + '.';
    if (r) {
      h += ' La última vez ' + (r.quien ? 'le pagaste a <b>' + esc(r.quien) + '</b> ' : 'pagaste ') + '<b>' + plata(r.importe) + '</b> el ' + fechaCorta(r.fecha) + '.';
      if (Math.abs(num(importe.value) - r.importe) > 0.005) h += ' <button type="button" class="btn btn-ghost btn-sm" data-gr-usar>Usar ' + plata(r.importe) + '</button>';
    }
    sugerencia.innerHTML = h;
    sugerencia.hidden = false;
    var usar = $('[data-gr-usar]', sugerencia);
    if (usar) usar.addEventListener('click', function () { importe.value = campo(recordado.importe); usar.remove(); actualizar(); importe.focus(); });
    actualizar();
  }
  function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

  function actualizar() {
    var c = conceptoDe(parseInt(elegido('concepto_id') || '0', 10)), o = elegido('origen'), imp = num(importe.value);
    if (centroAuto) centroAuto.textContent = 'El del concepto' + (c ? ' (' + (D.centros[c.centro] || D.centros[D.general] || 'General') + ')' : '');
    if (sinTurno) sinTurno.hidden = o !== 'E';
    var partes = [];
    if (imp > 0) partes.push('<b>' + plata(imp) + '</b>');
    if (c) partes.push('de <b>' + esc(c.nombre) + '</b>');
    if (quien.value.trim()) partes.push('a ' + esc(quien.value.trim()));
    var de = { E: 'sale de la caja', T: 'sale del banco', M: 'sale de Mercado Pago', O: 'pagado con otro medio' }[o];
    resumen.innerHTML = partes.length ? 'Vas a anotar ' + partes.join(' ') + (de ? ', ' + de : '') + '.' : '';
  }

  var tempo = null;
  texto.addEventListener('input', function () { clearTimeout(tempo); tempo = setTimeout(pensar, 180); });
  quien.addEventListener('input', function () { manual.quien = quien.value !== ''; actualizar(); });
  importe.addEventListener('input', function (ev) { if (ev.isTrusted) importe.dataset.auto = ''; actualizar(); });
  $$('input[name="concepto_id"]', form).forEach(function (r) {
    r.addEventListener('change', function () { manual.concepto = true; $$('.gr-auto', $('[data-gr-conceptos]')).forEach(function (l) { l.classList.remove('gr-auto'); }); pensar(); });
  });
  $$('input[name="origen"]', form).forEach(function (r) {
    r.addEventListener('change', function () { manual.origen = true; $$('.gr-auto', $('[data-gr-origenes]')).forEach(function (l) { l.classList.remove('gr-auto'); }); actualizar(); });
  });
  if (fijo && fijo.value) manual.concepto = true; // viene de un gasto fijo: ya está elegido
  if (elegido('concepto_id')) manual.concepto = true;
  // Enter en «¿Qué pagaste?» pasa a «¿Cuánto?» (carga.js hace lo mismo en el resto)
  texto.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); pensar(); importe.focus(); importe.select(); } });
  if (texto.value) pensar(); else actualizar();
})();
