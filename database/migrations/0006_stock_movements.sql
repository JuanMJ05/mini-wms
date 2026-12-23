-- Append-only ledger. For every (product, location): stock.on_hand = SUM(on_hand_delta)
-- and stock.reserved = SUM(reserved_delta).
--   receive : on_hand +q          adjust : on_hand +q or -q (reason required)
--   transfer: two rows, -q at the source and +q at the destination, each naming the other location
--   reserve : reserved +q         pick   : on_hand -q, reserved -q
CREATE TABLE stock_movements (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id          INT UNSIGNED NOT NULL,
  location_id         INT UNSIGNED NOT NULL,
  type                ENUM('receive','adjust','transfer','reserve','pick') NOT NULL,
  on_hand_delta       INT NOT NULL DEFAULT 0,
  reserved_delta      INT NOT NULL DEFAULT 0,
  counter_location_id INT UNSIGNED NULL,
  order_id            INT UNSIGNED NULL,   -- reserve and pick only; the foreign key arrives with the orders table
  reason              VARCHAR(255) NULL,
  user_id             INT UNSIGNED NULL,   -- NULL means the system (webhook, cron)
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_movements_product  (product_id, id),
  KEY idx_movements_location (location_id, id),
  KEY idx_movements_order    (order_id),
  KEY idx_movements_type     (type, id),
  CONSTRAINT fk_movements_product  FOREIGN KEY (product_id)  REFERENCES products (id),
  CONSTRAINT fk_movements_location FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT fk_movements_counter  FOREIGN KEY (counter_location_id) REFERENCES locations (id),
  CONSTRAINT fk_movements_user     FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
