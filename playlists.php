<?php
// Moved to playlists/; old bookmarks still work.
require_once __DIR__ . '/common/bootstrap.php';
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: playlists/' . ($query !== '' ? '?' . $query : ''));
