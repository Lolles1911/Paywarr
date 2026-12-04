#!/bin/sh
# Docker's health check: healthy while the front page answers 200, or 503 in
# Paywarr's maintenance mode. A 500 (or nothing) is unhealthy.
status="$(wget -q -S -O /dev/null -T 8 http://127.0.0.1/ 2>&1 | sed -n 's#^ *HTTP/[0-9.]* \([0-9][0-9]*\).*#\1#p' | tail -1)"
case "$status" in
  200 | 503) exit 0 ;;
  *) echo "The front page answered ${status:-nothing}."; exit 1 ;;
esac
