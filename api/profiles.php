<?php
/**
 * GET  api/profiles.php?meta=1                     categories, custom fields
 * GET  api/profiles.php?cat=ID&q=&sort=&offset=&limit=    the actors of a category
 * GET  api/profiles.php?id=N                       one full profile
 * POST api/profiles.php  {action: create | save | delete |
 *                               field_add {category_id} | field_rename | field_assign {category_id} | field_delete}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		if (isset($_GET['meta'])) {
			return Profiles::meta();
		}
		if (isset($_GET['id'])) {
			$p = Profiles::profile((int) $_GET['id']);
			if ($p === null) {
				throw new ApiException('That actor does not exist.', 404);
			}
			return ['actor' => $p];
		}
		$cat = (int) ($_GET['cat'] ?? 0);
		if ($cat <= 0) {
			$cat = (int) (Profiles::meta()['default_category'] ?? 0);
		}
		return Profiles::search($cat, $_GET, (int) ($_GET['offset'] ?? 0), (int) ($_GET['limit'] ?? 60)) + ['category_id' => $cat];
	}

	$in = json_input();
	$ids = fn($key) => array_map('intval', (array) ($in[$key] ?? []));

	switch ($in['action'] ?? '') {
		case 'create':
			$names = is_array($in['names'] ?? null) ? $in['names'] : [$in['names'] ?? ''];
			return Profiles::create((int) ($in['category_id'] ?? 0), array_values(array_filter($names, 'is_string')));
		case 'save':
			return ['actor' => Profiles::save((int) ($in['id'] ?? 0), $in)];
		case 'delete':
			if (count($ids('ids')) > 500) {
				throw new ApiException('Delete at most 500 actors at a time.');
			}
			return Profiles::delete($ids('ids'));
		case 'field_add':
			return ['id' => Profiles::addField($in['name'] ?? '', !empty($in['is_long']), (int) ($in['category_id'] ?? 0))];
		case 'field_rename':
			Profiles::renameField((int) ($in['id'] ?? 0), $in['name'] ?? '');
			return [];
		case 'field_assign':
			Profiles::assignField((int) ($in['id'] ?? 0), (int) ($in['category_id'] ?? 0));
			return [];
		case 'field_delete':
			Profiles::deleteField((int) ($in['id'] ?? 0));
			return [];
	}
	throw new ApiException('Unknown action.');
});
