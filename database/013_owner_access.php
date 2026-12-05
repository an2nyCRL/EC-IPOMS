<?php
declare(strict_types=1);
/** Additive owner invitations and access history. Existing owners and bootstrap stay unchanged. */
return [
    'owner_invitations'=>[
        "id @ID@","email VARCHAR(254) NOT NULL","email_key VARCHAR(254) NOT NULL",
        "invited_by BIGINT NOT NULL REFERENCES staff(id)","inviter_access_version INTEGER NOT NULL",
        "existing_staff_id BIGINT NULL REFERENCES staff(id)","recipient_access_version INTEGER NOT NULL DEFAULT 0",
        "staff_id BIGINT NULL REFERENCES staff(id)","link_id BIGINT NULL UNIQUE REFERENCES account_links(id)",
        "status VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','accepted','revoked','superseded'))",
        "reason VARCHAR(255) NOT NULL","record_version INTEGER NOT NULL DEFAULT 1",
        "expires_at DATETIME NOT NULL","created_at DATETIME NOT NULL","updated_at DATETIME NOT NULL",
        "accepted_at DATETIME NULL","closed_at DATETIME NULL","closed_by BIGINT NULL REFERENCES staff(id)","closed_reason VARCHAR(255) NOT NULL DEFAULT ''"
    ],
    'owner_access_history'=>[
        "id @ID@","staff_id BIGINT NOT NULL REFERENCES staff(id)","actor_id BIGINT NOT NULL REFERENCES staff(id)",
        "invitation_id BIGINT NULL REFERENCES owner_invitations(id)",
        "operation VARCHAR(16) NOT NULL CHECK(operation IN ('accepted','demoted','deactivated'))","reason VARCHAR(255) NOT NULL",
        "from_role VARCHAR(24) NOT NULL","to_role VARCHAR(24) NOT NULL","from_status VARCHAR(16) NOT NULL","to_status VARCHAR(16) NOT NULL",
        "previous_access_version INTEGER NOT NULL","new_access_version INTEGER NOT NULL","created_at DATETIME NOT NULL"
    ]
];
