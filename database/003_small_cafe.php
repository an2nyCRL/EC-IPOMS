<?php
declare(strict_types=1);
/** v0.4 additive migration. Original 001/002 and stored employee role IDs stay intact.
 * Counts preserve the observed stock/version; only a separately approved adjustment
 * changes inventory. No payroll or attendance data is introduced. */
return [
'inventory_counts'=>["id @ID@","inventory_id BIGINT NOT NULL REFERENCES inventory_items(id)","inventory_version INTEGER NOT NULL","expected_stock BIGINT NOT NULL CHECK(expected_stock>=0)","counted_stock BIGINT NOT NULL CHECK(counted_stock>=0)","variance BIGINT NOT NULL","notes VARCHAR(255) NOT NULL DEFAULT ''","submission_key VARCHAR(100) NOT NULL UNIQUE","recorded_by BIGINT NOT NULL REFERENCES staff(id)","counted_at DATETIME NOT NULL"]
];
