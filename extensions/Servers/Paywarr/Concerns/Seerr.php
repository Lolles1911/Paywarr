<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Events\Service\Created as ServiceCreated;
use App\Events\InvoiceItem\Creating as InvoiceItemCreating;
use App\Events\InvoiceTransaction\Updated as TransactionUpdated;
use App\Events\ServiceUpgrade\Updated as ServiceUpgradeUpdated;
use App\Jobs\Server\SuspendJob;
use App\Jobs\Server\UnsuspendJob;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Helpers\NotificationHelper;
use App\Models\Property;
use App\Models\Service;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use App\Actions\Auth\Login as LoginAction;
use Filament\Notifications\Notification as AdminNotification;
use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Discord\Provider as DiscordProvider;
use Throwable;
use Paymenter\Extensions\Servers\Wizarr\DiscordClient;
use Paymenter\Extensions\Servers\Wizarr\DiscordException;
use Paymenter\Extensions\Servers\Wizarr\SeerrClient;
use Paymenter\Extensions\Servers\Wizarr\SeerrException;
use Paymenter\Extensions\Servers\Wizarr\ShopGate;
use Paymenter\Extensions\Servers\Wizarr\SiloClient;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;

/** Seerr as a paid add-on: accounts, permissions, request packages. Part of Wizarr (Paywarr); uses its constants and helpers. */
trait Seerr
{
    /* ------------------------------------------------------------------
     | Seerr add-on
     * ----------------------------------------------------------------- */

    /** Bought as an option on the subscription, or included in the product. */
    public function wantsSeerr(array $productSettings, array $properties): bool
    {
        return $this->seerrPlan($productSettings, $properties) !== null;
    }

    /**
     * What the requests option's value means: null for no Seerr, otherwise
     * the request limit ([limit, days], null = Seerr's defaults, limit 0 =
     * no limit):
     *
     *   no / nej / 0      no Seerr
     *   yes / ja / 1      Seerr, with Seerr's default limits
     *   5                 5 movies and 5 TV seasons a week
     *   10/30             10 of each per 30 days
     *   unlimited         no limit
     *
     * @return array{limit: ?int, days: ?int}|null
     */
    public function seerrPlan(array $productSettings, array $properties): ?array
    {
        return self::requestPackagePlan(self::requestsChoice($properties))
            ?? ($this->truthy($productSettings['seerr_included'] ?? false) || $this->config('requests_page_for') === 'all'
                ? ['limit' => null, 'days' => null]
                : null);
    }

    /** Parses a selected request package before applying product or shop defaults. */
    public static function requestPackagePlan(?string $choice): ?array
    {
        $value = strtolower(trim((string) $choice));
        $default = ['limit' => null, 'days' => null];

        if (in_array($value, ['ja', 'yes', 'y', '1', 'true', 'on'], true)) {
            return $default;
        }
        if (in_array($value, ['unlimited', 'ubegrænset', 'ubegraenset'], true)) {
            return ['limit' => 0, 'days' => null];
        }
        if (preg_match('#^(\d+)\s*(?:/\s*(\d+))?$#', $value, $match) && (int) $match[1] > 0) {
            return ['limit' => (int) $match[1], 'days' => isset($match[2]) && (int) $match[2] > 0 ? (int) $match[2] : 7];
        }

        return null;
    }

    /**
     * The plan with the extra requests bought and not expired on top. Only a
     * plan with a limit can grow; "unlimited" and Seerr's/Silo's defaults stay.
     */
    public function withExtraRequests(?array $plan, array $properties, ?int $now = null): ?array
    {
        $extra = $this->extraRequests($properties, $now);
        if ($plan === null || $extra === 0 || (int) $plan['limit'] <= 0) {
            return $plan;
        }

        return ['limit' => (int) $plan['limit'] + $extra, 'days' => $plan['days']];
    }

    /** Extra requests on a subscription that have not expired yet. */
    public function extraRequests(array $properties, ?int $now = null): int
    {
        $now ??= time();
        $sum = 0;
        foreach ($this->extraRequestList($properties) as $entry) {
            if ((int) $entry['until'] > $now) {
                $sum += (int) $entry['n'];
            }
        }

        return $sum;
    }

    /** @return array<int, array{n: int, until: int, from: int}> */
    private function extraRequestList(array $properties): array
    {
        $list = json_decode((string) ($properties[self::PROP_EXTRA_REQUESTS] ?? ''), true);

        return is_array($list) ? array_values(array_filter($list, fn ($e) => is_array($e) && isset($e['n'], $e['until'], $e['from']))) : [];
    }

    /** The customer's choice in the requests option ("requests", or "seerr" as it was called before). */
    public static function requestsChoice(array $properties): ?string
    {
        foreach ([self::REQUESTS_OPTION, self::SEERR_OPTION] as $option) {
            if (isset($properties[$option]) && trim((string) $properties[$option]) !== '') {
                return (string) $properties[$option];
            }
        }

        return null;
    }

    /** "5/7", "0/" or "default": the plan as stored on the service. */
    private function quotaKey(array $plan): string
    {
        return $plan['limit'] === null ? 'default' : $plan['limit'] . '/' . ($plan['days'] ?? '');
    }

    private function requestServerSelection(array $settings): array
    {
        return (array) ($settings['request_server_ids'] ?? ['primary']);
    }

    /** Read-only preview of the Requests destinations selected on a product. */
    public function requestSetupReport(array $settings): array
    {
        if ($this->usesDirectRequests($settings)) {
            return [
                'Radarr' => $this->directArr('movie') ? 'Direct · Movies' : 'Set the URL, API key, root folder and quality profile in Paywarr Settings.',
                'Sonarr' => $this->directArr('episode') ? 'Direct · Missing episodes from existing series' : 'Set the URL and API key in Paywarr Settings.',
            ];
        }
        $rows = [];
        $selected = $this->requestServerSelection($settings);
        if (in_array('primary', $selected, true)) {
            $rows['Main media server'] = $this->requestConnectionSummary(false);
        }
        $additional = $this->additionalConnections();
        $included = $this->idList($settings['additional_server_ids'] ?? []);
        foreach ($this->idList($selected) as $id) {
            $connection = $additional[$id] ?? null;
            $label = $connection['name'] ?? 'Server #' . $id;
            if (!in_array($id, $included, true) || $connection === null) {
                $rows[$label] = 'Add this connection under Additional media servers, or remove it from Requests.';
                continue;
            }
            $rows[$label] = $connection['ext']->requestConnectionSummary(true);
        }

        return $rows;
    }

    private function requestConnectionSummary(bool $additional): string
    {
        if ($this->isSilo()) {
            return 'Silo · Uses its own request system. Enable Allow requests in Silo Admin.';
        }
        $selected = (string) $this->config('requests_seerr_instance');
        if ($selected === '' && $additional) {
            return 'Choose Seerr for requests on this connection under Servers.';
        }
        $type = (string) $this->config('media_type');
        if ($selected !== '' && !in_array($selected, $this->seerrInstances(), true)) {
            return 'Seerr ' . $selected . ' is incomplete. Set its internal URL and API key in Paywarr Settings → Connections.';
        }
        try {
            $match = $this->seerrForUsers([['type' => $type]], $selected);
            if ($match === null) {
                return $selected === ''
                    ? 'No Seerr serves this media server type. Configure Seerr in Paywarr Settings → Connections.'
                    : 'Seerr ' . $selected . ' does not serve ' . ucfirst($type) . '. Check the server selected in Seerr.';
            }

            return 'Seerr ' . $match[0] . ' · ' . ucfirst($match[1]);
        } catch (Throwable) {
            return 'Could not verify Seerr. Check its internal URL and API key in Paywarr Settings → Connections.';
        }
    }

    private function supportsAdditionalRequests(): bool
    {
        return $this->isSilo() || in_array((string) $this->config('requests_seerr_instance'), $this->seerrInstances(), true);
    }

    private function requestTopUpScope(array $settings): ?string
    {
        if ($this->usesDirectRequests($settings)) {
            return $this->directArr('movie') || $this->directArr('episode') ? '' : null;
        }
        if (in_array('primary', $this->requestServerSelection($settings), true) && ($this->isSilo() || $this->seerrConfigured())) {
            return '';
        }
        $first = array_key_first($this->additionalRequestConnections($settings));

        return $first === null ? null : (string) $first;
    }

    /** The secondary connections enabled for Requests on this product. */
    private function additionalRequestConnections(array $settings): array
    {
        $ids = array_intersect($this->idList($this->requestServerSelection($settings)), $this->idList($settings['additional_server_ids'] ?? []));

        return $ids === [] ? [] : array_filter(array_intersect_key($this->additionalConnections(), array_flip($ids)),
            fn ($connection) => $connection['ext']->supportsAdditionalRequests());
    }

    private const REQUEST_ACCOUNT_PROPS = [self::PROP_SILO_REQUESTS, self::PROP_SEERR_USER, self::PROP_SEERR_INSTANCE,
        self::PROP_SEERR_SAVED_PERMISSIONS, self::PROP_SEERR_QUOTA];

    private function requestAccountProperties(array $properties, string $scope): array
    {
        foreach (self::REQUEST_ACCOUNT_PROPS as $prop) {
            $properties[$prop] = $properties[$prop . ':' . $scope] ?? null;
        }

        return $properties;
    }

    private function setRequestAccountProperty(Service $service, string $scope, string $prop, string $name, ?string $value): void
    {
        $this->setProperty($service, $scope === '' ? $prop : $prop . ':' . $scope, $name, $value);
    }

    /** The subscription owner's media account on exactly one additional connection. */
    private function additionalRequestUsers(array $properties, string $scope, bool $resolve, ?Service $remember = null): array
    {
        $grant = (string) (self::ADDITIONAL_SERVER_OFFSET + (int) $scope);
        if (!in_array($grant, $this->grantKeys($properties), true)) {
            return [];
        }

        return $this->withGrant($grant, function () use ($properties, $resolve, $remember) {
            $view = $this->grantView($properties);
            if (!$resolve) {
                return $this->parseUsers((string) ($view[self::PROP_USERS] ?? ''));
            }
            $users = $this->resolveUsers($view, $this->findInvitation($view));
            if ($remember !== null && $users !== [] && empty($view[self::PROP_USERS])) {
                $this->rememberUsers($remember, $users);
            }

            return $users;
        });
    }

    public function syncSeerr(Service $service, array $productSettings, array $properties, string $state): void
    {
        if ($this->usesDirectRequests($productSettings)) {
            $disabledState = $state === 'ended' ? 'ended' : 'suspended';
            try {
                $this->syncRequestAccount($service, $productSettings, $properties, $disabledState, '');
            } finally {
                $this->syncAdditionalRequestAccounts($service, $productSettings, $properties, $disabledState, null);
            }

            return;
        }

        $primary = in_array('primary', $this->requestServerSelection($productSettings), true);
        $pinned = (string) $this->config('requests_seerr_instance');
        if ($state !== 'ended' && $this->moveLegacyRequestAccount($service, $productSettings, $properties, $primary, $pinned)) {
            $properties = ExtensionHelper::getServiceProperties($service);
        }
        $primaryState = $primary || $state === 'ended' ? $state : ($this->isSilo() ? 'suspended' : 'ended');
        $topUpScope = $this->requestTopUpScope($productSettings);
        $main = $topUpScope === '' ? $properties : array_diff_key($properties, [self::PROP_EXTRA_REQUESTS => true]);
        try {
            $this->syncRequestAccount($service, $productSettings, $main, $primaryState,
                pinned: $pinned, primaryOnly: array_key_exists('request_server_ids', $productSettings));
        } finally {
            $this->syncAdditionalRequestAccounts($service, $productSettings, $properties, $state, $topUpScope);
        }
    }

    /** Keep an existing Seerr account when its connection now has its own destination. */
    private function moveLegacyRequestAccount(Service $service, array $settings, array $properties, bool $primary, string $pinned): bool
    {
        $user = (string) ($properties[self::PROP_SEERR_USER] ?? '');
        if ($user === '') {
            return false;
        }
        $instance = (string) ($properties[self::PROP_SEERR_INSTANCE] ?? '1');
        foreach ($this->additionalRequestConnections($settings) as $id => $connection) {
            $ext = $connection['ext'];
            $scope = (string) $id;
            if ($ext->isSilo() || (string) $ext->config('requests_seerr_instance') !== $instance
                || ($primary && ($pinned === $instance || ($pinned === '' && $this->config('media_type') === $ext->config('media_type'))))
                || !$this->additionalRequestUsers($properties, $scope, false)) {
                continue;
            }
            $scoped = $this->requestAccountProperties($properties, $scope);
            if (!empty($scoped[self::PROP_SEERR_USER]) && (string) $scoped[self::PROP_SEERR_USER] !== $user) {
                continue;
            }
            foreach ([self::PROP_SEERR_INSTANCE, self::PROP_SEERR_SAVED_PERMISSIONS, self::PROP_SEERR_QUOTA, self::PROP_SEERR_USER] as $prop) {
                $this->setRequestAccountProperty($service, $scope, $prop, 'Requests account', isset($properties[$prop]) ? (string) $properties[$prop] : null);
            }
            $this->forgetSeerrAccount($service, '');

            return true;
        }

        return false;
    }

    private function syncAdditionalRequestAccounts(Service $service, array $settings, array $properties, string $state, ?string $topUpScope): void
    {
        $connections = $this->additionalRequestConnections($settings);
        $ids = array_unique([...array_keys($connections), ...$this->idList($settings['additional_server_ids'] ?? [])]);
        foreach (array_keys($properties) as $prop) {
            if (preg_match('/^(?:' . self::PROP_SEERR_USER . '|' . self::PROP_SILO_REQUESTS . '):(\d+)$/', $prop, $match)) {
                $ids[] = (int) $match[1];
            }
        }
        $primaryInstance = null;
        $current = ExtensionHelper::getServiceProperties($service);
        if (!empty($current[self::PROP_SEERR_USER])) {
            $primaryInstance = (string) ($current[self::PROP_SEERR_INSTANCE] ?? '1');
        }
        $usedInstances = $primaryInstance === null ? [] : [$primaryInstance];
        $grants = $this->grantKeys($properties);
        foreach (array_unique($ids) as $id) {
            $connection = $this->additionalConnections()[$id] ?? null;
            if ($connection === null) {
                continue;
            }
            $scope = (string) $id;
            $ext = $connection['ext'];
            if (!$ext->isSilo() && !isset($connections[$id]) && empty($properties[self::PROP_SEERR_USER . ':' . $scope])) {
                continue;
            }
            $pinned = (string) $ext->config('requests_seerr_instance');
            $hasGrant = in_array((string) (self::ADDITIONAL_SERVER_OFFSET + $id), $grants, true);
            $enabled = isset($connections[$id]) && $hasGrant && ($ext->isSilo() || !in_array($pinned, $usedInstances, true));
            if ($enabled && !$ext->isSilo()) {
                $usedInstances[] = $pinned;
            }
            $sourceState = $enabled ? $state : ($ext->isSilo() && $hasGrant && $state !== 'ended' ? 'suspended' : 'ended');
            $view = $this->requestAccountProperties($properties, $scope);
            if ($scope !== $topUpScope) {
                unset($view[self::PROP_EXTRA_REQUESTS]);
            }
            try {
                $ext->syncRequestAccount($service, $settings, $view, $sourceState, $scope, $pinned,
                    fn (bool $resolve) => $this->additionalRequestUsers($properties, $scope, $resolve, $service));
            } catch (Throwable $e) {
                Log::warning('Paywarr: Requests for service ' . $service->id . ' on server ' . $scope . ' not updated, will retry: ' . $e->getMessage());
            }
        }
    }

    /**
     * Brings the customer's Seerr account in line with their subscription.
     *
     *   active + add-on    -> account exists (imported once the Jellyfin user
     *                         exists), permissions as before a suspension
     *   suspended + add-on -> account kept, all permissions taken away until
     *                         paid; Seerr keeps people logged in for 30 days
     *   ended / no add-on  -> account deleted (Seerr deletes their requests)
     *
     * Only accounts this extension imported are ever changed or deleted. A
     * customer who already had a Seerr account is left alone.
     *
     * @param  string  $state  'active', 'suspended' or 'ended'
     */
    private function syncRequestAccount(Service $service, array $productSettings, array $properties, string $state,
        string $scope = '', string $pinned = '', ?callable $usersFor = null, bool $primaryOnly = false): void
    {
        if ($this->isSilo()) {
            $this->syncSiloRequests($service, $productSettings, $properties, $state, $scope, $usersFor);

            return;
        }
        if (!$this->seerrConfigured()) {
            return;
        }
        $instance = (string) ($properties[self::PROP_SEERR_INSTANCE] ?? '') ?: '1';
        $managed = (int) ($properties[self::PROP_SEERR_USER] ?? 0);

        if ($state === 'ended' || !$this->wantsSeerr($productSettings, $properties)) {
            if ($managed && in_array($instance, $this->seerrInstances(), true)) {
                $this->seerr($instance)->deleteUser($managed);
            }
            if ($managed) {
                $this->forgetSeerrAccount($service, $scope);
            }

            return;
        }

        // That Seerr was removed from the settings, or the account in Seerr by hand.
        if ($managed && (!in_array($instance, $this->seerrInstances(), true) || !$this->seerr($instance)->userExists($managed))) {
            $managed = 0;
        }
        // The customer's media servers changed, and another Seerr serves them now.
        if ($managed && $pinned !== '' && $pinned !== $instance) {
            $this->seerr($instance)->deleteUser($managed);
            $managed = 0;
        }
        if ($managed && $state === 'active') {
            $target = $this->seerrForUsers($usersFor ? $usersFor(true) : $this->allUsers($properties, primaryOnly: $primaryOnly), $pinned);
            if ($target !== null && $target[0] !== $instance) {
                $this->seerr($instance)->deleteUser($managed);
                $managed = 0;
                Log::info('Paywarr: service ' . $service->id . ' moves to another Seerr (its media servers changed).');
            }
        }
        if (!$managed && (int) ($properties[self::PROP_SEERR_USER] ?? 0)) {
            $this->forgetSeerrAccount($service, $scope);
            $properties[self::PROP_SEERR_SAVED_PERMISSIONS] = null;
            $properties[self::PROP_SEERR_QUOTA] = null;
        }

        if (!$managed) {
            if ($state === 'suspended') {
                return; // never create access for someone who has not paid
            }
            // Each Seerr is connected to one media server: the customer's user
            // on the first server that has a Seerr gets the account.
            $users = $usersFor ? $usersFor(true) : $this->allUsers($properties, primaryOnly: $primaryOnly);
            $target = $this->seerrForUsers($users, $pinned);
            if ($target === null) {
                return; // no user yet, or none on a server any Seerr is connected to
            }
            [$instance, $type] = $target;
            $mine = array_values(array_filter($users, fn ($user) => $user['type'] === $type));
            $managed = $type === 'plex'
                ? $this->importPlexUser($this->seerr($instance), $mine)
                : $this->importJellyfinUser($this->seerr($instance), $mine);
            if ($managed === null) {
                return;
            }
            $this->setRequestAccountProperty($service, $scope, self::PROP_SEERR_USER, 'Seerr user ID', (string) $managed);
            $this->setRequestAccountProperty($service, $scope, self::PROP_SEERR_INSTANCE, 'Seerr instance', $instance === '1' ? null : $instance);
        }
        $seerr = $this->seerr($instance);

        $saved = $properties[self::PROP_SEERR_SAVED_PERMISSIONS] ?? null;
        if ($state === 'suspended' && ($saved === null || $saved === '')) {
            $current = $seerr->permissions($managed);
            if ($current !== 0) {
                $this->setRequestAccountProperty($service, $scope, self::PROP_SEERR_SAVED_PERMISSIONS, 'Seerr permissions before suspension', (string) $current);
                $seerr->setPermissions($managed, 0);
            }
        } elseif ($state === 'active' && $saved !== null && $saved !== '') {
            $seerr->setPermissions($managed, (int) $saved);
            $this->setRequestAccountProperty($service, $scope, self::PROP_SEERR_SAVED_PERMISSIONS, '', null);
        }

        // The request limit the customer bought, sent only when it changes.
        if ($state === 'active') {
            $plan = $this->withExtraRequests($this->seerrPlan($productSettings, $properties), $properties);
            [$bonus, $refunds] = $this->reviewRequestRefunds($service, $properties, $instance, $managed, $seerr, $plan);
            $key = $this->quotaKey($plan);
            if ($bonus['movie'] || $bonus['tv']) {
                $key .= '|' . $bonus['movie'] . '|' . $bonus['tv'];
            }
            // Nothing stored means Seerr's defaults, as a freshly imported user has.
            $stored = (string) ($properties[self::PROP_SEERR_QUOTA] ?? '');
            if (($stored === '' ? 'default' : $stored) !== $key) {
                $seerr->setQuota($managed, $plan['limit'], $plan['days'], $bonus['movie'], $bonus['tv']);
                $this->setRequestAccountProperty($service, $scope, self::PROP_SEERR_QUOTA, 'Seerr request limit', $key);
            }
            foreach ($refunds as $property => $refund) {
                $this->setProperty($service, $property, 'Request refund', json_encode($refund, JSON_THROW_ON_ERROR));
            }
        }
    }

    /** A Jellyfin or Emby user into Seerr; null when they already had an account there. */
    private function importJellyfinUser(SeerrClient $seerr, array $users): ?int
    {
        $usernames = array_column($users, 'username');
        $match = null;
        foreach ($seerr->mediaServerUsers() as $candidate) {
            foreach ($usernames as $name) {
                if ($match === null && strcasecmp($candidate['username'], $name) === 0) {
                    $match = $candidate;
                }
            }
        }
        if ($match === null) {
            throw new SeerrException('Seerr does not list a user called "' . $usernames[0] . '". Is Seerr connected to the same Jellyfin or Emby?');
        }
        if ($seerr->userIdForJellyfinUser($match['id']) !== null) {
            Log::info('Paywarr: ' . $match['username'] . ' already had a Seerr account; it is left as it is and not managed by Paymenter.');

            return null;
        }

        return $seerr->importJellyfinUser($match['id']);
    }

    /**
     * A Plex user into Seerr, found by e-mail or username. Seerr only lists
     * Plex users without an account, who have accepted the share: anyone else
     * is left alone (and tried again next hour).
     */
    private function importPlexUser(SeerrClient $seerr, array $users): ?int
    {
        $wanted = [];
        foreach ($users as $user) {
            $wanted[] = strtolower($user['username']);
            if (($user['email'] ?? '') !== '') {
                $wanted[] = strtolower($user['email']);
            }
        }
        foreach ($seerr->plexUsersToImport() as $candidate) {
            if (in_array(strtolower($candidate['email']), $wanted, true) || in_array(strtolower($candidate['username']), $wanted, true)) {
                return $seerr->importPlexUser($candidate['id']);
            }
        }
        Log::info('Paywarr: Seerr has no Plex user to import for ' . ($users[0]['username'] ?? '?') . ' (they already have an account, or have not accepted the share yet).');

        return null;
    }

    private function forgetSeerrAccount(Service $service, string $scope): void
    {
        foreach ([self::PROP_SEERR_USER, self::PROP_SEERR_SAVED_PERMISSIONS, self::PROP_SEERR_QUOTA, self::PROP_SEERR_INSTANCE] as $prop) {
            $this->setRequestAccountProperty($service, $scope, $prop, '', null);
        }
    }

    /**
     * Which Seerr serves these users: [instance, media server type], for the
     * first of Jellyfin, Emby and Plex they have that a Seerr is connected to.
     */
    private function seerrForUsers(array $users, string $pinned = ''): ?array
    {
        $types = array_unique(array_column($users, 'type'));
        foreach (['jellyfin', 'emby', 'plex'] as $type) {
            if (!in_array($type, $types, true)) {
                continue;
            }
            foreach ($this->seerrInstances() as $n) {
                if ($pinned !== '' && $n !== $pinned) {
                    continue;
                }
                if ($this->seerrType($n) === $type) {
                    return [$n, $type];
                }
            }
        }

        return null;
    }

    /** The configured Seerr instances: "1" (the first fields), "2", "3". */
    private function seerrInstances(): array
    {
        return array_values(array_filter(['1', '2', '3'], fn ($n) => trim((string) $this->config($this->seerrPrefix($n) . 'url')) !== ''
            && trim((string) $this->config($this->seerrPrefix($n) . 'api_key')) !== ''));
    }

    private function seerrPrefix(string $n): string
    {
        return $n === '1' ? 'seerr_' : 'seerr' . $n . '_';
    }

    /** The media server a Seerr is connected to, asked once an hour. */
    private function seerrType(string $n): ?string
    {
        $url = trim((string) $this->config($this->seerrPrefix($n) . 'url'));

        return Cache::remember('wizarr:seerr-media-type:' . md5($url), 3600, fn () => $this->seerr($n)->mediaServerType());
    }

    /** Seerr must never break a payment: log it and let the hourly run try again. */
    private function syncSeerrQuietly(Service $service, string $state): void
    {
        if (!$service->product) {
            return;
        }
        try {
            $this->withGrant('', fn () => $this->syncSeerr(
                $service,
                ExtensionHelper::settingsToArray($service->product->settings),
                ExtensionHelper::getServiceProperties($service),
                $state,
            ));
        } catch (Throwable $e) {
            Log::warning('Paywarr: Seerr for service ' . $service->id . ' not updated, will retry: ' . $e->getMessage());
        }
    }

    /** Hourly: every subscription on a Wizarr product. */
    public function reconcileSeerr(?iterable $services = null): void
    {
        $services ??= Service::whereIn('status', ['active', 'suspended', 'cancelled'])
            ->whereHas('product.server', fn ($query) => $query->where('extension', 'Wizarr'))
            ->get();
        foreach ($services as $service) {
            $state = ['active' => 'active', 'suspended' => 'suspended', 'cancelled' => 'ended'][$service->status];
            // Each subscription with its own server's settings: Wizarr's Seerr, or Silo's requests.
            $ext = $this->forServiceServer($service);
            $ext->syncSeerrQuietly($service, $state);
            $settings = ExtensionHelper::settingsToArray($service->product?->settings ?? []);
            if ($state === 'active' && $ext->usesDirectRequests($settings)) {
                try {
                    $ext->reconcileDirectRequests($service, $settings, ExtensionHelper::getServiceProperties($service));
                } catch (Throwable $e) {
                    Log::warning('Paywarr could not reconcile direct Requests for service ' . $service->id . '.', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /** @var array<int, static> */
    private array $serverInstances = [];

    /**
     * The extension with the settings of the server a service's product is on.
     * Paymenter boots one instance, with the first Wizarr server's settings,
     * for the hourly run; a shop with a Wizarr and a Silo server needs each
     * subscription handled with its own server's.
     */
    private function forServiceServer(Service $service): static
    {
        $server = $service->product?->server;
        if (!$server || !isset($server->id)) {
            return $this;
        }

        return $this->serverInstances[(int) $server->id] ??= new static(self::serverSettings($server));
    }

    private function isSilo(): bool
    {
        return $this->config('backend') === 'silo';
    }

    /** Paywarr's own invitations (Jellyfin or Emby directly): one media server, users made in the client area. */
    public function isOwn(): bool
    {
        return $this->config('backend') === 'own';
    }

    /** What a server connects to: Silo, a direct media server, or nothing yet. */
    public function backendKind(): string
    {
        return $this->isSilo() ? 'silo' : ($this->isOwn() ? 'own' : 'unconfigured');
    }

    /**
     * On Silo the requests option sells Silo's own requests: allowed with the
     * package's limit while active, not allowed otherwise. Sent only when
     * that changes. The account itself goes when the subscription ends.
     */
    private function syncSiloRequests(Service $service, array $productSettings, array $properties, string $state, string $scope, ?callable $usersFor): void
    {
        if ($state === 'ended') {
            $this->setRequestAccountProperty($service, $scope, self::PROP_SILO_REQUESTS, '', null);

            return;
        }
        $users = array_values(array_filter($usersFor ? $usersFor(false) : $this->allUsers($properties, resolve: false, primaryOnly: true), fn ($user) => $user['type'] === 'silo'));
        if (!$users) {
            $users = array_values(array_filter($usersFor ? $usersFor(true) : $this->allUsers($properties, primaryOnly: true), fn ($user) => $user['type'] === 'silo'));
        }
        if (!$users) {
            return; // no account yet
        }
        $plan = $state === 'active' ? $this->withExtraRequests($this->seerrPlan($productSettings, $properties), $properties) : null;
        $key = $plan === null ? 'off' : $this->quotaKey($plan);
        if ($scope !== '') {
            $key = implode(',', array_column($users, 'id')) . ':' . $key;
        }
        if ((string) ($properties[self::PROP_SILO_REQUESTS] ?? '') === $key) {
            return;
        }
        foreach ($users as $user) {
            $this->client()->setRequestsAllowed($user['id'], $plan !== null);
            if ($plan !== null) {
                $this->client()->setRequestLimit($user['id'], $plan['limit'], $plan['days']);
            }
        }
        $this->setRequestAccountProperty($service, $scope, self::PROP_SILO_REQUESTS, 'Silo requests', $key);
    }

    private static bool $seerrGuardListener = false;

    /**
     * Refuses Requests (Seerr) for a choice of media servers that Seerr is
     * not connected to: Seerr only imports users of its own media server, so
     * the customer would pay for something they cannot use. If Seerr or
     * Wizarr cannot be asked, the purchase goes ahead (and is logged).
     *
     * @param  string|array|null  $seerrTypes  for tests; asked from Seerr otherwise
     */
    public function checkSeerrServer(array $productSettings, array $properties, string|array|null $seerrTypes = null): void
    {
        if ($this->usesDirectRequests($productSettings)) {
            if ($this->directRequestPlan($productSettings, $properties) !== null && !$this->directArr('movie') && !$this->directArr('episode')) {
                throw new DisplayException(self::t('Requests are being set up. Please contact the shop before ordering this package.'));
            }

            return;
        }
        if ($this->additionalRequestConnections($productSettings) !== []) {
            return;
        }
        // Silo has its own requests: they always fit.
        if ($this->isSilo() || !$this->seerrConfigured() || !$this->wantsSeerr($productSettings, $properties)) {
            return;
        }
        try {
            $seerrTypes = $seerrTypes === null ? array_map(fn ($n) => $this->seerrType($n), $this->seerrInstances()) : (array) $seerrTypes;
            if (in_array(null, $seerrTypes, true)) {
                return; // a Seerr without a media server: nothing to check against
            }
            $types = array_map(fn ($id) => $this->serverInfo()[$id]['type'] ?? '', $this->chosenServerIds($productSettings, $properties));
        } catch (Throwable $e) {
            Log::warning('Paywarr: could not check that Requests fit the chosen media server; the purchase goes ahead: ' . $e->getMessage());

            return;
        }
        if (!array_intersect($seerrTypes, $types)) {
            $names = array_map(fn ($type) => ['jellyfin' => 'Jellyfin', 'emby' => 'Emby', 'plex' => 'Plex'][$type] ?? $type, array_values(array_unique($seerrTypes)));
            $name = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' ' . self::t('or') . ' ' . end($names) : $names[0];

            throw new DisplayException(self::t('Requests need :server. Choose a media server with :server, or remove Requests.', ['server' => $name]));
        }
    }

    /** InvoiceItem "creating": an order's line, after its options are saved. */
    public function guardSeerrForItem($item): void
    {
        if (($item->reference_type ?? null) !== Service::class || !($service = $item->reference)) {
            return;
        }
        $server = $service->product?->server;
        if ($server?->extension !== 'Wizarr') {
            return;
        }
        $extension = new static(self::serverSettings($server));
        $productSettings = ExtensionHelper::settingsToArray($service->product->settings);
        if ($extension->isTopUp($productSettings)) {
            if ($extension->topUpTarget($service) === null) {
                throw new DisplayException(self::t('Extra requests add to a subscription with a request package. You need one first.'));
            }

            return;
        }
        $extension->checkSeerrServer($productSettings, ExtensionHelper::getServiceProperties($service));
    }

    /**
     * ServiceUpgrade "updated", after the new options are saved: when its
     * invoice is attached, or when a free change is completed at once. Never
     * when a paid upgrade completes after payment.
     */
    public function guardSeerrForUpgrade($upgrade): void
    {
        $invoiceAttached = $upgrade->status === 'pending' && $upgrade->wasChanged('invoice_id');
        $freeCompleted = $upgrade->status === 'completed' && $upgrade->wasChanged('status') && empty($upgrade->invoice_id);
        $server = $upgrade->product?->server;
        if ((!$invoiceAttached && !$freeCompleted) || $server?->extension !== 'Wizarr') {
            return;
        }

        // The service's options, with the upgrade's new choices on top.
        $properties = ExtensionHelper::getServiceProperties($upgrade->service);
        foreach ($upgrade->configs as $config) {
            $properties[$config->configOption->env_variable] = $config->configValue->env_variable ?? $config->configValue->name;
        }
        (new static(self::serverSettings($server)))
            ->checkSeerrServer(ExtensionHelper::settingsToArray($upgrade->product->settings), $properties);
    }

    private function seerrConfigured(): bool
    {
        return $this->seerrInstances() !== [];
    }

    /** @var array<string, SeerrClient> */
    private array $seerrClients = [];

    private function seerr(string $n = '1'): SeerrClient
    {
        return $this->seerrClients[$n] ??= new SeerrClient(
            trim((string) $this->config($this->seerrPrefix($n) . 'url')),
            trim((string) $this->config($this->seerrPrefix($n) . 'api_key')),
        );
    }
}
