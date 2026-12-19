<?php

/** Keywords that describe a file. Separate from tags: they show on the file only and are found by the search box. */
class Keywords {

	/** @return array<int, array{id:int, name:string}> */
	public static function forMedia(int $mediaId): array {
		$st = Db::pdo()->prepare('SELECT k.id, k.name FROM media_keyword mk JOIN keyword k ON k.id = mk.keyword_id WHERE mk.media_id = ? ORDER BY k.name');
		$st->execute([$mediaId]);
		return array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name']], $st->fetchAll());
	}

	/** Keywords in use that contain $q, the ones starting with it first. */
	public static function suggest(string $q, int $limit = 8): array {
		$q = trim($q);
		if ($q === '') {
			return [];
		}
		$like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
		$st = Db::pdo()->prepare(
			"SELECT k.name, COUNT(*) AS n FROM keyword k JOIN media_keyword mk ON mk.keyword_id = k.id WHERE k.name LIKE ? ESCAPE '!'
			 GROUP BY k.id, k.name ORDER BY CASE WHEN k.name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END, k.name LIMIT " . (int) $limit
		);
		$st->execute(['%' . $like . '%', $like . '%']);
		return array_map(fn($r) => ['name' => $r['name'], 'count' => (int) $r['n']], $st->fetchAll());
	}

	/** Adds keywords to a file; a comma inside a name separates two. A keyword that exists (any case) is reused. */
	public static function add(int $mediaId, array $names): void {
		$pdo = Db::pdo();
		if (Library::find($mediaId) === null) {
			throw new ApiException('That file is not in the library.', 404);
		}
		$clean = [];
		foreach ($names as $raw) {
			foreach (explode(',', (string) $raw) as $name) {
				if (trim($name) !== '') {
					$clean[] = Taxonomy::cleanName($name);
				}
			}
		}
		$find = $pdo->prepare('SELECT id FROM keyword WHERE name = ?');
		foreach ($clean as $name) {
			$find->execute([$name]);
			$id = $find->fetchColumn();
			if ($id === false) {
				$pdo->prepare('INSERT INTO keyword (name) VALUES (?)')->execute([$name]);
				$id = $pdo->lastInsertId();
			}
			self::link($mediaId, (int) $id);
		}
	}

	public static function remove(int $mediaId, int $keywordId): void {
		$pdo = Db::pdo();
		$pdo->prepare('DELETE FROM media_keyword WHERE media_id = ? AND keyword_id = ?')->execute([$mediaId, $keywordId]);
		$pdo->prepare('DELETE FROM keyword WHERE id = ? AND NOT EXISTS (SELECT 1 FROM media_keyword WHERE keyword_id = ?)')->execute([$keywordId, $keywordId]);
	}

	/** Gives $toId the keywords of $fromIds (duplicate files being merged). */
	public static function copy(array $fromIds, int $toId): void {
		if (!$fromIds) {
			return;
		}
		$st = Db::pdo()->prepare('SELECT DISTINCT keyword_id FROM media_keyword WHERE media_id IN (' . Db::placeholders(count($fromIds)) . ')');
		$st->execute(array_values($fromIds));
		foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
			self::link($toId, (int) $id);
		}
	}

	private static function link(int $mediaId, int $keywordId): void {
		$st = Db::pdo()->prepare('SELECT 1 FROM media_keyword WHERE media_id = ? AND keyword_id = ?');
		$st->execute([$mediaId, $keywordId]);
		if ($st->fetchColumn() === false) {
			Db::pdo()->prepare('INSERT INTO media_keyword (media_id, keyword_id) VALUES (?, ?)')->execute([$mediaId, $keywordId]);
		}
	}
}
