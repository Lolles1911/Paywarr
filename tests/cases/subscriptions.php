<?php

/**
 * A subscription from first payment to its end: invitations, overdue, cancellation, refunds, retries, trials, free access.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;


/* ---------- configuration ---------- */
test('testConfig accepts a working host and key', function () {
    same(true, ext()->testConfig(), 'testConfig');
});
test('testConfig names the API key when Wizarr answers 401', function () {
    $result = ext(['api_key' => 'wrong'])->testConfig();
    ok(is_string($result) && str_contains($result, 'API key'), 'got: ' . json_encode($result));
});
test('testConfig explains an unreachable host instead of throwing', function () {
    $result = ext(['host' => 'http://127.0.0.1:1'])->testConfig();
    ok(is_string($result) && str_contains($result, 'Could not reach Wizarr'), 'got: ' . json_encode($result));
});
test('product config offers only verified servers', function () {
    $fields = array_column(ext()->getProductConfig(), null, 'name');
    same('select', $fields['server_ids']['type'], 'server field type');
    same(['1', '2', '4'], array_column($fields['server_ids']['options'], 'value'), 'server options');
    same(true, $fields['server_ids']['multiple'], 'multi select');
    same(['10', '11', '20', '40'], array_column($fields['library_ids']['options'], 'value'), 'library options');
});
test('product page still renders when Wizarr is down', function () {
    $fields = array_column(ext(['host' => 'http://127.0.0.1:1'])->getProductConfig(), null, 'name');
    same('text', $fields['server_ids']['type'], 'falls back to a text field');
    same('text', $fields['library_ids']['type'], 'falls back to a text field');
});

/* ---------- first payment ---------- */
test('first payment creates one single-use invitation and returns the link for the mail', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), $service->propertyArray());

    $invitations = state()['invitations'];
    same(1, count($invitations), 'one invitation');
    $inv = $invitations[0];

    same(false, $inv['unlimited'], 'must be single-use (Wizarr defaults this to true)');
    same(null, $inv['duration'], 'subscription: no expiry on the user');
    same(7, $inv['expires_in_days'], 'link lifetime');
    same([1], $inv['server_ids'], 'server ids sent as integers');
    same([10, 11], $inv['library_ids'], 'library ids');

    same('https://join.example.com/j/' . $inv['code'], $data['invite_url'], 'absolute link built from the public URL');
    same($inv['code'], $data['invite_code'], 'code');
    same('7 days', $data['invite_valid_for'], 'validity text');

    $props = $service->propertyArray();
    same((string) $inv['id'], grantProp($props, 'wizarr_invitation_id'), 'invitation id stored');
    same($data['invite_url'], grantProp($props, 'wizarr_invite_url'), 'link stored');
});
test('running create twice does not hand out a second seat', function () {
    $service = service();
    $first = ext()->createServer($service, settings(), $service->propertyArray());
    $second = ext()->createServer($service, settings(), $service->propertyArray());

    same(1, count(state()['invitations']), 'still one invitation');
    same($first['invite_url'], $second['invite_url'], 'same link returned');
});
test('create after the customer already signed up returns the place to watch, not a new link', function () {
    $service = subscribed(settings());
    $data = ext()->createServer($service, settings(), $service->propertyArray());

    same(1, count(state()['invitations']), 'no new invitation');
    same('https://jellyfin.example.com', $data['invite_url'], 'points at the media server');
});
test('one-time product puts the access period on the Wizarr user', function () {
    $service = service();
    ext()->createServer($service, settings(['access_days' => '365', 'link_lifetime' => 'never']), []);

    $inv = state()['invitations'][0];
    same('365', $inv['duration'], 'duration in days');
    same(null, $inv['expires'], 'link never expires');
});
test('an unsupported link lifetime becomes 7 days, not "never"', function () {
    ext()->createServer(service(), settings(['link_lifetime' => '14']), []);
    same(7, state()['invitations'][0]['expires_in_days'], 'fallback');
});
test('server ids are understood as array, JSON or typed text', function () {
    foreach ([['1', '2'], '[1,2]', '1, 2', '1;2'] as $i => $shape) {
        ext()->createServer(service(10 + $i), settings(['server_ids' => $shape, 'library_ids' => '']), []);
    }
    $invitations = state()['invitations'];
    same(8, count($invitations), 'one invitation per server, for each of the four');
    foreach (array_chunk($invitations, 2) as $pair) {
        same([[1], [2]], array_column($pair, 'server_ids'), 'server ids');
        same([[], []], array_column($pair, 'library_ids'), 'no libraries');
    }
});
test('a product without a server fails with an instruction, before calling Wizarr', function () {
    throws(fn () => ext()->createServer(service(), settings(['server_ids' => '']), []), 'no media server selected', 'missing server');
    same(0, count(state()['invitations']), 'nothing created');
});
test('an unverified server is reported with Wizarr\'s own reason', function () {
    throws(fn () => ext()->createServer(service(), settings(['server_ids' => ['3']]), []), 'not found or not verified', 'unverified server');
});

/* ---------- client area ---------- */
test('client area shows the sign-up button while the invitation is unused', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    $actions = ext()->getActions($service, settings(), $service->propertyArray());

    same(['text:Status=Waiting for you to create your user', 'button:Create your user', 'button:Problems? Get a new link'], labels($actions), 'actions');
    same($data['invite_url'], acts($actions)[1]['url'], 'button target');
});
test('client area switches to "active" once redeemed, and then stops calling Wizarr', function () {
    $service = subscribed(settings());

    $actions = ext()->getActions($service, settings(), $service->propertyArray());
    same(['text:Status=Active', 'text:Username=mette', 'button:Reset password', 'button:Open the media library'], labels($actions), 'actions');
    same('1:mette:jellyfin', grantProp($service, 'wizarr_users'), 'user recorded with its server type');

    stub('/_test/clear-requests');
    ext()->getActions($service, settings(), $service->propertyArray());
    same(0, count(state()['requests']), 'no HTTP calls on later page views');
});
test('client area still shows the stored link when Wizarr is down', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);
    $actions = ext(['host' => 'http://127.0.0.1:1'])->getActions($service, settings(), $service->propertyArray());

    same($data['invite_url'], acts($actions)[1]['url'], 'stored link');
});
test('an expired link can be renewed by the customer', function () {
    $service = service();
    $old = ext()->createServer($service, settings(), []);
    stub('/_test/expire', ['code' => $old['invite_code']]);

    $actions = ext()->getActions($service, settings(), $service->propertyArray());
    same(['text:Status=Your invitation link has expired', 'button:Get a new invitation link'], labels($actions), 'actions');
    same('renewInvitation', acts($actions)[1]['function'], 'button calls the extension');

    $url = ext()->renewInvitation($service, settings(), $service->propertyArray());
    $invitations = state()['invitations'];
    same(1, count($invitations), 'old one removed, one new');
    ok($invitations[0]['code'] !== $old['invite_code'], 'a different code');
    same('https://join.example.com/j/' . $invitations[0]['code'], $url, 'redirect target');
    same($url, grantProp($service, 'wizarr_invite_url'), 'new link stored');
});
test('renewing cannot be used to get a second seat', function () {
    $service = subscribed(settings());
    $url = ext()->renewInvitation($service, settings(), $service->propertyArray());

    same('https://jellyfin.example.com', $url, 'sent to the media server');
    same(1, count(state()['invitations']), 'no new invitation');
});

/* ---------- overdue / paid again ---------- */
test('Jellyfin: overdue disables the user, paying enables the same user again', function () {
    $service = subscribed(settings());

    ext()->suspendServer($service, settings(), $service->propertyArray());
    $user = state()['users'][0];
    same(true, $user['is_disabled'], 'disabled, not deleted');

    ext()->unsuspendServer($service, settings(), $service->propertyArray());
    same(false, state()['users'][0]['is_disabled'], 'enabled again');
    same(1, count(state()['invitations']), 'no new invitation needed');
    same(0, count(NotificationHelper::$sent), 'no mail needed');
});
test('media server offline during suspension: Wizarr deletes the user, paying re-invites', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['server_id' => 1, 'offline' => true]);

    ext()->suspendServer($service, settings(), $service->propertyArray());
    same(0, count(state()['users']), 'Wizarr fell back to deleting');
    ok(grantProp($service, 'wizarr_users') === null, 'deleted user is not remembered');

    stub('/_test/set', ['server_id' => 1, 'offline' => false]);
    ext()->unsuspendServer($service, settings(), $service->propertyArray());
    same(1, count(state()['invitations']), 'one fresh invitation');
    same(false, state()['invitations'][0]['used'], 'unused, so the customer can sign up again');
    same(1, count(NotificationHelper::$sent), 'customer is told');
});
test('overdue before ever signing up withdraws the link; paying issues a new one', function () {
    $service = service();
    $data = ext()->createServer($service, settings(), []);

    ext()->suspendServer($service, settings(), $service->propertyArray());
    same(0, count(state()['invitations']), 'link withdrawn');
    same(['wizarr_servers' => '1'], $service->propertyArray(), 'nothing left on the service but which server it has');
    ok(isset(redeem($data['invite_code'], 'mette')['error']), 'old link no longer works');

    ext()->unsuspendServer($service, settings(), $service->propertyArray());
    same(1, count(state()['invitations']), 'new invitation');
    same(1, count(NotificationHelper::$sent), 'mailed');
});
test('paying while an unused link is still valid changes nothing', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    stub('/_test/clear-requests');

    ext()->unsuspendServer($service, settings(), $service->propertyArray());
    same(1, count(state()['invitations']), 'same invitation');
    same(0, count(NotificationHelper::$sent), 'no mail');
});
test('a mail failure on re-invite does not fail the job', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    ext()->suspendServer($service, settings(), $service->propertyArray());

    NotificationHelper::$fail = true;
    same(true, ext()->unsuspendServer($service, settings(), $service->propertyArray()), 'unsuspend succeeds');
    same(1, count(state()['invitations']), 'invitation exists');
    ok(grantProp($service, 'wizarr_invite_url') !== null, 'link is in the client area');
    same(1, count(Log::$warnings), 'problem is logged');
});

/* ---------- cancellation ---------- */
test('cancelling deletes the user and the invitation, and leaves nothing behind', function () {
    $service = subscribed(settings());

    ext()->terminateServer($service, settings(), $service->propertyArray());
    $state = state();
    same(0, count($state['users']), 'user deleted');
    same(0, count($state['invitations']), 'invitation deleted');
    same([], $service->propertyArray(), 'service properties cleared');
});
test('cancelling twice is harmless', function () {
    $service = subscribed(settings());
    $before = $service->propertyArray();

    ext()->terminateServer($service, settings(), $before);
    ext()->terminateServer($service, settings(), $before); // same stale snapshot, as a retried job would have
    same(0, count(state()['users']), 'still gone');
});
test('cancelling before signing up removes the unused link', function () {
    $service = service();
    ext()->createServer($service, settings(), []);

    ext()->terminateServer($service, settings(), $service->propertyArray());
    same(0, count(state()['invitations']), 'link removed');
});
test('cancelling a suspended subscription still finds the disabled user', function () {
    $service = subscribed(settings());
    ext()->suspendServer($service, settings(), $service->propertyArray());

    ext()->terminateServer($service, settings(), $service->propertyArray());
    same(0, count(state()['users']), 'deleted');
});
test('a pre-1.11 invitation for two servers removes the user from both', function () {
    $both = settings(['server_ids' => ['1', '2'], 'library_ids' => '']);
    $service = legacySubscription($both);
    same(2, count(state()['users']), 'one user per server');

    ext()->terminateServer($service, $both, $service->propertyArray());
    same(0, count(state()['users']), 'both removed');
});

/* ---------- not touching the wrong person ---------- */
test('other customers are never touched', function () {
    $a = subscribed(settings(), 'mette', service(1, 'mette@example.com'));
    $b = subscribed(settings(), 'anders', service(2, 'anders@example.com'));

    ext()->suspendServer($a, settings(), $a->propertyArray());
    $users = array_column(state()['users'], 'is_disabled', 'username');
    same(['mette' => true, 'anders' => false], $users, 'only mette suspended');

    ext()->terminateServer($a, settings(), $a->propertyArray());
    same(['anders'], array_column(state()['users'], 'username'), 'only mette deleted');
    same(1, count(state()['invitations']), "anders' invitation untouched");
});
test('an existing account with the same e-mail address is left alone', function () {
    // The customer already had access (say, as a friend) before subscribing,
    // and signed up for the subscription under a second username.
    stub('/_test/add-user', ['username' => 'mette-gammel', 'email' => 'mette@example.com']);
    $service = subscribed(settings(), 'mette');

    ext()->terminateServer($service, settings(), $service->propertyArray());
    same(['mette-gammel'], array_column(state()['users'], 'username'), 'only the subscription user is removed');
});
test('same username on a server the invitation does not cover is left alone', function () {
    stub('/_test/add-user', ['username' => 'mette', 'server_id' => 2]); // unrelated Plex account
    $service = subscribed(settings(), 'mette');                         // Jellyfin subscription

    ext()->terminateServer($service, settings(), $service->propertyArray());
    $left = state()['users'];
    same(1, count($left), 'one user left');
    same(2, $left[0]['server_id'], 'the Plex account');
});
test('a recorded user id that now belongs to someone else is not trusted', function () {
    $service = service();
    // Recorded earlier; meanwhile that user was removed and the id reused.
    $service->properties()->updateOrCreate(['key' => 'wizarr_users'], ['name' => 'Wizarr users', 'value' => '1:mette']);
    stub('/_test/add-user', ['username' => 'anders']); // gets id 1

    ext()->terminateServer($service, settings(), $service->propertyArray());
    same(['anders'], array_column(state()['users'], 'username'), 'anders survives');
});
test('works when Wizarr reports used_by as a username, as its docs say', function () {
    stub('/_test/set', ['used_by_mode' => 'username']);
    $service = subscribed(settings());

    ext()->suspendServer($service, settings(), $service->propertyArray());
    same(true, state()['users'][0]['is_disabled'], 'found and disabled');
});
test('the user is still found after the invitation record was cleaned up in Wizarr', function () {
    $service = subscribed(settings());
    ext()->getActions($service, settings(), $service->propertyArray()); // records the user
    $state = state();
    // an admin deletes the used invitation from Wizarr's list
    $curl = curl_init($GLOBALS['STUB'] . '/api/invitations/' . $state['invitations'][0]['id']);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['X-API-Key: stub-key'], CURLOPT_PROXY => '']);
    curl_exec($curl);
    curl_close($curl);

    ext()->terminateServer($service, settings(), $service->propertyArray());
    same(0, count(state()['users']), 'deleted via the recorded user');
});

/* ---------- forgotten password ---------- */
test('reset button sends the customer to Wizarr\'s reset page for their own user', function () {
    $service = subscribed(settings());
    ext()->getActions($service, settings(), $service->propertyArray()); // records the user

    $url = ext()->resetPassword($service, settings(), $service->propertyArray());
    $tokens = resetTokens();
    same(1, count($tokens), 'one live reset link');
    same(1, $tokens[0]['user_id'], "for the subscription's user");
    same('https://join.example.com/reset/' . $tokens[0]['code'], $url, 'absolute link on the public URL');
});
test('works before the client area was ever opened', function () {
    $service = subscribed(settings()); // nothing recorded yet, only used_by on the invitation
    ext()->resetPassword($service, settings(), $service->propertyArray());
    same(1, resetTokens()[0]['user_id'], 'found through the invitation');
});
test('clicking twice leaves exactly one working link', function () {
    $service = subscribed(settings());
    $first = ext()->resetPassword($service, settings(), $service->propertyArray());
    $second = ext()->resetPassword($service, settings(), $service->propertyArray());

    ok($first !== $second, 'a new link');
    same(1, count(resetTokens()), 'the old one is no longer valid');
    ok(str_ends_with($second, resetTokens()[0]['code']), 'the newest one is the live one');
});
test('a reset never touches another customer', function () {
    $a = subscribed(settings(), 'mette', service(1, 'mette@example.com'));
    $b = subscribed(settings(), 'anders', service(2, 'anders@example.com'));

    ext()->resetPassword($b, settings(), $b->propertyArray());
    $tokens = resetTokens();
    same(1, count($tokens), 'one link');
    same('anders', array_column(state()['users'], 'username', 'id')[$tokens[0]['user_id']], "anders' own user");
});
test('a stale user record whose id now belongs to someone else gets no link', function () {
    $service = service();
    $service->properties()->updateOrCreate(['key' => 'wizarr_users'], ['name' => 'Wizarr users', 'value' => '1:mette:jellyfin']);
    stub('/_test/add-user', ['username' => 'anders']); // gets id 1

    tellsCustomer(fn () => ext()->resetPassword($service, settings(), $service->propertyArray()), 'Contact us', 'refused');
    same([], resetTokens(), 'no link created for anders');
});
test('a product on Jellyfin and Plex shows the name once and resets the Jellyfin user', function () {
    $both = settings(['server_ids' => ['1', '2'], 'library_ids' => '']);
    $service = subscribed($both);

    $actions = ext()->getActions($service, $both, $service->propertyArray());
    ok(in_array('text:Username=mette', labels($actions), true), 'name shown once: ' . json_encode(labels($actions)));

    ext()->resetPassword($service, $both, $service->propertyArray());
    $users = array_column(state()['users'], 'server_id', 'id');
    same(1, $users[resetTokens()[0]['user_id']], 'the Jellyfin user (server 1)');
});
test('records stored by version 1.0.0 still get the button and work', function () {
    $service = legacySubscription(settings());
    $service->properties()->updateOrCreate(['key' => 'wizarr_users'], ['name' => 'Wizarr users', 'value' => '1:mette']);

    $actions = ext()->getActions($service, settings(), $service->propertyArray());
    ok(in_array('button:Reset password', labels($actions), true), 'button offered');

    ext()->resetPassword($service, settings(), $service->propertyArray());
    same(1, resetTokens()[0]['user_id'], 'link created');
});
test('Wizarr down: the customer gets a short notice, not an error page', function () {
    $service = subscribed(settings());
    ext()->getActions($service, settings(), $service->propertyArray());

    tellsCustomer(
        fn () => ext(['host' => 'http://127.0.0.1:1'])->resetPassword($service, settings(), $service->propertyArray()),
        'try again shortly',
        'friendly message',
    );
    same(1, count(Log::$warnings), 'the real reason is logged for you');
});
test('a reset link is not offered before the customer has a user', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    $actions = ext()->getActions($service, settings(), $service->propertyArray());
    ok(!in_array('button:Reset password', labels($actions), true), 'no reset while the invite is unused');
});

/* ---------- safety net: retry failed suspensions/terminations ---------- */
test('a suspension that failed is finished by the hourly retry', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['fail_next' => 10]);            // Wizarr down while Paymenter suspends
    ok(tryHook(fn () => ext()->suspendServer($service, settings(), $service->propertyArray())) !== null, 'the job fails');
    $service->status = 'suspended';                     // Paymenter marks it suspended anyway
    same('suspend', $service->propertyArray()['wizarr_pending'] ?? null, 'marker left behind');
    same(false, state()['users'][0]['is_disabled'], 'customer still has access');

    stub('/_test/set', ['fail_next' => 0]);             // Wizarr is back
    $result = ext()->retryPending([$service], hookRunner(settings()));
    same(['retried' => 1, 'failed' => 0, 'errors' => []], $result, 'retried once');
    same(true, state()['users'][0]['is_disabled'], 'access closed');
    ok(!isset($service->propertyArray()['wizarr_pending']), 'marker cleared');
});
test('a suspension that worked leaves no marker, so the retry never touches it', function () {
    $service = subscribed(settings());
    ext()->suspendServer($service, settings(), $service->propertyArray());
    $service->status = 'suspended';
    ok(!isset($service->propertyArray()['wizarr_pending']), 'no marker');

    $calls = 0;
    // Paymenter only hands over services with a marker; even if it handed this one over, nothing runs.
    ext()->retryPending([], function () use (&$calls) { $calls++; });
    same(0, $calls, 'no work');
});
test('paying before the retry cancels it', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['fail_next' => 10]);
    tryHook(fn () => ext()->suspendServer($service, settings(), $service->propertyArray()));
    stub('/_test/set', ['fail_next' => 0]);

    // Customer pays: Paymenter unsuspends and the service is active again.
    ext()->unsuspendServer($service, settings(), $service->propertyArray());
    $service->status = 'active';
    ok(!isset($service->propertyArray()['wizarr_pending']), 'unsuspend clears the marker');

    // Even a stale marker on an active service is dropped without action.
    $service->properties()->updateOrCreate(['key' => 'wizarr_pending'], ['name' => 'x', 'value' => 'suspend']);
    $calls = 0;
    ext()->retryPending([$service], function () use (&$calls) { $calls++; });
    same(0, $calls, 'nothing re-suspended');
    ok(!isset($service->propertyArray()['wizarr_pending']), 'stale marker removed');
    same(false, state()['users'][0]['is_disabled'], 'paying customer keeps access');
});
test('a termination that failed is finished by the retry', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['fail_next' => 10]);
    ok(tryHook(fn () => ext()->terminateServer($service, settings(), $service->propertyArray())) !== null, 'the job fails');
    $service->status = 'cancelled';
    same(1, count(state()['users']), 'user still there');

    stub('/_test/set', ['fail_next' => 0]);
    ext()->retryPending([$service], hookRunner(settings()));
    same(0, count(state()['users']), 'user removed');
    ok(!isset($service->propertyArray()['wizarr_pending']), 'marker cleared');
});
test('a retry that still fails is logged and kept for the next hour', function () {
    $service = subscribed(settings());
    stub('/_test/set', ['fail_next' => 100]);
    tryHook(fn () => ext()->suspendServer($service, settings(), $service->propertyArray()));
    $service->status = 'suspended';

    $result = ext()->retryPending([$service], hookRunner(settings()));
    same([1, 0, [1]], [$result['failed'], $result['retried'], array_keys($result['errors'])], 'counted as failed, with the reason');
    same('suspend', $service->propertyArray()['wizarr_pending'] ?? null, 'marker kept');
    same(1, count(Log::$warnings), 'logged');
    stub('/_test/set', ['fail_next' => 0]);
});
test('a marker that does not match the status is dropped, not acted on', function () {
    $service = subscribed(settings());
    $service->status = 'suspended';
    $service->properties()->updateOrCreate(['key' => 'wizarr_pending'], ['name' => 'x', 'value' => 'terminate']);

    $calls = 0;
    ext()->retryPending([$service], function () use (&$calls) { $calls++; });
    same(0, $calls, 'no termination of a merely suspended service');
    same(1, count(state()['users']), 'user untouched');
});

/* ---------- refunds ---------- */
test('refund: an invoice refunded in full suspends the access it paid for', function () {
    $service = wizarrService(41);
    $suspended = [];
    $result = ext()->afterRefund(refundedInvoice([$service], [transaction(99, 99)]), function ($s) use (&$suspended) { $suspended[] = $s->id; });
    same([41], $result, 'reported');
    same([41], $suspended, 'suspended');
});
test('refund: a partial refund, or one of two payments refunded, changes nothing', function () {
    $spy = function () { throw new RuntimeException('must not suspend'); };
    same([], ext()->afterRefund(refundedInvoice([wizarrService(42)], [transaction(99, 20)]), $spy), 'partial');
    same([], ext()->afterRefund(refundedInvoice([wizarrService(43)], [transaction(99, 99), transaction(99, 0)]), $spy), 'double charge, one refunded');
    same([], ext()->afterRefund(refundedInvoice([wizarrService(44)], [transaction(99, 99, 'succeeded', false)]), $spy), 'a later change to a refunded payment (e.g. its fee) is not a new refund');
    same([], ext()->afterRefund(refundedInvoice([wizarrService(45)], [transaction(99, 99, 'failed')]), $spy), 'nothing was paid');
});
test('refund: the setting, other products, upgrades and inactive services are left alone', function () {
    $spy = function () { throw new RuntimeException('must not suspend'); };
    same([], ext()->afterRefund(refundedInvoice([wizarrService(46, ['refund_action' => 'nothing'])], [transaction(99, 99)]), $spy), '"Do nothing"');
    same([], ext()->afterRefund(refundedInvoice([wizarrService(47, [], 'Pterodactyl')], [transaction(99, 99)]), $spy), 'another extension');
    same([], ext()->afterRefund(refundedInvoice([wizarrService(48)], [transaction(99, 99)], 'App\Models\ServiceUpgrade'), $spy), 'an upgrade (e.g. Seerr)');
    $suspended = wizarrService(49);
    $suspended->status = 'suspended';
    same([], ext()->afterRefund(refundedInvoice([$suspended], [transaction(99, 99)]), $spy), 'already suspended');
});
test('refund: Paymenter\'s status enum is understood, and cents do not count as kept', function () {
    $status = \App\Enums\InvoiceTransactionStatus::Succeeded;
    ok(ext()->fullyRefunded([transaction(99.99, 99.99, $status)]), 'enum status');
    ok(ext()->fullyRefunded([transaction(10.10, 10.1)]), 'float rounding');
    ok(!ext()->fullyRefunded([transaction(10.10, 10.09)]), 'a cent kept is a partial refund');
    ok(!ext()->fullyRefunded([]), 'no payments');
});

/* ---------- trial products ---------- */
test('trial: only for customers who never had a trial or a subscription', function () {
    same(null, ext()->trialRefusal([]), 'new customer');
    same('The trial is for new customers only.', ext()->trialRefusal(['paid']), 'paid before');
    same('You have already had a trial.', ext()->trialRefusal(['trial']), 'trial before');
});
test('trial: one per server, so Silo and Jellyfin can each be tried once', function () {
    $user = new User('mette@example.com');
    $on = function (int $id, int $server, bool $trial, string $extension = 'Wizarr') use ($user) {
        $service = new Service($id, $user);
        $service->product = (object) ['server_id' => $server, 'server' => (object) ['id' => $server, 'extension' => $extension], 'settings' => $trial ? trialSettings() : settings()];

        return $service;
    };
    $jellyfinTrial = $on(1, 10, true);
    same([], ext()->trialHistory($jellyfinTrial, [$jellyfinTrial]), 'first trial');
    $siloTrial = $on(2, 20, true);
    same([], ext()->trialHistory($siloTrial, [$jellyfinTrial, $siloTrial]), 'a Silo trial after a Jellyfin trial (both in one cart, too)');
    same(['trial'], ext()->trialHistory($on(3, 10, true), [$jellyfinTrial, $siloTrial]), 'Jellyfin again: refused');
    same(['paid'], ext()->trialHistory($on(4, 20, true), [$on(5, 20, false)]), 'paid on Silo before: no Silo trial');
    same([], ext()->trialHistory($on(6, 10, true), [$on(7, 20, false), $on(8, 10, false, 'Pterodactyl')]), 'paid elsewhere does not count');
});
test('trial: never gets a Wizarr expiry, even if "Access expires after" is filled in', function () {
    ext()->createServer(service(), trialSettings(['access_days' => '7']), []);
    same(null, state()['invitations'][0]['duration'], 'no duration: the extension ends the trial, Wizarr must not');
});
test('trial: nothing starts before the customer has created their user', function () {
    $service = service();
    ext()->createServer($service, trialSettings(), []);
    same('none', ext()->processTrial($service, trialSettings(), $service->propertyArray()), 'not started');
    ok(!isset($service->propertyArray()['trial_ends_at']), 'no end date');
});
test('trial: the clock starts at the user\'s creation in Wizarr, not at purchase', function () {
    $service = trialService(ago: 3 * 86400);                       // created 3 days ago
    $ends = strtotime($service->propertyArray()['trial_ends_at'] ?? '');
    ok(abs($ends - (time() + 4 * 86400)) < 120, 'ends 4 days from now: ' . date(DATE_ATOM, $ends));
});
test('trial: a user recorded before the clock existed gets an end date on the next page view', function () {
    $service = service();
    $product = trialSettings();
    $data = ext()->createServer($service, $product, []);
    redeem($data['invite_code'], 'mette');
    // recorded by an older version: users known, no clock
    $service->properties()->updateOrCreate(['key' => 'wizarr_users'], ['name' => 'x', 'value' => '1:mette:jellyfin']);
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => $product];

    $actions = labels(ext()->getActions($service, $product, $service->propertyArray()));
    ok((bool) array_filter($actions, fn ($a) => str_starts_with($a, 'text:Trial=')), 'shown at once: ' . json_encode($actions));
    ok(isset($service->propertyArray()['trial_ends_at']), 'clock stored');
});
test('trial: time left reads naturally', function () {
    $w = ext();
    same('7 days left', $w->remainingText(7 * 86400 - 60), 'just started');
    same('2 days left', $w->remainingText(36 * 3600), 'a day and a half');
    same('1 day left', $w->remainingText(30 * 3600), 'a bit over a day');
    same('5 hours left', $w->remainingText(5 * 3600 + 120), 'the last day');
    same('1 hour left', $w->remainingText(3600), 'singular');
    same('less than an hour left', $w->remainingText(20 * 60), 'the last hour');
    same('ended', $w->remainingText(0), 'over');
});
test('trial: the box shows the time left during the whole trial', function () {
    $service = trialService(ago: 2 * 86400);                        // 5 days left
    $state = ext()->bannerState($service, $service->propertyArray());
    same('trial', $state['state'] ?? null, 'trial box');
    same('5 days left', $state['remaining'] ?? null, 'time left');
    same('trial', ext()->liveBannerState($service, $service->propertyArray())['state'], 'the live check keeps it');

    $html = ext()->bannerHtml($state + ['serviceUrl' => '/s', 'statusUrl' => '/w', 'shopUrl' => '/#subscriptions']);
    ok(str_contains($html, '<span data-remaining>5 days left</span>'), 'printed in the box');
});
test('trial: no trial box for a normal subscription with a user', function () {
    $service = subscribed(settings());
    ext()->getActions($service, settings(), $service->propertyArray());
    same(null, ext()->bannerState($service, $service->propertyArray()), 'nothing to say');
});
test('trial: the end date and a "continue" button are shown in the client area', function () {
    $service = trialService();
    $actions = labels(ext()->getActions($service, trialSettings(), $service->propertyArray()));
    ok((bool) array_filter($actions, fn ($a) => str_starts_with($a, 'text:Trial=')), json_encode($actions));
    ok(in_array('button:Continue with a subscription', $actions, true), 'continue button');
});
test('trial: at the end the user is disabled (not deleted) and the trial is closed', function () {
    $service = trialService(ago: 8 * 86400);                       // created 8 days ago: over
    same('cancelled', $service->status, 'closed already when the clock started');
    $user = state()['users'][0];
    same(true, $user['is_disabled'], 'disabled');
    ok(isset($service->propertyArray()['trial_ended_at']), 'end recorded');
    ok(grantProp($service, 'wizarr_users') !== null, 'user kept for a purchase');
});
test('trial: not bought within 30 days -> the user is deleted', function () {
    $service = trialService(ago: 8 * 86400);
    $ended = strtotime($service->propertyArray()['trial_ended_at']);
    same('none', ext()->processTrial($service, trialSettings(), $service->propertyArray(), $ended + 29 * 86400), 'kept on day 29');
    same('cleaned', ext()->processTrial($service, trialSettings(), $service->propertyArray(), $ended + 31 * 86400), 'deleted on day 31');
    same([], state()['users'], 'gone from Wizarr');
});
test('trial -> paid after the trial ended: same user switched back on, no new invitation', function () {
    $trial = trialService(ago: 8 * 86400);
    $paid = paidService($trial);
    $invitationsBefore = count(state()['invitations']);

    ext()->createServer($paid, settings(), $paid->propertyArray());
    same($invitationsBefore, count(state()['invitations']), 'no new invitation');
    same(false, state()['users'][0]['is_disabled'], 'enabled again');
    same('1:mette:jellyfin', grantProp($paid, 'wizarr_users'), 'user now on the paid subscription');
    same('99', $trial->propertyArray()['trial_converted_to'] ?? null, 'trial marked as bought');
    ok(grantProp($trial, 'wizarr_users') === null, 'the trial lets go of the user');

    // the 30-day clean-up must never touch the bought user
    same('none', ext()->processTrial($trial, trialSettings(), $trial->propertyArray(), time() + 60 * 86400), 'no clean-up');
    same(1, count(state()['users']), 'still there');
});
test('trial -> paid on another server: the trial is left alone', function () {
    $trial = trialService(ago: 8 * 86400);
    $trial->product->server_id = 10;
    $paid = paidService($trial);
    $paid->product->server_id = 20; // e.g. Silo after a Jellyfin trial
    ok(!ext()->adoptTrialUser($paid), 'not adopted');
    same(null, $trial->propertyArray()['trial_converted_to'] ?? null, 'trial not marked as bought');
    same(true, state()['users'][0]['is_disabled'], 'the trial user stays disabled');
});
test('trial -> paid during the trial: the trial is closed, the user keeps watching', function () {
    $trial = trialService(ago: 86400);
    same('active', $trial->status, 'trial running');
    $paid = paidService($trial);

    ext()->createServer($paid, settings(), $paid->propertyArray());
    same('cancelled', $trial->status, 'trial closed');
    same(false, state()['users'][0]['is_disabled'], 'never disabled');
    same('none', ext()->processTrial($trial, trialSettings(), $trial->propertyArray(), time() + 30 * 86400), 'trial end does nothing any more');
    same(false, state()['users'][0]['is_disabled'], 'still enabled');
});
test('trial -> paid on Plex: cannot be switched back on, so a normal invitation is sent', function () {
    $trial = trialService(ago: 8 * 86400, productOverrides: ['server_ids' => ['2'], 'library_ids' => '']);
    $paid = paidService($trial);
    $before = count(state()['invitations']);
    $data = ext()->createServer($paid, settings(['server_ids' => ['2'], 'library_ids' => '']), $paid->propertyArray());
    same($before + 1, count(state()['invitations']), 'new invitation');
    ok(str_contains($data['invite_url'], '/j/'), 'link in the mail');
});
test('trial: "your trial is over" box for two weeks, not after a purchase', function () {
    $trial = trialService(ago: 8 * 86400);
    same('trial_over', ext()->trialOverState($trial->user)['state'] ?? null, 'shown');
    same(null, ext()->trialOverState($trial->user, time() + 15 * 86400), 'gone after two weeks');

    paidService($trial);
    ext()->createServer($trial->user->serviceList[1], settings(), []);
    same(null, ext()->trialOverState($trial->user), 'not after buying');
});
test('a subscription that took over a trial user is never invited again (retried job)', function () {
    $trial = trialService(ago: 8 * 86400);
    $paid = paidService($trial);
    ext()->createServer($paid, settings(), $paid->propertyArray());
    $before = count(state()['invitations']);

    ext()->createServer($paid, settings(), $paid->propertyArray()); // the queue runs it again
    same($before, count(state()['invitations']), 'no invitation for a customer who already has a user');
});
test('createServer twice after a user exists never invites again', function () {
    $service = subscribed(settings());
    ext()->getActions($service, settings(), $service->propertyArray());
    $before = count(state()['invitations']);
    ext()->createServer($service, settings(), $service->propertyArray());
    same($before, count(state()['invitations']), 'no new invitation');
});

/* ---------- customer deleted in Paymenter ---------- */
test('deleting a customer removes their access everywhere first', function () {
    $service = customerWithRole();                                   // Discord linked, role on product
    ext(discordSettings())->createServer($service, settings(['discord_role_id' => '500']), []);
    redeem(grantProp($service, 'wizarr_invite_code'), 'mette');
    ext()->getActions($service, settings(), $service->propertyArray());
    same(['500'], memberRoles(), 'had the role');

    $failed = ext(discordSettings())->removeAccessForUser($service->user, terminateLikePaymenter());
    same([], $failed, 'nothing failed');
    same([], state()['users'], 'Wizarr/Jellyfin user gone');
    same([], state()['invitations'], 'invitation gone');
    same([], memberRoles(), 'Discord role taken back');
});
test('deleting a customer whose invitation was never used removes the link', function () {
    $service = service();
    ext()->createServer($service, settings(), []);
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => settings()];
    $service->user->serviceList = [$service];

    same([], ext()->removeAccessForUser($service->user, fn ($s) => ext()->terminateServer($s, settings(), $s->propertyArray())), 'ok');
    same([], state()['invitations'], 'link gone');
});
test('Wizarr down: the deletion is refused and nothing is half-done', function () {
    $service = customerWithRole();
    ext(discordSettings())->createServer($service, settings(['discord_role_id' => '500']), []);
    redeem(grantProp($service, 'wizarr_invite_code'), 'mette');
    ext()->getActions($service, settings(), $service->propertyArray());
    stub('/_test/set', ['fail_next' => 100]);

    $failed = ext(discordSettings())->removeAccessForUser($service->user, terminateLikePaymenter());
    same(1, count($failed), 'reported');
    ok(str_contains($failed[0], 'subscription #'), $failed[0]);
    stub('/_test/set', ['fail_next' => 0]);
    same(['500'], memberRoles(), 'role left alone, since the customer is kept');
    same(1, count(state()['users']), 'user still there to retry');
});
test('other products than Wizarr are left to Paymenter', function () {
    $service = service();
    $service->product = (object) ['server' => (object) ['extension' => 'Pterodactyl'], 'settings' => []];
    $service->user->serviceList = [$service];
    $calls = 0;
    same([], ext()->removeAccessForUser($service->user, function () use (&$calls) { $calls++; }), 'ok');
    same(0, $calls, 'not touched');
});

/* ---------- free access ---------- */
test('free access: who is free, the rules, warned, then removed; watching again or exempt keeps them', function () {
    \App\Models\Property::$rows = [];
    $now = time();
    $day = 86400;
    $free = wizarrService(110); $free->user->id = $free->user_id = 110; $free->price = 0; $free->created_at = date('Y-m-d H:i:s', $now - 100 * $day);
    $free->properties()->updateOrCreate(['key' => 'wizarr_users:1'], ['name' => 'x', 'value' => '50:freja:plex']);
    $paid = wizarrService(111); $paid->user->id = $paid->user_id = 111; $paid->price = 9.0;
    $trial = wizarrService(112); $trial->price = 0; $trial->product->settings = settings(['trial_days' => '7']);
    $product = wizarrService(113); $product->price = 5.0; $product->product->settings = settings(['free_access' => '1']); $product->user->id = $product->user_id = 113;
    $backend = ['key' => 'wizarr|x', 'ok' => true, 'server_id' => 1, 'kind' => 'wizarr', 'users' => [
        ['id' => 7, 'username' => 'oldfriend', 'email' => 'old@example.com', 'server' => 'Jellyfin', 'type' => 'jellyfin', 'created' => date(DATE_ATOM, $now - 200 * $day), 'disabled' => false, 'owner' => null],
        ['id' => 8, 'username' => 'newbie', 'email' => '', 'server' => 'Jellyfin', 'type' => 'jellyfin', 'created' => date(DATE_ATOM, $now - 3 * $day), 'disabled' => false, 'owner' => null],
        ['id' => 9, 'username' => 'mette', 'email' => '', 'server' => 'Jellyfin', 'type' => 'jellyfin', 'created' => '', 'disabled' => false, 'owner' => ['service' => 1]],
    ]];
    $members = ext()->freeMembers([$backend], [$free, $paid, $trial, $product]);
    same(['service:110', 'service:113', 'user:wizarr|x|7', 'user:wizarr|x|8'], array_keys($members), 'free subscriptions (price 0, or "Free access"), and users without one; not trials, paid or owned users');

    \Paymenter\Extensions\Servers\Wizarr\Wizarr::setFreeRules(['enabled' => true, 'days' => 30, 'warn_days' => 7, 'grace_days' => 14, 'delete_days' => 30]);
    $plays = ['plex|freja' => $now - 40 * $day, 'jellyfin|oldfriend' => $now - 5 * $day];
    $rows = ext()->freeRows($members, $plays, $now);
    same(['idle', 'active', 'new'], [$rows['service:110']['status'], $rows['user:wizarr|x|7']['status'], $rows['user:wizarr|x|8']['status']], 'idle 40 days; watched 5 days ago; new');

    $did = [];
    $act = function ($action, $row) use (&$did) { $did[] = $action . ' ' . $row['name']; return true; };
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::setFreeExempt('service:113', true);
    ext()->runFreeAccess($members, $plays, $now, $act);
    same(['warn customer110@example.com'], array_values(array_filter($did, fn ($d) => str_contains($d, '110'))), 'warned first');
    ok(!array_filter($did, fn ($d) => str_contains($d, '113')), 'the exempt one is left alone');
    ext()->runFreeAccess($members, $plays, $now + 3 * $day, $act);
    same(1, count(array_filter($did, fn ($d) => str_contains($d, '110'))), 'not removed before the warning days are over');
    ext()->runFreeAccess($members, $plays, $now + 8 * $day, $act);
    same('remove customer110@example.com', end($did), 'removed after them');

    $did = [];
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::storePut('free_state', []);
    $members2 = ['user:wizarr|x|7' => $members['user:wizarr|x|7']];
    $old = ['jellyfin|oldfriend' => $now - 60 * $day];
    ext()->runFreeAccess($members2, $old, $now, $act);
    ext()->runFreeAccess($members2, ['jellyfin|oldfriend' => $now + $day], $now + 2 * $day, $act);
    same([], \Paymenter\Extensions\Servers\Wizarr\Wizarr::storeGet('free_state'), 'watched after the warning: back to normal');
    ext()->runFreeAccess($members2, $old, $now + 3 * $day, $act);
    ext()->runFreeAccess($members2, $old, $now + 11 * $day, $act);
    same('Switched off', substr(\Paymenter\Extensions\Servers\Wizarr\Wizarr::freeLog()[0]['what'], 0, 12), 'a Jellyfin user switched off');
    ext()->runFreeAccess($members2, $old, $now + 42 * $day, $act);
    same('delete oldfriend', end($did), 'deleted 30 days later');

    \Paymenter\Extensions\Servers\Wizarr\Wizarr::setFreeRules(['enabled' => false]);
    same([], ext()->runFreeAccess($members, $plays, $now, fn () => throw new RuntimeException('off')), 'off: nothing');
    \App\Models\Property::$rows = [];
});
test('move to paid: the filter, the plan and price, and users without an account lose the access at the deadline', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $rows = [
        'service:1' => ['kind' => 'subscription', 'status' => 'active', 'product' => 'Free Plex', 'name' => 'a'],
        'service:2' => ['kind' => 'subscription', 'status' => 'idle', 'product' => 'Free Plex', 'name' => 'b'],
        'user:x|3' => ['kind' => 'user', 'status' => 'new', 'product' => 'Jellyfin', 'name' => 'c'],
        'user:x|4' => ['kind' => 'user', 'status' => 'exempt', 'product' => 'Jellyfin', 'name' => 'd'],
    ];
    same(['service:1', 'user:x|3'], array_keys($W::paidFilter($rows, [])), 'by default: those watching and new, not idle or exempt');
    same(['user:x|3'], array_keys($W::paidFilter($rows, ['kinds' => ['user']])), 'only users without a subscription');
    same(['service:1', 'service:2'], array_keys($W::paidFilter($rows, ['statuses' => ['active', 'idle', 'new'], 'products' => ['Free Plex']])), 'only those now on Free Plex');
    same([], array_keys($W::paidFilter($rows, ['statuses' => []])), 'nothing ticked: nobody');

    $plans = [
        ['id' => 1, 'type' => 'free', 'period' => 1, 'unit' => 'month', 'prices' => []],
        ['id' => 2, 'type' => 'recurring', 'period' => 1, 'unit' => 'month', 'prices' => ['DKK' => 49.0, 'EUR' => 7.0]],
        ['id' => 3, 'type' => 'recurring', 'period' => 1, 'unit' => 'year', 'prices' => ['DKK' => 490.0]],
    ];
    same([2, 49.0, 'DKK'], $W::paidPlanChoice($plans, null, 'DKK'), 'the first paid plan, in the currency');
    same([2, 7.0, 'EUR'], $W::paidPlanChoice($plans, null, 'EUR'), 'another currency it has');
    same([3, 490.0, 'DKK'], $W::paidPlanChoice($plans, ['period' => 1, 'unit' => 'year'], 'DKK'), 'the same period as now');
    same([3, 490.0, 'DKK'], $W::paidPlanChoice($plans, ['period' => 1, 'unit' => 'year'], 'EUR'), 'a currency the plan lacks: its own');
    same(null, $W::paidPlanChoice([$plans[0]], null, 'DKK'), 'no paid plan: nothing');

    \App\Models\Property::$rows = [];
    $now = time();
    $W::storePut('paid_offers', ['user:x|3' => ['until' => $now + 86400, 'at' => $now], 'user:x|9' => ['until' => $now - 1, 'at' => $now]]);
    $members = ['user:x|3' => ['kind' => 'user', 'name' => 'c', 'accounts' => [], 'since' => $now - 400 * 86400], 'user:x|4' => ['kind' => 'user', 'name' => 'd', 'accounts' => [], 'since' => null]];
    $free = ext()->freeRows($members, [], $now);
    same(['offered', $now + 86400], [$free['user:x|3']['status'], $free['user:x|3']['goes_at']], 'on the page: offered, and when the access goes');
    $did = [];
    $act = function ($action, $row) use (&$did) { $did[] = $action . ' ' . $row['name']; return true; };
    same([], ext()->runPaidOffers($members, $now, $act), 'before the deadline: nothing');
    same(['user:x|3'], array_keys($W::storeGet('paid_offers')), 'one that bought (no longer free) is forgotten');
    ext()->runPaidOffers($members, $now + 2 * 86400, $act);
    same(['remove c'], $did, 'after the deadline: removed');
    same([], $W::storeGet('paid_offers'), 'and forgotten');
    \App\Models\Property::$rows = [];
});
test('move to paid: paid, waiting or not paid; reminded once before the deadline', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = time();
    $move = ['due' => $now + 3 * 86400, 'invoice' => 5];
    same('paid', $W::paidMoveStatus($move, 'paid', 'active', $now), 'paid');
    same('waiting', $W::paidMoveStatus($move, 'pending', 'active', $now), 'not due yet');
    same('unpaid', $W::paidMoveStatus($move, 'pending', 'active', $now + 4 * 86400), 'past the deadline');
    same('unpaid', $W::paidMoveStatus($move, 'pending', 'suspended', $now), 'suspended');
    same('cancelled', $W::paidMoveStatus($move, 'cancelled', 'active', $now), 'invoice cancelled');
    same('cancelled', $W::paidMoveStatus($move, 'pending', null, $now), 'subscription gone');

    $moves = [
        10 => ['due' => $now + 1 * 86400, 'invoice' => 1, 'reminded' => null],
        11 => ['due' => $now + 5 * 86400, 'invoice' => 2, 'reminded' => null],
        12 => ['due' => $now + 1 * 86400, 'invoice' => 3, 'reminded' => null],
        13 => ['due' => $now + 1 * 86400, 'invoice' => 4, 'reminded' => $now - 3600],
        14 => ['due' => $now - 86400, 'invoice' => 6, 'reminded' => null],
    ];
    same([10], $W::paidRemindersDue($moves, [1 => 'pending', 2 => 'pending', 3 => 'paid', 4 => 'pending', 6 => 'pending'], $now, 2),
        'within 2 days and unpaid; not too early, not paid, not twice, not past the deadline');
});
test('events: campaigns run and end; movie nights are for the right products and reminded once; challenges count; friend passes once a month', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    $now = time();
    $c = ['id' => 'a', 'starts' => $now - 10, 'ends' => $now + 100, 'stopped' => null];
    same(['running', 'planned', 'ended', 'ended'], [$W::campaignStatus($c, $now), $W::campaignStatus($c, $now - 20), $W::campaignStatus($c, $now + 100), $W::campaignStatus(['stopped' => $now] + $c, $now)], 'campaign: running, planned, ended, stopped');
    same('a', $W::activeCampaign($now, [$c])['id'] ?? null, 'the running one');
    same(null, $W::activeCampaign($now + 200, [$c]), 'none after');
    same('BLACKFRIDAY25', $W::campaignCode('Black Friday!', 25), 'a code from the title');
    same(['show_visitors' => true, 'show_customers' => true, 'announce_mail' => true, 'announce_channel' => true], array_intersect_key($W::campaignWith(['announce' => true]), $W::campaignPlaces([])), 'an older campaign: everywhere');
    same(['show_visitors' => false, 'show_customers' => true, 'announce_mail' => false, 'announce_channel' => true], $W::campaignPlaces(['show_customers' => '1', 'announce_channel' => true]), 'where it shows, as chosen');
    same([true, true, false, false], [$W::mailListValue('1'), $W::mailListValue('true'), $W::mailListValue('0'), $W::mailListValue(null)], 'on the mail list');
    same('JULETILBUD30', $W::campaignCode('Juletilbud', 30), 'Danish');

    $parties = ['p1' => ['id' => 'p1', 'at' => $now + 1800, 'products' => [], 'reminded' => null], 'p2' => ['id' => 'p2', 'at' => $now + 86400, 'products' => [7], 'reminded' => null],
        'p3' => ['id' => 'p3', 'at' => $now - 5 * 3600, 'products' => [], 'reminded' => $now - 9000]];
    same(['p1', 'p2'], array_keys($W::watchPartiesFor([7], $now, $parties)), 'movie nights: for everyone and for their product; not long over');
    same(['p1'], array_keys($W::watchPartiesFor([3], $now, $parties)), 'another product: only the one for everyone');
    same(['p1'], $W::partiesToRemind($parties, $now), 'reminded within the hour, once');

    $ch = ['starts' => $now - 10 * 86400, 'ends' => $now + 86400, 'metric' => 'movies'];
    $plays = [
        ['plex|anna', 'movie', 'Dune', 7200000, $now - 86400], ['plex|anna', 'movie', 'Dune', 7200000, $now - 3600], ['plex|anna', 'movie', 'Up', 5400000, $now - 7200],
        ['jellyfin|bo', 'movie', 'Heat', 60000, $now - 3600], ['jellyfin|bo', 'episode', 'Show|Pilot', 2700000, $now - 3600], ['silo|5', 'movie', 'Alien', 6000000, $now - 3600],
        ['plex|anna', 'movie', 'Old', 6000000, $now - 20 * 86400], ['plex|nobody', 'movie', 'X', 6000000, $now - 3600],
    ];
    $users = ['plex|anna' => 1, 'jellyfin|bo' => 2, 'silo|5' => 3];
    same([1 => 2.0, 3 => 1.0], $W::challengeProgress($ch, $plays, $users), 'movies: each once, after 2 minutes, in the period, customers only');
    same([2 => 1.0], $W::challengeProgress(['metric' => 'episodes'] + $ch, $plays, $users), 'episodes');
    same([1 => 5.5, 3 => 1.7, 2 => 0.8], $W::challengeProgress(['metric' => 'hours'] + $ch, $plays, $users), 'hours, every play');

    $passes = ['x' => ['by' => 4, 'created' => $now - 10 * 86400], 'y' => ['by' => 5, 'created' => $now - 40 * 86400]];
    same($now + 20 * 86400, $W::nextPassAt(4, $now, $passes), 'a pass 10 days ago: the next in 20 days');
    same(null, $W::nextPassAt(5, $now, $passes), '40 days ago: now');
    same(null, $W::nextPassAt(6, $now, $passes), 'never: now');
});
test('posters: a path for each media server, popular by how many watched, continue watching half-watched ones', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same('/api/v1/images/proxy?server=s1&url=%2Flibrary%2Fmetadata%2F42%2Fthumb&width=300&height=450&fallback=poster', $W::addedPosterPath(['server_id' => 's1', 'server_type' => 'plex', 'rating_key' => '42']), 'Plex');
    same('/api/v1/images/proxy?server=s2&url=%2FItems%2Fabc%2FImages%2FPrimary&width=300&height=450&fallback=poster', $W::addedPosterPath(['server_id' => 's2', 'server_type' => 'jellyfin', 'rating_key' => 'abc']), 'Jellyfin');
    same(null, $W::addedPosterPath(['server_id' => 's2', 'server_type' => 'emby']), 'no ID: none');
    $p = fn ($user, $type, $title, $show = null) => ['user' => ['username' => $user], 'server_type' => 'plex', 'media_type' => $type, 'media_title' => $title, 'show_title' => $show, 'poster_url' => '/api/v1/images/proxy?x=' . md5($show ?? $title)];
    $popular = $W::popularTitles([$p('a', 'movie', 'Dune'), $p('b', 'episode', 'Pilot', 'Lost'), $p('c', 'episode', 'Two', 'Lost'), $p('a', 'episode', 'Three', 'Lost'), $p('a', 'movie', 'Dune')]);
    same([['Lost', 3, 'show'], ['Dune', 1, 'movie']], array_map(fn ($t) => [$t['title'], $t['count'], $t['type']], $popular), 'a show by its episodes, by people, not plays');
    $plays = [['title' => 'Dune', 'percent' => 45, 'watched' => false, 'path' => 'p1'], ['title' => 'Dune', 'percent' => 10, 'watched' => false, 'path' => 'p1'],
        ['title' => 'Up', 'percent' => 95, 'watched' => false, 'path' => 'p2'], ['title' => 'Heat', 'percent' => 1, 'watched' => false, 'path' => 'p3'],
        ['title' => 'Jaws', 'percent' => 50, 'watched' => true, 'path' => 'p4'], ['title' => 'Alien', 'percent' => 30, 'watched' => false, 'path' => 'p5']];
    same(['Dune', 'Alien'], array_column($W::continueTitles($plays), 'title'), 'the latest play per title, 3-90%, not finished');
    $items = [['key' => 'a', 'type' => 'movie', 'title' => 'Dune', 'year' => 2021], ['key' => 'b', 'type' => 'movie', 'title' => 'Dune', 'year' => 2021],
        ['key' => 'c', 'type' => 'show', 'title' => 'Lost', 'year' => 2004], ['key' => 'd', 'type' => 'movie', 'title' => 'Up', 'year' => 2009]];
    same(['a', 'c', 'd'], array_column($W::usablePosters($items, [], 10), 'key'), 'the same movie on two servers: once');
    same(['b', 'c'], array_column($W::usablePosters($items, ['a' => true], 2), 'key'), 'a poster without an image: the other server\'s copy instead');
});
test('posters open the title itself on Jellyfin and Silo, else the server', function () {
    $W = \Paymenter\Extensions\Servers\Wizarr\Wizarr::class;
    same('g1', $W::titleId(['media_type' => 'episode', 'rating_key' => 'e1', 'grandparent_rating_key' => 'g1']), 'an episode: its show');
    same('m1', $W::titleId(['media_type' => 'movie', 'rating_key' => 'm1']), 'a movie: itself');
    same('https://jf.example.com/web/index.html#/details?id=abc', $W::titleLink(['server_type' => 'jellyfin', 'id' => 'abc'], 'https://jf.example.com/web/index.html'), 'Jellyfin');
    same('https://ex.com:8096/jf/web/index.html#/details?id=abc', $W::titleLink(['server_type' => 'jellyfin', 'id' => 'abc'], 'https://ex.com:8096/jf/'), 'Jellyfin under a path');
    same('https://silo.example.com/item/42', $W::titleLink(['server_type' => 'silo', 'id' => '42'], 'https://silo.example.com/'), 'Silo');
    same('https://app.plex.tv', $W::titleLink(['server_type' => 'plex', 'id' => '9'], 'https://app.plex.tv'), 'Plex: the server');
    same('https://jf.example.com', $W::titleLink(['server_type' => 'jellyfin'], 'https://jf.example.com'), 'no ID: the server');
});
