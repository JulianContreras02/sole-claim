#!/bin/bash
# copies the recipe into the Laravel skeleton at /app
cp -r /recipe/app/. /app/app/ && cp /recipe/migrations/*.php /app/database/migrations/
sed -i "s/'timezone' => .*/'timezone' => env('APP_TIMEZONE', 'UTC'),/" /app/config/app.php
rm -f /app/.env
