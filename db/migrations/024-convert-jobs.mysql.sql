-- Copies of videos made by "Make a playable copy": one row per request. The original file is never touched.
CREATE TABLE IF NOT EXISTS convert_job (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	media_id    INT UNSIGNED NOT NULL,
	original_name TEXT NOT NULL,
	original_path TEXT NOT NULL,
	original_size BIGINT NOT NULL DEFAULT 0,
	status      VARCHAR(12) NOT NULL DEFAULT 'queued',   -- queued, running, done, failed, cancelled
	quality     VARCHAR(8) NOT NULL DEFAULT 'fast',     -- fast (graphics card) or best (CPU, slower)
	dest_dir    TEXT NOT NULL,         -- '' = next to the original
	dest_path   TEXT NULL,                        -- the new file, once done
	how         VARCHAR(8) NULL,                        -- copy (new container only), audio (audio converted) or video (re-encoded)
	progress    DOUBLE NOT NULL DEFAULT 0,          -- 0..1
	error       TEXT NULL,
	out_size    BIGINT NULL,
	resolution  VARCHAR(12) NULL,                        -- what was done with the finished copy: used, added or discarded
	created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	started_at  DATETIME NULL,
	finished_at DATETIME NULL,
	PRIMARY KEY (id),
	KEY idx_convert_job_status (status),
	KEY idx_convert_job_media (media_id),
	CONSTRAINT fk_cj_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
