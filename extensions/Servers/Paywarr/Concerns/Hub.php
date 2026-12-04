<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * "My <site name>" (/paywarr/me): everything Paywarr offers the customer on one
 * page, as cards: where to watch, their subscriptions, the service status,
 * the movie night, the challenge, the friend pass, "Invite a friend" and the
 * links to Requests, stats, help and Report a problem. Keeps the menu short.
 * Part of Wizarr (Paywarr).
 */
trait Hub
{
    private function siteName(): string
    {
        return (string) ((function_exists('config') ? (config('settings.company_name') ?: config('app.name')) : '') ?: 'Paywarr');
    }

    private function hubUrl(): string
    {
        try {
            return route('extensions.wizarr.hub');
        } catch (Throwable $e) {
            return url('/paywarr/me');
        }
    }

    /** A card: a title (with an emoji), its body, an optional button [label, url] and how wide (2: both columns). */
    private function hubCard(string $icon, string $title, string $body, ?array $button = null, int $span = 1, string $accent = ''): string
    {
        return '<section class="bg-background-secondary wh-card" style="border-radius:1.1rem;padding:1.2rem 1.3rem;display:flex;flex-direction:column;gap:.6rem;'
            . ($span > 1 ? 'grid-column:1/-1;' : '') . ($accent !== '' ? 'border:1px solid ' . $accent . ';' : '') . '">'
            . '<h2 style="font-size:1.05rem;font-weight:700;display:flex;gap:.5rem;align-items:center;margin:0"><span aria-hidden="true">' . $icon . '</span>' . e($title) . '</h2>'
            . '<div style="opacity:.9;flex:1">' . $body . '</div>'
            . ($button ? '<a href="' . e($button[1]) . '" class="' . (($button[2] ?? '') === 'primary' ? 'bg-primary text-white' : 'border border-neutral') . ' font-semibold rounded-lg px-4 py-2" style="align-self:flex-start;text-align:center">' . e($button[0]) . '</a>' : '')
            . '</section>';
    }

    /** GET /paywarr/me */
    public function hubPage()
    {
        $user = Auth::user();
        $e = fn ($v) => e((string) $v);
        $access = '';

        // Put pending setup beside the watch links, including when another subscription is already ready.
        $invites = $this->navInviteLinks($user);
        if ($invites) {
            $inviteLinks = '<ul style="display:grid;gap:.45rem">' . implode('', array_map(fn ($invite) =>
                '<li><a href="' . $e($invite['url']) . '" class="inline-flex items-center gap-2 border border-neutral rounded-lg px-3 py-2 font-semibold">'
                . $e($invite['label']) . (!empty($invite['product']) ? ' · ' . $e($invite['product']) : '') . '</a></li>', $invites)) . '</ul>';
            $access .= $this->hubCard('🔑', self::t('Set up media access'), $inviteLinks, span: 2);
        }

        $links = [];
        try {
            $links = $this->navWatchLinks($user);
        } catch (Throwable $ex) {
            // Shown without.
        }
        $watch = $links ? '<div style="display:flex;gap:.6rem;flex-wrap:wrap">' . implode('', array_map(fn ($l) => '<a href="' . $e($l['url']) . '" target="_blank" class="bg-primary text-white font-semibold rounded-lg px-4 py-3" style="flex:1 1 10rem;text-align:center">▶ ' . $e($l['label']) . '</a>', $links)) . '</div>'
            : '<p>' . $e(self::t('Your access is being prepared, or your user isn\'t created yet. Open your subscription to see how far it is.')) . '</p>';
        if ($links || !$invites) {
            $access .= $this->hubCard('🎬', self::t('Watch'), $watch, $links ? null : [self::t('Your subscriptions'), $this->routeOr('services', '/services')], 2);
        }
        $cards = '';

        // Subscriptions.
        $rows = '';
        $targets = [];
        $services = Service::where('user_id', $user->id)->whereIn('status', ['active', 'suspended'])
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'Wizarr'))
            ->with(['product.server.settings', 'product.settings', 'properties', 'configs.configOption', 'configs.configValue'])->orderBy('id')->get();
        foreach ($services as $service) {
            if ($service->status === 'active' && $service->product) {
                try {
                    array_push($targets, ...$this->catalogTargets($service->product, ExtensionHelper::getServiceProperties($service)));
                } catch (Throwable) {
                    // Keep the subscription and its links visible even if catalog data is unavailable.
                }
            }
            $expires = $this->timestampOf($service->expires_at ?? null);
            $rows .= '<a href="' . $e(route('services.show', $service)) . '" style="display:flex;justify-content:space-between;gap:1rem;padding:.55rem 0;border-top:1px solid rgba(127,127,127,.2)">'
                . '<span style="font-weight:600">' . $e($service->product->name ?? '') . '</span><span style="opacity:.75;text-align:right">'
                . $e($service->status === 'suspended' ? self::t('Paused or suspended') : ($expires ? self::t('Renews :date', ['date' => date(self::t('M j, Y'), $expires)]) : self::t('Active'))) . '</span></a>';
        }
        $cards .= $this->hubCard('📦', self::t('Your subscriptions'), $rows !== '' ? $rows : '<p>' . $e(self::t('No subscription yet.')) . '</p>', [self::t('See all'), $this->routeOr('services', '/services')]);
        try {
            $catalog = $this->catalogLibrariesForTargets($targets);
        } catch (Throwable $e) {
            $catalog = [];
        }
        $libraryLine = self::libraryLine(self::libraryTotals($catalog));
        if ($libraryLine !== '') {
            $cards .= $this->hubCard('📚', self::t('On the server'), '<p>' . $e($libraryLine) . '</p>', $this->comingSoonConfigured() ? [self::t('Coming soon'), $this->comingUrl()] : null);
        }
        $best = 0;
        foreach ($this->yearlyChoices($user) as $choice) {
            $best = max($best, (int) ($choice['offer']['percent'] ?? 0));
        }
        if ($best > 0) {
            $cards .= $this->hubCard('💰', self::t('Save :percent% with yearly', ['percent' => $best]), '<p>' . $e(self::t('Pay for a year at a time from your next renewal, and pay less.')) . '</p>',
                [self::t('See the price'), $this->routeOr('extensions.wizarr.yearly', '/paywarr/yearly')]);
        }

        // Service status.
        try {
            $notices = $this->noticesFor($user);
        } catch (Throwable $ex) {
            $notices = [];
        }
        $status = $notices ? implode('', array_map(fn ($n) => '<p><strong>' . $e($n['title']) . '</strong><br><span style="opacity:.85">' . $e(mb_substr($n['text'], 0, 160)) . '</span></p>', array_slice($notices, 0, 2)))
            : '<p style="display:flex;gap:.5rem;align-items:center"><span style="width:.7rem;height:.7rem;border-radius:1rem;background:#22c55e;display:inline-block"></span>' . $e(self::t('Everything is running.')) . '</p>';
        $cards .= $this->hubCard($notices ? '⚠️' : '✅', self::t('Service status'), $status, [self::t('Status'), $this->statusPageUrl()], 1, $notices ? 'rgba(239,68,68,.5)' : '');

        // Movie night.
        $party = array_values(self::watchPartiesFor($this->partyProductIds($user)))[0] ?? null;
        if ($party) {
            $going = isset($party['going'][$user->id]);
            $cards .= $this->hubCard('🍿', self::t('Movie night: :title', ['title' => $party['title']]),
                '<p>' . $e(date(self::t('M j, H:i'), $party['at'])) . ' · ' . $e(count($party['going']) === 1 ? self::t('1 is coming') : self::t(':count are coming', ['count' => count($party['going'])])) . '</p>'
                . ($going ? '<p style="font-weight:600">' . $e(self::t('You\'re coming')) . '</p>' : ''),
                [$going ? self::t('Open movie night') : self::t('I\'m coming'), $this->partyUrl(), $going ? '' : 'primary'], 1, 'rgba(219,39,119,.45)');
        }

        // Challenge.
        $challenge = array_values(array_filter(self::visibleChallenges(), fn ($c) => self::challengeStatus($c) === 'running'))[0] ?? null;
        if ($challenge) {
            $mine = (float) ($challenge['progress'][$user->id] ?? 0);
            $pct = min(100, (int) round($mine / max(1, $challenge['goal']) * 100));
            $cards .= $this->hubCard('🏆', $challenge['title'],
                '<p>' . $e($this->challengeGoalText($challenge)) . '</p><div style="display:flex;justify-content:space-between;font-weight:600;margin-top:.4rem"><span>' . $e(self::t('You: :value of :goal', ['value' => $mine, 'goal' => $challenge['goal']])) . '</span><span>' . $pct . '%</span></div>'
                . '<div style="height:.55rem;border-radius:1rem;background:rgba(127,127,127,.25);margin-top:.3rem;overflow:hidden"><div style="height:100%;width:' . $pct . '%;background:linear-gradient(90deg,#2563eb,#0891b2)"></div></div>',
                [self::t('See the challenge'), $this->challengeUrl()], 1, 'rgba(124,58,237,.45)');
        }

        // Friend pass.
        try {
            if ($this->passOn() && $this->passService($user)) {
                $next = self::nextPassAt((int) $user->id);
                $cards .= $this->hubCard('🎟️', self::t('Friend pass'), '<p>' . $e($next === null ? self::t('Give a friend a free week on our media server, once a month.') : self::t('You can give the next pass on :date.', ['date' => date(self::t('M j, Y'), $next)])) . '</p>',
                    [$next === null ? self::t('Give a week') : self::t('Your passes'), $this->passUrl()]);
            }
        } catch (Throwable $ex) {
            // Without the card.
        }

        // Invite a friend.
        try {
            if ($this->canRefer($user)) {
                $ext = $this->anyServer('referral_percent');
                $cards .= $this->hubCard('🎁', self::t('Invite a friend'), '<p>' . $e(self::t('Give a friend :percent% off their first month. When they have paid, you get :months for free.', ['percent' => (int) $ext->config('referral_percent'),
                    'months' => max(1, (int) ($ext->config('referral_reward_months') ?: 1)) === 1 ? self::t('1 month') : self::t(':count months', ['count' => (int) $ext->config('referral_reward_months')])])) . '</p>'
                    . '<p style="font-size:1.3rem;font-weight:800;letter-spacing:.06em;margin-top:.3rem">' . $e($ext->referralCode($user)) . '</p>',
                    [self::t('Send it by email'), $this->routeOr('extensions.wizarr.invite', '/paywarr/invite')]);
            }
        } catch (Throwable $ex) {
            // Without the card.
        }

        // Shortcuts.
        $shortcuts = [];
        if ($this->requestKinds($user) !== []) {
            $shortcuts[] = ['🔎', self::t('Requests'), $this->routeOr('extensions.wizarr.requests', '/paywarr/requests')];
        }
        try {
            $shortcuts[] = ['📊', self::t('My stats'), route('extensions.paywarr-stats')];
        } catch (Throwable $ex) {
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
        $quickLinks = '<nav aria-label="' . $e(self::t('Quick links')) . '" style="grid-column:1/-1;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:.7rem">'
            . implode('', array_map(fn ($s) => '<a href="' . $e($s[2]) . '" class="bg-background-secondary" style="border-radius:1rem;padding:.9rem 1rem;display:flex;gap:.6rem;align-items:center;font-weight:600"><span aria-hidden="true" style="font-size:1.3rem">' . $s[0] . '</span>' . $e($s[1]) . '</a>', $shortcuts))
            . '</nav>';

        $html = '<div class="container mt-14" style="max-width:64rem"><h1 style="font-size:1.8rem;font-weight:800;margin-bottom:.3rem">' . $e(self::t('My :name', ['name' => $this->siteName()])) . '</h1>'
            . '<p style="opacity:.75;margin-bottom:1.2rem">' . $e(self::t('Hi :name! Everything for your subscription in one place.', ['name' => trim((string) $user->first_name) ?: $user->email])) . '</p>'
            . '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:1rem;margin-bottom:2rem">'
            . $access . $quickLinks . $cards . $this->hubPosterRows($user, $links, $catalog, array_column($targets, 'type', 'connection')) . '</div></div>';

        return view('layouts.app', ['slot' => new HtmlString($html), 'title' => self::t('My :name', ['name' => $this->siteName()])]);
    }

    /**
     * The "Overview" tab on a Paywarr subscription's page: three steps (your
     * user, the app, watching), a card per media server with the user and
     * "Open", and shortcuts. Paymenter shows it under the buttons.
     */
    public function overviewView(Service $service, $settings, $properties, $view = null): string
    {
        $e = fn ($v) => e((string) $v);
        $user = $service->user;
        $cards = '';
        $hasUser = false;
        $links = [];
        try {
            $links = $this->navWatchLinks($user, [$service]);
        } catch (Throwable $ex) {
            // Without Open buttons.
        }
        foreach ($this->grantKeys($properties) ?: [''] as $grant) {
            [$label, $users, $invite] = $this->withGrant($grant, fn () => [
                $this->isSilo() ? 'Silo' : (trim(preg_replace('/^server \\d+$/', '', $this->grantLabel($properties))) ?: (string) ($service->product->name ?? '')),
                $this->parseUsers((string) ($this->grantView($properties)[self::PROP_USERS] ?? '')),
                (string) ($this->grantView($properties)[self::PROP_INVITE_URL] ?? ''),
            ]);
            $hasUser = $hasUser || $users;
            $open = array_values(array_filter($links, fn ($l) => stripos($l['label'], $label) !== false))[0] ?? (count($links) === 1 ? $links[0] : null);
            $cards .= '<div class="bg-background-secondary" style="border-radius:1rem;padding:1rem 1.1rem;display:flex;flex-direction:column;gap:.5rem">'
                . '<div style="font-weight:700;font-size:1.05rem">' . $e($label) . '</div>'
                . ($users ? '<div style="opacity:.85">' . $e(self::t('Your user: :name', ['name' => implode(', ', array_column($users, 'username'))])) . '</div>'
                    : '<div style="opacity:.85">' . $e(self::t('Waiting for you to create your user')) . '</div>')
                . ($users && $open ? '<a href="' . $e($open['url']) . '" target="_blank" class="bg-primary text-white font-semibold rounded-lg px-4 py-2" style="text-align:center">▶ ' . $e($open['label']) . '</a>'
                    : (!$users && $invite !== '' ? '<a href="' . $e($invite) . '" target="_blank" class="bg-primary text-white font-semibold rounded-lg px-4 py-2" style="text-align:center">' . $e(self::t('Create your user')) . '</a>' : ''))
                . '</div>';
        }
        $helpSeen = $user && $this->propertyValue($user, 'paywarr_help_seen') !== null;
        $watched = false;
        if ($hasUser && $user) {
            try {
                $watched = Cache::remember('paywarr:checklist:watched:' . $user->id, 900, fn () => $this->hasWatched($user, $this->streamAccounts($properties), [$service]));
            } catch (Throwable $ex) {
                $watched = false;
            }
        }
        $steps = [[self::t('Create your user'), $hasUser], [self::t('Get the app'), $helpSeen], [self::t('Watch something'), $watched]];
        $stepper = '<ol style="display:flex;gap:.5rem;list-style:none;padding:0;margin:0 0 1rem;flex-wrap:wrap">';
        foreach ($steps as $i => [$label, $done]) {
            $stepper .= '<li style="flex:1 1 9rem;display:flex;gap:.6rem;align-items:center;padding:.6rem .8rem;border-radius:.8rem;background:' . ($done ? 'rgba(34,197,94,.14)' : 'rgba(127,127,127,.12)') . '">'
                . '<span style="width:1.6rem;height:1.6rem;border-radius:2rem;display:inline-flex;align-items:center;justify-content:center;font-weight:700;font-size:.85rem;flex:none;'
                . ($done ? 'background:#22c55e;color:#fff">✓' : 'border:2px solid rgba(127,127,127,.6)">' . ($i + 1)) . '</span><span style="font-weight:600">' . $e($label) . '</span></li>';
        }
        $stepper .= '</ol>';
        $shortcuts = [['📱', self::t('Apps and guides'), $this->routeOr('extensions.wizarr.help', '/paywarr/help')], ['🧭', self::t('My :name', ['name' => $this->siteName()]), $this->hubUrl()]];
        if ($user && $this->requestKinds($user) !== []) {
            $shortcuts[] = ['🔎', self::t('Requests'), $this->routeOr('extensions.wizarr.requests', '/paywarr/requests')];
        }
        if ($user && Cache::remember('wizarr:can-report:' . $user->id, 300, fn () => $this->reportSources($user) !== [])) {
            $shortcuts[] = ['🛠️', self::t('Report a problem'), $this->routeOr('extensions.wizarr.report', '/paywarr/report')];
        }

        return '<div style="padding:1rem">' . $stepper
            . '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr));gap:.8rem;margin-bottom:1rem">' . $cards . '</div>'
            . '<div style="display:flex;gap:.6rem;flex-wrap:wrap">' . implode('', array_map(fn ($s) => '<a href="' . $e($s[2]) . '" class="border border-neutral rounded-lg px-3 py-2" style="display:inline-flex;gap:.4rem;align-items:center;font-weight:600"><span aria-hidden="true">' . $s[0] . '</span>' . $e($s[1]) . '</a>', $shortcuts)) . '</div></div>';
    }
}
