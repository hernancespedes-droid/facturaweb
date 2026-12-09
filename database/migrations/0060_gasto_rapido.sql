-- Gasto rápido (0.83.0, D-214…D-217): gastos sin proveedor ni comprobante (sueldos, alquiler, servicios) en cuatro datos, con gastos fijos que se sugieren cada mes.
--   compras.proveedor_id pasa a admitir NULL solo para el gasto sin comprobante (GS) cargado sin proveedor; «a quién» es texto libre (Franco, el dueño del local).
--   conceptos_gasto.centro_id: centro de costos que se propone con el concepto. compras_pagos.medio suma M (Mercado Pago).
ALTER TABLE compras
  MODIFY proveedor_id INT UNSIGNED NULL COMMENT 'NULL = gasto rápido sin proveedor (solo tipo GS)',
  ADD COLUMN a_quien VARCHAR(80) NOT NULL DEFAULT '' COMMENT 'gasto rápido: a quién se le pagó (texto libre, sin alta de proveedor)' AFTER proveedor_id,
  ADD COLUMN gasto_fijo_id INT UNSIGNED NULL COMMENT 'gasto fijo mensual del que salió (gastos_fijos.id)' AFTER a_quien,
  ADD KEY ix_compra_fijo (gasto_fijo_id, fecha);

ALTER TABLE conceptos_gasto
  ADD COLUMN centro_id INT UNSIGNED NULL COMMENT 'centro de costos que se propone con este concepto (NULL = General)';

ALTER TABLE compras_pagos
  MODIFY medio CHAR(1) NOT NULL COMMENT 'E efectivo de la caja, T transferencia o débito del banco, M Mercado Pago, O otro';

-- Gastos que se repiten todos los meses: la pantalla de gasto rápido sugiere los que todavía no se cargaron en el mes.
CREATE TABLE IF NOT EXISTS gastos_fijos (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  concepto_id     INT UNSIGNED NOT NULL,
  centro_id       INT UNSIGNED NULL,
  proveedor_id    INT UNSIGNED NULL,
  a_quien         VARCHAR(80) NOT NULL DEFAULT '',
  detalle         VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'lo que se escribió en «¿Qué pagaste?»',
  importe         DECIMAL(14,2) NOT NULL COMMENT 'el último importe cargado (se propone el mes siguiente)',
  origen          CHAR(1) NOT NULL DEFAULT 'E' COMMENT 'de dónde sale la plata: E caja, T banco, M Mercado Pago, O otro',
  activo          TINYINT(1) NOT NULL DEFAULT 1,
  usuario_id      INT UNSIGNED NULL,
  creado_en       DATETIME NOT NULL,
  actualizado_en  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_fijo_activo (activo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
