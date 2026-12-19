<?php
/**
 * GET play/?id=N   A video player on its own page (opened in a new tab). The video itself comes from api/file.php.
 */
define('APP_PAGE', true);
require_once __DIR__ . '/../../common/bootstrap.php';

$row = Library::find((int) ($_GET['id'] ?? 0));
if ($row === null || $row['type'] !== 'video') {
	http_response_code(404);
	exit('Not found.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<base href="../">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="csrf" content="<?= h(csrf_token()) ?>">
	<title><?= h($row['name']) ?> - Pixel Library</title>
	<link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body class="play-page">
<div class="play-bar" title="<?= h($row['path']) ?>"><?= h($row['name']) ?></div>
<div class="play-stage" id="play-stage" data-id="<?= (int) $row['id'] ?>"></div>
<script src="<?= asset('assets/common.js') ?>"></script>
<script src="<?= asset('assets/play.js') ?>"></script>
</body>
</html>
