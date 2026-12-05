#!/usr/bin/env bash
# Paywarr Stats in a real Paymenter: Paywarr's public image with this checkout's
# extension mounted over the one it ships. Checks the routes, signing in, and who
# may open what (customer, staff with one permission, staff with both, admin),
# by direct URL and by a Livewire request after the role changed.
#
#   bash tests/stats/integration/run.sh [image]     (default ghcr.io/lolles1911/paywarr:latest)
#
# Needs Docker and Node with Playwright and Chromium (GitHub: .github/workflows/tests.yml).
set -euo pipefail
# Never end a pipe early on a big input (grep -q, head): search a variable with <<< instead.
IMAGE="${1:-ghcr.io/lolles1911/paywarr:latest}"
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
PORT="${PORT:-8896}"
BASE="http://127.0.0.1:$PORT"
NAME="paywarr-stats-it-$$"
cleanup() { docker logs "$NAME" > "${LOG:-/dev/null}" 2>&1 || true; docker rm -f -v "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker run -d --name "$NAME" -p "127.0.0.1:$PORT:80" -e APP_URL="$BASE" -e SITE_NAME='Stats test' \
  -v "$ROOT/extensions/Others/PaywarrStats:/app/extensions/Others/PaywarrStats:ro" "$IMAGE" >/dev/null

code=000
for _ in $(seq 1 90); do
  code="$(curl -s --noproxy '*' -m 5 -o /dev/null -w '%{http_code}' "$BASE/" || true)"
  [ "$code" = 200 ] && break
  sleep 2
done
if [ "$code" != 200 ]; then docker logs "$NAME" 2>&1 | tail -40; echo "The front page answered $code." >&2; exit 1; fi

tinker() { docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan tinker --execute="$0"' "$1" | tail -n1; }

docker exec "$NAME" paywarr-admin Admin Test admin@example.com 'Stats-pass-12345' 1 >/dev/null
# Paywarr Stats on; staff roles with one permission each and with both; a customer without a role.
ready="$(tinker '
\App\Models\Extension::updateOrCreate(["extension" => "PaywarrStats", "type" => "other"], ["enabled" => true, "name" => "PaywarrStats"]);
$roles = ["services" => ["admin.services.view", "admin.services.viewAny"], "viewing" => ["admin.paywarr_stats.view"], "both" => ["admin.services.view", "admin.services.viewAny", "admin.paywarr_stats.view"]];
foreach ($roles + ["customer" => null] as $who => $permissions) {
    $role = $permissions === null ? null : \App\Models\Role::create(["name" => "Stats " . $who, "permissions" => $permissions]);
    \App\Models\User::create(["first_name" => ucfirst($who), "last_name" => "Test", "email" => $who . "@example.com",
        "password" => \Illuminate\Support\Facades\Hash::make("Stats-pass-12345"), "role_id" => $role?->id, "email_verified_at" => now()]);
}
\Illuminate\Support\Facades\Cache::flush();
echo "accounts-ready";
')"
[ "$ready" = accounts-ready ] || { echo "Could not set up the accounts: $ready" >&2; exit 1; }

# The permission is offered under Admin → Roles (Paymenter's "permissions" event).
offered="$(tinker 'echo json_encode(array_merge_recursive(...\Illuminate\Support\Facades\Event::dispatch("permissions", [])));')"
grep -F '"admin.paywarr_stats.view":"View viewing data (Paywarr Stats)"' <<<"$offered" >/dev/null \
  || { echo "The permission is not offered under Roles: $offered" >&2; exit 1; }

export BASE CONTAINER="$NAME"
node "$(dirname "$0")/access.cjs"

if docker exec "$NAME" sh -c 'cat /app/storage/logs/*.log 2>/dev/null' | grep "\.ERROR" | grep -v "Connection refused\|could not be reached\|Could not reach" | sed -n '1,5p' | grep .; then
  echo "Errors in Paymenter's log (above)." >&2
  exit 1
fi
echo "Integration test passed: $(docker exec "$NAME" cat /app/paywarr-versions.txt | tr '\n' ' ')"
