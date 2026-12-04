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
        'note' => 'A greeting only (no gift)',
    ];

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
        11 => ['type' => 'requests', 'amount' => 2, 'text' => 'Two more free requests.'],
        12 => ['type' => 'friend', 'amount' => 30, 'text' => 'A code that gives a friend 30% off their first period.'],
        13 => ['type' => 'days', 'amount' => 1, 'text' => 'Lucia brings a free day.'],
        14 => ['type' => 'requests', 'amount' => 3, 'text' => 'Three free requests.'],
        15 => ['type' => 'note', 'amount' => 0, 'text' => 'Nine days to go. Have you found the Christmas classics yet?'],
        16 => ['type' => 'discount', 'amount' => 20, 'text' => '20% off your next invoice.'],
        17 => ['type' => 'days', 'amount' => 2, 'text' => 'Two free days.'],
        18 => ['type' => 'requests', 'amount' => 4, 'text' => 'Four free requests for the holidays.'],
        19 => ['type' => 'friend', 'amount' => 40, 'text' => 'A code that gives a friend 40% off their first period.'],
        20 => ['type' => 'days', 'amount' => 2, 'text' => 'Two free days.'],
        21 => ['type' => 'note', 'amount' => 0, 'text' => 'The shortest day of the year: perfect for a long film.'],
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
     * @return array<int, array{type: string, amount: int, text: string}>
     */
    public static function plan(?array $stored): array
    {
        $plan = [];
        foreach (self::READY_PLAN as $day => $door) {
            $mine = is_array($stored[$day] ?? null) ? $stored[$day] : (is_array($stored[(string) $day] ?? null) ? $stored[(string) $day] : null);
            $plan[$day] = $mine !== null && self::valid($mine) ? self::clean($mine) : $door;
        }

        return $plan;
    }

    public static function valid(array $door): bool
    {
        $type = (string) ($door['type'] ?? '');
        $amount = (int) ($door['amount'] ?? 0);

        return isset(self::TYPES[$type]) && match ($type) {
            'note' => true,
            'discount', 'friend' => $amount >= 1 && $amount <= 100,
            default => $amount >= 1 && $amount <= 365,
        };
    }

    /** @return array{type: string, amount: int, text: string} */
    public static function clean(array $door): array
    {
        $type = (string) $door['type'];

        return ['type' => $type, 'amount' => $type === 'note' ? 0 : (int) $door['amount'],
            'text' => mb_substr(trim((string) ($door['text'] ?? '')), 0, 300)];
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
        $totals = ['days' => 0, 'requests' => 0, 'discount' => 0, 'friend' => 0, 'note' => 0];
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
