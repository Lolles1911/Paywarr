<?php

/*
 * Scenarios for Paywarr Stats against tracearr_stub.py. Run with ./run.sh.
 */

require __DIR__ . '/shims.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/TracearrException.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/PlaySource.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/TracearrClient.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/TautulliClient.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/SiloClient.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/AdminOverview.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/BusinessOverview.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/PeopleStats.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/TitleKey.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/PlaybackCheck.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/Concerns/People.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/Concerns/Wrapped.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/Concerns/AccountCheck.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/Concerns/History.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/Concerns/Playback.php';
require __DIR__ . '/../../extensions/Others/PaywarrStats/PaywarrStats.php';

use Paymenter\Extensions\Others\PaywarrStats\PaywarrStats;
use Paymenter\Extensions\Others\PaywarrStats\TracearrClient;
use Paymenter\Extensions\Others\PaywarrStats\TracearrException;

$STUB = 'http://127.0.0.1:' . ($argv[1] ?? '8767');

/* ---------- tiny test kit ---------- */

$results = ['pass' => 0, 'fail' => []];

function stub(string $path, ?array $body = null): array
{
    global $STUB;
    $curl = curl_init($STUB . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => json_encode($body ?? new stdClass),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_PROXY => '',
    ]);
    $raw = curl_exec($curl);
    if ($raw === false) {
        fwrite(STDERR, "stub not reachable at $STUB\n");
        exit(2);
    }
    curl_close($curl);

    return json_decode($raw, true);
}

function state(): array
{
    return stub('/_test/state');
}

function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($what . "\n      expected: " . json_encode($expected) . "\n      actual:   " . json_encode($actual));
    }
}

function ok(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException($what);
    }
}

/** Runs $fn with Paymenter set to $locale, then back to English. */
function inLocale(string $locale, callable $fn)
{
    app()->setLocale($locale);
    try {
        return $fn();
    } finally {
        app()->setLocale('en');
    }
}

function test(string $name, callable $fn): void
{
    global $results;
    stub('/_test/reset');
    \Illuminate\Support\Facades\Cache::$store = [];
    \Illuminate\Support\Facades\Cache::$ttl = [];
    \Illuminate\Support\Facades\Log::$warnings = [];
    try {
        $fn();
        $results['pass']++;
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        $results['fail'][] = $name;
        echo "  FAIL  $name\n      " . $e->getMessage() . "\n";
    }
}

echo "\nPaywarr Stats\n\n";

/* ---------- Paywarr Stats: each customer's own numbers from Tracearr ---------- */


function stats(array $config = []): PaywarrStats
{
    global $STUB;

    return new PaywarrStats($config + ['tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_test']);
}

/** Tracearr identity with one account per [type, username]. */
function identity(string $id, array $accounts, array $removed = []): array
{
    return ['id' => $id, 'username' => $accounts[0][1], 'accounts' => array_map(fn ($a) => [
        'server_id' => 'srv-' . $a[0], 'server_type' => $a[0], 'server_user_id' => $id . '-' . $a[0], 'external_user_id' => 'x', 'username' => $a[1],
        'removed_at' => in_array($a[1], $removed, true) ? '2026-01-01T00:00:00Z' : null,
    ], $accounts)];
}

function windows(int $p7, int $h7, int $p30, int $h30, int $pAll, int $hAll): array
{
    $ms = fn ($hours) => $hours * 3600000;

    return ['last_7' => ['plays' => $p7, 'watch_time_ms' => $ms($h7)], 'last_30' => ['plays' => $p30, 'watch_time_ms' => $ms($h30)], 'all_time' => ['plays' => $pAll, 'watch_time_ms' => $ms($hAll)]];
}

/** Two customers in Tracearr: mette (Jellyfin and Emby identities) and ole. */
function tracearrWithCustomers(): void
{
    stub('/_test/set', [
        'identities' => [identity('u-mette', [['jellyfin', 'mette']]), identity('u-mette-emby', [['emby', 'Mette']]), identity('u-ole', [['jellyfin', 'ole']])],
        'stats' => [
            'u-mette' => ['windows' => windows(2, 3, 10, 12, 40, 50), 'top_genres' => [['genre' => 'Drama', 'plays' => 20], ['genre' => 'Comedy', 'plays' => 5]]],
            'u-mette-emby' => ['windows' => windows(1, 1, 2, 2, 3, 4), 'top_genres' => [['genre' => 'Comedy', 'plays' => 30]]],
            'u-ole' => ['windows' => windows(99, 99, 99, 99, 99, 99), 'top_genres' => [['genre' => 'Horror', 'plays' => 99]]],
        ],
        'history' => [
            'u-mette' => [['media_title' => 'Pilot', 'show_title' => 'The Show', 'season_number' => 1, 'episode_number' => 2, 'media_type' => 'episode', 'server_name' => 'Jellyfin', 'started_at' => '2026-11-10T20:00:00Z', 'percent_complete' => 100, 'duration_ms' => 2700000, 'device' => 'Living room TV', 'is_transcode' => false,
                'poster_url' => '/api/v1/images/proxy?server=s1&url=%2FItems%2Fshow%2FImages%2FPrimary&width=300&height=450&fallback=poster']],
            'u-mette-emby' => [['media_title' => 'A Film', 'show_title' => null, 'year' => 2024, 'media_type' => 'movie', 'server_name' => 'Emby', 'started_at' => '2026-11-12T20:00:00Z', 'percent_complete' => 55.4,
                'poster_url' => 'http://evil.example.com/steal']],
            'u-ole' => [['media_title' => 'Ole\'s secret', 'media_type' => 'movie', 'server_name' => 'Jellyfin', 'started_at' => '2026-11-13T20:00:00Z']],
        ],
        'watched' => [
            'u-mette' => [
                'show' => [['media_type' => 'show', 'title' => 'The Show', 'watched_state' => 'partial', 'plays' => 7, 'last_watched_day' => '2026-11-10', 'episodes_watched' => 7, 'episode_count' => 19]],
                'movie' => [['media_type' => 'movie', 'title' => 'Old Film', 'watched_state' => 'watched', 'plays' => 1], ['media_type' => 'movie', 'title' => 'Half Film', 'watched_state' => 'partial', 'plays' => 1]],
            ],
            'u-mette-emby' => [
                'show' => [['media_type' => 'show', 'title' => 'the show', 'watched_state' => 'partial', 'plays' => 2, 'last_watched_day' => '2026-11-01', 'episodes_watched' => 2, 'episode_count' => 19]],
                'movie' => [['media_type' => 'movie', 'title' => 'A Film', 'watched_state' => 'watched', 'plays' => 1]],
            ],
            'u-ole' => ['show' => [['media_type' => 'show', 'title' => 'Ole\'s show', 'watched_state' => 'watched', 'plays' => 50, 'episodes_watched' => 50]], 'movie' => []],
        ],
    ]);
}

test('stats: the customer\'s media users are read from Paywarr, old and new style', function () {
    same([
        ['type' => 'jellyfin', 'username' => 'mette', 'id' => '1', 'server' => 'Jelly A', 'remote' => 'a1b2-c3'],
        ['type' => 'emby', 'username' => 'Mette', 'id' => '2', 'server' => '', 'remote' => ''],
        ['type' => '', 'username' => 'old', 'id' => '3', 'server' => '', 'remote' => ''],
        ['type' => 'jellyfin', 'username' => 'mette', 'id' => '4', 'server' => 'Jelly B', 'remote' => ''],
    ], stats()->mediaAccounts([
        ['wizarr_users:1' => '1:mette:jellyfin', 'wizarr_server:1' => 'Jelly A', 'wizarr_user_ids:1' => '1:a1b2-c3', 'wizarr_users:4' => '2:Mette:emby', 'wizarr_user_ids:4' => '9:not-hers', 'seerr_user_id' => '5'],
        ['wizarr_users' => '3:old', 'wizarr_users:1' => '1:mette:jellyfin', 'wizarr_server:1' => 'Jelly A'],
        ['wizarr_users:2' => '4:mette:jellyfin', 'wizarr_server:2' => 'Jelly B'],
    ]), 'parsed with their server and own ID (only their own), duplicates once, the same name on two servers twice');
});

test('stats: only identities with the customer\'s own accounts are matched', function () {
    $identities = [identity('a', [['jellyfin', 'Mette']]), identity('b', [['emby', 'mette']]), identity('c', [['jellyfin', 'ole']]), identity('d', [['jellyfin', 'mette2']]), identity('e', [['plex', 'gone']], ['gone'])];
    same(['a'], stats()->matchIdentities([['type' => 'jellyfin', 'username' => 'mette']], $identities), 'same type and username, any case');
    same(['c'], stats()->matchIdentities([['type' => '', 'username' => 'ole']], $identities), 'no type recorded: a name on one server only still matches');
    $stats = stats();
    same([], $stats->matchIdentities([['type' => '', 'username' => 'mette']], $identities), 'no type recorded and the name on two servers: left out, not guessed');
    same(1, $stats->ambiguousAccounts, 'counted as unclear');
    same([], stats()->matchIdentities([['type' => 'plex', 'username' => 'gone']], $identities), 'a removed account is not theirs any more');
});

/** Two Jellyfin servers in Tracearr, each with its own "anna" (another person), as the servers' names show. */
function twoJellyfins(): array
{
    $anna = fn (string $id, string $server, string $external) => ['id' => $id, 'username' => 'anna', 'accounts' => [
        ['server_id' => $server, 'server_type' => 'jellyfin', 'server_user_id' => $id . '-1', 'external_user_id' => $external, 'username' => 'Anna', 'removed_at' => null]]];

    return [[$anna('anna-a', 'srv-a', 'guid-a'), $anna('anna-b', 'srv-b', 'guid-b')], fn () => ['srv-a' => 'Jelly A', 'srv-b' => 'Jelly B']];
}

test('stats: the same username on two Jellyfin servers goes to the right customer by the server', function () {
    [$identities, $names] = twoJellyfins();
    $stats = stats();
    same(['anna-a'], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Jelly A']], $identities, $names), 'anna on Jelly A: only that server\'s anna');
    same(['anna-b'], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'jelly b']], $identities, $names), 'anna on Jelly B, any case');
    same(0, $stats->ambiguousAccounts, 'nothing unclear');
    same(['anna-a', 'anna-b'], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Jelly A'], ['type' => 'jellyfin', 'username' => 'anna', 'id' => '2', 'server' => 'Jelly B']], $identities, $names), 'anna on both: both');
    \Illuminate\Support\Facades\Log::$infos = [];
    same([], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Living room']], $identities, $names), 'a server name Tracearr doesn\'t know: neither anna');
    same([], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => '']], $identities, $names), 'no server recorded: neither anna');
    same(1, $stats->ambiguousAccounts, 'counted as unclear');
    ok(count(\Illuminate\Support\Facades\Log::$infos) === 2 && !str_contains(implode(' ', \Illuminate\Support\Facades\Log::$infos), 'anna'), 'logged, without the username');
    same([], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Jelly A']], $identities, fn () => throw new RuntimeException('down')), 'servers unreadable: left out, no error');
});

test('silo: the account is matched by Silo\'s own ID when Tracearr has it', function () {
    $silo = fn (string $id, string $server, string $external) => ['id' => $id, 'username' => 'anna', 'accounts' => [
        ['server_id' => $server, 'server_type' => 'silo', 'server_user_id' => $id, 'external_user_id' => $external, 'username' => 'anna', 'removed_at' => null]]];
    $identities = [$silo('s-7', 'silo-1', '7'), $silo('s-9', 'silo-2', '9')];
    same(['s-9'], stats()->matchIdentities([['type' => 'silo', 'username' => 'anna', 'id' => '9', 'server' => '']], $identities), 'the ID decides, not the name');
});

test('admin data: two customers called anna on two Jellyfin servers each get their own plays', function () {
    $service = fn (int $user, string $server, string $status = 'active') => (object) ['user_id' => $user, 'status' => $status,
        'properties' => new \App\Models\PropertyList(['wizarr_users:1' => '5:anna:jellyfin', 'wizarr_server:1' => $server])];
    $stats = stats();
    $owners = $stats->accountOwners([$service(1, 'Jelly A'), $service(2, 'Jelly B')]);
    $play = fn (string $server, array $owners, array $hints = []) => $stats->peopleTracearrPlay(['server_type' => 'jellyfin', 'server_name' => $server, 'user' => ['username' => 'Anna'], 'media_title' => 'x'], $owners, $hints)['who'];
    same([1, 2], [$play('Jelly A', $owners), $play('jelly b', $owners)], 'each by the server');
    same(null, $play('Den gamle', $owners), 'a server Paywarr doesn\'t name, and two annas: no one');

    $one = $stats->accountOwners([$service(1, 'Jelly A')]);
    same(null, $play('Jelly B', $one, ['servers' => ['jelly a', 'jelly b']]), 'Tracearr has the customer\'s server too: anna on another server is someone else');
    same(1, $play('Jellyfin', $one, ['servers' => ['jellyfin'], 'servers_of' => ['jellyfin|anna' => 1]]), 'Paywarr names the server otherwise, and anna plays on one server only: the customer');
    same(null, $play('Jellyfin', $one, ['servers' => ['jellyfin', 'jelly 2'], 'servers_of' => ['jellyfin|anna' => 2]]), 'but not when anna plays on two servers');

    $old = $stats->accountOwners([(object) ['user_id' => 3, 'status' => 'active', 'properties' => new \App\Models\PropertyList(['wizarr_users' => '5:anna:jellyfin'])]]);
    same(3, $play('Jelly A', $old), 'older Paywarr without the server: matched by the name, as before');
});

test('stats: the media server\'s own ID finds the account, whatever its name or server name', function () {
    [$identities, $names] = twoJellyfins();
    $stats = stats();
    same(['anna-b'], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Living room', 'remote' => 'GUID-B']], $identities, $names), 'by the ID, case and dashes aside; no server name needed');
    same(0, $stats->ambiguousAccounts, 'nothing unclear');
    same(['anna-a'], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna-renamed', 'id' => '1', 'server' => '', 'remote' => 'guid-a']], $identities, $names), 'renamed on the server: still theirs');
    same(['anna-a'], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Jelly A', 'remote' => 'guid-unknown']], $identities, $names), 'an ID Tracearr doesn\'t have: the names, as before');
    same([], $stats->matchIdentities([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Living room', 'remote' => 'guid-unknown']], $identities, $names), 'and still nothing when the names can\'t tell');
});

test('stats: an identity Tracearr shares with someone else gives only the customer\'s own plays', function () {
    $play = fn (string $account, string $title, int $daysAgo) => ['media_title' => $title, 'media_type' => 'movie', 'server_name' => 'Jelly A', 'duration_ms' => 3600000, 'percent_complete' => 100,
        'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - $daysAgo * 86400), 'user' => ['server_user_id' => $account], 'genres' => ['Drama']];
    stub('/_test/set', [
        'identities' => [['id' => 'mix', 'username' => 'anna', 'accounts' => [
            ['server_id' => 'srv-a', 'server_type' => 'jellyfin', 'server_user_id' => 'mix-1', 'external_user_id' => 'guid-a', 'username' => 'anna', 'removed_at' => null],
            ['server_id' => 'srv-b', 'server_type' => 'jellyfin', 'server_user_id' => 'mix-2', 'external_user_id' => 'guid-b', 'username' => 'bob', 'removed_at' => null]]]],
        'stats' => ['mix' => ['windows' => windows(99, 99, 99, 99, 99, 99), 'top_genres' => [['genre' => 'Horror', 'plays' => 99]]]],
        'history' => ['mix' => [$play('mix-1', 'Anna\'s film', 2), $play('mix-2', 'Bob\'s secret', 1), $play('mix-1', 'Older film', 20), ['media_title' => 'No account', 'media_type' => 'movie', 'started_at' => gmdate('Y-m-d\TH:i:s\Z')]]],
        'watched' => ['mix' => ['show' => [], 'movie' => [['media_type' => 'movie', 'title' => 'Bob\'s secret', 'watched_state' => 'watched', 'plays' => 1]]]],
    ]);
    $stats = stats()->statsFor([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Jelly A', 'remote' => 'guid-a']]);
    same([1, 2], [$stats['windows']['last_7']['plays'], $stats['windows']['all_time']['plays']], 'only anna\'s plays count, not the identity\'s totals');
    same(['Drama' => 2], $stats['genres'], 'genres from her plays');
    same(2, $stats['movies_watched'], 'her movies');
    same(['Anna\'s film', 'Older film'], array_column($stats['recent'], 'title'), 'bob\'s play and one without its account left out');
    ok(str_contains(stats()->pageHtml($stats, '/stats/poster/'), 'counted from your latest plays only'), 'the page says so');
    ok(!str_contains(json_encode($stats), 'Bob'), 'nothing of bob\'s anywhere');
    $history = stats()->historyFor([['type' => 'jellyfin', 'username' => 'anna', 'id' => '1', 'server' => 'Jelly A', 'remote' => 'guid-a']]);
    same(['Anna\'s film', 'Older film'], array_column($history['plays'], 'title'), 'the full history: hers only too');
});

test('admin data: the media server\'s own ID ties a play to its customer before any name', function () {
    $service = fn (int $user, string $server, string $remote) => (object) ['user_id' => $user, 'status' => 'active',
        'properties' => new \App\Models\PropertyList(['wizarr_users:1' => '5:anna:jellyfin', 'wizarr_server:1' => $server, 'wizarr_user_ids:1' => '5:' . $remote])];
    $stats = stats();
    $owners = $stats->accountOwners([$service(1, 'Living room', 'guid-a'), $service(2, 'Basement', 'guid-b')]);
    $hints = ['servers' => ['jelly a', 'jelly b'], 'externals' => ['acc-a' => 'guida', 'acc-b' => 'guidb']];
    $who = fn (string $server, string $account) => $stats->peopleTracearrPlay(['server_type' => 'jellyfin', 'server_name' => $server, 'user' => ['username' => 'anna', 'server_user_id' => $account], 'media_title' => 'x'], $owners, $hints)['who'];
    same([1, 2], [$who('Jelly A', 'acc-a'), $who('Jelly B', 'acc-b')], 'each by the ID, though no server name matches');
    same(null, $who('Jelly C', 'acc-c'), 'an account no customer has the ID of: no one');
});

test('stats: numbers from all the customer\'s identities, and never anyone else\'s', function () {
    tracearrWithCustomers();
    $stats = stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette'], ['type' => 'emby', 'username' => 'mette']]);
    same('ok', $stats['state'], 'found');
    same(['plays' => 3, 'watch_time_ms' => 4 * 3600000], $stats['windows']['last_7'], 'last 7 days summed');
    same(['Comedy' => 35, 'Drama' => 20], $stats['genres'], 'genres summed, most first');
    same(['A Film', 'Pilot'], array_column($stats['recent'], 'title'), 'history merged, newest first');
    same([2, 7], [$stats['movies_watched'], $stats['episodes_watched']], 'movies fully watched; a show on two servers counts its furthest progress');
    same([['The Show', 9, 7, 19]], array_map(fn ($s) => [$s['title'], $s['plays'], $s['watched'], $s['episodes']], $stats['shows']), 'one show across both servers, furthest progress');
    $requests = array_filter(state()['requests'], fn ($r) => !str_starts_with($r['path'], 'image:') && $r['path'] !== '/users');
    $asked = array_map(fn ($r) => $r['path'] . ' ' . ($r['query']['user_id'] ?? ''), $requests);
    ok(!array_filter($asked, fn ($p) => str_contains($p, 'u-ole')), 'Tracearr is never asked about another customer: ' . json_encode($asked));
    $watched = array_filter($requests, fn ($r) => $r['path'] === '/watched-media');
    ok(count($watched) === 4 && !array_filter($watched, fn ($r) => !in_array($r['query']['user_id'] ?? '', ['u-mette', 'u-mette-emby'], true)), 'watched media only ever for the customer\'s own identities');
});

test('stats: no media user yet, or nothing in Tracearr yet', function () {
    tracearrWithCustomers();
    same(['state' => 'no_access'], stats()->statsFor([]), 'no user');
    same(['state' => 'no_data'], stats()->statsFor([['type' => 'jellyfin', 'username' => 'newbie']]), 'not in Tracearr');
});

test('stats: Tracearr\'s users are read page by page', function () {
    $many = [];
    for ($i = 0; $i < 230; $i++) {
        $many[] = identity("u$i", [['jellyfin', "user$i"]]);
    }
    stub('/_test/set', ['identities' => $many]);
    same(['u229'], stats()->matchIdentities([['type' => 'jellyfin', 'username' => 'user229']], (new TracearrClient($GLOBALS['STUB'], 'trr_pub_test'))->users()), 'found on the third page');
});

test('stats: a wrong key or Tracearr down is reported plainly', function () {
    try {
        stats(['tracearr_api_key' => 'trr_pub_wrong'])->statsFor([['type' => 'jellyfin', 'username' => 'mette']]);
        $message = null;
    } catch (TracearrException $e) {
        $message = $e->getMessage();
    }
    ok(str_contains((string) $message, 'rejected the API key'), 'wrong key: ' . $message);
    try {
        stats(['tracearr_url' => 'http://127.0.0.1:1'])->statsFor([['type' => 'jellyfin', 'username' => 'mette']]);
        $message = null;
    } catch (TracearrException $e) {
        $message = $e->getMessage();
    }
    ok(str_contains((string) $message, 'Could not reach Tracearr'), 'down: ' . $message);
});

test('stats: the page shows the numbers, escapes what it prints, and speaks Danish', function () {
    tracearrWithCustomers();
    $html = stats()->pageHtml(stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette'], ['type' => 'emby', 'username' => 'mette']]));
    foreach (['My stats', 'Last 7 days', '4 h 0 min', '3 plays', '54 h 0 min', 'That is 2.3 days of watching', '2 movies', '7 episodes', 'Comedy', 'The Show', 'S01E02 · Pilot', 'A Film (2024)', 'Nov 12, 2026', 'width:55%', '7 of 19 episodes', 'When you watch'] as $needle) {
        ok(str_contains($html, $needle), "shows \"$needle\"");
    }
    same('Min statistik', inLocale('da', fn () => PaywarrStats::t('My stats')), 'Danish');
    ok(str_contains(inLocale('da', fn () => stats()->pageHtml(['state' => 'no_data'])), 'Intet set endnu'), 'Danish message');
    ok(str_contains(inLocale('da', fn () => stats()->pageHtml(stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette']]))), 'Det er 2,1 døgn'), 'Danish decimal comma');
    $evil = stats()->pageHtml(['state' => 'ok', 'windows' => windows(0, 0, 0, 0, 0, 0), 'genres' => ['<b>x</b>' => 1], 'movies_watched' => 0, 'episodes_watched' => 0,
        'shows' => [['title' => '<i>show</i>', 'plays' => 1, 'watched' => 1, 'episodes' => null, 'last' => '', 'poster' => 0]],
        'recent' => [['title' => '<script>', 'show' => '', 'season' => null, 'episode' => null, 'year' => null, 'type' => 'movie', 'server' => '', 'started_at' => '', 'percent' => null, 'watched_ms' => 0, 'device' => '<u>tv</u>', 'transcode' => null, 'poster' => 0]],
        'insights' => stats()->insights([['started_at' => '2026-11-10T20:00:00Z', 'watched_ms' => 60000, 'device' => '<u>tv</u>', 'transcode' => null]]), 'posters' => []], '/stats/poster/', '<em>Bo</em>');
    ok(!array_filter(['<script>', '<b>x</b>', '<i>show', '<u>tv', '<em>Bo'], fn ($tag) => str_contains($evil, $tag)), 'escaped');
    ok(str_contains(stats()->pageHtml(null), 'be loaded right now'), 'Tracearr down: a message, not an error page');
});

test('stats: posters come through Paymenter, only from Tracearr\'s image proxy and only the customer\'s own', function () {
    tracearrWithCustomers();
    $stats = stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette'], ['type' => 'emby', 'username' => 'mette']]);
    same(['/api/v1/images/proxy?server=s1&url=%2FItems%2Fshow%2FImages%2FPrimary&width=300&height=450&fallback=poster'], $stats['posters'], 'only proxy paths are kept, each once');
    same([[0, 1], 1], [array_column($stats['recent'], 'poster'), $stats['shows'][0]['poster']], 'plays and shows point at it by number');

    $image = stats()->posterFor($stats, 1);
    same('image/jpeg', $image['type'] ?? null, 'the image, as an image');
    ok(str_contains($image['body'] ?? '', '/Items/show/Images/Primary'), 'from Tracearr\'s proxy');
    same([null, null, null], [stats()->posterFor($stats, 0), stats()->posterFor($stats, -1), stats()->posterFor($stats, 99)], 'number 0, below, a number past the list');

    $html = stats()->pageHtml($stats, '/stats/poster/');
    $src = 'src="/stats/poster/1?v=' . PaywarrStats::posterKey($stats['posters'][0]) . '"';
    same(2, substr_count($html, $src), 'the show and its episode share the poster, with its fingerprint in the address');

    // The list changes (new plays): an address the browser kept still gets its own title's poster, never another's.
    $later = $stats;
    $later['posters'] = ['/api/v1/images/proxy?url=other', $stats['posters'][0]];
    ok(str_contains(stats()->posterFor($later, 1, PaywarrStats::posterKey($stats['posters'][0]))['body'] ?? '', '/Items/show/Images/Primary'), 'found by its fingerprint, not by number');
    same(null, stats()->posterFor($later, 1, 'not-a-poster'), 'an unknown fingerprint: nothing, rather than the wrong poster');
    same(2, substr_count($html, '<img '), 'an <img> only where there is a poster');
    ok(!str_contains($html, 'evil.example.com') && !str_contains($html, 'images/proxy'), 'no outside or Tracearr address in the page');
});

test('stats: the poster fetch refuses anything but an image from the proxy', function () {
    global $STUB;
    $client = new TracearrClient($STUB, 'trr_pub_test');
    stub('/_test/clear-requests');
    same(null, $client->poster('/api/v2/public/users'), 'another Tracearr path');
    same(null, $client->poster('http://evil.example.com/x'), 'another host');
    same([], state()['requests'], 'neither was even asked for');
    same(null, $client->poster('/api/v1/images/proxy?url=notimage'), 'not an image (e.g. a login page)');
    same(null, $client->poster('/api/v1/images/proxy?url=svg'), 'SVG, which can carry scripts');
    same('image/jpeg', $client->poster('/api/v1/images/proxy?url=ok')['type'] ?? null, 'a real image');
});

test('stats: history is read page by page, up to 200 plays per identity', function () {
    $plays = [];
    for ($i = 0; $i < 250; $i++) {
        $plays[] = ['media_title' => "Film $i", 'media_type' => 'movie', 'started_at' => sprintf('2026-10-%02dT20:00:00Z', 1 + $i % 28)];
    }
    stub('/_test/set', ['history' => ['u1' => $plays]]);
    $client = new TracearrClient($GLOBALS['STUB'], 'trr_pub_test');
    same(200, count($client->userHistory('u1')), '200 of 250');
    same(['Film 0', 'Film 199'], [$client->userHistory('u1')[0]['media_title'], $client->userHistory('u1')[199]['media_title']], 'in order, no page twice');
    same(30, count($client->userHistory('u1', 30)), 'a smaller maximum');
    $sizes = array_map(fn ($r) => (int) $r['query']['pageSize'], array_filter(state()['requests'], fn ($r) => $r['path'] === '/users/u1/history'));
    ok(max($sizes) <= 100, 'never more than Tracearr allows per page');
});

test('stats: "Recently watched" shows each show or movie once, at its latest play', function () {
    $episode = fn (string $show, int $n, string $at) => ['media_title' => "Episode $n", 'show_title' => $show, 'season_number' => 1, 'episode_number' => $n, 'media_type' => 'episode', 'started_at' => $at];
    stub('/_test/set', ['identities' => [identity('u1', [['jellyfin', 'mette']])], 'history' => ['u1' => [
        $episode('Show A', 3, '2026-11-13T21:00:00Z'), $episode('Show A', 2, '2026-11-13T20:00:00Z'),
        ['media_title' => 'Film', 'year' => 2020, 'media_type' => 'movie', 'started_at' => '2026-11-12T20:00:00Z'],
        $episode('show a', 1, '2026-11-11T20:00:00Z'),
        ['media_title' => 'Film', 'year' => 1990, 'media_type' => 'movie', 'started_at' => '2026-11-10T20:00:00Z'],
    ]]]);
    $recent = stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette']])['recent'];
    same([['Episode 3', 'Show A'], ['Film', ''], ['Film', '']], array_map(fn ($p) => [$p['title'], $p['show']], $recent), 'latest episode per show; a remake is another movie');
});

test('stats: when and where the customer watches, and streaks', function () {
    $play = fn (string $at, int $minutes, string $device = 'Living room TV', ?bool $transcode = false) => ['started_at' => $at, 'watched_ms' => $minutes * 60000, 'device' => $device, 'transcode' => $transcode];
    $insights = stats()->insights([
        $play('2026-11-14 21:00:00', 60),                  // Saturday evening
        $play('2026-11-13 08:00:00', 30, 'Phone', true),   // Friday morning
        $play('2026-11-12 14:00:00', 20),                  // Thursday afternoon
        $play('2026-11-12 02:00:00', 10, 'Phone', null),   // Thursday night
        $play('2026-11-01 20:00:00', 40, ''),              // Sunday, an earlier run of one day
        $play('not a date', 999),
    ], strtotime('2026-11-14 23:00:00'));
    same([1 => 0, 2 => 0, 3 => 0, 4 => 30, 5 => 30, 6 => 60, 7 => 40], $insights['weekdays'], 'minutes per weekday');
    same(['night' => 10, 'morning' => 30, 'afternoon' => 20, 'evening' => 100], $insights['dayparts'], 'minutes per time of day');
    same(['Living room TV' => 2, 'Phone' => 2], $insights['devices'], 'devices, most used first');
    same(75, $insights['direct_share'], 'direct play share of plays where it is known');
    same([3, 3], [$insights['current_streak'], $insights['longest_streak']], 'three days in a row up to today');
    same(30, count($insights['activity']), '30 calendar dates, including days without a play');
    same([1800000, 0, 3600000], array_map(fn ($date) => $insights['activity'][$date], ['2026-11-12', '2026-11-11', '2026-11-14']), 'daily watch time is summed');
    $snapshot = ['state' => 'ok', 'windows' => windows(0, 0, 0, 0, 0, 0), 'genres' => [], 'movies_watched' => 0,
        'episodes_watched' => 0, 'shows' => [], 'recent' => [], 'insights' => $insights];
    ok(str_contains(stats()->pageHtml($snapshot), '--ps-days:7'), 'shows seven dates by default');
    $month = stats()->pageHtml($snapshot, activityDays: 30);
    ok(str_contains($month, '--ps-days:30') && str_contains($month, 'View by date'), '30-day chart with a readable date table');
    same(0, stats()->insights([$play('2026-11-10 20:00:00', 5)], strtotime('2026-11-14 12:00:00'))['current_streak'], 'nothing since: no current streak');
    same(1, stats()->insights([$play('2026-11-13 20:00:00', 5)], strtotime('2026-11-14 12:00:00'))['current_streak'], 'yesterday still counts before today\'s first play');
});

/* ---------- Silo: numbers from Silo itself ---------- */

function siloStats(array $config = []): PaywarrStats
{
    global $STUB;

    return stats($config + ['silo_url' => $STUB . '/silo', 'silo_api_key' => 'sa_full']);
}

/** One play in Silo's playback history (AdminPlaybackHistoryEntry). */
function siloPlay(string $user, string $item, string $title, string $endedAt, array $extra = []): array
{
    return $extra + [
        'session_id' => 's-' . $item . $endedAt, 'user_id' => $user, 'username' => 'u' . $user, 'profile_id' => 'p', 'profile_name' => 'P',
        'media_item_id' => $item, 'media_file_id' => '1', 'media_title' => $title, 'media_type' => 'movie', 'play_method' => 'direct_play',
        'started_at' => date('Y-m-d\TH:i:s.000\Z', strtotime($endedAt) - 3600), 'ended_at' => $endedAt, 'watched_seconds' => 3000, 'duration_seconds' => 6000.0,
        'completed' => false, 'played_seconds' => 2400.0, 'series_title' => '', 'season_number' => null, 'episode_number' => null, 'measured' => true,
        'start_position_seconds' => 0, 'paused_seconds' => 0, 'measured_since' => null, 'measured_until' => null, 'client_ip' => null, 'device_id' => 'd',
        'device_platform' => 'tvOS', 'client_name' => 'Silo for Apple TV', 'client_version' => '1', 'video_decision' => 'direct', 'audio_decision' => 'direct',
        'end_reason' => 'stopped', 'lifecycle_seq' => 1,
    ];
}

/** Account 7 is the customer on Silo; account 8 is somebody else. */
function siloWithCustomers(): void
{
    $episode = fn (string $id, int $n, string $at, bool $done) => siloPlay('7', $id, "Episode $n", $at, ['media_type' => 'episode', 'series_title' => 'Glass Harbor', 'season_number' => 1, 'episode_number' => $n, 'completed' => $done]);
    stub('/_test/set', ['silo' => [
        'summary' => [
            '7' => ['7' => ['plays' => 3, 'watched_seconds' => 7200], '30' => ['plays' => 9, 'watched_seconds' => 36000], '365' => ['plays' => 40, 'watched_seconds' => 360000]],
            '8' => ['7' => ['plays' => 99, 'watched_seconds' => 999999], '30' => ['plays' => 99, 'watched_seconds' => 999999], '365' => ['plays' => 99, 'watched_seconds' => 999999]],
        ],
        'history' => [
            '7' => [
                $episode('ep-3', 3, '2026-11-13T21:00:00.000Z', false),
                siloPlay('7', 'mov-1', 'Arrival Point', '2026-11-12T21:00:00.000Z', ['completed' => true, 'video_decision' => 'transcode', 'client_name' => null, 'device_platform' => 'Android']),
                $episode('ep-2', 2, '2026-11-11T21:00:00.000Z', true),
                $episode('ep-1', 1, '2026-11-10T21:00:00.000Z', true),
                siloPlay('7', 'mov-2', 'Half Film', '2026-11-09T21:00:00.000Z'),
            ],
            '8' => [siloPlay('8', 'mov-9', 'Secret of 8', '2026-11-13T22:00:00.000Z', ['completed' => true])],
        ],
        'items' => [
            'ep-3' => ['type' => 'episode', 'title' => 'Episode 3', 'series_id' => 'ser-1', 'series_poster_url' => '/img/glass-harbor.jpg'],
            'ser-1' => ['type' => 'series', 'title' => 'Glass Harbor', 'episode_count' => 10, 'genres' => ['Drama', 'Mystery'], 'poster_url' => '/img/glass-harbor.jpg'],
            'mov-1' => ['type' => 'movie', 'title' => 'Arrival Point', 'genres' => ['Sci-Fi'], 'poster_url' => 'http://127.0.0.1:' . parse_url($GLOBALS['STUB'], PHP_URL_PORT) . '/s3/arrival.jpg?sig=x'],
            'mov-2' => ['type' => 'movie', 'title' => 'Half Film', 'genres' => ['Drama']],
        ],
    ]]);
}

test('silo: a Silo customer\'s numbers come from Silo, and only their own', function () {
    siloWithCustomers();
    $stats = siloStats()->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
    same('ok', $stats['state'], 'found');
    same([['plays' => 3, 'watch_time_ms' => 7200000], ['plays' => 40, 'watch_time_ms' => 360000000]], [$stats['windows']['last_7'], $stats['windows']['all_time']], 'Silo\'s watch summary');
    same('year', $stats['all_time'], 'Silo keeps a year, and the page says so');
    same(['Glass Harbor', 'Arrival Point', 'Half Film'], array_map(fn ($p) => $p['show'] ?: $p['title'], $stats['recent']), 'each show or movie once, newest first');
    same([1, 2], [$stats['movies_watched'], $stats['episodes_watched']], 'only finished movies and episodes count');
    same([['Glass Harbor', 3, 2, 10]], array_map(fn ($s) => [$s['title'], $s['plays'], $s['watched'], $s['episodes']], $stats['shows']), 'the show, with its size from Silo\'s catalog');
    same(['Drama' => 4, 'Mystery' => 3, 'Sci-Fi' => 1], $stats['genres'], 'genres from the catalog, weighted by plays');
    same(['Silo for Apple TV' => 4, 'Android' => 1], $stats['insights']['devices'], 'the app, or else the platform');
    same(80, $stats['insights']['direct_share'], 'direct play from video_decision');

    $asked = array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], 'silo:/api/v2/admin'));
    ok(!array_filter($asked, fn ($r) => str_contains($r['path'], '/users/8/') || ($r['query']['user_id'] ?? '7') !== '7'), 'Silo is never asked about another account: ' . json_encode(array_column($asked, 'path')));
    ok(!array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], '/users')), 'Tracearr is not asked about a Silo customer');
});

test('silo: plays of other accounts are dropped even if Silo ignored the filter', function () {
    siloWithCustomers();
    stub('/_test/set', ['silo' => ['ignore_user_filter' => true]]);
    $stats = siloStats()->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
    ok(!in_array('Secret of 8', array_column($stats['recent'], 'title'), true), 'account 8\'s play is not shown');
});

test('silo: posters come through Paymenter, from Silo\'s signed route or object storage', function () {
    siloWithCustomers();
    $stats = siloStats()->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
    same(['silo:ep-3', 'silo:mov-1', 'silo:mov-2'], $stats['posters'], 'by content ID, never by address');
    $series = siloStats()->posterFor($stats, 1);
    same('image/jpeg', $series['type'] ?? null, 'the series poster for an episode');
    ok(str_contains($series['body'], '/silo/img/glass-harbor.jpg'), 'from Silo\'s own route');
    ok(str_contains(siloStats()->posterFor($stats, 2)['body'] ?? '', '/s3/arrival.jpg'), 'from object storage');
    same(null, siloStats()->posterFor($stats, 3), 'no poster in the catalog: none');
    $images = array_values(array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], 'image:')));
    same(['Bearer sa_full', ''], array_column($images, 'auth'), 'the key goes to Silo only, never to object storage');
    $html = siloStats()->pageHtml($stats);
    ok(!str_contains($html, 's3') && !str_contains($html, 'silo:') && !str_contains($html, '/img/'), 'no Silo or storage address in the page');
    foreach (['/img/x.svg' => 'SVG, which can carry scripts', '/img/notimage' => 'not an image (a login page)', 'file:///etc/passwd' => 'not a web address'] as $url => $what) {
        stub('/_test/set', ['silo' => ['items' => ['mov-2' => ['type' => 'movie', 'title' => 'Half Film', 'poster_url' => $url]]]]);
        same(null, siloStats()->posterFor($stats, 3), $what);
    }
});

test('silo: a key with only admin:monitor:read still gives the numbers, without posters and genres', function () {
    siloWithCustomers();
    $stats = siloStats(['silo_api_key' => 'sa_monitor'])->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
    same(['ok', 40, [], null], [$stats['state'], $stats['windows']['all_time']['plays'], $stats['genres'], $stats['shows'][0]['episodes']], 'numbers, no catalog');
    same(null, siloStats(['silo_api_key' => 'sa_monitor'])->posterFor($stats, 1), 'no poster, no error');
});

test('silo: a customer on Silo and Jellyfin gets both added up', function () {
    tracearrWithCustomers();
    siloWithCustomers();
    $stats = siloStats()->statsFor([['type' => 'jellyfin', 'username' => 'mette', 'id' => '1'], ['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
    same(['plays' => 5, 'watch_time_ms' => 3 * 3600000 + 7200000], $stats['windows']['last_7'], 'Tracearr + Silo');
    same('all', $stats['all_time'], 'Tracearr has all time');
    ok(in_array('Pilot', array_column($stats['recent'], 'title'), true) && in_array('Arrival Point', array_column($stats['recent'], 'title'), true), 'plays from both');
});

test('outage: a source that is down shows its last numbers and says from when, the others as they are', function () {
    tracearrWithCustomers();
    siloWithCustomers();
    $accounts = [['type' => 'jellyfin', 'username' => 'mette', 'id' => '1'], ['type' => 'silo', 'username' => 'mette', 'id' => '7']];
    $before = siloStats()->statsFor($accounts);
    same([], $before['missing'], 'both answered: nothing missing');
    $kept = array_values(array_filter(\Illuminate\Support\Facades\Cache::$ttl, fn ($ttl, $key) => str_starts_with($key, 'paywarr-stats:last:'), ARRAY_FILTER_USE_BOTH));
    same([30 * 86400, 30 * 86400], $kept, 'each source\'s answer kept 30 days');

    $down = siloStats(['tracearr_url' => 'http://127.0.0.1:1'])->statsFor($accounts);
    same('ok', $down['state'], 'still a page');
    same(['Tracearr'], array_column($down['missing'], 'source'), 'Tracearr is the one missing');
    ok(abs($down['missing'][0]['at'] - time()) < 60, 'with when its numbers are from');
    same($before['windows'], $down['windows'], 'Tracearr\'s last numbers and Silo\'s new ones');
    $html = siloStats()->pageHtml($down);
    ok(str_contains($html, 'Tracearr can&#039;t be reached right now. Its numbers are from ' . date('M j, Y')), 'the page says so: ' . substr(strip_tags($html), 0, 300));
    ok(str_contains(implode(' ', \Illuminate\Support\Facades\Log::$warnings), 'Tracearr could not be read for a customer'), 'and the log');

    // Never read before: Silo's numbers alone, Tracearr said missing.
    \Illuminate\Support\Facades\Cache::$store = [];
    $first = siloStats(['tracearr_url' => 'http://127.0.0.1:1'])->statsFor($accounts);
    same([['source' => 'Tracearr', 'at' => null]], $first['missing'], 'no earlier numbers');
    same(siloStats()->statsFor([$accounts[1]])['windows'], $first['windows'], 'Silo\'s numbers only');
    ok(str_contains(siloStats()->pageHtml($first), 'Tracearr can&#039;t be reached right now, so its numbers are missing here.'), 'the page says what is missing');
    ok(!str_contains(siloStats()->pageHtml($before), 'reached right now'), 'no note when all answered');

    // Silo down, Tracearr up: the same the other way round.
    \Illuminate\Support\Facades\Cache::$store = [];
    siloStats()->statsFor($accounts);
    same(['Silo'], array_column(siloStats(['silo_url' => 'http://127.0.0.1:1'])->statsFor($accounts)['missing'], 'source'), 'Silo missing');

    // Only one source and it is down, never read before: the plain error, as before.
    \Illuminate\Support\Facades\Cache::$store = [];
    try {
        siloStats(['tracearr_url' => 'http://127.0.0.1:1'])->statsFor([$accounts[0]]);
        $message = null;
    } catch (TracearrException $e) {
        $message = $e->getMessage();
    }
    ok(str_contains((string) $message, 'Could not reach Tracearr'), 'nothing to show: ' . $message);
});

test('outage: numbers with a source missing are kept 1 minute, so the page recovers soon', function () {
    tracearrWithCustomers();
    $subscription = fn (int $user, array $properties) => (object) ['user_id' => $user, 'status' => 'active', 'product' => (object) ['server' => (object) ['extension' => 'Wizarr']], 'properties' => new \App\Models\PropertyList($properties)];
    \App\Models\Service::$rows = [$subscription(1, ['wizarr_users:1' => '1:mette:jellyfin'])];
    $forUser = fn (PaywarrStats $stats) => (new ReflectionMethod(PaywarrStats::class, 'statsForUser'))->invoke($stats, (object) ['id' => 1]);
    $forUser(stats());
    \Illuminate\Support\Facades\Cache::forget('paywarr-stats:v4:1');
    $down = $forUser(stats(['tracearr_url' => 'http://127.0.0.1:1']));
    same(['ok', ['Tracearr'], 60], [$down['state'], array_column($down['missing'], 'source'), \Illuminate\Support\Facades\Cache::$ttl['paywarr-stats:v4:1']], 'kept 1 minute');
});

/** The account check as lines "<state> <text>", per step title. */
function checkLines(PaywarrStats $stats, int $user): array
{
    $lines = [];
    foreach ($stats->accountCheck((object) ['id' => $user]) as $step) {
        $lines[$step['title']] = array_map(fn ($row) => $row['state'] . ' ' . $row['text'], $step['rows']);
    }

    return $lines;
}

test('account check: settings, the noted users, Tracearr and the page, and it asks afresh', function () {
    global $STUB;
    tracearrWithCustomers();
    $subscription = fn (int $user, string $status, array $properties) => (object) ['id' => 40 + $user, 'user_id' => $user, 'status' => $status,
        'product' => (object) ['name' => 'Gold', 'server' => (object) ['extension' => 'Wizarr', 'name' => 'Home', 'settings' => []]], 'properties' => new \App\Models\PropertyList($properties)];
    \App\Models\Service::$rows = [
        $subscription(1, 'active', ['wizarr_users:1' => '1:mette:jellyfin', 'wizarr_server:1' => 'Jellyfin']),
        $subscription(1, 'cancelled', []),
        $subscription(2, 'active', []),
        $subscription(3, 'active', ['wizarr_users:1' => '9:nobody:jellyfin']),
    ];
    \Illuminate\Support\Facades\Cache::put('paywarr-stats:v4:1', ['state' => 'old'], 600);
    $lines = checkLines(stats(), 1);
    same(['Settings', 'Subscriptions', 'Media servers', 'My stats'], array_keys($lines), 'four steps');
    same('ok Tracearr: set up (' . parse_url($STUB, PHP_URL_HOST) . ':' . parse_url($STUB, PHP_URL_PORT) . ')', $lines['Settings'][0], 'where it points: the host, not the whole address');
    same(['ok Subscription #41 "Gold" (active, server "Home", Wizarr): mette (jellyfin)', 'info Subscription #41 "Gold" (cancelled, server "Home", Wizarr): no media server user noted yet'],
        $lines['Subscriptions'], 'the users Paywarr noted; a cancelled one only noted');
    same(['ok Tracearr: found (1 user)'], $lines['Media servers'], 'found in Tracearr');
    ok(str_starts_with($lines['My stats'][0], 'ok My stats: 40 plays'), 'the page, read afresh: ' . $lines['My stats'][0]);
    same(null, \Illuminate\Support\Facades\Cache::get('paywarr-stats:v4:1'), 'the kept numbers are forgotten');

    $none = checkLines(stats(), 2);
    same(['Settings', 'Subscriptions'], array_keys($none), 'no users noted: it stops there');
    ok(str_starts_with($none['Subscriptions'][0], 'fail ') && str_contains($none['Subscriptions'][0], 'once the invitation is used'), 'an active one without users is the problem: ' . $none['Subscriptions'][0]);
    same('fail No active or suspended Paywarr subscription, so My stats has nothing to show.', checkLines(stats(), 9)['Subscriptions'][0], 'no subscription');

    $missing = checkLines(stats(), 3);
    same(['fail Tracearr: none of these users found. Is the username the same there, and is the server added?'], $missing['Media servers'], 'not in Tracearr');
    same('info My stats: nothing watched yet', $missing['My stats'][0], 'so nothing to show yet');
});

test('account check: Silo asked directly; a source that is down is a problem, and no API key is ever in a line', function () {
    global $STUB;
    tracearrWithCustomers();
    siloWithCustomers();
    $subscription = fn (int $user, array $properties) => (object) ['id' => 50 + $user, 'user_id' => $user, 'status' => 'suspended',
        'product' => (object) ['name' => 'Silo plan', 'server' => (object) ['extension' => 'Wizarr', 'name' => 'Silo', 'settings' => ['backend' => 'silo']]], 'properties' => new \App\Models\PropertyList($properties)];
    \App\Models\Service::$rows = [$subscription(1, ['wizarr_users:2' => '7:anna:silo', 'wizarr_users:1' => '1:mette:jellyfin'])];
    $lines = checkLines(siloStats(), 1);
    same('ok Subscription #51 "Silo plan" (suspended, server "Silo", Silo): anna (silo), mette (jellyfin)', $lines['Subscriptions'][0], 'a suspended subscription counts');
    same(['ok Silo user "anna", last 365 days in Silo: 40 finished plays, 100 h 0 min', 'ok Tracearr: found (1 user)'], $lines['Media servers'], 'Silo\'s own numbers, and Tracearr');

    // Tracearr down, its key in its address (as a mistyped setting can be): blanked everywhere.
    $key = 'trr_pub_secret123';
    $down = checkLines(stats(['tracearr_url' => 'http://127.0.0.1:1/' . $key, 'tracearr_api_key' => $key, 'silo_url' => $STUB . '/silo', 'silo_api_key' => 'sa_full']), 1);
    $all = implode("\n", array_merge(...array_values($down)));
    ok(!str_contains($all, $key) && !str_contains($all, 'sa_full'), 'no key in any line: ' . $all);
    ok((bool) preg_grep('/^fail Tracearr: Could not reach Tracearr at http:\/\/127\.0\.0\.1:1\/\*\*\*/', $down['Media servers']), 'Tracearr unreachable is a problem: ' . json_encode($down['Media servers']));
    ok(str_starts_with($down['My stats'][0], 'fail My stats: ') && str_contains($down['My stats'][0], 'Tracearr could not be reached'), 'the page without Tracearr: ' . $down['My stats'][0]);
});

test('history: every play of the customer\'s own accounts, newest first; never someone else\'s', function () {
    tracearrWithCustomers();
    siloWithCustomers();
    $accounts = [['type' => 'jellyfin', 'username' => 'mette', 'id' => '1'], ['type' => 'emby', 'username' => 'mette', 'id' => '2'], ['type' => 'silo', 'username' => 'anna', 'id' => '7']];
    $history = siloStats()->historyFor($accounts);
    same(['Episode 3', 'A Film', 'Arrival Point', 'Episode 2', 'Pilot', 'Episode 1', 'Half Film'], array_column($history['plays'], 'title'), 'Tracearr and Silo together, newest first');
    ok(str_contains(siloStats()->pageHtml(siloStats()->statsFor($accounts), '/stats/poster/', '', null, 7, '/stats'), 'href="/stats/history"'), 'My stats links to it ("See all")');
    same([[], false], [$history['missing'], $history['cut']], 'all read');
    $all = json_encode($history['plays']);
    ok(!str_contains($all, 'Ole') && !str_contains($all, 'Secret of 8'), 'nobody else\'s plays');
    ok(!str_contains($all, 'poster') && !str_contains($all, 'evil.example.com'), 'no poster addresses kept');
    same(['episode', 'movie'], [$history['plays'][0]['type'], $history['plays'][1]['type']], 'episodes and movies told apart');
    $asked = array_map(fn ($r) => $r['path'] . ' ' . ($r['query']['user_id'] ?? ''), state()['requests']);
    ok(!array_filter($asked, fn ($p) => str_contains($p, 'u-ole') || str_ends_with($p, ' 8')), 'never asked about another customer: ' . json_encode($asked));

    // Silo down: Tracearr's plays and Silo named; everything down: the error.
    $down = siloStats(['silo_url' => 'http://127.0.0.1:1'])->historyFor($accounts);
    same([['Silo'], ['A Film', 'Pilot']], [$down['missing'], array_column($down['plays'], 'title')], 'Silo down: the rest shown');
    try {
        stats(['tracearr_url' => 'http://127.0.0.1:1'])->historyFor([$accounts[0]]);
        $message = null;
    } catch (TracearrException $e) {
        $message = $e->getMessage();
    }
    ok(str_contains((string) $message, 'Could not reach Tracearr'), 'nothing read: the error, ' . $message);
});

test('history: search, period, server, movies or episodes and pages; anything not offered is ignored', function () {
    $now = strtotime('2026-12-05 12:00');
    $plays = [];
    for ($i = 0; $i < 60; $i++) {
        $plays[] = ['title' => 'Episode ' . $i, 'show' => $i % 2 ? 'Glass Harbor' : 'Andor', 'season' => 1, 'episode' => $i, 'year' => null, 'type' => 'episode',
            'server' => $i % 3 ? 'Jellyfin' : 'Silo', 'device' => 'TV', 'at' => $now - $i * 86400, 'percent' => 100, 'ms' => 1800000];
    }
    $plays[] = ['title' => '<script>alert(1)</script>', 'show' => '', 'season' => null, 'episode' => null, 'year' => 2024, 'type' => 'movie',
        'server' => 'Emby', 'device' => '', 'at' => $now - 400 * 86400, 'percent' => 40, 'ms' => 3600000];
    $history = ['plays' => $plays, 'missing' => [], 'cut' => false, 'at' => $now];
    $view = fn (array $query) => stats()->historyView($history, $query, $now);

    $all = $view([]);
    same([61, 1, 3, 25, ['Emby', 'Jellyfin', 'Silo']], [$all['total'], $all['page'], $all['pages'], count($all['rows']), $all['servers']], 'all, 25 per page');
    same(['Episode 50', 'Episode 59'], [$view(['page' => '3'])['rows'][0]['title'], $view(['page' => '3'])['rows'][9]['title']], 'page 3');
    same(3, $view(['page' => '99'])['page'], 'past the end: the last page');
    same(1, $view(['page' => ['x']])['page'], 'not a number: page 1');
    same(30, $view(['q' => 'glass'])['total'], 'search, any case');
    same(8, $view(['period' => '7'])['total'], 'last 7 days (today and 7 back)');
    same(20, $view(['server' => 'Silo'])['total'], 'one server');
    same([1, 60], [$view(['kind' => 'movie'])['total'], $view(['kind' => 'episode'])['total']], 'movies or episodes');
    same(['q' => '', 'period' => 'all', 'server' => '', 'kind' => ''], $view(['period' => '5', 'server' => 'Plex', 'kind' => 'music', 'q' => ['a']])['filters'], 'values not offered are ignored');
    same(100, mb_strlen($view(['q' => str_repeat('x', 500)])['filters']['q']), 'search cut at 100 characters');

    $html = stats()->historyHtml($history, $view(['kind' => 'movie']), '/stats');
    ok(!str_contains($html, '<script>alert') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt; (2024)'), 'titles escaped');
    $html = stats()->historyHtml($history, $view(['q' => 'glass', 'page' => '1']), '/stats');
    ok(str_contains($html, 'href="?q=glass&amp;page=2"') && !str_contains($html, 'rel="prev"'), 'the next page keeps the filters');
    ok(str_contains($html, '1–25 of 30 plays') && str_contains($html, 'Page 1 of 2'), 'where you are');
    ok(str_contains(stats()->historyHtml($history, $view(['q' => 'nothing like it']), '/stats'), 'No plays match these filters.'), 'nothing found');
    $gone = stats()->historyHtml(['missing' => ['Silo'], 'cut' => true] + $history, $view([]), '/stats');
    ok(str_contains($gone, 'Silo can&#039;t be reached right now, so its plays are missing here.') && str_contains($gone, 'latest 2,000 plays'), 'a source down and a cut history are said');
    ok(str_contains(stats()->historyHtml(null, null, '/stats'), 'can&#039;t be loaded right now'), 'nothing to show');
});

test('titles: by ID first, then name and year; a name-only copy joins its one ID twin', function () {
    $T = \Paymenter\Extensions\Others\PaywarrStats\TitleKey::class;
    same('media:abc', $T::of('X', 2020, ['media' => 'ABC', 'tmdb' => 5]), 'Tracearr\'s media ID first');
    same(['tvdb:7', 'tmdb:5', 'title:movie:dune|2021', 'title:show:dune|'], [$T::of('X', null, ['tvdb' => 7, 'tmdb' => 5]), $T::of('X', null, ['tmdb' => 5, 'tvdb' => 0]),
        $T::of(' Dune ', 2021, [], 'movie'), $T::of('Dune', null, [], 'show')], 'then TVDB, TMDB; else the name, the year and the kind');
    same(['media:s1', 'media:m1'], [$T::ofPlay(['media_type' => 'episode', 'show_title' => 'A', 'show_media_id' => 'S1', 'media_id' => 'E1']),
        $T::ofPlay(['media_type' => 'movie', 'media_title' => 'B', 'media_id' => 'M1', 'tmdb_id' => 9])], 'an episode is its show, a movie itself');
    $into = $T::fold([
        'media:a' => ['title' => 'Glass Harbor', 'kind' => 'show'],
        'title:show:glass harbor|' => ['title' => 'Glass Harbor', 'kind' => 'show'],
        'media:o1' => ['title' => 'The Office', 'year' => 2001, 'kind' => 'show'],
        'media:o2' => ['title' => 'The Office', 'year' => 2005, 'kind' => 'show'],
        'title:show:the office|' => ['title' => 'The Office', 'kind' => 'show'],
        'title:show:the office|2005' => ['title' => 'The Office', 'year' => 2005, 'kind' => 'show'],
        'title:movie:glass harbor|' => ['title' => 'Glass Harbor', 'kind' => 'movie'],
    ]);
    same('media:a', $into['title:show:glass harbor|'], 'one twin: joined');
    same('title:show:the office|', $into['title:show:the office|'], 'two of that name: stays apart');
    same('media:o2', $into['title:show:the office|2005'], 'the year tells which');
    same('title:movie:glass harbor|', $into['title:movie:glass harbor|'], 'a movie never joins a show');
    same(['a' => 'The Office (2001)', 'b' => 'The Office (2005)', 'c' => 'Dune'], $T::names(['a' => ['title' => 'The Office', 'year' => 2001], 'b' => ['title' => 'The Office', 'year' => 2005], 'c' => ['title' => 'Dune', 'year' => 2021]]), 'a year only where the name is shared');
});

test('titles: My stats groups shows by Tracearr\'s IDs: one show under two names counts once, two of one name stay two', function () {
    $play = fn (string $title, string $show, ?string $showId, string $at) => ['media_title' => $title, 'show_title' => $show, 'show_media_id' => $showId, 'media_type' => 'episode',
        'season_number' => 1, 'episode_number' => 1, 'server_name' => 'Jellyfin', 'started_at' => $at, 'percent_complete' => 100, 'duration_ms' => 1800000, 'poster_url' => ''];
    stub('/_test/set', [
        'identities' => [identity('u-mette', [['jellyfin', 'mette']]), identity('u-mette-emby', [['emby', 'mette']])],
        'stats' => ['u-mette' => ['windows' => windows(1, 1, 1, 1, 1, 1), 'top_genres' => []], 'u-mette-emby' => ['windows' => windows(1, 1, 1, 1, 1, 1), 'top_genres' => []]],
        'history' => [
            'u-mette' => [$play('Pilot', 'Andor', 'show-andor', '2026-11-10T20:00:00Z'), $play('Diversity Day', 'The Office', 'show-office-us', '2026-11-09T20:00:00Z'),
                $play('Downsizing', 'The Office', 'show-office-uk', '2026-11-08T20:00:00Z')],
            'u-mette-emby' => [$play('Kassa', 'Star Wars: Andor', 'show-andor', '2026-11-11T20:00:00Z')],
        ],
        'watched' => [
            'u-mette' => ['movie' => [], 'show' => [
                ['media_type' => 'show', 'media_id' => 'show-andor', 'title' => 'Andor', 'year' => 2022, 'tvdb_id' => 393189, 'plays' => 1, 'episodes_watched' => 1, 'episode_count' => 24, 'last_watched_day' => '2026-11-10', 'watched_state' => 'partial'],
                ['media_type' => 'show', 'media_id' => 'show-office-us', 'title' => 'The Office', 'year' => 2005, 'plays' => 1, 'episodes_watched' => 1, 'episode_count' => 201, 'last_watched_day' => '2026-11-09', 'watched_state' => 'partial'],
                ['media_type' => 'show', 'media_id' => 'show-office-uk', 'title' => 'The Office', 'year' => 2001, 'plays' => 1, 'episodes_watched' => 1, 'episode_count' => 14, 'last_watched_day' => '2026-11-08', 'watched_state' => 'partial'],
            ]],
            'u-mette-emby' => ['movie' => [], 'show' => [
                ['media_type' => 'show', 'media_id' => 'show-andor', 'title' => 'Star Wars: Andor', 'year' => 2022, 'plays' => 1, 'episodes_watched' => 2, 'episode_count' => 24, 'last_watched_day' => '2026-11-11', 'watched_state' => 'partial'],
            ]],
        ],
    ]);
    $stats = stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette'], ['type' => 'emby', 'username' => 'mette']]);
    $shows = array_column($stats['shows'], null, 'title');
    same(['Andor', 'The Office (2001)', 'The Office (2005)'], array_values(array_intersect(['Andor', 'Star Wars: Andor', 'The Office (2001)', 'The Office (2005)', 'The Office'], array_keys($shows))), 'Andor once, the two Offices with their years');
    same([2, 2, 24], [$shows['Andor']['plays'], $shows['Andor']['watched'], $shows['Andor']['episodes']], 'Andor: both servers\' plays, the furthest progress');
    same(3, count(array_filter($stats['recent'], fn ($p) => $p['show'] !== '')), 'recently watched: Andor once, each Office once');
    same(4, $stats['episodes_watched'], 'episodes: 2 of Andor (the furthest, not 1 + 2), 1 + 1 of the Offices');
});

test('titles: the admin pages count a show by its ID, and Silo\'s copy of it with it', function () {
    $now = time();
    $mk = fn (string $title, ?string $key, string $type = 'episode', ?int $year = null, string $source = 'jellyfin') => ['who' => 1, 'username' => 'u', 'server' => 'S', 'server_type' => $source, 'title' => $title, 'key' => $key, 'year' => $year, 'episode' => null, 'type' => $type,
        'ms' => 3600000, 'started' => $now - 3600, 'stopped' => $now, 'watched' => true, 'app' => '', 'device' => '', 'platform' => '', 'transcode' => null, 'genres' => [], 'profile' => ''];
    $plays = [
        $mk('Andor', 'media:andor'), $mk('Star Wars: Andor', 'media:andor'), $mk('Andor', 'title:show:andor|', 'episode', null, 'silo'),
        $mk('The Office', 'media:office-us'), $mk('The Office', 'media:office-uk'),
        $mk('Dune', 'media:dune-2021', 'movie', 2021), $mk('Dune', 'media:dune-1984', 'movie', 1984),
    ];
    $customers = [['id' => 1, 'name' => 'Mette', 'email' => 'm@example.com', 'status' => 'active']];
    $top = (new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats($plays, $customers, $now))->customer(1)['titles'] ?? null;
    ok(is_array($top), 'the customer\'s titles: ' . json_encode(array_keys((new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats($plays, $customers, $now))->customer(1) ?? [])));
    $by = array_map(fn ($t) => $t['title'] . ':' . $t['plays'], $top);
    sort($by);
    same(['Andor:3', 'Dune (1984):1', 'Dune (2021):1', 'The Office:1', 'The Office:1'], $by, 'Andor 3 times (two names, and Silo\'s), the Offices and Dunes apart');
});

test('silo: without Silo set up, a Silo customer sees "nothing yet", not an error', function () {
    siloWithCustomers();
    same(['state' => 'no_data'], stats()->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]), 'no Silo address');
    same(['state' => 'no_data'], siloStats()->statsFor([['type' => 'silo', 'username' => 'new', 'id' => '55']]), 'nothing watched yet');
});

test('silo: Silo down or a wrong key is reported plainly', function () {
    foreach ([['silo_url' => 'http://127.0.0.1:1'], ['silo_api_key' => 'sa_wrong']] as $i => $config) {
        try {
            siloStats($config)->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
            $message = null;
        } catch (TracearrException $e) {
            $message = $e->getMessage();
        }
        ok(str_contains((string) $message, ['Could not reach Silo', 'Silo rejected the API key'][$i]), 'message: ' . $message);
    }
});

test('silo: the page says "last 12 months" for Silo, in Danish too', function () {
    siloWithCustomers();
    $stats = siloStats()->statsFor([['type' => 'silo', 'username' => 'mette', 'id' => '7']]);
    ok(str_contains(siloStats()->pageHtml($stats), 'Last 12 months') && !str_contains(siloStats()->pageHtml($stats), 'All time'), 'English');
    ok(str_contains(inLocale('da', fn () => siloStats()->pageHtml($stats)), 'Seneste 12 måneder'), 'Danish');
});

test('stats: real numbers are kept 10 minutes, "nothing yet" only 1, so a first play shows up soon', function () {
    tracearrWithCustomers();
    $subscription = fn (int $user, array $properties) => (object) ['user_id' => $user, 'status' => 'active', 'product' => (object) ['server' => (object) ['extension' => 'Wizarr']], 'properties' => new \App\Models\PropertyList($properties)];
    \App\Models\Service::$rows = [
        $subscription(1, ['wizarr_users:1' => '1:mette:jellyfin']),
        $subscription(2, ['wizarr_users:1' => '5:newbie:jellyfin']),
    ];
    $forUser = fn (int $id) => (new ReflectionMethod(PaywarrStats::class, 'statsForUser'))->invoke(stats(), (object) ['id' => $id]);
    same(['ok', 600], [$forUser(1)['state'], \Illuminate\Support\Facades\Cache::$ttl['paywarr-stats:v4:1']], 'numbers: 10 minutes');
    same(['no_data', 60], [$forUser(2)['state'], \Illuminate\Support\Facades\Cache::$ttl['paywarr-stats:v4:2']], 'nothing yet: 1 minute');
    stub('/_test/clear-requests');
    $forUser(1);
    same([], state()['requests'], 'a kept answer asks Tracearr nothing');
});

test('stats: genres without plays are left out', function () {
    stub('/_test/set', ['identities' => [identity('u1', [['jellyfin', 'mette']])], 'stats' => ['u1' => ['windows' => windows(1, 1, 1, 1, 1, 1), 'top_genres' => [['genre' => 'Horror', 'plays' => 1], ['genre' => 'Action', 'plays' => 0]]]]]);
    same(['Horror' => 1], stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette', 'id' => '1']])['genres'], 'only genres watched');
});

test('stats: a first, short play reads well: "under 1 min", no "0 min a day", the last thing watched up top', function () {
    $play = ['title' => 'Ember Road', 'show' => '', 'season' => null, 'episode' => null, 'year' => 2025, 'type' => 'movie', 'server' => 'Silo', 'started_at' => '2026-11-14T15:00:00Z', 'percent' => 2, 'watched_ms' => 40000, 'device' => 'Silo Web', 'transcode' => false, 'poster' => 1];
    $short = ['plays' => 1, 'watch_time_ms' => 40000];
    $html = stats()->pageHtml(['state' => 'ok', 'all_time' => 'year', 'windows' => ['last_7' => $short, 'last_30' => $short, 'all_time' => $short], 'genres' => [], 'movies_watched' => 0, 'episodes_watched' => 0,
        'shows' => [], 'recent' => [$play], 'insights' => stats()->insights([$play]), 'posters' => ['x']], '/stats/poster/');
    ok(str_contains($html, '>Under 1 min<') && !str_contains($html, '>0 min<'), 'under 1 min');
    ok(!str_contains($html, 'a day'), 'no daily average of nothing');
    ok(str_contains($html, 'Last watched') && str_contains($html, 'class="ps-hero-bg"'), 'the last thing watched, poster behind');
    ok(str_contains($html, 'When you watch'), 'a short play still counts in the patterns');
    ok(str_contains($html, 'based on your latest play, '), 'one play, not "1 plays"');
});

/* ---------- the administrators' overview ---------- */

/** A Paymenter user; staff have admin.services.view. */
class FakeUser
{
    /** Staff: "View services" and "View viewing data"; else the $permissions given ('*' all). */
    public function __construct(private bool $staff, public int $id = 7, private array $permissions = []) {}

    public function hasPermission($permission): bool
    {
        $mine = $this->staff ? ['admin.services.view', PaywarrStats::PERMISSION] : $this->permissions;

        return in_array('*', $mine, true) || in_array($permission, $mine, true);
    }
}

/** The HTTP status a call stops with (abort()), or 200 when it returns. */
function statusOf(callable $call): int
{
    try {
        $call();

        return 200;
    } catch (Aborted $e) {
        return $e->getCode();
    }
}

/** One play in Tracearr's /history, $daysAgo days ago. */
function historyPlay(string $server, string $type, string $user, string $title, ?string $show, int $ms, int $daysAgo, string $poster = ''): array
{
    return ['server_name' => $server, 'server_type' => $type, 'user' => ['username' => $user], 'media_title' => $title, 'show_title' => $show,
        'media_type' => $show ? 'episode' : 'movie', 'duration_ms' => $ms, 'watched' => false, 'poster_url' => $poster,
        'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - $daysAgo * 86400 - 3600)];
}

/** Mette on Silo (account 7, active), Ole on Jellyfin (suspended), and Silo account 9 that no subscription has. */
function overviewFixture(): void
{
    tracearrWithCustomers();
    siloWithCustomers();
    $subscription = fn (string $first, string $email, string $product, string $status, array $properties) => (object) [
        'user_id' => $email, 'status' => $status, 'expires_at' => '2026-12-01 00:00:00',
        'user' => (object) ['first_name' => $first, 'last_name' => 'Test', 'email' => $email],
        'product' => (object) ['name' => $product, 'server' => (object) ['extension' => 'Wizarr']],
        'properties' => new \App\Models\PropertyList($properties),
    ];
    \App\Models\Service::$rows = [
        $subscription('Mette', 'mette@example.com', 'Silo Standard', 'active', ['wizarr_users:1' => '7:mette:silo']),
        $subscription('Ole', 'ole@example.com', 'Jellyfin Plus', 'suspended', ['wizarr_users:1' => '3:ole:jellyfin']),
        $subscription('Other', 'other@example.com', 'Plex', 'active', ['wizarr_users:2' => '4:other:plex']),
        $subscription('Two', 'two@example.com', 'Both', 'active', ['wizarr_users:1' => '5:two:jellyfin', 'wizarr_users:4' => '6:two:emby']),
        // Another extension's service is never read, whatever its properties look like.
        (object) ['user_id' => 'x', 'status' => 'active', 'expires_at' => null, 'user' => (object) ['email' => 'pt@example.com'], 'product' => (object) ['name' => 'Pterodactyl', 'server' => (object) ['extension' => 'Pterodactyl']], 'properties' => new \App\Models\PropertyList(['wizarr_users:1' => '7:mette:silo'])],
    ];
    stub('/_test/set', ['identities' => [...state()['identities'], identity('u-two', [['jellyfin', 'two'], ['emby', 'two']])],
        'stats' => state()['stats'] + ['u-two' => ['windows' => windows(1, 1, 2, 2, 3, 3), 'top_genres' => []]]]);
    $hour = gmdate('Y-m-d\TH:00:00.000\Z', time() - 3600);
    stub('/_test/set', [
        'silo' => [
            'sessions' => [
                ['session_id' => 's1', 'user_id' => '7', 'username' => 'mette', 'content_id' => 'ep-3', 'media_title' => 'Episode 3', 'media_type' => 'episode', 'series_name' => 'Glass Harbor', 'season_number' => 1, 'episode_number' => 3,
                    'episode_name' => 'Undertow', 'position_seconds' => 600, 'file_duration' => 2400, 'is_paused' => false, 'video_decision' => 'direct', 'client_label' => 'Living room TV'],
                ['session_id' => 's2', 'user_id' => '9', 'username' => 'stranger', 'content_id' => 'mov-1', 'media_title' => 'Arrival Point', 'media_type' => 'movie', 'position_seconds' => 60, 'file_duration' => 6000,
                    'is_paused' => true, 'video_decision' => 'transcode', 'client_name' => 'Silo Web'],
            ],
            'top' => [
                'titles' => [['media_item_id' => 'mov-1', 'title' => 'Arrival Point', 'media_type' => 'movie', 'plays' => 5, 'total_seconds' => 18000], ['media_item_id' => 'ser-1', 'title' => 'Glass Harbor', 'media_type' => 'series', 'plays' => 3, 'total_seconds' => 7200]],
                'profiles' => [['user_id' => '7', 'username' => 'mette', 'profile_id' => 'a', 'profile_name' => 'Main', 'plays' => 4, 'total_seconds' => 7200],
                    ['user_id' => '7', 'username' => 'mette', 'profile_id' => 'b', 'profile_name' => 'Kids', 'plays' => 1, 'total_seconds' => 600],
                    ['user_id' => '9', 'username' => 'stranger', 'profile_id' => 'c', 'profile_name' => 'S', 'plays' => 2, 'total_seconds' => 3600],
                    ['user_id' => '10', 'username' => 'idle', 'profile_id' => 'd', 'profile_name' => 'I', 'plays' => 0, 'total_seconds' => 0]],
            ],
            'accounts' => [['id' => '7', 'username' => 'mette', 'role' => 'user'], ['id' => '9', 'username' => 'stranger', 'role' => 'user'], ['id' => '10', 'username' => 'idle', 'role' => 'user'], ['id' => '1', 'username' => 'owner', 'role' => 'admin']],
            'buckets' => [['hour' => $hour, 'direct' => 2, 'remux' => 0, 'transcode' => 1], ['hour' => gmdate('Y-m-d\TH:00:00.000\Z', time() - 40 * 86400), 'direct' => 50, 'remux' => 0, 'transcode' => 0]],
        ],
        'streams' => [['server_type' => 'jellyfin', 'server_name' => 'Wafflehub Jellyfin', 'username' => 'Ole', 'media_title' => 'Pilot', 'show_title' => 'The Show', 'season_number' => 1, 'episode_number' => 1,
            'duration_ms' => 3600000, 'progress_ms' => 1800000, 'state' => 'paused', 'is_transcode' => false, 'device' => 'iPhone', 'poster_url' => '/api/v1/images/proxy?url=show'],
            ['server_type' => 'emby', 'server_name' => 'Emby', 'username' => '<b>evil</b>', 'media_title' => '<script>x</script>', 'duration_ms' => 0, 'state' => 'playing', 'is_transcode' => true, 'poster_url' => 'http://evil.example.com/x']],
        'servers' => [
            ['server_id' => 'srv-jellyfin', 'server_name' => 'Wafflehub Jellyfin', 'server_type' => 'jellyfin', 'status' => 'up', 'historical' => false, 'active_streams' => 1],
            ['server_id' => 'srv-emby', 'server_name' => 'Emby', 'server_type' => 'emby', 'status' => 'down', 'historical' => false, 'active_streams' => 1],
            ['server_id' => 'srv-plex', 'server_name' => 'Old Plex', 'server_type' => 'plex', 'status' => 'unknown', 'historical' => true, 'active_streams' => 0],
        ],
        'all_history' => [
            ...array_fill(0, 6, historyPlay('Wafflehub Jellyfin', 'jellyfin', 'ole', 'Pilot', 'The Show', 1500000, 2, '/api/v1/images/proxy?url=theshow')),
            historyPlay('Wafflehub Jellyfin', 'jellyfin', 'ole', 'Short Clip', null, 60000, 1),
            historyPlay('Wafflehub Jellyfin', 'jellyfin', 'two', 'Arrival Point', null, 1800000, 3, 'http://evil.example.com/p'),
            historyPlay('Wafflehub Jellyfin', 'jellyfin', 'two', 'Arrival Point', null, 1800000, 4),
            historyPlay('Old Plex', 'plex', 'grandma', 'Old Movie', null, 6000000, 5),
            historyPlay('Old Plex', 'plex', 'grandma', 'Ancient', null, 9000000, 45),
        ],
    ]);
}

function overviewStats(array $config = []): PaywarrStats
{

    return siloStats($config);
}

test('overview: who streams right now, as the customers behind the users', function () {
    overviewFixture();
    $overview = overviewStats()->overview();
    $streams = array_column($overview['streams'], null, 'title');
    same(['Mette Test', ['Silo Standard'], 'active', '2026-12-01'], [$streams['Glass Harbor']['customer']['name'], $streams['Glass Harbor']['customer']['products'], $streams['Glass Harbor']['customer']['status'], $streams['Glass Harbor']['customer']['paid_until']], 'Silo account 7 is Mette');
    same(['S01E03 · Undertow', 'Living room TV', false, false, 25], [$streams['Glass Harbor']['sub'], $streams['Glass Harbor']['device'], $streams['Glass Harbor']['transcode'], $streams['Glass Harbor']['paused'], $streams['Glass Harbor']['progress']], 'what and how');
    same(['Ole Test', 'suspended', true, 50], [$streams['The Show']['customer']['name'], $streams['The Show']['customer']['status'], $streams['The Show']['paused'], $streams['The Show']['progress']], 'Jellyfin user ole is Ole, paused, half way');
    same([true, 'stranger', true], [$streams['Arrival Point']['customer']['unknown'] ?? false, $streams['Arrival Point']['customer']['name'], $streams['Arrival Point']['transcode']], 'a Silo user without subscription is shown as such');
    $posters = $overview['posters'];
    sort($posters);
    same(['/api/v1/images/proxy?url=show', '/api/v1/images/proxy?url=theshow', 'silo:ep-3', 'silo:mov-1', 'silo:ser-1'], $posters, 'posters by number: Silo\'s and Tracearr\'s, nothing else');
    ok(!in_array('http://evil.example.com/x', $overview['posters'], true), 'never an outside address');
});

test('overview: playback diagnostics use reported decisions, codecs and buffering signals', function () {
    overviewFixture();
    $streams = state()['streams'];
    $streams[0]['video_decision'] = 'copy';
    $streams[0]['audio_decision'] = 'directplay';
    $streams[1] = array_replace($streams[1], [
        'state' => 'buffering', 'is_transcode' => true, 'video_decision' => 'transcode',
        'bitrate' => 6500, 'source_video_codec_display' => 'HEVC', 'stream_video_codec_display' => 'H.264',
        'source_audio_codec_display' => 'AAC', 'stream_audio_codec_display' => 'AAC',
        'transcode_info' => ['hwDecoding' => 'vaapi', 'hwEncoding' => 'qsv', 'speed' => 0.8, 'reasons' => ['<b>Incompatible codec</b>']],
    ]);
    $streams[] = array_replace($streams[0], ['media_title' => 'Other', 'show_title' => '', 'state' => 'buffering',
        'video_decision' => null, 'audio_decision' => null]);
    $silo = state()['silo'];
    $silo['sessions'][1] = array_replace($silo['sessions'][1], [
        'effective_play_method' => 'direct_stream', 'source_audio_codec' => 'opus', 'target_audio_codec' => 'ac3',
        'stream_bitrate_kbps' => 3100, 'transcode_hw_accel' => 'qsv', 'adaptation_reasons' => ['audio_codec_unsupported'],
    ]);
    stub('/_test/set', ['streams' => $streams, 'silo' => $silo]);
    $ext = overviewStats();
    $overview = $ext->overview();
    $active = array_column($overview['streams'], null, 'title');
    same('remux', $active['The Show']['playback'], 'copy is Direct Stream');
    same('direct', $active['Glass Harbor']['playback'], 'Silo reports direct playback');
    same('stream', $active['Arrival Point']['playback'], 'Silo copied video with converted audio');
    same('unknown', $active['Other']['playback'], 'absence of a decision does not imply Direct Play');
    $html = $ext->adminHtml($overview);
    foreach (['Buffering', 'HEVC → H.264', 'Audio AAC', '6.50 Mbps', 'Hardware decoding vaapi', 'Hardware encoding qsv',
        'Direct Stream', 'opus → ac3', '3.10 Mbps', 'Hardware acceleration qsv', 'Audio codec unsupported',
        '0.80×', 'Transcoding is slower than real-time playback.', 'The server reported buffering. The cause is unknown.', '&lt;b&gt;Incompatible codec&lt;/b&gt;'] as $label) {
        ok(str_contains($html, $label), 'shows ' . $label);
    }
});

test('playback check: only the customer\'s own streams, never a namesake on another server', function () {
    overviewFixture();
    $ext = overviewStats();
    $silo = $ext->playbackFor([['type' => 'silo', 'username' => 'mette', 'id' => '7', 'server' => 'Silo']]);
    same(['ok', ['Glass Harbor']], [$silo['state'], array_column($silo['streams'], 'title')], 'Silo by account ID: Mette\'s, not the stranger\'s');
    same(['Living room TV', 'direct', 'good'], [$silo['streams'][0]['device'], $silo['streams'][0]['playback'], $silo['streams'][0]['advice']['verdict']], 'how it plays');
    ok(!isset($silo['streams'][0]['user_id']) && !isset($silo['streams'][0]['username']), 'the account\'s ID and name stay out of the page');
    same([], $ext->playbackFor([['type' => 'silo', 'username' => 'stranger', 'id' => '8', 'server' => 'Silo']])['streams'], 'Silo: the same name with another ID is someone else');
    same(['The Show'], array_column($ext->playbackFor([['type' => 'jellyfin', 'username' => 'ole', 'id' => '1', 'server' => 'Wafflehub Jellyfin']])['streams'], 'title'), 'Jellyfin by name and server');
    same([], $ext->playbackFor([['type' => 'jellyfin', 'username' => 'ole', 'id' => '1', 'server' => 'Another Jellyfin']])['streams'], 'the same name on another server is someone else');
    same([], $ext->playbackFor([['type' => 'emby', 'username' => 'ole', 'id' => '1', 'server' => '']])['streams'], 'another kind of server');
    same('no_access', $ext->playbackFor([])['state'], 'no user yet');
});

test('playback check: why it is converted, in plain words, and what to do', function () {
    $t = fn (string $text, array $replace = []) => strtr($text, array_combine(array_map(fn ($k) => ':' . $k, array_keys($replace)), array_values($replace)) ?: []);
    $advice = \Paymenter\Extensions\Others\PaywarrStats\PlaybackCheck::advice(['playback' => 'transcode', 'speed' => 0.7,
        'transcode_reasons' => ['SubtitleCodecNotSupported', 'VideoCodecNotSupported', 'ContainerBitrateExceedsLimit', 'Audio codec unsupported', 'Something new']], $t);
    same('converting', $advice['verdict'], 'converted');
    foreach (['The subtitles are drawn into the picture.', 'Your device can\'t play this picture format (for example HEVC, HDR or 4K).',
        'The quality chosen in the app is lower than the file\'s.', 'Your device can\'t play this sound format.', 'The server says: Something new',
        'The server converts slower than you watch, so it has to stop and load.'] as $why) {
        ok(in_array($why, $advice['why'], true), 'why: ' . $why);
    }
    ok((bool) array_filter($advice['tips'], fn ($tip) => str_contains($tip, 'Turn subtitles off')), 'what to do about subtitles');
    ok((bool) array_filter($advice['tips'], fn ($tip) => str_contains($tip, 'Original or Maximum')), 'what to do about the quality');
    same(['good', [], []], (fn ($a) => [$a['verdict'], $a['why'], $a['tips']])(\Paymenter\Extensions\Others\PaywarrStats\PlaybackCheck::advice(['playback' => 'direct'], $t)), 'direct play: nothing to do');
    $none = \Paymenter\Extensions\Others\PaywarrStats\PlaybackCheck::advice(['playback' => 'transcode'], $t);
    ok($none['why'] === [] && str_contains($none['tips'][0], 'Original or Maximum'), 'converted without a reason: the general advice');
    same(['unknown'], [\Paymenter\Extensions\Others\PaywarrStats\PlaybackCheck::advice(['playback' => 'unknown', 'buffering' => true], $t)['verdict']], 'no decision is not called direct play');
});

test('playback check: the page escapes what the servers send, and says when nothing plays', function () {
    overviewFixture();
    $streams = state()['streams'];
    $streams[1] = array_replace($streams[1], ['server_name' => 'Emby', 'username' => 'ole', 'video_decision' => 'transcode', 'device' => '<img src=x>',
        'transcode_info' => ['reasons' => ['<b>Odd</b>']]]);
    stub('/_test/set', ['streams' => $streams]);
    $ext = overviewStats();
    $html = $ext->playbackHtml($ext->playbackFor([['type' => 'emby', 'username' => 'ole', 'id' => '1', 'server' => 'Emby']]), '/stats');
    ok(str_contains($html, '&lt;script&gt;x&lt;/script&gt;') && str_contains($html, '&lt;img src=x&gt;') && str_contains($html, '&lt;b&gt;Odd&lt;/b&gt;'), 'escaped');
    ok(!str_contains($html, '<script>x') && !str_contains($html, '<img src=x>'), 'nothing of theirs as HTML');
    ok(str_contains($html, 'Converted') && str_contains($html, 'What you can do'), 'the verdict and the advice');
    ok(str_contains($ext->playbackHtml($ext->playbackFor([['type' => 'plex', 'username' => 'nobody', 'id' => '1', 'server' => '']]), '/stats'), 'Nothing is playing on your user right now'), 'nothing playing');
    ok(str_contains($ext->playbackHtml(null, '/stats'), 'can&#039;t be checked right now'), 'a source down');
});

test('overview: most watched titles, both sources together, with who watched them where, and plays per day per server', function () {
    overviewFixture();
    $overview = overviewStats()->overview();
    same([['Arrival Point', 7, ['Two Test'], ['Silo', 'Wafflehub Jellyfin']], ['The Show', 6, ['Ole Test'], ['Wafflehub Jellyfin']], ['Glass Harbor', 3, [], ['Silo']], ['Old Movie', 1, ['grandma'], ['Old Plex']]],
        array_map(fn ($t) => [$t['title'], $t['plays'], $t['viewers'], $t['servers']], $overview['titles']), 'merged by title, most plays first; viewers as customers, or their username');
    ok($overview['titles'][0]['poster'] > 0, 'Silo\'s poster for a title Tracearr also has');
    same('/api/v1/images/proxy?url=theshow', $overview['posters'][$overview['titles'][1]['poster'] - 1] ?? null, 'Tracearr\'s titles get the poster of their latest play');
    ok(!in_array('http://evil.example.com/p', $overview['posters'], true), 'only from Tracearr\'s image proxy');
    $perServer = array_reduce($overview['days'], function ($sum, $day) { foreach ($day as $k => $n) { $sum[$k] = ($sum[$k] ?? 0) + $n; } return $sum; }, []);
    ksort($perServer);
    same(['Old Plex' => 1, 'Silo' => 3, 'Wafflehub Jellyfin' => 8], $perServer,
        'per server: Silo\'s hourly buckets, Tracearr\'s plays of 2 minutes or more, last 30 days only');
    same(30, count($overview['days']), '30 days');
    $history = array_values(array_filter(state()['requests'], fn ($r) => $r['path'] === '/history'));
    ok(isset($history[0]['query']['since']) && abs(strtotime($history[0]['query']['since']) - (time() - 30 * 86400)) < 120, 'Tracearr\'s history since 30 days ago');
    same([], array_values(array_filter(state()['requests'], fn ($r) => in_array($r['path'], ['/top-media', 'v1:/activity'], true) || str_ends_with($r['path'], '/stats'))), 'one history instead of top lists, activity and a call per user');
});

test('overview: media servers, with users, customers, streams, plays and status', function () {
    overviewFixture();
    $servers = array_column(overviewStats()->overview()['servers'], null, 'name');
    same(['Wafflehub Jellyfin', 'Silo', 'Emby', 'Old Plex'], array_keys($servers), 'live servers by plays, history-only last');
    same([3, 2, 1, 8, 'up'], [$servers['Wafflehub Jellyfin']['users'], $servers['Wafflehub Jellyfin']['customers'], $servers['Wafflehub Jellyfin']['streams'], $servers['Wafflehub Jellyfin']['plays'], $servers['Wafflehub Jellyfin']['status']], 'Jellyfin');
    same([3, 1, 2, 3, 11400000], [$servers['Silo']['users'], $servers['Silo']['customers'], $servers['Silo']['streams'], $servers['Silo']['plays'], $servers['Silo']['watch_ms']], 'Silo: accounts without the admin');
    same([true, 1], [$servers['Old Plex']['historical'], $servers['Old Plex']['plays']], 'imported history');
    same('down', $servers['Emby']['status'], 'Emby down');
    \Illuminate\Support\Facades\Cache::$store = [];
    $monitor = overviewStats(['silo_api_key' => 'sa_monitor'])->overview();
    same([null, []], [array_column($monitor['servers'], null, 'name')['Silo']['users'], $monitor['errors']], 'a monitoring key can\'t list accounts: no count, no error');
});

test('overview: most active, everyone on the servers; users without a subscription are flagged', function () {
    overviewFixture();
    $overview = overviewStats()->overview();
    $people = $overview['people'];
    same([['Ole Test', 6, 9060000, false], ['Mette Test', 5, 7800000, false], ['grandma', 1, 6000000, true], ['stranger', 2, 3600000, true], ['Two Test', 2, 3600000, false]],
        array_map(fn ($p) => [$p['name'], $p['plays'], $p['watch_ms'], !empty($p['unknown'])], $people),
        'by watch time; two Silo profiles are one customer; a short play adds minutes, not a play; nobody without plays or minutes');
    same(3, $overview['paying'], 'customers with an active subscription (Mette, Other, Two)');
    $html = overviewStats()->adminHtml($overview);
    same('8 h 21 min', preg_match('~Watch time</div><div class="ps-value">([^<]+)~', $html, $m) ? $m[1] : '?', 'Watch time counts everyone');
});

test('overview: only staff, the page escapes what it prints, and Danish', function () {
    overviewFixture();
    same([false, false, true], [PaywarrStats::isAdmin(null), PaywarrStats::isAdmin(new FakeUser(false)), PaywarrStats::isAdmin(new FakeUser(true))], 'staff with the permissions');
    $html = overviewStats()->adminHtml(overviewStats()->overview());
    foreach (['Stats overview', 'Streaming now', 'Mette Test', 'Silo Standard', 'No subscription', 'Converting', 'Most watched, last 30 days', 'Most active, last 30 days', 'Plays per day',
        'class="ps-server"', 'Wafflehub Jellyfin</span>', '2 Silo, 1 Emby, 1 Wafflehub Jellyfin'] as $needle) {
        ok(str_contains($html, $needle), "shows \"$needle\"");
    }
    ok(!str_contains($html, '<script>x') && !str_contains($html, '<b>evil'), 'escaped');
    ok(!str_contains($html, 'silo:') && !str_contains($html, 'images/proxy') && !str_contains($html, 'evil.example.com'), 'no addresses');
    ok(preg_match('~src="/stats/admin/poster/\d+\?v=[0-9a-f]{12}"~', $html) === 1, 'posters by number, with their fingerprint');
    ok(str_contains(inLocale('da', fn () => overviewStats()->adminHtml(overviewStats()->overview())), 'Ser lige nu'), 'Danish');
});

test('viewing data: its own permission, checked on the pages, the overview and its posters', function () {
    overviewFixture();
    $services = new FakeUser(false, 7, ['admin.services.view']);
    $viewing = new FakeUser(false, 7, [PaywarrStats::PERMISSION]);
    same([false, false, true, true], array_map(fn ($u) => PaywarrStats::isAdmin($u), [$services, $viewing, new FakeUser(false, 7, ['admin.services.view', PaywarrStats::PERMISSION]), new FakeUser(false, 7, ['*'])]),
        'only "View services" or only the new one: no; both, or all permissions: yes');
    // The three admin pages share StatsPage's canAccess(); Filament asks it on opening and on every
    // Livewire request (tests/integration checks that in a running Paymenter).
    require_once __DIR__ . '/../../extensions/Others/PaywarrStats/Admin/StatsPage.php';
    $page = new class
    {
        use \Paymenter\Extensions\Others\PaywarrStats\Admin\StatsPage;
    };
    foreach ([[null, 404, false], [$services, 404, false], [$viewing, 404, false], [new FakeUser(true), 200, true]] as [$user, $route, $menu]) {
        \Illuminate\Support\Facades\Auth::$user = $user;
        $who = $user === null ? 'signed out' : ($menu ? 'staff with the permission' : 'staff without it');
        same($route, statusOf(fn () => overviewStats()->adminPage()), $who . ': /stats/admin');
        if ($route === 404) {
            same(404, statusOf(fn () => overviewStats()->adminPoster(1)), $who . ': /stats/admin/poster/1');
        }
        same($menu, $page::canAccess(), $who . ': the admin pages');
    }
    \Illuminate\Support\Facades\Auth::$user = null;
    \Illuminate\Support\Facades\Event::$listeners = [];
    stats()->boot();
    $offered = array_merge(...array_map(fn ($l) => $l[1](), array_values(array_filter(\Illuminate\Support\Facades\Event::$listeners, fn ($l) => $l[0] === 'permissions'))));
    same([PaywarrStats::PERMISSION => 'View viewing data (Paywarr Stats)'], $offered, 'offered under Admin → Roles');
});

test('overview: summary cards have stable layout identities and keyboard controls', function () {
    overviewFixture();
    $ext = overviewStats();
    $html = $ext->adminHtml($ext->overview(), '/posters/', 42);
    ok(str_contains($html, 'data-stats-widgets="42"'), 'saved layout belongs to one staff account');
    foreach (['live', 'plays', 'watch-time', 'viewers'] as $widget) {
        same(1, substr_count($html, 'data-widget="' . $widget . '"'), 'stable ID for ' . $widget);
    }
    ok(str_contains($html, 'aria-label="Move Streaming now earlier"') && str_contains($html, 'aria-label="Width of Streaming now"'), 'controls have accessible labels');
    ok(str_contains($html, 'localStorage.setItem'), 'the packaged script stores settings in the browser');
});

test('overview: one source down still shows the other, with the reason', function () {
    overviewFixture();
    $overview = overviewStats(['tracearr_url' => 'http://127.0.0.1:1'])->overview();
    ok(str_contains(implode(' ', $overview['errors']), 'Tracearr: Could not reach Tracearr'), 'reason: ' . json_encode($overview['errors']));
    $titles = array_column($overview['streams'], 'title');
    sort($titles);
    same(['Arrival Point', 'Glass Harbor'], $titles, 'Silo still answers');
    \Illuminate\Support\Facades\Cache::$store = [];
    same([], overviewStats(['silo_url' => '', 'tracearr_url' => ''])->overview()['streams'], 'nothing set up: an empty overview, no error');
});

test('overview: kept for a minute', function () {
    overviewFixture();
    overviewStats()->overview();
    same(60, \Illuminate\Support\Facades\Cache::$ttl['paywarr-stats:admin:v2'], 'a minute');
    stub('/_test/clear-requests');
    overviewStats()->overview();
    same([], state()['requests'], 'asked nothing the second time');
});

test('stats: boot adds "My stats" for subscribers and "Stats overview" for staff', function () {
    \Illuminate\Support\Facades\Route::$routes = [];
    \Illuminate\Support\Facades\Event::$listeners = [];
    stats()->boot();
    $items = fn () => array_map(fn ($l) => $l[1](), array_values(array_filter(\Illuminate\Support\Facades\Event::$listeners, fn ($l) => $l[0] === 'navigation.dashboard')));
    \Illuminate\Support\Facades\Cache::$store['paywarr-stats:has-subscription:7'] = true;
    \Illuminate\Support\Facades\Cache::$store['paywarr-stats:has-subscription:8'] = false;
    \Illuminate\Support\Facades\Auth::$user = new FakeUser(false);
    same([['My stats', 'extensions.paywarr-stats', 'ri-bar-chart-2', true], ['Stats overview', 'extensions.paywarr-stats.admin', 'ri-dashboard-3', false]],
        array_map(fn ($i) => [$i['name'], $i['route'], $i['icon'], $i['condition']], $items()), 'a customer with a subscription');
    \Illuminate\Support\Facades\Auth::$user = new FakeUser(false, 8);
    same([false, false], array_column($items(), 'condition'), 'a customer without one sees neither');
    \Illuminate\Support\Facades\Auth::$user = new FakeUser(true, 8);
    same([false, true], array_column($items(), 'condition'), 'staff without a subscription: only the overview');
    \Illuminate\Support\Facades\Auth::$user = null;
    unset(\Illuminate\Support\Facades\Cache::$store['paywarr-stats:has-subscription:7'], \Illuminate\Support\Facades\Cache::$store['paywarr-stats:has-subscription:8']);

    $routes = \Illuminate\Support\Facades\Route::$routes;
    same([
        'GET stats extensions.paywarr-stats', 'GET stats/history extensions.paywarr-stats.history', 'GET stats/playback extensions.paywarr-stats.playback',
        'GET stats/poster/{number} extensions.paywarr-stats.poster',
        'GET stats/admin extensions.paywarr-stats.admin', 'GET stats/admin/poster/{number} extensions.paywarr-stats.admin.poster',
    ], array_map(fn ($r) => $r->method . ' ' . $r->uri . ' ' . $r->name, $routes), 'routes');
    same(['web', 'auth'], $routes[0]->middleware, 'logged-in customers only');
    // Each limit with its own key: Laravel otherwise counts every limited page of a customer together (also Paywarr's).
    same(['web', 'auth', 'throttle:60,1,paywarr-stats-history'], $routes[1]->middleware, 'the history: logged in, throttled');
    same(['web', 'auth', 'throttle:20,1,paywarr-stats-playback'], $routes[2]->middleware, 'the playback check: logged in, throttled (read fresh)');
    same([['web', 'auth', 'throttle:120,1,paywarr-stats-poster'], ['number' => '[0-9]+']], [$routes[3]->middleware, $routes[3]->wheres], 'posters: logged in, throttled, by number only');
    same([['web', 'auth'], ['web', 'auth', 'throttle:240,1,paywarr-stats-admin-poster'], ['number' => '[0-9]+']], [$routes[4]->middleware, $routes[5]->middleware, $routes[5]->wheres], 'the overview: logged in; staff checked in the page');
});

// New texts may stay English (CLAUDE.md: the owner stopped adding Danish); a Danish line must still be in use.
test('stats: every Danish translation is still in use', function () {
    $code = file_get_contents(__DIR__ . '/../../extensions/Others/PaywarrStats/PaywarrStats.php');
    foreach (glob(__DIR__ . '/../../extensions/Others/PaywarrStats/Concerns/*.php') as $file) {
        $code .= file_get_contents($file);
    }
    preg_match_all('/self::t\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $code, $m);
    $used = array_unique(array_map(fn ($t) => strtr($t, ['\\\\' => '\\', "\\'" => "'"]), $m[1]));
    $danish = json_decode(file_get_contents(__DIR__ . '/../../extensions/Others/PaywarrStats/lang/da.json'), true);
    same([], array_values(array_diff(array_keys($danish), $used)), 'not used');
});

/* ---------- business ---------- */

/** A Paywarr subscription as BusinessOverview reads it. */
function sub(array $overrides = []): array
{
    return $overrides + ['id' => 1, 'status' => 'active', 'server' => 'Silo', 'product' => 'Silo Standard', 'price' => 50.0, 'quantity' => 1, 'currency' => 'DKK',
        'plan_type' => 'recurring', 'period' => 1, 'unit' => 'month', 'created_at' => time() - 90 * 86400, 'cancelled_at' => null, 'expires_at' => time() + 20 * 86400,
        'trial' => false, 'trial_ended' => false, 'trial_converted' => false, 'name' => 'Mette', 'email' => 'mette@example.com', 'discord' => true,
        'discord_left' => null, 'discord_suspended' => false];
}

function business(array $services, array $invoices = [], array $watching = [], ?array $requests = null): array
{
    return (new \Paymenter\Extensions\Others\PaywarrStats\BusinessOverview)->gather($services, $invoices, $watching, $requests);
}

test('business: subscriptions and customers per server, trials kept apart', function () {
    $b = business([
        sub(), sub(['email' => 'ole@example.com', 'status' => 'suspended']), sub(['server' => 'Jellyfin', 'email' => 'two@example.com']),
        sub(['server' => 'Jellyfin', 'email' => 'two@example.com', 'product' => 'Extra']), sub(['status' => 'cancelled', 'email' => 'x@example.com']), sub(['status' => 'pending', 'email' => 'p@example.com']),
        sub(['trial' => true, 'email' => 't@example.com', 'price' => 0, 'plan_type' => 'free']),
    ]);
    same([['Jellyfin', 2, 0, 0, 0, 0, 1], ['Silo', 1, 1, 1, 1, 1, 2]], array_map(fn ($r) => [$r['name'], $r['active'], $r['trials'], $r['suspended'], $r['pending'], $r['cancelled'], $r['customers']], $b['servers']),
        'by server; one customer with two subscriptions counts once; a running trial is a trial, and its customer counts');
    same(2, $b['paying'], 'paying customers: Mette and Two');
});

test('business: trials running, ended and bought, with the share that became paying', function () {
    $b = business([sub(['trial' => true]), sub(['trial' => true, 'trial_ended' => true, 'status' => 'cancelled']), sub(['trial' => true, 'trial_ended' => true, 'status' => 'cancelled']),
        sub(['trial' => true, 'trial_converted' => true, 'status' => 'cancelled']), sub(['trial' => true, 'trial_converted' => true, 'trial_ended' => true, 'status' => 'cancelled'])]);
    same(['running' => 1, 'ended' => 2, 'converted' => 2, 'rate' => 50], $b['trials'], '2 of 4 finished trials bought');
    same(null, business([sub(['trial' => true])])['trials']['rate'], 'no rate before a trial has ended');
});

test('business: monthly revenue per currency and product, from the billing period', function () {
    $b = business([sub(['price' => 600, 'unit' => 'year', 'product' => 'Yearly']), sub(['price' => 99, 'quantity' => 2, 'product' => 'Family']), sub(['price' => 10, 'unit' => 'week', 'product' => 'Weekly']),
        sub(['price' => 300, 'period' => 3, 'product' => 'Quarter']), sub(['price' => 0, 'plan_type' => 'free', 'product' => 'Free']), sub(['price' => 500, 'plan_type' => 'one-time', 'product' => 'Once']),
        sub(['price' => 20, 'currency' => 'EUR', 'product' => 'Euro']), sub(['price' => 999, 'status' => 'suspended', 'product' => 'Suspended']), sub(['price' => 50, 'trial' => true, 'product' => 'Trial'])]);
    same(['DKK' => 50 + 198 + 100 + round(10 * 30 / 7, 6), 'EUR' => 20.0], array_map(fn ($v) => round($v, 6), $b['revenue']), 'yearly / 12, x2 quantity, quarterly / 3, weekly x 30/7; free, one-time, suspended and trials left out');
    same(['Family', 'Quarter', 'Yearly', 'Weekly', 'Euro'], array_column($b['products'], 'product'), 'products by revenue');
});

test('business: unpaid invoices, growth and renewals in the next 7 days', function () {
    $now = time();
    $b = business([
        sub(['created_at' => $now - 5 * 86400]), sub(['created_at' => $now - 40 * 86400, 'expires_at' => $now + 3 * 86400, 'name' => 'Soon']),
        sub(['trial' => true, 'created_at' => $now - 2 * 86400]), sub(['status' => 'cancelled', 'cancelled_at' => $now - 86400]), sub(['status' => 'cancelled', 'cancelled_at' => $now - 60 * 86400]),
        sub(['expires_at' => $now + 2 * 86400, 'plan_type' => 'one-time', 'name' => 'Once']),
    ], [['status' => 'pending', 'total' => 99.0, 'currency' => 'DKK', 'due_at' => $now - 86400], ['status' => 'pending', 'total' => 50.0, 'currency' => 'DKK', 'due_at' => $now + 86400],
        ['status' => 'paid', 'total' => 10.0, 'currency' => 'DKK', 'due_at' => null]]);
    same(['count' => 2, 'overdue' => 1, 'amounts' => ['DKK' => 149.0]], $b['unpaid'], 'unpaid, one overdue');
    same(['new' => 1, 'new_trials' => 1, 'cancelled' => 1], $b['growth'], 'last 30 days');
    same(['Soon'], array_column($b['renewals'], 'name'), 'renews within 7 days; a one-time plan does not renew');
});

test('business: paying customers who watch nothing, Discord and requests', function () {
    $now = time();
    $b = business([sub(), sub(['email' => 'ole@example.com', 'name' => 'Ole', 'discord' => false]), sub(['email' => 'two@example.com', 'name' => 'Two', 'discord_left' => $now - 3600]),
        sub(['email' => 'gone@example.com', 'status' => 'suspended', 'discord_suspended' => true])],
        [], ['METTE@example.com'], [['name' => 'Mette', 'email' => 'mette@example.com', 'label' => 'Silo', 'used' => 10, 'limit' => 10, 'unlimited' => false],
            ['name' => 'Two', 'email' => 'two@example.com', 'label' => 'Seerr', 'used' => 3, 'limit' => 0, 'unlimited' => true]]);
    same(['Ole', 'Two'], array_column($b['idle'], 'name'), 'paying, no play in 30 days (e-mail case ignored)');
    same([2, ['Two'], 1], [$b['discord']['connected'], array_column($b['discord']['warned'], 'name'), $b['discord']['suspended']], 'Discord');
    same([13, 2, ['Mette']], [$b['requests']['used'], $b['requests']['customers'], array_column($b['requests']['full'], 'name')], 'requests; unlimited is never full');
    same(null, business([sub()])['requests'], 'unknown without Paywarr 1.23');
});

test('business: trial days given in admin count as a trial', function () {
    $stats = overviewStats();
    $service = (object) ['id' => 9, 'status' => 'active', 'price' => 0, 'quantity' => 1, 'currency_code' => 'DKK', 'created_at' => null, 'updated_at' => null, 'expires_at' => null,
        'user' => (object) ['first_name' => 'Fie', 'last_name' => '', 'email' => 'fie@example.com', 'properties' => []],
        'product' => (object) ['name' => 'Jellyfin Plus', 'settings' => [], 'server' => (object) ['extension' => 'Wizarr', 'name' => 'Jellyfin']],
        'properties' => new \App\Models\PropertyList(['trial_days_given' => '7'])];
    same([true], array_column($stats->businessRows([$service]), 'trial'), 'a trial');
});

test('business: the page shows it, in Danish too, and rows are read from Paymenter\'s subscriptions', function () {
    overviewFixture();
    $stats = overviewStats();
    $overview = $stats->overview();
    ok(is_array($overview['business']), 'read from the fixture\'s subscriptions');
    same(3, $overview['business']['paying'], 'three paying customers');
    $overview['business'] = business([sub(['expires_at' => time() + 86400]), sub(['email' => 'ole@example.com', 'name' => 'Ole', 'discord_left' => time()])], [], [], []);
    $html = $stats->adminHtml($overview);
    foreach (['Monthly revenue', '100.00 DKK', 'Subscriptions per server', 'Media servers', 'History only', 'Renewing soon', 'Revenue per product', 'Not watching', 'Left the Discord', 'Requests used', 'By Ole Test', 'ps-legend'] as $needle) {
        ok(str_contains($html, $needle), "shows \"$needle\"");
    }
    $da = inLocale('da', fn () => $stats->adminHtml($overview));
    ok(str_contains($da, 'Månedlig indtægt') && str_contains($da, '100,00 DKK'), 'Danish, with a decimal comma');
    $overview['business'] = null;
    ok(!str_contains($stats->adminHtml($overview), 'Monthly revenue'), 'without it, the rest still shows');
});

test('remind inactive: paying customers who watched nothing for N days, once a month; new ones, trials and unknowns left alone', function () {
    overviewFixture();
    $stats = overviewStats(['remind_inactive_days' => '14']);
    $now = time();
    $old = date('Y-m-d H:i:s', $now - 60 * 86400);
    $make = function (int $id, string $email, array $props, array $settings = [], ?string $created = null) use ($old) {
        return (object) ['id' => $id, 'status' => 'active', 'created_at' => $created ?? $old, 'user' => new class($email) {
            public array $props = [];
            public array $properties = [];   // Eloquent's loaded relation, as propertiesOf() reads it
            public function __construct(public string $email) {}
            public function properties() { $self = $this; return new class($self) {
                public function __construct(private $user) {}
                public function updateOrCreate($match, $values) { $this->user->props[$match['key']] = $values['value']; $this->user->properties = $this->user->props; }
                public function pluck($v, $k) { return $this->user->props; }
            }; }
        }, 'product' => (object) ['name' => 'Jellyfin Plus', 'settings' => $settings, 'server' => (object) ['extension' => 'Wizarr']], 'properties' => new \App\Models\PropertyList($props)];
    };
    $ole = $make(1, 'ole@example.com', ['wizarr_users:1' => '3:ole:jellyfin']);            // watched in the fixture's history
    $nobody = $make(2, 'nobody@example.com', ['wizarr_users:1' => '8:nobody:jellyfin']);    // nothing
    $fresh = $make(3, 'fresh@example.com', ['wizarr_users:1' => '9:fresh:jellyfin'], [], date('Y-m-d H:i:s', $now - 86400));
    $trial = $make(4, 'trial@example.com', ['wizarr_users:1' => '10:t:jellyfin'], ['trial_days' => '7']);
    $silo = $make(5, 'mette@example.com', ['wizarr_users:1' => '7:mette:silo']);             // Silo says: plays
    $sent = [];
    $notify = function ($service, $title, $text, $button) use (&$sent) { $sent[] = [$service->id, $title, $text]; return true; };
    same([2], $stats->remindInactive([$ole, $nobody, $fresh, $trial], $now, $notify), 'only the one who watched nothing');
    same('We miss you', $sent[0][1], 'title');
    ok(str_contains($sent[0][2], '14 days'), 'how long');
    same([], $stats->remindInactive([$nobody], $now + 86400, $notify), 'not again within a month');
    same([], overviewStats()->remindInactive([$nobody], $now, $notify), 'off without the setting');
});

/* ---------- admin pages: per customer, per server, trends ---------- */

/** A play as PeopleStats reads it. */
function aPlay($who, string $server, string $title, int $minutes, int $daysAgo, array $extra = []): array
{
    $started = time() - $daysAgo * 86400 - 7200;

    return $extra + ['who' => $who, 'username' => 'u' . $who, 'server' => $server, 'server_type' => 'jellyfin', 'title' => $title, 'episode' => null,
        'type' => 'movie', 'ms' => $minutes * 60000, 'started' => $started, 'stopped' => $started + $minutes * 60, 'watched' => false,
        'app' => 'Jellyfin Web', 'device' => 'Firefox', 'platform' => 'Linux', 'transcode' => false, 'genres' => ['Drama']];
}

function aCustomer(int $id, string $name, array $extra = []): array
{
    return $extra + ['id' => $id, 'name' => $name, 'email' => strtolower($name) . '@example.com', 'discord' => null, 'since' => time() - 90 * 86400,
        'products' => ['Jellyfin Plus'], 'status' => 'active', 'trial' => false, 'servers' => ['Jellyfin'], 'paid_total' => 30.0, 'paid_count' => 3,
        'unpaid' => 0, 'unpaid_total' => 0.0, 'currency' => 'USD', 'requests' => null, 'tickets' => 0, 'open_tickets' => 0, 'invoices' => [], 'ticket_list' => []];
}

test('customers: plays, watch time and the trend against the 30 days before; short plays don\'t count', function () {
    $people = new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats([
        aPlay(1, 'Jellyfin', 'Now A', 60, 2), aPlay(1, 'Jellyfin', 'Now B', 30, 10, ['app' => 'Jellyfin Android TV', 'device' => 'Shield']),
        aPlay(1, 'Jellyfin', 'Now C', 30, 12, ['app' => 'Jellyfin Android TV', 'device' => 'Shield']),
        aPlay(1, 'Jellyfin', 'Before', 240, 40), aPlay(1, 'Jellyfin', 'Clip', 1, 1),
        aPlay(2, 'Jellyfin', 'Old', 60, 50), aPlay(null, 'Jellyfin', 'Stranger', 60, 3),
    ], [aCustomer(1, 'Ole'), aCustomer(2, 'Idle'), aCustomer(3, 'Never')], time());
    $rows = $people->customerRows();
    same([3, 120 * 60000, 1, 240 * 60000, -50], [$rows[1]['plays_30'], $rows[1]['ms_30'], $rows[1]['plays_before'], $rows[1]['ms_before'], $rows[1]['trend']], 'Ole: 3 plays now (the 1-minute clip left out), half of before');
    same(['Jellyfin Android TV', 2], [$rows[1]['app'], $rows[1]['devices']], 'mostly in the TV app, on two devices');
    same([0, -100, null], [$rows[2]['plays_30'], $rows[2]['trend'], $rows[3]['trend']], 'Idle stopped; Never has nothing to compare');
    same(3, count($rows), 'only customers, not the stranger');
});

test('customer card: when, what, apps and devices, latest plays', function () {
    $people = new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats([
        aPlay(1, 'Jellyfin', 'The Show', 40, 1, ['type' => 'episode', 'episode' => 'S01E02 · Two', 'transcode' => true, 'app' => 'Infuse', 'device' => 'Apple TV', 'platform' => 'tvOS']),
        aPlay(1, 'Jellyfin', 'The Show', 40, 2, ['type' => 'episode', 'episode' => 'S01E01 · One', 'app' => 'Infuse', 'device' => 'Apple TV', 'platform' => 'tvOS']),
        aPlay(1, 'Silo', 'A Film', 100, 3, ['server_type' => 'silo', 'app' => 'Silo for Apple TV', 'device' => '', 'platform' => 'tvOS', 'transcode' => null, 'watched' => true, 'genres' => ['Comedy']]),
    ], [aCustomer(1, 'Ole', ['discord' => 'ole#1', 'requests' => ['used' => 2, 'limit' => 5, 'unlimited' => false]])], time());
    $card = $people->customer(1);
    same([1, 2], [$card['movies'], $card['episodes']], 'a movie and two episodes');
    same([['The Show', 2], ['A Film', 1]], array_map(fn ($t) => [$t['title'], $t['plays']], $card['titles']), 'a show counts its episodes together');
    same([['Infuse', 'Apple TV', 2, 50], ['Silo for Apple TV', '', 1, null]], array_map(fn ($a) => [$a['app'], $a['device'], $a['plays'], $a['transcode_share']], $card['apps']), 'apps with devices and how often converted');
    same(3, array_sum($card['hours']), 'every play in an hour of the day');
    same(['S01E02 · Two', 'S01E01 · One', null], array_column($card['recent'], 'episode'), 'latest first');
    same(['ole#1', 2], [$card['discord'], $card['requests']['used']], 'Discord and requests from Paymenter\'s side');
    same(null, $people->customer(99), 'no such customer');
});

test('device estimate uses measured playback for one customer and requires enough samples', function () {
    $plays = [];
    foreach ([true, true, true, false, false, null] as $i => $transcode) {
        $plays[] = aPlay(1, 'Jellyfin', 'A Film', 40, $i + 1, ['app' => 'Infuse', 'device' => 'Apple TV', 'transcode' => $transcode]);
    }
    $plays[] = aPlay(2, 'Jellyfin', 'A Film', 40, 1, ['app' => 'Infuse', 'device' => 'Apple TV', 'transcode' => false]);
    $people = new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats($plays, [aCustomer(1, 'A'), aCustomer(2, 'B')], time());
    $first = $people->customer(1)['apps'][0];
    $second = $people->customer(2)['apps'][0];
    same([5, 57], [$first['measured_plays'], $first['transcode_estimate']], 'uses the known measurements with smoothing');
    same([1, null], [$second['measured_plays'], $second['transcode_estimate']], 'another customer does not borrow their measurements');
});

test('servers: viewers, busiest hours, apps, converted streams and most at once', function () {
    $now = time();
    $at = $now - 3 * 86400;
    $p = fn ($who, $start, $minutes, $extra = []) => ['started' => $start, 'stopped' => $start + $minutes * 60] + aPlay($who, 'Jellyfin', 'Film ' . $who, $minutes, 0, $extra);
    $people = new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats([
        $p(1, $at, 60), $p(2, $at + 600, 60, ['transcode' => true]), $p(null, $at + 1200, 60, ['username' => 'grandma']), $p(1, $at + 3600, 30),
        aPlay(3, 'Plex', 'Elsewhere', 30, 4, ['server_type' => 'plex']),
    ], [aCustomer(1, 'Ole'), aCustomer(2, 'Two'), aCustomer(3, 'Three')], $now);
    $servers = $people->servers();
    same(['Jellyfin', 'Plex'], array_keys($servers), 'most plays first');
    same([3, 2, 4, 25], [$servers['Jellyfin']['viewers'], $servers['Jellyfin']['customers'], $servers['Jellyfin']['plays'], $servers['Jellyfin']['transcode_share']], 'viewers, of whom customers, plays, converted');
    same(3, $servers['Jellyfin']['peak']['streams'], 'three at once (back to back does not count)');
    same('grandma', array_values(array_filter($servers['Jellyfin']['top_viewers'], fn ($v) => !$v['customer']))[0]['name'] ?? null, 'a user without a customer shown by name');
});

test('trends: watching less, top viewers, weeks and new and cancelled per month', function () {
    $now = time();
    $people = new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats([
        aPlay(1, 'Jellyfin', 'A', 300, 40), aPlay(1, 'Jellyfin', 'B', 30, 5),        // Ole: 5 h before, 30 min now
        aPlay(2, 'Jellyfin', 'C', 200, 3), aPlay(2, 'Jellyfin', 'D', 60, 35),        // Two: much more now
        aPlay(3, 'Jellyfin', 'E', 300, 45),                                           // Trial: never counted as "less"
    ], [aCustomer(1, 'Ole'), aCustomer(2, 'Two'), aCustomer(3, 'Trial', ['trial' => true])], $now);
    $t = $people->trends([
        ['created_at' => $now - 10 * 86400, 'cancelled_at' => null, 'status' => 'active'],
        ['created_at' => $now - 400 * 86400, 'cancelled_at' => $now - 5 * 86400, 'status' => 'cancelled'],
    ]);
    same(['Ole'], array_column($t['less'], 'name'), 'paying customers watching half or less');
    same(['Two'], array_column($t['more'], 'name'), 'watching more');
    same(['Two', 'Ole'], array_column($t['top'], 'name'), 'most watch time first');
    same(8, count($t['weeks']), '8 weeks');
    same(5, array_sum(array_column($t['weeks'], 'plays')), 'every play of the last 8 weeks in a week');
    same([1, 1], [array_sum(array_column($t['months'], 'new')), array_sum(array_column($t['months'], 'cancelled'))], 'this year: one new, one cancelled');
    same([2, 2, 0], [$t['paying'], $t['watching'], $t['idle_14']], 'paying, watching, idle');
});

test('admin data: Tracearr\'s and Silo\'s plays of 60 days, each tied to its customer', function () {
    overviewFixture();
    $data = overviewStats()->gatherPeople(\App\Models\Service::$rows, time());
    $history = array_values(array_filter(state()['requests'], fn ($r) => $r['path'] === '/history'));
    ok(isset($history[0]['query']['since']) && abs(strtotime($history[0]['query']['since']) - (time() - 60 * 86400)) < 120, 'Tracearr\'s history since 60 days ago');
    $by = [];
    foreach ($data['plays'] as $play) {
        $by[(string) ($play['who'] ?? $play['username'])][] = $play['title'];
    }
    same(7, count($by['ole@example.com'] ?? []), 'Ole\'s Jellyfin plays are Ole\'s');
    same(2, count($by['two@example.com'] ?? []), 'Two\'s');
    same(['Glass Harbor', 'Arrival Point', 'Glass Harbor', 'Glass Harbor', 'Half Film'], $by['mette@example.com'] ?? [], 'Mette\'s from Silo (account 7), not account 8\'s');
    ok(isset($by['grandma']), 'a Plex user without a subscription stays by username');
    $silo = array_values(array_filter($data['plays'], fn ($p) => $p['server_type'] === 'silo'));
    same(['Silo for Apple TV', 'Silo', true], [$silo[0]['app'], $silo[1]['app'], $silo[1]['transcode']], 'Silo\'s client name as the app; converted when Silo says transcode');
    same(['Mette Test', 'Ole Test', 'Other Test', 'Two Test'], array_column($data['customers'], 'name'), 'every customer with a Paywarr subscription, nobody else\'s');
    same([], $data['errors'], 'everything could be read');
    $card = (new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats($data['plays'], $data['customers'], time()))->customer('mette@example.com');
    same(5, $card['plays_60'], 'the card reads them');
});

test('admin data: Tracearr down is said, Silo\'s still counted', function () {
    overviewFixture();
    $data = siloStats(['tracearr_url' => 'http://127.0.0.1:1'])->gatherPeople(\App\Models\Service::$rows, time());
    ok(str_contains($data['errors'][0] ?? '', 'Tracearr'), 'Tracearr named: ' . json_encode($data['errors']));
    same(5, count($data['plays']), 'Silo\'s plays still there');
});

test('admin data: more plays than can be read are marked incomplete, and nobody is compared then', function () {
    overviewFixture();
    $now = time();
    // 20,500 plays in 50 days, newest first: the first 20,000 reach back about 42 days.
    $many = [];
    for ($i = 0; $i < 20500; $i++) {
        $many[] = ['started_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60 - $i * 210), 'server_type' => 'jellyfin', 'server_name' => 'Jelly A',
            'user' => ['username' => 'ole'], 'duration_ms' => 1800000, 'media_type' => 'movie', 'media_title' => 'Film ' . $i];
    }
    stub('/_test/set', ['all_history' => $many]);
    $data = siloStats()->gatherPeople(\App\Models\Service::$rows, $now);
    same(['Tracearr'], array_keys($data['cut']), 'Tracearr cut off');
    same($now - 60 - 19999 * 210, $data['cut']['Tracearr'], 'back to its 20,000th play');
    same($data['cut']['Tracearr'], $data['from'], 'complete from then');
    $stats = new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats($data['plays'], $data['customers'], $now, $data['from']);
    $t = $stats->trends($data['subscriptions']);
    same([false, [], []], [$t['compared'], $t['less'], $t['more']], 'nobody watching less or more');
    $ole = $stats->customer('ole@example.com');
    same([null, false], [$ole['trend'], $ole['compared']], 'no trend for a customer');
    same([true, true, false], [reset($t['weeks'])['partial'], array_values($t['weeks'])[1]['partial'], end($t['weeks'])['partial']], 'the weeks before it are marked');
    require_once __DIR__ . '/../../extensions/Others/PaywarrStats/Admin/StatsPage.php';
    $text = \Paymenter\Extensions\Others\PaywarrStats\Admin\StatsPage::cutText('Tracearr', $data['from']);
    ok(str_contains($text, 'Tracearr had more than 20,000 plays') && str_contains($text, date('M j', $data['from'])), 'said under the heading: ' . $text);

    // Fewer than that: complete, compared as usual.
    stub('/_test/set', ['all_history' => array_slice($many, 0, 300)]);
    $data = siloStats()->gatherPeople(\App\Models\Service::$rows, $now);
    same([[], null], [$data['cut'], $data['from']], 'complete');
    same(true, (new \Paymenter\Extensions\Others\PaywarrStats\PeopleStats($data['plays'], $data['customers'], $now, $data['from']))->trends([])['compared'], 'compared');
});

test('silo: an account\'s plays are read page by page back to 60 days, not cut at 1,000', function () {
    overviewFixture();
    $now = time();
    $plays = [];
    for ($i = 0; $i < 1600; $i++) {   // one an hour: about 67 days, 1,440 of them in 60
        $plays[] = ['id' => 'h' . $i, 'user_id' => '7', 'media_item_id' => 'mov-1', 'media_type' => 'movie', 'media_title' => 'Arrival Point',
            'started_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60 - $i * 3600), 'ended_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60 - $i * 3600 + 3000), 'watched_seconds' => 3600, 'completed' => true];
    }
    $silo = state()['silo'];
    $silo['history'] = ['7' => $plays];
    stub('/_test/set', ['silo' => $silo]);
    stub('/_test/clear-requests');
    $data = siloStats()->gatherPeople(\App\Models\Service::$rows, $now);
    $mine = array_filter($data['plays'], fn ($p) => $p['server_type'] === 'silo');
    same(count(array_filter($plays, fn ($p) => strtotime($p['started_at']) >= $now - 60 * 86400)), count($mine), 'every play of the 60 days (more than 1,000)');
    same(8, count(array_filter(state()['requests'], fn ($r) => $r['path'] === 'silo:/api/v2/admin/playback-history')), 'and no page after the one reaching back past 60 days');
    same([], $data['cut'], 'complete');
});

test('overview: more plays in 30 days than it reads is said', function () {
    overviewFixture();
    $now = time();
    $many = [];
    for ($i = 0; $i < 3100; $i++) {
        $many[] = ['started_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60 - $i * 600), 'server_type' => 'jellyfin', 'server_name' => 'Jelly A',
            'user' => ['username' => 'ole'], 'duration_ms' => 1800000, 'media_type' => 'movie', 'media_title' => 'Film'];
    }
    stub('/_test/set', ['all_history' => $many]);
    $overview = siloStats()->overview();
    ok(str_contains((string) $overview['incomplete'], 'more than 3,000 plays in 30 days'), 'incomplete: ' . $overview['incomplete']);
    ok(str_contains(siloStats()->adminHtml($overview), 'only complete from'), 'shown on the page');
    stub('/_test/set', ['all_history' => array_slice($many, 0, 50)]);
    \Illuminate\Support\Facades\Cache::$store = [];
    same(null, siloStats()->overview()['incomplete'], 'not when all were read');
});

test('admin data: a source that is down keeps its plays from the last time it answered, and says from when', function () {
    overviewFixture();
    $all = siloStats()->gatherPeople(\App\Models\Service::$rows, time());
    $count = fn (array $data, string $type) => count(array_filter($data['plays'], fn ($p) => ($p['server_type'] === 'silo') === ($type === 'silo')));
    ok($count($all, 'tracearr') > 0, 'Tracearr\'s plays read');
    $down = siloStats(['tracearr_url' => 'http://127.0.0.1:1'])->gatherPeople(\App\Models\Service::$rows, time());
    same([$count($all, 'tracearr'), $count($all, 'silo')], [$count($down, 'tracearr'), $count($down, 'silo')], 'Tracearr\'s last plays and Silo\'s new ones');
    ok(str_contains($down['errors'][0] ?? '', 'Its plays are from ' . date('M j, ')), 'from when: ' . json_encode($down['errors']));
    $siloDown = siloStats(['silo_url' => 'http://127.0.0.1:1'])->gatherPeople(\App\Models\Service::$rows, time());
    same($count($all, 'silo'), $count($siloDown, 'silo'), 'Silo the same way');
    // Older than the period: left out.
    $later = siloStats(['tracearr_url' => 'http://127.0.0.1:1'])->gatherPeople(\App\Models\Service::$rows, time() + 61 * 86400);
    same(0, $count($later, 'tracearr'), 'plays older than 60 days are not shown again');
});

/* ---------- year in review ---------- */

test('year in review: shown December and January, the year\'s numbers, top titles, streak', function () {
    same(2026, PaywarrStats::wrappedYear(strtotime('2026-12-03 12:00')), 'December: this year');
    same(2025, PaywarrStats::wrappedYear(strtotime('2026-01-20 12:00')), 'January: last year');
    same(null, PaywarrStats::wrappedYear(strtotime('2026-06-01 12:00')), 'not in June');
    $at = fn (string $day, int $hour = 20) => strtotime("2026-$day $hour:00:00");
    $plays = [
        aPlay(1, 'Jellyfin', 'Glass Harbor', 45, 0, ['started' => $at('03-01'), 'type' => 'episode']),
        aPlay(1, 'Jellyfin', 'Glass Harbor', 45, 0, ['started' => $at('03-02'), 'type' => 'episode']),
        aPlay(1, 'Jellyfin', 'Glass Harbor', 45, 0, ['started' => $at('03-03'), 'type' => 'episode']),
        aPlay(1, 'Jellyfin', 'Arrival', 120, 0, ['started' => $at('01-05'), 'genres' => ['Sci-Fi']]),
        aPlay(1, 'Jellyfin', 'Clip', 1, 0, ['started' => $at('05-05')]),
        aPlay(1, 'Jellyfin', 'Last year', 90, 0, ['started' => strtotime('2025-12-30 20:00')]),
    ];
    $year = stats()->summarizeYear($plays, 2026);
    same([4, 255 * 60000, 1, 3, 4], [$year['plays'], $year['ms'], $year['movies'], $year['episodes'], $year['days']], 'this year only, short plays out');
    same(['Glass Harbor', 'Arrival'], array_column($year['top'], 'title'), 'top by watch time');
    same([3, 3, 'Drama', 'Arrival'], [$year['streak'], $year['month'], $year['genre'], $year['first']['title']], 'streak, busiest month, genre, the first play');
    $html = stats()->wrappedHtml($year);
    ok(str_contains($html, 'Your 2026') && str_contains($html, 'Glass Harbor') && str_contains($html, 'March'), 'the section');
    $none = stats()->wrappedHtml(stats()->summarizeYear([], 2026));
    ok(str_contains($none, 'id="wrapped"') && str_contains($none, 'appears here once you have watched'), 'nothing watched yet: a line where the button lands');
    ok(str_contains($html, 'id="wrapped"'), 'the button lands on the section');
    tracearrWithCustomers();
    $page = stats()->pageHtml(stats()->statsFor([['type' => 'jellyfin', 'username' => 'mette']]), '/stats/poster/', '', $year);
    ok(strpos($page, 'id="wrapped"') !== false && strpos($page, 'id="wrapped"') < strpos($page, 'Recently watched'), 'Wrapped first on My stats');
    ok(!str_contains(stats()->pageHtml(['state' => 'no_data'], '/stats/poster/', '', stats()->summarizeYear([], 2026)), 'id="wrapped"'), 'no stats and no year: only the message');
    ok(str_contains($html, 'data-format="story"') && str_contains($html, 'data-format="square"') && str_contains($html, 'id="ps-wrapped-data"'), 'save as a story or a square image');
    $data = stats()->wrappedImageData($year, [['Watched', '4 h 15 min'], ['Plays', '4']]);
    same([['Plays', '4']], $data['facts'], 'the hours are the big number, not a fact');
    same(['My 2026', 'My top {n}', '4', 'hours of watching', ['Glass Harbor', 'Arrival']], [$data['label'], $data['topLabel'], $data['hours'], $data['unit'], array_column($data['top'], 0)], 'what the image shows');
    $evil = $year;
    $evil['top'][0]['title'] = '</script><script>alert(1)</script>';
    ok(!str_contains(stats()->wrappedHtml($evil), '<script>alert(1)'), 'a title can\'t end the script');
});

test('year in review: the first week of December, each customer once, and one post with the server\'s year', function () {
    overviewFixture();
    foreach (\App\Models\Service::$rows as $row) {
        $row->user = new class($row->user->email, $row->user->first_name ?? '') {
            public array $properties = [];
            public function __construct(public string $email, public string $first_name) {}
            public function properties() { $self = $this; return new class($self) {
                public function __construct(private $user) {}
                public function updateOrCreate($match, $values) { $this->user->properties[$match['key']] = $values['value']; }
            }; }
        };
    }
    $now = strtotime(date('Y') . '-12-02 11:17');
    $year = (int) date('Y');
    $sent = [];
    $notify = function ($service, $title, $text, $button) use (&$sent) { $sent[] = [$service->user->email, $title]; return true; };
    $posts = [];
    $announce = function (string $text) use (&$posts) { $posts[] = $text; return true; };
    $result = overviewStats()->sendWrapped($now, \App\Models\Service::$rows, $notify, $announce);
    ok(count($result['customers']) >= 1, 'customers who watched get their year: ' . json_encode($sent));
    same('Your ' . $year . ' in review', $sent[0][1] ?? null, 'titled');
    same(true, $result['posted'], 'the server\'s year posted');
    ok(str_contains($posts[0] ?? '', 'Our ' . $year . ' together') && !str_contains($posts[0], '@example.com'), 'no names of customers: ' . ($posts[0] ?? ''));
    $again = overviewStats()->sendWrapped($now + 86400, \App\Models\Service::$rows, $notify, $announce);
    same([[], false], [$again['customers'], $again['posted']], 'once');
    same([[], false], array_values(overviewStats()->sendWrapped(strtotime($year . '-11-30 11:17'), \App\Models\Service::$rows, $notify, $announce)), 'not in November');
});

test('who watches: profiles (Silo, tofa) when one is not the main one', function () {
    $p = new \Paymenter\Extensions\Others\PaywarrStats\PaywarrStats([]);
    $plays = [['started_at' => '2026-11-20T20:00:00Z', 'profile' => '', 'device' => 'TV', 'transcode' => false], ['started_at' => '2026-11-21T20:00:00Z', 'profile' => 'Kids', 'device' => 'TV', 'transcode' => false],
        ['started_at' => '2026-11-22T20:00:00Z', 'profile' => 'Kids', 'device' => 'TV', 'transcode' => false]];
    $i = $p->insights($plays, strtotime('2026-11-23'));
    same(['Kids' => 2, '' => 1], $i['profiles'], 'per profile, the main one as ""');
    same([], $p->insights([['started_at' => '2026-11-20T20:00:00Z', 'profile' => '', 'device' => 'TV']], strtotime('2026-11-23'))['profiles'], 'only main profile: nothing to show');
});

test('Tracearr: Paywarr\'s address and key are used when Paywarr Stats has none', function () {
    $stats = new PaywarrStats(['silo_url' => 'x']);
    same(null, $stats->config('tracearr_url'), 'neither has one (no Paywarr here)');
    same('mine', (new PaywarrStats(['tracearr_url' => 'mine']))->config('tracearr_url'), 'its own first');
});

test('Silo: Paywarr\'s Silo server is used when Paywarr Stats has no address and key of its own', function () {
    same(['silo_url' => 'http://silo:8090', 'silo_api_key' => 'sa_x'], PaywarrStats::siloFrom([
        ['connection_type' => 'jellyfin', 'host' => 'http://jf', 'api_key' => 'k'],
        ['connection_type' => 'silo', 'host' => ' http://silo:8090 ', 'api_key' => 'sa_x'],
    ]), 'the first Silo server, saved with "Connection type"');
    same(['silo_url' => 'http://old', 'silo_api_key' => 'k'], PaywarrStats::siloFrom([['backend' => 'silo', 'host' => 'http://old', 'api_key' => 'k']]), 'an older server (backend)');
    same([], PaywarrStats::siloFrom([['connection_type' => 'silo', 'host' => 'http://silo', 'api_key' => ''], ['connection_type' => 'plex', 'backend' => 'silo', 'host' => 'h', 'api_key' => 'k']]), 'no key, or not Silo: none');
    same('mine', (new PaywarrStats(['silo_url' => 'mine', 'silo_api_key' => 'k']))->config('silo_url'), 'its own first');
    same('', (string) (new PaywarrStats(['silo_url' => 'mine']))->config('silo_api_key'), 'its own address without a key: never another server\'s key');
});

/** Paywarr's shop-wide settings, as Paywarr 2.19 keeps them (a stand-in for its Wizarr class). */
function paywarrSettings(?array $settings): void
{
    if (!class_exists('Paymenter\Extensions\Servers\Wizarr\Wizarr')) {
        eval('namespace Paymenter\Extensions\Servers\Wizarr; class Wizarr { public static ?array $settings = null; public static function globalSettings(): ?array { return self::$settings; } }');
    }
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::$settings = $settings;
    (new ReflectionProperty(PaywarrStats::class, 'paywarrTracearr'))->setValue(null, null);
}

test('Tautulli: used when Paywarr\'s "Watch data from" says Tautulli and Paywarr Stats has no Tracearr of its own', function () {
    global $STUB;
    $now = time();
    stub('/_test/tautulli', ['users' => [['user_id' => 7, 'username' => 'mette', 'is_active' => 1], ['user_id' => 8, 'username' => 'gone', 'is_active' => 0]], 'history' => [
        ['user_id' => 7, 'user' => 'mette', 'media_type' => 'episode', 'title' => 'Pilot', 'grandparent_title' => 'The Show', 'rating_key' => 101, 'grandparent_rating_key' => 100,
            'parent_media_index' => 1, 'media_index' => 1, 'started' => $now - 3600, 'play_duration' => 1500, 'percent_complete' => 96, 'watched_status' => 1, 'player' => 'Living Room', 'product' => 'Plex for LG'],
        ['user_id' => 7, 'user' => 'mette', 'media_type' => 'episode', 'title' => 'Two', 'grandparent_title' => 'The Show', 'rating_key' => 102, 'grandparent_rating_key' => 100,
            'started' => $now - 7200, 'play_duration' => 600, 'percent_complete' => 40, 'watched_status' => 0],
        ['user_id' => 7, 'user' => 'mette', 'media_type' => 'movie', 'title' => 'Film', 'year' => 2024, 'rating_key' => 42, 'started' => $now - 10 * 86400, 'play_duration' => 6000, 'watched_status' => 1],
        ['user_id' => 9, 'user' => 'bo', 'media_type' => 'movie', 'title' => 'Other', 'rating_key' => 43, 'started' => $now - 3000, 'play_duration' => 6000, 'watched_status' => 1],
    ]]);
    paywarrSettings(['tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_test', 'play_source' => 'tautulli', 'tautulli_url' => $STUB . '/tautulli', 'tautulli_api_key' => 'tau_test']);
    $stats = new PaywarrStats([]);
    same(null, $stats->config('tracearr_url'), 'Paywarr chose Tautulli: its Tracearr is not used');
    $mine = $stats->statsFor([['type' => 'plex', 'username' => 'mette']]);
    same('ok', $mine['state'] ?? null, 'a Plex customer has stats through Tautulli');
    same([2, 3], [$mine['windows']['last_7']['plays'], $mine['windows']['all_time']['plays']], 'plays per window');
    same(['The Show', 2, 1, null], [$mine['shows'][0]['title'], $mine['shows'][0]['plays'], $mine['shows'][0]['watched'], $mine['shows'][0]['episodes']], 'the show: plays, episodes seen (no total in Tautulli)');
    same(1, $mine['movies_watched'], 'movies watched');
    same(['Pilot', 'The Show', 1, 1, 'Living Room'], [$mine['recent'][0]['title'], $mine['recent'][0]['show'], $mine['recent'][0]['season'], $mine['recent'][0]['episode'], $mine['recent'][0]['device']], 'the latest play');
    same(['state' => 'no_data'], $stats->statsFor([['type' => 'plex', 'username' => 'gone']]), 'a removed user: nothing');
    $plays = (new \Paymenter\Extensions\Others\PaywarrStats\TautulliClient($STUB . '/tautulli', 'tau_test'))->history($now - 86400);
    same([3, 'Home Plex', 'tautulli:43', 'tautulli:100'], [count($plays), $plays[0]['server_name'], $plays[0]['poster_url'], $plays[1]['poster_url']], 'everyone\'s plays of the day, newest first, with the server and posters (an episode: its show)');

    $own = new PaywarrStats(['tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_test']);
    same('no_data', $own->statsFor([['type' => 'plex', 'username' => 'mette']])['state'], 'its own Tracearr first');
    paywarrSettings(['tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_test']);
    same($STUB, (new PaywarrStats([]))->config('tracearr_url'), 'Paywarr on Tracearr: its Tracearr, as before');
    paywarrSettings(null);
});

test('patterns and streaks: the page says which days they are from; with Tautulli the streaks use a year of daily totals', function () {
    global $STUB;
    $now = time();
    $play = fn (int $ago, string $title) => ['user_id' => 7, 'user' => 'mette', 'media_type' => 'movie', 'title' => $title, 'rating_key' => 40, 'started' => $now - $ago, 'play_duration' => 3000, 'watched_status' => 1];
    // The latest plays: today and 20 days ago. Older, only in Tautulli's daily totals: 12 days in a row, 100 days ago.
    $old = [];
    for ($d = 0; $d < 12; $d++) {
        $old[] = $play((100 + $d) * 86400, 'Old ' . $d);
    }
    stub('/_test/tautulli', ['users' => [['user_id' => 7, 'username' => 'mette', 'is_active' => 1]], 'history' => [$play(600, 'New'), $play(20 * 86400, 'Older')], 'old_history' => $old]);
    paywarrSettings(['play_source' => 'tautulli', 'tautulli_url' => $STUB . '/tautulli', 'tautulli_api_key' => 'tau_test']);
    $mine = (new PaywarrStats([]))->statsFor([['type' => 'plex', 'username' => 'mette']]);
    $i = $mine['insights'];
    same([gmdate('Y-m-d', $now - 20 * 86400), gmdate('Y-m-d', $now - 600)], [$i['from'], $i['to']], 'patterns: the days of the latest plays');
    same([12, 1, gmdate('Y-m-d', $now - 364 * 86400)], [$i['longest_streak'], $i['current_streak'], $i['streak_from']], 'streaks: a year of daily totals');
    $html = (new PaywarrStats([]))->pageHtml($mine);
    $range = date('M j', $now - 20 * 86400) . ' – ' . date('M j, Y', $now - 600);
    ok(str_contains($html, 'Patterns are based on your latest 2 plays, ' . $range . '.'), 'the footer: ' . $range);
    ok(str_contains($html, 'Streaks count the days you watched since ' . date('M j, Y', $now - 364 * 86400) . '.'), 'and the streaks\' start');
    ok(str_contains($html, 'Longest streak: 12 days'), 'the 12 days in the hero');
    ok(substr_count($html, $range) === 2, 'the range also under "When you watch"');

    // An older Tautulli without daily totals: the streaks from the latest plays, said so.
    stub('/_test/tautulli', ['users' => [['user_id' => 7, 'username' => 'mette', 'is_active' => 1]], 'history' => [$play(600, 'New'), $play(20 * 86400, 'Older')], 'old_history' => $old, 'plays_by_date' => false]);
    $i = (new PaywarrStats([]))->statsFor([['type' => 'plex', 'username' => 'mette']])['insights'];
    same([1, gmdate('Y-m-d', $now - 20 * 86400)], [$i['longest_streak'], $i['streak_from']], 'streaks from the latest plays');
    paywarrSettings(null);

    // Tracearr has no daily totals per user: the latest plays, and a range of a year runs over the year.
    $insights = stats()->insights([
        ['started_at' => '2025-12-30T20:00:00Z', 'watched_ms' => 60000, 'device' => '', 'transcode' => null],
        ['started_at' => '2026-01-02T20:00:00Z', 'watched_ms' => 60000, 'device' => '', 'transcode' => null],
    ], strtotime('2026-01-03 12:00:00'));
    same(['2025-12-30', '2026-01-02', '2025-12-30'], [$insights['from'], $insights['to'], $insights['streak_from']], 'from the plays');
    ok(str_contains(stats()->pageHtml(['state' => 'ok', 'windows' => windows(0, 0, 0, 0, 0, 0), 'genres' => [], 'movies_watched' => 0, 'episodes_watched' => 0,
        'shows' => [], 'recent' => [], 'posters' => [], 'insights' => $insights]), 'Dec 30, 2025 – Jan 2, 2026'), 'both years named');
});

test('Tautulli: posters only by a title ID, and the key never in an error', function () {
    global $STUB;
    $client = new \Paymenter\Extensions\Others\PaywarrStats\TautulliClient($STUB . '/tautulli', 'tau_test');
    same('image/png', $client->poster('tautulli:42')['type'] ?? null, 'a poster');
    foreach (['tautulli:7', 'tautulli:0', 'tautulli:4/2', '/api/v1/images/proxy?url=x'] as $bad) {
        same(null, $client->poster($bad), 'nothing for ' . $bad);
    }
    ok(PaywarrStats::isPosterPath('tautulli:42') && PaywarrStats::isPosterPath('/api/v1/images/proxy?url=x') && !PaywarrStats::isPosterPath('silo:1'), 'both kinds of path are served');
    $errors = [];
    foreach ([[$STUB . '/tautulli', 'wrong-secret-key'], ['http://127.0.0.1:1', 'tau_test']] as [$url, $key]) {
        try {
            (new \Paymenter\Extensions\Others\PaywarrStats\TautulliClient($url, $key, 2))->users();
            $errors[] = '';
        } catch (TracearrException $e) {
            $errors[] = $e->getMessage();
        }
    }
    ok(str_contains($errors[0], 'rejected the API key') && !str_contains($errors[0], 'wrong-secret-key'), 'wrong key: ' . $errors[0]);
    ok(str_contains($errors[1], 'Could not reach Tautulli') && !str_contains($errors[1], 'tau_test'), 'unreachable: ' . $errors[1]);
});

test('Paywarr dashboard: the last 30 days as a card, Wrapped in season, nothing without plays', function () {
    $stats = new PaywarrStats(['tracearr_url' => 'x']);
    $ok = ['state' => 'ok', 'windows' => ['last_30' => ['plays' => 12, 'watch_time_ms' => 9 * 3600000]], 'insights' => ['current_streak' => 4], 'shows' => [['title' => 'Glass <Harbor>']]];
    $html = $stats->dashboardCardHtml($ok, '/stats', true);
    ok(str_contains($html, '>9<') && str_contains($html, '>12<') && str_contains($html, '🔥 4'), 'hours, plays and the streak');
    ok(str_contains($html, 'Glass &lt;Harbor&gt;') && !str_contains($html, '<Harbor>'), 'titles escaped');
    ok(str_contains($html, 'Your year, wrapped'), 'Wrapped in December and January');
    ok(!str_contains($stats->dashboardCardHtml($ok, '/stats', false), 'wrapped'), 'not the rest of the year');
    same('', $stats->dashboardCardHtml(['state' => 'ok', 'windows' => ['last_30' => ['plays' => 0, 'watch_time_ms' => 0]]], '/stats', true), 'no plays: no card');
    ok(str_contains($html, 'href="/stats#wrapped"'), 'Wrapped opens at the Wrapped section');
    $short = $stats->dashboardCardHtml(['state' => 'ok', 'windows' => ['last_30' => ['plays' => 1, 'watch_time_ms' => 25 * 60000]]], '/stats', false);
    ok(str_contains($short, '>25<') && str_contains($short, '>minutes<') && !str_contains($short, '>hours<'), 'under an hour: minutes, not 0 hours');
    same('', $stats->dashboardCardHtml(['state' => 'no_access'], '/stats', true), 'no access: no card');
});
test('admin: nothing is folded away; sections are always open', function () {
    $folded = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../extensions/Others/PaywarrStats', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() === 'php' && preg_match('/->(collapsed|collapsible|persistCollapsed)\(/', (string) file_get_contents($file->getPathname()))) {
            $folded[] = basename($file->getPathname());
        }
    }
    same([], $folded, 'files with folded or foldable sections');
});

test('admin: the pages share one item in Paywarr\'s menu, as tabs; on their own without it', function () {
    $dir = __DIR__ . '/../../extensions/Others/PaywarrStats/Admin/';
    $trait = (string) file_get_contents($dir . 'StatsPage.php');
    ok(str_contains($trait, "paywarrMenu('groupOf')") && str_contains($trait, "paywarrMenu('sortOf')"), 'group and place from Paywarr\'s menu');
    ok(str_contains($trait, 'method_exists($menu, \'navigationItems\')') && str_contains($trait, 'method_exists($menu, \'subNavigation\')') && str_contains($trait, 'SubNavigationPosition::Top'), 'one item and tabs at the top, when Paywarr has them');
    ok(!str_contains($trait, 'Paywarr: Operations'), 'no second menu item');
    foreach (['StatsCustomers', 'StatsServers', 'StatsTrends'] as $page) {
        $code = (string) file_get_contents($dir . 'Pages/' . $page . '.php');
        ok(str_contains($code, "\$navigationGroup = 'Paywarr Stats'"), $page . ': Paywarr Stats without Paywarr\'s menu');
        ok(str_contains($code, '$this->overviewAction()') && !str_contains($code, 'function getNavigationItems'), $page . ': the Stats overview as a button, not in the menu');
    }
});

/* ---------- summary ---------- */

echo "\n" . $results['pass'] . ' passed, ' . count($results['fail']) . " failed\n";
exit($results['fail'] ? 1 : 0);
