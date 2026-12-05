/*
 * «Compartir» de los listados (0.79.0, D-193): al lado de cada botón «Excel» (el de las grillas y el propio de algunos listados) va «Compartir»,
 * que abre una ventana para mandar el mismo archivo sin salir del sistema:
 *  - WhatsApp: el servidor guarda el archivo detrás de un enlace que vence y se abre WhatsApp con el mensaje y el enlace (con número o eligiendo el contacto).
 *    En el celular, además, «Compartir el archivo» lo manda directo (WhatsApp, Telegram, Drive…), con el menú del teléfono.
 *  - Mail: el servidor arma el archivo y lo manda adjunto (con el mail de salida del sistema; las respuestas le llegan al usuario).
 *  - Copiar el enlace.
 * Formato: Excel o PDF (en las grillas ?excel=grilla&formato=pdf; en los listados con Excel propio, data-compartir-pdf o el PDF de su grilla). El archivo SIEMPRE lo arma el servidor con los permisos del usuario.
 */
(function () {
  'use strict';
  var yo = document.currentScript;
  if (!yo) return;
  var cfg = {
    mail: yo.getAttribute('data-url-mail'),
    enlace: yo.getAttribute('data-url-enlace'),
    hayMail: yo.getAttribute('data-mail') === '1',
    campo: yo.getAttribute('data-csrf-campo'),
    token: yo.getAttribute('data-csrf'),
    dias: yo.getAttribute('data-dias') || '7'
  };

  function iniciar() {
    var links = Array.prototype.filter.call(document.querySelectorAll('main a[href*="excel=grilla"], main a[href*="excel=1"]'), function (a) {
      return !a.closest('dialog') && !a.hasAttribute('data-sin-compartir');
    });
    links.forEach(function (a) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = a.className || 'btn btn-ghost btn-sm';
      b.setAttribute('data-compartir-listado', '');
      b.title = 'Mandar este listado por WhatsApp o por mail';
      b.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" style="vertical-align:-3px;margin-right:4px"><path fill="currentColor" d="M18 16a3 3 0 0 0-2.4 1.2l-6.7-3.4a3 3 0 0 0 0-1.6l6.7-3.4A3 3 0 1 0 15 7a3 3 0 0 0 .1.8L8.4 11.2a3 3 0 1 0 0 3.6l6.7 3.4A3 3 0 1 0 18 16z"/></svg>Compartir';
      a.parentNode.insertBefore(b, a.nextSibling);
      b.addEventListener('click', function () { abrir(a); });
    });
  }

  function titulo() {
    var h = document.querySelector('main h1');
    var t = h ? h.textContent : document.title.split(' - ')[0];
    return t.replace(/\s+/g, ' ').trim();
  }

  var dlg, estado, formato = 'xlsx', origen = null, enlaceActual = null, archivoListo = null;

  function el(html) { var d = document.createElement('div'); d.innerHTML = html.trim(); return d.firstChild; }

  function armar() {
    dlg = el(
      '<dialog class="ventana ventana-compartir" aria-labelledby="compartir-titulo">' +
        '<div class="ventana-cab"><h2 id="compartir-titulo">Compartir</h2><button type="button" class="btn btn-ghost btn-sm" data-cerrar aria-label="Cerrar">✕</button></div>' +
        '<p class="compartir-que" data-que></p>' +
        '<div class="compartir-formato" data-formatos><span>Formato</span>' +
          '<button type="button" class="chip activo" data-formato="xlsx">Excel</button>' +
          '<button type="button" class="chip" data-formato="pdf">PDF</button></div>' +
        '<section class="compartir-bloque compartir-wa"><h3>WhatsApp</h3>' +
          '<label class="field"><span>Número (opcional)</span>' +
            '<input type="tel" inputmode="tel" data-wa-numero placeholder="11 2345-6789" autocomplete="off"></label>' +
          '<p class="muted">Sin número, elegís el contacto en WhatsApp.</p>' +
          '<div class="actions"><button type="button" class="btn btn-wa" data-wa>Enviar por WhatsApp</button>' +
            '<button type="button" class="btn btn-ghost" data-compartir-archivo hidden>Compartir el archivo…</button></div>' +
        '</section>' +
        '<section class="compartir-bloque compartir-mail"><h3>Mail</h3>' +
          '<label class="field"><span>Para</span>' +
            '<input type="text" inputmode="email" data-para placeholder="contador@estudio.com; otro@mail.com" autocomplete="email"></label>' +
          '<label class="field"><span>Mensaje (opcional)</span><textarea rows="2" data-mensaje></textarea></label>' +
          '<div class="actions"><button type="button" class="btn" data-enviar-mail>Enviar por mail</button></div>' +
          '<p class="muted" data-sin-mail hidden>El envío de mails no está configurado: el administrador lo carga en Sistema → Mail de salida.</p>' +
        '</section>' +
        '<section class="compartir-bloque compartir-enlace"><h3>Enlace para descargar</h3>' +
          '<div class="compartir-copiar"><input type="text" readonly data-enlace placeholder="Se crea al tocar «Copiar enlace»">' +
          '<button type="button" class="btn btn-ghost" data-copiar>Copiar enlace</button></div>' +
          '<p class="muted">Quien tenga el enlace puede bajar el archivo durante ' + cfg.dias + ' días, sin entrar al sistema.</p>' +
        '</section>' +
        '<p class="alerta" data-estado hidden role="status"></p>' +
      '</dialog>');
    document.body.appendChild(dlg);
    estado = dlg.querySelector('[data-estado]');
    dlg.querySelector('[data-cerrar]').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
    Array.prototype.forEach.call(dlg.querySelectorAll('[data-formato]'), function (b) {
      b.addEventListener('click', function () { elegirFormato(b.getAttribute('data-formato')); });
    });
    Array.prototype.forEach.call(dlg.querySelectorAll('input'), function (i) {
      i.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    });
    var para = dlg.querySelector('[data-para]');
    var numero = dlg.querySelector('[data-wa-numero]');
    try { para.value = localStorage.getItem('compartir_para') || ''; numero.value = localStorage.getItem('compartir_wa') || ''; } catch (e) { /* sin localStorage */ }
    if (!cfg.hayMail) {
      dlg.querySelector('[data-enviar-mail]').disabled = true;
      dlg.querySelector('[data-sin-mail]').hidden = false;
    }
    dlg.querySelector('[data-wa]').addEventListener('click', porWhatsApp);
    dlg.querySelector('[data-enviar-mail]').addEventListener('click', porMail);
    dlg.querySelector('[data-copiar]').addEventListener('click', copiar);
    dlg.querySelector('[data-compartir-archivo]').addEventListener('click', compartirArchivo);
  }

  // Solo en celulares y tabletas (pantalla táctil): en la PC Windows ofrece su propio menú, que casi nunca tiene WhatsApp y parece no hacer nada.
  function puedeCompartirArchivos() {
    if (!window.matchMedia('(pointer: coarse)').matches) return false;
    try { return !!(navigator.share && navigator.canShare && navigator.canShare({ files: [new File(['x'], 'x.pdf', { type: 'application/pdf' })] })); } catch (e) { return false; }
  }

  // Listados con Excel propio: el PDF es el que declaran (data-compartir-pdf, p. ej. el subdiario «para el libro») o el de la grilla de la
  // pantalla (?excel=grilla&tabla=N&formato=pdf; N = data-compartir-tabla, 0 si no dice).
  function hayGrilla() {
    return Array.prototype.some.call(document.querySelectorAll('main table.table'), function (t) { return t.getAttribute('data-grilla') !== 'no'; });
  }

  function urlDe(a, fmt) {
    if (fmt === 'pdf' && a.hasAttribute('data-compartir-pdf')) {
      var p = new URL(a.getAttribute('data-compartir-pdf'), window.location.href);
      return p.pathname + p.search;
    }
    if (fmt === 'pdf' && !/excel=grilla/.test(a.getAttribute('href'))) {
      var g = new URL(window.location.href);
      g.searchParams.delete('pagina');
      g.searchParams.set('excel', 'grilla');
      g.searchParams.set('tabla', a.getAttribute('data-compartir-tabla') || '0');
      g.searchParams.set('formato', 'pdf');
      return g.pathname + g.search;
    }
    var u = new URL(a.href, window.location.href);
    u.searchParams.delete('pagina');
    if (fmt === 'pdf') u.searchParams.set('formato', 'pdf'); else u.searchParams.delete('formato');
    return u.pathname + u.search;
  }

  function aviso(txt, tipo) {
    estado.hidden = !txt;
    estado.textContent = txt || '';
    estado.className = 'alerta' + (tipo ? ' alerta-' + tipo : '');
  }

  function abrir(a) {
    if (!dlg) armar();
    origen = a;
    var conPdf = /excel=grilla/.test(a.getAttribute('href')) || a.hasAttribute('data-compartir-pdf') || hayGrilla();
    dlg.querySelector('[data-formatos]').hidden = !conPdf;
    dlg.querySelector('[data-que]').textContent = titulo();
    elegirFormato(conPdf ? (sessionStorage.getItem('compartir_formato') || 'xlsx') : 'xlsx');
    aviso('');
    dlg.showModal();
  }

  function elegirFormato(f) {
    formato = f === 'pdf' ? 'pdf' : 'xlsx';
    try { sessionStorage.setItem('compartir_formato', formato); } catch (e) { /* nada */ }
    Array.prototype.forEach.call(dlg.querySelectorAll('[data-formato]'), function (b) {
      b.classList.toggle('activo', b.getAttribute('data-formato') === formato);
      b.setAttribute('aria-pressed', b.getAttribute('data-formato') === formato ? 'true' : 'false');
    });
    enlaceActual = null;
    dlg.querySelector('[data-enlace]').value = '';
    prepararArchivo();
  }

  // En el celular el archivo se baja apenas se abre la ventana: el menú de compartir del teléfono necesita el toque del usuario, sin esperas.
  function prepararArchivo() {
    var btn = dlg.querySelector('[data-compartir-archivo]');
    archivoListo = null;
    if (!puedeCompartirArchivos()) { btn.hidden = true; return; }
    btn.hidden = false;
    btn.disabled = true;
    var pedido = urlDe(origen, formato);
    fetch(pedido, { credentials: 'same-origin' })
      .then(function (r) {
        if (!r.ok) throw new Error();
        var cd = r.headers.get('Content-Disposition') || '';
        var m = cd.match(/filename="?([^";]+)"?/);
        var tipo = (r.headers.get('Content-Type') || '').split(';')[0];
        return r.blob().then(function (b) { return { b: b, nombre: m ? m[1] : 'listado.' + formato, tipo: tipo }; });
      })
      .then(function (x) {
        if (pedido !== urlDe(origen, formato)) return; // cambió el formato mientras bajaba
        archivoListo = new File([x.b], x.nombre, { type: x.tipo || x.b.type });
        // Algunos teléfonos no dejan compartir un Excel como archivo: entonces el botón no aparece (el PDF o el enlace sí van).
        var puede = false;
        try { puede = navigator.canShare({ files: [archivoListo] }); } catch (e) { puede = false; }
        btn.hidden = !puede;
        btn.disabled = !puede;
      })
      .catch(function () { btn.hidden = true; });
  }

  function compartirArchivo() {
    if (!archivoListo) { aviso('El archivo todavía se está preparando: probá de nuevo en un momento.', ''); return; }
    navigator.share({ files: [archivoListo], title: titulo() }).catch(function (e) {
      if (e && e.name === 'AbortError') return; // cerró el menú sin elegir
      aviso('Este teléfono no dejó compartir el archivo' + (formato === 'xlsx' ? ' en Excel: probá con PDF' : '') + ' o usá «Enviar por WhatsApp», que manda el enlace.', 'error');
    });
  }

  function post(url, datos) {
    var fd = new FormData();
    fd.append(cfg.campo, cfg.token);
    Object.keys(datos).forEach(function (k) { fd.append(k, datos[k]); });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) {
        return r.json().catch(function () { return { ok: false, error: 'No se pudo completar (' + r.status + ').' }; });
      });
  }

  function crearEnlace() {
    if (enlaceActual) return Promise.resolve(enlaceActual);
    return post(cfg.enlace, { url: urlDe(origen, formato), titulo: titulo() }).then(function (j) {
      if (!j.ok) throw new Error(j.error || 'No se pudo crear el enlace.');
      enlaceActual = j;
      dlg.querySelector('[data-enlace]').value = j.url;
      return j;
    });
  }

  // Argentina: sin 0 ni 15; con 54 y 9 para celulares (igual que el envío de comprobantes, compartir.js).
  function numeroWa(txt) {
    var d = String(txt || '').replace(/\D/g, '');
    if (d === '') return '';
    if (d.indexOf('54') === 0) return d;
    d = d.replace(/^0+/, '').replace(/^(\d{2,4})15(\d{6,8})$/, '$1$2');
    return '549' + d;
  }

  function porWhatsApp() {
    var btn = dlg.querySelector('[data-wa]');
    var num = dlg.querySelector('[data-wa-numero]').value;
    try { localStorage.setItem('compartir_wa', num); } catch (e) { /* nada */ }
    // La ventana se abre ya (con el toque) y después se le pone la dirección: si no, el navegador la bloquea.
    var w = window.open('', '_blank');
    btn.disabled = true;
    aviso('Preparando el enlace…');
    crearEnlace().then(function (j) {
      var texto = '*' + j.titulo + '*\n' + j.url + '\n(El enlace para bajarlo vale hasta el ' + j.vence + '.)';
      var destino = 'https://wa.me/' + numeroWa(num) + '?text=' + encodeURIComponent(texto);
      if (w) { w.opener = null; w.location.href = destino; } else { window.location.href = destino; }
      aviso('Listo: se abrió WhatsApp con el enlace.', 'ok');
    }).catch(function (e) {
      if (w) w.close();
      aviso(e.message, 'error');
    }).then(function () { btn.disabled = false; });
  }

  function porMail() {
    var btn = dlg.querySelector('[data-enviar-mail]');
    var para = dlg.querySelector('[data-para]').value.trim();
    if (para === '') { aviso('Escribí a qué mail lo mandás.', 'error'); dlg.querySelector('[data-para]').focus(); return; }
    btn.disabled = true;
    aviso('Enviando…');
    post(cfg.mail, { url: urlDe(origen, formato), titulo: titulo(), para: para, mensaje: dlg.querySelector('[data-mensaje]').value })
      .then(function (j) {
        if (!j.ok) throw new Error(j.error || 'No se pudo enviar.');
        try { localStorage.setItem('compartir_para', para); } catch (e) { /* nada */ }
        aviso(j.mensaje, 'ok');
      })
      .catch(function (e) { aviso(e.message, 'error'); })
      .then(function () { btn.disabled = false; });
  }

  function copiar() {
    var btn = dlg.querySelector('[data-copiar]');
    btn.disabled = true;
    crearEnlace().then(function (j) {
      var inp = dlg.querySelector('[data-enlace]');
      var hecho = function () { aviso('Enlace copiado: pegalo donde quieras (vale hasta el ' + j.vence + ').', 'ok'); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        return navigator.clipboard.writeText(j.url).then(hecho, function () { inp.select(); aviso('Seleccioná el enlace y copialo.', ''); });
      }
      inp.select();
      try { document.execCommand('copy'); hecho(); } catch (e) { aviso('Seleccioná el enlace y copialo.', ''); }
    }).catch(function (e) { aviso(e.message, 'error'); })
      .then(function () { btn.disabled = false; });
  }

  iniciar();
})();
