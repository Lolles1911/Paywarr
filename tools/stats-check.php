<?php

/*
 * Checks "My stats" for one customer, step by step: the settings, the media
 * server users Paywarr noted on their subscriptions, what Tracearr and Silo
 * know about them, and what the page will show. Then forgets the customer's
 * kept numbers, so their next page view asks afresh.
 *
 *   su -s /bin/bash www-data -c "php /opt/paywarr/tools/stats-check.php /opt/paymenter customer@example.com"
 *
 * The same check as "Check account" on the customer's card in the admin
 * pages (Paywarr Stats -> Viewing per customer). Only reads. Never prints an
 * API key. Exits with 1 when a step found a problem.
 */

use App\Helpers\ExtensionHelper;
use App\Models\Extension;
use App\Models\User;
use Paymenter\Extensions\Others\PaywarrStats\PaywarrStats;

$root = rtrim($argv[1] ?? '/opt/paymenter', '/');
$email = $argv[2] ?? null;

if (!is_file($root . '/artisan') || !$email) {
    fwrite(STDERR, "Usage: php stats-check.php /path/to/paymenter customer@email\n");
    exit(1);
}
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$line = fn (string $mark, string $text) => print('  ' . str_pad($mark, 6) . $text . PHP_EOL);

echo PHP_EOL . 'Paywarr Stats' . PHP_EOL;
$extension = Extension::where('extension', 'PaywarrStats')->first();
if (!$extension) {
    $line('FAIL', 'not installed: Admin -> Extensions -> Available Extensions -> Paywarr Stats -> Install');
    exit(1);
}
$line($extension->enabled ? 'OK' : 'FAIL', 'Enabled: ' . ($extension->enabled ? 'yes' : 'NO - turn it on and save'));
$user = User::where('email', $email)->first();
if (!$user) {
    $line('FAIL', "no Paymenter user with the e-mail $email");
    exit(1);
}
$line('', "Customer $email (#{$user->id})");

// The same check as "Check account" on the customer's card in the admin pages.
$stats = new PaywarrStats(ExtensionHelper::settingsToArray($extension->settings));
$failed = false;
foreach ($stats->accountCheck($user) as $number => $step) {
    echo PHP_EOL . ($number + 1) . '. ' . $step['title'] . PHP_EOL;
    foreach ($step['rows'] as $row) {
        $line(['ok' => 'OK', 'fail' => 'FAIL', 'info' => '-'][$row['state']] ?? '-', $row['text']);
        $failed = $failed || $row['state'] === 'fail';
    }
}
echo PHP_EOL;
exit($failed ? 1 : 0);
