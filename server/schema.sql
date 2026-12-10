-- OnWebs mail (ویرا وب آریا) — virtual mail backend for Postfix/Dovecot + webmail panels
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS domains (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
  active TINYINT(1) NOT NULL DEFAULT 1,
  max_mailboxes INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = unlimited',
  max_quota_mb INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'sum of mailbox quotas; 0 = unlimited',
  max_aliases INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = unlimited',
  default_quota_mb INT UNSIGNED NOT NULL DEFAULT 1024,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mailboxes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  domain_id INT UNSIGNED NOT NULL,
  local_part VARCHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  email VARCHAR(320) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
  password VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(128) NOT NULL DEFAULT '',
  quota_mb INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = unlimited',
  active TINYINT(1) NOT NULL DEFAULT 1,
  vacation_active TINYINT(1) NOT NULL DEFAULT 0,
  vacation_subject VARCHAR(255) NOT NULL DEFAULT '',
  vacation_body TEXT NULL,
  vacation_start DATE NULL,
  vacation_end DATE NULL,
  signature TEXT NULL,
  password_changed_at DATETIME NULL,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dom_local (domain_id, local_part),
  CONSTRAINT fk_mb_domain FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aliases (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  domain_id INT UNSIGNED NOT NULL,
  source VARCHAR(320) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
  destination TEXT CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL COMMENT 'comma separated',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_al_domain FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(190) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
  password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  role ENUM('super','domain') NOT NULL,
  domain_id INT UNSIGNED NULL,
  name VARCHAR(128) NOT NULL DEFAULT '',
  active TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ad_domain FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE RESTRICT,
  CONSTRAINT ck_role CHECK ((role='super' AND domain_id IS NULL) OR (role='domain' AND domain_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- written by Dovecot quota_clone (dict proxy) — read-only for the web app
CREATE TABLE IF NOT EXISTS quota_usage (
  username VARCHAR(320) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL PRIMARY KEY,
  bytes BIGINT NOT NULL DEFAULT 0,
  messages BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) CHARACTER SET ascii NOT NULL,
  username VARCHAR(320) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL DEFAULT '',
  kind ENUM('mail','admin') NOT NULL,
  success TINYINT(1) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_ip (ip, created_at), KEY k_user (username, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor VARCHAR(320) NOT NULL,
  role VARCHAR(16) NOT NULL,
  domain_id INT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,
  target VARCHAR(320) NOT NULL DEFAULT '',
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_dom (domain_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
