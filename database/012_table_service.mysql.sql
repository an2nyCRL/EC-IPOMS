CREATE TABLE IF NOT EXISTS `table_visits` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  table_id BIGINT NOT NULL,
  active_table_id BIGINT NULL UNIQUE,
  status VARCHAR(12) NOT NULL DEFAULT 'open' CHECK(status IN ('open','closed')),
  guest_label VARCHAR(80) NOT NULL DEFAULT '',
  opened_by BIGINT NOT NULL,
  opened_at DATETIME NOT NULL,
  closed_by BIGINT NULL,
  closed_at DATETIME NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`table_id`) REFERENCES `dining_tables` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`active_table_id`) REFERENCES `dining_tables` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`opened_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`closed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `table_visit_orders` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  visit_id BIGINT NOT NULL,
  order_id BIGINT NOT NULL UNIQUE,
  linked_by BIGINT NOT NULL,
  linked_at DATETIME NOT NULL,
  FOREIGN KEY (`visit_id`) REFERENCES `table_visits` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`linked_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `order_service_plans` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT NOT NULL UNIQUE,
  first_flavors_json LONGTEXT NOT NULL,
  service_note VARCHAR(300) NOT NULL DEFAULT '',
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `kitchen_order_tickets` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT NOT NULL UNIQUE,
  status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','preparing','ready','served','cancelled')),
  created_by BIGINT NOT NULL,
  updated_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  served_at DATETIME NULL,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`created_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `menu_presentations` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  menu_item_id BIGINT NOT NULL UNIQUE,
  description VARCHAR(300) NOT NULL DEFAULT '',
  size_label VARCHAR(40) NOT NULL DEFAULT '',
  updated_by BIGINT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `payment_qr_settings` (
  id INTEGER PRIMARY KEY CHECK(id=1),
  recipient_name VARCHAR(120) NOT NULL,
  image_mime VARCHAR(32) NOT NULL,
  image_base64 LONGTEXT NOT NULL,
  sha256 VARCHAR(64) NOT NULL,
  updated_by BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`updated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
