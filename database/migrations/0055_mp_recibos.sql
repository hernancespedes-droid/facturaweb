-- Recibos con Mercado Pago (0.76.0, D-185): un cobro de Mercado Pago puede ser de una venta (origen '' o 'kiosco') o de un recibo de cuenta corriente (origen 'recibo').
--   El recibo, igual que la venta, NO se emite hasta que Mercado Pago confirma la acreditación; recibo_id = cobra.id del recibo emitido.
ALTER TABLE mp_cobros
  ADD COLUMN recibo_id INT UNSIGNED NULL COMMENT 'cobra.id del recibo emitido (cobros de origen recibo)' AFTER comprobante_id;
