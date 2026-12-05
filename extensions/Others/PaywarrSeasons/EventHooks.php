<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Event cards and votes in the shop, and the effect preview for admins:
 *   - the event card on the front page (Paywarr's theme: under the top; other
 *     themes: where they show "pages.home") and on the customer's dashboard
 *     (where the Christmas calendar's card is);
 *   - the vote on the dashboard, and POST /paywarr-seasons/vote/{id};
 *   - GET /paywarr-seasons/preview: a sample page with an effect, for the
 *     admin page "Effects" (admins only).
 * A card or vote that can't be shown is left out; it never stops a page.
 */
final class EventHooks
{
    private static bool $registered = false;

    private static bool $styled = false;

    public static function register(PaywarrSeasons $extension): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Route::middleware(['web', 'auth'])->group(function () use ($extension) {
            Route::post('/paywarr-seasons/vote/{id}', [self::class, 'vote'])->where('id', '[a-f0-9]{12}')
                ->middleware('throttle:10,1,paywarr-seasons-vote')->name('paywarr-seasons.vote');
            Route::get('/paywarr-seasons/preview', fn () => self::preview($extension))->middleware('throttle:60,1,paywarr-seasons-preview')->name('paywarr-seasons.preview');
        });

        // Paywarr's theme has a place right under the top of the front page; other themes get the card where they show pages.home.
        Event::listen('pages.home.top', fn () => self::shopCard());
        Event::listen('pages.home', fn () => self::themeHasTop() ? [] : self::shopCard());
        Event::listen('pages.dashboard', fn () => self::dashboard());
    }

    private static function themeHasTop(): bool
    {
        return (string) (function_exists('config') ? config('settings.theme', 'default') : 'default') === 'paywarr';
    }

    private static function shopCard(): array
    {
        try {
            $card = Events::card(EventStore::all('card'), time(), 'shop');
        } catch (Throwable $e) {
            return [];
        }

        return $card ? ['view' => new HtmlString(self::styled() . Events::cardHtml($card, 'shop'))] : [];
    }

    /** The dashboard: the event card, then the vote. */
    private static function dashboard(): array
    {
        $html = '';
        try {
            $now = time();
            if ($card = Events::card(EventStore::all('card'), $now, 'dashboard')) {
                $html .= Events::cardHtml($card, 'dashboard');
            }
            $user = Auth::user();
            if ($user && ($vote = Events::vote(EventStore::all('vote'), $now))) {
                $open = Events::running($vote, $now);
                $message = (string) session()->get('paywarr-seasons-vote', '');
                $html .= ($message !== '' ? '<p class="pws-vote-note" role="alert">' . e(self::refusal($message)) . '</p>' : '')
                    . Events::voteHtml($vote, $now, EventStore::myVote($user, $vote['id']),
                        !$open || empty($vote['subscribers']) || EventStore::subscriber($user),
                        route('paywarr-seasons.vote', ['id' => $vote['id']]), csrf_token(), $open ? [] : EventStore::counts($vote['id']));
            }
        } catch (Throwable $e) {
            // What was made so far still shows.
        }

        return $html !== '' ? ['view' => new HtmlString(self::styled() . $html)] : [];
    }

    private static function styled(): string
    {
        if (self::$styled) {
            return '';
        }
        self::$styled = true;

        return Events::styles();
    }

    /** POST /paywarr-seasons/vote/{id} */
    public static function vote(string $id)
    {
        $option = request()->input('option');
        $result = is_scalar($option) && ctype_digit((string) $option)
            ? EventStore::vote(Auth::user(), $id, (int) $option, time())
            : 'option';
        $back = redirect()->to(route('dashboard') . '#pws-vote');

        return $result === 'voted' ? $back : $back->with('paywarr-seasons-vote', $result);
    }

    public static function refusal(string $reason): string
    {
        return match ($reason) {
            'voted_before' => PaywarrSeasons::t('You have already voted.'),
            'not_allowed' => PaywarrSeasons::t('Customers with an active subscription can vote.'),
            'option' => PaywarrSeasons::t('Choose one of the answers.'),
            default => PaywarrSeasons::t('The vote is closed.'),
        };
    }

    /**
     * GET /paywarr-seasons/preview?date=Y-m-d&effect=&amount=: a sample page
     * with the effect that date has (or the one asked for), even for an admin
     * whose device asks for less motion or who turned effects off.
     */
    public static function preview(PaywarrSeasons $extension)
    {
        abort_unless((bool) Auth::user()?->hasPermission('admin.services.view'), 403);
        $date = (string) request()->query('date', '');
        $effect = (string) request()->query('effect', '');
        $amount = (string) request()->query('amount', '');
        $chosen = $extension->effectOnDate(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : date('Y-m-d'));
        $effect = array_key_exists($effect, PaywarrSeasons::EFFECTS) ? $effect : $chosen['effect'];
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $body = $effect === ''
            ? '<p class="note">No effect that day (Effect is Off and nothing is planned).</p>'
            : $extension->html($effect, ['amount' => $amount, 'preview' => true, 'toggle' => false]);
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>Effect preview</title><style>body{margin:0;font:15px/1.5 system-ui,sans-serif;background:#12101c;color:#eee;min-height:100vh}'
            . 'header{padding:14px 18px;border-bottom:1px solid #2a2640;font-weight:700}main{padding:18px;display:grid;gap:14px;grid-template-columns:repeat(auto-fill,minmax(220px,1fr))}'
            . '.box{background:#1c1930;border:1px solid #2a2640;border-radius:14px;padding:16px;min-height:120px}.note{padding:18px;opacity:.8}</style></head><body>'
            . '<header>' . $e(config('app.name', 'Shop')) . ' · ' . $e($chosen['why']) . '</header><main>'
            . str_repeat('<div class="box">A part of the page</div>', 6) . '</main>' . $body . '</body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'X-Frame-Options' => 'SAMEORIGIN', 'Cache-Control' => 'no-store']);
    }
}
