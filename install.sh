#!/bin/bash
# Installs Paywarr (the "Wizarr" server extension) into Paymenter.
#
#   bash install.sh                      # Paymenter in /opt/paymenter
#   bash install.sh /var/www/paymenter   # Paymenter somewhere else
#   bash install.sh ~/paymenter          # Docker: the folder with Paymenter's
#                                        # docker-compose.yml and extensions/
#
# Safe to run again after updating this repository.

set -euo pipefail

PAYMENTER="${1:-/opt/paymenter}"
PAYMENTER="${PAYMENTER%/}"
SOURCE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SOURCE="$SOURCE_ROOT/extensions/Servers/Paywarr"
EXTENSIONS="$PAYMENTER/extensions"
TARGET="$EXTENSIONS/Servers/Wizarr"

if [ ! -f "$SOURCE/Paywarr.php" ]; then
  echo "Cannot find the extension at $SOURCE" >&2
  exit 1
fi

if [ ! -d "$EXTENSIONS" ]; then
  echo "No extensions folder in $PAYMENTER." >&2
  echo "Give the folder that holds Paymenter's extensions/ folder: bash install.sh /path/to/paymenter" >&2
  exit 1
fi

# Paymenter only copies its built-in extensions into this folder while it is
# EMPTY. Putting Wizarr there first would leave you without the Stripe gateway.
if [ ! -d "$EXTENSIONS/Gateways/Stripe" ]; then
  echo "Paymenter has not set up $EXTENSIONS yet (no Gateways/Stripe in it)." >&2
  echo "Start Paymenter once and wait for it to finish booting, then run this again." >&2
  exit 1
fi

# One install at a time (where flock exists).
if command -v flock >/dev/null 2>&1; then
  exec 9<"$EXTENSIONS"
  flock -w 120 9 || { echo "Another install is running. Try again when it is done." >&2; exit 1; }
fi

# place SOURCE TARGET OWNER [FROM:TO]: a copy of SOURCE at TARGET, owned like
# OWNER, with file FROM renamed to TO. The copy is made beside TARGET (hidden,
# so Paymenter does not see it) and swapped in when it is complete: stopped
# half-way, the old TARGET is still there, or put back.
STAGED=""
SWAPPED_OLD=""
SWAPPED_TARGET=""
finish() {
  if [ -n "$SWAPPED_OLD" ] && [ -e "$SWAPPED_OLD" ] && [ ! -e "$SWAPPED_TARGET" ]; then
    mv -T "$SWAPPED_OLD" "$SWAPPED_TARGET" && echo "Stopped: the previous $SWAPPED_TARGET is back." >&2
  fi
  [ -z "$STAGED" ] || rm -rf "$STAGED"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
place() {
  local source=$1 target=$2 owner=$3 rename=${4:-} dir
  dir="$(dirname "$target")"
  mkdir -p "$dir"
  STAGED="$(mktemp -d "$dir/.paywarr-new.XXXXXX")"
  cp -r "$source"/. "$STAGED"/
  if [ -n "$rename" ]; then mv "$STAGED/${rename%%:*}" "$STAGED/${rename#*:}"; fi
  chown -R --reference="$owner" "$STAGED"
  chmod -R u=rwX,go=rX "$STAGED"
  SWAPPED_TARGET="$target"
  SWAPPED_OLD=""
  if [ -e "$target" ]; then
    SWAPPED_OLD="$dir/.paywarr-old.$$.$(basename "$target")"
    rm -rf "$SWAPPED_OLD"
    mv -T "$target" "$SWAPPED_OLD"
  fi
  mv -T "$STAGED" "$target"
  STAGED=""
  if [ -n "$SWAPPED_OLD" ]; then rm -rf "$SWAPPED_OLD"; fi
  SWAPPED_OLD=""
}

# The whole folder: PHP classes, routes.php, resources/views and lang. Paywarr.php
# becomes Wizarr.php: Paymenter's saved extension identifier for upgrades and Paywarr Stats.
place "$SOURCE" "$TARGET" "$EXTENSIONS/Gateways/Stripe" Paywarr.php:Wizarr.php
echo "Installed to $TARGET."

# Paywarr Stats and Paywarr Seasons (Admin → Extensions → Install Extension) and
# the Paywarr theme (Admin → Settings → Theme), where this Paymenter has the folders for them.
if [ -d "$EXTENSIONS/Others" ]; then
  place "$SOURCE_ROOT/extensions/Others/PaywarrStats" "$EXTENSIONS/Others/PaywarrStats" "$EXTENSIONS/Gateways/Stripe"
  echo "Installed Paywarr Stats to $EXTENSIONS/Others/PaywarrStats."
  place "$SOURCE_ROOT/extensions/Others/PaywarrSeasons" "$EXTENSIONS/Others/PaywarrSeasons" "$EXTENSIONS/Gateways/Stripe"
  echo "Installed Paywarr Seasons to $EXTENSIONS/Others/PaywarrSeasons."
fi
if [ -d "$PAYMENTER/themes" ] && [ -d "$PAYMENTER/public" ]; then
  place "$SOURCE_ROOT/themes/paywarr" "$PAYMENTER/themes/paywarr" "$PAYMENTER/themes"
  place "$SOURCE_ROOT/public/paywarr" "$PAYMENTER/public/paywarr" "$PAYMENTER/themes"
  echo "Installed the Paywarr theme to $PAYMENTER/themes/paywarr."
fi
# Paywarr Admin Theme: the admin's look and scripts, the dashboard and the list tabs.
if [ -d "$PAYMENTER/public" ]; then
  place "$SOURCE_ROOT/public/paywarr-admin" "$PAYMENTER/public/paywarr-admin" "$PAYMENTER/public"
  sh "$SOURCE_ROOT/tools/paywarr-admin-theme.sh" "$PAYMENTER"
fi
sh "$SOURCE_ROOT/tools/paymenter-server-label.sh" "$PAYMENTER"
sh "$SOURCE_ROOT/tools/paymenter-dashboard-hook.sh" "$PAYMENTER"
sh "$SOURCE_ROOT/tools/paymenter-product-form.sh" "$PAYMENTER"
sh "$SOURCE_ROOT/tools/paymenter-config-options.sh" "$PAYMENTER"
sh "$SOURCE_ROOT/tools/paymenter-customer-theme.sh" "$PAYMENTER"
sh "$SOURCE_ROOT/tools/paymenter-auth-security.sh" "$PAYMENTER"
sh "$SOURCE_ROOT/tools/paymenter-open-plans.sh" "$PAYMENTER"

if [ -f "$PAYMENTER/artisan" ] && command -v php >/dev/null 2>&1; then
  # As the user that owns storage/ (usually www-data): run as root, artisan can
  # leave root-owned files behind that the web server then cannot write.
  OWNER="$(stat -c %U "$PAYMENTER/storage")"
  RELOAD="cd '$PAYMENTER' && php artisan optimize:clear >/dev/null && php artisan queue:restart >/dev/null"
  if { [ "$(id -un)" = "$OWNER" ] && bash -c "$RELOAD"; } || su -s /bin/bash "$OWNER" -c "$RELOAD"; then
    echo "Paymenter reloaded (caches cleared, queue workers restarted)."
  else
    echo "Could not reload Paymenter. Run:" >&2
    echo "  su -s /bin/bash $OWNER -c \"cd $PAYMENTER && php artisan optimize:clear && php artisan queue:restart\"" >&2
  fi
else
  echo
  echo "No artisan here, so this is probably Docker. Restart Paymenter, from the folder with its docker-compose.yml:"
  echo "  docker compose restart paymenter"
fi
