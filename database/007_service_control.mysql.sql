-- Additive v0.5.2 lifecycle controls; existing records are unchanged.
CREATE TABLE IF NOT EXISTS `service_control_jobs` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  request_key VARCHAR(100) NOT NULL UNIQUE,
  action VARCHAR(8) NOT NULL CHECK(action IN ('start','stop','restart')),
  requested_by BIGINT NOT NULL,
  actor_access_version INTEGER NOT NULL,
  auth_session_id BIGINT NOT NULL,
  auth_scope VARCHAR(8) NOT NULL CHECK(auth_scope IN ('normal','pos')),
  epoch VARCHAR(100) NOT NULL,
  requested_state_version INTEGER NOT NULL,
  request_hash VARCHAR(64) NOT NULL,
  requested_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'queued' CHECK(status IN ('queued','running','completed','failed','expired','rejected')),
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  result_code VARCHAR(40) NOT NULL DEFAULT '',
  result_message VARCHAR(255) NOT NULL DEFAULT '',
  target_container_id VARCHAR(64) NULL,
  FOREIGN KEY (`requested_by`) REFERENCES `staff` (`id`) ON DELETE RESTRICT,
  FOREIGN KEY (`auth_session_id`) REFERENCES `authentication_sessions` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `service_control_state` (
  id INTEGER PRIMARY KEY CHECK(id=1),
  phase VARCHAR(16) NOT NULL DEFAULT 'unmanaged' CHECK(phase IN ('unmanaged','running','queued','starting','stopping','restarting','stopped','error')),
  accepting_operations INTEGER NOT NULL DEFAULT 1 CHECK(accepting_operations IN (0,1)),
  observed_state VARCHAR(16) NOT NULL DEFAULT 'unknown' CHECK(observed_state IN ('unknown','running','stopped','missing','ambiguous')),
  healthy INTEGER NOT NULL DEFAULT 0 CHECK(healthy IN (0,1)),
  heartbeat_at DATETIME NULL,
  runner_error_code VARCHAR(40) NOT NULL DEFAULT '',
  runner_error_message VARCHAR(255) NOT NULL DEFAULT '',
  project_name VARCHAR(63) NOT NULL DEFAULT '',
  target_container_id VARCHAR(64) NULL,
  active_job_id BIGINT NULL,
  record_version INTEGER NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (`active_job_id`) REFERENCES `service_control_jobs` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `service_control_events` (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT NULL,
  kind VARCHAR(24) NOT NULL,
  code VARCHAR(40) NOT NULL DEFAULT '',
  message VARCHAR(255) NOT NULL,
  source VARCHAR(8) NOT NULL CHECK(source IN ('web','runner')),
  created_at DATETIME NOT NULL,
  FOREIGN KEY (`job_id`) REFERENCES `service_control_jobs` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
