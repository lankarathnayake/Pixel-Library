<?php

/**
 * File fingerprints (media.content_hash, the same one the duplicate finder uses) and moving the library to another
 * folder. Only the library's records are changed: files on disk are read, never written, moved or deleted.
 */
class Relocate {

	private const GIVE_UP_AFTER = 20; // unreadable files in a row: the drive has probably gone
	private const EXAMPLES = 8;

	/** @return array{total:int, signed:int} */
	public static function status(): array {
		$r = Db::pdo()->query('SELECT COUNT(*) AS n, COUNT(content_hash) AS s FROM media')->fetch();
		return ['total' => (int) $r['n'], 'signed' => (int) $r['s']];
	}

	/**
	 * Fingerprints files after id $after for up to $seconds. A file that can't be read is left unsigned (and not flagged
	 * missing), to be tried again on the next run.
	 */
	public static function sign(int $after, int $seconds): array {
		@set_time_limit(0);
		$pdo = Db::pdo();
		$pick = $pdo->prepare('SELECT id, path, size FROM media WHERE id > ? AND content_hash IS NULL ORDER BY id LIMIT 25');
		$set = $pdo->prepare('UPDATE media SET content_hash = ? WHERE id = ?');
		$start = time();
		$done = $failed = $inARow = 0;
		$finished = $stopped = false;
		do {
			$pick->execute([$after]);
			$rows = $pick->fetchAll();
			if (!$rows) {
				$finished = true;
				break;
			}
			foreach ($rows as $r) {
				$after = (int) $r['id'];
				$hash = is_file($r['path']) ? Duplicates::hashFile($r['path'], (int) filesize($r['path'])) : null;
				if ($hash === null) {
					$failed++;
					if (++$inARow >= self::GIVE_UP_AFTER) {
						$stopped = true;
						break 2;
					}
				} else {
					$set->execute([$hash, $r['id']]);
					$done++;
					$inARow = 0;
				}
				if (time() - $start >= $seconds) {
					break 2;
				}
			}
		} while (true);
		return ['done' => $done, 'failed' => $failed, 'after' => $after, 'finished' => $finished, 'stopped' => $stopped] + self::status();
	}

	/** The folders the library's files currently sit in (drive + first folder), to pick the "old folder" from. */
	public static function folders(): array {
		$out = [];
		foreach (Db::pdo()->query('SELECT path, is_missing FROM media') as $r) {
			$parts = preg_split('~[\\\\/]~', $r['path']);
			$top = implode(DIRECTORY_SEPARATOR, array_slice($parts, 0, min(2, count($parts) - 1)));
			$key = self::fold($top);
			$out[$key] = $out[$key] ?? ['path' => $top, 'files' => 0, 'missing' => 0];
			$out[$key]['files']++;
			$out[$key]['missing'] += (int) $r['is_missing'];
		}
		usort($out, fn($a, $b) => strnatcasecmp($a['path'], $b['path']));
		return $out;
	}

	/** What moving $from to $to would do. Nothing is changed. */
	public static function preview(string $from, string $to): array {
		$plan = self::plan($from, $to);
		$count = fn(string $how) => count(array_filter($plan['files'], fn($f) => $f['how'] === $how));
		$sample = fn(string $how) => array_slice(array_values(array_map(fn($f) => $f['old'],
			array_filter($plan['files'], fn($f) => $f['how'] === $how))), 0, self::EXAMPLES);
		return [
			'from' => $plan['from'], 'to' => $plan['to'],
			'files' => count($plan['files']),
			'by_path' => $count('path'), 'by_fingerprint' => $count('fingerprint'),
			'missing' => $count('missing'), 'missing_examples' => $sample('missing'),
			'clashes' => $count('clash'), 'clash_examples' => $sample('clash'),
			'choices' => array_values(array_map(fn($f) => ['id' => $f['id'], 'old' => $f['old'], 'options' => $f['options']],
				array_filter($plan['files'], fn($f) => $f['how'] === 'choice'))),
			'folders' => count($plan['folders']),
		];
	}

	/**
	 * Carries the move out. $choices: media id => the path picked for a file that has several identical copies
	 * (no pick = that file is left as it is). The database is copied first.
	 */
	public static function apply(string $from, string $to, array $choices = []): array {
		$plan = self::plan($from, $to);
		$moves = [];
		$used = [];
		foreach ($plan['files'] as $f) {
			if ($f['how'] === 'choice') {
				$pick = (string) ($choices[$f['id']] ?? '');
				if (!in_array($pick, $f['options'], true) || isset($used[self::fold($pick)])) {
					continue;
				}
				$f['new'] = $pick;
			} elseif ($f['how'] === 'clash') {
				continue;
			}
			$used[self::fold($f['new'])] = true;
			$moves[] = $f;
		}
		if (!$moves && !$plan['folders']) {
			throw new ApiException('There is nothing to move.');
		}

		$pdo = Db::pdo();
		$backup = self::backup();
		$pdo->beginTransaction();
		try {
			// two passes: a new path may be another moving file's old one
			$park = $pdo->prepare('UPDATE media SET path_hash = ? WHERE id = ?');
			foreach ($moves as $m) {
				$park->execute(['moving-' . $m['id'], $m['id']]);
			}
			$set = $pdo->prepare('UPDATE media SET path = ?, path_hash = ?, name = ?, is_missing = ? WHERE id = ?');
			foreach ($moves as $m) {
				$set->execute([$m['new'], Paths::hash($m['new']), basename($m['new']), is_file($m['new']) ? 0 : 1, $m['id']]);
			}
			$known = $pdo->prepare('SELECT id FROM library_folder WHERE path_hash = ? AND id <> ?');
			foreach ($plan['folders'] as $d) {
				$known->execute([Paths::hash($d['new']), $d['id']]);
				if ($known->fetchColumn() !== false) {
					$pdo->prepare('DELETE FROM library_folder WHERE id = ?')->execute([$d['id']]);
				} else {
					$pdo->prepare('UPDATE library_folder SET path = ?, path_hash = ? WHERE id = ?')->execute([$d['new'], Paths::hash($d['new']), $d['id']]);
				}
			}
			$pdo->commit();
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			throw $e;
		}
		return ['moved' => count($moves), 'left' => count($plan['files']) - count($moves), 'folders' => count($plan['folders']), 'backup' => $backup];
	}

	// ----------------------------------------------------------------

	private static function fold(string $path): string {
		return Paths::isWindows() ? mb_strtolower($path, 'UTF-8') : $path;
	}

	private static function clean(string $path, string $what): string {
		$path = trim(trim($path), '"');
		if (Paths::isWindows()) {
			$path = str_replace('/', '\\', $path);
		}
		$path = rtrim($path, '\\/');
		if (!preg_match(Paths::isWindows() ? '~^([A-Za-z]:($|\\\\)|\\\\\\\\)~' : '~^(/|$)~', $path) || $path === '') {
			throw new ApiException('Type the full path of the ' . $what . ' folder.');
		}
		return $path;
	}

	/** The part of $path below $folder ('' when it is the folder itself), or null when it is not inside. */
	private static function below(string $path, string $folder): ?string {
		if (self::fold($path) === self::fold($folder)) {
			return '';
		}
		$prefix = self::fold($folder) . DIRECTORY_SEPARATOR;
		if (strpos(self::fold($path), $prefix) !== 0) {
			return null;
		}
		return DIRECTORY_SEPARATOR . mb_substr($path, mb_strlen($prefix, 'UTF-8'), null, 'UTF-8');
	}

	private static function plan(string $from, string $to): array {
		@set_time_limit(0);
		$from = self::clean($from, 'old');
		$to = self::clean($to, 'new');
		$real = Paths::resolve($to . (strlen($to) === 2 ? DIRECTORY_SEPARATOR : ''));
		if ($real === null || !is_dir($real)) {
			throw new ApiException('The new folder does not exist.');
		}
		if (!Paths::allowed($real)) {
			throw new ApiException('The new folder is outside the allowed folders.');
		}
		$to = rtrim($real, '\\/');

		$files = [];
		$others = []; // path hash => true for records that are not moving
		foreach (Db::pdo()->query('SELECT id, path, path_hash, size, content_hash FROM media ORDER BY id') as $r) {
			$rest = self::below($r['path'], $from);
			if ($rest === null || $rest === '') {
				$others[$r['path_hash']] = true;
				continue;
			}
			$files[] = ['id' => (int) $r['id'], 'old' => $r['path'], 'new' => $to . $rest, 'size' => (int) $r['size'],
				'sig' => $r['content_hash'], 'how' => 'missing', 'options' => []];
		}

		$taken = [];
		foreach ($files as &$f) {
			if (isset($others[Paths::hash($f['new'])])) {
				$f['how'] = 'clash';
			} elseif (is_file($f['new']) && filesize($f['new']) === $f['size']) {
				$f['how'] = 'path';
				$taken[self::fold($f['new'])] = true;
			}
		}
		unset($f);
		self::matchByFingerprint($files, $to, $others, $taken);

		$folders = [];
		foreach (Db::pdo()->query('SELECT id, path FROM library_folder') as $d) {
			$rest = self::below($d['path'], $from);
			if ($rest !== null && self::fold($to . $rest) !== self::fold($d['path']) && is_dir($to . $rest)) {
				$folders[] = ['id' => (int) $d['id'], 'new' => $to . $rest];
			}
		}
		return ['from' => $from, 'to' => $to, 'files' => $files, 'folders' => $folders];
	}

	/** Files not where expected: looks through the new folder for the same size, then the same fingerprint. */
	private static function matchByFingerprint(array &$files, string $to, array $others, array $taken): void {
		$wanted = [];
		foreach ($files as $i => $f) {
			if ($f['how'] === 'missing' && $f['sig'] !== null) {
				$wanted[$f['size']][] = $i;
			}
		}
		if (!$wanted) {
			return;
		}
		$found = []; // fingerprint => paths
		$cut = false;
		foreach (Scanner::files($to, true, 200000, $cut) as $path) {
			$size = (int) @filesize($path);
			if (!isset($wanted[$size]) || isset($taken[self::fold($path)]) || isset($others[Paths::hash($path)])) {
				continue;
			}
			$sig = Duplicates::hashFile($path, $size);
			if ($sig !== null) {
				$found[$sig][] = $path;
			}
		}
		foreach ($wanted as $indexes) {
			foreach ($indexes as $i) {
				$options = array_values(array_filter($found[$files[$i]['sig']] ?? [], fn($p) => !isset($taken[self::fold($p)])));
				$named = array_values(array_filter($options, fn($p) => self::fold(basename($p)) === self::fold(basename($files[$i]['old']))));
				if (count($named) === 1) {
					$options = $named;
				}
				if (count($options) === 1) {
					$files[$i]['how'] = 'fingerprint';
					$files[$i]['new'] = $options[0];
					$taken[self::fold($options[0])] = true;
				} elseif ($options) {
					$files[$i]['how'] = 'choice';
					$files[$i]['options'] = $options;
				}
			}
		}
	}

	private static function backup(): ?string {
		if (DB_DRIVER !== 'sqlite') {
			return null;
		}
		$dir = dirname(DB_FILE) . '/backups';
		if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
			throw new ApiException('Could not create the backup folder, so nothing was changed.');
		}
		$file = $dir . '/before-move-' . date('Ymd-His') . '-' . substr(uniqid(), -4) . '.sqlite';
		Db::pdo()->exec('VACUUM INTO ' . Db::pdo()->quote($file));
		return $file;
	}
}
