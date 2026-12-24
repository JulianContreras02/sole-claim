#!/usr/bin/env bash
# Follows README.md in a new Laravel application, with nothing that the README does not say.
# dev/try-readme.sh <empty folder>, with DB_CONNECTION, DB_HOST, DB_DATABASE... in the environment. The database must be empty.
set -euo pipefail
package="$(cd "$(dirname "$0")/.." && pwd)"
app="$1"

# Runs a command only if the README has it, so that both change together.
follow() {
  grep -qxF -- "$1" "$package/README.md" || { echo "README.md does not say: $1" >&2; exit 1; }
  echo "> $1 ${2:-}"
  eval "$1 ${2:-}"
}

composer create-project --quiet --prefer-dist laravel/laravel "$app"
cd "$app"
# A copy, not a link: only what would be downloaded from the registry.
mkdir "$app/.package"
git -C "$package" -c safe.directory="$package" archive --worktree-attributes HEAD | tar -x -C "$app/.package"
cp "$package/README.md" "$app/.package/"
composer config repositories.sole-claim "{\"type\":\"path\",\"url\":\"$app/.package\",\"options\":{\"symlink\":false,\"versions\":{\"sole-claim/sole-claim\":\"0.1.0\"}}}"
follow "composer require sole-claim/sole-claim" "--quiet"
follow "php artisan vendor:publish --tag=sole-claim-migrations"

# Every PHP block of the README that starts with the name of its file.
awk '/^```php$/ {code = 1; next} /^```$/ {code = 0; file = ""} code && /^<\?php \/\/ / {file = $3; folder = file; sub(/[^/]*$/, "", folder); system("mkdir -p " folder); print "<?php" > file; next} code && file {print > file}' "$package/README.md"
follow "php artisan migrate" "--force"

php artisan tinker --execute 'App\Models\User::factory()->count(25)->create();'
php artisan schedule:run
follow "php artisan queue:work" "--stop-when-empty"
php artisan tinker --execute '
    $sent = substr_count(file_get_contents(storage_path("logs/laravel.log")), "Subject: Welcome");
    $closed = DB::table("work_units")->where("outcome", "sent")->count();
    $welcomed = App\Models\User::whereNotNull("welcomed_at")->count();
    echo "$sent emails, $closed units closed, $welcomed users welcomed\n";
    file_put_contents("result", "$sent $closed $welcomed");'
[ "$(cat result)" = "25 25 25" ]

php artisan test --filter=WelcomeUsersTest
