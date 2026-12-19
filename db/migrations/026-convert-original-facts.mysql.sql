-- Playable copies: keep the original's details for a day after it goes to the Recycle Bin, so the comparison still works.
ALTER TABLE convert_job ADD COLUMN original_facts TEXT NULL;
ALTER TABLE convert_job ADD COLUMN original_facts_until DATETIME NULL;
