# Auditoría de seguridad antes de liberar a clientes (07/12/2026, versión 0.81.0 → 0.81.1)

Pedido de Hernán: «¿podés analizar que no sufra algún tipo de ataque ahora que vamos a liberar la plataforma?».
Se revisó el código del repositorio entero y se probó desde afuera el master real (oys.orgysis.site) sin iniciar sesión.

## Resultado en una línea

**No se encontró nada crítico ni alto.** El código está bien defendido en lo básico (SQL preparado, escape en todas las vistas, CSRF en todo POST,
permisos en cada ruta, contraseñas con `password_hash`, bloqueo por intentos, sesión endurecida, archivos subidos controlados por contenido, licencia firmada
con Ed25519, webhook de Mercado Pago con HMAC). Lo que queda son mejoras de nivel medio y bajo; cuatro ya van corregidas en la 0.81.1.

## Prueba desde afuera sobre el master real

| Qué se pidió | Resultado |
|---|---|
| `/.git/config`, `/.git/HEAD`, `/.env`, `/.htaccess` | 403 (bloqueado) |
| `/config/local.php`, `/storage/logs/`, `storage/instancias/_principal.php` | 403 / 404 |
| `/facturador_web/…` (config, storage, bin/*.sh, migraciones, docs, VERSION, src) | 404 de la aplicación (no se sirve nada) |
| `/instalar`, `/diagnostico` | 404 (apagados, como corresponde) |
| `/salud` | público: versión, base y PHP (a propósito, ver B-3) |
| Cabeceras | `nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `no-store`; **faltaban HSTS y CSP** (M-1, corregido) |

## Hallazgos

### Crítico
Ninguno.

### Alto
Ninguno.

### Medio

**M-1. Faltaban HSTS, CSP y Permissions-Policy** — `src/App.php` (`withSecurityHeaders`). Sin HSTS, alguien en el mismo wifi puede interceptar
la primera entrada por `http://`. **Corregido en 0.81.1**: `Strict-Transport-Security: max-age=31536000` (solo si el pedido vino por HTTPS, sin
`includeSubDomains` para no afectar otros subdominios), `Content-Security-Policy: base-uri 'self'; object-src 'none'; frame-ancestors 'none'` y
`Permissions-Policy` sin micrófono, ubicación, pagos ni USB (la cámara queda: QR de la factura y fotos). La CSP es mínima a propósito: no limita
los scripts propios. Una CSP completa (sin `unsafe-inline`) necesitaría sacar los scripts y estilos en línea de las vistas: queda para más adelante.

**M-2. Webhook de Mercado Pago: el id procesado podía no ser el firmado** — `src/Modules/MercadoPago/MercadoPagoController.php:222-230`.
La firma se verificaba con el `data.id` de la dirección, pero si la dirección no lo traía se usaba el id del cuerpo (sin firmar). No permitía
inventar pagos (siempre se vuelve a consultar el pago en Mercado Pago y se controla el importe), pero sí reutilizar una firma vieja para hacer
procesar otro pago real. **Corregido en 0.81.1**: sin id firmado → 400, y se procesa solo el id firmado.

**M-3. Login: bloqueo solo por usuario, no por dirección IP** — `src/Modules/Auth/LoginService.php`. Bien contra adivinar la contraseña de un
usuario (5 intentos → 15 minutos). Pero: (a) alguien que sepa un nombre de usuario (por ejemplo el del Master, que figura en la documentación)
puede dejarlo bloqueado indefinidamente probando 5 veces cada 15 minutos; (b) no hay tope por IP para probar muchos usuarios. **Recomendación**
(no se hizo ahora porque en una oficina todos salen por la misma IP y conviene decidir los números): tope por IP (p. ej. 30 fallidos en 15 minutos)
y que el bloqueo del usuario sea por usuario + IP. Mientras tanto: **no usar el usuario `oys` ni nombres obvios para el Master en producción**.

**M-4. Cambiar la contraseña no cierra las otras sesiones abiertas** — `src/Modules/Auth/AuthController.php:60-74`. Se borran los «Recordarme»
pero una sesión ya abierta en otra computadora sigue hasta que venza por inactividad (240 minutos). Desactivar al usuario sí la corta al instante.
Recomendación: guardar en la sesión una «versión de clave» y compararla en `Auth::ctx()`.

### Bajo

**B-1. Pedido web sin dirección (Host vacío) caía en la configuración de la principal** — `config/config.php:95`. Con instalaciones creadas, toda
dirección desconocida ve «no habilitada», salvo un Host vacío (HTTP/1.0). En un hosting compartido es casi imposible de explotar. **Corregido en
0.81.1** (por consola sigue igual).

**B-2. La cookie de sesión solo se marcaba `Secure` si PHP veía `HTTPS`** — `src/Core/Session.php`, `Recordarme.php`. Ahora se usa
`App::esHttps()` (también puerto 443). Recomendación: forzar http → https en el panel del hosting (Ferozo: «Forzar HTTPS» del dominio y de cada
subdominio de cliente).

**B-3. `/salud` es público y muestra versión de FacturaWeb y de PHP.** Es útil para soporte y no da acceso a nada; si molesta, se puede pedir con un token.

**B-4. Lo que lee la IA (facturas, listas de precios, extractos) puede traer texto armado para engañarla** («inyección de instrucciones»). El impacto
es bajo porque todo lo leído pasa por una pantalla de revisión antes de grabarse y la IA no tiene herramientas; conviene mantener siempre esa revisión.

**B-5. Todas las instalaciones comparten el mismo usuario del hosting y la misma carpeta** (decisión de arquitectura). Un error que permitiera
leer archivos en una instalación daría acceso a las claves de todas. No se encontró ninguno, pero es la razón para seguir sin `eval`, sin `include`
con datos del usuario y con todo archivo de datos bajo `App::storage()`.

## Lo que se revisó y está bien

- **Inyección SQL**: todas las consultas con datos del usuario usan sentencias preparadas; los nombres de columna o tabla que se arman salen de
  listas del código (`Orden::sql`, `AGRUPAR`, `Tipos::columnaNumerador`, `Definiciones`).
- **XSS**: las vistas escapan con `e()`; el JavaScript que arma HTML usa `esc()`; los JSON van escapados en atributos; los logos se re-codifican
  con GD (no se acepta SVG); adjuntos por tipo real del contenido (no por la extensión) y con `nosniff`.
- **CSRF**: token en todo POST (`App::handle`); solo `/api/…` queda afuera y ahí se exige clave. No hay GET que cambie datos.
- **Sesiones**: cookie `HttpOnly`, `SameSite=Lax`, modo estricto, id nuevo al ingresar y al salir, vencimiento por inactividad, usuario desactivado
  = afuera al instante; «Recordarme» con selector + validador hasheado que rota en cada uso.
- **Permisos**: toda ruta pasa por `Guard` o controla adentro; Master solo en la principal (`esMaster() && disponible()`); un administrador
  del cliente no puede crear ni asignar roles Master.
- **Entre clientes**: configuración por dirección validada con expresión regular (sin `..`); cada cliente su base, su storage y su cookie;
  APIs del master (soporte, IA) con clave por cliente comparada en tiempo constante y cada ticket filtrado por instalación; mensajes internos no viajan.
- **Archivos e importadores**: zip con `basename` y lista blanca de nombres (sin «zip slip»), archivos temporales con nombres al azar, sin XXE
  (no se activan entidades externas), sin `unserialize`. Excel exportado como texto (sin fórmulas).
- **Enlaces sin sesión**: portal (link de un uso, 64 hex, tope de pedidos por mail e IP), compartidos (48 hex, hash en la base, vencen a 7 días).
- **Mercado Pago**: firma HMAC obligatoria, el pago se vuelve a consultar, importe controlado, emisión idempotente; las credenciales no se muestran.
- **ARCA**: certificados fuera de `public_html`, TLS verificado; mail SMTP también con TLS verificado.
- **Licencia**: firmada con Ed25519 (el cliente solo tiene la clave pública).
- **Dependencias**: no hay librerías de terceros en el servidor (sin Composer), así que no hay paquetes vulnerables que actualizar.
- **Instalador y diagnóstico**: apagados sin token y con un Master creado (verificado en el servidor real).

## Para hacer en el hosting (no es código)

1. Forzar HTTPS en el dominio del master y en cada subdominio de cliente.
2. Confirmar que `instalar_token` y `diag_token` están vacíos en `config/local.php` de cada carpeta (el master ya da 404).
3. Master con un usuario que no sea `oys` y contraseña larga; Hernán con su propio usuario.
4. Backup diario de las bases fuera del hosting (si Ferozo se cae o se compromete, no perder los datos de los clientes).
