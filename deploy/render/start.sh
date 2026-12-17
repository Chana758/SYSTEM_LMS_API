#!/usr/bin/env bash
# Runs every time the server starts or wakes up, so every step is safe to repeat.
set -euo pipefail
cd /var/www/html

# 1. Port and address come from Render
export PORT="${PORT:-10000}"
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-http://localhost}}"

# 2. Render's generated key has no "base64:" in front, Laravel needs it
if [[ -n "${APP_KEY:-}" && "$APP_KEY" != base64:* ]]; then
  export APP_KEY="base64:$APP_KEY"
fi

echo "Listen $PORT" > /etc/apache2/ports.conf

# 3. Prepare Laravel
php artisan config:cache
php artisan route:cache
php artisan storage:link --force
php artisan migrate --force

# 4. Demo data. If it fails, the API still starts and the reason is in the log.
if [[ "${DEMO_MODE:-false}" == "true" ]]; then
  php artisan db:seed --class=DemoSeeder --force || echo "WARNING: demo data was not loaded"
fi

# 5. Start the web server
chown -R www-data:www-data storage bootstrap/cache
exec apache2-foreground