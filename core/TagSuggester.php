<?php
/**
 * Tag suggestions for a video from a vision model running on this computer (llama.cpp's llama-server).
 * Only the generated preview frames are sent, only to 127.0.0.1, and nothing is saved: the viewer lists the
 * suggestions as "waiting" tags for the user to keep or discard.
 *
 * Off unless the server, model and mmproj files are set, on the Settings page or with AI_SERVER, AI_MODEL and AI_MMPROJ.
 */
class TagSuggester {
	/** Replaces the HTTP calls in tests: fn(string $path, ?string $json): ?array{int, string} */
	public static $transport = null;

	private const FILES = ['server' => 'AI_SERVER', 'model' => 'AI_MODEL', 'mmproj' => 'AI_MMPROJ'];

	public static function enabled(): bool {
		return is_file(self::path('server')) && is_file(self::path('model')) && is_file(self::path('mmproj'));
	}

	/** Where a file is: what was saved on the Settings page, else the config constant. */
	public static function path(string $key): string {
		$st = Db::pdo()->prepare('SELECT value FROM app_setting WHERE name = ?');
		$st->execute(['ai_' . $key]);
		$saved = $st->fetchColumn();
		return $saved !== false && $saved !== '' ? (string) $saved : constant(self::FILES[$key]);
	}

	/** Saves the three locations (empty = use the config file again) and stops a running model so they take effect. */
	public static function saveLocations(array $in): void {
		$clean = [];
		foreach (array_keys(self::FILES) as $key) {
			$path = trim((string) ($in[$key] ?? ''), " \t\r\n\"");
			if ($path !== '') {
				// this decides which program the app starts, so only llama-server, and nothing from the network
				$ok = $key === 'server' ? preg_match('~(^|[\\\\/])llama-server(\.exe)?$~i', $path) : preg_match('~\.gguf$~i', $path);
				if (preg_match('~^[\\\\/]{2}~', $path) || !$ok || !is_file($path)) {
					throw new ApiException($key === 'server' ? 'The server must be an existing llama-server program on this computer.'
						: 'The ' . $key . ' must be an existing .gguf file on this computer.');
				}
			}
			$clean[$key] = $path;
		}
		$pdo = Db::pdo();
		foreach ($clean as $key => $path) {
			$pdo->prepare('DELETE FROM app_setting WHERE name = ?')->execute(['ai_' . $key]);
			if ($path !== '') {
				$pdo->prepare('INSERT INTO app_setting (name, value) VALUES (?, ?)')->execute(['ai_' . $key, $path]);
			}
		}
		self::stop();
	}

	public static function state(): array {
		return [
			'paths' => array_combine(array_keys(self::FILES), array_map([self::class, 'path'], array_keys(self::FILES))),
			'enabled' => self::enabled(),
			'running' => self::http('/health') !== null,
		];
	}

	/** Ends the llama-server listening on AI_PORT (nothing else), which frees the video memory. */
	public static function stop(): void {
		$port = (int) AI_PORT;
		$cmd = DIRECTORY_SEPARATOR === '\\'
			? ['powershell', '-NoProfile', '-NonInteractive', '-Command', "Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue | ForEach-Object { Get-Process -Id \$_.OwningProcess } | Where-Object Name -eq 'llama-server' | Stop-Process -Force"]
			: ['pkill', '-f', "llama-server.*--port $port"];
		$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		$proc = @proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes);
		if (is_resource($proc)) {
			proc_close($proc);
		}
		@unlink(dirname(__DIR__) . '/storage/ai-start.txt');
	}

	/**
	 * ['state' => 'loading'] while the model starts, else ['state' => 'done', 'names' => [...]]
	 * @param string[] $rejected tags already suggested for this video; they are not offered to the model again
	 */
	public static function suggest(int $mediaId, array $rejected = [], bool $again = false): array {
		if (!self::enabled()) {
			throw new ApiException('Tag suggestions are not set up. Choose the model files on the Settings page.');
		}
		$category = null;
		foreach (Taxonomy::tree() as $c) {
			if (strcasecmp($c['name'], AI_CATEGORY) === 0) {
				$category = $c;
			}
		}
		$tags = $category ? array_column($category['terms'], 'name') : [];
		if (!$tags) {
			throw new ApiException('There are no tags in the "' . AI_CATEGORY . '" category to choose from.');
		}
		$tags = self::without($tags, $rejected);
		if (!$tags) {
			return ['state' => 'done', 'names' => []];
		}
		$frames = self::frames($mediaId);
		if (!$frames) {
			throw new ApiException('This video has no previews yet. Generate its previews first.');
		}
		$health = self::http('/health');
		if (!$health || $health[0] !== 200) {
			if (!$health) {
				self::startServer();
			}
			return ['state' => 'loading'];
		}

		$content = [];
		foreach ($frames as $file) {
			$content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode(file_get_contents($file))]];
		}
		// Asked again, the sure picks are already used up: look for the next most likely ones instead.
		$content[] = ['type' => 'text', 'text' => 'These are frames from one video. From the allowed list, choose '
			. ($again ? 'up to 5 more tags that are likely to apply, even if you are not certain. ' : 'only the tags clearly visible in the frames. ')
			. 'Reply with the chosen tags separated by commas and nothing else. Reply NONE if no tag fits.'
			. "\nAllowed list: " . implode(', ', $tags)];

		set_time_limit(0);
		$reply = self::http('/v1/chat/completions', json_encode([
			'messages' => [['role' => 'user', 'content' => $content]],
			'temperature' => $again ? 0.6 : 0.1,
			'max_tokens' => 600,
		]));
		$answer = $reply && $reply[0] === 200 ? (json_decode($reply[1], true)['choices'][0]['message']['content'] ?? null) : null;
		if (!is_string($answer)) {
			throw new ApiException('The model did not answer. See storage/ai.log.', 500);
		}
		return ['state' => 'done', 'names' => self::match($answer, $tags)];
	}

	/** $tags minus the rejected names, ignoring case. */
	public static function without(array $tags, array $rejected): array {
		$no = array_map(fn($name) => mb_strtolower((string) $name), array_filter($rejected, 'is_string'));
		return array_values(array_filter($tags, fn($tag) => !in_array(mb_strtolower($tag), $no, true)));
	}

	/** The tags named in the reply, spelled as in the library; anything else the model wrote is dropped. */
	public static function match(string $answer, array $tags): array {
		$known = [];
		foreach ($tags as $tag) {
			$known[mb_strtolower($tag)] = $tag;
		}
		$found = [];
		foreach (preg_split('/[,\n]+/', $answer) as $word) {
			$key = mb_strtolower(trim($word, " \t\r.#*-\"'"));
			if (isset($known[$key])) {
				$found[$key] = $known[$key];
			}
		}
		return array_values($found);
	}

	/** @return string[] up to AI_FRAMES preview files, spread evenly across the video */
	private static function frames(int $mediaId): array {
		$count = count(VideoThumbs::timesFor([$mediaId])[$mediaId] ?? []);
		if (!$count) {
			return [];
		}
		$files = [];
		$take = max(1, min($count, AI_FRAMES));
		for ($i = 0; $i < $take; $i++) {
			$file = VideoThumbs::fileFor($mediaId, (int) (($i + 0.5) * $count / $take));
			if ($file !== null) {
				$files[] = $file;
			}
		}
		return $files;
	}

	/** @return array{int, string}|null null when nothing is listening */
	private static function http(string $path, ?string $json = null): ?array {
		if (self::$transport) {
			return (self::$transport)($path, $json);
		}
		$options = ['timeout' => $json === null ? 3 : 600, 'ignore_errors' => true];
		if ($json !== null) {
			$options += ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => $json];
		}
		$http_response_header = [];
		$body = @file_get_contents('http://127.0.0.1:' . AI_PORT . $path, false, stream_context_create(['http' => $options]));
		if ($body === false || !preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0] ?? '', $m)) {
			return null;
		}
		return [(int) $m[1], $body];
	}

	private static function startServer(): void {
		$marker = dirname(__DIR__) . '/storage/ai-start.txt';
		clearstatcache(true, $marker);
		if (is_file($marker) && time() - filemtime($marker) < 30) {
			return; // just started, not listening yet
		}
		touch($marker);
		$server = self::path('server');
		$args = ['-m', self::path('model'), '--mmproj', self::path('mmproj'), '-ngl', '99', '-c', '8192', '--host', '127.0.0.1', '--port', (string) AI_PORT,
			'--sleep-idle-seconds', (string) AI_IDLE_SECONDS, '--log-file', dirname(__DIR__) . '/storage/ai.log'];
		$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		if (DIRECTORY_SEPARATOR === '\\') {
			$q = fn($v) => "'" . str_replace("'", "''", $v) . "'";
			$list = implode(',', array_map(fn($a) => $q('"' . $a . '"'), $args));
			$cmd = ['powershell', '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden', '-Command', 'Start-Process -WindowStyle Hidden -FilePath ' . $q($server) . ' -ArgumentList ' . $list];
		} else {
			$cmd = ['sh', '-c', 'nohup ' . escapeshellarg($server) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' >/dev/null 2>&1 &'];
		}
		$proc = @proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes);
		if (!is_resource($proc)) {
			throw new ApiException('The model server could not be started.', 500);
		}
		proc_close($proc);
	}
}
