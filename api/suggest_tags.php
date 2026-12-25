<?php
/**
 * POST api/suggest_tags.php {media_id, rejected}   tags a local vision model sees in the video's preview frames (nothing is saved)
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		throw new ApiException('Unknown action.');
	}
	$in = json_input();
	return TagSuggester::suggest((int) ($in['media_id'] ?? 0), (array) ($in['rejected'] ?? []), !empty($in['again']));
});
