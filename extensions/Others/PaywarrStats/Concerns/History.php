<?php

namespace Paymenter\Extensions\Others\PaywarrStats\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * "See all": the customer's own plays, newest first, with search, filters
 * (period, server, movies or episodes) and pages. GET /stats/history.
 *
 * The plays are read once (up to HISTORY_MAX_PLAYS per media server user)
 * and kept a few minutes; searching, filtering and paging work on those.
 * Only the customer's own accounts are read, as on My stats.
 */
trait History
{
    /** Plays read per Tracearr identity or Silo account. */
    public const HISTORY_MAX_PLAYS = 2000;

    public const HISTORY_PER_PAGE = 25;

    /** The periods offered: query value => days (null: everything read). */
    public const HISTORY_PERIODS = ['7' => 7, '30' => 30, '90' => 90, '365' => 365, 'all' => null];

    /** GET /stats/history */
    public function historyPage()
    {
        $user = Auth::user();
        $base = rtrim(route('extensions.paywarr-stats'), '/');
        try {
            $history = $this->historyForUser($user);
        } catch (Throwable $e) {
            Log::warning('Paywarr Stats: could not load the history of user ' . $user->id . ': ' . $e->getMessage());
            $history = null;
        }

        return view('layouts.app', [
            'slot' => new HtmlString($this->historyHtml($history, $history === null ? null : $this->historyView($history, request()->query()), $base)),
            'title' => self::t('Everything you watched'),
        ]);
    }

    private function historyForUser($user): array
    {
        $key = 'paywarr-stats:history:v1:' . $user->id;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $history = $this->historyFor($this->mediaAccounts(array_map(fn ($service) => $this->propertiesOf($service), $this->servicesOf($user))));
        Cache::put($key, $history, $history['missing'] === [] ? self::CACHE_SECONDS : self::EMPTY_CACHE_SECONDS);

        return $history;
    }

    /**
     * Every play of these accounts that can be read, newest first. A source
     * that is down is named in 'missing' and the rest still shown; with
     * nothing read and a source down, its error is thrown.
     *
     * @return array{plays: array<int, array>, missing: string[], cut: bool, at: int}
     */
    public function historyFor(array $accounts): array
    {
        $viaTracearr = $this->tracearrHasSilo();
        $silo = $viaTracearr ? [] : array_values(array_filter($accounts, fn ($account) => $account['type'] === 'silo'));
        $others = $viaTracearr ? $accounts : array_values(array_filter($accounts, fn ($account) => $account['type'] !== 'silo'));
        $plays = [];
        $missing = [];
        $cut = false;
        $failure = null;
        // Each source whole or not at all, so a source that fails halfway adds nothing.
        $read = function (string $source, callable $fetch) use (&$plays, &$missing, &$failure): void {
            try {
                array_push($plays, ...$fetch());
            } catch (Throwable $e) {
                $failure ??= $e;
                $missing[] = $source;
            }
        };
        if ($others && $this->watchConfigured()) {
            $read($this->watchName(), function () use ($others, &$cut): array {
                $list = [];
                foreach ($this->matchIdentities($others, $this->client()->users(), $this->tracearrServerNames(...)) as $id) {
                    $raw = $this->client()->userHistory($id, self::HISTORY_MAX_PLAYS);
                    $cut = $cut || count($raw) >= self::HISTORY_MAX_PLAYS;
                    foreach ($this->ownPlays($id, $raw) as $play) {
                        $list[] = $this->historyRow($this->play($play));
                    }
                }

                return $list;
            });
        }
        if ($silo && $this->siloDirect()) {
            $read('Silo', function () use ($silo, &$cut): array {
                $list = [];
                foreach (array_filter(array_column($silo, 'id'), 'ctype_digit') as $id) {
                    $raw = $this->silo()->history((string) $id, self::HISTORY_MAX_PLAYS);
                    $cut = $cut || count($raw) >= self::HISTORY_MAX_PLAYS;
                    foreach ($raw as $play) {
                        $list[] = $this->historyRow($this->siloPlay($play));
                    }
                }

                return $list;
            });
        }
        if (!$plays && $failure !== null) {
            throw $failure;
        }
        usort($plays, fn ($a, $b) => $b['at'] <=> $a['at']);

        return ['plays' => $plays, 'missing' => $missing, 'cut' => $cut, 'at' => time()];
    }

    /** What the history keeps of a play (no poster paths or IDs). */
    private function historyRow(array $play): array
    {
        return [
            'title' => $play['title'], 'show' => $play['show'], 'season' => $play['season'], 'episode' => $play['episode'],
            'year' => $play['year'], 'type' => $play['type'] === 'episode' || $play['show'] !== '' ? 'episode' : ($play['type'] === 'movie' ? 'movie' : 'other'),
            'server' => $play['server'], 'device' => $play['device'], 'at' => strtotime($play['started_at']) ?: 0,
            'percent' => $play['percent'], 'ms' => $play['watched_ms'],
        ];
    }

    /**
     * One page of the history for the query (q, period, server, kind, page),
     * each value checked: anything not offered counts as not given.
     *
     * @return array{rows: array, total: int, page: int, pages: int, servers: string[], filters: array{q: string, period: string, server: string, kind: string}}
     */
    public function historyView(array $history, array $query, ?int $now = null): array
    {
        $now ??= time();
        $servers = array_values(array_unique(array_filter(array_column($history['plays'], 'server'), fn ($server) => $server !== '')));
        sort($servers, SORT_NATURAL | SORT_FLAG_CASE);
        $text = fn ($value) => is_string($value) ? $value : '';
        $filters = [
            'q' => mb_substr(trim($text($query['q'] ?? '')), 0, 100),
            'period' => array_key_exists($text($query['period'] ?? ''), self::HISTORY_PERIODS) ? $text($query['period']) : 'all',
            'server' => in_array($text($query['server'] ?? ''), $servers, true) ? $text($query['server']) : '',
            'kind' => in_array($text($query['kind'] ?? ''), ['movie', 'episode'], true) ? $text($query['kind']) : '',
        ];
        $days = self::HISTORY_PERIODS[$filters['period']];
        $needle = mb_strtolower($filters['q']);
        $rows = array_values(array_filter($history['plays'], fn ($play) => ($days === null || $play['at'] >= $now - $days * 86400)
            && ($filters['server'] === '' || $play['server'] === $filters['server'])
            && ($filters['kind'] === '' || $play['type'] === $filters['kind'])
            && ($needle === '' || str_contains(mb_strtolower($play['show'] . ' ' . $play['title']), $needle))));
        $pages = max(1, (int) ceil(count($rows) / self::HISTORY_PER_PAGE));
        $page = min($pages, max(1, is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1));

        return [
            'rows' => array_slice($rows, ($page - 1) * self::HISTORY_PER_PAGE, self::HISTORY_PER_PAGE),
            'total' => count($rows), 'page' => $page, 'pages' => $pages, 'servers' => $servers, 'filters' => $filters,
        ];
    }

    public function historyHtml(?array $history, ?array $view, string $statsUrl = '/stats'): string
    {
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = '<div id="paywarr-stats" class="container mt-14 ps-personal"><style>' . $this->css() . $this->historyCss() . '</style>'
            . '<p class="ps-small"><a class="ps-link" href="' . $e($statsUrl) . '">← ' . $e(self::t('My stats')) . '</a></p>'
            . '<header class="ps-head"><h1>' . $e(self::t('Everything you watched')) . '</h1></header>';
        if ($history === null || $view === null) {
            return $html . '<p class="ps-card ps-note">' . $e(self::t('Your statistics can\'t be loaded right now. Please try again later.')) . '</p></div>';
        }
        foreach ($history['missing'] as $source) {
            $html .= '<p class="ps-card ps-note">' . $e(self::t(':source can\'t be reached right now, so its plays are missing here.', ['source' => $source])) . '</p>';
        }
        $f = $view['filters'];

        // The filters: a plain form, so it works without JavaScript too.
        $option = fn (string $value, string $label, string $current) => '<option value="' . $e($value) . '"' . ($value === $current ? ' selected' : '') . '>' . $e($label) . '</option>';
        $periods = ['7' => self::t('Last 7 days'), '30' => self::t('Last 30 days'), '90' => self::t('Last 90 days'), '365' => self::t('Last 12 months'), 'all' => self::t('All')];
        $html .= '<form method="get" class="ps-card ps-filters" role="search">'
            . '<label class="ps-grow"><span class="ps-label">' . $e(self::t('Search')) . '</span><input type="search" name="q" maxlength="100" value="' . $e($f['q']) . '" placeholder="' . $e(self::t('Title or show')) . '"></label>'
            . '<label><span class="ps-label">' . $e(self::t('Period')) . '</span><select name="period">'
            . implode('', array_map(fn ($value) => $option((string) $value, $periods[$value], $f['period']), array_keys($periods))) . '</select></label>'
            . '<label><span class="ps-label">' . $e(self::t('Movies and shows')) . '</span><select name="kind">'
            . $option('', self::t('Both'), $f['kind']) . $option('movie', self::t('Movies'), $f['kind']) . $option('episode', self::t('Episodes'), $f['kind']) . '</select></label>'
            . (count($view['servers']) > 1 ? '<label><span class="ps-label">' . $e(self::t('Server')) . '</span><select name="server">' . $option('', self::t('All'), $f['server'])
                . implode('', array_map(fn ($server) => $option($server, $server, $f['server']), $view['servers'])) . '</select></label>' : '')
            . '<button type="submit" class="ps-button">' . $e(self::t('Show')) . '</button></form>';

        if ($view['total'] === 0) {
            $html .= '<p class="ps-card ps-note ps-gap">' . $e(self::t($history['plays'] ? 'No plays match these filters.' : 'Nothing watched yet. Your statistics appear here once you start watching.')) . '</p>';
        } else {
            $first = ($view['page'] - 1) * self::HISTORY_PER_PAGE + 1;
            $html .= '<p class="ps-muted ps-small ps-gap">' . $e(self::t(':from–:to of :total plays', ['from' => $first, 'to' => $first + count($view['rows']) - 1, 'total' => $view['total']])) . '</p>'
                . '<ol class="ps-card ps-history">';
            foreach ($view['rows'] as $play) {
                $episode = $play['season'] !== null && $play['episode'] !== null ? sprintf('S%02dE%02d', $play['season'], $play['episode']) . ' · ' : '';
                $title = $play['show'] !== '' ? $play['show'] : $play['title'] . ($play['year'] ? ' (' . $play['year'] . ')' : '');
                $sub = $play['show'] !== '' ? $episode . $play['title'] : self::t($play['type'] === 'movie' ? 'Movie' : 'Other');
                $html .= '<li><div class="ps-grow"><div class="ps-title ps-clip">' . $e($title) . '</div><div class="ps-muted ps-small ps-clip">' . $e($sub) . '</div></div>'
                    . '<div class="ps-side ps-small"><div>' . $e($play['at'] ? date(self::t('M j, Y'), $play['at']) . ' ' . date('H:i', $play['at']) : '') . '</div>'
                    . '<div class="ps-muted ps-clip">' . $e(implode(' · ', array_filter([$play['server'], $play['device'],
                        $this->duration($play['ms']) . ($play['percent'] !== null ? ' (' . min(100, $play['percent']) . '%)' : '')]))) . '</div></div></li>';
            }
            $html .= '</ol>';
            if ($view['pages'] > 1) {
                $link = fn (int $page) => '?' . http_build_query(array_filter($f + ['page' => $page > 1 ? $page : null], fn ($value) => $value !== '' && $value !== null && $value !== 'all'));
                $html .= '<nav class="ps-pages ps-small" aria-label="' . $e(self::t('Pages')) . '">'
                    . ($view['page'] > 1 ? '<a class="ps-button" rel="prev" href="' . $e($link($view['page'] - 1)) . '">← ' . $e(self::t('Newer')) . '</a>' : '<span></span>')
                    . '<span class="ps-muted">' . $e(self::t('Page :page of :pages', ['page' => $view['page'], 'pages' => $view['pages']])) . '</span>'
                    . ($view['page'] < $view['pages'] ? '<a class="ps-button" rel="next" href="' . $e($link($view['page'] + 1)) . '">' . $e(self::t('Older')) . ' →</a>' : '<span></span>')
                    . '</nav>';
            }
        }
        if ($history['cut']) {
            $html .= '<p class="ps-muted ps-tiny ps-gap">' . $e(self::t('Shows your latest :count plays per media server user.', ['count' => number_format(self::HISTORY_MAX_PLAYS)])) . '</p>';
        }

        return $html . '</div>';
    }

    private function historyCss(): string
    {
        return '#paywarr-stats .ps-link{color:hsl(var(--color-primary));text-decoration:none}'
            . '#paywarr-stats .ps-gap{margin-top:1rem}'
            . '#paywarr-stats .ps-filters{display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;margin-top:1rem}'
            . '#paywarr-stats .ps-filters label{display:flex;flex-direction:column;gap:.3rem;flex:1 1 9rem}#paywarr-stats .ps-filters label.ps-grow{flex:3 1 14rem}'
            . '#paywarr-stats .ps-filters input,#paywarr-stats .ps-filters select{width:100%;height:2.5rem;padding:0 .7rem;border-radius:.6rem;border:1px solid hsl(var(--color-neutral));background:hsl(var(--color-background));color:inherit}'
            . '#paywarr-stats .ps-button{display:inline-block;padding:.55rem 1rem;line-height:1.3;border-radius:.6rem;border:1px solid hsl(var(--color-neutral));background:hsl(var(--color-primary) / .15);color:inherit;text-decoration:none;font-weight:600;cursor:pointer}'
            . '#paywarr-stats .ps-history{list-style:none;margin:.5rem 0 0;padding:.3rem 1.3rem}'
            . '#paywarr-stats .ps-history li{display:flex;gap:1rem;align-items:center;padding:.7rem 0;border-top:1px solid hsl(var(--color-neutral) / .6)}'
            . '#paywarr-stats .ps-history li:first-child{border-top:0}'
            . '#paywarr-stats .ps-side{flex:none;width:min(45%,20rem);text-align:right;min-width:0}'
            . '#paywarr-stats .ps-pages{display:flex;justify-content:space-between;align-items:center;gap:1rem;margin-top:1rem}'
            . '@media (max-width:640px){#paywarr-stats .ps-history li{flex-direction:column;align-items:flex-start;gap:.3rem}#paywarr-stats .ps-side{width:100%;text-align:left}}';
    }
}
