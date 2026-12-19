-- Tag card info IV: tags shown down the top right of term_id's card. Display only.
CREATE TABLE IF NOT EXISTS term_info4_tag (
	term_id        INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	info4_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, info4_term_id)
);
