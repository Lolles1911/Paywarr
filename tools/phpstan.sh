#!/bin/sh
# Static analysis of Paywarr (PHPStan with Larastan) inside Paymenter's image,
# so Paymenter's and Laravel's classes are known. Run from the repository:
#   v="$(sed -n 's/^ARG PAYMENTER_VERSION=//p' docker/Dockerfile)"
#   docker run --rm -v "$PWD:/src" --entrypoint sh "ghcr.io/paymenter/paymenter:$v" /src/tools/phpstan.sh
# Add --generate-baseline to write phpstan-baseline.neon again (only for findings checked by hand).
set -eu
cd /app
rm -rf extensions/Servers/Wizarr
cp -r /src/extensions/Servers/Paywarr extensions/Servers/Wizarr
mv extensions/Servers/Wizarr/Paywarr.php extensions/Servers/Wizarr/Wizarr.php
export COMPOSER_ALLOW_SUPERUSER=1
composer require --update-no-dev --no-interaction --no-progress --no-scripts --with-all-dependencies 'larastan/larastan:^3.0' >/dev/null 2>&1 \
  || composer require --update-no-dev --no-interaction --no-progress --no-scripts --with-all-dependencies 'larastan/larastan:^3.0'
# Larastan boots the application: a throwaway key and an in-memory database.
export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array
exec vendor/bin/phpstan analyse --no-progress --memory-limit=2G -c /src/phpstan.neon "$@"
