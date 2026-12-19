-- Half-star own ratings (SQLite needs no change for this: its INTEGER column keeps 2.5 as it is).
ALTER TABLE term MODIFY rating DECIMAL(2,1) NULL;

-- When a file last got a tag (shown on tag cards). Kept up to date by a trigger; existing tags start from their newest file.
ALTER TABLE term ADD COLUMN last_file_at DATETIME NULL;
UPDATE term t SET t.last_file_at = (SELECT MAX(m.added_at) FROM media_term mt JOIN media m ON m.id = mt.media_id WHERE mt.term_id = t.id);
CREATE TRIGGER trg_media_term_last_file AFTER INSERT ON media_term FOR EACH ROW UPDATE term SET last_file_at = NOW() WHERE id = NEW.term_id;
