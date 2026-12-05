-- 0.79.0: Compartir listados por mail o WhatsApp sin salir del sistema (D-193). Aditiva e idempotente.
-- Cada vez que alguien comparte un listado: por mail (adjunto, sin guardar el archivo) o con un enlace de descarga que vence
-- (el archivo se guarda acá hasta que vence; el enlace lleva un token y en la base queda solo su hash).
CREATE TABLE IF NOT EXISTS compartidos (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  medio       VARCHAR(10) NOT NULL COMMENT 'mail o enlace',
  titulo      VARCHAR(150) NOT NULL DEFAULT '',
  nombre      VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'nombre del archivo',
  tipo        VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Content-Type del archivo',
  ruta        VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'pantalla de la que salió (con los filtros)',
  destino     VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'mails (medio mail)',
  token_hash  CHAR(64) NULL COMMENT 'sha256 del token del enlace',
  contenido   LONGBLOB NULL COMMENT 'el archivo, solo para los enlaces y hasta que vencen',
  bytes       INT UNSIGNED NOT NULL DEFAULT 0,
  descargas   INT UNSIGNED NOT NULL DEFAULT 0,
  vence_en    DATETIME NULL,
  usuario_id  INT UNSIGNED NULL,
  creado_en   DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_compartidos_token (token_hash),
  KEY ix_compartidos_creado (creado_en),
  KEY ix_compartidos_vence (vence_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
