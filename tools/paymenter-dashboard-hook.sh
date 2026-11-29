#!/bin/sh
# Register onboarding before Paymenter has a Paywarr server to boot.
set -eu
provider="${1:?Paymenter directory required}/app/Providers/Filament/AdminPanelProvider.php"
[ -f "$provider" ] || exit 0

marker='/* Paywarr dashboard setup */'
if grep -Fq "$marker" "$provider"; then
    exit 0
fi

tmp=$(mktemp "$provider.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cp -p "$provider" "$tmp"

if awk '
    { print }
    /^[[:space:]]*->path\(\047admin\047\)[[:space:]]*$/ {
        print "            /* Paywarr dashboard setup */"
        print "            ->renderHook("
        print "                \\Filament\\View\\PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,"
        print "                fn () => class_exists(\\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\DashboardSetup::class)"
        print "                    ? \\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\DashboardSetup::render() : \047\047,"
        print "                scopes: \\App\\Admin\\Pages\\Dashboard::class,"
        print "            )"
        changed++
    }
    END { if (changed != 1) exit 1 }
' "$provider" > "$tmp"; then
    mv "$tmp" "$provider"
else
    echo 'Paywarr: could not register the dashboard setup message in this Paymenter version.' >&2
fi
