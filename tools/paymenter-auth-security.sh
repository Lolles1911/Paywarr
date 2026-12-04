#!/bin/sh
# Turns on Paywarr's sign-in and session fixes in Paymenter (see
# extensions/Servers/Paywarr/Security): adds Paywarr's SecurityServiceProvider
# to bootstrap/providers.php, so they work before the first Paywarr server.
# Fails loudly when this Paymenter has another layout: a security fix that
# silently isn't there is worse than a build that stops.
set -eu
providers="${1:?Paymenter directory required}/bootstrap/providers.php"
line='    \Paymenter\Extensions\Servers\Wizarr\Security\SecurityServiceProvider::class,'

if [ ! -f "$providers" ]; then
    echo "Paywarr: $providers not found; the sign-in fixes can't be turned on." >&2
    exit 1
fi
if grep -Fq 'Security\SecurityServiceProvider::class' "$providers"; then
    exit 0
fi

tmp=$(mktemp "$providers.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cp -p "$providers" "$tmp"
if PAYWARR_LINE="$line" awk '
    /^\];[[:space:]]*$/ && !done { print ENVIRON["PAYWARR_LINE"]; done = 1 }
    { print }
    END { if (!done) exit 1 }
' "$providers" > "$tmp" && php -l "$tmp" >/dev/null 2>&1; then
    mv "$tmp" "$providers"
else
    echo "Paywarr: could not add the sign-in fixes to $providers in this Paymenter version." >&2
    exit 1
fi
