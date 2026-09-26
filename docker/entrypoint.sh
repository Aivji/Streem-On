#!/usr/bin/env bash
set -e

# Railway (and many PaaS) inject the public port via $PORT. Apache must listen
# on it. Default to 8080 for local `docker run`.
PORT="${PORT:-8080}"
echo "[entrypoint] binding Apache to port ${PORT}"
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# --- Guarantee exactly ONE Apache MPM at runtime -------------------------------
# mod_php requires mpm_prefork. Some base images also ship mpm_event/worker,
# which makes Apache abort with "AH00534: More than one MPM loaded". We forcibly
# leave only prefork enabled on every boot (independent of any build cache).
echo "[entrypoint] normalizing Apache MPM to prefork..."
rm -f /etc/apache2/mods-enabled/mpm_event.load /etc/apache2/mods-enabled/mpm_event.conf \
      /etc/apache2/mods-enabled/mpm_worker.load /etc/apache2/mods-enabled/mpm_worker.conf 2>/dev/null || true
a2enmod mpm_prefork >/dev/null 2>&1 || true
echo "[entrypoint] active MPM: $(ls /etc/apache2/mods-enabled/ | grep -E 'mpm_' | tr '\n' ' ')"

# Wait for the database and run migrations + seed (idempotent).
echo "[entrypoint] running database migration..."
php /var/www/html/install-cli.php || echo "[entrypoint] migration step reported an error (continuing so logs are visible)"

echo "[entrypoint] starting: $*"
exec "$@"
