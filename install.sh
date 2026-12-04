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

# The whole folder: PHP classes, routes.php, resources/views and lang.
rm -rf "$TARGET"
mkdir -p "$TARGET"
cp -r "$SOURCE"/. "$TARGET"/
# Match Paymenter's saved extension identifier for upgrades and Paywarr Stats.
mv "$TARGET/Paywarr.php" "$TARGET/Wizarr.php"

# Same owner as the extensions Paymenter put there itself.
chown -R --reference="$EXTENSIONS/Gateways/Stripe" "$TARGET"
chmod -R 755 "$TARGET"

echo "Installed to $TARGET."

# Paywarr Seasons (Admin → Extensions → Install Extension) and the Paywarr theme
# (Admin → Settings → Theme), where this Paymenter has the folders for them.
if [ -d "$EXTENSIONS/Others" ]; then
  rm -rf "$EXTENSIONS/Others/PaywarrSeasons"
  cp -r "$SOURCE_ROOT/extensions/Others/PaywarrSeasons" "$EXTENSIONS/Others/PaywarrSeasons"
  chown -R --reference="$EXTENSIONS/Gateways/Stripe" "$EXTENSIONS/Others/PaywarrSeasons"
  echo "Installed Paywarr Seasons to $EXTENSIONS/Others/PaywarrSeasons."
fi
if [ -d "$PAYMENTER/themes" ] && [ -d "$PAYMENTER/public" ]; then
  rm -rf "$PAYMENTER/themes/paywarr" "$PAYMENTER/public/paywarr"
  cp -r "$SOURCE_ROOT/themes/paywarr" "$PAYMENTER/themes/paywarr"
  cp -r "$SOURCE_ROOT/public/paywarr" "$PAYMENTER/public/paywarr"
  chown -R --reference="$PAYMENTER/themes" "$PAYMENTER/themes/paywarr" "$PAYMENTER/public/paywarr"
  echo "Installed the Paywarr theme to $PAYMENTER/themes/paywarr."
fi
# Paywarr Admin Theme: the admin's look and scripts, the dashboard and the list tabs.
if [ -d "$PAYMENTER/public" ]; then
  rm -rf "$PAYMENTER/public/paywarr-admin"
  cp -r "$SOURCE_ROOT/public/paywarr-admin" "$PAYMENTER/public/paywarr-admin"
  chown -R --reference="$PAYMENTER/public" "$PAYMENTER/public/paywarr-admin"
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
