-- Pixel Library schema. Apply to an empty database, e.g.:
--   mysql -u root -e "CREATE DATABASE pixel_library CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
--   mysql -u root pixel_library < db/schema.mysql.sql

-- A registered file. Only the location + metadata is stored - never the file itself.
CREATE TABLE IF NOT EXISTS media (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	path        VARCHAR(2048) NOT NULL,           -- absolute path as it exists on disk
	path_hash   CHAR(40) NOT NULL,                -- sha1 of the path (lower-cased on Windows); dedupe key
	name        VARCHAR(255) NOT NULL,            -- file name incl. extension
	ext         VARCHAR(10) NOT NULL,
	type        ENUM('image','video') NOT NULL,
	size        BIGINT UNSIGNED NOT NULL DEFAULT 0,
	file_mtime  DATETIME NULL,                    -- file's last-modified time when registered
	width       INT UNSIGNED NULL,                -- images only
	height      INT UNSIGNED NULL,
	duration    DECIMAL(10,2) NULL,               -- videos only: length in seconds (filled when previews are made)
	is_missing  TINYINT(1) NOT NULL DEFAULT 0,    -- file no longer found at `path`
	is_favorite TINYINT(1) NOT NULL DEFAULT 0,    -- the heart in the viewer (1 = favourite)
	thumb_status      TINYINT NOT NULL DEFAULT 0, -- videos: 0 pending, 1 done, 2 failed, 3 in progress
	thumb_claimed_at  DATETIME NULL,              -- when a worker took it (stale claims are retried)
	content_hash      CHAR(40) NULL,              -- duplicate finder: hash of size + sampled bytes (NULL = not hashed yet)
	added_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (id),
	UNIQUE KEY uq_media_path_hash (path_hash),
	KEY idx_media_type (type),
	KEY idx_media_name (name),
	KEY idx_media_added (added_at),
	KEY idx_media_missing (is_missing),
	KEY idx_media_favorite (is_favorite),
	KEY idx_media_thumb_status (thumb_status),
	KEY idx_media_hash (content_hash),
	KEY idx_media_size (size)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preview frames of a video, taken at evenly spaced points. The files live in
-- storage/thumbs/video/<media_id>/ ; this table is the pointer to them.
CREATE TABLE IF NOT EXISTS media_thumb (
	media_id  INT UNSIGNED NOT NULL,
	idx       SMALLINT UNSIGNED NOT NULL,        -- 0-based order along the video
	time_sec  DECIMAL(10,2) NOT NULL,            -- position in the video this frame was taken from
	file      VARCHAR(100) NOT NULL,             -- file name inside that folder
	PRIMARY KEY (media_id, idx),
	CONSTRAINT fk_thumb_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A kind of label: "Tags", "Actors", "Studios"... user-defined.
CREATE TABLE IF NOT EXISTS category (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	name        VARCHAR(100) NOT NULL,
	created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (id),
	UNIQUE KEY uq_category_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A label inside a category: the tag "beach", the actor "Jane Doe".
CREATE TABLE IF NOT EXISTS term (
	id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
	category_id  INT UNSIGNED NOT NULL,
	name         VARCHAR(100) NOT NULL,
	created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	sort_order   INT NULL, -- where the tag's little picture goes on cards; empty = after the tags that have a number
	rating       DECIMAL(2,1) NULL, -- 0.5 to 3 stars; empty = not rated
	last_file_at DATETIME NULL, -- when a file last got this tag (set by the trigger on media_term)
	PRIMARY KEY (id),
	UNIQUE KEY uq_term_category_name (category_id, name),
	CONSTRAINT fk_term_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which labels a file carries.
CREATE TABLE IF NOT EXISTS media_term (
	media_id  INT UNSIGNED NOT NULL,
	term_id   INT UNSIGNED NOT NULL,
	PRIMARY KEY (media_id, term_id),
	KEY idx_media_term_term (term_id),
	CONSTRAINT fk_mt_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE,
	CONSTRAINT fk_mt_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Actor profiles: photo and notes (custom text fields are below).
CREATE TABLE IF NOT EXISTS actor_profile (
	term_id    INT UNSIGNED NOT NULL,
	notes      TEXT NULL,
	photo      VARCHAR(60) NULL,                   -- stored file name under storage/actors/ (NULL = no photo)
	PRIMARY KEY (term_id),
	CONSTRAINT fk_ap_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A custom text field you define once ("Nationality", "Height", ...) that the profiles of one category have (NULL = of every category).
CREATE TABLE IF NOT EXISTS field_def (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	name        VARCHAR(100) NOT NULL,
	is_long     TINYINT(1) NOT NULL DEFAULT 0,     -- 1 = multi-line text box
	created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	category_id INT UNSIGNED NULL,                -- NULL = every category
	PRIMARY KEY (id),
	UNIQUE KEY uq_field_name (category_id, name),
	CONSTRAINT fk_fd_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS actor_field_value (
	term_id   INT UNSIGNED NOT NULL,
	field_id  INT UNSIGNED NOT NULL,
	value     TEXT NOT NULL,
	PRIMARY KEY (term_id, field_id),
	KEY idx_afv_field (field_id),
	CONSTRAINT fk_afv_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_afv_field FOREIGN KEY (field_id) REFERENCES field_def (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Folders you added, so they can be rescanned for new files.
CREATE TABLE IF NOT EXISTS library_folder (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	path        VARCHAR(2048) NOT NULL,
	path_hash   CHAR(40) NOT NULL,
	is_recursive TINYINT(1) NOT NULL DEFAULT 1,
	added_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	last_scan   DATETIME NULL,
	last_found  INT UNSIGNED NULL,              -- how many NEW files the last scan found
	PRIMARY KEY (id),
	UNIQUE KEY uq_folder_hash (path_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Playlists: ordered lists of files, exportable as .m3u8 for VLC / PotPlayer.
CREATE TABLE IF NOT EXISTS playlist (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	name        VARCHAR(100) NOT NULL,
	created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (id),
	UNIQUE KEY uq_playlist_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS playlist_item (
	playlist_id  INT UNSIGNED NOT NULL,
	media_id     INT UNSIGNED NOT NULL,
	position     INT UNSIGNED NOT NULL,
	PRIMARY KEY (playlist_id, media_id),
	KEY idx_pi_position (playlist_id, position),
	KEY idx_pi_media (media_id),
	CONSTRAINT fk_pi_playlist FOREIGN KEY (playlist_id) REFERENCES playlist (id) ON DELETE CASCADE,
	CONSTRAINT fk_pi_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which file extensions the app registers (edited on the Settings page). Must stay identical to MediaTypes::DEFAULTS.
CREATE TABLE IF NOT EXISTS media_format (
	ext   VARCHAR(10) NOT NULL,                                -- lower case, no dot
	type  ENUM('image','video') NOT NULL,
	mime  VARCHAR(100) NOT NULL,                               -- what the file is served as
	PRIMARY KEY (ext)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO media_format (ext, type, mime) VALUES
	('jpg', 'image', 'image/jpeg'), ('jpeg', 'image', 'image/jpeg'), ('png', 'image', 'image/png'), ('gif', 'image', 'image/gif'),
	('webp', 'image', 'image/webp'), ('bmp', 'image', 'image/bmp'), ('avif', 'image', 'image/avif'),
	('mp4', 'video', 'video/mp4'), ('m4v', 'video', 'video/mp4'), ('webm', 'video', 'video/webm'), ('ogv', 'video', 'video/ogg'),
	('mov', 'video', 'video/quicktime'), ('mkv', 'video', 'video/x-matroska'), ('avi', 'video', 'video/x-msvideo'),
	('wmv', 'video', 'video/x-ms-wmv'), ('ts', 'video', 'video/mp2t');

-- Starter categories (add, rename or delete freely in the Manage page). Plain INSERT so it stays portable.
INSERT INTO category (name) VALUES ('Tags'), ('Actors');

-- Bound terms: adding term_id to a file also adds bound_term_id.
CREATE TABLE IF NOT EXISTS term_binding (
	term_id        INT UNSIGNED NOT NULL,
	bound_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, bound_term_id),
	CONSTRAINT fk_tb_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_tb_bound FOREIGN KEY (bound_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Picture of a category's card on the Home page.
ALTER TABLE category ADD COLUMN photo VARCHAR(64) NULL;
ALTER TABLE category ADD COLUMN placeholder VARCHAR(64) NULL;

-- Profile tags: tags shown on term_id's card. Display only - they are never added to files.
CREATE TABLE IF NOT EXISTS term_profile_tag (
	term_id          INT UNSIGNED NOT NULL,
	profile_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, profile_term_id),
	CONSTRAINT fk_tpt_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_tpt_profile FOREIGN KEY (profile_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Corner tags ("Tag card info II" by default): shown down the top left of term_id's card. Like bound tags, adding term_id to a file also adds them.
CREATE TABLE IF NOT EXISTS term_corner_tag (
	term_id         INT UNSIGNED NOT NULL,
	corner_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, corner_term_id),
	CONSTRAINT fk_tct_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_tct_corner FOREIGN KEY (corner_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tag card info IV: tags shown down the top right of term_id's card. Display only.
CREATE TABLE IF NOT EXISTS term_info4_tag (
	term_id        INT UNSIGNED NOT NULL,
	info4_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, info4_term_id),
	CONSTRAINT fk_ti4_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_ti4_tag FOREIGN KEY (info4_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tag info V: tags added to files with term_id, never shown on its card.
CREATE TABLE IF NOT EXISTS term_info5_tag (
	term_id        INT UNSIGNED NOT NULL,
	info5_term_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (term_id, info5_term_id),
	CONSTRAINT fk_ti5_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE,
	CONSTRAINT fk_ti5_tag FOREIGN KEY (info5_term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- System-wide settings (name -> value).
CREATE TABLE IF NOT EXISTS app_setting (
	name   VARCHAR(64) NOT NULL PRIMARY KEY,
	value  VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER trg_media_term_last_file AFTER INSERT ON media_term FOR EACH ROW UPDATE term SET last_file_at = NOW() WHERE id = NEW.term_id;

-- Which categories a Tags-page filter shows in (no rows for a filter = every category).
CREATE TABLE IF NOT EXISTS filter_category (
	filter       VARCHAR(16) NOT NULL,
	category_id  INT UNSIGNED NOT NULL,
	PRIMARY KEY (filter, category_id),
	CONSTRAINT fk_fc_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- Copies of videos made by "Make a playable copy": one row per request. The original file is never touched.
CREATE TABLE IF NOT EXISTS convert_job (
	id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	media_id    INT UNSIGNED NOT NULL,
	original_name TEXT NOT NULL,
	original_path TEXT NOT NULL,
	original_size BIGINT NOT NULL DEFAULT 0,
	auto_use    TINYINT NOT NULL DEFAULT 0,
	original_facts TEXT NULL,
	original_facts_until DATETIME NULL,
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

-- Which moments of a video show a tag (marked in the viewer's preview grid).
CREATE TABLE frame_tag (
	media_id  INT UNSIGNED NOT NULL,
	term_id   INT UNSIGNED NOT NULL,
	time_sec  DECIMAL(10,2) NOT NULL,
	PRIMARY KEY (media_id, term_id, time_sec),
	CONSTRAINT fk_ft_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE,
	CONSTRAINT fk_ft_term FOREIGN KEY (term_id) REFERENCES term (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
