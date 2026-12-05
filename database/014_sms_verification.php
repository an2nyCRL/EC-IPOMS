<?php
declare(strict_types=1);
/** Additive SMS verification only. Existing profile contacts are never promoted to recovery numbers. */
return [
    'staff_verified_phones'=>[
        "id BIGINT PRIMARY KEY REFERENCES staff(id)","phone_key VARCHAR(64) NOT NULL UNIQUE","phone_ciphertext @TEXT@ NOT NULL",
        "record_version INTEGER NOT NULL DEFAULT 1","verified_at DATETIME NOT NULL","updated_at DATETIME NOT NULL"
    ],
    'sms_code_budgets'=>[
        "id VARCHAR(64) PRIMARY KEY","failures INTEGER NOT NULL DEFAULT 0 CHECK(failures>=0)","window_start BIGINT NOT NULL"
    ],
    'sms_challenges'=>[
        "id VARCHAR(43) PRIMARY KEY","purpose VARCHAR(24) NOT NULL CHECK(purpose IN ('registration','password_reset','phone_change'))",
        "phone_key VARCHAR(64) NOT NULL","phone_ciphertext @TEXT@ NOT NULL","email_key VARCHAR(254) NOT NULL",
        "account_key VARCHAR(64) NOT NULL","context_hash VARCHAR(64) NOT NULL","code_hash VARCHAR(64) NOT NULL",
        "staff_id BIGINT NULL REFERENCES staff(id)","access_version INTEGER NOT NULL DEFAULT 0","phone_version INTEGER NOT NULL DEFAULT 0",
        "epoch VARCHAR(100) NOT NULL","is_decoy INTEGER NOT NULL DEFAULT 0 CHECK(is_decoy IN (0,1))",
        "status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','verified','superseded','expired','failed'))",
        "attempts INTEGER NOT NULL DEFAULT 0","expires_at DATETIME NOT NULL","created_at DATETIME NOT NULL","verified_at DATETIME NULL"
    ],
    'sms_verification_grants'=>[
        "id @ID@","token_hash VARCHAR(64) NOT NULL UNIQUE","challenge_id VARCHAR(43) NOT NULL UNIQUE REFERENCES sms_challenges(id)",
        "purpose VARCHAR(24) NOT NULL CHECK(purpose IN ('registration','password_reset'))","context_hash VARCHAR(64) NOT NULL",
        "email_key VARCHAR(254) NOT NULL","phone_key VARCHAR(64) NOT NULL","staff_id BIGINT NULL REFERENCES staff(id)",
        "access_version INTEGER NOT NULL DEFAULT 0","phone_version INTEGER NOT NULL DEFAULT 0","epoch VARCHAR(100) NOT NULL",
        "bound_signup_id BIGINT NULL REFERENCES staff_signups(id)","bound_staff_id BIGINT NULL REFERENCES staff(id)",
        "expires_at DATETIME NOT NULL","created_at DATETIME NOT NULL","consumed_at DATETIME NULL"
    ],
    'sms_registration_phones'=>[
        "id BIGINT PRIMARY KEY REFERENCES staff_signups(id)","grant_id BIGINT NOT NULL UNIQUE REFERENCES sms_verification_grants(id)",
        "staff_id BIGINT NULL UNIQUE REFERENCES staff(id)","verified_at DATETIME NOT NULL","created_at DATETIME NOT NULL","updated_at DATETIME NOT NULL"
    ],
    'sms_outbox'=>[
        "id @ID@","challenge_id VARCHAR(43) NOT NULL UNIQUE REFERENCES sms_challenges(id)","ciphertext @TEXT@ NULL",
        "status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','attempting','sent','failed','expired','cancelled'))",
        "created_at DATETIME NOT NULL","expires_at DATETIME NOT NULL","attempt_started_at DATETIME NULL","finished_at DATETIME NULL",
        "failure_code VARCHAR(32) NULL"
    ]
];
