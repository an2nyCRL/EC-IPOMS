-- EC-IPOMS v0.4.0 additive schema reference. Apply upgrades with bin/console.php migrate.
-- The migrator also ends old sessions and pending approvals once; all records are retained.

CREATE TABLE IF NOT EXISTS `inventory_counts` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  inventory_id BIGINT NOT NULL,
  inventory_version INTEGER NOT NULL,
  expected_stock BIGINT NOT NULL CHECK(expected_stock>=0),
  counted_stock BIGINT NOT NULL CHECK(counted_stock>=0),
  variance BIGINT NOT NULL,
  notes VARCHAR(255) NOT NULL DEFAULT '',
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  recorded_by BIGINT NOT NULL,
  counted_at DATETIME NOT NULL,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
