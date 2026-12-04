<?php

/**
 * Drives the extension through a subscription's whole life against
 * stub_server.py. Start it with ./run.sh, which also starts the stub;
 * ./run.sh discord runs only the cases whose file name contains "discord".
 *
 * bootstrap.php  the extension, the test kit and the fixtures
 * support.php    helpers several topics use
 * cases/*.php    the tests, one file per topic
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support.php';

$only = (string) ($argv[2] ?? '');
foreach (glob(__DIR__ . '/cases/*.php') as $case) {
    if ($only === '' || str_contains(basename($case, '.php'), $only)) {
        echo "\n" . basename($case, '.php') . "\n";
        require $case;
    }
}

/* ---------- summary ---------- */

echo "\n" . $results['pass'] . ' passed, ' . count($results['fail']) . " failed\n";
exit($results['fail'] ? 1 : 0);
