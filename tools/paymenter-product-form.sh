#!/bin/sh
# Paymenter's product resource expects flat extension fields. Group Paywarr's
# fields in the UI while leaving their saved setting names unchanged.
set -eu
resource="${1:?Paymenter directory required}/app/Admin/Resources/ProductResource.php"
[ -f "$resource" ] || exit 0

if grep -Fq '/* Paywarr product form */' "$resource"; then
    exit 0
fi

tmp=$(mktemp "$resource.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cp -p "$resource" "$tmp"

if awk '
    /foreach \(ExtensionHelper::getProductConfigOnce\(Server::findOrFail\(\$server\), \$get\(\047settings\047\)\) as \$setting\)/ {
        print "                                                $serverRecord = Server::findOrFail($server);"
        sub(/Server::findOrFail\(\$server\)/, "$serverRecord")
        saw_fields++
        pending = 1
    }
    pending && /^[[:space:]]*return \$settings;[[:space:]]*$/ {
        print "                                            /* Paywarr product form */"
        print "                                            if (($serverRecord->extension ?? null) === \047Wizarr\047 && class_exists(\\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\ProductServerFields::class)) {"
        print "                                                return \\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\ProductServerFields::layout($serverRecord, $settings, (array) $get(\047settings\047));"
        print "                                            }"
        pending = 0
    }
    { print }
    END { if (saw_fields != 1 || pending) exit 1 }
' "$resource" > "$tmp"; then
    mv "$tmp" "$resource"
else
    echo 'Paywarr: Paymenter uses a different Products form. Its layout was kept.' >&2
fi
