{{--
    Paywarr colours. Dark only, so the same values apply with or without
    the "dark" class. Same variables as the default theme, plus
    --color-on-primary and --color-tertiary (a third tone).
--}}
@php
    $hsl = fn (string $key, string $fallback) => str_replace(',', '', preg_replace('/^hsl\((.+)\)$/', '$1', theme($key, $fallback)));
@endphp
<style>
    :root, .dark {
        color-scheme: dark;
        --color-primary: {{ $hsl('night-primary', '213 85% 65%') }};
        --color-secondary: {{ $hsl('night-secondary', '200 65% 60%') }};
        --color-tertiary: {{ $hsl('night-tertiary', '205 50% 50%') }};
        --color-on-primary: {{ $hsl('night-on-primary', '210 40% 10%') }};
        --color-neutral: {{ $hsl('night-neutral', '215 15% 23%') }};
        --color-base: {{ $hsl('night-base', '210 20% 96%') }};
        --color-muted: {{ $hsl('night-muted', '215 12% 72%') }};
        --color-inverted: {{ $hsl('night-inverted', '220 15% 8%') }};
        --color-background: {{ $hsl('night-background', '220 15% 8%') }};
        --color-background-secondary: {{ $hsl('night-background-secondary', '215 15% 12%') }};

        --color-success: 152 65% 52%;
        --color-error: 355 85% 66%;
        --color-warning: 38 92% 60%;
        --color-inactive: 215 10% 60%;
        --color-info: 200 100% 64%;
    }
</style>
