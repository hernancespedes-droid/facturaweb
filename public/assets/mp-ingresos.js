/*
 * Campanita de ingresos de Mercado Pago (0.41.0). Cada 30 segundos le pregunta al servidor si entró plata (el servidor consulta a Mercado Pago como mucho una vez por
 * minuto, para todas las pantallas juntas) y muestra un cartel por cada ingreso nuevo con un sonido corto. El sonido se apaga o prende desde la pantalla de ingresos
 * (se recuerda en este navegador). Con la pestaña en segundo plano pregunta cada 2 minutos.
 * 0.85.0: el sonido no sonaba en las pruebas porque (1) «Simular ingreso» recargaba la pantalla y el ingreso ya contaba como conocido, y (2) el navegador
 * deja el audio en pausa hasta un toque en la página. Ahora hay un solo AudioContext que se activa con el primer toque, «Probar sonido» y un aviso en la campanita.
 */
(function () {
  'use strict';
  var campana = document.querySelector('[data-mp-campana]');
  var caja = document.querySelector('[data-mp-avisos]');
  if (!campana || !caja) return;
  var url = campana.getAttribute('data-url');
  var ultimo = parseInt(campana.getAttribute('data-ultimo'), 10) || 0;
  var n = campana.querySelector('[data-mp-n]');
  var timer = null;

  function sonidoActivo() {
    try { return localStorage.getItem('mp_sonido') !== '0'; } catch (e) { return true; }
  }
  var intervalo = 30000;
  window.MpIngresos = {
    sonido: function (on) {
      try { localStorage.setItem('mp_sonido', on ? '1' : '0'); } catch (e) { /* sin almacenamiento: queda prendido */ }
      pintarBloqueo();
    },
    sonidoActivo: sonidoActivo,
    sonados: 0, // cuántas veces sonó (lo miran las pruebas: el audio de verdad no se puede escuchar)
    probar: function () { tono(true); },
    bloqueado: function () { return bloqueado(); },
    // una pantalla que espera plata (la bandeja de cobros) pregunta más seguido
    intervalo: function (ms) { intervalo = Math.max(5000, ms | 0); programar(); }
  };

  // 0.85.0: un solo AudioContext para toda la pantalla. El navegador lo deja «en pausa» hasta que la persona toca la página (política de autoplay):
  // se crea y se reactiva con el primer clic o tecla, y si llega un ingreso antes, la campanita pide un toque para activar el sonido.
  var ctx = null;
  function audio() {
    var Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    if (!ctx) { try { ctx = new Ctx(); } catch (e) { return null; } }
    if (ctx.state === 'suspended' && ctx.resume) { ctx.resume().then(pintarBloqueo, function () {}); }
    return ctx;
  }
  function bloqueado() { return !ctx || ctx.state !== 'running'; }
  var quiso = false; // un aviso quiso sonar y el navegador no lo dejó
  function pintarBloqueo() {
    var b = quiso && sonidoActivo() && bloqueado();
    campana.classList.toggle('mp-sin-sonido', b);
    campana.title = b ? 'Tocá la pantalla para activar el sonido de los avisos' : 'Ingresos de Mercado Pago sin ver';
  }
  function desbloquear() { audio(); setTimeout(pintarBloqueo, 50); }
  ['pointerdown', 'keydown', 'touchstart'].forEach(function (ev) { window.addEventListener(ev, desbloquear, { capture: true, passive: true }); });

  function tono(forzar) {
    if (!sonidoActivo() && !forzar) return;
    window.MpIngresos.sonados++;
    var c = audio();
    if (!c) return;
    try {
      var t = c.currentTime + 0.02;
      [880, 1320].forEach(function (f, i) {
        var o = c.createOscillator(), g = c.createGain();
        o.frequency.value = f; o.type = 'sine';
        g.gain.setValueAtTime(0.0001, t + i * 0.18);
        g.gain.exponentialRampToValueAtTime(0.3, t + i * 0.18 + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, t + i * 0.18 + 0.16);
        o.connect(g); g.connect(c.destination);
        o.start(t + i * 0.18); o.stop(t + i * 0.18 + 0.17);
      });
    } catch (e) { /* sin audio */ }
    setTimeout(function () { quiso = bloqueado(); pintarBloqueo(); }, 300);
  }

  function cartel(texto) {
    var d = document.createElement('div');
    d.className = 'mp-aviso'; d.setAttribute('role', 'status');
    var a = document.createElement('a');
    a.href = campana.getAttribute('href');
    var b = document.createElement('b'); b.textContent = 'Mercado Pago';
    a.appendChild(b); a.appendChild(document.createTextNode(texto));
    var x = document.createElement('button');
    x.type = 'button'; x.setAttribute('aria-label', 'Cerrar aviso'); x.textContent = '×';
    x.addEventListener('click', function () { d.remove(); });
    d.appendChild(a); d.appendChild(x);
    caja.appendChild(d);
    while (caja.children.length > 4) caja.removeChild(caja.firstChild);
    setTimeout(function () { d.remove(); }, 20000);
  }

  function contador(k) {
    if (!n) return;
    n.textContent = k > 99 ? '99+' : String(k);
    n.hidden = k <= 0;
    campana.setAttribute('aria-label', 'Ingresos de Mercado Pago: ' + k + ' sin ver');
  }

  function preguntar() {
    fetch(url + '?desde=' + ultimo, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d) return;
        contador(d.sin_ver || 0);
        if (d.nuevos && d.nuevos.length) {
          d.nuevos.forEach(function (x) { cartel(x.texto); });
          tono();
          campana.classList.remove('mp-latido'); void campana.offsetWidth; campana.classList.add('mp-latido');
          document.dispatchEvent(new CustomEvent('mp-ingresos', { detail: d }));
        }
        if (d.ultimo_id > ultimo) ultimo = d.ultimo_id;
      })
      .catch(function () {})
      .then(programar);
  }

  function programar() {
    clearTimeout(timer);
    timer = setTimeout(preguntar, document.hidden ? 120000 : intervalo);
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { clearTimeout(timer); preguntar(); } });
  window.MpIngresos.ahora = preguntar; // para la pantalla de ingresos y las pruebas
  pintarBloqueo();
  // recién se simuló un ingreso en esta misma pantalla (botón «Simular ingreso»): se anuncia enseguida en vez de esperar
  if (campana.hasAttribute('data-anunciar')) { setTimeout(preguntar, 300); } else { programar(); }
})();
