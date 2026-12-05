#!/usr/bin/env bash
# Paywarr Seasons' Christmas calendar in a real Paymenter: Paywarr's public image
# with this checkout's Seasons and Paywarr extensions mounted over the ones it
# ships, on MariaDB (DB=sqlite for SQLite). Checks that:
#   - six opens of one door at the same moment give its gift once;
#   - a failure between the gift and the door's record keeps neither;
#   - a door's discount goes on a renewal line once: not when the invoice is
#     rolled back, not on a line made outside a transaction, once when two
#     renewals are made at the same time, and on Paymenter's own daily run;
#   - each year has its own plan, and the plan from before carries on;
#   - in a browser (browser.cjs): the customer's page, copying a code, a door
#     opened with the keyboard (in December), the effect script and its
#     settings, and the admin page's year, preview and customer's gifts;
#   - event cards, a planned effect and votes (one vote per customer, also
#     when sent at the same moment), and their admin pages (events.cjs).
#
#   bash tests/seasons/integration/run.sh [image]   (default ghcr.io/lolles1911/paywarr:latest)
#
# Needs Docker, jq, and Node with Playwright and Chromium (GitHub: .github/workflows/tests.yml).
set -euo pipefail
IMAGE="${1:-ghcr.io/lolles1911/paywarr:latest}"
DB="${DB:-mariadb}"
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
NAME="seasons-it-$$"
PORT="${PORT:-8897}"
BASE="http://127.0.0.1:$PORT"
WORK="$(mktemp -d)"
cleanup() {
  docker logs "$NAME" > "${LOG:-/dev/null}" 2>&1 || true
  docker rm -f -v "$NAME" "$NAME-db" >/dev/null 2>&1 || true
  docker network rm "$NAME" >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
pass() { echo "  ok    $*"; }

# Paywarr as the image has it: the server extension under Wizarr, its main file as Wizarr.php.
cp -r "$ROOT/extensions/Servers/Paywarr" "$WORK/Wizarr"
mv "$WORK/Wizarr/Paywarr.php" "$WORK/Wizarr/Wizarr.php"
chmod -R a+rX "$WORK" "$HERE"

docker network create "$NAME" >/dev/null
db=()
if [ "$DB" = mariadb ]; then
  docker run -d --name "$NAME-db" --network "$NAME" -e MARIADB_ROOT_PASSWORD=root-pass-it -e MARIADB_DATABASE=paymenter \
    -e MARIADB_USER=paymenter -e MARIADB_PASSWORD=paymenter-pass-it mariadb:11.4 >/dev/null
  for _ in $(seq 1 60); do
    docker exec "$NAME-db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
    sleep 2
  done
  db=(-e DB_HOST="$NAME-db" -e DB_DATABASE=paymenter -e DB_USERNAME=paymenter -e DB_PASSWORD=paymenter-pass-it)
fi
docker run -d --name "$NAME" --network "$NAME" -p "127.0.0.1:$PORT:80" -e APP_URL="$BASE" -e SITE_NAME='Calendar test' "${db[@]}" \
  -v "$ROOT/extensions/Others/PaywarrSeasons:/app/extensions/Others/PaywarrSeasons:ro" -v "$ROOT/themes/paywarr:/app/themes/paywarr:ro" \
  -v "$WORK/Wizarr:/app/extensions/Servers/Wizarr:ro" -v "$HERE:/it:ro" "$IMAGE" >/dev/null
for _ in $(seq 1 90); do
  docker exec "$NAME" paywarr-healthcheck >/dev/null 2>&1 && break
  sleep 2
done
docker exec "$NAME" paywarr-healthcheck >/dev/null 2>&1 || { docker logs "$NAME" 2>&1 | tail -40; fail "Paymenter did not start"; }

# One of the PHP files here, run in Paymenter with the given IT_* variables; its last line.
it() {
  local file=$1; shift
  local env=()
  for kv in "$@"; do env+=(-e "$kv"); done
  local out
  out="$(docker exec "${env[@]}" -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan tinker --execute="require \"/it/$0\";"' "$file" 2>&1)" \
    || { tail -n 15 <<<"$out" >&2; fail "$file stopped (above)"; }
  tail -n1 <<<"$out"
}
artisan() { docker exec -w /app "$NAME" sh -ec '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan "$@"' artisan "$@"; }
state() { it state.php IT_USER="$user"; }
days() { echo $(( ( $(date -d "$2" +%s) - $(date -d "$1" +%s) ) / 86400 )); }
clear_pending() { artisan tinker --execute='\App\Models\Invoice::where("status", "pending")->each(function ($i) { $i->items()->delete(); $i->delete(); });' >/dev/null; }

ids="$(it setup.php)"
user="$(jq -r .user <<<"$ids")"
[ "$user" -ge 1 ] 2>/dev/null || fail "setup: $ids"
first="$(state)"
renews="$(jq -r '.expires[0]' <<<"$first")"

echo "Opening a door ($DB)"
at=$(( $(date +%s) + 6 ))
for _ in 1 2 3 4 5 6; do it open.php IT_USER="$user" IT_DOOR=1 IT_AT="$at" > "$WORK/open.$RANDOM" & done
wait
results="$(cat "$WORK"/open.* | sort | uniq -c | tr -s ' ' | tr '\n' ';')"
[ "$results" = " 1 opened; 5 refused:opened;" ] || fail "six opens at once: $results"
now="$(state)"
[ "$(days "$renews" "$(jq -r '.expires[0]' <<<"$now")")" = 1 ] || fail "door 1 should give one free day once: $now"
[ "$(jq -c .doors <<<"$now")" = '[1]' ] && [ "$(jq -r '.door_services["1"]' <<<"$now")" = "$(jq -r '.services[0]' <<<"$ids")" ] || fail "door 1 not recorded with its subscription: $now"
pass "six opens of door 1 at the same moment: one free day, the others told it is open"

for door in 2 4; do
  out="$(it open.php IT_USER="$user" IT_DOOR="$door" IT_FAIL=1)"
  [ "$out" = error:RuntimeException ] || fail "door $door with a failing record: $out"
done
[ "$(state)" = "$now" ] || fail "a failed open left something behind: $(state) (before: $now)"
pass "a failure between the gift and the record keeps neither (door 2: a free day, door 4: a discount)"

for door in 2 4; do
  [ "$(it open.php IT_USER="$user" IT_DOOR="$door")" = opened ] || fail "door $door did not open afterwards"
done
now="$(state)"
[ "$(days "$renews" "$(jq -r '.expires[0]' <<<"$now")")" = 2 ] || fail "door 2 (no request limit: a day instead) should add one day: $now"
[ "$(jq -c '.discount | [.percent, .state]' <<<"$now")" = '[10,"waiting"]' ] || fail "door 4 should leave 10% waiting: $now"
pass "opened again afterwards: the day and the 10% discount are there"

echo "The discount on an invoice"
[ "$(it invoice.php IT_SERVICE="$(jq -r '.services[0]' <<<"$ids")" IT_END=rollback)" = 90 ] || fail "the renewal line should be 90 before the rollback"
[ "$(jq -c '[.discount.state, .pending_lines]' <<<"$(state)")" = '["waiting",[]]' ] || fail "a rolled-back invoice used the discount: $(state)"
pass "an invoice that is rolled back leaves the discount waiting"

[ "$(it invoice.php IT_SERVICE="$(jq -r '.services[0]' <<<"$ids")" IT_PLAIN=1)" = 100 ] || fail "a line outside a transaction took the discount"
[ "$(jq -r .discount.state <<<"$(state)")" = waiting ] || fail "a line outside a transaction used the discount: $(state)"
clear_pending
pass "a line made outside a transaction is left alone"

at=$(( $(date +%s) + 6 ))
for i in 0 1; do it invoice.php IT_SERVICE="$(jq -r ".services[$i]" <<<"$ids")" IT_AT="$at" IT_HOLD=2 > "$WORK/renew.$i" & done
wait
now="$(state)"
discounted="$(jq '[.pending_lines[] | select(.price == 90)] | length' <<<"$now")"
[ "$discounted" = 1 ] || fail "two renewals at once should discount exactly one: $(cat "$WORK"/renew.*) $now"
[ "$(jq -r '.discount.state' <<<"$now")" = used ] && [ "$(jq -r '.discount.invoice_id' <<<"$now")" = "$(jq -r '.pending_lines[] | select(.price == 90) | .invoice' <<<"$now")" ] \
  || fail "the discount should be marked used on the discounted invoice: $now"
if [ "$DB" = mariadb ]; then
  [ "$(jq '.pending_lines | length' <<<"$now")" = 2 ] || fail "both renewals should be saved on MariaDB: $(cat "$WORK"/renew.*) $now"
fi
clear_pending
pass "two renewals at the same time: one gets the discount, marked used on its invoice"

[ "$(it open.php IT_USER="$user" IT_DOOR=9)" = opened ] || fail "door 9 did not open"
[ "$(jq -c '.discount | [.percent, .state]' <<<"$(state)")" = '[15,"waiting"]' ] || fail "door 9 should leave 15% waiting: $(state)"
artisan app:cron-job >/dev/null 2>&1 || true
now="$(state)"
[ "$(jq -c '[.pending_lines[] | [.service, .price]]' <<<"$now")" = "[[$(jq -r '.services[0]' <<<"$ids"),85]]" ] || fail "Paymenter's daily run should invoice the renewal at 85: $now"
jq -e '.pending_lines[0].text | contains("Christmas calendar: -15%")' <<<"$now" >/dev/null || fail "the line should say why it is cheaper: $now"
[ "$(jq -r '.discount.state' <<<"$now")" = used ] && [ "$(jq -r '.discount.invoice_id' <<<"$now")" = "$(jq -r '.pending_lines[0].invoice' <<<"$now")" ] || fail "the discount should be used on that invoice: $now"
pass "Paymenter's daily run: the renewal is 15% cheaper, the discount used on it"

echo "Plans per year"
failed="$(it plan.php)"
[ "$failed" = '[]' ] || fail "plans per year: $failed"
pass "the old plan carries on, next year's is made ready apart, copied and reset per year"

echo "Gift pool, Shuffle and Random doors"
failed="$(it pool.php IT_USER="$user")"
[ "$failed" = '[]' ] || fail "gift pool and Shuffle: $failed"
pass "saving the rules keeps the pool; Shuffle leaves opened and greeting doors; a Random door gives a pool gift"

echo "In a browser"
docker exec "$NAME" paywarr-admin Admin Test admin@example.com 'Calendar-pass-12345' 1 >/dev/null
[ "$(it open.php IT_USER="$user" IT_DOOR=5)" = opened ] || fail "door 5 (a friend code) did not open"
artisan tinker --execute='$e = \App\Models\Extension::where("extension", "PaywarrSeasons")->first(); foreach (["effect" => "winter", "pages" => "no_billing", "visitor_toggle" => "1"] as $k => $v) { $e->settings()->updateOrCreate(["key" => $k], ["value" => $v]); } \Illuminate\Support\Facades\Cache::flush();' >/dev/null
BASE="$BASE" node "$HERE/browser.cjs" || fail "the browser test (above)"

echo "Event cards, effects and votes"
ev="$(it events.php IT_STEP=setup)"
vote="$(jq -r .vote <<<"$ev" 2>/dev/null)"
[ -n "$vote" ] && [ "$vote" != null ] || fail "events setup: $ev"
at=$(( $(date +%s) + 6 ))
for o in 0 2 1 0 2; do it events.php IT_STEP=vote IT_USER="$user" IT_VOTE="$vote" IT_OPTION="$o" IT_AT="$at" > "$WORK/vote.$RANDOM" & done
wait
results="$(cat "$WORK"/vote.* | sort | uniq -c | tr -s ' ' | tr '\n' ';')"
[ "$results" = " 1 voted; 4 voted_before;" ] || fail "five votes at once by one customer: $results"
[ "$(it events.php IT_STEP=counts IT_VOTE="$vote" | jq 'add')" = 1 ] || fail "one vote should be counted"
pass "five votes at the same moment by one customer: one counted, the others told they voted"
[ "$(it events.php IT_STEP=vote IT_USER="$user" IT_VOTE="$vote" IT_OPTION=9)" = option ] || fail "an answer that doesn't exist"
artisan tinker --execute='\App\Models\User::where("email", "calendar@example.com")->first()->properties()->where("key", "like", "seasons_vote_%")->delete();' >/dev/null
[ -n "$(it events.php IT_STEP=news)" ] || fail "news setup"
BASE="$BASE" VOTE="$vote" node "$HERE/events.cjs" || fail "the event browser test (above)"
artisan tinker --execute='\App\Models\Setting::updateOrCreate(["key" => "theme"], ["value" => "paywarr"]); \Illuminate\Support\Facades\Cache::flush();' >/dev/null
home="$(curl -fsS "$BASE/")"
card_at="$(grep -bo 'pws-event-shop' <<<"$home" | sed -n '1s/:.*//p')"
store_at="$(grep -bo 'id="subscriptions"' <<<"$home" | sed -n '1s/:.*//p')"
[ -n "$card_at" ] && [ -n "$store_at" ] && [ "$card_at" -lt "$store_at" ] && [ "$(grep -o 'pws-event-shop' <<<"$home" | wc -l)" = 1 ] \
  || fail "Paywarr's theme: one event card, above the subscriptions ($card_at, $store_at)"
pass "Paywarr's theme: the event card once, right under the top of the front page"

if docker exec "$NAME" sh -c 'cat /app/storage/logs/*.log 2>/dev/null' | grep "\.ERROR\|discount not given" | grep -v "api.paymenter.org\|cURL error\|Could not resolve" | sed -n '1,5p' | grep .; then
  fail "errors in Paymenter's log (above)"
fi
echo "Christmas calendar integration test passed ($DB): $(docker exec "$NAME" cat /app/paywarr-versions.txt | tr '\n' ' ')"
