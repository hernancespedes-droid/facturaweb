# Manual de FacturaWeb para el asistente

FacturaWeb es el sistema de facturación web de O&S (Organización & Sistemas). Reemplaza al sistema de escritorio de O&S hecho en Visual FoxPro (el «VFP»).
Cada empresa cliente tiene su propia instalación, con su dirección, su base de datos, su logo y su color. Funciona en la PC y en el celular, y se puede instalar como app.
Cada parte del sistema es un **módulo**: O&S prende o apaga los módulos de cada empresa según lo que contrató. Entre corchetes, al lado de cada tema, figura el módulo que lo habilita
(«[módulo: base]» = lo tienen todos).

## Cosas generales [módulo: base]

- **Ingresar**: usuario y contraseña. A los 5 intentos fallidos el usuario se bloquea 15 minutos. «Recordarme» deja la sesión 30 días en ese equipo. Por inactividad (4 horas) pide entrar de nuevo.
  Una contraseña temporal (la que da el administrador u O&S) obliga a elegir una nueva al entrar. Para cambiar la propia: tocar el nombre del usuario arriba a la derecha (Mi contraseña).
  Si alguien se olvidó la contraseña: el Administrador de la empresa la cambia en Sistema → Usuarios, o se pide a O&S por un ticket de soporte.
- **Menú**: agrupado en Maestros, Facturación, Cuenta corriente, Créditos, Caja, Listados, Compras, Tablas, Stock, Sistema y Ayuda. Cada usuario ve solo lo que su rol le permite.
  Puede estar al costado (una columna angosta con ícono y nombre, que se abre entera con «Expandir menú») u horizontal (arriba, con desplegables): se elige en Sistema → Configuración → Apariencia y vale para todos. En el celular se abre con ☰ y abajo queda una barra con Inicio, Vender, Caja, Clientes y Stock.
  En el celular el menú se abre con el botón ☰.
- **Skin (el aspecto del sistema)**: hay tres: «Original» (azul, tarjetas), «Talonario» (verde, como un formulario preimpreso) y «En vivo» (la factura se ve en una hoja al costado mientras se carga). Se elige en Sistema → Configuración → Apariencia, vale para todos los usuarios y se puede cambiar cuando se quiera: no toca datos ni lo que se imprime. Si la opción no aparece, O&S dejó uno fijo: pedirlo por un ticket.
  La hoja al costado, la frase de arriba de la factura, «¿Cómo paga?» en la misma pantalla, los totales por día del listado y la barra de abajo del celular son solo de «En vivo»; en los otros dos la factura se carga en un formulario, la forma de pago se elige al revisar y se emite igual.
- **Fondo oscuro o claro**: botón «Oscuro / Claro» (una luna o un sol) arriba a la derecha. Cada usuario lo elige en su navegador.
- **Inicio (tablero)**: «Cómo viene el negocio»: venta del período contra el anterior, ventas de hoy, ticket promedio, margen (si el rol ve costos), cobrado, deuda de clientes y lo vencido,
  turno de caja, gráficos de venta, lo más vendido, mejores clientes, «Cómo te pagaron» y «Para atender» (avisos con su botón). Filtros Hoy, Este mes, Mes pasado, 12 meses.
- **Grillas** (todas las tablas con datos): tocar el título de una columna ordena (otra vez invierte); botón **Excel** baja todo lo filtrado (no solo la página); al lado, **Compartir**
  manda el listado por WhatsApp (enlace que dura 7 días), por mail (adjunto) o copia el enlace, en Excel o PDF. La grilla tiene su propio desplazamiento hacia abajo y a la derecha.
  En el celular se ve como tarjetas.
- **Buscadores de clientes y artículos**: se escribe código, código de barras, SKU, CUIT o parte del nombre (cada palabra se busca por separado) y se elige de la lista que aparece debajo
  (con el mouse o ↑ ↓ Enter). Nunca se elige solo. La **lupa** al lado abre la lista completa para filtrar y elegir. La pistola de códigos de barras funciona en los buscadores de artículos.
- **Enter pasa al campo siguiente** en los formularios (como en el sistema de escritorio); desde el último campo queda en el botón principal y un segundo Enter recién ahí graba.
- **Fechas**: se escriben dd/mm/aaaa o con el botón del calendario. En los filtros Desde/Hasta hay períodos rápidos (hoy, ayer, esta semana, este mes, mes pasado, últimos 30 días, este año).
- **Importes**: se escriben con coma decimal; el sistema pone solo los puntos de miles.
- **Instalar como app**: en Chrome o Edge (PC y Android) aparece «Instalar app» en la barra de direcciones o en el menú ⋮ → «Instalar». En iPhone: Safari → Compartir → «Agregar a inicio».
- **Ayuda y soporte**: Ayuda → Soporte de O&S abre un ticket (error, consulta, pedido de mejora, ARCA) con captura opcional; O&S contesta ahí y por mail. [módulo: soporte]

## Facturar (factura, nota de crédito, nota de débito) [módulo: base]

- Menú **Facturación → Nueva factura** (también Nueva nota de crédito, Nueva nota de débito). Arriba una frase dice para quién es, la fecha y el concepto: tocar cada dato lleva a cambiarlo. Al costado se ve la hoja tal como va a salir. Flujo: formulario → **Revisar y cobrar** → **Emitir**. Al revisar el sistema calcula todo y no graba nada.
- **Cliente**: buscador con lupa. Botón **«+»** al lado de la lupa para dar de alta uno nuevo sin salir: se escribe el CUIT y trae de ARCA razón social, condición de IVA, domicilio y qué factura le corresponde.
  «Sin CUIT (consumidor final)» para el que no tiene.
- **Letra automática**: empresa Responsable Inscripta hace A a inscriptos y monotributistas y B al resto (exentos, consumidores finales); monotributista o exento hace siempre C.
- **Ítems**: un renglón de carga arriba (artículo con buscador, pistola o lupa; descripción; cantidad; precio; IVA; «Sumar un texto debajo del ítem» para un detalle que se imprime). **Enter suma el ítem** y vuelve al buscador.
  Abajo queda la grilla: se corrige cantidad (también con − y +) o precio en el lugar, ✎ lo vuelve al renglón de carga, ✕ lo quita. El total está en el botón naranja. «¿Cómo paga?» se puede elegir ahí mismo o en la revisión.
- **Facturación → Comprobantes**: agrupa por día con su total; al tocar uno se ve la hoja al costado con Imprimir, Abrir, PDF, Copiar y Nota de crédito.
- En la **A** los precios van sin IVA (netos) y el IVA se suma; en la **B** y la **C** van con IVA incluido.
- **Otros datos**: descuento general %, vendedor, condición de pago, concepto (productos / servicios / ambos; servicios pide período y vencimiento del pago), **fecha** (con calendario:
  productos hasta 5 días antes o después de hoy, servicios hasta 10; las fechas van en orden por tipo, letra y punto de venta), observaciones, orden de compra, mails.
- **Cómo se paga** se elige al final, en la pantalla de revisión, con el total grande: **Contado** o **Cuenta corriente** (arranca en la forma de pago de la ficha del cliente).
  Al contado, «Emitir» abre la ventana **Cobrar venta**: se pueden mezclar medios (efectivo, tarjeta, cheque, billetera virtual, transferencia, una parte a cuenta corriente),
  muestra lo pagado y el **vuelto** en grande, con botones «Justo», montos redondos y billetes. Pagar de menos no deja emitir; pagar de más sí (el vuelto es informativo).
- **ARCA (factura electrónica)**: al emitir se pide el CAE; el comprobante nace con el número de ARCA, CAE, vencimiento y QR. Si ARCA rechaza, no se graba nada y muestra el motivo.
  Si ARCA no contesta no se reintenta solo (no se duplica). Si quedó «aprobado por ARCA y no grabado»: Sistema → ARCA → Grabar.
- **Nota de crédito**: lleva el comprobante asociado; lo más fácil es abrir la factura y usar el botón para hacer la nota de crédito, que trae los renglones. No puede superar lo que queda por acreditar.
- **Crédito del cliente**: si el cliente tiene límite y la venta a cuenta corriente lo supera, hace falta permiso y tildar «Autorizo exceder el crédito».
- **Copiar comprobante**: en la ficha de una factura, nota de débito o presupuesto, botón «Copiar comprobante» abre uno nuevo igual (sin fecha ni forma de pago) para cambiar y emitir.
- **Consultar comprobantes**: Facturación → Comprobantes, con filtros (fechas, tipo, cliente, número). Desde la ficha: imprimir (A4 o ticket), PDF, mandar por mail o WhatsApp, ticket de cambio.
- **Impresión**: Tablas → Parámetros → «Impresión de comprobantes»: Hoja A4, Ticket 80 mm o Ticket 50 mm. El PDF y el mail siempre en A4.
- **Logo en los comprobantes**: Sistema → Configuración → Logo de los comprobantes.

## Presupuesto (vender sin factura de ARCA) [módulo: base]

- **Facturación → Nuevo presupuesto**: se carga como una factura, letra X, precios con IVA incluido. Se cobra o va a cuenta corriente y descuenta stock, pero **no es fiscal**:
  no va al IVA ventas, al Libro IVA Digital ni al portal. Se imprime como «documento no válido como factura» y se manda por mail o WhatsApp.
- **Generar factura**: desde el presupuesto, una sola vez; sale con la letra que corresponda y va a ARCA, pero no vuelve a mover caja, cuenta corriente ni stock.
- **Contrapartida** (nota de crédito X): corrige un presupuesto, repone stock y deja saldo a favor.
- Opción «Presupuestos sin IVA» en Sistema → Configuración: el precio de cada renglón es el final y no calcula IVA.

## Mails a clientes [módulo: mails_clientes]

- **Maestros → Mails a clientes → Nuevo mail**: asunto, texto (donde se escribe {cliente} sale el nombre de cada uno), una **imagen que se ve adentro del mail** (JPG, WEBP o PNG) y hasta 5 documentos adjuntos (5 MB en total).
- A quién: **solo a los facturados en un período** (desde / hasta) o **a todos los clientes activos**. Usa el mail para las facturas de la ficha; los que no tienen mail se avisan y no reciben.
- «Guardar y revisar» muestra cómo llega y la lista para destildar a quien no va. **Mandarme una prueba** lo manda solo a uno. **Enviar a N mails** pide confirmación.
- Sale de a poco (100 por hora por omisión, se cambia en Sistema → Configuración) mientras haya alguna pantalla del sistema abierta. Se puede pausar, seguir, cancelar lo que falta y reintentar los que no salieron. «Usar de nuevo» arma otro igual.
- Cada mail lleva un enlace para no recibir más. «No quieren recibir» muestra esas direcciones; las facturas les siguen llegando. Permiso: Administrador, o el rol que lo tenga.

## Kiosco (venta rápida de mostrador) [módulo: kiosco]

- Se habilita en Tablas → Parámetros → «Habilitar modo Kiosco» y por rol (permiso Kiosco). Menú Facturación → Kiosco.
- Productos en tarjetas con precio y stock, buscador, filtro por rubro y pistola (código + Enter suma al carrito). Carrito a la derecha (en el celular abajo), con − / + y ✕.
- Cliente: arranca en consumidor final; «Cambiar» para elegir otro. **Cobrar** arma un presupuesto y abre la ventana de cobro (con Mercado Pago si está activo).
- El orden de las tarjetas se fija en la ficha del artículo («Posición en el kiosco»). Cambiar el precio en el kiosco pide un permiso.

## Cambio de mercadería y ticket de cambio [módulo: cambios]

- Se habilita en Tablas → Parámetros → «Habilita modo ticket de cambio». En la factura o el presupuesto, botón **Ticket de cambio**: PDF sin importes con un código y QR.
- **Facturación → Cambio de mercadería**: se lee o escribe el código del ticket, se marca qué devuelve y qué se lleva y **solo se cobra la diferencia**.

## Mercado Pago [módulo: mercadopago]

- **Cobrar con Mercado Pago (QR / link)**: en la ventana Cobrar venta o en la revisión. La venta **no se emite hasta que se acredita el pago**; después se emite y se imprime sola.
  El cobro vence a los 30 minutos. Con Mercado Pago activo, «MERCADO PAGO» no se puede elegir a mano como medio de pago (solo con el botón).
- **Recibo con Mercado Pago**: en Nuevo recibo, «Cobrar con Mercado Pago»: el recibo se emite cuando se acredita.
- **Facturación → Cobros con Mercado Pago**: los cobros pendientes y los «Cobrado, falta emitir» (por ejemplo si se acabó el stock), con «Emitir ahora».
- **Facturación → Ingresos de Mercado Pago**: toda la plata que entra a la cuenta, venga o no de una venta. Campanita arriba con los ingresos sin ver y cartel con sonido cuando entra plata.
- Las credenciales de Mercado Pago de cada empresa las carga O&S.

## Cobros de Mercado Pago a deudores [módulo: mp_asignar]

- **Cuenta corriente → Cobros de Mercado Pago sin asignar**: cada transferencia que entró y no es una venta, con la propuesta de qué cliente es y qué facturas cancela, y la confianza (alta, media, baja).
- «Confirmar» hace el recibo con un toque; «Cambiar / Elegir cliente» para corregir; «No es cobranza»; «Deshacer» anula el recibo. El sistema aprende quién paga por quién.
- Con IA incluida, «Preguntarle a la IA» para las de confianza baja (1 lectura cada una); lo de la IA siempre se confirma a mano.

## Clientes [módulo: base]

- **Maestros → Clientes**: búsqueda por razón social, fantasía, código, CUIT o localidad; filtros por condición de IVA, provincia y estado.
- Ficha: datos fiscales, mails para facturas y para listados, vendedor, condición y forma de pago, lista de precios, descuento, límite de crédito. El alta empieza por el CUIT y se completa con ARCA
  («Traer datos de ARCA» actualiza uno existente). El código es automático. **Baja = desactivar** (no se borra).
- Botón **Cuenta corriente** en la ficha.

## Artículos y precios [módulo: base]

- **Maestros → Artículos**: código, descripción, códigos de barras (EAN-13, DUN-14), SKU, unidades por bulto, rubro y subrubro, alícuota de IVA, moneda, costo, precios de lista 1, 2, 3 y oferta,
  si controla stock, foto (con zoom). Baja = estado «Baja».
- **Precios por margen**: margen % sobre el costo por lista, en tres niveles (artículo → rubro → general en Tablas → Parámetros → Precios). «Precio automático» en la ficha recalcula los precios
  cuando cambia el costo. Parámetros: si los precios incluyen IVA y el redondeo hacia arriba.
- **Maestros → Actualización de precios** (aumentos por inflación): filtros desde/hasta por código, proveedor, rubro y subrubro; qué cambia (una lista, todas, el costo, o todo);
  cómo (coeficiente 1,10 = 10 %, porcentaje o monto fijo). **Vista previa** antes de confirmar y **Deshacer** la última actualización.
- **Lista de precios del proveedor** (Maestros): se sube el Excel, PDF o fotos de la lista del proveedor, se emparejan los renglones con los artículos y se actualizan los costos (se puede deshacer). [módulo: lista_proveedor]
- Los cambios de costo y precio quedan en el historial de la ficha.

## Cuenta corriente y recibos [módulo: cuenta_corriente]

- **Cuenta corriente**: deuda de clientes; cuenta de un cliente con saldo, comprobantes pendientes (vencidos en rojo) y movimientos con saldo acumulado.
- **Nuevo recibo**: elegir el cliente, tildar lo que se cancela (total o una parte), importe a cuenta, descuento por pronto pago, retenciones y medios de pago (efectivo con vuelto, tarjeta,
  cheques con número, banco y fecha). Los medios tienen que sumar lo cobrado. Se imprime y se puede anular.
- **Imputación manual**: aplicar notas de crédito, anticipos y ajustes contra la deuda.
- **Ajuste de cuenta corriente**: ajuste de débito o de crédito con motivo obligatorio.
- **Cheques en cartera**: filtros, estados (en cartera, depositado, entregado, rechazado).

## Créditos personales en cuotas [módulo: creditos]

- Menú **Créditos**: créditos otorgados, simulador de cuotas, límites de crédito, planes de cuotas y configuración.
- Para vender en cuotas: en «Cómo se paga» de la factura o presupuesto, **«Crédito personal en cuotas»**: plan, anticipo, primer vencimiento y garante. Muestra cuota, total, intereses, TNA, TEA y CFT.
  La deuda pasa a cuotas en la cuenta corriente y **cada cuota se cobra con el recibo de siempre**. Contrato y libreta de pagos para imprimir desde la ficha del crédito.

## Caja [módulo: caja]

- **Caja → Mi caja**: abrir el turno con el fondo inicial, ver lo que entra, **ingresar o sacar dinero** (con motivo; tiene tope por movimiento en Parámetros) y **cerrar con arqueo** (se cuenta el efectivo;
  con diferencia pide observación). Lo cobrado antes de abrir el turno se suma al abrirlo (o con «Sumar a mi turno»). Nada se edita ni se borra: se anula con contra-asiento.
- **Turnos y arqueos**: historial. **Auditoría de caja**: todos los movimientos y acciones, con aviso si el registro fue alterado.
- **Listados → Caja diaria**: lo cobrado por forma de pago, lo vendido, el efectivo que tiene que haber y los movimientos. Botón «Imprimir reporte detallado» (A4: a dónde fue cada peso).

## Conciliar el banco [módulo: conciliacion_banco]

- **Caja → Conciliar el banco**: se cargan las cuentas bancarias, se sube el extracto (Excel, CSV o TXT sin IA; PDF con IA) y cada renglón viene con su propuesta: «Coincide», gasto del banco,
  «Sin recibo» (transferencia de un cliente: «Hacer el recibo») o «Sin coincidencias». «Confirmar las propuestas seguras» de una vez, «Elegir», «Es otra cosa…», «Deshacer».

## Listados [módulo: listados]

- **Ventas diarias**: presupuestos y facturas del día (o período), contado y cuenta corriente.
- **Subdiario IVA ventas**: por comprobante y alícuota; se filtra por fechas, cliente (buscador con lupa), punto de venta y tipo; «Imprimir para el libro» (PDF con transporte entre hojas y número de hoja inicial).
- **Libro IVA Digital (ventas)**: se elige el mes y baja los dos archivos para el Portal IVA de ARCA, con los controles de lo que ARCA va a rechazar.
- **Estadística de ventas**: agrupar por artículo, rubro, cliente, vendedor, sucursal o mes; ranking y detalle. **Rentabilidad** y **Costos y márgenes** solo con permiso de costos.

## Stock [módulo: stock]

- El control de stock se enciende en Sistema → Configuración (stock.controlar). Facturar descuenta del depósito principal y la nota de crédito repone. Se puede vender sin stock con autorización
  (o con el permiso para vender sin stock); queda en Stock → Ventas sin stock.
- **Saldos de stock**, **Movimientos** (con saldo corrido), **Existencias por depósito** (a una fecha, valorizado), **Ingreso, egreso o ajuste** (en unidades o bultos; el ajuste deja el stock en lo contado;
  el ingreso puede cambiar el costo), **Transferencia entre depósitos**, **Depósitos**.
- Mientras alguien carga un producto en una venta queda reservado 15 minutos para los otros puestos.
- **Cargar stock desde una imagen** (foto o PDF de un remito, factura o conteo, leído con IA). [módulo: stock_imagen]

## Compras y gastos [módulo: compras]

- **Tablero de compras**, **Nueva compra o gasto** (proveedor con buscador y alta; factura, notas, ticket o gasto sin comprobante; IVA por alícuota, percepciones, centro de costos;
  se paga de la caja, con otro medio o queda en cuenta corriente), **Compras cargadas**, **A pagar y vencimientos**, **Proveedores**, **Centros de costos y conceptos**, **Subdiario IVA compras**.
- **Gasto rápido** (sueldos, alquiler, luz…): «¿Qué pagaste?», «¿Cuánto?», «¿Cuándo?» y «¿De dónde salió la plata?»; sin proveedor; recuerda lo de la última vez y los gastos que se repiten cada mes.
- **Órdenes de pago** y **Cuenta corriente de proveedores**: pagar facturas con efectivo de la caja, transferencia, cheques de la cartera, cheque propio o retenciones. [módulo: compras_pagos]
- **Análisis de gastos** y **Resultado del mes** (ventas menos compras). [módulo: compras_analisis] **Presupuesto contra real** por centro. [módulo: compras_presupuesto]
- **Cargar desde el QR** de la factura del proveedor (cámara del celular o pegar el enlace). [módulo: compras_qr]
- **Mis Comprobantes de ARCA** (controla lo cargado contra lo que informa ARCA) y **Libro IVA Digital de compras**. [módulo: compras_arca]
- **Subir facturas de compra**: fotos o PDF a una bandeja; con IA se leen solas y «Cargar» abre la compra completa. [módulo: compras_subir]

## Facturación masiva [módulo: facturacion_masiva]

- **Facturación masiva**: se sube un Excel/CSV (una fila por factura, «Referencia» agrupa renglones) y quedan **pre-facturas** para revisar, modificar o eliminar; «Aprobar y facturar las elegidas» las emite de a una.
- **Facturar pegando una lista**: se pega la lista de clientes e importes copiada del Excel, el sistema reconoce cada cliente y arma las pre-facturas. [módulo: masiva_lista]
- **Facturar desde una foto**: la IA lee una foto de la lista de lo que hay que facturar. [módulo: masiva_foto]

## Tablas [módulo: base]

- Sucursales (puntos de venta y numeradores, factura electrónica tildada para pedir CAE), Rubros, Subrubros, Provincias, **Parámetros** (datos de la empresa: razón social, CUIT, IVA,
  ingresos brutos, inicio de actividades; además impresión, precios y márgenes, kiosco, ticket de cambio, tope de caja), Bancos, Retenciones, Cotizaciones del dólar, Vendedores,
  Alícuotas de IVA, Condiciones de pago, Transportes y **Formas de pago** (cada una con «Acepta vuelto»). Un código en uso no se borra.

## Sistema [módulo: base]

- **Usuarios**: alta, rol, activar/desactivar, contraseña temporal. **Roles**: se arman tildando las opciones del menú y los permisos (vienen Administrador, Operador y Master de O&S).
- **Configuración**: opciones generales (control de stock, presupuestos sin IVA, etc.), **Apariencia** (skin, nombre, color, logo, menú lateral u horizontal) y **Logo de los comprobantes**.
- **Importar datos** (Excel, CSV, TXT): clientes, artículos y precios, stock, comprobantes históricos. Pasos: subir → elegir columnas → Probar (no graba) → Importar. Planilla modelo para bajar.
- **ARCA**: estado y «Probar conexión» de la factura electrónica.
- **IA**: saldo de lecturas de IA de la empresa y los últimos usos. [módulo: ia]
- **Agente de sincronización**: para las empresas que siguen usando el sistema de escritorio a la par. [módulo: agente]

## Portal de clientes [módulo: portal]

- Los clientes de la empresa entran a la dirección del sistema + `/portal`, escriben su mail (tiene que estar en su ficha) y reciben un link para ver su saldo y bajar sus facturas en PDF.
  Se activa en Sistema → Configuración (portal.activo) y necesita el mail de salida configurado.

## IA incluida [módulo: ia]

- Las funciones con IA (leer fotos y PDF, este asistente, proponer de quién es una transferencia) gastan **lecturas**: 1 por foto o página de PDF; cada pregunta a este asistente es 1 lectura.
  La empresa tiene un cupo mensual y puede comprar paquetes extra: se piden a O&S por un ticket de soporte. El saldo se ve en Sistema → IA.

## Glosario

- **ARCA**: la ex AFIP. **CAE**: código de autorización que da ARCA a cada factura electrónica. **Punto de venta**: número de sucursal para ARCA (Tablas → Sucursales).
- **Responsable Inscripto (RI)**, **Monotributista (MT)**, **Exento (EX)**, **Consumidor final (CF)**: condiciones frente al IVA que deciden la letra.
- **Nota de crédito (NC)**: anula o descuenta una factura. **Nota de débito (ND)**: suma un cargo. **Presupuesto (PR)**: venta no fiscal, letra X.
- **Cuenta corriente**: lo que el cliente compra «a cuenta» y paga después con un recibo. **Imputar**: aplicar un pago o crédito a una factura.
- **Turno de caja**: el período entre abrir y cerrar la caja de un cajero. **Arqueo**: contar el efectivo al cerrar.
- **Lectura de IA**: la unidad con que se mide el uso de la IA incluida.
