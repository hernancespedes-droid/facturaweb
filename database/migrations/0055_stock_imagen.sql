-- 0.76.0: Cargar stock desde una imagen (módulo stock_imagen, D-185…D-188). Aditiva e idempotente.
-- Lo que eligió el usuario para un código o una descripción leídos (se propone la próxima vez, D-186).
CREATE TABLE IF NOT EXISTS stock_imagen_alias (
  clave          VARCHAR(150) NOT NULL COMMENT 'cod:<código leído> o des:<descripción normalizada>',
  texto_original VARCHAR(150) NOT NULL DEFAULT '',
  articulo       VARCHAR(15) NOT NULL,
  usos           INT UNSIGNED NOT NULL DEFAULT 1,
  actualizado_en DATETIME NOT NULL,
  usuario_id     INT UNSIGNED NULL,
  PRIMARY KEY (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada carga grabada (los movimientos de stock llevan origen IMAGEN y el mismo grupo).
CREATE TABLE IF NOT EXISTS stock_cargas_imagen (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre      VARCHAR(150) NOT NULL DEFAULT '',
  modo        VARCHAR(10) NOT NULL COMMENT 'INGRESO o CONTEO',
  deposito_id INT UNSIGNED NOT NULL,
  motivo      VARCHAR(200) NOT NULL DEFAULT '',
  renglones   INT UNSIGNED NOT NULL DEFAULT 0,
  grupo       CHAR(32) NOT NULL,
  subida_id   INT UNSIGNED NULL COMMENT 'compras_subidas.id si vino de «Subir facturas de compra»',
  usuario_id  INT UNSIGNED NULL,
  creado_en   DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_scimg_subida (subida_id),
  KEY ix_scimg_creado (creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
