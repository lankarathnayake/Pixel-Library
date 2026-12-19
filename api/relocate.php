<?php
/**
 * File fingerprints and moving the library (Settings page).
 * GET  api/relocate.php    {total, signed, folders}
 * POST api/relocate.php    {action: sign {after, seconds} | preview {from, to} | apply {from, to, choices, confirm: "MOVE"}}
 */
require_once __DIR__ . '/../common/bootstrap.php';

api_run(function () {
	if ($_SERVER['REQUEST_METHOD'] === 'GET') {
		return Relocate::status() + ['folders' => Relocate::folders()];
	}
	$in = json_input();
	switch ($in['action'] ?? '') {
		case 'sign':
			return Relocate::sign((int) ($in['after'] ?? 0), max(1, min(25, (int) ($in['seconds'] ?? 5))));
		case 'preview':
			return Relocate::preview((string) ($in['from'] ?? ''), (string) ($in['to'] ?? ''));
		case 'apply':
			if (($in['confirm'] ?? '') !== 'MOVE') {
				throw new ApiException('Moving the library needs explicit confirmation.');
			}
			return Relocate::apply((string) ($in['from'] ?? ''), (string) ($in['to'] ?? ''), (array) ($in['choices'] ?? []));
	}
	throw new ApiException('Unknown action.');
});
