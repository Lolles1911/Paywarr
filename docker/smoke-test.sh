#!/usr/bin/env bash
# Starts a Paywarr image with SQLite, checks onboarding, adds a Paywarr
# server, then opens Paymenter's and Paywarr's pages. Exit 0 when all
# answer without errors. Used by the weekly Paymenter check.
#
#   bash docker/smoke-test.sh paywarr:test
set -euo pipefail
# With pipefail, never end a pipe early (grep -q, head) on a big input: the writer gets
# "Broken pipe" and the check fails by chance. Search a variable with <<< instead.
IMAGE="$1"
NAME="paywarr-smoke-$$"
PORT="${PORT:-8899}"
DATA="$(mktemp -d)"
cleanup() { docker logs "$NAME" > "$DATA/container.log" 2>&1 || true; docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker run -d --name "$NAME" -p "127.0.0.1:$PORT:80" -e APP_URL="http://127.0.0.1:$PORT" -e SITE_NAME=Smoke \
  -v "$DATA/var:/app/var" -v "$DATA/logs:/app/storage/logs" "$IMAGE" >/dev/null

code=000
for _ in $(seq 1 60); do
  code="$(curl -s -m 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/" || true)"
  [ "$code" = 200 ] && break
  sleep 3
done
if [ "$code" != 200 ]; then
  echo "The front page answered $code."; docker logs "$NAME" 2>&1 | tail -40; exit 1
fi

docker exec "$NAME" paywarr-admin Smoke Test smoke@example.com 'Smoke-pass-12345' 1 >/dev/null
BASE="http://127.0.0.1:$PORT" PAYWARR_FRESH=1 node "$(dirname "$0")/smoke-test.cjs"

test "$(docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan "$@"' sh tinker --execute='
$readerRole = \App\Models\Role::create(["name" => "Subscription reader", "permissions" => ["admin.services.viewAny"]]);
foreach (["reader" => $readerRole->id, "customer" => null] as $account => $roleId) {
    \App\Models\User::create([
        "first_name" => ucfirst($account), "last_name" => "Smoke",
        "email" => $account . "@example.com", "password" => \Illuminate\Support\Facades\Hash::make("Smoke-pass-12345"),
        "role_id" => $roleId, "email_verified_at" => now(),
    ]);
}
echo "test-accounts-ready";
')" = test-accounts-ready

BASE="http://127.0.0.1:$PORT" node "$(dirname "$0")/smoke-test.cjs"

# A theme that is chosen but not installed (e.g. WaffleHub after moving to this image): the container's start
# switches to the default theme and remembers the chosen one; never a 500.
artisan() { docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan "$@"' sh "$@"; }
artisan tinker --execute='\App\Models\Setting::updateOrCreate(["key" => "theme", "settingable_type" => null], ["value" => "not-installed"]); \Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null
artisan paywarr:theme-check
code="$(curl -s --noproxy '*' -m 10 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/")"
state="$(artisan tinker --execute='echo \App\Models\Setting::whereNull("settingable_type")->where("key", "theme")->value("value"), "/", \Paymenter\Extensions\Servers\Wizarr\Security\ThemeCheck::missing();')"
artisan tinker --execute='\App\Models\Setting::whereNull("settingable_type")->where("key", "paywarr_missing_theme")->delete(); \Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null
if [ "$code" != 200 ]; then echo "With a theme that isn't installed the front page answered $code."; exit 1; fi
case "$state" in *"default/not-installed"*) ;; *) echo "The theme check left: $state"; exit 1 ;; esac

# The renamed theme: WaffleHub (chosen, or remembered while missing) becomes the Paywarr theme, with its settings.
artisan tinker --execute='foreach (["theme" => "default", "paywarr_missing_theme" => "wafflehub", "theme_wafflehub_hero_title" => "Moved headline"] as $k => $v) { \App\Models\Setting::updateOrCreate(["key" => $k, "settingable_type" => null], ["value" => $v]); } \Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null
artisan paywarr:theme-check
state="$(artisan tinker --execute='echo \App\Models\Setting::whereNull("settingable_type")->where("key", "theme")->value("value"), "/", \App\Models\Setting::whereNull("settingable_type")->where("key", "theme_paywarr_hero_title")->value("value"), "/", \Paymenter\Extensions\Servers\Wizarr\Security\ThemeCheck::missing() ?? "none";')"
case "$state" in *"paywarr/Moved headline/none"*) ;; *) echo "WaffleHub did not become the Paywarr theme: $state"; exit 1 ;; esac
for path in / /login; do
  page="$(curl -s --noproxy '*' -m 10 -w '\n%{http_code}' "http://127.0.0.1:$PORT$path")"
  [ "${page##*$'\n'}" = 200 ] || { echo "With the Paywarr theme $path answered ${page##*$'\n'}."; exit 1; }
  grep -q '/paywarr/assets/app-' <<<"$page" || { echo "The Paywarr theme's stylesheet is not on $path."; exit 1; }
done
# Paymenter keeps every setting in one cache entry. Here (unlike at a real start, where the theme check
# runs before the web server, queue and scheduler) a scheduler run may boot during the check and put the
# settings it read before it back in the cache; the database above is right, so empty the cache and look again.
moved=no
for _ in 1 2 3 4 5; do
  artisan tinker --execute='\Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null
  home="$(curl -s --noproxy '*' -m 10 "http://127.0.0.1:$PORT/" || true)"
  if grep -q 'Moved headline' <<<"$home"; then moved=yes; break; fi
  sleep 2
done
[ "$moved" = yes ] || { echo "The theme's settings did not move to the Paywarr theme."; exit 1; }

# Old default colours (violet and pink) stored by an earlier Save are removed; a colour someone chose stays.
artisan tinker --execute='foreach (["theme_paywarr_night-primary" => "hsl(266, 85%, 72%)", "theme_paywarr_night-secondary" => "hsl(325,80%,70%)", "theme_paywarr_night-muted" => "hsl(10, 20%, 50%)"] as $k => $v) { \App\Models\Setting::updateOrCreate(["key" => $k, "settingable_type" => null], ["value" => $v]); } \Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null
artisan paywarr:theme-check
colours="$(artisan tinker --execute='echo json_encode(\App\Models\Setting::whereNull("settingable_type")->where("key", "like", "theme_paywarr_night-%")->pluck("value", "key"));')"
case "$colours" in *night-primary*|*night-secondary*) echo "Old default colours were kept: $colours"; exit 1 ;; esac
case "$colours" in *'"theme_paywarr_night-muted":"hsl(10, 20%, 50%)"'*) ;; *) echo "A chosen colour was removed: $colours"; exit 1 ;; esac
artisan tinker --execute='\App\Models\Setting::whereNull("settingable_type")->where("key", "theme_paywarr_night-muted")->delete(); \Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null

# The customer's pages with Paywarr Theme V2 (no violet or pink left), its files loading.
BASE="http://127.0.0.1:$PORT" PAYWARR_THEMED=1 node "$(dirname "$0")/smoke-test.cjs"
artisan tinker --execute='\App\Models\Setting::updateOrCreate(["key" => "theme", "settingable_type" => null], ["value" => "default"]); \Illuminate\Support\Facades\Cache::forget("settings");' >/dev/null

# Paywarr Seasons is ready to install under Extensions.
seasons="$(artisan tinker --execute='foreach (\App\Helpers\ExtensionHelper::getInstallableExtensions() as $e) { if ($e["name"] === "PaywarrSeasons") { echo "seasons ", $e["meta"]?->version; } }')"
case "$seasons" in *"seasons "[0-9]*) ;; *) echo "Paywarr Seasons is not ready to install: $seasons"; exit 1 ;; esac

if grep -h "production.ERROR" "$DATA"/logs/*.log 2>/dev/null | grep -v "Connection refused.*Wizarr\|could not be reached" | sed -n '1,5p' | grep .; then
  echo "Errors in Paymenter's log (above)."; exit 1
fi
echo "Smoke test passed: $(docker exec "$NAME" cat /app/paywarr-versions.txt | tr '\n' ' ')"
