#!/usr/bin/env bash
# Recreate an existing SQLite installation, then restore its pre-upgrade backup.
set -euo pipefail
umask 077

BASELINE="${1:?previous image required}"
CANDIDATE="${2:?candidate image required}"
PORT="${PORT:-8898}"
BASE="http://127.0.0.1:$PORT"
NAME="paywarr-upgrade-$$"
WORK="$(mktemp -d)"
VOLUMES=()

cleanup() {
  docker rm -f -v "$NAME" >/dev/null 2>&1 || true
  if ((${#VOLUMES[@]})); then docker volume rm "${VOLUMES[@]}" >/dev/null 2>&1 || true; fi
  rm -rf "$WORK"
}
trap cleanup EXIT

create_volumes() {
  for part in var uploads theme assets; do
    VOLUMES+=("$NAME-$1-$part")
    docker volume create "$NAME-$1-$part" >/dev/null
  done
}

start() {
  local image=$1 data=$2 code=000
  docker run -d --name "$NAME" -p "127.0.0.1:$PORT:80" -e APP_URL="$BASE" -e SITE_NAME='Upgrade test' -e PAYWARR_TEST_WHOAMI=1 \
    -v "$NAME-$data-var:/app/var" -v "$NAME-$data-uploads:/app/storage/app/public" \
    -v "$NAME-$data-theme:/app/themes/paywarr-upgrade" -v "$NAME-$data-assets:/app/public/paywarr-upgrade" "$image" >/dev/null
  for _ in $(seq 1 60); do
    code="$(curl -s --noproxy '*' -m 5 -o /dev/null -w '%{http_code}' "$BASE/" || true)"
    if [ "$code" = 200 ]; then return 0; fi
    sleep 2
  done
  docker logs "$NAME" 2>&1 | tail -40
  echo "The front page answered $code on $image." >&2
  return 1
}

artisan() {
  docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan "$@"' sh "$@"
}

counts() {
  artisan tinker --execute='echo implode(",", [\App\Models\User::count(), \App\Models\Role::count(), \App\Models\Order::count(), \App\Models\Service::count(), \App\Models\Invoice::count()]);'
}

verify() {
  local phase=$1
  curl --noproxy '*' -fsS "$BASE/" > "$WORK/home.html"
  grep -Fq 'paywarr-upgrade-theme-marker' "$WORK/home.html"
  test "$(curl --noproxy '*' -fsS "$BASE/storage/upgrade-fixture.txt")" = 'paywarr-upload'
  test "$(artisan tinker --execute='echo \Illuminate\Support\Facades\Crypt::decryptString(\App\Models\Setting::whereNull("settingable_type")->where("key", "upgrade_fixture")->value("value"));')" = 'paywarr-secret'
  # Accounts that share an address apart from case (possible on SQLite before 2.11.1) stay exactly as they were.
  test "$(artisan tinker --execute='echo \App\Models\User::where("first_name", "Pair")->orderBy("id")->pluck("email")->implode(",");')" = 'pair@example.com,Pair@Example.com'
  # Users, roles, orders, services and invoices: as many as before.
  test "$(counts)" = "$(cat "$WORK/counts")"
  BASE="$BASE" node "$(dirname "$0")/upgrade-test.cjs"
  echo "$phase: admin login (as the admin), decryption key, upload, custom theme and existing accounts verified."
}

create_volumes live
create_volumes restore
start "$BASELINE" live
docker exec "$NAME" paywarr-admin Smoke Test smoke@example.com 'Smoke-pass-12345' 1 >/dev/null
docker exec "$NAME" sh -ec '
  cp -R /app/themes/default/. /app/themes/paywarr-upgrade/
  cp -R /app/public/default/. /app/public/paywarr-upgrade/
  sed -i "s|themes/default/|themes/paywarr-upgrade/|g" /app/public/paywarr-upgrade/manifest.json
  echo "<!-- paywarr-upgrade-theme-marker -->" >> /app/themes/paywarr-upgrade/views/home.blade.php
  echo paywarr-upload > /app/storage/app/public/upgrade-fixture.txt
'
artisan tinker --execute='
\App\Models\Setting::updateOrCreate(["key" => "theme", "settingable_type" => null], ["value" => "paywarr-upgrade"]);
\App\Models\Setting::updateOrCreate(["key" => "upgrade_fixture", "settingable_type" => null], ["value" => \Illuminate\Support\Facades\Crypt::encryptString("paywarr-secret")]);
foreach (["pair@example.com", "Pair@Example.com"] as $e) { \Illuminate\Support\Facades\DB::table("users")->insert(["first_name" => "Pair", "last_name" => "X", "email" => $e, "password" => \Illuminate\Support\Facades\Hash::make("Pair-pass-12345"), "created_at" => now(), "updated_at" => now()]); }
\App\Models\Role::create(["name" => "Upgrade reader", "permissions" => ["admin.services.viewAny"]]);
\Illuminate\Support\Facades\Cache::forget("settings");'
counts > "$WORK/counts"
verify Baseline

# Stop SQLite before copying the database, key and persisted files together.
docker stop "$NAME" >/dev/null
docker rm -v "$NAME" >/dev/null
docker run --rm --entrypoint tar \
  -v "$NAME-live-var:/backup/var:ro" -v "$NAME-live-uploads:/backup/uploads:ro" \
  -v "$NAME-live-theme:/backup/theme:ro" -v "$NAME-live-assets:/backup/assets:ro" \
  "$BASELINE" -czf - -C /backup var uploads theme assets > "$WORK/before-upgrade.tar.gz"

start "$CANDIDATE" live
verify Upgrade
# A restart of the same container keeps everything too.
docker restart "$NAME" >/dev/null
for _ in $(seq 1 60); do
  [ "$(curl -s --noproxy '*' -m 5 -o /dev/null -w '%{http_code}' "$BASE/" || true)" = 200 ] && break
  sleep 2
done
verify Restart
docker stop "$NAME" >/dev/null
docker rm -v "$NAME" >/dev/null

docker run --rm -i --entrypoint tar \
  -v "$NAME-restore-var:/backup/var" -v "$NAME-restore-uploads:/backup/uploads" \
  -v "$NAME-restore-theme:/backup/theme" -v "$NAME-restore-assets:/backup/assets" \
  "$BASELINE" -xzf - -C /backup < "$WORK/before-upgrade.tar.gz"
start "$BASELINE" restore
verify Restore
