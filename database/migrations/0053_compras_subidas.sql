-- Subir facturas de compra (0.74.0, D-172…D-174): bandeja de fotos y PDF de facturas de proveedores que sube cualquiera con el permiso compras.subir
-- (por ejemplo, el empleado que recibe la mercadería). La IA las lee (si la instalación tiene la sección «ia») y quien tiene compras.cargar
-- las pasa a compras revisando lo leído; el archivo queda como adjunto de la compra. Todo aditivo.
--   estado: P pendiente de leer · L leída · E no se pudo leer · C cargada como compra · D descartada
--   lectura: JSON con lo que leyó la IA (proveedor, comprobante, importes por alícuota, percepciones y renglones; los renglones los usará «stock desde una imagen»)
CREATE TABLE IF NOT EXISTS compras_subidas (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre       VARCHAR(120) NOT NULL,
  mime         VARCHAR(60) NOT NULL,
  tamano       INT UNSIGNED NOT NULL,
  contenido    MEDIUMBLOB NOT NULL,
  hash         CHAR(64) NOT NULL COMMENT 'sha256 del archivo: avisa si se sube dos veces',
  estado       CHAR(1) NOT NULL DEFAULT 'P',
  lectura      MEDIUMTEXT NULL,
  error        VARCHAR(255) NOT NULL DEFAULT '',
  nota         VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'lo que escribió quien la subió',
  compra_id    INT UNSIGNED NULL,
  usuario_id   INT UNSIGNED NULL,
  creado_en    DATETIME NOT NULL,
  leido_en     DATETIME NULL,
  cerrado_por  INT UNSIGNED NULL,
  cerrado_en   DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_csub_estado (estado, creado_en),
  KEY ix_csub_hash (hash),
  KEY ix_csub_compra (compra_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permisos (codigo, modulo, descripcion) VALUES
  ('compras.subir', 'compras', 'Compras: subir fotos o PDF de facturas de proveedores para que las carguen');
INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
  SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'compras.subir' WHERE r.es_admin = 1 OR r.es_master = 1;
