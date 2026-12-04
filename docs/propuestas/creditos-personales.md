# Propuesta: módulo «Créditos personales» (venta en cuotas con financiación propia)

Pedido de Hernán, 04/12/2026 (versión 0.71.0). **Propuesta para definir, todavía sin código.**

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
| **C. Tasa con sistema alemán** | Capital igual en cada cuota; cuota decreciente. | Poco usado en comercio; opcional. |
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

## 9. Para definir con Hernán

1. ¿Qué cliente lo pide? ¿Factura las ventas a crédito o las hace con presupuesto? ¿Cómo calcula hoy la cuota (coeficiente por plan, o cuota a ojo)?
2. ¿Frecuencias que usa (semanal, quincenal, mensual) y si vence un día fijo o a N días de la venta?
3. Mora: ¿% por día o por mes? ¿Días de gracia? ¿Cargo fijo? ¿Caducidad de plazos?
4. Cancelación anticipada: ¿con quita? ¿cuál (intereses no devengados, % fijo)?
5. Límite: ¿qué método usa hoy? ¿Carga ingresos de sus clientes? ¿Consume el capital o el total?
6. ¿Pide garante o pagaré? ¿Tiene cobradores en la calle?
7. ¿Su contador prefiere facturar todo al vender o los intereses por cuota?
8. ¿Está inscripto en el registro del BCRA de proveedores no financieros de crédito?
