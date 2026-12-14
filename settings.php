<?php
// Moved to settings/; old bookmarks still work.
require_once __DIR__ . '/common/bootstrap.php';
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: settings/' . ($query !== '' ? '?' . $query : ''));
