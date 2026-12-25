<?php
/**
 * The tag classifier trained on this library.
 * GET  api/classifier.php   training progress and per-tag scores
 * POST api/classifier.php   {action: suggest {media_id} | train}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		return Classifier::state();
	}
	$in = json_input();
	switch ($in['action'] ?? '') {
		case 'suggest':
			return Classifier::suggest((int) ($in['media_id'] ?? 0));
		case 'train':
			Classifier::train();
			return Classifier::state();
	}
	throw new ApiException('Unknown action.');
});
