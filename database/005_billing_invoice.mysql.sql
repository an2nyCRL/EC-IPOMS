-- EC-IPOMS v0.5 additive billing schema. Use the tracked migrator for upgrades.

CREATE TABLE IF NOT EXISTS `billing_settings` (
  id BIGINT PRIMARY KEY,
  payload LONGTEXT NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  CHECK(id=1),
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `invoice_sequences` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  prefix VARCHAR(24) NOT NULL UNIQUE,
  mode VARCHAR(12) NOT NULL,
  first_number BIGINT NOT NULL CHECK(first_number>0),
  next_number BIGINT NOT NULL CHECK(next_number>0),
  last_number BIGINT NOT NULL,
  padding INTEGER NOT NULL,
  created_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  CHECK(last_number>=first_number),
  CHECK(padding>=1 AND padding<=10),
  FOREIGN KEY (`created_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `invoice_buyers` (
  order_id BIGINT PRIMARY KEY,
  buyer_ciphertext LONGTEXT NOT NULL,
  recorded_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
