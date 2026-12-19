-- When a file last got a tag (shown on tag cards). Kept up to date by a trigger; existing tags start from their newest file.
ALTER TABLE term ADD COLUMN last_file_at TEXT;
UPDATE term SET last_file_at = (SELECT MAX(m.added_at) FROM media_term mt JOIN media m ON m.id = mt.media_id WHERE mt.term_id = term.id);
CREATE TRIGGER trg_media_term_last_file AFTER INSERT ON media_term BEGIN
	UPDATE term SET last_file_at = datetime('now', 'localtime') WHERE id = NEW.term_id;
END;
