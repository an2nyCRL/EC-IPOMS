CREATE TABLE IF NOT EXISTS `roles` (
  id INTEGER PRIMARY KEY,
  code VARCHAR(24) NOT NULL UNIQUE,
  name VARCHAR(64) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `staff` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  role_id INTEGER NOT NULL,
  full_name VARCHAR(100) NOT NULL,
  username VARCHAR(50) NOT NULL UNIQUE,
  email VARCHAR(254) NOT NULL,
  email_key VARCHAR(254) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','inactive','rejected')),
  is_owner INTEGER NOT NULL DEFAULT 0 CHECK(is_owner IN (0,1)),
  email_verified_at DATETIME NULL,
  security_ready_at DATETIME NULL,
  quarantine_until DATETIME NULL,
  access_version INTEGER NOT NULL DEFAULT 1,
  record_version INTEGER NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `system_state` (
  id INTEGER PRIMARY KEY,
  bootstrap_complete INTEGER NOT NULL DEFAULT 0,
  audit_hash VARCHAR(64) NOT NULL,
  audit_sequence BIGINT NOT NULL DEFAULT 0,
  last_export_at DATETIME NULL,
  epoch VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `bootstrap_consents` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  staff_id BIGINT NOT NULL UNIQUE,
  access_version INTEGER NOT NULL,
  manifest_hash VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `invitations` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  email VARCHAR(254) NOT NULL,
  email_key VARCHAR(254) NOT NULL,
  role_id INTEGER NOT NULL,
  is_owner INTEGER NOT NULL DEFAULT 0,
  invited_by BIGINT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'invited',
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`invited_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `registration_requests` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  invitation_id BIGINT NOT NULL UNIQUE,
  full_name VARCHAR(100) NOT NULL,
  username VARCHAR(50) NOT NULL,
  email VARCHAR(254) NOT NULL,
  requested_role_id INTEGER NOT NULL,
  created_staff_id BIGINT NULL UNIQUE,
  context_hash VARCHAR(64) NOT NULL,
  email_verified_at DATETIME NULL,
  request_status VARCHAR(24) NOT NULL DEFAULT 'email_pending',
  reviewed_by BIGINT NULL,
  reviewed_at DATETIME NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`invitation_id`) REFERENCES `invitations` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`requested_role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`created_staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`reviewed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `authenticators` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  staff_id BIGINT NOT NULL,
  kind VARCHAR(12) NOT NULL CHECK(kind IN ('totp','webauthn')),
  label VARCHAR(100) NOT NULL,
  secret_ciphertext TEXT NULL,
  credential_hash VARCHAR(64) NULL UNIQUE,
  source_json LONGTEXT NULL,
  last_step BIGINT NOT NULL DEFAULT -1,
  aaguid VARCHAR(64) NULL,
  hardware_eligible INTEGER NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL,
  verified_at DATETIME NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `recovery_codes` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  staff_id BIGINT NOT NULL,
  code_hash VARCHAR(64) NOT NULL UNIQUE,
  consumed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `authentication_sessions` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  staff_id BIGINT NOT NULL,
  scope VARCHAR(24) NOT NULL,
  access_version INTEGER NOT NULL,
  epoch VARCHAR(100) NOT NULL,
  context_hash VARCHAR(64) NOT NULL,
  issued_at DATETIME NOT NULL,
  last_activity DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  factor_at DATETIME NULL,
  revoked_at DATETIME NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `email_challenges` (
  id VARCHAR(64) PRIMARY KEY,
  staff_id BIGINT NULL,
  registration_id BIGINT NULL,
  purpose VARCHAR(40) NOT NULL,
  recipient VARCHAR(254) NOT NULL,
  code_hash VARCHAR(64) NOT NULL,
  context_hash VARCHAR(64) NOT NULL,
  access_version INTEGER NOT NULL,
  epoch VARCHAR(100) NOT NULL,
  payload LONGTEXT NOT NULL,
  expires_at DATETIME NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  consumed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`registration_id`) REFERENCES `registration_requests` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `verification_grants` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  challenge_id VARCHAR(64) NOT NULL UNIQUE,
  staff_id BIGINT NULL,
  registration_id BIGINT NULL,
  purpose VARCHAR(40) NOT NULL,
  recipient VARCHAR(254) NOT NULL,
  context_hash VARCHAR(64) NOT NULL,
  access_version INTEGER NOT NULL,
  epoch VARCHAR(100) NOT NULL,
  payload LONGTEXT NOT NULL,
  expires_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  FOREIGN KEY (`challenge_id`) REFERENCES `email_challenges` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`registration_id`) REFERENCES `registration_requests` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `email_outbox` (
  id VARCHAR(64) PRIMARY KEY,
  staff_id BIGINT NULL,
  challenge_id VARCHAR(64) NULL,
  recipient VARCHAR(254) NOT NULL,
  purpose VARCHAR(40) NOT NULL,
  ciphertext LONGTEXT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'queued',
  attempts INTEGER NOT NULL DEFAULT 0,
  lease_token VARCHAR(64) NULL,
  lease_until DATETIME NULL,
  next_attempt DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  last_error VARCHAR(100) NULL,
  accepted_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`challenge_id`) REFERENCES `email_challenges` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  id VARCHAR(128) PRIMARY KEY,
  count INTEGER NOT NULL DEFAULT 0,
  window_start BIGINT NOT NULL,
  blocked_until BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `webauthn_challenges` (
  id VARCHAR(64) PRIMARY KEY,
  staff_id BIGINT NOT NULL,
  kind VARCHAR(24) NOT NULL,
  purpose VARCHAR(100) NOT NULL,
  context_hash VARCHAR(64) NOT NULL,
  options_json LONGTEXT NOT NULL,
  access_version INTEGER NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `approval_requests` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  requested_by BIGINT NOT NULL,
  action VARCHAR(40) NOT NULL,
  target_id BIGINT NOT NULL,
  target_version INTEGER NOT NULL,
  payload LONGTEXT NOT NULL,
  payload_hash VARCHAR(64) NOT NULL,
  reason VARCHAR(255) NOT NULL,
  quorum INTEGER NOT NULL,
  owner_only INTEGER NOT NULL DEFAULT 0,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',
  notification_id VARCHAR(64) NULL,
  not_before DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  FOREIGN KEY (`requested_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`notification_id`) REFERENCES `email_outbox` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `approval_decisions` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  approval_id BIGINT NOT NULL,
  signer_id BIGINT NOT NULL,
  signer_access_version INTEGER NOT NULL,
  decision VARCHAR(8) NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE(approval_id,signer_id),
  FOREIGN KEY (`approval_id`) REFERENCES `approval_requests` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`signer_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `incident_holds` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  staff_id BIGINT NOT NULL,
  created_by BIGINT NOT NULL,
  reason VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`created_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `recovery_cases` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  staff_id BIGINT NOT NULL,
  approval_id BIGINT NOT NULL UNIQUE,
  new_email VARCHAR(254) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`approval_id`) REFERENCES `approval_requests` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `audit_events` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT NULL,
  action VARCHAR(80) NOT NULL,
  target VARCHAR(100) NOT NULL,
  payload LONGTEXT NOT NULL,
  previous_hash VARCHAR(64) NOT NULL,
  event_hash VARCHAR(64) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`actor_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `customers` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  customer_name VARCHAR(100) NOT NULL,
  contact_number VARCHAR(50) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_categories` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  description VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  record_version INTEGER NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_items` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  category_id BIGINT NOT NULL,
  name VARCHAR(100) NOT NULL,
  unit VARCHAR(20) NOT NULL,
  current_stock BIGINT NOT NULL DEFAULT 0 CHECK(current_stock>=0),
  reorder_level BIGINT NOT NULL DEFAULT 0 CHECK(reorder_level>=0),
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  record_version INTEGER NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE(category_id,name),
  FOREIGN KEY (`category_id`) REFERENCES `inventory_categories` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `suppliers` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  contact VARCHAR(50) NULL,
  address VARCHAR(255) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `purchases` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  inventory_id BIGINT NOT NULL,
  supplier_id BIGINT NULL,
  quantity BIGINT NOT NULL CHECK(quantity>0),
  unit_cost BIGINT NULL,
  purchase_date DATE NOT NULL,
  reference VARCHAR(100) NOT NULL,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  recorded_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `inventory_transactions` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  inventory_id BIGINT NOT NULL,
  type VARCHAR(20) NOT NULL,
  quantity BIGINT NOT NULL CHECK(quantity>0),
  quantity_delta BIGINT NOT NULL,
  balance_after BIGINT NOT NULL CHECK(balance_after>=0),
  source_key VARCHAR(190) NOT NULL UNIQUE,
  recorded_by BIGINT NOT NULL,
  remarks VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `menu_items` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  category VARCHAR(50) NOT NULL,
  price BIGINT NOT NULL CHECK(price>=0),
  is_unli INTEGER NOT NULL DEFAULT 0,
  stock_tracked INTEGER NOT NULL DEFAULT 0,
  status VARCHAR(16) NOT NULL DEFAULT 'available',
  record_version INTEGER NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `flavors` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  spice_level INTEGER NOT NULL DEFAULT 0,
  status VARCHAR(16) NOT NULL DEFAULT 'available',
  record_version INTEGER NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `stock_mappings` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  menu_item_id BIGINT NULL,
  flavor_id BIGINT NULL,
  inventory_id BIGINT NOT NULL,
  quantity_per_unit BIGINT NOT NULL CHECK(quantity_per_unit>0),
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  record_version INTEGER NOT NULL DEFAULT 1,
  CHECK((menu_item_id IS NULL) <> (flavor_id IS NULL)),
  UNIQUE(menu_item_id,inventory_id),
  UNIQUE(flavor_id,inventory_id),
  FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`flavor_id`) REFERENCES `flavors` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `business_days` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  business_date DATE NOT NULL UNIQUE,
  status VARCHAR(12) NOT NULL DEFAULT 'open',
  active_slot INTEGER NULL UNIQUE,
  opened_by BIGINT NOT NULL,
  closed_by BIGINT NULL,
  opening_float BIGINT NOT NULL CHECK(opening_float>=0),
  counted_cash BIGINT NULL,
  variance BIGINT NULL,
  variance_reason VARCHAR(255) NULL,
  snapshot_json LONGTEXT NULL,
  snapshot_digest VARCHAR(64) NULL,
  opened_at DATETIME NOT NULL,
  closed_at DATETIME NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`opened_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`closed_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `customer_orders` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  customer_id BIGINT NULL,
  cashier_id BIGINT NOT NULL,
  business_day_id BIGINT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  subtotal BIGINT NOT NULL,
  discount_amount BIGINT NOT NULL DEFAULT 0,
  eligible_discount_amount BIGINT NOT NULL DEFAULT 0,
  total_amount BIGINT NOT NULL,
  tax_json LONGTEXT NOT NULL,
  billing_profile LONGTEXT NOT NULL,
  billing_version VARCHAR(100) NOT NULL,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  submission_hash VARCHAR(64) NOT NULL,
  service_hold INTEGER NOT NULL DEFAULT 0,
  record_version INTEGER NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`cashier_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`business_day_id`) REFERENCES `business_days` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `order_items` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT NOT NULL,
  menu_item_id BIGINT NOT NULL,
  name VARCHAR(100) NOT NULL,
  quantity INTEGER NOT NULL CHECK(quantity>0),
  unit_price BIGINT NOT NULL CHECK(unit_price>=0),
  line_total BIGINT NOT NULL CHECK(line_total>=0),
  is_unli INTEGER NOT NULL,
  stock_tracked INTEGER NOT NULL,
  stock_snapshot LONGTEXT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `discounts` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  kind VARCHAR(20) NOT NULL,
  value BIGINT NOT NULL,
  requires_validation INTEGER NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  record_version INTEGER NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `order_discounts` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  kind VARCHAR(20) NOT NULL,
  definition_value BIGINT NOT NULL,
  order_id BIGINT NOT NULL,
  discount_id BIGINT NOT NULL,
  eligible_amount BIGINT NOT NULL,
  applied_amount BIGINT NOT NULL,
  beneficiary_key VARCHAR(64) NULL,
  proof_ciphertext LONGTEXT NULL,
  validated_by BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`discount_id`) REFERENCES `discounts` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`validated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `discount_allocations` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_discount_id BIGINT NOT NULL,
  order_item_id BIGINT NOT NULL,
  eligible_quantity BIGINT NOT NULL,
  eligible_gross BIGINT NOT NULL,
  FOREIGN KEY (`order_discount_id`) REFERENCES `order_discounts` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `dining_tables` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  table_number INTEGER NOT NULL UNIQUE,
  status VARCHAR(12) NOT NULL DEFAULT 'available',
  current_session_id BIGINT NULL UNIQUE,
  record_version INTEGER NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `dining_sessions` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT NOT NULL UNIQUE,
  table_id BIGINT NOT NULL,
  participants INTEGER NOT NULL CHECK(participants>0),
  started_by BIGINT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'not_started',
  start_time DATETIME NULL,
  deadline DATETIME NULL,
  end_time DATETIME NULL,
  released_at DATETIME NULL,
  next_refill_number INTEGER NOT NULL DEFAULT 1,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`table_id`) REFERENCES `dining_tables` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`started_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `initial_batches` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT NOT NULL UNIQUE,
  status VARCHAR(24) NOT NULL DEFAULT 'pending_kitchen',
  expected_pieces INTEGER NOT NULL,
  prepared_at DATETIME NULL,
  served_at DATETIME NULL,
  recorded_by BIGINT NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`session_id`) REFERENCES `dining_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `initial_batch_flavors` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  batch_id BIGINT NOT NULL,
  flavor_id BIGINT NOT NULL,
  pieces INTEGER NOT NULL CHECK(pieces>0),
  stock_snapshot LONGTEXT NULL,
  UNIQUE(batch_id,flavor_id),
  FOREIGN KEY (`batch_id`) REFERENCES `initial_batches` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`flavor_id`) REFERENCES `flavors` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `refill_requests` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT NOT NULL,
  staff_id BIGINT NOT NULL,
  refill_number INTEGER NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'pending_kitchen',
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  submission_hash VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  prepared_at DATETIME NULL,
  completed_at DATETIME NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  UNIQUE(session_id,refill_number),
  FOREIGN KEY (`session_id`) REFERENCES `dining_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`staff_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `refill_flavors` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  refill_id BIGINT NOT NULL,
  flavor_id BIGINT NOT NULL,
  pieces INTEGER NOT NULL CHECK(pieces>0),
  stock_snapshot LONGTEXT NULL,
  UNIQUE(refill_id,flavor_id),
  FOREIGN KEY (`refill_id`) REFERENCES `refill_requests` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`flavor_id`) REFERENCES `flavors` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `leftover_penalties` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT NOT NULL,
  recorded_by BIGINT NOT NULL,
  penalty_amount BIGINT NOT NULL CHECK(penalty_amount>=0),
  pieces INTEGER NOT NULL,
  violation_details VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'assessed',
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  submission_hash VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`session_id`) REFERENCES `dining_sessions` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `payments` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT NULL UNIQUE,
  penalty_id BIGINT NULL UNIQUE,
  cashier_id BIGINT NOT NULL,
  business_day_id BIGINT NOT NULL,
  method VARCHAR(12) NOT NULL,
  amount_paid BIGINT NOT NULL,
  change_amount BIGINT NOT NULL,
  settled_amount BIGINT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'completed',
  merchant_reference VARCHAR(120) NULL UNIQUE,
  billing_profile LONGTEXT NOT NULL,
  submission_key VARCHAR(100) NOT NULL UNIQUE,
  submission_hash VARCHAR(64) NOT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  reporting_locked INTEGER NOT NULL DEFAULT 0,
  refund_guard INTEGER NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  CHECK((order_id IS NULL) <> (penalty_id IS NULL)),
  CHECK(amount_paid-change_amount=settled_amount),
  FOREIGN KEY (`order_id`) REFERENCES `customer_orders` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`penalty_id`) REFERENCES `leftover_penalties` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`cashier_id`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`business_day_id`) REFERENCES `business_days` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `payment_adjustment_logs` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  payment_id BIGINT NOT NULL,
  adjusted_by BIGINT NOT NULL,
  approval_id BIGINT NOT NULL UNIQUE,
  old_values LONGTEXT NOT NULL,
  new_values LONGTEXT NOT NULL,
  reason VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`adjusted_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`approval_id`) REFERENCES `approval_requests` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `sales_invoices` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  payment_id BIGINT NOT NULL UNIQUE,
  invoice_number VARCHAR(50) NOT NULL UNIQUE,
  total_amount_due BIGINT NOT NULL,
  issued_at DATETIME NOT NULL,
  FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `invoice_snapshots` (
  id BIGINT PRIMARY KEY,
  schema_version INTEGER NOT NULL DEFAULT 1,
  payload LONGTEXT NOT NULL,
  payload_hash VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`id`) REFERENCES `sales_invoices` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `qr_invoice_downloads` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  invoice_id BIGINT NOT NULL,
  token_hash VARCHAR(64) NOT NULL UNIQUE,
  status VARCHAR(12) NOT NULL DEFAULT 'active',
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`invoice_id`) REFERENCES `sales_invoices` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `financial_adjustments` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  payment_id BIGINT NOT NULL,
  approval_id BIGINT NOT NULL UNIQUE,
  kind VARCHAR(24) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'reserved',
  amount BIGINT NOT NULL,
  from_method VARCHAR(12) NOT NULL,
  to_method VARCHAR(12) NULL,
  settlement_reference VARCHAR(120) NULL UNIQUE,
  recorded_by BIGINT NOT NULL,
  business_day_id BIGINT NOT NULL,
  reason VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  settled_at DATETIME NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`approval_id`) REFERENCES `approval_requests` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`recorded_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`business_day_id`) REFERENCES `business_days` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `financial_entries` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  day_id BIGINT NOT NULL,
  payment_id BIGINT NOT NULL,
  adjustment_id BIGINT NULL,
  type VARCHAR(20) NOT NULL,
  method VARCHAR(12) NOT NULL,
  amount BIGINT NOT NULL,
  source_key VARCHAR(100) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`day_id`) REFERENCES `business_days` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`adjustment_id`) REFERENCES `financial_adjustments` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `report_logs` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  generated_by BIGINT NOT NULL,
  report_type VARCHAR(24) NOT NULL,
  date_from DATE NULL,
  date_to DATE NULL,
  snapshot_json LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`generated_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX `ix_mail_ready` ON `email_outbox` (status,next_attempt,created_at);
CREATE INDEX `ix_auth_user` ON `authentication_sessions` (staff_id,revoked_at);
CREATE INDEX `ix_invite_email` ON `invitations` (email_key,status);
CREATE INDEX `ix_challenge_context` ON `email_challenges` (context_hash,purpose);
CREATE INDEX `ix_approval_status` ON `approval_requests` (status,requested_by);
CREATE INDEX `ix_stock_time` ON `inventory_transactions` (inventory_id,created_at);
CREATE INDEX `ix_order_time` ON `customer_orders` (created_at,status);
CREATE INDEX `ix_session_status` ON `dining_sessions` (status,deadline);
CREATE INDEX `ix_refill_status` ON `refill_requests` (status,created_at);
CREATE INDEX `ix_payment_day` ON `payments` (business_day_id,created_at);
CREATE INDEX `ix_ledger_day` ON `financial_entries` (day_id,id);
CREATE INDEX `ix_audit_time` ON `audit_events` (created_at,id);
