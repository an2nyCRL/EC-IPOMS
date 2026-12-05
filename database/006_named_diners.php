<?php
declare(strict_types=1);
/** v0.5.1 additive diner records. Existing groups are not renamed or given new clocks. */
return [
'dining_rosters'=>["id @ID@","session_id BIGINT NOT NULL UNIQUE REFERENCES dining_sessions(id)","roster_required INTEGER NOT NULL DEFAULT 1 CHECK(roster_required IN (0,1))","registered_by BIGINT NULL REFERENCES staff(id)","registered_at DATETIME NULL","record_version INTEGER NOT NULL DEFAULT 1"],
'dining_diners'=>["id @ID@","session_id BIGINT NOT NULL REFERENCES dining_sessions(id)","entitlement_id BIGINT NOT NULL REFERENCES session_entitlements(id)","slot_number INTEGER NOT NULL CHECK(slot_number>0)","display_name VARCHAR(80) NOT NULL","status VARCHAR(16) NOT NULL DEFAULT 'waiting' CHECK(status IN ('waiting','active','ended','cancelled'))","start_time DATETIME NULL","deadline DATETIME NULL","end_time DATETIME NULL","started_by BIGINT NULL REFERENCES staff(id)","record_version INTEGER NOT NULL DEFAULT 1","UNIQUE(session_id,slot_number)"],
'refill_diners'=>["id @ID@","refill_id BIGINT NOT NULL REFERENCES refill_requests(id)","diner_id BIGINT NOT NULL REFERENCES dining_diners(id)","display_name_snapshot VARCHAR(80) NOT NULL","package_name_snapshot VARCHAR(150) NOT NULL","UNIQUE(refill_id,diner_id)"]
];
