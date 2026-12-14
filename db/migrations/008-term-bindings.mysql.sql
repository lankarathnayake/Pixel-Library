-- Bound terms: adding term_id to a file also adds bound_term_id.
CREATE TABLE IF NOT EXISTS term_binding (
	term_id        INT UNSIGNED NOT NULL,
	bound_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, bound_term_id),
	CONSTRAINT fk_tb_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_tb_bound FOREIGN KEY (bound_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
