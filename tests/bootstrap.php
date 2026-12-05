<?php

/**
 * Loads Laravel/Paymenter stand-ins (shims.php) and the extension, and
 * defines the test kit (test(), same(), ok(), ...) and the fixtures.
 */

declare(strict_types=1);

require __DIR__ . '/shims.php';
require __DIR__ . '/../extensions/Servers/Paywarr/WizarrException.php';
require __DIR__ . '/../extensions/Servers/Paywarr/Security/Emails.php';
require __DIR__ . '/../extensions/Servers/Paywarr/Security/Security.php';
require __DIR__ . '/../extensions/Servers/Paywarr/Security/PageErrors.php';
require __DIR__ . '/../extensions/Servers/Paywarr/Admin/PaywarrMenu.php';
require __DIR__ . '/../extensions/Servers/Paywarr/Admin/AdminTheme.php';
require __DIR__ . '/../extensions/Servers/Paywarr/MediaAccessClient.php';
require __DIR__ . '/StubClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/SiloClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/DiscordException.php';
require __DIR__ . '/../extensions/Servers/Paywarr/DiscordClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/ShopGate.php';
require __DIR__ . '/../extensions/Servers/Paywarr/MaintenanceGate.php';
require __DIR__ . '/../extensions/Servers/Paywarr/SeerrException.php';
require __DIR__ . '/../extensions/Servers/Paywarr/SeerrClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/PlaySource.php';
require __DIR__ . '/../extensions/Servers/Paywarr/TracearrClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/TautulliClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/ArrClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/PlexClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/PlexServerCredential.php';
require __DIR__ . '/../extensions/Servers/Paywarr/OwnClient.php';
require __DIR__ . '/../extensions/Servers/Paywarr/PlexAccessClient.php';
foreach (glob(__DIR__ . '/../extensions/Servers/Paywarr/Concerns/*.php') as $concern) {
    require $concern;
}
require __DIR__ . '/../extensions/Servers/Paywarr/Paywarr.php';

use App\Exceptions\DisplayException;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;

$STUB = 'http://127.0.0.1:' . ($argv[1] ?? '8766');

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

function redeem(string $code, string $username, ?string $email = null): array
{
    return stub('/_test/redeem', ['code' => $code, 'username' => $username, 'email' => $email]);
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

function throws(callable $fn, string $needle, string $what): void
{
    try {
        $fn();
    } catch (WizarrException $e) {
        ok(stripos($e->getMessage(), $needle) !== false, $what . ' - message was: ' . $e->getMessage());

        return;
    }
    throw new RuntimeException($what . ' - nothing was thrown');
}

/** Fails unless $fn throws the exception Paymenter shows to the customer. */
function tellsCustomer(callable $fn, string $needle, string $what): void
{
    try {
        $fn();
    } catch (DisplayException $e) {
        ok(str_contains($e->getMessage(), $needle), $what . ' - message was: ' . $e->getMessage());

        return;
    } catch (Throwable $e) {
        throw new RuntimeException($what . ' - a raw ' . get_class($e) . ' reached the customer: ' . $e->getMessage());
    }
    throw new RuntimeException($what . ' - nothing was thrown');
}

function resetTokens(): array
{
    return array_values(array_filter(state()['reset_tokens'], fn ($t) => !$t['used']));
}

function test(string $name, callable $fn): void
{
    global $results;
    stub('/_test/reset');
    \Illuminate\Support\Facades\Cache::$store = [];
    // Paywarr -> Settings: each test starts with the settings on its server.
    \App\Models\Property::$rows = array_values(array_filter(\App\Models\Property::$rows, fn ($r) => ($r['key'] ?? '') !== 'settings'));
    \Paymenter\Extensions\Servers\Wizarr\Wizarr::forgetGlobalSettings();
    NotificationHelper::$sent = [];
    NotificationHelper::$fail = false;
    \App\Models\Service::$all = [];
    TestWizarr::$additionalServers = [];
    Log::$warnings = [];
    Log::$infos = [];

    try {
        $fn();
        $results['pass']++;
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        $results['fail'][] = $name;
        echo "  FAIL  $name\n      " . $e->getMessage() . "\n";
    }
}

/* ---------- fixtures ---------- */

/** The extension, with Discord's API pointed at the stub. */
class TestWizarr extends Wizarr
{
    public static array $additionalServers = [];

    private ?\Paymenter\Extensions\Servers\Wizarr\StubClient $stub = null;

    public function backendKind(): string
    {
        $kind = parent::backendKind();

        return $kind === 'unconfigured' ? 'wizarr' : $kind;
    }

    protected function primaryClient(): \Paymenter\Extensions\Servers\Wizarr\MediaAccessClient
    {
        if ($this->backendKind() !== 'wizarr') {
            return parent::primaryClient();
        }

        return $this->stub ??= new \Paymenter\Extensions\Servers\Wizarr\StubClient(
            (string) $this->config('host'),
            (string) $this->config('api_key'),
        );
    }

    protected function additionalServerRecords(): iterable
    {
        return self::$additionalServers;
    }

    protected function discordApiUrl(): string
    {
        return $GLOBALS['STUB'] . '/discord/api/v10';
    }

    protected function wizarrServices(): iterable
    {
        return $GLOBALS['TEST_SERVICES'] ?? [];
    }

    protected function plexUrls(): array
    {
        return ['plex_tv' => $GLOBALS['STUB'] . '/plextv', 'clients' => $GLOBALS['STUB'] . '/plexclients'];
    }
}

function ext(array $config = []): Wizarr
{
    global $STUB;

    return new TestWizarr($config + [
        'host' => $STUB . '/',
        'public_url' => 'https://join.example.com/',
        'api_key' => 'stub-key',
    ]);
}

function discordSettings(array $overrides = []): array
{
    return $overrides + [
        'discord_guild_id' => '100000000000000111',
        'discord_client_id' => 'client',
        'discord_client_secret' => 'secret',
        'discord_bot_token' => 'bot-token',
        'discord_invite_url' => 'https://discord.gg/example',
    ];
}

function discordCalls(): int
{
    return count(array_filter(state()['requests'], fn ($r) => str_starts_with($r['path'], 'discord:')));
}

/** What Paymenter's queue job does when it calls a hook: exceptions propagate. */
function tryHook(callable $fn): ?Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** retryPending() runner that calls the hooks the way ExtensionHelper would. */
function hookRunner(array $settings): callable
{
    return function (string $action, Service $service) use ($settings) {
        $action === 'suspend'
            ? ext()->suspendServer($service, $settings, $service->propertyArray())
            : ext()->terminateServer($service, $settings, $service->propertyArray());
    };
}

function settings(array $overrides = []): array
{
    return $overrides + [
        'server_ids' => ['1'],          // Jellyfin
        'library_ids' => ['10', '11'],
        'link_lifetime' => '7',
        'access_days' => null,
        'allow_downloads' => false,
        'allow_live_tv' => false,
        'login_url' => 'https://jellyfin.example.com',
    ];
}

function service(int $id = 1, string $email = 'mette@example.com'): Service
{
    return new Service($id, new User($email));
}

/** Subscribes and creates the user, as a paying customer would. */
function subscribed(array $settings, string $username = 'mette', ?Service $service = null): Service
{
    $service ??= service();
    $data = ext()->createServer($service, $settings, $service->propertyArray());
    redeem($data['invite_code'], $username, $service->user->email);

    return $service;
}

/**
 * A property of the first media server: subscriptions made since 1.11 keep
 * one invitation per server ("wizarr_invite_code:1"), older ones one without
 * a suffix.
 */
function grantProp($serviceOrProperties, string $name): ?string
{
    $props = is_array($serviceOrProperties) ? $serviceOrProperties : $serviceOrProperties->propertyArray();
    if (isset($props[$name])) {
        return $props[$name];
    }
    foreach ($props as $key => $value) {
        if (str_starts_with((string) $key, $name . ':')) {
            return $value;
        }
    }

    return null;
}

/**
 * A subscription as versions before 1.11 made it: one invitation for all of
 * the product's servers, stored without a server suffix, already redeemed.
 */
function legacySubscription(array $settings, string $username = 'mette', int $id = 1): Service
{
    global $STUB;
    $invitation = (new \Paymenter\Extensions\Servers\Wizarr\StubClient($STUB . '/', 'stub-key'))->createInvitation([
        'server_ids' => array_map('intval', is_array($settings['server_ids']) ? $settings['server_ids'] : explode(',', $settings['server_ids'])),
        'duration' => 'unlimited',
        'unlimited' => false,
    ]);
    $service = service($id);
    foreach (['wizarr_invitation_id' => (string) $invitation['id'], 'wizarr_invite_code' => $invitation['code'], 'wizarr_invite_url' => 'https://join.example.com/j/' . $invitation['code']] as $key => $value) {
        $service->properties()->updateOrCreate(['key' => $key], ['name' => $key, 'value' => $value]);
    }
    redeem($invitation['code'], $username, $service->user->email);
    ext()->getActions($service, $settings, $service->propertyArray()); // records the users, as a page view did

    return $service;
}

/** The actions without the "Overview" tab. */
function acts(array $actions): array
{
    return array_values(array_filter($actions, fn ($a) => $a['type'] !== 'view'));
}

function labels(array $actions): array
{
    // The "Overview" tab (a view) is tested on its own.
    return array_values(array_map(fn ($a) => $a['type'] . ':' . ($a['label'] ?? '') . (isset($a['text']) ? '=' . $a['text'] : ''), array_filter($actions, fn ($a) => $a['type'] !== 'view')));
}

echo "\nPaymenter Wizarr extension\n\n";
