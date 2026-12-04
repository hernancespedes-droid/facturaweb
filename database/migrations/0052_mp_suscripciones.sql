-- Cobro de la suscripción de FacturaWeb con Mercado Pago (0.72.0, D-168…D-170).
--   Sistema → Instalaciones de clientes → Administrar → «Cobro con Mercado Pago»: el master le crea a cada cliente una suscripción de
--   Mercado Pago sin plan y con pago pendiente (POST /preapproval, status pending). El cliente entra al link (init_point), elige su tarjeta
--   y desde ahí Mercado Pago le debita la cuota todos los meses. Cada cuota cobrada reactiva la instalación; una rechazada la pone en aviso.
--   Las tablas viven en la base del master (en las de los clientes quedan vacías). Ninguna clave ni dato de tarjeta se guarda acá.
CREATE TABLE IF NOT EXISTS mp_suscripciones (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  instancia        VARCHAR(190) NOT NULL COMMENT 'Dirección de la instalación del cliente',
  referencia       VARCHAR(40)  NOT NULL COMMENT 'external_reference enviada a Mercado Pago (SUS-…)',
  preapproval_id   VARCHAR(64)  NULL COMMENT 'id de la suscripción en Mercado Pago',
  modo             CHAR(1)      NOT NULL DEFAULT 'S' COMMENT 'S simulado, P producción',
  estado           VARCHAR(20)  NOT NULL DEFAULT 'pending' COMMENT 'pending | authorized | paused | cancelled (los de Mercado Pago)',
  motivo           VARCHAR(120) NOT NULL,
  importe          DECIMAL(14,2) NOT NULL,
  moneda           CHAR(3)      NOT NULL DEFAULT 'ARS',
  pagador_mail     VARCHAR(150) NOT NULL,
  link             VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'init_point para que el cliente adhiera su tarjeta',
  creado_por       VARCHAR(40)  NOT NULL DEFAULT '',
  creado_en        DATETIME     NOT NULL,
  actualizado_en   DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_mp_suscripciones_ref (referencia),
  UNIQUE KEY ux_mp_suscripciones_pre (preapproval_id),
  KEY ix_mp_suscripciones_instancia (instancia, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mp_suscripciones_cuotas (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  suscripcion_id   INT UNSIGNED NOT NULL,
  cuota_id         VARCHAR(64)  NOT NULL COMMENT 'id de la cuota (authorized_payment) en Mercado Pago',
  mp_pago_id       VARCHAR(40)  NULL,
  estado           VARCHAR(20)  NOT NULL COMMENT 'aprobada | rechazada | reintentando | programada',
  detalle          VARCHAR(120) NOT NULL DEFAULT '',
  importe          DECIMAL(14,2) NOT NULL DEFAULT 0,
  fecha            DATETIME     NOT NULL,
  actualizado_en   DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_mp_suscripciones_cuotas (cuota_id),
  KEY ix_mp_suscripciones_cuotas_sus (suscripcion_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
