<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The customer's dashboard (/dashboard): their one home, also where the logo
 * and the home-screen app lead. What needs doing first (an unpaid invoice, a
 * trial that ends, a paused subscription), then Watch, the service status,
 * the movie night, the challenge, the friend pass and "Invite a friend".
 * What needs the media servers (posters, new episodes, requests, coming
 * soon, Paywarr Stats' card) is fetched after the page has shown
 * (/paywarr/dashboard/more), so the page never waits for them. Only the
 * customer's own things. Part of Wizarr (Paywarr).
 */
trait Dashboard
{
    /** The look in the Paywarr theme (.wh-v2); other themes get the cards' own styles. */
    private const DASHBOARD_CSS = '<style>.wh-v2 .pw-dash-card{border:1px solid hsl(var(--color-neutral));border-radius:22px!important;padding:22px 24px!important}'
        . '.wh-v2 .pw-dash-watch-card{background:radial-gradient(ellipse at 100% 0%,color-mix(in srgb,hsl(var(--color-primary)) 18%,hsl(var(--color-background-secondary))),hsl(var(--color-background-secondary)) 70%)}'
        . '.wh-v2 .pw-dash-shortcuts a{border:1px solid hsl(var(--color-neutral));transition:transform .15s,border-color .15s}'
        . '.wh-v2 .pw-dash-shortcuts a:hover,.wh-v2 .pw-dash-shortcuts a:focus-visible{border-color:hsl(var(--color-primary)/.6);transform:translateY(-2px)}'
        . '.pw-dash-watch:hover{filter:brightness(1.08)}'
        . '@media (prefers-reduced-motion:reduce){.wh-v2 .pw-dash-shortcuts a{transition:none}.wh-v2 .pw-dash-shortcuts a:hover{transform:none}}</style>';

    /** Shown in this request already: the Paywarr theme shows it at the top, other themes at the bottom. */
    private static bool $dashboardShown = false;

    /** Hooks "pages.dashboard.paywarr" (the Paywarr theme, at the top) and "pages.dashboard" (other themes). */
    public function renderDashboard(): array
    {
        if (self::$dashboardShown || !Auth::check()) {
            return [];
        }
        self::$dashboardShown = true;
        try {
            return ['view' => new HtmlString($this->dashboardHtml(Auth::user()))];
        } catch (Throwable $e) {
            Log::warning('Paywarr: the dashboard of user ' . Auth::id() . ' was not shown: ' . $e->getMessage());

            return $this->renderChecklist();
        }
    }

    /** GET /paywarr/me (and older links): the dashboard is the customer's home now. */
    public function hubPage()
    {
        return redirect()->to($this->hubUrl());
    }

    /** GET /paywarr/dashboard/more: the parts that ask the media servers, for the customer signed in only. */
    public function dashboardMore()
    {
        $user = Auth::user();
        try {
            $html = $this->dashboardMoreHtml($user);
        } catch (Throwable $e) {
            Log::info('Paywarr: the rest of the dashboard of user ' . $user->id . ' was not shown: ' . $e->getMessage());
            $html = '';
        }

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }

    /** The customer's Paywarr subscriptions (active and paused), oldest first. */
    private function dashboardServices($user): iterable
    {
        return Service::where('user_id', $user->id)->whereIn('status', ['active', 'suspended'])
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'Wizarr'))
            ->with(['product.server.settings', 'product.settings', 'properties', 'configs.configOption', 'configs.configValue'])->orderBy('id')->get();
    }

    public function dashboardHtml($user, ?int $now = null): string
    {
        $now ??= time();
        $e = fn ($v) => e((string) $v);
        $services = $this->dashboardServices($user);
        $subscribed = count($services) > 0;

        $actions = self::dashboardActions($user, $services, $this->dashboardInvoices($user), $now);
        if (($unseen = $this->unseenNewsFor($user)) > 0) {
            $actions[] = ['📰', $unseen === 1 ? self::t('1 piece of news since your last visit.') : self::t(':count pieces of news since your last visit.', ['count' => $unseen]),
                [self::t('See what\'s new'), $this->whatsNewUrl()], 'info'];
        }
        $html = self::DASHBOARD_CSS . $this->dashboardStaffBar($user) . $this->dashboardActionsHtml($actions);
        $html .= $this->renderChecklist()['view'] ?? '';

        if (!$subscribed) {
            // Before the first subscription: where to start.
            $start = '<p>' . $e(self::t('Pick a subscription and start watching within minutes. Your user, apps and guides are set up from here.')) . '</p>';
            $html .= '<div class="pw-dash-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:1rem;margin:1rem 0 2rem">'
                . $this->hubCard('🎬', self::t('Get started'), $start, [self::t('See the subscriptions'), url('/') . '#subscriptions', 'primary'], 2, '', 'pw-dash-start')
                . $this->dashboardCommunityCards($user)
                . $this->dashboardShortcuts($user) . '</div>';

            return '<div class="pw-dash">' . $html . '</div>';
        }

        $html .= '<div class="pw-dash-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:1rem;margin:1rem 0">'
            . $this->dashboardWatchCard($user, $services, $now)
            . $this->dashboardShortcuts($user)
            . $this->dashboardStatusCard($user)
            . $this->dashboardCommunityCards($user)
            . '</div>';

        // Posters, new episodes, requests, coming soon and stats: after the page has shown.
        $more = $this->routeOr('extensions.wizarr.dashboard.more', '/paywarr/dashboard/more');
        $html .= '<div id="pw-dash-more" class="pw-dash-more" data-src="' . $e($more) . '" aria-busy="true" style="margin-bottom:2rem">'
            . '<div class="pw-dash-loading" style="display:flex;gap:.8rem;overflow:hidden" aria-hidden="true">'
            . str_repeat('<div style="flex:0 0 8.5rem;aspect-ratio:2/3;border-radius:.8rem;background:rgba(127,127,127,.14)"></div>', 6) . '</div></div>'
            . '<script>(function(){var b=document.getElementById("pw-dash-more");if(!b||b.dataset.loaded)return;b.dataset.loaded="1";'
            . 'fetch(b.dataset.src,{credentials:"same-origin",headers:{Accept:"text/html"}}).then(function(r){return r.ok?r.text():"";})'
            . '.then(function(h){b.innerHTML=h;b.removeAttribute("aria-busy");}).catch(function(){b.innerHTML="";b.removeAttribute("aria-busy");});})();</script>';

        return '<div class="pw-dash">' . $html . '</div>';
    }

    /** What the dashboard needs the media servers for. */
    public function dashboardMoreHtml($user): string
    {
        $services = $this->dashboardServices($user);
        if (!count($services)) {
            return '';
        }
        $e = fn ($v) => e((string) $v);
        $targets = [];
        foreach ($services as $service) {
            if ($service->status === 'active' && $service->product) {
                try {
                    array_push($targets, ...$this->catalogTargets($service->product, ExtensionHelper::getServiceProperties($service)));
                } catch (Throwable) {
                    // Without that subscription's libraries.
                }
            }
        }
        try {
            $catalog = $this->catalogLibrariesForTargets($targets);
        } catch (Throwable) {
            $catalog = [];
        }
        try {
            $links = $this->navWatchLinks($user);
        } catch (Throwable) {
            $links = [];
        }

        $cards = '';
        try {
            $shows = $this->myNewEpisodes($user, $services);
            if ($shows) {
                $rows = '';
                foreach (array_slice($shows, 0, 6, true) as $show => $titles) {
                    $rows .= '<li style="display:flex;justify-content:space-between;gap:1rem;padding:.45rem 0;border-top:1px solid rgba(127,127,127,.2)"><span style="font-weight:600">' . $e($show) . '</span>'
                        . '<span style="opacity:.75;text-align:right">' . $e(count($titles) > 2 ? self::t(':n new episodes', ['n' => count($titles)]) : implode(', ', $titles)) . '</span></li>';
                }
                $cards .= $this->hubCard('🆕', self::t('New episodes of your shows'), '<ul>' . $rows . '</ul>', $links ? [$links[0]['label'], $links[0]['url']] : null);
            }
        } catch (Throwable $ex) {
            // Without the card.
        }
        $cards .= $this->dashboardRequestsCard($user);
        $libraryLine = self::libraryLine(self::libraryTotals($catalog));
        if ($libraryLine !== '') {
            $cards .= $this->hubCard('📚', self::t('On the server'), '<p>' . $e($libraryLine) . '</p>', $this->comingSoonConfigured() ? [self::t('Coming soon'), $this->comingUrl()] : null);
        }
        // Paywarr Stats (or another extension) adds its card here.
        $cards .= function_exists('hook') ? (string) hook('paywarr.dashboard.cards') : '';

        $html = $this->hubPosterRows($user, $links, $catalog, array_column($targets, 'type', 'connection'));
        if ($cards !== '') {
            $html .= '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:1rem;margin:1rem 0">' . $cards . '</div>';
        }

        return $html . $this->dashboardComingRow();
    }

    /**
     * What needs doing, most urgent first: [icon, text, button [label, url] or null, tone].
     * $invoices: the unpaid ones (id, number, total, due_at, url).
     */
    public static function dashboardActions($user, iterable $services, array $invoices, int $now): array
    {
        $actions = [];
        foreach ($invoices as $invoice) {
            $due = $invoice['due_at'] ?? null;
            $late = $due !== null && $due < $now - 86400;
            $actions[] = [$late ? '⚠️' : '🧾', ($late ? self::t('Invoice :number is overdue: :total.', ['number' => $invoice['number'], 'total' => $invoice['total']])
                : self::t('Invoice :number is waiting: :total, due :date.', ['number' => $invoice['number'], 'total' => $invoice['total'], 'date' => $due !== null ? date(self::t('M j'), $due) : '—'])),
                [self::t('Pay now'), $invoice['url']], $late ? 'danger' : 'warning'];
        }
        $first = null;
        foreach ($services as $service) {
            $name = (string) ($service->product->name ?? '');
            $created = strtotime((string) ($service->created_at ?? '')) ?: null;
            if ($created !== null && ($first === null || $created < $first)) {
                $first = $created;
            }
            if ($service->status === 'suspended') {
                $actions[] = ['⏸️', self::t(':name is paused or suspended.', ['name' => $name]), [self::t('See why'), self::serviceUrl($service)], 'warning'];

                continue;
            }
            $properties = [];
            foreach ($service->properties ?? [] as $property) {
                $properties[(string) $property->key] = (string) $property->value;
            }
            $ends = strtotime((string) ($properties[self::PROP_TRIAL_ENDS] ?? '')) ?: null;
            if ($ends !== null && $ends > $now && $ends - $now <= 3 * 86400 && empty($properties[self::PROP_TRIAL_ENDED]) && empty($properties[self::PROP_TRIAL_CONVERTED])) {
                $days = max(1, (int) ceil(($ends - $now) / 86400));
                $actions[] = ['⏳', $days === 1 ? self::t('Your trial of :name ends within a day.', ['name' => $name]) : self::t('Your trial of :name ends in :days days.', ['name' => $name, 'days' => $days]),
                    [self::t('Keep watching'), self::serviceUrl($service)], 'warning'];
            }
        }
        // A year (or more) with us today.
        if ($first !== null && date('m-d', $first) === date('m-d', $now) && ($years = (int) date('Y', $now) - (int) date('Y', $first)) >= 1) {
            $actions[] = ['🎉', $years === 1 ? self::t('One year with us today. Thank you for watching with us!') : self::t(':years years with us today. Thank you for watching with us!', ['years' => $years]), null, 'party'];
        }

        return $actions;
    }

    private static function serviceUrl($service): string
    {
        try {
            return route('services.show', $service);
        } catch (Throwable) {
            return url('/services/' . (int) $service->id);
        }
    }

    /** The customer's unpaid invoices, oldest due first (up to 3). */
    private function dashboardInvoices($user): array
    {
        $rows = [];
        try {
            foreach (Invoice::where('user_id', $user->id)->where('status', 'pending')->orderBy('due_at')->limit(3)->get() as $invoice) {
                $rows[] = ['number' => (string) ($invoice->number ?: $invoice->id), 'total' => (string) $invoice->formattedTotal,
                    'due_at' => $invoice->due_at ? $invoice->due_at->getTimestamp() : null, 'url' => route('invoices.show', $invoice)];
            }
        } catch (Throwable $e) {
            Log::info('Paywarr: the dashboard\'s invoices were not read: ' . $e->getMessage());
        }

        return $rows;
    }

    /** Staff (any admin role) get a way into admin at the top; customers never see it. */
    private function dashboardStaffBar($user): string
    {
        if (($user->role_id ?? null) === null) {
            return '';
        }
        $url = $this->routeOr('filament.admin.pages.dashboard', '/admin');

        return '<div class="bg-background-secondary pw-dash-staff" style="display:flex;gap:.8rem;align-items:center;flex-wrap:wrap;border-radius:1rem;padding:.6rem 1rem;margin:1rem 0;border:1px dashed hsl(var(--color-neutral))">'
            . '<span aria-hidden="true">🛠️</span><span style="flex:1 1 12rem;opacity:.85">' . e(self::t('Only staff see this.')) . '</span>'
            . '<a href="' . e($url) . '" class="bg-primary text-white font-semibold rounded-lg px-4 py-2">' . e(self::t('Open admin')) . '</a></div>';
    }

    private function dashboardActionsHtml(array $actions): string
    {
        if (!$actions) {
            return '';
        }
        $e = fn ($v) => e((string) $v);
        $colours = ['danger' => 'rgba(239,68,68,.55)', 'warning' => 'rgba(245,158,11,.5)', 'party' => 'rgba(219,39,119,.5)'];
        $html = '<div class="pw-dash-actions" role="status" style="display:grid;gap:.6rem;margin:1rem 0">';
        foreach ($actions as [$icon, $text, $button, $tone]) {
            $html .= '<div class="bg-background-secondary pw-dash-action pw-dash-' . $e($tone) . '" style="display:flex;gap:.8rem;align-items:center;flex-wrap:wrap;border-radius:1rem;padding:.8rem 1rem;border:1px solid ' . ($colours[$tone] ?? 'rgba(127,127,127,.3)') . '">'
                . '<span aria-hidden="true" style="font-size:1.3rem">' . $icon . '</span><span style="flex:1 1 14rem;font-weight:600">' . $e($text) . '</span>'
                . ($button ? '<a href="' . $e($button[1]) . '" class="bg-primary text-white font-semibold rounded-lg px-4 py-2">' . $e($button[0]) . '</a>' : '') . '</div>';
        }

        return $html . '</div>';
    }

    /** Watch: big buttons per media server, users still to create, and when each subscription renews. */
    private function dashboardWatchCard($user, iterable $services, int $now): string
    {
        $e = fn ($v) => e((string) $v);
        $body = '';
        try {
            $invites = $this->navInviteLinks($user);
        } catch (Throwable) {
            $invites = [];
        }
        try {
            $links = $this->navWatchLinks($user);
        } catch (Throwable) {
            $links = [];
        }
        if ($links) {
            $dot = $this->navStatusDot($user);
            $body .= '<div style="display:flex;gap:.6rem;flex-wrap:wrap">' . implode('', array_map(fn ($l) => '<a href="' . $e($l['url']) . '" target="_blank" rel="noopener" class="bg-primary text-white font-semibold rounded-lg px-4 py-3 pw-dash-watch" style="flex:1 1 11rem;text-align:center;font-size:1.05rem">▶ ' . $e($l['label']) . '</a>', $links)) . '</div>'
                . '<p style="opacity:.75;font-size:.9rem;margin-top:.4rem">' . $dot . ' ' . $e($dot === '🟢' ? self::t('Everything is running.') : self::t('See the service status below.')) . '</p>';
        }
        if ($invites) {
            $body .= '<p style="font-weight:600;margin-top:.6rem">' . $e(self::t('Create your user to start watching:')) . '</p><div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.4rem">'
                . implode('', array_map(fn ($i) => '<a href="' . $e($i['url']) . '" class="' . ($links ? 'border border-neutral' : 'bg-primary text-white') . ' font-semibold rounded-lg px-4 py-2">✨ ' . $e($i['label']) . (!empty($i['product']) ? ' · ' . $e($i['product']) : '') . '</a>', $invites)) . '</div>';
        }
        if (!$links && !$invites) {
            $body .= '<p>' . $e(self::t('Your access is being prepared, or your user isn\'t created yet. Open your subscription to see how far it is.')) . '</p>';
        }
        $rows = '';
        foreach ($services as $service) {
            $expires = $this->timestampOf($service->expires_at ?? null);
            $rows .= '<a href="' . $e(self::serviceUrl($service)) . '" style="display:flex;justify-content:space-between;gap:1rem;padding:.5rem 0;border-top:1px solid rgba(127,127,127,.2)">'
                . '<span style="font-weight:600">' . $e($service->product->name ?? '') . '</span><span style="opacity:.75;text-align:right">'
                . $e($service->status === 'suspended' ? self::t('Paused or suspended') : ($expires ? self::t('Renews :date', ['date' => date(self::t('M j, Y'), $expires)]) : self::t('Active'))) . '</span></a>';
        }

        return $this->hubCard('🎬', self::t('Watch'), $body . '<div style="margin-top:.8rem">' . $rows . '</div>', null, 2, '', 'pw-dash-watch-card');
    }

    private function dashboardStatusCard($user): string
    {
        $e = fn ($v) => e((string) $v);
        try {
            $notices = $this->noticesFor($user);
        } catch (Throwable) {
            $notices = [];
        }
        if (!$notices) {
            return ''; // the Watch card says everything is running
        }
        $status = implode('', array_map(fn ($n) => '<p><strong>' . $e($n['title']) . '</strong><br><span style="opacity:.85">' . $e(mb_substr($n['text'], 0, 160)) . '</span></p>', array_slice($notices, 0, 2)));

        return $this->hubCard('⚠️', self::t('Service status'), $status, [self::t('Status'), $this->statusPageUrl()], 1, 'rgba(239,68,68,.5)');
    }

    /** Movie night, challenge, friend pass, invite a friend, yearly: only what is switched on and open to the customer. */
    private function dashboardCommunityCards($user): string
    {
        $e = fn ($v) => e((string) $v);
        $cards = '';
        try {
            $party = array_values(self::watchPartiesFor($this->partyProductIds($user)))[0] ?? null;
            if ($party) {
                $going = isset($party['going'][$user->id]);
                $cards .= $this->hubCard('🍿', self::t('Movie night: :title', ['title' => $party['title']]),
                    '<p>' . $e(date(self::t('M j, H:i'), $party['at'])) . ' · ' . $e(count($party['going']) === 1 ? self::t('1 is coming') : self::t(':count are coming', ['count' => count($party['going'])])) . '</p>'
                    . ($going ? '<p style="font-weight:600">' . $e(self::t('You\'re coming')) . '</p>' : ''),
                    [$going ? self::t('Open movie night') : self::t('I\'m coming'), $this->partyUrl(), $going ? '' : 'primary'], 1, 'rgba(219,39,119,.45)');
            }
        } catch (Throwable) {
            // Without the card.
        }
        try {
            $challenge = array_values(array_filter(self::visibleChallenges(), fn ($c) => self::challengeStatus($c) === 'running'))[0] ?? null;
            if ($challenge) {
                $mine = (float) ($challenge['progress'][$user->id] ?? 0);
                $pct = min(100, (int) round($mine / max(1, $challenge['goal']) * 100));
                $cards .= $this->hubCard('🏆', $challenge['title'],
                    '<p>' . $e($this->challengeGoalText($challenge)) . '</p><div style="display:flex;justify-content:space-between;font-weight:600;margin-top:.4rem"><span>' . $e(self::t('You: :value of :goal', ['value' => $mine, 'goal' => $challenge['goal']])) . '</span><span>' . $pct . '%</span></div>'
                    . '<div role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pct . '" style="height:.55rem;border-radius:1rem;background:rgba(127,127,127,.25);margin-top:.3rem;overflow:hidden"><div style="height:100%;width:' . $pct . '%;background:linear-gradient(90deg,#2563eb,#0891b2)"></div></div>',
                    [self::t('See the challenge'), $this->challengeUrl()], 1, 'rgba(124,58,237,.45)');
            }
        } catch (Throwable) {
            // Without the card.
        }
        try {
            if ($this->passOn() && $this->passService($user)) {
                $next = self::nextPassAt((int) $user->id);
                $cards .= $this->hubCard('🎟️', self::t('Friend pass'), '<p>' . $e($next === null ? self::t('Give a friend a free week on our media server, once a month.') : self::t('You can give the next pass on :date.', ['date' => date(self::t('M j, Y'), $next)])) . '</p>',
                    [$next === null ? self::t('Give a week') : self::t('Your passes'), $this->passUrl()]);
            }
        } catch (Throwable) {
            // Without the card.
        }
        try {
            if ($this->canRefer($user)) {
                $ext = $this->anyServer('referral_percent');
                $months = max(1, (int) ($ext->config('referral_reward_months') ?: 1));
                $cards .= $this->hubCard('🎁', self::t('Invite a friend'), '<p>' . $e(self::t('Give a friend :percent% off their first month. When they have paid, you get :months for free.', ['percent' => (int) $ext->config('referral_percent'),
                    'months' => $months === 1 ? self::t('1 month') : self::t(':count months', ['count' => $months])])) . '</p>'
                    . '<p style="font-size:1.3rem;font-weight:800;letter-spacing:.06em;margin-top:.3rem">' . $e($ext->referralCode($user)) . '</p>',
                    [self::t('Send it by email'), $this->routeOr('extensions.wizarr.invite', '/paywarr/invite')]);
            }
        } catch (Throwable) {
            // Without the card.
        }
        try {
            $best = 0;
            foreach ($this->yearlyChoices($user) as $choice) {
                $best = max($best, (int) ($choice['offer']['percent'] ?? 0));
            }
            if ($best > 0) {
                $cards .= $this->hubCard('💰', self::t('Save :percent% with yearly', ['percent' => $best]), '<p>' . $e(self::t('Pay for a year at a time from your next renewal, and pay less.')) . '</p>',
                    [self::t('See the price'), $this->routeOr('extensions.wizarr.yearly', '/paywarr/yearly')]);
            }
        } catch (Throwable) {
            // Without the card.
        }

        return $cards;
    }

    private function dashboardShortcuts($user): string
    {
        $e = fn ($v) => e((string) $v);
        $shortcuts = [];
        if ($this->requestKinds($user) !== []) {
            $shortcuts[] = ['🔎', self::t('Requests'), $this->routeOr('extensions.wizarr.requests', '/paywarr/requests')];
        }
        try {
            $shortcuts[] = ['📊', self::t('My stats'), route('extensions.paywarr-stats')];
        } catch (Throwable) {
            // Paywarr Stats isn't installed.
        }
        $shortcuts[] = ['❓', self::t('Help'), $this->routeOr('extensions.wizarr.help', '/paywarr/help')];
        $shortcuts[] = ['📱', self::t('My devices'), $this->routeOr('extensions.wizarr.devices', '/paywarr/devices')];
        if (Cache::remember('wizarr:can-report:' . $user->id, 300, fn () => $this->reportSources($user) !== [])) {
            $shortcuts[] = ['🛠️', self::t('Report a problem'), $this->routeOr('extensions.wizarr.report', '/paywarr/report')];
        }
        if ($this->discordConfigured()) {
            $shortcuts[] = ['💬', 'Discord', $this->routeOr('extensions.wizarr.discord', '/paywarr/discord')];
        }

        return '<nav aria-label="' . $e(self::t('Quick links')) . '" class="pw-dash-shortcuts" style="grid-column:1/-1;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:.7rem">'
            . implode('', array_map(fn ($s) => '<a href="' . $e($s[2]) . '" class="bg-background-secondary" style="border-radius:1rem;padding:.9rem 1rem;display:flex;gap:.6rem;align-items:center;font-weight:600"><span aria-hidden="true" style="font-size:1.3rem">' . $s[0] . '</span>' . $e($s[1]) . '</a>', $shortcuts))
            . '</nav>';
    }

    /** The customer's latest requests and what is left, from Seerr or Silo (each library once). */
    private function dashboardRequestsCard($user): string
    {
        if ($this->requestKinds($user) === []) {
            return '';
        }
        $e = fn ($v) => e((string) $v);
        $mine = [];
        $left = [];
        try {
            foreach (array_slice($this->requestsSources($user), 0, 3) as $source) {
                $data = Cache::remember('paywarr:dash:requests:' . $user->id . ':' . $source['key'], 300, fn () => array_intersect_key($this->requestsData($source, '', null, 'mine'), ['mine' => 1, 'quota' => 1]));
                array_push($mine, ...array_slice((array) ($data['mine'] ?? []), 0, 4));
                foreach (self::requestsLeftTexts($data['quota'] ?? null) as $text) {
                    $left[$text] = true;
                }
            }
        } catch (Throwable $ex) {
            return '';
        }
        $statusText = fn (string $s) => match ($s) {
            'available' => '✅ ' . self::t('Ready to watch'),
            'partial' => '🟡 ' . self::t('Partly ready'),
            'processing', 'approved' => '⏳ ' . self::t('On its way'),
            'declined' => '✖ ' . self::t('Declined'),
            'failed' => '✖ ' . self::t('Could not be added'),
            default => '🕓 ' . self::t('Waiting for approval'),
        };
        $rows = '';
        foreach (array_slice($mine, 0, 4) as $request) {
            $rows .= '<li style="display:flex;justify-content:space-between;gap:1rem;padding:.45rem 0;border-top:1px solid rgba(127,127,127,.2)"><span style="font-weight:600">' . $e($request['title'] ?? '') . ($request['year'] ?? null ? ' <span style="opacity:.6">(' . (int) $request['year'] . ')</span>' : '') . '</span>'
                . '<span style="opacity:.8;text-align:right;white-space:nowrap">' . $e($statusText((string) ($request['status'] ?? ''))) . '</span></li>';
        }
        $body = $rows !== '' ? '<ul>' . $rows . '</ul>' : '<p>' . $e(self::t('Missing a movie or a show? Ask for it, and follow it here.')) . '</p>';
        if ($left) {
            $body .= '<p style="opacity:.75;font-size:.9rem;margin-top:.5rem">' . $e(implode(' · ', array_keys($left))) . '</p>';
        }

        return $this->hubCard('🔎', self::t('Your requests'), $body, [self::t('Open Requests'), $this->routeOr('extensions.wizarr.requests', '/paywarr/requests')]);
    }

    /** "Movie requests left: 2", per part of a quota; "Unlimited requests". */
    public static function requestsLeftTexts(?array $quota): array
    {
        if (!$quota) {
            return [];
        }
        if (!empty($quota['unlimited'])) {
            return [self::t('Unlimited requests')];
        }
        $texts = [];
        foreach ($quota['parts'] ?? [] as $part) {
            if (!isset($part['remaining'])) {
                continue;
            }
            $n = (int) $part['remaining'];
            $texts[] = match ($part['label'] ?? '') {
                'movies' => self::t('Movie requests left: :n', ['n' => $n]),
                'tv' => self::t('Show requests left: :n', ['n' => $n]),
                default => self::t('Requests left: :n', ['n' => $n]),
            };
        }

        return $texts;
    }

    /** The next two weeks from Sonarr and Radarr, as a row of posters. */
    private function dashboardComingRow(): string
    {
        try {
            if (!$this->comingSoonConfigured()) {
                return '';
            }
            $items = array_values(array_filter($this->comingSoon(30), fn ($i) => $i['poster'] !== '' && $i['at'] < time() + 14 * 86400));
        } catch (Throwable) {
            return '';
        }
        if (!$items) {
            return '';
        }
        $cards = '';
        foreach (array_slice($items, 0, 16) as $item) {
            $cards .= '<div style="flex:0 0 8.5rem;scroll-snap-align:start"><img src="' . e($item['poster']) . '" alt="' . e($item['title'] ?? '') . '" loading="lazy" referrerpolicy="no-referrer" onerror="this.parentNode.remove()" style="width:100%;aspect-ratio:2/3;object-fit:cover;border-radius:.8rem;background:rgba(127,127,127,.18)">'
                . '<div style="font-size:.85rem;opacity:.8;margin-top:.3rem">' . e(date(self::t('M j'), $item['at'])) . '</div></div>';
        }

        return '<section style="margin:1.5rem 0"><div style="display:flex;justify-content:space-between;align-items:flex-end;gap:1rem;margin-bottom:.7rem"><h2 style="font-size:1.2rem;font-weight:700">📅 ' . e(self::t('Coming soon')) . '</h2>'
            . '<a href="' . e($this->comingUrl()) . '" style="font-weight:600;opacity:.85">' . e(self::t('See the calendar')) . ' ↗</a></div>'
            . '<div style="display:flex;gap:.8rem;overflow-x:auto;scroll-snap-type:x mandatory;padding-bottom:.6rem">' . $cards . '</div></section>';
    }

    /** New episodes (the last 7 days) of the shows the customer's users watched (the last 90 days): show => episode titles. */
    private function myNewEpisodes($user, iterable $services): array
    {
        return Cache::remember('paywarr:dash:episodes:' . $user->id, 1800, function () use ($user, $services) {
            $source = $this->playSource();
            if ($source === null) {
                return [];
            }
            $owners = [];
            foreach ($services as $service) {
                foreach ($this->streamAccounts(ExtensionHelper::getServiceProperties($service)) as $account) {
                    $owners[$account] = (int) $user->id;
                }
            }
            if (!$owners) {
                return [];
            }
            $episodes = Cache::remember('paywarr:dash:new-episodes', 1800, fn () => $source->recentlyAddedEpisodes(time() - 7 * 86400, 1000));
            $plays = Cache::remember('paywarr:recs:v2:plays', 6 * 3600, fn () => $source->history(time() - 90 * 86400, 20000));

            return self::newEpisodesFor($episodes, $plays, $owners)[(int) $user->id] ?? [];
        });
    }
}
