<?php
// Moved to duplicates/; old bookmarks still work.
require_once __DIR__ . '/common/bootstrap.php';
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: duplicates/' . ($query !== '' ? '?' . $query : ''));
