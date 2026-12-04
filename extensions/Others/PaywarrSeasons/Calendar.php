<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use DateTimeImmutable;

/**
 * The Christmas calendar's rules, without the database: the 24 doors, when a
 * door can be opened, and what opening it records. CalendarStore and
 * CalendarGifts do the reading, writing and giving.
 *
 * Door N opens on December N (the shop's time zone); a door not opened yet
 * can still be opened until December 31. Each door once per customer.
 */
class Calendar
{
    /** What a door can hold. */
    public const TYPES = [
        'days' => 'Extra days on the subscription',
        'requests' => 'Free requests',
        'discount' => 'Discount on the next invoice (%)',
        'friend' => 'A code for a friend (% off their first period)',
        'code' => 'A discount code for the customer (% off one period)',
        'surprise' => 'A surprise: one of several gifts, by chance',
        'note' => 'A greeting only (no gift)',
    ];

    /** Gifts that go onto a subscription: someone without one gets the greeting. */
    public const NEEDS_SUBSCRIPTION = ['days', 'requests'];

    /** Gifts given in percent. */
    public const PERCENT = ['discount', 'friend', 'code'];

    /** Where uploaded door pictures are kept (Paymenter's public disk). */
    public const IMAGE_DIR = 'seasons-calendar';

    /** Who opens doors when nothing is chosen: paying customers only, every product, every gift. */
    public const DEFAULT_RULES = ['trial' => false, 'free' => false, 'everyone' => false, 'products' => [], 'off' => []];

    /** The ready plan: small gifts most days, a bigger one on the 24th. */
    public const READY_PLAN = [
        1 => ['type' => 'days', 'amount' => 1, 'text' => 'The calendar is open! A free day to start December.'],
        2 => ['type' => 'requests', 'amount' => 2, 'text' => 'Wish for something: two free requests.'],
        3 => ['type' => 'note', 'amount' => 0, 'text' => 'Hot cocoa and a Christmas film tonight? Pick one you haven\'t seen since you were little.'],
        4 => ['type' => 'discount', 'amount' => 10, 'text' => '10% off your next invoice.'],
        5 => ['type' => 'friend', 'amount' => 25, 'text' => 'Share the joy: a code that gives a friend 25% off their first period.'],
        6 => ['type' => 'days', 'amount' => 1, 'text' => 'Another free day.'],
        7 => ['type' => 'requests', 'amount' => 3, 'text' => 'Three free requests for the weekend.'],
        8 => ['type' => 'note', 'amount' => 0, 'text' => 'Tip: a series is the perfect company for wrapping presents.'],
        9 => ['type' => 'discount', 'amount' => 15, 'text' => '15% off your next invoice.'],
        10 => ['type' => 'days', 'amount' => 1, 'text' => 'A free day, just because.'],
        11 => ['type' => 'code', 'amount' => 20, 'text' => 'A code just for you: 20% off a period, for example a bigger plan.'],
        12 => ['type' => 'friend', 'amount' => 30, 'text' => 'A code that gives a friend 30% off their first period.'],
        13 => ['type' => 'days', 'amount' => 1, 'text' => 'Lucia brings a free day.'],
        14 => ['type' => 'requests', 'amount' => 3, 'text' => 'Three free requests.'],
        15 => ['type' => 'note', 'amount' => 0, 'text' => 'Nine days to go. Have you found the Christmas classics yet?'],
        16 => ['type' => 'discount', 'amount' => 20, 'text' => '20% off your next invoice.'],
        17 => ['type' => 'days', 'amount' => 2, 'text' => 'Two free days.'],
        18 => ['type' => 'requests', 'amount' => 4, 'text' => 'Four free requests for the holidays.'],
        19 => ['type' => 'friend', 'amount' => 40, 'text' => 'A code that gives a friend 40% off their first period.'],
        20 => ['type' => 'days', 'amount' => 2, 'text' => 'Two free days.'],
        21 => ['type' => 'surprise', 'amount' => 0, 'text' => 'The shortest day of the year: a surprise to go with a long film.',
            'choices' => [['type' => 'days', 'amount' => 1, 'weight' => 60], ['type' => 'requests', 'amount' => 3, 'weight' => 30], ['type' => 'days', 'amount' => 7, 'weight' => 10]]],
        22 => ['type' => 'requests', 'amount' => 5, 'text' => 'Five free requests: fill up for the holidays.'],
        23 => ['type' => 'discount', 'amount' => 25, 'text' => '25% off your next invoice.'],
        24 => ['type' => 'days', 'amount' => 5, 'text' => 'Merry Christmas! Five free days from us.'],
    ];

    /** How long a door's discount or friend code lasts, in days. */
    public const VALID_DAYS = 60;

    /** How long free requests last, in days. */
    public const REQUEST_DAYS = 30;

    /**
     * The plan in use: the stored one where it has a valid door, else the
     * ready plan's door.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function plan(?array $stored): array
    {
        $plan = [];
        foreach (self::READY_PLAN as $day => $door) {
            $mine = is_array($stored[$day] ?? null) ? $stored[$day] : (is_array($stored[(string) $day] ?? null) ? $stored[(string) $day] : null);
            $plan[$day] = self::clean($mine !== null && self::valid($mine) ? $mine : $door);
        }

        return $plan;
    }

    public static function valid(array $door): bool
    {
        $type = (string) ($door['type'] ?? '');
        if (!isset(self::TYPES[$type]) || !self::validExtras($door)) {
            return false;
        }
        if ($type === 'surprise') {
            $choices = $door['choices'] ?? null;
            if (!is_array($choices) || count($choices) < 2 || count($choices) > 6) {
                return false;
            }
            foreach ($choices as $choice) {
                $weight = (int) ($choice['weight'] ?? 0);
                if (!is_array($choice) || ($choice['type'] ?? '') === 'surprise' || !self::validGift($choice) || $weight < 1 || $weight > 100) {
                    return false;
                }
            }

            return true;
        }

        return self::validGift($door);
    }

    /** One gift: its kind and amount. */
    private static function validGift(array $gift): bool
    {
        $type = (string) ($gift['type'] ?? '');
        $amount = (int) ($gift['amount'] ?? 0);

        return isset(self::TYPES[$type]) && $type !== 'surprise' && match (true) {
            $type === 'note' => true,
            in_array($type, self::PERCENT, true) => $amount >= 1 && $amount <= 100,
            default => $amount >= 1 && $amount <= 365,
        };
    }

    /** A picture (an upload in IMAGE_DIR) and a link (http or https) are optional on every door. */
    private static function validExtras(array $door): bool
    {
        $image = trim((string) ($door['image'] ?? ''));
        $link = trim((string) ($door['link'] ?? ''));

        return ($image === '' || self::imagePath($image) !== null) && ($link === '' || self::safeLink($link) !== null);
    }

    /** An uploaded picture's path, e.g. "seasons-calendar/01J….png"; null for anything else. */
    public static function imagePath(string $path): ?string
    {
        return preg_match('#^' . self::IMAGE_DIR . '/[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(png|jpe?g|gif|webp)$#i', $path) && !str_contains($path, '..') ? $path : null;
    }

    /** A link with http or https and a host; null for anything else (javascript:, data: …). */
    public static function safeLink(string $url): ?string
    {
        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return mb_strlen($url) <= 500 && in_array($scheme, ['http', 'https'], true) && (string) parse_url($url, PHP_URL_HOST) !== ''
            && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    /** @return array<string, mixed> */
    public static function clean(array $door): array
    {
        $type = (string) $door['type'];
        $clean = ['type' => $type, 'amount' => in_array($type, ['note', 'surprise'], true) ? 0 : (int) $door['amount'],
            'text' => mb_substr(trim((string) ($door['text'] ?? '')), 0, 300)];
        if ($type === 'surprise') {
            $clean['choices'] = array_values(array_map(fn (array $c) => ['type' => (string) $c['type'],
                'amount' => $c['type'] === 'note' ? 0 : (int) $c['amount'], 'weight' => (int) $c['weight']], $door['choices']));
        }
        foreach (['image' => self::imagePath(trim((string) ($door['image'] ?? ''))), 'link' => self::safeLink((string) ($door['link'] ?? ''))] as $key => $value) {
            if ($value !== null) {
                $clean[$key] = $value;
            }
        }
        if (isset($clean['link']) && ($label = mb_substr(trim((string) ($door['link_text'] ?? '')), 0, 60)) !== '') {
            $clean['link_text'] = $label;
        }

        return $clean;
    }

    /** @return array{trial: bool, free: bool, everyone: bool, products: int[], off: string[]} */
    public static function rules(?array $stored): array
    {
        $stored ??= [];
        $off = array_values(array_unique(array_filter(array_map('strval', (array) ($stored['off'] ?? [])),
            fn ($type) => isset(self::TYPES[$type]) && !in_array($type, ['note', 'surprise'], true))));

        return ['trial' => (bool) ($stored['trial'] ?? false), 'free' => (bool) ($stored['free'] ?? false), 'everyone' => (bool) ($stored['everyone'] ?? false),
            'products' => array_values(array_unique(array_filter(array_map('intval', (array) ($stored['products'] ?? [])), fn ($id) => $id > 0))),
            'off' => $off];
    }

    /**
     * Whether a subscription lets its customer open doors. $kind: paid,
     * trial, free (free access, or not paid yet) or gift (a gift card).
     */
    public static function allows(array $rules, string $kind, int $productId): bool
    {
        if ($rules['products'] !== [] && !in_array($productId, $rules['products'], true)) {
            return false;
        }

        return match ($kind) {
            'paid' => true,
            'trial' => $rules['trial'],
            'free', 'gift' => $rules['free'],
            default => false,
        };
    }

    /**
     * What a door gives this time: a surprise draws one of its gifts
     * ($random(1, total weight)), and a gift that is turned off, or that
     * needs a subscription the customer doesn't have, becomes a greeting.
     *
     * @return array{type: string, amount: int}
     */
    public static function pick(array $door, array $off, bool $subscriber, callable $random): array
    {
        $gift = ['type' => (string) $door['type'], 'amount' => (int) ($door['amount'] ?? 0)];
        if ($gift['type'] === 'surprise') {
            $choices = array_values(array_filter($door['choices'] ?? [], fn ($c) => !in_array($c['type'], $off, true)
                && ($subscriber || !in_array($c['type'], self::NEEDS_SUBSCRIPTION, true))));
            $total = array_sum(array_column($choices, 'weight'));
            if ($total < 1) {
                return ['type' => 'note', 'amount' => 0];
            }
            $roll = $random(1, $total);
            foreach ($choices as $choice) {
                if (($roll -= (int) $choice['weight']) <= 0) {
                    return ['type' => (string) $choice['type'], 'amount' => (int) $choice['amount']];
                }
            }
        }
        if (in_array($gift['type'], $off, true) || (!$subscriber && in_array($gift['type'], self::NEEDS_SUBSCRIPTION, true))) {
            return ['type' => 'note', 'amount' => 0];
        }

        return $gift;
    }

    /** Whether the calendar is open on a day: December. */
    public static function isOpen(DateTimeImmutable $now): bool
    {
        return (int) $now->format('n') === 12;
    }

    /** Whether door $day can be opened now: from December $day until December 31. */
    public static function canOpen(int $day, DateTimeImmutable $now): bool
    {
        return $day >= 1 && $day <= 24 && self::isOpen($now) && (int) $now->format('j') >= $day;
    }

    /** The doors on the page, in a mixed order that is the same all year. */
    public static function order(int $year): array
    {
        $days = range(1, 24);
        usort($days, fn ($a, $b) => crc32($year . ':' . $a) <=> crc32($year . ':' . $b));

        return $days;
    }

    /** What a customer gets from every door: days and requests added up, the others counted. */
    public static function totals(array $plan): array
    {
        $totals = array_fill_keys(array_keys(self::TYPES), 0);
        foreach ($plan as $door) {
            $totals[$door['type']] += in_array($door['type'], ['days', 'requests'], true) ? $door['amount'] : 1;
        }

        return $totals;
    }

    /**
     * The discount to keep when another one is opened: the larger, with the
     * later end if they are the same.
     *
     * @param  array{percent: int, until: int}|null  $pending
     * @return array{percent: int, until: int}
     */
    public static function betterDiscount(?array $pending, int $percent, int $until, int $now): array
    {
        if ($pending === null || (int) ($pending['until'] ?? 0) <= $now || $percent > (int) $pending['percent']
            || ($percent === (int) $pending['percent'] && $until > (int) $pending['until'])) {
            return ['percent' => $percent, 'until' => $until];
        }

        return ['percent' => (int) $pending['percent'], 'until' => (int) $pending['until']];
    }

    /** A discount applied to a price: rounded to cents, never below 0. */
    public static function discounted(float $price, int $percent): float
    {
        return max(0.0, round($price * (100 - max(0, min(100, $percent))) / 100, 2));
    }
}
