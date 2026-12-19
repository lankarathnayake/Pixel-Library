<?php
/** Background worker for "Make a playable copy": converts the queued videos one after the other, then exits. Started by the app (core/Converter.php). */
if (PHP_SAPI !== 'cli') {
	exit('CLI only.');
}
require __DIR__ . '/../config.php';
require __DIR__ . '/../common/autoload.php';
Converter::work();
