-- Facturación masiva: reconocer al cliente por el nombre que usa la planilla del cliente (0.68.0, D-161, D-162).
--   prefacturas_alias: «cómo lo escriben en la planilla» (normalizado) → código de cliente. Se guarda al confirmar la grilla de revisión,
--   así el mes siguiente «Nuevo chacho» o «26 TW» se reconocen solos aunque la razón social sea otra. Todo aditivo.
CREATE TABLE IF NOT EXISTS prefacturas_alias (
  texto           VARCHAR(150) NOT NULL COMMENT 'Lo que dice la planilla, normalizado (minúsculas, sin acentos ni signos)',
  texto_original  VARCHAR(150) NOT NULL DEFAULT '',
  cliente         INT UNSIGNED NOT NULL,
  usos            INT UNSIGNED NOT NULL DEFAULT 1,
  actualizado_en  DATETIME NOT NULL,
  usuario_id      INT UNSIGNED NULL,
  PRIMARY KEY (texto),
  KEY ix_prefacturas_alias_cliente (cliente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
