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
	<title>Tags - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar">
	<a class="brand" href="./">Pixel Library</a>
	<span class="crumb">Tags</span>
	<span class="spacer"></span>
	<a class="btn" href="categories/">Categories</a>
	<a class="btn" href="configuration/">Configuration</a>
	<a class="btn" href="index.php">&larr; Home</a>
</header>

<main class="browse">
	<div class="b-toolbar">
		<select id="b-cat" title="Which category to show"></select>
		<input id="b-q" type="search" placeholder="Search tags..." autocomplete="off">
		<select id="f-rating" class="b-filter" title="Filter by the rating shown on the card">
			<option value="">Any rating</option><option value="3">3 stars</option><option value="2">2 stars and up</option><option value="1">1 star and up</option><option value="none">Not rated</option>
		</select>
		<select id="f-files" class="b-filter" title="Filter by files">
			<option value="">Any files</option><option value="yes">Has files</option><option value="no">No files</option>
		</select>
		<select id="f-photo" class="b-filter" title="Filter by the tag's own photo">
			<option value="">Any photo</option><option value="yes">Has photo</option><option value="no">No photo</option>
		</select>
		<details id="f-bound" class="multi" data-label="Tag info I" title="Only tags that have all the ticked tags as Tag info I"></details>
		<details id="f-corner" class="multi" data-label="Tag card info II" title="Only tags that have all the ticked tags as Tag card info II"></details>
		<details id="f-info4" class="multi" data-label="Tag card info IV" title="Only tags that have all the ticked tags as Tag card info IV"></details>
		<details id="f-info5" class="multi" data-label="Tag info V" title="Only tags that have all the ticked tags as Tag info V"></details>
		<details id="f-profile" class="multi" data-label="Tag info III" title="Only tags that have all the ticked tags as Tag info III"></details>
		<button id="f-clear" class="btn" type="button" hidden>Clear filters</button>
		<span id="b-status" class="status"></span>
		<span class="spacer"></span>
		<button id="b-display" class="btn" type="button" title="How many tags are loaded and shown at once">Display</button>
		<button id="b-add" class="btn" type="button">+ Add tag</button>
	</div>
	<div id="b-grid" class="b-grid" data-view="tags"></div>
</main>

<div id="edit" class="modal picker" hidden>
	<div class="dialog edit-dialog tag-edit" role="dialog" aria-labelledby="e-title">
		<div class="dialog-head"><h2 id="e-title"></h2><button class="close-x" id="e-close" type="button" aria-label="Close">&times;</button></div>
		<div id="e-list" class="dialog-scroll"></div>
		<form id="e-add" class="inline-form">
			<select id="e-cat" title="Category of the new tag"></select>
			<input id="e-new" type="text" placeholder="New tag" maxlength="100" required autocomplete="off">
			<button class="btn primary" type="submit">Add tag</button>
		</form>
	</div>
</div>

<div id="settings" class="modal picker" hidden>
	<form id="set-form" class="dialog settings-dialog" role="dialog" aria-labelledby="set-title">
		<div class="dialog-head">
			<h2 id="set-title">Display settings</h2>
			<button class="close-x" id="set-close" type="button" aria-label="Close">&times;</button>
		</div>
		<p class="hint">Only a limited number of tags is kept on the page. More load as you scroll; the ones furthest away are dropped, and reload when you scroll back.</p>
		<label class="set-row"><span>Cards per row</span><select id="set-cols"><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="5">5</option><option value="6">6</option><option value="7">7</option><option value="8">8</option><option value="9">9</option><option value="10">10</option></select></label>
		<label class="set-row"><span id="set-bound-label">Tag info I pictures per card</span><select id="set-bound-limit"><option value="0">None</option><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="5">5</option><option value="6">6</option><option value="7">7</option><option value="8">8</option><option value="9">9</option><option value="10">10</option></select></label>
		<label class="set-row"><span id="set-corner-label">Tag card info II pictures per card</span><select id="set-corner-limit"><option value="0">None</option><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="5">5</option><option value="6">6</option><option value="7">7</option><option value="8">8</option><option value="9">9</option><option value="10">10</option></select></label>
		<label class="set-row"><span id="set-info4-label">Tag card info IV pictures per card</span><select id="set-info4-limit"><option value="0">None</option><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="5">5</option><option value="6">6</option><option value="7">7</option><option value="8">8</option><option value="9">9</option><option value="10">10</option></select></label>
		<label class="set-row"><span id="set-profile-label">Tag info III pictures per card</span><select id="set-profile-limit"><option value="0">None</option><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="5">5</option><option value="6">6</option><option value="7">7</option><option value="8">8</option><option value="9">9</option><option value="10">10</option></select></label>
		<p class="muted small set-sub">The ones that do not fit are counted in a "+N" picture. Hover it to see their names.</p>
		<label class="set-row"><span>Tags loaded per scroll</span><input id="set-page" type="number" min="10" max="200" step="10" required></label>
		<label class="set-row"><span>Most tags shown at once</span><input id="set-max" type="number" min="20" max="1000" step="10" required></label>
		<label class="check set-check"><input type="checkbox" id="set-whole"><span>Scrollbar covers the whole list</span></label>
		<p class="muted small set-sub">Off (default): the scrollbar covers only the tags currently loaded. On: it covers every tag, so you can drag it to any spot.</p>
		<p id="set-note" class="muted small"></p>
		<div class="picker-actions">
			<button class="btn" id="set-reset" type="button" style="margin-right:auto">Reset to defaults</button>
			<button class="btn" id="set-cancel" type="button">Cancel</button>
			<button class="btn primary" id="set-save" type="submit">Save</button>
		</div>
	</form>
</div>

<div id="info" class="modal picker" hidden>
	<div class="dialog info-dialog" role="dialog" aria-labelledby="i-title">
		<div class="dialog-head"><h2 id="i-title"></h2><button class="close-x" id="i-close" type="button" aria-label="Close">&times;</button></div>
		<div id="i-body" class="info-body"></div>
	</div>
</div>

<div id="toast" class="toast" hidden></div>
<script src="<?= asset('assets/common.js') ?>"></script>
<script src="<?= asset('assets/tag-editor.js') ?>"></script>
<script src="<?= asset('assets/tiles.js') ?>"></script>
<script src="<?= asset('assets/icons.js') ?>"></script>
</body>
</html>
