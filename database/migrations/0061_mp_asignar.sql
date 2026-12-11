-- Cobros de Mercado Pago a deudores (0.85.0, D-219…D-223): cada ingreso de Mercado Pago que no es una venta de la web se asigna a un cliente
-- de cuenta corriente (un tercero puede transferir por él) y se emite el recibo con la forma «MERCADO PAGO».
--   mp_asignaciones: una fila por ingreso tratado. Sin fila = sin asignar. estado A asignado (con recibo), I no es cobranza.
--   mp_pagadores: memoria de pagadores (D-219). clave = 'D:' + CUIT/CUIL/DNI del pagador o 'N:' + nombre normalizado → cliente, con cuántas veces pagó por él.
--   Permiso mercadopago.asignar. Configuración mercadopago.asignar_solo (D-220): asignar solas las propuestas de confianza alta (apagado).
CREATE TABLE IF NOT EXISTS mp_asignaciones (
  ingreso_id     INT UNSIGNED NOT NULL COMMENT 'mp_ingresos.id',
  estado         CHAR(1) NOT NULL DEFAULT 'A' COMMENT 'A asignado (recibo emitido), I no es cobranza, D deshecho (vuelve a la bandeja)',
  cliente        INT NULL COMMENT 'clientes.codigo',
  cobra_id       INT UNSIGNED NULL COMMENT 'el recibo emitido',
  confianza      CHAR(1) NOT NULL DEFAULT '' COMMENT 'la de la propuesta al confirmar: A alta, M media, B baja, \'\' elegido a mano',
  automatica     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = la asignó el sistema solo (confianza alta y mercadopago.asignar_solo prendido)',
  motivo         VARCHAR(255) NOT NULL DEFAULT '',
  intentos       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'veces que se deshizo: arma la clave de operación del próximo recibo',
  usuario_id     INT UNSIGNED NULL,
  actualizado_en DATETIME NOT NULL,
  PRIMARY KEY (ingreso_id),
  KEY ix_mpa_estado (estado),
  KEY ix_mpa_cobra (cobra_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mp_pagadores (
  clave          VARCHAR(160) NOT NULL COLLATE utf8mb4_bin,
  cliente        INT NOT NULL,
  nombre         VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'cómo figura el pagador en Mercado Pago (para mostrar)',
  veces          INT UNSIGNED NOT NULL DEFAULT 0,
  ultima_vez     DATETIME NOT NULL,
  PRIMARY KEY (clave, cliente),
  KEY ix_mpp_cliente (cliente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permisos (codigo, modulo, descripcion) VALUES
  ('mercadopago.asignar', 'mercadopago', 'Asignar los cobros de Mercado Pago a los clientes que deben (emite el recibo)');
INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
  SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'mercadopago.asignar' WHERE r.es_admin = 1 OR r.es_master = 1;

INSERT IGNORE INTO configuracion (clave, valor, tipo, descripcion) VALUES
  ('mercadopago.asignar_solo', '0', 'si_no', 'Mercado Pago: asignar solos los cobros con confianza alta (pagador conocido y monto que cierra justo), sin que nadie los confirme');
