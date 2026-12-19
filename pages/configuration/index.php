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
	<title>Configuration - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar">
	<a class="brand" href="./">Pixel Library</a>
	<span class="crumb">Configuration</span>
	<span class="spacer"></span>
	<a class="btn" href="categories/">Categories</a>
	<a class="btn" href="index.php">&larr; Home</a>
</header>

<main class="browse">
	<div class="b-grid">
		<a class="b-card" href="playlists/">
			<div class="b-art" style="background: hsl(210, 35%, 26%)"><span>P</span></div>
			<div class="b-text"><div class="b-name">Playlists</div><div class="b-sub small">For VLC / PotPlayer</div></div>
		</a>
		<a class="b-card" href="auto-tag/">
			<div class="b-art" style="background: hsl(280, 35%, 26%)"><span>A</span></div>
			<div class="b-text"><div class="b-name">Auto tag</div><div class="b-sub small">Tags from file names</div></div>
		</a>
		<a class="b-card" href="library-tools/">
			<div class="b-art" style="background: hsl(190, 35%, 26%)"><span>L</span></div>
			<div class="b-text"><div class="b-name">Library tools</div><div class="b-sub small">Folders, missing files, duplicates</div></div>
		</a>
		<a class="b-card" href="tag-settings/">
			<div class="b-art" style="background: hsl(330, 35%, 26%)"><span>#</span></div>
			<div class="b-text"><div class="b-name">Tag settings</div><div class="b-sub small">Names, ratings, filters, link tools</div></div>
		</a>
		<a class="b-card" href="settings/">
			<div class="b-art" style="background: hsl(30, 35%, 26%)"><span>S</span></div>
			<div class="b-text"><div class="b-name">Settings</div><div class="b-sub small">Formats, video player, library location</div></div>
		</a>
	</div>
</main>
<script src="<?= asset('assets/icons.js') ?>"></script>
</body>
</html>
