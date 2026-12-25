<?php
/**
 * Tag suggestions from a small classifier trained on this library (tools/classifier.py, run with Python on this
 * computer). One video at a time; training only when asked. Off unless CLASSIFIER_PYTHON is set.
 */
class Classifier {

	public static function available(): bool {
		return CLASSIFIER_PYTHON !== '' && is_file(CLASSIFIER_PYTHON) && DB_DRIVER === 'sqlite';
	}

	public static function trained(): bool {
		return self::available() && is_file(self::dir() . '/model.json');
	}

	private static function dir(): string {
		return rtrim(CLASSIFIER_DIR, '/\\');
	}

	private static function command(string $what, array $extra = []): array {
		return array_merge([CLASSIFIER_PYTHON, '-I', dirname(__DIR__) . '/tools/classifier.py', $what,
			'--db', DB_FILE, '--thumbs', VideoThumbs::dir(), '--data', self::dir(), '--cache', CLASSIFIER_CACHE, '--category', AI_CATEGORY], $extra);
	}

	/**
	 * What the classifier sees in one video.
	 * @return array{names: array<int, array{name: string, sure: int, likely: bool, time: float}>, covered: string[]}
	 */
	public static function suggest(int $mediaId): array {
		if (!self::trained()) {
			throw new ApiException('The classifier is not trained yet. See Settings.');
		}
		$times = VideoThumbs::timesFor([$mediaId])[$mediaId] ?? [];
		if (!$times) {
			throw new ApiException('This video has no previews yet. Generate its previews first.');
		}
		set_time_limit(0);
		$errors = self::dir() . '/predict.log';
		$proc = @proc_open(self::command('predict', ['--media', (string) $mediaId]), [1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']], $pipes);
		if (!is_resource($proc)) {
			throw new ApiException('The classifier could not be started.', 500);
		}
		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		if (proc_close($proc) !== 0 || !is_array($found = json_decode(trim((string) $output), true))) {
			throw new ApiException('The classifier failed. See storage/classifier/predict.log.', 500);
		}

		$names = self::tagNames();
		$out = [];
		foreach ($found as $f) {
			if (isset($names[$f['id']])) { // the tag may have been deleted since training
				$out[] = ['name' => $names[$f['id']], 'sure' => (int) round($f['sure'] * 100), 'likely' => (bool) $f['likely'],
					'time' => (float) ($times[$f['frame']] ?? 0)];
			}
		}
		$covered = array_values(array_filter(array_map(fn($t) => $names[$t['id']] ?? null, self::model()['tags'])));
		return ['names' => $out, 'covered' => $covered];
	}

	/** Starts training in the background. */
	public static function train(): void {
		if (!self::available()) {
			throw new ApiException('The classifier is not set up. See CLASSIFIER_PYTHON in config.local.example.php.');
		}
		if ((self::status()['state'] ?? '') === 'running') {
			throw new ApiException('Training is already running.');
		}
		if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0777, true)) {
			throw new ApiException('The classifier folder could not be made.', 500);
		}
		file_put_contents(self::dir() . '/status.json', json_encode(['state' => 'running', 'stage' => 'Starting', 'updated' => time()]));
		$args = self::command('train');
		$program = array_shift($args);
		$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		if (DIRECTORY_SEPARATOR === '\\') {
			$q = fn($v) => "'" . str_replace("'", "''", $v) . "'";
			$list = implode(',', array_map(fn($a) => $q('"' . $a . '"'), $args));
			$cmd = ['powershell', '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden', '-Command',
				'Start-Process -WindowStyle Hidden -FilePath ' . $q($program) . ' -ArgumentList ' . $list . ' -RedirectStandardError ' . $q(self::dir() . '/train.log')];
		} else {
			$cmd = ['sh', '-c', 'nohup ' . implode(' ', array_map('escapeshellarg', array_merge([$program], $args))) . ' >/dev/null 2>' . escapeshellarg(self::dir() . '/train.log') . ' &'];
		}
		$proc = @proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes);
		if (!is_resource($proc)) {
			throw new ApiException('Training could not be started.', 500);
		}
		proc_close($proc);
	}

	/** For the Settings page: progress of training and how well each tag did. */
	public static function state(): array {
		$names = self::tagNames();
		$model = self::model();
		$tags = [];
		foreach ($model['tags'] ?? [] as $t) {
			if (isset($names[$t['id']])) {
				$tags[] = ['name' => $names[$t['id']]] + $t;
			}
		}
		return ['available' => self::available(), 'status' => self::status(), 'trained' => $model['trained'] ?? null,
			'videos' => $model['videos'] ?? 0, 'tags' => $tags];
	}

	private static function status(): ?array {
		$s = json_decode((string) @file_get_contents(self::dir() . '/status.json'), true);
		if (is_array($s) && ($s['state'] ?? '') === 'running' && time() - ($s['updated'] ?? 0) > 900) {
			return ['state' => 'failed', 'stage' => 'Training stopped without finishing. See train.log.'] + $s;
		}
		return is_array($s) ? $s : null;
	}

	private static function model(): array {
		$m = json_decode((string) @file_get_contents(self::dir() . '/model.json'), true);
		return is_array($m) ? $m : [];
	}

	/** @return array<int, string> tags of the suggestion category by id */
	private static function tagNames(): array {
		foreach (Taxonomy::tree() as $c) {
			if (strcasecmp($c['name'], AI_CATEGORY) === 0) {
				return array_column($c['terms'], 'name', 'id');
			}
		}
		return [];
	}
}
