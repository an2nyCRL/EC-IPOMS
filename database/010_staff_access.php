<?php
declare(strict_types=1);
/** Additive self-registration, email-link verification and private staff contacts. */
return [
    'staff_signups'=>[
        "id @ID@","email VARCHAR(254) NOT NULL","email_key VARCHAR(254) NOT NULL UNIQUE","full_name VARCHAR(100) NOT NULL","username VARCHAR(50) NOT NULL UNIQUE",
        "requested_role VARCHAR(24) NOT NULL","owner_claim INTEGER NOT NULL DEFAULT 0 CHECK(owner_claim IN (0,1))","status VARCHAR(24) NOT NULL DEFAULT 'email_pending' CHECK(status IN ('email_pending','awaiting_approval','approved','rejected'))",
        "staff_id BIGINT NULL UNIQUE REFERENCES staff(id)","reviewed_by BIGINT NULL REFERENCES staff(id)","reviewed_at DATETIME NULL","created_at DATETIME NOT NULL","updated_at DATETIME NOT NULL"
    ],
    'account_links'=>[
        "id @ID@","token_hash VARCHAR(64) NOT NULL UNIQUE","purpose VARCHAR(40) NOT NULL","recipient VARCHAR(254) NOT NULL",
        "staff_id BIGINT NULL REFERENCES staff(id)","signup_id BIGINT NULL REFERENCES staff_signups(id)","access_version INTEGER NOT NULL DEFAULT 0","epoch VARCHAR(100) NOT NULL",
        "payload @TEXT@ NOT NULL","expires_at DATETIME NOT NULL","consumed_at DATETIME NULL","created_at DATETIME NOT NULL"
    ],
    'staff_profiles'=>[
        "id BIGINT PRIMARY KEY REFERENCES staff(id)","contact_ciphertext @TEXT@ NOT NULL","updated_at DATETIME NOT NULL"
    ]
];
