-- The per-card order of bound / profile tags is replaced by one universal sort order per tag (empty = after the tags that have one).
ALTER TABLE term_binding DROP COLUMN sort_order;
ALTER TABLE term_profile_tag DROP COLUMN sort_order;
ALTER TABLE term ADD COLUMN sort_order INT NULL;
