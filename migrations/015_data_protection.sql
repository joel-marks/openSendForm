-- Migration 015: openSendForm passes messages on; it does not keep them.
--
-- Columns that are no longer used are emptied, never dropped, so that the files of
-- an older version still work with this schema.
--
-- submissions.expires_at: when an undelivered message is deleted ('Y-m-d H:i:s'
-- UTC). NULL on messages from before this migration: the first sweep gives those a
-- full new period (see Privacy\Sweep). remote_ip and user_agent are not used any more.
--
-- forms.retention_days now means: keep undelivered messages for so many days (1 to
-- 5). forms.store_content is not used any more.
--
-- forms.last_delivery: the newest known delivery of the form, as JSON, so that it
-- survives the deletion of the records. forms.delivery_alerts: which alerts the
-- owner has had about the form, as JSON (see Monitor\MonitorService).
--
-- app_state: small facts about the installation itself. last_sweep is a unix time;
-- compact and clean_errors are one-time jobs that the sweep still has to do.
ALTER TABLE submissions ADD COLUMN expires_at TEXT NULL;

ALTER TABLE forms ADD COLUMN last_delivery TEXT NULL;

ALTER TABLE forms ADD COLUMN delivery_alerts TEXT NULL;

CREATE TABLE IF NOT EXISTS app_state (
    name  VARCHAR(64) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL
);

INSERT INTO app_state (name, value) VALUES ('last_sweep', '0'), ('compact', '1'), ('clean_errors', '1');

UPDATE forms SET retention_days = 3, store_content = 0;

UPDATE submissions SET remote_ip = '', user_agent = NULL;

UPDATE submissions SET content = NULL, next_attempt_at = NULL WHERE status = 'sent' OR is_synthetic = 1;

UPDATE submissions SET status = 'dead' WHERE is_synthetic = 1 AND status <> 'sent';

DELETE FROM rate_counters;
