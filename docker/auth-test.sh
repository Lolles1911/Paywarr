#!/usr/bin/env bash
# Sign-in and session regression tests (docker/auth-test.cjs) against an
# image, on SQLite or on MariaDB, including a container restart.
#
#   bash docker/auth-test.sh paywarr:test            # SQLite
#   bash docker/auth-test.sh paywarr:test mariadb    # MariaDB
set -euo pipefail
IMAGE="${1:?image required}"
DB="${2:-sqlite}"
PORT="${PORT:-8897}"
BASE="http://127.0.0.1:$PORT"
NAME="paywarr-auth-$$"
NET="$NAME-net"
STATE="$(mktemp)"
cleanup() {
  docker logs "$NAME" > "${LOG:-/dev/null}" 2>&1 || true
  docker rm -f -v "$NAME" "$NAME-db" >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
  rm -f "$STATE"
}
trap cleanup EXIT

args=(-e APP_URL="$BASE" -e SITE_NAME='Auth test' -e PAYWARR_TEST_WHOAMI=1 -p "127.0.0.1:$PORT:80")
if [ "$DB" = mariadb ]; then
  docker network create "$NET" >/dev/null
  docker run -d --name "$NAME-db" --network "$NET" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=paymenter \
    -e MARIADB_USER=paymenter -e MARIADB_PASSWORD=secret mariadb:lts >/dev/null
  args+=(--network "$NET" -e DB_HOST="$NAME-db" -e DB_DATABASE=paymenter -e DB_USERNAME=paymenter -e DB_PASSWORD=secret)
fi

wait_up() {
  local code=000
  for _ in $(seq 1 90); do
    code="$(curl -s --noproxy '*' -m 5 -o /dev/null -w '%{http_code}' "$BASE/" || true)"
    [ "$code" = 200 ] && return 0
    sleep 2
  done
  docker logs "$NAME" 2>&1 | tail -40
  echo "The front page answered $code." >&2
  return 1
}
tinker() {
  docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan tinker --execute="$0"' "$1" | tail -n1
}

docker run -d --name "$NAME" "${args[@]}" "$IMAGE" >/dev/null
wait_up

# The admin (as paywarr-admin makes one; the address typed in another case), a customer,
# and on SQLite a pair of accounts that share an address apart from case, as older installations can have.
docker exec "$NAME" paywarr-admin Admin Test ' Admin@Example.com' 'Admin-pass-12345' 1 >/dev/null
test "$(tinker 'echo \App\Models\User::orderBy("id")->first()->email;')" = admin@example.com || { echo "paywarr-admin did not store the address in lower case" >&2; exit 1; }
tinker '\App\Models\User::create(["first_name" => "Customer", "last_name" => "Test", "email" => "customer@example.com", "password" => "Customer-pass-1", "email_verified_at" => now()]); echo "ok";' >/dev/null
dups=null
if [ "$DB" = sqlite ]; then
  tinker '$h = \Illuminate\Support\Facades\Hash::make("Dup-pass-12345"); foreach (["dup@example.com", "Dup@Example.com", " Mixed@Example.COM"] as $e) { \Illuminate\Support\Facades\DB::table("users")->insert(["first_name" => "Dup", "last_name" => "X", "email" => $e, "password" => $h, "email_verified_at" => now(), "created_at" => now(), "updated_at" => now()]); } echo "ok";' >/dev/null
  report="$(docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; su-exec nginx php artisan paywarr:emails --fix')"
  echo "$report" | grep -Fq 'dup@example.com: #' || { echo "paywarr:emails did not report the pair: $report" >&2; exit 1; }
  test "$(tinker 'echo \App\Models\User::where("first_name", "Dup")->orderBy("id")->pluck("email")->implode(",");')" = 'dup@example.com,Dup@Example.com,mixed@example.com' \
    || { echo "paywarr:emails --fix changed the pair or did not tidy the rest" >&2; exit 1; }
  dups="$(tinker 'echo json_encode(["dupLower" => \App\Models\User::where("email", "dup@example.com")->value("id"), "dupUpper" => \App\Models\User::where("email", "Dup@Example.com")->value("id")]);')"
fi
IDS="$(tinker 'echo json_encode(["admin" => \App\Models\User::where("email", "admin@example.com")->value("id"), "customer" => \App\Models\User::where("email", "customer@example.com")->value("id")]);')"
IDS="$(node -e 'const a = JSON.parse(process.argv[1]), b = JSON.parse(process.argv[2]); console.log(JSON.stringify({...a, ...(b || {dupLower: null, dupUpper: null})}))' "$IDS" "$dups")"
echo "Accounts: $IDS"

export BASE CONTAINER="$NAME" IDS STATE
PHASE=all node "$(dirname "$0")/auth-test.cjs"

docker restart "$NAME" >/dev/null
wait_up
PHASE=restart node "$(dirname "$0")/auth-test.cjs"

if docker exec "$NAME" sh -c 'cat /app/storage/logs/*.log 2>/dev/null' | grep "\.ERROR" | grep -v "Connection refused" | sed -n '1,5p' | grep .; then
  echo "Errors in Paymenter's log (above)." >&2
  exit 1
fi
echo "Sign-in and session tests passed on $DB."
