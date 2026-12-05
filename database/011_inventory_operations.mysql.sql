-- Additive inventory purchasing and batch tracking. No existing balances are changed.
CREATE TABLE IF NOT EXISTS `inventory_controls` (
  inventory_id BIGINT PRIMARY KEY,
  expiry_mode VARCHAR(12) NOT NULL DEFAULT 'unreviewed' CHECK(expiry_mode IN ('unreviewed','required','none')),
  target_stock BIGINT NOT NULL DEFAULT 0 CHECK(target_stock>=0),
  preferred_supplier_id BIGINT NULL,
  lead_time_days INTEGER NOT NULL DEFAULT 0 CHECK(lead_time_days>=0 AND lead_time_days<=365),
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`preferred_supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `supplier_details` (
  supplier_id BIGINT PRIMARY KEY,
  email VARCHAR(254) NOT NULL DEFAULT '',
  contact_person VARCHAR(100) NOT NULL DEFAULT '',
  notes VARCHAR(500) NOT NULL DEFAULT '',
  record_version INTEGER NOT NULL DEFAULT 1,
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_lots` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  inventory_id BIGINT NOT NULL,
  purchase_id BIGINT NULL,
  source_key VARCHAR(190) NOT NULL UNIQUE,
  lot_code VARCHAR(100) NOT NULL DEFAULT '',
  origin VARCHAR(12) NOT NULL CHECK(origin IN ('receipt','legacy','correction','split')),
  expiry_status VARCHAR(10) NOT NULL CHECK(expiry_status IN ('dated','none','unknown')),
  expires_on DATE NULL,
  received_on DATE NULL,
  quantity_added BIGINT NOT NULL CHECK(quantity_added>0),
  quantity_remaining BIGINT NOT NULL CHECK(quantity_remaining>=0),
  unit_cost BIGINT NULL CHECK(unit_cost>=0),
  record_version INTEGER NOT NULL DEFAULT 1,
  created_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  CHECK((expiry_status='dated' AND expires_on IS NOT NULL) OR (expiry_status<>'dated' AND expires_on IS NULL)),
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`created_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_lot_movements` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  lot_id BIGINT NOT NULL,
  transaction_id BIGINT NULL,
  source_key VARCHAR(190) NOT NULL UNIQUE,
  quantity_delta BIGINT NOT NULL CHECK(quantity_delta<>0),
  balance_after BIGINT NOT NULL CHECK(balance_after>=0),
  recorded_by BIGINT NOT NULL,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`lot_id`) REFERENCES `inventory_lots` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`transaction_id`) REFERENCES `inventory_transactions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_count_reviews` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  count_id BIGINT NOT NULL UNIQUE,
  transaction_id BIGINT NULL,
  reviewed_by BIGINT NOT NULL,
  reviewed_at DATETIME NOT NULL,
  reason VARCHAR(255) NOT NULL,
  FOREIGN KEY (`count_id`) REFERENCES `inventory_counts` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`transaction_id`) REFERENCES `inventory_transactions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`reviewed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_purchase_orders` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(40) NOT NULL UNIQUE,
  supplier_id BIGINT NOT NULL,
  supplier_name_snapshot VARCHAR(100) NOT NULL,
  expected_on DATE NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','submitted','approved','ordered','partially_received','received','rejected','cancelled')),
  notes VARCHAR(500) NOT NULL DEFAULT '',
  requested_by BIGINT NOT NULL,
  requested_at DATETIME NOT NULL,
  submitted_at DATETIME NULL,
  reviewed_by BIGINT NULL,
  reviewed_at DATETIME NULL,
  review_note VARCHAR(255) NOT NULL DEFAULT '',
  ordered_by BIGINT NULL,
  ordered_at DATETIME NULL,
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  request_hash VARCHAR(64) NOT NULL,
  FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`requested_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`reviewed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`ordered_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_purchase_order_lines` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  purchase_order_id BIGINT NOT NULL,
  inventory_id BIGINT NOT NULL,
  item_name_snapshot VARCHAR(100) NOT NULL,
  unit VARCHAR(20) NOT NULL,
  quantity_ordered BIGINT NOT NULL CHECK(quantity_ordered>0),
  quantity_received BIGINT NOT NULL DEFAULT 0 CHECK(quantity_received>=0),
  unit_cost BIGINT NOT NULL CHECK(unit_cost>=0),
  UNIQUE(purchase_order_id,inventory_id),
  CHECK(quantity_received<=quantity_ordered),
  FOREIGN KEY (`purchase_order_id`) REFERENCES `inventory_purchase_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_purchase_order_events` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  purchase_order_id BIGINT NOT NULL,
  action VARCHAR(32) NOT NULL,
  notes VARCHAR(500) NOT NULL DEFAULT '',
  recorded_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`purchase_order_id`) REFERENCES `inventory_purchase_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_po_receipts` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  purchase_order_id BIGINT NOT NULL,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  request_hash VARCHAR(64) NOT NULL,
  supplier_reference VARCHAR(100) NOT NULL DEFAULT '',
  received_by BIGINT NOT NULL,
  received_at DATETIME NOT NULL,
  result_json LONGTEXT NULL,
  FOREIGN KEY (`purchase_order_id`) REFERENCES `inventory_purchase_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`received_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_po_receipt_lines` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  receipt_id BIGINT NOT NULL,
  order_line_id BIGINT NOT NULL,
  purchase_id BIGINT NOT NULL UNIQUE,
  quantity BIGINT NOT NULL CHECK(quantity>0),
  UNIQUE(receipt_id,order_line_id),
  FOREIGN KEY (`receipt_id`) REFERENCES `inventory_po_receipts` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`order_line_id`) REFERENCES `inventory_purchase_order_lines` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
