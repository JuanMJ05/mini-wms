-- Daily totals for the dashboard chart, and per product daily totals for the product chart.
ALTER TABLE stock_movements
  ADD KEY idx_movements_created (created_at, type, on_hand_delta),
  ADD KEY idx_movements_product_created (product_id, created_at, on_hand_delta);
