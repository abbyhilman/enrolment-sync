#!/bin/sh
set -eu

if [ ! -f /app/vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist
fi

php /app/bin/sync create-schema

exec php -S 0.0.0.0:8080 -t /app/public /app/public/index.php
