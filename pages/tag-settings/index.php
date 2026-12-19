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
	<title>Tag settings - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar">
	<a class="brand" href="./">Pixel Library</a>
	<span class="crumb">Tag settings</span>
	<span class="spacer"></span>
	<a class="btn" href="configuration/">Configuration</a>
	<a class="btn" href="index.php">&larr; Home</a>
</header>

<div class="set-page">
	<section class="set-card" id="s-names">
		<h2>Names for the five kinds of tag info</h2>
		<p class="hint">
			Choose what these kinds of tag are called everywhere in the app, for example <em>Talent tags</em> instead of <em>Tag info I</em>. The kinds are told apart by where they show on a tag card: left, top right and bottom right; Tag info V shows as a small row above the name.
			Only the displayed name changes; nothing stored is touched. Leave a box empty to go back to the standard name.
		</p>
		<p class="hint">
			<strong>Added to files with the tag:</strong> Tag info I, Tag card info II, Tag card info IV and Tag info V (Tag info V shows as a small row above the name). When a file gets the card's tag, it gets these tags too.<br>
			<strong>Only shown, never added to files:</strong> Tag info III. It is just a description on the card (and adds to its rating).
		</p>
		<div class="pl-row2">
			<label for="n-bound">Left, below Tag card info II (Tag info I) is called</label>
			<div class="pl-ctl"><input id="n-bound" type="text" maxlength="30" placeholder="Tag info I" autocomplete="off"></div>
		</div>
		<div class="pl-row2">
			<label for="n-profile">Bottom right (Tag info III) is called</label>
			<div class="pl-ctl"><input id="n-profile" type="text" maxlength="30" placeholder="Tag info III" autocomplete="off"></div>
		</div>
		<div class="pl-row2">
			<label for="n-corner">Left top (Tag card info II) is called</label>
			<div class="pl-ctl"><input id="n-corner" type="text" maxlength="30" placeholder="Tag card info II" autocomplete="off"></div>
		</div>
		<div class="pl-row2">
			<label for="n-info4">Top right (Tag card info IV) is called</label>
			<div class="pl-ctl"><input id="n-info4" type="text" maxlength="30" placeholder="Tag card info IV" autocomplete="off"></div>
		</div>
		<div class="pl-row2">
			<label for="n-info5">Above the name (Tag info V) is called</label>
			<div class="pl-ctl"><input id="n-info5" type="text" maxlength="30" placeholder="Tag info V" autocomplete="off"></div>
		</div>
		<div class="set-foot"><button id="n-save" class="btn primary" type="button">Save names</button> <span id="n-saved" class="muted small"></span></div>
	</section>

	<section class="set-card" id="s-rating">
		<h2>Tag ratings</h2>
		<p class="hint" id="r-hint">
			A tag's rating is 3 stars at most: its own stars plus what its tag info 3 adds. Set how many make one star; they are
			counted in half stars, rounded down. With 3, a tag with 2 of them gets half a star and one with 3 gets a whole star; with 10,
			3 add nothing yet and 5 add half a star.
		</p>
		<div class="pl-row2">
			<label for="r-max" id="r-max-label">Maximum tag info 3</label>
			<div class="pl-ctl"><input id="r-max" type="number" min="1" max="1000" step="1" style="width:90px"> <span id="r-saved" class="muted small"></span></div>
		</div>
	</section>

	<section class="set-card" id="s-filters">
		<h2>Filters on the Tags page</h2>
		<p class="hint">
			Tick the categories a filter is for, and it shows only when one of them is chosen on the Tags page. A filter with nothing
			ticked shows everywhere, including <em>All categories</em>.
		</p>
		<div id="r-filters"></div>
	</section>

	<section class="set-card" id="s-moveall">
		<h2>Move tags between kinds</h2>
		<p class="hint">
			Move every tag of one kind to another, for example all Tag info III to Tag info I. You can limit it to the cards of one category.
			Preview first to see how many links it covers.
		</p>
		<p class="hint">
			Moving into Tag info I, Tag card info II, Tag card info IV or Tag info V also adds the tags to files that already have the card's tag. Moving out of them leaves
			what files already have.
		</p>
		<div class="mv-row"><label for="mv-from">From</label><select id="mv-from"></select></div>
		<div class="mv-row"><label for="mv-to">To</label><select id="mv-to"></select></div>
		<div class="mv-row"><label for="mv-cat">Cards in</label><select id="mv-cat"></select></div>
		<div class="set-foot"><button id="mv-preview" class="btn" type="button">Preview</button> <button id="mv-run" class="btn primary" type="button">Move</button><span id="mv-result" class="muted small"></span></div>
	</section>

	<section class="set-card" id="s-links">
		<h2>Unused tag links</h2>
		<p class="hint">
			Tag info I, Tag card info II, Tag card info IV, Tag info V and Tag info III can point at a tag that no file has. This takes those links off the cards. The tags
			themselves are never deleted, and files keep the tags they have.
		</p>
		<p class="hint">
			A bound link is also what adds the tag to future files, so only clean the kinds you do not need.
		</p>
		<div id="t-links-list"></div>
		<div class="set-foot"><button id="t-links-run" class="btn" type="button">Remove the ticked links</button><span id="t-links-result" class="muted small"></span></div>
	</section>
</div>

<div id="toast" class="toast" hidden></div>
<script src="<?= asset('assets/common.js') ?>"></script>
<script src="<?= asset('assets/tag-settings.js') ?>"></script>
<script src="<?= asset('assets/icons.js') ?>"></script>
</body>
</html>
