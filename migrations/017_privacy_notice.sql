-- Migration 017: the notice about personal data in the embed code.
--
-- All of these are public: they are part of the embed code (see Embed\EmbedCode).
-- NULL means not set.
--
-- website_owner: the name that visitors know, for the notice and the tick box.
-- privacy_url: the full https address of the website's privacy policy.
-- consent: 1 adds a required tick box to the embed code. Off by default.
-- consent_label: its text. NULL means the standard text, which has the owner's name.
ALTER TABLE forms ADD COLUMN website_owner TEXT NULL;

ALTER TABLE forms ADD COLUMN privacy_url TEXT NULL;

ALTER TABLE forms ADD COLUMN consent INTEGER NOT NULL DEFAULT 0;

ALTER TABLE forms ADD COLUMN consent_label TEXT NULL;
