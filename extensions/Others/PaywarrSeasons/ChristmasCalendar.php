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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

/**
 * The Christmas calendar in the shop: /christmas-calendar, a menu item and a
 * dashboard card in December, the gifts, and the discount on the next
 * invoice. Who opens doors is chosen on the admin page (rules()): customers
 * with a paid, active Paywarr subscription, and if chosen also trials, free
 * access and gift cards, only some products, or everyone with an account.
 *
 * Stored in Paymenter's properties table:
 *   the plan of a year    model "paywarr-seasons" 0, key "calendar-plan-<year>"
 *                         ("calendar-plan": the plan from before plans per year)
 *   who and which gifts   model "paywarr-seasons" 0, key "calendar-rules"
 *   doors a customer opened  on the user, key "seasons_calendar_<year>"
 *   a discount            on the user, key "seasons_calendar_discount"
 *                         (waiting, or used: then with the invoice it went on)
 */
class ChristmasCalendar
{
    public const PLAN_KEY = 'calendar-plan';

    public const RULES_KEY = 'calendar-rules';

    public const OPENED_KEY = 'seasons_calendar_';

    public const DISCOUNT_KEY = 'seasons_calendar_discount';

    private const ICONS = ['days' => '📅', 'requests' => '🎬', 'discount' => '🏷️', 'friend' => '🎁', 'code' => '🎟️', 'surprise' => '🎲', 'note' => '⭐'];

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
                ->whereNumber('day')->middleware('throttle:20,1,paywarr-seasons-calendar')->name('seasons.calendar.open');
        });

        Event::listen('navigation.dashboard', fn () => [
            'name' => PaywarrSeasons::t('Christmas calendar'),
            'route' => 'seasons.calendar',
            'icon' => 'ri-gift',
            'priority' => 25,
            'condition' => Auth::check() && self::showFor(Auth::user()),
        ]);
        Event::listen('pages.dashboard', fn () => self::card());

        // The next invoice of a customer with a discount from a door is cheaper, once. Never stops the invoice.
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

    /** Whether the menu item and the card show: on, December, someone who may open doors. Kept 5 minutes. */
    private static function showFor(?User $user): bool
    {
        if (!$user || !self::enabled() || !Calendar::isOpen(self::now())) {
            return false;
        }
        $rules = self::rules();

        return (bool) Cache::remember('seasons:calendar-for:' . $user->id . ':' . md5((string) json_encode($rules)), 300, fn () => self::mayOpen($user, $rules));
    }

    /* ---------------- stored ---------------- */

    /**
     * The plan of a year (this year by default): its own, else the newest
     * earlier year's, else the plan from before plans per year, else the
     * ready plan. So a plan carries on into the next December until that
     * year gets its own.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function plan(?int $year = null): array
    {
        $year ??= (int) self::now()->format('Y');
        $years = array_filter(self::planYears(), fn (int $y) => $y <= $year);

        return Calendar::plan(self::storeGet($years ? self::PLAN_KEY . '-' . max($years) : self::PLAN_KEY));
    }

    /** The years with a plan of their own. @return int[] */
    public static function planYears(): array
    {
        try {
            $keys = Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', 'like', self::PLAN_KEY . '-%')->pluck('key')->all();
        } catch (Throwable $e) {
            return [];
        }
        $years = array_map(fn ($key) => (int) substr((string) $key, strlen(self::PLAN_KEY) + 1), $keys);

        return array_values(array_filter($years, fn (int $y) => $y >= 2000 && $y <= 2100));
    }

    /** Saves one door of a year's plan (this year by default). */
    public static function saveDoor(int $day, array $door, ?int $year = null): void
    {
        if (!isset(Calendar::READY_PLAN[$day]) || !Calendar::valid($door)) {
            throw new \InvalidArgumentException('Not a valid door.');
        }
        $year ??= (int) self::now()->format('Y');
        $plan = self::plan($year);
        $plan[$day] = Calendar::clean($door);
        self::storePut(self::PLAN_KEY . '-' . $year, $plan);
    }

    /** A year's plan becomes a copy of another year's (or the ready plan, with $from null). */
    public static function copyPlan(?int $from, int $to): void
    {
        self::storePut(self::PLAN_KEY . '-' . $to, $from === null ? Calendar::plan(null) : self::plan($from));
    }

    /** @return array{trial: bool, free: bool, everyone: bool, products: int[], off: string[], catch_up: bool, eve_rare: bool} */
    public static function rules(): array
    {
        return Calendar::rules(self::storeGet(self::RULES_KEY));
    }

    /** Saves who and which gifts; the gift pool stays unless $rules has one. */
    public static function saveRules(array $rules): void
    {
        self::storePut(self::RULES_KEY, Calendar::rules($rules + ['pool' => self::rules()['pool']]));
    }

    /** Saves the gift pool (Random doors and "Shuffle" draw from it). */
    public static function savePool(array $pool): void
    {
        if (!Calendar::validPool($pool)) {
            throw new \InvalidArgumentException('Not a valid gift pool.');
        }
        self::storePut(self::RULES_KEY, Calendar::rules(['pool' => $pool] + self::rules()));
    }

    /**
     * "Shuffle" for a year's plan: new gifts from the pool behind the doors
     * no customer opened yet (and not behind greeting-only doors with
     * $keepGreetings). $perCustomer: Random doors; else gifts drawn now.
     *
     * @return array{shuffled: int, kept: int}
     */
    public static function shufflePlan(int $year, bool $perCustomer, bool $keepGreetings): array
    {
        $plan = self::plan($year);
        $counts = self::openedCounts($year)['doors'];
        $days = array_values(array_filter(array_keys($plan), fn (int $day) => ($counts[$day] ?? 0) === 0 && !($keepGreetings && $plan[$day]['type'] === 'note')));
        $plan = Calendar::shuffle($plan, self::rules(), $days, $perCustomer, fn (int $min, int $max) => random_int($min, $max));
        self::storePut(self::PLAN_KEY . '-' . $year, array_map(fn (array $door) => Calendar::clean($door), $plan));

        return ['shuffled' => count($days), 'kept' => 24 - count($days)];
    }

    /** A year's plan (this year by default) is the ready plan again. */
    public static function useReadyPlan(?int $year = null): void
    {
        self::copyPlan(null, $year ?? (int) self::now()->format('Y'));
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

    /**
     * The discount waiting for the customer's next invoice; null when there
     * is none, it ran out or it was used. $lock: read it locked, in a transaction.
     *
     * @return array{percent: int, until: int}|null
     */
    public static function pendingDiscount(User $user, ?int $now = null, bool $lock = false): ?array
    {
        $decoded = self::storedDiscount($user, $lock);
        if ($decoded === null || isset($decoded['used_at']) || (int) ($decoded['until'] ?? 0) <= ($now ?? time()) || (int) ($decoded['percent'] ?? 0) < 1) {
            return null;
        }

        return ['percent' => (int) $decoded['percent'], 'until' => (int) $decoded['until']];
    }

    /**
     * The customer's last discount from a door as stored, with its state:
     * waiting, used (on which invoice) or expired. Null: none.
     *
     * @return array{percent: int, until: int, state: string, used_at?: int, invoice_id?: int}|null
     */
    public static function discountStatus(User $user, ?int $now = null): ?array
    {
        $stored = self::storedDiscount($user);
        if ($stored === null) {
            return null;
        }
        $state = isset($stored['used_at']) ? 'used' : ((int) ($stored['until'] ?? 0) <= ($now ?? time()) ? 'expired' : 'waiting');

        return ['percent' => (int) ($stored['percent'] ?? 0), 'until' => (int) ($stored['until'] ?? 0), 'state' => $state]
            + array_map('intval', array_intersect_key($stored, ['used_at' => 1, 'invoice_id' => 1]));
    }

    private static function storedDiscount(User $user, bool $lock = false): ?array
    {
        $query = $user->properties()->where('key', self::DISCOUNT_KEY);
        $decoded = json_decode((string) ($lock ? $query->lockForUpdate() : $query)->value('value'), true);

        return is_array($decoded) ? $decoded : null;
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
     * product, never a request top-up, and allowed by the rules (paid, or a
     * trial, free access or a gift card where those are on; the chosen
     * products); a paid one before the others, then the one that renews
     * first. Null: none.
     */
    public static function subscription(User $user, ?array $rules = null): ?Service
    {
        if (!class_exists(Wizarr::class)) {
            return null;
        }
        $rules ??= self::rules();
        $wizarr = new Wizarr([]);
        $services = Service::where('user_id', $user->id)->where('status', 'active')->whereNotNull('expires_at')
            ->whereHas('product.server', fn ($q) => $q->where('extension', 'Wizarr'))
            ->withCount(['invoices as paid_invoices' => fn ($q) => $q->where('status', 'paid')])
            ->with('product.settings')->orderBy('expires_at')->get();
        $found = null;
        foreach ($services as $service) {
            $settings = \App\Helpers\ExtensionHelper::settingsToArray($service->product->settings ?? []);
            if ($wizarr->isTopUp($settings)) {
                continue;
            }
            $kind = match (true) {
                $wizarr->isTrial($settings) => 'trial',
                $wizarr->isGift($settings) => 'gift',
                (method_exists($wizarr, 'isFreeSubscription') && $wizarr->isFreeSubscription($service, $settings)) || (int) $service->paid_invoices === 0 => 'free',
                default => 'paid',
            };
            if (!Calendar::allows($rules, $kind, (int) $service->product_id)) {
                continue;
            }
            if ($kind === 'paid') {
                return $service;
            }
            $found ??= $service;
        }

        return $found;
    }

    /** Whether a customer may open doors: a subscription the rules allow, or everyone with an account. */
    public static function mayOpen(User $user, ?array $rules = null): bool
    {
        $rules ??= self::rules();

        return $rules['everyone'] || self::subscription($user, $rules) !== null;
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
            'missed' => PaywarrSeasons::t('Door :day was for December :day. A missed door is gone for good.', ['day' => $day]),
            'closed' => PaywarrSeasons::t('The calendar is open from December 1 to 31.'),
            'opened' => PaywarrSeasons::t('You opened this door already.'),
            'subscribers' => PaywarrSeasons::t('The calendar is for customers with an active subscription.'),
            default => PaywarrSeasons::t('The door is stuck. Try again in a moment; if it stays stuck, contact us.'),
        };
    }

    /**
     * Opens door $day for a customer and gives what is behind it. All in one
     * database transaction with the customer's row locked (and a cache lock
     * around it): two opens at the same time wait for each other, and the gift (free days, requests, a
     * discount, a code) and the record of the door are kept together or not
     * at all. A door opened before gives nothing again. Seerr hears of free
     * requests only once everything is saved.
     *
     * @return string what the customer got
     *
     * @throws CalendarRefused with the reason: later, closed, opened or subscribers
     */
    public static function open(User $user, int $day, DateTimeImmutable $now): string
    {
        $catchUp = self::rules()['catch_up'];
        if (!Calendar::canOpen($day, $now, $catchUp)) {
            throw new CalendarRefused(Calendar::missed($day, $now, $catchUp) ? 'missed' : (Calendar::isOpen($now) && $day >= 1 && $day <= 24 ? 'later' : 'closed'));
        }
        $year = (int) $now->format('Y');

        // The cache lock lines up opens on one shop (SQLite cannot wait for a row); the row lock holds across several.
        return Cache::lock('seasons:calendar:' . $user->id, 30)->block(10, fn () => $user->getConnection()->transaction(function () use ($user, $day, $now, $year) {
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
            if (isset(self::opened($user, $year)[$day])) {
                throw new CalendarRefused('opened');
            }
            $rules = self::rules();
            $service = self::subscription($user, $rules);
            if ($service === null && !$rules['everyone']) {
                throw new CalendarRefused('subscribers');
            }
            $door = Calendar::withPool(self::plan($year)[$day], $rules['pool']);
            $gift = Calendar::pick($door, $rules['off'], $service !== null, fn (int $min, int $max) => random_int($min, $max), $day === 24 && $rules['eve_rare']);
            $got = self::give($user, $service, $gift, $now->getTimestamp());
            if ($gift['type'] === 'note' && $door['type'] !== 'note') {
                // Not the door's gift: say why, so its text promises nothing.
                $got['text'] = in_array($door['type'], $rules['off'], true) || $door['type'] === 'surprise'
                    ? PaywarrSeasons::t('This gift is not part of the calendar right now. The greeting is yours!')
                    : PaywarrSeasons::t('This gift goes onto a subscription, so it is for subscribers. The greeting is yours!');
            }
            $opened = self::opened($user, $year);
            $opened[$day] = ['type' => $gift['type'], 'amount' => $gift['amount'], 'rarity' => Calendar::rarity($gift), 'text' => $door['text'], 'got' => $got['text'], 'code' => $got['code'] ?? null,
                'image' => $door['image'] ?? null, 'link' => $door['link'] ?? null, 'link_text' => $door['link_text'] ?? null,
                'surprise' => $door['type'] === 'surprise', 'at' => $now->getTimestamp(), 'service_id' => $got['service_id'] ?? $service?->id];
            $opened[$day] = array_filter($opened[$day], fn ($v) => $v !== null && $v !== false);
            ksort($opened);
            $user->properties()->updateOrCreate(['key' => self::OPENED_KEY . $year], ['name' => 'Christmas calendar ' . $year, 'value' => json_encode($opened)]);
            Log::info('Paywarr Seasons: user ' . $user->id . ' opened door ' . $day . ' (' . $gift['type'] . ' ' . $gift['amount'] . ').');

            return $got['text'];
        }));
    }

    /**
     * Gives one gift ($gift from Calendar::pick: days and requests only with a subscription).
     *
     * @return array{text: string, code?: string, service_id?: int}
     */
    private static function give(User $user, ?Service $service, array $gift, int $now): array
    {
        $amount = (int) $gift['amount'];
        if ($service === null && in_array($gift['type'], Calendar::NEEDS_SUBSCRIPTION, true)) {
            return ['text' => ''];
        }
        $date = fn (int $time) => date(PaywarrSeasons::t('M j, Y'), $time);
        switch ($gift['type']) {
            case 'requests':
                $wizarr = new Wizarr([]);
                if (method_exists($wizarr, 'giftExtraRequests') && ($target = $wizarr->giftExtraRequests($user->id, $amount, Calendar::REQUEST_DAYS, null, $now)) !== null) {
                    return ['service_id' => (int) $target->id, 'text' => PaywarrSeasons::t(':n free requests, to use within :days days.', ['n' => $amount, 'days' => Calendar::REQUEST_DAYS])];
                }
                // No request package with a limit: a day instead.
                $service = self::giveDays($service, 1);

                return ['text' => PaywarrSeasons::t('Your requests have no limit already, so you get a free day instead: your subscription now renews on :date.', ['date' => $date(strtotime((string) $service->expires_at))])];
            case 'days':
                $service = self::giveDays($service, $amount);

                return ['text' => PaywarrSeasons::t(':n free day(s): your subscription now renews on :date.', ['n' => $amount, 'date' => $date(strtotime((string) $service->expires_at))])];
            case 'discount':
                // Until the next renewal has been invoiced, and at least VALID_DAYS (without a subscription: the first order).
                $until = max($now + Calendar::VALID_DAYS * 86400, $service ? (int) strtotime((string) $service->expires_at) + 7 * 86400 : 0);
                $kept = Calendar::betterDiscount(self::pendingDiscount($user, $now), $amount, $until, $now);
                $user->properties()->updateOrCreate(['key' => self::DISCOUNT_KEY], ['name' => 'Christmas calendar discount', 'value' => json_encode($kept)]);

                return ['text' => $kept['percent'] === $amount
                    ? PaywarrSeasons::t('No code needed: :percent% is taken off your next invoice by itself.', ['percent' => $amount])
                    : PaywarrSeasons::t(':percent% off, but you have :kept% off your next invoice already; the bigger discount is kept. No code needed: it is taken off by itself.', ['percent' => $amount, 'kept' => $kept['percent']])];
            case 'friend':
                $code = self::discountCode($amount, $now + Calendar::VALID_DAYS * 86400);

                return ['text' => PaywarrSeasons::t('A code for a friend: :percent% off their first period, until :date.', ['percent' => $amount, 'date' => $date($now + Calendar::VALID_DAYS * 86400)]), 'code' => $code];
            case 'code':
                $code = self::discountCode($amount, $now + Calendar::VALID_DAYS * 86400);

                return ['text' => PaywarrSeasons::t('Your code: :percent% off one period, until :date. Type it in the checkout; it works once.', ['percent' => $amount, 'date' => $date($now + Calendar::VALID_DAYS * 86400)]), 'code' => $code];
            default:
                return ['text' => ''];
        }
    }

    private static function giveDays(Service $service, int $days): Service
    {
        (new Wizarr([]))->forService($service)->adminGiveDays($service, $days, false);

        return $service->fresh() ?? $service;
    }

    /** A one-time code for a Paywarr subscription, e.g. XMAS-K7QF-29PD (a friend's, or the customer's own). */
    private static function discountCode(int $percent, int $until): string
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
     * InvoiceItem "creating": the renewal (or first order) of a Paywarr
     * subscription for a customer with a discount from a door is cheaper,
     * once (Calendar::discountLine says which lines). The discount is marked
     * used on that invoice in the same transaction as the line, with the
     * customer's row locked: two invoices made at the same time cannot both
     * take it, and an invoice that is rolled back leaves it waiting.
     */
    public static function discountItem($item, ?int $now = null): void
    {
        if (($item->reference_type ?? null) !== Service::class || (float) $item->price <= 0 || !($service = $item->reference)
            || !($user = $service->user) || !($invoice = $item->invoice)) {
            return;
        }
        $day = fn ($date) => $date ? date('Y-m-d', strtotime((string) $date)) : '';
        if (!Calendar::discountLine([
            'in_transaction' => $item->getConnection()->transactionLevel() > 0,
            'paywarr' => ($service->product?->server?->extension ?? null) === 'Wizarr',
            'price' => (float) $item->price,
            'invoice_status' => (string) $invoice->status,
            'same_user' => (int) $invoice->user_id === (int) $user->id,
            'service_status' => (string) $service->status,
            'due' => $day($invoice->due_at),
            'expires' => $day($service->expires_at),
        ])) {
            return;
        }
        $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
        $discount = self::pendingDiscount($user, $now, true);
        if ($discount === null) {
            return;
        }
        $user->properties()->updateOrCreate(['key' => self::DISCOUNT_KEY], ['name' => 'Christmas calendar discount',
            'value' => json_encode($discount + ['used_at' => $now ?? time(), 'invoice_id' => (int) $invoice->id])]);
        $item->price = Calendar::discounted((float) $item->price, $discount['percent']);
        $item->description = trim((string) $item->description) . ' (' . PaywarrSeasons::t('Christmas calendar') . ': -' . $discount['percent'] . '%)';
        $item->getConnection()->afterCommit(fn () => Log::info('Paywarr Seasons: Christmas calendar discount of ' . $discount['percent'] . '% on invoice ' . $invoice->id . ' (service ' . $service->id . ').'));
    }

    /* ---------------- pages ---------------- */

    private const RARITY_COLOURS = ['common' => '#9ca3af', 'uncommon' => '#22c55e', 'rare' => '#3b82f6', 'epic' => '#a855f7', 'legendary' => '#facc15'];

    /** GET /christmas-calendar */
    public static function page()
    {
        abort_unless(self::enabled(), 404);
        $user = Auth::user();
        $now = self::now();
        $rules = self::rules();
        $subscriber = self::mayOpen($user, $rules);
        $opened = self::opened($user, (int) $now->format('Y'));
        $just = (int) request()->query('opened', 0);
        $notice = isset($opened[$just]) ? (string) (($opened[$just]['got'] ?? '') ?: ($opened[$just]['text'] ?? '')) : '';
        $refused = (string) request()->query('refused', '');
        $error = $refused !== '' ? self::refusal($refused, (int) request()->query('door', 0)) : '';
        $imageUrl = fn (string $path) => Storage::disk('public')->url($path);
        $plan = self::plan((int) $now->format('Y'));
        $e = fn ($v) => e((string) $v);
        $discount = self::pendingDiscount($user);
        $side = self::countdown($now)
            . ($discount ? '<div class="xc-card xc-wait"><div class="xc-label">' . $e(PaywarrSeasons::t('Waiting for you')) . '</div><strong>'
                . $e(PaywarrSeasons::t(':percent% off your next invoice is waiting for you (until :date).', ['percent' => $discount['percent'], 'date' => date(PaywarrSeasons::t('M j, Y'), $discount['until'])])) . '</strong><p>'
                . $e(PaywarrSeasons::t('No code needed: it is taken off by itself when your next invoice is made, and you see it on the invoice.')) . '</p></div>' : '')
            . self::winnings($opened, $imageUrl)
            . self::oddsBox(Calendar::odds($plan, $rules), $rules);
        $html = '<div class="container mt-10 xc" style="max-width:76rem">' . self::styles()
            . self::hero($opened, $now, $rules, $subscriber)
            . ($notice !== '' ? '<p class="xc-msg xc-msg-ok">' . $e($notice) . '</p>' : '')
            . ($error !== '' ? '<p class="xc-msg xc-msg-no">' . $e($error) . '</p>' : '')
            . '<div class="xc-main"><section>'
            . self::doors($plan, $opened, $now, $subscriber, isset($opened[$just]) ? $just : null,
                fn (int $day) => route('seasons.calendar.open', ['day' => $day]), csrf_token(), $imageUrl, $rules)
            . '</section><aside class="xc-side">' . $side . '</aside></div></div>';
        $title = PaywarrSeasons::t('Christmas calendar');

        return view('layouts.app', ['slot' => new HtmlString($html), 'title' => $title]);
    }

    /** The top: the title, how it works, the counts, how far the customer is, and a way to today's door. */
    public static function hero(array $opened, DateTimeImmutable $now, array $rules, bool $subscriber = true): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $year = (int) $now->format('Y');
        $today = Calendar::isOpen($now) ? (int) $now->format('j') : 0;
        $count = count(array_intersect_key($opened, array_flip(range(1, 24))));
        $missed = count(array_filter(range(1, 24), fn ($d) => !isset($opened[$d]) && Calendar::missed($d, $now, $rules['catch_up'])));
        $ready = count(array_filter(range(1, 24), fn ($d) => !isset($opened[$d]) && Calendar::canOpen($d, $now, $rules['catch_up'])));
        $todayReady = $subscriber && $today >= 1 && $today <= 24 && !isset($opened[$today]) && Calendar::canOpen($today, $now, $rules['catch_up']);
        $earlier = $ready - ($todayReady ? 1 : 0);
        $stat = fn (string $label, string $value, string $sub) => '<div class="xc-stat"><div class="xc-label">' . $e($label) . '</div><div class="xc-big">' . $e($value) . '</div><div class="xc-sub">' . $e($sub) . '</div></div>';

        return '<header class="xc-hero"><div class="xc-hero-top"><div>'
            . '<span class="xc-badge">🔔 ' . $e(PaywarrSeasons::t('December event')) . '</span>'
            . '<h1>' . $e(PaywarrSeasons::t('Christmas calendar')) . ' <span class="xc-year">' . $year . '</span></h1>'
            . '<p>' . $e($rules['catch_up']
                ? PaywarrSeasons::t('Twenty-four doors, one a day. Each door unlocks at midnight on its day. Missed one? It stays open for you until December 31.')
                : PaywarrSeasons::t('Twenty-four doors, one a day. Each door unlocks at midnight and closes when its day is over.')) . '</p></div>'
            . '<div class="xc-stats">'
            . $stat(PaywarrSeasons::t('Opened'), $count . ' / 24', PaywarrSeasons::t('this December'))
            . ($rules['catch_up'] ? $stat(PaywarrSeasons::t('Ready'), (string) $ready, $earlier > 0 ? PaywarrSeasons::t(':n from earlier days', ['n' => $earlier]) : PaywarrSeasons::t('to open')) : $stat(PaywarrSeasons::t('Missed'), (string) $missed, PaywarrSeasons::t('gone for good')))
            . $stat(PaywarrSeasons::t('Today'), $today > 0 ? $today . ' ' . PaywarrSeasons::t('Dec') : '–', $today > 0 && $today <= 24 ? PaywarrSeasons::t('door :day', ['day' => $today]) : '')
            . '</div></div>'
            . ($todayReady ? '<p class="xc-jump"><a href="#xc-door-' . $today . '">' . $e(PaywarrSeasons::t('Go to today\'s door')) . ' ↓</a></p>' : '')
            . '<div class="xc-progress"><div class="xc-progress-head"><span class="xc-label">' . $e(PaywarrSeasons::t('Doors opened')) . '</span><strong>' . $e(PaywarrSeasons::t(':n of 24', ['n' => $count])) . '</strong></div>'
            . '<div class="xc-bar" role="progressbar" aria-valuemin="0" aria-valuemax="24" aria-valuenow="' . $count . '"><span style="width:' . round($count * 100 / 24, 1) . '%"></span></div></div></header>';
    }

    /**
     * The 24 doors in order, door 24 big: opened ones show what they gave,
     * today's and (when allowed) earlier ones are buttons, missed ones are
     * gone, the rest are locked.
     */
    public static function doors(array $plan, array $opened, DateTimeImmutable $now, bool $subscriber, ?int $just, callable $openUrl, string $csrf, ?callable $imageUrl = null, ?array $rules = null): string
    {
        $catchUp = $rules['catch_up'] ?? true;
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $today = Calendar::isOpen($now) ? (int) $now->format('j') : 0;
        $html = '<div class="xc-head"><h2>' . $e(PaywarrSeasons::t('The calendar')) . '</h2><div class="xc-legend">'
            . '<span><i style="background:#facc15"></i>' . $e(PaywarrSeasons::t('Today')) . '</span><span><i style="background:#22c55e"></i>' . $e(PaywarrSeasons::t('Opened')) . '</span>'
            . (!$catchUp ? '<span><i style="background:#ef4444"></i>' . $e(PaywarrSeasons::t('Missed')) . '</span>' : '')
            . '<span><i style="background:#4b5563"></i>' . $e(PaywarrSeasons::t('Locked')) . '</span></div></div>';
        if (!$subscriber) {
            $html .= '<p class="xc-msg">' . $e(PaywarrSeasons::t('The doors open for customers with an active subscription.')) . '</p>';
        }
        $html .= '<div class="xc-grid">';
        for ($day = 1; $day <= 24; $day++) {
            $classes = 'xc-door' . ($day === 24 ? ' xc-24' : '') . ($day === $today ? ' xc-today' : '');
            $id = ' id="xc-door-' . $day . '"';
            $eve = $day === 24 ? '<span class="xc-eve">★ ' . $e(PaywarrSeasons::t('Christmas Eve')) . '</span>' : '';
            if (isset($opened[$day])) {
                $o = $opened[$day];
                $rarity = Calendar::rarity($o);
                $html .= '<div' . $id . ' class="' . $classes . ' xc-open' . ($just === $day ? ' xc-just' : '') . '" style="--xc-r:' . self::RARITY_COLOURS[$rarity] . '">' . $eve
                    . '<div class="xc-n">' . $day . '</div><div class="xc-what"><span class="xc-icon">' . (!empty($o['surprise']) ? self::ICONS['surprise'] : '') . (self::ICONS[$o['type'] ?? 'note'] ?? '⭐') . '</span>'
                    . $e(self::giftLabel($o)) . '</div><span class="xc-pill xc-rar">' . $e(PaywarrSeasons::t(Calendar::RARITIES[$rarity])) . '</span></div>';
            } elseif ($subscriber && Calendar::canOpen($day, $now, $catchUp)) {
                $html .= '<form method="post" action="' . $e($openUrl($day)) . '"' . $id . ' class="' . $classes . ' xc-ready">' . $eve . '<input type="hidden" name="_token" value="' . $e($csrf) . '">'
                    . '<div class="xc-n">' . $day . '</div><span class="xc-pill xc-go">' . $e(PaywarrSeasons::t('Open')) . '</span>'
                    . '<button type="submit" aria-label="' . $e(PaywarrSeasons::t('Open door :day', ['day' => $day])) . '"></button></form>';
            } elseif (Calendar::missed($day, $now, $catchUp)) {
                $html .= '<div' . $id . ' class="' . $classes . ' xc-missed">' . $eve . '<div class="xc-n">' . $day . '</div><span class="xc-pill xc-gone">⦸ ' . $e(PaywarrSeasons::t('Missed')) . '</span></div>';
            } else {
                $html .= '<div' . $id . ' class="' . $classes . ' xc-shut" title="' . $e(PaywarrSeasons::t('Opens on December :day', ['day' => $day])) . '">' . $eve . '<div class="xc-n">' . $day . '</div><span class="xc-pill">🔒 ' . $day . ' ' . $e(PaywarrSeasons::t('Dec')) . '</span></div>';
            }
        }

        return $html . '</div>';
    }

    /** "3 free requests", "10% off your next invoice": what a door gave, short. */
    public static function giftLabel(array $gift): string
    {
        $n = (int) ($gift['amount'] ?? 0);

        return match ($gift['type'] ?? 'note') {
            'days' => PaywarrSeasons::t(':n free day(s)', ['n' => $n]),
            'requests' => PaywarrSeasons::t(':n free request(s)', ['n' => $n]),
            'discount' => PaywarrSeasons::t(':n% off your next invoice', ['n' => $n]),
            'friend' => PaywarrSeasons::t('A friend code, :n% off', ['n' => $n]),
            'code' => PaywarrSeasons::t('Your code, :n% off', ['n' => $n]),
            default => PaywarrSeasons::t('A greeting'),
        };
    }

    /** "Your winnings": the doors opened, the newest first, with what each gave. */
    public static function winnings(array $opened, ?callable $imageUrl = null): string
    {
        $imageUrl ??= fn (string $path) => '/storage/' . $path;
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        krsort($opened);
        $won = count(array_filter($opened, fn ($o) => ($o['type'] ?? 'note') !== 'note'));
        $html = '<div class="xc-card"><div class="xc-card-head"><h3>🎁 ' . $e(PaywarrSeasons::t('Your winnings')) . '</h3><span>' . $e(PaywarrSeasons::t(':n won', ['n' => $won])) . '</span></div>';
        if (!$opened) {
            return $html . '<p class="xc-empty">' . $e(PaywarrSeasons::t('Open a door, and what you get shows here.')) . '</p></div>';
        }
        $html .= '<ul class="xc-won">';
        foreach ($opened as $day => $o) {
            $rarity = Calendar::rarity($o);
            $got = (string) ($o['got'] ?? '');
            $image = Calendar::imagePath((string) ($o['image'] ?? ''));
            $link = Calendar::safeLink((string) ($o['link'] ?? ''));
            $html .= '<li><span class="xc-day">' . (int) $day . '</span><div><div class="xc-won-top"><span>' . (!empty($o['surprise']) ? self::ICONS['surprise'] . ' ' : '') . (self::ICONS[$o['type'] ?? 'note'] ?? '⭐') . ' '
                . $e(self::giftLabel($o)) . '</span><span class="xc-tag" style="--xc-r:' . self::RARITY_COLOURS[$rarity] . '">' . $e(PaywarrSeasons::t(Calendar::RARITIES[$rarity])) . '</span></div>'
                . (($o['text'] ?? '') !== '' ? '<p>' . $e($o['text']) . '</p>' : '')
                . ($got !== '' && $got !== ($o['text'] ?? '') ? '<p class="xc-got">' . $e($got) . '</p>' : '')
                . (($o['code'] ?? '') !== '' ? '<div class="xc-code"><code>' . $e($o['code']) . '</code> <button type="button" class="xc-copy" data-xc-copy="' . $e($o['code']) . '" data-done="' . $e(PaywarrSeasons::t('Copied')) . '">'
                    . $e(PaywarrSeasons::t('Copy code')) . '</button><span class="xc-copied" role="status"></span></div>' : '')
                . ($image !== null ? '<img class="xc-pic" src="' . $e($imageUrl($image)) . '" alt="" loading="lazy">' : '')
                . ($link !== null ? '<a class="xc-link" href="' . $e($link) . '" target="_blank" rel="noopener noreferrer">' . $e(($o['link_text'] ?? '') !== '' ? $o['link_text'] : PaywarrSeasons::t('Open')) . ' ↗</a>' : '')
                . '</div></li>';
        }

        // Copy a code: the button says so for a moment, and a screen reader hears it.
        return $html . '</ul></div><script>document.addEventListener("click",function(ev){var b=ev.target.closest&&ev.target.closest("[data-xc-copy]");if(!b)return;'
            . 'var say=function(t){var s=b.parentNode.querySelector(".xc-copied");if(s)s.textContent=t};'
            . 'if(navigator.clipboard){navigator.clipboard.writeText(b.dataset.xcCopy).then(function(){say(b.dataset.done)},function(){})}})</script>';
    }

    /** "The odds": how likely each rarity is behind a door. */
    public static function oddsBox(array $odds, array $rules): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $html = '<div class="xc-card"><div class="xc-card-head"><h3>🎲 ' . $e(PaywarrSeasons::t('The odds')) . '</h3></div><div class="xc-odds">';
        foreach (Calendar::RARITIES as $key => $name) {
            $pct = (float) ($odds[$key] ?? 0);
            $html .= '<div class="xc-odd" style="--xc-r:' . self::RARITY_COLOURS[$key] . '"><div><span>' . $e(PaywarrSeasons::t($name)) . '</span><span>' . rtrim(rtrim(number_format($pct, 1, '.', ''), '0'), '.') . '%</span></div>'
                . '<div class="xc-odd-bar"><span style="width:' . min(100, $pct) . '%"></span></div></div>';
        }

        return $html . '</div><p class="xc-note">' . $e(PaywarrSeasons::t('Per door. A surprise door draws when you open it.'))
            . ($rules['eve_rare'] ? ' ' . $e(PaywarrSeasons::t('Door 24 draws only Rare or better.')) : '') . '</p></div>';
    }

    /** "Next door in": counts down to midnight (the shop's time) until the 24th. */
    public static function countdown(DateTimeImmutable $now): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        if (!Calendar::isOpen($now) || (int) $now->format('j') >= 24) {
            return '<div class="xc-card xc-next"><div class="xc-label">' . $e(PaywarrSeasons::t('All doors are out')) . '</div><div class="xc-big">' . $e(PaywarrSeasons::t('Merry Christmas!')) . '</div></div>';
        }
        $left = $now->modify('tomorrow')->getTimestamp() - $now->getTimestamp();

        return '<div class="xc-card xc-next"><div class="xc-label">' . $e(PaywarrSeasons::t('Next door in')) . '</div>'
            . '<div><span class="xc-big" id="xc-count" data-left="' . $left . '">' . sprintf('%02d:%02d:%02d', intdiv($left, 3600), intdiv($left % 3600, 60), $left % 60) . '</span> <span class="xc-sub">' . $e(PaywarrSeasons::t('until midnight')) . '</span></div></div>'
            . '<script>(function(){var c=document.getElementById("xc-count");if(!c)return;var end=Date.now()+1000*parseInt(c.dataset.left,10);'
            . 'var p=function(n){return(n<10?"0":"")+n};var t=function(){var s=Math.max(0,Math.round((end-Date.now())/1000));'
            . 'c.textContent=p(Math.floor(s/3600))+":"+p(Math.floor(s%3600/60))+":"+p(s%60);if(s===0){clearInterval(i);setTimeout(function(){location.reload()},1500)}};var i=setInterval(t,1000);})();</script>';
    }

    private static function styles(): string
    {
        return '<style>
.xc{--xc-bg:#0d1512;--xc-panel:rgba(255,255,255,.035);--xc-line:rgba(255,255,255,.08);--xc-text:#e8ecea;--xc-dim:#9aa5a0;color:var(--xc-text);margin-bottom:3rem}
.xc h1,.xc h2,.xc h3{color:#fff;margin:0}
.xc-label{font-size:.68rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--xc-dim)}
.xc-big{font-size:1.5rem;font-weight:800;color:#fff;line-height:1.15;font-variant-numeric:tabular-nums}
.xc-sub{font-size:.78rem;color:var(--xc-dim)}
.xc-hero{border-radius:1.1rem;padding:1.6rem 1.8rem;border:1px solid rgba(250,204,21,.18);background:radial-gradient(60rem 20rem at 0 0,rgba(22,101,52,.35),transparent),linear-gradient(110deg,#0f241b 0%,#101a16 45%,#2a1215 100%);margin-bottom:1.6rem}
.xc-hero-top{display:flex;flex-wrap:wrap;justify-content:space-between;gap:1.2rem}
.xc-hero-top>div:first-child{max-width:36rem}
.xc-hero h1{font-size:clamp(1.8rem,4.5vw,2.8rem);font-weight:900;letter-spacing:-.02em;margin:.7rem 0 .5rem}
.xc-year{color:#facc15}
.xc-hero p{color:#c3cbc7;line-height:1.55;margin:0}
.xc-badge{display:inline-block;font-size:.68rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase;padding:.3rem .7rem;border-radius:999px;background:rgba(239,68,68,.15);border:1px solid rgba(239,68,68,.4);color:#fca5a5}
.xc-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.6rem;align-self:flex-start}
.xc-stat{min-width:0;padding:.75rem .9rem;border-radius:.7rem;background:rgba(0,0,0,.25);border:1px solid var(--xc-line)}
.xc-progress{margin-top:1.4rem}
.xc-progress-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:.45rem;color:#fff;font-size:.85rem}
.xc-bar,.xc-odd-bar{height:.45rem;border-radius:999px;background:rgba(255,255,255,.08);overflow:hidden}
.xc-bar span{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,#22c55e,#facc15)}
.xc-msg{padding:.8rem 1rem;border-radius:.7rem;background:rgba(127,127,127,.14);margin:0 0 1rem}
.xc-msg-ok{background:rgba(34,197,94,.14);border:1px solid rgba(34,197,94,.35)}
.xc-msg-no{background:rgba(239,68,68,.14);border:1px solid rgba(239,68,68,.35)}
.xc-main{display:grid;grid-template-columns:minmax(0,1fr) 19.5rem;gap:1.6rem;align-items:start}
@media (max-width:64rem){.xc-main{grid-template-columns:minmax(0,1fr)}}
.xc-head{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.6rem;margin-bottom:.8rem}
.xc-head h2{font-size:1.2rem;font-weight:800}
.xc-legend{display:flex;gap:.9rem;flex-wrap:wrap;font-size:.8rem;color:var(--xc-dim)}
.xc-legend i{display:inline-block;width:.5rem;height:.5rem;border-radius:50%;margin-right:.35rem;vertical-align:middle}
.xc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(6.4rem,1fr));grid-auto-rows:minmax(7.6rem,auto);grid-auto-flow:dense;gap:.7rem}
.xc-door{position:relative;border-radius:.8rem;padding:.6rem;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.45rem;text-align:center;
 background:linear-gradient(160deg,rgba(255,255,255,.05),rgba(255,255,255,.015));border:1px solid var(--xc-line);overflow:hidden}
.xc-door .xc-n{font-size:2rem;font-weight:900;line-height:1;color:rgba(255,255,255,.38)}
.xc-24{grid-column:span 2;grid-row:span 2;background:linear-gradient(160deg,rgba(250,204,21,.08),rgba(255,255,255,.015));border-color:rgba(250,204,21,.25)}
.xc-24 .xc-n{font-size:3.4rem}
.xc-eve{position:absolute;top:.6rem;left:.75rem;font-size:.66rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase;color:#facc15}
.xc-pill{font-size:.66rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;padding:.22rem .55rem;border-radius:999px;background:rgba(0,0,0,.35);border:1px solid var(--xc-line);color:#c3cbc7;white-space:nowrap}
.xc-ready{cursor:pointer;border-color:rgba(34,197,94,.45);background:linear-gradient(160deg,rgba(34,197,94,.14),rgba(255,255,255,.02))}
.xc-ready .xc-n{color:#fff}
.xc-ready.xc-today{border-color:#facc15;background:linear-gradient(160deg,rgba(250,204,21,.2),rgba(255,255,255,.02));animation:xc-glow 2.4s ease-in-out infinite}
.xc-go{background:#22c55e;border-color:#22c55e;color:#06210f}
.xc-today .xc-go{background:#facc15;border-color:#facc15;color:#2a1d00}
.xc-door button{all:unset;cursor:pointer;position:absolute;inset:0;border-radius:.8rem}
.xc-door button:focus-visible{outline:3px solid #facc15;outline-offset:2px}
.xc-ready:hover{transform:translateY(-2px);transition:transform .15s}
.xc-missed{background:repeating-linear-gradient(135deg,rgba(127,29,29,.28) 0 10px,rgba(127,29,29,.14) 10px 20px);border-color:rgba(239,68,68,.3)}
.xc-missed .xc-n{color:rgba(248,113,113,.75)}
.xc-gone{background:rgba(127,29,29,.5);border-color:rgba(239,68,68,.55);color:#fecaca}
.xc-open{border-color:color-mix(in srgb,var(--xc-r) 55%,transparent);background:linear-gradient(160deg,color-mix(in srgb,var(--xc-r) 16%,transparent),rgba(255,255,255,.015))}
.xc-open .xc-n{font-size:1.5rem;color:#fff}
.xc-what{font-size:.78rem;line-height:1.25;color:#dfe5e2}
.xc-icon{display:block;font-size:1.15rem;margin-bottom:.15rem}
.xc-rar{color:var(--xc-r);border-color:color-mix(in srgb,var(--xc-r) 60%,transparent)}
.xc-just{animation:xc-pop .7s ease-out}
.xc-side{display:grid;gap:1rem}
.xc-card{border-radius:.9rem;background:var(--xc-panel);border:1px solid var(--xc-line);padding:1rem 1.1rem}
.xc-card-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:.7rem;font-size:.8rem;color:var(--xc-dim)}
.xc-card-head h3{font-size:1rem;font-weight:800}
.xc-next{background:linear-gradient(120deg,rgba(250,204,21,.16),rgba(250,204,21,.04));border-color:rgba(250,204,21,.3)}
.xc-next .xc-big{font-size:1.9rem}
.xc-wait p{font-size:.82rem;color:var(--xc-dim);margin:.35rem 0 0}
.xc-wait strong{display:block;margin-top:.3rem;color:#fff}
.xc-empty{color:var(--xc-dim);font-size:.88rem;margin:0}
.xc-won{list-style:none;margin:0;padding:0;display:grid;gap:.1rem}
.xc-won li{display:flex;gap:.7rem;padding:.65rem 0;border-top:1px solid var(--xc-line)}
.xc-won li:first-child{border-top:0;padding-top:0}
.xc-day{flex:none;width:1.6rem;font-weight:800;color:var(--xc-dim);text-align:center}
.xc-won li>div{min-width:0;flex:1}
.xc-won-top{display:flex;justify-content:space-between;gap:.5rem;align-items:flex-start;font-size:.88rem;color:#fff}
.xc-won p{margin:.3rem 0 0;font-size:.8rem;color:#c3cbc7;line-height:1.4}
.xc-won .xc-got{color:var(--xc-dim)}
.xc-code{display:flex;flex-wrap:wrap;align-items:center;gap:.4rem;margin-top:.35rem}
.xc-copy{font-size:.72rem;font-weight:700;padding:.2rem .55rem;border-radius:.4rem;border:1px solid var(--xc-line);background:rgba(255,255,255,.06);color:#fff;cursor:pointer}
.xc-copy:focus-visible,.xc-jump a:focus-visible{outline:3px solid #facc15;outline-offset:2px}
.xc-copied{font-size:.72rem;color:#86efac}
.xc-jump{margin:1rem 0 0}.xc-jump a{font-weight:800;color:#facc15;text-decoration:underline}
.xc-door{scroll-margin-top:6rem}
.xc-won code{display:inline-block;padding:.15rem .45rem;border-radius:.35rem;background:rgba(0,0,0,.35);font-weight:700;user-select:all}
.xc-tag{flex:none;font-size:.62rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;padding:.15rem .5rem;border-radius:999px;color:var(--xc-r);border:1px solid color-mix(in srgb,var(--xc-r) 60%,transparent)}
.xc-pic{display:block;width:100%;max-height:9rem;object-fit:cover;border-radius:.5rem;margin-top:.45rem}
.xc-link{display:inline-block;margin-top:.35rem;font-weight:700;text-decoration:underline;font-size:.82rem}
.xc-odds{display:grid;gap:.6rem}
.xc-odd>div:first-child{display:flex;justify-content:space-between;font-size:.86rem;margin-bottom:.25rem;color:var(--xc-r)}
.xc-odd>div:first-child span:last-child{color:var(--xc-dim)}
.xc-odd-bar{height:.3rem}
.xc-odd-bar span{display:block;height:100%;background:var(--xc-r);border-radius:999px}
.xc-note{margin:.8rem 0 0;font-size:.76rem;color:var(--xc-dim);line-height:1.45}
@keyframes xc-glow{50%{box-shadow:0 0 0 4px rgba(250,204,21,.35)}}
@keyframes xc-pop{0%{transform:perspective(30rem) rotateY(-80deg);opacity:.3}100%{transform:none;opacity:1}}
@media (prefers-reduced-motion:reduce){.xc-door{animation:none!important;transition:none!important}}
@media (max-width:40rem){.xc-stats{width:100%}.xc-stat{padding:.6rem .65rem}.xc-stat .xc-big{font-size:1.2rem}}
@media (max-width:30rem){.xc-hero{padding:1.2rem}.xc-grid{grid-template-columns:repeat(auto-fill,minmax(5.2rem,1fr));grid-auto-rows:minmax(6.6rem,auto)}.xc-24 .xc-n{font-size:2.6rem}.xc-open .xc-n{font-size:1.2rem}.xc-what{font-size:.72rem}}
</style>';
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
            $catchUp = self::rules()['catch_up'];
            $ready = count(array_filter(range(1, 24), fn ($day) => !isset($opened[$day]) && Calendar::canOpen($day, $now, $catchUp)));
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
