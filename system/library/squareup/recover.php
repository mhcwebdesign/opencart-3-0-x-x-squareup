<?php

// Run from the installed OpenCart tree as an authorised shell operator.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

if (($argc !== 4 && $argc !== 5) || !ctype_digit($argv[3]) || (int)$argv[3] < 1
	|| ($argc === 5 && !ctype_digit($argv[4]))) {
	fwrite(STDERR, "Usage: php system/library/squareup/recover.php HOST PORT ATTEMPT_ID [STORE_ID]\n");
	exit(1);
}

require_once __DIR__ . '/cron_functions.php';
define('SQUAREUP_RECOVERY_ATTEMPT', (int)$argv[3]);
$_SERVER['HTTPS'] = $argv[2] === '443' ? 'on' : '';
$_SERVER['PHP_SELF'] = '/index.php';
if ($argc === 5) {
	$_GET['store_id'] = (int)$argv[4];
}
if ($index = squareup_init(__DIR__, 'extension/payment/squareup/recoverPayment')) {
	require_once $index;
}
fwrite(STDERR, "Square recovery could not start. Run this from an installed OpenCart tree.\n");
exit(1);
