-- Créditos personales, entrega A (0.75.0, D-175…D-184): venta en cuotas con financiación propia del comercio.
--   creditos_planes: los planes que ofrece el comercio (frecuencia, cuotas, método de cálculo, anticipo, montos, garante).
--   creditos: cada crédito otorgado (sale de una factura o un presupuesto con la forma de pago «Crédito personal»).
--   creditos_cuotas: el plan de pagos (capital + interés de cada cuota); cada cuota es además una fila de ctact (tico 6) que se cobra con el recibo de siempre.
--   creditos_garantes: garantes de cada crédito (clientes del sistema).
--   ctact.credito_id / ctact.cuota: de qué crédito es la fila (cuotas tico 6; «pasa a cuotas» tico 11, que cancela la deuda del comprobante).
--   clientes.limite_creditos / ingreso_mensual: el límite de crédito personal (NULL = el de la configuración) y el ingreso declarado.
-- Todo aditivo.
CREATE TABLE IF NOT EXISTS creditos_planes (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre              VARCHAR(60) NOT NULL,
  frecuencia          VARCHAR(10) NOT NULL DEFAULT 'mensual' COMMENT 'diaria | semanal | quincenal | mensual',
  cuotas              SMALLINT UNSIGNED NOT NULL,
  metodo              VARCHAR(12) NOT NULL DEFAULT 'coeficiente' COMMENT 'coeficiente | directo | frances | manual',
  coeficiente         DECIMAL(9,4) NULL COMMENT 'Método coeficiente: total = capital × coeficiente',
  tasa                DECIMAL(9,4) NULL COMMENT 'Directo: % por mes sobre el capital. Francés: TNA %',
  anticipo_minimo     DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '% mínimo del precio de contado que se paga al comprar',
  monto_minimo        DECIMAL(14,2) NULL,
  monto_maximo        DECIMAL(14,2) NULL,
  exige_garante       TINYINT(1) NOT NULL DEFAULT 0,
  garante_desde       DECIMAL(14,2) NULL COMMENT 'Con exige_garante: desde qué monto financiado (NULL = siempre)',
  activo              TINYINT(1) NOT NULL DEFAULT 1,
  orden               SMALLINT NOT NULL DEFAULT 0,
  creado_en           DATETIME NOT NULL,
  actualizado_en      DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_creditos_planes_activo (activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS creditos (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Es el número del crédito',
  cliente             INT UNSIGNED NOT NULL,
  subdiario_id        INT UNSIGNED NULL COMMENT 'Comprobante de la venta (factura o presupuesto)',
  ctact_origen        INT UNSIGNED NULL COMMENT 'Fila de ctact de la venta que pasó a cuotas',
  fecha               DATE NOT NULL,
  plan_id             INT UNSIGNED NULL,
  plan_nombre         VARCHAR(60) NOT NULL DEFAULT '',
  metodo              VARCHAR(12) NOT NULL,
  frecuencia          VARCHAR(10) NOT NULL,
  cuotas              SMALLINT UNSIGNED NOT NULL,
  contado             DECIMAL(14,2) NOT NULL COMMENT 'Precio de contado de la venta',
  anticipo            DECIMAL(14,2) NOT NULL DEFAULT 0,
  capital             DECIMAL(14,2) NOT NULL COMMENT 'Monto financiado (contado - anticipo)',
  interes             DECIMAL(14,2) NOT NULL COMMENT 'Total de intereses (con IVA si la venta lo lleva)',
  total               DECIMAL(14,2) NOT NULL COMMENT 'Suma de las cuotas',
  valor_cuota         DECIMAL(14,2) NOT NULL,
  coeficiente         DECIMAL(9,4) NULL,
  tasa                DECIMAL(9,4) NULL,
  tasa_periodo        DECIMAL(12,8) NOT NULL DEFAULT 0 COMMENT 'Tasa implícita por período (sin IVA)',
  tna                 DECIMAL(10,2) NOT NULL DEFAULT 0,
  tea                 DECIMAL(10,2) NOT NULL DEFAULT 0,
  cft                 DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'Costo financiero total efectivo anual, con IVA',
  iva_interes         DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT 'Alícuota de IVA de los intereses (0 si no lleva)',
  reparto             VARCHAR(8) NOT NULL DEFAULT 'frances' COMMENT 'Cómo se reparte el interés entre las cuotas: frances | lineal',
  primer_vencimiento  DATE NOT NULL,
  estado              VARCHAR(10) NOT NULL DEFAULT 'vigente' COMMENT 'vigente | cancelado | anulado',
  limite              DECIMAL(14,2) NULL COMMENT 'Límite del cliente al otorgarlo',
  disponible          DECIMAL(14,2) NULL COMMENT 'Disponible antes de otorgarlo',
  autorizo_excede     INT UNSIGNED NULL COMMENT 'Usuario que autorizó pasarse del límite',
  usuario_id          INT UNSIGNED NULL,
  creado_en           DATETIME NOT NULL,
  observaciones       VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_creditos_cliente (cliente, estado),
  KEY ix_creditos_subdiario (subdiario_id),
  KEY ix_creditos_fecha (fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS creditos_cuotas (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  credito_id          INT UNSIGNED NOT NULL,
  numero              SMALLINT UNSIGNED NOT NULL,
  vencimiento         DATE NOT NULL,
  capital             DECIMAL(14,2) NOT NULL,
  interes             DECIMAL(14,2) NOT NULL,
  total               DECIMAL(14,2) NOT NULL,
  ctact_id            INT UNSIGNED NULL COMMENT 'La fila de ctact de la cuota (su saldo es lo que falta pagar)',
  PRIMARY KEY (id),
  UNIQUE KEY ux_creditos_cuotas (credito_id, numero),
  KEY ix_creditos_cuotas_vto (vencimiento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS creditos_garantes (
  credito_id          INT UNSIGNED NOT NULL,
  cliente             INT UNSIGNED NOT NULL,
  orden               TINYINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (credito_id, cliente),
  KEY ix_creditos_garantes_cliente (cliente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ctact
  ADD COLUMN credito_id INT UNSIGNED NULL COMMENT 'Créditos personales: crédito de la cuota (tico 6) o del pase a cuotas (tico 11)',
  ADD COLUMN cuota SMALLINT UNSIGNED NULL COMMENT 'Número de cuota (tico 6)',
  ADD KEY ix_ctact_credito (credito_id);

ALTER TABLE clientes
  ADD COLUMN limite_creditos DECIMAL(14,2) NULL COMMENT 'Límite de crédito personal (NULL = el de Créditos → Configuración)',
  ADD COLUMN ingreso_mensual DECIMAL(14,2) NULL COMMENT 'Ingreso mensual declarado (límite por capacidad de cuota)';

INSERT IGNORE INTO permisos (codigo, modulo, descripcion) VALUES
  ('creditos.ver', 'creditos', 'Créditos personales: ver créditos, cuotas, simulador y límites'),
  ('creditos.otorgar', 'creditos', 'Créditos personales: vender en cuotas (forma de pago «Crédito personal»)'),
  ('creditos.exceder', 'creditos', 'Créditos personales: autorizar pasarse del límite de crédito del cliente'),
  ('creditos.cuota_manual', 'creditos', 'Créditos personales: pactar el valor de la cuota a mano'),
  ('creditos.configurar', 'creditos', 'Créditos personales: planes, límites y configuración');
INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
  SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo IN ('creditos.ver', 'creditos.otorgar', 'creditos.exceder', 'creditos.cuota_manual', 'creditos.configurar')
   WHERE r.es_admin = 1 OR r.es_master = 1;
