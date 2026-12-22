-- Mails a clientes (0.89.0, D-243…D-248): un mail con texto, imagen adentro del cuerpo y adjuntos, a todos los clientes o a los facturados en un período.
--   envios_mail: cada envío. estado B borrador, E enviando, P en pausa, T terminado, X cancelado.
--   envios_mail_archivos: la imagen (clase I) y los adjuntos (clase A).
--   envios_mail_destinos: la cola, un renglón por dirección. estado P pendiente, V saliendo, E enviado, F falló, B se dio de baja antes de que saliera.
--   mails_bajas: direcciones que pidieron no recibir más estos mails (las facturas y los recibos les siguen llegando).
CREATE TABLE IF NOT EXISTS envios_mail (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asunto          VARCHAR(150) NOT NULL,
  texto           TEXT NOT NULL,
  imagen_abajo    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '0 = arriba del texto, 1 = abajo',
  publicidad      TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = el asunto empieza con «Publicidad:»',
  destino         CHAR(1) NOT NULL DEFAULT 'F' COMMENT 'F facturados en el período, T todos los clientes activos',
  desde           DATE NULL,
  hasta           DATE NULL,
  con_presupuestos TINYINT(1) NOT NULL DEFAULT 0,
  excluidos       MEDIUMTEXT NULL COMMENT 'JSON: códigos de cliente destildados',
  responder_a     VARCHAR(150) NOT NULL DEFAULT '',
  estado          CHAR(1) NOT NULL DEFAULT 'B',
  motivo          VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'por qué quedó en pausa',
  fallas_seguidas INT UNSIGNED NOT NULL DEFAULT 0,
  base_url        VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'dirección del sistema al enviar, para el enlace de baja',
  usuario_id      INT UNSIGNED NULL,
  creado_en       DATETIME NOT NULL,
  lanzado_en      DATETIME NULL,
  terminado_en    DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_em_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS envios_mail_archivos (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  envio_id   INT UNSIGNED NOT NULL,
  clase      CHAR(1) NOT NULL COMMENT 'I imagen del cuerpo, A adjunto',
  nombre     VARCHAR(150) NOT NULL,
  mime       VARCHAR(100) NOT NULL,
  bytes      INT UNSIGNED NOT NULL,
  contenido  MEDIUMBLOB NOT NULL,
  PRIMARY KEY (id),
  KEY ix_ema_envio (envio_id, clase)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS envios_mail_destinos (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  envio_id   INT UNSIGNED NOT NULL,
  cliente    INT UNSIGNED NOT NULL,
  nombre     VARCHAR(100) NOT NULL,
  mail       VARCHAR(255) NOT NULL,
  estado     CHAR(1) NOT NULL DEFAULT 'P',
  error      VARCHAR(500) NOT NULL DEFAULT '',
  token      CHAR(32) NOT NULL COMMENT 'enlace de baja',
  enviado_en DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_emd_mail (envio_id, mail),
  UNIQUE KEY uk_emd_token (token),
  KEY ix_emd_estado (envio_id, estado),
  KEY ix_emd_enviado (enviado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mails_bajas (
  mail       VARCHAR(255) NOT NULL,
  origen     CHAR(1) NOT NULL DEFAULT 'L' COMMENT 'L desde el enlace del mail, M cargada a mano',
  cliente    INT UNSIGNED NULL,
  envio_id   INT UNSIGNED NULL,
  usuario_id INT UNSIGNED NULL,
  creado_en  DATETIME NOT NULL,
  PRIMARY KEY (mail)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permisos (codigo, modulo, descripcion) VALUES
  ('clientes.mails', 'clientes', 'Mandar mails a los clientes (novedades y ofertas, con imagen y adjuntos)');
INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
  SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'clientes.mails' WHERE r.es_admin = 1 OR r.es_master = 1;

INSERT IGNORE INTO configuracion (clave, valor, tipo, descripcion) VALUES
  ('mails_clientes.por_hora', '100', 'entero', 'Mails a clientes: cuántos salen como máximo por hora (el hosting pone un tope; al llegar, el envío espera y sigue solo)');
