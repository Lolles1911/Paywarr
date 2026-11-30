#!/bin/sh
# Add request package controls to Paymenter's configurable option fields.
set -eu
resource="${1:?Paymenter directory required}/app/Admin/Resources/ConfigOptionResource.php"
[ -f "$resource" ] || exit 0

if grep -Fq '/* Paywarr request package controls */' "$resource"; then
    exit 0
fi

tmp=$(mktemp "$resource.paywarr.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cp -p "$resource" "$tmp"

if awk '
    /^[[:space:]]*TextInput::make\(\047env_variable\047\)[[:space:]]*$/ { pending = 1 }
    { print }
    pending && /->label\(\047Environment Variable\047\)/ {
        helper = "\\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\RequestOptionFields"
        match($0, /^[[:space:]]*/)
        indent = substr($0, 1, RLENGTH)
        if (++fields == 1) {
            print indent "/* Paywarr request package controls */"
            print indent "->live(onBlur: true)"
            print indent "->hintActions(class_exists(" helper "::class) ? [" helper "::start()] : [])"
            print indent "->helperText(fn (?string $state) => class_exists(" helper "::class) ? " helper "::groupHelp($state) : null)"
        } else {
            print indent "->hintActions(class_exists(" helper "::class) ? [" helper "::quota()] : [])"
        }
        pending = 0
    }
    END { if (fields != 2 || pending) exit 1 }
' "$resource" > "$tmp"; then
    mv "$tmp" "$resource"
else
    echo 'Paywarr: Paymenter uses a different Config Options form. Its fields were kept.' >&2
fi
