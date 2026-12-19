-- Profile tags: tags shown on term_id's card. Display only - they are never added to files.
CREATE TABLE IF NOT EXISTS term_profile_tag (
	term_id          INT UNSIGNED NOT NULL,
	profile_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, profile_term_id),
	CONSTRAINT fk_tpt_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_tpt_profile FOREIGN KEY (profile_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
