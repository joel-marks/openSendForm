-- Migration 016: devices that stay signed in for 30 days (Auth\RememberedDevices).
--
-- The cookie holds a selector, which finds the row, and a validator, which proves
-- it. Only a hash of the validator is stored. previous_hash is the validator before
-- the last replacement, made at replaced_at. label is a short name such as "Firefox
-- on macOS", made from a fixed list of words. Times are 'Y-m-d H:i:s' UTC.
CREATE TABLE IF NOT EXISTS remembered_devices (
    id             INTEGER PRIMARY KEY,
    admin_id       INTEGER NOT NULL,
    selector       VARCHAR(32) NOT NULL UNIQUE,
    validator_hash VARCHAR(64) NOT NULL,
    previous_hash  VARCHAR(64) NULL,
    replaced_at    VARCHAR(19) NULL,
    label          VARCHAR(64) NOT NULL,
    created_at     VARCHAR(19) NOT NULL,
    last_used_at   VARCHAR(19) NOT NULL,
    expires_at     VARCHAR(19) NOT NULL
);
