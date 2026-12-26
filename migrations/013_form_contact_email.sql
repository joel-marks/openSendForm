-- Migration 013: optional per-form contact email.
-- Shown to visitors when the form cannot connect, so that they can write by
-- email instead. It is part of the embed code and therefore public, unlike
-- recipient_email. NULL means no address: the email buttons are left out.
ALTER TABLE forms ADD COLUMN contact_email TEXT NULL;
