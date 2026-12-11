-- Cobros de Mercado Pago a deudores con IA (0.86.0, entrega 2, D-224…D-226): cuando las reglas no alcanzan, alguien toca «Preguntarle a la IA»
-- y la IA propone el cliente y las facturas. Se guarda la respuesta para no volver a gastar lecturas al recargar la bandeja.
--   mp_ia_propuestas: una por ingreso (la última que se pidió). cliente NULL = la IA tampoco sabe de quién es.
--   mp_asignaciones.confianza suma el valor 'I' = se confirmó lo que propuso la IA (la columna es CHAR(1): no hace falta cambiarla).
CREATE TABLE IF NOT EXISTS mp_ia_propuestas (
  ingreso_id     INT UNSIGNED NOT NULL COMMENT 'mp_ingresos.id',
  cliente        INT NULL COMMENT 'clientes.codigo que propone la IA (NULL = no sabe)',
  confianza      CHAR(1) NOT NULL DEFAULT 'B' COMMENT 'A alta, M media, B baja (la que dice la IA; nunca se asigna sola)',
  imputar        TEXT NULL COMMENT 'JSON ctact.fe_clave => importe a cancelar',
  motivo         VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'por qué lo propone, en palabras de la IA',
  lecturas       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'lecturas de IA que se gastaron',
  usuario_id     INT UNSIGNED NULL,
  creado_en      DATETIME NOT NULL,
  PRIMARY KEY (ingreso_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
