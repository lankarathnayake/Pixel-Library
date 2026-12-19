-- Tag info V: tags added to files with term_id, never shown on its card.
CREATE TABLE IF NOT EXISTS term_info5_tag (
	term_id        INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	info5_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, info5_term_id)
);
