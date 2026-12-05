-- Additive manual inventory, usage audit and manual menu availability.
CREATE TABLE IF NOT EXISTS `inventory_usage_entries` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  inventory_id BIGINT NOT NULL,
  inventory_version INTEGER NOT NULL,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  request_hash VARCHAR(64) NOT NULL,
  kind VARCHAR(12) NOT NULL CHECK(kind IN ('usage','waste')),
  quantity BIGINT NOT NULL CHECK(quantity>0),
  reason VARCHAR(255) NOT NULL,
  balance_after BIGINT NULL CHECK(balance_after>=0),
  result_version INTEGER NULL,
  recorded_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_item_setup` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  inventory_id BIGINT NOT NULL UNIQUE,
  source_key VARCHAR(100) NOT NULL,
  source_code VARCHAR(100) NOT NULL UNIQUE,
  origin VARCHAR(20) NOT NULL CHECK(origin IN ('suggested','matched_existing','legacy_sample')),
  note VARCHAR(500) NOT NULL,
  reviewed_by BIGINT NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`reviewed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `menu_availability_notes` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  menu_item_id BIGINT NOT NULL UNIQUE,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  changed_by BIGINT NOT NULL,
  changed_at DATETIME NOT NULL,
  FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`changed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
