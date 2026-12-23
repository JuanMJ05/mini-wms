-- Webhook ids are opaque: two that differ only in case are different deliveries.
ALTER TABLE webhook_events
  MODIFY webhook_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;
