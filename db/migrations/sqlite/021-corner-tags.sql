-- Corner tags ("Tag card info II" by default): shown down the top left of term_id's card. Like bound tags, adding term_id to a file also adds them.
CREATE TABLE IF NOT EXISTS term_corner_tag (
	term_id         INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	corner_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, corner_term_id)
);
