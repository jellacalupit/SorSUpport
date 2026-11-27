#!/usr/bin/env bash
# Starts the application container: prepares storage, updates the database, then runs the web
# server together with the two background loops that deliver email.

cd /var/www/html || exit 1

a2dismod mpm_event mpm_worker 2>/dev/null || true
a2enmod mpm_prefork rewrite

# Keep private attachments on the persistent volume, outside the HTTP document root.
export PRIVATE_STORAGE_ROOT=/var/www/html/storage/app/public/.private
mkdir -p "$PRIVATE_STORAGE_ROOT" || exit 1

php artisan migrate --force || exit 1

chown -R www-data:www-data storage bootstrap/cache

# Queue worker: account emails (verification, account updates) are queued.
su -s /bin/bash www-data -c 'while true; do /usr/local/bin/php artisan queue:work --tries=3 --backoff=30 --sleep=3 --max-time=3600; sleep 5; done' &

# Scheduler: ticket emails are sent by a command that runs every minute.
su -s /bin/bash www-data -c 'while true; do /usr/local/bin/php artisan schedule:run; sleep 60; done' &

# Report in the deployment log whether the mail server can be reached.
(timeout 45 /usr/local/bin/php artisan mail:check || true) &

exec apache2-foreground
