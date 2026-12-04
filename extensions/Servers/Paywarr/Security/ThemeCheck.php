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
        $current = (string) (Setting::whereNull('settingable_type')->where('key', 'theme')->value('value') ?: 'default');
        $missing = self::missing();

        foreach (self::RENAMED as $old => $new) {
            if (($current === $old || $missing === $old) && !self::installed($old) && self::installed($new)) {
                $this->copySettings($old, $new);
                $this->set('theme', $new);
                Setting::whereNull('settingable_type')->where('key', self::REMEMBERED)->delete();
                $this->line('Paywarr: the theme "' . $old . '" is now called "' . $new . '"; chosen, with its settings.');
                Cache::forget('settings');

                return self::SUCCESS;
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
        Cache::forget('settings');

        return self::SUCCESS;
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
