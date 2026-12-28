-- Migration 018: a switch for Turnstile, and no public contact email any more.
--
-- turnstile_enabled is 1 or 0, as the admin set the switch. NULL means that it was
-- never set: then having both keys decides, as before this migration, so that keys
-- saved by an older version after a rollback do not end up switched off.
ALTER TABLE forms ADD COLUMN turnstile_enabled INTEGER NULL;
UPDATE forms SET turnstile_enabled = 1
 WHERE turnstile_sitekey IS NOT NULL AND turnstile_sitekey <> ''
   AND turnstile_secret IS NOT NULL AND turnstile_secret <> '';

-- The embed code no longer has an email button. The addresses are deleted. The
-- column stays, unused, so that the files of an older version still work with this
-- schema. Websites with older code keep their button until the code is replaced.
UPDATE forms SET contact_email = NULL;
