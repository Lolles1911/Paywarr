#!/bin/ash
# Starts Paywarr. Everything kept lives in /app/var (settings, key,
# and the SQLite database), /app/storage/app/public (uploads) and
# /app/storage/logs.
#
# Database: MariaDB/MySQL when DB_HOST is set (DB_PORT, DB_DATABASE,
# DB_USERNAME, DB_PASSWORD), otherwise SQLite in /app/var/database.sqlite.
set -e
cd /app
# Without IPv6 (often so on Unraid), nginx can't listen on [::] and won't start.
if [ ! -f /proc/net/if_inet6 ]; then
  sed -i '/listen \[::\]/d' /etc/nginx/http.d/default.conf
fi
mkdir -p /app/var /var/log/supervisord /var/log/nginx /var/run/php /var/run/nginx

# The key and settings: kept in /app/var/.env. A new key only the first time;
# without it, saved secrets (API keys, tokens) can't be read any more.
if [ ! -f /app/var/.env ]; then
  if [ -n "$APP_KEY" ]; then
    echo "APP_KEY=$APP_KEY" > /app/var/.env
  else
    echo "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)" > /app/var/.env
    echo "Paywarr: made a new APP_KEY in /app/var/.env. Keep a copy of it with your backups."
  fi
  chmod 600 /app/var/.env
fi
rm -f /app/.env
ln -s /app/var/.env /app/.env

. /usr/local/bin/paywarr-env
if [ "$DB_CONNECTION" = sqlite ]; then
  [ -f "$DB_DATABASE" ] || { touch "$DB_DATABASE"; echo "Paywarr: a new SQLite database in $DB_DATABASE."; }
else
  echo "Paywarr: waiting for the database at $DB_HOST:$DB_PORT..."
  tries=0
  until nc -z -w5 "$DB_HOST" "$DB_PORT"; do
    tries=$((tries + 1))
    if [ "$tries" -ge 120 ]; then
      echo "Paywarr: the database at $DB_HOST:$DB_PORT does not answer. Check DB_HOST and DB_PORT." >&2
      exit 1
    fi
    sleep 2
  done
fi
# The database settings stay in the environment (never written to a file);
# PHP-FPM, the queue and the scheduler (all under supervisord) get them from it.

chown -R nginx:nginx /app/var /app/storage
chmod 700 /app/var
[ -L /app/public/storage ] || { rm -rf /app/public/storage; ln -s /app/storage/app/public /app/public/storage; }

run() { su-exec nginx:nginx php artisan "$@"; }
run migrate --seed --force
run optimize:clear >/dev/null
# Email addresses: trimmed and in lower case; accounts that share one apart from case are only reported.
run paywarr:emails --fix || echo "Paywarr: the email address check did not run." >&2
# A chosen theme that isn't in this image: the default theme until it is (never a 500).
run paywarr:theme-check || echo "Paywarr: the theme check did not run." >&2
# APP_URL: Paymenter's name and address (as "php artisan app:init" would), while
# Paymenter still has its own default address (http://localhost) or none.
if [ -n "$APP_URL" ]; then
  current="$(run tinker --execute='echo \App\Models\Setting::where("key","app_url")->value("value") ?? "";' 2>/dev/null | tail -n1)"
  if [ -z "$current" ] || [ "$current" = "http://localhost" ]; then
    run app:init "${SITE_NAME:-Paywarr}" "$APP_URL" >/dev/null && echo "Paywarr: the address is $APP_URL."
  fi
fi
echo "Paywarr: $(tr '\n' ' ' < /app/paywarr-versions.txt)"
if [ "$(run tinker --execute='echo \App\Models\User::count();' 2>/dev/null | tail -n1)" = "0" ]; then
  echo "Paywarr: no admin yet. In Unraid: the container's icon -> Console, then type: paywarr-admin"
fi

exec "$@"
