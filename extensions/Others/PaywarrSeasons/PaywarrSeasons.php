<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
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
    version: '1.8.0',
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

    /** Pages where money is handled: "Everywhere except paying" leaves these quiet. */
    public const BILLING_ROUTES = ['cart', 'products.checkout', 'invoices', 'invoices.show', 'account.credits', 'account.payment-methods', 'services.upgrade'];

    private static array $translations = [];

    private static ?string $scriptVersion = null;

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
                'name' => 'pages',
                'label' => 'Pages',
                'type' => 'select',
                'default' => 'all',
                'options' => [
                    ['value' => 'all', 'label' => 'Every page'],
                    ['value' => 'no_billing', 'label' => 'Every page except paying (cart, checkout, invoices, credit, payment methods, upgrades)'],
                    ['value' => 'home', 'label' => 'The front page only'],
                ],
                'description' => 'Where the effect shows. Visitors can still turn it off, and those who ask their device for less motion never see it.',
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
                'description' => 'Customers open a door a day from December 1 to 24 (missed doors until the 31st): free days, free requests, a discount, codes, surprises, pictures and links. Who opens doors (paying customers by default) and what is behind each door are set in Paywarr: Mail and offers → Christmas calendar.',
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
        // The script as its own file: the browser keeps it, and a new version has a new address.
        Route::get('/paywarr-seasons/{version}/seasons.js', [self::class, 'script'])->where('version', '[a-f0-9]{16}')->name('paywarr-seasons.script');
        Event::listen('footer', fn () => $this->footer());
        ChristmasCalendar::register($this);
        EventHooks::register($this);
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

    /** The effect to show now, or '' for none: a planned one (admin → Effects) first, else the setting. */
    public function currentEffect(?DateTimeInterface $now = null): string
    {
        $planned = Events::effect(EventStore::all('effect'), $now?->getTimestamp() ?? time());
        if ($planned !== null) {
            return (string) $planned['effect'];
        }

        return $this->settingEffect($now);
    }

    /** The effect the settings give (without planned ones), or '' for none. */
    public function settingEffect(?DateTimeInterface $now = null): string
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

    /**
     * The effect on a day (Y-m-d, the shop's time zone), for the preview: a
     * planned one on any part of it, else the setting's at noon; with why.
     *
     * @return array{effect: string, why: string}
     */
    public function effectOnDate(string $date): array
    {
        try {
            $start = new DateTimeImmutable($date . ' 00:00', self::zone());
        } catch (Throwable $e) {
            $start = new DateTimeImmutable('today', self::zone());
        }
        $planned = Events::effectOnDay(EventStore::all('effect'), $start->getTimestamp(), $start->modify('+1 day')->getTimestamp());
        if ($planned !== null) {
            return ['effect' => (string) $planned['effect'], 'why' => $start->format('Y-m-d') . ': planned, "' . ($planned['name'] ?: self::EFFECTS[$planned['effect']]) . '"'];
        }
        $effect = $this->settingEffect($start->modify('+12 hours'));
        $choice = (string) ($this->config('effect') ?: 'auto');

        return ['effect' => $effect, 'why' => $start->format('Y-m-d') . ': ' . ($effect === '' ? 'no effect' : ($choice === 'auto' ? 'automatic' : 'chosen in the settings'))];
    }

    /** The footer hook: the settings and the script, on the pages chosen (a planned effect can choose its own). */
    public function footer(): array
    {
        $planned = Events::effect(EventStore::all('effect'), time());
        $effect = $planned !== null ? (string) $planned['effect'] : $this->settingEffect();
        $pages = $planned !== null && !in_array($planned['pages'] ?? 'setting', ['', 'setting'], true) ? (string) $planned['pages'] : (string) ($this->config('pages') ?: 'all');
        if ($effect === '' || !self::showsOn($pages, (string) (request()->route()?->getName() ?? ''))) {
            return [];
        }

        return ['view' => $this->html($effect)];
    }

    /** Whether the effect shows on the page with this route name, for the "Pages" setting. */
    public static function showsOn(string $pages, string $route): bool
    {
        return match ($pages) {
            'home' => $route === 'home',
            'no_billing' => !in_array($route, self::BILLING_ROUTES, true),
            default => true,
        };
    }

    /** The script's version: the start of its SHA-256, so its address changes when it does. */
    public static function scriptVersion(): string
    {
        return self::$scriptVersion ??= substr((string) hash_file('sha256', __DIR__ . '/seasons.js'), 0, 16);
    }

    /** GET /paywarr-seasons/{version}/seasons.js: kept a year; an old version gets today's, kept briefly. */
    public static function script(string $version)
    {
        return response((string) file_get_contents(__DIR__ . '/seasons.js'), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => hash_equals(self::scriptVersion(), $version) ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The marker, the settings and the script. $override: 'amount', and for the preview 'preview' and 'toggle'. */
    public function html(string $effect, array $override = []): string
    {
        $amount = (string) (($override['amount'] ?? '') ?: ($this->config('amount') ?: 'normal'));
        $settings = [
            'effect' => $effect,
            'amount' => in_array($amount, ['calm', 'normal', 'lots'], true) ? $amount : 'normal',
            'pile' => filter_var($this->config('pile') ?? true, FILTER_VALIDATE_BOOLEAN),
            'sweeper' => filter_var($this->config('sweeper') ?? true, FILTER_VALIDATE_BOOLEAN),
            'toggle' => (bool) ($override['toggle'] ?? filter_var($this->config('visitor_toggle') ?? true, FILTER_VALIDATE_BOOLEAN)),
            'labels' => ['off' => self::t('Turn seasonal effects off'), 'on' => self::t('Turn seasonal effects on')],
        ];
        if (!empty($override['preview'])) {
            $settings['preview'] = true;
        }
        $json = json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        $src = function_exists('route') ? route('paywarr-seasons.script', ['version' => self::scriptVersion()], false) : '/paywarr-seasons/' . self::scriptVersion() . '/seasons.js';

        // The marker tells the script this page wants the effect (a page without it, reached by wire:navigate, stops it).
        return '<span hidden data-paywarr-seasons></span><script>window.PaywarrSeasons = ' . $json . ';</script>'
            . '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"></script>';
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
