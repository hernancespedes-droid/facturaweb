# Demo: cobros de Mercado Pago a deudores (0.85.0, la IA de la 0.86.0 y el botón de la 0.86.1)

Para mostrarle a un cliente (botones) que el sistema reconoce solo de quién es cada transferencia que entra a Mercado Pago y baja la deuda. Unos 15 minutos.

## Tres niveles de prueba

| Nivel | Qué lo genera | Para qué sirve |
| --- | --- | --- |
| 1. Simulado | El simulador de transferencias en el celular (Mercado Pago en modo `simulado`) | Mostrar todo el circuito con nombres y CUIT del rubro del cliente |
| 2. Mercado Pago de prueba | Un pago real del comprador de prueba al vendedor de prueba (link de pago, «dinero en cuenta») | Probar notificación, firma y consulta de verdad. Los usuarios de prueba no tienen CVU: se ve «Dinero en cuenta», no «Transferencia» |
| 3. Transferencia real | $ 100 desde el home banking de Hernán al CVU de una cuenta real cargada en la demo | Lo que convence; después se devuelve. Hacerlo **antes** de la demo para ver qué datos del que transfiere trae Mercado Pago |

Nivel 2, preparación: crear la aplicación dentro del vendedor de prueba, cargar sus credenciales y la clave de notificaciones en Administrar → Mercado Pago del cliente
demo (modo producción) y la notificación en `https://demo.orgysis.site/api/v1/mercadopago/webhook`.

## Antes de la reunión (10 minutos)

1. En la demo: módulo «Cobros de Mercado Pago a deudores» prendido, Mercado Pago en modo simulado.
2. Cuenta corriente → Cobros de Mercado Pago sin asignar → «Para mostrarlo» → **«Preparar la demo»** (Administrador o Master, 0.86.1): JUAN MERCERIA debe
   $ 100.000 (30.000 + 70.000), ANA TEXTIL SRL $ 45.500 (CUIT 30-71111115-4), LUCAS MODAS $ 12.000. Tocarlo otra vez deja todo como al principio (anula los
   recibos, borra los ingresos simulados y la memoria). Por consola es lo mismo: `FACTURAWEB_HOST=demo.orgysis.site php bin/demo-cobros-mp.php`.
3. En la compu que mira el cliente: Cuenta corriente → Cobros de Mercado Pago sin asignar, volumen alto, **tocar «Probar sonido»** y dejar esa pestaña al frente.
4. En el celular: escanear el código de «Para mostrarlo» (o abrir `/mercadopago/asignar/simulador`) e ingresar con el mismo usuario.

## En la reunión

1. Mostrar la cuenta corriente de Juan: debe $ 100.000.
2. Celular: «Pedro Gómez, 20-12345678-9, $ 30.000, cuenta Juan» → Transferir. En unos segundos suena, aparece el cartel y la propuesta: JUAN MERCERIA, confianza media. Confirmar.
3. Celular: Pedro otra vez, $ 70.000, sin concepto. Confianza **alta**: «ya sabe que Pedro paga por Juan». Confirmar.
4. Celular: «María López, $ 45.500»: propone ANA TEXTIL (el monto es justo su deuda).
5. Celular: «Carlos Díaz, $ 8.000»: confianza baja. Elegir cliente → LUCAS MODAS → Emitir el recibo (queda debiendo $ 4.000).
6. Mostrar «Deshacer» y «No es cobranza».
7. **La IA (0.86.0)**, si la demo tiene lecturas de IA (o el servidor con `IA_MODO=simulado`): celular «Rosa Ibáñez, $ 5.000, lo de la semana» → confianza baja →
   «✨ Preguntarle a la IA» → propone el cliente y dice por qué → «Confirmar lo de la IA». Sin lecturas, mostrar la invitación «Con IA incluida»: es lo que se vende aparte.
8. Cierre: cuenta de Juan en cero, recibos del día y la caja con los cobros de Mercado Pago.

Después de la reunión: **«Limpiar la demo»** (o `php bin/demo-cobros-mp.php --limpiar` con el mismo `FACTURAWEB_HOST=`) anula lo cobrado y deja inactivos
los clientes de la demo, para que no aparezcan en el kiosco ni en los buscadores. «Preparar la demo» los vuelve a activar.

**Si no suena:** el cartel y la campanita igual aparecen. La campanita muestra 🔇 cuando un aviso quiso sonar y el navegador no lo dejó: tocar la pantalla o «Probar sonido».
Después de entrar a «Elegir cliente» y volver, tocar la pantalla una vez (el navegador vuelve a pedir un toque en cada página nueva).
