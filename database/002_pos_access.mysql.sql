-- Migration 002: additive, no data reset. Apply through bin/console.php migrate.
CREATE TABLE IF NOT EXISTS `pos_terminals` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  label VARCHAR(100) NOT NULL,
  enrolled_by BIGINT NOT NULL,
  epoch VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  FOREIGN KEY (`enrolled_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `pos_credentials` (
  id BIGINT PRIMARY KEY,
  pin_hash VARCHAR(255) NOT NULL,
  pin_version INTEGER NOT NULL DEFAULT 1,
  enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `pos_sessions` (
  id BIGINT PRIMARY KEY,
  terminal_id BIGINT NOT NULL,
  pin_version INTEGER NOT NULL,
  FOREIGN KEY (`id`) REFERENCES `authentication_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`terminal_id`) REFERENCES `pos_terminals` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

