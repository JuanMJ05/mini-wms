-- Where each reserved quantity comes from, so picking takes exactly what was reserved.
CREATE TABLE order_allocations (
  order_line_id INT UNSIGNED NOT NULL,
  location_id   INT UNSIGNED NOT NULL,
  quantity      INT UNSIGNED NOT NULL,
  PRIMARY KEY (order_line_id, location_id),
  KEY idx_order_allocations_location (location_id),
  CONSTRAINT fk_allocations_line     FOREIGN KEY (order_line_id) REFERENCES order_lines (id),
  CONSTRAINT fk_allocations_location FOREIGN KEY (location_id)   REFERENCES locations (id),
  CONSTRAINT chk_allocations_quantity CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
