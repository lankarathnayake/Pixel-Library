<?php

/**
 * Actor profiles. An "actor" is a term (an entry of a category such as Actors); its profile adds a photo, notes and
 * values for the custom text fields you define.
 * Tags themselves (name, files tagged) stay in Taxonomy; this class only holds the extra information.
 * All SQL is plain (no ON DUPLICATE KEY etc.) and deletes are explicit, so it stays portable.
 */
class Profiles {

	private const CHUNK = 500;
	private const MAX_FIELDS = 50;

	private const SORTS = [
		'name_asc'    => 't.name ASC',
		'name_desc'   => 't.name DESC',
		'files_desc'  => 'files DESC, t.name ASC',
		'files_asc'   => 'files ASC, t.name ASC',
		'added_desc'  => 't.id DESC',
		'added_asc'   => 't.id ASC',
	];

	// ---------------------------------------------------------------- reading

	/** Everything the page needs to start: categories (+ which one is "the" actors category) and fields. */
	public static function meta(): array {
		$pdo = Db::pdo();
		$cats = $pdo->query('SELECT id, name FROM category ORDER BY id')->fetchAll();
		$default = null;
		foreach ($cats as $c) {
			if (mb_strtolower($c['name'], 'UTF-8') === 'actors') {
				$default = (int) $c['id'];
			}
		}
		if ($default === null && $cats) {
			$default = (int) $cats[0]['id'];
		}
		return [
			'categories' => array_map(fn($c) => ['id' => (int) $c['id'], 'name' => $c['name']], $cats),
			'default_category' => $default,
			'fields' => self::fields(),
		];
	}

	/**
	 * @param array $f q (search words), sort
	 * @return array{actors: array, total: int, has_more: bool}
	 */
	public static function search(int $categoryId, array $f, int $offset = 0, int $limit = 60): array {
		$pdo = Db::pdo();
		$where = ['t.category_id = ?'];
		$args = [$categoryId];

		foreach (preg_split('/\s+/', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $word) {
			$like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word) . '%';
			$where[] = "(t.name LIKE ? ESCAPE '!' OR p.notes LIKE ? ESCAPE '!'
				OR EXISTS (SELECT 1 FROM actor_field_value v JOIN field_def d ON d.id = v.field_id
					WHERE v.term_id = t.id AND (d.category_id IS NULL OR d.category_id = t.category_id) AND v.value LIKE ? ESCAPE '!'))";
			array_push($args, $like, $like, $like);
		}
		$whereSql = 'WHERE ' . implode(' AND ', $where);
		$order = self::SORTS[$f['sort'] ?? ''] ?? self::SORTS['name_asc'];
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);
		$from = 'FROM term t LEFT JOIN actor_profile p ON p.term_id = t.id';

		$count = $pdo->prepare("SELECT COUNT(*) $from $whereSql");
		$count->execute($args);
		$total = (int) $count->fetchColumn();

		$stmt = $pdo->prepare(
			"SELECT t.id, t.name, p.photo,
			        (SELECT COUNT(*) FROM media_term x WHERE x.term_id = t.id) AS files,
			        (SELECT COUNT(*) FROM term_binding b WHERE b.term_id = t.id) AS bound,
			        (SELECT COUNT(*) FROM term_corner_tag c WHERE c.term_id = t.id) AS corner,
			        (SELECT COUNT(*) FROM term_info4_tag i WHERE i.term_id = t.id) AS info4,
			        (SELECT COUNT(*) FROM term_info5_tag j WHERE j.term_id = t.id) AS info5
			 $from $whereSql ORDER BY $order LIMIT $limit OFFSET $offset"
		);
		$stmt->execute($args);
		$rows = $stmt->fetchAll();

		$actors = array_map(fn($r) => [
			'id' => (int) $r['id'],
			'name' => $r['name'],
			'photo' => $r['photo'],
			'files' => (int) $r['files'],
			'bound' => (int) $r['bound'],
			'corner' => (int) $r['corner'],
			'info4' => (int) $r['info4'],
			'info5' => (int) $r['info5'],
		], $rows);

		return ['actors' => $actors, 'total' => $total, 'has_more' => $offset + count($actors) < $total];
	}

	/** One actor's full profile, or null if there is no such term. */
	public static function profile(int $termId): ?array {
		$pdo = Db::pdo();
		$stmt = $pdo->prepare(
			'SELECT t.id, t.name, t.category_id, c.name AS category, p.notes, p.photo,
			        (SELECT COUNT(*) FROM media_term x WHERE x.term_id = t.id) AS files
			 FROM term t JOIN category c ON c.id = t.category_id LEFT JOIN actor_profile p ON p.term_id = t.id
			 WHERE t.id = ?'
		);
		$stmt->execute([$termId]);
		$r = $stmt->fetch();
		if ($r === false) {
			return null;
		}
		$vals = $pdo->prepare('SELECT field_id, value FROM actor_field_value WHERE term_id = ?');
		$vals->execute([$termId]);
		$byField = [];
		foreach ($vals->fetchAll() as $v) {
			$byField[(int) $v['field_id']] = $v['value'];
		}
		$fields = array_map(fn($d) => $d + ['value' => $byField[$d['id']] ?? ''], self::fields((int) $r['category_id']));

		return [
			'id' => (int) $r['id'],
			'name' => $r['name'],
			'category_id' => (int) $r['category_id'],
			'category' => $r['category'],
			'notes' => $r['notes'],
			'photo' => $r['photo'],
			'files' => (int) $r['files'],
			'fields' => $fields,
		];
	}

	// ---------------------------------------------------------------- writing profiles

	/**
	 * Creates actors (terms) in a category from a list of names. Names that already exist are reported, not duplicated.
	 * @param string[] $names
	 * @return array{created: int[], existing: int[]}
	 */
	public static function create(int $categoryId, array $names): array {
		$created = [];
		$existing = [];
		$pdo = Db::pdo();
		$find = $pdo->prepare('SELECT id FROM term WHERE category_id = ? AND name = ?');
		foreach (array_slice($names, 0, 200) as $raw) {
			if (trim((string) $raw) === '') {
				continue;
			}
			$name = Taxonomy::cleanName($raw);
			$find->execute([$categoryId, $name]);
			$was = $find->fetchColumn();
			$id = Taxonomy::ensureTerm($categoryId, $name);
			if ($was === false) {
				$created[] = $id;
			} elseif (!in_array($id, $existing, true)) {
				$existing[] = $id;
			}
		}
		return ['created' => $created, 'existing' => $existing];
	}

	/**
	 * Saves a profile: name (renames the tag), notes and custom field values. Only the keys present in $in are touched.
	 */
	public static function save(int $termId, array $in): array {
		if (self::profile($termId) === null) {
			throw new ApiException('That actor does not exist.', 404);
		}
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			if (array_key_exists('name', $in)) {
				Taxonomy::renameTerm($termId, $in['name']);
			}

			$cols = [];
			if (array_key_exists('notes', $in)) {
				$v = trim((string) $in['notes']);
				if (mb_strlen($v) > 5000) {
					throw new ApiException('Notes are too long (max 5,000 characters).');
				}
				$cols['notes'] = $v === '' ? null : $v;
			}
			if ($cols) {
				self::writeProfile($termId, $cols);
			}

			if (isset($in['fields']) && is_array($in['fields'])) {
				$defined = array_column(self::profile($termId)['fields'], 'id');
				foreach ($in['fields'] as $fieldId => $value) {
					if (!in_array((int) $fieldId, $defined, true)) {
						continue; // unknown / deleted field
					}
					$value = trim((string) $value);
					if (mb_strlen($value) > 2000) {
						throw new ApiException('A custom field value is too long (max 2,000 characters).');
					}
					self::writeFieldValue($termId, (int) $fieldId, $value);
				}
			}

			$pdo->commit();
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			throw $e;
		}
		return self::profile($termId);
	}

	/** Insert-or-update of the profile row (portable: look first). */
	private static function writeProfile(int $termId, array $cols): void {
		$pdo = Db::pdo();
		$has = $pdo->prepare('SELECT 1 FROM actor_profile WHERE term_id = ?');
		$has->execute([$termId]);
		if ($has->fetchColumn() === false) {
			$pdo->prepare('INSERT INTO actor_profile (term_id) VALUES (?)')->execute([$termId]);
		}
		foreach ($cols as $col => $value) { // $col comes from the fixed list above, never from the request
			$pdo->prepare("UPDATE actor_profile SET $col = ? WHERE term_id = ?")->execute([$value, $termId]);
		}
	}

	private static function writeFieldValue(int $termId, int $fieldId, string $value): void {
		$pdo = Db::pdo();
		$pdo->prepare('DELETE FROM actor_field_value WHERE term_id = ? AND field_id = ?')->execute([$termId, $fieldId]);
		if ($value !== '') {
			$pdo->prepare('INSERT INTO actor_field_value (term_id, field_id, value) VALUES (?, ?, ?)')->execute([$termId, $fieldId, $value]);
		}
	}

	/**
	 * Deletes actors: the tag is removed from every file (the files themselves are untouched) together with the profile.
	 * @param int[] $termIds
	 * @return array{deleted: int, files_untagged: int}
	 */
	public static function delete(array $termIds): array {
		$ids = array_values(array_unique(array_filter(array_map('intval', $termIds), fn($i) => $i > 0)));
		$pdo = Db::pdo();
		$deleted = 0;
		$untagged = 0;
		foreach ($ids as $id) {
			$c = $pdo->prepare('SELECT (SELECT COUNT(*) FROM media_term WHERE term_id = t.id) FROM term t WHERE t.id = ?');
			$c->execute([$id]);
			$n = $c->fetchColumn();
			if ($n === false) {
				continue;
			}
			Taxonomy::deleteTerm($id); // removes the tag from files + calls forgetTerms() for the profile data
			$untagged += (int) $n;
			$deleted++;
		}
		return ['deleted' => $deleted, 'files_untagged' => $untagged];
	}

	/** Removes all profile data of these terms. Called whenever a term or category is deleted, so nothing is left behind. */
	public static function forgetTerms(array $termIds): void {
		$pdo = Db::pdo();
		foreach (array_chunk(array_map('intval', $termIds), self::CHUNK) as $chunk) {
			$in = Db::placeholders(count($chunk));
			$photos = $pdo->prepare("SELECT photo FROM actor_profile WHERE photo IS NOT NULL AND term_id IN ($in)");
			$photos->execute($chunk);
			foreach ($photos->fetchAll(PDO::FETCH_COLUMN) as $name) {
				self::deletePhotoFile((string) $name);
			}
			foreach (['actor_profile', 'actor_field_value'] as $table) {
				$pdo->prepare("DELETE FROM $table WHERE term_id IN ($in)")->execute($chunk);
			}
		}
	}

	/**
	 * Folds everything that hangs off term $sourceId into term $targetId (used when two terms are merged): the photo and notes
	 * (the target's win; blanks are filled from the source, and notes that differ are kept together) and the custom field
	 * values the target does not have. Nothing is lost except values the target already has.
	 * Runs inside the caller's transaction; the source's rows are gone afterwards.
	 * @return string|null a photo file that is no longer used - delete it (deletePhotoFile) once the transaction has committed
	 */
	public static function mergeInto(int $targetId, int $sourceId): ?string {
		$pdo = Db::pdo();
		$blank = fn($v) => $v === null || trim((string) $v) === '';
		$unusedPhoto = null;

		$get = $pdo->prepare('SELECT notes, photo FROM actor_profile WHERE term_id = ?');
		$get->execute([$sourceId]);
		$src = $get->fetch();
		$get->closeCursor();
		$get->execute([$targetId]);
		$dst = $get->fetch();
		$get->closeCursor();
		if ($src !== false) {
			if ($dst === false) { // the target had no profile: the source's simply becomes the target's
				$pdo->prepare('UPDATE actor_profile SET term_id = ? WHERE term_id = ?')->execute([$targetId, $sourceId]);
			} else {
				$set = [];
				if ($blank($dst['photo']) && !$blank($src['photo'])) {
					$set['photo'] = $src['photo'];
				}
				if (!$blank($src['notes'])) {
					if ($blank($dst['notes'])) {
						$set['notes'] = $src['notes'];
					} elseif (trim($src['notes']) !== trim($dst['notes'])) {
						$set['notes'] = rtrim($dst['notes']) . "\n\n" . trim($src['notes']);
					}
				}
				if ($set) {
					self::writeProfile($targetId, $set);
				}
				$pdo->prepare('DELETE FROM actor_profile WHERE term_id = ?')->execute([$sourceId]);
				if (!$blank($src['photo']) && !isset($set['photo'])) {
					$unusedPhoto = (string) $src['photo'];
				}
			}
		}

		// custom fields: the target keeps its own values, gains the ones it lacked
		$have = $pdo->prepare('SELECT field_id FROM actor_field_value WHERE term_id = ?');
		$have->execute([$targetId]);
		$targetFields = array_flip(array_map('intval', $have->fetchAll(PDO::FETCH_COLUMN)));
		$vals = $pdo->prepare('SELECT field_id FROM actor_field_value WHERE term_id = ?');
		$vals->execute([$sourceId]);
		foreach (array_map('intval', $vals->fetchAll(PDO::FETCH_COLUMN)) as $fieldId) {
			if (!isset($targetFields[$fieldId])) {
				$pdo->prepare('UPDATE actor_field_value SET term_id = ? WHERE term_id = ? AND field_id = ?')->execute([$targetId, $sourceId, $fieldId]);
			}
		}
		$pdo->prepare('DELETE FROM actor_field_value WHERE term_id = ?')->execute([$sourceId]);

		return $unusedPhoto;
	}

	// ---------------------------------------------------------------- photo
	private const PHOTO_TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
	private const PHOTO_MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
	public const PHOTO_MAX_BYTES = 5 * 1024 * 1024;

	/**
	 * Stores an image file as the actor's photo (the old photo, if any, is deleted). The file's real content is checked
	 * (not its name): it must be a JPEG, PNG, GIF or WebP image of at most 5 MB. The stored name is generated, never taken
	 * from the client, and changes on every upload (so browsers never show a stale picture).
	 * @return string the stored file name
	 */
	public static function setPhoto(int $termId, string $path): string {
		if (self::profile($termId) === null) {
			throw new ApiException('That actor does not exist.', 404);
		}
		$name = self::storeImage($path);
		$old = self::profile($termId)['photo'];
		self::writeProfile($termId, ['photo' => $name]);
		if ($old) {
			self::deletePhotoFile($old);
		}
		return $name;
	}

	/** Checks an image file and copies it into PHOTOS_DIR under a generated name (used by actor photos and category pictures). */
	public static function storeImage(string $path): string {
		$size = @filesize($path);
		if ($size === false || $size <= 0) {
			throw new ApiException('That file is empty or unreadable.');
		}
		if ($size > self::PHOTO_MAX_BYTES) {
			throw new ApiException('The photo is too large (max 5 MB).');
		}
		$info = @getimagesize($path);
		$ext = $info ? (self::PHOTO_TYPES[$info[2]] ?? null) : null;
		if ($ext === null) {
			throw new ApiException('Photos must be JPG, PNG, GIF or WebP images.');
		}
		if (!is_dir(PHOTOS_DIR) && !@mkdir(PHOTOS_DIR, 0777, true) && !is_dir(PHOTOS_DIR)) {
			throw new ApiException('The photos folder cannot be created.', 500);
		}
		$name = bin2hex(random_bytes(6)) . '.' . $ext;
		if (!@copy($path, rtrim(PHOTOS_DIR, '/\\') . '/' . $name)) {
			throw new ApiException('The photo could not be saved (is the photos folder writable?).', 500);
		}
		return $name;
	}

	public static function removePhoto(int $termId): void {
		$p = self::profile($termId);
		if ($p === null) {
			throw new ApiException('That actor does not exist.', 404);
		}
		if ($p['photo']) {
			self::writeProfile($termId, ['photo' => null]);
			self::deletePhotoFile($p['photo']);
		}
	}

	/** Absolute path + MIME type of an actor's photo, or null. */
	public static function photoFile(int $termId): ?array {
		$stmt = Db::pdo()->prepare('SELECT photo FROM actor_profile WHERE term_id = ?');
		$stmt->execute([$termId]);
		return self::imageFile($stmt->fetchColumn());
	}

	/** Absolute path + MIME type of a stored image, or null. */
	public static function imageFile($name): ?array {
		if (!is_string($name) || !preg_match('/^[a-f0-9]{12}\.(jpg|png|gif|webp)$/', $name, $m)) { // only names we generated
			return null;
		}
		$path = rtrim(PHOTOS_DIR, '/\\') . '/' . $name;
		return is_file($path) ? ['path' => $path, 'mime' => self::PHOTO_MIME[$m[1]]] : null;
	}

	public static function deletePhotoFile(string $name): void {
		if (preg_match('/^[a-f0-9]{12}\.(jpg|png|gif|webp)$/', $name)) { // never delete anything else
			@unlink(rtrim(PHOTOS_DIR, '/\\') . '/' . $name);
			ImageThumbs::forgetTiny($name);
		}
	}

	// ---------------------------------------------------------------- custom fields

	/**
	 * The fields a category's profiles have (its own and the ones for every category), or all of them.
	 * @return array<int, array{id:int, name:string, is_long:bool, category_id:?int}>
	 */
	public static function fields(?int $categoryId = null): array {
		$stmt = Db::pdo()->prepare('SELECT id, name, is_long, category_id FROM field_def'
			. ($categoryId === null ? '' : ' WHERE category_id IS NULL OR category_id = ?') . ' ORDER BY id');
		$stmt->execute($categoryId === null ? [] : [$categoryId]);
		return array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'is_long' => (bool) $r['is_long'],
			'category_id' => $r['category_id'] === null ? null : (int) $r['category_id']], $stmt->fetchAll());
	}

	/** A name must be unique among the fields any one profile can show. */
	private static function checkFieldName(string $name, ?int $categoryId, int $exceptId = 0): void {
		$stmt = Db::pdo()->prepare('SELECT COUNT(*) FROM field_def WHERE name = ? AND id <> ?'
			. ($categoryId === null ? '' : ' AND (category_id IS NULL OR category_id = ?)'));
		$stmt->execute($categoryId === null ? [$name, $exceptId] : [$name, $exceptId, $categoryId]);
		if ($stmt->fetchColumn() > 0) {
			throw new ApiException('A field with that name already exists.', 409);
		}
	}

	private static function checkCategory(int $id): void {
		$stmt = Db::pdo()->prepare('SELECT COUNT(*) FROM category WHERE id = ?');
		$stmt->execute([$id]);
		if (!$stmt->fetchColumn()) {
			throw new ApiException('That category no longer exists.', 404);
		}
	}

	public static function addField($name, bool $isLong, ?int $categoryId = null): int {
		$name = Taxonomy::cleanName($name);
		if ($categoryId !== null) {
			self::checkCategory($categoryId);
		}
		if (count(self::fields($categoryId)) >= self::MAX_FIELDS) {
			throw new ApiException('At most ' . self::MAX_FIELDS . ' custom fields.');
		}
		self::checkFieldName($name, $categoryId);
		$pdo = Db::pdo();
		$pdo->prepare('INSERT INTO field_def (name, is_long, category_id) VALUES (?, ?, ?)')->execute([$name, $isLong ? 1 : 0, $categoryId]);
		return (int) $pdo->lastInsertId();
	}

	private static function fieldById(int $id): array {
		foreach (self::fields() as $f) {
			if ($f['id'] === $id) {
				return $f;
			}
		}
		throw new ApiException('That field no longer exists.', 404);
	}

	public static function renameField(int $id, $name): void {
		$name = Taxonomy::cleanName($name);
		self::checkFieldName($name, self::fieldById($id)['category_id'], $id);
		Db::pdo()->prepare('UPDATE field_def SET name = ? WHERE id = ?')->execute([$name, $id]);
	}

	/** Limits a field to one category. Values typed for other categories are kept but no longer shown. */
	public static function assignField(int $id, int $categoryId): void {
		self::checkCategory($categoryId);
		self::checkFieldName(self::fieldById($id)['name'], $categoryId, $id);
		Db::pdo()->prepare('UPDATE field_def SET category_id = ? WHERE id = ?')->execute([$categoryId, $id]);
	}

	/** Removes a category's own fields and what was typed into them (inside the caller's transaction). */
	public static function forgetCategoryFields(int $categoryId): void {
		$pdo = Db::pdo();
		$pdo->prepare('DELETE FROM actor_field_value WHERE field_id IN (SELECT id FROM field_def WHERE category_id = ?)')->execute([$categoryId]);
		$pdo->prepare('DELETE FROM field_def WHERE category_id = ?')->execute([$categoryId]);
	}

	/** Deletes the field and every actor's value for it. */
	public static function deleteField(int $id): void {
		$pdo = Db::pdo();
		$pdo->beginTransaction();
		try {
			$pdo->prepare('DELETE FROM actor_field_value WHERE field_id = ?')->execute([$id]);
			$pdo->prepare('DELETE FROM field_def WHERE id = ?')->execute([$id]);
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
	}
}
