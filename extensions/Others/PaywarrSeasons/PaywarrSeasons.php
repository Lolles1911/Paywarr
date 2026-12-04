<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Seasonal effects over every page of the shop: snow, autumn leaves,
 * Halloween, New Year and more; what falls can settle at the bottom, and a
 * waffle comes by now and then to sweep it up. "Automatic" picks the effect from the date;
 * an administrator can also choose one, or none. Visitors can turn it off,
 * and visitors who ask their device for less motion never see it.
 */
#[ExtensionMeta(
    name: 'Paywarr Seasons',
    description: 'Seasonal effects on every page: snow, autumn leaves, Halloween, New Year and more. Automatic by date, or chosen. And a Christmas calendar for subscribers.',
    version: '1.5.0',
    author: 'Paywarr',
    url: 'https://github.com/Lolles1911/Paywarr',
)]
class PaywarrSeasons extends Extension
{
    /** Every effect, in the order of the year. */
    public const EFFECTS = [
        'newyear' => 'New Year: confetti and fireworks',
        'winter' => 'Winter: snow',
        'valentine' => 'Valentine\'s Day: hearts',
        'easter' => 'Easter: eggs and chicks',
        'spring' => 'Spring: blossom petals',
        'summer' => 'Summer: butterflies',
        'autumn' => 'Autumn: falling leaves',
        'halloween' => 'Halloween: bats, ghosts and pumpkins',
        'christmas' => 'Christmas: snow and stars',
    ];

    private static array $translations = [];

    public function getConfig($values = [])
    {
        $options = [
            ['value' => 'auto', 'label' => 'Automatic, by date (see the description)'],
            ['value' => 'off', 'label' => 'Off'],
        ];
        foreach (self::EFFECTS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return [
            [
                'name' => 'effect',
                'label' => 'Effect',
                'type' => 'select',
                'default' => 'auto',
                'options' => $options,
                'description' => 'Automatic: New Year 31 Dec - 1 Jan, winter snow 2 Jan - Feb, Valentine\'s 7 - 14 Feb, Easter Palm Sunday - Easter Monday, spring Mar - May, summer Jun - Aug, autumn Sep - Nov, Halloween 24 - 31 Oct, Christmas 1 - 30 Dec. By the shop\'s time zone.',
            ],
            [
                'name' => 'amount',
                'label' => 'Amount',
                'type' => 'select',
                'default' => 'normal',
                'options' => [
                    ['value' => 'calm', 'label' => 'Calm'],
                    ['value' => 'normal', 'label' => 'Normal'],
                    ['value' => 'lots', 'label' => 'Lots'],
                ],
                'description' => 'How many flakes, leaves or hearts. Fewer on a phone.',
            ],
            [
                'name' => 'pile',
                'label' => 'Let it settle at the bottom',
                'type' => 'checkbox',
                'default' => true,
                'description' => 'Snow builds a little drift, and leaves, petals, eggs, pumpkins and confetti land and stay at the bottom of the screen.',
            ],
            [
                'name' => 'sweeper',
                'label' => 'A waffle sweeps it up',
                'type' => 'checkbox',
                'default' => true,
                'description' => 'When enough has settled, a little waffle walks by with a broom and sweeps it away, dressed for the season. At New Year it stops to set off a rocket first.',
            ],
            [
                'name' => 'calendar',
                'label' => 'Christmas calendar',
                'type' => 'checkbox',
                'default' => false,
                'description' => 'Customers open a door a day from December 1 to 24 (missed doors until the 31st): free days, free requests, a discount, codes, surprises, pictures and links. Who opens doors (paying customers by default) and what is behind each door are set in Paywarr: Offers and events → Christmas calendar.',
            ],
            [
                'name' => 'visitor_toggle',
                'label' => 'Let visitors turn it off',
                'type' => 'checkbox',
                'default' => true,
                'description' => 'A small round button in the bottom left corner turns the effect off or on again; each browser remembers it.',
            ],
        ];
    }

    public function boot()
    {
        Event::listen('footer', fn () => $this->footer());
        ChristmasCalendar::register($this);
    }

    /** The shop's time zone. */
    public static function zone(): DateTimeZone
    {
        try {
            return new DateTimeZone((string) (function_exists('config') ? config('app.timezone', 'UTC') : 'UTC'));
        } catch (Throwable $e) {
            return new DateTimeZone('UTC');
        }
    }

    /** The effect "Automatic" shows on a day. */
    public function effectFor(DateTimeInterface $day): string
    {
        $month = (int) $day->format('n');
        $date = (int) $day->format('j');
        $md = $month * 100 + $date;

        if ($md >= 1231 || $md <= 101) {
            return 'newyear';
        }
        if ($month === 12) {
            return 'christmas';
        }
        if ($md >= 207 && $md <= 214) {
            return 'valentine';
        }
        // Palm Sunday to Easter Monday; dates as Y-m-d compare as strings.
        $easter = self::easterSunday((int) $day->format('Y'));
        $ymd = $day->format('Y-m-d');
        if ($ymd >= $easter->modify('-7 days')->format('Y-m-d') && $ymd <= $easter->modify('+1 day')->format('Y-m-d')) {
            return 'easter';
        }
        if ($md >= 1024 && $md <= 1031) {
            return 'halloween';
        }

        return match (true) {
            $month <= 2 => 'winter',
            $month <= 5 => 'spring',
            $month <= 8 => 'summer',
            default => 'autumn',
        };
    }

    /** Easter Sunday of a year (the Gregorian computus). */
    public static function easterSunday(int $year): DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), new DateTimeZone('UTC'));
    }

    /** The effect to show now, or '' for none. */
    public function currentEffect(?DateTimeInterface $now = null): string
    {
        $choice = (string) ($this->config('effect') ?: 'auto');
        if ($choice === 'off') {
            return '';
        }
        if ($choice !== 'auto') {
            return array_key_exists($choice, self::EFFECTS) ? $choice : '';
        }
        $now ??= new DateTimeImmutable('now', self::zone());

        return $this->effectFor($now);
    }

    /** The footer hook: the settings and the script, on every page. */
    public function footer(): array
    {
        $effect = $this->currentEffect();
        if ($effect === '') {
            return [];
        }

        return ['view' => $this->html($effect)];
    }

    public function html(string $effect): string
    {
        $amount = (string) ($this->config('amount') ?: 'normal');
        $settings = [
            'effect' => $effect,
            'amount' => in_array($amount, ['calm', 'normal', 'lots'], true) ? $amount : 'normal',
            'pile' => filter_var($this->config('pile') ?? true, FILTER_VALIDATE_BOOLEAN),
            'sweeper' => filter_var($this->config('sweeper') ?? true, FILTER_VALIDATE_BOOLEAN),
            'toggle' => filter_var($this->config('visitor_toggle') ?? true, FILTER_VALIDATE_BOOLEAN),
            'labels' => ['off' => self::t('Turn seasonal effects off'), 'on' => self::t('Turn seasonal effects on')],
        ];
        $json = json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        $script = (string) file_get_contents(__DIR__ . '/seasons.js');

        return '<script>window.PaywarrSeasons = ' . $json . ';</script><script>' . $script . '</script>';
    }

    /** A text in the visitor's language (lang/<locale>.json), English otherwise; :name is replaced. */
    public static function t(string $text, array $replace = []): string
    {
        $text = self::translated($text);
        uksort($replace, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        foreach ($replace as $key => $value) {
            $text = str_replace(':' . $key, (string) $value, $text);
        }

        return $text;
    }

    private static function translated(string $text): string
    {
        $locale = function_exists('app') ? (string) app()->getLocale() : 'en';
        foreach (array_unique([$locale, strtolower(strtok($locale, '_-') ?: $locale)]) as $candidate) {
            if (!preg_match('/^[A-Za-z_-]{2,10}$/', $candidate)) {
                continue;
            }
            if (!array_key_exists($candidate, self::$translations)) {
                $file = __DIR__ . '/lang/' . $candidate . '.json';
                $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                self::$translations[$candidate] = is_array($decoded) ? $decoded : [];
            }
            if (isset(self::$translations[$candidate][$text]) && self::$translations[$candidate][$text] !== '') {
                return self::$translations[$candidate][$text];
            }
        }

        return $text;
    }
}
