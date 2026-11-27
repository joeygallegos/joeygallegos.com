-- Run against the existing Commander Cody database with a migration account.
-- First verify orders and mfa_settings are InnoDB. Do not run against the website DB.
-- Existing orders and MFA enrollment are intentionally untouched.
CREATE TABLE IF NOT EXISTS cody_mfa_guard (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    blocked_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_step BIGINT NOT NULL DEFAULT -1
) ENGINE=InnoDB;

-- Re-running this migration must not clear an active lockout or replay marker.
INSERT INTO cody_mfa_guard (id, failures, blocked_until, last_step)
SELECT 1, 0, 0, -1
WHERE NOT EXISTS (SELECT 1 FROM cody_mfa_guard WHERE id = 1);
