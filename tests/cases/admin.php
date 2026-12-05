<?php

/**
 * Admin and the image: boot, Paywarr → Customers, messages, alerts, page errors, Docker checks.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;


/* ---------- boot: what Paymenter registers on every request ---------- */
test('a shared invitation can be used until its expiry or claim limit', function () {
    $invite = ['expires' => 100, 'limit' => 2, 'used' => 1, 'revoked' => false];
    same('active', Wizarr::publicInviteState($invite, 99), 'one use remains');
    same('expired', Wizarr::publicInviteState($invite, 100), 'expiry is inclusive');
    same('full', Wizarr::publicInviteState(array_replace($invite, ['used' => 2]), 99), 'usage limit is reached');
    same('revoked', Wizarr::publicInviteState(array_replace($invite, ['revoked' => true]), 100), 'revocation takes effect');
    same('active', Wizarr::publicInviteState(array_replace($invite, ['limit' => null, 'used' => 10001]), 99), 'unlimited links remain usable');
});
test('boot registers the Discord pages, the checkout guard and the hourly retry', function () {
    $app = freshBoot(scheduleAlreadyResolved: false);
    ext(discordSettings())->boot();

    $registered = \Illuminate\Support\Facades\Route::$routes;
    $canonical = array_values(array_filter($registered, fn ($route) => !str_starts_with($route->name, 'legacy.')));
    $routes = array_map(fn ($r) => $r->method . ' ' . $r->uri . ' ' . $r->name, $canonical);
    $expected = [
        'GET paywarr/invitations/{code} extensions.wizarr.public-invite',
        'POST paywarr/invitations/{code} extensions.wizarr.public-invite.submit',
        'GET paywarr/dashboard/more extensions.wizarr.dashboard.more',
        'GET paywarr/discord extensions.wizarr.discord',
        'GET paywarr/discord/connect extensions.wizarr.discord.connect',
        'POST paywarr/discord/disconnect extensions.wizarr.discord.disconnect',
        'GET paywarr/discord/login extensions.wizarr.discord.login',
        'GET paywarr/discord/callback extensions.wizarr.discord.callback',
        'GET paywarr/status extensions.wizarr.status',
        'GET paywarr/report extensions.wizarr.report',
        'POST paywarr/report extensions.wizarr.report.submit',
        'GET paywarr/report/poster/{service} extensions.wizarr.report.poster',
        'GET paywarr/requests extensions.wizarr.requests',
        'POST paywarr/requests extensions.wizarr.requests.submit',
        'GET paywarr/requests/direct extensions.wizarr.requests.direct',
        'POST paywarr/requests/direct extensions.wizarr.requests.direct.submit',
        'GET paywarr/gift/{service} extensions.wizarr.gift', 'POST paywarr/gift/{service} extensions.wizarr.gift',
        'GET paywarr/pause/{service} extensions.wizarr.pause', 'POST paywarr/pause/{service} extensions.wizarr.pause',
        'GET paywarr/invite extensions.wizarr.invite', 'POST paywarr/invite extensions.wizarr.invite',
        'POST paywarr/discord/interactions extensions.wizarr.discord.interactions', 'GET paywarr/news/off/{user} extensions.wizarr.news.off', 'GET|POST paywarr/account/{code} extensions.wizarr.account',
        'GET status extensions.wizarr.status-page',
        'GET paywarr/help extensions.wizarr.help', 'GET paywarr/guide/{type} extensions.wizarr.guide', 'GET paywarr/whats-new extensions.wizarr.whats-new', 'POST paywarr/checklist/close extensions.wizarr.checklist.close',
        'GET paywarr/switch/{service} extensions.wizarr.switch', 'POST paywarr/switch/{service} extensions.wizarr.switch',
        'GET paywarr/nps/{user}/{score} extensions.wizarr.nps', 'POST paywarr/nps/{user}/{score} extensions.wizarr.nps', 'GET paywarr/why/{cancellation}/{reason} extensions.wizarr.why',
        'GET paywarr/movie-night extensions.wizarr.party', 'POST paywarr/movie-night extensions.wizarr.party', 'GET paywarr/challenge extensions.wizarr.challenge',
        'GET paywarr/friend-pass extensions.wizarr.pass', 'POST paywarr/friend-pass extensions.wizarr.pass', 'GET paywarr/me extensions.wizarr.hub', 'GET paywarr/poster/{key} extensions.wizarr.poster', 'GET catalog extensions.wizarr.catalog', 'POST paywarr/mail-list extensions.wizarr.mail-list', 'GET paywarr/join/{code} extensions.wizarr.join', 'GET paywarr/mail/off/{user}/{kind} extensions.wizarr.mail.off', 'POST paywarr/mail/off/{user}/{kind} extensions.wizarr.mail.off.web', 'POST paywarr/mail/off-now/{user}/{kind} extensions.wizarr.mail.off.now', 'POST paywarr/waitlist extensions.wizarr.waitlist', 'GET|POST paywarr/devices extensions.wizarr.devices', 'GET coming-soon extensions.wizarr.coming', 'GET|POST paywarr/yearly extensions.wizarr.yearly', 'GET paywarr/app.webmanifest extensions.wizarr.manifest', 'GET paywarr/app-icon/{size} extensions.wizarr.app-icon', 'GET paywarr-sw.js extensions.wizarr.sw',
    ];
    sort($expected);
    sort($routes);
    same($expected, $routes, 'canonical routes');
    $legacy = array_values(array_filter($registered, fn ($route) => str_starts_with($route->name, 'legacy.')));
    $aliases = array_values(array_filter($canonical, fn ($route) => str_starts_with($route->uri, 'paywarr/') && !str_starts_with($route->uri, 'paywarr/invitations/')));
    same(
        array_map(fn ($r) => [$r->method, 'wizarr/' . substr($r->uri, strlen('paywarr/')), 'legacy.' . $r->name, $r->middleware, $r->wheres], $aliases),
        array_map(fn ($r) => [$r->method, $r->uri, $r->name, $r->middleware, $r->wheres], $legacy),
        'old links keep their methods, restrictions and middleware',
    );
    $byName = array_column(array_map(fn ($r) => ['n' => $r->name, 'm' => $r->middleware], \Illuminate\Support\Facades\Route::$routes), 'm', 'n');
    same(['web', 'auth', \App\Http\Middleware\MustVerfiyEmail::class, 'throttle:45,1,paywarr-public-invite'], $byName['extensions.wizarr.public-invite'], 'only signed-in users can open shared links');
    same(['web', 'auth', \App\Http\Middleware\MustVerfiyEmail::class, 'throttle:12,1,paywarr-public-invite-submit'], $byName['extensions.wizarr.public-invite.submit'], 'only signed-in users can claim shared links');
    same(['web', 'guest'], $byName['extensions.wizarr.discord.login'], 'login only for guests');
    same(['web'], $byName['extensions.wizarr.discord.callback'], 'callback serves guests and logged-in customers');
    same(['web', 'auth', 'throttle:40,1,paywarr-status'], $byName['extensions.wizarr.status'], 'status check is throttled');
    same([['web', 'auth'], ['web', 'auth'], ['web', 'auth', 'throttle:120,1,paywarr-report-poster'], ['service' => '[0-9]+']],
        [$byName['extensions.wizarr.report'], $byName['extensions.wizarr.report.submit'], $byName['extensions.wizarr.report.poster'], \Illuminate\Support\Facades\Route::$routes[8]->wheres], 'reports: logged in; posters throttled, by number');
    same([['web', 'auth'], ['web', 'auth']], [$byName['extensions.wizarr.requests'], $byName['extensions.wizarr.requests.submit']], 'the Requests tab: logged in');
    same(['web', 'auth'], \Illuminate\Support\Facades\Route::$routes[0]->middleware, 'logged-in customers only');
    ok(isset(\Illuminate\Support\Facades\View::$namespaces['wizarr']), 'view namespace');

    $events = array_column(\Illuminate\Support\Facades\Event::$listeners, 0);
    ok(in_array(\App\Events\Service\Created::class, $events, true), 'checkout guard listens to Service Created');
    ok(in_array('navigation.account', $events, true), 'menu item');
    ok(in_array('footer', $events, true), 'access banner');
    ok(in_array('auth.login', $events, true), 'Discord button on the login page');
    ok(in_array('auth.register', $events, true), 'and on the sign-up page');
    ok(count(\App\Models\User::$deleting) > 0, 'listens for customers being deleted');
    ok(in_array(\App\Events\InvoiceTransaction\Updated::class, $events, true), 'listens for refunds');
    ok(in_array(\App\Events\InvoiceItem\Creating::class, $events, true) && in_array(\App\Events\ServiceUpgrade\Updated::class, $events, true), 'checks Requests at order and upgrade');

    // The scheduler is created later, when schedule:run starts.
    $schedule = $app->make(\Illuminate\Console\Scheduling\Schedule::class);
    same(2, count($schedule->events), 'two scheduled tasks: hourly, and the stream limits every minute');
    same('wizarr-retry-pending', $schedule->events[0]->description, 'named');
    same('0 * * * *', $schedule->events[0]->expression, 'hourly');
    same(true, $schedule->events[0]->withoutOverlapping, 'never two at once');
});
test('customer menu: the Watch dropdown disables SPA navigation for external media servers', function () {
    freshBoot(scheduleAlreadyResolved: false);
    ext()->boot();
    $user = service()->user;
    $cache = \Illuminate\Support\Facades\Cache::class;
    $cache::put('wizarr:has-subscription:' . $user->id, true);
    $cache::put('wizarr:nav-watch:' . $user->id, [
        ['label' => 'Open Silo', 'url' => 'https://silo.example.com'],
        ['label' => 'Open Plex', 'url' => 'https://app.plex.tv'],
    ]);

    \Illuminate\Support\Facades\Auth::$user = $user;
    try {
        foreach (\Illuminate\Support\Facades\Event::$listeners as [$event, $listener]) {
            if ($event === 'navigation') {
                $watch = $listener()[0];
                same('Watch', $watch['name'], 'multiple servers share a menu');
                same(false, $watch['spa'] ?? null, 'Paymenter reads SPA on the parent when rendering the watch links');
                same([false, false], array_column($watch['children'], 'spa'), 'each external server opens directly');
                return;
            }
        }
        throw new RuntimeException('Navigation listener was not registered');
    } finally {
        \Illuminate\Support\Facades\Auth::$user = null;
    }
});
test('boot also works when the scheduler already exists', function () {
    $app = freshBoot(scheduleAlreadyResolved: true);
    ext(discordSettings())->boot();
    same(2, count($app->make(\Illuminate\Console\Scheduling\Schedule::class)->events), 'registered right away: the hourly run and the stream limits');
});
test('the scheduled task runs the retry', function () {
    $app = freshBoot(scheduleAlreadyResolved: false);
    ext()->boot();
    $service = service();
    $service->status = 'active';
    $service->properties()->updateOrCreate(['key' => 'wizarr_pending'], ['name' => 'x', 'value' => 'suspend']);
    Service::$all = [$service];

    $event = $app->make(\Illuminate\Console\Scheduling\Schedule::class)->events[0];
    ($event->callback)();
    ok(!isset($service->propertyArray()['wizarr_pending']), 'stale marker on an active service dropped by the scheduled run');
    Service::$all = [];
});
test('boot: the shop gate is only switched on when asked for', function () {
    $app = freshBoot(scheduleAlreadyResolved: false);
    ext(discordSettings())->boot();
    same([], $app->make('router')->middlewareGroups, 'off by default');
    ok(!$app->bound('wizarr.shopLocked'), 'no theme flag');

    $app = freshBoot(scheduleAlreadyResolved: false);
    ext(discordSettings(['discord_gate_shop' => '1']))->boot();
    same(['web' => [\Paymenter\Extensions\Servers\Wizarr\ShopGate::class]], $app->make('router')->middlewareGroups, 'gate on the web group');
    ok($app->bound('wizarr.shopLocked'), 'theme can ask whether the shop is locked');
    same(['category.show', 'products.show', 'products.checkout', 'cart'], \Paymenter\Extensions\Servers\Wizarr\ShopGate::GATED_ROUTES, 'only the shop pages');

    $app = freshBoot(scheduleAlreadyResolved: false);
    ext(['discord_gate_shop' => '1'])->boot();
    same([], $app->make('router')->middlewareGroups, 'never without working Discord settings');
});
test('without Discord settings there is no Discord menu item', function () {
    freshBoot(scheduleAlreadyResolved: false);
    ext()->boot();
    ok(!in_array('navigation.account', array_column(\Illuminate\Support\Facades\Event::$listeners, 0), true), 'no menu item');
});

/* ---------- alerts ---------- */
test('alerts: all well -> nothing posted, but the heartbeat is opened', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    $sent = [];
    $posted = ext(['alert_webhook' => WEBHOOK, 'heartbeat_url' => 'https://kuma.example.com/api/push/x'])
        ->reportHealth(['failed' => 0, 'errors' => []], [subscribed(settings())], recorder($sent));
    same(null, $posted, 'nothing to say');
    same([['get', 'https://kuma.example.com/api/push/x', []]], $sent, 'only the heartbeat');
});
test('alerts: an invitation stuck for over 15 minutes points at the queue', function () {
    $problems = ext()->healthProblems([], [waitingService(51, 20 * 60), waitingService(52, 5 * 60), wizarrService(53, [], 'Pterodactyl')]);
    same(1, count($problems), 'one problem: ' . json_encode($problems));
    ok(str_contains($problems[0], '#51') && !str_contains($problems[0], '#52') && !str_contains($problems[0], '#53'), 'only the old one of ours');
    ok(str_contains($problems[0], 'queue worker'), 'says where to look');
});
test('alerts: failing suspensions and an unreachable Wizarr are reported', function () {
    $problems = ext()->healthProblems(['failed' => 1, 'errors' => [7 => 'Wizarr answered 503']], []);
    ok(str_contains($problems[0] ?? '', '#7') && str_contains($problems[0], 'still have access') && str_contains($problems[0], '503'), 'failing suspension: ' . json_encode($problems));
    $down = ext(['host' => 'http://127.0.0.1:1'])->healthProblems([], []);
    ok(count($down) === 1 && str_starts_with($down[0], 'The media server cannot be reached'), 'Wizarr down: ' . json_encode($down));
    $many = ext()->healthProblems(['errors' => array_fill_keys(range(1, 8), 'x')], []);
    ok(str_contains($many[0], '#1, #2, #3, #4, #5 and 3 more'), 'long lists are cut: ' . $many[0]);
});
test('alerts: posted once, again only when it changes or a day later, and "all good" once', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    $sent = [];
    $w = ext(['alert_webhook' => WEBHOOK]);
    $stuck = [waitingService(54, 3600)];
    $t = time();

    ok($w->reportHealth([], $stuck, recorder($sent), $t) !== null, 'first time: posted');
    same(null, $w->reportHealth([], $stuck, recorder($sent), $t + 3600), 'an hour later: quiet');
    ok($w->reportHealth(['errors' => [9 => 'x']], $stuck, recorder($sent), $t + 7200) !== null, 'a new problem: posted');
    ok($w->reportHealth(['errors' => [9 => 'x']], $stuck, recorder($sent), $t + 7200 + 86400) !== null, 'a day later: reminded');
    same('**Paywarr: all good again.** The problems reported earlier are gone.', $w->reportHealth([], [], recorder($sent), $t + 90000 + 7200), 'recovered');
    same(null, $w->reportHealth([], [], recorder($sent), $t + 90000 + 10800), 'and then quiet');
    same(4, count($sent), 'four messages in all');
    same(['parse' => []], $sent[0][2]['allowed_mentions'] ?? null, 'never pings anyone');
    same(WEBHOOK, $sent[0][1], 'to the webhook');
});
test('alerts: a broken webhook never breaks the hourly run', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    Log::$warnings = [];
    $sent = [];
    ext(['alert_webhook' => WEBHOOK, 'heartbeat_url' => 'https://kuma.example.com/x'])
        ->reportHealth([], [waitingService(55, 3600)], recorder($sent, fail: true));
    same(2, count($sent), 'webhook and heartbeat both tried');
    same(2, count(Log::$warnings), 'both failures logged');
});

/* ---------- new links and Paywarr → Customers ---------- */
test('new link: "Problems? Get a new link" replaces an unused link, at most once an hour', function () {
    $service = service();
    $old = ext()->createServer($service, settings(), []);
    $url = ext()->freshInvitation($service, settings(), $service->propertyArray());
    $invitations = state()['invitations'];
    same(1, count($invitations), 'the old one is gone, one new');
    ok($invitations[0]['code'] !== $old['invite_code'], 'a different code');
    same('https://join.example.com/j/' . $invitations[0]['code'], $url, 'sent to the new link');
    same(['text:Status=Waiting for you to create your user', 'button:Create your user'], labels(ext()->getActions($service, settings(), $service->propertyArray())), 'no button again within the hour');
    tellsCustomer(fn () => ext()->freshInvitation($service, settings(), $service->propertyArray()), 'once an hour', 'refused within the hour');
});
test('new link: a used link without a user (failed Plex share) is replaced by the customer; one with a user only when allowed in admin', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    stub('/_test/fail-redeem', ['code' => $data['invite_code']]); // the Plex share failed: code spent, no user
    same(['text:Status=Your user was not created', 'button:Problems? Get a new link'], labels(ext()->getActions($service, settings(), $service->propertyArray())), 'told, with a way out');
    same('failed', ext()->liveBannerState($service, $service->propertyArray())['state'], 'the box says so too, without the used link');
    ext()->freshInvitation($service, settings(), $service->propertyArray());
    same(1, count(array_filter(state()['invitations'], fn ($i) => !$i['used'])), 'the customer got a new link themselves');
    same(['text:Status=Waiting for you to create your user', 'button:Create your user'], labels(ext()->getActions($service, settings(), $service->propertyArray())), 'and can use it');

    // A customer with a user only gets a new link when allowed in admin.
    redeem(array_values(array_filter(state()['invitations'], fn ($i) => !$i['used']))[0]['code'], 'mette');
    $labels = labels(ext()->getActions($service, settings(), $service->propertyArray()));
    ok(!in_array('button:Get a new invitation link', $labels, true), 'no new link by default: ' . json_encode($labels));
    $service->properties()->updateOrCreate(['key' => 'wizarr_relinked_at'], ['name' => 'x', 'value' => '0']);
    $service->unsetRelation('properties');
    ext()->freshInvitation($service, settings(), $service->propertyArray());
    same(0, count(array_filter(state()['invitations'], fn ($i) => !$i['used'])), 'a user exists: no second seat');

    ext()->adminAllowNewLink($service);
    same(null, ext()->bannerState($service, $service->propertyArray()), 'has a user: no box, the button is on the subscription');
    $labels = labels(ext()->getActions($service, settings(), $service->propertyArray()));
    ok(in_array('button:Get a new invitation link', $labels, true), 'allowed in admin: the button shows');
    $url = ext()->freshInvitation($service, settings(), $service->propertyArray());
    $pending = array_values(array_filter(state()['invitations'], fn ($i) => !$i['used']));
    same(1, count($pending), 'a new, unused invitation');
    same('https://join.example.com/j/' . $pending[0]['code'], $url, 'sent to it');
    ok(empty($service->propertyArray()['wizarr_new_link_allowed']), 'allowed once');
    redeem($pending[0]['code'], 'mette2');
    same('text:Status=Active', labels(ext()->getActions($service, settings(), $service->propertyArray()))[0], 'the customer gets in');
});
test('admin: a new invitation, mailed or not; never instead of an existing user', function () {
    $service = adminCustomer(false);
    $old = state()['invitations'][0]['code'];
    \App\Helpers\NotificationHelper::$sent = [];
    ext()->adminNewInvitation($service, true);
    $code = state()['invitations'][0]['code'];
    ok($code !== $old && count(state()['invitations']) === 1, 'replaced');
    same([['customer1@example.com', 'https://join.example.com/j/' . $code]], array_map(fn ($m) => [$m['email'], $m['data']['invite_url']], \App\Helpers\NotificationHelper::$sent), 'mailed with the new link');
    ext()->adminNewInvitation($service, false);
    same(1, count(\App\Helpers\NotificationHelper::$sent), 'not mailed when asked not to');
    $resendCode = state()['invitations'][0]['code'];
    \Illuminate\Support\Facades\Mail::$sent = [];
    ext()->adminResendInvitation($service, $resendCode);
    $sent = mailsTo($service->user->email);
    same(1, count($sent), 'resends one email to the subscription owner');
    ok(str_contains($sent[0]['html'], '/j/' . $resendCode), 'the same link is mailed');
    same([$resendCode], array_column(state()['invitations'], 'code'), 'resending keeps the original invitation');
    redeem(state()['invitations'][0]['code'], 'mette');
    tellsCustomer(fn () => ext()->adminResendInvitation($service, $resendCode), 'unused', 'a used invitation is not emailed');
    tellsCustomer(fn () => ext()->adminNewInvitation($service), 'Reset user', 'has a user before their next page view');
    same(1, count(state()['invitations']), 'the used invitation is kept');
    ext()->getActions($service, settings(), $service->propertyArray());
    tellsCustomer(fn () => ext()->adminNewInvitation($service), 'Reset user', 'has a user');
});
test('admin: reset user forgets the user and sends a new invitation; sync finds a user again', function () {
    $service = adminCustomer();
    same('1:mette:jellyfin', grantProp($service, 'wizarr_users'), 'has a user');
    ext()->adminResetUser($service, false);
    same(null, grantProp($service, 'wizarr_users'), 'forgotten');
    same(1, count(array_filter(state()['invitations'], fn ($i) => !$i['used'])), 'a new invitation');
    same(1, count(state()['users']), 'the user stays on the media server');
    redeem(array_values(array_filter(state()['invitations'], fn ($i) => !$i['used']))[0]['code'], 'mette2');
    same(['mette2'], ext()->adminSync($service), 'sync records the new user');
    same('2:mette2:jellyfin', grantProp($service, 'wizarr_users'), 'stored');
});
test('admin: sync tells when the link was used but no user was made (a failed Plex share)', function () {
    $service = adminCustomer(false);
    stub('/_test/fail-redeem', ['code' => state()['invitations'][0]['code']]);
    tellsCustomer(fn () => ext()->adminSync($service), 'no user was made', 'told');
    ext()->adminAllowNewLink($service);
    same(true, ext()->adminSummary($service)['new_link'], 'allowed');
});
test('admin: sync of a known user that Wizarr no longer has says so, and marks nothing', function () {
    $service = adminCustomer();
    $service->properties()->updateOrCreate(['key' => 'wizarr_link_failed'], ['name' => 'x', 'value' => '1']); // marked by 1.24.0
    $service->unsetRelation('properties');
    ext()->adminDeleteInvitation((int) state()['invitations'][0]['id']);   // the used link is cleaned up in Wizarr
    stub('/_test/set-user', ['id' => 1, 'username' => 'renamed']);       // and the user renamed there
    tellsCustomer(fn () => ext()->adminSync($service), 'mette on Jellyfin could not be matched', 'told');
    same('1:mette:jellyfin', grantProp($service, 'wizarr_users'), 'the known user is kept');
    ok(empty($service->propertyArray()['wizarr_link_failed']), 'not a failed link: the old mark is cleared');
});
test('sync: a user Wizarr re-imported with a new id is found again by name and server', function () {
    $service = adminCustomer();
    ext()->adminDeleteInvitation((int) state()['invitations'][0]['id']);
    stub('/_test/set-user', ['id' => 1, 'username' => 'old-row']);                   // the old row is gone in effect
    $new = stub('/_test/add-user', ['username' => 'mette', 'server_id' => 1]);         // re-imported with a new id
    stub('/_test/add-user', ['username' => 'mette', 'server_id' => 2]);                // the same name on Plex is someone else
    same(['mette'], ext()->adminSync($service), 'found');
    same($new['id'] . ':mette:jellyfin', grantProp($service, 'wizarr_users'), 'the new id is stored');
});
test('admin: re-invite after a new media server: missing users get a new link, present ones are left alone', function () {
    $service = adminCustomer();
    same([], ext()->adminReinvite($service), 'the user exists: nothing to do');
    ext()->adminDeleteInvitation((int) state()['invitations'][0]['id']);
    ext()->adminUserAction(1, 'delete');                                   // the new Jellyfin has no users
    \App\Helpers\NotificationHelper::$sent = [];
    [$url] = ext()->adminReinvite($service);
    $pending = array_values(array_filter(state()['invitations'], fn ($i) => !$i['used']));
    same(['https://join.example.com/j/' . $pending[0]['code'], [1]], [$url, $pending[0]['server_ids']], 'a new link to Jellyfin');
    same(null, grantProp($service, 'wizarr_users'), 'the gone user is forgotten');
    same(1, count(\App\Helpers\NotificationHelper::$sent), 'mailed');
    same(['text:Status=Waiting for you to create your user', 'button:Create your user', 'button:Problems? Get a new link'], labels(ext()->getActions($service, settings(), $service->propertyArray())), 'the customer sees the new link');
});
test('admin: re-invite when the media server itself is gone from Wizarr: the product\'s server takes its place', function () {
    $service = adminCustomer(false);
    foreach (['wizarr_invitation_id:1', 'wizarr_invite_code:1', 'wizarr_invite_url:1', 'wizarr_invite_expires:1', 'wizarr_server:1', 'wizarr_server_url:1'] as $key) {
        $service->properties()->where('key', $key)->delete();
    }
    foreach (['wizarr_users:9' => '77:mette:jellyfin', 'wizarr_server:9' => 'Old Jellyfin', 'wizarr_servers' => '9'] as $key => $value) {
        $service->properties()->updateOrCreate(['key' => $key], ['name' => $key, 'value' => $value]);
    }
    $service->unsetRelation('properties');
    [$url] = ext()->adminReinvite($service, false);
    $props = $service->propertyArray();
    ok(!isset($props['wizarr_users:9']) && !isset($props['wizarr_server:9']), 'the gone server is dropped');
    same('1', $props['wizarr_servers'] ?? null, 'the product\'s Jellyfin instead');
    ok(str_contains($url, '/j/'), 'a new link: ' . $url);

    $stuck = adminCustomer(false);
    $stuck->product->settings = settings(['server_ids' => ['9']]);
    foreach (['wizarr_users:1' => '78:x:jellyfin'] as $key => $value) {
        $stuck->properties()->updateOrCreate(['key' => $key], ['name' => $key, 'value' => $value]);
    }
    $stuck->properties()->updateOrCreate(['key' => 'wizarr_servers'], ['name' => 'x', 'value' => '9']);
    $stuck->unsetRelation('properties');
    tellsCustomer(fn () => ext()->adminReinvite($stuck, false), 'Update the server in the product settings', 'the product still points to the old server');
    same('78:x:jellyfin', grantProp($stuck, 'wizarr_users'), 'and nothing was changed');
});
test('admin: give trial days, extend, end now and reopen, restart; only on a trial', function () {
    $service = adminCustomer();
    $now = time();
    same('set', ext()->adminGiveTrialDays($service, 7, $now), 'a week for a friend');
    $summary = ext()->adminSummary($service);
    same([7, true], [$summary['trial']['days'], $summary['trial']['given']], 'a given trial');
    same($now + 7 * 86400, $summary['trial']['ends'], 'ends in 7 days');
    ext()->adminExtendTrial($service, 3, $now);
    same($now + 10 * 86400, ext()->adminSummary($service)['trial']['ends'], 'extended by 3 days');

    same('ended', ext()->adminEndTrial($service, $now), 'ended now');
    same(['cancelled', true], [$service->status, state()['users'][0]['is_disabled']], 'closed, user disabled');
    same('reopened', ext()->adminExtendTrial($service, 2, $now), 'given 2 more days');
    same(['active', false], [$service->status, state()['users'][0]['is_disabled']], 'open again, user enabled');
    same(null, ext()->adminSummary($service)['trial']['ended'], 'no longer ended');

    same('set', ext()->adminRestartTrial($service, $now), 'restarted');
    same($now + 7 * 86400, ext()->adminSummary($service)['trial']['ends'], 'the full 7 days again');

    $waiting = adminCustomer(false);
    same('waiting', ext()->adminGiveTrialDays($waiting, 5, $now), 'no user yet: the clock starts when they create it');
    $plain = adminCustomer(false);
    tellsCustomer(fn () => ext()->adminSetTrial($plain, null, $now + 86400), 'not a trial', 'only trials');
});
test('admin: a forgiven trial no longer counts at checkout', function () {
    $user = new User('mette@example.com');
    $old = new Service(1, $user);
    $old->product = (object) ['server_id' => 10, 'server' => (object) ['id' => 10, 'extension' => 'Wizarr'], 'settings' => trialSettings()];
    $new = new Service(2, $user);
    $new->product = $old->product;
    same(['trial'], ext()->trialHistory($new, [$old]), 'had a trial');
    ext()->adminAllowNewTrial($old);
    $old->loadedProperties = null;
    same([], ext()->trialHistory($new, [$old]), 'forgiven: may try again');
    same(true, ext()->adminSummary($old)['trial']['forgiven'], 'shown in admin');
});
test('admin: the summary shows users, trial and Discord from what is stored, without calls', function () {
    $service = adminCustomer();
    $service->user->properties()->updateOrCreate(['key' => 'discord_username'], ['name' => 'Discord', 'value' => 'movie.fan']);
    $service->user->properties()->updateOrCreate(['key' => 'discord_id'], ['name' => 'Discord ID', 'value' => '4242']);
    stub('/_test/clear-requests');
    $summary = ext()->adminSummary($service);
    same([['mette']], array_column($summary['grants'], 'users'), 'the user');
    same(['movie.fan', '4242', null, false], [$summary['discord'], $summary['discord_id'], $summary['trial'], $summary['new_link']], 'Discord; not a trial');
    same([], state()['requests'], 'no calls to Wizarr');
});
test('admin: the inventory shows each Wizarr with its servers, libraries, users and invitations, and who owns them', function () {
    $service = adminCustomer();                     // mette, with a user
    $waiting = wizarrService(2);                    // customer2, an unused invitation
    ext()->createServer($waiting, settings(), []);
    stub('/_test/add-user', ['username' => 'stranger', 'server_id' => 1]);
    $server = (object) ['id' => 7, 'name' => 'Home Jellyfin', 'settings' => ['host' => $GLOBALS['STUB'] . '/', 'api_key' => 'stub-key', 'public_url' => 'https://join.example.com/']];
    $twin = (object) ['id' => 8, 'name' => 'Home Plex', 'settings' => $server->settings];
    foreach ([$service, $waiting] as $s) {
        $s->product->server->id = 7;
        $s->product->server->settings = $server->settings;
    }
    [$backend] = ext()->adminInventory([$server, $twin], [$service, $waiting]);
    same([true, [7 => 'Home Jellyfin', 8 => 'Home Plex']], [$backend['ok'], $backend['paymenter']], 'one Wizarr behind two Paymenter servers');
    same(['Jellyfin' => [2, 2], 'Plex' => [0, 1]], array_intersect_key(array_combine(array_column($backend['servers'], 'name'), array_map(fn ($x) => [$x['users'], $x['libraries']], $backend['servers'])), ['Jellyfin' => 1, 'Plex' => 1]), 'users and libraries per media server');
    same([['mette', 1], ['stranger', null]], array_map(fn ($u) => [$u['username'], $u['owner']['service'] ?? null], $backend['users']), 'a user with and one without a subscription');
    same([[1, 'used'], [2, 'pending']], array_map(fn ($i) => [$i['owner']['service'] ?? null, $i['status']], $backend['invitations']), 'invitations with their subscription');
    [$redeemed, $pending] = $backend['invitations'];
    same([$service->user_id, $service->user->email], [$redeemed['owner']['user_id'], $redeemed['owner']['email']], 'the code identifies the Paywarr account and its email');
    same([['username' => 'mette', 'email' => $service->user->email, 'server' => 'Jellyfin']], $redeemed['media_accounts'], 'the code also shows which media account redeemed it');
    same([], $pending['media_accounts'], 'the pending link has no media account yet');

    $waiting->properties()->updateOrCreate(['key' => 'wizarr_invite_code:1'], ['name' => 'Invite code', 'value' => 'OTHER-CODE']);
    $waiting->unsetRelation('properties');
    [$refreshed] = ext()->adminInventory([$server], [$service, $waiting]);
    $mismatch = $refreshed['invitations'][1];
    same([null, '', true], [$mismatch['owner'], $mismatch['url'], $mismatch['ownership_conflict']], 'an ID with a different code must not expose the previous owner or link');

    [$down] = ext()->adminInventory([(object) ['id' => 9, 'name' => 'Old', 'settings' => ['host' => 'http://127.0.0.1:1/', 'api_key' => 'x']]], []);
    same(false, $down['ok'], 'an unreachable Wizarr is shown as such');
    ok($down['error'] !== '', 'with the reason');
});
test('admin: Paywarr and Silo invitations keep their original link in the inventory', function () {
    \App\Models\Property::$rows = [];
    $base = $GLOBALS['STUB'];
    $configs = [
        ['backend' => 'own', 'media_type' => 'jellyfin', 'host' => $base . '/jellyfin', 'api_key' => 'jf-key'],
        ['backend' => 'silo', 'host' => $base . '/silo', 'api_key' => 'sa_full'],
    ];
    foreach ($configs as $index => $config) {
        $service = wizarrService($index + 1, $config);
        $server = $service->product->server;
        $server->id = $index + 1;
        $server->name = $config['backend'];
        $service->product->settings = $index === 0 ? ownSettings() : siloSettings();
        $ext = ext($config);
        [$link] = $ext->adminNewInvitation($service, false);
        [$backend] = $ext->adminInventory([$server], [$service]);
        same($link, $backend['invitations'][0]['url'] ?? '', 'original link for ' . $config['backend']);
    }
});
test('admin: link an existing user to a subscription; never one that belongs to someone else', function () {
    $friend = stub('/_test/add-user', ['username' => 'old.friend', 'server_id' => 1]);
    $service = adminCustomer(false);
    same('old.friend (Jellyfin)', ext()->adminLinkUser($service, (int) $friend['id']), 'linked');
    same($friend['id'] . ':old.friend:jellyfin', grantProp($service, 'wizarr_users'), 'stored as the subscription\'s user');
    same([], array_values(array_filter(state()['invitations'], fn ($i) => !$i['used'])), 'the unused link is withdrawn');
    same('text:Status=Active', labels(ext()->getActions($service, settings(), $service->propertyArray()))[0], 'the customer is in');

    $other = adminCustomer(false);
    $other->id = 5;
    tellsCustomer(fn () => ext()->adminLinkUser($other, (int) $friend['id'], [$service]), 'belongs to subscription #1', 'someone else\'s');
    $plex = stub('/_test/add-user', ['username' => 'plexy', 'server_id' => 2]);
    tellsCustomer(fn () => ext()->adminLinkUser($other, (int) $plex['id']), 'does not include', 'a server the subscription does not have');
});
test('admin: reset can delete the user on the media server too; a failed link is marked for the Problems filter', function () {
    $service = adminCustomer();
    ext()->adminResetUser($service, false, true);
    same(0, count(state()['users']), 'deleted on the media server');

    $failed = adminCustomer(false);
    stub('/_test/fail-redeem', ['code' => grantProp($failed, 'wizarr_invite_code')]);
    ext()->getActions($failed, settings(), $failed->propertyArray());
    ok(!empty($failed->propertyArray()['wizarr_link_failed']), 'marked');
    ext()->adminNewInvitation($failed, false);
    ok(empty($failed->propertyArray()['wizarr_link_failed']), 'cleared by a new link');

    same('Deleted.', ext()->adminUserAction((int) stub('/_test/add-user', ['username' => 'x', 'server_id' => 1])['id'], 'delete'), 'Users page: delete');
});
test('admin: pause keeps the paid time and resumes by itself; no invoice or termination meanwhile', function () {
    $service = adminCustomer();
    $now = time();
    $service->expires_at = date('Y-m-d H:i:s', $now + 10 * 86400);   // 10 days paid
    ext()->adminPause($service, $now + 14 * 86400, $now);
    same('suspended', $service->status, 'suspended');
    same(true, state()['users'][0]['is_disabled'], 'the user is switched off');
    same($now + 24 * 86400, strtotime($service->expires_at), 'expires after the pause plus the paid days left, so Paymenter neither bills nor terminates');
    tellsCustomer(fn () => ext()->adminPause($service), 'Only an active', 'twice');
    same([], ext()->resumePausedServices([$service], $now + 13 * 86400), 'not yet');
    same([1], ext()->resumePausedServices([$service], $now + 14 * 86400), 'resumed when the pause ends');
    same(['active', false], [$service->status, state()['users'][0]['is_disabled']], 'open again');
    same($now + 24 * 86400, strtotime($service->expires_at), '10 paid days left from the end of the pause');
    tellsCustomer(fn () => ext()->adminResume($service), 'not paused', 'not paused any more');
});
test('admin: move a subscription to another media server; libraries for one customer', function () {
    $service = adminCustomer();
    \App\Helpers\NotificationHelper::$sent = [];
    ext()->adminChangeServers($service, [2]);  // Jellyfin -> Plex
    same('2', $service->propertyArray()['wizarr_servers'] ?? null, 'Plex chosen');
    $plex = array_values(array_filter(state()['invitations'], fn ($i) => $i['server_ids'] === [2]));
    same(1, count($plex), 'an invitation for Plex');
    same(1, count(\App\Helpers\NotificationHelper::$sent), 'mailed');
    tellsCustomer(fn () => ext()->adminChangeServers($service, [99]), 'no longer exists', 'unknown server');

    $other = adminCustomer(false);
    ext()->adminSetLibraries($other, [11]);
    ext()->adminNewInvitation($other, false);
    $last = end(state()['invitations']);
    same([11], $last['library_ids'], 'the next invitation has only the customer\'s libraries');
    ext()->adminSetLibraries($other, []);
    ext()->adminNewInvitation($other, false);
    same([10, 11], end(state()['invitations'])['library_ids'], 'back to the product\'s');
});
test('admin: a password link for Jellyfin users, never for Plex; the log keeps what was done', function () {
    $service = adminCustomer();
    $links = ext()->adminPasswordReset($service, false);
    same(['Jellyfin'], array_keys($links), 'per server');
    ok(str_contains($links['Jellyfin'], '/reset/'), 'a reset link: ' . $links['Jellyfin']);
    $plex = wizarrService(3);
    $plex->product->settings = settings(['server_ids' => ['2']]);
    subscribed($plex->product->settings, 'plexy', $plex);
    ext()->getActions($plex, $plex->product->settings, $plex->propertyArray());
    tellsCustomer(fn () => ext()->adminPasswordReset($plex, false), 'Plex', 'Plex has no password here');

    \Paymenter\Extensions\Servers\Wizarr\Wizarr::logAdmin($service->user, 1, 'Paused until Dec 1', 'admin@example.com');
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::logAdmin($service->user, 1, 'Password link: Jellyfin https://join.example.com/reset/SECRET', 'admin@example.com');
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::logAdmin($service->user, 1, 'Resumed', 'admin@example.com');
    $log = json_decode($service->user->properties()->where('key', 'paywarr_log')->value('value'), true);
    same(['Resumed', 'Password link: Jellyfin [link]', 'Paused until Dec 1'], array_column($log, 'what'), 'newest first, links left out');
});
test('admin: the health check finds what is wrong in the setup', function () {
    $service = adminCustomer();
    $server = (object) ['id' => 7, 'name' => 'Home Jellyfin', 'settings' => ['host' => $GLOBALS['STUB'] . '/', 'api_key' => 'stub-key', 'discord_guild_id' => '1', 'discord_bot_token' => 'x']];
    $service->product->server->id = 7;
    $service->product->server->settings = $server->settings;
    $inventory = ext()->adminInventory([$server], [$service]);
    $products = [
        (object) ['id' => 1, 'name' => 'No server', 'server_id' => 7, 'per_user_limit' => null, 'settings' => ['server_ids' => []]],
        (object) ['id' => 2, 'name' => 'Gone libraries', 'server_id' => 7, 'per_user_limit' => null, 'settings' => ['server_ids' => ['1'], 'library_ids' => ['10', '999']]],
        (object) ['id' => 3, 'name' => 'Trial', 'server_id' => 7, 'per_user_limit' => 0, 'settings' => ['server_ids' => ['1'], 'trial_days' => '7']],
        (object) ['id' => 4, 'name' => 'Gift card', 'server_id' => 7, 'per_user_limit' => 0, 'settings' => ['gift_months' => '1']],
    ];
    $rows = ext()->adminHealth($inventory, [$server], $products, [$service]);
    $whats = array_column($rows, 'what');
    foreach (['Product "No server" has no media server', 'Media server "Unverified" is not verified', 'Server "Home Jellyfin" has no public address',
        'Discord is half set up on "Home Jellyfin"', 'Product "Gone libraries" has libraries that are gone', 'Trial product "Trial" has no "Per user limit"'] as $needle) {
        ok(in_array($needle, $whats, true), 'finds: ' . $needle);
    }
    ok(!array_filter($whats, fn ($w) => str_contains($w, 'Gift card')), 'a gift card needs no media server');

    $option = (object) ['id' => 5, 'name' => 'Media server', 'env_variable' => 'media_server', 'children' => [
        (object) ['name' => 'Jellyfin', 'env_variable' => 'jellyfin'], (object) ['name' => 'Both', 'env_variable' => 'both'], (object) ['name' => 'Plex', 'env_variable' => 'plex']]];
    $withOption = [
        (object) ['id' => 5, 'name' => 'One server', 'server_id' => 7, 'per_user_limit' => 1, 'settings' => ['server_ids' => ['1']], 'configOptions' => [$option]],
        (object) ['id' => 6, 'name' => 'Two servers', 'server_id' => 7, 'per_user_limit' => 1, 'settings' => ['server_ids' => ['1', '4']], 'configOptions' => [$option]],
    ];
    $media = array_column(ext()->adminHealth($inventory, [], $withOption, []), null, 'what');
    ok(isset($media['Product "One server" asks for a media server it doesn\'t need']), 'one server: the option does nothing');
    ok(str_contains($media['Product "Two servers" offers a media server it doesn\'t have']['detail'] ?? '', 'Plex (plex)'), 'Plex is not on the product');
    same('option:5', $media['Product "Two servers" offers a media server it doesn\'t have']['where'] ?? '', 'links to the option');
    same([], array_filter(array_column(ext()->adminHealth($inventory, [(object) ['id' => 8, 'name' => 'Only the invite', 'settings' => ['host' => 'x', 'public_url' => 'y', 'discord_invite_url' => 'https://discord.gg/x']]], [], []), 'what'), fn ($w) => str_contains($w, 'Discord')), 'the invite link alone is fine');
    same('error', $rows[0]['level'], 'errors first');
    $down = ext()->adminInventory([(object) ['id' => 9, 'name' => 'Old', 'settings' => ['host' => 'http://127.0.0.1:1/', 'api_key' => 'x']]], []);
    ok(str_contains(ext()->adminHealth($down, [], [], [])[0]['what'], 'does not answer'), 'a Wizarr that does not answer');
});

/* ---------- messages, status, anniversary, monthly report, clean-up, extra users ---------- */
test('messages: to everyone active, a status, or one customer; by mail and the bell; logged', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    \App\Models\Property::$rows = [];
    $a = wizarrService(90); $a->user->id = $a->user_id = 90; $a->product->id = 5;
    $b = wizarrService(91); $b->user->id = $b->user_id = 91; $b->status = 'suspended';
    $c = wizarrService(92); $c->user->id = $c->user_id = 92; $c->status = 'cancelled';
    $all = [$a, $b, $c];
    same([90], array_keys(ext()->broadcastRecipients('all', $all)), 'all active');
    same([91], array_keys(ext()->broadcastRecipients('status:suspended', $all)), 'suspended');
    same([92], array_keys(ext()->broadcastRecipients('status:cancelled', $all)), 'cancelled with nothing running');
    same([90], array_keys(ext()->broadcastRecipients('product:5', $all)), 'by product');
    same([91], array_keys(ext()->broadcastRecipients('user:91', $all)), 'one customer');
    $result = ext()->broadcast('all', 'Black Friday', "Half price this weekend.\n\nOnly until Monday.", ['See subscriptions', 'https://pay.example.com'], ['mail'], 'admin@example.com', $all);
    same([1, 0, 1], [$result['recipients'], $result['mail'], $result['not_on_list']], 'not on the mail list: no mail');
    $a->user->properties()->updateOrCreate(['key' => 'paywarr_mail_list'], ['name' => 'List', 'value' => '1']);
    \Illuminate\Support\Facades\Mail::$sent = [];
    $result = ext()->broadcast('all', 'Black Friday', "Half price this weekend.\n\nOnly until Monday.", ['See subscriptions', 'https://pay.example.com'], ['mail'], 'admin@example.com', $all);
    same([1, 1, 0], [$result['recipients'], $result['mail'], $result['discord']], 'one mail');
    ok(str_contains(mailsTo('customer90@example.com')[0]['html'] ?? '', 'Only until Monday.'), 'the message in the mail');
    same('Black Friday', \Paymenter\Extensions\Servers\Wizarr\Wizarr::storeGet('broadcasts')[0]['subject'] ?? null, 'logged');
    \App\Models\Property::$rows = [];
});
test('status: a media server down twice in a row gets a notice by itself, ended when it is back; your own notices too', function () {
    \App\Models\Property::$rows = [];
    $now = time();
    $down = [['server_name' => 'Home Jellyfin', 'server_type' => 'jellyfin', 'status' => 'down', 'historical' => false]];
    $up = [['server_name' => 'Home Jellyfin', 'server_type' => 'jellyfin', 'status' => 'up', 'historical' => false]];
    ext()->monitorStatus($now, $down, []);
    same([], \Paymenter\Extensions\Servers\Wizarr\Wizarr::activeNotices($now), 'once down: could be a blip');
    $state = ext()->monitorStatus($now + 60, $down, [7 => ['Silo', true]]);
    $active = \Paymenter\Extensions\Servers\Wizarr\Wizarr::activeNotices($now + 60);
    same(['Home Jellyfin is down', 'outage', ['jellyfin']], [$active[0]['title'] ?? null, $active[0]['kind'] ?? null, $active[0]['types'] ?? null], 'twice: a notice for Jellyfin users');
    same([false, true], [$state['tracearr:Home Jellyfin']['up'], $state['silo:7']['up']], 'the state per server');
    ext()->monitorStatus($now + 120, $up, []);
    same([], \Paymenter\Extensions\Servers\Wizarr\Wizarr::activeNotices($now + 121), 'back up: ended');
    $notice = ext()->addNotice('Maintenance Sunday', 'From 2 to 4 at night.', 'maintenance', [], $now + 3600, $now + 7200);
    same([], array_column(\Paymenter\Extensions\Servers\Wizarr\Wizarr::activeNotices($now), 'title'), 'planned: not yet');
    same(['Maintenance Sunday'], array_column(\Paymenter\Extensions\Servers\Wizarr\Wizarr::activeNotices($now + 4000), 'title'), 'while it lasts');
    $viewer = new \App\Models\User('viewer@example.com');
    \Illuminate\Support\Facades\Auth::$user = $viewer;
    \Illuminate\Support\Facades\Cache::$store = [];
    same([], ext()->renderStatusBar(), 'the footer hook: nothing while nothing is on');
    ext()->addNotice('Something for everyone', 'Hello.', 'info', [], $now - 10, null);
    \Illuminate\Support\Facades\Cache::$store = ['wizarr:has-subscription:' . $viewer->id => false];
    same([], ext()->renderStatusBar(), 'no subscription: no bar');
    \Illuminate\Support\Facades\Cache::$store = ['wizarr:has-subscription:' . $viewer->id => true];
    $bar = ext()->renderStatusBar();
    ok(isset($bar['view']) && str_contains((string) $bar['view'], 'Something for everyone'), 'the footer hook wants ["view" => …], as Paymenter merges it');
    \Illuminate\Support\Facades\Auth::$user = null;
    ext()->endNotice($notice['id'], $now + 4100);
    same(['Something for everyone'], array_column(\Paymenter\Extensions\Servers\Wizarr\Wizarr::activeNotices($now + 4200), 'title'), 'the maintenance ended early');
    \App\Models\Property::$rows = [];
});
test('maintenance: reminders before it starts, once each, skipped when the notice came later; a countdown in the bar', function () {
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Cache::$store = [];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = strtotime('2026-12-06 01:00');
    $a = wizarrService(95); $a->user->id = $a->user_id = 95;
    Service::$all = [$a];
    $ext = ext(['announce_channel_id' => '555'] + discordSettings());
    $before = count(state()['discord']['messages'] ?? []);
    $notice = $ext->addNotice('Plex update', 'Plex gets the new version.', 'maintenance', [], $now + 26 * 3600, $now + 28 * 3600,
        remind: [24, 1, 999, 0], via: ['app', 'channel', 'pigeon'], mode: true, now: $now);
    same([[24, 1], ['app', 'channel'], true], [$notice['remind'], $notice['via'], $notice['mode']], 'hours from 1 to 168 and known ways only');
    same(true, $ext->addNotice('News', 'Hi', 'info', [], $now, null, mode: true)['mode'] === false, 'maintenance mode only for maintenance');
    try { $ext->addNotice('Bad', 'x', 'maintenance', [], $now, $now - 1); ok(false, 'until before from'); } catch (\InvalidArgumentException $e) { ok(true, 'until has to be after from'); }

    same([], $ext->maintenanceTick($now)['reminded'], '26 hours before: nothing yet');
    same([$notice['id']], $ext->maintenanceTick($now + 2 * 3600)['reminded'], '24 hours before: the first reminder');
    same([], $ext->maintenanceTick($now + 2 * 3600 + 60)['reminded'], 'once');
    $bell = array_values(array_filter(\App\Models\Notification::$created ?? [], fn ($n) => ($n['user_id'] ?? 0) === 95));
    ok(str_contains($bell[0]['title'] ?? '', 'Plex update') && str_contains($bell[0]['body'] ?? '', 'closed while it lasts'), 'the bell, with maintenance mode said');
    $post = end(state()['discord']['messages']);
    ok(count(state()['discord']['messages']) > $before && str_contains($post['content'] ?? '', 'in 24 hours'), 'the channel: "in 24 hours"');
    same([$notice['id']], $ext->maintenanceTick($now + 25 * 3600 + 30)['reminded'], '1 hour before: the second');
    same([24, 1], $W::notices()[0]['reminded'], 'both marked');

    $late = $ext->addNotice('Quick fix', 'x', 'maintenance', [], $now + 1800, $now + 3600, remind: [24, 1], via: ['channel'], now: $now);
    same([], $ext->maintenanceTick($now + 60)['reminded'], 'made half an hour before: its own announcement said it, no "24 hours" or "1 hour"');

    // The bar: planned for a customer within its first reminder, with a countdown.
    $viewer = $a->user;
    \Illuminate\Support\Facades\Cache::$store = ['wizarr:has-subscription:' . $viewer->id => true, 'paywarr:status:who:' . $viewer->id => [[], []]];
    \App\Models\Property::$rows = array_values(array_filter(\App\Models\Property::$rows, fn ($r) => ($r['key'] ?? '') !== 'status_notices'));
    $soon = $ext->addNotice('Weekly', 'x', 'maintenance', [], time() + 5 * 3600, time() + 7 * 3600, remind: [24]);
    $ext->addNotice('Far away', 'x', 'maintenance', [], time() + 4 * 86400, time() + 4 * 86400 + 3600, remind: [24]);
    same(['Weekly'], array_column($ext->upcomingFor($viewer), 'title'), 'only what starts within its first reminder');
    \Illuminate\Support\Facades\Auth::$user = $viewer;
    $bar = (string) ($ext->renderStatusBar()['view'] ?? '');
    ok(str_contains($bar, 'Planned maintenance: Weekly') && str_contains($bar, 'data-paywarr-in="') && str_contains($bar, 'in 5 hours'), 'the bar counts down');
    \Illuminate\Support\Facades\Auth::$user = null;
    Service::$all = [];
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Cache::$store = [];
});
test('maintenance: a fixed time makes its notice a week ahead, once; a deleted one is skipped', function () {
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Cache::$store = [];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    try { $W::saveMaintenanceSchedules([['title' => 'X', 'time' => '25:00']]); ok(false, 'bad time'); } catch (\InvalidArgumentException $e) { ok(true, 'the time is HH:MM'); }
    $saved = $W::saveMaintenanceSchedules([['id' => 'forged', 'title' => ' Weekly ', 'text' => 'Updates.', 'weekday' => 7, 'time' => '03:00', 'minutes' => 120,
        'servers' => ['4'], 'remind' => [24, 1], 'via' => ['channel'], 'mode' => true]]);
    ok($saved[0]['id'] !== 'forged' && $saved[0]['title'] === 'Weekly' && $saved[0]['on'] === true && $saved[0]['servers'] === [4], 'a new ID, cleaned');
    $monday = strtotime('2026-11-30 12:00'); // the next Sunday is Dec 6
    $made = ext()->maintenanceTick($monday)['made'];
    $notice = $W::notices()[0];
    same([1, strtotime('2026-12-06 03:00'), strtotime('2026-12-06 05:00'), true, [4], $saved[0]['id']],
        [count($made), $notice['starts'], $notice['ends'], $notice['mode'], $notice['servers'], $notice['schedule']], 'Sunday 03:00–05:00, with its settings');
    same([], ext()->maintenanceTick($monday + 60)['made'], 'once');
    ext()->deleteNotice($notice['id']);
    same([], ext()->maintenanceTick($monday + 120)['made'], 'deleted: that week is skipped');
    $again = $W::saveMaintenanceSchedules([['id' => $saved[0]['id']] + $saved[0]]);
    same($saved[0]['id'], $again[0]['id'], 'saved again: the same one, remembering what it made');
    same([], ext()->maintenanceTick($monday + 180)['made'], 'and still skipped');
    same(1, count(ext()->maintenanceTick(strtotime('2026-12-07 12:00'))['made']), 'the week after: the next Sunday');
    $W::saveMaintenanceSchedules([['id' => $saved[0]['id'], 'on' => false] + $saved[0]]);
    same([], ext()->maintenanceTick(strtotime('2026-12-14 12:00'))['made'], 'switched off: nothing');
    same([strtotime('2026-12-06 03:00'), strtotime('2026-12-13 03:00')], $W::scheduleStarts($saved[0], strtotime('2026-12-06 04:00')), 'on now counts (the scheduler was away), and next week');
    \App\Models\Property::$rows = [];
});
test('maintenance mode: customers get "We are back at", admins, sign-in, /status and payments do not', function () {
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Cache::$store = [];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = time();
    same([], $W::maintenanceModes(), 'nothing planned');
    $app = freshBoot(scheduleAlreadyResolved: false);
    ext()->boot();
    same([], $app->make('router')->middlewareGroups, 'the gate is not there while nothing is planned');

    $notice = ext()->addNotice('Moving the server', "New disks.\n<b>Sorry</b>", 'maintenance', [], $now + 600, $now + 3 * 3600, mode: true);
    $app = freshBoot(scheduleAlreadyResolved: false);
    ext()->boot();
    same(['web' => [\Paymenter\Extensions\Servers\Wizarr\MaintenanceGate::class]], $app->make('router')->middlewareGroups, 'planned: the gate is on the web group');
    $customer = new \App\Models\User('customer@example.com');
    same(null, $W::maintenanceBlocks($customer, 'dashboard', 'dashboard', '', $now), 'not started yet: open');

    $at = $now + 700;
    same($notice['id'], $W::maintenanceBlocks($customer, 'dashboard', 'dashboard', '', $at)['id'] ?? null, 'a customer: closed');
    same($notice['id'], $W::maintenanceBlocks(null, 'products.show', 'products/plex/month', '', $at)['id'] ?? null, 'a visitor in the shop: closed');
    $admin = new \App\Models\User('admin@example.com');
    $admin->role = (object) ['permissions' => ['*']];
    same(null, $W::maintenanceBlocks($admin, 'dashboard', 'dashboard', '', $at), 'an admin: open everywhere');
    foreach ([['login', 'login'], ['2fa', '2fa'], ['password.request', 'password/request'], ['extensions.wizarr.status-page', 'status'],
        [null, 'admin'], [null, 'admin/services'], ['extensions.gateways.stripe.webhook', 'extensions/stripe/webhook']] as [$route, $path]) {
        same(null, $W::maintenanceBlocks(null, $route, $path, '', $at), 'open: ' . $path);
    }
    same(null, $W::maintenanceBlocks(null, null, 'adminx', '', $at) === null ? 'open' : null, 'adminx is not admin');
    $snapshot = fn (string $name) => json_encode(['components' => [['snapshot' => json_encode(['memo' => ['name' => $name]])]]]);
    same(null, $W::maintenanceBlocks(null, 'paymenter.livewire.update', 'paymenter/update', $snapshot('auth.login'), $at), 'a visitor signing in (Livewire)');
    same(null, $W::maintenanceBlocks($customer, 'paymenter.livewire.update', 'paymenter/update', $snapshot('auth.logout'), $at), 'a customer signing out');
    ok($W::maintenanceBlocks($customer, 'paymenter.livewire.update', 'paymenter/update', $snapshot('cart'), $at) !== null, 'a customer\'s other Livewire calls: closed');
    ok($W::maintenanceBlocks($customer, 'paymenter.livewire.update', 'paymenter/update', 'not json', $at) !== null, 'nonsense: closed');

    $page = ext()->maintenancePage($W::maintenanceMode($at), $at);
    same(503, $page->status, '503');
    same((string) ($now + 3 * 3600 - $at), $page->headers['Retry-After'] ?? null, 'Retry-After: until it ends');
    $end = $now + 3 * 3600;
    $day = date('Y-m-d', $at) === date('Y-m-d', $end) ? '' : date('l', $end) . ' ';
    ok(str_contains($page->content, 'We are back ' . $day . 'at ' . date('H:i', $end)), 'the page shows when access resumes, including the day when maintenance crosses midnight');
    ok(str_contains($page->content, '&lt;b&gt;Sorry&lt;/b&gt;') && !str_contains($page->content, '<b>Sorry'), 'the text escaped');
    same(null, $W::maintenanceBlocks($customer, 'dashboard', 'dashboard', '', $now + 3 * 3600 + 1), 'over: open again');
    ext()->endNotice($notice['id'], $at + 60);
    same(null, $W::maintenanceBlocks($customer, 'dashboard', 'dashboard', '', $at + 120), 'ended early: open');
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Cache::$store = [];
});
test('maintenance: a server down during it gives no outage notice or post; still down after, it does', function () {
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Cache::$store = [];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = time();
    $down = [['server_name' => 'Jelly', 'server_type' => 'jellyfin', 'status' => 'down', 'historical' => false]];
    $up = [['server_name' => 'Jelly', 'server_type' => 'jellyfin', 'status' => 'up', 'historical' => false]];
    $ext = ext(['announce_channel_id' => '555'] + discordSettings());
    $ext->addNotice('Maintenance', 'x', 'maintenance', [], $now - 60, $now + 600);
    $posts = count(state()['discord']['messages'] ?? []);
    $ext->monitorStatus($now, $down, [7 => ['Silo', false]]);
    $ext->monitorStatus($now + 60, $down, [7 => ['Silo', false]]);
    same([], array_column(array_filter($W::activeNotices($now + 60), fn ($n) => $n['kind'] === 'outage'), 'title'), 'down during maintenance: no outage notice');
    same($posts, count(state()['discord']['messages'] ?? []), 'and no post');
    $ext->monitorStatus($now + 120, $up, [7 => ['Silo', false]]);
    same($posts, count(state()['discord']['messages'] ?? []), 'back up: nothing to say either');
    $ext->monitorStatus($now + 700, $up, [7 => ['Silo', false]]);
    same(['Silo is down'], array_column(array_filter($W::activeNotices($now + 700), fn ($n) => $n['kind'] === 'outage'), 'title'), 'still down after the maintenance: now the notice');
    same($posts + 1, count(state()['discord']['messages'] ?? []), 'and the post');

    // Maintenance for one server: another Silo is not quiet.
    \App\Models\Property::$rows = [];
    $ext->addNotice('Only 7', 'x', 'maintenance', [7], $now - 60, $now + 600);
    $ext->monitorStatus($now, [], [7 => ['Silo', false], 8 => ['Other', false]]);
    $ext->monitorStatus($now + 60, [], [7 => ['Silo', false], 8 => ['Other', false]]);
    same(['Other is down'], array_column(array_filter($W::activeNotices($now + 60), fn ($n) => $n['kind'] === 'outage'), 'title'), 'only the server under maintenance is quiet');
    \App\Models\Property::$rows = [];
});
test('anniversary: every N months as a paying customer, the gift once; not backwards when switched on later', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $now = time();
    $on = ['anniversary_months' => '12', 'anniversary_reward' => 'days', 'anniversary_amount' => '7'];
    $service = wizarrService(93); $service->user->id = $service->user_id = 93;
    $service->created_at = date('Y-m-d H:i:s', strtotime('-12 months -2 days', $now));
    $service->expires_at = date('Y-m-d H:i:s', $now + 10 * 86400);
    same([93], ext($on)->sendAnniversaries([$service], $now), 'a year');
    same(date('Y-m-d H:i:s', $now + 17 * 86400), $service->expires_at, '7 days added');
    same('Thank you for a year with us', mailsTo('customer93@example.com')[0]['subject'] ?? null, 'thanked');
    same([], ext($on)->sendAnniversaries([$service], $now + 86400), 'once');
    $old = wizarrService(94); $old->user->id = $old->user_id = 94;
    $old->created_at = date('Y-m-d H:i:s', strtotime('-14 months', $now));
    same([], ext($on)->sendAnniversaries([$old], $now), 'passed two months ago: not rewarded backwards');
    $made = [];
    $coupon = wizarrService(95); $coupon->user->id = $coupon->user_id = 95;
    $coupon->created_at = date('Y-m-d H:i:s', strtotime('-6 months -1 day', $now));
    same([95], ext(['anniversary_months' => '6', 'anniversary_reward' => 'coupon', 'anniversary_amount' => '20'])->sendAnniversaries([$coupon], $now, function ($c) use (&$made) { $made[] = $c; return 1; }), 'half a year');
    same(['percentage', 20], [$made[0]['type'], $made[0]['value']], 'a 20% code');
});
test('monthly report: money, subscriptions, trials, watching and streams for a month', function () {
    $now = strtotime('2026-11-20 12:00');
    $paid = wizarrService(96); $paid->user->id = $paid->user_id = 96; $paid->created_at = '2026-11-03 10:00:00';
    $gone = wizarrService(97); $gone->user->id = $gone->user_id = 97; $gone->created_at = '2026-01-03 10:00:00'; $gone->status = 'cancelled'; $gone->updated_at = new DateTimeImmutable('2026-11-10 10:00');
    $trial = wizarrService(98); $trial->user->id = $trial->user_id = 98; $trial->created_at = '2026-11-15 10:00:00'; $trial->product->settings = settings(['trial_days' => '7']);
    $paid->properties()->updateOrCreate(['key' => 'streams_over'], ['name' => 'x', 'value' => json_encode([['at' => strtotime('2026-11-12'), 'streams' => 3, 'max' => 2, 'stopped' => true, 'which' => ['Film']]])]);
    $invoice = (object) ['currency_code' => 'DKK', 'items' => [(object) ['reference_type' => \App\Models\Service::class, 'reference_id' => 96, 'price' => 69.0, 'quantity' => 1]]];
    $plays = [['server_type' => 'jellyfin', 'user' => ['username' => 'a'], 'media_type' => 'movie', 'media_title' => 'Arrival', 'duration_ms' => 7200000, 'watched' => true, 'started_at' => '2026-11-05T20:00:00Z'],
        ['server_type' => 'jellyfin', 'user' => ['username' => 'b'], 'media_type' => 'episode', 'show_title' => 'Glass Harbor', 'media_title' => 'Ep 1', 'duration_ms' => 2700000, 'watched' => true, 'started_at' => '2026-11-06T20:00:00Z'],
        ['server_type' => 'jellyfin', 'user' => ['username' => 'b'], 'media_type' => 'movie', 'media_title' => 'Clip', 'duration_ms' => 30000, 'watched' => false, 'started_at' => '2026-11-06T21:00:00Z']];
    $r = ext()->monthlyReport('2026-11', $now, [$paid, $gone, $trial], [$invoice], $plays, []);
    same(['DKK' => 69.0], $r['money'], 'paid for subscriptions');
    same([1, 1, 1, 1], [$r['subscriptions']['new'], $r['subscriptions']['trials'], $r['subscriptions']['cancelled'], $r['subscriptions']['paying']], 'new, trial, cancelled, paying');
    same([2, 3, 2], [$r['watching']['plays'], $r['watching']['hours'], $r['watching']['viewers']], 'plays (the clip left out), hours, viewers');
    same([1, 1, 0], [$r['streams']['over'], $r['streams']['stopped'], $r['streams']['rule_breaks']], 'streams');
    same(true, $r['partial'], 'the month is not over yet');
});
test('clean-up: users without a subscription switched off, later deleted; kept ones and owned ones left alone', function () {
    \App\Models\Property::$rows = [];
    $now = time();
    $backend = ['key' => 'wizarr|x', 'ok' => true, 'server_id' => 1, 'users' => [
        ['id' => 1, 'username' => 'leftover', 'server' => 'Jellyfin', 'type' => 'jellyfin', 'disabled' => false, 'owner' => null],
        ['id' => 2, 'username' => 'mette', 'server' => 'Jellyfin', 'type' => 'jellyfin', 'disabled' => false, 'owner' => ['service' => 1]],
        ['id' => 3, 'username' => 'friend', 'server' => 'Jellyfin', 'type' => 'jellyfin', 'disabled' => false, 'owner' => null],
    ], 'invitations' => [
        ['id' => 9, 'code' => 'OLD', 'status' => 'expired', 'expires' => date(DATE_ATOM, $now - 10 * 86400), 'owner' => null],
        ['id' => 10, 'code' => 'CHECK', 'status' => 'expired', 'expires' => date(DATE_ATOM, $now - 10 * 86400), 'owner' => null, 'ownership_conflict' => true],
    ]];
    $did = [];
    $act = function ($b, $action, $id) use (&$did) { $did[] = $action . ' ' . $id; };
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::setCleanupKeep('wizarr|x|3', true);
    $on = ['cleanup_disable_days' => '14', 'cleanup_delete_days' => '30'];
    ext($on)->runCleanup([$backend], $now, $act);
    same(['invitation 9'], $did, 'day one: deletes the old unassigned invitation and keeps the one with an ownership conflict');
    ext($on)->runCleanup([$backend], $now + 15 * 86400, $act);
    same(['invitation 9', 'disable 1', 'invitation 9'], $did, 'after 14 days: switched off; the friend is kept');
    ext($on)->runCleanup([$backend], $now + 46 * 86400, $act);
    same('delete 1', $did[3] ?? null, '30 days later: deleted');
    ok(str_starts_with(\Paymenter\Extensions\Servers\Wizarr\Wizarr::cleanupLog()[0]['what'] ?? '', 'Removed expired invitation') || str_starts_with(\Paymenter\Extensions\Servers\Wizarr\Wizarr::cleanupLog()[1]['what'] ?? '', 'Deleted leftover'), 'logged');
    same([], ext()->runCleanup([$backend], $now + 100 * 86400, fn () => throw new RuntimeException('off')), 'off without the setting');
    \App\Models\Property::$rows = [];
});
test('extra users: an invitation each on every server; fewer bought, the extra user is removed; each with the stream limit', function () {
    $service = chosen('');
    $service->configs = [Wizarr::EXTRA_USERS_OPTION => '2'];
    $product = settings(['server_ids' => ['1'], 'extra_users_max' => '3', 'max_streams' => '1']);
    $data = ext()->createServer($service, $product, props($service));
    same(['Jellyfin', 'Jellyfin · user 2', 'Jellyfin · user 3'], array_column($data['invites'], 'label'), 'three invitations, labelled');
    same(3, count(state()['invitations']), 'made in Wizarr');
    same(['1', '1.2', '1.3'], ext()->grantKeys($service->propertyArray()), 'grants per user');
    $service->configs = [Wizarr::EXTRA_USERS_OPTION => '1'];
    ext()->upgradeServer($service, $product, props($service));
    same(['1', '1.2'], ext()->grantKeys($service->propertyArray()), 'one fewer: the third removed');
    same(2, count(state()['invitations']), 'its invitation withdrawn');
    $service->configs = [Wizarr::EXTRA_USERS_OPTION => '9'];
    same(3, ext()->extraUsers($product, props($service)), 'never more than the product allows');
    same(0, ext()->extraUsers(settings(), props($service)), 'none without "extra_users_max"');
});
test('extra users: each their own stream limit, or one shared', function () {
    $now = time();
    $service = wizarrService(99);
    $service->properties()->updateOrCreate(['key' => 'wizarr_users:1'], ['name' => 'x', 'value' => '5:mette:jellyfin']);
    $service->properties()->updateOrCreate(['key' => 'wizarr_users:1.2'], ['name' => 'x', 'value' => '6:ole:jellyfin']);
    $stream = fn ($id, $user, $ago) => ['id' => $id, 'server_type' => 'jellyfin', 'username' => $user, 'media_title' => 'F', 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $now - $ago)];
    $streams = [$stream('a', 'mette', 60), $stream('b', 'ole', 30)];
    $service->product->settings = settings(['max_streams' => '1']);
    $own = fakeTracearr();
    same([], ext()->enforceStreamLimits($streams, [$service], $now, $own), 'one each: fine');
    $service->product->settings = settings(['max_streams' => '1', 'extra_users_share_streams' => '1']);
    $shared = fakeTracearr();
    same([99 => 1], ext()->enforceStreamLimits($streams, [$service], $now, $shared), 'shared: one too many');
    same('b', $shared->stopped[0][0] ?? null, 'the newest stopped');
});
test('admin pages: a page with a form shows it, and a searchable select without options can name its choice', function () {
    foreach (glob(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Admin/Pages/*.php') as $file) {
        $code = file_get_contents($file);
        if (str_contains($code, 'public function form(Schema')) {
            ok(str_contains($code, "EmbeddedSchema::make('form')"), basename($file) . ': the form is in content()');
        }
        if (str_contains($code, 'getSearchResultsUsing(')) {
            $hasSingleLabel = str_contains($code, 'getOptionLabelUsing(');
            $hasMultipleLabels = str_contains($code, '->multiple(') && str_contains($code, 'getOptionLabelsUsing(');
            ok($hasSingleLabel || $hasMultipleLabels, basename($file) . ': searchable select can label its saved selection');
        }
    }
});
test('Docker: the Paymenter in the image is one Paywarr was checked with', function () {
    $compat = json_decode((string) file_get_contents(dirname(__DIR__) . '/../paymenter-compat.json'), true);
    ok(is_array($compat) && is_array($compat['tested'] ?? null) && is_array($compat['broken'] ?? null), 'paymenter-compat.json reads');
    ok(preg_match('/^ARG PAYMENTER_VERSION=v(\d+\.\d+\.\d+)$/m', (string) file_get_contents(dirname(__DIR__) . '/../docker/Dockerfile'), $m) === 1, 'the Dockerfile names its Paymenter');
    ok(in_array($m[1], $compat['tested'], true), 'Paymenter ' . $m[1] . ' is in "tested"');
    ok(!str_contains((string) file_get_contents(dirname(__DIR__) . '/../docker/entrypoint.sh'), 'DB_PASSWORD='), 'the database password is never written to a file');
});
test('settings page: secrets are never filled into the form', function () {
    $code = file_get_contents(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Admin/Pages/PaywarrSettings.php');
    ok(str_contains($code, 'Wizarr::secretKeys(), true)') && str_contains($code, '$fill[$name] = null;'), 'secrets left empty');
    ok(in_array('plex_token', \Paymenter\Extensions\Servers\Wizarr\Wizarr::secretKeys(), true), 'the Plex token is a secret');
});

/* ---------- pages answering 500 (2.13.0) ---------- */
test('page errors: the kind of error is kept, never a secret', function () {
    $pe = \Paymenter\Extensions\Servers\Wizarr\Security\PageErrors::class;
    same('InvalidArgumentException: View [home] not found. (View: /app/themes/default/views/x.blade.php)',
        $pe::describe(new InvalidArgumentException("View [home] not found.\n (View: /app/themes/default/views/x.blade.php)")), 'the message, on one line');
    $d = $pe::describe(new RuntimeException('GET https://user:hunter2@api.example.com/x?api_key=s3cret&a=1 failed; token=abc123 password: "p w" Bearer eyJhbGci'));
    foreach (['hunter2', 's3cret', 'abc123', 'p w', 'eyJhbGci'] as $secret) {
        ok(!str_contains($d, $secret), 'no ' . $secret . ' in: ' . $d);
    }
    ok(str_contains($d, 'api.example.com/x'), 'the host and path stay');
    same('PDOException: a database error (the details are in the log)', $pe::describe(new PDOException("SQLSTATE[HY000] insert into users values ('a@b.c', 'hash')")), 'no SQL');
    ok(mb_strlen($pe::describe(new RuntimeException(str_repeat('x', 500)))) < 230, 'shortened');
});
test('page errors: a 500 is remembered by its route pattern; other answers are not', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    $pe = \Paymenter\Extensions\Servers\Wizarr\Security\PageErrors::class;
    $route = new class { public function uri() { return 'reset-password/{token}'; } };
    $request = new class($route) {
        public function __construct(private $route) {}
        public function route() { return $this->route; }
        public function method() { return 'get'; }
        public function path() { return 'reset-password/0123456789abcdef0123'; }
    };
    $answer = fn (int $code) => new class($code) { public function __construct(private int $code) {} public function getStatusCode() { return $this->code; } };
    $pe::handled($request, $answer(200));
    $pe::handled($request, $answer(404));
    $pe::handled($request, $answer(503));
    same([], $pe::recent(60), 'only 500 counts');
    $pe::handled($request, $answer(500));
    $kept = $pe::recent(60);
    same(1, count($kept), 'one');
    same(['GET', '/reset-password/{token}', 'No error was reported'], [$kept[0]['method'], $kept[0]['path'], $kept[0]['error']], 'the pattern, not the token');
    $pe::record('GET', '/', 'old', time() - 90000);
    same(1, count($pe::recent(86400)), 'older than a day: gone');
    for ($i = 0; $i < 60; $i++) {
        $pe::record('GET', '/', 'x');
    }
    same(50, count($pe::recent(86400)), 'at most 50 kept');
});
test('page errors: one alert at 5 in 10 minutes, quiet meanwhile, "normal again" after 30 quiet minutes', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    $pe = \Paymenter\Extensions\Servers\Wizarr\Security\PageErrors::class;
    $w = ext(['alert_webhook' => WEBHOOK]);
    $t = time();
    $sent = [];
    for ($i = 0; $i < 4; $i++) {
        $pe::record('GET', '/', 'InvalidArgumentException: View [home] not found.', $t - 60);
    }
    same(null, $w->reportPageErrors(recorder($sent), $t), '4 errors: nothing');
    $pe::record('GET', '/login', 'InvalidArgumentException: View [home] not found.', $t - 30);
    $posted = (string) $w->reportPageErrors(recorder($sent), $t);
    ok(str_contains($posted, '5 pages answered 500') && str_contains($posted, 'GET /login (InvalidArgumentException'), 'posted: ' . $posted);
    same(1, count($sent), 'sent once');
    same([], $sent[0][2]['allowed_mentions']['parse'], 'no pings');
    $pe::record('GET', '/', 'x', $t + 60);
    same(null, $w->reportPageErrors(recorder($sent), $t + 120), 'still failing: quiet');
    same(null, $w->reportPageErrors(recorder($sent), $t + 1200), 'quiet for 18 minutes: still waiting');
    ok(str_contains((string) $w->reportPageErrors(recorder($sent), $t + 60 + 1801), 'answer normally again'), 'after 30 quiet minutes');
    same(2, count($sent), 'two messages in all');
    same(null, ext([])->reportPageErrors(recorder($sent), $t + 7200), 'nothing more');
});
test('page errors: without a webhook nothing is sent, and Checks lists them', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    $pe = \Paymenter\Extensions\Servers\Wizarr\Security\PageErrors::class;
    for ($i = 0; $i < 5; $i++) {
        $pe::record('GET', '/', 'InvalidArgumentException: View [home] not found.');
    }
    $sent = [];
    ok(ext([])->reportPageErrors(recorder($sent)) !== null, 'noticed');
    same([], $sent, 'but nothing sent');
    $rows = ext([])->adminHealth([], [], [], []);
    $row = array_values(array_filter($rows, fn ($r) => str_contains($r['what'], 'answered an error (500)')))[0] ?? null;
    ok($row !== null && $row['level'] === 'error' && str_contains($row['detail'], 'View [home] not found'), 'in Checks: ' . json_encode($row));
});
test('Checks: accounts sharing an address no longer replace the other rows', function () {
    $code = file_get_contents(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Concerns/Admin.php');
    ok(!str_contains($code, 'Emails::conflicts() as $address => $rows)'), 'the loop has its own variable');
});
test('Docker: the health check reads the front page (500 is unhealthy, maintenance 503 is not)', function () {
    $file = dirname(__DIR__) . '/../docker/Dockerfile';
    ok(str_contains((string) file_get_contents($file), 'CMD ["paywarr-healthcheck"]'), 'the image uses it');
    $script = (string) file_get_contents(dirname(__DIR__) . '/../docker/healthcheck.sh');
    ok(str_contains($script, '200 | 503) exit 0'), 'only 200 and 503 are healthy');
    ok(!str_contains($script, '/status'), 'no fallback to /status');
});
