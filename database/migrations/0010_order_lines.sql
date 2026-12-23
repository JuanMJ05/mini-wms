-- One line per product and order. sku and name are copies taken when the order was created.
CREATE TABLE order_lines (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id         INT UNSIGNED NOT NULL,
  product_id       INT UNSIGNED NOT NULL,
  sku              VARCHAR(64)  NOT NULL,
  name             VARCHAR(190) NOT NULL,
  quantity         INT UNSIGNED NOT NULL,
  unit_price_cents INT UNSIGNED NOT NULL,
  line_total_cents BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_order_lines_product (order_id, product_id),
  CONSTRAINT fk_order_lines_order   FOREIGN KEY (order_id)   REFERENCES orders (id),
  CONSTRAINT fk_order_lines_product FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT chk_order_lines_quantity CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
