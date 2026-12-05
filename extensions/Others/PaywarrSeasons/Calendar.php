<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use DateTimeImmutable;

/**
 * The Christmas calendar's rules, without the database: the 24 doors, when a
 * door can be opened, and what opening it records. CalendarStore and
 * CalendarGifts do the reading, writing and giving.
 *
 * Door N opens on December N (the shop's time zone); a door not opened yet
 * can still be opened until December 31, unless missed doors are off
 * (rules: catch_up), then only on its own day. Each door once per customer.
 * Every gift has a rarity, chosen or from its size (rarity()).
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
        'random' => 'Random: a gift from the gift pool, drawn for each customer',
        'note' => 'A greeting only (no gift)',
    ];

    /** How rare a gift is, from the most common. */
    public const RARITIES = ['common' => 'Common', 'uncommon' => 'Uncommon', 'rare' => 'Rare', 'epic' => 'Epic', 'legendary' => 'Legendary'];

    /** Gifts that go onto a subscription: someone without one gets the greeting. */
    public const NEEDS_SUBSCRIPTION = ['days', 'requests'];

    /** Not a gift of its own: a greeting, or a door that draws one. */
    public const NOT_GIFTS = ['note', 'surprise', 'random'];

    /** The gift pool when none is saved: what a Random door draws from, and what "Shuffle" fills doors with. */
    public const DEFAULT_POOL = [
        ['type' => 'days', 'amount' => 1, 'weight' => 30],
        ['type' => 'requests', 'amount' => 2, 'weight' => 25],
        ['type' => 'discount', 'amount' => 10, 'weight' => 20],
        ['type' => 'code', 'amount' => 20, 'weight' => 10],
        ['type' => 'friend', 'amount' => 25, 'weight' => 10],
        ['type' => 'days', 'amount' => 5, 'weight' => 5],
    ];

    /** Gifts given in percent. */
    public const PERCENT = ['discount', 'friend', 'code'];

    /** Where uploaded door pictures are kept (Paymenter's public disk). */
    public const IMAGE_DIR = 'seasons-calendar';

    /** Who opens doors when nothing is chosen: paying customers only, every product, every gift. */
    public const DEFAULT_RULES = ['trial' => false, 'free' => false, 'everyone' => false, 'products' => [], 'off' => [], 'catch_up' => true, 'eve_rare' => false, 'pool' => self::DEFAULT_POOL];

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
        if (!isset(self::TYPES[$type]) || !self::validExtras($door) || !self::validRarity($door)) {
            return false;
        }
        if ($type === 'random') {
            return true;
        }
        if ($type === 'surprise') {
            $choices = $door['choices'] ?? null;
            if (!is_array($choices) || count($choices) < 2 || count($choices) > 6) {
                return false;
            }
            foreach ($choices as $choice) {
                $weight = (int) ($choice['weight'] ?? 0);
                if (!is_array($choice) || !self::validGift($choice) || $weight < 1 || $weight > 100) {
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

        if (!self::validRarity($gift)) {
            return false;
        }

        return isset(self::TYPES[$type]) && !in_array($type, ['surprise', 'random'], true) && match (true) {
            $type === 'note' => true,
            in_array($type, self::PERCENT, true) => $amount >= 1 && $amount <= 100,
            default => $amount >= 1 && $amount <= 365,
        };
    }

    /** A rarity is optional: empty (from the gift's size) or one of RARITIES. */
    private static function validRarity(array $gift): bool
    {
        $rarity = (string) ($gift['rarity'] ?? '');

        return $rarity === '' || isset(self::RARITIES[$rarity]);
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
        $clean = ['type' => $type, 'amount' => in_array($type, self::NOT_GIFTS, true) ? 0 : (int) $door['amount'],
            'text' => mb_substr(trim((string) ($door['text'] ?? '')), 0, 300)];
        if ($type === 'surprise') {
            $clean['choices'] = self::cleanChoices($door['choices']);
        } elseif ($type !== 'random' && isset(self::RARITIES[(string) ($door['rarity'] ?? '')])) {
            $clean['rarity'] = (string) $door['rarity'];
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

    /** A surprise's (or the pool's) gifts, cleaned: kind, amount, weight and a chosen rarity. */
    private static function cleanChoices(array $choices): array
    {
        return array_values(array_map(fn (array $c) => ['type' => (string) $c['type'],
            'amount' => $c['type'] === 'note' ? 0 : (int) $c['amount'], 'weight' => (int) $c['weight']]
            + (isset(self::RARITIES[(string) ($c['rarity'] ?? '')]) ? ['rarity' => (string) $c['rarity']] : []), $choices));
    }

    /** Whether a gift pool can be used: 2 to 10 gifts, each with a weight from 1 to 100. */
    public static function validPool(mixed $pool): bool
    {
        if (!is_array($pool) || count($pool) < 2 || count($pool) > 10) {
            return false;
        }
        foreach ($pool as $gift) {
            $weight = (int) ($gift['weight'] ?? 0);
            if (!is_array($gift) || !self::validGift($gift) || $weight < 1 || $weight > 100) {
                return false;
            }
        }

        return true;
    }

    /**
     * A Random door as the surprise it is: the gift pool's gifts to draw
     * from. Other doors stay as they are.
     */
    public static function withPool(array $door, array $pool): array
    {
        if (($door['type'] ?? '') !== 'random') {
            return $door;
        }

        return ['type' => 'surprise', 'amount' => 0, 'choices' => self::validPool($pool) ? self::cleanChoices($pool) : self::DEFAULT_POOL] + $door;
    }

    /** @return array{trial: bool, free: bool, everyone: bool, products: int[], off: string[], catch_up: bool, eve_rare: bool, pool: array} */
    public static function rules(?array $stored): array
    {
        $stored ??= [];
        $off = array_values(array_unique(array_filter(array_map('strval', (array) ($stored['off'] ?? [])),
            fn ($type) => isset(self::TYPES[$type]) && !in_array($type, self::NOT_GIFTS, true))));

        return ['trial' => (bool) ($stored['trial'] ?? false), 'free' => (bool) ($stored['free'] ?? false), 'everyone' => (bool) ($stored['everyone'] ?? false),
            'products' => array_values(array_unique(array_filter(array_map('intval', (array) ($stored['products'] ?? [])), fn ($id) => $id > 0))),
            'off' => $off, 'catch_up' => (bool) ($stored['catch_up'] ?? true), 'eve_rare' => (bool) ($stored['eve_rare'] ?? false),
            'pool' => self::validPool($stored['pool'] ?? null) ? self::cleanChoices($stored['pool']) : self::DEFAULT_POOL];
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
     * $rareOnly (door 24 with "eve_rare"): a surprise draws only its Rare or
     * rarer gifts, when it has any. A chosen rarity comes along.
     *
     * @return array{type: string, amount: int, rarity?: string}
     */
    public static function pick(array $door, array $off, bool $subscriber, callable $random, bool $rareOnly = false): array
    {
        $gift = ['type' => (string) $door['type'], 'amount' => (int) ($door['amount'] ?? 0)] + (isset($door['rarity']) ? ['rarity' => (string) $door['rarity']] : []);
        if ($gift['type'] === 'surprise') {
            $choices = self::drawable($door, $off, $subscriber, $rareOnly);
            $total = array_sum(array_column($choices, 'weight'));
            if ($total < 1) {
                return ['type' => 'note', 'amount' => 0];
            }
            $roll = $random(1, $total);
            foreach ($choices as $choice) {
                if (($roll -= (int) $choice['weight']) <= 0) {
                    return ['type' => (string) $choice['type'], 'amount' => (int) $choice['amount']] + (isset($choice['rarity']) ? ['rarity' => (string) $choice['rarity']] : []);
                }
            }
        }
        if (in_array($gift['type'], $off, true) || (!$subscriber && in_array($gift['type'], self::NEEDS_SUBSCRIPTION, true))) {
            return ['type' => 'note', 'amount' => 0];
        }

        return $gift;
    }

    /** A surprise's gifts that can be drawn: not off, for subscribers or not, and only the rare ones when asked (if it has any). */
    private static function drawable(array $door, array $off, bool $subscriber, bool $rareOnly): array
    {
        $choices = array_values(array_filter($door['choices'] ?? [], fn ($c) => !in_array($c['type'], $off, true)
            && ($subscriber || !in_array($c['type'], self::NEEDS_SUBSCRIPTION, true))));
        if ($rareOnly) {
            $rare = array_values(array_filter($choices, fn ($c) => self::rank(self::rarity($c)) >= self::rank('rare')));
            $choices = $rare ?: $choices;
        }

        return $choices;
    }

    /**
     * How rare a gift is: the one chosen, else from its size. A greeting is
     * common; days, requests and percent go up with the amount.
     */
    public static function rarity(array $gift): string
    {
        $chosen = (string) ($gift['rarity'] ?? '');
        if (isset(self::RARITIES[$chosen])) {
            return $chosen;
        }
        $amount = (int) ($gift['amount'] ?? 0);
        $steps = match ((string) ($gift['type'] ?? '')) {
            'days' => [2, 4, 7, 14],
            'requests' => [3, 5, 10, 20],
            'discount', 'friend', 'code' => [15, 25, 40, 60],
            default => null,
        };
        if ($steps === null) {
            return 'common';
        }
        $tiers = array_keys(self::RARITIES);
        $tier = 0;
        foreach ($steps as $i => $from) {
            if ($amount >= $from) {
                $tier = $i + 1;
            }
        }

        return $tiers[$tier];
    }

    /** 0 for common up to 4 for legendary. */
    public static function rank(string $rarity): int
    {
        return (int) array_search($rarity, array_keys(self::RARITIES), true);
    }

    /**
     * The chance of each rarity for one door of the calendar, in percent: the
     * 24 doors alike, a surprise by its weights, a gift that is off as a
     * greeting (common). For a subscriber.
     *
     * @return array<string, float>
     */
    public static function odds(array $plan, array $rules): array
    {
        $odds = array_fill_keys(array_keys(self::RARITIES), 0.0);
        $plan = array_map(fn (array $door) => self::withPool($door, $rules['pool'] ?? self::DEFAULT_POOL), $plan);
        foreach ($plan as $day => $door) {
            if ($door['type'] === 'surprise') {
                $choices = self::drawable($door, $rules['off'] ?? [], true, (int) $day === 24 && !empty($rules['eve_rare']));
                $total = array_sum(array_column($choices, 'weight'));
                if ($total < 1) {
                    $odds['common'] += 1;

                    continue;
                }
                foreach ($choices as $choice) {
                    $odds[self::rarity($choice)] += (int) $choice['weight'] / $total;
                }

                continue;
            }
            $odds[in_array($door['type'], $rules['off'] ?? [], true) ? 'common' : self::rarity($door)] += 1;
        }
        $doors = max(1, count($plan));

        return array_map(fn ($n) => round($n * 100 / $doors, 1), $odds);
    }

    /**
     * "Shuffle": doors $days of a plan get new gifts from the pool. $perCustomer:
     * each becomes a Random door (drawn when a customer opens it); else a gift
     * is drawn now, the same for everyone, with a text that says what it is.
     * Gifts that are off are not drawn; door 24 draws only Rare or better
     * where that is on. Pictures and links stay.
     *
     * @param  int[]  $days
     * @param  callable(int, int): int  $random
     */
    public static function shuffle(array $plan, array $rules, array $days, bool $perCustomer, callable $random): array
    {
        $pool = ['type' => 'surprise', 'choices' => $rules['pool'] ?? self::DEFAULT_POOL];
        foreach ($days as $day) {
            if (!isset($plan[$day])) {
                continue;
            }
            $extras = array_intersect_key($plan[$day], ['image' => 1, 'link' => 1, 'link_text' => 1]);
            if ($perCustomer) {
                $plan[$day] = ['type' => 'random', 'amount' => 0, 'text' => 'A gift picked just for you.'] + $extras;

                continue;
            }
            $gift = self::pick($pool, $rules['off'] ?? [], true, $random, $day === 24 && !empty($rules['eve_rare']));
            $plan[$day] = $gift + ['text' => self::giftLine($gift)] + $extras;
        }

        return $plan;
    }

    /** A plain text for a gift drawn by "Shuffle" (the admin can change it). */
    public static function giftLine(array $gift): string
    {
        $n = (int) ($gift['amount'] ?? 0);

        return match ((string) ($gift['type'] ?? '')) {
            'days' => $n === 1 ? 'A free day.' : $n . ' free days.',
            'requests' => $n === 1 ? 'A free request.' : $n . ' free requests.',
            'discount' => $n . '% off your next invoice.',
            'friend' => 'A code that gives a friend ' . $n . '% off their first period.',
            'code' => 'A code just for you: ' . $n . '% off a period.',
            default => 'A Christmas greeting from us.',
        };
    }

    /** Whether the calendar is open on a day: December. */
    public static function isOpen(DateTimeImmutable $now): bool
    {
        return (int) $now->format('n') === 12;
    }

    /** Whether door $day can be opened now: from December $day until December 31, or only on its day without $catchUp. */
    public static function canOpen(int $day, DateTimeImmutable $now, bool $catchUp = true): bool
    {
        $today = (int) $now->format('j');

        return $day >= 1 && $day <= 24 && self::isOpen($now) && ($catchUp ? $today >= $day : $today === $day);
    }

    /** Whether door $day is gone: its day has passed and missed doors are off. */
    public static function missed(int $day, DateTimeImmutable $now, bool $catchUp): bool
    {
        return !$catchUp && $day >= 1 && $day <= 24 && self::isOpen($now) && (int) $now->format('j') > $day;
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
     * What one customer can expect from doors 1 to $upTo (the doors open by
     * December $upTo, all opened): a surprise by its weights, a gift that is
     * off (or needs a subscription the customer doesn't have) as a greeting,
     * door 24 rare only where chosen. Discounts: the biggest is the one that
     * counts (they are not added up), with how many doors give one.
     *
     * @return array{doors: int, days: float, requests: float, discounts: float, best_discount: int, friend: float, code: float, greetings: float}
     */
    public static function estimate(array $plan, array $rules, int $upTo, bool $subscriber = true): array
    {
        $sum = ['doors' => 0, 'days' => 0.0, 'requests' => 0.0, 'discounts' => 0.0, 'best_discount' => 0, 'friend' => 0.0, 'code' => 0.0, 'greetings' => 0.0];
        $add = function (array $gift, float $chance) use (&$sum): void {
            $amount = (int) ($gift['amount'] ?? 0);
            match ((string) $gift['type']) {
                'days' => $sum['days'] += $amount * $chance,
                'requests' => $sum['requests'] += $amount * $chance,
                'discount' => [$sum['discounts'] += $chance, $sum['best_discount'] = max($sum['best_discount'], $amount)],
                'friend' => $sum['friend'] += $chance,
                'code' => $sum['code'] += $chance,
                default => $sum['greetings'] += $chance,
            };
        };
        $off = $rules['off'] ?? [];
        $plan = array_map(fn (array $door) => self::withPool($door, $rules['pool'] ?? self::DEFAULT_POOL), $plan);
        foreach ($plan as $day => $door) {
            if ((int) $day > min(24, $upTo)) {
                continue;
            }
            $sum['doors']++;
            if ($door['type'] !== 'surprise') {
                $add(self::pick($door, $off, $subscriber, fn () => 1), 1.0);

                continue;
            }
            $choices = self::drawable($door, $off, $subscriber, (int) $day === 24 && !empty($rules['eve_rare']));
            $total = array_sum(array_column($choices, 'weight'));
            if ($total < 1) {
                $add(['type' => 'note'], 1.0);

                continue;
            }
            foreach ($choices as $choice) {
                $add($choice, (int) $choice['weight'] / $total);
            }
        }
        foreach (['days', 'requests', 'discounts', 'friend', 'code', 'greetings'] as $key) {
            $sum[$key] = round($sum[$key], 1);
        }

        return $sum;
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

    /**
     * Whether an invoice line may take a door's discount: a line for the
     * customer's own Paywarr subscription, made inside a transaction (so the
     * discount is marked used together with it), on a pending invoice of
     * the same customer, and either the renewal (the subscription is active
     * and the invoice is due the day it expires, as Paymenter's daily run
     * makes it) or the first order (the subscription is still pending).
     * Upgrades, lines added by hand and free lines are left alone.
     *
     * @param  array{in_transaction: bool, paywarr: bool, price: float, invoice_status: string, same_user: bool, service_status: string, due: string, expires: string}  $line
     */
    public static function discountLine(array $line): bool
    {
        if (!$line['in_transaction'] || !$line['paywarr'] || $line['price'] <= 0 || $line['invoice_status'] !== 'pending' || !$line['same_user']) {
            return false;
        }

        return match ($line['service_status']) {
            'active' => $line['due'] !== '' && $line['due'] === $line['expires'],
            'pending' => true,
            default => false,
        };
    }

    /** A discount applied to a price: rounded to cents, never below 0. */
    public static function discounted(float $price, int $percent): float
    {
        return max(0.0, round($price * (100 - max(0, min(100, $percent))) / 100, 2));
    }
}
