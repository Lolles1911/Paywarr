<?php

/**
 * Requests: Seerr, request packages, Silo's requests, problem reports, the Requests tab.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;


/* ---------- Seerr add-on ---------- */
test('seerr: the add-on is bought as an option, or included in the product', function () {
    $w = ext();
    same(false, $w->wantsSeerr([], []), 'nothing');
    same(true, $w->wantsSeerr([], ['seerr' => 'Ja']), 'option "Ja"');
    same(false, $w->wantsSeerr([], ['seerr' => 'nej']), 'option "Nej"');
    same(true, $w->wantsSeerr(['seerr_included' => '1'], []), 'included');
});
test('seerr: with the add-on the customer is imported into Seerr, with Seerr\'s default permissions', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'active');

    $mine = array_values(array_filter(seerrUsers(), fn ($u) => $u['jellyfinUserId'] === 'jf-mette'));
    same(1, count($mine), 'imported');
    same(32, $mine[0]['permissions'], 'default permissions');
    same((string) $mine[0]['id'], $service->propertyArray()['seerr_user_id'] ?? null, 'recorded on the service');
});
test('seerr: without the add-on nobody is imported', function () {
    $service = seerrCustomer(addOn: false);
    seerrSync($service, 'active');
    same(1, count(seerrUsers()), 'only the owner');
});
test('seerr: nothing happens before the customer has created their user', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    $service->configs = ['seerr' => 'ja'];
    seerrSync($service, 'active');
    same(1, count(seerrUsers()), 'no one imported yet');
    ok(!isset($service->propertyArray()['seerr_user_id']), 'nothing recorded');
});
test('seerr: suspended -> no permissions (account and history kept); paid again -> permissions back', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'active');
    $id = (int) $service->propertyArray()['seerr_user_id'];
    $perm = fn () => array_column(seerrUsers(), 'permissions', 'id')[$id];

    seerrSync($service, 'suspended');
    same(0, $perm(), 'nothing allowed while suspended');
    same('32', $service->propertyArray()['seerr_saved_permissions'] ?? null, 'previous permissions saved');

    seerrSync($service, 'suspended');  // the hourly run again
    same('32', $service->propertyArray()['seerr_saved_permissions'] ?? null, 'not overwritten with 0');

    seerrSync($service, 'active');
    same(32, $perm(), 'restored');
    ok(!isset($service->propertyArray()['seerr_saved_permissions']), 'saved value cleared');
});
test('seerr: cancelled -> Seerr account deleted', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'active');
    seerrSync($service, 'ended');
    same(1, count(seerrUsers()), 'only the owner left');
    ok(!isset($service->propertyArray()['seerr_user_id']), 'forgotten');
});
test('seerr: add-on bought later through an upgrade, then dropped again', function () {
    $service = seerrCustomer(addOn: false);
    $service->properties()->updateOrCreate(['key' => 'wizarr_users'], ['name' => 'x', 'value' => '1:mette:jellyfin']);
    $hooks = ext(seerrSettings());

    $service->configs = ['seerr' => 'ja'];               // Paymenter has applied the paid upgrade
    same(true, $hooks->upgradeServer($service, settings(), ExtensionHelperProps($service)), 'upgrade hook exists and succeeds');
    same(2, count(seerrUsers()), 'imported');

    $service->configs = ['seerr' => 'nej'];              // downgraded
    $hooks->upgradeServer($service, settings(), ExtensionHelperProps($service));
    same(1, count(seerrUsers()), 'removed again');
});
test('seerr: a customer who already had a Seerr account is left alone', function () {
    $service = seerrCustomer(addOn: true);
    $service->configs = ['seerr' => '5'];
    stub('/_test/set', ['seerr' => ['users' => [['id' => 1, 'jellyfinUserId' => 'jf-owner', 'permissions' => 2], ['id' => 7, 'jellyfinUserId' => 'jf-mette', 'permissions' => 32]], 'next_id' => 8]]);
    seerrSync($service, 'active');
    ok(!isset($service->propertyArray()['seerr_user_id']), 'not taken over');
    same(0, quotaPosts(), 'and never given a request limit');
    seerrSync($service, 'ended');
    same(2, count(seerrUsers()), 'their own account is not deleted');
});
test('seerr: an account deleted by hand in Seerr is imported again', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'active');
    stub('/_test/set', ['seerr' => ['users' => [['id' => 1, 'jellyfinUserId' => 'jf-owner', 'permissions' => 2]]]]);
    seerrSync($service, 'active');
    same(2, count(seerrUsers()), 'back');
});
test('seerr: never creates access while suspended', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'suspended');
    same(1, count(seerrUsers()), 'no import');
});
test('seerr: problems never break a payment hook and are logged with the fix', function () {
    $service = seerrCustomer(addOn: true);
    stub('/_test/set', ['seerr' => ['csrf' => true]]);
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => settings()];
    $hooks = ext(seerrSettings());
    same(true, $hooks->upgradeServer($service, settings(), ExtensionHelperProps($service)), 'hook still succeeds');
    ok(str_contains(Log::$warnings[0] ?? '', 'CSRF'), 'tells you to turn CSRF off: ' . json_encode(Log::$warnings));
});
test('seerr: Test Connection checks the key and the Jellyfin link', function () {
    same(true, ext(seerrSettings())->testConfig(), 'ok');
    $bad = ext(seerrSettings(['seerr_api_key' => 'wrong']))->testConfig();
    ok(is_string($bad) && str_contains($bad, 'API key'), 'bad key: ' . json_encode($bad));
    $half = ext(['seerr_url' => 'http://x'])->testConfig();
    ok(is_string($half) && str_contains($half, 'incomplete'), 'half filled in: ' . json_encode($half));
});
test('seerr: customers with the add-on get a button to Seerr in the client area', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'active');
    ext(seerrSettings())->getActions($service, settings(), $service->propertyArray()); // records users
    $actions = ext(seerrSettings())->getActions($service, settings(), $service->propertyArray());
    ok(in_array('button:Request movies and shows', labels($actions), true), 'button: ' . json_encode(labels($actions)));

    $without = seerrCustomer(addOn: false, username: 'anders');
    $actions = ext(seerrSettings())->getActions($without, settings(), $without->propertyArray());
    ok(!in_array('button:Request movies and shows', labels($actions), true), 'no button without the add-on');
});

/* ---------- Seerr request packages ---------- */
test('seerr packages: the option\'s value is read as a request limit', function () {
    $default = ['limit' => null, 'days' => null];
    same(null, seerrPlanFor('no'), 'no');
    same(null, seerrPlanFor('nej'), 'nej');
    same(null, seerrPlanFor(''), 'nothing chosen');
    same(null, seerrPlanFor('typo'), 'unknown means no');
    same($default, seerrPlanFor('yes'), 'yes: Seerr\'s defaults');
    same($default, seerrPlanFor('1'), '1 is yes, as before');
    same(['limit' => 1, 'days' => 7], seerrPlanFor('1/7'), 'one a week');
    same(['limit' => 5, 'days' => 7], seerrPlanFor('5'), 'a number: per week');
    same(['limit' => 10, 'days' => 30], seerrPlanFor('10/30'), 'per 30 days');
    same(['limit' => 0, 'days' => null], seerrPlanFor('unlimited'), 'no limit');
    same($default, seerrPlanFor('', ['seerr_included' => true]), 'included in the product');
    same(['limit' => 5, 'days' => 7], seerrPlanFor('5', ['seerr_included' => true]), 'included, with a package chosen');
});
test('seerr packages: the bought limit is set in Seerr, and the customer\'s own settings are kept', function () {
    $service = seerrCustomer(addOn: true);
    $service->configs = ['seerr' => '5'];
    seerrSync($service, 'active');

    $user = seerrUser((int) $service->propertyArray()['seerr_user_id']);
    same([5, 7, 5, 7], [$user['movieQuotaLimit'], $user['movieQuotaDays'], $user['tvQuotaLimit'], $user['tvQuotaDays']], 'movies and TV');
    same(['mette', 'mette@example.com'], [$user['username'], $user['email']], 'name and e-mail kept');
    same(['locale' => 'da', 'discoverRegion' => 'DK', 'streamingRegion' => 'DK', 'originalLanguage' => 'da', 'watchlistSyncMovies' => true, 'watchlistSyncTv' => false],
        $user['settings'], 'their own settings kept');
});
test('seerr packages: sent only when it changes: up to unlimited, back to plain yes', function () {
    $service = seerrCustomer(addOn: true);
    seerrSync($service, 'active');
    same(0, quotaPosts(), 'plain yes on a new account: Seerr\'s defaults, nothing to send');

    $service->configs = ['seerr' => '5'];
    seerrSync($service, 'active');
    seerrSync($service, 'active');
    same(1, quotaPosts(), 'set once, not every hour');

    $service->configs = ['seerr' => 'unlimited'];
    seerrSync($service, 'active');
    $id = (int) $service->propertyArray()['seerr_user_id'];
    same(0, seerrUser($id)['movieQuotaLimit'], 'unlimited');

    $service->configs = ['seerr' => 'yes'];
    seerrSync($service, 'active');
    same([null, null], [seerrUser($id)['movieQuotaLimit'], seerrUser($id)['movieQuotaDays']], 'back to Seerr\'s defaults');
    same(3, quotaPosts(), 'three changes, three calls');
});
test('seerr packages: the client area shows the limit', function () {
    $service = seerrCustomer(addOn: true);
    $service->configs = ['seerr' => '10/30'];
    seerrSync($service, 'active');
    $labels = labels(ext(seerrSettings())->getActions($service, settings(), ExtensionHelperProps($service)));
    ok(in_array('text:Requests=10 movies and 10 TV seasons every 30 days', $labels, true), json_encode($labels));

    $service->configs = ['seerr' => 'unlimited'];
    seerrSync($service, 'active');
    $labels = labels(ext(seerrSettings())->getActions($service, settings(), ExtensionHelperProps($service)));
    ok(in_array('text:Requests=Unlimited', $labels, true), json_encode($labels));
    same('Anmodninger', inLocale('da', fn () => Wizarr::t('Requests')), 'in Danish too');
});
test('seerr packages: a suspended customer keeps the limit, and it is not sent again when they pay', function () {
    $service = seerrCustomer(addOn: true);
    $service->configs = ['seerr' => '5'];
    seerrSync($service, 'active');
    seerrSync($service, 'suspended');
    seerrSync($service, 'active');
    same(1, quotaPosts(), 'one call in all');
    same(5, seerrUser((int) $service->propertyArray()['seerr_user_id'])['movieQuotaLimit'], 'still 5');
});

/* ---------- Requests only with the media server Seerr is connected to ---------- */
test('requests need Seerr\'s media server: allowed with it, refused without it', function () {
    same(null, seerrRefusal(['media_server' => 'jellyfin', 'seerr' => 'yes']), 'Jellyfin');
    same(null, seerrRefusal(['media_server' => 'jellyfin,emby', 'seerr' => '5']), 'Both includes Jellyfin');
    same(null, seerrRefusal(['media_server' => 'all', 'seerr' => 'unlimited']), 'All');
    same(null, seerrRefusal(['media_server' => 'emby', 'seerr' => 'no']), 'Emby without Requests');
    same('Requests need Jellyfin. Choose a media server with Jellyfin, or remove Requests.', seerrRefusal(['media_server' => 'emby', 'seerr' => 'yes']), 'Emby only');
    ok(seerrRefusal(['media_server' => 'plex', 'seerr' => '5']) !== null, 'Plex only');
    ok(seerrRefusal(['media_server' => 'emby,plex', 'seerr' => 'yes']) !== null, 'Emby + Plex');
    ok(seerrRefusal(['media_server' => 'emby'], 'jellyfin', ['seerr_included' => true]) !== null, 'Seerr included in the product counts too');
});
test('requests: Seerr connected to Emby turns it around', function () {
    same(null, seerrRefusal(['media_server' => 'emby', 'seerr' => 'yes'], 'emby'), 'Emby');
    same('Requests need Emby. Choose a media server with Emby, or remove Requests.', seerrRefusal(['media_server' => 'jellyfin', 'seerr' => 'yes'], 'emby'), 'Jellyfin only');
    same('Anmodninger kræver Emby. Vælg en medieserver med Emby, eller fjern Anmodninger.', inLocale('da', fn () => seerrRefusal(['media_server' => 'jellyfin', 'seerr' => 'yes'], 'emby')), 'in Danish');
});
test('requests: asks Seerr what it is connected to, and lets the sale through if Seerr cannot answer', function () {
    \Illuminate\Support\Facades\Cache::$store = [];
    stub('/_test/set', ['seerr' => ['media' => 'emby']]);
    same(null, seerrRefusal(['media_server' => 'emby', 'seerr' => 'yes'], null), 'Seerr says Emby');

    \Illuminate\Support\Facades\Cache::$store = [];
    Log::$warnings = [];
    try {
        ext(seerrSettings(['seerr_url' => 'http://127.0.0.1:1']))->checkSeerrServer(allServers(), ['media_server' => 'emby', 'seerr' => 'yes']);
        $refused = false;
    } catch (DisplayException $e) {
        $refused = true;
    }
    same([false, 1], [$refused, count(Log::$warnings)], 'Seerr down: allowed, and logged');
});
test('requests: checked on the order\'s invoice line and on an upgrade, never when a paid upgrade completes', function () {
    $service = service(60);
    $service->configs = ['media_server' => 'emby', 'seerr' => 'yes'];
    global $STUB;
    $serverSettings = seerrSettings(['host' => $STUB . '/', 'api_key' => 'stub-key', 'public_url' => 'https://join.example.com/']);
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr', 'settings' => $serverSettings], 'settings' => allServers()];
    $item = (object) ['reference_type' => \App\Models\Service::class, 'reference' => $service];
    $refused = fn (callable $fn) => (function () use ($fn) {
        try {
            $fn();

            return false;
        } catch (DisplayException $e) {
            return true;
        }
    })();
    \Illuminate\Support\Facades\Cache::$store = ['wizarr:seerr-media-type' => 'jellyfin'];
    ok($refused(fn () => ext()->guardSeerrForItem($item)), 'order refused');

    $upgrade = new class
    {
        public $status = 'pending';

        public $invoice_id = 5;

        public $service;

        public $product;

        public array $configs = [];

        public array $changed = ['invoice_id'];

        public function wasChanged($attribute): bool
        {
            return in_array($attribute, $this->changed, true);
        }
    };
    $upgrade->service = service(61);
    $upgrade->service->configs = ['media_server' => 'jellyfin', 'seerr' => 'yes'];
    $upgrade->product = $service->product;
    $upgrade->configs = [(object) ['configOption' => (object) ['env_variable' => 'media_server'], 'configValue' => (object) ['env_variable' => 'emby']]];
    ok($refused(fn () => ext()->guardSeerrForUpgrade($upgrade)), 'switching to Emby only, keeping Requests: refused');

    $upgrade->status = 'completed';
    $upgrade->changed = ['status'];
    ok(!$refused(fn () => ext()->guardSeerrForUpgrade($upgrade)), 'a paid upgrade completing is never stopped');
    $upgrade->invoice_id = null;
    ok($refused(fn () => ext()->guardSeerrForUpgrade($upgrade)), 'a free change completing at once is checked');
});

/* ---------- Up to three Seerr, one per media server ---------- */
test('more Seerr: each customer gets an account on the Seerr of their own media server', function () {
    foreach (['emby' => ['seerr' => 0, 'seerr2' => 1, 'seerr3' => 0], 'plex' => ['seerr' => 0, 'seerr2' => 1, 'seerr3' => 1], 'jellyfin,emby' => ['seerr' => 1, 'seerr2' => 1, 'seerr3' => 1]] as $choice => $expected) {
        static $id = 70;
        $service = requestsCustomer($choice, $id++);
        ext(threeSeerr())->syncSeerr($service, allServers(), props($service), 'active');
        same($expected, seerrCustomers(), "after \"$choice\"");
    }
});
test('more Seerr: the Requests button goes to the customer\'s own Seerr', function () {
    $service = requestsCustomer('emby');
    ext(threeSeerr())->syncSeerr($service, allServers(), props($service), 'active');
    $buttons = array_column(array_filter(ext(threeSeerr())->getActions($service, allServers(), props($service)), fn ($a) => ($a['label'] ?? '') === 'Request movies and shows'), 'url');
    same(['https://requests-emby.example.com'], array_values($buttons), 'Emby\'s Seerr');
});
test('more Seerr: switching from Both to Emby moves the account to the Emby Seerr; cancelling deletes it there', function () {
    $service = requestsCustomer('jellyfin,emby');
    ext(threeSeerr())->syncSeerr($service, allServers(), props($service), 'active');
    same(['seerr' => 1, 'seerr2' => 0, 'seerr3' => 0], seerrCustomers(), 'on the Jellyfin Seerr');

    $service->configs['media_server'] = 'emby';
    ext(threeSeerr())->upgradeServer($service, allServers(), props($service));
    same(['seerr' => 0, 'seerr2' => 1, 'seerr3' => 0], seerrCustomers(), 'moved to the Emby Seerr');
    same('2', $service->propertyArray()['seerr_instance'] ?? null, 'remembers which Seerr');

    ext(threeSeerr())->terminateServer($service, allServers(), props($service));
    same(['seerr' => 0, 'seerr2' => 0, 'seerr3' => 0], seerrCustomers(), 'deleted where it was');
});
test('more Seerr: a Plex customer who already has a Seerr account is left alone', function () {
    stub('/_test/set', ['seerr3' => ['users' => [['id' => 1, 'jellyfinUserId' => 'jf-owner', 'permissions' => 2], ['id' => 5, 'plexId' => 1, 'email' => 'customer70@example.com', 'permissions' => 32]], 'next_id' => 6]]);
    $service = requestsCustomer('plex');
    ext(threeSeerr())->syncSeerr($service, allServers(), props($service), 'active');
    same(1, seerrCustomers()['seerr3'], 'no second account');
    ok(!isset($service->propertyArray()['seerr_user_id']), 'not taken over');
});
test('more Seerr: checkout allows a server any Seerr is connected to, and names them all otherwise', function () {
    same(null, seerrRefusal(['media_server' => 'emby', 'seerr' => 'yes'], ['jellyfin', 'emby']), 'Emby, with an Emby Seerr');
    same('Requests need Jellyfin or Emby. Choose a media server with Jellyfin or Emby, or remove Requests.',
        seerrRefusal(['media_server' => 'plex', 'seerr' => 'yes'], ['jellyfin', 'emby']), 'Plex, without a Plex Seerr');
    try {
        ext(threeSeerr())->checkSeerrServer(allServers(), ['media_server' => 'plex', 'seerr' => 'yes']);
        $ok = true;
    } catch (DisplayException $e) {
        $ok = false;
    }
    ok($ok, 'asks every Seerr: Plex is fine with a Plex Seerr');
});
test('more Seerr: Test Connection checks every Seerr, and half-filled ones', function () {
    global $STUB;
    same(true, ext(threeSeerr())->testConfig(), 'all three fine');
    $result = ext(seerrSettings(['seerr2_url' => $STUB . '/seerr2']))->testConfig();
    ok(is_string($result) && str_contains($result, 'Seerr 2 settings are incomplete'), 'got: ' . json_encode($result));
});

/* ---------- Silo's own requests, sold with the "seerr" option ---------- */
test('Silo requests: a package sets Silo\'s own requests and limit on the account, and the client area says so', function () {
    [$service, $account] = siloWithRequests('10/30');
    same([true, 'custom', 10, 30], siloLimit($account), 'allowed, 10 per 30 days');
    $labels = labels(silo()->getActions($service, siloSettings(), props($service)));
    ok(in_array('text:Requests=10 requests every 30 days, in Silo', $labels, true), json_encode($labels));
    $limitWrites = array_filter(siloState()['requests'], fn ($r) => $r['method'] === 'PUT' && str_contains($r['path'], '/request-users/'));
    ok($limitWrites && !array_filter($limitWrites, fn ($r) => !$r['if_match']), 'with Silo\'s edit guard');
    same([], array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], '/seerr')), 'no Seerr involved');
});
test('Silo requests: unlimited, Yes (Silo\'s default) and none', function () {
    [, $unlimited] = siloWithRequests('unlimited', 1);
    [, $yes] = siloWithRequests('yes', 2);
    [$none, $noneAccount] = siloWithRequests('', 3);
    same([true, 'unlimited', null, null], siloLimit($unlimited), 'unlimited');
    same([true, 'inherit', null, null], siloLimit($yes), 'Yes: Silo\'s own default limit');
    same([false, 'inherit', null, null], siloLimit($noneAccount), 'not bought: requests explicitly off, so a group default gives nothing for free');
    ok(!in_array('Requests', array_column(silo()->getActions($none, siloSettings(), props($none)), 'label'), true), 'no Requests line without the add-on');
});
test('requests: the option is called "requests" now; "seerr" from before still works, and "requests" wins', function () {
    $plan = fn (array $options) => ext()->seerrPlan(settings(), $options);
    same(['limit' => 10, 'days' => 30], $plan(['requests' => '10/30']), '"requests"');
    same(['limit' => 5, 'days' => 7], $plan(['seerr' => '5']), '"seerr", as set up before');
    same(['limit' => 0, 'days' => null], $plan(['requests' => 'unlimited', 'seerr' => 'no']), 'both: "requests"');
    same(null, $plan(['requests' => 'no']), 'no');
});
test('Silo requests: off while suspended, back with the package when paid', function () {
    [$service, $account] = siloWithRequests('5');
    silo()->suspendServer($service, siloSettings(), props($service));
    same([false, false], [siloAccount($account)['enabled'], siloAccount($account)['requests_allowed']], 'account and requests off');
    silo()->unsuspendServer($service, siloSettings(), props($service));
    same([true, true, 'custom', 5, 7], [siloAccount($account)['enabled'], ...siloLimit($account)], 'both back, 5 a week');
});
test('Silo requests: a new package changes the limit; the same one costs no call', function () {
    [$service, $account] = siloWithRequests('5');
    $service->configs = [Wizarr::REQUESTS_OPTION => '20/30'];
    silo()->syncSeerr($service, siloSettings(), props($service), 'active');
    same([true, 'custom', 20, 30], siloLimit($account), 'upgraded');
    $before = count(siloState()['requests']);
    silo()->syncSeerr($service, siloSettings(), props($service), 'active');
    same($before, count(siloState()['requests']), 'nothing to change: no calls');
});
test('Silo requests: the dashboard shortcut follows an upgrade and downgrade immediately', function () {
    [$service, $account] = siloWithRequests('');
    $extension = silo();
    Service::$all = [$service];
    \Illuminate\Support\Facades\Auth::$user = $service->user;

    try {
        same([], $extension->renderRequestsShortcut(), 'no shortcut before buying Requests');

        $service->configs = [Wizarr::REQUESTS_OPTION => '20/30'];
        $extension->upgradeServer($service, siloSettings(), props($service));
        same([true, 'custom', 20, 30], siloLimit($account), 'upgrade applied in Silo');
        $shortcut = (string) ($extension->renderRequestsShortcut()['view'] ?? '');
        ok(str_contains($shortcut, 'href="' . url('/paywarr/requests') . '"'), 'shortcut opens Requests');
        ok(str_contains($shortcut, 'confirm with your Silo account'), 'Silo-specific instructions');

        $service->configs = [];
        $extension->upgradeServer($service, siloSettings(), props($service));
        same(false, siloLimit($account)[0], 'downgrade disables requests in Silo');
        same([], $extension->renderRequestsShortcut(), 'shortcut hidden after downgrade');
    } finally {
        \Illuminate\Support\Facades\Auth::$user = null;
        Service::$all = [];
    }
});
test('Silo requests: always fit a Silo product, even with Seerr fields filled in on the Silo server', function () {
    silo(['seerr_url' => 'http://seerr.example.com', 'seerr_api_key' => 'k'])->checkSeerrServer(siloSettings(), [Wizarr::SEERR_OPTION => '10/30'], ['jellyfin']);
    ok(true, 'not refused');
});
test('hourly: a Silo trial ends through Silo, also when the first server is Wizarr', function () {
    [$service, $account] = siloWithRequests('');
    $service->product->settings = siloSettings(['trial_days' => '7']);
    $service->status = 'active';
    $service->properties()->updateOrCreate(['key' => 'trial_ends_at'], ['name' => 'Trial ends', 'value' => date(DATE_ATOM, time() - 60)]);
    $service->unsetRelation('properties');
    $service->loadedProperties = null;
    ext()->processTrials([$service]);
    same(false, siloAccount($account)['enabled'], 'the Silo account is disabled at the end of the trial');
});
test('hourly: each subscription is handled with its own server\'s settings, not the first server\'s', function () {
    [$service, $account] = siloWithRequests('10/30');
    // Reset what was sent, then let the hourly run's instance (Wizarr's settings) reconcile it.
    stub('/_test/silo-set-limit', ['id' => $account, 'requests_allowed' => false]);
    $service->propertyArray(); // keep the noted account
    $service->properties()->where('key', 'silo_requests')->delete();
    $service->unsetRelation('properties');
    $service->loadedProperties = null;
    $service->status = 'active';
    ext()->reconcileSeerr([$service]); // the hourly run's instance has the first server's settings: Wizarr
    same(true, siloAccount($account)['requests_allowed'], 'Silo\'s requests set, through the Silo server\'s settings');
    same([], array_values(array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], '/api/users'))), 'Wizarr was not asked about a Silo customer');
});

/* ---------- problem reports: a movie or show with a fault, as a ticket ---------- */
test('reports: every active subscription can report, on Silo or with Seerr; the Requests tab only with requests', function () {
    [$silo] = siloWithRequests('10/30', 1);
    $silo->status = 'active';
    [$noRequests] = siloWithRequests('', 2);
    $noRequests->status = 'active';
    $seerr = reportCustomer('yes', 3);
    $suspended = reportCustomer('yes', 4, 'suspended');
    $plain = reportCustomer('', 5);
    same([[1, 'silo'], [2, 'silo'], [3, 'seerr'], [5, 'seerr']], array_map(fn ($s) => [$s['service']->id, $s['kind']], reportSources([$silo, $noRequests, $seerr, $suspended, $plain])), 'with or without requests; not suspended');
    same([1, 3], array_map(fn ($s) => $s['service']->id, ext()->requestsSources((object) ['id' => 1], [$silo, $noRequests, $seerr, $suspended, $plain])), 'the Requests tab: only with requests');
    $noSeerr = reportCustomer('', 6);
    unset($noSeerr->product->server->settings['seerr_url'], $noSeerr->product->server->settings['seerr_api_key']);
    same([], reportSources([$noSeerr]), 'a Wizarr server without Seerr has nothing to search');
});
test('reports: search finds titles in the customer\'s libraries; Seerr only what is on the server', function () {
    [$silo] = siloWithRequests('yes', 1);
    $silo->status = 'active';
    $sources = reportSources([$silo, reportCustomer('yes', 3)]);
    $results = ext()->reportSearch($sources, 'heat', fn ($service, $item) => "/poster/$service/$item");
    same([
        ['1:silo:movie:heat-1995', 'Heat', 1995, 'movie', '/poster/1/movie:heat-1995', 'Silo'],
        ['1:silo:series:heat-house', 'Heat House', 2024, 'show', '/poster/1/series:heat-house', 'Silo'],
        ['3:movie:949', 'Heat', 1995, 'movie', 'https://image.tmdb.org/t/p/w185/heat.jpg', 'Seerr'],
        ['3:tv:1396', 'Breaking Heat', 2008, 'show', 'https://image.tmdb.org/t/p/w185/bh.jpg', 'Seerr'],
    ], array_map(fn ($r) => [$r['key'], $r['title'], $r['year'], $r['kind'], $r['poster'], $r['server']], $results),
        'Silo\'s movies and shows (no episodes); Seerr\'s available ones (not pending, not unknown, no people)');
    same([], ext()->reportSearch($sources, 'h'), 'at least two letters');
    same(['3:tv:1396'], array_column(ext()->reportSearch($sources, 'breaking heat'), 'key'), 'a search with a space, encoded as Seerr wants it (%20, not +)');
});
test('reports: the ticket names the title as the library knows it, for staff, on the customer\'s subscription', function () {
    [$silo] = siloWithRequests('yes', 1);
    $silo->status = 'active';
    $silo->product->name = 'Silo Standard';
    $sources = reportSources([$silo, reportCustomer('yes', 3)]);
    $ticket = ext()->reportTicket($sources, ['pick' => '1:silo:series:heat-house', 'problem' => 'subtitles', 'season' => '2', 'episode' => '5', 'description' => "Danish subtitles are\r\nout of sync."]);
    same(1, $ticket['service_id'], 'on the Silo subscription');
    same('Problem: Heat House (2024) S2E5 – Subtitles', $ticket['subject'], 'subject');
    foreach (['Title: Heat House (2024), show', 'Where: Silo, catalog item series:heat-house', 'Season 2, episode 5', 'Problem: Subtitles (missing, wrong, out of sync)', 'Subscription: #1 Silo Standard', 'Media server user: customer1 (silo)', "Danish subtitles are\nout of sync."] as $line) {
        ok(str_contains($ticket['message'], $line), "message has \"$line\"");
    }
    $movie = ext()->reportTicket($sources, ['pick' => '3:movie:949', 'problem' => 'audio', 'season' => '9', 'description' => '']);
    same(['Problem: Heat (1995) – Sound', 3], [$movie['subject'], $movie['service_id']], 'a movie from Seerr: no season');
    ok(str_contains($movie['message'], 'Where: Seerr, TMDB movie 949') && str_contains($movie['message'], '(nothing)'), 'Seerr\'s ID for staff');
});
test('reports: refused for a title that isn\'t in the customer\'s libraries, an unknown problem or too much text', function () {
    [$silo] = siloWithRequests('yes', 1);
    $silo->status = 'active';
    $sources = reportSources([$silo]);
    foreach ([
        ['pick' => '99:silo:movie:heat-1995', 'problem' => 'audio'],      // another customer's subscription
        ['pick' => '1:movie:949', 'problem' => 'audio'],                  // Seerr title on a Silo subscription
        ['pick' => '1:silo:episode:heat-1', 'problem' => 'audio'],        // not a movie or show
        ['pick' => '1:silo:movie:gone', 'problem' => 'audio'],            // no longer in the catalog
        ['pick' => '1:silo:../../admin', 'problem' => 'audio'],
    ] as $input) {
        tellsCustomer(fn () => ext()->reportTicket($sources, $input), 'can\'t be found', json_encode($input));
    }
    tellsCustomer(fn () => ext()->reportTicket($sources, ['pick' => '1:silo:movie:heat-1995', 'problem' => 'drm']), 'Choose what the problem is', 'unknown problem');
    tellsCustomer(fn () => ext()->reportTicket($sources, ['pick' => '1:silo:movie:heat-1995', 'problem' => 'other', 'description' => str_repeat('x', 2001)]), '2000', 'too long');
});
test('reports: Silo posters come through Paymenter, with the key only for Silo\'s own address', function () {
    $client = new \Paymenter\Extensions\Servers\Wizarr\SiloClient($GLOBALS['STUB'] . '/silo', 'sa_full');
    same('image/jpeg', $client->poster('movie:heat-1995')['type'] ?? null, 'a poster');
    same(null, $client->poster('episode:missing'), 'none for an unknown item');
    same(null, $client->poster('../../x'), 'nothing for a strange ID');
});

/* ---------- the Requests tab ---------- */
test('Requests tab (Seerr): quota, discovery, search and a show\'s seasons, all as the customer', function () {
    [$service, $seerrUser] = seerrTabCustomer('10/30');
    ok($seerrUser > 1, 'the customer has a Seerr account: ' . $seerrUser);
    $data = ext()->requestsData(tabSource($service));
    same([['movies', 10, 10, 30], ['tv', 10, 10, 30]], array_map(fn ($p) => [$p['label'], $p['limit'], $p['remaining'], $p['days']], $data['quota']['parts']), 'movies and TV seasons, 10 per 30 days');
    same(['trending', 'popular_movies', 'popular_series', 'upcoming_movies'], array_column($data['rows'], 'key'), 'discovery rows');
    same([['Heat', 'available'], ['Breaking Heat', 'partial'], ['The Matrix', 'none'], ['Dragon Throne', 'none']],
        array_map(fn ($i) => [$i['title'], $i['state']], $data['rows'][0]['items']), 'with their state');
    same('https://image.tmdb.org/t/p/w300/heat.jpg', $data['rows'][0]['items'][0]['poster'], 'TMDB posters');
    $seerrCalls = array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], 'seerr:/discover') || str_starts_with($r['path'], 'seerr:/request'));
    ok($seerrCalls && !array_filter($seerrCalls, fn ($r) => ($r['as'] ?? 1) !== $seerrUser), 'every call as the customer (X-API-User)');

    $search = ext()->requestsData(tabSource($service), 'matrix');
    same([['The Matrix', 'movie', 603]], array_map(fn ($i) => [$i['title'], $i['type'], $i['tmdb']], $search['results']), 'search');
    $show = ext()->requestsData(tabSource($service), '', 1396)['show'];
    same(['Breaking Heat', 2008, 1396], [$show['title'], $show['year'], $show['tmdb']], 'the show');
    same([[1, 'available'], [2, 'none'], [3, 'none']], array_map(fn ($x) => [$x['number'], $x['state']], $show['seasons']), 'seasons, no specials, season 1 already there');
});
test('Requests tab (Seerr): a movie and seasons are requested as the customer, and show up under "My requests"', function () {
    [$service, $seerrUser] = seerrTabCustomer('10/30');
    $sources = [tabSource($service)];
    ext()->placeRequest($sources, $service->id, 'movie', 603);
    ext()->placeRequest($sources, $service->id, 'tv', 1396, ['2', '3', 'x']);
    $made = state()['seerr']['requests'];
    same([[$seerrUser, 'movie', 603, []], [$seerrUser, 'tv', 1396, [2, 3]]], array_map(fn ($r) => [$r['requestedBy'], $r['media']['mediaType'], $r['media']['tmdbId'], array_column($r['seasons'], 'seasonNumber')], $made), 'made by the customer');
    $data = ext()->requestsData(tabSource($service));
    same([['Breaking Heat', 'pending', [2, 3]], ['The Matrix', 'pending', []]], array_map(fn ($r) => [$r['title'], $r['status'], $r['seasons']], $data['mine']), 'my requests, newest first');
    same([9, 8], array_column($data['quota']['parts'], 'remaining'), 'the limit counts them: 1 movie, 2 seasons');
    tellsCustomer(fn () => ext()->placeRequest($sources, $service->id, 'movie', 603), 'already been requested', 'twice');
    tellsCustomer(fn () => ext()->placeRequest($sources, $service->id, 'tv', 1396, []), 'at least one season', 'no season');
    tellsCustomer(fn () => ext()->placeRequest($sources, 999, 'movie', 949), 'can\'t be requested', 'another customer\'s library');
});
test('Direct Requests: active subscribers spend one credit per missing episode and one per movie', function () use ($STUB) {
    $config = [
        'backend' => 'own', 'media_type' => 'jellyfin', 'request_refund_days' => 2,
        'sonarr_url' => $STUB . '/sonarr', 'sonarr_api_key' => 'arr-key',
        'radarr_url' => $STUB . '/radarr', 'radarr_api_key' => 'arr-key', 'radarr_request_root' => '/movies', 'radarr_request_profile' => 4,
    ];
    $ext = ext($config);
    $sub = service();
    $sub->product = (object) [
        'name' => 'Jellyfin Plus',
        'server' => (object) ['id' => 1, 'extension' => 'Wizarr', 'settings' => $config],
        'settings' => settings(['direct_arr_requests' => true]),
    ];
    Service::$all = [$sub];
    $sub->configs = ['requests' => '2/7'];
    $call = fn (string $name, ...$arguments) => (new ReflectionMethod(Wizarr::class, $name))->invoke($ext, ...$arguments);
    $sources = $call('directRequestSources', $sub->user);
    same([$sub->id], array_keys($sources), 'direct-only subscription appears');
    same([], $ext->requestsSources($sub->user), 'direct package does not use native sources');
    same([], $call('directRequestSources', (object) ['id' => 7]), 'another customer cannot use the subscription');
    $sub->status = 'suspended';
    same([], $call('directRequestSources', $sub->user), 'suspended subscriptions cannot request');
    $sub->status = 'active';
    $sub->configs['requests'] = 'no';
    same([], $call('directRequestSources', $sub->user), 'no request package means no access');
    $sub->configs['requests'] = '2/7';

    $plan = $sources[$sub->id]['plan'];
    $submit = fn (string $type, int $id, int $series = 0) => $call('placeDirectRequest', $sub, props($sub), $plan, $call('directArr', $type), $type, $id, $series);
    $rows = fn () => $call('directRecords', props($sub), $sub->user_id);
    $credits = fn ($type) => $call('directCredits', $rows(), $plan, $type, time());
    same('A Series', $call('directArr', 'episode')['client']->series('Series')[0]['title'], 'Sonarr searches its configured series');
    same('The Matrix', $call('directArr', 'movie')['client']->movies('matrix')[0]['title'], 'Radarr searches its movie catalog');
    tellsCustomer(fn () => $submit('episode', 3, 15), 'already been imported', 'imported episode is free');
    tellsCustomer(fn () => $submit('episode', 1, 99), 'no longer available', 'posted series must match the episode');
    $submit('episode', 1, 15);
    tellsCustomer(fn () => $submit('episode', 1, 15), 'already in My requests', 'repeat does not charge');
    $submit('episode', 2, 15);
    tellsCustomer(fn () => $submit('episode', 4, 15), 'no credits left', 'quota enforced');
    $submit('movie', 603);
    same([0, 1], [$credits('episode'), $credits('movie')], 'movie and episode quotas are independent');
    same(['/movies', 4], [state()['arr']['movies']['603']['rootFolderPath'], state()['arr']['movies']['603']['qualityProfileId']], 'uses admin Radarr settings');
    same([true, true, false], array_map(fn ($id) => state()['arr']['episodes'][$id]['monitored'], [1, 2, 4]), 'exactly the requested episodes are monitored');

    foreach ($rows() as $key => $row) {
        $row['due'] = time() - 1;
        $call('saveDirectRequest', $sub, $key, $row);
    }
    stub('/_test/arr', ['import' => 2, 'unavailable' => true]);
    $ext->reconcileSeerr([$sub]);
    same([0, 1], [$credits('episode'), $credits('movie')], 'outage cannot return credits');
    stub('/_test/arr', ['unavailable' => false]);
    $ext->reconcileSeerr([$sub]);
    $ext->reconcileSeerr([$sub]);
    same([1, 2], [$credits('episode'), $credits('movie')], 'pending requests return credits once and imported episode still costs one');
    $states = array_column($rows(), 'state');
    sort($states);
    same(['imported', 'returned', 'returned'], $states, 'history distinguishes imports from refunds');

    $future = time() + 3 * 86400;
    stub('/_test/arr', ['episode' => 4, 'air_date' => gmdate(DATE_ATOM, $future)]);
    $submit('episode', 4, 15);
    $episode = fn () => array_values(array_filter($rows(), fn ($row) => $row['type'] === 'episode' && $row['id'] === 4))[0];
    same($future + 2 * 86400, $episode()['due'], 'the wait starts on a future air date');
    $postponed = $future + 86400;
    stub('/_test/arr', ['episode' => 4, 'air_date' => gmdate(DATE_ATOM, $postponed)]);
    $ext->reconcileSeerr([$sub]);
    same($postponed + 2 * 86400, $episode()['due'], 'a later air date postpones the refund check');
});
test('Direct Requests: an interrupted Sonarr command retries the same reservation', function () use ($STUB) {
    $ext = ext(['backend' => 'own', 'media_type' => 'jellyfin', 'sonarr_url' => $STUB . '/sonarr', 'sonarr_api_key' => 'arr-key']);
    $sub = service();
    $call = fn (string $name, ...$arguments) => (new ReflectionMethod(Wizarr::class, $name))->invoke($ext, ...$arguments);
    $plan = ['limit' => 2, 'days' => 7];
    $arr = $call('directArr', 'episode');
    stub('/_test/arr', ['fail_command' => true]);
    same('Request queued. Paywarr will retry automatically.', $call('placeDirectRequest', $sub, props($sub), $plan, $arr, 'episode', 1, 15), 'interrupted write is saved');
    [$key] = array_keys($rows = $call('directRecords', props($sub), $sub->user_id));
    same(1, $call('directCredits', $rows, $plan, 'episode', time()), 'reservation counts while queued');
    stub('/_test/arr', ['fail_command' => false]);
    $call('refreshDirectRequest', $sub, $key, $rows[$key], $arr, time());
    same(['requested'], array_column($call('directRecords', props($sub), $sub->user_id), 'state'), 'retry updates the same reservation');
});
test('Request refunds: expired movie quota is returned once and stays in request history', function () {
    [$service] = seerrTabCustomer('10/30');
    $service->product->server->settings['request_refund_days'] = 14;
    $ext = ext(seerrSettings());
    $ext->placeRequest([tabSource($service)], $service->id, 'movie', 603);
    $ext->placeRequest([tabSource($service)], $service->id, 'movie', 5);
    $ext->syncSeerr($service, settings(), props($service), 'active');
    same([10, 10], array_column($ext->requestQuotaOf(tabSource($service))['parts'], 'limit'), 'no quota increase before the deadline');
    $data = $ext->requestsData(tabSource($service), view: 'mine');
    ok(str_contains($ext->requestsHtml($data), 'Refund check:'), 'deadline in the customer history');

    ageRequestRefunds($service, 15);
    // A failed request still counts in Seerr. Keep its history and restore only its movie credit.
    $requests = state()['seerr']['requests'];
    $requests[0]['status'] = 4;
    $requests[1]['status'] = 5;
    $requests[1]['media']['status'] = 5;
    stub('/_test/set', ['seerr' => ['requests' => $requests, 'request_detail_down' => true]]);
    $ext->reconcileSeerr([$service]);
    ok(str_contains(implode(' ', Log::$warnings), '503'), 'the hourly job records the outage and will retry');
    same([10, 10], array_column($ext->requestQuotaOf(tabSource($service))['parts'], 'limit'), 'no invented refund during an outage');
    stub('/_test/set', ['seerr' => ['request_detail_down' => false]]);
    $ext->reconcileSeerr([$service]);
    $data = $ext->requestsData(tabSource($service), view: 'mine');
    same([11, 10], array_column($data['quota']['parts'], 'limit'), 'only one movie credit');
    same([0, 1], array_column($data['mine'], 'returned'), 'the delivered film keeps its charge and native history is preserved');
    ok(str_contains($ext->requestsHtml($data), 'Credits returned: 1'), 'refund is visible');
    $writes = quotaPosts();
    $ext->syncSeerr($service, settings(), props($service), 'active');
    same($writes, quotaPosts(), 'retries do not inflate the quota or rewrite it');

    ageRequestRefunds($service, 31);
    $ext->syncSeerr($service, settings(), props($service), 'active');
    same([10, 10], array_column($ext->requestQuotaOf(tabSource($service))['parts'], 'limit'), 'the offset expires with the original quota period');
});
test('Request refunds: a series still airing waits, then returns its requested season units', function () {
    [$service] = seerrTabCustomer('10/30');
    $service->product->server->settings['request_refund_days'] = 7;
    $ext = ext(seerrSettings());
    $ext->placeRequest([tabSource($service)], $service->id, 'tv', 1396, [2, 3]);
    ageRequestRefunds($service, 8);
    stub('/_test/set', ['seerr' => ['episode_dates' => ['3' => [['airDate' => date('Y-m-d', time() + 86400)]]]]]);
    $ext->syncSeerr($service, settings(), props($service), 'active');
    same([10, 10], array_column($ext->requestQuotaOf(tabSource($service))['parts'], 'limit'), 'known future release defers the check');
    ageRequestRefunds($service, 20);
    stub('/_test/set', ['seerr' => ['episode_dates' => (object) []]]);
    $ext->syncSeerr($service, settings(), props($service), 'active');
    same([10, 12], array_column($ext->requestQuotaOf(tabSource($service))['parts'], 'limit'), 'only the two charged season units are returned');
    $requests = state()['seerr']['requests'];
    $requests[0]['status'] = 3;
    stub('/_test/set', ['seerr' => ['requests' => $requests]]);
    $ext->syncSeerr($service, settings(), props($service), 'active');
    same([10, 10], array_column($ext->requestQuotaOf(tabSource($service))['parts'], 'limit'), 'decline already releases the native usage');
});
test('Requests tab (Seerr): the customer\'s own limit decides', function () {
    [$service] = seerrTabCustomer('1/7');
    $sources = [tabSource($service)];
    ext()->placeRequest($sources, $service->id, 'movie', 603);
    tellsCustomer(fn () => ext()->placeRequest($sources, $service->id, 'tv', 1399), 'your limit is used', 'over the limit');
});
test('Paywarr Stats: requestQuotaOf() reads only the quota, on Silo and on Seerr', function () {
    [$service, $account] = siloWithRequests('10/30', 1);
    $service->status = 'active';
    stub('/_test/clear-requests');
    $quota = ext()->requestQuotaOf(ext()->requestsSources((object) ['id' => 1], [$service])[0]);
    same([['requests', 0, 10]], array_map(fn ($p) => [$p['label'], $p['used'], $p['limit']], $quota['parts']), 'Silo');
    ok(!array_filter(state()['requests'], fn ($r) => str_contains($r['path'], 'discover') || str_contains($r['path'], 'search')), 'no discovery or search');
    [$seerr] = seerrTabCustomer('10/30');
    same(['movies', 'tv'], array_column(ext()->requestQuotaOf(tabSource($seerr))['parts'], 'label'), 'Seerr');
    same(null, ext()->requestQuotaOf(['user' => null] + tabSource($seerr)), 'no user yet');
});
test('Requests tab (Silo): read with the key, and "Request in Silo" opens the title in Silo', function () {
    [$service, $account] = siloWithRequests('10/30', 1);
    $service->status = 'active';
    $source = ext()->requestsSources((object) ['id' => 1], [$service])[0];
    same(['silo', (int) $account], [$source['kind'], $source['user']], 'the Silo account');
    $data = ext()->requestsData($source);
    same([['requests', 10, 10, 30]], array_map(fn ($p) => [$p['label'], $p['limit'], $p['remaining'], $p['days']], $data['quota']['parts']), 'Silo\'s own limit');
    same(['trending_movies', 'trending_series', 'popular_movies', 'popular_series', 'upcoming_movies'], array_column($data['rows'], 'key'), 'Silo\'s rows');
    same([['Heat', 'available'], ['The Matrix', 'none']], array_map(fn ($i) => [$i['title'], $i['state']], $data['rows'][0]['items']), 'states');

    $html = ext()->requestsHtml($data + ['libraries' => []], '/paywarr/requests', 'TOKEN');
    ok(str_contains($html, 'href="https://watch.example.com/title/movie/603"') && str_contains($html, 'Request in Silo'), 'a movie opens in Silo');
    ok(!str_contains($html, 'href="https://watch.example.com/title/movie/949"'), 'not one that is available');
    ok(!str_contains($html, 'name="tmdb"'), 'no request form on Silo');
    same(null, ext()->requestsData($source, '', 1399)['show'], 'no season page on Silo: seasons are chosen in Silo');
    tellsCustomer(fn () => ext()->placeRequest([$source], $service->id, 'movie', 603), 'can\'t be requested', 'a request posted anyway is refused');
    same([], siloState()['media_requests'], 'nothing requested in Silo');
    same([], siloState()['sessions'], 'and no sign-in as the account');
    $series = ext()->requestsHtml(['rows' => [['key' => 'trending_series', 'items' => [['type' => 'tv', 'tmdb' => 1399, 'title' => 'Dragon Throne', 'year' => 2011, 'poster' => null, 'state' => 'partial']]]]] + $data + ['libraries' => []]);
    ok(str_contains($series, 'href="https://watch.example.com/title/series/1399"'), 'a partly available show opens in Silo too');
});
test('top bar: "Open Silo" once the customer has a user, not before; Danish too', function () {
    global $STUB;
    $pending = service(30);
    $pending->status = 'active';
    $pending->product = (object) ['server' => (object) ['id' => 9, 'extension' => 'Wizarr', 'settings' => ['backend' => 'silo', 'host' => $STUB . '/silo', 'public_url' => 'https://watch.example.com', 'api_key' => 'sa_full']], 'settings' => siloSettings()];
    silo()->createServer($pending, siloSettings(), props($pending));
    same(null, ext()->navWatchLink((object) ['id' => 1], [$pending]), 'invitation not used yet: no link (not "Create your user")');

    [$service] = siloWithRequests('', 31);
    $service->status = 'active';
    same(['label' => 'Open Silo', 'url' => 'https://watch.example.com'], ext()->navWatchLink((object) ['id' => 1], [$pending, $service]), 'the first subscription with a user');
    same('Åbn Silo', inLocale('da', fn () => ext()->navWatchLink((object) ['id' => 1], [$service]))['label'], 'Danish');
    $service->status = 'suspended';
    same(null, ext()->navWatchLink((object) ['id' => 1], [$service]), 'not while suspended');
});
test('Requests tab: not ready before the customer has a user, and "every active customer" gives everyone requests', function () {
    $service = reportCustomer('', 70);
    same([], ext()->requestsSources((object) ['id' => 1], [$service]), 'no requests bought: no tab');
    $service->product->server->settings['requests_page_for'] = 'all';
    $source = ext()->requestsSources((object) ['id' => 1], [$service]);
    same([1, null], [count($source), $source[0]['user']], 'everyone: the tab, but no Seerr account before a user exists');
    same(false, ext()->requestsData($source[0])['ready'], 'not ready yet');
    ok(str_contains(ext()->requestsHtml(ext()->requestsData($source[0]) + ['libraries' => []]), 'being set up'), 'says so');
});
test('Requests tab: the page shows it all, escapes what it prints, offers "Buy more" when used up, and speaks Danish', function () {
    [$service] = seerrTabCustomer('1/7');
    $service->product->server->settings['more_requests_url'] = 'https://shop.example.com/extra';
    ext()->placeRequest([tabSource($service)], $service->id, 'movie', 603);
    $data = ext()->requestsData(tabSource($service)) + ['libraries' => []];
    $html = ext()->requestsHtml($data, '/paywarr/requests', 'TOKEN');
    foreach (['Requests', '0</b> of 1 movies left', 'Buy more requests', 'https://shop.example.com/extra', 'Trending', 'My requests', 'The Matrix', 'Available'] as $needle) {
        ok(str_contains($html, $needle), "shows \"$needle\"");
    }
    $seasons = ext()->requestsHtml(ext()->requestsData(tabSource($service), '', 1399) + ['libraries' => []], '/paywarr/requests', 'TOKEN');
    ok(str_contains($seasons, 'name="_token" value="TOKEN"') && str_contains($seasons, 'name="seasons[]" value="2"'), 'the seasons form, with the CSRF token');
    $data['rows'][0]['items'][0]['title'] = '<script>x</script>';
    ok(!str_contains(ext()->requestsHtml($data), '<script>x'), 'escaped');
    ok(str_contains(inLocale('da', fn () => ext()->requestsHtml($data)), 'Mine anmodninger'), 'Danish');
});
test('Requests tab: finding titles and tracking requests load only what their view needs', function () {
    [$service] = seerrTabCustomer('10/30');
    $source = tabSource($service);
    ext()->placeRequest([$source], $service->id, 'movie', 603);
    stub('/_test/clear-requests');
    $browse = ext()->requestsData($source, view: 'browse');
    ok($browse['rows'] && !$browse['mine'], 'catalog without request history');
    ok(!in_array('seerr:/request', array_column(state()['requests'], 'path'), true), 'browsing never asks Seerr for history');
    $html = ext()->requestsHtml($browse);
    ok(str_contains($html, 'view=mine">My requests') && !str_contains($html, 'id="mine"'), 'tracking has its own link');

    stub('/_test/clear-requests');
    $mine = ext()->requestsData($source, 'matrix', 1399, 'mine');
    same(['The Matrix'], array_column($mine['mine'], 'title'), 'only the customer’s history');
    same(['seerr:/user/' . $source['user'] . '/quota', 'seerr:/request'], array_values(array_filter(array_column(state()['requests'], 'path'),
        fn (string $path) => !str_starts_with($path, 'seerr:/movie/'))), 'tracking fetches quota and history without discovery, search or seasons');
    $html = ext()->requestsHtml($mine);
    ok(str_contains($html, 'id="mine"') && !str_contains($html, 'role="search"'), 'history has a dedicated view');
    $returned = array_replace($mine['mine'][0], ['title' => 'Returned movie', 'returned' => 1]);
    $mine['mine'][] = $returned;
    $mine['history_filter'] = 'returned';
    $html = ext()->requestsHtml($mine);
    ok(str_contains($html, 'status=returned') && str_contains($html, 'Returned movie'), 'refund filter shows returned requests');
    ok(!str_contains($html, 'The Matrix'), 'other statuses stay out of the selected history');
});

/* ---------- extra requests: a top-up product ---------- */
test('extra requests: a top-up adds to the package for its period, times the quantity, once', function () {
    [$service, $account] = siloWithRequests('10/30', 1);
    $service->status = 'active';
    $topUp = topUpService(80, 2);
    $now = time();
    same(10, silo()->applyTopUp($topUp, $topUp->product->settings, [$service, $topUp], $now), '2 x 5');
    same(['custom', 20, 30], array_slice(siloLimit($account), 1), 'the limit in Silo: 10 + 10 for 30 days');
    $until = strtotime((string) $topUp->propertyArray()['topup_until']);
    ok(abs($until - ($now + 30 * 86400)) < 5, 'until the package\'s period from now');
    ok(str_contains(json_encode(labels(silo()->getActions($topUp, $topUp->product->settings, props($topUp)))), 'Added to subscription #1'), 'the top-up\'s client area says where');
    \App\Models\Service::$all = [$service, $topUp];
    same(['invite_url' => '', 'invite_code' => '', 'invite_valid_for' => '', 'login_url' => '', 'extra_requests' => 10], silo()->createServer($topUp, $topUp->product->settings, props($topUp)), 'run again: nothing more, no invitation');
    same(20, siloLimit($account)[2], 'still 20');
    same(1, count(json_decode($service->propertyArray()['extra_requests'], true)), 'one entry');
});
test('extra requests: they expire after the period, and come off again when refunded', function () {
    [$service, $account] = siloWithRequests('10/30', 1);
    $service->status = 'active';
    $topUp = topUpService(81);
    silo()->applyTopUp($topUp, $topUp->product->settings, [$service, $topUp]);
    same(15, siloLimit($account)[2], 'added');
    // 31 days later the hourly run finds the entry expired.
    $list = json_decode($service->propertyArray()['extra_requests'], true);
    $list[0]['until'] = time() - 60;
    $service->properties()->updateOrCreate(['key' => 'extra_requests'], ['name' => 'Extra requests', 'value' => json_encode($list)]);
    $service->unsetRelation('properties');
    $service->loadedProperties = null;
    ext()->reconcileSeerr([$service]);
    same(10, siloLimit($account)[2], 'back to the package');

    $again = topUpService(82);
    silo()->applyTopUp($again, $again->product->settings, [$service, $again]);
    same(15, siloLimit($account)[2], 'a new one');
    \App\Models\Service::$all = [$service, $again];
    silo()->suspendServer($again, $again->product->settings, props($again)); // refunded
    same(10, siloLimit($account)[2], 'refunded: off again');
});
test('extra requests as a gift (Christmas calendar): added for the days given; none without a package with a limit', function () {
    [$service, $account] = siloWithRequests('10/30', 1);
    $service->status = 'active';
    $now = time();
    same(1, silo()->giftExtraRequests(7, 3, 5, [$service], $now)?->id, 'to the package');
    same(13, siloLimit($account)[2], '10 + 3 in Silo');
    $list = json_decode($service->propertyArray()['extra_requests'], true);
    same([3, $now + 5 * 86400], [$list[0]['n'], $list[0]['until']], 'for 5 days');
    silo()->giftExtraRequests(7, 2, 5, [$service], $now);
    same(15, siloLimit($account)[2], 'a second gift adds up');
    [$unlimited] = siloWithRequests('unlimited', 2);
    $unlimited->status = 'active';
    same(null, silo()->giftExtraRequests(7, 3, 5, [$unlimited]), 'unlimited: nothing to add to');
    same(null, silo()->giftExtraRequests(7, 0, 5, [$service]), 'zero: nothing');
});
test('extra requests: only on top of a package with a limit, refused at checkout otherwise', function () {
    [$unlimited] = siloWithRequests('unlimited', 1);
    $unlimited->status = 'active';
    $topUp = topUpService(83);
    same(null, silo()->topUpTarget($topUp, [$unlimited, $topUp]), 'unlimited can\'t grow');
    tellsCustomer(fn () => silo()->applyTopUp($topUp, $topUp->product->settings, [$unlimited, $topUp]), 'You need one first', 'refused');
    [$limited] = siloWithRequests('5', 2);
    $limited->status = 'active';
    same(2, silo()->topUpTarget($topUp, [$unlimited, $topUp, $limited])->id, 'the one with a limit');
});
