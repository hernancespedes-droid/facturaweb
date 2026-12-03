-- Ingreso de stock desde la factura del proveedor (foto, imagen o PDF leídos con IA; 0.71.0, D-166, D-167). Todo aditivo.
--   stock_facturas: cada factura (o remito) cargada al stock; evita cargar dos veces la misma y agrupa sus movimientos (stock_movimientos.grupo = 'factura:<id>').
--   stock_facturas_alias: «cómo lo escribe el proveedor» (su código o su descripción, normalizado) → nuestro artículo. Se guarda al confirmar,
--   así la próxima factura del mismo proveedor reconoce sola los renglones.
CREATE TABLE IF NOT EXISTS stock_facturas (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  operacion        CHAR(32) NOT NULL COMMENT 'Contra el doble envío del formulario',
  proveedor        VARCHAR(120) NOT NULL DEFAULT '',
  cuit             VARCHAR(11) NOT NULL DEFAULT '',
  tipo             VARCHAR(3) NOT NULL DEFAULT '' COMMENT 'FC, NC, ND, REM u OTR',
  letra            VARCHAR(1) NOT NULL DEFAULT '',
  punto_venta      INT UNSIGNED NOT NULL DEFAULT 0,
  numero           INT UNSIGNED NOT NULL DEFAULT 0,
  fecha            DATE NULL,
  total            DECIMAL(15,2) NULL,
  modo             VARCHAR(7) NOT NULL DEFAULT 'INGRESO' COMMENT 'INGRESO o EGRESO (devolución al proveedor)',
  deposito_id      INT UNSIGNED NOT NULL,
  renglones        INT UNSIGNED NOT NULL DEFAULT 0,
  actualizo_costo  TINYINT(1) NOT NULL DEFAULT 0,
  usuario_id       INT UNSIGNED NULL,
  creado_en        DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_stock_facturas_operacion (operacion),
  KEY ix_stock_facturas_comprobante (cuit, punto_venta, numero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_facturas_alias (
  proveedor        VARCHAR(120) NOT NULL COMMENT 'CUIT del proveedor o, sin CUIT, su nombre normalizado',
  texto            VARCHAR(150) NOT NULL COMMENT 'Código del proveedor o descripción del renglón, normalizado',
  texto_original   VARCHAR(255) NOT NULL DEFAULT '',
  articulo         VARCHAR(15) NOT NULL,
  usos             INT UNSIGNED NOT NULL DEFAULT 1,
  actualizado_en   DATETIME NOT NULL,
  usuario_id       INT UNSIGNED NULL,
  PRIMARY KEY (proveedor, texto),
  KEY ix_stock_facturas_alias_articulo (articulo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
