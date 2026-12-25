<?php
/**
 * Copy this file to config.local.php and change what you need.
 * config.local.php is git-ignored and loaded first by config.php, so
 * anything defined here overrides the defaults in config.php.
 * NEVER commit config.local.php.
 *
 * For the standalone setup (start.bat + SQLite) you need none of this except, perhaps, the time zone and ffmpeg.
 */

// ---- Timezone (PHP timezone identifier) ----
define('APP_TIMEZONE', 'UTC');

// ---- Video previews: full paths if ffmpeg/ffprobe are not on the PATH ----
// define('FFMPEG_PATH', 'C:\ffmpeg\bin\ffmpeg.exe');
// ---- Tag suggestions in the viewer (optional): llama.cpp's llama-server and a vision model, all on this computer ----
// define('AI_SERVER', 'C:\\llm\\bin\\llama-server.exe');
// define('AI_MODEL', 'C:\\llm\\models\\vision-model.gguf');
// define('AI_MMPROJ', 'C:\\llm\\models\\mmproj.gguf');
// define('AI_FRAMES', 30); // fewer is faster, more sees more of the video
// define('AI_CATEGORY', 'Tags'); // suggestions are chosen only from this category's tags

// ---- Tag classifier learned from your own library (optional): a Python with torch, transformers and scikit-learn ----
// define('CLASSIFIER_PYTHON', 'C:\\llm\\venv\\Scripts\\python.exe');

// define('FFPROBE_PATH', 'C:\ffmpeg\bin\ffprobe.exe');

// ---- Optional: limit the folder picker to these folders ----
// define('BROWSE_ROOTS', ['D:\\Videos', 'E:\\Photos']);

// ---- Optional: keep the database somewhere else (default: storage/pixel-library.sqlite) ----
// define('DB_FILE', 'D:\\Library\\pixel-library.sqlite');

// ---- Optional: use MySQL / MariaDB instead of SQLite (load db/schema.mysql.sql first) ----
// define('DB_DRIVER', 'mysql');
// define('DB_HOST', 'localhost');
// define('DB_USER', 'pixel_library');
// define('DB_PASS', 'a-strong-password');
// define('DB_NAME', 'pixel_library');

// ---- Only when served from a sub-folder by Apache: its URL path scopes the session cookie ----
// define('APP_URL', 'http://localhost/Pixel-Library');

// ---- Development only: show internal error details in API responses ----
// define('APP_DEBUG', true);
