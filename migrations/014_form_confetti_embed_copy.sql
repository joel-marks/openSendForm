-- Migration 014: confetti, and what was last copied of the embed code.
--
-- confetti: celebrate a sent message. Sent with the token reply, so it is not
-- part of the embed code. Off by default.
--
-- embed_copied: the embed code that the admin last copied to the website, as JSON
-- (see Embed\EmbedStatus): a fingerprint and the settings behind it. NULL means
-- that nothing is recorded.
--
-- embed_notice: 1 for forms from before this migration, whose websites have
-- older embed code. Copying the code or dismissing the notice sets it to 0.
ALTER TABLE forms ADD COLUMN confetti INTEGER NOT NULL DEFAULT 0;

ALTER TABLE forms ADD COLUMN embed_copied TEXT NULL;

ALTER TABLE forms ADD COLUMN embed_notice INTEGER NOT NULL DEFAULT 0;

UPDATE forms SET embed_notice = 1;
