<?php
/**
 * Marks which moments of a video show a tag, so a model can later learn from those frames. A mark is kept by
 * time in the video (not preview number), so it survives previews being added or remade.
 */
class FrameTags {

	/** @return array<int, array{term_id: int, time: float, name: string}> */
	public static function forMedia(int $mediaId): array {
		$stmt = Db::pdo()->prepare('SELECT f.term_id, f.time_sec, t.name FROM frame_tag f JOIN term t ON t.id = f.term_id WHERE f.media_id = ? ORDER BY f.time_sec, t.name');
		$stmt->execute([$mediaId]);
		return array_map(fn($r) => ['term_id' => (int) $r['term_id'], 'time' => (float) $r['time_sec'], 'name' => $r['name']], $stmt->fetchAll());
	}

	/** Marks the preview frames at $times with a tag, and puts the tag on the video. */
	public static function add(int $mediaId, int $termId, array $times): void {
		$known = VideoThumbs::timesFor([$mediaId])[$mediaId] ?? [];
		$picked = array_values(array_filter($known, function ($time) use ($times) {
			foreach ($times as $wanted) {
				if (is_numeric($wanted) && abs($time - (float) $wanted) < 0.005) {
					return true;
				}
			}
			return false;
		}));
		$term = Db::pdo()->prepare('SELECT COUNT(*) FROM term WHERE id = ?');
		$term->execute([$termId]);
		if (!$picked || !$term->fetchColumn()) {
			throw new ApiException('Tick at least one preview and choose a tag.');
		}
		Taxonomy::assign([$mediaId], [$termId]);
		$have = Db::pdo()->prepare('SELECT COUNT(*) FROM frame_tag WHERE media_id = ? AND term_id = ? AND ABS(time_sec - ?) < 0.005');
		$ins = Db::pdo()->prepare('INSERT INTO frame_tag (media_id, term_id, time_sec) VALUES (?, ?, ?)');
		foreach ($picked as $time) {
			$have->execute([$mediaId, $termId, $time]);
			if (!$have->fetchColumn()) {
				$ins->execute([$mediaId, $termId, $time]);
			}
		}
	}

	/** Removes one mark. The tag stays on the video. */
	public static function remove(int $mediaId, int $termId, float $time): void {
		Db::pdo()->prepare('DELETE FROM frame_tag WHERE media_id = ? AND term_id = ? AND ABS(time_sec - ?) < 0.005')->execute([$mediaId, $termId, $time]);
	}
}
