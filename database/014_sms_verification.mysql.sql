CREATE TABLE IF NOT EXISTS `staff_verified_phones` (
  id BIGINT PRIMARY KEY,
  phone_key VARCHAR(64) NOT NULL UNIQUE,
  phone_ciphertext LONGTEXT NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  verified_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `sms_code_budgets` (
  id VARCHAR(64) PRIMARY KEY,
  failures INTEGER NOT NULL DEFAULT 0 CHECK(failures>=0),
  window_start BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `sms_challenges` (
  id VARCHAR(43) PRIMARY KEY,
  purpose VARCHAR(24) NOT NULL CHECK(purpose IN ('registration','password_reset','phone_change')),
  phone_key VARCHAR(64) NOT NULL,
  phone_ciphertext LONGTEXT NOT NULL,
  email_key VARCHAR(254) NOT NULL,
  account_key VARCHAR(64) NOT NULL,
  context_hash VARCHAR(64) NOT NULL,
  code_hash VARCHAR(64) NOT NULL,
  staff_id BIGINT NULL,
  access_version INTEGER NOT NULL DEFAULT 0,
  phone_version INTEGER NOT NULL DEFAULT 0,
  epoch VARCHAR(100) NOT NULL,
  is_decoy INTEGER NOT NULL DEFAULT 0 CHECK(is_decoy IN (0,1)),
  status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','verified','superseded','expired','failed')),
  attempts INTEGER NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  verified_at DATETIME NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `sms_verification_grants` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  challenge_id VARCHAR(43) NOT NULL UNIQUE,
  purpose VARCHAR(24) NOT NULL CHECK(purpose IN ('registration','password_reset')),
  context_hash VARCHAR(64) NOT NULL,
  email_key VARCHAR(254) NOT NULL,
  phone_key VARCHAR(64) NOT NULL,
  staff_id BIGINT NULL,
  access_version INTEGER NOT NULL DEFAULT 0,
  phone_version INTEGER NOT NULL DEFAULT 0,
  epoch VARCHAR(100) NOT NULL,
  bound_signup_id BIGINT NULL,
  bound_staff_id BIGINT NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  FOREIGN KEY (`challenge_id`) REFERENCES `sms_challenges` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`bound_signup_id`) REFERENCES `staff_signups` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`bound_staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `sms_registration_phones` (
  id BIGINT PRIMARY KEY,
  grant_id BIGINT NOT NULL UNIQUE,
  staff_id BIGINT NULL UNIQUE,
  verified_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`id`) REFERENCES `staff_signups` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`grant_id`) REFERENCES `sms_verification_grants` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `sms_outbox` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  challenge_id VARCHAR(43) NOT NULL UNIQUE,
  ciphertext LONGTEXT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','attempting','sent','failed','expired','cancelled')),
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  attempt_started_at DATETIME NULL,
  finished_at DATETIME NULL,
  failure_code VARCHAR(32) NULL,
  FOREIGN KEY (`challenge_id`) REFERENCES `sms_challenges` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

