#!/usr/bin/env bash
# install.sh on a made-up Paymenter folder: it installs, installs again, and a
# copy that fails half-way leaves the installed extension as it was.
#
#   bash tests/install-test.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
PM="$WORK/paymenter"
mkdir -p "$PM/extensions/Gateways/Stripe" "$PM/extensions/Others" "$PM/themes" "$PM/public"
fail() { echo "FAIL: $*" >&2; exit 1; }
leftovers() { find "$PM" -name '.paywarr-*' | grep . && fail "staging folders left behind" || true; }

# The other tools patch Paymenter's own files, which this folder does not have: their complaints are fine here.
bash "$ROOT/install.sh" "$PM" >/dev/null 2>&1 || true
[ -f "$PM/extensions/Servers/Wizarr/Wizarr.php" ] && [ ! -e "$PM/extensions/Servers/Wizarr/Paywarr.php" ] || fail "Paywarr not installed as Wizarr"
[ -f "$PM/extensions/Others/PaywarrSeasons/seasons.js" ] || fail "Seasons not installed"
[ -f "$PM/extensions/Others/PaywarrStats/PaywarrStats.php" ] && diff -rq "$ROOT/extensions/Others/PaywarrStats" "$PM/extensions/Others/PaywarrStats" >/dev/null || fail "Stats not installed"
[ "$(stat -c %a "$PM/extensions/Others/PaywarrSeasons/seasons.js")" = 644 ] || fail "files should be 644"
leftovers
echo "  ok    installs"

echo mine > "$PM/extensions/Others/PaywarrSeasons/marker"
echo mine > "$PM/extensions/Others/PaywarrStats/marker"
bash "$ROOT/install.sh" "$PM" >/dev/null 2>&1 || true
[ ! -e "$PM/extensions/Others/PaywarrSeasons/marker" ] && [ -f "$PM/extensions/Others/PaywarrSeasons/seasons.js" ] || fail "installing again should replace the folder"
[ ! -e "$PM/extensions/Others/PaywarrStats/marker" ] && [ -f "$PM/extensions/Others/PaywarrStats/PaywarrStats.php" ] || fail "installing again should replace Stats"
leftovers
echo "  ok    installs again, replacing the folder"

echo mine > "$PM/extensions/Others/PaywarrSeasons/marker"
mkdir "$WORK/bin"
cat > "$WORK/bin/cp" <<'SH'
#!/bin/sh
case "$*" in *Others/PaywarrSeasons*) /bin/cp "$@"; echo "cp: no space left (made up)" >&2; exit 1;; esac
exec /bin/cp "$@"
SH
chmod +x "$WORK/bin/cp"
PATH="$WORK/bin:$PATH" bash "$ROOT/install.sh" "$PM" >/dev/null 2>&1 && fail "a failed copy should stop the install"
[ "$(cat "$PM/extensions/Others/PaywarrSeasons/marker" 2>/dev/null)" = mine ] || fail "a failed copy should leave the installed Seasons as it was"
leftovers
echo "  ok    a copy that fails half-way leaves the installed extension as it was"
