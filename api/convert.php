<?php
/**
 * GET  api/convert.php?compare=N       facts about the original and the copy of job N
 * GET  api/convert.php                 the conversions (queued, running, finished) and how many are active
 * POST api/convert.php {action: queue {media_ids, quality: fast|best, dest_dir, auto_use} | remove_leftover {id} | clear_problems | cancel {id} | dismiss {id} | clear |
 *                                resolve {id, how: use|add|discard, delete_original}}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		if (isset($_GET['compare'])) {
			return Converter::compare((int) $_GET['compare']);
		}
		return Converter::jobs();
	}
	$in = json_input();
	switch ($in['action'] ?? '') {
		case 'queue':
			return Converter::enqueue(array_map('intval', (array) ($in['media_ids'] ?? [])), (string) ($in['quality'] ?? 'fast'), (string) ($in['dest_dir'] ?? ''), !empty($in['auto_use']));
		case 'cancel':
			Converter::cancel((int) ($in['id'] ?? 0));
			return [];
		case 'dismiss':
			Converter::dismiss((int) ($in['id'] ?? 0));
			return [];
		case 'remove_leftover':
			Converter::removeLeftover((int) ($in['id'] ?? 0));
			return [];
		case 'clear_problems':
			Converter::clearProblems();
			return [];
		case 'clear':
			return ['cleared' => Converter::clear()];
		case 'resolve':
			return Converter::resolve((int) ($in['id'] ?? 0), (string) ($in['how'] ?? ''), !empty($in['delete_original']));
	}
	throw new ApiException('Unknown action.');
});
