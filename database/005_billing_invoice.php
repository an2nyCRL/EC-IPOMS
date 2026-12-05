<?php
declare(strict_types=1);
/** v0.5 billing settings and invoice custody. Existing financial rows are not rewritten. */
return [
    'billing_settings'=>[
        'id BIGINT PRIMARY KEY',
        'payload LONGTEXT NOT NULL',
        'record_version INTEGER NOT NULL DEFAULT 1',
        'updated_by BIGINT NOT NULL REFERENCES staff(id)',
        'updated_at DATETIME NOT NULL',
        'CHECK(id=1)'
    ],
    'invoice_sequences'=>[
        'id @ID@',
        'prefix VARCHAR(24) NOT NULL UNIQUE',
        'mode VARCHAR(12) NOT NULL',
        'first_number BIGINT NOT NULL CHECK(first_number>0)',
        'next_number BIGINT NOT NULL CHECK(next_number>0)',
        'last_number BIGINT NOT NULL',
        'padding INTEGER NOT NULL',
        'created_by BIGINT NOT NULL REFERENCES staff(id)',
        'created_at DATETIME NOT NULL',
        'CHECK(last_number>=first_number)',
        'CHECK(padding>=1 AND padding<=10)'
    ],
    'invoice_buyers'=>[
        'order_id BIGINT PRIMARY KEY REFERENCES customer_orders(id)',
        'buyer_ciphertext LONGTEXT NOT NULL',
        'recorded_by BIGINT NOT NULL REFERENCES staff(id)',
        'updated_at DATETIME NOT NULL'
    ]
];
