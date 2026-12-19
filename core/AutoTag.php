<?php

/**
 * Tags files from their names, one category at a time - the whole library or a given set of files.
 *  - full match: the whole term is in the file name as whole words ("jane doe" in "Jane_Doe - beach.mp4"). Added at once.
 *  - partial match: only some words of the term are there ("Jane.mp4"), or the term is buried in other text
 *    ("JaneDoe.mp4", "cat" in "category"). Only listed; nothing is added until you tick it.
 * Capitals and punctuation (. _ - brackets...) are ignored. The extension is not part of the name.
 */
class AutoTag {

	private const MIN_PARTIAL = 3; // shorter terms and words would match nearly everything
	private const COMMON = ['the' => 1, 'and' => 1, 'for' => 1, 'with' => 1, 'from' => 1];

	/** Lower-case words separated by single spaces, with a space at each end. */
	private static function words(string $s): string {
		$s = mb_strtolower($s, 'UTF-8');
		$s = (string) preg_replace('/[^\p{L}\p{M}\p{N}\p{So}]+/u', ' ', $s);
		return ' ' . trim($s) . ' ';
	}

	/**
	 * Adds every full match of the category's terms and returns the partial ones.
	 * @return array{added: array<int, array{int,int}>, tags: array, partial: array}
	 */
	public static function run(int $categoryId, ?array $mediaIds = null): array {
		$only = $mediaIds === null ? null : array_flip(array_map('intval', $mediaIds)); // null = the whole library
		$pdo = Db::pdo();
		$stmt = $pdo->prepare('SELECT id, name FROM term WHERE category_id = ? ORDER BY name');
		$stmt->execute([$categoryId]);
		$terms = $stmt->fetchAll();
		if (!$terms) {
			throw new ApiException('That category has no tags to look for.');
		}
		$files = [];
		foreach ($pdo->query('SELECT id, name, type FROM media ORDER BY name, id')->fetchAll() as $f) {
			if ($only !== null && !isset($only[(int) $f['id']])) {
				continue;
			}
			$words = self::words(pathinfo('x/' . $f['name'], PATHINFO_FILENAME));
			$files[(int) $f['id']] = ['name' => $f['name'], 'type' => $f['type'], 'words' => $words, 'squash' => str_replace(' ', '', $words)];
		}

		$full = [];
		$partial = [];
		foreach ($terms as $t) {
			$id = (int) $t['id'];
			$words = self::words($t['name']);
			if (trim($words) === '') {
				continue;
			}
			$squash = str_replace(' ', '', $words);
			$parts = array_filter(explode(' ', trim($words)), fn($w) => mb_strlen($w) >= self::MIN_PARTIAL && !isset(self::COMMON[$w]));
			foreach ($files as $mediaId => $f) {
				if (str_contains($f['words'], $words)) {
					$full[$id][] = $mediaId;
					continue;
				}
				if (mb_strlen($squash) >= self::MIN_PARTIAL && str_contains($f['squash'], $squash)) {
					$partial[$id][$mediaId] = trim($t['name']);
					continue;
				}
				$found = array_filter($parts, fn($w) => str_contains($f['words'], " $w "));
				if ($found) {
					$partial[$id][$mediaId] = implode(' ', $found);
				}
			}
		}

		$pairs = [];
		foreach ($full as $termId => $mediaIds) {
			foreach ($mediaIds as $mediaId) {
				$pairs[] = [$mediaId, $termId];
			}
		}
		$added = self::apply($pairs);

		$has = Taxonomy::forMedia(array_keys($files)); // after adding: a bound tag may just have arrived
		$names = array_column($terms, 'name', 'id');
		$tags = [];
		foreach (array_count_values(array_column($added, 1)) as $termId => $n) {
			$tags[] = ['name' => $names[$termId] ?? self::termName($termId), 'count' => $n];
		}
		$list = [];
		foreach ($partial as $termId => $hits) {
			$rows = [];
			foreach ($hits as $mediaId => $why) {
				if (!in_array($termId, array_column($has[$mediaId] ?? [], 'id'), true)) {
					$rows[] = ['id' => $mediaId, 'name' => $files[$mediaId]['name'], 'type' => $files[$mediaId]['type'], 'why' => $why];
				}
			}
			if ($rows) {
				$list[] = ['id' => $termId, 'name' => $names[$termId], 'files' => $rows];
			}
		}
		return ['added' => $added, 'done' => self::describe($added), 'tags' => $tags, 'partial' => $list];
	}

	private static function termName(int $id): string {
		$stmt = Db::pdo()->prepare('SELECT name FROM term WHERE id = ?');
		$stmt->execute([$id]);
		return (string) $stmt->fetchColumn();
	}

	/**
	 * Adds [media id, term id] pairs (bound tags come along).
	 * @return array<int, array{int,int}> the links that are really new, including bound ones - what undo() takes back
	 */
	public static function apply(array $pairs): array {
		$byTerm = [];
		foreach ($pairs as $p) {
			$byTerm[(int) ($p[1] ?? 0)][] = (int) ($p[0] ?? 0);
		}
		$mediaIds = array_values(array_unique(array_merge([], ...array_values($byTerm))));
		if (!$mediaIds) {
			return [];
		}
		$before = Taxonomy::forMedia($mediaIds);
		foreach ($byTerm as $termId => $ids) {
			Taxonomy::assign($ids, [$termId]);
		}
		$added = [];
		foreach (Taxonomy::forMedia($mediaIds) as $mediaId => $terms) {
			foreach (array_diff(array_column($terms, 'id'), array_column($before[$mediaId] ?? [], 'id')) as $termId) {
				$added[] = [$mediaId, $termId];
			}
		}
		return $added;
	}

	/**
	 * The files behind some added links, for showing what was done.
	 * @return array<int, array{id:int, name:string, type:string, tags:string[]}> ordered by file name
	 */
	public static function describe(array $pairs): array {
		$byMedia = [];
		foreach ($pairs as [$mediaId, $termId]) {
			$byMedia[$mediaId][] = $termId;
		}
		$out = [];
		$terms = Taxonomy::forMedia(array_keys($byMedia));
		foreach (array_chunk(array_keys($byMedia), 500) as $chunk) {
			$stmt = Db::pdo()->prepare('SELECT id, name, type FROM media WHERE id IN (' . Db::placeholders(count($chunk)) . ')');
			$stmt->execute($chunk);
			foreach ($stmt->fetchAll() as $f) {
				$id = (int) $f['id'];
				$names = array_column(array_filter($terms[$id] ?? [], fn($t) => in_array($t['id'], $byMedia[$id], true)), 'name');
				$out[] = ['id' => $id, 'name' => $f['name'], 'type' => $f['type'], 'tags' => $names];
			}
		}
		usort($out, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
		return $out;
	}

	/** Takes back exactly these links. */
	public static function undo(array $pairs): int {
		$pdo = Db::pdo();
		$removed = 0;
		$pdo->beginTransaction();
		try {
			$del = $pdo->prepare('DELETE FROM media_term WHERE media_id = ? AND term_id = ?');
			foreach ($pairs as $p) {
				$del->execute([(int) ($p[0] ?? 0), (int) ($p[1] ?? 0)]);
				$removed += $del->rowCount();
			}
			$pdo->commit();
		} catch (Throwable $e) {
			$pdo->rollBack();
			throw $e;
		}
		return $removed;
	}
}
