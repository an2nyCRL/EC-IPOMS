<?php
declare(strict_types=1);
/** Additive v0.3 migration. Do not edit 001_initial or reset an existing database. */
return [
'pos_terminals'=>["id @ID@","token_hash VARCHAR(64) NOT NULL UNIQUE","label VARCHAR(100) NOT NULL","enrolled_by BIGINT NOT NULL REFERENCES staff(id)","epoch VARCHAR(100) NOT NULL","created_at DATETIME NOT NULL","expires_at DATETIME NOT NULL","revoked_at DATETIME NULL"],
'pos_credentials'=>["id BIGINT PRIMARY KEY REFERENCES staff(id)","pin_hash VARCHAR(255) NOT NULL","pin_version INTEGER NOT NULL DEFAULT 1","enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1))","updated_at DATETIME NOT NULL"],
'pos_sessions'=>["id BIGINT PRIMARY KEY REFERENCES authentication_sessions(id)","terminal_id BIGINT NOT NULL REFERENCES pos_terminals(id)","pin_version INTEGER NOT NULL"]
];
