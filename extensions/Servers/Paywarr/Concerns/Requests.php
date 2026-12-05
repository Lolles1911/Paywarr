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

/** The Requests tab and extra requests (top-ups). Part of Wizarr (Paywarr); uses its constants and helpers. */
trait Requests
{
    private function requestKinds($user): array
    {
        return Cache::remember('wizarr:request-kinds:' . $user->id, 300,
            fn () => array_values(array_unique([
                ...array_column($this->librarySources($user, null, true), 'kind'),
                ...($this->directRequestSources($user) ? ['arr'] : []),
            ])));
    }

    /** The Requests shortcut above the customer dashboard widgets. */
    public function renderRequestsShortcut(): array
    {
        $kinds = Auth::check() ? $this->requestKinds(Auth::user()) : [];
        if ($kinds === []) {
            return [];
        }

        $siloOnly = $kinds === ['silo'];
        $description = $siloOnly
            ? self::t('Find a movie or series, choose Request in Silo, and confirm with your Silo account.')
            : self::t('Find a movie or series and track its status under My requests.');
        $url = $this->routeOr('extensions.wizarr.requests', '/paywarr/requests');

        return ['view' => new HtmlString('<section class="bg-background-secondary border border-neutral rounded-lg p-4">'
            . '<h2 class="text-xl font-semibold">' . e(self::t('Requests')) . '</h2>'
            . '<p class="mt-2 mb-4 text-base/80">' . e($description) . '</p>'
            . '<a class="inline-flex items-center gap-2 rounded-lg border border-neutral bg-primary/5 hover:bg-primary/10 px-4 py-3 font-semibold" href="' . e($url) . '">'
            . e(self::t('Open Requests')) . '</a></section>')];
    }

    /* ------------------------------------------------------------------
     | The Requests tab: search, request, discover, my requests
     * ----------------------------------------------------------------- */

    /**
     * The customer's libraries to request in: one per active subscription with
     * requests. 'user' is their Seerr user or Silo account; null while it is
     * being set up (no media server user yet, or not in Seerr yet).
     *
     * @return array<int, array{service: Service, ext: static, kind: string, user: ?int, label: string}>
     */
    /**
     * The top bar's "Open Silo" (or "Open Jellyfin"): the first "Open" button
     * of the customer's active subscriptions, as their client area shows it.
     *
     * @return array{label: string, url: string}|null
     */
    public function navWatchLink($user, ?iterable $services = null): ?array
    {
        return $this->navWatchLinks($user, $services)[0] ?? null;
    }

    /**
     * Every "Open ..." button of the customer's active subscriptions (Open
     * Plex, Open Jellyfin, Open Emby, Open Silo), each once, for the top bar.
     * Kept for 10 minutes, as building them may ask Wizarr or Silo.
     *
     * @return array<int, array{label: string, url: string}>
     */
    public function navWatchLinks($user, ?iterable $services = null): array
    {
        if (!$user) {
            return [];
        }
        $find = function () use ($user, $services) {
            $services ??= Service::where('user_id', $user->id)->where('status', 'active')->with(['product.server', 'properties'])->orderBy('id')->get();
            $links = [];
            foreach ($services as $service) {
                if (($service->status ?? '') !== 'active' || $service->product?->server?->extension !== 'Wizarr') {
                    continue;
                }
                try {
                    $settings = ExtensionHelper::settingsToArray($service->product->settings);
                    $actions = $this->forServiceServer($service)->getActions($service, $settings, ExtensionHelper::getServiceProperties($service));
                } catch (Throwable $e) {
                    continue;
                }
                // The "Open ..." buttons; not "Create your user" or Seerr's "Request movies and shows".
                $open = strtok(self::t('Open the media library'), ' ');
                foreach ($actions as $action) {
                    $label = (string) ($action['label'] ?? '');
                    if (($action['type'] ?? '') === 'button' && !empty($action['url']) && str_starts_with($label, $open . ' ')) {
                        if ($label === self::t('Open the media library')) {
                            $label = ($name = $this->mediaServerName($service)) !== '' ? self::t('Open :server', ['server' => $name]) : self::t('Watch');
                        }
                        $url = (string) $action['url'];
                        if (!in_array($url, array_column($links, 'url'), true) && !in_array($label, array_column($links, 'label'), true)) {
                            $links[] = ['label' => $label, 'url' => $url];
                        }
                    }
                }
            }

            return $links;
        };
        if ($services !== null) {
            return $find();
        }
        // A customer whose user isn't created yet gets the link within a minute of creating it.
        $key = 'wizarr:nav-watch:' . $user->id;
        $links = Cache::get($key);
        if (!is_array($links) || isset($links['url'])) { // isset: one link, as kept before 1.29.1
            $links = $find();
            Cache::put($key, $links, $links ? 600 : 60);
        }

        return $links;
    }

    /** "Silo", the server's name in Wizarr ("Plex"), or the customer's user's type ("Jellyfin"); "" when unknown. */
    private function mediaServerName(Service $service): string
    {
        $ext = $this->forServiceServer($service);
        if ($ext->isSilo()) {
            return 'Silo';
        }
        $properties = ExtensionHelper::getServiceProperties($service);
        $grant = (string) ($ext->grantKeys($properties)[0] ?? '');
        $name = trim(preg_replace('/^server \d+$/', '', $ext->withGrant($grant, fn () => $ext->grantLabel($properties))));
        if ($name !== '') {
            return $name;
        }
        foreach ($this->streamAccounts($properties) as $account) {
            $type = explode('|', $account)[0];
            if ($type !== '') {
                return ucfirst($type);
            }
        }

        return '';
    }

    /**
     * "Create your user" links of the customer's active subscriptions whose
     * user isn't made yet, each once, for the top bar. Kept a minute, so it
     * turns into "Open" soon after.
     *
     * @return array<int, array{label: string, url: string, product?: string}>
     */
    public function navInviteLinks($user): array
    {
        if (!$user) {
            return [];
        }

        return Cache::remember('wizarr:nav-invite:' . $user->id, 60, function () use ($user) {
            $links = [];
            $create = self::t('Create your user');
            foreach (Service::where('user_id', $user->id)->where('status', 'active')->with(['product.server', 'product.settings', 'properties'])->orderBy('id')->get() as $service) {
                if ($service->product?->server?->extension !== 'Wizarr') {
                    continue;
                }
                try {
                    $actions = $this->forServiceServer($service)->getActions($service, ExtensionHelper::settingsToArray($service->product->settings), ExtensionHelper::getServiceProperties($service));
                } catch (Throwable $e) {
                    continue;
                }
                foreach ($actions as $action) {
                    $label = (string) ($action['label'] ?? '');
                    if (($action['type'] ?? '') === 'button' && !empty($action['url']) && str_starts_with($label, $create) && !in_array($action['url'], array_column($links, 'url'), true)) {
                        $links[] = ['label' => $label, 'url' => (string) $action['url'], 'product' => (string) ($service->product->name ?? '')];
                    }
                }
            }

            return $links;
        });
    }

    public function requestsSources($user, ?iterable $services = null): array
    {
        $sources = [];
        $seen = [];
        foreach ($this->librarySources($user, $services, true) as $source) {
            $properties = ExtensionHelper::getServiceProperties($source['service']);
            $ext = $source['ext'];
            $scope = $source['scope'] ?? '';
            $owner = $source['owner'] ?? $ext;
            $settings = ExtensionHelper::settingsToArray($source['service']->product->settings);
            $source['top_up'] = $scope === $owner->requestTopUpScope($settings);
            if ($source['kind'] === 'silo') {
                $users = $scope === '' ? $ext->allUsers($properties, resolve: false, primaryOnly: true)
                    : $source['owner']->additionalRequestUsers($properties, $scope, false);
                $silo = array_values(array_filter($users, fn ($u) => $u['type'] === 'silo'));
                $account = $silo[0]['id'] ?? null;
                $endpoint = $ext->connectionIdentity();
            } else {
                if ($scope !== '') {
                    $properties = $ext->requestAccountProperties($properties, $scope);
                }
                $account = ((int) ($properties[self::PROP_SEERR_USER] ?? 0)) ?: null;
                $instance = $scope === '' ? $ext->seerrInstanceOf($source['service']) : (string) ($properties[self::PROP_SEERR_INSTANCE] ?? '1');
                if ($scope !== '' && ((string) $ext->config('requests_seerr_instance') !== $instance
                    || !$owner->additionalRequestUsers($properties, $scope, false))) {
                    $account = null;
                }
                $source['instance'] = $instance;
                $endpoint = 'seerr|' . strtolower(rtrim(trim((string) $ext->config($ext->seerrPrefix($instance) . 'url')), '/'));
            }
            $identity = $endpoint . '|' . $account;
            if ($account !== null && isset($seen[$identity])) {
                continue;
            }
            if ($account !== null) {
                $seen[$identity] = true;
            }
            $sources[] = $source + ['user' => $account, 'key' => (string) $source['service']->id . ($scope === '' ? '' : '-' . $scope),
                'label' => (string) ($source['service']->product->server->name ?? ($source['kind'] === 'silo' ? 'Silo' : ($source['service']->product->name ?? 'Seerr')))];
        }

        return $sources;
    }

    /**
     * Only the quota of one requestsSources() source (used, limit, unlimited
     * per part), for Paywarr Stats' overview; null when the customer has no
     * user there yet. Throws when Silo or Seerr can't answer.
     */
    public function requestQuotaOf(array $source): ?array
    {
        if ($source['user'] === null) {
            return null;
        }
        if ($source['kind'] === 'silo') {
            return $source['ext']->client()->requestQuota((int) $source['user']);
        }

        return $this->requestSeerr($source)->requestQuota((int) $source['user']);
    }

    private function requestSeerr(array $source): SeerrClient
    {
        $ext = $source['ext'];

        return $ext->seerr($source['instance'] ?? $ext->seerrInstanceOf($source['service']));
    }

    /**
     * What the tab shows for one library: quota, search results or a show's
     * seasons, discovery rows, the customer's own requests. Each part that
     * can't be read is left empty, so the rest still shows.
     */
    public function requestsData(array $source, string $query = '', ?int $show = null, string $view = 'all'): array
    {
        $data = ['label' => $source['label'], 'service' => (int) $source['service']->id, 'library' => $source['key'] ?? (string) $source['service']->id,
            'kind' => $source['kind'], 'ready' => $source['user'] !== null,
            'quota' => null, 'results' => [], 'rows' => [], 'mine' => [], 'show' => null, 'seasons' => [], 'query' => $query, 'errors' => 0,
            'view' => $view === 'mine' ? 'mine' : 'browse', 'catalogUnavailable' => false,
            'more' => ($source['top_up'] ?? true) ? trim((string) $source['ext']->config('more_requests_url')) : '',
            // Silo only lets an account request for itself (an API key can't act as one), so on Silo the
            // Request button opens the title in Silo, where the customer is signed in.
            'silo_url' => $source['kind'] === 'silo' ? $source['ext']->webAddress((string) $source['ext']->config('public_url')) : ''];
        if ($source['user'] === null) {
            return $data;
        }
        $user = (int) $source['user'];
        $read = function (callable $fn, $empty) use (&$data) {
            try {
                return $fn();
            } catch (Throwable $e) {
                $data['errors']++;
                Log::warning('Paywarr: Requests tab: ' . $e->getMessage());

                return $empty;
            }
        };
        $loadCatalog = function (string $key, callable $fetch) use (&$data, $read): void {
            $items = $read($fetch, null);
            $data[$key] = $items ?? [];
            $data['catalogUnavailable'] = $items === null;
        };
        if ($source['kind'] === 'silo') {
            $client = $source['ext']->client();
            $data['quota'] = $read(fn () => $client->requestQuota($user), null);
            if (in_array($view, ['all', 'mine'], true)) {
                $data['mine'] = $read(fn () => $client->myRequests($user), null);
            }
            if (in_array($view, ['mine', 'quota'], true)) {
                return $data;
            }
            $show = null; // seasons are chosen in Silo
            if (mb_strlen(trim($query)) >= 2) {
                $loadCatalog('results', fn () => $client->requestSearch(trim(mb_substr($query, 0, 100))));
            } else {
                $loadCatalog('rows', fn () => $client->requestDiscover());
            }
        } else {
            $seerr = $this->requestSeerr($source);
            $data['quota'] = $read(fn () => $seerr->requestQuota($user), null);
            if (in_array($view, ['all', 'mine'], true)) {
                $data['mine'] = $read(fn () => $this->attachRequestRefunds($source, $seerr->myRequests($user)), null);
            }
            if (in_array($view, ['mine', 'quota'], true)) {
                return $data;
            }
            if ($show !== null) {
                $data['show'] = $read(fn () => $seerr->requestSeasons($user, $show), null);
            } elseif (mb_strlen(trim($query)) >= 2) {
                $loadCatalog('results', fn () => $seerr->requestSearch($user, trim(mb_substr($query, 0, 100))));
            } else {
                $loadCatalog('rows', fn () => $seerr->requestDiscover($user));
            }
        }
        if ($show !== null) {
            $data['show'] = ['tmdb' => $show] + ($data['show'] ?? ['title' => '', 'year' => null, 'poster' => null, 'seasons' => []]);
            $data['seasons'] = $data['show']['seasons'];
        }

        return $data;
    }

    /**
     * Places a request for the customer in the library of $serviceId (one of
     * theirs): a movie, or a show's seasons ("all" or numbers). Seerr's and
     * Silo's own rules decide (limit, permission, approval); a refusal comes
     * back in the customer's words.
     */
    public function placeRequest(array $sources, int|string $serviceId, string $type, int $tmdb, array|string $seasons = 'all'): void
    {
        $source = null;
        foreach ($sources as $candidate) {
            if (($candidate['key'] ?? (string) $candidate['service']->id) === (string) $serviceId) {
                $source = $candidate;
            }
        }
        if ($source === null || $source['user'] === null || !in_array($type, ['movie', 'tv'], true) || $tmdb <= 0) {
            throw new DisplayException(self::t('That can\'t be requested right now.'));
        }
        if (is_array($seasons)) {
            $seasons = array_values(array_unique(array_filter(array_map('intval', $seasons), fn ($n) => $n > 0 && $n < 1000)));
            if (!$seasons) {
                throw new DisplayException(self::t('Choose at least one season.'));
            }
        }
        if ($source['kind'] === 'silo') {
            // Requested in Silo itself (see requestsData()).
            throw new DisplayException(self::t('That can\'t be requested right now.'));
        }
        try {
            $receipt = $this->requestSeerr($source)->createRequest((int) $source['user'], $type, $tmdb, $seasons);
        } catch (SeerrException|WizarrException $e) {
            $status = $e instanceof SeerrException ? $e->status : $e->status;
            Log::info('Paywarr: request by service ' . $serviceId . ' refused: ' . $e->getMessage());
            throw new DisplayException(match (true) {
                $status === 409 => self::t('That has already been requested.'),
                $status === 403 || $status === 429 => self::t('You can\'t request more right now: your limit is used, or requests are off for your account.'),
                default => self::t('The request couldn\'t be sent right now. Please try again shortly.'),
            });
        }
        try {
            $this->recordRequestRefund($source, $receipt, $type, $tmdb);
        } catch (Throwable $e) {
            // Seerr already accepted the request. Keep the successful response to the customer.
            Log::warning('Paywarr: could not record the refund deadline for service ' . $serviceId . ': ' . $e->getMessage());
        }
    }

    /** GET /paywarr/requests */
    public function requestsPage()
    {
        $sources = $this->requestsSources(Auth::user());
        $direct = $this->directRequestSources(Auth::user()) !== [];
        if ($sources === [] && $direct) {
            return redirect()->route('extensions.wizarr.requests.direct');
        }
        abort_unless($sources !== [], 404);
        // Requests set up for a customer who just got them (no Seerr account yet).
        $refreshed = [];
        foreach ($sources as $source) {
            $service = $source['service'];
            if ($source['user'] === null && !isset($refreshed[$service->id])) {
                ($source['owner'] ?? $source['ext'])->syncSeerrQuietly($service, 'active');
                $refreshed[$service->id] = true;
            }
        }
        if ($refreshed) {
            $sources = $this->requestsSources(Auth::user());
            abort_unless($sources !== [], 404);
        }
        $libraries = array_column($sources, null, 'key');
        $libraryInput = request()->query('library', 'all');
        $library = is_scalar($libraryInput) ? (string) $libraryInput : 'all';
        $show = request()->query('show');
        $view = request()->query('view') === 'mine' ? 'mine' : 'browse';
        $search = request()->query('q', '');
        $query = is_scalar($search) ? trim(mb_substr((string) $search, 0, 100)) : '';
        if ($library === 'all' && count($sources) > 1) {
            $data = $this->combinedRequestsData($sources, $query, $view);
        } else {
            $chosen = $libraries[$library] ?? $sources[0];
            $data = $this->requestsData($chosen, $query, is_scalar($show) && ctype_digit((string) $show) ? (int) $show : null, $view);
        }
        $data['libraries'] = array_map(fn ($s) => ['service' => $s['key'], 'label' => $s['label']], $sources);
        // Most wanted: titles requested and not on the server yet (Seerr only).
        $available = [];
        foreach ([...$data['results'], ...array_merge(...array_map(fn ($r) => $r['items'] ?? [], $data['rows'] ?: [[]]))] as $item) {
            if (($item['state'] ?? '') === 'available') {
                $available[] = self::wishKey((string) $item['type'], (int) $item['tmdb']);
            }
        }
        if ($available && $data['kind'] !== 'combined') {
            self::wishesAvailable($available);
        }
        $data['history_filter'] = request()->query('status');
        $data['me'] = (int) Auth::id();
        $data['direct_url'] = $direct ? route('extensions.wizarr.requests.direct') : null;
        $data['wishes'] = $view === 'mine' || $data['kind'] === 'silo' ? [] : self::wishes();
        $data['notice'] = session('wizarr_requests_notice');
        $data['error'] = session('wizarr_requests_error');

        return view('layouts.app', ['slot' => new HtmlString($this->requestsHtml($data, route('extensions.wizarr.requests'), csrf_token())), 'title' => self::t('Requests')]);
    }

    /** POST /paywarr/requests */
    public function requestsSubmit()
    {
        $sources = $this->requestsSources(Auth::user());
        abort_unless($sources !== [], 404);
        $value = request()->input('library');
        $library = is_scalar($value) ? (string) $value : '';
        abort_unless(in_array($library, array_column($sources, 'key'), true), 404);
        $type = (string) request()->input('type', '');
        $tmdb = (int) request()->input('tmdb', 0);
        $back = fn (array $params = []) => redirect()->route('extensions.wizarr.requests', $params + array_filter([
            'library' => $library, 'q' => (string) request()->input('q', ''),
        ]));
        $show = $type === 'tv' && $tmdb > 0 && request()->input('vote') !== '1' ? ['show' => $tmdb] : [];
        $key = 'wizarr-request:' . Auth::id();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, 10)) {
            return $back($show)->with('wizarr_requests_error', self::t('Too many requests at once. Please wait a minute.'));
        }
        \Illuminate\Support\Facades\RateLimiter::hit($key, 60);
        $seasons = request()->input('seasons');
        $vote = fn () => self::voteWish((int) Auth::id(), $type, $tmdb, (string) request()->input('title', ''),
            ctype_digit((string) request()->input('year')) ? (int) request()->input('year') : null, (string) request()->input('poster', ''));
        if (request()->input('vote') === '1') {
            $count = $vote();

            return $back()->with('wizarr_requests_notice', $count === 1 ? self::t('Noted: you want it.') : self::t('Noted: :count want it now.', ['count' => $count]));
        }
        try {
            $this->placeRequest($sources, $library, $type, $tmdb, $type === 'tv' ? (is_array($seasons) ? $seasons : []) : 'all');
        } catch (DisplayException $e) {
            if ($e->getMessage() === self::t('That has already been requested.')) {
                $vote();

                return $back()->with('wizarr_requests_notice', self::t('Someone has already requested it; we noted that you want it too.'));
            }

            return $back($show)->with('wizarr_requests_error', $e->getMessage());
        }
        $vote();

        try {
            Auth::user()?->properties()->updateOrCreate(['key' => 'paywarr_first_request'], ['name' => 'Made a request', 'value' => (string) time()]);
        } catch (Throwable $e) {
            // Only for "Getting started".
        }

        return redirect()->route('extensions.wizarr.requests', ['library' => $library, 'view' => 'mine'])
            ->with('wizarr_requests_notice', self::t('Request sent.'));
    }

    /** Combine titles by their TMDB ID and keep each backend's state and quota. */
    public function combinedRequestsData(array $sources, string $query, string $view): array
    {
        $data = ['kind' => 'combined', 'library' => 'all', 'service' => 0, 'ready' => true, 'view' => $view, 'query' => $query,
            'results' => [], 'rows' => [], 'mine' => [], 'show' => null, 'quota' => null, 'catalogUnavailable' => false, 'accounts' => [], 'more' => ''];
        foreach ($sources as $source) {
            $key = $source['key'];
            // Empty combined browse pages only need quotas; discovery stays on the individual library.
            $account = $this->requestsData($source, $query, view: $view === 'browse' && mb_strlen($query) < 2 ? 'quota' : $view);
            $data['accounts'][$key] = array_intersect_key($account, array_flip(['label', 'kind', 'ready', 'quota', 'silo_url', 'more', 'errors']));
            foreach ($account['results'] as $item) {
                $title = $item['type'] . ':' . $item['tmdb'];
                $data['results'][$title] ??= $item + ['destinations' => []];
                $data['results'][$title]['destinations'][$key] = $item['state'];
            }
            foreach ($account['mine'] ?? [] as $item) {
                $data['mine'][] = $item + ['library_label' => $source['label']];
            }
        }
        usort($data['mine'], fn ($a, $b) => (strtotime($b['date']) ?: 0) <=> (strtotime($a['date']) ?: 0));

        return $data;
    }

    /** Group only the history the customer already has access to. */
    private function requestHistory(array $records, mixed $selected): array
    {
        $groups = ['all' => $records, 'open' => [], 'available' => [], 'returned' => [], 'closed' => []];
        foreach ($records as $record) {
            $state = $record['status'] ?? $record['state'] ?? '';
            $group = match (true) {
                !empty($record['returned']) || $state === 'returned' => 'returned',
                in_array($state, ['available', 'imported'], true) => 'available',
                in_array($state, ['declined', 'failed', 'cancelled'], true) => 'closed',
                default => 'open',
            };
            $groups[$group][] = $record;
        }
        $selected = is_string($selected) && isset($groups[$selected]) ? $selected : 'all';
        $labels = [
            'all' => self::t('All requests'), 'open' => self::t('In progress'), 'available' => self::t('Ready or imported'),
            'returned' => self::t('Credits returned'), 'closed' => self::t('Closed'),
        ];
        $filters = [];
        foreach ($labels as $key => $label) {
            $filters[$key] = ['label' => $label, 'count' => count($groups[$key])];
        }

        return ['selected' => $selected, 'filters' => $filters, 'items' => $groups[$selected]];
    }

    /** The tab's page body. Styled with the theme's colour variables. */
    public function requestsHtml(array $data, string $base = '/paywarr/requests', string $csrf = ''): string
    {
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $url = fn (array $query = []) => $base . ($query ? '?' . http_build_query(array_filter($query, fn ($v) => $v !== null && $v !== '')) : '');
        $library = $data['library'] ?? $data['service'];
        $view = $data['view'] ?? 'browse';
        $combined = $data['kind'] === 'combined';
        $history = $this->requestHistory($data['mine'] ?? [], $data['history_filter'] ?? null);
        $cover = $data['results'][array_key_first($data['results'])]['poster'] ?? $data['rows'][0]['items'][0]['poster'] ?? null;
        $html = '<div id="paywarr-requests" class="container mt-14"><style>' . $this->requestsCss() . $this->requestWorkspaceCss() . '</style>'
            . '<header class="pr-head pr-hero">'
            . ($cover ? '<img class="pr-hero-art" alt="" referrerpolicy="no-referrer" src="' . $e($cover) . '">' : '')
            . '<div><h1>' . $e(self::t('Requests')) . '</h1><p class="pr-muted">' . $e(self::t('Find a movie or show and ask for it to be added.')) . '</p></div>'
            . $this->renderRequestQuota($data, $e) . '</header>';
        if (!empty($data['direct_url'])) {
            $html .= '<nav class="pr-tabs"><a href="' . $e($data['direct_url']) . '">' . $e(self::t('Direct Requests')) . '</a></nav>';
        }

        if (count($data['libraries'] ?? []) > 1) {
            $html .= '<nav class="pr-tabs" aria-label="' . $e(self::t('Libraries')) . '">';
            foreach ([['service' => 'all', 'label' => self::t('All libraries')], ...$data['libraries']] as $lib) {
                $html .= '<a href="' . $e($url(['library' => $lib['service'], 'view' => $view === 'mine' ? 'mine' : null,
                    'q' => $view === 'browse' ? $data['query'] : null, 'status' => $view === 'mine' ? $history['selected'] : null])) . '"' . ($lib['service'] === $library ? ' class="pr-active" aria-current="page"' : '') . '>' . $e($lib['label']) . '</a>';
            }
            $html .= '</nav>';
        }
        foreach (['notice' => 'pr-ok', 'error' => 'pr-error'] as $key => $class) {
            if (!empty($data[$key])) {
                $html .= '<p class="pr-flash ' . $class . '" role="' . ($key === 'error' ? 'alert' : 'status') . '">' . $e($data[$key]) . '</p>';
            }
        }
        if (!$data['ready']) {
            return $html . '<p class="pr-card">' . $e(self::t('Your requests are being set up. Once you have created your user, they are ready within a few minutes.')) . '</p></div>';
        }
        $html .= '<nav class="pr-views" aria-label="' . $e(self::t('Request views')) . '">';
        foreach (['browse' => self::t('Find titles'), 'mine' => self::t('My requests')] as $key => $label) {
            $html .= '<a href="' . $e($url(['library' => $library, 'view' => $key === 'mine' ? 'mine' : null])) . '"'
                . ($view === $key ? ' aria-current="page"' : '') . '>' . $e($label) . '</a>';
        }
        $html .= '</nav>';
        $accountCards = '';
        if ($combined) {
            $accountCards .= '<div class="pr-grid pr-account-grid">';
            foreach ($data['accounts'] as $key => $account) {
                $accountCards .= '<section class="pr-card"><h2><a href="' . $e($url(['library' => $key, 'view' => $view === 'mine' ? 'mine' : null, 'q' => $data['query']])) . '">' . $e($account['label']) . '</a></h2>';
                if (!$account['ready']) {
                    $accountCards .= '<p class="pr-muted">' . $e(self::t('Requests are being set up.')) . '</p>';
                } elseif ($account['errors']) {
                    $accountCards .= '<p class="pr-muted">' . $e(self::t('Some request details could not be loaded.')) . '</p>';
                }
                $accountCards .= $this->renderRequestQuota($account, $e) . '</section>';
            }
            $accountCards .= '</div>';
        }
        $badge = fn (string $state) => match ($state) {
            'available' => '<span class="pr-badge pr-b-ok">' . $e(self::t('Available')) . '</span>',
            'partial' => '<span class="pr-badge pr-b-ok">' . $e(self::t('Partly available')) . '</span>',
            'processing' => '<span class="pr-badge pr-b-info">' . $e(self::t('Processing')) . '</span>',
            'requested', 'pending' => '<span class="pr-badge pr-b-info">' . $e(self::t('Requested')) . '</span>',
            'approved' => '<span class="pr-badge pr-b-info">' . $e(self::t('Approved')) . '</span>',
            'declined' => '<span class="pr-badge pr-b-bad">' . $e(self::t('Declined')) . '</span>',
            'failed', 'cancelled' => '<span class="pr-badge pr-b-bad">' . $e(self::t('Not added')) . '</span>',
            default => '',
        };
        if ($view === 'mine') {
            $html .= $accountCards . '<h2 class="pr-h" id="mine">' . $e(self::t('My requests')) . '</h2>';
            if ($data['mine'] === null) {
                $html .= '<p class="pr-card">' . $e(self::t('Your request history could not be loaded. Try again shortly.')) . '</p>';
            } elseif (!$data['mine']) {
                $html .= '<div class="pr-card"><p>' . $e(self::t('You haven\'t requested anything yet.')) . '</p><a class="pr-button pr-empty-action" href="' . $e($url(['library' => $library])) . '">' . $e(self::t('Find titles')) . '</a></div>';
            } else {
                $html .= '<nav class="pr-tabs pr-filters" aria-label="' . $e(self::t('Filter request history')) . '">';
                foreach ($history['filters'] as $key => $filter) {
                    $html .= '<a href="' . $e($url(['library' => $library, 'view' => 'mine', 'status' => $key === 'all' ? null : $key])) . '"'
                        . ($history['selected'] === $key ? ' class="pr-active" aria-current="page"' : '') . '>'
                        . $e($filter['label']) . ' <span>' . $filter['count'] . '</span></a>';
                }
                $html .= '</nav><div class="pr-card pr-list">';
                if ($history['items'] === []) {
                    $html .= '<p class="pr-line pr-muted">' . $e(self::t('No requests match this status.')) . '</p>';
                }
                foreach ($history['items'] as $request) {
                    $when = ($ts = strtotime($request['date'])) ? date(self::t('M j, Y'), $ts) : '';
                    $what = $request['type'] === 'tv' ? match (count($request['seasons'])) {
                        0 => self::t('All seasons'),
                        1 => self::t('Season :n', ['n' => $request['seasons'][0]]),
                        default => self::t('Seasons :list', ['list' => implode(', ', $request['seasons'])]),
                    } : self::t('Movie');
                    $refund = '';
                    if (!empty($request['returned'])) {
                        $refund = self::t('Credits returned: :n', ['n' => $request['returned']]);
                    } elseif (($request['returned'] ?? null) === null && !empty($request['refund_due'])) {
                        $refund = self::t('Refund check: :date', ['date' => date(self::t('M j, Y'), $request['refund_due'])]);
                    }
                    $html .= '<div class="pr-line"><span class="pr-thumb"><span class="pr-letter">' . $e(mb_strtoupper(mb_substr($request['title'] ?: '?', 0, 1))) . '</span>'
                        . ($request['poster'] ? '<img loading="lazy" alt="" referrerpolicy="no-referrer" src="' . $e($request['poster']) . '" onerror="this.remove()">' : '') . '</span>'
                        . '<div class="pr-grow"><div class="pr-title">' . $e($request['title']) . ($request['year'] ? ' <span class="pr-muted">(' . $e($request['year']) . ')</span>' : '') . '</div>'
                        . '<div class="pr-muted pr-tiny">' . $e(implode(' · ', array_filter([$request['library_label'] ?? null, $what, $when, $refund]))) . '</div></div>' . $badge($request['status']) . '</div>';
                }
                $html .= '</div>';
            }

            return $html . '</div>';
        }

        $searchLabel = $e(self::t('Search for a movie or show'));
        $html .= '<form class="pr-search" role="search" method="GET" action="' . $e($base) . '"><input type="hidden" name="library" value="' . $e($library) . '">'
            . '<input type="search" name="q" value="' . $e($data['query']) . '" minlength="2" maxlength="100" aria-label="' . $searchLabel . '" placeholder="' . $searchLabel . '">'
            . '<button type="submit">' . $e(self::t('Search')) . '</button></form>'
            . ($data['kind'] === 'silo' ? '<p class="pr-muted pr-tiny">' . $e(self::t('"Request in Silo" opens the title in Silo, where you request it with your own account.')) . '</p>' : '')
            . ($combined && in_array('silo', array_column($data['accounts'], 'kind'), true)
                ? '<p class="pr-muted pr-tiny">' . $e(self::t('Silo requests are confirmed in Silo with your own account.')) . '</p>' : '');

        $html .= $accountCards;
        $hidden = '<input type="hidden" name="_token" value="' . $e($csrf) . '"><input type="hidden" name="library" value="' . $e($library) . '"><input type="hidden" name="q" value="' . $e($data['query']) . '">';
        $about = fn (array $item) => '<input type="hidden" name="title" value="' . $e($item['title']) . '"><input type="hidden" name="year" value="' . $e($item['year'] ?? '') . '">'
            . '<input type="hidden" name="poster" value="' . $e($item['poster'] ?? '') . '">';
        if ($combined) {
            if (mb_strlen($data['query']) < 2) {
                return $html . '<p class="pr-muted">' . $e(self::t('Search all libraries or select one to browse its catalogue.')) . '</p></div>';
            }
            $html .= '<h2 class="pr-h">' . $e(self::t('Results for ":q"', ['q' => $data['query']])) . '</h2>';
            if (!$data['results']) {
                return $html . '<p class="pr-muted">' . $e(self::t('Nothing found. Try another spelling, or the original title.')) . '</p></div>';
            }
            $html .= '<div class="pr-card pr-list">';
            foreach ($data['results'] as $item) {
                $html .= '<article class="pr-line">';
                if ($item['poster']) {
                    $html .= '<span class="pr-thumb"><img loading="lazy" alt="" referrerpolicy="no-referrer" src="' . $e($item['poster']) . '" onerror="this.remove()"></span>';
                }
                $html .= '<div class="pr-grow"><h3 class="pr-title">' . $e($item['title']) . '</h3>'
                    . '<p class="pr-muted pr-small">' . $e(implode(' · ', array_filter([$item['year'], self::t($item['type'] === 'tv' ? 'Show' : 'Movie')]))) . '</p>';
                foreach ($item['destinations'] as $key => $state) {
                    $account = $data['accounts'][$key];
                    $html .= '<div class="pr-row pr-destination"><span>' . $e($account['label']) . '</span>' . $badge($state);
                    if ($state === 'none' || ($item['type'] === 'tv' && $state === 'partial')) {
                        $label = self::t('Request on :server', ['server' => $account['label']]);
                        $remaining = $this->requestRemainingText($account['quota'], $item['type']);
                        if ($remaining !== '') {
                            $html .= '<span class="pr-muted pr-small">' . $e($remaining) . '</span>';
                        }
                        if ($account['kind'] === 'silo' && $account['silo_url'] !== '') {
                            $href = rtrim($account['silo_url'], '/') . '/title/' . ($item['type'] === 'tv' ? 'series' : 'movie') . '/' . (int) $item['tmdb'];
                            $html .= '<a class="pr-button pr-small-button" target="_blank" rel="noopener" href="' . $e($href) . '">' . $e($label) . '</a>';
                        } elseif ($account['kind'] === 'seerr' && $item['type'] === 'tv') {
                            $html .= '<a class="pr-button pr-small-button" href="' . $e($url(['library' => $key, 'show' => $item['tmdb'], 'q' => $data['query']])) . '">' . $e($label) . '</a>';
                        } elseif ($account['kind'] === 'seerr') {
                            $html .= '<form method="POST" action="' . $e($base) . '">' . $about($item)
                                . '<input type="hidden" name="_token" value="' . $e($csrf) . '"><input type="hidden" name="library" value="' . $e($key) . '"><input type="hidden" name="q" value="' . $e($data['query']) . '">'
                                . '<input type="hidden" name="type" value="movie"><input type="hidden" name="tmdb" value="' . $e($item['tmdb']) . '"><button class="pr-button pr-small-button" type="submit">' . $e($label) . '</button></form>';
                        }
                    }
                    $html .= '</div>';
                }
                $html .= '</div></article>';
            }

            return $html . '</div></div>';
        }
        $voteButton = function (array $item) use ($e, $hidden, $base, $data, $about): string {
            $wish = ($data['wishes'] ?? [])[self::wishKey((string) $item['type'], (int) $item['tmdb'])] ?? null;
            $votes = $wish ? count($wish['voters']) : 0;
            if ($wish && isset($wish['voters'][(string) ($data['me'] ?? 0)])) {
                return '<div class="pr-muted pr-tiny">✓ ' . $e($votes === 1 ? self::t('You want it') : self::t('You and :n more want it', ['n' => $votes - 1])) . '</div>';
            }

            return '<form method="POST" action="' . $e($base) . '">' . $hidden . $about($item) . '<input type="hidden" name="vote" value="1"><input type="hidden" name="type" value="' . $e($item['type']) . '">'
                . '<input type="hidden" name="tmdb" value="' . $e($item['tmdb']) . '"><button class="pr-button pr-small-button" type="submit">👍 ' . $e(self::t('I want it too')) . ($votes ? ' · ' . $votes : '') . '</button></form>';
        };
        $card = function (array $item) use ($e, $badge, $hidden, $base, $url, $library, $data, $about, $voteButton): string {
            $cover = '<span class="pr-cover"><span class="pr-letter">' . $e(mb_strtoupper(mb_substr($item['title'] ?: '?', 0, 1))) . '</span>'
                . ($item['poster'] ? '<img loading="lazy" alt="" referrerpolicy="no-referrer" src="' . $e($item['poster']) . '" onerror="this.remove()">' : '') . $badge($item['state']) . '</span>';
            $action = '';
            if ($data['kind'] === 'silo') {
                if ($data['silo_url'] !== '' && ($item['state'] === 'none' || ($item['type'] === 'tv' && $item['state'] === 'partial'))) {
                    $action = '<a class="pr-button pr-small-button" target="_blank" rel="noopener" href="' . $e(rtrim($data['silo_url'], '/') . '/title/' . ($item['type'] === 'tv' ? 'series' : 'movie') . '/' . (int) $item['tmdb']) . '">' . $e(self::t('Request in Silo')) . '</a>';
                }
            } elseif (in_array($item['state'], ['none'], true) || ($item['type'] === 'tv' && $item['state'] === 'partial')) {
                $action = $item['type'] === 'tv'
                    ? '<a class="pr-button pr-small-button" href="' . $e($url(['library' => $library, 'show' => $item['tmdb'], 'q' => $data['query']])) . '">' . $e(self::t('Choose seasons')) . '</a>'
                    : '<form method="POST" action="' . $e($base) . '">' . $hidden . $about($item) . '<input type="hidden" name="type" value="movie"><input type="hidden" name="tmdb" value="' . $e($item['tmdb']) . '">'
                        . '<button class="pr-button pr-small-button" type="submit">' . $e(self::t('Request')) . '</button></form>';
            } elseif (in_array($item['state'], ['requested', 'pending', 'approved', 'processing'], true)) {
                $action = $voteButton($item);
            }

            return '<div class="pr-tile">' . $cover . '<div class="pr-title pr-clip" title="' . $e($item['title']) . '">' . $e($item['title']) . '</div>'
                . '<div class="pr-muted pr-tiny">' . $e(implode(' · ', array_filter([$item['year'], $item['type'] === 'tv' ? self::t('Show') : self::t('Movie')]))) . '</div>' . $action . '</div>';
        };

        // A show's seasons
        if (!empty($data['catalogUnavailable'])) {
            $html .= '<p class="pr-card">' . $e(self::t('Requests can\'t be loaded right now. Please try again later.')) . '</p>';
        } elseif ($data['show'] !== null) {
            $show = $data['show'];
            $html .= '<section class="pr-card pr-seasons"><div class="pr-show"><span class="pr-thumb pr-thumb-big"><span class="pr-letter">' . $e(mb_strtoupper(mb_substr($show['title'] ?: '?', 0, 1))) . '</span>'
                . ($show['poster'] ? '<img alt="" referrerpolicy="no-referrer" src="' . $e($show['poster']) . '" onerror="this.remove()">' : '') . '</span>'
                . '<div><div class="pr-muted pr-tiny">' . $e(self::t('Show')) . '</div><div class="pr-title pr-big">' . $e($show['title']) . ($show['year'] ? ' <span class="pr-muted">(' . $e($show['year']) . ')</span>' : '') . '</div>'
                . '<h2>' . $e(self::t('Which seasons?')) . '</h2></div></div>';
            $back = '<a class="pr-muted" href="' . $e($url(['library' => $library, 'q' => $data['query']])) . '">' . $e(self::t('Back')) . '</a>';
            if (!$data['seasons']) {
                $html .= '<p class="pr-muted">' . $e(self::t('The seasons can\'t be loaded right now.')) . '</p>' . $back;
            } else {
                $html .= '<form method="POST" action="' . $e($base) . '">' . $hidden . $about($show) . '<input type="hidden" name="type" value="tv"><input type="hidden" name="tmdb" value="' . $e($show['tmdb']) . '"><div class="pr-season-list">';
                foreach ($data['seasons'] as $season) {
                    $free = $season['state'] === 'none' || $season['state'] === 'partial';
                    // TMDB's own name only when it is more than "Season 3" (in any language).
                    $special = $season['name'] !== '' && !preg_match('/^\D*\s' . (int) $season['number'] . '$/u', $season['name']) ? $season['name'] : '';
                    $html .= '<label class="pr-season' . ($free ? '' : ' pr-done') . '"><input type="checkbox" name="seasons[]" value="' . $e($season['number']) . '"' . ($free ? '' : ' disabled') . '>'
                        . '<span>' . $e(self::t('Season :n', ['n' => $season['number']])) . ($special !== '' ? ' <span class="pr-muted">– ' . $e($special) . '</span>' : '')
                        . '<span class="pr-muted pr-tiny"> · ' . $e(self::t(':n episodes', ['n' => $season['episodes']])) . '</span></span>' . $badge($season['state']) . '</label>';
                }
                $html .= '</div><div class="pr-row"><button class="pr-button" type="submit">' . $e(self::t('Request the chosen seasons')) . '</button>'
                    . $back . '</div></form>';
            }
            $html .= '</section>';
        } elseif ($data['query'] !== '') {
            $html .= '<h2 class="pr-h">' . $e(self::t('Results for ":q"', ['q' => $data['query']])) . '</h2>';
            $html .= '<p class="pr-search-clear"><a href="' . $e($url(['library' => $library])) . '">' . $e(self::t('Clear search')) . '</a></p>';
            $html .= $data['results'] ? '<div class="pr-grid">' . implode('', array_map($card, $data['results'])) . '</div>'
                : '<p class="pr-muted">' . $e(self::t('Nothing found. Try another spelling, or the original title.')) . '</p>';
        } else {
            $names = ['trending' => self::t('Trending'), 'trending_movies' => self::t('Trending movies'), 'trending_series' => self::t('Trending shows'),
                'popular_movies' => self::t('Popular movies'), 'popular_series' => self::t('Popular shows'), 'upcoming_movies' => self::t('Coming soon')];
            if (!$data['rows']) {
                $html .= '<p class="pr-card">' . $e(self::t('No titles to browse right now. Try searching for a title.')) . '</p>';
            }
            foreach ($data['rows'] as $row) {
                $html .= '<h2 class="pr-h">' . $e($names[$row['key']] ?? $row['key']) . '</h2><div class="pr-row-scroll">' . implode('', array_map($card, $row['items'])) . '</div>';
            }
        }

        // Most wanted: what others asked for, to vote on.
        $wanted = $data['show'] === null && $data['query'] === '' ? self::mostWanted(12, $data['wishes'] ?? []) : [];
        if ($wanted) {
            $html .= '<h2 class="pr-h">' . $e(self::t('Most wanted')) . '</h2><p class="pr-muted pr-tiny">' . $e(self::t('Requested by customers and on the way. The more who want it, the sooner we look at it.')) . '</p><div class="pr-row-scroll">';
            foreach ($wanted as $wish) {
                $item = ['type' => $wish['type'], 'tmdb' => $wish['tmdb'], 'title' => $wish['title'] ?: '?', 'year' => $wish['year'], 'poster' => $wish['poster'], 'state' => 'requested'];
                $html .= $card($item);
            }
            $html .= '</div>';
        }

        return $html . '</div>';
    }

    private function renderRequestQuota(array $account, callable $e): string
    {
        $quota = $account['quota'];
        $html = '';
        if ($quota !== null) {
            $html .= '<div class="pr-quota">';
            if (!empty($quota['unlimited'])) {
                $html .= '<span class="pr-pill">' . $e(self::t('Unlimited requests')) . '</span>';
            } else {
                $out = false;
                foreach ($quota['parts'] as $part) {
                    $label = ['movies' => self::t('Movies'), 'tv' => self::t('TV seasons'), 'requests' => self::t('Requests')][$part['label']] ?? $part['label'];
                    $html .= '<div class="pr-meter"><div class="pr-small"><b>' . $e($part['remaining']) . '</b> ' . $e(self::t('of :limit :what left', ['limit' => $part['limit'], 'what' => mb_strtolower($label)]))
                        . ($part['days'] ? ' · ' . $e(self::t(':days days', ['days' => $part['days']])) : '') . '</div>'
                        . '<span class="pr-bar"><span style="width:' . ($part['limit'] > 0 ? (int) round(100 * min(1, $part['used'] / $part['limit'])) : 0) . '%"></span></span></div>';
                    $out = $out || $part['remaining'] === 0;
                }
                if ($out && $account['more'] !== '') {
                    $html .= '<a class="pr-button" href="' . $e($account['more']) . '">' . $e(self::t('Buy more requests')) . '</a>';
                }
            }
            $html .= '</div>';
        }

        return $html;
    }

    private function requestRemainingText(?array $quota, string $type): string
    {
        if (!empty($quota['unlimited'])) {
            return self::t('Unlimited requests');
        }
        foreach ($quota['parts'] ?? [] as $part) {
            if ($part['label'] === 'requests' || $part['label'] === ($type === 'tv' ? 'tv' : 'movies')) {
                return self::t(':n remaining', ['n' => $part['remaining']]);
            }
        }

        return '';
    }

    /** The Requests tab's look, also used by "Report a problem" (under another ID). */
    public function requestsCss(string $c = '#paywarr-requests'): string
    {

        return "$c{max-width:72rem;margin:0 auto;padding:0 1rem 3rem;color:hsl(var(--color-base))}$c *{box-sizing:border-box}$c svg,$c img{display:block}"
            . "$c h1{font-size:1.9rem;font-weight:800;margin:0}$c h2{font-size:1.05rem;font-weight:700;margin:0 0 .8rem}$c .pr-h{margin:2rem 0 .9rem;font-size:1.15rem}"
            . "$c .pr-muted{color:hsl(var(--color-muted, var(--color-base)))}$c .pr-small{font-size:.9rem}$c .pr-tiny{font-size:.75rem}"
            . "$c .pr-head{display:flex;flex-wrap:wrap;gap:1rem 2rem;align-items:flex-end;justify-content:space-between;margin-bottom:1.25rem}"
            . "$c .pr-quota{display:flex;flex-wrap:wrap;gap:1rem;align-items:center}$c .pr-meter{min-width:13rem}$c .pr-meter .pr-bar{margin-top:.35rem}"
            . "$c .pr-bar{display:block;height:.45rem;border-radius:9999px;background:hsl(var(--color-neutral) / .6);overflow:hidden}$c .pr-bar span{display:block;height:100%;background:hsl(var(--color-primary))}"
            . "$c .pr-pill{padding:.35rem .8rem;border-radius:9999px;border:1px solid hsl(var(--color-neutral));font-size:.85rem}"
            . "$c .pr-card{background:hsl(var(--color-background-secondary));border:1px solid hsl(var(--color-neutral));border-radius:1rem;padding:1.1rem 1.3rem}"
            . "$c .pr-tabs{display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1rem}$c .pr-tabs a{padding:.4rem .9rem;border-radius:9999px;border:1px solid hsl(var(--color-neutral));font-size:.9rem}"
            . "$c .pr-tabs a.pr-active{background:hsl(var(--color-primary));border-color:hsl(var(--color-primary));color:hsl(var(--color-background))}"
            . "$c .pr-views{display:flex;flex-wrap:wrap;gap:.5rem;margin:0 0 1.25rem;border-bottom:1px solid hsl(var(--color-neutral))}$c .pr-views a{padding:.65rem .9rem;border-bottom:2px solid transparent;font-weight:600}$c .pr-views a[aria-current=page]{border-color:hsl(var(--color-primary));color:hsl(var(--color-primary))}"
            . "$c .pr-search-clear{margin:-.6rem 0 .45rem;font-size:.85rem}$c .pr-search-clear a{display:inline-flex;min-height:2.75rem;align-items:center;text-decoration:underline}"
            . "$c .pr-flash{border-radius:.75rem;padding:.75rem 1rem;margin:0 0 1rem;border:1px solid}$c .pr-ok{border-color:hsl(142 60% 45%)}$c .pr-error{border-color:hsl(0 70% 55%)}"
            . "$c .pr-search{display:flex;gap:.6rem;margin:0 0 .5rem}$c .pr-search input{flex:1;min-width:0;padding:.7rem 1rem;border-radius:.75rem;border:1px solid hsl(var(--color-neutral));background:hsl(var(--color-background-secondary));color:inherit}"
            . "$c .pr-search button,$c .pr-button{display:inline-block;padding:.65rem 1.1rem;border-radius:.75rem;border:0;background:hsl(var(--color-primary));color:hsl(var(--color-background));font-weight:700;cursor:pointer;text-align:center}"
            . "$c .pr-small-button{width:100%;margin-top:.45rem;padding:.45rem .6rem;font-size:.85rem}"
            . "$c .pr-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(9rem,1fr));gap:1.1rem}"
            . "$c .pr-grid.pr-account-grid{grid-template-columns:repeat(auto-fit,minmax(min(100%,17rem),1fr));margin:1rem 0}$c .pr-row.pr-destination{flex-wrap:wrap;gap:.5rem;margin-top:.55rem}"
            . "$c .pr-row-scroll{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(8.5rem,9.5rem);gap:1rem;overflow-x:auto;padding-bottom:.6rem;scroll-snap-type:x mandatory}"
            . "$c .pr-tile{min-width:0;scroll-snap-align:start}$c .pr-title{font-weight:600}$c .pr-clip{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}"
            . "$c .pr-cover,$c .pr-thumb{position:relative;display:block;overflow:hidden;border-radius:.6rem;background:linear-gradient(160deg,hsl(var(--color-primary) / .35),hsl(var(--color-neutral)))}"
            . "$c .pr-cover{aspect-ratio:2/3;margin-bottom:.5rem;box-shadow:0 8px 22px rgb(0 0 0 / .25)}$c .pr-thumb{flex:none;width:3rem;aspect-ratio:2/3}"
            . "$c .pr-cover img,$c .pr-thumb img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}"
            . "$c .pr-letter{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:1.5rem;font-weight:800;opacity:.6}"
            . "$c .pr-cover .pr-badge{position:absolute;top:.4rem;left:.4rem}"
            . "$c .pr-badge{display:inline-block;padding:.1rem .5rem;border-radius:9999px;font-size:.7rem;font-weight:700;background:hsl(var(--color-background) / .85);border:1px solid currentColor;white-space:nowrap}"
            . "$c .pr-b-ok{color:hsl(142 60% 50%)}$c .pr-b-info{color:hsl(var(--color-primary))}$c .pr-b-bad{color:hsl(0 70% 60%)}"
            . "$c .pr-list{padding:.3rem 1.2rem}$c .pr-line{display:flex;gap:.9rem;align-items:center;padding:.7rem 0;border-bottom:1px solid hsl(var(--color-neutral))}$c .pr-line:last-child{border-bottom:0}$c .pr-grow{flex:1;min-width:0}"
            . "$c .pr-season-list{display:grid;gap:.5rem;margin-bottom:1rem}$c .pr-season{display:flex;gap:.7rem;align-items:center;padding:.6rem .8rem;border:1px solid hsl(var(--color-neutral));border-radius:.6rem}$c .pr-season span:first-of-type{flex:1}$c .pr-done{opacity:.6}"
            . "$c .pr-row{display:flex;gap:1rem;align-items:center}$c .pr-show{display:flex;gap:1rem;align-items:center;margin-bottom:1rem}$c .pr-show h2{margin:.5rem 0 0}$c .pr-thumb-big{width:4.5rem}$c .pr-big{font-size:1.3rem}"
            . '@media (max-width:640px){' . "$c .pr-grid{grid-template-columns:repeat(auto-fill,minmax(7rem,1fr));gap:.8rem}$c .pr-meter{min-width:0;flex:1}" . '}';
    }

    public function requestWorkspaceCss(): string
    {
        return file_get_contents(__DIR__ . '/../resources/views/client/requests.css');
    }

    /* ------------------------------------------------------------------
     | Extra requests: a top-up product adds to a request package
     * ----------------------------------------------------------------- */

    public function isTopUp(array $productSettings): bool
    {
        return (int) ($productSettings['extra_requests'] ?? 0) > 0;
    }

    /**
     * The subscription a top-up adds to: the same customer's active
     * subscription with a request package that has a limit. Null when there
     * is none (a package "unlimited", or Seerr's/Silo's default, can't grow).
     */
    public function topUpTarget(Service $topUp, ?iterable $services = null): ?Service
    {
        $services ??= Service::where('user_id', $topUp->user_id)->where('status', 'active')->with(['product.server', 'properties'])->get();

        return $this->requestPackageTarget($services, (int) $topUp->id);
    }

    /**
     * Free extra requests, e.g. a gift from Paywarr Seasons' Christmas
     * calendar: added to the user's request package for $days, like a
     * top-up, and sent to Seerr or Silo. Null when the user has no active
     * package with a limit to add them to.
     */
    public function giftExtraRequests(int $userId, int $n, int $days, ?iterable $services = null, ?int $now = null): ?Service
    {
        $now ??= time();
        $services ??= Service::where('user_id', $userId)->where('status', 'active')->with(['product.server', 'properties'])->get();
        $target = $n > 0 ? $this->requestPackageTarget($services) : null;
        if ($target === null) {
            return null;
        }
        $ext = $this->forServiceServer($target);
        $list = array_values(array_filter($ext->extraRequestList(ExtensionHelper::getServiceProperties($target)), fn ($e) => (int) $e['until'] > $now));
        $list[] = ['n' => $n, 'until' => $now + max(1, $days) * 86400, 'from' => 0];
        $this->setProperty($target, self::PROP_EXTRA_REQUESTS, 'Extra requests', json_encode($list));
        // Inside a transaction (the Christmas calendar opens a door in one), Seerr hears of it once it is saved.
        $sync = fn () => $ext->syncSeerrQuietly($target, 'active');
        method_exists($target, 'getConnection') ? $target->getConnection()->afterCommit($sync) : $sync();

        return $target;
    }

    /** The first active subscription whose request package has a limit (more can be added to it). */
    private function requestPackageTarget(iterable $services, int $exceptId = 0): ?Service
    {
        foreach ($services as $service) {
            if ((int) $service->id === $exceptId || ($service->status ?? '') !== 'active' || $service->product?->server?->extension !== 'Wizarr') {
                continue;
            }
            $ext = $this->forServiceServer($service);
            $productSettings = ExtensionHelper::settingsToArray($service->product->settings);
            if ($ext->isTopUp($productSettings) || $ext->requestTopUpScope($productSettings) === null) {
                continue;
            }
            $properties = ExtensionHelper::getServiceProperties($service);
            $plan = $ext->usesDirectRequests($productSettings)
                ? $ext->directRequestPlan($productSettings, $properties)
                : $ext->seerrPlan($productSettings, $properties);
            if ($plan !== null && (int) $plan['limit'] > 0) {
                return $service;
            }
        }

        return null;
    }

    /**
     * Adds a paid top-up to the customer's package, valid for the package's
     * period from now (once: run again, it changes nothing), and sends the new
     * limit to Seerr or Silo. Returns how many requests it added.
     */
    public function applyTopUp(Service $topUp, array $settings, ?iterable $services = null, ?int $now = null): int
    {
        $now ??= time();
        $mine = ExtensionHelper::getServiceProperties($topUp);
        $n = (int) $settings['extra_requests'] * max(1, (int) ($topUp->quantity ?? 1));
        $target = null;
        if (!empty($mine[self::PROP_TOPUP_TARGET])) {
            foreach ($services ?? Service::where('id', (int) $mine[self::PROP_TOPUP_TARGET])->with(['product.server', 'properties'])->get() as $candidate) {
                if ((int) $candidate->id === (int) $mine[self::PROP_TOPUP_TARGET]) {
                    $target = $candidate;
                }
            }
        }
        $target ??= $this->topUpTarget($topUp, $services);
        if ($target === null) {
            throw new DisplayException(self::t('Extra requests add to a subscription with a request package. You need one first.'));
        }
        $ext = $this->forServiceServer($target);
        $properties = ExtensionHelper::getServiceProperties($target);
        $settingsForTarget = ExtensionHelper::settingsToArray($target->product->settings);
        $plan = $ext->usesDirectRequests($settingsForTarget)
            ? $ext->directRequestPlan($settingsForTarget, $properties)
            : $ext->seerrPlan($settingsForTarget, $properties);
        $until = (int) (strtotime((string) ($mine[self::PROP_TOPUP_UNTIL] ?? '')) ?: $now + 86400 * (int) ($plan['days'] ?? 30));

        $list = array_values(array_filter($ext->extraRequestList($properties), fn ($e) => (int) $e['from'] !== (int) $topUp->id && (int) $e['until'] > $now));
        if ($until > $now) {
            $list[] = ['n' => $n, 'until' => $until, 'from' => (int) $topUp->id];
        }
        $this->setProperty($target, self::PROP_EXTRA_REQUESTS, 'Extra requests', $list ? json_encode($list) : null);
        $this->setProperty($topUp, self::PROP_TOPUP_TARGET, 'Adds requests to', (string) $target->id);
        $this->setProperty($topUp, self::PROP_TOPUP_UNTIL, 'Extra requests until', date(DATE_ATOM, $until));
        $ext->syncSeerrQuietly($target, 'active');

        return $n;
    }

    /** A refunded or ended top-up: its requests come off the package again. */
    private function withdrawTopUp(Service $topUp): void
    {
        $targetId = (int) (ExtensionHelper::getServiceProperties($topUp)[self::PROP_TOPUP_TARGET] ?? 0);
        if ($targetId === 0) {
            return;
        }
        foreach (Service::where('id', $targetId)->with(['product.server', 'properties'])->get() as $target) {
            $ext = $this->forServiceServer($target);
            $list = array_values(array_filter($ext->extraRequestList(ExtensionHelper::getServiceProperties($target)), fn ($e) => (int) $e['from'] !== (int) $topUp->id));
            $this->setProperty($target, self::PROP_EXTRA_REQUESTS, 'Extra requests', $list ? json_encode($list) : null);
            $ext->syncSeerrQuietly($target, ($target->status ?? '') === 'active' ? 'active' : 'suspended');
        }
    }

    /** The client area of a top-up: how many, for which subscription, until when. */
    private function topUpActions(array $properties): array
    {
        $until = strtotime((string) ($properties[self::PROP_TOPUP_UNTIL] ?? '')) ?: null;
        if ($until === null) {
            return [['type' => 'text', 'label' => self::t('Extra requests'), 'text' => self::t('Being added to your request package.')]];
        }

        return [['type' => 'text', 'label' => self::t('Extra requests'), 'text' => $until > time()
            ? self::t('Added to subscription #:id, until :date', ['id' => $properties[self::PROP_TOPUP_TARGET] ?? '?', 'date' => date(self::t('M j, Y'), $until)])
            : self::t('Expired :date', ['date' => date(self::t('M j, Y'), $until)])]];
    }
}
