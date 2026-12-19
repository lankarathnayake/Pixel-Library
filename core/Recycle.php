<?php

/**
 * Moves files to the Recycle Bin (Windows) or the trash (Linux: gio / trash-put). Nothing here ever deletes a file for good:
 * if the Recycle Bin cannot take a file, the file stays where it is. Emptying the bin is up to the user.
 */
class Recycle {

	/** Only the test suite sets this: its throw-away files are really deleted instead of filling the user's Recycle Bin. */
	public static bool $testsDeleteForGood = false;

	/**
	 * @param string[] $paths
	 * @return array<string, bool> path => true when it is no longer there because it went to the bin
	 */
	public static function send(array $paths): array {
		$paths = array_values(array_unique(array_filter($paths, 'is_string')));
		if (!$paths) {
			return [];
		}
		if (self::$testsDeleteForGood) {
			foreach ($paths as $p) {
				@unlink($p);
			}
		} elseif (DIRECTORY_SEPARATOR === '\\') {
			self::windows($paths);
		} else {
			self::unix($paths);
		}
		clearstatcache();
		$out = [];
		foreach ($paths as $p) {
			$out[$p] = !file_exists($p) && !is_link($p);
		}
		return $out;
	}

	/** One PowerShell for the whole batch (it takes a second to start), using the same call Explorer uses for "Delete". */
	private static function windows(array $paths): void {
		$list = tempnam(sys_get_temp_dir(), 'plr');
		$script = tempnam(sys_get_temp_dir(), 'pls');
		if ($list === false || $script === false) {
			return;
		}
		$ps1 = $script . '.ps1';
		@rename($script, $ps1);
		try {
			file_put_contents($list, implode("\n", $paths));
			file_put_contents($ps1, <<<'PS'
param([string]$List)
Add-Type -AssemblyName Microsoft.VisualBasic
foreach ($p in [System.IO.File]::ReadAllLines($List, [System.Text.Encoding]::UTF8)) {
	if ($p -eq '') { continue }
	try {
		[Microsoft.VisualBasic.FileIO.FileSystem]::DeleteFile($p, [Microsoft.VisualBasic.FileIO.UIOption]::OnlyErrorDialogs, [Microsoft.VisualBasic.FileIO.RecycleOption]::SendToRecycleBin, [Microsoft.VisualBasic.FileIO.UICancelOption]::DoNothing)
	} catch { }
}
PS
			);
			self::run(['powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', $ps1, '-List', $list], max(60, 4 * count($paths)));
		} finally {
			@unlink($list);
			@unlink($ps1);
			@unlink($script);
		}
	}

	private static function unix(array $paths): void {
		foreach (['gio' => ['gio', 'trash', '--'], 'trash-put' => ['trash-put', '--']] as $tool => $base) {
			$found = trim((string) @shell_exec('command -v ' . escapeshellarg($tool) . ' 2>/dev/null'));
			if ($found === '') {
				continue;
			}
			foreach ($paths as $p) {
				self::run(array_merge($base, [$p]), 60);
			}
			return;
		}
	}

	private static function run(array $cmd, int $timeout): void {
		$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		$proc = @proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes);
		if (!is_resource($proc)) {
			return;
		}
		$deadline = microtime(true) + $timeout;
		while (proc_get_status($proc)['running']) {
			if (microtime(true) > $deadline) { // e.g. a dialog nobody can answer: give up, the files stay
				proc_terminate($proc);
				break;
			}
			usleep(100000);
		}
		proc_close($proc);
	}
}
