<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use DateTimeImmutable;
use Illuminate\Support\Facades\Route;

/**
 * What the admin page shows about the calendar, as HTML (everything
 * escaped), without Filament: a door's gift, a December day's preview with
 * what one customer can expect, and a customer's gifts with where they are kept.
 */
class CalendarReport
{
    /** A door for the admin: its gift (a surprise's odds), its rarity, whether it is off, a picture or link. */
    public static function giftText(array $door, array $off = []): string
    {
        $text = self::oneGift($door);
        if ($door['type'] === 'random') {
            $text = 'Random from the gift pool, for each customer';
        } elseif ($door['type'] === 'surprise') {
            $total = array_sum(array_column($door['choices'] ?? [], 'weight')) ?: 1;
            $text = 'Surprise: ' . implode(' / ', array_map(fn ($c) => self::oneGift($c) . ' (' . round($c['weight'] * 100 / $total) . '%, ' . Calendar::RARITIES[Calendar::rarity($c)] . ')', $door['choices'] ?? []));
        } else {
            $text .= ' · ' . Calendar::RARITIES[Calendar::rarity($door)];
        }
        $extras = array_filter([isset($door['image']) ? 'picture' : null, isset($door['link']) ? 'link' : null]);
        $off = in_array($door['type'], $off, true) ? ' (off: greeting only)' : '';

        return $text . $off . ($extras ? ' + ' . implode(' and ', $extras) : '');
    }

    public static function oneGift(array $gift): string
    {
        return match ($gift['type']) {
            'days' => $gift['amount'] . ' free day(s)',
            'requests' => $gift['amount'] . ' free request(s)',
            'discount' => $gift['amount'] . '% off the next invoice',
            'friend' => 'Friend code, ' . $gift['amount'] . '% off',
            'code' => 'Code for the customer, ' . $gift['amount'] . '% off',
            default => 'Greeting only',
        };
    }

    /** Which doors are open on December $day and what one customer can expect by then. */
    public static function preview(array $plan, array $rules, int $day): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $upTo = min(24, $day);
        $open = $rules['catch_up'] ? ($upTo === 1 ? 'door 1' : 'doors 1 to ' . $upTo) : ($day <= 24 ? 'door ' . $day . ' only (earlier ones are missed)' : 'no doors');
        $est = Calendar::estimate($plan, $rules, $upTo);
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
        $rows = [
            'Free days' => $n($est['days']) . ' (a free day instead of requests for a customer without a request limit)',
            'Free requests' => $n($est['requests']),
            'Discount on the next invoice' => $est['discounts'] > 0 ? 'up to ' . $est['best_discount'] . '% (' . $n($est['discounts']) . ' door(s) give one; the biggest is kept, once)' : 'none',
            'Friend codes' => $n($est['friend']),
            'Codes for the customer' => $n($est['code']),
            'Greetings only' => $n($est['greetings']),
        ];
        $html = '<p>On December ' . $day . ' customers can open ' . $e($open) . '. One customer who opened ' . ($rules['catch_up'] ? 'all of them' : 'every door on its day') . ' by then can expect'
            . ' (surprises by their odds, gifts that are off as greetings):</p><table style="margin-top:.6rem;border-collapse:collapse">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><th style="text-align:left;padding:.2rem 1.2rem .2rem 0;font-weight:600">' . $e($label) . '</th><td>' . $e($value) . '</td></tr>';
        }
        $html .= '</table><ol style="margin-top:.8rem;padding-left:1.2rem;list-style:decimal">';
        foreach ($plan as $d => $door) {
            if ($d <= $upTo) {
                $html .= '<li value="' . (int) $d . '"' . (!$rules['catch_up'] && $d !== $day ? ' style="opacity:.55"' : '') . '>' . $e(self::giftText($door, $rules['off'] ?? [])) . '</li>';
            }
        }

        return $html . '</ol>';
    }

    /** The customer's gifts as HTML (everything escaped). */
    public static function gifts(object $user, int $year, array $opened, ?array $discount): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $when = fn (int $t) => (new DateTimeImmutable('@' . $t))->setTimezone(PaywarrSeasons::zone())->format('M j, Y H:i');
        $link = fn (string $route, int $id, string $text) => function_exists('route') && Route::has($route)
            ? '<a href="' . $e(route($route, ['record' => $id])) . '" style="text-decoration:underline">' . $e($text) . '</a>' : $e($text);
        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        $html = '<p><strong>' . $e($name !== '' ? $name : 'Customer') . '</strong> (#' . (int) $user->id . ', ' . $e($user->email ?? '') . '): '
            . count($opened) . ' door(s) opened in ' . $year . '.</p>';
        if ($opened) {
            $cell = 'style="text-align:left;padding:.3rem .9rem .3rem 0;vertical-align:top"';
            $html .= '<table style="margin-top:.6rem;border-collapse:collapse;width:100%"><tr><th ' . $cell . '>Door</th><th ' . $cell . '>Opened</th><th ' . $cell . '>Gift</th><th ' . $cell . '>What the customer read</th><th ' . $cell . '>Subscription</th></tr>';
            ksort($opened);
            foreach ($opened as $day => $o) {
                $service = (int) ($o['service_id'] ?? 0);
                $html .= '<tr><td ' . $cell . '>' . (int) $day . (!empty($o['surprise']) ? ' (surprise)' : '') . '</td>'
                    . '<td ' . $cell . '>' . (isset($o['at']) ? $e($when((int) $o['at'])) : '–') . '</td>'
                    . '<td ' . $cell . '>' . $e(ChristmasCalendar::giftLabel($o)) . (($o['code'] ?? '') !== '' ? ' <code>' . $e($o['code']) . '</code>' : '') . '</td>'
                    . '<td ' . $cell . '>' . $e(($o['got'] ?? '') !== '' ? $o['got'] : ($o['text'] ?? '')) . '</td>'
                    . '<td ' . $cell . '>' . ($service > 0 ? $link('filament.admin.resources.services.edit', $service, '#' . $service) : '–') . '</td></tr>';
            }
            $html .= '</table>';
        }
        $html .= '<p style="margin-top:.8rem"><strong>Discount on the next invoice:</strong> ' . match ($discount['state'] ?? null) {
            'waiting' => $e($discount['percent'] . '% waiting, until ' . $when($discount['until'])),
            'used' => $e($discount['percent'] . '% used') . (isset($discount['invoice_id']) ? ' on invoice ' . $link('filament.admin.resources.invoices.edit', (int) $discount['invoice_id'], '#' . $discount['invoice_id']) : '')
                . (isset($discount['used_at']) ? $e(', ' . $when($discount['used_at'])) : ''),
            'expired' => $e($discount['percent'] . '% expired unused on ' . $when($discount['until'])),
            default => 'none',
        } . '.</p>';

        return $html . '<p style="margin-top:.8rem;opacity:.8">Where it is kept: the doors on the customer (property <code>' . $e(ChristmasCalendar::OPENED_KEY . $year) . '</code>), '
            . 'the discount on the customer (property <code>' . $e(ChristmasCalendar::DISCOUNT_KEY) . '</code>; once used, with its invoice). '
            . 'Free days moved the subscription\'s renewal date; free requests are on the subscription (Paywarr\'s extra requests); codes are coupons in Paymenter. '
            . 'Doors opened before Paywarr Seasons 1.6 have no subscription noted.</p>';
    }
}
