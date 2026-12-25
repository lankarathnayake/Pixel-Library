-- Pixel Library schema for SQLite. You never have to apply this by hand: core/Db.php runs it when it finds an empty
-- database file (and runs db/migrations/sqlite/NNN-*.sql when the file is older than Db::SCHEMA_VERSION).
--
-- UNICODE_CI is a collation core/Db.php registers on every connection (case-insensitive for any letter, like MySQL's
-- utf8mb4_unicode_ci). Timestamps are local time, as MySQL's were. Other tools that open this file (sqlite3.exe, DB Browser) do not know it and will refuse to
-- read or sort those columns - use them through the app, or register a collation of that name first.

-- A registered file. Only the location + metadata is stored - never the file itself.
CREATE TABLE media (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,   -- never reused: video preview folders are named after it
	path        TEXT NOT NULL,                       -- absolute path as it exists on disk
	path_hash   TEXT NOT NULL,                       -- sha1 of the path (lower-cased on Windows); dedupe key
	name        TEXT NOT NULL COLLATE UNICODE_CI,    -- file name incl. extension
	ext         TEXT NOT NULL,
	type        TEXT NOT NULL CHECK (type IN ('image', 'video')),
	size        INTEGER NOT NULL DEFAULT 0,
	file_mtime  TEXT NULL,                           -- file's last-modified time when registered
	width       INTEGER NULL,                        -- images only
	height      INTEGER NULL,
	duration    REAL NULL,                           -- videos only: length in seconds (filled when previews are made)
	is_missing  INTEGER NOT NULL DEFAULT 0,          -- file no longer found at `path`
	is_favorite INTEGER NOT NULL DEFAULT 0,          -- the heart in the viewer (1 = favourite)
	thumb_status      INTEGER NOT NULL DEFAULT 0,    -- videos: 0 pending, 1 done, 2 failed, 3 in progress
	thumb_claimed_at  TEXT NULL,                     -- when a worker took it (stale claims are retried)
	content_hash      TEXT NULL,                     -- duplicate finder: hash of size + sampled bytes (NULL = not hashed yet)
	added_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);
CREATE UNIQUE INDEX uq_media_path_hash ON media (path_hash);
CREATE INDEX idx_media_type ON media (type);
CREATE INDEX idx_media_name ON media (name);
CREATE INDEX idx_media_added ON media (added_at);
CREATE INDEX idx_media_missing ON media (is_missing);
CREATE INDEX idx_media_favorite ON media (is_favorite);
CREATE INDEX idx_media_thumb_status ON media (thumb_status);
CREATE INDEX idx_media_hash ON media (content_hash);
CREATE INDEX idx_media_size ON media (size);

-- Preview frames of a video, taken at evenly spaced points. The files live in
-- storage/thumbs/video/<media_id>/ ; this table is the pointer to them.
CREATE TABLE media_thumb (
	media_id  INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	idx       INTEGER NOT NULL,                      -- 0-based order along the video
	time_sec  REAL NOT NULL,                         -- position in the video this frame was taken from
	file      TEXT NOT NULL,                         -- file name inside that folder
	PRIMARY KEY (media_id, idx)
);

-- A kind of label: "Tags", "Actors", "Studios"... user-defined.
CREATE TABLE category (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,
	name        TEXT NOT NULL COLLATE UNICODE_CI UNIQUE,
	created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	photo       TEXT, -- picture of the Home card: a file name in storage/actors
	placeholder TEXT  -- shown for this category's tags that have no photo
);

-- A label inside a category: the tag "beach", the actor "Jane Doe".
CREATE TABLE term (
	id           INTEGER PRIMARY KEY AUTOINCREMENT,
	category_id  INTEGER NOT NULL REFERENCES category (id) ON DELETE CASCADE,
	name         TEXT NOT NULL COLLATE UNICODE_CI,
	created_at   TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	sort_order   INTEGER, -- where the tag's little picture goes on cards; empty = after the tags that have a number
	rating       INTEGER, -- 0.5 to 3 stars; empty = not rated
	last_file_at TEXT,    -- when a file last got this tag (set by the trigger on media_term)
	UNIQUE (category_id, name)
);

-- Which labels a file carries.
CREATE TABLE media_term (
	media_id  INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	term_id   INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (media_id, term_id)
);
CREATE INDEX idx_media_term_term ON media_term (term_id);
CREATE TRIGGER trg_media_term_last_file AFTER INSERT ON media_term BEGIN
	UPDATE term SET last_file_at = datetime('now', 'localtime') WHERE id = NEW.term_id;
END;

-- Actor profiles: photo and notes (custom text fields are below).
CREATE TABLE actor_profile (
	term_id    INTEGER PRIMARY KEY REFERENCES term (id) ON DELETE CASCADE,
	notes      TEXT NULL,
	photo      TEXT NULL                             -- stored file name under storage/actors/ (NULL = no photo)
);

-- A custom text field ("Nationality", "Height", ...) that the profiles of one category have (NULL = of every category).
CREATE TABLE field_def (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,
	name        TEXT NOT NULL COLLATE UNICODE_CI,
	is_long     INTEGER NOT NULL DEFAULT 0,          -- 1 = multi-line text box
	created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	category_id INTEGER NULL REFERENCES category (id) ON DELETE CASCADE,
	UNIQUE (category_id, name)
);

CREATE TABLE actor_field_value (
	term_id   INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	field_id  INTEGER NOT NULL REFERENCES field_def (id) ON DELETE CASCADE,
	value     TEXT NOT NULL,
	PRIMARY KEY (term_id, field_id)
);
CREATE INDEX idx_afv_field ON actor_field_value (field_id);

-- Folders you added, so they can be rescanned for new files.
CREATE TABLE library_folder (
	id           INTEGER PRIMARY KEY AUTOINCREMENT,
	path         TEXT NOT NULL COLLATE UNICODE_CI,
	path_hash    TEXT NOT NULL,
	is_recursive INTEGER NOT NULL DEFAULT 1,
	added_at     TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	last_scan    TEXT NULL,
	last_found   INTEGER NULL                         -- how many NEW files the last scan found
);
CREATE UNIQUE INDEX uq_folder_hash ON library_folder (path_hash);

-- Playlists: ordered lists of files, exportable as .m3u8 for VLC / PotPlayer.
CREATE TABLE playlist (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,
	name        TEXT NOT NULL COLLATE UNICODE_CI UNIQUE,
	created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE playlist_item (
	playlist_id  INTEGER NOT NULL REFERENCES playlist (id) ON DELETE CASCADE,
	media_id     INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	position     INTEGER NOT NULL,
	PRIMARY KEY (playlist_id, media_id)
);
CREATE INDEX idx_pi_position ON playlist_item (playlist_id, position);
CREATE INDEX idx_pi_media ON playlist_item (media_id);

-- Which file extensions the app registers (edited on the Settings page). Must stay identical to MediaTypes::DEFAULTS.
CREATE TABLE media_format (
	ext   TEXT PRIMARY KEY,                                    -- lower case, no dot
	type  TEXT NOT NULL CHECK (type IN ('image', 'video')),
	mime  TEXT NOT NULL                                        -- what the file is served as
);
INSERT INTO media_format (ext, type, mime) VALUES
	('jpg', 'image', 'image/jpeg'), ('jpeg', 'image', 'image/jpeg'), ('png', 'image', 'image/png'), ('gif', 'image', 'image/gif'),
	('webp', 'image', 'image/webp'), ('bmp', 'image', 'image/bmp'), ('avif', 'image', 'image/avif'),
	('mp4', 'video', 'video/mp4'), ('m4v', 'video', 'video/mp4'), ('webm', 'video', 'video/webm'), ('ogv', 'video', 'video/ogg'),
	('mov', 'video', 'video/quicktime'), ('mkv', 'video', 'video/x-matroska'), ('avi', 'video', 'video/x-msvideo'),
	('wmv', 'video', 'video/x-ms-wmv'), ('ts', 'video', 'video/mp2t');

-- Starter categories (add, rename or delete freely in the Manage page).
INSERT INTO category (name) VALUES ('Tags'), ('Actors');

-- Bound terms: adding term_id to a file also adds bound_term_id.
CREATE TABLE term_binding (
	term_id        INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	bound_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, bound_term_id)
);

-- Profile tags: tags shown on term_id's card. Display only - they are never added to files.
CREATE TABLE term_profile_tag (
	term_id          INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	profile_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, profile_term_id)
);

-- Corner tags ("Tag card info II" by default): shown down the top left of term_id's card. Like bound tags, adding term_id to a file also adds them.
CREATE TABLE term_corner_tag (
	term_id         INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	corner_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, corner_term_id)
);

-- Tag card info IV: tags shown down the top right of term_id's card. Display only.
CREATE TABLE term_info4_tag (
	term_id        INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	info4_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, info4_term_id)
);

-- Tag info V: tags added to files with term_id, never shown on its card.
CREATE TABLE term_info5_tag (
	term_id        INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	info5_term_id  INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	PRIMARY KEY (term_id, info5_term_id)
);

-- System-wide settings (name -> value).
CREATE TABLE app_setting (
	name   TEXT PRIMARY KEY,
	value  TEXT NOT NULL
);

-- Which categories a Tags-page filter shows in (no rows for a filter = every category).
CREATE TABLE filter_category (
	filter       TEXT NOT NULL,
	category_id  INTEGER NOT NULL REFERENCES category (id) ON DELETE CASCADE,
	PRIMARY KEY (filter, category_id)
);

-- Keywords that describe a file (searched by the library's search box; not tags).
CREATE TABLE keyword (
	id    INTEGER PRIMARY KEY AUTOINCREMENT,
	name  TEXT NOT NULL COLLATE UNICODE_CI UNIQUE
);
CREATE TABLE media_keyword (
	media_id    INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	keyword_id  INTEGER NOT NULL REFERENCES keyword (id) ON DELETE CASCADE,
	PRIMARY KEY (media_id, keyword_id)
);
CREATE INDEX idx_media_keyword_keyword ON media_keyword (keyword_id);

-- Copies of videos made by "Make a playable copy": one row per request. The original file is never touched.
CREATE TABLE convert_job (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,
	media_id    INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	original_name TEXT NOT NULL DEFAULT '',        -- the original as it was when queued (the library entry may point to the copy later)
	original_path TEXT NOT NULL DEFAULT '',
	original_size INTEGER NOT NULL DEFAULT 0,
	auto_use    INTEGER NOT NULL DEFAULT 0,       -- 1 = when the copy checks out, the library uses it and the original goes to the Recycle Bin
	status      TEXT NOT NULL DEFAULT 'queued',   -- queued, running, done, failed, cancelled
	quality     TEXT NOT NULL DEFAULT 'fast',     -- fast (graphics card) or best (CPU, slower)
	dest_dir    TEXT NOT NULL DEFAULT '',         -- '' = next to the original
	dest_path   TEXT NULL,                        -- the new file, once done
	how         TEXT NULL,                        -- copy (new container only), audio (audio converted) or video (re-encoded)
	progress    REAL NOT NULL DEFAULT 0,          -- 0..1
	error       TEXT NULL,
	out_size    INTEGER NULL,
	original_facts TEXT NULL,                     -- the original's details (JSON), kept one day after it went to the Recycle Bin
	original_facts_until TEXT NULL,               -- when those details are dropped
	resolution  TEXT NULL,                        -- what was done with the finished copy: used, added or discarded
	created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	started_at  TEXT NULL,
	finished_at TEXT NULL
);
CREATE INDEX idx_convert_job_status ON convert_job (status);
CREATE INDEX idx_convert_job_media ON convert_job (media_id);

-- Which moments of a video show a tag (marked in the viewer's preview grid).
CREATE TABLE frame_tag (
	media_id  INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	term_id   INTEGER NOT NULL REFERENCES term (id) ON DELETE CASCADE,
	time_sec  REAL NOT NULL,
	PRIMARY KEY (media_id, term_id, time_sec)
);

PRAGMA user_version = 27;
