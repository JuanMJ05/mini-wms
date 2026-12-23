-- Failed logins, plus any still being checked. throttle_key = HMAC-SHA256(app key, "ip:<addr>" | "email:<addr>"),
-- so the rate limiter stores no raw IP or email.
CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  throttle_key CHAR(64) NOT NULL,
  attempted_at DATETIME NOT NULL,
  KEY idx_login_attempts_key_time (throttle_key, attempted_at),
  KEY idx_login_attempts_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
