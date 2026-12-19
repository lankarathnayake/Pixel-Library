<?php
define('APP_PAGE', true);
require_once __DIR__ . '/../../common/bootstrap.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<base href="../"><!-- this page lives in a folder: every link and request is relative to the app's root -->
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="csrf" content="<?= h(csrf_token()) ?>">
	<title>Categories - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar">
	<a class="brand" href="./">Pixel Library</a>
	<span class="crumb">Categories</span>
	<span class="spacer"></span>
	<a class="btn" href="configuration/">Configuration</a>
	<a class="btn" href="index.php">&larr; Home</a>
</header>

<main class="browse">
	<div class="b-toolbar">
		<input id="b-q" type="search" placeholder="Search categories..." autocomplete="off">
		<span id="b-status" class="muted small"></span>
		<span class="spacer"></span>
		<button id="b-add" class="btn" type="button">+ Add category</button>
	</div>
	<div id="b-grid" class="b-grid" data-view="categories"></div>
</main>

<div id="edit" class="modal picker" hidden>
	<div class="dialog edit-dialog tag-edit" role="dialog" aria-labelledby="e-title">
		<div class="dialog-head"><h2 id="e-title"></h2><button class="close-x" id="e-close" type="button" aria-label="Close">&times;</button></div>
		<div id="e-list" class="dialog-scroll"></div>
		<form id="e-add" class="inline-form">
			<input id="e-new" type="text" placeholder="New category, e.g. Studios" maxlength="100" required autocomplete="off">
			<button class="btn primary" type="submit">Add category</button>
		</form>
	</div>
</div>

<div id="toast" class="toast" hidden></div>
<script src="<?= asset('assets/common.js') ?>"></script>
<script src="<?= asset('assets/category-editor.js') ?>"></script>
<script src="<?= asset('assets/tiles.js') ?>"></script>
<script src="<?= asset('assets/icons.js') ?>"></script>
</body>
</html>
