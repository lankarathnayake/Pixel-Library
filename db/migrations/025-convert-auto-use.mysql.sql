-- Playable copies: switch the library to a finished copy and move the original to the Recycle Bin by itself.
ALTER TABLE convert_job ADD COLUMN auto_use TINYINT NOT NULL DEFAULT 0;
