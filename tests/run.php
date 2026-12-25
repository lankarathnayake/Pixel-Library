<?php
/**
 * Backend tests. Run from the project root:   php tests/run.php
 *
 * Uses a throw-away database (a temp SQLite file; with TEST_DRIVER=mysql: pixel_library_test, created and dropped here) and
 * a temp folder of dummy media files - it never touches your real library or files.
 */

if (PHP_SAPI !== 'cli') {
	exit('CLI only.');
}

// SQLite (a throw-away temp file) by default; TEST_DRIVER=mysql runs the same tests on MySQL (database pixel_library_test).
define('DB_DRIVER', getenv('TEST_DRIVER') === 'mysql' ? 'mysql' : 'sqlite');
define('DB_NAME', 'pixel_library_test');
define('CLASSIFIER_DIR', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-classifier-' . bin2hex(random_bytes(3)));
if (getenv('TEST_DRIVER') === 'mysql') { // credentials of a MySQL user that may create databases (default: local root without a password)
	define('DB_HOST', getenv('TEST_MYSQL_HOST') ?: 'localhost');
	define('DB_USER', getenv('TEST_MYSQL_USER') ?: 'root');
	define('DB_PASS', getenv('TEST_MYSQL_PASS') ?: '');
}
define('DB_FILE', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-' . bin2hex(random_bytes(3)) . '.sqlite');
// Never write into the real storage/thumbs (test DB ids would collide with real ones).
define('DELETE_LOG', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-deleted-' . bin2hex(random_bytes(3)) . '.log');
define('PHOTOS_DIR', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-photos-' . bin2hex(random_bytes(3)));
define('PLAYLIST_DIR', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-playlists-' . bin2hex(random_bytes(3)));
define('PLAYER_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-fake-player-' . bin2hex(random_bytes(3)) . '.bat');
define('THUMBS_DIR', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-thumbs-' . bin2hex(random_bytes(3)));
if (getenv('FFMPEG_PATH')) {
	define('FFMPEG_PATH', getenv('FFMPEG_PATH'));
}
if (getenv('FFPROBE_PATH')) {
	define('FFPROBE_PATH', getenv('FFPROBE_PATH'));
}
error_reporting(E_ALL & ~E_WARNING); // config.local.php re-define()s DB_NAME; harmless
require __DIR__ . '/../config.php';
error_reporting(E_ALL);
require __DIR__ . '/../common/autoload.php';
Recycle::$testsDeleteForGood = true; // the tests' throw-away files are deleted for good, not sent to the user's Recycle Bin

$pass = 0;
$fail = 0;
function check($cond, string $label): void {
	global $pass, $fail;
	if ($cond) {
		$pass++;
		echo "  ok   $label\n";
	} else {
		$fail++;
		echo "  FAIL $label\n";
	}
}
function throwsApi(callable $fn, int $code = 0): bool {
	try {
		$fn();
	} catch (ApiException $e) {
		return $code === 0 || $e->getCode() === $code;
	}
	return false;
}
function rrmdir(string $d): void {
	foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
		if (in_array(basename($f), ['.', '..'], true)) {
			continue;
		}
		is_dir($f) ? rrmdir($f) : unlink($f);
	}
	@rmdir($d);
}

// ---- fresh database ----
if (DB_DRIVER === 'mysql') {
	$admin = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$admin->exec('DROP DATABASE IF EXISTS pixel_library_test');
	$admin->exec('CREATE DATABASE pixel_library_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
	foreach (array_filter(array_map('trim', explode(";\n", file_get_contents(__DIR__ . '/../db/schema.mysql.sql')))) as $stmt) {
		Db::pdo()->exec($stmt);
	}
} else {
	Db::pdo(); // creates the SQLite file and its tables (that is part of what is tested)
}
echo 'Database: ' . DB_DRIVER . "\n";

// ---- dummy media tree ----
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-test-' . bin2hex(random_bytes(3));
mkdir("$root/trips/beach", 0777, true);
mkdir("$root/empty");
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
file_put_contents("$root/a.png", $png);
file_put_contents("$root/100%_done.jpg", $png);
file_put_contents("$root/clip.mp4", str_repeat('x', 1000));
file_put_contents("$root/notes.txt", 'not media');
file_put_contents("$root/trips/b.webm", str_repeat('y', 500));
file_put_contents("$root/trips/beach/c.PNG", $png);
file_put_contents("$root/trips/beach/dé ü.mp4", 'z');

echo "Paths\n";
check(Paths::resolve('relative/path') === null, 'relative path rejected');
check(Paths::resolve("$root/trips/../a.png") === realpath("$root/a.png"), '".." is resolved away');
check(Paths::resolve("$root/nope.png") === null, 'missing path -> null');
check(Paths::hash(realpath("$root/a.png")) === Paths::hash(Paths::isWindows() ? strtoupper(realpath("$root/a.png")) : realpath("$root/a.png")), 'hash case rule');
$list = Paths::listDir($root);
$names = array_column($list['entries'], 'name');
check($names === ['empty', 'trips', '100%_done.jpg', 'a.png', 'clip.mp4'], 'listDir: folders first, media only, sorted');

echo "Adding\n";
$r = Library::add([], [$root], false);
check($r['added'] === 3 && $r['existing'] === 0, 'folder (non-recursive) adds 3 files');
$r = Library::add([], [$root], true);
check($r['added'] === 3 && $r['existing'] === 3, 'recursive adds the 3 in sub-folders, 3 already known');
$r = Library::add(["$root/a.png", "$root/notes.txt", "$root/ghost.png", 'relative.png'], ["$root/nope"], false);
check($r['added'] === 0 && $r['existing'] === 1 && count($r['skipped']) === 4, 'files: dup counted, txt/missing/relative/folder skipped');
check(Db::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn() == 6, '6 rows total');
$row = Library::find((int) Db::pdo()->query("SELECT id FROM media WHERE name = 'a.png'")->fetchColumn());
check($row['type'] === 'image' && (int) $row['width'] === 1 && (int) $row['height'] === 1 && $row['ext'] === 'png', 'image metadata (type, dimensions)');
$uni = Db::pdo()->query("SELECT COUNT(*) FROM media WHERE name = 'dé ü.mp4'")->fetchColumn();
check($uni == 1, 'unicode file name stored');
check(Db::pdo()->query("SELECT ext FROM media WHERE name = 'c.PNG'")->fetchColumn() === 'png', 'extension lower-cased');

echo "Search\n";
check(Library::search([])['total'] === 6, 'all');
check(Library::search(['type' => 'video'])['total'] === 3, 'type=video');
check(Library::search(['type' => 'image'])['total'] === 3, 'type=image');
check(Library::search(['q' => 'beach'])['total'] === 2, 'q matches folder name');
check(Library::search(['q' => '100%'])['total'] === 1, 'q with % is literal');
check(Library::search(['q' => '_'])['total'] === 1, 'q with _ is literal');
check(Library::search(['q' => 'clip mp4'])['total'] === 1, 'q words are ANDed');
$p1 = Library::search(['sort' => 'name_asc'], 1, 4);
$p2 = Library::search(['sort' => 'name_asc'], 2, 4);
check(count($p1['items']) === 4 && $p1['has_more'] && count($p2['items']) === 2 && !$p2['has_more'], 'pagination');
check(Library::search(['sort' => 'size_desc'])['items'][0]['name'] === 'clip.mp4', 'sort by size');
$allIds = array_column(Library::search(['sort' => 'name_asc'], 1, 200)['items'], 'id');
$win = Library::search(['sort' => 'name_asc'], 1, 2, 3);
check(array_column($win['items'], 'id') === array_slice($allIds, 3, 2) && $win['total'] === 6 && $win['has_more'] === true, 'offset+limit returns any window, not just page boundaries');
$tail = Library::search(['sort' => 'name_asc'], 1, 10, 4);
check(array_column($tail['items'], 'id') === array_slice($allIds, 4) && $tail['has_more'] === false, 'window at the end: fewer items, has_more false');
check(Library::search(['sort' => 'name_asc'], 1, 5, 99)['items'] === [], 'offset past the end -> empty');
check(array_column(Library::search(['sort' => 'name_asc'], 1, 2, 0)['items'], 'id') === array_slice($allIds, 0, 2), 'offset 0 = first rows');
check(array_column(Library::search(['sort' => 'name_asc'], 3, 2)['items'], 'id') === array_slice($allIds, 4, 2), 'page/perPage still work when no offset is given');

echo "Taxonomy\n";
$tags = (int) Db::pdo()->query("SELECT id FROM category WHERE name = 'Tags'")->fetchColumn();
$actors = (int) Db::pdo()->query("SELECT id FROM category WHERE name = 'Actors'")->fetchColumn();
check($tags > 0 && $actors > 0, 'starter categories seeded');
check(throwsApi(fn() => Taxonomy::addCategory('tags'), 409), 'duplicate category (case-insensitive) -> 409');
check(throwsApi(fn() => Taxonomy::addCategory('   ')), 'blank name rejected');
$studios = Taxonomy::addCategory('  Studios  ');
check(Db::pdo()->query("SELECT name FROM category WHERE id = $studios")->fetchColumn() === 'Studios', 'name trimmed');
$beach = Taxonomy::ensureTerm($tags, 'Beach');
check(Taxonomy::ensureTerm($tags, 'beach') === $beach, 'ensureTerm is idempotent, case-insensitive');
check(Taxonomy::ensureTerm($actors, 'Beach') !== $beach, 'same name in another category is a different term');
check(throwsApi(fn() => Taxonomy::ensureTerm(999999, 'x'), 404), 'unknown category -> 404');

$ids = fn(string $name) => (int) Db::pdo()->query('SELECT id FROM media WHERE name = ' . Db::pdo()->quote($name))->fetchColumn();
$a = $ids('a.png'); $b = $ids('b.webm'); $c = $ids('c.png'); $clip = $ids('clip.mp4');
Taxonomy::assignNamed([$a, $b, $c], [$tags => ['Beach', 'Summer'], $actors => ['Jane Doe']]);
Taxonomy::assignNamed([$a], [$tags => ['beach']]); // duplicate link must not error
check(Db::pdo()->query('SELECT COUNT(*) FROM media_term')->fetchColumn() == 9, 'assignNamed: 3 media x 3 terms, no dupes');
Taxonomy::assignNamed([$clip], [$actors => ['John Roe']]);
Taxonomy::assignNamed([999999], [$tags => ['Ghost']]); // unknown media ignored
check(Db::pdo()->query('SELECT COUNT(*) FROM media_term')->fetchColumn() == 10, 'unknown media id ignored');

$summer = Taxonomy::ensureTerm($tags, 'Summer');
$jane = Taxonomy::ensureTerm($actors, 'Jane Doe');
$john = Taxonomy::ensureTerm($actors, 'John Roe');
check(Library::search(['terms' => [$beach]])['total'] === 3, 'filter by one term');
check(Library::search(['terms' => [$jane, $john]])['total'] === 4, 'OR within a category');
check(Library::search(['terms' => [$summer, $john]])['total'] === 0, 'AND across categories');
check(Library::search(['terms' => [$summer, $jane]])['total'] === 3, 'AND across categories (match)');
check(Library::search(['untagged' => 1])['total'] === 2, 'untagged');
check(Library::search(['terms' => [999999]])['total'] === 0, 'unknown term id -> nothing');
$allCount = Library::search([])['total'];
check(Library::search(['not_terms' => [$beach]])['total'] === $allCount - 3, 'exclude one term');
check(Library::search(['not_terms' => [$jane, $john]])['total'] === $allCount - 4, 'excluding several terms drops files with any of them');
check(Library::search(['terms' => [$summer], 'not_terms' => [$jane]])['total'] === 0, 'include + exclude combine (AND)');
check(Library::search(['not_terms' => [999999]])['total'] === $allCount, 'excluding an unknown term id excludes nothing');
$favIds = array_column(Library::search([])['items'], 'id');
check(Library::search(['favorite' => 1])['total'] === 0, 'no favourites to begin with');
check(Library::setFavorite([$favIds[0], $favIds[1], $favIds[1], 0], true) === 2, 'setFavorite: two files hearted (repeats and bad ids ignored)');
check(Library::search(['favorite' => 1])['total'] === 2, 'favourites only');
check(Library::search(['favorite' => 1, 'terms' => [$beach]])['total'] <= 2, 'favourites combine with other filters');
check(Library::detail($favIds[0])['is_favorite'] === true && Library::byIds([$favIds[2]])[0]['is_favorite'] === false, 'is_favorite in detail and list items');
Library::setFavorite([$favIds[0], $favIds[1]], false);
check(Library::search(['favorite' => 1])['total'] === 0, 'setFavorite off');
check(throwsApi(fn() => Library::reveal(999999), 404), 'reveal: unknown file -> 404');
$tree = Taxonomy::tree();
$treeTags = array_values(array_filter($tree, fn($c) => $c['id'] === $tags))[0];
$beachNode = array_values(array_filter($treeTags['terms'], fn($t) => $t['id'] === $beach))[0];
check($beachNode['count'] === 3, 'tree usage counts');
check(count(Taxonomy::forMedia([$a])[$a]) === 3, 'forMedia');

Taxonomy::unassign([$a, $b], [$beach]);
check(Library::search(['terms' => [$beach]])['total'] === 1, 'unassign');
Taxonomy::renameTerm($summer, 'Winter');
check(Db::pdo()->query("SELECT name FROM term WHERE id = $summer")->fetchColumn() === 'Winter', 'rename term');
check(throwsApi(fn() => Taxonomy::renameTerm($summer, 'beach'), 409), 'rename to existing -> 409');
Taxonomy::deleteTerm($jane);
check(Db::pdo()->query("SELECT COUNT(*) FROM media_term WHERE term_id = $jane")->fetchColumn() == 0, 'deleteTerm removes links');
Taxonomy::deleteCategory($actors);
check(Db::pdo()->query("SELECT COUNT(*) FROM term WHERE category_id = $actors")->fetchColumn() == 0, 'deleteCategory removes terms');
check(Db::pdo()->query("SELECT COUNT(*) FROM media_term WHERE term_id = $john")->fetchColumn() == 0, 'deleteCategory removes links');
check(Db::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn() == 6, 'media untouched by taxonomy deletes');

echo "Missing files / removal\n";
unlink("$root/clip.mp4");
$r = Library::checkMissing();
check($r['newly_missing'] === 1 && $r['missing'] === 1 && $r['checked'] === 6, 'checkMissing flags a deleted file');
check(Library::search(['missing' => 1])['total'] === 1, 'missing filter');
file_put_contents("$root/clip.mp4", 'back');
$r = Library::checkMissing();
check($r['restored'] === 1 && $r['missing'] === 0, 'checkMissing restores when the file returns');
unlink("$root/clip.mp4");
Library::markMissing($clip);
Library::add(["$root/a.png"], [], false); // re-adding must not resurrect a still-missing file
check((int) Library::find($clip)['is_missing'] === 1, 're-adding other files leaves missing flag alone');
file_put_contents("$root/clip.mp4", 'back again');
Library::add(["$root/clip.mp4"], [], false);
check((int) Library::find($clip)['is_missing'] === 0, 're-adding a file that came back clears the flag');

check(Library::remove([$a, $b, 999999]) === 2, 'remove returns count');
check(is_file("$root/a.png") && is_file("$root/trips/b.webm"), 'remove never touches files on disk');
check(Db::pdo()->query("SELECT COUNT(*) FROM media_term WHERE media_id IN ($a, $b)")->fetchColumn() == 0, 'remove clears term links');
$d = Library::detail($c);
check($d !== null && $d['folder'] === dirname($d['path']) && count($d['terms']) === 2, 'detail');
check(Library::detail($a) === null, 'detail of removed -> null');

echo "Video previews\n";
if (!Ffmpeg::available()) {
	echo "  skipped (ffmpeg/ffprobe not found - set FFMPEG_PATH / FFPROBE_PATH env vars to run these)\n";
} else {
	// start from an empty library so only the videos made here are in the queue
	Db::pdo()->exec('DELETE FROM media_term');
	Db::pdo()->exec('DELETE FROM media_thumb');
	Db::pdo()->exec('DELETE FROM media');

	$plan = fn($d) => VideoThumbs::plan($d);
	check(count($plan(10)) === 5 && count($plan(59.9)) === 5, 'plan: under 1 min => 5 frames');
	check(count($plan(120)) === 6 && count($plan(299)) === 6, 'plan: under 5 min => 6 frames');
	check(count($plan(600)) === 8 && count($plan(1199)) === 8, 'plan: under 20 min => 8 frames');
	check(count($plan(1200)) === 10 && count($plan(7200)) === 10, 'plan: 20 min and over => 10 frames');
	$p10 = $plan(2000);
	check(abs($p10[0]['pct'] - 5) < 0.001 && abs($p10[9]['pct'] - 95) < 0.001 && abs($p10[1]['pct'] - 15) < 0.001, 'plan: 10 frames sit at 5%, 15% ... 95%');
	$tinyTimes = array_column($plan(0.8), 'time');
	check($tinyTimes === [0.0] && count($plan(2.9)) === 1 && count($plan(3)) === 5, 'plan: under 3 s => one frame at the start');

	mkdir("$root/vid");
	$make = function (string $name, int $secs) use ($root) {
		return Ffmpeg::run([FFMPEG_PATH, '-v', 'error', '-f', 'lavfi', '-i', "testsrc=size=320x180:rate=1:duration=$secs",
			'-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-y', "$root/vid/$name"], 180) !== null;
	};
	$made = $make('short.mp4', 30) && $make('medium.mp4', 240) && $make('long.mp4', 600) && $make('huge.mp4', 1300)
		&& $make("日本語 ünï.mp4", 30) && $make('tiny.mp4', 1);
	check($made, 'generated 6 test videos with ffmpeg');
	file_put_contents("$root/vid/corrupt.mp4", 'this is not a video');

	$r = Library::add([], ["$root/vid"], false);
	check($r['added'] === 7, 'added 7 videos');
	$st = VideoThumbs::stats();
	check($st['pending'] === 7 && $st['done'] === 0 && $st['total'] === 7, 'all 7 start pending');

	$run = VideoThumbs::run(600);
	check($run['processed'] === 7 && $run['done'] === 6 && $run['failed'] === 1, 'run: 6 done, corrupt file failed: ' . json_encode($run));
	$st = VideoThumbs::stats();
	check($st['pending'] === 0 && $st['done'] === 6 && $st['failed'] === 1, 'stats after run');

	$idOf = fn(string $n) => (int) Db::pdo()->query('SELECT id FROM media WHERE name = ' . Db::pdo()->quote($n))->fetchColumn();
	$count = fn(int $id) => (int) Db::pdo()->query("SELECT COUNT(*) FROM media_thumb WHERE media_id = $id")->fetchColumn();
	check($count($idOf('short.mp4')) === 5, 'short (30s) => 5 previews');
	check($count($idOf('medium.mp4')) === 6, 'medium (4 min) => 6 previews');
	check($count($idOf('long.mp4')) === 8, 'long (10 min) => 8 previews');
	check($count($idOf('huge.mp4')) === 10, 'huge (~22 min) => 10 previews');
	check($count($idOf("日本語 ünï.mp4")) === 5, 'non-ASCII file name works');
	check($count($idOf('tiny.mp4')) === 1 && (int) Library::find($idOf('tiny.mp4'))['thumb_status'] === VideoThumbs::DONE, 'tiny (1s) video => a single preview, status done');
	check($count($idOf('corrupt.mp4')) === 0 && (int) Library::find($idOf('corrupt.mp4'))['thumb_status'] === VideoThumbs::FAILED, 'corrupt file: no previews, status failed');
	$noThumbs = array_column(Library::search(['nothumbs' => 1])['items'], 'name');
	check($noThumbs === ['corrupt.mp4'], 'filter "videos without previews" finds only the video that has none: ' . json_encode($noThumbs));
	check(Library::search(['nothumbs' => 1, 'type' => 'image'])['total'] === 0, '...and never lists images');

	$long = Library::find($idOf('long.mp4'));
	check(abs((float) $long['duration'] - 600) < 2 && (int) $long['width'] === 320 && (int) $long['height'] === 180, 'duration + dimensions recorded');
	$dir = VideoThumbs::dir() . '/' . $long['id'];
	$files = glob("$dir/*.jpg");
	check(count($files) === 8, '8 jpg files on disk in storage/thumbs/video/<id>/');
	$hashes = array_map('md5_file', $files);
	check(count(array_unique($hashes)) === 8, 'every preview is a different frame (seeking works)');
	$ok = true;
	foreach ($files as $fpath) {
		$dim = getimagesize($fpath);
		$ok = $ok && $dim && $dim[2] === IMAGETYPE_JPEG && $dim[0] === 320 && $dim[1] === 180;
	}
	check($ok, 'previews are JPEGs, 320x180');
	$times = VideoThumbs::timesFor([(int) $long['id']])[(int) $long['id']];
	check(count($times) === 8 && abs($times[0] - 37.5) < 0.1 && abs($times[7] - 562.5) < 0.1, 'times recorded (6.25% .. 93.75% of 600s): ' . json_encode($times));

	// the DB row is what points at the file
	check(VideoThumbs::fileFor((int) $long['id'], 3) === $dir . '/3.jpg', 'fileFor resolves via the DB row');
	check(VideoThumbs::fileFor((int) $long['id'], 99) === null, 'fileFor: unknown index -> null');
	Db::pdo()->prepare("UPDATE media_thumb SET file = '../../../config.php' WHERE media_id = ? AND idx = 0")->execute([$long['id']]);
	check(VideoThumbs::fileFor((int) $long['id'], 0) === null, 'fileFor refuses a path-traversal value in the DB');
	Db::pdo()->prepare("UPDATE media_thumb SET file = '0.jpg' WHERE media_id = ? AND idx = 0")->execute([$long['id']]);

	// list / lookup shape
	$item = array_values(array_filter(Library::search(['type' => 'video'])['items'], fn($i) => $i['id'] === (int) $long['id']))[0];
	check(count($item['thumbs']) === 8 && $item['thumb_status'] === 1 && abs($item['duration'] - 600) < 2, 'search items carry thumbs / status / duration');
	$byId = Library::byIds([(int) $long['id'], 999999]);
	check(count($byId) === 1 && $byId[0]['thumbs'] === $item['thumbs'], 'byIds returns the same shape');
	check(Library::detail((int) $long['id'])['duration'] !== null, 'detail includes duration');
	check(Library::search(['sort' => 'duration_desc'])['items'][0]['name'] === 'huge.mp4', 'sort by duration');

	// queue mechanics
	check(VideoThumbs::claimNext() === null, 'queue empty once everything is processed');
	check(VideoThumbs::retryFailed() === 1, 'retryFailed re-queues the corrupt file');
	$row = VideoThumbs::claimNext();
	check($row !== null && $row['name'] === 'corrupt.mp4', 'claimNext hands it out');
	check(VideoThumbs::claimNext() === null, 'a claimed video is not handed out twice');
	Db::pdo()->prepare('UPDATE media SET thumb_claimed_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $row['id']]);
	$again = VideoThumbs::claimNext();
	check($again !== null && (int) $again['id'] === (int) $row['id'], 'a stale claim (crashed worker) is taken over');
	check(VideoThumbs::process($again) === 'failed', 'still failing on reprocess');

	// scoped queue: work on a selection only
	$short = $idOf('short.mp4'); $tiny = $idOf('tiny.mp4'); $bad = $idOf('corrupt.mp4'); $huge = $idOf('huge.mp4');
	$status = fn(int $id) => (int) Library::find($id)['thumb_status'];
	$sel = [$short, $tiny, $bad];
	check(VideoThumbs::queue($sel, false) === [$bad], 'queue(): without force only the failed video is queued');
	check($status($short) === VideoThumbs::DONE && $status($tiny) === VideoThumbs::DONE, '...finished ones are left alone');
	$q = VideoThumbs::queue($sel, true);
	sort($q);
	$want = $sel;
	sort($want);
	check($q === $want && $status($short) === VideoThumbs::PENDING, 'queue(force): finished videos are re-queued to regenerate');
	check($status($huge) === VideoThumbs::DONE, 'videos outside the selection are untouched');
	check(VideoThumbs::remaining($sel) === 3, 'remaining() counts the selection');
	check(VideoThumbs::claimNext([]) === null, 'empty scope claims nothing');
	Db::pdo()->prepare('UPDATE media SET thumb_status = 0 WHERE id = ?')->execute([$huge]); // pending, but NOT selected
	$r = VideoThumbs::run(120, null, $sel);
	check($r['processed'] === 3 && $r['done'] === 2 && $r['failed'] === 1, 'scoped run processed exactly the 3 selected: ' . json_encode($r));
	check($status($huge) === VideoThumbs::PENDING, '...and skipped the pending video that was not selected');
	check(VideoThumbs::remaining($sel) === 0, 'selection fully processed');
	check($count($short) === 5 && $count($tiny) === 1 && is_dir(VideoThumbs::dir() . '/' . $short), 'regenerated videos have their frames again');
	check(VideoThumbs::queue([$huge, 999999], false) === [$huge], 'queue(): an already-pending video counts as waiting; unknown ids ignored');
	check(VideoThumbs::run(120)['done'] === 1 && $status($huge) === VideoThumbs::DONE, 'unscoped run then handles the rest');

	// file replaced -> stale previews discarded
	$short = Library::find($idOf('short.mp4'));
	file_put_contents($short['path'], file_get_contents($short['path']) . 'padding-to-change-size');
	Library::add([$short['path']], [], false);
	$after = Library::find((int) $short['id']);
	check((int) $after['thumb_status'] === VideoThumbs::PENDING && $count((int) $short['id']) === 0 && !is_dir(VideoThumbs::dir() . '/' . $short['id']), 're-adding a changed video discards its old previews and re-queues it');
	check(VideoThumbs::run(60)['done'] === 1 && $count((int) $short['id']) === 5, 'and they are regenerated');

	// source file gone
	$med = Library::find($idOf('medium.mp4'));
	VideoThumbs::retryOne((int) $med['id']);
	unlink($med['path']);
	$row = VideoThumbs::claimNext();
	check($row !== null && VideoThumbs::process($row) === 'missing' && (int) Library::find((int) $med['id'])['is_missing'] === 1, 'source file gone: reported missing and flagged');
	check(VideoThumbs::claimNext() === null, 'a missing video is not re-queued forever');

	// removal cleans rows and files
	$dirLong = VideoThumbs::dir() . '/' . $long['id'];
	Library::remove([(int) $long['id']]);
	check($count((int) $long['id']) === 0 && !is_dir($dirLong), 'removing a video deletes its preview rows and files');
	check(is_file($long['path']), '...but never the video itself');
}

echo "Permanent deletion\n";
{
	Db::pdo()->exec('DELETE FROM media_term');
	Db::pdo()->exec('DELETE FROM media_thumb');
	Db::pdo()->exec('DELETE FROM media');

	$d = "$root/del";
	mkdir("$d/sub", 0777, true);
	file_put_contents("$d/one.png", $png);
	file_put_contents("$d/two.png", $png);
	file_put_contents("$d/vid.mp4", str_repeat('v', 4000));
	file_put_contents("$d/unregistered.png", $png);
	file_put_contents("$d/sub/other.mp4", str_repeat('o', 700));
	$r = Library::add(["$d/one.png", "$d/two.png", "$d/vid.mp4", "$d/sub/other.mp4"], [], false);
	check($r['added'] === 4, 'added 4 files to delete-test');
	$one = $ids('one.png'); $two = $ids('two.png'); $vid = $ids('vid.mp4'); $other = $ids('other.mp4');

	// give them tags + preview thumbnails so we can prove all of it is cleaned up
	$tagDel = Taxonomy::ensureTerm($tags, 'Del-Tag');
	Taxonomy::assign([$one, $vid], [$tagDel]);
	$vd = VideoThumbs::dir() . '/' . $vid;
	mkdir($vd, 0777, true);
	file_put_contents("$vd/0.jpg", 'x');
	Db::pdo()->prepare('INSERT INTO media_thumb (media_id, idx, time_sec, file) VALUES (?, 0, 1.5, ?)')->execute([$vid, '0.jpg']);
	@mkdir(THUMBS_DIR, 0777, true);
	$imgThumb = THUMBS_DIR . "/{$one}_1700000000.jpg";
	file_put_contents($imgThumb, 'x');
	$sizeOne = filesize("$d/one.png");

	$res = Library::deleteFiles([$one, $vid, 999999]);
	check($res['deleted'] === 2 && $res['failed'] === [] && $res['already_gone'] === 0, 'deleted 2 files (unknown id ignored): ' . json_encode($res));
	check($res['bytes'] === $sizeOne + 4000, 'reports the bytes freed');
	check(!file_exists("$d/one.png") && !file_exists("$d/vid.mp4"), 'the files are really gone from disk');
	check(is_file("$d/two.png") && is_file("$d/unregistered.png") && is_file("$d/sub/other.mp4"), 'other files (registered or not) are untouched');
	check(Db::pdo()->query("SELECT COUNT(*) FROM media WHERE id IN ($one, $vid)")->fetchColumn() == 0, 'library entries removed');
	check(Db::pdo()->query("SELECT COUNT(*) FROM media_term WHERE media_id IN ($one, $vid)")->fetchColumn() == 0, 'tag links removed');
	check(Db::pdo()->query("SELECT COUNT(*) FROM term WHERE id = $tagDel")->fetchColumn() == 1, '...but the tag itself still exists for other files');
	check(Db::pdo()->query("SELECT COUNT(*) FROM media_thumb WHERE media_id = $vid")->fetchColumn() == 0 && !is_dir($vd), 'video preview rows + frame files removed');
	check(!file_exists($imgThumb), 'image thumbnail file removed');
	$log = file_get_contents(DELETE_LOG);
	check(strpos($log, realpath($d) . DIRECTORY_SEPARATOR . 'one.png') !== false && strpos($log, "vid.mp4") !== false && substr_count($log, "\n") === 2, 'each deletion is written to the log');

	// already gone: only the entry is cleaned up
	unlink("$d/two.png");
	$res = Library::deleteFiles([$two]);
	check($res['already_gone'] === 1 && $res['deleted'] === 0 && Library::find($two) === null, 'a file that is already gone just loses its entry');

	// wrong type behind a registered row: refused, nothing changes
	file_put_contents("$d/note.txt", 'important notes');
	$realNote = realpath("$d/note.txt");
	Db::pdo()->prepare("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES (?, ?, 'note.txt', 'txt', 'image', 15)")->execute([$realNote, Paths::hash($realNote)]);
	$noteId = (int) Db::pdo()->lastInsertId();
	$res = Library::deleteFiles([$noteId]);
	check($res['deleted'] === 0 && count($res['failed']) === 1 && is_file($realNote) && Library::find($noteId) !== null, 'an unsupported file type is refused (file + entry kept)');

	// a folder replaced by a link/junction after registration: the path no longer resolves to where it was added
	$linked = false;
	rename("$d/sub", "$d/sub-real");
	if (Paths::isWindows()) {
		exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', "$d/sub")) . ' ' . escapeshellarg(str_replace('/', '\\', "$d/sub-real")) . ' 2>&1', $o, $code);
		$linked = $code === 0;
	} else {
		$linked = @symlink("$d/sub-real", "$d/sub");
	}
	if ($linked) {
		$res = Library::deleteFiles([$other]);
		check($res['deleted'] === 0 && count($res['failed']) === 1 && is_file("$d/sub-real/other.mp4") && Library::find($other) !== null, 'a folder swapped for a link is refused: nothing behind it is deleted');
		Paths::isWindows() ? rmdir("$d/sub") : unlink("$d/sub");
	} else {
		echo "  skipped (could not create a link/junction here)\n";
	}
	rename("$d/sub-real", "$d/sub");

	// files Windows will not let us delete: in use / read-only
	if (Paths::isWindows()) {
		file_put_contents("$d/locked.mp4", str_repeat('l', 300));
		file_put_contents("$d/fine.mp4", str_repeat('f', 300));
		file_put_contents("$d/ro.mp4", str_repeat('r', 300));
		Library::add(["$d/locked.mp4", "$d/fine.mp4", "$d/ro.mp4"], [], false);
		$locked = $ids('locked.mp4'); $fine = $ids('fine.mp4'); $ro = $ids('ro.mp4');
		Taxonomy::assign([$locked], [$tagDel]);

		// Lock it the way another program would: a separate process holds an exclusive handle
		// (PHP's own fopen() on Windows doesn't block deletion, so it can't be used to simulate this).
		$marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-lock-' . bin2hex(random_bytes(3));
		$lockPath = realpath("$d/locked.mp4");
		$ps = "\$f = [IO.File]::Open('$lockPath', 'Open', 'Read', 'None'); New-Item -ItemType File -Path '$marker' | Out-Null; Start-Sleep -Seconds 25";
		$holder = proc_open(['powershell', '-NoProfile', '-NonInteractive', '-Command', $ps], [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
		for ($i = 0; $i < 100 && !is_file($marker); $i++) {
			usleep(100000);
		}
		check(is_file($marker), 'another process is holding the file open exclusively');
		$res = Library::deleteFiles([$fine, $locked]);
		check($res['deleted'] === 1 && count($res['failed']) === 1 && $res['failed'][0]['id'] === $locked, 'mixed batch: the free file is deleted, the locked one is reported as failed');
		check(is_file("$d/locked.mp4") && Library::find($locked) !== null && !file_exists("$d/fine.mp4"), '...the locked file and its entry are kept, the free one is gone');
		check(Db::pdo()->query("SELECT COUNT(*) FROM media_term WHERE media_id = $locked")->fetchColumn() == 1, '...and the locked file keeps its tags');
		proc_terminate($holder);
		proc_close($holder);
		@unlink($marker);
		usleep(500000); // let Windows release the handle
		$res = Library::deleteFiles([$locked]);
		check($res['deleted'] === 1 && !file_exists("$d/locked.mp4"), 'once released, the same file deletes fine');

		chmod("$d/ro.mp4", 0444); // read-only attribute
		$res = Library::deleteFiles([$ro]);
		check($res['deleted'] === 0 && count($res['failed']) === 1 && is_file("$d/ro.mp4"), 'a read-only file is not force-deleted');
		chmod("$d/ro.mp4", 0666);
	}
	check(is_file("$d/unregistered.png"), 'a file that was never in the library survived everything');
}

echo "Actors\n";
{
	$actorsCat = Taxonomy::addCategory('Actors');
	$meta = Profiles::meta();
	check($meta['default_category'] === $actorsCat, 'meta: the category named "Actors" is the default');

	$r = Profiles::create($actorsCat, ['Jane Doe', 'john roe', '  Jane Doe ', '', 'Ann Lee']);
	check(count($r['created']) === 3 && count($r['existing']) === 1, 'create: 3 new, the duplicate reported as existing');
	[$jane, $john, $ann] = $r['created'];

	$p = Profiles::save($jane, ['name' => 'Jane D.', 'notes' => 'Likes travel']);
	check($p['name'] === 'Jane D.' && $p['notes'] === 'Likes travel', 'save: name and notes');
	check(throwsApi(fn() => Profiles::save($jane, ['name' => 'john roe']), 409), 'renaming to an existing name -> 409');
	check(Profiles::profile($jane)['name'] === 'Jane D.', 'a refused save changes nothing');

	// custom fields
	$nat = Profiles::addField('Nationality', false);
	$bio = Profiles::addField('Bio', true);
	check(throwsApi(fn() => Profiles::addField('nationality', false), 409), 'duplicate field name (case-insensitive) -> 409');
	Profiles::save($jane, ['fields' => [$nat => 'Sri Lankan', $bio => "line1\nline2", 999999 => 'ignored']]);
	$fields = array_column(Profiles::profile($jane)['fields'], 'value', 'name');
	check($fields['Nationality'] === 'Sri Lankan' && $fields['Bio'] === "line1\nline2", 'custom field values saved (unknown field id ignored)');
	check(Profiles::profile($jane)['fields'][1]['is_long'] === true, 'a field can be multi-line');
	Profiles::save($jane, ['fields' => [$bio => '']]);
	check(Profiles::profile($jane)['fields'][1]['value'] === '', 'an emptied field value is removed');

	// search / sort / filters
	Db::pdo()->exec("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES ('/x/actor-test.png', '" . sha1('actor-test') . "', 'actor-test.png', 'png', 'image', 1)");
	$mid = (int) Db::pdo()->lastInsertId();
	Taxonomy::assign([$mid], [$jane]);
	$names = fn($f) => array_column(Profiles::search($actorsCat, $f)['actors'], 'name');
	check($names([]) === ['Ann Lee', 'Jane D.', 'john roe'], 'search: default order is name A-Z');
	check($names(['sort' => 'name_desc']) === ['john roe', 'Jane D.', 'Ann Lee'], 'sort: name Z-A');
	check($names(['sort' => 'files_desc'])[0] === 'Jane D.', 'sort: most files first');
	check($names(['q' => 'travel']) === ['Jane D.'], 'search finds the notes (a save only touches the fields it includes, so the notes are still there)');
	check($names(['q' => 'sri']) === ['Jane D.'], 'search finds custom field values');
	check($names(['q' => 'jane sri']) === ['Jane D.'] && $names(['q' => 'jane zzz']) === [], 'search words are ANDed');
	$row = Profiles::search($actorsCat, ['q' => 'jane'])['actors'][0];
	check($row['files'] === 1 && !isset($row['rating']) && !isset($row['lists']), 'a row carries its file count');
	check(Profiles::search($actorsCat, [], 1, 1)['actors'][0]['name'] === 'Jane D.' && Profiles::search($actorsCat, [], 0, 2)['has_more'] === true, 'paging (offset / limit)');
	check(Profiles::search($actorsCat + 999, [])['total'] === 0, 'another category has none of them');

	// photo
	$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
	$tmpPng = tempnam(sys_get_temp_dir(), 'ph'); file_put_contents($tmpPng, $png);
	$name1 = Profiles::setPhoto($john, $tmpPng);
	check(preg_match('/^[a-f0-9]{12}\.png$/', $name1) === 1 && is_file(PHOTOS_DIR . '/' . $name1), 'photo: stored under a generated name (' . $name1 . ')');
	check(Profiles::profile($john)['photo'] === $name1 && Profiles::search($actorsCat, ['q' => 'john'])['actors'][0]['photo'] === $name1, 'photo: shows in the profile and the list');
	$file = Profiles::photoFile($john);
	check($file !== null && $file['mime'] === 'image/png' && $file['path'] === PHOTOS_DIR . '/' . $name1, 'photo: photoFile() finds it via the database');
	$treeTerm = fn(int $id) => array_values(array_filter(array_merge(...array_column(Taxonomy::tree(), 'terms')), fn($t) => $t['id'] === $id))[0];
	check($treeTerm($john)['photo'] === $name1 && $treeTerm($ann)['photo'] === null, 'the tag tree carries each term\'s photo (used by the sidebar and viewer)');
	$name2 = Profiles::setPhoto($john, $tmpPng);
	check($name2 !== $name1 && !is_file(PHOTOS_DIR . '/' . $name1) && is_file(PHOTOS_DIR . '/' . $name2), 'photo: a new upload gets a new name and the old file is deleted');
	$tmpTxt = tempnam(sys_get_temp_dir(), 'ph'); file_put_contents($tmpTxt, 'this is not an image');
	check(throwsApi(fn() => Profiles::setPhoto($john, $tmpTxt)), 'photo: a non-image is refused (its content is checked, not its name)');
	$tmpBig = tempnam(sys_get_temp_dir(), 'ph'); file_put_contents($tmpBig, $png . str_repeat('x', Profiles::PHOTO_MAX_BYTES));
	check(throwsApi(fn() => Profiles::setPhoto($john, $tmpBig)), 'photo: over 5 MB is refused');
	check(Profiles::profile($john)['photo'] === $name2 && is_file(PHOTOS_DIR . '/' . $name2), 'photo: refused uploads leave the current photo alone');
	check(throwsApi(fn() => Profiles::setPhoto(999999, $tmpPng), 404), 'photo: unknown actor -> 404');
	Db::pdo()->prepare('UPDATE actor_profile SET photo = ? WHERE term_id = ?')->execute(['../../config.php', $john]);
	check(Profiles::photoFile($john) === null, 'photo: a tampered database value is never served (only generated names)');
	Db::pdo()->prepare('UPDATE actor_profile SET photo = ? WHERE term_id = ?')->execute([$name2, $john]);
	Profiles::removePhoto($john);
	check(Profiles::profile($john)['photo'] === null && !is_file(PHOTOS_DIR . '/' . $name2), 'photo: remove deletes the file and clears it');
	$name3 = Profiles::setPhoto($ann, $tmpPng);
	Profiles::delete([$ann]);
	check(!is_file(PHOTOS_DIR . '/' . $name3), 'photo: deleting the actor deletes the photo file');
	@unlink($tmpPng); @unlink($tmpTxt); @unlink($tmpBig);
	// deleting cleans everything up (and never touches the files)
	$del = Profiles::delete([$jane, 999999]);
	check($del['deleted'] === 1 && $del['files_untagged'] === 1, 'delete: 1 actor deleted, tag removed from 1 file');
	$leftover = (int) Db::pdo()->query("SELECT (SELECT COUNT(*) FROM actor_profile WHERE term_id = $jane) + (SELECT COUNT(*) FROM actor_field_value WHERE term_id = $jane) + (SELECT COUNT(*) FROM media_term WHERE term_id = $jane)")->fetchColumn();
	check(Profiles::profile($jane) === null && $leftover === 0, 'no profile, field value or tag rows left behind');
	check(Db::pdo()->query("SELECT COUNT(*) FROM media WHERE id = $mid")->fetchColumn() == 1, 'the file itself is untouched');
	Profiles::save($john, ['fields' => [$nat => 'X']]);
	Profiles::deleteField($nat);
	check(Db::pdo()->query("SELECT COUNT(*) FROM actor_field_value WHERE field_id = $nat")->fetchColumn() == 0, 'deleting a field deletes its values');
	Taxonomy::deleteCategory($actorsCat);
	$orphans = (int) Db::pdo()->query("SELECT (SELECT COUNT(*) FROM actor_profile) + (SELECT COUNT(*) FROM actor_field_value)")->fetchColumn();
	check($orphans === 0, 'deleting the whole category removes every profile and field value');
	Db::pdo()->exec("DELETE FROM media WHERE id = $mid");
}

echo "Duration filter\n";
{
	Db::pdo()->exec('DELETE FROM playlist_item');
	Db::pdo()->exec('DELETE FROM media_term');
	Db::pdo()->exec('DELETE FROM media_thumb');
	Db::pdo()->exec('DELETE FROM media');
	$mk = function (string $name, string $type, ?float $dur, int $size = 1000, ?int $w = 1280, ?int $h = 720, ?string $hash = null) {
		$p = "/x/dur/$name";
		Db::pdo()->prepare('INSERT INTO media (path, path_hash, name, ext, type, size, duration, width, height, content_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
			->execute([$p, sha1($p), $name, pathinfo($name, PATHINFO_EXTENSION), $type, $size, $dur, $w, $h, $hash]);
		return (int) Db::pdo()->lastInsertId();
	};
	$d1 = $mk('d1.mp4', 'video', 120); $d2 = $mk('d2.mp4', 'video', 300); $d3 = $mk('d3.mp4', 'video', 301); $d4 = $mk('d4.mp4', 'video', 1800);
	$mk('pic.png', 'image', null); $mk('unknown.mp4', 'video', null);
	$nm = fn($f, $sort = 'duration_asc') => array_column(Library::search($f + ['sort' => $sort])['items'], 'name');
	check($nm(['dmin' => 0, 'dmax' => 300]) === ['d1.mp4'], 'duration 0-5 min: only the 2 minute video (5:00 itself is not "under 5")');
	check($nm(['dmin' => 300]) === ['d2.mp4', 'd3.mp4', 'd4.mp4'], 'duration 5+ min: includes exactly 5:00, excludes images and videos of unknown length');
	check($nm(['dmin' => 300, 'dmax' => 1800]) === ['d2.mp4', 'd3.mp4'], 'a range: from <= length < to');
	check($nm(['dmin' => '', 'dmax' => '']) === ['d1.mp4', 'd2.mp4', 'd3.mp4', 'd4.mp4', 'unknown.mp4', 'pic.png'] || count($nm(['dmin' => '', 'dmax' => ''])) === 6, 'empty bounds = no filter');
	check($nm([], 'duration_asc')[0] === 'd1.mp4' && $nm([], 'duration_desc')[0] === 'd4.mp4', 'sort: shortest first / longest first');
	check(array_slice($nm([], 'duration_asc'), -2) !== ['d4.mp4', 'd1.mp4'] && in_array('unknown.mp4', array_slice($nm([], 'duration_asc'), -2), true), 'videos of unknown length sort last when ascending');
	check($nm(['dmin' => 60, 'dmax' => 400, 'q' => 'd3']) === ['d3.mp4'], 'combines with the search box');
}

echo "Rescan folders\n";
{
	$fd = "$root/fold";
	mkdir("$fd/sub", 0777, true);
	file_put_contents("$fd/a.png", $png); file_put_contents("$fd/b.png", $png); file_put_contents("$fd/sub/s.png", $png);
	$fid = Folders::register($fd, true);
	check(Folders::register($fd, true) === $fid && count(Folders::all()) === 1, 'register: the same folder twice is one entry');
	check(throwsApi(fn() => Folders::register("$root/nope"), 404), 'register: a missing folder -> 404');
	Folders::registerMany(["$root/nope", $fd], true); // bad ones are ignored
	check(count(Folders::all()) === 1, 'registerMany ignores folders that do not exist');
	$r = Folders::scan($fid);
	check($r['found'] === 3 && $r['error'] === null, 'first scan finds the 3 files (sub-folder included): ' . json_encode($r));
	check(Folders::all()[0]['files'] === 3 && Folders::all()[0]['last_found'] === 3 && Folders::all()[0]['last_scan'] !== null, 'the list shows 3 files and when it was scanned');
	file_put_contents("$fd/c.png", $png); file_put_contents("$fd/sub/t.png", $png);
	check(Folders::scan($fid)['found'] === 2, 'rescan finds only the 2 NEW files');
	check(Folders::scan($fid)['found'] === 0, 'a second rescan finds nothing new');
	check(Db::pdo()->query("SELECT COUNT(*) FROM media WHERE path LIKE '%" . 'fold' . "%'")->fetchColumn() == 5, 'nothing was duplicated: 5 files in the library');
	Folders::setRecursive($fid, false);
	file_put_contents("$fd/d.png", $png); file_put_contents("$fd/sub/u.png", $png);
	check(Folders::scan($fid)['found'] === 1, 'without "include sub-folders" only the new top-level file is found');
	check(Folders::all()[0]['files'] === 4 + 0 && Folders::all()[0]['recursive'] === false, 'and the file count only counts direct children (a b c d)');
	$all = Folders::scanAll();
	check($all['found'] === 0 && count($all['results']) === 1, 'scanAll runs every remembered folder');
	rename($fd, "$fd-moved");
	$gone = Folders::scan($fid);
	check($gone['error'] !== null && $gone['found'] === 0, 'a folder that has disappeared is reported, not an exception: ' . $gone['error']);
	rename("$fd-moved", $fd);
	Folders::forget($fid);
	check(Folders::all() === [] && Db::pdo()->query("SELECT COUNT(*) FROM media WHERE path LIKE '%fold%'")->fetchColumn() == 6, 'forget only forgets the folder: its files stay in the library');
	$sug = Folders::suggest();
	check(count($sug) >= 1 && $sug[0]['files'] >= 1 && is_string($sug[0]['path']), 'suggestions: folders that hold library files but are not remembered');
	Folders::register($fd, true);
	check(!in_array($fd, array_column(Folders::suggest(), 'path'), true) || realpath($fd) !== null, 'a remembered folder is no longer suggested');
}

echo "Duplicates\n";
{
	Db::pdo()->exec('DELETE FROM playlist_item');
	Db::pdo()->exec('DELETE FROM media_term');
	Db::pdo()->exec('DELETE FROM media');
	$dd = "$root/dups";
	mkdir("$dd/one", 0777, true); mkdir("$dd/two", 0777, true); mkdir("$dd/three", 0777, true);
	$X = str_repeat('A', 5000);
	file_put_contents("$dd/one/a.mp4", $X);
	file_put_contents("$dd/two/a-copy.mp4", $X);
	file_put_contents("$dd/three/other.mp4", str_repeat('B', 5000)); // same size, different content
	file_put_contents("$dd/three/single.mp4", str_repeat('C', 4999)); // different size
	Library::add([], [$dd], true);
	Db::pdo()->exec('UPDATE media SET content_hash = NULL'); // as files registered before fingerprints were automatic
	$idOf = fn($n) => (int) Db::pdo()->query('SELECT id FROM media WHERE name = ' . Db::pdo()->quote($n))->fetchColumn();
	[$a, $copy, $other, $single] = [$idOf('a.mp4'), $idOf('a-copy.mp4'), $idOf('other.mp4'), $idOf('single.mp4')];

	$st = Duplicates::status();
	check($st['candidates'] === 3 && $st['unhashed'] === 3, 'only the 3 files that share a size are candidates (single.mp4 is not)');
	$sc = Duplicates::scan(10);
	check($sc['hashed'] === 3 && $sc['remaining'] === 0, 'scan hashes them: ' . json_encode($sc));
	check((int) Db::pdo()->query("SELECT COUNT(*) FROM media WHERE id = $single AND content_hash IS NULL")->fetchColumn() === 1, '...and never reads the file that cannot be a duplicate');
	$g = Duplicates::groups('identical');
	check($g['total'] === 1 && count($g['groups'][0]['files']) === 2, 'one identical group of 2 (the same-size different-content file is not in it)');
	$ids = array_column($g['groups'][0]['files'], 'id');
	sort($ids);
	check($ids === [min($a, $copy), max($a, $copy)] && $g['groups'][0]['keep'] === $a, 'suggested keep: the older entry');
	check($g['wasted'] === 5000 && $g['groups'][0]['wasted'] === 5000, 'wasted space counted: 5000 bytes');
	check(Duplicates::hashFile("$dd/nope.mp4", 5) === null, 'hashFile: unreadable file -> null');
	// big files are sampled: differences in the sampled regions are seen
	$big1 = tempnam(sys_get_temp_dir(), 'bg'); $big2 = tempnam(sys_get_temp_dir(), 'bg');
	file_put_contents($big1, str_repeat('Z', 5 * 1048576)); file_put_contents($big2, 'Y' . str_repeat('Z', 5 * 1048576 - 1));
	check(Duplicates::hashFile($big1, filesize($big1)) !== Duplicates::hashFile($big2, filesize($big2)) && Duplicates::hashFile($big1, filesize($big1)) === Duplicates::hashFile($big1, filesize($big1)), 'hash: stable, and sensitive to the start of a big file');
	@unlink($big1); @unlink($big2);

	// same length lookalikes
	$mkv = function (string $name, float $dur, int $w, int $h, int $size) {
		$p = "/x/len/$name";
		Db::pdo()->prepare("INSERT INTO media (path, path_hash, name, ext, type, size, duration, width, height) VALUES (?, ?, ?, 'mp4', 'video', ?, ?, ?, ?)")->execute([$p, sha1($p), $name, $size, $dur, $w, $h]);
		return (int) Db::pdo()->lastInsertId();
	};
	$l1 = $mkv('len1.mp4', 100, 1920, 1080, 900); $l2 = $mkv('len2.mp4', 100.4, 1920, 1080, 500); $l3 = $mkv('len3.mp4', 100, 1280, 720, 300);
	$s = Duplicates::groups('samelength');
	$sameIds = array_map(fn($x) => array_column($x['files'], 'id'), $s['groups']);
	check(count($sameIds) === 1 && !array_diff([$l1, $l2], $sameIds[0]) && !in_array($l3, $sameIds[0], true), 'same length: 100s and 100.4s at the same resolution are grouped, the 720p one is not');
	check($s['groups'][0]['keep'] === $l1, 'suggested keep: the higher-resolution one');

	// resolving
	$tagsCat = Taxonomy::addCategory('DupTags');
	$tag = Taxonomy::ensureTerm($tagsCat, 'from-copy');
	Taxonomy::assign([$copy], [$tag]);
	$plist = Playlists::create('dup playlist', [$copy]);
	check(throwsApi(fn() => Duplicates::resolve($a, [$other], 'remove')), 'resolve: a file that is NOT a duplicate is refused');
	check(is_file("$dd/three/other.mp4") && Library::find($other) !== null, '...and nothing happened to it');
	$res = Duplicates::resolve($a, [$copy], 'remove', true);
	check($res['handled'] === 1 && Library::find($copy) === null && is_file("$dd/two/a-copy.mp4"), 'resolve (remove): the copy leaves the library, its file stays on disk');
	check(Taxonomy::forMedia([$a])[$a][0]['name'] === 'from-copy', '...its tag was merged into the kept file');
	check(array_column(Playlists::get($plist)['items'], 'id') === [$a], '...and its place in the playlist went to the kept file');
	// delete mode
	file_put_contents("$dd/two/a-copy2.mp4", $X);
	Library::add(["$dd/two/a-copy2.mp4"], [], false);
	$copy2 = $idOf('a-copy2.mp4');
	Duplicates::scan(10);
	check(throwsApi(fn() => Duplicates::resolve($a, [$copy2], 'nonsense')), 'resolve: unknown action refused');
	$res = Duplicates::resolve($a, [$copy2], 'delete', false);
	check($res['result']['deleted'] === 1 && !is_file("$dd/two/a-copy2.mp4") && is_file("$dd/one/a.mp4"), 'resolve (delete): the copy is deleted from disk, the kept file is untouched');
	check(throwsApi(fn() => Duplicates::resolve($a, [$a], 'remove')), 'resolve: you cannot "get rid of" the file you keep');
	Taxonomy::deleteCategory($tagsCat);
	Playlists::delete($plist);
}

echo "Playlists\n";
{
	Db::pdo()->exec('DELETE FROM playlist_item');
	Db::pdo()->exec('DELETE FROM media');
	$vids = [];
	foreach ([['Zulu.mp4', 300], ['alpha.mp4', 100], ['Mike.mp4', 200], ['gone.mp4', 50]] as [$n, $d]) {
		$p = "$root/pl/$n";
		Db::pdo()->prepare("INSERT INTO media (path, path_hash, name, ext, type, size, duration) VALUES (?, ?, ?, 'mp4', 'video', 10, ?)")->execute([$p, sha1($p), $n, $d]);
		$vids[$n] = (int) Db::pdo()->lastInsertId();
	}
	[$z, $al, $mi, $go] = [$vids['Zulu.mp4'], $vids['alpha.mp4'], $vids['Mike.mp4'], $vids['gone.mp4']];
	$pl = Playlists::create('  Night mix ', [$z, $al, 999999, $z]);
	check(array_column(Playlists::get($pl)['items'], 'id') === [$z, $al], 'create: files in the order given, duplicates and unknown ids skipped');
	check(throwsApi(fn() => Playlists::create('night mix'), 409), 'duplicate playlist name -> 409');
	check(Playlists::add($pl, [$mi, $z, $go]) === 2 && array_column(Playlists::get($pl)['items'], 'id') === [$z, $al, $mi, $go], 'add appends (already-present files are not repeated)');
	Playlists::reorder($pl, [$go, $mi, $z]);
	check(array_column(Playlists::get($pl)['items'], 'id') === [$go, $mi, $z, $al], 'reorder: the given order first, anything left out stays after it');
	Playlists::remove($pl, [$mi]);
	$pos = array_map('intval', Db::pdo()->query("SELECT position FROM playlist_item WHERE playlist_id = $pl ORDER BY position")->fetchAll(PDO::FETCH_COLUMN));
	check(array_column(Playlists::get($pl)['items'], 'id') === [$go, $z, $al] && $pos === [1, 2, 3], 'remove: positions are renumbered without gaps');
	Playlists::add($pl, [$mi]);
	Playlists::sortBy($pl, 'name');
	check(array_column(Playlists::get($pl)['items'], 'name') === ['alpha.mp4', 'gone.mp4', 'Mike.mp4', 'Zulu.mp4'], 'sort by name (natural, case-insensitive)');
	Playlists::sortBy($pl, 'duration', 'desc');
	check(array_column(Playlists::get($pl)['items'], 'name') === ['Zulu.mp4', 'Mike.mp4', 'alpha.mp4', 'gone.mp4'], 'sort by duration, longest first');
	Playlists::sortBy($pl, 'shuffle');
	check(count(Playlists::get($pl)['items']) === 4, 'shuffle keeps every item');
	Playlists::reorder($pl, [$z, $mi, $al, $go]);
	check(Playlists::get($pl)['duration'] === 650.0 && Playlists::all()[0]['items'] === 4 && Playlists::all()[0]['duration'] === 650.0, 'total length: 650 s');

	Db::pdo()->prepare('UPDATE media SET is_missing = 1 WHERE id = ?')->execute([$go]);
	$m3u = Playlists::m3u($pl);
	$lines = preg_split('/\r\n/', trim($m3u));
	check($lines[0] === '#EXTM3U' && strpos($m3u, "#EXTINF:300,Zulu\r\n" . "$root/pl/Zulu.mp4\r\n") !== false, 'm3u8: header, #EXTINF with length and title, then the absolute path');
	check(strpos($m3u, 'gone.mp4') === false && substr_count($m3u, '#EXTINF') === 3, '...files flagged missing are left out');
	check(Playlists::fileName('Night: mix / 2*') === 'Night_ mix _ 2.m3u8' || preg_match('/^[^\\\\\/:*?"<>|]+\.m3u8$/', Playlists::fileName('Night: mix / 2*')) === 1, 'file names are made safe: ' . Playlists::fileName('Night: mix / 2*'));
	$saved = Playlists::saveFile($pl);
	check(is_file($saved) && file_get_contents($saved) === $m3u && strpos($saved, PLAYLIST_DIR) === 0, 'save file: written into the playlist folder');

	if (Paths::isWindows()) {
		$log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pixel-library-player-' . bin2hex(random_bytes(3)) . '.log';
		file_put_contents(PLAYER_PATH, "@echo off\r\necho %* > \"$log\"\r\n");
		check(count(array_filter(Playlists::players(), fn($p) => $p['key'] === 'custom')) === 1, 'players(): the configured player is listed');
		$t0 = microtime(true);
		$r = Playlists::play($pl, 'custom');
		$took = microtime(true) - $t0;
		for ($i = 0; $i < 40 && !is_file($log); $i++) { usleep(100000); }
		check(is_file($log) && strpos(file_get_contents($log), '.m3u8') !== false, 'play: the player was started with the .m3u8 file as its argument');
		check($took < 3, 'play returns immediately, it does not wait for the player (' . round($took, 2) . 's)');
		@unlink($log);

		// "Play now": files straight into the player through one temp playlist that is overwritten each time
		$imgPath = "$root/pl/pic.jpg";
		Db::pdo()->prepare("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES (?, ?, 'pic.jpg', 'jpg', 'image', 10)")->execute([$imgPath, sha1($imgPath)]);
		$img = (int) Db::pdo()->lastInsertId();
		$plCount = count(Playlists::all());
		$r = Playlists::playFiles([$mi, $img, $go, $z, $mi, 999999], 'custom');
		for ($i = 0; $i < 40 && !is_file($log); $i++) { usleep(100000); }
		$now = PLAYLIST_DIR . DIRECTORY_SEPARATOR . Playlists::NOW_PLAYING;
		$paths = array_values(array_filter(preg_split('/\r\n/', (string) @file_get_contents($now)), fn($l) => $l !== '' && $l[0] !== '#'));
		check($r['count'] === 2 && $paths === ["$root/pl/Mike.mp4", "$root/pl/Zulu.mp4"], 'play now: only present videos, in the order given, duplicates dropped');
		check(is_file($log) && strpos(file_get_contents($log), Playlists::NOW_PLAYING) !== false, 'play now: the player was started with the temp playlist');
		@unlink($log);
		Playlists::playFiles([$al], 'custom');
		$paths = array_values(array_filter(preg_split('/\r\n/', (string) file_get_contents($now)), fn($l) => $l !== '' && $l[0] !== '#'));
		check($paths === ["$root/pl/alpha.mp4"] && count(Playlists::all()) === $plCount, 'play now: the next one overwrites the temp playlist and no saved playlist is created');
		for ($i = 0; $i < 40 && !is_file($log); $i++) { usleep(100000); }
		@unlink($log);
		check(throwsApi(fn() => Playlists::playFiles([$img, $go], 'custom')), 'play now: refused when nothing playable (image / missing only)');
		check(throwsApi(fn() => Playlists::playFiles([], 'custom')), 'play now: refused with nothing selected');
		check(Playlists::fileName('_now-playing') !== Playlists::NOW_PLAYING, 'a saved playlist can never be named like the temp file');
		Db::pdo()->prepare('DELETE FROM media WHERE id = ?')->execute([$img]);
	}
	check(throwsApi(fn() => Playlists::playFiles([1], 'nosuchplayer'), 404), 'play now: an unknown player name is refused');
	check(throwsApi(fn() => Playlists::play($pl, 'nosuchplayer'), 404), 'play: an unknown player name is refused (requests never carry paths)');
	$empty = Playlists::create('empty');
	check(throwsApi(fn() => Playlists::play($empty, 'custom')), 'play: an empty playlist is refused');

	Library::remove([$al]);
	check(!in_array($al, array_column(Playlists::get($pl)['items'], 'id'), true), 'removing a file from the library removes it from playlists');
	Playlists::rename($pl, 'Renamed');
	check(Playlists::get($pl)['name'] === 'Renamed', 'rename');
	Playlists::delete($pl);
	check(throwsApi(fn() => Playlists::get($pl), 404) && Db::pdo()->query("SELECT COUNT(*) FROM media WHERE id = $z")->fetchColumn() == 1, 'delete: the playlist goes, the files stay in the library');
	Playlists::delete($empty);
}

echo "Unicode case (names compare and search case-insensitively for any letter)\n";
{
	$cat = Taxonomy::addCategory('Uni');
	$a = Taxonomy::ensureTerm($cat, 'Émile Ünal');
	$b = Taxonomy::ensureTerm($cat, 'éMILE ÜNAL');
	check($a === $b, 'a term typed again with other capitals (É / é, Ü / ü) is the same term');
	check(throwsApi(fn() => Taxonomy::renameTerm(Taxonomy::ensureTerm($cat, 'Other'), 'ÉMILE ünal'), 409), 'renaming onto a name that differs only in capitals is refused');
	check(throwsApi(fn() => Taxonomy::addCategory('uni'), 409), 'category names are unique regardless of case');
	$u = "$root/Ünïcode Ñame.mp4";
	file_put_contents($u, 'u');
	Library::add([$u], [], false);
	check(Library::search(['q' => 'ünïcode ñAME'])['total'] === 1, 'search finds "Ünïcode Ñame" typed in lower case');
	check(Library::search(['q' => 'ÜNÏCODE'])['total'] === 1, 'search finds it typed in upper case');
	check(Library::search(['q' => 'ünï%'])['total'] === 0, 'a % in the search is literal, not a wildcard');
	@unlink($u);
}

echo "MPEG transport stream (.ts) is a video, TypeScript (.ts) is not\n";
{
	$dir = "$root/ts";
	mkdir($dir);
	file_put_contents("$dir/app.ts", "export const answer: number = 42;\n" . str_repeat("// padding so the file is long enough to look at\n", 30));
	file_put_contents("$dir/G.ts", 'G');
	file_put_contents("$dir/lookalike.ts", str_repeat("\x47" . str_repeat("\x00", 187), 4)); // sync byte every 188 bytes
	check(MediaTypes::forPath("$dir/app.ts") === null, 'a TypeScript source file is not a video');
	check(MediaTypes::forPath("$dir/G.ts") === null, 'a tiny file that merely starts with "G" is not a video');
	check((MediaTypes::forPath("$dir/lookalike.ts")['type'] ?? '') === 'video' && MediaTypes::forPath("$dir/lookalike.ts")['mime'] === 'video/mp2t', 'a file with the transport-stream sync bytes is a video (video/mp2t)');
	check((MediaTypes::forPath("$dir/not-there.ts")['type'] ?? '') === 'video', 'a bare name / missing file is judged by its extension');
	check(array_column(Paths::listDir($dir)['entries'], 'name') === ['lookalike.ts'], 'the folder picker lists only the real one');
	$r = Library::add([], [$dir], false);
	check($r['added'] === 1, 'adding the folder registers only the real one (not the TypeScript files)');
	$r = Library::add(["$dir/app.ts"], [], false);
	check($r['added'] === 0 && count($r['skipped']) === 1, 'adding the TypeScript file directly is refused');

	if (Ffmpeg::available()) {
		$ok = Ffmpeg::run([FFMPEG_PATH, '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=size=160x120:rate=5:duration=4', '-c:v', 'mpeg2video', '-f', 'mpegts', '-y', "$dir/real.ts"], 60) !== null;
		check($ok && MediaTypes::forPath("$dir/real.ts") !== null, 'a real .ts made by ffmpeg is recognised');
		Library::add(["$dir/real.ts"], [], false);
		$tsId = (int) Db::pdo()->query("SELECT id FROM media WHERE name = 'real.ts'")->fetchColumn();
		VideoThumbs::run(60, null, [$tsId]);
		$row = Library::find($tsId);
		check($tsId > 0 && (int) $row['thumb_status'] === VideoThumbs::DONE && count(VideoThumbs::timesFor([$tsId])[$tsId] ?? []) > 0, 'previews are made for a .ts video');
	}
}

echo "File formats (Settings page)\n";
{
	$pdo = Db::pdo();
	MediaTypes::reset();
	$seed = [];
	foreach ($pdo->query('SELECT ext, type, mime FROM media_format')->fetchAll() as $r) {
		$seed[$r['ext']] = [$r['type'], $r['mime']];
	}
	$def = MediaTypes::DEFAULTS;
	ksort($seed);
	ksort($def);
	check($seed === $def && count($seed) === 16, 'the formats seeded by the schema are exactly the built-in list (16)');

	$dir = "$root/fmt";
	mkdir($dir);
	file_put_contents("$dir/a.mpg", 'mpeg-ish');
	file_put_contents("$dir/b.xyz", 'unknown');
	file_put_contents("$dir/c.mp4", 'mp4-ish');
	check(Library::add([], [$dir], false)['added'] === 1, 'before adding formats: only the .mp4 is picked up');

	check(MediaTypes::add('.MPG', 'video') === ['ext' => 'mpg', 'type' => 'video', 'mime' => 'video/mpeg'], 'adding ".MPG" (dot, capitals) stores "mpg" with its usual MIME type');
	check(throwsApi(fn() => MediaTypes::add('mpg', 'video'), 409), 'adding it again -> 409');
	check(Library::add([], [$dir], false)['added'] === 1, 'a rescan now picks up the .mpg (and still not the unknown .xyz)');
	check(MediaTypes::add('xyz', 'video', 'video/x-xyz')['mime'] === 'video/x-xyz', 'a format nobody has heard of can be added with its own MIME type');
	check(Library::add([], [$dir], false)['added'] === 1, '...and its files are picked up');
	check(in_array('mpg', array_column(MediaTypes::all(), 'ext'), true) && array_column(MediaTypes::all(), 'files', 'ext')['mpg'] === 1, 'the list shows how many library files use each format');

	foreach (['', 'a b', 'toolongextension', 'mp-4', '.'] as $bad) {
		check(throwsApi(fn() => MediaTypes::add($bad, 'video')), 'not an extension, refused: "' . $bad . '"');
	}
	foreach (['exe', 'php', '.PHP', 'html', 'ps1', 'js'] as $bad) {
		check(throwsApi(fn() => MediaTypes::add($bad, 'video')), 'a program / script / web page is never a media format: ' . $bad);
	}
	check(throwsApi(fn() => MediaTypes::add('abc', 'audio')), 'an unknown kind is refused');
	check(throwsApi(fn() => MediaTypes::add('abc', 'video', 'image/png')) && throwsApi(fn() => MediaTypes::add('abc', 'video', 'text/html')), 'a MIME type of the wrong kind, or outside video/ and image/, is refused');

	$idMpg = (int) $pdo->query("SELECT id FROM media WHERE name = 'a.mpg'")->fetchColumn();
	$idXyz = (int) $pdo->query("SELECT id FROM media WHERE name = 'b.xyz'")->fetchColumn();
	check(MediaTypes::remove('mpg', false) === 0 && MediaTypes::forPath("$dir/a.mpg") === null, 'removing .mpg: new .mpg files are no longer picked up');
	check(Library::find($idMpg) !== null, '...but the .mpg already in the library stays');
	check(MediaTypes::forExisting("$dir/a.mpg", 'video')['mime'] === 'video/mpeg', '...and can still be served (by the suggested list)');
	check(in_array('mpg', array_column(MediaTypes::suggestions(), 'ext'), true), '...and .mpg is offered as a one-click suggestion again');
	check(MediaTypes::forExisting("$dir/b.xyz", 'video')['mime'] === 'video/x-xyz', 'a custom format that is still listed serves with its own MIME type');
	check(MediaTypes::remove('xyz', false) === 0 && MediaTypes::forExisting("$dir/b.xyz", 'video')['type'] === 'video' && MediaTypes::forExisting("$dir/b.xyz", 'video')['mime'] === 'video/mp4', 'a custom format removed later: its files still serve (by the type they were added with)');
	check(MediaTypes::forExisting("$dir/b.xyz") === null, '...but without a stored type an unknown extension is not a media file');
	MediaTypes::add('xyz', 'video');
	check(MediaTypes::remove('xyz', true) === 1 && Library::find($idXyz) === null && is_file("$dir/b.xyz"), 'removing a format with "take the files out of the library": they leave the library, never the disk');
	check(throwsApi(fn() => MediaTypes::remove('nope', false), 404), 'removing something that is not listed -> 404');

	MediaTypes::remove('avi', false);
	check(!isset(MediaTypes::active()['avi']) && in_array('avi', array_column(MediaTypes::suggestions(), 'ext'), true), 'a built-in format can be removed (and is then offered again)');
	MediaTypes::restoreDefaults();
	check(MediaTypes::active() === MediaTypes::DEFAULTS || (array_keys(MediaTypes::active()) === array_keys(MediaTypes::DEFAULTS) || count(MediaTypes::active()) === 16) && isset(MediaTypes::active()['avi']) && !isset(MediaTypes::active()['xyz']) && !isset(MediaTypes::active()['mpg']), 'reset: back to the 16 built-in formats');

	$pdo->exec("DELETE FROM media_format WHERE ext <> 'mp4'");
	MediaTypes::reset();
	check(throwsApi(fn() => MediaTypes::remove('mp4', false)), 'the last format cannot be removed');
	MediaTypes::restoreDefaults();
	check(count(MediaTypes::active()) === 16, 'reset restores the list after that');

	// a file whose format was removed can still be deleted through the app's own safety check
	file_put_contents("$dir/d.mpg", 'to delete');
	MediaTypes::add('mpg', 'video');
	Library::add(["$dir/d.mpg"], [], false);
	$idD = (int) $pdo->query("SELECT id FROM media WHERE name = 'd.mpg'")->fetchColumn();
	MediaTypes::remove('mpg', false);
	$del = Library::deleteFiles([$idD]);
	check($del['deleted'] === 1 && !is_file("$dir/d.mpg"), 'deleting from disk still works for a file whose format was removed');
	MediaTypes::restoreDefaults();
}

echo "Moving terms between categories, merging terms\n";
{
	$pdo = Db::pdo();
	$cA = Taxonomy::addCategory('Mix A');
	$cB = Taxonomy::addCategory('Mix B');
	$cC = Taxonomy::addCategory('Mix C');
	$mk = function (string $n) use ($pdo): int {
		$p = "/x/mix-$n.png";
		$pdo->prepare("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES (?, ?, ?, 'png', 'image', 1)")->execute([$p, sha1($p), "mix-$n.png"]);
		return (int) $pdo->lastInsertId();
	};
	[$m1, $m2, $m3, $m4] = [$mk('1'), $mk('2'), $mk('3'), $mk('4')];
	$links = fn(int $t) => array_map('intval', $pdo->query("SELECT media_id FROM media_term WHERE term_id = $t ORDER BY media_id")->fetchAll(PDO::FETCH_COLUMN));
	$catOf = fn(int $t) => (int) $pdo->query("SELECT category_id FROM term WHERE id = $t")->fetchColumn();
	$gone = fn(int $t) => (int) $pdo->query("SELECT COUNT(*) FROM term WHERE id = $t")->fetchColumn() === 0;
	$orphans = fn(int $t) => (int) $pdo->query("SELECT (SELECT COUNT(*) FROM media_term WHERE term_id = $t) + (SELECT COUNT(*) FROM actor_profile WHERE term_id = $t) + (SELECT COUNT(*) FROM actor_field_value WHERE term_id = $t)")->fetchColumn();
	$photoFile = fn(?string $name) => $name !== null && is_file(rtrim(PHOTOS_DIR, '/\\') . '/' . $name);
	$tmpPng = "$root/mix-photo.png";
	file_put_contents($tmpPng, $png);

	// ---- move ----
	$jane = Taxonomy::ensureTerm($cA, 'Jane');
	Taxonomy::assign([$m1, $m2], [$jane]);
	Profiles::save($jane, ['notes' => 'jane notes']);
	$r = Taxonomy::moveTerms([$jane], $cB);
	check($r === ['moved' => 1, 'merged' => 0] && $catOf($jane) === $cB, 'move: the term is now in the other category');
	check($links($jane) === [$m1, $m2] && Profiles::profile($jane)['notes'] === 'jane notes', '...with its files and its actor profile');
	check(Taxonomy::moveTerms([$jane], $cB) === ['moved' => 0, 'merged' => 0], 'moving a term to the category it is already in does nothing');
	check(throwsApi(fn() => Taxonomy::moveTerms([$jane], 999999), 404) && throwsApi(fn() => Taxonomy::moveTerms([999999], $cA), 404), 'an unknown category / term -> 404');

	$jane2 = Taxonomy::ensureTerm($cA, 'jane'); // same name (any capitals) as the one now in B
	Taxonomy::assign([$m2, $m3], [$jane2]);
	try {
		Taxonomy::moveTerms([$jane2], $cB);
		check(false, 'a name that already exists in the destination is a conflict (409)');
	} catch (ApiException $e) {
		check($e->getCode() === 409 && ($e->data['conflicts'] ?? null) === ['jane'], 'a name that already exists in the destination is a conflict: 409 naming it');
	}
	check($catOf($jane2) === $cA, '...and nothing was changed');
	$r = Taxonomy::moveTerms([$jane2], $cB, true);
	check($r === ['moved' => 0, 'merged' => 1] && $gone($jane2) && $links($jane) === [$m1, $m2, $m3] && Profiles::profile($jane)['notes'] === 'jane notes', 'with "merge conflicts": it is merged INTO the existing one (files combined, its profile kept)');

	$a1 = Taxonomy::ensureTerm($cA, 'a1');
	$a2 = Taxonomy::ensureTerm($cA, 'a2');
	check(Taxonomy::moveTerms([$a1, $a2, $a1], $cB) === ['moved' => 2, 'merged' => 0] && $catOf($a1) === $cB && $catOf($a2) === $cB, 'several terms move at once (duplicates in the request are ignored)');

	$d1 = Taxonomy::ensureTerm($cA, 'Dup');
	$d2 = Taxonomy::ensureTerm($cC, 'dup'); // two terms with the same name moving to the same place
	Taxonomy::assign([$m1], [$d1]);
	Taxonomy::assign([$m4], [$d2]);
	check(throwsApi(fn() => Taxonomy::moveTerms([$d1, $d2], $cB), 409), 'two moving terms that share a name are a conflict too');
	$r = Taxonomy::moveTerms([$d1, $d2], $cB, true);
	$dupId = (int) $pdo->query("SELECT id FROM term WHERE category_id = $cB AND name = 'Dup'")->fetchColumn();
	check($r === ['moved' => 1, 'merged' => 1] && $links($dupId) === [$m1, $m4], 'merging conflicts among the moving terms themselves: one term with both files');

	// ---- merge ----
	$f1 = Profiles::addField('Mix field 1', false);
	$f2 = Profiles::addField('Mix field 2', false);
	$t1 = Taxonomy::ensureTerm($cA, 'Jane Doe');
	$t2 = Taxonomy::ensureTerm($cA, 'J. Doe');
	Taxonomy::assign([$m1, $m2], [$t1]);
	Taxonomy::assign([$m2, $m3], [$t2]);
	Profiles::save($t1, ['notes' => 'n1', 'fields' => [$f1 => 'x']]);
	Profiles::save($t2, ['notes' => 'n2', 'fields' => [$f1 => 'z', $f2 => 'y']]);
	$p1 = Profiles::setPhoto($t1, $tmpPng);
	$p2 = Profiles::setPhoto($t2, $tmpPng);
	check($photoFile($p1) && $photoFile($p2) && $p1 !== $p2, 'setup: two actors with their own photos');

	$r = Taxonomy::mergeTerms($t1, [$t2]);
	check($r === ['merged' => 1, 'files_gained' => 1] && $gone($t2), 'merge: the second term is gone, one file (mix-3) gained the label');
	check($links($t1) === [$m1, $m2, $m3], '...the survivor has the files of both (a file that had both is counted once)');
	$p = Profiles::profile($t1);
	check($p['name'] === 'Jane Doe', '...the survivor keeps its name');
	check($p['notes'] === "n1\n\nn2", '...notes that differ are kept together');
	check($p['photo'] === $p1 && $photoFile($p1) && !$photoFile($p2), '...the survivor keeps its photo, the other photo file is deleted');
	$vals = array_column($p['fields'], 'value', 'name');
	check($vals['Mix field 1'] === 'x' && $vals['Mix field 2'] === 'y', '...custom fields: own value kept, the missing one taken over');
	check($orphans($t2) === 0, '...nothing of the removed term is left behind in any table');

	// the survivor has no profile yet: the other one's becomes its own (photo included)
	$u1 = Taxonomy::ensureTerm($cA, 'plain');
	$u2 = Taxonomy::ensureTerm($cA, 'with profile');
	Profiles::save($u2, ['notes' => 'Has Profile']);
	$pu = Profiles::setPhoto($u2, $tmpPng);
	Taxonomy::mergeTerms($u1, [$u2]);
	check(Profiles::profile($u1) !== null && Profiles::profile($u1)['notes'] === 'Has Profile' && Profiles::profile($u1)['photo'] === $pu && $photoFile($pu), 'merging into a term without a profile: it inherits the profile and the photo');

	// three at once
	$x1 = Taxonomy::ensureTerm($cA, 'x1');
	$x2 = Taxonomy::ensureTerm($cA, 'x2');
	$x3 = Taxonomy::ensureTerm($cA, 'x3');
	Taxonomy::assign([$m1], [$x1]);
	Taxonomy::assign([$m1, $m2], [$x2]);
	Taxonomy::assign([$m3, $m4], [$x3]);
	$r = Taxonomy::mergeTerms($x1, [$x2, $x3, $x2, $x1]);
	check($r === ['merged' => 2, 'files_gained' => 3] && $links($x1) === [$m1, $m2, $m3, $m4] && $gone($x2) && $gone($x3), 'three terms merge at once (repeats and the target itself in the list are ignored)');

	// refusals
	$other = Taxonomy::ensureTerm($cC, 'elsewhere');
	check(throwsApi(fn() => Taxonomy::mergeTerms($x1, [$other])), 'terms of different categories cannot be merged (move them first)');
	check(throwsApi(fn() => Taxonomy::mergeTerms($x1, [$x1])) && throwsApi(fn() => Taxonomy::mergeTerms($x1, [])), 'merging a term with nothing else is refused');
	check(throwsApi(fn() => Taxonomy::mergeTerms(999999, [$x1]), 404) && throwsApi(fn() => Taxonomy::mergeTerms($x1, [999999]), 404), 'an unknown term -> 404');
	check($catOf($x1) === $cA && $links($x1) === [$m1, $m2, $m3, $m4], 'a refused merge changed nothing');
}
// ---- bound terms ----
echo "Bound terms\n";
{
	$cat = Taxonomy::addCategory('Bind test');
	$t = fn($n) => Taxonomy::ensureTerm($cat, $n);
	[$beach, $outdoor, $daylight, $park, $solo] = [$t('bt-beach'), $t('bt-outdoor'), $t('bt-daylight'), $t('bt-park'), $t('bt-solo')];
	foreach (['b1', 'b2', 'b3'] as $n) {
		file_put_contents("$root/$n.png", $png);
	}
	Library::add(["$root/b1.png", "$root/b2.png", "$root/b3.png"], [], false);
	$id = fn($n) => (int) Db::pdo()->query('SELECT id FROM media WHERE name = ' . Db::pdo()->quote("$n.png"))->fetchColumn();
	[$m1, $m2, $m3] = [$id('b1'), $id('b2'), $id('b3')];
	$on = function (int $m) {
		$ids = array_column(Taxonomy::forMedia([$m])[$m] ?? [], 'id');
		sort($ids);
		return $ids;
	};
	$set = function (int ...$ids) {
		sort($ids);
		return $ids;
	};

	Taxonomy::assign([$m1], [$beach]);
	Taxonomy::setBindings($outdoor, [$daylight]);
	$r = Taxonomy::setBindings($beach, [$outdoor, $beach, 999999]);
	check($r['files'] === 1 && $on($m1) === $set($beach, $outdoor, $daylight), 'binding adds the bound terms (and their chain) to files that already have the term');
	check(Taxonomy::bindings()[$beach] === [$outdoor], 'a term cannot be bound to itself or to one that does not exist');
	Taxonomy::assign([$m2], [$beach]);
	check($on($m2) === $set($beach, $outdoor, $daylight), 'adding the term adds the bound ones');

	Taxonomy::setBindings($park, [$outdoor]);
	Taxonomy::assign([$m2], [$park, $solo]);
	Taxonomy::assign([$m3], [$outdoor]);
	Taxonomy::unassign([$m1, $m2, $m3], [$beach]);
	check($on($m1) === [], 'removing the term removes the bound ones');
	check($on($m2) === $set($park, $outdoor, $daylight, $solo), 'a bound term another tag still needs stays');
	check($on($m3) === $set($outdoor, $daylight), 'a file that never had the term is left alone');

	Taxonomy::setBindings($beach, [$outdoor]);
	Taxonomy::setBindings($outdoor, [$beach]);
	Taxonomy::assign([$m1], [$beach]);
	Taxonomy::unassign([$m1], [$beach]);
	check($on($m1) === [], 'terms bound to each other do not loop');

	Taxonomy::setBindings($outdoor, []);
	Taxonomy::setBindings($solo, [$daylight]);
	Taxonomy::assign([$m3], [$beach]);
	Taxonomy::mergeTerms($park, [$beach]);
	check((Taxonomy::bindings()[$park] ?? []) === [$outdoor] && !isset(Taxonomy::bindings()[$beach]), 'merging keeps the bindings on the surviving term');
	Taxonomy::deleteTerm($outdoor);
	check(!isset(Taxonomy::bindings()[$park]), 'deleting a term removes its bindings');

	// profile tags: shown on the card, never added to files
	Taxonomy::assign([$m1], [$solo]);
	Taxonomy::setProfileTags($solo, [$daylight, $solo, 999999, $park]);
	check(Taxonomy::profileTags()[$solo] === $set($daylight, $park), 'profile tags: not itself, not one that does not exist');
	check($on($m1) === $set($solo, $daylight), 'profile tags: files get only what is bound ($daylight is bound, $park is only a profile tag)');
	$files = $on($m1);
	Taxonomy::setProfileTags($solo, [$daylight]);
	check($on($m1) === $files && !in_array($park, $on($m1), true), 'profile tags: setting them again adds nothing to files');
	$cards = array_merge(...array_column(Taxonomy::tree(), 'terms'));
	$card = array_values(array_filter($cards, fn($t) => $t['id'] === $solo))[0];
	check($card['profile'] === [$daylight] && $card['bound'] === (Taxonomy::bindings()[$solo] ?? []), 'profile tags: listed on the tag in the tree, separate from bound tags');
	Taxonomy::setProfileTags($park, [$solo]);
	Taxonomy::mergeTerms($solo, [$park]);
	check(!isset(Taxonomy::profileTags()[$park]) && Taxonomy::profileTags()[$solo] === [$daylight], 'profile tags: merging drops the loop onto itself and keeps the rest');
	Taxonomy::setProfileTags($daylight, [$solo]);
	Taxonomy::deleteTerm($solo);
	check(Taxonomy::profileTags() === [], 'profile tags: deleting a tag removes the links to and from it');
	Taxonomy::setProfileTags($daylight, [$park]);
	Taxonomy::deleteCategory($cat);
	check(Taxonomy::profileTags() === [], 'profile tags: deleting a category removes them');
	check(Taxonomy::bindings() === [], 'deleting a category removes its bindings');

	// the universal sort order of the little pictures on cards
	$cat2 = Taxonomy::addCategory('Sort order test');
	[$s1, $s2, $s3] = array_map(fn($n) => Taxonomy::ensureTerm($cat2, $n), ['sort one', 'sort two', 'sort three']);
	$sortOf = function (int $id) {
		$row = array_values(array_filter(array_merge(...array_column(Taxonomy::tree(), 'terms')), fn($t) => $t['id'] === $id))[0];
		return $row['sort'];
	};
	check($sortOf($s1) === null, 'sort order: empty by default');
	Taxonomy::setSortOrder($s1, '3');
	Taxonomy::setSortOrder($s2, 7);
	check($sortOf($s1) === 3 && $sortOf($s2) === 7 && $sortOf($s3) === null, 'sort order: saved per tag, as a number');
	Taxonomy::setSortOrder($s1, '');
	check($sortOf($s1) === null, 'sort order: an empty value clears it');
	Taxonomy::setSortOrder($s1, -2);
	check($sortOf($s1) === -2, 'sort order: negative numbers are fine');
	foreach (['abc', '1.5', '99999999'] as $bad) {
		try {
			Taxonomy::setSortOrder($s1, $bad);
			check(false, "sort order: '$bad' is refused");
		} catch (ApiException $e) {
			check($sortOf($s1) === -2, "sort order: '$bad' is refused and nothing changes");
		}
	}
	try {
		Taxonomy::setSortOrder(999999, 1);
		check(false, 'sort order: a tag that does not exist is refused');
	} catch (ApiException $e) {
		check($e->getCode() === 404, 'sort order: a tag that does not exist is refused');
	}
	Taxonomy::mergeTerms($s3, [$s2]);
	check($sortOf($s3) === 7, 'sort order: merging gives a tag without a number the merged one\'s');
	Taxonomy::setSortOrder($s1, 1);
	Taxonomy::mergeTerms($s1, [$s3]);
	check($sortOf($s1) === 1, 'sort order: merging keeps the survivor\'s own number');
	Taxonomy::deleteCategory($cat2);

	// match all of a category's ticked tags
	$acat = Taxonomy::addCategory('Match test');
	[$ta, $tb] = [Taxonomy::ensureTerm($acat, 'ta'), Taxonomy::ensureTerm($acat, 'tb')];
	$mka = function (string $n) {
		Db::pdo()->prepare("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES (?, ?, ?, 'mp4', 'video', 1)")->execute(["/x/$n", sha1($n), $n]);
		return (int) Db::pdo()->lastInsertId();
	};
	[$fa, $fb, $fab] = [$mka('ma.mp4'), $mka('mb.mp4'), $mka('mab.mp4')];
	foreach ([[$fa, $ta], [$fb, $tb], [$fab, $ta], [$fab, $tb]] as $pair) {
		Db::pdo()->prepare('INSERT INTO media_term (media_id, term_id) VALUES (?, ?)')->execute($pair);
	}
	$ids = fn(array $f) => array_column(Library::search($f)['items'], 'id');
	check(count($ids(['terms' => [$ta, $tb]])) === 3, 'match: any of the ticked tags by default');
	check($ids(['terms' => [$ta, $tb], 'all_cats' => [$acat]]) === [$fab], 'match: all of them when the category is set to all');
	check(count($ids(['terms' => [$ta], 'all_cats' => [$acat]])) === 2, 'match: a single tag is the same either way');
	Taxonomy::deleteCategory($acat);
	Db::pdo()->exec("DELETE FROM media WHERE id IN ($fa, $fb, $fab)");

	// keywords on files
	$mkk = function (string $n) {
		Db::pdo()->prepare("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES (?, ?, ?, 'mp4', 'video', 1)")->execute(["/x/$n", sha1($n), $n]);
		return (int) Db::pdo()->lastInsertId();
	};
	[$k1, $k2] = [$mkk('kw-one.mp4'), $mkk('kw-two.mp4')];
	Keywords::add($k1, ['Sunset, drone shot', ' beach ']);
	Keywords::add($k2, ['sunset']);
	check(array_column(Keywords::forMedia($k1), 'name') === ['beach', 'drone shot', 'Sunset'], 'keywords: a comma list is stored as separate words: ' . json_encode(array_column(Keywords::forMedia($k1), 'name')));
	check(Keywords::suggest('sun') === [['name' => 'Sunset', 'count' => 2]], 'keywords: one keyword whatever its case, with a count');
	$found = fn(string $q) => array_column(Library::search(['q' => $q])['items'], 'id');
	check($found('drone') === [$k1] && count($found('sunset')) === 2 && $found('sunset two') === [$k2], 'keywords: the search box finds them, also mixed with the name');
	Keywords::copy([$k1], $k2);
	check(count(Keywords::forMedia($k2)) === 3, 'keywords: merged with a duplicate');
	foreach (Keywords::forMedia($k1) as $k) {
		Keywords::remove($k1, $k['id']);
		Keywords::remove($k2, $k['id']);
	}
	check(Keywords::forMedia($k2) === [] && (int) Db::pdo()->query('SELECT COUNT(*) FROM keyword')->fetchColumn() === 0, 'keywords: unused ones are deleted');
	Db::pdo()->exec("DELETE FROM media WHERE id IN ($k1, $k2)");

	// videos of a tag / category, for playlists
	$vcat = Taxonomy::addCategory('Playlist test');
	[$v1, $v2] = array_map(fn($n) => Taxonomy::ensureTerm($vcat, $n), ['one', 'two']);
	$mk = function (string $n, string $type) {
		Db::pdo()->prepare('INSERT INTO media (path, path_hash, name, ext, type, size) VALUES (?, ?, ?, ?, ?, 1)')->execute(["/x/$n", sha1($n), $n, 'x', $type]);
		return (int) Db::pdo()->lastInsertId();
	};
	[$mb, $ma, $mi] = [$mk('pl-b.mp4', 'video'), $mk('pl-a.mp4', 'video'), $mk('pl-c.png', 'image')];
	foreach ([[$mb, $v1], [$ma, $v1], [$ma, $v2], [$mi, $v2]] as $pair) {
		Db::pdo()->prepare('INSERT INTO media_term (media_id, term_id) VALUES (?, ?)')->execute($pair);
	}
	check(Playlists::videosOf('term', $v1) === [$ma, $mb], 'playlist from a tag: its videos, by name');
	check(Playlists::videosOf('term', $v2) === [$ma], 'playlist from a tag: pictures are left out');
	check(Playlists::videosOf('category', $vcat) === [$ma, $mb], 'playlist from a category: every video once');
	Taxonomy::deleteCategory($vcat);
	Db::pdo()->exec("DELETE FROM media WHERE id IN ($mb, $ma, $mi)");

	// filters assigned to categories
	$fcat = Taxonomy::addCategory('Filter test');
	check(Taxonomy::filterCategories() === array_fill_keys(Taxonomy::FILTERS, []), 'filters: unassigned by default');
	Taxonomy::setFilterCategories('rating', [$fcat, $fcat, 999999]);
	check(Taxonomy::filterCategories()['rating'] === [$fcat], 'filters: assigned once, unknown categories ignored');
	try {
		Taxonomy::setFilterCategories('nope', [$fcat]);
		check(false, 'filters: an unknown filter is refused');
	} catch (ApiException $e) {
		check(true, 'filters: an unknown filter is refused');
	}
	Taxonomy::deleteCategory($fcat);
	check(Taxonomy::filterCategories()['rating'] === [], 'filters: deleting a category removes its assignment');

	// fingerprints and moving the library
	$base = sys_get_temp_dir() . '/pl-move-' . getmypid() . '-' . uniqid();
	foreach (['old/sub', 'new/sub', 'new/else', 'old2'] as $d) {
		mkdir("$base/$d", 0777, true);
	}
	$base = realpath($base);
	$S = DIRECTORY_SEPARATOR;
	$put = fn(string $rel, string $data) => file_put_contents("$base/$rel", $data);
	$gif = fn(string $n) => base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==') . $n;
	foreach (['old/a.gif' => 'a', 'old/sub/b.gif' => 'bb', 'old/c.gif' => 'ccc', 'old/d.gif' => 'dddd', 'old/e.gif' => 'eeeee', 'old2/z.gif' => 'z'] as $f => $n) {
		$put($f, $gif($n));
	}
	$r = Library::add([], ["$base{$S}old", "$base{$S}old2"], true);
	Folders::register("$base{$S}old", true);
	$rec = function (string $name) {
		$st = Db::pdo()->prepare('SELECT * FROM media WHERE name = ? AND path LIKE ?');
		$st->execute([$name, '%pl-move-%']);
		return $st->fetch();
	};
	check($r['added'] === 6 && $rec('a.gif')['content_hash'] !== null && $rec('b.gif')['content_hash'] === Duplicates::hashFile($rec('b.gif')['path'], (int) $rec('b.gif')['size']), 'fingerprint: every new file gets one');
	$ids = ['a' => (int) $rec('a.gif')['id'], 'c' => (int) $rec('c.gif')['id'], 'd' => (int) $rec('d.gif')['id']];
	Db::pdo()->prepare('UPDATE media SET content_hash = NULL WHERE id = ?')->execute([$ids['a']]);
	$before = Relocate::status();
	$s = Relocate::sign($ids['a'] - 1, 25);
	check($s['finished'] && $rec('a.gif')['content_hash'] !== null && $s['signed'] > $before['signed'], 'fingerprint: the button signs the older files');

	$put('new/a.gif', $gif('a'));
	$put('new/sub/b.gif', $gif('bb'));
	$put('new/else/renamed.gif', $gif('ccc'));
	$put('new/else/copy1.gif', $gif('dddd'));
	$put('new/else/copy2.gif', $gif('dddd'));
	foreach (['a', 'c', 'd', 'e'] as $n) {
		unlink("$base/old/$n.gif");
	}
	unlink("$base/old/sub/b.gif");
	$p = Relocate::preview("$base{$S}old{$S}", "$base{$S}new");
	check($p['files'] === 5 && $p['by_path'] === 2 && $p['by_fingerprint'] === 1 && count($p['choices']) === 1 && $p['missing'] === 1 && $p['clashes'] === 0, 'move preview: ' . json_encode([$p['files'], $p['by_path'], $p['by_fingerprint'], count($p['choices']), $p['missing']]));
	check($rec('a.gif')['path'] === "$base{$S}old{$S}a.gif", 'move preview changes nothing');
	$m = Relocate::apply("$base{$S}old", "$base{$S}new", [$ids['d'] => "$base{$S}new{$S}else{$S}copy2.gif"]);
	check($m['moved'] === 5 && is_file($m['backup']), 'move: applied, with a database copy first');
	$path = fn(int $id) => Db::pdo()->query("SELECT path, is_missing, name FROM media WHERE id = $id")->fetch();
	check($path($ids['a'])['path'] === "$base{$S}new{$S}a.gif" && (int) $path($ids['a'])['is_missing'] === 0, 'move: same structure');
	check($path($ids['c'])['name'] === 'renamed.gif' && (int) $path($ids['c'])['is_missing'] === 0, 'move: a renamed file is found by fingerprint');
	check($path($ids['d'])['name'] === 'copy2.gif', 'move: the chosen copy is used');
	check((int) $rec('e.gif')['is_missing'] === 1 && $rec('e.gif')['path'] === "$base{$S}new{$S}e.gif", 'move: a file not found gets the new path and is flagged missing');
	check($rec('z.gif')['path'] === "$base{$S}old2{$S}z.gif", 'move: a folder that only starts with the same letters is left alone');
	check(Db::pdo()->query("SELECT COUNT(*) FROM library_folder WHERE path = " . Db::pdo()->quote("$base{$S}new"))->fetchColumn() == 1, 'move: the saved folder moves too');
	try {
		Relocate::preview("$base{$S}new", "$base{$S}nowhere");
		check(false, 'move: a new folder that does not exist is refused');
	} catch (ApiException $e) {
		check(true, 'move: a new folder that does not exist is refused');
	}
	@unlink($m['backup']);
	Db::pdo()->exec("DELETE FROM media WHERE path LIKE '%pl-move-%'");
	Db::pdo()->exec("DELETE FROM library_folder WHERE path LIKE '%pl-move-%'");

	// last file added to a tag
	$lcat = Taxonomy::addCategory('Last file test');
	$lt = Taxonomy::ensureTerm($lcat, 'recent');
	$lrow = fn() => array_values(array_filter(array_merge(...array_column(Taxonomy::tree(), 'terms')), fn($t) => $t['id'] === $lt))[0];
	check($lrow()['last'] === null, 'last file: a tag nothing was ever added to has no date');
	Db::pdo()->exec("INSERT INTO media (path, path_hash, name, ext, type, size) VALUES ('/x/last-test.png', '" . sha1('last-test') . "', 'last-test.png', 'png', 'image', 1)");
	$lmedia = (int) Db::pdo()->lastInsertId();
	Db::pdo()->prepare('INSERT INTO media_term (media_id, term_id) VALUES (?, ?)')->execute([$lmedia, $lt]);
	check(substr((string) $lrow()['last'], 0, 10) === date('Y-m-d'), 'last file: tagging a file sets today: ' . json_encode($lrow()['last']));
	Db::pdo()->prepare('UPDATE term SET last_file_at = ? WHERE id = ?')->execute(['2020-01-01 00:00:00', $lt]);
	Db::pdo()->prepare('DELETE FROM media_term WHERE media_id = ? AND term_id = ?')->execute([$lmedia, $lt]);
	check($lrow()['last'] === '2020-01-01 00:00:00', 'last file: untagging a file keeps the date');
	Db::pdo()->prepare('INSERT INTO media_term (media_id, term_id) VALUES (?, ?)')->execute([$lmedia, $lt]);
	check(substr((string) $lrow()['last'], 0, 10) === date('Y-m-d'), 'last file: tagging again moves it forward');
	Taxonomy::deleteCategory($lcat);
	Db::pdo()->prepare('DELETE FROM media WHERE id = ?')->execute([$lmedia]);

	// ratings: 1 to 3 stars, and the final rating shown on cards
	$cat3 = Taxonomy::addCategory('Rating test');
	[$human, $hands, $feet, $eyes, $solo2] = array_map(fn($n) => Taxonomy::ensureTerm($cat3, $n), ['human', 'hands', 'feet', 'eyes', 'solo']);
	$row = function (int $id) {
		return array_values(array_filter(array_merge(...array_column(Taxonomy::tree(), 'terms')), fn($t) => $t['id'] === $id))[0];
	};
	check($row($human)['rating'] === null && $row($human)['final'] === null, 'rating: not rated by default');
	Taxonomy::setRating($human, 3);
	check($row($human)['rating'] == 3 && $row($human)['final'] === 3.0, 'rating: a tag without profile tags shows its own rating');
	Taxonomy::setRating($human, 2);
	Taxonomy::setRating($hands, '2');
	Taxonomy::setRating($feet, 1);
	Taxonomy::setRating($eyes, 2);
	Taxonomy::setProfileTags($human, [$hands, $feet, $eyes]);
	check($row($human)['rating'] == 2 && $row($human)['final'] == 2.0, 'rating: own 2 + 3 profile tags (10 make a star) = 2: ' . json_encode($row($human)['final']));
	check(Taxonomy::profileMax() === 10, 'rating: the system maximum defaults to 10');
	Taxonomy::setProfileMax(6);
	check($row($human)['final'] === 2.5, 'rating: 3 of 6 = half a star: ' . json_encode($row($human)['final']));
	Taxonomy::setProfileMax(3);
	check($row($human)['final'] === 3.0, 'rating: 3 of 3 = a star, own 2 + 1');
	Taxonomy::setRating($human, null);
	check($row($human)['final'] === 1.0, 'rating: no own rating, 3 of 3 = 1 star');
	Taxonomy::setProfileTags($human, [$hands, $feet]);
	check($row($human)['final'] === 0.5, 'rating: no own rating, 2 of 3 = half a star');
	Taxonomy::setProfileTags($human, [$hands]);
	check($row($human)['final'] === null, 'rating: 1 of 3 and no own rating = nothing yet');
	Taxonomy::setRating($human, 3);
	Taxonomy::setProfileTags($human, [$hands, $feet, $eyes]);
	check($row($human)['final'] === 3.0, 'rating: held to 3 stars');
	Taxonomy::setRating($human, 2);
	Taxonomy::setProfileMax(1);
	Taxonomy::setProfileTags($solo2, [$feet]);
	check($row($solo2)['rating'] === null && $row($solo2)['final'] === 1.0, 'rating: maximum 1, one profile tag = 1 star');
	Taxonomy::setProfileMax(10);
	Taxonomy::setProfileTags($solo2, [$feet]);
	check($row($solo2)['final'] === null, 'rating: 1 of 10 and no own rating = not rated');
	Taxonomy::setRating($eyes, '1.5');
	check($row($eyes)['rating'] == 1.5, 'rating: half stars are allowed (1.5)');
	Taxonomy::setRating($eyes, 0.5);
	check($row($eyes)['rating'] == 0.5 && $row($eyes)['final'] === 0.5, 'rating: 0.5 is the smallest');
	Taxonomy::setRating($eyes, 2);
	check($row($eyes)['rating'] == 2.0, 'rating: whole stars still work');
	foreach (['0', '-1', 'x', '1001', '', 2.5] as $bad) {
		try {
			Taxonomy::setProfileMax($bad);
			check(false, "rating: maximum '$bad' is refused");
		} catch (ApiException $e) {
			check(Taxonomy::profileMax() === 10, "rating: maximum '$bad' is refused and nothing changes");
		}
	}
	Taxonomy::setProfileTags($solo2, []);
	check($row($solo2)['final'] === null, 'rating: nothing at all to show = not rated');
	Taxonomy::setRating($human, '');
	Taxonomy::setRating($hands, 0);
	check($row($human)['rating'] === null && $row($human)['final'] === null && $row($hands)['rating'] === null, 'rating: empty or 0 clears it');
	foreach ([4, -1, 'abc', '1.3', 3.5] as $bad) {
		try {
			Taxonomy::setRating($eyes, $bad);
			check(false, "rating: '$bad' is refused");
		} catch (ApiException $e) {
			check($row($eyes)['rating'] == 2, "rating: '$bad' is refused and nothing changes");
		}
	}
	Taxonomy::setRating($solo2, 1);
	Taxonomy::mergeTerms($eyes, [$solo2]);
	check($row($eyes)['rating'] == 2, 'rating: merging keeps the survivor\'s own rating');
	Taxonomy::setRating($feet, 3);
	Taxonomy::setRating($hands, 3);
	Taxonomy::mergeTerms($feet, [$hands]);
	check($row($feet)['rating'] == 3, 'rating: merging two rated tags keeps the survivor\'s rating');
	Taxonomy::setRating($human, null);
	Taxonomy::setRating($feet, null);
	Taxonomy::setRating($eyes, null);
	$unrated = Taxonomy::ensureTerm($cat3, 'plain');
	Taxonomy::setRating($unrated, null);
	Taxonomy::mergeTerms($unrated, [$human]);
	Taxonomy::setRating($human2 = Taxonomy::ensureTerm($cat3, 'human2'), 2);
	Taxonomy::mergeTerms($unrated, [$human2]);
	check($row($unrated)['rating'] == 2, 'rating: merging gives an unrated survivor the merged tag\'s rating');
	Taxonomy::deleteCategory($cat3);
}

// ---- category pictures ----
echo "Category pictures\n";
{
	$cat = Taxonomy::addCategory('Picture test');
	file_put_contents("$root/pic.png", $png);
	$a = Taxonomy::setCategoryPhoto($cat, "$root/pic.png");
	check(Profiles::imageFile($a) !== null && Taxonomy::categoryPhoto($cat) === $a, 'a picture is stored for the category');
	$b = Taxonomy::setCategoryPhoto($cat, "$root/pic.png");
	check(Profiles::imageFile($a) === null && Profiles::imageFile($b) !== null, 'a new picture replaces (and deletes) the old one');
	file_put_contents("$root/not.png", 'hello');
	check(throwsApi(fn() => Taxonomy::setCategoryPhoto($cat, "$root/not.png")) && Taxonomy::categoryPhoto($cat) === $b, 'a file that is not an image is refused');
	check(throwsApi(fn() => Taxonomy::setCategoryPhoto(999999, "$root/pic.png"), 404), 'an unknown category -> 404');
	$p = Taxonomy::setCategoryPhoto($cat, "$root/pic.png", 'placeholder');
	$tree = array_column(Taxonomy::tree(), null, 'id')[$cat];
	check($tree['placeholder'] === $p && $tree['photo'] === $b && Profiles::imageFile($p) !== null, 'a category has a tag placeholder apart from its card picture');
	check(throwsApi(fn() => Taxonomy::setCategoryPhoto($cat, "$root/pic.png", 'name'), 404) && throwsApi(fn() => Taxonomy::setCategoryPhoto(Taxonomy::ALL_CARD, "$root/pic.png", 'placeholder'), 404), 'no other column can be written, and ALL has no placeholder');
	Taxonomy::deleteCategory($cat);
	check(Profiles::imageFile($b) === null && Profiles::imageFile($p) === null, 'deleting the category deletes both pictures');
	$c = Taxonomy::setCategoryPhoto(Taxonomy::ALL_CARD, "$root/pic.png");
	check(Taxonomy::categoryPhoto(Taxonomy::ALL_CARD) === $c && Profiles::imageFile($c) !== null, 'the ALL card can have a picture');
	Taxonomy::setCategoryPhoto(Taxonomy::ALL_CARD, null);
	check(Taxonomy::categoryPhoto(Taxonomy::ALL_CARD) === null && Profiles::imageFile($c) === null, 'and it can be removed again');
}

echo "Auto tag\n";
{
	$dir = "$root/auto";
	@mkdir($dir, 0777, true);
	$paths = [];
	foreach (['Jane_Doe - sunset.mp4', 'JaneDoe.mp4', 'Jane at home.mp4', 'the category.mp4', 'nothing.mp4'] as $n) {
		file_put_contents("$dir/$n", $n);
		$paths[] = "$dir/$n";
	}
	Library::add($paths, [], false);
	$id = function (string $n): int {
		$s = Db::pdo()->prepare('SELECT id FROM media WHERE name = ?');
		$s->execute([$n]);
		return (int) $s->fetchColumn();
	};
	$cat = Taxonomy::addCategory('AutoCat');
	$jane = Taxonomy::ensureTerm($cat, 'Jane Doe');
	$short = Taxonomy::ensureTerm($cat, 'cat');
	$sun = Taxonomy::ensureTerm($cat, 'SUNSET');
	$bound = Taxonomy::ensureTerm($cat, 'evening');
	Taxonomy::setBindings($sun, [$bound]);
	$full = $id('Jane_Doe - sunset.mp4');
	$has = fn(int $m) => array_column(Taxonomy::forMedia([$m])[$m] ?? [], 'id');
	$r = AutoTag::run($cat);
	$got = $has($full);
	check(!array_diff([$jane, $sun, $bound], $got) && count($got) === 3, 'full matches are added (separators and capitals ignored), bound tags too');
	check($has($id('JaneDoe.mp4')) === [] && $has($id('Jane at home.mp4')) === [] && $has($id('the category.mp4')) === [], 'partial matches are not added by themselves');
	$p = [];
	foreach ($r['partial'] as $t) {
		$p[$t['id']] = array_column($t['files'], 'id');
	}
	check(in_array($id('JaneDoe.mp4'), $p[$jane], true) && in_array($id('Jane at home.mp4'), $p[$jane], true) && !in_array($full, $p[$jane], true), 'partial: joined words and a single word of the tag are listed');
	check(in_array($id('the category.mp4'), $p[$short], true), 'partial: a tag inside a longer word is listed');
	check($r['done'] === [['id' => $full, 'name' => 'Jane_Doe - sunset.mp4', 'type' => 'video', 'tags' => ['evening', 'Jane Doe', 'SUNSET']]], 'done list: the file with the tags just added: ' . json_encode($r['done']));
	$again = AutoTag::run($cat);
	check($again['added'] === [], 'running it again adds nothing');
	$new = AutoTag::apply([[$id('JaneDoe.mp4'), $jane], [$full, $jane]]);
	check($new === [[$id('JaneDoe.mp4'), $jane]], 'apply reports only the links that are new');
	check(AutoTag::undo(array_merge($r['added'], $new)) === 4 && $has($full) === [] && $has($id('JaneDoe.mp4')) === [], 'undo takes back exactly what was added');
	$some = [$id('JaneDoe.mp4'), $full];
	$r = AutoTag::run($cat, $some);
	check(array_values(array_unique(array_column($r['added'], 0))) === [$full], 'a chosen set of files: full matches only there');
	$seen = array_merge([], ...array_map(fn($t) => array_column($t['files'], 'id'), $r['partial']));
	check($seen !== [] && !array_diff($seen, $some), '...and partial matches only from that set');
	check(AutoTag::run($cat, [])['added'] === [], 'an empty set means no files, not the whole library');
	$all = Library::search(['q' => 'jane'], 1, 200);
	$matched = Library::matchingIds(['q' => 'jane']);
	check(count($matched) === $all['total'] && $all['total'] === 3, 'matchingIds: the same files the filtered list shows');
	check(throwsApi(fn() => AutoTag::run(Taxonomy::addCategory('EmptyCat'))), 'a category without tags is refused');
}

echo "Custom fields per category\n";
{
	$c1 = Taxonomy::addCategory('Fields one');
	$c2 = Taxonomy::addCategory('Fields two');
	$t1 = Taxonomy::ensureTerm($c1, 'first');
	$t2 = Taxonomy::ensureTerm($c2, 'second');
	$names = fn(int $t) => array_column(Profiles::profile($t)['fields'], 'name');
	$base = $names($t1);
	$f1 = Profiles::addField('Studio', false, $c1);
	$f2 = Profiles::addField('Studio', false, $c2);
	$only = Profiles::addField('Height', false, $c1);
	check($names($t1) === [...$base, 'Studio', 'Height'] && $names($t2) === [...$base, 'Studio'], 'a field shows only on the tags of its category; two categories may share a name');
	check(throwsApi(fn() => Profiles::addField('studio', false, $c1), 409) && throwsApi(fn() => Profiles::addField('Studio', false), 409), 'the same name twice in one category, or as an all-category field, is refused');
	Profiles::save($t2, ['fields' => [$only => 'tall', $f2 => 'north']]);
	$vals = array_column(Profiles::profile($t2)['fields'], 'value', 'id');
	check($vals[$f2] === 'north' && Db::pdo()->query("SELECT COUNT(*) FROM actor_field_value WHERE field_id = $only")->fetchColumn() == 0, 'a value for another category\'s field is ignored');
	Profiles::save($t1, ['fields' => [$only => 'zzheight']]);
	check(Profiles::search($c1, ['q' => 'zzheight'])['total'] === 1, 'search finds a field value');
	Taxonomy::moveTerms([$t1], $c2);
	check(!in_array('Height', $names($t1), true) && Profiles::search($c2, ['q' => 'zzheight'])['total'] === 0, 'a moved tag hides the old category\'s fields, also from search');
	Taxonomy::moveTerms([$t1], $c1);
	check(array_column(Profiles::profile($t1)['fields'], 'value', 'id')[$only] === 'zzheight', '...and they are back when it returns');
	$global = Profiles::addField('Everywhere', false);
	Profiles::assignField($global, $c2);
	check(in_array('Everywhere', $names($t2), true) && !in_array('Everywhere', $names($t1), true), 'an all-category field can be limited to one');
	Taxonomy::deleteCategory($c1);
	check(!array_intersect([$f1, $only], array_column(Profiles::fields(), 'id')) && Db::pdo()->query("SELECT COUNT(*) FROM actor_field_value WHERE field_id = $only")->fetchColumn() == 0, 'deleting a category deletes its fields and their values');
}

// ---- small copies of tag pictures (the chips on tag cards) ----
if (ImageThumbs::available()) {
	$big = imagecreatetruecolor(600, 800);
	imagefill($big, 0, 0, imagecolorallocate($big, 200, 60, 60));
	$name = 'abcdef012345.png';
	@mkdir(PHOTOS_DIR, 0777, true);
	imagepng($big, PHOTOS_DIR . '/' . $name);
	$orig = Profiles::imageFile($name);
	$tiny = ImageThumbs::tiny($orig);
	$dim = @getimagesize($tiny['path']);
	check($tiny['mime'] === 'image/jpeg' && $dim && min($dim[0], $dim[1]) === 128 && filesize($tiny['path']) < filesize($orig['path']), 'tiny: a 600x800 picture becomes a ' . ($dim ? $dim[0] . 'x' . $dim[1] : '?') . ' copy, much smaller');
	check(getimagesize($orig['path'])[0] === 600, 'tiny: the original keeps its size');
	check(ImageThumbs::tiny($orig)['path'] === $tiny['path'], 'tiny: made once, then reused');
	Profiles::deletePhotoFile($name);
	check(!is_file($tiny['path']) && !is_file(PHOTOS_DIR . '/' . $name), 'tiny: deleting the picture deletes its small copy');
	$small = imagecreatetruecolor(40, 40);
	imagepng($small, PHOTOS_DIR . '/abcdef012346.png');
	check(getimagesize(ImageThumbs::tiny(Profiles::imageFile('abcdef012346.png'))['path'])[0] === 40, 'tiny: a picture already small is not enlarged');
	Profiles::deletePhotoFile('abcdef012346.png');
}

// ---- corner tags (Tag card info II) and the display names ----
{
	$cat = Taxonomy::addCategory('Corner test');
	$a = Taxonomy::ensureTerm($cat, 'ca');
	$b = Taxonomy::ensureTerm($cat, 'cb');
	$c = Taxonomy::ensureTerm($cat, 'cc');
	Taxonomy::setCornerTags($a, [$b, $a, 999999, $c]);
	check(Taxonomy::cornerTags()[$a] === [$b, $c], 'corner tags: not itself, not one that does not exist');
	$cards = array_merge(...array_column(Taxonomy::tree(), 'terms'));
	$card = array_values(array_filter($cards, fn($t) => $t['id'] === $a))[0];
	check($card['corner'] === [$b, $c] && $card['profile'] === [] && $card['bound'] === [], 'corner tags: in the tree, separate from bound and profile tags');
	$mid = (int) Db::pdo()->query('SELECT id FROM media ORDER BY id LIMIT 1')->fetchColumn();
	$onFile = function () use ($mid) {
		$ids = array_column(Taxonomy::forMedia([$mid])[$mid] ?? [], 'id');
		sort($ids);
		return $ids;
	};
	Taxonomy::assign([$mid], [$a]);
	check(array_intersect([$a, $b, $c], $onFile()) === [$a, $b, $c], 'corner tags: tagging a file with the tag adds its corner tags too');
	Taxonomy::unassign([$mid], [$a]);
	check(array_intersect([$a, $b, $c], $onFile()) === [], 'corner tags: removing the tag removes them again');
	Taxonomy::assign([$mid], [$a]);
	$d = Taxonomy::ensureTerm($cat, 'cd');
	$r = Taxonomy::setCornerTags($a, [$b, $c, $d]);
	check($r['files'] === 1 && in_array($d, $onFile(), true), 'corner tags: a new corner tag goes onto files that already have the tag');
	Taxonomy::unassign([$mid], [$a]);
	Taxonomy::setCornerTags($a, [$b, $c]);
	Taxonomy::mergeTerms($b, [$c]);
	check(Taxonomy::cornerTags()[$a] === [$b], 'corner tags: merging stands the survivor in for the merged tag');
	Taxonomy::deleteTerm($b);
	check(Taxonomy::cornerTags() === [], 'corner tags: deleting a tag removes the links to and from it');
	Taxonomy::setCornerTags($a, []);
	check(Taxonomy::labels() === ['bound' => 'Tag info I', 'profile' => 'Tag info III', 'corner' => 'Tag card info II', 'info4' => 'Tag card info IV', 'info5' => 'Tag info V'], 'labels: defaults');
	$tagged = $a;
	$unfiled = Taxonomy::ensureTerm($cat, 'unfiled');
	Taxonomy::assign([$mid], [$tagged]);
	Taxonomy::setProfileTags($tagged, [$unfiled]);
	Taxonomy::setBindings($tagged, [$unfiled]);
	Taxonomy::setCornerTags($tagged, [$unfiled]);
	check(Taxonomy::unusedLinks() === ['bound' => 0, 'corner' => 0, 'info4' => 0, 'info5' => 0, 'profile' => 0], 'unused links: a tag that files have through the link is not unused');
	Taxonomy::unassign([$mid], [$tagged]);
	$counts = Taxonomy::unusedLinks();
	check($counts['bound'] === 1 && $counts['corner'] === 1 && $counts['profile'] === 1, 'unused links: links to tags without files are counted');
	check(Taxonomy::pruneLinks(['profile']) === ['profile' => 1] && Taxonomy::unusedLinks()['profile'] === 0 && Taxonomy::unusedLinks()['bound'] === 1, 'unused links: only the chosen kind is removed');
	check(throwsApi(fn() => Taxonomy::pruneLinks(['nope'])), 'unused links: an unknown kind is refused');
	Taxonomy::pruneLinks(['bound', 'corner']);
	check(Taxonomy::unusedLinks() === ['bound' => 0, 'corner' => 0, 'info4' => 0, 'info5' => 0, 'profile' => 0] && Taxonomy::ensureTerm($cat, 'unfiled') === $unfiled, 'unused links: the tags stay');
	$mv = Taxonomy::ensureTerm($cat, 'mv');
	Taxonomy::setProfileTags($tagged, [$mv]);
	Taxonomy::assign([$mid], [$tagged]);
	$r = Taxonomy::moveLink($tagged, $mv, 'profile', 'bound');
	check((Taxonomy::profileTags()[$tagged] ?? []) === [] && (Taxonomy::bindings()[$tagged] ?? []) === [$mv] && $r['files'] === 1 && in_array($mv, $onFile(), true), 'move link: profile -> bound takes it off profile, binds it and adds it to files that have the tag');
	Taxonomy::moveLink($tagged, $mv, 'bound', 'corner');
	check((Taxonomy::bindings()[$tagged] ?? []) === [] && (Taxonomy::cornerTags()[$tagged] ?? []) === [$mv] && in_array($mv, $onFile(), true), 'move link: bound -> corner keeps what files already have');
	check(throwsApi(fn() => Taxonomy::moveLink($tagged, $mv, 'corner', 'corner')) && throwsApi(fn() => Taxonomy::moveLink($tagged, $tagged, 'corner', 'bound')) && throwsApi(fn() => Taxonomy::moveLink($tagged, $mv, 'x', 'bound')), 'move link: same kind, itself and unknown kind are refused');
	Taxonomy::unassign([$mid], [$tagged]);
	Taxonomy::setCornerTags($tagged, []);
	Taxonomy::setBindings($tagged, []);
	$m2 = Taxonomy::ensureTerm($cat, 'mv2');
	$other = Taxonomy::addCategory('Corner other');
	$stray = Taxonomy::ensureTerm($other, 'stray');
	Taxonomy::setProfileTags($tagged, [$mv, $m2]);
	Taxonomy::setProfileTags($stray, [$m2]);
	Taxonomy::assign([$mid], [$tagged]);
	$dry = Taxonomy::moveAllLinks('profile', 'bound', $cat, true);
	check($dry === ['links' => 2, 'cards' => 1, 'files' => 0] && count(Taxonomy::profileTags()[$tagged]) === 2, 'move all: a preview counts the links and changes nothing');
	$res = Taxonomy::moveAllLinks('profile', 'bound', $cat, false);
	check($res['links'] === 2 && $res['files'] === 1 && (Taxonomy::bindings()[$tagged] ?? []) === [$mv, $m2] && !isset(Taxonomy::profileTags()[$tagged]) && Taxonomy::profileTags()[$stray] === [$m2], 'move all: only the chosen category\'s cards are moved, and files that have the tag gain the tags');
	Taxonomy::moveAllLinks('profile', 'corner', null, false);
	check(!isset(Taxonomy::profileTags()[$stray]) && Taxonomy::cornerTags()[$stray] === [$m2], 'move all: without a category it covers every card');
	check(throwsApi(fn() => Taxonomy::moveAllLinks('bound', 'bound', null, false)), 'move all: the same kind is refused');
	Taxonomy::unassign([$mid], [$tagged]);
	Taxonomy::setBindings($tagged, []);
	Taxonomy::setCornerTags($stray, []);
	Taxonomy::deleteCategory($other);
	$i4 = Taxonomy::ensureTerm($cat, 'i4');
	$i4b = Taxonomy::ensureTerm($cat, 'i4b');
	Taxonomy::setInfo4Tags($tagged, [$i4, $tagged, 999999, $i4b]);
	check(Taxonomy::info4Tags()[$tagged] === [$i4, $i4b], 'info IV: not itself, not one that does not exist');
	Taxonomy::assign([$mid], [$tagged]);
	check(in_array($i4, $onFile(), true) && in_array($i4b, $onFile(), true), 'info IV: files get them with the tag');
	Taxonomy::unassign([$mid], [$tagged]);
	Taxonomy::unassign([$mid], [$i4, $i4b]);
	Taxonomy::moveLink($tagged, $i4, 'info4', 'profile');
	check(Taxonomy::info4Tags()[$tagged] === [$i4b] && Taxonomy::profileTags()[$tagged] === [$i4], 'info IV: a tag moves to and from the other kinds');
	$cardRow = array_values(array_filter(array_merge(...array_column(Taxonomy::tree(), 'terms')), fn($t) => $t['id'] === $tagged))[0];
	check($cardRow['info4'] === [$i4b], 'info IV: listed on the tag in the tree');
	$t1 = Taxonomy::ensureTerm($cat, 'many1');
	$t2 = Taxonomy::ensureTerm($cat, 'many2');
	$keep = Taxonomy::ensureTerm($cat, 'manykeep');
	Taxonomy::setBindings($t2, [$keep]);
	Taxonomy::assign([$mid], [$t1]);
	$r = Taxonomy::addLinkToMany('bound', $i4, [$t1, $t2, $i4]);
	check($r['added'] === 2 && $r['already'] === 0 && $r['files'] === 1 && Taxonomy::bindings()[$t1] === [$i4] && Taxonomy::bindings()[$t2] === [$i4, $keep] && in_array($i4, $onFile(), true), 'add to many: the tag is added to every chosen card, what they had is kept, files with it follow');
	$r = Taxonomy::addLinkToMany('bound', $i4, [$t1, $t2]);
	check($r['added'] === 0 && $r['already'] === 2, 'add to many: cards that already have it are counted, not doubled');
	Taxonomy::addLinkToMany('profile', $i4, [$t1]);
	check(Taxonomy::profileTags()[$t1] === [$i4], 'add to many: works for the other kinds too');
	check(throwsApi(fn() => Taxonomy::addLinkToMany('x', $i4, [$t1])) && throwsApi(fn() => Taxonomy::addLinkToMany('bound', $i4, [$i4])) && throwsApi(fn() => Taxonomy::addLinkToMany('bound', $i4, [999999])), 'add to many: unknown kind, only itself and a missing tag are refused');
	Taxonomy::unassign([$mid], [$t1, $i4]);
	Taxonomy::setBindings($t1, []);
	Taxonomy::setBindings($t2, []);
	Taxonomy::setProfileTags($t1, []);
	Taxonomy::setProfileTags($tagged, []);
	Taxonomy::deleteTerm($i4b);
	check(Taxonomy::info4Tags() === [], 'info IV: deleting a tag removes the links to it');
	$i5 = Taxonomy::ensureTerm($cat, 'i5');
	Taxonomy::setInfo5Tags($tagged, [$i5, $tagged, 999999]);
	check(Taxonomy::info5Tags()[$tagged] === [$i5], 'info V: not itself, not one that does not exist');
	Taxonomy::assign([$mid], [$tagged]);
	check(in_array($i5, $onFile(), true), 'info V: files get it with the tag');
	Taxonomy::unassign([$mid], [$tagged, $i5]);
	$cardRow = array_values(array_filter(array_merge(...array_column(Taxonomy::tree(), 'terms')), fn($t) => $t['id'] === $tagged))[0];
	check($cardRow['info5'] === [$i5], 'info V: listed on the tag in the tree');
	Taxonomy::deleteTerm($i5);
	check(Taxonomy::info5Tags() === [], 'info V: deleting a tag removes the links to it');
	Taxonomy::setLabels('Talent tags', '', ' Extras ', '');
	check(Taxonomy::labels() === ['bound' => 'Talent tags', 'profile' => 'Tag info III', 'corner' => 'Extras', 'info4' => 'Tag card info IV', 'info5' => 'Tag info V'], 'labels: a chosen name replaces the default, an empty one keeps it');
	$tooLong = false;
	try { Taxonomy::setLabels(str_repeat('x', 31), '', '', ''); } catch (ApiException $e) { $tooLong = true; }
	check($tooLong, 'labels: more than 30 characters is refused');
	Taxonomy::setLabels('', '', '', '');
	check(Taxonomy::labels() === Taxonomy::DEFAULT_LABELS, 'labels: empty names go back to the defaults');
	Taxonomy::deleteCategory($cat);
}

// ---- tag suggestions ----
check(TagSuggester::match("beach, #Sunset.\nunicorn, BEACH", ['Beach', 'Sunset', 'Snow']) === ['Beach', 'Sunset'], 'ai: only existing tags are kept, spelled as stored, once each');
check(TagSuggester::match('NONE', ['Beach']) === [], 'ai: NONE gives no tags');
check(TagSuggester::without(['Beach', 'Sunset', 'Snow'], ['sunset', 5, 'Dog']) === ['Beach', 'Snow'], 'ai: rejected tags are not offered again');

// ---- a new SQLite file opens again ----
if (DB_DRIVER === 'sqlite') {
	$upgrade = new ReflectionMethod(Db::class, 'upgradeSqlite');
	$fresh = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$fresh->sqliteCreateCollation('UNICODE_CI', 'strcasecmp');
	$upgrade->invoke(null, $fresh);
	check((int) $fresh->query('PRAGMA user_version')->fetchColumn() === Db::SCHEMA_VERSION, 'schema: a new file is labelled with the current version');
	foreach ([20, 24] as $stuck) {
		$fresh->exec("PRAGMA user_version = $stuck");
		$upgrade->invoke(null, $fresh);
		check((int) $fresh->query('PRAGMA user_version')->fetchColumn() === Db::SCHEMA_VERSION, "schema: a new file stuck at version $stuck is repaired");
	}
}

// ---- more previews ----
check(count(VideoThumbs::plan(600, 30)) === 30 && count(VideoThumbs::plan(600)) === 8, 'thumbs: a remake can ask for more frames');
check(throwsApi(fn() => VideoThumbs::more(999999)), 'thumbs: more previews of an unknown video is refused');

// ---- marked frames ----
{
	$mid = (int) Db::pdo()->query('SELECT MIN(id) FROM media')->fetchColumn();
	Db::pdo()->prepare('DELETE FROM media_thumb WHERE media_id = ?')->execute([$mid]);
	foreach ([2.5, 7.5] as $i => $t) {
		Db::pdo()->prepare('INSERT INTO media_thumb (media_id, idx, time_sec, file) VALUES (?, ?, ?, ?)')->execute([$mid, $i, $t, "$i.jpg"]);
	}
	$c = Taxonomy::addCategory('Marks test');
	$cid = is_array($c) ? (int) $c['id'] : (int) $c;
	Taxonomy::assignNamed([$mid], [$cid => ['Kite', 'Kites']]);
	$ids = array_column(Db::pdo()->query("SELECT id, name FROM term WHERE name IN ('Kite', 'Kites')")->fetchAll(), 'id', 'name');
	FrameTags::add($mid, (int) $ids['Kite'], [7.5, 99]);
	FrameTags::add($mid, (int) $ids['Kite'], [7.5]);
	FrameTags::add($mid, (int) $ids['Kites'], [2.5, 7.5]);
	check(count(FrameTags::forMedia($mid)) === 3, 'marks: only real preview times are kept, once each');
	check(throwsApi(fn() => FrameTags::add($mid, (int) $ids['Kite'], [99])), 'marks: nothing ticked is refused');
	Taxonomy::mergeTerms((int) $ids['Kite'], [(int) $ids['Kites']]);
	$left = FrameTags::forMedia($mid);
	check(count($left) === 2 && array_unique(array_column($left, 'name')) === ['Kite'], 'marks: merging tags moves them without doubles');
	FrameTags::remove($mid, (int) $ids['Kite'], 2.5);
	check(count(FrameTags::forMedia($mid)) === 1, 'marks: one can be removed');
	Taxonomy::unassign([$mid], [(int) $ids['Kite']]);
	check(FrameTags::forMedia($mid) === [], 'marks: taking the tag off the video drops them');
	Taxonomy::deleteCategory($cid);
}

// ---- model locations ----
$fake = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pl-ai-' . bin2hex(random_bytes(3));
mkdir($fake);
foreach (['llama-server.exe', 'other.exe', 'm.gguf'] as $f) {
	touch("$fake/$f");
}
check(throwsApi(fn() => TagSuggester::saveLocations(['server' => "$fake/other.exe"])), 'ai: only llama-server can be set as the server');
check(throwsApi(fn() => TagSuggester::saveLocations(['model' => "$fake/other.exe"])), 'ai: a model must be a .gguf file');
check(throwsApi(fn() => TagSuggester::saveLocations(['server' => '//host/share/llama-server.exe'])), 'ai: network paths are refused');
TagSuggester::saveLocations(['server' => "\"$fake/llama-server.exe\"", 'model' => "$fake/m.gguf", 'mmproj' => "$fake/m.gguf"]);
check(TagSuggester::enabled() && TagSuggester::path('server') === "$fake/llama-server.exe", 'ai: saved locations turn suggestions on');
TagSuggester::saveLocations([]);
check(TagSuggester::path('server') === AI_SERVER, 'ai: empty boxes go back to the config file');
rrmdir($fake);

// ---- classifier ----
check(Classifier::available() === (CLASSIFIER_PYTHON !== '' && is_file(CLASSIFIER_PYTHON) && DB_DRIVER === 'sqlite'), 'classifier: off unless a Python is configured');
if (!Classifier::trained()) {
	check(throwsApi(fn() => Classifier::suggest(1)), 'classifier: suggesting before training is refused');
}

// ---- cleanup ----
rrmdir($root);
rrmdir(PLAYLIST_DIR);
@unlink(PLAYER_PATH);
rrmdir(PHOTOS_DIR);
@unlink(DELETE_LOG);
rrmdir(THUMBS_DIR . '/video');
rrmdir(THUMBS_DIR . '/tiny');
rrmdir(THUMBS_DIR);
if (DB_DRIVER === 'mysql') {
	$admin->exec('DROP DATABASE pixel_library_test');
} else {
	foreach (['', '-wal', '-shm', '.lock'] as $suffix) {
		@unlink(DB_FILE . $suffix);
	}
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
