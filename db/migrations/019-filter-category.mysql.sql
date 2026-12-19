-- Which categories a Tags-page filter shows in (no rows for a filter = every category).
CREATE TABLE IF NOT EXISTS filter_category (
	filter       VARCHAR(16) NOT NULL,
	category_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (filter, category_id),
	CONSTRAINT fk_fc_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
