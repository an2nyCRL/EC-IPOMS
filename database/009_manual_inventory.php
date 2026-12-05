<?php
declare(strict_types=1);
/** Additive v0.6.2 manual stock operations and availability notes. */
return [
'inventory_usage_entries'=>["id @ID@","inventory_id BIGINT NOT NULL REFERENCES inventory_items(id)","inventory_version INTEGER NOT NULL","submission_key VARCHAR(100) NOT NULL UNIQUE","request_hash VARCHAR(64) NOT NULL","kind VARCHAR(12) NOT NULL CHECK(kind IN ('usage','waste'))","quantity BIGINT NOT NULL CHECK(quantity>0)","reason VARCHAR(255) NOT NULL","balance_after BIGINT NULL CHECK(balance_after>=0)","result_version INTEGER NULL","recorded_by BIGINT NOT NULL REFERENCES staff(id)","created_at DATETIME NOT NULL"],
'inventory_item_setup'=>["id @ID@","inventory_id BIGINT NOT NULL UNIQUE REFERENCES inventory_items(id)","source_key VARCHAR(100) NOT NULL","source_code VARCHAR(100) NOT NULL UNIQUE","origin VARCHAR(20) NOT NULL CHECK(origin IN ('suggested','matched_existing','legacy_sample'))","note VARCHAR(500) NOT NULL","reviewed_by BIGINT NULL REFERENCES staff(id)","reviewed_at DATETIME NULL","created_at DATETIME NOT NULL"],
'menu_availability_notes'=>["id @ID@","menu_item_id BIGINT NOT NULL UNIQUE REFERENCES menu_items(id)","reason VARCHAR(255) NOT NULL DEFAULT ''","changed_by BIGINT NOT NULL REFERENCES staff(id)","changed_at DATETIME NOT NULL"]
];
