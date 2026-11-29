#!/bin/sh
# Paymenter 1.5.9 uses the extension ID for the dropdown label. Keep the ID
# as the submitted value and use Paywarr's display name for this one option.
set -eu
resource="${1:?Paymenter directory required}/app/Admin/Resources/ServerResource.php"
[ -f "$resource" ] || exit 0

marker='/* Paywarr server label */'
if grep -Fq "$marker" "$resource"; then
    exit 0
fi

tmp=$(mktemp "$resource.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cp -p "$resource" "$tmp"

if awk '
    /->options\(array_combine\(/ { keys = 1 }
    keys == 1 && /array_column\(\$servers, / && /,[[:space:]]*$/ {
        keys = 2
        print
        next
    }
    keys == 2 && /array_column\(\$servers, / && /\)[[:space:]]*$/ {
        print "                        /* Paywarr server label */ array_map(static fn (array $server) => ($server[\047name\047] === \047Wizarr\047 && ($server[\047meta\047]->name ?? null) === \047Paywarr\047) ? \047Paywarr\047 : $server[\047name\047], $servers)"
        changed++
        keys = 0
        next
    }
    { print }
    END { if (changed != 1) exit 1 }
' "$resource" > "$tmp"; then
    mv "$tmp" "$resource"
else
    echo 'Paywarr: Paymenter uses a different Servers form. Its existing labels were kept.' >&2
fi
