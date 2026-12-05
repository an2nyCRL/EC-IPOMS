-- EC-IPOMS v0.5.1 additive named diner tables. Use the migration runner for upgrades.

CREATE TABLE IF NOT EXISTS `dining_rosters` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT NOT NULL UNIQUE,
  roster_required INTEGER NOT NULL DEFAULT 1 CHECK(roster_required IN (0,1)),
  registered_by BIGINT NULL,
  registered_at DATETIME NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`session_id`) REFERENCES `dining_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`registered_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `dining_diners` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT NOT NULL,
  entitlement_id BIGINT NOT NULL,
  slot_number INTEGER NOT NULL CHECK(slot_number>0),
  display_name VARCHAR(80) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'waiting' CHECK(status IN ('waiting','active','ended','cancelled')),
  start_time DATETIME NULL,
  deadline DATETIME NULL,
  end_time DATETIME NULL,
  started_by BIGINT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  UNIQUE(session_id,slot_number),
  FOREIGN KEY (`session_id`) REFERENCES `dining_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`entitlement_id`) REFERENCES `session_entitlements` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`started_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `refill_diners` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  refill_id BIGINT NOT NULL,
  diner_id BIGINT NOT NULL,
  display_name_snapshot VARCHAR(80) NOT NULL,
  package_name_snapshot VARCHAR(150) NOT NULL,
  UNIQUE(refill_id,diner_id),
  FOREIGN KEY (`refill_id`) REFERENCES `refill_requests` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`diner_id`) REFERENCES `dining_diners` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
