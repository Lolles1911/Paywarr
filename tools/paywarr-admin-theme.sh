#!/bin/sh
# Paywarr Admin Theme: puts the dashboard (Control Center, Dashboard Studio)
# and the list tabs into Paymenter. Used by the Docker image and install.sh.
#
#   sh tools/paywarr-admin-theme.sh /app
#
# A Paymenter file is only replaced when it is exactly Paymenter's own
# (admin-theme/originals.sha256) or a version of the theme's (it says
# "Paywarr Admin Theme"). Anything else (another
# Paymenter version, a local change) is left as it is, with a line saying so;
# the admin then works with Paymenter's own page there. The stylesheet and
# scripts (public/paywarr-admin) are added to the admin's <head> by one line in
# AdminPanelProvider.php, also before the first Paywarr server exists.
set -eu
PAYMENTER="${1:?usage: paywarr-admin-theme.sh <paymenter folder>}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$HERE/admin-theme/overrides"
(cd "$HERE/public/paywarr-admin/vendor" && sha256sum -c SHA256SUMS >/dev/null) || { echo "Paywarr Admin Theme: a library does not match SHA256SUMS; nothing changed." >&2; exit 1; }

while read -r original path; do
  target="$PAYMENTER/$path"
  theme="$SRC/$path"
  [ -f "$theme" ] || { echo "Paywarr Admin Theme: $path is missing in the theme." >&2; exit 1; }
  if [ -e "$target" ]; then
    now="$(sha256sum "$target" | cut -d' ' -f1)"
    if [ "$now" = "$(sha256sum "$theme" | cut -d' ' -f1)" ]; then continue; fi
    # An earlier version of the theme's file is replaced too.
    if [ "$now" != "$original" ] && ! grep -q "Paywarr Admin Theme" "$target"; then
      echo "Paywarr Admin Theme: $path is not Paymenter's own; kept as it is."
      continue
    fi
  elif [ "$original" != "-" ]; then
    echo "Paywarr Admin Theme: $path is not in this Paymenter; skipped."
    continue
  fi
  mkdir -p "$(dirname "$target")"
  cp "$theme" "$target.paywarr-new"
  mv "$target.paywarr-new" "$target"
done < "$HERE/admin-theme/originals.sha256"
provider="$PAYMENTER/app/Providers/Filament/AdminPanelProvider.php"
marker='/* Paywarr Admin Theme */'
if [ -f "$provider" ] && ! grep -Fq "$marker" "$provider"; then
  tmp=$(mktemp "$provider.paywarr.XXXXXX")
  cp -p "$provider" "$tmp"
  if awk '
      { print }
      /^[[:space:]]*->path\(\047admin\047\)[[:space:]]*$/ {
          print "            /* Paywarr Admin Theme */"
          print "            ->renderHook("
          print "                \\Filament\\View\\PanelsRenderHook::HEAD_END,"
          print "                fn (): string => class_exists(\\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\AdminTheme::class)"
          print "                    ? \\Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\AdminTheme::tags() : \047\047,"
          print "            )"
          changed++
      }
      END { if (changed != 1) exit 1 }
  ' "$provider" > "$tmp"; then
    mv "$tmp" "$provider"
  else
    rm -f "$tmp"
    echo "Paywarr Admin Theme: AdminPanelProvider.php is not as expected; the stylesheet is not added." >&2
    exit 1
  fi
fi
echo "Paywarr Admin Theme: installed."
