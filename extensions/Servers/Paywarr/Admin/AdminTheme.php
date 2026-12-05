<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use Illuminate\Support\Facades\Cache;

/**
 * Paywarr Admin Theme: the tags for its stylesheet and scripts
 * (public/paywarr-admin) in every admin page's <head>. Called from Paymenter's
 * AdminPanelProvider, where tools/paywarr-admin-theme.sh adds it, so it works
 * before the first Paywarr server exists. The dashboard and the list tabs are
 * put in place by the same script. The admin is always dark with the theme.
 */
class AdminTheme
{
    /** In the order they load: styles, the libraries, then the theme's own scripts. */
    public const FILES = [
        'admin.css',
        'vendor/gridstack.css',
        'vendor/gridstack.js',
        'vendor/motion.js',
        'vendor/echarts.js',
        'vendor/lucide.js',
        'interactive.js',
        'visual-engine.js',
    ];

    /**
     * The theme is dark only: in light mode the page stayed half dark and the
     * dialogs white. As Filament's own "forced dark mode", before Filament's
     * scripts start; they read the choice from the same place (Paymenter's
     * published app.js by the older name "theme", the page by the newer).
     */
    public const FORCE_DARK = "try{localStorage.setItem('theme','dark');localStorage.setItem('filament:theme:mode','dark')}catch(e){}document.documentElement.classList.add('dark')";

    public static function tags(): string
    {
        $tags = '';
        if (!is_file(public_path('paywarr-admin/admin.css'))) {
            return $tags;
        }
        $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
        $tags .= '<script' . ($nonce ? ' nonce="' . e($nonce) . '"' : '') . '>' . self::FORCE_DARK . '</script>';
        foreach (self::FILES as $file) {
            $path = public_path('paywarr-admin/' . $file);
            if (!is_file($path)) {
                continue;
            }
            $url = e(asset('paywarr-admin/' . $file) . '?v=' . self::version($path));
            $tags .= str_ends_with($file, '.css')
                ? '<link rel="stylesheet" href="' . $url . '">'
                : '<script defer src="' . $url . '"></script>';
        }

        return $tags;
    }

    /**
     * The start of the file's SHA-256: a changed file gets a new address, so a
     * browser never keeps an old copy. Worked out again when the file's size or
     * time changes.
     */
    public static function version(string $path): string
    {
        $key = 'paywarr:admin-theme:' . sha1($path . '|' . filesize($path) . '|' . filemtime($path));

        return Cache::rememberForever($key, fn () => substr((string) hash_file('sha256', $path), 0, 12));
    }
}
