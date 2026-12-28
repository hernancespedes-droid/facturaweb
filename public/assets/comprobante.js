// Formulario de facturación: búsqueda de cliente y artículos, renglones y totales en vivo.
// Los totales de la pantalla son una ayuda: el servidor vuelve a calcular todo al revisar (mismas reglas que Calculadora.php).
(function () {
  'use strict';
  var form = document.getElementById('form-comprobante');
  if (!form) return;

  var tipo = form.getAttribute('data-tipo');
  var condEmisor = form.getAttribute('data-condicion-emisor');
  var cuerpo = form.querySelector('[data-renglones-cuerpo]');
  var plantilla = document.getElementById('renglon-plantilla');
  var picker = form.querySelector('[data-picker]');
  var qInput = form.querySelector('[data-cliente-q]');
  var hidCliente = form.querySelector('[data-cliente]');
  var lista = form.querySelector('[data-cliente-lista]');
  var info = form.querySelector('[data-cliente-info]');
  var letra = form.getAttribute('data-letra') || '';
  var sinIva = form.getAttribute('data-sin-iva') === '1'; // «Presupuestos sin IVA»: el precio es el final, no se calcula IVA
  function sinImpuesto() { return letra === 'C' || sinIva; }
  var siguiente = cuerpo.querySelectorAll('[data-renglon]').length;
  var carga = form.querySelector('[data-carga]'); // renglón de carga (D-212): se completa y Enter lo suma a la grilla
  function cg(sel) { return carga.querySelector(sel); }
  var conHoja = !!form.querySelector('[data-h-items]'); // el skin «En vivo» muestra el comprobante al costado; Original y Talonario no (D-251)

  // ---- números (formato argentino: 1.234,56)
  function num(txt) {
    txt = String(txt || '').replace(/[\s$]/g, '');
    if (txt === '') return NaN;
    if (txt.indexOf(',') >= 0) txt = txt.replace(/\./g, '').replace(',', '.');
    else if (/^-?[1-9]\d{0,2}(\.\d{3})+$/.test(txt)) txt = txt.replace(/\./g, '');
    return /^-?\d+(\.\d+)?$/.test(txt) ? parseFloat(txt) : NaN;
  }
  function r2(v) { return Math.round((v + (v >= 0 ? 1e-9 : -1e-9)) * 100) / 100; }
  function fmt(v) { return '$ ' + v.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

  // ---- letra: la de la factura que se corrige, o la que sale de la condición del cliente
  function actualizarLetra(l) {
    letra = l || '';
    form.setAttribute('data-letra', letra);
    var t = form.parentNode.querySelector('[data-letra-titulo]') || document.querySelector('[data-letra-titulo]');
    if (t) t.textContent = letra;
    var hl = form.querySelector('[data-h-letra]');
    if (hl) hl.textContent = letra;
    var ley = form.querySelector('[data-leyenda-precio]');
    var ths = form.querySelectorAll('[data-th-precio]');
    var th = { set textContent(t) { ths.forEach(function (x) { x.textContent = t; }); } };
    if (letra === 'A') { ley.textContent = 'Factura A: los precios van sin IVA (netos); el IVA se suma al total.'; th.textContent = 'Precio neto'; }
    else if (letra === 'B') { ley.textContent = 'Factura B: los precios van con el IVA incluido.'; th.textContent = 'Precio con IVA'; }
    else if (letra === 'C') { ley.textContent = 'Factura C: los precios son finales, sin IVA discriminado.'; th.textContent = 'Precio final'; }
    else if (letra === 'X' && sinIva) { ley.textContent = 'Presupuesto sin IVA: los precios son finales, no se calcula IVA (la alícuota de cada renglón solo se usa si después se factura).'; th.textContent = 'Precio final'; }
    else if (letra === 'X') { ley.textContent = 'Comprobante X (no fiscal): los precios van con el IVA incluido.'; th.textContent = 'Precio con IVA'; }
    else { ley.textContent = 'Elegí el cliente para saber si es A, B o C.'; th.textContent = 'Precio'; }
    recalcular();
  }

  // ---- totales (mismas reglas que Calculadora.php)
  // ---- reservas de stock (D-51): lo que lleva la factura o el presupuesto queda reservado a nombre de quien lo carga hasta que se emite
  var datosRes = form.querySelector('[data-reserva]');
  var reservas = datosRes && window.Reservas && (tipo === 'FC' || tipo === 'PR') ? window.Reservas.crear({
    url: datosRes.getAttribute('data-url'), csrfNombre: datosRes.getAttribute('data-csrf-nombre'), csrf: datosRes.getAttribute('data-csrf'), token: datosRes.value, origen: 'comprobante',
    alEstado: function (estados) {
      var hay = false;
      form.querySelectorAll('[data-renglon]').forEach(function (tr) {
        var s = tr.querySelector('[data-reserva-estado]');
        if (!s) return;
        var cod = tr.querySelector('[data-articulo]').value.trim();
        var e = estados.filter(function (x) { return x.clave === cod; })[0];
        s.hidden = !e;
        if (e) { var t = window.StockArticulo.estadoReserva(e); s.textContent = t.txt; s.className = 'reserva-estado small ' + (t.mal ? 'texto-error' : 'muted'); if (t.mal) hay = true; }
      });
      var aviso = form.querySelector('[data-reserva-aviso]');
      if (aviso) aviso.hidden = !hay;
    }
  }) : null;
  function reservar() {
    if (!reservas) return;
    var l = [];
    form.querySelectorAll('[data-renglon]').forEach(function (tr) {
      var a = tr.querySelector('[data-articulo]').value.trim();
      var c = num(tr.querySelector('[data-cantidad]').value);
      if (a !== '' && c > 0) l.push({ articulo: a, cantidad: String(c) });
    });
    reservas.sync(l);
  }

  function recalcular() {
    reservar();
    var desc = num(form.querySelector('[data-descuento]').value);
    desc = isNaN(desc) ? 0 : Math.max(0, Math.min(100, desc));
    var factor = 1 - desc / 100;
    var grupos = {};
    var subtotal = 0, despues = 0;
    cuerpo.querySelectorAll('[data-renglon]').forEach(function (tr) {
      var cant = num(tr.querySelector('[data-cantidad]').value);
      var precio = num(tr.querySelector('[data-precio]').value);
      var celda = tr.querySelector('[data-importe]');
      if (isNaN(cant) || isNaN(precio)) { celda.textContent = '—'; return; }
      var alic = sinImpuesto() ? 0 : parseFloat(tr.querySelector('[data-alicuota]').getAttribute('data-pct') || '0');
      var importe = r2(cant * precio);
      var con = r2(importe * factor);
      celda.textContent = fmt(importe);
      var g = grupos[alic] || (grupos[alic] = { alic: alic, antes: 0, despues: 0 });
      g.antes = r2(g.antes + importe);
      g.despues = r2(g.despues + con);
      subtotal = r2(subtotal + importe);
      despues = r2(despues + con);
    });
    var ivaTotal = 0, neto = 0, exento = 0, filas = '';
    Object.keys(grupos).map(Number).sort(function (a, b) { return a - b; }).forEach(function (k) {
      var g = grupos[k], n, iva;
      if (letra === 'A') { n = g.despues; iva = g.alic > 0 ? r2(n * g.alic / 100) : 0; }
      else { n = g.alic > 0 ? r2(g.despues / (1 + g.alic / 100)) : g.despues; iva = g.alic > 0 ? r2(g.despues - n) : 0; }
      if (sinImpuesto()) { neto = r2(neto + n); }
      else if (g.alic > 0) { neto = r2(neto + n); ivaTotal = r2(ivaTotal + iva); if (letra === 'A') filas += '<div><span>IVA ' + g.alic.toLocaleString('es-AR') + ' %</span><b>' + fmt(iva) + '</b></div>'; }
      else { exento = r2(exento + n); }
    });
    var total = r2(neto + exento + ivaTotal);
    form.querySelector('[data-t-subtotal]').textContent = fmt(subtotal);
    var filaDesc = form.querySelector('[data-t-desc-fila]');
    filaDesc.hidden = !(subtotal - despues > 0);
    form.querySelector('[data-t-desc]').textContent = '− ' + fmt(r2(subtotal - despues));
    form.querySelector('[data-t-iva-filas]').innerHTML = filas;
    form.querySelector('[data-t-total]').textContent = fmt(total);
    // grilla: numeración, cantidad de ítems y aviso de vacía
    var filasG = cuerpo.querySelectorAll('[data-renglon]'), uds = 0;
    filasG.forEach(function (tr, k) { tr.querySelector('[data-it-n]').textContent = String(k + 1); var c = num(tr.querySelector('[data-cantidad]').value); if (!isNaN(c)) uds += c; });
    if (conHoja) { form.querySelector('[data-f-total]').textContent = filasG.length ? fmt(total) : ''; hoja(filasG); }
    form.querySelector('[data-items-vacio]').hidden = filasG.length > 0;
    form.querySelector('[data-items-caja]').classList.toggle('vacia', filasG.length === 0);
    form.querySelector('[data-items-cuenta]').textContent = filasG.length ? filasG.length + (filasG.length === 1 ? ' ítem' : ' ítems') + ' · ' + uds.toLocaleString('es-AR', { maximumFractionDigits: 3 }) + ' u.' : 'Sin ítems';
    importeCarga();
  }
  // ---- la hoja (0.91.0, D-250): a la derecha se ve el comprobante como va quedando, con lo mismo que está cargado
  var ultimaFila = null; // el renglón que se sumó o se tocó recién: va resaltado
  function celda(tr, t) { var td = document.createElement('td'); td.textContent = t; tr.appendChild(td); return td; }
  function hoja(filas) {
    var cuerpoH = form.querySelector('[data-h-items]'), nueva = null;
    cuerpoH.textContent = '';
    filas.forEach(function (tr) {
      var val = function (k) { return tr.querySelector('[data-' + k + ']').value; };
      var h = document.createElement('tr');
      celda(h, val('cantidad') || '—');
      var d = celda(h, val('descripcion') || val('articulo'));
      if (val('texto')) { var sm = document.createElement('small'); sm.textContent = val('texto'); d.appendChild(sm); }
      celda(h, val('precio') || '—');
      celda(h, tr.querySelector('[data-importe]').textContent.replace('$ ', ''));
      if (tr === ultimaFila) { h.className = 'nuevo'; nueva = h; }
      cuerpoH.appendChild(h);
    });
    form.querySelector('[data-h-vacia]').hidden = filas.length > 0;
    if (nueva) { var caja = form.querySelector('[data-h-items-caja]'); caja.scrollTop = Math.max(0, nueva.offsetTop - caja.clientHeight / 2); }
  }
  // la frase del título: cada dato subrayado lleva a su campo
  function frase(sel, txt, falta) { var b = form.querySelector(sel); if (b) { b.textContent = txt; b.classList.toggle('falta', !!falta); } }
  function clienteALaVista(nombre) {
    if (!conHoja) return;
    frase('[data-f-cliente]', nombre || 'elegí el cliente', !nombre);
    form.querySelector('[data-h-cliente]').textContent = nombre || '';
    form.querySelector('[data-h-cliente-datos]').textContent = info.textContent.replace(/^Código \d+ · /, '').replace(/ · (crédito|ATENCIÓN).*$/, '').trim();
  }
  function fechaALaVista() {
    var f = form.querySelector('[data-fecha-cbte]');
    if (!conHoja || !f || !f.value) return;
    var dma = f.value.split('-').reverse().join('/');
    frase('[data-f-fecha]', f.value === f.getAttribute('data-hoy') ? 'hoy' : dma);
    form.querySelector('[data-h-fecha]').textContent = dma;
  }
  form.addEventListener('click', function (ev) {
    var ir = ev.target.closest('[data-ir]');
    if (!ir) return;
    var a = ir.getAttribute('data-ir');
    if (a === 'cliente') { form.classList.remove('con-cliente'); qInput.focus(); qInput.select(); return; }
    var campo = form.querySelector(a === 'fecha' ? '[data-fecha-cbte]' : '[data-concepto]');
    if (!campo) return;
    campo.scrollIntoView({ block: 'center' });
    campo.focus();
    try { if (campo.showPicker) campo.showPicker(); } catch (e) { /* sin selector propio: queda el campo enfocado */ }
  });

  form.addEventListener('keydown', function (ev) { if (ev.target.matches('[data-ir]') && (ev.key === 'Enter' || ev.key === ' ')) { ev.preventDefault(); ev.target.click(); } });

  // vista previa del importe del renglón de carga
  function importeCarga() {
    var c = num(cg('[data-cantidad]').value), p = num(cg('[data-precio]').value);
    cg('[data-carga-importe]').textContent = !isNaN(c) && !isNaN(p) ? fmt(r2(c * p)) : '';
  }

  // ---- cliente
  var timer = null;
  function buscarClientes(q) {
    fetch(form.getAttribute('data-url-cliente') + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (arr) {
        lista.innerHTML = '';
        arr.forEach(function (c) {
          var li = document.createElement('li');
          li.setAttribute('role', 'option');
          li.tabIndex = 0;
          li.innerHTML = '<b>' + esc(c.razon_social) + '</b> <small>' + esc(c.codigo + ' · ' + c.iva_texto + (c.cuit ? ' · ' + c.cuit : '') + (c.localidad ? ' · ' + c.localidad : '')) + '</small>';
          li.addEventListener('click', function () { elegirCliente(c); });
          li.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') elegirCliente(c); });
          lista.appendChild(li);
        });
        if (window.AltaCliente && window.AltaCliente.disponible()) {
          if (!arr.length) { var nada = document.createElement('li'); nada.className = 'muted'; nada.textContent = 'No hay clientes con «' + q + '».'; lista.appendChild(nada); }
          lista.appendChild(window.AltaCliente.itemLista(q, function (c) { elegirCliente(c); }));
          lista.hidden = false;
        } else {
          lista.hidden = arr.length === 0;
        }
      });
  }
  function elegirCliente(c) {
    hidCliente.value = c.codigo;
    qInput.value = c.razon_social;
    lista.hidden = true;
    var txt = 'Código ' + c.codigo + ' · ' + c.iva_texto + (c.cuit ? ' · CUIT ' + c.cuit : '');
    var cred = c.credito > 0 ? 'crédito ' + fmt(c.credito) + ', deuda ' + fmt(c.deuda) : '';
    if (cred) txt += ' · ' + cred;
    if (!c.equivalencia) txt += ' · ATENCIÓN: no hay equivalencia de ARCA para su condición de IVA';
    info.innerHTML = cred && c.deuda > c.credito ? esc(txt).replace(esc(cred), '<span class="debe">' + esc(cred) + '</span>') : esc(txt);
    clienteALaVista(c.razon_social);
    form.classList.add('con-cliente');
    form.querySelectorAll('[data-como-paga]').forEach(function (x) { x.checked = x.value === (c.forma_pago === 1 ? '1' : '2'); }); // la del cliente; se puede cambiar
    // los datos del cliente pasan al comprobante (como el VFP); la forma de pago arranca en cuenta corriente
    var set = function (sel, v) { var el = form.querySelector(sel); if (el && v !== undefined && v !== null) el.value = v; };
    set('[data-descuento]', c.descuento && c.descuento !== '0' ? c.descuento : '');
    set('[data-vendedor]', c.vendedor);
    set('[data-cond-pago]', c.cond_pago);
    set('[data-email]', c.email);
    if (tipo === 'FC') actualizarLetra(c.letra);
    else if (tipo !== 'PR') cargarAsociables(c.codigo);
    recalcular();
  }
  // Botón «+»: nuevo cliente sin salir de la venta (con el CUIT trae los datos de ARCA); queda elegido
  var btnNuevoCli = form.querySelector('[data-nuevo-cliente]');
  if (btnNuevoCli) btnNuevoCli.addEventListener('click', function () {
    if (window.AltaCliente) window.AltaCliente.abrir({ texto: hidCliente.value ? '' : qInput.value }, function (c) { elegirCliente(c); });
  });
  // Ícono de lupa junto al buscador: ventana con la lista de clientes para elegir uno
  var btnListaCli = form.querySelector('[data-lista-clientes]');
  if (btnListaCli) btnListaCli.addEventListener('click', function () {
    if (window.VentanaLista) window.VentanaLista.clientes(form.getAttribute('data-url-cliente'), function (c) { elegirCliente(c); });
  });
  function cargarAsociables(cliente) {
    var sel = form.querySelector('[data-asociado]');
    fetch(form.getAttribute('data-url-asociables') + '?cliente=' + encodeURIComponent(cliente) + '&tipo=' + encodeURIComponent(tipo), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (arr) {
        sel.innerHTML = '<option value="">' + (tipo === 'NX' ? 'Elegí el presupuesto' : 'Elegí la factura o nota de débito') + '</option>';
        arr.forEach(function (a) {
          var o = document.createElement('option');
          o.value = a.id; o.textContent = a.texto; o.setAttribute('data-letra', a.letra); o.setAttribute('data-sin-iva', a.sin_iva ? '1' : '0');
          sel.appendChild(o);
        });
        actualizarLetra('');
      });
  }
  qInput.addEventListener('input', function () {
    hidCliente.value = '';
    info.textContent = '';
    clienteALaVista('');
    if (tipo === 'FC') actualizarLetra('');
    clearTimeout(timer);
    var q = qInput.value.trim();
    if (q.length < 2) { lista.hidden = true; return; }
    timer = setTimeout(function () { buscarClientes(q); }, 250);
  });
  document.addEventListener('click', function (ev) { 
    if (picker.contains(ev.target) || ev.target.closest('[data-ir]')) return;
    lista.hidden = true;
    if (hidCliente.value && !picker.classList.contains('has-error')) form.classList.add('con-cliente'); // sin cambios: vuelve a la frase
  });
  var asoc = form.querySelector('[data-asociado]');
  if (asoc) asoc.addEventListener('change', function () {
    var o = asoc.options[asoc.selectedIndex];
    sinIva = !!o && o.getAttribute('data-sin-iva') === '1';
    actualizarLetra(o ? o.getAttribute('data-letra') || '' : '');
  });

  // ---- forma de pago (DECISIÓN D-09, Claude, a confirmar por Hernán: arranca en cuenta corriente, como el VFP, aunque el cliente tenga contado)
  function formaPago() {
    var cont = form.querySelector('[name="forma_pago"]:checked');
    var contado = cont && cont.value === '1' && tipo !== 'NC' && tipo !== 'NX';
    var bloque = form.querySelector('[data-contado]');
    if (bloque) bloque.hidden = !contado;
    var fp = form.querySelector('[data-fpago]');
    var cheque = form.querySelector('[data-cheque]');
    if (cheque) cheque.hidden = !(contado && fp && fp.options[fp.selectedIndex] && fp.options[fp.selectedIndex].getAttribute('data-tipo') === '5');
  }
  form.querySelectorAll('[name="forma_pago"]').forEach(function (r) { r.addEventListener('change', formaPago); });
  var fpago = form.querySelector('[data-fpago]');
  if (fpago) fpago.addEventListener('change', formaPago);

  // ---- ítems (D-212): un renglón de carga arriba y la grilla compacta abajo, donde se corrige cantidad o precio, se vuelve a cargar (✎) o se quita (✕)
  function errorCarga(t) { var e = cg('[data-carga-error]'); e.textContent = t || ''; e.hidden = !t; }
  function cargaTieneDatos() {
    return ['[data-articulo]', '[data-descripcion]', '[data-cantidad]', '[data-precio]', '[data-texto]'].some(function (k) { return cg(k).value.trim() !== ''; });
  }
  function limpiarCarga() {
    ['[data-articulo]', '[data-descripcion]', '[data-cantidad]', '[data-precio]', '[data-texto]'].forEach(function (k) { cg(k).value = ''; });
    var sel = cg('[data-alicuota]'), def = sel.getAttribute('data-defecto');
    for (var i = 0; i < sel.options.length; i++) if (sel.options[i].value === def) sel.selectedIndex = i;
    errorCarga('');
    importeCarga();
  }
  function ponerFila(tr, d) {
    var set = function (k, v) { tr.querySelector('[data-' + k + ']').value = v; };
    set('articulo', d.articulo); set('descripcion', d.descripcion); set('texto', d.texto); set('cantidad', d.cantidad); set('precio', d.precio);
    var al = tr.querySelector('[data-alicuota]'); al.value = d.alicuota; al.setAttribute('data-pct', d.pct);
    tr.querySelector('[data-v-articulo]').textContent = d.articulo;
    tr.querySelector('[data-v-descripcion]').textContent = d.descripcion;
    tr.querySelector('[data-v-texto]').textContent = d.texto;
    tr.querySelector('[data-v-alicuota]').textContent = d.pctTxt;
  }
  // pasa lo del renglón de carga a la grilla; si el artículo escrito no está resuelto, lo busca primero (cb(true) si se sumó)
  function agregarItem(cb, resuelto) {
    cb = cb || function () {};
    var art = cg('[data-articulo]').value.trim(), desc = cg('[data-descripcion]').value.trim();
    if (art !== '' && desc === '' && !resuelto) {
      buscarExacto(cg('[data-articulo]'), function () { agregarItem(cb, true); }, function () {
        errorCarga('No hay un artículo con «' + art + '»: elegilo de la lista (lupa) o borrá el código y escribí la descripción.');
        cg('[data-articulo]').focus(); cb(false);
      });
      return;
    }
    var cant = num(cg('[data-cantidad]').value), precio = num(cg('[data-precio]').value);
    if (art === '' && desc === '') { errorCarga('Buscá un artículo o escribí la descripción del ítem.'); cg('[data-articulo]').focus(); return cb(false); }
    if (isNaN(cant) || cant <= 0) { errorCarga('Poné la cantidad.'); cg('[data-cantidad]').focus(); return cb(false); }
    if (isNaN(precio) || precio < 0) { errorCarga('Poné el precio.'); cg('[data-precio]').focus(); return cb(false); }
    var sel = cg('[data-alicuota]'), op = sel.options[sel.selectedIndex];
    var t = document.createElement('tbody');
    t.innerHTML = plantilla.innerHTML.replace(/__I__/g, String(siguiente++));
    var tr = t.firstElementChild;
    ponerFila(tr, { articulo: art, descripcion: desc, texto: cg('[data-texto]').value.trim(), cantidad: cg('[data-cantidad]').value.trim(), precio: cg('[data-precio]').value.trim(),
      alicuota: sel.value, pct: op ? op.getAttribute('data-pct') : '0', pctTxt: op ? op.textContent : '' });
    cuerpo.appendChild(tr);
    ultimaFila = tr;
    limpiarCarga();
    recalcular();
    var caja = form.querySelector('[data-items-caja]');
    caja.scrollTop = caja.scrollHeight;
    tr.classList.add('recien');
    setTimeout(function () { tr.classList.remove('recien'); }, 1200);
    cg('[data-articulo]').focus();
    cb(true);
  }
  form.querySelector('[data-agregar]').addEventListener('click', function () { agregarItem(); });
  // ✎ vuelve el ítem al renglón de carga (si había algo a medio cargar, primero se suma eso); ✕ lo quita
  cuerpo.addEventListener('click', function (ev) {
    var q = ev.target.closest('[data-quitar]');
    if (q) { q.closest('[data-renglon]').remove(); recalcular(); cg('[data-articulo]').focus(); return; }
    var ed = ev.target.closest('[data-editar]');
    if (!ed) return;
    var tr = ed.closest('[data-renglon]');
    var pasar = function () {
      ['articulo', 'descripcion', 'texto', 'cantidad', 'precio'].forEach(function (k) { cg('[data-' + k + ']').value = tr.querySelector('[data-' + k + ']').value; });
      var sel = cg('[data-alicuota]'), v = tr.querySelector('[data-alicuota]').value;
      for (var i = 0; i < sel.options.length; i++) if (sel.options[i].value === v) sel.selectedIndex = i;
      if (cg('[data-texto]').value && cg('[data-carga-mas]')) cg('[data-carga-mas]').open = true;
      tr.remove(); recalcular();
      carga.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      var c = cg('[data-cantidad]'); c.focus(); c.select();
    };
    if (cargaTieneDatos()) agregarItem(function (ok) { if (ok) pasar(); }); else pasar();
  });
  // en la grilla, Enter en cantidad o precio confirma y vuelve al buscador
  cuerpo.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' || !ev.target.matches('[data-cantidad], [data-precio]')) return;
    ev.preventDefault();
    cg('[data-articulo]').focus();
  });
  // − y +: de a una unidad, sin bajar de una (para sacarlo está la ✕)
  cuerpo.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-paso]');
    if (!b) return;
    var tr = b.closest('[data-renglon]'), inp = tr.querySelector('[data-cantidad]'), n = num(inp.value);
    n = Math.max(1, (isNaN(n) ? 0 : n) + parseInt(b.getAttribute('data-paso'), 10));
    inp.value = n.toLocaleString('es-AR', { maximumFractionDigits: 3 });
    ultimaFila = tr;
    recalcular();
  });
  cuerpo.addEventListener('input', function (ev) { ultimaFila = ev.target.closest('[data-renglon]'); });
  cuerpo.addEventListener('input', recalcular);
  cuerpo.addEventListener('change', recalcular);
  carga.addEventListener('input', function () { errorCarga(''); importeCarga(); });
  // Enter en el renglón de carga: descripción → cantidad → (con precio) se suma; precio o IVA → se suma
  carga.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' || ev.target.matches('[data-articulo], textarea')) return;
    ev.preventDefault();
    var t = ev.target;
    if (t.matches('[data-descripcion]')) { var c = cg('[data-cantidad]'); if (c.value.trim() === '') c.value = '1'; c.focus(); c.select(); }
    else if (t.matches('[data-cantidad]') && (cg('[data-precio]').value.trim() === '' || cg('[data-articulo]').value.trim() === '' && cg('[data-descripcion]').value.trim() === '')) { var p = cg('[data-precio]'); p.focus(); p.select(); }
    else agregarItem();
  });
  form.querySelector('[data-descuento]').addEventListener('input', recalcular);

  // artículo: buscador por código, código de barras (EAN-13 / DUN-14), SKU o descripción; sugiere mientras se escribe
  var listaArt = document.getElementById('articulos-sugerencias');
  var urlArt = form.getAttribute('data-url-articulo');
  var sepArt = urlArt.indexOf('?') < 0 ? '?' : '&';
  var timerArt = null, pedido = 0, activo = null, opciones = [], marcada = -1;
  function cerrarLista() { listaArt.hidden = true; listaArt.innerHTML = ''; opciones = []; marcada = -1; }
  function aplicar(tr, a) {
    errorCarga('');
    tr.querySelector('[data-articulo]').value = a.codigo;
    tr.querySelector('[data-descripcion]').value = a.descripcion;
    if (a.precio) tr.querySelector('[data-precio]').value = a.precio;
    var cant = tr.querySelector('[data-cantidad]');
    if (a.cantidad) cant.value = String(a.cantidad); // D-17: el DUN-14 trae las unidades del bulto
    else if (cant.value.trim() === '') cant.value = '1';
    var sel = tr.querySelector('[data-alicuota]');
    for (var i = 0; i < sel.options.length; i++) if (sel.options[i].value === a.alicuota) sel.selectedIndex = i;
    recalcular();
  }
  function elegir(i) {
    if (!activo || !opciones[i]) return;
    var tr = carga;
    aplicar(tr, opciones[i]);
    cerrarLista();
    var c = tr.querySelector('[data-cantidad]'); c.focus(); c.select();
  }
  function marcar(i) {
    var lis = listaArt.children;
    if (!lis.length) return;
    marcada = (i + lis.length) % lis.length;
    for (var k = 0; k < lis.length; k++) lis[k].setAttribute('aria-selected', k === marcada ? 'true' : 'false');
    lis[marcada].scrollIntoView({ block: 'nearest' });
  }
  function mostrar(inp, arr) {
    opciones = arr; marcada = -1; listaArt.innerHTML = '';
    if (!arr.length) { listaArt.hidden = true; return; }
    arr.forEach(function (a, i) {
      var li = document.createElement('li');
      li.setAttribute('role', 'option');
      var cod = document.createElement('b'); cod.textContent = a.codigo;
      var det = document.createElement('span'); det.textContent = ' ' + a.descripcion;
      var extra = document.createElement('small');
      extra.textContent = [a.sku ? 'SKU ' + a.sku : '', a.ean13 ? 'EAN ' + a.ean13 : '', a.precio ? '$ ' + a.precio : ''].filter(Boolean).join(' · ');
      li.appendChild(cod); li.appendChild(det); li.appendChild(document.createElement('br')); li.appendChild(extra);
      var st = window.StockArticulo ? window.StockArticulo.texto(a) : '';
      if (st) {
        var sp = document.createElement('small');
        sp.className = 'stock-art' + (window.StockArticulo.sinStock(a) ? ' sin-stock' : '');
        sp.textContent = st;
        li.appendChild(document.createElement('br')); li.appendChild(sp);
      }
      li.addEventListener('mousedown', function (ev) { ev.preventDefault(); elegir(i); });
      listaArt.appendChild(li);
    });
    var r = inp.getBoundingClientRect();
    listaArt.style.left = Math.max(8, r.left) + 'px';
    listaArt.style.top = (r.bottom + 2) + 'px';
    listaArt.style.minWidth = Math.max(r.width, 320) + 'px';
    listaArt.hidden = false;
  }
  function buscarExacto(inp, alResolver, sinResultado) {
    var q = inp.value.trim();
    if (q === '') return;
    fetch(urlArt + sepArt + 'exacto=1&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (arr) {
        if (arr.length === 1) { aplicar(carga, arr[0]); if (alResolver) alResolver(); }
        else if (arr.length > 1) { mostrar(inp, arr); if (sinResultado) sinResultado(); } // código repetido: el usuario elige
        else if (sinResultado) sinResultado();
      });
  }
  // «Lista»: ventana con los artículos para buscar y elegir uno
  carga.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-lista-articulos]');
    if (!b || !window.VentanaLista) return;
    window.VentanaLista.articulos(urlArt, function (a) { aplicar(carga, a); var c = cg('[data-cantidad]'); c.focus(); c.select(); });
  });
  carga.addEventListener('input', function (ev) {
    var inp = ev.target.closest('[data-articulo]');
    if (!inp) return;
    activo = inp;
    clearTimeout(timerArt);
    if (inp.value.trim().length < 2) { cerrarLista(); return; }
    timerArt = setTimeout(function () {
      var n = ++pedido;
      fetch(urlArt + sepArt + 'q=' + encodeURIComponent(inp.value.trim()), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (arr) { if (n === pedido && document.activeElement === inp) mostrar(inp, arr); });
    }, 200);
  });
  carga.addEventListener('keydown', function (ev) {
    var inp = ev.target.closest('[data-articulo]');
    if (!inp) return;
    if (ev.key === 'ArrowDown') { if (!listaArt.hidden) { ev.preventDefault(); marcar(marcada + 1); } }
    else if (ev.key === 'ArrowUp') { if (!listaArt.hidden) { ev.preventDefault(); marcar(marcada - 1); } }
    else if (ev.key === 'Escape') { cerrarLista(); }
    else if (ev.key === 'Enter') {
      ev.preventDefault(); // Enter en el buscador (o la pistola de códigos) no envía el formulario
      clearTimeout(timerArt); pedido++;
      if (!listaArt.hidden && opciones.length && marcada >= 0) elegir(marcada);
      else if (!listaArt.hidden && opciones.length === 1) elegir(0);
      else if (inp.value.trim() === '') { cerrarLista(); cg('[data-descripcion]').focus(); } // sin código: ítem libre
      else { cerrarLista(); buscarExacto(inp, function () { var c = cg('[data-cantidad]'); c.focus(); c.select(); }); }
    }
  });
  carga.addEventListener('focusout', function (ev) {
    var inp = ev.target.closest('[data-articulo]');
    if (!inp) return;
    setTimeout(function () { // sin elegir de la listaArt: se intenta resolver lo escrito como código exacto
      cerrarLista();
      if (inp.value.trim() !== '' && cg('[data-descripcion]').value.trim() === '') buscarExacto(inp);
    }, 150);
  });
  window.addEventListener('scroll', cerrarLista, true);

  // concepto: con servicios se pide el período y el vencimiento del pago
  var concepto = form.querySelector('[data-concepto]');
  // fecha (D-149): ARCA acepta 5 días antes o después con productos y 10 con servicios; el calendario no deja elegir fuera de eso
  var fechaCbte = form.querySelector('[data-fecha-cbte]');
  function limitesFecha() {
    if (!fechaCbte || !concepto) return;
    var dias = concepto.value === '1' ? 5 : 10;
    var hoy = new Date(fechaCbte.getAttribute('data-hoy') + 'T12:00:00');
    var corrida = function (n) { var d = new Date(hoy.getTime() + n * 86400000); return d.toISOString().slice(0, 10); };
    fechaCbte.min = corrida(-dias);
    fechaCbte.max = corrida(dias);
    var b = form.querySelector('[data-fecha-dias]');
    if (b) b.textContent = String(dias);
  }
  if (concepto) concepto.addEventListener('change', function () { form.querySelector('[data-servicios]').hidden = concepto.value === '1'; limitesFecha();
    frase('[data-f-concepto]', { 1: 'productos', 2: 'servicios', 3: 'productos y servicios' }[concepto.value]);
  });
  if (fechaCbte) fechaCbte.addEventListener('change', fechaALaVista);

  // al enviar, lo que quedó en el renglón de carga se suma solo (si está completo); si no, se avisa y no se envía
  form.addEventListener('submit', function (ev) {
    if (!cargaTieneDatos()) return;
    ev.preventDefault();
    ev.stopImmediatePropagation();
    agregarItem(function (ok) { if (ok) setTimeout(function () { if (form.requestSubmit) form.requestSubmit(); else form.submit(); }, 0); }); // fuera del evento: el navegador ignora un envío dentro de otro
  });
  // un solo envío
  form.addEventListener('submit', function (ev) {
    if (ev.defaultPrevented) return;
    setTimeout(function () { form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; }); }, 0);
  });
  document.querySelectorAll('[data-un-solo-envio]').forEach(function (b) {
    b.form.addEventListener('submit', function () { setTimeout(function () { b.disabled = true; }, 0); });
  });

  clienteALaVista(hidCliente.value ? qInput.value : '');
  fechaALaVista();
  actualizarLetra(letra);
  formaPago();
})();
