-- A database made by the released 0.7.0 code, through its own routes: messages that were
-- sent (one kept, one not), given up on, failed and never tried, a failed probe of the
-- monitor, and a failed sign-in. All names and addresses are made up.
PRAGMA foreign_keys=OFF;
BEGIN TRANSACTION;
CREATE TABLE schema_migrations (
    version    INTEGER PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO schema_migrations VALUES(1,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(2,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(3,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(4,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(5,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(6,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(7,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(8,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(9,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(10,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(11,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(12,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(13,'2023-11-14 22:13:20');
INSERT INTO schema_migrations VALUES(14,'2023-11-14 22:13:20');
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
, turnstile_sitekey TEXT NULL, turnstile_secret TEXT NULL, allow_nojs INTEGER NOT NULL DEFAULT 0, contact_email TEXT NULL, confetti INTEGER NOT NULL DEFAULT 0, embed_copied TEXT NULL, embed_notice INTEGER NOT NULL DEFAULT 0);
INSERT INTO forms VALUES(1,'osf_a7b3bc6bb9d861ad557b1e2371016efd','Kept','kept@example.com','["https://example.com"]',1,365,1,'2023-11-14 22:13:20','2023-11-14 22:13:20',NULL,NULL,0,NULL,0,NULL,0);
INSERT INTO forms VALUES(2,'osf_5c6a2d2d1633cd9b71c0b7138e3aa233','Contact','owner@example.com','["https://example.com"]',0,30,1,'2023-11-14 22:13:20','2023-11-14 22:13:20',NULL,NULL,0,NULL,0,NULL,0);
CREATE TABLE submissions (
    id         INTEGER PRIMARY KEY,
    form_id    INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    remote_ip  TEXT NOT NULL,
    origin     TEXT,
    user_agent TEXT,
    status     TEXT NOT NULL DEFAULT 'received',
    content    TEXT
, attempts INTEGER NOT NULL DEFAULT 0, last_attempt_at TEXT NULL, next_attempt_at TEXT NULL, last_error TEXT NULL, is_synthetic INTEGER NOT NULL DEFAULT 0);
INSERT INTO submissions VALUES(1,1,'2023-11-14 22:13:25','203.0.113.7','https://example.com','Browser of Sent','sent','{"name":"Sent","email":"sent@visitor.example","message":"Secret of Sent"}',1,'2023-11-14 22:13:25',NULL,NULL,0);
INSERT INTO submissions VALUES(2,2,'2023-11-14 22:13:30','203.0.113.7','https://example.com','Browser of Sentplain','sent',NULL,1,'2023-11-14 22:13:30',NULL,NULL,0);
INSERT INTO submissions VALUES(3,2,'2023-11-14 22:13:35','2001:db8::7','https://example.com','Browser of Dead','dead','{"name":"Dead","email":"dead@visitor.example","message":"Secret of Dead"}',5,'2023-11-15 06:13:35',NULL,'550 <dead@visitor.example> refused by owner@example.com',0);
INSERT INTO submissions VALUES(4,2,'2023-11-15 10:13:40','203.0.113.7','https://example.com','Browser of Failed','failed','{"name":"Failed","email":"failed@visitor.example","message":"Secret of Failed"}',1,'2023-11-15 10:13:40','2023-11-15 10:14:40','450 <failed@visitor.example> try later',0);
INSERT INTO submissions VALUES(5,2,'2023-11-15 10:13:45','127.0.0.1','https://example.com','Browser of Probe','failed','{"name":"Probe","email":"probe@visitor.example","message":"Secret of Probe"}',1,'2023-11-15 10:13:45','2023-11-15 10:14:45','smtp down',1);
INSERT INTO submissions VALUES(6,2,'2023-11-15 10:13:50','203.0.113.8','https://example.com','Browser of Received','received','{"name":"Received","email":"received@visitor.example","message":"Secret of Received"}',0,NULL,NULL,NULL,0);
CREATE TABLE rate_counters (
    bucket       TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    count        INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket, window_start)
);
INSERT INTO rate_counters VALUES('form:osf_a7b3bc6bb9d861ad557b1e2371016efd',1699999200,1);
INSERT INTO rate_counters VALUES('ip:2001:db8::7',1699999980,1);
INSERT INTO rate_counters VALUES('ip:203.0.113.7',1700043180,1);
INSERT INTO rate_counters VALUES('form:osf_5c6a2d2d1633cd9b71c0b7138e3aa233',1700042400,3);
INSERT INTO rate_counters VALUES('ip:127.0.0.1',1700043180,1);
INSERT INTO rate_counters VALUES('ip:203.0.113.8',1700043180,1);
INSERT INTO rate_counters VALUES('adminlogin:ip:198.51.100.9',1700042400,1);
INSERT INTO rate_counters VALUES('adminlogin:email:boss@example.com',1700042400,1);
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
INSERT INTO admins VALUES(1,'boss@example.com','The Boss','$2y$10$eqDMqJWwxILJQlFEdfpDxezTw80GMRGJalv3IGUkyT8FQP6zOORIq',NULL,0,NULL,'2023-11-14 22:13:20','2023-11-14 22:13:20',NULL,1,NULL);
CREATE TABLE monitor_checks (
    id         INTEGER PRIMARY KEY,
    form_id    INTEGER NOT NULL,
    checked_at TEXT NOT NULL,
    ok         INTEGER NOT NULL,
    detail     TEXT
, kind TEXT NOT NULL DEFAULT 'canary');
INSERT INTO monitor_checks VALUES(1,2,'2023-11-15 10:13:50',0,'failed','form');
CREATE INDEX idx_submissions_form_created
    ON submissions (form_id, created_at);
CREATE INDEX idx_monitor_checks_form
    ON monitor_checks (form_id, id);
CREATE INDEX idx_monitor_checks_kind
    ON monitor_checks (form_id, kind, id);
COMMIT;
