-- System-wide settings (name -> value). First one: profile_max, how many profile tags make one star.
CREATE TABLE IF NOT EXISTS app_setting (
	name   TEXT PRIMARY KEY,
	value  TEXT NOT NULL
);
