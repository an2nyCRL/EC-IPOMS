CREATE TABLE IF NOT EXISTS `staff_signups` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(254) NOT NULL,
  email_key VARCHAR(254) NOT NULL UNIQUE,
  full_name VARCHAR(100) NOT NULL,
  username VARCHAR(50) NOT NULL UNIQUE,
  requested_role VARCHAR(24) NOT NULL,
  owner_claim INTEGER NOT NULL DEFAULT 0 CHECK(owner_claim IN (0,1)),
  status VARCHAR(24) NOT NULL DEFAULT 'email_pending' CHECK(status IN ('email_pending','awaiting_approval','approved','rejected')),
  staff_id BIGINT NULL UNIQUE,
  reviewed_by BIGINT NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`reviewed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `account_links` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  purpose VARCHAR(40) NOT NULL,
  recipient VARCHAR(254) NOT NULL,
  staff_id BIGINT NULL,
  signup_id BIGINT NULL,
  access_version INTEGER NOT NULL DEFAULT 0,
  epoch VARCHAR(100) NOT NULL,
  payload LONGTEXT NOT NULL,
  expires_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`signup_id`) REFERENCES `staff_signups` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `staff_profiles` (
  id BIGINT PRIMARY KEY,
  contact_ciphertext LONGTEXT NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
