// Fechas de los recorridos en la hora de Argentina, como el servidor (src/App.php: America/Argentina/Buenos_Aires).
// El contenedor (y el node que corre los recorridos) está en UTC: entre las 21 y las 24 h de Argentina, «hoy» en UTC ya es mañana y
// una fecha calculada con new Date() no coincide con la que propone o acepta el servidor.
const ZONA = 'America/Argentina/Buenos_Aires';

/** AAAA-MM-DD de hoy en Argentina, más n días (n puede ser negativo). $ahora: para probar. */
function diaAR(n = 0, ahora = new Date()) {
  const hoy = new Intl.DateTimeFormat('en-CA', { timeZone: ZONA, year: 'numeric', month: '2-digit', day: '2-digit' }).format(ahora);
  const [a, m, d] = hoy.split('-').map(Number);
  return new Date(Date.UTC(a, m - 1, d + n)).toISOString().slice(0, 10);
}

module.exports = { diaAR, ZONA };
