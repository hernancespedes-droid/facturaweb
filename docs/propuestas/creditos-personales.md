# Propuesta: módulo «Créditos personales» (venta en cuotas con financiación propia)

Pedido de Hernán, 04/12/2026 (versión 0.71.0). **Diseño definido con las respuestas de Hernán del 04/12/2026 (punto 9); todavía sin código.**

No lo pidió un cliente: es un **módulo para vender suscripciones**. Por eso todo es una opción de la configuración de cada instalación, con valores por omisión
razonables, y Claude elige qué opciones ofrecer (decisiones D-168 a D-177, punto 9).

Clientes de FacturaWeb que financian con su propia plata («crédito de la casa»): venden un producto, pactan cuotas semanales, quincenales o
mensuales con un precio total mayor que el de contado, cobran cada cuota con fecha tope, cobran mora si se atrasan, aceptan adelantos y cancelaciones
anticipadas, y no le dejan a nadie comprar más de lo que le otorgaron.

---

## 1. Cómo funciona este negocio (lo que hay que cubrir)

1. **Venta**: presupuesto o factura del producto a precio de contado (ej. teléfono $ 100.000). Puede haber **anticipo** (entrega inicial).
2. **Plan**: cantidad de cuotas + frecuencia (semanal, quincenal, mensual) + recargo o tasa → valor de la cuota (ej. 10 cuotas mensuales de $ 20.000 = $ 200.000).
3. **Documento**: solicitud/contrato de crédito con plan de pagos, firmado por el cliente (y garante si corresponde), muchas veces con pagaré.
   Se entrega **libreta o cupones de pago** (uno por cuota, con vencimiento y código de barras).
4. **Cobranza**: en el local, por cobrador a domicilio, transferencia o link de pago. Recordatorio antes del vencimiento.
5. **Mora**: días de gracia, interés punitorio por día de atraso, a veces un cargo fijo de gestión; con N cuotas impagas se puede dar por vencido todo (caducidad de plazos).
6. **Adelantos y cancelación anticipada**: con o sin quita de intereses, según la política del comercio.
7. **Límite de crédito**: tope por cliente que se consume al vender en cuotas y se libera al pagar.

---

## 2. Cómo se calcula la cuota (el cliente del sistema elige el método)

Todos los métodos terminan en lo mismo: **cada cuota partida en capital + interés** (sin esa separación no se puede calcular una quita por cancelación anticipada,
ni el IVA de los intereses, ni lo que libera el límite).

| Método | Cómo se pacta | Uso habitual |
|---|---|---|
| **A. Recargo por plan (coeficiente)** | Tabla de planes: «10 mensuales = ×2,00», «20 quincenales = ×2,10», «40 semanales = ×2,20». Cuota = precio × coeficiente ÷ cuotas. | **El más común en comercios** (igual que los coeficientes de tarjeta). Recomendado por omisión. |
| **B. Tasa con sistema francés** | Tasa nominal por período; cuota fija; el interés se calcula sobre el saldo. | Financieras y comercios más formales. |
| **C. Interés directo (tasa sobre el capital)** | Tasa por mes sobre el monto financiado: total = capital × (1 + tasa × meses). Cuota fija. | Muy usado en créditos de comercio y «préstamos personales» chicos: fácil de explicar («5 % por mes»). |
| **D. Cuota a mano** | El vendedor pacta «10 de $ 20.000»; el sistema calcula la tasa implícita para informarla. | Para negociar caso por caso (con permiso). |

Para A y D hay que elegir **cómo se reparte el interés entre las cuotas** (importa al cancelar antes):
- **Francés con la tasa implícita** (cada cuota trae más interés al principio): es lo financieramente correcto y protege al comercio.
- **Lineal** (cada cuota mitad capital, mitad interés en el ejemplo): más simple de explicar, favorece al deudor que cancela antes.
- (La «regla del 78», que carga todavía más interés al principio, existe pero no se recomienda: castiga al que cancela y es difícil de defender.)

**Ejemplo** ($ 100.000, 10 cuotas mensuales de $ 20.000):

| | Tasa del período | TNA | TEA | CFT con IVA 21 % sobre intereses |
|---|---|---|---|---|
| 10 mensuales de $ 20.000 | 15,10 % | 181 % | 441 % | 649 % |
| 20 quincenales de $ 10.000 | 7,75 % | 186 % | 500 % | 761 % |
| 40 semanales de $ 5.000 | 3,93 % | 204 % | 642 % | 1.020 % |

Francés, cuota 1: interés $ 15.100 + capital $ 4.900; cuota 10: interés $ 2.624 + capital $ 17.376.
**Cancelando después de pagar 4 cuotas**: debe $ 120.000 sin quita; $ 75.489 con quita francesa; $ 60.000 con quita lineal.
El sistema tiene que mostrar estos números antes de confirmar: son obligatorios en el contrato (ver punto 6).

Otras opciones del plan: anticipo mínimo (% o monto), redondeo de la cuota (a $ 10 / $ 100, la diferencia va a la última), primer vencimiento
(a 7/15/30 días o día fijo del mes), vencimiento en día no hábil pasa al siguiente, monto mínimo y máximo financiable por plan, planes vigentes por rubro o artículo.

---

## 3. Vencimientos y mora

- Cada cuota tiene **fecha tope**. Opcional: **días de gracia** (ej. 3) en los que no corre mora.
- **Interés punitorio** configurable: % diario o mensual sobre la cuota vencida (o solo sobre su capital), desde el vencimiento o desde el fin de la gracia.
  Opcional un **cargo fijo por gestión de cobranza** por cuota atrasada.
- **Tope del punitorio** configurable. Referencia: a los bancos el BCRA no les permite punitorios mayores al 50 % de la tasa compensatoria, y el art. 771 del
  Código Civil y Comercial permite al juez reducir tasas desproporcionadas. Conviene que el comercio no se pase (a confirmar con su abogado o contador).
- La mora **no se graba día a día** (Ferozo no tiene tareas programadas): se calcula al mostrar o cobrar y se congela en el recibo.
- **Orden de imputación de un pago**: primero gastos y punitorios, después interés, después capital, de la cuota más vieja a la más nueva (art. 903 CCyC: el pago a cuenta se imputa primero a intereses).
- **Quita de punitorios** (condonar la mora) solo con permiso, y queda registrada.
- **Caducidad de plazos** opcional: con N cuotas impagas, se da por vencido todo el saldo.
- **Estado del cliente**: al día / atrasado / moroso (más de X días) / en gestión o legales. El moroso no puede sacar un crédito nuevo (salvo autorización).

---

## 4. Pagos adelantados y cancelación anticipada (según la configuración del cliente del sistema)

**Pago adelantado de cuotas** (sin cancelar todo):
- Se aplica a **la próxima cuota** (lo normal) o a **las últimas** (acorta el plazo). Lo elige el comercio en la configuración y se puede cambiar en el recibo con permiso.
- Opcional: **bonificación por pronto pago** (% de descuento si paga la cuota X días antes del vencimiento).

**Cancelación anticipada (total o parcial)**, modo configurable:
1. Sin quita: paga todas las cuotas que faltan.
2. **Quita de los intereses no devengados**: paga el capital que falta (más el interés corrido de la cuota en curso, si se elige). Recomendado.
3. Quita de un % fijo de los intereses que faltan.
4. Opcional: **comisión por precancelación**. Referencia del BCRA para bancos: no se cobra si ya pasó la cuarta parte del plazo o 180 días.

Cancelación parcial: el comercio elige si **baja el valor de las cuotas** o **baja la cantidad** de cuotas. Toda quita queda como un comprobante de crédito (AC o NC) para que la cuenta cierre.

---

## 5. Límite de crédito (métodos para elegir)

Hoy FacturaWeb ya tiene `clientes.credito` con un control simple (deuda en cuenta corriente + este comprobante ≤ límite; 0 = sin límite, D-02).
El módulo lo amplía con métodos a elegir **por instalación** (y por cliente cuando haga falta):

| Método | Cómo funciona | Cuándo conviene |
|---|---|---|
| **1. Monto fijo** | El comercio asigna un tope en pesos a cada cliente. | Lo más simple; es lo que hay hoy. |
| **2. Capacidad de cuota** | Se carga el ingreso mensual declarado; la suma de cuotas de todos sus créditos (llevadas a mes: semanal × 4,33, quincenal × 2) no puede pasar un % (ej. 30 %). Los bancos tienen un tope del 50 % cuota/ingreso. | El más usado para préstamos en cuotas: limita lo que puede pagar, no solo lo que debe. |
| **3. Por categoría (scoring simple)** | Categoría A/B/C/D con un límite cada una, calculada por puntos: antigüedad como cliente, atraso promedio, créditos cancelados sin atraso, situación en la Central de Deudores del BCRA (consulta pública por CUIT/CUIL), documentación (recibo de sueldo, garante). | Comercios con muchos clientes; se decide parejo y sin discutir caso por caso. |
| **4. Escalonado por comportamiento** | Arranca bajo (ej. $ 100.000); al cancelar un crédito sin atrasos sube un % (ej. +30 %); con atrasos baja o se congela. | Clientes nuevos sin historial; es como trabajan muchas financieras de comercio. |

Se pueden combinar (ej. categoría + capacidad de cuota: rige el menor).

**Qué consume el límite** (configurable):
- **El capital que falta pagar** (recomendado): el límite se usa por lo que costó el producto, no por los intereses; al pagar cada cuota se libera su parte de capital.
- O **el total de cuotas pendientes** (con intereses): más conservador; al pagar cada cuota se libera la cuota entera.

Otros topes opcionales: **cantidad de créditos abiertos a la vez**, **cuota máxima**, y **límite rotativo** (se libera al pagar) o **por operación** (cada crédito se evalúa solo).
Pasarse del límite: no deja, salvo con el permiso `creditos.exceder` o la clave de un supervisor (igual que la autorización de stock), y queda registrado.
El control se hace con la fila del cliente bloqueada dentro de la transacción (dos vendedores a la vez no pueden pasarse entre los dos).

---

## 6. Lo legal y lo fiscal (para que el sistema lo cumpla; validar con el contador y un abogado)

- **Ley 24.240 de Defensa del Consumidor, art. 36**: en las ventas a crédito al consumidor el documento tiene que decir, **bajo pena de nulidad**: descripción del producto,
  precio de contado, anticipo, monto financiado, **tasa de interés efectiva anual**, total de intereses o **costo financiero total (CFT)**, cantidad, periodicidad y monto de las cuotas.
  Si no figura la tasa, se aplica la tasa pasiva promedio del BCRA. → El sistema imprime el **contrato/solicitud** con todo eso calculado, y el CFT en la pantalla y en la libreta.
- **Pagaré**: en relaciones de consumo los jueces piden el contrato junto con el pagaré para ejecutarlo; por eso importa imprimir el contrato completo. El sistema puede imprimir el pagaré como opcional.
- **Código Civil y Comercial**: arts. 768–771 (intereses moratorios y punitorios; el juez puede reducir tasas desproporcionadas) y 903 (imputación del pago).
- **BCRA – Otros Proveedores No Financieros de Crédito**: quienes financian por encima de cierto monto tienen que inscribirse en el registro del BCRA (trámite por ARCA con clave fiscal)
  y quedan con obligaciones de información. El BCRA **modernizó ese régimen el 26/11/2026**: cada cliente del sistema tiene que verificar si le corresponde. El sistema puede, más adelante, armar los datos para informar.
- **IVA de los intereses**: la financiación de una venta es accesoria a la venta y se grava igual que ella. Dos formas de facturar, configurables:
  1. **Todo en la venta**: factura por el precio financiado completo. Simple; el IVA se paga por adelantado.
  2. **Contado + intereses por cuota**: factura por el precio de contado y una ND por los intereses de cada cuota al vencer o al cobrarse (lo que pase antes).
  Los punitorios se gravan cuando se cobran. → **Decisión del contador de cada cliente**; el sistema soporta las dos. Si la venta es con presupuesto (X), no hay factura (como hoy).

---

## 7. Cómo encaja en FacturaWeb

**Módulo vendible aparte** (`Core\Modulos::LISTA`, apagado por omisión, grupo «Créditos personales»): `creditos` (base) + partes opcionales `creditos_cobradores`
(rutas y rendición de cobradores) y `creditos_bcra` (consulta a la Central de Deudores).

**Flujo de la venta**: presupuesto o factura → en «Cómo se paga» una forma de pago nueva **«Crédito personal»** → se elige el plan → simulador (cuotas, vencimientos, TEA, CFT,
límite disponible) → confirmar → se emite el comprobante y se otorga el crédito en la **misma transacción**.

**Tablas nuevas** (migraciones aditivas):
- `creditos_planes`: nombre, frecuencia, cuotas, método, coeficiente o tasa, anticipo mínimo, montos mín./máx., vigente.
- `creditos`: cliente, comprobante de origen (`subdiario_id`), plan, contado, anticipo, capital, intereses, tasa, TEA, CFT, fecha, estado, garante.
- `creditos_cuotas`: número, vencimiento, capital, interés, IVA del interés, total, saldo, fecha de pago.
- `creditos_movimientos`: pagos, mora cobrada, quitas, condonaciones, cancelaciones (con usuario).
- Configuración en `configuracion` (`creditos.*`); en `clientes`: ingreso declarado, categoría, límite.

**Cuenta corriente**: cada cuota es un débito en `ctact` (un `tico` nuevo de débito, a definir) que cancela el comprobante de origen. Así **los recibos, la imputación,
el extracto, la deuda por antigüedad y el portal funcionan sin cambios**; el recibo suma la mora calculada al día y los botones «Adelantar cuotas» y «Cancelar todo».
La mora cobrada y las quitas van como AD/AC (o ND/NC si el contador lo pide).

**Pantallas** (menú «Créditos»): Simulador · Planes · Créditos otorgados (grilla) · Ficha del crédito (plan de pagos, imprimir contrato, pagaré, libreta/cupones) ·
Vencimientos del día y de la semana · Morosos por antigüedad (1–30, 31–60, 61–90, +90 días) · Cartera (capital a cobrar, intereses a devengar, cobrado del mes) ·
Límites de clientes. Todas con las reglas de grillas; clientes con buscador + lupa.

**Avisos**: recordatorio por WhatsApp (`wa.me`) o mail antes del vencimiento y aviso de atraso; en el portal del cliente, sus cuotas. Link de Mercado Pago por cuota (ya está el módulo).

**Permisos**: `creditos.ver`, `creditos.otorgar`, `creditos.cobrar`, `creditos.exceder` (pasarse del límite), `creditos.quitas` (condonar mora o hacer quitas a mano),
`creditos.configurar` (planes, tasas, métodos).

**Configuración por instalación**: método de cálculo y reparto del interés · redondeo · días de gracia · punitorio (tasa, base, tope) y cargo fijo · caducidad tras N cuotas ·
adelanto (próxima o últimas) y pronto pago · cancelación anticipada (modo, % de quita, comisión) · método de límite y qué lo consume · forma de facturar los intereses ·
días no hábiles.

---

## 8. Entregas sugeridas

- **A — Otorgar**: planes, simulador, forma de pago «Crédito personal», cuotas en cuenta corriente, contrato con TEA/CFT, libreta/cupones, límite fijo y capacidad de cuota.
- **B — Cobrar**: mora al día en el recibo, días de gracia, punitorio con tope, adelantos, cancelación anticipada con quita, condonaciones, vencimientos y morosos.
- **C — Gestionar**: límite por categoría y escalonado, consulta al BCRA, recordatorios por WhatsApp/mail, cuotas en el portal, cartera, cobradores con rutas y rendición,
  facturación de intereses por cuota (si algún contador lo pide).

---

## 9. Definido con Hernán (04/12/2026) y decisiones de Claude

Respuestas de Hernán: no lo pidió un cliente, es para vender suscripciones; los que lo compren lo van a usar mucho; la mora con interés y opciones de lo que
más se usa; la quita por cancelación anticipada es una opción de cada cliente; hoy no tienen límite y el sistema tiene que tenerlo; búsqueda de garante;
algunos tienen cobradores y otros no; facturación de intereses con opciones o lo más usado; algún cliente puede estar inscripto en el BCRA.
Con eso, Claude decide (a confirmar por Hernán al ver la entrega):

- **D-168 — Módulos que se venden.** `creditos` (base: planes, otorgar, cuotas, cobrar, mora, adelantos y cancelación, límite y garantes),
  `creditos_cobradores` (rutas, cobro desde el celular y rendición) y `creditos_bcra` (consulta a la Central de Deudores y datos para informar). Grupo «Créditos personales»
  en Instalaciones, apagados por omisión; el master los tiene siempre.
- **D-169 — Métodos de cálculo** (cada plan elige el suyo): **coeficiente por plan** (por omisión), **interés directo** (% mensual sobre el capital), **francés** (TNA, cuota fija)
  y **cuota a mano** (solo con permiso `creditos.cuota_manual`). Se deja afuera el alemán (cuota decreciente: casi no se usa en comercio y confunde en la libreta).
  Para quitas y límite, el interés se reparte **francés con la tasa implícita** (por omisión) o **lineal** (opción). Redondeo de cuota a $ 1/10/100; la diferencia va a la última.
- **D-170 — Frecuencias.** Semanal, quincenal y mensual (**diaria** como opción para quien cobra con cobrador todos los días). Primer vencimiento: a N días de la venta o en día fijo
  (día del mes / día de la semana); día no hábil → siguiente hábil (domingos y feriados nacionales cargados en una tabla).
- **D-171 — Mora** (lo más usado en el mercado, se combinan): **interés punitorio diario %** sobre lo vencido (por omisión), o **% mensual prorrateado por día**, más un
  **cargo fijo por cuota vencida** opcional; días de gracia (por omisión 0; si paga dentro de la gracia no hay mora, pasada la gracia corre desde el vencimiento).
  Base: la cuota vencida completa (por omisión) o solo su capital. **Tope**: por omisión, que el punitorio anual no supere el 50 % de la tasa del crédito; se puede cambiar, con aviso.
  La mora se calcula al día al mostrar o cobrar; condonarla pide `creditos.quitas`. Caducidad de plazos opcional (N cuotas impagas).
- **D-172 — Adelantos y cancelación anticipada.** Opciones de cada cliente: **sin quita**, **quita de intereses no devengados** (por omisión: es lo que exige el BCRA a los bancos y
  lo más defendible ante Defensa del Consumidor) o **% de quita sobre los intereses que faltan**; comisión por precancelación opcional. Adelanto parcial: a la próxima cuota (por omisión)
  o a las últimas; en cancelación parcial con quita, bajan las cuotas o la cantidad (elige el cliente del sistema). Bonificación por pronto pago opcional.
- **D-173 — Límite obligatorio.** Campo nuevo `clientes.limite_creditos` (el `credito` de cuenta corriente sigue como está, D-02). Cliente sin límite asignado = **límite por omisión de la configuración**
  (nunca «sin límite»). Métodos que se combinan (rige el menor): **monto fijo** (por omisión), **capacidad de cuota** (% del ingreso declarado, por omisión 30 %),
  **escalonado** (sube un % al cancelar un crédito sin atrasos de más de N días; baja o se congela con atrasos) y **por categoría** (A/B/C/D con puntos por antigüedad, atrasos,
  créditos cancelados, situación BCRA y documentación). Consume el **capital que falta pagar** (por omisión) o el total de cuotas. Tope opcional de créditos abiertos a la vez.
  Pasarse: `creditos.exceder` o clave de supervisor, registrado. Control con la fila del cliente bloqueada.
- **D-174 — Garantes.** El garante es un **cliente del sistema** (buscador + lupa + alta rápida por CUIT/DNI, como el resto). Uno o más por crédito; el plan puede **exigir garante**
  (siempre, o desde un monto). Al elegirlo se ve su situación: sus propios créditos y atrasos, de cuántos es garante y por cuánto (exposición), y la Central de Deudores si está `creditos_bcra`.
  Opciones: el garante no puede tener atrasos; tope de garantías por persona. El garante figura en el contrato y en la gestión de morosos (para llamarlo o mandarle el aviso).
- **D-175 — Cobradores** (`creditos_cobradores`). Cobrador = usuario con permiso `creditos.cobrador`; cada cliente tiene cobrador y zona/orden de visita. **Hoja de ruta del día**
  (cuotas vencidas y a vencer por cobrador, en el celular y para imprimir), **cobro desde el celular** (recibo a su nombre, en un turno de caja propio), **rendición**
  (lo cobrado contra lo entregado; diferencias) y **comisión** % sobre lo cobrado. Sin el módulo, todo se cobra en el mostrador con el recibo de siempre.
- **D-176 — Facturación de intereses** (opción por instalación, se informa al contador):
  1. **Todo en la venta** (por omisión, lo más usado en comercios): la factura es por el precio financiado; renglón del artículo al precio de contado + renglón «Financiación N cuotas».
  2. **Contado en la venta + intereses por cuota**: factura al contado y una **ND por los intereses** de cada cuota al cobrarla o al vencer (lo que pase antes).
  La **mora cobrada** va en ND si la venta fue fiscal, o en AD si fue con presupuesto. Las quitas, en NC/AC. Si la venta es con presupuesto (X), nada va a ARCA, como hoy.
- **D-177 — BCRA.** En la configuración: «Inscripto en el registro de proveedores no financieros de crédito» + número; si está, sale en el contrato. Los atrasos se clasifican
  con las **situaciones del BCRA** (1 normal hasta 31 días, 2 hasta 90, 3 hasta 180, 4 hasta 365, 5 más) para todos, inscriptos o no, y con `creditos_bcra` se arma el archivo para informar.
- **Cuenta corriente**: cada cuota es un débito de `ctact` con **`tico` 6** (libre: 1 FC, 2 ND, 3 AD, 4 PR, 5 CM).

### Orden de trabajo

- **Entrega A** — planes (los 4 métodos), simulador, forma de pago «Crédito personal», cuotas en cuenta corriente, contrato con TEA/CFT, libreta/cupones, límite (fijo, capacidad de cuota,
  por omisión), garantes, facturación de intereses opción 1.
- **Entrega B** — cobranza: mora al día en el recibo, gracia, tope, condonación, adelantos, cancelación anticipada con las tres quitas, vencimientos del día, morosos por situación,
  cartera, opción 2 de facturación de intereses, recordatorios por WhatsApp/mail.
- **Entrega C** — límite escalonado y por categoría, `creditos_bcra` (consulta y archivo), `creditos_cobradores`, cuotas en el portal y link de Mercado Pago por cuota.
