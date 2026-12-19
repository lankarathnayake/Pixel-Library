-- Tag card info IV: tags shown down the top right of term_id's card. Display only.
CREATE TABLE IF NOT EXISTS term_info4_tag (
	term_id        INT UNSIGNED NOT NULL,
	info4_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, info4_term_id),
	CONSTRAINT fk_ti4_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_ti4_tag FOREIGN KEY (info4_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
