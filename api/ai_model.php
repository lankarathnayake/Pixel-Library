<?php
/**
 * The local model used for tag suggestions.
 * GET  api/ai_model.php   {paths, enabled, running}
 * POST api/ai_model.php   {action: save {server, model, mmproj} | stop}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		return TagSuggester::state();
	}
	$in = json_input();
	switch ($in['action'] ?? '') {
		case 'save':
			TagSuggester::saveLocations($in);
			return TagSuggester::state();
		case 'stop':
			TagSuggester::stop();
			return TagSuggester::state();
	}
	throw new ApiException('Unknown action.');
});
