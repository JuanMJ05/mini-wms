CREATE TABLE customers (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(190) NOT NULL,
  email               VARCHAR(190) NULL,
  phone               VARCHAR(40)  NULL,
  address_line1       VARCHAR(190) NULL,
  address_line2       VARCHAR(190) NULL,
  city                VARCHAR(100) NULL,
  region              VARCHAR(100) NULL,
  postal_code         VARCHAR(20)  NULL,
  country_code        CHAR(2)      NULL,
  shopify_customer_id BIGINT UNSIGNED NULL,
  created_at          DATETIME NOT NULL,
  updated_at          DATETIME NOT NULL,
  UNIQUE KEY uq_customers_shopify (shopify_customer_id),
  KEY idx_customers_name (name),
  KEY idx_customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
