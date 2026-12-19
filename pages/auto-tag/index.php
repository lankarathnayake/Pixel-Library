<?php
define('APP_PAGE', true);
require_once __DIR__ . '/../../common/bootstrap.php';
$categories = Db::pdo()->query('SELECT id, name FROM category ORDER BY id')->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<base href="../"><!-- this page lives in a folder: every link and request is relative to the app's root -->
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="csrf" content="<?= h(csrf_token()) ?>">
	<title>Auto tag - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar">
	<a class="brand" href="./">Pixel Library</a>
	<span class="crumb">Auto tag</span>
	<span class="spacer"></span>
	<a class="btn" href="configuration/">Configuration</a>
	<a class="btn" href="index.php">&larr; Home</a>
</header>

<div class="dup-page">
	<p class="hint">
		Compares every tag of one category with your file names. Capitals and punctuation are ignored.
		A tag whose <strong>whole name</strong> is in the file name is added at once and shown under <strong>Done</strong> (you can undo it).
		A <strong>partial</strong> match (only some of its words, or buried inside other text) is listed under <strong>Pending</strong> for you to tick.
	</p>

	<p id="a-scope" class="a-scope">Files: <strong id="a-scope-text">the whole library</strong> <a id="a-scope-all" href="auto-tag/" hidden>use the whole library instead</a></p>

	<div class="dup-toolbar">
		<select id="a-cat" title="Category">
			<?php foreach ($categories as $c): ?>
			<option value="<?= (int) $c['id'] ?>"><?= h($c['name']) ?></option>
			<?php endforeach; ?>
		</select>
		<button id="a-run" class="btn primary" type="button">Auto tag</button>
		<span class="spacer"></span>
		<button id="a-undo" class="btn" type="button" hidden>Undo</button>
		<button id="a-apply" class="btn primary" type="button" hidden>Add ticked</button>
	</div>
	<div id="a-summary" class="dup-summary"></div>
	<section id="a-done-box" hidden>
		<h2 class="at-head">Done <span id="a-done-count" class="muted small"></span></h2>
		<div class="a-pick">
			<button id="a-done-all" class="btn small" type="button">Tick all</button>
			<button id="a-done-none" class="btn small" type="button">None</button>
			<button id="a-done-undo" class="btn small" type="button" disabled>Undo selected</button>
		</div>
		<div id="a-done" class="dgroup"></div>
	</section>
	<section id="a-pending-box" hidden>
		<h2 class="at-head">Pending - you select <span id="a-pending-count" class="muted small"></span></h2>
		<div id="a-partial"></div>
	</section>
</div>

<div id="toast" class="toast" hidden></div>
<script src="<?= asset('assets/common.js') ?>"></script>
<script src="<?= asset('assets/auto-tag.js') ?>"></script>
<script src="<?= asset('assets/icons.js') ?>"></script>
</body>
</html>
