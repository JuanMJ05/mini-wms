-- Incoming webhooks as received. error never holds personal data.
CREATE TABLE webhook_events (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source       ENUM('shopify') NOT NULL,
  topic        VARCHAR(64)  NOT NULL,
  webhook_id   VARCHAR(64)  NOT NULL,
  shop_domain  VARCHAR(190) NOT NULL,
  payload      MEDIUMTEXT   NOT NULL,
  status       ENUM('received','processed','failed') NOT NULL,
  order_id     INT UNSIGNED NULL,
  error        VARCHAR(255) NULL,
  received_at  DATETIME NOT NULL,
  processed_at DATETIME NULL,
  UNIQUE KEY uq_webhook_events_delivery (source, webhook_id),
  CONSTRAINT fk_webhook_events_order FOREIGN KEY (order_id) REFERENCES orders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
