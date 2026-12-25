<?php

/**
 * Categories ("Tags", "Actors"...), the terms inside them, and which media
 * carry which terms.
 */
class Taxonomy {

	private const NAME_MAX = 100;
	private const CHUNK = 500;

	public static function cleanName($name): string {
		$name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
		if ($name === '') {
			throw new ApiException('Name cannot be empty.');
		}
		if (mb_strlen($name) > self::NAME_MAX) {
			throw new ApiException('Name is too long (max ' . self::NAME_MAX . ' characters).');
		}
		return $name;
	}

	/** All categories, each with its terms and how many media use each term. */
	public static function tree(): array {
		$pdo = Db::pdo();
		$cats = $pdo->query('SELECT id, name, photo, placeholder FROM category ORDER BY id')->fetchAll(); // creation order
		$terms = $pdo->query(
			'SELECT t.id, t.category_id, t.name, t.sort_order, t.rating, t.last_file_at, p.photo, COUNT(mt.media_id) AS cnt
			 FROM term t LEFT JOIN media_term mt ON mt.term_id = t.id LEFT JOIN actor_profile p ON p.term_id = t.id
			 GROUP BY t.id, t.category_id, t.name, t.sort_order, t.rating, t.last_file_at, p.photo
			 ORDER BY t.name'
		)->fetchAll();

		$bound = self::bindings();
		$profile = self::profileTags();
		$corner = self::cornerTags();
		$info4 = self::info4Tags();
		$info5 = self::info5Tags();
		$max = self::profileMax();
		$own = [];
		foreach ($terms as $t) {
			$own[(int) $t['id']] = $t['rating'] === null ? null : (float) $t['rating'];
		}
		$byCat = [];
		foreach ($terms as $t) {
			$byCat[(int) $t['category_id']][] = ['id' => (int) $t['id'], 'name' => $t['name'], 'count' => (int) $t['cnt'], 'last' => $t['last_file_at'], 'photo' => $t['photo'], 'rating' => $own[(int) $t['id']], 'final' => self::finalRating($own[(int) $t['id']], $profile[(int) $t['id']] ?? [], $max), 'sort' => $t['sort_order'] === null ? null : (int) $t['sort_order'], 'bound' => $bound[(int) $t['id']] ?? [], 'profile' => $profile[(int) $t['id']] ?? [], 'corner' => $corner[(int) $t['id']] ?? [], 'info4' => $info4[(int) $t['id']] ?? [], 'info5' => $info5[(int) $t['id']] ?? []];
		}
		$out = [];
		foreach ($cats as $c) {
			$out[] = ['id' => (int) $c['id'], 'name' => $c['name'], 'photo' => $c['photo'], 'placeholder' => $c['placeholder'], 'terms' => $byCat[(int) $c['id']] ?? []];
		}
		return $out;
	}

	// ---- categories ----

	public static function addCategory($name): int {
		$name = self::cleanName($name);
		$pdo = Db::pdo();
		try {
			$pdo->prepare('INSERT INTO category (name) VALUES (?)')->execute([$name]);
		} catch (PDOException $e) {
			if (Db::isDuplicate($e)) {
				throw new ApiException('A category with that name already exists.', 409);
			}
			throw $e;
		}
		return (int) $pdo->lastInsertId();
	}

	public static function renameCategory(int $id, $name): void {
		$name = self::cleanName($name);
		try {
			Db::pdo()->prepare('UPDATE category SET name = ? WHERE id = ?')->execute([$name, $id]);
		} catch (PDOException $e) {
			if (Db::isDuplicate($e)) {
				throw new ApiException('A category with that name already exists.', 409);
			}
			throw $e;
		}
	}

	/** Home's "ALL" card is not a category: its picture's name is kept in a small file beside the pictures. */
	public const ALL_CARD = 0;

	private static function allCardFile(): string {
		return rtrim(PHOTOS_DIR, '/\\') . '/all-card.txt';
	}

	/**
	 * Sets (from an image file) or, with null, removes a category's card picture ('photo') or the placeholder of its tags.
	 * @return string|null the stored file name
	 */
	public static function setCategoryPhoto(int $id, ?string $path, string $kind = 'photo'): ?string {
		$old = self::categoryPhoto($id, $kind);
		$name = $path === null ? null : Profiles::storeImage($path);
		if ($id === self::ALL_CARD) {
			if (!is_dir(PHOTOS_DIR)) {
				@mkdir(PHOTOS_DIR, 0777, true);
			}
			file_put_contents(self::allCardFile(), (string) $name);
		} else {
			Db::pdo()->prepare("UPDATE category SET $kind = ? WHERE id = ?")->execute([$name, $id]);
		}
		if ($old) {
			Profiles::deletePhotoFile($old);
		}
		return $name;
	}

	/** The stored picture name of a category (null = none). Throws if the category does not exist. */
	public static function categoryPhoto(int $id, string $kind = 'photo'): ?string {
		if (!in_array($kind, ['photo', 'placeholder'], true) || ($id === self::ALL_CARD && $kind !== 'photo')) { // $kind goes into the SQL
			throw new ApiException('There is no such picture.', 404);
		}
		if ($id === self::ALL_CARD) {
			$name = is_file(self::allCardFile()) ? trim((string) file_get_contents(self::allCardFile())) : '';
			return $name === '' ? null : $name;
		}
		$stmt = Db::pdo()->prepare("SELECT $kind FROM category WHERE id = ?");
		$stmt->execute([$id]);
		$row = $stmt->fetch();
		$stmt->closeCursor();
		if (!$row) {
			throw new ApiException('That category does not exist.', 404);
		}
		return $row[$kind];
	}

	/** Deletes the category, its terms, and those terms' links to media (media files themselves are untouched). */
	public static function deleteCategory(int $id): void {
		$pdo = Db::pdo();
		$stmt = $pdo->prepare('SELECT photo, placeholder FROM category WHERE id = ?');
		$stmt->execute([$id]);
		$pictures = array_filter($stmt->fetch() ?: []);
		$stmt->closeCursor();
		$pdo->beginTransaction();
		try {
			$ids = $pdo->prepare('SELECT id FROM term WHERE category_id = ?');
			$ids->execute([$id]);
			$termIds = $ids->fetchAll(PDO::FETCH_COLUMN);
			Profiles::forgetTerms($termIds);
			Profiles::forgetCategoryFields($id);
			self::forgetBindings($termIds);
			self::forgetProfileTags($termIds);
			self::forgetCornerTags($termIds);
			self::forgetInfo4Tags($termIds);
			self::forgetInfo5Tags($termIds);
			$pdo->prepare('DELETE FROM media_term WHERE term_id IN (SELECT id FROM term WHERE category_id = ?)')->execute([$id]);
			$pdo->prepare('DELETE FROM term WHERE category_id = ?')->execute([$id]);
			$pdo->prepare('DELETE FROM category WHERE id = ?')->execute([$id]);
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		foreach ($pictures as $picture) {
			Profiles::deletePhotoFile($picture);
		}
	}

	// ---- terms ----

	/** Id of the term with this name in the category, creating it if needed. */
	public static function ensureTerm(int $categoryId, $name): int {
		$name = self::cleanName($name);
		$pdo = Db::pdo();
		$find = $pdo->prepare('SELECT id FROM term WHERE category_id = ? AND name = ?');
		$find->execute([$categoryId, $name]);
		$id = $find->fetchColumn();
		if ($id !== false) {
			return (int) $id;
		}
		$exists = $pdo->prepare('SELECT 1 FROM category WHERE id = ?');
		$exists->execute([$categoryId]);
		if ($exists->fetchColumn() === false) {
			throw new ApiException('That category no longer exists.', 404);
		}
		try {
			$pdo->prepare('INSERT INTO term (category_id, name) VALUES (?, ?)')->execute([$categoryId, $name]);
			return (int) $pdo->lastInsertId();
		} catch (PDOException $e) {
			if (!Db::isDuplicate($e)) {
				throw $e;
			}
			$find->execute([$categoryId, $name]); // created by a concurrent request
			return (int) $find->fetchColumn();
		}
	}

	public static function renameTerm(int $id, $name): void {
		$name = self::cleanName($name);
		try {
			Db::pdo()->prepare('UPDATE term SET name = ? WHERE id = ?')->execute([$name, $id]);
		} catch (PDOException $e) {
			if (Db::isDuplicate($e)) {
				throw new ApiException('That category already has a term with that name.', 409);
			}
			throw $e;
		}
	}

	/** Where a tag's little picture goes on every card (lowest first); null = after the tags that have a number. */
	public static function setSortOrder(int $id, $value): void {
		self::termRow($id);
		$value = is_string($value) ? trim($value) : $value;
		$n = null;
		if ($value !== null && $value !== '') {
			$n = filter_var($value, FILTER_VALIDATE_INT);
			if ($n === false || abs($n) > 1000000) {
				throw new ApiException('The sort order must be a whole number (or empty).');
			}
		}
		Db::pdo()->prepare('UPDATE term SET sort_order = ? WHERE id = ?')->execute([$n, $id]);
	}

	public const MAX_STARS = 3;

	public const FILTERS = ['rating', 'files', 'photo', 'bound', 'corner', 'info4', 'info5', 'profile']; // the Tags page's filters

	/** @return array<string, int[]> filter => the categories it shows in (empty = all of them) */
	public static function filterCategories(): array {
		$out = array_fill_keys(self::FILTERS, []);
		foreach (Db::pdo()->query('SELECT filter, category_id FROM filter_category ORDER BY category_id') as $r) {
			if (isset($out[$r['filter']])) {
				$out[$r['filter']][] = (int) $r['category_id'];
			}
		}
		return $out;
	}

	public static function setFilterCategories(string $filter, array $categoryIds): void {
		if (!in_array($filter, self::FILTERS, true)) {
			throw new ApiException('Unknown filter.');
		}
		$pdo = Db::pdo();
		$known = array_map('intval', $pdo->query('SELECT id FROM category')->fetchAll(PDO::FETCH_COLUMN));
		$ids = array_values(array_intersect(array_unique(array_map('intval', $categoryIds)), $known));
		$pdo->beginTransaction();
		$pdo->prepare('DELETE FROM filter_category WHERE filter = ?')->execute([$filter]);
		$ins = $pdo->prepare('INSERT INTO filter_category (filter, category_id) VALUES (?, ?)');
		foreach ($ids as $id) {
			$ins->execute([$filter, $id]);
		}
		$pdo->commit();
	}

	public const DEFAULT_LABELS = ['bound' => 'Tag info I', 'profile' => 'Tag info III', 'corner' => 'Tag card info II', 'info4' => 'Tag card info IV', 'info5' => 'Tag info V'];

	/** The names the app shows for bound and profile tags (system setting; the defaults when not changed). */
	public static function labels(): array {
		$out = self::DEFAULT_LABELS;
		$st = Db::pdo()->query("SELECT name, value FROM app_setting WHERE name IN ('label_bound', 'label_profile', 'label_corner', 'label_info4', 'label_info5')");
		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$key = substr($r['name'], 6);
			if (trim((string) $r['value']) !== '') {
				$out[$key] = trim((string) $r['value']);
			}
		}
		return $out;
	}

	/** Sets the display names; an empty name goes back to the default. */
	public static function setLabels($bound, $profile, $corner, $info4, $info5 = ''): void {
		$pdo = Db::pdo();
		foreach (['bound' => $bound, 'profile' => $profile, 'corner' => $corner, 'info4' => $info4, 'info5' => $info5] as $key => $value) {
			$value = trim((string) $value);
			if (mb_strlen($value) > 30) {
				throw new ApiException('A name can be at most 30 characters.');
			}
			$pdo->prepare('DELETE FROM app_setting WHERE name = ?')->execute(['label_' . $key]);
			if ($value !== '' && $value !== self::DEFAULT_LABELS[$key]) {
				$pdo->prepare('INSERT INTO app_setting (name, value) VALUES (?, ?)')->execute(['label_' . $key, $value]);
			}
		}
	}

	private const LINK_TABLES = [
		'bound' => ['term_binding', 'bound_term_id'],
		'corner' => ['term_corner_tag', 'corner_term_id'],
		'info4' => ['term_info4_tag', 'info4_term_id'],
		'info5' => ['term_info5_tag', 'info5_term_id'],
		'profile' => ['term_profile_tag', 'profile_term_id'],
	];

	/**
	 * Moves $tagId from one kind of link on $termId's card to another (bound, corner, info4, info5 or profile). Moving into bound,
	 * corner, info4 or info5 adds the tag to the files that already have $termId; moving out of them leaves what files have.
	 * @return array{files:int} files that gained a tag
	 */
	public static function moveLink(int $termId, int $tagId, string $from, string $to): array {
		$kinds = ['bound', 'corner', 'info4', 'info5', 'profile'];
		if (!in_array($from, $kinds, true) || !in_array($to, $kinds, true) || $from === $to) {
			throw new ApiException('Choose two different kinds of tag.');
		}
		if ($tagId === $termId) {
			throw new ApiException('A tag cannot be linked to itself.');
		}
		self::termRow($termId);
		self::termRow($tagId);
		$lists = ['bound' => self::bindings(), 'corner' => self::cornerTags(), 'info4' => self::info4Tags(), 'info5' => self::info5Tags(), 'profile' => self::profileTags()];
		$current = fn(string $kind) => $lists[$kind][$termId] ?? [];
		$apply = fn(string $kind, array $ids) => self::setKind($kind, $termId, $ids);
		$apply($from, array_values(array_diff($current($from), [$tagId])));
		return $apply($to, array_values(array_unique(array_merge($current($to), [$tagId]))));
	}

	/**
	 * Adds the tag $tagId, as one kind of link, to the cards of every tag in $termIds (kept as they are, only added to). Kinds
	 * that add to files also give the tag to the files that already have each card's tag.
	 * @return array{added:int, already:int, files:int} cards changed, cards that already had it, files that gained a tag
	 */
	public static function addLinkToMany(string $kind, int $tagId, array $termIds): array {
		if (!isset(self::LINK_TABLES[$kind])) {
			throw new ApiException('Choose a kind of tag.');
		}
		self::termRow($tagId);
		$termIds = array_values(array_unique(array_filter(array_map('intval', $termIds), fn($id) => $id > 0 && $id !== $tagId)));
		if (!$termIds) {
			throw new ApiException('Choose at least one other tag.');
		}
		$lists = ['bound' => self::bindings(), 'corner' => self::cornerTags(), 'info4' => self::info4Tags(), 'info5' => self::info5Tags(), 'profile' => self::profileTags()][$kind];
		$out = ['added' => 0, 'already' => 0, 'files' => 0];
		foreach ($termIds as $termId) {
			self::termRow($termId);
			$current = $lists[$termId] ?? [];
			if (in_array($tagId, $current, true)) {
				$out['already']++;
				continue;
			}
			$out['files'] += self::setKind($kind, $termId, array_merge($current, [$tagId]))['files'];
			$out['added']++;
		}
		return $out;
	}

	private static function setKind(string $kind, int $termId, array $ids): array {
		switch ($kind) {
			case 'bound':
				return self::setBindings($termId, $ids);
			case 'corner':
				return self::setCornerTags($termId, $ids);
			case 'info4':
				return self::setInfo4Tags($termId, $ids);
			case 'info5':
				return self::setInfo5Tags($termId, $ids);
			default:
				self::setProfileTags($termId, $ids);
				return ['files' => 0];
		}
	}

	/**
	 * Moves every link of one kind to another kind, on all cards or only the cards of one category.
	 * With $dryRun nothing changes and the counts say what would. Files that already have a card's tag get the tags
	 * moved into bound / corner, as when saving them by hand.
	 * @return array{links:int, cards:int, files:int}
	 */
	public static function moveAllLinks(string $from, string $to, ?int $categoryId, bool $dryRun): array {
		$kinds = ['bound', 'corner', 'info4', 'info5', 'profile'];
		if (!in_array($from, $kinds, true) || !in_array($to, $kinds, true) || $from === $to) {
			throw new ApiException('Choose two different kinds of tag.');
		}
		$lists = ['bound' => self::bindings(), 'corner' => self::cornerTags(), 'info4' => self::info4Tags(), 'info5' => self::info5Tags(), 'profile' => self::profileTags()];
		$inCategory = null;
		if ($categoryId !== null) {
			$st = Db::pdo()->prepare('SELECT id FROM term WHERE category_id = ?');
			$st->execute([$categoryId]);
			$inCategory = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
		}
		$out = ['links' => 0, 'cards' => 0, 'files' => 0];
		foreach ($lists[$from] as $termId => $ids) {
			if ($inCategory !== null && !isset($inCategory[$termId])) {
				continue;
			}
			$out['cards']++;
			$out['links'] += count($ids);
			if ($dryRun) {
				continue;
			}
			self::setKind($from, $termId, []);
			$out['files'] += self::setKind($to, $termId, array_values(array_unique(array_merge($lists[$to][$termId] ?? [], $ids))))['files'];
		}
		return $out;
	}

	/** How many links of each kind point at a tag that no file has. @return array<string, int> */
	public static function unusedLinks(): array {
		$out = [];
		foreach (self::LINK_TABLES as $kind => [$table, $col]) {
			$out[$kind] = (int) Db::pdo()->query("SELECT COUNT(*) FROM $table WHERE $col NOT IN (SELECT DISTINCT term_id FROM media_term)")->fetchColumn();
		}
		return $out;
	}

	/**
	 * Takes the links to tags without files out of the chosen kinds (bound, corner, profile). The tags themselves,
	 * and what files already have, are not touched. @param string[] $kinds @return array<string, int> links removed
	 */
	public static function pruneLinks(array $kinds): array {
		$out = [];
		foreach (array_unique($kinds) as $kind) {
			if (!isset(self::LINK_TABLES[$kind])) {
				throw new ApiException('Unknown kind of tag.');
			}
			[$table, $col] = self::LINK_TABLES[$kind];
			$out[$kind] = Db::pdo()->exec("DELETE FROM $table WHERE $col NOT IN (SELECT DISTINCT term_id FROM media_term)");
		}
		return $out;
	}

	public const DEFAULT_PROFILE_MAX = 10;

	/** How many profile tags make one star (system setting, default 10). */
	public static function profileMax(): int {
		$st = Db::pdo()->prepare("SELECT value FROM app_setting WHERE name = 'profile_max'");
		$st->execute();
		$v = $st->fetchColumn();
		return $v === false ? self::DEFAULT_PROFILE_MAX : max(1, (int) $v);
	}

	public static function setProfileMax($value): void {
		$n = filter_var(is_string($value) ? trim($value) : $value, FILTER_VALIDATE_INT);
		if ($n === false || $n < 1 || $n > 1000) {
			throw new ApiException('The maximum profile tags must be a whole number from 1 to 1000.');
		}
		$pdo = Db::pdo();
		$pdo->prepare("DELETE FROM app_setting WHERE name = 'profile_max'")->execute();
		$pdo->prepare("INSERT INTO app_setting (name, value) VALUES ('profile_max', ?)")->execute([(string) $n]);
	}

	/**
	 * The rating a tag is shown with: its own rating plus what its profile tags add (count / system maximum, in steps
	 * of half a star, rounded down: 2 of 3 = half a star, 1 of 3 = nothing yet), held to 3 stars. A tag without a
	 * rating of its own counts as 0; null when there is nothing to show.
	 */
	private static function finalRating(?float $ownRating, array $profileIds, int $max): ?float {
		$added = floor(count($profileIds) / $max * 2) / 2;
		if ($ownRating === null && $added == 0) {
			return null;
		}
		return (float) min(self::MAX_STARS, ($ownRating ?? 0) + $added);
	}

	/** A tag's own rating, 0.5 to 3 stars in half steps; null (or empty / 0) = not rated. */
	public static function setRating(int $id, $value): void {
		self::termRow($id);
		$value = is_string($value) ? trim($value) : $value;
		$n = null;
		if ($value !== null && $value !== '' && !(is_numeric($value) && (float) $value == 0)) {
			$n = is_numeric($value) ? (float) $value : false;
			if ($n === false || $n < 0.5 || $n > self::MAX_STARS || fmod($n * 2, 1) != 0) {
				throw new ApiException('The rating must be 0.5 to ' . self::MAX_STARS . ' stars in half steps (or empty).');
			}
			$n = $n == floor($n) ? (int) $n : $n;
		}
		Db::pdo()->prepare('UPDATE term SET rating = ? WHERE id = ?')->execute([$n, $id]);
	}

	public static function deleteTerm(int $id): void {
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM media_term WHERE term_id = ?')->execute([$id]);
			Profiles::forgetTerms([$id]); // profile, custom field values, list membership
			self::forgetBindings([$id]);
			self::forgetProfileTags([$id]);
			self::forgetCornerTags([$id]);
			self::forgetInfo4Tags([$id]);
			self::forgetInfo5Tags([$id]);
			$pdo->prepare('DELETE FROM term WHERE id = ?')->execute([$id]);
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
	}

	// ---- moving and merging terms ----

	/** @return array{id:int, category_id:int, name:string} */
	private static function termRow(int $id): array {
		$stmt = Db::pdo()->prepare('SELECT id, category_id, name FROM term WHERE id = ?');
		$stmt->execute([$id]);
		$row = $stmt->fetch();
		if ($row === false) {
			throw new ApiException('That term no longer exists.', 404);
		}
		return ['id' => (int) $row['id'], 'category_id' => (int) $row['category_id'], 'name' => $row['name']];
	}

	/**
	 * Moves terms to another category. Their files, and for actors the profile / photo / lists, go with them.
	 * If the destination already has a term with the same name that is a conflict: without $mergeConflicts nothing is
	 * changed and a 409 lists the names; with it each conflicting term is merged INTO the existing one instead.
	 * @param int[] $termIds
	 * @return array{moved:int, merged:int}
	 */
	public static function moveTerms(array $termIds, int $categoryId, bool $mergeConflicts = false): array {
		$pdo = Db::pdo();
		$exists = $pdo->prepare('SELECT name FROM category WHERE id = ?');
		$exists->execute([$categoryId]);
		if ($exists->fetchColumn() === false) {
			throw new ApiException('That category no longer exists.', 404);
		}
		$todo = [];
		foreach (array_values(array_unique(array_filter(array_map('intval', $termIds), fn($i) => $i > 0))) as $id) {
			$row = self::termRow($id);
			if ($row['category_id'] !== $categoryId) {
				$todo[] = $row;
			}
		}
		if (!$todo) {
			return ['moved' => 0, 'merged' => 0];
		}

		$findInDest = $pdo->prepare('SELECT id FROM term WHERE category_id = ? AND name = ?');
		$conflicts = [];
		$seen = [];
		foreach ($todo as $row) { // a name that is already there, or that two of the moving terms share
			$findInDest->execute([$categoryId, $row['name']]);
			$key = mb_strtolower($row['name'], 'UTF-8');
			if ($findInDest->fetchColumn() !== false || isset($seen[$key])) {
				$conflicts[] = $row['name'];
			}
			$findInDest->closeCursor();
			$seen[$key] = true;
		}
		if ($conflicts && !$mergeConflicts) {
			throw new ApiException('Already in that category: ' . implode(', ', array_map(fn($n) => '"' . $n . '"', $conflicts)) . '.', 409, ['conflicts' => $conflicts]);
		}

		$moved = 0;
		$merged = 0;
		$photos = [];
		$targets = [];
		$pdo->beginTransaction();
		try {
			$move = $pdo->prepare('UPDATE term SET category_id = ? WHERE id = ?');
			foreach ($todo as $row) {
				$findInDest->execute([$categoryId, $row['name']]);
				$existing = $findInDest->fetchColumn();
				$findInDest->closeCursor();
				if ($existing !== false) {
					self::absorb((int) $existing, $row['id'], $photos);
					$targets[] = (int) $existing;
					$merged++;
				} else {
					$move->execute([$categoryId, $row['id']]);
					$moved++;
				}
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		foreach ($photos as $photo) {
			Profiles::deletePhotoFile($photo);
		}
		foreach ($targets as $id) {
			self::applyBindings($id);
		}
		return ['moved' => $moved, 'merged' => $merged];
	}

	/**
	 * Merges terms of ONE category into $targetId: the target keeps its name and identity and gains every file (and, for
	 * actors, the profile details, custom fields and list memberships) of the others, which are then removed. Files are untouched.
	 * @param int[] $sourceIds
	 * @return array{merged:int, files_gained:int}
	 */
	public static function mergeTerms(int $targetId, array $sourceIds): array {
		$target = self::termRow($targetId);
		$sources = array_values(array_unique(array_filter(array_map('intval', $sourceIds), fn($i) => $i > 0 && $i !== $targetId)));
		if (!$sources) {
			throw new ApiException('Pick at least one other term to merge into it.');
		}
		foreach ($sources as $id) {
			if (self::termRow($id)['category_id'] !== $target['category_id']) {
				throw new ApiException('Only terms of the same category can be merged. Move them into one category first.');
			}
		}
		$pdo = Db::pdo();
		$photos = [];
		$gained = 0;
		$pdo->beginTransaction();
		try {
			foreach ($sources as $id) {
				$gained += self::absorb($targetId, $id, $photos);
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		foreach ($photos as $photo) {
			Profiles::deletePhotoFile($photo);
		}
		self::applyBindings($targetId);
		return ['merged' => count($sources), 'files_gained' => $gained];
	}

	/**
	 * Folds term $sourceId into $targetId and deletes it (inside the caller's transaction). Photo files that became unused
	 * are added to $photos, to be deleted after the commit.
	 * @return int how many files gained the target term
	 */
	private static function absorb(int $targetId, int $sourceId, array &$photos): int {
		$pdo = Db::pdo();
		$have = $pdo->prepare('SELECT media_id FROM media_term WHERE term_id = ?');
		$have->execute([$targetId]);
		$already = array_flip(array_map('intval', $have->fetchAll(PDO::FETCH_COLUMN)));
		$src = $pdo->prepare('SELECT media_id FROM media_term WHERE term_id = ?');
		$src->execute([$sourceId]);
		$ins = $pdo->prepare('INSERT INTO media_term (media_id, term_id) VALUES (?, ?)');
		$gained = 0;
		foreach (array_map('intval', $src->fetchAll(PDO::FETCH_COLUMN)) as $mediaId) {
			if (!isset($already[$mediaId])) {
				$ins->execute([$mediaId, $targetId]);
				$gained++;
			}
		}
		$pdo->prepare('DELETE FROM media_term WHERE term_id = ?')->execute([$sourceId]);
		// the target takes over the source's bindings, in both directions
		$all = self::bindings();
		$mine = array_diff(array_merge($all[$targetId] ?? [], $all[$sourceId] ?? []), [$targetId, $sourceId]);
		$parents = [];
		foreach ($all as $parent => $children) {
			if ($parent !== $targetId && $parent !== $sourceId && array_intersect([$targetId, $sourceId], $children)) {
				$parents[] = $parent;
			}
		}
		$order = $pdo->prepare('SELECT sort_order FROM term WHERE id = ?');
		$order->execute([$sourceId]);
		if (($inherited = $order->fetchColumn()) !== null && $inherited !== false) { // the survivor keeps its own number, else takes the merged one's
			$pdo->prepare('UPDATE term SET sort_order = ? WHERE id = ? AND sort_order IS NULL')->execute([(int) $inherited, $targetId]);
		}
		$stars = $pdo->prepare('SELECT rating FROM term WHERE id = ?');
		$stars->execute([$sourceId]);
		if (($inheritedStars = $stars->fetchColumn()) !== null && $inheritedStars !== false) { // like the sort order: the survivor's own rating wins
			$pdo->prepare('UPDATE term SET rating = ? WHERE id = ? AND rating IS NULL')->execute([$inheritedStars, $targetId]);
		}
		// marked frames move to the survivor, without doubling up
		$pdo->prepare('DELETE FROM frame_tag WHERE term_id = ? AND EXISTS (SELECT 1 FROM (SELECT media_id, time_sec FROM frame_tag WHERE term_id = ?) k WHERE k.media_id = frame_tag.media_id AND k.time_sec = frame_tag.time_sec)')
			->execute([$sourceId, $targetId]);
		$pdo->prepare('UPDATE frame_tag SET term_id = ? WHERE term_id = ?')->execute([$targetId, $sourceId]);
		self::forgetBindings([$sourceId]);
		$pdo->prepare('DELETE FROM term_binding WHERE term_id = ? OR bound_term_id = ?')->execute([$targetId, $targetId]);
		$bind = $pdo->prepare('INSERT INTO term_binding (term_id, bound_term_id) VALUES (?, ?)');
		foreach (array_unique($mine) as $child) {
			$bind->execute([$targetId, $child]);
		}
		foreach ($parents as $parent) {
			$bind->execute([$parent, $targetId]);
		}
		self::mergeProfileTags($targetId, $sourceId);
		self::mergeCornerTags($targetId, $sourceId);
		self::mergeInfo4Tags($targetId, $sourceId);
		self::mergeInfo5Tags($targetId, $sourceId);
		$photo = Profiles::mergeInto($targetId, $sourceId);
		if ($photo !== null) {
			$photos[] = $photo;
		}
		$pdo->prepare('DELETE FROM term WHERE id = ?')->execute([$sourceId]);
		return $gained;
	}
	// ---- bound terms: adding a term to a file also adds the terms bound to it ----

	/** @return array<int, int[]> term id => ids of the terms bound directly to it */
	public static function bindings(): array {
		$out = [];
		foreach (Db::pdo()->query('SELECT term_id, bound_term_id FROM term_binding ORDER BY term_id, bound_term_id')->fetchAll() as $r) {
			$out[(int) $r['term_id']][] = (int) $r['bound_term_id'];
		}
		return $out;
	}

	/** The kinds of tag that follow a tag onto files: bound, corner ("Tag card info II"), info IV and info V tags. @return array<int, int[]> */
	private static function followers(): array {
		$out = self::bindings();
		foreach ([self::cornerTags(), self::info4Tags(), self::info5Tags()] as $more) {
			foreach ($more as $term => $ids) {
				$out[$term] = array_values(array_unique(array_merge($out[$term] ?? [], $ids)));
			}
		}
		return $out;
	}

	/** These terms plus everything bound to them, following chains (A > B > C). Loops are harmless. */
	private static function withBound(array $termIds, array $bindings): array {
		$seen = array_fill_keys($termIds, true);
		$todo = $termIds;
		while ($todo) {
			foreach ($bindings[array_pop($todo)] ?? [] as $child) {
				if (!isset($seen[$child])) {
					$seen[$child] = true;
					$todo[] = $child;
				}
			}
		}
		return array_keys($seen);
	}

	/**
	 * Sets which terms are bound to $termId (replacing what was there). Files that already have the term get
	 * the newly bound ones straight away. Unbinding leaves the tags that files already have.
	 * @param int[] $boundIds
	 * @return array{files:int} how many files gained at least one tag
	 */
	public static function setBindings(int $termId, array $boundIds): array {
		self::termRow($termId);
		$boundIds = array_values(array_diff(self::existing('term', $boundIds), [$termId]));
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM term_binding WHERE term_id = ?')->execute([$termId]);
			$ins = $pdo->prepare('INSERT INTO term_binding (term_id, bound_term_id) VALUES (?, ?)');
			foreach ($boundIds as $id) {
				$ins->execute([$termId, $id]);
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		return ['files' => self::applyBindings($termId)];
	}

	/** Gives every file that has $termId the terms bound to it. @return int how many files gained something */
	private static function applyBindings(int $termId): int {
		$add = array_values(array_diff(self::withBound([$termId], self::followers()), [$termId]));
		if (!$add) {
			return 0;
		}
		$stmt = Db::pdo()->prepare('SELECT media_id FROM media_term WHERE term_id = ?');
		$stmt->execute([$termId]);
		$mediaIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		if (!$mediaIds) {
			return 0;
		}
		$before = self::forMedia($mediaIds);
		$gained = 0;
		foreach ($mediaIds as $m) {
			if (array_diff($add, array_column($before[$m] ?? [], 'id'))) {
				$gained++;
			}
		}
		self::assign($mediaIds, $add);
		return $gained;
	}

	private static function forgetBindings(array $termIds): void {
		$stmt = Db::pdo()->prepare('DELETE FROM term_binding WHERE term_id = ? OR bound_term_id = ?');
		foreach ($termIds as $id) {
			$stmt->execute([(int) $id, (int) $id]);
		}
	}

	// ---- profile tags: shown on a tag's card, never added to files ----

	/** @return array<int, int[]> term id => ids of its profile tags */
	public static function profileTags(): array {
		$out = [];
		foreach (Db::pdo()->query('SELECT term_id, profile_term_id FROM term_profile_tag ORDER BY term_id, profile_term_id')->fetchAll() as $r) {
			$out[(int) $r['term_id']][] = (int) $r['profile_term_id'];
		}
		return $out;
	}

	/** Sets the profile tags of $termId (replacing what was there). Files are not touched. @param int[] $ids */
	public static function setProfileTags(int $termId, array $ids): void {
		self::termRow($termId);
		$ids = array_values(array_diff(self::existing('term', $ids), [$termId]));
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM term_profile_tag WHERE term_id = ?')->execute([$termId]);
			$ins = $pdo->prepare('INSERT INTO term_profile_tag (term_id, profile_term_id) VALUES (?, ?)');
			foreach ($ids as $id) {
				$ins->execute([$termId, $id]);
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
	}

	private static function forgetProfileTags(array $termIds): void {
		$stmt = Db::pdo()->prepare('DELETE FROM term_profile_tag WHERE term_id = ? OR profile_term_id = ?');
		foreach ($termIds as $id) {
			$stmt->execute([(int) $id, (int) $id]);
		}
	}

	/** The surviving term takes over the merged one's profile tags, and stands in for it on other cards. */
	private static function mergeProfileTags(int $targetId, int $sourceId): void {
		$before = self::profileTags();
		$pairs = [];
		foreach ($before as $term => $list) {
			foreach ($list as $profile) {
				if ($term !== $sourceId && $profile !== $sourceId) {
					continue;
				}
				$a = $term === $sourceId ? $targetId : $term;
				$b = $profile === $sourceId ? $targetId : $profile;
				if ($a !== $b && !in_array($b, $before[$a] ?? [], true)) {
					$pairs[$a . '-' . $b] = [$a, $b];
				}
			}
		}
		self::forgetProfileTags([$sourceId]);
		$ins = Db::pdo()->prepare('INSERT INTO term_profile_tag (term_id, profile_term_id) VALUES (?, ?)');
		foreach ($pairs as [$a, $b]) {
			$ins->execute([$a, $b]);
		}
	}

	// ---- Tag card info IV tags: shown down the top right of a tag's card; like bound tags they are added to files with it ----

	/** @return array<int, int[]> term id => ids of its info IV tags */
	public static function info4Tags(): array {
		$out = [];
		foreach (Db::pdo()->query('SELECT term_id, info4_term_id FROM term_info4_tag ORDER BY term_id, info4_term_id')->fetchAll() as $r) {
			$out[(int) $r['term_id']][] = (int) $r['info4_term_id'];
		}
		return $out;
	}

	/**
	 * Sets the info IV tags of $termId (replacing what was there). Files that already have the tag get the new ones
	 * straight away; removing one leaves what files already have.
	 * @param int[] $ids
	 * @return array{files:int}
	 */
	public static function setInfo4Tags(int $termId, array $ids): array {
		self::termRow($termId);
		$ids = array_values(array_diff(self::existing('term', $ids), [$termId]));
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM term_info4_tag WHERE term_id = ?')->execute([$termId]);
			$ins = $pdo->prepare('INSERT INTO term_info4_tag (term_id, info4_term_id) VALUES (?, ?)');
			foreach ($ids as $id) {
				$ins->execute([$termId, $id]);
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		return ['files' => self::applyBindings($termId)];
	}

	private static function forgetInfo4Tags(array $termIds): void {
		$stmt = Db::pdo()->prepare('DELETE FROM term_info4_tag WHERE term_id = ? OR info4_term_id = ?');
		foreach ($termIds as $id) {
			$stmt->execute([(int) $id, (int) $id]);
		}
	}

	/** The surviving term takes over the merged one's info IV tags, and stands in for it on other cards. */
	private static function mergeInfo4Tags(int $targetId, int $sourceId): void {
		$before = self::info4Tags();
		$pairs = [];
		foreach ($before as $term => $list) {
			foreach ($list as $info4) {
				if ($term !== $sourceId && $info4 !== $sourceId) {
					continue;
				}
				$a = $term === $sourceId ? $targetId : $term;
				$b = $info4 === $sourceId ? $targetId : $info4;
				if ($a !== $b && !in_array($b, $before[$a] ?? [], true)) {
					$pairs[$a . '-' . $b] = [$a, $b];
				}
			}
		}
		self::forgetInfo4Tags([$sourceId]);
		$ins = Db::pdo()->prepare('INSERT INTO term_info4_tag (term_id, info4_term_id) VALUES (?, ?)');
		foreach ($pairs as [$a, $b]) {
			$ins->execute([$a, $b]);
		}
	}

	// ---- Tag card info V tags: shown down the top right of a tag's card; like bound tags they are added to files with it ----

	/** @return array<int, int[]> term id => ids of its info V tags */
	public static function info5Tags(): array {
		$out = [];
		foreach (Db::pdo()->query('SELECT term_id, info5_term_id FROM term_info5_tag ORDER BY term_id, info5_term_id')->fetchAll() as $r) {
			$out[(int) $r['term_id']][] = (int) $r['info5_term_id'];
		}
		return $out;
	}

	/**
	 * Sets the info V tags of $termId (replacing what was there). Files that already have the tag get the new ones
	 * straight away; removing one leaves what files already have.
	 * @param int[] $ids
	 * @return array{files:int}
	 */
	public static function setInfo5Tags(int $termId, array $ids): array {
		self::termRow($termId);
		$ids = array_values(array_diff(self::existing('term', $ids), [$termId]));
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM term_info5_tag WHERE term_id = ?')->execute([$termId]);
			$ins = $pdo->prepare('INSERT INTO term_info5_tag (term_id, info5_term_id) VALUES (?, ?)');
			foreach ($ids as $id) {
				$ins->execute([$termId, $id]);
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		return ['files' => self::applyBindings($termId)];
	}

	private static function forgetInfo5Tags(array $termIds): void {
		$stmt = Db::pdo()->prepare('DELETE FROM term_info5_tag WHERE term_id = ? OR info5_term_id = ?');
		foreach ($termIds as $id) {
			$stmt->execute([(int) $id, (int) $id]);
		}
	}

	/** The surviving term takes over the merged one's info V tags, and stands in for it on other cards. */
	private static function mergeInfo5Tags(int $targetId, int $sourceId): void {
		$before = self::info5Tags();
		$pairs = [];
		foreach ($before as $term => $list) {
			foreach ($list as $info5) {
				if ($term !== $sourceId && $info5 !== $sourceId) {
					continue;
				}
				$a = $term === $sourceId ? $targetId : $term;
				$b = $info5 === $sourceId ? $targetId : $info5;
				if ($a !== $b && !in_array($b, $before[$a] ?? [], true)) {
					$pairs[$a . '-' . $b] = [$a, $b];
				}
			}
		}
		self::forgetInfo5Tags([$sourceId]);
		$ins = Db::pdo()->prepare('INSERT INTO term_info5_tag (term_id, info5_term_id) VALUES (?, ?)');
		foreach ($pairs as [$a, $b]) {
			$ins->execute([$a, $b]);
		}
	}

	// ---- corner tags ("Tag card info II"): shown on a tag's card; like bound tags they are added to files with it ----

	/** @return array<int, int[]> term id => ids of its corner tags */
	public static function cornerTags(): array {
		$out = [];
		foreach (Db::pdo()->query('SELECT term_id, corner_term_id FROM term_corner_tag ORDER BY term_id, corner_term_id')->fetchAll() as $r) {
			$out[(int) $r['term_id']][] = (int) $r['corner_term_id'];
		}
		return $out;
	}

	/**
	 * Sets the corner tags of $termId (replacing what was there). Files that already have the tag get the new ones
	 * straight away; removing a corner tag leaves what files already have.
	 * @param int[] $ids
	 * @return array{files:int} how many files gained at least one tag
	 */
	public static function setCornerTags(int $termId, array $ids): array {
		self::termRow($termId);
		$ids = array_values(array_diff(self::existing('term', $ids), [$termId]));
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM term_corner_tag WHERE term_id = ?')->execute([$termId]);
			$ins = $pdo->prepare('INSERT INTO term_corner_tag (term_id, corner_term_id) VALUES (?, ?)');
			foreach ($ids as $id) {
				$ins->execute([$termId, $id]);
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		return ['files' => self::applyBindings($termId)];
	}

	private static function forgetCornerTags(array $termIds): void {
		$stmt = Db::pdo()->prepare('DELETE FROM term_corner_tag WHERE term_id = ? OR corner_term_id = ?');
		foreach ($termIds as $id) {
			$stmt->execute([(int) $id, (int) $id]);
		}
	}

	/** The surviving term takes over the merged one's corner tags, and stands in for it on other cards. */
	private static function mergeCornerTags(int $targetId, int $sourceId): void {
		$before = self::cornerTags();
		$pairs = [];
		foreach ($before as $term => $list) {
			foreach ($list as $corner) {
				if ($term !== $sourceId && $corner !== $sourceId) {
					continue;
				}
				$a = $term === $sourceId ? $targetId : $term;
				$b = $corner === $sourceId ? $targetId : $corner;
				if ($a !== $b && !in_array($b, $before[$a] ?? [], true)) {
					$pairs[$a . '-' . $b] = [$a, $b];
				}
			}
		}
		self::forgetCornerTags([$sourceId]);
		$ins = Db::pdo()->prepare('INSERT INTO term_corner_tag (term_id, corner_term_id) VALUES (?, ?)');
		foreach ($pairs as [$a, $b]) {
			$ins->execute([$a, $b]);
		}
	}

	// ---- media <-> term links ----

	/** Apply these terms, and the terms bound to them, to these media (already-linked pairs are left alone). */
	public static function assign(array $mediaIds, array $termIds): void {
		$mediaIds = self::existing('media', $mediaIds);
		$termIds = self::existing('term', $termIds);
		if (!$mediaIds || !$termIds) {
			return;
		}
		$termIds = self::withBound($termIds, self::followers());
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$ins = $pdo->prepare('INSERT INTO media_term (media_id, term_id) VALUES (?, ?)');
			foreach ($termIds as $termId) {
				foreach (array_chunk($mediaIds, self::CHUNK) as $chunk) {
					$have = $pdo->prepare('SELECT media_id FROM media_term WHERE term_id = ? AND media_id IN (' . Db::placeholders(count($chunk)) . ')');
					$have->execute(array_merge([$termId], $chunk));
					$already = array_flip(array_map('intval', $have->fetchAll(PDO::FETCH_COLUMN)));
					foreach ($chunk as $mediaId) {
						if (!isset($already[$mediaId])) {
							$ins->execute([$mediaId, $termId]);
						}
					}
				}
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
	}

	/**
	 * Same as assign(), but terms are given by name per category and created on the fly.
	 * @param array $named category id => list of term names
	 */
	public static function assignNamed(array $mediaIds, array $named): void {
		$termIds = [];
		foreach ($named as $categoryId => $names) {
			foreach ((array) $names as $name) {
				if (trim((string) $name) === '') {
					continue;
				}
				$termIds[] = self::ensureTerm((int) $categoryId, $name);
			}
		}
		self::assign($mediaIds, array_values(array_unique($termIds)));
	}

	/**
	 * Removes these terms from these media, together with the terms bound to them - except a bound term that
	 * another tag still on the file is also bound to.
	 */
	public static function unassign(array $mediaIds, array $termIds): void {
		$mediaIds = array_values(array_unique(array_map('intval', $mediaIds)));
		$termIds = array_values(array_unique(array_map('intval', $termIds)));
		if (!$mediaIds || !$termIds) {
			return;
		}
		$bindings = self::followers();
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$del = $pdo->prepare('DELETE FROM media_term WHERE media_id = ? AND term_id = ?');
			foreach (array_chunk($mediaIds, self::CHUNK) as $chunk) {
				foreach (self::forMedia($chunk) as $mediaId => $terms) {
					$has = array_column($terms, 'id');
					$removing = array_values(array_intersect($termIds, $has));
					if (!$removing) {
						continue; // this file never had them: leave its other tags alone
					}
					$dependants = array_diff(self::withBound($removing, $bindings), $termIds);
					$others = array_values(array_diff($has, $termIds, $dependants));
					$stillWanted = self::withBound($others, $bindings);
					foreach (array_merge($removing, array_intersect(array_diff($dependants, $stillWanted), $has)) as $termId) {
						$del->execute([$mediaId, $termId]);
						$pdo->prepare('DELETE FROM frame_tag WHERE media_id = ? AND term_id = ?')->execute([$mediaId, $termId]);
					}
				}
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
	}

	/**
	 * @param int[] $mediaIds
	 * @return array media id => list of ['id', 'name', 'category_id']
	 */
	public static function forMedia(array $mediaIds): array {
		$out = [];
		foreach (array_chunk(array_values(array_map('intval', $mediaIds)), self::CHUNK) as $chunk) {
			$stmt = Db::pdo()->prepare(
				'SELECT mt.media_id, t.id, t.name, t.category_id
				 FROM media_term mt JOIN term t ON t.id = mt.term_id
				 WHERE mt.media_id IN (' . Db::placeholders(count($chunk)) . ')
				 ORDER BY t.name'
			);
			$stmt->execute($chunk);
			foreach ($stmt->fetchAll() as $r) {
				$out[(int) $r['media_id']][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'category_id' => (int) $r['category_id']];
			}
		}
		return $out;
	}

	/** Keeps only ids that exist in $table ('media' or 'term'). */
	private static function existing(string $table, array $ids): array {
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
		$found = [];
		foreach (array_chunk($ids, self::CHUNK) as $chunk) {
			$stmt = Db::pdo()->prepare("SELECT id FROM $table WHERE id IN (" . Db::placeholders(count($chunk)) . ')');
			$stmt->execute($chunk);
			foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
				$found[] = (int) $id;
			}
		}
		return $found;
	}
}
