-- The records of the simulated carrier, standing in for the systems of a real one. Only FakeCarrier
-- uses this table, so it has no foreign key to the shipments.
CREATE TABLE carrier_parcels (
  tracking_number VARCHAR(40) NOT NULL PRIMARY KEY,
  created_at      DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
