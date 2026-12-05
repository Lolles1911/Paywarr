<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * "What's new" for customers: news the admin writes (a new app guide, a new
 * server, a change), at /paywarr/whats-new, newest first. What came since the
 * customer last looked is marked new, and the dashboard says how much. Unlike
 * an event card, news stays to be found again.
 *
 * Stored in Paywarr's store under "whats-new" (a list of id, title, text,
 * link, link_text, published); when a customer last looked, on the user as
 * "paywarr_whats_new_seen". New customers start from their sign-up, so old
 * news isn't new to them. Part of Wizarr (Paywarr).
 */
trait WhatsNew
{
    public const WHATS_NEW_SEEN = 'paywarr_whats_new_seen';

    /** All news, newest first. */
    public static function whatsNew(): array
    {
        $items = array_values(array_filter((array) self::storeGet('whats-new', []), fn ($item) => is_array($item) && trim((string) ($item['title'] ?? '')) !== ''));
        usort($items, fn ($a, $b) => (int) ($b['published'] ?? 0) <=> (int) ($a['published'] ?? 0));

        return $items;
    }

    /** The news customers see at a moment: published by then, newest first. */
    public static function publishedNews(array $items, int $now): array
    {
        return array_values(array_filter($items, fn ($item) => (int) ($item['published'] ?? 0) > 0 && (int) $item['published'] <= $now));
    }

    /** How many of the news are newer than $seen. */
    public static function unseenNews(array $published, int $seen): int
    {
        return count(array_filter($published, fn ($item) => (int) $item['published'] > $seen));
    }

    /** When the customer last looked: the stored moment, else their sign-up. */
    public static function newsSeen($user): int
    {
        try {
            $seen = (int) $user->properties()->where('key', self::WHATS_NEW_SEEN)->value('value');
        } catch (Throwable $e) {
            $seen = 0;
        }

        return $seen > 0 ? $seen : (int) (strtotime((string) ($user->created_at ?? '')) ?: 0);
    }

    /** A link a news item may have: an http(s) address or a path in the shop; else ''. */
    public static function newsLink(string $link): string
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

    /** Adds a news item, or replaces the one with its id; returns it. */
    public static function saveNews(array $data, ?string $id = null): array
    {
        $item = [
            'id' => $id ?: bin2hex(random_bytes(6)),
            'title' => mb_substr(trim((string) ($data['title'] ?? '')), 0, 120),
            'text' => mb_substr(trim((string) ($data['text'] ?? '')), 0, 2000),
            'link' => self::newsLink((string) ($data['link'] ?? '')),
            'link_text' => mb_substr(trim((string) ($data['link_text'] ?? '')), 0, 40),
            'published' => is_numeric($data['published'] ?? null) ? (int) $data['published'] : ((int) strtotime((string) ($data['published'] ?? '')) ?: time()),
        ];
        $items = array_values(array_filter(self::whatsNew(), fn ($old) => ($old['id'] ?? null) !== $item['id']));
        $items[] = $item;
        self::storePut('whats-new', $items);
        self::newsChanged();

        return $item;
    }

    public static function deleteNews(string $id): void
    {
        self::storePut('whats-new', array_values(array_filter(self::whatsNew(), fn ($item) => ($item['id'] ?? null) !== $id)));
        self::newsChanged();
    }

    /** News written, changed or deleted: every customer's count is worked out again. */
    private static function newsChanged(): void
    {
        try {
            Cache::forever('wizarr:news-version', bin2hex(random_bytes(4)));
        } catch (Throwable $e) {
            // The counts catch up within 5 minutes.
        }
    }

    private static function newsCountKey(int|string $userId): string
    {
        return 'wizarr:news-unseen:' . $userId . ':' . (string) Cache::get('wizarr:news-version', '0');
    }

    /** The news as HTML, the ones newer than $seen marked new. Everything escaped. */
    public static function whatsNewHtml(array $published, int $seen): string
    {
        $e = fn ($v) => e((string) $v);
        if ($published === []) {
            return '<p style="opacity:.8">' . $e(self::t('Nothing yet. News about the service shows up here.')) . '</p>';
        }
        $html = '<ol class="pw-news" style="list-style:none;margin:0;padding:0;display:grid;gap:.8rem">';
        foreach ($published as $item) {
            $new = (int) $item['published'] > $seen;
            $link = self::newsLink((string) ($item['link'] ?? ''));
            $external = $link !== '' && $link[0] !== '/';
            $html .= '<li class="bg-background-secondary border border-neutral pw-news-item' . ($new ? ' pw-news-new' : '') . '" style="border-radius:1rem;padding:1rem 1.2rem">'
                . '<div style="display:flex;gap:.6rem;align-items:baseline;flex-wrap:wrap"><h2 style="font-size:1.1rem;font-weight:700;margin:0">' . $e($item['title']) . '</h2>'
                . ($new ? '<span class="bg-primary text-white" style="font-size:.72rem;font-weight:700;border-radius:9rem;padding:.1rem .5rem">' . $e(self::t('New')) . '</span>' : '')
                . '<time datetime="' . $e(date('c', (int) $item['published'])) . '" style="font-size:.85rem;opacity:.7;margin-left:auto">' . $e(date(self::t('M j, Y'), (int) $item['published'])) . '</time></div>'
                . (trim((string) ($item['text'] ?? '')) !== '' ? '<div style="margin-top:.4rem;opacity:.9">' . implode('', array_map(fn ($p) => '<p style="margin:.3rem 0">' . nl2br($e(trim($p))) . '</p>', array_filter(preg_split('/\n\s*\n/', trim((string) $item['text']))))) . '</div>' : '')
                . ($link !== '' ? '<a href="' . $e($link) . '"' . ($external ? ' target="_blank" rel="noopener"' : '') . ' style="display:inline-block;margin-top:.5rem;font-weight:600;text-decoration:underline">'
                    . $e(trim((string) ($item['link_text'] ?? '')) ?: self::t('Read more')) . ($external ? ' ↗' : ' →') . '</a>' : '')
                . '</li>';
        }

        return $html . '</ol>';
    }

    /** GET /paywarr/whats-new: the news; what came since the last visit is marked, then counts as seen. */
    public function whatsNewPage()
    {
        $user = Auth::user();
        $now = time();
        $published = self::publishedNews(self::whatsNew(), $now);
        $seen = self::newsSeen($user);
        $user->properties()->updateOrCreate(['key' => self::WHATS_NEW_SEEN], ['name' => 'What\'s new: seen', 'value' => (string) $now]);
        Cache::forget(self::newsCountKey($user->id));

        return view('layouts.app', ['slot' => new HtmlString($this->pageFrame(self::t('What\'s new'), self::whatsNewHtml($published, $seen))), 'title' => self::t('What\'s new')]);
    }

    /** How many news the customer hasn't seen; kept 5 minutes, until they look or the news change. */
    public function unseenNewsFor($user): int
    {
        if (!$user) {
            return 0;
        }

        return (int) Cache::remember(self::newsCountKey($user->id), 300,
            fn () => self::unseenNews(self::publishedNews(self::whatsNew(), time()), self::newsSeen($user)));
    }

    public function whatsNewUrl(): string
    {
        return $this->routeOr('extensions.wizarr.whats-new', '/paywarr/whats-new');
    }
}
