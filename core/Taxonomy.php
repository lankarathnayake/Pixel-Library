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
		$cats = $pdo->query('SELECT id, name FROM category ORDER BY id')->fetchAll(); // creation order
		$terms = $pdo->query(
			'SELECT t.id, t.category_id, t.name, p.photo, p.full_name, COUNT(mt.media_id) AS cnt
			 FROM term t LEFT JOIN media_term mt ON mt.term_id = t.id LEFT JOIN actor_profile p ON p.term_id = t.id
			 GROUP BY t.id, t.category_id, t.name, p.photo, p.full_name
			 ORDER BY t.name'
		)->fetchAll();

		$bound = self::bindings();
		$byCat = [];
		foreach ($terms as $t) {
			$byCat[(int) $t['category_id']][] = ['id' => (int) $t['id'], 'name' => $t['name'], 'count' => (int) $t['cnt'], 'photo' => $t['photo'], 'full_name' => $t['full_name'], 'bound' => $bound[(int) $t['id']] ?? []];
		}
		$out = [];
		foreach ($cats as $c) {
			$out[] = ['id' => (int) $c['id'], 'name' => $c['name'], 'terms' => $byCat[(int) $c['id']] ?? []];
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

	/** Deletes the category, its terms, and those terms' links to media (media files themselves are untouched). */
	public static function deleteCategory(int $id): void {
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$ids = $pdo->prepare('SELECT id FROM term WHERE category_id = ?');
			$ids->execute([$id]);
			$termIds = $ids->fetchAll(PDO::FETCH_COLUMN);
			Actors::forgetTerms($termIds);
			self::forgetBindings($termIds);
			$pdo->prepare('DELETE FROM media_term WHERE term_id IN (SELECT id FROM term WHERE category_id = ?)')->execute([$id]);
			$pdo->prepare('DELETE FROM term WHERE category_id = ?')->execute([$id]);
			$pdo->prepare('DELETE FROM category WHERE id = ?')->execute([$id]);
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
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

	public static function deleteTerm(int $id): void {
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM media_term WHERE term_id = ?')->execute([$id]);
			Actors::forgetTerms([$id]); // profile, custom field values, list membership
			self::forgetBindings([$id]);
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
			Actors::deletePhotoFile($photo);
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
			Actors::deletePhotoFile($photo);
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
		self::forgetBindings([$sourceId]);
		$pdo->prepare('DELETE FROM term_binding WHERE term_id = ? OR bound_term_id = ?')->execute([$targetId, $targetId]);
		$bind = $pdo->prepare('INSERT INTO term_binding (term_id, bound_term_id) VALUES (?, ?)');
		foreach (array_unique($mine) as $child) {
			$bind->execute([$targetId, $child]);
		}
		foreach ($parents as $parent) {
			$bind->execute([$parent, $targetId]);
		}
		$photo = Actors::mergeInto($targetId, $sourceId);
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
		$add = array_values(array_diff(self::withBound([$termId], self::bindings()), [$termId]));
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

	// ---- media <-> term links ----

	/** Apply these terms, and the terms bound to them, to these media (already-linked pairs are left alone). */
	public static function assign(array $mediaIds, array $termIds): void {
		$mediaIds = self::existing('media', $mediaIds);
		$termIds = self::existing('term', $termIds);
		if (!$mediaIds || !$termIds) {
			return;
		}
		$termIds = self::withBound($termIds, self::bindings());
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
		$bindings = self::bindings();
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
