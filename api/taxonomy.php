<?php
/**
 * GET  api/taxonomy.php    all categories with their terms (+ usage counts)
 * POST api/taxonomy.php    {action: category_add | category_rename | category_delete |
 *                                   term_add | term_rename | term_delete | term_move {ids, category_id, merge_conflicts?} |
 *                                   term_merge {target_id, source_ids} |
 *                                   link_add_many {kind, tag_id, term_ids} (add one tag to several cards) | term_bind {id, bound_ids} | labels {bound, profile} (display names) |
 *                                   assign | assign_named | unassign}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		if (isset($_GET['unused_links'])) {
			return ['unused' => Taxonomy::unusedLinks(), 'labels' => Taxonomy::labels()];
		}
		if (isset($_GET['labels'])) {
			return ['labels' => Taxonomy::labels()];
		}
		return ['categories' => Taxonomy::tree(), 'all_photo' => Taxonomy::categoryPhoto(Taxonomy::ALL_CARD), 'profile_max' => Taxonomy::profileMax(), 'filters' => Taxonomy::filterCategories(), 'labels' => Taxonomy::labels()];
	}

	$in = json_input();
	$ids = fn($key) => array_map('intval', (array) ($in[$key] ?? []));

	switch ($in['action'] ?? '') {
		case 'category_add':
			return ['id' => Taxonomy::addCategory($in['name'] ?? '')];
		case 'category_rename':
			Taxonomy::renameCategory((int) ($in['id'] ?? 0), $in['name'] ?? '');
			return [];
		case 'category_delete':
			Taxonomy::deleteCategory((int) ($in['id'] ?? 0));
			return [];

		case 'term_add':
			return ['id' => Taxonomy::ensureTerm((int) ($in['category_id'] ?? 0), $in['name'] ?? '')];
		case 'term_rename':
			Taxonomy::renameTerm((int) ($in['id'] ?? 0), $in['name'] ?? '');
			return [];
		case 'term_rating':
			Taxonomy::setRating((int) ($in['id'] ?? 0), $in['rating'] ?? null);
			return [];
		case 'filter_categories':
			Taxonomy::setFilterCategories((string) ($in['filter'] ?? ''), (array) ($in['category_ids'] ?? []));
			return [];
		case 'link_add_many':
			return Taxonomy::addLinkToMany((string) ($in['kind'] ?? ''), (int) ($in['tag_id'] ?? 0), array_map('intval', (array) ($in['term_ids'] ?? [])));
		case 'move_link':
			return Taxonomy::moveLink((int) ($in['id'] ?? 0), (int) ($in['tag_id'] ?? 0), (string) ($in['from'] ?? ''), (string) ($in['to'] ?? ''));
		case 'move_all_links':
			return Taxonomy::moveAllLinks((string) ($in['from'] ?? ''), (string) ($in['to'] ?? ''), isset($in['category_id']) && $in['category_id'] !== '' ? (int) $in['category_id'] : null, !empty($in['dry_run']));
		case 'prune_links':
			return ['removed' => Taxonomy::pruneLinks((array) ($in['kinds'] ?? []))];
		case 'labels':
			Taxonomy::setLabels($in['bound'] ?? '', $in['profile'] ?? '', $in['corner'] ?? '', $in['info4'] ?? '', $in['info5'] ?? '');
			return ['labels' => Taxonomy::labels()];
		case 'profile_max':
			Taxonomy::setProfileMax($in['value'] ?? null);
			return [];
		case 'term_sort':
			Taxonomy::setSortOrder((int) ($in['id'] ?? 0), $in['sort_order'] ?? null);
			return [];
		case 'term_delete':
			Taxonomy::deleteTerm((int) ($in['id'] ?? 0));
			return [];

		case 'term_move':
			return Taxonomy::moveTerms($ids('ids'), (int) ($in['category_id'] ?? 0), !empty($in['merge_conflicts']));
		case 'term_merge':
			return Taxonomy::mergeTerms((int) ($in['target_id'] ?? 0), $ids('source_ids'));

		case 'term_bind':
			return Taxonomy::setBindings((int) ($in['id'] ?? 0), $ids('bound_ids'));

		case 'term_info4':
			return Taxonomy::setInfo4Tags((int) ($in['id'] ?? 0), $ids('info4_ids'));
		case 'term_info5':
			return Taxonomy::setInfo5Tags((int) ($in['id'] ?? 0), $ids('info5_ids'));
		case 'term_corner':
			return Taxonomy::setCornerTags((int) ($in['id'] ?? 0), $ids('corner_ids'));
		case 'term_profile':
			Taxonomy::setProfileTags((int) ($in['id'] ?? 0), $ids('profile_ids'));
			return [];

		case 'assign':
			Taxonomy::assign($ids('media_ids'), $ids('term_ids'));
			return [];
		case 'assign_named':
			$named = [];
			foreach ((array) ($in['terms'] ?? []) as $categoryId => $names) {
				$named[(int) $categoryId] = array_values(array_filter((array) $names, 'is_string'));
			}
			Taxonomy::assignNamed($ids('media_ids'), $named);
			return [];
		case 'unassign':
			Taxonomy::unassign($ids('media_ids'), $ids('term_ids'));
			return [];
	}
	throw new ApiException('Unknown action.');
});
