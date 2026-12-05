<?php

/**
 * Discord: membership at checkout, roles, signing in, leavers, commands.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;


/* ---------- Discord membership at checkout ---------- */
test('a product without the Discord requirement never asks Discord', function () {
    ext()->checkPurchaseAllowed([], ['require_discord' => false], null);
    same(0, discordCalls(), 'no calls');
});
test('required: no Discord account connected stops the purchase', function () {
    tellsCustomer(fn () => ext()->checkPurchaseAllowed(discordSettings(), ['require_discord' => '1'], null), 'Connect your Discord', 'refused');
    same(0, discordCalls(), 'no call needed');
});
test('required: a member may buy', function () {
    stub('/_test/set', ['discord' => ['members' => ['999', '4242']]]);
    ext()->checkPurchaseAllowed(discordSettings(), ['require_discord' => true], '4242');
    same(1, discordCalls(), 'one membership check');
});
test('required: a non-member is refused and told where to join', function () {
    tellsCustomer(fn () => ext()->checkPurchaseAllowed(discordSettings(), ['require_discord' => true], '4242'), 'member of our Discord', 'refused');
});
test('required: Discord down means wait, not "not a member" and not "go ahead"', function () {
    stub('/_test/set', ['discord' => ['down' => true, 'members' => ['999', '4242']]]);
    tellsCustomer(fn () => ext()->checkPurchaseAllowed(discordSettings(), ['require_discord' => true], '4242'), 'right now', 'fails closed');
    same(1, count(Log::$warnings), 'reason logged');
});
test('required: a wrong bot token fails closed and logs the reason', function () {
    tellsCustomer(fn () => ext()->checkPurchaseAllowed(discordSettings(['discord_bot_token' => 'wrong']), ['require_discord' => true], '4242'), 'right now', 'refused');
    ok(str_contains(Log::$warnings[0] ?? '', 'bot token'), 'log names the token: ' . json_encode(Log::$warnings));
});
test('required but Discord not set up on the server: closed, with a log line for you', function () {
    tellsCustomer(fn () => ext()->checkPurchaseAllowed(discordSettings(['discord_bot_token' => '']), ['require_discord' => true], '4242'), 'temporarily unavailable', 'refused');
    same(0, discordCalls(), 'no call');
    ok(str_contains(Log::$warnings[0] ?? '', 'incomplete'), 'logged');
});
test('Test Connection checks the Discord settings too', function () {
    same(true, ext(discordSettings())->testConfig(), 'all good');

    stub('/_test/set', ['discord' => ['members' => []]]);   // bot not invited
    $result = ext(discordSettings())->testConfig();
    ok(is_string($result) && str_contains($result, 'Missing Access') === false && str_contains($result, 'bot'), 'bot not in server: ' . json_encode($result));

    stub('/_test/set', ['discord' => ['members' => ['999']]]);
    $result = ext(discordSettings(['discord_guild_id' => '100000000000000222']))->testConfig();
    ok(is_string($result) && str_contains($result, 'server ID'), 'wrong server id: ' . json_encode($result));

    $result = ext(discordSettings(['discord_bot_token' => 'wrong']))->testConfig();
    ok(is_string($result) && str_contains($result, 'bot token'), 'bad token: ' . json_encode($result));

    $result = ext(['discord_guild_id' => '100000000000000111'])->testConfig();
    ok(is_string($result) && str_contains($result, 'filled: Discord server ID)') && str_contains($result, 'empty those fields'), 'half filled in: ' . json_encode($result));
    // A browser filled the saved password into a Discord field: named, never shown.
    $result = ext(['discord_client_secret' => 'my-shop-password'])->testConfig();
    ok(is_string($result) && str_contains($result, 'Client Secret') && !str_contains($result, 'my-shop-password'), 'the field named, not its value: ' . json_encode($result));

    // A digit lost while editing the server (happened on a live install): Discord says so.
    $result = ext(discordSettings(['discord_guild_id' => '10000000000000011']))->testConfig();
    ok(is_string($result) && str_contains($result, 'server ID'), 'wrong ID named: ' . json_encode($result));
});

/* ---------- Discord roles ---------- */
test('roles: an active subscription gives its role, and it is recorded as ours', function () {
    discordMember();
    $granted = ext(discordSettings())->syncDiscordRoles('4242', ['500'], []);
    same(['500'], memberRoles(), 'role given');
    same(['500'], $granted, 'recorded');
});
test('roles: trial ends and paid begins -> Trial taken back, Paid user given', function () {
    discordMember(['600']);
    $granted = ext(discordSettings())->syncDiscordRoles('4242', ['500'], ['600']);
    same(['500'], memberRoles(), 'swapped');
    same(['500'], $granted, 'recorded');
});
test('roles: subscription ends -> our role is taken back', function () {
    discordMember(['500']);
    same([], ext(discordSettings())->syncDiscordRoles('4242', [], ['500']), 'nothing left');
    same([], memberRoles(), 'removed');
});
test('roles: a role you gave by hand is never taken back', function () {
    discordMember(['500']);                                    // given manually before the purchase
    $granted = ext(discordSettings())->syncDiscordRoles('4242', ['500'], []);
    same([], $granted, 'not recorded as ours');
    ext(discordSettings())->syncDiscordRoles('4242', [], $granted); // subscription ends
    same(['500'], memberRoles(), 'still has it');
});
test('roles: a role above the bot cannot be given; the reason is logged, nothing recorded', function () {
    discordMember();
    same([], ext(discordSettings())->syncDiscordRoles('4242', ['700'], []), 'not recorded');
    ok(str_contains(Log::$warnings[0] ?? '', 'Manage Roles'), 'tells you what to fix: ' . json_encode(Log::$warnings));
});
test('roles: without "Manage Roles" the log says so, not "invite the bot"', function () {
    discordMember();
    stub('/_test/set', ['discord' => ['manage_roles' => false]]);
    same([], ext(discordSettings())->syncDiscordRoles('4242', ['500'], []), 'not given');
    ok(str_contains(Log::$warnings[0] ?? '', 'Manage Roles'), 'names the permission: ' . json_encode(Log::$warnings));
    ok(!str_contains(Log::$warnings[0] ?? '', 'Invite the bot'), 'no misleading advice');
});
test('roles: a role that cannot be taken back stays recorded, for the next hourly try', function () {
    discordMember(['500']);
    stub('/_test/set', ['discord' => ['manage_roles' => false]]);
    same(['500'], ext(discordSettings())->syncDiscordRoles('4242', [], ['500']), 'kept for retry');
    stub('/_test/set', ['discord' => ['manage_roles' => true]]);
    same([], ext(discordSettings())->syncDiscordRoles('4242', [], ['500']), 'retry works');
    same([], memberRoles(), 'removed');
});
test('roles: someone who left the server has nothing to sync', function () {
    stub('/_test/set', ['discord' => ['members' => ['999']]]);
    same([], ext(discordSettings())->syncDiscordRoles('4242', ['500'], ['600']), 'nothing');
});
test('roles: the product setting lists only roles a bot can hand out, highest first', function () {
    $fields = array_column(ext(discordSettings())->getProductConfig(), null, 'name');
    $role = $fields['discord_role_id'];
    same('select', $role['type'], 'a list');
    same(['', '700', '500', '600'], array_column($role['options'], 'value'), 'no @everyone, no bot role');
});
test('roles follow the subscription: paid, overdue, paid again, cancelled', function () {
    $service = customerWithRole();
    $hooks = ext(discordSettings());
    $s = settings(['discord_role_id' => '500']);

    $hooks->createServer($service, $s, $service->propertyArray());
    same(['500'], memberRoles(), 'first payment gives the role');
    same('500', $service->user->properties()->where('key', 'discord_roles_granted')->value('value'), 'recorded on the customer');

    redeem(grantProp($service, 'wizarr_invite_code'), 'mette');
    $hooks->suspendServer($service, $s, $service->propertyArray());
    same([], memberRoles(), 'overdue takes it back');

    $hooks->unsuspendServer($service, $s, $service->propertyArray());
    same(['500'], memberRoles(), 'paying again gives it back');

    $hooks->terminateServer($service, $s, $service->propertyArray());
    same([], memberRoles(), 'cancelled takes it back');
    same(0, count(Log::$warnings), 'no problems along the way: ' . json_encode(Log::$warnings));
});
test('roles never break a payment: Discord down while creating still creates the invitation', function () {
    $service = customerWithRole();
    stub('/_test/set', ['discord' => ['down' => true]]);
    $data = ext(discordSettings())->createServer($service, settings(['discord_role_id' => '500']), []);
    ok(str_starts_with($data['invite_url'], 'https://join.example.com/j/'), 'invitation created');
    same(1, count(Log::$warnings), 'role problem logged for the hourly retry');
});

/* ---------- sign in with Discord ---------- */
test('discord login: a linked account just logs in, whatever else is true', function () {
    same(['login'], signIn(linked: true, email: null, verified: false, taken: true, open: false), 'login');
});
test('discord login: a new Discord account with a verified, unused e-mail gets an account', function () {
    same(['create'], signIn(), 'create');
});
test('discord login: never links by e-mail to an existing account', function () {
    [$action, $message] = signIn(taken: true);
    same('refuse', $action, 'refused');
    ok(str_contains($message, 'connect Discord'), 'tells them how: ' . $message);
});
test('discord login: an unverified or missing Discord e-mail is refused', function () {
    same('refuse', signIn(verified: false)[0], 'unverified');
    same('refuse', signIn(email: null)[0], 'no e-mail');
});
test('discord login: "Disable User Registration" in Paymenter is respected', function () {
    [$action, $message] = signIn(open: false);
    same('refuse', $action, 'no new accounts');
    ok(str_contains($message, "can't be created"), $message);
});
test('discord login: names come from the Discord display name', function () {
    same(['Mette', 'Hansen'], ext()->namesFromDiscord('Mette Hansen'), 'two words');
    same(['Mette', 'Louise Hansen'], ext()->namesFromDiscord('  Mette Louise Hansen '), 'first word, then the rest');
    same(['mette', ''], ext()->namesFromDiscord('mette'), 'single name: an empty last name, never null');
    same(['Discord', ''], ext()->namesFromDiscord(''), 'never empty');
});
test('discord login: the button escapes what it prints and shows the terms when set', function () {
    $html = ext()->discordLoginButton('https://pay.example.com/paywarr/discord/login', 'https://example.com/tos"><script>');
    ok(str_contains($html, 'Log in or create an account with Discord'), 'default label');
    ok(str_contains(ext()->discordLoginButton('https://x/login', '', 'Create an account with Discord'), '>Create an account with Discord</a>'), 'own label');
    ok(!str_contains(ext()->discordLoginButton('https://x/login', '', '<b>x</b>'), '<b>'), 'label escaped');
    ok(str_contains($html, '>terms</a>'), 'terms');
    ok(!str_contains($html, '"><script>'), 'escaped');
    ok(!str_contains(ext()->discordLoginButton('https://x/login', ''), 'terms'), 'no terms line without a terms URL');
});

/* ---------- Discord leavers ---------- */
test('discord leavers: warned first, suspended when the hours are up, opened again on rejoin', function () {
    $service = discordCustomer(90);
    $log = [];
    $t = 1_800_000_000;
    same([90 => 'warned'], leavers([$service], $t, false, $log), 'left: warned');
    same(['warning customer90@example.com 24'], $log, 'told, with the hours');
    same([], leavers([$service], $t + 23 * 3600, false, $log), 'still within the hours: nothing');
    same([90 => 'suspended'], leavers([$service], $t + 24 * 3600, false, $log), 'hours up: suspended');
    same('suspended', $service->status, 'status');
    same([], leavers([$service], $t + 30 * 3600, false, $log), 'suspended once only');
    same([90 => 'reopened'], leavers([$service], $t + 40 * 3600, true, $log), 'back on the Discord');
    same('active', $service->status, 'open again');
    same(['warning customer90@example.com 24', 'suspend 90', 'suspended customer90@example.com 24', 'unsuspend 90', 'reopened customer90@example.com 24'], $log, 'in that order');
    same([], leavers([$service], $t + 41 * 3600, true, $log), 'nothing more to do');
});
test('discord leavers: rejoining within the hours clears the warning', function () {
    $service = discordCustomer(91);
    $log = [];
    leavers([$service], 1000, false, $log);
    same([91 => 'cleared'], leavers([$service], 2000, true, $log), 'cleared');
    same([91 => 'warned'], leavers([$service], 3000, false, $log), 'leaving again starts the hours again');
    same('active', $service->status, 'never suspended');
});
test('discord leavers: 0 hours suspends at once, without a warning', function () {
    $service = discordCustomer(92, ['discord_grace_hours' => '0']);
    $log = [];
    same([92 => 'suspended'], leavers([$service], 1000, false, $log), 'suspended');
    same(['suspend 92', 'suspended customer92@example.com 0'], $log, 'no warning first');
});
test('discord leavers: only Discord-only products, with the setting on, and customers who connected Discord', function () {
    $spy = function () { throw new RuntimeException('must not ask Discord'); };
    $log = [];
    same([], leavers([discordCustomer(93, ['discord_suspend_leavers' => false])], 1000, $spy, $log), 'setting off');
    same([], leavers([discordCustomer(94, [], ['require_discord' => false])], 1000, $spy, $log), 'product without the Discord requirement');
    same([], leavers([discordCustomer(95, [], ['require_discord' => true], null)], 1000, $spy, $log), 'never connected Discord');
    same([], leavers([discordCustomer(96, ['discord_bot_token' => ''])], 1000, $spy, $log), 'Discord not set up');
    $cancelled = discordCustomer(97);
    $cancelled->status = 'cancelled';
    same([], leavers([$cancelled], 1000, $spy, $log), 'cancelled');
    $other = discordCustomer(98);
    $other->product->server->extension = 'Pterodactyl';
    same([], leavers([$other], 1000, $spy, $log), 'another extension');
    same([], $log, 'nobody told');
});
test('discord leavers: Discord not answering changes nothing, and each customer is asked once', function () {
    $log = [];
    $down = fn () => throw new \Paymenter\Extensions\Servers\Wizarr\DiscordException('Discord is down');
    same([], leavers([discordCustomer(99)], 1000, $down, $log), 'nothing done');
    same([], $log, 'nobody told');
    $asked = 0;
    $count = function () use (&$asked) { $asked++; return true; };
    leavers([discordCustomer(100), discordCustomer(101)], 1000, $count, $log);
    same(1, $asked, 'two subscriptions, one question');
});
test('discord leavers: a suspension for another reason is not lifted on rejoin', function () {
    $service = discordCustomer(102);
    $service->status = 'suspended'; // e.g. an unpaid invoice
    $log = [];
    same([], leavers([$service], 1000, false, $log), 'not warned while suspended');
    same([], leavers([$service], 2000, true, $log), 'not opened');
    same('suspended', $service->status, 'still suspended');
});
test('discord leavers: the customer messages are translated', function () {
    inLocale('da', function () {
        same('Din adgang er sat på pause', \Paymenter\Extensions\Servers\Wizarr\Wizarr::t('Your access is paused'), 'title');
        ok(str_contains(\Paymenter\Extensions\Servers\Wizarr\Wizarr::t('Your subscription :service needs you on our Discord. Join again within :hours hours, or your access will be paused.', ['service' => 'Silo', 'hours' => 24]), 'inden for 24 timer'), 'body');
    });
});

/* ---------- Discord commands, New on the server ---------- */
test('Discord commands: signed requests only, and answers for the customer who asks', function () {
    $keys = sodium_crypto_sign_keypair();
    $public = bin2hex(sodium_crypto_sign_publickey($keys));
    $body = '{"type":1}';
    $ts = (string) time();
    $signature = bin2hex(sodium_crypto_sign_detached($ts . $body, sodium_crypto_sign_secretkey($keys)));
    same(true, \Paymenter\Extensions\Servers\Wizarr\Wizarr::discordSignatureValid($public, $signature, $ts, $body), 'signed');
    same(false, \Paymenter\Extensions\Servers\Wizarr\Wizarr::discordSignatureValid($public, $signature, $ts, '{"type":2}'), 'changed body');
    same(false, \Paymenter\Extensions\Servers\Wizarr\Wizarr::discordSignatureValid($public, $signature, (string) (time() - 3600), $body), 'old');
    same(['status', 'newlink', 'stats', 'password'], array_column(\Paymenter\Extensions\Servers\Wizarr\Wizarr::commandDefinitions(), 'name'), 'four commands');
    same('nytlink', \Paymenter\Extensions\Servers\Wizarr\Wizarr::commandDefinitions()[1]['name_localizations']['da'], 'in Danish too');

    ok(str_contains(ext()->answerCommand('status', '999'), 'Connect Discord'), 'unknown: connect first');
    $service = adminCustomer(false);
    $service->expires_at = date('Y-m-d H:i:s', time() + 9 * 86400);
    \App\Models\User::$all = [$service->user->id => $service->user];
    \App\Models\Property::$rows = [['key' => 'discord_id', 'value' => '4242', 'model_type' => \App\Models\User::class, 'model_id' => $service->user->id]];
    \App\Models\Service::$all = [$service];
    $status = ext()->answerCommand('status', '4242');
    ok(str_contains($status, 'renews') && str_contains($status, '/newlink'), 'status: renewal, and no user yet: ' . $status);
    $link = ext()->answerCommand('newlink', '4242');
    ok(str_contains($link, 'https://join.example.com/j/'), 'newlink: the pending link: ' . $link);
    ok(str_contains(ext()->answerCommand('status', '4242', 'da'), 'fornyes'), 'in Danish for a Danish Discord');
    \App\Models\Service::$all = [];
    \App\Models\Property::$rows = [];
    \App\Models\User::$all = [];
});
test('new on the server: weekly on the chosen day from 17:00, movies and shows each once, posted and mailed', function () {
    \Illuminate\Support\Facades\Mail::$sent = [];
    $sunday = strtotime('next sunday 18:00');
    $items = [['media_type' => 'movie', 'title' => 'Arrival', 'year' => 2016], ['media_type' => 'movie', 'title' => 'Arrival', 'year' => 2016],
        ['media_type' => 'show', 'title' => 'Glass Harbor', 'year' => 2024], ['media_type' => 'episode', 'title' => 'Pilot']];
    $config = ['news_day' => '7', 'news_mail' => '1', 'announce_channel_id' => '555'] + discordSettings();
    $customer = new \App\Models\User('viewer@example.com');
    $offList = new \App\Models\User('nolist@example.com');
    $customer->properties()->updateOrCreate(['key' => 'paywarr_mail_list'], ['name' => 'List', 'value' => '1']);
    same(null, ext($config)->sendNewsIfDue($sunday - 86400, $items, [$customer]), 'not the day');
    same(null, ext($config)->sendNewsIfDue($sunday - 3 * 3600, $items, [$customer]), 'before 17:00');
    same(['discord' => true, 'mails' => 1], ext($config)->sendNewsIfDue($sunday, $items, [$customer, $offList]), 'sent, only to the one on the mail list');
    ok(str_contains(mailsTo('viewer@example.com')[0]['html'] ?? '', 'Afmeld nyheder og tilbud') || str_contains(mailsTo('viewer@example.com')[0]['html'] ?? '', 'Unsubscribe from news and offers'), 'with a link to leave the list');
    same(null, ext($config)->sendNewsIfDue($sunday + 3600, $items, [$customer]), 'once that day');
    $html = mailsTo('viewer@example.com')[0]['html'] ?? '';
    ok(substr_count($html, 'Arrival (2016)') === 1 && str_contains($html, 'Glass Harbor (2024)') && !str_contains($html, 'Pilot'), 'each once, no single episodes');
    $post = end(state()['discord']['messages']);
    ok(str_contains($post['content'] ?? '', 'Glass Harbor') && ($post['channel'] ?? '') === '555', 'posted in the channel');
});
