#!/bin/sh
# Paymenter shows a product's price plans folded; Paywarr's admin keeps
# everything open (CLAUDE.md). Removes ->collapsible() and ->collapsed() from
# the plans repeater in Paymenter's ProductResource. Only cosmetic, so a
# Paymenter with another layout just keeps its folded plans.
set -eu
resource="${1:?Paymenter directory required}/app/Admin/Resources/ProductResource.php"
[ -f "$resource" ] || exit 0

tmp=$(mktemp "$resource.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
awk '
    /public static function plan\(\)/ { inplan = 1 }
    inplan && /^[[:space:]]*->collaps(ible|ed)\(\)[[:space:]]*$/ { next }
    inplan && /;[[:space:]]*$/ { inplan = 0 }
    { print }
' "$resource" > "$tmp"
if php -l "$tmp" >/dev/null 2>&1; then
    cat "$tmp" > "$resource"
else
    echo 'Paywarr: could not open the price plans in this Paymenter version; they stay folded.' >&2
fi
