-- Copies of videos made by "Make a playable copy": one row per request. The original file is never touched.
CREATE TABLE IF NOT EXISTS convert_job (
	id          INTEGER PRIMARY KEY AUTOINCREMENT,
	media_id    INTEGER NOT NULL REFERENCES media (id) ON DELETE CASCADE,
	original_name TEXT NOT NULL DEFAULT '',        -- the original as it was when queued (the library entry may point to the copy later)
	original_path TEXT NOT NULL DEFAULT '',
	original_size INTEGER NOT NULL DEFAULT 0,
	status      TEXT NOT NULL DEFAULT 'queued',   -- queued, running, done, failed, cancelled
	quality     TEXT NOT NULL DEFAULT 'fast',     -- fast (graphics card) or best (CPU, slower)
	dest_dir    TEXT NOT NULL DEFAULT '',         -- '' = next to the original
	dest_path   TEXT NULL,                        -- the new file, once done
	how         TEXT NULL,                        -- copy (new container only), audio (audio converted) or video (re-encoded)
	progress    REAL NOT NULL DEFAULT 0,          -- 0..1
	error       TEXT NULL,
	out_size    INTEGER NULL,
	resolution  TEXT NULL,                        -- what was done with the finished copy: used, added or discarded
	created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
	started_at  TEXT NULL,
	finished_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_convert_job_status ON convert_job (status);
CREATE INDEX IF NOT EXISTS idx_convert_job_media ON convert_job (media_id);
