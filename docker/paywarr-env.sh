# Sourced by the entrypoint and paywarr-admin: which database to use.
# MariaDB/MySQL when DB_HOST is set, else SQLite in /app/var/database.sqlite.
if [ -n "$DB_HOST" ]; then
  export DB_CONNECTION="${DB_CONNECTION:-mariadb}" DB_PORT="${DB_PORT:-3306}"
else
  export DB_CONNECTION=sqlite DB_DATABASE=/app/var/database.sqlite
fi
