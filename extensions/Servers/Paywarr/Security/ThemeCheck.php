<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * php artisan paywarr:theme-check (run by the Docker image at every start)
 *
 * A theme chosen under Settings → Theme that isn't installed (for example
 * after moving to an image without it) made every page answer 500
 * ("View [home] not found"). Then the shop is switched to Paymenter's default
 * theme and the chosen one is remembered; once it is installed again, it is
 * chosen again by itself.
 * A theme that was renamed (WaffleHub is now the Paywarr theme) is
 * switched to its new name, with its settings. Nothing else is touched.
 */
class ThemeCheck extends Command
{
    protected $signature = 'paywarr:theme-check';

    protected $description = 'Switches to the default theme while the chosen one is not installed, and back once it is (Paywarr)';

    public const REMEMBERED = 'paywarr_missing_theme';

    /** Old theme name => the name it has now. */
    public const RENAMED = ['wafflehub' => 'paywarr'];

    /**
     * Colours that were the Paywarr theme's defaults before (violet and pink,
     * and an early blue). Admin → Settings → Theme saves every field, so a shop
     * that only pressed Save has them stored; those are removed and the
     * current defaults show. A colour someone chose is kept.
     */
    public const OLD_DEFAULT_COLOURS = [
        'night-primary' => ['hsl(266,85%,72%)', 'hsl(217,91%,70%)'],
        'night-secondary' => ['hsl(325,80%,70%)', 'hsl(199,89%,65%)'],
        'night-tertiary' => ['hsl(230,70%,62%)', 'hsl(211,70%,62%)'],
        'night-on-primary' => ['hsl(252,60%,6%)', 'hsl(215,60%,6%)'],
        'night-neutral' => ['hsl(252,28%,19%)', 'hsl(215,20%,19%)'],
        'night-base' => ['hsl(240,40%,97%)', 'hsl(210,30%,97%)'],
        'night-muted' => ['hsl(248,20%,72%)', 'hsl(215,20%,72%)'],
        'night-inverted' => ['hsl(252,45%,5%)', 'hsl(215,30%,5%)'],
        'night-background' => ['hsl(252,45%,4%)', 'hsl(215,16%,7%)'],
        'night-background-secondary' => ['hsl(252,38%,9%)', 'hsl(215,18%,11%)'],
    ];

    /** A theme is there when its views and its built files are. */
    public static function installed(string $theme): bool
    {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $theme) !== 1 || str_contains($theme, '..')) {
            return false;
        }

        return is_dir(base_path('themes/' . $theme . '/views')) && is_file(public_path($theme . '/manifest.json'));
    }

    /** The theme that is chosen but missing (the default is shown meanwhile), or null. */
    public static function missing(): ?string
    {
        $theme = Setting::whereNull('settingable_type')->where('key', self::REMEMBERED)->value('value');

        return is_string($theme) && $theme !== '' ? $theme : null;
    }

    public function handle(): int
    {
        $this->chooseTheme();
        $reset = $this->resetOldColours();
        if ($reset > 0) {
            $this->line('Paywarr: ' . $reset . ' colour(s) of the Paywarr theme were old defaults; the current defaults show now.');
        }
        Cache::forget('settings');

        return self::SUCCESS;
    }

    private function chooseTheme(): void
    {
        $current = (string) (Setting::whereNull('settingable_type')->where('key', 'theme')->value('value') ?: 'default');
        $missing = self::missing();

        foreach (self::RENAMED as $old => $new) {
            if (($current === $old || $missing === $old) && !self::installed($old) && self::installed($new)) {
                $this->copySettings($old, $new);
                $this->set('theme', $new);
                Setting::whereNull('settingable_type')->where('key', self::REMEMBERED)->delete();
                $this->line('Paywarr: the theme "' . $old . '" is now called "' . $new . '"; chosen, with its settings.');

                return;
            }
        }

        if ($missing !== null && self::installed($missing)) {
            if ($current === 'default') {
                $this->set('theme', $missing);
                $this->line('Paywarr: the theme "' . $missing . '" is installed again and chosen again.');
            }
            Setting::whereNull('settingable_type')->where('key', self::REMEMBERED)->delete();
        } elseif ($current !== 'default' && !self::installed($current) && self::installed('default')) {
            $this->set(self::REMEMBERED, $current);
            $this->set('theme', 'default');
            $this->warn('Paywarr: the theme "' . $current . '" is chosen but not installed; showing the default theme until it is (it is chosen again then).');
        }
    }

    /** Removes stored colours of the Paywarr theme that equal an old default. Returns how many. */
    private function resetOldColours(): int
    {
        $reset = 0;
        foreach (self::OLD_DEFAULT_COLOURS as $name => $old) {
            foreach (Setting::whereNull('settingable_type')->where('key', 'theme_paywarr_' . $name)->get() as $setting) {
                $value = strtolower(preg_replace('/\s+/', '', (string) $setting->getRawOriginal('value')));
                if (in_array($value, $old, true)) {
                    $setting->delete();
                    $reset++;
                }
            }
        }

        return $reset;
    }

    /** The theme's own settings (theme_<name>_<setting>) under the new name, where it has none yet. */
    private function copySettings(string $old, string $new): void
    {
        foreach (Setting::whereNull('settingable_type')->where('key', 'like', 'theme_' . $old . '_%')->get() as $setting) {
            if (!str_starts_with($setting->key, 'theme_' . $old . '_') || $setting->encrypted) {
                continue;
            }
            $key = 'theme_' . $new . substr($setting->key, strlen('theme_' . $old));
            if (!Setting::whereNull('settingable_type')->where('key', $key)->exists()) {
                Setting::create(['key' => $key, 'value' => $setting->getRawOriginal('value'), 'type' => $setting->type]);
            }
        }
    }

    private function set(string $key, string $value): void
    {
        Setting::updateOrCreate(['key' => $key, 'settingable_type' => null], ['value' => $value]);
    }
}
