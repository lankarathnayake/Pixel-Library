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
	<title>Library tools - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body>
<header class="topbar">
	<a class="brand" href="./">Pixel Library</a>
	<span class="crumb">Library tools</span>
	<span class="spacer"></span>
	<a class="btn" href="configuration/">Configuration</a>
	<a class="btn" href="index.php">&larr; Home</a>
</header>

<div class="set-page">
	<section class="set-card" id="t-folders">
		<h2>Folders and rescan</h2>
		<p class="hint">Folders you add with "Add files" are remembered here. <strong>Rescan</strong> looks in them for files that are new since last time and adds those. Nothing is ever removed by a rescan.</p>
		<div id="fo-list" class="fo-list"></div>
		<details id="fo-sugg"><summary>Suggestions: folders where your files already are</summary><div id="fo-sugg-list" class="fo-list"></div></details>
		<form id="fo-form" class="set-form">
			<label class="grow">Folder <input id="fo-path" type="text" placeholder="Type or paste a folder path to remember..." spellcheck="false" autocomplete="off"></label>
			<label class="check small"><input type="checkbox" id="fo-rec" checked> sub-folders</label>
			<button class="btn" type="submit">Remember</button>
		</form>
		<div class="set-foot"><button class="btn primary" id="fo-scan-all" type="button">Rescan all folders</button></div>
	</section>

	<section class="set-card" id="previews">
		<h2>Video previews</h2>
		<p class="hint">The little clips shown when you hover a video. Making them takes a while on a big library; you can stop and carry on later.</p>
		<div id="tb-text" class="small muted"></div>
		<div class="progress" id="tb-progress" style="margin:8px 0"><i id="tb-bar"></i></div>
		<div class="set-foot" style="margin-top:0"><button id="tb-run" class="btn" type="button" hidden></button> <button id="tb-retry" class="btn" type="button" hidden></button></div>
	</section>

	<section class="set-card" id="conversions">
		<h2>Playable copies</h2>
		<p class="hint">
			Videos your browser cannot play can be copied to an MP4 that it can (select videos in the library and press <strong>Playable copies...</strong>, or use the button shown in the viewer).
			They are converted one after the other. The original is never changed; when a copy is finished, choose what to do with it here.
		</p>
		<div id="cj-problems"></div>
		<div id="cj-list"></div>
		<div class="set-foot" style="margin-top:0"><button id="cj-clear" class="btn small" type="button">Clear finished, failed and missing</button></div>
	</section>

	<section class="set-card">
		<h2>Missing files</h2>
		<p class="hint">Checks every file in the library against the disk. Files that moved or were deleted are flagged <em>missing</em>, and flagged files that are back are cleared. Nothing is deleted.</p>
		<div class="set-foot" style="margin-top:0"><button id="t-check" class="btn" type="button">Check for missing files</button> <span id="t-check-result" class="muted small"></span></div>
	</section>

	<section class="set-card">
		<h2>Duplicates</h2>
		<p class="hint">Finds identical files and videos with the same length, and lets you keep one and remove the others.</p>
		<div class="set-foot" style="margin-top:0"><a class="btn" href="duplicates/">Find duplicates</a></div>
	</section>

	<section class="set-card">
		<h2>Auto tag</h2>
		<p class="hint">Adds tags to files from their file names, for all files, the ones you pick, or a list of names.</p>
		<div class="set-foot" style="margin-top:0"><a class="btn" href="auto-tag/">Auto tag</a></div>
	</section>
</div>

<div id="toast" class="toast" hidden></div>
<script src="<?= asset('assets/common.js') ?>"></script>
<script src="<?= asset('assets/library-tools.js') ?>"></script>
</body>
</html>
