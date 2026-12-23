ALTER TABLE stock_movements
  ADD CONSTRAINT fk_movements_order FOREIGN KEY (order_id) REFERENCES orders (id);
