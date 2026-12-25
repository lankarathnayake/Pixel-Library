-- Which moments of a video show a tag (marked in the viewer's preview grid).
CREATE TABLE IF NOT EXISTS frame_tag (
	media_id  INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	term_id   INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	time_sec  REAL NOT NULL,
	PRIMARY KEY (media_id, term_id, time_sec)
);
