<?php
/**
 * Which moments of a video show which tag.
 * GET  api/frame_tags.php?media_id=N
 * POST api/frame_tags.php   {action: add {media_id, term_id, times} | remove {media_id, term_id, time}}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		return ['marks' => FrameTags::forMedia((int) ($_GET['media_id'] ?? 0))];
	}
	$in = json_input();
	$media = (int) ($in['media_id'] ?? 0);
	switch ($in['action'] ?? '') {
		case 'add':
			FrameTags::add($media, (int) ($in['term_id'] ?? 0), (array) ($in['times'] ?? []));
			return ['marks' => FrameTags::forMedia($media)];
		case 'remove':
			FrameTags::remove($media, (int) ($in['term_id'] ?? 0), (float) ($in['time'] ?? -1));
			return ['marks' => FrameTags::forMedia($media)];
	}
	throw new ApiException('Unknown action.');
});
