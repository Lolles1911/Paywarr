<?php

/**
 * What the test cases share: small helpers and fixtures used by several topics.
 */

declare(strict_types=1);

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;

function bannerFor(Service $service, ?int $now = null): ?array
{
    return ext()->bannerState($service, $service->propertyArray(), $now);
}

function freshBoot(bool $scheduleAlreadyResolved): \Illuminate\Foundation\FakeApplication
{
    \Illuminate\Foundation\FakeApplication::$instance = $app = new \Illuminate\Foundation\FakeApplication;
    $app->instance('router', new \Illuminate\Routing\Router);
    \Illuminate\Support\Facades\Route::$routes = [];
    \Illuminate\Support\Facades\Event::$listeners = [];
    \Illuminate\Support\Facades\View::$namespaces = [];
    // A new request is a new PHP process: nothing registered yet.
    (new ReflectionProperty(Wizarr::class, 'refundListener'))->setValue(null, false);
    (new ReflectionProperty(Wizarr::class, 'seerrGuardListener'))->setValue(null, false);
    if ($scheduleAlreadyResolved) {
        $app->make(\Illuminate\Console\Scheduling\Schedule::class);
    }

    return $app;
}

function access(bool $loggedIn, bool $staff, ?string $discordId, $member): string
{
    return ext(discordSettings())->shopAccess($loggedIn, $staff, $discordId, function () use ($member) {
        if ($member instanceof Throwable) {
            throw $member;
        }

        return $member;
    });
}

function memberRoles(string $user = '4242'): array
{
    return state()['discord']['member_roles'][$user] ?? [];
}

function discordMember(array $roles = []): void
{
    stub('/_test/set', ['discord' => ['members' => ['999', '4242'], 'member_roles' => ['4242' => $roles]]]);
}

/** A customer with a connected Discord account and one subscription on a product with a role. */
function customerWithRole(string $role = '500'): Service
{
    discordMember();
    $service = service();
    $service->user->properties()->updateOrCreate(['key' => 'discord_id'], ['name' => 'Discord ID', 'value' => '4242']);
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => settings(['discord_role_id' => $role])];
    $service->user->serviceList = [$service];

    return $service;
}

function seerrSettings(array $overrides = []): array
{
    global $STUB;

    return $overrides + ['seerr_url' => $STUB . '/seerr', 'seerr_api_key' => 'seerr-key', 'seerr_public_url' => 'https://requests.example.com'];
}

function seerrUsers(): array
{
    return state()['seerr']['users'];
}

/** A subscription whose customer has created their Jellyfin user, with or without the add-on. */
function seerrCustomer(bool $addOn, string $username = 'mette'): Service
{
    $service = subscribed(settings(), $username);
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => settings()];
    if ($addOn) {
        $service->configs = ['seerr' => 'ja'];
    }

    return $service;
}

function seerrSync(Service $service, string $state, array $productSettings = []): void
{
    ext(seerrSettings())->syncSeerr($service, $productSettings + settings(), ExtensionHelperProps($service), $state);
}

function ExtensionHelperProps(Service $service): array
{
    return \App\Helpers\ExtensionHelper::getServiceProperties($service);
}

function signIn(bool $linked = false, ?string $email = 'mette@example.com', bool $verified = true, bool $taken = false, bool $open = true): array
{
    return ext(discordSettings())->discordSignInDecision($linked, $email, $verified, $taken, $open);
}

function seerrPlanFor(string $value, array $productSettings = []): ?array
{
    return ext()->seerrPlan($productSettings, $value === '' ? [] : ['seerr' => $value]);
}

function seerrUser(int $id): array
{
    foreach (seerrUsers() as $user) {
        if ($user['id'] === $id) {
            return $user;
        }
    }
    throw new RuntimeException("no Seerr user $id");
}

function quotaPosts(): int
{
    return count(array_filter(state()['requests'], fn ($r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/settings/main')));
}

/** Product with Jellyfin (1), Plex (2) and Emby (4). */
function allServers(array $overrides = []): array
{
    return settings($overrides + ['server_ids' => ['1', '2', '4'], 'library_ids' => '']);
}

/** Runs the check; returns the refusal shown to the customer, or null when allowed. */
function seerrRefusal(array $properties, string|array|null $seerrType = 'jellyfin', array $product = []): ?string
{
    try {
        ext(seerrSettings())->checkSeerrServer(allServers($product), $properties, $seerrType);

        return null;
    } catch (DisplayException $e) {
        return $e->getMessage();
    }
}

/** Seerr 1 on Jellyfin, Seerr 2 on Emby, Seerr 3 on Plex (see the stub). */
function threeSeerr(array $overrides = []): array
{
    global $STUB;

    return $overrides + seerrSettings() + [
        'seerr2_url' => $STUB . '/seerr2', 'seerr2_api_key' => 'seerr2-key', 'seerr2_public_url' => 'https://requests-emby.example.com',
        'seerr3_url' => $STUB . '/seerr3', 'seerr3_api_key' => 'seerr3-key', 'seerr3_public_url' => 'https://requests-plex.example.com',
    ];
}

/** A customer with Requests who picked $choice on a product with Jellyfin, Plex and Emby, users created. */
function requestsCustomer(string $choice, int $id = 70): Service
{
    $service = service($id, "customer$id@example.com");
    $service->configs = ['media_server' => $choice, 'seerr' => 'yes'];
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr', 'settings' => []], 'settings' => allServers()];
    $data = ext(threeSeerr())->createServer($service, allServers(), props($service));
    foreach ($data['invites'] as $invite) {
        redeem($invite['code'], "user$id", "customer$id@example.com");
    }
    ext(threeSeerr())->getActions($service, allServers(), props($service)); // records the users

    return $service;
}

/** Customers (not the owner) on each Seerr. */
function seerrCustomers(): array
{
    $state = state();

    return array_map(fn ($name) => count($state[$name]['users']) - 1, ['seerr' => 'seerr', 'seerr2' => 'seerr2', 'seerr3' => 'seerr3']);
}

/** A product with Jellyfin (1) and Emby (4), each with a library chosen. */
function mediaSettings(array $overrides = []): array
{
    return settings($overrides + ['server_ids' => ['1', '4'], 'library_ids' => ['10', '40']]);
}

/** A service where the customer picked $choice in the "media_server" option. */
function chosen(string $choice, int $id = 1): Service
{
    $service = service($id, "customer$id@example.com");
    $service->configs = $choice === '' ? [] : [Wizarr::MEDIA_OPTION => $choice];
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr', 'settings' => []], 'settings' => mediaSettings()];

    return $service;
}

function props(Service $service): array
{
    return $service->propertyArray() + $service->configs;
}

function userOn(int $serverId): ?array
{
    foreach (state()['users'] as $user) {
        if ($user['server_id'] === $serverId) {
            return $user;
        }
    }

    return null;
}

/** A transaction as Paymenter's Refund button leaves it: refunded_amount just changed. */
function transaction(float $amount, float $refunded, $status = 'succeeded', bool $refundJustChanged = true): object
{
    return new class($amount, $refunded, $status, $refundJustChanged)
    {
        public ?object $invoice = null;

        public function __construct(public float $amount, public float $refunded_amount, public $status, private bool $changed) {}

        public function wasChanged($attribute): bool
        {
            return $this->changed && $attribute === 'refunded_amount';
        }
    };
}

/** An invoice for $services, paid by $transactions; the first transaction is the one just refunded. */
function refundedInvoice(array $services, array $transactions, string $referenceType = \App\Models\Service::class): object
{
    $invoice = (object) [
        'transactions' => $transactions,
        'items' => array_map(fn ($s) => (object) ['reference_type' => $referenceType, 'reference' => $s], $services),
    ];
    foreach ($transactions as $t) {
        $t->invoice = $invoice;
    }

    return $transactions[0];
}

function wizarrService(int $id, array $serverSettings = [], string $extension = 'Wizarr'): \App\Models\Service
{
    $service = service($id, "customer$id@example.com");
    $service->product = (object) ['server' => (object) ['extension' => $extension, 'settings' => $serverSettings], 'settings' => settings()];

    return $service;
}

/** A paid Wizarr subscription that got $age seconds ago and has no invitation yet. */
function waitingService(int $id, int $age): \App\Models\Service
{
    $service = wizarrService($id);
    $service->updated_at = new DateTimeImmutable('@' . (time() - $age));

    return $service;
}

/** Records what reportHealth() sends instead of sending it. */
function recorder(array &$sent, bool $fail = false): Closure
{
    return function (string $method, string $url, array $body) use (&$sent, $fail) {
        $sent[] = [$method, $url, $body];
        if ($fail) {
            throw new RuntimeException('Discord said no');
        }
    };
}

const WEBHOOK = 'https://discord.com/api/webhooks/1/abc';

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

function trialSettings(array $overrides = []): array
{
    return settings($overrides + ['trial_days' => '7']);
}

/** A trial the customer has redeemed; their user was created $ago seconds ago. */
function trialService(int $ago = 60, ?Service $service = null, string $username = 'mette', array $productOverrides = []): Service
{
    $service ??= service();
    $product = trialSettings($productOverrides);
    $data = ext()->createServer($service, $product, $service->propertyArray());
    redeem($data['invite_code'], $username, null);
    $created = (new DateTimeImmutable('-' . $ago . ' seconds'))->format(DATE_ATOM);
    // the stub stamps "now"; move the creation time back
    $state = state();
    foreach ($state['users'] as $u) {
        if ($u['username'] === $username) {
            stub('/_test/set-user', ['id' => $u['id'], 'created_at' => $created]);
        }
    }
    $service->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => $product];
    $service->user->serviceList[] = $service;
    ext()->getActions($service, $product, $service->propertyArray()); // records the user, starts the clock

    return $service;
}

function paidService(Service $trial): Service
{
    $paid = new Service(99, $trial->user);
    $paid->product = (object) ['server' => (object) ['extension' => 'Wizarr'], 'settings' => settings()];
    $trial->user->serviceList[] = $paid;

    return $paid;
}

function terminateLikePaymenter(): callable
{
    return fn (Service $service) => ext(discordSettings())->terminateServer($service, settings(), $service->propertyArray());
}

/** The extension on a Paymenter server set to Silo (stub_silo.py under /silo). */
function silo(array $config = []): Wizarr
{
    global $STUB;

    return ext($config + ['backend' => 'silo', 'host' => $STUB . '/silo', 'public_url' => 'https://watch.example.com', 'api_key' => 'sa_full']);
}

function siloSettings(array $overrides = []): array
{
    return $overrides + ['server_ids' => ['1'], 'library_ids' => ['1'], 'link_lifetime' => '7', 'access_days' => null, 'login_url' => ''];
}

function siloState(): array
{
    return state()['silo'];
}

/** The customer opens the link and creates their account. */
function siloAccept(string $link, string $username = 'mette'): string
{
    return (string) stub('/_test/silo-accept', ['link' => $link, 'username' => $username, 'email' => $username . '@example.com'])['account'];
}

function siloAccount(string $id): ?array
{
    foreach (siloState()['accounts'] as $account) {
        if ($account['id'] === $id) {
            return $account;
        }
    }

    return null;
}

/** Subscribed to a Silo product, account created. Returns [service, account ID]. */
function siloSubscribed(string $username = 'mette', int $id = 1): array
{
    $service = service($id);
    $data = silo()->createServer($service, siloSettings(), $service->propertyArray());

    return [$service, siloAccept($data['invite_url'], $username)];
}

function own(string $type = 'jellyfin', array $config = []): Wizarr
{
    global $STUB;

    return ext($config + ['backend' => 'own', 'media_type' => $type, 'host' => $STUB . '/' . $type, 'public_url' => 'https://watch.example.com', 'api_key' => 'jf-key']);
}

function ownSettings(array $overrides = []): array
{
    return $overrides + ['server_ids' => ['1'], 'library_ids' => ['1'], 'link_lifetime' => '7', 'access_days' => null, 'login_url' => ''];
}

function ownUser(string $type, string $name): ?array
{
    foreach (state()[$type]['users'] as $user) {
        if ($user['Name'] === $name) {
            return $user;
        }
    }

    return null;
}

/** Paid, and the customer made their user in the client area. Returns the service. */
function ownSubscribed(string $type = 'jellyfin', string $username = 'mette', int $id = 1): Service
{
    $service = service($id);
    $data = own($type)->createServer($service, ownSettings(), $service->propertyArray());
    $code = basename((string) $data['invite_url']);
    $target = own($type)->joinTarget($service->user_id, $code, [$service]);
    own($type)->joinSubmit($target + ['code' => $code], $username, 'Movie-night-1', 'Movie-night-1');

    return $service;
}

/** A Silo subscription with $option as the "seerr" choice, account created and noted. Returns [service, account ID]. */
function siloWithRequests(string $option, int $id = 1): array
{
    global $STUB;
    $service = service($id);
    $service->configs = $option === '' ? [] : [Wizarr::REQUESTS_OPTION => $option];
    $service->product = (object) ['server' => (object) ['id' => 9, 'extension' => 'Wizarr', 'settings' => ['backend' => 'silo', 'host' => $STUB . '/silo', 'public_url' => 'https://watch.example.com', 'api_key' => 'sa_full']], 'settings' => siloSettings()];
    $data = silo()->createServer($service, siloSettings(), props($service));
    $account = siloAccept($data['invite_url'], 'customer' . $id);
    silo()->getActions($service, siloSettings(), props($service)); // notes the account, as the client area does

    return [$service, $account];
}

function siloLimit(string $account): array
{
    $limit = siloAccount($account)['request_limit'] ?? ['limit_mode' => 'inherit', 'max_requests' => null, 'window_days' => null];

    return [siloAccount($account)['requests_allowed'] ?? null, $limit['limit_mode'], $limit['max_requests'], $limit['window_days']];
}

/** A Wizarr subscription with Seerr requests, for the reports. */
function reportCustomer(string $option = 'yes', int $id = 50, string $status = 'active'): Service
{
    global $STUB;
    $service = service($id);
    $service->status = $status;
    $service->configs = $option === '' ? [] : [Wizarr::REQUESTS_OPTION => $option];
    $service->product = (object) ['name' => 'Jellyfin Plus', 'server' => (object) ['id' => 1, 'extension' => 'Wizarr', 'settings' => [
        'host' => $STUB . '/', 'public_url' => 'https://join.example.com/', 'api_key' => 'stub-key', 'seerr_url' => $STUB . '/seerr', 'seerr_api_key' => 'seerr-key']], 'settings' => settings()];

    return $service;
}

function reportSources(array $services): array
{
    return ext()->reportSources((object) ['id' => 1], $services);
}

/** A Seerr customer whose Seerr account exists (imported as Paywarr does), with $option as requests. */
function seerrTabCustomer(string $option = '10/30', int $id = 60): array
{
    global $STUB;
    $service = subscribed(settings(), 'tab' . $id, service($id));
    $service->status = 'active';
    $service->configs = [Wizarr::REQUESTS_OPTION => $option];
    $service->product = (object) ['name' => 'Jellyfin Plus', 'server' => (object) ['id' => 1, 'extension' => 'Wizarr', 'settings' => seerrSettings([
        'host' => $STUB . '/', 'public_url' => 'https://join.example.com/', 'api_key' => 'stub-key'])], 'settings' => settings()];
    ext(seerrSettings())->syncSeerr($service, settings(), props($service), 'active');

    return [$service, (int) ($service->propertyArray()['seerr_user_id'] ?? 0)];
}

function tabSource(Service $service): array
{
    return ext()->requestsSources((object) ['id' => 1], [$service])[0];
}

/** Move the persisted deadlines without waiting for the hourly job. */
function ageRequestRefunds(Service $service, int $days): void
{
    foreach ($service->propertyArray() as $key => $value) {
        if (str_starts_with($key, 'paywarr_request_refund:')) {
            $receipt = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
            $receipt['created'] = time() - $days * 86400;
            $receipt['due'] = $receipt['created'] + $receipt['wait_days'] * 86400;
            $service->properties()->updateOrCreate(['key' => $key], ['name' => 'Request refund', 'value' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
        }
    }
    $service->unsetRelation('properties');
}

function topUpService(int $id, int $quantity = 1, int $extra = 5): Service
{
    global $STUB;
    $topUp = service($id);
    $topUp->status = 'active';
    $topUp->quantity = $quantity;
    $topUp->product = (object) ['name' => 'Extra requests', 'server' => (object) ['id' => 9, 'extension' => 'Wizarr', 'settings' => ['backend' => 'silo', 'host' => $STUB . '/silo', 'public_url' => 'https://watch.example.com', 'api_key' => 'sa_full']],
        'settings' => siloSettings(['extra_requests' => (string) $extra])];

    return $topUp;
}

/** A Discord-only Wizarr subscription whose customer connected Discord. */
function discordCustomer(int $id, array $serverSettings = [], array $product = ['require_discord' => true], ?string $discordId = '4242'): Service
{
    $service = wizarrService($id, discordSettings($serverSettings + ['discord_suspend_leavers' => true, 'discord_grace_hours' => '24']));
    $service->product->settings = $product + settings();
    $service->product->name = 'Silo';
    if ($discordId) {
        $service->user->properties()->updateOrCreate(['key' => 'discord_id'], ['name' => 'Discord ID', 'value' => $discordId]);
    }

    return $service;
}

/** Runs the hourly membership check once, recording what it would do. */
function leavers(array $services, int $now, $member, array &$log): array
{
    $isMember = is_callable($member) ? $member : fn () => $member;

    return ext()->reconcileDiscordMembership(
        $services,
        $now,
        $isMember,
        function ($s) use (&$log) { $log[] = 'suspend ' . $s->id; $s->status = 'suspended'; },
        function ($s) use (&$log) { $log[] = 'unsuspend ' . $s->id; $s->status = 'active'; },
        function ($user, $kind, $replace) use (&$log) { $log[] = $kind . ' ' . $user->email . ' ' . $replace['hours']; },
    );
}

/** A Paywarr customer as the admin page finds them: product set, user created and seen. */
function adminCustomer(bool $withUser = true, array $productSettings = []): Service
{
    $service = wizarrService(1);
    $service->product->settings = $productSettings + settings();
    if (!$withUser) {
        ext()->createServer($service, $service->product->settings, []);

        return $service;
    }
    subscribed($service->product->settings, 'mette', $service);
    ext()->getActions($service, $service->product->settings, $service->propertyArray()); // a page view records the user

    return $service;
}

function mailsTo(string $email): array
{
    return array_values(array_filter(\Illuminate\Support\Facades\Mail::$sent, fn ($m) => $m['to'] === $email));
}

/** A Tracearr that records what it was asked to stop. */
function fakeTracearr(): \Paymenter\Extensions\Servers\Wizarr\TracearrClient
{
    return new class('http://x', 'k') extends \Paymenter\Extensions\Servers\Wizarr\TracearrClient
    {
        public array $stopped = [];

        public function terminate(string $sessionId, string $reason): void
        {
            $this->stopped[] = [$sessionId, $reason];
        }
    };
}
