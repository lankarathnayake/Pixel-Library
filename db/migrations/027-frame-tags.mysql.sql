-- Which moments of a video show a tag (marked in the viewer's preview grid).
CREATE TABLE IF NOT EXISTS frame_tag (
	media_id  INT UNSIGNED NOT NULL,
	term_id   INT UNSIGNED NOT NULL,
	time_sec  DECIMAL(10,2) NOT NULL,
	PRIMARY KEY (media_id, term_id, time_sec),
	CONSTRAINT fk_ft_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE,
	CONSTRAINT fk_ft_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
