-- Bound terms: adding term_id to a file also adds bound_term_id.
CREATE TABLE term_binding (
	term_id        INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	bound_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, bound_term_id)
);
