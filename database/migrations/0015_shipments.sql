-- One shipment per order. next_sync_at is when the tracking is read again: NULL once the parcel is
-- delivered, or when the sync gave up and someone has to look. last_error never holds personal data.
CREATE TABLE shipments (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id        INT UNSIGNED NOT NULL,
  carrier         VARCHAR(20)  NOT NULL,
  tracking_number VARCHAR(40)  NOT NULL,
  status          ENUM('label_created','in_transit','out_for_delivery','delivered') NOT NULL,
  created_at      DATETIME NOT NULL,
  delivered_at    DATETIME NULL,
  last_synced_at  DATETIME NULL,
  sync_attempts   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_sync_at    DATETIME NULL,
  last_error      VARCHAR(255) NULL,
  UNIQUE KEY uq_shipments_order (order_id),
  UNIQUE KEY uq_shipments_tracking (tracking_number),
  KEY idx_shipments_due (next_sync_at, id),
  KEY idx_shipments_pending (delivered_at, id),
  KEY idx_shipments_status (status, id),
  CONSTRAINT fk_shipments_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
