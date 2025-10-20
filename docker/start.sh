#!/bin/bash

# Generate application key if not exists
if [ -z "$(grep 'APP_KEY=base64' .env)" ]; then
    php artisan key:generate --force
fi

# Cache configuration
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Start supervisor
/usr/bin/supervisord -c /etc/supervisor/conf.d/supervisor.conf