<?php
/**
 * File keywords.
 * GET  api/keywords.php?q=    keywords in use that match
 * POST api/keywords.php       {action: add {media_id, names} | remove {media_id, keyword_id}}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		return ['keywords' => Keywords::suggest((string) ($_GET['q'] ?? ''))];
	}
	$in = json_input();
	$media = (int) ($in['media_id'] ?? 0);
	switch ($in['action'] ?? '') {
		case 'add':
			Keywords::add($media, (array) ($in['names'] ?? []));
			return [];
		case 'remove':
			Keywords::remove($media, (int) ($in['keyword_id'] ?? 0));
			return [];
	}
	throw new ApiException('Unknown action.');
});
