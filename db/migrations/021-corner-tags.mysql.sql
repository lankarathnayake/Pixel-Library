-- Corner tags ("Tag card info II" by default): shown down the top left of term_id's card. Like bound tags, adding term_id to a file also adds them.
CREATE TABLE IF NOT EXISTS term_corner_tag (
	term_id         INT UNSIGNED NOT NULL,
	corner_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, corner_term_id),
	CONSTRAINT fk_tct_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_tct_corner FOREIGN KEY (corner_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
