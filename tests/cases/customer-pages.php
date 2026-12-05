<?php

/**
 * What customers see: banners, the shop gate, languages, loyalty, mails, reminders, help and more.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;


/* ---------- "your access is ready" banner ---------- */
test('banner: just paid, invitation not created yet -> "being prepared"', function () {
    $service = service();
    $service->updated_at = new DateTimeImmutable('-20 seconds');
    same('preparing', bannerFor($service)['state'] ?? null, 'state');
});
test('banner: gives up on "being prepared" after 15 minutes', function () {
    $service = service();
    $service->updated_at = new DateTimeImmutable('-16 minutes');
    same(null, bannerFor($service), 'no banner');
});
test('banner: invitation created -> "ready" with the link, no call to Wizarr', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    stub('/_test/clear-requests');

    $state = bannerFor($service);
    same('ready', $state['state'], 'state');
    same($data['invite_url'], $state['inviteUrl'], 'link');
    same(0, count(state()['requests']), 'rendered from stored data only');
});
test('banner: the expiry is stored, and an expired link says so', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    $expires = grantProp($service, 'wizarr_invite_expires');
    ok($expires !== null, 'expiry stored');

    same('expired', bannerFor($service, strtotime($expires) + 1)['state'], 'after expiry');
    same('ready', bannerFor($service, strtotime($expires) - 60)['state'], 'before expiry');
});
test('banner: a link that never expires stays "ready"', function () {
    $service = service();
    ext()->createServer($service, settings(['link_lifetime' => 'never']), []);
    ok(grantProp($service, 'wizarr_invite_expires') === null, 'nothing stored');
    same('ready', bannerFor($service, time() + 86400 * 365)['state'], 'still ready a year later');
});
test('banner: gone once the customer has a user', function () {
    $service = subscribed(settings());
    ext()->getActions($service, settings(), $service->propertyArray()); // records the user
    same(null, bannerFor($service), 'no banner');
});
test('banner: withdrawing the link (suspension) also clears the stored expiry', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    ext()->suspendServer($service, settings(), $service->propertyArray());
    ok(grantProp($service, 'wizarr_invite_expires') === null, 'cleared');
});
test('live check: notices that the link was used, records the user and hides the banner', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    same('ready', ext()->liveBannerState($service, $service->propertyArray())['state'], 'before');

    redeem($data['invite_code'], 'mette');
    same('done', ext()->liveBannerState($service, $service->propertyArray())['state'], 'after signing up');
    same('1:mette:jellyfin', grantProp($service, 'wizarr_users'), 'user recorded');
    same(null, bannerFor($service), 'no banner on the next page');
});
test('live check: an expired link is reported as expired', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    stub('/_test/expire', ['code' => $data['invite_code']]);
    same('expired', ext()->liveBannerState($service, $service->propertyArray())['state'], 'expired');
});
test('live check: Wizarr down keeps showing what is stored', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    $state = ext(['host' => 'http://127.0.0.1:1'])->liveBannerState($service, $service->propertyArray());
    same(['ready', $data['invite_url']], [$state['state'], $state['inviteUrl']], 'unchanged');
});
test('banner HTML escapes everything it prints', function () {
    $html = ext()->bannerHtml([
        'state' => 'ready',
        'key' => 'service-1',
        'inviteUrl' => 'https://join.example.com/j/X"><script>alert(1)</script>',
        'serviceUrl' => 'https://pay.example.com/services/1',
        'statusUrl' => 'https://pay.example.com/paywarr/status',
    ]);
    ok(!str_contains($html, '"><script>alert(1)'), 'no injection');
    ok(str_contains($html, 'href="https://join.example.com/j/X&quot;&gt;&lt;script&gt;'), 'escaped');
    ok(str_contains($html, 'data-status-url="https://pay.example.com/paywarr/status"'), 'status url');
    same(1, substr_count($html, '<script>'), 'exactly one script: ours');
});

/* ---------- shop gate ---------- */
test('shop gate: not logged in -> log in first', function () {
    same('login', access(false, false, null, true), 'login');
});
test('shop gate: staff always get in, Discord or not', function () {
    same('allow', access(true, true, null, false), 'admin');
});
test('shop gate: logged in without Discord -> connect it', function () {
    same('connect', access(true, false, null, true), 'connect');
});
test('shop gate: member gets in, non-member is sent to join', function () {
    same('allow', access(true, false, '4242', true), 'member');
    same('join', access(true, false, '4242', false), 'not a member');
});
test('shop gate: Discord down -> "try again", never silently open', function () {
    same('unavailable', access(true, false, '4242', new \Paymenter\Extensions\Servers\Wizarr\DiscordException('down')), 'closed');
    same(1, count(Log::$warnings), 'logged');
});

/* ---------- languages ---------- */
test('admin: the sidebar and the dashboard use the same groups, and every Paywarr page is in one', function () {
    $M = \Paymenter\Extensions\Servers\Wizarr\Admin\PaywarrMenu::class;
    $listed = [];
    foreach ($M::GROUPS as [, $pages]) {
        $listed = array_merge($listed, $pages);
    }
    same(count($listed), count(array_unique($listed)), 'each page once');
    $files = [];
    foreach (glob(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Admin/Pages/Paywarr*.php') as $file) {
        $name = basename($file, '.php');
        if ($name !== 'PaywarrOverview') {
            $files[] = 'Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\Pages\\' . $name;
            ok(str_contains((string) file_get_contents($file), 'use \\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\InPaywarrMenu;'), $name . ' takes its place from the menu');
        }
    }
    same([], array_values(array_diff($files, $listed)), 'pages missing from the menu');
    same('Paywarr: Customers', $M::groupOf('Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\Pages\\PaywarrCustomers'), 'a group');
    same('Paywarr: Setup and status', $M::groupOf('Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\Pages\\PaywarrStatus'), 'another');
    same(['Customers', 'Viewing', 'Mail and offers', 'Setup and status'], array_keys($M::GROUPS), 'four groups, in this order');
    same('Paywarr: Viewing', $M::groupOf('Paymenter\\Extensions\\Others\\PaywarrStats\\Admin\\Pages\\StatsServers'), 'Paywarr Stats\' pages, once');
    same('Paywarr: Mail and offers', $M::groupOf('Paymenter\\Extensions\\Others\\PaywarrSeasons\\Admin\\Pages\\SeasonsCalendar'), 'the Christmas calendar');
    // Paywarr Seasons' pages take their place from the menu through Seasons' own trait (it works without Paywarr too).
    $calendar = (string) file_get_contents(dirname(__DIR__) . '/../extensions/Others/PaywarrSeasons/Admin/InPaywarrMenu.php');
    ok(str_contains($calendar, '$menu::groupOf(static::class)') && str_contains($calendar, '$menu::sortOf(static::class)'), 'Seasons\' pages take their place from the menu');
    foreach (glob(dirname(__DIR__) . '/../extensions/Others/PaywarrSeasons/Admin/Pages/Seasons*.php') as $file) {
        $name = basename($file, '.php');
        $code = (string) file_get_contents($file);
        ok(str_contains($code, 'use InPaywarrMenu;') || str_contains($code, 'extends EventListPage'), $name . ' uses the menu');
        same('Paywarr: Mail and offers', $M::groupOf('Paymenter\\Extensions\\Others\\PaywarrSeasons\\Admin\\Pages\\' . $name), $name . ' is in the menu');
    }
    ok($M::sortOf('Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\Pages\\PaywarrPrices') < $M::sortOf('Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\Pages\\PaywarrSettings'), 'groups in order');
    same(null, $M::groupOf('Nobody'), 'not ours');
    $hubbed = [];
    foreach ($M::HUBS as $hub => [$icon, $pages]) {
        ok(str_starts_with($icon, 'ri-') && count($pages) >= 2, $hub . ': an icon and at least two pages');
        $groups = array_unique(array_map(fn ($page) => $M::groupOf($page), $pages));
        same(1, count($groups), $hub . ': all in one group');
        $sorts = array_map(fn ($page) => $M::sortOf($page), $pages);
        same(range($sorts[0], $sorts[0] + count($pages) - 1), $sorts, $hub . ': side by side, in the group\'s order');
        $hubbed = array_merge($hubbed, $pages);
        same($hub, $M::hubOf($pages[1]), $hub . ': found by its pages');
    }
    same(count($hubbed), count(array_unique($hubbed)), 'a page in one hub at most');
    same(9, count($M::HUBS), 'nine items with tabs');
    same(['App\\Admin\\Resources\\ServerResource', 'App\\Admin\\Resources\\ProductResource'], array_values(array_diff($listed, $hubbed)), 'only Paymenter\'s Servers and Products stand alone');
    $trait = (string) file_get_contents(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Admin/InPaywarrMenu.php');
    ok(str_contains($trait, 'PaywarrMenu::navigationItems(static::class') && str_contains($trait, 'PaywarrMenu::subNavigation(static::class)') && str_contains($trait, 'SubNavigationPosition::Top'), 'Paywarr\'s pages: one item per hub, tabs at the top');
    ok(str_contains($calendar, "method_exists(\$menu, 'navigationItems')") && str_contains($calendar, "method_exists(\$menu, 'subNavigation')"), 'Seasons\' pages too');
    preg_match_all("/'(Paywarr: [^']+)'/", (string) file_get_contents(dirname(__DIR__, 2) . '/docker/smoke-test.cjs'), $named);
    same([], array_values(array_diff(array_unique($named[1]), array_map(fn ($g) => $M::PREFIX . $g, array_keys($M::GROUPS)))), 'the release check only names groups that exist');
    foreach (glob(dirname(__DIR__, 2) . '/docker/*.sh') as $script) {
        same(0, preg_match('/\\|\\s*(grep -q|head\\b)/', (string) file_get_contents($script)), basename($script) . ': no pipe that ends early (a "Broken pipe" under pipefail fails the check by chance)');
    }
    $urlOf = new ReflectionMethod($M, 'urlOf');
    eval('class MenuPageOff { public static function canViewAny() { return true; } public static function getUrl() { throw new RuntimeException("Route [x] not defined."); } }'
        . ' class MenuPageOn { public static function canViewAny() { return true; } public static function getUrl() { return "/admin/on"; } }'
        . ' class MenuPageNotYours { public static function canViewAny() { return false; } public static function getUrl() { return "/admin/no"; } }');
    same('/admin/on', $urlOf->invoke(null, 'MenuPageOn'), 'a page that can be opened');
    same(null, $urlOf->invoke(null, 'MenuPageOff'), 'an extension that is installed but off: no link, no error');
    same(null, $urlOf->invoke(null, 'MenuPageNotYours'), 'not allowed: no link');
    same(null, $urlOf->invoke(null, 'Paymenter\\Extensions\\Others\\NotInstalled\\Page'), 'not installed: no link');
});
test('routes: every rate limit counts on its own (Laravel shares one count per user otherwise)', function () {
    $root = dirname(__DIR__, 2);
    $keys = [];
    foreach (['extensions/Servers/Paywarr/routes.php', 'extensions/Others/PaywarrSeasons/ChristmasCalendar.php', 'extensions/Others/PaywarrSeasons/EventHooks.php'] as $file) {
        preg_match_all("/'throttle:([^']*)'/", (string) file_get_contents("$root/$file"), $m);
        foreach ($m[1] as $limit) {
            $parts = explode(',', $limit);
            ok(count($parts) === 3 && str_starts_with($parts[2], 'paywarr-'), "$file: throttle:$limit has its own key");
            $keys[] = $parts[2] ?? '';
        }
    }
    ok(count($keys) > 20, 'the limits were found');
    same([], array_values(array_unique(array_diff_assoc($keys, array_unique($keys)))), 'no key used twice');
});
test('admin: nothing is folded away; sections and lists are always open', function () {
    $folded = [];
    foreach (['extensions/Servers/Paywarr', 'extensions/Others/PaywarrSeasons', 'admin-theme/overrides'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/../' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php' && preg_match('/->(collapsed|collapsible|persistCollapsed)\(/', (string) file_get_contents($file->getPathname()))) {
                $folded[] = basename($file->getPathname());
            }
        }
    }
    same([], $folded, 'files with folded or foldable sections');
});
test('admin theme: Paymenter files are only replaced where they are Paymenter\'s own; libraries match their checksums', function () {
    $root = dirname(__DIR__, 2);
    $lines = file($root . '/admin-theme/originals.sha256', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $listed = [];
    foreach ($lines as $line) {
        [$hash, $path] = preg_split('/\s+/', $line, 2);
        $listed[] = $path;
        ok($hash === '-' || preg_match('/^[0-9a-f]{64}$/', $hash) === 1, $path . ': a checksum or "-"');
        ok(str_contains((string) file_get_contents($root . '/admin-theme/overrides/' . $path), 'Paywarr Admin Theme'), $path . ': marked as the theme\'s');
    }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/admin-theme/overrides', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $files[] = substr($file->getPathname(), strlen($root . '/admin-theme/overrides/'));
    }
    sort($files);
    sort($listed);
    same($listed, $files, 'every replaced file is listed');
    foreach (file($root . '/public/paywarr-admin/vendor/SHA256SUMS', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        [$hash, $name] = preg_split('/\s+/', $line, 2);
        same($hash, hash_file('sha256', $root . '/public/paywarr-admin/vendor/' . $name), $name . ' matches SHA256SUMS');
    }
    $tags = (new ReflectionClass(\Paymenter\Extensions\Servers\Wizarr\Admin\AdminTheme::class))->getConstant('FILES');
    foreach ($tags as $file) {
        ok(is_file($root . '/public/paywarr-admin/' . $file), $file . ' is there');
    }
});
test('languages: English by default, Danish when Paymenter is set to Danish', function () {
    same('Reset password', Wizarr::t('Reset password'), 'English');
    same('Nulstil adgangskode', inLocale('da', fn () => Wizarr::t('Reset password')), 'Danish');
    same('Nulstil adgangskode', inLocale('da_DK', fn () => Wizarr::t('Reset password')), 'da_DK uses da');
    same('Reset password', inLocale('de', fn () => Wizarr::t('Reset password')), 'no German file: English');
    same('Reset password', inLocale('../../x', fn () => Wizarr::t('Reset password')), 'odd locale: English, no file read');
});
test('languages: placeholders are filled in, in both languages', function () {
    same('4 days left', ext()->remainingText(4 * 86400), 'English');
    same('4 dage tilbage', inLocale('da', fn () => ext()->remainingText(4 * 86400)), 'Danish');
    same('Discord forbundet som Mette.', inLocale('da', fn () => Wizarr::t('Discord connected as :name.', ['name' => 'Mette'])), 'name');
    same(':date – ends Nov 19', Wizarr::t(':remaining – ends :date', ['remaining' => ':date', 'date' => 'Nov 19']), 'a value that looks like a placeholder stays as it is');
});
test('languages: the client area, the box and the Discord button follow the language', function () {
    $service = subscribed(settings());
    $actions = inLocale('da', fn () => labels(ext()->getActions($service, settings(), $service->propertyArray())));
    same(['text:Status=Aktiv', 'text:Brugernavn=mette', 'button:Nulstil adgangskode', 'button:Åbn mediebiblioteket'], $actions, 'client area');
    ok(str_contains(inLocale('da', fn () => ext()->bannerHtml(['state' => 'ready', 'key' => 'k'])), 'Din adgang er klar'), 'box');
    ok(str_contains(inLocale('da', fn () => ext()->discordLoginButton('https://x/login', '')), 'Log ind eller opret konto med Discord'), 'button');
});
test('languages: no Danish translation is left over (new texts may stay English: no new Danish lines)', function () {
    $dir = dirname(__DIR__) . '/../extensions/Servers/Paywarr';
    $code = '';
    $files = ['Paywarr.php', 'ShopGate.php', 'resources/views/discord.blade.php', 'resources/views/report.blade.php', 'resources/views/admin/dashboard-setup.blade.php', 'resources/views/client/direct-requests.blade.php', 'resources/views/client/public-invite.blade.php'];
    foreach (glob(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Concerns/*.php') as $concern) {
        $files[] = 'Concerns/' . basename($concern);
    }
    foreach ($files as $file) {
        $code .= file_get_contents($dir . '/' . $file);
    }
    preg_match_all('/(?:self::t|Wizarr::t|\$t)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/', $code, $m);
    // PHP's own rules: in '...' only \\ and \' are escapes.
    $unquote = fn ($literal) => $literal[0] === "'"
        ? strtr(substr($literal, 1, -1), ['\\\\' => '\\', "\\'" => "'"])
        : stripcslashes(substr($literal, 1, -1));
    // Translated where they are shown, from the list.
    $used = array_unique([...array_map($unquote, $m[1]), ...array_values(Wizarr::REPORT_PROBLEMS)]);
    $danish = json_decode(file_get_contents($dir . '/lang/da.json'), true);
    ok(count($used) > 50, 'found the texts (' . count($used) . ')');
    same([], array_values(array_diff(array_keys($danish), $used)), 'not used any more');
});

/* ---------- welcome mail, gift cards, reminders, queue ---------- */
test('unsubscribe: one kind at a time from the link in each mail; mails about access always come', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $ext = ext([]);
    $user = new \App\Models\User('off@example.com');
    $user->id = 42;
    $user->properties()->updateOrCreate(['key' => 'paywarr_mail_list'], ['name' => 'List', 'value' => '1']);
    same([true, true, true, true, true], [$ext->wantsMail($user, 'essential'), $ext->wantsMail($user, 'news'), $ext->wantsMail($user, 'events'), $ext->wantsMail($user, 'reminders'), $ext->wantsMail($user, 'stats')], 'on the list: everything');
    $W::setMailKind($user, 'reminders', false);
    $W::setMailKind($user, 'stats', false);
    same([true, true, false, false], [$ext->wantsMail($user, 'news'), $ext->wantsMail($user, 'events'), $ext->wantsMail($user, 'reminders'), $ext->wantsMail($user, 'stats')], 'reminders and stats off, the rest still on');
    $W::setMailKind($user, 'reminders', true);
    same(true, $ext->wantsMail($user, 'reminders'), 'back on');
    $W::setMailKind($user, 'news', false);
    same([false, false, true], [$ext->wantsMail($user, 'news'), $ext->wantsMail($user, 'events'), $ext->wantsMail($user, 'essential')], 'off the mail list: no news or events, access mails still');
    same(false, $ext->sendMail('off@example.com', 'Offer', $ext->mailLayout('Offer', '<p>Hi</p>'), $user, 'news'), 'a news mail is not sent');
    same(true, $ext->sendMail('off@example.com', 'Your access', $ext->mailLayout('Your access', '<p>Hi</p>'), $user), 'an access mail is');
    $html = mailsTo('off@example.com')[0]['html'] ?? '';
    ok(!str_contains($html, 'Unsubscribe') && !str_contains($html, '<!--paywarr-unsubscribe-->'), 'with no unsubscribe line');
    $W::setMailKind($user, 'news', true);
    same(true, $ext->sendMail('off@example.com', 'Offer', $ext->mailLayout('Offer', '<p>Hi</p>'), $user, 'news'), 'on again: sent');
    $html = mailsTo('off@example.com')[1]['html'] ?? '';
    ok(str_contains($html, 'Unsubscribe from news and offers') && str_contains($html, 'mail.off'), 'with a link to unsubscribe from just that');
});
test('mail center: every automatic mail in a list; your own words with {placeholders}, or off; a log and the design', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $keep = \App\Models\Property::$rows;
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    foreach ($W::mailCatalog() as $id => $entry) {
        ok(in_array($entry['kind'], ['essential', 'news', 'events', 'reminders', 'stats', 'shows'], true) && $entry['name'] !== '' && $entry['about'] !== '', $id . ': a name, a kind and when');
        if (isset($entry['make'])) {
            [$title, $text] = $W::mailDefaultWords($id);
            foreach (array_keys($entry['vars']) as $var) {
                ok(str_starts_with($var, '_') || str_contains($title . $text, '{' . $var . '}'), $id . ': {' . $var . '} is in the default words');
            }
        }
    }
    same(['Your trial ends soon', 'Your trial of Plus ends on Dec 1. Continue with a subscription and keep your user and everything you have watched.'],
        array_slice(array_values($W::mailParts('trial_ending', ['product' => 'Plus', 'date' => 'Dec 1'])), 0, 2), 'Paywarr\'s words');
    $W::setMailChoice('trial_ending', ['subject' => '{product} ends {date}', 'text' => "Hi!\n\n{product} ends on {date}."]);
    same(['Plus ends Dec 1', "Hi!\n\nPlus ends on Dec 1.", 'reminders'], [$W::mailParts('trial_ending', ['product' => 'Plus', 'date' => 'Dec 1'])['title'], $W::mailParts('trial_ending', ['product' => 'Plus', 'date' => 'Dec 1'])['text'], $W::mailParts('trial_ending', ['product' => 'Plus', 'date' => 'Dec 1'])['kind']], 'your words, filled in');
    $service = wizarrService(71);
    ok(in_array('mail', ext()->notifyMail($service, 'trial_ending', ['product' => 'Plus', 'date' => 'Dec 1'], 'https://shop'), true), 'sent with your words');
    $html = mailsTo('customer71@example.com')[0]['html'] ?? '';
    ok(str_contains($html, 'Plus ends on Dec 1.') && str_contains($html, 'https://shop'), 'your text and the button');
    same('trial_ending', $W::storeGet('mail_log', [])[0]['mail'] ?? null, 'logged');
    same(1, $W::mailCountsSince('mail_counts_by_mail', 30)['trial_ending'] ?? 0, 'counted');
    $W::setMailChoice('trial_ending', ['off' => true]);
    same([], ext()->notifyMail($service, 'trial_ending', ['product' => 'Plus', 'date' => 'Dec 1'], 'https://shop'), 'switched off: nothing at all');
    same(false, ext()->sendMail('x@example.com', 'Hi', '<p>Hi</p>', null, 'essential', 'trial_ending'), 'not by sendMail either');
    $W::setMailChoice('trial_ending', []);
    same([], $W::mailChoices(), 'back to Paywarr\'s: nothing kept');
    $W::setMailChoice('welcome', ['subject' => 'Velkommen!']);
    same('Velkommen!', $W::mailSubject('welcome', 'Welcome'), 'an HTML mail: your subject');
    same(1, count(array_filter(array_keys($W::mailCatalog()), fn ($id) => $id === 'welcome')), 'welcome is in the list');
    $W::storePut('mail_design', ['colour' => '#ff0055', 'logo' => 'name', 'footer' => 'Example Media ApS, Somewhere 1']);
    $html = ext()->mailLayout('Hi', '<p>x</p>', ['Go', 'https://x']);
    ok(str_contains($html, '#ff0055') && str_contains($html, 'Example Media ApS, Somewhere 1'), 'the design: colour and the line at the bottom');
    \App\Models\Property::$rows = $keep;
});
test('capacity: seats per media server count users, unused invitations and unpaid orders; a full server sells out its products', function () {
    $now = 1_800_000_000;
    $inventory = [['ok' => true, 'kind' => 'wizarr', 'key' => 'w1', 'host' => 'http://wizarr', 'paymenter' => [5 => 'Wizarr'],
        'servers' => [['id' => 1, 'name' => 'Jelly', 'type' => 'jellyfin', 'users' => 8], ['id' => 2, 'name' => 'Plexy', 'type' => 'plex', 'users' => 3]],
        'invitations' => [
            ['used_by' => '', 'status' => 'pending', 'expires' => '', 'servers' => ['Jelly']],
            ['used_by' => 'bob', 'status' => 'used', 'expires' => '', 'servers' => ['Jelly']],
            ['used_by' => '', 'status' => 'pending', 'expires' => date('c', $now - 60), 'servers' => ['Jelly']],
        ]]];
    $plus = (object) ['id' => 7, 'name' => 'Plus', 'server_id' => 5, 'settings' => []];
    $pending = [(object) ['product_id' => 7]];
    $rows = ext()->capacityRows($inventory, [$plus], $pending, ['w1|1' => 10], $now);
    same([8, 1, 1, 10, 0], [$rows['w1|1']['users'], $rows['w1|1']['invitations'], $rows['w1|1']['pending'], $rows['w1|1']['used'], $rows['w1|1']['free']], 'users + unused invitation + unpaid order = full');
    same(null, $rows['w1|2']['free'], 'no maximum: no limit');
    same([7 => 0], \Paymenter\Extensions\Servers\Wizarr\Wizarr::productFreeSeats($rows), 'the product sells out');
    $rows = ext()->capacityRows($inventory, [$plus], [], ['w1|1' => 12, 'w1|2' => 4], $now);
    same([7 => 1], \Paymenter\Extensions\Servers\Wizarr\Wizarr::productFreeSeats($rows), 'on two servers: the fewest free');
});
test('waiting list: in order, once per address; free seats mail the next, held 48 hours, then the next in line', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $keep = \App\Models\Property::$rows;
    $now = 1_800_000_000;
    same(1, $W::joinWaitlist(7, 'A@example.com', null, $now), 'first');
    same(2, $W::joinWaitlist(7, 'b@example.com', null, $now + 10), 'second');
    same(1, $W::joinWaitlist(7, 'a@example.com', null, $now + 20), 'the same address keeps its place');
    $all = $W::waitlist();
    $ids = array_keys($all);
    same(['mail' => [], 'drop' => []], $W::waitlistDue($all, [7 => 0], $now), 'full: nobody');
    same(['mail' => [$ids[0]], 'drop' => []], $W::waitlistDue($all, [7 => 1], $now), 'one seat: the first');
    $all[$ids[0]]['mailed'] = $now;
    same(['mail' => [], 'drop' => []], $W::waitlistDue($all, [7 => 1], $now + 3600), 'the seat is held for them');
    same(['mail' => [$ids[1]], 'drop' => [$ids[0]]], $W::waitlistDue($all, [7 => 1], $now + 49 * 3600), 'after 48 hours: the next');
    \App\Models\Property::$rows = $keep;
});
test('my devices: streams now and devices in 30 days for the customer\'s own users only', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $accounts = ['jellyfin|anna' => true];
    $streams = [['id' => 's1', 'server_type' => 'jellyfin', 'username' => 'Anna'], ['id' => 's2', 'server_type' => 'jellyfin', 'username' => 'bo']];
    same(['s1'], array_column($W::streamsFor($streams, $accounts), 'id'), 'only theirs');
    $history = [
        ['server_type' => 'jellyfin', 'user' => ['username' => 'anna'], 'device' => 'Apple TV', 'player' => 'Swiftfin', 'started_at' => '2026-11-20T20:00:00Z'],
        ['server_type' => 'jellyfin', 'user' => ['username' => 'anna'], 'device' => 'Apple TV', 'player' => 'Swiftfin', 'started_at' => '2026-11-22T20:00:00Z'],
        ['server_type' => 'jellyfin', 'user' => ['username' => 'anna'], 'device' => 'iPhone', 'player' => 'Jellyfin', 'started_at' => '2026-11-10T08:00:00Z'],
        ['server_type' => 'jellyfin', 'user' => ['username' => 'bo'], 'device' => 'TV', 'player' => 'X', 'started_at' => '2026-11-23T08:00:00Z'],
    ];
    $devices = $W::devicesFrom($history, $accounts);
    same([['Apple TV', 2], ['iPhone', 1]], array_map(fn ($d) => [$d['device'], $d['plays']], $devices), 'grouped, newest first');
});
test('media operations: queue signals, stalled downloads and disk space from both Arr services', function () {
    $host = $GLOBALS['STUB'];
    $ext = ext(['sonarr_url' => $host . '/sonarr', 'sonarr_api_key' => 'arr-key',
        'radarr_url' => $host . '/radarr', 'radarr_api_key' => 'arr-key']);
    $downloading = ['title' => 'Slow release', 'status' => 'downloading', 'sizeleft' => 1500, 'downloadId' => 'download-42'];
    $queue = [$downloading, ['title' => 'Needs import', 'status' => 'completed', 'trackedDownloadState' => 'importBlocked',
        'statusMessages' => [['title' => 'import', 'messages' => ['Folder is empty']]]]];
    $now = time();
    for ($i = 2; $i >= 0; $i--) {
        stub('/_test/arr', ['queue' => ['sonarr' => $queue], 'disks' => [
            'sonarr' => [['path' => '/media', 'label' => 'Movies', 'freeSpace' => 100 + 10 * $i, 'totalSpace' => 200]],
            'radarr' => [['path' => '/archive', 'freeSpace' => 0, 'totalSpace' => 200]],
        ]]);
        $ext->sampleArrOperations($now - 3 * 86400 + (2 - $i) * 86400);
    }
    foreach ([$now - 7200, $now - 3600, $now] as $at) {
        $ext->sampleArrOperations($at);
    }
    $status = $ext->arrOperations();
    same(['Sonarr', 'Radarr'], array_keys($status), 'both configured services are visible');
    same(['No progress across two hours of checks', 'Import blocked'], array_column($status['Sonarr']['queue'], 'reason'), 'real no-progress and provider warnings');
    same('Folder is empty', $status['Sonarr']['queue'][1]['detail'], 'provider message');
    ok(in_array($status['Sonarr']['disks']['/media']['days'], [15, 16], true), 'time to fill at the current usage rate');
    same(0, $status['Radarr']['disks']['/archive']['days'], 'disk already full');
    $sample = Wizarr::arrQueueObservations([$downloading], [], $now - 7200);
    $sample = Wizarr::arrQueueObservations([$downloading], $sample, $now - 3600);
    $sample = Wizarr::arrQueueObservations([$downloading], $sample, $now);
    same([], Wizarr::arrQueueIssues([array_replace($downloading, ['sizeleft' => 1000])], $sample, $now), 'progress clears the stall');
    same([], Wizarr::arrQueueIssues([$downloading], $sample, $now + 7200), 'old measurements do not count as a stall');
    same(null, Wizarr::arrDaysUntilFull([['free' => 100, 'total' => 200, 'at' => $now - 86400]], ['free' => 50, 'total' => 200, 'at' => $now], $now), 'too few measurements');
});
test('media operations: Arr edits preserve the rest of each resource and record the actor and changes', function () {
    $host = $GLOBALS['STUB'];
    $ext = ext(['sonarr_url' => $host . '/sonarr', 'sonarr_api_key' => 'arr-key']);
    $profile = ['id' => 3, 'name' => 'HD', 'minFormatScore' => 0, 'cutoff' => 22, 'items' => [['quality' => ['id' => 22], 'allowed' => true]]];
    $format = ['id' => 3, 'name' => 'Movie', 'includeCustomFormatWhenRenaming' => false, 'specifications' => [['name' => 'Keep']]];
    stub('/_test/arr', ['configuration' => ['sonarr' => ['qualityprofile' => ['3' => $profile], 'customformat' => ['3' => $format]]]]);
    same([3 => 'HD · Minimum score 0'], $ext->arrConfigurationOptions('sonarr', 'profile'), 'shows current settings');
    ok($ext->updateArrConfiguration('sonarr', 'profile', 3, ['minFormatScore' => 25, 'cutoff' => 99], 99), 'profile update succeeded');
    ok($ext->updateArrConfiguration('sonarr', 'format', 3, ['name' => 'Films', 'includeCustomFormatWhenRenaming' => true], 99), 'format update succeeded');
    ok(!$ext->updateArrConfiguration('sonarr', 'format', 3, ['name' => 'Films'], 99), 'unchanged format needs no write');
    $changes = array_values(array_filter(state()['requests'], fn (array $row) => $row['method'] === 'PUT'));
    same([array_replace($profile, ['minFormatScore' => 25]), array_replace($format, ['name' => 'Films', 'includeCustomFormatWhenRenaming' => true])],
        array_column($changes, 'body'), 'only the permitted fields changed');
    $events = array_values(array_filter(Log::$infos, fn ($item) => is_array($item) && $item[0] === 'Paywarr: Arr configuration updated'));
    same(['provider' => 'sonarr', 'type' => 'profile', 'record' => 3, 'user_id' => 99, 'before' => ['minFormatScore' => 0], 'after' => ['minFormatScore' => 25]],
        $events[0][1] ?? null, 'the log contains the actor and changes');
    same(2, count($events), 'the log records only successful changes');
});
test('coming soon: Sonarr episodes per show and day, Radarr movies on their home release; nothing already there', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = strtotime('2026-11-24T12:00:00Z');
    $poster = [['coverType' => 'poster', 'remoteUrl' => 'https://image.tmdb.org/p.jpg']];
    $eps = [
        ['airDateUtc' => '2026-11-26T02:00:00Z', 'seasonNumber' => 2, 'episodeNumber' => 1, 'hasFile' => false, 'series' => ['title' => 'Severance', 'images' => $poster]],
        ['airDateUtc' => '2026-11-26T03:00:00Z', 'seasonNumber' => 2, 'episodeNumber' => 2, 'hasFile' => false, 'series' => ['title' => 'Severance', 'images' => $poster]],
        ['airDateUtc' => '2026-11-27T02:00:00Z', 'seasonNumber' => 1, 'episodeNumber' => 5, 'hasFile' => true, 'series' => ['title' => 'Done', 'images' => []]],
    ];
    $shows = $W::comingFromSonarr($eps, $now);
    same([['Severance', [1, 2], true, 'https://image.tmdb.org/p.jpg']], array_map(fn ($i) => [$i['title'], $i['episodes'], $i['premiere'], $i['poster']], $shows), 'one entry, a new season, not what is already there');
    $movies = $W::comingFromRadarr([
        ['title' => 'Dune 3', 'year' => 2026, 'inCinemas' => '2026-12-01', 'digitalRelease' => '2027-02-01T00:00:00Z', 'hasFile' => false, 'images' => $poster],
        ['title' => 'Cinema only', 'inCinemas' => '2026-12-01', 'hasFile' => false],
    ], $now);
    same([['Dune 3', '2027-02-01']], array_map(fn ($i) => [$i['title'], gmdate('Y-m-d', $i['at'])], $movies), 'on the digital release; cinema only is left out');
});
test('save with yearly: periods a year and the saving', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same([12, 4, 0, 0], [$W::periodsPerYear('month', 1), $W::periodsPerYear('month', 3), $W::periodsPerYear('month', 12), $W::periodsPerYear('year', 1)], 'monthly, quarterly; yearly is not offered');
    same(['now' => 588.0, 'save' => 99.0, 'percent' => 16], $W::yearlySaving(49, 12, 489), '49 a month or 489 a year');
    same(0, $W::yearlySaving(49, 12, 600)['save'], 'yearly not cheaper: no offer');
});
test('at risk: paying customers by how long since they watched; trials and Silo-only left out', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = 1_800_000_000;
    $last = $W::lastPlayPer([['server_type' => 'jellyfin', 'user' => ['username' => 'customer81'], 'started_at' => date('c', $now - 20 * 86400)]]);
    $paying = wizarrService(81);
    $paying->price = 49;
    $paying->properties()->updateOrCreate(['key' => 'wizarr_users'], ['name' => 'Users', 'value' => '1:customer81:jellyfin']);
    $rows = ext()->atRiskRows([$paying], $last, $now - 60 * 86400, $now);
    same(20, $rows[81]['idle'] ?? null, '20 days since they watched');
    $free = wizarrService(82);
    $free->price = 0;
    same([], ext()->atRiskRows([$free], $last, $now - 60 * 86400, $now), 'not paying: not listed');
    $parts = $W::mailParts('inactive', ['name' => '', 'product' => 'Plus', 'days' => 20, 'titles' => 'Dune, Up']);
    ok(str_contains($parts['text'], 'Dune, Up') && $parts['kind'] === 'reminders', 'the mail has new titles and can be unsubscribed from');
});
test('discount codes: which Paywarr feature made a code', function () {
    $P = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same(['gift', 'back', 'thanks', 'friend', 'campaign', 'other'], [
        $P::couponKind('GIFT-AB12-CD34', 1, [], []), $P::couponKind('BACK-AB12-CD34', 2, [], []), $P::couponKind('THANKS-AB12-CD34', 3, [], []),
        $P::couponKind('ANNA-5BK3', 4, [4 => 0], []), $P::couponKind('BLACKFRIDAY25', 5, [], ['BLACKFRIDAY25' => 0]), $P::couponKind('MYOWN', 6, [], []),
    ], 'by prefix, the friend coupons and the campaigns');
});
test('settings: the server keeps the connection; the rest is moved once to Paywarr -> Settings and read from there', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $keep = \App\Models\Property::$rows;
    $names = array_column(ext()->allConfigFields(), 'name');
    same([], array_values(array_diff($names, $W::CONNECTION_KEYS, $W::globalKeys())), 'every setting is on the server or a tab');
    same([], array_values(array_diff($W::globalKeys(), $names)), 'every tab setting exists');
    $freshFields = array_column(ext()->getConfig(), null, 'name');
    same(['connection_type', 'host', 'public_url', 'api_key'], array_keys($freshFields), 'one selector for all connection types');
    same(['plex', 'jellyfin', 'emby', 'silo'], array_column($freshFields['connection_type']['options'], 'value'), 'only direct connections can be chosen');
    same('', $freshFields['connection_type']['default'], 'a fresh server asks which connection to use');
    $plexFields = array_column(ext()->getConfig(['backend' => 'own', 'media_type' => 'plex']), null, 'name');
    same(\Paymenter\Extensions\Servers\Wizarr\Admin\ConnectPlexServer::class, $plexFields['host']['action'], 'Plex shows a sign-in action on the server form');
    same(['Plex token', 'http://192.168.1.10:32400', 'https://app.plex.tv/'], [$plexFields['api_key']['label'], $plexFields['host']['placeholder'], $plexFields['public_url']['placeholder']], 'direct Plex sees Plex-specific examples');
    same('plex', $plexFields['connection_type']['default'], 'existing direct Plex settings select Plex');
    foreach (['plex', 'jellyfin', 'emby', 'silo'] as $backend) {
        $fields = ['connection_type', 'host', 'public_url', 'api_key'];
        if ($backend !== 'silo') {
            $fields[] = 'requests_seerr_instance';
        }
        same($fields, array_column(ext()->getConfig(['connection_type' => $backend]), 'name'), $backend . ' connection fields');
    }
    $direct = ext(['connection_type' => 'plex', 'backend' => 'own', 'media_type' => 'emby']);
    same(['own', 'plex'], [$direct->config('backend'), $direct->config('media_type')], 'the current connection wins over old settings');
    $W::forgetGlobalSettings();
    same('7', ext(['news_day' => '7'])->config('news_day'), 'before moving: the server\'s value');
    $server = (object) ['settings' => ['host' => 'http://w', 'news_day' => '5', 'discord_bot_token' => 'secret', 'winback_days' => '']];
    $moved = $W::migrateSettings([$server]);
    same(['news_day' => '5', 'discord_bot_token' => 'secret'], $moved, 'moved: what had a value');
    same(null, $W::migrateSettings([$server]), 'only once');
    $W::forgetGlobalSettings();
    same(['5', 'secret', null, 'http://w'], [ext(['news_day' => '7', 'host' => 'http://w'])->config('news_day'), ext()->config('discord_bot_token'), ext(['winback_days' => '30'])->config('winback_days'), ext(['host' => 'http://w'])->config('host')],
        'after: from Settings (an empty one stays empty), the connection from the server');
    ok(str_starts_with((string) (\Paymenter\Extensions\Servers\Wizarr\Wizarr::storeGet('settings')['discord_bot_token'] ?? ''), 'enc:'), 'secrets are kept encrypted');
    \App\Models\Property::$rows = $keep;
    $W::forgetGlobalSettings();
});
test('because you watched: what others who watched your latest title also watched, without what you have seen', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $poster = fn ($t) => '/api/v1/images/proxy?server=s&url=' . $t;
    $play = fn ($user, $title, $at) => ['server_type' => 'jellyfin', 'user' => ['username' => $user], 'media_type' => 'movie', 'media_title' => $title, 'poster_url' => $poster($title), 'started_at' => date('c', $at)];
    $now = 1_800_000_000;
    $plays = [
        $play('anna', 'Dune', $now - 100), $play('anna', 'Arrival', $now - 5000),
        $play('bo', 'Dune', $now), $play('bo', 'Sicario', $now), $play('bo', 'Arrival', $now),
        $play('cy', 'Dune', $now), $play('cy', 'Sicario', $now), $play('cy', 'Heat', $now),
        $play('di', 'Up', $now),
    ];
    $recs = $W::recommendFor($plays, ['jellyfin|anna' => true]);
    same('Dune', $recs['seed'], 'her latest title');
    same(['Sicario', 'Heat'], array_column($recs['items'], 'title'), 'most shared first; not what she saw; not from people with nothing in common');
    same(['seed' => null, 'items' => []], $W::recommendFor($plays, ['jellyfin|nobody' => true]), 'nothing watched: nothing');
});
test('most wanted: a request is a vote, others add theirs once, done when on the server', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $keep = \App\Models\Property::$rows;
    same(1, $W::voteWish(1, 'movie', 101, 'Dune', 2021, 'https://image.tmdb.org/p.jpg'), 'the request');
    same(2, $W::voteWish(2, 'movie', 101), 'a second customer');
    same(2, $W::voteWish(2, 'movie', 101), 'once each');
    same(1, $W::voteWish(3, 'tv', 202, 'Severance'), 'another title');
    same(['movie:101', 'tv:202'], array_keys($W::mostWanted()), 'most votes first');
    same('Dune', $W::wishes()['movie:101']['title'], 'with its title');
    same(0, $W::voteWish(1, 'movie', 0), 'no title: no vote');
    $W::wishesAvailable(['movie:101']);
    same(['tv:202'], array_keys($W::mostWanted()), 'on the server: off the list');
    \App\Models\Property::$rows = $keep;
});
test('home-screen app: the manifest, and a square icon', function () {
    $m = ext()->appManifest();
    same(['standalone', '192x192', '512x512'], [$m['display'], $m['icons'][0]['sizes'], $m['icons'][1]['sizes']], 'installable as an app');
    $png = \Paymenter\Extensions\Servers\Wizarr\Wizarr::squareIcon(null, 192, '#0b0a14');
    ok(str_starts_with($png, "\x89PNG"), 'a PNG even without a logo');
    if (function_exists('imagecreatetruecolor')) {
        same([192, 192], array_slice(getimagesizefromstring($png), 0, 2), 'square, the size asked');
    }
});
test('updates: the version in a file, and the changelog sections newer than what is installed', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same('1.38.0', $W::versionIn("#[ExtensionMeta(\n    name: 'Paywarr',\n    version: '1.38.0',\n)]"), 'read from the attribute');
    $log = "# Changelog\n\n## 1.38.0 (2026-11-26)\n\n- New A\n\n## 1.37.2 (2026-11-25)\n\n- Fix B\n\n## 1.37.1 (2026-11-25)\n\n- C\n";
    same(['1.38.0' => '- New A', '1.37.2' => '- Fix B'], $W::newerSections($log, '1.37.1'), 'only what is newer');
});
test('backup: everything Paywarr keeps, without secrets; restoring keeps the keys you have', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $backup = $W::backupData(['campaigns' => '[{"id":"a"}]', 'settings' => json_encode(['news_day' => '5', 'discord_bot_token' => 'enc:x'])], '1.38.0');
    same([['id' => 'a']], $backup['data']['campaigns'], 'the data');
    same(['news_day' => '5'], $backup['data']['settings'], 'no token in the file');
    $keep = \App\Models\Property::$rows;
    $W::storePut('settings', ['news_day' => '1', 'discord_bot_token' => 'enc:mine']);
    same(2, $W::restoreBackup($backup), 'two parts back');
    same(['news_day' => '5', 'discord_bot_token' => 'enc:mine'], $W::storeGet('settings'), 'settings back, the token kept');
    $threw = false;
    try {
        $W::restoreBackup(['data' => []]);
    } catch (\Throwable $e) {
        $threw = true;
    }
    ok($threw, 'not a backup: refused');
    \App\Models\Property::$rows = $keep;
    $W::forgetGlobalSettings();
});
test('silo through tracearr: silo users count once tracearr watches silo; posters and status follow', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $props = ['wizarr_users' => '7:Mette:silo,11:anna:jellyfin'];
    same(['jellyfin|anna'], ext()->streamAccounts($props, false), 'without: Silo is asked itself, not through Tracearr');
    same(['silo|mette', 'jellyfin|anna'], ext()->streamAccounts($props, true), 'with: Silo users like the others');
    same(false, ext()->tracearrHasSilo(), 'no Tracearr: no');
    $path = $W::addedPosterPath(['rating_key' => 'abc-123', 'server_id' => 'srv', 'server_type' => 'silo']);
    ok(str_contains(urldecode((string) $path), 'url=/content/abc-123/poster'), 'a Silo poster through Tracearr');
    $state = ext()->monitorStatus(1_800_000_000, [['server_name' => 'Silo', 'server_type' => 'silo', 'status' => 'up'], ['server_name' => 'Jelly', 'server_type' => 'jellyfin', 'status' => 'up']]);
    ok(is_array($state), 'status with a Silo server in Tracearr: no second check of Silo');
});
test('tracearr extras: library numbers, and new devices per customer (once each)', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $libs = [
        ['server_type' => 'jellyfin', 'movie_count' => 1200, 'show_count' => 0, 'episode_count' => 0, 'total_file_size' => 10, 'resolutions' => ['4k' => 150, '1080p' => 1000]],
        ['server_type' => 'jellyfin', 'movie_count' => 0, 'show_count' => 300, 'episode_count' => 9000, 'total_file_size' => 20, 'resolutions' => ['2160p' => 20]],
        ['server_type' => 'plex', 'movie_count' => 50, 'show_count' => 0, 'episode_count' => 0, 'total_file_size' => 5, 'resolutions' => []],
    ];
    same(['movies' => 1250, 'shows' => 300, 'episodes' => 9000, 'uhd' => 170, 'bytes' => 35], $W::libraryTotals($libs), 'everything');
    same(1200, $W::libraryTotals($libs, ['jellyfin'])['movies'], 'only a product\'s server types');
    same('1.250 movies · 300 shows · 9.000 episodes · 170 in 4K', $W::libraryLine($W::libraryTotals($libs)), 'as a line');

    $play = fn ($user, $device, $at) => ['server_type' => 'jellyfin', 'user' => ['username' => $user], 'device' => $device, 'player' => 'App', 'platform' => '', 'started_at' => $at];
    $known = [7 => ['apple tv|app|' => 1]];
    $new = $W::newDevices([$play('anna', 'Apple TV', '2026-11-27T10:00:00Z'), $play('anna', 'iPhone', '2026-11-27T11:00:00Z'), $play('anna', 'iPhone', '2026-11-27T12:00:00Z'), $play('bo', 'TV', '2026-11-27T12:00:00Z')],
        ['jellyfin|anna' => 7], $known, 100);
    same([7], array_keys($new), 'only customers; strangers left out');
    same(['iPhone'], array_column($new[7], 'device'), 'the new device once, not the one she has');
    ok(isset($known[7]['iphone|app|']), 'and remembered');
});
test('catalog counts use the subscribed server and count each selected library once', function () {
    $servers = [
        ['server_id' => 'silo-live', 'server_type' => 'silo', 'server_name' => 'Silo'],
        ['server_id' => 'silo-old', 'server_type' => 'silo', 'server_name' => 'Silo', 'historical' => true],
        ['server_id' => 'plex-live', 'server_type' => 'plex', 'server_name' => 'Plex'],
    ];
    $movieLibrary = ['server_id' => 'silo-live', 'library_id' => '12', 'movie_count' => 1741];
    $libraries = [$movieLibrary, $movieLibrary,
        ['server_id' => 'silo-live', 'library_id' => '13', 'show_count' => 105],
        ['server_id' => 'silo-old', 'library_id' => '12', 'movie_count' => 1742],
        ['server_id' => 'plex-live', 'library_id' => '12', 'movie_count' => 1742],
    ];
    $target = ['type' => 'silo', 'name' => 'Silo', 'connection' => 'silo|https://silo.example.com', 'libraries' => null];
    $scoped = Wizarr::catalogLibraries($libraries, $servers, [$target, $target]);
    same([1741, 105], array_values(array_intersect_key(Wizarr::libraryTotals($scoped), array_flip(['movies', 'shows']))), 'only the active Silo server, even with repeated subscriptions');
    $movieOnly = array_replace($target, ['libraries' => ['12']]);
    same([$movieLibrary], Wizarr::catalogLibraries($libraries, $servers, [$movieOnly]), 'only permitted library IDs on the matching server');

    $servers[] = ['server_id' => 'silo-other', 'server_type' => 'silo', 'server_name' => 'Another Silo'];
    same([], Wizarr::catalogLibraries($libraries, $servers, [array_replace($target, ['name' => 'Unmatched'])]), 'never guess between two live servers of the same type');
    same($scoped, Wizarr::catalogLibraries($libraries, $servers, [$target]), 'a matching name isolates one of the two live Silo servers');
});
test('new episodes of your shows: matched by the show on the server, to those who watch it; once a day at 17', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $plays = [
        ['server_type' => 'jellyfin', 'user' => ['username' => 'anna'], 'media_type' => 'episode', 'show_title' => 'Severance', 'grandparent_rating_key' => 'sev'],
        ['server_type' => 'jellyfin', 'user' => ['username' => 'bo'], 'media_type' => 'episode', 'show_title' => 'The Bear', 'grandparent_rating_key' => 'bear'],
        ['server_type' => 'plex', 'user' => ['username' => 'anna'], 'media_type' => 'episode', 'show_title' => 'Severance', 'grandparent_rating_key' => '999'],
    ];
    $episodes = [['server_type' => 'jellyfin', 'grandparent_rating_key' => 'sev', 'title' => 'Cold Harbor'], ['server_type' => 'jellyfin', 'grandparent_rating_key' => 'sev', 'title' => 'Woe\'s Hollow'],
        ['server_type' => 'jellyfin', 'grandparent_rating_key' => 'bear', 'title' => 'Forks'], ['server_type' => 'jellyfin', 'grandparent_rating_key' => 'other', 'title' => 'X']];
    same([7 => ['Severance' => ['Cold Harbor', 'Woe\'s Hollow']]], $W::newEpisodesFor($episodes, $plays, ['jellyfin|anna' => 7]), 'her show only, matched on the same server');
    same("• Severance: Cold Harbor, Woe's Hollow", $W::episodeLines(['Severance' => ['Cold Harbor', 'Woe\'s Hollow']]), 'as lines');
    $day = strtotime('2026-11-26 17:30:00');
    same([true, false, false, true], [$W::showAlertsDue('daily', $day - 86400, $day), $W::showAlertsDue('daily', $day - 600, $day), $W::showAlertsDue('daily', $day - 86400, strtotime('2026-11-26 12:00')), $W::showAlertsDue('instant', $day - 60, $day)],
        'daily: once, after 17; instant: always');
    same([false, true], [$W::showAlertsDue('weekly', $day - 86400 * 7, $day), $W::showAlertsDue('weekly', $day - 86400 * 7, strtotime('2026-11-29 17:10'))], 'weekly: Sundays');
});
test('welcome mail: link, steps, apps for the media server, Discord and your own words; Paymenter\'s mail stays for re-invites only when off', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $service = wizarrService(60);
    $service->product->name = 'Jellyfin Plus';
    $welcome = ext(['welcome_mail' => '1', 'welcome_text' => "Velkommen til familien!\nHusk at hygge.", 'discord_invite_url' => 'https://discord.gg/example']);
    $data = $welcome->createServer($service, settings(), []);
    [$mail] = mailsTo('customer60@example.com');
    same('Welcome to Jellyfin Plus', $mail['subject'], 'subject');
    foreach ([$data['invite_url'], 'Create your user on Jellyfin', 'Velkommen til familien!<br />', 'jellyfin.org/downloads/clients', 'https://discord.gg/example', 'Getting started', 'jellyfin.example.com'] as $needle) {
        ok(str_contains($mail['html'], $needle), 'has ' . $needle);
    }
    \App\Helpers\NotificationHelper::$sent = [];
    $welcome->adminNewInvitation($service, true);
    same(['Your new link for Jellyfin Plus'], array_column(array_slice(mailsTo('customer60@example.com'), 1), 'subject'), 'a new link: Paywarr\'s mail');
    same([], \App\Helpers\NotificationHelper::$sent, 'not Paymenter\'s');

    \Illuminate\Support\Facades\Mail::$sent = [];
    ext()->createServer(wizarrService(61), settings(), []);
    same([], mailsTo('customer61@example.com'), 'off: no welcome mail (Paymenter sends its own)');
});
test('gift card: a one-time code worth what was paid, the client area, sending it to a friend', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $service = wizarrService(62);
    $service->price = 147.0;
    $service->product->settings = ['gift_months' => '3'];
    $made = [];
    $data = ext()->createGift($service, $service->product->settings, function (array $coupon, array $products) use (&$made) { $made[] = $coupon; return 501; });
    ok(preg_match('/^GIFT-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $data['gift_code']) === 1, 'a code: ' . $data['gift_code']);
    same(['fixed', 49.0, 3, 1, 1, 'price'], [$made[0]['type'], $made[0]['value'], $made[0]['recurring'], $made[0]['max_uses'], $made[0]['max_uses_per_user'], $made[0]['applies_to']], '49 off three periods, once');
    same([], state()['invitations'], 'no invitation');
    ok(str_contains(mailsTo('customer62@example.com')[0]['html'] ?? '', $data['gift_code']), 'the buyer gets the code');
    same($data, ext()->createGift($service, $service->product->settings, fn () => throw new RuntimeException('twice')), 'run again: the same code');

    same(['text:Gift code=' . $data['gift_code'], 'button:Send it to a friend'], array_values(array_filter(labels(ext()->getActions($service, $service->product->settings, $service->propertyArray())), fn ($l) => !str_starts_with($l, 'text:Status'))), 'client area');
    ext()->sendGift($service, 'friend@example.com', 'Ole', 'Glædelig jul!');
    [$friend] = mailsTo('friend@example.com');
    ok(str_contains($friend['subject'], 'gave you a gift') && str_contains($friend['html'], $data['gift_code']) && str_contains($friend['html'], 'Glædelig jul!') && str_contains($friend['html'], 'Hi Ole,'), 'the friend gets code, message and how');
    same('friend@example.com', $service->propertyArray()['gift_sent_to'] ?? null, 'noted');
    tellsCustomer(fn () => ext()->sendGift($service, 'not-an-email'), 'doesn\'t look right', 'a bad address');
    same(null, ext()->bannerState($service, $service->propertyArray()), 'no access box for a gift card');
});
test('gift card: sent on a day the buyer chooses, at 8:00; cancelled; dropped once used', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    \App\Models\Property::$rows = [];
    $service = wizarrService(63);
    $service->product->settings = ['gift_months' => '1'];
    \App\Models\Service::$all = [$service];
    $code = ext()->createGift($service, $service->product->settings, fn () => 502)['gift_code'];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    tellsCustomer(fn () => ext()->planGift($service, 'friend@example.com', '', '', date('Y-m-d')), 'from tomorrow', 'today is not later');
    tellsCustomer(fn () => ext()->planGift($service, 'friend@example.com', '', '', '2026-02-31'), 'from tomorrow', 'not a day');
    $on = date('Y-m-d', strtotime('+3 days'));
    ext()->planGift($service, 'friend@example.com', 'Ole', 'Tillykke!', $on);
    same(['friend@example.com', $on], [$W::giftPlan(63)['email'], $W::giftPlan(63)['on']], 'planned');
    ok(in_array('text:Planned=friend@example.com on ' . date('M j, Y', strtotime($on)), labels(ext()->getActions($service, $service->product->settings, $service->propertyArray())), true), 'the client area shows it');
    same(0, ext()->runPlannedGifts(strtotime($on . ' -1 day 12:00')), 'not the day before');
    same(0, ext()->runPlannedGifts(strtotime($on . ' 07:30')), 'not before 8:00');
    same([], mailsTo('friend@example.com'), 'nothing sent yet');
    same(1, ext()->runPlannedGifts(strtotime($on . ' 08:10')), 'sent at 8');
    [$friend] = mailsTo('friend@example.com');
    ok(str_contains($friend['html'], $code) && str_contains($friend['html'], 'Tillykke!') && str_contains($friend['html'], 'Hi Ole,'), 'with code, greeting and name');
    same(null, $W::giftPlan(63), 'done');
    same(0, ext()->runPlannedGifts(strtotime($on . ' 09:10')), 'once');

    ext()->planGift($service, 'other@example.com', '', '', $on);
    $service->status = 'suspended';
    same(0, ext()->runPlannedGifts(strtotime($on . ' 08:10')), 'a card that can\'t be sent any more: not sent');
    same(null, $W::giftPlan(63), 'and dropped');
    same([], mailsTo('other@example.com'), 'no mail');
    \App\Models\Service::$all = [];
    \App\Models\Property::$rows = [];
});
test('reminders: trial ending, unused link, renewal with an unpaid invoice; each once, by mail and Discord, only when switched on', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $on = ['remind_trial' => '1', 'remind_link' => '1', 'remind_renewal' => '1'] + discordSettings();
    $now = time();
    $trial = adminCustomer(true, ['trial_days' => '7']);
    $trial->product->server->settings = $on;
    $trial->user->properties()->updateOrCreate(['key' => 'discord_id'], ['name' => 'Discord ID', 'value' => '4242']);
    $trial->properties()->updateOrCreate(['key' => 'trial_ends_at'], ['name' => 'x', 'value' => date(DATE_ATOM, $now + 86400)]);
    $trial->unsetRelation('properties');
    $none = fn () => null;
    same([1 => ['trial']], ext($on)->sendReminders([$trial], $now, $none), 'trial ends tomorrow');
    same('Your trial ends soon', mailsTo('customer1@example.com')[0]['subject'] ?? null, 'mailed');
    ok(str_contains(end(state()['discord']['dms'])['content'] ?? '', 'Your trial ends soon'), 'and a Discord message');
    same([], ext($on)->sendReminders([$trial], $now + 3600, $none), 'once');

    $link = wizarrService(63, $on);
    ext()->createServer($link, settings(), []);
    same([], ext($on)->sendReminders([$link], $now, $none), 'a new link: not yet');
    same([63 => ['link']], ext($on)->sendReminders([$link], $now + 2 * 86400 + 60, $none), 'unused after two days');
    ok(str_contains(mailsTo('customer63@example.com')[0]['html'] ?? '', grantProp($link, 'wizarr_invite_url')), 'with the link');

    $paid = adminCustomer();
    $paid->product->server->settings = $on;
    $paid->expires_at = date('Y-m-d H:i:s', $now + 2 * 86400);
    same([], ext($on)->sendReminders([$paid], $now, $none), 'nothing unpaid: no reminder');
    same([1 => ['renewal']], ext($on)->sendReminders([$paid], $now, fn () => (object) ['id' => 9]), 'renews in two days, invoice unpaid');
    $paid->subscription_id = 'sub_123';
    $paid->properties()->where('key', 'reminded_renewal')->delete();
    $paid->unsetRelation('properties');
    same([], ext($on)->sendReminders([$paid], $now, fn () => (object) ['id' => 9]), 'paid automatically: no reminder');

    $off = adminCustomer(true, ['trial_days' => '7']);
    $off->properties()->updateOrCreate(['key' => 'trial_ends_at'], ['name' => 'x', 'value' => date(DATE_ATOM, $now + 86400)]);
    $off->unsetRelation('properties');
    same([], ext()->sendReminders([$off], $now, $none), 'switched off: nothing');
});
test('queue watch: a job sent and not run for 15 minutes means Paymenter\'s queue stands still', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    $w = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same(null, $w::queueStuckSince(), 'nothing sent yet');
    \Illuminate\Support\Facades\Cache::put('paywarr:queue:sent', time() - 1200, 3600);
    same(time() - 1200, $w::queueStuckSince(), 'sent 20 minutes ago, never ran');
    \Illuminate\Support\Facades\Cache::put('paywarr:queue:ran', time() - 1100, 3600);
    same(null, $w::queueStuckSince(), 'it ran');
    \Illuminate\Support\Facades\Cache::put('paywarr:queue:sent', time() - 300, 3600);
    same(null, $w::queueStuckSince(), 'sent 5 minutes ago: give it time');
    \Illuminate\Support\Facades\Cache::put('paywarr:queue:sent', time() - 1200, 3600);
    \Illuminate\Support\Facades\Cache::put('paywarr:queue:ran', 0, 3600);
    ok(str_contains(implode(' ', array_column(ext()->adminHealth([], [], [], []), 'what')), 'queue stands still'), 'Checks says so');
});
test('Checks: says so when customers need not confirm their email address', function () {
    $check = fn (bool $verify) => array_values(array_filter((new class ($verify) extends \Paymenter\Extensions\Servers\Wizarr\Wizarr {
        public function __construct(private bool $verify) { parent::__construct([]); }
        protected function mailMustBeVerified(): bool { return $this->verify; }
    })->adminHealth([], [], [], []), fn ($r) => str_contains($r['what'], 'confirm their email')));
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('shop_invites', ['b|1' => ['email' => 'a@example.com']]);
    same('warning', $check(false)[0]['level'] ?? null, 'a warning, not forced on');
    ok(str_contains($check(false)[0]['detail'] ?? '', '1 invitation(s) wait'), 'with the shop invitations that need it');
    same([], $check(true), 'nothing when it is on');
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('shop_invites', []);
});

/* ---------- loyalty: pause, come back, invite a friend ---------- */
test('pause: the customer pauses themselves, within the limits, and resumes', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $now = time();
    $service = adminCustomer();
    $service->expires_at = date('Y-m-d H:i:s', $now + 10 * 86400);
    $on = ['pause_per_year' => '1', 'pause_max_days' => '30'];
    same(false, in_array('button:Pause subscription', labels(ext()->getActions($service, $service->product->settings, $service->propertyArray())), true), 'off: no button');
    ok(in_array('button:Pause subscription', labels(ext($on)->getActions($service, $service->product->settings, $service->propertyArray())), true), 'on: a button');
    tellsCustomer(fn () => ext($on)->customerPause($service, 45, $now), '1 to 30 days', 'too long');
    $until = ext($on)->customerPause($service, 14, $now);
    same([$now + 14 * 86400, 'suspended'], [$until, $service->status], 'paused 14 days');
    same(date('Y-m-d H:i:s', $now + 24 * 86400), $service->expires_at, 'renewal moved 14 days');
    same('Your subscription is paused', mailsTo('customer1@example.com')[0]['subject'] ?? null, 'told, with a link to resume');
    ext($on)->customerResume($service, $now + 86400);
    same(['active', date('Y-m-d H:i:s', $now + 86400 + 10 * 86400)], [$service->status, $service->expires_at], 'resumed early: the paid time left');
    tellsCustomer(fn () => ext($on)->customerPause($service, 7, $now + 2 * 86400), 'used your pauses', 'once a year');
    same(null, ext($on)->pauseRefusal($service, $service->product->settings, $now + 366 * 86400), 'again next year');
    $trial = adminCustomer(true, ['trial_days' => '7']);
    ok(ext($on)->pauseRefusal($trial, $trial->product->settings, $now) !== null, 'not a trial');
});
test('come back: a code some days after cancelling, once a year, not while another subscription runs', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $now = time();
    $gone = wizarrService(70);
    $gone->status = 'cancelled';
    $gone->updated_at = new DateTimeImmutable('@' . ($now - 15 * 86400));
    $still = wizarrService(71);
    $still->status = 'cancelled';
    $still->updated_at = new DateTimeImmutable('@' . ($now - 15 * 86400));
    $other = service(72, 'customer71@example.com');
    $other->user = $still->user;
    $other->user_id = $still->user_id = $still->user->id = 71;
    $gone->user->id = $gone->user_id = 70;
    $other->product = $still->product;
    $other->status = 'active';
    $on = ['winback_days' => '14', 'winback_percent' => '50', 'winback_valid_days' => '30'];
    $gone->user->properties()->updateOrCreate(['key' => 'paywarr_mail_list'], ['name' => 'List', 'value' => '1']);
    $made = [];
    $make = function (array $coupon) use (&$made) { $made[] = $coupon; return 900 + count($made); };
    same([], ext()->sendWinbacks([$gone], $now, $make), 'off');
    same([70], ext($on)->sendWinbacks([$gone, $still, $other], $now, $make), 'only who has nothing running');
    same(['percentage', 50, 1, 1], [$made[0]['type'], $made[0]['value'], $made[0]['recurring'], $made[0]['max_uses']], '50% off the first period, once');
    ok(str_contains(mailsTo('customer70@example.com')[0]['html'] ?? '', $made[0]['code']), 'the code mailed');
    same([], ext($on)->sendWinbacks([$gone], $now + 86400, $make), 'not twice');
    $fresh = wizarrService(73);
    $fresh->status = 'cancelled';
    $fresh->user->id = $fresh->user_id = 73;
    $fresh->updated_at = new DateTimeImmutable('@' . ($now - 3 * 86400));
    same([], ext($on)->sendWinbacks([$fresh], $now, $make), 'too soon');
});
test('invite a friend: a code per customer, not for oneself, and free months once the friend has paid', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $now = time();
    $on = ['referral_percent' => '50', 'referral_reward_months' => '1'];
    $mette = adminCustomer();
    $mette->user->first_name = 'Mette';
    $mette->expires_at = date('Y-m-d H:i:s', $now + 5 * 86400);
    $made = [];
    $code = ext($on)->referralCode($mette->user, function (array $coupon) use (&$made) { $made[] = $coupon; return 77; });
    ok(preg_match('/^METTE-[A-Z0-9]{4}$/', $code) === 1, 'a code with their name: ' . $code);
    same(['percentage', 50, null, 1], [$made[0]['type'], $made[0]['value'], $made[0]['max_uses'], $made[0]['max_uses_per_user']], 'half off, once per friend, any number of friends');
    same($code, ext($on)->referralCode($mette->user, fn () => throw new RuntimeException('twice')), 'the same code again');
    \App\Models\Property::$rows = [['key' => 'paywarr_referral_coupon', 'value' => '77', 'model_type' => \App\Models\User::class, 'model_id' => $mette->user->id]];

    $friend = wizarrService(80);
    $friend->user->id = $friend->user_id = 80;
    $friend->coupon_id = 77;
    \App\Models\Service::$all = [$mette, $friend];
    $invoice = (object) ['id' => 5, 'items' => [(object) ['reference_type' => \App\Models\Service::class, 'reference_id' => 80]]];
    same([$mette->user->id], ext($on)->rewardReferrals($invoice), 'Mette rewarded');
    same(date('Y-m-d H:i:s', strtotime('+1 months', $now + 5 * 86400)), $mette->expires_at, 'a month added');
    same([], ext($on)->rewardReferrals($invoice), 'once per friend');
    ok(str_contains(mailsTo('customer1@example.com')[0]['subject'] ?? '', 'A friend joined'), 'Mette told');

    $self = wizarrService(81);
    $self->user_id = $mette->user->id;
    $self->coupon_id = 77;
    tellsCustomer(fn () => ext($on)->guardReferral($self), 'your own code', 'not one\'s own code');
    ext($on)->sendReferral($mette->user, 'ven@example.com', 'Ole');
    ok(str_contains(mailsTo('ven@example.com')[0]['html'] ?? '', $code), 'the friend gets the code');
    \App\Models\Service::$all = [];
    \App\Models\Property::$rows = [];
});

/* ---------- help, checklist, switching, unpaid orders, uptime, satisfaction, CSV ---------- */
test('help: Paywarr\'s guides and questions until edited; the edit wins', function () {
    \App\Models\Property::$rows = [];
    $help = \Paymenter\Extensions\Servers\Wizarr\Wizarr::helpContent();
    ok(count($help['guides']) >= 5 && count($help['faq']) >= 5, 'built-in guides and questions');
    ok((bool) array_filter($help['guides'], fn ($g) => in_array('plex', $g['types'], true)), 'a guide for Plex');
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('help', ['intro' => 'Hej', 'guides' => [['title' => 'Mit TV', 'types' => ['jellyfin'], 'text' => 'Trin 1']], 'faq' => []]);
    same(['Mit TV', [], 'Hej'], [\Paymenter\Extensions\Servers\Wizarr\Wizarr::helpContent()['guides'][0]['title'], \Paymenter\Extensions\Servers\Wizarr\Wizarr::helpContent()['faq'], \Paymenter\Extensions\Servers\Wizarr\Wizarr::helpContent()['intro']], 'your own texts');
    \App\Models\Property::$rows = [];
});
test('help: a guide page per media server, and QR codes that are only a link to it', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $guides = [['title' => 'TV', 'types' => ['jellyfin']], ['title' => 'Plex app', 'types' => ['plex']], ['title' => 'Everyone', 'types' => []]];
    same(['TV', 'Everyone'], array_column($W::guidesFor($guides, 'jellyfin'), 'title'), 'Jellyfin: its own guides and those for everyone');
    same(['TV', 'Plex app', 'Everyone'], array_column($W::guidesFor($guides, 'all'), 'title'), 'all: every guide');
    $html = ext()->newDeviceHtml(['plex', 'jellyfin', 'nope']);
    ok(str_contains($html, '/paywarr/guide/jellyfin') && str_contains($html, '/paywarr/guide/plex') && !str_contains($html, 'nope'), 'a code per known server type');
    ok(strpos($html, 'guide/jellyfin') < strpos($html, 'guide/plex'), 'in a fixed order');
    ok(str_contains(ext()->newDeviceHtml([]), '/paywarr/guide/all'), 'no type known: all guides');
    ok(!preg_match('/password=|token=|invite|@/i', $html), 'nothing about the customer in the codes');
    $svg = $W::qrSvg('https://shop.example/paywarr/guide/plex');
    ok($svg === '' || (str_starts_with($svg, '<svg') && !str_contains($svg, '<?xml')), 'inline SVG, or nothing without the QR library');
});
test('what\'s new: published news newest first; what came since the last visit is new', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    \App\Models\Property::$rows = [];
    $now = time();
    $a = $W::saveNews(['title' => 'Old', 'published' => $now - 10 * 86400]);
    $b = $W::saveNews(['title' => ' New <b>guide</b> ', 'text' => "One\n\nTwo <i>", 'link' => '/paywarr/help', 'published' => $now - 3600]);
    $W::saveNews(['title' => 'Later', 'published' => $now + 86400]);
    $W::saveNews(['title' => '   ', 'published' => $now]);
    same(['Later', 'New <b>guide</b>', 'Old'], array_column($W::whatsNew(), 'title'), 'newest first; no empty titles');
    $published = $W::publishedNews($W::whatsNew(), $now);
    same(['New <b>guide</b>', 'Old'], array_column($published, 'title'), 'news published later waits');
    same(1, $W::unseenNews($published, $now - 86400), 'one since yesterday');
    same(0, $W::unseenNews($published, $now), 'none after looking');
    $html = $W::whatsNewHtml($published, $now - 86400);
    ok(str_contains($html, 'New &lt;b&gt;guide&lt;/b&gt;') && !str_contains($html, '<b>') && !str_contains($html, '<i>'), 'everything escaped');
    same(1, substr_count($html, 'pw-news-new'), 'only the newer one is marked new');
    ok(str_contains($html, 'href="/paywarr/help"') && !str_contains($html, 'target="_blank"'), 'a page in the shop opens in place');
    $W::saveNews(['title' => 'Edited', 'published' => $now - 7200], $b['id']);
    same(['Edited', 'Old'], array_column($W::publishedNews($W::whatsNew(), $now), 'title'), 'an edit replaces the item');
    $W::deleteNews($a['id']);
    same(['Later', 'Edited'], array_column($W::whatsNew(), 'title'), 'deleted');
    ok(str_contains($W::whatsNewHtml([], $now), 'Nothing yet'), 'no news: says so');
    \App\Models\Property::$rows = [];
});
test('what\'s new: the customer\'s count follows new news at once, and is gone after looking', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    \App\Models\Property::$rows = [];
    $user = new \App\Models\User('news@example.com');
    $user->id = 41;
    $user->created_at = date('Y-m-d H:i:s', time() - 86400);
    same(0, ext()->unseenNewsFor($user), 'nothing yet');
    $W::saveNews(['title' => 'A new server', 'published' => time() - 60]);
    same(1, ext()->unseenNewsFor($user), 'new news counts at once, not after the kept count runs out');
    $user->properties()->updateOrCreate(['key' => $W::WHATS_NEW_SEEN], ['name' => 'seen', 'value' => (string) time()]);
    \Illuminate\Support\Facades\Cache::forget('wizarr:news-unseen:41:' . \Illuminate\Support\Facades\Cache::get('wizarr:news-version', '0')); // as the page does
    same(0, ext()->unseenNewsFor($user), 'after looking');
    \App\Models\Property::$rows = [];
});
test('what\'s new: only http(s) links or paths in the shop', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    foreach (['/paywarr/help' => '/paywarr/help', 'https://example.com/a?b=1' => 'https://example.com/a?b=1', ' http://x.dk ' => 'http://x.dk',
        'javascript:alert(1)' => '', '//evil.example' => '', 'data:text/html,x' => '', 'https://a b' => '', '/a"b' => '', 'ftp://x' => '', '' => ''] as $in => $out) {
        same($out, $W::newsLink($in), "link $in");
    }
    $item = $W::saveNews(['title' => 'X', 'link' => 'javascript:alert(1)', 'published' => '2026-01-02 10:00']);
    same(['', strtotime('2026-01-02 10:00')], [$item['link'], $item['published']], 'a bad link is dropped; the date from the form');
    \App\Models\Property::$rows = [];
});
test('switching: between the product\'s servers once a month, the old user kept until the new one exists', function () {
    $now = time();
    $service = chosen('');
    $product = settings(['server_ids' => ['1', '4']]);
    $service->product->settings = $product;
    $service->properties()->updateOrCreate(['key' => 'wizarr_servers'], ['name' => 'x', 'value' => '1']);
    ext()->createServer($service, $product, props($service));
    same(['1'], ext()->grantKeys($service->propertyArray()), 'on Jellyfin only');
    ok(ext()->canSwitch($service, $product, props($service)), 'the button shows (without asking Wizarr)');
    same(['server:1', 'server:4'], array_keys(ext()->switchChoices($service)), 'Jellyfin and Emby to choose from');
    tellsCustomer(fn () => ext()->switchServer($service, 'server:1', $now), 'another media server', 'not the one it has');
    ext()->switchServer($service, 'server:4', $now);
    same(['1', '4'], ext()->grantKeys($service->propertyArray()), 'both while moving: the old user stays');
    tellsCustomer(fn () => ext()->switchServer($service, 'server:1', $now + 60), 'moving already', 'one move at a time');
    same([], ext()->finishSwitches([$service], $now + 86400), 'the new user isn\'t made yet');
    same([1], ext()->finishSwitches([$service], $now + 8 * 86400), 'a week later the move ends anyway');
    same(['4'], ext()->grantKeys($service->propertyArray()), 'only Emby now');
    ok(ext()->switchRefusal($service, $now + 9 * 86400) !== null, 'once a month');
});
test('unpaid order: reminded after the hours set, once (or twice); old orders left alone', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $now = time();
    $order = wizarrService(120); $order->status = 'pending'; $order->created_at = date('Y-m-d H:i:s', $now - 25 * 3600);
    $invoice = fn () => (object) ['id' => 7];
    same([], ext()->sendCartReminders([$order], $now, $invoice), 'off');
    same([120], ext(['cart_reminder_hours' => '24'])->sendCartReminders([$order], $now, $invoice), 'after 24 hours');
    same('Forgot something?', mailsTo('customer120@example.com')[0]['subject'] ?? null, 'mailed');
    same([], ext(['cart_reminder_hours' => '24'])->sendCartReminders([$order], $now + 3600, $invoice), 'once');
    same([120], ext(['cart_reminder_hours' => '24', 'cart_reminder_again_hours' => '72'])->sendCartReminders([$order], $now + 48 * 3600, $invoice), 'again at 72 hours');
    $old = wizarrService(121); $old->status = 'pending'; $old->created_at = date('Y-m-d H:i:s', $now - 9 * 86400);
    same([], ext(['cart_reminder_hours' => '24'])->sendCartReminders([$old], $now, $invoice), 'older than a week: left alone');
});
test('uptime: checks per server per day, as percent, and day bars', function () {
    \App\Models\Property::$rows = [];
    $now = strtotime('today 12:00');
    $up = [['server_name' => 'Plex', 'server_type' => 'plex', 'status' => 'up', 'historical' => false]];
    $down = [['server_name' => 'Plex', 'server_type' => 'plex', 'status' => 'down', 'historical' => false]];
    for ($i = 0; $i < 9; $i++) { ext()->monitorStatus($now + $i * 60, $up, []); }
    ext()->monitorStatus($now + 600, $down, []);
    $u = \Paymenter\Extensions\Servers\Wizarr\Wizarr::uptime(30, $now + 700)['tracearr:Plex'];
    same([90.0, 90.0], [$u['percent'], end($u['days'])], '9 of 10 checks up');
    same(30, count($u['days']), '30 days');
    ok(str_contains(\Paymenter\Extensions\Servers\Wizarr\Wizarr::uptimeBars($u['days']), '#ef4444'), 'a red day (below 95%)');
    \App\Models\Property::$rows = [];
});
test('satisfaction: asked after a month and every half year; NPS counted; why they cancelled', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    \App\Models\Property::$rows = [];
    $now = time();
    $paying = wizarrService(130); $paying->user->id = $paying->user_id = 130; $paying->price = 9.0; $paying->created_at = date('Y-m-d H:i:s', $now - 40 * 86400);
    $fresh = wizarrService(131); $fresh->user->id = $fresh->user_id = 131; $fresh->price = 9.0; $fresh->created_at = date('Y-m-d H:i:s', $now - 5 * 86400);
    $gone = wizarrService(132); $gone->user->id = $gone->user_id = 132;
    $cancellation = (object) ['id' => 55, 'service' => $gone];
    same(['nps' => [], 'why' => []], ext()->sendSurveys([$paying], [$cancellation], $now), 'off');
    same(['nps' => [130], 'why' => [55]], ext(['survey' => '1'])->sendSurveys([$paying, $fresh], [$cancellation], $now), 'a month in; and the cancellation');
    ok(str_contains(mailsTo('customer130@example.com')[0]['html'] ?? '', 'paywarr/nps/130/10'), 'one-click scores in the mail');
    ok(str_contains(mailsTo('customer132@example.com')[0]['html'] ?? '', 'paywarr/why/55/price'), 'one-click reasons');
    same(['nps' => [], 'why' => []], ext(['survey' => '1'])->sendSurveys([$paying], [$cancellation], $now + 86400), 'not again');
    same(['nps' => [130], 'why' => []], ext(['survey' => '1'])->sendSurveys([$paying], [], $now + 183 * 86400), 'half a year later');
    $answers = [['score' => 10, 'at' => $now], ['score' => 9, 'at' => $now], ['score' => 7, 'at' => $now], ['score' => 3, 'at' => $now], ['score' => 0, 'at' => $now - 400 * 86400]];
    same(['score' => 25, 'promoters' => 2, 'passives' => 1, 'detractors' => 1, 'count' => 4], \Paymenter\Extensions\Servers\Wizarr\Wizarr::npsScore($answers, $now - 365 * 86400), 'NPS: 50% - 25%');
    \App\Models\Property::$rows = [];
});
test('CSV: a header and rows Excel opens (UTF-8, semicolons, quotes)', function () {
    require_once dirname(__DIR__) . '/../extensions/Servers/Paywarr/Admin/Csv.php';
    $text = \Paymenter\Extensions\Servers\Wizarr\Admin\Csv::text(['Name', 'Note'], [['Ølgod', 'a; b'], ['x', ['y', 'z']]]);
    same("\xEF\xBB\xBFName;Note\nØlgod;\"a; b\"\nx;\"y, z\"\n", $text, 'as Excel reads it');
});
test('dashboard: what needs doing, most urgent first, only the customer\'s own', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = strtotime('2026-12-05 12:00:00');
    $prop = fn (string $k, string $v) => (object) ['key' => $k, 'value' => $v];
    $svc = fn (int $id, string $status, string $created, array $props = []) => (object) ['id' => $id, 'status' => $status, 'created_at' => $created,
        'product' => (object) ['name' => 'Plan ' . $id], 'properties' => $props];
    $invoices = [['number' => '7', 'total' => '69,00 kr', 'due_at' => $now - 3 * 86400, 'url' => '/invoices/7'],
        ['number' => '8', 'total' => '69,00 kr', 'due_at' => $now + 2 * 86400, 'url' => '/invoices/8']];
    $services = [
        $svc(1, 'active', '2024-12-05 09:00:00'),
        $svc(2, 'suspended', '2026-06-01 09:00:00'),
        $svc(3, 'active', '2026-12-01 09:00:00', [$prop('trial_ends_at', date(DATE_ATOM, $now + 36 * 3600))]),
        $svc(4, 'active', '2026-12-01 09:00:00', [$prop('trial_ends_at', date(DATE_ATOM, $now + 10 * 86400))]),
        $svc(5, 'active', '2026-12-01 09:00:00', [$prop('trial_ends_at', date(DATE_ATOM, $now + 86400)), $prop('trial_converted_to', '9')]),
    ];
    $actions = $W::dashboardActions(null, $services, $invoices, $now);
    same(['danger', 'warning', 'warning', 'warning', 'party'], array_column($actions, 3), 'overdue invoice, waiting invoice, paused, trial ending, anniversary');
    ok(str_contains($actions[0][1], 'overdue') && $actions[0][2][1] === '/invoices/7', 'the overdue invoice with its own link');
    ok(str_contains($actions[3][1], 'Plan 3') && str_contains($actions[3][1], '2 days'), 'only the trial that ends within 3 days: ' . $actions[3][1]);
    ok(str_contains($actions[4][1], '2 years'), 'two years since the first subscription, today');
    same([], $W::dashboardActions(null, [$svc(1, 'active', '2026-01-01 09:00:00')], [], $now), 'nothing to do: no banner');
});
test('dashboard: requests left in words; the old My page leads to the dashboard; shown once per page', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same(['Unlimited requests'], $W::requestsLeftTexts(['unlimited' => true]), 'unlimited');
    same(['Movie requests left: 2', 'Show requests left: 1'], $W::requestsLeftTexts(['parts' => [['label' => 'movies', 'remaining' => 2], ['label' => 'tv', 'remaining' => 1]]]), 'per part');
    same([], $W::requestsLeftTexts(null), 'no quota');
    $code = file_get_contents(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Concerns/Dashboard.php');
    ok(str_contains($code, "self::\$dashboardShown || !Auth::check()"), 'shown once, and only signed in');
    ok(str_contains($code, "'Cache-Control' => 'private, no-store'"), 'the fetched part is never kept by a browser or proxy');
    $routes = file_get_contents(dirname(__DIR__) . '/../extensions/Servers/Paywarr/routes.php');
    ok(preg_match('~dashboard/more.*\n.*\[\'web\', \'auth\', \'throttle:30,1,paywarr-dashboard-more\'\]~', $routes) === 1, 'the fetched part needs a signed-in customer');
    foreach (['navigation/index', 'navigation/footer'] as $view) {
        ok(str_contains(file_get_contents(dirname(__DIR__) . '/../themes/paywarr/views/components/' . $view . '.blade.php'), "auth()->check() ? route('dashboard') : route('home')"), $view . ': the logo leads to the dashboard when signed in');
    }
    $dashboard = file_get_contents(dirname(__DIR__) . '/../themes/paywarr/views/dashboard.blade.php');
    ok(strpos($dashboard, "hook('pages.dashboard.paywarr')") < strpos($dashboard, 'livewire:invoices.widget'), 'Paywarr first, the account at the bottom');
});
test('dashboard: staff get "Open admin" at the top, customers never', function () {
    $ext = (new ReflectionClass(\Paymenter\Extensions\Servers\Wizarr\Wizarr::class))->newInstanceWithoutConstructor();
    $bar = fn ($user) => (new ReflectionMethod($ext, 'dashboardStaffBar'))->invoke($ext, $user);
    same('', $bar((object) ['id' => 1, 'role_id' => null]), 'a customer: nothing');
    same('', $bar((object) ['id' => 1]), 'no role at all: nothing');
    $html = $bar((object) ['id' => 2, 'role_id' => 1]);
    ok(str_contains($html, 'Open admin') && str_contains($html, '/admin'), 'staff: a button into admin');
});
test('front page: each subscription\'s servers, screens, trial, requests and the most popular', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same('silo', $W::serverType(['backend' => 'silo']), 'Silo');
    same('plex', $W::serverType(['backend' => 'own', 'media_type' => 'plex']), 'Plex directly');
    same('jellyfin', $W::serverType(['backend' => 'own']), 'Jellyfin when no type is chosen');
    same('', $W::serverType([]), 'not set up');
    same(['silo', 'plex', 'emby'], [$W::serverType(['connection_type' => 'silo']), $W::serverType(['connection_type' => 'plex']), $W::serverType(['connection_type' => 'emby', 'backend' => 'own'])], 'servers saved with "Connection type"');
    $set = fn (array $values) => $values; // the test shim reads settings as an array
    $products = [
        (object) ['id' => 1, 'server_id' => 10, 'settings' => $set(['max_streams' => '2', 'trial_days' => '7', 'seerr_included' => '1', 'additional_server_ids' => '11'])],
        (object) ['id' => 2, 'server_id' => 11, 'settings' => $set(['extra_users_max' => '3'])],
        (object) ['id' => 3, 'server_id' => 10, 'settings' => $set(['extra_requests' => '5'])],
        (object) ['id' => 4, 'server_id' => 10, 'settings' => $set(['gift_months' => '3'])],
    ];
    $rows = $W::storefrontRows($products, [10 => 'plex', 11 => 'silo'], [1 => 4, 2 => 9, 3 => 50]);
    same([1, 2], array_keys($rows), 'top-ups and gift cards are not on the front page');
    same(['types' => ['plex', 'silo'], 'streams' => 2, 'trial_days' => 7, 'requests' => true, 'extra_users' => 0, 'popular' => false], $rows[1], 'everything a product includes');
    same([true, 3], [$rows[2]['popular'], $rows[2]['extra_users']], 'the most customers, among the subscriptions');
    same(false, $W::storefrontRows([$products[0]], [10 => 'plex'], [1 => 4])[1]['popular'], 'no "most popular" without a choice');
    // Additional servers as Paymenter saves them: a list from the multi-select, or JSON (2.21.0 showed a 500 on the front page).
    foreach ([['11'], [11], '["11"]', '11, 12'] as $saved) {
        $row = $W::storefrontRows([(object) ['id' => 5, 'server_id' => 10, 'settings' => $set(['additional_server_ids' => $saved])]], [10 => 'plex', 11 => 'silo', 12 => 'emby'], []);
        same(is_string($saved) && str_contains($saved, '12') ? ['plex', 'silo', 'emby'] : ['plex', 'silo'], $row[5]['types'], 'additional servers saved as ' . json_encode($saved));
    }
    $home = file_get_contents(dirname(__DIR__) . '/../themes/paywarr/views/home.blade.php');
    ok(str_contains($home, "->where('hidden', false)"), 'hidden products stay hidden');
    ok(str_contains($home, "prefers-reduced-motion: reduce"), 'nothing moves for visitors who asked for less motion');
    ok(!str_contains($home, '<details') && !preg_match('/->collaps/', $home), 'the questions are all open');
});
