-- System-wide settings (name -> value). First one: profile_max, how many profile tags make one star.
CREATE TABLE IF NOT EXISTS app_setting (
	name   VARCHAR(64) NOT NULL PRIMARY KEY,
	value  VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
