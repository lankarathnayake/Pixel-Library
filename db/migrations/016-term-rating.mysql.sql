-- A tag's own rating, 1 to 3 stars (empty = not rated).
ALTER TABLE term ADD COLUMN rating TINYINT NULL;
