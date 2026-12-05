<?php
declare(strict_types=1);
/** Additive v0.6.0 catalog setup and private supplier-receipt records. */
return [
'catalog_setup_runs'=>["id @ID@","source_key VARCHAR(100) NOT NULL UNIQUE","source_hash VARCHAR(64) NOT NULL","summary_json @TEXT@ NOT NULL","applied_at DATETIME NOT NULL"],
'supplier_name_keys'=>["name_key VARCHAR(64) PRIMARY KEY","supplier_id BIGINT NULL REFERENCES suppliers(id)","created_at DATETIME NOT NULL"],
'purchase_receiving_details'=>["id @ID@","purchase_id BIGINT NULL UNIQUE REFERENCES purchases(id)","submission_key VARCHAR(100) NOT NULL UNIQUE","request_hash VARCHAR(64) NOT NULL","internal_reference VARCHAR(40) NOT NULL UNIQUE","supplier_name_snapshot VARCHAR(100) NOT NULL DEFAULT ''","supplier_reference VARCHAR(100) NOT NULL DEFAULT ''","created_by BIGINT NOT NULL REFERENCES staff(id)","created_at DATETIME NOT NULL"],
'purchase_receipt_images'=>["id @ID@","purchase_id BIGINT NOT NULL UNIQUE REFERENCES purchases(id)","original_name VARCHAR(120) NOT NULL","mime_type VARCHAR(32) NOT NULL CHECK(mime_type IN ('image/jpeg','image/png','image/webp'))","byte_size INTEGER NOT NULL CHECK(byte_size>0 AND byte_size<=2097152)","pixel_width INTEGER NOT NULL CHECK(pixel_width>0 AND pixel_width<=8192)","pixel_height INTEGER NOT NULL CHECK(pixel_height>0 AND pixel_height<=8192)","sha256 VARCHAR(64) NOT NULL","content_base64 @TEXT@ NOT NULL","uploaded_by BIGINT NOT NULL REFERENCES staff(id)","created_at DATETIME NOT NULL"]
];
