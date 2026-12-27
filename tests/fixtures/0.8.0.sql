-- A database made by the released 0.8.0 code: two administrators, the second with
-- two-factor authentication, and one form. All names and addresses are made up.
PRAGMA foreign_keys=OFF;
BEGIN TRANSACTION;
CREATE TABLE schema_migrations (
    version    INTEGER PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO schema_migrations VALUES(1,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(2,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(3,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(4,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(5,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(6,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(7,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(8,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(9,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(10,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(11,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(12,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(13,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(14,'2026-12-27 18:12:01');
INSERT INTO schema_migrations VALUES(15,'2026-12-27 18:12:01');
CREATE TABLE forms (
    id              INTEGER PRIMARY KEY,
    form_key        TEXT NOT NULL UNIQUE,
    name            TEXT NOT NULL,
    recipient_email TEXT NOT NULL,
    allowed_origins TEXT NOT NULL,
    store_content   INTEGER NOT NULL DEFAULT 0,
    retention_days  INTEGER NOT NULL DEFAULT 30,
    is_active       INTEGER NOT NULL DEFAULT 1,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
, turnstile_sitekey TEXT NULL, turnstile_secret TEXT NULL, allow_nojs INTEGER NOT NULL DEFAULT 0, contact_email TEXT NULL, confetti INTEGER NOT NULL DEFAULT 0, embed_copied TEXT NULL, embed_notice INTEGER NOT NULL DEFAULT 0, last_delivery TEXT NULL, delivery_alerts TEXT NULL);
INSERT INTO forms VALUES(1,'osf_15c74571103bb655980bd042fead7531','Contact','owner@example.com','["https://example.com"]',0,3,1,'2026-12-27 18:12:01','2026-12-27 18:12:01',NULL,NULL,0,NULL,0,NULL,0,NULL,NULL);
CREATE TABLE submissions (
    id         INTEGER PRIMARY KEY,
    form_id    INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    remote_ip  TEXT NOT NULL,
    origin     TEXT,
    user_agent TEXT,
    status     TEXT NOT NULL DEFAULT 'received',
    content    TEXT
, attempts INTEGER NOT NULL DEFAULT 0, last_attempt_at TEXT NULL, next_attempt_at TEXT NULL, last_error TEXT NULL, is_synthetic INTEGER NOT NULL DEFAULT 0, expires_at TEXT NULL);
CREATE TABLE rate_counters (
    bucket       TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    count        INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket, window_start)
);
CREATE TABLE admins (
    id             INTEGER PRIMARY KEY,
    email          TEXT NOT NULL UNIQUE,
    display_name   TEXT NOT NULL,
    password_hash  TEXT NOT NULL,
    totp_secret    TEXT NULL,
    totp_enabled   INTEGER NOT NULL DEFAULT 0,
    recovery_codes TEXT NULL,
    created_at     TEXT NOT NULL,
    updated_at     TEXT NOT NULL,
    last_login_at  TEXT NULL
, is_active INTEGER NOT NULL DEFAULT 1, totp_last_timestep INTEGER NULL);
INSERT INTO admins VALUES(1,'boss@example.com','The Boss','$2y$10$3hWDJI2.PY3DLMSgSbLjuOJQ20dXPStbzFTjc0yoNNDllCB.m4Y7W',NULL,0,NULL,'2026-12-27 18:12:01','2026-12-27 18:12:01',NULL,1,NULL);
INSERT INTO admins VALUES(2,'second@example.com','Second Admin','$2y$10$J.MnfrZqLPG9uAmy3cCK1.He9VF40kdW1XiJNemL6CAFgm.FKGf8C','JBSWY3DPEHPK3PXP',1,NULL,'2026-12-27 18:12:01','2026-12-27 18:12:01',NULL,1,NULL);
CREATE TABLE monitor_checks (
    id         INTEGER PRIMARY KEY,
    form_id    INTEGER NOT NULL,
    checked_at TEXT NOT NULL,
    ok         INTEGER NOT NULL,
    detail     TEXT
, kind TEXT NOT NULL DEFAULT 'canary');
CREATE TABLE app_state (
    name  VARCHAR(64) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL
);
INSERT INTO app_state VALUES('last_sweep','0');
INSERT INTO app_state VALUES('compact','1');
INSERT INTO app_state VALUES('clean_errors','1');
CREATE INDEX idx_submissions_form_created
    ON submissions (form_id, created_at);
CREATE INDEX idx_monitor_checks_form
    ON monitor_checks (form_id, id);
CREATE INDEX idx_monitor_checks_kind
    ON monitor_checks (form_id, kind, id);
COMMIT;
