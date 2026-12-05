<?php

/**
 * Media servers: Jellyfin and Emby, Silo, Paywarr's own invitations, Plex, Tracearr, outages.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;

test('Plex: paying after a suspension sends a new invitation, because Plex cannot re-enable', function () {
    $plex = settings(['server_ids' => ['2'], 'library_ids' => ['20'], 'login_url' => 'https://app.plex.tv']);
    $service = subscribed($plex);
    $firstCode = grantProp($service, 'wizarr_invite_code');

    ext()->suspendServer($service, $plex, $service->propertyArray());
    same(true, state()['users'][0]['plex_share_removed'], 'share removed');

    ext()->unsuspendServer($service, $plex, $service->propertyArray());
    $state = state();
    same(0, count($state['users']), 'stale user record removed');
    same(1, count($state['invitations']), 'old invitation replaced');
    ok($state['invitations'][0]['code'] !== $firstCode, 'new code');
    same(false, $state['invitations'][0]['unlimited'], 'still single-use');

    same(1, count(NotificationHelper::$sent), 'customer is mailed the new link');
    same('mette@example.com', NotificationHelper::$sent[0]['email'], 'to the customer');
    same('https://join.example.com/j/' . $state['invitations'][0]['code'], NotificationHelper::$sent[0]['data']['invite_url'], 'with the new link');
});
test('Plex has no reset button, and the handler refuses politely', function () {
    $plex = settings(['server_ids' => ['2'], 'library_ids' => ['20']]);
    $service = subscribed($plex);

    $actions = ext()->getActions($service, $plex, $service->propertyArray());
    same(['text:Status=Active', 'text:Username=mette', 'button:Open the media library'], labels($actions), 'no reset button');

    tellsCustomer(fn () => ext()->resetPassword($service, $plex, $service->propertyArray()), 'Contact us', 'refused');
    same([], resetTokens(), 'no useless link created');
});

/* ---------- Jellyfin, Emby or both: one invitation per server ---------- */
test('media: the customer picks Jellyfin, Emby or both, and gets one invitation per server', function () {
    $cases = ['jellyfin' => ['Jellyfin'], 'emby' => ['Emby'], 'both' => ['Jellyfin', 'Emby'], 'jellyfin,emby' => ['Jellyfin', 'Emby'], '4' => ['Emby'], '' => ['Jellyfin', 'Emby']];
    $id = 1;
    foreach ($cases as $choice => $servers) {
        $service = chosen((string) $choice, $id++);
        $data = ext()->createServer($service, mediaSettings(), props($service));
        same($servers, array_column($data['invites'], 'server'), "choice \"$choice\"");
    }
    foreach (state()['invitations'] as $invitation) {
        same(1, count($invitation['server_ids']), 'every invitation is for one server');
        same($invitation['server_ids'] === [4] ? [40] : [10], $invitation['library_ids'], 'with that server\'s own libraries');
    }
});
test('media: a choice that matches no server on the product is refused with the reason', function () {
    $service = chosen('plex');
    throws(fn () => ext()->createServer($service, mediaSettings(), props($service)), 'matches none', 'refused');
    same(0, count(state()['invitations']), 'nothing created');
});
test('media: the mail has every link: {{ $invites }}, {{ $invite_urls }} and the first as {{ $invite_url }}', function () {
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    same(2, count($data['invites']), 'two links');
    same($data['invites'][0]['url'], $data['invite_url'], 'invite_url is the first');
    ok(preg_match('#^Jellyfin: https://join\.example\.com/j/\w+\nEmby: https://join\.example\.com/j/\w+$#', $data['invite_urls']) === 1, 'invite_urls: ' . $data['invite_urls']);
    same('7 days', $data['invite_valid_for'], 'validity as before');
});
test('media: the client area shows each server\'s link, then a reset button per server', function () {
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    same([
        'text:Jellyfin=Waiting for you to create your user', 'button:Create your user on Jellyfin', 'button:Problems? Get a new link for Jellyfin',
        'text:Emby=Waiting for you to create your user', 'button:Create your user on Emby', 'button:Problems? Get a new link for Emby',
    ], labels(ext()->getActions($service, mediaSettings(), props($service))), 'both waiting');

    redeem($data['invites'][0]['code'], 'mette');
    same([
        'text:Status=Active', 'text:Emby=Waiting for you to create your user', 'button:Create your user on Emby', 'button:Problems? Get a new link for Emby',
        'text:Username=mette', 'button:Reset password on Jellyfin', 'button:Open Jellyfin',
    ], labels(ext()->getActions($service, mediaSettings(), props($service))), 'Jellyfin done, Emby waiting');

    redeem($data['invites'][1]['code'], 'mette');
    $actions = ext()->getActions($service, mediaSettings(), props($service));
    same([
        'text:Status=Active', 'text:Username=mette', 'button:Reset password on Jellyfin', 'button:Reset password on Emby', 'button:Open Jellyfin', 'button:Open Emby',
    ], labels($actions), 'both done');
    same(['https://jellyfin.example.com', 'https://emby.example.com'], array_column(array_filter($actions, fn ($a) => str_starts_with($a['label'] ?? '', 'Open ')), 'url'), 'each to its own server');
    same(['resetPassword1', 'resetPassword2'], array_values(array_filter(array_column(array_filter($actions, fn ($a) => $a['type'] === 'button'), 'function'))), 'numbered buttons');
    same(['view', 'overview', 'overviewView'], [$actions[0]['type'], $actions[0]['name'], $actions[0]['function']], 'the Overview tab, first');
    $service->status = 'active';
    $service->product->server->extension = 'Wizarr';
    same([['label' => 'Open Jellyfin', 'url' => 'https://jellyfin.example.com'], ['label' => 'Open Emby', 'url' => 'https://emby.example.com']],
        ext()->navWatchLinks((object) ['id' => 1], [$service]), 'the top bar: one link per server the customer has');

    ext()->resetPassword2($service, mediaSettings(), props($service));
    same(userOn(4)['id'], resetTokens()[0]['user_id'], 'button 2 resets the Emby user');
});
test('media: an Emby customer\'s "Open" button goes to Emby, never to the product\'s Jellyfin address', function () {
    $service = chosen('emby');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invite_code'], 'mette');
    $actions = ext()->getActions($service, mediaSettings(), props($service));
    $open = array_values(array_filter($actions, fn ($a) => ($a['url'] ?? '') !== '' && ($a['target'] ?? '') === '_blank'));
    same(['https://emby.example.com'], array_column($open, 'url'), 'Emby\'s own address');
});
test('media: once the users exist, page views make no calls to Wizarr, with one server or two', function () {
    foreach (['emby', 'both'] as $i => $choice) {
        $service = chosen($choice, 20 + $i);
        $data = ext()->createServer($service, mediaSettings(), props($service));
        foreach ($data['invites'] as $invite) {
            redeem($invite['code'], "user$i");
        }
        ext()->getActions($service, mediaSettings(), props($service)); // records the users

        stub('/_test/clear-requests');
        ext()->getActions($service, mediaSettings(), props($service));
        same([], array_column(state()['requests'], 'path'), "no calls ($choice)");
    }
});
test('media: a server without an address in Wizarr gets no "Open" button, rather than the wrong one', function () {
    stub('/_test/set', ['servers' => [4 => ['external_url' => '']]]);
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    foreach ($data['invites'] as $invite) {
        redeem($invite['code'], 'mette');
    }
    $labels = labels(ext()->getActions($service, mediaSettings(), props($service)));
    ok(in_array('button:Open Jellyfin', $labels, true) && !in_array('button:Open Emby', $labels, true), json_encode($labels));
});
test('media: an address added in Wizarr later shows up, with https:// added when it is missing', function () {
    stub('/_test/set', ['servers' => [4 => ['external_url' => '']]]);
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    foreach ($data['invites'] as $invite) {
        redeem($invite['code'], 'mette');
    }
    $open = fn (array $config = []) => array_column(array_filter(ext($config)->getActions($service, mediaSettings(), props($service)), fn ($a) => str_starts_with($a['label'] ?? '', 'Open ')), 'url', 'label');
    same(['Open Jellyfin' => 'https://jellyfin.example.com'], $open(), 'no Emby address yet');

    stub('/_test/set', ['servers' => [4 => ['external_url' => 'emby.example.net']]]);
    same(['Open Jellyfin' => 'https://jellyfin.example.com'], $open(), 'kept for a while, so page views don\'t ask Wizarr');
    \Illuminate\Support\Facades\Cache::$store = []; // ten minutes later
    same(['Open Jellyfin' => 'https://jellyfin.example.com', 'Open Emby' => 'https://emby.example.net'], $open(), 'then it is there, as a full address');

    \Illuminate\Support\Facades\Cache::$store = [];
    same(['Open Jellyfin' => 'https://jellyfin.example.com', 'Open Emby' => 'https://emby.example.net'], $open(['host' => 'http://127.0.0.1:1']), 'Wizarr down: the last addresses seen');
});
test('media: an expired Emby link is renewed on its own; Jellyfin is untouched', function () {
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invites'][0]['code'], 'mette');
    stub('/_test/expire', ['code' => $data['invites'][1]['code']]);

    $actions = ext()->getActions($service, mediaSettings(), props($service));
    ok(in_array('text:Emby=Your invitation link has expired', labels($actions), true), json_encode(labels($actions)));
    same(['renewInvitation2'], array_values(array_filter(array_column($actions, 'function'), fn ($f) => str_starts_with($f, 'renew'))), 'its own button');

    $url = ext()->renewInvitation2($service, mediaSettings(), props($service));
    $fresh = array_values(array_filter(state()['invitations'], fn ($i) => str_ends_with($url, $i['code'])));
    same([[4]], array_column($fresh, 'server_ids'), 'new link for Emby');
    ok(userOn(1) !== null, 'Jellyfin user still there');
});
test('media: Emby works like Jellyfin: paused when overdue, the same user back when paid, password reset', function () {
    $service = chosen('emby');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invite_code'], 'mette');
    ext()->getActions($service, mediaSettings(), props($service));
    $id = userOn(4)['id'];

    ext()->suspendServer($service, mediaSettings(), props($service));
    same(true, userOn(4)['is_disabled'], 'paused');
    ext()->unsuspendServer($service, mediaSettings(), props($service));
    same([false, $id], [userOn(4)['is_disabled'], userOn(4)['id']], 'same user, on again');

    ext()->resetPassword($service, mediaSettings(), props($service));
    same($id, resetTokens()[0]['user_id'], 'password reset');
});
test('media: overdue with both: users paused, an unused link withdrawn; paid: back on, and that link sent again', function () {
    \App\Helpers\NotificationHelper::$sent = [];
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invites'][0]['code'], 'mette');
    ext()->getActions($service, mediaSettings(), props($service));

    ext()->suspendServer($service, mediaSettings(), props($service));
    same(true, userOn(1)['is_disabled'], 'Jellyfin paused');
    same(0, count(array_filter(state()['invitations'], fn ($i) => $i['server_ids'] === [4])), 'unused Emby link withdrawn');

    ext()->unsuspendServer($service, mediaSettings(), props($service));
    same(false, userOn(1)['is_disabled'], 'Jellyfin back on');
    same(1, count(array_filter(state()['invitations'], fn ($i) => $i['server_ids'] === [4])), 'a new Emby link');
    same(1, count(\App\Helpers\NotificationHelper::$sent), 'mailed');
    same(['Emby'], array_column(\App\Helpers\NotificationHelper::$sent[0]['data']['invites'], 'server'), 'with the Emby link');
});
test('media: switching later: adding Emby sends its link, dropping Jellyfin removes that user', function () {
    \App\Helpers\NotificationHelper::$sent = [];
    $service = chosen('jellyfin');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invite_code'], 'mette');
    ext()->getActions($service, mediaSettings(), props($service));

    $service->configs = [Wizarr::MEDIA_OPTION => 'both'];
    ext()->upgradeServer($service, mediaSettings(), props($service));
    same(1, count(array_filter(state()['invitations'], fn ($i) => $i['server_ids'] === [4])), 'Emby invitation');
    same(['Emby'], array_column(\App\Helpers\NotificationHelper::$sent[0]['data']['invites'] ?? [], 'server'), 'mailed');
    ok(userOn(1) !== null && !userOn(1)['is_disabled'], 'Jellyfin untouched');

    $service->configs = [Wizarr::MEDIA_OPTION => 'emby'];
    ext()->upgradeServer($service, mediaSettings(), props($service));
    same(null, userOn(1), 'Jellyfin user removed');
    same(['4'], ext()->grantKeys(props($service)), 'only Emby left');
    same(1, count(state()['invitations']), 'the Emby link is kept');
});
test('media: a pre-1.11 subscription can add Emby; its Jellyfin user stays where it is', function () {
    $service = legacySubscription(settings());
    $service->configs = [Wizarr::MEDIA_OPTION => 'both'];
    ext()->upgradeServer($service, mediaSettings(), props($service));

    same(['', '4'], ext()->grantKeys(props($service)), 'old grant kept, Emby added');
    same(2, count(state()['invitations']), 'one new invitation');
    ok(userOn(1) !== null, 'Jellyfin user kept');
    same('1:mette:jellyfin', $service->propertyArray()['wizarr_users'] ?? null, 'still recorded the old way');
});
test('media: Emby added to the product later is not handed out for free', function () {
    // Bought when the product only had Jellyfin; no choice made.
    $service = chosen('');
    $data = ext()->createServer($service, settings(), props($service));
    redeem($data['invite_code'], 'mette');
    ext()->getActions($service, settings(), props($service));
    // An old subscription: one invitation, no record of its servers.
    $old = legacySubscription(settings(), 'ole', 2);

    foreach ([$service, $old] as $s) {
        ext()->suspendServer($s, mediaSettings(), props($s));
        ext()->unsuspendServer($s, mediaSettings(), props($s));
        ext()->upgradeServer($s, mediaSettings(), props($s));
    }
    // ... and one that is only upgraded (e.g. adds Seerr), never suspended.
    $other = legacySubscription(settings(), 'kim', 3);
    ext()->upgradeServer($other, mediaSettings(), props($other));
    same(0, count(array_filter(state()['invitations'], fn ($i) => in_array(4, $i['server_ids'], true))), 'no Emby invitation for either');
});
test('media: a pre-1.11 link withdrawn when overdue comes back for the same server only', function () {
    // Never redeemed, overdue, and the product has Emby by the time they pay.
    global $STUB;
    $invitation = (new \Paymenter\Extensions\Servers\Wizarr\StubClient($STUB . '/', 'stub-key'))->createInvitation(['server_ids' => [1], 'duration' => 'unlimited', 'unlimited' => false]);
    $service = service(3);
    foreach (['wizarr_invitation_id' => (string) $invitation['id'], 'wizarr_invite_code' => $invitation['code'], 'wizarr_invite_url' => 'https://join.example.com/j/' . $invitation['code']] as $key => $value) {
        $service->properties()->updateOrCreate(['key' => $key], ['name' => $key, 'value' => $value]);
    }

    ext()->suspendServer($service, mediaSettings(), props($service));
    ext()->unsuspendServer($service, mediaSettings(), props($service));
    same([[1]], array_column(state()['invitations'], 'server_ids'), 'a new Jellyfin link, no Emby');
});
test('media: the banner shows the first server still waiting, and moves on when it is used', function () {
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    $state = ext()->bannerState($service, props($service));
    same(['ready', 'Jellyfin', $data['invites'][0]['url']], [$state['state'], $state['server'] ?? null, $state['inviteUrl']], 'Jellyfin first');
    ok(str_contains(ext()->bannerHtml($state), 'Create your user on Jellyfin'), 'button names the server');

    redeem($data['invites'][0]['code'], 'mette');
    $live = ext()->liveBannerState($service, props($service));
    same(['ready', 'Emby', $data['invites'][1]['url']], [$live['state'], $live['server'] ?? null, $live['inviteUrl']], 'then Emby');

    redeem($data['invites'][1]['code'], 'mette');
    same('done', ext()->liveBannerState($service, props($service))['state'], 'then done');
});
test('media: cancelling removes the users and links on every server', function () {
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invites'][0]['code'], 'mette');
    ext()->getActions($service, mediaSettings(), props($service));

    ext()->terminateServer($service, mediaSettings(), props($service));
    same([0, 0], [count(state()['users']), count(state()['invitations'])], 'nothing left in Wizarr');
    same([], ext()->grantKeys(props($service)), 'nothing left on the service');
});
test('media: Seerr connected to Emby imports the customer\'s Emby user', function () {
    stub('/_test/set', ['seerr' => ['media' => 'emby']]);
    $service = chosen('both');
    $data = ext()->createServer($service, mediaSettings(), props($service));
    redeem($data['invites'][0]['code'], 'jellyuser');
    redeem($data['invites'][1]['code'], 'embyuser');
    ext()->getActions($service, mediaSettings(), props($service));

    ext(seerrSettings())->syncSeerr($service, mediaSettings(['seerr_included' => true]), props($service), 'active');
    same(['jf-owner', 'jf-embyuser'], array_column(seerrUsers(), 'jellyfinUserId'), 'the Emby user, the one Seerr knows');
});
test('media: a trial on both servers hands both users to the subscription bought after it', function () {
    $trial = chosen('both');
    $trial->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => mediaSettings(['trial_days' => '7'])];
    $data = ext()->createServer($trial, mediaSettings(['trial_days' => '7']), props($trial));
    redeem($data['invites'][0]['code'], 'mette');
    redeem($data['invites'][1]['code'], 'mette');
    $trial->user->serviceList[] = $trial;
    ext()->getActions($trial, mediaSettings(['trial_days' => '7']), props($trial));

    $paid = new Service(99, $trial->user);
    $paid->configs = [Wizarr::MEDIA_OPTION => 'both'];
    $paid->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => mediaSettings()];
    $before = count(state()['invitations']);
    ext()->createServer($paid, mediaSettings(), props($paid));

    same($before, count(state()['invitations']), 'no new invitation');
    same(['1', '4'], ext()->grantKeys(props($paid)), 'both servers moved over');
    $left = array_filter($trial->propertyArray(), fn ($key) => str_starts_with($key, 'wizarr_users'), ARRAY_FILTER_USE_KEY);
    same([], $left, 'the trial lets go of the users');
    same([false, false], [userOn(1)['is_disabled'], userOn(4)['is_disabled']], 'both on');
});

/* ---------- outages ---------- */
test('a short Wizarr outage is retried for calls that are safe to repeat', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['fail_next' => 2]);

    ext()->suspendServer($service, settings(), $service->propertyArray());
    same(true, state()['users'][0]['is_disabled'], 'suspended despite two 503s');
});
test('creating an invitation is never retried', function () {
    stub('/_test/set', ['fail_next' => 1]);
    // No libraries chosen: the invitation is the first call to Wizarr.
    throws(fn () => ext()->createServer(service(), settings(['library_ids' => '']), []), '503', 'surfaces the failure');

    $posts = array_filter(state()['requests'], fn ($r) => $r['method'] === 'POST' && $r['path'] === '/api/invitations');
    same(1, count($posts), 'exactly one attempt');
    same(0, count(state()['invitations']), 'nothing created');
});
test('a longer outage fails the suspension loudly instead of pretending it worked', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['fail_next' => 10]);

    throws(fn () => ext()->suspendServer($service, settings(), $service->propertyArray()), '503', 'suspend throws');
    stub('/_test/set', ['fail_next' => 0]);
    same(false, state()['users'][0]['is_disabled'], 'user untouched');
});

/* ---------- Silo, directly, without Wizarr ---------- */
test('Silo: testConfig checks the key, and explains a key with only admin:users', function () {
    same(true, silo()->testConfig(), 'full key');
    ok(str_contains((string) silo(['api_key' => 'sa_wrong'])->testConfig(), 'rejected the API key'), 'wrong key');
    ok(str_contains((string) silo(['api_key' => 'sa_users_only'])->testConfig(), 'full access'), 'scoped key: ' . silo(['api_key' => 'sa_users_only'])->testConfig());
});
test('Silo: the product page lists Silo and its libraries', function () {
    $fields = array_column(silo()->getProductConfig(), null, 'name');
    same([['value' => '1', 'label' => 'Silo (silo)']], $fields['server_ids']['options'], 'one server: Silo');
    same(['Silo: Movies', 'Silo: Shows'], array_column($fields['library_ids']['options'], 'label'), 'its libraries');
    ok(!isset($fields['additional_server_ids']), 'one configured server has no additional server picker');
});
test('Silo: first payment makes one link invitation for an ordinary account, with the chosen libraries', function () {
    $service = service();
    $data = silo()->createServer($service, siloSettings(), $service->propertyArray());

    $create = array_values(array_filter(siloState()['requests'], fn ($r) => $r['method'] === 'POST'));
    same([['delivery' => 'link', 'role' => 'user', 'note' => 'Paymenter', 'library_ids' => ['1']]], array_column($create, 'body'), 'exactly what Silo accepts');
    ok(str_starts_with($data['invite_url'], 'https://silo.example.com/invite#'), 'Silo\'s own link: ' . $data['invite_url']);
    same('', $data['invite_valid_for'], 'the mail must not claim that Silo uses the product expiry');
    same($data['invite_url'], grantProp($service, 'wizarr_invite_url'), 'link stored, as Silo never shows it again');

    $actions = silo()->getActions($service, siloSettings(), $service->propertyArray());
    same(['text:Status=Waiting for you to create your user', 'button:Create your user', 'button:Problems? Get a new link'], labels($actions), 'waiting');
    same($data['invite_url'], acts($actions)[1]['url'], 'the button opens the stored link');
});
test('Silo: once the account exists the client area shows it, with reset and "Open"', function () {
    [$service, $account] = siloSubscribed();
    $actions = silo()->getActions($service, siloSettings(), $service->propertyArray());
    same(['text:Status=Active', 'text:Username=mette', 'button:Reset password', 'button:Open the media library'], labels($actions), 'active');
    same('https://watch.example.com', array_slice(acts($actions), -1)[0]['url'], 'Open goes to Silo\'s public address');
    same($account . ':mette:silo', grantProp($service, 'wizarr_users'), 'the account recorded');
    same($account . ':' . $account, grantProp($service, 'wizarr_user_ids'), 'Silo\'s own ID is its account ID');

    $url = silo()->resetPassword($service, siloSettings(), $service->propertyArray());
    ok(str_starts_with($url, 'https://silo.example.com/reset-password#'), 'Silo\'s reset link: ' . $url);
});
test('Silo: overdue disables the same account, paid again enables it; both with Silo\'s edit guard', function () {
    [$service, $account] = siloSubscribed();
    silo()->suspendServer($service, siloSettings(), $service->propertyArray());
    same(false, siloAccount($account)['enabled'], 'disabled, not deleted');

    silo()->unsuspendServer($service, siloSettings(), $service->propertyArray());
    same(true, siloAccount($account)['enabled'], 'the same account back');
    same(1, count(siloState()['invitations']), 'no new invitation');
    same([], NotificationHelper::$sent, 'no new mail');
    $writes = array_filter(siloState()['requests'], fn ($r) => $r['method'] === 'PUT');
    ok(count($writes) === 2 && !array_filter($writes, fn ($r) => !$r['if_match']), 'every change sent If-Match');
});
test('Silo: a change made by someone else in between is read again, not overwritten blindly', function () {
    [$service, $account] = siloSubscribed();
    // The account changes between Paywarr reading and writing it, once.
    stub('/_test/silo-stale', ['times' => 1]);
    silo()->suspendServer($service, siloSettings(), $service->propertyArray());
    same(false, siloAccount($account)['enabled'], 'disabled after reading it again');
    same(2, count(array_filter(siloState()['requests'], fn ($r) => $r['method'] === 'PUT')), 'the first write was refused (412), the second went through');

    // Changed again and again: Paywarr gives up instead of looping.
    stub('/_test/silo-stale', ['times' => 5]);
    $e = tryHook(fn () => silo()->unsuspendServer($service, siloSettings(), $service->propertyArray()));
    ok($e !== null && str_contains($e->getMessage(), '412'), 'reported: ' . ($e ? $e->getMessage() : 'nothing thrown'));
});
test('Silo: an unused link is revoked at suspension, and payment brings a new one by mail', function () {
    $service = service();
    $first = silo()->createServer($service, siloSettings(), $service->propertyArray());
    silo()->suspendServer($service, siloSettings(), $service->propertyArray());
    same('revoked', siloState()['invitations'][0]['status'], 'the old link no longer works');

    silo()->unsuspendServer($service, siloSettings(), $service->propertyArray());
    same(2, count(siloState()['invitations']), 'a new invitation');
    $fresh = grantProp($service, 'wizarr_invite_url');
    ok($fresh !== $first['invite_url'] && str_starts_with($fresh, 'https://silo.example.com/invite#'), 'a new link');
    same(1, count(NotificationHelper::$sent), 'mailed');
});
test('Silo: the watch address is Silo\'s own, also after Wizarr\'s servers were looked up (their IDs overlap)', function () {
    $wizarr = service(2, 'other@example.com');
    $data = ext()->createServer($wizarr, mediaSettings(), $wizarr->propertyArray());
    same('https://jellyfin.example.com', $data['login_url'], 'Wizarr\'s server 1 is Jellyfin');

    $other = service(3, 'third@example.com');
    same('https://watch.example.com', silo()->createServer($other, siloSettings(), [])['login_url'], 'Silo\'s server 1 is Silo (the welcome mail\'s "Watch in the browser")');
    [$service] = siloSubscribed();
    $actions = silo()->getActions($service, siloSettings(), $service->propertyArray());
    same('https://watch.example.com', array_slice(acts($actions), -1)[0]['url'], '"Open" goes to Silo, not to Jellyfin');
});

/* ---------- Paywarr's own invitations (Jellyfin and Emby directly) ---------- */
test('own: testConfig talks to Jellyfin itself; a wrong key says so', function () {
    \App\Models\Property::$rows = [];
    same(true, own()->testConfig(), 'Jellyfin answers');
    ok(str_contains((string) own('jellyfin', ['api_key' => 'nope'])->testConfig(), 'refused the API key'), 'wrong key: ' . own('jellyfin', ['api_key' => 'nope'])->testConfig());
    $fields = array_column(own()->getProductConfig(), null, 'name');
    same(['Jellyfin: Movies', 'Jellyfin: Shows'], array_column($fields['library_ids']['options'], 'label'), 'its libraries, with whole-number IDs');
    same(['server' => 'Answered', 'credentials' => 'Accepted for the status and library APIs', 'libraries' => ['Jellyfin · Movies', 'Jellyfin · Shows'], 'error' => ''], own()->connectionReport(), 'read-only connection report includes the libraries');
    $wrongKey = own('jellyfin', ['api_key' => 'nope'])->connectionReport();
    same(['Answered', 'Rejected or missing permissions', null], [$wrongKey['server'], $wrongKey['credentials'], $wrongKey['libraries']], 'wrong credentials, rather than a connection outage');
    ok(!str_contains($wrongKey['error'], 'nope'), 'no credentials exposed');
});
test('fresh Paywarr: an empty or retired connection never falls back to the gateway', function () {
    $host = $GLOBALS['STUB'];
    foreach ([[], ['backend' => 'wizarr'], ['connection_type' => 'wizarr', 'backend' => 'own']] as $settings) {
        $native = new Wizarr($settings + ['host' => $host, 'api_key' => 'stub-key']);
        same('Choose a direct connection in Servers: Plex, Jellyfin, Emby or Silo.', $native->testConfig(), 'invalid configuration requires a direct connection');
    }
    $own = new Wizarr(['connection_type' => 'jellyfin', 'host' => $host . '/jellyfin', 'api_key' => 'jf-key']);
    same(true, $own->testConfig(), 'the production factory can still connect directly');
    same([], array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], '/api/')), 'no gateway requests were made');
});
test('direct servers: a missing main library never falls back to default access', function () {
    foreach ([own(), silo()] as $connection) {
        $service = service();
        throws(fn () => $connection->createServer($service, ownSettings(['library_ids' => ['9999']]), []),
            'selected libraries are unavailable', 'missing explicit library stops provisioning');
        same(null, grantProp($service, 'wizarr_invite_code'), 'no invitation was issued');
    }
});
test('direct servers: one Silo subscription grants a separate Plex invitation and manages both', function () {
    \App\Models\Property::$rows = [];
    $base = $GLOBALS['STUB'];
    $siloConfig = ['connection_type' => 'silo', 'host' => $base . '/silo', 'api_key' => 'sa_full', 'public_url' => 'https://silo.example.com'];
    $plexConfig = ['connection_type' => 'plex', 'host' => $base . '/', 'api_key' => 'plex-token', 'public_url' => 'https://app.plex.tv'];
    $silo = (object) ['id' => 20, 'name' => 'Silo', 'settings' => $siloConfig, 'extension' => 'Wizarr'];
    $plex = (object) ['id' => 21, 'name' => 'Family Plex', 'settings' => $plexConfig, 'extension' => 'Wizarr'];
    TestWizarr::$additionalServers = [$silo, $plex];
    $ext = ext($siloConfig);
    $settings = siloSettings(['additional_server_ids' => ['21'], 'additional_library_ids' => ['21:202']]);
    $service = wizarrService(1, $siloConfig);
    $service->product->server = $silo;
    $service->product->settings = $settings;
    $single = array_column($ext->getProductConfig(), null, 'name');
    same(['1'], $single['server_ids']['default'], 'the chosen direct connection supplies the primary server');
    same([], $single['additional_library_ids']['default'], 'the additional library picker is initialized before a server is selected');
    ok(!$ext->hasSelectedAdditionalServers([]) && !$ext->usesProductInvitationExpiry([]), 'a Silo-only product needs neither the additional library picker nor expiry');
    $fields = array_column($ext->getProductConfig($settings), null, 'name');
    ok($ext->usesProductInvitationExpiry($settings), 'adding Plex shows the expiry setting for its link');
    same([false, '7'], [$fields['link_lifetime']['required'], $fields['link_lifetime']['default']], 'a dynamically shown expiry can use the seven-day default');
    same([['value' => '21', 'label' => 'Family Plex']], $fields['additional_server_ids']['options'], 'the primary server is excluded from the picker');
    same(['21:101', '21:202'], array_column($fields['additional_library_ids']['options'], 'value'), 'libraries are scoped to the additional server');

    $issued = $ext->createServer($service, $settings, []);
    same('', $issued['invite_valid_for'], 'mixed links do not have a common expiry');
    same(['Silo', 'Family Plex'], array_column($issued['invites'], 'server'), 'one invitation per server');
    $retried = $ext->createServer($service, $settings, props($service));
    same(array_column($issued['invites'], 'url'), array_column($retried['invites'], 'url'), 'a job retry reuses both links');
    $account = siloAccept($issued['invites'][0]['url'], 'silo-member');
    $code = (string) $issued['invites'][1]['code'];
    same(null, $ext->joinTarget(999, $code, [$service]), 'another customer cannot redeem the Plex link');
    $target = $ext->joinTarget($service->user_id, $code, [$service], trackOpened: true);
    same('plex-member@example.com', $ext->joinSubmit($target + ['code' => $code], 'plex-member@example.com', '', ''), 'redeems the link against Plex');
    $plexRequests = array_values(array_filter(state()['requests'], fn ($r) => $r['path'] === 'plex:invite'));
    same([202], $plexRequests[0]['body']['shared_server']['library_section_ids'], 'only the library included in the product is shared');
    $inventory = array_column($ext->adminInventory([$silo, $plex], [$service]), null, 'server_id');
    same([1, 1], [$inventory[20]['invitations'][0]['owner']['service'] ?? null, $inventory[21]['invitations'][0]['owner']['service'] ?? null], 'both links show the same subscription in admin');
    $ext->suspendServer($service, $settings, props($service));
    same(false, siloAccount($account)['enabled'], 'Silo is paused');
    same([501, 502, 503], array_column(state()['plex']['shares'], 'id'), 'the subscription’s Plex share is revoked');
    $ext->unsuspendServer($service, $settings, props($service));
    same(true, siloAccount($account)['enabled'], 'Silo is restored');
    same([501, 502, 503, 101], array_column(state()['plex']['shares'], 'id'), 'Plex is invited again');
    $ext->terminateServer($service, $settings, props($service));
    same(null, siloAccount($account), 'Silo access ends');
    same([501, 502, 503], array_column(state()['plex']['shares'], 'id'), 'Plex access ends');
});
test('Requests: Silo and Plex on one subscription have separate quotas and one search', function () {
    $base = $GLOBALS['STUB'];
    $siloConfig = ['connection_type' => 'silo', 'host' => $base . '/silo', 'api_key' => 'sa_full', 'public_url' => 'https://silo.example.com'];
    $plexConfig = threeSeerr(['connection_type' => 'plex', 'host' => $base . '/', 'api_key' => 'plex-token',
        'public_url' => 'https://app.plex.tv', 'requests_seerr_instance' => '3']);
    $silo = (object) ['id' => 20, 'name' => 'Silo', 'settings' => $siloConfig, 'extension' => 'Wizarr'];
    $plex = (object) ['id' => 21, 'name' => 'Family Plex', 'settings' => $plexConfig, 'extension' => 'Wizarr'];
    TestWizarr::$additionalServers = [$silo, $plex];
    $ext = ext($siloConfig);
    $settings = siloSettings(['additional_server_ids' => ['21'], 'request_server_ids' => ['primary', '21']]);
    $service = wizarrService(1, $siloConfig);
    $service->product->server = $silo;
    $service->product->settings = $settings;
    $service->configs = ['requests' => '10/30'];
    $fields = array_column($ext->getProductConfig($settings), null, 'name');
    same(['primary', '21'], array_column($fields['request_server_ids']['options'], 'value'), 'both can be selected');
    $preview = $ext->requestSetupReport($settings);
    ok(str_contains($preview['Main media server'], 'Enable Allow requests') && $preview['Family Plex'] === 'Seerr 3 · Plex', 'preview identifies the native Silo switch and mapped Plex Seerr');
    same(['Family Plex' => 'Add this connection under Additional media servers, or remove it from Requests.'],
        $ext->requestSetupReport(['request_server_ids' => ['21']]), 'preview gives the fix when the selected destination is absent from the product');

    $issued = $ext->createServer($service, $settings, []);
    $siloId = siloAccept($issued['invites'][0]['url'], 'silo-subscriber');
    $email = 'plex-subscriber@example.com';
    $code = (string) $issued['invites'][1]['code'];
    $grant = $ext->joinTarget($service->user_id, $code, [$service]);
    $ext->joinSubmit($grant + ['code' => $code], $email, '', '');
    stub('/_test/plex-accept', ['id' => 100]);
    // Seerr independently lists this accepted Plex email for import.
    stub('/_test/add-user', ['server_id' => 2, 'username' => $email, 'email' => $email]);
    $ext->getActions($service, $settings, props($service));
    $ext->syncSeerr($service, $settings, props($service), 'active');

    $sources = $ext->requestsSources($service->user, [$service]);
    same(['1', '1-21'], array_column($sources, 'key'), 'both request accounts belong to one subscription');
    same(['1', '1-21'], array_column($ext->requestsSources($service->user, [$service, $service]), 'key'), 'each remote account is counted once');
    same([true, 'custom', 10, 30], siloLimit($siloId), 'Silo quota');
    same([0, 0, 1], array_values(seerrCustomers()), 'only Plex Seerr imported the secondary account');
    same([10, 10], array_column($ext->requestQuotaOf($sources[1])['parts'], 'limit'), 'Plex quota');
    $data = $ext->combinedRequestsData($sources, 'Matrix', 'browse');
    same(['movie:603'], array_keys($data['results']), 'the same movie appears once');
    same(['1', '1-21'], array_map('strval', array_keys($data['results']['movie:603']['destinations'])), 'two destinations');
    $html = $ext->requestsHtml($data + ['libraries' => array_map(fn ($s) => ['service' => $s['key'], 'label' => $s['label']], $sources)]);
    ok(str_contains($html, 'Request on Silo') && str_contains($html, 'Request on Family Plex'), 'the customer chooses the destination');
    tellsCustomer(fn () => $ext->placeRequest($sources, '1-999', 'movie', 603), 'can\'t be requested', 'an unauthorized destination');
    $ext->placeRequest($sources, '1-21', 'movie', 603);
    $history = $ext->combinedRequestsData($sources, '', 'mine');
    same(['Family Plex'], array_column($history['mine'], 'library_label'), 'combined history identifies the destination');

    // Older request accounts were stored directly on the subscription.
    foreach (['seerr_user_id', 'seerr_instance', 'seerr_quota'] as $prop) {
        $service->properties()->updateOrCreate(['key' => $prop], ['name' => $prop, 'value' => props($service)[$prop . ':21']]);
        $service->properties()->where('key', $prop . ':21')->delete();
    }
    $service->unsetRelation('properties');

    $settings['request_server_ids'] = ['21'];
    $service->product->settings = $settings;
    $ext->upgradeServer($service, $settings, props($service));
    same(false, siloLimit($siloId)[0], 'removing primary Requests disables Silo requests only');
    $remaining = $ext->requestsSources($service->user, [$service]);
    same(['1-21'], array_column($remaining, 'key'), 'only the allowed server is in Requests');
    same($sources[1]['user'], $remaining[0]['user'], 'the existing Seerr account is kept');
    same(['Family Plex'], array_column($ext->combinedRequestsData($remaining, '', 'mine')['mine'], 'library_label'), 'the existing history is kept');

    $settings['request_server_ids'] = ['primary'];
    $service->product->settings = $settings;
    $ext->upgradeServer($service, $settings, props($service));
    same([true, 'custom', 10, 30], siloLimit($siloId), 'restores Silo requests');
    same([0, 0, 0], array_values(seerrCustomers()), 'removing secondary Requests withdraws its managed account');
    same(['1'], array_column($ext->requestsSources($service->user, [$service]), 'key'), 'the removed destination is inaccessible');
});
test('Requests: a bundled Silo server can be the only destination', function () {
    $base = $GLOBALS['STUB'];
    $main = (object) ['id' => 20, 'name' => 'Jellyfin', 'extension' => 'Wizarr', 'settings' => [
        'connection_type' => 'jellyfin', 'host' => $base . '/jellyfin', 'api_key' => 'jf-key', 'public_url' => 'https://jellyfin.example.com']];
    $secondary = (object) ['id' => 21, 'name' => 'Cinema Silo', 'extension' => 'Wizarr', 'settings' => [
        'connection_type' => 'silo', 'host' => $base . '/silo', 'api_key' => 'sa_full', 'public_url' => 'https://silo.example.com']];
    TestWizarr::$additionalServers = [$main, $secondary];
    $ext = ext($main->settings);
    $settings = ownSettings(['additional_server_ids' => ['21'], 'request_server_ids' => ['21']]);
    $service = wizarrService(5, $main->settings);
    $service->product->server = $main;
    $service->product->settings = $settings;
    $service->configs = ['requests' => '7/30'];
    $issued = $ext->createServer($service, $settings, []);
    $siloId = siloAccept($issued['invites'][1]['url'], 'extra-silo');
    $ext->getActions($service, $settings, props($service));
    $source = $ext->requestsSources($service->user, [$service])[0];
    same(['5-21', 'Cinema Silo', (int) $siloId], [$source['key'], $source['label'], $source['user']], 'the bundled Silo account');
    same([true, 'custom', 7, 30], siloLimit($siloId), 'provisioned on Silo');

    $ext->suspendServer($service, $settings, props($service));
    $service->status = 'suspended';
    same(false, siloLimit($siloId)[0], 'requests paused on the additional server');
    same([], $ext->requestsSources($service->user, [$service]), 'suspended subscriber has no destination');

    $ext->unsuspendServer($service, $settings, props($service));
    $service->status = 'active';
    same([true, 'custom', 7, 30], siloLimit($siloId), 'Silo gets the original package back');
});
test('own Plex: Paywarr invites, revokes and reopens only the subscription share', function () {
    \App\Models\Property::$rows = [];
    $config = ['connection_type' => 'plex', 'api_key' => 'plex-token', 'host' => $GLOBALS['STUB'] . '/'];
    $ext = ext($config);
    same(true, $ext->testConfig(), 'Plex server and owner access');
    $service = service();
    $settings = ownSettings(['library_ids' => ['202']]);
    $issued = $ext->createServer($service, $settings, []);
    $code = basename($issued['invite_url']);
    same(null, $ext->joinTarget(999, $code, [$service]), 'another customer cannot redeem the link');
    $target = $ext->joinTarget($service->user_id, $code, [$service]);
    same('viewer@example.com', $ext->joinSubmit($target + ['code' => $code], 'viewer@example.com', '', ''), 'sends a Plex share');
    same(null, $ext->joinTarget($service->user_id, $code, [$service]), 'spent link');
    $invites = fn () => array_values(array_filter(state()['requests'], fn ($r) => $r['path'] === 'plex:invite'));
    same([202], $invites()[0]['body']['shared_server']['library_section_ids'], 'only the purchased library');
    $shareIds = fn () => array_column(state()['plex']['shares'], 'id');
    ok(in_array(100, $shareIds(), true), 'Plex share exists');
    $server = (object) ['id' => 7, 'name' => 'Plex', 'settings' => $config];
    $progress = fn () => $ext->adminInventory([$server], [])[0]['invitations'][0]['progress'] ?? null;
    same('plex_unconfirmed', $progress(), 'the customer still has to accept the share');
    stub('/_test/plex-accept', ['id' => 100]);
    same('plex_accepted', $progress(), 'admin can see that Plex confirmed acceptance');
    $ext->suspendServer($service, $settings, props($service));
    same('paused', $progress(), 'admin can see that the share is paused');
    ok(!in_array(100, $shareIds(), true), 'pending or accepted share was revoked');
    $ext->unsuspendServer($service, $settings, props($service));
    same('viewer@example.com', $invites()[1]['body']['shared_server']['invited_email'], 'reopens access for the same Plex account');
    ok(in_array(101, $shareIds(), true), 'a replacement Plex share exists');
    $ext->terminateServer($service, $settings, props($service));
    same([501, 502, 503], $shareIds(), 'only Paywarr access is removed');
    same([], array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], '/api/')), 'no Wizarr requests');
});
test('own Plex: friends shared outside Paywarr are taken in, can be linked, paused and removed', function () {
    \App\Models\Property::$rows = [];
    $config = ['connection_type' => 'plex', 'api_key' => 'plex-token', 'host' => $GLOBALS['STUB'] . '/'];
    $ext = ext($config);
    $server = (object) ['id' => 7, 'name' => 'Plex', 'settings' => $config];
    $users = fn () => array_column($ext->adminInventory([$server], [])[0]['users'], null, 'username');
    $found = $users();
    same(['anna', 'freeloader'], array_keys($found), 'the friends of this server, not of another, never the owner');
    same([null, null], [$found['anna']['owner'], $found['freeloader']['owner']], 'without a subscription');
    ok(strtotime((string) $found['anna']['created']) > time() - 60, 'taken in now: the free-access grace starts today');
    $before = count(\App\Models\Property::$rows);
    $again = $users();
    same([$found['anna']['id'], $found['freeloader']['id']], [$again['anna']['id'], $again['freeloader']['id']], 'the same IDs next time');
    $service = service();
    $settings = ownSettings(['library_ids' => ['202']]);
    same('anna (Plex)', $ext->adminLinkUser($service, (int) $found['anna']['id'], [$service]), 'linked to a subscription');
    same($found['anna']['id'] . ':9001', grantProp($service, 'wizarr_user_ids'), 'with anna\'s Plex account ID');
    $ext->suspendServer($service, $settings, props($service));
    ok(!in_array(501, array_column(state()['plex']['shares'], 'id'), true), 'unpaid: the old share is removed');
    $ext->unsuspendServer($service, $settings, props($service));
    $invite = array_values(array_filter(state()['requests'], fn ($r) => $r['path'] === 'plex:invite'))[0]['body']['shared_server'] ?? [];
    same('anna@example.com', $invite['invited_email'] ?? null, 'paid again: shared again with the same Plex account');
    ok(($invite['library_section_ids'] ?? []) !== [], 'with libraries (all, as Plex did not say which)');
    $ext->adminUserAction((int) $found['freeloader']['id'], 'delete');
    same([], array_values(array_filter(state()['plex']['shares'], fn ($s) => $s['id'] === 502)), 'a friend without a subscription can be removed');
    ok(!isset($users()['freeloader']), 'and is gone from the list');
});
test('Media server users: invite to the shop; a purchase with the same confirmed address takes over the user', function () {
    \App\Models\Property::$rows = [];
    \Illuminate\Support\Facades\Mail::$sent = [];
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('shop_invites', []);
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('cleanup_keep', []);
    $config = ['connection_type' => 'plex', 'api_key' => 'plex-token', 'host' => $GLOBALS['STUB'] . '/'];
    $ext = ext($config);
    $backend = $ext->adminInventory([(object) ['id' => 7, 'name' => 'Plex', 'settings' => $config]], [])[0];
    $rows = [];
    foreach ($backend['users'] as $user) {
        $rows[$user['username']] = $user + ['backend_key' => $backend['key'], 'server_id' => 7];
    }
    $owned = ['username' => 'paid', 'id' => 999, 'email' => 'paid@example.com', 'server' => 'Plex', 'owner' => ['service' => 1]] + $rows['anna'];
    $noMail = ['username' => 'nomail', 'id' => 998, 'email' => ''] + $rows['anna'];
    [$sent, $skipped] = $ext->inviteToShop([$rows['anna'], $owned, $noMail], keep: true);
    same(['anna'], $sent, 'mailed: the user without a subscription');
    same(['paid: has a subscription', 'nomail: no mail address'], $skipped, 'never a user with a subscription, nor one without an address');
    same(1, count(mailsTo('anna@example.com')), 'one mail');
    ok(str_contains(mailsTo('anna@example.com')[0]['html'] ?? json_encode(mailsTo('anna@example.com')[0]), 'anna@example.com'), 'it names the address to buy with');
    ok(isset(\Paymenter\Extensions\Servers\Wizarr\Wizarr::cleanupKeep()[$backend['key'] . '|' . $rows['anna']['id']]), 'kept until they buy');
    same([[], ['anna: invited already']], $ext->inviteToShop([$rows['anna']]), 'not mailed twice');

    $settings = ownSettings(['library_ids' => ['202']]);
    $product = (object) ['server_id' => 7, 'server' => (object) ['id' => 7, 'extension' => 'Wizarr'], 'settings' => []];
    $stranger = service(2, 'anna@example.com');
    $stranger->product = $product;
    $ext->createServer($stranger, $settings, $stranger->propertyArray());
    same(null, grantProp($stranger, 'wizarr_users'), 'an unconfirmed address: not given the user (a normal invitation instead)');
    ok(isset(\Paymenter\Extensions\Servers\Wizarr\Wizarr::shopInvites()[$backend['key'] . '|' . $rows['anna']['id']]), 'the invitation stays');

    $anna = service(3, 'Anna@Example.com');
    $anna->product = $product;
    $anna->user->email_verified_at = '2026-12-01 10:00:00';
    $before = count(array_filter(state()['requests'], fn ($r) => $r['path'] === 'plex:invite'));
    $ext->createServer($anna, $settings, $anna->propertyArray());
    same([], \Paymenter\Extensions\Servers\Wizarr\Wizarr::shopInvites(), 'confirmed address: the invitation is used');
    same([], \Paymenter\Extensions\Servers\Wizarr\Wizarr::cleanupKeep(), 'and no longer kept: the subscription has it now');
    same($rows['anna']['id'] . ':anna:plex', grantProp($anna, 'wizarr_users'), 'anna\'s user belongs to the new subscription');
    same($before, count(array_filter(state()['requests'], fn ($r) => $r['path'] === 'plex:invite')), 'no new Plex invitation: the same share');
});
test('shop invitations: forgotten by the clean-up once the user has a subscription some other way, or is gone', function () {
    \App\Models\Property::$rows = [];
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $invite = fn (int $id, string $name, bool $keep) => ['email' => $name . '@example.com', 'user_id' => $id, 'server_id' => 7, 'username' => $name, 'server' => 'Plex', 'at' => 1, 'keep' => $keep];
    $W::storePut('shop_invites', ['b|1' => $invite(1, 'waiting', true), 'b|2' => $invite(2, 'bought', true), 'b|3' => $invite(3, 'gone', false), 'other|4' => $invite(4, 'unseen', false)]);
    $W::storePut('cleanup_keep', ['b|1' => 1, 'b|2' => 1, 'b|3' => 1]);
    $user = fn (int $id, ?array $owner) => ['id' => $id, 'username' => 'u' . $id, 'server' => 'Plex', 'type' => 'plex', 'disabled' => false, 'owner' => $owner];
    $done = ext()->runCleanup([['key' => 'b', 'ok' => true, 'server_id' => 7, 'users' => [$user(1, null), $user(2, ['service' => 5])], 'invitations' => []],
        ['key' => 'other', 'ok' => false, 'server_id' => 8, 'users' => [], 'invitations' => []]], time(), fn () => null);
    same(['b|1', 'other|4'], array_keys($W::shopInvites()), 'still waiting, and one on a media server that could not be read, stay');
    same(['b|1', 'b|3'], array_keys($W::cleanupKeep()), 'the keep the invitation set is taken back; one set by hand stays');
    same(2, count(array_filter($done, fn ($d) => str_starts_with($d, 'Forgot the shop invitation'))), 'logged: ' . implode('; ', $done));
    \App\Models\Property::$rows = [];
});
test('Silo: an administrator or the owner is never listed', function () {
    same([true, true, true, false], [
        \Paymenter\Extensions\Servers\Wizarr\SiloClient::isAdmin(['role' => 'admin']),
        \Paymenter\Extensions\Servers\Wizarr\SiloClient::isAdmin(['role' => 'Owner']),
        \Paymenter\Extensions\Servers\Wizarr\SiloClient::isAdmin(['role' => 'user', 'is_owner' => true]),
        \Paymenter\Extensions\Servers\Wizarr\SiloClient::isAdmin(['role' => 'user', 'is_owner' => false]),
    ], 'role admin or owner, or the owner flag');
});
test('own: payment makes an invitation that opens in the client area, for that customer only', function () {
    \App\Models\Property::$rows = [];
    $service = service();
    $data = own()->createServer($service, ownSettings(), $service->propertyArray());
    ok(preg_match('~/paywarr/account/[a-f0-9]{16}$~', (string) $data['invite_url']) === 1, 'a client-area link: ' . $data['invite_url']);
    $actions = own()->getActions($service, ownSettings(), $service->propertyArray());
    same(['text:Status=Waiting for you to create your user', 'button:Create your user', 'button:Problems? Get a new link'], labels($actions), 'waiting');
    $code = basename((string) $data['invite_url']);
    same(null, own()->joinTarget(999, $code, [$service]), 'another customer: nothing');
    same(null, own()->joinTarget($service->user_id, str_repeat('a', 16), [$service]), 'a made-up code: nothing');
    same('invitation', own()->joinTarget($service->user_id, $code, [$service])['kind'] ?? null, 'the customer: their invitation');
    $client = new \Paymenter\Extensions\Servers\Wizarr\OwnClient('jellyfin', $GLOBALS['STUB'] . '/jellyfin', 'jf-key');
    same(null, $client->invitations()[0]['opened_at'] ?? null, 'checking eligibility does not count as opening');
    own()->joinTarget(999, $code, [$service], trackOpened: true);
    same(null, $client->invitations()[0]['opened_at'] ?? null, 'someone else cannot mark it opened');
    own()->joinTarget($service->user_id, $code, [$service], trackOpened: true);
    ok(!empty($client->invitations()[0]['opened_at']), 'opening the link as its owner is tracked');
    same([], array_filter(state()['requests'], fn ($r) => str_starts_with((string) $r['path'], '/api/')), 'Wizarr was never asked');
});
test('own: a friend pass link opens for the friend signed in with that address, and the user stays off the giver\'s subscription', function () {
    \App\Models\Property::$rows = [];
    $giver = service(41, 'giver@example.com');
    $giver->status = 'active';
    \App\Models\Service::$all = [41 => $giver];
    own()->createServer($giver, ownSettings(), $giver->propertyArray());
    $client = new \Paymenter\Extensions\Servers\Wizarr\OwnClient('jellyfin', $GLOBALS['STUB'] . '/jellyfin', 'jf-key');
    $invitation = $client->createInvitation(['server_ids' => [1], 'duration' => 'unlimited', 'unlimited' => false, 'expires_in_days' => 7]);
    $code = (string) $invitation['code'];
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('friend_passes', ['p1' => ['id' => 'p1', 'by' => 1, 'service' => 41, 'email' => 'friend@example.com', 'name' => '', 'grant' => '1',
        'invitation' => (string) $invitation['id'], 'code' => $code, 'created' => time(), 'claimed' => null, 'user' => null, 'ends' => null, 'warned' => null, 'done' => null, 'outcome' => null]]);
    $friend = new \App\Models\User('Friend@Example.com');
    $friend->id = 77;
    $other = new \App\Models\User('someone@example.com');
    $other->id = 78;
    \App\Models\User::$all = [77 => $friend, 78 => $other];
    same(null, own()->joinTarget(78, $code, []), 'another account: nothing');
    $target = own()->joinTarget(77, $code, []);
    same(['invitation', 'p1', 41], [$target['kind'] ?? null, $target['pass'] ?? null, $target['service']->id ?? null], 'the friend: the pass\'s invitation');
    $before = grantProp($giver, 'wizarr_users');
    same('friendly', own()->joinSubmit($target + ['code' => $code], 'friendly', 'Movie-night-1', 'Movie-night-1'), 'the friend makes their user');
    same($before, grantProp($giver, 'wizarr_users'), 'not put on the giver\'s subscription');
    same(null, own()->joinTarget(77, $code, []), 'used: nothing');
    \App\Models\User::$all = [];
    \App\Models\Service::$all = [];
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('friend_passes', []);
});
test('own: the customer makes their user with the product\'s libraries; checked names and passwords', function () {
    \App\Models\Property::$rows = [];
    $service = service();
    $data = own()->createServer($service, ownSettings(), $service->propertyArray());
    $code = basename((string) $data['invite_url']);
    $target = own()->joinTarget($service->user_id, $code, [$service]) + ['code' => $code];
    foreach ([['x', 'Movie-night-1', 'Movie-night-1', 'A user name'], ['mette', 'short', 'short', 'at least 8'], ['mette', 'Movie-night-1', 'Movie-night-2', 'not the same'], ['owner', 'Movie-night-1', 'Movie-night-1', 'is taken']] as [$name, $pw, $again, $says]) {
        try {
            own()->joinSubmit($target, $name, $pw, $again);
            ok(false, 'refused: ' . $name);
        } catch (\Paymenter\Extensions\Servers\Wizarr\WizarrException $e) {
            ok(str_contains($e->getMessage(), $says), $says . ': ' . $e->getMessage());
        }
    }
    same('mette', own()->joinSubmit($target, 'mette', 'Movie-night-1', 'Movie-night-1'), 'made');
    $user = ownUser('jellyfin', 'mette');
    same([false, false, ['f1111']], [$user['Policy']['EnableAllFolders'], $user['Policy']['IsAdministrator'], $user['Policy']['EnabledFolders']], 'only the product\'s library, never admin');
    same('Movie-night-1', state()['jellyfin']['passwords'][$user['Id']], 'with the password chosen');
    same(null, own()->joinTarget($service->user_id, $code, [$service]), 'the invitation is used up');
    ok(str_ends_with((string) grantProp($service, 'wizarr_users'), ':mette:jellyfin'), 'recorded on the subscription: ' . grantProp($service, 'wizarr_users'));
    same(['text:Status=Active', 'text:Username=mette', 'button:Reset password', 'button:Open the media library'], labels(own()->getActions($service, ownSettings(), $service->propertyArray())), 'the client area shows it');
});
test('own: the media server\'s own user ID is kept beside the user, and filled in later for older subscriptions', function () {
    \App\Models\Property::$rows = [];
    $service = ownSubscribed();
    $guid = ownUser('jellyfin', 'mette')['Id'];
    $local = explode(':', (string) grantProp($service, 'wizarr_users'))[0];
    same($local . ':' . $guid, grantProp($service, 'wizarr_user_ids'), 'Jellyfin\'s ID, by Paywarr\'s own');
    ok(str_ends_with((string) grantProp($service, 'wizarr_users'), ':mette:jellyfin'), 'the users themselves as before');

    // A subscription from before: no IDs. The hourly run fills them in.
    $drop = function () use ($service) {
        foreach (array_keys($service->propertyArray()) as $key) {
            if (str_starts_with((string) $key, 'wizarr_user_ids')) {
                $service->properties()->where('key', $key)->delete();
            }
        }
        $service->refresh();
    };
    $drop();
    \Illuminate\Support\Facades\Cache::$store = [];
    same(null, grantProp($service, 'wizarr_user_ids'), 'none yet');
    same(1, own()->recordMissingUserIds([$service]), 'one subscription done');
    same($local . ':' . $guid, grantProp($service, 'wizarr_user_ids'), 'filled in');
    same(0, own()->recordMissingUserIds([$service]), 'nothing left: the media server isn\'t asked');

    // The same local ID but another name: someone else now, so no ID.
    $drop();
    foreach (array_keys($service->propertyArray()) as $key) {
        if (str_starts_with((string) $key, 'wizarr_users')) {
            $service->properties()->updateOrCreate(['key' => $key], ['name' => 'Media server users', 'value' => $local . ':someone:jellyfin']);
        }
    }
    $service->refresh();
    \Illuminate\Support\Facades\Cache::$store = [];
    own()->recordMissingUserIds([$service]);
    same(null, grantProp($service, 'wizarr_user_ids'), 'an ID alone is not trusted');
    same(0, own()->recordMissingUserIds([$service]), 'tried: not again for a week');
});

test('own: overdue disables the same user, paid enables it, ended deletes it; administrators are never touched', function () {
    \App\Models\Property::$rows = [];
    $service = ownSubscribed();
    own()->suspendServer($service, ownSettings(), $service->propertyArray());
    same(true, ownUser('jellyfin', 'mette')['Policy']['IsDisabled'], 'disabled, not deleted');
    own()->unsuspendServer($service, ownSettings(), $service->propertyArray());
    same(false, ownUser('jellyfin', 'mette')['Policy']['IsDisabled'], 'the same user back');
    same(['f1111'], ownUser('jellyfin', 'mette')['Policy']['EnabledFolders'], 'still only its library');
    own()->terminateServer($service, ownSettings(), $service->propertyArray());
    same(null, ownUser('jellyfin', 'mette'), 'deleted when it ended');
    same('owner', state()['jellyfin']['users'][0]['Name'], 'the owner is still there');
    same(['owner'], array_values(array_diff(array_column(state()['jellyfin']['users'], 'Name'), [])), 'nothing else left');
    $client = new \Paymenter\Extensions\Servers\Wizarr\OwnClient('jellyfin', $GLOBALS['STUB'] . '/jellyfin', 'jf-key');
    same([], array_column($client->users(), 'username'), 'administrators are not even listed');
});
test('own: a new password in the client area, with a link that works once', function () {
    \App\Models\Property::$rows = [];
    $service = ownSubscribed();
    $url = own()->resetPassword($service, ownSettings(), $service->propertyArray());
    ok(preg_match('~/paywarr/account/[a-f0-9]{16}$~', $url) === 1, 'the client-area page: ' . $url);
    $code = basename($url);
    $target = own()->joinTarget($service->user_id, $code, [$service]);
    same('reset', $target['kind'] ?? null, 'a reset, for their own user');
    same(null, own()->joinTarget(999, $code, [$service]), 'not for anybody else');
    same('mette', own()->joinSubmit($target + ['code' => $code], '', 'New-password-9', 'New-password-9'), 'set');
    same('New-password-9', state()['jellyfin']['passwords'][ownUser('jellyfin', 'mette')['Id']], 'the new password');
    same(null, own()->joinTarget($service->user_id, $code, [$service]), 'used up');
});
test('own: Emby takes the password after the user, and libraries by their Guid', function () {
    \App\Models\Property::$rows = [];
    ownSubscribed('emby', 'bobby');
    $user = ownUser('emby', 'bobby');
    same([['g1111'], 'Movie-night-1'], [$user['Policy']['EnabledFolders'], state()['emby']['passwords'][$user['Id']]], 'Guid and password');
    $paths = array_column(array_filter(state()['requests'], fn ($r) => str_starts_with((string) $r['path'], 'emby:/Users/') && $r['method'] === 'POST'), 'path');
    ok(in_array('emby:/Users/New', $paths, true) && count(array_filter($paths, fn ($p) => str_ends_with($p, '/Password'))) === 1, 'new, then the password');
});
test('own: an access-days product is refused, as the media server would never end the user', function () {
    \App\Models\Property::$rows = [];
    $service = service();
    $e = tryHook(fn () => own()->createServer($service, ownSettings(['access_days' => '30']), $service->propertyArray()));
    ok($e !== null && str_contains($e->getMessage(), 'Access expires after'), 'said why: ' . ($e ? $e->getMessage() : 'nothing'));
});
test('media: with one server on the product the choice is left alone, so it can\'t stop an order', function () {
    $service = chosen('jellyfin,plex');
    $data = ext()->createServer($service, settings(['server_ids' => ['1']]), props($service));
    ok(($data['invite_code'] ?? '') !== '', 'an invitation was made');
    $silo = service(2);
    $silo->configs = [Wizarr::MEDIA_OPTION => 'jellyfin,plex'];
    ok(str_contains(silo()->createServer($silo, siloSettings(), props($silo))['invite_url'], 'silo.example.com'), 'on Silo too');
});
test('client area: paid and no invitation yet says "being prepared", later offers a new link', function () {
    $service = service();
    $service->updated_at = new DateTimeImmutable('-20 seconds');
    same(['text:Status=Your access is being prepared'], labels(ext()->getActions($service, settings(), [])), 'while the queue works');
    $service->updated_at = new DateTimeImmutable('-16 minutes');
    same(['text:Status=Your access is not ready yet', 'button:Get a new invitation link'], labels(ext()->getActions($service, settings(), [])), 'when it never came');
});
test('Silo: an expired link gets a "new link" button that works', function () {
    $service = service();
    silo()->createServer($service, siloSettings(), $service->propertyArray());
    stub('/_test/silo-expire', ['id' => 1]);
    $labels = labels(silo()->getActions($service, siloSettings(), $service->propertyArray()));
    ok(in_array('text:Status=Your invitation link has expired', $labels, true), json_encode($labels));

    $url = silo()->renewInvitation($service, siloSettings(), $service->propertyArray());
    ok(str_starts_with($url, 'https://silo.example.com/invite#'), 'new link: ' . $url);
    siloAccept($url, 'late');
    same('late', siloState()['accounts'][1]['username'], 'it creates the account');
});
test('Silo: cancellation deletes the account; the accepted invitation is left as it is', function () {
    [$service, $account] = siloSubscribed();
    silo()->terminateServer($service, siloSettings(), $service->propertyArray());
    same(null, siloAccount($account), 'account deleted');
    same('accepted', siloState()['invitations'][0]['status'], 'nothing to revoke');
    ok(siloAccount('1') !== null, 'the owner untouched');
});
test('Silo: administrators are never changed, and other accounts never matched', function () {
    stub('/_test/silo-add', ['username' => 'anna', 'email' => 'mette.old@example.com']); // an older, unrelated account
    [$service, $account] = siloSubscribed('mette');
    silo()->suspendServer($service, siloSettings(), $service->propertyArray());
    same([true, false], [siloAccount('2')['enabled'], siloAccount($account)['enabled']], 'only the account the invitation made');

    $client = new \Paymenter\Extensions\Servers\Wizarr\SiloClient($GLOBALS['STUB'] . '/silo', 'sa_full');
    try {
        $client->disableUser(1);
        $refused = false;
    } catch (\Paymenter\Extensions\Servers\Wizarr\WizarrException $e) {
        $refused = true;
    }
    same([true, true], [$refused, siloAccount('1')['enabled']], 'the owner is refused, client side');
    same([], array_values(array_filter($client->users(), fn ($u) => $u['username'] === 'owner')), 'administrators are not listed as users');
});
test('Silo: long account and invitation lists are read page by page', function () {
    for ($i = 0; $i < 230; $i++) {
        stub('/_test/silo-add', ['username' => "user$i", 'email' => "user$i@example.com"]);
    }
    $client = new \Paymenter\Extensions\Servers\Wizarr\SiloClient($GLOBALS['STUB'] . '/silo', 'sa_full');
    same(230, count($client->users()), 'all of them, owner left out');
    $pages = array_filter(siloState()['requests'], fn ($r) => str_starts_with($r['path'], '/api/v2/admin/users'));
    same(2, count($pages), 'two pages of 200');
});
test('Silo: a product with "Access expires after" is refused rather than giving access for good', function () {
    $service = service();
    $e = tryHook(fn () => silo()->createServer($service, siloSettings(['access_days' => '30']), $service->propertyArray()));
    ok($e !== null && str_contains($e->getMessage(), 'cannot expire'), 'refused: ' . ($e ? $e->getMessage() : 'nothing thrown'));
    same([], siloState()['invitations'], 'no invitation made');
});

/* ---------- Tracearr: max streams at once, sharing ---------- */
test('streams: over "Max streams at once" the newest are stopped, the customer warned once a day, and it is noted', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $now = time();
    $service = adminCustomer(true, ['max_streams' => '2']);
    $stream = fn (string $id, int $ago, string $user = 'mette') => ['id' => $id, 'server_type' => 'jellyfin', 'username' => $user, 'media_title' => 'Film ' . $id, 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $now - $ago), 'device' => 'TV ' . $id, 'product' => 'Jellyfin'];
    $tracearr = fakeTracearr();
    same([], ext()->enforceStreamLimits([$stream('a', 60), $stream('b', 30)], [$service], $now, $tracearr), 'two is fine');
    same([1 => 1], ext()->enforceStreamLimits([$stream('a', 60), $stream('b', 30), $stream('c', 5), $stream('x', 1, 'someoneelse')], [$service], $now, $tracearr), 'three: one over');
    same('c', $tracearr->stopped[0][0] ?? null, 'the newest stopped');
    ok(str_contains($tracearr->stopped[0][1], '2 stream(s) at once'), 'with a message');
    same('Too many streams at once', mailsTo('customer1@example.com')[0]['subject'] ?? null, 'the customer warned');
    ext()->enforceStreamLimits([$stream('a', 60), $stream('b', 30), $stream('d', 2)], [$service], $now + 60, $tracearr);
    same(1, count(mailsTo('customer1@example.com')), 'warned once a day');
    $log = json_decode($service->propertyArray()['streams_over'], true);
    same([2, 3, true], [count($log), $log[0]['streams'], $log[0]['stopped']], 'noted on the subscription');
    $warn = fakeTracearr();
    ext(['streams_over_limit' => 'warn'])->enforceStreamLimits([$stream('a', 60), $stream('b', 30), $stream('e', 2)], [$service], $now + 120, $warn);
    same([], $warn->stopped, '"Only warn": nothing stopped');
    same([], ext()->enforceStreamLimits([$stream('a', 1), $stream('b', 1), $stream('c', 1)], [adminCustomer()], $now, fakeTracearr()), 'no limit on the product: nothing');
});
/* ---------- Tautulli instead of Tracearr (Plex only) ---------- */
function tautulliExt(array $config = []): \Paymenter\Extensions\Servers\Wizarr\Wizarr
{
    global $STUB;

    return ext($config + ['play_source' => 'tautulli', 'tautulli_url' => $STUB . '/tautulli', 'tautulli_api_key' => 'tau_test']);
}
test('Tautulli: chosen in settings it is the play source; Tracearr stays the default', function () {
    global $STUB;
    same(null, ext()->playSource(), 'nothing set up: none');
    same('Tracearr', ext(['tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_x', 'tautulli_url' => $STUB . '/tautulli', 'tautulli_api_key' => 'tau_test'])->playSource()?->name(), 'both set up, not chosen: Tracearr');
    same('Tautulli', tautulliExt(['tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_x'])->playSource()?->name(), 'Tautulli chosen: Tautulli');
    same(null, ext(['play_source' => 'tautulli', 'tracearr_url' => $STUB, 'tracearr_api_key' => 'trr_pub_x'])->playSource(), 'Tautulli chosen without its URL and key: none (not Tracearr)');
    stub('/_test/tautulli', ['connected' => false]);
    same([['server_id' => 'tautulli', 'server_name' => 'Home Plex', 'server_type' => 'plex', 'status' => 'down', 'historical' => false]], tautulliExt()->playSource()->servers(), 'its Plex server, down');
    same(false, tautulliExt()->tracearrHasSilo(), 'never Silo through Tautulli');
});
test('Tautulli: plays, new titles and libraries in Tracearr\'s fields; posters only by a title ID', function () {
    $now = time();
    stub('/_test/tautulli', ['history' => [
        ['user_id' => 7, 'user' => 'mette', 'media_type' => 'episode', 'title' => 'Pilot', 'grandparent_title' => 'The Show', 'rating_key' => 101, 'grandparent_rating_key' => 100,
            'started' => $now - 3600, 'play_duration' => 1500, 'percent_complete' => 95, 'watched_status' => 1, 'player' => 'Living Room', 'product' => 'Plex for LG', 'platform' => 'webOS'],
        ['user_id' => 8, 'user' => 'bo', 'media_type' => 'movie', 'title' => 'Film', 'year' => 2024, 'rating_key' => 42, 'started' => $now - 7200, 'play_duration' => 60, 'percent_complete' => 3, 'watched_status' => 0],
        ['user_id' => 8, 'user' => 'bo', 'media_type' => 'movie', 'title' => 'Old', 'rating_key' => 43, 'started' => $now - 40 * 86400, 'play_duration' => 6000, 'watched_status' => 1],
    ], 'recent' => [
        ['media_type' => 'episode', 'title' => 'E2', 'grandparent_title' => 'The Show', 'grandparent_rating_key' => 100, 'rating_key' => 102, 'added_at' => (string) ($now - 100), 'section_id' => 2],
        ['media_type' => 'season', 'title' => 'Season 1', 'parent_title' => 'The Show', 'parent_rating_key' => 100, 'rating_key' => 99, 'added_at' => (string) ($now - 200), 'section_id' => 2],
        ['media_type' => 'movie', 'title' => 'Film', 'year' => '2024', 'rating_key' => 42, 'added_at' => (string) ($now - 300), 'section_id' => 1],
        ['media_type' => 'movie', 'title' => 'Ancient', 'rating_key' => 9, 'added_at' => (string) ($now - 30 * 86400), 'section_id' => 1],
    ], 'libraries' => [
        ['section_id' => '1', 'section_name' => 'Movies', 'section_type' => 'movie', 'count' => '120', 'is_active' => 1],
        ['section_id' => '2', 'section_name' => 'TV', 'section_type' => 'show', 'count' => '30', 'child_count' => '900', 'is_active' => 1],
        ['section_id' => '3', 'section_name' => 'Gone', 'section_type' => 'movie', 'count' => '5', 'is_active' => 0],
    ]]);
    $source = tautulliExt()->playSource();
    $plays = $source->history($now - 30 * 86400);
    same(2, count($plays), 'the last 30 days only');
    same(['plex', 'mette', 'episode', 'Pilot', 'The Show', 1500000, true, 'Living Room', 'Plex for LG', 'tautulli:100'],
        [$plays[0]['server_type'], $plays[0]['user']['username'], $plays[0]['media_type'], $plays[0]['media_title'], $plays[0]['show_title'], $plays[0]['duration_ms'], $plays[0]['watched'], $plays[0]['device'], $plays[0]['player'], $plays[0]['poster_url']],
        'a play: the show\'s poster for an episode, the device and the app');
    same([false, 2024, 'tautulli:42'], [$plays[1]['watched'], $plays[1]['year'], $plays[1]['poster_url']], 'a movie');
    same(1, count($source->history($now - 30 * 86400, 1)), 'at most $max');

    $added = $source->recentlyAdded($now - 7 * 86400);
    same([['The Show', 'show', 'tautulli:100'], ['Film', 'movie', 'tautulli:42']], array_map(fn ($r) => [$r['title'], $r['media_type'], $r['poster_url']], $added), 'a show once (episode and season), the movie; nothing older');
    same('tautulli:42', \Paymenter\Extensions\Servers\Wizarr\Wizarr::addedPosterPath($added[1]), 'its poster path is kept');
    same([['E2', '100'], ['Season 1', '100']], array_map(fn ($r) => [$r['title'], $r['grandparent_rating_key']], $source->recentlyAddedEpisodes($now - 7 * 86400)), 'new episodes, by their show');
    same(['movies' => 120, 'shows' => 30, 'episodes' => 900, 'uhd' => 0, 'bytes' => 0], \Paymenter\Extensions\Servers\Wizarr\Wizarr::libraryTotals($source->libraries()), 'the library in numbers, without removed libraries');

    same('image/png', $source->poster('tautulli:42')['type'] ?? null, 'a poster');
    same(null, $source->poster('tautulli:7'), 'no image: none (it is left out from then on)');
    foreach (['tautulli:0', 'tautulli:42/../x', '/library/metadata/42/thumb', 'tautulli:42?cmd=get_users'] as $bad) {
        same(null, $source->poster($bad), 'only a title ID: ' . $bad);
    }
    ok(\Paymenter\Extensions\Servers\Wizarr\Wizarr::isPosterPath('tautulli:42') && \Paymenter\Extensions\Servers\Wizarr\Wizarr::isPosterPath('/api/v1/images/proxy?x=1'), 'both kinds of poster may be listed');
    same([], $source->violations($now - 86400), 'no rule breaks in Tautulli');
});
test('Tautulli: stream limits stop the newest Plex stream through Tautulli', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    \Illuminate\Support\Facades\Cache::forget('paywarr:tautulli:seen');
    $now = time();
    $service = adminCustomer(true, ['max_streams' => '1']);
    $service->loadedProperties = ['wizarr_users' => '5:Mette:plex'];
    $session = fn (string $id) => ['session_id' => $id, 'session_key' => '1', 'user' => 'mette', 'media_type' => 'movie', 'title' => 'Film ' . $id, 'player' => 'TV ' . $id, 'product' => 'Plex'];
    stub('/_test/tautulli', ['sessions' => [$session('first')]]);
    $ext = tautulliExt();
    same([], $ext->enforceStreamLimits(null, [$service], $now), 'one is fine');
    sleep(1); // the second is seen later: it is the newest
    stub('/_test/tautulli', ['sessions' => [$session('first'), $session('second')]]);
    same([1 => 1], $ext->enforceStreamLimits(null, [$service], $now), 'two: one over');
    $t = stub('/_test/tautulli', []);
    same('second', $t['terminated'][0]['session_id'] ?? null, 'the newest stopped');
    ok(str_contains((string) ($t['terminated'][0]['message'] ?? ''), 'stream(s) at once'), 'with a message on the screen');
    same('Too many streams at once', mailsTo('customer1@example.com')[0]['subject'] ?? null, 'the customer warned');
});
test('Tautulli: a wrong key or an unreachable Tautulli never puts the key in an error', function () {
    global $STUB;
    $errors = [];
    foreach ([[$STUB . '/tautulli', 'wrong-secret-key'], ['http://127.0.0.1:1', 'tau_test']] as [$url, $key]) {
        try {
            (new \Paymenter\Extensions\Servers\Wizarr\TautulliClient($url, $key, 2))->history(time() - 86400);
            $errors[] = '';
        } catch (\Paymenter\Extensions\Servers\Wizarr\WizarrException $e) {
            $errors[] = $e->getMessage();
        }
    }
    ok(str_contains($errors[0], 'rejected the API key') && !str_contains($errors[0], 'wrong-secret-key'), 'wrong key: says so, without it: ' . $errors[0]);
    ok(str_contains($errors[1], 'Could not reach Tautulli') && !str_contains($errors[1], 'tau_test') && !str_contains($errors[1], 'apikey'), 'unreachable: without the address: ' . $errors[1]);
});
test('Plex: not set up says so; set up, it tests the server and never shows the token in an error', function () {
    global $STUB;
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $keep = \App\Models\Property::$rows;
    ok(!ext()->plexConfigured(), 'not set up');
    $threw = '';
    try {
        ext()->plex();
    } catch (\RuntimeException $e) {
        $threw = $e->getMessage();
    }
    ok(str_contains($threw, 'sign in with Plex'), 'says how: ' . $threw);

    $W::updateGlobalSettings(['plex_url' => $STUB, 'plex_token' => 'plex-token']);
    ok(ext()->plexConfigured(), 'set up');
    same(['name' => 'Home Plex', 'version' => '1.41.0', 'machine' => 'machine-1', 'owner' => 'plex-owner'], ext()->plexTest(), 'tested');
    same('machine-1', $W::storeGet('plex_machine'), 'machine remembered');
    ok(str_starts_with((string) $W::storeGet('settings')['plex_token'], 'enc:'), 'token stored encrypted');

    $error = '';
    try {
        ext()->plexTest($STUB, 'wrong-secret-token');
    } catch (\RuntimeException $e) {
        $error = $e->getMessage();
    }
    ok(str_contains($error, 'did not accept the Plex token') && !str_contains($error, 'wrong-secret-token'), 'a readable error without the token: ' . $error);
    $W::updateGlobalSettings(['plex_token' => '']);
    same('plex-token', ext()->config('plex_token'), 'an empty token keeps the stored one');
    \App\Models\Property::$rows = $keep;
    $W::forgetGlobalSettings();
});
test('Plex: shares next to the customers, problems first; only real shares can be removed', function () {
    global $STUB;
    stub('/_test/reset');
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $keep = \App\Models\Property::$rows;
    $W::updateGlobalSettings(['plex_url' => $STUB, 'plex_token' => 'plex-token']);
    $W::storePut('plex_machine', 'machine-1');
    $owner = fn (string $name, int $service, string $status) => ['customer' => $name, 'product' => 'Plex', 'service' => $service, 'status' => $status, 'email' => strtolower($name) . '@example.com'];
    $inventory = [['key' => 'w1', 'users' => [
        ['id' => 1, 'username' => 'Anna', 'email' => 'ANNA@example.com', 'type' => 'plex', 'server' => 'Plex', 'owner' => $owner('Anna', 7, 'active')],
        ['id' => 2, 'username' => 'freeloader', 'email' => '', 'type' => 'plex', 'server' => 'Plex', 'owner' => $owner('Fred', 8, 'suspended')],
        ['id' => 3, 'username' => 'carl', 'email' => 'carl@example.com', 'type' => 'plex', 'server' => 'Plex', 'owner' => $owner('Carl', 9, 'active')],
        ['id' => 4, 'username' => 'jelly', 'email' => 'jelly@example.com', 'type' => 'jellyfin', 'server' => 'Jellyfin', 'owner' => null],
    ]]];
    $rows = ext()->plexSync($inventory);
    same([['freeloader', 'not_paying', '502'], ['carl', 'not_shared', null], ['anna', 'paying', '501']],
        array_map(fn ($r) => [$r['username'], $r['state'], $r['share_id']], $rows), 'states, problems first; another server\'s share left out');

    stub('/_test/set', ['plex' => ['shares' => array_merge(state()['plex']['shares'], [['id' => 504, 'machineIdentifier' => 'machine-1', 'invitedId' => 9004, 'invited' => ['id' => 9004, 'username' => 'stranger', 'email' => 'stranger@example.com']]])]]);
    same('no_subscription', ext()->plexSync($inventory)[1]['state'], 'a share nobody pays for');

    ext()->plexRemoveShare('502', 'freeloader');
    ok(in_array('plex:unshare:502', array_column(state()['requests'], 'path'), true), 'removed on Plex');
    $threw = false;
    try {
        ext()->plexRemoveShare('503', 'elsewhere'); // another server's share
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    ok($threw, 'only this server\'s shares');
    \App\Models\Property::$rows = $keep;
    $W::forgetGlobalSettings();
});
test('Plex: sign-in PIN, and only private networks are looked on', function () {
    global $STUB;
    stub('/_test/reset');
    $C = \Paymenter\Extensions\Servers\Wizarr\PlexClient::class;
    $pin = $C::startPin('client-1', $STUB . '/plextv');
    same(['4242', 'pin-code'], [$pin['id'], $pin['code']], 'a PIN');
    ok(str_starts_with($pin['url'], 'https://app.plex.tv/auth#?') && str_contains($pin['url'], 'pin-code'), 'the page to approve it');
    $back = $C::startPin('client-1', $STUB . '/plextv', 'https://pay.example.com/admin/paywarr-plex')['url'];
    ok(str_contains($back, 'forwardUrl=' . rawurlencode('https://pay.example.com/admin/paywarr-plex')), 'plex.tv sends the owner back to the Plex page');
    ok(!str_contains($C::startPin('client-1', $STUB . '/plextv', 'javascript:alert(1)')['url'], 'forwardUrl'), 'never anything but a web address');
    same(null, $C::pinToken('client-1', '4242', 'pin-code', $STUB . '/plextv'), 'not approved yet');
    stub('/_test/set', ['plex' => ['pin_token' => 'new-token']]);
    same('new-token', $C::pinToken('client-1', '4242', 'pin-code', $STUB . '/plextv'), 'approved');
    same(null, $C::pinToken('client-1', '../users', 'x', $STUB . '/plextv'), 'only a PIN number');
    same('192.168.1', $C::network('192.168.1.55'), 'from an address');
    same('10.0.0', $C::network('10.0.0'), 'a network');
    same(null, $C::network('8.8.8.8'), 'never a public one');
    same(null, $C::network('plex.example.com'), 'a name is not a network');
});
test('Plex: an XML server response can verify a connection', function () {
    $base = $GLOBALS['STUB'];
    stub('/_test/set', ['plex' => ['xml_identity' => true]]);
    $client = new \Paymenter\Extensions\Servers\Wizarr\PlexClient($base, 'plex-token', 'client-1', $base . '/plextv');
    same(['name' => 'Home Plex', 'version' => '1.41.0', 'machine' => 'machine-1', 'owner' => 'plex-owner'], $client->test(), 'XML media server plus JSON Plex account');
});
test('Plex page: while a sign-in waits, the section itself asks plex.tv again (wire:poll on a Text is not drawn)', function () {
    $code = file_get_contents(dirname(__DIR__) . '/../extensions/Servers/Paywarr/Admin/Pages/PaywarrPlex.php');
    ok(str_contains($code, "Section::make()->extraAttributes(fn () => session()->has('paywarr.plex.pin') ? ['wire:init' => 'plexCheck', 'wire:poll.3s' => 'plexCheck']"), 'the poll is on the section');
    ok(str_contains($code, "Action::make('checkNow')"), 'and a button to check by hand');
});
