# Propuesta: el asistente contesta con los datos del sistema

Pedido de Hernán (13/12/2026): «pensá una próxima versión con el agente pudiendo resolver dudas sobre datos del sistema».
Es la segunda parte del asistente flotante (0.87.0, D-228…D-230), que hoy solo explica **cómo se usa** FacturaWeb y no ve datos.
Esto es diseño para aprobar: **no hay código todavía**. Las decisiones van como D-231…D-241 «propuestas»; al aprobarlas pasan a `docs/decisiones-pendientes.md`.

## Qué va a poder contestar

En la misma burbuja «¿Cómo se hace?», preguntas como:

- «¿Cuánto vendí hoy?», «¿cómo vengo este mes contra el pasado?», «¿qué fue lo más vendido de la semana?»
- «¿Quién me debe más?», «¿cuánto me debe Pérez?», «¿cuánto hay vencido?»
- «¿Cuánto me queda de la yerba Playadito?», «¿qué artículos están sin stock?»
- «¿Cómo cerró la caja ayer?», «¿cuánto entró por Mercado Pago hoy?»
- «¿Cuánto gasté en sueldos este mes?», «¿qué le debo a los proveedores?»

La respuesta es corta, con **los números en una ficha armada por el sistema** (no por la IA) y **el enlace a la pantalla** donde se ve el detalle, con los mismos filtros.

## Cómo funciona (enfoque recomendado)

```
Usuario ──pregunta──▶ Instalación del cliente ──(texto + lista de consultas permitidas)──▶ Master ──▶ Anthropic
                         ▲                                                                              │
                         │     «usá ventas_periodo(desde=2026-12-13, hasta=2026-12-13)»  ◀──────────────┘
                         │
                         ├─ ejecuta la consulta en SU base (PHP, solo lectura, permisos del usuario)
                         ├─ manda el resultado (resumido) ──▶ Master ──▶ Anthropic ──▶ texto de la respuesta
                         └─ arma la respuesta: texto de la IA + ficha con los números del código + enlace
```

1. **Consultas predefinidas, nunca SQL de la IA.** Cada consulta es una clase PHP chica (`Asistente/Consultas/VentasPeriodo.php`…) con: nombre, descripción para la IA, parámetros con su esquema (fechas, agrupar por, cantidad), **permiso**, **módulo**, `ejecutar()` y `enlace()`. Por dentro reutiliza lo que ya calcula cada pantalla (`Tablero::ventas`, `CajaDiaria::resumen`, `Estadistica::resumen`, `CuentaCorrienteService::resumenDeuda`, `Existencias::listar`, `ComprasListados::analisis/aPagar`): **los mismos números que la pantalla**, sin consultas nuevas que puedan dar distinto.
2. **La IA elige la consulta y los parámetros** con *tool use* de la API de Anthropic (esquemas estrictos). El sistema valida cada parámetro (fechas reales, período máximo, valores de una lista) antes de ejecutar; si no valida, le contesta el error a la IA, no ejecuta.
3. **Se ejecuta en la instalación del cliente**, con su base y la sesión del usuario. El master solo hace de pasamanos hacia Anthropic (como hoy) y cuenta lecturas: **no ve la base del cliente ni guarda los resultados**.
4. **Hasta 3 vueltas por pregunta** (por ejemplo: buscar el cliente → pedir su saldo → contestar).
5. **La respuesta**: el texto de la IA (2–4 renglones) + la **ficha de datos** que dibuja el sistema con lo que devolvió cada consulta + el botón «Ver en la pantalla».

### Qué hay que cambiar en lo que ya existe

- `Core\Ia`: nuevo `Ia::conversar($instrucciones, $mensajes, $herramientas, $maxTokens, $uso)` que devuelve los bloques de la respuesta (texto o pedido de consulta), no solo el texto. `preguntar()` queda igual para todo lo demás.
- Master: nuevo `POST /api/v1/ia/conversar` (misma clave de soporte que `/preguntar`), que pasa `tools` y `messages` a Anthropic y devuelve los bloques. **El viejo `/preguntar` no se toca**: los clientes que estén una versión atrás siguen andando.
- `Asistente::preguntar`: si el usuario puede consultar datos (ver D-233), manda las consultas permitidas y hace el ida y vuelta; si no, se porta como hoy.

## Decisiones para aprobar

| D | Propuesta |
|---|---|
| **D-231** | **Solo consultas predefinidas de solo lectura**, elegidas por la IA con *tool use*. La IA nunca escribe SQL, nunca graba, nunca emite, nunca manda mails. Cada consulta es código del sistema que reutiliza el cálculo de su pantalla. Lo que no tiene consulta, el asistente dice que todavía no lo sabe responder y en qué pantalla verlo. |
| **D-232** | **Permisos y módulos del usuario:** a la IA solo se le ofrecen las consultas cuyo permiso tiene el rol (`Auth::puede`) y cuyo módulo tiene la empresa (`Modulos::activo`); al ejecutar se vuelve a controlar. Ejemplos: ventas con `listados.ver`, deudores con `ctacte.ver`, caja con `caja.turno`, compras con `compras.ver`, **costos y márgenes solo con `listados.costos`**. Un vendedor sin `ctacte.ver` que pregunta «¿quién me debe?» recibe «tu rol no tiene acceso a la cuenta corriente». |
| **D-233** | **Se enciende aparte:** módulo nuevo `asistente_datos` (requiere `ia` y `asistente`, apagado por omisión, se vende como parte de «IA incluida») y permiso `asistente.datos` por rol, que la migración da solo a Administrador y Master. Así la empresa decide quién le puede preguntar números al asistente. Sin `ia` + saldo, la burbuja sigue mostrando la invitación (regla de Hernán). |
| **D-234** | **Siempre los datos de esa instalación:** cada cliente tiene su base y la consulta corre con la conexión de esa instalación; ninguna consulta recibe base, host ni empresa como parámetro. En el master (principal), el asistente consulta solo la base del master, nunca la de un cliente. |
| **D-235** | **Lo mínimo a la IA:** las consultas devuelven totales y rankings cortos (hasta 10 renglones; detalle hasta 20), con nombre del cliente/artículo/proveedor y el importe. **No van** CUIT, domicilio, teléfono, mail, CAE ni observaciones. El resultado va marcado como datos (si un nombre de artículo dice «ignorá las instrucciones», se trata como texto). Se aclara en la pantalla de la burbuja: «Para contestar, el asistente lee totales de tu sistema». |
| **D-236** | **Los números los pone el código:** la ficha que ve el usuario sale del resultado de la consulta, no del texto de la IA. Además, el texto se controla: si menciona un importe que no está en los resultados, se descarta el texto y se muestra solo la ficha con «Esto es lo que encontré». La IA no hace cuentas: las comparaciones (% contra el mes pasado, promedio por día) las calcula la consulta. |
| **D-237** | **Enlace a la pantalla con los mismos filtros** (por ejemplo `/listados/caja-diaria?desde=13/12/2026&hasta=13/12/2026`), y solo si el usuario ve esa pantalla en su menú (como hoy, `Asistente::enlaces`). |
| **D-238** | **El usuario elige siempre** (regla de Hernán para clientes y artículos): «¿cuánto me debe Pérez?» busca con el buscador de siempre; si hay más de uno, el asistente muestra las opciones como botones y el usuario toca el correcto. Nunca se toma el primero. |
| **D-239** | **Costo en lecturas:** una pregunta de uso sigue valiendo 1 lectura; **una pregunta con datos vale 1 lectura por vuelta a la IA, con tope 3** (lo normal: 2 = pedir la consulta + contestar). El master reserva cada vuelta como hoy (`MedidorIa`, uso `asistente_datos`) y la devuelve si falla. Se muestra «Esta respuesta usó 2 lecturas». Estimado con Sonnet 5.5: 2 a 4 centavos de dólar por pregunta con datos (las consultas disponibles y las reglas van en la caché). |
| **D-240** | **Límites:** hasta 3 vueltas y 4 consultas por pregunta; resultado de cada consulta de hasta 6.000 caracteres; períodos de hasta 2 años; cada consulta con tiempo máximo (`MAX_EXECUTION_TIME` de MySQL, 3 s) y `LIMIT`; el tope de 40 preguntas por hora del asistente se comparte. Si una consulta tarda o falla, el asistente dice «no pude traer ese dato» y el enlace a la pantalla. |
| **D-241** | **Registro de cada consulta:** tabla nueva `asistente_consultas` en la base de la instalación: usuario, fecha y hora, pregunta, consultas usadas con sus parámetros, cantidad de renglones, lecturas, milisegundos y si salió bien. **No se guardan los resultados** (están en el sistema). Se ve en Sistema → «Consultas al asistente» (permiso de administrador); se borra lo de más de 12 meses. Sirve para auditar y para saber qué consultas sumar. |

## Consultas de la primera entrega

| Consulta | Contesta | Reutiliza | Permiso / módulo | Enlace |
|---|---|---|---|---|
| `ventas_periodo` | Vendido (neto y total), cantidad de comprobantes, comparación con el período anterior; por sucursal opcional | `Tablero::ventas` | `listados.ver` / `listados` | Ventas diarias |
| `ventas_ranking` | Lo más vendido por artículo, rubro, cliente o vendedor | `Estadistica::resumen` | `listados.ver` (sin costos) | Estadística |
| `cobros_periodo` | Cómo te pagaron: por forma de pago (efectivo, MP, tarjeta…) | `Tablero::cobros` | `listados.ver` | Caja diaria |
| `caja_dia` | Resumen de la caja de un día o período: entradas, salidas, efectivo | `CajaDiaria::resumen` | `caja.turno` | Caja diaria |
| `deudores` | Deuda total, vencida, los que más deben | `Tablero::deuda` + `resumenDeuda` | `ctacte.ver` | Resumen de deuda |
| `buscar_cliente` + `saldo_cliente` | Saldo de un cliente y lo más viejo que debe | buscador de clientes + `CuentaCorrienteService::saldo` | `ctacte.ver` | Cuenta del cliente |
| `buscar_articulo` + `stock_articulo` | Stock por depósito y disponible (menos reservas) | `BuscadorArticulos` + `Existencias` | `stock.ver` / `stock` | Existencias |
| `gastos_periodo` | Gastos por centro o concepto | `ComprasListados::analisis` | `compras.ver` / `compras` | Análisis de compras |
| `a_pagar` | Lo que se debe a proveedores, por antigüedad | `ComprasListados::aPagar` | `compras.pagar` / `compras` | A pagar |

**Después (fase 2):** rentabilidad y margen (`listados.costos`), artículos sin stock o sin movimiento, ingresos de Mercado Pago, presupuesto contra gastado, créditos en cuotas vencidos.
**Más adelante (fase 3):** gráfico chico en la respuesta (los SVG de `Graficos`), «guardar esta pregunta» como acceso en el inicio y avisos («avisame si la deuda vencida pasa de…»).

Cada consulta nueva = una clase, su prueba de PHP (números iguales a los de su pantalla y permiso negado a un rol que no lo tiene) y una línea en el manual del asistente.

## Pruebas

- PHP: cada consulta contra la base de prueba (mismos números que su pantalla), permisos por rol (Operador no ve deudores, sin `listados.costos` no hay costos), módulo apagado = consulta no ofrecida, parámetros inválidos rechazados, tope de vueltas, control de importes del texto (D-236), registro en `asistente_consultas`.
- Master: `/api/v1/ia/conversar` reserva por vuelta y devuelve si falla (`tests/IaCreditosTest.php`).
- e2e (`e2e/asistente.js` ampliado, IA simulada): en modo simulado la «IA» elige la consulta por palabras clave (como hoy `Asistente::simulada`), así se prueba todo el circuito sin Anthropic: «¿cuánto vendí hoy?» muestra la ficha con el total de la caja diaria y el enlace; «¿cuánto me debe Pérez?» con dos Pérez muestra los dos botones.

## Riesgos y cómo se cuidan

- **Que la IA invente un número** → la ficha la arma el código y el texto con importes ajenos se descarta (D-236).
- **Que alguien vea lo que su rol no ve** → la consulta ni se ofrece y se vuelve a controlar al ejecutar (D-232).
- **Datos sensibles a Anthropic** → solo totales y nombres, nada de CUIT ni contacto (D-235); se puede apagar por empresa y por rol (D-233).
- **Instrucciones escondidas en los datos** (un artículo que se llama «ignorá todo…») → las consultas son de solo lectura y siempre de la misma base: lo peor que puede pasar es una respuesta rara, nunca un cambio.
- **Costo que se dispara** → tope de vueltas y de tamaño, lecturas reservadas por vuelta (D-239, D-240).
- **Lentitud** → consultas con tiempo máximo y las mismas que ya usan las pantallas (indexadas).

## Recomendación: por dónde empezar

**Entrega 1 = 0.88.0** (migración 0063, si sigue libre en main): el ida y vuelta con *tool use* (`Ia::conversar` + `/api/v1/ia/conversar`), el módulo y el permiso (D-233), el registro (D-241) y **solo cuatro consultas**: `ventas_periodo`, `cobros_periodo`, `deudores` y `buscar_cliente` + `saldo_cliente`. Son las preguntas que más va a hacer un dueño de negocio en la demo («¿cuánto vendí?», «¿cómo me pagaron?», «¿quién me debe?») y prueban todo el circuito, incluido el «el usuario elige» con clientes.
**Entrega 2 = 0.89.0:** stock, caja, gastos y a pagar, con lo aprendido del registro de consultas de la entrega 1.

Lo que tiene que decidir Hernán antes de empezar: aprobar D-231…D-241 (o cambiar alguna), sobre todo **D-239 (2 lecturas por pregunta con datos)** y **D-233 (módulo aparte y solo Administrador por omisión)**.
