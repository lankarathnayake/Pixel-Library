-- Profile tags: tags shown on term_id's card. Display only - they are never added to files.
CREATE TABLE term_profile_tag (
	term_id          INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	profile_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, profile_term_id)
);
