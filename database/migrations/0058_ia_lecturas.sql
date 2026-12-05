-- 0.80.0: IA incluida (D-194…D-196). Los clientes piden la IA al master, que usa su clave de Anthropic, anota el consumo y descuenta «lecturas».
-- Las tablas se usan en la base del master (en un cliente quedan vacías, salvo el registro sin tope si tiene clave propia). Aditiva e idempotente.

-- Saldo de cada instalación ('' = la principal, sin tope). Sin fila = la instalación no tiene IA incluida.
CREATE TABLE IF NOT EXISTS ia_saldos (
  instancia      VARCHAR(190) NOT NULL,
  activo         TINYINT(1) NOT NULL DEFAULT 1,
  cupo_mensual   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'lecturas por mes (se renuevan el día 1)',
  mes            CHAR(7) NOT NULL DEFAULT '' COMMENT 'AAAA-MM del cupo usado',
  usado_mes      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'lecturas del cupo usadas en «mes»',
  extra          INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'lecturas de paquetes comprados (no vencen)',
  tope_diario    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = sin tope por día',
  actualizado_en DATETIME NULL,
  PRIMARY KEY (instancia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada pedido a la IA: lo que costó en lecturas (de qué parte del saldo salió) y en tokens y dólares.
CREATE TABLE IF NOT EXISTS ia_consumos (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  instancia      VARCHAR(190) NOT NULL DEFAULT '',
  uso            VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'función: lista_precios, conciliacion, stock_imagen…',
  usuario        VARCHAR(60) NOT NULL DEFAULT '',
  lecturas       INT UNSIGNED NOT NULL DEFAULT 0,
  de_cupo        INT UNSIGNED NOT NULL DEFAULT 0,
  de_extra       INT UNSIGNED NOT NULL DEFAULT 0,
  mes_cupo       CHAR(7) NOT NULL DEFAULT '',
  tokens_entrada INT UNSIGNED NOT NULL DEFAULT 0,
  tokens_salida  INT UNSIGNED NOT NULL DEFAULT 0,
  costo_usd      DECIMAL(10,5) NOT NULL DEFAULT 0,
  modelo         VARCHAR(60) NOT NULL DEFAULT '',
  estado         CHAR(1) NOT NULL DEFAULT 'P' COMMENT 'P en curso, O hecho, E falló (lecturas devueltas)',
  error          VARCHAR(255) NOT NULL DEFAULT '',
  creado_en      DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_ia_consumos_inst (instancia, creado_en),
  KEY ix_ia_consumos_creado (creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Paquetes de lecturas sumados a una instalación (a mano desde Administrar; más adelante, comprados con Mercado Pago).
CREATE TABLE IF NOT EXISTS ia_paquetes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  instancia   VARCHAR(190) NOT NULL,
  lecturas    INT NOT NULL,
  importe     DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'lo que se cobró, en pesos',
  nota        VARCHAR(200) NOT NULL DEFAULT '',
  origen      VARCHAR(10) NOT NULL DEFAULT 'MANUAL',
  usuario_id  INT UNSIGNED NULL,
  creado_en   DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_ia_paquetes_inst (instancia, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lista de precios del proveedor → costos (0.80.0, D-197…D-199). Lo que el usuario eligió para cada código o descripción de la lista de un proveedor,
-- para reconocerlo solo la próxima vez. La lista aplicada queda en precios_actualizaciones (se ve y se deshace en «Actualización de precios»).
CREATE TABLE IF NOT EXISTS listas_proveedor_alias (
  proveedor       VARCHAR(120) NOT NULL COMMENT 'nombre del proveedor normalizado (minúsculas, sin acentos)',
  clave           VARCHAR(200) NOT NULL COMMENT 'cod:<código de la lista> o des:<descripción normalizada>',
  articulo        VARCHAR(15) NOT NULL,
  texto_original  VARCHAR(200) NOT NULL DEFAULT '',
  usos            INT UNSIGNED NOT NULL DEFAULT 1,
  actualizado_en  DATETIME NOT NULL,
  usuario_id      INT UNSIGNED NULL,
  PRIMARY KEY (proveedor, clave),
  KEY ix_lpa_articulo (articulo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
