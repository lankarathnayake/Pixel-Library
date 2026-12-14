<?php
// The Actors page is now the Tag Manager; old bookmarks still work.
require_once __DIR__ . '/common/bootstrap.php';
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: tag-manager/' . ($query !== '' ? '?' . $query : ''));
