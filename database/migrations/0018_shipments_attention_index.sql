-- For the shipments that need attention: not delivered and nothing scheduled.
ALTER TABLE shipments ADD KEY idx_shipments_attention (delivered_at, next_sync_at, id);
