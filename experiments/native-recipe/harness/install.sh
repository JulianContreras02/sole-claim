#!/bin/bash
# copies the recipe into the Laravel skeleton at /app, and installs the library as it is in this repository
rm -rf /tmp/package && mkdir /tmp/package && git -c safe.directory=/package -C /package archive HEAD | tar -x -C /tmp/package
cd /app && composer config repositories.sole-claim '{"type":"path","url":"/tmp/package","options":{"symlink":false,"versions":{"sole-claim/sole-claim":"0.1.0"}}}'
rm -f /app/database/migrations/*_create_work_units_table.php
composer require -q sole-claim/sole-claim && composer reinstall -q sole-claim/sole-claim && php artisan vendor:publish -q --tag=sole-claim-migrations   # reinstall: the version is always the same
cp -r /recipe/app/. /app/app/ && cp /recipe/migrations/*.php /app/database/migrations/
sed -i "s/'timezone' => .*/'timezone' => env('APP_TIMEZONE', 'UTC'),/" /app/config/app.php
rm -f /app/.env
