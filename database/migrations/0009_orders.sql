-- The number is derived from the id, so it is NULL only inside the transaction that creates the order.
-- customer_name and ship_* are copies taken when the order was created.
CREATE TABLE orders (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  number           VARCHAR(20) NULL,
  customer_id      INT UNSIGNED NOT NULL,
  status           ENUM('new','on_hold','reserved','picked','shipped') NOT NULL,
  source           ENUM('manual','shopify') NOT NULL,
  external_id      BIGINT UNSIGNED NULL,
  customer_name    VARCHAR(190) NOT NULL,
  ship_line1       VARCHAR(190) NULL,
  ship_line2       VARCHAR(190) NULL,
  ship_city        VARCHAR(100) NULL,
  ship_region      VARCHAR(100) NULL,
  ship_postal_code VARCHAR(20)  NULL,
  ship_country     CHAR(2)      NULL,
  total_cents      BIGINT UNSIGNED NOT NULL,
  note             VARCHAR(500) NULL,
  created_by       INT UNSIGNED NULL,   -- NULL means the system (webhook)
  created_at       DATETIME NOT NULL,
  updated_at       DATETIME NOT NULL,
  reserved_at      DATETIME NULL,
  picked_at        DATETIME NULL,
  shipped_at       DATETIME NULL,
  UNIQUE KEY uq_orders_number (number),
  UNIQUE KEY uq_orders_external (source, external_id),
  KEY idx_orders_status (status, id),
  KEY idx_orders_customer (customer_id, id),
  KEY idx_orders_customer_name (customer_name),
  CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id),
  CONSTRAINT fk_orders_user     FOREIGN KEY (created_by)  REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
