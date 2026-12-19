<?php
/**
 * POST api/auto_tag.php {action: scope {query} | run {category, ids?} | apply {pairs: [[media, term], ...]} | undo {pairs}}
 *   run adds the full file-name matches and returns them (added) plus the partial ones; apply adds the ticked partials.
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		throw new ApiException('Unknown action.');
	}
	$in = json_input();
	$pairs = (array) ($in['pairs'] ?? []);
	switch ($in['action'] ?? '') {
		case 'scope': // the library's current filter (its query string) turned into a fixed set of files
			parse_str((string) ($in['query'] ?? ''), $filter);
			return ['ids' => Library::matchingIds($filter)];
		case 'run':
			@set_time_limit(0);
			return AutoTag::run((int) ($in['category'] ?? 0), isset($in['ids']) ? (array) $in['ids'] : null);
		case 'apply':
			$added = AutoTag::apply($pairs);
			return ['added' => $added, 'done' => AutoTag::describe($added)];
		case 'undo':
			return ['removed' => AutoTag::undo($pairs)];
	}
	throw new ApiException('Unknown action.');
});
