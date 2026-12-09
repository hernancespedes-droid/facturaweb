// Sistema → Nombres del menú (0.84.0, D-218): elegir para quién, buscar una opción, marcar lo cambiado y volver al original.
(function () {
  var quien = document.querySelector('[data-mn-quien] select');
  if (quien) quien.addEventListener('change', function () { quien.form.submit(); });

  var form = document.querySelector('[data-mn-form]');
  if (!form) return;
  var cuenta = form.querySelector('[data-mn-cuenta]');

  function contar() {
    var n = form.querySelectorAll('.mn-fila.mn-cambiado').length;
    if (cuenta) cuenta.textContent = n === 0 ? 'Todo con el nombre original' : (n === 1 ? '1 nombre cambiado' : n + ' nombres cambiados');
  }

  form.addEventListener('input', function (ev) {
    var fila = ev.target.closest('[data-mn-fila]');
    if (fila && ev.target.matches('input')) { fila.classList.toggle('mn-cambiado', ev.target.value.trim() !== ''); contar(); }
  });

  form.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-mn-volver]');
    if (!b) return;
    var fila = b.closest('[data-mn-fila]');
    var campo = fila.querySelector('input');
    campo.value = '';
    fila.classList.remove('mn-cambiado');
    campo.focus();
    contar();
  });

  var buscador = form.querySelector('[data-mn-buscador]');
  if (buscador) {
    buscador.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') ev.preventDefault(); });
    buscador.addEventListener('input', function () {
      var q = buscador.value.trim().toLowerCase();
      form.querySelectorAll('[data-mn-grupo]').forEach(function (g) {
        var alguna = false;
        g.querySelectorAll('[data-mn-fila]').forEach(function (f) {
          var si = q === '' || f.getAttribute('data-mn-buscar').indexOf(q) !== -1 || f.querySelector('input').value.toLowerCase().indexOf(q) !== -1;
          f.hidden = !si;
          if (si) alguna = true;
        });
        g.hidden = !alguna;
      });
    });
  }
  contar();
})();
