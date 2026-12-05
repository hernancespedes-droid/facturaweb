// Conciliar el banco (0.81.0): «Es otra cosa…» marca al elegir; en «elegir a mano» suma lo tildado y habilita «Conciliar» cuando da lo mismo que el renglón del banco.
(function () {
  'use strict';
  // «Es otra cosa…»: al elegir, se marca (sin botón aparte)
  document.querySelectorAll('form[data-marcar]').forEach(function (f) {
    var b = f.querySelector('button');
    if (b) b.hidden = true;
    f.querySelector('select').addEventListener('change', function () { if (this.value) f.submit(); });
  });
  var form = document.querySelector('[data-elegir]');
  if (!form) return;
  var objetivo = Math.abs(parseFloat(form.getAttribute('data-objetivo')) || 0);
  var salida = form.querySelector('[data-elegido]');
  var boton = form.querySelector('[data-conciliar]');
  var fmt = function (n) { return '$ ' + n.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  function sumar() {
    var total = 0;
    form.querySelectorAll('input[name="claves[]"]:checked').forEach(function (c) { total += Math.abs(parseFloat(c.getAttribute('data-importe')) || 0); });
    total = Math.round(total * 100) / 100;
    salida.textContent = fmt(total);
    var igual = Math.abs(total - objetivo) < 0.005;
    boton.disabled = !igual;
    salida.classList.toggle('pill-ok', igual);
  }
  form.addEventListener('change', sumar);
  sumar();
})();
