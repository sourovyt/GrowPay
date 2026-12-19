#!/bin/sh
# GrowPay entrypoint: bind Apache to Render's $PORT, write pp-config.php
# from environment variables and initialise the database on first boot.
set -e

PORT="${PORT:-10000}"
export PORT

# Apache must listen on $PORT (Render injects it, default 10000)
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s#<VirtualHost \*:[0-9]*>#<VirtualHost *:${PORT}>#" /etc/apache2/sites-available/000-default.conf

mkdir -p /var/www/html/pp-media/storage /var/www/html/pp-content/tmp
chown -R www-data:www-data /var/www/html/pp-media /var/www/html/pp-content/tmp 2>/dev/null || true

# Writes pp-config.php from DB_* env vars; imports install/database.sql and
# creates the GrowPay brand + admin only when the database is still empty.
# Non-fatal: if the DB is unreachable Apache still starts so the error is
# visible in Render logs and the health check reports the problem.
if ! php /usr/local/bin/growpay-init.php; then
    echo "[growpay] WARNING: database init did not complete, starting Apache anyway" >&2
fi

# pp-config.php is written by root-run init; Apache (www-data) must read it.
if [ -f /var/www/html/pp-config.php ]; then
    if chown www-data:www-data /var/www/html/pp-config.php 2>/dev/null; then
        chmod 640 /var/www/html/pp-config.php
    else
        chmod 644 /var/www/html/pp-config.php
    fi
fi

exec apache2-foreground
