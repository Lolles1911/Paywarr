#!/usr/bin/env bash
# Starts a Paywarr image with SQLite, checks onboarding, adds a Paywarr
# server, then opens Paymenter's and Paywarr's pages. Exit 0 when all
# answer without errors. Used by the weekly Paymenter check.
#
#   bash docker/smoke-test.sh paywarr:test
set -euo pipefail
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

if grep -h "production.ERROR" "$DATA"/logs/*.log 2>/dev/null | grep -v "Connection refused.*Wizarr\|could not be reached" | head -5 | grep .; then
  echo "Errors in Paymenter's log (above)."; exit 1
fi
echo "Smoke test passed: $(docker exec "$NAME" cat /app/paywarr-versions.txt | tr '\n' ' ')"
