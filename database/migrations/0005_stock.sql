-- Current balance. Written only by StockService, in the same transaction as the movement.
-- available = on_hand - reserved.
CREATE TABLE stock (
  product_id  INT UNSIGNED NOT NULL,
  location_id INT UNSIGNED NOT NULL,
  on_hand     INT UNSIGNED NOT NULL DEFAULT 0,
  reserved    INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (product_id, location_id),
  KEY idx_stock_location (location_id),
  CONSTRAINT fk_stock_product  FOREIGN KEY (product_id)  REFERENCES products (id),
  CONSTRAINT fk_stock_location FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT chk_stock_reserved CHECK (reserved <= on_hand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
