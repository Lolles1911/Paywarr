<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use App\Events\InvoiceItem\Creating as InvoiceItemCreating;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\Property;
use App\Models\Service;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

/**
 * The Christmas calendar in the shop: /christmas-calendar, a menu item and a
 * dashboard card in December, the gifts, and the discount on the next
 * invoice. Only customers with a paid, active Paywarr subscription open doors.
 *
 * Stored in Paymenter's properties table:
 *   the plan              model "paywarr-seasons" 0, key "calendar-plan"
 *   doors a customer opened  on the user, key "seasons_calendar_<year>"
 *   a discount waiting    on the user, key "seasons_calendar_discount"
 */
class ChristmasCalendar
{
    public const PLAN_KEY = 'calendar-plan';

    public const OPENED_KEY = 'seasons_calendar_';

    public const DISCOUNT_KEY = 'seasons_calendar_discount';

    private const ICONS = ['days' => '📅', 'requests' => '🎬', 'discount' => '🏷️', 'friend' => '🎁', 'note' => '⭐'];

    private static ?PaywarrSeasons $extension = null;

    private static bool $registered = false;

    /** From PaywarrSeasons::boot(): the page, the menu item, the card and the discount. */
    public static function register(PaywarrSeasons $extension): void
    {
        self::$extension = $extension;
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Route::middleware(['web', 'auth'])->group(function () {
            Route::get('/christmas-calendar', [self::class, 'page'])->name('seasons.calendar');
            Route::post('/christmas-calendar/open/{day}', [self::class, 'openDoor'])
                ->whereNumber('day')->middleware('throttle:20,1')->name('seasons.calendar.open');
        });

        Event::listen('navigation.dashboard', fn () => [
            'name' => PaywarrSeasons::t('Christmas calendar'),
            'route' => 'seasons.calendar',
            'icon' => 'ri-gift',
            'priority' => 25,
            'condition' => Auth::check() && self::showFor(Auth::user()),
        ]);
        Event::listen('pages.dashboard', fn () => self::card());

        // The next invoice of a customer with a discount from a door is cheaper, once.
        Event::listen(InvoiceItemCreating::class, function (InvoiceItemCreating $event) {
            try {
                self::discountItem($event->invoiceItem);
            } catch (Throwable $e) {
                Log::warning('Paywarr Seasons: Christmas calendar discount not given: ' . $e->getMessage());
            }
        });
    }

    public static function enabled(): bool
    {
        return self::$extension !== null && filter_var(self::$extension->config('calendar') ?? false, FILTER_VALIDATE_BOOLEAN)
            && class_exists(Wizarr::class);
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', PaywarrSeasons::zone());
    }

    /** Whether the menu item and the card show: on, December, a subscriber. Kept 5 minutes. */
    private static function showFor(?User $user): bool
    {
        if (!$user || !self::enabled() || !Calendar::isOpen(self::now())) {
            return false;
        }

        return (bool) Cache::remember('seasons:calendar-for:' . $user->id, 300, fn () => self::subscription($user) !== null);
    }

    /* ---------------- stored ---------------- */

    /** @return array<int, array{type: string, amount: int, text: string}> */
    public static function plan(): array
    {
        return Calendar::plan(self::storeGet(self::PLAN_KEY));
    }

    /** Saves one door; null for every door puts the ready plan back. */
    public static function saveDoor(int $day, array $door): void
    {
        if (!isset(Calendar::READY_PLAN[$day]) || !Calendar::valid($door)) {
            throw new \InvalidArgumentException('Not a valid door.');
        }
        $plan = self::plan();
        $plan[$day] = Calendar::clean($door);
        self::storePut(self::PLAN_KEY, $plan);
    }

    public static function useReadyPlan(): void
    {
        Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', self::PLAN_KEY)->delete();
    }

    /** The doors a customer opened in a year: day => what they got. */
    public static function opened(User $user, int $year): array
    {
        $value = $user->properties()->where('key', self::OPENED_KEY . $year)->value('value');
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? array_filter($decoded, 'is_array') : [];
    }

    /** How many customers opened each door in a year, for the admin page. */
    public static function openedCounts(int $year): array
    {
        $counts = array_fill(1, 24, 0);
        $people = 0;
        foreach (Property::where('model_type', (new User)->getMorphClass())->where('key', self::OPENED_KEY . $year)->pluck('value') as $value) {
            $people++;
            foreach (array_keys((array) json_decode((string) $value, true)) as $day) {
                if (isset($counts[(int) $day])) {
                    $counts[(int) $day]++;
                }
            }
        }

        return ['doors' => $counts, 'people' => $people];
    }

    /** @return array{percent: int, until: int}|null */
    public static function pendingDiscount(User $user, ?int $now = null): ?array
    {
        $decoded = json_decode((string) $user->properties()->where('key', self::DISCOUNT_KEY)->value('value'), true);
        if (!is_array($decoded) || (int) ($decoded['until'] ?? 0) <= ($now ?? time()) || (int) ($decoded['percent'] ?? 0) < 1) {
            return null;
        }

        return ['percent' => (int) $decoded['percent'], 'until' => (int) $decoded['until']];
    }

    private static function storeGet(string $key): ?array
    {
        try {
            $decoded = json_decode((string) Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', $key)->value('value'), true);
        } catch (Throwable $e) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private static function storePut(string $key, array $value): void
    {
        Property::updateOrCreate(['model_type' => 'paywarr-seasons', 'model_id' => 0, 'key' => $key],
            ['name' => 'Paywarr Seasons: ' . $key, 'value' => json_encode($value)]);
    }

    /* ---------------- who ---------------- */

    /**
     * The subscription a customer's gifts go to: active, on a Paywarr
     * product, paid at least once (no trials or free access), not a gift
     * card or request top-up; the one that renews first. Null: no doors.
     */
    public static function subscription(User $user): ?Service
    {
        if (!class_exists(Wizarr::class)) {
            return null;
        }
        $wizarr = new Wizarr([]);
        $services = Service::where('user_id', $user->id)->where('status', 'active')->whereNotNull('expires_at')
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'Wizarr'))
            ->whereHas('invoices', fn ($q) => $q->where('status', 'paid'))
            ->with('product.settings')->orderBy('expires_at')->get();
        foreach ($services as $service) {
            $settings = \App\Helpers\ExtensionHelper::settingsToArray($service->product->settings ?? []);
            if ($wizarr->isTrial($settings) || $wizarr->isGift($settings) || $wizarr->isTopUp($settings)) {
                continue;
            }

            return $service;
        }

        return null;
    }

    /* ---------------- opening a door ---------------- */

    /** POST /christmas-calendar/open/{day}; the result is read back from what is stored (no session flash, which a page's polling can take). */
    public static function openDoor(int $day)
    {
        abort_unless(self::enabled(), 404);
        $user = Auth::user();
        try {
            self::open($user, $day, self::now());

            return redirect()->route('seasons.calendar', ['opened' => $day]);
        } catch (CalendarRefused $e) {
            return redirect()->route('seasons.calendar', ['refused' => $e->reason, 'door' => $day]);
        } catch (Throwable $e) {
            Log::warning('Paywarr Seasons: door ' . $day . ' for user ' . $user->id . ' not opened: ' . $e->getMessage());

            return redirect()->route('seasons.calendar', ['refused' => 'stuck', 'door' => $day]);
        }
    }

    /** What the customer reads when a door does not open. */
    public static function refusal(string $reason, int $day): string
    {
        return match ($reason) {
            'later' => PaywarrSeasons::t('Door :day opens on December :day.', ['day' => $day]),
            'closed' => PaywarrSeasons::t('The calendar is open from December 1 to 31.'),
            'opened' => PaywarrSeasons::t('You opened this door already.'),
            'subscribers' => PaywarrSeasons::t('The calendar is for customers with an active subscription.'),
            default => PaywarrSeasons::t('The door is stuck. Try again in a moment; if it stays stuck, contact us.'),
        };
    }

    /**
     * Opens door $day for a customer and gives what is behind it. One at a
     * time per customer; a door opened before gives nothing again.
     *
     * @return string what the customer got
     *
     * @throws CalendarRefused with the reason: later, closed, opened or subscribers
     */
    public static function open(User $user, int $day, DateTimeImmutable $now): string
    {
        if (!Calendar::canOpen($day, $now)) {
            throw new CalendarRefused(Calendar::isOpen($now) && $day >= 1 && $day <= 24 ? 'later' : 'closed');
        }
        $year = (int) $now->format('Y');

        return Cache::lock('seasons:calendar:' . $user->id, 30)->block(10, function () use ($user, $day, $now, $year) {
            if (isset(self::opened($user, $year)[$day])) {
                throw new CalendarRefused('opened');
            }
            $service = self::subscription($user);
            if ($service === null) {
                throw new CalendarRefused('subscribers');
            }
            $door = self::plan()[$day];
            $got = self::give($user, $service, $door, $now->getTimestamp());
            $opened = self::opened($user, $year);
            $opened[$day] = ['type' => $door['type'], 'amount' => $door['amount'], 'text' => $door['text'], 'got' => $got['text'], 'code' => $got['code'] ?? null, 'at' => $now->getTimestamp()];
            ksort($opened);
            $user->properties()->updateOrCreate(['key' => self::OPENED_KEY . $year], ['name' => 'Christmas calendar ' . $year, 'value' => json_encode($opened)]);
            Log::info('Paywarr Seasons: user ' . $user->id . ' opened door ' . $day . ' (' . $door['type'] . ' ' . $door['amount'] . ').');

            return $got['text'];
        });
    }

    /** @return array{text: string, code?: string} */
    private static function give(User $user, Service $service, array $door, int $now): array
    {
        $amount = (int) $door['amount'];
        $date = fn (int $time) => date(PaywarrSeasons::t('M j, Y'), $time);
        switch ($door['type']) {
            case 'requests':
                $wizarr = new Wizarr([]);
                if (method_exists($wizarr, 'giftExtraRequests') && $wizarr->giftExtraRequests($user->id, $amount, Calendar::REQUEST_DAYS, null, $now) !== null) {
                    return ['text' => PaywarrSeasons::t(':n free requests, to use within :days days.', ['n' => $amount, 'days' => Calendar::REQUEST_DAYS])];
                }
                // No request package with a limit: a day instead.
                $service = self::giveDays($service, 1);

                return ['text' => PaywarrSeasons::t('Your requests have no limit already, so you get a free day instead: your subscription now renews on :date.', ['date' => $date(strtotime((string) $service->expires_at))])];
            case 'days':
                $service = self::giveDays($service, $amount);

                return ['text' => PaywarrSeasons::t(':n free day(s): your subscription now renews on :date.', ['n' => $amount, 'date' => $date(strtotime((string) $service->expires_at))])];
            case 'discount':
                // Until the next renewal has been invoiced, and at least VALID_DAYS.
                $until = max($now + Calendar::VALID_DAYS * 86400, (int) strtotime((string) $service->expires_at) + 7 * 86400);
                $kept = Calendar::betterDiscount(self::pendingDiscount($user, $now), $amount, $until, $now);
                $user->properties()->updateOrCreate(['key' => self::DISCOUNT_KEY], ['name' => 'Christmas calendar discount', 'value' => json_encode($kept)]);

                return ['text' => $kept['percent'] === $amount
                    ? PaywarrSeasons::t(':percent% off your next invoice. It is taken off by itself.', ['percent' => $amount])
                    : PaywarrSeasons::t(':percent% off, but you have :kept% off your next invoice already; the bigger discount is kept.', ['percent' => $amount, 'kept' => $kept['percent']])];
            case 'friend':
                $code = self::friendCode($amount, $now + Calendar::VALID_DAYS * 86400);

                return ['text' => PaywarrSeasons::t('A code for a friend: :percent% off their first period, until :date.', ['percent' => $amount, 'date' => $date($now + Calendar::VALID_DAYS * 86400)]), 'code' => $code];
            default:
                return ['text' => ''];
        }
    }

    private static function giveDays(Service $service, int $days): Service
    {
        (new Wizarr([]))->forService($service)->adminGiveDays($service, $days, false);

        return $service->fresh() ?? $service;
    }

    /** A one-time code for a new subscription, e.g. XMAS-K7QF-29PD. */
    private static function friendCode(int $percent, int $until): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = 'XMAS-';
            for ($i = 0; $i < 8; $i++) {
                $code .= ($i === 4 ? '-' : '') . $letters[random_int(0, strlen($letters) - 1)];
            }
        } while (Coupon::where('code', $code)->exists());

        $coupon = Coupon::create(['type' => 'percentage', 'applies_to' => 'price', 'code' => $code, 'value' => $percent,
            'recurring' => 1, 'max_uses' => 1, 'max_uses_per_user' => 1,
            'starts_at' => date('Y-m-d H:i:s'), 'expires_at' => date('Y-m-d H:i:s', $until)]);
        $wizarr = new Wizarr([]);
        $products = method_exists($wizarr, 'giftableProductIds') && is_callable([$wizarr, 'giftableProductIds'])
            ? $wizarr->giftableProductIds()
            : Product::whereHas('server', fn ($q) => $q->where('extension', 'Wizarr'))->pluck('id')->all();
        if ($products) {
            $coupon->products()->sync($products);
        }

        return $code;
    }

    /**
     * InvoiceItem "creating": a renewal of a Paywarr subscription for a
     * customer with a discount from a door is cheaper, once.
     */
    public static function discountItem($item, ?int $now = null): void
    {
        if (($item->reference_type ?? null) !== Service::class || !($service = $item->reference) || (float) $item->price <= 0
            || ($service->product?->server?->extension ?? null) !== 'Wizarr' || !($user = $service->user)) {
            return;
        }
        $discount = self::pendingDiscount($user, $now);
        if ($discount === null) {
            return;
        }
        $item->price = Calendar::discounted((float) $item->price, $discount['percent']);
        $item->description = trim((string) $item->description) . ' (' . PaywarrSeasons::t('Christmas calendar') . ': -' . $discount['percent'] . '%)';
        $user->properties()->where('key', self::DISCOUNT_KEY)->delete();
        Log::info('Paywarr Seasons: Christmas calendar discount of ' . $discount['percent'] . '% on service ' . $service->id . '.');
    }

    /* ---------------- pages ---------------- */

    /** GET /christmas-calendar */
    public static function page()
    {
        abort_unless(self::enabled(), 404);
        $user = Auth::user();
        $now = self::now();
        $subscriber = self::subscription($user) !== null;
        $opened = self::opened($user, (int) $now->format('Y'));
        $just = (int) request()->query('opened', 0);
        $notice = isset($opened[$just]) ? (string) (($opened[$just]['got'] ?? '') ?: ($opened[$just]['text'] ?? '')) : '';
        $refused = (string) request()->query('refused', '');
        $error = $refused !== '' ? self::refusal($refused, (int) request()->query('door', 0)) : '';
        $body = self::doors(self::plan(), $opened, $now, $subscriber, isset($opened[$just]) ? $just : null,
            fn (int $day) => route('seasons.calendar.open', ['day' => $day]), csrf_token());
        if ($discount = self::pendingDiscount($user)) {
            $body .= '<p style="margin-top:1.2rem;opacity:.85">🏷️ ' . e(PaywarrSeasons::t('Waiting for your next invoice: :percent% off (until :date).', ['percent' => $discount['percent'], 'date' => date(PaywarrSeasons::t('M j, Y'), $discount['until'])])) . '</p>';
        }
        $title = PaywarrSeasons::t('Christmas calendar');
        $e = fn ($v) => e((string) $v);
        $html = '<div class="container mt-14" style="max-width:52rem"><h1 style="font-size:1.8rem;font-weight:800;margin-bottom:.3rem">🎄 ' . $e($title) . '</h1>'
            . '<p style="opacity:.8;margin-bottom:1rem">' . $e(PaywarrSeasons::t('A door a day from December 1 to 24. Missed one? It stays open for you until December 31.')) . '</p>'
            . ($notice !== '' ? '<p style="padding:.8rem 1rem;border-radius:.7rem;background:rgba(34,197,94,.12);margin-bottom:1rem">' . $e($notice) . '</p>' : '')
            . ($error !== '' ? '<p style="padding:.8rem 1rem;border-radius:.7rem;background:rgba(239,68,68,.12);margin-bottom:1rem">' . $e($error) . '</p>' : '')
            . $body . '</div>';

        return view('layouts.app', ['slot' => new HtmlString($html), 'title' => $title]);
    }

    /**
     * The 24 doors: opened ones show what was behind them, today's and
     * missed ones are buttons, the rest are closed.
     */
    public static function doors(array $plan, array $opened, DateTimeImmutable $now, bool $subscriber, ?int $just, callable $openUrl, string $csrf): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $html = '<style>
.xc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(6.2rem,1fr));gap:.6rem}
.xc-door{position:relative;min-height:6.2rem;border-radius:.8rem;padding:.55rem;display:flex;flex-direction:column;justify-content:space-between;
 background:linear-gradient(145deg,#7f1d1d,#b91c1c);color:#fff;border:2px dashed rgba(255,255,255,.35);box-shadow:0 2px 8px rgba(0,0,0,.25)}
.xc-door.xc-green{background:linear-gradient(145deg,#14532d,#15803d)}
.xc-door .xc-n{font-size:1.7rem;font-weight:800;line-height:1;text-shadow:0 1px 2px rgba(0,0,0,.4)}
.xc-door.xc-24{grid-column:span 2;background:linear-gradient(145deg,#713f12,#ca8a04)}
.xc-door.xc-shut{opacity:.55}
.xc-door button{all:unset;cursor:pointer;position:absolute;inset:0;border-radius:.8rem}
.xc-door button:focus-visible{outline:3px solid #fde047;outline-offset:2px}
.xc-door.xc-ready{animation:xc-glow 2.4s ease-in-out infinite}
.xc-door.xc-open{background:rgba(127,127,127,.12);color:inherit;border:2px solid rgba(127,127,127,.3);box-shadow:none}
.xc-door.xc-open .xc-n{font-size:.95rem;opacity:.6;text-shadow:none}
.xc-gift{font-size:.82rem;line-height:1.25}
.xc-gift code{user-select:all;font-weight:700;font-size:.9rem}
.xc-just{animation:xc-pop .7s ease-out}
@keyframes xc-glow{50%{box-shadow:0 0 0 4px rgba(253,224,71,.55)}}
@keyframes xc-pop{0%{transform:perspective(30rem) rotateY(-80deg);opacity:.3}100%{transform:none;opacity:1}}
@media (prefers-reduced-motion:reduce){.xc-door{animation:none!important}}
</style>';
        if (!$subscriber) {
            $html .= '<p style="padding:.8rem 1rem;border-radius:.7rem;background:rgba(127,127,127,.12);margin-bottom:1rem">' . $e(PaywarrSeasons::t('The doors open for customers with an active, paid subscription.')) . '</p>';
        }
        $html .= '<div class="xc-grid">';
        foreach (Calendar::order((int) $now->format('Y')) as $i => $day) {
            $classes = 'xc-door' . ($i % 3 === 1 ? ' xc-green' : '') . ($day === 24 ? ' xc-24' : '');
            if (isset($opened[$day])) {
                $o = $opened[$day];
                $html .= '<div class="' . $classes . ' xc-open' . ($just === $day ? ' xc-just' : '') . '"><div class="xc-n">' . $day . ' ' . (self::ICONS[$o['type'] ?? 'note'] ?? '⭐') . '</div>'
                    . '<div class="xc-gift">' . $e($o['text'] ?? '') . (($o['code'] ?? '') !== '' ? '<br><code>' . $e($o['code']) . '</code>' : '') . '</div></div>';
            } elseif ($subscriber && Calendar::canOpen($day, $now)) {
                $html .= '<form method="post" action="' . $e($openUrl($day)) . '" class="' . $classes . ' xc-ready"><input type="hidden" name="_token" value="' . $e($csrf) . '">'
                    . '<div class="xc-n">' . $day . '</div><div class="xc-gift">' . $e(PaywarrSeasons::t('Open')) . '</div>'
                    . '<button type="submit" aria-label="' . $e(PaywarrSeasons::t('Open door :day', ['day' => $day])) . '"></button></form>';
            } else {
                $html .= '<div class="' . $classes . ' xc-shut" title="' . $e(PaywarrSeasons::t('Opens on December :day', ['day' => $day])) . '"><div class="xc-n">' . $day . '</div><div class="xc-gift">🔒</div></div>';
            }
        }

        return $html . '</div>';
    }

    /** The card on the dashboard (hook "pages.dashboard"), in December for subscribers. */
    private static function card(): array
    {
        try {
            $user = Auth::user();
            if (!self::showFor($user)) {
                return [];
            }
            $now = self::now();
            $opened = self::opened($user, (int) $now->format('Y'));
            $ready = count(array_filter(range(1, 24), fn ($day) => !isset($opened[$day]) && Calendar::canOpen($day, $now)));
        } catch (Throwable $e) {
            return [];
        }
        $e = fn ($v) => e((string) $v);
        $text = $ready > 0
            ? PaywarrSeasons::t(':n door(s) ready to open.', ['n' => $ready])
            : PaywarrSeasons::t('All doors so far are open. See you tomorrow!');

        return ['view' => new HtmlString('<a href="' . $e(route('seasons.calendar')) . '" class="bg-background-secondary border border-neutral" style="display:flex;gap:1rem;align-items:center;border-radius:1rem;padding:1rem 1.3rem;margin-top:1.5rem">'
            . '<span style="font-size:2rem">🎄</span><span><span style="display:block;font-weight:700;font-size:1.1rem">' . $e(PaywarrSeasons::t('Christmas calendar')) . '</span>'
            . '<span style="opacity:.8">' . $e($text) . '</span></span></a>')];
    }
}
