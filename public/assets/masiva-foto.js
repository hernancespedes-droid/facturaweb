// Facturación masiva → «Desde una foto» (0.70.0): vista previa, la foto se achica en el navegador (1600 px, JPG) para no chocar con el límite de subida
// del hosting, y aviso mientras la IA la lee. Si el navegador no puede achicarla, se manda como está (el servidor también la achica).
document.addEventListener('DOMContentLoaded', function () {
  var f = document.querySelector('form[data-masiva-foto]');
  if (!f) return;
  var inp = f.querySelector('[data-foto-archivo]'), img = f.querySelector('[data-foto-vista]');
  var LADO = 1600, listo = false;
  inp.addEventListener('change', function () {
    if (inp.files && inp.files[0]) { img.src = URL.createObjectURL(inp.files[0]); img.hidden = false; }
  });
  function enviando() {
    f.querySelector('[data-foto-enviar]').disabled = true;
    f.querySelector('[data-foto-leyendo]').hidden = false;
  }
  f.addEventListener('submit', function (ev) {
    if (listo) { enviando(); return; }
    var archivo = inp.files && inp.files[0];
    if (!archivo || archivo.size < 1.5 * 1024 * 1024 || !window.DataTransfer || !document.createElement('canvas').toBlob) { enviando(); return; }
    ev.preventDefault();
    enviando();
    var im = new Image();
    im.onload = function () {
      var k = Math.min(1, LADO / Math.max(im.naturalWidth, im.naturalHeight));
      var c = document.createElement('canvas');
      c.width = Math.round(im.naturalWidth * k); c.height = Math.round(im.naturalHeight * k);
      c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
      c.toBlob(function (b) {
        if (b) {
          var dt = new DataTransfer();
          dt.items.add(new File([b], (archivo.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }));
          inp.files = dt.files;
        }
        listo = true;
        f.submit();
      }, 'image/jpeg', 0.85);
    };
    im.onerror = function () { listo = true; f.submit(); };
    im.src = img.src || URL.createObjectURL(archivo);
  });
});
