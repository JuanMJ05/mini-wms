-- Tracking history as the carrier reports it. The unique key makes a repeated sync harmless.
CREATE TABLE shipment_events (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shipment_id INT UNSIGNED NOT NULL,
  status      ENUM('label_created','in_transit','out_for_delivery','delivered') NOT NULL,
  description VARCHAR(190) NOT NULL,
  occurred_at DATETIME NOT NULL,
  UNIQUE KEY uq_shipment_events (shipment_id, occurred_at, status),
  CONSTRAINT fk_shipment_events_shipment FOREIGN KEY (shipment_id) REFERENCES shipments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
