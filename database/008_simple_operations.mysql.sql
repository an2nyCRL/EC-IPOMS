-- Additive v0.6.0 catalog setup and private supplier receipts.
CREATE TABLE IF NOT EXISTS `catalog_setup_runs` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  source_key VARCHAR(100) NOT NULL UNIQUE,
  source_hash VARCHAR(64) NOT NULL,
  summary_json LONGTEXT NOT NULL,
  applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `supplier_name_keys` (
  name_key VARCHAR(64) PRIMARY KEY,
  supplier_id BIGINT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `purchase_receiving_details` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT NULL UNIQUE,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  request_hash VARCHAR(64) NOT NULL,
  internal_reference VARCHAR(40) NOT NULL UNIQUE,
  supplier_name_snapshot VARCHAR(100) NOT NULL DEFAULT '',
  supplier_reference VARCHAR(100) NOT NULL DEFAULT '',
  created_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`created_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `purchase_receipt_images` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT NOT NULL UNIQUE,
  original_name VARCHAR(120) NOT NULL,
  mime_type VARCHAR(32) NOT NULL CHECK(mime_type IN ('image/jpeg','image/png','image/webp')),
  byte_size INTEGER NOT NULL CHECK(byte_size>0 AND byte_size<=2097152),
  pixel_width INTEGER NOT NULL CHECK(pixel_width>0 AND pixel_width<=8192),
  pixel_height INTEGER NOT NULL CHECK(pixel_height>0 AND pixel_height<=8192),
  sha256 VARCHAR(64) NOT NULL,
  content_base64 LONGTEXT NOT NULL,
  uploaded_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`uploaded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
