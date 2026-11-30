#!/bin/sh
# Integrate Paywarr's customer dashboard shortcut and mobile navigation with Paymenter's default theme.
set -eu

patch_view() {
    view=$1
    anchor=$2
    replacement=$3
    marker=${4:-'Paywarr customer theme'}
    [ -f "$view" ] || return 0
    grep -Fq -- "$marker" "$view" && return 0

    tmp=$(mktemp "$view.paywarr.XXXXXX")
    cp -p "$view" "$tmp"
    if PAYWARR_THEME_REPLACEMENT="$replacement" awk -v anchor="$anchor" '
        index($0, anchor) { print ENVIRON["PAYWARR_THEME_REPLACEMENT"]; changed++; next }
        { print }
        END { if (changed != 1) exit 1 }
    ' "$view" > "$tmp"; then
        mv "$tmp" "$view"
    else
        rm -f "$tmp"
        echo "Paywarr: could not update the customer theme in $view." >&2
    fi
}

for theme in "${1:?Paymenter directory required}"/themes/default "$1"/themes_default/default; do
    views="$theme/views"
    patch_view "$views/dashboard.blade.php" 'grid grid-cols-1 md:grid-cols-2 gap-12 mt-8 items-start' \
        '    {{-- Paywarr customer theme --}}
    {!! hook("pages.dashboard.requests") !!}
    <div class="grid grid-cols-1 md:grid-cols-2 gap-12 mt-8 items-start">'

    patch_view "$views/components/navigation/index.blade.php" '<x-navigation.sidebar-links />' \
        '                            {{-- Paywarr customer theme --}}
                            <x-navigation.sidebar-links :mobile="true" />'

    patch_view "$views/components/navigation/sidebar-links.blade.php" 'lg:px-4 lg:py-6 flex flex-col gap-2' \
        '{{-- Paywarr customer theme --}}
@props(["mobile" => false])
@php($mainUrls = $mobile ? array_column(\App\Classes\Navigation::getLinks(), "url") : [])
<div class="lg:px-4 lg:py-6 flex flex-col gap-2">'
    patch_view "$views/components/navigation/sidebar-links.blade.php" 'Navigation::getDashboardLinks() as $nav)' \
        '        @foreach (\App\Classes\Navigation::getDashboardLinks() as $nav)
        {{-- Paywarr customer theme: repeated destinations --}}
        @continue(empty($nav["children"]) && isset($nav["url"]) && in_array($nav["url"], $mainUrls, true))' \
        'Paywarr customer theme: repeated destinations'
done
