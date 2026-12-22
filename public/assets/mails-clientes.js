// Mails a clientes (0.89.0): armar el mail (elegir y achicar la imagen, período) y revisar (a quién va y cuántos son).
document.addEventListener('DOMContentLoaded', function () {
  var ANCHO = 1200, ALTO = 4000, PESADA = 1024 * 1024;

  var f = document.querySelector('form[data-mails-form]');
  if (f) {
    var periodo = f.querySelector('[data-mails-periodo]');
    f.addEventListener('change', function (ev) {
      if (ev.target.name === 'destino') periodo.hidden = f.querySelector('input[name=destino]:checked').value === 'T';
    });
    var imagen = f.querySelector('[data-mails-imagen]'), mini = f.querySelector('[data-mails-miniatura]'), nombre = f.querySelector('[data-mails-imagen-nombre]');
    imagen.addEventListener('change', function () {
      var a = imagen.files[0];
      if (!a) return;
      nombre.textContent = a.name;
      var im = new Image(), u = URL.createObjectURL(a);
      im.onload = function () {
        mini.src = u;
        mini.hidden = false;
        // WEBP o pesada: va como JPG de hasta 1200 px de ancho (el servidor la vuelve a preparar), así no choca con el límite de subida del hosting
        if ((a.type !== 'image/webp' && a.size < PESADA) || !window.DataTransfer) return;
        var k = Math.min(1, ANCHO / im.naturalWidth, ALTO / im.naturalHeight), c = document.createElement('canvas');
        c.width = Math.round(im.naturalWidth * k);
        c.height = Math.round(im.naturalHeight * k);
        var x = c.getContext('2d');
        x.fillStyle = '#fff';
        x.fillRect(0, 0, c.width, c.height);
        x.drawImage(im, 0, 0, c.width, c.height);
        c.toBlob(function (b) {
          if (!b || imagen.files[0] !== a) return;
          var dt = new DataTransfer();
          dt.items.add(new File([b], a.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }));
          imagen.files = dt.files;
        }, 'image/jpeg', 0.9);
      };
      im.onerror = function () {
        nombre.textContent = '«' + a.name + '» no se puede leer como imagen. Elegí un JPG, WEBP o PNG.';
        imagen.value = '';
        mini.hidden = true;
      };
      im.src = u;
    });
  }

  var g = document.querySelector('form[data-mails-enviar]');
  if (!g) return;
  var checks = Array.prototype.slice.call(g.querySelectorAll('[data-mails-cliente]')), boton = g.querySelector('[data-mails-boton]');
  function contar() {
    var dirs = {}, fuera = [];
    checks.forEach(function (c) {
      if (c.checked) c.getAttribute('data-mails').split(' ').forEach(function (m) { dirs[m] = 1; });
      else fuera.push(parseInt(c.getAttribute('data-mails-cliente'), 10));
    });
    var n = Object.keys(dirs).length;
    g.querySelector('input[name=excluidos]').value = JSON.stringify(fuera);
    g.querySelector('input[name=esperados]').value = String(n);
    if (!boton) return;
    boton.textContent = 'Enviar a ' + n + (n === 1 ? ' mail' : ' mails');
    boton.setAttribute('data-confirmar-boton', '¿Enviar este mail a ' + n + (n === 1 ? ' dirección' : ' direcciones') + '? Lo que sale no se puede frenar.');
    boton.disabled = n === 0 || boton.hasAttribute('data-sin-casilla');
  }
  g.addEventListener('change', contar);
  g.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-mails-todos]');
    if (!b) return;
    checks.forEach(function (c) { c.checked = b.getAttribute('data-mails-todos') === '1'; });
    contar();
  });
  contar();
});
