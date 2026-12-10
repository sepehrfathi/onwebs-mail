CREATE TABLE IF NOT EXISTS api_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(64) NOT NULL UNIQUE,
  token_hash CHAR(64) NOT NULL UNIQUE,
  max_scope ENUM('super','domains') NOT NULL DEFAULT 'domains',
  domains TEXT NULL COMMENT 'comma list, only for max_scope=domains',
  active TINYINT(1) NOT NULL DEFAULT 1,
  last_used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sso_tickets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL UNIQUE,
  admin_id INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_by VARCHAR(100) NOT NULL DEFAULT '',
  KEY k_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
GRANT SELECT, UPDATE ON onwebs_mail.api_tokens TO 'mailapp'@'127.0.0.1', 'mailapp'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON onwebs_mail.sso_tickets TO 'mailapp'@'127.0.0.1', 'mailapp'@'localhost';
