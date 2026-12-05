-- 0.81.0: Conciliar el extracto del banco (módulo conciliacion_banco, D-200…D-206). Aditiva e idempotente.

-- Las cuentas bancarias de la empresa. formas = códigos de forma_de_pagos que se acreditan en esta cuenta (transferencia, tarjetas…), separados por coma.
CREATE TABLE IF NOT EXISTS bancos_cuentas (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre      VARCHAR(80) NOT NULL COMMENT 'cómo la llama el cliente: «Galicia cuenta corriente»',
  banco       VARCHAR(60) NOT NULL DEFAULT '',
  numero      VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'número de cuenta, CBU o alias',
  formas      VARCHAR(255) NOT NULL DEFAULT '',
  modelo      TEXT NULL COMMENT 'JSON: las columnas del último Excel/CSV de este banco (se proponen la próxima vez)',
  activa      TINYINT(1) NOT NULL DEFAULT 1,
  creado_en   DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada extracto subido.
CREATE TABLE IF NOT EXISTS conciliaciones (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cuenta_id      INT UNSIGNED NOT NULL,
  desde          DATE NULL,
  hasta          DATE NULL,
  saldo_inicial  DECIMAL(16,2) NULL,
  saldo_final    DECIMAL(16,2) NULL,
  archivo        VARCHAR(150) NOT NULL DEFAULT '',
  formato        VARCHAR(5) NOT NULL DEFAULT '' COMMENT 'csv, txt, xlsx o pdf',
  con_ia         TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = el PDF lo leyó la IA',
  renglones      INT UNSIGNED NOT NULL DEFAULT 0,
  repetidos      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'renglones que ya estaban en otro extracto de la misma cuenta',
  notas          TEXT NULL,
  usuario_id     INT UNSIGNED NULL,
  creado_en      DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_conc_cuenta (cuenta_id, desde)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Los renglones del extracto. importe con signo: + entra (crédito del banco), − sale (débito).
-- estado: P pendiente, C conciliado con movimientos del sistema, G gasto o impuesto del banco (categoria), I no va (ignorado).
CREATE TABLE IF NOT EXISTS conciliaciones_movs (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  conciliacion_id  INT UNSIGNED NOT NULL,
  cuenta_id        INT UNSIGNED NOT NULL,
  renglon          INT UNSIGNED NOT NULL,
  fecha            DATE NOT NULL,
  descripcion      VARCHAR(200) NOT NULL DEFAULT '',
  referencia       VARCHAR(40) NOT NULL DEFAULT '',
  importe          DECIMAL(16,2) NOT NULL,
  saldo            DECIMAL(16,2) NULL,
  cuit             VARCHAR(11) NOT NULL DEFAULT '' COMMENT 'CUIT que aparece en la descripción (ordenante o destinatario)',
  huella           CHAR(40) NOT NULL COMMENT 'sha1 de fecha, importe, descripción y saldo: el mismo renglón en dos extractos se carga una vez',
  estado           CHAR(1) NOT NULL DEFAULT 'P',
  categoria        VARCHAR(20) NOT NULL DEFAULT '',
  nota             VARCHAR(160) NOT NULL DEFAULT '',
  usuario_id       INT UNSIGNED NULL,
  conciliado_en    DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cmov_huella (cuenta_id, huella),
  KEY ix_cmov_conc (conciliacion_id, renglon),
  KEY ix_cmov_estado (cuenta_id, estado, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Con qué movimientos del sistema se concilió cada renglón (uno o varios). Un movimiento del sistema se concilia una sola vez.
-- origen: caja (cobro de una venta o de un recibo: caja.fe_clave), cheque (cheque depositado: caja.fe_clave), op (ordenes_pago_medios.id),
-- compra (compras_pagos.id).
CREATE TABLE IF NOT EXISTS conciliaciones_vinculos (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  mov_id     INT UNSIGNED NOT NULL,
  origen     VARCHAR(10) NOT NULL,
  origen_id  INT UNSIGNED NOT NULL,
  importe    DECIMAL(16,2) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cvin_origen (origen, origen_id),
  KEY ix_cvin_mov (mov_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lo que eligió el usuario para una descripción del banco (se propone la próxima vez, D-204).
CREATE TABLE IF NOT EXISTS conciliacion_alias (
  clave           VARCHAR(150) NOT NULL COMMENT 'descripción normalizada, sin números',
  categoria       VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'gasto del banco o «ignorar»',
  cliente         INT UNSIGNED NULL COMMENT 'cliente que suele mandar esa transferencia',
  usos            INT UNSIGNED NOT NULL DEFAULT 1,
  actualizado_en  DATETIME NOT NULL,
  PRIMARY KEY (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permisos (codigo, modulo, descripcion) VALUES
  ('conciliacion.ver', 'conciliacion', 'Conciliación bancaria: ver los extractos y lo conciliado'),
  ('conciliacion.conciliar', 'conciliacion', 'Conciliación bancaria: subir extractos, conciliar y administrar las cuentas bancarias');
INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
  SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo IN ('conciliacion.ver', 'conciliacion.conciliar') WHERE r.es_admin = 1 OR r.es_master = 1;
