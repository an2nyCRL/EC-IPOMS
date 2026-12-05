<?php
declare(strict_types=1);
/** Additive purchasing, lot tracking and reviewed counts. Existing stock and dates are never guessed. */
return [
    'inventory_controls'=>[
        'inventory_id BIGINT PRIMARY KEY REFERENCES inventory_items(id)',
        "expiry_mode VARCHAR(12) NOT NULL DEFAULT 'unreviewed' CHECK(expiry_mode IN ('unreviewed','required','none'))",
        'target_stock BIGINT NOT NULL DEFAULT 0 CHECK(target_stock>=0)',
        'preferred_supplier_id BIGINT NULL REFERENCES suppliers(id)',
        'lead_time_days INTEGER NOT NULL DEFAULT 0 CHECK(lead_time_days>=0 AND lead_time_days<=365)',
        'updated_by BIGINT NOT NULL REFERENCES staff(id)','updated_at DATETIME NOT NULL'
    ],
    'supplier_details'=>[
        'supplier_id BIGINT PRIMARY KEY REFERENCES suppliers(id)',"email VARCHAR(254) NOT NULL DEFAULT ''","contact_person VARCHAR(100) NOT NULL DEFAULT ''","notes VARCHAR(500) NOT NULL DEFAULT ''",
        'record_version INTEGER NOT NULL DEFAULT 1','updated_by BIGINT NOT NULL REFERENCES staff(id)','updated_at DATETIME NOT NULL'
    ],
    'inventory_lots'=>[
        'id @ID@','inventory_id BIGINT NOT NULL REFERENCES inventory_items(id)','purchase_id BIGINT NULL REFERENCES purchases(id)',
        'source_key VARCHAR(190) NOT NULL UNIQUE',"lot_code VARCHAR(100) NOT NULL DEFAULT ''",
        "origin VARCHAR(12) NOT NULL CHECK(origin IN ('receipt','legacy','correction','split'))",
        "expiry_status VARCHAR(10) NOT NULL CHECK(expiry_status IN ('dated','none','unknown'))",'expires_on DATE NULL','received_on DATE NULL',
        'quantity_added BIGINT NOT NULL CHECK(quantity_added>0)','quantity_remaining BIGINT NOT NULL CHECK(quantity_remaining>=0)','unit_cost BIGINT NULL CHECK(unit_cost>=0)',
        'record_version INTEGER NOT NULL DEFAULT 1','created_by BIGINT NOT NULL REFERENCES staff(id)','created_at DATETIME NOT NULL','updated_by BIGINT NOT NULL REFERENCES staff(id)','updated_at DATETIME NOT NULL',
        "CHECK((expiry_status='dated' AND expires_on IS NOT NULL) OR (expiry_status<>'dated' AND expires_on IS NULL))"
    ],
    'inventory_lot_movements'=>[
        'id @ID@','lot_id BIGINT NOT NULL REFERENCES inventory_lots(id)','transaction_id BIGINT NULL REFERENCES inventory_transactions(id)','source_key VARCHAR(190) NOT NULL UNIQUE',
        'quantity_delta BIGINT NOT NULL CHECK(quantity_delta<>0)','balance_after BIGINT NOT NULL CHECK(balance_after>=0)','recorded_by BIGINT NOT NULL REFERENCES staff(id)',"reason VARCHAR(255) NOT NULL DEFAULT ''",'created_at DATETIME NOT NULL'
    ],
    'inventory_count_reviews'=>[
        'id @ID@','count_id BIGINT NOT NULL UNIQUE REFERENCES inventory_counts(id)','transaction_id BIGINT NULL REFERENCES inventory_transactions(id)',
        'reviewed_by BIGINT NOT NULL REFERENCES staff(id)','reviewed_at DATETIME NOT NULL','reason VARCHAR(255) NOT NULL'
    ],
    'inventory_purchase_orders'=>[
        'id @ID@','reference VARCHAR(40) NOT NULL UNIQUE','supplier_id BIGINT NOT NULL REFERENCES suppliers(id)','supplier_name_snapshot VARCHAR(100) NOT NULL',
        'expected_on DATE NULL',"status VARCHAR(24) NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','submitted','approved','ordered','partially_received','received','rejected','cancelled'))",
        "notes VARCHAR(500) NOT NULL DEFAULT ''",'requested_by BIGINT NOT NULL REFERENCES staff(id)','requested_at DATETIME NOT NULL','submitted_at DATETIME NULL',
        'reviewed_by BIGINT NULL REFERENCES staff(id)','reviewed_at DATETIME NULL',"review_note VARCHAR(255) NOT NULL DEFAULT ''",'ordered_by BIGINT NULL REFERENCES staff(id)','ordered_at DATETIME NULL',
        'updated_by BIGINT NOT NULL REFERENCES staff(id)','updated_at DATETIME NOT NULL','record_version INTEGER NOT NULL DEFAULT 1','submission_key VARCHAR(100) NOT NULL UNIQUE','request_hash VARCHAR(64) NOT NULL'
    ],
    'inventory_purchase_order_lines'=>[
        'id @ID@','purchase_order_id BIGINT NOT NULL REFERENCES inventory_purchase_orders(id)','inventory_id BIGINT NOT NULL REFERENCES inventory_items(id)',
        'item_name_snapshot VARCHAR(100) NOT NULL','unit VARCHAR(20) NOT NULL','quantity_ordered BIGINT NOT NULL CHECK(quantity_ordered>0)',
        'quantity_received BIGINT NOT NULL DEFAULT 0 CHECK(quantity_received>=0)','unit_cost BIGINT NOT NULL CHECK(unit_cost>=0)',
        'UNIQUE(purchase_order_id,inventory_id)','CHECK(quantity_received<=quantity_ordered)'
    ],
    'inventory_purchase_order_events'=>[
        'id @ID@','purchase_order_id BIGINT NOT NULL REFERENCES inventory_purchase_orders(id)','action VARCHAR(32) NOT NULL',"notes VARCHAR(500) NOT NULL DEFAULT ''",'recorded_by BIGINT NOT NULL REFERENCES staff(id)','created_at DATETIME NOT NULL'
    ],
    'inventory_po_receipts'=>[
        'id @ID@','purchase_order_id BIGINT NOT NULL REFERENCES inventory_purchase_orders(id)','submission_key VARCHAR(100) NOT NULL UNIQUE','request_hash VARCHAR(64) NOT NULL',
        "supplier_reference VARCHAR(100) NOT NULL DEFAULT ''",'received_by BIGINT NOT NULL REFERENCES staff(id)','received_at DATETIME NOT NULL','result_json @TEXT@ NULL'
    ],
    'inventory_po_receipt_lines'=>[
        'id @ID@','receipt_id BIGINT NOT NULL REFERENCES inventory_po_receipts(id)','order_line_id BIGINT NOT NULL REFERENCES inventory_purchase_order_lines(id)',
        'purchase_id BIGINT NOT NULL UNIQUE REFERENCES purchases(id)','quantity BIGINT NOT NULL CHECK(quantity>0)','UNIQUE(receipt_id,order_line_id)'
    ]
];
