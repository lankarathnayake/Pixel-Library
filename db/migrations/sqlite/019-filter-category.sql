-- Which categories a Tags-page filter shows in (no rows for a filter = every category).
CREATE TABLE IF NOT EXISTS filter_category (
	filter       TEXT NOT NULL,
	category_id  INTEGER NOT NULL REFERENCES category (id) ON DELETE CASCADE,
	PRIMARY KEY (filter, category_id)
);
