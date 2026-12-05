-- Additive v0.5 catalog and paid-cohort extensions. Apply with Migrator.
-- The reviewed menu is imported separately through an explicit owner preview.

CREATE TABLE IF NOT EXISTS `menu_categories` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  parent_id BIGINT NULL,
  code VARCHAR(100) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'active',
  sort_order INTEGER NOT NULL DEFAULT 0,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`parent_id`) REFERENCES `menu_categories` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `menu_item_profiles` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  menu_item_id BIGINT NOT NULL UNIQUE,
  source_code VARCHAR(100) NULL UNIQUE,
  category_id BIGINT NOT NULL,
  serving VARCHAR(16) NOT NULL DEFAULT 'unspecified' CHECK(serving IN ('solo','group','pitcher','unspecified')),
  temperature VARCHAR(16) NOT NULL DEFAULT 'unspecified' CHECK(temperature IN ('hot','cold','unspecified')),
  flavor_family VARCHAR(16) NULL CHECK(flavor_family IN ('wing','fries')),
  max_flavors INTEGER NOT NULL DEFAULT 0 CHECK(max_flavors>=0),
  wing_pieces INTEGER NOT NULL DEFAULT 0 CHECK(wing_pieces>=0),
  chicken_pieces INTEGER NOT NULL DEFAULT 0 CHECK(chicken_pieces>=0),
  student_rate INTEGER NOT NULL DEFAULT 0 CHECK(student_rate IN (0,1)),
  regular_menu_item_id BIGINT NULL,
  includes_rice INTEGER NOT NULL DEFAULT 0 CHECK(includes_rice IN (0,1)),
  includes_drinks INTEGER NOT NULL DEFAULT 0 CHECK(includes_drinks IN (0,1)),
  includes_fries INTEGER NOT NULL DEFAULT 0 CHECK(includes_fries IN (0,1)),
  recipe_status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(recipe_status IN ('pending','partial','confirmed')),
  recipe_notes VARCHAR(500) NOT NULL DEFAULT '',
  source_note VARCHAR(500) NOT NULL DEFAULT '',
  FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`category_id`) REFERENCES `menu_categories` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`regular_menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `flavor_profiles` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  flavor_id BIGINT NOT NULL UNIQUE,
  family VARCHAR(16) NOT NULL CHECK(family IN ('wing','heat','fries')),
  display_name VARCHAR(100) NOT NULL DEFAULT '',
  source_code VARCHAR(100) NULL UNIQUE,
  recipe_notes VARCHAR(500) NOT NULL DEFAULT '',
  FOREIGN KEY (`flavor_id`) REFERENCES `flavors` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `order_item_profiles` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_item_id BIGINT NOT NULL UNIQUE,
  student_rate INTEGER NOT NULL DEFAULT 0 CHECK(student_rate IN (0,1)),
  regular_menu_item_id BIGINT NULL,
  regular_unit_price BIGINT NOT NULL CHECK(regular_unit_price>=0),
  includes_rice INTEGER NOT NULL DEFAULT 0 CHECK(includes_rice IN (0,1)),
  includes_drinks INTEGER NOT NULL DEFAULT 0 CHECK(includes_drinks IN (0,1)),
  includes_fries INTEGER NOT NULL DEFAULT 0 CHECK(includes_fries IN (0,1)),
  flavor_id BIGINT NULL,
  option_label VARCHAR(150) NOT NULL DEFAULT '',
  option_snapshot LONGTEXT NOT NULL,
  FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`regular_menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`flavor_id`) REFERENCES `flavors` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `session_entitlements` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT NOT NULL,
  order_item_id BIGINT NOT NULL UNIQUE,
  menu_item_id BIGINT NOT NULL,
  package_name VARCHAR(150) NOT NULL,
  participants INTEGER NOT NULL CHECK(participants>0),
  student_rate INTEGER NOT NULL DEFAULT 0 CHECK(student_rate IN (0,1)),
  includes_rice INTEGER NOT NULL DEFAULT 0 CHECK(includes_rice IN (0,1)),
  includes_drinks INTEGER NOT NULL DEFAULT 0 CHECK(includes_drinks IN (0,1)),
  includes_fries INTEGER NOT NULL DEFAULT 0 CHECK(includes_fries IN (0,1)),
  unit_price BIGINT NOT NULL CHECK(unit_price>=0),
  entitlement_snapshot LONGTEXT NOT NULL,
  FOREIGN KEY (`session_id`) REFERENCES `dining_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `service_portions` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  service_kind VARCHAR(16) NOT NULL UNIQUE CHECK(service_kind IN ('rice','drinks','fries')),
  portion_label VARCHAR(100) NOT NULL DEFAULT '',
  status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','confirmed','inactive')),
  recipe_notes VARCHAR(500) NOT NULL DEFAULT '',
  record_version INTEGER NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `service_stock_mappings` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  portion_id BIGINT NOT NULL,
  inventory_id BIGINT NOT NULL,
  quantity_per_portion BIGINT NOT NULL CHECK(quantity_per_portion>0),
  status VARCHAR(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','inactive')),
  record_version INTEGER NOT NULL DEFAULT 1,
  UNIQUE(portion_id,inventory_id),
  FOREIGN KEY (`portion_id`) REFERENCES `service_portions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `refill_service_details` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  refill_id BIGINT NOT NULL UNIQUE,
  service_kind VARCHAR(16) NOT NULL CHECK(service_kind IN ('wings','rice','drinks','fries')),
  quantity INTEGER NOT NULL CHECK(quantity>0),
  flavor_id BIGINT NULL,
  portion_id BIGINT NULL,
  portion_version INTEGER NULL,
  portion_label VARCHAR(100) NOT NULL DEFAULT '',
  recipe_snapshot LONGTEXT NULL,
  FOREIGN KEY (`refill_id`) REFERENCES `refill_requests` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`flavor_id`) REFERENCES `flavors` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`portion_id`) REFERENCES `service_portions` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `catalog_imports` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  source_key VARCHAR(100) NOT NULL UNIQUE,
  source_hash VARCHAR(64) NOT NULL,
  plan_hash VARCHAR(64) NOT NULL,
  applied_by BIGINT NOT NULL,
  applied_at DATETIME NOT NULL,
  summary_json LONGTEXT NOT NULL,
  FOREIGN KEY (`applied_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
