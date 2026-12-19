-- Keywords that describe a file (searched by the library's search box; not tags).
CREATE TABLE IF NOT EXISTS keyword (
	id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
	name  VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS media_keyword (
	media_id    INT UNSIGNED NOT NULL,
	keyword_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (media_id, keyword_id),
	KEY idx_media_keyword_keyword (keyword_id),
	CONSTRAINT fk_mk_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE,
	CONSTRAINT fk_mk_keyword FOREIGN KEY (keyword_id) REFERENCES keyword (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
