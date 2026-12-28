-- Migration 018: the public contact email is gone.
--
-- The embed code no longer has an email button. The addresses are deleted. The
-- column stays, unused, so that the files of an older version still work with this
-- schema. Websites with older code keep their button until the code is replaced.
UPDATE forms SET contact_email = NULL;
