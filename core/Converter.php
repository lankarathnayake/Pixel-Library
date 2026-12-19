<?php

/**
 * "Make a playable copy": converts videos the browser cannot play into an MP4 (H.264 + AAC), one file after the other,
 * in a background worker (bin/convert-worker.php). The original is never touched; the finished copy waits until the user
 * decides what to do with it: use it in the library (same entry, tags and previews kept, new fingerprint), add it as a
 * separate file, or discard it.
 */
class Converter {

	public const QUALITIES = ['fast', 'best'];

	// ---------------------------------------------------------------- queue (called by the web request)

	/**
	 * @param int[] $mediaIds
	 * @param string $destDir '' = next to each original
	 * @return array{queued:int, skipped:array<int, array{name:string, reason:string}>}
	 */
	public static function enqueue(array $mediaIds, string $quality, string $destDir, bool $autoUse = false): array {
		if (!Ffmpeg::available()) {
			throw new ApiException('Converting needs ffmpeg, which was not found.', 503);
		}
		if (!in_array($quality, self::QUALITIES, true)) {
			$quality = 'fast';
		}
		$destDir = trim($destDir);
		if ($destDir !== '') {
			$real = Paths::resolve($destDir);
			if ($real === null || !is_dir($real)) {
				if (@mkdir($destDir, 0777, true) || is_dir($destDir)) {
					$real = Paths::resolve($destDir);
				}
			}
			if ($real === null || !is_dir($real) || !is_writable($real)) {
				throw new ApiException('That folder does not exist or cannot be written to.');
			}
			$destDir = $real;
		}
		$pdo = Db::pdo();
		$ids = array_values(array_unique(array_filter(array_map('intval', $mediaIds), fn($i) => $i > 0)));
		$skipped = [];
		$queued = 0;
		$busy = $pdo->prepare("SELECT 1 FROM convert_job WHERE media_id = ? AND (status IN ('queued', 'running') OR (status = 'done' AND resolution IS NULL))");
		$ins = $pdo->prepare('INSERT INTO convert_job (media_id, quality, dest_dir, original_name, original_path, original_size, auto_use) VALUES (?, ?, ?, ?, ?, ?, ?)');
		foreach ($ids as $id) {
			$row = Library::find($id);
			if ($row === null) {
				continue;
			}
			$busy->execute([$id]);
			if ($row['type'] !== 'video') {
				$skipped[] = ['name' => $row['name'], 'reason' => 'Not a video.'];
			} elseif ($row['is_missing'] || !is_file($row['path'])) {
				$skipped[] = ['name' => $row['name'], 'reason' => 'The file is missing.'];
			} elseif ($busy->fetchColumn() !== false) {
				$skipped[] = ['name' => $row['name'], 'reason' => 'Already queued, or its copy is waiting for you.'];
			} else {
				$ins->execute([$id, $quality, $destDir, $row['name'], $row['path'], (int) $row['size'], $autoUse ? 1 : 0]);
				$queued++;
			}
		}
		if ($queued) {
			self::startWorker();
		}
		return ['queued' => $queued, 'skipped' => $skipped];
	}

	/** Starts the worker in its own process (it keeps running after this request). A second one exits at once: only one can hold the lock. */
	private static function startWorker(): void {
		$php = PHP_BINARY;
		$script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'convert-worker.php';
		$args = [];
		$ini = php_ini_loaded_file();
		if ($ini) {
			$args[] = '-c';
			$args[] = $ini;
		}
		if (ini_get('extension_dir')) {
			$args[] = '-d';
			$args[] = 'extension_dir=' . ini_get('extension_dir');
		}
		$args[] = $script;
		$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		if (DIRECTORY_SEPARATOR === '\\') {
			$q = fn($v) => "'" . str_replace("'", "''", $v) . "'";
			$list = implode(',', array_map(fn($a) => $q('"' . $a . '"'), $args));
			$cmd = ['powershell', '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden', '-Command', 'Start-Process -WindowStyle Hidden -FilePath ' . $q($php) . ' -ArgumentList ' . $list];
		} else {
			$cmd = ['sh', '-c', 'nohup ' . escapeshellarg($php) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' >/dev/null 2>&1 &'];
		}
		$proc = @proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes);
		if (!is_resource($proc)) {
			throw new ApiException('The converter could not be started.', 500);
		}
		proc_close($proc);
	}

	// ---------------------------------------------------------------- list and decide

	/** @return array{jobs: array<int, array<string, mixed>>, active:int} newest first */
	public static function jobs(): array {
		self::purgeFacts();
		$rows = Db::pdo()->query(
			"SELECT * FROM convert_job ORDER BY id DESC LIMIT 300"
		)->fetchAll();
		$active = 0;
		$jobs = array_map(function ($r) use (&$active) {
			if (in_array($r['status'], ['queued', 'running'], true)) {
				$active++;
			}
			return [
				'id' => (int) $r['id'], 'media_id' => (int) $r['media_id'], 'name' => $r['original_name'], 'status' => $r['status'],
				'quality' => $r['quality'], 'how' => $r['how'], 'progress' => (float) $r['progress'], 'error' => $r['error'],
				'original_size' => (int) $r['original_size'], 'out_size' => $r['out_size'] === null ? null : (int) $r['out_size'],
				'dest_path' => $r['dest_path'], 'resolution' => $r['resolution'], 'original_path' => $r['original_path'],
				'file_exists' => $r['dest_path'] !== null && is_file($r['dest_path']), 'auto_use' => (bool) $r['auto_use'],
			];
		}, $rows);
		return ['jobs' => $jobs, 'active' => $active, 'problems' => self::problems()];
	}

	/** The path of a finished copy that is still on disk, or null. Only paths the converter wrote are ever returned. */
	public static function copyPath(int $id): ?string {
		$st = Db::pdo()->prepare("SELECT dest_path FROM convert_job WHERE id = ? AND status = 'done' AND (resolution IS NULL OR resolution = 'used')");
		$st->execute([$id]);
		$path = $st->fetchColumn();
		return is_string($path) && $path !== '' && is_file($path) ? $path : null;
	}

	/** Facts about the original and the finished copy, side by side (null for a file that is gone). @return array{original:?array, copy:?array} */
	public static function compare(int $id): array {
		self::purgeFacts();
		$st = Db::pdo()->prepare("SELECT original_path, dest_path, original_facts FROM convert_job WHERE id = ? AND status = 'done'");
		$st->execute([$id]);
		$job = $st->fetch();
		if (!$job) {
			throw new ApiException('Not found.', 404);
		}
		$original = self::facts((string) $job['original_path']);
		$saved = false;
		if ($original === null && $job['original_facts'] !== null) {
			$original = json_decode((string) $job['original_facts'], true) ?: null;
			$saved = $original !== null;
		}
		return ['original' => $original, 'original_saved' => $saved, 'copy' => self::facts((string) $job['dest_path'])];
	}

	/** Drops the saved details of originals once their day is over. */
	public static function purgeFacts(): void {
		self::write("UPDATE convert_job SET original_facts = NULL, original_facts_until = NULL WHERE original_facts_until IS NOT NULL AND original_facts_until < ?", [date('Y-m-d H:i:s')], true);
	}

	private static function facts(string $path): ?array {
		if ($path === '' || !is_file($path)) {
			return null;
		}
		$json = Ffmpeg::run([FFPROBE_PATH, '-v', 'error', '-show_entries', 'stream=codec_type,codec_name,width,height,r_frame_rate:format=format_name,duration,bit_rate', '-of', 'json', $path], 60);
		$data = $json === null ? null : json_decode($json, true);
		if (!is_array($data)) {
			return ['size' => (int) filesize($path), 'ext' => strtolower(pathinfo($path, PATHINFO_EXTENSION))];
		}
		$video = $audio = null;
		foreach ($data['streams'] ?? [] as $s) {
			if (($s['codec_type'] ?? '') === 'video' && $video === null) {
				$video = $s;
			} elseif (($s['codec_type'] ?? '') === 'audio' && $audio === null) {
				$audio = $s;
			}
		}
		$fps = null;
		if (preg_match('~^(\d+)/(\d+)$~', (string) ($video['r_frame_rate'] ?? ''), $m) && (int) $m[2] > 0) {
			$fps = round((int) $m[1] / (int) $m[2], 2);
		}
		return [
			'size' => (int) filesize($path), 'ext' => strtolower(pathinfo($path, PATHINFO_EXTENSION)), 'container' => $data['format']['format_name'] ?? null,
			'video' => $video['codec_name'] ?? null, 'audio' => $audio['codec_name'] ?? null,
			'width' => (int) ($video['width'] ?? 0), 'height' => (int) ($video['height'] ?? 0), 'fps' => $fps,
			'duration' => isset($data['format']['duration']) ? (float) $data['format']['duration'] : null,
			'bitrate' => isset($data['format']['bit_rate']) ? (int) $data['format']['bit_rate'] : null,
		];
	}

	public static function cancel(int $id): void {
		$pdo = Db::pdo();
		$pdo->prepare("UPDATE convert_job SET status = 'cancelled', finished_at = ? WHERE id = ? AND status IN ('queued', 'running')")->execute([date('Y-m-d H:i:s'), $id]);
	}

	/** Takes finished, failed and cancelled jobs off the list, and copies that are no longer on the disk. Copies still waiting for a decision stay. Returns how many. */
	public static function clear(): int {
		$pdo = Db::pdo();
		$st = $pdo->prepare("DELETE FROM convert_job WHERE (status IN ('failed', 'cancelled') AND dest_path IS NULL) OR (status = 'done' AND resolution IS NOT NULL)");
		$st->execute();
		$n = $st->rowCount();
		$del = $pdo->prepare('DELETE FROM convert_job WHERE id = ?');
		foreach ($pdo->query("SELECT id, dest_path FROM convert_job WHERE status IN ('failed', 'cancelled') AND dest_path IS NOT NULL")->fetchAll() as $r) {
			if (!is_file($r['dest_path'])) { // nothing is left behind any more
				$del->execute([$r['id']]);
				$n++;
			}
		}
		foreach ($pdo->query("SELECT id, dest_path FROM convert_job WHERE status = 'done' AND resolution IS NULL")->fetchAll() as $r) {
			if ($r['dest_path'] === null || !is_file($r['dest_path'])) {
				$del->execute([$r['id']]);
				$n++;
			}
		}
		return $n;
	}

	/** Moves a file that a failed conversion left behind to the Recycle Bin and takes the entry off the list. */
	public static function removeLeftover(int $id): void {
		$st = Db::pdo()->prepare("SELECT dest_path FROM convert_job WHERE id = ? AND status IN ('failed', 'cancelled')");
		$st->execute([$id]);
		$path = $st->fetchColumn();
		if (!is_string($path) || $path === '') {
			throw new ApiException('Nothing was left behind.');
		}
		if (is_file($path) && !(Recycle::send([$path])[$path] ?? false)) {
			throw new ApiException('The file could not be moved to the Recycle Bin (is it in use?).');
		}
		Db::pdo()->prepare('DELETE FROM convert_job WHERE id = ?')->execute([$id]);
	}

	// ---------------------------------------------------------------- things the converter could not record in the database

	private static function problemLog(): string {
		return dirname(DB_FILE) . '/convert-problems.log';
	}

	/** Notes a problem the database could not take (for example when it stayed locked), so it still reaches the user. */
	private static function problem(string $message): void {
		@file_put_contents(self::problemLog(), date('Y-m-d H:i:s') . "\t" . str_replace(["\r", "\n"], ' ', $message) . "\n", FILE_APPEND | LOCK_EX);
	}

	/** @return string[] the latest problems, newest last */
	public static function problems(): array {
		$lines = @file(self::problemLog(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
		return array_slice(array_map(fn($l) => str_replace("\t", '  ', $l), $lines), -20);
	}

	public static function clearProblems(): void {
		@unlink(self::problemLog());
	}

	/** Runs a write, trying again when the database is busy (another part of the app is writing). Quiet: a write that never works returns false instead of throwing. */
	private static function write(string $sql, array $params, bool $quiet = false): bool {
		$last = null;
		for ($try = 0; $try < 6; $try++) {
			try {
				Db::pdo()->prepare($sql)->execute($params);
				return true;
			} catch (PDOException $e) {
				$last = $e;
				if (stripos($e->getMessage(), 'locked') === false && stripos($e->getMessage(), 'busy') === false) {
					break;
				}
				sleep(2 + $try);
			}
		}
		if ($quiet) {
			return false;
		}
		throw $last;
	}

	/** Removes one entry from the list (not one that is running). The files are never touched. */
	public static function dismiss(int $id): void {
		Db::pdo()->prepare("DELETE FROM convert_job WHERE id = ? AND status <> 'running'")->execute([$id]);
	}

	/**
	 * What to do with a finished copy. use: the library entry points to the new file (tags, favourite, playlists and previews stay,
	 * a new fingerprint is made), optionally deleting the original. add: the new file is added as a separate library entry.
	 * discard: the new file is deleted.
	 */
	public static function resolve(int $id, string $action, bool $deleteOriginal): array {
		$pdo = Db::pdo();
		$st = $pdo->prepare('SELECT * FROM convert_job WHERE id = ?');
		$st->execute([$id]);
		$job = $st->fetch();
		if (!$job || $job['status'] !== 'done' || $job['resolution'] !== null) {
			throw new ApiException('That copy is not waiting for a decision.');
		}
		$new = (string) $job['dest_path'];
		$mark = fn(string $what) => $pdo->prepare('UPDATE convert_job SET resolution = ? WHERE id = ?')->execute([$what, $id]);

		if ($action === 'discard') {
			if (is_file($new) && !(Recycle::send([$new])[$new] ?? false)) {
				throw new ApiException('The copy could not be moved to the Recycle Bin (is it open in a player?).');
			}
			$mark('discarded');
			return ['deleted_original' => false];
		}
		if (!is_file($new)) {
			throw new ApiException('The copy is no longer there.');
		}
		if ($action === 'add') {
			$r = Library::add([$new], [], false);
			$mark('added');
			return ['added' => $r['added'] ?? 0, 'deleted_original' => false];
		}
		if ($action !== 'use') {
			throw new ApiException('Unknown choice.');
		}

		$media = Library::find((int) $job['media_id']);
		if ($media === null) {
			throw new ApiException('The original is no longer in the library.');
		}
		$real = Paths::resolve($new);
		if ($real === null) {
			throw new ApiException('The copy could not be read.');
		}
		$taken = $pdo->prepare('SELECT id FROM media WHERE path_hash = ? AND id <> ?');
		$taken->execute([Paths::hash($real), $media['id']]);
		if ($taken->fetchColumn() !== false) {
			throw new ApiException('The copy is already in the library as another file. Remove that entry first, or choose "Add as a separate file".');
		}
		$kind = MediaTypes::forExisting($real, 'video');
		if ($kind === null) {
			throw new ApiException('The copy is not a known media format.');
		}
		$oldPath = $media['path'];
		$size = (int) filesize($real);
		$probe = Ffmpeg::probe($real);
		$hash = Duplicates::hashFile($real, $size);
		$pdo->prepare('UPDATE media SET path = ?, path_hash = ?, name = ?, ext = ?, size = ?, file_mtime = ?, duration = ?, is_missing = 0, content_hash = ? WHERE id = ?')
			->execute([$real, Paths::hash($real), basename($real), strtolower(pathinfo($real, PATHINFO_EXTENSION)), $size, date('Y-m-d H:i:s', (int) filemtime($real)),
				$probe['duration'] ?? $media['duration'], $hash, $media['id']]);
		$mark('used');

		$deleted = false;
		if ($deleteOriginal && Paths::hash((string) Paths::resolve($oldPath)) !== Paths::hash($real)) {
			$oldReal = Paths::resolve($oldPath);
			if ($oldReal !== null && is_file($oldReal) && MediaTypes::forExisting($oldReal) !== null && Paths::allowed($oldReal)) {
				$oldSize = (int) @filesize($oldReal);
				$facts = self::facts($oldReal);
				$deleted = Recycle::send([$oldReal])[$oldReal] ?? false;
				if ($deleted) {
					if ($facts !== null) {
						self::write('UPDATE convert_job SET original_facts = ?, original_facts_until = ? WHERE id = ?', [json_encode($facts), date('Y-m-d H:i:s', time() + 86400), $id], true);
					}
					@file_put_contents(DELETE_LOG, date('Y-m-d H:i:s') . "\t#" . $media['id'] . "\t" . $oldSize . "\t" . $oldReal . "\n", FILE_APPEND | LOCK_EX);
				}
			}
		}
		return ['deleted_original' => $deleted];
	}

	// ---------------------------------------------------------------- the worker (CLI)

	/** Runs every queued job, one after the other, then returns. Only one worker can run: a second one finds the lock taken and leaves. */
	public static function work(): void {
		@set_time_limit(0);
		$dir = dirname(DB_FILE);
		$lock = @fopen($dir . '/convert.lock', 'c');
		if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
			return;
		}
		self::write("UPDATE convert_job SET status = 'failed', error = 'Interrupted (the app was closed).' WHERE status = 'running'", [], true); // holding the lock: nobody else is running one
		self::purgeFacts();
		while (true) {
			try {
				$job = Db::pdo()->query("SELECT * FROM convert_job WHERE status = 'queued' ORDER BY id LIMIT 1")->fetch();
			} catch (Throwable $e) { // a busy database: look again in a moment
				sleep(5);
				continue;
			}
			if (!$job) {
				break;
			}
			self::$leftover = null;
			try {
				self::runJob($job);
			} catch (Throwable $e) {
				$why = mb_substr($e->getMessage(), 0, 250);
				$left = self::$leftover !== null && is_file(self::$leftover) ? self::$leftover : null;
				$text = $why . ($left !== null ? ' A converted file was left behind at ' . $left . '.' : '');
				if (!self::write("UPDATE convert_job SET status = 'failed', error = ?, dest_path = ?, finished_at = ? WHERE id = ?", [$text, $left, date('Y-m-d H:i:s'), $job['id']], true)) {
					self::problem('Conversion of "' . $job['original_name'] . '" stopped: ' . $text . ' (the database stayed locked, so this could not be shown in the list)');
					self::write("UPDATE convert_job SET status = 'failed' WHERE id = ?", [$job['id']], true);
				}
			}
		}
		flock($lock, LOCK_UN);
	}

	/** The file a job has written that is not yet recorded as its result (so a failure can tell the user where it is). */
	private static ?string $leftover = null;

	private static function runJob(array $job): void {
		$id = (int) $job['id'];
		$fail = function (string $why, ?string $left = null) use ($id) {
			if ($left !== null && !is_file($left)) {
				$left = null;
			}
			self::write("UPDATE convert_job SET status = 'failed', error = ?, dest_path = ?, finished_at = ? WHERE id = ? AND status = 'running'",
				[$why . ($left !== null ? ' A file was left behind at ' . $left . '.' : ''), $left, date('Y-m-d H:i:s'), $id]);
		};
		self::write("UPDATE convert_job SET status = 'running', started_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $id]);
		$media = Library::find((int) $job['media_id']);
		if ($media === null || !is_file($media['path'])) {
			$fail('The original file is gone.');
			return;
		}
		$src = $media['path'];
		$plan = self::plan($src, (string) $job['quality']);
		if ($plan === null) {
			$fail('The file could not be read.');
			return;
		}
		$dir = $job['dest_dir'] !== '' ? $job['dest_dir'] : dirname($src);
		if (!is_dir($dir) || !is_writable($dir)) {
			$fail('The destination folder cannot be written to.');
			return;
		}
		$out = self::freeName($dir, pathinfo($src, PATHINFO_FILENAME), $src);
		$part = $out . '.part';
		self::$leftover = $part;
		$duration = (float) ($media['duration'] ?: (Ffmpeg::probe($src)['duration'] ?? 0));
		$note = null;
		$r = self::runFfmpeg($id, $plan, $src, $part, $duration);
		if ($r['status'] === 'failed' && $plan['how'] !== 'video') { // a copy can trip over a damaged or unusual stream; re-encoding usually gets past it
			$again = self::plan($src, (string) $job['quality'], true);
			if ($again !== null) {
				$note = 'The first try failed (' . $r['error'] . '), so it was re-encoded instead.';
				self::write('UPDATE convert_job SET progress = 0 WHERE id = ?', [$id], true);
				$r = self::runFfmpeg($id, $again, $src, $part, $duration);
			}
		}
		if ($r['status'] === 'cancelled') {
			return;
		}
		if ($r['status'] === 'failed') {
			$fail(mb_substr(($note !== null ? 'Re-encoding failed too: ' : '') . $r['error'], 0, 250), $part);
			return;
		}
		if (!@rename($part, $out)) {
			$fail('The finished file could not be saved.', $part);
			return;
		}
		self::$leftover = $out;
		$size = (int) filesize($out);
		if (!self::write("UPDATE convert_job SET status = 'done', progress = 1, dest_path = ?, out_size = ?, error = ?, finished_at = ? WHERE id = ?",
			[$out, $size, $note === null ? null : mb_substr($note, 0, 300), date('Y-m-d H:i:s'), $id], true)) {
			self::problem('"' . $job['original_name'] . '" was converted, but the database stayed locked and could not record it. The new file is at ' . $out . ' (the original is untouched). Queue it again, or add the new file to the library by hand.');
			return;
		}
		self::$leftover = null;
		if ($job['auto_use']) {
			self::autoUse($id, $out, (float) $duration, $note);
		}
	}

	/**
	 * Default behaviour: when a finished copy checks out (readable, same length as the original) the library switches to it and the
	 * original goes to the Recycle Bin. Anything doubtful leaves the copy waiting for the user, with a note saying why.
	 */
	private static function autoUse(int $id, string $out, float $originalDuration, ?string $note): void {
		$say = function (string $text) use ($id, $note) {
			self::write('UPDATE convert_job SET error = ? WHERE id = ?', [mb_substr(trim(($note ? $note . ' ' : '') . $text), 0, 400), $id], true);
		};
		$probe = Ffmpeg::probe($out);
		if ($probe === null || (filesize($out) ?: 0) === 0) {
			$say('The copy could not be read back, so it was kept for you to check and the original was not touched.');
			return;
		}
		if ($originalDuration > 0 && abs($probe['duration'] - $originalDuration) > max(2.0, 0.02 * $originalDuration)) {
			$say('The copy is ' . round($probe['duration']) . ' s long but the original is ' . round($originalDuration) . ' s, so it was kept for you to check and the original was not touched.');
			return;
		}
		for ($try = 0; $try < 4; $try++) {
			try {
				$r = self::resolve($id, 'use', true);
				if (!$r['deleted_original']) {
					$say('The library now uses the copy, but the original could NOT be moved to the Recycle Bin and is still in its old place.');
				}
				return;
			} catch (PDOException $e) {
				if (stripos($e->getMessage(), 'locked') === false && stripos($e->getMessage(), 'busy') === false) {
					$say('Not switched automatically: ' . $e->getMessage());
					return;
				}
				sleep(3);
			} catch (Throwable $e) {
				$say('Not switched automatically: ' . $e->getMessage());
				return;
			}
		}
		$say('The database stayed busy, so the library was not switched. The copy is waiting for you and the original was not touched.');
	}

	/** Runs one ffmpeg attempt into $part, reporting progress and honouring "cancel". @return array{status:string, error:string} status: ok, cancelled or failed */
	private static function runFfmpeg(int $id, array $plan, string $src, string $part, float $duration): array {
		$progressFile = tempnam(sys_get_temp_dir(), 'plp');
		$errFile = tempnam(sys_get_temp_dir(), 'ple');
		$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		$cmd = array_merge([FFMPEG_PATH, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-progress', $progressFile, '-nostats'],
			$plan['input'], ['-i', $src, '-map', '0:v:0', '-map', '0:a?', '-sn', '-dn'], $plan['codec'],
			['-max_muxing_queue_size', '2048', '-movflags', '+faststart', '-f', 'mp4', $part]);
		$proc = @proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $errFile, 'w']], $pipes);
		if (!is_resource($proc)) {
			@unlink($progressFile);
			@unlink($errFile);
			return ['status' => 'failed', 'error' => 'ffmpeg could not be started.'];
		}
		self::write('UPDATE convert_job SET how = ? WHERE id = ?', [$plan['how'], $id], true);
		$cancelled = false;
		$code = null;
		$tick = 0;
		while (true) {
			$st = proc_get_status($proc);
			if (!$st['running']) {
				$code = $st['exitcode'];
				break;
			}
			if (++$tick % 4 === 0) { // about every 2 seconds; a busy database just skips this round
				try {
					$state = Db::pdo()->prepare('SELECT status FROM convert_job WHERE id = ?');
					$state->execute([$id]);
					if ($state->fetchColumn() === 'cancelled') {
						$cancelled = true;
						proc_terminate($proc);
						break;
					}
					$p = self::progressOf($progressFile, $duration);
					if ($p !== null) {
						Db::pdo()->prepare('UPDATE convert_job SET progress = ? WHERE id = ?')->execute([$p, $id]);
					}
				} catch (Throwable $e) { /* try again in two seconds; the conversion itself does not depend on this */ }
			}
			usleep(500000);
		}
		$exit = proc_close($proc);
		$code = $code ?? $exit;
		$err = trim((string) @file_get_contents($errFile));
		@unlink($progressFile);
		@unlink($errFile);
		if ($cancelled) {
			@unlink($part);
			return ['status' => 'cancelled', 'error' => ''];
		}
		if ($code !== 0 || !is_file($part) || filesize($part) === 0) {
			@unlink($part);
			return ['status' => 'failed', 'error' => $err === '' ? 'ffmpeg failed.' : trim(strrchr("\n" . $err, "\n"))];
		}
		return ['status' => 'ok', 'error' => ''];
	}

	/** How much of the video ffmpeg has written, 0..1, from its -progress file; null if unknown yet. */
	private static function progressOf(string $file, float $duration): ?float {
		if ($duration <= 0) {
			return null;
		}
		$text = (string) @file_get_contents($file);
		if (!preg_match_all('/out_time_(?:us|ms)=(\d+)/', $text, $m) || !$m[1]) {
			return null;
		}
		return max(0.0, min(0.99, ((int) end($m[1]) / 1000000) / $duration));
	}

	/** A name in $dir that does not exist yet: "name.mp4", else "name (converted).mp4", "name (converted 2).mp4", ... Never the source itself. */
	private static function freeName(string $dir, string $base, string $src): string {
		$dir = rtrim($dir, '/\\');
		$try = $dir . DIRECTORY_SEPARATOR . $base . '.mp4';
		for ($n = 1; file_exists($try) || file_exists($try . '.part') || strcasecmp($try, $src) === 0; $n++) {
			$try = $dir . DIRECTORY_SEPARATOR . $base . ' (converted' . ($n > 1 ? ' ' . $n : '') . ').mp4';
		}
		return $try;
	}

	/**
	 * What to do with the streams: copy everything into an MP4 when the picture is H.264 and the sound AAC / MP3,
	 * convert only the sound when just that is the problem, else re-encode the picture too.
	 * @return array{how:string, input:array, codec:array}|null
	 */
	private static function plan(string $path, string $quality, bool $forceVideo = false): ?array {
		$json = Ffmpeg::run([FFPROBE_PATH, '-v', 'error', '-show_entries', 'stream=index,codec_type,codec_name,pix_fmt', '-of', 'json', $path], 60);
		$data = $json === null ? null : json_decode($json, true);
		if (!is_array($data) || empty($data['streams'])) {
			return null;
		}
		$video = null;
		$audio = [];
		foreach ($data['streams'] as $s) {
			if (($s['codec_type'] ?? '') === 'video' && $video === null) {
				$video = $s;
			} elseif (($s['codec_type'] ?? '') === 'audio') {
				$audio[] = $s['codec_name'] ?? '';
			}
		}
		if ($video === null) {
			return null;
		}
		$videoOk = ($video['codec_name'] ?? '') === 'h264' && in_array($video['pix_fmt'] ?? '', ['yuv420p', 'yuvj420p'], true);
		$audioOk = !array_diff($audio, ['aac', 'mp3']);
		$aac = ['-c:a', 'aac', '-b:a', '192k', '-ac', '2'];
		if ($videoOk && $audioOk && !$forceVideo) {
			return ['how' => 'copy', 'input' => [], 'codec' => ['-c', 'copy']];
		}
		if ($videoOk && !$forceVideo) {
			return ['how' => 'audio', 'input' => [], 'codec' => array_merge(['-c:v', 'copy'], $aac)];
		}
		if ($quality === 'best') {
			$enc = ['-c:v', 'libx264', '-preset', 'slow', '-crf', '18'];
			$input = [];
		} else {
			$enc = self::fastEncoder();
			$input = ['-hwaccel', 'auto'];
		}
		return ['how' => 'video', 'input' => $input, 'codec' => array_merge($enc, ['-profile:v', 'high', '-pix_fmt', 'yuv420p'], $aac)];
	}

	/** The graphics card's encoder (Ffmpeg::streamEncoder), set for good quality rather than live speed; the CPU's when there is none. */
	private static function fastEncoder(): array {
		switch (Ffmpeg::streamEncoder()) {
			case 'h264_nvenc':
				return ['-c:v', 'h264_nvenc', '-preset', 'p5', '-rc', 'vbr', '-cq', '22', '-b:v', '0'];
			case 'h264_qsv':
				return ['-c:v', 'h264_qsv', '-preset', 'medium', '-global_quality', '22'];
			case 'h264_amf':
				return ['-c:v', 'h264_amf', '-quality', 'quality'];
			default:
				return ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '21'];
		}
	}
}
