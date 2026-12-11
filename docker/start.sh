#!/usr/bin/env bash
# Starts the application container: prepares storage, updates the database, then runs the web
# server together with the two background loops that deliver email.

cd /var/www/html || exit 1

# Keep private attachments on the persistent volume, outside the HTTP document root.
export PRIVATE_STORAGE_ROOT=/var/www/html/storage/app/public/.private

# Railway can start the entrypoint as root to prepare the mounted directory.
# Drop privileges before running Laravel or Apache.
if [ "$(id -u)" -eq 0 ]; then
    chown --no-dereference www-data:www-data /var/www/html/storage/app/public || exit 1
    exec setpriv --reuid www-data --regid www-data --init-groups --no-new-privs bash "$0"
fi

mkdir -p "$PRIVATE_STORAGE_ROOT" || exit 1
[ -w "$PRIVATE_STORAGE_ROOT" ] || { echo "The attachment directory must be writable by www-data." >&2; exit 1; }

php artisan migrate --force || exit 1

# Queue worker: account emails (verification, account updates) are queued.
(while true; do php artisan queue:work --tries=3 --backoff=30 --sleep=3 --max-time=3600; sleep 5; done) &

# Scheduler: ticket emails are sent by a command that runs every minute.
(while true; do php artisan schedule:run; sleep 60; done) &

# Report in the deployment log whether the mail server can be reached.
(timeout 45 php artisan mail:check || true) &

exec apache2-foreground
