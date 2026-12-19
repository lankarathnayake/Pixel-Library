-- Tag info V: tags added to files with term_id, never shown on its card.
CREATE TABLE IF NOT EXISTS term_info5_tag (
	term_id        INT UNSIGNED NOT NULL,
	info5_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, info5_term_id),
	CONSTRAINT fk_ti5_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_ti5_tag FOREIGN KEY (info5_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
