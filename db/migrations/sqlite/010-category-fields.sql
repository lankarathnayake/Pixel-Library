-- Custom fields belong to a category (NULL = every category, which is what existing fields keep).
-- The tables are rebuilt because SQLite cannot drop the old UNIQUE(name). The child goes first, so no value is cascaded away.
CREATE TABLE field_def_new (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,
	name        TEXT NOT NULL COLLATE UNICODE_CI,
	is_long     INTEGER NOT NULL DEFAULT 0,
	created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	category_id INTEGER NULL REFERENCES category (id) ON DELETE CASCADE,
	UNIQUE (category_id, name)
);
INSERT INTO field_def_new (id, name, is_long, created_at) SELECT id, name, is_long, created_at FROM field_def;

CREATE TABLE actor_field_value_new (
	term_id   INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	field_id  INTEGER NOT NULL REFERENCES field_def_new (id) ON DELETE CASCADE,
	value     TEXT NOT NULL,
	PRIMARY KEY (term_id, field_id)
);
INSERT INTO actor_field_value_new (term_id, field_id, value) SELECT term_id, field_id, value FROM actor_field_value;

DROP TABLE actor_field_value;
DROP TABLE field_def;
ALTER TABLE field_def_new RENAME TO field_def;
ALTER TABLE actor_field_value_new RENAME TO actor_field_value;
CREATE INDEX idx_afv_field ON actor_field_value (field_id);
