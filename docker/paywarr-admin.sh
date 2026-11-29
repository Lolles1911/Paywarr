#!/bin/ash
# Makes an admin (asks for the name, email, password and role), as the web
# server's user so no file ends up owned by root. In Unraid: the container's
# icon -> Console -> paywarr-admin
cd /app && . /usr/local/bin/paywarr-env && exec su-exec nginx:nginx php artisan app:user:create "$@"
