<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use DateTimeImmutable;
use Throwable;

/**
 * Event cards, planned effects and votes: what they are and when they show.
 * Only plain logic and HTML here (no database), so tests/seasons/run.php can
 * check it; EventStore keeps them and the hooks in EventHooks show them.
 *
 * Times are Unix timestamps; a period runs from its start up to (not
 * including) its end.
 *
 *   card    id, title, text, button, link, emoji, where (shop|dashboard|both), starts, ends
 *   effect  id, name, effect (a key of PaywarrSeasons::EFFECTS), pages (a key of PAGES), starts, ends
 *   vote    id, question, text, options (2-6 texts), subscribers (bool), results_days, starts, ends
 */
final class Events
{
    public const WHERE = ['shop' => 'The shop\'s front page', 'dashboard' => 'The customer\'s dashboard', 'both' => 'Both'];

    public const PAGES = ['setting' => 'As in the settings', 'all' => 'Every page', 'no_billing' => 'Every page except paying', 'home' => 'The front page only'];

    public const MAX_OPTIONS = 6;

    /** Whether a period runs at a moment. */
    public static function running(array $item, int $now): bool
    {
        $starts = (int) ($item['starts'] ?? 0);
        $ends = (int) ($item['ends'] ?? 0);

        return $starts > 0 && $ends > $starts && $now >= $starts && $now < $ends;
    }

    /** 'planned', 'running' or 'over'. */
    public static function state(array $item, int $now): string
    {
        return $now < (int) ($item['starts'] ?? 0) ? 'planned' : (self::running($item, $now) ? 'running' : 'over');
    }

    /** Of the items running now, the one that started last (the most particular one wins); null: none. */
    public static function current(array $items, int $now, ?callable $filter = null): ?array
    {
        $best = null;
        foreach ($items as $item) {
            if (!is_array($item) || !self::running($item, $now) || ($filter !== null && !$filter($item))) {
                continue;
            }
            if ($best === null || (int) $item['starts'] > (int) $best['starts']) {
                $best = $item;
            }
        }

        return $best;
    }

    /** The event card showing now on a page: 'shop' or 'dashboard'. */
    public static function card(array $cards, int $now, string $page): ?array
    {
        return self::current($cards, $now, fn (array $card) => in_array($card['where'] ?? 'both', [$page, 'both'], true));
    }

    /** The planned effect running now; null: the usual one. */
    public static function effect(array $planned, int $now): ?array
    {
        return self::current($planned, $now, fn (array $item) => array_key_exists((string) ($item['effect'] ?? ''), PaywarrSeasons::EFFECTS));
    }

    /** The planned effect on any part of a day [$dayStart, $dayEnd). */
    public static function effectOnDay(array $planned, int $dayStart, int $dayEnd): ?array
    {
        $best = null;
        foreach ($planned as $item) {
            if (!is_array($item) || !array_key_exists((string) ($item['effect'] ?? ''), PaywarrSeasons::EFFECTS)
                || (int) ($item['starts'] ?? 0) >= $dayEnd || (int) ($item['ends'] ?? 0) <= $dayStart) {
                continue;
            }
            if ($best === null || (int) $item['starts'] > (int) $best['starts']) {
                $best = $item;
            }
        }

        return $best;
    }

    /**
     * The vote a customer sees on the dashboard: an open one (the newest),
     * else one that closed within its results days (the last to close).
     */
    public static function vote(array $votes, int $now): ?array
    {
        $open = self::current($votes, $now);
        if ($open !== null) {
            return $open;
        }
        $best = null;
        foreach ($votes as $vote) {
            $ends = (int) ($vote['ends'] ?? 0);
            if (!is_array($vote) || $ends <= 0 || $now < $ends || $now >= $ends + max(0, (int) ($vote['results_days'] ?? 14)) * 86400) {
                continue;
            }
            if ($best === null || $ends > (int) $best['ends']) {
                $best = $vote;
            }
        }

        return $best;
    }

    /**
     * The result of a vote: each option with its votes and share, in the
     * vote's order. $counts: option number => votes (others are left out).
     *
     * @return array{total: int, rows: array<int, array{option: string, votes: int, percent: int, top: bool}>}
     */
    public static function tally(array $options, array $counts): array
    {
        $votes = [];
        foreach (array_values($options) as $i => $option) {
            $votes[$i] = max(0, (int) ($counts[$i] ?? $counts[(string) $i] ?? 0));
        }
        $total = array_sum($votes);
        $top = $votes ? max($votes) : 0;
        $rows = [];
        foreach (array_values($options) as $i => $option) {
            $rows[] = ['option' => (string) $option, 'votes' => $votes[$i], 'percent' => $total > 0 ? (int) round($votes[$i] * 100 / $total) : 0, 'top' => $top > 0 && $votes[$i] === $top];
        }

        return ['total' => $total, 'rows' => $rows];
    }

    /** A link a card may have: a path in the shop ("/stats/wrapped") or an http(s) address. Else ''. */
    public static function link(string $link): string
    {
        $link = trim($link);
        if ($link === '' || strlen($link) > 500 || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $link)) {
            return '';
        }
        if ($link[0] === '/') {
            return str_starts_with($link, '//') ? '' : $link;
        }

        return preg_match('#^https?://[^/?\#]+#i', $link) && filter_var($link, FILTER_VALIDATE_URL) ? $link : '';
    }

    /** An item from the admin form, cleaned: texts cut to size, times as timestamps. Null: not valid. */
    public static function clean(string $kind, array $data, ?string $id = null): ?array
    {
        $text = fn (string $key, int $max) => mb_substr(trim((string) ($data[$key] ?? '')), 0, $max);
        $starts = self::time($data['starts'] ?? null);
        $ends = self::time($data['ends'] ?? null);
        if ($starts === null || $ends === null || $ends <= $starts) {
            return null;
        }
        $item = ['id' => $id ?: bin2hex(random_bytes(6)), 'starts' => $starts, 'ends' => $ends];
        switch ($kind) {
            case 'card':
                $item += ['title' => $text('title', 80), 'text' => $text('text', 400), 'button' => $text('button', 40),
                    'link' => self::link((string) ($data['link'] ?? '')), 'emoji' => $text('emoji', 8),
                    'where' => array_key_exists((string) ($data['where'] ?? ''), self::WHERE) ? (string) $data['where'] : 'both'];

                return $item['title'] !== '' ? $item : null;
            case 'effect':
                $item += ['name' => $text('name', 80), 'effect' => (string) ($data['effect'] ?? ''),
                    'pages' => array_key_exists((string) ($data['pages'] ?? ''), self::PAGES) ? (string) $data['pages'] : 'setting'];

                return array_key_exists($item['effect'], PaywarrSeasons::EFFECTS) ? $item : null;
            case 'vote':
                $options = [];
                foreach ((array) ($data['options'] ?? []) as $option) {
                    $option = mb_substr(trim((string) (is_array($option) ? ($option['option'] ?? '') : $option)), 0, 80);
                    if ($option !== '' && !in_array($option, $options, true)) {
                        $options[] = $option;
                    }
                }
                $item += ['question' => $text('question', 140), 'text' => $text('text', 400), 'options' => array_slice($options, 0, self::MAX_OPTIONS),
                    'subscribers' => filter_var($data['subscribers'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'results_days' => max(0, min(60, (int) ($data['results_days'] ?? 14)))];

                return $item['question'] !== '' && count($item['options']) >= 2 ? $item : null;
        }

        return null;
    }

    /** A time from the admin form (in the shop's time zone) as a timestamp. */
    public static function time(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, PaywarrSeasons::zone()))->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    /** A timestamp for the admin form and texts, in the shop's time zone. */
    public static function local(int $time, string $format = 'Y-m-d H:i'): string
    {
        return (new DateTimeImmutable('@' . $time))->setTimezone(PaywarrSeasons::zone())->format($format);
    }

    /* ---------------- HTML ---------------- */

    /** An event card; $page 'shop' or 'dashboard'. Everything escaped. */
    public static function cardHtml(array $card, string $page): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $link = self::link((string) ($card['link'] ?? ''));
        $external = $link !== '' && $link[0] !== '/';
        $button = trim((string) ($card['button'] ?? '')) ?: PaywarrSeasons::t('Read more');
        $emoji = trim((string) ($card['emoji'] ?? ''));

        return '<section class="pws-event pws-event-' . $e($page) . ' bg-background-secondary border border-neutral" data-pws-event="' . $e($card['id'] ?? '') . '" aria-label="' . $e($card['title'] ?? '') . '">'
            . ($emoji !== '' ? '<span class="pws-event-emoji" aria-hidden="true">' . $e($emoji) . '</span>' : '')
            . '<div class="pws-event-body"><h2>' . $e($card['title'] ?? '') . '</h2>'
            . (trim((string) ($card['text'] ?? '')) !== '' ? '<p>' . nl2br($e($card['text'])) . '</p>' : '')
            . '</div>'
            . ($link !== '' ? '<a class="pws-event-button bg-primary text-white" href="' . $e($link) . '"' . ($external ? ' target="_blank" rel="noopener"' : '') . '>' . $e($button) . ($external ? ' <span aria-hidden="true">↗</span>' : ' <span aria-hidden="true">→</span>') . '</a>' : '')
            . '</section>';
    }

    /**
     * A vote on the dashboard. $mine: the option the customer chose (null:
     * not yet); $may: whether they may vote; $counts for a closed vote.
     */
    public static function voteHtml(array $vote, int $now, ?int $mine, bool $may, string $action, string $csrf, array $counts = []): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $options = array_values((array) ($vote['options'] ?? []));
        $open = self::running($vote, $now);
        $html = '<section id="pws-vote" class="pws-event pws-vote bg-background-secondary border border-neutral" data-pws-vote="' . $e($vote['id'] ?? '') . '"><span class="pws-event-emoji" aria-hidden="true">🗳️</span><div class="pws-event-body">'
            . '<h2>' . $e($vote['question'] ?? '') . '</h2>'
            . (trim((string) ($vote['text'] ?? '')) !== '' ? '<p>' . nl2br($e($vote['text'])) . '</p>' : '');
        if (!$open) {
            $result = self::tally($options, $counts);
            $html .= '<p class="pws-vote-note">' . $e(PaywarrSeasons::t('The vote is closed. :n vote(s).', ['n' => $result['total']])) . '</p><ol class="pws-vote-result">';
            foreach ($result['rows'] as $i => $row) {
                $html .= '<li' . ($row['top'] ? ' class="pws-top"' : '') . '><span>' . $e($row['option']) . ($mine === $i ? ' <em>' . $e(PaywarrSeasons::t('(your vote)')) . '</em>' : '') . '</span>'
                    . '<span class="pws-bar"><i class="bg-primary" style="width:' . $row['percent'] . '%"></i></span><b>' . $row['percent'] . '%</b></li>';
            }

            return $html . '</ol></div></section>';
        }
        $until = PaywarrSeasons::t('Results on :date.', ['date' => self::local((int) $vote['ends'], PaywarrSeasons::t('M j, H:i'))]);
        if ($mine !== null && isset($options[$mine])) {
            return $html . '<p class="pws-vote-note" role="status">' . $e(PaywarrSeasons::t('Thank you! You voted for ":option".', ['option' => $options[$mine]])) . ' ' . $e($until) . '</p></div></section>';
        }
        if (!$may) {
            return $html . '<p class="pws-vote-note">' . $e(PaywarrSeasons::t('Customers with an active subscription can vote.')) . ' ' . $e($until) . '</p></div></section>';
        }
        $html .= '<form method="post" action="' . $e($action) . '" class="pws-vote-form"><input type="hidden" name="_token" value="' . $e($csrf) . '">';
        foreach ($options as $i => $option) {
            $html .= '<button type="submit" name="option" value="' . $i . '" class="bg-primary text-white">' . $e($option) . '</button>';
        }

        return $html . '</form><p class="pws-vote-note">' . $e(PaywarrSeasons::t('One vote each.')) . ' ' . $e($until) . '</p></div></section>';
    }

    /** The cards' look; the colours are the theme's own classes (bg-primary and so on), as on the Christmas calendar's card. Once per page. */
    public static function styles(): string
    {
        return '<style>
.pws-event{display:flex;gap:1rem;align-items:center;flex-wrap:wrap;border-radius:1rem;padding:1.1rem 1.3rem;margin:1.5rem 0}
.pws-event-emoji{font-size:2.2rem;line-height:1}
.pws-event-body{flex:1 1 16rem;min-width:0}
.pws-event h2{margin:0;font-size:1.15rem;font-weight:700}
.pws-event p{margin:.3rem 0 0;opacity:.85}
.pws-event-button,.pws-vote-form button{display:inline-flex;align-items:center;gap:.35rem;padding:.55rem 1rem;border-radius:.7rem;font-weight:600;text-decoration:none;border:0;cursor:pointer}
.pws-event-button:focus-visible,.pws-vote-form button:focus-visible{outline:2px solid currentColor;outline-offset:2px}
.pws-vote-form{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.7rem}
.pws-vote-note{font-size:.9rem}
.pws-vote-result{list-style:none;margin:.6rem 0 0;padding:0;display:grid;gap:.4rem}
.pws-vote-result li{display:grid;grid-template-columns:minmax(6rem,1fr) 2fr 3rem;gap:.6rem;align-items:center}
.pws-vote-result .pws-top{font-weight:700}
.pws-bar{height:.55rem;border-radius:9rem;background:rgba(127,127,127,.2);overflow:hidden}
.pws-bar i{display:block;height:100%}
@media (max-width:30rem){.pws-vote-result li{grid-template-columns:1fr 3rem}.pws-vote-result .pws-bar{grid-column:1/-1;order:3}}
</style>';
    }
}
