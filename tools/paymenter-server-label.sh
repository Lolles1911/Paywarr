#!/bin/sh
# Keep new server setup focused on Paywarr. Preserve the labels of existing
# Paymenter server records so they can still be viewed and edited.
set -eu
resource="${1:?Paymenter directory required}/app/Admin/Resources/ServerResource.php"
[ -f "$resource" ] || exit 0

marker='/* Paywarr server options */'
if grep -Fq "$marker" "$resource"; then
    exit 0
fi

tmp=$(mktemp "$resource.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cp -p "$resource" "$tmp"

if awk '
    /^[[:space:]]*->options\(array_combine\([[:space:]]*$/ {
        if (getline keys != 1 || keys !~ /array_column\(\$servers, \047name\047\),[[:space:]]*$/ ||
            getline labels != 1 || labels !~ /array_column\(\$servers, \047name\047\)[[:space:]]*$|Paywarr server label/ ||
            getline close_options != 1 || close_options !~ /^[[:space:]]*\)\)[[:space:]]*$/) exit 1
        print "                    /* Paywarr server options */"
        print "                    ->options(static function (string $operation) use ($servers): array {"
        print "                        $options = [];"
        print "                        foreach ($servers as $server) {"
        print "                            $name = $server[\047name\047];"
        print "                            $isPaywarr = $name === \047Wizarr\047 && ($server[\047meta\047]->name ?? null) === \047Paywarr\047;"
        print "                            if ($operation !== \047create\047 || $isPaywarr) {"
        print "                                $options[$name] = $isPaywarr ? \047Paywarr\047 : $name;"
        print "                            }"
        print "                        }"
        print ""
        print "                        return $options;"
        print "                    })"
        print "                    ->default(static fn (Select $component, string $operation): ?string => $operation === \047create\047 ? array_key_first($component->getOptions()) : null)"
        changed++
        next
    }
    { print }
    END { if (changed != 1) exit 1 }
' "$resource" > "$tmp"; then
    mv "$tmp" "$resource"
else
    echo 'Paywarr: Paymenter uses a different Servers form. Its existing options were kept.' >&2
fi
