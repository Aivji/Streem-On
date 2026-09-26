#!/usr/bin/env bash
set -e

# Railway (and many PaaS) inject the public port via $PORT. Apache must listen
# on it. Default to 8080 for local `docker run`.
PORT="${PORT:-8080}"
echo "[entrypoint] binding Apache to port ${PORT}"
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Wait for the database and run migrations + seed (idempotent).
echo "[entrypoint] running database migration..."
php /var/www/html/install-cli.php || echo "[entrypoint] migration step reported an error (continuing so logs are visible)"

echo "[entrypoint] starting: $*"
exec "$@"
