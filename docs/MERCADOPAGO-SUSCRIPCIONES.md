# Cobrar la suscripción de FacturaWeb con Mercado Pago — puesta en marcha

Desde el master (oys.orgysis.site) → Sistema → Instalaciones de clientes → **Administrar** → «Cobro con Mercado Pago».
A cada cliente se le crea una **suscripción de Mercado Pago sin plan y con pago pendiente**: el importe lo pone O&S, el cliente recibe un link,
elige su tarjeta en Mercado Pago y desde ahí la cuota se **debita sola todos los meses**. FacturaWeb nunca ve datos de tarjeta.

- Cuota cobrada → la instalación vuelve a **Activa** (D-168).
- Cuota rechazada (después de los reintentos de Mercado Pago) → pasa a **Aviso** si estaba activa (D-169). Suspender o bloquear sigue siendo manual (o con las fechas).
- Una sola suscripción viva por cliente; para cambiar tarjeta o mail se cancela y se crea otra (D-170). El importe se cambia sin cancelar.

## 1. Crear la aplicación en Mercado Pago (una vez)

> **Hecho el 03/12/2026** con el plugin de Mercado Pago: aplicación «FacturaWeb OyS», App ID `8361721426487214` (Argentina, Suscripciones, desarrollo propio),
> con usuarios de prueba automáticos (vendedor y comprador). Lo de abajo queda por si hay que crear otra.

1. Entrar con la cuenta de Mercado Pago **de O&S** (la que cobra) a https://www.mercadopago.com.ar/developers/panel/app → **Crear aplicación**.
2. Nombre: `FacturaWeb O&S`. Tipo de solución: **Pagos online** → producto **Suscripciones**. ¿Usás plataforma de e-commerce? **No**.
3. Aceptar los términos y crear.

## 2. Credenciales

En la aplicación → **Credenciales de producción** → copiar el **Access Token** (`APP_USR-…`).
Para probar primero, usar las de **Credenciales de prueba** con un usuario de prueba (ver punto 5).

## 3. Notificaciones (Webhooks)

> **Hecho el 03/12/2026** (productivo y prueba, con `payment`, `subscription_preapproval` y `subscription_authorized_payment`). Falta copiar la clave secreta desde
> https://www.mercadopago.com.ar/developers/panel/app/8361721426487214/webhooks

En la aplicación → **Webhooks** → **Configurar notificaciones** → modo **Productivo**:

- URL: `https://oys.orgysis.site/api/v1/mercadopago/webhook`
- Eventos: **Planes y suscripciones** (`subscription_preapproval`), **Pagos recurrentes / cuotas** (`subscription_authorized_payment`) y **Pagos** (`payment`).
- Guardar y copiar la **Clave secreta** (la firma `x-signature` se verifica con ella; sin clave no se acepta ninguna notificación).

## 4. Configuración del master (fuera del repositorio)

> **Desde la 0.73.0:** Sistema → **Mercado Pago** en el master (modo, Access Token y clave secreta; el token se prueba al guardar). Tiene prioridad sobre `config/local.php`, que queda como alternativa:

En `config/local.php` del master (si ya cobra ventas con Mercado Pago, es la misma sección):

```php
'mp' => [
    'modo'           => 'produccion',     // simulado para probar sin cuenta
    'access_token'   => 'APP_USR-…',      // punto 2
    'webhook_secret' => '…',              // punto 3
],
```

Las claves no van al repositorio, al chat ni a la base.

## 5. Probar

- **Sin cuenta:** `modo => 'simulado'`. En Administrar se crea la suscripción y el link abre un simulador (adherir tarjeta, cuota cobrada, cuota rechazada).
- **Con Mercado Pago real de prueba:** credenciales de prueba + un usuario comprador de prueba (con su mail se crea la suscripción y con él se entra al link) y una
  tarjeta de prueba (titular `APRO` aprobada, `OTHE` rechazada). Ver https://www.mercadopago.com.ar/developers/es/docs/subscriptions/additional-content/your-integrations/test/cards
- **En producción:** crear la suscripción a un cliente propio con un importe chico, adherir, ver la cuota en Administrar y cancelarla.

## 6. Uso diario

Administrar → «Cobro con Mercado Pago»: crear (mail del cliente + importe mensual), **Mandar el link por mail** (usa el mail de salida del master), ver el estado y las cuotas,
**Actualizar desde Mercado Pago**, Pausar / Reactivar, Cambiar importe, Cancelar.
La factura de la suscripción se sigue haciendo con «Facturarle» (no se factura sola).
