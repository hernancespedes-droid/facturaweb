# FacturaWeb — guía de desarrollo (para Claude)

Contexto, decisiones y estado del proyecto: skill `facturaweb-proyecto` (copia en `.claude/skills/facturaweb-proyecto/SKILL.md`)
y `docs/analisis-migracion.md`. Esto es solo lo técnico del repositorio.

> **No modificar ningún `.sh` de `bin/`** (`package.sh`, `test.sh`, `setup-dev.sh`, `dev-server.sh`, `env.sh`, `pruebas.sh`, `empaquetar.sh`) **ni agregar uno nuevo.**
> El hosting (Ferozo, sin SSH) les cambia los permisos y GIT se niega a sincronizar si una versión nueva los toca («local changes would be overwritten»).
> Pasó con 0.11.1 y otra vez el 21/11/2026 (sumar tres renglones a `pruebas.sh` dejó el servidor trabado en 0.32; arreglado en 0.44.1).
> `tests/ScriptsCongeladosTest.php` lo controla con el hash de cada uno. Un recorrido de navegador nuevo se suma en la lista de `e2e/extras.js`
> (lo llama `e2e/cuenta-corriente.js` al final); cualquier otra herramienta va en PHP o node, en un archivo nuevo.

## Al empezar una sesión

1. `bash bin/setup-dev.sh`: instala MySQL 8 si falta, crea `facturaweb_dev` y `facturaweb_test` (usuario `facturaweb` / `facturaweb_dev`) y migra. Idempotente.
   Si MySQL no está corriendo (el contenedor se reinició), el mismo script lo levanta.
2. `bash bin/pruebas.sh` tiene que pasar **antes** de tocar nada (`--unit` solo PHP). El recorrido de navegador usa el Playwright preinstalado.
3. `bin/dev-server.sh` → http://127.0.0.1:8080. Usuario: `php bin/crear-master.php`.
4. Datos reales de OYS para probar la migración: en Drive (`datos_facturador_web….rar`), **nunca al repo** (`.gitignore` bloquea `*.dbf`).
   Se descomprimen con `unrar` en el scratchpad y se cargan con `php bin/migrar-dbf.php <carpeta> --reemplazar`.

## Base técnica

Núcleo copiado de `hernancespedes-droid/oesteparts` (App, Core, Http, Auth, Usuarios, Roles, Sistema, layout, corredor de pruebas)
y adaptado a **una instalación por cliente**: sin tabla `empresas`, cada usuario tiene un rol (`usuarios.rol_id`).
Sin Composer (Packagist bloqueado): autoloader propio, pruebas propias (`tests/run.php`), nada de librerías de terceros.

- **PHP 8.2 como piso**: nada exclusivo de 8.3/8.4. **MySQL 8**, InnoDB, `utf8mb4_unicode_ci` en cada tabla
  (códigos O&S con `utf8mb4_bin`: en el VFP conviven 'SE' y 'SÑ').
- **Esquema O&S**: tablas y columnas con los nombres largos de `datos.dbc` del VFP (`clientes.razon_social`, `sucursales.ultima_factura_a`…),
  para que la migración y `lib/afip_fe` (adaptador `OysSubdiario`) trabajen casi 1 a 1. Lo que agrega la web se documenta en la migración.
- `parametros` = datos de la empresa (tabla O&S, fila id=1). La configuración del sistema web es la tabla `configuracion`.

## Facturación (etapas 2 y 3)

- `Modules/Comprobantes`: `Calculadora` (lógica pura, las reglas de importes), `Tipos` (letra, códigos ARCA, numeradores), `ComprobantesService`
  (`armar()` valida y calcula; `emitir()` numera con `FOR UPDATE` en `sucursales` y graba todo en una transacción; clave de operación contra el doble envío),
  `ComprobanteImpreso` (datos para imprimir) + `ComprobantePdf` y `Core\Pdf` (PDF sin librerías) + `Core\Mailer` (SMTP sin librerías).
- **El número interno no es único en los datos del VFP**: la clave es tipo + letra + sucursal + número + **fecha** y las tablas hijas (`iva`, `estadistica`,
  `caja`, `ctact`) apuntan con `subdiario_id`. Mostrar siempre `numero_visible()` (el de ARCA si tiene CAE). Ver `docs/migracion-dbf.md`.
- Convención de renglones: `precio` y `total_item` son lo que se ve (A neto; B y C con IVA); `precio_siniva` y `total_siniva` netos y con el descuento. El
  IVA oficial está en `iva`, no se recalcula desde los renglones.
- **ARCA (etapa 3)**: `Modules/Arca/Arca` es el único que toca `lib/afip_fe`; modo en `config/local.php` (`afip.modo` interno|simulado|homologacion|produccion).
  `ComprobantesService::emitirConArca` registra en `afip_operaciones` antes de pedir el CAE y `recuperar()` graba lo aprobado y no guardado. `ArcaSimulador`
  contesta WSAA/WSFEv1 sin internet (CAE `99…`, rechaza totales ,13). Lo no fiscal queda `es_prueba = 1`. Las decisiones de Claude llevan `DECISIÓN D-xx` y
  están en `docs/decisiones-pendientes.md`: al decidir algo de negocio sin consultar, marcarla así y sumarla ahí.
- Los campos de importe usan `data-decimales` (la máscara de `app.js` pone puntos de miles: `Valida::decimal` y `comprobante.js` los leen igual).

## Asistente de IA flotante (0.87.0)

Burbuja «¿Cómo se hace?» en `views/layout.php` (`views/asistente/_burbuja.php` + `public/assets/asistente.js`, módulo `asistente` prendido por omisión, D-228…D-230): con `Ia::disponible()` contesta por `POST /asistente/preguntar`
(`Asistente\Asistente`: reglas + manual `src/Modules/Asistente/conocimiento.md` como parte fija cacheada, `Ia::CORTE_CACHE`, y después el menú visible del usuario, los módulos que no tiene y la pantalla; uso `asistente`, 1 lectura,
`Ia::USOS` = modelo `modelo_asistente` y esfuerzo bajo; `enlaces()` deja solo enlaces a rutas del menú del usuario; tope 40/hora por sesión). Sin IA es invitación. **Una función nueva que el usuario ve → sumarla al manual.**
**La config de IA se lee con `Ia::cfg()`**: en la principal, `storage/ia.php` (Sistema → IA de los clientes → «Clave de Anthropic», `IaController::guardarClave`, «Probar y guardar») gana sobre `config/local.php`. La burbuja se corre arriba de las barras fijas al pie (`AL_PIE` en `asistente.js`): una barra fija nueva al pie → sumarla ahí. e2e: `e2e/asistente.js`.

## Look «En vivo» (0.91.0)

El skin principal (D-250; los otros dos, en «Skins»). Todo el estilo sale de `public/assets/app.css` (sección «En vivo» al final) y de sus variables; letra Schibsted Grotesk en `public/assets/fuentes/` (OFL). Reglas para una pantalla nueva:
- **La hoja** (`.hoja`, siempre papel blanco, también en oscuro) muestra el comprobante mientras se trabaja: `form.php` + `hoja()` de `comprobante.js` (en vivo), `revisar.php` (calculada) y `GET /comprobantes/{id}/hoja` → `views/comprobantes/_hoja.php` (listado). Dato nuevo que se imprima en la factura → sumarlo en las tres.
- **Dos mitades:** `.dos > .dos-izq + .dos-der` (en 1080 px o menos se apilan). La acción grande con su importe es `.btn-total`; una sola naranja por pantalla, el resto `btn-ghost`.
- El título dice algo: la frase de la factura (`data-ir` lleva al dato) y `Tablero::frase()` en el inicio.
- Nombre del campo arriba (`.field` con `<label>` o `<span>` primero). Sin recuadros adentro de recuadros: se separa con `--panel` / `--panel-2`, no con bordes. Esquinas `var(--r)`, sin degradés, mayúsculas sostenidas ni emojis.
- Colores siempre con variables: `--tinta` (menú, fija), `--brand` (naranja, o el del cliente), `--bg`, `--lado` (mitad derecha), `--ok`, `--warn`, `--danger`, `--g-1..5`. `--brand` como letra va mezclado (`--brand-2`), por contraste.
- **Menús:** al costado (por omisión: riel de 104 px con ícono y nombre, `menu_contraido=0` lo abre) y horizontal; en el celular ☰ y `.barra-movil` (`Menu::barraMovil`), que se esconde donde hay una barra fija propia (lista de `:has()` en `app.css`: sumar ahí una nueva). Probar una pantalla nueva con los dos.
- Listado de comprobantes: `comprobantes-lista.js` agrega los títulos de día (`tr.dia`, totales de `ComprobantesService::porDia`); en e2e contar `.lis-tabla tbody tr:not(.dia)`.

## Skins (0.92.0)

Tres y solo tres (pedido de Hernán, D-251): `original` (0.89.0), `talonario` (0.90.0) y `vivo`. `Configuracion\Skins` (`LISTA`, `actual()`, `permitidos()`, `clasico()`, `dato()`), clave `apariencia.skin`; límite del master en la sección `skins` del config del cliente.
Se carga **una** hoja completa (`assets/app.css` = En vivo, `assets/skins/original.css`, `assets/skins/talonario.css`) y después `assets/skins/comun.css`. Los clásicos usan `views/clasico/…` si existe (lo resuelve `Core\View`): `comprobantes/{form,_item,revisar,index}` y `home`. Reglas:
- **Estilo de un componente nuevo → `skins/comun.css`**, solo con variables que tengan los tres (lo controla `tests/SkinsTest.php`). `app.css` es solo de En vivo: lo que se ponga ahí no lo ven los otros dos.
- **Campo o botón nuevo en una pantalla que está en `views/clasico/` → también ahí** (misma prueba: los `name=` tienen que coincidir). El JS es uno solo: lo propio de En vivo va detrás de `conHoja` o de un `if` por si el elemento no está.
- Probar una pantalla nueva en los tres (`<html data-skin>`). Muestras del selector: `skins/<clave>.webp` (640×400). e2e: `e2e/skins.js`.

## Mails a clientes (0.89.0)

Maestros → Mails a clientes (`/mails-clientes`, `clientes.mails`, módulo `mails_clientes` apagado por omisión, D-243…D-248): `MailsClientes/Destinatarios` (todos los activos o los que tienen FC vigente en el período, `emailfc` → `emaillis`, sin `mails_bajas`),
`ArmadorMail` (HTML con la imagen por `cid:` + texto; `{cliente}`), `EnviosService` (`guardar`, `lanzar` = una fila por dirección en `envios_mail_destinos`, `procesar` = manda de a 5 con `GET_LOCK` y tope `mails_clientes.por_hora`).
Lo empuja `mails-clientes-envio.js` desde el layout en cualquier pantalla de quien tiene el permiso (o `bin/mails-clientes.php` por cron). Baja sin sesión: `GET /mails/baja/{token}` pregunta, `POST /api/v1/mails/baja/{token}` la hace.
**Mail con diseño o imagen adentro → `Mailer::enviar(..., extra: ['html' => …, 'inline' => [cid => …]])`**; `Mailer::$falla` dice en qué paso falló. La imagen va siempre como JPG (`Articulos\Foto::comoJpeg`: Outlook no muestra WEBP).
**Un pedido web largo llama antes a `Session::cerrar()`** (si no, al terminar pisa lo que otra pantalla guardó en la sesión). e2e: `e2e/mails-clientes.js`.

## Gasto rápido (0.83.0)

Compras → Gasto rápido (`/compras/gasto`, `compras.cargar`, D-214…D-217): `Compras/GastoRapidoService` arma la entrada de `ComprasService::armar` con `gasto_rapido = 1` (tipo GS, **proveedor optativo**: `compras.proveedor_id` NULL + `a_quien`),
centro del concepto (`conceptos_gasto.centro_id`), origen E caja / T banco / M Mercado Pago / O otro (`compras_pagos.medio`), `gastos_fijos` sugeridos por mes (`pendientes`). **Toda consulta nueva de `compras` con proveedor usa
`LEFT JOIN proveedores` y `ComprasService::SQL_NOMBRE`** (salvo las fiscales, que excluyen GS). Sugerencias en `public/assets/gasto-rapido.js` (reglas + `recordados()`, no IA). **Todo lo que use IA se activa solo con
lecturas de IA contratadas (`Ia::disponible()`); si no, se muestra como invitación** (regla de Hernán). e2e: `e2e/gasto-rapido.js`.

## Cobros de Mercado Pago a deudores (0.85.0)

Cuenta corriente → «Cobros de Mercado Pago sin asignar» (`/mercadopago/asignar`, `mercadopago.asignar`, módulo `mp_asignar`, D-219…D-223): `MercadoPago\Asignador` (lógica pura: memoria de pagadores, CUIT/DNI, nombre,
montos exactos y combinaciones → confianza A/M/B), `AsignarService` (`bandeja` = `mp_ingresos` aprobados sin `mp_asignaciones` A/I y que no son `mp_cobros`; `confirmar` emite el recibo con `cobroMercadoPago` y forma MP,
aprende en `mp_pagadores`; `deshacer` anula el recibo; `asignarSolas` con `mercadopago.asignar_solo`). Simulador de transferencias `/mercadopago/asignar/simulador` (solo simulado) y la demo con `MercadoPago\DemoCobros` (botones «Preparar/Limpiar la demo» en «Para mostrarlo», `POST /mercadopago/asignar/demo`, solo simulado y Administrador o Master, D-227; por consola `bin/demo-cobros-mp.php`)
(guion en `docs/demo-cobros-mercadopago.md`). **Sonido de avisos:** `mp-ingresos.js` usa un solo `AudioContext` que se habilita con el primer toque (`MpIngresos.probar`, `.sonados`, `.intervalo`);
una pantalla que espera plata no debe recargarse (las acciones de la bandeja van por fetch). e2e: `e2e/mp-asignar.js`.
**IA (0.86.0, D-224…D-226):** `MercadoPago\AsignadorIa` (`contexto` < 20.000 caracteres = 1 lectura, `preguntar` con uso `mp_asignar`, `normalizar` controla contra la deuda, `simulada`) y
`AsignarService::preguntarIa`/`preguntarIaTodas` (guarda en `mp_ia_propuestas`; `bandeja()` trae `ia`). Solo con `Ia::disponible()`; si no, `data-mp-ia-invitacion`. Lo de la IA nunca se asigna solo
(se confirma con `confianza = 'I'`). El e2e levanta un segundo servidor con `IA_MODO=simulado` (puerto 8098).

## Nombres del menú (0.88.0)

Sistema → Nombres del menú (`/sistema/menu-nombres`, solo Master en la principal, D-242): `Sistema/NombresMenu` graba «para todos» en `storage/instancias/_menu.php` (las dos carpetas) y lo de un cliente en `menu_nombres` de su config
(`InstanciasService::guardarNombresMenu`). `Core\Menu::opciones()` ya trae el texto cambiado (`originales()` el de siempre) y `Menu::nombreGrupo($grupo)` el del grupo: **todo lo que muestre el nombre de un grupo del menú usa
`nombreGrupo`** (la clave del grupo no cambia). e2e: `e2e/menu-nombres.js`.

## Ítems del comprobante: renglón de carga + grilla (0.82.0)

`views/comprobantes/form.php`: renglón de carga `[data-carga]` (campos `carga[…]`, no viajan) y grilla `[data-items]` con una fila por ítem (`views/comprobantes/_item.php`, también la plantilla de JS):
hidden `items[n][articulo|descripcion|texto|alicuota]` + inputs `items[n][cantidad|precio]`. `comprobante.js` (`agregarItem`): Enter suma y vuelve al buscador, ✎ (`data-editar`) devuelve al renglón de carga, «Revisar» suma lo pendiente (D-212).
En e2e: completar `[data-carga]` y `press('Enter')` en el precio (o enviar, que lo suma solo); `[data-renglon]` son las filas de la grilla.

## Copiar comprobante (0.78.0)

Ficha de FC/ND/PR → «Copiar comprobante» (`GET /comprobantes/{id}/copiar`, `comprobantes.emitir`, D-192): `ComprobantesService::entradaParaCopiar` arma la entrada del formulario (mismo tipo, precios del original convertidos si cambió la letra A↔B, sin fecha ni pago ni renglón de financiación; `copia_de` muestra el aviso). Tipos en `ComprobantesService::COPIABLES`. e2e: `e2e/copiar-comprobante.js`.

## Compartir listados (0.79.0)

Junto a todo «Excel» (`a[href*="excel=grilla"]` de `grilla.js` y los `excel=1` propios) `public/assets/compartir-listado.js` pone «Compartir» (D-193): WhatsApp (enlace), mail (adjunto) y copiar enlace; en grillas Excel o PDF
(`?excel=grilla&formato=pdf` → `Core\GrillaPdf`, sobre `GrillaExcel::tabla`). `Compartir/CompartirService` vuelve a pedir la descarga **adentro** con la sesión del usuario (`ruta()` solo acepta `excel=` o `…/pdf`), `porMail`, `enlace`
(tabla `compartidos`, hash del token, `DIAS` = 7) y `/compartido/{token}` sin sesión. Un listado con Excel propio nuevo ya queda compartible si su enlace lleva `excel=1` (PDF: `data-compartir-pdf="<url …/pdf>"` o el de su grilla, `data-compartir-tabla=N`; 0.79.1); `data-sin-compartir` lo excluye. «Compartir el archivo…» solo con pantalla táctil. e2e: `e2e/compartir.js`.

## Conciliar el banco (0.81.0)

Módulo `conciliacion_banco` (Caja → Conciliar el banco, `/conciliacion`, permisos `conciliacion.ver|conciliar`, D-200…D-206). `Conciliacion/LectorExtracto` (Excel/CSV/TXT en el código con `Importacion\Lector`: `reconocer` títulos o el modelo
guardado en `bancos_cuentas.modelo`; PDF con `Core\Ia` uso «conciliacion»; `normalizar` ordena y controla el saldo), `Emparejador` (lógica pura: `categoria` de gastos del banco, `cuit`, `clave` sin números,
`puntaje`/`asignar`), `ConciliacionService` (cuentas, `grabarExtracto` con huella por cuenta, `delSistema` = caja con las formas de la cuenta + cheques depositados + `ordenes_pago_medios` T/P + `compras_pagos` T,
`propuestas`, `conciliar` en `conciliaciones_vinculos` con clave única por movimiento del sistema, `marcar`, `deshacer`, `confirmarSeguras`, `resumen`). **Un origen nuevo de plata que pase por el banco → sumarlo en `delSistema`.** e2e: `e2e/conciliacion.js`.
## IA incluida y lista de precios del proveedor (0.80.0)

**IA incluida (D-194…D-196):** los clientes nunca tienen la clave de Anthropic. Con el módulo `ia` prendido, `Core\Ia::preguntar($instr, $contenido, $maxTokens, $transporte, $uso)` va al master por
`/api/v1/ia/preguntar` (clave de soporte, `Ia\IaApi`); el master reserva lecturas (`Ia\MedidorIa`: `ia_saldos` cupo mensual + extra, `ia_consumos` tokens y US$, `ia_paquetes`), llama con su clave
(`Ia::llamar`) y, si falla, devuelve. Sin saldo: `Core\IaSinCredito` (atraparla antes que RuntimeException). Lectura = `Ia::lecturas()` (1 por foto o página de PDF, texto 1 cada 20.000 caracteres).
**Toda función nueva con IA pasa un `$uso` propio.** Panel del master y saldo del cliente: Sistema → IA (`/sistema/ia`). Pruebas: `tests/IaCreditosTest.php` (`Ia::$transporteMaster`).
**Lista de precios del proveedor (D-197…D-199):** módulo `lista_proveedor`, `/articulos/lista-proveedor` (`articulos.precios`): `LectorListaPrecios` (Excel con títulos sin IA; PDF/fotos con IA), `ListaProveedor`
(`armar` empareja con `listas_proveedor_alias` + `CoincidenciasArticulos`, `vistaPrevia`, `aplicar` con `Precios::aplicar` origen LISTA y fila en `precios_actualizaciones`: se deshace en «Actualización de precios»).
La grilla manda lo elegido como JSON en `seleccion` (tope de campos del hosting). e2e: `e2e/lista-proveedor.js`.

## Fecha de la factura (0.63.0)

FC/NC/ND llevan `fecha` (no los internos, siempre hoy): `ComprobantesService::problemaFecha` (5 días productos, 10 servicios) y `fechaUltimoComprobante` (orden por tipo + letra + PV + entorno), nota no anterior a lo que corrige; va a ARCA como `CbteFch`. La caja usa la fecha del cobro (D-149, D-150).

## Facturación masiva (0.66.0)

`Modules/FacturacionMasiva` (`/facturacion-masiva`, permiso `comprobantes.masiva` + `comprobantes.emitir`, módulo `facturacion_masiva` apagado por omisión, D-154): `Planilla` lee el Excel/CSV
(`Importacion\Lector`; columnas por título, «Referencia» agrupa renglones, precio final con IVA, D-155) y arma la entrada de `ComprobantesService::armar()`; `PreFacturasService` la guarda en
`prefacturas.datos` (JSON, sin tocar nada), `guardar` (modificar con `views/comprobantes/form.php` + `$prefactura`), `eliminar` y `procesar` (una por vez: armar + emitir con `prefacturas.operacion`,
D-156…D-158). La pantalla factura de a una por JSON (`public/assets/facturacion-masiva.js`). Mail: `ImpresionController::enviarPorMail`. e2e: `e2e/facturacion-masiva.js`.
**Pegar lista de clientes (0.68.0):** `/facturacion-masiva/pegar` → `/facturacion-masiva/lista` (grilla de revisión, lista en sesión `masiva_lista`): `Preparacion` (lee lo pegado/subido, `adivinar` columnas,
`filas`, `confirmar` arma una hoja para `Planilla` → `cargarPlanilla`; preferencias en `configuracion` `interno.masiva_preparar`) y `Coincidencias` (cliente por nombre: alias `prefacturas_alias` →
igual sin SA/SRL → parecido por palabras, D-161, D-162). Vista `views/masiva/lista.php` + `public/assets/masiva-lista.js` (buscador de clientes por fila con `cliente-picker.js`). e2e: `e2e/masiva-lista.js`.

**Desde una foto (0.70.0, D-165):** `/facturacion-masiva/foto` → `LectorFoto` (API de Claude, config `ia.modo` apagado|simulado|produccion + `ia.clave`, `LectorFoto::$transporte` para pruebas) devuelve filas `[cliente, concepto, importe]`
+ notas + si es neto, y se guardan en la misma lista de sesión con `columnas`/`notas`/`precio`. La grilla suma la columna **Concepto** (`Preparacion::filas(..., $colConcepto)`; en `confirmar` el concepto de la fila
va como descripción del renglón). `public/assets/masiva-foto.js` achica la foto en el navegador. e2e: `e2e/masiva-foto.js` (IA simulada).

## Módulos que se venden aparte (0.71.0)

`Core\Modulos::LISTA` con `grupo` (cómo se agrupan en Instalaciones, `views/instancias/_modulos.php`), `requiere` (parte que necesita otro módulo) y `hereda` (sin dato en la config del cliente vale lo del otro:
así un cliente viejo no pierde lo que ya tenía). Una ruta o una opción de menú puede estar en varios módulos: se entra si alguno está prendido (gana el prefijo más largo).
Facturación masiva = `facturacion_masiva` (planilla) + `masiva_lista` (pegar) + `masiva_foto` (`/facturacion-masiva/foto`, página propia), D-166; compras = `compras` + `compras_pagos`, `compras_analisis`,
`compras_presupuesto`, `compras_qr`, `compras_arca`, D-167. **Parte nueva para vender aparte (subir facturas de compra, stock desde una imagen…): entrada nueva en `LISTA` con su grupo, y los enlaces
que llevan a ella con `Modulos::activo()`.**

## Subir facturas de compra (0.74.0)

Módulo `compras_subir` (requiere `compras`, no hereda), permiso `compras.subir` (subir y ver la bandeja; cargar/descartar con `compras.cargar`), D-172…D-174. `/compras/subidas`: `SubidasService` (tabla `compras_subidas`:
archivo en la base, hash, estado P/L/E/C/D, `lectura` JSON; `subir`, `leer`, `datosCompra` → datos del formulario de compra con `subida_id`, `comoAdjunto`, `marcarCargada`, `descartar`/`restaurar`) y
`LectorFactura` (foto o PDF → lectura normalizada con renglones; simulado = `LectorFactura::ejemplo()`). `ComprasController::grabar` con `subida_id` suma el archivo como adjunto y cierra la subida.
**La API de Claude va siempre por `Core\Ia`** (`modo`, `preguntar`, `json`, `$transporte`; `LectorFoto` y `LectorFactura` la usan). `public/assets/compras-subidas.js` achica fotos y lee de a una. e2e: `e2e/compras-subidas.js`.

## Créditos personales en cuotas (0.75.0)

Módulo `creditos` (grupo propio, apagado por omisión; permisos `creditos.ver|otorgar|exceder|cuota_manual|configurar`; D-175…D-184, propuesta en `docs/propuestas/creditos-personales.md`, entregas B y C pendientes).
`Creditos/CreditoCalculo` (lógica pura: métodos coeficiente|directo|frances|manual, vencimientos, reparto francés/lineal, redondeo, TNA/TEA sin IVA y CFT con IVA), `CreditosConfig` (claves `creditos.*` de `configuracion`,
fuera de la lista general), `CreditosService` (planes, `limite`/`excesos`, `situacion` del garante, `preparar`, `finalizar`, `grabar`, `listar`, `ver`; en `ver()` «cuotas» es el detalle y la cantidad va en `cantidad`).
Se otorga con `forma_pago` 3 en «Cómo se paga» (`views/creditos/_en_pago.php` + `public/assets/creditos-pago.js`, campos `cuotas[...]`, vista previa de `/creditos/simular`): `ComprobantesService::armar` suma el renglón
de financiación y recalcula; `grabar` deja la deuda en `ctact` y la pasa a cuotas en la misma transacción: fila **CP** (`tico` 11) imputada contra el comprobante y una **CU** por cuota (`tico` 6, `ctact.credito_id`/`cuota`,
`creditos_cuotas.ctact_id`). Las cuotas se cobran con el recibo de siempre (son débitos < 7). El límite se vuelve a controlar con el cliente bloqueado (`CreditoExcedido`) salvo con CAE ya dado. e2e: `e2e/creditos.js` (fixture `tests/fixtures/e2e_creditos.php`).

## Cargar stock desde una imagen (0.76.0)

Módulo `stock_imagen` (requiere `stock`, no hereda, grupo Stock; sin la sección `ia` no aparece en el menú), permiso `stock.mover` (costo con `articulos.precios`), D-185…D-188. `/stock/desde-imagen`:
`LectorStock` (hasta 5 fotos/PDF de un mismo documento → renglones código/barras/descripción/cantidad/bultos/costo; simulado = `LectorStock::ejemplo()`), `CoincidenciasArticulos` (alias `stock_imagen_alias`
→ código/EAN/DUN/SKU → parecido por palabras con `FacturacionMasiva\Coincidencias::puntaje`), `StockImagenService` (`armar` = lote en sesión `stock_imagen`; `grabar` en una transacción: INGRESO suma y
cambia el costo con `Precios::aplicar`, CONTEO deja el saldo en lo contado; origen `IMAGEN`, un `grupo`, registro en `stock_cargas_imagen`; `lecturaDeSubida` arma el lote desde `compras_subidas.lectura`
→ botón «Al stock» de la bandeja de subidas). Vistas `views/stock/imagen*.php`, `public/assets/stock-imagen.js`. e2e: `e2e/stock-imagen.js`.

## Descargar el agente (0.69.0)

Sistema → Agente → «Descargar el agente» (`/agente/descargar`, `agente.administrar`, D-164): `Agente/PaqueteAgente::zip()` arma `FacturaWebAgente.zip` con los archivos de `agente-windows/` y `vfp-importador/`
(lista `ARCHIVOS`), `config.json` de la instalación (POST = clave nueva puesta), `probar.cmd`/`ejecutar.cmd` y `EMPEZAR.txt`. Archivo nuevo del agente que tenga que viajar → sumarlo a `ARCHIVOS`.

## Mail de salida (0.67.0)

`Core\Mailer::config()` usa `storage/mail.php` (lo graba Sistema → Mail de salida, `Sistema/MailSalida` + `MailController`, solo Master en la principal, D-159) antes que la sección `mail` de la config.
**Todo lo que lea el SMTP pasa por `Mailer::config()`**, nunca `Config::get('mail')`. Los clientes: mail en su config desde Instalaciones. e2e: `e2e/mail-salida.js`.

## Cuenta corriente y recibos (etapa 4)

- `Modules/CuentaCorriente/CuentaCorrienteService`: recibos (`armarRecibo` valida y calcula; `emitirRecibo` numera con `sucursales.ultimo_recibo` bloqueada, bloquea las filas de `ctact` y revalida el saldo adentro), `imputarManual`, `ajuste` (AD/AC), `anularRecibo`, cheques y deuda.
- `ctact.tico`: débitos < 7 (FC 1, ND 2, AD 3, PR 4, CM 5, CU 6 cuota de crédito personal), créditos ≥ 7 (RC 7, NC 8, AC 9, NX 10, CP 11 pase a cuotas). `ctact.saldo` es lo que falta cancelar; el recibo deja su anticipo como saldo propio. Cada cancelación es una fila de `imputaciones` (`ctact_db` / `ctact_cr`).
- Pantallas con cliente: `views/ctacte/_picker.php` + `public/assets/cliente-picker.js` (buscador + lupa, el usuario siempre elige).

## Presupuesto (0.16.0)

`PR` (Presupuesto) y `NX` (su contrapartida) son comprobantes **internos** (letra X, `Tipos::INTERNOS`): actúan como factura / nota de crédito (stock, caja, `ctact` tico 4 y 10)
pero **no van al subdiario de IVA, al Libro IVA Digital, al portal ni al VFP**: todo lo fiscal que lee `subdiario` tiene que filtrar con `Tipos::sqlSoloFiscales()` (o `tipo NOT IN ('PR','NX')`).
Un presupuesto genera **una sola** factura (`presupuesto_id` único) que va **solo al subdiario** (`solo_subdiario = 1`: sin caja, `ctact` ni stock). Ventas diarias: `Listados/VentasDiarias`. Detalle en el skill.

## Cambio de mercadería (0.20.0)

`CM` (Cambio, letra X) es otro comprobante **interno** (`Tipos::INTERNOS`, `Tipos::SQL_INTERNOS`): `Cambios/CambiosService` lo arma desde un presupuesto o una factura (ticket de cambio sin importes, `TicketCambioPdf`),
devuelve y saca stock y cobra solo la diferencia (`ctact.tico` 5). Se enciende en Parámetros (`parametros.ticket_cambio`) y se habilita por rol con `cambios.hacer`. Todo lo fiscal que lee `subdiario` sigue filtrando con `Tipos::sqlSoloFiscales()`.

## Modo Kiosco (0.22.0)

`Modules/Kiosco`: `/kiosco` (tarjetas + carrito en `public/assets/kiosco.js`) → `POST /kiosco/cobrar` arma un presupuesto (`datos.origen = 'kiosco'`) y reutiliza `ComprobantesController::pantallaRevisar` («Cómo se paga») → `POST /kiosco/emitir`, que solo acepta presupuestos del kiosco.
Se enciende en Parámetros (`parametros.kiosco`) y se da por rol con `kiosco.usar`.

## Reservas de stock y fotos (0.23.0)

`Stock/ReservasService`: reservas blandas por venta en curso (token `reserva`, 15 min, `reservas.js`), `disponible` en `BuscadorArticulos`; faltantes piden autorización (`stock.autorizar`, o supervisor con clave) en `armar` y se re-controlan con filas bloqueadas en `grabar` (`StockNoDisponible`); se registran en `stock_autorizaciones`. Fotos de artículos en `articulos_fotos` (`Articulos/Foto`, `/articulos/foto`), visor con zoom en `app.js`.

## Impresión A4 / ticket (0.24.0)

`parametros.impresion` (`a4`|`t80`|`t50`): `ImpresionController::imprimir` elige `views/comprobantes/imprimir.php` (A4) o `imprimir_ticket.php`; `?papel=` lo cambia. El PDF (`pdf()`, mail) sigue en A4; `ComprobanteTicketPdf` (con `?papel=t80|t50`) hace el PDF angosto. El vuelto se lee de `caja` (`ComprobanteImpreso::datos()['pagos']`).

## Vuelto interactivo (0.50.0)

`public/assets/vuelto.js` (`Vuelto.crear(campoRecibido, lugar)`) dibuja la calculadora de vuelto junto a «Recibido» de toda forma que acepta vuelto; la usan `pago.js` (`_pago.php`: factura, kiosco, cambio) y `recibo.js` (los recibos graban `p_recibido`/`p_vuelto`). Con plata de menos no se envía el formulario.
Después de cobrar, `Session::flash('vuelto', importe)` muestra el cartel grande del layout (`[data-vuelto-final]`, lo cierra `app.js`). D-134.
**Cobrar venta (0.55.0, D-137):** al contado «Emitir» abre la ventana `dialog[data-cobro]` de `_pago.php` (`pago.js`: medios `pagos[n][fpago|importe]` mezclados, resumen total/pagado/vuelto,
billetes con `vuelto.js`). El vuelto es informativo: `resolverPagos` acepta pagar de más (solo frena lo de menos) y deja en caja el total, descontando lo de más de cuenta corriente → efectivo → el resto.
En e2e, emitir al contado = clic en «Emitir» + `[data-confirmar-cobro]` (helper `emitir(page)` de `recorrido.js`).
**Importes (0.57.0, D-140):** la máscara de miles de `app.js` escucha `input` en captura (corre antes que cualquier manejador de pantalla) y `Vuelto.num` descarta todo punto (miles) y toma la coma como decimal. Un manejador nuevo de importes tiene que leer con `Vuelto.num` o `Valida::decimal`.

## Caja (0.25.0)

`Modules/Caja/CajaService`: turnos con arqueo (`caja_turnos`), ingresos/egresos manuales (`caja_movimientos`, tope `parametros.caja_tope`, se anulan con contra-asiento `anula_id`, nunca se editan) y `caja_auditoria` con hash encadenado (`verificar()`). Todo cobro nuevo en `caja` lleva `usuario_id`, `creado_en` y `turno_id` con `CajaService::contexto()` (hay que sumarlo en cualquier INSERT nuevo en `caja`). Permisos `caja.turno`, `caja.mover`, `caja.auditar`.
Lo cobrado sin turno abierto (`caja.turno_id` NULL) se suma al turno del cajero al abrirlo o con «Sumar a mi turno» (`CajaService::sinTurno`/`sumarSinTurno`, 0.61.0, D-147). La caja diaria suma el fondo de apertura de los turnos del período (D-148).

**Reporte de caja para imprimir (0.65.0, D-153):** `Listados/ReporteCaja::datos()` (sobre `CajaDiaria::resumen`, mismos números) + `views/listados/caja_imprimir.php` (hoja A4 suelta, `/listados/caja-diaria/imprimir`, botón en la caja diaria):
qué se vendió, cómo se cobró y a dónde fue cada peso (`ReporteCaja::DESTINO` por tipo de forma de pago), efectivo paso a paso con arqueos, salidas, proveedores, cuenta corriente, cheques, Mercado Pago y detalle. e2e: `e2e/reporte-caja.js`.

## Kiosco: orden, precio y venta sin stock (0.26.0)

`articulos.orden_kiosco` ordena las tarjetas (`BuscadorArticulos::listar(..., $kiosco = true)`). `KioscoService::fijarPrecios` impone el precio de lista a quien no tiene `kiosco.precio` (se aplica en `cobrar` y en `emitir`). `ReservasService::autorizaPorPermiso` salta la autorización de stock para roles con `kiosco.sin_stock` (solo PR del kiosco) o `stock.vender_sin_stock`; `ComprobantesService::armar` lo guarda en `stock_automatico` y `grabar` lo registra con `automatica = 1` (informe `Stock/VentasSinStock`).

## Mercado Pago (0.27.0)

`Modules/MercadoPago/MercadoPago` es el único que habla con la API (modos `mp.modo` apagado|simulado|produccion en `config/local.php`; `MercadoPago::$transporte` permite probar sin red). `MercadoPagoService`: «Cobrar con Mercado Pago» deja la venta en un cobro `pendiente` (tabla `mp_cobros`, sin claves) y **solo se emite al acreditarse el pago** (`confirmar` → `emitir`, idempotente con el token como clave de operación; `CajaService::$actor` pone al cajero cuando no hay sesión). La notificación va por `/api/v1/mercadopago/webhook` (sin sesión ni CSRF) con firma HMAC verificada y el pago se vuelve a consultar en Mercado Pago. `ComprobantesService::armar` acepta `$autorizoPrevio` (solo desde el código) para la autorización de stock ya resuelta.

**Recibo con Mercado Pago y solo con el botón (0.77.0, D-189):** el recibo tiene «Cobrar con Mercado Pago» (`POST /mercadopago/recibo`, `MercadoPagoService::iniciarRecibo`, `mp_cobros.origen = 'recibo'` + `recibo_id`):
se emite con `emitirRecibo` al acreditarse, rearmado con los saldos del momento. Con Mercado Pago encendido, la forma `MP` no se elige a mano: **toda lista nueva de formas de pago pasa por
`MercadoPago::formasElegibles()`** y el servidor la rechaza salvo con `$cobroMercadoPago = true` (lo pone solo `MercadoPagoService`). e2e: `e2e/mp-recibo.js`.
La ventana «Cobrar venta» de `_pago.php` trae el botón de Mercado Pago adentro si recibe `$mpUrl` (lo pone `revisar.php`; en el kiosco la ventana se abre sola, 0.77.1, D-190).
Acreditado, `urlFinal` lleva a `/comprobantes/{id}/imprimir?auto=1&desde=kiosco|venta` o `/recibos/{id}/imprimir?auto=1`: `views/comprobantes/_auto_imprimir.php` imprime solo y en `afterprint` vuelve (0.77.2, D-191).

## Ingresos de Mercado Pago (0.41.0)

`MercadoPago/IngresosService`: todo pago aprobado que entra a la cuenta (sea o no una venta de la web) va a `mp_ingresos` una sola vez (`mp_pago_id` único). Llega por la notificación (`notificacion` llama a `registrar`
antes de `confirmar`) y por `consultarSiToca()` (una por minuto, turno tomado con UPDATE condicionado sobre `interno.mp_ingresos_consulta`; la disparan `/mercadopago/ingresos/novedades` y `bin/mp-ingresos.php`).
Campanita y carteles: `views/layout.php` + `public/assets/mp-ingresos.js` (con `mercadopago.ingresos`); vistos por usuario en `mp_ingresos_vistos`. Mail opcional a `configuracion.mercadopago.ingresos_mails`.

## Cobro de la suscripción con Mercado Pago (0.72.0)

`Instancias/CobroSuscripcion` (solo en el master, Administrar → `#cobro-mp`, rutas `/instancias/cobro/*`): suscripción de Mercado Pago **sin plan y con pago pendiente**
(`MercadoPago::crearSuscripcion` → `POST /preapproval` `status: pending`, el cliente adhiere la tarjeta en el `init_point`; nunca datos de tarjeta acá). Tablas `mp_suscripciones` y `mp_suscripciones_cuotas` (base del master).
El webhook de siempre deriva `subscription_preapproval` → `sincronizar` y `subscription_authorized_payment` → `notificacionCuota` (consulta `/authorized_payments/{id}`). `registrarCuota` es idempotente
y mueve el estado con `InstanciasService::fijarSuscripcion` (cobrada → activa D-168; rechazada final → aviso D-169). Una viva por instalación (D-170). Simulado: `/instancias/cobro/simulador`.
Puesta en marcha: `docs/MERCADOPAGO-SUSCRIPCIONES.md`. e2e: `e2e/cobro-suscripcion.js`.

## Mercado Pago de cada cliente desde Administrar (0.73.0)

Administrar → `#mp-cliente` (mismo formulario y botón Guardar): `InstanciasService::mpDe` graba `mp` en el config del cliente (modo, `access_token`, `webhook_secret`, `user_id`, `pos_id`; conserva el resto,
p. ej. `expira_minutos`). Claves vacías = se conservan; nunca se muestran. Token nuevo → `MercadoPago::probarCredencial` (`GET /users/me`, sin guardar) y completa `user_id` si falta. Sin `mp_modo` en el POST
(formulario viejo) no toca nada. D-171. **Master:** Sistema → Mercado Pago (`Sistema/MercadoPagoController`, `/sistema/mercadopago`, menú `mp_master`, solo Master en la principal) graba con el mismo `mpDe`
en `storage/mercadopago.php` (`MercadoPago::archivo()`, `$archivo` para pruebas). **Todo lo que lea la config de Mercado Pago pasa por `MercadoPago::cfg()`**, nunca `Config::get('mp.…')`: en la principal
la pantalla gana sobre `local.php`; en un cliente solo cuenta su config. Pruebas: `tests/MpClienteTest.php` (las credenciales de prueba se arman en el código: el hook del plugin de Mercado Pago bloquea literales con forma de token).

## Alta de clientes desde el CUIT (0.37.0)

`Arca/Padron` consulta la constancia de inscripción (`ws_sr_constancia_inscripcion`, `getPersona_v2`, mismo certificado y `Arca::afip()->wsaa`) y la normaliza (condición de IVA → `clientes.iva`, D-70); guarda cada respuesta en `padron_consultas` (caché `afip.padron_dias`, 30). `ArcaSimulador::padron` contesta sin internet (ver los CUIT de ejemplo en su docblock; `Padron::$transporte` para pruebas).
`Clientes/AltaCliente`: `propuesta()` (CUIT → existentes + datos del formulario con la provincia de la tabla + letra) y `crear()` (alta rápida, solo `CAMPOS_RAPIDOS`). Rutas `GET /clientes/padron` y `POST /clientes/rapido` con `clientes.alta` o `clientes.editar`.
Pantalla con buscador de clientes que tenga que permitir el alta: `icono_nuevo_cliente()` junto a la lupa, `require views/clientes/_alta_rapida.php` y `AltaCliente.itemLista(q, elegir)` al final de la lista (ver `comprobante.js` y `kiosco.js`).

## Estadística, stock y costos (0.32.0)

`Listados/Estadistica` (agrupar por artículo, rubro, cliente, vendedor, mes…, ranking y detalle; `/listados/estadistica` y `/listados/rentabilidad`), `Listados/ListaCostos` (`/listados/costos`), `Stock/MovimientosStock` (trazabilidad con saldo corrido y resumen; `/stock/movimientos`) y `Stock/Existencias` (por depósito a una fecha; `/stock/existencias`).
**Todo INSERT nuevo en `estadistica` lleva `costo`** (unitario en pesos al emitir, `Listados\Costos::unitarios`, D-62). Costos, márgenes y valorizados solo con el permiso `listados.costos`. La estadística no cuenta la factura de un presupuesto (`solo_subdiario = 1`) y resta NC/NX (D-63).

## Precios con margen sobre el costo (0.49.0)

`Articulos/Precios`: margen % sobre el costo por lista (`margen_l1|l2|l3|oferta` en `articulos` → `rubros` → `parametros`, NULL = hereda; D-130), IVA si la empresa es RI y
`parametros.precios_con_iva` (D-131), redondeo hacia arriba `parametros.precio_redondeo` (D-132). `articulos.precio_automatico`: `ArticulosService::guardar` recalcula (D-133).
`Precios::aplicar` cambia costo/precios con la fila bloqueada y anota en `articulos_precios_historial` (usa la transacción de quien llama). **Todo cambio nuevo de `articulos.costo`
pasa por `Precios::aplicar` o `registrar`.** Para preguntar por los precios después de cambiar costos: `ArticulosController::preguntarPrecios($codigos, $motivo, $volver)` → `/articulos/precios?pendientes=1`.
Permiso `articulos.precios` (costo, márgenes, automático, `/articulos/precios`; el ingreso de stock con costo).

**Actualización por filtro (0.60.0, D-144…D-146):** `Articulos/ActualizacionMasiva` (+ `ActualizacionController`, `/articulos/actualizacion`, menú «Actualización de precios»; la de márgenes pasó a llamarse «Precios por margen»):
filtros desde/hasta, una lista / todas / costo / todas y costo, coeficiente / porcentaje / monto fijo; `simular` da la vista previa y una firma que `confirmar` revisa con las filas bloqueadas;
cada una en `precios_actualizaciones` + `articulos_precios_historial.actualizacion_id` (origen `AUMENTO`), `deshacer` la última vigente sin pisar lo que cambió después. Automáticos: con costo se recalculan; solo listas → pasan a manual o se excluyen.

## Tablero de inicio (0.40.0)

`Modules/Tablero`: `Tablero::datos()` arma todo lo del inicio según permisos y módulos (D-90; «venta» = lo vendido de la caja diaria, D-91; avisos, D-92) y `Graficos` dibuja los SVG en el servidor
(colores por variables CSS: `--g-marca` = color del cliente legible, `--g-comp` gris de comparación, `--g-1..5` paleta fija validada para «Cómo te pagaron»). `public/assets/tablero.js` pone la guía y el cartel
(`data-tip` con renglones separados por «|»). Otro módulo suma su tarjeta con `Tablero::EXTRAS` (modulo, permiso, vista), sin tocar `home.php`.

## Compras y centros de costos (0.43.0)

`Modules/Compras` (módulo `compras` de `Core\Modulos`, apagado por omisión; permisos `compras.ver`, `compras.cargar`, `compras.pagar`, `compras.centros`): `CentrosService` (centros de dos niveles con «General»
que no se desactiva, D-110; presupuesto mensual `centros_presupuesto`; conceptos de gasto; plantillas de reparto), `ProveedoresService` (tabla `proveedores`, buscador con `cliente-picker.js` + lupa
`VentanaLista.proveedores`), `ComprasService` (`armar` valida y calcula: IVA por alícuota, percepciones, costo D-111, controles D-112, reparto entre centros que suma 100 %; `grabar` en una transacción
con adjuntos en la base; pagos: efectivo = `caja_movimientos` del turno, D-113, que `CajaService::anular` no deja anular) y `ComprasListados` (análisis, presupuesto contra gastado, a pagar por antigüedad,
subdiario de IVA compras, `tablero()` para `/compras` con gráficos SVG en `compras-graficos.js` y `resumenInicio()` para la tarjeta del inicio). **Los gastos suman `compras_reparto.importe`
(costo sin IVA computable ni percepciones) y las NC restan.** 
**Entrega B (0.46.0):** `OrdenesPagoService` (órdenes de pago: `armar` valida, `emitir` numera con `compras_numeradores` bloqueado, bloquea compras, anticipos y cheques y revalida;
medios E efectivo del turno, T, Q cheque de la cartera → `caja.cheque_estado = 'E'`, P cheque propio, R retención a mano, O; lo de más queda en `ordenes_pago.anticipo_saldo`, D-115..D-117;
`anular` devuelve saldos, cheques y efectivo; `cuentaCorriente` con saldo corrido), `OrdenPagoPdf` (PDF y mail), pantallas `/compras/pagos…` y `/compras/proveedores/cuenta`
(`ordenes-pago.js`). El saldo del proveedor resta `anticipo_saldo`. Compras con artículos (`compras_items`, D-118): mueven stock con origen `COMPRA`/`DEVCOMPRA`/`ANUCOMPRA` y actualizan
`articulos.costo`. Una compra en una orden vigente no se anula. 
**Entrega C (0.47.0):** `ComprobanteArca` (códigos de comprobante de ARCA ↔ tipo/letra, `desdeQr` lee el QR de la factura, `proveedorOAlta` con el padrón, `datosCompra` arma el
formulario «para revisar»; `ComprasController::form` es público para eso), `/compras/qr` (`compras-qr.js`, BarcodeDetector o pegar el enlace, D-123/D-124), `MisComprobantes`
(importa el Excel/CSV de «Mis Comprobantes Recibidos» a `compras_arca` y lo controla contra compras, D-125/D-126; `/compras/mis-comprobantes`, `/compras/desde-arca`),
`LibroIvaCompras` (RG 4597 compras: CBTE 325 y ALICUOTAS 84, reutiliza los formatos de `Listados\LibroIvaDigital`, D-127; se baja desde el subdiario de IVA compras) y
`ComprasListados::resultado` (`/compras/resultado`, D-128).

## Libro IVA Digital (ventas)

- `Modules/Listados/LibroIvaDigital::generar('AAAA-MM')` arma los dos archivos de ARCA (diseño de registros RG 4597, rev. 07/2025: CBTE = 266 caracteres, ALICUOTAS = 62; ANSI, CRLF, importes de 15 posiciones sin coma). Solo comprobantes con CAE y `es_prueba = 0`. Los comprobantes internos de la web nacen con `es_prueba = 1`: en las pruebas un comprobante se hace «fiscal» seteando `fe_ccae`, `fe_nrocbte` y `es_prueba = 0`.

## Varias instalaciones con el mismo código (0.28.0)

`Modules/Instancias`: Sistema → Instalaciones de clientes (solo Master y solo en la principal). Cada cliente tiene `storage/instancias/<dirección>/config.php` (+ logs, sesiones, licencia)
y su base; su subdominio apunta a la **misma** carpeta `public/`. `config/config.php` elige la configuración por `HTTP_HOST` (por consola: `FACTURAWEB_HOST=`) y, con clientes creados,
la principal solo responde en las direcciones de `storage/instancias/_principal.php` (otra dirección → «no habilitada»). **Todo archivo de datos va con `App::storage('…')`, nunca
`App::root() . '/storage/…'`** (si no, se mezclan los clientes). Pruebas: base extra `facturaweb_test_inst` (crearla con root; si falta, `InstanciasTest` saltea el alta).
**Archivo PHP de datos que otro sitio reescribe (config del cliente, `_principal.php`) → leerlo con `leer_php_fresco()`, nunca `require`** (la caché de OPcache del cliente no se entera, D-210, 0.81.2). Prender Kiosco/Cambios desde Administrar enciende también su llave en Parámetros del cliente (D-211). **Opción de una pantalla genérica que depende de un módulo del master → `'modulo' => '…'` en su campo de `Tablas\Definiciones`**: sin el módulo no se muestra ni se graba; con él, el cliente decide (D-213).

**Sitio master y dos carpetas (0.29.0)**: oys.orgysis.site es el master (rama `main`); los clientes corren en otra carpeta con la rama `estable` (`panel.carpeta_clientes`).
**Todo cambio llega primero al master**; a los clientes solo con «Pasar a clientes» (`Instancias/Promocion`). Suscripción por cliente (`Instancias/Suscripcion`: aviso → sin emitir →
bloqueada, en `Licencia::exigirParaEmitir`, `Guard::auth` y `App::handle`). **Función nueva que no tienen que tener todos: declararla en `Core\Modulos::LISTA` con `por_omision => false`**
(menú + prefijos de rutas); el master siempre tiene todo. Nunca romper el formato del config de los clientes: la carpeta de clientes puede estar una versión atrás.

## Usuarios de los clientes desde el master (0.59.0)

`Instancias/UsuariosCliente`: Administrar → «Usuarios y contraseñas» (`/instancias/usuarios?host=`, Master en la principal; también desde el ticket en la bandeja) lista los usuarios de la base del cliente y
`resetear()` pone una temporal (`UsuariosService::claveTemporal`, `debe_cambiar_clave = 1`, desbloquea, borra `recordarme`, «Reactivarlo» opcional). Se muestra una vez y no se guarda;
registro en `instancias_resets` (base del master) y nota interna en el ticket elegido, sin la contraseña (D-142, D-143). Solo usa columnas de la 0001 en la base del cliente. e2e: `e2e/usuarios-clientes.js`
(fixture `tests/fixtures/e2e_instancia.php`, necesita `facturaweb_test_inst`).

## Apariencia por cliente (0.31.0)

`Configuracion/Apariencia`: nombre, color (`--brand`, `--brand-2`, `--on-brand` calculados con contraste) y logo de cada instalación en barra, ingreso, pestaña y portal
(claves `apariencia.*` en `configuracion`, fuera de la lista general; imágenes `logo_web`/`logo_pantalla`/`logo_icono` en `imagenes`, servidas por `/marca/logo` y `/marca/icono` sin sesión).
Menú lateral (por omisión desde 0.91.0) u horizontal (`apariencia.menu`, `Apariencia::menu()` → `<body class="menu-…">`, 0.52.0, D-136; estilos `body.menu-lateral` en `app.css`, plegado en `app.js`). Íconos del menú en `Core\Menu` (`SVG`, `ICONO`, `ICONO_GRUPO`; 0.54.0, D-138): **opción nueva del menú → sumarle ícono en `Menu::ICONO`** (si no, usa el de su grupo). Contraer/expandir el lateral: cookie `menu_contraido` → `body.menu-contraido` (0.56.0, D-139).
Colores nuevos en `app.css`: siempre con `var(--brand)` / `color-mix(...)` y `var(--on-brand)` para el texto sobre el color, nunca el azul fijo. La marca del cliente va arriba y O&S firma al pie.

## Calendario en los campos de fecha (0.64.0)

`public/assets/calendario.js` (en `layout.php`): todo `<input data-fecha>` (texto dd/mm/aaaa) lleva botón de calendario; con `name` desde/hasta (o `data-fecha="desde|hasta"`) suma períodos rápidos que completan los dos (D-152).
Todo delegado y con `MutationObserver`: los renglones copiados o agregados después funcionan solos. **Campo de fecha nuevo → `data-fecha`** (lo controla `tests/CalendarioTest.php`); el servidor sigue leyendo con `Valida::fecha`. e2e: `e2e/calendario.js`.

## Instalar como app (0.62.0)

`Modules/Pwa`: `/manifest.webmanifest` (nombre y color de `Apariencia`), `/app/icono-{192|512|maskable|apple}.png` (`Pwa\Iconos`, GD desde el logo; `?v=Iconos::version()`), `/sw.js` (solo cachea `/app/sin-conexion`; las pantallas van siempre a la red) y `/app/sin-conexion`, todo sin sesión. `layout.php` enlaza manifiesto e ícono de Apple; `app.js` registra el service worker (`data-sw`). En e2e, que no quede otro servidor ocupando el 8080.

## Importar desde Excel, CSV y TXT (0.38.0)

`Modules/Importacion` (Sistema → Importar datos, permiso `importar.datos` + el de cada destino en `Destinos::PERMISO`): `Lector` (xlsx con ZipArchive/XMLReader, CSV/TXT con separador y
codificación detectados; números del Excel con coma decimal), `Destinos` (campos por destino: clientes y artículos reutilizan `campos()` de sus servicios; sinónimos de títulos),
`Importador` (todo en una transacción con SAVEPOINT por fila; probar = rollback; todo o nada salvo «parcial»), `Modelos` (`importacion_modelos`: campo → título de columna).
Clientes/artículos: al actualizar solo cambian las columnas elegidas y con dato. Comprobantes históricos: `subdiario` canal `I` + `importacion_id`, `iva`, `ctact` solo con saldo, sin caja ni stock;
la clave para no duplicar es tipo + letra + punto de venta + número + fecha. Registro en `importaciones`. Campo nuevo en clientes/artículos: si debe importarse, sumarle sinónimos en `Destinos`.

## Tickets de soporte (0.44.0)

`Modules/Soporte`: los tickets viven **solo en la base del master** (`soporte_tickets`, `soporte_mensajes` con `interno`, `soporte_adjuntos`). `SoporteService` (lado master: crear, responder, bandeja,
avisos por mail a `configuracion.soporte.mail_aviso` y al `usuario_mail` del ticket; `$enviador` para pruebas), `SoporteApi` (`/api/v1/soporte/…`, cabeceras `X-FW-Instancia` + `X-FW-Clave`, solo en la principal)
y `SoporteCliente` (lo que usa la pantalla: directo en la principal, por HTTP en un cliente con `soporte.url`/`soporte.clave` de su config; `$transporte` para pruebas). `InstanciasService::asegurarSoporte()`
escribe la URL del master y la clave de cada cliente (al entrar al panel o a la bandeja). Cliente: Ayuda → Soporte (`soporte.usar`, módulo `soporte`); master: Sistema → Tickets de soporte (Master en la principal).

## Base que se actualiza sola (0.40.1)

`Core\AutoMigracion::asegurar()` corre al principio de `App::handle` (salvo `/salud` e `/instalar`): si la firma (versión + migraciones) no coincide con
`sistema_estado`, aplica lo pendiente con el candado `fw_migrar:<base>` (el mismo de «Aplicar cambios»); los demás pedidos ven «Actualizando» (503). Si falla, no bloquea: queda en
`App::storage('automigracion_error.json')`, el Master lo ve en Sistema y `/salud` da `migracion_error`. Por eso las migraciones **tienen que ser aditivas e idempotentes**: se aplican sin que nadie mire.

## Cargar sin saltos (0.51.0)

`public/assets/carga.js` (en `layout.php`, todas las pantallas): en un `form[method=post]` Enter pasa al campo siguiente y desde el último al botón principal (D-135); no envía.
Quedan con Enter normal: textarea, formularios de un campo, GET (filtros) y `data-enter="enviar"` (en el form o el campo, p. ej. el ingreso). Un manejador propio de Enter
(buscadores) tiene que llamar `preventDefault()`: `carga.js` escucha en `window` y respeta `defaultPrevented`. Al volver a la misma ruta después de enviar, restaura altura y foco
(o va al primer `.has-error` / `.field-error`) y muestra los `main > .alerta` flotando (`.avisos-flotantes`).

## Estructura y convenciones

- Módulos en `src/Modules/<Nombre>/` con `routes.php`; vistas en `views/<modulo>/`. Handlers `function (Request $req, array $params): Response`.
- Las 12 tablas del VFP se declaran en `src/Modules/Tablas/Definiciones.php` (campos, clave O&S, grilla, quién las usa) y tienen
  una sola pantalla genérica. Clientes y Artículos declaran sus campos igual (`campos()`); `App\Core\Form` los dibuja y
  `App\Core\Validador` los valida.
- Menú: `App\Core\Menu` (grupos Maestros, Facturación, Tablas, Sistema). Permiso por opción del VFP (`tablas.rubros`, `clientes.ver`/`clientes.editar`…).
- Permiso nuevo: insertarlo en `permisos` y darlo en la misma migración a los roles `WHERE es_admin = 1 OR es_master = 1`; si es pantalla, sumarlo a `RolesService::MENU` y a `Menu`.
- Cambios de base: solo migraciones nuevas `database/migrations/NNNN_*.sql`, idempotentes; nunca editar una ya entregada.
- Textos en español rioplatense. URLs con `url()`, texto con `e()`.

## Buscar artículos y clientes (regla de Hernán)

Siempre que una pantalla pida un artículo o un cliente, el campo es un **buscador** (código, código de barras, SKU, CUIT o nombre) que muestra las coincidencias
debajo y **el usuario elige siempre**; nunca se toma la primera. Reutilizar `Articulos\BuscadorArticulos` + `public/assets/buscador.js` (artículos) y
`Comprobantes → buscarCliente` (clientes). Cada buscador lleva además la lupa (`icono_lista()` + `public/assets/ventana-lista.js`) que abre la lista para elegir. Detalle en el skill `facturaweb-proyecto`.

## Grillas (regla de Hernán)

Toda grilla: **orden por columna** (con páginas, en el servidor con `Core\Orden::sql()` + `th_orden()`; sin páginas lo hace `grilla.js`), **Excel**
(genérico: `?excel=grilla&tabla=N` → `Core\GrillaExcel`, todo lo filtrado) y **alto de pantalla** con scroll propio (vertical y a la derecha). Vale también para las grillas con campos para completar
(cobrar, aplicar…); solo una tabla que no debe tenerlo (los renglones del comprobante, que se agregan y se quitan) lleva `data-grilla="no"`. Las grillas nuevas con páginas tienen que declarar sus columnas ordenables.

## Seguridad

Sentencias preparadas siempre (los nombres de tabla/columna solo salen de definiciones del código), `password_hash`, CSRF en todo POST,
permisos verificados en el servidor en cada ruta (y probados: qué NO puede cada rol), errores a `storage/logs/`.
Nada de datos reales de clientes en el repo ni en pruebas (las pruebas del migrador generan sus DBF con `tests/DbfFalso.php`).
Cabeceras de seguridad en `App::withSecurityHeaders` (HSTS solo con `App::esHttps()`, CSP mínima sin tocar scripts propios; 0.81.1). Auditoría y pendientes: `docs/seguridad/auditoria-2026-12.md`.

## Un módulo está terminado cuando

1. Migraciones, código y vistas responsive.
2. Pruebas de PHP (lógica, permisos por rol, concurrencia si numera) y el flujo en `e2e/recorrido.js` (y `e2e/arca.js`, con ARCA simulado). `bash bin/pruebas.sh` pasa completo.
3. Se recorrió de verdad con el navegador (escritorio y celular).
4. `VERSION` subida (0.2.0 = etapa 1, 0.3.0 = etapa 2, 0.4.0 = etapa 3…; 1.0.0 = pase a producción de OYS), commit y `bin/empaquetar.sh` arma `dist/facturaweb-<version>.zip`.
5. Nota de entrega `docs/entregas/<version>-<etapa>.md` (qué incluye, qué probar con qué usuario, cómo desplegar y revertir, qué falta del cliente).
6. Skill `facturaweb-proyecto` actualizado si cambió el estado o una decisión.

## Al cerrar la sesión

Commit y push a la rama de trabajo (el contenedor no persiste).
