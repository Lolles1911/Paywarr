<?php

namespace Paymenter\Extensions\Others\PaywarrStats;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use App\Models\Service;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Each customer's own watch statistics on a "My stats" page in the client
 * area: from Tracearr for Plex, Jellyfin and Emby, from Silo itself for
 * Silo. The customer's media server users come from Paywarr (the Wizarr
 * server extension); only those are asked about, so a customer never sees
 * anyone else's numbers.
 */
#[ExtensionMeta(
    name: 'Paywarr Stats',
    description: 'Shows each customer their own watch statistics from Tracearr or Silo, on a page in the client area.',
    version: '1.28.0',
    author: 'Paywarr',
    url: 'https://github.com/Lolles1911/Paywarr',
)]
class PaywarrStats extends Extension
{
    use Concerns\People;
    use Concerns\Wrapped;
    use Concerns\AccountCheck;
    use Concerns\History;
    use Concerns\Playback;

    /** Numbers are kept this long per customer, so page views do not hit Tracearr. */
    private const CACHE_SECONDS = 600;

    /** The administrators' overview is kept this long. */
    private const ADMIN_CACHE_SECONDS = 60;

    /** "Nothing watched yet" and "no access yet" are kept this long, and numbers with a source missing. */
    private const EMPTY_CACHE_SECONDS = 60;

    /** Days of daily totals the streaks look at, where the source has them. */
    private const STREAK_DAYS = 365;

    /** Each source's last answer per customer is kept this long, to show while that source is down. */
    private const LAST_KEPT_SECONDS = 30 * 86400;

    private ?PlaySource $client = null;

    private ?SiloClient $silo = null;

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'tracearr_url',
                'label' => 'Tracearr URL (internal)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'http://192.168.1.10:3000',
                'description' => 'For Plex, Jellyfin and Emby. How Paymenter reaches Tracearr. Never shown to customers. Leave empty to use Paywarr\'s (Tracearr, or Tautulli when Paywarr -> Settings -> Connections -> Watch data says so), or if you only use Silo.',
            ],
            [
                'name' => 'tracearr_api_key',
                'label' => 'Tracearr API key',
                'type' => 'password',
                'required' => false,
                'encrypted' => true,
                'description' => 'Tracearr -> Settings -> Data & API -> API -> Generate key (starts with "trr_pub_"). Needs the Paywarr (Wizarr) server extension for the customers\' media server users.',
            ],
            [
                'name' => 'silo_url',
                'label' => 'Silo URL (internal)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'http://192.168.1.10:8090',
                'description' => 'For customers on Silo (a Silo server in Paywarr). Silo records plays itself, so no Tracearr is needed for them. Leave empty to use Paywarr\'s Silo server, or without Silo.',
            ],
            [
                'name' => 'silo_api_key',
                'label' => 'Silo API key',
                'type' => 'password',
                'required' => false,
                'encrypted' => true,
                'description' => 'Silo -> Admin -> API Keys (starts with "sa_"). Full access gives posters and genres; a key with only admin:monitor:read gives the rest. Leave empty to use the key of Paywarr\'s Silo server.',
            ],
            [
                'name' => 'remind_inactive_days',
                'label' => 'Remind customers who watched nothing for (days)',
                'type' => 'number',
                'required' => false,
                'validation' => 'nullable|integer|min:3|max:90',
                'description' => 'E.g. 14. A paying customer who hasn\'t watched anything for that long gets a friendly mail, and a private Discord message if they connected Discord (sent through Paywarr 1.25 or newer). At most once a month per customer; checked daily. Empty: off.',
            ],
            [
                'name' => 'wrapped',
                'label' => 'Year in review',
                'type' => 'checkbox',
                'default' => true,
                'description' => 'December 1 to January 31: "Your year" on top of My stats. In the first week of December: a mail (and Discord message) to every active customer with their year, and one post with the server\'s year in Paywarr\'s announcements channel.',
            ],
        ];
    }

    /** Tracearr's address and key: these settings, or else Paywarr's (on a Wizarr server). */
    public function config($key)
    {
        $value = parent::config($key);
        if (in_array($key, ['tracearr_url', 'tracearr_api_key'], true) && trim((string) $value) === '') {
            return self::paywarrTracearr()[$key] ?? $value;
        }
        // Silo: its own address and key, else Paywarr's Silo server (both from the same place).
        if (in_array($key, ['silo_url', 'silo_api_key'], true) && trim((string) parent::config('silo_url')) === '' && trim((string) parent::config('silo_api_key')) === '') {
            return self::paywarrSilo()[$key] ?? $value;
        }

        return $value;
    }

    private static ?array $paywarrTracearr = null;

    /**
     * Paywarr's watch data: Tracearr's address and key, or (Paywarr 2.19+,
     * "Watch data from" Tautulli) Tautulli's. From Paywarr -> Settings
     * (1.37+), else the first Wizarr server with Tracearr (1.26+).
     */
    private static function paywarrTracearr(): array
    {
        if (self::$paywarrTracearr !== null) {
            return self::$paywarrTracearr;
        }
        try {
            // Paywarr 1.37+: Tracearr is under Paywarr -> Settings.
            $paywarr = 'Paymenter\\Extensions\\Servers\\Wizarr\\Wizarr';
            if (class_exists($paywarr) && method_exists($paywarr, 'globalSettings') && ($global = $paywarr::globalSettings()) !== null) {
                $found = trim((string) ($global['tracearr_url'] ?? '')) !== '' && trim((string) ($global['tracearr_api_key'] ?? '')) !== ''
                    ? ['tracearr_url' => (string) $global['tracearr_url'], 'tracearr_api_key' => (string) $global['tracearr_api_key']] : [];
                // Paywarr 2.19+: "Watch data from" Tautulli (Plex only).
                if (($global['play_source'] ?? '') === 'tautulli') {
                    $found = ['play_source' => 'tautulli', 'tautulli_url' => (string) ($global['tautulli_url'] ?? ''), 'tautulli_api_key' => (string) ($global['tautulli_api_key'] ?? '')];
                }

                return self::$paywarrTracearr = $found;
            }
            foreach (\App\Models\Server::where('extension', 'Wizarr')->with('settings')->get() as $server) {
                $settings = \App\Helpers\ExtensionHelper::settingsToArray($server->settings);
                if (trim((string) ($settings['tracearr_url'] ?? '')) !== '' && trim((string) ($settings['tracearr_api_key'] ?? '')) !== '') {
                    return self::$paywarrTracearr = ['tracearr_url' => (string) $settings['tracearr_url'], 'tracearr_api_key' => (string) $settings['tracearr_api_key']];
                }
            }
        } catch (Throwable $e) {
            // Paywarr's settings can't be read: none then.
        }

        return self::$paywarrTracearr = [];
    }

    private static ?array $paywarrSilo = null;

    /** Paywarr's first Silo server: its internal address and API key, read in Paymenter only. */
    private static function paywarrSilo(): array
    {
        if (self::$paywarrSilo !== null) {
            return self::$paywarrSilo;
        }
        $servers = [];
        try {
            foreach (\App\Models\Server::where('extension', 'Wizarr')->with('settings')->orderBy('id')->get() as $server) {
                $servers[] = \App\Helpers\ExtensionHelper::settingsToArray($server->settings);
            }
        } catch (Throwable $e) {
            // Paywarr's servers can't be read: none then.
        }

        return self::$paywarrSilo = self::siloFrom($servers);
    }

    /** The first Silo server with an address and key, from Paywarr servers' settings. */
    public static function siloFrom(iterable $servers): array
    {
        foreach ($servers as $settings) {
            $silo = ($settings['connection_type'] ?? '') === 'silo' || (empty($settings['connection_type']) && ($settings['backend'] ?? '') === 'silo');
            $url = trim((string) ($settings['host'] ?? ''));
            $key = trim((string) ($settings['api_key'] ?? ''));
            if ($silo && $url !== '' && $key !== '') {
                return ['silo_url' => $url, 'silo_api_key' => $key];
            }
        }

        return [];
    }

    public function boot()
    {
        // Daily: customers who watch nothing are reminded (when switched on).
        $register = function (Schedule $schedule) {
            $schedule->call(function () {
                $this->remindInactive();
                $this->sendWrapped();
            })->dailyAt('11:17')->name('paywarr-stats-remind-inactive')->withoutOverlapping();
        };
        if (function_exists('app') && method_exists(app(), 'afterResolving')) {
            app()->afterResolving(Schedule::class, $register);
            if (app()->resolved(Schedule::class)) {
                $register(app()->make(Schedule::class));
            }
        }

        require __DIR__ . '/routes.php';

        Event::listen('navigation.dashboard', fn () => [
            'name' => self::t('My stats'),
            'route' => 'extensions.paywarr-stats',
            'icon' => 'ri-bar-chart-2',
            'priority' => 25,
            'condition' => Auth::check() && $this->hasSubscription(Auth::user()),
        ]);
        // "My stats" in the top bar too.
        Event::listen('navigation', fn () => [
            'name' => str_replace(' ', "\u{00A0}", self::t('My stats')), // one line in the top bar
            'url' => route('extensions.paywarr-stats'),
            'icon' => 'ri-bar-chart-2',
            'priority' => 11,
            'condition' => Auth::check() && $this->hasSubscription(Auth::user()),
        ]);
        // Admin → Roles: its own permission, so seeing customers' subscriptions doesn't mean seeing what they watch.
        Event::listen('permissions', fn () => [self::PERMISSION => 'View viewing data (Paywarr Stats)']);
        // A card on Paywarr's dashboard: the customer's month in numbers (Wrapped in December and January).
        Event::listen('paywarr.dashboard.cards', fn () => $this->dashboardCard());
        Event::listen('navigation.dashboard', fn () => [
            'name' => self::t('Stats overview'),
            'route' => 'extensions.paywarr-stats.admin',
            'icon' => 'ri-dashboard-3',
            'priority' => 26,
            'condition' => self::isAdmin(Auth::user()),
        ]);
    }

    /** Paywarr's dashboard: the last 30 days, the streak, the latest show and Wrapped. Nothing without plays. */
    public function dashboardCard(): array
    {
        $user = Auth::user();
        if (!$user || !$this->hasSubscription($user)) {
            return [];
        }
        try {
            $stats = $this->statsForUser($user);
        } catch (Throwable $e) {
            return [];
        }

        return ($html = $this->dashboardCardHtml($stats, route('extensions.paywarr-stats'), self::wrappedYear() !== null && !in_array((string) ($this->config('wrapped') ?? '1'), ['0', 'off', 'false'], true))) !== ''
            ? ['view' => new HtmlString($html)] : [];
    }

    public function dashboardCardHtml(array $stats, string $url, bool $wrapped): string
    {
        $month = $stats['windows']['last_30'] ?? null;
        if (($stats['state'] ?? '') !== 'ok' || !$month || (int) $month['plays'] < 1) {
            return '';
        }
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $tile = fn (string $value, string $label) => '<div style="flex:1 1 5rem"><div style="font-size:1.5rem;font-weight:800;line-height:1.1">' . $e($value) . '</div><div style="opacity:.7;font-size:.85rem">' . $e($label) . '</div></div>';
        $streak = (int) ($stats['insights']['current_streak'] ?? 0);
        $body = '<div style="display:flex;gap:1rem;flex-wrap:wrap">'
            . ((int) $month['watch_time_ms'] < 3600000 // under an hour: minutes, not "0 hours"
                ? $tile((string) intdiv((int) $month['watch_time_ms'], 60000), self::t('minutes'))
                : $tile((string) round(((int) $month['watch_time_ms']) / 3600000), self::t('hours')))
            . $tile((string) (int) $month['plays'], self::t('plays'))
            . ($streak > 1 ? $tile('🔥 ' . $streak, self::t('days in a row')) : '') . '</div>';
        if (($show = $stats['shows'][0]['title'] ?? '') !== '') {
            $body .= '<p style="opacity:.8;margin-top:.6rem">' . $e(self::t('Latest show: :title', ['title' => $show])) . '</p>';
        }
        $buttons = '<div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.2rem">'
            . ($wrapped ? '<a href="' . $e($url) . '#wrapped" class="bg-primary text-white font-semibold rounded-lg px-4 py-2">🎁 ' . $e(self::t('Your year, wrapped')) . '</a>' : '')
            . '<a href="' . $e($url) . '" class="border border-neutral font-semibold rounded-lg px-4 py-2">' . $e(self::t('My stats')) . '</a></div>';

        return '<section class="bg-background-secondary wh-card pw-dash-card" style="border-radius:1.1rem;padding:1.2rem 1.3rem;display:flex;flex-direction:column;gap:.6rem">'
            . '<h2 style="font-size:1.05rem;font-weight:700;display:flex;gap:.5rem;align-items:center;margin:0"><span aria-hidden="true">📊</span>' . $e(self::t('Your last 30 days')) . '</h2>'
            . '<div style="flex:1">' . $body . '</div>' . $buttons . '</section>';
    }

    /** The role permission for what customers watch: plays, history, posters, "now playing". */
    public const PERMISSION = 'admin.paywarr_stats.view';

    /**
     * Staff who see what customers watch: a role with "View viewing data
     * (Paywarr Stats)" and, as it is about customers, "View services".
     * A role with all permissions has both.
     */
    public static function isAdmin($user): bool
    {
        return $user !== null && method_exists($user, 'hasPermission')
            && $user->hasPermission(self::PERMISSION) && $user->hasPermission('admin.services.view');
    }

    /** GET /stats/admin: what all customers watch. Paymenter staff only. */
    public function adminPage()
    {
        if (!self::isAdmin(Auth::user())) {
            abort(404);
        }
        try {
            $overview = $this->overview();
        } catch (Throwable $e) {
            Log::warning('Paywarr Stats: could not load the overview: ' . $e->getMessage());
            $overview = null;
        }

        return view('layouts.app', [
            'slot' => new HtmlString($this->adminHtml($overview, rtrim(route('extensions.paywarr-stats.admin'), '/') . '/poster/', (int) Auth::id())),
            'title' => self::t('Stats overview'),
        ]);
    }

    /** GET /stats/admin/poster/{number} */
    public function adminPoster($number)
    {
        if (!self::isAdmin(Auth::user())) {
            abort(404);
        }
        try {
            $image = $this->posterFor($this->overview(), (int) $number, (string) request()->query('v', ''));
        } catch (Throwable $e) {
            $image = null;
        }
        if ($image === null) {
            abort(404);
        }

        return response($image['body'], 200, [
            'Content-Type' => $image['type'],
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The overview, kept for a minute: "now playing" should be close to now. */
    public function overview(): array
    {
        $cached = Cache::get('paywarr-stats:admin:v2');
        if (is_array($cached)) {
            return $cached;
        }
        $overview = (new AdminOverview(
            $this->watchConfigured() ? $this->client() : null,
            $this->siloDirect() ? $this->silo() : null,
            (string) (config('app.timezone') ?: 'UTC'),
        ))->gather($this->customerIndex());
        $overview['business'] = $this->business($overview);
        Cache::put('paywarr-stats:admin:v2', $overview, self::ADMIN_CACHE_SECONDS);

        return $overview;
    }

    /** Paymenter's side of the overview; null (and a line in the log) when it can't be read. */
    public function business(array $overview): ?array
    {
        try {
            $services = Service::with(['product.server', 'product.settings', 'plan', 'properties', 'user.properties', 'cancellation'])->get();
            $watching = [];
            foreach ($overview['people'] as $person) {
                if (($person['email'] ?? '') !== '' && $person['plays'] > 0) {
                    $watching[] = $person['email'];
                }
            }
            // Asking Silo and Seerr about every customer takes a moment: kept for 10 minutes.
            $requests = Cache::get('paywarr-stats:admin:requests');
            if (!is_array($requests) && $requests !== false) {
                $requests = $this->requestRows($services) ?? false;
                Cache::put('paywarr-stats:admin:requests', $requests, 600);
            }

            return (new BusinessOverview)->gather($this->businessRows($services), $this->invoiceRows(), $watching, $requests === false ? null : $requests);
        } catch (Throwable $e) {
            Log::warning('Paywarr Stats: the business part of the overview could not be read: ' . $e->getMessage());

            return null;
        }
    }

    /** Paywarr's subscriptions as BusinessOverview's rows. */
    public function businessRows(iterable $services): array
    {
        $rows = [];
        foreach ($services as $service) {
            $product = $service->product ?? null;
            if (($product?->server?->extension ?? null) !== 'Wizarr') {
                continue;
            }
            $settings = $this->settingsArray($product->settings ?? []);
            $props = $this->propertiesOf($service);
            $user = $service->user ?? null;
            $userProps = $user ? $this->propertiesOf($user) : [];
            $time = fn ($value) => $value ? (strtotime((string) $value) ?: null) : null;
            $rows[] = [
                'id' => $service->id ?? null,
                'status' => (string) ($service->status ?? ''),
                'server' => (string) ($product->server->name ?? ''),
                'product' => (string) ($product->name ?? ''),
                'price' => (float) ($service->price ?? 0),
                'quantity' => (int) ($service->quantity ?? 1),
                'currency' => (string) ($service->currency_code ?? ''),
                'plan_type' => (string) ($service->plan->type ?? ''),
                'period' => (int) ($service->plan->billing_period ?? 1),
                'unit' => (string) ($service->plan->billing_unit ?? 'month'),
                'created_at' => $time($service->created_at ?? null),
                'cancelled_at' => $time($service->cancellation->created_at ?? null) ?? $time($service->updated_at ?? null),
                'expires_at' => $time($service->expires_at ?? null),
                // A trial product, or trial days given in admin (Paywarr 1.24: Paywarr → Customers).
                'trial' => (int) ($settings['trial_days'] ?? 0) > 0 || (int) ($props['trial_days_given'] ?? 0) > 0,
                'trial_ended' => !empty($props['trial_ended_at']),
                'trial_converted' => !empty($props['trial_converted_to']),
                'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: (string) ($user->email ?? '?'),
                'email' => (string) ($user->email ?? ''),
                'discord' => !empty($userProps['discord_id']),
                'discord_left' => ($left = (int) ($props['discord_left_at'] ?? 0)) > 0 ? $left : null,
                'discord_suspended' => !empty($props['discord_suspended']),
            ];
        }

        return $rows;
    }

    /** Unpaid invoices: status, total, currency, due_at. */
    private function invoiceRows(): array
    {
        if (!class_exists(\App\Models\Invoice::class)) {
            return [];
        }
        $rows = [];
        foreach (\App\Models\Invoice::with(['items', 'adjustmentNotes'])->where('status', 'pending')->get() as $invoice) {
            $rows[] = ['status' => 'pending', 'total' => (float) $invoice->total, 'currency' => (string) ($invoice->currency_code ?? ''),
                'due_at' => $invoice->due_at ? strtotime((string) $invoice->due_at) : null];
        }

        return $rows;
    }

    /**
     * Each active customer's request quota, through Paywarr (1.23 or newer);
     * null when Paywarr can't tell.
     */
    private function requestRows(iterable $services): ?array
    {
        $paywarr = 'Paymenter\\Extensions\\Servers\\Wizarr\\Wizarr';
        if (!class_exists($paywarr) || !method_exists($paywarr, 'requestQuotaOf')) {
            return null;
        }
        $wizarr = new $paywarr([]);
        $byUser = [];
        foreach ($services as $service) {
            if (($service->status ?? '') === 'active' && ($service->product?->server?->extension ?? null) === 'Wizarr' && $service->user) {
                $byUser[$service->user_id ?? $service->user->id][] = $service;
            }
        }
        $rows = [];
        foreach ($byUser as $list) {
            $user = $list[0]->user;
            try {
                $sources = $wizarr->requestsSources($user, $list);
            } catch (Throwable $e) {
                continue;
            }
            foreach ($sources as $source) {
                try {
                    $quota = $wizarr->requestQuotaOf($source);
                } catch (Throwable $e) {
                    continue;
                }
                if ($quota === null) {
                    continue;
                }
                $rows[] = [
                    'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: (string) ($user->email ?? '?'),
                    'email' => (string) ($user->email ?? ''),
                    'label' => (string) ($source['label'] ?? ''),
                    'used' => array_sum(array_column($quota['parts'] ?? [], 'used')),
                    'limit' => array_sum(array_column($quota['parts'] ?? [], 'limit')),
                    'unlimited' => !empty($quota['unlimited']),
                ];
            }
        }

        return $rows;
    }

    /** key => value of a model's properties (loaded relation or query). */
    private function propertiesOf($model): array
    {
        $properties = $model->properties ?? null;
        if (is_object($properties) && method_exists($properties, 'pluck')) {
            $values = $properties->pluck('value', 'key');

            return is_array($values) ? $values : (method_exists($values, 'all') ? $values->all() : []);
        }

        return is_array($properties) ? $properties : [];
    }

    private function settingsArray($settings): array
    {
        if (class_exists(\App\Helpers\ExtensionHelper::class) && method_exists(\App\Helpers\ExtensionHelper::class, 'settingsToArray')) {
            return \App\Helpers\ExtensionHelper::settingsToArray($settings);
        }

        return is_array($settings) ? $settings : [];
    }

    /**
     * Every media server user Paywarr noted, with the customer and subscription
     * behind it: "silo|<account ID>", "<type>|<lower-case username>".
     */
    public function customerIndex(): array
    {
        $index = [];
        $services = Service::with(['properties', 'product.server', 'user'])->whereIn('status', ['active', 'suspended'])->get();
        foreach ($services as $service) {
            if ($service->product?->server?->extension !== 'Wizarr') {
                continue;
            }
            $user = $service->user;
            $customer = [
                'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: (string) ($user->email ?? '?'),
                'email' => (string) ($user->email ?? ''),
                'products' => [(string) ($service->product->name ?? '')],
                'status' => (string) $service->status,
                'paid_until' => $service->expires_at ? date('Y-m-d', strtotime((string) $service->expires_at)) : null,
            ];
            foreach ($this->mediaAccounts([$service->properties->pluck('value', 'key')->all()]) as $account) {
                $key = $account['type'] === 'silo' ? 'silo|' . $account['id'] : $account['type'] . '|' . strtolower($account['username']);
                if (isset($index[$key])) {
                    // Two subscriptions on one user: both products, the better status.
                    $index[$key]['products'] = array_values(array_unique([...$index[$key]['products'], ...$customer['products']]));
                    $index[$key]['status'] = in_array('active', [$index[$key]['status'], $customer['status']], true) ? 'active' : $customer['status'];
                    $index[$key]['paid_until'] = max($index[$key]['paid_until'], $customer['paid_until']);
                } else {
                    $index[$key] = $customer;
                }
                // Tracearr (3.3+) names Silo users by username, Silo itself by ID: both find them.
                if ($account['type'] === 'silo') {
                    $index['silo|' . strtolower($account['username'])] = $index[$key];
                }
            }
        }

        return $index;
    }

    /**
     * Daily: paying customers who watched nothing for "remind_inactive_days"
     * days get a reminder through Paywarr (mail, and Discord when connected),
     * at most once a month. New customers (younger than that) are left alone,
     * and so is anyone when Tracearr or Silo can't tell.
     *
     * @param  callable|null  $notify  for tests: fn (Service, string $title, string $text, array $button)
     * @return int[] the services reminded
     */
    public function remindInactive(?iterable $services = null, ?int $now = null, ?callable $notify = null): array
    {
        $days = (int) ($this->config('remind_inactive_days') ?? 0);
        if ($days < 3) {
            return [];
        }
        $now ??= time();
        $since = $now - $days * 86400;
        $paywarr = 'Paymenter\\Extensions\\Servers\\Wizarr\\Wizarr';
        $notify ??= function (Service $service, string $title, string $text, array $button) use ($paywarr, $days) {
            if (!class_exists($paywarr) || !method_exists($paywarr, 'notifyCustomer')) {
                return false;
            }
            // Paywarr 1.36+: its "Watched nothing for a while" mail, with new titles (editable under Mail).
            if (method_exists($paywarr, 'remindInactiveMail')) {
                return (new $paywarr([]))->forService($service)->remindInactiveMail($service, $days) !== [];
            }

            // Paywarr 1.35+: tagged, so the customer can unsubscribe from just these.
            $kind = (new \ReflectionMethod($paywarr, 'notifyCustomer'))->getNumberOfParameters() >= 8 ? ['kind' => 'reminders'] : [];

            return (new $paywarr([]))->forService($service)->notifyCustomer($service, $title, $text, $button, ...$kind) !== [];
        };
        $services ??= Service::with(['properties', 'product.server', 'product.settings', 'user.properties'])->whereIn('status', ['active'])->get();

        // Who watched since then: Tracearr by name, Silo per account.
        $watched = null;
        if ($this->watchConfigured()) {
            try {
                $watched = [];
                foreach ($this->client()->history($since) as $play) {
                    $watched[strtolower((string) ($play['server_type'] ?? '')) . '|' . strtolower((string) ($play['user']['username'] ?? ''))] = true;
                }
            } catch (Throwable $e) {
                Log::warning('Paywarr Stats: no inactivity reminders today, Tracearr did not answer: ' . $e->getMessage());

                return [];
            }
        }

        $reminded = [];
        foreach ($services as $service) {
            if (($service->status ?? '') !== 'active' || ($service->product?->server?->extension ?? null) !== 'Wizarr') {
                continue;
            }
            $settings = $this->settingsArray($service->product->settings ?? []);
            $props = $this->propertiesOf($service);
            if ((int) ($settings['trial_days'] ?? 0) > 0 || (int) ($props['trial_days_given'] ?? 0) > 0 || (int) ($settings['gift_months'] ?? 0) > 0 || (int) ($settings['extra_requests'] ?? 0) > 0) {
                continue; // trials, gift cards and top-ups
            }
            $created = $service->created_at ? strtotime((string) $service->created_at) : null;
            if ($created !== null && $created > $since) {
                continue; // too new to have missed anything
            }
            $accounts = $this->mediaAccounts([$props]);
            if (!$accounts) {
                continue; // no user yet: Paywarr's own reminder covers that
            }
            $active = false;
            $unknown = false;
            foreach ($accounts as $account) {
                if ($account['type'] === 'silo' && !$this->tracearrHasSilo()) {
                    if (!$this->configured('silo')) {
                        $unknown = true;

                        continue;
                    }
                    try {
                        $summary = $this->silo()->watchSummary((string) $account['id'], $days);
                        $active = $active || (int) ($summary['plays'] ?? 0) > 0;
                    } catch (Throwable $e) {
                        $unknown = true;
                    }
                } elseif ($watched === null) {
                    $unknown = true;
                } else {
                    $active = $active || isset($watched[$account['type'] . '|' . strtolower($account['username'])]);
                }
            }
            $user = $service->user;
            $last = (int) ($this->propertiesOf($user)['paywarr_stats_reminded'] ?? 0);
            if ($active || $unknown || !$user || $now - $last < 30 * 86400) {
                continue;
            }
            $product = (string) ($service->product->name ?? '');
            $sent = $notify($service, self::t('We miss you'),
                self::t('You haven\'t watched anything on :product for :days days. Is something not working? Tell us with "Report a problem" or write to us. And there is plenty new to watch.', ['product' => $product, 'days' => $days]),
                [self::t('Open My stats'), $this->statsUrl()]);
            if ($sent) {
                $user->properties()->updateOrCreate(['key' => 'paywarr_stats_reminded'], ['name' => 'Paywarr Stats: reminded (watched nothing)', 'value' => (string) $now]);
                $reminded[] = (int) $service->id;
            }
        }

        return $reminded;
    }

    private function statsUrl(): string
    {
        try {
            return route('extensions.paywarr-stats');
        } catch (Throwable $e) {
            return '/stats';
        }
    }

    /** GET /stats */
    public function page()
    {
        $user = Auth::user();
        try {
            $stats = $this->statsForUser($user);
        } catch (Throwable $e) {
            Log::warning('Paywarr Stats: could not load the statistics of user ' . $user->id . ': ' . $e->getMessage());
            $stats = null;
        }

        $year = null;
        if (($wrappedYear = self::wrappedYear()) !== null && !in_array((string) ($this->config('wrapped') ?? '1'), ['0', 'off', 'false'], true)) {
            try {
                $year = $this->yearFor($this->mediaAccounts(array_map(fn ($service) => $this->propertiesOf($service), $this->servicesOf($user))), $wrappedYear);
            } catch (Throwable $e) {
                Log::info('Paywarr Stats: the year of user ' . $user->id . ' could not be read: ' . $e->getMessage());
            }
        }

        $base = rtrim(route('extensions.paywarr-stats'), '/');
        $days = request()->query('days') === '30' ? 30 : 7;

        return view('layouts.app', [
            'slot' => new HtmlString($this->pageHtml($stats, $base . '/poster/', (string) ($user->first_name ?? ''), $year, $days, $base)),
            'title' => self::t('My stats'),
        ]);
    }

    /** GET /stats/poster/{number}: a poster of the customer's own "Recently watched". */
    public function poster($number)
    {
        try {
            $image = $this->posterFor($this->statsForUser(Auth::user()), (int) $number, (string) request()->query('v', ''));
        } catch (Throwable $e) {
            $image = null;
        }
        if ($image === null) {
            abort(404);
        }

        return response($image['body'], 200, [
            'Content-Type' => $image['type'],
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Poster number $number (from 1) of these statistics, fetched from
     * Tracearr or Silo; null when there is none.
     *
     * $key is the poster's fingerprint from the page's address. Numbers
     * change when the list does (a new play, a new minute of the overview),
     * so the fingerprint decides: the browser keeps posters for a while, and
     * a kept address must never show another title's poster.
     *
     * @return array{body: string, type: string}|null
     */
    public function posterFor(array $stats, int $number, string $key = ''): ?array
    {
        $path = $stats['posters'][$number - 1] ?? null;
        if ($key !== '') {
            $path = null;
            foreach ($stats['posters'] ?? [] as $candidate) {
                if (self::posterKey((string) $candidate) === $key) {
                    $path = $candidate;
                }
            }
        } elseif ($number < 1) {
            return null;
        }
        if (!is_string($path) || $path === '') {
            return null;
        }

        return str_starts_with($path, 'silo:') ? $this->silo()->poster(substr($path, 5)) : $this->client()->poster($path);
    }

    /** A poster's fingerprint, for its address: says which title, tells nothing about where it lives. */
    public static function posterKey(string $path): string
    {
        return substr(hash('sha256', $path), 0, 12);
    }

    /** The address of poster $number of these statistics. */
    private function posterSrc(string $base, array $stats, int $number): string
    {
        return $base . $number . '?v=' . self::posterKey((string) ($stats['posters'][$number - 1] ?? ''));
    }

    /** The customer's statistics, kept for CACHE_SECONDS. */
    /** Whether "My stats" is shown: the customer has a Paywarr subscription. Kept 5 minutes. */
    public function hasSubscription($user): bool
    {
        if (!$user) {
            return false;
        }
        try {
            return (bool) Cache::remember('paywarr-stats:has-subscription:' . $user->id, 300, fn () => $this->servicesOf($user) !== []);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The customer's Paywarr subscriptions that have access (active or suspended). */
    private function servicesOf($user): array
    {
        $list = [];
        foreach (Service::where('user_id', $user->id)->whereIn('status', ['active', 'suspended'])->with(['properties', 'product.server'])->get() as $service) {
            if ($service->product?->server?->extension === 'Wizarr') {
                $list[] = $service;
            }
        }

        return $list;
    }

    private function statsForUser($user): array
    {
        // The version: entries stored by an older version have another shape.
        $key = 'paywarr-stats:v4:' . $user->id;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $stats = (function () use ($user) {
            $services = Service::where('user_id', $user->id)
                ->whereIn('status', ['active', 'suspended'])
                ->with(['properties', 'product.server'])
                ->get();
            $lists = [];
            foreach ($services as $service) {
                if ($service->product?->server?->extension === 'Wizarr') {
                    $lists[] = $service->properties->pluck('value', 'key')->all();
                }
            }

            return $this->statsFor($this->mediaAccounts($lists));
        })();
        // "Nothing yet" is asked again sooner, so a first play shows up soon; and a source that was down.
        Cache::put($key, $stats, ($stats['state'] ?? '') === 'ok' && empty($stats['missing']) ? self::CACHE_SECONDS : self::EMPTY_CACHE_SECONDS);

        return $stats;
    }

    /**
     * The customer's media server users, as Paywarr records them on each
     * subscription: "wizarr_users" (before 1.11) and "wizarr_users:<server ID>",
     * each "id:username:type,...".
     *
     * @param  array<int, array<string, mixed>>  $propertyLists  one per subscription
     * @return array<int, array{type: string, username: string, id: string}>
     */
    public function mediaAccounts(array $propertyLists): array
    {
        $accounts = [];
        foreach ($propertyLists as $properties) {
            foreach ($properties as $key => $value) {
                if ($key !== 'wizarr_users' && !str_starts_with((string) $key, 'wizarr_users:')) {
                    continue;
                }
                // The media server's name Paywarr recorded for this subscription ("wizarr_server:<server>"),
                // and (Paywarr 2.24+) the server's own ID of each user ("wizarr_user_ids:<server>": "localId:id,...").
                $suffix = substr((string) $key, strlen('wizarr_users'));
                $server = trim((string) ($properties['wizarr_server' . $suffix] ?? ''));
                $remotes = [];
                foreach (array_filter(explode(',', (string) ($properties['wizarr_user_ids' . $suffix] ?? ''))) as $pair) {
                    [$local, $remote] = array_pad(explode(':', $pair, 2), 2, '');
                    $remotes[$local] = rawurldecode($remote);
                }
                foreach (array_filter(explode(',', (string) $value)) as $entry) {
                    [$id, $username, $type] = array_pad(explode(':', $entry, 3), 3, '');
                    $username = rawurldecode($username);
                    $type = strtolower(rawurldecode($type));
                    if ($username !== '') {
                        // The ID is Paywarr's own for the user (Silo: Silo's account ID); Tracearr matches by name and server.
                        $same = $type . '|' . strtolower($server) . '|' . strtolower($username);
                        $accounts[$same] = ['type' => $type, 'username' => $username, 'id' => $id, 'server' => $server,
                            'remote' => ($remotes[$id] ?? '') !== '' ? $remotes[$id] : ($accounts[$same]['remote'] ?? '')];
                    }
                }
            }
        }

        return array_values($accounts);
    }

    /** How many of the customer's accounts the last matchIdentities() left out as ambiguous. */
    public int $ambiguousAccounts = 0;

    /**
     * Identities that hold accounts of someone else too (Tracearr linked
     * them): identity => the customer's own server_user_ids there. Their
     * numbers are read from those accounts' plays only. Set by matchIdentities().
     *
     * @var array<string, array<string, true>>
     */
    public array $sharedIdentities = [];

    /**
     * The Tracearr identities behind these accounts. The media server's own
     * user ID first (Paywarr 2.24 keeps it; Silo's is its account ID): it
     * matches Tracearr's external_user_id whatever the names. Else the same
     * server type and username (any type for records without one), accounts
     * not removed; when Tracearr has that name on more servers than the
     * customer has accounts with it, only the servers Paywarr named count,
     * and if that doesn't settle it the account is left out rather than
     * showing someone else's plays.
     *
     * @param  ?callable(): array<string, string>  $serverNames  Tracearr server_id => name, asked only when needed
     * @return string[]
     */
    public function matchIdentities(array $accounts, array $identities, ?callable $serverNames = null): array
    {
        $groups = [];
        foreach ($accounts as $mine) {
            $key = $mine['type'] . '|' . strtolower($mine['username']);
            $groups[$key] ??= ['type' => $mine['type'], 'username' => $mine['username'], 'mine' => [], 'servers' => [], 'remotes' => [], 'found' => []];
            $groups[$key]['mine'][strtolower($mine['server'] ?? '') . '#' . ($mine['id'] ?? '')] = true;
            if (($mine['server'] ?? '') !== '') {
                $groups[$key]['servers'][strtolower($mine['server'])] = true;
            }
            $remote = self::sameId((string) ($mine['remote'] ?? '') !== '' ? (string) $mine['remote'] : ($mine['type'] === 'silo' ? (string) ($mine['id'] ?? '') : ''));
            if ($remote !== '') {
                $groups[$key]['remotes'][$remote] = true;
            }
        }
        $active = []; // identity => its accounts not removed: server_user_id => true
        foreach ($identities as $identity) {
            foreach ($identity['accounts'] ?? [] as $account) {
                if (!empty($account['removed_at'])) {
                    continue;
                }
                $active[(string) $identity['id']][(string) ($account['server_user_id'] ?? '')] = true;
                foreach ($groups as $key => $group) {
                    $sameType = $group['type'] === '' || $group['type'] === strtolower((string) ($account['server_type'] ?? ''));
                    $external = self::sameId((string) ($account['external_user_id'] ?? ''));
                    $sameId = $external !== '' && isset($group['remotes'][$external]);
                    if ($sameType && ($sameId || strcasecmp((string) ($account['username'] ?? ''), $group['username']) === 0)) {
                        $groups[$key]['found'][] = ['identity' => (string) $identity['id'], 'server' => (string) ($account['server_id'] ?? ''),
                            'external' => $external, 'account' => (string) ($account['server_user_id'] ?? ''),
                            'name' => strcasecmp((string) ($account['username'] ?? ''), $group['username']) === 0];
                    }
                }
            }
        }

        $names = null;
        $this->ambiguousAccounts = 0;
        $mineIn = []; // identity => the customer's server_user_ids
        foreach ($groups as $group) {
            $found = $group['found'];
            // Every account has its own ID, and Tracearr knows it: that is all. Else
            // (older records, an ID Tracearr writes otherwise) the names, as before.
            $exact = array_values(array_filter($found, fn ($f) => isset($group['remotes'][$f['external']])));
            if ($exact && ($group['type'] === 'silo' || count($group['remotes']) >= count($group['mine']))) {
                $found = $exact;
            } else {
                $found = array_values(array_filter($found, fn ($f) => $f['name']));
                if (count(array_unique(array_column($found, 'server'))) > count($group['mine'])) {
                    try {
                        $names ??= $serverNames !== null ? $serverNames() : [];
                    } catch (Throwable $e) {
                        $names = [];
                    }
                    $named = array_values(array_filter($found, fn ($f) => isset($group['servers'][strtolower((string) ($names[$f['server']] ?? ''))])));
                    if (!$named || count(array_unique(array_column($named, 'server'))) > count($group['mine'])) {
                        $this->ambiguousAccounts++;

                        continue;
                    }
                    $found = $named;
                }
            }
            foreach ($found as $f) {
                $mineIn[$f['identity']][$f['account']] = true;
            }
        }
        if ($this->ambiguousAccounts > 0) {
            Log::info('Paywarr Stats: ' . $this->ambiguousAccounts . ' media account(s) have the same name on more servers in Tracearr than the customer has; left out. Name the servers in Tracearr as in Paywarr to match them.');
        }
        $this->sharedIdentities = [];
        foreach ($mineIn as $identity => $own) {
            if (array_diff_key($active[$identity] ?? [], $own)) {
                $this->sharedIdentities[$identity] = $own;
            }
        }

        return array_map('strval', array_keys($mineIn));
    }

    /** A media server user ID as compared: lower case, without dashes (Jellyfin writes GUIDs both ways). */
    private static function sameId(string $id): string
    {
        return str_replace('-', '', strtolower(trim($id)));
    }

    /** Tracearr's servers: server_id => name. */
    private function tracearrServerNames(): array
    {
        $names = [];
        foreach ($this->client()->servers() as $server) {
            $names[(string) ($server['server_id'] ?? '')] = (string) ($server['server_name'] ?? '');
        }

        return $names;
    }

    /**
     * What the page shows. 'state': 'no_access' (no media server user yet),
     * 'no_data' (not in Tracearr, so nothing watched yet) or 'ok'.
     */
    public function statsFor(array $accounts): array
    {
        if (!$accounts) {
            return ['state' => 'no_access'];
        }
        // Silo accounts are asked of Silo itself, unless Tracearr (3.3+) watches Silo; the rest of Tracearr.
        $viaTracearr = $this->tracearrHasSilo();
        $silo = $viaTracearr ? [] : array_values(array_filter($accounts, fn ($account) => $account['type'] === 'silo'));
        $others = $viaTracearr ? $accounts : array_values(array_filter($accounts, fn ($account) => $account['type'] !== 'silo'));
        // Each source on its own: one that is down shows its last answer (or nothing), the others as they are.
        $parts = [];
        $missing = [];
        $failure = null;
        $read = function (string $source, callable $fetch) use (&$parts, &$missing, &$failure, $accounts): void {
            $key = 'paywarr-stats:last:' . strtolower($source) . ':' . sha1((string) json_encode($accounts));
            try {
                $part = $fetch();
            } catch (Throwable $e) {
                $failure ??= $e;
                $last = Cache::get($key);
                if (is_array($last) && is_array($last['part'] ?? null)) {
                    $parts[] = $last['part'];
                }
                $missing[] = ['source' => $source, 'at' => is_array($last) && is_array($last['part'] ?? null) ? (int) $last['at'] : null];

                return;
            }
            Cache::put($key, ['part' => $part, 'at' => time()], self::LAST_KEPT_SECONDS);
            if ($part !== null) {
                $parts[] = $part;
            }
        };
        if ($others && $this->watchConfigured()) {
            $read($this->watchName(), function () use ($others): ?array {
                $ids = $this->matchIdentities($others, $this->client()->users(), $this->tracearrServerNames(...));

                return $ids ? $this->tracearrPart($ids) : null;
            });
        }
        if ($silo && $this->siloDirect()) {
            $read('Silo', function () use ($silo): ?array {
                $part = $this->siloPart(array_values(array_filter(array_column($silo, 'id'), 'ctype_digit')));

                return $part['plays'] || $part['windows']['all_time']['plays'] > 0 ? $part : null;
            });
        }
        if (!$parts) {
            // Nothing to show: a source that is down is said so (the page: "can't be loaded right now").
            if ($failure !== null) {
                throw $failure;
            }

            return ['state' => 'no_data'];
        }
        if ($failure !== null) {
            Log::warning('Paywarr Stats: ' . implode(', ', array_column($missing, 'source')) . ' could not be read for a customer; the page shows the rest: ' . $failure->getMessage());
        }

        $windows = ['last_7' => ['plays' => 0, 'watch_time_ms' => 0], 'last_30' => ['plays' => 0, 'watch_time_ms' => 0], 'all_time' => ['plays' => 0, 'watch_time_ms' => 0]];
        $genres = [];
        $plays = [];
        $shows = [];
        $movies = 0;
        $daily = null;
        foreach ($parts as $part) {
            foreach ($part['daily'] ?? [] as $date => $count) {
                $daily[$date] = ($daily[$date] ?? 0) + $count;
            }
            foreach ($windows as $key => $sum) {
                $windows[$key]['plays'] += $part['windows'][$key]['plays'];
                $windows[$key]['watch_time_ms'] += $part['windows'][$key]['watch_time_ms'];
            }
            foreach ($part['genres'] as $genre => $count) {
                if ($count > 0) {
                    $genres[$genre] = ($genres[$genre] ?? 0) + $count;
                }
            }
            array_push($plays, ...$part['plays']);
            // The same show on two servers counts once (by its ID; see TitleKey), with the furthest progress.
            foreach ($part['shows'] as $show) {
                $key = $show['key'] ?? TitleKey::of($show['title'], null, [], 'show');
                $known = $shows[$key] ?? ['key' => $key, 'year' => $show['year'] ?? null, 'title' => $show['title'], 'plays' => 0, 'watched' => 0, 'episodes' => null, 'last' => ''];
                $known['plays'] += $show['plays'];
                $known['watched'] = max($known['watched'], $show['watched']);
                $known['episodes'] = $show['episodes'] !== null ? max((int) $known['episodes'], $show['episodes']) : $known['episodes'];
                $known['last'] = max($known['last'], $show['last']);
                $shows[$key] = $known;
            }
            $movies += $part['movies'];
        }
        usort($plays, fn ($a, $b) => strcmp($b['started_at'], $a['started_at']));
        arsort($genres);
        // A title known by name only (Silo) joins the same one known by ID (Tracearr), when there is just one.
        $known = [];
        foreach ($shows as $key => $show) {
            $known[$key] = ['title' => $show['title'], 'year' => $show['year'], 'kind' => 'show'];
        }
        foreach ($plays as $play) {
            $known[$play['key']] ??= $play['show'] !== '' ? ['title' => $play['show'], 'year' => null, 'kind' => 'show']
                : ['title' => $play['title'], 'year' => TitleKey::year($play['year']), 'kind' => $play['type'] === 'movie' ? 'movie' : ''];
        }
        $into = TitleKey::fold($known);
        foreach ($plays as &$play) {
            $play['key'] = $into[$play['key']] ?? $play['key'];
        }
        unset($play);
        foreach ($shows as $key => $show) {
            $to = $into[$key];
            if ($to !== $key) {
                if (isset($shows[$to])) {
                    $shows[$to]['plays'] += $show['plays'];
                    $shows[$to]['watched'] = max($shows[$to]['watched'], $show['watched']);
                    $shows[$to]['episodes'] ??= $show['episodes'];
                    $shows[$to]['last'] = max($shows[$to]['last'], $show['last']);
                } else {
                    $shows[$to] = ['key' => $to] + $show;
                }
                unset($shows[$key]);
            }
        }
        // Two shows of the same name: with their years.
        $names = TitleKey::names(array_map(fn ($show) => ['title' => $show['title'], 'year' => $show['year']], $shows));
        foreach ($shows as $key => &$show) {
            $show['title'] = $names[$key];
        }
        unset($show);
        $episodes = array_sum(array_column($shows, 'watched'));
        usort($shows, fn ($a, $b) => strcmp($b['last'], $a['last']));
        $shows = array_slice($shows, 0, 6);

        // Posters are served by number from this list, never by address.
        $posters = [];
        $posterNumber = function (string $path) use (&$posters): int {
            if ($path === '') {
                return 0;
            }
            $found = array_search($path, $posters, true);
            if ($found === false) {
                $posters[] = $path;
                $found = count($posters) - 1;
            }

            return $found + 1;
        };
        // Each show or movie once, at its latest play.
        $recent = [];
        foreach ($plays as $play) {
            $key = $play['key'];
            if (!isset($recent[$key]) && count($recent) < 12) {
                $recent[$key] = $play;
            }
        }
        $recent = array_values($recent);
        foreach ($recent as &$play) {
            $play['poster'] = $posterNumber($play['poster_path']);
            unset($play['poster_path'], $play['key']);
        }
        unset($play);
        foreach ($shows as &$show) {
            $path = '';
            foreach ($plays as $play) {
                if ($path === '' && $play['key'] === $show['key']) {
                    $path = $play['poster_path'];
                }
            }
            $show['poster'] = $posterNumber($path);
            unset($show['key'], $show['year']);
        }
        unset($show);

        return [
            'state' => 'ok',
            'windows' => $windows,
            'genres' => array_slice($genres, 0, 6, true),
            'movies_watched' => $movies,
            'episodes_watched' => $episodes,
            'shows' => $shows,
            'recent' => $recent,
            'insights' => $this->insights($plays, null, $daily),
            'posters' => $posters,
            // Some numbers from the latest plays only (an identity Tracearr shares with someone else).
            'from_plays' => count(array_filter($parts, fn ($part) => !empty($part['from_plays']))) > 0,
            // Silo keeps a year of totals: "all time" is the last 12 months when only Silo answered.
            'all_time' => count(array_filter($parts, fn ($part) => !empty($part['year_only']))) === count($parts) ? 'year' : 'all',
            // Sources that could not be read now: ['source' => 'Tracearr', 'at' => when its numbers are from, or null].
            'missing' => $missing,
            'at' => time(),
        ];
    }

    /** One customer's numbers from Tracearr, for the identities found there. */
    private function tracearrPart(array $ids): array
    {
        $part = ['windows' => [], 'genres' => [], 'plays' => [], 'shows' => [], 'movies' => 0, 'daily' => []];
        foreach (['last_7', 'last_30', 'all_time'] as $key) {
            $part['windows'][$key] = ['plays' => 0, 'watch_time_ms' => 0];
        }
        foreach ($ids as $id) {
            if (isset($this->sharedIdentities[$id])) {
                $this->sharedIdentityPart($part, $id);
                $part['daily'] = null; // its daily totals would be someone else's too

                continue;
            }
            // Daily totals for the streaks, where the source has them (Tautulli): a year, not only the latest plays.
            $daily = $part['daily'] === null ? null : $this->client()->dailyPlays($id, self::STREAK_DAYS);
            if ($daily === null) {
                $part['daily'] = null;
            } else {
                foreach ($daily as $date => $plays) {
                    $part['daily'][$date] = ($part['daily'][$date] ?? 0) + $plays;
                }
            }
            $stats = $this->client()->userStats($id);
            foreach ($part['windows'] as $key => $sum) {
                $part['windows'][$key]['plays'] += (int) ($stats['windows'][$key]['plays'] ?? 0);
                $part['windows'][$key]['watch_time_ms'] += (int) ($stats['windows'][$key]['watch_time_ms'] ?? 0);
            }
            foreach ($stats['top_genres'] ?? [] as $genre) {
                $part['genres'][(string) $genre['genre']] = ($part['genres'][(string) $genre['genre']] ?? 0) + (int) $genre['plays'];
            }
            foreach ($this->client()->userHistory($id) as $play) {
                $part['plays'][] = $this->play($play);
            }
            foreach ($this->client()->watchedMedia($id, 'show') as $show) {
                if ((string) ($show['title'] ?? '') !== '') {
                    $part['shows'][] = [
                        'key' => TitleKey::of((string) $show['title'], TitleKey::year($show['year'] ?? null),
                            ['media' => $show['media_id'] ?? null, 'tvdb' => $show['tvdb_id'] ?? null, 'tmdb' => $show['tmdb_id'] ?? null, 'imdb' => $show['imdb_id'] ?? null], 'show'),
                        'year' => TitleKey::year($show['year'] ?? null),
                        'title' => (string) $show['title'],
                        'plays' => (int) ($show['plays'] ?? 0),
                        'watched' => (int) ($show['episodes_watched'] ?? 0),
                        'episodes' => isset($show['episode_count']) ? (int) $show['episode_count'] : null,
                        'last' => (string) ($show['last_watched_day'] ?? ''),
                    ];
                }
            }
            foreach ($this->client()->watchedMedia($id, 'movie') as $movie) {
                if (($movie['watched_state'] ?? '') === 'watched') {
                    $part['movies']++;
                }
            }
        }

        return $part;
    }

    /**
     * The plays of an identity that are the customer's: all of them, or for
     * an identity Tracearr shares with someone else only those of the
     * customer's own accounts there (a play without its account is left out).
     */
    private function ownPlays(string $id, array $plays): array
    {
        if (!isset($this->sharedIdentities[$id])) {
            return $plays;
        }

        return array_values(array_filter($plays, fn ($play) => isset($this->sharedIdentities[$id][(string) ($play['user']['server_user_id'] ?? '')])));
    }

    /**
     * Adds an identity Tracearr shares with someone else: its totals,
     * genres and watched lists are everyone's, so the customer's numbers
     * come from their own accounts' latest plays instead (and say so).
     */
    private function sharedIdentityPart(array &$part, string $id): void
    {
        $part['from_plays'] = true;
        $now = time();
        $seen = [];
        foreach ($this->ownPlays($id, $this->client()->userHistory($id, 1000)) as $raw) {
            $play = $this->play($raw);
            $part['plays'][] = $play;
            $started = strtotime($play['started_at']) ?: 0;
            foreach (['last_7' => 7, 'last_30' => 30, 'all_time' => null] as $key => $days) {
                if ($days === null || $started >= $now - $days * 86400) {
                    $part['windows'][$key]['plays']++;
                    $part['windows'][$key]['watch_time_ms'] += $play['watched_ms'];
                }
            }
            foreach ((array) ($raw['genres'] ?? []) as $genre) {
                if (is_string($genre) && $genre !== '') {
                    $part['genres'][$genre] = ($part['genres'][$genre] ?? 0) + 1;
                }
            }
            $done = !empty($raw['watched']) || ($play['percent'] ?? 0) >= 90;
            if ($play['show'] !== '') {
                $show = $play['key'];
                $part['shows'][$show] ??= ['key' => $show, 'year' => null, 'title' => $play['show'], 'plays' => 0, 'watched' => 0, 'episodes' => null, 'last' => ''];
                $part['shows'][$show]['plays']++;
                $part['shows'][$show]['last'] = max($part['shows'][$show]['last'], substr($play['started_at'], 0, 10));
                $episode = $show . '|' . $play['season'] . '|' . $play['episode'] . '|' . strtolower($play['title']);
                if ($done && !isset($seen[$episode])) {
                    $seen[$episode] = true;
                    $part['shows'][$show]['watched']++;
                }
            } elseif ($play['type'] === 'movie' && $done && !isset($seen['movie|' . $play['key']])) {
                $seen['movie|' . $play['key']] = true;
                $part['movies']++;
            }
        }
        $part['shows'] = array_values($part['shows']);
    }

    /**
     * One customer's numbers from Silo, for their Silo accounts. Totals come
     * from Silo's watch summary (at most a year back); everything else from
     * the latest 200 plays, with titles, genres and series sizes from Silo's
     * catalog where the key may read it.
     */
    private function siloPart(array $accountIds): array
    {
        $part = ['windows' => [], 'genres' => [], 'plays' => [], 'shows' => [], 'movies' => 0, 'year_only' => true];
        $raw = [];
        foreach (['last_7' => 7, 'last_30' => 30, 'all_time' => 365] as $key => $days) {
            $part['windows'][$key] = ['plays' => 0, 'watch_time_ms' => 0];
            foreach ($accountIds as $id) {
                $summary = $this->silo()->watchSummary($id, $days);
                $part['windows'][$key]['plays'] += (int) ($summary['plays'] ?? 0);
                $part['windows'][$key]['watch_time_ms'] += (int) round(1000 * (float) ($summary['watched_seconds'] ?? 0));
            }
        }
        foreach ($accountIds as $id) {
            array_push($raw, ...$this->silo()->history($id));
        }
        usort($raw, fn ($a, $b) => strcmp((string) ($b['started_at'] ?? ''), (string) ($a['started_at'] ?? '')));

        $movies = [];   // content ID => plays
        $series = [];   // lower-case title => details
        foreach ($raw as $play) {
            $part['plays'][] = $this->siloPlay($play);
            $item = (string) ($play['media_item_id'] ?? '');
            $title = (string) ($play['series_title'] ?? '');
            if (($play['media_type'] ?? '') === 'movie' && $item !== '') {
                $movies[$item] ??= ['plays' => 0, 'completed' => false];
                $movies[$item]['plays']++;
                $movies[$item]['completed'] = $movies[$item]['completed'] || !empty($play['completed']);
            } elseif ($title !== '') {
                $key = strtolower($title);
                $series[$key] ??= ['title' => $title, 'plays' => 0, 'episodes_seen' => [], 'last' => '', 'episode_id' => $item];
                $series[$key]['plays']++;
                if (!empty($play['completed'])) {
                    $series[$key]['episodes_seen'][($play['season_number'] ?? '?') . 'x' . ($play['episode_number'] ?? '?')] = true;
                }
                $series[$key]['last'] = max($series[$key]['last'], substr((string) ($play['ended_at'] ?? ''), 0, 10));
            }
        }
        $part['movies'] = count(array_filter($movies, fn ($movie) => $movie['completed']));

        // Catalog details for what the page shows: the latest shows and movies.
        uasort($series, fn ($a, $b) => strcmp($b['last'], $a['last']));
        $n = 0;
        foreach ($series as $show) {
            $episodes = null;
            if ($n++ < 6 && ($episode = $this->silo()->item($show['episode_id'])) && ($whole = $this->silo()->item((string) ($episode['series_id'] ?? '')))) {
                $episodes = isset($whole['episode_count']) ? (int) $whole['episode_count'] : null;
                foreach ($whole['genres'] ?? [] as $genre) {
                    $part['genres'][(string) $genre] = ($part['genres'][(string) $genre] ?? 0) + $show['plays'];
                }
            }
            $part['shows'][] = ['title' => $show['title'], 'plays' => $show['plays'], 'watched' => count($show['episodes_seen']), 'episodes' => $episodes, 'last' => $show['last']];
        }
        foreach (array_slice($movies, 0, 15, true) as $id => $movie) {
            foreach ($this->silo()->item((string) $id)['genres'] ?? [] as $genre) {
                $part['genres'][(string) $genre] = ($part['genres'][(string) $genre] ?? 0) + $movie['plays'];
            }
        }

        return $part;
    }

    /** One play from Silo's playback history, as the page needs it. */
    private function siloPlay(array $play): array
    {
        $started = strtotime((string) ($play['started_at'] ?? '')) ?: 0;
        $ended = strtotime((string) ($play['ended_at'] ?? '')) ?: $started;
        $duration = (float) ($play['duration_seconds'] ?? 0);
        // played_seconds is real watching time, where Silo measured it; else the session's length.
        $seconds = !empty($play['measured']) && isset($play['played_seconds']) ? (float) $play['played_seconds'] : max(0, $ended - $started);
        if ($duration > 0) {
            $seconds = min($seconds, $duration);
        }
        $item = (string) ($play['media_item_id'] ?? '');

        return [
            // Silo gives no TMDB/TVDB IDs in its history: by name, so it joins the same title from Tracearr (TitleKey).
            'key' => ($play['series_title'] ?? '') !== '' ? TitleKey::of((string) $play['series_title'], null, [], 'show')
                : TitleKey::of((string) ($play['media_title'] ?? ''), null, [], ($play['media_type'] ?? '') === 'movie' ? 'movie' : ''),
            'title' => (string) ($play['media_title'] ?? ''),
            'show' => (string) ($play['series_title'] ?? ''),
            'season' => $play['season_number'] ?? null,
            'episode' => $play['episode_number'] ?? null,
            'year' => null,
            'type' => (string) ($play['media_type'] ?? ''),
            'server' => 'Silo',
            'started_at' => (string) ($play['started_at'] ?? ''),
            'percent' => !empty($play['completed']) ? 100 : ($duration > 0 ? (int) round(100 * min(1, (float) ($play['watched_seconds'] ?? 0) / $duration)) : null),
            'watched_ms' => (int) round(1000 * $seconds),
            'device' => trim((string) ($play['client_name'] ?? '')) ?: trim((string) ($play['device_platform'] ?? '')),
            'transcode' => isset($play['video_decision']) ? $play['video_decision'] === 'transcode' : null,
            // Served to the customer by number; "silo:" tells posterFor() where it lives.
            'poster_path' => $item !== '' ? 'silo:' . $item : '',
        ];
    }

    /** One play from Tracearr's history, as the page needs it. */
    private function play(array $play): array
    {
        return [
            // The show (an episode) or movie it is, by ID where there is one (TitleKey).
            'key' => TitleKey::ofPlay($play),
            'title' => (string) ($play['media_title'] ?? ''),
            'show' => (string) ($play['show_title'] ?? ''),
            'season' => $play['season_number'] ?? null,
            'episode' => $play['episode_number'] ?? null,
            'year' => $play['year'] ?? null,
            'type' => (string) ($play['media_type'] ?? ''),
            'server' => (string) ($play['server_name'] ?? ''),
            'started_at' => (string) ($play['started_at'] ?? ''),
            'percent' => isset($play['percent_complete']) ? (int) round((float) $play['percent_complete']) : null,
            'watched_ms' => (int) ($play['duration_ms'] ?? 0),
            'device' => trim((string) ($play['device'] ?? '')) ?: trim((string) ($play['player'] ?? '')) ?: trim((string) ($play['platform'] ?? '')),
            'transcode' => isset($play['is_transcode']) ? (bool) $play['is_transcode'] : null,
            // Tracearr 3.3: the profile (Silo, tofa) when it isn't the account's main one.
            'profile' => trim((string) ($play['profile'] ?? '')),
            // Tracearr's own proxy path; served to the customer by number.
            'poster_path' => self::isPosterPath((string) ($play['poster_url'] ?? '')) ? (string) $play['poster_url'] : '',
        ];
    }

    /**
     * Patterns in the latest plays: watch time per weekday and time of day
     * (in the shop's time zone), devices, direct play share and streaks.
     */
    public function insights(array $plays, ?int $today = null, ?array $daily = null): array
    {
        $weekdays = array_fill(1, 7, 0);
        $dayparts = ['night' => 0, 'morning' => 0, 'afternoon' => 0, 'evening' => 0];
        $devices = [];
        $days = [];
        $watchTimeByDay = [];
        $direct = 0;
        $known = 0;
        foreach ($plays as $play) {
            $ts = strtotime($play['started_at']);
            if ($ts === false) {
                continue;
            }
            // Every play counts in the patterns, a short one as a minute.
            $milliseconds = max(0, (int) ($play['watched_ms'] ?? 0));
            $minutes = max(1, intdiv($milliseconds, 60000));
            $weekdays[(int) date('N', $ts)] += $minutes;
            $hour = (int) date('G', $ts);
            $dayparts[$hour < 6 ? 'night' : ($hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening'))] += $minutes;
            if ($play['device'] !== '') {
                $devices[$play['device']] = ($devices[$play['device']] ?? 0) + 1;
            }
            if (($play['transcode'] ?? null) !== null) {
                $known++;
                $direct += $play['transcode'] ? 0 : 1;
            }
            $date = date('Y-m-d', $ts);
            $days[$date] = true;
            $watchTimeByDay[$date] = ($watchTimeByDay[$date] ?? 0) + $milliseconds;
        }
        arsort($devices);
        // The days the plays above cover.
        $playDays = array_keys($days);
        sort($playDays);

        // Streaks over calendar days with at least one play; with daily totals (Tautulli) over all of those days.
        $streakFrom = $playDays[0] ?? null;
        if ($daily) {
            foreach ($daily as $date => $count) {
                if ($count > 0) {
                    $days[$date] = true;
                }
            }
            $streakFrom = min(array_merge(array_keys($daily), $playDays));
        }
        $dates = array_keys($days);
        sort($dates);
        $longest = 0;
        $run = 0;
        $previous = null;
        foreach ($dates as $date) {
            $run = $previous !== null && strtotime($previous . ' +1 day') === strtotime($date) ? $run + 1 : 1;
            $longest = max($longest, $run);
            $previous = $date;
        }
        $today ??= time();
        $activity = [];
        $midnight = strtotime(date('Y-m-d', $today));
        for ($offset = 29; $offset >= 0; $offset--) {
            $date = date('Y-m-d', strtotime("-$offset days", $midnight));
            $activity[$date] = $watchTimeByDay[$date] ?? 0;
        }
        $current = 0;
        $day = isset($days[date('Y-m-d', $today)]) ? $today : strtotime('-1 day', $today);
        while (isset($days[date('Y-m-d', $day)])) {
            $current++;
            $day = strtotime('-1 day', $day);
        }

        // Who watches: profiles (Silo, tofa), only when one isn't the main one.
        $profiles = [];
        foreach ($plays as $play) {
            $profiles[(string) ($play['profile'] ?? '')] = ($profiles[(string) ($play['profile'] ?? '')] ?? 0) + 1;
        }
        arsort($profiles);
        if (count(array_filter(array_keys($profiles), fn ($p) => $p !== '')) === 0) {
            $profiles = [];
        }

        return [
            'activity' => $activity,
            'weekdays' => $weekdays,
            'dayparts' => $dayparts,
            'devices' => array_slice($devices, 0, 4, true),
            'profiles' => array_slice($profiles, 0, 6, true),
            'direct_share' => $known > 0 ? (int) round(100 * $direct / $known) : null,
            'longest_streak' => $longest,
            'current_streak' => $current,
            'sample' => count($plays),
            // The days behind them: the patterns from the plays above, the streaks from the plays or daily totals.
            'from' => $playDays[0] ?? null,
            'to' => $playDays ? end($playDays) : null,
            'streak_from' => $streakFrom,
        ];
    }

    /** The page body. Styled with the theme's colour variables, so it fits any theme, light or dark. */
    public function pageHtml(?array $stats, string $posterBase = '/stats/poster/', string $name = '', ?array $year = null,
        int $activityDays = 7, string $pageUrl = '/stats'): string
    {
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = '<div id="paywarr-stats" class="container mt-14 ps-personal"><style>' . $this->css()
            . file_get_contents(__DIR__ . '/resources/stats.css') . '</style>'
            . '<header class="ps-head ps-personal-head"><h1>' . $e(self::t('My stats')) . '</h1>'
            . ($name !== '' ? '<p class="ps-muted">' . $e(self::t('Hi :name, here is what you have been watching.', ['name' => $name])) . '</p>' : '')
            . '<p class="ps-small" style="margin-top:.4rem"><a style="font-weight:600;color:hsl(var(--color-primary));text-decoration:none" href="' . $e(rtrim($pageUrl, '/') . '/playback') . '">'
            . $e(self::t('Picture or sound not right? Check my playback')) . ' →</a></p>'
            . '</header>';
        if ($stats === null || ($stats['state'] ?? '') !== 'ok') {
            $message = match ($stats['state'] ?? null) {
                'no_access' => self::t('Your statistics appear here once you have created your user and started watching.'),
                'no_data' => self::t('Nothing watched yet. Your statistics appear here once you start watching.'),
                default => self::t('Your statistics can\'t be loaded right now. Please try again later.'),
            };

            return $html . '<p class="ps-card ps-note">' . $e($message) . '</p>' . ($year !== null && $year['plays'] > 0 ? $this->wrappedHtml($year) : '') . '</div>';
        }
        foreach ($stats['missing'] ?? [] as $gone) {
            $html .= '<p class="ps-card ps-note">' . $e($gone['at'] !== null
                ? self::t(':source can\'t be reached right now. Its numbers are from :time.', ['source' => $gone['source'], 'time' => date(self::t('M j, Y'), (int) $gone['at']) . ' ' . date('H:i', (int) $gone['at'])])
                : self::t(':source can\'t be reached right now, so its numbers are missing here.', ['source' => $gone['source']])) . '</p>';
        }
        if ($year !== null) {
            $html .= $this->wrappedHtml($year); // first, so "Your year, wrapped" lands on it
        }

        $poster = function (int $number, string $title, string $class, string $extra = '') use ($e, $posterBase, $stats): string {
            $letter = $e(mb_strtoupper(mb_substr(trim($title) ?: '?', 0, 1)));

            return '<span class="' . $class . '"><span class="ps-letter">' . $letter . '</span>'
                . ($number > 0 ? '<img loading="lazy" alt="" src="' . $e($this->posterSrc($posterBase, $stats, $number)) . '" onerror="this.remove()">' : '') . $extra . '</span>';
        };
        $bar = fn (float $share) => '<span class="ps-bar"><span style="width:' . max(2, min(100, (int) round($share * 100))) . '%"></span></span>';

        // Hero: all time
        $all = $stats['windows']['all_time'];
        $insights = $stats['insights'];
        $chips = [
            $all['plays'] === 1 ? self::t('1 play') : self::t(':count plays', ['count' => $all['plays']]),
            $stats['movies_watched'] === 1 ? self::t('1 movie') : self::t(':count movies', ['count' => $stats['movies_watched']]),
            $stats['episodes_watched'] === 1 ? self::t('1 episode') : self::t(':count episodes', ['count' => $stats['episodes_watched']]),
        ];
        if ($insights['longest_streak'] > 1) {
            $chips[] = self::t('Longest streak: :count days', ['count' => $insights['longest_streak']]);
        }
        $last = $stats['recent'][0] ?? null;
        $html .= '<section class="ps-hero">'
            . ($last && $last['poster'] > 0 ? '<img class="ps-hero-bg" alt="" src="' . $e($this->posterSrc($posterBase, $stats, $last['poster'])) . '" onerror="this.remove()">' : '')
            . '<div class="ps-hero-main"><div class="ps-label">' . $e(($stats['all_time'] ?? 'all') === 'year' ? self::t('Last 12 months') : self::t('All time')) . '</div>'
            . '<div class="ps-big">' . $e($this->duration($all['watch_time_ms'])) . '</div>'
            . ($all['watch_time_ms'] >= 86400000 ? '<div class="ps-muted">' . $e(self::t('That is :count days of watching', ['count' => number_format($all['watch_time_ms'] / 86400000, 1, self::t('.'), '')])) . '</div>' : '')
            . '<div class="ps-chips">' . implode('', array_map(fn ($c) => '<span class="ps-chip">' . $e($c) . '</span>', $chips)) . '</div>'
            . (!empty($stats['from_plays']) ? '<div class="ps-muted ps-tiny">' . $e(self::t('Some of these numbers are counted from your latest plays only.')) . '</div>' : '')
            . '</div>';
        if ($last) {
            $lastTitle = $last['show'] !== '' ? $last['show'] : $last['title'] . ($last['year'] ? ' (' . $last['year'] . ')' : '');
            $lastSub = $last['show'] !== '' ? ($last['season'] !== null && $last['episode'] !== null ? sprintf('S%02dE%02d', $last['season'], $last['episode']) . ' · ' : '') . $last['title'] : '';
            $when = ($ts = strtotime($last['started_at'])) ? date(self::t('M j, Y'), $ts) : '';
            $html .= '<div class="ps-spot">' . $poster($last['poster'], $lastTitle, 'ps-spot-cover')
                . '<div class="ps-grow"><div class="ps-label">' . $e(self::t('Last watched')) . '</div>'
                . '<div class="ps-title ps-clamp">' . $e($lastTitle) . '</div>'
                . ($lastSub !== '' ? '<div class="ps-muted ps-small ps-clip">' . $e($lastSub) . '</div>' : '')
                . '<div class="ps-muted ps-tiny">' . $e(implode(' · ', array_filter([$last['server'], $when]))) . '</div>'
                . ($last['percent'] !== null && $last['percent'] < 95 ? $bar($last['percent'] / 100) : '') . '</div></div>';
        }
        $html .= '</section>';

        if (!empty($insights['activity'])) {
            $html .= $this->activityHtml($insights['activity'], $activityDays, $pageUrl, $e);
        }

        // Periods
        $html .= '<div class="ps-periods">';
        foreach (['last_7' => [self::t('Last 7 days'), 7], 'last_30' => [self::t('Last 30 days'), 30]] as $key => [$label, $daysInPeriod]) {
            $window = $stats['windows'][$key];
            $html .= '<div class="ps-card"><div class="ps-label">' . $e($label) . '</div>'
                . '<div class="ps-value">' . $e($this->duration($window['watch_time_ms'])) . '</div>'
                . '<div class="ps-muted">' . $e($window['plays'] === 1 ? self::t('1 play') : self::t(':count plays', ['count' => $window['plays']]))
                . ($window['watch_time_ms'] >= $daysInPeriod * 60000 ? ' · ' . $e(self::t(':time a day', ['time' => $this->duration(intdiv($window['watch_time_ms'], $daysInPeriod))])) : '') . '</div></div>';
        }
        if ($insights['current_streak'] > 0) {
            $html .= '<div class="ps-card"><div class="ps-label">' . $e(self::t('Streak')) . '</div>'
                . '<div class="ps-value">' . $e($insights['current_streak'] === 1 ? self::t('1 day') : self::t(':count days', ['count' => $insights['current_streak']])) . '</div>'
                . '<div class="ps-muted">' . $e(self::t('in a row with something watched')) . '</div></div>';
        }
        $html .= '</div>';

        // Recently watched
        if ($stats['recent']) {
            $html .= '<h2 class="ps-h" style="display:flex;align-items:center">' . $this->icon('recently-watched') . $e(self::t('Recently watched'))
                . '<a class="ps-link" style="margin-left:auto;font-size:.85rem;font-weight:600;color:hsl(var(--color-primary));text-decoration:none" href="' . $e(rtrim($pageUrl, '/') . '/history') . '">' . $e(self::t('See all')) . ' →</a></h2><div class="ps-posters">';
            foreach ($stats['recent'] as $play) {
                $title = $play['show'] !== '' ? $play['show'] : $play['title'] . ($play['year'] ? ' (' . $play['year'] . ')' : '');
                $sub = $play['show'] !== ''
                    ? ($play['season'] !== null && $play['episode'] !== null ? sprintf('S%02dE%02d', $play['season'], $play['episode']) . ' · ' : '') . $play['title']
                    : $play['server'];
                $when = ($ts = strtotime($play['started_at'])) ? date(self::t('M j, Y'), $ts) : '';
                $html .= '<div class="ps-tile">' . $poster($play['poster'], $title, 'ps-cover',
                    $play['percent'] !== null && $play['percent'] < 95 ? '<span class="ps-progress"><span style="width:' . max(2, $play['percent']) . '%"></span></span>' : '')
                    . '<div class="ps-title ps-clip">' . $e($title) . '</div>'
                    . '<div class="ps-muted ps-small ps-clip">' . $e($sub) . '</div>'
                    . '<div class="ps-muted ps-tiny">' . $e($when) . '</div></div>';
            }
            $html .= '</div>';
        }

        // When you watch, genres, devices
        $html .= '<div class="ps-grid">';
        if (array_sum($insights['weekdays']) > 0) {
            $max = max($insights['weekdays']);
            $names = [1 => self::t('Monday'), 2 => self::t('Tuesday'), 3 => self::t('Wednesday'), 4 => self::t('Thursday'), 5 => self::t('Friday'), 6 => self::t('Saturday'), 7 => self::t('Sunday')];
            $html .= '<section class="ps-card"><h2>' . $this->icon('when-you-watch') . $e(self::t('When you watch')) . '</h2>'
                . (!empty($insights['from']) ? '<p class="ps-muted ps-tiny">' . $e($this->rangeText($insights['from'], $insights['to'])) . '</p>' : '')
                . '<div class="ps-week">';
            foreach ($insights['weekdays'] as $day => $minutes) {
                $html .= '<div class="ps-col" title="' . $e($this->duration($minutes * 60000)) . '"><span class="ps-colbar"><span style="height:' . max(3, (int) round(100 * $minutes / $max)) . '%"></span></span><span class="ps-tiny">' . $e(mb_substr($names[$day], 0, 3)) . '</span></div>';
            }
            $html .= '</div>';
            $parts = ['morning' => self::t('Morning'), 'afternoon' => self::t('Afternoon'), 'evening' => self::t('Evening'), 'night' => self::t('Night')];
            $total = max(1, array_sum($insights['dayparts']));
            foreach ($parts as $key => $label) {
                $html .= '<div class="ps-line"><span>' . $e($label) . '</span>' . $bar($insights['dayparts'][$key] / $total) . '<span class="ps-tiny">' . round(100 * $insights['dayparts'][$key] / $total) . '%</span></div>';
            }
            $html .= '<div class="ps-pair"><div><div class="ps-label">' . $e(self::t('Favourite day')) . '</div><div class="ps-title">' . $e($names[array_search($max, $insights['weekdays'], true)]) . '</div></div>'
                . '<div><div class="ps-label">' . $e(self::t('Favourite time')) . '</div><div class="ps-title">' . $e($parts[array_search(max($insights['dayparts']), $insights['dayparts'], true)]) . '</div></div></div>';
            $html .= '</section>';
        }
        if ($stats['genres'] || $insights['devices'] || !empty($insights['profiles'])) {
            $html .= '<section class="ps-card">';
            if ($stats['genres']) {
                $top = max($stats['genres']);
                $html .= '<h2>' . $this->icon('favourite-genres') . $e(self::t('Favourite genres')) . '</h2>';
                foreach ($stats['genres'] as $genre => $count) {
                    $html .= '<div class="ps-line"><span>' . $e($genre) . '</span>' . $bar($count / max(1, $top)) . '<span class="ps-tiny">' . $e($count) . '</span></div>';
                }
            }
            if ($insights['devices']) {
                $html .= '<h2>' . $this->icon('where-you-watch') . $e(self::t('Where you watch')) . '</h2>';
                $sum = array_sum($insights['devices']);
                foreach ($insights['devices'] as $device => $count) {
                    $html .= '<div class="ps-line"><span>' . $e($device) . '</span>' . $bar($count / max(1, $sum)) . '<span class="ps-tiny">' . round(100 * $count / max(1, $sum)) . '%</span></div>';
                }
                if ($insights['direct_share'] !== null) {
                    $html .= '<p class="ps-muted ps-small">' . $e(self::t(':percent% played directly, without converting', ['percent' => $insights['direct_share']])) . '</p>';
                }
            }
            if (!empty($insights['profiles'])) {
                $html .= '<h2>' . $this->icon('where-you-watch') . $e(self::t('Who watches')) . '</h2>';
                $sum = array_sum($insights['profiles']);
                foreach ($insights['profiles'] as $profile => $count) {
                    $html .= '<div class="ps-line"><span>' . $e($profile !== '' ? $profile : self::t('Main profile')) . '</span>' . $bar($count / max(1, $sum)) . '<span class="ps-tiny">' . round(100 * $count / max(1, $sum)) . '%</span></div>';
                }
            }
            $html .= '</section>';
        }
        $html .= '</div>';

        // Shows
        if ($stats['shows']) {
            $html .= '<h2 class="ps-h">' . $this->icon('your-shows') . $e(self::t('Your shows')) . '</h2><div class="ps-shows">';
            foreach ($stats['shows'] as $show) {
                $progress = $show['episodes'] ? min(1, $show['watched'] / $show['episodes']) : null;
                $html .= '<div class="ps-card ps-show">' . $poster($show['poster'], $show['title'], 'ps-thumb')
                    . '<div class="ps-grow"><div class="ps-title">' . $e($show['title']) . '</div>'
                    . '<div class="ps-muted ps-small">' . $e($progress !== null
                        ? self::t(':watched of :total episodes', ['watched' => $show['watched'], 'total' => $show['episodes']])
                        : ($show['watched'] === 1 ? self::t('1 episode') : self::t(':count episodes', ['count' => $show['watched']]))) . '</div>'
                    . ($progress !== null ? $bar($progress) : '') . '</div></div>';
            }
            $html .= '</div>';
        }

        if ($insights['sample'] > 0) {
            $foot = $insights['sample'] === 1 ? self::t('Patterns are based on your latest play.') : self::t('Patterns are based on your latest :count plays.', ['count' => $insights['sample']]);
            if (!empty($insights['from'])) {
                $foot = $insights['sample'] === 1
                    ? self::t('Patterns are based on your latest play, :range.', ['range' => $this->rangeText($insights['from'], $insights['to'])])
                    : self::t('Patterns are based on your latest :count plays, :range.', ['count' => $insights['sample'], 'range' => $this->rangeText($insights['from'], $insights['to'])]);
            }
            if (!empty($insights['streak_from']) && ($insights['longest_streak'] > 1 || $insights['current_streak'] > 0)) {
                $foot .= ' ' . self::t('Streaks count the days you watched since :date.', ['date' => date(self::t('M j, Y'), (int) strtotime($insights['streak_from']))]);
            }
            $html .= '<p class="ps-muted ps-tiny ps-foot">' . $e($foot) . '</p>';
        }

        return $html . '</div>';
    }

    /** "Mar 3 – Dec 5, 2026", or one date when both are the same day. */
    private function rangeText(string $from, ?string $to): string
    {
        $to ??= $from;
        $format = self::t('M j, Y');
        if ($from === $to) {
            return date($format, (int) strtotime($from));
        }

        return (substr($from, 0, 4) === substr($to, 0, 4) ? date(self::t('M j'), (int) strtotime($from)) : date($format, (int) strtotime($from)))
            . ' – ' . date($format, (int) strtotime($to));
    }

    /** Daily activity uses the same timestamp and history coverage as the viewing patterns. */
    private function activityHtml(array $daily, int $days, string $url, callable $e): string
    {
        $days = $days === 30 ? 30 : 7;
        $daily = array_slice($daily, -$days, preserve_keys: true);
        $max = max(1, max($daily));
        $html = '<section class="ps-card ps-activity" id="watching-activity"><header class="ps-activity-head"><div>'
            . '<h2>' . $this->icon('when-you-watch') . $e(self::t('Viewing activity')) . '</h2>'
            . '<p class="ps-muted ps-small">' . $e(self::t('Daily watch time from your recent playback history.')) . '</p></div>'
            . '<nav class="ps-switch" aria-label="' . $e(self::t('Activity period')) . '">';
        foreach ([7 => self::t('Last 7 days'), 30 => self::t('Last 30 days')] as $option => $label) {
            $html .= '<a' . ($option === $days ? ' aria-current="true"' : '') . ' href="'
                . $e($url . '?days=' . $option . '#watching-activity') . '">' . $e($label) . '</a>';
        }
        $html .= '</nav></header>';
        if ($max === 1 && array_sum($daily) === 0) {
            return $html . '<p class="ps-note ps-muted">' . $e(self::t('No recorded watch time in this period.')) . '</p></section>';
        }
        $html .= '<div class="ps-activity-chart" style="--ps-days:' . count($daily) . '" aria-hidden="true">';
        $table = '';
        foreach ($daily as $date => $milliseconds) {
            $dateLabel = date(self::t('M j, Y'), strtotime($date));
            $timeLabel = $this->duration($milliseconds);
            $height = $milliseconds > 0 ? max(2, (int) round(100 * $milliseconds / $max)) : 0;
            $html .= '<div class="ps-activity-day" title="' . $e($dateLabel . ' · ' . $timeLabel)
                . '"><span style="height:' . $height . '%"></span></div>';
            $table .= '<tr><th scope="row">' . $e($dateLabel) . '</th><td>' . $e($timeLabel) . '</td></tr>';
        }
        $dateStyle = self::t('M j');
        $html .= '</div><div class="ps-activity-axis ps-muted ps-small"><span>' . $e(date($dateStyle, strtotime(array_key_first($daily))))
            . '</span><span>' . $e(date($dateStyle, strtotime(array_key_last($daily)))) . '</span></div>';

        return $html . '<details class="ps-activity-details"><summary>' . $e(self::t('View by date')) . '</summary>'
            . '<table><thead><tr><th scope="col">' . $e(self::t('Date')) . '</th><th scope="col">' . $e(self::t('Watch time'))
            . '</th></tr></thead><tbody>' . $table . '</tbody></table></details></section>';
    }

    private function streamDiagnostics(array $stream, callable $escape): string
    {
        $details = [];
        foreach (['video' => self::t('Video'), 'audio' => self::t('Audio')] as $kind => $label) {
            if (!empty($stream['codecs'][$kind])) {
                $details[] = $label . ' ' . $stream['codecs'][$kind];
            }
        }
        if (!empty($stream['bitrate_kbps'])) {
            $details[] = number_format($stream['bitrate_kbps'] / 1000, 2, self::t('.'), self::t(',')) . ' Mbps';
        }
        foreach (['hw_decode' => self::t('Hardware decoding'), 'hw_encode' => self::t('Hardware encoding'), 'hw_accel' => self::t('Hardware acceleration')] as $key => $label) {
            if (!empty($stream[$key])) {
                $details[] = $label . ' ' . $stream[$key];
            }
        }
        $speed = $stream['speed'] ?? null;
        if ($speed !== null) {
            $details[] = self::t('Transcode speed') . ' ' . number_format($speed, 2, self::t('.'), self::t(',')) . '×';
        }

        $html = $details ? '<div class="ps-muted ps-tiny ps-gap">' . $escape(implode(' · ', $details)) . '</div>' : '';
        if (!empty($stream['transcode_reasons'])) {
            $html .= '<div class="ps-muted ps-tiny ps-gap">' . $escape(self::t('Transcode reasons') . ' · ' . implode(' · ', $stream['transcode_reasons'])) . '</div>';
        }
        if (!empty($stream['buffering'])) {
            $hint = $speed !== null && $speed < 1
                ? self::t('Transcoding is slower than real-time playback.')
                : self::t('The server reported buffering. The cause is unknown.');
            $html .= '<div class="ps-small ps-gap">' . $escape($hint) . '</div>';
        }

        return $html;
    }

    /** The administrators' overview page body. */
    public function adminHtml(?array $overview, string $posterBase = '/stats/admin/poster/', int $viewerId = 0): string
    {
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = '<div id="paywarr-stats" class="container mt-14"><style>' . $this->css() . $this->adminCss() . '</style>'
            . '<header class="ps-head"><h1>' . $e(self::t('Stats overview')) . '</h1>'
            . '<p class="ps-muted">' . $e(self::t('Everyone on your servers, from Silo and Tracearr, and your subscriptions in Paymenter. Only Paymenter staff can see this page.')) . '</p></header>';
        if ($overview === null) {
            return $html . '<p class="ps-card ps-note">' . $e(self::t('The overview can\'t be loaded right now. The reason is in Paymenter\'s log.')) . '</p></div>';
        }
        foreach ($overview['errors'] as $error) {
            $html .= '<p class="ps-card ps-note ps-warn">' . $e($error) . '</p>';
        }
        if (!empty($overview['incomplete'])) {
            $html .= '<p class="ps-card ps-note">' . $e($overview['incomplete']) . '</p>';
        }
        $poster = function (int $number, string $title, string $class) use ($e, $posterBase, $overview): string {
            return '<span class="' . $class . '"><span class="ps-letter">' . $e(mb_strtoupper(mb_substr(trim($title) ?: '?', 0, 1))) . '</span>'
                . ($number > 0 ? '<img loading="lazy" alt="" src="' . $e($this->posterSrc($posterBase, $overview, $number)) . '" onerror="this.remove()">' : '') . '</span>';
        };
        $bar = fn (float $share) => '<span class="ps-bar"><span style="width:' . max(2, min(100, (int) round($share * 100))) . '%"></span></span>';
        $customer = function (array $who) use ($e): string {
            if (!empty($who['unknown'])) {
                return '<div class="ps-title">' . $e($who['name']) . '</div><div class="ps-tiny"><span class="ps-badge ps-badge-warn">' . $e(self::t('No subscription')) . '</span></div>';
            }
            $status = $who['status'] === 'active' ? '<span class="ps-badge ps-badge-ok">' . $e(self::t('Active')) . '</span>' : '<span class="ps-badge ps-badge-warn">' . $e(self::t('Suspended')) . '</span>';

            return '<div class="ps-title">' . $e($who['name']) . '</div><div class="ps-tiny">' . $status . ' ' . $e(implode(', ', array_filter($who['products'])))
                . ($who['paid_until'] ? ' · ' . $e(self::t('until :date', ['date' => date(self::t('M j, Y'), strtotime($who['paid_until']))])) : '') . '</div>';
        };

        $business = $overview['business'] ?? null;
        $servers = $overview['servers'] ?? [];
        $section = fn (string $icon, string $title) => '<h2 class="ps-h">' . $this->icon($icon) . $e($title) . '</h2>';
        $cardsRow = function (array $cards, bool $editable = false) use ($e): string {
            $html = $editable ? '' : '<div class="ps-periods ps-four">';
            foreach ($cards as $key => [$label, $value, $note]) {
                $attributes = $editable ? ' data-widget="' . $e($key) . '" data-widget-size="small"' : '';
                $html .= '<div class="ps-card"' . $attributes . '><div class="ps-label">' . $e($label)
                    . '</div><div class="ps-value">' . $e($value) . '</div><div class="ps-muted ps-small">' . $e($note) . '</div>';
                if ($editable) {
                    $html .= '<div class="ps-widget-controls" data-widget-controls hidden><span draggable="true" data-drag-widget aria-hidden="true">⋮⋮</span>'
                        . '<button type="button" data-move-widget="earlier" aria-label="' . $e(self::t('Move :widget earlier', ['widget' => $label])) . '">↑</button>'
                        . '<button type="button" data-move-widget="later" aria-label="' . $e(self::t('Move :widget later', ['widget' => $label])) . '">↓</button>'
                        . '<select aria-label="' . $e(self::t('Width of :widget', ['widget' => $label])) . '">'
                        . '<option value="small">' . $e(self::t('Small')) . '</option><option value="wide">' . $e(self::t('Wide')) . '</option>'
                        . '<option value="full">' . $e(self::t('Full width')) . '</option></select></div>';
                }
                $html .= '</div>';
            }

            return $html . ($editable ? '' : '</div>');
        };
        // One colour per server, the same in every chart and list.
        $palette = ['hsl(var(--color-primary))', 'hsl(190 80% 55%)', 'hsl(40 95% 60%)', 'hsl(145 60% 50%)', 'hsl(330 75% 65%)', 'hsl(260 60% 70%)'];
        $colours = [];
        foreach ($servers as $i => $server) {
            $colours[$server['name']] = $palette[$i % count($palette)];
        }
        $colour = fn (string $name) => $colours[$name] ?? 'hsl(var(--color-base) / .5)';

        $html .= '<div class="ps-widget-toolbar" hidden><button type="button" data-edit-widgets aria-pressed="false">'
            . $e(self::t('Edit widgets')) . '</button><button type="button" data-reset-widgets hidden>'
            . $e(self::t('Reset widget layout')) . '</button></div><div class="ps-periods ps-four" data-stats-widgets="' . $viewerId . '">';

        // Business
        if ($business !== null) {
            $revenue = $business['revenue'] ? implode(' + ', array_map(fn ($amount, $currency) => $this->money($amount, $currency), $business['revenue'], array_keys($business['revenue']))) : $this->money(0, '');
            $unpaid = $business['unpaid'];
            $trials = $business['trials'];
            $html .= $cardsRow([
                'revenue' => [self::t('Monthly revenue'), $revenue, self::t('Active paid subscriptions, per month')],
                'paying' => [self::t('Paying customers'), (string) $business['paying'], ($business['growth']['new'] === 1 ? self::t('1 new subscription in 30 days') : self::t(':count new subscriptions in 30 days', ['count' => $business['growth']['new']]))],
                'trials' => [self::t('Trials running'), (string) $trials['running'], $trials['rate'] === null ? self::t('No trial has ended yet') : self::t(':rate% became paying (:converted of :total)', ['rate' => $trials['rate'], 'converted' => $trials['converted'], 'total' => $trials['converted'] + $trials['ended']])],
                'invoices' => [self::t('Unpaid invoices'), (string) $unpaid['count'], $unpaid['count'] === 0 ? self::t('All paid') : implode(' + ', array_map(fn ($amount, $currency) => $this->money($amount, $currency), $unpaid['amounts'], array_keys($unpaid['amounts']))) . ($unpaid['overdue'] ? ' · ' . self::t(':count overdue', ['count' => $unpaid['overdue']]) : '')],
            ], true);
        }

        // Watching
        $streams = $overview['streams'];
        $converting = count(array_filter($streams, fn ($s) => $s['transcode']));
        $plays = 0;
        foreach ($overview['days'] as $perServer) {
            $plays += array_sum($perServer);
        }
        $watch = array_sum(array_column($overview['people'], 'watch_ms'));
        $watching = count(array_filter($overview['people'], fn ($p) => empty($p['unknown']) && $p['plays'] > 0));
        $live = array_count_values(array_filter(array_column($streams, 'server')));
        uksort($live, fn ($a, $b) => [$live[$b], $a] <=> [$live[$a], $b]); // most first, then by name
        $perServer = implode(', ', array_map(fn ($name, $n) => $n . ' ' . $name, array_keys($live), $live));
        $html .= $cardsRow([
            'live' => [self::t('Streaming now'), (string) count($streams), implode(' · ', array_filter([$perServer, $converting ? self::t(':count converting', ['count' => $converting]) : '']))],
            'plays' => [self::t('Plays'), number_format($plays, 0, self::t('.'), self::t(',')), self::t('Last 30 days, everyone')],
            'watch-time' => [self::t('Watch time'), $this->duration($watch), self::t('Last 30 days, everyone')],
            'viewers' => [self::t('Customers watching'), $watching . ' / ' . $overview['paying'], self::t('of the active subscriptions, last 30 days')],
        ], true);

        $html .= '</div><script>' . file_get_contents(__DIR__ . '/resources/admin-widgets.js') . '</script>';

        // Subscriptions per server (Paymenter)
        if ($business !== null && $business['servers']) {
            $html .= $section('where-you-watch', self::t('Subscriptions per server')) . '<div class="ps-card ps-table ps-scroll"><table class="ps-tab"><thead><tr><th>' . $e(self::t('Server')) . '</th><th>' . $e(self::t('Active')) . '</th><th>' . $e(self::t('Trials')) . '</th><th>' . $e(self::t('Suspended')) . '</th><th>' . $e(self::t('Pending')) . '</th><th>' . $e(self::t('Cancelled')) . '</th><th>' . $e(self::t('Customers')) . '</th></tr></thead><tbody>';
            foreach ($business['servers'] as $row) {
                $html .= '<tr><td class="ps-title">' . $e($row['name']) . '</td><td>' . $row['active'] . '</td><td>' . $row['trials'] . '</td><td>' . $row['suspended'] . '</td><td>' . $row['pending'] . '</td><td>' . $row['cancelled'] . '</td><td>' . $row['customers'] . '</td></tr>';
            }
            $html .= '</tbody></table></div>';
        }

        // Media servers (Tracearr, Silo)
        if ($servers) {
            $html .= $section('now-playing', self::t('Media servers')) . '<div class="ps-card ps-table ps-scroll"><table class="ps-tab"><thead><tr><th>' . $e(self::t('Server')) . '</th><th>' . $e(self::t('Users')) . '</th><th>' . $e(self::t('Customers')) . '</th><th>' . $e(self::t('Streaming now')) . '</th><th>' . $e(self::t('Plays, 30 days')) . '</th><th>' . $e(self::t('Watch time, 30 days')) . '</th></tr></thead><tbody>';
            foreach ($servers as $row) {
                $state = $row['historical'] ? '<span class="ps-badge">' . $e(self::t('History only')) . '</span>'
                    : ($row['status'] === 'up' ? '<span class="ps-badge ps-badge-ok">' . $e(self::t('Online')) . '</span>' : ($row['status'] === 'down' ? '<span class="ps-badge ps-badge-warn">' . $e(self::t('Offline')) . '</span>' : ''));
                $html .= '<tr><td><span class="ps-dot" style="background:' . $colour($row['name']) . '"></span><span class="ps-title">' . $e($row['name']) . '</span> ' . $state . '</td><td>' . ($row['users'] ?? '–') . '</td><td>' . $row['customers'] . '</td><td>' . $row['streams'] . '</td><td>' . $row['plays'] . '</td><td>' . $e($this->duration($row['watch_ms'])) . '</td></tr>';
            }
            $html .= '</tbody></table></div><p class="ps-muted ps-tiny ps-gap">' . $e(self::t('A play counts once 2 minutes are watched. "History only": a server whose history was imported into Tracearr, without a live connection.')) . '</p>';
        }

        if ($business !== null) {
            // Growth and renewals
            $growth = $business['growth'];
            $html .= $section('when-you-watch', self::t('Last 30 days')) . $cardsRow([
                [self::t('New subscriptions'), (string) $growth['new'], self::t('Paid, last 30 days')],
                [self::t('New trials'), (string) $growth['new_trials'], self::t('Last 30 days')],
                [self::t('Cancelled'), (string) $growth['cancelled'], self::t('Paid, last 30 days')],
                [self::t('Renewing soon'), (string) count($business['renewals']), self::t('In the next 7 days')],
            ]);
            if ($business['renewals']) {
                $html .= '<div class="ps-card ps-table ps-gap">';
                foreach ($business['renewals'] as $row) {
                    $html .= '<div class="ps-row"><div class="ps-grow"><div class="ps-title">' . $e($row['name']) . '</div><div class="ps-tiny ps-muted">' . $e($row['product']) . '</div></div>'
                        . '<div class="ps-amount"><div class="ps-title">' . $e($this->money($row['amount'], $row['currency'])) . '</div><div class="ps-tiny ps-muted">' . $e(date(self::t('M j, Y'), $row['date'])) . '</div></div></div>';
                }
                $html .= '</div>';
            }

            // Revenue per product
            if ($business['products']) {
                $top = max(0.01, $business['products'][0]['monthly']);
                $html .= $section('favourite-genres', self::t('Revenue per product')) . '<div class="ps-card ps-table">';
                foreach ($business['products'] as $row) {
                    $html .= '<div class="ps-row"><div class="ps-grow"><div class="ps-title">' . $e($row['product']) . '</div><div class="ps-tiny ps-muted">' . $e($row['count'] === 1 ? self::t('1 subscription') : self::t(':count subscriptions', ['count' => $row['count']])) . '</div></div>'
                        . '<div class="ps-amount"><div class="ps-title">' . $e(self::t(':amount / month', ['amount' => $this->money($row['monthly'], $row['currency'])])) . '</div>' . $bar($row['monthly'] / $top) . '</div></div>';
                }
                $html .= '</div>';
            }

            // Customers
            $discord = $business['discord'];
            $requests = $business['requests'];
            $html .= $section('your-shows', self::t('Customers')) . $cardsRow(array_values(array_filter([
                [self::t('Not watching'), (string) count($business['idle']), self::t('Paying, nothing watched in 30 days')],
                [self::t('Discord connected'), $discord['connected'] . ' / ' . $business['paying'], self::t('of the paying customers')],
                [self::t('Left the Discord'), (string) count($discord['warned']), $discord['suspended'] ? self::t(':count suspended for it', ['count' => $discord['suspended']]) : self::t('Warned, not suspended yet')],
                $requests === null ? null : [self::t('Requests used'), (string) $requests['used'], self::t(':count with their limit used up', ['count' => count($requests['full'])])],
            ])));
            $people = function (array $rows, callable $right) use ($e): string {
                $html = '<div class="ps-card ps-table ps-gap">';
                foreach ($rows as $row) {
                    $html .= '<div class="ps-row"><div class="ps-grow"><div class="ps-title">' . $e($row['name']) . '</div><div class="ps-tiny ps-muted">' . $e($row['email']) . '</div></div><div class="ps-amount ps-tiny">' . $right($row) . '</div></div>';
                }

                return $html . '</div>';
            };
            if ($business['idle']) {
                $html .= '<h3 class="ps-sub">' . $e(self::t('Paying, nothing watched in 30 days')) . '</h3>' . $people($business['idle'], fn ($row) => $e(implode(', ', array_unique($row['products']))));
            }
            if ($discord['warned']) {
                $html .= '<h3 class="ps-sub">' . $e(self::t('Left the Discord')) . '</h3>' . $people($discord['warned'], fn ($row) => $e($row['product']) . '<br>' . $e(self::t('since :date', ['date' => date(self::t('M j, Y') . ' H:i', $row['since'])])));
            }
            if ($requests !== null && $requests['full']) {
                $html .= '<h3 class="ps-sub">' . $e(self::t('Request limit used up')) . '</h3>' . $people($requests['full'], fn ($row) => $e($row['label']) . '<br>' . $e($row['used'] . ' / ' . $row['limit']));
            }
        }

        // Now playing
        $html .= $section('now-playing', self::t('Streaming now'));
        if (!$streams) {
            $html .= '<p class="ps-card ps-note ps-muted">' . $e(self::t('Nobody is watching right now.')) . '</p>';
        } else {
            $html .= '<div class="ps-shows">';
            foreach ($streams as $stream) {
                $method = match ($stream['playback'] ?? ($stream['transcode'] ? 'transcode' : 'unknown')) {
                    'transcode' => '<span class="ps-badge ps-badge-warn">' . $e(self::t('Converting')) . '</span>',
                    'remux' => '<span class="ps-badge">' . $e(self::t('Remux')) . '</span>',
                    'stream' => '<span class="ps-badge">' . $e(self::t('Direct Stream')) . '</span>',
                    'direct' => '<span class="ps-badge ps-badge-ok">' . $e(self::t('Direct Play')) . '</span>',
                    default => '<span class="ps-badge">' . $e(self::t('Playback method unknown')) . '</span>',
                };
                $buffering = !empty($stream['buffering']);
                $html .= '<div class="ps-card ps-show ps-stream">' . ($stream['server'] !== '' ? '<span class="ps-server">' . $this->icon('where-you-watch') . $e($stream['server']) . '</span>' : '')
                    . $poster($stream['poster'], $stream['title'], 'ps-thumb')
                    . '<div class="ps-grow">' . $customer($stream['customer'])
                    . '<div class="ps-small ps-clip ps-gap">' . ($buffering ? '<span class="ps-badge ps-badge-warn">' . $e(self::t('Buffering')) . '</span> '
                        : ($stream['paused'] ? '<span class="ps-badge">' . $e(self::t('Paused')) . '</span> ' : '▶ ')) . $e($stream['title']) . '</div>'
                    . ($stream['sub'] !== '' ? '<div class="ps-muted ps-tiny ps-clip">' . $e($stream['sub']) . '</div>' : '')
                    . '<div class="ps-muted ps-tiny ps-clip">' . $method . ' ' . $e($stream['device']) . '</div>'
                    . $this->streamDiagnostics($stream, $e)
                    . ($stream['progress'] !== null ? $bar($stream['progress'] / 100) : '') . '</div></div>';
            }
            $html .= '</div>';
        }

        // Plays per day, per server
        $max = 1;
        $totals = [];
        foreach ($overview['days'] as $perServer) {
            $max = max($max, array_sum($perServer));
            foreach ($perServer as $name => $n) {
                $totals[$name] = ($totals[$name] ?? 0) + $n;
            }
        }
        $html .= $section('when-you-watch', self::t('Plays per day')) . '<div class="ps-card"><div class="ps-days">';
        foreach ($overview['days'] as $day => $perServer) {
            $sum = array_sum($perServer);
            $tip = date(self::t('M j, Y'), strtotime($day)) . ': ' . $sum . ($perServer ? ' (' . implode(', ', array_map(fn ($name, $n) => $n . ' ' . ($name !== '' ? $name : '?'), array_keys($perServer), $perServer)) . ')' : '');
            $html .= '<div class="ps-col" title="' . $e($tip) . '"><span class="ps-tiny ps-n">' . ($sum > 0 ? $sum : '&nbsp;') . '</span><span class="ps-colbar ps-stack">';
            foreach ($perServer as $name => $n) {
                $html .= '<span style="height:' . round(100 * $n / $max, 2) . '%;background:' . $colour((string) $name) . '"></span>';
            }
            $html .= '</span></div>';
        }
        // Three dates under the bars, so they never run into each other on a phone.
        $dates = array_keys($overview['days']);
        $html .= '</div><div class="ps-axis ps-tiny">';
        foreach ([$dates[0], $dates[intdiv(count($dates), 2)], end($dates)] as $day) {
            $html .= '<span>' . $e(date(self::t('j/n'), strtotime($day))) . '</span>';
        }
        $html .= '</div>';
        if ($totals) {
            arsort($totals);
            $html .= '<div class="ps-legend ps-small">';
            foreach ($totals as $name => $n) {
                $html .= '<span><span class="ps-dot" style="background:' . $colour((string) $name) . '"></span>' . $e(($name !== '' ? $name : '?') . ': ' . $n) . '</span>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';

        // Top titles, with who watched them and where
        if ($overview['titles']) {
            $html .= $section('favourite-genres', self::t('Most watched, last 30 days')) . '<div class="ps-posters">';
            foreach ($overview['titles'] as $n => $title) {
                $who = $title['viewers'] ?? [];
                $html .= '<div class="ps-tile">' . $poster($title['poster'], $title['title'], 'ps-cover') . '<span class="ps-rank">' . ($n + 1) . '</span>'
                    . '<div class="ps-title ps-clip">' . $e($title['title']) . '</div>'
                    . '<div class="ps-muted ps-small">' . $e($title['plays'] === 1 ? self::t('1 play') : self::t(':count plays', ['count' => $title['plays']])) . ' · ' . $e($this->duration($title['watch_ms'])) . '</div>'
                    . ($who ? '<div class="ps-muted ps-tiny ps-clip" title="' . $e(implode(', ', $who)) . '">' . $e(self::t('By :names', ['names' => implode(', ', array_slice($who, 0, 3)) . (count($who) > 3 ? ' +' . (count($who) - 3) : '')])) . '</div>' : '')
                    . (($title['servers'] ?? []) ? '<div class="ps-tiny ps-clip">' . implode(' ', array_map(fn ($name) => '<span class="ps-dot" style="background:' . $colour($name) . '"></span>' . $e($name), $title['servers'])) . '</div>' : '')
                    . '</div>';
            }
            $html .= '</div>';
        }

        // Most active: everyone on the servers
        if ($overview['people']) {
            $top = max(1, $overview['people'][0]['watch_ms']);
            $html .= $section('your-shows', self::t('Most active, last 30 days')) . '<div class="ps-card ps-table">';
            foreach (array_slice($overview['people'], 0, 25) as $person) {
                $html .= '<div class="ps-row"><div class="ps-grow">' . $customer($person) . '</div>'
                    . '<div class="ps-amount"><div class="ps-title">' . $e($this->duration($person['watch_ms'])) . '</div><div class="ps-tiny">'
                    . $e(($person['plays'] === 1 ? self::t('1 play') : self::t(':count plays', ['count' => $person['plays']])) . ' · ' . implode(', ', $person['servers'])) . '</div>'
                    . $bar($person['watch_ms'] / $top) . '</div></div>';
            }
            $html .= '</div>';
        }

        return $html . '<p class="ps-muted ps-tiny ps-foot">' . $e(self::t('Updated :time. Kept for a minute.', ['time' => date('H:i', $overview['at'])])) . '</p></div>';
    }

    private function adminCss(): string
    {
        return '#paywarr-stats .ps-four{grid-template-columns:repeat(2,minmax(0,1fr))}'
            . '#paywarr-stats .ps-four .ps-card{min-width:0;overflow-wrap:anywhere}'
            . '#paywarr-stats .ps-four [data-widget-size="wide"],#paywarr-stats .ps-four [data-widget-size="full"]{grid-column:span 2}'
            . '#paywarr-stats .ps-widget-toolbar,#paywarr-stats .ps-widget-controls{display:flex;align-items:center;gap:.45rem;flex-wrap:wrap;margin-top:.7rem}'
            . '#paywarr-stats [data-widget-controls][hidden],#paywarr-stats .ps-widget-toolbar[hidden],#paywarr-stats [data-reset-widgets][hidden]{display:none}'
            . '#paywarr-stats .ps-widget-toolbar button,#paywarr-stats .ps-widget-controls button,#paywarr-stats .ps-widget-controls select{border:1px solid hsl(var(--color-neutral));border-radius:.5rem;padding:.3rem .55rem;font-size:.8rem;background:hsl(var(--color-background));color:inherit}'
            . '#paywarr-stats .ps-widget-toolbar [aria-pressed="true"]{border-color:hsl(var(--color-primary))}'
            . '#paywarr-stats [data-drag-widget]{cursor:grab;padding:.2rem}'
            . '@media(max-width:350px){#paywarr-stats .ps-four{grid-template-columns:minmax(0,1fr)}#paywarr-stats .ps-four [data-widget]{grid-column:auto}}'
            . '@media(min-width:950px){#paywarr-stats .ps-four{grid-template-columns:repeat(4,minmax(0,1fr))}#paywarr-stats .ps-four [data-widget-size="full"]{grid-column:span 4}}'
            . '#paywarr-stats .ps-warn{border-color:hsl(var(--color-primary));margin-bottom:1rem}'
            . '#paywarr-stats .ps-badge{display:inline-block;padding:.05rem .45rem;border-radius:9999px;font-size:.7rem;font-weight:600;border:1px solid currentColor}'
            . '#paywarr-stats .ps-badge-ok{color:hsl(142 60% 50%)}#paywarr-stats .ps-badge-warn{color:hsl(var(--color-primary))}'
            . '#paywarr-stats .ps-gap{margin-top:.35rem}'
            . '#paywarr-stats .ps-stream{position:relative;padding-top:2.3rem}'
            . '#paywarr-stats .ps-server{position:absolute;top:.6rem;left:.8rem;right:.8rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.75rem;font-weight:700;letter-spacing:.02em;color:hsl(var(--color-primary))}'
            . '#paywarr-stats .ps-server .ps-ico{width:1em;height:1em;margin-right:.3rem}'
            . '#paywarr-stats .ps-days{display:flex;align-items:flex-end;gap:.25rem;height:9rem}'
            . '#paywarr-stats .ps-days .ps-col{min-width:0}#paywarr-stats .ps-days .ps-colbar{max-width:none}'
            . '#paywarr-stats .ps-axis{display:flex;justify-content:space-between;margin-top:.5rem}'
            . '#paywarr-stats .ps-rank{position:absolute;top:.4rem;left:.4rem;min-width:1.6rem;height:1.6rem;padding:0 .35rem;display:flex;align-items:center;justify-content:center;border-radius:9999px;font-weight:800;font-size:.8rem;background:hsl(var(--color-primary));color:hsl(var(--color-background))}'
            . '#paywarr-stats .ps-table{padding:.4rem 1.3rem}'
            . '#paywarr-stats .ps-row{display:flex;gap:1rem;align-items:center;padding:.8rem 0;border-bottom:1px solid hsl(var(--color-neutral))}'
            . '#paywarr-stats .ps-row:last-child{border-bottom:0}'
            . '#paywarr-stats .ps-amount{width:min(40%,14rem);text-align:right}#paywarr-stats .ps-amount .ps-bar{margin-top:.4rem}'
            . '#paywarr-stats .ps-scroll{overflow-x:auto}'
            . '#paywarr-stats .ps-tab{width:100%;border-collapse:collapse;font-size:.9rem}'
            . '#paywarr-stats .ps-tab th{text-align:left;font-size:.7rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;opacity:.6;padding:.7rem .6rem .5rem;white-space:nowrap}'
            . '#paywarr-stats .ps-tab td{padding:.65rem .6rem;border-top:1px solid hsl(var(--color-neutral));white-space:nowrap}'
            . '#paywarr-stats .ps-tab th:not(:first-child),#paywarr-stats .ps-tab td:not(:first-child){text-align:right}'
            . '#paywarr-stats .ps-dot{display:inline-block;width:.6rem;height:.6rem;border-radius:9999px;margin-right:.4rem;vertical-align:middle}'
            . '#paywarr-stats .ps-stack{display:flex;flex-direction:column-reverse;justify-content:flex-start;overflow:hidden}'
            . '#paywarr-stats .ps-stack>span{display:block;width:100%;flex:none}'
            . '#paywarr-stats .ps-stack>span{border-radius:0}#paywarr-stats .ps-n{font-weight:700;opacity:.75;line-height:1}'
            . '#paywarr-stats .ps-legend{display:flex;flex-wrap:wrap;gap:.4rem 1.2rem;margin-top:.8rem}'
            . '#paywarr-stats .ps-sub{margin:1.2rem 0 .2rem;font-size:.95rem;font-weight:700}';
    }

    /** A small line icon for a section heading, in the theme's text colour. */
    private function icon(string $name): string
    {
        $paths = [
            'now-playing' => '<circle cx="12" cy="12" r="9"/><path d="M10 8.5v7l6-3.5z"/>',
            'when-you-watch' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'favourite-genres' => '<path d="M3 12V4h8l10 10-8 8L3 12z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
            'where-you-watch' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
            'your-shows' => '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M8 2l4 4 4-4"/>',
            'recently-watched' => '<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/><path d="M12 8v4l3 2"/>',
        ];

        return '<svg class="ps-ico" viewBox="0 0 24 24" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
    }

    private function css(): string
    {
        return '#paywarr-stats{max-width:68rem;margin-left:auto;margin-right:auto;padding:0 1rem 3rem;color:hsl(var(--color-base))}'
            . '#paywarr-stats *{box-sizing:border-box}'
            . '#paywarr-stats h1{font-size:1.9rem;font-weight:800;margin:0}'
            . '#paywarr-stats h2{font-size:1rem;font-weight:700;margin:0 0 .9rem}'
            . '#paywarr-stats .ps-h{margin:2.25rem 0 1rem;font-size:1.15rem}'
            . '#paywarr-stats .ps-head{margin-bottom:1.5rem}'
            . '#paywarr-stats .ps-muted{color:hsl(var(--color-muted, var(--color-base)))}'
            . '#paywarr-stats .ps-small{font-size:.85rem}#paywarr-stats .ps-tiny{font-size:.75rem;color:hsl(var(--color-muted, var(--color-base)))}'
            . '#paywarr-stats .ps-card{background:hsl(var(--color-background-secondary));border:1px solid hsl(var(--color-neutral));border-radius:1rem;padding:1.15rem 1.3rem}'
            . '#paywarr-stats .ps-note{margin:0}'
            . '#paywarr-stats .ps-hero{position:relative;overflow:hidden;isolation:isolate;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,22rem);gap:1.5rem;align-items:center;'
            . 'border-radius:1.25rem;padding:1.6rem 1.75rem;border:1px solid hsl(var(--color-neutral));'
            . 'background:linear-gradient(135deg,hsl(var(--color-primary) / .22),hsl(var(--color-background-secondary)) 65%)}'
            . '#paywarr-stats .ps-hero-bg{position:absolute;inset:-3rem;width:calc(100% + 6rem);height:calc(100% + 6rem);object-fit:cover;filter:blur(40px) saturate(1.4);opacity:.35;z-index:-1}'
            . '#paywarr-stats .ps-hero::after{content:"";position:absolute;inset:0;z-index:-1;background:linear-gradient(90deg,hsl(var(--color-background-secondary) / .85),hsl(var(--color-background-secondary) / .35))}'
            . '#paywarr-stats .ps-spot{display:flex;gap:1rem;align-items:center;padding:.8rem;border-radius:1rem;background:hsl(var(--color-background) / .5);border:1px solid hsl(var(--color-neutral));backdrop-filter:blur(8px)}'
            . '#paywarr-stats .ps-spot .ps-bar{margin-top:.55rem}'
            . '#paywarr-stats .ps-spot-cover{position:relative;flex:none;display:block;width:4.6rem;aspect-ratio:2/3;overflow:hidden;border-radius:.6rem;box-shadow:0 8px 22px rgb(0 0 0 / .35);background:linear-gradient(160deg,hsl(var(--color-primary) / .35),hsl(var(--color-neutral)))}'
            . '#paywarr-stats .ps-spot-cover img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
            . '#paywarr-stats .ps-clamp{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}'
            . '#paywarr-stats .ps-ico{display:inline-block;width:1.15em;height:1.15em;margin-right:.45rem;vertical-align:-.2em;fill:none;stroke:hsl(var(--color-primary));stroke-width:2;stroke-linecap:round;stroke-linejoin:round}'
            . '#paywarr-stats .ps-label{font-size:.8rem;text-transform:uppercase;letter-spacing:.06em;color:hsl(var(--color-muted, var(--color-base)))}'
            . '#paywarr-stats .ps-big{font-size:clamp(2.2rem,6vw,3.4rem);font-weight:800;line-height:1.1;margin:.3rem 0}'
            . '#paywarr-stats .ps-value{font-size:1.55rem;font-weight:700;margin:.3rem 0}'
            . '#paywarr-stats .ps-chips{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:1rem}'
            . '#paywarr-stats .ps-chip{padding:.35rem .8rem;border-radius:9999px;font-size:.85rem;background:hsl(var(--color-background) / .55);border:1px solid hsl(var(--color-neutral))}'
            . '#paywarr-stats .ps-periods{display:grid;grid-template-columns:repeat(auto-fit,minmax(13rem,1fr));gap:1rem;margin-top:1rem}'
            . '#paywarr-stats .ps-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,20rem),1fr));gap:1rem;margin-top:1rem}'
            . '#paywarr-stats .ps-grid h2+*{margin-top:0}#paywarr-stats .ps-grid section h2:not(:first-child){margin-top:1.4rem}'
            . '#paywarr-stats .ps-week{display:flex;align-items:flex-end;gap:.5rem;height:8.5rem;margin-bottom:1.1rem}'
            . '#paywarr-stats .ps-col{flex:1;display:flex;flex-direction:column;align-items:center;gap:.35rem;height:100%}'
            . '#paywarr-stats .ps-colbar{flex:1;width:100%;max-width:2.4rem;display:flex;align-items:flex-end;border-radius:.5rem;background:hsl(var(--color-neutral) / .45)}'
            . '#paywarr-stats .ps-colbar span{display:block;width:100%;border-radius:.5rem;background:hsl(var(--color-primary))}'
            . '#paywarr-stats .ps-line{display:grid;grid-template-columns:minmax(5rem,9rem) 1fr 2.6rem;align-items:center;gap:.75rem;margin:.45rem 0;font-size:.9rem}'
            . '#paywarr-stats .ps-line>span:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
            . '#paywarr-stats .ps-line .ps-tiny{text-align:right}'
            . '#paywarr-stats .ps-bar{display:block;height:.5rem;border-radius:9999px;background:hsl(var(--color-neutral) / .55);overflow:hidden}'
            . '#paywarr-stats .ps-bar span{display:block;height:100%;border-radius:9999px;background:hsl(var(--color-primary))}'
            . '#paywarr-stats .ps-shows{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,19rem),1fr));gap:1rem}'
            . '#paywarr-stats .ps-show{display:flex;gap:1rem;align-items:center;padding:.8rem}'
            . '#paywarr-stats .ps-show .ps-bar{margin-top:.6rem}#paywarr-stats .ps-grow{flex:1;min-width:0}'
            . '#paywarr-stats .ps-title{font-weight:600}'
            . '#paywarr-stats .ps-thumb,#paywarr-stats .ps-cover{position:relative;display:block;overflow:hidden;border-radius:.6rem;background:linear-gradient(160deg,hsl(var(--color-primary) / .35),hsl(var(--color-neutral)))}'
            . '#paywarr-stats .ps-thumb{flex:none;width:3.6rem;aspect-ratio:2/3}'
            . '#paywarr-stats .ps-cover{width:100%;aspect-ratio:2/3;margin-bottom:.55rem;box-shadow:0 8px 22px rgb(0 0 0 / .25)}'
            . '#paywarr-stats .ps-thumb img,#paywarr-stats .ps-cover img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
            . '#paywarr-stats .ps-letter{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:1.6rem;font-weight:800;opacity:.6}'
            . '#paywarr-stats .ps-posters{display:grid;grid-template-columns:repeat(auto-fill,minmax(9.5rem,1fr));gap:1.1rem}'
            . '#paywarr-stats .ps-pair{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-top:1.2rem;padding-top:1rem;border-top:1px solid hsl(var(--color-neutral))}'
            . '#paywarr-stats .ps-tile{position:relative;min-width:0}'
            . '#paywarr-stats .ps-progress{position:absolute;left:0;right:0;bottom:0;display:block;height:.3rem;background:rgb(0 0 0 / .55)}'
            . '#paywarr-stats .ps-progress span{display:block;height:100%;background:hsl(var(--color-primary))}'
            . '#paywarr-stats .ps-clip{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
            . '#paywarr-stats .ps-foot{margin-top:2rem}'
            . '@media (max-width:760px){#paywarr-stats .ps-hero{grid-template-columns:1fr}}'
            . '@media (max-width:640px){#paywarr-stats .ps-posters{grid-template-columns:repeat(auto-fill,minmax(6.25rem,1fr));gap:.75rem}#paywarr-stats .ps-hero{padding:1.3rem}}';
    }

    /** "12 h 5 min", "45 min" (translated). */
    public function duration(int $milliseconds): string
    {
        $minutes = intdiv(max(0, $milliseconds), 60000);
        $hours = intdiv($minutes, 60);
        if ($milliseconds > 0 && $minutes === 0) {
            return self::t('Under 1 min');
        }

        return $hours > 0
            ? self::t(':hours h :minutes min', ['hours' => $hours, 'minutes' => $minutes % 60])
            : self::t(':minutes min', ['minutes' => $minutes]);
    }

    /** An amount with its currency code, e.g. "99.00 DKK". */
    public function money(float $amount, string $currency): string
    {
        return trim(number_format($amount, 2, self::t('.'), self::t(',')) . ' ' . $currency);
    }

    /** Tracearr, or Paywarr's Tautulli when Paywarr's "Watch data from" says Tautulli (and Stats has no Tracearr of its own). */
    private function client(): PlaySource
    {
        if ($this->watchKind() === 'tautulli') {
            $paywarr = self::paywarrTracearr();

            return $this->client ??= new TautulliClient((string) $paywarr['tautulli_url'], (string) $paywarr['tautulli_api_key']);
        }

        return $this->client ??= new TracearrClient((string) $this->config('tracearr_url'), (string) $this->config('tracearr_api_key'));
    }

    /** 'tracearr', 'tautulli', or null when neither is set up. */
    private function watchKind(): ?string
    {
        $own = trim((string) parent::config('tracearr_url')) !== '' && trim((string) parent::config('tracearr_api_key')) !== '';
        $paywarr = self::paywarrTracearr();
        if (!$own && ($paywarr['play_source'] ?? '') === 'tautulli') {
            return trim((string) ($paywarr['tautulli_url'] ?? '')) !== '' && trim((string) ($paywarr['tautulli_api_key'] ?? '')) !== '' ? 'tautulli' : null;
        }

        return $this->configured('tracearr') ? 'tracearr' : null;
    }

    /** "Tracearr" or "Tautulli": where plays are read, as the pages name it. */
    private function watchName(): string
    {
        return $this->watchKind() === 'tautulli' ? 'Tautulli' : 'Tracearr';
    }

    /** Whether plays can be read (Tracearr or Tautulli). */
    private function watchConfigured(): bool
    {
        return $this->watchKind() !== null;
    }

    /** A poster path Tracearr or Tautulli gave. */
    public static function isPosterPath(string $path): bool
    {
        return TracearrClient::isPosterPath($path) || TautulliClient::isPosterPath($path);
    }

    private function silo(): SiloClient
    {
        return $this->silo ??= new SiloClient((string) $this->config('silo_url'), (string) $this->config('silo_api_key'));
    }

    /** Whether the address and key of 'tracearr' or 'silo' are filled in. */
    private function configured(string $source): bool
    {
        return trim((string) $this->config($source . '_url')) !== '' && trim((string) $this->config($source . '_api_key')) !== '';
    }

    /**
     * Whether Tracearr watches a Silo server (Tracearr 3.3 and newer): then
     * Silo's plays come from Tracearr like the others', not from Silo itself
     * (or they would count twice). Kept an hour.
     */
    public function tracearrHasSilo(): bool
    {
        if ($this->watchKind() !== 'tracearr') {
            return false;
        }
        try {
            return (bool) \Illuminate\Support\Facades\Cache::remember('paywarr-stats:tracearr-silo', 3600, function () {
                foreach ($this->client()->servers() as $server) {
                    if (strtolower((string) ($server['server_type'] ?? $server['type'] ?? '')) === 'silo') {
                        return 1;
                    }
                }

                return 0;
            });
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Silo's own API for plays: set up, and Tracearr doesn't watch Silo. */
    private function siloDirect(): bool
    {
        return $this->configured('silo') && !$this->tracearrHasSilo();
    }

    /* ------------------------------------------------------------------
     | Translations: lang/<locale>.json, English otherwise (as in Paywarr)
     * ----------------------------------------------------------------- */

    /** @var array<string, array<string, string>> */
    private static array $translations = [];

    public static function t(string $text, array $replace = []): string
    {
        $locale = function_exists('app') ? (string) app()->getLocale() : 'en';
        foreach (array_unique([$locale, strtolower(strtok($locale, '_-') ?: $locale)]) as $candidate) {
            if (!preg_match('/^[A-Za-z_-]{2,10}$/', $candidate)) {
                continue;
            }
            if (!array_key_exists($candidate, self::$translations)) {
                $file = __DIR__ . '/lang/' . $candidate . '.json';
                $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                self::$translations[$candidate] = is_array($decoded) ? $decoded : [];
            }
            if (isset(self::$translations[$candidate][$text]) && self::$translations[$candidate][$text] !== '') {
                $text = (string) self::$translations[$candidate][$text];

                break;
            }
        }
        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':' . $name] = (string) $value;
        }

        return $pairs ? strtr($text, $pairs) : $text;
    }
}
