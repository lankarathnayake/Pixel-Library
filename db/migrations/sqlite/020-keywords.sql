-- Keywords that describe a file (searched by the library's search box; not tags).
CREATE TABLE IF NOT EXISTS keyword (
	id    INTEGER PRIMARY KEY AUTOINCREMENT,
	name  TEXT NOT NULL COLLATE UNICODE_CI UNIQUE
);
CREATE TABLE IF NOT EXISTS media_keyword (
	media_id    INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	keyword_id  INTEGER NOT NULL REFERENCES keyword (id) ON DELETE CASCADE,
	PRIMARY KEY (media_id, keyword_id)
);
CREATE INDEX IF NOT EXISTS idx_media_keyword_keyword ON media_keyword (keyword_id);
